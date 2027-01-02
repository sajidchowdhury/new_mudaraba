<?php

namespace App\Console\Commands;

use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Services\OpeningBalanceService;
use Illuminate\Console\Command;

/**
 * Backfill opening-capital investment transactions for investors whose
 * balances were entered directly through the Opening Balances page before
 * it started writing transactions.
 *
 * The profit distribution engine computes each investor's investment from
 * investment_transactions up to the month (legacy parity) — investors whose
 * capital exists only as a due-ledger row participate with investment zero,
 * and a month with no transaction-backed capital at all cannot be finalized.
 *
 * This command creates one balancing 'add' transaction per affected investor
 * (transaction month = investor's start_profit_month, or the current month),
 * keeping the cumulative ledger unchanged. Investors that already have any
 * capital transactions are left untouched.
 */
class BackfillOpeningTransactionsCommand extends Command
{
    protected $signature = 'mudaraba:backfill-opening-transactions
        {--month= : Force the transaction month for all created rows (Y-m-d, defaults to each investor\'s start_profit_month or the current month)}
        {--dry-run : Show what would be created without writing anything}';

    protected $description = 'Create investment transactions for investor opening balances that have none (keeps the profit engine\'s till-month basis consistent)';

    public function handle(OpeningBalanceService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $forcedMonth = $this->option('month') !== null
            ? date('Y-m-01', strtotime((string) $this->option('month')))
            : null;

        $investors = Investor::with('dueLedger')->orderBy('id')->get();

        $created = 0;
        $skippedWithTransactions = 0;
        $skippedZeroBalance = 0;

        foreach ($investors as $investor) {
            $hasTransactions = InvestmentTransaction::where('investor_id', $investor->id)->exists();

            if ($hasTransactions) {
                $skippedWithTransactions++;

                continue;
            }

            $target = (float) ($investor->dueLedger?->due ?? 0);

            if ($target == 0.0) {
                $skippedZeroBalance++;

                continue;
            }

            $month = $forcedMonth
                ?? $investor->start_profit_month?->format('Y-m-d')
                ?? date('Y-m-01');

            if ($dryRun) {
                $this->line("would create: {$investor->investor_code} {$investor->name} — add {$target} @ {$month}");
                $created++;

                continue;
            }

            $service->reconcileInvestorCapital($investor, $target, $month, null);
            $this->line("created: {$investor->investor_code} {$investor->name} — add {$target} @ {$month}");
            $created++;
        }

        $this->newLine();
        $this->info('Summary:');
        $this->line("  transactions created/queued : {$created}");
        $this->line("  skipped (has transactions)  : {$skippedWithTransactions}");
        $this->line("  skipped (zero balance)      : {$skippedZeroBalance}");

        if ($dryRun) {
            $this->comment('Dry run — nothing was written. Run without --dry-run to apply.');
        }

        return self::SUCCESS;
    }
}
