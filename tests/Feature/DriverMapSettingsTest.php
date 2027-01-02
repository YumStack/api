<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DriverMapSettingsTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh');
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }

    private function staff(string $role, array $permissions = []): User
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
            'name' => ucwords(str_replace('_', ' ', $role)),
            'username' => $role,
            'email' => $role.'@test.local',
            'role' => $role,
            'status' => 'active',
            'password' => bcrypt('password'),
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function driverToken(): string
    {
        $token = 'drv-map-token-'.uniqid();
        Driver::create([
            'id' => 'drv_'.md5($token),
            'company_id' => 'comp_yeha',
            'name' => 'Map Driver',
            'first_name' => 'Map',
            'last_name' => 'Driver',
            'phone' => '+251911223344',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-MAP01',
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', $token),
            'wallet_balance' => 0,
            'last_heartbeat_at' => now(),
            'last_location_at' => now(),
            'active_trip_id' => null,
        ]);

        return $token;
    }

    public function test_defaults_to_yeha_and_driver_config_requires_authentication(): void
    {
        $this->getJson('/api/v1/driver/map-config')->assertStatus(401);

        $this->withToken($this->driverToken())
            ->getJson('/api/v1/driver/map-config')
            ->assertOk()
            ->assertJsonPath('driver_map_provider', 'yeha')
            ->assertJsonPath('driver_map_tile_url', 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png')
            ->assertJsonPath('driver_map_min_zoom', 8)
            ->assertJsonPath('driver_map_max_zoom', 16)
            ->assertJsonPath('driver_map_attribution', '© OpenMapTiles © OpenStreetMap contributors')
            ->assertJsonMissingPath('apiKey')
            ->assertJsonMissingPath('google_maps_api_key');
    }

    public function test_super_admin_can_switch_provider_and_driver_reads_updated_config(): void
    {
        $this->staff('super_admin');

        $this->putJson('/api/v1/settings/driver-map', [
            'provider' => 'google',
            'tile_url' => 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png',
            'min_zoom' => 8,
            'max_zoom' => 16,
            'attribution' => '© OpenMapTiles © OpenStreetMap contributors',
        ])->assertOk()->assertJsonPath('driver_map_provider', 'google');

        $this->getJson('/api/v1/settings/driver-map')
            ->assertOk()
            ->assertJsonPath('active_provider', 'google');

        $this->withToken($this->driverToken())
            ->getJson('/api/v1/driver/map-config')
            ->assertOk()
            ->assertJsonPath('driver_map_provider', 'google');

        $this->putJson('/api/v1/settings/driver-map', [
            'provider' => 'yeha',
            'tile_url' => 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png',
            'min_zoom' => 8,
            'max_zoom' => 16,
            'attribution' => '© OpenMapTiles © OpenStreetMap contributors',
        ])->assertOk()->assertJsonPath('driver_map_provider', 'yeha');
    }

    public function test_provider_and_zoom_validation_is_strict(): void
    {
        $this->staff('super_admin');
        $base = [
            'provider' => 'yeha',
            'tile_url' => 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png',
            'min_zoom' => 8,
            'max_zoom' => 16,
            'attribution' => '© OpenMapTiles',
        ];

        $this->putJson('/api/v1/settings/driver-map', [...$base, 'provider' => 'mapbox'])
            ->assertStatus(422)->assertJsonValidationErrors('provider');
        $this->putJson('/api/v1/settings/driver-map', [...$base, 'min_zoom' => 18, 'max_zoom' => 16])
            ->assertStatus(422)->assertJsonValidationErrors('max_zoom');
        $this->putJson('/api/v1/settings/driver-map', [...$base, 'tile_url' => 'http://insecure.example/{z}/{x}/{y}.png'])
            ->assertStatus(422)->assertJsonValidationErrors('tile_url');
    }

    public function test_settings_edit_permission_controls_admin_endpoint(): void
    {
        Role::create([
            'key' => 'call_center',
            'name' => 'Call Center',
            'permissions' => ['rides' => ['view', 'edit']],
        ]);
        $this->staff('call_center');
        $payload = [
            'provider' => 'google',
            'tile_url' => 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png',
            'min_zoom' => 8,
            'max_zoom' => 16,
            'attribution' => '© OpenMapTiles',
        ];

        $this->getJson('/api/v1/settings/driver-map')->assertStatus(403);
        $this->putJson('/api/v1/settings/driver-map', $payload)->assertStatus(403);

        $this->staff('settings_viewer', ['settings' => ['view']]);
        $this->getJson('/api/v1/settings/driver-map')->assertOk();
        $this->putJson('/api/v1/settings/driver-map', $payload)->assertStatus(403);

        $this->staff('settings_editor', ['settings' => ['view', 'edit']]);
        $this->putJson('/api/v1/settings/driver-map', $payload)
            ->assertOk()
            ->assertJsonPath('driver_map_provider', 'google');
    }

    public function test_corrupt_stored_configuration_falls_back_to_safe_defaults(): void
    {
        SystemSetting::setValue('driver_map_provider', 'not-a-provider');
        SystemSetting::setValue('driver_map_tile_url', 'javascript:alert(1)');
        SystemSetting::setValue('driver_map_min_zoom', 99);
        SystemSetting::setValue('driver_map_max_zoom', 3);
        SystemSetting::setValue('driver_map_attribution', '');

        $this->withToken($this->driverToken())
            ->getJson('/api/v1/driver/map-config')
            ->assertOk()
            ->assertJsonPath('driver_map_provider', 'yeha')
            ->assertJsonPath('driver_map_tile_url', 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png')
            ->assertJsonPath('driver_map_min_zoom', 8)
            ->assertJsonPath('driver_map_max_zoom', 16)
            ->assertJsonPath('driver_map_attribution', '© OpenMapTiles © OpenStreetMap contributors');
    }
}
