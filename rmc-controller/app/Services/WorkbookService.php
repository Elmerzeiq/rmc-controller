<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class WorkbookService
{
    public function read(string $path): array
    {
        $fail = fn ($message) => throw ValidationException::withMessages(['file' => $message]);
        $kind = IOFactory::identify($path);
        if (! in_array($kind, ['Xlsx', 'Xls'], true)) {
            $fail('Gunakan workbook Excel .xlsx atau .xls yang valid.');
        }
        if ($kind === 'Xlsx') {
            $zip = new \ZipArchive;
            if ($zip->open($path) !== true) {
                $fail('Workbook rusak.');
            }
            $bytes = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $bytes += $zip->statIndex($i)['size'];
            }
            $zip->close();
            if ($bytes > config('rmc.max_uncompressed_bytes')) {
                $fail('Ukuran workbook setelah ekstraksi melebihi batas.');
            }
        }
        $reader = IOFactory::createReader($kind);
        $info = $reader->listWorksheetInfo($path);
        if (! $info) {
            $fail('Workbook tidak memiliki worksheet.');
        }
        if (
            $info[0]['totalRows'] > config('rmc.max_rows') + 1 ||
            $info[0]['totalColumns'] > config('rmc.max_columns')
        ) {
            $fail('Jumlah baris/kolom melebihi batas. Pisahkan workbook.');
        }
        $reader->setLoadSheetsOnly($info[0]['worksheetName']);
        $reader->setReadDataOnly(false);
        $book = $reader->load($path);
        $sheet = $book->getSheet(0);
        $maxColumn = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $headers = [];
        for ($c = 1; $c <= $maxColumn; $c++) {
            $cell = $sheet->getCell([$c, 1]);
            if ($cell->isFormula()) {
                $fail('Header tidak boleh berupa formula.');
            }
            $headers[] =
                Date::isDateTime($cell) && is_numeric($cell->getValue())
                    ? Date::excelToDateTimeObject($cell->getValue())->format('M-y')
                    : trim((string) $cell->getValue());
        }
        $rows = [];
        for ($r = 2; $r <= $sheet->getHighestDataRow(); $r++) {
            $raw = [];
            $formatted = [];
            $errors = [];
            for ($c = 1; $c <= $maxColumn; $c++) {
                $cell = $sheet->getCell([$c, $r]);
                $value = $cell->getValue();
                if ($cell->isFormula()) {
                    $cached = $cell->getOldCalculatedValue();
                    if (! is_numeric($cached)) {
                        $errors[$c - 1] =
                            'Formula pada '.
                            ($headers[$c - 1] ?: 'kolom '.$c).
                            ' tidak mempunyai hasil numerik tersimpan. Hitung dan simpan ulang di Excel.';
                    }
                    $value = ['formula' => $value, 'cached' => $cached];
                }
                $raw[] = $value;
                $formatted[] = $cell->isFormula() ? null : $cell->getFormattedValue();
            }
            if (! count(array_filter($raw, fn ($v) => $v !== null && $v !== ''))) {
                continue;
            }
            $rows[] = [
                'line' => $r,
                'raw' => $raw,
                'formatted' => $formatted,
                'errors' => array_values($errors),
                'errors_by_column' => $errors,
            ];
        }
        $book->disconnectWorksheets();
        if (! $rows) {
            $fail('Workbook tidak memiliki baris data.');
        }

        return compact('headers', 'rows');
    }

    public function scalar(mixed $value): mixed
    {
        return is_array($value) && array_key_exists('formula', $value) ? $value['cached'] : $value;
    }
}
