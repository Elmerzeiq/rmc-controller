<?php

use App\Models\A3DailyValue;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\AuditLog;
use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Services\AuditLogService;
use App\Services\ImportCalculationLevelImportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Target Excel checks use the parent runner's isolated SQLite database and private storage.
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $levels = app(ImportCalculationLevelImportService::class);
    $localKey = $ci->key('000-CI-MAT', 'PCS', 'LOCAL');
    $numericBom = $saveCiBom([...$ciFields, 'part_no_erp' => '000123', 'supplier_raw' => 'LEVEL-CHECK']);
    $numericKey = $ci->key('000123', 'PCS');
    $unusedKey = $ci->key('CI-UNUSED', 'PCS');
    $range = ['period' => $ciJan->id, 'through' => $ciFeb->id, 'source' => ''];
    $headers = ['SOURCE', 'PART NO ERP', 'UNIT', '2039-01', '2039-02'];
    $uploadLevel = function ($path, $data = [], $filename = 'targets.xlsx') use ($httpKernel, &$cookies, $range) {
        return $httpKernel->handle(Request::create('/calculation-import/input-level/preview', 'POST', [...$range, ...$data],
            $cookies, ['file' => new UploadedFile($path, $filename, null, null, true)], ['HTTP_ACCEPT' => 'application/json']));
    };
    $state = fn () => [
        ImportCalculationInput::orderBy('id')->get()->toArray(),
        A3Report::orderBy('id')->get()->toArray(), A3ReportLine::orderBy('id')->get()->toArray(),
        A3DailyValue::orderBy('id')->get()->toArray(), PlanningState::current()->toArray(),
    ];

    DB::beginTransaction();
    try {
        $editUrl = '/calculation-import/'.$ciKey.'/edit';
        $manualUrl = route('calculation-import.store');
        $list = $ciXpath($http('GET', '/calculation-import', ['period' => $ciJan->id, 'q' => '000-CI-MAT']));
        $check($list->query('//a[@data-ci-edit-target and contains(@href,"'.$editUrl.'") and contains(@href,"period='.$ciJan->id.'")]')->length === 1,
            'The projection table links to the target editor for the selected material and month.');
        $edit = $http('GET', $editUrl, ['period' => $ciJan->id, 'source' => 'IMPORT']);
        $editForm = $ciXpath($edit);
        $check($edit->getStatusCode() === 200 && $editForm->query('//form[@action="'.$manualUrl.'"]//input[@name="target_level"]')->length === 1 &&
            $editForm->query('//input[@name="opening_stock"]')->length === 0,
            'The manual form edits only the target for the selected material and month.');
        $before = $ciRow($ciJan);
        $localTarget = $ci->rows($ciJan, null, null, 'LOCAL')->firstWhere('material_key', $localKey)['target_level'];
        $payload = $ciPayload(['period' => $ciJan->id, 'source' => 'IMPORT', 'target_level' => '2,5']);
        $check($http('POST', $manualUrl, [...$payload, 'opening_stock' => '999'])->getStatusCode() === 422 &&
            $http('POST', $manualUrl, [...$payload, 'target_level' => '-1'])->getStatusCode() === 422,
            'Manual target input rejects opening stock changes and negative targets.');
        $check($http('POST', $manualUrl, $payload)->getStatusCode() === 302 &&
            $ciRow($ciJan)['target_level'] === '2.500000' && $ciRow($ciJan)['plan'] !== $before['plan'] &&
            $ciRow($ciJan)['opening_stock'] === $before['opening_stock'] &&
            $ci->rows($ciJan, null, null, 'LOCAL')->firstWhere('material_key', $localKey)['target_level'] === $localTarget,
            'Saving the target recalculates the selected plan and preserves opening stock and the other SOURCE.');
        $preview = $levels->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 3, null]]), [...$range, 'source' => null]);
        $check($preview->rows()->firstOrFail()->differences['2039-01-01']['before'] === '2.500000',
            'Excel preview reads the target saved through manual input.');
        $levels->commit($preview);
        $check($http('POST', $manualUrl, $payload)->getStatusCode() === 422 &&
            $ciRow($ciJan)['target_level'] === '3.000000',
            'A stale manual form cannot overwrite an Excel import.');
        $check($http('POST', $manualUrl, $ciPayload(['period' => $ciJan->id, 'source' => 'IMPORT', 'target_level' => '']))->getStatusCode() === 302 &&
            $ciRow($ciJan)['target_level'] === null && $ciRow($ciJan)['plan'] === null,
            'An empty target clears the selected month through the manual form.');
        auth()->guard('web')->setUser($viewer);
        $check($http('POST', $manualUrl, $payload)->getStatusCode() === 403 &&
            $ciXpath($http('GET', '/calculation-import', ['period' => $ciJan->id, 'q' => '000-CI-MAT']))->query('//a[@data-ci-edit-target]')->length === 0,
            'Viewers cannot submit or see manual target controls.');
    } finally {
        DB::rollBack();
        auth()->guard('web')->setUser($user->fresh());
    }

    $ciLevelFormResponse = $http('GET', '/calculation-import/input-level', $range);
    $form = $ciXpath($ciLevelFormResponse);
    $check($ciLevelFormResponse->getStatusCode() === 200 &&
        $form->query('//*[@data-level-import-upload]//form[@enctype="multipart/form-data"]//input[@name="file"]')->length === 1 &&
        $form->query('//select[@name="period"]')->length === 1 && $form->query('//select[@name="through"]')->length === 1 &&
        $form->query('//*[@data-import-level-form or @data-level-material]')->length === 0,
        'The previous multi-month editable table is replaced by an Excel upload with month and SOURCE selection.');
    $check($http('POST', '/calculation-import/input-level', ['entries' => []])->getStatusCode() === 405,
        'The removed editable-table endpoint no longer accepts bulk writes.');

    $templateResponse = $http('GET', '/calculation-import/input-level/template', $range);
    ob_start();
    $templateResponse->sendContent();
    $templatePath = $temp.'/level-template.xlsx';
    file_put_contents($templatePath, ob_get_clean());
    $templateBook = IOFactory::load($templatePath);
    $templateSheet = $templateBook->getActiveSheet();
    $check($templateResponse->getStatusCode() === 200 && $templateSheet->rangeToArray('A1:E1')[0] === $headers,
        'The template contains SOURCE, ERP, UNIT and the selected calendar months.');
    $columnStyle = $templateSheet->getColumnDimension('B')->getXfIndex();
    $check($columnStyle !== null && $templateBook->getCellXfByIndex($columnStyle)->getNumberFormat()->getFormatCode() === '@',
        'The ERP template column preserves leading zeros as text.');
    $check($templateSheet->getHighestRow() === $ci->materialOptions(null)->count() + 1,
        'The template prepopulates all active materials for the selected SOURCE filter.');
    $templateBook->disconnectWorksheets();
    $ci->save($ciPayload(['period' => $ciJan->id, 'target_level' => null]));
    $importOnly = $levels->template(collect([$ciDec, $ciJan]), 'IMPORT');
    $pcsTemplate = $importOnly['rows']->first(fn ($row) => $row[1] === '000-CI-MAT' && $row[2] === 'PCS');
    $kgTemplate = $importOnly['rows']->first(fn ($row) => $row[1] === '000-CI-MAT' && $row[2] === 'KG');
    $check($pcsTemplate[3] === '1.500000' && $pcsTemplate[4] === null && $kgTemplate[3] === '0.000000' &&
        $importOnly['rows']->every(fn ($row) => $row[0] === 'IMPORT'),
        'Template values include explicit saved targets and zero, with unfilled months left blank.');

    $file = $workbook($headers, [
        ['IMPORT', '000-CI-MAT', 'PCS', '2,0', '1.25'],
        ['IMPORT', '000-CI-MAT', 'KG', 3, 0],
        ['LOCAL', '000-CI-MAT', 'PCS', '0.7', '1.5'],
        ['IMPORT', '000123', 'PCS', 0.000001, null],
        ['IMPORT', 'CI-UNUSED', 'PCS', null, null],
    ]);
    $before = $state();
    $response = $uploadLevel($file);
    $batch = ImportBatch::where('type', ImportCalculationLevelImportService::TYPE)->latest('id')->firstOrFail();
    $check($response->getStatusCode() === 302 && $batch->status === 'preview' &&
        $batch->valid_rows === 4 && $batch->summary['skipped_rows'] === 1 && $state() === $before,
        'Preview accepts many materials, SOURCE values and months without writing targets or A3.');
    $first = $batch->rows()->where('line_number', 2)->firstOrFail();
    $check($first->normalized_values['targets'] === ['2039-01-01' => '2.000000', '2039-02-01' => '1.250000'] &&
        $first->differences['2039-01-01']['before'] === null &&
        $batch->rows()->where('line_number', 5)->first()->normalized_values['part_no_erp'] === '000123' &&
        Storage::disk('local')->exists($batch->stored_path),
        'Preview preserves decimal targets, month identity, ERP leading zeros and the original file.');
    $ciLevelPreviewResponse = $http('GET', '/calculation-import/input-level/'.$batch->id);
    $preview = $ciXpath($ciLevelPreviewResponse);
    $check($ciLevelPreviewResponse->getStatusCode() === 200 &&
        $preview->query('//*[@data-level-import-preview]//tbody/tr')->length === 5 &&
        $preview->query('//form[@data-level-import-confirm]//input[@name="confirmed" and @required]')->length === 1 &&
        $http('GET', '/calculation-import/input-level/'.$batch->id.'/source')->getStatusCode() === 200,
        'The preview shows all rows and requires explicit confirmation before saving.');
    $check($http('POST', '/calculation-import/input-level/'.$batch->id.'/commit')->getStatusCode() === 422 && $state() === $before,
        'Unconfirmed imports cannot write any target.');
    $commit = $http('POST', '/calculation-import/input-level/'.$batch->id.'/commit', ['confirmed' => 1]);
    $check($commit->getStatusCode() === 302 && $batch->fresh()->status === 'committed' &&
        $batch->fresh()->summary['changed_cells'] === 6 &&
        $ciRow($ciJan)['target_level'] === '2.000000' && $ciRow($ciFeb)['target_level'] === '1.250000' &&
        $ciRow($ciJan, $kgCiKey)['target_level'] === '3.000000' && $ciRow($ciFeb, $kgCiKey)['target_level'] === '0.000000' &&
        $ci->rows($ciJan, null, null, 'LOCAL')->firstWhere('material_key', $localKey)['target_level'] === '0.700000',
        'Confirmation saves distinct per-material/month targets, including decimal commas, fractional values and zero.');
    $after = $state();
    $check($ciRow($ciJan)['plan'] === '25' && $ciRow($ciJan)['stock_end'] === '105.000000' &&
        $ciRow($ciFeb)['opening_stock'] === '105.000000' && $ciRow($ciFeb)['stock_end'] === '60.000000' &&
        $ciRow($ciDec)['stock_end'] === '215.000000',
        'Excel targets recalculate SNP-rounded PO and subsequent balances without changing earlier months.');
    $check($ciRow($ciJan)['input']->opening_stock === '777.000000' &&
        array_slice($after, 1) === array_slice($before, 1) &&
        ! ImportCalculationInput::where('material_key', $unusedKey)->exists(),
        'Target imports preserve opening stock, planning state, all A3 data and untouched blank materials.');
    $check($http('POST', '/calculation-import/input-level/'.$batch->id.'/commit', ['confirmed' => 1])->getStatusCode() === 302 &&
        $state() === $after, 'Replaying confirmation is idempotent.');
    $again = $levels->preview($file, [...$range, 'source' => null]);
    $levels->commit($again);
    $check($state() === $after && $again->fresh()->summary['changed_cells'] === 0,
        'Reimporting the same workbook does not add revisions or change target balances.');

    $export = $http('GET', '/calculation-import', ['period' => $ciJan->id, 'q' => '000-CI-MAT', 'export' => 1]);
    ob_start();
    $export->sendContent();
    $exportPath = $temp.'/level-result.xlsx';
    file_put_contents($exportPath, ob_get_clean());
    $exportBook = IOFactory::load($exportPath);
    $sheet = $exportBook->getActiveSheet();
    $pcsRow = $sheet->getCell('I2')->getValue() === 'PCS' ? 2 : 3;
    $check($sheet->getCell('K'.$pcsRow)->getValue() == 25 && $sheet->getCell('M'.$pcsRow)->getValue() == 105 &&
        $sheet->getCell('R'.$pcsRow)->getValue() == 60,
        'Calculation Excel export follows the targets saved through import.');
    $exportBook->disconnectWorksheets();

    $blank = $levels->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', null, null]]), [...$range, 'source' => null]);
    $check($blank->status === 'invalid' && $blank->summary['skipped_rows'] === 1,
        'An entirely unfilled template cannot be confirmed as a target update.');
    $reset = $levels->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 'IKUTI', null]]), [...$range, 'source' => null]);
    $levels->commit($reset);
    $check($ciRow($ciJan)['target_level'] === null && $ciRow($ciJan)['plan'] === null &&
        $ciRow($ciDec)['target_level'] === '1.500000' &&
        $ciRow($ciFeb)['target_level'] === '1.250000' && $ciRow($ciJan)['input']->opening_stock === '777.000000',
        'IKUTI removes only the selected monthly target without inheriting; a blank cell preserves its existing target.');
    $saved = $state();

    foreach ([
        [['IMPORT', 'NO-SUCH-MATERIAL', 'PCS', 1, 2]],
        [['IMPORT', '000-CI-MAT', 'BAD-UNIT', 1, 2]],
        [['LOCAL', '000-CI-MAT', 'KG', 1, 2]],
        [['IMPORT', '000-CI-MAT', 'PCS', -1, 2]],
        [['IMPORT', '000-CI-MAT', 'PCS', '1000000', 2]],
        [['IMPORT', '000-CI-MAT', 'PCS', '0.0000001', 2]],
        [['IMPORT', '000-CI-MAT', 'PCS', '1.000.000', 2]],
        [['IMPORT', '000-CI-MAT', 'PCS', 1, 2], ['IMPORT', '000-CI-MAT', 'PCS', 3, 4]],
        [['IMPORT', '000-CI-MAT', 'PCS', 1, 2], ['IMPORT', 'UNKNOWN', 'PCS', 1, 2]],
    ] as $badRows) {
        $bad = $levels->preview($workbook($headers, $badRows), [...$range, 'source' => null]);
        $check($bad->status === 'invalid', 'Invalid material, UNIT, target, uncached formula or duplicate blocks preview: '.json_encode($badRows));
        $reject(fn () => $levels->commit($bad), 'Invalid imports cannot commit a valid subset.');
        $check($state() === $saved, 'Rejected target imports leave every operational value unchanged.');
    }
    foreach ([
        ['SOURCE', 'PART NO ERP', '2039-01', '2039-02'],
        ['SOURCE', 'PART NO ERP', 'UNIT', '2039-01', 'Jan-2039'],
        ['SOURCE', 'PART NO ERP', 'UNIT', '2039-01', '2039-03'],
    ] as $badHeaders) {
        $batchCount = ImportBatch::count();
        $reject(fn () => $levels->preview($workbook($badHeaders, [['IMPORT', '000-CI-MAT', 'PCS', 1, 2]]), [...$range, 'source' => null]),
            'Missing or duplicate required headers reject the upload before preview.');
        $check(ImportBatch::count() === $batchCount, 'Invalid stock level headers do not create a batch.');
    }
    $extraMonth = $levels->preview($workbook([...$headers, '2039-03'], [['IMPORT', '000-CI-MAT', 'PCS', 1, 2, 99]]), [...$range, 'source' => null]);
    $check($extraMonth->status === 'preview' && $extraMonth->headers === $headers &&
        $extraMonth->rows()->firstOrFail()->raw_values === ['IMPORT', '000-CI-MAT', 'PCS', 1, 2],
        'Months outside the selected range are ignored when all required headers are present.');
    $formulaFile = $workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', '=1+2', 2]]);
    $cachedFormula = $levels->preview($formulaFile, [...$range, 'source' => null]);
    $check($cachedFormula->status === 'preview' && $cachedFormula->rows()->first()->normalized_values['targets']['2039-01-01'] === '3.000000',
        'Numeric formula caches are read without recalculating the workbook.');
    $zip = new ZipArchive;
    $zip->open($formulaFile);
    $xml = new DOMDocument;
    $xml->loadXML($zip->getFromName('xl/worksheets/sheet1.xml'));
    $xpath = new DOMXPath($xml);
    $xpath->registerNamespace('x', $xml->documentElement->namespaceURI);
    foreach ($xpath->query('//x:c[@r="D2"]/x:v') as $cached) {
        $cached->parentNode->removeChild($cached);
    }
    $zip->addFromString('xl/worksheets/sheet1.xml', $xml->saveXML());
    $zip->close();
    $uncached = $levels->preview($formulaFile, [...$range, 'source' => null]);
    $check($uncached->status === 'invalid' && str_contains(implode(' ', $uncached->rows()->first()->errors), 'Formula'),
        'A formula without a numeric cached result is rejected rather than used as a target.');
    $mixedSource = $levels->preview($file, [...$range, 'source' => 'IMPORT']);
    $check($mixedSource->status === 'invalid', 'SOURCE-specific imports reject a row from another SOURCE.');
    $check($uploadLevel($file, [], 'targets.txt')->getStatusCode() === 422 &&
        $uploadLevel($file, ['period' => 999999])->getStatusCode() === 422 &&
        $uploadLevel($file, ['through' => $ciDec->id])->getStatusCode() === 422,
        'Upload validation rejects invalid extensions, unknown periods and reversed ranges.');

    DB::beginTransaction();
    try {
        $numericFile = $workbook($headers, [['IMPORT', 123, 'PCS', '2,5', null]]);
        $numericBook = IOFactory::load($numericFile);
        $numericBook->getActiveSheet()->getStyle('B2')->getNumberFormat()->setFormatCode('000000');
        (new Xlsx($numericBook))->save($numericFile);
        $numericBook->disconnectWorksheets();
        $numericPreview = $levels->preview($numericFile, [...$range, 'source' => null]);
        $check($numericPreview->status === 'preview' && $numericPreview->rows()->first()->normalized_values['part_no_erp'] === '000123',
            'Formatted numeric ERP cells retain their visible leading zeros.');
        $alias = $levels->preview($workbook(['SOURCE', 'PART NO ERP', 'UNIT', 'Jan-2039', 'Februari 2039'],
            [['IMPORT', '000-CI-MAT', 'PCS', 2, 3]]), [...$range, 'source' => null]);
        $check($alias->status === 'preview', 'Readable English and Indonesian month headers map to the selected months.');
    } finally {
        DB::rollBack();
    }
    foreach (['target', 'planning', 'period', 'expired'] as $change) {
        DB::beginTransaction();
        try {
            $stale = $levels->preview($file, [...$range, 'source' => null]);
            match ($change) {
                'target' => $ci->save($ciPayload(['period' => $ciJan->id, 'target_level' => '4'])),
                'planning' => PlanningState::query()->increment('revision'),
                'period' => PlanningPeriod::create(['month' => '2045-01-01']),
                'expired' => $stale->forceFill(['created_at' => now()->subMinutes(31)])->save(),
            };
            $staleState = $state();
            $reject(fn () => $levels->commit($stale), 'Changes to targets/planning/periods or an expired preview require upload again.');
            $check($state() === $staleState, 'A stale import cannot overwrite newer data.');
        } finally {
            DB::rollBack();
        }
    }

    $rollback = $levels->preview($workbook($headers, [['IMPORT', '000-CI-MAT', 'PCS', 4, 5]]), [...$range, 'source' => null]);
    $auditService = app(AuditLogService::class);
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'calculation.level_import.commit') {
                throw new RuntimeException('Synthetic level import audit failure');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    try {
        $failed = false;
        try {
            app(ImportCalculationLevelImportService::class)->commit($rollback);
        } catch (RuntimeException $e) {
            $failed = $e->getMessage() === 'Synthetic level import audit failure';
        }
        $check($failed && $state() === $saved && $rollback->fresh()->status === 'preview',
            'Audit failure rolls back every target, revision and batch status.');
    } finally {
        $app->instance(AuditLogService::class, $auditService);
    }

    $year = collect(range(0, 12))->map(fn ($offset) => PlanningPeriod::create([
        'month' => CarbonImmutable::parse('2040-01-01')->addMonths($offset)->format('Y-m-d'),
    ]));
    $yearRange = ['period' => $year[0]->id, 'through' => $year[11]->id, 'source' => 'IMPORT'];
    $yearFile = $workbook(['SOURCE', 'PART NO ERP', 'UNIT', ...$year->take(12)->map(fn ($period) => $period->month->format('Y-m'))->all()],
        [['IMPORT', '000-CI-MAT', 'PCS', ...range(1, 12)]]);
    $yearBatch = $levels->preview($yearFile, $yearRange);
    $levels->commit($yearBatch);
    $check($yearBatch->fresh()->summary['changed_cells'] === 12 &&
        ImportCalculationInput::where('material_key', $ciKey)->whereBetween('month', ['2040-01-01', '2040-12-01'])->count() === 12,
        'One workbook imports twelve distinct monthly targets for a material.');
    $check($http('GET', '/calculation-import/input-level', [...$yearRange, 'through' => $year[12]->id])->getStatusCode() === 422 &&
        $uploadLevel($yearFile, [...$yearRange, 'through' => $year[12]->id])->getStatusCode() === 422,
        'Display and upload reject a range longer than twelve months.');

    auth()->guard('web')->setUser($viewer);
    $check($http('GET', '/calculation-import/input-level', $range)->getStatusCode() === 403 &&
        $http('GET', '/calculation-import/input-level/template', $range)->getStatusCode() === 403 &&
        $uploadLevel($file)->getStatusCode() === 403 &&
        $http('POST', '/calculation-import/input-level/'.$batch->id.'/commit', ['confirmed' => 1])->getStatusCode() === 403,
        'Read-only users cannot upload, download templates or commit target imports.');
    auth()->guard('web')->setUser($staff);
    $check($http('GET', '/calculation-import/input-level/'.$batch->id)->getStatusCode() === 404 &&
        $http('GET', '/calculation-import/input-level/'.$batch->id.'/source')->getStatusCode() === 404,
        'Another manager cannot read someone else private preview or original file.');
    auth()->guard('web')->setUser($user->fresh());
    $soBatch = ImportBatch::where('type', 'SO')->firstOrFail();
    $check($http('GET', '/calculation-import/input-level/'.$soBatch->id)->getStatusCode() === 404,
        'The target import endpoint cannot expose batches from another module.');
} finally {
    DB::rollBack();
    auth()->guard('web')->setUser($user->fresh());
}
