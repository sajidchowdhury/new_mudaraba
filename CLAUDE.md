# CLAUDE.md — Mudaraba Profit Management System

Financial web app (Laravel 13 · PHP 8.4 · PostgreSQL 16 prod / SQLite dev · Inertia.js + React 18 + TypeScript) that replaces an Excel workbook for running a Mudaraba profit-sharing pool: investors contribute → capital is allocated to sectors → monthly profit distributed via an **engine that matches the legacy PHP app exactly** (till-month investment, eligible-only denominator, whole-taka rounding), with due ledgers and a batch-UUID audit trail. These are **real investor money records** — correctness, auditability, and tests are deliverables, not polish.

## Session start — always do this first

1. Load **`skills/mudaraba-session/SKILL.md`** and follow it. It is the entry point and router for this repo.
2. If the user gives **no task**: orient (README §Project Plan & Status, `git log --oneline`, known gaps below) and **propose 1–3 concrete next tasks with a recommendation** — do not wait to be told what to do.
3. Route deeper work to the specialist skill and load only that one file:

| Task | Load |
|---|---|
| New feature / CRUD screen / page / field / model / menu / endpoint | `skills/mudaraba-feature/SKILL.md` |
| Month math, finalize / lock / unlock / reset, ledger verification, "are the numbers right" | `skills/mudaraba-month-close/SKILL.md` |
| Deploy, VPS, nginx, backups / restore / rollback, site slowness | `skills/mudaraba-deploy/SKILL.md` |

Single source of truth is repo-root `skills/`. (Claude Code users who want native discovery: `mkdir -p .claude && ln -s ../skills .claude/skills` — do not maintain copies.)

## Non-negotiables

- Money math lives in `app/Services/` (`ProfitCalculatorService`, `LedgerUpdateService`, `AuditService`). Never "simplify" it — the legacy-parity rules in the docblocks (and `tests/Feature/LegacyProfitParityTest.php`) **are the spec**.
- Destructive commands are user-gated: `migrate:fresh`, data-state seeders, `migrate:rollback` on prod-like data, and anything mutating production. State what will be lost and get confirmation first. Production changes require a fresh DB dump (`pull-from-vps.sh`) beforehand.
- Never claim tests or checks ran that did not run — list the exact pending commands instead.
- Permission middleware **fails open**: a guarded route without a seeded `menus.route` row is unprotected. Any new guarded route ships with its MenuSeeder entry in the same change.
- Month lifecycle is `open → finalized → locked` on `monthly_profit_summary.status`; the store/upload/adjustment paths do not re-check the lock — see mudaraba-month-close §known weak points.

## Keep skills and docs in sync — MANDATORY

**When business logic or a core concept changes, the `skills/` + CLAUDE.md layer must be updated in the same commit.** This is not optional cleanup; an out-of-date skill gives the next session wrong ground truth.

Counts as a business-logic / core-concept change:

- Anything in `app/Services/*` — calculation phases, rounding rules, ledger writes, audit behavior
- Month lifecycle (`open → finalized → locked`), lock checks, reset semantics
- Permission/menu model, route conventions, model traits, `dueLedgerConfig` / ledger pair naming
- Deploy scripts, env drivers, nginx setup, seeding semantics
- Any new feature that adds pages, tables, menus, or exports

Required sync on such a change:

1. Update the matching section(s) of the routed `SKILL.md` — and its `evals/evals.json` if a trigger prompt or expected behavior changed.
2. Update `USAGE_GUIDE.md` / `README.md` if user-facing behavior changed.
3. Note it in the commit message, e.g. `Skills: updated mudaraba-month-close §identities`.
4. If code and a skill/doc disagree at any point: **stop and ask which is authoritative** — never silently rewrite either side.

## Context budget (keep sessions lean)

Progressive disclosure — never read everything:

- `CLAUDE.md` (this file) → the one routed `SKILL.md` → targeted reads only (specific README sections, `USAGE_GUIDE.md` §1 for the engine contract, the specific controller/service being changed).
- Grep long docs instead of reading them whole; don't preload manuals for later steps.

## Verification at close

- PHP available (Docker / owner machine): `composer test` (Pest), Larastan over `app/Services` (`vendor/bin/phpstan analyse`), `vendor/bin/pint --test`; frontend `npm run lint && npm run build`.
- No PHP runtime (authoring sandbox): `npm run lint && npm run build`, static reasoning on PHP changes, and **say plainly** which checks did not run.
- If financial logic changed: `make fresh && make seed-demo`, then recompute against the July 2026 reference values using the identities in `skills/mudaraba-month-close/SKILL.md`.

## Known repo gaps (state as of 2026-12-29)

- `tests/` exists since 2026-12-30 (Pest 4, `phpunit.xml`, `tests/Pest.php`): `InvestorCodeTest` + `OpeningBalanceImportTest` are written and pass; the remaining suites listed in README's Testing table are planned, not written — extend `tests/` rather than recreate it.
- `.env.production` is committed with real-looking `APP_KEY` + DB credentials — rotate and remove.
- `storage/app/.seeded` is committed — breaks fresh-clone auto-seed (entrypoint skips seeding).
- README links `../MUDARABA_LARAVEL_PROJECT_PLAN.md`, which is outside this repo — use README's own "Known gaps" + headline status instead.
- `deed_ratio` is a free per-investor value 1–100 (drag slider) since `2026_12_28_000001_widen_investors_deed_ratio` — the old fixed {100, 80, 60} tiers are gone.
- Retained earnings was removed entirely (migration `2027_01_01_000001_remove_retained_earnings`); the distribution matches the legacy PHP app per `tests/Feature/LegacyProfitParityTest.php`.
