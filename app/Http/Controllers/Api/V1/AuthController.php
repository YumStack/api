<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public const SUPERADMIN_DEFAULT_USERNAME = 'Yeha.superAdmin';
    public const SUPERADMIN_DEFAULT_PASSWORD = 'yasu0909nuru';
    public const SUPERADMIN_DEFAULT_EMAIL = 'superadmin@yeha.local';
    public const SUPERADMIN_DEFAULT_NAME = 'Super Admin';

    public static function superAdminAccount(): array
    {
        $saved = SystemSetting::getValue('superadmin_account', []);
        if (!is_array($saved)) $saved = [];

        return [
            'name' => (string) ($saved['name'] ?? self::SUPERADMIN_DEFAULT_NAME),
            'username' => (string) ($saved['username'] ?? self::SUPERADMIN_DEFAULT_USERNAME),
            'email' => (string) ($saved['email'] ?? self::SUPERADMIN_DEFAULT_EMAIL),
            'password_hash' => isset($saved['password_hash']) && is_string($saved['password_hash']) ? $saved['password_hash'] : null,
            'has_custom_password' => !empty($saved['password_hash']),
            'has_custom_username' => !empty($saved['username']) && $saved['username'] !== self::SUPERADMIN_DEFAULT_USERNAME,
        ];
    }

    public static function verifySuperAdminPassword(string $plain, array $account): bool
    {
        if (!empty($account['password_hash'])) {
            return Hash::check($plain, $account['password_hash']);
        }
        // Legacy default (no saved override yet).
        return hash_equals(self::SUPERADMIN_DEFAULT_PASSWORD, $plain);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => ['required', 'string'],
            'password' => ['required', 'string'],
            'rememberMe' => ['sometimes', 'boolean'],
            'companySlug' => ['nullable', 'string'],
        ]);

        $identifier = trim((string) $data['identifier']);
        $compact = preg_replace('/\s+/', '', $identifier);

        // Super admin login (credentials configurable from dashboard settings).
        $account = self::superAdminAccount();
        $superAdminUsername = $account['username'];
        $superAdminEmail = $account['email'];
        $isSuperAdminIdentifier = hash_equals($superAdminUsername, $identifier)
            || hash_equals(strtolower($superAdminEmail), strtolower($identifier))
            || hash_equals(strtolower(self::SUPERADMIN_DEFAULT_EMAIL), strtolower($identifier));
        if ($isSuperAdminIdentifier && self::verifySuperAdminPassword((string) $data['password'], $account)) {
            $user = User::query()->where('role', 'super_admin')->first();
            $payload = [
                'name' => $account['name'],
                'username' => $superAdminUsername,
                'email' => $superAdminEmail,
                'role' => 'super_admin',
                'status' => 'active',
            ];
            if (! $user) {
                $user = User::create(array_merge($payload, [
                    'id' => 'usr_superadmin',
                    'company_id' => Company::query()->value('id') ?? 'comp_yeha',
                    'password' => (string) $data['password'],
                ]));
            } else {
                $user->forceFill($payload)->save();
                // Keep DB password in sync with the credential that was just validated.
                $user->forceFill(['password' => (string) $data['password']])->save();
            }

            $user->forceFill(['last_login_at' => now()])->save();
            $tokenName = sprintf('spa:%s:%s:%s', $user->role ?? 'user', $user->id, now()->format('YmdHis') . Str::lower(Str::random(6)));
            $token = $user->createToken($tokenName, [$user->role ?? 'user'])->plainTextToken;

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

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'identifier' => ['invalid_credentials'],
            ])->status(401);
        }

        if (($user->role ?? '') === 'super_admin') {
            // Super admin must authenticate via fixed super admin credentials.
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

        // Unique token per login session/user so different users/roles do not share tokens.
        $tokenName = sprintf('spa:%s:%s:%s', $user->role ?? 'user', $user->id, now()->format('YmdHis') . Str::lower(Str::random(6)));
        $token = $user->createToken($tokenName, [$user->role ?? 'user'])->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->fresh()->toApiArray(),
        ]);
    }

    public function demoRole(Request $request): JsonResponse
    {
        $data = $request->validate([
            'role' => ['required', 'string'],
        ]);

        if (($data['role'] ?? '') === 'super_admin') {
            return response()->json(['message' => 'demo_role_unavailable'], 404);
        }

        $user = User::where('role', $data['role'])->where('status', 'active')->first();

        if (! $user) {
            return response()->json(['message' => 'demo_role_unavailable'], 404);
        }

        $user->forceFill(['last_login_at' => now()])->save();

        // Unique token per login session/user so different users/roles do not share tokens.
        $tokenName = sprintf('spa:%s:%s:%s', $user->role ?? 'user', $user->id, now()->format('YmdHis') . Str::lower(Str::random(6)));
        $token = $user->createToken($tokenName, [$user->role ?? 'user'])->plainTextToken;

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
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['message' => 'logged_out']);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $request->validate(['identifier' => ['required', 'string']]);

        return response()->json(['message' => 'reset_link_sent']);
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $request->validate(['phone' => ['required', 'string']]);

        return response()->json(['message' => 'otp_sent']);
    }
}
