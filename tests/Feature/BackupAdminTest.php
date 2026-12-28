<?php

namespace Tests\Feature;

use App\Models\BackupHistory;
use App\Models\User;
use App\Services\GoogleDriveBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BackupAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function fakeService(): GoogleDriveBackupService
    {
        return new class extends GoogleDriveBackupService
        {
            public bool $connected = true;

            public function __construct()
            {
                // Skip real Google API initialization in tests.
            }

            public function isConnected(): bool
            {
                return $this->connected;
            }

            public function connectedAccount(): ?string
            {
                return 'driver@example.test';
            }

            public function diagnostics(): array
            {
                return [
                    'configured' => true,
                    'missing_tables' => [],
                    'token_saved' => true,
                    'connected' => true,
                    'account' => 'driver@example.test',
                    'auth_url' => 'https://ride.sebrisat.com/google-drive/auth',
                ];
            }

            public function createAndUploadBackup(): array
            {
                return ['success' => true, 'filename' => 'yeha_ride_backup_test.sql', 'drive_file_id' => 'drive_1'];
            }

            public function restoreBackup($backupId): array
            {
                return ['success' => true, 'message' => 'Database restored successfully after safety backup.'];
            }

            public function downloadBackupFile(BackupHistory $backup): string
            {
                return 'encrypted-content';
            }

            public function deleteBackup($backupId): array
            {
                return ['success' => true];
            }
        };
    }

    public function test_admin_backup_routes_use_authenticated_http_contract(): void
    {
        $this->app->instance(GoogleDriveBackupService::class, $this->fakeService());

        $this->getJson('/api/v1/admin/backups')->assertUnauthorized();

        $user = new User();
        $user->id = 'usr_backup_admin';
        $user->name = 'Backup Admin';
        $user->email = 'backup-admin@test.local';
        $user->password = bcrypt('password');
        $user->role = 'super_admin';
        $user->save();

        Sanctum::actingAs($user);

        $this->getJson('/api/v1/admin/backups/google-status')
            ->assertOk()
            ->assertJsonPath('connected', true)
            ->assertJsonPath('account', 'driver@example.test');

        $this->getJson('/api/v1/admin/backups')
            ->assertOk()
            ->assertJsonPath('google.connected', true);

        $this->putJson('/api/v1/admin/backups/settings', [
            'is_enabled' => true,
            'frequency' => 'daily',
            'retention_count' => 5,
        ])->assertOk()->assertJsonPath('data.frequency', 'daily');

        $this->putJson('/api/v1/admin/backups/settings', [
            'is_enabled' => false,
            'frequency' => 'weekly',
            'compression' => 'gz',
        ])->assertOk()
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.frequency', 'weekly')
            ->assertJsonPath('data.compression', 'gz');

        $this->putJson('/api/v1/admin/backups/settings', ['compression' => 'sql'])
            ->assertOk()
            ->assertJsonPath('data.compression', 'sql');

        $this->postJson('/api/v1/admin/backups/trigger')
            ->assertOk()
            ->assertJsonPath('data.filename', 'yeha_ride_backup_test.sql');

        $backup = BackupHistory::create([
            'filename' => 'yeha_ride_backup_test.sql',
            'drive_file_id' => 'drive_1',
            'size_bytes' => 1024,
            'status' => 'success',
            'completed_at' => now(),
        ]);

        $this->postJson("/api/v1/admin/backups/restore/{$backup->id}")
            ->assertOk()
            ->assertJsonPath('message', 'Database restored successfully after safety backup.');

        $this->get("/api/v1/admin/backups/download/{$backup->id}")
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename="yeha_ride_backup_test.sql"');

        $this->deleteJson("/api/v1/admin/backups/delete/{$backup->id}")
            ->assertOk();
    }
}
