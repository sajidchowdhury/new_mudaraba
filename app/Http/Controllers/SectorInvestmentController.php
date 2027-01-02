<?php

namespace App\Http\Controllers;

use App\Models\Sector;
use App\Models\SectorInvestment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SectorInvestmentController extends Controller
{
    /**
     * Display the sector investments page with form + history.
     * This is the sector equivalent of the Investor investments page —
     * the M/Y uses it to allocate investor funds to sectors.
     */
    public function index(Request $request): Response
    {
        $query = SectorInvestment::query()
            ->with(['sector:id,name', 'creator:id,username'])
            ->orderByDesc('transaction_date');

        // Filter by sector if selected
        if ($request->sector_id) {
            $query->where('sector_id', $request->sector_id);
        }

        // Filter by type if selected
        if ($request->type && in_array($request->type, ['add', 'withdraw'])) {
            $query->where('type', $request->type);
        }

        $transactions = $query->paginate(20)->withQueryString();

        // Get all active sectors for the grid + their current due balance
        $sectors = Sector::orderBy('name')
            ->where('status', 'active')
            ->with('dueLedger')
            ->get(['id', 'name']);

        return Inertia::render('SectorInvestments/Index', [
            'transactions' => $transactions->through(fn (SectorInvestment $t) => [
                'id' => $t->id,
                'sector_name' => $t->sector?->name ?? '—',
                'sector_id' => $t->sector_id,
                'amount' => (float) $t->amount,
                'type' => $t->type->value,
                'transaction_date' => $t->transaction_date?->format('Y-m-d'),
                'remarks' => $t->remarks,
                'created_by' => $t->creator?->username ?? '—',
                'created_at' => $t->created_at?->format('Y-m-d H:i'),
            ]),
            'sectors' => $sectors->map(fn (Sector $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'balance' => (float) ($s->dueLedger?->due ?? 0),
            ]),
            'filters' => $request->only(['sector_id', 'type']),
        ]);
    }

    /**
     * Store sector investments for one or MANY sectors in one submission.
     *
     * Payload shapes (both accepted — the second is the new multi-sector grid):
     *   a) legacy single-sector: { sector_id, amount, type, transaction_date, remarks }
     *   b) multi-sector batch:   { items: [{ sector_id, amount }, …],
     *                             type, transaction_date, remarks }
     *
     * Every sector in the batch gets its own SectorInvestment row + its own
     * due-ledger update (identical accounting to the legacy single flow —
     * no formulas changed), all inside ONE database transaction so a failure
     * anywhere rolls the whole submission back. Rows share a batch_uuid so the
     * group stays identifiable later.
     */
    public function store(Request $request): RedirectResponse
    {
        $base = [
            'type' => ['required', Rule::in(['add', 'withdraw'])],
            'transaction_date' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];

        $itemsRules = [
            'items' => ['required', 'array', 'min:1'],
            'items.*.sector_id' => ['required', 'integer', 'exists:sectors,id', 'distinct'],
            'items.*.amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
        ];

        if ($request->has('items')) {
            // Multi-sector batch — 'distinct' rejects duplicate sector rows so
            // the same sector can never be double-debited in one submission.
            $validated = $request->validate(array_merge($base, $itemsRules));
            $items = $validated['items'];
        } else {
            // Legacy single-sector payload — normalized into a one-row batch.
            $validated = $request->validate(array_merge($base, [
                'sector_id' => ['required', 'integer', 'exists:sectors,id'],
                'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999.99'],
            ]));
            $items = [[
                'sector_id' => (int) $validated['sector_id'],
                'amount' => $validated['amount'],
            ]];
        }

        $userId = $request->user()->id;
        $type = $validated['type'];
        $date = $validated['transaction_date'];
        $remarks = $validated['remarks'] ?? null;
        $batchUuid = (string) Str::uuid();

        [$investments, $total] = DB::transaction(function () use ($items, $type, $date, $remarks, $userId, $batchUuid) {
            $investments = [];
            $total = 0.0;

            foreach ($items as $item) {
                $investment = SectorInvestment::create([
                    'sector_id' => $item['sector_id'],
                    'amount' => $item['amount'],
                    'type' => $type,
                    'transaction_date' => $date,
                    'remarks' => $remarks,
                    'batch_uuid' => $batchUuid,
                    'created_by' => $userId,
                ]);

                // Update the sector's due ledger via DueManager.
                // Add → +amount, Withdraw → -amount (via signedAmount()).
                $investment->updateDue(
                    $investment->sector_id,
                    $investment->signedAmount(),
                    $investment->transaction_date->format('Y-m-d'),
                );

                $investments[] = $investment;
                $total += (float) $investment->amount;
            }

            return [$investments, $total];
        });

        $sectorNames = collect($investments)
            ->map(fn (SectorInvestment $i) => $i->sector?->name ?? '—')
            ->implode(', ');
        $typeLabel = $type === 'add' ? 'allocated to' : 'withdrawn from';

        $summary = count($investments) === 1
            ? "{$sectorNames}"
            : sprintf('%d sectors (%s)', count($investments), $sectorNames);

        return redirect()
            ->back()
            ->with('success', "৳".number_format($total, 2)." {$typeLabel} {$summary}.");
    }

    /**
     * Soft-delete a sector investment.
     * Rolls back the due ledger entry via DueManager.
     */
    public function destroy(SectorInvestment $investment): RedirectResponse
    {
        $sectorName = $investment->sector?->name ?? 'Unknown';

        // Rollback the due ledger entry before deleting
        $investment->rollbackDue(
            $investment->sector_id,
            $investment->signedAmount(),
            $investment->transaction_date->format('Y-m-d'),
        );

        $investment->delete();

        return redirect()
            ->back()
            ->with('success', "Sector investment deleted and ledger rolled back for {$sectorName}.");
    }
}
