<?php

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Warehouse;
use App\Services\A3ActualReceiptImportService;
use App\Services\A3DashboardService;
use App\Services\A3ReportService;
use App\Services\A3ScheduleReceiptImportService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\SalesOrderManualService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

if (in_array('--a3-receipts', $argv, true)) {
    DB::beginTransaction();
    try {
        $master = app(BomMasterService::class);
        app(BomManagementService::class)->save(completeBomFixture([
            'part_no_fg_erp' => 'WEEKEND-FG', 'part_no_erp' => 'WEEKEND-MAT',
            'part_no_old' => 'WEEKEND-OLD', 'source' => 'IMPORT',
        ]), $master->revision());
        app(SalesOrderManualService::class)->save(completeSoFixture([
            'erp_no' => 'WEEKEND-FG', 'mode' => 'upsert', 'revision' => PlanningState::current()->revision,
            'base_month' => '2038-12', 'end_month' => '2038-12',
            'quantities' => ['2038-12-01' => 230],
        ]), $master->revision());
        $period = PlanningPeriod::whereDate('month', '2038-12-01')->firstOrFail();
        $warehouse = Warehouse::firstOrCreate(['code' => 'UTAMA'], ['name' => 'Utama', 'is_active' => true]);
        $a3 = app(A3ReportService::class);
        $report = $a3->report($period, 'IMPORT', $warehouse->id)['report'];
        $line = $report->lines()->firstOrFail();
        $line->warehouseStocks()->where('warehouse_id', $warehouse->id)->update(['beginning_stock' => '100']);
        $payload = fn ($type, $date, $quantity) => [
            'revision' => $report->fresh()->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $line->id, 'warehouse_id' => $warehouse->id, 'warehouse' => $warehouse->id,
            'source' => 'IMPORT', 'date' => $date, 'type' => $type, 'quantity' => $quantity,
        ];
        foreach (['2038-12-18', '2038-12-19'] as $date) {
            foreach (['schedule_receipt' => '3', 'actual_receipt' => '5'] as $type => $quantity) {
                $response = $http('POST', route('a3-report.daily-values', $report), $payload($type, $date, $quantity));
                $check($response->getStatusCode() === 302
                    && $line->dailyValues()->whereDate('date', $date)->where('type', $type)->value('quantity') === $quantity.'.000000',
                    'HTTP manual receipt input succeeds on both Saturday and Sunday.');
            }
            $reject(fn () => $a3->saveDailyValue($report->fresh(), $payload('actual_out', $date, '1')),
                'Actual Out still rejects Saturday and Sunday.');
        }
        $a3->saveDailyValue($report->fresh(), $payload('actual_receipt', '2038-12-18', '8'));
        $data = $a3->report($period, 'IMPORT', $warehouse->id);
        $row = $data['rows']->first();
        $check($row['daily']['2038-12-18']['actual_stock'] === '108.000000'
            && $row['daily']['2038-12-19']['actual_stock'] === '113.000000',
            'Weekend receipts and edits update actual stock without duplicating the previous receipt.');
        foreach (['2038-12-18', '2038-12-19'] as $date) {
            $check(! $data['calendar'][$date]['is_working'] && $row['daily'][$date]['plan_use'] === '0.000000',
                'Receipt dates remain holidays with zero Plan Use.');
            $previous = CarbonImmutable::parse($date)->subDay()->format('Y-m-d');
            $check(bcsub($row['daily'][$date]['simulated_stock'], $row['daily'][$previous]['simulated_stock'], 6) === '3.000000',
                'Weekend Schedule Receipt increases simulated stock without weekend usage.');
        }
        $totalUse = array_reduce($row['daily'], fn ($sum, $day) => bcadd($sum, $day['plan_use'], 6), '0.000000');
        $check($totalUse === '230.000000', 'Monthly Plan Use is preserved after opening weekend receipt input.');
        foreach ([A3ScheduleReceiptImportService::class, A3ActualReceiptImportService::class] as $class) {
            $service = app($class);
            foreach (['2038-12-04', '2038-12-05'] as $date) {
                $actual = $class === A3ActualReceiptImportService::class;
                $file = $workbook(array_keys($class::HEADERS), [
                    ['IMPORT', 'WEEKEND-MAT', 'PCS', $actual ? 11 : 7, ($actual ? 'AR-' : 'SR-').$date, null],
                ]);
                $batch = $service->preview($file, ['date' => $date, 'warehouse_id' => $warehouse->id]);
                $check($batch->status === 'preview', 'Receipt imports accept both Saturday and Sunday.');
                $service->commit($batch);
                $check($batch->fresh()->status === 'committed', 'Weekend receipt imports commit successfully.');
            }
        }
        $fractionalScheduleReceipt = app(A3ScheduleReceiptImportService::class)->preview(
            $workbook(array_keys(A3ScheduleReceiptImportService::HEADERS), [
                ['IMPORT', 'WEEKEND-MAT', 'PCS', '1.5', 'SR-FRACTION', null],
            ]),
            ['date' => '2038-12-17', 'warehouse_id' => $warehouse->id],
        );
        $check($fractionalScheduleReceipt->status === 'preview' &&
            $fractionalScheduleReceipt->rows()->firstOrFail()->normalized_values['quantity'] === '2.000000',
            'Schedule Receipt import rounds fractional quantities to the nearest integer.');
        $fractionalActualReceipt = app(A3ActualReceiptImportService::class)->preview(
            $workbook(array_keys(A3ActualReceiptImportService::HEADERS), [
                ['IMPORT', 'WEEKEND-MAT', 'PCS', '1.5', 'AR-FRACTION', null],
            ]),
            ['date' => '2038-12-17', 'warehouse_id' => $warehouse->id],
        );
        $check($fractionalActualReceipt->status === 'preview' &&
            $fractionalActualReceipt->rows()->firstOrFail()->normalized_values['quantity'] === '2.000000',
            'Actual Receipt import rounds fractional quantities to the nearest integer.');
        $data = $a3->report($period, 'IMPORT', $warehouse->id);
        $row = $data['rows']->first();
        $check($row['totals']['actual_stock'] === '135.000000', 'Imported weekend Actual Receipt contributes to On Hand.');
        $html = $http('GET', route('a3-report.index'), [
            'date_from' => '2038-12-01', 'date_to' => '2038-12-31', 'warehouse' => $warehouse->id, 'source' => 'IMPORT',
        ]);
        $dom = new DOMDocument;
        @$dom->loadHTML($html->getContent());
        $xpath = new DOMXPath($dom);
        $check($html->getStatusCode() === 200, 'A3 Report renders after weekend receipt input.');
        foreach (['2038-12-18', '2038-12-19'] as $date) {
            foreach (['schedule_receipt', 'actual_receipt'] as $type) {
                $check($xpath->query('//td[contains(@class,"a3-day-holiday")]//button[@data-type="'.$type.'" and @data-date="'.$date.'"]')->length === 1,
                    'Weekend receipt cells remain marked as holidays and expose the input action.');
            }
            $check($xpath->query('//button[@data-type="actual_out" and @data-date="'.$date.'"]')->length === 0,
                'Weekend Actual Out cells stay read-only.');
        }

        $previousTestNow = CarbonImmutable::getTestNow();
        try {
            CarbonImmutable::setTestNow('2038-12-18 12:00:00');
            $dashboard = app(A3DashboardService::class)->rows($data['rows'])->first();
            $check($dashboard['on_hand'] === '130.000000',
                'Dashboard On Hand includes Actual Receipt recorded on Saturday.');
            $sunday = collect($dashboard['projection'])->firstWhere('date', '2038-12-19');
            $check($sunday !== null && ! $sunday['working'] && bccomp($sunday['plan'], '0', 6) === 0,
                'Dashboard generates zero weekend usage from its real calendar.');
        } finally {
            CarbonImmutable::setTestNow($previousTestNow);
        }

        $holiday = A3Holiday::create(['date' => '2038-12-21', 'name' => 'Test holiday', 'created_by' => $user->id]);
        foreach (['schedule_receipt', 'actual_receipt'] as $type) {
            $reject(fn () => $a3->saveDailyValue($report->fresh(), $payload($type, '2038-12-21', '1')),
                'Additional A3 holidays retain their existing receipt restriction.');
            $reject(fn () => $a3->saveDailyValue($report->fresh(), $payload($type, '2039-01-01', '1')),
                'Receipt input still rejects dates outside the report month.');
        }
        foreach ([A3ScheduleReceiptImportService::class, A3ActualReceiptImportService::class] as $class) {
            $file = $workbook(array_keys($class::HEADERS), [['IMPORT', 'WEEKEND-MAT', 'PCS', 1, 'HOLIDAY-TEST', null]]);
            $reject(fn () => app($class)->preview($file, ['date' => '2038-12-21', 'warehouse_id' => $warehouse->id]),
                'Receipt imports still reject explicitly configured A3 holidays.');
        }
        $projection = app(A3DashboardService::class)->project(['20'], '0', [
            ['date' => '2038-12-25', 'working' => false, 'plan' => '0'],
            ['date' => '2038-12-26', 'working' => false, 'plan' => '0'],
            ['date' => '2038-12-27', 'working' => true, 'plan' => '10'],
            ['date' => '2038-12-28', 'working' => true, 'plan' => '10'],
        ]);
        $check($projection['day_life'] === 2 && $projection['reached_on'] === '2038-12-28',
            'Day Life excludes Saturday and Sunday even when weekend receipts are enabled.');

        return;
    } finally {
        DB::rollBack();
    }
}

DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $a3 = app(A3ReportService::class);
    $report = $a3->report($ciDec, null)['report'];
    $scheduleDate = CarbonImmutable::parse('2038-12-15')->addDay()->format('Y-m-d');
    $uniqueKey = $ci->key('CI-UNUSED', 'PCS', 'IMPORT');
    $line = $report->lines()->where('material_key', $uniqueKey)->firstOrFail();
    $a3->saveDailyValue($report, [
        'revision' => $report->revision,
        'planning_revision' => PlanningState::current()->revision,
        'line_id' => $line->id, 'date' => $scheduleDate, 'type' => 'schedule_receipt',
        'quantity' => '5', 'reference' => 'INV-001', 'notes' => 'Existing schedule',
    ]);

    $service = app(A3ScheduleReceiptImportService::class);
    $headers = array_keys(A3ScheduleReceiptImportService::HEADERS);
    $upload = fn ($path, $payload, $filename = 'schedule.xlsx') => $httpKernel->handle(
        Request::create('/a3-report/import-schedule-receipt/preview', 'POST', $payload,
            $cookies, ['file' => new UploadedFile($path, $filename, null, null, true)],
            ['HTTP_ACCEPT' => 'application/json']),
    );
    $getQty = fn ($materialKey, $date) => A3DailyValue::whereHas('line', fn ($query) => $query->where('material_key', $materialKey))
        ->whereDate('date', $date)->where('type', 'schedule_receipt')->value('quantity');

    $importPage = $http('GET', '/a3-report/import-schedule-receipt', ['date' => $scheduleDate]);
    $check($importPage->getStatusCode() === 200 && ! str_contains($importPage->getContent(), 'id="source"'),
        'Managers can open the Schedule Receipt bulk-import page.');
    $template = $http('GET', '/a3-report/import-schedule-receipt/template');
    ob_start();
    $template->sendContent();
    $templatePath = $temp.'/a3-schedule-receipt-template.xlsx';
    file_put_contents($templatePath, ob_get_clean());
    $templateBook = IOFactory::load($templatePath);
    $check($template->getStatusCode() === 200 &&
        $templateBook->getActiveSheet()->rangeToArray('A1:F1')[0] === $headers &&
        $templateBook->getActiveSheet()->getHighestRow() === 1,
        'The blank Schedule Receipt template has the exact expected headers.');
    $erpColumnStyle = $templateBook->getActiveSheet()->getColumnDimension('B')->getXfIndex();
    $check($erpColumnStyle !== null && $templateBook->getCellXfByIndex($erpColumnStyle)->getNumberFormat()->getFormatCode() === '@',
        'The ERP template column preserves leading zeros.');
    $templateBook->disconnectWorksheets();

    $file = $workbook($headers, [
        [null, 'CI-UNUSED', 'PCS', 20, 'INV-001', null],
        ['LOCAL', '000-CI-MAT', 'PCS', 4, 'LOCAL-PO', 'Second source'],
    ]);
    $fractionalSchedule = $service->preview($workbook($headers, [
        ['LOCAL', '000-CI-MAT', 'PCS', '4,5', 'LOCAL-PO', 'Fractional value'],
    ]), ['date' => $scheduleDate]);
    $check($fractionalSchedule->status === 'preview' &&
        $fractionalSchedule->rows()->firstOrFail()->normalized_values['quantity'] === '5.000000',
        'Schedule Receipt accepts decimal Excel values and rounds them before previewing.');
    $before = [A3DailyValue::orderBy('id')->get()->toJson(), A3Report::orderBy('id')->get()->toJson()];
    $response = $upload($file, ['date' => $scheduleDate]);
    $batch = ImportBatch::where('type', A3ScheduleReceiptImportService::TYPE)->latest('id')->firstOrFail();
    $check($response->getStatusCode() === 302 && $batch->status === 'preview' && $batch->valid_rows === 2 &&
        [A3DailyValue::orderBy('id')->get()->toJson(), A3Report::orderBy('id')->get()->toJson()] === $before,
        'Preview detects a unique SOURCE and accepts explicit SOURCE overrides without writing A3 data.');
    $check($batch->rows()->first()->differences['before'] === '5.000000' &&
        $batch->rows()->first()->differences['after'] === '20.000000' &&
        $batch->rows()->first()->normalized_values['source'] === 'IMPORT' &&
        $http('GET', '/a3-report/import-schedule-receipt/'.$batch->id)->getStatusCode() === 200,
        'Preview displays the detected SOURCE and old/new daily Schedule Receipt values.');
    $check($http('POST', '/a3-report/import-schedule-receipt/'.$batch->id.'/commit')->getStatusCode() === 422,
        'Bulk Schedule Receipt writes require explicit confirmation.');
    $committed = $http('POST', '/a3-report/import-schedule-receipt/'.$batch->id.'/commit', ['confirmed' => '1']);
    $check($committed->getStatusCode() === 302 && $batch->fresh()->status === 'committed' &&
        $getQty($uniqueKey, $scheduleDate) === '20.000000' &&
        $getQty($ci->key('000-CI-MAT', 'PCS', 'LOCAL'), $scheduleDate) === '4.000000',
        'Confirmation replaces multiple material rows for the selected date without mixing SOURCE identities.');
    $check(A3DailyValue::whereHas('line', fn ($query) => $query->where('material_key', $uniqueKey))
        ->whereDate('date', $scheduleDate)->where('type', 'schedule_receipt')->value('notes') === 'Existing schedule',
        'Blank notes preserve existing metadata when an invoice-based schedule is updated.');
    $saved = [A3DailyValue::orderBy('id')->get()->toJson(), A3Report::orderBy('id')->get()->toJson()];
    $check($http('POST', '/a3-report/import-schedule-receipt/'.$batch->id.'/commit', ['confirmed' => '1'])->getStatusCode() === 302 &&
        [A3DailyValue::orderBy('id')->get()->toJson(), A3Report::orderBy('id')->get()->toJson()] === $saved,
        'Replaying a committed import does not duplicate or alter Schedule Receipt.');

    $differentInvoice = $service->preview($workbook($headers, [
        [null, 'CI-UNUSED', 'PCS', 30, 'INV-OTHER', null],
    ]), ['date' => $scheduleDate]);
    $check($differentInvoice->status === 'invalid' &&
        str_contains(implode(' ', $differentInvoice->rows()->first()->errors), 'NO INVOICE lain'),
        'An invoice cannot overwrite another invoice already scheduled on the selected date.');

    foreach ([
        [[null, 'CI-UNUSED', 'PCS', 1, 'INV-DUP', null],
            [null, 'CI-UNUSED', 'PCS', 2, 'INV-DUP', null]],
        [[null, 'NO-MATERIAL', 'PCS', 1, 'INV-UNKNOWN', null]],
    ] as $invalidRows) {
        $invalid = $service->preview($workbook($headers, $invalidRows), ['date' => $scheduleDate]);
        $check($invalid->status === 'invalid' && $invalid->failed_rows > 0,
            'Duplicate and inactive material rows block the whole preview.');
        $reject(fn () => $service->commit($invalid), 'Invalid Schedule Receipt batches cannot be committed.');
        $check([A3DailyValue::orderBy('id')->get()->toJson(), A3Report::orderBy('id')->get()->toJson()] === $saved,
            'Rejected Schedule Receipt imports leave operational A3 values unchanged.');
    }
    $ambiguous = $service->preview($workbook($headers, [
        [null, '000-CI-MAT', 'PCS', 1, 'INV-AMB', null],
    ]), ['date' => $scheduleDate]);
    $check($ambiguous->status === 'invalid' &&
        str_contains(implode(' ', $ambiguous->rows()->first()->errors), 'lebih dari satu SOURCE'),
        'An ERP/UNIT shared by both SOURCE values requires an explicit row override.');
    $weekendPreview = $service->preview($file, ['date' => '2038-12-18']);
    $check($weekendPreview->status === 'preview',
        'Schedule Receipt import accepts a weekend without changing workdays.');
    $reject(fn () => $service->preview($workbook(
        ['SOURCE', 'PART NO ERP', 'QTY SCHEDULE RECEIPT', 'NO INVOICE'],
        [['IMPORT', '000-CI-MAT', 1, 'INV-001']],
    ), ['date' => $scheduleDate]), 'A missing UNIT header rejects Schedule Receipt before preview.');
    $reject(fn () => $service->preview($workbook(
        ['PART NO ERP', 'UNIT', 'QTY SCHEDULE RECEIPT'],
        [['CI-UNUSED', 'PCS', 1]],
    ), ['date' => $scheduleDate]), 'A missing NO INVOICE header rejects Schedule Receipt before preview.');

    $withinMonthDate = CarbonImmutable::parse($scheduleDate)->addDay()->format('Y-m-d');
    $withinMonth = $service->preview($workbook($headers, [
        [null, 'CI-UNUSED', 'PCS', 500, 'INV-001', 'Moved within month'],
    ]), ['date' => $withinMonthDate]);
    $check($withinMonth->status === 'preview' &&
        $withinMonth->rows()->first()->differences['from_date'] === $scheduleDate,
        'A repeat invoice/material preview shows the previous date before moving it.');
    $service->commit($withinMonth);
    $check($getQty($uniqueKey, $scheduleDate) === null &&
        $getQty($uniqueKey, $withinMonthDate) === '500.000000',
        'Reimporting the invoice and material on another day moves the existing schedule within a month.');

    $januaryReport = $a3->report($ciJan, null)['report'];
    $januaryLine = $januaryReport->lines()->where('material_key', $uniqueKey)->firstOrFail();
    $decemberRevision = $report->fresh()->revision;
    $januaryRevision = $januaryReport->fresh()->revision;
    $januaryDate = '2039-01-03';
    $acrossMonth = $service->preview($workbook($headers, [
        [null, 'CI-UNUSED', 'PCS', 600, 'INV-001', 'Moved across month'],
    ]), ['date' => $januaryDate]);
    $check($acrossMonth->status === 'preview' &&
        $acrossMonth->rows()->first()->differences['before'] === '500.000000' &&
        $acrossMonth->rows()->first()->differences['from_date'] === $withinMonthDate,
        'Preview locates the same invoice/material in a previous A3 month.');
    $service->commit($acrossMonth);
    $check($getQty($uniqueKey, $withinMonthDate) === null &&
        $getQty($uniqueKey, $januaryDate) === '600.000000' &&
        $januaryLine->dailyValues()->whereDate('date', $januaryDate)->where('reference', 'INV-001')->count() === 1,
        'Reimporting into a new month moves the one existing invoice/material schedule to the new report line.');
    $check($report->fresh()->revision > $decemberRevision &&
        $januaryReport->fresh()->revision > $januaryRevision,
        'Moving a schedule across months increments both A3 report revisions.');

    auth()->guard('web')->setUser($viewer);
    $check($http('GET', '/a3-report/import-schedule-receipt')->getStatusCode() === 403 &&
        $http('GET', '/a3-report/import-schedule-receipt/template')->getStatusCode() === 403,
        'Viewers cannot open or download the Schedule Receipt import.');
} finally {
    DB::rollBack();
    auth()->guard('web')->setUser($user->fresh());
}
