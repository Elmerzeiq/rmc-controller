<?php

use App\Models\AuditLog;
use App\Models\LocalCalculationInput;
use App\Models\LocalCalculationPlan;
use App\Models\PlanningCycle;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\LocalCalculationService;
use App\Services\PlanningCycleManagementService;
use App\Services\PlanningPeriodService;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Synthetic fixtures only; never uses the operational database.
$localEnvironment = $app->environment();
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    app(UnitSeeder::class)->run();
    $local = app(LocalCalculationService::class);
    $localImports = app(ImportService::class);
    $localMaterial = '000-SYNTH-LOCAL-MATERIAL';
    $localFgA = 'SYNTH-LOCAL-FG-A';
    $localFgB = 'SYNTH-LOCAL-FG-B';
    $localBom = fn ($fg, $material, $source, $unit, $use, $supplier = 'SYNTH-LOCAL-SUPPLIER') => [
        'part_no_fg_erp' => $fg, 'part_no_erp' => $material, 'source' => $source, 'unit' => $unit,
        'use' => $use, 'supplier_raw' => $supplier, 'snp' => '4', 'div' => 'SYNTH-DIV',
        'category' => 'SYNTH-CATEGORY', 'status' => 'SYNTH-STATUS', 'part_no_old' => 'SYNTH-OLD',
    ];
    $localBoms = [
        $localBom($localFgA, $localMaterial, 'LOCAL', 'PCS', '1.5'),
        $localBom($localFgB, $localMaterial, 'LOCAL', 'PCS', '0.5', 'SYNTH-SECOND-SUPPLIER'),
        $localBom($localFgA, $localMaterial, 'IMPORT', 'PCS', '9'),
        $localBom($localFgA, $localMaterial, 'LOCAL', 'KG', '1', 'SYNTH-KG-SUPPLIER'),
        $localBom($localFgB, $localMaterial, 'LOCAL', null, '1', 'SYNTH-NO-UNIT-SUPPLIER'),
        $localBom($localFgA, 'SYNTH-IMPORT-ONLY', 'IMPORT', 'PCS', '3'),
    ];
    for ($localIndex = 0; $localIndex < 22; $localIndex++) {
        $localBoms[] = $localBom($localFgA, sprintf('SYNTH-LOCAL-PADDING-%02d', $localIndex), 'LOCAL', 'PCS', '1');
    }
    $localImports->commit($localImports->preview('BOM', [], $workbook(
        array_keys(ExcelHeaderMapper::BOM),
        array_map(fn ($fields) => array_map(fn ($field) => $fields[$field] ?? null, array_values(ExcelHeaderMapper::BOM)), $localBoms),
    )));
    $localSoRow = fn ($fg, $qty) => [
        'SYNTH-LOCAL-CUSTOMER', 'Synthetic local customer', 'SYNTH-DESTINATION', 'Synthetic model',
        'SYNTH-MODEL', 'SYNTH-PART', $fg, ...$qty,
    ];
    $localBatch = $localImports->commit($localImports->preview('SO', [
        'mode' => 'new', 'cycle_name' => 'Synthetic local calculation', 'base_month' => '2037-12', 'end_month' => '2038-02',
    ], $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Dec-37', 'Jan-38', 'Feb-38'],
        [$localSoRow($localFgA, [12, 0, 8]), $localSoRow($localFgB, [6, 4, 0])],
    )));
    $localCycle = $localBatch->cycle->fresh();
    $localPeriods = $localCycle->periods()->orderBy('month')->get();
    [$localDecember, $localJanuary, $localFebruary] = $localPeriods->all();
    $localRows = $local->rows($localCycle, $localDecember, $localMaterial);
    $localKey = $local->key($localMaterial, 'PCS');
    $localFind = fn () => $local->rows($localCycle->fresh(), $localDecember, $localMaterial)->firstWhere('material_key', $localKey);
    $localRow = $localFind();
    $check($localRows->count() === 3 && $localRow['demand'] === '21.000000', 'Calculation Local must sum related FG demand, exclude IMPORT and separate units including unknown unit.');
    $check($localRow['fc1'] === '2.000000' && $localRow['fc2'] === '12.000000', 'Forecasts must follow calendar months across a year boundary within the selected cycle.');
    $check($localRow['stock_total'] === null && $localRow['estimated_stock_end'] === null && $localRow['use_per_day'] === null, 'Missing manual inputs and working days must remain unknown, not become zero.');
    $check(count($localRow['metadata']['supplier_raw']) === 2 && $localRow['supplier'] === null, 'Several suppliers must share one demand and stock group, requiring an explicit purchase supplier.');
    $check(LocalCalculationPlan::where('planning_period_id', $localDecember->id)->doesntExist(), 'Read-only calculation must not create draft records.');

    $localBase = [
        'cycle' => $localCycle->id, 'period' => $localDecember->id,
        'cycle_revision' => $localCycle->revision, 'revision' => 0,
    ];
    $localPlan = $local->save([...$localBase, 'kind' => 'days', 'working_days' => 7]);
    $check($localPlan->working_days === 7 && $localPlan->revision === 1, 'Working days must persist per month with a revision.');
    $localPayload = [
        ...$localBase, 'revision' => 1, 'kind' => 'material', 'material_key' => $localKey,
        'supplier' => 'SYNTH-LOCAL-SUPPLIER', 'part_name' => 'Synthetic material',
        'po_before' => '28', 'stock_wh1' => '7', 'stock_wh2' => '2',
        'po_quantity' => '12', 'additional_po' => '4',
    ];
    $local->save($localPayload);
    $localRow = $localFind();
    $check($localRow['stock_total'] === '9.000000' && $localRow['balance'] === '12.000000' && $localRow['total_po'] === '16.000000' && $localRow['estimated_stock_end'] === '4.000000', 'Stock, shortage, planned purchases and ending stock formulas must use saved inputs once.');
    $check($localRow['percentage'] === '-25.000000' && $localRow['use_per_day'] === '3.000000' && $localRow['stock_level'] === '1.333333' && $localRow['recommended_po'] === '12.000000', 'Comparison, use per day, stock cover and SNP recommendation must retain decimal precision.');
    $check(LocalCalculationInput::where('material_key', $localKey)->count() === 1, 'Updating a material must keep exactly one draft input for its period and unit.');
    $localCalc = $local->calculate('21', ['stock_wh1' => '8', 'stock_wh2' => '0', 'po_quantity' => '0', 'additional_po' => '0', 'po_before' => '0'], 7, '4');
    $check($localCalc['recommended_po'] === '16.000000' && $localCalc['estimated_stock_end'] === '-13.000000' && $localCalc['percentage'] === null, 'SNP must round shortages upward while preserving negative projections and guarding division by zero.');
    $localZero = $local->calculate('0', ['stock_wh1' => '0', 'stock_wh2' => '0', 'po_quantity' => '0', 'additional_po' => '0'], 7);
    $check($localZero['stock_total'] === '0.000000' && $localZero['use_per_day'] === '0.000000' && $localZero['stock_level'] === null, 'Explicit zero must be preserved and zero demand must not produce infinite stock cover.');
    $localTiny = $local->calculate('0.000001', ['stock_wh1' => '0.000001', 'stock_wh2' => '0', 'po_quantity' => '0.000001', 'additional_po' => '0'], 7);
    $check($localTiny['stock_level'] === '7.000000', 'Stock cover must use unrounded demand even when displayed daily use rounds to zero.');
    $reject(fn () => $local->save($localPayload), 'Stale draft revision must be rejected without overwriting another save.');
    $reject(fn () => $local->save([...$localPayload, 'revision' => 2, 'supplier' => 'UNKNOWN-SUPPLIER']), 'Supplier must belong to current matching LOCAL BOM rows.');

    $localCookies = [];
    $localHttp = function ($method, $url, $payload = []) use ($httpKernel, &$localCookies) {
        $response = $httpKernel->handle(Request::create($url, $method, $payload, $localCookies, [], ['HTTP_ACCEPT' => 'application/json']));
        foreach ($response->headers->getCookies() as $cookie) {
            $localCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $localUrl = route('calculation-local.index');
    $localStore = route('calculation-local.store');
    $localEdit = route('calculation-local.edit', ['key' => $localKey, 'cycle' => $localCycle->id, 'period' => $localDecember->id]);
    $localPage = $localHttp('GET', $localUrl, ['cycle' => $localCycle->id, 'period' => $localDecember->id, 'q' => $localMaterial]);
    $localDom = new DOMDocument;
    @$localDom->loadHTML($localPage->getContent());
    $localXpath = new DOMXPath($localDom);
    $check($localPage->getStatusCode() === 200 && $localXpath->query('//*[@data-calculation-local-table]//tbody/tr')->length === 3, 'The local calculation HTTP page must render all unit groups for a matching material.');
    $check($localXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Calculation Local"]')->length === 1 && $localXpath->query('//a[contains(@class,"nav-link") and @aria-current="page"]')->length === 1, 'Calculation Local must have exactly one active sidebar entry.');
    $check($localHttp('GET', $localEdit)->getStatusCode() === 200, 'Managers must be able to open the manual input form.');
    $localInputCount = LocalCalculationInput::count();
    foreach (['-1', '1.234,50', '2e3', '0.0000001', '123456789012345'] as $localBadNumber) {
        $localInvalid = $localHttp('POST', $localStore, [...$localPayload, 'revision' => 2, 'stock_wh1' => $localBadNumber]);
        $check($localInvalid->getStatusCode() === 422 && LocalCalculationInput::count() === $localInputCount, 'Invalid decimal quantities must be rejected before storage.');
    }
    $localSaved = $localHttp('POST', $localStore, [...$localPayload, 'revision' => 2, 'stock_wh1' => '7,5', 'additional_po' => '0']);
    $check($localSaved->getStatusCode() === 302 && str_contains($localSaved->headers->get('Location'), 'q='.$localMaterial) && $localFind()['input']->stock_wh1 === '7.500000' && $localFind()['input']->additional_po === '0.000000', 'HTTP input must accept decimal comma, preserve zero and persist through the request validator.');
    $check($localFind()['estimated_stock_end'] === '0.500000', 'Calculation must refresh immediately after a saved input change.');
    $localBlank = $localHttp('POST', $localStore, [...$localPayload, 'revision' => 3, 'stock_wh1' => '', 'additional_po' => '']);
    $check($localBlank->getStatusCode() === 302 && $localFind()['estimated_stock_end'] === null, 'Clearing an input must clear dependent totals instead of silently using zero.');
    $localReSaved = $localHttp('POST', $localStore, [...$localPayload, 'revision' => 4]);
    $check($localReSaved->getStatusCode() === 302, 'A subsequent valid save must update the same draft.');
    $localPageTwo = $localHttp('GET', $localUrl, ['cycle' => $localCycle->id, 'period' => $localDecember->id, 'q' => 'SYNTH-LOCAL-PADDING', 'page' => 2]);
    $check($localPageTwo->getStatusCode() === 200 && substr_count($localPageTwo->getContent(), 'SYNTH-LOCAL-PADDING-') >= 2, 'Filtered pagination must retain materials beyond the first page.');
    $localExport = $localHttp('GET', $localUrl, ['cycle' => $localCycle->id, 'period' => $localDecember->id, 'export' => 1, 'page' => 99]);
    ob_start();
    $localExport->sendContent();
    $localExportBytes = ob_get_clean();
    $localExportPath = $temp.'/local-calculation.xlsx';
    file_put_contents($localExportPath, $localExportBytes);
    $localBook = IOFactory::load($localExportPath);
    $localSheet = $localBook->getActiveSheet();
    $check($localExport->getStatusCode() === 200 && $localSheet->getHighestRow() === 26, 'Excel must contain all filtered LOCAL rows, independent of pagination and including all units.');
    $localExportRow = null;
    for ($localExcelRow = 2; $localExcelRow <= $localSheet->getHighestRow(); $localExcelRow++) {
        if ($localSheet->getCell('E'.$localExcelRow)->getValue() === $localMaterial && $localSheet->getCell('H'.$localExcelRow)->getValue() === 'PCS') {
            $localExportRow = $localExcelRow;
        }
    }
    $check($localExportRow !== null && $localSheet->getCell('E'.$localExportRow)->getDataType() === 's' && (float) $localSheet->getCell('K'.$localExportRow)->getValue() === 21.0 && (float) $localSheet->getCell('T'.$localExportRow)->getValue() === 4.0, 'Excel must preserve material codes as text and export numeric demand and computed stock.');
    $localBook->disconnectWorksheets();

    $localJanuaryRow = $local->rows($localCycle, $localJanuary, $localMaterial)->firstWhere('material_key', $localKey);
    $check($localJanuaryRow['input'] === null && $localJanuaryRow['use_per_day'] === null && $localJanuaryRow['fc2'] === null, 'Inputs, working days and unavailable forecast months must not leak across periods.');
    require __DIR__.'/local-po-before.php';

    $localOtherCycle = PlanningCycle::create([
        'name' => 'Synthetic isolated local calculation', 'base_month' => '2037-12-01', 'end_month' => '2037-12-01',
        'is_active' => true, 'created_by' => $user->id,
    ]);
    $localOtherPeriod = $localOtherCycle->periods()->create(['month' => '2037-12-01']);
    $check($local->rows($localOtherCycle, $localOtherPeriod)->isEmpty(), 'Calculation inputs must not create demand or leak between cycles.');
    $check($localHttp('GET', $localUrl, ['cycle' => $localCycle->id, 'period' => $localOtherPeriod->id])->getStatusCode() === 422, 'Foreign cycle periods must be rejected.');
    $localImports->commit($localImports->preview('SO', [
        'mode' => 'upsert', 'planning_cycle_id' => $localCycle->id, 'base_month' => '2037-12', 'end_month' => '2037-12',
    ], $workbook([...array_keys(ExcelHeaderMapper::SO), 'Dec-37'], [$localSoRow($localFgB, [10])])));
    $localAfterSo = $localFind();
    $check($localAfterSo['demand'] === '23.000000' && $localAfterSo['estimated_stock_end'] === '2.000000' && $localAfterSo['input']->stock_wh1 === '7.000000', 'SO changes must refresh demand without changing saved manual stock.');
    $reject(fn () => $local->save([...$localPayload, 'revision' => 5]), 'A save based on an older SO or BOM revision must be rejected.');
    $check(AuditLog::where('action', 'calculation.local.input')->exists() && AuditLog::where('action', 'calculation.local.days')->exists(), 'Input and working-day changes must be audited.');

    foreach ([0, 32, 'invalid'] as $localBadDays) {
        $check($localHttp('POST', $localStore, [...$localBase, 'revision' => 5, 'kind' => 'days', 'working_days' => $localBadDays])->getStatusCode() === 422, 'Working days must be an integer between one and thirty-one.');
    }
    $check($localHttp('POST', $localStore, [...$localBase, 'revision' => 5, 'kind' => 'days', 'working_days' => 7, 'period' => $localOtherPeriod->id])->getStatusCode() === 422, 'Draft writes must reject a period belonging to another cycle.');
    $check($localHttp('POST', $localStore, [...$localPayload, 'revision' => 5, 'cycle_revision' => $localCycle->fresh()->revision, 'material_key' => $local->key('SYNTH-IMPORT-ONLY', 'PCS')])->getStatusCode() === 422, 'A tampered material key must not allow storing IMPORT inputs in Calculation Local.');
    $localKg = $local->rows($localCycle, $localDecember, $localMaterial)->firstWhere('material_key', $local->key($localMaterial, 'KG'));
    $check($localKg['input'] === null && $localKg['stock_total'] === null, 'Saving a PCS input must not populate stock for another unit of the same material.');

    app(PlanningPeriodService::class)->extend($localCycle->fresh(), ['2037-12-01', '2038-03-01']);
    $localMarch = $localCycle->periods()->where('month', '2038-03-01')->firstOrFail();
    $local->save([
        'cycle' => $localCycle->id, 'period' => $localMarch->id, 'revision' => 0,
        'cycle_revision' => $localCycle->fresh()->revision, 'kind' => 'days', 'working_days' => 7,
    ]);
    $reject(fn () => app(PlanningCycleManagementService::class)->update($localCycle->fresh(), [
        'revision' => $localCycle->fresh()->revision, 'name' => $localCycle->name,
        'base_month' => '2037-12', 'end_month' => '2038-02', 'is_active' => true,
    ]), 'Shortening a cycle must not silently remove a month with a saved local draft.');
    $check($localMarch->fresh() !== null && LocalCalculationPlan::where('planning_period_id', $localMarch->id)->exists(), 'Rejected cycle shortening must retain the draft and its period.');
    $localOtherPlan = $local->save([
        'cycle' => $localOtherCycle->id, 'period' => $localOtherPeriod->id, 'revision' => 0,
        'cycle_revision' => $localOtherCycle->fresh()->revision, 'kind' => 'days', 'working_days' => 7,
    ]);
    app(PlanningCycleManagementService::class)->delete($localOtherCycle->fresh(), $localOtherCycle->fresh()->revision);
    $check(LocalCalculationPlan::find($localOtherPlan->id) === null && AuditLog::where('action', 'cycle.delete')->where('entity_id', $localOtherCycle->id)->firstOrFail()->before['local_calculations'][0]['working_days'] === 7, 'Explicit cycle deletion must remove its draft while keeping its data in the deletion audit.');

    auth()->guard('web')->setUser($viewer);
    $check($localHttp('GET', $localUrl, ['cycle' => $localCycle->id])->getStatusCode() === 200 && $localHttp('GET', $localUrl, ['cycle' => $localCycle->id, 'export' => 1])->getStatusCode() === 200, 'Viewers may read and export local calculations.');
    $check($localHttp('GET', $localEdit)->getStatusCode() === 403 && $localHttp('POST', $localStore, $localPayload)->getStatusCode() === 403, 'Viewers cannot edit inputs or working days.');
    foreach ([$denied, $inactive] as $localDeniedUser) {
        auth()->guard('web')->setUser($localDeniedUser);
        $check($localHttp('GET', $localUrl)->getStatusCode() === 403 && $localHttp('POST', $localStore, $localPayload)->getStatusCode() === 403, 'Unauthorized and inactive accounts cannot access local calculations.');
    }
    auth()->guard('web')->forgetUser();
    $check($localHttp('GET', $localUrl)->getStatusCode() === 401, 'Guests must authenticate before opening local calculations.');
    auth()->guard('web')->setUser($user->fresh());
    $localCycle->update(['is_active' => false]);
    $check($localHttp('GET', $localUrl, ['cycle' => $localCycle->id])->getStatusCode() === 200 && $localHttp('POST', $localStore, [...$localPayload, 'revision' => 5, 'cycle_revision' => $localCycle->fresh()->revision])->getStatusCode() === 422, 'Inactive cycles must remain readable while rejecting draft changes.');
} finally {
    DB::rollBack();
    $app->instance('env', $localEnvironment);
    auth()->guard('web')->setUser($user->fresh());
}
