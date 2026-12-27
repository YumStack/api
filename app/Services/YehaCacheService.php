<?php

namespace App\Services;

use App\Models\Driver;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class YehaCacheService
{
    public function enabled(): bool
    {
        return (bool) config('yeha.cache.enabled', true);
    }

    public function ttl(string $key): int
    {
        return max(5, (int) config("yeha.cache.{$key}", 60));
    }

    public function store()
    {
        return Cache::store(config('yeha.cache.store', config('cache.default')));
    }

    public function key(string $suffix): string
    {
        $prefix = trim((string) config('yeha.cache.prefix', 'yeha'), ':');
        return $prefix.':'.$suffix;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        if (! $this->enabled()) return $default;
        try {
            return $this->store()->get($key, $default);
        } catch (\Throwable $e) {
            Log::warning('Yeha cache get failed', ['key' => $key, 'error' => $e->getMessage()]);
            return $default;
        }
    }

    public function put(string $key, mixed $value, ?int $ttlSeconds = null): void
    {
        if (! $this->enabled()) return;
        try {
            $this->store()->put($key, $value, now()->addSeconds($ttlSeconds ?? 60));
        } catch (\Throwable $e) {
            Log::warning('Yeha cache put failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    public function forget(string $key): void
    {
        if (! $this->enabled()) return;
        try {
            $this->store()->forget($key);
        } catch (\Throwable $e) {
            Log::warning('Yeha cache forget failed', ['key' => $key, 'error' => $e->getMessage()]);
        }
    }

    public function remember(string $key, int $ttlSeconds, callable $callback): mixed
    {
        if (! $this->enabled()) return $callback();
        try {
            return $this->store()->remember($key, now()->addSeconds($ttlSeconds), $callback);
        } catch (\Throwable $e) {
            Log::warning('Yeha cache remember failed', ['key' => $key, 'error' => $e->getMessage()]);
            return $callback();
        }
    }

    public function increment(string $key, int $by = 1): ?int
    {
        if (! $this->enabled()) return null;
        try {
            return (int) $this->store()->increment($key, $by);
        } catch (\Throwable $e) {
            return null;
        }
    }

    // ---- Driver state ----

    public function driverStatusKey(string $driverId): string { return $this->key("driver:{$driverId}:status"); }
    public function driverPresenceKey(string $driverId): string { return $this->key("driver:{$driverId}:presence"); }
    public function driverLocationKey(string $driverId): string { return $this->key("driver:{$driverId}:location"); }
    public function driversOnlineKey(?string $companyId = null): string { return $this->key('drivers:online:'.($companyId ?: 'all')); }
    public function driversOnlineZKey(?string $companyId = null): string { return $this->key('drivers:online:z:'.($companyId ?: 'all')); }
    public function dashboardStatsKey(?string $companyId = null): string { return $this->key('dashboard:stats:'.($companyId ?: 'all')); }
    public function fareSettingsKey(?string $companyId, string $category): string { return $this->key('settings:fare:'.($companyId ?: 'default').':'.$category); }

    public function presenceTtl(): int
    {
        return max(30, $this->ttl('driver_presence_ttl'));
    }

    public function cacheDriverState(Driver $driver): void
    {
        $status = [
            'driver_id' => $driver->id,
            'availability' => $driver->availability,
            'online_intent' => (bool) $driver->online_intent,
            'version' => (int) ($driver->availability_version ?? 0),
            'connection_status' => $driver->connection_status,
            'active_trip_id' => $driver->active_trip_id,
            'last_heartbeat_at' => optional($driver->last_heartbeat_at)->toIso8601String(),
            'last_seen_at' => optional($driver->last_seen_at)->toIso8601String(),
            'verification_status' => $driver->verification_status,
            'company_id' => $driver->company_id,
            'updated_at' => now()->toIso8601String(),
        ];
        $this->put($this->driverStatusKey($driver->id), $status, $this->ttl('driver_status_ttl'));

        $eligibleOnline = $this->isEligibleOnline($driver);
        if ($eligibleOnline) {
            // Atomic SETEX on Redis (Laravel's Cache::put uses SETEX/EXPIRE).
            // TTL is ~150s and is refreshed only by confirmed online / heartbeat.
            $this->put($this->driverPresenceKey($driver->id), [
                'driver_id' => $driver->id,
                'version' => (int) ($driver->availability_version ?? 0),
                'availability' => 'online',
                'expires_at' => now()->getTimestamp() + $this->presenceTtl(),
                'updated_at' => now()->toIso8601String(),
            ], $this->presenceTtl());
        } else {
            $this->forget($this->driverPresenceKey($driver->id));
        }

        $location = is_array($driver->location) ? $driver->location : null;
        if ($eligibleOnline && $location && isset($location['lat'], $location['lng'])) {
            $this->put($this->driverLocationKey($driver->id), [
                'driver_id' => $driver->id,
                'latitude' => (float) $location['lat'],
                'longitude' => (float) $location['lng'],
                'updated_at' => optional($driver->last_location_at)->toIso8601String() ?? now()->toIso8601String(),
            ], $this->ttl('driver_location_ttl'));
        } else {
            $this->forget($this->driverLocationKey($driver->id));
        }

        $this->syncOnlineSet($driver);
    }

    private function isEligibleOnline(Driver $driver): bool
    {
        return $driver->availability === 'online'
            && (bool) ($driver->online_intent ?? false)
            && $driver->connection_status === 'connected'
            && empty($driver->active_trip_id);
    }

    /**
     * Dispatch gate: drivers using the versioned coordinator protocol must have
     * an unexpired Redis presence at or above their canonical DB version.
     * Legacy (version 0) rows keep the MySQL heartbeat freshness fallback so
     * already-online drivers are not dropped mid-rollout.
     */
    public function presenceAllows(Driver $driver): bool
    {
        if (! $this->enabled()) return true;
        if ((int) ($driver->availability_version ?? 0) <= 0) return true;

        $presence = $this->get($this->driverPresenceKey($driver->id));
        if (! is_array($presence)) return false;
        if ((int) ($presence['version'] ?? -1) < (int) $driver->availability_version) return false;
        if ((int) ($presence['expires_at'] ?? 0) <= now()->getTimestamp()) return false;

        return ($presence['availability'] ?? '') === 'online';
    }

    public function syncOnlineSet(Driver $driver): void
    {
        if (! $this->enabled()) return;
        try {
            $store = $this->store();
            $isOnline = $this->isEligibleOnline($driver);
            $id = $driver->id;
            $expiresAt = now()->getTimestamp() + $this->presenceTtl();
            $ttl = max($this->presenceTtl(), $this->ttl('online_drivers_ttl'));

            foreach ([$this->driversOnlineZKey($driver->company_id), $this->driversOnlineZKey(null)] as $zKey) {
                if (method_exists($store, 'getRedis')) {
                    // Redis sorted sets give atomic membership + expiry without
                    // concurrent read-modify-write lost updates across drivers.
                    $redis = $store->getRedis();
                    $redis->zremrangebyscore($zKey, '-inf', (string) (now()->getTimestamp() - 1));
                    if ($isOnline) {
                        $redis->zadd($zKey, $expiresAt, $id);
                    } else {
                        $redis->zrem($zKey, $id);
                    }
                    $redis->expire($zKey, $ttl);
                } else {
                    // Non-Redis fallback (array/database cache in local/testing).
                    $lock = $store->lock('lock:'.$zKey, 3);
                    if ($lock) {
                        if (! $lock->acquire()) continue;
                    }
                    try {
                        $ids = (array) $store->get($zKey, []);
                        $ids = array_values(array_filter($ids, fn ($v) => $v !== $id));
                        if ($isOnline) $ids[] = $id;
                        $store->put($zKey, $ids, now()->addSeconds($ttl));
                    } finally {
                        $lock?->release();
                    }
                }
            }

            // Legacy flat sets kept for any existing dashboard reader.
            $legacyKeys = [$this->driversOnlineKey($driver->company_id), $this->driversOnlineKey(null)];
            foreach ($legacyKeys as $key) {
                $lock = $store->lock('lock:'.$key, 3);
                if ($lock && ! $lock->acquire()) continue;
                try {
                    $onlineIds = (array) $store->get($key, []);
                    $onlineIds = array_values(array_filter($onlineIds, fn ($v) => $v !== $id));
                    if ($isOnline) $onlineIds[] = $id;
                    $store->put($key, $onlineIds, now()->addSeconds($this->ttl('online_drivers_ttl')));
                } finally {
                    $lock?->release();
                }
            }
        } catch (\Throwable $e) {
            // Cache is advisory; MySQL remains the durable source of truth.
        }
    }

    public function forgetDriverState(string $driverId, ?string $companyId = null): void
    {
        $this->forget($this->driverStatusKey($driverId));
        $this->forget($this->driverPresenceKey($driverId));
        $this->forget($this->driverLocationKey($driverId));

        try {
            $store = $this->store();
            foreach ([$this->driversOnlineZKey($companyId), $this->driversOnlineZKey(null)] as $zKey) {
                if (method_exists($store, 'getRedis')) {
                    $store->getRedis()->zrem($zKey, $driverId);
                } else {
                    $ids = (array) $store->get($zKey, []);
                    $store->put($zKey, array_values(array_filter($ids, fn ($v) => $v !== $driverId)), now()->addSeconds($this->presenceTtl()));
                }
            }
        } catch (\Throwable $e) {
            // non-fatal
        }
    }

    public function invalidateDashboardStats(?string $companyId = null): void
    {
        $this->forget($this->dashboardStatsKey(null));
        if ($companyId) $this->forget($this->dashboardStatsKey($companyId));
    }

    public function invalidateFareSettings(?string $companyId = null): void
    {
        // category-specific keys are short-lived; bump a version key for simplicity
        $this->forget($this->key('settings:fare:version:'.($companyId ?: 'default')));
        $this->forget($this->key('settings:fare:version:all'));
    }
}
