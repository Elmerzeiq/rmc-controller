<?php

use App\Models\BomMaster;
use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Services\A3ReportService;
use App\Services\BomConversionService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationFormula;
use App\Services\ImportCalculationService;
use App\Services\ImportService;
use Illuminate\Support\Facades\DB;

// All fixtures and writes use the parent runner's private SQLite database.
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $ci = app(ImportCalculationService::class);
    $formula = app(ImportCalculationFormula::class);
    $check(ImportCalculationInput::count() === 0, 'Calculation Import starts without manual inputs.');
    $rounded = $formula->calculate('50', '110', '135', '1.5', '25');
    $check($rounded === ['plan' => '275', 'stock_end' => '215.000000', 'stock_level' => '1.592592', 'error' => null],
        'Plan rounds upward to whole SNP packs while end stock and actual level use the rounded plan.');
    $check($formula->calculate('0', '0', '10', '2.5', '25')['plan'] === '25',
        'An exact SNP multiple does not receive an extra pack.');
    $surplus = $formula->calculate('500', '110', '135', '1.5', '25');
    $check($surplus['plan'] === '0' && $surplus['stock_end'] === '390.000000', 'Surplus stock never creates a negative plan.');
    $zero = $formula->calculate('0', '10', '0', '1.5', '25');
    $check($zero['plan'] === '25' && $zero['stock_end'] === '15.000000' && $zero['stock_level'] === null,
        'An explicit zero following forecast allows planning without division by zero.');
    $check($formula->calculate('0', '0.000001', '0.000001', '0.000001', '1')['plan'] === '1',
        'Sub-unit demand and target precision round upward without floating-point truncation.');
    foreach ([null, '0', '-1', '2.5'] as $badSnp) {
        $check($formula->calculate('0', '10', '20', '1', $badSnp)['plan'] === null, 'Missing or nonpositive/fractional SNP prevents an invalid plan.');
    }
    foreach ([[null, '1', '1', '1', '1'], ['1', null, '1', '1', '1'], ['1', '1', null, '1', '1'], ['1', '1', '1', null, '1']] as $missing) {
        $check($formula->calculate(...$missing)['plan'] === null, 'Unknown calculation inputs are not silently replaced by zero.');
    }
    $check(ImportCalculationFormula::format('12345678901234.500001') === '12.345.678.901.234,500001' &&
        ImportCalculationFormula::format('0.000000') === '0', 'Quantity formatting preserves all six decimal places without float conversion.');
    $check(ImportCalculationFormula::formatInteger('1234567.499999') === '1.234.567' &&
        ImportCalculationFormula::formatInteger('1234567.500000') === '1.234.568' &&
        ImportCalculationFormula::formatInteger('-0.500000') === '-1' &&
        ImportCalculationFormula::formatInteger(null) === '—',
        'Forecast display rounds exact decimal values to integers without float conversion.');
    $check(ImportCalculationFormula::formatTwoDecimals('1.777777') === '1,78' &&
        ImportCalculationFormula::formatTwoDecimals('1234.5') === '1.234,50' &&
        ImportCalculationFormula::formatTwoDecimals('-0.001000') === '0,00' &&
        ImportCalculationFormula::formatTwoDecimals(null) === '—',
        'Stock level display rounds to exactly two decimal places without float conversion.');
    $ciXpath = function ($response) {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());

        return new DOMXPath($dom);
    };
    $ciFields = completeBomFixture(['part_no_fg_erp' => 'CI-FG-A', 'part_no_erp' => '000-CI-MAT', 'part_no_old' => '000009',
        'part_name' => 'CI material', 'specification' => "CI 50% steel\nM10", 'source' => 'IMPORT', 'status' => 'MASS',
        'supplier_raw' => 'CI-SUP-A', 'category' => 'CI BOLT', 'snp' => 25, 'unit' => 'PCS', 'use' => 2, 'price' => '1500.500001']);
    $saveCiBom = fn ($data) => app(BomManagementService::class)->save(completeBomFixture($data), app(BomMasterService::class)->revision());
    $ciBom = $saveCiBom($ciFields);
    $saveCiBom([...$ciFields, 'part_no_fg_erp' => 'CI-FG-B', 'supplier_raw' => 'CI-SUP-B', 'use' => 1]);
    $saveCiBom([...$ciFields, 'supplier_raw' => 'CI-KG', 'unit' => 'KG', 'snp' => 10, 'use' => 1, 'price' => 0]);
    $saveCiBom([...$ciFields, 'source' => 'LOCAL', 'supplier_raw' => 'CI-LOCAL', 'use' => 999]);
    $unusedCi = $saveCiBom([...$ciFields, 'part_no_erp' => 'CI-UNUSED', 'part_no_fg_erp' => 'CI-UNUSED-FG']);
    $ciMonths = ['2038-12-01', '2039-01-01', '2039-02-01', '2039-03-01'];
    $ciSource = $workbook([...array_keys(ExcelHeaderMapper::SO), ...$ciMonths], [
        ['CI-CUST', 'CI customer', 'A', 'Model', 'CI', 'Part', 'CI-FG-A', 50, 60, 20, 0],
        ['CI-CUST', 'CI customer', 'B', 'Model', 'CI', 'Part', 'CI-FG-B', 10, 15, 5, 0],
    ]);
    $ciBatch = app(ImportService::class)->preview('SO', ['mode' => 'continue', 'base_month' => '2038-12', 'end_month' => '2039-03'], $ciSource);
    $check($ciBatch->status === 'preview', 'Synthetic Calculation Import SO previews successfully.');
    app(ImportService::class)->commit($ciBatch);
    [$ciDec, $ciJan, $ciFeb, $ciMar] = PlanningPeriod::whereIn('month', $ciMonths)->orderBy('month')->get()->all();
    $ciKey = $ci->key('000-CI-MAT', 'PCS');
    $kgCiKey = $ci->key('000-CI-MAT', 'KG');
    $ciRow = fn ($period, $key = null) => $ci->rows($period, '000-CI-MAT')->firstWhere('material_key', $key ?? $ciKey);
    $ciPayload = fn ($values) => ['revision' => $ci->revision(), 'planning_revision' => PlanningState::current()->revision,
        'period' => $ciDec->id, 'material_key' => $ciKey, ...$values];
    $conversion = app(BomConversionService::class);
    $check($conversion->requirement('10', '2', null) === '20.000000' &&
        $conversion->requirement('10', '2', '0.000000') === '20.000000' &&
        $conversion->requirement('10', '2', '0.1') === '2.000000' &&
        $conversion->requirement('10', '1.2345', '0.1', 4) === '0.308625' &&
        $conversion->requirement('10', '2', null, 4) === '5.000000' &&
        $conversion->requirement('10', '2', '0.1', 4) === '0.500000' &&
        $conversion->requirement('10', '2', '0', 4) === '5.000000' &&
        $conversion->requirement(null, '2', '0.1') === null,
        'Material requirement divides by a positive material size when provided, then applies nonzero RASIO NG; missing forecast stays unknown.');
    $check($ciRow($ciDec)['forecast'] === '110.000000' && $ciRow($ciDec)['next_forecast'] === '135.000000' &&
        $ciRow($ciDec)['fg_count'] === 2 && $ciRow($ciDec, $kgCiKey)['fg_count'] === 1,
        'Forecast and distinct FG counts come from IMPORT material accumulation and remain isolated by UNIT.');
    DB::beginTransaction();
    try {
        BomMaster::whereKey($ciBom->id)->update(['rasio_ng' => '0.1', 'ukuran_material' => 4]);
        $check($ciRow($ciDec)['forecast'] === '12.500000',
            'Calculation Import divides each BOM requirement by material size before applying RASIO NG and aggregating.');
        BomMaster::whereKey($ciBom->id)->update(['rasio_ng' => '0']);
        $check($ciRow($ciDec)['forecast'] === '35.000000',
            'A zero RASIO NG leaves the USE × SO ÷ material size result unchanged.');
        BomMaster::whereKey($ciBom->id)->update(['rasio_ng' => null]);
        $check($ciRow($ciDec)['forecast'] === '35.000000',
            'A missing RASIO NG leaves the USE × SO ÷ material size result unchanged.');
    } finally {
        DB::rollBack();
    }
    $check($ci->rows(null, '000-CI-MAT')->every(fn ($row) => $row['months'] === [] && $row['forecast'] === null),
        'Without a selected month, material rows remain visible with unknown calculations.');
    $check($ci->rows($ciDec, '000-CI-MAT')->count() === 2 &&
        $ciRow($ciDec)['metadata']['part_no_old'] === ['000009'] && count($ciRow($ciDec)['metadata']['supplier_raw']) === 2,
        'Shared ERP/UNIT has one stock row with complete customer part and supplier metadata.');
    $check($ci->rows($ciDec, 'CI-UNUSED')->first()['forecast'] === null &&
        $ci->rows($ciDec, 'CI-UNUSED')->first()['fg_count'] === 0, 'IMPORT material without SO remains visible with unknown forecast and zero FG.');
    $a3Source = app(A3ReportService::class)->report($ciDec);
    $a3Pcs = $a3Source['rows']->firstWhere('line.material_key', $ciKey);
    $check($a3Source['rows']->count() === 3 && $a3Pcs['line']->part_no_erp === '000-CI-MAT' &&
        $a3Pcs['line']->part_name === 'CI material' && $a3Pcs['line']->unit === 'PCS' &&
        $a3Pcs['line']->snp === '25.000000' && $a3Pcs['line']->plan_production === 2 &&
        $a3Pcs['line']->forecast_usage === '110.000000',
        'A3 snapshots material, production count and forecast directly from active BOM/Calculation Import: '.
        json_encode($a3Pcs['line']->only([
            'part_no_erp', 'part_name', 'unit', 'snp', 'plan_production', 'forecast_usage',
        ])));
    $check($http('GET', '/calculation-import/'.$ciKey.'/edit', ['period' => $ciDec->id])->getStatusCode() === 200,
        'Managers can open manual stock and target inputs.');
    $initialCiForm = $ciXpath($http('GET', '/calculation-import/'.$ciKey.'/edit', ['period' => $ciDec->id]));
    $check($initialCiForm->query('//input[@name="opening_stock"]')->length === 1 &&
        $initialCiForm->query('//input[@name="target_level"]')->length === 1 &&
        str_contains($initialCiForm->evaluate('string(//label[@for="opening_stock"])'), 'November 2038'),
        'Initial setup offers the starting stock and target needed to begin monthly calculations.');
    $initialCiPage = $ciXpath($http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => '000-CI-MAT']));
    $check($initialCiPage->query('//*[@data-calculation-import-table]//tbody/tr/td[13]//a[@data-input-opening-stock]')->length === 2 &&
        $initialCiPage->query('//*[@data-calculation-import-table]//tbody//a[@data-input-opening-stock]')->length === 2,
        'Before initialization, each material offers opening stock input only in the first displayed month.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'opening_stock' => '777', 'target_level' => null]))->getStatusCode() === 302,
        'An initial stock fallback can be recorded before an earlier month is initialized.');
    $planningBeforeCiInput = PlanningState::current()->revision;
    $savedCi = $http('POST', '/calculation-import', $ciPayload(['opening_stock' => '50', 'target_level' => '1,5']));
    $check($savedCi->getStatusCode() === 302 && $ciRow($ciDec)['plan'] === '275' &&
        $ciRow($ciDec)['stock_end'] === '215.000000' && $ciRow($ciDec)['stock_level'] === '1.592592',
        'Manual initial stock and decimal-comma target calculate the expected SNP-rounded plan.');
    $check(PlanningState::current()->revision === $planningBeforeCiInput, 'Calculation input changes do not invalidate unrelated SO previews.');
    $check($ciRow($ciJan)['opening_auto'] && $ciRow($ciJan)['opening_stock'] === '215.000000' &&
        $ciRow($ciJan)['plan'] === null && $ciRow($ciJan)['stock_end'] === null &&
        $ciRow($ciJan)['target_level'] === null && $ciRow($ciJan)['target_month'] === null,
        'Stock carries across the year boundary, but an unfilled month never inherits the previous target or plan.');
    DB::beginTransaction();
    try {
        ImportCalculationInput::where('material_key', $ciKey)->whereDate('month', '2039-01-01')
            ->update(['plan_quantity' => '0', 'plan_target_level' => '1.5']);
        $legacyRevision = $ci->revision();
        $check($ciRow($ciJan)['plan'] === null && $ci->revision() === $legacyRevision,
            'Reading a month without its own target ignores an old inherited plan without writing data.');
        $ci->refreshPlans();
        $legacyInput = $ciRow($ciJan)['input'];
        $check($legacyInput->plan_quantity === null && $legacyInput->plan_target_level === null,
            'Refreshing plans clears an old inherited plan when that month has no target.');
    } finally {
        DB::rollBack();
    }
    foreach ([$ciJan, $ciFeb] as $targetPeriod) {
        $ci->save($ciPayload(['period' => $targetPeriod->id, 'target_level' => '1.5']));
    }
    $check($ciRow($ciJan)['plan'] === '0' && $ciRow($ciJan)['stock_end'] === '80.000000',
        'An explicit monthly target calculates a plan using the carried opening balance.');
    $check($ciRow($ciJan)['input']->opening_stock === '777.000000', 'Automatic carry-over does not overwrite a stored manual stock fallback.');
    $automaticCiResponse = $http('GET', '/calculation-import/'.$ciKey.'/edit', ['period' => $ciJan->id]);
    $automaticCiForm = $ciXpath($automaticCiResponse);
    $check($automaticCiResponse->getStatusCode() === 200 &&
        $automaticCiForm->query('//input[@name="opening_stock" or @id="opening_stock"]')->length === 0 &&
        $automaticCiForm->query('//input[@name="target_level"]')->length === 1 &&
        str_contains($automaticCiResponse->getContent(), 'Stok awal otomatis: 215'),
        'Months with automatic carry-over show stock as information and only offer editing the target level.');
    $check($ciRow($ciFeb)['stock_end'] === '35.000000' && $ciRow($ciFeb)['stock_level'] === null &&
        $ciRow($ciMar)['plan'] === null, 'Explicit zero and a missing next forecast have distinct outcomes.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'opening_stock' => '999', 'target_level' => '1.5']))->getStatusCode() === 422,
        'Automatic previous-month stock cannot be overwritten by a crafted request.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'target_level' => '2']))->getStatusCode() === 302 &&
        $ciRow($ciJan)['plan'] === '25' && $ciRow($ciJan)['stock_end'] === '105.000000',
        'A month-specific manual target recalculates the plan using SNP.');
    $check($ciRow($ciJan)['opening_stock'] === '215.000000' &&
        $ciRow($ciJan)['input']->opening_stock === '777.000000',
        'Editing only the target preserves both the automatic opening balance and stored manual fallback.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'target_level' => null]))->getStatusCode() === 302 &&
        $ciRow($ciJan)['target_level'] === null && $ciRow($ciJan)['plan'] === null &&
        $ciRow($ciDec)['target_level'] === '1.500000' && $ciRow($ciFeb)['target_level'] === '1.500000',
        'Clearing a monthly target removes its plan without inheriting or changing another month target.');
    $ci->save($ciPayload(['period' => $ciJan->id, 'target_level' => '1.5']));
    $check($http('POST', '/calculation-import', $ciPayload(['material_key' => $kgCiKey, 'opening_stock' => '0', 'target_level' => '0']))->getStatusCode() === 302 &&
        $ciRow($ciDec, $kgCiKey)['plan'] === '50' && $ciRow($ciDec, $kgCiKey)['stock_end'] === '0.000000' &&
        $ciRow($ciDec, $kgCiKey)['stock_level'] === '0.000000' && $ciRow($ciDec)['stock_end'] === '215.000000',
        'Explicit zero stock and target remain valid and independent for a different UNIT.');
    foreach ([$ciJan, $ciFeb] as $targetPeriod) {
        $ci->save($ciPayload(['period' => $targetPeriod->id, 'material_key' => $kgCiKey, 'target_level' => '0']));
    }
    $ciInputRevision = $ci->revision();
    $ciProjection = $ci->rows($ciDec, '000-CI-MAT', $ciMar)->firstWhere('material_key', $ciKey);
    $check(array_keys($ciProjection['months']) === $ciMonths && $ciProjection['stock_end'] === '215.000000',
        'One projection contains every calendar month while preserving the selected-month fields.');
    foreach ([$ciDec, $ciJan, $ciFeb, $ciMar] as $projectionPeriod) {
        $single = $ciRow($projectionPeriod);
        $projected = $ciProjection['months'][$projectionPeriod->month->format('Y-m-d')];
        $check(collect(['plan', 'forecast', 'stock_end', 'stock_level', 'opening_stock', 'opening_auto', 'target_level', 'actual_stock', 'actual_stock_level', 'actual_as_of'])
            ->every(fn ($field) => $projected[$field] === $single[$field]),
            'Projected calculations match the independently selected month, including carry-over and missing data.');
    }
    $check($ciProjection['months']['2039-03-01']['forecast'] === '0.000000' &&
        $ciProjection['months']['2039-03-01']['plan'] === null && $ci->revision() === $ciInputRevision,
        'The last month preserves zero forecast without inventing demand for the next month or writing projection results.');
    DB::beginTransaction();
    try {
        $ci->save($ciPayload(['period' => $ciJan->id, 'target_level' => '2']));
        $overrideProjection = $ci->rows($ciDec, '000-CI-MAT', $ciMar)->firstWhere('material_key', $ciKey);
        $check($overrideProjection['months']['2038-12-01']['stock_end'] === '215.000000' &&
            $overrideProjection['months']['2039-01-01']['plan'] === '25' &&
            $overrideProjection['months']['2039-02-01']['stock_end'] === '60.000000' &&
            $overrideProjection['months']['2039-02-01']['target_level'] === '1.500000' &&
            $overrideProjection['months']['2039-03-01']['target_level'] === null,
            'Changing one monthly target affects subsequent balances while keeping every other monthly target independent.');
        $ci->save($ciPayload(['period' => $ciJan->id, 'material_key' => $ci->key('CI-UNUSED', 'PCS'),
            'opening_stock' => '0', 'target_level' => '1']));
        $futureOnly = $ci->rows($ciDec, 'CI-UNUSED', $ciMar)->first();
        $check($futureOnly['forecast'] === null && $futureOnly['months']['2038-12-01']['target_level'] === null &&
            $futureOnly['months']['2039-01-01']['opening_stock'] === '0.000000',
            'An input that starts in a future month does not hide or initialize earlier monthly columns.');
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $plansBeforeUse = ImportCalculationInput::where('material_key', $ciKey)->orderBy('month')
            ->get(['month', 'plan_quantity', 'plan_target_level', 'revision'])->toArray();
        \App\Models\SalesOrderQuantity::current()->where('planning_period_id', $ciDec->id)
            ->whereHas('row', fn ($query) => $query->where('erp_no', 'CI-FG-A'))->update(['quantity' => 60]);
        $currentUse = $ciRow($ciDec);
        $check($currentUse['plan'] === '275' && $currentUse['forecast'] === '130.000000'
            && $currentUse['stock_end'] === '195.000000' && $currentUse['stock_level'] === '1.444444',
            'Current-month USE changes projected stock and level while retaining the stored plan.');
        \App\Models\SalesOrderQuantity::current()->where('planning_period_id', $ciJan->id)
            ->whereHas('row', fn ($query) => $query->where('erp_no', 'CI-FG-A'))->update(['quantity' => 80]);
        $nextUse = $ciRow($ciDec);
        $check($nextUse['plan'] === '275' && $nextUse['next_forecast'] === '175.000000'
            && $nextUse['stock_level'] === '1.114285' && $nextUse['target_level'] === '1.500000',
            'Next-month USE changes the projected-level denominator without altering PO or the target.');
        $check(ImportCalculationInput::where('material_key', $ciKey)->orderBy('month')
            ->get(['month', 'plan_quantity', 'plan_target_level', 'revision'])->toArray() === $plansBeforeUse,
            'Reading projections after USE changes never writes plans or revisions.');
        $livePage = $ciXpath($http('GET', '/calculation-import', ['period' => $ciDec->id, 'q' => '000-CI-MAT']));
        $check($livePage->query('//*[@data-ci-projected-level and normalize-space(.)="1,11"]')->length === 1
            && $livePage->query('//*[@data-ci-projected-level]/following-sibling::*[@data-ci-target-level and normalize-space(.)="Target 1,50"]')->length >= 1,
            'Level Stock displays the latest projection above the current target.');
        $ci->save($ciPayload(['target_level' => '2']));
        $retargeted = $ciRow($ciDec);
        $check($retargeted['plan'] === '450' && $retargeted['input']->plan_quantity === '450'
            && $retargeted['stock_end'] === '370.000000' && $retargeted['stock_level'] === '2.114285'
            && $retargeted['input']->plan_target_level === '2.000000',
            'Changing a target recalculates and persists PO using both latest USE values, opening stock and SNP.');
        \App\Models\SalesOrderQuantity::current()->where('planning_period_id', $ciJan->id)
            ->whereHas('row', fn ($query) => $query->where('erp_no', 'CI-FG-A'))->update(['quantity' => 70]);
        $ci->save($ciPayload(['target_level' => '2.000000']));
        $check($ciRow($ciDec)['plan'] === '450' && $ciRow($ciDec)['stock_level'] === '2.387096',
            'Saving the same effective target after USE changes keeps the previously stored PO.');
        $levels = app(\App\Services\ImportCalculationLevelImportService::class);
        $targetFile = $workbook(['SOURCE', 'PART NO ERP', 'UNIT', '2038-12'], [
            ['IMPORT', '000-CI-MAT', 'PCS', '1'],
        ]);
        $targetBatch = $levels->preview($targetFile, ['period' => $ciDec->id, 'through' => $ciDec->id, 'source' => 'IMPORT']);
        $levels->commit($targetBatch);
        $check($ciRow($ciDec)['plan'] === '250' && $ciRow($ciDec)['input']->plan_quantity === '250'
            && $ciRow($ciDec)['stock_end'] === '170.000000'
            && $ciRow($ciDec, $kgCiKey)['plan'] === '50',
            'Imported target changes persist a recalculated PO for only the chosen material and UNIT.');
        $zeroFile = $workbook(['SOURCE', 'PART NO ERP', 'UNIT', '2039-01'], [
            ['IMPORT', '000-CI-MAT', 'PCS', '0'],
        ]);
        $zeroBatch = $levels->preview($zeroFile, ['period' => $ciJan->id, 'through' => $ciJan->id, 'source' => 'IMPORT']);
        $levels->commit($zeroBatch);
        $check($ciRow($ciDec)['plan'] === '250' && $ciRow($ciJan)['plan'] === '0'
            && $ciRow($ciJan)['input']->plan_quantity === '0',
            'A month-specific zero target stores a zero plan without changing an earlier month.');
        \App\Models\SalesOrderQuantity::current()->where('planning_period_id', $ciJan->id)
            ->whereHas('row', fn ($query) => $query->where('erp_no', 'CI-FG-A'))->update(['quantity' => 100]);
        $check($ciRow($ciJan)['plan'] === '0' && $ciRow($ciJan)['stock_end'] === '-45.000000',
            'Zero is a stored PO, not a missing PO; increased USE can expose a projected shortage.');
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $migration = require dirname(__DIR__, 2).'/database/migrations/2026_11_27_000002_store_material_plans.php';
        $migration->down();
        $migration->up();
        $check($ciRow($ciDec)['input']->plan_quantity === '275'
            && $ciRow($ciJan)['input']->plan_quantity === '0'
            && $ciRow($ciDec)['stock_end'] === '215.000000',
            'The migration captures existing eligible projections once, including zero PO and carried months.');
    } finally {
        DB::rollBack();
    }
    require __DIR__.'/calculation-import-level.php';
    require __DIR__.'/a3-schedule-receipt-import.php';
    require __DIR__.'/calculation-import-edge-cases.php';
    require __DIR__.'/a3-out-import.php';
} finally {
    DB::rollBack();
    auth()->guard('web')->setUser($user->fresh());
}
