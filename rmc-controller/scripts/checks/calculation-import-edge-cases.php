<?php

use App\Models\A3Report;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use App\Services\A3ReportService;
use App\Services\AuditLogService;
use App\Services\BomConversionService;
use App\Services\ImportCalculationFormula;
use App\Services\ImportCalculationService;
use App\Services\MaterialAccumulationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

$ciPage = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => '000-CI-MAT']);
$ciPageXpath = $ciXpath($ciPage);
$ciMonthLabels = ['Dec-2038', 'Jan-2039', 'Feb-2039', 'Mar-2039'];
$ciMonthHeaders = ['PO', 'USE', 'ESTIMASI STOK END', 'LEVEL STOCK', 'LEVEL AKTUAL'];
$expectedCiHeaders = ['PART NO ERP', 'PART NO CUSTOMER', 'PART NAME', 'SPESIFIKASI', 'STATUS', 'SUPPLIER',
    'CATEGORY', 'SNP', 'UNIT', 'HARGA'];
foreach ($ciMonthLabels as $monthLabel) {
    foreach ($ciMonthHeaders as $header) {
        $expectedCiHeaders[] = $header.' '.$monthLabel;
    }
}
$expectedCiHeaders[] = 'JUMLAH FG';
$expectedCiHeaders[] = 'SOURCE';
$ciGroupHeaders = array_map(fn ($node) => trim($node->textContent),
    iterator_to_array($ciPageXpath->query('//*[@data-calculation-import-table]//thead/tr[1]/th[@colspan="5"]')));
$ciDetailHeaders = array_map(fn ($node) => trim($node->textContent),
    iterator_to_array($ciPageXpath->query('//*[@data-calculation-import-table]//thead/tr[2]/th')));
$check($ciPage->getStatusCode() === 200 && $ciGroupHeaders === $ciMonthLabels &&
    $ciDetailHeaders === array_merge(...array_fill(0, 4, $ciMonthHeaders)),
    'Every available month has its own PO, USE, Estimated End Stock and Stock Level group.');
$check($ciPageXpath->query('//*[@data-calculation-import-table]//tbody/tr')->length === 2 &&
    $ciPageXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Calculation Material"]')->length === 1,
    'The monthly page has one shared stock row per ERP/UNIT and one active navigation entry.');
$ciPcsCells = $ciPageXpath->query('//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td');
$check(trim($ciPageXpath->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[16]/strong)')) === '0' &&
    trim($ciPcsCells->item(16)->textContent) === '135' &&
    trim($ciPageXpath->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[18]/strong)')) === '80' &&
    trim($ciPageXpath->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[19]/span)')) === '1.78',
    'The next month displays its calculated plan, rounded demand, carried balance and two-decimal actual stock level.');
$check($ciPageXpath->query('//a[@data-input-stock-level and contains(@href,"/calculation-import/input-level")]')->length === 1 &&
    $ciPageXpath->query('//a[@data-import-opening-stock]')->length === 1 &&
    $ciPageXpath->query('//*[@data-calculation-import-table]//tbody//a[@data-input-opening-stock]')->length === 0,
    'Opening stock and level targets have separate import actions.');
$check($ciPageXpath->query('//details[@data-ci-column-picker]')->length === 1 &&
    $ciPageXpath->query('//input[@data-ci-column-toggle]')->length > 0 &&
    $ciPageXpath->query('//*[@data-calculation-import-table]//thead/tr[1]/th[contains(@class,"ci-material")]')->length === 1,
    'The compact report offers column visibility controls and a fixed ERP identity column.');
$ciLaterPage = $ciXpath($http('GET', '/calculation-import', ['period' => $ciJan->id, 'q' => '000-CI-MAT']));
$check($ciLaterPage->query('//*[@data-calculation-import-table]//thead/tr[1]/th[@colspan="5"]')->length === 3 &&
    trim($ciLaterPage->evaluate('string(//*[@data-calculation-import-table]//thead/tr[1]/th[@colspan="5"][1])')) === 'Jan-2039',
    'Selecting a later start month shows that month through the last available period.');
$check($ciLaterPage->query('//a[@data-input-opening-stock]')->length === 0,
    'Selecting a later month cannot offer a new opening balance for an initialized material.');
foreach (['000009', 'CI 50%', 'CI-SUP-', 'CI BOLT', '0'] as $ciSearch) {
    $searchPage = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => $ciSearch]);
    $check($searchPage->getStatusCode() === 200 && str_contains($searchPage->getContent(), '000-CI-MAT'),
        'Search supports customer part numbers, literal symbols, metadata and zero: '.$ciSearch);
}
$missingCi = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => 'NO-SUCH-CI-MATERIAL']);
$check($missingCi->getStatusCode() === 200 && str_contains($missingCi->getContent(), 'Material tidak ditemukan'),
    'An unmatched material search has an empty state.');

$readCiExport = function ($query, $name) use ($http, $temp, $check) {
    $response = $http('GET', '/calculation-import', [...$query, 'export' => 1]);
    $check($response->getStatusCode() === 200 && str_contains($response->headers->get('Content-Disposition', ''), 'calculation-material'),
        'Calculation Import exports a workbook.');
    ob_start();
    $response->sendContent();
    $path = $temp.'/'.$name.'.xlsx';
    file_put_contents($path, ob_get_clean());

    return IOFactory::load($path);
};
$ciBook = $readCiExport(['period' => $ciDec->id, 'q' => '000-CI-MAT'], 'ci-monthly');
$ciSheet = $ciBook->getActiveSheet();
$check($ciSheet->rangeToArray('A1:AF1')[0] === $expectedCiHeaders && $ciSheet->getHighestColumn() === 'AF' &&
    $ciSheet->getHighestRow() === 3, 'Excel contains four complete monthly groups with explicit month labels and one row per material/UNIT.');
