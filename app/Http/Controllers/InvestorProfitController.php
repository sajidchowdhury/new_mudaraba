<?php

namespace App\Http\Controllers;

use App\Models\InvestorMonthlyProfitDetail;
use App\Models\MonthlyProfitSummary;
use App\Models\MonthlySectorProfit;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class InvestorProfitController extends Controller
{
    /**
     * Display the investor profit grid for a given month — the legacy
     * "Profit Disbursement" report.
     *
     * Shows one row per eligible investor (legacy columns: Disbursement
     * Profit, Actual Profit, Deed %, Profit as per deed %, Advance Paid),
     * the totals row, and the Receivable / Payable block computed from the
     * month's sector profit rows.
     */
    public function index(Request $request): Response
    {
        $month = $request->get('month', date('Y-m-01'));
        $month = date('Y-m-01', strtotime($month));

        // Load investor profit details for this month (Sl order = investor id)
        $details = InvestorMonthlyProfitDetail::where('profit_month', $month)
            ->with('investor:id,name,reference,deed_ratio')
            ->orderBy('investor_id')
            ->get();

        // Load monthly summary
        $summary = MonthlyProfitSummary::find($month);

        // Build the grid data — legacy "Profit Disbursement" columns
        $grid = $details->map(fn ($d) => [
            'investor_id' => $d->investor_id,
            'investor_name' => $d->investor?->name ?? '—',
            'reference' => $d->investor?->reference,
            'deed_ratio' => $d->investor?->deed_ratio ?? $d->deed_ratio,
            // Inv (c) — net investment up to the month
            'investment' => (float) $d->investment,
            // Inv Ratio (d)
            'investment_ratio' => (float) $d->investment_ratio,
            // Disbursement Profit (e)
            'primary_profit_share' => (float) $d->primary_profit_share,
            // Actual Profit (f)
            'actual_profit_at_full' => (float) $d->actual_profit_at_full,
            // Deed % (g)
            'deed_ratio_applied' => (float) $d->deed_ratio,
            // Profit as per deed % (h)
            'actual_profit_due' => (float) $d->actual_profit_due,
            // Advance Paid (i) — positive = investor took an advance,
            // negative = investor is still owed
            'advance_difference' => (float) $d->advance_difference,
        ]);

        // Build the totals row (legacy: Σc, Σe, Σf, Σh, Σi + M/Y)
        $totals = $summary ? [
            'total_estimated' => (float) $summary->total_estimated_profit,        // a
            'total_actual' => (float) $summary->total_actual_profit,              // b
            'total_investment' => (float) $summary->total_mudaraba_investment,    // C
            'total_profit_due' => (float) $summary->total_investor_profit_due,    // Σ h
            'total_advance_diff' => (float) $summary->total_investor_advance_diff, // Σ i
            'my_profit' => (float) $summary->my_profit,                           // M/Y
            'active_investor_count' => (int) $summary->active_investor_count,
            'status' => $summary->status->value,
        ] : null;

        // Receivable / Payable block — from the month's sector profit rows:
        //   receivable = sectors where (act − est) < 0, amount = |act − est|
        //   payable    = sectors where (act − est) > 0, amount = act − est
        // The two lists are not netted against each other; sectors with
        // est = act appear in neither list.
        $receivable = [];
        $payable = [];
        foreach (MonthlySectorProfit::forMonth($month)->with('sector:id,name')->get() as $sp) {
            $diff = (float) $sp->actual_profit - (float) $sp->estimated_profit;
            if ($diff < 0) {
                $receivable[] = ['name' => $sp->sector?->name ?? '—', 'amount' => abs($diff)];
            } elseif ($diff > 0) {
                $payable[] = ['name' => $sp->sector?->name ?? '—', 'amount' => $diff];
            }
        }

        $myAmount = (float) ($summary->my_profit ?? 0);
        $receivableBlock = [
            'items' => $receivable,
            'my_amount' => $myAmount,
            'total' => $myAmount + array_sum(array_column($receivable, 'amount')),
        ];
        $payableBlock = [
            'items' => $payable,
            'total' => array_sum(array_column($payable, 'amount')),
        ];

        $isCalculated = $details->isNotEmpty() && $summary !== null;

        return Inertia::render('InvestorProfit/Index', [
            'month' => $month,
            'monthLabel' => date('F, Y', strtotime($month)),
            'grid' => $grid,
            'totals' => $totals,
            'receivable' => $receivableBlock,
            'payable' => $payableBlock,
            'isCalculated' => $isCalculated,
            'canEdit' => $request->user()?->isSuperadmin() || $request->user()?->canEdit('profit.investor') ?? false,
        ]);
    }
}
