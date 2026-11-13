<?php

namespace App\Services;

use App\Models\ImportBatch;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportExportService
{
    public function download(string $name, array $headers, iterable $rows, array $numericColumns = [], array $numberFormats = [], array $textColumns = [])
    {
        return response()->streamDownload(
            function () use ($headers, $rows, $numericColumns, $numberFormats, $textColumns) {
                $book = new Spreadsheet;
                $sheet = $book->getActiveSheet();
                $sheet->setTitle('RMC Control');
                foreach ($textColumns as $index) {
                    $column = Coordinate::stringFromColumnIndex($index + 1);
                    $sheet->getStyle($column.':'.$column)->getNumberFormat()->setFormatCode('@');
                }
                foreach ($headers as $i => $header) {
                    $sheet->setCellValueExplicit([$i + 1, 1], (string) $header, DataType::TYPE_STRING);
                }
                $r = 2;
                foreach ($rows as $row) {
                    foreach (array_values($row) as $i => $value) {
                        if (is_array($value)) {
                            $value = $value['formula'] ?? json_encode($value, JSON_UNESCAPED_UNICODE);
                        }
                        // Explicit cell typing prevents Excel formula injection, including = + - @ prefixes.
                        $numeric = in_array($i, $numericColumns, true) && is_numeric($value);
                        $sheet->setCellValueExplicit(
                            [$i + 1, $r],
                            $value === null ? '' : ($numeric ? (float) $value : (string) $value),
                            $numeric ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING,
                        );
                        if ($numeric) {
                            $sheet
                                ->getStyle([$i + 1, $r])
                                ->getNumberFormat()
                                ->setFormatCode($numberFormats[$i] ?? '#,##0.000000;[Red]-#,##0.000000');
                        }
                    }
                    $r++;
                }
                $last = Coordinate::stringFromColumnIndex(max(1, count($headers)));
                $sheet
                    ->getStyle('A1:'.$last.'1')
                    ->getFont()
                    ->setBold(true)
                    ->getColor()
                    ->setARGB('FFFFFFFF');
                $sheet
                    ->getStyle('A1:'.$last.'1')
                    ->getFill()
                    ->setFillType(Fill::FILL_SOLID)
                    ->getStartColor()
                    ->setARGB('FF142D4E');
                $sheet->freezePane('C2');
                $sheet->setAutoFilter('A1:'.$last.max(1, $r - 1));
                for ($i = 1; $i <= count($headers); $i++) {
                    $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($i))->setWidth(23);
                }
                (new Xlsx($book))->save('php://output');
                $book->disconnectWorksheets();
            },
            preg_replace('/[^a-zA-Z0-9_-]/', '_', $name).'-'.now()->format('Ymd-His').'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function batch(ImportBatch $batch)
    {
        return $this->download(
            'import-'.$batch->type.'-'.$batch->id,
            $batch->headers,
            $batch->rows()->orderBy('line_number')->get()->map(fn ($r) => $r->raw_values),
        );
    }
}