$ciPcsRow = $ciSheet->getCell('I2')->getValue() === 'PCS' ? 2 : 3;
$ciKgRow = $ciPcsRow === 2 ? 3 : 2;
$check($ciSheet->getCell('B'.$ciPcsRow)->getValue() === '000009' &&
    $ciSheet->getCell('B'.$ciPcsRow)->getDataType() === 's', 'Customer part number preserves PART NO OLD leading zeros in Excel.');
$check($ciSheet->getCell('K'.$ciPcsRow)->getValue() == 275 &&
    $ciSheet->getStyle('K'.$ciPcsRow)->getNumberFormat()->getFormatCode() === '#,##0' &&
    $ciSheet->getCell('L'.$ciPcsRow)->getValue() == 110 && $ciSheet->getCell('M'.$ciPcsRow)->getValue() == 215 &&
    $ciSheet->getCell('N'.$ciPcsRow)->getValue() == 1.592592 && $ciSheet->getCell('AE'.$ciPcsRow)->getValue() == 2,
    'Excel contains numeric SNP-rounded plan, forecast, end stock, actual level and distinct FG count.');
$check($ciSheet->getCell('J'.$ciKgRow)->getDataType() === 'n' && $ciSheet->getCell('J'.$ciKgRow)->getValue() == 0 &&
    abs($ciSheet->getCell('J'.$ciPcsRow)->getValue() - 1500.500001) < 0.0000001, 'Excel preserves zero price and BOM price precision.');
$check($ciSheet->getCell('P'.$ciPcsRow)->getValue() == 0 &&
    $ciSheet->getCell('Q'.$ciPcsRow)->getValue() == 135 &&
    $ciSheet->getCell('R'.$ciPcsRow)->getValue() == 80 &&
    $ciSheet->getCell('S'.$ciPcsRow)->getValue() == 1.777777 &&
    $ciSheet->getStyle('P'.$ciPcsRow)->getNumberFormat()->getFormatCode() === '#,##0' &&
    $ciSheet->getStyle('S'.$ciPcsRow)->getNumberFormat()->getFormatCode() === '0.######' &&
    $ciSheet->getCell('V'.$ciKgRow)->getValue() == 20,
    'Excel exports the next month plan, forecast, balance and level with correct formats and independent UNIT totals.');
$check($ciSheet->getCell('AA'.$ciPcsRow)->getValue() == 0 &&
    $ciSheet->getCell('AA'.$ciPcsRow)->getDataType() === 'n' &&
    in_array($ciSheet->getCell('Z'.$ciPcsRow)->getValue(), [null, ''], true) &&
    in_array($ciSheet->getCell('AB'.$ciPcsRow)->getValue(), [null, ''], true) &&
    in_array($ciSheet->getCell('AC'.$ciPcsRow)->getValue(), [null, ''], true),
    'The final forecast stays numeric zero while calculations needing the unknown next forecast stay empty.');
$ciBook->disconnectWorksheets();
$ciBook = $readCiExport(['period' => $ciJan->id, 'q' => '000-CI-MAT'], 'ci-later-start');
$ciSheet = $ciBook->getActiveSheet();
$check($ciSheet->getHighestColumn() === 'AA' && $ciSheet->getCell('K1')->getValue() === 'PO Jan-2039' &&
    $ciSheet->getCell('X1')->getValue() === 'LEVEL STOCK Mar-2039',
    'Excel follows the selected start month and includes the complete remaining monthly groups.');
$ciBook->disconnectWorksheets();

