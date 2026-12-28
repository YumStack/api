<?php

namespace App\Services;

use App\Models\BackupHistory;
use App\Models\BackupSetting;
use App\Models\GoogleDriveToken;
use App\Models\RestoreHistory;
use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Oauth2;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

class GoogleDriveBackupService
{
    protected ?Client $client = null;

    protected ?Drive $service = null;

    protected ?GoogleDriveToken $tokenRecord = null;

    public function __construct()
    {
        $this->initializeDrive();
    }

    public function isConnected(): bool
    {
        return $this->service !== null;
    }

    public function connectedAccount(): ?string
    {
        return $this->tokenRecord?->account_email;
    }

    public function diagnostics(): array
    {
        $requiredTables = ['google_drive_tokens', 'backup_history', 'restore_history', 'backup_settings'];
        $missingTables = array_values(array_filter(
            $requiredTables,
            fn (string $table) => ! Schema::hasTable($table)
        ));

        $clientId = (string) Config::get('services.google_drive.client_id', '');
        $clientSecret = (string) Config::get('services.google_drive.client_secret', '');
        $redirect = (string) Config::get('services.google_drive.redirect', '');

        $token = Schema::hasTable('google_drive_tokens') ? GoogleDriveToken::query()->latest()->first() : null;

        return [
            'configured' => $clientId !== '' && $clientSecret !== '' && $redirect !== '',
            'missing_tables' => $missingTables,
            'token_saved' => $token !== null && ! empty($token->refresh_token),
            'access_token_expired' => $token ? ($token->expires_at ? $token->expires_at->isPast() : false) : null,
            'connected' => $this->isConnected(),
            'account' => $this->connectedAccount(),
            'auth_url' => url('/google-drive/auth'),
        ];
    }

    protected function initializeDrive(): void
    {
        $this->client = null;
        $this->service = null;
        $this->tokenRecord = null;

        $clientId = (string) Config::get('services.google_drive.client_id', '');
        $clientSecret = (string) Config::get('services.google_drive.client_secret', '');
        $redirect = (string) Config::get('services.google_drive.redirect', '');

        if ($clientId === '' || $clientSecret === '' || $redirect === '') {
            return;
        }

        if (! Schema::hasTable('google_drive_tokens')) {
            return;
        }

        try {
            $tokenRecord = GoogleDriveToken::query()->latest()->first();
            if (! $tokenRecord || empty($tokenRecord->access_token)) {
                return;
            }

            $client = new Client();
            $client->setClientId($clientId);
            $client->setClientSecret($clientSecret);
            $client->setRedirectUri($redirect);
            $client->addScope(Drive::DRIVE_FILE);
            $client->addScope(Oauth2::USERINFO_EMAIL);
            $client->setAccessType('offline');
            $client->setPrompt('consent');

            $created = $tokenRecord->updated_at?->timestamp ?? time();
            $client->setAccessToken([
                'access_token' => $tokenRecord->access_token,
                'refresh_token' => $tokenRecord->refresh_token,
                'expires_in' => (int) ($tokenRecord->expires_in ?? 3600),
                'created' => $created,
            ]);

            if ($client->isAccessTokenExpired()) {
                if (! $tokenRecord->refresh_token) {
                    Log::warning('Google Drive token expired without refresh token; reconnect required.');
                    return;
                }

                $refreshed = $client->fetchAccessTokenWithRefreshToken($tokenRecord->refresh_token);
                if (isset($refreshed['error'])) {
                    Log::warning('Google Drive token refresh failed', ['error' => $refreshed['error']]);
                    return;
                }

                $tokenRecord->access_token = $refreshed['access_token'];
                if (! empty($refreshed['refresh_token'])) {
                    $tokenRecord->refresh_token = $refreshed['refresh_token'];
                }
                $tokenRecord->expires_in = (int) ($refreshed['expires_in'] ?? 3600);
                $tokenRecord->expires_at = now()->addSeconds($tokenRecord->expires_in);
                $tokenRecord->save();

                $client->setAccessToken($refreshed);
            }

            $this->client = $client;
            $this->service = new Drive($client);
            $this->tokenRecord = $tokenRecord;
        } catch (Throwable $e) {
            Log::warning('Google Drive initialization failed', ['error' => $e->getMessage()]);
        }
    }

