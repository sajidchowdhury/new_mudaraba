<?php

use App\Models\InvestmentTransaction;
use App\Models\Investor;
use Illuminate\Support\Facades\DB;

/*
 * Investment Management — the searchable investor dropdown / "Return"
 * relabel are presentation-only; the store/delete flow and its ledger
 * math must keep behaving exactly as before. These tests pin that.
 */

function investorBalance(int $investorId): float
{
    return (float) (Investor::find($investorId)?->dueLedger?->due ?? 0);
}

it('records an add transaction and updates the investor ledger', function () {
    actingAsSuperadmin();
    $investor = makeInvestor(['mobile' => '01712345678']);

    $this->post(route('investments.store'), [
        'investor_id' => $investor->id,
        'amount' => 5000,
        'type' => 'add',
        'transaction_month' => '2026-01-01',
        'transaction_date' => '2026-01-10',
        'remarks' => 'January deposit',
    ])->assertRedirect();

    $tx = InvestmentTransaction::where('investor_id', $investor->id)->first();

    expect($tx)->not->toBeNull()
        ->and((float) $tx->amount)->toBe(5000.0)
        ->and($tx->type->value)->toBe('add')
        ->and(investorBalance($investor->id))->toBe(5000.0)
        ->and((float) DB::table('investor_monthly_due')->where('investor_id', $investor->id)->value('due'))->toBe(5000.0);
});

it('records a withdraw (return) transaction and decreases the ledger', function () {
    actingAsSuperadmin();
    $investor = makeInvestor();

    $this->post(route('investments.store'), [
        'investor_id' => $investor->id,
        'amount' => 3000,
        'type' => 'add',
        'transaction_month' => '2026-01-01',
        'transaction_date' => '2026-01-05',
    ])->assertRedirect();

    $this->post(route('investments.store'), [
        'investor_id' => $investor->id,
        'amount' => 1000,
        'type' => 'withdraw',
        'transaction_month' => '2026-01-01',
        'transaction_date' => '2026-01-20',
    ])->assertRedirect();

    expect(investorBalance($investor->id))->toBe(2000.0);
});

it('serves the balance for the live preview endpoint', function () {
    actingAsSuperadmin();
    $investor = makeInvestor();

    $this->post(route('investments.store'), [
        'investor_id' => $investor->id,
        'amount' => 750.50,
        'type' => 'add',
        'transaction_month' => '2026-01-01',
        'transaction_date' => '2026-01-10',
    ])->assertRedirect();

    $this->get(route('investments.balance', $investor))
        ->assertOk()
        ->assertJson(['investor_id' => $investor->id, 'balance' => 750.5]);
});

it('filters the transaction list by investor and type', function () {
    actingAsSuperadmin();
    $one = makeInvestor();
    $two = makeInvestor();

    foreach ([[$one, 'add', 1000], [$one, 'withdraw', 500], [$two, 'add', 2000]] as [$inv, $type, $amount]) {
        $this->post(route('investments.store'), [
            'investor_id' => $inv->id,
            'amount' => $amount,
            'type' => $type,
            'transaction_month' => '2026-01-01',
            'transaction_date' => '2026-01-10',
        ]);
    }

    $response = $this->get(route('investments.index', ['investor_id' => $one->id, 'type' => 'withdraw']));

    $response->assertInertia(fn ($page) => $page
        ->where('transactions.total', 1)
        ->where('transactions.data.0.investor_id', $one->id)
        ->where('transactions.data.0.type', 'withdraw'));
});

it('lists investors for the searchable dropdown', function () {
    actingAsSuperadmin();
    makeInvestor(['name' => 'Kazi Afzal', 'reference' => 'Family']);
    makeInvestor();

    $this->get(route('investments.index'))->assertInertia(fn ($page) => $page
        ->has('investors', 2));
});
