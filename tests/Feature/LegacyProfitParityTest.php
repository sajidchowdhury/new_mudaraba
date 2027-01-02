<?php

use App\Models\Director;
use App\Models\DirectorDueLedger;
use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\InvestorDueLedger;
use App\Models\MonthlySectorProfit;
use App\Models\Sector;
use App\Models\User;
use App\Services\ProfitCalculatorService;
use Illuminate\Support\Facades\DB;

/**
 * LegacyProfitParityTest — acceptance tests for the profit distribution.
 *
 * The fixture reproduces the legacy PHP app's database dump; the expected
 * numbers below are the real legacy output. The distribution rules (brief
 * §3): net investment up to the month (c), eligible-only denominator (C),
 * every eligible investor gets a row (zero-investment rows are all zeros),
 * h and i rounded to whole taka with PHP round(), e/f computed from
 * full-precision intermediates.
 */

/**
 * Build the legacy fixture: 5 investors (3 eligible in Nov 2025), the M/Y
 * director, and November 2025 sector profits (S1..S4).
 */
function buildLegacyFixture(): User
{
    $user = User::create([
        'username' => 'parity-'.uniqid(),
        'email' => 'parity-'.uniqid().'@mudaraba.test',
        'password_hash' => bcrypt('secret'),
        'role' => 'superadmin',
        'status' => 'Active',
    ]);

    // M/Y director only
    $director = Director::create(['name' => 'M/Y Director', 'is_my' => true]);
    DirectorDueLedger::create(['director_id' => $director->id, 'due' => 0]);

    // Investors: [name, reference, deed %, start, end, transactions]
    $specs = [
        ['Kazi Afzal Noor', 'MD', '100', '2025-11-01', '2030-11-01', [
            ['add', 300000, '2025-09-01'], ['add', 200000, '2025-10-01'], ['withdraw', 100000, '2025-11-01'],
        ]],
        ['Anwar Noor Topu', 'German', '80', '2025-11-01', '2030-11-01', [
            ['add', 150000, '2025-09-01'], ['add', 50000, '2025-10-01'], ['add', 100000, '2025-11-01'],
        ]],
        ['Papun', 'MD', '60', '2025-11-01', '2030-11-01', [
            ['add', 550000, '2025-09-01'], ['withdraw', 20000, '2025-10-01'], ['add', 70000, '2025-11-01'],
        ]],
        ['Afzal 2', null, '100', '2025-12-01', '2030-12-01', [
            ['add', 100000, '2025-12-01'],
        ]],
        ['Anwar 2', null, '80', '2025-12-01', '2030-12-01', [
            ['add', 100000, '2025-12-01'],
        ]],
    ];

    foreach ($specs as [$name, $reference, $deed, $start, $end, $transactions]) {
        $investor = Investor::create([
            'name' => $name,
            'reference' => $reference,
            'deed_ratio' => $deed,
            'start_profit_month' => $start,
            'end_profit_month' => $end,
            'status' => 'active',
        ]);

        $net = 0.0;
        foreach ($transactions as [$type, $amount, $month]) {
            InvestmentTransaction::create([
                'investor_id' => $investor->id,
                'amount' => $amount,
                'type' => $type,
                'transaction_month' => $month,
                'transaction_date' => $month,
                'created_by' => $user->id,
            ]);
            $net += $type === 'add' ? $amount : -$amount;
        }

        // Keep the capital due ledger consistent with the transactions
        InvestorDueLedger::create(['investor_id' => $investor->id, 'due' => $net]);
    }

    // Sector profits for November 2025
    $sectorProfits = [
        ['S1', 12000, 10000],
        ['S2', 10000, 16000],
        ['S3', 15000, 15000],
        ['S4', 22000, 22000],
    ];
    foreach ($sectorProfits as [$name, $estimated, $actual]) {
        $sector = Sector::create(['name' => $name, 'status' => 'active']);
        MonthlySectorProfit::create([
            'sector_id' => $sector->id,
            'profit_month' => '2025-11-01',
            'estimated_profit' => $estimated,
            'actual_profit' => $actual,
            'status' => 'finalized',
            'created_by' => $user->id,
        ]);
    }

    return $user;
}

/**
 * The investor's stored detail row for a month, keyed by name.
 */
