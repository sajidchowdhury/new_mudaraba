<?php

use App\Models\Investor;
use App\Models\InvestorDueLedger;
use App\Models\Sector;
use App\Models\User;
use Database\Seeders\December2026Seeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The December 2026 reference figures — from the user-provided Excel lists
 * (extracted into december_2026_data.json). Single source of truth for the
 * assertions, so they can never drift from the data file.
 */
function decemberReference(): array
{
    return json_decode(
        file_get_contents(database_path('seeders/december_2026_data.json')), true
    );
}

it('imports all December 2026 investors and sectors with reconciled balances', function () {
    $this->seed(December2026Seeder::class);
    $data = decemberReference();

    // Master records — every code from the Excel, nothing more.
    expect(Investor::count())->toBe(count($data['investors']))
        ->and(Sector::count())->toBe(count($data['sectors']))
        ->and(Investor::where('investor_code', 'i01')->value('name'))->toBe('Afzal B')
        ->and(Investor::where('investor_code', 'i156')->value('name'))->toBe('Morsheda Akter Monika')
        ->and(Investor::where('investor_code', 'i507')->value('category'))->toBe('MuRabaha')
        ->and(Investor::where('investor_code', 'i501')->value('name_as_per_nid'))->toBe('Imran')
        ->and(Sector::where('sector_code', 's10')->value('name'))->toBe('China House BD')
        ->and(Sector::where('name', 'A/R')->value('sector_code'))->toBe('s16');

    // Opening balances are ledger-backed AND transaction-backed (the
    // distribution engine reads transactions — till-month basis).
    $zeroAmount = count(array_filter($data['investors'], fn ($i) => $i['amount'] == 0));
    expect((float) InvestorDueLedger::sum('due'))->toBe((float) array_sum(array_column($data['investors'], 'amount')))
        ->and((float) DB::table('investment_transactions')->sum('amount'))->toBe(165483500.0)
        ->and(DB::table('investment_transactions')->count())->toBe(count($data['investors']) - $zeroAmount)
        ->and(DB::table('investment_transactions')->where('transaction_month', '2026-12-01')->count())
        ->toBe(count($data['investors']) - $zeroAmount)
        ->and((float) DB::table('sector_due_ledger')->sum('due'))->toBe((float) array_sum(array_column($data['sectors'], 'amount')))
        ->and((float) DB::table('sector_investments')->sum('amount'))->toBe((float) array_sum(array_column($data['sectors'], 'amount')));

    // Investors and sectors reconcile to the same taka — Cash in Hand is 0.
    expect((float) InvestorDueLedger::sum('due'))->toBe((float) DB::table('sector_due_ledger')->sum('due'));

    // The M/Y director is present (scaffolding every seeder ensures).
    expect(DB::table('directors')->count())->toBeGreaterThanOrEqual(1);
});

it('is idempotent and never modifies existing investors (safe on a restored VPS)', function () {
    // A pre-existing i01 — e.g. after restoring the January state or the
    // pre-reset dump — must stay exactly as it is.
    $existing = Investor::create([
        'investor_code' => 'i01', 'name' => 'Afzal B (OLD STATE)',
        'deed_ratio' => '60', 'status' => 'active',
    ]);
    InvestorDueLedger::create(['investor_id' => $existing->id, 'due' => 999999]);

    $this->seed(December2026Seeder::class);
    $this->seed(December2026Seeder::class); // twice — idempotency

    $data = decemberReference();
    expect(Investor::count())->toBe(count($data['investors']))               // no duplicates
        ->and(Investor::where('investor_code', 'i01')->value('name'))->toBe('Afzal B (OLD STATE)') // untouched
        ->and(Investor::where('investor_code', 'i01')->value('deed_ratio'))->toBe('60')           // untouched
        ->and((float) $existing->dueLedger->due)->toBe(999999.0)                                  // untouched
        ->and(DB::table('investment_transactions')->where('investor_id', $existing->id)->count())->toBe(0); // no tx invented for it

    // Everyone else imported with the December amounts; the untouched i01
    // is excluded from the reconciled total.
    $expected = (float) array_sum(array_column($data['investors'], 'amount')) - 4700000.0 + 999999.0;
    expect((float) InvestorDueLedger::sum('due'))->toBe($expected);

    // Sectors: existing-by-name keep their ledger; a blank s-code is filled.
    expect((float) DB::table('sector_due_ledger')->sum('due'))->toBe((float) array_sum(array_column($data['sectors'], 'amount')));
});

it('imported investors can log in against the E0001 superadmin and appear in the tree', function () {
    // The seeder is also what migration 2027_01_02_000001 runs in non-test
    // environments — bootstrapping the login matches the full flow.
    User::create([
        'username' => 'E0001', 'email' => 'admin@mudaraba.test',
        'password_hash' => bcrypt('Mudaraba@2026'),
        'role' => 'superadmin', 'status' => 'Active',
    ]);
    $this->seed(December2026Seeder::class);

    $this->post(route('login'), ['username' => 'E0001', 'password' => 'Mudaraba@2026'])
        ->assertRedirect();
    expect(auth()->check())->toBeTrue()
        ->and(Investor::count())->toBe(163)
        ->and(Sector::count())->toBe(16);
});

it('never creates duplicate columns when the schema already has them (the pre-existing local database case)', function () {
    // The attribute columns already exist — created earlier by this same
    // migration at RefreshDatabase time, or already present on a database
    // like the user's local one. Re-running up() must be a silent no-op:
    // no duplicate-column error, no data changes.
    expect(Schema::hasColumn('investors', 'name_as_per_nid'))->toBeTrue()
        ->and(Schema::hasColumn('investors', 'category'))->toBeTrue()
        ->and(Schema::hasColumn('sectors', 'sector_code'))->toBeTrue();

    $migration = require database_path('migrations/2027_01_02_000001_import_december_2026_master_data.php');
    $migration->up();
    $migration->up(); // twice — fully idempotent

    expect(Schema::hasColumn('investors', 'name_as_per_nid'))->toBeTrue()
        ->and(Investor::count())->toBe(0)   // testing env: import skipped, nothing written
        ->and(Sector::count())->toBe(0);
});

it('creates sectors with their code even when sector_code is NOT NULL (the local Postgres schema case)', function () {
    // Reproduce the user's local database: sectors.sector_code exists but is
    // NOT NULL without a default — a create() that omits the code fails
    // with "null value in column sector_code violates not-null constraint".
    Schema::table('sectors', function (Blueprint $t) {
        $t->string('sector_code', 10)->notNull()->change();
    });

    $this->seed(December2026Seeder::class);

    expect(Sector::count())->toBe(16)
        ->and(Sector::whereNull('sector_code')->count())->toBe(0)
        ->and(Sector::where('name', 'PK M')->value('sector_code'))->toBe('s01');

    // Investors imported too — NID names never produce a null violation.
    expect(Investor::count())->toBe(163)
        ->and(Investor::whereNull('name_as_per_nid')->count())->toBe(0);
});
