<?php

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\AuditLog;
use App\Models\ImportBatch;
use App\Models\PlanningState;
use App\Models\Warehouse;
use App\Services\A3OutImportService;
use App\Services\A3ReportService;
use App\Services\AuditLogService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

DB::beginTransaction();
$a3OutClock = CarbonImmutable::getTestNow();
CarbonImmutable::setTestNow(CarbonImmutable::parse('2038-12-15 12:00:00', 'Asia/Jakarta'));
try {
    auth()->guard('web')->setUser($user->fresh());
    $saveCiBom([...$ciFields, 'part_no_erp' => '000123', 'supplier_raw' => 'OUT-CHECK', 'use' => 1]);
    $a3 = app(A3ReportService::class);
    $importsOut = app(A3OutImportService::class);
    $report = $a3->report($ciDec, null)['report'];
    $date = $ciDec->month->copy()->startOfMonth()->nextWeekday()->format('Y-m-d');
    $otherDate = CarbonImmutable::parse($date)->nextWeekday()->format('Y-m-d');
    $localKey = $ci->key('000-CI-MAT', 'PCS', 'LOCAL');
    $numericKey = $ci->key('000123', 'PCS');
    $untouchedKey = $ci->key('CI-UNUSED', 'PCS');
    $lines = $report->lines()->get()->keyBy('material_key');
    foreach ([$ciKey, $kgCiKey, $localKey, $numericKey, $untouchedKey] as $key) {
        $fresh = $report->fresh();
        $a3->saveMaterialSettings($fresh, ['revision' => $fresh->revision,
            'planning_revision' => PlanningState::current()->revision, 'line_id' => $lines[$key]->id,
            'beginning_stock' => '100', 'minimum_stock' => '0', 'maximum_stock' => null]);
    }
    $manualOut = function ($key, $type, $quantity, $day) use ($report, $a3, $lines) {
        $fresh = $report->fresh();
        $a3->saveDailyValue($fresh, ['revision' => $fresh->revision,
            'planning_revision' => PlanningState::current()->revision,
            'line_id' => $lines[$key]->id, 'date' => $day, 'type' => $type, 'quantity' => $quantity,
            'reference' => 'KEEP-REF', 'notes' => 'Keep existing metadata']);
    };
    $manualOut($ciKey, 'actual_receipt', '10', $date);
    $manualOut($ciKey, 'actual_out', '5', $date);
    $manualOut($ciKey, 'actual_out', '2', $otherDate);
    $manualOut($untouchedKey, 'actual_out', '6', $date);
    $a3->report($ciJan, null);
    $headers = ['SOURCE', 'PART NO ERP', 'UNIT', 'QTY KELUAR'];
    $file = $workbook($headers, [
        ['IMPORT', '000-CI-MAT', 'PCS', 20],
        ['LOCAL', '000-CI-MAT', 'PCS', 30],
        ['IMPORT', '000-CI-MAT', 'KG', 4],
        ['IMPORT', '000123', 'PCS', 9],
    ]);
    $uploadOut = function ($path, $payload, $filename = 'out.xlsx') use ($httpKernel, &$cookies) {
        return $httpKernel->handle(Request::create('/a3-report/import-out/preview', 'POST', $payload,
            $cookies, ['file' => new UploadedFile($path, $filename, null, null, true)],
            ['HTTP_ACCEPT' => 'application/json']));
    };
    $quantityOut = fn ($key, $day) => A3DailyValue::where('a3_report_line_id', $lines[$key]->id)
        ->whereDate('date', $day)->where('type', 'actual_out')->value('quantity');
    $operational = fn () => [
        A3DailyValue::orderBy('id')->get()->toJson(),
        A3ReportLine::orderBy('id')->get()->toJson(),
        A3Report::orderBy('id')->get()->toJson(),
    ];
    $check($http('GET', '/a3-report/import-out', ['source' => '', 'date' => $date])->getStatusCode() === 200,
        'Managers can open the daily multi-material upload form.');
    $template = $http('GET', '/a3-report/import-out/template');
    ob_start();
    $template->sendContent();
    $templateBytes = ob_get_clean();
    $templatePath = $temp.'/a3-out-template.xlsx';
    file_put_contents($templatePath, $templateBytes);
    $templateBook = IOFactory::load($templatePath);
    $check($template->getStatusCode() === 200 &&
        $templateBook->getActiveSheet()->rangeToArray('A1:D1')[0] === $headers &&
        $templateBook->getActiveSheet()->getHighestRow() === 1,
        'The downloadable Excel template has exact headers and no operational example rows.');
    $erpColumnStyle = $templateBook->getActiveSheet()->getColumnDimension('B')->getXfIndex();
    $check($erpColumnStyle !== null && $templateBook->getCellXfByIndex($erpColumnStyle)->getNumberFormat()->getFormatCode() === '@',
        'The blank ERP column is formatted as text so entering leading zeros in Excel preserves them.');
    $templateBook->disconnectWorksheets();
    $before = $operational();
    $response = $uploadOut($file, ['date' => $date, 'source' => '']);
    $batch = ImportBatch::where('type', A3OutImportService::TYPE)->latest('id')->firstOrFail();
    $check($response->getStatusCode() === 302 && $batch->status === 'preview' && $batch->valid_rows === 4 &&
        $operational() === $before, 'Preview accepts many materials and both SOURCE values for one day without operational writes.');
    $preview = $batch->rows()->where('line_number', 2)->first();
    $check($preview->differences['before'] === '5.000000' && $preview->differences['after'] === '20.000000' &&
        $preview->differences['stock_after'] === '90.000000',
        'Preview shows the replaced daily total and resulting stock on the selected date.');
    $check($batch->rows()->where('line_number', 5)->first()->normalized_values['part_no_erp'] === '000123' &&
        Storage::disk('local')->exists($batch->stored_path), 'ERP leading zeros and the original workbook are preserved.');
    $check($http('GET', '/a3-report/import-out/'.$batch->id)->getStatusCode() === 200 &&
        $http('GET', '/a3-report/import-out/'.$batch->id.'/source')->getStatusCode() === 200,
        'Managers can review their preview and download its original workbook.');
    $check($http('POST', '/a3-report/import-out/'.$batch->id.'/commit')->getStatusCode() === 422 &&
        $operational() === $before, 'Bulk writes require explicit confirmation.');

    $commit = $http('POST', '/a3-report/import-out/'.$batch->id.'/commit', ['confirmed' => '1']);
    $check($commit->getStatusCode() === 302 && $batch->fresh()->status === 'committed' &&
        $quantityOut($ciKey, $date) === '20.000000' && $quantityOut($localKey, $date) === '30.000000' &&
        $quantityOut($kgCiKey, $date) === '4.000000' && $quantityOut($numericKey, $date) === '9.000000',
        'Confirmation atomically replaces daily totals for multiple materials without mixing SOURCE or UNIT.');
    $check($quantityOut($ciKey, $otherDate) === '2.000000' && $quantityOut($untouchedKey, $date) === '6.000000' &&
        $lines[$ciKey]->dailyValues()->whereDate('date', $date)->where('type', 'actual_receipt')->value('quantity') === '10.000000',
        'Other dates, omitted materials and actual receipts remain unchanged.');
    $check($lines[$ciKey]->dailyValues()->whereDate('date', $date)->where('type', 'actual_out')->value('reference') === 'KEEP-REF',
        'Omitted optional metadata does not erase the existing reference.');
    $check($ciRow($ciDec)['actual_stock'] === '88.000000' &&
        $ciRow($ciDec)['actual_stock_level'] === bcdiv('88', '135', 6) &&
        A3Report::whereDate('month', '2039-01-01')->first()->lines()->where('material_key', $ciKey)->value('beginning_stock') === '88.000000',
        'The import updates actual level and following-month A3 beginning stock.');
    $saved = $operational();
    $check($http('POST', '/a3-report/import-out/'.$batch->id.'/commit', ['confirmed' => 1])->getStatusCode() === 302 &&
        $operational() === $saved, 'Replaying a committed confirmation cannot deduct stock twice.');
    $again = $importsOut->preview($file, ['date' => $date, 'source' => null]);
    $importsOut->commit($again);
    $check($operational() === $saved, 'Reimporting identical daily totals is idempotent.');

    foreach ([
        [['IMPORT', 'NO-MATERIAL', 'PCS', 1]],
        [['IMPORT', '000-CI-MAT', 'WRONG', 1]],
        [['IMPORT', '000-CI-MAT', 'PCS', -1]],
        [['IMPORT', '000-CI-MAT', 'PCS', null]],
        [['IMPORT', '000-CI-MAT', 'PCS', 1], ['IMPORT', '000-CI-MAT', 'PCS', 2]],
        [['IMPORT', '000-CI-MAT', 'PCS', 999], ['LOCAL', '000-CI-MAT', 'PCS', 1]],
    ] as $badRows) {
        $bad = $importsOut->preview($workbook($headers, $badRows), ['date' => $date, 'source' => null]);
        $check($bad->status === 'invalid', 'Invalid material, UNIT, quantity, duplicates or stock underflow block preview.');
        $reject(fn () => $importsOut->commit($bad), 'An invalid batch cannot save a valid subset.');
        $check($operational() === $saved, 'Rejected import leaves every operational value unchanged.');
    }
    $fractionalOut = $importsOut->preview($workbook($headers, [
        ['IMPORT', '000-CI-MAT', 'KG', '4,5'],
    ]), ['date' => $date, 'source' => null]);
    $check($fractionalOut->status === 'preview' &&
        $fractionalOut->rows()->firstOrFail()->normalized_values['quantity'] === '5.000000' &&
        $operational() === $saved,
        'Actual Out import rounds fractional quantities without writing during preview.');
    $mixedSource = $importsOut->preview($file, ['date' => $date, 'source' => 'IMPORT']);
    $check($mixedSource->status === 'invalid', 'A source-specific import rejects rows from the other SOURCE.');
    $batchCount = ImportBatch::count();
    $reject(fn () => $importsOut->preview($workbook(['SOURCE', 'PART NO ERP', 'UNIT'], [['IMPORT', '000-CI-MAT', 'PCS']]),
        ['date' => $date, 'source' => null]), 'Missing Actual Out header rejects upload without preview.');
    $check(ImportBatch::count() === $batchCount, 'Missing Actual Out header does not create a batch.');
    $withExtra = $importsOut->preview($workbook(['SOURCE', 'EXTRA', 'PART NO ERP', 'UNIT', 'QTY KELUAR'], [
        ['IMPORT', 'discard', '000-CI-MAT', 'PCS', 0],
    ]), ['date' => $date, 'source' => null]);
    $check($withExtra->status === 'preview' && $withExtra->headers === $headers &&
        $withExtra->rows()->firstOrFail()->raw_values === ['IMPORT', '000-CI-MAT', 'PCS', 0],
        'Actual Out ignores extra columns without shifting quantity or identity.');
    $reject(fn () => $importsOut->preview($file, ['date' => CarbonImmutable::parse($date)->next('Saturday')->format('Y-m-d'), 'source' => null]),
        'Weekend imports follow the A3 workday rules.');
    $check($uploadOut($file, ['date' => $date, 'source' => ''], 'out.txt')->getStatusCode() === 422,
        'Upload validation rejects unsupported file extensions.');

    DB::beginTransaction();
    try {
        $lines[$localKey]->fresh()->update(['beginning_stock' => null]);
        $missingBeginning = $importsOut->preview($file, ['date' => $date, 'source' => null]);
        $check($missingBeginning->status === 'invalid', 'An unknown Beginning is not silently treated as zero.');
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        A3Holiday::create(['date' => $date, 'name' => 'Synthetic import holiday', 'created_by' => $user->id]);
        $reject(fn () => $importsOut->preview($file, ['date' => $date, 'source' => null]), 'Custom A3 holidays reject imports.');
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $future = A3Report::whereDate('month', '2039-01-01')->first();
        $futureLine = $future->lines()->where('material_key', $ciKey)->first();
        $a3->saveDailyValue($future, ['revision' => $future->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $futureLine->id, 'date' => '2039-01-03', 'type' => 'actual_out', 'quantity' => '60']);
        $wouldBreakFuture = $importsOut->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 80]]),
            ['date' => $date, 'source' => null]);
        $check($wouldBreakFuture->status === 'invalid' &&
            str_contains(implode(' ', $wouldBreakFuture->rows()->first()->errors), '2039-01-03'),
            'A backdated import cannot create negative stock in a later report.');
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $stale = $importsOut->preview($file, ['date' => $date, 'source' => null]);
        $report->fresh()->increment('revision');
        $reject(fn () => $importsOut->commit($stale), 'A changed A3 revision invalidates the preview.');
    } finally {
        DB::rollBack();
    }
    $expired = $importsOut->preview($file, ['date' => $date, 'source' => null]);
    $expired->forceFill(['created_at' => now()->subMinutes(31)])->save();
    $reject(fn () => $importsOut->commit($expired), 'Expired previews require a fresh upload.');

    $changedFile = $workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 21]]);
    $rollbackBatch = $importsOut->preview($changedFile, ['date' => $date, 'source' => null]);
    $auditService = app(AuditLogService::class);
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'a3.out_import.commit') {
                throw new RuntimeException('Synthetic bulk audit failure');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    try {
        $failed = false;
        try {
            app(A3OutImportService::class)->commit($rollbackBatch);
        } catch (RuntimeException $e) {
            $failed = true;
        }
        $check($failed && $operational() === $saved && $rollbackBatch->fresh()->status === 'preview',
            'Audit failure rolls back every daily value, future beginning, report revision and batch status.');
    } finally {
        $app->instance(AuditLogService::class, $auditService);
    }

    $destination = Warehouse::create([
        'code' => 'OUT-DEST', 'name' => 'A3 Out Import Destination', 'is_active' => true,
    ]);
    $currentReport = $a3->report($ciDec, null)['report'];
    $currentLine = $currentReport->lines()->where('material_key', $ciKey)->firstOrFail();
    $currentLine->warehouseStocks()->where('warehouse_id', $destination->id)->firstOrFail()
        ->update(['beginning_stock' => '10.000000']);
    $a3->report($ciJan, null);
    $sourceWarehouseId = (int) Warehouse::where('code', 'UTAMA')->value('id');
    $transferBatch = $importsOut->preview(
        $workbook(array_keys(A3OutImportService::TRANSFER_HEADERS), [
            ['IMPORT', '000-CI-MAT', 'PCS', 5],
        ]),
        [
            'date' => $date,
            'source' => 'IMPORT',
            'warehouse_id' => $sourceWarehouseId,
            'transaction_type' => 'transfer',
            'to_warehouse_id' => $destination->id,
        ],
    );
    $importsOut->commit($transferBatch);
    $futureLine = A3Report::whereDate('month', $ciJan->month->format('Y-m-d'))
        ->firstOrFail()->lines()->where('material_key', $ciKey)->firstOrFail();
    $check(
        $transferBatch->fresh()->status === 'committed' &&
        $futureLine->warehouseStocks()->where('warehouse_id', $sourceWarehouseId)->value('beginning_stock') === '83.000000' &&
        $futureLine->warehouseStocks()->where('warehouse_id', $destination->id)->value('beginning_stock') === '15.000000',
        'Transfer import rolls the source and destination warehouse balances into the next month.',
    );
    $fractionalTransfer = $importsOut->preview(
        $workbook(array_keys(A3OutImportService::TRANSFER_HEADERS), [
            ['IMPORT', '000-CI-MAT', 'PCS', '1.5'],
        ]),
        [
            'date' => $date,
            'source' => 'IMPORT',
            'warehouse_id' => $sourceWarehouseId,
            'transaction_type' => 'transfer',
            'to_warehouse_id' => $destination->id,
        ],
    );
    $check($fractionalTransfer->status === 'preview' &&
        $fractionalTransfer->rows()->firstOrFail()->normalized_values['quantity'] === '2.000000',
        'Transfer import rounds fractional quantities to the nearest integer.');

    auth()->guard('web')->setUser($viewer);
    $check($http('GET', '/a3-report/import-out')->getStatusCode() === 403 &&
        $http('GET', '/a3-report/import-out/template')->getStatusCode() === 403 &&
        $uploadOut($file, ['date' => $date, 'source' => ''])->getStatusCode() === 403 &&
        $http('POST', '/a3-report/import-out/'.$batch->id.'/commit', ['confirmed' => 1])->getStatusCode() === 403,
        'Viewers cannot upload, preview, download templates or commit inventory changes.');
    auth()->guard('web')->setUser($staff);
    $check($http('GET', '/a3-report/import-out/'.$batch->id)->getStatusCode() === 404 &&
        $http('GET', '/a3-report/import-out/'.$batch->id.'/source')->getStatusCode() === 404,
        'Another manager cannot inspect another user private import or source file.');
    auth()->guard('web')->setUser($user->fresh());
    $check($http('GET', '/')->getStatusCode() === 200, 'A3 import batches do not break the SO/BOM dashboard.');
} finally {
    DB::rollBack();
    CarbonImmutable::setTestNow($a3OutClock);
    auth()->guard('web')->setUser($user->fresh());
}
