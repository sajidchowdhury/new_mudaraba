<?php

namespace App\Console\Commands;

use App\Models\Director;
use App\Models\DirectorDueLedger;
use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\InvestorDueLedger;
use App\Models\InvestorProfitDueLedger;
use App\Models\MonthlySectorProfit;
use App\Models\Sector;
use App\Models\SectorDueLedger;
use App\Models\SectorInvestment;
use App\Models\SectorProfitDueLedger;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

/**
 * RestoreBusinessDataCommand — the inverse of mudaraba:reset-business-data.
 *
 * Puts business data (investors, sectors, directors, transactions, opening
 * balances, ledgers, monthly profits, adjustments, audit trail) back after a
 * reset or an accidental wipe — WITHOUT touching the login system: existing
 * users, employees, menus and permissions are never modified or deleted.
 *
 * Two recovery sources:
 *
 *   1. A pg_dump backup (custom format) — e.g. the pre-reset dump the reset
 *      command / reset-production.sh takes:
 *        php artisan mudaraba:restore-business-data \
 *            storage/app/private/backups/pre-reset-20261230-205827.dump
 *
 *      The dump is restored into a SCRATCH database first, migrated forward
 *      to the current schema (so backups from older schemas restore cleanly
 *      — e.g. retained earnings is dropped where the current code removed
 *      it), inspected, and only then copied into the live database.
 *
 *   2. The repo's January 2026 opening state (database/seeders/
 *      january_2026_data.json — the Excel-extracted real data) when no dump
 *      exists:
 *        php artisan mudaraba:restore-business-data --january
 *
 *      Mirrors January2026Seeder but non-destructively: existing rows are
 *      never overwritten, only missing master records, ledgers and opening
 *      transactions are created.
 *
 *   3. The repo's December 2026 master data (database/seeders/
 *      december_2026_data.json — the user-provided Excel lists: 163
 *      investors i01–i156 MuDaraba + i501–i507 MuRabaha, 16 sectors with
 *      s-codes, opening balances on BOTH ledger + transaction basis —
 *      BDT 165,483,500 reconciled on both sides):
 *        php artisan mudaraba:restore-business-data --december
 *
 *      The canonical recovery source for the 2027-01-02 auto-seed wipe.
 *      Reports which investor codes already exist (they are never modified)
 *      BEFORE writing anything, so a partial restore is never a surprise.
 *
 * Safety rails (mirrors the reset command):
 *   - Takes its own safety backup of the LIVE database first (pg_dump on
 *     PostgreSQL, file copy on SQLite) and refuses to run without one
 *     unless --skip-backup.
 *   - Refuses to restore over non-empty business tables unless --force.
 *   - --dry-run inspects the backup / reports what would happen only.
 *   - --with-users additionally brings back MISSING users and employees
 *     from the dump (e.g. after migrate:fresh wiped the users table —
 *     their original password hashes come back too). Existing users are
 *     never changed.
 *   - After any restore the E0001 superadmin login is verified to exist
 *     (created only if missing — see mudaraba:ensure-superadmin).
 *   - Writes a restore_business_data audit entry with before/after counts.
 */
class RestoreBusinessDataCommand extends Command
{
    /**
     * Business tables restored by this command — exactly the set
     * ResetBusinessDataCommand clears, so a restore puts back exactly what
     * a reset took away. Order: parents before children (FK-safe inserts).
     */
    protected const RESTORE_TABLES = [
        // Master records
        'investors', 'sectors', 'directors',

        // Transactions
        'investment_transactions', 'sector_investments', 'director_transactions',

        // Monthly profit inputs + summaries
        'monthly_sector_profit', 'monthly_profit_summary',

        // Due ledgers (snapshots)
        'investor_due_ledger', 'investor_profit_due_ledger',
        'sector_due_ledger', 'sector_profit_due_ledger',
        'director_due_ledger',

        // Monthly due / distribution detail
        'investor_monthly_due', 'investor_profit_monthly_due',
        'sector_monthly_due', 'sector_profit_monthly_due',
        'director_monthly_due', 'investor_monthly_profit_details',

        // Adjustments
        'profit_adjustments',

        // Audit trail
        'audit_logs',
    ];

    /** Columns referencing users.id — nulled when the referenced user does not exist. */
    protected const USER_REF_COLUMNS = ['created_by', 'updated_by', 'deleted_by', 'user_id'];

