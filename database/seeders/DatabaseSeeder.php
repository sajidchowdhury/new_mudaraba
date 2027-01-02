<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // GUARD (since 2027-01-02) — never run the destructive CleanStartSeeder
        // on a database that already has data. Before this guard a plain
        // `php artisan db:seed` — and the Docker entrypoint's first-run
        // auto-seed, which fires whenever storage/app/.seeded is missing,
        // e.g. a fresh clone paired with an existing Postgres volume —
        // TRUNCATED users, menus, permissions and every business table.
        // That is exactly how live data was lost once. Recovery for that
        // incident: mudaraba:restore-business-data --december.
        if ($this->databaseHasData() && ! env('MUDARABA_FORCE_CLEAN_SEED')) {
            $this->command?->warn('Database already has data — CleanStartSeeder skipped (it would TRUNCATE every table).');
            $this->command?->warn('Non-destructive repair instead: E0001 login, sidebar menus, permissions (firstOrCreate — nothing is overwritten).');

            $this->call(UserSeeder::class);
            $this->call(MenuSeeder::class);
            $this->call(UserPermissionSeeder::class);

            $this->command?->line('To restore the December 2026 master data:  php artisan mudaraba:restore-business-data --december');

            return;
        }

        // Default (empty database only): clean empty state — all
        // investors/sectors at 0 balance. Use this for step-by-step testing
        // of the system workflow.
        //
        // To load the canonical July 2026 reference data instead:
        //   php artisan db:seed --class=July2026Seeder
        //
        // To load only January 2026 data:
        //   php artisan db:seed --class=January2026Seeder
        //
        // To force a clean re-seed on a populated database (DESTROYS all
        // data — think twice):
        //   MUDARABA_FORCE_CLEAN_SEED=1 php artisan db:seed --force
        $this->call([
            CleanStartSeeder::class,
        ]);
    }

    /** True when any core table already holds rows (users, investors, sectors or menus). */
    private function databaseHasData(): bool
    {
        foreach (['users', 'investors', 'sectors', 'menus'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                return true;
            }
        }

        return false;
    }
}
