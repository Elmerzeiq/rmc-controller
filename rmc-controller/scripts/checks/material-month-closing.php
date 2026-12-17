<?php

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\A3WarehouseStock;
use App\Models\A3WarehouseTransfer;
use App\Models\BomMaster;
use App\Models\ImportCalculationInput;
use App\Models\MaterialMonthClosing;
use App\Models\MaterialMonthClosingLine;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\SalesOrderQuantity;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3OutImportService;
use App\Services\A3ReportService;
use App\Services\A3ScheduleReceiptImportService;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationLevelImportService;
use App\Services\ImportCalculationService;
use App\Services\ImportService;
use App\Services\MaterialMonthClosingService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Uses only the parent runner's private SQLite database and temporary workbook directory.
DB::beginTransaction();
$closingOldNow = Carbon::getTestNow();
try {
    Carbon::setTestNow(Carbon::parse('2068-12-01 08:00:00', config('app.timezone')));
    auth()->guard('web')->setUser($user->fresh());
    $ci = app(ImportCalculationService::class);
    $closer = app(MaterialMonthClosingService::class);
    $a3 = app(A3ReportService::class);
    $expectClosingRejected = function (callable $action, string $message) use ($check) {
        try {
            $action();
        } catch (ValidationException) {
            $check(true, $message);

            return;
        }
        throw new RuntimeException($message);
    };
    $boms = collect();
    for ($index = 0; $index < 22; $index++) {
        $boms->push(app(BomManagementService::class)->save(completeBomFixture([
            'part_no_fg_erp' => 'CLOSE-FG', 'part_no_erp' => sprintf('CLOSE-%02d', $index),
            'source' => 'IMPORT', 'unit' => 'PCS', 'snp' => 100, 'use' => 1,
        ]), app(BomMasterService::class)->revision()));
    }
    foreach ([['IMPORT', 'KG'], ['LOCAL', 'PCS']] as [$source, $unit]) {
        $boms->push(app(BomManagementService::class)->save(completeBomFixture([
            'part_no_fg_erp' => 'CLOSE-FG', 'part_no_erp' => 'CLOSE-00',
            'source' => $source, 'unit' => $unit, 'supplier_raw' => 'CLOSE-UNIT-SUP', 'snp' => 100, 'use' => 1,
        ]), app(BomMasterService::class)->revision()));
    }
    $sourceFile = $workbook([...array_keys(ExcelHeaderMapper::SO), '2068-11', '2068-12', '2069-01', '2069-02'], [
        ['CLOSE-CUST', 'Closing customer', 'A', 'Model', 'CLOSE', 'Part', 'CLOSE-FG', 1000, 1000, 800, 800],
    ]);
    $batch = app(ImportService::class)->preview('SO', ['mode' => 'continue', 'base_month' => '2068-11', 'end_month' => '2069-02'], $sourceFile);
    app(ImportService::class)->commit($batch);
    [$nov, $dec, $jan] = PlanningPeriod::whereIn('month', ['2068-11-01', '2068-12-01', '2069-01-01'])->orderBy('month')->get()->all();
    foreach ($boms as $bom) {
        ImportCalculationInput::create(['month' => '2068-11-01',
            'material_key' => $ci->key($bom->part_no_erp, $bom->unit, $bom->source),
            'part_no_erp' => $bom->part_no_erp, 'unit' => $bom->unit, 'opening_stock' => '1000', 'target_level' => '1.5']);
        foreach (['2068-12-01', '2069-01-01'] as $targetMonth) {
            ImportCalculationInput::create(['month' => $targetMonth,
                'material_key' => $ci->key($bom->part_no_erp, $bom->unit, $bom->source),
                'part_no_erp' => $bom->part_no_erp, 'unit' => $bom->unit, 'target_level' => '1.5']);
        }
    }
    $ci->refreshPlans();
    $key = $ci->key('CLOSE-00', 'PCS');
    $kgKey = $ci->key('CLOSE-00', 'KG');
    $localKey = $ci->key('CLOSE-00', 'PCS', 'LOCAL');
    $missingKey = $ci->key('CLOSE-21', 'PCS');
    $novData = $a3->report($nov, null);
    $report = $novData['report'];
    foreach ($novData['rows'] as $row) {
        if ($row['line']->material_key !== $missingKey) {
            $row['line']->update(['beginning_stock' => str_starts_with($row['line']->part_no_erp, 'CLOSE-') ? '1000' : '0']);
        }
    }
    $line = $report->lines()->where('material_key', $key)->firstOrFail();
    $missingLine = $report->lines()->where('material_key', $missingKey)->firstOrFail();
    $workDate = CarbonImmutable::parse('2068-11-01')->next('Monday')->format('Y-m-d');
    $out = A3DailyValue::create(['a3_report_line_id' => $line->id, 'date' => $workDate,
        'type' => 'actual_out', 'quantity' => '300', 'created_by' => $user->id]);
    $schedule = A3DailyValue::create(['a3_report_line_id' => $line->id, 'date' => $workDate,
        'type' => 'schedule_receipt', 'quantity' => '500', 'reference' => 'CLOSE-INVOICE', 'created_by' => $user->id]);

    $preview = $closer->preview($nov, 'IMPORT');
    $check($preview['rows']->count() === $ci->materials(null, 'IMPORT')->count() && $preview['rows']->count() > 20,
        'Closing covers every material in the selected SOURCE, beyond one table page.');
    $check($preview['errors'] !== [] && $preview['rows']->firstWhere('material.material_key', $missingKey)['error'] !== null,
        'A missing balance outside the first 20 fixture rows prevents closing.');
    $expectClosingRejected(fn () => $closer->close($nov, 'IMPORT', $preview['token'], 'Incomplete'), 'Missing beginning cannot close as zero.');
    $missingLine->update(['beginning_stock' => '0']);
    $additionalWarehouse = Warehouse::create([
        'code' => 'CLOSE-B', 'name' => 'Closing Warehouse B', 'is_active' => true,
    ]);
    $preview = $closer->preview($nov, 'IMPORT');
    $check($preview['errors'] !== [] && $preview['rows']->firstWhere('material.material_key', $key)['error'] !== null,
        'An active warehouse without A3 balances prevents closing.');
    foreach ($report->lines()->get() as $warehouseLine) {
        A3WarehouseStock::create([
            'a3_report_line_id' => $warehouseLine->id,
            'warehouse_id' => $additionalWarehouse->id,
            'beginning_stock' => '0',
        ]);
    }
    $preview = $closer->preview($nov, 'IMPORT');
    $check($preview['errors'] === [] && $preview['rows']->firstWhere('material.material_key', $missingKey)['actual_stock'] === '0.000000',
        'A verified zero stock is valid for each active warehouse.');
    $main = $preview['rows']->firstWhere('material.material_key', $key);
    $check($main['actual_stock'] === '700.000000' && $main['calculation']['actual_stock_level'] === '0.700000'
        && $main['calculation']['stock_end'] === '1500.000000' && $main['variance'] === '-800.000000',
        'Preview uses end-of-month actual transactions, excludes schedules and preserves projected levels.');
    DB::beginTransaction();
    try {
        A3DailyValue::create(['a3_report_line_id' => $line->id, 'date' => CarbonImmutable::parse($workDate)->addDay()->format('Y-m-d'),
            'type' => 'actual_out', 'quantity' => '1000', 'created_by' => $user->id]);
        A3DailyValue::create(['a3_report_line_id' => $line->id, 'date' => CarbonImmutable::parse($workDate)->addDays(2)->format('Y-m-d'),
            'type' => 'actual_receipt', 'quantity' => '500', 'created_by' => $user->id]);
        $invalid = $closer->preview($nov, 'IMPORT');
        $check($invalid['rows']->firstWhere('material.material_key', $key)['actual_stock'] === '200.000000'
            && $invalid['errors'] !== [], 'A positive closing balance cannot hide a negative daily balance.');
    } finally {
        DB::rollBack();
    }
    $out->update(['quantity' => '301']);
    $expectClosingRejected(fn () => $closer->close($nov, 'IMPORT', $preview['token'], 'Stale'), 'Changed stock invalidates the preview.');
    $out->update(['quantity' => '300']);
    $preview = $closer->preview($nov, 'IMPORT');
    Carbon::setTestNow(Carbon::parse('2068-12-01 08:31:00', config('app.timezone')));
    $expectClosingRejected(fn () => $closer->close($nov, 'IMPORT', $preview['token'], 'Expired'), 'Previews expire after 30 minutes.');
    Carbon::setTestNow(Carbon::parse('2068-11-30 23:59:00', config('app.timezone')));
    $check($closer->preview($nov, 'IMPORT')['errors'] !== [], 'The final day must finish before closing.');
    Carbon::setTestNow(Carbon::parse('2068-12-01 08:00:00', config('app.timezone')));

    $revision = PlanningState::current()->revision;
    $preview = $closer->preview($nov, 'IMPORT');
    $failingCloser = new MaterialMonthClosingService($ci, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): \App\Models\AuditLog
        {
            throw new RuntimeException('Synthetic closing audit failure.');
        }
    });
    try {
        $failingCloser->close($nov, 'IMPORT', $preview['token'], 'Rollback test');
        throw new LogicException('Synthetic failure did not fire.');
    } catch (RuntimeException $exception) {
        $check($exception->getMessage() === 'Synthetic closing audit failure.', 'Audit failure is surfaced.');
    }
    $check(MaterialMonthClosing::count() === 0 && MaterialMonthClosingLine::count() === 0
        && PlanningState::current()->revision === $revision, 'A failed close rolls back snapshots and planning revision atomically.');

    $closing = $closer->close($nov, 'IMPORT', $preview['token'], 'Pemakaian aktual lebih rendah; stok fisik sudah diperiksa.');
    $check($closing->lines()->count() === $preview['rows']->count() && PlanningState::current()->revision === $revision + 1,
        'Closing persists every snapshot and invalidates stale planning previews.');
    $expectClosingRejected(fn () => $closer->close($nov, 'IMPORT', $preview['token'], 'Duplicate'), 'A month cannot close twice.');
    $novRow = $ci->rows($nov, 'CLOSE-00')->firstWhere('material_key', $key);
    $decRow = $ci->rows($dec, 'CLOSE-00')->firstWhere('material_key', $key);
    $localRow = $ci->rows($dec, 'CLOSE-00', null, 'LOCAL')->firstWhere('material_key', $localKey);
    $kgRow = $ci->rows($dec, 'CLOSE-00')->firstWhere('material_key', $kgKey);
    $check($novRow['stock_end'] === '1500.000000' && $novRow['stock_level'] === '1.500000'
        && $novRow['actual_stock_level'] === '0.700000' && $novRow['closed_id'] === $closing->id,
        'Closed month keeps the original estimate and both stock levels.');
    $check($decRow['opening_stock'] === '700.000000' && $decRow['opening_from_actual']
        && $decRow['plan'] === '1500' && $decRow['stock_end'] === '1200.000000' && $decRow['stock_level'] === '1.500000',
        'Following month recalculates PO, estimate and level from verified actual stock with SNP rounding.');
    $check($localRow['opening_stock'] === '1500.000000' && ! $localRow['opening_from_actual']
        && $kgRow['opening_stock'] === '1000.000000', 'SOURCE and UNIT balances remain independent.');

    DB::beginTransaction();
    try {
        SalesOrderQuantity::current()->whereIn('planning_period_id', [$nov->id, $dec->id])->update(['quantity' => '2500']);
        $frozen = $ci->rows($nov, 'CLOSE-00')->firstWhere('material_key', $key);
        $check($frozen['forecast'] === '1000.000000' && $frozen['next_forecast'] === '1000.000000'
            && $frozen['stock_end'] === '1500.000000' && $frozen['actual_stock_level'] === '0.700000',
            'Revised SO forecasts cannot change a closed estimate or its actual-level denominator.');
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $localPreview = $closer->preview($nov, 'LOCAL');
        $closer->close($nov, 'LOCAL', $localPreview['token'], 'LOCAL checked independently.');
        $check(MaterialMonthClosing::closed()->whereDate('month', '2068-11-01')->count() === 2
            && $ci->rows($dec, 'CLOSE-00', null, 'LOCAL')->firstWhere('material_key', $localKey)['opening_stock'] === '1000.000000',
            'IMPORT and LOCAL can close independently in the same month.');
    } finally {
        DB::rollBack();
    }
    $newBom = app(BomManagementService::class)->save(completeBomFixture([
        'part_no_fg_erp' => 'CLOSE-FG', 'part_no_erp' => 'CLOSE-NEW', 'source' => 'IMPORT',
    ]), app(BomMasterService::class)->revision());
    $newKey = $ci->key('CLOSE-NEW', 'PCS');
    $expectClosingRejected(fn () => ImportCalculationInput::create(['month' => '2068-11-01', 'material_key' => $newKey,
        'part_no_erp' => 'CLOSE-NEW', 'unit' => 'PCS', 'target_level' => '1']),
        'New BOM materials cannot insert inputs into an already closed SOURCE.');
    $check(! $ci->materialsForPeriod($nov, null, 'IMPORT')->contains('material_key', $newKey),
        'The closed material roster stays frozen when new BOM materials are added.');
    $newBom->update(['is_active' => false]);

    $expectClosingRejected(fn () => $out->fresh()->update(['quantity' => '400']), 'Closed Actual Out is protected.');
    $expectClosingRejected(fn () => $out->fresh()->delete(), 'Closed transactions cannot be deleted.');
    $expectClosingRejected(fn () => $line->fresh()->update(['beginning_stock' => '999']), 'Closed Beginning is protected.');
    $warehouseId = Warehouse::where('code', 'UTAMA')->value('id');
    $warehouseStock = $line->warehouseStocks()->where('warehouse_id', $warehouseId)->firstOrFail();
    $expectClosingRejected(fn () => $warehouseStock->update(['beginning_stock' => '999']),
        'Closed warehouse Beginning is protected.');
    $expectClosingRejected(fn () => A3WarehouseTransfer::create([
        'a3_report_line_id' => $line->id,
        'date' => $workDate,
        'from_warehouse_id' => $warehouseId,
        'to_warehouse_id' => $warehouseId,
        'quantity' => '1',
    ]), 'Transfers cannot be added to a closed month.');
    $expectClosingRejected(fn () => ImportCalculationInput::where('material_key', $key)->firstOrFail()->update(['target_level' => '2']),
        'Closed calculation input is protected.');
    $expectClosingRejected(fn () => A3Holiday::create(['date' => '2068-11-02', 'name' => 'Closed calendar']),
        'Closed shared calendars are protected.');

    $closedEdit = $http('GET', '/calculation-import/'.$key.'/edit', ['period' => $nov->id, 'source' => 'IMPORT']);
    $closedWrite = $http('POST', route('calculation-import.store'), [
        'period' => $nov->id, 'source' => 'IMPORT', 'material_key' => $key,
        'revision' => $ci->revision(), 'planning_revision' => PlanningState::current()->revision, 'target_level' => '2',
    ]);
    $check($closedEdit->getStatusCode() === 200 &&
        ! str_contains($closedEdit->getContent(), 'name="target_level"') &&
        $closedWrite->getStatusCode() === 422 && isset(json_decode($closedWrite->getContent(), true)['errors']['closing']),
        'The manual target editor and backend both enforce month closing.');

    $targetFile = $workbook(['SOURCE', 'PART NO ERP', 'UNIT', '2068-11'], [
        ['LOCAL', 'CLOSE-00', 'PCS', '2'], ['IMPORT', 'CLOSE-00', 'PCS', '2'],
    ]);
    $targetImport = app(ImportCalculationLevelImportService::class)->preview($targetFile, [
        'period' => $nov->id, 'through' => $nov->id, 'source' => null,
    ]);
    $expectClosingRejected(fn () => app(ImportCalculationLevelImportService::class)->commit($targetImport),
        'Target imports cannot modify a closed month.');
    $check(ImportCalculationInput::where('material_key', $localKey)->firstOrFail()->target_level === '1.500000',
        'A mixed-source import rolls back earlier open-source rows if a later closed row fails.');

    $outFile = $workbook(['SOURCE', 'PART NO ERP', 'UNIT', 'QTY KELUAR'], [['IMPORT', 'CLOSE-00', 'PCS', '400']]);
    $outImport = app(A3OutImportService::class)->preview($outFile, ['date' => $workDate, 'source' => 'IMPORT']);
    $expectClosingRejected(fn () => app(A3OutImportService::class)->commit($outImport), 'Actual Out import cannot overwrite closed stock.');
    $check($out->fresh()->quantity === '300.000000', 'Rejected Actual Out import preserves the original transaction.');

    $nextA3 = $a3->report($dec, 'IMPORT');
    $nextLine = $nextA3['rows']->firstWhere('line.material_key', $key)['line'];
    $nextWorkDate = CarbonImmutable::parse('2068-12-01')->next('Monday')->format('Y-m-d');
    $expectClosingRejected(fn () => $schedule->fresh()->update([
        'a3_report_line_id' => $nextLine->id, 'date' => $nextWorkDate,
    ]), 'Moving a transaction to an open month cannot bypass the closed original month.');
    $scheduleFile = $workbook(['SOURCE', 'PART NO ERP', 'UNIT', 'QTY SCHEDULE RECEIPT', 'NO INVOICE'], [
        ['IMPORT', 'CLOSE-00', 'PCS', '600', 'CLOSE-INVOICE'],
    ]);
    $scheduleImport = app(A3ScheduleReceiptImportService::class)->preview($scheduleFile, ['date' => $nextWorkDate]);
    $check($scheduleImport->status === 'invalid', 'Schedule preview flags an invoice being moved from a closed month.');
    $expectClosingRejected(fn () => app(A3ScheduleReceiptImportService::class)->commit($scheduleImport),
        'Schedule import cannot move an invoice out of a closed month.');
    $check($schedule->fresh()->a3_report_line_id === $line->id && $schedule->fresh()->quantity === '500.000000',
        'Rejected schedule movement preserves the original closed invoice.');

    $boms->first()->update(['is_active' => false, 'snp' => '999']);
    $historical = $ci->rows($nov, 'CLOSE-00')->firstWhere('material_key', $key);
    $check($historical !== null && $historical['snp'] === '100.000000' && $historical['stock_end'] === '1500.000000',
        'Closed material and its SNP remain visible after BOM deactivation.');
    $beforeRead = $line->fresh()->toArray();
    $a3->report($nov, 'IMPORT');
    $check($line->fresh()->toArray() === $beforeRead, 'Reading a closed A3 report never refreshes its persisted material fields.');
    $boms->first()->update(['is_active' => true, 'snp' => '100']);
    ImportCalculationInput::where('material_key', $key)->firstOrFail();
    $decInput = ImportCalculationInput::updateOrCreate(['month' => '2068-12-01', 'material_key' => $key],
        ['part_no_erp' => 'CLOSE-00', 'unit' => 'PCS', 'target_level' => '2']);
    $ci->refreshPlans();
    $check($ci->rows($nov, 'CLOSE-00')->firstWhere('material_key', $key)['target_level'] === '1.500000'
        && $ci->rows($dec, 'CLOSE-00')->firstWhere('material_key', $key)['target_level'] === '2.000000',
        'Future target changes do not alter the closed month.');
    $decInput->update(['target_level' => null]);
    $ci->refreshPlans();
    $withoutTarget = $ci->rows($dec, 'CLOSE-00')->firstWhere('material_key', $key);
    $check($withoutTarget['opening_stock'] === '700.000000' && $withoutTarget['target_level'] === null
        && $withoutTarget['target_month'] === null && $withoutTarget['plan'] === null,
        'A closed month carries verified stock, but its snapshot target is never inherited by an unfilled next month.');

    $page = $http('GET', '/calculation-import/month-closing', ['period' => $nov->id, 'source' => 'IMPORT']);
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'Buka kembali bulan')
        && str_contains($page->getContent(), 'Riwayat penutupan'), 'Managers can inspect closed snapshots and reopening controls.');
    DB::beginTransaction();
    try {
        $closing->lines()->where('material_key', $key)->update(['actual_stock' => '700.4']);
        $fractionalPage = $http('GET', '/calculation-import/month-closing', ['period' => $nov->id, 'source' => 'IMPORT']);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$fractionalPage->getContent());
        $onHandCells = (new DOMXPath($dom))->query('//table//tr[td[1]="CLOSE-00" and td[2]="PCS"]/td[4]');
        $check($onHandCells->length === 2
            && trim($onHandCells->item(0)->textContent) === '700'
            && trim($onHandCells->item(1)->textContent) === '700',
            'Month-closing preview and history display fractional On Hand as whole numbers.');
    } finally {
        DB::rollBack();
    }
    $table = $http('GET', '/calculation-import', ['period' => $dec->id, 'q' => 'CLOSE-00']);
    $check($table->getStatusCode() === 200 && str_contains($table->getContent(), 'Awal dari tutup bulan A3'),
        'Calculation Material identifies opening stock from closing.');
    $check($http('POST', '/calculation-import/month-closing', ['period' => $nov->id, 'source' => 'IMPORT',
        'reason' => 'Missing confirmation', 'token' => $closer->preview($nov, 'IMPORT')['token']])->getStatusCode() === 422,
        'Closing requires explicit confirmation.');
    $check($http('GET', '/calculation-import/month-closing', ['period' => $nov->id, 'source' => 'ALL'])->getStatusCode() === 422,
        'A combined or invalid SOURCE cannot be closed accidentally.');

    Carbon::setTestNow(Carbon::parse('2069-01-01 08:00:00', config('app.timezone')));
    $decData = $a3->report($dec, 'IMPORT');
    $check($decData['rows']->firstWhere('line.material_key', $key)['line']->beginning_stock === '700.000000',
        'A3 and Calculation Material share the actual opening in the next month.');
    $decPreview = $closer->preview($dec, 'IMPORT');
    $check($decPreview['errors'] === [], 'The next calendar month can close normally.');
    $second = $closer->close($dec, 'IMPORT', $decPreview['token'], 'Desember sudah diverifikasi.');
    $expectClosingRejected(fn () => $closer->reopen($nov, 'IMPORT', $closer->preview($nov, 'IMPORT')['token'], 'Wrong order'),
        'An earlier month cannot reopen while a later closing depends on it.');
    $closer->reopen($dec, 'IMPORT', $closer->preview($dec, 'IMPORT')['token'], 'Periksa ulang Desember.');
    $closer->reopen($nov, 'IMPORT', $closer->preview($nov, 'IMPORT')['token'], 'Koreksi pengeluaran November.');
    $check(MaterialMonthClosing::count() === 2 && MaterialMonthClosing::closed()->count() === 0,
        'Reopening preserves historical snapshots.');
    $out->fresh()->update(['quantity' => '400']);
    $check($ci->rows($dec, 'CLOSE-00')->firstWhere('material_key', $key)['opening_stock'] === '1500.000000',
        'Reopened projections return to estimates until the corrected month closes again.');
    $recloseResponse = $http('POST', '/calculation-import/month-closing', [
        'period' => $nov->id, 'source' => 'IMPORT', 'token' => $closer->preview($nov, 'IMPORT')['token'],
        'reason' => 'Saldo aktual dikoreksi menjadi 600.', 'confirmed' => '1',
    ]);
    $check($recloseResponse->getStatusCode() === 302, 'Confirmed close succeeds through the authenticated HTTP route.');
    $reclosed = MaterialMonthClosing::closed()->whereDate('month', '2068-11-01')->where('source', 'IMPORT')->firstOrFail();
    $check($reclosed->id !== $closing->id && $ci->rows($dec, 'CLOSE-00')->firstWhere('material_key', $key)['opening_stock'] === '600.000000'
        && $closing->lines()->where('material_key', $key)->firstOrFail()->actual_stock === '700.000000',
        'Reclosing creates a new audit cycle and carries corrected actual stock without changing old snapshots.');

    $viewer = User::create(['name' => 'Closing viewer', 'email' => 'closing-viewer@example.invalid',
        'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $viewer->roles()->attach(Role::where('name', 'Viewer')->firstOrFail());
    auth()->guard('web')->setUser($viewer->fresh());
    $check($http('GET', '/calculation-import/month-closing', ['period' => $nov->id, 'source' => 'IMPORT'])->getStatusCode() === 403
        && $http('POST', '/calculation-import/month-closing/reopen', [])->getStatusCode() === 403,
        'Viewers cannot close or reopen inventory months.');
} finally {
    DB::rollBack();
    Carbon::setTestNow($closingOldNow);
    auth()->guard('web')->setUser($user->fresh());
}