    protected $signature = 'mudaraba:restore-business-data
        {dump? : Path to a pg_dump custom-format backup (e.g. the pre-reset dump)}
        {--january : Restore the January 2026 opening state from the repo data (no dump needed)}
        {--december : Restore the December 2026 master data from the repo data (no dump needed)}
        {--force : Allow restoring even when business tables are not empty}
        {--dry-run : Inspect the backup and report only — change nothing}
        {--with-users : Also restore users/employees MISSING from the dump (never overwrites)}
        {--keep-scratch : Keep the scratch database for manual inspection}
        {--skip-backup : Proceed even when the pre-restore safety backup could not be taken}
        {--username=E0001 : Superadmin login verified after the restore}';

    protected $description = 'Restore business data (investors, sectors, transactions, balances, profits) from a backup, the repo January 2026 opening state, or the December 2026 master data — never touches existing users/logins';

    public function handle(): int
    {
        $dump = $this->argument('dump');
        $january = (bool) $this->option('january');
        $dryRun = (bool) $this->option('dry-run');

        if ((($dump !== null) ? 1 : 0) + ($january ? 1 : 0) + ((bool) $this->option('december') ? 1 : 0) !== 1) {
            $this->error('Give exactly one source: a dump file path, --january, or --december.');

            return self::FAILURE;
        }
        if ($dump !== null && DB::connection()->getDriverName() !== 'pgsql') {
            $this->error('Dump restore requires the PostgreSQL connection (the dump is a pg_dump).');
            $this->line('For the repo opening state on any driver, use: --january');

            return self::FAILURE;
        }

        // ── 1. Safety backup of the LIVE database before anything else ──
        if (! $dryRun) {
            if (! $this->takeLiveBackup() && ! $this->option('skip-backup')) {
                $this->error('No pre-restore safety backup could be taken.');
                $this->line('Fix the backup problem, or re-run with --skip-backup to accept the risk explicitly.');

                return self::FAILURE;
            }
        }

        // ── 2. Bring the live schema up to date (pending migrations only) ─
        // Plain `migrate` — NEVER migrate:fresh. The restore must run on the
        // schema the current code expects (e.g. retained earnings removed).
        if (! $dryRun && $this->call('migrate', ['--force' => true]) !== 0) {
            $this->error('Live database migrations failed — aborting restore.');

            return self::FAILURE;
        }

        $before = $this->tableCounts($this->restoreTables());

        if ($january) {
            return $this->restoreJanuary($before, $dryRun);
        }
        if ((bool) $this->option('december')) {
            return $this->restoreDecember($before, $dryRun);
        }

        return $this->restoreFromDump((string) $dump, $before, $dryRun);
    }

    /* ════════════════════════════════════════════════════════════════
       Source 1 — pg_dump backup (scratch-database restore)
       ════════════════════════════════════════════════════════════════ */

    private function restoreFromDump(string $dump, array $before, bool $dryRun): int
    {
        $path = realpath($dump);
        if ($path === false || ! is_file($path)) {
            $this->error("Backup file not found: {$dump}");

            return self::FAILURE;
        }

        // ── Validate the dump and count the tables with data inside it ──
        $list = $this->pgProcess(['pg_restore', '--list', $path]);
        if (! $list->isSuccessful()) {
            $this->error('Not a valid pg_dump custom-format backup: '.$path);
            $this->line($list->getErrorOutput());

            return self::FAILURE;
        }
        $dumpTables = collect(explode("\n", $list->getOutput()))
            ->filter(fn (string $l) => str_contains($l, ' TABLE DATA '))
            ->map(fn (string $l) => (string) preg_replace('/.* TABLE DATA\s+\S+\s+(\S+)\s+\S+\s*$/', '$1', $l));
        $this->info('Backup OK: '.basename($path).' ('.number_format((int) filesize($path) / 1024, 1).' KB, '
            .$dumpTables->count().' tables with data)');

        // ── Create the scratch database and restore the dump into it ──
        $scratch = 'mudaraba_restore_'.now()->format('Ymd_His');
        if (! $this->createScratchDatabase($scratch)) {
            return self::FAILURE;
        }

        try {
            if (! $this->restoreDumpIntoScratch($scratch, $path)) {
                return self::FAILURE;
            }

            // ── Migrate the scratch database forward to the CURRENT schema.
            // This is what makes backups from older schemas restorable:
            // e.g. retained earnings (present in pre-2027-01-01 backups) is
            // dropped exactly the way the code removed it in production.
            if (! $this->migrateScratch($scratch)) {
                return self::FAILURE;
            }

            // ── Inspect: what the backup actually holds ─────────────────
            $this->registerScratchConnection($scratch);
            $backupCounts = $this->tableCounts($this->restoreTables(), 'restore_scratch');
            $this->renderBackupReport($backupCounts);

            if ($dryRun) {
                $this->comment('Dry run — nothing written to the live database.');

                return self::SUCCESS;
            }

            // ── Guard: refuse to restore over non-empty business tables ─
            if (! $this->guardNonEmpty($before)) {
                return self::FAILURE;
            }

            // ── Copy business rows scratch → live ───────────────────────
            $liveUserIds = DB::table('users')->pluck('id')->flip();
            $restored = [];
            foreach (self::RESTORE_TABLES as $table) {
                if (! Schema::hasTable($table) || ! Schema::connection('restore_scratch')->hasTable($table)) {
                    continue;
                }
                $restored[$table] = $this->copyRows($table, $liveUserIds);
            }

            // ── Login recovery (--with-users): insert MISSING users only ─
            if ($this->option('with-users')) {
                $restored = array_merge(
                    $restored,
                    $this->restoreMissingLoginRows($liveUserIds)
                );
            } else {
                $this->line('Users untouched (pass --with-users to also restore missing logins from the backup).');
            }

            // ── Sidebar: seed the menu tree if it is still empty ────────
            $this->ensureMenusAndPermissions();

            // ── Sequences, cache, audit, verify ─────────────────────────
            $this->fixSequences(array_keys($restored));
            $this->finishRestore($before, 'dump:'.basename($path));
        } finally {
            if ($this->option('keep-scratch')) {
                $this->info("Scratch database kept for inspection: {$scratch}");
            } else {
                $this->dropScratchDatabase($scratch);
            }
        }

        return self::SUCCESS;
    }

