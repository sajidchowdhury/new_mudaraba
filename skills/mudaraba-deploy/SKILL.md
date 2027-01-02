---
name: mudaraba-deploy
description: Deploy, update, back up, and operate the Mudaraba Laravel app on its production VPS (single server, subfolder deployment under an existing site, PostgreSQL). Encodes the repo's real scripted workflow — deploy-to-vps.sh (first install only), vps-pull-deploy.sh (every update), fix-nginx-perf.sh (nginx tuning), pull-from-vps.sh (backups) — plus the DEPLOYMENT.md smoke tests, and the gotchas that protect live financial data. Use this skill whenever the user mentions deploying, the VPS, the server, nginx, going live, site slowness or performance after a mudaraba change, backups, restoring the database, pulling production data to local, or rollback. Trigger even for vague asks like "put mudaraba online", "update the server", "site got slow", or "save a copy of the DB". Always confirm before any production-mutating step.
---

# Mudaraba VPS deployment & operations runbook

This app holds real investor money records. The scripts automate most of the work but have sharp edges — the worst one is a seeder that destroys all data if a script is rerun carelessly. The workflow below is built around preventing that. These are the ground truths (verified against the scripts — DEPLOYMENT.md partially diverges from them):

- **Deployment shape:** the app lives in a **subfolder `/mudaraba` under an existing site** on the VPS (nginx `alias` to `public/`), not its own domain.
- **First install vs update:** `deploy-to-vps.sh` is for **first install only** — its step 8 runs `CleanStartSeeder`, which **wipes all financial tables**. Re-running it on a live server destroys the data. Updates use `vps-pull-deploy.sh`, which never seeds.
- **Frontend assets are committed to git** (`public/build/`). `vps-pull-deploy.sh` skips npm — if assets weren't built and committed before pushing, the server ships a stale UI.
- **Drivers in production:** `SESSION_DRIVER=database`, `CACHE_STORE=database`, `QUEUE_CONNECTION=sync` — no Redis, no queue worker needed (ignore DEPLOYMENT.md's systemd worker unit). `SESSION_SECURE_COOKIE=true` means login over plain HTTP fails — smoke tests need HTTPS.
- **No automatic rollback exists** for code or database. The only recovery artifacts are DB dumps (`pull-from-vps.sh` / the nightly cron). So: **dump the database before every risky operation**, and say so when proposing the operation.
- **Local Docker stack boot policy (since 2027-01-02):** `docker/php/entrypoint.sh` is best-effort — a failed composer install / Postgres wait / migration / seed is logged with an `[mudaraba] !!!` banner in `docker compose logs app` but never exits the container; php-fpm always starts. So a **502 from nginx means the `app` container is down or crash-looping** (check `docker compose ps`, `docker compose logs app`), while a broken migration shows as a Laravel 500 error page + logs with the container still up and `docker compose exec app php artisan migrate --force` available for retry. The entrypoint is COPY'd into the image — changing it needs `docker compose up -d --build`, not just a restart.
- **Auto-seed can no longer wipe (since 2027-01-02):** `DatabaseSeeder` and `CleanStartSeeder` refuse to run the destructive clean-start path on a database that already has rows — a plain `db:seed` (or the entrypoint auto-seed on a fresh clone with an existing volume) now performs only the non-destructive repair (E0001 login + menus + permissions, firstOrCreate) and points at `mudaraba:restore-business-data --december` for data recovery. Wiping requires the explicit `MUDARABA_FORCE_CLEAN_SEED=1` escape hatch. This guard exists because exactly that auto-seed wiped a live local database once.
- **Doc drift to ignore:** DEPLOYMENT.md's root-domain paths, Redis config, CI/CD workflows (no `.github/` in the repo), and 150-investor demo seed narrative.

## Phase 0 — Identify the operation and confirm the target

Ask (if not already known): which server, is this first install or an update, and is anyone using the system right now (downtime tolerance). Read `CLAUDE.md` if present. Then follow the matching mode below. Every mode: state the plan + risks, get explicit confirmation before production-mutating commands (anything that writes on the VPS — git checkout, migrate, seed, nginx edits, restarts).

## Mode A — First install (empty server)

1. Walk DEPLOYMENT.md Steps 1–10 (system deps, PostgreSQL, PHP 8.4, Node, code upload, `.env`, nginx, php-fpm, systemd, SSL) — these are manual, scripted nowhere.
2. Run `deploy-to-vps.sh` on the VPS (safe only because the server has no data yet). It ends by printing manual steps: set real DB creds in `.env`, `config:cache`, merge `nginx-subfolder.conf` into the site's `server {}` block, reload nginx.
3. Run `fix-nginx-perf.sh` once (Mode C), then the full smoke test below.
4. Immediately pull a first backup (`pull-from-vps.sh`) so a restore point exists from day one.

## Mode B — Update deploy (the routine)

1. **Assets first:** run `npm run build` locally and commit `public/build/` (or verify the latest push already contains it — `git log --oneline -1 -- public/build`). Without this the deploy ships stale UI.
2. **Backup before anything:** get a fresh DB dump (Mode D) and note the latest commit SHA. There is no automatic rollback — this dump is it.
3. **Review what will change on the server:** `git diff --stat <last-deployed-sha>..HEAD` locally, and `php artisan migrate:status` (or list pending migrations locally) so you can tell the user exactly which migrations will run with `migrate --force`.
4. Run `vps-pull-deploy.sh` ON the VPS. What it does: backs up `.env` to `/root/mudaraba.env.backup.<stamp>` → shallow-fetches `main` and `git checkout -f -B main origin/main` (**force-overwrites tracked server-side files; only `.env` survives, via the backup**) → composer install → `migrate --force` → caches → permissions. It does **not** restart php-fpm.
5. **Restart php-fpm manually** if opcache has `validate_timestamps=0` (DEPLOYMENT.md's prod setting) — otherwise stale PHP bytecode serves the old code. Confirm with the user before restarting.
6. Run the smoke test below.

**Rollback (no script):** restore the DB dump into a scratch DB first and sanity-check it (investor count, latest month rows), then redeploy the previous SHA — deepen the shallow clone (`git fetch --unshallow` or `--depth 50`) before `git checkout <sha>`. Never `migrate:rollback` on production without the user's explicit, informed decision (migrations may be destructive/irreversible).

## Mode C — nginx / performance work

1. **Diagnose before tuning:** is it slow TTFB (opcache/PHP), slow static assets (no gzip/cache headers), or app-level (the dashboard has a 5-minute cache TTL — `php artisan cache:clear` fixes stale KPIs)? Check `curl -I` for `content-encoding` and `cache-control` on a `/mudaraba/build/` asset first.
2. `fix-nginx-perf.sh` is the repo's own remedy (root, run from anywhere): idempotent, marker-based inserts (`# --- mudaraba perf fix <stamp>`), gzip conf in `conf.d/zz-mudaraba-perf-gzip.conf`, redirect + build-cache locations patched into every server block containing `/mudaraba`, opcache ini only if disabled, `nginx -t` validation with **automatic rollback on failure** (temp backups in `/tmp`, auto-deleted on success, kept on failure).
3. After it runs: verify via its curl expectations (`gzip|br` + `public, immutable`), then the smoke test. Manual undo if ever needed: delete the marker block, the gzip conf, the opcache ini → `nginx -t && reload`.

## Mode D — Backups

- **On demand:** `pull-from-vps.sh` from the laptop (`VPS_HOST=root@<vps-ip>`). Produces a timestamped local folder: `database.dump` (pg_dump custom format), `code/` snapshot, `env-from-vps.txt`. Restore hint: `pg_restore -Fc -d <db> database.dump`.
- **Scheduled:** per DEPLOYMENT.md, nightly `/etc/cron.daily/mudaraba-backup` (`pg_dump | gzip`, 30-day retention, offsite copy commented out — suggest enabling it). Verify it actually exists on the server; docs and server drift.
- **Tie into the month cycle:** the monthly checklist has no backup step, so add it operationally — **dump before Finalize, dump after Lock** (both are the money-moment actions from the `mudaraba-month-close` skill).
- Gap to know: uploaded files / `storage/app` are not backed up by anything scripted.

## Mode E — Restore

1. First try `mudaraba:restore-business-data` — the inverse of `mudaraba:reset-business-data`, and the scripted version of the scratch-database procedure below. Three sources:
   - **A pre-reset dump** (pg_dump custom format — the one `reset-production.sh` / the reset command wrote):
     `php artisan mudaraba:restore-business-data /root/mudaraba-backups/pre-reset-20261230-205827.dump`
     Flow: takes its own pre-restore safety dump of the live DB → restores the backup into a scratch database → migrates the scratch forward to the current schema (so older-schema backups — with retained earnings — restore cleanly) → prints a per-table report of the backup contents (`--dry-run` reports only) → copies the business rows into the live DB (insert-missing only, ids preserved, user references pointing at users that no longer exist are nulled) → fixes sequences → audits `restore_business_data` with before/after counts. `--with-users` additionally brings back users/employees that are missing (e.g. after a `migrate:fresh` wiped logins — original password hashes included; existing users are never modified). Login E0001 is verified/created at the end (`--username=` overrides).
   - **The repo's December 2026 master data** (any driver incl. SQLite; the canonical recovery source for the 2027-01-02 auto-seed wipe):
     `php artisan mudaraba:restore-business-data --december`
     Rebuilds the 163 real investors (i01–i156 MuDaraba, i501–i507 MuRabaha, NID names, categories), 16 sectors with s-codes, opening balances on ledger AND transaction basis (161 investment + 15 sector transactions, BDT 165,483,500 reconciled on both sides) — the same insert-missing shape `December2026Seeder` writes, plus: a pre-flight report of investor codes that already exist (they are never modified, only skipped), E0001 + menu-tree repair, and the standard safety backup / dry-run / `--force` rails.
   - **The repo's January 2026 opening state** (no dump available, any driver incl. SQLite):
     `php artisan mudaraba:restore-business-data --january`
     Creates the 158 real investors (i-codes), 16 sectors, M/Y director, opening investment + sector-allocation transactions, January profit rows (finalized) and empty profit dues — the same shape `January2026Seeder` writes, but insert-missing only.
   Rails: safety backup first (refuses without one unless `--skip-backup`), refuses non-empty business tables unless `--force` (audit_logs exempt — the reset's own entry never blocks), `--dry-run` inspects only. Requires PostgreSQL for the dump path; run as root on the VPS if the app DB user cannot `CREATE DATABASE` (the command falls back to `sudo -u postgres`).
2. Manual fallback (or when the dump must be inspected outside the app): never restore over the live DB directly. `pg_restore` into a **scratch database** first, verify (table count, investor rows, latest monthly profit summary matches the dump's date), then swap with the user's confirmation. Remember a pre-2027-01-01 dump has retained-earnings tables/columns the current schema dropped — `--data-only` restores fail on them; let `mudaraba:restore-business-data` migrate the scratch, or run pending migrations on the scratch DB yourself.
3. `pull-from-vps.sh` also pulls the live `.env` down in plaintext — handle `env-from-vps.txt` carefully and don't commit it.

## Mode F — Full business-data reset (keep logins)

`reset-production.sh` (on the VPS, one-time) or directly `php artisan mudaraba:reset-business-data` — wipes **all** business data (investors, sectors, directors, transactions, due-ledger balances, monthly profits, adjustments, audit trail) and keeps **users/employees/menus/permissions** untouched, so every existing login keeps working. New master records start from ID 1 again (i01, …). This is the tool when the user says "start over / brand-new installation" — **it is not** `CleanStartSeeder` (that one also wipes users and re-seeds 158 investors + 16 sectors; it exists for dev only) and not the Month Reset page (single-month calculation delete).

1. Confirm scope explicitly: everything business-side goes, logins stay. Get a fresh dump first (Mode D) — the command takes its own `pg_dump` copy into `storage/app/private/backups/` when `pg_dump` is available, and **refuses to run** without one unless `--skip-backup` is passed.
2. Run on the VPS: `bash reset-production.sh` (pulls code via `vps-pull-deploy.sh`, dumps to `/root/mudaraba-backups/`, resets, smoke-checks) — or SSH + `php artisan mudaraba:reset-business-data --force` after a manual dump.

**Login recovery (non-destructive):** if the user cannot log in ("Invalid username or password"), run `php artisan mudaraba:ensure-superadmin` — it reports the user's state (status/soft-delete), creates the superadmin if the users table was wiped, and repairs only on explicit flags (`--activate` fixes status to `Active`, `--password=` resets a password, `--restore` un-deletes). Business data is never touched; `--dry-run` reports only. Users wiped by `migrate:fresh` are recreated with the `Mudaraba@2026` default.
3. The command prints a per-table verification report and **fails loudly** if any business table is not empty or a preserved table changed; it writes a `reset_business_data` audit entry (entity `system`) with a full row-count snapshot as `before_data`.
4. Dashboard KPIs are cached for 5 minutes — the command flushes the cache itself; if the browser still shows old numbers, hard-refresh.

## Smoke test (after any deploy/nginx work)

1. `curl https://<domain>/up` → 200 (Laravel health endpoint).
2. `https://<domain>/mudaraba` redirects to the login page (the perf script adds this redirect).
3. Log in with the admin credential → dashboard KPIs render (proves DB + session; session driver is `database`).
4. Session survives a refresh; a build asset returns 200 with `immutable` cache header and gzip.
5. Trigger an Excel export and confirm it downloads (with `QUEUE_CONNECTION=sync` it runs inline — no queue worker).
6. Triage failures in `storage/logs/laravel.log`; 502/500 → check `chown www-data` / `chmod 775` on `storage` + `bootstrap/cache`.

## Standing security flags (surface to the user — their call, don't act alone)

- `.env.production` is committed to the repo and contains a real-looking `APP_KEY` and DB credentials; `pull-from-vps.sh` hardcodes `root@<ip>`. Recommend (once, calmly): rotate the APP_KEY/DB password, keep a committed `.env.production.example` instead, and use a least-privilege SSH user. If the user declines, record that and move on.
