<?php

use App\Models\A3DailyValue;
use App\Models\A3Report;
use App\Models\ImportBatch;
use App\Models\PlanningState;
use App\Services\A3ReportService;
use App\Services\A3ScheduleReceiptImportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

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
        ['LOCAL', '000-CI-MAT', 'PCS', '4,5', 'LOCAL-PO', 'Second source'],
    ]);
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
        $getQty($ci->key('000-CI-MAT', 'PCS', 'LOCAL'), $scheduleDate) === '4.500000',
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
    $reject(fn () => $service->preview($file, ['date' => '2038-12-18']),
        'A weekend date cannot be selected for Schedule Receipt import.');
    $missingUnit = $service->preview($workbook(
        ['SOURCE', 'PART NO ERP', 'QTY SCHEDULE RECEIPT'],
        [['IMPORT', '000-CI-MAT', 1]],
    ), ['date' => $scheduleDate]);
    $check($missingUnit->status === 'invalid' && $missingUnit->summary['errors'],
        'A missing required material identity column is reported without writing A3 values.');
    $missingInvoice = $service->preview($workbook(
        ['PART NO ERP', 'UNIT', 'QTY SCHEDULE RECEIPT'],
        [['CI-UNUSED', 'PCS', 1]],
    ), ['date' => $scheduleDate]);
    $check($missingInvoice->status === 'invalid' && $missingInvoice->summary['errors'],
        'A missing required NO INVOICE column is rejected before any changes are committed.');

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
