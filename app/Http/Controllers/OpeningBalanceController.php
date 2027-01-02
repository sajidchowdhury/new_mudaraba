<?php

namespace App\Http\Controllers;

use App\Exports\OpeningBalanceTemplateExport;
use App\Models\Director;
use App\Models\DirectorDueLedger;
use App\Models\Investor;
use App\Models\InvestorProfitDueLedger;
use App\Models\Sector;
use App\Models\SectorDueLedger;
use App\Models\SectorProfitDueLedger;
use App\Services\OpeningBalanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;

class OpeningBalanceController extends Controller
{
    public function __construct(
        private readonly OpeningBalanceService $openingBalanceService,
    ) {}

    /**
     * Display the opening balances page — M/Y, Investor, and Sector in one place.
     */
    public function index(Request $request): Response
    {
        // Directors (M/Y) with their current due ledger
        $directors = Director::with('dueLedger')
            ->orderByDesc('is_my')
            ->orderBy('name')
            ->get()
            ->map(fn (Director $d) => [
                'id' => $d->id,
                'name' => $d->name,
                'is_my' => (bool) $d->is_my,
                'due' => (float) ($d->dueLedger?->due ?? 0),
                'has_ledger' => (bool) $d->dueLedger,
            ]);

        // Investors with their capital + profit due ledgers
        $investors = Investor::with(['dueLedger', 'profitDueLedger'])
            ->where('status', '!=', 'closed')
            ->orderBy('name')
            ->get()
            ->map(fn (Investor $i) => [
                'id' => $i->id,
                'investor_code' => (string) $i->investor_code,
                'name' => $i->name,
                'reference' => $i->reference,
                'deed_ratio' => $i->deed_ratio,
                'capital_due' => (float) ($i->dueLedger?->due ?? 0),
                'profit_due' => (float) ($i->profitDueLedger?->due ?? 0),
                'has_capital_ledger' => (bool) $i->dueLedger,
                'has_profit_ledger' => (bool) $i->profitDueLedger,
            ]);

        // Sectors with their due ledgers
        $sectors = Sector::with(['dueLedger', 'profitDueLedger'])
            ->where('status', '!=', 'closed')
            ->orderBy('name')
            ->get()
            ->map(fn (Sector $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'capital_due' => (float) ($s->dueLedger?->due ?? 0),
                'profit_due' => (float) ($s->profitDueLedger?->due ?? 0),
                'has_capital_ledger' => (bool) $s->dueLedger,
                'has_profit_ledger' => (bool) $s->profitDueLedger,
            ]);

        // Totals
        $totalInvestorCapital = $investors->sum('capital_due');
        $totalInvestorProfit = $investors->sum('profit_due');
        $totalSectorCapital = $sectors->sum('capital_due');
        $totalSectorProfit = $sectors->sum('profit_due');
        $totalDirectorDue = $directors->sum('due');

        return Inertia::render('OpeningBalances/Index', [
            'directors' => $directors,
            'investors' => $investors,
            'sectors' => $sectors,
            'totals' => [
                'investor_capital' => $totalInvestorCapital,
                'investor_profit' => $totalInvestorProfit,
                'sector_capital' => $totalSectorCapital,
                'sector_profit' => $totalSectorProfit,
                'director_due' => $totalDirectorDue,
            ],
            'canEdit' => $request->user()?->isSuperadmin() ?? false,
        ]);
    }

    /**
     * Update M/Y (director) opening balance.
     */
    public function updateDirector(Request $request, Director $director): RedirectResponse
    {
        $data = $request->validate([
            'due' => ['required', 'numeric'],
        ]);

        DirectorDueLedger::updateOrCreate(
            ['director_id' => $director->id],
            ['due' => (float) $data['due'], 'updated_at' => now()],
        );

        return redirect()->back()->with('success', "Opening balance for {$director->name} updated.");
    }

