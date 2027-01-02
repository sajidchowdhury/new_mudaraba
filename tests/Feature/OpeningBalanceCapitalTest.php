<?php

use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\MonthlySectorProfit;
use App\Models\Sector;
use Illuminate\Support\Facades\DB;

/**
 * OpeningBalanceCapitalTest — opening capital must be transaction-backed.
 *
 * The profit distribution engine reads investment_transactions up to the
 * month (legacy parity) and never the due ledger, so opening balances have
 * to create matching investment transactions — otherwise a finalized month
 * stops with "Total investment is zero".
 */
function makeSectorProfitMonth(string $month, int $userId): array
{
    $sectors = [];
    foreach ([['S1', 12000, 10000], ['S2', 10000, 16000]] as [$name, $est, $act]) {
        $sector = Sector::create(['name' => $name, 'status' => 'active']);
        MonthlySectorProfit::create([
            'sector_id' => $sector->id,
            'profit_month' => $month,
            'estimated_profit' => $est,
            'actual_profit' => $act,
            'status' => 'finalized',
            'created_by' => $userId,
        ]);
        $sectors[$name] = $sector;
    }

    return $sectors;
}

/* -------------------------------------------------------
 * Manual opening balance save
 * ----------------------------------------------------- */

it('creates a matching investment transaction when an opening balance is saved', function () {
    $user = actingAsSuperadmin();
    $investor = makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Alpha',
        'start_profit_month' => '2025-11-01',
    ]);

    $this->put(route('opening.investors.update'), [
        'items' => [['id' => $investor->id, 'capital_due' => 100000, 'profit_due' => 0]],
    ])->assertRedirect();

    $tx = InvestmentTransaction::where('investor_id', $investor->id)->first();
    expect($tx)->not->toBeNull()
        ->and((float) $tx->amount)->toBe(100000.0)
        ->and($tx->type->value)->toBe('add')
        ->and($tx->transaction_month->format('Y-m-d'))->toBe('2025-11-01');

    // Cumulative + monthly ledgers both reflect the capital
    expect((float) $investor->dueLedger()->first()->due)->toBe(100000.0)
        ->and((float) DB::table('investor_monthly_due')
            ->where('investor_id', $investor->id)
            ->where('due_month', '2025-11-01')
            ->value('due'))->toBe(100000.0);
});

it('does not duplicate the transaction when the same opening balance is saved again', function () {
    actingAsSuperadmin();
    $investor = makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Alpha',
        'start_profit_month' => '2025-11-01',
    ]);

    foreach ([100000.0, 100000.0] as $target) {
        $this->put(route('opening.investors.update'), [
            'items' => [['id' => $investor->id, 'capital_due' => $target, 'profit_due' => 0]],
        ])->assertRedirect();
    }

    expect(InvestmentTransaction::where('investor_id', $investor->id)->count())->toBe(1)
        ->and((float) $investor->dueLedger()->first()->due)->toBe(100000.0);
});

it('creates a delta transaction when the target differs from the transaction sum', function () {
    actingAsSuperadmin();
    $investor = makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Alpha',
        'start_profit_month' => '2025-11-01',
    ]);

    // First save: opening capital of 100,000 (creates one transaction)
    $this->put(route('opening.investors.update'), [
        'items' => [['id' => $investor->id, 'capital_due' => 100000, 'profit_due' => 0]],
    ])->assertRedirect();

    // Second save: corrected target of 250,000 → delta transaction of 150,000
    $this->put(route('opening.investors.update'), [
        'items' => [['id' => $investor->id, 'capital_due' => 250000, 'profit_due' => 0]],
    ])->assertRedirect();

    expect(InvestmentTransaction::where('investor_id', $investor->id)->count())->toBe(2)
        ->and((float) $investor->dueLedger()->first()->due)->toBe(250000.0)
        // Transaction sum equals the ledger — the engine's invariant
        ->and((float) InvestmentTransaction::where('investor_id', $investor->id)
            ->get()->sum(fn ($t) => $t->signedAmount()))->toBe(250000.0);
});

/* -------------------------------------------------------
 * Excel import
 * ----------------------------------------------------- */

it('creates investment transactions when balances are imported from Excel', function () {
    actingAsSuperadmin();
    $investor = makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Alpha',
        'start_profit_month' => '2025-11-01',
    ]);

    $path = makeOpeningImportFile([
        ['i01', 'Alpha', 300000, '', '', ''],
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    $tx = InvestmentTransaction::where('investor_id', $investor->id)->first();
    expect($tx)->not->toBeNull()
        ->and((float) $tx->amount)->toBe(300000.0)
        ->and($tx->type->value)->toBe('add')
        ->and((float) $investor->dueLedger()->first()->due)->toBe(300000.0);
});

/* -------------------------------------------------------
 * Finalize behaviour
 * ----------------------------------------------------- */

