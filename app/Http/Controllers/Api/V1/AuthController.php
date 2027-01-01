<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public const SUPERADMIN_DEFAULT_USERNAME = 'Yeha.superAdmin';
    public const SUPERADMIN_DEFAULT_EMAIL = 'superadmin@yeha.local';
    public const SUPERADMIN_DEFAULT_NAME = 'Super Admin';

    public static function superAdminAccount(): array
    {
        $saved = SystemSetting::getValue('superadmin_account', []);
        if (! is_array($saved)) {
            $saved = [];
        }
        $hash = self::configuredPasswordHash();

        return [
            'name' => (string) ($saved['name'] ?? self::SUPERADMIN_DEFAULT_NAME),
            'username' => (string) ($saved['username'] ?? self::SUPERADMIN_DEFAULT_USERNAME),
            'email' => (string) ($saved['email'] ?? self::SUPERADMIN_DEFAULT_EMAIL),
            'password_hash' => $hash,
            'has_custom_password' => $hash !== null,
            'has_custom_username' => ! empty($saved['username']) && $saved['username'] !== self::SUPERADMIN_DEFAULT_USERNAME,
        ];
    }

    /**
     * Resolves the super admin password hash from saved settings, environment
     * configuration, or the existing super admin user record. No plaintext
     * fallback is kept in source control.
     */
    private static function configuredPasswordHash(): ?string
    {
        $saved = SystemSetting::getValue('superadmin_account', []);
        if (is_array($saved) && isset($saved['password_hash']) && is_string($saved['password_hash']) && $saved['password_hash'] !== '') {
            return $saved['password_hash'];
        }

        $envHash = config('auth.superadmin_password_hash', env('SUPERADMIN_PASSWORD_HASH'));
        if (is_string($envHash) && $envHash !== '') {
            return $envHash;
        }

        $userHash = User::query()->where('role', 'super_admin')->value('password');

        return is_string($userHash) && $userHash !== '' ? $userHash : null;
    }

    public static function verifySuperAdminPassword(string $plain, array $account): bool
    {
        $hash = isset($account['password_hash']) && is_string($account['password_hash']) && $account['password_hash'] !== ''
            ? $account['password_hash']
            : self::configuredPasswordHash();

        if ($hash !== null && Hash::check($plain, $hash)) {
            return true;
        }

        // Optional plaintext env fallback for controlled deployments (.env).
        $envPassword = config('auth.superadmin_password', env('SUPERADMIN_PASSWORD'));
        return is_string($envPassword) && $envPassword !== '' && hash_equals($envPassword, $plain);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'rememberMe' => ['sometimes', 'boolean'],
            'companySlug' => ['nullable', 'string', 'max:100'],
        ]);

        $identifier = trim((string) $data['identifier']);
        $compact = preg_replace('/\s+/', '', $identifier) ?? $identifier;
        $throttleKey = 'login:'.sha1(strtolower($identifier).'|'.$request->ip());
        $maxAttempts = (int) config('auth.login_max_attempts', 5);
        $decaySeconds = (int) config('auth.login_decay_seconds', 60);

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            $this->audit($request, 'auth.login_throttled', 'auth', 'Login throttled for identifier '.$identifier);

            return response()->json([
                'message' => 'too_many_attempts',
                'retry_after' => RateLimiter::availableIn($throttleKey),
            ], 429)->header('Retry-After', (string) RateLimiter::availableIn($throttleKey));
        }

        // Super admin login (credentials configurable from dashboard settings or CLI).
        $account = self::superAdminAccount();
        $superAdminUsername = $account['username'];
        $superAdminEmail = $account['email'];
        $isSuperAdminIdentifier = hash_equals($superAdminUsername, $identifier)
            || hash_equals(strtolower($superAdminEmail), strtolower($identifier))
            || hash_equals(strtolower(self::SUPERADMIN_DEFAULT_EMAIL), strtolower($identifier));

        if ($isSuperAdminIdentifier && self::verifySuperAdminPassword((string) $data['password'], $account)) {
            $user = User::query()->where('role', 'super_admin')->first();
            if (! $user) {
                $user = User::create([
                    'id' => 'usr_superadmin',
                    'name' => $account['name'],
                    'username' => $superAdminUsername,
                    'email' => $superAdminEmail,
                    'password' => $account['password_hash'] ?: Hash::make((string) $data['password']),
                    'role' => 'super_admin',
                    'status' => 'active',
                ]);
            }

            $user->forceFill([
                'name' => $account['name'],
                'username' => $superAdminUsername,
                'email' => $superAdminEmail,
                'status' => 'active',
                'last_login_at' => now(),
            ])->save();

            $token = $this->issueStaffToken($user);
            RateLimiter::clear($throttleKey);
            $this->audit($request, 'auth.login_succeeded', 'user:'.$user->id, 'Super admin signed in');

            return response()->json([
                'token' => $token,
                'user' => $user->fresh()->toApiArray(),
            ]);
        }

        $query = User::query()->where(function ($query) use ($identifier, $compact) {
            $query->where('email', $identifier)
                ->orWhere('username', $identifier)
                ->orWhere('phone', $identifier)
                ->orWhere('phone', $compact);
        });

        if (! empty($data['companySlug'])) {
            $companyId = Company::where('slug', $data['companySlug'])->value('id');
            if ($companyId) {
                $query->where('company_id', $companyId);
            }
        }

        $user = $query->first();

        if (! $user || ! Hash::check($data['password'], $user->password) || ($user->role ?? '') === 'super_admin') {
            RateLimiter::hit($throttleKey, $decaySeconds);
            $this->audit($request, 'auth.login_failed', 'auth', 'Failed login for identifier '.$identifier);

            throw ValidationException::withMessages([
                'identifier' => ['invalid_credentials'],
            ])->status(401);
        }

        if ($user->status === 'locked') {
            return response()->json(['message' => 'account_locked'], 403);
        }

        if ($user->status === 'inactive') {
            return response()->json(['message' => 'account_inactive'], 403);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $token = $this->issueStaffToken($user);
        RateLimiter::clear($throttleKey);
        $this->audit($request, 'auth.login_succeeded', 'user:'.$user->id, 'Staff signed in');

        return response()->json([
            'token' => $token,
            'user' => $user->fresh()->toApiArray(),
        ]);
    }

    public function demoRole(Request $request): JsonResponse
    {
        if (! config('auth.demo_role_enabled')) {
            return response()->json(['message' => 'demo_role_unavailable'], 404);
        }

        $data = $request->validate([
            'role' => ['required', 'string', 'max:100', Rule::exists('roles', 'key'), Rule::notIn(['super_admin'])],
        ]);

        $user = User::where('role', $data['role'])->where('status', 'active')->first();

        if (! $user) {
            return response()->json(['message' => 'demo_role_unavailable'], 404);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $token = $this->issueStaffToken($user);
        $this->audit($request, 'auth.demo_role_issued', 'user:'.$user->id, 'Demo role token issued for '.$data['role']);

        return response()->json([
            'token' => $token,
            'user' => $user->fresh()->toApiArray(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($request->user()->toApiArray());
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $user?->currentAccessToken()?->delete();
        $this->audit($request, 'auth.logout', $user ? 'user:'.$user->id : 'auth', 'Signed out');

        return response()->json(['message' => 'logged_out']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['identifier' => ['required', 'string', 'max:255']]);

        return response()->json(['message' => 'reset_link_sent']);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:30']]);

        return response()->json(['message' => 'otp_sent']);
    }

    private function issueStaffToken(User $user): string
    {
        $tokenName = sprintf('spa:%s:%s:%s', $user->role ?? 'user', $user->id, now()->format('YmdHis').Str::lower(Str::random(6)));
        $expiration = (int) config('sanctum.expiration', 10080);

        return $user->createToken($tokenName, [$user->role ?? 'user'], now()->addMinutes($expiration))->plainTextToken;
    }

    private function audit(Request $request, string $action, string $resource, string $details): void
    {
        try {
            AuditLog::create([
                'id' => (string) Str::uuid(),
                'company_id' => $request->user()?->company_id ?? 'comp_yeha',
                'actor_name' => $request->user()?->name ?? 'Anonymous',
                'actor_role' => $request->user()?->role ?? 'guest',
                'action' => $action,
                'resource' => $resource,
                'details' => $details,
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            // Authentication must not fail if the audit sink is unavailable.
        }
    }
}
