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
        DB::table('users')->updateOrInsert(
            ['id' => 'usr_superadmin'],
            [
                'company_id' => 'comp_yeha',
                'name' => 'Super Admin',
                'username' => 'Yeha.superAdmin',
                'email' => 'superadmin@yeha.local',
                'phone' => null,
                'role' => 'super_admin',
                'avatar_url' => null,
                'status' => 'active',
                'last_login_at' => null,
                'email_verified_at' => now(),
                'password' => Hash::make((string) env('SUPERADMIN_BOOTSTRAP_PASSWORD', Str::random(64))),
                'created_at' => now(),
                'updated_at' => now(),
            ]
        );
    }
}
