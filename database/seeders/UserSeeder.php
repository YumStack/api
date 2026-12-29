<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $adminPassword = (string) env('ADMIN_SEED_PASSWORD', 'password');

        foreach (MockData::get('mockUsers') as $user) {
            $role = $user['role'] ?? '';
            if (!in_array($role, ['super_admin', 'company_admin'], true)) {
                continue;
            }

            $name = (string) $user['name'];
            $username = $this->makeUsername($name);

            DB::table('users')->updateOrInsert(
                ['id' => $user['id']],
                [
                    'company_id' => $user['companyId'],
                    'name' => $name,
                    'username' => $username,
                    'email' => $user['email'],
                    'phone' => $user['phone'] ?? null,
                    'role' => $role,
                    'avatar_url' => $user['avatarUrl'] ?? null,
                    'status' => $user['status'] ?? 'active',
                    'last_login_at' => MockData::ts($user['lastLoginAt'] ?? null),
                    'email_verified_at' => now(),
                    'password' => Hash::make($adminPassword),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]
            );
        }
    }

    private function makeUsername(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];
        $clean = function ($value) {
            $value = Str::ascii((string) $value);
            $value = strtolower((string) preg_replace('/[^a-z0-9]+/', '', $value));
            return trim($value);
        };
        $first = $clean($parts[0] ?? 'user') ?: 'user';
        $last = $clean($parts[count($parts) - 1] ?? $first) ?: $first;
        return ($last === '' || $last === $first) ? "Yeha-{$first}" : "Yeha-{$first}.{$last}";
    }
}
