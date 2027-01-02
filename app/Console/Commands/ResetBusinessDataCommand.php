<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * ResetBusinessDataCommand — wipes ALL business data and returns the system
 * to a brand-new, first-run state, WITHOUT touching the login system.
 *
 * What is deleted (every business table is emptied, sequences restarted):
 *   investors, sectors, directors (+ all three due-ledger pairs)
 *   investment_transactions, sector_investments, director_transactions
 *   monthly_sector_profit, investor_monthly_profit_details, monthly_profit_summary
 *   advance_profit_adjustments (A/B), profit_adjustments
 *   audit_logs (cleared, then one fresh entry recording this reset)
 *
 * What is KEPT (the login system and app scaffolding):
 *   users (passwords/roles/status untouched), employees (user accounts point
 *   at them), menus, user_permissions — plus sessions, cache, queue and
 *   migrations infrastructure.
 *
 * After the reset every list is empty and every financial amount is 0 by
 * construction — balances live in the (now empty) due-ledger/profit tables,
 * and the UI renders a missing ledger as 0.
 *
 * Safety rails:
 *   - Interactive confirmation unless --force.
 *   - On PostgreSQL the command first attempts a pg_dump backup into
 *     storage/app/private/backups/ — if no backup can be taken it refuses
 *     to run unless --skip-backup is passed explicitly.
 *   - The truncation runs inside a DB transaction (atomic on PostgreSQL).
 *
 * Production usage (on the VPS, from the app root — prefer the wrapper
 * script reset-production.sh, which keeps its own dump in /root/mudaraba-backups/):
 *   php artisan mudaraba:reset-business-data --force
 */
class ResetBusinessDataCommand extends Command
{
    /**
     * Business tables to clear. Children are listed before parents for the
     * SQLite delete loop; the PostgreSQL path truncates them in one
     * statement, so ordering does not matter there.
     */
    protected const CLEARED_TABLES = [
        // Profit adjustments (all flavours)
        'profit_adjustments',
        'advance_profit_adjustments',
        'advance_profit_adjustments_type_a',
        'advance_profit_adjustments_type_b',

        // Monthly ledgers + profit distribution (children first)
        'investor_profit_monthly_due', 'investor_profit_due_ledger',
        'investor_monthly_due', 'investor_due_ledger',
        'investor_monthly_profit_details',
        'sector_profit_monthly_due', 'sector_profit_due_ledger',
        'sector_monthly_due', 'sector_due_ledger',
        'director_monthly_due', 'director_due_ledger',
        'monthly_profit_summary', 'monthly_sector_profit',

        // Transactions
        'sector_investments', 'investment_transactions', 'director_transactions',

        // Master records
        'audit_logs', 'investors', 'sectors', 'directors',
    ];

    /** Login system + app scaffolding that must survive the reset. */
    protected const PRESERVED_TABLES = [
        'users', 'employees', 'menus', 'user_permissions',
    ];

    protected $signature = 'mudaraba:reset-business-data
        {--force : Skip the interactive confirmation prompt}
        {--skip-backup : Proceed even when no pg_dump backup could be taken}';

    protected $description = 'Delete ALL business data (investors, sectors, directors, transactions, balances, profits) and keep users/logins — brand-new-installation state';

