<?php

use App\Models\Investor;
use Database\Seeders\December2026Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The canonical December 2026 reference figures — 163 investors, 16
 * sectors, 161 opening investment transactions, 15 sector investments and
 * BDT 165,483,500 reconciled on both sides. These literals are pinned on
 * purpose: this is the user-verified business state, and if the data file
 * ever drifts from it, this test must fail loudly.
 */
it('the December 2026 data file holds the canonical reference numbers', function () {
    $data = json_decode(
        file_get_contents(database_path('seeders/december_2026_data.json')), true
    );

    expect($data['investors'])->toHaveCount(163)
        ->and($data['sectors'])->toHaveCount(16)
        // Two investors carry no opening balance (i84, i152) → 161 transactions.
        ->and(count(array_filter($data['investors'], fn ($i) => $i['amount'] > 0)))->toBe(161)
        // One sector carries no allocation (s14) → 15 sector investments.
        ->and(count(array_filter($data['sectors'], fn ($s) => $s['amount'] > 0)))->toBe(15)
        ->and((int) array_sum(array_column($data['investors'], 'amount')))->toBe(165483500)
        ->and((int) array_sum(array_column($data['sectors'], 'amount')))->toBe(165483500);
});

it('seeds a fresh database to exactly the canonical December 2026 figures', function () {
    $this->seed(December2026Seeder::class);

    expect(Investor::count())->toBe(163)
        ->and(DB::table('sectors')->count())->toBe(16)
        ->and(DB::table('investment_transactions')->count())->toBe(161)
        ->and(DB::table('sector_investments')->count())->toBe(15)
        ->and((int) DB::table('investment_transactions')->sum('amount'))->toBe(165483500)
        ->and((int) DB::table('sector_investments')->sum('amount'))->toBe(165483500)
        ->and((int) DB::table('investor_due_ledger')->sum('due'))->toBe(165483500)
        ->and((int) DB::table('sector_due_ledger')->sum('due'))->toBe(165483500)
        // Investors and sectors reconcile — Cash in Hand is 0.
        ->and((int) DB::table('investor_due_ledger')->sum('due'))->toBe((int) DB::table('sector_due_ledger')->sum('due'));
});
