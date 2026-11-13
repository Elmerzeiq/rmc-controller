<?php

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Services\AuditLogService;
use App\Services\ImportCalculationService;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

$ciPage = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => '000-CI-MAT']);
$ciPageXpath = $ciXpath($ciPage);
$ciMonthLabels = ['Dec-2038', 'Jan-2039', 'Feb-2039', 'Mar-2039'];
$ciMonthHeaders = ['PLAN', 'FORECAST', 'ESTIMASI STOK END', 'LEVEL STOCK'];
$expectedCiHeaders = ['PART NO ERP', 'PART NO CUSTOMER', 'PART NAME', 'SPESIFIKASI', 'STATUS', 'SUPPLIER',
    'CATEGORY', 'SNP', 'UNIT', 'HARGA'];
foreach ($ciMonthLabels as $monthLabel) {
    foreach ($ciMonthHeaders as $header) {
        $expectedCiHeaders[] = $header.' '.$monthLabel;
    }
}
$expectedCiHeaders[] = 'JUMLAH FG';
$ciGroupHeaders = array_map(fn ($node) => trim($node->textContent),
    iterator_to_array($ciPageXpath->query('//*[@data-calculation-import-table]//thead/tr[1]/th[@colspan="4"]')));
$ciDetailHeaders = array_map(fn ($node) => trim($node->textContent),
    iterator_to_array($ciPageXpath->query('//*[@data-calculation-import-table]//thead/tr[2]/th')));
$check($ciPage->getStatusCode() === 200 && $ciGroupHeaders === $ciMonthLabels &&
    $ciDetailHeaders === array_merge(...array_fill(0, 4, $ciMonthHeaders)),
    'Every available month has its own Plan, Forecast, Estimated End Stock and Stock Level group.');
$check($ciPageXpath->query('//*[@data-calculation-import-table]//tbody/tr')->length === 2 &&
    $ciPageXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Calculation Import"]')->length === 1,
    'The monthly page has one shared stock row per ERP/UNIT and one active navigation entry.');
$ciPcsCells = $ciPageXpath->query('//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td');
$check(trim($ciPageXpath->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[15]/strong)')) === '0' &&
    trim($ciPcsCells->item(15)->textContent) === '135' &&
    trim($ciPageXpath->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[17]/strong)')) === '80' &&
    trim($ciPageXpath->evaluate('string(//*[@data-calculation-import-table]//tbody/tr[td[9][normalize-space(.)="PCS"]]/td[18]/span)')) === '1,78',
    'The next month displays its calculated plan, rounded demand, carried balance and two-decimal actual stock level.');
$check($ciPageXpath->query('//a[@data-input-stock-level and contains(@href,"/calculation-import/input-level")]')->length === 1 &&
    $ciPageXpath->query('//*[@data-calculation-import-table]//tbody/tr/td[13]//a[@data-input-opening-stock]')->length === 2 &&
    $ciPageXpath->query('//*[@data-calculation-import-table]//tbody//a[@data-input-opening-stock]')->length === 2,
    'Opening stock can be edited once per material in the first month, alongside the shared level input action.');
$check($ciPageXpath->query('//button[@data-ci-details-toggle and @aria-pressed="false"]')->length === 1 &&
    $ciPageXpath->query('//*[@data-calculation-import-table]//thead/tr[1]/th[contains(@class,"ci-material")]')->length === 1,
    'The compact report offers optional material detail and a fixed ERP identity column.');
