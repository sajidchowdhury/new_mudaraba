# Mudaraba — Step-by-Step Usage Guide

This guide walks through the complete monthly workflow of the Mudaraba Profit Management System — from creating investors to distributing profit.

> **Prerequisites**: The app is running (`docker compose up -d`) and seeded with the clean start seeder (`php artisan migrate:fresh --seed`). Login at `http://localhost:8080/login` with `E0001 / Mudaraba@2026`.

---

## Table of Contents

1. [System Overview](#1-system-overview)
2. [Step 1: Add Investment from Investors](#step-1-add-investment-from-investors)
3. [Step 2: Allocate Funds to Sectors](#step-2-allocate-funds-to-sectors)
4. [Step 3: Enter Sector Profits](#step-3-enter-sector-profits)
5. [Step 4: Finalize the Month](#step-4-finalize-the-month)
6. [Step 5: Review Investor Profit (Profit Disbursement)](#step-5-review-investor-profit-profit-disbursement)
7. [Step 6: Export to Excel](#step-6-export-to-excel)
8. [Step 7: Lock the Month](#step-7-lock-the-month)
9. [Step 8: Review Reports](#step-8-review-reports)
10. [Monthly Workflow Checklist](#monthly-workflow-checklist)
11. [When to Do What](#when-to-do-what)
12. [Setting Up Opening Balances (One-Time)](#setting-up-opening-balances-one-time)

---

## 1. System Overview

The Mudaraba system manages a profit-sharing pool. The M/Y (managing partner, Sajid) collects investment from investors, allocates those funds to business sectors, and distributes the monthly profit using the same rules as the legacy PHP app.

### The Profit Distribution Rules (legacy parity)

For month M, each sector reports Disbursed Profit (est, paid in advance) and Actual Profit (act):
`a = Σ est`, `b = Σ act`, sector Adv. Profit = `est − act`.

```
Eligible investors  start_profit_month ≤ M ≤ end_profit_month (NULL = open), status = active
Investment c[i]     = Σ (+add / −withdraw) of investor i's transactions with month ≤ M
Denominator C       = Σ c[i] over ELIGIBLE investors only
Inv Ratio d[i]      = c[i] / C
Disbursement e[i]   = a × d[i]                (full precision)
Actual f[i]         = b × d[i] if b > 0 else 0
Profit as per deed  h[i] = round(f[i] × deed% / 100)   — whole taka
Advance Paid        i[i] = round(e[i] − h[i])          — whole taka
M/Y profit          = b − Σ h[i]                       — the deed-discount residual
```

Notes:
- `h` and `i` use PHP `round()` (half away from zero) — whole taka.
- `e` and `f` are stored with two decimals but computed from full-precision intermediates (never from the stored 6-decimal ratio).
- Every eligible investor gets a row, even with zero investment (all zeros).
- Because Σ d = 1 over eligible investors: Σ f = b, and M/Y = Σ (f[i] × (1 − deed%/100)).

### Key Entities

| Entity | What it represents | Excel column |
|--------|-------------------|--------------|
| Investor | A person who invests money in the pool | Row 5-155 |
| Sector | A business where the money is deployed | V5:V20 |
| Investment Transaction | Money added/withdrawn by an investor | D column |
| Sector Investment | Money allocated to/withdrawn from a sector | — |
| Monthly Sector Profit | Estimated + actual profit per sector per month | Z/X columns |
| Investor Monthly Profit Detail | Per-investor calculated profit (distribution output) | D–I (legacy: c–i) |

### Tier System (Deed Ratio)

| Tier | Deed Ratio | What it means |
|------|-----------|---------------|
| 100% | 100 | Investor gets 100% of their entitled profit share |
| 80% | 80 | Investor gets 80% — M/Y keeps the remaining 20% |
| 60% | 60 | Investor gets 60% — M/Y keeps the remaining 40% |

### Investor IDs (i-Numbers)

Every investor has a **unique, permanent ID** in the format `i01`, `i02`, `i03` …

- **Auto-assign**: when creating an investor (`/investors/new`), leave the
  "Investor ID" field blank and the system assigns the next free number
  (shown as the placeholder, e.g. "Auto: i05").
- **Custom ID**: type your own ID if needed — the field accepts `i01`, `i02`
  style codes, and loose variants like `7`, `i7` or `I 07` are canonicalized
  to `i07`. Duplicate IDs are rejected.
- **Permanent**: the ID never changes and is never reused — even after an
  investor is deactivated (soft-delete). It is the key used by the Opening
  Balances Excel import to match rows, so keep it stable.

### The December 2026 master import (already in your database)

Your December 2026 Excel lists are built into the system: migration
`2027_01_02_000001` imports them automatically on
`php artisan migrate` — 163 investors (`i01`–`i156` MuDaraba,
`i501`–`i507` MuRabaha) with NID names and categories, 16 sectors with
`s`-codes, and both sides reconciled at ৳165,483,500. Opening balances are
recorded as 2026-12 transactions, so the December 2026 profit month can be
finalized directly.

Two things to review after the import:

1. **Deed ratios of the 29 new investors** (they were not in the January
   2026 data, so no tier was known — they default to 100). Check them on
   the Investors page and set each one with the slider.
2. The import never overwrites existing investors or sectors — if your
   database already holds records for the same codes, those stay as they
   are (safe after a backup restore).

---

## Step 1: Add Investment from Investors

**When**: Start of a new month, or whenever a new investor joins.

**Where**: Sidebar → **Investment** → **Investor** (`/investments`)

### What to do

1. On the **Investment** page, you'll see a form at the top:
   - **Investor dropdown**: Select the investor (e.g., "Afzal B")
   - **Action**: Choose "Add" (new investment) or "Withdraw" (return money to investor)
   - **Amount**: Enter the amount in BDT (e.g., `500000`)
   - **Month**: The transaction month (defaults to current month)
   - **Date**: The transaction date
   - **Remarks**: Optional note (e.g., "January investment")
2. Click **"Add to {Investor Name}"** (or "Withdraw from {Name}")

### What happens in the system

- An `InvestmentTransaction` record is created (audited)
- The investor's `InvestorDueLedger` is updated: `due += amount` (for Add) or `due -= amount` (for Withdraw)
- The dashboard's **Total Investment** and **Cash in Hand** update (cached for 5 min)

### Repeat

Add investments for all investors who are participating this month. The total of all investor balances is shown on the dashboard as Total Mudaraba Investment.

---

## Step 2: Allocate Funds to Sectors

**When**: After collecting investment from investors — the M/Y decides how much goes to each sector.

**Where**: Sidebar → **Investment** → **Sector** (`/sector-investments`)

### What to do

1. On the **Sector Investments** page, fill in the form:
   - **Sector dropdown**: Select the sector (e.g., "China House BD")
   - **Action**: Choose "Add (Allocate)" or "Withdraw"
   - **Amount**: Enter the amount to allocate (e.g., `1000000`)
   - **Date**: Transaction date
   - **Remarks**: Optional note (e.g., "January allocation")
2. Click **"Allocate to Sector"**

### What happens in the system

- A `SectorInvestment` record is created (audited)
- The sector's `SectorDueLedger` is updated: `due += amount`
- The dashboard's **Cash in Hand** decreases (Cash in Hand = investor deposits − sector allocations)

### Repeat

Allocate funds to all sectors. The total allocated should be ≤ total investor investment (Cash in Hand should be ≥ 0).

### Verify on Dashboard

Go to **Dashboard** (`/dashboard`):
- **Total Mudaraba Investment**: Sum of all investor balances
- **Cash in Hand**: Total collected − total allocated (should be ≥ 0)
- **Total Allocated**: Sum of all sector balances

---

## Step 3: Enter Sector Profits

**When**: At the end of the month, when you know how much profit each sector made.

**Where**: Sidebar → **Profit** → **Sector Profit** (`/profit/sector`)

### What to do

1. Navigate to the correct month using the **◀ ▶** month switcher at the top
2. For each of the 16 sectors, enter:
   - **Estimated Profit (Z column)**: The budgeted/target profit for the month
   - **Actual Profit (X column)**: The realized profit for the month
3. The **live totals row** at the bottom shows:
   - **Total Disbursed Profit** (a): Σ of all Disbursed Profit
   - **Total Actual Profit** (b): Σ of all Actual Profit
   - **Total Adv. Profit**: Disbursed − Actual

### How the columns map to the legacy report

- **Disbursed Profit** = profit paid in advance (the legacy "estimated" column)
- **Actual Profit** = profit actually realized at month end
- **Adv. Profit** = Disbursed − Actual (what the sectors over- or under-received)
- The distribution turns each investor's share of Disbursement Profit into their
  Profit as per deed % (from Actual Profit × Deed %), with the difference recorded
  as Advance Paid (see the rules at the top of this guide).

### Save as Draft vs Finalize

- **Save as Draft**: Saves the Disbursed/Actual values without running the distribution
- **Finalize Month**: Saves + runs the profit distribution (see Step 4)

---

## Step 4: Finalize the Month

**When**: After entering all sector profits.

**Where**: Same page — click the **"Finalize Month"** button at the bottom.

### What happens when you finalize

The system runs the **profit distribution** (legacy rules — see top of this guide):

1. Loads all sector profits for the month (a = Σ Disbursed, b = Σ Actual)
2. Loads all eligible investors (active + inside their profit-month window) and computes
   each one's net investment **up to the month** from the investment transactions
3. Computes per-investor: Inv Ratio, Disbursement Profit, Actual Profit, Profit as per deed %, Advance Paid (whole taka)
4. Writes all results to `investor_monthly_profit_details` (one row per eligible investor, including zero-investment rows)
5. Writes `monthly_profit_summary` with totals (a, b, Σh, Σi, M/Y, total investment, investor count)
6. Updates due ledgers: investor profit due (+= Advance Paid), sector profit due (+= Adv. Profit), director (M/Y) due (+= M/Y)
7. Writes an audit log entry: `reconcile` action

### After finalization

- The sector profit inputs become **read-only** (finalized status)
- The Investor Profit page (`/profit/investor`) now shows the full Profit Disbursement report
- The dashboard updates with the current month's profit figures

### After finalization

- The sector profit inputs become **read-only** (finalized status)
- The Investor Profit page (`/profit/investor`) now shows the full "For Sajid" grid
- The dashboard updates with the current month's profit figures

---

## Step 5: Review Investor Profit (Profit Disbursement)

**When**: After finalizing the month.

**Where**: Sidebar → **Profit** → **Investor Profit** (`/profit/investor`)

### What you'll see

- **Header lines**: Est. Profit (a) and Actual Profit (b) in TK
- **KPI cards**: Total Investment (C), Total Actual Profit, M/Y Profit
- **Profit Disbursement table**: Sl | Investor (with Inv (c) and Inv Ratio (d) under the name) | Disbursement Profit | Actual Profit | Deed % | Profit as per deed % | Advance Paid
- **Totals row**: directly under the last investor — Inv = Σc, Ratio ≈ Σd, Σe, Σf, Σh, Σi
- **Receivable / Payable block**:
  - `*** Receivable From Investors ***` — M/Y amount + sectors whose Actual < Disbursed + total
  - `*** Payable To Investors ***` — sectors whose Actual > Disbursed + total

### Color coding

- **Advance Paid**: Red = investor received more than their entitlement (owes M/Y), Green = investor is still owed

### What to check

1. **Est. Profit (a)** and **Actual Profit (b)** match your sector profit totals ✓
2. **Total Investment (C)** = Σ net investment up to the month over eligible investors ✓
3. **M/Y Profit** = b − Σ h ✓
4. **Σ f** (Actual Profit column total) = b ✓

---


## Step 6: Export to Excel

**When**: After reviewing the report — to share with the M/Y or archive.

**Where**: On the Investor Profit page — click the **"Export to Excel"** button (top right, next to the month switcher).

### What you get

- A file named `Profit Disbursement - {Month Year}.xlsx`
- The sheet tab is named `Profit Disbursement - {Month Year}`
- Columns: Sl, Investor, Reference, Inv (c), Inv Ratio (d), Disbursement Profit, Actual Profit, Deed %, Profit as per deed %, Advance Paid
- Below the data: totals row (Σc, Σe, Σf, Σh, Σi) and the M/Y profit row

---

## Step 7: Lock the Month

**When**: After reviewing and exporting — to prevent further edits.

**Where**: Sidebar → **Month Close** (`/month-close`)

### What to do

1. The **Month Close** page shows a checklist:
   - ✅ All active sectors have profit entries
   - ✅ All sector profits are finalized
   - ✅ Profit distribution has run
2. When all items are green, click **"Lock Month"** (superadmin only)

### After locking

- The sector profit page becomes read-only (inputs disabled)
- The investor profit page shows a "locked" badge
- No further edits without admin override (unlock)

### Unlocking

To make edits after locking: go to **Month Close** → click **"Unlock Month"** (superadmin only). This allows re-finalizing the month. The rollback-on-edit pattern ensures no double-counting.

---

## Step 8: Review Reports

**When**: Anytime — for audit, reconciliation, or sharing with investors.

**Where**: Sidebar → **Reports**

### Available reports

| Report | URL | What it shows | Export |
|--------|-----|---------------|--------|
| Investor Ledger | `/reports/investor-ledger` | Per-investor profit ledger: Month, Date, Disbursement Profit, Actual Profit, Deed %, Profit as per deed %, Advance Paid, Adv. Profit Adjustment — footer Final Balance = Σ Advance Paid − Σ Adv. Profit Adjustment | PDF |
| Sector Ledger | `/reports/sector-ledger` | Per-sector: investments + profit history + due | PDF |
| M/Y Ledger | `/reports/my-ledger` | M/Y withdrawals + profit accruals | PDF |
| Investment Profit | `/reports/investment-profit` | The month's Profit Disbursement columns across investors, with a Deed % filter | Excel |

### Using reports

1. Select the investor/sector/director from the dropdown
2. Filter by date range (optional)
3. View the timeline with running balance
4. Click **Export** to download PDF or Excel

---

## Monthly Workflow Checklist

Here's the checklist the M/Y follows every month:

```
□ 1. Add investment from investors
     → Investment → Investor page
     → Add money for each investor (or skip if already invested)

□ 2. Allocate funds to sectors
     → Investment → Sector page
     → Allocate to each sector as needed
     → Check Dashboard: Cash in Hand ≥ 0

□ 3. Enter sector profits
     → Profit → Sector Profit page
     → Enter Disbursed Profit + Actual Profit for each sector
     → Check the Est. and Actual totals

□ 4. Finalize the month
     → Click "Finalize Month" button
     → System runs the profit distribution (legacy rules)
     → All investor profit details computed

□ 5. Review investor profit
     → Profit → Investor Profit page
     → Check the Profit Disbursement table
     → Verify Est. Profit, Actual Profit, M/Y Profit

□ 6. Export to Excel
     → Click "Export to Excel" button
     → Download "Profit Disbursement - {Month Year}.xlsx"

□ 7. Lock the month
     → Month Close page
     → Verify checklist is all green
     → Click "Lock Month"

□ 9. Repeat next month
     → Navigate to the next month using the month switcher
     → Start again from Step 1 (or Step 3 if investments are already set)
```

---

## When to Do What

| Task | When | Frequency |
|------|------|-----------|
| Add investor investment | Start of month, or when a new investor joins | As needed |
| Withdraw investor investment | When an investor wants to exit or reduce | As needed |
| Allocate to sectors | After collecting investor funds | Monthly (or as needed) |
| Withdraw from sectors | When capital is returned from a sector | As needed |
| Enter sector Disbursed Profit | Start of month (paid in advance) | Monthly |
| Enter sector Actual Profit | End of month (realized) | Monthly |
| Finalize month | After all sector profits are entered | Monthly (once per month) |
| Review investor profit | After finalizing | Monthly |
| Export to Excel | After reviewing, before locking | Monthly |
| Lock month | After review + export | Monthly |
| Review reports | Anytime for audit | As needed |
| Profit adjustments (Fund A/B/Direct) | When correcting errors or adjusting | As needed |
| Opening balances | Only once at system startup | One-time |
| Full business-data reset | Starting over: re-enter investors/sectors from scratch | Rare (deliberate) |

---

## Starting Over: Full Business-Data Reset

If you want to wipe **all business data** (investors, sectors, directors,
transactions, balances, monthly profits, adjustments) and
re-enter everything from scratch — while keeping **all users and passwords**
so nobody is locked out — run this on the server:

```bash
cd /var/www/inventoryos.com/mudaraba
bash reset-production.sh
```

It backs up the database first (pg_dump), then runs
`php artisan mudaraba:reset-business-data`, which:

1. Asks for confirmation (aborts cleanly on "no" — nothing changes).
2. Takes its own pg_dump backup into `storage/app/private/backups/`.
3. Empties every business table (new records start from ID 1 again).
4. Prints a per-table verification report — every table must show `✓`.
5. Records the reset in the audit log.

After the reset every list is empty and every balance is 0. Log in with the
**existing** credentials and start adding investors from scratch. To restore
the pre-reset data, use the dump the reset printed (or `/root/mudaraba-backups/`
on the VPS) with the non-destructive recovery command:

```bash
php artisan mudaraba:restore-business-data /root/mudaraba-backups/pre-reset-20261230-205827.dump
php artisan mudaraba:restore-business-data --dry-run ...   # inspect the backup first
php artisan mudaraba:restore-business-data ... --with-users # also restore missing logins
php artisan mudaraba:restore-business-data --january        # no dump? repo opening state
```

It takes its own safety backup of the live DB first, restores the dump into a
scratch database migrated to the current schema, shows what the backup
contains, and copies the business rows back — existing users, menus and
permissions are never modified (missing users come back only with
`--with-users`, keeping their original passwords).

> This is different from the Month Reset page (deletes one month's
> calculation) and from the dev-only `CleanStartSeeder` (which would also
> wipe your users). Only run the full reset when you really mean it.

---

## Setting Up Opening Balances (One-Time)

**Where**: Sidebar → **Opening** → **Opening Balances** (`/opening`) — superadmin only.

Opening balances initialize the due ledgers when the system starts with real
money already invested. There are two ways to set the **Investor** balances:
manually in the table, or by importing an Excel file.

### Manual entry (Investors tab)

1. Fill **Capital Due** and **Profit Due** next to each investor
   (each row shows the investor's ID badge, e.g. `i01`).
2. Click **Save All**.

### Excel import (Investors tab)

1. Click **Download Template** — the file lists every investor with their
   unique **Investor ID** (`i01, i02, i03 …`) and **Name** pre-filled, plus
   their current ledger values as reference.
2. Open the file and fill in **Capital Due** and **Profit Due** for the
   investors you want to set:
   - Leave a cell **blank** to keep the existing value unchanged;
     enter `0` to explicitly set zero.
   - Do **not** edit the Investor ID / Name / Current columns.
3. Save and click **Import**.

### How investor capital reaches the profit engine

The profit distribution computes each investor's share from their
**investment transactions up to the month** (the legacy rule), not from the
ledger directly. Saving an opening balance (manually or via import)
therefore also **creates a matching investment transaction** for the
difference, dated to the investor's profit start month — so the capital is
visible to the distribution immediately.

For balances entered **before** this behaviour existed (ledger-only rows),
run the one-time repair command on the server:

```bash
php artisan mudaraba:backfill-opening-transactions          # apply
php artisan mudaraba:backfill-opening-transactions --dry-run # preview only
```

It creates one balancing `add` transaction per affected investor and skips
anyone who already has transactions. Nothing is deleted.

**How rows are matched** — automatically, no manual mapping:

| Situation | Result |
|-----------|--------|
| Row has Investor ID (`i01`), loose forms like `7`/`i7`/`I 07` also work | Matched by ID (authoritative) |
| Investor ID cell empty | Matched by exact Name (case-insensitive) |
| ID matches but the name in the file differs | Balance applied to the system investor; a warning is shown |
| Neither ID nor Name matches any investor | Row reported as an error and skipped |

After the import, a **results panel** shows how many investors were
processed, the total capital/profit imported, plus any warnings or row errors
so you can fix the file and re-upload (re-importing overwrites cleanly —
each import is idempotent for the same file).

### M/Y and Sectors tabs

Set the M/Y (director) due and the sector opening balances manually in their
tabs, then click **Save All**.

---

## Troubleshooting

### "No profit calculation for this month"

You see this on the Investor Profit page when you haven't finalized the month yet. Go to the Sector Profit page and click "Finalize Month".

### "Cannot lock — no profit calculation exists"

You need to finalize the month first (Step 4) before locking.

### Month is locked and I need to edit

Go to **Month Close** → click **"Unlock Month"** (superadmin only). Make your changes, then re-finalize and re-lock.

### Dashboard shows 0 for everything

Either:
- No investments have been added yet (Step 1)
- The cache hasn't expired (5-min TTL) — wait or run `php artisan cache:clear`

### Cannot log in ("Invalid username or password")

Login requires the username, a matching password (bcrypt in `password_hash`),
and `status` set to exactly `Active` (case-sensitive) — soft-deleted users can
never log in. Diagnose first:

```powershell
php artisan tinker
>>> App\Models\User::withTrashed()->where('username','E0001')->first()?->only('username','status','role','deleted_at')
```

Then repair with the non-destructive command (never touches business data):

```powershell
php artisan mudaraba:ensure-superadmin                                   # report + create if missing
php artisan mudaraba:ensure-superadmin --activate                        # fix status to "Active"
php artisan mudaraba:ensure-superadmin --password=NewPass123             # reset a forgotten password
php artisan mudaraba:ensure-superadmin --restore                         # bring back a soft-deleted user
php artisan mudaraba:ensure-superadmin --dry-run                         # report only
```

If the users table was wiped (e.g. by `migrate:fresh`), the command recreates
`E0001 / Mudaraba@2026`. Failed attempts are rate-limited to 5 per minute —
wait 60 seconds before retrying.

### Investor profit numbers don't match expectations

1. Check that the Est. Profit (a) and Actual Profit (b) totals match your sector profit entries
2. Check that Total Investment (C) is the Σ net investment **up to the month** over eligible investors (not the current balances)
3. M/Y profit = b − Σ h (this is an algebraic identity — it always holds)
4. Every eligible investor gets a row, even with zero investment

---

**End of Usage Guide.** For technical documentation, see [`README.md`](./README.md). For deployment, see [`DEPLOYMENT.md`](./DEPLOYMENT.md). For the full project plan, see [`../MUDARABA_LARAVEL_PROJECT_PLAN.md`](../MUDARABA_LARAVEL_PROJECT_PLAN.md).
