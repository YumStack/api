<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\Role;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FcmServiceTest extends TestCase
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
        $this->resetFcmTokenCache();
    }

    protected function tearDown(): void
    {
        $this->resetFcmTokenCache();
        @unlink(storage_path('framework/testing-firebase-sa.json'));
        parent::tearDown();
    }

    private function resetFcmTokenCache(): void
    {
        $ref = new \ReflectionClass(FcmService::class);
        if ($ref->hasProperty('accessTokenCache')) {
            $prop = $ref->getProperty('accessTokenCache');
            $prop->setAccessible(true);
            $prop->setValue(null, null);
        }
    }

    /**
     * @return array{json:string,array:array<string,mixed>,path:string}
     */
    private function fakeServiceAccount(string $projectId = 'yehatransport'): array
    {
        $privateKey = $this->makeTestPrivateKey();

        $sa = [
            'type' => 'service_account',
            'project_id' => $projectId,
            'private_key_id' => 'test-key-id',
            'private_key' => $privateKey,
            'client_email' => 'firebase-adminsdk@test.iam.gserviceaccount.com',
            'client_id' => '1234567890',
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ];

        $path = storage_path('framework/testing-firebase-sa.json');
        @mkdir(dirname($path), 0777, true);
        file_put_contents($path, json_encode($sa));

        return ['json' => json_encode($sa), 'array' => $sa, 'path' => $path];
    }

    private function makeTestPrivateKey(): string
    {
        $key = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'private_key_bits' => 2048,
        ]);
        if ($key !== false) {
            $exported = openssl_pkey_export($key, $privateKey);
            if ($exported && is_string($privateKey) && $privateKey !== '') {
                return $privateKey;
            }
        }

        $script = "const {generateKeyPairSync}=require('crypto');const {privateKey}=generateKeyPairSync('rsa',{modulusLength:2048,privateKeyEncoding:{type:'pkcs1',format:'pem'}});process.stdout.write(privateKey);";
        $cmd = 'node -e ' . escapeshellarg($script);
        $privateKey = shell_exec($cmd);
        $this->assertIsString($privateKey);
        $this->assertStringContainsString('BEGIN RSA PRIVATE KEY', $privateKey);

        return $privateKey;
    }

    private function staffUser(): User
    {
        Role::create([
            'key' => 'dispatcher',
            'name' => 'Dispatcher',
            'permissions' => [
                'notifications' => ['view', 'create', 'edit'],
            ],
        ]);

        $user = User::create([
            'id' => 'usr_dispatcher',
            'company_id' => 'comp_yeha',
            'name' => 'Dispatcher',
            'username' => 'dispatcher',
            'email' => 'dispatcher@test.local',
            'role' => 'dispatcher',
            'status' => 'active',
            'password' => bcrypt('password'),
        ]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function driverWithToken(): Driver
    {
        $driver = Driver::create([
            'id' => 'drv_fcm_1',
            'company_id' => 'comp_yeha',
            'name' => 'Test Driver',
            'first_name' => 'Test',
            'last_name' => 'Driver',
            'phone' => '+251911000001',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'plate_number' => 'AA-1-11111',
            'vehicle_type' => 'sedan',
            'availability' => 'online',
            'verification_status' => 'approved',
            'api_token_hash' => hash('sha256', 'drv-token'),
            'wallet_balance' => 0,
        ]);

        DeviceToken::create([
            'owner_type' => 'driver',
            'owner_id' => $driver->id,
            'platform' => 'android',
            'locale' => 'en',
            'token' => 'fcm-device-token-1',
            'last_seen_at' => now(),
        ]);

        return $driver;
    }

    public function test_diagnose_reports_missing_credentials_and_project_mismatch(): void
    {
        config()->set('services.firebase.project_id', 'yehatransport');
        config()->set('services.firebase.credentials', '/etc/yeha/firebase/missing.json');
        config()->set('services.fcm.enabled', true);
        config()->set('services.fcm.project_id', 'yehatransport');
        config()->set('services.fcm.credentials', '/etc/yeha/firebase/missing.json');

        $svc = app(FcmService::class);
        $missing = $svc->diagnose();
        $this->assertFalse($missing['configured']);
        $this->assertSame('credentials_file_missing', $missing['reason']);

        $sa = $this->fakeServiceAccount('other-project');
        config()->set('services.firebase.project_id', 'yehatransport');
        config()->set('services.firebase.credentials', $sa['path']);
        config()->set('services.fcm.project_id', 'yehatransport');
        config()->set('services.fcm.credentials', $sa['path']);

        $mismatch = $svc->diagnose();
        $this->assertFalse($mismatch['configured']);
        $this->assertSame('project_id_mismatch', $mismatch['reason']);
    }

    public function test_send_v1_accepts_notification_and_reports_firebase_message_name(): void
    {
        $sa = $this->fakeServiceAccount('yehatransport');
        config()->set('services.firebase.project_id', 'yehatransport');
        config()->set('services.firebase.credentials', $sa['path']);
        config()->set('services.fcm.enabled', true);
        config()->set('services.fcm.project_id', 'yehatransport');
        config()->set('services.fcm.credentials', $sa['path']);
        config()->set('services.fcm.timeout', 15);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'oauth-access-token', 'expires_in' => 3600], 200);
            }
            if (str_contains($url, 'fcm.googleapis.com/v1/projects/yehatransport/messages:send')) {
                return Http::response(['name' => 'projects/yehatransport/messages/12345'], 200);
            }
            return Http::response(['error' => 'unexpected:' . $url], 500);
        });

        $svc = app(FcmService::class);
        $result = $svc->sendToToken('device-token-1', 'Hello', 'Body', ['type' => 'admin_broadcast']);

        $this->assertTrue($result['ok']);
        $this->assertSame(200, $result['status']);
        $this->assertSame('projects/yehatransport/messages/12345', $result['firebase_message_id']);

        Http::assertSent(function ($request) {
            $url = $request->url();
            $data = $request->data();
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                if (($request->method() ?? '') === 'HEAD') {
                    return true;
                }
                return ($data['grant_type'] ?? '') === 'urn:ietf:params:oauth:grant-type:jwt-bearer'
                    && !empty($data['assertion'] ?? null);
            }
            return str_contains($url, 'fcm.googleapis.com/v1/projects/yehatransport/messages:send')
                && $request->hasHeader('Authorization', 'Bearer oauth-access-token')
                && data_get($data, 'message.token') === 'device-token-1';
        });
    }

    public function test_send_v1_maps_common_firebase_failures(): void
    {
        $sa = $this->fakeServiceAccount('yehatransport');
        config()->set('services.firebase.project_id', 'yehatransport');
        config()->set('services.firebase.credentials', $sa['path']);
        config()->set('services.fcm.enabled', true);
        config()->set('services.fcm.project_id', 'yehatransport');
        config()->set('services.fcm.credentials', $sa['path']);

        $cases = [
            [401, ['error' => ['status' => 'UNAUTHENTICATED', 'message' => 'Auth error']], 'firebase_authentication_failed'],
            [403, ['error' => ['status' => 'PERMISSION_DENIED', 'message' => 'Permission denied']], 'firebase_permission_denied'],
            [404, ['error' => ['status' => 'NOT_FOUND', 'message' => 'Not found', 'details' => [['errorCode' => 'UNREGISTERED']]]], 'invalid_device_token'],
            [429, ['error' => ['status' => 'RESOURCE_EXHAUSTED', 'message' => 'Quota']], 'firebase_rate_limited'],
            [500, ['error' => ['status' => 'INTERNAL', 'message' => 'Server error']], 'firebase_server_error'],
        ];

        $currentStatus = 0;
        $currentBody = [];
        Http::fake(function ($request) use (&$currentStatus, &$currentBody) {
            $url = $request->url();
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'oauth-access-token', 'expires_in' => 3600], 200);
            }
            if (str_contains($url, 'fcm.googleapis.com/v1/projects/yehatransport/messages:send')) {
                return Http::response($currentBody, $currentStatus);
            }
            return Http::response(['error' => 'unexpected:' . $url], 500);
        });

        foreach ($cases as [$status, $body, $expectedError]) {
            $this->resetFcmTokenCache();
            $currentStatus = $status;
            $currentBody = $body;

            $svc = app(FcmService::class);
            $result = $svc->sendToToken('device-token-1', 'Hello', 'Body', ['type' => 'admin_broadcast']);

            $this->assertFalse($result['ok'], 'Expected failure for status '.$status);
            $this->assertSame($expectedError, $result['error'], 'Unexpected error for status '.$status);
            $this->assertSame($status, $result['status'] ?? null, 'Unexpected HTTP status for '.$expectedError);
        }
    }

    public function test_invalid_unregistered_token_is_deleted(): void
    {
        $sa = $this->fakeServiceAccount('yehatransport');
        config()->set('services.firebase.project_id', 'yehatransport');
        config()->set('services.firebase.credentials', $sa['path']);
        config()->set('services.fcm.enabled', true);
        config()->set('services.fcm.project_id', 'yehatransport');
        config()->set('services.fcm.credentials', $sa['path']);

        $driver = $this->driverWithToken();
        $this->assertDatabaseHas('device_tokens', ['owner_id' => $driver->id, 'token' => 'fcm-device-token-1']);

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'oauth-access-token', 'expires_in' => 3600], 200);
            }
            if (str_contains($url, 'fcm.googleapis.com/v1/projects/yehatransport/messages:send')) {
                return Http::response([
                    'error' => [
                        'status' => 'NOT_FOUND',
                        'message' => 'Requested entity was not found.',
                        'details' => [['errorCode' => 'UNREGISTERED']],
                    ],
                ], 404);
            }
            return Http::response(['error' => 'unexpected:' . $url], 500);
        });

        $svc = app(FcmService::class);
        $result = $svc->sendToToken('fcm-device-token-1', 'Hello', 'Body', ['type' => 'admin_broadcast']);

        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_device_token', $result['error']);
        $this->assertDatabaseMissing('device_tokens', ['token' => 'fcm-device-token-1']);
    }

    public function test_notification_test_send_reports_firebase_acceptance(): void
    {
        $sa = $this->fakeServiceAccount('yehatransport');
        config()->set('services.firebase.project_id', 'yehatransport');
        config()->set('services.firebase.credentials', $sa['path']);
        config()->set('services.fcm.enabled', true);
        config()->set('services.fcm.project_id', 'yehatransport');
        config()->set('services.fcm.credentials', $sa['path']);

        $this->staffUser();
        $driver = $this->driverWithToken();

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return Http::response(['access_token' => 'oauth-access-token', 'expires_in' => 3600], 200);
            }
            if (str_contains($url, 'fcm.googleapis.com/v1/projects/yehatransport/messages:send')) {
                return Http::response(['name' => 'projects/yehatransport/messages/999'], 200);
            }
            return Http::response(['error' => 'unexpected:' . $url], 500);
        });

        $response = $this->postJson('/api/v1/notifications/test', [
            'title' => 'Test title',
            'message' => 'Test body',
            'audience' => 'all',
            'channel' => 'push',
        ]);

        $response->assertCreated();
        $response->assertJsonPath('meta.fcmConfigured', true);
        $response->assertJsonPath('meta.pushAcceptedByFirebase', 1);
        $response->assertJsonPath('meta.pushFailed', 0);
        $this->assertStringContainsString('Firebase accepted', (string) $response->json('meta.fcmMessage'));

        $this->assertDatabaseHas('driver_notifications', [
            'driver_id' => $driver->id,
            'title' => 'Test title',
        ]);
    }
}