    private function createScratchDatabase(string $scratch): bool
    {
        $c = $this->connectionConfig();
        $created = $this->pgProcess(['createdb', '-T', 'template0', '-h', $c['host'], '-p', $c['port'], '-U', $c['username'], $scratch]);

        if ($created->isSuccessful()) {
            return true;
        }

        // Common on VPS single-server setups: the app DB user cannot CREATE
        // DATABASE, but the command runs as root and can use peer auth.
        $fallback = new Process(['sudo', '-n', '-u', 'postgres', 'createdb', '--owner='.$c['username'], '-T', 'template0', $scratch]);
        $fallback->setTimeout(120)->run();

        if ($fallback->isSuccessful()) {
            $this->line('Scratch database created via sudo -u postgres.');

            return true;
        }

        $this->error("Could not create scratch database '{$scratch}': ".$created->getErrorOutput());
        $this->line('Grant CREATEDB to the app DB user, or run this command as root (peer auth), then retry.');

        return false;
    }

    private function restoreDumpIntoScratch(string $scratch, string $path): bool
    {
        $c = $this->connectionConfig();
        $this->line("Restoring backup into scratch database '{$scratch}'…");
        $restore = $this->pgProcess([
            'pg_restore', '--no-owner', '--no-privileges', '--exit-on-error',
            '-h', $c['host'], '-p', $c['port'], '-U', $c['username'], '-d', $scratch, $path,
        ], 600);

        if (! $restore->isSuccessful()) {
            $this->error('pg_restore into the scratch database failed: '.$restore->getErrorOutput());
            $this->line('The live database was NOT touched.');

            return false;
        }

        return true;
    }

