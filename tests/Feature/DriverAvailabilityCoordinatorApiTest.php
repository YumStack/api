<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Ride;
use App\Models\User;
use App\Services\CentrifugoService;
use App\Services\YehaCacheService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Covers the versioned driver availability coordinator protocol:
 * canonical status, idempotency, monotonic intent sequence, authoritative
 * Redis presence TTL, heartbeat throttling, safe logout, and dispatch gating.
 */
class DriverAvailabilityCoordinatorApiTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'coordinator-driver-token';

    private function driver(array $overrides = []): Driver
    {
        return Driver::create(array_merge([
            'id' => 'drv_coord_' . uniqid(),
            'company_id' => 'comp_yeha',
            'name' => 'Coordinator Driver',
            'phone' => '+251911000088',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-P00088',
            'vehicle_type' => 'sedan',
            'availability' => 'offline',
            'online_intent' => false,
            'connection_status' => 'disconnected',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', self::TOKEN),
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'location' => ['lat' => 13.4967, 'lng' => 39.4753],
            'wallet_balance' => 500,
        ], $overrides));
    }

    public function test_online_switch_returns_canonical_version_and_redis_presence(): void
    {
        config(['services.centrifugo.heartbeat_interval_seconds' => 45]);
        $driver = $this->driver();
        $cache = app(YehaCacheService::class);

        $response = $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', [
                'availability' => 'online',
                'intentSeq' => 1,
                'lat' => 13.4967,
                'lng' => 39.4753,
            ])
            ->assertOk();

        $response->assertJsonPath('data.availability', 'online')
            ->assertJsonPath('data.isOnline', true)
            ->assertJsonPath('data.dispatchEligible', true)
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.lastIntentSeq', 1)
            ->assertJsonPath('data.heartbeatIntervalSeconds', 45)
            ->assertJsonPath('data.presenceTtlSeconds', 150);

        $presence = $cache->get($cache->driverPresenceKey($driver->id));
        $this->assertIsArray($presence);
        $this->assertSame('online', $presence['availability']);
        $this->assertSame(1, $presence['version']);
        $this->assertGreaterThanOrEqual(now()->getTimestamp() + 140, $presence['expires_at']);

        // Repeating the same online decision is idempotent: no version bump.
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', [
                'availability' => 'online',
                'intentSeq' => 2,
                'lat' => 13.4967,
                'lng' => 39.4753,
            ])
            ->assertOk()
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.lastIntentSeq', 2);
    }

    public function test_stale_online_intent_after_newer_offline_is_rejected(): void
    {
        $this->driver();

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'online', 'intentSeq' => 10])
            ->assertOk()
            ->assertJsonPath('data.availability', 'online')
            ->assertJsonPath('data.version', 1);

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'offline', 'intentSeq' => 11])
            ->assertOk()
            ->assertJsonPath('data.availability', 'offline')
            ->assertJsonPath('data.version', 2);

        // Delayed ONLINE request from the older toggle arrives late.
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'online', 'intentSeq' => 9])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STALE_AVAILABILITY_INTENT')
            ->assertJsonPath('data.availability', 'offline')
            ->assertJsonPath('data.version', 2);
    }

    public function test_manual_offline_removes_presence_and_expected_version_guards_legacy_client(): void
    {
        $driver = $this->driver();
        $cache = app(YehaCacheService::class);

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'online', 'intentSeq' => 1])
            ->assertOk();
        $this->assertIsArray($cache->get($cache->driverPresenceKey($driver->id)));

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'offline', 'intentSeq' => 2])
            ->assertOk()
            ->assertJsonPath('data.availability', 'offline')
            ->assertJsonPath('data.version', 2);

        $this->assertNull($cache->get($cache->driverPresenceKey($driver->id)));
        $this->assertSame('manual', $driver->fresh()->offline_reason);

        // Legacy client (no intentSeq) with stale expectedVersion cannot undo offline.
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'online', 'expectedVersion' => 0])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STALE_AVAILABILITY_INTENT');
    }

    public function test_heartbeat_refreshes_presence_without_mysql_write_or_heartbeat_broadcast(): void
    {
        $driver = $this->driver([
            'availability' => 'online',
            'online_intent' => true,
            'connection_status' => 'connected',
            'availability_version' => 1,
        ]);
        $cache = app(YehaCacheService::class);
        $cache->cacheDriverState($driver);

        $centrifugo = $this->createMock(CentrifugoService::class);
        $centrifugo->method('enabled')->willReturn(true);
        $centrifugo->expects($this->never())->method('publish');
        $this->app->instance(CentrifugoService::class, $centrifugo);

        $originalHeartbeat = $driver->last_heartbeat_at->copy();
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability/heartbeat', [])
            ->assertOk()
            ->assertJsonPath('data.availability', 'online')
            ->assertJsonPath('data.version', 1);

        // Redis presence TTL was extended.
        $presence = $cache->get($cache->driverPresenceKey($driver->id));
        $this->assertIsArray($presence);
        $this->assertSame(1, $presence['version']);
        // No MySQL heartbeat write inside half the stale window (90s).
        $this->assertTrue($driver->fresh()->last_heartbeat_at->equalTo($originalHeartbeat));
    }

    public function test_expired_redis_presence_excludes_driver_from_dispatch(): void
    {
        $driver = $this->driver([
            'availability' => 'online',
            'online_intent' => true,
            'connection_status' => 'connected',
            'availability_version' => 5,
        ]);
        $cache = app(YehaCacheService::class);
        $cache->put($cache->driverPresenceKey($driver->id), [
            'driver_id' => $driver->id,
            'version' => 5,
            'availability' => 'online',
            'expires_at' => now()->getTimestamp() - 1,
        ], 150);

        $this->withToken(self::TOKEN)
            ->getJson('/api/v1/driver/availability')
            ->assertOk()
            ->assertJsonPath('data.availability', 'offline')
            ->assertJsonPath('data.dispatchEligible', false);

        Sanctum::actingAs(User::create([
            'id' => 'usr_dispatch_' . uniqid(),
            'name' => 'Dispatcher',
            'email' => 'dispatch-' . uniqid() . '@example.com',
            'password' => bcrypt('secret'),
            'role' => 'admin',
        ]));
        $this->getJson('/api/v1/dispatch/nearby-drivers?pickup_lat=13.4967&pickup_lng=39.4753')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Restored Redis presence re-enables dispatch immediately.
        $cache->put($cache->driverPresenceKey($driver->id), [
            'driver_id' => $driver->id,
            'version' => 5,
            'availability' => 'online',
            'expires_at' => now()->getTimestamp() + 150,
        ], 150);
        $this->getJson('/api/v1/dispatch/nearby-drivers?pickup_lat=13.4967&pickup_lng=39.4753')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_logout_removes_presence_and_marks_manual_offline(): void
    {
        $driver = $this->driver();
        $cache = app(YehaCacheService::class);
        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/availability', ['availability' => 'online', 'intentSeq' => 1])
            ->assertOk();

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/logout')
            ->assertOk()
            ->assertJsonPath('data.availability', 'offline')
            ->assertJsonPath('data.dispatchEligible', false);

        $this->assertNull($cache->get($cache->driverPresenceKey($driver->id)));
        $this->assertSame('manual', $driver->fresh()->offline_reason);
    }

    public function test_logout_does_not_end_active_trip(): void
    {
        $driver = $this->driver([
            'availability' => 'busy',
            'online_intent' => true,
            'connection_status' => 'connected',
            'active_trip_id' => 'ride_logout_guard',
        ]);
        Ride::create([
            'id' => 'ride_logout_guard',
            'reference' => 'REF-LOGOUT-GUARD',
            'company_id' => 'comp_yeha',
            'driver_id' => $driver->id,
            'passenger_name' => 'Test Passenger',
            'passenger_phone' => '+251911000099',
            'pickup' => ['name' => 'A', 'lat' => 13.4967, 'lng' => 39.4753],
            'destination' => ['name' => 'B', 'lat' => 13.5050, 'lng' => 39.4850],
            'distance_km' => 1.5,
            'duration_min' => 6,
            'category' => 'ride_standard',
            'payment_method' => 'cash',
            'status' => 'accepted',
            'timeline' => [],
        ]);

        $this->withToken(self::TOKEN)
            ->postJson('/api/v1/driver/logout')
            ->assertOk()
            ->assertJsonPath('data.availability', 'on_trip')
            ->assertJsonPath('data.onTrip', true);

        $this->assertSame('ride_logout_guard', $driver->fresh()->active_trip_id);
    }
}


