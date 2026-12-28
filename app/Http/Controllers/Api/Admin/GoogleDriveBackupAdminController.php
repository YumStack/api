<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\BackupHistory;
use App\Models\RestoreHistory;
use App\Services\GoogleDriveBackupService;
use Illuminate\Http\Request;

class GoogleDriveBackupAdminController extends Controller
{
    public function index()
    {
        return [
            'history' => BackupHistory::latest()->paginate(20),
            'restore_history' => RestoreHistory::latest()->paginate(20),
            'settings' => \App\Models\BackupSetting::firstOrCreate([], [
                'is_enabled' => true,
                'frequency' => 'hourly',
                'retention_count' => 3
            ])
        ];
    }

    public function updateSettings(Request $request)
    {
        $settings = \App\Models\BackupSetting::first();
        $settings->update($request->validate([
            'is_enabled' => 'boolean',
            'frequency' => 'string',
            'retention_count' => 'integer',
            'backup_folder_id' => 'string|nullable',
        ]));
        return response()->json(['message' => 'Settings updated', 'data' => $settings]);
    }

    public function triggerBackup(GoogleDriveBackupService $backupService)
    {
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
            return response()->json(['message' => 'Database restored successfully']);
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

    public function downloadBackup($id)
    {
        $backup = BackupHistory::findOrFail($id);
        $storagePath = storage_path('app/backups/' . $backup->filename);

        if (!file_exists($storagePath)) {
            abort(404, 'Backup file not found on server.');
        }

        return response()->download($storagePath, $backup->filename, [
            'Content-Type' => 'application/octet-stream',
        ]);
    }
}