function detailsByName(string $month): array
{
    return DB::table('investor_monthly_profit_details')
        ->join('investors', 'investors.id', '=', 'investor_monthly_profit_details.investor_id')
        ->where('investor_monthly_profit_details.profit_month', $month)
        ->get(['investors.name', 'investor_monthly_profit_details.*'])
        ->keyBy('name')
        ->all();
}

function detailFor(string $month, string $name): object
{
    return detailsByName($month)[$name];
}

function ledgerDue(string $table, string $entityColumn, int $id): float
{
    return (float) DB::table($table)->where($entityColumn, $id)->value('due');
}

test('November 2025 reproduces the legacy profit rows', function () {
    $user = buildLegacyFixture();

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    $rows = detailsByName('2025-11-01');

    // Exactly 3 detail rows — Afzal 2 and Anwar 2 are not eligible in November
    expect(count($rows))->toBe(3);

    $kazi = $rows['Kazi Afzal Noor'];
    expect((float) $kazi->investment)->toBe(400000.0)
        ->and((float) $kazi->investment_ratio)->toEqualWithDelta(0.307692, 0.0000005)
        ->and((float) $kazi->primary_profit_share)->toEqualWithDelta(18153.85, 0.005)
        ->and((float) $kazi->actual_profit_at_full)->toEqualWithDelta(19384.62, 0.005)
        ->and((float) $kazi->deed_ratio)->toBe(100.0)
        ->and((float) $kazi->actual_profit_due)->toEqualWithDelta(19385.0, 0.005)
        ->and((float) $kazi->advance_difference)->toEqualWithDelta(-1231.0, 0.005);

    $anwar = $rows['Anwar Noor Topu'];
    expect((float) $anwar->investment)->toBe(300000.0)
        ->and((float) $anwar->investment_ratio)->toEqualWithDelta(0.230769, 0.0000005)
        ->and((float) $anwar->primary_profit_share)->toEqualWithDelta(13615.38, 0.005)
        ->and((float) $anwar->actual_profit_at_full)->toEqualWithDelta(14538.46, 0.005)
        ->and((float) $anwar->deed_ratio)->toBe(80.0)
        ->and((float) $anwar->actual_profit_due)->toEqualWithDelta(11631.0, 0.005)
        ->and((float) $anwar->advance_difference)->toEqualWithDelta(1984.0, 0.005);

    $papun = $rows['Papun'];
    expect((float) $papun->investment)->toBe(600000.0)
        ->and((float) $papun->investment_ratio)->toEqualWithDelta(0.461538, 0.0000005)
        ->and((float) $papun->primary_profit_share)->toEqualWithDelta(27230.77, 0.005)
        ->and((float) $papun->actual_profit_at_full)->toEqualWithDelta(29076.92, 0.005)
        ->and((float) $papun->deed_ratio)->toBe(60.0)
        ->and((float) $papun->actual_profit_due)->toEqualWithDelta(17446.0, 0.005)
        ->and((float) $papun->advance_difference)->toEqualWithDelta(9785.0, 0.005);

    // Monthly summary
    $summary = DB::table('monthly_profit_summary')->where('profit_month', '2025-11-01')->first();
    expect((float) $summary->total_estimated_profit)->toEqualWithDelta(59000.0, 0.005)
        ->and((float) $summary->total_actual_profit)->toEqualWithDelta(63000.0, 0.005)
        ->and((float) $summary->total_advance_difference)->toEqualWithDelta(-4000.0, 0.005)
        ->and((float) $summary->total_investor_profit_due)->toEqualWithDelta(48462.0, 0.005)
        ->and((float) $summary->total_investor_advance_diff)->toEqualWithDelta(10538.0, 0.005)
        ->and((float) $summary->my_profit)->toEqualWithDelta(14538.0, 0.005)
        ->and((float) $summary->total_mudaraba_investment)->toEqualWithDelta(1300000.0, 0.005)
        ->and((int) $summary->active_investor_count)->toBe(3);

    // Investor profit due ledgers (running + monthly) — Advance Paid values
    $investors = DB::table('investors')->pluck('id', 'name');
    expect(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Kazi Afzal Noor']))->toEqualWithDelta(-1231.0, 0.005)
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Anwar Noor Topu']))->toEqualWithDelta(1984.0, 0.005)
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Papun']))->toEqualWithDelta(9785.0, 0.005);

    $monthly = DB::table('investor_profit_monthly_due')->where('due_month', '2025-11-01')->get()->keyBy('investor_id');
    expect($monthly)->toHaveCount(3)
        ->and((float) $monthly[$investors['Kazi Afzal Noor']]->due)->toEqualWithDelta(-1231.0, 0.005)
        ->and((float) $monthly[$investors['Anwar Noor Topu']]->due)->toEqualWithDelta(1984.0, 0.005)
        ->and((float) $monthly[$investors['Papun']]->due)->toEqualWithDelta(9785.0, 0.005);

    // Sector profit due ledgers — Adv. Profit per sector (S3/S4 write 0 rows)
    $sectors = DB::table('sectors')->pluck('id', 'name');
    expect(ledgerDue('sector_profit_due_ledger', 'sector_id', $sectors['S1']))->toEqualWithDelta(2000.0, 0.005)
        ->and(ledgerDue('sector_profit_due_ledger', 'sector_id', $sectors['S2']))->toEqualWithDelta(-6000.0, 0.005)
        ->and(ledgerDue('sector_profit_due_ledger', 'sector_id', $sectors['S3']))->toEqualWithDelta(0.0, 0.005)
        ->and(ledgerDue('sector_profit_due_ledger', 'sector_id', $sectors['S4']))->toEqualWithDelta(0.0, 0.005);

    // M/Y director due ledger
    $myDirectorId = DB::table('directors')->where('is_my', true)->value('id');
    expect(ledgerDue('director_due_ledger', 'director_id', (int) $myDirectorId))->toEqualWithDelta(14538.0, 0.005);

    // Receivable / Payable block (computed by the Investor Profit page)
    $response = $this->actingAs($user)->get(route('profit.investor.index', ['month' => '2025-11-01']));
    $response->assertInertia(fn ($page) => $page
        ->component('InvestorProfit/Index')
        ->where('receivable.my_amount', 14538)
        ->where('receivable.items.0.name', 'S1')
        ->where('receivable.items.0.amount', 2000)
        ->where('receivable.total', 16538)
        ->where('payable.items.0.name', 'S2')
        ->where('payable.items.0.amount', 6000)
        ->where('payable.total', 6000)
    );
});

test('whole-taka rounding uses the unrounded intermediates', function () {
    $user = buildLegacyFixture();

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    $kazi = detailFor('2025-11-01', 'Kazi Afzal Noor');

    // h is whole taka (19385.00), not the raw 19384.62...
    expect((float) $kazi->actual_profit_due)->toEqualWithDelta(19385.0, 0.005)
        // i is whole taka (-1231.00), not the raw -1231.15...
        ->and((float) $kazi->advance_difference)->toEqualWithDelta(-1231.0, 0.005)
        // e proves the full-precision ratio was used: 59000 × 400000/1300000
        // = 18153.85 (using the stored 0.307692 ratio would give 18153.83)
        ->and((float) $kazi->primary_profit_share)->toEqualWithDelta(18153.85, 0.005);
});

test('a later transaction does not change a past month', function () {
    $user = buildLegacyFixture();

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    $investors = DB::table('investors')->pluck('id', 'name');

    // Papun withdraws 200,000 in December — November must not move
    InvestmentTransaction::create([
        'investor_id' => $investors['Papun'],
        'amount' => 200000,
        'type' => 'withdraw',
        'transaction_month' => '2025-12-01',
        'transaction_date' => '2025-12-01',
        'created_by' => $user->id,
    ]);

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    $papun = detailFor('2025-11-01', 'Papun');
    expect((float) $papun->investment)->toBe(600000.0)
        ->and((float) $papun->investment_ratio)->toEqualWithDelta(0.461538, 0.0000005)
        ->and((float) $papun->advance_difference)->toEqualWithDelta(9785.0, 0.005);

    // Ledgers unchanged — re-finalizing must not double-count
    expect(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Kazi Afzal Noor']))->toEqualWithDelta(-1231.0, 0.005)
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Anwar Noor Topu']))->toEqualWithDelta(1984.0, 0.005)
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Papun']))->toEqualWithDelta(9785.0, 0.005);

    $myDirectorId = DB::table('directors')->where('is_my', true)->value('id');
    expect(ledgerDue('director_due_ledger', 'director_id', (int) $myDirectorId))->toEqualWithDelta(14538.0, 0.005);
});

test('an eligible investor with no investment gets a zero row', function () {
    $user = buildLegacyFixture();

    $zeroInvestor = Investor::create([
        'name' => 'Zero Investment Investor',
        'deed_ratio' => '80',
        'start_profit_month' => '2025-11-01',
        'end_profit_month' => '2030-11-01',
        'status' => 'active',
    ]);
    InvestorDueLedger::create(['investor_id' => $zeroInvestor->id, 'due' => 0]);

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    $rows = detailsByName('2025-11-01');
    expect(count($rows))->toBe(4);

    $zero = $rows['Zero Investment Investor'];
    expect((float) $zero->investment)->toBe(0.0)
        ->and((float) $zero->investment_ratio)->toBe(0.0)
        ->and((float) $zero->primary_profit_share)->toBe(0.0)
        ->and((float) $zero->actual_profit_at_full)->toBe(0.0)
        ->and((float) $zero->actual_profit_due)->toBe(0.0)
        ->and((float) $zero->advance_difference)->toBe(0.0);

    // The other investors are unchanged
    $kazi = $rows['Kazi Afzal Noor'];
    expect((float) $kazi->investment)->toBe(400000.0)
        ->and((float) $kazi->primary_profit_share)->toEqualWithDelta(18153.85, 0.005)
        ->and((float) $kazi->advance_difference)->toEqualWithDelta(-1231.0, 0.005);
});

test('two months accumulate in the ledgers', function () {
    $user = buildLegacyFixture();

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    // December 2025 sector profits (S4 has no December row)
    $sectorProfits = [
        ['S1', 15000, 15000],
        ['S2', 25000, 20000],
        ['S3', 10000, 10000],
    ];
    foreach ($sectorProfits as [$name, $estimated, $actual]) {
        MonthlySectorProfit::create([
            'sector_id' => Sector::where('name', $name)->value('id'),
            'profit_month' => '2025-12-01',
            'estimated_profit' => $estimated,
            'actual_profit' => $actual,
            'status' => 'finalized',
            'created_by' => $user->id,
        ]);
    }

    app(ProfitCalculatorService::class)->calculate('2025-12-01', $user->id);

    // December detail rows (5 eligible investors now)
    $rows = detailsByName('2025-12-01');
    expect(count($rows))->toBe(5);

    $expected = [
        'Kazi Afzal Noor' => [400000.0, 0.266667, 13333.33, 12000.0, 12000.0, 1333.0],
        'Anwar Noor Topu' => [300000.0, 0.2, 10000.0, 9000.0, 7200.0, 2800.0],
        'Papun' => [600000.0, 0.4, 20000.0, 18000.0, 10800.0, 9200.0],
        'Afzal 2' => [100000.0, 0.066667, 3333.33, 3000.0, 3000.0, 333.0],
        'Anwar 2' => [100000.0, 0.066667, 3333.33, 3000.0, 2400.0, 933.0],
    ];
    foreach ($expected as $name => [$investment, $ratio, $e, $f, $h, $i]) {
        $row = $rows[$name];
        expect((float) $row->investment)->toBe($investment)
            ->and((float) $row->investment_ratio)->toEqualWithDelta($ratio, 0.0000005)
            ->and((float) $row->primary_profit_share)->toEqualWithDelta($e, 0.005)
            ->and((float) $row->actual_profit_at_full)->toEqualWithDelta($f, 0.005)
            ->and((float) $row->actual_profit_due)->toEqualWithDelta($h, 0.005)
            ->and((float) $row->advance_difference)->toEqualWithDelta($i, 0.005);
    }

    // December summary
    $summary = DB::table('monthly_profit_summary')->where('profit_month', '2025-12-01')->first();
    expect((float) $summary->total_estimated_profit)->toEqualWithDelta(50000.0, 0.005)
        ->and((float) $summary->total_actual_profit)->toEqualWithDelta(45000.0, 0.005)
        ->and((float) $summary->my_profit)->toEqualWithDelta(9600.0, 0.005)
        ->and((float) $summary->total_mudaraba_investment)->toEqualWithDelta(1500000.0, 0.005)
        ->and((int) $summary->active_investor_count)->toBe(5);

    // Running investor profit due after both months
    $investors = DB::table('investors')->pluck('id', 'name');
    expect(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Kazi Afzal Noor']))->toEqualWithDelta(102.0, 0.005)   // −1231 + 1333
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Anwar Noor Topu']))->toEqualWithDelta(4784.0, 0.005)
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Papun']))->toEqualWithDelta(18985.0, 0.005)
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Afzal 2']))->toEqualWithDelta(333.0, 0.005)
        ->and(ledgerDue('investor_profit_due_ledger', 'investor_id', $investors['Anwar 2']))->toEqualWithDelta(933.0, 0.005);

    // Sector profit due after both months
    $sectors = DB::table('sectors')->pluck('id', 'name');
    expect(ledgerDue('sector_profit_due_ledger', 'sector_id', $sectors['S1']))->toEqualWithDelta(2000.0, 0.005)
        ->and(ledgerDue('sector_profit_due_ledger', 'sector_id', $sectors['S2']))->toEqualWithDelta(-1000.0, 0.005)
        ->and(ledgerDue('sector_profit_due_ledger', 'sector_id', $sectors['S3']))->toEqualWithDelta(0.0, 0.005);

    // M/Y director due: 14,538 + 9,600
    $myDirectorId = DB::table('directors')->where('is_my', true)->value('id');
    expect(ledgerDue('director_due_ledger', 'director_id', (int) $myDirectorId))->toEqualWithDelta(24138.0, 0.005);
});

test('the distribution identities hold for both months', function () {
    $user = buildLegacyFixture();

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    $months = ['2025-11-01'];

    // Add December sector profits and calculate
    $sectorProfits = [
        ['S1', 15000, 15000],
        ['S2', 25000, 20000],
        ['S3', 10000, 10000],
    ];
    foreach ($sectorProfits as [$name, $estimated, $actual]) {
        MonthlySectorProfit::create([
            'sector_id' => Sector::where('name', $name)->value('id'),
            'profit_month' => '2025-12-01',
            'estimated_profit' => $estimated,
            'actual_profit' => $actual,
            'status' => 'finalized',
            'created_by' => $user->id,
        ]);
    }
    app(ProfitCalculatorService::class)->calculate('2025-12-01', $user->id);
    $months[] = '2025-12-01';

    foreach ($months as $month) {
        $summary = DB::table('monthly_profit_summary')->where('profit_month', $month)->first();
        $details = DB::table('investor_monthly_profit_details')->where('profit_month', $month)->get();

        // Σ f = b exactly (before the 2-decimal database rounding)
        $sumF = (float) $details->sum(fn ($d) => (float) $d->actual_profit_at_full);
        expect($sumF)->toEqualWithDelta((float) $summary->total_actual_profit, 0.005);

        // |Σ i − ((a − b) + M/Y)| <= 0.5 × eligible investor count
        $sumI = (float) $details->sum(fn ($d) => (float) $d->advance_difference);
        $tolerance = 0.5 * count($details);
        $gap = abs($sumI - (((float) $summary->total_estimated_profit - (float) $summary->total_actual_profit) + (float) $summary->my_profit));
        expect($gap)->toBeLessThanOrEqual($tolerance);
    }
});

test('the pages render the legacy report for a finalized month', function () {
    $user = buildLegacyFixture();

    app(ProfitCalculatorService::class)->calculate('2025-11-01', $user->id);

    // Investor Profit page — the Profit Disbursement report
    $this->actingAs($user)
        ->get(route('profit.investor.index', ['month' => '2025-11-01']))
        ->assertInertia(fn ($page) => $page
            ->component('InvestorProfit/Index')
            ->where('grid.0.investor_name', 'Kazi Afzal Noor')
            ->where('grid.1.investor_name', 'Anwar Noor Topu')
            ->where('grid.2.investor_name', 'Papun')
            ->where('grid.0.advance_difference', -1231)
            ->where('grid.2.advance_difference', 9785)
            ->where('totals.total_investment', 1300000)
            ->where('totals.total_estimated', 59000)
            ->where('totals.total_actual', 63000)
            ->where('totals.total_profit_due', 48462)
            ->where('totals.total_advance_diff', 10538)
            ->where('totals.my_profit', 14538)
            ->where('totals.active_investor_count', 3)
        );

    // Sector Profit page
    $this->actingAs($user)
        ->get(route('profit.sector.index', ['month' => '2025-11-01']))
        ->assertInertia(fn ($page) => $page
            ->component('SectorProfit/Index')
            ->where('grid.0.sector_name', 'S1')
            ->where('grid.0.estimated_profit', 12000)
            ->where('grid.0.actual_profit', 10000)
            ->where('totals.estimated', 59000)
            ->where('totals.actual', 63000)
            ->where('totals.variance', -4000)
        );
});
