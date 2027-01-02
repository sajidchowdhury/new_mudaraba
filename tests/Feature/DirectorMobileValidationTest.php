<?php

use App\Models\Director;

/*
 * New Director page — mobile number is mandatory (frontend + backend).
 * Existing director records are untouched: nothing is migrated, and older
 * rows keep loading; the rule only gates new write submissions.
 */

it('rejects creating a director without a mobile number', function () {
    actingAsSuperadmin();

    $this->post(route('directors.store'), [
        'name' => 'Director Without Mobile',
    ])->assertInvalid(['mobile']);

    expect(Director::count())->toBe(0);
});

it('rejects updating a director when the mobile is cleared', function () {
    actingAsSuperadmin();
    $director = Director::create(['name' => 'Old Director', 'mobile' => '01712345678']);

    $this->put(route('directors.update', $director), [
        'name' => 'Old Director',
        'mobile' => '',
    ])->assertInvalid(['mobile']);
});

it('creates a director with a mobile number', function () {
    actingAsSuperadmin();

    $this->post(route('directors.store'), [
        'name' => 'Director With Mobile',
        'mobile' => '01712345678',
    ])->assertRedirect(route('directors.show', Director::first()));

    expect(Director::first()->mobile)->toBe('01712345678');
});

it('keeps existing director records readable with no migration', function () {
    actingAsSuperadmin();
    $director = Director::create(['name' => 'Legacy Director']); // pre-rule record, no mobile

    // Existing records are unaffected — they still load and render.
    $this->get(route('directors.show', $director))->assertOk();
    $this->get(route('directors.index'))->assertOk();

    expect($director->fresh()->mobile)->toBeNull();
});
