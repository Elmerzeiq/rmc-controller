<?php

namespace App\Services;

use App\Models\ImportBatch;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Shared\Date;

class WorkbookService
{
    private ?array $staging = null;

    public function useStaging(string $path, string $directory, int $cursor): void
    {
        $this->staging = compact('path', 'directory', 'cursor');
    }

    public function clearStaging(): void
    {
        $this->staging = null;
    }

    private function reader(string $path): array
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

        return [$reader, $info];
    }

    /** Load one row range at a time, retaining Excel's cached formula results. */
    public function readChunks(string $path, int $chunkSize = 500, ?string $sheetName = null, int $startRow = 2, ?int $endRow = null): \Generator
    {
        if ($this->staging !== null && $this->staging['path'] === $path) {
            $found = false;
            for ($cursor = 2; $cursor < $this->staging['cursor']; $cursor += 500) {
                $file = $this->staging['directory'].'/'.$cursor.'.json';
                if (! is_file($file)) {
                    throw ValidationException::withMessages(['file' => 'Checkpoint staging tidak lengkap. Buat preview ulang.']);
                }
                $chunk = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
                $found = $found || (bool) $chunk['rows'];
                yield $chunk;
            }
            if (! $found) {
                throw ValidationException::withMessages(['file' => 'Workbook tidak memiliki baris data.']);
            }

            return;
        }
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('Chunk size must be positive.');
        }
        [$reader, $info] = $this->reader($path);
        $selected = $sheetName === null ? $info[0] : collect($info)->firstWhere('worksheetName', $sheetName);
        if (! $selected) {
            throw ValidationException::withMessages(['sheet_name' => 'Sheet tidak ditemukan.']);
        }
        if ($selected['totalRows'] > config('rmc.max_rows') + 1 || $selected['totalColumns'] > config('rmc.max_columns')) {
            throw ValidationException::withMessages(['file' => 'Jumlah baris/kolom melebihi batas. Pisahkan workbook.']);
        }
        $reader->setLoadSheetsOnly($selected['worksheetName']);
        $reader->setReadDataOnly(false);
        $filter = new class implements IReadFilter
        {
            public int $start = 2;

            public int $end = 1;

            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row === 1 || ($row >= $this->start && $row <= $this->end);
            }
        };
        $reader->setReadFilter($filter);
        $book = $reader->load($path);
        try {
            $sheet = $book->getSheet(0);
            $headers = [];
            for ($c = 1; $c <= $selected['totalColumns']; $c++) {
                $cell = $sheet->getCell([$c, 1]);
                if ($cell->isFormula()) {
                    throw ValidationException::withMessages(['file' => 'Header tidak boleh berupa formula.']);
                }
                $headers[] = Date::isDateTime($cell) && is_numeric($cell->getValue())
                    ? Date::excelToDateTimeObject($cell->getValue())->format('M-y')
                    : trim((string) $cell->getValue());
            }
        } finally {
            $book->disconnectWorksheets();
            unset($sheet, $cell, $book);
        }
        yield ['headers' => $headers, 'rows' => [], 'read_sheet_rows' => 0,
            'total_sheet_rows' => max(0, $selected['totalRows'] - 1)];
        $found = false;
        for ($start = $startRow; $start <= min($selected['totalRows'], $endRow ?? PHP_INT_MAX); $start += $chunkSize) {
            $filter->start = $start;
            $filter->end = min($start + $chunkSize - 1, $selected['totalRows']);
            $book = $reader->load($path);
            try {
                $sheet = $book->getSheet(0);
                $rows = [];
                for ($r = $start; $r <= $filter->end; $r++) {
                    $raw = $formatted = $errors = [];
                    for ($c = 1; $c <= count($headers); $c++) {
                        $cell = $sheet->getCell([$c, $r]);
                        $value = $cell->getValue();
                        if ($cell->isFormula()) {
                            $cached = $cell->getOldCalculatedValue();
                            if (! is_numeric($cached)) {
                                $errors[$c - 1] = 'Formula pada '.($headers[$c - 1] ?: 'kolom '.$c)
                                    .' tidak mempunyai hasil numerik tersimpan. Hitung dan simpan ulang di Excel.';
                            }
                            $value = ['formula' => $value, 'cached' => $cached];
                        }
                        $raw[] = $value;
                        $formatted[] = $cell->isFormula() ? null : $cell->getFormattedValue();
                    }
                    if (! count(array_filter($raw, fn ($v) => $v !== null && $v !== ''))) {
                        continue;
                    }
                    $rows[] = ['line' => $r, 'raw' => $raw, 'formatted' => $formatted,
                        'errors' => array_values($errors), 'errors_by_column' => $errors];
                }
            } finally {
                $book->disconnectWorksheets();
                unset($sheet, $cell, $book);
            }
            $found = $found || (bool) $rows;
            yield ['headers' => $headers, 'rows' => $rows, 'read_sheet_rows' => $filter->end - 1,
                'total_sheet_rows' => max(0, $selected['totalRows'] - 1)];
            unset($rows);
        }
        if (! $found && $endRow === null) {
            throw ValidationException::withMessages(['file' => 'Workbook tidak memiliki baris data.']);
        }
    }

    public function readBuffered(string $path, ?ImportBatch $batch = null): array
    {
        $rows = new ImportRowBuffer;
        foreach ($this->readChunks($path) as $chunk) {
            $headers = $chunk['headers'];
            foreach ($chunk['rows'] as $row) {
                $rows[] = $row;
            }
            if ($batch) {
                app(ImportProgressService::class)->reading($batch, $chunk, count($rows), 0, true);
            }
        }
        if ($batch) {
            app(ImportProgressService::class)->finalizing($batch);
        }

        return compact('headers', 'rows');
    }

    public function read(string $path, ?string $sheetName = null): array
    {
        $fail = fn ($message) => throw ValidationException::withMessages(['file' => $message]);
        [$reader, $info] = $this->reader($path);
        $selected = $sheetName === null ? $info[0] : collect($info)->firstWhere('worksheetName', $sheetName);
        if (! $selected) {
            throw ValidationException::withMessages(['sheet_name' => 'Sheet yang dipilih tidak ditemukan pada workbook.']);
        }
        if ($selected['totalRows'] > config('rmc.max_rows') + 1 || $selected['totalColumns'] > config('rmc.max_columns')) {
            $fail('Jumlah baris/kolom melebihi batas. Pisahkan workbook.');
        }
        $reader->setLoadSheetsOnly($selected['worksheetName']);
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

    /** Inspect headers only; unrelated sheet contents are never imported. */
    public function inspectSoSheets(string $path, array $months): array
    {
        [$reader, $info] = $this->reader($path);
        $reader->setReadDataOnly(false);
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row === 1;
            }
        });
        $sheets = [];
        foreach ($info as $index => $item) {
            $errors = [];
            $monthCount = 0;
            if ($item['totalRows'] > config('rmc.max_rows') + 1 || $item['totalColumns'] > config('rmc.max_columns')) {
                $errors[] = 'Jumlah baris/kolom sheet melebihi batas import.';
            } elseif ($item['totalRows'] < 2) {
                $errors[] = 'Sheet tidak memiliki baris data.';
            } else {
                $reader->setLoadSheetsOnly($item['worksheetName']);
                $book = $reader->load($path);
                try {
                    $sheet = $book->getSheet(0);
                    $headers = [];
                    for ($column = 1; $column <= $item['totalColumns']; $column++) {
                        $cell = $sheet->getCell([$column, 1]);
                        if ($cell->isFormula()) {
                            $errors[] = 'Header tidak boleh berupa formula.';
                        }
                        $headers[] = Date::isDateTime($cell) && is_numeric($cell->getValue())
                            ? Date::excelToDateTimeObject($cell->getValue())->format('M-y')
                            : trim((string) $cell->getValue());
                    }
                    $mapped = app(ExcelHeaderMapper::class)->map($headers, 'SO', $months);
                    $errors = array_merge($errors, $mapped['errors']);
                    $monthCount = count(array_filter($mapped['mapping'], fn ($column) => ($column['group'] ?? null) === 'quantity'));
                } finally {
                    $book->disconnectWorksheets();
                }
            }
            $sheets[] = ['name' => $item['worksheetName'], 'index' => $index, 'matches' => ! $errors,
                'month_count' => $monthCount, 'errors' => array_values(array_unique($errors))];
        }
        $matching = array_values(array_filter($sheets, fn ($sheet) => $sheet['matches']));
        $best = $matching ? max(array_column($matching, 'month_count')) : null;
        $recommended = array_values(array_filter($matching, fn ($sheet) => $sheet['month_count'] === $best));

        return ['sheets' => $sheets, 'recommended' => count($recommended) === 1 ? $recommended[0]['name'] : null];
    }

    public function readSo(string $path, array $months, ?string $sheetName = null): array
    {
        $headers = $rows = [];
        foreach ($this->readSoChunks($path, $months, $sheetName) as $chunk) {
            $headers = $chunk['headers'];
            foreach ($chunk['rows'] as $row) {
                $rows[] = $row;
            }
            $metadata = ['sheet_name' => $chunk['sheet_name'], 'sheet_index' => $chunk['sheet_index']];
        }

        return compact('headers', 'rows') + $metadata;
    }

    public function readSoChunks(string $path, array $months, ?string $sheetName = null): \Generator
    {
        $inspection = $this->inspectSoSheets($path, $months);
        $sheetName ??= $inspection['recommended'];
        if ($sheetName === null) {
            $matching = array_filter($inspection['sheets'], fn ($sheet) => $sheet['matches']);
            throw ValidationException::withMessages([$matching ? 'sheet_name' : 'file' => $matching
                ? 'Beberapa sheet sesuai format SO. Pilih satu sheet sebelum preview.'
                : array_merge(['Tidak ada sheet yang sesuai format SO. Header harus berada pada baris 1.'],
                    array_map(fn ($sheet) => $sheet['name'].': '.implode(' ', $sheet['errors']), $inspection['sheets']))]);
        }
        $selected = collect($inspection['sheets'])->firstWhere('name', $sheetName);
        if (! $selected || ! $selected['matches']) {
            throw ValidationException::withMessages(['sheet_name' => $selected
                ? array_merge(['Sheet tidak sesuai format SO: '.$sheetName], $selected['errors'])
                : ['Sheet yang dipilih tidak ditemukan pada workbook.']]);
        }

        foreach ($this->readChunks($path, 500, $sheetName) as $chunk) {
            yield $chunk + ['sheet_name' => $sheetName, 'sheet_index' => $selected['index']];
        }
    }

    /**
     * Keep mapped columns in workbook order and return the mappings with their new indexes.
     */
    public function selectColumns(array $book, array $errors, array ...$mappings): array
    {
        $columns = array_values(array_unique(array_merge(...array_map('array_values', $mappings))));
        sort($columns, SORT_NUMERIC);
        if (! $columns) {
            array_unshift($errors, 'Tidak ada header yang cocok dengan template import. Gunakan template yang sesuai.');
        }
        if ($errors) {
            throw ValidationException::withMessages(['file' => $errors]);
        }

        $indexes = array_flip($columns);
        $ignoredCount = count($book['headers']) - count($columns);
        $project = static fn (array $values) => array_values(array_intersect_key($values, $indexes));
        $rows = $book['rows'] instanceof ImportRowBuffer ? new ImportRowBuffer : [];
        foreach ($book['rows'] as $row) {
            $raw = $project($row['raw']);
            if (! count(array_filter($raw, fn ($value) => $value !== null && $value !== ''))) {
                continue;
            }
            $rows[] = [
                'line' => $row['line'],
                'raw' => $raw,
                'formatted' => $project($row['formatted']),
                'errors' => $project($row['errors_by_column']),
            ];
        }
        if (count($rows) === 0) {
            throw ValidationException::withMessages(['file' => 'Workbook tidak memiliki baris data pada kolom yang sesuai template.']);
        }

        return [
            ['headers' => $project($book['headers']), 'rows' => $rows, 'ignored_column_count' => $ignoredCount],
            ...array_map(fn ($mapping) => array_map(fn ($index) => $indexes[$index], $mapping), $mappings),
        ];
    }

    public function scalar(mixed $value): mixed
    {
        return is_array($value) && array_key_exists('formula', $value) ? $value['cached'] : $value;
    }
}