$ciLaterPage = $ciXpath($http('GET', '/calculation-import', ['period' => $ciJan->id, 'q' => '000-CI-MAT']));
$check($ciLaterPage->query('//*[@data-calculation-import-table]//thead/tr[1]/th[@colspan="4"]')->length === 3 &&
    trim($ciLaterPage->evaluate('string(//*[@data-calculation-import-table]//thead/tr[1]/th[@colspan="4"][1])')) === 'Jan-2039',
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
    $check($response->getStatusCode() === 200 && str_contains($response->headers->get('Content-Disposition', ''), 'calculation-import'),
        'Calculation Import exports a workbook.');
    ob_start();
    $response->sendContent();
    $path = $temp.'/'.$name.'.xlsx';
    file_put_contents($path, ob_get_clean());

    return IOFactory::load($path);
};
$ciBook = $readCiExport(['period' => $ciDec->id, 'q' => '000-CI-MAT'], 'ci-monthly');
$ciSheet = $ciBook->getActiveSheet();
$check($ciSheet->rangeToArray('A1:AA1')[0] === $expectedCiHeaders && $ciSheet->getHighestColumn() === 'AA' &&
    $ciSheet->getHighestRow() === 3, 'Excel contains four complete monthly groups with explicit month labels and one row per material/UNIT.');
$ciPcsRow = $ciSheet->getCell('I2')->getValue() === 'PCS' ? 2 : 3;
$ciKgRow = $ciPcsRow === 2 ? 3 : 2;
$check($ciSheet->getCell('B'.$ciPcsRow)->getValue() === '000009' &&
    $ciSheet->getCell('B'.$ciPcsRow)->getDataType() === 's', 'Customer part number preserves PART NO OLD leading zeros in Excel.');
$check($ciSheet->getCell('K'.$ciPcsRow)->getValue() == 275 &&
    $ciSheet->getStyle('K'.$ciPcsRow)->getNumberFormat()->getFormatCode() === '#,##0' &&
    $ciSheet->getCell('L'.$ciPcsRow)->getValue() == 110 && $ciSheet->getCell('M'.$ciPcsRow)->getValue() == 215 &&
    $ciSheet->getCell('N'.$ciPcsRow)->getValue() == 1.592592 && $ciSheet->getCell('AA'.$ciPcsRow)->getValue() == 2,
    'Excel contains numeric SNP-rounded plan, forecast, end stock, actual level and distinct FG count.');
$check($ciSheet->getCell('J'.$ciKgRow)->getDataType() === 'n' && $ciSheet->getCell('J'.$ciKgRow)->getValue() == 0 &&
    abs($ciSheet->getCell('J'.$ciPcsRow)->getValue() - 1500.500001) < 0.0000001, 'Excel preserves zero price and BOM price precision.');
$check($ciSheet->getCell('O'.$ciPcsRow)->getValue() == 0 &&
    $ciSheet->getCell('P'.$ciPcsRow)->getValue() == 135 &&
    $ciSheet->getCell('Q'.$ciPcsRow)->getValue() == 80 &&
    $ciSheet->getCell('R'.$ciPcsRow)->getValue() == 1.777777 &&
    $ciSheet->getStyle('O'.$ciPcsRow)->getNumberFormat()->getFormatCode() === '#,##0' &&
    $ciSheet->getStyle('R'.$ciPcsRow)->getNumberFormat()->getFormatCode() === '0.######' &&
    $ciSheet->getCell('T'.$ciKgRow)->getValue() == 20,
    'Excel exports the next month plan, forecast, balance and level with correct formats and independent UNIT totals.');
$check($ciSheet->getCell('X'.$ciPcsRow)->getValue() == 0 &&
    $ciSheet->getCell('X'.$ciPcsRow)->getDataType() === 'n' &&
    in_array($ciSheet->getCell('W'.$ciPcsRow)->getValue(), [null, ''], true) &&
    in_array($ciSheet->getCell('Y'.$ciPcsRow)->getValue(), [null, ''], true) &&
    in_array($ciSheet->getCell('Z'.$ciPcsRow)->getValue(), [null, ''], true),
    'The final forecast stays numeric zero while calculations needing the unknown next forecast stay empty.');
$ciBook->disconnectWorksheets();
$ciBook = $readCiExport(['period' => $ciJan->id, 'q' => '000-CI-MAT'], 'ci-later-start');
$ciSheet = $ciBook->getActiveSheet();
$check($ciSheet->getHighestColumn() === 'W' && $ciSheet->getCell('K1')->getValue() === 'PLAN Jan-2039' &&
    $ciSheet->getCell('V1')->getValue() === 'LEVEL STOCK Mar-2039',
    'Excel follows the selected start month and includes the complete remaining monthly groups.');
