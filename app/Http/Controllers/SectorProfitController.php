<?php

namespace App\Http\Controllers;

use App\Enums\SectorProfitStatus;
use App\Http\Requests\StoreSectorProfitRequest;
use App\Models\MonthlyProfitSummary;
use App\Models\MonthlySectorProfit;
use App\Models\Sector;
use App\Services\ProfitCalculatorService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SectorProfitController extends Controller
{
    public function __construct(
        private readonly ProfitCalculatorService $profitCalculator,
    ) {}

    /**
     * Display the sector profit entry page for a given month.
     */
    public function index(Request $request): Response
    {
        $month = $request->get('month', date('Y-m-01'));
        $month = date('Y-m-01', strtotime($month));

        $sectors = Sector::where('status', 'active')->orderBy('name')->get(['id', 'name']);

        $existing = MonthlySectorProfit::forMonth($month)->get()->keyBy('sector_id');

        $grid = $sectors->map(function (Sector $sector) use ($existing) {
            $entry = $existing->get($sector->id);

            return [
                'sector_id' => $sector->id,
                'sector_name' => $sector->name,
                'estimated_profit' => $entry ? (float) $entry->estimated_profit : 0,
                'actual_profit' => $entry ? (float) $entry->actual_profit : 0,
                'status' => $entry ? $entry->status->value : 'draft',
                'exists' => (bool) $entry,
            ];
        });

        $totalEstimated = $grid->sum('estimated_profit');
        $totalActual = $grid->sum('actual_profit');
        $totalVariance = $totalEstimated - $totalActual;

        $finalizedCount = $existing->filter(fn ($e) => $e->status === SectorProfitStatus::Finalized)->count();
        $isFinalized = $finalizedCount > 0 && $finalizedCount === $sectors->count();

        $summary = MonthlyProfitSummary::find($month) ?? new MonthlyProfitSummary(['status' => 'open']);

        return Inertia::render('SectorProfit/Index', [
            'month' => $month,
            'monthLabel' => date('F, Y', strtotime($month)),
            'grid' => $grid,
            'totals' => [
                'estimated' => (float) $totalEstimated,
                'actual' => (float) $totalActual,
                'variance' => (float) $totalVariance,
            ],
            'isFinalized' => $isFinalized,
            'isLocked' => $summary->status->value === 'locked',
            'canEdit' => $summary->status->value !== 'locked' && ($request->user()?->isSuperadmin() || $request->user()?->canEdit('profit.sector') ?? false),
        ]);
    }

    /**
     * Store (or update) sector profit entries for a month — batch save.
     *
     * On 'finalize': sets status to 'finalized' AND triggers the
     * ProfitCalculatorService to distribute profit to the eligible
     * investors (the legacy distribution rules).
     */
    public function store(StoreSectorProfitRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $month = $data['profit_month'];
        $finalize = $data['finalize'] ?? false;
        $userId = $request->user()->id;

        try {
            DB::transaction(function () use ($data, $month, $finalize, $userId) {
                foreach ($data['items'] as $item) {
                    if ((float) $item['estimated_profit'] === 0.0 && (float) ($item['actual_profit'] ?? 0) === 0.0) {
                        continue;
                    }

                    MonthlySectorProfit::updateOrCreate(
                        [
                            'sector_id' => $item['sector_id'],
                            'profit_month' => $month,
                        ],
                        [
                            'estimated_profit' => $item['estimated_profit'],
                            'actual_profit' => $item['actual_profit'] ?? 0,
                            'status' => $finalize ? SectorProfitStatus::Finalized : SectorProfitStatus::Draft,
                            'transaction_date' => now(),
                            'finalized_by' => $finalize ? $userId : null,
                            'finalized_at' => $finalize ? now() : null,
                            'created_by' => $userId,
                        ],
                    );
                }

                // When finalizing, run the profit distribution
                if ($finalize) {
                    $this->profitCalculator->calculate($month, $userId);
                }
            });
        } catch (\RuntimeException $e) {
            // Distribution stopped with a clear reason (e.g. no investment
            // transactions for the eligible investors). The transaction has
            // already rolled back — nothing was saved. Show the message
            // instead of a 500 error page.
            return redirect()
                ->back()
                ->with('error', $e->getMessage());
        }

        $action = $finalize ? 'finalized' : 'saved as draft';
        $monthLabel = date('F, Y', strtotime($month));

        return redirect()
            ->back()
            ->with('success', "Sector profits for {$monthLabel} {$action} successfully.");
    }
}
