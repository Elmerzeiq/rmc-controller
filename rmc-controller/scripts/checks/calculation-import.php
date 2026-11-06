<?php

use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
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
    $ciXpath = function ($response) {
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());

        return new DOMXPath($dom);
    };
    $ciFields = ['part_no_fg_erp' => 'CI-FG-A', 'part_no_erp' => '000-CI-MAT', 'part_no_old' => '000009',
        'part_name' => 'CI material', 'specification' => "CI 50% steel\nM10", 'source' => 'IMPORT', 'status' => 'MASS',
        'supplier_raw' => 'CI-SUP-A', 'category' => 'CI BOLT', 'snp' => 25, 'unit' => 'PCS', 'use' => 2, 'price' => '1500.500001'];
    $saveCiBom = fn ($data) => app(BomManagementService::class)->save($data, app(BomMasterService::class)->revision());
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
    $check($ciRow($ciDec)['forecast'] === '110.000000' && $ciRow($ciDec)['next_forecast'] === '135.000000' &&
        $ciRow($ciDec)['fg_count'] === 2 && $ciRow($ciDec, $kgCiKey)['fg_count'] === 1,
        'Forecast and distinct FG counts come from IMPORT material accumulation and remain isolated by UNIT.');
    $check($ci->rows($ciDec, '000-CI-MAT')->count() === 2 &&
        $ciRow($ciDec)['metadata']['part_no_old'] === ['000009'] && count($ciRow($ciDec)['metadata']['supplier_raw']) === 2,
        'Shared ERP/UNIT has one stock row with complete customer part and supplier metadata.');
    $check($ci->rows($ciDec, 'CI-UNUSED')->first()['forecast'] === null &&
        $ci->rows($ciDec, 'CI-UNUSED')->first()['fg_count'] === 0, 'IMPORT material without SO remains visible with unknown forecast and zero FG.');
    $check($http('GET', '/calculation-import/'.$ciKey.'/edit', ['period' => $ciDec->id])->getStatusCode() === 200,
        'Managers can open manual stock and target inputs.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'opening_stock' => '777', 'target_level' => null]))->getStatusCode() === 302,
        'An initial stock fallback can be recorded before an earlier month is initialized.');
    $planningBeforeCiInput = PlanningState::current()->revision;
    $savedCi = $http('POST', '/calculation-import', $ciPayload(['opening_stock' => '50', 'target_level' => '1,5']));
    $check($savedCi->getStatusCode() === 302 && $ciRow($ciDec)['plan'] === '275' &&
        $ciRow($ciDec)['stock_end'] === '215.000000' && $ciRow($ciDec)['stock_level'] === '1.592592',
        'Manual initial stock and decimal-comma target calculate the expected SNP-rounded plan.');
    $check(PlanningState::current()->revision === $planningBeforeCiInput, 'Calculation input changes do not invalidate unrelated SO previews.');
    $check($ciRow($ciJan)['opening_auto'] && $ciRow($ciJan)['opening_stock'] === '215.000000' &&
        $ciRow($ciJan)['plan'] === '0' && $ciRow($ciJan)['stock_end'] === '80.000000' &&
        $ciRow($ciJan)['target_level'] === '1.500000', 'Stock end and target carry over across the year boundary.');
    $check($ciRow($ciJan)['input']->opening_stock === '777.000000', 'Automatic carry-over does not overwrite a stored manual stock fallback.');
    $check($ciRow($ciFeb)['stock_end'] === '35.000000' && $ciRow($ciFeb)['stock_level'] === null &&
        $ciRow($ciMar)['plan'] === null, 'Explicit zero and a missing next forecast have distinct outcomes.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'opening_stock' => '999', 'target_level' => '1.5']))->getStatusCode() === 422,
        'Automatic previous-month stock cannot be overwritten by a crafted request.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'target_level' => '2']))->getStatusCode() === 302 &&
        $ciRow($ciJan)['plan'] === '25' && $ciRow($ciJan)['stock_end'] === '105.000000',
        'A month-specific manual target recalculates the plan using SNP.');
    $check($http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'target_level' => null]))->getStatusCode() === 302 &&
        $ciRow($ciJan)['target_level'] === '1.500000', 'Clearing a target override restores the previous effective target.');
    $check($http('POST', '/calculation-import', $ciPayload(['material_key' => $kgCiKey, 'opening_stock' => '0', 'target_level' => '0']))->getStatusCode() === 302 &&
        $ciRow($ciDec, $kgCiKey)['plan'] === '50' && $ciRow($ciDec, $kgCiKey)['stock_end'] === '0.000000' &&
        $ciRow($ciDec, $kgCiKey)['stock_level'] === '0.000000' && $ciRow($ciDec)['stock_end'] === '215.000000',
        'Explicit zero stock and target remain valid and independent for a different UNIT.');
    require __DIR__.'/calculation-import-edge-cases.php';
} finally {
    DB::rollBack();
    auth()->guard('web')->setUser($user->fresh());
}
