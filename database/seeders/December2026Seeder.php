<?php

namespace Database\Seeders;

use App\Models\Director;
use App\Models\DirectorDueLedger;
use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\InvestorDueLedger;
use App\Models\InvestorProfitDueLedger;
use App\Models\Sector;
use App\Models\SectorDueLedger;
use App\Models\SectorInvestment;
use App\Models\SectorProfitDueLedger;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * December2026Seeder — imports the December 2026 master snapshot from the
 * user-provided Excel lists (extracted into december_2026_data.json):
 * 163 investors (i01–i156 MuDaraba + i501–i507 MuRabaha) with their codes,
 * NID names, categories and opening balances, and the 16 sectors with
 * their s-codes and allocated capital — ৳165,483,500 on both sides.
 *
 * NON-DESTRUCTIVE by design — safe to run on any database, repeatedly:
 *   - An investor that already exists (matched by investor_code) is never
 *     modified; only missing investors are created.
 *   - A sector that already exists (matched by name) only gets its
 *     sector_code filled in when blank.
 *   - Ledgers use firstOrCreate; opening transactions are only created for
 *     investors/sectors that have none.
 *
 * The engine reads investment transactions (till-month basis), so every
 * opening amount is written both as a ledger due and as a 2026-12-01 `add`
 * transaction — the same shape OpeningBalanceService produces.
 *
 * Usage (or let migration 2027_01_02_000001 run it automatically):
 *   php artisan db:seed --class=December2026Seeder --force
 */
class December2026Seeder extends Seeder
{
    public function run(): void
    {
        $path = database_path('seeders/december_2026_data.json');
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['investors'], $data['sectors'])) {
            throw new \RuntimeException("Invalid December 2026 data file: {$path}");
        }

        $adminId = User::where('role', 'superadmin')->orderBy('id')->value('id');

        DB::transaction(function () use ($data, $adminId): void {
            // M/Y director — app scaffolding every other seeder creates too.
            $director = Director::firstOrCreate(['name' => 'Sajid (M/Y)'], ['is_my' => true]);
            DirectorDueLedger::firstOrCreate(['director_id' => $director->id], ['due' => 0]);

            $createdSectors = 0;
            foreach ($data['sectors'] as $s) {
                // sector_code is passed AT CREATION — databases where the
                // column is NOT NULL (e.g. a local schema that defines it
                // without a default) must never see a null insert.
                $sector = Sector::firstOrCreate(
                    ['name' => $s['name']],
                    ['status' => 'active', 'sector_code' => $s['code']],
                );
                if (blank($sector->sector_code)) {
                    $sector->update(['sector_code' => $s['code']]);
                }
                SectorDueLedger::firstOrCreate(['sector_id' => $sector->id], ['due' => (float) $s['amount']]);
                SectorProfitDueLedger::firstOrCreate(['sector_id' => $sector->id], ['due' => 0]);

                if ($s['amount'] > 0 && ! SectorInvestment::where('sector_id', $sector->id)->exists()) {
                    SectorInvestment::create([
                        'sector_id' => $sector->id,
                        'amount' => (float) $s['amount'],
                        'type' => 'add',
                        'transaction_date' => '2026-12-01',
                        'remarks' => 'December 2026 opening sector allocation (Excel import)',
                        'created_by' => $adminId,
                    ]);
                    $createdSectors++;
                }
            }

            $createdInvestors = 0;
            foreach ($data['investors'] as $inv) {
                $existing = Investor::where('investor_code', $inv['code'])->first();
                if ($existing !== null) {
                    continue; // never modify an existing investor
                }

                $investor = Investor::create([
                    'investor_code' => $inv['code'],
                    'name' => $inv['name'],
                    // '' rather than null — survives local schemas that
                    // define the column NOT NULL; identical on nullable ones.
                    'name_as_per_nid' => $inv['name_as_per_nid'] ?? '',
                    'category' => $inv['category'],
                    'reference' => null,
                    'mobile' => null,
                    'address' => null,
                    'deed_ratio' => $inv['deed'] ?? '100',
                    'start_profit_month' => '2026-12-01',
                    'end_profit_month' => '2030-12-31',
                    'status' => 'active',
                ]);
                InvestorDueLedger::firstOrCreate(['investor_id' => $investor->id], ['due' => (float) $inv['amount']]);
                InvestorProfitDueLedger::firstOrCreate(['investor_id' => $investor->id], ['due' => 0]);

                if ($inv['amount'] > 0) {
                    InvestmentTransaction::create([
                        'investor_id' => $investor->id,
                        'amount' => (float) $inv['amount'],
                        'type' => 'add',
                        'transaction_month' => '2026-12-01',
                        'transaction_date' => '2026-12-01',
                        'remarks' => 'December 2026 opening investment (Excel import)',
                        'created_by' => $adminId,
                    ]);
                }
                $createdInvestors++;
            }
        });

        $invTotal = (float) array_sum(array_column($data['investors'], 'amount'));
        $secTotal = (float) array_sum(array_column($data['sectors'], 'amount'));
        $reconciled = abs($invTotal - $secTotal) < 0.01 ? 'reconciled ✓' : 'MISMATCH — investigate';
        $this->say('');
        $this->say('═══════════════════════════════════════════════════');
        $this->say('  🎉 December 2026 master data imported');
        $this->say('  Investors:   '.count($data['investors']).' (i01–i156 MuDaraba, i501–i507 MuRabaha)');
        $this->say('  Investment:  '.number_format($invTotal));
        $this->say('  Sectors:     '.count($data['sectors'])." ({$reconciled})");
        $this->say('  Allocated:   '.number_format($secTotal));
        $this->say('  Cash in Hand: '.number_format($invTotal - $secTotal));
        $this->say('═══════════════════════════════════════════════════');
    }

    /** Console-safe info: prints when run via db:seed, silent otherwise. */
    private function say(string $message): void
    {
        $this->command?->info($message);
    }
}
