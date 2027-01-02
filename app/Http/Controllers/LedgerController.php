<?php

namespace App\Http\Controllers;

use App\Models\Director;
use App\Models\DirectorTransaction;
use App\Models\Investor;
use App\Models\InvestorMonthlyProfitDetail;
use App\Models\MonthlyProfitSummary;
use App\Models\MonthlySectorProfit;
use App\Models\ProfitAdjustment;
use App\Models\Sector;
use App\Models\SectorInvestment;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LedgerController extends Controller
{
    /**
     * Display the investor ledger report — the legacy investor profit
     * report: one row per month with the distribution columns and the
     * advance profit adjustments, ending in a final balance.
     */
    public function investorLedger(Request $request): Response
    {
        // Get all active + inactive investors for the selector
        $investors = Investor::orderBy('name')->get(['id', 'name', 'reference', 'deed_ratio']);

        $selectedId = $request->get('investor_id');
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        $ledger = [];
        $investor = null;
        $openingBalance = 0;

        if ($selectedId) {
            $investor = Investor::with(['dueLedger', 'profitDueLedger'])->select(['id', 'name', 'reference', 'deed_ratio', 'mobile', 'address', 'status', 'start_profit_month', 'end_profit_month'])->find($selectedId);

            if ($investor) {
                $openingBalance = (float) ($investor->dueLedger?->due ?? 0);

                // Advance profit adjustments targeting this investor,
                // bucketed by profit month (they reduce the investor's due)
                $adjQuery = ProfitAdjustment::where('investor_id', $selectedId);
                if ($dateFrom) {
                    $adjQuery->where('profit_month', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $adjQuery->where('profit_month', '<=', $dateTo);
                }
                $adjustmentsByMonth = $adjQuery->get()
                    ->groupBy(fn (ProfitAdjustment $adj) => $adj->profit_month?->format('Y-m-d') ?? $adj->transaction_date?->format('Y-m-d'))
                    ->map(fn ($group) => (float) $group->sum('amount'));

                // Monthly profit details — legacy investor report rows
                $profitQuery = InvestorMonthlyProfitDetail::where('investor_id', $selectedId);
                if ($dateFrom) {
                    $profitQuery->where('profit_month', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $profitQuery->where('profit_month', '<=', $dateTo);
                }
                $profitDetails = $profitQuery->orderBy('profit_month')->get();

                foreach ($profitDetails as $detail) {
                    $advancePaid = (float) $detail->advance_difference;
                    $adjustment = $adjustmentsByMonth->get($detail->profit_month, 0.0);

                    $ledger[] = [
                        'month' => $detail->profit_month,
                        'date' => $detail->transaction_date?->format('Y-m-d'),
                        'disbursement_profit' => (float) $detail->primary_profit_share,
                        'actual_profit' => (float) $detail->actual_profit_at_full,
                        'deed_ratio' => (float) $detail->deed_ratio,
                        'profit_per_deed' => (float) $detail->actual_profit_due,
                        'advance_paid' => $advancePaid,
                        'adjustment' => $adjustment,
                    ];
                }

                // Months that only carry an adjustment (no distribution row)
                foreach ($adjustmentsByMonth as $month => $amount) {
                    if ($amount == 0) {
                        continue;
                    }
                    $alreadyCovered = array_filter($ledger, fn ($row) => $row['month'] === $month);
                    if ($alreadyCovered === []) {
                        $ledger[] = [
                            'month' => $month,
                            'date' => $month,
                            'disbursement_profit' => 0.0,
                            'actual_profit' => 0.0,
                            'deed_ratio' => 0.0,
                            'profit_per_deed' => 0.0,
                            'advance_paid' => 0.0,
                            'adjustment' => $amount,
                        ];
                    }
                }

                // Sort by month
                usort($ledger, fn ($a, $b) => strcmp($a['month'], $b['month']));
            }
        }

        $totalAdvancePaid = array_sum(array_column($ledger, 'advance_paid'));
        $totalAdjustment = array_sum(array_column($ledger, 'adjustment'));

        return Inertia::render('Reports/InvestorLedger', [
            'investors' => $investors->map(fn (Investor $i) => [
                'id' => $i->id,
                'name' => $i->name,
                'reference' => $i->reference,
                'deed_ratio' => $i->deed_ratio,
            ]),
            'selectedId' => (int) $selectedId,
            'investor' => $investor ? [
                'id' => $investor->id,
                'name' => $investor->name,
                'reference' => $investor->reference,
                'deed_ratio' => $investor->deed_ratio,
                'opening_balance' => $openingBalance,
            ] : null,
            'ledger' => $ledger,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'summary' => [
                'total_entries' => count($ledger),
                'total_advance_paid' => $totalAdvancePaid,
                'total_adjustment' => $totalAdjustment,
                'final_balance' => $totalAdvancePaid - $totalAdjustment,
            ],
        ]);
    }

    /**
     * Display the sector ledger report — a unified timeline of all
     * sector investments, monthly sector profits, and profit adjustments.
     */
    public function sectorLedger(Request $request): Response
    {
        $sectors = Sector::orderBy('name')->get(['id', 'name']);

        $selectedId = $request->get('sector_id');
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        $ledger = [];
        $sector = null;
        $openingBalance = 0;
        $openingProfitDue = 0;

        if ($selectedId) {
            $sector = Sector::with(['dueLedger', 'profitDueLedger'])->find($selectedId);

            if ($sector) {
                $openingBalance = (float) ($sector->dueLedger?->due ?? 0);
                $openingProfitDue = (float) ($sector->profitDueLedger?->due ?? 0);

                // 1. Sector investments (capital add/withdraw)
                $invQuery = SectorInvestment::where('sector_id', $selectedId)
                    ->with('creator:id,username');
                if ($dateFrom) {
                    $invQuery->where('transaction_date', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $invQuery->where('transaction_date', '<=', $dateTo);
                }
                $investments = $invQuery->orderBy('transaction_date')->get();

                foreach ($investments as $inv) {
                    $signed = $inv->signedAmount();
                    $ledger[] = [
                        'date' => $inv->transaction_date?->format('Y-m-d'),
                        'type' => 'capital',
                        'subtype' => $inv->type->value,
                        'description' => $inv->type->value === 'add' ? 'Capital Added' : 'Capital Withdrawn',
                        'amount' => $signed,
                        'amount_display' => abs($signed),
                        'is_positive' => $signed > 0,
                        'remarks' => $inv->remarks,
                        'created_by' => $inv->creator?->username ?? '—',
                    ];
                }

                // 2. Monthly sector profits (estimated vs actual + variance)
                $profitQuery = MonthlySectorProfit::where('sector_id', $selectedId);
                if ($dateFrom) {
                    $profitQuery->where('profit_month', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $profitQuery->where('profit_month', '<=', $dateTo);
                }
                $profits = $profitQuery->orderBy('profit_month')->get();

                foreach ($profits as $p) {
                    $adv = (float) $p->estimated_profit - (float) $p->actual_profit;

                    $ledger[] = [
                        'date' => $p->profit_month,
                        'type' => 'profit',
                        'subtype' => 'estimated',
                        'description' => "Disbursed Profit — {$p->status->label()}",
                        'amount' => (float) $p->estimated_profit,
                        'amount_display' => (float) $p->estimated_profit,
                        'is_positive' => true,
                        'remarks' => 'Disbursed (advance) profit for the sector',
                        'created_by' => $p->creator?->username ?? '—',
                    ];

                    if ((float) $p->actual_profit > 0) {
                        $ledger[] = [
                            'date' => $p->profit_month,
                            'type' => 'profit',
                            'subtype' => 'actual',
                            'description' => 'Actual Profit',
                            'amount' => (float) $p->actual_profit,
                            'amount_display' => (float) $p->actual_profit,
                            'is_positive' => true,
                            'remarks' => 'Realized sector profit',
                            'created_by' => '—',
                        ];
                    }

                    if ($adv != 0) {
                        $ledger[] = [
                            'date' => $p->profit_month,
                            'type' => 'variance',
                            'subtype' => 'advance_diff',
                            'description' => 'Adv. Profit (Disbursed − Actual)',
                            'amount' => -$adv,
                            'amount_display' => abs($adv),
                            'is_positive' => $adv < 0,
                            'remarks' => $adv > 0 ? 'Over-paid in advance' : 'Under-paid',
                            'created_by' => '—',
                        ];
                    }
                }

                // 3. Profit adjustments targeting this sector
                $adjQuery = ProfitAdjustment::where('sector_id', $selectedId);
                if ($dateFrom) {
                    $adjQuery->where('transaction_date', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $adjQuery->where('transaction_date', '<=', $dateTo);
                }
                $adjustments = $adjQuery->orderBy('transaction_date')->get();

                foreach ($adjustments as $adj) {
                    $ledger[] = [
                        'date' => $adj->transaction_date?->format('Y-m-d'),
                        'type' => 'adjustment',
                        'subtype' => $adj->type->value,
                        'description' => "{$adj->type->label()} Adjustment",
                        'amount' => -(float) $adj->amount,
                        'amount_display' => (float) $adj->amount,
                        'is_positive' => false,
                        'remarks' => $adj->remarks,
                        'created_by' => $adj->creator?->username ?? '—',
                    ];
                }

                // Sort by date
                usort($ledger, fn ($a, $b) => strcmp($a['date'], $b['date']));

                // Compute running balance
                $running = 0;
                foreach ($ledger as &$entry) {
                    $running += $entry['amount'];
                    $entry['running_balance'] = $running;
                }
                unset($entry);
            }
        }

        return Inertia::render('Reports/SectorLedger', [
            'sectors' => $sectors->map(fn (Sector $s) => [
                'id' => $s->id,
                'name' => $s->name,
            ]),
            'selectedId' => (int) $selectedId,
            'sector' => $sector ? [
                'id' => $sector->id,
                'name' => $sector->name,
                'opening_balance' => $openingBalance,
                'opening_profit_due' => $openingProfitDue,
            ] : null,
            'ledger' => $ledger,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'summary' => [
                'total_entries' => count($ledger),
                'total_inflow' => array_sum(array_map(fn ($e) => $e['amount'] > 0 ? $e['amount'] : 0, $ledger)),
                'total_outflow' => abs(array_sum(array_map(fn ($e) => $e['amount'] < 0 ? $e['amount'] : 0, $ledger))),
                'net_balance' => array_sum(array_map(fn ($e) => $e['amount'], $ledger)),
            ],
        ]);
    }

    /**
     * Display the M/Y (director) ledger report — a unified timeline of all
     * director transactions and M/Y profit from monthly summaries.
     */
    public function myLedger(Request $request): Response
    {
        $directors = Director::orderByDesc('is_my')->orderBy('name')->get(['id', 'name', 'is_my']);

        $selectedId = $request->get('director_id');
        $dateFrom = $request->get('date_from');
        $dateTo = $request->get('date_to');

        $ledger = [];
        $director = null;
        $openingDue = 0;

        if ($selectedId) {
            $director = Director::with('dueLedger')->find($selectedId);

            if ($director) {
                $openingDue = (float) ($director->dueLedger?->due ?? 0);

                // 1. Director transactions (withdraw / return)
                $txQuery = DirectorTransaction::where('director_id', $selectedId)
                    ->with('creator:id,username');
                if ($dateFrom) {
                    $txQuery->where('transaction_date', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $txQuery->where('transaction_date', '<=', $dateTo);
                }
                $transactions = $txQuery->orderBy('transaction_date')->get();

                foreach ($transactions as $tx) {
                    $signed = $tx->signedAmount();
                    $ledger[] = [
                        'date' => $tx->transaction_date?->format('Y-m-d'),
                        'type' => 'transaction',
                        'subtype' => $tx->type->value,
                        'description' => $tx->type->value === 'withdraw' ? 'M/Y Withdrawal' : 'M/Y Return',
                        'amount' => $signed,
                        'amount_display' => abs($signed),
                        'is_positive' => $signed > 0,
                        'remarks' => $tx->remarks,
                        'created_by' => $tx->creator?->username ?? '—',
                    ];
                }

                // 2. M/Y profit from monthly summaries (AG184)
                $summaryQuery = MonthlyProfitSummary::query();
                if ($dateFrom) {
                    $summaryQuery->where('profit_month', '>=', $dateFrom);
                }
                if ($dateTo) {
                    $summaryQuery->where('profit_month', '<=', $dateTo);
                }
                $summaries = $summaryQuery->orderBy('profit_month')->get();

                foreach ($summaries as $summary) {
                    if ((float) $summary->my_profit != 0) {
                        $ledger[] = [
                            'date' => $summary->profit_month,
                            'type' => 'profit',
                            'subtype' => 'my_profit',
                            'description' => 'M/Y Profit',
                            'amount' => (float) $summary->my_profit,
                            'amount_display' => (float) $summary->my_profit,
                            'is_positive' => true,
                            'remarks' => 'Actual: '.(float) $summary->total_actual_profit,
                            'created_by' => '—',
                        ];
                    }
                }

                // Sort by date
                usort($ledger, fn ($a, $b) => strcmp($a['date'], $b['date']));

                // Compute running balance
                $running = 0;
                foreach ($ledger as &$entry) {
                    $running += $entry['amount'];
                    $entry['running_balance'] = $running;
                }
                unset($entry);
            }
        }

        return Inertia::render('Reports/MYLedger', [
            'directors' => $directors->map(fn (Director $d) => [
                'id' => $d->id,
                'name' => $d->name,
                'is_my' => (bool) $d->is_my,
            ]),
            'selectedId' => (int) $selectedId,
            'director' => $director ? [
                'id' => $director->id,
                'name' => $director->name,
                'is_my' => (bool) $director->is_my,
                'opening_due' => $openingDue,
            ] : null,
            'ledger' => $ledger,
            'filters' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
            'summary' => [
                'total_entries' => count($ledger),
                'total_inflow' => array_sum(array_map(fn ($e) => $e['amount'] > 0 ? $e['amount'] : 0, $ledger)),
                'total_outflow' => abs(array_sum(array_map(fn ($e) => $e['amount'] < 0 ? $e['amount'] : 0, $ledger))),
                'net_balance' => array_sum(array_map(fn ($e) => $e['amount'], $ledger)),
            ],
        ]);
    }

    /**
     * Display the Investment Profit Report — the month's profit
     * distribution across investors (the legacy Profit Disbursement
     * columns), with an optional Deed % filter.
     */
    public function investmentProfit(Request $request): Response
    {
        $month = $request->get('month', date('Y-m-01'));
        $month = date('Y-m-01', strtotime($month));
        $tierFilter = $request->get('tier', 'all');

        // Load profit details for this month (Sl order = investor id)
        $detailsQuery = InvestorMonthlyProfitDetail::where('profit_month', $month)
            ->with('investor:id,name,reference,deed_ratio')
            ->orderBy('investor_id');

        if ($tierFilter !== 'all') {
            $detailsQuery->where('deed_ratio', $tierFilter);
        }

        $details = $detailsQuery->get();

        // Load monthly summary for totals
        $summary = MonthlyProfitSummary::find($month);

        // Build the comparative grid — legacy Profit Disbursement columns
        $grid = $details->map(fn ($d) => [
            'investor_id' => $d->investor_id,
            'name' => $d->investor?->name ?? '—',
            'reference' => $d->investor?->reference,
            'deed_ratio' => $d->investor?->deed_ratio ?? $d->deed_ratio,
            'investment' => (float) $d->investment,                 // Inv (c)
            'investment_ratio' => (float) $d->investment_ratio,     // Inv Ratio (d)
            'primary_profit_share' => (float) $d->primary_profit_share, // Disbursement Profit (e)
            'actual_profit_at_full' => (float) $d->actual_profit_at_full, // Actual Profit (f)
            'actual_profit_due' => (float) $d->actual_profit_due,   // Profit as per deed % (h)
            'advance_difference' => (float) $d->advance_difference, // Advance Paid (i)
        ])->all();

        return Inertia::render('Reports/InvestmentProfit', [
            'month' => $month,
            'monthLabel' => date('F, Y', strtotime($month)),
            'grid' => $grid,
            'totals' => [
                'investment' => (float) ($summary->total_mudaraba_investment ?? 0),   // C
                'total_estimated' => (float) ($summary->total_estimated_profit ?? 0), // a
                'total_actual' => (float) ($summary->total_actual_profit ?? 0),       // b
                'profit_due' => (float) ($summary->total_investor_profit_due ?? 0),   // Σ h
                'advance_diff' => (float) ($summary->total_investor_advance_diff ?? 0), // Σ i
                'my_profit' => (float) ($summary->my_profit ?? 0),
                'investor_count' => $summary ? (int) $summary->active_investor_count : count($grid),
            ],
            'tierFilter' => $tierFilter,
            'hasData' => count($grid) > 0,
        ]);
    }
}
