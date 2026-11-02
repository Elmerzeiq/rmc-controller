<?php

use App\Http\Controllers\BomController;
use App\Http\Controllers\BomConversionController;
use App\Http\Controllers\BomImportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\PlanningCycleController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\SoImportController;
use App\Http\Requests\BomRequest;
use App\Http\Requests\ImportPreviewRequest;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\Permission;
use App\Models\PlanningCycle;
use App\Models\Role;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BomConversionService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\CycleLockService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportDiffService;
use App\Services\ImportService;
use App\Services\ImportValidationService;
use App\Services\PlanningPeriodService;
use App\Services\ReportExportService;
use App\Services\SalesOrderDataService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Integration checks use only an in-memory database and a private temporary directory.
if (PHP_SAPI !== 'cli') {
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null,
    'session.driver' => 'array',
    'cache.default' => 'array',
    'logging.default' => 'null',
]);
DB::purge('sqlite');
$app->instance(
    CycleLockService::class,
    new class extends CycleLockService
    {
        public function masters(callable $callback): mixed
        {
            return $callback();
        }
    },
);
$temp = sys_get_temp_dir().'/rmc-bom-check-'.bin2hex(random_bytes(8));
mkdir($temp);
config(['filesystems.disks.local.root' => $temp]);
Storage::forgetDisk('local');
$checks = 0;
$fixture = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$reject = function (callable $action, string $message) use ($check) {
    try {
        $action();
    } catch (ValidationException $e) {
        $check(true, $message);

        return;
    }
    throw new RuntimeException($message);
};
$workbook = function (array $headers, array $rows) use ($temp, &$fixture) {
    $path = $temp.'/fixture-'.++$fixture.'.xlsx';
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([$headers, ...$rows], null, 'A1', true);
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};
$bomRow = function (string $fg, string $material, string $source, string $use): array {
    $values = [
        'part_no_fg_erp' => $fg,
        'part_no_erp' => $material,
        'source' => $source,
        'use' => $use,
        'supplier_raw' => 'CHECK-SUPPLIER',
    ];

    return array_map(fn ($field) => $values[$field] ?? null, array_values(ExcelHeaderMapper::BOM));
};
$soRow = function (string $fg, string $destination, array $quantities): array {
    return [
        'CHECK-CUSTOMER',
        'Check customer',
        $destination,
        'Check model',
        'MODEL',
        'external-part',
        $fg,
        ...$quantities,
    ];
};

