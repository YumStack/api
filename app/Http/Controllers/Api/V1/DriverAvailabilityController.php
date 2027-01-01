<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\Ride;
use App\Services\CentrifugoService;
use App\Services\YehaCacheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DriverAvailabilityController extends Controller
{
    public function show(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        $driver = $this->freshen($driver->id, $centrifugo);

        return response()->json(['data' => $this->payload($driver, $centrifugo)]);
    }

    public function config(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        $driver = $this->freshen($request->attributes->get('driver')->id, $centrifugo);

        return response()->json([
            'data' => array_merge($centrifugo->configForClient(), [
                'clientId' => 'driver:' . $driver->id,
                'driver' => $this->payload($driver, $centrifugo),
            ]),
        ]);
    }

    public function token(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        $driver = $this->freshen($request->attributes->get('driver')->id, $centrifugo);

        if (! $centrifugo->enabled()) {
            return response()->json(['ok' => false, 'message' => 'Realtime is not configured.'], 503);
        }

        $clientId = 'driver:' . $driver->id;
        $driverChannel = $centrifugo->prefix() . ':driver:' . $driver->id;

        return response()->json([
            'data' => [
                'connectionToken' => $centrifugo->generateConnectionToken($clientId),
                'subscriptionTokens' => $centrifugo->subscriptionTokens($clientId, [$driverChannel]),
                'clientId' => $clientId,
                'channel' => $driverChannel,
                'channels' => [
                    'driver' => $driverChannel,
                ],
            ],
        ]);
    }

    public function adminConfig(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        $user = $request->user();
        $clientId = 'admin:' . ($user?->id ?? 'dashboard');
        return response()->json([
            'data' => array_merge($centrifugo->configForClient(), [
                'clientId' => $clientId,
            ]),
        ]);
    }

    public function adminToken(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        if (! $centrifugo->enabled()) {
            return response()->json(['ok' => false, 'message' => 'Realtime is not configured.'], 503);
        }
        $user = $request->user();
        $clientId = 'admin:' . ($user?->id ?? 'dashboard');
        $driversChannel = $centrifugo->prefix() . ':drivers';
        $dispatchChannel = $centrifugo->prefix() . ':dispatch';

        return response()->json([
            'data' => [
                'connectionToken' => $centrifugo->generateConnectionToken($clientId),
                'subscriptionTokens' => $centrifugo->subscriptionTokens(
                    $clientId,
                    [$driversChannel, $dispatchChannel]
                ),
                'clientId' => $clientId,
                'channels' => [
                    'drivers' => $driversChannel,
                    'dispatch' => $dispatchChannel,
                ],
            ],
        ]);
    }

    public function update(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        $driver = $request->attributes->get('driver');

        $data = $request->validate([
            'availability' => ['required', 'in:online,offline,busy'],
            // Monotonic per-app intent counter; protects against a delayed ONLINE
            // request arriving after a newer OFFLINE decision.
            'intentSeq' => ['nullable', 'integer', 'min:1'],
            'expectedVersion' => ['nullable', 'integer', 'min:0'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracyM' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'heading' => ['nullable', 'numeric', 'between:-360,360'],
            'speedKph' => ['nullable', 'numeric', 'min:0', 'max:400'],
        ]);

        $result = DB::transaction(function () use ($driver, $data) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $activeTrip = $this->activeTrip($driver->id);
            $requested = $data['availability'];
            $intentSeq = (int) ($data['intentSeq'] ?? 0);
            $fresh = $driver->fresh();

            if ($intentSeq > 0 && $intentSeq <= (int) $driver->last_intent_seq) {
                return ['stale' => true, 'driver' => $fresh];
            }

            // Legacy clients without intentSeq cannot override a newer manual
            // OFFLINE decision with an ONLINE request carrying an older version.
            $expectedVersion = isset($data['expectedVersion']) ? (int) $data['expectedVersion'] : null;
            if ($requested === 'online'
                && $expectedVersion !== null
                && $expectedVersion < (int) $driver->availability_version
                && ! $activeTrip
                && $driver->offline_reason === 'manual') {
                return ['stale' => true, 'driver' => $fresh];
            }

            if ($activeTrip && $requested === 'offline') {
                return ['error' => response()->json([
                    'ok' => false,
                    'code' => 'ACTIVE_TRIP',
                    'message' => 'You have an active trip. Complete or cancel the trip before going offline.',
                ], 409), 'driver' => $fresh];
            }

            $before = $this->decisionSignature($driver);

            if ($activeTrip) {
                // On-trip drivers stay on_trip in MySQL. Keep their online intent so
                // they can be restored after trip completion/reconnect if needed.
                $driver->online_intent = true;
                $driver->availability = 'busy';
                $driver->connection_status = 'connected';
                $driver->active_trip_id = $activeTrip->id;
                $driver->offline_reason = null;
            } elseif ($requested === 'offline') {
                // Only explicit driver action marks the driver offline.
                $driver->online_intent = false;
                $driver->availability = 'offline';
                $driver->connection_status = 'disconnected';
                $driver->active_trip_id = null;
                $driver->offline_reason = 'manual';
            } else {
                // online/busy requested while no active trip => online (available)
                $driver->online_intent = true;
                $driver->availability = 'online';
                $driver->connection_status = 'connected';
                $driver->active_trip_id = null;
                $driver->offline_reason = null;
            }

            // Do not expose live GPS to general availability/list channel while on trip.
            if (! $activeTrip) {
                $this->applyLocation($driver, $data);
            }
            $driver->last_heartbeat_at = now();
            $driver->last_seen_at = now();
            if ($intentSeq > 0) {
                $driver->last_intent_seq = $intentSeq;
            }
            $changed = $this->decisionSignature($driver) !== $before;
            if ($changed) {
                $driver->availability_version = (int) $driver->availability_version + 1;
            }
            $driver->save();

            return ['driver' => $driver->fresh(), 'changed' => $changed];
        });

        if (isset($result['stale'])) {
            return response()->json([
                'ok' => false,
                'code' => 'STALE_AVAILABILITY_INTENT',
                'message' => 'A newer availability decision was already applied.',
                'data' => $this->payload($result['driver'], $centrifugo),
            ], 409);
        }
        if (isset($result['error'])) {
            return $result['error'];
        }

        $cache = app(YehaCacheService::class);
        try {
            // Idempotent repeat of the same decision refreshes Redis presence TTL
            // without re-broadcasting or bumping the version.
            $cache->cacheDriverState($result['driver']);
        } catch (\Throwable $e) {}

        $payload = $this->payload($result['driver'], $centrifugo);
        try {
            if (! empty($result['changed'])) {
                $cache->invalidateDashboardStats($result['driver']->company_id);
                $this->publish($centrifugo, $result['driver'], $payload, 'availability.changed');
                $presenceEvent = match ($result['driver']->availability) {
                    'online' => 'driver.online',
                    'busy' => 'driver.on_trip',
                    default => 'driver.offline',
                };
                $this->publish($centrifugo, $result['driver'], $payload, $presenceEvent);
            }
        } catch (\Throwable $e) {}

        return response()->json(['data' => $payload]);
    }

    public function heartbeat(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        $driver = $request->attributes->get('driver');

        $data = $request->validate([
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
            'accuracyM' => ['nullable', 'numeric', 'min:0', 'max:5000'],
            'heading' => ['nullable', 'numeric', 'between:-360,360'],
            'speedKph' => ['nullable', 'numeric', 'min:0', 'max:400'],
            'availability' => ['nullable', 'in:online,offline,busy'],
            // connection status from client is informational only; server is authority.
            'connectionStatus' => ['nullable', 'string', 'max:30'],
        ]);

        $result = DB::transaction(function () use ($driver, $data, $centrifugo) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $activeTrip = $this->activeTrip($driver->id);
            $before = $this->decisionSignature($driver);
            $previousConnection = $driver->connection_status;
            $previousHeartbeat = $driver->last_heartbeat_at;
            // Defer version bump until the final decision so stale-timeout recovery
            // counts as one canonical transition, not two.
            $driver = $this->freshenLocked($driver, $activeTrip, true);

            // Never store/publish live GPS to the general availability/driver-list
            // channel during an active trip. Active trip tracking uses the trip
            // tracking endpoint/service instead.
            if (! $activeTrip) {
                $this->applyLocation($driver, $data);
            }

            if ($activeTrip) {
                // On-trip is authoritative: connection/app loss never ends the trip.
                $driver->online_intent = true;
                $driver->availability = 'busy';
                $driver->connection_status = 'connected';
                $driver->active_trip_id = $activeTrip->id;
                $driver->offline_reason = null;
            } elseif (! $driver->online_intent
                || $driver->offline_reason === 'manual'
                || ($driver->availability === 'offline' && $driver->offline_reason !== 'heartbeat_timeout')) {
                // Explicit manual offline is sticky: only the driver can undo it.
                $driver->online_intent = false;
                $driver->availability = 'offline';
                $driver->connection_status = 'disconnected';
                $driver->active_trip_id = null;
                $driver->offline_reason = $driver->offline_reason ?: 'manual';
            } else {
                // Online intent persists across app kills/network loss. A heartbeat
                // proves the app is reachable again, so restore connected state.
                $driver->online_intent = true;
                $driver->availability = 'online';
                $driver->connection_status = 'connected';
                $driver->active_trip_id = null;
                $driver->offline_reason = null;
            }

            $changed = $this->decisionSignature($driver) !== $before;
            $locationChanged = $driver->isDirty('location') || $driver->isDirty('last_location_at');
            // Redis presence (SETEX ~150s) is refreshed on EVERY heartbeat.
            // MySQL heartbeat timestamps are durable writes only when the state or
            // location changed, or once per half of the stale window (~90s).
            $mysqlHeartbeatDue = ! $previousHeartbeat instanceof Carbon
                || $previousHeartbeat->lt(now()->subSeconds(max(30, (int) floor($this->staleAfterSeconds() / 2))));
            if ($changed || $locationChanged || $mysqlHeartbeatDue) {
                $driver->last_heartbeat_at = now();
                $driver->last_seen_at = now();
            }
            if ($changed) {
                $driver->availability_version = (int) $driver->availability_version + 1;
            }
            if ($changed || $locationChanged || $mysqlHeartbeatDue) {
                $driver->save();
            }
            $fresh = $driver->fresh();
            return [
                'payload' => $this->payload($fresh, $centrifugo),
                'recovered' => $previousConnection !== 'connected' && $fresh->connection_status === 'connected',
                'changed' => $changed,
            ];
        });

        $fresh = Driver::find($driver->id);
        $payload = $result['payload'];

        try {
            if ($fresh) {
                $cache = app(YehaCacheService::class);
                // Refresh authoritative Redis presence TTL; NO heartbeat broadcast.
                $cache->cacheDriverState($fresh);
                $payload = $this->payload($fresh, $centrifugo);
                if ($result['changed']) {
                    $cache->invalidateDashboardStats($fresh->company_id);
                    $this->publish($centrifugo, $fresh, $payload, 'availability.changed');
                    $presenceEvent = $result['recovered']
                        ? 'driver.online'
                        : (($fresh->availability === 'offline') ? 'driver.offline' : 'driver.on_trip');
                    $this->publish($centrifugo, $fresh, $payload, $presenceEvent);
                }
            }
        } catch (\Throwable $e) { report($e); }

        return response()->json(['data' => $payload]);
    }

    /**
     * Explicit driver sign-out: immediately remove dispatch eligibility and
     * Redis presence, without ever ending an active trip.
     */
    public function logout(Request $request, CentrifugoService $centrifugo): JsonResponse
    {
        $driver = $request->attributes->get('driver');

        $result = DB::transaction(function () use ($driver) {
            $driver = Driver::where('id', $driver->id)->lockForUpdate()->firstOrFail();
            $activeTrip = $this->activeTrip($driver->id);
            $before = $this->decisionSignature($driver);

            if ($activeTrip) {
                // Protected: logging out of the app must never cancel/expire a trip.
                $driver->availability = 'busy';
                $driver->online_intent = true;
                $driver->connection_status = 'disconnected';
                $driver->active_trip_id = $activeTrip->id;
                $driver->offline_reason = null;
            } else {
                $driver->availability = 'offline';
                $driver->online_intent = false;
                $driver->connection_status = 'disconnected';
                $driver->active_trip_id = null;
                $driver->offline_reason = 'manual';
            }

            if ($this->decisionSignature($driver) !== $before) {
                $driver->availability_version = (int) $driver->availability_version + 1;
            }
            $driver->api_token_hash = null;
            if (Schema::hasColumn('drivers', 'api_token_expires_at')) {
                $driver->api_token_expires_at = null;
            }
            $driver->save();

            return ['driver' => $driver->fresh(), 'onTrip' => $activeTrip !== null];
        });

        $resultDriver = $result['driver'];
        $cache = app(YehaCacheService::class);
        try {
            $cache->forgetDriverState($resultDriver->id, $resultDriver->company_id);
        } catch (\Throwable $e) {}
        $payload = $this->payload($resultDriver, $centrifugo);
        try {
            $cache->invalidateDashboardStats($resultDriver->company_id);
            $this->publish($centrifugo, $resultDriver, $payload, 'availability.changed');
            $this->publish($centrifugo, $resultDriver, $payload, $result['onTrip'] ? 'driver.on_trip' : 'driver.offline');
        } catch (\Throwable $e) {}

        return response()->json(['data' => $payload]);
    }

    private function publish(CentrifugoService $centrifugo, Driver $driver, array $payload, string $event): void
    {
        if (! $centrifugo->enabled()) {
            return;
        }
        try {
            $centrifugo->publish($centrifugo->prefix() . ':drivers', $event, $payload);
            $centrifugo->publish($centrifugo->prefix() . ':driver:' . $driver->id, $event, $payload);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function activeTrip(string $driverId): ?Ride
    {
        return Ride::where('driver_id', $driverId)
            ->whereIn('status', ['accepted','driver_arriving','arrived','waiting_for_passenger','in_progress'])
            ->orderByDesc('created_at')
            ->first();
    }

    private function staleAfterSeconds(): int
    {
        // Spec default 3 minutes; configurable.
        return max(60, (int) config('services.centrifugo.stale_timeout_seconds', 180));
    }

    private function locationStaleAfterSeconds(): int
    {
        return max(30, (int) config('services.dispatch.location_stale_after_seconds', 120));
    }

    private function freshen(string $driverId, CentrifugoService $centrifugo): Driver
    {
        return DB::transaction(function () use ($driverId) {
            $driver = Driver::where('id', $driverId)->lockForUpdate()->firstOrFail();
            $activeTrip = $this->activeTrip($driver->id);
            $driver = $this->freshenLocked($driver, $activeTrip);
            $driver->save();
            return $driver->fresh();
        });
    }

    private function decisionSignature(Driver $driver): string
    {
        return implode('|', [
            (string) $driver->availability,
            (bool) $driver->online_intent ? '1' : '0',
            (string) $driver->connection_status,
            (string) ($driver->offline_reason ?? ''),
            (string) ($driver->active_trip_id ?? ''),
        ]);
    }

    private function freshenLocked(Driver $driver, ?Ride $activeTrip, bool $deferVersion = false): Driver
    {
        $before = $this->decisionSignature($driver);
        $lastSeen = $driver->last_heartbeat_at ?: $driver->last_location_at ?: $driver->updated_at;
        $staleAfter = $this->staleAfterSeconds();
        $isStale = $lastSeen instanceof Carbon ? $lastSeen->lt(now()->subSeconds($staleAfter)) : true;
        $locationStaleAfter = $this->locationStaleAfterSeconds();
        $lastLocationAt = $driver->last_location_at;
        $locationIsStale = $lastLocationAt instanceof Carbon
            ? $lastLocationAt->lt(now()->subSeconds($locationStaleAfter))
            : true;

        if ($activeTrip) {
            $driver->online_intent = true;
            $driver->availability = 'busy';
            $driver->active_trip_id = $activeTrip->id;
            // Critical: active trip never becomes offline because of connectivity.
            $driver->connection_status = $isStale ? 'disconnected' : 'connected';
            $driver->offline_reason = null;
        } else {
            // No active trip.
            $driver->active_trip_id = null;
            $legacyOnline = (! $driver->online_intent && $driver->availability === 'online' && $driver->offline_reason !== 'manual');
            if ($legacyOnline) {
                $driver->online_intent = true;
            }
            $manualOffline = (! $driver->online_intent && ! $legacyOnline)
                || $driver->offline_reason === 'manual'
                || ($driver->availability === 'offline' && $driver->offline_reason === 'manual');
            if ($manualOffline) {
                $driver->online_intent = false;
                $driver->availability = 'offline';
                $driver->connection_status = 'disconnected';
                $driver->offline_reason = $driver->offline_reason ?: 'manual';
            } else {
                // Online intent persists in MySQL, but a timed-out heartbeat MUST
                // make canonical availability offline so dispatch and the app agree.
                // The persisted online_intent lets the coordinator auto-restore on
                // resume/startup once the driver reconnects.
                $driver->online_intent = true;
                $driver->availability = $isStale ? 'offline' : 'online';
                $driver->connection_status = $isStale ? 'disconnected' : 'connected';
                $driver->offline_reason = $isStale ? 'heartbeat_timeout' : null;
                // Location freshness is tracked separately (see payload/dispatch eligibility).
                if ($locationIsStale) {
                    // No state change here; dispatch/read models use location freshness.
                }
            }
        }

        if (! $deferVersion && $this->decisionSignature($driver) !== $before) {
            $driver->availability_version = (int) $driver->availability_version + 1;
        }

        return $driver;
    }

    private function applyLocation(Driver $driver, array $data): void
    {
        $location = is_array($driver->location) ? $driver->location : [];
        if (isset($data['lat'], $data['lng'])) {
            $newLat = (float) $data['lat'];
            $newLng = (float) $data['lng'];
            $oldLat = isset($location['lat']) ? (float) $location['lat'] : null;
            $oldLng = isset($location['lng']) ? (float) $location['lng'] : null;
            $movedMeters = ($oldLat !== null && $oldLng !== null)
                ? \App\Services\FareCalculator::straightLineKm(['lat'=>$oldLat,'lng'=>$oldLng], ['lat'=>$newLat,'lng'=>$newLng]) * 1000
                : 999999;
            $lastLocAt = $driver->last_location_at;
            $secondsSince = $lastLocAt ? now()->diffInSeconds($lastLocAt) : 999999;
            $shouldPersistLocation = $movedMeters >= 30 || $secondsSince >= 15 || $oldLat === null;

            $merged = array_merge($location, [
                'lat' => $newLat,
                'lng' => $newLng,
                'accuracyM' => $data['accuracyM'] ?? ($location['accuracyM'] ?? null),
                'heading' => $data['heading'] ?? ($location['heading'] ?? null),
                'speedKph' => $data['speedKph'] ?? ($location['speedKph'] ?? null),
                'capturedAt' => now()->toISOString(),
            ]);
            $driver->location = $merged;
            if ($shouldPersistLocation) {
                $driver->last_location_at = now();
            }
        }
    }

    private function payload(Driver $driver, CentrifugoService $centrifugo): array
    {
        $activeTrip = $this->activeTrip($driver->id);
        $lastSeen = $driver->last_heartbeat_at ?: $driver->last_location_at ?: $driver->updated_at;
        $staleAfter = $this->staleAfterSeconds();
        $isStale = $lastSeen instanceof Carbon ? $lastSeen->lt(now()->subSeconds($staleAfter)) : true;
        $lastLocationAt = $driver->last_location_at;
        $locationStale = $lastLocationAt instanceof Carbon
            ? $lastLocationAt->lt(now()->subSeconds($this->locationStaleAfterSeconds()))
            : true;
        $cache = app(YehaCacheService::class);
        $presenceOk = $cache->presenceAllows($driver);
        $onTrip = $activeTrip !== null || ($driver->availability === 'busy' && !empty($driver->active_trip_id));
        $onlineIntent = (bool) ($driver->online_intent ?? ($driver->availability === 'online'));
        $manualOffline = $driver->offline_reason === 'manual'
            || (! $onlineIntent && $driver->availability !== 'online');
        $isOnlineAvailable = ! $onTrip
            && $onlineIntent
            && ! $manualOffline
            && $driver->availability !== 'offline'
            && $driver->offline_reason !== 'heartbeat_timeout'
            && ! $isStale
            && $presenceOk;

        $availability = $onTrip ? 'on_trip' : ($isOnlineAvailable ? 'online' : 'offline');
        $connectionStatus = $onTrip
            ? ($isStale ? 'disconnected' : 'connected')
            : ($isOnlineAvailable ? 'connected' : 'disconnected');
        $dispatchEligible = $isOnlineAvailable
            && ! $locationStale
            && ! in_array(strtolower((string) $driver->verification_status), ['suspended', 'rejected', 'banned', 'deactivated'], true);

        $location = $onTrip ? null : $driver->location;
        $lastLocationAtIso = $onTrip ? null : optional($driver->last_location_at)->toISOString();

        return [
            'driverId' => $driver->id,
            'name' => $driver->name ?: trim(($driver->first_name ?? '') . ' ' . ($driver->last_name ?? '')),
            'phone' => $driver->phone,
            'availability' => $availability,
            'onlineIntent' => $onlineIntent,
            'connectionStatus' => $connectionStatus,
            'isOnline' => $dispatchEligible,
            'dispatchEligible' => $dispatchEligible,
            'version' => (int) ($driver->availability_version ?? 0),
            'lastIntentSeq' => (int) ($driver->last_intent_seq ?? 0),
            'heartbeatIntervalSeconds' => max(15, (int) config('services.centrifugo.heartbeat_interval_seconds', 45)),
            'presenceTtlSeconds' => $cache->presenceTtl(),
            'onTrip' => (bool) $onTrip,
            'activeTripId' => $activeTrip?->id ?? ($onTrip ? $driver->active_trip_id : null),
            'activeTripStatus' => $activeTrip?->status,
            'isStale' => $isStale,
            'locationStale' => $locationStale,
            'lastHeartbeatAt' => optional($driver->last_heartbeat_at)->toISOString(),
            'lastSeenAt' => $lastSeen?->toISOString(),
            'lastLocationAt' => $lastLocationAtIso,
            'location' => $location,
            'vehicleType' => $driver->vehicle_type,
            'serviceTypes' => $driver->service_types ?? [],
            'offlineReason' => $driver->offline_reason,
            'realtime' => [
                'enabled' => $centrifugo->enabled(),
                'channel' => $centrifugo->prefix() . ':driver:' . $driver->id,
                'driversChannel' => $centrifugo->prefix() . ':drivers',
            ],
        ];
    }
}