    public function handle(): int
    {
        // ── 0. Resolve the tables that actually exist ───────────────────
        // The legacy advance_profit_adjustments* migrations were superseded
        // by 2026_08_30_150836, which DROPS them — so they are not present
        // on any fully-migrated database. Never hard-fail on drift: clear
        // what exists, and say what was skipped.
        $tables = array_values(array_filter(
            self::CLEARED_TABLES,
            fn (string $t) => Schema::hasTable($t)
        ));
        $missing = array_values(array_diff(self::CLEARED_TABLES, $tables));
        if ($missing !== []) {
            $this->line('Not present in this schema (skipped): '.implode(', ', $missing));
        }

        // ── 1. Confirm what will be lost ────────────────────────────────
        if (! $this->option('force') && ! $this->confirmReset()) {
            $this->warn('Aborted — nothing was changed.');

            return self::FAILURE;
        }

        // ── 2. Take a safety backup (PostgreSQL only) ───────────────────
        $backupPath = null;
        if (DB::connection()->getDriverName() === 'pgsql') {
            $backupPath = $this->attemptBackup();

            if ($backupPath === null && ! $this->option('skip-backup')) {
                $this->error('No backup could be taken (pg_dump missing or failed).');
                $this->line('Run the reset from reset-production.sh, take a manual pg_dump first,');
                $this->line('or re-run with --skip-backup to accept the risk explicitly.');

                return self::FAILURE;
            }
        }

        // ── 3. Snapshot row counts for the audit record ─────────────────
        $snapshot = [];
        foreach (array_merge($tables, self::PRESERVED_TABLES) as $t) {
            $snapshot[$t] = (int) DB::table($t)->count();
        }

        $this->info('Resetting… (this can take a moment on a large database)');

        // ── 4. Truncate business tables ─────────────────────────────────
        DB::transaction(function () use ($tables) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                // One atomic statement — CASCADE handles foreign keys in any
                // order, RESTART IDENTITY makes new records start at 1 again.
                DB::statement('TRUNCATE TABLE '.implode(', ', $tables).' RESTART IDENTITY CASCADE');
            } else {
                // SQLite (dev/tests): no TRUNCATE — delete row by row with
                // FK constraints suspended, and reset the autoincrement.
                Schema::disableForeignKeyConstraints();
                foreach ($tables as $t) {
                    DB::table($t)->truncate();
                }
                Schema::enableForeignKeyConstraints();
            }
        });

        // ── 5. Record the reset itself in the (fresh) audit log ─────────
        $after = [
            'cleared_tables' => count($tables),
            'preserved_tables' => self::PRESERVED_TABLES,
            'preserved_row_counts' => array_intersect_key(
                $snapshot, array_flip(self::PRESERVED_TABLES)
            ),
            'run_by' => get_current_user(),
            'backup' => $backupPath ?? 'none',
        ];
        DB::table('audit_logs')->insert([
            'user_id' => null,          // CLI run — no acting web user
            'action' => 'reset_business_data',
            'entity_type' => 'system',
            'entity_id' => null,
            'before_data' => json_encode($snapshot),
            'after_data' => json_encode($after),
            'created_at' => now(),
        ]);

        // Stale dashboard KPI cache would show old totals for up to 5 min.
        Cache::flush();

        // ── 6. Verify: business tables empty, logins intact ─────────────
        $failures = [];
        $rows = [];
        foreach ($tables as $t) {
            // audit_logs is truncated too, but this reset just wrote its
            // own entry into it — exactly one row is the correct end state.
            $expected = $t === 'audit_logs' ? 1 : 0;
            $count = (int) DB::table($t)->count();
            $ok = $count === $expected;
            $rows[] = [$t, $ok ? ($expected === 0 ? '✓ empty' : '✓ reset entry') : "✗ {$count} rows"];
            if (! $ok) {
                $failures[] = "{$t} should have {$expected} rows, has {$count}";
            }
        }
        foreach (self::PRESERVED_TABLES as $t) {
            $count = (int) DB::table($t)->count();
            $before = $snapshot[$t];
            $ok = $count === $before;
            $rows[] = [$t, $ok ? "✓ preserved ({$count})" : "✗ was {$before}, now {$count}"];
            if (! $ok) {
                $failures[] = "{$t} changed: {$before} → {$count}";
            }
        }
        $this->table(['Table', 'Status'], $rows);

        if ($failures !== []) {
            $this->error('VERIFICATION FAILED — restore from the backup and investigate: '.implode('; ', $failures));

            return self::FAILURE;
        }

        // ── 7. Summary ──────────────────────────────────────────────────
        $userCount = $snapshot['users'];
        $this->info('');
        $this->info('═══════════════════════════════════════════════════');
        $this->info('  ✅ Business data reset complete — fresh state');
        $this->info('');
        $this->info('  Cleared:   '.count($tables).' tables (investors, sectors,');
        $this->info('             directors, transactions, ledgers, profits,');
        $this->info('             adjustments, audit logs)');
        $this->info("  Preserved: {$userCount} user(s) with unchanged passwords,");
        $this->info('             plus employees, menus and permissions.');
        $this->info('  All balances and financial parameters are now 0.');
        if ($backupPath) {
            $this->info("  Backup:    {$backupPath}");
        }
        $this->info('');
        $this->info('  Log in with the existing credentials — everything');
        $this->info('  else can be re-entered from scratch.');
        $this->info('═══════════════════════════════════════════════════');

        return self::SUCCESS;
    }

    /**
     * Interactive confirmation listing what will be lost.
     * Returns false when running non-interactively without --force.
     */
    private function confirmReset(): bool
    {
        if (! $this->input->isInteractive()) {
            $this->error('Refusing to reset without --force in non-interactive mode.');

            return false;
        }

        $this->warn('This will PERMANENTLY DELETE all business data:');
        $this->line('  investors, sectors, directors, transactions, balances,');
        $this->line('  monthly profits, adjustments, audit logs.');
        $this->info('Users, employees, menus and permissions (the login system) are KEPT.');

        return $this->confirm('Type yes to continue', false);
    }

    /**
     * Best-effort pg_dump backup into storage/app/private/backups/.
     * Returns the dump path, or null when pg_dump is unavailable or fails.
     */
    private function attemptBackup(): ?string
    {
        $connection = config('database.connections.pgsql');
        $binary = trim((string) shell_exec('command -v pg_dump'));

        if ($binary === '') {
            $this->warn('pg_dump not found in PATH — skipping automatic backup.');

            return null;
        }

        $dir = storage_path('app/private/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $path = $dir.'/pre-reset-'.now()->format('Ymd-His').'.dump';
        $process = new Process([
            $binary,
            '-Fc',                          // custom format, pg_restore-ready
            '-h', (string) ($connection['host'] ?? '127.0.0.1'),
            '-p', (string) ($connection['port'] ?? 5432),
            '-U', (string) ($connection['username'] ?? ''),
            '-f', $path,
            (string) ($connection['database'] ?? ''),
        ], null, ['PGPASSWORD' => (string) ($connection['password'] ?? '')]);
        $process->setTimeout(600);

        try {
            $process->mustRun();
        } catch (Throwable $e) {
            $this->warn('pg_dump failed: '.$process->getErrorOutput());

            return null;
        }

        $size = number_format((int) filesize($path) / 1024, 1);

        $this->info("Backup written: {$path} ({$size} KB)");

        return $path;
    }
}
