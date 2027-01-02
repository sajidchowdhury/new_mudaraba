<?php

use App\Models\Investor;
use App\Models\InvestorDueLedger;
use App\Models\InvestorProfitDueLedger;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/* -------------------------------------------------------
 * Access
 * ----------------------------------------------------- */

it('requires a superadmin for the template download and the import', function () {
    $this->get(route('opening.investors.template'))->assertRedirect(route('login'));
    $this->post(route('opening.investors.import'))->assertRedirect(route('login'));
});

it('downloads a template containing investor IDs and names', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);

    $this->get(route('opening.investors.template'))
        ->assertOk();

    // The downloaded workbook must carry the ID + name so rows can be matched.
    $content = $this->get(route('opening.investors.template'))->streamedContent();
    $path = tempnam(sys_get_temp_dir(), 'opening-template-').'.xlsx';
    file_put_contents($path, $content);

    $sheet = IOFactory::load($path)->getSheetByName('Opening Balances');
    $rows = $sheet->toArray();

    expect($rows[0])->toBe(['Investor ID', 'Investor Name', 'Capital Due', 'Profit Due', 'Current Capital', 'Current Profit'])
        ->and($rows[1][0])->toBe('i01')
        ->and($rows[1][1])->toBe('Alpha');
});

/* -------------------------------------------------------
 * Matching
 * ----------------------------------------------------- */

it('matches rows by investor ID and updates both ledgers', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);
    makeInvestor(['investor_code' => 'i02', 'name' => 'Beta']);

    $path = makeOpeningImportFile([
        ['i01', 'Alpha', 50000, 1200],
        ['i02', 'Beta', 25000, null],
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    $alpha = Investor::where('investor_code', 'i01')->first();
    $beta = Investor::where('investor_code', 'i02')->first();

    expect((float) InvestorDueLedger::where('investor_id', $alpha->id)->value('due'))->toBe(50000.0)
        ->and((float) InvestorProfitDueLedger::where('investor_id', $alpha->id)->value('due'))->toBe(1200.0)
        ->and((float) InvestorDueLedger::where('investor_id', $beta->id)->value('due'))->toBe(25000.0)
        ->and(InvestorProfitDueLedger::where('investor_id', $beta->id)->exists())->toBeFalse();

    $results = session('importResults');
    expect($results['investors_processed'])->toBe(2)
        ->and($results['errors'])->toBe([]);
});

it('understands loose ID variants like "7" or "I07" as i07', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i07', 'name' => 'Gamma']);

    $path = makeOpeningImportFile([
        ['7', 'Gamma', 9999, null],
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    $gamma = Investor::where('investor_code', 'i07')->first();
    expect((float) InvestorDueLedger::where('investor_id', $gamma->id)->value('due'))->toBe(9999.0);
});

it('falls back to matching by name when the ID cell is empty', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i03', 'name' => 'Delta']);

    $path = makeOpeningImportFile([
        ['', 'delta', 750, null], // name is case-insensitive
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    $delta = Investor::where('investor_code', 'i03')->first();
    expect((float) InvestorDueLedger::where('investor_id', $delta->id)->value('due'))->toBe(750.0);
});

it('warns but still applies when the ID matches a different name', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i04', 'name' => 'Real Name']);

    $path = makeOpeningImportFile([
        ['i04', 'Typo Name', 100, null],
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    $investor = Investor::where('investor_code', 'i04')->first();
    expect((float) InvestorDueLedger::where('investor_id', $investor->id)->value('due'))->toBe(100.0);

    $results = session('importResults');
    expect(count($results['warnings']))->toBe(1)
        ->and($results['investors_processed'])->toBe(1);
});

it('reports unmatched rows as errors and skips them', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);

    $path = makeOpeningImportFile([
        ['i09', 'Ghost Investor', 500, null],
        ['i01', 'Alpha', 123, null],
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    $results = session('importResults');
    expect($results['investors_processed'])->toBe(1)
        ->and($results['investors_skipped'])->toBe(1)
        ->and(count($results['errors']))->toBe(1)
        ->and($results['errors'][0])->toContain('i09');

    $alpha = Investor::where('investor_code', 'i01')->first();
    expect((float) InvestorDueLedger::where('investor_id', $alpha->id)->value('due'))->toBe(123.0);
});

/* -------------------------------------------------------
 * Cell semantics
 * ----------------------------------------------------- */

it('keeps the existing ledger value when the amount cell is blank', function () {
    actingAsSuperadmin();
    $investor = makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);
    InvestorDueLedger::create(['investor_id' => $investor->id, 'due' => 321.0]);

    $path = makeOpeningImportFile([
        ['i01', 'Alpha', null, null], // nothing filled — row is skipped
    ]);
    uploadOpeningImport($path)->assertRedirect()->assertSessionHas('error');

    expect((float) InvestorDueLedger::where('investor_id', $investor->id)->value('due'))->toBe(321.0);
});

it('sets zero explicitly when 0 is filled in', function () {
    actingAsSuperadmin();
    $investor = makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);
    InvestorDueLedger::create(['investor_id' => $investor->id, 'due' => 321.0]);

    $path = makeOpeningImportFile([
        ['i01', 'Alpha', 0, null],
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    expect((float) InvestorDueLedger::where('investor_id', $investor->id)->value('due'))->toBe(0.0);
});

it('rejects a non-numeric amount with a row error but still imports the valid rows', function () {
    actingAsSuperadmin();
    $alpha = makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);
    $beta = makeInvestor(['investor_code' => 'i02', 'name' => 'Beta']);

    $path = makeOpeningImportFile([
        ['i01', 'Alpha', 'ten thousand', null], // invalid amount
        ['i02', 'Beta', 777, null],             // valid
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    $results = session('importResults');
    expect($results['investors_processed'])->toBe(1)
        ->and($results['investors_skipped'])->toBe(1)
        ->and(count($results['errors']))->toBe(1)
        ->and($results['errors'][0])->toContain('not a valid amount');

    expect((float) InvestorDueLedger::where('investor_id', $beta->id)->value('due'))->toBe(777.0)
        ->and(InvestorDueLedger::where('investor_id', $alpha->id)->exists())->toBeFalse();
});

it('accepts comma-formatted amounts', function () {
    actingAsSuperadmin();
    makeInvestor(['investor_code' => 'i01', 'name' => 'Alpha']);

    $path = makeOpeningImportFile([
        ['i01', 'Alpha', '1,50,000.50', null],
    ]);
    uploadOpeningImport($path)->assertRedirect(route('opening.index'));

    expect((float) InvestorDueLedger::where('investor_id', Investor::first()->id)->value('due'))
        ->toBe(150000.50);
});

it('refuses an upload without the expected sheet', function () {
    actingAsSuperadmin();

    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->setTitle('Wrong Sheet');
    $path = tempnam(sys_get_temp_dir(), 'opening-bad-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    uploadOpeningImport($path)->assertRedirect()
        ->assertSessionHas('error');

    expect(session('error'))->toContain('Opening Balances');
});
