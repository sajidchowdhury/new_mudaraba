<?php

/*
 * Cross-navigation between Sector Profit Entry and Investor Profit
 * Distribution must preserve the currently viewed accounting month in
 * BOTH directions (e.g. January 2026 → January 2026, not "this month").
 *
 * The buttons link with an explicit ?month=… query parameter; these tests
 * pin the server contract behind that link.
 */

it('opens the sector profit page for the requested month', function () {
    actingAsSuperadmin();

    $this->get(route('profit.sector.index', ['month' => '2026-01-05']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('month', '2026-01-01')
            ->where('monthLabel', 'January, 2026'));
});

it('opens the investor profit distribution page for the requested month', function () {
    actingAsSuperadmin();

    $this->get(route('profit.investor.index', ['month' => '2026-01-15']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('month', '2026-01-01')
            ->where('monthLabel', 'January, 2026'));
});

it('navigates both directions between the two pages for a past month', function () {
    actingAsSuperadmin();
    $month = '2025-11-01'; // any month that is not the current one

    // Sector Profit Entry → Profit Disbursement (Investor Profit Distribution)
    $this->get(route('profit.investor.index', ['month' => $month]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('month', $month));

    // Investor Profit Distribution → Sector Profit Entry
    $this->get(route('profit.sector.index', ['month' => $month]))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('month', $month));
});

it('defaults to the current month when no month is passed', function () {
    actingAsSuperadmin();

    $this->get(route('profit.sector.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('month', date('Y-m-01')));
});
