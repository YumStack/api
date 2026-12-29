<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class UserController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query()->orderBy('name');
        $tenantId = $this->tenantId($request);
        if ($tenantId) {
            $query->where('company_id', $tenantId);
        }
        // Super admin is managed via environment config, not from the admin screen.
        $query->where('role', '!=', 'super_admin');

        return response()->json([
            'data' => $query->get()->map(fn (User $u) => $u->toApiArray()),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['required', 'string', Rule::exists('roles', 'key'), Rule::notIn(['super_admin'])],
            'password' => ['required', 'string', 'min:6'],
            'status' => ['nullable', 'in:active,suspended'],
        ]);

        $tenantId = $this->tenantId($request);
        if (!$tenantId && $request->user()) {
            $tenantId = $request->user()->company_id;
        }
        if (!$tenantId) {
            $tenantId = 'comp_yeha';
        }

        $username = $this->generateUsername($data['name']);

        $user = User::create([
            'id' => 'usr_' . Str::lower(Str::random(10)),
            'company_id' => $tenantId,
            'name' => $data['name'],
            'username' => $username,
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'status' => $data['status'] ?? 'active',
            'password' => $data['password'],
        ]);

        $this->audit($request, 'user.created', 'user:' . $user->id, "Created user {$user->name} ({$user->username})");

        return response()->json($user->toApiArray(), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $user = User::findOrFail($id);
        $tenantId = $this->tenantId($request);
        if ($tenantId && $user->company_id !== $tenantId) {
            abort(404);
        }

        if ($user->role === 'super_admin') {
            abort(403, 'Super admin is managed from environment configuration.');
        }

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'role' => ['sometimes', 'string', Rule::exists('roles', 'key'), Rule::notIn(['super_admin'])],
            'password' => ['nullable', 'string', 'min:6'],
            'status' => ['sometimes', 'in:active,suspended'],
        ]);

        if (isset($data['name'])) {
            $user->name = $data['name'];
            if (empty($user->username)) {
                $user->username = $this->generateUsername($data['name']);
            }
        }
        if (isset($data['email'])) {
            $user->email = $data['email'];
        }
        if (array_key_exists('phone', $data)) {
            $user->phone = $data['phone'];
        }
        if (isset($data['role'])) {
            $user->role = $data['role'];
        }
        if (isset($data['status'])) {
            $user->status = $data['status'];
        }
        if (!empty($data['password'])) {
            $user->password = $data['password'];
        }

        $user->save();

        $this->audit($request, 'user.updated', 'user:' . $user->id, "Updated user {$user->name} ({$user->username})");

        return response()->json($user->fresh()->toApiArray());
    }

    private function audit(Request $request, string $action, string $resource, string $details): void
    {
        try {
            $actor = $request->user();
            AuditLog::create([
                'id' => (string) Str::uuid(),
                'company_id' => $actor?->company_id,
                'actor_name' => $actor?->name ?? 'System',
                'actor_role' => $actor?->role ?? 'system',
                'action' => $action,
                'resource' => $resource,
                'details' => $details,
                'ip_address' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            // Do not block business action if audit write fails.
        }
    }

    private function generateUsername(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $first = $this->slugNamePart($parts[0] ?? 'user');
        $last = $this->slugNamePart($parts[count($parts) - 1] ?? $first);

        if ($last === '' || $last === $first) {
            $base = "Yeha-{$first}";
        } else {
            $base = "Yeha-{$first}.{$last}";
        }

        $base = trim($base, '.-');
        if ($base === '' || $base === 'Yeha-') {
            $base = 'Yeha-user';
        }

        $candidate = $base;
        $suffix = 1;
        while (User::where('username', $candidate)->exists()) {
            $candidate = $base . $suffix;
            $suffix++;
        }

        return $candidate;
    }

    private function slugNamePart(string $value): string
    {
        $value = Str::ascii($value);
        $value = strtolower($value);
        $value = preg_replace('/[^a-z0-9]+/', '', $value) ?? '';
        return trim($value);
    }
}
