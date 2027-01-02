---
name: mudaraba-session
description: Run a development session on the Mudaraba profit-management repo (Laravel 13 + Inertia/React 18 + TypeScript financial app — a legacy-parity profit-distribution engine for a Mudaraba investment pool). It orients from CLAUDE.md/README/USAGE_GUIDE.md, protects the financial invariants in app/Services, requires tests alongside every change, and closes with verification (Larastan, Pint, tsc, vite build) and a clean commit. Use this skill for ANY work on the mudaraba repo — implementing features or fixes, touching app/Services money math, month lifecycle work, explaining the codebase, or answering "what's this repo / where do I start" questions — even if the user never says "session". Route month-close verification to the mudaraba-month-close skill and deployment to mudaraba-deploy.
---

# Mudaraba development session workflow

Mudaraba is a financial application: its value is that the monthly profit distribution is correct and auditable. The money math lives in `app/Services/` (`ProfitCalculatorService`, `LedgerUpdateService`, `AuditService`), and a silent mistake there misallocates real investor profit. Every session must therefore treat correctness, tests, and audit logging as deliverables — not optional polish. If the repo has a `CLAUDE.md`, read it first and treat it as the authority; this skill complements it.

## Phase 0 — Orient (always first)

1. Work from the repo root (`new_mudaraba/`). If it is not the current directory, look for it under the working directory or ask the user for the path. Do not clone a fresh copy unless asked.
2. Read (in this order, stopping when oriented):
   - `CLAUDE.md` (repo protocol, if present)
   - `README.md` — stack, quick start, project plan & status section
   - `USAGE_GUIDE.md` — the monthly business workflow and the profit-distribution rules table (this is the domain spec; search it rather than reading it whole)
3. Check repo state: `git status`, current branch, recent `git log --oneline`. Note uncommitted work before starting your own — a financial repo with mixed changes is a review hazard; ask the user how to handle stray changes instead of sweeping them into your commit.
4. Identify the task mode:
   - **New feature / CRUD screen** → follow the `mudaraba-feature` skill.
   - **Month calculation, finalize/lock/reset, ledger work** → follow the `mudaraba-month-close` skill.
   - **Deployment / server work** → follow the `mudaraba-deploy` skill.
   - **Bug fix or small change** → this skill's Phase 2–4.
   If no task was given, propose one from the README's project plan & status and the repo's obvious gaps (see the still-planned suites in README's Testing table) and confirm with the user.

## Phase 1 — Understand before editing

- Trace the affected flow end to end before changing it: route → controller → service/model → Inertia page. Grep for the model's usage; financial columns are often written in more than one place (e.g. ledger rows on both transaction and adjustment paths).
- For anything touching the calculation engine, read the distribution-rules contract in `USAGE_GUIDE.md` §1 first. If code and guide disagree, stop and ask the user which is authoritative — never silently "fix" one to match the other.
- Known repo facts to keep in mind: `tests/` exists (Pest 4 + `phpunit.xml`; composer expects `Tests\`), the README's clone path (`cd mudaraba/laravel/mudaraba-app`) does not match this repo's layout (docker-compose.yml and docker/ live at the root), and seeders include data-state snapshots (`January2026Seeder`, `July2026Seeder`) alongside `CleanStartSeeder`.

## Phase 2 — Implement

House rules, in priority order:

1. **Money math changes** (anything in `app/Services/`, migrations touching monetary columns, or calculations in controllers):
   - Wrap multi-row writes in a DB transaction; on failure nothing partial may remain.
   - Write an audit log via `AuditService` for state-changing actions — the audit trail is a feature, not overhead.
   - Keep numeric precision deliberate: match the existing pattern for monetary values; never introduce float drift.
   - Add Larastan-clean code (the README enforces static analysis on `app/Services/*`).
2. **Tests are part of the change.** `tests/` exists (Pest, `Tests\` namespace, `RefreshDatabase` wired in `tests/Pest.php`) — every session that touches behavior creates or extends it: at minimum cover the new/changed service logic and one permission-guarded route (auth + permission + happy path). Never edit a test to make it pass by weakening the assertion — fix the code or document why the behavior changed, with the user's approval.
3. **Feature-shaped work** (model + migration + permission + menu + controller + page) must follow the house chain — use the `mudaraba-feature` skill instead of improvising.
4. **Destructive artisan commands are user-gated**: `migrate:fresh`, `db:seed` (data-state seeders overwrite), `migrate:rollback` on prod-like data, cache clears on shared servers. Ask first, always.
5. Keep the frontend consistent: Inertia pages under `resources/js/Pages/<Area>/`, TypeScript types in `resources/js/types`, Ziggy `route()` for URLs, existing UI component kit (`resources/js/Components/ui`).

## Phase 3 — Verify honestly

Run the strongest checks available, in order, and report exactly what ran:

1. **PHP available** (owner machine / Docker): `composer test` (Pest), Larastan over `app/Services` (`vendor/bin/phpstan analyse app/Services` — with the repo's phpstan config if present), `vendor/bin/pint --test`, and for frontend `npm run lint && npm run build`.
2. **No PHP runtime** (authoring sandbox): PHP-level checks are not possible — say so plainly. Do instead: TypeScript gate `npm run lint` and a real `npm run build`; static reasoning checks on changed PHP (balanced syntax, correct namespaces, migration schema matches model code); re-derive any changed formula by hand against the distribution-rules contract and show the arithmetic in the session output.
3. Never claim tests passed that did not run. When tests couldn't run, state the exact owner-side commands (`composer test` etc.) as the pending verification.

## Phase 4 — Close

1. Commit with a message that says what changed and what it affects (e.g. `feat(ledgers): ...`, `fix(engine): ...`), including test status: `Tests: added X (not run here — no PHP runtime)` or the real Pest counts. Push only if the environment has credentials and the user asked for it.
2. If the change altered business behavior (calculation, ledgers, month lifecycle), update `USAGE_GUIDE.md` or `README.md` in the same commit — docs are the domain spec and must not drift.
3. **Skills sync (mandatory, per CLAUDE.md "Keep skills and docs in sync"):** if the change altered business logic or a core concept (money math, lifecycle, permissions/menus, ledger pairs, deploy scripts, conventions, new features), update the matching `SKILL.md` section(s) in the same commit — plus its `evals/evals.json` if a trigger prompt or expected behavior changed. Note it in the commit message: `Skills: updated <skill> §<section>`. If code and a skill disagree, stop and ask which is authoritative — never silently rewrite either.
4. Report to the user: what changed, files touched, verification evidence (what ran / what didn't), and the exact owner-side steps to validate.