    /**
     * Bulk update investor opening balances (capital + profit).
     * Accepts an array of {id, capital_due, profit_due}.
     */
    public function updateInvestors(Request $request): RedirectResponse
    {
        $items = $request->validate([
            'items' => ['required', 'array'],
            'items.*.id' => ['required', 'exists:investors,id'],
            'items.*.capital_due' => ['required', 'numeric'],
            'items.*.profit_due' => ['nullable', 'numeric'],
        ])['items'];

        DB::transaction(function () use ($items) {
            foreach ($items as $item) {
                // Capital is reconciled through a balancing investment
                // transaction so the profit-distribution engine (which reads
                // investment_transactions, not the ledger) sees it.
                $investor = Investor::find($item['id']);
                $this->openingBalanceService->reconcileInvestorCapital(
                    $investor,
                    (float) $item['capital_due'],
                    null,
                    auth()->id(),
                );

                if (isset($item['profit_due']) && (float) $item['profit_due'] !== 0.0) {
                    InvestorProfitDueLedger::updateOrCreate(
                        ['investor_id' => $item['id']],
                        ['due' => (float) $item['profit_due'], 'updated_at' => now()],
                    );
                }
            }
        });

        $count = count($items);

        return redirect()->back()->with('success', "{$count} investor opening balances updated.");
    }

    /**
     * Download the investor opening-balance Excel template.
     * Pre-filled with every investor's unique ID (i01 …) and name, so rows
     * can be matched automatically on upload.
     */
    public function investorTemplate()
    {
        return Excel::download(
            new OpeningBalanceTemplateExport,
            'investor-opening-balances-template.xlsx',
        );
    }

