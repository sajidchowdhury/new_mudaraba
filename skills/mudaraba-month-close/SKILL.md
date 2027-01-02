---
name: mudaraba-month-close
description: Verify, finalize, lock, unlock, or reset a profit month in the Mudaraba repo — the safe way. Encodes the month lifecycle (open → finalized → locked on monthly_profit_summary.status), the profit distribution engine (legacy PHP parity rules) as implemented in the profit services, every balancing identity and rounding rule that must hold, and the known weak points (rollback-before-transaction, unaudited bulk inserts, lock not re-checked on store). Use this skill whenever the user mentions month close, finalize, lock, unlock, month reset, month-end, profit calculation, advance adjustments, due ledgers, Profit Disbursement numbers, or asks whether a month's numbers are right / safe to lock / why a number looks wrong — even vaguely ("check the mudaraba numbers before I lock"). Verification runs read-only and produces a sign-off report; finalize/lock/reset are user-gated destructive-adjacent actions that always require confirmation and a fresh DB backup first.
---

# Mudaraba month lifecycle & verification

A finalized month is a money promise to investors. The engine is mostly correct, but it has known weak spots (below) and nothing re-checks its arithmetic — so this skill's core job is **independent recomputation and identity checking before anything is locked**. All verification is read-only. State-changing actions (finalize, lock, unlock, reset) need explicit user confirmation AND a fresh database backup first (see `mudaraba-deploy` Mode D).

## The lifecycle (ground truth)

State lives on `monthly_profit_summary.status` (`open|finalized|locked`; a missing row = open). Sector rows have their own `draft|finalized`.

| Action | Where | Writes |
|---|---|---|
| Finalize | `SectorProfitController::store` with `finalize=1`, or `AutoCalcController::upload` | sector rows → finalized; engine `calculate()` upserts summary `status='finalized'` + all totals |
| Lock | `MonthStatusController::lock` (superadmin middleware) | `status='locked'`, `locked_by/locked_at` |
| Unlock | `MonthStatusController::unlock` (superadmin) | back to `finalized`, clears lock fields |
| Reset | `MonthResetController::destroy` (superadmin, DELETE, needs `confirm_text === "DELETE {Month YYYY}"`) | rollback ledger deltas, delete details/summary, sector profits back to draft |

**Lock is leaky — verify around it:** the UI's `canEdit` respects the lock, but `SectorProfitController::store` does NOT re-check lock status, and AutoCalc upload, investment transactions, and profit adjustments ignore it entirely. A locked month can still be mutated through those paths. When asked about a locked month, check its `updated_at`/details for post-lock writes.

**Month Close checklist** (`MonthStatusController::index`, 3 required before lock): sectors entered ≥ active sectors; sectors finalized = entered; `investor_monthly_profit_details` count > 0.

**Excel export happens BEFORE lock** (USAGE_GUIDE step 6) — if the user wants to lock, remind them the "Profit Disbursement" export should already exist for that month.

## The distribution rules (legacy parity — verify against THIS, not the docs)

Engine: `ProfitCalculatorService::calculate()` (all phases in one place; there is no retained-earnings step — the legacy PHP app does not have one). The legacy reference is `SectorProfit::CreateData()`; `tests/Feature/LegacyProfitParityTest.php` pins the exact expected numbers.

1. **Sector totals:** a = Σ `monthly_sector_profit.estimated_profit` (Disbursed Profit), b = Σ `actual_profit` → summary totals; sector Adv. Profit = estimated − actual (`total_advance_difference` = a − b).
2. **Eligible investors:** `status = 'active'` AND window covers the month (`start_profit_month <= M <= end_profit_month`, NULLs pass). **Every eligible investor gets a detail row**, including zero-investment investors (all-zero rows).
3. **Investment c[i]:** Σ signed amounts (`add` = +, `withdraw` = −) over `investment_transactions` with `transaction_month <= M` — a historical value, **not** `investor_due_ledger.due`. Denominator C = Σ c[i] over eligible investors only; throws if C ≤ 0. Opening balances (manual save + Excel import) create balancing transactions via `OpeningBalanceService`, so ledger-only capital cannot happen on new data; for pre-existing ledger-only balances run `php artisan mudaraba:backfill-opening-transactions` (`--dry-run` first). The C ≤ 0 throw surfaces as a friendly redirect on `/profit/sector` (the whole save rolls back — nothing is finalized), not a 500.
4. **Ratio & shares (full precision):** `investment_ratio = c[i]/C`; `primary_profit_share = a × ratio` (Disbursement Profit, e); `actual_profit_at_full = b × ratio` if b > 0 else 0 (Actual Profit, f).
5. **Deed %:** `actual_profit_due = round(actual_profit_at_full × deed_ratio/100)` — whole taka (h). deed_ratio is a per-investor value 1–100 (slider since `2026_12_28_000001_widen_investors_deed_ratio`).
6. **Advance Paid:** `advance_difference = round(primary_profit_share − actual_profit_due)` — whole taka (i). Positive = investor received more than their entitlement (owes M/Y); negative = investor is still owed.
7. **Summary:** `total_investor_profit_due` = Σ h; `total_investor_advance_diff` = Σ i (round 2); `my_profit` = b − Σ h; `total_mudaraba_investment` = C; `active_investor_count` = number of eligible investors.
8. **Ledgers:** `LedgerUpdateService::rollback()` then `apply()` — investor profit due += Advance Paid per detail row, sector profit due += Adv. Profit per sector row, director due += M/Y. A monthly row is written for **every** investor and sector of the month (even 0).

