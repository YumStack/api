<?php

namespace App\Logging;

/**
 * Monolog processor that scrubs credentials and bearer tokens before log lines
 * reach disk or external log sinks.
 */
class SensitiveDataProcessor
{
    private const SENSITIVE_KEYS = [
        'password', 'password_confirmation', 'current_password', 'new_password',
        'token', 'api_token', 'access_token', 'refresh_token', 'api_key',
        'token_hmac_secret_key', 'secret', 'authorization', 'private_key',
        'serviceaccountjson', 'otp', 'code', 'app_key', 'db_password',
    ];

    /** @param array<string, mixed> $record */
    public function __invoke(array $record): array
    {
        foreach (['context', 'extra'] as $section) {
            if (isset($record[$section]) && is_array($record[$section])) {
                $record[$section] = $this->scrub($record[$section]);
            }
        }

        if (isset($record['message']) && is_string($record['message'])) {
            $record['message'] = preg_replace(
                '/\b(Bearer|Token)\s+[A-Za-z0-9._~+\/-]{16,}/i',
                '$1 [redacted]',
                $record['message']
            ) ?? $record['message'];
        }

        return $record;
    }

    /** @param array<mixed> $data @return array<mixed> */
    private function scrub(array $data, int $depth = 0): array
    {
        if ($depth > 5) {
            return ['[redacted: nesting limit]'];
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->scrub($value, $depth + 1);
            } elseif (is_string($value) && str_contains(strtolower((string) $key), 'password')) {
                $data[$key] = '[redacted]';
            }
        }

        return $data;
    }
}
