<?php

namespace App\Services;

use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\InvestorDueLedger;
use Illuminate\Support\Facades\Log;

/**
 * OpeningBalanceService — keeps investor opening capital transaction-backed.
 *
 * The profit distribution engine (legacy parity) computes each investor's
 * investment as the signed sum of their investment_transactions up to the
 * month — the investor_due_ledger is NOT read. Opening balances therefore
 * must be representable as transactions, otherwise the month finalizes with
 * "Total investment is zero".
 *
 * reconcileInvestorCapital() adjusts an investor's capital so that:
 *   Σ signedAmount(transactions) == cumulative ledger == target
 *
 * It creates a balancing transaction (add/withdraw) for the difference
 * between the target and the current transaction sum, then pins the
 * cumulative ledger to the target (healing ledgers that were previously
 * written directly by the old opening-balance flow). Monthly due tables
 * are updated via the DueManager pattern (delta += on the given month).
 */
class OpeningBalanceService
{
    /**
     * Reconcile an investor's capital ledger to the target value.
     *
     * @param  Investor  $investor  The investor to reconcile
     * @param  float  $target  The absolute opening capital value
     * @param  string|null  $month  Transaction month ('Y-m-d'); defaults to the
     *                              investor's start_profit_month, else the current month
     * @param  int|null  $userId  Acting user (for created_by + audit)
     * @return string 'in_sync' | 'created_add' | 'created_withdraw'
     */
    public function reconcileInvestorCapital(
        Investor $investor,
        float $target,
        ?string $month = null,
        ?int $userId = null,
    ): string {
        // Σ signed amounts of all (non-trashed) capital transactions so far
        $txSum = (float) InvestmentTransaction::where('investor_id', $investor->id)
            ->get()
            ->sum(fn (InvestmentTransaction $tx) => $tx->signedAmount());

        $delta = round($target - $txSum, 2);

        if ($delta != 0.0) {
            $month = $month ?? $investor->start_profit_month?->format('Y-m-d') ?? date('Y-m-01');

            $tx = InvestmentTransaction::create([
                'investor_id' => $investor->id,
                'amount' => abs($delta),
                'type' => $delta > 0 ? 'add' : 'withdraw',
                'transaction_month' => $month,
                'transaction_date' => $month,
                'remarks' => 'Opening balance reconciliation',
                'created_by' => $userId,
            ]);

            // Monthly due table += delta; cumulative += delta via the
            // standard DueManager pattern (same as the Investment page).
            $tx->updateDue($investor->id, $tx->signedAmount(), $month);
        }

        // Pin the cumulative ledger to the target — heals ledgers that the
        // old opening-balance flow wrote directly without transactions.
        // When delta == 0 this is the only correction needed (txSum == target).
        InvestorDueLedger::updateOrCreate(
            ['investor_id' => $investor->id],
            ['due' => $target, 'updated_at' => now()],
        );

        $result = $delta > 0 ? 'created_add' : ($delta < 0 ? 'created_withdraw' : 'in_sync');

        Log::info('Opening balance capital reconciled', [
            'investor_id' => $investor->id,
            'investor_code' => $investor->investor_code,
            'target' => $target,
            'delta' => $delta,
            'result' => $result,
            'user_id' => $userId,
        ]);

        return $result;
    }
}
