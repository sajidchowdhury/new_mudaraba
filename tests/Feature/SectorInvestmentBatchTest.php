<?php

use App\Models\Sector;
use App\Models\SectorInvestment;
use Illuminate\Support\Facades\DB;

/*
 * Sector Investments — multi-sector add/withdraw in ONE submission.
 *
 * The grid posts { items: [{sector_id, amount}…], type, transaction_date, remarks }.
 * Accounting must stay identical to the legacy single-sector flow: one
 * SectorInvestment row + one DueManager ledger update per sector, wrapped in
 * a single DB transaction that rolls back completely on any failure.
 */

function makeSectorForInvestment(string $name, float $initialDue = 0): Sector
{
    $sector = Sector::create(['name' => $name, 'address' => 'Dhaka', 'status' => 'active']);

    if ($initialDue !== 0.0) {
        SectorInvestment::create([
            'sector_id' => $sector->id,
            'amount' => abs($initialDue),
            'type' => $initialDue > 0 ? 'add' : 'withdraw',
            'transaction_date' => '2026-01-01',
            'created_by' => 1,
        ])->updateDue($sector->id, abs($initialDue) * ($initialDue > 0 ? 1 : -1), '2026-01-01');
    }

    return $sector->fresh();
}

function sectorBalance(int $sectorId): float
{
    return (float) (Sector::find($sectorId)?->dueLedger?->due ?? 0);
}

/* -------------------------------------------------------
 * Multi-sector batch — add
 * ----------------------------------------------------- */

it('adds investments to multiple sectors in one submission with accurate ledgers', function () {
    actingAsSuperadmin();
    $a = makeSectorForInvestment('Sector A', 10000);
    $b = makeSectorForInvestment('Sector B', 5000);

    $this->post(route('sector-investments.store'), [
        'type' => 'add',
        'transaction_date' => '2026-01-15',
        'remarks' => 'January allocation',
        'items' => [
            ['sector_id' => $a->id, 'amount' => 3000],
            ['sector_id' => $b->id, 'amount' => 2000.50],
        ],
    ])->assertRedirect();

    // One row per sector — same as two legacy single submissions
    // (the two seed rows above are excluded by the batch date).
    expect(SectorInvestment::whereIn('sector_id', [$a->id, $b->id])->whereDate('transaction_date', '2026-01-15')->count())->toBe(2)
        ->and(sectorBalance($a->id))->toBe(13000.0)
        ->and(sectorBalance($b->id))->toBe(7000.5);

    // Batch rows share one uuid so the group stays identifiable.
    $uuids = SectorInvestment::whereIn('sector_id', [$a->id, $b->id])->whereDate('transaction_date', '2026-01-15')->pluck('batch_uuid')->unique();
    expect($uuids)->toHaveCount(1)
        ->and($uuids->first())->not->toBeNull();

    // Monthly ledger carries the same deltas for the transaction month.
    expect((float) DB::table('sector_monthly_due')->where('sector_id', $a->id)->where('due_month', '2026-01-15')->value('due'))->toBe(3000.0)
        ->and((float) DB::table('sector_monthly_due')->where('sector_id', $b->id)->where('due_month', '2026-01-15')->value('due'))->toBe(2000.5);
});

/* -------------------------------------------------------
 * Multi-sector batch — withdraw
 * ----------------------------------------------------- */

it('withdraws from multiple sectors in one submission with accurate ledgers', function () {
    actingAsSuperadmin();
    $a = makeSectorForInvestment('Sector A', 10000);
    $b = makeSectorForInvestment('Sector B', 5000);

    $this->post(route('sector-investments.store'), [
        'type' => 'withdraw',
        'transaction_date' => '2026-01-15',
        'items' => [
            ['sector_id' => $a->id, 'amount' => 2500],
            ['sector_id' => $b->id, 'amount' => 5000],
        ],
    ])->assertRedirect();

    expect(SectorInvestment::whereIn('sector_id', [$a->id, $b->id])->where('type', 'withdraw')->count())->toBe(2)
        ->and(sectorBalance($a->id))->toBe(7500.0)
        ->and(sectorBalance($b->id))->toBe(0.0);

    // Batch rows of a withdraw share one uuid too.
    expect(
        SectorInvestment::whereIn('sector_id', [$a->id, $b->id])->where('type', 'withdraw')->pluck('batch_uuid')->unique()->count(),
    )->toBe(1);
});

