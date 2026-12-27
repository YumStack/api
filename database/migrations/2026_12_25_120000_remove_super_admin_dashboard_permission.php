<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('roles')) {
            return;
        }

        DB::table('roles')->orderBy('key')->get()->each(function ($role) {
            $permissions = json_decode($role->permissions ?? '{}', true);
            if (!is_array($permissions) || !array_key_exists('super_admin_dashboard', $permissions)) {
                return;
            }

            unset($permissions['super_admin_dashboard']);

            DB::table('roles')->where('key', $role->key)->update([
                'permissions' => json_encode($permissions),
                'updated_at' => now(),
            ]);
        });
    }

    public function down(): void
    {
        // No-op: removed module/permission is intentionally retired.
    }
};
