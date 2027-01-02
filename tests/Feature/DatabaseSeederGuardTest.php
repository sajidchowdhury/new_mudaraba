<?php

use App\Models\Investor;
use App\Models\Menu;
use Database\Seeders\December2026Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The 2027-01-02 incident, in one line: a plain `db:seed` (or the Docker
 * entrypoint's auto-seed on a fresh clone with an existing volume) ran
 * CleanStartSeeder over a LIVE database and truncated users, menus,
 * permissions and every business table. These tests pin the guard that
 * makes that impossible to repeat.
 */
it('db:seed on a populated database repairs menus/logins instead of wiping', function () {
    // A live database: business data present, sidebar and logins missing
    // (the state after the incident).
    $this->seed(December2026Seeder::class);
    $investorsBefore = Investor::count();
    $codesBefore = Investor::orderBy('id')->pluck('investor_code')->implode(',');

    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

    // Business data untouched — nothing wiped, duplicated or modified.
    expect(Investor::count())->toBe($investorsBefore)
        ->and(Investor::orderBy('id')->pluck('investor_code')->implode(','))->toBe($codesBefore)
        ->and((int) DB::table('investment_transactions')->sum('amount'))->toBe(165483500)
        ->and((int) DB::table('investment_transactions')->count())->toBe(161);

    // The repair path filled in what was missing — create-only, never
    // overwriting: E0001 login, sidebar menus, permissions.
    expect(DB::table('users')->where('username', 'E0001')->exists())->toBeTrue()
        ->and(Menu::count())->toBeGreaterThan(0)
        ->and(DB::table('user_permissions')->count())->toBeGreaterThan(0);
});

it('db:seed on an empty database still performs the clean first-run install', function () {
    $this->artisan('db:seed', ['--force' => true])->assertSuccessful();

    expect(DB::table('users')->where('username', 'E0001')->exists())->toBeTrue()
        ->and(Menu::count())->toBeGreaterThan(0)
        ->and(Investor::count())->toBe(158); // January names, 0 balances — CleanStart's empty state
});

it('CleanStartSeeder refuses to wipe a populated database even when called directly', function () {
    $this->seed(December2026Seeder::class);

    $this->artisan('db:seed', ['--class' => 'CleanStartSeeder', '--force' => true])->assertSuccessful();

    // The December data survived; nothing was created or destroyed.
    expect(Investor::count())->toBe(163)
        ->and((int) DB::table('investment_transactions')->count())->toBe(161)
        ->and(DB::table('users')->where('username', 'E0001')->exists())->toBeFalse(); // wipe+recreate skipped
});
