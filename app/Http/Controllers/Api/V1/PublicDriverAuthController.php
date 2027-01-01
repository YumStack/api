<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverRegistrationToken;
use App\Rules\EthiopianPhone;
use App\Services\DriverDocumentStorageService;
use App\Services\SmsEthiopiaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class PublicDriverAuthController extends Controller
{
    public function register(Request $request, DriverDocumentStorageService $storage): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }

        $data = $request->validate([
            'firstName' => ['required', 'string', 'max:100'],
            'lastName' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'email' => ['nullable', 'string', 'email', 'max:150'],
            'profileImage' => ['nullable', 'file', 'image', 'max:5120'],
            'vehicleModel' => ['required', 'string', 'max:150'],
            'vehicleColor' => ['nullable', 'string', 'max:50'],
            'plateNumber' => ['required', 'string', 'max:50'],
            'drivingLicenseNumber' => ['required', 'string', 'max:100'],
            'vehicleType' => ['sometimes', 'string', 'max:50'],
            'serviceTypes' => ['required', 'array', 'min:1'],
            'serviceTypes.*' => ['string', Rule::in(['ride', 'delivery', 'carwash'])],
            'carImage' => ['nullable', 'file', 'image', 'max:5120'],
            'driverLicenseImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'driverLicenseBackImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'libreImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'insuranceImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'nationalIdFrontImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'nationalIdBackImage' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'city' => ['nullable', 'string', 'max:100'],
            'password' => ['nullable', 'string', 'min:6'],
            'upload_token' => ['nullable', 'string', 'min:16', 'max:128'],
            'registration_id' => ['nullable', 'string', 'max:64'],
            'registration_token' => ['nullable', 'string', 'min:16', 'max:128'],
            'upload_ids' => ['nullable'], // JSON string or array
        ]);

        $existing = Driver::where('phone', $data['phone'])->first();

        $registrationToken = (string) ($data['registration_token'] ?? $data['upload_token'] ?? '');
        $registrationId = (string) ($data['registration_id'] ?? '');
        $tokenHash = $registrationToken !== '' ? hash('sha256', $registrationToken) : null;
        $session = null;
        if ($registrationId !== '' && $tokenHash !== null) {
            $session = DriverRegistrationToken::where('id', $registrationId)
                ->where('token_hash', $tokenHash)
                ->first();
            if (! $session || $session->expires_at?->isPast()) {
                abort(401, 'Invalid or expired registration session. Restart registration.');
            }
            if ($session->phone !== $data['phone']) {
                abort(403, 'Registration session does not belong to this phone number.');
            }
        } elseif ($tokenHash !== null) {
            // Legacy STEP 1 flow: deterministic registration id from upload token.
            $registrationId = 'reg_'.substr($tokenHash, 0, 24);
        }

        $fullName = trim($data['firstName'].' '.$data['lastName']);
        $defaultCompanyId = \App\Models\Company::query()->value('id');
        $payload = [
            'company_id' => $existing?->company_id ?? ($defaultCompanyId ?: 'comp_yeha'),
            'first_name' => $data['firstName'],
            'last_name' => $data['lastName'],
            'name' => $fullName,
            'phone' => $data['phone'],
            'email' => $data['email'] ?? null,
            'vehicle_model' => $data['vehicleModel'],
            'vehicle_color' => $data['vehicleColor'] ?? 'N/A',
            'plate_number' => $data['plateNumber'],
            'driving_license_number' => $data['drivingLicenseNumber'],
            'vehicle_type' => $data['vehicleType'] ?? 'sedan',
            'service_types' => $data['serviceTypes'],
            'verification_status' => 'pending',
            'availability' => 'offline',
            'location' => ['lat' => 13.4967, 'lng' => 39.4753, 'address' => ($data['city'] ?? 'Mekelle')],
            'last_location_at' => now(),
            'joined_at' => $existing?->joined_at ?? now()->toDateString(),
            'documents' => [],
            'registration_id' => $registrationId !== '' ? $registrationId : $existing?->registration_id,
            'registration_token_hash' => $tokenHash ?? $existing?->registration_token_hash,
        ];
        if (! empty($data['password'])) {
            $payload['password'] = Hash::make($data['password']);
        }

        // Legacy direct multipart uploads (kept for backward compatibility, but
        // processed through the private storage service rather than public disk).
        foreach ([
            'profileImage', 'carImage', 'driverLicenseImage', 'driverLicenseBackImage',
            'libreImage', 'nationalIdFrontImage', 'nationalIdBackImage',
        ] as $input) {
            if ($request->hasFile($input)) {
                // Direct uploads are stored in temp and claimed below using the
                // same token/registration id that owns them.
                if ($tokenHash === null || $registrationId === '') {
                    abort(422, 'upload_token or registration session is required for file uploads.');
                }
                $storage->storeTemp(
                    $request->file($input),
                    $input,
                    $registrationId,
                    $tokenHash,
                    $existing?->id,
                );
            }
        }

        $uploadIds = $this->parseUploadIds($data['upload_ids'] ?? null);

        $driver = DB::transaction(function () use ($existing, $payload, $uploadIds, $registrationId, $tokenHash, $session, $storage) {
            if ($existing) {
                $existing->fill($payload);
                $existing->save();
                $driver = $existing->fresh();
            } else {
                $payload['id'] = 'drv_'.Str::lower(Str::random(10));
                $payload['rating'] = 5.0;
                $payload['total_rides'] = 0;
                $payload['earnings_today'] = 0;
                $payload['wallet_balance'] = 0;
                $payload['complaints_count'] = 0;
                $driver = Driver::create($payload);
            }

            if ($session) {
                $session->driver_id = $driver->id;
                $session->save();
            }

            if ($registrationId !== '' && $tokenHash !== null) {
                $storage->claimRegistrationUploads($driver, $registrationId, $tokenHash, $uploadIds ?: null);
                $driver = $driver->fresh();
            }

            return $driver;
        });

        return response()->json([
            'ok' => true,
            'message' => 'Registration submitted. Waiting for admin approval.',
            'driver' => $this->driverPayload($driver),
            // Pending drivers still need a token so the app can poll their own
            // verification status without falling back to phone matching.
            'token' => $this->issueToken($driver),
        ], 201);
    }

    private function parseUploadIds(mixed $value): array
    {
        if (is_array($value)) return $value;
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) return $decoded;
        }
        return [];
    }

    private function driverPayload(Driver $driver): array
    {
        $payload = $driver->toApiArray();
        $storage = app(DriverDocumentStorageService::class);
        foreach (['avatarUrl' => 'profileImage', 'carImage' => 'carImage'] as $field => $category) {
            $signed = $storage->signedUrl($driver, $category);
            if ($signed !== null) {
                $payload[$field] = $signed;
            }
        }
        // Do not expose private identity/licence document paths as public URLs.
        foreach (['driverLicenseImage', 'driverLicenseBackImage', 'libreImage', 'nationalIdFrontImage', 'nationalIdBackImage'] as $field) {
            if (! empty($payload[$field])) {
                $payload[$field] = null;
            }
        }
        return $payload;
    }

    public function sendOtp(Request $request, SmsEthiopiaService $sms): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'purpose' => ['nullable', 'string', 'max:30'],
        ]);

        $purpose = $data['purpose'] ?? 'login';
        $otp = (string) random_int(100000, 999999);
        $key = $this->otpKey($data['phone'], $purpose);
        Cache::put($key, [
            'hash' => Hash::make($otp),
            'attempts' => 0,
        ], now()->addMinutes(5));

        $message = "Yeha Ride code: {$otp}. Valid for 5 minutes.";
        $result = $sms->send($data['phone'], $message);
        $sent = (bool) ($result['sent'] ?? false);

        $payload = [
            'ok' => true,
            'message' => $sent ? 'OTP sent.' : 'OTP generated.',
            'sent' => $sent,
            'expiresInSeconds' => 300,
        ];

        if (!$sent && config('app.debug')) {
            $payload['devCode'] = $otp;
        }

        return response()->json($payload);
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'code' => ['required', 'string', 'size:6'],
            'purpose' => ['nullable', 'string', 'max:30'],
        ]);

        $purpose = $data['purpose'] ?? 'login';
        $key = $this->otpKey($data['phone'], $purpose);
        $record = Cache::get($key);
        if (!$record) {
            return response()->json(['ok' => false, 'message' => 'OTP expired. Please request a new code.'], 422);
        }
        if (($record['attempts'] ?? 0) >= 5) {
            Cache::forget($key);
            return response()->json(['ok' => false, 'message' => 'Too many attempts. Request a new code.'], 429);
        }
        if (!Hash::check($data['code'], $record['hash'])) {
            $record['attempts'] = ($record['attempts'] ?? 0) + 1;
            Cache::put($key, $record, now()->addMinutes(5));
            return response()->json(['ok' => false, 'message' => 'Invalid OTP code.'], 422);
        }

        Cache::forget($key);

        $driver = Driver::where('phone', $data['phone'])->first();
        if (!$driver) {
            return response()->json([
                'ok' => true,
                'registered' => false,
                'message' => 'Phone verified. Please complete registration.',
                'driver' => null,
            ]);
        }

        if ($purpose === 'first_login') {
            $driver->forceFill(['first_login_verified_at' => now()])->save();
            $driver = $driver->fresh();
        }

        return response()->json([
            'ok' => true,
            'registered' => true,
            'verified' => true,
            'message' => $purpose === 'first_login' ? 'Phone verified. Welcome to Yeha Ride.' : 'Login successful.',
            'token' => $this->issueToken($driver),
            'driver' => $this->driverPayload($driver),
        ]);
    }

    public function checkPhone(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate(['phone' => ['required', 'string', new EthiopianPhone]]);
        $driver = Driver::where('phone', $data['phone'])->first();
        return response()->json([
            'ok' => true,
            'registered' => (bool) $driver,
            'hasPassword' => (bool) ($driver?->password),
            'driver' => $driver ? $this->driverPayload($driver) : null,
        ]);
    }

    public function login(Request $request, SmsEthiopiaService $sms): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'password' => ['required', 'string', 'min:6'],
        ]);
        $driver = Driver::where('phone', $data['phone'])->first();
        if (!$driver) {
            return response()->json(['ok' => false, 'message' => 'Account not found. Please register.'], 404);
        }
        if (!$driver->password || !Hash::check($data['password'], $driver->password)) {
            return response()->json(['ok' => false, 'message' => 'Incorrect password.'], 422);
        }

        // First approved login: require OTP verification before issuing a session.
        if (($driver->verification_status ?? 'pending') === 'approved' && !$driver->first_login_verified_at) {
            $otp = (string) random_int(100000, 999999);
            $key = $this->otpKey($data['phone'], 'first_login');
            Cache::put($key, ['hash' => Hash::make($otp), 'attempts' => 0], now()->addMinutes(5));
            $result = $sms->send($data['phone'], "Yeha Ride code: {$otp}. Valid for 5 minutes.");
            $sent = (bool) ($result['sent'] ?? false);
            $payload = [
                'ok' => true,
                'requiresOtp' => true,
                'purpose' => 'first_login',
                'phone' => $data['phone'],
                'message' => $sent
                    ? 'For your security, enter the verification code sent to your phone.'
                    : 'For your security, verify your phone to complete first login.',
                'sent' => $sent,
                'expiresInSeconds' => 300,
            ];
            if (!$sent && config('app.debug')) {
                $payload['devCode'] = $otp;
            }
            return response()->json($payload);
        }

        return response()->json([
            'ok' => true,
            'message' => 'Login successful.',
            'token' => $this->issueToken($driver),
            'driver' => $this->driverPayload($driver),
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        if ($request->has('phone')) {
            $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        }
        $data = $request->validate([
            'phone' => ['required', 'string', new EthiopianPhone],
            'code' => ['required', 'string', 'size:6'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);
        $key = $this->otpKey($data['phone'], 'reset_password');
        $record = Cache::get($key);
        if (!$record || !Hash::check($data['code'], $record['hash'])) {
            return response()->json(['ok' => false, 'message' => 'Invalid or expired OTP code.'], 422);
        }
        $driver = Driver::where('phone', $data['phone'])->first();
        if (!$driver) {
            return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        }
        $driver->password = Hash::make($data['password']);
        $driver->save();
        Cache::forget($key);
        return response()->json(['ok' => true, 'message' => 'Password updated successfully.', 'driver' => $this->driverPayload($driver->fresh())]);
    }

    public function profile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver_id' => ['required', 'string'],
            'phone' => ['required', 'string', new EthiopianPhone],
        ]);
        $phone = EthiopianPhone::normalize($data['phone']);
        $driver = $this->authorizeDriver($request, $data['driver_id'], $phone);
        if (!$driver) return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        return response()->json(['ok' => true, 'driver' => $driver->toApiArray()]);
    }

    /**
     * Updates the driver-controlled parts of a profile. Name, phone, email and
     * city are intentionally owned by operations staff, so the app only sends
     * the emergency-contact block (name + phone + relationship).
     */
    public function updateProfile(Request $request): JsonResponse
    {
        if ($request->has('phone')) $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        if ($request->filled('emergencyContactPhone')) $request->merge(['emergencyContactPhone' => EthiopianPhone::normalize((string) $request->input('emergencyContactPhone', ''))]);
        if ($request->has('emergencyContactPhone') && !$request->filled('emergencyContactPhone')) $request->merge(['emergencyContactPhone' => null]);
        $data = $request->validate([
            'driver_id' => ['required', 'string'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'emergencyContactName' => ['nullable', 'string', 'max:120'],
            'emergencyContactPhone' => ['nullable', 'string', new EthiopianPhone],
            'emergencyContactRelation' => ['nullable', 'string', 'max:60'],
        ]);
        $driver = $this->authorizeDriver($request, $data['driver_id'], $data['phone']);
        if (!$driver) return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        $map = [
            'emergencyContactName' => 'emergency_contact_name',
            'emergencyContactPhone' => 'emergency_contact_phone',
            'emergencyContactRelation' => 'emergency_contact_relation',
        ];
        foreach ($map as $in => $col) {
            if (array_key_exists($in, $data)) $driver->{$col} = $data[$in] === '' ? null : $data[$in];
        }
        $driver->save();
        return response()->json(['ok' => true, 'message' => 'Profile updated.', 'driver' => $this->driverPayload($driver->fresh())]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        if ($request->has('phone')) $request->merge(['phone' => EthiopianPhone::normalize((string) $request->input('phone', ''))]);
        $data = $request->validate([
            'driver_id' => ['required', 'string'],
            'phone' => ['required', 'string', new EthiopianPhone],
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ]);
        $driver = $this->authorizeDriver($request, $data['driver_id'], $data['phone']);
        if (!$driver) return response()->json(['ok' => false, 'message' => 'Account not found.'], 404);
        if (!$driver->password || !Hash::check($data['current_password'], $driver->password)) {
            return response()->json(['ok' => false, 'message' => 'Current password is incorrect.'], 422);
        }
        $driver->password = Hash::make($data['password']);
        $driver->save();
        return response()->json(['ok' => true, 'message' => 'Password changed successfully.']);
    }

    /**
     * Issues a per-driver API token. Only the hash is stored, so a database
     * leak does not expose usable bearer tokens.
     */
    private function issueToken(Driver $driver): string
    {
        $token = Str::random(64);
        $driver->api_token_hash = hash('sha256', $token);
        if (Schema::hasColumn('drivers', 'api_token_expires_at')) {
            $driver->api_token_expires_at = now()->addDays((int) config('auth.driver_token_ttl_days', 30));
        }
        $driver->save();

        return $token;
    }

    /**
     * Authorizes a driver-scoped request. New sessions send a bearer token; the
     * id + phone pair remains a backward-compatible fallback for older builds.
     */
    private function authorizeDriver(Request $request, string $driverId, string $phone): ?Driver
    {
        $token = $request->bearerToken();
        if ($token !== null && $token !== '') {
            $driver = Driver::where('id', $driverId)
                ->where('api_token_hash', hash('sha256', $token))
                ->first();
            if (! $driver) {
                return null;
            }
            if (Schema::hasColumn('drivers', 'api_token_expires_at')
                && $driver->api_token_expires_at !== null
                && $driver->api_token_expires_at->isPast()) {
                return null;
            }

            return $driver;
        }

        $driver = Driver::where('id', $driverId)->first();

        return $driver && ! $driver->api_token_hash && $driver->phone === $phone ? $driver : null;
    }

    private function otpKey(string $phone, string $purpose): string
    {
        return 'otp:' . $purpose . ':' . preg_replace('/\D+/', '', $phone);
    }
}
