<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\AuthController;
use App\Logging\SensitiveDataProcessor;
use App\Models\AuditLog;
use App\Models\Driver;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\CentrifugoService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use DatabaseMigrations;

    public function runDatabaseMigrations(): void
    {
        $this->artisan('migrate:fresh');
        $this->app[\Illuminate\Contracts\Console\Kernel::class]->setArtisan(null);
    }

    private function superAdmin(string $password = 'SuperSecret!2027'): User
    {
        $hash = Hash::make($password);
        SystemSetting::setValue('superadmin_account', [
            'name' => 'Super Admin',
            'username' => 'Yeha.superAdmin',
            'email' => 'superadmin@yeha.local',
            'password_hash' => $hash,
        ]);

        return User::create([
            'id' => 'usr_superadmin',
            'company_id' => 'comp_yeha',
            'name' => 'Super Admin',
            'username' => 'Yeha.superAdmin',
            'email' => 'superadmin@yeha.local',
            'role' => 'super_admin',
            'status' => 'active',
            'password' => $password,
        ]);
    }

    public function test_no_hardcoded_superadmin_password_constant(): void
    {
        $this->assertFalse(defined(AuthController::class.'::SUPERADMIN_DEFAULT_PASSWORD'));
    }

    public function test_superadmin_login_requires_configured_hash_and_issues_expiring_token(): void
    {
        $this->superAdmin('CorrectHorse!99');

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'Yeha.superAdmin',
            'password' => 'wrong-password',
        ])->assertStatus(401);

        $response = $this->postJson('/api/v1/auth/login', [
            'identifier' => 'Yeha.superAdmin',
            'password' => 'CorrectHorse!99',
        ])->assertOk()->assertJsonPath('user.role', 'super_admin');

        $token = $response->json('token');
        $this->assertIsString($token);
        $record = PersonalAccessToken::findToken($token);
        $this->assertNotNull($record);
        $this->assertNotNull($record->expires_at);
        $this->assertTrue($record->expires_at->greaterThan(now()->addDays(6)));

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_succeeded']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_failed']);
    }

    public function test_repeated_failed_logins_are_throttled(): void
    {
        $this->superAdmin('CorrectHorse!99');
        config(['auth.login_max_attempts' => 3]);

        for ($i = 0; $i < 3; $i++) {
            $this->postJson('/api/v1/auth/login', [
                'identifier' => 'Yeha.superAdmin',
                'password' => 'bad-'.$i,
            ])->assertStatus(401);
        }

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'Yeha.superAdmin',
            'password' => 'CorrectHorse!99',
        ])->assertStatus(429)->assertJsonPath('message', 'too_many_attempts');

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.login_throttled']);
    }

    public function test_demo_role_is_opt_in_and_never_issues_super_admin(): void
    {
        Role::create(['key' => 'call_center', 'name' => 'Call Center', 'is_system' => true, 'permissions' => ['rides' => ['view']]]);
        User::create([
            'id' => 'usr_cc',
            'company_id' => 'comp_yeha',
            'name' => 'Call Center',
            'username' => 'cc',
            'email' => 'cc@test.local',
            'role' => 'call_center',
            'status' => 'active',
            'password' => 'password',
        ]);

        $this->postJson('/api/v1/auth/demo-role', ['role' => 'call_center'])
            ->assertStatus(404)->assertJsonPath('message', 'demo_role_unavailable');

        config(['auth.demo_role_enabled' => true]);
        $this->postJson('/api/v1/auth/demo-role', ['role' => 'super_admin'])
            ->assertStatus(422);

        $this->postJson('/api/v1/auth/demo-role', ['role' => 'call_center'])
            ->assertOk()->assertJsonPath('user.role', 'call_center');
    }

    public function test_rbac_enforces_role_permissions_on_staff_routes(): void
    {
        Role::create(['key' => 'call_center', 'name' => 'Call Center', 'is_system' => true, 'permissions' => ['rides' => ['view']]]);
        Role::create(['key' => 'finance_manager', 'name' => 'Finance', 'is_system' => true, 'permissions' => ['finance' => ['view']]]);

        $callCenter = User::create([
            'id' => 'usr_cc', 'company_id' => 'comp_yeha', 'name' => 'CC', 'username' => 'cc',
            'email' => 'cc@test.local', 'role' => 'call_center', 'status' => 'active', 'password' => 'password',
        ]);
        $inactive = User::create([
            'id' => 'usr_inactive', 'company_id' => 'comp_yeha', 'name' => 'Off', 'username' => 'off',
            'email' => 'off@test.local', 'role' => 'finance_manager', 'status' => 'inactive', 'password' => 'password',
        ]);

        $this->getJson('/api/v1/rides')->assertUnauthorized();

        $staffToken = $callCenter->createToken('test-session')->plainTextToken;
        $this->withToken($staffToken)->getJson('/api/v1/rides')->assertOk();
        $this->withToken($staffToken)->getJson('/api/v1/finance/transactions')->assertForbidden();
        $this->withToken($staffToken)->putJson('/api/v1/settings/fcm', ['enabled' => false])->assertForbidden();

        $this->withToken($staffToken)->postJson('/api/v1/auth/logout')->assertOk()->assertJsonPath('message', 'logged_out');
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->app['auth']->forgetGuards();
        $this->withToken($staffToken)->getJson('/api/v1/auth/me')->assertUnauthorized();

        Sanctum::actingAs($inactive);
        $this->getJson('/api/v1/finance/transactions')->assertForbidden();

        $this->superAdmin();
        Sanctum::actingAs(User::where('role', 'super_admin')->firstOrFail());
        $this->getJson('/api/v1/finance/transactions')->assertOk();
    }

    public function test_driver_token_expiry_and_logout_revocation(): void
    {
        $driver = Driver::create([
            'id' => 'drv_sec',
            'company_id' => 'comp_yeha',
            'name' => 'Security Driver',
            'phone' => '+251911000111',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'TG-3-P00111',
            'vehicle_type' => 'sedan',
            'verification_status' => 'approved',
            'availability' => 'offline',
            'api_token_hash' => hash('sha256', 'security-token'),
            'api_token_expires_at' => now()->subMinute(),
        ]);

        $this->withToken('security-token')
            ->getJson('/api/v1/driver/availability')
            ->assertUnauthorized();

        $driver->forceFill(['api_token_expires_at' => now()->addDay()])->save();

        $this->withToken('security-token')
            ->getJson('/api/v1/driver/availability')
            ->assertOk();

        $this->withToken('security-token')
            ->postJson('/api/v1/driver/logout')
            ->assertOk();

        $this->withToken('security-token')
            ->getJson('/api/v1/driver/availability')
            ->assertUnauthorized();
    }

    public function test_api_responses_include_security_headers_and_no_store(): void
    {
        $this->getJson('/api/v1/public/settings')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_centrifugo_rejects_wildcard_and_cross_prefix_channels(): void
    {
        config([
            'services.centrifugo.api_key' => 'test-api-key',
            'services.centrifugo.token_hmac_secret_key' => 'test-hmac-secret',
            'services.centrifugo.channel_prefix' => 'yeha',
        ]);
        $service = app(CentrifugoService::class);

        $tokens = $service->subscriptionTokens('driver:drv_1', ['yeha:driver:drv_1']);
        $this->assertArrayHasKey('yeha:driver:drv_1', $tokens);

        foreach (['yeha:driver:*', 'other:driver:drv_1'] as $channel) {
            try {
                $service->subscriptionTokens('driver:drv_1', [$channel]);
                $this->fail('Expected InvalidArgumentException for '.$channel);
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_log_processor_redacts_secrets(): void
    {
        $processor = new SensitiveDataProcessor();
        $record = $processor([
            'message' => 'Authorization: Bearer abcdefghijklmnopqrstuvwxyz1234',
            'context' => [
                'password' => 'plaintext',
                'nested' => ['api_key' => 'secret-key', 'safe' => 'ok'],
            ],
            'extra' => [],
        ]);

        $this->assertSame('[redacted]', $record['context']['password']);
        $this->assertSame('[redacted]', $record['context']['nested']['api_key']);
        $this->assertSame('ok', $record['context']['nested']['safe']);
        $this->assertStringContainsString('[redacted]', $record['message']);
        $this->assertStringNotContainsString('plaintext', json_encode($record));
    }
}
