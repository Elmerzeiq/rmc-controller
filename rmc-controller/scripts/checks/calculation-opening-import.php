<?php

use App\Jobs\ProcessDomainImport;
use App\Models\A3DailyValue;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\User;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationFormula;
use App\Services\ImportCalculationLevelImportService;
use App\Services\ImportCalculationOpeningImportService;
use App\Services\ImportCalculationService;
use App\Services\ImportService;
use App\Services\MaterialMonthClosingGuard;
use App\Services\QueuedDomainImportService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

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
    // Opening import checks use the parent's in-memory SQLite database and private storage.
    // The parent fixture transaction defers dispatch; run the queued handler explicitly.
    $runDomainJob = function ($batch, $kind, $phase) use ($check) {
        $check($batch->fresh()->status === ($phase === 'preview' ? 'queued' : 'commit_queued'), 'HTTP '.$kind.' '.$phase.' is queued before worker execution.');
        (new ProcessDomainImport($batch->id, $kind, $phase))->handle(app(QueuedDomainImportService::class));
        $batch->refresh();
    };
    $opening = app(ImportCalculationOpeningImportService::class);
    $levels = app(ImportCalculationLevelImportService::class);
    $localKey = $ci->key('000-CI-MAT', 'PCS', 'LOCAL');
    $data = ['period' => $ciDec->id, 'through' => $ciDec->id, 'source' => null];
    $headers = ['SOURCE', 'PART NO ERP', 'UNIT', 'STOK AWAL 2038-12'];
    $ci->save($ciPayload(['opening_stock' => '50', 'target_level' => '1.5']));
    $ci->save($ciPayload(['period' => $ciJan->id, 'target_level' => '1.25']));
    $ci->save($ciPayload(['material_key' => $kgCiKey, 'opening_stock' => '20', 'target_level' => '1']));
    $ci->save($ciPayload(['source' => 'LOCAL', 'material_key' => $localKey, 'opening_stock' => '10', 'target_level' => '0.5']));
    $path = '/calculation-import/opening-stock';
    $page = $http('GET', $path, ['period' => $ciDec->id, 'source' => '']);
    $check($page->getStatusCode() === 200, 'Opening upload page renders: '.$page->getContent());
    $xpath = $ciXpath($page);
    $check($xpath->query('//input[@name="file"]')->length === 1 &&
        $xpath->query('//input[@name="opening_stock" or @name="target_level"]')->length === 0 &&
        $xpath->query('//select[@name="through"]')->length === 0, 'Opening page contains only single-month import, without manual inputs or target fields.');
    $main = $ciXpath($http('GET', '/calculation-import', ['period' => $ciDec->id]));
    $check($main->query('//a[@data-import-opening-stock]')->length === 1 &&
        $main->query('//a[@data-input-opening-stock]')->length === 0, 'Calculation offers separate opening import and removes manual stock actions.');
    $check($http('POST', route('calculation-import.store'), $ciPayload(['opening_stock' => '999', 'target_level' => '9']))->getStatusCode() === 422,
        'The manual target endpoint cannot also change opening stock.');
    $template = $opening->template(collect([$ciDec]), null);
    $check($template['headers'] === $headers && $template['rows']->count() === $ci->materialOptions(null)->count(), 'Template contains selected month, eligible SOURCE and UNIT combinations.');
    $download = $http('GET', $path.'/template', ['period' => $ciDec->id, 'source' => '']);
    ob_start();
    $download->sendContent();
    $templateFile = $temp.'/opening-template.xlsx';
    file_put_contents($templateFile, ob_get_clean());
    $book = IOFactory::load($templateFile);
    $sheet = $book->getActiveSheet();
    $check($download->getStatusCode() === 200 && $sheet->rangeToArray('A1:D1')[0] === $headers, 'Excel template endpoint exports expected headers.');
    $style = $sheet->getColumnDimension('B')->getXfIndex();
    $check($style !== null && $book->getCellXfByIndex($style)->getNumberFormat()->getFormatCode() === '@', 'ERP template preserves leading zeros as text.');
    $book->disconnectWorksheets();
    $a3State = fn () => [
        A3Report::orderBy('id')->get()->toArray(),
        A3ReportLine::orderBy('id')->get()->toArray(),
        A3DailyValue::orderBy('id')->get()->toArray(),
    ];
    $beforeA3 = $a3State();
    $beforeInputs = ImportCalculationInput::orderBy('id')->get()->toArray();
    $file = $workbook($headers, [
        ['IMPORT', '000-CI-MAT', 'PCS', '75,5'],
        ['IMPORT', '000-CI-MAT', 'KG', 0],
        ['LOCAL', '000-CI-MAT', 'PCS', '100'],
        ['IMPORT', 'CI-UNUSED', 'PCS', null],
    ]);
    $upload = $httpKernel->handle(Request::create($path.'/preview', 'POST',
        ['period' => $ciDec->id, 'source' => ''], $cookies,
        ['file' => new UploadedFile($file, 'opening.xlsx', null, null, true)],
        ['HTTP_ACCEPT' => 'application/json']));
    $batch = ImportBatch::where('type', $opening::TYPE)->latest('id')->firstOrFail();
    $runDomainJob($batch, 'opening', 'preview');
    $check($upload->getStatusCode() === 302 && $batch->status === 'preview' && $batch->valid_rows === 3 &&
        $batch->summary['skipped_rows'] === 1, 'HTTP upload validates comma decimals, zero, SOURCE and blanks.');
    $check($beforeInputs === ImportCalculationInput::orderBy('id')->get()->toArray(), 'Preview never writes calculation inputs.');
    $preview = $http('GET', $path.'/'.$batch->id);
    $check($preview->getStatusCode() === 200 && str_contains($preview->getContent(), '75.5'), 'Preview renders old and new opening values.');
    $check($http('POST', $path.'/'.$batch->id.'/commit', [])->getStatusCode() === 422, 'Commit requires explicit confirmation.');
    $committed = $http('POST', $path.'/'.$batch->id.'/commit', ['confirmed' => 1]);
    $runDomainJob($batch, 'opening', 'commit');
    $check($committed->getStatusCode() === 302 && $batch->fresh()->status === 'committed', 'HTTP confirmation commits import.');
    $row = $ciRow($ciDec);
    $check($row['opening_stock'] === '75.500000' && $row['target_level'] === '1.500000', 'Opening import preserves existing target.');
    $check($ciRow($ciDec, $kgCiKey)['opening_stock'] === '0.000000' &&
        $ci->rows($ciDec, null, null, 'LOCAL')->firstWhere('material_key', $localKey)['opening_stock'] === '100.000000', 'UNIT and SOURCE balances remain independent.');
    $expected = $formula->calculate('75.5', $row['forecast'], $row['next_forecast'], '1.5', $row['snp']);
    $check($row['plan'] === $expected['plan'] && $row['stock_end'] === $expected['stock_end'] &&
        $ciRow($ciJan)['opening_stock'] === $row['stock_end'] && $ciRow($ciJan)['target_level'] === '1.250000', 'Opening change recalculates plan and carried balance with original monthly targets.');
    $check($beforeA3 === $a3State(), 'Opening import preserves A3 settings and actual transactions.');
    $saved = ImportCalculationInput::orderBy('id')->get()->toArray();
    $opening->commit($batch->fresh());
    $check($saved === ImportCalculationInput::orderBy('id')->get()->toArray(), 'Repeated confirmation does not duplicate revisions.');
    $check($http('GET', $path.'/'.$batch->id.'/source')->getStatusCode() === 200, 'Uploader can download original workbook.');
    $auto = $opening->preview($workbook(['SOURCE', 'PART NO ERP', 'UNIT', 'STOK AWAL 2039-01'],
        [['IMPORT', '000-CI-MAT', 'PCS', 999]]), [...$data, 'period' => $ciJan->id, 'through' => $ciJan->id]);
    $check($auto->status === 'invalid', 'Automatic carried stock cannot be overwritten by import.');
    $check(! $opening->template(collect([$ciJan]), 'IMPORT')['rows']->contains(fn ($row) => $row[1] === '000-CI-MAT' && $row[2] === 'PCS'), 'Template excludes automatic stock.');
    foreach ([
        [['IMPORT', '000-CI-MAT', 'PCS', -1]],
        [['IMPORT', '000-CI-MAT', 'PCS', '1.2345678']],
        [['IMPORT', '000-CI-MAT', 'PCS', '100000000000000']],
        [['IMPORT', '000-CI-MAT', 'PCS', '1.000,50']],
        [['IMPORT', '000-CI-MAT', 'PCS', 'IKUTI']],
        [['IMPORT', '000-CI-MAT', 'PCS', 1], ['IMPORT', '000-CI-MAT', 'PCS', 2]],
        [['IMPORT', 'UNKNOWN', 'PCS', 1]],
        [['IMPORT', '000-CI-MAT', 'BAD', 1]],
        [['IMPORT', '000-CI-MAT', 'PCS', null]],
    ] as $badRows) {
        $bad = $opening->preview($workbook($headers, $badRows), $data);
        $check($bad->status === 'invalid', 'Invalid quantities, duplicates, identities and empty files cannot commit.');
        $reject(fn () => $opening->commit($bad), 'Invalid import is rejected atomically.');
    }
    $reject(fn () => $opening->preview($workbook(['SOURCE', 'PART NO ERP', 'UNIT', 'STOK AWAL 2039-01'],
        [['IMPORT', '000-CI-MAT', 'PCS', 1]]), $data), 'Workbook from a different calculation month is rejected before preview.');
    $wrongSource = $opening->preview($workbook($headers, [['LOCAL', '000-CI-MAT', 'PCS', 1]]), [...$data, 'source' => 'IMPORT']);
    $check($wrongSource->status === 'invalid', 'Selected SOURCE cannot be bypassed in workbook.');
    $preciseFile = $workbook($headers, [['IMPORT', 'CI-UNUSED', 'PCS', null]]);
    $preciseBook = IOFactory::load($preciseFile);
    $preciseBook->getActiveSheet()->setCellValueExplicit('D2', '99999999999999.999999', DataType::TYPE_STRING);
    (new Xlsx($preciseBook))->save($preciseFile);
    $preciseBook->disconnectWorksheets();
    $precise = $opening->preview($preciseFile, $data);
    $check($precise->status === 'preview' && $precise->rows->first()->normalized_values['stocks']['2038-12-01'] === '99999999999999.999999', 'Maximum supported decimal remains exact.');
    $stale = $opening->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 1]]), $data);
    $ci->save($ciPayload(['target_level' => '2']));
    $reject(fn () => $opening->commit($stale), 'Changes after preview require upload again.');
    $expired = $opening->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 1]]), $data);
    $expired->forceFill(['created_at' => now()->subMinutes(31)])->save();
    $reject(fn () => $opening->commit($expired), 'Expired previews cannot commit.');
    $levelData = ['period' => $ciDec->id, 'through' => $ciDec->id, 'source' => 'IMPORT'];
    $levelBatch = $levels->preview($workbook(['SOURCE', 'PART NO ERP', 'UNIT', '2038-12'], [['IMPORT', '000-CI-MAT', 'PCS', '1.7']]), $levelData);
    $levels->commit($levelBatch);
    $check($ciRow($ciDec)['opening_stock'] === '75.500000' && $ciRow($ciDec)['target_level'] === '1.700000', 'Existing level import continues to work without modifying opening stock.');
    $guard = app(MaterialMonthClosingGuard::class);
    app()->instance(MaterialMonthClosingGuard::class, new class extends MaterialMonthClosingGuard
    {
        public function isMaterialLocked(string $month, string $key, ?string $source = null): bool
        {
            return true;
        }
    });
    $locked = $opening->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 9]]), $data);
    $check($locked->status === 'invalid' && $opening->template(collect([$ciDec]), null)['rows']->isEmpty(), 'Closed scope is rejected and excluded from template.');
    app()->instance(MaterialMonthClosingGuard::class, $guard);
    auth()->guard('web')->setUser($viewer);
    $check($http('GET', $path, ['period' => $ciDec->id])->getStatusCode() === 403, 'Viewers cannot access opening import.');
    auth()->guard('web')->setUser($user->fresh());
    $other = User::create(['name' => 'Other admin', 'email' => 'opening-other@example.invalid', 'password' => 'test-only', 'is_active' => true]);
    $other->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->guard('web')->setUser($other->fresh());
    $check($http('GET', $path.'/'.$batch->id)->getStatusCode() === 404 &&
        $http('GET', $path.'/'.$batch->id.'/source')->getStatusCode() === 404, 'Other administrators cannot access uploader batches or files.');
    auth()->guard('web')->setUser($user->fresh());
} finally {
    DB::rollBack();
}