/* -------------------------------------------------------
 * Guard rails
 * ----------------------------------------------------- */

it('rejects duplicate sectors inside one batch so a sector is never double-debited', function () {
    actingAsSuperadmin();
    $a = makeSectorForInvestment('Sector A', 10000);

    $this->post(route('sector-investments.store'), [
        'type' => 'add',
        'transaction_date' => '2026-01-15',
        'items' => [
            ['sector_id' => $a->id, 'amount' => 3000],
            ['sector_id' => $a->id, 'amount' => 3000],
        ],
    ])->assertInvalid(['items.0.sector_id']);

    expect(SectorInvestment::where('sector_id', $a->id)->count())->toBe(1) // only the seed row
        ->and(sectorBalance($a->id))->toBe(10000.0);
});

it('rejects an empty items array', function () {
    actingAsSuperadmin();

    $this->post(route('sector-investments.store'), [
        'type' => 'add',
        'transaction_date' => '2026-01-15',
        'items' => [],
    ])->assertInvalid(['items']);
});

it('rolls back the whole batch when a row fails mid-transaction', function () {
    actingAsSuperadmin();
    $a = makeSectorForInvestment('Sector A', 10000);
    $b = makeSectorForInvestment('Sector B', 5000);

    $count = 0;
    // Fail on the SECOND row creation — after the first row + ledger update
    // already ran inside the transaction. Everything must roll back.
    SectorInvestment::creating(function () use (&$count) {
        $count++;

        if ($count === 2) {
            throw new RuntimeException('simulated failure mid-batch');
        }
    });

    $this->post(route('sector-investments.store'), [
        'type' => 'add',
        'transaction_date' => '2026-01-15',
        'items' => [
            ['sector_id' => $a->id, 'amount' => 3000],
            ['sector_id' => $b->id, 'amount' => 2000],
        ],
    ])->assertStatus(500);

    // Nothing was persisted — no rows beyond the seeds, balances untouched.
    expect(SectorInvestment::whereIn('sector_id', [$a->id, $b->id])->whereDate('transaction_date', '2026-01-15')->count())->toBe(0)
        ->and(sectorBalance($a->id))->toBe(10000.0)
        ->and(sectorBalance($b->id))->toBe(5000.0);
});

/* -------------------------------------------------------
 * Backward compatibility — legacy single-sector payload
 * ----------------------------------------------------- */

it('still accepts the legacy single-sector payload', function () {
    actingAsSuperadmin();
    $a = makeSectorForInvestment('Sector A', 10000);

    $this->post(route('sector-investments.store'), [
        'sector_id' => $a->id,
        'amount' => 3000,
        'type' => 'add',
        'transaction_date' => '2026-01-15',
    ])->assertRedirect();

    expect(sectorBalance($a->id))->toBe(13000.0);
});

/* -------------------------------------------------------
 * Index page — sector balances for the grid
 * ----------------------------------------------------- */

it('serves every active sector with its balance for the multi-sector grid', function () {
    actingAsSuperadmin();
    $a = makeSectorForInvestment('Sector A', 10000);
    makeSectorForInvestment('Closed Sector');
    Sector::where('name', 'Closed Sector')->update(['status' => 'closed']);

    $response = $this->get(route('sector-investments.index'));

    $response->assertInertia(fn ($page) => $page
        ->where('sectors.0', fn ($sector) => $sector['id'] === $a->id && (float) $sector['balance'] === 10000.0));
});
