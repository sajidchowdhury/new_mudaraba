<?php

use App\Models\Investor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/**
 * Create + act as a superadmin. The opening balances area and investor
 * write routes are what this exercises; superadmin bypasses permission
 * checks (see PermissionMiddleware).
 */
function actingAsSuperadmin(): User
{
    $user = User::create([
        'username' => 'test-super-'.uniqid(),
        'email' => 'super-'.uniqid().'@mudaraba.test',
        'password_hash' => bcrypt('secret'),
        'role' => 'superadmin',
        'status' => 'Active',
    ]);

    test()->actingAs($user);

    return $user;
}

/**
 * Create an investor with the minimum required fields.
 */
function makeInvestor(array $attributes = []): Investor
{
    return Investor::create(array_merge([
        'name' => 'Test Investor '.uniqid(),
        'deed_ratio' => '100',
        'status' => 'active',
    ], $attributes));
}

/**
 * Build an .xlsx that looks like the downloaded opening-balance template:
 * sheet "Opening Balances", header row, then the given data rows.
 * strictNullComparison=true so a filled-in 0 is written as a real cell —
 * exactly what Excel produces when a user types 0.
 */
function makeOpeningImportFile(array $rows): string
{
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->setTitle('Opening Balances');
    $sheet->fromArray(
        array_merge(
            [['Investor ID', 'Investor Name', 'Capital Due', 'Profit Due', 'Current Capital', 'Current Profit']],
            $rows,
        ),
        null,
        'A1',
        true,
    );

    $path = tempnam(sys_get_temp_dir(), 'opening-import-').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

function uploadOpeningImport(string $path)
{
    return test()->post(route('opening.investors.import'), [
        'file' => new UploadedFile($path, 'opening.xlsx', null, null, true),
    ]);
}
