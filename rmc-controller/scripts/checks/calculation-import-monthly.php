<?php

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ImportCalculationOpening;
use App\Models\ImportCalculationState;
use App\Models\ImportCalculationTarget;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\CategoryManagementService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationService;
use App\Services\ImportService;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

// All writes are inside the parent script's private in-memory database.
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $monthly = app(ImportCalculationService::class);
    $check(ImportCalculationTarget::count() === 0 && ImportCalculationOpening::count() === 0, 'Migration must not seed target values or opening stocks.');
    $exact = $monthly->calculate('50', '100', '120', '1.5');
    $check($exact === ['rm' => '230.000000', 'end_stock' => '180.000000', 'stock_level' => '1.500000'], 'RM solves the requested minimum stock-level equation.');
    $surplus = $monthly->calculate('500', '100', '120', '1.5');
    $check($surplus['rm'] === '0.000000' && $surplus['end_stock'] === '400.000000' && bccomp($surplus['stock_level'], '1.5', 6) > 0, 'Surplus stock cannot create a negative RM.');
    $zeroNext = $monthly->calculate('5', '10', '0', '1.5');
    $check($zeroNext === ['rm' => '5.000000', 'end_stock' => '0.000000', 'stock_level' => null], 'Explicit zero next forecast covers current demand without dividing by zero.');
    $check($monthly->calculate('0', '0', '10', '0')['rm'] === '0.000000', 'Zero opening, demand and target are valid explicit inputs.');
    foreach ([[null, '100', '120', '1.5'], ['50', null, '120', '1.5'], ['50', '100', null, '1.5'], ['50', '100', '120', null]] as $missing) {
        $check($monthly->calculate(...$missing)['rm'] === null, 'Missing calculation inputs are never silently replaced by zero.');
    }
    $precision = $monthly->calculate('0', '0.000001', '0.000001', '0.000001');
    $check($precision['rm'] === '0.000002' && bccomp($precision['end_stock'], bcmul('0.000001', '0.000001', 12), 12) >= 0, 'Decimal rounding cannot undershoot the minimum target.');

    $monthlyFields = ['source' => 'IMPORT', 'part_no_erp' => 'SYNTH-RM-MAT', 'part_no_fg_erp' => 'SYNTH-RM-FG-A',
        'part_name' => 'Synthetic RM material', 'unit' => 'PCS', 'use' => '2', 'category' => 'RM BOLT', 'supplier_raw' => 'SUP-A', 'snp' => 25, 'price' => 0];
    $saveMonthlyBom = fn ($data) => app(BomManagementService::class)->save($data, app(BomMasterService::class)->revision());
    $primaryMonthlyBom = $saveMonthlyBom($monthlyFields);
    $saveMonthlyBom([...$monthlyFields, 'part_no_fg_erp' => 'SYNTH-RM-FG-B', 'supplier_raw' => 'SUP-B', 'use' => 1]);
    $saveMonthlyBom([...$monthlyFields, 'supplier_raw' => 'SUP-KG', 'unit' => 'KG', 'use' => 1, 'category' => 'RM NUT']);
    $months = ['2038-12-01', '2039-01-01', '2039-02-01', '2039-03-01', '2039-04-01'];
    $source = $workbook([...array_keys(ExcelHeaderMapper::SO), ...$months], [
        ['RM-CUST', 'RM customer', 'A', 'Model', 'RM', 'Part', 'SYNTH-RM-FG-A', 50, 60, 20, 0, 10],
        ['RM-CUST', 'RM customer', 'B', 'Model', 'RM', 'Part', 'SYNTH-RM-FG-B', 0, 0, 0, 0, 0],
    ]);
    $monthlyBatch = app(ImportService::class)->preview('SO', ['mode' => 'continue', 'base_month' => '2038-12', 'end_month' => '2039-04'], $source);
    $check($monthlyBatch->status === 'preview', 'Synthetic monthly SO must preview successfully.');
    app(ImportService::class)->commit($monthlyBatch);
    $monthlyPeriods = PlanningPeriod::whereIn('month', $months)->orderBy('month')->get()->values();
    [$mDec, $mJan, $mFeb, $mMar, $mApr] = $monthlyPeriods->all();
    $pcsKey = $monthly->key('SYNTH-RM-MAT', 'PCS');
    $kgKey = $monthly->key('SYNTH-RM-MAT', 'KG');
    $monthlyRow = fn ($period, $key = null) => $monthly->monthlyRows($period, 'SYNTH-RM-MAT')->firstWhere('material_key', $key ?? $pcsKey);
    $payload = fn ($data) => ['revision' => ImportCalculationState::current()->revision, 'planning_revision' => PlanningState::current()->revision, ...$data];
    $bolt = Category::where('name', 'RM BOLT')->firstOrFail();
    $nut = Category::where('name', 'RM NUT')->firstOrFail();
    $targetPayload = fn ($boltLevel = '1,5') => $payload(['period' => $mDec->id, 'targets' => [$bolt->id => $boltLevel, $nut->id => '2']]);
    $targetResponse = $http('PUT', '/calculation-import/targets', $targetPayload());
    $check($targetResponse->getStatusCode() === 302 && ImportCalculationTarget::where('category_id', $bolt->id)->value('target_level') === '1.500000', 'Targets accept decimal comma and are saved separately for each category.');
    $check($monthlyRow($mDec)['forecast'] === '100.000000' && $monthlyRow($mDec)['next_forecast'] === '120.000000', 'Import forecast is accumulated SO times USE across FG and suppliers.');
    $check($monthly->monthlyRows($mDec, 'SYNTH-RM-MAT')->count() === 2 && $monthlyRow($mDec)['rm'] === null, 'Each ERP/unit has one stock row and awaits its opening stock.');
    $indexMonthly = $http('GET', '/calculation-import', ['period' => $mDec->id, 'q' => 'SYNTH-RM-MAT']);
    $check($indexMonthly->getStatusCode() === 200 && str_contains($indexMonthly->getContent(), 'RM Dec-2038') &&
        str_contains($indexMonthly->getContent(), 'FORECAST Jan-2039'), 'Selecting a month updates RM and forecast headers across a year boundary.');
    $check($http('GET', '/calculation-import/targets', ['period' => $mDec->id])->getStatusCode() === 200 &&
        $http('GET', '/calculation-import/'.$pcsKey.'/edit', ['period' => $mDec->id])->getStatusCode() === 200, 'Target and opening-stock forms render for import managers.');
    $janSeed = $http('POST', '/calculation-import', $payload(['period' => $mJan->id, 'material_key' => $pcsKey, 'opening_stock' => 777]));
    $check($janSeed->getStatusCode() === 302 && $monthlyRow($mJan)['opening_stock'] === '777.000000', 'A first calculation month can be initialized manually.');
    $planningBeforeStock = PlanningState::current()->revision;
    $stockResponse = $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 50]));
    $check($stockResponse->getStatusCode() === 302 && str_contains($stockResponse->headers->get('Location'), 'period='.$mDec->id), 'Opening stock saves and returns to the selected month.');
    $decRow = $monthlyRow($mDec);
    $janRow = $monthlyRow($mJan);
    $check($decRow['rm'] === '230.000000' && $decRow['end_stock'] === '180.000000' && $decRow['stock_level'] === '1.500000', 'The monthly table computes the requested RM, end stock and level.');
    $check($janRow['opening_auto'] && $janRow['opening_stock'] === '180.000000' && $janRow['rm'] === '0.000000' && $janRow['end_stock'] === '60.000000', 'January automatically carries December end stock and respects nonnegative RM.');
    $check($janRow['manual_opening'] === '777.000000' && ImportCalculationOpening::where('planning_period_id', $mJan->id)->value('opening_stock') === '777.000000', 'Derived carry-over does not overwrite a stored manual fallback.');
    $check(PlanningState::current()->revision === $planningBeforeStock, 'Stock/configuration revisions do not invalidate unrelated SO previews.');
    $febRow = $monthlyRow($mFeb);
    $marRow = $monthlyRow($mMar);
    $check($febRow['end_stock'] === '20.000000' && $febRow['stock_level'] === null && $marRow['opening_stock'] === '20.000000' && $marRow['rm'] === '10.000000', 'An explicit zero forecast keeps the stock chain valid without dividing by zero.');
    $check($monthlyRow($mApr)['next_forecast'] === null && $monthlyRow($mApr)['rm'] === null, 'The last forecast month is not treated as having a zero following forecast.');
    $autoRevision = ImportCalculationState::current()->revision;
    $override = $http('POST', '/calculation-import', $payload(['period' => $mJan->id, 'material_key' => $pcsKey, 'opening_stock' => 999]));
    $check($override->getStatusCode() === 422 && ImportCalculationState::current()->revision === $autoRevision, 'Automatic opening stock cannot be overridden by a crafted request.');
    $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 500]));
    $check($monthlyRow($mDec)['rm'] === '0.000000' && $monthlyRow($mJan)['opening_stock'] === '400.000000', 'Editing an initial stock recalculates following months immediately.');
    $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 50]));
    $kgResponse = $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $kgKey, 'opening_stock' => 10]));
    $check($kgResponse->getStatusCode() === 302 && $monthlyRow($mDec, $kgKey)['target_level'] === '2.000000' &&
        $monthlyRow($mDec, $kgKey)['rm'] === '160.000000' && $monthlyRow($mDec)['rm'] === '230.000000', 'Different units and category targets have independent stocks and RM.');
    $http('PUT', '/calculation-import/targets', $targetPayload('2'));
    $check($monthlyRow($mDec)['rm'] === '290.000000' && $monthlyRow($mDec)['stock_level'] === '2.000000', 'Changing a category target refreshes the monthly plan.');
    $http('PUT', '/calculation-import/targets', $targetPayload());

    $commaStock = $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => '50,5']));
    $check($commaStock->getStatusCode() === 302 && $monthlyRow($mDec)['rm'] === '229.500000', 'Opening stock accepts a decimal comma without losing precision.');
    $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 0]));
    $check($monthlyRow($mDec)['opening_stock'] === '0.000000' && $monthlyRow($mDec)['rm'] === '280.000000', 'Explicit zero stock remains a valid opening input.');
    $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 50]));
    $beforeSoChange = $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 999]);
    $reviseMonthlyForecast = function ($quantity) use ($workbook) {
        $path = $workbook([...array_keys(ExcelHeaderMapper::SO), '2039-01-01'], [
            ['RM-CUST', 'RM customer', 'A', 'Model', 'RM', 'Part', 'SYNTH-RM-FG-A', $quantity],
        ]);
        $batch = app(ImportService::class)->preview('SO', ['mode' => 'upsert', 'base_month' => '2039-01', 'end_month' => '2039-01'], $path);
        app(ImportService::class)->commit($batch);
    };
    $reviseMonthlyForecast(70);
    $check($monthlyRow($mDec)['rm'] === '260.000000' && $monthlyRow($mDec)['end_stock'] === '210.000000' &&
        $monthlyRow($mJan)['opening_stock'] === '210.000000', 'A revised next-month forecast updates RM and the carry-over chain.');
    $check($http('POST', '/calculation-import', $beforeSoChange)->getStatusCode() === 422, 'An SO revision invalidates an old stock-input form.');
    $reviseMonthlyForecast(60);
    $changedMonthlyBom = $saveMonthlyBom([...$monthlyFields, 'bom_id' => $primaryMonthlyBom->id, 'use' => 3]);
    $check($monthlyRow($mDec)['forecast'] === '150.000000' && $monthlyRow($mDec)['rm'] === '370.000000', 'Changing BOM USE recalculates import forecast and RM.');
    $saveMonthlyBom([...$monthlyFields, 'bom_id' => $changedMonthlyBom->id]);

    DB::beginTransaction();
    try {
        SalesOrderQuantity::current()->where('planning_period_id', $mFeb->id)->whereHas('row', fn ($q) => $q->whereIn('erp_no', ['SYNTH-RM-FG-A', 'SYNTH-RM-FG-B']))->delete();
        $check(! $monthlyRow($mMar)['opening_auto'] && $monthlyRow($mMar)['rm'] === null, 'A missing calendar month is not skipped when carrying stock forward.');
    } finally {
        DB::rollBack();
    }

    $saveMonthlyBom([...$monthlyFields, 'part_no_erp' => 'SYNTH-RM-CONFLICT', 'part_no_fg_erp' => 'SYNTH-RM-FG-A']);
    $saveMonthlyBom([...$monthlyFields, 'part_no_erp' => 'SYNTH-RM-CONFLICT', 'part_no_fg_erp' => 'SYNTH-RM-FG-B', 'category' => 'RM NUT']);
    $conflictRow = $monthly->monthlyRows($mDec, 'SYNTH-RM-CONFLICT')->first();
    $check($conflictRow['target_level'] === null && $conflictRow['target_error'] !== null, 'Conflicting category targets are never selected silently.');
    $staleOpening = $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 51]);
    $http('PUT', '/calculation-import/targets', $targetPayload());
    $check($http('POST', '/calculation-import', $staleOpening)->getStatusCode() === 422 && $monthlyRow($mDec)['manual_opening'] === '50.000000', 'A stale stock form cannot overwrite a newer calculation setting.');
    $staleCategory = $targetPayload();
    app(CategoryManagementService::class)->save(['name' => 'RM EXTRA']);
    $check($http('PUT', '/calculation-import/targets', $staleCategory)->getStatusCode() === 422, 'Category changes invalidate open target forms.');
    foreach (['-1', '1e2', '1.2,3', '1.1234567'] as $badQuantity) {
        $check($http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => $badQuantity]))->getStatusCode() === 422, 'Malformed or negative opening stock is rejected.');
        $check($http('PUT', '/calculation-import/targets', $targetPayload($badQuantity))->getStatusCode() === 422, 'Malformed or negative target levels are rejected.');
    }
    $check($http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => str_repeat('f', 64), 'opening_stock' => 0]))->getStatusCode() === 422, 'A material outside active IMPORT BOM cannot receive opening stock.');
    $check($http('GET', '/calculation-import', ['period' => 999999])->getStatusCode() === 422, 'An unknown forecast month is rejected.');
    $stockAudit = $app->make(AuditLogService::class);
    $revisionBeforeFailure = ImportCalculationState::current()->revision;
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'calculation.import.opening') {
                throw new RuntimeException('Simulated audit failure');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    try {
        $failed = false;
        try {
            app(ImportCalculationService::class)->saveOpening($payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 999]));
        } catch (RuntimeException $e) {
            $failed = true;
        }
        $check($failed && ImportCalculationState::current()->revision === $revisionBeforeFailure && $monthlyRow($mDec)['manual_opening'] === '50.000000', 'Audit failure rolls back opening stock and revision together.');
    } finally {
        $app->instance(AuditLogService::class, $stockAudit);
    }

    $monthlyExport = $http('GET', '/calculation-import', ['period' => $mDec->id, 'q' => 'SYNTH-RM-MAT', 'export' => 1]);
    ob_start();
    $monthlyExport->sendContent();
    $monthlyBinary = ob_get_clean();
    $monthlyExportPath = $temp.'/rm-monthly.xlsx';
    file_put_contents($monthlyExportPath, $monthlyBinary);
    $monthlyBook = IOFactory::load($monthlyExportPath);
    $monthlySheet = $monthlyBook->getActiveSheet();
    $check($monthlyExport->getStatusCode() === 200 && $monthlySheet->getCell('L1')->getValue() === 'RM Dec-2038' &&
        $monthlySheet->getCell('P1')->getValue() === 'FORECAST Jan-2039', 'Excel headers follow the selected calendar month.');
    $pcsExportRow = null;
    for ($i = 2; $i <= $monthlySheet->getHighestRow(); $i++) {
        if ($monthlySheet->getCell('I'.$i)->getValue() === 'PCS') {
            $pcsExportRow = $i;
        }
    }
    $check($monthlySheet->getHighestRow() === 3 && $monthlySheet->getCell('L'.$pcsExportRow)->getValue() == 230 &&
        $monthlySheet->getCell('N'.$pcsExportRow)->getValue() == 180 && $monthlySheet->getCell('O'.$pcsExportRow)->getValue() == 1.5, 'Export contains one RM per ERP/unit with numeric calculation results.');
    $check($monthlySheet->getCell('J'.$pcsExportRow)->getDataType() === 'n' && $monthlySheet->getCell('J'.$pcsExportRow)->getValue() == 0, 'A single zero price remains numeric in the monthly export.');
    $monthlyBook->disconnectWorksheets();
    $check(AuditLog::where('action', 'calculation.import.opening')->exists() && AuditLog::where('action', 'calculation.import.targets')->exists(), 'Opening stocks and category targets are audited.');
    auth()->guard('web')->setUser($viewer);
    $check($http('GET', '/calculation-import', ['period' => $mDec->id])->getStatusCode() === 200, 'Viewers can read monthly calculations.');
    foreach ([
        ['GET', '/calculation-import/targets', []],
        ['GET', '/calculation-import/'.$pcsKey.'/edit', ['period' => $mDec->id]],
        ['POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => 10])],
        ['PUT', '/calculation-import/targets', $targetPayload()],
    ] as [$method, $uri, $data]) {
        $check($http($method, $uri, $data)->getStatusCode() === 403, 'Only import managers may change opening stock and targets.');
    }
    auth()->guard('web')->setUser($user->fresh());
    $http('POST', '/calculation-import', $payload(['period' => $mDec->id, 'material_key' => $pcsKey, 'opening_stock' => null]));
    $check($monthlyRow($mDec)['rm'] === null && ! $monthlyRow($mJan)['opening_auto'] && $monthlyRow($mJan)['opening_stock'] === '777.000000', 'Clearing an opening restores a stored manual fallback without inventing carry-over.');
} finally {
    DB::rollBack();
    auth()->guard('web')->setUser($user->fresh());
}
