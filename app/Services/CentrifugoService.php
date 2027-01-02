<?php

namespace App\Services;

use App\Jobs\PublishCentrifugoEvent;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CentrifugoService
{
    private function settings(): array
    {
        try {
            $s = \App\Models\SystemSetting::getValue('centrifugo', []);
            return is_array($s) ? $s : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public function enabled(): bool
    {
        return $this->apiKey() !== '' && $this->tokenSecret() !== '';
    }

    public function isConfigured(): bool
    {
        return $this->enabled();
    }

    public function prefix(): string
    {
        $prefix = trim((string) config('services.centrifugo.channel_prefix', 'yeha'));
        return $prefix !== '' ? $prefix : 'yeha';
    }

    private function apiUrl(): string
    {
        return rtrim((string) config('services.centrifugo.api_url', 'http://127.0.0.1:8000/api'), '/');
    }

    private function wsUrl(): string
    {
        return trim((string) config('services.centrifugo.ws_url', 'wss://socket.yehatransport.com/connection/websocket'));
    }

    private function apiKey(): string
    {
        $s = $this->settings();
        $key = trim((string) ($s['apiKey'] ?? ''));
        if ($key !== '') return $key;
        return trim((string) config('services.centrifugo.api_key', ''));
    }

    private function tokenSecret(): string
    {
        $s = $this->settings();
        $key = trim((string) ($s['tokenHmacSecretKey'] ?? ''));
        if ($key !== '') return $key;
        return trim((string) config('services.centrifugo.token_hmac_secret_key', ''));
    }

    public function tokenTtlSeconds(): int
    {
        return max(60, (int) config('services.centrifugo.token_ttl_seconds', 3600));
    }

    public function generateConnectionToken(string $clientId, array $info = []): string
    {
        $secret = $this->tokenSecret();
        if ($secret === '') {
            throw new \RuntimeException('Centrifugo token secret is not configured.');
        }
        $now = time();
        $payload = [
            'sub' => trim($clientId),
            'iat' => $now,
            'exp' => $now + $this->tokenTtlSeconds(),
        ];
        if ($info !== []) {
            $payload['info'] = $info;
        }
        return $this->jwt($payload, $secret);
    }

    public function generateSubscriptionToken(string $clientId, string $channel): string
    {
        $secret = $this->tokenSecret();
        if ($secret === '') {
            throw new \RuntimeException('Centrifugo token secret is not configured.');
        }
        $now = time();
        $payload = [
            'sub' => trim($clientId),
            'channel' => $channel,
            'iat' => $now,
            'exp' => $now + $this->tokenTtlSeconds(),
        ];
        return $this->jwt($payload, $secret);
    }

    /**
     * Issue subscribe-only JWTs for an explicit list of channels in this tenant.
     * Wildcards and channels outside the configured prefix are rejected.
     */
    public function subscriptionTokens(string $clientId, array $channels): array
    {
        $prefix = $this->prefix() . ':';
        $tokens = [];
        foreach ($channels as $channel) {
            if (! is_string($channel) || $channel === '') {
                throw new \InvalidArgumentException('Centrifugo channel must be a non-empty string.');
            }
            if (str_contains($channel, '*') || str_contains($channel, '?')) {
                throw new \InvalidArgumentException('Wildcard Centrifugo channels are not allowed.');
            }
            if (! str_starts_with($channel, $prefix)) {
                throw new \InvalidArgumentException('Centrifugo channel is outside the configured prefix.');
            }
            $tokens[$channel] = $this->generateSubscriptionToken($clientId, $channel);
        }
        return $tokens;
    }

    public function publish(string $channel, string $name, array $data): bool
    {
        $ok = $this->publishRaw($channel, $name, $data);
        if (! $ok && config('services.centrifugo.publish_retry', true)) {
            $this->queueRetryPublish($channel, $name, $data);
        }
        return $ok;
    }

    /**
     * Single Centrifugo HTTP attempt. Queue workers call this directly so a
     * failed retry throws and Laravel's job backoff handles the next attempt.
     */
    public function publishRaw(string $channel, string $name, array $data): bool
    {
        $apiKey = $this->apiKey();
        if ($apiKey === '' || $channel === '') {
            return false;
        }

        $envelope = $this->envelope($name, $data);
        $body = [
            'channel' => $channel,
            'data' => $envelope,
        ];

        try {
            $response = Http::withHeaders([
                'X-API-Key' => $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(3)->post($this->apiUrl() . '/publish', $body);

            if (! $response->successful()) {
                Log::warning('centrifugo.publish_failed', [
                    'channel' => $channel,
                    'event' => $name,
                    'status' => $response->status(),
                    'body' => Str::limit((string) $response->body(), 500),
                ]);
                return false;
            }

            $json = $response->json();
            if (is_array($json) && isset($json['error']) && $json['error']) {
                Log::warning('centrifugo.publish_error', [
                    'channel' => $channel,
                    'event' => $name,
                    'error' => $json['error'],
                ]);
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            Log::warning('centrifugo.publish_exception', [
                'channel' => $channel,
                'event' => $name,
                'message' => $e->getMessage(),
            ]);
            return false;
        }
    }

    private function queueRetryPublish(string $channel, string $name, array $data): void
    {
        if (! $this->enabled() || config('queue.default') === 'sync') {
            return;
        }
        try {
            PublishCentrifugoEvent::dispatch($channel, $name, $data)->afterResponse();
        } catch (\Throwable $e) {
            Log::warning('centrifugo.publish_retry_queue_failed', [
                'channel' => $channel,
                'event' => $name,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function publishAsync(string $channel, string $name, array $data): void
    {
        if (! $this->enabled()) return;
        try {
            PublishCentrifugoEvent::dispatch($channel, $name, $data);
        } catch (\Throwable $e) {
            // Fallback to sync publish if queue is unavailable.
            $this->publishRaw($channel, $name, $data);
        }
    }

    /**
     * Publish after the surrounding DB transaction commits. Prevents dispatching
     * realtime events for rolled-back state and avoids holding DB locks during HTTP I/O.
     */
    public function publishAfterCommit(string $channel, string $name, array $data, bool $async = false): void
    {
        if (! $this->enabled() || $channel === '') {
            return;
        }

        $dispatch = function () use ($channel, $name, $data, $async): void {
            try {
                if ($async) {
                    $this->publishAsync($channel, $name, $data);
                } else {
                    $this->publish($channel, $name, $data);
                }
            } catch (\Throwable $e) {
                Log::warning('centrifugo.publish_after_commit_failed', [
                    'channel' => $channel,
                    'event' => $name,
                    'message' => $e->getMessage(),
                ]);
            }
        };

        if (\Illuminate\Support\Facades\DB::transactionLevel() > 0) {
            \Illuminate\Support\Facades\DB::afterCommit($dispatch);
            return;
        }

        $dispatch();
    }

    /**
     * Stable event envelope. Consumers must dedupe by eventId/idempotencyKey.
     */
    public function envelope(string $name, array $data): array
    {
        $eventId = (string) ($data['eventId'] ?? $data['event_id'] ?? (string) Str::uuid());
        $timestamp = now()->toISOString();
        $payload = array_merge($data, [
            'eventId' => $eventId,
            'event' => $name,
            'timestamp' => $data['timestamp'] ?? $timestamp,
        ]);

        return [
            'event' => $name,
            'name' => $name, // legacy compatibility
            'eventId' => $eventId,
            'payload' => $payload,
            'data' => $payload, // legacy compatibility
            'timestamp' => $timestamp,
        ];
    }

    public function configForClient(): array
    {
        return [
            'enabled' => $this->enabled(),
            'transport' => 'centrifugo',
            'wsUrl' => $this->wsUrl(),
            'channelPrefix' => $this->prefix(),
            'channels' => [
                'drivers' => $this->prefix() . ':drivers',
                'dispatch' => $this->prefix() . ':dispatch',
            ],
            'tokenTtlSeconds' => $this->tokenTtlSeconds(),
            'heartbeatIntervalSeconds' => max(15, (int) config('services.centrifugo.heartbeat_interval_seconds', 45)),
            'staleTimeoutSeconds' => max(60, (int) config('services.centrifugo.stale_timeout_seconds', 180)),
        ];
    }

    private function jwt(array $payload, string $secret): string
    {
        $header = ['typ' => 'JWT', 'alg' => 'HS256'];
        $segments = [
            $this->base64Url(json_encode($header, JSON_UNESCAPED_SLASHES)),
            $this->base64Url(json_encode($payload, JSON_UNESCAPED_SLASHES)),
        ];
        $signingInput = implode('.', $segments);
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $segments[] = $this->base64Url($signature);
        return implode('.', $segments);
    }

    private function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}

