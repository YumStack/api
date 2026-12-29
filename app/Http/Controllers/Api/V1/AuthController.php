<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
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

        // Env-managed super admin login (not managed from admin user screen).
        $envUsername = trim((string) env('SUPER_ADMIN_USERNAME', ''));
        $envPassword = (string) env('SUPER_ADMIN_PASSWORD', '');
        $envEmail = trim((string) env('SUPER_ADMIN_EMAIL', 'superadmin@yeha.local'));
        $envName = trim((string) env('SUPER_ADMIN_NAME', 'Super Admin'));
        if ($envUsername !== '' && $envPassword !== '') {
            $isSuperAdminIdentifier = hash_equals($envUsername, $identifier)
                || ($envEmail !== '' && hash_equals(strtolower($envEmail), strtolower($identifier)));
            if ($isSuperAdminIdentifier && hash_equals($envPassword, (string) $data['password'])) {
                $user = User::query()->where('role', 'super_admin')->first();
                $payload = [
                    'name' => $envName !== '' ? $envName : 'Super Admin',
                    'username' => $envUsername,
                    'email' => $envEmail !== '' ? $envEmail : 'superadmin@yeha.local',
                    'role' => 'super_admin',
                    'status' => 'active',
                    'password' => $envPassword,
                ];
                if (! $user) {
                    $user = User::create(array_merge($payload, [
                        'id' => 'usr_superadmin',
                        'company_id' => Company::query()->value('id') ?? 'comp_yeha',
                    ]));
                } else {
                    $user->forceFill($payload)->save();
                }

                $user->forceFill(['last_login_at' => now()])->save();
                $tokenName = sprintf('spa:%s:%s:%s', $user->role ?? 'user', $user->id, now()->format('YmdHis') . Str::lower(Str::random(6)));
                $token = $user->createToken($tokenName, [$user->role ?? 'user'])->plainTextToken;

                return response()->json([
                    'token' => $token,
                    'user' => $user->fresh()->toApiArray(),
                ]);
            }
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
            // Super admin must authenticate via environment credentials.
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
