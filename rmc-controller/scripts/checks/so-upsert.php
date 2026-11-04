<?php

use App\Http\Controllers\BomConversionController;
use App\Http\Requests\BomRequest;
use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\PlanningCycle;
use App\Models\SalesOrderRow;
use App\Services\BomConversionService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\PlanningPeriodService;
use App\Services\ReportExportService;
use App\Services\SalesOrderDataService;
use App\Services\SalesOrderManagementService;
use App\Services\SalesOrderManualService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Included by check-bom-master.php; all changes are rolled back in its in-memory database.
$upsertEnvironment = $app->environment();
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $upsertImports = app(ImportService::class);
    $upsertErpA = 'TEST-SO-ALPHA';
    $upsertErpB = 'TEST-SO-BETA';
    foreach ([$upsertErpA, $upsertErpB] as $upsertErp) {
        app(BomManagementService::class)->save([
            'part_no_fg_erp' => $upsertErp, 'part_no_erp' => 'MAT-'.$upsertErp, 'source' => 'LOCAL', 'use' => '1',
        ], app(BomMasterService::class)->revision());
    }
    $upsertRow = fn ($erp, $destination, $qty) => [
        'TEST-CUSTOMER', 'Synthetic customer', $destination,
        $erp === $upsertErpA ? 'Synthetic model A' : 'Synthetic model B', 'TEST-MODEL',
        $erp === $upsertErpA ? 'TEST-PART-A' : 'TEST-PART-B', $erp, ...$qty,
    ];
    $upsertHeaders = [...array_keys(ExcelHeaderMapper::SO), 'Jun-32', 'Jul-32', 'Aug-32', 'Sep-32', 'Oct-32', 'Nov-32', 'Dec-32'];
    $upsertFirst = $upsertImports->commit($upsertImports->preview(
        'SO', ['mode' => 'new', 'cycle_name' => 'SO per ERP', 'base_month' => '2032-06', 'end_month' => '2032-08'],
        $workbook(array_slice($upsertHeaders, 0, 10), [$upsertRow($upsertErpA, 'EXPORT', [17, 29, 41])]),
    ));
    $upsertCycle = $upsertFirst->cycle;
    $upsertData = ['mode' => 'upsert', 'planning_cycle_id' => $upsertCycle->id, 'base_month' => '2032-06', 'end_month' => '2032-12'];
    $upsertSecondFile = $workbook($upsertHeaders, [$upsertRow($upsertErpB, 'LOCAL', [53, 67, 79, 83, 97, 101, 113])]);
    $upsertSecond = $upsertImports->preview('SO', $upsertData, $upsertSecondFile);
    $check($upsertSecond->status === 'preview', 'A second ERP must accept an overlapping and longer forecast range.');
    $check(
        $upsertSecond->summary['removed_rows'] === [] &&
            $upsertSecond->summary['totals']['2032-06-01'] === ['before' => '17.000000', 'after' => '70.000000'] &&
            $upsertSecond->summary['cycle_range']['after'] === ['start' => '2032-06-01', 'end' => '2032-12-01'],
        'Upsert preview must retain other ERP quantities in projected totals and report the expanded cycle.',
    );
    $check($upsertCycle->fresh()->end_month->format('Y-m') === '2032-08', 'Preview must not extend the operational cycle.');
    $upsertImports->commit($upsertSecond);
    $upsertValues = function () use ($upsertCycle) {
        $upsertFreshCycle = $upsertCycle->fresh();
        $upsertPeriodIds = $upsertFreshCycle->periods()->orderBy('month')->pluck('id')->all();
        $upsertDataService = app(SalesOrderDataService::class);

        return $upsertDataService->present(
            $upsertDataService->items($upsertFreshCycle, $upsertPeriodIds)->get(),
            $upsertFreshCycle, $upsertPeriodIds,
        );
    };
    $upsertRows = $upsertValues()->keyBy(fn ($entry) => $entry['order']->erp_no);
    $check(
        $upsertRows->count() === 2 &&
            array_values($upsertRows[$upsertErpA]['months']) === ['17.000000', '29.000000', '41.000000', null, null, null, null] &&
            array_values($upsertRows[$upsertErpB]['months']) === ['53.000000', '67.000000', '79.000000', '83.000000', '97.000000', '101.000000', '113.000000'],
        'Two synthetic ERP records must show two rows with independent quantities and empty later months for the first ERP.',
    );
    $check(
        $upsertCycle->fresh()->base_month->format('Y-m') === '2032-06' &&
            $upsertCycle->fresh()->end_month->format('Y-m') === '2032-12' &&
            $upsertCycle->periods()->count() === 7 && $upsertFirst->fresh()->status === 'committed',
        'Cycle expansion must create seven months and leave an unrelated original batch active.',
    );

    $upsertConversionRequest = Request::create('/bom-conversion', 'GET', ['cycle' => $upsertCycle->id]);
    $upsertConversion = app(BomConversionController::class)->index(
        $upsertConversionRequest, app(BomConversionService::class), app(ReportExportService::class),
    );
    $upsertConversionRows = $upsertConversion->getData()['rows']->getCollection()->keyBy(fn ($entry) => $entry['bom']->part_no_fg_erp);
    $check(
        $upsertConversionRows->count() === 2 &&
            array_column(array_values($upsertConversionRows[$upsertErpA]['months']), 'requirement') === ['17.000000', '29.000000', '41.000000', null, null, null, null] &&
            array_column(array_values($upsertConversionRows[$upsertErpB]['months']), 'requirement') === ['53.000000', '67.000000', '79.000000', '83.000000', '97.000000', '101.000000', '113.000000'],
        'BOM Conversion must use the independent current demand of both ERP rows after overlapping imports.',
    );

    $upsertCookies = [];
    $upsertHttp = function ($method, $url, $payload = [], $files = []) use ($httpKernel, &$upsertCookies) {
        $response = $httpKernel->handle(Request::create($url, $method, $payload, $upsertCookies, $files, ['HTTP_ACCEPT' => 'application/json']));
        foreach ($response->headers->getCookies() as $cookie) {
            $upsertCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $upsertForm = $upsertHttp('GET', route('imports.so.index'), ['cycle' => $upsertCycle->id]);
    $upsertFormDom = new DOMDocument;
    @$upsertFormDom->loadHTML($upsertForm->getContent());
    $upsertFormXpath = new DOMXPath($upsertFormDom);
    $check(
        $upsertForm->getStatusCode() === 200 &&
            $upsertFormXpath->query('//select[@name="mode"]/option[@value="upsert" and @selected]')->length === 1 &&
            $upsertFormXpath->query('//select[@name="planning_cycle_id"]/option[@value="'.$upsertCycle->id.'" and @selected]')->length === 1,
        'Import form must default to upsert and retain the chosen planning cycle.',
    );
    $upsertPreviewPage = $upsertHttp('GET', route('imports.so.show', $upsertSecond));
    $check(
        $upsertPreviewPage->getStatusCode() === 200 &&
            str_contains($upsertPreviewPage->getContent(), 'Dampak tambah/perbarui SO per bulan') &&
            str_contains($upsertPreviewPage->getContent(), 'SO lain dan bulan yang kosong tetap tersimpan'),
        'Upsert detail must explain that other SO and empty months are retained.',
    );
    $upsertPage = $upsertHttp('GET', route('sales-orders.index'), ['cycle' => $upsertCycle->id]);
    $upsertTableDom = new DOMDocument;
    @$upsertTableDom->loadHTML($upsertPage->getContent());
    $upsertTableXpath = new DOMXPath($upsertTableDom);
    $check(
        $upsertPage->getStatusCode() === 200 &&
            $upsertTableXpath->query('//*[@data-sales-orders-table]//tbody/tr')->length === 2 &&
            $upsertTableXpath->query('//*[@data-sales-orders-table]//thead/th|//*[@data-sales-orders-table]//thead/tr/th')->length === 15,
        'Data SO must render two rows, seven identity columns, seven forecast months and its action column.',
    );
    $upsertExportResponse = $upsertHttp('GET', route('sales-orders.index'), ['cycle' => $upsertCycle->id, 'export' => 1]);
    ob_start();
    $upsertExportResponse->sendContent();
    $upsertExportBinary = ob_get_clean();
    $upsertExportPath = $temp.'/upsert-so.xlsx';
    file_put_contents($upsertExportPath, $upsertExportBinary);
    $upsertBook = IOFactory::load($upsertExportPath);
    $upsertSheet = $upsertBook->getActiveSheet();
    $upsertExportRows = [];
    foreach ($upsertSheet->rangeToArray('A2:N3', null, false, false) as $upsertExportRow) {
        $upsertExportRows[$upsertExportRow[6]] = array_slice($upsertExportRow, 7);
    }
    $check(
        $upsertSheet->getHighestDataColumn() === 'N' && $upsertSheet->getHighestDataRow() === 3 &&
            array_map(fn ($q) => is_numeric($q) ? (float) $q : null, $upsertExportRows[$upsertErpA]) === [17.0, 29.0, 41.0, null, null, null, null] &&
            array_map('floatval', $upsertExportRows[$upsertErpB]) === [53.0, 67.0, 79.0, 83.0, 97.0, 101.0, 113.0],
        'Data SO Excel export must preserve the two ERP rows, seven months and missing quantities.',
    );
    $upsertBook->disconnectWorksheets();

    $upsertSingleData = [...$upsertData, 'base_month' => '2032-07', 'end_month' => '2032-07'];
    $upsertSingleFile = $workbook([...array_keys(ExcelHeaderMapper::SO), 'Jul-32'], [$upsertRow($upsertErpA, 'EXPORT', [149])]);
    $upsertSingle = $upsertImports->preview('SO', $upsertSingleData, $upsertSingleFile);
    $check(
        $upsertSingle->summary['totals']['2032-07-01'] === ['before' => '96.000000', 'after' => '216.000000'],
        'Projected totals must replace a previous quantity rather than add it twice.',
    );
    $upsertImports->commit($upsertSingle);
    $upsertRows = $upsertValues()->keyBy(fn ($entry) => $entry['order']->erp_no);
    $check(
        array_values($upsertRows[$upsertErpA]['months']) === ['17.000000', '149.000000', '41.000000', null, null, null, null] &&
            array_values($upsertRows[$upsertErpB]['months']) === ['53.000000', '67.000000', '79.000000', '83.000000', '97.000000', '101.000000', '113.000000'] &&
            $upsertFirst->fresh()->status === 'partially_superseded',
        'Updating one ERP-month must retain its other months, other ERP rows and accurate source status. '.json_encode([
            'a' => array_values($upsertRows[$upsertErpA]['months']),
            'b' => array_values($upsertRows[$upsertErpB]['months']),
            'batch_status' => $upsertFirst->fresh()->status,
        ]),
    );
    $upsertSparse = $upsertImports->preview('SO', $upsertData, $workbook(
        $upsertHeaders, [$upsertRow($upsertErpA, 'EXPORT', [null, 0, null, ' ', 19, null, null])],
    ));
    $check(
        $upsertSparse->status === 'preview' &&
            array_keys($upsertSparse->rows()->first()->normalized_values['months']) === ['2032-07-01', '2032-10-01'],
        'Upsert must skip empty cells while preserving explicit zero quantities.',
    );
    $upsertImports->commit($upsertSparse);
    $upsertRows = $upsertValues()->keyBy(fn ($entry) => $entry['order']->erp_no);
    $check(
        array_values($upsertRows[$upsertErpA]['months']) === ['17.000000', '0.000000', '41.000000', null, '19.000000', null, null],
        'Sparse updates must leave quantities in untouched months and missing months intact.',
    );
    foreach ([[null], [-1], ['not a number'], ['=1/0']] as $upsertInvalidQty) {
        $upsertInvalid = $upsertImports->preview('SO', $upsertSingleData, $workbook(
            [...array_keys(ExcelHeaderMapper::SO), 'Jul-32'], [$upsertRow($upsertErpA, 'EXPORT', $upsertInvalidQty)],
        ));
        $check($upsertInvalid->status === 'invalid', 'All-empty, negative, text or erroneous formula quantities must reject upsert.');
        $reject(fn () => $upsertImports->commit($upsertInvalid), 'An invalid upsert batch cannot commit.');
    }
    $upsertDuplicate = $upsertImports->preview('SO', $upsertSingleData, $upsertSingleFile);
    $check($upsertDuplicate->status === 'invalid', 'Reusing a committed file must require explicit confirmation.');
    $upsertRestored = $upsertImports->reprocess($upsertSecond);
    $check(
        $upsertRestored->mode === 'upsert' && $upsertRestored->status === 'preview',
        'Reprocessing a committed upsert must retain targeted update semantics.',
    );
    $upsertImports->commit($upsertRestored);
    $upsertRows = $upsertValues()->keyBy(fn ($entry) => $entry['order']->erp_no);
    $check(
        array_values($upsertRows[$upsertErpA]['months']) === ['17.000000', '0.000000', '41.000000', null, '19.000000', null, null] &&
            array_values($upsertRows[$upsertErpB]['months']) === ['53.000000', '67.000000', '79.000000', '83.000000', '97.000000', '101.000000', '113.000000'],
        'Reprocessing another ERP must preserve sparse updates on the first ERP and avoid double counting.',
    );
    $upsertDuplicateRows = $upsertImports->preview('SO', $upsertSingleData, $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Jul-32'],
        [$upsertRow($upsertErpA, 'EXPORT', [3]), $upsertRow($upsertErpA, 'EXPORT', [4])],
    ));
    $check($upsertDuplicateRows->status === 'invalid', 'Duplicate SO identities inside one upsert file must be rejected.');

    $upsertStale = $upsertImports->preview('SO', $upsertSingleData, $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Jul-32'], [$upsertRow($upsertErpA, 'EXPORT', [12])],
    ));
    $upsertConcurrent = $upsertImports->preview('SO', $upsertSingleData, $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Jul-32'], [$upsertRow($upsertErpB, 'LOCAL', [88])],
    ));
    $upsertImports->commit($upsertConcurrent);
    $reject(fn () => $upsertImports->commit($upsertStale), 'Concurrent upserts must reject stale cycle previews.');

    $upsertBeforeFailure = $upsertValues()->map(fn ($entry) => array_values($entry['months']))->all();
    $upsertBeforePeriodCount = $upsertCycle->periods()->count();
    $upsertBeforeRevision = $upsertCycle->fresh()->revision;
    $upsertRollback = $upsertImports->preview('SO', [...$upsertData, 'end_month' => '2033-01'], $workbook(
        [...$upsertHeaders, 'Jan-33'], [
            $upsertRow($upsertErpA, 'EXPORT', [1, 2, 3, 4, 5, 6, 7, 8]),
            $upsertRow($upsertErpB, 'LOCAL', [8, 7, 6, 5, 4, 3, 2, 1]),
        ],
    ));
    $upsertBrokenRow = $upsertRollback->rows()->orderBy('line_number')->skip(1)->firstOrFail();
    $upsertBrokenRow->update(['normalized_values' => [...$upsertBrokenRow->normalized_values, 'erp_no' => 'NO-ACTIVE-BOM']]);
    $reject(fn () => $upsertImports->commit($upsertRollback), 'A later row failure must roll back all targeted replacements and cycle extension.');
    $check(
        $upsertBeforeFailure === $upsertValues()->map(fn ($entry) => array_values($entry['months']))->all() &&
            $upsertCycle->periods()->count() === $upsertBeforePeriodCount &&
            $upsertCycle->fresh()->end_month->format('Y-m') === '2032-12' &&
            $upsertCycle->fresh()->revision === $upsertBeforeRevision &&
            $upsertRollback->fresh()->status === 'preview',
        'Failed upsert must restore original quantities, periods, cycle bounds, revision and batch state.',
    );
    $upsertTooLong = $upsertImports->preview('SO', [...$upsertData, 'base_month' => '2042-06', 'end_month' => '2042-06'], $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Jun-42'], [$upsertRow($upsertErpA, 'EXPORT', [10])],
    ));
    $check($upsertTooLong->status === 'invalid', 'A one-month file must still respect the combined 120-month cycle limit.');
    $upsertCycle->update(['is_active' => false]);
    $upsertInactive = $upsertImports->preview('SO', $upsertSingleData, $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Jul-32'], [$upsertRow($upsertErpA, 'EXPORT', [13])],
    ));
    $check($upsertInactive->status === 'invalid', 'Upsert must reject an inactive cycle.');
    $upsertCycle->update(['is_active' => true]);
    $upsertEarlier = $upsertImports->preview('SO', [...$upsertData, 'base_month' => '2032-05', 'end_month' => '2032-05'], $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'May-32'], [$upsertRow($upsertErpA, 'EXPORT', [55])],
    ));
    $upsertImports->commit($upsertEarlier);
    $check(
        $upsertCycle->fresh()->base_month->format('Y-m') === '2032-05' &&
            $upsertCycle->fresh()->end_month->format('Y-m') === '2032-12' &&
            $upsertCycle->periods()->count() === 8,
        'Upsert must expand earlier cycle coverage while preserving its existing end month.',
    );

    $upsertDifferentDestination = $upsertImports->preview('SO', $upsertSingleData, $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Jul-32'], [$upsertRow($upsertErpA, 'OTHER', [45])],
    ));
    $upsertImports->commit($upsertDifferentDestination);
    $check($upsertValues()->count() === 3, 'The same ERP with another destination remains a separate SO identity.');

    $upsertOtherBeforeReplay = $upsertValues()->first(fn ($entry) => $entry['order']->erp_no === $upsertErpB)['months'];
    $upsertReplayFirst = $upsertImports->reprocess($upsertFirst);
    $check($upsertReplayFirst->mode === 'upsert', 'Reprocessing the initial new-cycle import must use targeted updates.');
    $upsertImports->commit($upsertReplayFirst);
    $check(
        $upsertValues()->count() === 3 &&
            $upsertValues()->first(fn ($entry) => $entry['order']->erp_no === $upsertErpB)['months'] === $upsertOtherBeforeReplay,
        'Reprocessing the first upload must retain ERP rows added by subsequent uploads.',
    );

    auth()->guard('web')->setUser($viewer);
    $check(
        $upsertHttp('POST', route('imports.so.preview'), $upsertData)->getStatusCode() === 403 &&
            $upsertHttp('POST', route('imports.so.commit', $upsertDifferentDestination), ['confirmed' => 1])->getStatusCode() === 403,
        'Upsert must retain import.manage authorization for preview and commit.',
    );
    auth()->guard('web')->setUser($user->fresh());
    $upsertUpload = new UploadedFile($upsertSingleFile, 'upsert.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    $upsertHttpPreview = $upsertHttp('POST', route('imports.so.preview'), [...$upsertSingleData, 'allow_duplicate' => 1], ['file' => $upsertUpload]);
    $check($upsertHttpPreview->getStatusCode() === 302, 'The real preview route must validate the upsert mode and accept an Excel upload.');
    $upsertHttpBatch = ImportBatch::latest('id')->firstOrFail();
    $check($upsertHttpBatch->mode === 'upsert' && $upsertHttpBatch->status === 'preview', 'HTTP preview must create an upsert batch.');
    $check(
        $upsertHttp('POST', route('imports.so.commit', $upsertHttpBatch), ['confirmed' => 1])->getStatusCode() === 302,
        'The real commit route must persist a confirmed upsert preview.',
    );
} finally {
    DB::rollBack();
    $app->instance('env', $upsertEnvironment);
    auth()->guard('web')->setUser($user->fresh());
}

