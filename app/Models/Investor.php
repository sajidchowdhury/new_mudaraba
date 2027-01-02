<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'investor_code', 'name', 'name_as_per_nid', 'category', 'reference', 'mobile', 'address',
    'deed_ratio', 'start_profit_month', 'end_profit_month', 'status',
])]
class Investor extends Model
{
    use HasFactory, SoftDeletes;

    protected $casts = [
        'deed_ratio' => 'string',   // whole percent 1–100, stored as string
        // Month boundaries are whole dates ('YYYY-MM-01'); the explicit
        // format keeps SQLite comparisons correct (a plain 'date' cast
        // stores 'YYYY-MM-DD 00:00:00', which breaks month-boundary
        // string comparisons in SQLite).
        'start_profit_month' => 'date:Y-m-d',
        'end_profit_month' => 'date:Y-m-d',
    ];

    protected static function booted(): void
    {
        // Every investor always gets a unique i-number (i01, i02 …). The
        // assignment lives here — not in the controller — so every creation
        // path (forms, seeders, imports) is covered. An explicit
        // investor_code (user-supplied ID) is respected as-is; the unique
        // constraint remains the last line of defence.
        static::creating(function (self $investor) {
            if (blank($investor->investor_code)) {
                $investor->investor_code = self::nextCode();
            }
        });
    }

    /* -------------------------------------------------------
     * Investor ID (i-format)
     * ----------------------------------------------------- */

    /**
     * Normalize a user-supplied investor ID to the canonical i-format.
     *
     * Accepts: "i01", "I07", "i 7", "7", "i101" → "i01", "i07", "i07", "i07", "i101".
     * Returns null when blank or not recognizable as an i-number ≥ 1.
     */
    public static function normalizeCode(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        $raw = strtolower(preg_replace('/\s+/', '', $raw));

        // A bare number ("7") means the i-prefixed code.
        if (ctype_digit($raw)) {
            $raw = 'i'.$raw;
        }

        if (! preg_match('/^i(\d+)$/', $raw, $m)) {
            return null;
        }

        $number = (int) $m[1];
        if ($number < 1) {
            return null;
        }

        return 'i'.str_pad((string) $number, 2, '0', STR_PAD_LEFT);
    }

    /**
     * The next free investor ID in i-format (i01, i02, …), considering
     * soft-deleted investors so codes are never reused.
     */
    public static function nextCode(): string
    {
        $max = Investor::withTrashed()
            ->get(['investor_code'])
            ->map(fn (self $investor) => (int) substr((string) $investor->investor_code, 1))
            ->filter(fn (int $n) => $n > 0)
            ->max() ?? 0;

        return 'i'.str_pad((string) ($max + 1), 2, '0', STR_PAD_LEFT);
    }

    public function investmentTransactions(): HasMany
    {
        return $this->hasMany(InvestmentTransaction::class)->orderBy('transaction_date');
    }

    public function monthlyProfitDetails(): HasMany
    {
        return $this->hasMany(InvestorMonthlyProfitDetail::class)->orderBy('profit_month', 'desc');
    }

    /* -------------------------------------------------------
     * Due ledgers
     * ----------------------------------------------------- */
    public function dueLedger(): HasOne
    {
        return $this->hasOne(InvestorDueLedger::class);
    }

    public function profitDueLedger(): HasOne
    {
        return $this->hasOne(InvestorProfitDueLedger::class);
    }

    /* -------------------------------------------------------
     * Advance profit adjustments (Type C targeting this investor)
     * ----------------------------------------------------- */
    public function advanceProfitAdjustments(): HasMany
    {
        return $this->hasMany(AdvanceProfitAdjustment::class)->orderBy('transaction_date', 'desc');
    }

    /**
     * Convenience: deed ratio as a float (e.g. 1.0 / 0.8 / 0.75) for profit calcs.
     */
    public function deedRatioFloat(): float
    {
        return ((float) $this->deed_ratio) / 100;
    }
}
