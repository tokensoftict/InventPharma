<?php

namespace App\Exports;

use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class DailyReconciliationExport implements FromView, ShouldAutoSize, WithStyles
{
    public function __construct(
        private readonly array $report,
        private readonly string $cashierLabel = 'All Cashiers',
    ) {
    }

    public function view(): View
    {
        return view('exports.daily_reconciliation', [
            'report' => $this->report,
            'cashierLabel' => $this->cashierLabel,
        ]);
    }

    public function styles(Worksheet $sheet): array
    {
        $sheet->getStyle('1:5')->getFont()->setBold(true);
        $sheet->getStyle('3:5')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $sheet->getStyle('3:5')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);

        return [];
    }
}