// Automatic VALIDASI SO is checked per FG and selected cycle, without new schema.
$soAutoEnvironment = $app->environment();
$soAutoRequest = app('request');
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $soAutoMaster = app(BomMasterService::class);
    $soAutoImports = app(ImportService::class);
    $soAutoPrefix = 'TEST-AUTO-VALIDATION-';
    $soAutoFgA = $soAutoPrefix.'A';
    $soAutoFgB = $soAutoPrefix.'B';
    $soAutoInput = ExcelHeaderMapper::bomInputFields();
    $soAutoBomValues = [];
    foreach ([$soAutoFgA => 7, $soAutoFgB => 10] as $fg => $count) {
        for ($i = 1; $i <= $count; $i++) {
            $values = [
                'part_no_fg_erp' => $fg, 'part_no_erp' => $fg.'-MAT-'.$i,
                'source' => 'LOCAL', 'use' => '1', 'supplier_raw' => 'TEST-AUTO-SUPPLIER',
            ];
            $soAutoBomValues[] = array_map(fn ($field) => $values[$field] ?? null, array_values($soAutoInput));
        }
    }
    $soAutoBomPreview = $soAutoImports->preview('BOM', [], $workbook(array_keys($soAutoInput), $soAutoBomValues));
    $check(
        count($soAutoInput) === 16 && ! in_array('validasi_so', $soAutoInput, true) &&
            $soAutoBomPreview->status === 'preview',
        'BOM input must accept sixteen columns without a manual VALIDASI SO value.',
    );
    $soAutoImports->commit($soAutoBomPreview);
    $soAutoCycleA = PlanningCycle::create([
        'name' => 'Automatic validation A', 'base_month' => '2037-06-01', 'end_month' => '2037-06-01',
        'created_by' => $user->id, 'is_active' => true,
    ]);
    $soAutoCycleB = PlanningCycle::create([
        'name' => 'Automatic validation B', 'base_month' => '2037-06-01', 'end_month' => '2037-06-01',
        'created_by' => $user->id, 'is_active' => true,
    ]);
    foreach ([$soAutoCycleA, $soAutoCycleB] as $cycleForValidation) {
        app(PlanningPeriodService::class)->extend($cycleForValidation, ['2037-06-01']);
    }
    $soAutoItems = fn () => BomMaster::currentMaster()
        ->whereIn('part_no_fg_erp', [$soAutoFgA, $soAutoFgB])->get();
    $soAutoStatuses = fn ($cycleForValidation) => $soAutoMaster->withSoValidation($soAutoItems(), $cycleForValidation);
    $check(
        $soAutoStatuses($soAutoCycleA)->where('validasi_so', 'CEK')->count() === 17 &&
            $soAutoStatuses(null)->where('validasi_so', 'CEK')->count() === 17,
        'All seven plus ten BOM rows must start at CEK when no active SO or selected cycle exists.',
    );
    $soAutoRow = fn ($fg, $qty) => [
        'TEST-AUTO-CUSTOMER', 'Synthetic customer', 'TEST-DESTINATION',
        'Synthetic model', 'TEST-MODEL', 'PART-'.$fg, $fg, $qty,
    ];
    $soAutoHeaders = [...array_keys(ExcelHeaderMapper::SO), 'Jun-37'];
    $soAutoData = [
        'mode' => 'upsert', 'planning_cycle_id' => $soAutoCycleA->id,
        'base_month' => '2037-06', 'end_month' => '2037-06',
    ];
    $soAutoSoPreview = $soAutoImports->preview(
        'SO', $soAutoData, $workbook($soAutoHeaders, [$soAutoRow($soAutoFgA, 0)]),
    );
    $check(
        $soAutoStatuses($soAutoCycleA)->where('validasi_so', 'CEK')->count() === 17,
        'An uncommitted SO preview must not turn VALIDASI SO into OK.',
    );
    $soAutoImports->commit($soAutoSoPreview);
    $soAutoResult = $soAutoStatuses($soAutoCycleA);
    $check(
        $soAutoResult->where('part_no_fg_erp', $soAutoFgA)->where('validasi_so', 'OK')->count() === 7 &&
            $soAutoResult->where('part_no_fg_erp', $soAutoFgB)->where('validasi_so', 'CEK')->count() === 10,
        'One saved FG must mark all seven material rows OK while the other ten remain CEK.',
    );
    $check(
        $soAutoStatuses($soAutoCycleB)->where('validasi_so', 'CEK')->count() === 17,
        'SO in another cycle must never set the selected cycle status to OK.',
    );
    $check(
        BomMaster::whereIn('part_no_fg_erp', [$soAutoFgA, $soAutoFgB])
            ->whereNotNull('validasi_so')->count() === 0,
        'Automatic validation must be calculated on read without persisting a stale status in BOM.',
    );
    $soAutoLegacyValues = [
        'part_no_fg_erp' => $soAutoFgB, 'part_no_erp' => $soAutoFgB.'-MAT-1',
        'source' => 'LOCAL', 'supplier_raw' => 'TEST-AUTO-SUPPLIER', 'use' => '1',
        'validasi_so' => str_repeat('OK', 300),
    ];
    $soAutoLegacyPreview = $soAutoImports->preview('BOM', [], $workbook(
        array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => $soAutoLegacyValues[$field] ?? null, array_values(ExcelHeaderMapper::BOM))],
    ));
    $check(
        $soAutoLegacyPreview->status === 'preview' &&
            $soAutoLegacyPreview->rows()->first()->normalized_values['validasi_so'] === null &&
            in_array('VALIDASI SO', $soAutoLegacyPreview->summary['ignored_headers'], true),
        'Legacy Excel validation values must be archived and ignored, including invalid manual status text.',
    );
    $check(
        ! array_key_exists('validasi_so', (new BomRequest)->rules()) &&
            $soAutoMaster->values($soAutoLegacyValues)['validasi_so'] === null,
        'Manual requests and service writes must not accept a caller-provided VALIDASI SO.',
    );

    $soAutoHttp = function ($uri, $parameters = []) use ($httpKernel) {
        return $httpKernel->handle(Request::create(
            $uri, 'GET', $parameters, [], [], ['HTTP_ACCEPT' => 'application/json'],
        ));
    };
    $soAutoShown = [];
    foreach ([1, 2] as $pageNumber) {
        $response = $soAutoHttp('/bom', ['cycle' => $soAutoCycleA->id, 'q' => $soAutoPrefix, 'page' => $pageNumber]);
        $check($response->getStatusCode() === 200, 'Master BOM validation pages must render.');
        $dom = new DOMDocument;
        @$dom->loadHTML($response->getContent());
        $xpath = new DOMXPath($dom);
        foreach ($xpath->query('//*[@data-bom-master-table]//tbody/tr/td[7]') as $cell) {
            $soAutoShown[] = trim($cell->textContent);
        }
        $check(
            $xpath->query('//select[@name="cycle"]/option[@selected and @value="'.$soAutoCycleA->id.'"]')->length === 1,
            'Master BOM must show the selected validation cycle.',
        );
    }
    $check(
        array_count_values($soAutoShown) === ['OK' => 7, 'CEK' => 10],
        'Computed OK and CEK badges must stay consistent across pagination.',
    );
    $soAutoFirstBom = $soAutoItems()->firstWhere('part_no_fg_erp', $soAutoFgA);
    foreach (['/bom/create', '/bom/'.$soAutoFirstBom->id.'/edit'] as $uri) {
        $response = $soAutoHttp($uri);
        $check(
            $response->getStatusCode() === 200 && ! str_contains($response->getContent(), 'name="validasi_so"'),
            'BOM create and edit must not contain a manual VALIDASI SO input.',
        );
    }
    $response = $soAutoHttp('/bom/'.$soAutoFirstBom->id, ['cycle' => $soAutoCycleA->id]);
    $check(
        $response->getStatusCode() === 200 && str_contains($response->getContent(), '>OK</span>'),
        'BOM detail must use the same computed status as the selected cycle.',
    );
    $response = $soAutoHttp('/bom', [
        'cycle' => $soAutoCycleA->id, 'q' => $soAutoPrefix, 'export' => 1,
    ]);
    ob_start();
    $response->sendContent();
    $soAutoExportPath = $temp.'/automatic-so-validation.xlsx';
    file_put_contents($soAutoExportPath, ob_get_clean());
    $book = IOFactory::load($soAutoExportPath);
    $sheet = $book->getActiveSheet();
    $soAutoExported = array_column($sheet->rangeToArray('G2:G18', null, false, false), 0);
    $check(
        $sheet->getCell('G1')->getValue() === 'VALIDASI SO' &&
            array_count_values($soAutoExported) === ['OK' => 7, 'CEK' => 10],
        'BOM export must include seventeen columns with computed validation values for every row.',
    );
    $book->disconnectWorksheets();
    $soAutoPeriodId = $soAutoCycleA->periods()->firstOrFail()->id;
    $soAutoManual = app(SalesOrderManualService::class)->save([
        ...array_combine(array_values(ExcelHeaderMapper::SO), array_slice($soAutoRow($soAutoFgB, 10), 0, 7)),
        'planning_cycle_id' => $soAutoCycleA->id, 'revision' => $soAutoCycleA->fresh()->revision,
        'quantities' => [$soAutoPeriodId => '10'],
    ], $soAutoMaster->revision());
    $check(
        $soAutoStatuses($soAutoCycleA)->where('validasi_so', 'OK')->count() === 17,
        'Manually saved SO must update the same automatic status as imported SO.',
    );
    $soAutoReplacement = $soAutoImports->commit($soAutoImports->preview(
        'SO', [...$soAutoData, 'mode' => 'revise'],
        $workbook($soAutoHeaders, [$soAutoRow($soAutoFgA, 20)]),
    ));
    $check(
        $soAutoStatuses($soAutoCycleA)->where('validasi_so', 'OK')->count() === 7 &&
            $soAutoStatuses($soAutoCycleA)->where('part_no_fg_erp', $soAutoFgB)
                ->where('validasi_so', 'CEK')->count() === 10,
        'Superseded SO must stop validating FG even when its historical records remain.',
    );
    $soAutoReplacementRow = SalesOrderRow::where('import_batch_id', $soAutoReplacement->id)->firstOrFail();
    app(SalesOrderManagementService::class)->delete(
        $soAutoReplacementRow, $soAutoCycleA->fresh()->revision, $soAutoPeriodId,
    );
    $check(
        $soAutoStatuses($soAutoCycleA)->where('validasi_so', 'CEK')->count() === 17,
        'Deleting the final active SO must restore CEK on every material row for that FG.',
    );
    $soAutoImports->commit($soAutoImports->preview(
        'SO', [...$soAutoData, 'planning_cycle_id' => $soAutoCycleB->id],
        $workbook($soAutoHeaders, [$soAutoRow($soAutoFgA, 30)]),
    ));
    $check(
        $soAutoStatuses($soAutoCycleA)->where('validasi_so', 'CEK')->count() === 17 &&
            $soAutoStatuses($soAutoCycleB)->where('validasi_so', 'OK')->count() === 7,
        'Changing cycles must recalculate validation rather than reusing the status from another cycle.',
    );
} finally {
    DB::rollBack();
    $app->instance('env', $soAutoEnvironment);
    $app->instance('request', $soAutoRequest);
    auth()->guard('web')->setUser($user->fresh());
}
