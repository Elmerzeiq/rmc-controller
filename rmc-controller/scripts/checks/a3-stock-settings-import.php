<?php

use App\Jobs\ProcessDomainImport;
use App\Models\A3DailyValue;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\A3WarehouseStock;
use App\Models\A3WarehouseTransfer;
use App\Models\AuditLog;
use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3ReportService;
use App\Services\A3StockSettingsImportService;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationFormula;
use App\Services\ImportCalculationService;
use App\Services\ImportService;
use App\Services\MaterialMonthClosingGuard;
use App\Services\QueuedDomainImportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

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
    $check(ImportCalculationFormula::format('12345678901234.500001') === '12,345,678,901,234.500001' &&
        ImportCalculationFormula::format('0.000000') === '0', 'Quantity formatting preserves all six decimal places without float conversion.');
    $check(ImportCalculationFormula::formatInteger('1234567.499999') === '1,234,567' &&
        ImportCalculationFormula::formatInteger('1234567.500000') === '1,234,568' &&
        ImportCalculationFormula::formatInteger('-0.500000') === '-1' &&
        ImportCalculationFormula::formatInteger(null) === '—',
        'Forecast display rounds exact decimal values to integers without float conversion.');
    $check(ImportCalculationFormula::formatTwoDecimals('1.777777') === '1.78' &&
        ImportCalculationFormula::formatTwoDecimals('1234.5') === '1,234.50' &&
        ImportCalculationFormula::formatTwoDecimals('-0.001000') === '0.00' &&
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
    $a3 = app(A3ReportService::class);
    // The parent fixture transaction defers dispatch; run the queued handler explicitly.
    $runDomainJob = function ($batch, $kind, $phase) use ($check) {
        $check($batch->fresh()->status === ($phase === 'preview' ? 'queued' : 'commit_queued'), 'HTTP '.$kind.' '.$phase.' is queued before worker execution.');
        (new ProcessDomainImport($batch->id, $kind, $phase))->handle(app(QueuedDomainImportService::class));
        $batch->refresh();
    };
    $stockImports = app(A3StockSettingsImportService::class);
    $primary = Warehouse::where('code', 'UTAMA')->firstOrFail();
    $secondary = Warehouse::create(['code' => 'IMPORT-SECOND', 'name' => 'Second warehouse', 'is_active' => true]);
    $localKey = $ci->key('000-CI-MAT', 'PCS', 'LOCAL');
    $saveCiBom([...$ciFields, 'part_no_erp' => '000123', 'supplier_raw' => 'STOCK-IMPORT']);
    $base = ['period' => $ciDec->id, 'source' => null, 'warehouse_id' => $primary->id];
    $path = '/a3-report/import-stock/';
    $headers = fn ($kind, $month = '2038-12') => $kind === 'minimum'
        ? ['SOURCE', 'PART NO ERP', 'UNIT', 'MIN '.$month, 'MAX '.$month]
        : ['SOURCE', 'PART NO ERP', 'UNIT', ($kind === 'beginning' ? 'BEGINNING' : 'OVERUSE %').' '.$month];
    $uploadStock = function ($kind, $file, $data) use ($httpKernel, &$cookies, $path) {
        return $httpKernel->handle(Request::create($path.$kind.'/preview', 'POST', $data,
            $cookies, ['file' => new UploadedFile($file, 'stock.xlsx', null, null, true)],
            ['HTTP_ACCEPT' => 'application/json']));
    };
    $latest = fn ($kind) => ImportBatch::where('type', $stockImports->definition($kind)['type'])->latest('id')->firstOrFail();
    foreach (['beginning', 'minimum', 'overuse'] as $kind) {
        $page = $http('GET', $path.$kind, [...$base, 'source' => '']);
        $check($page->getStatusCode() === 200, $kind.' import page renders: '.substr($page->getContent(), 0, 300));
        $dom = $ciXpath($page);
        $check($dom->query('//input[@name="file"]')->length === 1 && $dom->query('//select[@name="period"]')->length === 1 &&
            $dom->query('//input[@name="minimum_stock" or @name="beginning_stock"]')->length === 0, 'Separate import pages use Excel instead of manual inputs.');
        $template = $http('GET', $path.$kind.'/template', [...$base, 'source' => '']);
        ob_start();
        $template->sendContent();
        $file = $temp.'/a3-'.$kind.'-template.xlsx';
        file_put_contents($file, ob_get_clean());
        $book = IOFactory::load($file);
        $sheet = $book->getActiveSheet();
        $lastColumn = count($headers($kind)) === 5 ? 'E' : 'D';
        $check($template->getStatusCode() === 200 && $sheet->rangeToArray('A1:'.$lastColumn.'1')[0] === $headers($kind),
            'Template header binds '.$kind.' to the chosen month.');
        $quantityColumns = $kind === 'minimum' ? ['D', 'E'] : ['D'];
        $check(collect($quantityColumns)->every(function ($column) use ($sheet, $book) {
            $style = $sheet->getColumnDimension($column)->getXfIndex();

            return $style !== null && $book->getCellXfByIndex($style)->getNumberFormat()->getFormatCode() === '@';
        }), 'Quantity/settings columns retain precision using Excel text formatting.');
        $check($sheet->getHighestRow() === $ci->materialOptions(null)->count() + 1, 'Template lists all eligible material identities.');
        $book->disconnectWorksheets();
    }
    $report = A3Report::whereDate('month', '2038-12-01')->firstOrFail();
    $lines = $report->lines()->get()->keyBy('material_key');
    $pcs = $lines[$ciKey];
    $stock = fn ($key, $warehouseId = null, $monthReport = null) => A3WarehouseStock::where('warehouse_id', $warehouseId ?? $primary->id)
        ->whereHas('line', fn ($q) => $q->where('material_key', $key)->where('a3_report_id', $monthReport?->id ?? $report->id))->firstOrFail();
    $settings = fn ($line, $extra = []) => ['line_id' => $line->id, 'revision' => $line->report->fresh()->revision,
        'planning_revision' => PlanningState::current()->revision, 'source' => null, ...$extra];
    $a3->saveMaterialSettings($report->fresh(), $settings($pcs, ['address' => '7.5', 'minimum_stock' => '5', 'maximum_stock' => '500']));
    $snapshot = fn () => [
        A3Report::orderBy('id')->get()->toArray(),
        A3ReportLine::orderBy('id')->get()->toArray(),
        A3WarehouseStock::orderBy('id')->get()->toArray(),
        A3DailyValue::orderBy('id')->get()->toArray(),
        A3WarehouseTransfer::orderBy('id')->get()->toArray(),
        ImportCalculationInput::orderBy('id')->get()->toArray(),
    ];
    $before = $snapshot();
    $openingFile = $workbook($headers('beginning'), [
        ['IMPORT', '000-CI-MAT', 'PCS', 100], ['IMPORT', '000-CI-MAT', 'KG', 0],
        ['LOCAL', '000-CI-MAT', 'PCS', 200], ['IMPORT', 'CI-UNUSED', 'PCS', null],
    ]);
    $upload = $uploadStock('beginning', $openingFile, [...$base, 'source' => '']);
    $batch = $latest('beginning');
    $runDomainJob($batch, 'beginning', 'preview');
    $check($upload->getStatusCode() === 302 && $batch->status === 'preview' && $batch->valid_rows === 3 &&
        $batch->summary['skipped_rows'] === 1, 'Beginning HTTP upload accepts multiple SOURCE/UNIT, whole numbers, zero and skips blanks.');
    $check($snapshot() === $before, 'Preview does not change operational reports, transactions or planning.');
    $check($http('GET', $path.'beginning/'.$batch->id)->getStatusCode() === 200 &&
        $http('GET', $path.'beginning/'.$batch->id.'/source')->getStatusCode() === 200, 'Uploader can inspect preview and download source.');
    $check($http('POST', $path.'beginning/'.$batch->id.'/commit', [])->getStatusCode() === 422, 'Confirmation is required.');
    $response = $http('POST', $path.'beginning/'.$batch->id.'/commit', ['confirmed' => 1]);
    $runDomainJob($batch, 'beginning', 'commit');
    $check($response->getStatusCode() === 302 && $batch->fresh()->status === 'committed', 'Beginning confirmation commits all valid rows.');
    $check($stock($ciKey)->beginning_stock === '100.000000' && $stock($kgCiKey)->beginning_stock === '0.000000' &&
        $stock($localKey)->beginning_stock === '200.000000', 'Beginning balances are independent per UNIT and SOURCE.');
    $check($stock($ciKey, $secondary->id)->beginning_stock === null &&
        $stock($ci->key('CI-UNUSED', 'PCS'))->beginning_stock === null, 'Other warehouse and blank materials are preserved.');
    $check($pcs->fresh()->minimum_stock === '5.000000' && $pcs->fresh()->maximum_stock === '500.000000' &&
        $pcs->fresh()->address === '7.5', 'Beginning import preserves MIN, MAX and overuse percentage.');
    $fractionalBeginning = $stockImports->preview('beginning', $workbook($headers('beginning'), [
        ['IMPORT', '000-CI-MAT', 'PCS', '100,5'],
    ]), $base);
    $check($fractionalBeginning->status === 'preview' &&
        $fractionalBeginning->rows()->firstOrFail()->normalized_values['value'] === '101.000000',
        'Beginning import rounds fractional quantities to the nearest integer.');
    $before = $snapshot();
    $stockImports->commit('beginning', $batch->fresh());
    $check($snapshot() === $before, 'Repeated commit is idempotent.');
    $same = $stockImports->preview('beginning', $openingFile, $base);
    $before = $snapshot();
    $stockImports->commit('beginning', $same);
    $check($snapshot() === $before, 'Reimporting unchanged Beginning does not increment report revisions.');
    $otherOpening = $stockImports->preview('beginning', $workbook($headers('beginning'), [
        ['IMPORT', '000-CI-MAT', 'PCS', 0], ['IMPORT', '000-CI-MAT', 'KG', 0], ['LOCAL', '000-CI-MAT', 'PCS', 0],
    ]), [...$base, 'warehouse_id' => $secondary->id]);
    $stockImports->commit('beginning', $otherOpening);
    $check($pcs->fresh()->beginning_stock === '100.000000', 'Aggregate Beginning sums warehouse balances.');
    $before = $snapshot();
    $minUpload = $uploadStock('minimum', $workbook($headers('minimum'), [
        ['IMPORT', '000-CI-MAT', 'PCS', 50, 550], ['IMPORT', '000-CI-MAT', 'KG', 0],
        ['LOCAL', '000-CI-MAT', 'PCS', 40], ['IMPORT', 'CI-UNUSED', 'PCS', null],
    ]), ['period' => $ciDec->id, 'source' => '']);
    $minimum = $latest('minimum');
    $runDomainJob($minimum, 'minimum', 'preview');
    $check($minUpload->getStatusCode() === 302 && $minimum->status === 'preview' && $snapshot() === $before, 'MIN upload previews without altering operational data.');
    $response = $http('POST', $path.'minimum/'.$minimum->id.'/commit', ['confirmed' => 1]);
    $runDomainJob($minimum, 'minimum', 'commit');
    $check($response->getStatusCode() === 302 && $pcs->fresh()->minimum_stock === '50.000000' &&
        $pcs->fresh()->maximum_stock === '550.000000' && $lines[$kgCiKey]->fresh()->minimum_stock === '0.000000' &&
        $lines[$localKey]->fresh()->minimum_stock === '40.000000', 'MIN/MAX confirmation updates values per material, UNIT and SOURCE.');
    $fractionalMinimum = $stockImports->preview('minimum', $workbook($headers('minimum'), [
        ['IMPORT', '000-CI-MAT', 'PCS', '50.5'],
    ]), ['period' => $ciDec->id, 'source' => 'IMPORT']);
    $check($fractionalMinimum->status === 'preview' &&
        $fractionalMinimum->rows()->firstOrFail()->normalized_values['minimum'] === '51.000000',
        'MIN import rounds fractional quantities to the nearest integer.');
    $before = $snapshot();
    $overuseUpload = $uploadStock('overuse', $workbook($headers('overuse'), [
        ['IMPORT', '000-CI-MAT', 'PCS', '7.25'],
    ]), ['period' => $ciDec->id, 'source' => '']);
    $overuse = $latest('overuse');
    $runDomainJob($overuse, 'overuse', 'preview');
    $check($overuseUpload->getStatusCode() === 302 && $overuse->status === 'preview' &&
        $overuse->rows()->firstOrFail()->normalized_values['value'] === '7.25' && $snapshot() === $before,
        'Overuse import previews percentage values without changing report data.');
    $response = $http('POST', $path.'overuse/'.$overuse->id.'/commit', ['confirmed' => 1]);
    $runDomainJob($overuse, 'overuse', 'commit');
    $check($response->getStatusCode() === 302 && $pcs->fresh()->address === '7.25' &&
        $pcs->fresh()->minimum_stock === '50.000000' && $pcs->fresh()->maximum_stock === '550.000000',
        'Overuse import saves the percentage and preserves MIN/MAX: '.json_encode([
            'status' => $response->getStatusCode(), 'batch' => $overuse->fresh()->status,
            'address' => $pcs->fresh()->address, 'min' => $pcs->fresh()->minimum_stock, 'max' => $pcs->fresh()->maximum_stock,
        ]));
    foreach (['-1', '100000.01', '1.234'] as $invalidPercent) {
        $invalidOveruse = $stockImports->preview('overuse', $workbook($headers('overuse'), [
            ['IMPORT', '000-CI-MAT', 'PCS', $invalidPercent],
        ]), ['period' => $ciDec->id, 'source' => 'IMPORT']);
        $check($invalidOveruse->status === 'invalid', 'Overuse rejects invalid percentage '.$invalidPercent.'.');
    }
    $check($stock($ciKey)->beginning_stock === '100.000000' && $pcs->fresh()->address === '7.25' &&
        $pcs->fresh()->maximum_stock === '550.000000', 'Overuse import preserves Beginning, MIN and MAX.');
    $main = $http('GET', '/a3-report', ['period' => $ciDec->id, 'source' => '', 'warehouse' => $primary->id]);
    $dom = $ciXpath($main);
    $check($main->getStatusCode() === 200 && $dom->query('//a[@data-a3-import-beginning]')->length === 1 &&
        $dom->query('//a[@data-a3-import-minimum]')->length === 1 &&
        $dom->query('//a[@data-a3-import-overuse]')->length === 1 &&
        $dom->query('//input[@name="beginning_stock" or @name="minimum_stock"]')->length === 0, 'A3 exposes three import actions and removes manual Beginning/MIN fields.');
    $manual = ['revision' => $report->fresh()->revision, 'planning_revision' => PlanningState::current()->revision, 'line_id' => $pcs->id, 'address' => '8.5', 'maximum_stock' => '600'];
    $check($http('POST', '/a3-report/'.$report->id.'/material-settings', $manual)->getStatusCode() === 302 &&
        $pcs->fresh()->address === '8.5' && $pcs->fresh()->minimum_stock === '50.000000' &&
        $stock($ciKey)->beginning_stock === '100.000000', 'Overuse/MAX editing preserves imported stock settings.');
    $fractionalMaximum = $http('POST', '/a3-report/'.$report->id.'/material-settings',
        [...$manual, 'revision' => $report->fresh()->revision, 'maximum_stock' => '600.5']);
    $check($fractionalMaximum->getStatusCode() === 422 && $pcs->fresh()->maximum_stock === '600.000000',
        'Manual MAX edits reject fractional quantities.');
    foreach (['minimum_stock', 'beginning_stock'] as $field) {
        foreach (['0', null] as $value) {
            $check($http('POST', '/a3-report/'.$report->id.'/material-settings', [...$manual, $field => $value])->getStatusCode() === 422,
                'Manual '.$field.' writes, including null, must use import.');
        }
    }
    $daily = function ($monthly, $key, $day, $type, $quantity) use ($a3, $primary) {
        $line = $monthly->lines()->where('material_key', $key)->firstOrFail();
        $a3->saveDailyValue($monthly->fresh(), ['revision' => $monthly->fresh()->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $line->id, 'warehouse_id' => $primary->id, 'date' => $day, 'type' => $type, 'quantity' => $quantity]);
    };
    $date = $ciDec->month->copy()->startOfMonth()->nextWeekday()->format('Y-m-d');
    $later = CarbonImmutable::parse($date)->nextWeekday()->format('Y-m-d');
    $daily($report, $ciKey, $date, 'actual_out', '20');
    $daily($report, $ciKey, $later, 'actual_receipt', '10');
    $nextReport = $a3->report($ciJan, null, $primary->id)['report'];
    $nextLine = $nextReport->lines()->where('material_key', $ciKey)->firstOrFail();
    $check($nextLine->minimum_stock === null && $stock($ciKey, $primary->id, $nextReport)->beginning_stock === '90.000000', 'New month requires manual MIN and inherits actual ending balance.');
    $nextDate = $ciJan->month->copy()->startOfMonth()->nextWeekday()->format('Y-m-d');
    $daily($nextReport, $ciKey, $nextDate, 'actual_out', '80');
    $beforeTransactions = A3DailyValue::orderBy('id')->get()->toArray();
    $correction = $stockImports->preview('beginning', $workbook($headers('beginning'), [['IMPORT', '000-CI-MAT', 'PCS', 120]]), $base);
    $stockImports->commit('beginning', $correction);
    $check($stock($ciKey, $primary->id, $nextReport)->beginning_stock === '110.000000' &&
        A3DailyValue::orderBy('id')->get()->toArray() === $beforeTransactions, 'Initial Beginning correction rolls forward without rewriting transactions.');
    foreach ([10, 25] as $invalidBeginning) {
        $invalid = $stockImports->preview('beginning', $workbook($headers('beginning'), [['IMPORT', '000-CI-MAT', 'PCS', $invalidBeginning]]), $base);
        $check($invalid->status === 'invalid' && str_contains(implode(' ', $invalid->rows->first()->errors), 'negatif'), 'Preview catches current and future daily negative stocks.');
    }
    $auto = $stockImports->preview('beginning', $workbook($headers('beginning', '2039-01'), [['IMPORT', '000-CI-MAT', 'PCS', 1]]),
        [...$base, 'period' => $ciJan->id]);
    $check($auto->status === 'invalid' &&
        ! $stockImports->template('beginning', [...$base, 'period' => $ciJan->id])['rows']->contains(fn ($row) => $row[1] === '000-CI-MAT'),
        'Carried Beginning cannot be imported or included in the template.');
    $minCorrection = $stockImports->preview('minimum', $workbook($headers('minimum'), [['IMPORT', '000-CI-MAT', 'PCS', 60]]), $base);
    $stockImports->commit('minimum', $minCorrection);
    $check($nextLine->fresh()->minimum_stock === null, 'Changing MIN does not rewrite existing later-month settings.');
    foreach ([
        [['IMPORT', '000-CI-MAT', 'PCS', -1]],
        [['IMPORT', '000-CI-MAT', 'PCS', '1.2345678']],
        [['IMPORT', '000-CI-MAT', 'PCS', '1.000,50']],
        [['IMPORT', '000-CI-MAT', 'PCS', '100000000000000']],
        [['IMPORT', '000-CI-MAT', 'PCS', 601]],
        [['IMPORT', '000-CI-MAT', 'PCS', null]],
        [['IMPORT', '000-CI-MAT', 'PCS', 1], ['IMPORT', '000-CI-MAT', 'PCS', 2]],
        [['IMPORT', 'UNKNOWN', 'PCS', 1]],
        [['IMPORT', '000-CI-MAT', 'BAD', 1]],
        [['BAD', '000-CI-MAT', 'PCS', 1]],
    ] as $invalidRows) {
        $invalid = $stockImports->preview('minimum', $workbook($headers('minimum'), $invalidRows), $base);
        $before = $snapshot();
        $check($invalid->status === 'invalid', 'MIN rejects malformed quantities, values above MAX, duplicate identities and blank files.');
        $reject(fn () => $stockImports->commit('minimum', $invalid), 'Invalid batches cannot commit.');
        $check($snapshot() === $before, 'Invalid imports leave all operational data unchanged.');
    }
    $invalidMinMax = $stockImports->preview('minimum', $workbook($headers('minimum'), [
        ['IMPORT', '000-CI-MAT', 'PCS', 60, 55],
    ]), $base);
    $check($invalidMinMax->status === 'invalid' &&
        str_contains(implode(' ', $invalidMinMax->rows()->firstOrFail()->errors), 'MIN tidak boleh melebihi MAX'),
        'MIN/MAX import rejects a pair where MIN exceeds MAX.');
    $reject(fn () => $stockImports->preview('minimum',
        $workbook($headers('minimum', '2039-01'), [['IMPORT', '000-CI-MAT', 'PCS', 1]]), $base),
        'Wrong-month template is rejected before preview.');
    $wrongSource = $stockImports->preview('minimum', $workbook($headers('minimum'), [['LOCAL', '000-CI-MAT', 'PCS', 1]]), [...$base, 'source' => 'IMPORT']);
    $check($wrongSource->status === 'invalid', 'Workbook cannot bypass selected SOURCE.');
    $stale = $stockImports->preview('minimum', $workbook($headers('minimum'), [['IMPORT', '000-CI-MAT', 'PCS', 1]]), $base);
    $a3->saveMaterialSettings($report->fresh(), ['revision' => $report->fresh()->revision, 'planning_revision' => PlanningState::current()->revision, 'line_id' => $pcs->id, 'address' => '9']);
    $reject(fn () => $stockImports->commit('minimum', $stale), 'State changes invalidate preview.');
    $expired = $stockImports->preview('minimum', $workbook($headers('minimum'), [['IMPORT', '000-CI-MAT', 'PCS', 1]]), $base);
    $expired->forceFill(['created_at' => now()->subMinutes(31)])->save();
    $reject(fn () => $stockImports->commit('minimum', $expired), 'Expired preview cannot commit.');
    $audit = app(AuditLogService::class);
    $auditBatch = $stockImports->preview('minimum', $workbook($headers('minimum'), [
        ['IMPORT', '000-CI-MAT', 'PCS', 2], ['LOCAL', '000-CI-MAT', 'PCS', 3],
    ]), $base);
    $before = $snapshot();
    app()->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $subject, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'a3.material.settings') {
                throw new RuntimeException('test audit failure');
            }

            return parent::record($action, $subject, $before, $after);
        }
    });
    $failure = false;
    try {
        app(A3StockSettingsImportService::class)->commit('minimum', $auditBatch);
    } catch (RuntimeException $e) {
        $failure = $e->getMessage() === 'test audit failure';
    } finally {
        app()->instance(AuditLogService::class, $audit);
    }
    $check($failure && $snapshot() === $before && $auditBatch->fresh()->status === 'preview', 'Audit failures roll back all settings, revisions and batch status.');
    $guard = app(MaterialMonthClosingGuard::class);
    app()->instance(MaterialMonthClosingGuard::class, new class extends MaterialMonthClosingGuard
    {
        public function isMaterialLocked(string $month, string $key, ?string $source = null): bool
        {
            return true;
        }
    });
    foreach (['beginning', 'minimum'] as $kind) {
        $locked = $stockImports->preview($kind, $workbook($headers($kind), [['IMPORT', '000-CI-MAT', 'PCS', 120]]), $base);
        $check($locked->status === 'invalid' && $stockImports->template($kind, $base)['rows']->isEmpty(), 'Closed material is rejected and excluded from '.$kind.' template.');
    }
    app()->instance(MaterialMonthClosingGuard::class, $guard);
    $warehouseUser = User::create(['name' => 'Warehouse importer', 'email' => 'stock-import-wh@example.invalid', 'password' => 'test-only', 'is_active' => true, 'warehouse_id' => $secondary->id]);
    $warehouseUser->roles()->attach(Role::where('name', 'Warehouse')->firstOrFail());
    auth()->guard('web')->setUser($warehouseUser->fresh());
    $check($http('GET', $path.'beginning', ['period' => $ciDec->id])->getStatusCode() === 200, 'Warehouse can open import for its assigned warehouse.');
    $check($http('GET', $path.'beginning', $base)->getStatusCode() === 403 &&
        $http('GET', $path.'beginning/template', $base)->getStatusCode() === 403 &&
        $uploadStock('beginning', $openingFile, $base)->getStatusCode() === 403, 'Warehouse cannot import into another warehouse through page, template or upload.');
    $check($http('GET', $path.'minimum', ['period' => $ciDec->id])->getStatusCode() === 200, 'Warehouse can access MIN import with A3 manage permission.');
    $whUpload = $uploadStock('minimum', $workbook($headers('minimum'), [['IMPORT', '000-CI-MAT', 'PCS', 40]]),
        ['period' => $ciDec->id, 'source' => 'IMPORT']);
    $whBatch = $latest('minimum');
    $runDomainJob($whBatch, 'minimum', 'preview');
    $check($whUpload->getStatusCode() === 302 &&
        $http('POST', $path.'minimum/'.$whBatch->id.'/commit', ['confirmed' => 1])->getStatusCode() === 302, 'Warehouse confirmation uses A3 permission rather than import manage.');
    $check($http('GET', $path.'overuse', ['period' => $ciDec->id])->getStatusCode() === 403 &&
        $http('GET', $path.'overuse/template', ['period' => $ciDec->id])->getStatusCode() === 403 &&
        $uploadStock('overuse', $workbook($headers('overuse'), [['IMPORT', '000-CI-MAT', 'PCS', 8]]),
            ['period' => $ciDec->id, 'source' => ''])->getStatusCode() === 403,
        'Only Admin can open, download or upload Overuse imports.');
    auth()->guard('web')->setUser($viewer);
    foreach (['beginning', 'minimum', 'overuse'] as $kind) {
        $check($http('GET', $path.$kind, ['period' => $ciDec->id])->getStatusCode() === 403 &&
            $http('GET', $path.$kind.'/template', $base)->getStatusCode() === 403, 'Viewer cannot access '.$kind.' import or template.');
    }
    auth()->guard('web')->setUser($user->fresh());
    $check($http('GET', $path.'minimum/'.$batch->id)->getStatusCode() === 404, 'Beginning batch cannot be used through MIN routes.');
    $other = User::create(['name' => 'Other importer', 'email' => 'stock-import-other@example.invalid', 'password' => 'test-only', 'is_active' => true]);
    $other->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->guard('web')->setUser($other->fresh());
    $check($http('GET', $path.'beginning/'.$batch->id)->getStatusCode() === 404 &&
        $http('GET', $path.'beginning/'.$batch->id.'/source')->getStatusCode() === 404, 'Other admins cannot inspect uploader batches or original files.');
} finally {
    DB::rollBack();
    auth()->guard('web')->setUser($user->fresh());
}
