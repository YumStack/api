<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Issues and verifies short-lived HMAC-SHA256 map access tokens.
 *
 * Nginx never holds the signing secret: it passes ?mt= to /api/v1/map/authorize
 * and honors 200 / 401 / 403 / 429 from Laravel. Revocation is immediate via a
 * global epoch or a per-subject denylist kept in the shared cache.
 */
final class MapAccessService
{
    public const SETTING_KEY = 'map_security';
    public const TOKEN_TYPE = 'map_tile';
    public const TOKEN_VERSION = 1;

    private const SETTING_DEFAULTS = [
        'enabled' => true,
        'ip_rps' => 40,
        'ip_burst' => 80,
        'subject_rps' => 25,
        'subject_burst' => 50,
        'token_ttl_seconds' => 900,
    ];

    /** @return array<string, mixed> */
    public function settings(): array
    {
        $raw = SystemSetting::getValue(self::SETTING_KEY, []);
        $raw = is_array($raw) ? $raw : [];

        $cfg = config('map_security', []);
        $rate = is_array($cfg['rate'] ?? null) ? $cfg['rate'] : [];

        return [
            'enabled' => (bool) ($raw['enabled'] ?? ($cfg['enabled'] ?? true)),
            'ip_rps' => $this->intRange($raw['ip_rps'] ?? null, (int) ($rate['ip_rps'] ?? 40), 1, 500),
            'ip_burst' => $this->intRange($raw['ip_burst'] ?? null, (int) ($rate['ip_burst'] ?? 80), 1, 2000),
            'subject_rps' => $this->intRange($raw['subject_rps'] ?? null, (int) ($rate['subject_rps'] ?? 25), 1, 500),
            'subject_burst' => $this->intRange($raw['subject_burst'] ?? null, (int) ($rate['subject_burst'] ?? 50), 1, 2000),
            'token_ttl_seconds' => $this->intRange(
                $raw['token_ttl_seconds'] ?? null,
                (int) ($cfg['token_ttl_seconds'] ?? 900),
                60,
                3600,
            ),
            'revoke_ttl_seconds' => $this->intRange(
                $raw['revoke_ttl_seconds'] ?? null,
                (int) ($cfg['revoke_ttl_seconds'] ?? 1800),
                300,
                86400,
            ),
            'epoch' => (int) Cache::get($this->epochKey(), 1),
            'updated_at' => $raw['updated_at'] ?? null,
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function updateSettings(array $data): array
    {
        $current = $this->settings();
        $next = [
            'enabled' => (bool) ($data['enabled'] ?? $current['enabled']),
            'ip_rps' => $this->intRange($data['ip_rps'] ?? null, $current['ip_rps'], 1, 500),
            'ip_burst' => $this->intRange($data['ip_burst'] ?? null, $current['ip_burst'], 1, 2000),
            'subject_rps' => $this->intRange($data['subject_rps'] ?? null, $current['subject_rps'], 1, 500),
            'subject_burst' => $this->intRange($data['subject_burst'] ?? null, $current['subject_burst'], 1, 2000),
            'token_ttl_seconds' => $this->intRange($data['token_ttl_seconds'] ?? null, $current['token_ttl_seconds'], 60, 3600),
            'revoke_ttl_seconds' => $this->intRange($data['revoke_ttl_seconds'] ?? null, $current['revoke_ttl_seconds'], 300, 86400),
            'updated_at' => now()->toISOString(),
        ];

        SystemSetting::setValue(self::SETTING_KEY, $next);

        return $this->settings();
    }

    /** @return array{map_access_token: string, map_token_expires_at: string, token_ttl_seconds: int}|null */
    public function issueForDriver(Driver $driver): ?array
    {
        if (! $this->subjectActive('driver:'.$driver->id)) {
            return null;
        }

        return $this->issue('driver:'.$driver->id);
    }

    /** @return array{map_access_token: string, map_token_expires_at: string, token_ttl_seconds: int}|null */
    public function issueForStaff(User $user): ?array
    {
        if (! $this->subjectActive('staff:'.$user->id)) {
            return null;
        }

        return $this->issue('staff:'.$user->id);
    }

    /**
     * @return array{ok: bool, status: int, reason?: string, subject?: string, retry_after?: int}
     */
    public function authorize(?string $token, string $ip): array
    {
        $settings = $this->settings();

        if (! $settings['enabled']) {
            return ['ok' => false, 'status' => 403, 'reason' => 'map_access_disabled'];
        }

        $token = trim((string) $token);
        if ($token === '' || strlen($token) > 1024) {
            return ['ok' => false, 'status' => 401, 'reason' => 'missing_or_malformed_token'];
        }

        $parts = explode('.', $token);
        if (count($parts) !== 2) {
            return ['ok' => false, 'status' => 401, 'reason' => 'malformed_token'];
        }

        [$encodedPayload, $encodedSignature] = $parts;
        $expected = $this->sign($encodedPayload);
        $provided = $this->b64UrlDecode($encodedSignature);
        if ($provided === null || ! hash_equals($expected, $provided)) {
            return ['ok' => false, 'status' => 401, 'reason' => 'invalid_signature'];
        }

        $json = $this->b64UrlDecode($encodedPayload);
        if ($json === null) {
            return ['ok' => false, 'status' => 401, 'reason' => 'malformed_payload'];
        }
        $claims = json_decode($json, true);
        if (! is_array($claims)) {
            return ['ok' => false, 'status' => 401, 'reason' => 'malformed_payload'];
        }

        $now = time();
        if (($claims['typ'] ?? null) !== self::TOKEN_TYPE
            || ($claims['v'] ?? null) !== self::TOKEN_VERSION
            || ! is_string($claims['sub'] ?? null)
            || ! is_string($claims['jti'] ?? null)
            || ! is_int($claims['iat'] ?? null)
            || ! is_int($claims['exp'] ?? null)
            || ! is_int($claims['ep'] ?? null)
            || $claims['exp'] <= $now
            || $claims['iat'] > $now + 60
            || ($claims['exp'] - $claims['iat']) > $settings['token_ttl_seconds'] + 60) {
            return ['ok' => false, 'status' => 401, 'reason' => 'invalid_claims'];
        }

        $subject = $claims['sub'];
        if ($claims['ep'] < (int) Cache::get($this->epochKey(), 1)
            || $this->isRevoked($subject)) {
            return ['ok' => false, 'status' => 403, 'reason' => 'token_revoked', 'subject' => $subject];
        }

        if (! $this->subjectActive($subject)) {
            return ['ok' => false, 'status' => 403, 'reason' => 'subject_inactive', 'subject' => $subject];
        }

        $limits = [
            'ip' => [$settings['ip_rps'], $settings['ip_burst'], 'ip:'.hash('sha256', $ip)],
            'subject' => [$settings['subject_rps'], $settings['subject_burst'], 'sub:'.hash('sha256', $subject)],
        ];

        foreach ($limits as [$rps, $burst, $bucket]) {
            $allowed = $this->consumeBucket($bucket, $rps, $burst);
            if ($allowed === false) {
                return [
                    'ok' => false,
                    'status' => 429,
                    'reason' => 'rate_limited_'.$bucket,
                    'subject' => $subject,
                    'retry_after' => max(1, (int) ceil(1 / max(1, $rps))),
                ];
            }
            if ($allowed === null) {
                return ['ok' => false, 'status' => 503, 'reason' => 'rate_limiter_unavailable', 'subject' => $subject];
            }
        }

        return ['ok' => true, 'status' => 200, 'subject' => $subject];
    }

    public function revokeSubject(string $subject): void
    {
        $ttl = (int) $this->settings()['revoke_ttl_seconds'];
        Cache::put($this->denyKey($subject), true, $ttl);
    }

    public function restoreSubject(string $subject): void
    {
        Cache::forget($this->denyKey($subject));
    }

    public function isRevoked(string $subject): bool
    {
        return (bool) Cache::get($this->denyKey($subject), false);
    }

    public function rotateEpoch(): int
    {
        $epoch = (int) Cache::get($this->epochKey(), 1) + 1;
        Cache::forever($this->epochKey(), $epoch);

        return $epoch;
    }

    /** @param array<string, mixed> $data */
    public function recordTelemetry(array $data): bool
    {
        $status = (int) ($data['status'] ?? 0);
        $kind = (string) ($data['kind'] ?? 'tile');
        $ip = (string) ($data['ip'] ?? '');
        $subject = (string) ($data['subject'] ?? '');
        $bytes = max(0, (int) ($data['bytes'] ?? 0));

        if (! in_array($status, [200, 206, 304, 401, 403, 429], true)) {
            return false;
        }
        if (! in_array($kind, ['tile', 'style', 'metadata'], true)) {
            $kind = 'tile';
        }
        if ($ip === '' || strlen($ip) > 64) {
            return false;
        }

        $hour = now()->format('Y-m-d-H');
        $key = $this->statsKey($hour);
        $stats = Cache::get($key, []);
        if (! is_array($stats)) {
            $stats = [];
        }
        $stats['requests'] = ($stats['requests'] ?? 0) + 1;
        $stats['bytes'] = ($stats['bytes'] ?? 0) + $bytes;
        $stats['blocked'] = ($stats['blocked'] ?? 0) + (in_array($status, [401, 403, 429], true) ? 1 : 0);
        $stats['by_status'][(string) $status] = ($stats['by_status'][(string) $status] ?? 0) + 1;
        $stats['by_kind'][$kind] = ($stats['by_kind'][$kind] ?? 0) + 1;
        $stats['hour'] = $hour;
        Cache::put($key, $stats, now()->addHours(48));

        if (in_array($status, [401, 403, 429], true)) {
            $entry = [
                'at' => now()->toISOString(),
                'status' => $status,
                'reason' => substr((string) ($data['reason'] ?? 'blocked'), 0, 64),
                'ip' => substr($ip, 0, 64),
                'subject' => substr($subject, 0, 80),
                'kind' => $kind,
                'path' => substr((string) ($data['path'] ?? ''), 0, 200),
            ];
            $denials = Cache::get($this->denialsKey(), []);
            if (! is_array($denials)) {
                $denials = [];
            }
            array_unshift($denials, $entry);
            Cache::put($this->denialsKey(), array_slice($denials, 0, 200), now()->addHours(48));
        }

        return true;
    }

    /** @return array<string, mixed> */
    public function stats(int $hours = 24): array
    {
        $hours = max(1, min(72, $hours));
        $rows = [];
        $totals = [
            'requests' => 0,
            'bytes' => 0,
            'blocked' => 0,
            'bandwidth_mb' => 0.0,
        ];

        for ($i = $hours - 1; $i >= 0; $i--) {
            $hour = now()->subHours($i)->format('Y-m-d-H');
            $row = Cache::get($this->statsKey($hour), []);
            $row = is_array($row) ? $row : [];
            $row['hour'] = $hour;
            $row['requests'] = (int) ($row['requests'] ?? 0);
            $row['bytes'] = (int) ($row['bytes'] ?? 0);
            $row['blocked'] = (int) ($row['blocked'] ?? 0);
            $rows[] = $row;
            $totals['requests'] += $row['requests'];
            $totals['bytes'] += $row['bytes'];
            $totals['blocked'] += $row['blocked'];
        }
        $totals['bandwidth_mb'] = round($totals['bytes'] / 1048576, 2);

        $denials = Cache::get($this->denialsKey(), []);
        $denials = is_array($denials) ? array_slice($denials, 0, 50) : [];

        $suspicious = [];
        foreach ($denials as $entry) {
            if (! is_array($entry) || empty($entry['ip'])) {
                continue;
            }
            $ip = (string) $entry['ip'];
            $suspicious[$ip] = ($suspicious[$ip] ?? 0) + 1;
        }
        arsort($suspicious);
        $topIps = [];
        foreach (array_slice($suspicious, 0, 15, true) as $ip => $count) {
            $topIps[] = ['ip' => $ip, 'blocked_requests' => $count];
        }

        return [
            'totals' => $totals,
            'hourly' => $rows,
            'recent_denials' => $denials,
            'suspicious_ips' => $topIps,
            'settings' => $this->settings(),
        ];
    }

    /** @return array{map_access_token: string, map_token_expires_at: string, token_ttl_seconds: int}|null */
    private function issue(string $subject): ?array
    {
        $settings = $this->settings();
        if (! $settings['enabled'] || $this->isRevoked($subject)) {
            return null;
        }

        $now = time();
        $ttl = $settings['token_ttl_seconds'];
        $claims = [
            'typ' => self::TOKEN_TYPE,
            'v' => self::TOKEN_VERSION,
            'sub' => $subject,
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => Str::random(16),
            'ep' => (int) Cache::get($this->epochKey(), 1),
        ];

        $encoded = $this->b64UrlEncode((string) json_encode($claims, JSON_UNESCAPED_SLASHES));

        return [
            'map_access_token' => $encoded.'.'.$this->b64UrlEncode($this->sign($encoded)),
            'map_token_expires_at' => Carbon::createFromTimestamp($claims['exp'])->toISOString(),
            'token_ttl_seconds' => $ttl,
        ];
    }

    private function sign(string $encodedPayload): string
    {
        $secret = (string) config('map_security.token_secret', '');
        if ($secret === '') {
            $secret = 'map-tile:'.(string) config('app.key', '');
        }

        return hash_hmac('sha256', $encodedPayload, $secret, true);
    }

    private function subjectActive(string $subject): bool
    {
        if (preg_match('/^driver:(.+)$/', $subject, $m) === 1) {
            $driver = Driver::query()->find($m[1]);
            if (! $driver instanceof Driver) {
                return false;
            }

            return ! in_array(
                strtolower((string) $driver->verification_status),
                ['suspended', 'rejected', 'banned', 'deactivated'],
                true,
            );
        }

        if (preg_match('/^staff:(.+)$/', $subject, $m) === 1) {
            $user = User::query()->find($m[1]);
            if (! $user instanceof User) {
                return false;
            }
            $status = strtolower((string) $user->status);

            return $status === '' || $status === 'active';
        }

        return false;
    }

    /** Returns true when allowed, false when rate limited, null when the cache lock failed. */
    private function consumeBucket(string $bucket, int $rps, int $burst): ?bool
    {
        $key = 'map:security:bucket:'.$bucket;
        $now = microtime(true);

        return Cache::lock($key.':lock', 2)->block(0.2, function () use ($key, $rps, $burst, $now): bool {
            $state = Cache::get($key, []);
            $tokens = is_array($state) && isset($state['tokens']) ? (float) $state['tokens'] : (float) $burst;
            $last = is_array($state) && isset($state['last']) ? (float) $state['last'] : $now;

            $tokens = min((float) $burst, $tokens + max(0.0, $now - $last) * $rps);
            if ($tokens < 1.0) {
                Cache::put($key, ['tokens' => $tokens, 'last' => $now], 60);

                return false;
            }

            Cache::put($key, ['tokens' => $tokens - 1.0, 'last' => $now], 60);

            return true;
        });
    }

    private function b64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function b64UrlDecode(string $value): ?string
    {
        if ($value === '' || preg_match('/[^A-Za-z0-9_-]/', $value) === 1) {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    private function intRange(mixed $value, int $default, int $min, int $max): int
    {
        if (! is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    private function epochKey(): string
    {
        return 'map:security:epoch';
    }

    private function denyKey(string $subject): string
    {
        return 'map:security:deny:'.hash('sha256', $subject);
    }

    private function statsKey(string $hour): string
    {
        return (string) config('map_security.stats_cache_prefix', 'map:security:hour:').$hour;
    }

    private function denialsKey(): string
    {
        return (string) config('map_security.denials_cache_key', 'map:security:denials');
    }
}