    /**
     * Run `php artisan migrate --force` against the scratch database in a
     * subprocess — real env vars override .env (immutable Dotenv), so only
     * DB_DATABASE changes; everything else comes from the app's .env.
     */
    private function migrateScratch(string $scratch): bool
    {
        $c = $this->connectionConfig();
        $this->line('Migrating scratch database to the current schema…');
        $migrate = new Process(
            [PHP_BINARY, base_path('artisan'), 'migrate', '--force'],
            base_path(),
            [
                'DB_CONNECTION' => 'pgsql',
                'DB_HOST' => $c['host'],
                'DB_PORT' => $c['port'],
                'DB_DATABASE' => $scratch,
                'DB_USERNAME' => $c['username'],
                'DB_PASSWORD' => $c['password'],
                'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            ],
        );
        $migrate->setTimeout(600)->run();

        if (! $migrate->isSuccessful()) {
            $this->error('Scratch migration failed: '.$migrate->getErrorOutput());
            $this->line('The live database was NOT touched.');

            return false;
        }

        return true;
    }

    /**
     * Copy every row of $table from the scratch connection into the live
     * database. Preserves original ids (keeps FK relationships inside the
     * copied set intact), skips ids already present, and nulls user
     * references that do not exist in the live users table.
     *
     * @param  Collection<int, int>  $liveUserIds
     */
    private function copyRows(string $table, Collection $liveUserIds): int
    {
        $cols = collect(Schema::connection('restore_scratch')->getColumnListing($table))
            ->intersect(Schema::getColumnListing($table));

        $inserted = 0;
        $takenIds = DB::table($table)->pluck('id')->flip();

        DB::connection('restore_scratch')->table($table)
            ->orderBy('id')
            ->chunk(200, function ($rows) use ($table, $cols, $liveUserIds, $takenIds, &$inserted): void {
                $batch = [];
                foreach ($rows as $row) {
                    $data = (array) $row;
                    if (($data['id'] ?? null) !== null && $takenIds->has($data['id'])) {
                        continue; // never overwrite an existing row
                    }
                    $values = collect($data)->only($cols);
                    foreach (self::USER_REF_COLUMNS as $ref) {
                        if ($values->has($ref) && $values->get($ref) !== null && ! $liveUserIds->has($values->get($ref))) {
                            $values->put($ref, null);
                        }
                    }
                    $batch[] = $values->all();
                    if (($data['id'] ?? null) !== null) {
                        $takenIds->put($data['id'], true);
                    }
                }
                if ($batch !== []) {
                    DB::table($table)->insert($batch);
                    $inserted += count($batch);
                }
            });

        return $inserted;
    }

    /**
     * Insert users/employees/menus/permissions that are MISSING in the live
     * database — e.g. after migrate:fresh wiped users. Rows whose id or
     * username already exist are skipped, never overwritten, so every
     * existing login (and its password) stays exactly as it is.
     *
     * @param  Collection<int, int>  $liveUserIds
     * @return array<string, int> restored table → row count
     */
    private function restoreMissingLoginRows(Collection $liveUserIds): array
    {
        $restored = [];
        $scratch = fn (string $t) => Schema::connection('restore_scratch')->hasTable($t);

        // Employees first — users.employee_id references them.
        if ($scratch('employees')) {
            $liveEmployeeIds = DB::table('employees')->pluck('id')->flip();
            $missing = DB::connection('restore_scratch')->table('employees')
                ->orderBy('id')->get()
                ->reject(fn ($e) => $liveEmployeeIds->has($e->id));
            if ($missing->isNotEmpty()) {
                $cols = collect(Schema::getColumnListing('employees'));
                $rows = $missing->map(fn ($e) => collect((array) $e)
                    ->only($cols)
                    ->map(fn ($v, $k) => in_array($k, self::USER_REF_COLUMNS, true) && $v !== null && ! $liveUserIds->has($v) ? null : $v)
                    ->all())->all();
                DB::table('employees')->insert($rows);
                $restored['employees'] = count($rows);
                $this->info('Restored '.count($rows).' missing employee(s).');
            }
        }

        if ($scratch('users')) {
            $liveUserIds = DB::table('users')->pluck('id')->flip();
            $liveUsernames = DB::table('users')->pluck('username')->map(fn ($u) => strtolower((string) $u))->flip();
            $missing = DB::connection('restore_scratch')->table('users')
                ->orderBy('id')->get()
                ->reject(fn ($u) => $liveUserIds->has($u->id) || $liveUsernames->has(strtolower((string) $u->username)));
            if ($missing->isNotEmpty()) {
                $cols = collect(Schema::getColumnListing('users'));
                $liveEmployeeIds = DB::table('employees')->pluck('id')->flip();
                $rows = $missing->map(fn ($u) => collect((array) $u)
                    ->only($cols)
                    ->map(fn ($v, $k) => $k === 'employee_id' && $v !== null && ! $liveEmployeeIds->has($v) ? null : $v)
                    ->all())->all();
                DB::table('users')->insert($rows);
                $restored['users'] = count($rows);
                $this->info('Restored '.count($rows).' missing user login(s) — with their original passwords.');
            } else {
                $this->line('No missing users found in the backup — existing logins kept as-is.');
            }
        }

        // Menus + permissions: only when the live menu tree is EMPTY (a
        // partially-filled menu tree cannot be merged safely).
        $liveMenus = (int) DB::table('menus')->count();
        if ($liveMenus === 0 && $scratch('menus')) {
            $restored['menus'] = $this->copyWholeTable('menus');
            $restored['user_permissions'] = $this->copyWholeTable('user_permissions', true);
            $this->info('Restored menus + permissions (sidebar was empty).');
        } elseif ($liveMenus > 0) {
            $this->line("Menus already present ({$liveMenus}) — left untouched.");
        }

        return $restored;
    }

    /**
     * Copy a whole table scratch → live. Ids are preserved so cross-table
     * references inside the copy stay valid (target tables are empty when
     * this is called). With $onlyExistingUsers, rows whose user_id is not
     * present in the live users table are skipped (never grant another
     * user's permissions by accident).
     */
    private function copyWholeTable(string $table, bool $onlyExistingUsers = false): int
    {
        if (! Schema::connection('restore_scratch')->hasTable($table)) {
            return 0;
        }
        $cols = collect(Schema::connection('restore_scratch')->getColumnListing($table))
            ->intersect(Schema::getColumnListing($table));
        $liveUserIds = $onlyExistingUsers ? DB::table('users')->pluck('id')->flip() : null;

        $copied = 0;
        DB::connection('restore_scratch')->table($table)
            ->orderBy('id')
            ->chunk(200, function ($rows) use ($table, $cols, $liveUserIds, &$copied): void {
                $batch = [];
                foreach ($rows as $row) {
                    if ($liveUserIds !== null && (! property_exists($row, 'user_id') || ! $liveUserIds->has($row->user_id))) {
                        continue;
                    }
                    $batch[] = collect((array) $row)->only($cols)->all();
                }
                if ($batch !== []) {
                    DB::table($table)->insert($batch);
                    $copied += count($batch);
                }
            });

        return $copied;
    }

    private function dropScratchDatabase(string $scratch): void
    {
        $c = $this->connectionConfig();
        $dropped = $this->pgProcess(['dropdb', '--force', '-h', $c['host'], '-p', $c['port'], '-U', $c['username'], $scratch]);
        if (! $dropped->isSuccessful()) {
            $fallback = new Process(['sudo', '-n', '-u', 'postgres', 'dropdb', '--force', $scratch]);
            $fallback->setTimeout(120)->run();
        }
        $this->line("Scratch database '{$scratch}' dropped.");
    }

    /* ════════════════════════════════════════════════════════════════
       Source 2 — January 2026 opening state (repo JSON, any driver)
       ════════════════════════════════════════════════════════════════ */

    private function restoreJanuary(array $before, bool $dryRun): int
    {
        $path = database_path('seeders/january_2026_data.json');
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['investors'], $data['sectors'])) {
            $this->error("Invalid January 2026 data file: {$path}");

            return self::FAILURE;
        }

