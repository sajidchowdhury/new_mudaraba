<?php

use App\Models\Investor;

/*
 * New Investor page — mobile number is mandatory (frontend + backend).
 * The shared InvestorForm enforces it client-side; these tests are the
 * backend contract for create and update.
 */

it('rejects creating an investor without a mobile number', function () {
    actingAsSuperadmin();

    $this->post(route('investors.store'), [
        'name' => 'Investor Without Mobile',
        'deed_ratio' => 1,
        'status' => 'active',
    ])->assertInvalid(['mobile']);

    expect(Investor::count())->toBe(0);
});

it('rejects updating an investor when the mobile is cleared', function () {
    $user = actingAsSuperadmin();
    $investor = makeInvestor(['mobile' => '01712345678']);

    $this->put(route('investors.update', $investor), [
        'name' => $investor->name,
        'mobile' => '',
        'deed_ratio' => 100,
        'status' => 'active',
    ])->assertInvalid(['mobile']);
});

it('creates an investor with a mobile number', function () {
    actingAsSuperadmin();

    $this->post(route('investors.store'), [
        'name' => 'Investor With Mobile',
        'mobile' => '01712345678',
        'deed_ratio' => 1,
        'status' => 'active',
    ])->assertRedirect(route('investors.show', Investor::first()));

    expect(Investor::first()->mobile)->toBe('01712345678');
});

it('updates an investor keeping the mobile number', function () {
    $user = actingAsSuperadmin();
    $investor = makeInvestor(['mobile' => '01712345678']);

    $this->put(route('investors.update', $investor), [
        'name' => 'Renamed Investor',
        'mobile' => '01812345678',
        'deed_ratio' => 100,
        'status' => 'active',
    ])->assertRedirect(route('investors.show', $investor));

    expect($investor->fresh()->mobile)->toBe('01812345678');
});
