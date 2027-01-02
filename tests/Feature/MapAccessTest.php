<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\MapAccessService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MapAccessTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh');
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'map_security.token_secret' => 'test-map-signing-secret',
            'map_security.telemetry_secret' => 'test-telemetry-secret',
        ]);
        Cache::flush();
    }

    private function driverToken(string $status = 'approved'): array
    {
        $token = 'drv-map-sec-'.uniqid();
        $driver = Driver::create([
            'id' => 'drv_'.md5($token),
            'company_id' => 'comp_yeha',
            'name' => 'Secure Driver',
            'first_name' => 'Secure',
            'last_name' => 'Driver',
            'phone' => '+251911223355',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-MAP02',
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'verification_status' => $status,
            'api_token_hash' => hash('sha256', $token),
            'wallet_balance' => 0,
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'active_trip_id' => null,
        ]);

        return [$token, $driver];
    }

    private function staffUser(string $role, array $permissions = []): User
    {
        if ($permissions !== []) {
            Role::create([
                'key' => $role,
                'name' => ucwords(str_replace('_', ' ', $role)),
                'permissions' => $permissions,
            ]);
        }
        $user = User::create([
            'id' => 'usr_'.$role,
            'company_id' => 'comp_yeha',
            'name' => 'Staff',
            'username' => $role,
            'email' => $role.'@test.local',
            'role' => $role,
            'status' => 'active',
            'password' => bcrypt('password'),
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_driver_receives_short_lived_token_and_authorizes_tile_requests(): void
    {
        [$driverToken] = $this->driverToken();

        $response = $this->withToken($driverToken)
            ->getJson('/api/v1/driver/map-token')
            ->assertOk();

        $mapToken = (string) $response->json('map_access_token');
        $this->assertNotEmpty($mapToken);
        $this->assertLessThanOrEqual(900, (int) $response->json('token_ttl_seconds'));
        $response->assertHeader('Cache-Control', 'no-store, private');

        $this->getJson('/api/v1/map/authorize?mt='.urlencode($mapToken))
            ->assertOk()
            ->assertJson(['ok' => true]);

        $configToken = (string) $this->getJson('/api/v1/driver/map-config')
            ->assertOk()
            ->assertJsonMissingPath('token_secret')
            ->assertJsonMissingPath('map_tile_token_secret')
            ->json('map_access_token');

        $this->getJson('/api/v1/map/authorize?mt='.urlencode($configToken))
            ->assertOk()
            ->assertJson(['ok' => true]);
    }

    public function test_unauthorized_tampered_expired_and_malformed_tokens_are_rejected(): void
    {
        [$driverToken] = $this->driverToken();
        $issued = $this->withToken($driverToken)->getJson('/api/v1/driver/map-token')->json('map_access_token');

        $this->getJson('/api/v1/map/authorize')->assertStatus(401)->assertJsonPath('reason', 'missing_or_malformed_token');
        $this->getJson('/api/v1/map/authorize?mt=not-a-token')->assertStatus(401)->assertJsonPath('reason', 'malformed_token');

        [$payload, $sig] = explode('.', $issued);
        $tampered = $payload.'.'.strtr(base64_encode(str_repeat("\0", 32)), '+/', '-_');
        $this->getJson('/api/v1/map/authorize?mt='.urlencode($tampered))
            ->assertStatus(401)
            ->assertJsonPath('reason', 'invalid_signature');

        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $claims['exp'] = time() - 10;
        $expiredPayload = rtrim(strtr(base64_encode((string) json_encode($claims)), '+/', '-_'), '=');
        $expiredSig = rtrim(strtr(base64_encode(hash_hmac('sha256', $expiredPayload, 'test-map-signing-secret', true)), '+/', '-_'), '=');
        $this->getJson('/api/v1/map/authorize?mt='.urlencode($expiredPayload.'.'.$expiredSig))
            ->assertStatus(401)
            ->assertJsonPath('reason', 'invalid_claims');
    }

    public function test_suspended_driver_and_disabled_access_are_denied(): void
    {
        [, $driver] = $this->driverToken('suspended');
        $access = app(MapAccessService::class);
        $this->assertNull($access->issueForDriver($driver));

        [$driverToken] = $this->driverToken('approved');
        $token = $this->withToken($driverToken)->getJson('/api/v1/driver/map-token')->json('map_access_token');
        $this->assertIsString($token);

        $this->staffUser('super_admin');
        $this->putJson('/api/v1/settings/map-security', ['enabled' => false])->assertOk();

        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))
            ->assertStatus(403)
            ->assertJsonPath('reason', 'map_access_disabled');
        $this->withToken($driverToken)->getJson('/api/v1/driver/map-token')->assertStatus(403);
    }

    public function test_subject_revocation_and_global_epoch_rotate_deny_existing_tokens_immediately(): void
    {
        [$driverToken, $driver] = $this->driverToken();
        $token = $this->withToken($driverToken)->getJson('/api/v1/driver/map-token')->json('map_access_token');
        $subject = 'driver:'.$driver->id;

        $this->staffUser('super_admin');
        $this->postJson('/api/v1/settings/map-security/revoke', ['subject' => $subject])->assertOk();

        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))
            ->assertStatus(403)
            ->assertJsonPath('reason', 'token_revoked');
        $this->withToken($driverToken)->getJson('/api/v1/driver/map-token')->assertStatus(403);

        $this->postJson('/api/v1/settings/map-security/restore', ['subject' => $subject])->assertOk();
        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))->assertOk();
        $this->withToken($driverToken)->getJson('/api/v1/driver/map-token')->assertOk();

        $this->postJson('/api/v1/settings/map-security/rotate-epoch')->assertOk();
        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))
            ->assertStatus(403)
            ->assertJsonPath('reason', 'token_revoked');
    }

    public function test_admin_rate_limits_return_429_and_are_recorded(): void
    {
        [$driverToken] = $this->driverToken();
        $token = $this->withToken($driverToken)->getJson('/api/v1/driver/map-token')->json('map_access_token');

        config(['map_security.rate.ip_rps' => 1, 'map_security.rate.ip_burst' => 2, 'map_security.rate.subject_rps' => 100, 'map_security.rate.subject_burst' => 100]);
        SystemSetting::setValue('map_security', [
            'enabled' => true, 'ip_rps' => 1, 'ip_burst' => 2,
            'subject_rps' => 100, 'subject_burst' => 100, 'token_ttl_seconds' => 900,
        ]);

        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))->assertOk();
        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))->assertOk();
        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_staff_token_and_settings_rbac_are_enforced(): void
    {
        $this->getJson('/api/v1/settings/map-token')->assertStatus(401);
        $this->getJson('/api/v1/settings/map-security')->assertStatus(401);

        Role::create(['key' => 'call_center', 'name' => 'Call Center', 'permissions' => ['rides' => ['view', 'edit']]]);
        $this->staffUser('call_center');
        $this->getJson('/api/v1/settings/map-security')->assertStatus(403);
        $this->putJson('/api/v1/settings/map-security', ['ip_rps' => 10])->assertStatus(403);
        $this->postJson('/api/v1/settings/map-security/revoke', ['subject' => 'driver:1'])->assertStatus(403);

        $this->staffUser('settings_viewer', ['settings' => ['view']]);
        $this->getJson('/api/v1/settings/map-security')->assertOk();
        $this->putJson('/api/v1/settings/map-security', ['ip_rps' => 10])->assertStatus(403);

        $this->staffUser('super_admin');
        $token = $this->getJson('/api/v1/settings/map-token')->assertOk()->json('map_access_token');
        $this->getJson('/api/v1/map/authorize?mt='.urlencode($token))->assertOk();
        $this->putJson('/api/v1/settings/map-security', ['ip_rps' => 35, 'subject_burst' => 60])
            ->assertOk()
            ->assertJsonPath('ip_rps', 35)
            ->assertJsonPath('subject_burst', 60);
    }

    public function test_telemetry_ingest_requires_shared_secret_and_feeds_stats(): void
    {
        $this->postJson('/api/v1/map/telemetry', ['status' => 401, 'ip' => '203.0.113.9'])
            ->assertStatus(403);

        $this->withHeaders(['X-Map-Telemetry-Secret' => 'test-telemetry-secret'])
            ->postJson('/api/v1/map/telemetry', [
                'batch' => [
                    ['status' => 200, 'kind' => 'tile', 'ip' => '198.51.100.4', 'subject' => 'driver:1', 'bytes' => 24576, 'path' => 'styles/basic-preview/13/1/2.png'],
                    ['status' => 401, 'reason' => 'invalid_signature', 'kind' => 'tile', 'ip' => '203.0.113.9', 'path' => 'styles/basic-preview/13/1/2.png'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('accepted', 2);

        $this->staffUser('super_admin');
        $this->getJson('/api/v1/settings/map-security/stats')
            ->assertOk()
            ->assertJsonPath('totals.requests', 2)
            ->assertJsonPath('totals.bytes', 24576)
            ->assertJsonPath('totals.blocked', 1)
            ->assertJsonPath('suspicious_ips.0.ip', '203.0.113.9');
    }
}