// Real A3 receipts and issues feed a separate live level without changing projections.
$ciClock = CarbonImmutable::getTestNow();
CarbonImmutable::setTestNow(CarbonImmutable::parse('2038-12-15 12:00:00', 'Asia/Jakarta'));
DB::beginTransaction();
try {
    $ciActualService = app(A3ReportService::class);
    $ciActualReport = A3Report::whereDate('month', '2038-12-01')->firstOrFail();
    $ciActualLine = $ciActualReport->lines()->where('material_key', $ciKey)->firstOrFail();
    $ciActualDate = $ciDec->month->copy()->startOfMonth()->nextWeekday()->format('Y-m-d');
    $ciFutureDate = '2038-12-22';
    $check($ciRow($ciDec)['actual_stock'] === null && $ciRow($ciDec)['actual_stock_level'] === null,
        'An unknown A3 beginning stays unknown rather than becoming a projected or zero actual balance.');
    $ciActualService->saveMaterialSettings($ciActualReport, [
        'revision' => $ciActualReport->revision, 'planning_revision' => PlanningState::current()->revision,
        'line_id' => $ciActualLine->id, 'address' => null, 'minimum_stock' => '0',
        'maximum_stock' => null, 'beginning_stock' => '200',
    ]);
    $ciActualWrite = function ($type, $quantity, $date = null) use ($ciActualService, $ciActualReport, $ciActualLine, $ciActualDate) {
        $report = $ciActualReport->fresh();
        $ciActualService->saveDailyValue($report, [
            'revision' => $report->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $ciActualLine->id, 'date' => $date ?? $ciActualDate,
            'type' => $type, 'quantity' => $quantity,
        ]);
    };
    $ciActualWrite('schedule_receipt', '999');
    $check($ciRow($ciDec)['actual_stock'] === '200.000000',
        'A planned receipt does not increase actual available stock.');
    $ciActualWrite('actual_receipt', '20');
    $check($ciRow($ciDec)['actual_stock'] === '220.000000',
        'An actual receipt increases available stock immediately.');
    $ciActualWrite('actual_out', '125.5');
    $actual = $ciRow($ciDec);
    $check($actual['actual_stock'] === '94.000000' && $actual['actual_stock_level'] === '0.696296' &&
        $actual['actual_as_of'] === '2038-12-15',
        'Actual issues round 125.5 to 126 and reduce the live level using the following calendar month USE.');
    $check($actual['plan'] === '275' && $actual['stock_end'] === '215.000000' &&
        $actual['stock_level'] === '1.592592' && $ciRow($ciJan)['opening_stock'] === '215.000000',
        'Actual transactions do not subtract demand twice or overwrite projected PO, end stock, level or carry-over.');
    $check($ciRow($ciDec, $kgCiKey)['actual_stock_level'] === null && $ciRow($ciDec, $kgCiKey)['stock_level'] === '0.000000',
        'Actual stock is isolated by ERP and UNIT even when material codes match.');
    $check($ciActualLine->fresh()->actualStockAt('2038-12-15') === '94.000000' &&
        $ciActualLine->fresh()->load(['report', 'dailyValues'])->actualStockAt('2038-12-15') === '94.000000',
        'The shared A3 balance agrees for lazy and eagerly loaded transactions.');
    $ciActualWrite('actual_out', '10', $ciFutureDate);
    $check($ciRow($ciDec)['actual_stock_level'] === '0.696296',
        'Future-dated issues are excluded from the level available today.');
    $ciActualService->report($ciJan);
    $check($ciRow($ciJan)['actual_stock'] === null && $ciRow($ciJan)['actual_stock_level'] === null,
        'Future monthly reports do not display a balance as if it were already actual.');
    $ciReadState = [A3Report::count(), AuditLog::count(), $ci->revision()];
    $actualPage = $ciXpath($http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => '000-CI-MAT']));
    $check(trim($actualPage->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[15]/span)')) === '0.70' &&
        trim($actualPage->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[14]/span)')) === '1.59' &&
        $actualPage->query('//*[@data-ci-actual-as-of="2038-12-15"]//a[contains(@href,"/a3-report")]')->length === 1,
        'The report displays actual and projected levels in separate columns with an A3 source date.');
    $actualBook = $readCiExport(['period' => $ciDec->id, 'q' => '000-CI-MAT'], 'ci-a3-actual');
    $actualSheet = $actualBook->getActiveSheet();
    $actualPcs = $actualSheet->getCell('I2')->getValue() === 'PCS' ? 2 : 3;
    $check($actualSheet->getCell('O1')->getValue() === 'LEVEL AKTUAL Dec-2038' &&
        $actualSheet->getCell('O'.$actualPcs)->getDataType() === 'n' &&
        $actualSheet->getCell('O'.$actualPcs)->getValue() == 0.696296 &&
        $actualSheet->getCell('N'.$actualPcs)->getValue() == 1.592592,
        'Excel exports the actual 0.70 level separately from the unchanged projected level.');
    $actualBook->disconnectWorksheets();
    $check($ciReadState === [A3Report::count(), AuditLog::count(), $ci->revision()],
        'Calculation pages and exports only read A3 balances without creating reports or rewriting inputs.');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2039-01-15 12:00:00', 'Asia/Jakarta'));
    $check($ciRow($ciDec)['actual_stock'] === '84.000000' && $ciRow($ciDec)['actual_as_of'] === '2038-12-31' &&
        $ciRow($ciJan)['actual_stock'] === '84.000000',
        'A closed month uses its month-end balance and A3 rollover supplies the next month actual beginning.');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2038-12-15 12:00:00', 'Asia/Jakarta'));
    $ciActualWrite('actual_out', '112');
    $check($ciRow($ciDec)['actual_stock'] === '108.000000' && $ciRow($ciDec)['actual_stock_level'] === '0.800000',
        'Correcting an issue replaces the original amount rather than adding a second deduction.');
    $ciActualWrite('actual_out', '0', $ciFutureDate);
    $ciActualWrite('actual_out', '220');
    $check($ciRow($ciDec)['actual_stock'] === '0.000000' && $ciRow($ciDec)['actual_stock_level'] === '0.000000',
        'A genuine zero balance produces a zero actual level instead of falling back to projection.');
    DB::beginTransaction();
    try {
        SalesOrderQuantity::where('planning_period_id', $ciJan->id)->update(['quantity' => 0]);
        $check($ciRow($ciDec)['next_forecast'] === '0.000000' && $ciRow($ciDec)['actual_stock_level'] === null,
            'Zero following-month USE does not cause division by zero or a misleading level.');
    } finally {
        DB::rollBack();
    }
} finally {
    DB::rollBack();
    CarbonImmutable::setTestNow($ciClock);
}

