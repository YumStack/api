<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Models\BackupSetting;
use App\Services\GoogleDriveBackupService;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('yeha:housekeeping --days=14')->dailyAt('03:10')->name('yeha.housekeeping');

Schedule::call(function () {
    try {
        $result = app(\App\Services\DriverDocumentStorageService::class)->cleanupExpired();
        if (($result['expired_uploads'] ?? 0) > 0 || ($result['deleted_orphan_files'] ?? 0) > 0) {
            \Illuminate\Support\Facades\Log::info('Driver registration temp cleanup', $result);
        }
    } catch (\Throwable $e) {
        \Illuminate\Support\Facades\Log::warning('Driver registration temp cleanup failed: '.$e->getMessage());
    }
})->hourly()->name('driver.registration.temp.cleanup')->withoutOverlapping();

// Dynamic Google Drive Backup Scheduler.
// Settings are read on every `schedule:run` invocation so toggling Automatic Backup
// or changing the frequency in /settings/backups takes effect immediately.
try {
    $scheduleReady = \Illuminate\Support\Facades\Schema::hasTable('backup_settings');
    $settings = $scheduleReady ? BackupSetting::first() : null;
} catch (\Throwable $e) {
    $scheduleReady = false;
    $settings = null;
}

if ($scheduleReady && $settings && $settings->is_enabled) {
    $scheduleCallback = function () {
        try {
            $current = BackupSetting::first();
            if (!$current || !$current->is_enabled) {
                return;
            }

            $service = app(GoogleDriveBackupService::class);
            $result = $service->createAndUploadBackup();

            if (!$result['success']) {
                \Illuminate\Support\Facades\Log::warning('Scheduled Google Drive backup failed: ' . $result['error']);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Scheduled Google Drive backup failed: ' . $e->getMessage());
        }
    };

    $event = Schedule::call($scheduleCallback)
        ->name('google.drive.dynamic.backup')
        ->withoutOverlapping();

    switch ($settings->frequency) {
        case 'everyMinute':
            $event->everyMinute();
            break;
        case 'everyTwoMinutes':
            $event->everyTwoMinutes();
            break;
        case 'daily':
            $event->dailyAt('02:00');
            break;
        case 'weekly':
            $event->weeklyOn(0, '02:00');
            break;
        default:
            $event->hourly();
            break;
    }
}
