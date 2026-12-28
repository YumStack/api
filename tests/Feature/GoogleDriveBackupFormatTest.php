<?php

namespace Tests\Feature;

use App\Services\GoogleDriveBackupService;
use ReflectionMethod;
use Tests\TestCase;

class GoogleDriveBackupFormatTest extends TestCase
{
    protected function decode(string $filename, string $payload): string
    {
        $method = new ReflectionMethod(GoogleDriveBackupService::class, 'decodeBackupPayload');

        return $method->invoke((new \ReflectionClass(GoogleDriveBackupService::class))->newInstanceWithoutConstructor(), $filename, $payload);
    }

    public function test_plain_sql_backup_is_accepted_as_is(): void
    {
        $sql = "-- Yeha Ride SQL backup\nDROP TABLE IF EXISTS `users`;\nCREATE TABLE `users` (`id` varchar(255));\nINSERT INTO `users` VALUES ('usr_1');\n";

        $this->assertSame($sql, $this->decode('yeha_ride_backup_2026-12-28_10-00-00.sql', $sql));
    }

    public function test_highly_compressed_sql_gz_backup_decodes(): void
    {
        $sql = "-- Yeha Ride SQL backup\nDROP TABLE IF EXISTS `users`;\nCREATE TABLE `users` (`id` varchar(255));\n"
            . str_repeat("INSERT INTO `users` VALUES ('usr_1', 'Mekelle', 'sample payload');\n", 40);
        $compressed = gzencode($sql, 9);

        $this->assertSame($sql, $this->decode('yeha_ride_backup_2026-12-28_10-00-00.sql.gz', $compressed));
        $this->assertLessThan(strlen($sql) / 3, strlen($compressed));
    }

    public function test_legacy_encrypted_backup_still_decodes(): void
    {
        $key = config('app.key');
        if (str_starts_with($key, 'base64:')) {
            $key = base64_decode(substr($key, 7));
        }
        $encryptionKey = hash('sha256', $key, true);

        $sql = "-- Yeha Ride legacy backup\nCREATE TABLE `users` (`id` varchar(255));\n";
        $gz = gzencode($sql, 9);
        $iv = random_bytes(openssl_cipher_iv_length('aes-256-gcm'));
        $tag = '';
        $encrypted = openssl_encrypt($gz, 'aes-256-gcm', $encryptionKey, OPENSSL_RAW_DATA, $iv, $tag);
        $payload = $iv . $tag . $encrypted;

        $this->assertSame($sql, $this->decode('yeha_ride_backup_2026-12-27_10-00-00.sql.gz.enc', $payload));
    }

    public function test_binary_payload_with_sql_extension_is_rejected(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->decode('yeha_ride_backup_invalid.sql', random_bytes(64));
    }
}
