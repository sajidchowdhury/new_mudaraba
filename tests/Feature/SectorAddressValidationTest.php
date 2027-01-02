<?php

use App\Models\Sector;

/*
 * New Sector page — address is mandatory (frontend + backend).
 * The shared SectorForm enforces it client-side; these tests are the
 * backend contract for create and update.
 */

it('rejects creating a sector without an address', function () {
    actingAsSuperadmin();

    $this->post(route('sectors.store'), [
        'name' => 'Sector Without Address',
        'status' => 'active',
    ])->assertInvalid(['address']);

    expect(Sector::count())->toBe(0);
});

it('rejects updating a sector when the address is cleared', function () {
    actingAsSuperadmin();
    $sector = Sector::create(['name' => 'Old Sector', 'address' => 'Dhaka', 'status' => 'active']);

    $this->put(route('sectors.update', $sector), [
        'name' => 'Old Sector',
        'address' => '',
        'status' => 'active',
    ])->assertInvalid(['address']);
});

it('creates a sector with an address', function () {
    actingAsSuperadmin();

    $this->post(route('sectors.store'), [
        'name' => 'Sector With Address',
        'address' => 'House 12, Dhaka',
        'status' => 'active',
    ])->assertRedirect(route('sectors.show', Sector::first()));

    expect(Sector::first()->address)->toBe('House 12, Dhaka');
});

it('updates a sector keeping the address', function () {
    actingAsSuperadmin();
    $sector = Sector::create(['name' => 'Old Sector', 'address' => 'Dhaka', 'status' => 'active']);

    $this->put(route('sectors.update', $sector), [
        'name' => 'Renamed Sector',
        'address' => 'Gulshan, Dhaka',
        'status' => 'active',
    ])->assertRedirect(route('sectors.show', $sector));

    expect($sector->fresh()->address)->toBe('Gulshan, Dhaka');
});