try {
    $removedTables = [
        'calculation_run_items',
        'calculation_runs',
        'warehouse_stocks',
        'calculation_inputs',
        'forecast_marketing',
        'bom_period_values',
        'warehouses',
        'units',
        'suppliers',
        'part_fgs',
        'materials',
        'bom_items',
        'bom_master_state',
        'customers',
    ];
    $check(
        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0,
        'New baseline migrations must run without any previous migration files.',
    );
    $check(
        DB::table('migrations')->count() === 15 && count(Schema::getTableListing(null, false)) === 16,
        'Baseline must contain 15 migrations and 16 tables including the migration repository.',
    );
    foreach ($removedTables as $table) {
        $check(! Schema::hasTable($table), 'Baseline must not create '.$table.'.');
    }
    $check(
        app(BomMasterService::class)->revision() === 0,
        'An empty master must have revision zero without a separate state table.',
    );
    $columns = array_values(
        array_diff(Schema::getColumnListing('bom_master'), [
            'id',
            'import_batch_id',
            'is_current',
            'is_active',
            'created_at',
            'updated_at',
        ]),
    );
    $check(
        $columns === array_values(ExcelHeaderMapper::BOM),
        'The single BOM table must contain exactly the sixteen source fields plus version and import metadata.',
    );
    $check(
        ! Schema::hasColumn('sales_order_rows', 'part_fg_id'),
        'SO must match ERP text directly without a separate FG foreign key.',
    );
    $check(
        ! Schema::hasColumn('sales_order_rows', 'customer_id'),
        'Customer values must be stored directly without a customer foreign key.',
    );
    $check(
        Artisan::call('migrate:rollback', ['--database' => 'sqlite', '--force' => true]) === 0,
        'All baseline migrations must roll back in foreign-key order.',
    );
    $check(
        Schema::getTableListing(null, false) === ['migrations'] && DB::table('migrations')->count() === 0,
        'Rollback must remove every baseline table.',
    );
    $check(
        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0,
        'Baseline migrations must run again after a complete rollback.',
    );
    $user = User::create([
        'name' => 'BOM check',
        'email' => 'bom-check@example.invalid',
        'password' => bin2hex(random_bytes(20)),
        'is_active' => true,
    ]);
    auth()->login($user);
    $numbers = app(ImportValidationService::class);
    foreach (
        [
            ['2,344', '2.344000'],
            ['1,05', '1.050000'],
            ['2.344', '2.344000'],
            ['3000', '3000.000000'],
            [chr(194).chr(160).'2,344'.chr(194).chr(160), '2.344000'],
        ] as [$raw, $expected]
    ) {
        $errors = [];
        $value = $numbers->number($raw, 'USE', $errors, false, true);
        $check(
            $value === $expected && ! $errors,
            'BOM numbers must support decimal commas and points without losing precision.',
        );
    }
    foreach (['1.234,56', '1,234.56', '2,,344', '2,3440000', '-1,05', '1000000000000'] as $raw) {
        $errors = [];
        $value = $numbers->number($raw, 'USE', $errors, false, true);
        $check(
            $value === null && (bool) $errors,
            'Mixed separators, invalid precision, negative values and excessive quantities must be rejected.',
        );
    }
    $errors = [];
    $value = $numbers->number('2,344', 'SO quantity', $errors);
    $check(
        $value === null && (bool) $errors,
        'BOM decimal comma support must not silently change the SO numeric format.',
    );
    $errors = [];
    $value = $numbers->text(chr(194).chr(160), 'MODEL CODE', $errors);
    $check($value === null && ! $errors, 'A nonbreaking space in an optional BOM field must be treated as blank.');
    $legacyCycle = PlanningCycle::create([
        'name' => 'Empty cycle',
        'base_month' => '2025-01-01',
        'end_month' => '2025-02-01',
        'created_by' => $user->id,
    ]);
    $legacyCycle->periods()->create(['month' => '2025-01-01']);
    $legacyCycle->periods()->create(['month' => '2025-02-01']);
    $legacyBatch = ImportBatch::create([
        'user_id' => $user->id,
        'type' => 'BOM',
        'mode' => 'master',
        'status' => 'committed',
        'filename' => 'unit-reference.xlsx',
        'file_hash' => str_repeat('a', 64),
        'headers' => [],
        'header_mapping' => [],
        'summary' => [],
    ]);
    BomMaster::create([
        'import_batch_id' => $legacyBatch->id,
        'part_no_fg_erp' => 'LEGACY-FG',
        'part_no_erp' => 'LEGACY-MAT',
        'source' => 'LOCAL',
        'use' => '9',
        'is_active' => true,
        'is_current' => true,
    ]);
    $check(
        BomMaster::currentMaster()->count() === 1,
        'Reusable master BOM must work directly on the baseline without a cycle or migration backfill.',
    );

    $imports = app(ImportService::class);
    $master = app(BomMasterService::class);
    $reject(
        fn () => $imports->preview('FORECAST', [], ''),
        'Unsupported forecast imports must be rejected before touching removed tables.',
    );
    $legacyForecast = ImportBatch::create([
        'planning_cycle_id' => $legacyCycle->id,
        'user_id' => $user->id,
        'type' => 'FORECAST',
        'mode' => 'continue',
        'status' => 'preview',
        'base_month' => '2025-01-01',
        'end_month' => '2025-02-01',
        'filename' => 'legacy-forecast.xlsx',
        'file_hash' => str_repeat('b', 64),
        'headers' => [],
        'header_mapping' => [],
        'summary' => [],
    ]);
    $reject(fn () => $imports->commit($legacyForecast), 'Legacy forecast previews must not commit after cleanup.');
    $expectedHeaders = [
        'Div',
        'CUSTOMER',
        'MODEL NAME',
        'MODEL CODE',
        'PART NO FG',
        'PART NO FG ERP',
        'VALIDASI SO',
        'SOURCE',
        'SUPPLIER',
        'STATUS',
        'CATEGORY',
        'PART NO ERP',
        'PART NO OLD',
        'SNP',
        'USE',
        'RASIO NG',
    ];
    $check(
        array_keys(ExcelHeaderMapper::BOM) === $expectedHeaders,
        'BOM headers must match the exact 16 columns and order requested by the user.',
    );
    $expectedSoHeaders = [
        'Customer Code',
        'Customer Name',
        'Destination',
        'Model Name',
        'Model Code',
        'PART NO.',
        'Erp No',
    ];
    $check(
        array_keys(ExcelHeaderMapper::SO) === $expectedSoHeaders,
        'SO must use exactly the seven identity columns in the requested order.',
    );
    $bomFile = $workbook(array_keys(ExcelHeaderMapper::BOM), [
        $bomRow('FG-A', 'MAT-L1', 'LOCAL', '2'),
        $bomRow('FG-A', 'MAT-L2', 'LOCAL', '0.5'),
        $bomRow('FG-A', 'MAT-I', 'IMPORT', '3'),
        $bomRow('FG-B', 'MAT-L1', 'LOCAL', '4'),
    ]);
    $batch = $imports->preview('BOM', [], $bomFile);
    $check(
        $batch->status === 'preview' && $batch->base_month === null && $batch->planning_cycle_id === null,
        'Master BOM preview must work without cycle or month.',
    );
    $imports->commit($batch);
    $afterImportRevision = $master->revision();
    $reprocessed = $imports->reprocess($batch);
    $check(
        $reprocessed->status === 'preview' &&
            $reprocessed->mode === 'master' &&
            $reprocessed->planning_cycle_id === null,
        'BOM reprocess must create a preview using only the sixteen source fields.',
    );
    $check($master->revision() === $afterImportRevision, 'Creating a BOM preview must not change the master revision.');
    $check(
        PlanningCycle::count() === 1 && ! Schema::hasTable('bom_period_values'),
        'BOM import must work without cycles or legacy monthly tables.',
    );
    $check(
        BomMaster::currentMaster()->where('part_no_fg_erp', 'FG-A')->count() === 3,
        'One FG must retain all three material rows.',
    );
    $bomCount = BomMaster::currentMaster()->count();
    $soFile = $workbook(
        [...array_keys(ExcelHeaderMapper::SO), 'Nov-26', 'Dec-26'],
        [$soRow('FG-A', 'A', [100, 10]), $soRow('FG-A', 'B', [20, 0]), $soRow('FG-B', 'A', [3, 4])],
    );
    $soData = ['mode' => 'new', 'cycle_name' => 'SO cycle', 'base_month' => '2026-11', 'end_month' => '2026-12'];
    $reject(
        fn () => $imports->preview('SO', ['mode' => 'new', 'cycle_name' => 'Missing month'], $soFile),
        'SO import must reject an upload without a selected forecast month.',
    );
    $missingQuantity = $imports->preview(
        'SO',
        [...$soData, 'cycle_name' => 'Missing quantity'],
        $workbook($expectedSoHeaders, [$soRow('FG-A', 'A', [])]),
    );
    $check(
        $missingQuantity->status === 'invalid',
        'SO must require quantity columns for the selected forecast months.',
    );
    $so = $imports->preview('SO', $soData, $soFile);
    $check(
        $so->status === 'preview',
        'Known FG SO must pass validation: '.
            json_encode([$so->summary['errors'], $so->rows()->pluck('errors')->all()]),
    );
    $so = $imports->commit($so);
    $cycle = $so->cycle;
    $periods = $cycle->periods()->orderBy('month')->get();
    $nov = $periods[0];
    $dec = $periods[1];
    $check(
        BomMaster::currentMaster()->count() === $bomCount,
        'SO must only read the BOM table and never create BOM masters.',
    );
    // SO customer identity belongs to the source row, without a separate master.
    DB::beginTransaction();
    try {
        $beforeBom = BomMaster::orderBy('id')->get()->toJson();
        $rawCustomer = $soRow('FG-A', 'RAW', [7]);
        $rawCustomer[0] = '0007';
        $rawCustomer[1] = 'Customer from SO only';
        $customerBatch = $imports->commit(
            $imports->preview(
                'SO',
                ['mode' => 'new', 'cycle_name' => 'Raw customer source', 'base_month' => '2027-01'],
                $workbook([...$expectedSoHeaders, 'Jan-27'], [$rawCustomer]),
            ),
        );
        $stored = SalesOrderRow::where('import_batch_id', $customerBatch->id)->firstOrFail();
        $check(
            $stored->customer_code === '0007' && $stored->customer_name === 'Customer from SO only',
            'SO must preserve a new customer code with leading zeros and its source name without a customer master.',
        );
        $check(
            BomMaster::orderBy('id')->get()->toJson() === $beforeBom,
            'Importing a customer from SO must not overwrite the CUSTOMER source field in BOM.',
        );
        $customerPreview = $imports->reprocess($customerBatch);
        $check(
            $customerPreview->status === 'preview' &&
                $customerPreview->rows()->first()->normalized_values['customer_code'] === '0007',
            'SO reprocess must preserve customer identity without creating or querying a master.',
        );
        $sourceExport = app(ReportExportService::class)->batch($customerBatch);
        ob_start();
        $sourceExport->sendContent();
        $customerBinary = ob_get_clean();
        $customerPath = $temp.'/customer-source.xlsx';
        file_put_contents($customerPath, $customerBinary);
        $customerBook = IOFactory::load($customerPath);
        $customerSheet = $customerBook->getActiveSheet();
        $check(
            $customerSheet->getCell('A2')->getValue() === '0007' &&
                $customerSheet->getCell('A2')->getDataType() === 's' &&
                $customerSheet->getCell('B2')->getValue() === 'Customer from SO only',
            'SO source export must retain the original customer code and name.',
        );
        $customerBook->disconnectWorksheets();
    } finally {
        DB::rollBack();
    }
    $conversion = app(BomConversionService::class);
    $periodIds = $periods->pluck('id')->all();
    $conversionRows = $conversion->convert($conversion->items($cycle, $periodIds)->get(), $cycle, $periodIds);
    $check(
        $conversionRows->count() === 4,
        'BOM conversion must list each ordered FG/material relation once across SO destinations.',
    );
    $detail = $conversionRows->first(
        fn ($row) => $row['bom']->part_no_fg_erp === 'FG-A' && $row['bom']->part_no_erp === 'MAT-L2',
    );
    $check(
        $detail['months'][$nov->id] === ['quantity' => '120.000000', 'requirement' => '60.000000'] &&
            $detail['months'][$dec->id]['requirement'] === '5.000000',
        'Conversion must sum SO quantities per FG/month before multiplying each BOM material USE.',
    );
    $combined = $conversionRows
        ->filter(fn ($row) => $row['bom']->part_no_erp === 'MAT-L1')
        ->reduce(fn ($total, $row) => bcadd($total, $row['months'][$nov->id]['requirement'], 6), '0.000000');
    $check(
        $combined === '252.000000',
        'Conversion must sum material contributions from both destinations and shared materials.',
    );
    $check(
        $conversion->items($cycle, $periodIds, 'LOCAL')->count() === 3 &&
            $conversion->items($cycle, $periodIds, 'IMPORT')->count() === 1,
        'Conversion must support both sources without mixing or duplicating BOM rows.',
    );
    $check(
        $conversion->items($cycle, $periodIds, null, 'MAT-L2')->count() === 1 &&
            $conversion->items($cycle, $periodIds, null, 'CHECK-SUPPLIER')->count() === 4 &&
            $conversion->items($cycle, $periodIds, null, 'NO-MATCH')->count() === 0,
        'Conversion search must filter by BOM material and supplier.',
    );
    DB::beginTransaction();
    try {
        $caseRow = SalesOrderRow::where('import_batch_id', $so->id)
            ->where('erp_no', 'FG-A')
            ->where('destination', 'A')
            ->firstOrFail();
        $caseRow->update(['erp_no' => 'fg-a']);
        $caseResult = $conversion
            ->convert($conversion->items($cycle, [$nov->id], null, 'MAT-L2')->get(), $cycle, [$nov->id])
            ->first();
        $check(
            $caseResult['months'][$nov->id]['quantity'] === '20.000000' &&
                $conversion->coverage($cycle, [$nov->id])['unmatched']->all() === ['fg-a'],
            'ERP matching must remain case-sensitive without FG ids.',
        );
    } finally {
        DB::rollBack();
    }
    $coverage = $conversion->coverage($cycle, $periodIds);
    $check(
        $coverage['unmatched']->isEmpty() && ! $coverage['missing_period_ids'],
        'Complete SO/BOM coverage must have no missing references or months.',
    );
    $check(
        $conversion->items($legacyCycle, $legacyCycle->periods()->pluck('id')->all())->count() === 0,
        'Conversion must not include SO demand from another planning cycle.',
    );
    DB::beginTransaction();
    try {
        $tube = BomMaster::currentMaster()->where('part_no_erp', 'MAT-I')->firstOrFail();
        $tube->update(['use' => '2.344', 'rasio_ng' => '1.05']);
        $tubeRows = $conversion->convert($conversion->items($cycle, [$nov->id], 'IMPORT')->get(), $cycle, [$nov->id]);
        $check(
            $tubeRows->first()['months'][$nov->id]['requirement'] === '281.280000',
            'Conversion must preserve decimal USE and must not multiply RASIO NG into total qty SO times USE.',
        );
        $original = SalesOrderRow::where('import_batch_id', $so->id)
            ->where('destination', 'A')
            ->where('erp_no', 'FG-A')
            ->firstOrFail();
        $fake = $original->replicate();
        $fake->import_batch_id = $missingQuantity->id;
        $fake->save();
        $fake->quantities()->create(['planning_period_id' => $nov->id, 'quantity' => '999']);
        $withoutPreview = $conversion->convert(
            $conversion->items($cycle, $periodIds, 'IMPORT')->get(),
            $cycle,
            $periodIds,
        );
        $check(
            $withoutPreview->first()['months'][$nov->id]['quantity'] === '120.000000',
            'Preview or invalid import quantities must not enter BOM conversion.',
        );
        $original->update(['erp_no' => 'UNMATCHED-ERP']);
        $unmatchedConversion = $conversion->convert(
            $conversion->items($cycle, $periodIds, 'IMPORT')->get(),
            $cycle,
            $periodIds,
        );
        $check(
            $unmatchedConversion->first()['months'][$nov->id]['quantity'] === '20.000000' &&
                $conversion->coverage($cycle, $periodIds)['unmatched']->all() === ['UNMATCHED-ERP'],
            'Matching must require Erp No equal to PART NO FG ERP, and unmatched SO must not inflate material totals.',
        );
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        SalesOrderQuantity::where('planning_period_id', $dec->id)
            ->whereHas('row', fn ($q) => $q->where('erp_no', 'FG-A'))
            ->update(['quantity' => '0']);
        $zero = $conversion
            ->convert($conversion->items($cycle, [$dec->id], null, 'MAT-L2')->get(), $cycle, [$dec->id])
            ->first();
        $check(
            $zero['months'][$dec->id] === ['quantity' => '0.000000', 'requirement' => '0.000000'],
            'Explicit zero SO totals must remain zero instead of missing in the monthly BOM result.',
        );
        SalesOrderQuantity::where('planning_period_id', $nov->id)
            ->whereHas('row', fn ($q) => $q->where('erp_no', 'FG-A'))
            ->update(['quantity' => '0.000001']);
        $precise = $conversion
            ->convert($conversion->items($cycle, [$nov->id], null, 'MAT-L2')->get(), $cycle, [$nov->id])
            ->first();
        $check(
            $precise['months'][$nov->id]['requirement'] === '0.000001',
            'SO quantities must be summed before multiplication to avoid losing six-decimal contributions.',
        );
        $missingPeriod = $cycle->periods()->create(['month' => '2027-03-01']);
        $withMissing = [...$periodIds, $missingPeriod->id];
        $missingMonths = $conversion
            ->convert($conversion->items($cycle, $withMissing, null, 'MAT-L2')->get(), $cycle, $withMissing)
            ->first();
        $check(
            $missingMonths['months'][$missingPeriod->id] === ['quantity' => null, 'requirement' => null] &&
                $conversion->coverage($cycle, $withMissing)['missing_period_ids'] === [$missingPeriod->id],
            'A forecast month with no SO must remain missing and be reported.',
        );
        $alternative = BomMaster::currentMaster()->where('part_no_erp', 'MAT-L2')->firstOrFail()->replicate();
        $alternative->supplier_raw = 'ALTERNATE-SUPPLIER';
        $alternative->use = '2';
        $alternative->save();
        $check(
            $conversion->items($cycle, $periodIds, null, 'MAT-L2')->count() === 2,
            'Distinct BOM suppliers/USE must remain separate BOM rows.',
        );
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $original = SalesOrderRow::where('import_batch_id', $so->id)
            ->where('destination', 'A')
            ->where('erp_no', 'FG-A')
            ->firstOrFail();
        $legacyRow = $original->replicate();
        $legacyRow->status_1 = 'LEGACY';
        $legacyRow->save();
        $legacyRow->quantities()->create(['planning_period_id' => $nov->id, 'quantity' => '7']);
        $diff = app(ImportDiffService::class);
        $old = $diff->existing('SO', $cycle->id, ['2026-11-01']);
        $check(
            $old[$diff->identity('SO', $original->toArray())]['months']['2026-11-01']['quantity'] === '107.000000',
            'Revision preview must sum legacy SO rows that differed only in removed status columns.',
        );
    } finally {
        DB::rollBack();
    }

    $futureFile = $workbook([...array_keys(ExcelHeaderMapper::SO), 'Jan-27'], [$soRow('FG-A', 'A', [2])]);
    $futureData = ['mode' => 'new', 'cycle_name' => 'Future cycle', 'base_month' => '2027-01'];
    $wrongMonth = $imports->preview('SO', [...$futureData, 'cycle_name' => 'Wrong month'], $soFile);
    $check(
        $wrongMonth->status === 'invalid',
        'SO with different month columns must be rejected for the selected forecast month.',
    );
    $legacyDuplicates = $imports->preview(
        'SO',
        [...$futureData, 'cycle_name' => 'Duplicate identities'],
        $workbook(
            [...$expectedSoHeaders, 'Jan-27', 'Status 1'],
            [[...$soRow('FG-A', 'A', [1]), 'OLD-A'], [...$soRow('FG-A', 'A', [2]), 'OLD-B']],
        ),
    );
    $check(
        $legacyDuplicates->status === 'invalid',
        'Removed legacy status fields must not create separate SO identities.',
    );
    $future = $imports->commit($imports->preview('SO', $futureData, $futureFile));
    $check(
        $future->base_month->equalTo($future->end_month),
        'Selecting one forecast month must default the end month to that same month.',
    );
    $futurePeriod = $future->cycle->periods()->orderBy('month')->first();
    $futureRows = $conversion->convert(
        $conversion->items($future->cycle, [$futurePeriod->id], null, 'MAT-L1')->get(),
        $future->cycle,
        [$futurePeriod->id],
    );
    $check(
        $futureRows->first()['months'][$futurePeriod->id]['requirement'] === '4.000000',
        'A new cycle must reuse the global BOM without reimport.',
    );
    $continued = $imports->commit(
        $imports->preview(
            'SO',
            [
                'mode' => 'continue',
                'planning_cycle_id' => $future->planning_cycle_id,
                'base_month' => '2027-02',
                'end_month' => '2027-02',
            ],
            $workbook([...array_keys(ExcelHeaderMapper::SO), 'Feb-27'], [$soRow('FG-A', 'A', [3])]),
        ),
    );
    $futureFebruary = $future->cycle->periods()->whereDate('month', '2027-02-01')->firstOrFail();
    $revised = $imports->commit(
        $imports->preview(
            'SO',
            [
                'mode' => 'revise',
                'planning_cycle_id' => $future->planning_cycle_id,
                'base_month' => '2027-01',
                'end_month' => '2027-01',
            ],
            $workbook([...array_keys(ExcelHeaderMapper::SO), 'Jan-27'], [$soRow('FG-A', 'A', [4])]),
        ),
    );
    $futureIds = $future->cycle->periods()->pluck('id')->all();
    $futureConversions = $conversion->convert(
        $conversion->items($future->cycle, $futureIds)->get(),
        $future->cycle,
        $futureIds,
    );
    $futureMaterial = $futureConversions->first(fn ($row) => $row['bom']->part_no_erp === 'MAT-L1');
    $check(
        $futureConversions->count() === 3 &&
            $futureMaterial['months'][$futurePeriod->id]['requirement'] === '8.000000' &&
            $futureMaterial['months'][$futureFebruary->id]['requirement'] === '6.000000',
        'Continuation and partial-month revision must update columns on a single BOM row using only current SO quantities.',
    );
    $check(
        $conversion->items($future->cycle, [$futurePeriod->id])->count() === 3,
        'Filtering a month must use active quantities and exclude superseded demand.',
    );

    $unknownFile = $workbook([...array_keys(ExcelHeaderMapper::SO), 'Jan-27'], [$soRow('UNKNOWN-FG', 'A', [1])]);
    $unknown = $imports->preview('SO', [...$futureData, 'cycle_name' => 'Unknown FG'], $unknownFile);
    $check(
        $unknown->status === 'invalid' && BomMaster::currentMaster()->count() === $bomCount,
        'An unknown FG must be rejected without changing the BOM.',
    );
    $reject(fn () => $imports->commit($unknown), 'Invalid SO commit must be rejected.');
    BomMaster::create([
        'import_batch_id' => $legacyBatch->id,
        'part_no_fg_erp' => 'ORPHAN-FG',
        'part_no_erp' => 'ORPHAN-MAT',
        'source' => 'LOCAL',
        'use' => '1',
        'is_active' => false,
    ]);
    $orphan = $imports->preview(
        'SO',
        [...$futureData, 'cycle_name' => 'Orphan FG'],
        $workbook([...array_keys(ExcelHeaderMapper::SO), 'Jan-27'], [$soRow('ORPHAN-FG', 'A', [1])]),
    );
    $check($orphan->status === 'invalid', 'An ERP FG that only has inactive BOM rows must be rejected.');
    $duplicate = $imports->preview(
        'BOM',
        [],
        $workbook(array_keys(ExcelHeaderMapper::BOM), [
            $bomRow('FG-A', 'MAT-L1', 'LOCAL', '2'),
            $bomRow('FG-A', 'MAT-L1', 'LOCAL', '2'),
        ]),
    );
    $check($duplicate->status === 'invalid', 'Duplicate BOM identities must be rejected.');
    $badCase = $imports->preview(
        'BOM',
        [],
        $workbook(array_keys(ExcelHeaderMapper::BOM), [
            $bomRow('new-fg', 'NEW-MAT', 'LOCAL', '1'),
            $bomRow('NEW-FG', 'NEW-MAT2', 'LOCAL', '1'),
        ]),
    );
    $check($badCase->status === 'invalid', 'New masters differing only by case must be rejected before commit.');

    $staleSo = $imports->preview('SO', [...$futureData, 'cycle_name' => 'Stale SO'], $futureFile);
    $staleBom = $imports->preview('BOM', [], $bomFile);
    $revisionBefore = $cycle->fresh()->revision;
    $update = $imports->preview(
        'BOM',
        [],
        $workbook(
            [...array_keys(ExcelHeaderMapper::BOM), 'FORECAST Jan-30', 'Jan-30'],
            [[...$bomRow('FG-A', 'MAT-L1', 'LOCAL', '5'), 99, 495]],
        ),
    );
    $check(
        $update->status === 'preview' && count($update->summary['ignored_headers']) === 2,
        'Legacy month columns must be ignored by master import.',
    );
    $imports->commit($update);
    $check(
        BomMaster::currentMaster()->count() === $bomCount,
        'Updating one identity must preserve other master material rows.',
    );
    $updatedConversions = $conversion->convert(
        $conversion->items($cycle, [$nov->id], 'LOCAL', 'MAT-L1')->get(),
        $cycle,
        [$nov->id],
    );
    $check(
        $updatedConversions
            ->where('bom.part_no_fg_erp', 'FG-A')
            ->sum(fn ($row) => (float) $row['months'][$nov->id]['requirement']) === 600.0,
        'Conversion must use the latest active BOM USE and exclude superseded BOM versions.',
    );
    $check(
        $cycle->fresh()->revision > $revisionBefore,
        'Master changes must invalidate stale SO previews in every cycle.',
    );
    $reject(fn () => $imports->commit($staleSo), 'A new-cycle SO preview must expire when the master changes.');
    $reject(fn () => $imports->commit($staleBom), 'A stale BOM preview must not overwrite a newer master.');
    $check(! PlanningCycle::where('name', 'Stale SO')->exists(), 'Rejected stale SO must not leave a partial cycle.');

    $manual = app(BomManagementService::class);
    $manualData = [
        'div' => 'DIV-A',
        'customer' => 'Manual customer',
        'model_name' => 'Manual model',
        'model_code' => 'MODEL-M',
        'part_no_fg' => 'EXTERNAL-M',
        'part_no_fg_erp' => 'MANUAL-FG',
        'validasi_so' => 'VALID',
        'source' => 'LOCAL',
        'supplier_raw' => 'MANUAL-SUPPLIER',
        'status' => 'ACTIVE',
        'category' => 'RAW',
        'part_no_erp' => 'MANUAL-MAT',
        'part_no_old' => 'OLD-M',
        'snp' => '10',
        'use' => '1',
        'rasio_ng' => '0.25',
    ];
    $manualRevision = $master->revision();
    $manualItem = $manual->save($manualData, $manualRevision);
    $check(
        $manualItem->part_no_fg_erp === 'MANUAL-FG' &&
            $manualItem->part_no_erp === 'MANUAL-MAT' &&
            $manualItem->supplier_raw === 'MANUAL-SUPPLIER',
        'Manual entry must store FG, material and supplier directly in the same BOM row.',
    );
    $check(
        $manualItem->div === 'DIV-A' &&
            $manualItem->customer === 'Manual customer' &&
            $manualItem->snp === '10.000000' &&
            $manualItem->rasio_ng === '0.250000',
        'Manual entry must retain the submitted BOM metadata and decimal values.',
    );
    $check(
        ! Schema::hasColumn('bom_master', 'planning_cycle_id') && ! Schema::hasTable('bom_period_values'),
        'Manual BOM must not require a cycle or monthly data.',
    );
    $reject(fn () => $manual->save($manualData, $master->revision()), 'Duplicate manual BOM identity must be rejected.');
    $reject(
        fn () => $manual->validate([...$manualData, 'part_no_fg_erp' => 'manual-fg']),
        'Manual entry must reject master codes with different capitalization.',
    );
    $reject(fn () => $manual->save($manualData, $manualRevision), 'Stale manual BOM previews must be rejected.');
    $manualUpdated = $manual->save([...$manualData, 'bom_id' => $manualItem->id, 'use' => '2'], $master->revision());
    $check(
        ! $manualItem->fresh()->is_current && $manualUpdated->is_current,
        'Manual revision must preserve history and replace its current version.',
    );
    $manual->deactivate($manualUpdated, $master->revision());
    $check(
        ! BomMaster::currentMaster()->where('part_no_fg_erp', 'MANUAL-FG')->exists(),
        'Manual deactivation must remove the global active relation.',
    );
    $localizedData = [...$manualData, 'use' => '2,344', 'rasio_ng' => '1,05'];
    $localizedItem = $manual->save($localizedData, $master->revision());
    $check(
        $localizedItem->use === '2.344000' && $localizedItem->rasio_ng === '1.050000',
        'Manual BOM entry must store comma decimals exactly.',
    );
    $commaValues = [
        'part_no_fg_erp' => 'COMMA-FG',
        'part_no_erp' => 'COMMA-MAT',
        'source' => 'IMPORT',
        'supplier_raw' => 'CHECK-SUPPLIER',
        'model_code' => chr(194).chr(160),
        'snp' => '25',
        'use' => '2,344',
        'rasio_ng' => '1,05',
    ];
    $commaBatch = $imports->preview(
        'BOM',
        [],
        $workbook(array_keys(ExcelHeaderMapper::BOM), [
            array_map(fn ($field) => $commaValues[$field] ?? null, array_values(ExcelHeaderMapper::BOM)),
        ]),
    );
    $check($commaBatch->status === 'preview', 'Excel BOM import must accept comma decimal text and blank model codes.');
    $imports->commit($commaBatch);
    $commaItem = BomMaster::currentMaster()->where('part_no_fg_erp', 'COMMA-FG')->firstOrFail();
    $check(
        $commaItem->use === '2.344000' && $commaItem->rasio_ng === '1.050000' && $commaItem->model_code === null,
        'Excel BOM import must normalize decimal commas and optional nonbreaking spaces.',
    );
    $check(
        $conversion->coverage($cycle, $periodIds)['unmatched']->isEmpty(),
        'An unused inactive FG must not generate missing demand warnings.',
    );
    $manual->deactivate(
        BomMaster::currentMaster()->where('part_no_fg_erp', 'FG-B')->firstOrFail(),
        $master->revision(),
    );
    $check(
        $conversion->coverage($cycle, $periodIds)['unmatched']->all() === ['FG-B'],
        'Conversion must flag an ordered FG after its last active BOM is removed.',
    );

    // Force invalid normalized data after the first BOM row has been written.
    $rollback = $imports->preview(
        'BOM',
        [],
        $workbook(array_keys(ExcelHeaderMapper::BOM), [
            $bomRow('ROLLBACK-FG', 'ROLLBACK-MAT', 'LOCAL', '1'),
            $bomRow('FG-A', 'MAT-L2', 'LOCAL', '1'),
        ]),
    );
    $revision = $master->revision();
    $second = $rollback->rows()->orderBy('line_number')->skip(1)->firstOrFail();
    $second->update(['normalized_values' => [...$second->normalized_values, 'source' => 'INVALID']]);
    $reject(fn () => $imports->commit($rollback), 'Commit-time failure must reject the complete batch.');
    $check(
        ! BomMaster::where('part_no_fg_erp', 'ROLLBACK-FG')->exists() &&
            $master->revision() === $revision &&
            $rollback->fresh()->status === 'preview',
        'Failed BOM commit must roll back references, versions and revision.',
    );

    (new RolePermissionSeeder)->run();
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    $user->unsetRelation('roles');
    view()->share('errors', new ViewErrorBag);
    $request = Request::create('/bom');
    $app->instance('request', $request);
    $bomController = app(BomController::class);
    $exports = app(ReportExportService::class);
    $active = BomMaster::currentMaster()->first();
    foreach (
        [
            $bomController->index($request, $exports),
            $bomController->create(),
            $bomController->edit($active),
            $bomController->show($active),
            view('master.bom.preview', [
                'data' => $manualData,
                'old' => null,
                'fields' => $manualData,
                'token' => (string) Str::uuid(),
            ]),
            view('master.bom.preview', [
                'data' => null,
                'old' => $active,
                'fields' => [],
                'token' => (string) Str::uuid(),
            ]),
        ] as $view
    ) {
        $check(strlen($view->render()) > 0, 'Master BOM pages must render without cycle data.');
    }
    $importController = app(BomImportController::class);
    $bomImportPage = $importController->index()->render();
    $check(
        ! str_contains($bomImportPage, 'name="create_masters"') &&
            ! str_contains($bomImportPage, 'name="planning_cycle_id"'),
        'BOM upload must not require creating separate masters or choosing a cycle.',
    );
    foreach (
        [
            $importController->index(),
            $importController->show($update->fresh()),
            $importController->show($rollback->fresh()),
            $importController->show($legacyBatch->fresh()),
            $importController->history($request),
            app(DashboardController::class)($request, $conversion),
        ] as $view
    ) {
        $check(
            strlen($view->render()) > 0,
            'Import and dashboard pages must render global and historical BOM batches.',
        );
    }
    $requestRules = ImportPreviewRequest::create('/imports/bom/preview', 'POST');
    $route = new Route('POST', 'imports/bom/preview', fn () => null);
    $route->name('imports.bom.preview');
    $requestRules->setRouteResolver(fn () => $route);
    $check(
        ! isset($requestRules->rules()['base_month']) && ! isset($requestRules->rules()['mode']),
        'BOM HTTP validation must not require period or mode.',
    );
    $manualRules = (new BomRequest)->rules();
    $check(
        ! isset($manualRules['part_fg_id']) &&
            ! isset($manualRules['material_id']) &&
            ! isset($manualRules['unit_id']) &&
            isset($manualRules['part_no_fg_erp'], $manualRules['part_no_erp']),
        'Manual BOM validation must accept raw codes without requiring pre-existing master IDs or units.',
    );
    $check(
        Validator::make($manualData, $manualRules)->passes(),
        'The 16-column manual payload must pass HTTP field validation without any master IDs or unit fields.',
    );
    $bomRequest = new class extends BomRequest
    {
        public function normalizeNumbers(): void
        {
            $this->prepareForValidation();
        }
    };
    $bomRequest->initialize([], $localizedData);
    $bomRequest->setMethod('POST');
    $bomRequest->normalizeNumbers();
    $check(
        $bomRequest->input('use') === '2.344' &&
            $bomRequest->input('rasio_ng') === '1.05' &&
            Validator::make($bomRequest->all(), $manualRules)->passes(),
        'Manual HTTP validation must normalize comma decimals before numeric validation.',
    );
    $manualForm = $bomController->create()->render();
    $dom = new DOMDocument;
    @$dom->loadHTML($manualForm);
    $xpath = new DOMXPath($dom);
    $fieldNames = [];
    foreach (
        $xpath->query(
            '//form[@action="'.
                route('bom.preview').
                '"]//input[not(@type="hidden")]|//form[@action="'.
                route('bom.preview').
                '"]//select',
        ) as $field
    ) {
        $fieldNames[] = $field->getAttribute('name');
    }
    $check(
        $fieldNames === array_values(ExcelHeaderMapper::BOM),
        'Manual form must display exactly the 16 BOM fields in the requested order.',
    );
    $soController = app(SoImportController::class);
    $check(
        ! str_contains($soController->index()->render(), 'name="create_masters"'),
        'SO upload must not offer creating separate customer masters.',
    );
    $soPage = $soController->index()->render();
    $soDom = new DOMDocument;
    @$soDom->loadHTML($soPage);
    $soXpath = new DOMXPath($soDom);
    $check(
        $soXpath
            ->query('//form[@data-import-form and @data-default-single-month]//input[@type="month"]')
            ->item(0)
            ?->getAttribute('name') === 'base_month',
        'SO import must present the forecast month first.',
    );
    $check(
        $soXpath->query('//form[@data-import-form]//fieldset[@data-upload-fields and @disabled]')->length === 1,
        'SO upload must remain locked before choosing the forecast month and cycle.',
    );
    $soRoute = new Route('POST', 'imports/so/preview', fn () => null);
    $soRoute->name('imports.so.preview');
    $soRequest = new class extends ImportPreviewRequest
    {
        public function normalizeMonth(): void
        {
            $this->prepareForValidation();
        }
    };
    $soRequest->initialize([], ['base_month' => '2027-01']);
    $soRequest->setMethod('POST');
    $soRequest->setRouteResolver(fn () => $soRoute);
    $soRequest->normalizeMonth();
    $monthRules = array_intersect_key($soRequest->rules(), ['base_month' => true, 'end_month' => true]);
    $check(
        $soRequest->input('end_month') === '2027-01' && Validator::make($soRequest->all(), $monthRules)->passes(),
        'SO HTTP validation must accept a single forecast month and default its end month.',
    );
    $check(Validator::make([], $monthRules)->fails(), 'SO HTTP validation must require a forecast month.');
    $reject(
        fn () => $soController->template(
            Request::create('/imports/so/template'),
            app(PlanningPeriodService::class),
            $exports,
        ),
        'SO template must require choosing a forecast month.',
    );
    foreach ([['2027-01', null, ['Jan-27']], ['2026-12', '2027-01', ['Dec-26', 'Jan-27']]] as [$base, $end, $labels]) {
        $query = ['base_month' => $base];
        if ($end !== null) {
            $query['end_month'] = $end;
        }
        $response = $soController->template(
            Request::create('/imports/so/template', 'GET', $query),
            app(PlanningPeriodService::class),
            $exports,
        );
        ob_start();
        $response->sendContent();
        $binary = ob_get_clean();
        $path = $temp.'/so-template-'.++$fixture.'.xlsx';
        file_put_contents($path, $binary);
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $last = $sheet->getHighestDataColumn();
        $headers = $sheet->rangeToArray('A1:'.$last.'1', null, false, false)[0];
        $check(
            $headers === [...$expectedSoHeaders, ...$labels],
            'SO template must contain the seven identity columns followed by the selected month quantities, including across years.',
        );
        $book->disconnectWorksheets();
    }
    foreach (
        [
            $importController->template(
                Request::create('/imports/bom/template'),
                app(PlanningPeriodService::class),
                $exports,
            ),
            $bomController->index(Request::create('/bom?export=1'), $exports),
        ] as $response
    ) {
        ob_start();
        $response->sendContent();
        $binary = ob_get_clean();
        $path = $temp.'/export-'.++$fixture.'.xlsx';
        file_put_contents($path, $binary);
        $book = IOFactory::load($path);
        $sheet = $book->getActiveSheet();
        $headers = $sheet->rangeToArray('A1:P1', null, false, false)[0];
        $check(
            $sheet->getHighestDataColumn() === 'P' && $headers === $expectedHeaders,
            'Master BOM templates and exports must contain exactly the requested 16 columns in order.',
        );
        if ($sheet->getHighestDataRow() > 1) {
            $check(
                $sheet->getCell('O2')->getDataType() === 'n',
                'Exported USE must remain numeric in the new column position.',
            );
        }
        $book->disconnectWorksheets();
    }
    $conversionController = app(BomConversionController::class);
    $conversionRequest = Request::create('/bom-conversion', 'GET', ['cycle' => $cycle->id]);
    $conversionRoute = new Route('GET', 'bom-conversion', fn () => null);
    $conversionRoute->name('bom-conversion.index');
    $conversionRoute->bind($conversionRequest);
    $conversionRequest->setRouteResolver(fn () => $conversionRoute);
    $app->instance('request', $conversionRequest);
    $conversionView = $conversionController->index($conversionRequest, $conversion, $exports);
    $conversionPage = $conversionView->render();
    $check(
        $conversionView->getData()['rows']->total() === 3 &&
            $conversionView->getData()['summary'] === ['fg' => 1, 'materials' => 3],
        'Conversion summary and pagination must count each matching BOM relation once.',
    );
    $check(
        str_contains($conversionPage, 'Kebutuhan material = qty SO') &&
            str_contains($conversionPage, 'MAT-L1') &&
            str_contains($conversionPage, 'FG-B'),
        'Conversion page must render material quantities and unmatched FG notices.',
    );
    $conversionDom = new DOMDocument;
    @$conversionDom->loadHTML($conversionPage);
    $conversionXpath = new DOMXPath($conversionDom);
    $tableHeaders = [];
    foreach ($conversionXpath->query('//*[@data-bom-conversion-table]//thead//th') as $cell) {
        $tableHeaders[] = trim($cell->textContent);
    }
    $check(
        $tableHeaders === [...$expectedHeaders, 'Nov-26', 'Dec-26'],
        'Conversion table must contain exactly the sixteen BOM columns followed by one result column per forecast month.',
    );
    $check(
        $conversionXpath->query(
            '//a[contains(@class,"nav-link") and @aria-current="page" and contains(normalize-space(.),"BOM Conversion")]',
        )->length === 1,
        'The BOM Conversion sidebar link must be visible and active.',
    );
    $check(
        $conversionXpath->query('//select[@name="cycle" and @data-cycle-reload]')->length === 1,
        'Changing the conversion cycle must use the existing reload behavior that clears the old month filter.',
    );
    $emptyRequest = Request::create('/bom-conversion', 'GET', ['cycle' => $legacyCycle->id]);
    $app->instance('request', $emptyRequest);
    $emptyView = $conversionController->index($emptyRequest, $conversion, $exports);
    $check(
        $emptyView->getData()['rows']->isEmpty() && str_contains($emptyView->render(), 'Belum ada hasil konversi'),
        'A cycle without committed SO must render an empty conversion state.',
    );
    try {
        $conversionController->index(
            Request::create('/bom-conversion', 'GET', ['cycle' => $cycle->id, 'period' => $futurePeriod->id]),
            $conversion,
            $exports,
        );
        throw new RuntimeException('A month from another cycle must be rejected.');
    } catch (HttpException $e) {
        $check($e->getStatusCode() === 422, 'A month from another cycle must be rejected.');
    }
    $reject(
        fn () => $conversionController->index(
            Request::create('/bom-conversion', 'GET', ['cycle' => $cycle->id, 'source' => 'INVALID']),
            $conversion,
            $exports,
        ),
        'Conversion must validate source filters.',
    );
    $exportRequest = Request::create('/bom-conversion', 'GET', [
        'cycle' => $cycle->id,
        'period' => $dec->id,
        'source' => 'LOCAL',
        'q' => 'MAT-L2',
        'page' => 999,
        'export' => 1,
    ]);
    $app->instance('request', $exportRequest);
    $response = $conversionController->index($exportRequest, $conversion, $exports);
    ob_start();
    $response->sendContent();
    $binary = ob_get_clean();
    $exportPath = $temp.'/bom-conversion.xlsx';
    file_put_contents($exportPath, $binary);
    $book = IOFactory::load($exportPath);
    $sheet = $book->getActiveSheet();
    $exportHeaders = [...$expectedHeaders, 'Dec-26'];
    $check(
        $sheet->getHighestDataColumn() === 'Q' &&
            $sheet->rangeToArray('A1:Q1', null, false, false)[0] === $exportHeaders,
        'Conversion export must contain exactly the sixteen BOM headers and selected month result columns.',
    );
    $check(
        $sheet->getHighestDataRow() === 2 && $sheet->getCell('L2')->getValue() === 'MAT-L2',
        'Export must honor source, month and BOM search filters and combine matching SO destinations on one row.',
    );
    $check(
        $sheet->getCell('F2')->getDataType() === 's' &&
            $sheet->getCell('O2')->getDataType() === 'n' &&
            $sheet->getCell('Q2')->getDataType() === 'n' &&
            (float) $sheet->getCell('Q2')->getValue() === 5.0,
        'Export must retain ERP codes as text and preserve numeric USE and total converted demand.',
    );
    $book->disconnectWorksheets();
    $horizonLabels = ['Oct-26', 'Nov-26', 'Dec-26', 'Jan-27', 'Feb-27'];
    $horizonMonths = ['2026-10-01', '2026-11-01', '2026-12-01', '2027-01-01', '2027-02-01'];
    $horizonData = [
        'mode' => 'new',
        'cycle_name' => 'Conversion horizon',
        'base_month' => '2026-10',
        'end_month' => '2027-02',
    ];
    $horizonFile = $workbook(
        [...$expectedSoHeaders, 'Sep-26', ...$horizonLabels, 'Mar-27', 'Apr-27', 'Apr-27'],
        [$soRow('FG-A', 'A', ['ignored text', 1000, 1100, 1200, 1000, 1150, '=1/0', null, -9])],
    );
    $horizon = $imports->preview('SO', $horizonData, $horizonFile);
    $check(
        $horizon->status === 'preview' && $horizon->summary['months'] === $horizonMonths,
        'SO through February must accept a file through April and ignore invalid quantities, formulas and duplicate headers outside the selected range.',
    );
    $check(
        $horizon->summary['ignored_headers'] === ['Sep-26', 'Mar-27', 'Apr-27', 'Apr-27'] &&
            array_keys($horizon->rows()->first()->normalized_values['months']) === $horizonMonths,
        'SO normalization must contain only the selected inclusive forecast months and identify every ignored source column.',
    );
    $app->instance('request', Request::create('/imports/so/'.$horizon->id));
    $horizonPreview = $soController->show($horizon)->render();
    $horizonPreviewDom = new DOMDocument;
    @$horizonPreviewDom->loadHTML($horizonPreview);
    $horizonPreviewXpath = new DOMXPath($horizonPreviewDom);
    $previewHeaderLabels = [];
    foreach ($horizonPreviewXpath->query('//th[contains(@class, "validation-cell")]/../th') as $cell) {
        $previewHeaderLabels[] = trim($cell->textContent);
    }
    $check(
        $previewHeaderLabels === ['Validasi', ...$expectedSoHeaders, ...$horizonLabels],
        'SO preview must display only identity and selected forecast columns, omitting months before October and after February.',
    );
    $previewValues = [];
    foreach ($horizonPreviewXpath->query('//table[thead/tr/th[contains(@class, "validation-cell")]]/tbody/tr[1]/td') as $cell) {
        $previewValues[] = trim($cell->textContent);
    }
    $check(
        array_slice($previewValues, 8) === ['1000', '1100', '1200', '1000', '1150'],
        'Filtering source month headers must keep each preview quantity aligned with its original column.',
    );
    foreach ([null, -1, '=1/0'] as $case => $invalidQuantity) {
        $invalidSelectedMonth = $imports->preview(
            'SO',
            [...$horizonData, 'cycle_name' => 'Invalid selected month '.$case],
            $workbook(
                [...$expectedSoHeaders, ...$horizonLabels],
                [$soRow('FG-A', 'A', [1000, 1100, 1200, 1000, $invalidQuantity])],
            ),
        );
        $check(
            $invalidSelectedMonth->status === 'invalid' &&
                str_contains(implode(' ', $invalidSelectedMonth->rows()->first()->errors), 'Feb-27'),
            'A blank, negative or erroneous formula in selected February must still block SO import.',
        );
    }
    $missingSelectedMonth = $imports->preview(
        'SO',
        [...$horizonData, 'cycle_name' => 'Missing final forecast month'],
        $workbook(
            [...$expectedSoHeaders, 'Oct-26', 'Nov-26', 'Dec-26', 'Jan-27', 'Mar-27', 'Apr-27'],
            [$soRow('FG-A', 'A', [1000, 1100, 1200, 1000, 2000, 3000])],
        ),
    );
    $check(
        $missingSelectedMonth->status === 'invalid' &&
            str_contains(implode(' ', $missingSelectedMonth->summary['errors']), 'Feb-27'),
        'A later Excel month must never substitute for the required final forecast month.',
    );
    $duplicateSelectedMonth = $imports->preview(
        'SO',
        [...$horizonData, 'cycle_name' => 'Duplicate selected forecast month'],
        $workbook(
            [...$expectedSoHeaders, ...$horizonLabels, 'Feb-27'],
            [$soRow('FG-A', 'A', [1000, 1100, 1200, 1000, 1150, 1200])],
        ),
    );
    $check(
        $duplicateSelectedMonth->status === 'invalid',
        'Duplicate headers inside the selected forecast range must still block import.',
    );
    $singleMonthHorizon = $imports->preview(
        'SO',
        ['mode' => 'new', 'cycle_name' => 'February only from full workbook', 'base_month' => '2027-02'],
        $horizonFile,
    );
    $check(
        $singleMonthHorizon->status === 'preview' &&
            array_keys($singleMonthHorizon->rows()->first()->normalized_values['months']) === ['2027-02-01'],
        'Defaulting the end forecast month must process only February even when the workbook spans September through April.',
    );
    $horizon = $imports->commit($horizon);
    $check(
        $horizon->cycle->end_month->format('Y-m-d') === '2027-02-01' &&
            $horizon->cycle->periods()->orderBy('month')->get()->map(fn ($period) => $period->month->format('Y-m-d'))->all() === $horizonMonths &&
            SalesOrderQuantity::whereHas('row', fn ($query) => $query->where('import_batch_id', $horizon->id))->count() === 5,
        'SO commit must create exactly the selected five monthly quantities and must not extend the cycle through April.',
    );
    $reprocessedHorizon = $imports->reprocess($horizon);
    $check(
        $reprocessedHorizon->status === 'preview' &&
            $reprocessedHorizon->mode === 'revise' &&
            $reprocessedHorizon->summary['months'] === $horizonMonths &&
            array_keys($reprocessedHorizon->rows()->first()->normalized_values['months']) === $horizonMonths,
        'Reprocessing a committed SO must preserve its forecast cutoff and continue ignoring extra workbook months.',
    );
    $horizonRequest = Request::create('/bom-conversion', 'GET', ['cycle' => $horizon->planning_cycle_id]);
    $app->instance('request', $horizonRequest);
    $horizonPage = $conversionController->index($horizonRequest, $conversion, $exports)->render();
    $horizonDom = new DOMDocument;
    @$horizonDom->loadHTML($horizonPage);
    $horizonXpath = new DOMXPath($horizonDom);
    $horizonHeaders = [];
    foreach ($horizonXpath->query('//*[@data-bom-conversion-table]//thead//th') as $cell) {
        $horizonHeaders[] = trim($cell->textContent);
    }
    $check(
        $horizonHeaders === [...$expectedHeaders, ...$horizonLabels],
        'Conversion must display the requested sixteen BOM columns followed by Oct-26 through Feb-27 in order.',
    );
    $horizonExport = Request::create('/bom-conversion', 'GET', ['cycle' => $horizon->planning_cycle_id, 'export' => 1]);
    $app->instance('request', $horizonExport);
    $response = $conversionController->index($horizonExport, $conversion, $exports);
    ob_start();
    $response->sendContent();
    $binary = ob_get_clean();
    $horizonPath = $temp.'/conversion-horizon.xlsx';
    file_put_contents($horizonPath, $binary);
    $book = IOFactory::load($horizonPath);
    $sheet = $book->getActiveSheet();
    $check(
        $sheet->getHighestDataColumn() === 'U' &&
            $sheet->rangeToArray('A1:U1', null, false, false)[0] === [...$expectedHeaders, ...$horizonLabels] &&
            $sheet->getHighestDataRow() === 4,
        'Full-horizon Excel must match the table layout and keep one row per active BOM relation.',
    );
    $horizonValues = [];
    foreach ($sheet->rangeToArray('A2:U4', null, false, false) as $values) {
        $horizonValues[$values[11]] = array_map('floatval', array_slice($values, 16));
    }
    $check(
        $horizonValues['MAT-L2'] === [500.0, 550.0, 600.0, 500.0, 575.0] &&
            $horizonValues['MAT-I'] === [3000.0, 3300.0, 3600.0, 3000.0, 3450.0],
        'Each forecast column must contain the material quantity calculated with that BOM row USE.',
    );
    $book->disconnectWorksheets();
    // Data SO must combine active monthly versions without duplicating source identities.
    $salesOrders = app(SalesOrderDataService::class);
    $salesOrderController = app(SalesOrderController::class);
    $dataSoRequest = Request::create('/sales-orders', 'GET', ['cycle' => $cycle->id]);
    $app->instance('request', $dataSoRequest);
    $dataSoView = $salesOrderController->index($dataSoRequest, $salesOrders, $exports);
    $dataSoRows = $dataSoView->getData()['rows'];
    $check(
        $dataSoRows->total() === 3 &&
            $dataSoView->getData()['summary'] === ['customers' => 1, 'fgs' => 2],
        'Data SO must show three source identities with two ERP FGs and retain separate destinations.',
    );
    $destinationB = $dataSoRows->first(fn ($row) => $row['order']->erp_no === 'FG-A' && $row['order']->destination === 'B');
    $check(
        $destinationB['months'][$nov->id] === '20.000000' &&
            $destinationB['months'][$dec->id] === '0.000000' &&
            $dataSoRows->contains(fn ($row) => $row['order']->erp_no === 'FG-B'),
        'Data SO must preserve explicit zero quantities and remain visible when a BOM has become inactive.',
    );
    $dataSoDom = new DOMDocument;
    @$dataSoDom->loadHTML($dataSoView->render());
    $dataSoXpath = new DOMXPath($dataSoDom);
    $dataSoHeaders = [];
    foreach ($dataSoXpath->query('//*[@data-sales-orders-table]//thead//th') as $cell) {
        $dataSoHeaders[] = trim($cell->textContent);
    }
    $check(
        $dataSoHeaders === [...$expectedSoHeaders, 'Nov-26', 'Dec-26'] &&
            $dataSoXpath->query('//select[@name="cycle" and @data-cycle-reload]')->length === 1,
        'Data SO must show the seven source columns and forecast quantities with the existing cycle reload behavior.',
    );
    $futureSoPeriods = $future->cycle->periods()->orderBy('month')->pluck('id')->all();
    $futureSoRows = $salesOrders->present(
        $salesOrders->items($future->cycle, $futureSoPeriods)->get(), $future->cycle, $futureSoPeriods,
    );
    $check(
        $futureSoRows->count() === 1 &&
            $futureSoRows->first()['months'][$futurePeriod->id] === '4.000000' &&
            $futureSoRows->first()['months'][$futureFebruary->id] === '3.000000',
        'Data SO must combine continuation months into one identity and exclude superseded quantities after a partial revision.',
    );
    $check(
        $salesOrders->items($cycle, $periodIds, 'FG-A')->count() === 2 &&
            $salesOrders->items($cycle, $periodIds, 'Check customer')->count() === 3 &&
            $salesOrders->items($cycle, $periodIds, 'NO-MATCH')->count() === 0 &&
            $salesOrders->items($legacyCycle, $legacyCycle->periods()->pluck('id')->all())->count() === 0,
        'Data SO must search source fields, isolate cycles and return empty results for missing data.',
    );
    $dataSoMonthRequest = Request::create('/sales-orders', 'GET', ['cycle' => $cycle->id, 'period' => $dec->id, 'q' => 'FG-A']);
    $app->instance('request', $dataSoMonthRequest);
    $dataSoMonthView = $salesOrderController->index($dataSoMonthRequest, $salesOrders, $exports);
    $check(
        $dataSoMonthView->getData()['selectedPeriods']->pluck('id')->all() === [$dec->id] &&
            $dataSoMonthView->getData()['rows']->total() === 2,
        'Data SO must apply month and text filters together.',
    );
    try {
        $salesOrderController->index(
            Request::create('/sales-orders', 'GET', ['cycle' => $cycle->id, 'period' => $futurePeriod->id]),
            $salesOrders, $exports,
        );
        throw new RuntimeException('An SO month from another cycle must be rejected.');
    } catch (HttpException $error) {
        $check($error->getStatusCode() === 422, 'Data SO must reject forecast months outside the selected cycle.');
    }
    $horizonSoRequest = Request::create('/sales-orders', 'GET', ['cycle' => $horizon->planning_cycle_id]);
    $app->instance('request', $horizonSoRequest);
    $horizonSoView = $salesOrderController->index($horizonSoRequest, $salesOrders, $exports);
    $check(
        $horizonSoView->getData()['selectedPeriods']->map(fn ($period) => $period->month->format('M-y'))->all() === $horizonLabels &&
            array_values($horizonSoView->getData()['rows']->first()['months']) === [
                '1000.000000', '1100.000000', '1200.000000', '1000.000000', '1150.000000',
            ],
        'Data SO must obey the February forecast cutoff even when the imported workbook extends through April.',
    );
    DB::beginTransaction();
    try {
        $activeSource = SalesOrderRow::where('import_batch_id', $so->id)->where('erp_no', 'FG-A')->where('destination', 'A')->firstOrFail();
        $previewSource = $activeSource->replicate();
        $previewSource->import_batch_id = $missingQuantity->id;
        $previewSource->save();
        $previewSource->quantities()->create(['planning_period_id' => $nov->id, 'quantity' => '999']);
        $legacySource = $activeSource->replicate();
        $legacySource->status_1 = 'LEGACY';
        $legacySource->save();
        $legacySource->quantities()->create(['planning_period_id' => $nov->id, 'quantity' => '7']);
        $combinedSo = $salesOrders->present($salesOrders->items($cycle, $periodIds)->get(), $cycle, $periodIds);
        $combinedSource = $combinedSo->first(fn ($row) => $row['order']->erp_no === 'FG-A' && $row['order']->destination === 'A');
        $check(
            $combinedSo->count() === 3 && $combinedSource['months'][$nov->id] === '107.000000',
            'Data SO must combine legacy duplicate identities and exclude quantities from uncommitted imports.',
        );
        $legacySource->update(['erp_no' => 'fg-a']);
        $check(
            $salesOrders->items($cycle, $periodIds)->count() === 4,
            'Data SO identity grouping must preserve ERP capitalization.',
        );
        $legacySource->update(['erp_no' => 'FG-A']);
        $legacySource->quantities()->update(['quantity' => '0.000001']);
        $activeSource->quantities()->where('planning_period_id', $nov->id)->update(['quantity' => '0.000001']);
        $preciseSo = $salesOrders->present($salesOrders->items($cycle, [$nov->id])->get(), $cycle, [$nov->id]);
        $check(
            $preciseSo->first(fn ($row) => $row['order']->erp_no === 'FG-A' && $row['order']->destination === 'A')['months'][$nov->id] === '0.000002',
            'Data SO must retain six-decimal precision when combining quantities.',
        );
        $missingSoPeriod = $cycle->periods()->create(['month' => '2027-06-01']);
        $missingSo = $salesOrders->present(
            $salesOrders->items($cycle, [...$periodIds, $missingSoPeriod->id])->get(),
            $cycle, [...$periodIds, $missingSoPeriod->id],
        );
        $check(
            $missingSo->every(fn ($row) => $row['months'][$missingSoPeriod->id] === null) &&
                $salesOrders->items($cycle, [$missingSoPeriod->id])->count() === 0,
            'A month without SO must remain missing rather than becoming an explicit zero.',
        );
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $paginationSource = SalesOrderRow::where('import_batch_id', $so->id)->where('erp_no', 'FG-A')->where('destination', 'A')->firstOrFail();
        for ($extra = 0; $extra < 21; $extra++) {
            $extraSo = $paginationSource->replicate();
            $extraSo->customer_code = '0007';
            $extraSo->destination = 'PAGINATION-'.str_pad((string) $extra, 2, '0', STR_PAD_LEFT);
            $extraSo->save();
            $extraSo->quantities()->create(['planning_period_id' => $nov->id, 'quantity' => '1']);
        }
        $paginationSoRequest = Request::create('/sales-orders', 'GET', ['cycle' => $cycle->id, 'q' => 'FG-A', 'page' => 2]);
        $app->instance('request', $paginationSoRequest);
        $paginationSoView = $salesOrderController->index($paginationSoRequest, $salesOrders, $exports);
        $check(
            $paginationSoView->getData()['rows']->total() === 23 &&
                $paginationSoView->getData()['rows']->currentPage() === 2 &&
                $paginationSoView->getData()['rows']->count() === 3,
            'Data SO must paginate filtered identities in a stable order.',
        );
        $soExportRequest = Request::create('/sales-orders', 'GET', [
            'cycle' => $cycle->id, 'period' => $nov->id, 'q' => 'FG-A', 'page' => 2, 'export' => 1,
        ]);
        $app->instance('request', $soExportRequest);
        $soExport = $salesOrderController->index($soExportRequest, $salesOrders, $exports);
        ob_start();
        $soExport->sendContent();
        $soBinary = ob_get_clean();
        $soExportPath = $temp.'/data-so.xlsx';
        file_put_contents($soExportPath, $soBinary);
        $soExportBook = IOFactory::load($soExportPath);
        $soExportSheet = $soExportBook->getActiveSheet();
        $check(
            $soExportSheet->rangeToArray('A1:H1', null, false, false)[0] === [...$expectedSoHeaders, 'Nov-26'] &&
                $soExportSheet->getHighestDataColumn() === 'H' &&
                $soExportSheet->getHighestDataRow() === 24,
            'Data SO export must match the selected month and search while including every page of results.',
        );
        $check(
            $soExportSheet->getCell('A2')->getValue() === '0007' &&
                $soExportSheet->getCell('A2')->getDataType() === 's' &&
                $soExportSheet->getCell('H2')->getDataType() === 'n' &&
                (float) $soExportSheet->getCell('H2')->getValue() === 1.0,
            'Data SO export must preserve leading-zero customer codes and numeric month quantities.',
        );
        $soExportBook->disconnectWorksheets();
    } finally {
        DB::rollBack();
    }

    $app->instance('request', $conversionRequest);
    $check(
        str_contains($soController->show($so->fresh())->render(), 'Lihat BOM Conversion'),
        'A committed SO batch must link directly to conversion for its planning cycle.',
    );
    $httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $httpPage = $httpKernel->handle(Request::create('/bom-conversion', 'GET', ['cycle' => $cycle->id]));
    $check($httpPage->getStatusCode() === 200, 'An import viewer must be able to open the conversion HTTP route.');
    $httpExport = $httpKernel->handle(
        Request::create('/bom-conversion', 'GET', ['cycle' => $cycle->id, 'export' => 1]),
    );
    $check(
        $httpExport->getStatusCode() === 200 &&
            str_contains($httpExport->headers->get('Content-Disposition'), 'bom-conversion'),
        'An import viewer must be able to download conversion Excel through the HTTP route.',
    );
    $dataSoHttpPage = $httpKernel->handle(Request::create('/sales-orders', 'GET', ['cycle' => $cycle->id]));
    $check(
        $dataSoHttpPage->getStatusCode() === 200 && str_contains($dataSoHttpPage->getContent(), 'data-sales-orders-table'),
        'Data SO must load through its authenticated HTTP route.',
    );
    $dataSoHttpDom = new DOMDocument;
    @$dataSoHttpDom->loadHTML($dataSoHttpPage->getContent());
    $dataSoHttpXpath = new DOMXPath($dataSoHttpDom);
    $check(
        $dataSoHttpXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Data SO"]')->length === 1,
        'Data SO must have one active link in the Sales order sidebar.',
    );
    auth()->logout();
    auth()->forgetGuards();
    $guestDataSo = $httpKernel->handle(Request::create('/sales-orders'));
    $check(
        $guestDataSo->getStatusCode() === 302 && str_contains($guestDataSo->headers->get('Location'), 'login'),
        'Data SO must require authentication.',
    );
    $guest = $httpKernel->handle(Request::create('/bom-conversion'));
    $check(
        $guest->getStatusCode() === 302 && str_contains($guest->headers->get('Location'), 'login'),
        'Conversion must require authentication.',
    );
    $denied = new User(['name' => 'Denied', 'is_active' => true]);
    $denied->setRelation('roles', collect());
    auth()->guard('web')->setUser($denied);
    foreach ([[], ['export' => 1]] as $query) {
        $check(
            $httpKernel->handle(Request::create('/bom-conversion', 'GET', $query))->getStatusCode() === 403,
            'Conversion and export must require import.view permission.',
        );
        $check(
            $httpKernel->handle(Request::create('/sales-orders', 'GET', $query))->getStatusCode() === 403,
            'Data SO and its export must require import.view permission.',
        );
    }
    // Verify permission and Admin boundaries through Laravel's native authorization middleware.
    $viewer = new User(['name' => 'Viewer check', 'is_active' => true]);
    $viewer->setRelation('roles', Role::where('name', 'Viewer')->get());
    auth()->guard('web')->setUser($viewer);
    foreach (['/bom', '/sales-orders?cycle='.$cycle->id, '/bom-conversion?cycle='.$cycle->id, '/imports/so/history', '/imports/bom/history'] as $uri) {
        $check(
            $httpKernel->handle(Request::create($uri))->getStatusCode() === 200,
            'Viewer must retain read access: '.$uri.'.',
        );
    }
    foreach (
        ['/bom/create', '/imports/so', '/imports/bom', '/cycles/create', '/audit-logs', '/users', '/roles'] as $uri
    ) {
        $check(
            $httpKernel->handle(Request::create($uri))->getStatusCode() === 403,
            'Viewer must not access restricted actions: '.$uri.'.',
        );
    }
    $staff = new User(['name' => 'Staff check', 'is_active' => true]);
    $staff->setRelation('roles', Role::where('name', 'Staff RMC')->get());
    auth()->guard('web')->setUser($staff);
    foreach (['/bom/create', '/sales-orders', '/imports/so', '/imports/bom', '/cycles/create'] as $uri) {
        $check(
            $httpKernel->handle(Request::create($uri))->getStatusCode() === 200,
            'Staff RMC must retain management access: '.$uri.'.',
        );
    }
    foreach (['/users', '/roles'] as $uri) {
        $check(
            $httpKernel->handle(Request::create($uri))->getStatusCode() === 403,
            'Staff RMC must not access Admin pages: '.$uri.'.',
        );
    }
    $inactive = $user->fresh();
    $inactive->is_active = false;
    auth()->guard('web')->setUser($inactive);
    foreach (['/', '/bom', '/sales-orders', '/bom-conversion?cycle='.$cycle->id, '/users', '/roles'] as $uri) {
        $check(
            $httpKernel->handle(Request::create($uri))->getStatusCode() === 403,
            'Inactive Admin must not access protected pages: '.$uri.'.',
        );
    }
    // Test deletion only in an isolated transaction; production data is never touched.
    $previousEnvironment = $app->environment();
    $app->instance('env', 'testing');
    DB::beginTransaction();
    try {
        auth()->guard('web')->setUser($user->fresh());
        $deleteTarget = $manual->save(
            [...$manualData, 'part_no_fg_erp' => 'DELETE-FG', 'part_no_erp' => 'DELETE-MAT'],
            $master->revision(),
        );
        $deleteUrl = route('bom.destroy', $deleteTarget);
        $deleteRevision = $master->revision();
        $unchangedMaster = BomMaster::currentMaster()->whereKeyNot($deleteTarget->id)->firstOrFail();
        $sourceBatchId = $deleteTarget->import_batch_id;
        $bomCountBeforeDelete = BomMaster::count();
        $quantityCountBeforeDelete = SalesOrderQuantity::count();
        $cycleRevisionBeforeDelete = $cycle->fresh()->revision;
        $pendingDeleteSo = $imports->preview(
            'SO',
            ['mode' => 'new', 'cycle_name' => 'Deletion stale SO', 'base_month' => '2027-03'],
            $workbook([...$expectedSoHeaders, 'Mar-27'], [$soRow('DELETE-FG', 'A', [7])]),
        );
        $pendingDeleteBom = $imports->preview(
            'BOM',
            [],
            $workbook($expectedHeaders, [$bomRow('PENDING-FG', 'PENDING-MAT', 'LOCAL', '1')]),
        );
        $check(
            $pendingDeleteSo->status === 'preview' && $pendingDeleteBom->status === 'preview',
            'Deletion checks must start with valid SO and BOM previews.',
        );
        $adminList = $httpKernel->handle(Request::create('/bom', 'GET', ['q' => 'DELETE-MAT']));
        $adminDetail = $httpKernel->handle(Request::create('/bom/'.$deleteTarget->id));
        $check(
            $adminList->getStatusCode() === 200 &&
                str_contains($adminList->getContent(), 'action="'.$deleteUrl.'"') &&
                $adminDetail->getStatusCode() === 200 &&
                str_contains($adminDetail->getContent(), 'action="'.$deleteUrl.'"'),
            'Active Admin must see the delete action on both BOM list and detail pages.',
        );
        foreach ([$staff, $viewer, $denied, $inactive] as $forbiddenUser) {
            auth()->guard('web')->setUser($forbiddenUser);
            $deniedDelete = $httpKernel->handle(Request::create(
                $deleteUrl,
                'DELETE',
                ['revision' => $deleteRevision, 'confirmed' => '1'],
            ));
            $check(
                $deniedDelete->getStatusCode() === 403 && BomMaster::whereKey($deleteTarget->id)->exists(),
                'Staff, Viewer, a user without roles and inactive Admin must be unable to delete BOM through a direct request.',
            );
            if ($forbiddenUser === $staff || $forbiddenUser === $viewer) {
                $nonAdminList = $httpKernel->handle(Request::create('/bom', 'GET', ['q' => 'DELETE-MAT']));
                $nonAdminDetail = $httpKernel->handle(Request::create('/bom/'.$deleteTarget->id));
                $check(
                    $nonAdminList->getStatusCode() === 200 &&
                        ! str_contains($nonAdminList->getContent(), 'action="'.$deleteUrl.'"') &&
                        $nonAdminDetail->getStatusCode() === 200 &&
                        ! str_contains($nonAdminDetail->getContent(), 'action="'.$deleteUrl.'"'),
                    'Staff and Viewer must not see delete buttons in BOM list or detail.',
                );
            }
        }
        auth()->logout();
        auth()->forgetGuards();
        $guestDelete = $httpKernel->handle(Request::create(
            $deleteUrl,
            'DELETE',
            ['revision' => $deleteRevision, 'confirmed' => '1'],
        ));
        $check(
            $guestDelete->getStatusCode() === 302 &&
                str_contains($guestDelete->headers->get('Location'), 'login') &&
                BomMaster::whereKey($deleteTarget->id)->exists(),
            'Unauthenticated BOM deletion must redirect to login without deleting data.',
        );
        auth()->guard('web')->setUser($user->fresh());
        foreach ([['revision' => $deleteRevision], ['confirmed' => '1'], ['revision' => $deleteRevision, 'confirmed' => '0']] as $invalidDelete) {
            $rejectedDelete = $httpKernel->handle(Request::create(
                $deleteUrl, 'DELETE', $invalidDelete, [], [], ['HTTP_ACCEPT' => 'application/json'],
            ));
            $check(
                $rejectedDelete->getStatusCode() === 422 && BomMaster::whereKey($deleteTarget->id)->exists(),
                'BOM deletion must require accepted confirmation and a valid master revision.',
            );
        }
        $staleDelete = $httpKernel->handle(Request::create(
            $deleteUrl, 'DELETE', ['revision' => $deleteRevision - 1, 'confirmed' => '1'],
            [], [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        $check(
            $staleDelete->getStatusCode() === 422 &&
                BomMaster::whereKey($deleteTarget->id)->exists() &&
                $master->revision() === $deleteRevision,
            'A stale BOM delete request must be rejected without changing the master.',
        );
        $deleted = $httpKernel->handle(Request::create(
            $deleteUrl, 'DELETE', ['revision' => $deleteRevision, 'confirmed' => '1'],
            [], [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        $check(
            $deleted->getStatusCode() === 302 &&
                $deleted->headers->get('Location') === route('bom.index') &&
                ! BomMaster::whereKey($deleteTarget->id)->exists() &&
                BomMaster::count() === $bomCountBeforeDelete - 1 &&
                BomMaster::whereKey($unchangedMaster->id)->exists(),
            'Admin deletion must remove exactly the selected BOM row and redirect to its list.',
        );
        $deleteAudit = AuditLog::where('action', 'bom.delete')
            ->where('entity_id', $deleteTarget->id)
            ->first();
        $check(
            $deleteAudit !== null &&
                $deleteAudit->user_id === $user->id &&
                $deleteAudit->before['part_no_fg_erp'] === 'DELETE-FG' &&
                $deleteAudit->before['part_no_erp'] === 'DELETE-MAT' &&
                $deleteAudit->after === null,
            'BOM deletion must record the responsible Admin and the original row in its audit log.',
        );
        $check(
            ImportBatch::whereKey($sourceBatchId)->exists() &&
                ImportBatch::findOrFail($sourceBatchId)->rows()->exists() &&
                SalesOrderQuantity::count() === $quantityCountBeforeDelete,
            'Deleting a BOM row must preserve original import records and sales order quantities.',
        );
        $check(
            $master->revision() > $deleteRevision && $cycle->fresh()->revision > $cycleRevisionBeforeDelete,
            'Deleting BOM must update master and cycle revisions so active calculations follow the remaining master.',
        );
        $reject(fn () => $imports->commit($pendingDeleteSo), 'Deleting BOM must invalidate pending SO previews.');
        $reject(fn () => $imports->commit($pendingDeleteBom), 'Deleting BOM must invalidate pending BOM previews.');
        $repeatDelete = $httpKernel->handle(Request::create(
            $deleteUrl, 'DELETE', ['revision' => $master->revision(), 'confirmed' => '1'],
            [], [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        $check($repeatDelete->getStatusCode() === 404, 'An already deleted BOM must not be deleted twice.');

        $rollbackDeleteTarget = $manual->save(
            [...$manualData, 'part_no_fg_erp' => 'DELETE-ROLLBACK-FG', 'part_no_erp' => 'DELETE-ROLLBACK-MAT'],
            $master->revision(),
        );
        $rollbackDeleteRevision = $master->revision();
        $rollbackDeleteCycleRevision = $cycle->fresh()->revision;
        $failingDeleteService = new BomManagementService(
            new class extends AuditLogService
            {
                public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
                {
                    throw new RuntimeException('Simulated deletion audit failure.');
                }
            },
            $master,
        );
        try {
            $failingDeleteService->delete($rollbackDeleteTarget, $rollbackDeleteRevision);
            throw new RuntimeException('Expected deletion audit failure was not raised.');
        } catch (RuntimeException $error) {
            $check(
                $error->getMessage() === 'Simulated deletion audit failure.' &&
                    BomMaster::whereKey($rollbackDeleteTarget->id)->exists() &&
                    $master->revision() === $rollbackDeleteRevision &&
                    $cycle->fresh()->revision === $rollbackDeleteCycleRevision,
                'An audit failure must roll back the deleted BOM and master/cycle revision changes.',
            );
        }
    } finally {
        DB::rollBack();
        $app->instance('env', $previousEnvironment);
        auth()->guard('web')->setUser($user->fresh());
    }

    // Exercise all supported pages against the reduced schema, including an empty cycle.
    auth()->guard('web')->setUser($user->fresh());
    $check(
        strlen(app(PlanningCycleController::class)->show($cycle->fresh())->render()) > 0,
        'Cycle detail must render against the reduced schema.',
    );
    foreach (
        [
            '/',
            '/?cycle='.$legacyCycle->id,
            '/cycles',
            '/cycles/'.$cycle->id,
            '/bom',
            '/bom/'.$manualUpdated->id,
            '/sales-orders',
            '/imports/so',
            '/imports/bom',
            '/imports/so/history',
            '/imports/bom/history',
            '/audit-logs',
            '/users',
            '/roles',
        ] as $uri
    ) {
        $page = $httpKernel->handle(Request::create($uri));
        $check(
            $page->getStatusCode() === 200,
            'Supported page must render after cleanup: '.$uri.' ('.$page->getStatusCode().').',
        );
        $check(
            ! str_contains($page->getContent(), '/imports/forecast') &&
                ! str_contains($page->getContent(), '/calculations/') &&
                ! str_contains($page->getContent(), '/warehouses'),
            'Removed modules must not appear in supported navigation.',
        );
    }
    foreach (
        [
            'customers.index',
            'materials.index',
            'suppliers.index',
            'part_fgs.index',
            'units.index',
            'warehouses.index',
            'imports.forecast.index',
            'forecast-marketing.index',
            'calculations.local.index',
            'calculations.import.index',
            'calculation-runs.show',
            'reports.index',
        ] as $name
    ) {
        $check(! Illuminate\Support\Facades\Route::has($name), 'Removed route must not be registered: '.$name.'.');
    }
    config(['rmc.admin_password' => null]);
    $check(
        DB::connection()->getDriverName() === 'sqlite' && DB::connection()->getDatabaseName() === ':memory:',
        'Fresh installation checks must only touch the in-memory SQLite database.',
    );
    Schema::dropAllTables();
    $check(
        Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0,
        'All migrations must run on an empty database.',
    );
    $check(
        Artisan::call('db:seed', ['--database' => 'sqlite', '--force' => true]) === 0,
        'Seeders must run against the reduced schema.',
    );
    foreach ($removedTables as $table) {
        $check(! Schema::hasTable($table), 'A fresh seeded installation must exclude '.$table.'.');
    }
    $check(
        Role::count() === 3 && Permission::count() === 8,
        'Fresh seeding must work without warehouse and calculation modules.',
    );
    echo "PASS: $checks checks; SQLite :memory: only, no operational database changes.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    $failed = true;
} finally {
    foreach (glob($temp.'/imports/*') ?: [] as $path) {
        unlink($path);
    }
    foreach (glob($temp.'/*') ?: [] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    if (is_dir($temp.'/imports')) {
        rmdir($temp.'/imports');
    }
    rmdir($temp);
}
exit(empty($failed) ? 0 : 1);
