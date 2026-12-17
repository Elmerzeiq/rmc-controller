<?php

namespace App\Services;

use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class A3ReportExportService
{
    public function download(Collection $reports, array $controls, ?int $warehouseId, string $warehouse,
        ?string $dateFrom, ?string $dateTo, ?string $source)
    {
        $name = 'a3-report-'.($dateFrom ?? 'kosong').'-'.($dateTo ?? 'kosong').'.xlsx';

        return response()->streamDownload(function () use ($reports, $controls, $warehouseId, $warehouse, $dateFrom, $dateTo, $source) {
            $book = new Spreadsheet;
            try {
                if ($reports->isEmpty()) {
                    $book->getActiveSheet()->setTitle('A3 Report')->setCellValue('A1', 'Tidak ada laporan A3 pada rentang terpilih.');
                }
                foreach ($reports->values() as $index => $monthly) {
                    $sheet = $index === 0 ? $book->getActiveSheet() : $book->createSheet();
                    $sheet->setTitle($monthly['period']->month->format('Y-m'));
                    $this->writeMonth($sheet, $monthly, $controls, $warehouseId, $warehouse, $dateFrom, $dateTo, $source);
                }
                $book->setActiveSheetIndex(0);
                (new Xlsx($book))->save('php://output');
            } finally {
                $book->disconnectWorksheets();
            }
        }, $name, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    private function writeMonth(Worksheet $sheet, array $monthly, array $controls, ?int $warehouseId,
        string $warehouse, ?string $dateFrom, ?string $dateTo, ?string $source): void
    {
        $headers = ['NO', 'BATAS OVERUSE', 'PART NO ERP', 'PART NO', 'DESCRIPTION', 'UNIT', 'SOURCE',
            'SNP', 'MIN', 'MAX', 'BEGINNING', 'STATUS', 'CONTROL'];
        $lastColumn = Coordinate::stringFromColumnIndex(14 + count($monthly['dates']));
        $sheet->mergeCells('A1:'.$lastColumn.'1');
        $sheet->setCellValueExplicit('A1', 'A3 REPORT - '.$monthly['period']->month->format('F Y'), DataType::TYPE_STRING);
        $sheet->mergeCells('A2:'.$lastColumn.'2');
        $sheet->setCellValueExplicit('A2', $dateFrom.' s/d '.$dateTo.' | Gudang: '.$warehouse.' | SOURCE: '.($source ?? 'LOCAL & IMPORT'), DataType::TYPE_STRING);
        foreach ($headers as $index => $header) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->mergeCells($column.'4:'.$column.'5');
            $sheet->setCellValueExplicit([$index + 1, 4], $header, DataType::TYPE_STRING);
        }
        $sheet->mergeCells('N4:'.$lastColumn.'4');
        $sheet->setCellValueExplicit('N4', $monthly['period']->month->format('F Y'), DataType::TYPE_STRING);
        $sheet->setCellValue('N5', 'TOTAL BULAN');
        foreach ($monthly['dates'] as $index => $date) {
            $sheet->setCellValueExplicit([$index + 15, 5], $date->format('Y-m-d'), DataType::TYPE_STRING);
        }
        $rowNumber = 6;
        $rows = $monthly['rows']->sort(fn ($a, $b) => strcmp($a['line']->part_no_erp, $b['line']->part_no_erp)
            ?: strcmp($a['source']['source'], $b['source']['source'])
            ?: strcmp($a['line']->unit ?? '', $b['line']->unit ?? ''))->values();
        foreach ($rows as $index => $row) {
            $line = $row['line'];
            $first = $rowNumber;
            foreach ($controls as $type => $label) {
                if ($rowNumber === $first) {
                    $identity = [
                        $index + 1, $line->overuseTolerancePercent(), $line->part_no_erp,
                        implode(' / ', $row['source']['metadata']['part_no_old'] ?? []), $line->part_name,
                        $line->unit, $row['source']['source'], $line->snp, $line->minimum_stock, $line->maximum_stock,
                        $warehouseId === null ? $line->beginning_stock : $row['warehouse_stock']?->beginning_stock,
                        $row['status'] === 'empty' ? 'Belum diatur' : ucfirst($row['status']),
                    ];
                    foreach ($identity as $column => $value) {
                        $this->cell($sheet, $column + 1, $rowNumber, $value,
                            in_array($column, [0, 1, 7, 8, 9, 10], true),
                            in_array($column, [7, 8, 9, 10], true));
                    }
                    $sheet->getStyle([2, $rowNumber])->getNumberFormat()->setFormatCode('0.##"%"');
                }
                $this->cell($sheet, 13, $rowNumber, $label);
                $this->cell($sheet, 14, $rowNumber, $row['totals'][$type] ?? null, true, true);
                foreach ($monthly['dates'] as $dateIndex => $date) {
                    $value = $row['daily'][$date->format('Y-m-d')][$type] ?? null;
                    $this->cell($sheet, $dateIndex + 15, $rowNumber, $value, true, true);
                }
                $rowNumber++;
            }
            if ($rowNumber - $first > 1) {
                for ($column = 1; $column <= 12; $column++) {
                    $letter = Coordinate::stringFromColumnIndex($column);
                    $sheet->mergeCells($letter.$first.':'.$letter.($rowNumber - 1));
                }
            }
        }
        $sheet->getStyle('A4:'.$lastColumn.'5')->getFont()->setBold(true)->getColor()->setARGB('FFFFFFFF');
        $sheet->getStyle('A4:'.$lastColumn.'5')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF174B93');
        foreach ($monthly['dates'] as $index => $date) {
            if (! $monthly['calendar'][$date->format('Y-m-d')]['is_working']) {
                $sheet->getStyle([$index + 15, 5])->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB('FF6B7280');
            }
        }
        $sheet->getStyle('A4:'.$lastColumn.max(5, $rowNumber - 1))->getAlignment()->setVertical('center')->setWrapText(true);
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $sheet->getRowDimension(1)->setRowHeight(24);
        $sheet->getRowDimension(2)->setRowHeight(30);
        for ($column = 1; $column <= 14 + count($monthly['dates']); $column++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth($column >= 15 ? 14 : 18);
        }
        $sheet->getColumnDimension('C')->setWidth(27);
        $sheet->getColumnDimension('E')->setWidth(32);
        $sheet->getColumnDimension('M')->setWidth(24);
        $sheet->freezePane('N6');
        $sheet->getPageSetup()->setOrientation('landscape')->setFitToWidth(1)->setFitToHeight(0);
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd(4, 5);
    }

    private function cell(Worksheet $sheet, int $column, int $row, mixed $value, bool $numeric = false, bool $round = false): void
    {
        $isNumber = $numeric && $value !== null && is_numeric($value);
        $sheet->setCellValueExplicit([$column, $row], $value === null ? '' : ($isNumber ? (float) $value : (string) $value),
            $isNumber ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING);
        if ($isNumber) {
            $integer = bccomp((string) $value, bcadd((string) $value, '0', 0), 6) === 0;
            $sheet->getStyle([$column, $row])->getNumberFormat()->setFormatCode($round || $integer ? '#,##0' : '#,##0.######');
            $sheet->getStyle([$column, $row])->getAlignment()->setHorizontal('right');
        }
    }
}
