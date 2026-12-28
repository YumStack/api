<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackupHistory;
use App\Models\BackupSetting;
use App\Models\RestoreHistory;
use App\Services\GoogleDriveBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Throwable;

class GoogleDriveBackupAdminController extends Controller
{
    public function index(GoogleDriveBackupService $backupService)
    {
        $settings = Schema::hasTable('backup_settings')
            ? BackupSetting::firstOrCreate([], [
                'is_enabled' => true,
                'frequency' => 'hourly',
                'retention_count' => 3,
                'compression' => 'gz',
            ])
            : null;

        return [
            'history' => Schema::hasTable('backup_history') ? BackupHistory::latest()->paginate(20) : ['data' => []],
            'restore_history' => Schema::hasTable('restore_history') ? RestoreHistory::latest()->paginate(20) : ['data' => []],
            'settings' => $settings,
            'google' => $backupService->diagnostics(),
        ];
    }

    public function googleStatus(GoogleDriveBackupService $backupService)
    {
        return response()->json($backupService->diagnostics());
    }

    public function updateSettings(Request $request)
    {
        $validated = $request->validate([
            'is_enabled' => 'boolean',
            'frequency' => 'string|in:everyMinute,everyTwoMinutes,hourly,daily,weekly',
            'retention_count' => 'integer|min:1|max:50',
            'compression' => 'string|in:sql,gz',
            'backup_folder_id' => 'string|nullable',
        ]);

        $settings = BackupSetting::firstOrCreate([], [
            'is_enabled' => true,
            'frequency' => 'hourly',
            'retention_count' => 3,
        ]);
        $settings->update($validated);

        return response()->json(['message' => 'Settings updated', 'data' => $settings]);
    }

    public function triggerBackup(GoogleDriveBackupService $backupService)
    {
        $diagnostics = $backupService->diagnostics();
        if ($diagnostics['missing_tables']) {
            return response()->json([
                'message' => 'Backup failed',
                'error' => 'Missing backup tables: ' . implode(', ', $diagnostics['missing_tables']) . '. Run php artisan migrate --force on the server.',
            ], 500);
        }

        $result = $backupService->createAndUploadBackup();

        if ($result['success']) {
            return response()->json(['message' => 'Backup successful', 'data' => $result]);
        }

        return response()->json(['message' => 'Backup failed', 'error' => $result['error']], 500);
    }

    public function restoreBackup(Request $request, $id, GoogleDriveBackupService $backupService)
    {
        $result = $backupService->restoreBackup($id);
        if ($result['success']) {
            return response()->json(['message' => $result['message'] ?? 'Database restored successfully']);
        }

        return response()->json(['message' => 'Restore failed', 'error' => $result['error']], 500);
    }

    public function deleteBackup($id, GoogleDriveBackupService $backupService)
    {
        $result = $backupService->deleteBackup($id);
        if ($result['success']) {
            return response()->json(['message' => 'Backup deleted successfully']);
        }

        return response()->json(['message' => 'Delete failed', 'error' => $result['error']], 500);
    }

    public function downloadBackup($id, GoogleDriveBackupService $backupService)
    {
        try {
            $backup = BackupHistory::findOrFail($id);
            $content = $backupService->downloadBackupFile($backup);

            $contentType = match (true) {
                str_ends_with($backup->filename, '.sql.gz') => 'application/gzip',
                str_ends_with($backup->filename, '.sql') => 'application/sql',
                default => 'application/octet-stream',
            };

            return response($content, 200, [
                'Content-Type' => $contentType,
                'Content-Disposition' => 'attachment; filename="' . basename($backup->filename) . '"',
            ]);
        } catch (Throwable $e) {
            return response()->json(['message' => 'Download failed', 'error' => $e->getMessage()], 500);
        }
    }
}
