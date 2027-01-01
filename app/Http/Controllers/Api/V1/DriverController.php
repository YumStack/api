<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Rules\EthiopianPhone;
use App\Services\DriverDocumentStorageService;
use App\Services\SmsEthiopiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class DriverController extends Controller
{
    public function index(Request $request, \App\Services\CentrifugoService $centrifugo): JsonResponse
    {
        $query = Driver::query()->orderByDesc('created_at')->orderBy('name');

        if ($request->query('scope') !== 'platform') {
            $tenantId = $this->tenantId($request);
            if ($tenantId) {
                $query->where(function ($q) use ($tenantId) {
                    $q->where('company_id', $tenantId)->orWhereNull('company_id');
                });
            }
        }

        $drivers = $query->get();
        $ids = $drivers->pluck('id')->all();

        $stats = collect();
        if (!empty($ids)) {
            $stats = \App\Models\Ride::query()
                ->select('driver_id')
                ->selectRaw("COUNT(*) as total_trips")
                ->selectRaw("COALESCE(SUM(COALESCE(actual_distance_km, distance_km, 0)), 0) as total_distance_km")
                ->selectRaw("COALESCE(SUM(COALESCE(driver_earnings, 0)), 0) as driver_earnings")
                ->selectRaw("COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as company_earnings")
                ->whereIn('driver_id', $ids)
                ->where('status', 'completed')
                ->groupBy('driver_id')
                ->get()
                ->keyBy('driver_id');
        }

        $wallets = collect();
        if (!empty($ids)) {
            $wallets = \App\Models\DriverWallet::whereIn('driver_id', $ids)->get()->keyBy('driver_id');
        }

        $activeTrips = collect();
        if (!empty($ids)) {
            $activeTrips = \App\Models\Ride::whereIn('driver_id', $ids)
                ->whereIn('status', ['accepted','driver_arriving','arrived','waiting_for_passenger','in_progress'])
                ->orderByDesc('created_at')
                ->get()
                ->keyBy('driver_id');
        }
        $activeTripDriverIds = $activeTrips->map(fn($r) => $r->id)->all();
        $activeTripDriverIds = array_flip(array_values($activeTripDriverIds));

        $staleAfter = max(60, (int) config('services.centrifugo.stale_timeout_seconds', 180));

        return response()->json([
            'data' => $drivers->map(function (Driver $driver) use ($stats, $wallets, $activeTrips, $staleAfter, $centrifugo) {
                $row = $stats->get($driver->id);
                $wallet = $wallets->get($driver->id);
                $activeTrip = $activeTrips->get($driver->id);
                $payload = $driver->toApiArray();
                $payload['walletBalance'] = round((float) ($wallet->available_balance ?? $driver->wallet_balance ?? 0), 2);
                $payload['totalTrips'] = (int) ($row->total_trips ?? 0);
                $payload['totalDistanceKm'] = round((float) ($row->total_distance_km ?? 0), 2);
                $payload['driverEarnings'] = round((float) ($row->driver_earnings ?? 0), 2);
                $payload['companyEarnings'] = round((float) ($row->company_earnings ?? 0), 2);

                $lastSeen = $driver->last_heartbeat_at ?: $driver->last_location_at ?: $driver->updated_at;
                $isStale = $lastSeen ? \Illuminate\Support\Carbon::parse($lastSeen)->lt(now()->subSeconds($staleAfter)) : true;
                $onTrip = $activeTrip !== null;

                // Resolve status transitions on every dashboard read so an offline
                // driver appears without waiting for the app to report again.
                // An active trip is never flipped to offline by a connectivity timeout.
                $changed = false;
                $event = null;
                if (! $onTrip) {
                    if ($isStale && in_array($driver->availability, ['online', 'busy'], true)) {
                        $driver->availability = 'offline';
                        $driver->connection_status = 'disconnected';
                        $driver->offline_reason = $driver->offline_reason ?: 'heartbeat_timeout';
                        $changed = true;
                        $event = 'driver.offline';
                    } elseif (! $isStale && $driver->availability === 'offline' && $driver->offline_reason === 'heartbeat_timeout') {
                        // Heartbeat resumed after the 3-minute timeout: restore online.
                        $driver->availability = 'online';
                        $driver->connection_status = 'connected';
                        $driver->offline_reason = null;
                        $changed = true;
                        $event = 'driver.online';
                    }
                } elseif ($driver->availability !== 'busy' || $driver->active_trip_id !== $activeTrip->id) {
                    $driver->availability = 'busy';
                    $driver->active_trip_id = $activeTrip->id;
                    $driver->offline_reason = null;
                    $changed = true;
                    $event = 'availability.changed';
                }
                if ($changed) {
                    $driver->save();
                }

                $availability = $onTrip ? 'on_trip' : ((($driver->availability === 'online' || $driver->availability === 'busy') && !$isStale) ? 'online' : 'offline');
                $connectionStatus = $onTrip ? ($isStale ? 'disconnected' : 'connected') : ($availability === 'online' ? 'connected' : 'disconnected');

                $progressPct = null;
                if ($activeTrip) {
                    $planned = (float) ($activeTrip->distance_km ?? 0);
                    $actual = (float) ($activeTrip->actual_distance_km ?? 0);
                    if ($planned > 0) {
                        $progressPct = max(0, min(99, (int) round(($actual / $planned) * 100)));
                    } elseif (($activeTrip->duration_min ?? 0) > 0 && $activeTrip->started_at) {
                        $elapsed = max(0, now()->diffInMinutes($activeTrip->started_at));
                        $progressPct = max(0, min(99, (int) round(($elapsed / max(1, (int) $activeTrip->duration_min)) * 100)));
                    } else {
                        $progressPct = 0;
                    }
                    if (($activeTrip->status ?? '') === 'completed') $progressPct = 100;
                }

                $payload['onTrip'] = $onTrip;
                $payload['isOnline'] = $availability === 'online';
                $payload['activeTripId'] = $activeTrip?->id;
                $payload['activeTripStatus'] = $activeTrip?->status;
                $payload['activeTripStartedAt'] = $activeTrip?->started_at?->toISOString();
                $payload['activeTripProgressPct'] = $progressPct;
                $payload['tripProgressPct'] = $progressPct;
                $payload['availability'] = $availability;
                $payload['status'] = $availability;
                $payload['connectionStatus'] = $connectionStatus;
                $payload['offlineReason'] = $driver->offline_reason;
                $payload['driverId'] = $driver->id;
                $payload['lastHeartbeatAt'] = $driver->last_heartbeat_at?->toISOString();
                $payload['lastSeenAt'] = $lastSeen ? \Illuminate\Support\Carbon::parse($lastSeen)->toISOString() : null;
                // Privacy: do not expose live GPS coordinates while on an active trip.
                $payload['lastLocationAt'] = $onTrip ? null : ($driver->last_location_at?->toISOString());
                $payload['location'] = $onTrip ? null : $driver->location;

                $this->applyDriverMediaUrls($driver, $payload);

                if ($changed && $centrifugo->enabled()) {
                    try {
                        $channel = $centrifugo->prefix() . ':drivers';
                        $centrifugo->publish($channel, 'availability.changed', $payload);
                        if ($event) {
                            $centrifugo->publish($channel, $event, $payload);
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                }

                return $payload;
            }),
        ]);
    }


    private function missingApprovalRequirements(Driver $driver): array
    {
        $missing = [];
        foreach ([
            'first_name' => 'first name',
            'last_name' => 'last name',
            'phone' => 'phone number',
            'vehicle_model' => 'vehicle model',
            'plate_number' => 'plate number',
            'driving_license_number' => 'driving license number',
        ] as $field => $label) {
            if (trim((string) ($driver->{$field} ?? '')) === '') {
                $missing[] = $label;
            }
        }

        $serviceTypes = array_values(array_filter((array) ($driver->service_types ?? [])));
        if (empty($serviceTypes)) {
            $missing[] = 'service type';
        }

        $requiredDocs = [
            'avatar_url' => 'profile photo',
            'national_id_front_image' => 'national ID front',
            'national_id_back_image' => 'national ID back',
            'driver_license_image' => 'driving license',
            'libre_image' => 'vehicle registration document',
            'car_image' => 'vehicle photo',
        ];

        $hasUpload = function (string $category) use ($driver): bool {
            return \App\Models\DriverUpload::query()
                ->where('used_by_driver_id', $driver->id)
                ->where('category', $category)
                ->exists();
        };

        foreach ($requiredDocs as $column => $label) {
            $path = $driver->{$column};
            $hasPath = is_string($path) && trim($path) !== '';
            $category = match ($column) {
                'avatar_url' => 'profileImage',
                'national_id_front_image' => 'nationalIdFrontImage',
                'national_id_back_image' => 'nationalIdBackImage',
                'driver_license_image' => 'driverLicenseImage',
                'driver_license_back_image' => 'driverLicenseBackImage',
                'libre_image' => 'libreImage',
                'car_image' => 'carImage',
                default => null,
            };
            if (! $hasPath && ! ($category && $hasUpload($category))) {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    private function notifyDriverVerificationChange(Driver $driver, string $status, string $previousStatus, string $note = ''): void
    {
        $name = trim(($driver->first_name ?? '').' '.($driver->last_name ?? '')) ?: ($driver->name ?: 'Driver');

        if ($status === 'approved' && $previousStatus !== 'approved') {
            $category = $driver->approved_ride_category ? strtoupper((string) $driver->approved_ride_category) : null;
            $serviceTypes = array_values(array_filter((array) ($driver->service_types ?? [])));
            $serviceLabel = in_array('ride', $serviceTypes, true)
                ? ($category ? "Ride ({$category})" : 'Ride')
                : (in_array('delivery', $serviceTypes, true) ? 'Delivery' : 'Driver');
            $carType = trim((string) ($driver->approved_car_type ?? ''));
            $carTypeLabel = $carType !== '' ? " ({$carType})" : '';
            $message = "Hello {$name}, your Yeha Ride registration is approved for {$serviceLabel}{$carTypeLabel}. You can go online manually when ready.";
            app(SmsEthiopiaService::class)->send((string) $driver->phone, $message);
            $this->storeDriverNotification($driver, 'Registration approved', $message, 'system', 'success');
            return;
        }

        if ($status === 'rejected') {
            $reason = trim((string) ($driver->rejection_reason ?? $note));
            $message = "Hello {$name}, your Yeha Ride registration was not approved." . ($reason !== '' ? " Reason: {$reason}" : '');
            app(SmsEthiopiaService::class)->send((string) $driver->phone, $message);
            $this->storeDriverNotification($driver, 'Registration rejected', $message, 'system', 'warning');
            return;
        }

        if ($status === 'pending' && $note !== '') {
            $message = "Hello {$name}, please update your Yeha Ride registration documents. {$note}";
            app(SmsEthiopiaService::class)->send((string) $driver->phone, $message);
            $this->storeDriverNotification($driver, 'Document update requested', $message, 'system', 'info');
        }
    }

    private function storeDriverNotification(Driver $driver, string $title, string $body, string $category, string $type): void
    {
        try {
            if (! \Illuminate\Support\Facades\Schema::hasTable('driver_notifications')) {
                return;
            }
            \App\Models\DriverNotification::create([
                'id' => 'ntf_'.Str::lower(Str::random(12)),
                'driver_id' => $driver->id,
                'company_id' => $driver->company_id,
                'title' => $title,
                'body' => $body,
                'category' => $category,
                'type' => $type,
                'data' => ['verificationStatus' => $driver->verification_status],
            ]);
        } catch (\Throwable $e) {
            // Notification must not block approval flow.
            report($e);
        }
    }

    private function applyDriverMediaUrls(Driver $driver, array &$payload): void
    {
        $storage = app(DriverDocumentStorageService::class);
        foreach (['avatarUrl' => 'profileImage', 'carImage' => 'carImage'] as $field => $category) {
            $signed = $storage->signedUrl($driver, $category, true);
            $payload[$field] = $signed ?: (is_string($payload[$field] ?? null) && str_starts_with($payload[$field], '/storage/') ? $payload[$field] : null);
        }
        $docMap = [
            'driverLicenseImage' => 'driverLicenseImage',
            'driverLicenseBackImage' => 'driverLicenseBackImage',
            'libreImage' => 'libreImage',
            'insuranceImage' => 'insuranceImage',
            'nationalIdFrontImage' => 'nationalIdFrontImage',
            'nationalIdBackImage' => 'nationalIdBackImage',
        ];
        foreach ($docMap as $field => $category) {
            $payload[$field] = $storage->signedUrl($driver, $category, true);
            $payload[$field . 'Url'] = $payload[$field];
        }
        $payload['profileImage'] = $payload['avatarUrl'] ?? null;
        $payload['documentReview'] = is_array($driver->document_metadata) ? $driver->document_metadata : (object) [];
    }

    private function driverPayload(Driver $driver): array
    {
        $row = \App\Models\Ride::query()
            ->selectRaw("COUNT(*) as total_trips")
            ->selectRaw("COALESCE(SUM(COALESCE(actual_distance_km, distance_km, 0)), 0) as total_distance_km")
            ->selectRaw("COALESCE(SUM(COALESCE(driver_earnings, 0)), 0) as driver_earnings")
            ->selectRaw("COALESCE(SUM(COALESCE(commission_amount, 0)), 0) as company_earnings")
            ->where('driver_id', $driver->id)
            ->where('status', 'completed')
            ->first();
        $wallet = \App\Models\DriverWallet::where('driver_id', $driver->id)->first();

        $payload = $driver->toApiArray();
        $payload['walletBalance'] = round((float) ($wallet->available_balance ?? $driver->wallet_balance ?? 0), 2);
        $payload['totalTrips'] = (int) ($row->total_trips ?? 0);
        $payload['totalDistanceKm'] = round((float) ($row->total_distance_km ?? 0), 2);
        $payload['driverEarnings'] = round((float) ($row->driver_earnings ?? 0), 2);
        $payload['companyEarnings'] = round((float) ($row->company_earnings ?? 0), 2);

        $latestLocation = \App\Models\DriverLocation::query()
            ->where('driver_id', $driver->id)
            ->first();
        if ($latestLocation) {
            $payload['location'] = [
                'lat' => (float) $latestLocation->latitude,
                'lng' => (float) $latestLocation->longitude,
                'accuracyM' => $latestLocation->accuracy !== null ? (float) $latestLocation->accuracy : null,
                'capturedAt' => optional($latestLocation->recorded_at)->toISOString(),
            ];
            $payload['lastLocationAt'] = optional($latestLocation->last_seen_at)->toISOString();
            $payload['locationRecord'] = [
                'latitude' => (float) $latestLocation->latitude,
                'longitude' => (float) $latestLocation->longitude,
                'accuracy' => $latestLocation->accuracy !== null ? (float) $latestLocation->accuracy : null,
                'recordedAt' => optional($latestLocation->recorded_at)->toISOString(),
                'lastSeenAt' => optional($latestLocation->last_seen_at)->toISOString(),
            ];
        } else {
            // Keep existing legacy payload shape; frontend can still read it.
            $payload['locationRecord'] = null;
        }

        // Never expose private storage paths. Serve photos/docs via short-lived
        // signed URLs for admin previews; identity/licence docs remain private.
        $this->applyDriverMediaUrls($driver, $payload);

        return $payload;
    }
    public function store(Request $request): JsonResponse
    {
        // Normalize phone before validation (supports 09..., 9..., +2510..., etc.)
        if ($request->has('phone')) {
            $request->merge([
                'phone' => EthiopianPhone::normalize((string) $request->input('phone', '')),
            ]);
        }

        $data = $request->validate([
            'firstName' => ['nullable', 'string', 'max:100'],
            'lastName' => ['nullable', 'string', 'max:100'],
            'name' => ['nullable', 'string', 'max:200'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'email' => ['nullable', 'string', 'email', 'max:150'],
            'password' => ['nullable', 'string', 'min:6'],
            'city' => ['nullable', 'string', 'max:100'],
            'avatarUrl' => ['nullable', 'string'],
            'profileImage' => ['nullable', 'file', 'image', 'max:5120'],
            'vehicleBrand' => ['nullable', 'string', 'max:100'],
            'vehicleModel' => ['required', 'string', 'max:150'],
            'vehicleYear' => ['nullable', 'string', 'max:10'],
            'vehicleModelYear' => ['nullable', 'string', 'max:10'],
            'vehicleColor' => ['nullable', 'string', 'max:50'],
            'plateNumber' => ['required', 'string', 'max:50'],
            'drivingLicenseNumber' => ['required', 'string', 'max:100'],
            'vehicleType' => ['sometimes', 'string', 'max:50'],
            'serviceTypes' => ['nullable', 'array'],
            'serviceTypes.*' => ['string', Rule::in(['ride', 'delivery', 'carwash'])],
            'availability' => ['sometimes', 'string'],
            'verificationStatus' => ['sometimes', 'string'],
            'location' => ['nullable', 'array'],
            'documents' => ['sometimes', 'array'],
            'carImage' => ['nullable', 'file', 'image', 'max:5120'],
            'driverLicenseImage' => ['nullable', 'file', 'image', 'max:5120'],
            'driverLicenseBackImage' => ['nullable', 'file', 'image', 'max:5120'],
            'libreImage' => ['nullable', 'file', 'image', 'max:5120'],
            'insuranceImage' => ['nullable', 'file', 'image', 'max:5120'],
            'nationalIdFrontImage' => ['nullable', 'file', 'image', 'max:5120'],
            'nationalIdBackImage' => ['nullable', 'file', 'image', 'max:5120'],
        ]);

        $firstName = trim((string) ($data['firstName'] ?? ''));
        $lastName = trim((string) ($data['lastName'] ?? ''));
        $fullName = trim((string) ($data['name'] ?? ''));
        if ($fullName === '') {
            $fullName = trim($firstName . ' ' . $lastName);
        }
        if ($firstName === '' && $fullName !== '') {
            $parts = preg_split('/\s+/', $fullName, 2);
            $firstName = $parts[0] ?? '';
            $lastName = $parts[1] ?? '';
        }

        $vehicleModel = trim((string) ($data['vehicleModel'] ?? ''));
        $brand = trim((string) ($data['vehicleBrand'] ?? ''));
        $year = trim((string) ($data['vehicleYear'] ?? $data['vehicleModelYear'] ?? ''));
        if ($brand !== '' && stripos($vehicleModel, $brand) !== 0) {
            $vehicleModel = trim($brand . ' ' . $vehicleModel . ' ' . $year);
        } elseif ($year !== '' && !str_contains($vehicleModel, $year)) {
            $vehicleModel = trim($vehicleModel . ' ' . $year);
        }
        $city = trim((string) ($data['city'] ?? 'Mekelle')) ?: 'Mekelle';

        $driverId = 'drv_' . Str::lower(Str::random(10));
        $registrationId = 'reg_' . Str::lower(Str::random(12));
        $storage = app(DriverDocumentStorageService::class);
        $tokenHash = hash('sha256', Str::random(40));
        $fileMap = [
            'profileImage' => 'avatar_url',
            'carImage' => 'car_image',
            'driverLicenseImage' => 'driver_license_image',
            'driverLicenseBackImage' => 'driver_license_back_image',
            'libreImage' => 'libre_image',
            'insuranceImage' => 'insurance_image',
            'nationalIdFrontImage' => 'national_id_front_image',
            'nationalIdBackImage' => 'national_id_back_image',
        ];
        $storedPaths = [];
        foreach ($fileMap as $category => $column) {
            if (!$request->hasFile($category)) continue;
            $result = $storage->storeTemp($request->file($category), $category, $registrationId, $tokenHash, $driverId);
            $upload = $result['upload'];
            $upload->used_by_driver_id = $driverId;
            $upload->used_at = now();
            $upload->save();
            $storedPaths[$column] = $upload->path; // temp until approval promotes
        }

        $driver = Driver::create([
            'id' => $driverId,
            'registration_id' => $registrationId,
            'company_id' => $this->tenantId($request) ?? $request->user()->company_id,
            'first_name' => $firstName ?: null,
            'last_name' => $lastName ?: null,
            'name' => $fullName ?: ($data['phone']),
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'password' => !empty($data['password']) ? \Illuminate\Support\Facades\Hash::make($data['password']) : null,
            'avatar_url' => $storedPaths['avatar_url'] ?? ($data['avatarUrl'] ?? null),
            'car_image' => $storedPaths['car_image'] ?? null,
            'driver_license_image' => $storedPaths['driver_license_image'] ?? null,
            'driver_license_back_image' => $storedPaths['driver_license_back_image'] ?? null,
            'libre_image' => $storedPaths['libre_image'] ?? null,
            'national_id_front_image' => $storedPaths['national_id_front_image'] ?? null,
            'national_id_back_image' => $storedPaths['national_id_back_image'] ?? null,
            'vehicle_model' => $vehicleModel ?: $data['vehicleModel'],
            'vehicle_color' => $data['vehicleColor'] ?? 'Black',
            'plate_number' => $data['plateNumber'],
            'driving_license_number' => $data['drivingLicenseNumber'] ?? null,
            'vehicle_type' => $data['vehicleType'] ?? 'sedan',
            'service_types' => $data['serviceTypes'] ?? ['ride'],
            'availability' => $data['availability'] ?? 'offline',
            'verification_status' => $data['verificationStatus'] ?? 'pending',
            'location' => $data['location'] ?? ['lat' => 13.4967, 'lng' => 39.4753, 'address' => $city],
            'last_location_at' => now(),
            'rating' => 5.0,
            'total_rides' => 0,
            'earnings_today' => 0,
            'wallet_balance' => 0,
            'complaints_count' => 0,
            'joined_at' => now()->toDateString(),
            'documents' => $data['documents'] ?? [],
        ]);

        return response()->json($this->driverPayload($driver), 201);
    }

    public function updateVerification(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'verificationStatus' => ['required', 'in:approved,pending,rejected,suspended'],
            'approvedRideCategory' => ['nullable', 'string', 'in:economy,comfort,electric,xl'],
            'approvedCarType' => ['nullable', 'string', 'max:100'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'rejectionReason' => ['nullable', 'string', 'max:1000'],
            'verificationNote' => ['nullable', 'string', 'max:1000'],
            'requestedDocumentCategories' => ['nullable', 'array'],
            'requestedDocumentCategories.*' => ['string', 'in:profileImage,nationalIdFrontImage,nationalIdBackImage,driverLicenseImage,driverLicenseBackImage,libreImage,insuranceImage,carImage'],
        ]);

        $driver = Driver::findOrFail($id);
        $previousStatus = $driver->verification_status;
        $nextStatus = $data['verificationStatus'];
        $serviceTypes = array_values(array_filter((array) ($driver->service_types ?? [])));
        $isRideDriver = in_array('ride', $serviceTypes, true);
        $isDeliveryOnly = ! $isRideDriver && in_array('delivery', $serviceTypes, true);
        $note = trim((string) ($data['verificationNote'] ?? $data['reason'] ?? ''));
        $requestedChanges = $data['requestedDocumentCategories'] ?? null;
        $rejectionReason = trim((string) ($data['rejectionReason'] ?? ''));

        if ($nextStatus === 'approved') {
            if ($isRideDriver) {
                $category = $data['approvedRideCategory'] ?? $driver->approved_ride_category;
                if (! $category) {
                    return response()->json([
                        'ok' => false,
                        'message' => 'Select a ride category before approving a ride driver.',
                    ], 422);
                }
                if ($category === 'xl') {
                    return response()->json([
                        'ok' => false,
                        'message' => 'Yeha XL is coming soon and cannot be approved until activated.',
                    ], 422);
                }
                $driver->approved_ride_category = $category;
                $carType = trim((string) ($data['approvedCarType'] ?? ''));
                if ($carType !== '') {
                    $driver->approved_car_type = $carType;
                }
            } elseif ($isDeliveryOnly) {
                // Delivery drivers do not get a ride category.
                $driver->approved_ride_category = null;
            }

            $missing = $this->missingApprovalRequirements($driver);
            if (! empty($missing)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Cannot approve driver until required information and documents are complete.',
                    'missing' => $missing,
                ], 422);
            }
        }

        $driver->verification_status = $nextStatus;
        $driver->verification_note = $note !== '' ? $note : null;
        $driver->rejection_reason = $nextStatus === 'rejected'
            ? ($rejectionReason !== '' ? $rejectionReason : ($note !== '' ? $note : null))
            : null;
        $driver->requested_document_categories = $requestedChanges;
        if ($nextStatus === 'approved') {
            $driver->verified_at = now();
            $driver->availability = 'offline'; // driver goes online manually
        }
        if (in_array($nextStatus, ['suspended', 'rejected'], true)) {
            $driver->availability = 'offline';
        }
        if ($nextStatus === 'pending') {
            // Keep current availability as-is/offline; requested-correction state.
            if ($driver->availability !== 'offline') {
                $driver->availability = 'offline';
            }
        }

        $driver->save();
        $driver = $driver->fresh();

        if ($nextStatus === 'approved') {
            // Promote temp uploads into permanent private storage only after
            // admin approval. The promotion is idempotent and transaction-safe.
            app(DriverDocumentStorageService::class)->promoteApproved($driver);
            $driver = $driver->fresh();
        }

        $this->notifyDriverVerificationChange($driver, $nextStatus, $previousStatus, $note);

        return response()->json($this->driverPayload($driver));
    }

    public function updateAvailability(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'availability' => ['required', 'in:online,busy,offline'],
        ]);

        $driver = Driver::findOrFail($id);
        $driver->availability = $data['availability'];
        $driver->last_location_at = now();
        $driver->save();

        return response()->json($this->driverPayload($driver->fresh()));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $driver = Driver::findOrFail($id);
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'firstName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'lastName' => ['sometimes', 'nullable', 'string', 'max:100'],
            'name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'phone' => ['sometimes', 'required', 'string', new EthiopianPhone],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:150'],
            'vehicleModel' => ['sometimes', 'required', 'string', 'max:150'],
            'vehicleColor' => ['sometimes', 'nullable', 'string', 'max:50'],
            'plateNumber' => ['sometimes', 'required', 'string', 'max:50'],
            'drivingLicenseNumber' => ['sometimes', 'nullable', 'string', 'max:100'],
            'serviceTypes' => ['sometimes', 'nullable', 'array'],
            'serviceTypes.*' => ['string', Rule::in(['ride', 'delivery', 'carwash'])],
        ]);

        $map = [
            'firstName' => 'first_name',
            'lastName' => 'last_name',
            'name' => 'name',
            'phone' => 'phone',
            'email' => 'email',
            'vehicleModel' => 'vehicle_model',
            'vehicleColor' => 'vehicle_color',
            'plateNumber' => 'plate_number',
            'drivingLicenseNumber' => 'driving_license_number',
            'serviceTypes' => 'service_types',
        ];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $data)) $driver->{$col} = $data[$in];
        }
        $first = $driver->first_name ?: '';
        $last = $driver->last_name ?: '';
        $full = trim($first . ' ' . $last);
        if ($full !== '') $driver->name = $full;
        $driver->save();

        return response()->json($this->driverPayload($driver->fresh()));
    }

    public function destroy(string $id): JsonResponse
    {
        $driver = Driver::findOrFail($id);

        // Respect retention requirements: do not delete drivers that still have
        // business records (rides/payments/wallet/commission history). Suspend or
        // reject them instead; document files must remain consistent with those records.
        $hasBusinessRecords = $driver->rides()->exists();
        foreach ([
            ['driver_wallet_transactions', 'driver_id'],
            ['wallet_transactions', 'driver_id'],
            ['driver_commissions', 'driver_id'],
            ['payments', 'driver_id'],
            ['payouts', 'driver_id'],
        ] as [$table, $column]) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, $column)
                && DB::table($table)->where($column, $driver->id)->exists()) {
                $hasBusinessRecords = true;
                break;
            }
        }

        if ($hasBusinessRecords) {
            return response()->json([
                'ok' => false,
                'message' => 'Driver has trip or financial records and cannot be permanently deleted. Suspend the account instead.',
            ], 409);
        }

        DB::transaction(function () use ($driver) {
            app(DriverDocumentStorageService::class)->deleteDriverFiles($driver);
            $driver->delete();
        });

        return response()->json(['ok' => true]);
    }
}