// SOURCE scopes the shared calculation and A3 identities without changing existing IMPORT keys.
DB::beginTransaction();
$ciSourceClock = CarbonImmutable::getTestNow();
CarbonImmutable::setTestNow(CarbonImmutable::parse('2038-12-15 12:00:00', 'Asia/Jakarta'));
try {
    $localKey = $ci->key('000-CI-MAT', 'PCS', 'LOCAL');
    $check($localKey !== $ciKey && $ciKey === hash('sha256', json_encode(['000-CI-MAT', 'PCS'], JSON_THROW_ON_ERROR)),
        'LOCAL receives a separate source identity while existing IMPORT identities remain unchanged.');
    $localRow = fn ($period) => $ci->rows($period, '000-CI-MAT', null, 'LOCAL')->firstWhere('material_key', $localKey);
    $check($localRow($ciDec)['forecast'] === '49950.000000' && $localRow($ciJan)['forecast'] === '59940.000000' &&
        $ciRow($ciDec)['forecast'] === '110.000000',
        'Each SOURCE aggregates its own BOM USE and SO demand for the same ERP and UNIT.');
    $check($ci->rows($ciDec, '000-CI-MAT', null, null)->count() === 3 &&
        $ci->materialOptions('LOCAL')->where('part_no_erp', '000-CI-MAT')->count() === 1 &&
        $ci->materialOptions(null)->where('part_no_erp', '000-CI-MAT')->count() === 3,
        'All-source results and material choices keep IMPORT/LOCAL and UNIT groups separate.');
    $localPage = $ciXpath($http('GET', '/calculation-import', ['period' => $ciDec->id, 'source' => 'LOCAL', 'q' => '000-CI-MAT']));
    $allPage = $ciXpath($http('GET', '/calculation-import', ['period' => $ciDec->id, 'source' => '', 'q' => '000-CI-MAT']));
    $check($localPage->query('//*[@data-calculation-import-table]//tbody/tr')->length === 1 &&
        $localPage->query('//select[@name="source"]/option[@selected and @value="LOCAL"]')->length === 1 &&
        $allPage->query('//*[@data-calculation-import-table]//tbody/tr')->length === 3,
        'The shared page supports LOCAL and all-source filters with distinct material rows.');
    $check($localPage->query('//a[@data-import-opening-stock and contains(@href,"source=LOCAL")]')->length === 1 &&
        $localPage->query('//a[contains(@href,"bom-conversion") and contains(@href,"source=LOCAL")]')->length === 1,
        'Opening input and BOM Conversion links retain the selected SOURCE.');
    $localForm = $ciXpath($http('GET', '/calculation-import/input-level', ['period' => $ciDec->id, 'source' => 'LOCAL']));
    $check($localForm->query('//*[@data-level-import-upload]//input[@name="source" and @value="LOCAL"]')->length === 1 &&
        $localForm->query('//*[@data-level-import-upload]//input[@name="file"]')->length === 1 &&
        $localForm->query('//*[@data-import-level-form]')->length === 0,
        'The LOCAL target form offers Excel import scoped to LOCAL instead of the removed editable table.');
    $localEdit = $ciXpath($http('GET', '/calculation-import/opening-stock', ['period' => $ciDec->id, 'source' => 'LOCAL']));
    $check($localEdit->query('//input[@name="source" and @value="LOCAL"]')->length === 1 &&
        $localEdit->query('//input[@name="file"]')->length === 1,
        'The LOCAL first-month form provides the same stock initialization workflow.');
    $importOpening = $ciRow($ciDec)['input']->opening_stock;
    $write = $ciSubmit($ciPayload(['material_key' => $localKey, 'source' => 'LOCAL',
        'opening_stock' => '100', 'target_level' => '2']));
    $expectedLocal = $formula->calculate('100', '49950', '59940', '2', '25');
    $check($write->getStatusCode() === 302 && str_contains($write->headers->get('Location', ''), 'source=LOCAL') &&
        $localRow($ciDec)['plan'] === $expectedLocal['plan'] && $localRow($ciDec)['stock_end'] === $expectedLocal['stock_end'] &&
        $localRow($ciJan)['opening_stock'] === $expectedLocal['stock_end'] &&
        $ciRow($ciDec)['input']->opening_stock === $importOpening &&
        $localRow($ciDec)['target_level'] === '2.000000' && $ciRow($ciDec)['target_level'] === '1.500000',
        'LOCAL uses the same SNP-rounded calculation and rollover without changing IMPORT stock.');
    $check($ciSubmit($ciPayload(['source' => 'LOCAL', 'target_level' => '1']))->getStatusCode() === 422 &&
        $ciSubmit($ciPayload(['source' => 'IMPORT', 'material_key' => $localKey, 'target_level' => '1']))->getStatusCode() === 422,
        'A key from another SOURCE cannot be saved under the selected source filter.');
    $allWrite = $ciSubmit($ciPayload(['source' => '', 'material_key' => $localKey, 'target_level' => '1.5']));
    $check($allWrite->getStatusCode() === 302 && str_contains($allWrite->headers->get('Location', ''), 'source='),
        'Saving from the all-source view retains the explicit all-source filter.');
    $localBook = $readCiExport(['period' => $ciDec->id, 'source' => 'LOCAL', 'q' => '000-CI-MAT'], 'ci-local-source');
    $check($localBook->getActiveSheet()->getHighestRow() === 2 &&
        $localBook->getActiveSheet()->getCell('AF1')->getValue() === 'SOURCE' &&
        $localBook->getActiveSheet()->getCell('AF2')->getValue() === 'LOCAL',
        'Excel follows the SOURCE filter and explicitly identifies each material source.');
    $localBook->disconnectWorksheets();
    $allBook = $readCiExport(['period' => $ciDec->id, 'source' => '', 'q' => '000-CI-MAT'], 'ci-all-source');
    $check($allBook->getActiveSheet()->getHighestRow() === 4,
        'All-source Excel preserves separate rows for identical ERP and UNIT in LOCAL and IMPORT.');
    $allBook->disconnectWorksheets();

    $a3Service = app(A3ReportService::class);
    $localA3 = $a3Service->report($ciDec, 'LOCAL');
    $importA3 = $a3Service->report($ciDec, 'IMPORT');
    $localLine = $localA3['rows']->firstWhere('line.material_key', $localKey)['line'];
    $importLine = $importA3['rows']->firstWhere('line.material_key', $ciKey)['line'];
    $check($localLine->id !== $importLine->id && $localLine->forecast_usage === '49950.000000' &&
        $importLine->forecast_usage === '110.000000',
        'A3 keeps separate material lines and forecasts for identical ERP and UNIT from different sources.');
    foreach ([[$localLine, 'LOCAL', '100'], [$importLine, 'IMPORT', '200']] as [$line, $lineSource, $beginning]) {
        $report = $line->report->fresh();
        $a3Service->saveMaterialSettings($report, ['revision' => $report->revision,
            'planning_revision' => PlanningState::current()->revision, 'source' => $lineSource,
            'line_id' => $line->id, 'beginning_stock' => $beginning, 'minimum_stock' => '0', 'maximum_stock' => null]);
    }
    $report = $localLine->report->fresh();
    $localOut = $http('POST', '/a3-report/'.$report->id.'/daily-values', [
        'revision' => $report->revision, 'planning_revision' => PlanningState::current()->revision,
        'source' => 'LOCAL', 'line_id' => $localLine->id,
        'date' => $ciDec->month->copy()->startOfMonth()->nextWeekday()->format('Y-m-d'),
        'type' => 'actual_out', 'quantity' => '30',
    ]);
    $check($localOut->getStatusCode() === 302 && str_contains($localOut->headers->get('Location', ''), 'source=LOCAL') &&
        $localRow($ciDec)['actual_stock'] === '70.000000' &&
        $localRow($ciDec)['actual_stock_level'] === bcdiv('70', '59940', 6) &&
        $ciRow($ciDec)['actual_stock'] === '200.000000',
        'A LOCAL issue changes only its actual level and preserves the LOCAL filter on redirect.');
    $localA3Page = $ciXpath($http('GET', '/a3-report', ['period' => $ciDec->id, 'source' => 'LOCAL']));
    $allA3Page = $ciXpath($http('GET', '/a3-report', ['period' => $ciDec->id, 'source' => '']));
    $check($localA3Page->query('//tbody/tr[@data-material-source="LOCAL"]')->length > 0 &&
        $localA3Page->query('//tbody/tr[@data-material-source="IMPORT"]')->length === 0 &&
        $allA3Page->query('//tbody/tr[@data-material-source="LOCAL"]')->length > 0 &&
        $allA3Page->query('//tbody/tr[@data-material-source="IMPORT"]')->length > 0,
        'A3 supports SOURCE-specific and combined displays with a visible source on every material.');
    $nextLocal = $a3Service->report($ciJan, 'LOCAL')['rows']->firstWhere('line.material_key', $localKey)['line'];
    $nextImport = $a3Service->report($ciJan, 'IMPORT')['rows']->firstWhere('line.material_key', $ciKey)['line'];
    $check($nextLocal->beginning_stock === '70.000000' && $nextImport->beginning_stock === '200.000000',
        'Actual stock rollover stays separate for LOCAL and IMPORT.');
    $report = $localLine->report->fresh();
    $check($http('POST', '/a3-report/'.$report->id.'/daily-values', [
        'revision' => $report->revision, 'planning_revision' => PlanningState::current()->revision,
        'source' => 'IMPORT', 'line_id' => $localLine->id,
        'date' => $ciDec->month->copy()->startOfMonth()->nextWeekday()->format('Y-m-d'),
        'type' => 'actual_out', 'quantity' => '10',
    ])->getStatusCode() === 422 && $localRow($ciDec)['actual_stock'] === '70.000000',
        'An A3 transaction cannot target a line belonging to another selected SOURCE.');
    foreach (['/calculation-import', '/a3-report'] as $uri) {
        $check($http('GET', $uri, ['source' => 'INVALID'])->getStatusCode() === 422,
            'Invalid source filters are rejected: '.$uri);
    }
    auth()->guard('web')->setUser($viewer);
    $check($http('GET', '/calculation-import', ['period' => $ciDec->id, 'source' => 'LOCAL'])->getStatusCode() === 200 &&
        $http('GET', '/a3-report', ['period' => $ciDec->id, 'source' => 'LOCAL'])->getStatusCode() === 200 &&
        $ciSubmit($ciPayload(['source' => 'LOCAL', 'material_key' => $localKey, 'target_level' => '1']))->getStatusCode() === 403,
        'LOCAL supports the same viewer and manager permissions as IMPORT.');
} finally {
    DB::rollBack();
    CarbonImmutable::setTestNow($ciSourceClock);
    auth()->guard('web')->setUser($user->fresh());
}
$staleCi = $ciPayload(['opening_stock' => '999', 'target_level' => '9']);
$check($ciSubmit($ciPayload(['target_level' => '2']))->getStatusCode() === 302 &&
    $ciSubmit($staleCi)->getStatusCode() === 422 && $ciRow($ciDec)['input']->opening_stock === '50.000000',
    'A stale stock/target form cannot overwrite a more recent input.');
