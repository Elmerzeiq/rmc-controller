<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class ExcelHeaderMapper
{
    public const SO = [
        'Customer Code' => 'customer_code',
        'Customer Name' => 'customer_name',
        'Destination' => 'destination',
        'Model Name' => 'model_name',
        'Model Code' => 'model_code',
        'PART NO.' => 'part_no',
        'Erp No' => 'erp_no',
    ];

    public const BOM = [
        'Div' => 'div',
        'CUSTOMER' => 'customer',
        'MODEL NAME' => 'model_name',
        'MODEL CODE' => 'model_code',
        'PART NO FG' => 'part_no_fg',
        'PART NO FG ERP' => 'part_no_fg_erp',
        'VALIDASI SO' => 'validasi_so',
        'SOURCE' => 'source',
        'SUPPLIER' => 'supplier_raw',
        'STATUS' => 'status',
        'CATEGORY' => 'category',
        'PART NO ERP' => 'part_no_erp',
        'PART NAME' => 'part_name',
        'SPESIFIKASI' => 'specification',
        'UKURAN MATERIAL' => 'ukuran_material',
        'HARGA' => 'price',
        'PART NO OLD' => 'part_no_old',
        'SNP' => 'snp',
        'USE' => 'use',
        'RASIO NG' => 'rasio_ng',
        'UNIT' => 'unit',
    ];

    public static function bomInputFields(): array
    {
        return array_filter(self::BOM, fn ($field) => $field !== 'validasi_so');
    }

    public static function bomNumericColumns(): array
    {
        return array_keys(array_filter(
            array_values(self::BOM),
            fn ($field) => in_array($field, ['snp', 'use', 'rasio_ng', 'ukuran_material', 'price'], true),
        ));
    }

    public function normalize(string $header): string
    {
        return mb_strtoupper(preg_replace('/\\s+/u', ' ', trim(str_replace("\xC2\xA0", ' ', $header))));
    }

    public function month(string $header): ?string
    {
        $text = trim($header);
        if (preg_match('/^(\\d{4})[-\\/](\\d{1,2})(?:[-\\/]01)?$/', $text, $m)) {
            return checkdate((int) $m[2], 1, (int) $m[1]) ? sprintf('%04d-%02d-01', $m[1], $m[2]) : null;
        }
        $months = [
            'jan' => 1,
            'january' => 1,
            'januari' => 1,
            'feb' => 2,
            'february' => 2,
            'februari' => 2,
            'mar' => 3,
            'march' => 3,
            'maret' => 3,
            'apr' => 4,
            'april' => 4,
            'may' => 5,
            'mei' => 5,
            'jun' => 6,
            'june' => 6,
            'juni' => 6,
            'jul' => 7,
            'july' => 7,
            'juli' => 7,
            'aug' => 8,
            'august' => 8,
            'agu' => 8,
            'agustus' => 8,
            'sep' => 9,
            'sept' => 9,
            'september' => 9,
            'oct' => 10,
            'october' => 10,
            'okt' => 10,
            'oktober' => 10,
            'nov' => 11,
            'november' => 11,
            'dec' => 12,
            'december' => 12,
            'des' => 12,
            'desember' => 12,
        ];
        if (! preg_match('/^([a-z]+)[\\s\\-\\/]+(\\d{2}|\\d{4})$/i', $text, $m)) {
            return null;
        }
        $month = $months[strtolower($m[1])] ?? null;
        $year = (int) $m[2];
        if (strlen($m[2]) === 2) {
            $year += 2000;
        }

        return $month && checkdate($month, 1, $year) ? sprintf('%04d-%02d-01', $year, $month) : null;
    }

    public function fixedColumns(array $headers, array $expected, array $required): array
    {
        $mapping = $errors = [];
        foreach ($headers as $index => $header) {
            $field = $expected[$this->normalize($header)] ?? null;
            if ($field === null) {
                continue;
            }
            if (isset($mapping[$field])) {
                $errors[] = "Header duplikat: $header.";
            } else {
                $mapping[$field] = $index;
            }
        }
        foreach ($expected as $header => $field) {
            if (in_array($field, $required, true) && ! isset($mapping[$field])) {
                $errors[] = "Header wajib tidak ditemukan: $header.";
            }
        }

        return [$mapping, $errors];
    }

    public function map(array $headers, string $type, array $selected): array
    {
        $fixed = $type === 'BOM' ? self::bomInputFields() : self::SO;
        $byName = [];
        foreach ($fixed as $label => $field) {
            $byName[$this->normalize($label)] = $field;
        }
        $mapping = $found = $months = $errors = [];
        foreach ($headers as $index => $original) {
            $header = $this->normalize((string) $original);
            if (isset($byName[$header])) {
                $field = $byName[$header];
                if (isset($found[$field])) {
                    $errors[] = "Header sumber duplikat: $original (kolom ".($index + 1).').';
                }
                $found[$field] = true;
                $mapping[$index] = ['header' => $original, 'field' => $field];

                continue;
            }
            if ($type !== 'SO') {
                continue;
            }
            $forecast = preg_match('/^FORECAST (.+)$/', $header, $match);
            $month = $this->month($forecast ? $match[1] : $header);
            if ($month === null || ! in_array($month, $selected, true)) {
                continue;
            }

            $group = $forecast ? 'forecast' : 'quantity';
            if (isset($months[$group][$month])) {
                $errors[] = "Bulan duplikat pada kelompok $group: $original.";
            }
            $months[$group][$month] = $original;
            $mapping[$index] = ['header' => $original, 'month' => $month, 'group' => $group];
        }
        foreach ($fixed as $label => $field) {
            if ($type === 'BOM' && $field === 'price') {
                continue;
            }
            if (! isset($found[$field])) {
                $errors[] = "Header wajib tidak ditemukan: $label.";
            }
        }

        return compact('mapping', 'errors');
    }
}
