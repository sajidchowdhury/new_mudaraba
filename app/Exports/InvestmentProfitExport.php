<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * InvestmentProfitExport — the legacy "Profit Disbursement" report as Excel.
 *
 * Columns (legacy labels):
 *   Sl | Investor | Reference | Inv (c) | Inv Ratio (d) | Disbursement Profit (e)
 *   Actual Profit (f) | Deed % (g) | Profit as per deed % (h) | Advance Paid (i)
 *
 * Totals row: Σc, Σe, Σf, Σh, Σi — then the M/Y profit row (b − Σh).
 */
class InvestmentProfitExport implements FromCollection, WithColumnWidths, WithEvents, WithHeadings, WithMapping, WithStyles, WithTitle
{
    public function __construct(
        private readonly Collection $details,
        private readonly ?object $summary,
        private readonly string $month,
    ) {}

    public function title(): string
    {
        $label = date('F, Y', strtotime($this->month));
        $title = "Profit Disbursement - {$label}";

        return strlen($title) > 31 ? substr($title, 0, 31) : $title;
    }

    public function collection(): Collection
    {
        return $this->details;
    }

    public function headings(): array
    {
        return [
            'Sl', 'Investor', 'Reference',
            'Inv (c)', 'Inv Ratio (d)', 'Disbursement Profit',
            'Actual Profit', 'Deed %', 'Profit as per deed %', 'Advance Paid',
        ];
    }

    public function map($detail): array
    {
        static $sl = 0;
        $sl++;

        return [
            $sl,
            $detail->investor?->name ?? '—',
            $detail->investor?->reference ?? '',
            (float) $detail->investment,
            (float) $detail->investment_ratio,
            (float) $detail->primary_profit_share,
            (float) $detail->actual_profit_at_full,
            (float) $detail->deed_ratio,
            (float) $detail->actual_profit_due,
            (float) $detail->advance_difference,
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 6, 'B' => 25, 'C' => 12,
            'D' => 16, 'E' => 12, 'F' => 18,
            'G' => 16, 'H' => 8, 'I' => 18,
            'J' => 14,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'size' => 12, 'color' => ['rgb' => 'FFFFFF']],
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'color' => ['rgb' => '10B981']],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet;
                $lastRow = $sheet->getHighestDataRow() + 2;

                // ---- Totals row (legacy: Total | Σc | Σe | Σf | Σh | Σi) ----
                $sheet->setCellValue("A{$lastRow}", 'Total');
                $sheet->setCellValue("D{$lastRow}", $this->summary?->total_mudaraba_investment ?? 0);   // Σc
                $sheet->setCellValue("F{$lastRow}", $this->summary?->total_estimated_profit ?? 0);      // Σe
                $sheet->setCellValue("G{$lastRow}", $this->summary?->total_actual_profit ?? 0);         // Σf
                $sheet->setCellValue("I{$lastRow}", $this->summary?->total_investor_profit_due ?? 0);   // Σh
                $sheet->setCellValue("J{$lastRow}", $this->summary?->total_investor_advance_diff ?? 0); // Σi

                $sheet->getStyle("A{$lastRow}:J{$lastRow}")->getFont()->setBold(true);
                $sheet->getStyle("A{$lastRow}:J{$lastRow}")->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()->setRGB('D1FAE5');

                // ---- M/Y profit row (b − Σh) ----
                $myRow = $lastRow + 1;
                $sheet->setCellValue("A{$myRow}", 'M/Y:');
                $sheet->setCellValue("D{$myRow}", $this->summary?->my_profit ?? 0);
                $sheet->getStyle("A{$myRow}")->getFont()->setBold(true);
                $sheet->getStyle("D{$myRow}")->getFont()->setBold(true);

                // Format monetary columns as #,##0.00
                for ($col = 'D'; $col <= 'J'; $col++) {
                    $sheet->getStyle("{$col}2:{$col}{$myRow}")
                        ->getNumberFormat()->setFormatCode('#,##0.00');
                }
            },
        ];
    }
}
