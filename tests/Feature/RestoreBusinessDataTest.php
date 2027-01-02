<?php

use App\Console\Commands\RestoreBusinessDataCommand;
use App\Models\Investor;
use App\Models\User;
use Database\Seeders\CleanStartSeeder;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The January 2026 reference data the restore must reproduce — sourced
 * from the same JSON the command reads, so the assertions can never drift
 * from the data file.
 */
function januaryReference(): array
{
    return json_decode(
        file_get_contents(database_path('seeders/january_2026_data.json')), true
    );
}

it('restores all January 2026 business data after a reset, keeping every login intact', function () {
    $this->seed(CleanStartSeeder::class);

    // The incident being recovered from: business data wiped, logins kept.
    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();
    $usersBefore = DB::table('users')->orderBy('id')->get();

    $this->artisan('mudaraba:restore-business-data', ['--january' => true])
        ->assertSuccessful();

    $data = januaryReference();

    // Master records + ledgers back, with the Excel totals.
    expect(DB::table('investors')->count())->toBe(count($data['investors']))
        ->and(DB::table('sectors')->count())->toBe(count($data['sectors']))
        ->and(DB::table('directors')->count())->toBe(1)
        ->and((int) DB::table('investor_due_ledger')->sum('due'))->toBe((int) array_sum(array_column($data['investors'], 'inv')))
        ->and((int) DB::table('sector_due_ledger')->sum('due'))->toBe((int) array_sum(array_column($data['sectors'], 'inv')));

    // Opening balances are transaction-backed (the engine reads transactions).
    $depositors = count(array_filter(array_column($data['investors'], 'inv')));
    expect(DB::table('investment_transactions')->count())->toBe($depositors)
        ->and((int) DB::table('investment_transactions')->sum('amount'))->toBe(137022000)
        ->and(DB::table('sector_investments')->count())->toBe(count($data['sectors']))
        ->and((int) DB::table('sector_investments')->sum('amount'))->toBe((int) array_sum(array_column($data['sectors'], 'inv')));

    // January 2026 profit inputs: finalized, with the sheet's figures.
    $january = DB::table('monthly_sector_profit')->get();
    expect($january->count())->toBe(count($data['sectors']))
        ->and($january->where('profit_month', '2026-01-01')->count())->toBe(count($data['sectors']))
        ->and($january->where('status', 'finalized')->count())->toBe(count($data['sectors']))
        ->and((int) $january->sum('actual_profit'))->toBe((int) array_sum(array_column($data['sectors'], 'actual')))
        ->and((int) $january->sum('estimated_profit'))->toBe((int) array_sum(array_column($data['sectors'], 'estimated')));

    // Every investor got the i-format code sequence back.
    expect(Investor::orderBy('id')->pluck('investor_code')->first())->toBe('i01')
        ->and(Investor::count())->toBe(158);

    // The login system is byte-for-byte untouched — the E0001 fix must
    // never affect existing users.
    $usersAfter = DB::table('users')->orderBy('id')->get();
    expect($usersAfter->pluck('password_hash')->all())->toBe($usersBefore->pluck('password_hash')->all())
        ->and($usersAfter->pluck('username')->all())->toBe($usersBefore->pluck('username')->all())
        ->and(DB::table('menus')->count())->toBeGreaterThan(0)
        ->and(DB::table('user_permissions')->count())->toBeGreaterThan(0);

    // The restore is audited.
    expect(DB::table('audit_logs')->where('action', 'restore_business_data')->count())->toBe(1);
});

it('logs in with E0001 after restoring', function () {
    $this->seed(CleanStartSeeder::class);
    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])->assertSuccessful();
    $this->artisan('mudaraba:restore-business-data', ['--january' => true])->assertSuccessful();

    $this->post(route('login'), [
        'username' => 'E0001',
        'password' => 'Mudaraba@2026',
    ])->assertRedirect();

    expect(auth()->check())->toBeTrue()
        ->and(auth()->user()->role)->toBe('superadmin');
});