    public function createAndUploadBackup(): array
    {
        $lock = Cache::lock('yeha_backup_lock', 180);
        if (! $lock->get()) {
            return ['success' => false, 'error' => 'Another backup or restore process is currently running.'];
        }

        try {
            return $this->performBackup();
        } finally {
            $lock->release();
        }
    }

    protected function performBackup(): array
    {
        if (! $this->service) {
            return ['success' => false, 'error' => 'Not authenticated with Google Drive. Connect Google Drive first.'];
        }

        $timestamp = now()->format('Y-m-d_H-i-s');
        $filename = "yeha_ride_backup_{$timestamp}.sql";
        $storageDir = storage_path('app/backups');

        if (! is_dir($storageDir) && ! @mkdir($storageDir, 0755, true) && ! is_dir($storageDir)) {
            return ['success' => false, 'error' => 'Unable to create local backup directory.'];
        }

        $sqlPath = "{$storageDir}/{$filename}";
        $gzPath = "{$sqlPath}.gz";
        $outputFilename = $filename;
        $outputPath = $sqlPath;
        $mimeType = 'text/x-sql';

        try {
            $this->exportDatabase($sqlPath);

            if (! is_file($sqlPath) || filesize($sqlPath) === 0) {
                throw new \RuntimeException('Database export produced an empty file.');
            }

            if ($this->backupCompression() === 'gz') {
                $gzData = gzencode((string) file_get_contents($sqlPath), 9);
                if ($gzData === false) {
                    throw new \RuntimeException('Failed to compress database export.');
                }
                if (file_put_contents($gzPath, $gzData) === false) {
                    throw new \RuntimeException('Failed to write compressed backup file.');
                }
                $outputPath = $gzPath;
                $outputFilename = basename($gzPath);
                $mimeType = 'application/gzip';
            }

            $uploadContent = (string) file_get_contents($outputPath);
            $fileSize = filesize($outputPath) ?: strlen($uploadContent);

            $folderId = $this->resolveFolderId();
            $fileMetadata = new DriveFile([
                'name' => $outputFilename,
            ]);
            if ($folderId) {
                $fileMetadata->setParents([$folderId]);
            }

            $driveFile = $this->service->files->create($fileMetadata, [
                'data' => $uploadContent,
                'mimeType' => $mimeType,
                'uploadType' => 'multipart',
                'fields' => 'id, name, size',
            ]);

            BackupHistory::create([
                'filename' => $outputFilename,
                'drive_file_id' => $driveFile->getId(),
                'size_bytes' => $fileSize,
                'status' => 'success',
                'completed_at' => now(),
            ]);

            $this->pruneLocalBackups($storageDir);
            $this->pruneOldRemoteBackups();

            return [
                'success' => true,
                'drive_file_id' => $driveFile->getId(),
                'filename' => $outputFilename,
                'size_bytes' => $fileSize,
            ];
        } catch (Throwable $e) {
            Log::error('Google Drive backup failed', ['error' => $e->getMessage()]);
            if (Schema::hasTable('backup_history')) {
                BackupHistory::create([
                    'filename' => $outputFilename,
                    'size_bytes' => 0,
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 500),
                    'completed_at' => now(),
                ]);
            }

            return ['success' => false, 'error' => $e->getMessage()];
        } finally {
            @unlink($sqlPath);
            @unlink($gzPath);
        }
    }

    public function restoreBackup($backupId): array
    {
        $lock = Cache::lock('yeha_backup_lock', 240);
        if (! $lock->get()) {
            return ['success' => false, 'error' => 'Another backup or restore process is currently running.'];
        }

        $filename = 'unknown';
        try {
            $backup = BackupHistory::where('status', 'success')->findOrFail($backupId);
            $filename = $backup->filename;

            if (! $this->service) {
                throw new \RuntimeException('Not authenticated with Google Drive. Connect Google Drive first.');
            }
            if (! $backup->drive_file_id) {
                throw new \RuntimeException('Selected backup has no Google Drive file ID.');
            }

            $storageDir = storage_path('app/backups');
            if (! is_dir($storageDir) && ! @mkdir($storageDir, 0755, true) && ! is_dir($storageDir)) {
                throw new \RuntimeException('Unable to create local backup directory.');
            }

            // Safety backup of the current database before importing (same lock, no nesting).
            $safety = $this->performBackup();
            if (! $safety['success']) {
                throw new \RuntimeException('Safety backup failed; restore aborted: ' . $safety['error']);
            }

            $downloadPath = "{$storageDir}/restore_{$backup->id}.download";
            $sqlPath = "{$storageDir}/restore_{$backup->id}.sql";

            try {
                $payload = $this->downloadDriveFile($backup->drive_file_id);
                file_put_contents($downloadPath, $payload);

                $sqlContent = $this->decodeBackupPayload($filename, $payload);
                if (trim($sqlContent) === '') {
                    throw new \RuntimeException('Backup file contains no SQL statements.');
                }
                file_put_contents($sqlPath, $sqlContent);

                $this->importDatabase($sqlPath);

                RestoreHistory::create([
                    'filename' => $filename,
                    'status' => 'success',
                    'restored_at' => now(),
                ]);

                return ['success' => true, 'message' => 'Database restored successfully after safety backup.'];
            } finally {
                @unlink($downloadPath);
                @unlink($sqlPath);
            }
        } catch (Throwable $e) {
            Log::error('Google Drive restore failed', ['error' => $e->getMessage()]);
            if (Schema::hasTable('restore_history')) {
                RestoreHistory::create([
                    'filename' => $filename,
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 500),
                    'restored_at' => now(),
                ]);
            }

            return ['success' => false, 'error' => $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    public function downloadBackupFile(BackupHistory $backup): string
    {
        if (! $this->service) {
            throw new \RuntimeException('Not authenticated with Google Drive.');
        }
        if (! $backup->drive_file_id) {
            throw new \RuntimeException('Backup has no Google Drive file ID.');
        }

        return $this->downloadDriveFile($backup->drive_file_id);
    }

    public function deleteBackup($backupId): array
    {
        try {
            $backup = BackupHistory::findOrFail($backupId);

            if ($backup->drive_file_id && $this->service) {
                try {
                    $this->service->files->delete($backup->drive_file_id);
                } catch (Throwable $e) {
                    Log::warning('Google Drive file delete skipped', ['error' => $e->getMessage()]);
                }
            }

            $localPath = storage_path('app/backups/' . basename($backup->filename));
            if (is_file($localPath)) {
                @unlink($localPath);
            }

            $backup->delete();

            return ['success' => true];
        } catch (Throwable $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    protected function downloadDriveFile(string $driveFileId): string
    {
        $response = $this->service->files->get($driveFileId, ['alt' => 'media']);
        $body = is_object($response) && method_exists($response, 'getBody')
            ? (string) $response->getBody()->getContents()
            : (string) $response;

        if ($body === '') {
            throw new \RuntimeException('Downloaded backup file is empty.');
        }

        return $body;
    }

    protected function resolveFolderId(): ?string
    {
        $setting = Schema::hasTable('backup_settings') ? BackupSetting::query()->first() : null;
        $folderId = $setting?->backup_folder_id ?: Config::get('services.google_drive.folder_id');

        return $folderId ? (string) $folderId : null;
    }

    protected function backupCompression(): string
    {
        $setting = Schema::hasTable('backup_settings') && Schema::hasColumn('backup_settings', 'compression')
            ? BackupSetting::query()->first()
            : null;

        $compression = (string) ($setting?->compression ?: 'gz');

        return in_array($compression, ['sql', 'gz'], true) ? $compression : 'gz';
    }

    protected function decodeBackupPayload(string $filename, string $payload): string
    {
        // Legacy encrypted backups (.sql.gz.enc) remain restorable.
        if (str_ends_with($filename, '.gz.enc')) {
            $ivLength = openssl_cipher_iv_length('aes-256-gcm');
            if (strlen($payload) < $ivLength + 16) {
                throw new \RuntimeException('Backup file is corrupted or truncated.');
            }

            $iv = substr($payload, 0, $ivLength);
            $tag = substr($payload, $ivLength, 16);
            $encryptedData = substr($payload, $ivLength + 16);

            $gzData = openssl_decrypt($encryptedData, 'aes-256-gcm', $this->getEncryptionKey(), OPENSSL_RAW_DATA, $iv, $tag);
            if ($gzData === false) {
                throw new \RuntimeException('Decryption integrity check failed. Invalid key or corrupted file.');
            }

            $sqlContent = gzdecode($gzData);
            if ($sqlContent === false) {
                throw new \RuntimeException('Decompression failed. Corrupted Gzip file.');
            }

            return $sqlContent;
        }

        if (str_ends_with($filename, '.gz')) {
            $sqlContent = gzdecode($payload);
            if ($sqlContent === false) {
                throw new \RuntimeException('Decompression failed. Corrupted Gzip file.');
            }

            return $sqlContent;
        }

        // Standard .sql backup: verify it looks like a SQL dump rather than binary data.
        if (str_contains($payload, "\0") || ! preg_match('/(CREATE TABLE|INSERT INTO|DROP TABLE|SET FOREIGN_KEY_CHECKS|-- MySQL dump)/i', $payload)) {
            throw new \RuntimeException('Backup file does not contain a valid SQL dump.');
        }

        return $payload;
    }

    protected function pruneLocalBackups(string $storageDir): void
    {
        $files = array_merge(
            glob($storageDir . DIRECTORY_SEPARATOR . 'yeha_ride_backup_*.sql') ?: [],
            glob($storageDir . DIRECTORY_SEPARATOR . 'yeha_ride_backup_*.sql.gz') ?: [],
            glob($storageDir . DIRECTORY_SEPARATOR . 'yeha_ride_backup_*.sql.gz.enc') ?: []
        );
        if (count($files) <= 5) {
            return;
        }
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        foreach (array_slice($files, 5) as $old) {
            @unlink($old);
        }
    }

    protected function pruneOldRemoteBackups(): void
    {
        $setting = Schema::hasTable('backup_settings') ? BackupSetting::query()->first() : null;
        $retention = max(1, (int) ($setting?->retention_count ?: 3));

        $successBackups = BackupHistory::where('status', 'success')
            ->whereNotNull('drive_file_id')
            ->latest()
            ->get();

        foreach ($successBackups->skip($retention) as $old) {
            try {
                if ($old->drive_file_id) {
                    $this->service->files->delete($old->drive_file_id);
                }
                $localPath = storage_path('app/backups/' . basename($old->filename));
                if (is_file($localPath)) {
                    @unlink($localPath);
                }
                $old->delete();
            } catch (Throwable $e) {
                Log::warning('Old backup cleanup failed', ['error' => $e->getMessage()]);
            }
        }
    }

    protected function getEncryptionKey(): string
    {
        $key = (string) config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }

        return hash('sha256', $key, true);
    }

    protected function exportDatabase(string $sqlPath): void
    {
        $dbHost = (string) Config::get('database.connections.mysql.host', '127.0.0.1');
        $dbPort = (string) Config::get('database.connections.mysql.port', '3306');
        $dbName = (string) Config::get('database.connections.mysql.database', '');
        $dbUser = (string) Config::get('database.connections.mysql.username', '');
        $dbPass = (string) Config::get('database.connections.mysql.password', '');

        $mysqldumpAvailable = false;
        $whichCode = 0;
        @exec('command -v mysqldump 2>/dev/null', $whichOut, $whichCode);
        $mysqldumpAvailable = $whichCode === 0 && ! empty($whichOut);

        if ($mysqldumpAvailable && $dbName !== '') {
            $envPrefix = $dbPass !== '' ? 'MYSQL_PWD=' . escapeshellarg($dbPass) . ' ' : '';
            $command = sprintf(
                '%smysqldump --user=%s --host=%s --port=%s --no-tablespaces --single-transaction --quick --routines --triggers --hex-blob %s > %s 2>/dev/null',
                $envPrefix,
                escapeshellarg($dbUser),
                escapeshellarg($dbHost),
                escapeshellarg($dbPort),
                escapeshellarg($dbName),
                escapeshellarg($sqlPath)
            );

            $resultCode = 0;
            $output = [];
            @exec($command, $output, $resultCode);

            if ($resultCode === 0 && is_file($sqlPath) && filesize($sqlPath) > 0) {
                return;
            }
        }

        Log::warning('mysqldump unavailable or failed, using PDO backup export');
        $this->fallbackDatabaseExport($sqlPath);
    }

    protected function fallbackDatabaseExport(string $sqlPath): void
    {
        $pdo = DB::connection()->getPdo();
        $dbName = (string) Config::get('database.connections.mysql.database', '');
        $handle = fopen($sqlPath, 'w');
        if (! $handle) {
            throw new \RuntimeException('Unable to open backup file for writing.');
        }

        try {
            fwrite($handle, "-- Yeha Ride PDO backup\nSET FOREIGN_KEY_CHECKS=0;\n");
            foreach (DB::select('SHOW TABLES') as $row) {
                $tableName = (string) array_values((array) $row)[0];
                $create = DB::selectOne('SHOW CREATE TABLE `' . str_replace('`', '``', $tableName) . '`');
                $createSql = (string) array_values((array) $create)[1];
                fwrite($handle, "DROP TABLE IF EXISTS `{$tableName}`;\n{$createSql};\n");

                $columns = DB::select('SHOW COLUMNS FROM `' . str_replace('`', '``', $tableName) . '`');
                $columnNames = array_map(fn ($c) => (string) $c->Field, $columns);
                $colList = implode(', ', array_map(fn ($c) => '`' . str_replace('`', '``', $c) . '`', $columnNames));

                $rows = DB::table($tableName)->get();
                foreach ($rows as $row) {
                    $values = [];
                    foreach ($columnNames as $column) {
                        $value = (array) $row;
                        $val = $value[$column] ?? null;
                        $values[] = $this->sqlLiteral($pdo, $val);
                    }
                    fwrite($handle, "INSERT INTO `{$tableName}` ({$colList}) VALUES (" . implode(', ', $values) . ");\n");
                }
            }
            fwrite($handle, "SET FOREIGN_KEY_CHECKS=1;\n");
        } finally {
            fclose($handle);
        }
    }

    protected function sqlLiteral(\PDO $pdo, $val): string
    {
        if ($val === null) {
            return 'NULL';
        }
        if (is_int($val) || is_float($val)) {
            return (string) $val;
        }
        // Hex encode binary strings safely.
        if (! mb_check_encoding((string) $val, 'UTF-8')) {
            return '0x' . bin2hex((string) $val);
        }

        return $pdo->quote((string) $val);
    }

    protected function importDatabase(string $sqlPath): void
    {
        $dbHost = (string) Config::get('database.connections.mysql.host', '127.0.0.1');
        $dbPort = (string) Config::get('database.connections.mysql.port', '3306');
        $dbName = (string) Config::get('database.connections.mysql.database', '');
        $dbUser = (string) Config::get('database.connections.mysql.username', '');
        $dbPass = (string) Config::get('database.connections.mysql.password', '');

        $whichCode = 0;
        @exec('command -v mysql 2>/dev/null', $whichOut, $whichCode);
        if ($whichCode === 0 && ! empty($whichOut) && $dbName !== '') {
            $envPrefix = $dbPass !== '' ? 'MYSQL_PWD=' . escapeshellarg($dbPass) . ' ' : '';
            $command = sprintf(
                '%smysql --user=%s --host=%s --port=%s %s < %s',
                $envPrefix,
                escapeshellarg($dbUser),
                escapeshellarg($dbHost),
                escapeshellarg($dbPort),
                escapeshellarg($dbName),
                escapeshellarg($sqlPath)
            );
            $resultCode = 0;
            $output = [];
            @exec($command, $output, $resultCode);
            if ($resultCode === 0) {
                return;
            }
        }

        // PDO statement fallback (split on semicolon at line end; mysqldump uses DELIMITER for routines).
        $statements = preg_split('/;\s*(?:\r?\n|$)/', (string) file_get_contents($sqlPath)) ?: [];
        $pdo = DB::connection()->getPdo();
        foreach ($statements as $statement) {
            $statement = trim($statement);
            if ($statement === '' || str_starts_with($statement, '--') || str_starts_with($statement, '/*!')) {
                continue;
            }
            $pdo->exec($statement);
        }
    }
}
