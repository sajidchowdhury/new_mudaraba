<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        body { font-family: sans-serif; font-size: 12px; }
        h1 { font-size: 18px; color: #10B981; }
        h2 { font-size: 14px; margin-top: 20px; border-bottom: 2px solid #10B981; }
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th { background: #10B981; color: white; padding: 6px; text-align: left; font-size: 11px; }
        td { padding: 6px; border-bottom: 1px solid #ddd; font-size: 11px; }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .summary { margin: 15px 0; padding: 10px; background: #f0fdf4; border-radius: 5px; }
        .badge { display: inline-block; padding: 2px 8px; border-radius: 3px; font-size: 10px; }
        .badge-success { background: #d1fae5; color: #065f46; }
        .badge-danger { background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>
    <h1>Investor Ledger Report</h1>
    <p><strong>{{ $investor->name }}</strong> (Deed {{ $investor->deed_ratio }}%)</p>
    <p>Opening Capital: ৳{{ number_format($investor->dueLedger?->due ?? 0, 2) }}</p>
    @if ($dateFrom || $dateTo)
    <p>Period: {{ $dateFrom ?? 'Start' }} to {{ $dateTo ?? 'Now' }}</p>
    @endif

    <h2>Capital Transactions ({{ $transactions->count() }})</h2>
    <table>
        <thead>
            <tr><th>Date</th><th>Type</th><th class="text-right">Amount</th><th>Remarks</th></tr>
        </thead>
        <tbody>
            @foreach ($transactions as $tx)
            <tr>
                <td>{{ $tx->transaction_date?->format('Y-m-d') }}</td>
                <td><span class="badge {{ $tx->type->value === 'add' ? 'badge-success' : 'badge-danger' }}">{{ ucfirst($tx->type->value) }}</span></td>
                <td class="text-right">{{ $tx->type->value === 'add' ? '+' : '-' }}৳{{ number_format($tx->amount, 2) }}</td>
                <td>{{ $tx->remarks ?? '—' }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    @if ($profitDetails->isNotEmpty())
    <h2>Profit Distribution ({{ $profitDetails->count() }})</h2>
    <table>
        <thead>
            <tr>
                <th>Month</th>
                <th>Date</th>
                <th class="text-right">Disbursement Profit</th>
                <th class="text-right">Actual Profit</th>
                <th class="text-center">Deed %</th>
                <th class="text-right">Profit as per deed %</th>
                <th class="text-right">Advance Paid</th>
                <th class="text-right">Adv. Profit Adjustment</th>
            </tr>
        </thead>
        <tbody>
            @php
                $totalAdvancePaid = 0;
                $totalAdjustment = 0;
            @endphp
            @foreach ($profitDetails as $d)
                @php
                    $advancePaid = (float) $d->advance_difference;
                    $adjustment = (float) ($adjustmentsByMonth[$d->profit_month] ?? 0);
                    $totalAdvancePaid += $advancePaid;
                    $totalAdjustment += $adjustment;
                @endphp
                <tr>
                    <td>{{ $d->profit_month }}</td>
                    <td>{{ $d->transaction_date?->format('Y-m-d') }}</td>
                    <td class="text-right">৳{{ number_format($d->primary_profit_share, 2) }}</td>
                    <td class="text-right">৳{{ number_format($d->actual_profit_at_full, 2) }}</td>
                    <td class="text-center">{{ number_format($d->deed_ratio, 2) }}</td>
                    <td class="text-right">৳{{ number_format($d->actual_profit_due, 2) }}</td>
                    <td class="text-right">৳{{ number_format($advancePaid, 2) }}</td>
                    <td class="text-right">{{ $adjustment != 0 ? '-৳' . number_format($adjustment, 2) : '—' }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="6"><strong>Final Balance = Σ Advance Paid − Σ Adv. Profit Adjustment</strong></td>
                <td class="text-right"><strong>৳{{ number_format($totalAdvancePaid, 2) }}</strong></td>
                <td class="text-right"><strong>{{ $totalAdjustment != 0 ? '-৳' . number_format($totalAdjustment, 2) : '—' }}</strong></td>
            </tr>
            <tr>
                <td colspan="7" class="text-right"><strong>Final Balance</strong></td>
                <td class="text-right"><strong>৳{{ number_format($totalAdvancePaid - $totalAdjustment, 2) }}</strong></td>
            </tr>
        </tbody>
    </table>
    @endif

    @if (isset($adjustmentsByMonth) && $adjustmentsByMonth->isNotEmpty())
    <h2>Profit Adjustments ({{ $adjustmentsByMonth->count() }} months)</h2>
    <table>
        <thead>
            <tr><th>Month</th><th class="text-right">Amount</th></tr>
        </thead>
        <tbody>
            @foreach ($adjustmentsByMonth as $month => $amount)
            <tr>
                <td>{{ $month }}</td>
                <td class="text-right">-৳{{ number_format($amount, 2) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>
    @endif

    <p style="margin-top: 30px; font-size: 10px; color: #888;">Generated on {{ now()->format('Y-m-d H:i') }} by Mudaraba System</p>
</body>
</html>