        if (! $dryRun && ! $this->guardNonEmpty($before)) {
            return self::FAILURE;
        }

        $invTotal = (int) array_sum(array_column($data['investors'], 'inv'));
        $secTotal = (int) array_sum(array_column($data['sectors'], 'inv'));
        $estTotal = (int) array_sum(array_column($data['sectors'], 'estimated'));
        $actTotal = (int) array_sum(array_column($data['sectors'], 'actual'));
        $this->info(sprintf(
            'January 2026 opening state: %d investors, %d sectors, investment %s, estimated profit %s, actual profit %s.',
            count($data['investors']), count($data['sectors']),
            number_format($invTotal), number_format($estTotal), number_format($actTotal)
        ));

        if ($dryRun) {
            $this->comment('Dry run — nothing written.');

            return self::SUCCESS;
        }

        // ── Login first: ensure the superadmin exists (create-only) ────
        $this->call('mudaraba:ensure-superadmin', ['--username' => (string) $this->option('username')]);

        // ── Menus + permissions if the sidebar is empty ────────────────
        $this->ensureMenusAndPermissions();

        $adminId = DB::table('users')->where('username', (string) $this->option('username'))->value('id');

        DB::transaction(function () use ($data, $adminId): void {
            // ── M/Y director ────────────────────────────────────────────
            $director = Director::firstOrCreate(['name' => 'Sajid (M/Y)'], ['is_my' => true]);
            DirectorDueLedger::firstOrCreate(['director_id' => $director->id], ['due' => 0]);

            // ── Sectors: master record, capital due, opening allocation,
            //    January profit entry — the same shape January2026Seeder
            //    writes, but insert-missing instead of wipe-and-recreate.
            foreach ($data['sectors'] as $s) {
                $sector = Sector::firstOrCreate(['name' => $s['name']], ['status' => 'active']);
                SectorDueLedger::firstOrCreate(['sector_id' => $sector->id], ['due' => (int) $s['inv']]);
                SectorProfitDueLedger::firstOrCreate(['sector_id' => $sector->id], ['due' => 0]);

                MonthlySectorProfit::firstOrCreate(
                    ['sector_id' => $sector->id, 'profit_month' => '2026-01-01'],
                    [
                        'estimated_profit' => (int) $s['estimated'],
                        'actual_profit' => (int) $s['actual'],
                        'status' => 'finalized',
                        'transaction_date' => '2026-01-14',
                        'created_by' => $adminId,
                    ],
                );

                if ($s['inv'] > 0 && ! SectorInvestment::where('sector_id', $sector->id)->exists()) {
                    SectorInvestment::create([
                        'sector_id' => $sector->id,
                        'amount' => (int) $s['inv'],
                        'type' => 'add',
                        'transaction_date' => '2026-01-01',
                        'remarks' => 'January 2026 opening sector allocation',
                        'created_by' => $adminId,
                    ]);
                }
            }

            // ── Investors: master record, capital due, opening deposit
            //    transaction (the distribution engine reads transactions,
            //    not ledgers — see OpeningBalanceService).
            foreach ($data['investors'] as $inv) {
                $investor = Investor::firstOrCreate(
                    ['name' => $inv['name']],
                    [
                        'reference' => ! empty($inv['ref']) ? $inv['ref'] : null,
                        'mobile' => null,
                        'address' => null,
                        'deed_ratio' => $inv['deed'],
                        'start_profit_month' => '2025-01-01',
                        'end_profit_month' => '2030-12-31',
                        'status' => 'active',
                    ],
                );
                InvestorDueLedger::firstOrCreate(['investor_id' => $investor->id], ['due' => (int) $inv['inv']]);
                InvestorProfitDueLedger::firstOrCreate(['investor_id' => $investor->id], ['due' => 0]);

                if ($inv['inv'] > 0 && ! InvestmentTransaction::where('investor_id', $investor->id)->exists()) {
                    InvestmentTransaction::create([
                        'investor_id' => $investor->id,
                        'amount' => (int) $inv['inv'],
                        'type' => 'add',
                        'transaction_month' => '2026-01-01',
                        'transaction_date' => '2026-01-01',
                        'remarks' => 'January 2026 opening investment',
                        'created_by' => $adminId,
                    ]);
                }
            }
        });

