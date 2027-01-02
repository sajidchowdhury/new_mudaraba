<?php

use App\Models\Investor;

/* -------------------------------------------------------
 * Investor::normalizeCode
 * ----------------------------------------------------- */

it('normalizes i-format variants to the canonical code', function () {
    expect(Investor::normalizeCode('i01'))->toBe('i01')
        ->and(Investor::normalizeCode('I07'))->toBe('i07')
        ->and(Investor::normalizeCode('i 7'))->toBe('i07')
        ->and(Investor::normalizeCode('i7'))->toBe('i07')
        ->and(Investor::normalizeCode('7'))->toBe('i07')
        ->and(Investor::normalizeCode('i101'))->toBe('i101');
});

it('rejects blank or unrecognizable investor codes', function () {
    expect(Investor::normalizeCode(null))->toBeNull()
        ->and(Investor::normalizeCode(''))->toBeNull()
        ->and(Investor::normalizeCode('   '))->toBeNull()
        ->and(Investor::normalizeCode('abc'))->toBeNull()
        ->and(Investor::normalizeCode('i'))->toBeNull()
        ->and(Investor::normalizeCode('i0'))->toBeNull()
        ->and(Investor::normalizeCode('i00'))->toBeNull()
        ->and(Investor::normalizeCode('x07'))->toBeNull();
});

/* -------------------------------------------------------
 * Investor::nextCode
 * ----------------------------------------------------- */

it('starts numbering at i01 on an empty table', function () {
    expect(Investor::nextCode())->toBe('i01');
});

it('assigns the next sequential code from existing investors', function () {
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);
    makeInvestor(['investor_code' => 'i02', 'name' => 'Beta']);

    expect(Investor::nextCode())->toBe('i03');
});

it('auto-assigns a code on direct model creation (seeders, imports)', function () {
    // Seeders create investors without an explicit code — the creating hook
    // must cover them, since the column has no DB default.
    $a = Investor::create(['name' => 'Seeder Investor A', 'deed_ratio' => '100', 'status' => 'active']);
    $b = Investor::create(['name' => 'Seeder Investor B', 'deed_ratio' => '80', 'status' => 'active']);

    expect($a->investor_code)->toBe('i01')
        ->and($b->investor_code)->toBe('i02');
});

it('respects an explicit code on direct model creation', function () {
    $a = Investor::create(['investor_code' => 'i42', 'name' => 'Explicit Investor', 'deed_ratio' => '100', 'status' => 'active']);
    $b = Investor::create(['name' => 'Next Investor', 'deed_ratio' => '100', 'status' => 'active']);

    expect($a->investor_code)->toBe('i42')
        ->and($b->investor_code)->toBe('i43');
});

it('never reuses the code of a soft-deleted investor', function () {
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha'])
        ->delete();

    expect(Investor::nextCode())->toBe('i02');
});

/* -------------------------------------------------------
 * Create form + store route (investors.new)
 * ----------------------------------------------------- */

it('requires login to open the new-investor form', function () {
    $this->get(route('investors.new'))->assertRedirect(route('login'));
});

it('shows the next free ID as the create-form suggestion', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);

    $this->get(route('investors.new'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('nextCode', 'i02'));
});

it('auto-assigns the next free ID when none is given', function () {
    actingAsSuperadmin();

    $this->post(route('investors.store'), [
        'name' => 'Auto Coded Investor',
        'mobile' => '01712345678',
        'deed_ratio' => 100,
        'status' => 'active',
    ])->assertRedirect();

    expect(Investor::where('name', 'Auto Coded Investor')->first()->investor_code)->toBe('i01');
});

it('accepts a custom investor ID supplied by the user', function () {
    actingAsSuperadmin();

    $this->post(route('investors.store'), [
        'investor_code' => 'i7',
        'name' => 'Custom Coded Investor',
        'mobile' => '01812345678',
        'deed_ratio' => 100,
        'status' => 'active',
    ])->assertRedirect();

    // "i7" is canonicalized to "i07".
    expect(Investor::where('name', 'Custom Coded Investor')->first()->investor_code)->toBe('i07');
});

it('rejects a duplicate investor ID', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);

    $this->from(route('investors.new'))
        ->post(route('investors.store'), [
            'investor_code' => 'i01',
            'name' => 'Duplicate Code Investor',
            'deed_ratio' => 100,
            'status' => 'active',
        ])
        ->assertRedirect(route('investors.new'))
        ->assertSessionHasErrors('investor_code');

    expect(Investor::where('name', 'Duplicate Code Investor')->exists())->toBeFalse();
});

it('rejects an investor ID that is not in i-format', function () {
    actingAsSuperadmin();

    $this->post(route('investors.store'), [
        'investor_code' => 'investor-seven',
        'name' => 'Bad Code Investor',
        'deed_ratio' => 100,
        'status' => 'active',
    ])->assertSessionHasErrors('investor_code');
});
