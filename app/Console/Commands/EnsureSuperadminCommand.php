<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/**
 * Create or repair the superadmin login without touching any business data.
 *
 * Login requires a user whose username matches, whose password_hash verifies
 * the given password, and whose status is exactly 'Active' (case-sensitive) —
 * soft-deleted users can never authenticate. This command reports the user's
 * state and applies only the repairs that are explicitly requested.
 *
 *   php artisan mudaraba:ensure-superadmin                 # report + create if missing
 *   php artisan mudaraba:ensure-superadmin --activate      # also fix status → Active
 *   php artisan mudaraba:ensure-superadmin --password=...  # also reset the password
 *   php artisan mudaraba:ensure-superadmin --dry-run       # report only, change nothing
 */
class EnsureSuperadminCommand extends Command
{
    protected $signature = 'mudaraba:ensure-superadmin
        {--username=E0001 : The username to inspect/create}
        {--password= : Reset this user\'s password to the given value}
        {--activate : Set the user\'s status to Active (login checks it case-sensitively)}
        {--restore : Restore the user if it was soft-deleted}
        {--dry-run : Report what would happen without changing anything}';

    protected $description = 'Create or repair the superadmin login (never touches investor/sector/business data)';

    public function handle(): int
    {
        $username = (string) $this->option('username');
        $dryRun = (bool) $this->option('dry-run');
        $newPassword = $this->option('password');

        if ($newPassword !== null && strlen((string) $newPassword) < 8) {
            $this->error('The password must be at least 8 characters (matches the login validation).');

            return self::FAILURE;
        }

        // Soft-deleted users can never log in — surface them distinctly.
        $user = User::withTrashed()->where('username', $username)->first();

        if ($user === null) {
            $this->warn("No user '{$username}' exists.");
            $this->line('The users table was probably wiped (e.g. by migrate:fresh). A superadmin will be created.');

            if ($dryRun) {
                $this->comment('Dry run — nothing written. Run without --dry-run to create the user.');

                return self::SUCCESS;
            }

            $this->createSuperadmin($username, (string) ($newPassword ?? 'Mudaraba@2026'));

            return self::SUCCESS;
        }

        if ($user->trashed()) {
            $this->warn("User '{$username}' is SOFT-DELETED (deleted_at {$user->deleted_at}) — it can never log in.");

            if (! (bool) $this->option('restore')) {
                $this->comment('Run again with --restore to bring it back (nothing is deleted).');

                return self::SUCCESS;
            }

            if ($dryRun) {
                $this->comment('Dry run — would restore the soft-deleted user.');

                return self::SUCCESS;
            }

            $user->restore();
            $this->info("Restored '{$username}'.");
        }

        // ── Report the user's login-relevant state ───────────────────────
        $this->line("Username   : {$user->username}");
        $this->line('Status     : '.$user->status.($user->status === 'Active' ? '' : '  ← must be exactly "Active" to log in'));
        $this->line('Role       : '.$user->role);
        $this->line('Soft-deleted: '.($user->trashed() ? 'YES' : 'no'));

        $changes = [];

        // Status repair (explicit only)
        if ((bool) $this->option('activate') && $user->status !== 'Active') {
            $changes['status'] = 'Active';
            $this->warn('Status is not "Active" — login rejects any other value case-sensitively.');
        }

        // Password repair (explicit only)
        if ($newPassword !== null) {
            $changes['password_hash'] = Hash::make((string) $newPassword);
            $this->line('Password   : will be reset to the value given via --password');
        } else {
            $this->line('Password   : (hash only — cannot be checked here; if unsure, reset with --password=YOURPASSWORD)');
        }

        if ($changes === []) {
            if ($user->status === 'Active' && ! $user->trashed()) {
                $this->info('Nothing to repair. If login still fails, the password is wrong — reset it:');
                $this->line('  php artisan mudaraba:ensure-superadmin --password=NewPassword123');
            }

            return self::SUCCESS;
        }

        if ($dryRun) {
            $this->comment('Dry run — nothing written. Run without --dry-run to apply: '.implode(', ', array_keys($changes)));

            return self::SUCCESS;
        }

        $user->update($changes);
        $this->info("Updated '{$username}'.");

        return self::SUCCESS;
    }

    /**
     * Create the superadmin (mirrors UserSeeder — also works on an empty DB).
     */
    private function createSuperadmin(string $username, string $password): void
    {
        $employee = Employee::firstOrCreate(
            ['name' => 'Mohammad'],
            [
                'designation' => 'Senior IT Executive',
                'phone_number' => '8801911599014',
                'status' => 'Active',
                'created_date' => now(),
            ],
        );

        $user = User::create([
            'username' => $username,
            'employee_id' => $employee->id,
            'email' => 'admin@mudaraba.test',
            'password_hash' => Hash::make($password),
            'role' => 'superadmin',
            'status' => 'Active',
        ]);

        $this->info("Created superadmin '{$username}' ({$user->email}) with the password given above / default.");
        $this->line('If you used the default, log in with that password — and change it after first login.');
    }
}
