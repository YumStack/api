<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\BackupSetting;
use App\Services\GoogleDriveBackupService;
use App\Models\BackupHistory;
use App\Models\GoogleDriveToken;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('yeha:housekeeping --days=14')->dailyAt('03:10')->name('yeha.housekeeping');

// Dynamic Google Drive Backup Scheduler
$scheduleCallback = function () {
    try {
        $settings = BackupSetting::first();
        if (!$settings || !$settings->is_enabled) {
            return;
        }

        $service = app(GoogleDriveBackupService::class);
        $result = $service->createAndUploadBackup();

        if ($result['success']) {
            // Retention check
            $retention = $settings->retention_count ?? 3;
            $successBackups = BackupHistory::where('status', 'success')->latest()->get();

            if ($successBackups->count() > $retention) {
                $toDelete = $successBackups->skip($retention);
                foreach ($toDelete as $old) {
                    try {
                        // Delete from Google Drive if possible or just history
                        $old->delete();
                    } catch (\Exception $e) {}
                }
            }
        }
    } catch (\Exception $e) {
        \Illuminate\Support\Facades\Log::error('Scheduled Google Drive backup failed: ' . $e->getMessage());
    }
};

$event = Schedule::call($scheduleCallback)->name('google.drive.dynamic.backup')->withoutOverlapping();

// Frequency mapping (guarded: DB/table may not exist during fresh deploy/package discovery)
$frequency = 'hourly';
try {
    if (\Illuminate\Support\Facades\Schema::hasTable('backup_settings')) {
        $frequency = BackupSetting::value('frequency') ?: 'hourly';
    }
} catch (\Throwable $e) {
    $frequency = 'hourly';
}
if ($frequency === 'everyMinute') {
    $event->everyMinute();
} elseif ($frequency === 'everyTwoMinutes') {
    $event->everyTwoMinutes();
} elseif ($frequency === 'daily') {
    $event->dailyAt('02:00');
} else {
    $event->hourly();
}