$ciBook->disconnectWorksheets();

$staleCi = $ciPayload(['opening_stock' => '999', 'target_level' => '9']);
$check($http('POST', '/calculation-import', $ciPayload(['target_level' => '2']))->getStatusCode() === 302 &&
    $http('POST', '/calculation-import', $staleCi)->getStatusCode() === 422 && $ciRow($ciDec)['input']->opening_stock === '50.000000',
    'A stale stock/target form cannot overwrite a more recent input.');
$http('POST', '/calculation-import', $ciPayload(['target_level' => '1.5']));
$staleSourceCi = $ciPayload(['opening_stock' => '999', 'target_level' => '9']);
PlanningState::query()->increment('revision');
$check($http('POST', '/calculation-import', $staleSourceCi)->getStatusCode() === 422,
    'A changed SO/BOM planning revision invalidates an already-open calculation form.');
foreach (['-1', '1e2', '1.2,3', '0.0000001', ['bad']] as $badCiNumber) {
    $check($http('POST', '/calculation-import', $ciPayload(['opening_stock' => $badCiNumber, 'target_level' => '1.5']))->getStatusCode() === 422,
        'Malformed or negative opening stock is rejected.');
    $check($http('POST', '/calculation-import', $ciPayload(['target_level' => $badCiNumber]))->getStatusCode() === 422,
        'Malformed or negative stock target is rejected.');
}
$check($http('POST', '/calculation-import', $ciPayload(['material_key' => str_repeat('f', 64), 'target_level' => '1']))->getStatusCode() === 422,
    'An ERP/UNIT outside the active IMPORT master cannot receive manual inputs.');
DB::beginTransaction();
try {
    $ciBom->update(['snp' => 0]);
    $check($ciRow($ciDec)['plan'] === null && str_contains($ciRow($ciDec)['error'], 'SNP'),
        'Conflicting or zero SNP on the shared material prevents a misleading plan.');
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
$check($http('POST', '/calculation-import', $ciPayload(['period' => $gapCi->id,
    'opening_stock' => '999', 'target_level' => '1.5']))->getStatusCode() === 422 &&
    $ci->revision() === $ciGapRevision,
    'A crafted request cannot insert a second opening balance after a calendar gap.');
DB::beginTransaction();
try {
    \App\Models\ImportCalculationInput::create(['month' => $gapCi->month->format('Y-m-d'),
        'material_key' => $ciKey, 'part_no_erp' => '000-CI-MAT', 'unit' => 'PCS',
        'opening_stock' => '999', 'target_level' => '1.5']);
    $check($ciRow($gapCi)['opening_stock'] === null && ! $ciRow($gapCi)['opening_editable'],
        'Legacy later-month manual values cannot replace the first balance when the carry-over is unknown.');
} finally {
    DB::rollBack();
}
DB::beginTransaction();
try {
    $response = $http('POST', '/calculation-import', $ciPayload(['opening_stock' => '60', 'target_level' => '1.5']));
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
    BomMaster::create([...$ciFields, 'import_batch_id' => $ciBom->import_batch_id,
        'part_no_erp' => 'CI-PAD-'.str_pad($index, 3, '0', STR_PAD_LEFT), 'is_current' => true, 'is_active' => true]);
}
$ciFirst = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => 'CI-PAD-']);
$ciLast = $http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => 'CI-PAD-', 'page' => 2]);
$check($ciXpath($ciFirst)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 20 &&
    $ciXpath($ciLast)->query('//*[@data-calculation-import-table]//tbody/tr')->length === 2,
    'Pagination applies after search and ERP/UNIT grouping.');
$ciBook = $readCiExport(['period' => $ciDec->id, 'q' => 'CI-PAD-', 'page' => 2], 'ci-all-pages');
$check($ciBook->getActiveSheet()->getHighestRow() === 23, 'Export includes all filtered material rows independently of pagination.');
$ciBook->disconnectWorksheets();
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
    $http('POST', '/calculation-import', $ciPayload(['target_level' => '1']))->getStatusCode() === 403,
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