it('recreates the E0001 superadmin when the users table was wiped (migrate:fresh scenario)', function () {
    $this->seed(CleanStartSeeder::class);
    // Business side wiped by the reset, then the login system was wiped too.
    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])->assertSuccessful();
    DB::table('user_permissions')->delete();
    DB::table('users')->delete();
    DB::table('employees')->delete();
    DB::table('menus')->delete();

    $this->artisan('mudaraba:restore-business-data', ['--january' => true])
        ->assertSuccessful();

    // The default superadmin exists and actually logs in — the E0001 fix.
    $this->post(route('login'), [
        'username' => 'E0001',
        'password' => 'Mudaraba@2026',
    ])->assertRedirect();
    expect(auth()->check())->toBeTrue()->and(auth()->user()->role)->toBe('superadmin');

    // Menus + permissions were re-created for the sidebar.
    expect(DB::table('menus')->count())->toBeGreaterThan(0)
        ->and(DB::table('user_permissions')->count())->toBeGreaterThan(0)
        ->and(Investor::count())->toBe(158);

    // The sidebar menu tree is fully back for the superadmin — the
    // "sidebar only shows Dashboard" symptom after a wipe.
    $user = User::where('username', 'E0001')->firstOrFail();
    $tree = $user->permittedMenuTree();
    expect($tree)->not->toBeEmpty();
    $groups = collect($tree)->pluck('name')->all();
    expect($groups)->toContain('Investors', 'Sectors', 'Investment', 'Profit', 'Reports')
        ->and(collect($tree)->flatMap(fn ($g) => $g['children'] ?? [])->pluck('name'))->toContain('All Investors', 'All Sectors');
});

it('refuses to restore over non-empty business tables without --force', function () {
    $this->seed(CleanStartSeeder::class); // 158 investors — business tables not empty

    $this->artisan('mudaraba:restore-business-data', ['--january' => true])
        ->assertFailed();

    // Nothing was written: still zero opening transactions / profit rows.
    expect(DB::table('investment_transactions')->count())->toBe(0)
        ->and(DB::table('monthly_sector_profit')->count())->toBe(0);
});

it('fills only the missing pieces with --force — existing rows are never duplicated or overwritten', function () {
    $this->seed(CleanStartSeeder::class); // investors + ledgers already exist (due 0)

    $this->artisan('mudaraba:restore-business-data', ['--january' => true, '--force' => true])
        ->assertSuccessful();

    $data = januaryReference();
    expect(DB::table('investors')->count())->toBe(count($data['investors'])) // not 316
        ->and(DB::table('investment_transactions')->count())->toBe(count(array_filter(array_column($data['investors'], 'inv'))))
        ->and(DB::table('monthly_sector_profit')->count())->toBe(count($data['sectors']))
        ->and(DB::table('sector_investments')->count())->toBe(count($data['sectors']));
});

