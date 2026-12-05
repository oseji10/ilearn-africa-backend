<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Creates or updates the super admin account described in .env:
 *
 *   SUPER_ADMIN_EMAIL=...
 *   SUPER_ADMIN_PASSWORD=...      (used when creating, or with --reset-password)
 *   SUPER_ADMIN_PHONE=...         (optional)
 *   SUPER_ADMIN_ROLE=super_admin  (optional, name in the roles table)
 */
class SyncSuperAdmin extends Command
{
    protected $signature = 'superadmin:sync
                            {--reset-password : Also set the password from SUPER_ADMIN_PASSWORD on an existing account}';

    protected $description = 'Create or update the super admin account from SUPER_ADMIN_* values in .env';

    public function handle(): int
    {
        $email = config('superadmin.email');
        $password = (string) config('superadmin.password', '');
        $phone = config('superadmin.phone');
        $roleName = config('superadmin.role', 'super_admin');

        if (! $email) {
            $this->error('SUPER_ADMIN_EMAIL is not set in .env. If you just added it, run: php artisan config:clear');

            return self::FAILURE;
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("SUPER_ADMIN_EMAIL \"{$email}\" is not a valid email address.");

            return self::FAILURE;
        }

        $role = DB::table('roles')->where('name', $roleName)->first();
        if (! $role) {
            $available = DB::table('roles')->pluck('name')->implode(', ');
            $this->error("Role \"{$roleName}\" was not found in the roles table. Available roles: {$available}. Set SUPER_ADMIN_ROLE to one of them.");

            return self::FAILURE;
        }

        $user = User::withTrashed()->where('email', $email)->first();

        if (! $user) {
            if (strlen($password) < 8) {
                $this->error('SUPER_ADMIN_PASSWORD must be set (at least 8 characters) to create the account.');

                return self::FAILURE;
            }

            $user = User::create([
                'email' => $email,
                'phone_number' => $phone ?: '',
                'password' => Hash::make($password),
                'role_id' => $role->id,
            ]);

            $this->info("Created super admin account: {$email}");
        } else {
            if (method_exists($user, 'trashed') && $user->trashed()) {
                $user->restore();
                $this->line('Restored the previously deleted account.');
            }

            $updates = ['role_id' => $role->id];
            if ($phone) {
                $updates['phone_number'] = $phone;
            }

            if ($this->option('reset-password')) {
                if (strlen($password) < 8) {
                    $this->error('SUPER_ADMIN_PASSWORD must be at least 8 characters to reset the password.');

                    return self::FAILURE;
                }
                $updates['password'] = Hash::make($password);
            }

            $user->update($updates);

            $this->info("Updated existing account {$email} to role \"{$roleName}\"" . ($this->option('reset-password') ? ' and reset its password.' : '.'));
        }

        // Keep the spatie role assignment in step as well (used elsewhere in the app).
        try {
            if (method_exists($user, 'syncRoles')) {
                $user->syncRoles([$roleName]);
            }
        } catch (\Throwable $e) {
            $this->warn('Could not sync the spatie role (' . $e->getMessage() . '). The role_id was still set.');
        }

        $this->line('This account can log in and take any exam as a test candidate.');
        $this->comment('Tip: once the account exists you can remove SUPER_ADMIN_PASSWORD from .env.');

        return self::SUCCESS;
    }
}
