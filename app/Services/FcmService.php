<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\SystemSetting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class FcmService
{
    /** @var array{token:string,expires_at:int}|null */
    private static ?array $accessTokenCache = null;

    /** @param array<string,string> $data */
    public function sendToOwner(string $ownerType, string $ownerId, string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('owner_type', $ownerType)->where('owner_id', $ownerId)->pluck('token')->filter()->unique()->values();
        Log::info('FCM sendToOwner', ['ownerType' => $ownerType, 'ownerId' => $ownerId, 'tokens' => $tokens->count(), 'title' => $title]);
        foreach ($tokens as $token) {
            $this->sendToToken((string) $token, $title, $body, $data);
        }
    }

    /** @param array<string,string> $data */
    public function sendToAdmins(string $title, string $body, array $data = []): void
    {
        $tokens = DeviceToken::where('owner_type', 'admin')->pluck('token')->filter()->unique()->values();
        Log::info('FCM sendToAdmins', ['tokens' => $tokens->count(), 'title' => $title]);
        foreach ($tokens as $token) {
            $this->sendToToken((string) $token, $title, $body, $data);
        }
    }

    /** @param array<string,string> $data @return array{ok:bool,skipped?:bool,error?:string,status?:int,message?:string,firebase_message_id?:string} */
    public function sendToToken(string $token, string $title, string $body, array $data = []): array
    {
        $cfg = $this->config();
        $projectId = (string) ($cfg['projectId'] ?? '');
        $serviceAccountJson = (string) ($cfg['serviceAccountJson'] ?? '');
        $serviceAccountPath = (string) ($cfg['serviceAccountPath'] ?? '');
        $serverKey = (string) ($cfg['serverKey'] ?? '');
        $enabled = (bool) ($cfg['enabled'] ?? true);

        if (!$enabled) {
            Log::info('FCM skipped: disabled in settings.', ['title' => $title]);
            return ['ok' => false, 'skipped' => true, 'error' => 'disabled', 'message' => 'FCM is disabled in settings.'];
        }

        // Prefer HTTP v1 when service account is configured.
        if ($serviceAccountJson !== '' || $serviceAccountPath !== '' || $projectId !== '') {
            $diagnostic = $this->diagnose($cfg);
            if (!($diagnostic['configured'] ?? false)) {
                Log::warning('FCM skipped: configuration incomplete.', ['title' => $title, 'reason' => $diagnostic['reason'] ?? 'unknown']);
                return [
                    'ok' => false,
                    'skipped' => true,
                    'error' => (string) ($diagnostic['reason'] ?? 'missing_fcm_configuration'),
                    'message' => (string) ($diagnostic['message'] ?? 'FCM configuration is incomplete.'),
                ];
            }

            return $this->sendV1($token, $title, $body, $data, $serviceAccountPath, $projectId, $serviceAccountJson);
        }

        if ($serverKey === '') {
            Log::warning('FCM skipped: no Firebase credentials configured.', ['title' => $title]);
            return [
                'ok' => false,
                'skipped' => true,
                'error' => 'missing_firebase_configuration',
                'message' => 'Firebase credentials are not configured on the server.',
            ];
        }

        return $this->sendLegacy($token, $title, $body, $data, $serverKey);
    }

    public function isConfigured(): bool
    {
        return (bool) ($this->diagnose()['configured'] ?? false);
    }

    /**
     * Safe diagnostic status for admin UI/logs. Never includes secrets.
     *
     * @param array<string,mixed>|null $cfg
     * @return array{configured:bool,reason:string,message:string,project_id:string,credentials_path_configured:bool,credentials_file_exists:bool}
     */
    public function diagnose(?array $cfg = null): array
    {
        $cfg = $cfg ?? $this->config();
        $enabled = (bool) ($cfg['enabled'] ?? true);
        $projectId = trim((string) ($cfg['projectId'] ?? ''));
        $serviceAccountJson = trim((string) ($cfg['serviceAccountJson'] ?? ''));
        $serviceAccountPath = trim((string) ($cfg['serviceAccountPath'] ?? ''));
        $serverKey = trim((string) ($cfg['serverKey'] ?? ''));

        $resolvedPath = $this->resolveCredentialsPath($serviceAccountPath);
        $fileExists = $resolvedPath !== null;

        $base = [
            'configured' => false,
            'reason' => 'ok',
            'message' => 'FCM is configured.',
            'project_id' => $projectId,
            'credentials_path_configured' => $serviceAccountPath !== '',
            'credentials_file_exists' => $fileExists,
            'service_account_json_configured' => $serviceAccountJson !== '',
            'legacy_server_key_configured' => $serverKey !== '',
        ];

        if (!$enabled) {
            return array_merge($base, [
                'reason' => 'disabled',
                'message' => 'FCM is disabled in settings.',
            ]);
        }

        if ($serviceAccountJson !== '') {
            $sa = json_decode($serviceAccountJson, true);
            if (!is_array($sa)) {
                return array_merge($base, ['reason' => 'invalid_service_account_json', 'message' => 'Firebase service account JSON is invalid.']);
            }
            if (empty($sa['client_email']) || empty($sa['private_key'])) {
                return array_merge($base, ['reason' => 'invalid_service_account_json', 'message' => 'Firebase service account JSON is missing required fields.']);
            }
            $jsonProject = trim((string) ($sa['project_id'] ?? ''));
            if ($projectId === '' && $jsonProject === '') {
                return array_merge($base, ['reason' => 'missing_project_id', 'message' => 'Firebase project ID is missing.']);
            }
            if ($projectId !== '' && $jsonProject !== '' && $projectId !== $jsonProject) {
                return array_merge($base, ['reason' => 'project_id_mismatch', 'message' => 'FCM project ID does not match the service account project.']);
            }
            return array_merge($base, ['configured' => true]);
        }

        if ($serviceAccountPath !== '') {
            if (!$fileExists) {
                return array_merge($base, ['reason' => 'credentials_file_missing', 'message' => 'Firebase credentials file is missing.']);
            }
            if (!is_readable($resolvedPath)) {
                return array_merge($base, ['reason' => 'credentials_file_unreadable', 'message' => 'Firebase credentials file is not readable by the application.']);
            }
            $json = file_get_contents($resolvedPath);
            $sa = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($sa)) {
                return array_merge($base, ['reason' => 'invalid_service_account_json', 'message' => 'Firebase credentials file does not contain valid JSON.']);
            }
            if (empty($sa['client_email']) || empty($sa['private_key']) || empty($sa['type'])) {
                return array_merge($base, ['reason' => 'invalid_service_account_json', 'message' => 'Firebase credentials file is missing required service account fields.']);
            }
            $jsonProject = trim((string) ($sa['project_id'] ?? ''));
            if ($projectId === '' && $jsonProject === '') {
                return array_merge($base, ['reason' => 'missing_project_id', 'message' => 'Firebase project ID is missing.']);
            }
            if ($projectId !== '' && $jsonProject !== '' && $projectId !== $jsonProject) {
                return array_merge($base, ['reason' => 'project_id_mismatch', 'message' => 'FCM project ID does not match the service account project.']);
            }
            return array_merge($base, ['configured' => true]);
        }

        if ($serverKey !== '') {
            return array_merge($base, ['configured' => true, 'message' => 'Legacy FCM server key is configured.']);
        }

        return array_merge($base, [
            'reason' => 'missing_firebase_configuration',
            'message' => 'Firebase credentials are not configured on the server.',
        ]);
    }

    /** @return array<string,mixed> */
    public function config(): array
    {
        $serviceConfig = config('services.fcm', []);
        $firebaseConfig = config('services.firebase', []);

        $cfg = [
            'enabled' => (bool) ($serviceConfig['enabled'] ?? config('services.fcm.enabled', true)),
            'projectId' => (string) ($serviceConfig['project_id'] ?? $firebaseConfig['project_id'] ?? ''),
            'serviceAccountPath' => (string) ($serviceConfig['credentials'] ?? $firebaseConfig['credentials'] ?? ''),
            'serviceAccountJson' => '',
            'serverKey' => (string) ($serviceConfig['server_key'] ?? ''),
            'timeout' => (int) ($serviceConfig['timeout'] ?? 15),
        ];

        // Env fallback keeps local/dev working even before config cache is rebuilt.
        if ($cfg['projectId'] === '') {
            $cfg['projectId'] = (string) (env('FCM_PROJECT_ID', '') ?: env('FIREBASE_PROJECT_ID', ''));
        }
        if ($cfg['serviceAccountPath'] === '') {
            $cfg['serviceAccountPath'] = (string) (env('FIREBASE_CREDENTIALS', '') ?: env('FCM_SERVICE_ACCOUNT', '') ?: env('GOOGLE_APPLICATION_CREDENTIALS', ''));
        }
        if ($cfg['serverKey'] === '') {
            $cfg['serverKey'] = (string) env('FCM_SERVER_KEY', '');
        }

        try {
            if (Schema::hasTable('system_settings')) {
                $db = SystemSetting::getValue('fcm', []);
                if (is_array($db)) {
                    if (array_key_exists('enabled', $db)) $cfg['enabled'] = (bool) $db['enabled'];
                    if (!empty($db['projectId'])) $cfg['projectId'] = (string) $db['projectId'];
                    if (!empty($db['serverKey'])) $cfg['serverKey'] = (string) $db['serverKey'];
                    if (!empty($db['serviceAccountJson'])) $cfg['serviceAccountJson'] = (string) $db['serviceAccountJson'];
                }
            }
        } catch (\Throwable $e) {
            // ignore DB config read failures
        }
        return $cfg;
    }

    /** @param array<string,string> $data @return array{ok:bool,skipped?:bool,error?:string,status?:int,message?:string} */
    private function sendLegacy(string $token, string $title, string $body, array $data, string $serverKey): array
    {
        try {
            $channel = $this->channelFor($data);
            $sound = $this->soundFor($data);
            $isTripRequest = (($data['type'] ?? '') === 'trip_requested');
            $payload = [
                'to' => $token,
                'priority' => 'high',
                'android_channel_id' => $channel,
                'data' => $this->stringifyData($data + ['title' => $title, 'body' => $body, 'click_action' => 'FLUTTER_NOTIFICATION_CLICK']),
            ];
            if (!$isTripRequest) {
                $payload['notification'] = [
                    'title' => $title,
                    'body' => $body,
                    'sound' => $sound,
                    'icon' => 'ic_stat_yeha',
                    'color' => '#059669',
                    'tag' => $this->notificationTag($data),
                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                ];
            }
            $res = Http::timeout($this->timeout())->withToken($serverKey)
                ->acceptJson()
                ->asJson()
                ->post('https://fcm.googleapis.com/fcm/send', $payload);
            if ($res->failed()) {
                Log::warning('FCM legacy send failed', ['status' => $res->status(), 'body' => $this->safeBody($res->body())]);
                return ['ok' => false, 'error' => 'legacy_http_' . $res->status(), 'status' => $res->status(), 'message' => 'Legacy FCM request was rejected.'];
            }
            Log::info('FCM legacy send ok', ['status' => $res->status()]);
            return ['ok' => true, 'status' => $res->status(), 'message' => 'Notification accepted by legacy FCM endpoint.'];
        } catch (\Throwable $e) {
            Log::warning('FCM legacy send exception', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'legacy_exception', 'message' => 'Legacy FCM request failed.'];
        }
    }

    /** @param array<string,string> $data @return array{ok:bool,skipped?:bool,error?:string,status?:int,message?:string,firebase_message_id?:string} */
    private function sendV1(string $token, string $title, string $body, array $data, string $serviceAccountPath, string $projectId = '', string $serviceAccountJson = ''): array
    {
        try {
            $sa = $this->loadServiceAccount($serviceAccountPath, $serviceAccountJson);
            if (!($sa['ok'] ?? false)) {
                return [
                    'ok' => false,
                    'skipped' => true,
                    'error' => (string) ($sa['error'] ?? 'invalid_service_account'),
                    'message' => (string) ($sa['message'] ?? 'Firebase service account is invalid.'),
                ];
            }

            /** @var array<string,mixed> $account */
            $account = $sa['account'];
            $projectId = $projectId ?: (string) ($account['project_id'] ?? '');
            if ($projectId === '') {
                return ['ok' => false, 'skipped' => true, 'error' => 'missing_project_id', 'message' => 'Firebase project ID is missing.'];
            }
            $jsonProject = trim((string) ($account['project_id'] ?? ''));
            if ($jsonProject !== '' && $projectId !== $jsonProject) {
                Log::warning('FCM v1 project mismatch', ['configured_project_id' => $projectId, 'service_account_project_id' => $jsonProject]);
                return ['ok' => false, 'skipped' => true, 'error' => 'project_id_mismatch', 'message' => 'FCM project ID does not match the service account project.'];
            }

            $accessToken = $this->getAccessToken($account);
            if (!($accessToken['ok'] ?? false)) {
                return $accessToken;
            }

            $channel = $this->channelFor($data);
            $sound = $this->soundFor($data);
            $isTripRequest = (($data['type'] ?? '') === 'trip_requested');
            $message = [
                'token' => $token,
                'data' => $this->stringifyData($data + ['title' => $title, 'body' => $body, 'click_action' => 'FLUTTER_NOTIFICATION_CLICK']),
                'android' => [
                    'priority' => 'HIGH',
                    'ttl' => $isTripRequest ? '180s' : '3600s',
                ],
            ];
            if (!$isTripRequest) {
                $message['android']['notification'] = [
                    'sound' => $sound,
                    'channel_id' => $channel,
                    'icon' => 'ic_stat_yeha',
                    'color' => '#059669',
                    'tag' => $this->notificationTag($data),
                    'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                    'visibility' => 'PUBLIC',
                    'notification_priority' => 'PRIORITY_MAX',
                    'default_vibrate_timings' => false,
                    'vibrate_timings' => ['0.16s', '0.09s', '0.16s'],
                ];
                $message['notification'] = [
                    'title' => $title,
                    'body' => $body,
                ];
            }
            $payload = [
                'message' => array_merge($message, [
                    'apns' => [
                        'headers' => [
                            'apns-priority' => '10',
                            'apns-push-type' => 'alert',
                        ],
                        'payload' => [
                            'aps' => [
                                'alert' => [
                                    'title' => $title,
                                    'body' => $body,
                                ],
                                'sound' => $sound === 'default' ? 'default' : $sound . '.wav',
                                'badge' => 1,
                                'mutable-content' => 1,
                                'category' => $this->notificationTag($data),
                            ],
                        ],
                    ],
                ]),
            ];

            $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode($projectId) . '/messages:send';
            $res = Http::timeout($this->timeout())
                ->withToken((string) $accessToken['token'])
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);

            if ($res->failed()) {
                return $this->failedV1Response($res->status(), $res->json(), $res->body(), $token);
            }

            $name = $res->json('name');
            Log::info('FCM v1 send accepted', ['status' => $res->status(), 'project_id' => $projectId, 'message_name_present' => is_string($name) && $name !== '']);
            return [
                'ok' => true,
                'status' => $res->status(),
                'message' => 'Firebase accepted the notification for delivery.',
                'firebase_message_id' => is_string($name) ? $name : null,
            ];
        } catch (\Throwable $e) {
            Log::warning('FCM v1 send exception', ['error' => $e->getMessage()]);
            return ['ok' => false, 'error' => 'fcm_exception', 'message' => 'FCM request failed before Firebase accepted it.'];
        }
    }

    /**
     * @param mixed $json
     * @return array{ok:bool,skipped?:bool,error:string,status:int,message:string}
     */
    private function failedV1Response(int $status, mixed $json, string $rawBody, string $token): array
    {
        $body = is_array($json) ? $json : [];
        $errorStatus = strtoupper((string) data_get($body, 'error.status', ''));
        $errorCode = strtoupper((string) data_get($body, 'error.details.0.errorCode', ''));
        $message = (string) data_get($body, 'error.message', 'Firebase rejected the FCM request.');
        $code = $errorCode !== '' ? $errorCode : $errorStatus;

        Log::warning('FCM v1 send failed', [
            'status' => $status,
            'error_status' => $errorStatus,
            'error_code' => $errorCode,
            'body' => $this->safeBody($rawBody),
        ]);

        if (in_array($code, ['UNREGISTERED', 'NOT_FOUND'], true) || ($status === 404 && $errorCode === 'UNREGISTERED')) {
            DeviceToken::where('token', $token)->delete();
            return ['ok' => false, 'error' => 'invalid_device_token', 'status' => $status, 'message' => 'The device registration token is invalid or expired.'];
        }

        if ($status === 401 || $status === 403) {
            $apiDisabled = str_contains(strtolower($message), 'has not been used in project')
                || str_contains(strtolower($message), 'api has not been used')
                || str_contains(strtolower($message), 'cloud messaging api')
                || $code === 'PERMISSION_DENIED' && str_contains(strtolower($message), 'disabled');

            if ($apiDisabled) {
                return ['ok' => false, 'error' => 'firebase_messaging_api_disabled', 'status' => $status, 'message' => 'Firebase Cloud Messaging API is disabled for this project.'];
            }

            if ($code === 'PERMISSION_DENIED' || $status === 403) {
                return ['ok' => false, 'error' => 'firebase_permission_denied', 'status' => $status, 'message' => 'Firebase denied permission for this service account.'];
            }

            return ['ok' => false, 'error' => 'firebase_authentication_failed', 'status' => $status, 'message' => 'Firebase authentication failed.'];
        }

        if ($status === 429) {
            return ['ok' => false, 'error' => 'firebase_rate_limited', 'status' => $status, 'message' => 'Firebase rate-limited the notification request.'];
        }

        if ($status >= 500) {
            return ['ok' => false, 'error' => 'firebase_server_error', 'status' => $status, 'message' => 'Firebase returned a server error while sending the notification.'];
        }

        if ($code === 'INVALID_ARGUMENT' && str_contains(strtolower($message), 'registration token')) {
            return ['ok' => false, 'error' => 'invalid_device_token', 'status' => $status, 'message' => 'The device registration token is invalid.'];
        }

        return ['ok' => false, 'error' => strtolower($code ?: 'firebase_rejected'), 'status' => $status, 'message' => 'Firebase rejected the notification request.'];
    }

    /**
     * @param array<string,mixed> $sa
     * @return array{ok:bool,token?:string,error?:string,status?:int,message?:string}
     */
    private function getAccessToken(array $sa): array
    {
        $cached = self::$accessTokenCache;
        if (is_array($cached) && ($cached['expires_at'] ?? 0) > (time() + 60) && !empty($cached['token'])) {
            return ['ok' => true, 'token' => $cached['token']];
        }

        $now = $this->googleTime();
        $header = $this->b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claim = $this->b64url(json_encode([
            'iss' => $sa['client_email'],
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $input = $header . '.' . $claim;

        $privateKey = (string) ($sa['private_key'] ?? '');
        $key = openssl_pkey_get_private($privateKey);
        if ($key === false) {
            Log::warning('FCM v1: cannot read service account private key');
            return ['ok' => false, 'error' => 'invalid_service_account_private_key', 'message' => 'Firebase service account private key could not be loaded.'];
        }

        $sig = '';
        $ok = openssl_sign($input, $sig, $key, 'SHA256');
        if (!$ok) {
            Log::warning('FCM v1: cannot sign JWT');
            return ['ok' => false, 'error' => 'service_account_signing_failed', 'message' => 'Firebase service account authentication failed.'];
        }
        $jwt = $input . '.' . $this->b64url($sig);

        $res = Http::timeout($this->timeout())->asForm()->post('https://oauth2.googleapis.com/token', [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);
        if ($res->failed()) {
            Log::warning('FCM v1 token exchange failed', ['status' => $res->status(), 'body' => $this->safeBody($res->body())]);
            $body = $res->json();
            $oauthError = is_array($body) ? (string) ($body['error_description'] ?? $body['error'] ?? '') : '';
            $message = 'Firebase service account authentication failed.';
            $error = 'firebase_authentication_failed';
            if (str_contains(strtolower($oauthError), 'invalid_grant')) {
                $message = 'Firebase service account credentials were rejected by Google OAuth.';
            }
            return ['ok' => false, 'error' => $error, 'status' => $res->status(), 'message' => $message];
        }

        $token = $res->json('access_token');
        $expiresIn = (int) ($res->json('expires_in') ?: 3600);
        if (!is_string($token) || $token === '') {
            return ['ok' => false, 'error' => 'firebase_authentication_failed', 'message' => 'Firebase service account authentication failed.'];
        }

        self::$accessTokenCache = [
            'token' => $token,
            'expires_at' => time() + max(60, $expiresIn - 60),
        ];

        return ['ok' => true, 'token' => $token];
    }

    /**
     * @return array{ok:bool,account?:array<string,mixed>,error?:string,message?:string}
     */
    private function loadServiceAccount(string $serviceAccountPath, string $serviceAccountJson = ''): array
    {
        $sa = null;
        if ($serviceAccountJson !== '') {
            $sa = json_decode($serviceAccountJson, true);
            if (!is_array($sa)) {
                return ['ok' => false, 'error' => 'invalid_service_account_json', 'message' => 'Firebase service account JSON is invalid.'];
            }
        } else {
            $path = $this->resolveCredentialsPath($serviceAccountPath);
            if ($path === null) {
                Log::warning('FCM v1 skipped: service account file not found', ['path' => $serviceAccountPath]);
                return ['ok' => false, 'error' => 'credentials_file_missing', 'message' => 'Firebase credentials file is missing.'];
            }
            if (!is_readable($path)) {
                return ['ok' => false, 'error' => 'credentials_file_unreadable', 'message' => 'Firebase credentials file is not readable by the application.'];
            }
            $json = file_get_contents($path);
            $sa = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($sa)) {
                return ['ok' => false, 'error' => 'invalid_service_account_json', 'message' => 'Firebase credentials file does not contain valid JSON.'];
            }
        }

        if (empty($sa['client_email']) || empty($sa['private_key']) || empty($sa['type'])) {
            return ['ok' => false, 'error' => 'invalid_service_account_json', 'message' => 'Firebase service account JSON is missing required fields.'];
        }

        return ['ok' => true, 'account' => $sa];
    }

    private function resolveCredentialsPath(string $serviceAccountPath): ?string
    {
        $path = trim($serviceAccountPath);
        if ($path === '') return null;
        if (is_file($path)) return $path;

        $candidate = base_path($path);
        if (is_file($candidate)) return $candidate;

        $storageCandidate = storage_path($path);
        if (is_file($storageCandidate)) return $storageCandidate;

        return null;
    }

    private function timeout(): int
    {
        $cfg = $this->config();
        $timeout = (int) ($cfg['timeout'] ?? 15);
        return max(5, min(30, $timeout));
    }

    /** @param array<string,mixed> $data */
    private function channelFor(array $data): string
    {
        $type = (string) ($data['type'] ?? '');
        if (in_array($type, ['wallet_recharge', 'wallet_deposit_approved', 'wallet_deposit_rejected'], true)) {
            return 'yeha_wallet_approvals_v3';
        }
        if ($type === 'trip_requested') {
            return 'yeha_trip_requests_v1';
        }
        return 'yeha_notifications_v2';
    }

    /** @param array<string,mixed> $data */
    private function soundFor(array $data): string
    {
        $type = (string) ($data['type'] ?? '');
        $approvedWallet = $type === 'wallet_deposit_approved'
            || ($type === 'wallet_recharge' && ($data['status'] ?? '') === 'APPROVED');
        if ($approvedWallet || $type === 'admin_broadcast' || $type === '') {
            return 'notification';
        }
        if ($type === 'trip_requested') {
            return 'default';
        }
        return 'default';
    }

    /** @param array<string,mixed> $data */
    private function notificationTag(array $data): string
    {
        $type = (string) ($data['type'] ?? '');
        if (in_array($type, ['wallet_recharge', 'wallet_deposit_approved', 'wallet_deposit_rejected'], true)) {
            return 'wallet_recharge';
        }
        if ($type === 'admin_broadcast') return 'admin_broadcast';
        if ($type === 'trip_requested') return 'trip_request';
        return 'yeha_update';
    }

    private function googleTime(): int
    {
        try {
            $res = Http::timeout(5)->head('https://oauth2.googleapis.com/token');
            $date = $res->header('Date');
            if (is_string($date) && $date !== '') {
                $timestamp = strtotime($date);
                if ($timestamp !== false) return $timestamp;
            }
        } catch (\Throwable $e) {
            Log::warning('FCM v1 could not read Google time', ['error' => $e->getMessage()]);
        }
        return time();
    }

    private function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @param array<string,mixed> $data
     * @return array<string,string>
     */
    private function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if ($v === null) continue;
            $out[(string) $k] = is_scalar($v) ? (string) $v : json_encode($v);
        }
        return $out;
    }

    private function safeBody(string $body): string
    {
        $body = preg_replace('/("private_key"\s*:\s*")[^"]+(")/i', '$1[REDACTED]$2', $body) ?? $body;
        $body = preg_replace('/("access_token"\s*:\s*")[^"]+(")/i', '$1[REDACTED]$2', $body) ?? $body;
        return mb_substr($body, 0, 1000);
    }
}
