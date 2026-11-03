<?php

use App\Services\ExcelHeaderMapper;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Creates explicitly labelled, non-operational workbooks only; never writes database data.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';

$target = dirname(__DIR__).'/docs/samples';
if (! is_dir($target)) {
    mkdir($target, 0775, true);
}
$months = ['Nov-28', 'Dec-28', 'Jan-29', 'Feb-29'];
$write = function (string $filename, array $headers, array $rows) use ($target) {
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('DUMMY - pemeriksaan');
    foreach ([$headers, ...$rows] as $r => $row) {
        foreach ($row as $c => $value) {
            $sheet->setCellValueExplicit(
                [$c + 1, $r + 1],
                $value ?? '',
                is_int($value) || is_float($value) ? DataType::TYPE_NUMERIC : DataType::TYPE_STRING,
            );
        }
    }
    $sheet->getStyle('1:1')->getFont()->setBold(true);
    $sheet->freezePane('A2');
    (new Xlsx($book))->save($target.'/'.$filename);
    $book->disconnectWorksheets();
};
$soHeaders = [...array_keys(ExcelHeaderMapper::SO), ...$months, 'CATATAN DUMMY'];
$so = [
    [
        'DUMMY_C',
        'DUMMY CUSTOMER',
        'DUMMY DEST A',
        'DUMMY MODEL',
        'DUMMY_M',
        'DUMMY_PART_A',
        'DUMMY_FG_A',
        100,
        120,
        140,
        160,
        'DATA DUMMY — bukan data perusahaan',
    ],
    [
        'DUMMY_C',
        'DUMMY CUSTOMER',
        'DUMMY DEST B',
        'DUMMY MODEL',
        'DUMMY_M',
        'DUMMY_PART_A',
        'DUMMY_FG_A',
        20,
        30,
        40,
        50,
        'DATA DUMMY — destination berbeda, FG sama',
    ],
    [
        'DUMMY_C',
        'DUMMY CUSTOMER',
        'DUMMY DEST B',
        'DUMMY MODEL B',
        'DUMMY_MB',
        'DUMMY_PART_B',
        'DUMMY_FG_B',
        50,
        60,
        70,
        80,
        'DATA DUMMY — bukan data perusahaan',
    ],
];
$write('DUMMY_SO_Nov2028-Feb2029.xlsx', $soHeaders, $so);
$bomHeaders = [
    ...array_keys(ExcelHeaderMapper::BOM),
    ...array_map(fn ($m) => 'FORECAST '.$m, $months),
    ...$months,
    'CATATAN DUMMY',
];
$bom = [
    [
        'DUMMY',
        'DUMMY CUSTOMER',
        'DUMMY MODEL',
        'DUMMY_M',
        'DUMMY_PART_A',
        'DUMMY_FG_A',
        'DUMMY RAW',
        ' local ',
        'DUMMY SUPPLIER LOCAL',
        'DUMMY STATUS',
        'DUMMY CATEGORY',
        'DUMMY_MAT_L',
        'DUMMY_OLD_L',
        10,
        2,
        0.25,
        'PCS',
        120,
        150,
        180,
        210,
        240,
        300,
        360,
        420,
        'DATA DUMMY — NG tidak dikalikan',
    ],
    [
        'DUMMY',
        'DUMMY CUSTOMER',
        'DUMMY MODEL B',
        'DUMMY_MB',
        'DUMMY_PART_B',
        'DUMMY_FG_B',
        'DUMMY RAW',
        'LOCAL',
        'DUMMY SUPPLIER LOCAL',
        'DUMMY STATUS',
        'DUMMY CATEGORY',
        'DUMMY_MAT_L',
        'DUMMY_OLD_L',
        10,
        3,
        0.25,
        'PCS',
        50,
        60,
        70,
        80,
        150,
        180,
        210,
        240,
        'DATA DUMMY — agregasi material yang sama',
    ],
    [
        'DUMMY',
        'DUMMY CUSTOMER',
        'DUMMY MODEL',
        'DUMMY_M',
        'DUMMY_PART_A',
        'DUMMY_FG_A',
        'DUMMY RAW',
        'IMPORT',
        'DUMMY SUPPLIER IMPORT',
        'DUMMY STATUS',
        'DUMMY CATEGORY',
        'DUMMY_MAT_I',
        'DUMMY_OLD_I',
        10,
        0.5,
        0.25,
        'PCS',
        120,
        150,
        180,
        210,
        60,
        75,
        90,
        105,
        'DATA DUMMY — SOURCE terpisah',
    ],
];
$write('DUMMY_BOM_Nov2028-Feb2029.xlsx', $bomHeaders, $bom);
$invalid = $bom;
$invalid[1][7] = 'INVALID SOURCE DUMMY';
$write('DUMMY_BOM_INVALID_SOURCE.xlsx', $bomHeaders, $invalid);
$januaryColumn = count(ExcelHeaderMapper::SO) + 2;
$missingHeaders = $soHeaders;
$missing = $so;
array_splice($missingHeaders, $januaryColumn, 1);
foreach ($missing as &$r) {
    array_splice($r, $januaryColumn, 1);
}
unset($r);
$write('DUMMY_SO_MISSING_Jan2029.xlsx', $missingHeaders, $missing);
$revised = $so;
$revised[0][$januaryColumn] = 200;
$revised[1][$januaryColumn] = 40;
$revised[2][$januaryColumn] = 80;
$write('DUMMY_SO_REVISI_Jan2029.xlsx', $soHeaders, $revised);
echo "5 workbook DUMMY SO/BOM dibuat di docs/samples. Tidak ada data yang dimasukkan ke database.\n";
