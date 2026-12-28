<?php

namespace App\Services;

use Google\Client;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use App\Models\GoogleDriveToken;
use App\Models\BackupHistory;
use App\Models\RestoreHistory;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class GoogleDriveBackupService
{
    protected $client;
    protected $service;

    public function __construct()
    {
        $this->client = new Client();
        $this->client->setClientId(Config::get('services.google_drive.client_id'));
        $this->client->setClientSecret(Config::get('services.google_drive.client_secret'));
        $this->client->setRedirectUri(Config::get('services.google_drive.redirect'));
        $this->client->addScope(Drive::DRIVE_FILE);

        $tokenRecord = GoogleDriveToken::first();
        if ($tokenRecord && $tokenRecord->refresh_token) {
            $tokenArray = [
                'access_token' => $tokenRecord->access_token,
                'refresh_token' => $tokenRecord->refresh_token,
                'expires_in' => $tokenRecord->expires_in,
                'created' => $tokenRecord->updated_at->timestamp,
            ];

            $this->client->setAccessToken($tokenArray);

            if ($this->client->isAccessTokenExpired()) {
                $newToken = $this->client->fetchAccessTokenWithRefreshToken($tokenRecord->refresh_token);
                if (!isset($newToken['error'])) {
                    $tokenRecord->access_token = $newToken['access_token'];
                    if (isset($newToken['refresh_token'])) {
                        $tokenRecord->refresh_token = $newToken['refresh_token'];
                    }
                    $tokenRecord->expires_in = $newToken['expires_in'];
                    $tokenRecord->expires_at = now()->addSeconds($newToken['expires_in']);
                    $tokenRecord->save();

                    $this->client->setAccessToken($newToken);
                } else {
                    Log::error('Google Drive token refresh failed: ' . json_encode($newToken));
                }
            }

            $this->service = new Drive($this->client);
        }
    }

    public function createAndUploadBackup()
    {
        // Prevent concurrent backups
        $lock = Cache::lock('yeha_backup_lock', 60);
        if (!$lock->get()) {
            return ['success' => false, 'error' => 'Another backup or restore process is currently running.'];
        }

        try {
            if (!$this->service) {
                Log::error('Google Drive Backup failed: Not authenticated.');
                return ['success' => false, 'error' => 'Not authenticated with Google Drive.'];
            }

            $timestamp = now()->format('Y-m-d_H-i-s');
            $filename = "yeha_ride_backup_{$timestamp}.sql";
            $storageDir = storage_path('app/backups');

            if (!file_exists($storageDir)) {
                mkdir($storageDir, 0755, true);
            }

            $sqlPath = "{$storageDir}/{$filename}";

            // 1. Database Backup via mysqldump or PDO fallback
            try {
                $dbHost = Config::get('database.connections.mysql.host');
                $dbPort = Config::get('database.connections.mysql.port');
                $dbName = Config::get('database.connections.mysql.database');
                $dbUser = Config::get('database.connections.mysql.username');
                $dbPass = Config::get('database.connections.mysql.password');

                $command = sprintf(
                    'mysqldump --user=%s --password=%s --host=%s --port=%s %s > %s',
                    escapeshellarg($dbUser),
                    escapeshellarg($dbPass),
                    escapeshellarg($dbHost),
                    escapeshellarg($dbPort),
                    escapeshellarg($dbName),
                    escapeshellarg($sqlPath)
                );

                $resultCode = null;
                $output = null;
                exec($command, $output, $resultCode);

                if ($resultCode !== 0 || !file_exists($sqlPath) || filesize($sqlPath) === 0) {
                    $this->fallbackDatabaseExport($sqlPath);
                }
            } catch (\Exception $e) {
                Log::warning('mysqldump failed, using fallback export: ' . $e->getMessage());
                $this->fallbackDatabaseExport($sqlPath);
            }

            // 2. Gzip Compression
            $gzPath = "{$sqlPath}.gz";
            $sqlContent = file_get_contents($sqlPath);
            $gzData = gzencode($sqlContent, 9);
            file_put_contents($gzPath, $gzData);

            // 3. AES-256-GCM Encryption
            $encryptionKey = $this->getEncryptionKey();
            $iv = random_bytes(openssl_cipher_iv_length('aes-256-gcm'));
            $tag = '';
            $encryptedData = openssl_encrypt($gzData, 'aes-256-gcm', $encryptionKey, OPENSSL_RAW_DATA, $iv, $tag);

            $finalPayload = $iv . $tag . $encryptedData;
            $encryptedFilename = "{$filename}.gz.enc";
            $encryptedPath = "{$storageDir}/{$encryptedFilename}";
            file_put_contents($encryptedPath, $finalPayload);

            $fileSize = filesize($encryptedPath);

            // 4. Upload to Google Drive
            $folderId = Config::get('services.google_drive.folder_id');
            $fileMetadata = new DriveFile([
                'name' => $encryptedFilename,
                'parents' => $folderId ? [$folderId] : null
            ]);

            $content = file_get_contents($encryptedPath);

            $driveFile = $this->service->files->create($fileMetadata, [
                'data' => $content,
                'mimeType' => 'application/octet-stream',
                'uploadType' => 'multipart',
                'fields' => 'id, name, size'
            ]);

            $driveFileId = $driveFile->id;

            // 5. Record History
            BackupHistory::create([
                'filename' => $encryptedFilename,
                'drive_file_id' => $driveFileId,
                'size_bytes' => $fileSize,
                'status' => 'success',
                'completed_at' => now(),
            ]);

            // Clean temporary files safely
            @unlink($sqlPath);
            @unlink($gzPath);
            @unlink($encryptedPath);

            return ['success' => true, 'drive_file_id' => $driveFileId, 'filename' => $encryptedFilename];

        } catch (\Exception $e) {
            Log::error('Google Drive Upload Error: ' . $e->getMessage());
            return ['success' => false, 'error' => $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    public function restoreBackup($backupId)
    {
        $lock = Cache::lock('yeha_backup_lock', 120);
        if (!$lock->get()) {
            return ['success' => false, 'error' => 'Another backup or restore process is currently running.'];
        }

        try {
            $backup = BackupHistory::findOrFail($backupId);
            if (!$this->service) {
                return ['success' => false, 'error' => 'Not authenticated with Google Drive.'];
            }

            $storageDir = storage_path('app/backups');
            if (!file_exists($storageDir)) {
                mkdir($storageDir, 0755, true);
            }

            $encryptedPath = "{$storageDir}/{$backup->filename}";

            // 1. Download from Google Drive
            $response = $this->service->files->get($backup->filename, ['alt' => 'media']);
            file_put_contents($encryptedPath, $response->getBody()->getContents());

            // 2. Verify integrity & decrypt
            $payload = file_get_contents($encryptedPath);
            $ivLength = openssl_cipher_iv_length('aes-256-gcm');
            $iv = substr($payload, 0, $ivLength);
            $tag = substr($payload, $ivLength, 16);
            $encryptedData = substr($payload, $ivLength + 16);

            $encryptionKey = $this->getEncryptionKey();
            $gzData = openssl_decrypt($encryptedData, 'aes-256-gcm', $encryptionKey, OPENSSL_RAW_DATA, $iv, $tag);

            if ($gzData === false) {
                throw new \Exception('Decryption integrity check failed. Invalid key or corrupted file.');
            }

            // 3. Decompress
            $sqlContent = gzdecode($gzData);
            if ($sqlContent === false) {
                throw new \Exception('Decompression failed. Corrupted Gzip file.');
            }

            $sqlPath = "{$storageDir}/restore_temp.sql";
            file_put_contents($sqlPath, $sqlContent);

            // 4. Create safety backup of current state
            $this->createAndUploadBackup();

            // 5. Restore database
            $dbHost = Config::get('database.connections.mysql.host');
            $dbPort = Config::get('database.connections.mysql.port');
            $dbName = Config::get('database.connections.mysql.database');
            $dbUser = Config::get('database.connections.mysql.username');
            $dbPass = Config::get('database.connections.mysql.password');

            $command = sprintf(
                'mysql --user=%s --password=%s --host=%s --port=%s %s < %s',
                escapeshellarg($dbUser),
                escapeshellarg($dbPass),
                escapeshellarg($dbHost),
                escapeshellarg($dbPort),
                escapeshellarg($dbName),
                escapeshellarg($sqlPath)
            );

            $resultCode = null;
            $output = null;
            exec($command, $output, $resultCode);

            if ($resultCode !== 0) {
                throw new \Exception('Database import execution failed.');
            }

            RestoreHistory::create([
                'filename' => $backup->filename,
                'status' => 'success',
                'restored_at' => now(),
            ]);

            @unlink($encryptedPath);
            @unlink($sqlPath);

            return ['success' => true, 'message' => 'Database restored successfully after safety backup.'];

        } catch (\Exception $e) {
            Log::error('Restore Error: ' . $e->getMessage());
            RestoreHistory::create([
                'filename' => $backup->filename ?? 'unknown',
                'status' => 'failed',
                'error_message' => $e->getMessage(),
            ]);
            return ['success' => false, 'error' => $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    public function deleteBackup($backupId)
    {
        try {
            $backup = BackupHistory::findOrFail($backupId);

            // Delete from Google Drive if drive_file_id exists
            if ($backup->drive_file_id && $this->service) {
                try {
                    $this->service->files->delete($backup->drive_file_id);
                } catch (\Exception $e) {
                    // File might already be deleted
                }
            }

            $backup->delete();
            return ['success' => true];
        } catch (\Exception $e) {
            return ['success' => false, 'error' => $e->getMessage()];
        }
    }

    protected function getEncryptionKey()
    {
        $encryptionKey = config('app.key');
        if (str_starts_with($encryptionKey, 'base64:')) {
            $encryptionKey = base64_decode(substr($encryptionKey, 7));
        }
        return $encryptionKey;
    }

    protected function fallbackDatabaseExport($sqlPath)
    {
        $tables = DB::select('SHOW TABLES');
        $dbNameKey = 'Tables_in_' . Config::get('database.connections.mysql.database');

        $handle = fopen($sqlPath, 'w');
        foreach ($tables as $table) {
            $tableName = $table->$dbNameKey;
            $rows = DB::table($tableName)->get();

            foreach ($rows as $row) {
                $rowArray = (array) $row;
                $columns = implode('`, `', array_keys($rowArray));
                $values = implode(', ', array_map(function ($val) {
                    if (is_null($val)) return 'NULL';
                    return '\'' . addslashes($val) . '\'';
                }, array_values($rowArray)));

                $sql = "INSERT INTO `{$tableName}` (`{$columns}`) VALUES ({$values});\n";
                fwrite($handle, $sql);
            }
        }
        fclose($handle);
    }
}
