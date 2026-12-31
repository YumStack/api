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
            if (! is_array($s) || $s === []) {
                // Backward compat: read old ably settings for prefix only.
                $s = \App\Models\SystemSetting::getValue('ably', []);
            }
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
        $key = trim((string) ($s['apiKey'] ?? $s['serverKey'] ?? ''));
        if ($key !== '') return $key;
        return trim((string) config('services.centrifugo.api_key', ''));
    }

    private function tokenSecret(): string
    {
        $s = $this->settings();
        $key = trim((string) ($s['tokenHmacSecretKey'] ?? $s['tokenSecret'] ?? ''));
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
     * Backward-compatible shape for existing clients that expect tokenRequest.
     * For Centrifugo we return a connection token plus per-channel subscription tokens.
     *
     * Accepts either a list of channels or an Ably-style capability map.
     */
    public function tokenRequest(string $clientId, array $channelsOrCapability = []): array
    {
        $channels = [];
        if ($channelsOrCapability !== []) {
            $isList = array_keys($channelsOrCapability) === range(0, count($channelsOrCapability) - 1);
            if ($isList) {
                $channels = array_values(array_filter($channelsOrCapability, fn ($v) => is_string($v) && $v !== ''));
            } else {
                // Ably-style capability map: [channel => [permissions...]]
                $channels = array_values(array_filter(array_keys($channelsOrCapability), fn ($v) => is_string($v) && $v !== ''));
            }
        }
        $channels = array_values(array_unique($channels));

        $connectionToken = $this->generateConnectionToken($clientId);
        $subscriptions = [];
        foreach ($channels as $channel) {
            // Do not issue wildcard channel subscriptions; resolve explicit channels only.
            if (str_contains($channel, '*')) {
                continue;
            }
            $subscriptions[$channel] = $this->generateSubscriptionToken($clientId, $channel);
        }
        return [
            'token' => $connectionToken,
            'subscriptionTokens' => $subscriptions,
            // Legacy field name kept for compatibility.
            'keyName' => null,
            'clientId' => $clientId,
        ];
    }

    public function publish(string $channel, string $name, array $data): bool
    {
        $apiKey = $this->apiKey();
        if ($apiKey === '' || $channel === '') {
            return false;
        }

        $body = [
            'channel' => $channel,
            'data' => [
                'event' => $name,
                'name' => $name,
                'payload' => $data,
                'data' => $data,
                'timestamp' => now()->toISOString(),
            ],
        ];

        try {
            $response = Http::withHeaders([
                'X-API-Key' => $apiKey,
                'Content-Type' => 'application/json',
            ])->timeout(5)->post($this->apiUrl() . '/publish', $body);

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

    public function publishAsync(string $channel, string $name, array $data): void
    {
        if (! $this->enabled()) return;
        try {
            PublishCentrifugoEvent::dispatch($channel, $name, $data);
        } catch (\Throwable $e) {
            // Fallback to sync publish if queue is unavailable.
            $this->publish($channel, $name, $data);
        }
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

