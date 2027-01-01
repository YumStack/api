<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class SetSuperAdminPassword extends Command
{
    protected $signature = 'yeha:superadmin-password {--password= : Password (hidden prompt used when omitted)}';
    protected $description = 'Set the super admin password hash in system settings without printing the secret';

    public function handle(): int
    {
        $password = (string) ($this->option('password') !== '' ? $this->option('password') : $this->secret('New super admin password (min 8 characters)'));
        if (strlen($password) < 8) {
            $this->error('Password must be at least 8 characters.');

            return self::FAILURE;
        }

        $hash = Hash::make($password);
        $saved = SystemSetting::getValue('superadmin_account', []);
        if (! is_array($saved)) {
            $saved = [];
        }
        $saved['password_hash'] = $hash;
        $saved['username'] = (string) ($saved['username'] ?? 'Yeha.superAdmin');
        $saved['email'] = (string) ($saved['email'] ?? 'superadmin@yeha.local');
        $saved['name'] = (string) ($saved['name'] ?? 'Super Admin');
        $saved['updatedAt'] = now()->toISOString();
        SystemSetting::setValue('superadmin_account', $saved);

        $user = User::query()->where('role', 'super_admin')->first();
        if (! $user) {
            $user = new User();
            $user->id = 'usr_superadmin';
            $user->company_id = Company::query()->value('id') ?? 'comp_yeha';
            $user->name = $saved['name'];
            $user->username = $saved['username'];
            $user->email = $saved['email'];
            $user->status = 'active';
        }
        $user->forceFill([
            'name' => $saved['name'],
            'username' => $saved['username'],
            'email' => $saved['email'],
            'status' => 'active',
            'password' => $password, // User model hashes via cast
        ])->save();

        $this->info('Super admin password hash saved. Existing staff sessions were not revoked.');
        $this->line('To revoke existing super admin tokens: php artisan tinker --execute="App\\Models\\User::where(\'role\',\'super_admin\')->first()?->tokens()->delete();"');

        return self::SUCCESS;
    }
}
