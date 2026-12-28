<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\GoogleDriveBackupService;

class BackupToGoogleDriveCommand extends Command
{
    protected $signature = 'backup:google-drive';
    protected $description = 'Create encrypted database backup and upload to Google Drive';

    public function handle(GoogleDriveBackupService $backupService)
    {
        $this->info('Starting Google Drive database backup...');

        $result = $backupService->createAndUploadBackup();

        if ($result['success']) {
            $this->info('Backup successfully uploaded to Google Drive! File ID: ' . $result['drive_file_id']);
        } else {
            $this->error('Backup failed: ' . ($result['error'] ?? 'Unknown error'));
        }
    }
}
