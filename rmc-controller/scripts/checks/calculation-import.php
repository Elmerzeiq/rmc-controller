<?php

use App\Models\SalesOrderRow;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ImportCalculationService;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Included by check-bom-master.php: synthetic data in its in-memory database only.
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $importCalc = app(ImportCalculationService::class);
    $importXpath = function ($response) {
        $dom = new DOMDocument;
        @$dom->loadHTML($response->getContent());

        return new DOMXPath($dom);
    };
    $expectedImportHeaders = ['PART NO ERP', 'PART NO OLD', 'PART NAME', 'SPEK MATERIAL', 'STATUS', 'SUPPLIER', 'CATEGORY', 'SNP', 'UNIT', 'HARGA'];
    $emptyImport = $http('GET', '/calculation-import');
    $emptyXpath = $importXpath($emptyImport);
    $check($emptyImport->getStatusCode() === 200 && str_contains($emptyImport->getContent(), 'Belum ada material IMPORT'), 'Calculation Import must render before any import material exists.');
    $check(array_slice(array_map(fn ($node) => trim($node->textContent), iterator_to_array($emptyXpath->query('//*[@data-calculation-import-table]//thead//th'))), 0, 10) === $expectedImportHeaders, 'Empty Calculation Import shows the requested ten headers in order.');
    $check($emptyXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Calculation Import"]')->length === 1, 'Calculation Import has exactly one active sidebar entry.');
    $importFields = [
        'part_no_fg_erp' => 'SYNTH-CALC-FG-A', 'part_no_erp' => '000123', 'part_no_old' => '000009',
        'source' => 'IMPORT', 'part_name' => 'SYNTH-CALC Imported bolt', 'specification' => "Steel 50% blend\nM10",
        'status' => 'MASS', 'supplier_raw' => 'CALC-SUPPLIER-A', 'category' => 'calc bolt', 'snp' => '25',
        'unit' => 'PCS', 'price' => '1500.500001', 'use' => '2',
    ];
    $saveImportBom = fn ($values) => app(BomManagementService::class)->save($values, app(BomMasterService::class)->revision());
    $importBom = $saveImportBom($importFields);
    $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-B']);
    $check($importCalc->rows()->count() === 1, 'Reusing identical import material across FG does not duplicate the displayed row.');
    $check(SalesOrderRow::where('erp_no', $importFields['part_no_fg_erp'])->count() === 0 && $importCalc->rows()->first()->part_no_erp === '000123', 'Import material is available without an SO or a selected month.');
    $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-C', 'price' => '0']);
    $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-D', 'unit' => 'KG']);
    $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-E', 'supplier_raw' => 'CALC-SUPPLIER-B']);
    $check($importCalc->rows()->count() === 4, 'Different suppliers, units and prices remain separate.');
    $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-LOCAL', 'part_no_erp' => 'CALC-LOCAL-ONLY', 'source' => 'LOCAL']);
    $inactiveImport = $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-INACTIVE', 'part_no_erp' => 'CALC-INACTIVE']);
    app(BomManagementService::class)->deactivate($inactiveImport, app(BomMasterService::class)->revision());
    $historyImport = $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-HISTORY', 'part_no_erp' => 'CALC-HISTORY', 'price' => '2']);
    $saveImportBom([...$importFields, 'bom_id' => $historyImport->id, 'part_no_fg_erp' => 'SYNTH-CALC-FG-HISTORY', 'part_no_erp' => 'CALC-HISTORY', 'price' => '3']);
    $check($importCalc->rows()->count() === 5 && $importCalc->rows('CALC-LOCAL-ONLY')->isEmpty() && $importCalc->rows('CALC-INACTIVE')->isEmpty(), 'LOCAL and inactive BOM rows are excluded.');
    $check($importCalc->rows('CALC-HISTORY')->count() === 1 && $importCalc->rows('CALC-HISTORY')->first()->price === '3.000000', 'Only the latest active BOM version is shown.');
    $check($importCalc->rows('000009')->count() === 5 && $importCalc->rows('CALC-SUPPLIER-B')->count() === 1, 'Search matches old part numbers and suppliers.');
    $check($importCalc->rows('%')->count() === 5 && $importCalc->rows('_')->isEmpty(), 'Search treats percent and underscore as literal text.');
    $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-FG-BLANK', 'part_no_erp' => 'CALC-BLANK', 'part_no_old' => null,
        'part_name' => null, 'specification' => null, 'status' => null, 'supplier_raw' => null, 'category' => null, 'snp' => null, 'unit' => null, 'price' => null]);
    $populatedImport = $http('GET', '/calculation-import', ['q' => '000123']);
    $populatedXpath = $importXpath($populatedImport);
    $check($populatedImport->getStatusCode() === 200 && $populatedXpath->query('//*[@data-calculation-import-table]//tbody/tr')->length === 2, 'Calculation Import renders one shared stock row per material and UNIT.');
    $check(array_slice(array_map(fn ($node) => trim($node->textContent), iterator_to_array($populatedXpath->query('//*[@data-calculation-import-table]//thead//th'))), 0, 10) === $expectedImportHeaders, 'Populated table keeps exactly the requested header order.');
    $check(trim($populatedXpath->query('//*[@data-calculation-import-table]//tbody/tr[1]/td[8]')->item(0)->textContent) === '25', 'SNP displays as an integer.');
    $check(str_contains($populatedImport->getContent(), '1.500,500001') && str_contains($populatedImport->getContent(), '0,00') && str_contains($populatedImport->getContent(), 'CALC BOLT'), 'Price precision, zero prices and uppercase category are preserved.');
    $blankImport = $http('GET', '/calculation-import', ['q' => 'CALC-BLANK']);
    $check($blankImport->getStatusCode() === 200 && $importXpath($blankImport)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 1, 'Material with optional attributes blank still renders.');
    $missingImport = $http('GET', '/calculation-import', ['q' => 'NO-SUCH-CALCULATION-MATERIAL']);
    $check($missingImport->getStatusCode() === 200 && str_contains($missingImport->getContent(), 'Material tidak ditemukan'), 'A search with no matches has a clear empty state.');
    for ($index = 0; $index < 22; $index++) {
        $saveImportBom([...$importFields, 'part_no_fg_erp' => 'SYNTH-CALC-PADDING-FG', 'part_no_erp' => 'SYNTH-CALC-PAD-'.str_pad($index, 3, '0', STR_PAD_LEFT)]);
    }
    $importFirstPage = $http('GET', '/calculation-import', ['q' => 'SYNTH-CALC-PAD']);
    $importLastPage = $http('GET', '/calculation-import', ['q' => 'SYNTH-CALC-PAD', 'page' => 2]);
    $check($importXpath($importFirstPage)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 20 &&
        $importXpath($importLastPage)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 2, 'Pagination applies after material deduplication and search.');
    $readImportExport = function ($query, $filename) use ($http, $temp, $check) {
        $response = $http('GET', '/calculation-import', [...$query, 'export' => 1]);
        $check($response->getStatusCode() === 200 && str_contains($response->headers->get('Content-Disposition', ''), 'calculation-import'), 'Calculation Import exports a valid download.');
        ob_start();
        $response->sendContent();
        $path = $temp.'/'.$filename.'.xlsx';
        file_put_contents($path, ob_get_clean());

        return IOFactory::load($path);
    };
    $importBook = $readImportExport(['q' => '000123'], 'calculation-import-material');
    $importSheet = $importBook->getActiveSheet();
    $check($importSheet->rangeToArray('A1:J1')[0] === $expectedImportHeaders && $importSheet->getHighestRow() === 3, 'Export uses all ten headers and matching distinct rows.');
    $check($importSheet->getCell('A2')->getValue() === '000123' && $importSheet->getCell('B2')->getValue() === '000009' &&
        $importSheet->getCell('A2')->getDataType() === 's', 'Export preserves leading zeros in part identifiers.');
    $check($importSheet->getCell('H2')->getDataType() === 'n' && $importSheet->getStyle('H2')->getNumberFormat()->getFormatCode() === '#,##0', 'Export SNP is numeric with integer formatting.');
    $zeroPriceExported = false;
    $precisePriceExported = false;
    for ($exportRow = 2; $exportRow <= $importSheet->getHighestRow(); $exportRow++) {
        $priceCell = $importSheet->getCell('J'.$exportRow);
        if ($priceCell->getDataType() === 'n' && (float) $priceCell->getValue() === 0.0 &&
            $importSheet->getStyle('J'.$exportRow)->getNumberFormat()->getFormatCode() === '#,##0.00####') {
            $zeroPriceExported = true;
        }
        $zeroPriceExported = $zeroPriceExported || (is_string($priceCell->getValue()) && str_contains($priceCell->getValue(), '0.000000 / 1500.500001'));
        $precisePriceExported = $precisePriceExported || abs((float) $priceCell->getValue() - 1500.500001) < 0.0000001;
    }
    $check($zeroPriceExported, 'Export preserves all differing prices without choosing one arbitrarily.');
    $check($precisePriceExported, 'Export preserves price precision beyond two decimal places.');
    $importBook->disconnectWorksheets();
    $importPageBook = $readImportExport(['q' => 'SYNTH-CALC-PAD', 'page' => 2], 'calculation-import-all-pages');
    $check($importPageBook->getActiveSheet()->getHighestRow() === 23, 'Export includes every filtered row, independent of pagination.');
    $importPageBook->disconnectWorksheets();
    $check($importCalc->rows('0')->isNotEmpty() && $importCalc->rows('0')->count() < $importCalc->rows()->count(), 'The search term zero is applied normally.');
    foreach ([$viewer, $staff] as $importReader) {
        auth()->guard('web')->setUser($importReader);
        $check($http('GET', '/calculation-import')->getStatusCode() === 200 &&
            $http('GET', '/calculation-import', ['export' => 1])->getStatusCode() === 200, 'Import viewers retain access to the page and export.');
    }
    foreach ([$denied, $inactive] as $importDenied) {
        auth()->guard('web')->setUser($importDenied);
        $check($http('GET', '/calculation-import')->getStatusCode() === 403 &&
            $http('GET', '/calculation-import', ['export' => 1])->getStatusCode() === 403, 'Unauthorized or inactive users cannot read or export import calculation data.');
    }
    auth()->guard('web')->forgetUser();
    $check($http('GET', '/calculation-import')->getStatusCode() === 401, 'Guests cannot access Calculation Import.');
    auth()->guard('web')->setUser($user->fresh());
    foreach ([['page' => 0], ['export' => 'bad'], ['q' => str_repeat('A', 256)]] as $badImportQuery) {
        $check($http('GET', '/calculation-import', $badImportQuery)->getStatusCode() === 422, 'Calculation Import validates filter and export input.');
    }
} finally {
    DB::rollBack();
    auth()->guard('web')->setUser($user->fresh());
}