$ciSubmit($ciPayload(['target_level' => '1.5']));
$staleSourceCi = $ciPayload(['opening_stock' => '999', 'target_level' => '9']);
PlanningState::query()->increment('revision');
$check($ciSubmit($staleSourceCi)->getStatusCode() === 422,
    'A changed SO/BOM planning revision invalidates an already-open calculation form.');
foreach (['-1', '1e2', '1.2,3', '0.0000001', ['bad']] as $badCiNumber) {
    $check($ciSubmit($ciPayload(['opening_stock' => $badCiNumber, 'target_level' => '1.5']))->getStatusCode() === 422,
        'Malformed or negative opening stock is rejected.');
    $check($ciSubmit($ciPayload(['target_level' => $badCiNumber]))->getStatusCode() === 422,
        'Malformed or negative stock target is rejected.');
}
$check($ciSubmit($ciPayload(['material_key' => str_repeat('f', 64), 'target_level' => '1']))->getStatusCode() === 422,
    'An ERP/UNIT outside the active IMPORT master cannot receive manual inputs.');
DB::beginTransaction();
try {
    $ciBom->update(['snp' => 0]);
    $check($ciRow($ciDec)['plan'] === '275',
        'A later SNP change does not rewrite a previously stored plan.');
    $ci->save($ciPayload(['target_level' => '2']));
    $check($ciRow($ciDec)['plan'] === null && str_contains($ciRow($ciDec)['error'], 'SNP'),
        'Recalculating a changed target still requires one valid SNP.');
} finally {
    DB::rollBack();
}
DB::beginTransaction();
try {
    $saveCiBom([...$ciFields, 'supplier_raw' => 'CI-SUP-EXTRA', 'use' => 1, 'price' => '2000']);
    $check($ciRow($ciDec)['fg_count'] === 2 && $ciRow($ciDec)['forecast'] === '160.000000' &&
        count($ciRow($ciDec)['metadata']['price']) === 2,
        'Additional supplier composition changes demand without double-counting distinct FG or hiding prices.');
} finally {
    DB::rollBack();
}
$gapCi = PlanningPeriod::firstOrCreate(['month' => '2039-05-01']);
$check(! $ciRow($gapCi)['opening_auto'] && $ciRow($gapCi)['opening_stock'] === null,
    'Unknown intervening forecasts break carry-over rather than skipping a calendar gap.');
