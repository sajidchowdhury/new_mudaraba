<?php

namespace App\Models;

use App\Services\AuditService;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'profit_month', 'transaction_date', 'investor_id',
    'investment', 'investment_ratio',
    'primary_profit_share', 'actual_profit_at_full',
    'deed_ratio', 'actual_profit_due',
    'advance_difference',
    'batch_uuid', 'created_by',
])]
class InvestorMonthlyProfitDetail extends Model
{
    use Auditable, HasFactory;

    // No soft deletes — these are computed snapshot rows; rollback = delete
    public const UPDATED_AT = null; // append-only snapshot per month

    protected $casts = [
        'transaction_date' => 'date',
        'investment' => 'decimal:2',
        'investment_ratio' => 'decimal:6',
        'primary_profit_share' => 'decimal:2',
        'actual_profit_at_full' => 'decimal:2',
        'deed_ratio' => 'decimal:2',
        'actual_profit_due' => 'decimal:2',
        'advance_difference' => 'decimal:2',
        'batch_uuid' => 'string',
    ];

    public function investor(): BelongsTo
    {
        return $this->belongsTo(Investor::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /* -------------------------------------------------------
     * Scopes
     * ----------------------------------------------------- */
    public function scopeForMonth($query, string $month)
    {
        return $query->where('profit_month', $month);
    }

    public function scopeForInvestor($query, int $investorId)
    {
        return $query->where('investor_id', $investorId);
    }

    public function scopeInBatch($query, string $batchUuid)
    {
        return $query->where('batch_uuid', $batchUuid);
    }

    /* -------------------------------------------------------
     * Auditable override
     * ----------------------------------------------------- */
    /**
     * This model is a per-month per-investor snapshot row that gets
     * bulk-deleted + bulk-inserted every time the ProfitCalculatorService
     * re-finalizes a month. Auditing every individual row would generate
     * ~150 audit log entries per re-finalize — pure noise.
     *
     * Strategy: log CREATE events only (so we know who first computed
     * the month's profits), skip DELETE events (the bulk delete during
     * re-finalize is plumbing — the user intent is "re-run the calc",
     * which the ProfitCalculatorService logs explicitly as a
     * 'reconcile' action via AuditService::log directly).
     */
    protected static function shouldAudit(string $action, $model): bool
    {
        return $action !== AuditService::ACTION_DELETE;
    }

    /* -------------------------------------------------------
     * Helpers — sign conventions (legacy report meaning)
     * ----------------------------------------------------- */

    /**
     * Was the investor over-paid in advance? (positive Advance Paid)
     * The investor received more Disbursement Profit than their final
     * entitlement per Deed % — they owe M/Y the difference.
     */
    public function wasOverpaid(): bool
    {
        return (float) $this->advance_difference > 0;
    }

    /**
     * Was the investor under-paid? (negative Advance Paid)
     * The investor received less than their final entitlement —
     * M/Y still owes them the difference.
     */
    public function wasUnderpaid(): bool
    {
        return (float) $this->advance_difference < 0;
    }

    /**
     * Settlement direction of the month's Advance Paid for this investor:
     * positive (investor took an advance) / negative (still owed) / settled.
     */
    public function settlementDirection(): string
    {
        $advance = (float) $this->advance_difference;

        return match (true) {
            $advance > 0 => 'receivable',   // investor received more than owed
            $advance < 0 => 'payable',      // investor is still owed
            default => 'settled',
        };
    }
}
