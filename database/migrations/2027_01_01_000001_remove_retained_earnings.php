<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remove retained earnings completely — the legacy PHP app does not have
 * it, so the Laravel profit distribution must not either.
 *
 * Drops:
 *   - tables retained_earnings, retained_earnings_distributions
 *   - investor_monthly_profit_details.retained_earnings_credit, net_settlement
 *   - monthly_profit_summary.total_investor_retained, my_profit_ratio
 *
 * Reversible: down() recreates the tables and columns (data is lost —
 * the retained-earnings model itself is gone).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('retained_earnings_distributions');
        Schema::dropIfExists('retained_earnings');

        Schema::table('investor_monthly_profit_details', function (Blueprint $table) {
            foreach (['retained_earnings_credit', 'net_settlement'] as $column) {
                if (Schema::hasColumn('investor_monthly_profit_details', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('monthly_profit_summary', function (Blueprint $table) {
            foreach (['total_investor_retained', 'my_profit_ratio'] as $column) {
                if (Schema::hasColumn('monthly_profit_summary', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::create('retained_earnings', function (Blueprint $table) {
            $table->id();
            $table->date('profit_month')->unique();
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->decimal('investor_portion_pct', 5, 2)->default(71);
            $table->decimal('my_portion_pct', 5, 2)->default(29);
            $table->decimal('investor_portion_amount', 18, 2)->default(0);
            $table->decimal('my_portion_amount', 18, 2)->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('retained_earnings_distributions', function (Blueprint $table) {
            $table->id();
            $table->date('profit_month');
            $table->foreignId('investor_id')->constrained('investors')->cascadeOnDelete();
            $table->decimal('investment_ratio', 10, 6)->default(0);
            $table->decimal('retained_earnings_credit', 20, 2)->default(0);
            $table->uuid('batch_uuid')->nullable();
            $table->timestamps();
            $table->unique(['profit_month', 'investor_id']);
        });

        Schema::table('investor_monthly_profit_details', function (Blueprint $table) {
            foreach (['retained_earnings_credit', 'net_settlement'] as $column) {
                if (! Schema::hasColumn('investor_monthly_profit_details', $column)) {
                    $table->decimal($column, 20, 2)->default(0);
                }
            }
        });

        Schema::table('monthly_profit_summary', function (Blueprint $table) {
            if (! Schema::hasColumn('monthly_profit_summary', 'total_investor_retained')) {
                $table->decimal('total_investor_retained', 18, 2)->default(0);
            }
            if (! Schema::hasColumn('monthly_profit_summary', 'my_profit_ratio')) {
                $table->decimal('my_profit_ratio', 6, 2)->default(0);
            }
        });
    }
};
