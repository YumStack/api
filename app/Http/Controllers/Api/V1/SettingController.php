<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use App\Services\DriverMapSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SettingController extends Controller
{
    public function roles(): JsonResponse
    {
        return response()->json([
            'data' => Role::query()->get()->map(fn (Role $role) => $role->toApiArray()),
        ]);
    }

    public function togglePermission(Request $request, string $roleKey): JsonResponse
    {
        $data = $request->validate([
            'module' => ['required', 'string'],
            'action' => ['required', 'string'],
        ]);

        $role = Role::findOrFail($roleKey);
        $permissions = $role->permissions ?? [];
        $current = $permissions[$data['module']] ?? [];

        if (in_array($data['action'], $current, true)) {
            $current = array_values(array_filter($current, fn ($a) => $a !== $data['action']));
        } else {
            $current[] = $data['action'];
        }

        $permissions[$data['module']] = $current;
        $role->permissions = $permissions;
        $role->save();

        return response()->json($role->fresh()->toApiArray());
    }

    public function storeRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'key' => ['nullable', 'string', 'max:100', 'regex:/^[a-z0-9_]+$/', Rule::unique('roles', 'key')],
            'description' => ['nullable', 'string', 'max:500'],
            'default_route' => ['nullable', 'string', 'max:100'],
            'permissions' => ['nullable', 'array'],
        ]);

        $key = $data['key'] ?? $this->makeRoleKey($data['name']);
        if (Role::where('key', $key)->exists()) {
            return response()->json(['message' => 'Role key already exists. Choose a different name.'], 422);
        }

        $role = Role::create([
            'key' => $key,
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'is_system' => false,
            'default_route' => $data['default_route'] ?? '/admin',
            'permissions' => $this->normalizePermissions($data['permissions'] ?? []),
        ]);

        return response()->json($role->toApiArray(), 201);
    }

    public function updateRole(Request $request, string $roleKey): JsonResponse
    {
        $role = Role::findOrFail($roleKey);

        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:500'],
            'default_route' => ['nullable', 'string', 'max:100'],
            'permissions' => ['nullable', 'array'],
        ]);

        $payload = [];
        if (array_key_exists('name', $data)) {
            $payload['name'] = $data['name'];
        }
        if (array_key_exists('description', $data)) {
            $payload['description'] = $data['description'];
        }
        if (array_key_exists('default_route', $data)) {
            $payload['default_route'] = $data['default_route'] ?: '/admin';
        }
        if (array_key_exists('permissions', $data)) {
            $payload['permissions'] = $this->normalizePermissions($data['permissions'] ?? []);
        }

        $role->fill($payload);
        $role->save();

        return response()->json($role->fresh()->toApiArray());
    }

    public function destroyRole(string $roleKey): JsonResponse
    {
        $role = Role::findOrFail($roleKey);

        if ($roleKey === 'super_admin') {
            return response()->json(['message' => 'Super Admin role cannot be deleted.'], 422);
        }

        $usersCount = User::where('role', $roleKey)->count();
        if ($usersCount > 0) {
            return response()->json([
                'message' => "Cannot delete role. {$usersCount} user(s) are assigned to this role.",
            ], 422);
        }

        $role->delete();

        return response()->json(['deleted' => true, 'key' => $roleKey]);
    }

    private function makeRoleKey(string $name): string
    {
        $base = Str::of($name)->lower()->trim()->replaceMatches('/[^a-z0-9]+/', '_')->trim('_')->toString();
        $base = $base !== '' ? $base : 'role';
        $key = $base;
        $i = 2;
        while (Role::where('key', $key)->exists()) {
            $key = $base.'_'.$i;
            $i++;
        }
        return $key;
    }

    private function normalizePermissions(mixed $permissions): array
    {
        if (!is_array($permissions)) {
            return [];
        }

        $normalized = [];
        foreach ($permissions as $module => $actions) {
            if (!is_string($module) || $module === '') {
                continue;
            }
            if (!is_array($actions)) {
                continue;
            }
            $clean = array_values(array_unique(array_filter($actions, fn ($a) => is_string($a) && $a !== '')));
            $normalized[$module] = $clean;
        }

        return $normalized;
    }

    public function auditLogs(Request $request): JsonResponse
    {
        $query = AuditLog::query()->orderByDesc('created_at');

        if (! $this->isSuperAdmin($request)) {
            $tenantId = $this->tenantId($request);
            if ($tenantId) {
                $query->where('company_id', $tenantId);
            }
        }

        return response()->json([
            'data' => $query->get()->map(fn (AuditLog $log) => $log->toApiArray()),
        ]);
    }

    public function getFcmSettings(Request $request): JsonResponse
    {
        $s = SystemSetting::getValue('fcm', []);
        if (!is_array($s)) $s = [];

        $fcm = app(\App\Services\FcmService::class);
        $cfg = $fcm->config();
        $diagnostic = $fcm->diagnose($cfg);

        $projectId = (string) ($s['projectId'] ?? $cfg['projectId'] ?? '');
        $hasServerKey = !empty($s['serverKey']) || !empty($cfg['serverKey'] ?? '');
        $hasServiceAccount = !empty($s['serviceAccountJson']) || !empty($cfg['serviceAccountPath'] ?? '');

        return response()->json([
            'enabled' => (bool) ($s['enabled'] ?? $cfg['enabled'] ?? false),
            'projectId' => $projectId,
            'serverKey' => isset($s['serverKey']) && $s['serverKey'] !== '' ? '********' : '',
            'hasServerKey' => $hasServerKey,
            'serviceAccountJson' => isset($s['serviceAccountJson']) && $s['serviceAccountJson'] !== '' ? '[saved]' : '',
            'hasServiceAccount' => $hasServiceAccount,
            'configured' => (bool) ($diagnostic['configured'] ?? false),
            'reason' => $diagnostic['reason'] ?? null,
            'message' => $diagnostic['message'] ?? null,
            'credentialsPathConfigured' => (bool) ($diagnostic['credentials_path_configured'] ?? false),
            'credentialsFileExists' => (bool) ($diagnostic['credentials_file_exists'] ?? false),
            'updatedAt' => $s['updatedAt'] ?? null,
        ]);
    }

    public function updateFcmSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'projectId' => ['nullable', 'string', 'max:190'],
            'serverKey' => ['nullable', 'string', 'max:5000'],
            'serviceAccountJson' => ['nullable', 'string'],
        ]);
        $current = SystemSetting::getValue('fcm', []);
        if (!is_array($current)) $current = [];

        $next = $current;
        $next['enabled'] = array_key_exists('enabled', $data) ? (bool) $data['enabled'] : (bool) ($current['enabled'] ?? false);
        if (array_key_exists('projectId', $data)) $next['projectId'] = trim((string) $data['projectId']);
        // Only overwrite secrets when a real value is provided (not masked placeholder).
        if (array_key_exists('serverKey', $data)) {
            $v = trim((string) $data['serverKey']);
            if ($v !== '' && $v !== '********') $next['serverKey'] = $v;
            if ($v === '') unset($next['serverKey']);
        }
        if (array_key_exists('serviceAccountJson', $data)) {
            $v = trim((string) $data['serviceAccountJson']);
            if ($v !== '' && $v !== '[saved]') {
                $json = json_decode($v, true);
                if (!is_array($json) || empty($json['client_email']) || empty($json['private_key'])) {
                    return response()->json(['message' => 'Invalid service account JSON.'], 422);
                }
                $next['serviceAccountJson'] = $v;
                if (empty($next['projectId']) && !empty($json['project_id'])) $next['projectId'] = $json['project_id'];
            }
            if ($v === '') unset($next['serviceAccountJson']);
        }
        $next['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('fcm', $next);

        return $this->getFcmSettings($request);
    }

    public function getMapsSettings(Request $request): JsonResponse
    {
        $s = SystemSetting::getValue('maps', []);
        if (!is_array($s)) $s = [];
        return response()->json([
            'apiKey' => (string) ($s['apiKey'] ?? ''),
            'mapId' => (string) ($s['mapId'] ?? ''),
            'hasApiKey' => !empty($s['apiKey']),
            'updatedAt' => $s['updatedAt'] ?? null,
        ]);
    }

    public function updateMapsSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'apiKey' => ['nullable', 'string', 'max:500'],
            'mapId' => ['nullable', 'string', 'max:190'],
        ]);
        $current = SystemSetting::getValue('maps', []);
        if (!is_array($current)) $current = [];
        $next = $current;
        if (array_key_exists('apiKey', $data)) $next['apiKey'] = trim((string) $data['apiKey']);
        if (array_key_exists('mapId', $data)) $next['mapId'] = trim((string) $data['mapId']);
        $next['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('maps', $next);
        return $this->getMapsSettings($request);
    }

    public function getDriverMapSettings(Request $request, DriverMapSettings $driverMapSettings): JsonResponse
    {
        return response()->json($driverMapSettings->current());
    }

    public function updateDriverMapSettings(Request $request, DriverMapSettings $driverMapSettings): JsonResponse
    {
        $data = $request->validate([
            'provider' => ['required', Rule::in(DriverMapSettings::PROVIDERS)],
            'tile_url' => ['nullable', 'string', 'max:500', 'regex:/^https:\/\//i'],
            'min_zoom' => ['required', 'integer', 'min:1', 'max:22'],
            'max_zoom' => ['required', 'integer', 'min:1', 'max:22', 'gte:min_zoom'],
            'attribution' => ['nullable', 'string', 'max:300'],
        ]);

        $payload = [
            'provider' => $data['provider'],
            'tile_url' => trim((string) ($data['tile_url'] ?? '')) ?: (string) config('services.map.tile_url'),
            'min_zoom' => (int) $data['min_zoom'],
            'max_zoom' => (int) $data['max_zoom'],
            'attribution' => trim((string) ($data['attribution'] ?? '')) ?: (string) config('services.map.attribution'),
        ];

        $current = $driverMapSettings->update($payload);

        try {
            AuditLog::create([
                'id' => (string) Str::uuid(),
                'company_id' => $request->user()?->company_id,
                'actor_name' => $request->user()?->name ?? 'Admin',
                'actor_role' => $request->user()?->role ?? 'super_admin',
                'action' => 'settings.driver_map_provider_updated',
                'resource' => 'driver_map_provider',
                'details' => 'Driver app map provider set to '.$payload['provider'].'.',
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            // Do not block the setting update if audit logging fails.
        }

        return response()->json($current);
    }

    public function getDriverMapConfig(DriverMapSettings $driverMapSettings, \App\Services\MapAccessService $mapAccess): JsonResponse
    {
        $config = $driverMapSettings->current();
        $driver = request()->attributes->get('driver');
        $issued = $driver instanceof \App\Models\Driver ? $mapAccess->issueForDriver($driver) : null;

        $payload = [
            'driver_map_provider' => $config['driver_map_provider'],
            'driver_map_tile_url' => $config['driver_map_tile_url'],
            'driver_map_min_zoom' => $config['driver_map_min_zoom'],
            'driver_map_max_zoom' => $config['driver_map_max_zoom'],
            'driver_map_attribution' => $config['driver_map_attribution'],
            'updated_at' => $config['updated_at'],
        ];

        if ($issued !== null) {
            $payload['map_access_token'] = $issued['map_access_token'];
            $payload['map_token_expires_at'] = $issued['map_token_expires_at'];
        }

        return response()->json($payload, 200, ['Cache-Control' => 'no-store, private']);
    }

    public function getRealtimeSettings(Request $request): JsonResponse
    {
        $s = SystemSetting::getValue('centrifugo', []);
        if (!is_array($s)) $s = [];
        return response()->json([
            'provider' => 'centrifugo',
            'wsUrl' => (string) ($s['wsUrl'] ?? config('services.centrifugo.ws_url', '')),
            'apiUrl' => (string) ($s['apiUrl'] ?? config('services.centrifugo.api_url', '')),
            'apiKey' => !empty($s['apiKey']) ? '********' : '',
            'hasApiKey' => !empty($s['apiKey']) || (string) config('services.centrifugo.api_key', '') !== '',
            'tokenHmacSecretKey' => !empty($s['tokenHmacSecretKey']) ? '********' : '',
            'hasTokenSecret' => !empty($s['tokenHmacSecretKey']) || (string) config('services.centrifugo.token_hmac_secret_key', '') !== '',
            'channelPrefix' => (string) ($s['channelPrefix'] ?? config('services.centrifugo.channel_prefix', 'yeha')),
            'updatedAt' => $s['updatedAt'] ?? null,
        ]);
    }

    public function updateRealtimeSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'wsUrl' => ['nullable', 'string', 'max:500'],
            'apiUrl' => ['nullable', 'string', 'max:500'],
            'apiKey' => ['nullable', 'string', 'max:500'],
            'tokenHmacSecretKey' => ['nullable', 'string', 'max:500'],
            'channelPrefix' => ['nullable', 'string', 'max:100'],
        ]);
        $current = SystemSetting::getValue('centrifugo', []);
        if (!is_array($current)) $current = [];
        $next = $current;
        foreach (['wsUrl', 'apiUrl'] as $field) {
            if (array_key_exists($field, $data)) $next[$field] = trim((string) $data[$field]);
        }
        if (array_key_exists('channelPrefix', $data)) {
            $next['channelPrefix'] = trim((string) $data['channelPrefix']) ?: 'yeha';
        }
        foreach (['apiKey', 'tokenHmacSecretKey'] as $secretField) {
            if (! array_key_exists($secretField, $data)) continue;
            $v = trim((string) $data[$secretField]);
            if ($v !== '' && $v !== '********') $next[$secretField] = $v;
            if ($v === '') unset($next[$secretField]);
        }
        $next['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('centrifugo', $next);
        return $this->getRealtimeSettings($request);
    }

    public function getAppUpdateSettings(Request $request): JsonResponse
    {
        $cfg = config('app_update.android', []);
        $s = SystemSetting::getValue('app_update_android', []);
        if (!is_array($s)) $s = [];

        return response()->json([
            'android' => [
                'latestVersion' => (string) ($s['latestVersion'] ?? $cfg['latest_version'] ?? '1.0.0'),
                'latestBuild' => (int) ($s['latestBuild'] ?? $cfg['latest_build'] ?? 1),
                'minSupportedBuild' => (int) ($s['minSupportedBuild'] ?? $cfg['min_supported_build'] ?? 1),
                'force' => array_key_exists('force', $s) ? (bool) $s['force'] : (bool) ($cfg['force'] ?? false),
                'title' => (string) ($s['title'] ?? $cfg['title'] ?? 'Update available'),
                'message' => (string) ($s['message'] ?? $cfg['message'] ?? 'A new version is available.'),
                'apkUrl' => (string) ($s['apkUrl'] ?? $cfg['apk_url'] ?? ''),
                'updatedAt' => $s['updatedAt'] ?? null,
            ],
        ]);
    }

    public function updateAppUpdateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'latestVersion' => ['nullable', 'string', 'max:50'],
            'latestBuild' => ['nullable', 'integer', 'min:0'],
            'minSupportedBuild' => ['nullable', 'integer', 'min:0'],
            'force' => ['nullable', 'boolean'],
            'title' => ['nullable', 'string', 'max:120'],
            'message' => ['nullable', 'string', 'max:1000'],
            'apkUrl' => ['nullable', 'string', 'max:2000'],
        ]);

        $current = SystemSetting::getValue('app_update_android', []);
        if (!is_array($current)) $current = [];
        $next = $current;

        if (array_key_exists('latestVersion', $data)) $next['latestVersion'] = trim((string) $data['latestVersion']);
        if (array_key_exists('latestBuild', $data)) $next['latestBuild'] = (int) $data['latestBuild'];
        if (array_key_exists('minSupportedBuild', $data)) $next['minSupportedBuild'] = (int) $data['minSupportedBuild'];
        if (array_key_exists('force', $data)) $next['force'] = (bool) $data['force'];
        if (array_key_exists('title', $data)) $next['title'] = trim((string) $data['title']);
        if (array_key_exists('message', $data)) $next['message'] = trim((string) $data['message']);
        if (array_key_exists('apkUrl', $data)) $next['apkUrl'] = trim((string) $data['apkUrl']);
        $next['updatedAt'] = now()->toISOString();

        SystemSetting::setValue('app_update_android', $next);
        return $this->getAppUpdateSettings($request);
    }

    public function getSuperAdminAccount(Request $request): JsonResponse
    {
        if (! $this->isSuperAdmin($request)) {
            abort(403, 'Only super admin can access this setting.');
        }

        $account = \App\Http\Controllers\Api\V1\AuthController::superAdminAccount();

        return response()->json([
            'name' => $account['name'],
            'username' => $account['username'],
            'email' => $account['email'],
            'hasCustomPassword' => $account['has_custom_password'],
        ]);
    }

    public function updateSuperAdminAccount(Request $request): JsonResponse
    {
        if (! $this->isSuperAdmin($request)) {
            abort(403, 'Only super admin can update this setting.');
        }

        $data = $request->validate([
            'username' => ['nullable', 'string', 'min:3', 'max:100', 'regex:/^[A-Za-z0-9._@-]+$/'],
            'name' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'current_password' => ['required', 'string'],
            'new_password' => ['nullable', 'string', 'min:6', 'max:255', 'confirmed'],
        ]);

        $account = \App\Http\Controllers\Api\V1\AuthController::superAdminAccount();
        if (! \App\Http\Controllers\Api\V1\AuthController::verifySuperAdminPassword((string) $data['current_password'], $account)) {
            return response()->json(['message' => 'Current password is incorrect.'], 422);
        }

        $newUsername = array_key_exists('username', $data) && trim((string) $data['username']) !== ''
            ? trim((string) $data['username'])
            : $account['username'];
        $newName = array_key_exists('name', $data) && trim((string) $data['name']) !== ''
            ? trim((string) $data['name'])
            : $account['name'];
        $newEmail = array_key_exists('email', $data) && trim((string) $data['email']) !== ''
            ? trim((string) $data['email'])
            : $account['email'];

        // Prevent username collision with other users.
        $conflict = User::query()
            ->where('role', '!=', 'super_admin')
            ->where(function ($q) use ($newUsername, $newEmail) {
                $q->where('username', $newUsername)->orWhere('email', $newEmail);
            })
            ->exists();
        if ($conflict) {
            return response()->json(['message' => 'Username or email is already in use.'], 422);
        }

        $saved = SystemSetting::getValue('superadmin_account', []);
        if (!is_array($saved)) $saved = [];

        $saved['username'] = $newUsername;
        $saved['name'] = $newName;
        $saved['email'] = $newEmail;

        $passwordHash = $account['password_hash'];
        $plainForDb = null;
        if (!empty($data['new_password'])) {
            $passwordHash = Hash::make((string) $data['new_password']);
            $saved['password_hash'] = $passwordHash;
            $plainForDb = (string) $data['new_password'];
        } elseif (!empty($saved['password_hash'])) {
            $passwordHash = $saved['password_hash'];
        }

        $saved['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('superadmin_account', $saved);

        // Keep the super admin user record in sync.
        $user = $request->user();
        if ($user && $user->role === 'super_admin') {
            $userPayload = [
                'name' => $newName,
                'username' => $newUsername,
                'email' => $newEmail,
            ];
            if ($plainForDb !== null) {
                $userPayload['password'] = $plainForDb; // hashed by model cast
            }
            $user->forceFill($userPayload)->save();
        }

        try {
            AuditLog::create([
                'id' => (string) Str::uuid(),
                'company_id' => $request->user()?->company_id,
                'actor_name' => $request->user()?->name ?? 'Super Admin',
                'actor_role' => $request->user()?->role ?? 'super_admin',
                'action' => 'settings.superadmin_account_updated',
                'resource' => 'superadmin_account',
                'details' => 'Super admin account credentials updated (username/password).',
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            // Do not block the update if audit write fails.
        }

        return response()->json([
            'message' => 'Super admin account updated.',
            'account' => [
                'name' => $newName,
                'username' => $newUsername,
                'email' => $newEmail,
                'hasCustomPassword' => !empty($saved['password_hash']),
            ],
            'user' => $request->user()?->fresh()?->toApiArray(),
        ]);
    }

    public function getPublicSettings(): JsonResponse
    {
        $maps = SystemSetting::getValue('maps', []);
        $centrifugo = SystemSetting::getValue('centrifugo', []);
        $fcm = SystemSetting::getValue('fcm', []);
        $prefix = is_array($centrifugo) ? (string) ($centrifugo['channelPrefix'] ?? '') : '';
        if ($prefix === '') {
            $prefix = (string) config('services.centrifugo.channel_prefix', 'yeha');
        }
        $wsUrl = is_array($centrifugo) ? (string) ($centrifugo['wsUrl'] ?? '') : '';
        if ($wsUrl === '') {
            $wsUrl = (string) config('services.centrifugo.ws_url', '');
        }
        return response()->json([
            'maps' => [
                'apiKey' => is_array($maps) ? (string) ($maps['apiKey'] ?? '') : '',
                'mapId' => is_array($maps) ? (string) ($maps['mapId'] ?? '') : '',
            ],
            'centrifugo' => [
                'wsUrl' => $wsUrl,
                'channelPrefix' => $prefix,
            ],
            'firebase' => [
                'projectId' => is_array($fcm) ? (string) ($fcm['projectId'] ?? '') : '',
            ],
        ]);
    }
}
