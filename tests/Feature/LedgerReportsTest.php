<?php

use App\Enums\AdjustmentTarget;
use App\Enums\AdjustmentType;
use App\Enums\SectorProfitStatus;
use App\Models\InvestorMonthlyProfitDetail;
use App\Models\MonthlySectorProfit;
use App\Models\ProfitAdjustment;
use App\Models\Sector;
use App\Models\SectorInvestment;

/*
 * Ledger report pages — searchable investor/sector dropdown + today's date
 * default. The pickers and defaults are client-side; these tests pin the
 * server contract behind them: the option lists the dropdowns are fed from,
 * and that the date-range filtering + ledger math are unchanged when the
 * page now submits today's date by default.
 */

/* -------------------------------------------------------
 * Investor Ledger Report
 * ----------------------------------------------------- */

it('serves the investor list the searchable dropdown is fed from', function () {
    actingAsSuperadmin();
    makeInvestor(['name' => 'Alpha Ledger Investor', 'deed_ratio' => '60']);
    makeInvestor(['name' => 'Beta Ledger Investor', 'deed_ratio' => '100']);

    $this->get(route('reports.investor-ledger'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('investors', 2)
            // The Combobox hint shows "Deed {ratio}%" — ratio must come through.
            // (reference is nullable, so key existence, not isset, is the check.)
            ->where('investors.0', fn ($inv) => $inv->has('name')
                && $inv->has('deed_ratio')
                && $inv->has('reference')));
});

it('generates the investor ledger for the default today range', function () {
    $user = actingAsSuperadmin();
    $investor = makeInvestor();
    $today = today()->format('Y-m-d');

    // One profit row INSIDE today's default window, one outside it.
    $in = InvestorMonthlyProfitDetail::create([
        'investor_id' => $investor->id,
        'profit_month' => $today,
        'transaction_date' => $today,
        'investment' => 100000,
        'investment_ratio' => 1,
        'primary_profit_share' => 6000,
        'actual_profit_at_full' => 5000,
        'deed_ratio' => 60,
        'actual_profit_due' => 3000,
        'advance_difference' => 500,
        'created_by' => $user->id,
    ]);
    InvestorMonthlyProfitDetail::create([
        'investor_id' => $investor->id,
        'profit_month' => '2026-12-01',
        'transaction_date' => '2026-12-01',
        'investment' => 100000,
        'investment_ratio' => 1,
        'primary_profit_share' => 6000,
        'actual_profit_at_full' => 5000,
        'deed_ratio' => 60,
        'actual_profit_due' => 3000,
        'advance_difference' => 900,
        'created_by' => $user->id,
    ]);

    // The page now submits date_from = date_to = today by default.
    $this->get(route('reports.investor-ledger', [
        'investor_id' => $investor->id,
        'date_from' => $today,
        'date_to' => $today,
    ]))->assertOk()->assertInertia(fn ($page) => $page
        ->where('selectedId', $investor->id)
        ->has('ledger', 1)
        ->where('ledger.0.month', $today)
        ->where('ledger.0', fn ($row) => (float) $row['advance_paid'] === 500.0
            && (float) $row['profit_per_deed'] === 3000.0
            && (float) $row['adjustment'] === 0.0)
        // Σ Advance Paid − Σ Adjustment = 500 − 0
        ->where('summary.final_balance', fn ($v) => (float) $v === 500.0)
        ->where('filters.date_from', $today)
        ->where('filters.date_to', $today));
});

it('keeps the investor ledger adjustment-only months and summary math', function () {
    $user = actingAsSuperadmin();
    $investor = makeInvestor();
    $month = '2026-12-01';

    // No profit-detail row for the month — only an adjustment lands there.
    ProfitAdjustment::create([
        'type' => AdjustmentType::Direct,
        'target_type' => AdjustmentTarget::Investor,
        'investor_id' => $investor->id,
        'amount' => 250,
        'transaction_date' => '2026-12-05',
        'profit_month' => $month,
        'created_by' => $user->id,
    ]);

    // Note: profit_month is a plain date cast, which SQLite stores with a
    // 00:00:00 time part — so the range end is the month's last day, not the
    // exact stored day (Postgres compares true dates in production).
    $this->get(route('reports.investor-ledger', [
        'investor_id' => $investor->id,
        'date_from' => $month,
        'date_to' => '2026-12-31',
    ]))->assertOk()->assertInertia(fn ($page) => $page
        ->has('ledger', 1)
        ->where('ledger.0', fn ($row) => $row['month'] === $month
            && (float) $row['adjustment'] === 250.0)
        ->where('summary.total_adjustment', fn ($v) => (float) $v === 250.0)
        // Σ Advance (0) − Σ Adjustment (250)
        ->where('summary.final_balance', fn ($v) => (float) $v === -250.0));
});

/* -------------------------------------------------------
 * Sector Ledger Report
 * ----------------------------------------------------- */

it('serves the sector list the searchable dropdown is fed from', function () {
    actingAsSuperadmin();
    Sector::create(['name' => 'Ledger Sector A', 'address' => 'Dhaka', 'status' => 'active']);
    Sector::create(['name' => 'Ledger Sector B', 'address' => 'Dhaka', 'status' => 'active']);

    $this->get(route('reports.sector-ledger'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('sectors', 2)
            ->where('sectors.0', fn ($sec) => isset($sec['id'], $sec['name'])));
});

it('generates the sector ledger for a today-ended range with unchanged math', function () {
    $user = actingAsSuperadmin();
    $today = today()->format('Y-m-d');
    $yesterday = today()->subDay()->format('Y-m-d');
    $sector = Sector::create(['name' => 'Ledger Math Sector', 'address' => 'Dhaka', 'status' => 'active']);

    // Capital in yesterday…
    SectorInvestment::create([
        'sector_id' => $sector->id,
        'amount' => 10000,
        'type' => 'add',
        'transaction_date' => $yesterday,
        'created_by' => $user->id,
    ]);

    // …plus a finalized profit row in the same window: est 12000, act 10000.
    MonthlySectorProfit::create([
        'sector_id' => $sector->id,
        'profit_month' => $yesterday,
        'estimated_profit' => 12000,
        'actual_profit' => 10000,
        'status' => SectorProfitStatus::Finalized,
        'transaction_date' => $yesterday,
        'created_by' => $user->id,
    ]);

    // Entries: capital +10000, est +12000, act +10000, variance −2000 →
    // inflow 32000, outflow 2000, net 30000, final running balance 30000.
    // (transaction_date is a plain date cast — SQLite stores a 00:00:00 time
    // part, so the range end is today while rows sit a day before; Postgres
    // compares true dates in production.)
    $this->get(route('reports.sector-ledger', [
        'sector_id' => $sector->id,
        'date_from' => $yesterday,
        'date_to' => $today,
    ]))->assertOk()->assertInertia(fn ($page) => $page
        ->where('selectedId', $sector->id)
        ->has('ledger', 4)
        ->where('summary.total_entries', 4)
        ->where('summary.total_inflow', fn ($v) => (float) $v === 32000.0)
        ->where('summary.total_outflow', fn ($v) => (float) $v === 2000.0)
        ->where('summary.net_balance', fn ($v) => (float) $v === 30000.0)
        // Running balance accumulates to the net movement on the last entry.
        ->where('ledger.3.running_balance', fn ($v) => (float) $v === 30000.0));
});
