<?php

namespace App\Http\Middleware;

use App\Models\Role;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces role-based permissions on staff API routes. Super admin always has
 * full access; other roles are checked against the permissions stored in the
 * roles table before any controller runs.
 */
class EnsureStaffAccess
{
    /** API path prefix => permission module key in the roles table. */
    private const MODULES = [
        'admin/backups' => 'settings',
        'admin/wallet' => 'finance',
        'audit-logs' => 'audit_logs',
        'companies' => 'companies',
        'deliveries' => 'deliveries',
        'dispatch' => 'rides',
        'drivers' => 'drivers',
        'employers' => 'company_dashboard',
        'fares' => 'settings',
        'finance' => 'finance',
        'notifications' => 'notifications',
        'notification-templates' => 'notifications',
        'passengers' => 'passengers',
        'places' => 'settings',
        'rides' => 'rides',
        'roles' => 'rbac',
        'settings' => 'settings',
        'sos-alerts' => 'support',
        'support' => 'support',
        'users' => 'rbac',
        'wallet' => 'finance',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $status = strtolower((string) $user->status);
        if ($status !== '' && $status !== 'active') {
            return response()->json(['message' => 'account_inactive'], 403);
        }

        $roleKey = (string) $user->role;
        if ($roleKey === '') {
            return response()->json(['message' => 'insufficient_permissions'], 403);
        }

        if ($roleKey === 'super_admin') {
            return $next($request);
        }

        $role = Role::query()->where('key', $roleKey)->first();
        if (! $role) {
            // Before roles are seeded, recognize only the built-in role keys.
            if (Role::query()->count() === 0 && in_array($roleKey, config('auth.bootstrap_roles', []), true)) {
                return $next($request);
            }

            return response()->json(['message' => 'insufficient_permissions'], 403);
        }

        $permissions = is_array($role->permissions) ? $role->permissions : [];
        $module = $this->moduleFor($request);
        if ($module === null) {
            // Account and realtime session endpoints are available to any active staff user.
            return $next($request);
        }

        $actions = is_array($permissions[$module] ?? null) ? $permissions[$module] : [];
        $required = $this->requiredActions($request->method());

        if (array_intersect($required, $actions) !== []) {
            return $next($request);
        }

        if (in_array('manage_settings', $actions, true) && in_array($module, ['settings', 'rbac', 'audit_logs'], true)) {
            return $next($request);
        }

        return response()->json(['message' => 'insufficient_permissions'], 403);
    }

    private function moduleFor(Request $request): ?string
    {
        $path = trim((string) $request->path(), '/');
        $path = preg_replace('#^api/v\d+/#', '', $path) ?? $path;

        foreach (self::MODULES as $prefix => $module) {
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) {
                return $module;
            }
        }

        return null;
    }

    /** @return array<int, string> */
    private function requiredActions(string $method): array
    {
        return match (strtoupper($method)) {
            'GET', 'HEAD', 'OPTIONS' => ['view'],
            'POST' => ['create', 'edit'],
            'PATCH', 'PUT' => ['edit'],
            'DELETE' => ['delete'],
            default => ['manage_settings'],
        };
    }
}