it('stops finalizing with a clear message (not a 500) when no investor has transactions', function () {
    $user = actingAsSuperadmin();
    makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Alpha',
        'start_profit_month' => '2025-11-01',
        'end_profit_month' => '2030-11-01',
    ]);
    makeSectorProfitMonth('2025-11-01', $user->id);

    $response = $this->post(route('profit.sector.store'), [
        'profit_month' => '2025-11-01',
        'finalize' => true,
        'items' => [
            ['sector_id' => Sector::where('name', 'S1')->value('id'), 'estimated_profit' => 12000, 'actual_profit' => 10000],
            ['sector_id' => Sector::where('name', 'S2')->value('id'), 'estimated_profit' => 10000, 'actual_profit' => 16000],
        ],
    ]);

    // Friendly redirect with the reason — the month was not finalized
    $response->assertRedirect()->assertSessionHas('error');

    expect(session('error'))->toContain('Total investment is zero')
        ->and(DB::table('monthly_profit_summary')->where('profit_month', '2025-11-01')->exists())->toBeFalse()
        ->and(DB::table('investor_monthly_profit_details')->count())->toBe(0);
});

it('finalizes successfully once the opening balance is transaction-backed', function () {
    $user = actingAsSuperadmin();
    $investor = makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Alpha',
        'deed_ratio' => '100',
        'start_profit_month' => '2025-11-01',
        'end_profit_month' => '2030-11-01',
    ]);
    makeSectorProfitMonth('2025-11-01', $user->id);

    // Opening capital — creates the transaction the engine needs
    $this->put(route('opening.investors.update'), [
        'items' => [['id' => $investor->id, 'capital_due' => 100000, 'profit_due' => 0]],
    ])->assertRedirect();

    $this->post(route('profit.sector.store'), [
        'profit_month' => '2025-11-01',
        'finalize' => true,
        'items' => [
            ['sector_id' => Sector::where('name', 'S1')->value('id'), 'estimated_profit' => 12000, 'actual_profit' => 10000],
            ['sector_id' => Sector::where('name', 'S2')->value('id'), 'estimated_profit' => 10000, 'actual_profit' => 16000],
        ],
    ])->assertRedirect();

    $detail = DB::table('investor_monthly_profit_details')
        ->where('investor_id', $investor->id)
        ->where('profit_month', '2025-11-01')
        ->first();

    expect($detail)->not->toBeNull()
        // a = 22,000, C = 100,000 → e = 22,000
        ->and((float) $detail->investment)->toBe(100000.0)
        ->and((float) $detail->primary_profit_share)->toBe(22000.0)
        // f = 26,000 × 100% deed = 26,000 whole taka; i = 22,000 − 26,000 = −4,000
        ->and((float) $detail->actual_profit_due)->toBe(26000.0)
        ->and((float) $detail->advance_difference)->toBe(-4000.0);
});

/* -------------------------------------------------------
 * Backfill command
 * ----------------------------------------------------- */

it('backfills transactions only for investors without any', function () {
    actingAsSuperadmin();

    // Investor with a directly-written ledger and no transactions
    $orphan = makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Orphan',
        'start_profit_month' => '2025-11-01',
    ]);
    $orphan->dueLedger()->create(['due' => 75000]);

    // Investor with a real transaction (healthy — must be skipped)
    $healthy = makeInvestor([
        'investor_code' => 'i02',
        'name' => 'Healthy',
        'start_profit_month' => '2025-11-01',
    ]);
    InvestmentTransaction::create([
        'investor_id' => $healthy->id,
        'amount' => 500000,
        'type' => 'add',
        'transaction_month' => '2025-11-01',
        'transaction_date' => '2025-11-01',
    ]);

    $this->artisan('mudaraba:backfill-opening-transactions')->assertSuccessful();

    expect(InvestmentTransaction::where('investor_id', $orphan->id)->count())->toBe(1)
        ->and((float) InvestmentTransaction::where('investor_id', $orphan->id)->first()->amount)->toBe(75000.0)
        ->and((float) $orphan->dueLedger()->first()->due)->toBe(75000.0)
        ->and(InvestmentTransaction::where('investor_id', $healthy->id)->count())->toBe(1);

    // Idempotent — a second run changes nothing
    $this->artisan('mudaraba:backfill-opening-transactions')->assertSuccessful();
    expect(InvestmentTransaction::where('investor_id', $orphan->id)->count())->toBe(1);
});

it('dry-run reports without writing', function () {
    actingAsSuperadmin();
    $investor = makeInvestor([
        'investor_code' => 'i01',
        'name' => 'Orphan',
        'start_profit_month' => '2025-11-01',
    ]);
    $investor->dueLedger()->create(['due' => 75000]);

    $this->artisan('mudaraba:backfill-opening-transactions', ['--dry-run' => true])
        ->assertSuccessful();

    expect(InvestmentTransaction::where('investor_id', $investor->id)->count())->toBe(0)
        ->and((float) $investor->dueLedger()->first()->due)->toBe(75000.0);
});
