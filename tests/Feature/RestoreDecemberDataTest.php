<?php

use App\Models\Investor;
use Database\Seeders\CleanStartSeeder;
use Illuminate\Support\Facades\DB;

/**
 * The scripted recovery for the 2027-01-02 auto-seed wipe: business data
 * was destroyed, logins survived — mudaraba:restore-business-data --december
 * puts the December 2026 master data back from the repo's verified JSON.
 */
it('restores the December 2026 master data after a wipe, keeping every login intact', function () {
    $this->seed(CleanStartSeeder::class);
    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])
        ->assertSuccessful();
    $usersBefore = DB::table('users')->orderBy('id')->get();

    $this->artisan('mudaraba:restore-business-data', ['--december' => true])
        ->assertSuccessful();

    // Canonical figures: 163 investors, 16 sectors, 161 + 15 opening
    // transactions, BDT 165,483,500 reconciled on both sides.
    expect(Investor::count())->toBe(163)
        ->and(DB::table('sectors')->count())->toBe(16)
        ->and(DB::table('investment_transactions')->count())->toBe(161)
        ->and(DB::table('sector_investments')->count())->toBe(15)
        ->and((int) DB::table('investor_due_ledger')->sum('due'))->toBe(165483500)
        ->and((int) DB::table('sector_due_ledger')->sum('due'))->toBe(165483500)
        ->and((int) DB::table('investment_transactions')->sum('amount'))->toBe(165483500)
        ->and((int) DB::table('sector_investments')->sum('amount'))->toBe(165483500)
        // i-codes, NID names and categories came along.
        ->and(Investor::where('investor_code', 'i01')->value('name'))->toBe('Afzal B')
        ->and(Investor::where('investor_code', 'i507')->value('category'))->toBe('MuRabaha');

    // The login system is untouched; the sidebar is repaired; the restore
    // is audited.
    $usersAfter = DB::table('users')->orderBy('id')->get();
    expect($usersAfter->pluck('password_hash')->all())->toBe($usersBefore->pluck('password_hash')->all())
        ->and($usersAfter->pluck('username')->all())->toBe($usersBefore->pluck('username')->all())
        ->and(DB::table('menus')->count())->toBeGreaterThan(0)
        ->and(DB::table('user_permissions')->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_logs')->where('action', 'restore_business_data')->count())->toBe(1);
});

it('reports code collisions before writing and changes nothing on --dry-run', function () {
    $this->seed(CleanStartSeeder::class);
    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])->assertSuccessful();

    // January rows linger (i01–i158 with January names) — the December
    // import would skip those codes. The dry run must SAY so and write
    // nothing.
    $this->artisan('mudaraba:restore-business-data', ['--january' => true])->assertSuccessful();
    expect(Investor::count())->toBe(158);

    $this->artisan('mudaraba:restore-business-data', ['--december' => true, '--dry-run' => true])
        ->expectsOutputToContain('investors already present')
        ->assertSuccessful();

    expect(Investor::count())->toBe(158) // January state untouched by the dry run
        ->and(DB::table('investment_transactions')->count())->toBeGreaterThan(0)
        ->and(DB::table('audit_logs')->where('action', 'restore_business_data')->count())->toBe(1); // only January's own entry
});

it('refuses to restore over non-empty business tables without --force', function () {
    $this->seed(CleanStartSeeder::class);
    $this->artisan('mudaraba:reset-business-data', ['--force' => true, '--skip-backup' => true])->assertSuccessful();
    $this->artisan('mudaraba:restore-business-data', ['--january' => true])->assertSuccessful();

    $this->artisan('mudaraba:restore-business-data', ['--december' => true])
        ->expectsOutputToContain('Business tables are not empty')
        ->assertFailed();

    expect(Investor::count())->toBe(158); // unchanged
});