    /**
     * Import investor opening balances from a filled Excel template.
     *
     * Each row carries the investor's unique ID (i01 …) alongside their name.
     * Matching: Investor ID first (normalized — "7", "i7", "I 07" all match
     * i07), name as fallback when the ID cell is empty, and a cross-check
     * (warning, not failure) when the ID and name disagree. Rows with blank
     * Capital/Profit cells are treated as "leave unchanged". Valid rows are
     * written in one transaction; unmatched rows are reported and skipped.
     */
    public function importInvestors(Request $request): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'max:10240'],
        ]);

        try {
            $spreadsheet = IOFactory::load($request->file('file')->getRealPath());

            $sheet = $spreadsheet->getSheetByName('Opening Balances');
            if (! $sheet) {
                return redirect()->back()
                    ->with('error', 'Sheet "Opening Balances" not found in the uploaded file — use the template from the Download button.');
            }

            $results = [
                'investors_processed' => 0,
                'investors_skipped' => 0,
                'total_capital' => 0.0,
                'total_profit' => 0.0,
                'warnings' => [],
                'errors' => [],
            ];

            // Resolve rows first, write once — one transaction for the import.
            $updates = [];

            foreach (array_slice($sheet->toArray(), 1) as $index => $row) {
                $rowNo = $index + 2; // Excel row number (header is row 1)
                $rawCode = trim((string) ($row[0] ?? ''));
                $name = trim((string) ($row[1] ?? ''));

                $capital = $this->parseAmountCell($row[2] ?? null);
                $profit = $this->parseAmountCell($row[3] ?? null);

                if ($capital === 'invalid' || $profit === 'invalid') {
                    $bad = $capital === 'invalid' ? ($row[2] ?? '') : ($row[3] ?? '');
                    $results['errors'][] = "Row {$rowNo}: '".trim((string) $bad)."' is not a valid amount — skipped";
                    $results['investors_skipped']++;

                    continue;
                }

                // Completely empty row — ignore silently.
                if ($rawCode === '' && $name === '' && $capital === null && $profit === null) {
                    continue;
                }

                // Blank Capital and Profit mean "leave this investor unchanged".
                if ($capital === null && $profit === null) {
                    $results['investors_skipped']++;

                    continue;
                }

                // Match by Investor ID first; fall back to name when no ID given.
                $code = Investor::normalizeCode($rawCode);
                $investor = null;
                if ($code !== null) {
                    $investor = Investor::where('investor_code', $code)->first();
                }
                if (! $investor && $name !== '') {
                    $investor = Investor::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
                }

                if (! $investor) {
                    $results['errors'][] = "Row {$rowNo}: no investor matches "
                        .($code !== null ? "ID {$code}" : "name '{$name}'").' — skipped';
                    $results['investors_skipped']++;

                    continue;
                }

                // The ID is authoritative — warn when the name in the file disagrees.
                if ($code !== null && $name !== '' && mb_strtolower($name) !== mb_strtolower($investor->name)) {
                    $results['warnings'][] = "Row {$rowNo}: ID {$code} matched '{$investor->name}' "
                        ."(file says '{$name}') — applied to the system investor";
                }

                if (isset($updates[$investor->id])) {
                    $results['warnings'][] = "Row {$rowNo}: duplicate entry for {$investor->investor_code} "
                        ."{$investor->name} — the last row wins";
                }

                $updates[$investor->id] = [
                    'name' => $investor->name,
                    'capital' => $capital,
                    'profit' => $profit,
                ];
            }

            if ($updates === []) {
                // Flash the collected row errors too, so the results panel
                // shows exactly which rows were wrong and why.
                return redirect()->back()
                    ->with('error', 'Nothing to import — no row had a valid Capital Due or Profit Due value.')
                    ->with('importResults', $results);
            }

            DB::transaction(function () use ($updates, &$results) {
                foreach ($updates as $investorId => $data) {
                    $investor = Investor::find($investorId);

                    if ($data['capital'] !== null) {
                        // Capital is reconciled through a balancing investment
                        // transaction so the profit-distribution engine (which
                        // reads investment_transactions, not the ledger) sees it.
                        $this->openingBalanceService->reconcileInvestorCapital(
                            $investor,
                            (float) $data['capital'],
                            null,
                            auth()->id(),
                        );
                        $results['total_capital'] += $data['capital'];
                    }

                    if ($data['profit'] !== null) {
                        InvestorProfitDueLedger::updateOrCreate(
                            ['investor_id' => $investorId],
                            ['due' => $data['profit'], 'updated_at' => now()],
                        );
                        $results['total_profit'] += $data['profit'];
                    }

                    $results['investors_processed']++;
                }
            });

            Log::info('Opening balance import processed', $results);

            return redirect()
                ->route('opening.index')
                ->with('success', "Imported opening balances for {$results['investors_processed']} investors.")
                ->with('importResults', $results);
        } catch (\Exception $e) {
            Log::error('Opening balance import failed', ['error' => $e->getMessage()]);

            return redirect()->back()->with('error', 'Import failed: '.$e->getMessage());
        }
    }

    /**
     * Interpret one Excel amount cell.
     * Returns: float for a value, null for a blank cell ("leave unchanged"),
     * 'invalid' for a non-numeric value. Comma/space formatted numbers
     * ("1,50,000.50") are accepted.
     */
    private function parseAmountCell(mixed $value): float|null|string
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        $clean = str_replace([',', ' '], '', $raw);

        return is_numeric($clean) ? (float) $clean : 'invalid';
    }

    /**
     * Bulk update sector opening balances (capital + profit).
     */
    public function updateSectors(Request $request): RedirectResponse
    {
        $items = $request->validate([
            'items' => ['required', 'array'],
            'items.*.id' => ['required', 'exists:sectors,id'],
            'items.*.capital_due' => ['required', 'numeric'],
            'items.*.profit_due' => ['nullable', 'numeric'],
        ])['items'];

        DB::transaction(function () use ($items) {
            foreach ($items as $item) {
                SectorDueLedger::updateOrCreate(
                    ['sector_id' => $item['id']],
                    ['due' => (float) $item['capital_due'], 'updated_at' => now()],
                );

                if (isset($item['profit_due']) && (float) $item['profit_due'] !== 0.0) {
                    SectorProfitDueLedger::updateOrCreate(
                        ['sector_id' => $item['id']],
                        ['due' => (float) $item['profit_due'], 'updated_at' => now()],
                    );
                }
            }
        });

        $count = count($items);

        return redirect()->back()->with('success', "{$count} sector opening balances updated.");
    }
}
