<?php

namespace App\Services;

use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\InvestorMonthlyProfitDetail;
use App\Models\MonthlyProfitSummary;
use App\Models\MonthlySectorProfit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * ProfitCalculatorService — the monthly profit distribution engine.
 *
 * This service reproduces the legacy PHP app's SectorProfit::CreateData()
 * exactly: same inputs, same formulas, same rounding.
 *
 * === The legacy rules ===
 *
 * INPUTS (per sector, for month M)
 *   est_s = Disbursed Profit ("estimated" in the database)
 *   act_s = Actual Profit
 *   adv_s = est_s − act_s   (the sector's Adv. Profit)
 *   a = Σ est_s             (total Disbursed Profit)
 *   b = Σ act_s             (total Actual Profit)
 *
 * ELIGIBILITY
 *   Every investor with start_profit_month <= M <= end_profit_month
 *   (NULL = open-ended) and status = 'active' gets a row — including
 *   investors whose net investment is zero (their row is all zeros).
 *
 * INVESTMENT BASIS (c)
 *   c_i = Σ (amount if type = 'add' else −amount) over investment
 *         transactions of investor i with transaction_month <= M.
 *   This is a historical value — NOT the investor's current balance.
 *   The denominator C = Σ c_i over ELIGIBLE investors only.
 *
 * PER-INVESTOR FORMULAS (legacy column letters)
 *   d = c_i ÷ C                              (Inv Ratio)
 *   e = a × d                                (Disbursement Profit)
 *   f = b × d if b > 0, otherwise 0          (Actual Profit)
 *   g = investor's deed ratio as a %         (Deed %)
 *   h = round(f × g ÷ 100)                   (Profit as per deed % — whole taka)
 *   i = round(e − h)                         (Advance Paid — whole taka)
 *   M/Y = b − Σ h                            (the company's share)
 *
 * ROUNDING
 *   1. h and i are rounded to 0 decimal places with PHP round()
 *      (half away from zero): round(4062.5) = 4063, round(-1231.15) = -1231.
 *   2. e and f are never rounded in the calculation; the database's
 *      decimal(20,2) columns keep two decimals.
 *   3. Every value is computed from full-precision intermediates — never
 *      from the stored 6-decimal ratio.
 */
class ProfitCalculatorService
{
    public function __construct(
        private readonly LedgerUpdateService $ledgerUpdateService,
    ) {}

    /**
     * Calculate and store investor profit details for a given month,
     * exactly like the legacy PHP app.
     *
     * @param  string  $profitMonth  'YYYY-MM-DD' (1st of month)
     * @param  int  $userId  The user triggering the calculation
     * @return array{summary: array, details_count: int}
     */
    public function calculate(
        string $profitMonth,
        int $userId,
    ): array {
        $batchUuid = Str::uuid()->toString();

        // ── Monthly inputs: a = Σ est_s, b = Σ act_s ─────────────────────
        $sectorProfits = MonthlySectorProfit::forMonth($profitMonth)->get();

        if ($sectorProfits->isEmpty()) {
            throw new \RuntimeException("No sector profits found for month {$profitMonth}");
        }

        $totalEstimated = $sectorProfits->sum(fn ($s) => (float) $s->estimated_profit); // a
        $totalActual = $sectorProfits->sum(fn ($s) => (float) $s->actual_profit);       // b

        // ── Eligible investors (NULL month bound = open-ended) ───────────
        $investors = Investor::where('status', 'active')
            ->where(function ($q) use ($profitMonth) {
                $q->whereNull('start_profit_month')
                    ->orWhere('start_profit_month', '<=', $profitMonth);
            })
            ->where(function ($q) use ($profitMonth) {
                $q->whereNull('end_profit_month')
                    ->orWhere('end_profit_month', '>=', $profitMonth);
            })
            ->orderBy('id')
            ->get();

        if ($investors->isEmpty()) {
            throw new \RuntimeException('No active investors found for profit calculation');
        }

        // ── Net investment up to and including the month (c_i) ───────────
        // Historical value from investment_transactions — NOT the current
        // due-ledger balance. One grouped query for all eligible investors.
        $investmentsByInvestor = InvestmentTransaction::query()
            ->whereIn('investor_id', $investors->pluck('id'))
            ->tillMonth($profitMonth)
            ->get()
            ->groupBy(fn (InvestmentTransaction $tx) => (int) $tx->investor_id)
            ->map(fn ($txs) => (float) $txs->sum(fn (InvestmentTransaction $tx) => $tx->signedAmount()));

        $investorInvestment = [];
        $totalInvestment = 0.0; // C = Σ c_i over eligible investors only

        foreach ($investors as $investor) {
            $c = $investmentsByInvestor->get($investor->id, 0.0);
            $investorInvestment[$investor->id] = $c;
            $totalInvestment += $c;
        }

        if ($totalInvestment <= 0) {
            throw new \RuntimeException(
                'Total investment is zero — no investment transactions found for the eligible '
                .'investors up to '.$profitMonth.'. Record each investor\'s capital as investment '
                .'transactions (Investment page, or Opening Balances which create them '
                .'automatically; mudaraba:backfill-opening-transactions fixes existing balances) '
                .'before finalizing.'
            );
        }

        // ── Per-investor distribution (legacy columns e, f, g, h, i) ─────
        $details = [];
        $sumOfFinalProfit = 0; // Σ h

        foreach ($investors as $investor) {
            $c = $investorInvestment[$investor->id];

            // Full-precision intermediates — never the stored 6-decimal ratio
            $ratio = $c / $totalInvestment;                            // d
            $estimatedDisbursement = $totalEstimated * $ratio;          // e
            $actualShare = $totalActual > 0 ? $totalActual * $ratio : 0; // f
            $deedRatio = (float) $investor->deed_ratio;                 // g

            $profitActual = round($actualShare * $deedRatio / 100);      // h — whole taka
            $advancePaid = round($estimatedDisbursement - $profitActual); // i — whole taka

            $sumOfFinalProfit += $profitActual;

            $details[] = [
                'profit_month' => $profitMonth,
                'transaction_date' => now(),
                'investor_id' => $investor->id,
                'investment' => $c,
                'investment_ratio' => $ratio,
                'primary_profit_share' => $estimatedDisbursement,
                'actual_profit_at_full' => $actualShare,
                'deed_ratio' => $deedRatio,
                'actual_profit_due' => $profitActual,
                'advance_difference' => $advancePaid,
                'batch_uuid' => $batchUuid,
                'created_by' => $userId,
                'created_at' => now(),
            ];
        }

        // ── M/Y profit = b − Σ h ─────────────────────────────────────────
        $myProfit = $totalActual - $sumOfFinalProfit;

        // Rollback old ledger entries BEFORE deleting old details (re-finalize pattern)
        $this->ledgerUpdateService->rollback($profitMonth);

        // Write the distribution in a transaction
        DB::transaction(function () use (
            $profitMonth, $details, $userId,
            $totalEstimated, $totalActual, $totalInvestment,
            $sumOfFinalProfit, $myProfit,
        ) {
            InvestorMonthlyProfitDetail::where('profit_month', $profitMonth)->delete();
            InvestorMonthlyProfitDetail::insert($details);

            DB::table('monthly_profit_summary')->updateOrInsert(
                ['profit_month' => $profitMonth],
                [
                    'transaction_date' => now(),
                    'total_estimated_profit' => $totalEstimated,
                    'total_actual_profit' => $totalActual,
                    'total_advance_difference' => $totalEstimated - $totalActual, // sectors' total Adv. Profit
                    'total_investor_profit_due' => $sumOfFinalProfit,             // Σ h
                    'total_investor_advance_diff' => round(array_sum(array_column($details, 'advance_difference')), 2), // Σ i
                    'my_profit' => $myProfit,
                    'total_mudaraba_investment' => $totalInvestment,
                    'active_investor_count' => count($details),
                    'status' => 'finalized',
                    'finalized_by' => $userId,
                    'finalized_at' => now(),
                    'updated_at' => now(),
                ],
            );
        });

        // Update due ledgers (investor profit, sector profit, M/Y)
        $this->ledgerUpdateService->apply($profitMonth, $myProfit);

        Log::info('Profit calculation completed (legacy distribution rules)', [
            'month' => $profitMonth,
            'investors' => count($details),
            'total_estimated' => $totalEstimated,
            'total_actual' => $totalActual,
            'total_investment' => $totalInvestment,
            'total_due' => $sumOfFinalProfit,
            'my_profit' => $myProfit,
            'batch_uuid' => $batchUuid,
        ]);

        // Audit log: a single 'reconcile' action representing the entire
        // batch of N investor_monthly_profit_details rows that were
        // (re)computed. The individual rows also log their own 'create'
        // events via the Auditable trait, but this entry is the
        // user-intent-level record ("M/Y reconciled month X" — one row
        // per month per user action, regardless of investor count).
        $summaryModel = new MonthlyProfitSummary;
        $summaryModel->profit_month = $profitMonth;
        $summaryModel->exists = true; // tell Eloquent this is an existing row
        $summaryModel->setRawAttributes(['profit_month' => $profitMonth]);

        AuditService::log(
            action: AuditService::ACTION_RECONCILE,
            model: $summaryModel,
            before: null,
            after: [
                'profit_month' => $profitMonth,
                'batch_uuid' => $batchUuid,
                'investor_count' => count($details),
                'total_estimated' => $totalEstimated,
                'total_actual' => $totalActual,
                'total_investment' => $totalInvestment,
                'total_investor_profit_due' => $sumOfFinalProfit,
                'my_profit' => $myProfit,
            ],
            userId: $userId,
        );

        return [
            'summary' => [
                'total_estimated' => $totalEstimated,
                'total_actual' => $totalActual,
                'total_variance' => $totalEstimated - $totalActual,
                'total_investment' => $totalInvestment,
                'total_investor_due' => $sumOfFinalProfit,
                'total_advance_diff' => round(array_sum(array_column($details, 'advance_difference')), 2),
                'my_profit' => $myProfit,
            ],
            'details_count' => count($details),
        ];
    }
}