        $this->finishRestore($before, 'january_json');
        $this->line(sprintf('  Cash in Hand: %s', number_format($invTotal - $secTotal)));

        return self::SUCCESS;
    }

    /* ════════════════════════════════════════════════════════════════
       Source 3 — December 2026 master data (repo JSON, any driver)
       The canonical recovery source for the 2027-01-02 auto-seed wipe.
       ════════════════════════════════════════════════════════════════ */

    private function restoreDecember(array $before, bool $dryRun): int
    {
        $path = database_path('seeders/december_2026_data.json');
        $data = json_decode((string) file_get_contents($path), true);
        if (! is_array($data) || ! isset($data['investors'], $data['sectors'])) {
            $this->error("Invalid December 2026 data file: {$path}");

            return self::FAILURE;
        }

        $invTotal = (int) array_sum(array_column($data['investors'], 'amount'));
        $secTotal = (int) array_sum(array_column($data['sectors'], 'amount'));
        $depositors = count(array_filter($data['investors'], fn ($i) => $i['amount'] > 0));
        $funded = count(array_filter($data['sectors'], fn ($s) => $s['amount'] > 0));
        $this->info(sprintf(
            'December 2026 master data: %d investors (%d with opening balance), %d sectors (%d funded) — investment %s, allocated %s.',
            count($data['investors']), $depositors, count($data['sectors']), $funded,
            number_format($invTotal), number_format($secTotal)
        ));

        if ($invTotal !== $secTotal) {
            $this->error("The data file does not reconcile (investors {$invTotal} vs sectors {$secTotal}) — refusing.");

            return self::FAILURE;
        }

        // ── Pre-flight: master records that already exist are KEPT as-is
        // (the import is insert-missing only) — surface them BEFORE writing
        // so a partial restore is never a surprise. E.g. after a --january
        // restore, i01–i158 exist with January names and would be skipped.
        $codes = array_column($data['investors'], 'code');
        $existingCodes = Investor::whereIn('investor_code', $codes)
            ->orderBy('investor_code')->pluck('investor_code')->all();
        $existingSectors = Sector::whereIn('name', array_column($data['sectors'], 'name'))->count();
        if ($existingCodes !== [] || $existingSectors > 0) {
            $this->warn('Existing master records are kept exactly as they are — only MISSING rows are created:');
            if ($existingCodes !== []) {
                $shown = array_slice($existingCodes, 0, 10);
                $this->line('  investors already present: '.count($existingCodes)
                    .' ('.implode(', ', $shown).(count($existingCodes) > 10 ? ', …' : '').') — skipped, never modified');
            }
            if ($existingSectors > 0) {
                $this->line("  sectors already present: {$existingSectors} — s-codes filled in only where blank");
            }
            $this->line('  If these are stale rows you want replaced, restore a pg_dump backup instead (this command never overwrites).');
        }

        if (! $dryRun && ! $this->guardNonEmpty($before)) {
            return self::FAILURE;
        }

        if ($dryRun) {
            $this->comment('Dry run — nothing written.');

            return self::SUCCESS;
        }

        // ── Login + sidebar repairs first (both create-only) ──────────
        $this->call('mudaraba:ensure-superadmin', ['--username' => (string) $this->option('username')]);
        $this->ensureMenusAndPermissions();

        if ($this->call('db:seed', ['--class' => 'December2026Seeder', '--force' => true]) !== 0) {
            $this->error('December 2026 import failed — the importer rolled back and nothing was finalized. See the error above.');

            return self::FAILURE;
        }

        $this->finishRestore($before, 'december_json');
        $this->line(sprintf('  Cash in Hand: %s', number_format($invTotal - $secTotal)));

        return self::SUCCESS;
    }

    /* ════════════════════════════════════════════════════════════════
       Shared helpers
       ════════════════════════════════════════════════════════════════ */

    /** Safety backup of the LIVE database before restoring into it. */
    private function takeLiveBackup(): bool
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $file = config('database.connections.sqlite.database');
            if ($file === ':memory:' || ! is_file((string) $file)) {
                return true; // in-memory test DB — nothing to back up
            }
            $dir = storage_path('app/private/backups');
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $target = $dir.'/pre-restore-'.now()->format('Ymd-His').'.sqlite';
            copy((string) $file, $target);
            $this->info('Pre-restore backup written: '.$target.' ('.number_format((int) filesize($target) / 1024, 1).' KB)');

            return true;
        }

        if (DB::connection()->getDriverName() !== 'pgsql') {
            $this->warn('No backup strategy for driver "'.DB::connection()->getDriverName().'".');

            return false;
        }

        $binary = trim((string) shell_exec('command -v pg_dump'));
        if ($binary === '') {
            $this->warn('pg_dump not found in PATH.');

            return false;
        }

        $dir = storage_path('app/private/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $path = $dir.'/pre-restore-'.now()->format('Ymd-His').'.dump';
        $c = $this->connectionConfig();
        $dump = $this->pgProcess([$binary, '-Fc', '-h', $c['host'], '-p', $c['port'], '-U', $c['username'], '-f', $path, $c['database']], 600);

        if (! $dump->isSuccessful()) {
            $this->warn('pg_dump failed: '.$dump->getErrorOutput());

            return false;
        }

        $this->info('Pre-restore backup written: '.$path.' ('.number_format((int) filesize($path) / 1024, 1).' KB)');

        return true;
    }

    /**
     * Refuse to restore over non-empty business tables unless --force —
     * restoring into a partially re-entered database is ambiguous.
     *
     * audit_logs is exempt: mudaraba:reset-business-data leaves exactly one
     * row (the reset entry itself), and audit history is never a reason to
     * block recovery.
     */
    private function guardNonEmpty(array $before): bool
    {
        $nonEmpty = collect($before)->except('audit_logs')->filter(fn ($count) => $count > 0);
        if ($nonEmpty->isEmpty()) {
            return true;
        }

        if (! $this->option('force')) {
            $this->error('Business tables are not empty: '.$nonEmpty->map(fn ($c, $t) => "{$t}={$c}")->implode(', '));
            $this->line('Restoring over existing rows could duplicate data. Inspect with --dry-run,');
            $this->line('or pass --force to insert-missing anyway (existing rows are never overwritten).');

            return false;
        }

        $this->warn('Non-empty business tables (--force): '.$nonEmpty->map(fn ($c, $t) => "{$t}={$c}")->implode(', ').' — inserting missing rows only.');

        return true;
    }

    /**
     * Postgres sequences are not advanced by explicit-id inserts — point
     * each sequence past the restored max(id) so NEW rows get sane ids.
     *
     * @param  array<int, string>  $tables
     */
    private function fixSequences(array $tables): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'id')) {
                DB::statement(sprintf(
                    "SELECT setval(pg_get_serial_sequence('%s', 'id'), (SELECT COALESCE(MAX(id), 0) + 1 FROM %s), false)",
                    $table, $table
                ));
            }
        }
    }

    /** Cache flush + audit entry + verification report + login check. */
    private function finishRestore(array $before, string $source): void
    {
        Cache::flush(); // stale dashboard KPI cache would show old totals

        $after = $this->tableCounts($this->restoreTables());
        DB::table('audit_logs')->insert([
            'user_id' => null,
            'action' => 'restore_business_data',
            'entity_type' => 'system',
            'entity_id' => null,
            'before_data' => json_encode($before),
            'after_data' => json_encode([
                'source' => $source,
                'counts' => $after,
                'run_by' => get_current_user(),
                'with_users' => (bool) $this->option('with-users'),
            ]),
            'created_at' => now(),
        ]);

        $rows = [];
        foreach ($after as $table => $count) {
            $delta = $count - ($before[$table] ?? 0);
            $rows[] = [$table, (string) ($before[$table] ?? 0), (string) $count, ($delta > 0 ? '+' : '').$delta];
        }
        $this->table(['Table', 'Before', 'After', 'Δ'], $rows);

        $this->verifyLoginExists();
    }

    /** Non-destructive E0001 check — create only when missing. */
    private function verifyLoginExists(): void
    {
        $username = (string) $this->option('username');
        if (DB::table('users')->where('username', $username)->exists()) {
            $this->info("Login '{$username}' present — existing users were never touched.");
        } else {
            $this->call('mudaraba:ensure-superadmin', ['--username' => $username]);
        }
    }

    /**
     * The sidebar renders from the menus table — after a wipe it is empty
     * and the UI shows only the hardcoded Dashboard item. Seed the canonical
     * tree when it is missing (idempotent firstOrCreate per menu — an
     * existing menu tree is never touched). Runs in BOTH restore modes,
     * regardless of --with-users.
     */
    private function ensureMenusAndPermissions(): void
    {
        if ((int) DB::table('menus')->count() > 0) {
            return;
        }

        $this->call('db:seed', ['--class' => 'MenuSeeder', '--force' => true]);
        $this->call('db:seed', ['--class' => 'UserPermissionSeeder', '--force' => true]);
        $this->info('Menus + permissions seeded — the sidebar menu tree was empty.');
    }

    /**
     * @param  array<int, string>  $tables
     * @return array<string, int> row counts for tables that exist
     */
    private function tableCounts(array $tables, ?string $connection = null): array
    {
        $counts = [];
        foreach ($tables as $table) {
            if ($connection === null ? Schema::hasTable($table) : Schema::connection($connection)->hasTable($table)) {
                $counts[$table] = (int) DB::connection($connection ?? config('database.default'))->table($table)->count();
            }
        }

        return $counts;
    }

    /** @return array{host: string, port: string, username: string, password: string, database: string} */
    private function connectionConfig(): array
    {
        $c = config('database.connections.'.config('database.default'));

        return [
            'host' => (string) ($c['host'] ?? '127.0.0.1'),
            'port' => (string) ($c['port'] ?? 5432),
            'username' => (string) ($c['username'] ?? ''),
            'password' => (string) ($c['password'] ?? ''),
            'database' => (string) ($c['database'] ?? ''),
        ];
    }

    /**
     * Register restore_scratch as a runtime connection (same server as live,
     * different database) so the copy step can query both sides.
     */
    private function registerScratchConnection(string $scratch): void
    {
        $config = config('database.connections.'.config('database.default'));
        $config['database'] = $scratch;
        config(['database.connections.restore_scratch' => $config]);
        DB::purge('restore_scratch');
    }

    /** @param  array<string, int>  $backupCounts */
    private function renderBackupReport(array $backupCounts): void
    {
        $this->line('');
        $this->line('── Backup contents (migrated forward to the current schema) ──');
        $this->table(
            ['Table', 'Rows in backup'],
            collect($backupCounts)
                ->map(fn ($count, $table) => [$table, $count > 0 ? (string) $count : '— empty —'])
                ->values()
                ->all()
        );
    }

    /** Tables that exist from the restore list. @return array<int, string> */
    private function restoreTables(): array
    {
        return array_values(array_filter(
            self::RESTORE_TABLES,
            fn (string $t) => Schema::hasTable($t)
        ));
    }

    /** Run a pg client binary with the live connection credentials. */
    private function pgProcess(array $command, int $timeout = 120): Process
    {
        $c = $this->connectionConfig();
        $process = new Process($command, null, ['PGPASSWORD' => $c['password'], 'PATH' => getenv('PATH') ?: '/usr/bin:/bin']);
        $process->setTimeout($timeout)->run();

        return $process;
    }
}