it('dry-run reports without writing anything', function () {
    $this->artisan('mudaraba:restore-business-data', ['--january' => true, '--dry-run' => true])
        ->assertSuccessful();

    expect(DB::table('investors')->count())->toBe(0)
        ->and(DB::table('sectors')->count())->toBe(0)
        ->and(DB::table('users')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe(0);
});

it('requires exactly one source (a dump path or --january)', function () {
    $this->artisan('mudaraba:restore-business-data')->assertFailed();
    $this->artisan('mudaraba:restore-business-data', ['dump' => 'x.dump', '--january' => true])->assertFailed();
});

it('rejects a dump on non-PostgreSQL connections with a pointer to --january', function () {
    $this->artisan('mudaraba:restore-business-data', ['dump' => 'some.dump'])
        ->assertFailed();
});

/**
 * The dump-restore copy mechanics (used against a scratch database on
 * PostgreSQL in production) exercised here against a second SQLite
 * connection, so the risky logic — id preservation, no-overwrite, user-ref
 * sanitation, missing-user recovery — is driver-tested too.
 */
it('copies rows from a scratch connection preserving ids, skipping existing rows and sanitizing user refs', function () {
    // A scratch "backup" database: same schema, filled with users + business data.
    config(['database.connections.restore_scratch' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
    ]]);
    Artisan::call('migrate', ['--database' => 'restore_scratch', '--force' => true]);

    $scratchUser = DB::connection('restore_scratch')->table('users')->insertGetId([
        'username' => 'backup-admin', 'email' => 'backup@mudaraba.test',
        'password_hash' => bcrypt('OldPasswordFromBackup'),
        'role' => 'superadmin', 'status' => 'Active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('restore_scratch')->table('menus')->insert([
        'name' => 'Dashboard', 'is_parent' => false, 'route' => 'dashboard',
        'icon' => 'LayoutDashboard', 'sort_order' => 1, 'parent_id' => null,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $scratchInvestorIds = [];
    foreach ([['Afzal B', 4700000], ['Topu', 600000]] as $index => [$name, $amount]) {
        $scratchInvestorIds[] = DB::connection('restore_scratch')->table('investors')->insertGetId([
            'name' => $name, 'investor_code' => 'i'.($index + 1), 'deed_ratio' => 100, 'status' => 'active',
            'start_profit_month' => '2025-01-01', 'end_profit_month' => '2030-12-31',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::connection('restore_scratch')->table('investor_due_ledger')->insert([
            'investor_id' => $scratchInvestorIds[count($scratchInvestorIds) - 1], 'due' => $amount,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // created_by points at the backup's admin user (id absent live → must be nulled).
        DB::connection('restore_scratch')->table('investment_transactions')->insert([
            'investor_id' => $scratchInvestorIds[count($scratchInvestorIds) - 1], 'amount' => $amount,
            'type' => 'add', 'transaction_month' => '2026-01-01', 'transaction_date' => '2026-01-01',
            'remarks' => 'opening', 'created_by' => $scratchUser,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // The live database already holds one investor with id 1 — that row
    // must never be overwritten.
    DB::table('investors')->insert([
        'name' => 'Live Investor', 'investor_code' => 'i01', 'deed_ratio' => 100, 'status' => 'active',
        'start_profit_month' => '2025-01-01', 'end_profit_month' => '2030-12-31',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    expect(Schema::hasTable('investor_due_ledger'))->toBeTrue();

    $command = app(RestoreBusinessDataCommand::class);
    $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
    $method = new ReflectionMethod($command, 'copyRows');

    // Live users table is empty → the backup's created_by refs must be nulled.
    $liveUserIds = DB::table('users')->pluck('id')->flip();
    $copied = $method->invoke($command, 'investors', $liveUserIds);
    expect($copied)->toBe(1); // id 1 exists in live → only the second row copied
    expect(DB::table('investors')->count())->toBe(2)
        ->and(DB::table('investors')->where('id', 1)->value('name'))->toBe('Live Investor');

    $restoredRow = DB::table('investors')->where('id', $scratchInvestorIds[1])->first();
    expect($restoredRow->name)->toBe('Topu');

    // Transactions carry the backup's created_by — sanitized when the user is absent live.
    $copiedTransactions = $method->invoke($command, 'investment_transactions', $liveUserIds);
    expect($copiedTransactions)->toBe(2)
        ->and(DB::table('investment_transactions')->whereNull('created_by')->count())->toBe(2);

    $copiedLedger = $method->invoke($command, 'investor_due_ledger', $liveUserIds);
    expect($copiedLedger)->toBe(2)
        ->and((int) DB::table('investor_due_ledger')->sum('due'))->toBe(4700000 + 600000);
});

it('restores missing users from a scratch connection with their original password hashes', function () {
    config(['database.connections.restore_scratch' => [
        'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
    ]]);
    Artisan::call('migrate', ['--database' => 'restore_scratch', '--force' => true]);

    $hash = bcrypt('PasswordFromTheBackup');
    DB::connection('restore_scratch')->table('employees')->insert([
        'id' => 1, 'name' => 'Mohammad', 'designation' => 'Senior IT Executive',
        'phone_number' => '8801911599014', 'status' => 'Active',
        'created_date' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('restore_scratch')->table('users')->insert([
        'id' => 7, 'username' => 'E0001', 'employee_id' => 1, 'email' => 'admin@mudaraba.test',
        'password_hash' => $hash, 'role' => 'superadmin', 'status' => 'Active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::connection('restore_scratch')->table('users')->insert([
        'id' => 8, 'username' => 'clerk', 'employee_id' => null, 'email' => 'clerk@mudaraba.test',
        'password_hash' => bcrypt('clerk-pass'), 'role' => 'user', 'status' => 'Active',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    // Live already has E0001 (id 99, different row) — must stay untouched.
    DB::table('employees')->insert([
        'id' => 50, 'name' => 'Live Employee', 'designation' => 'IT', 'status' => 'Active',
        'created_date' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $liveHash = bcrypt('LivePassword');
    DB::table('users')->insert([
        'id' => 99, 'employee_id' => 50, 'username' => 'E0001', 'email' => 'live@mudaraba.test',
        'password_hash' => $liveHash, 'role' => 'superadmin', 'status' => 'Active',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $command = app(RestoreBusinessDataCommand::class);
    $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
    $method = new ReflectionMethod($command, 'restoreMissingLoginRows');
    $restored = $method->invoke($command, DB::table('users')->pluck('id')->flip());

    // Only the clerk was missing — restored with the original hash.
    expect(DB::table('users')->count())->toBe(2)
        ->and(DB::table('users')->where('username', 'clerk')->exists())->toBeTrue()
        ->and(DB::table('users')->where('id', 8)->value('password_hash'))->toBe(DB::connection('restore_scratch')->table('users')->where('id', 8)->value('password_hash'));

    // The live E0001 row is byte-for-byte unchanged.
    expect(DB::table('users')->where('id', 99)->value('password_hash'))->toBe($liveHash)
        ->and($restored)->toBe(['employees' => 1, 'users' => 1, 'menus' => 0, 'user_permissions' => 0]);
});