$ciGapProjection = $ci->rows($ciDec, '000-CI-MAT', $gapCi)->firstWhere('material_key', $ciKey);
$check($ciGapProjection['months']['2039-04-01']['forecast'] === null &&
    $ciGapProjection['months']['2039-05-01']['opening_stock'] === null &&
    ! $ciGapProjection['months']['2039-05-01']['opening_auto'],
    'A multi-month projection walks missing calendar months without carrying stock across an unknown balance.');

$check(! $ciRow($gapCi)['opening_editable'] &&
    $ciXpath($http('GET', '/calculation-import/'.$ciKey.'/edit', ['period' => $gapCi->id]))
        ->query('//input[@name="opening_stock"]')->length === 0,
    'A forecast gap does not reopen stock input after the first initialization.');
$ciGapRevision = $ci->revision();
$check($ciSubmit($ciPayload(['period' => $gapCi->id,
    'opening_stock' => '999', 'target_level' => '1.5']))->getStatusCode() === 422 &&
    $ci->revision() === $ciGapRevision,
    'A crafted request cannot insert a second opening balance after a calendar gap.');
DB::beginTransaction();
try {
    ImportCalculationInput::create(['month' => $gapCi->month->format('Y-m-d'),
        'material_key' => $ciKey, 'part_no_erp' => '000-CI-MAT', 'unit' => 'PCS',
        'opening_stock' => '999', 'target_level' => '1.5']);
    $check($ciRow($gapCi)['opening_stock'] === null && ! $ciRow($gapCi)['opening_editable'],
        'Legacy later-month manual values cannot replace the first balance when the carry-over is unknown.');
} finally {
    DB::rollBack();
}
DB::beginTransaction();
try {
    $response = $ciSubmit($ciPayload(['opening_stock' => '60', 'target_level' => '1.5']));
    $check($response->getStatusCode() === 302 && $ciRow($ciDec)['stock_end'] === '225.000000' &&
        $ciRow($ciJan)['opening_stock'] === '225.000000' && $ciRow($ciJan)['stock_end'] === '90.000000',
        'Correcting the first opening stock recalculates the first end stock and the following month automatically.');
} finally {
    DB::rollBack();
}

$ciAudit = app(AuditLogService::class);
$ciRevisionBeforeFailure = $ci->revision();
$app->instance(AuditLogService::class, new class extends AuditLogService
{
    public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
    {
        if ($action === 'calculation.import.input') {
            throw new RuntimeException('Synthetic Calculation Import audit failure');
        }

        return parent::record($action, $entity, $before, $after);
    }
});
try {
    $ciAuditFailed = false;
    try {
        app(ImportCalculationService::class)->save($ciPayload(['opening_stock' => '999', 'target_level' => '9']));
    } catch (RuntimeException $error) {
        $ciAuditFailed = true;
    }
    $check($ciAuditFailed && $ci->revision() === $ciRevisionBeforeFailure && $ciRow($ciDec)['input']->opening_stock === '50.000000',
        'Audit failure atomically rolls back both input data and revision.');
} finally {
    $app->instance(AuditLogService::class, $ciAudit);
}
for ($index = 0; $index < 22; $index++) {
    BomMaster::create(completeBomFixture([...$ciFields, 'import_batch_id' => $ciBom->import_batch_id,
        'part_no_erp' => 'CI-PAD-'.str_pad($index, 3, '0', STR_PAD_LEFT), 'is_current' => true, 'is_active' => true]));
}
$ciFirst = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => 'CI-PAD-']);
$ciLast = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => 'CI-PAD-', 'page' => 3]);
$check($ciXpath($ciFirst)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 10 &&
    $ciXpath($ciLast)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 2 &&
    $ciXpath($ciFirst)->query('//select[@name="per_page"]/option[@value="10" and @selected]')->length === 1,
    'Pagination applies after search and ERP/UNIT grouping.');
