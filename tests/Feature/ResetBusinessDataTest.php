<?php

use App\Models\Investor;
use App\Models\User;
use Database\Seeders\CleanStartSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every table the reset must EMPTY. Keep in sync with the
 * CLEARED_TABLES constant on ResetBusinessDataCommand — if the command
 * grows a new table, this list grows with it. The legacy advance-profit
 * tables are dropped by migration 2026_08_30_150836 and are filtered out
 * exactly like the command does.
 */
function resetClearedTables(): array
{
    return array_values(array_filter([
        'profit_adjustments',
        'advance_profit_adjustments',
        'advance_profit_adjustments_type_a',
        'advance_profit_adjustments_type_b',
        'investor_profit_monthly_due', 'investor_profit_due_ledger',
        'investor_monthly_due', 'investor_due_ledger',
        'investor_monthly_profit_details',
        'sector_profit_monthly_due', 'sector_profit_due_ledger',
        'sector_monthly_due', 'sector_due_ledger',
        'director_monthly_due', 'director_due_ledger',
        'monthly_profit_summary', 'monthly_sector_profit',
        'sector_investments', 'investment_transactions', 'director_transactions',
        'audit_logs', 'investors', 'sectors', 'directors',
    ], fn (string $t) => Schema::hasTable($t)));
}

/**
 * Populate business rows the CleanStartSeeder does not create, so the
 * reset is proven against transactions / profit data, not just the
 * seeder's empty-ledger baseline.
 */
function seedBusinessNoise(): void
{
    $investor = Investor::query()->first();
    $sector = DB::table('sectors')->first();
    $director = DB::table('directors')->first();

    DB::table('investment_transactions')->insert([
        'investor_id' => $investor->id, 'amount' => 500000, 'type' => 'add',
        'transaction_month' => '2026-07-01', 'transaction_date' => '2026-07-05',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('sector_investments')->insert([
        'sector_id' => $sector->id, 'amount' => 300000, 'type' => 'add',
        'transaction_date' => '2026-07-06', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('director_transactions')->insert([
        'director_id' => $director->id, 'amount' => 50000, 'type' => 'withdraw',
        'transaction_month' => '2026-07-01', 'transaction_date' => '2026-07-10',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('monthly_sector_profit')->insert([
        'sector_id' => $sector->id, 'profit_month' => '2026-07-01', 'actual_profit' => 40000,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('investor_monthly_profit_details')->insert([
        'investor_id' => $investor->id, 'profit_month' => '2026-07-01', 'actual_profit_due' => 1234.50,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('monthly_profit_summary')->insert([
        'profit_month' => '2026-07-01', 'status' => 'open',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('profit_adjustments')->insert([
        'type' => 'direct', 'target_type' => 'investor', 'investor_id' => $investor->id,
        'amount' => 100, 'transaction_date' => '2026-07-15', 'profit_month' => '2026-07-01',
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('wipes every business table but keeps the login system intact', function () {
    $this->seed(CleanStartSeeder::class);
    seedBusinessNoise();

    // The login system before the reset — must be identical after.
    $usersBefore = DB::table('users')->orderBy('id')->get();
    $employeesBefore = DB::table('employees')->orderBy('id')->get(['id', 'name', 'designation']);
    expect($usersBefore)->not->toBeEmpty()
        ->and(DB::table('investors')->count())->toBeGreaterThan(0)
        ->and(DB::table('investment_transactions')->count())->toBe(1);

    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();

    // Every business table is empty — audit_logs holds exactly the one
    // fresh entry recording this reset.
    foreach (resetClearedTables() as $table) {
        $expected = $table === 'audit_logs' ? 1 : 0;
        expect(DB::table($table)->count())->toBe($expected, "expected {$table} to have {$expected} rows");
    }

    // The login system survived, byte for byte.
    $usersAfter = DB::table('users')->orderBy('id')->get();
    expect($usersAfter->pluck('id')->all())->toBe($usersBefore->pluck('id')->all())
        ->and($usersAfter->pluck('username')->all())->toBe($usersBefore->pluck('username')->all())
        ->and($usersAfter->pluck('password_hash')->all())->toBe($usersBefore->pluck('password_hash')->all())
        ->and($usersAfter->pluck('role')->all())->toBe($usersBefore->pluck('role')->all())
        ->and(DB::table('employees')->orderBy('id')->get(['id', 'name', 'designation'])->map(fn ($e) => (array) $e)->all())
        ->toBe($employeesBefore->map(fn ($e) => (array) $e)->all())
        ->and(DB::table('menus')->count())->toBeGreaterThan(0)
        ->and(DB::table('user_permissions')->count())->toBeGreaterThan(0);

    // The reset itself is the single fresh audit entry.
    expect(DB::table('audit_logs')->count())->toBe(1)
        ->and(DB::table('audit_logs')->first()->action)->toBe('reset_business_data')
        ->and(DB::table('audit_logs')->first()->entity_type)->toBe('system');
});

it('logs in with the pre-reset credentials afterwards', function () {
    $this->seed(CleanStartSeeder::class);

    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();

    $this->post(route('login'), [
        'username' => 'E0001',
        'password' => 'Mudaraba@2026',
    ])->assertRedirect();

    expect(auth()->check())->toBeTrue()
        ->and(auth()->user()->role)->toBe('superadmin');
});

it('starts IDs back at 1 and investor codes at i01 after the reset', function () {
    $this->seed(CleanStartSeeder::class);
    expect(DB::table('investors')->count())->toBeGreaterThan(150);

    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();

    $fresh = Investor::create([
        'name' => 'First New Investor', 'deed_ratio' => '100', 'status' => 'active',
    ]);

    expect($fresh->id)->toBe(1)
        ->and($fresh->investor_code)->toBe('i01');
});

it('refuses to run without confirming and changes nothing', function () {
    $this->seed(CleanStartSeeder::class);
    $investorsBefore = DB::table('investors')->count();

    $this->artisan('mudaraba:reset-business-data')
        ->expectsConfirmation('Type yes to continue', 'no')
        ->assertFailed();

    expect(DB::table('investors')->count())->toBe($investorsBefore)
        ->and(DB::table('users')->count())->toBe(1);
});

it('is safe to run twice', function () {
    $this->seed(CleanStartSeeder::class);

    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();
    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();

    foreach (resetClearedTables() as $table) {
        $expected = $table === 'audit_logs' ? 1 : 0;
        expect(DB::table($table)->count())->toBe($expected, "expected {$table} to have {$expected} rows");
    }
    // Each run truncates the audit trail, so only the latest reset entry
    // remains — but it is there, and the users are still intact.
    expect(DB::table('users')->count())->toBe(1)
        ->and(DB::table('audit_logs')->count())->toBe(1);
});

it('keeps the users table untouched when users were created outside the seeder', function () {
    $this->seed(CleanStartSeeder::class);

    // A staff account created through the app, not the seeder.
    $extra = User::create([
        'username' => 'E0042',
        'email' => 'e0042@mudaraba.test',
        'password_hash' => bcrypt('Another@2026'),
        'role' => 'employee',
        'status' => 'Active',
    ]);

    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();

    expect(DB::table('users')->where('username', 'E0042')->exists())->toBeTrue()
        ->and(DB::table('users')->count())->toBe(2)
        // The fresh account still authenticates with its own password.
        ->and(auth()->validate(['username' => 'E0042', 'password' => 'Another@2026']))->toBeTrue()
        ->and($extra->fresh() !== null)->toBeTrue();
});