**Order of operations matters:** compute loop → `LedgerUpdateService::rollback()` (**outside** any transaction) → transaction {delete + bulk-insert details, updateOrInsert summary} → ledger `apply()` (**no** surrounding transaction) → one `reconcile` audit entry.

## The identities (the verification checklist)

Run these as SQL (or recomputation from raw columns — **recompute from stored column values, not PHP intermediates**, since floats round at the DB decimal scale). Tolerance ±0.005 (the audit diff tolerance) unless noted.

Row-level, per `investor_monthly_profit_details` d (all against the stored 2-decimal columns; tolerances ±0.01 for e/f, ±0.51 for h/i where intermediate rounding is involved):
- `actual_profit_due = round(actual_profit_at_full × deed_ratio/100)` (whole taka)
- `advance_difference = round(primary_profit_share − actual_profit_due)` (whole taka)
- `primary_profit_share ≈ (a/C) × investment` ; `actual_profit_at_full ≈ (b/C) × investment` (recompute from the **stored `investment` column** and a/C, not from the 6-decimal ratio — the stored ratio is display-only)
- `investment` = Σ signed transactions of the investor with `transaction_month <= M` (recompute from `investment_transactions`)

Summary-level, `monthly_profit_summary` s:
- `total_estimated_profit` / `total_actual_profit` = Σ sector rows; `total_advance_difference = a − b`
- `total_investor_profit_due` = Σ h ; `total_investor_advance_diff` = Σ i
- `my_profit = total_actual_profit − total_investor_profit_due` (exact identity)
- `total_mudaraba_investment` = Σ c[i] over eligible investors (from transactions, NOT the due-ledger balances)
- `|Σ advance_difference − ((a − b) + my_profit)| <= 0.5 × eligible investor count` (per-investor rounding drift)

Ledger continuity (delta-accumulation): for each entity, cumulative `*_due_ledger.due = opening balance + Σ monthly rows`. After one finalize: `investor_profit_monthly_due[inv, m] = advance_difference[inv]`, `sector_profit_monthly_due[sec, m] = estimated − actual[sec]`, `director_monthly_due[my_director, m] = my_profit`. Also `Σ sector Adv. Profit = a − b`. Adjustments debit these ledgers (`profit_adjustments`: Fund A = Σinv − Σsec of `fund_a` rows; Fund B = +Σ of `fund_b`; Direct = untracked); deleting an adjustment reverses its delta.

## Rounding rules (a checker must replicate them exactly)

- All float math + `decimal` columns; **no bcmath**. `h` (actual_profit_due) and `i` (advance_difference) use PHP `round()` with **0 decimals** — half away from zero (`round(4062.5) = 4063`, `round(-1231.15) = -1231`). `Σ i` is written with `round(…, 2)`. Everything else is written raw (DB scale rounds).
- `e`/`f` are computed from **full-precision intermediates** — never from the stored 6-decimal ratio (with a = 59000, c = 400000, C = 1300000, e must be 18153.85; using the stored 0.307692 gives the wrong 18153.83).
- `investment_ratio` stored at decimal(10,6) — display-only; recompute from raw inputs when verifying downstream values.

## Known weak points (report them when relevant; fix only with the user's decision)

- `LedgerUpdateService::rollback()` runs **before** the details/summary transaction — a failure there leaves details present with reversed ledgers (inconsistent state).
- Ledger `apply()` has no surrounding transaction — midway failure = partially updated ledgers.
- Via AutoCalc upload there's **no outer transaction** around the whole flow (UI finalize is atomic; upload is not).
- Bulk detail inserts and summary `updateOrInsert` bypass Eloquent events → **no per-row audit rows and no summary audit**; only the single `reconcile` entry marks a run. Raw ledger upserts are unaudited.
- No pessimistic locking anywhere — two simultaneous finalizes can interleave.
- Advance-profit adjustments live in the unified `ProfitAdjustment` table; the `AdvanceProfitAdjustment*` models/tables are **legacy, unwritten** — don't build on them.

## The procedure

**Verification (read-only — the default):**
1. Confirm month, scope, and data source: live DB (SQL/tinker), a dump, or exports the user provides. No DB access here → produce the exact SQL/check script and the sign-off template, and say what data is needed.
2. Recompute the distribution independently from raw inputs (`monthly_sector_profit`, `investment_transactions` till-month sums, investor eligibility window).
3. Check every identity above; compare recomputed values against stored `monthly_profit_summary` + details within tolerance.
4. Check ledger continuity (cumulative = opening + Σ monthly) and fund balances.
5. Check the lock-leak surface for locked months (post-lock writes via store/upload/adjustments).
6. Produce a **sign-off report**: each check with PASS/FAIL and the actual numbers, discrepancies grouped as rounding-drift vs real error, a verdict ("safe to lock" / "do not lock — reasons"), and recommended owner-side actions. Write nothing to the DB.

**Finalize / Lock / Unlock / Reset (user-gated):**
1. Run the full verification first; show the verdict. Refuse to proceed on failed identities without the user's informed, explicit decision.
2. Require: fresh DB backup (dump) taken now; Excel export exists (pre-lock); confirmation of the action by name; for Reset additionally the typed `DELETE {Month YYYY}` confirmation and a warning that it rolls back ledger deltas and deletes details/summary for the month.
3. Execute via the app's own paths (UI endpoints / artisan tinker calling the same services — never reimplement the math), then re-run verification step 3–5 to confirm the stored numbers, and audit-trail spot check (`audit_logs`: `reconcile`, `lock`/`unlock`, `reset_month` entries present).