$ciPageSize = $http('GET', '/calculation-import', [
    'period' => $ciDec->id, 'q' => 'CI-PAD-', 'per_page' => 25,
]);
$check($ciPageSize->original->getData()['rows']->perPage() === 25 &&
    $ciXpath($ciPageSize)->query('//select[@name="per_page"]/option[@value="25" and @selected]')->length === 1,
    'Calculation Material uses the shared page-size choices.');
$ciBook = $readCiExport(['period' => $ciDec->id, 'q' => 'CI-PAD-', 'page' => 2], 'ci-all-pages');
$check($ciBook->getActiveSheet()->getHighestRow() === 23, 'Export includes all filtered material rows independently of pagination.');
$ciBook->disconnectWorksheets();
$ciHeaderOptions = $ciFirst->original->getData()['columnOptions'][0]['options'];
$check(count($ciHeaderOptions) === 22 && in_array('CI-PAD-021', array_column($ciHeaderOptions, 'value'), true),
    'Calculation header choices include ERP values beyond the first page.');
$ciSelected = $http('GET', '/calculation-import', [
    'period' => $ciDec->id, 'q' => 'CI-PAD-', 'filters' => '{"part_no_erp":["CI-PAD-021"]}',
]);
$ciSelectedData = $ciSelected->original->getData();
$check($ciSelected->getStatusCode() === 200 && $ciSelectedData['rows']->total() === 1 &&
    $ciSelectedData['rows']->first()['part_no_erp'] === 'CI-PAD-021',
    'Calculation ERP header filtering finds a material on a later page.');
$check($ciXpath($ciSelected)->query('//th[@data-column-filter-field="part_no_erp"]')->length === 1 &&
    $ciXpath($ciSelected)->query('//form[@method="GET"]/input[@name="filters"]')->length === 1 &&
    str_contains($ciSelected->getContent(), 'data-column-server') &&
    str_contains($ciSelected->getContent(), 'filters='),
    'Calculation uses the server header filter and retains it in the main form and export link.');
$ciSelection = array_map(fn ($index) => 'CI-PAD-'.str_pad($index, 3, '0', STR_PAD_LEFT), range(1, 21));
$ciPaginated = $http('GET', '/calculation-import', [
    'period' => $ciDec->id, 'q' => 'CI-PAD-', 'source' => 'IMPORT', 'page' => 3, 'per_page' => 10,
    'filters' => json_encode(['part_no_erp' => $ciSelection]),
]);
$ciPaginatedRows = $ciPaginated->original->getData()['rows'];
$check($ciPaginated->getStatusCode() === 200 && $ciPaginatedRows->total() === 21 &&
    $ciPaginatedRows->count() === 1 && str_contains($ciPaginatedRows->previousPageUrl(), 'filters=') &&
    str_contains($ciPaginatedRows->previousPageUrl(), 'source=IMPORT') &&
    str_contains($ciPaginatedRows->previousPageUrl(), 'per_page=10'),
    'Calculation pagination uses filtered totals and preserves ERP, source and search filters.');
$ciBook = $readCiExport([
    'period' => $ciDec->id, 'q' => 'CI-PAD-', 'page' => 2,
    'filters' => json_encode(['part_no_erp' => $ciSelection]),
], 'ci-header-filtered');
$ciSheet = $ciBook->getActiveSheet();
$check($ciSheet->getHighestDataRow() === 22 && $ciSheet->getCell('A2')->getValue() === 'CI-PAD-001' &&
    $ciSheet->getCell('A22')->getValue() === 'CI-PAD-021',
    'Calculation Excel export includes all 21 ERP-filtered rows across pages.');
$ciBook->disconnectWorksheets();
$ciVariants = $http('GET', '/calculation-import', [
    'period' => $ciDec->id, 'source' => '', 'filters' => '{"part_no_erp":["000-CI-MAT"]}',
]);
$ciVariantRows = $ciVariants->original->getData()['rows'];
$check($ciVariants->getStatusCode() === 200 && $ciVariantRows->total() === 3 &&
    $ciVariantRows->pluck('source')->unique()->count() === 2 && $ciVariantRows->pluck('unit')->unique()->count() === 2,
    'Calculation ERP filtering retains every matching UNIT and SOURCE group.');
$ciVariantOptions = $ciVariants->original->getData()['columnOptions'][0]['options'];
$check(count(array_filter($ciVariantOptions, fn ($option) => $option['value'] === '000-CI-MAT')) === 1,
    'Calculation header options deduplicate ERP values shared by multiple units and sources.');
foreach ([[], ['UNKNOWN-CI-ERP']] as $values) {
    $ciEmptyFilter = $http('GET', '/calculation-import', [
        'period' => $ciDec->id, 'filters' => json_encode(['part_no_erp' => $values]),
    ]);
    $check($ciEmptyFilter->getStatusCode() === 200 && $ciEmptyFilter->original->getData()['rows']->total() === 0 &&
        str_contains($ciEmptyFilter->getContent(), 'data-column-reset-all') &&
        $ciXpath($ciEmptyFilter)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 0,
        'Empty Calculation header results keep the table header and reset controls.');
}
foreach (['{"unknown_calculation_column":["SUP"]}', '{"part_no_erp":"bad"}', '{"part_no_erp":{"key":"CI-PAD-021"}}', 'null'] as $invalidFilters) {
    $check($http('GET', '/calculation-import', ['period' => $ciDec->id, 'filters' => $invalidFilters])->getStatusCode() === 422,
        'Calculation rejects invalid header filter columns and structures.');
}
DB::beginTransaction();
try {
    $benchmarkRows = [];
    for ($i = 0; $i < 500; $i++) {
        $benchmarkRows[] = [...$ciFields, 'import_batch_id' => $ciBom->import_batch_id,
            'part_no_erp' => 'PERF-CI-'.str_pad($i, 4, '0', STR_PAD_LEFT), 'is_current' => true, 'is_active' => true];
    }
    foreach (array_chunk($benchmarkRows, 100) as $chunk) {
        BomMaster::insert($chunk);
    }
    $countedFormula = new class extends ImportCalculationFormula
    {
        public int $calls = 0;

        public function calculate(?string $opening, ?string $forecast, ?string $next, ?string $target, ?string $snp): array
        {
            $this->calls++;

            return parent::calculate($opening, $forecast, $next, $target, $snp);
        }
    };
    $app->instance(ImportCalculationService::class, new ImportCalculationService(
        app(MaterialAccumulationService::class), $countedFormula, app(AuditLogService::class),
    ));
    DB::flushQueryLog();
    DB::enableQueryLog();
    $benchmarkPage = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => 'PERF-CI-']);
    $benchmarkQueries = DB::getQueryLog();
    DB::disableQueryLog();
    $months = (int) $ciDec->month->diffInMonths(PlanningPeriod::orderByDesc('month')->first()->month) + 1;
    $check($benchmarkPage->getStatusCode() === 200 && $benchmarkPage->original->getData()['rows']->total() === 500 &&
        $countedFormula->calls === 10 * $months,
        '500-material performance fixture computes projections for only 10 visible rows.');
    $demandReads = array_filter($benchmarkQueries, fn ($entry) => str_contains($entry['query'], '"sales_order_quantities"."quantity"') &&
        str_contains($entry['query'], '"so"."erp_no"'));
    $check(count($demandReads) === 1, 'Calculation reads and sums active SO only once per page.');

    $countedFormula->calls = 0;
    $benchmarkSelected = $http('GET', '/calculation-import', [
        'period' => $ciDec->id, 'q' => 'PERF-CI-',
        'filters' => '{"part_no_erp":["PERF-CI-0499"]}',
    ]);
    $check($benchmarkSelected->getStatusCode() === 200 && $countedFormula->calls === $months &&
        $benchmarkSelected->original->getData()['rows']->first()['part_no_erp'] === 'PERF-CI-0499',
        'Filtering 500 materials computes only the one selected material while retaining global choices.');
    DB::flushQueryLog();
    DB::enableQueryLog();
    $benchmarkConversion = app(BomConversionService::class);
    $converted = iterator_to_array($benchmarkConversion->all(
        $benchmarkConversion->items(PlanningState::current(), [$ciDec->id], 'IMPORT', 'PERF-CI-'),
        PlanningState::current(), [$ciDec->id],
    ), false);
    $demandReads = array_filter(DB::getQueryLog(), fn ($entry) => str_contains($entry['query'], '"sales_order_quantities"."quantity"') && str_contains($entry['query'], '"so"."erp_no"'));
    DB::disableQueryLog();
    $check(count($converted) === 500 && count($demandReads) === 1,
        'Streaming 500 conversion rows across multiple chunks reads active SO quantities only once.');
    echo 'Performance fixture: 500 materials; projections computed for 10 rows per page and 1 row after filtering; SO read once across conversion chunks.'.PHP_EOL;
} finally {
    DB::disableQueryLog();
    DB::flushQueryLog();
    $app->forgetInstance(ImportCalculationService::class);
    DB::rollBack();
}
$ciReset = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => 'CI-PAD-']);
$check($ciReset->original->getData()['rows']->total() === 22,
    'Removing the Calculation header filter restores all matching ERP rows.');
$check(AuditLog::where('action', 'calculation.import.input')->exists(), 'Manual stock and target changes are audited.');
foreach ([$viewer, $staff] as $ciReader) {
    auth()->guard('web')->setUser($ciReader);
    $ciReaderPage = $http('GET', '/calculation-import', ['period' => $ciDec->id]);
    $check($ciReaderPage->getStatusCode() === 200 &&
        $http('GET', '/calculation-import', ['period' => $ciDec->id, 'export' => 1])->getStatusCode() === 200,
        'Import readers can view and export monthly calculations.');
}
auth()->guard('web')->setUser($viewer);
$check($http('GET', '/calculation-import/'.$ciKey.'/edit', ['period' => $ciDec->id])->getStatusCode() === 403 &&
    $ciSubmit($ciPayload(['target_level' => '1']))->getStatusCode() === 403,
    'Viewers cannot edit stock or target levels.');
$check($http('GET', '/calculation-import/input-level')->getStatusCode() === 403 &&
    $ciXpath($http('GET', '/calculation-import', ['period' => $ciDec->id]))->query('//a[@data-input-stock-level or @data-input-opening-stock]')->length === 0,
    'Viewers cannot open the central level input form and do not see stock or target input buttons.');
foreach ([$denied, $inactive] as $ciBlocked) {
    auth()->guard('web')->setUser($ciBlocked);
    $check($http('GET', '/calculation-import')->getStatusCode() === 403 &&
        $http('GET', '/calculation-import', ['export' => 1])->getStatusCode() === 403, 'Inactive or unauthorized users cannot read or export calculations.');
}
auth()->guard('web')->forgetUser();
$check($http('GET', '/calculation-import')->getStatusCode() === 401, 'Guests cannot access Calculation Import.');
auth()->guard('web')->setUser($user->fresh());
foreach ([['period' => 999999], ['page' => 0], ['export' => 'bad'], ['q' => str_repeat('A', 256)]] as $ciInvalidQuery) {
    $check($http('GET', '/calculation-import', $ciInvalidQuery)->getStatusCode() === 422, 'Invalid period, page, export and search parameters are rejected.');
}
