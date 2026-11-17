<?php

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BomConversionService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\MaterialAccumulationService;
use App\Services\PlanningLockService;
use App\Services\PlanningPeriodService;
use App\Services\SalesOrderDataService;
use App\Services\SalesOrderManualService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Integration checks never connect to the operational database.
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null, 'session.driver' => 'array', 'cache.default' => 'array', 'logging.default' => 'null']);
DB::purge('sqlite');
$app->instance('env', 'testing');
$app->instance(PlanningLockService::class, new class extends PlanningLockService
{
    public function masters(callable $callback): mixed
    {
        return $callback();
    }
});
$temp = sys_get_temp_dir().'/rmc-plan-check-'.bin2hex(random_bytes(8));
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
try {
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Fresh migrations must succeed.');
    $check(! Schema::hasTable('planning_cycles') && PlanningState::count() === 1, 'One planning state replaces cycles.');
    $check(! Schema::hasColumn('sales_order_rows', 'planning_cycle_id') && ! Schema::hasColumn('import_batches', 'cycle_name'), 'Runtime tables must not require cycles.');
    $check(Category::count() === 0, 'Category master starts empty.');
    $migration = require dirname(__DIR__).'/database/migrations/2026_11_05_000005_use_single_active_planning.php';
    $migration->down();
    $check(Schema::hasTable('planning_cycles'), 'Single-plan migration must roll back.');
    // Exercise a real legacy upgrade, with duplicate calendar periods and preserved history.
    $uid = DB::table('users')->insertGetId(['name' => 'Legacy', 'email' => 'legacy@example.invalid', 'password' => 'unused', 'is_active' => 1]);
    DB::table('planning_cycles')->where('id', 1)->update(['revision' => 8]);
    DB::table('planning_cycles')->insert(['id' => 2, 'name' => 'Second', 'base_month' => '2026-12-01', 'end_month' => '2026-12-01', 'revision' => 3, 'created_by' => $uid]);
    foreach ([1, 2] as $id) {
        DB::table('planning_periods')->insert(['id' => $id, 'planning_cycle_id' => $id, 'month' => '2026-12-01']);
        DB::table('import_batches')->insert(['id' => $id, 'user_id' => $uid, 'planning_cycle_id' => $id, 'type' => 'SO', 'mode' => 'new', 'status' => 'committed', 'filename' => 'legacy.xlsx', 'file_hash' => str_repeat((string) $id, 64), 'headers' => '[]', 'header_mapping' => '[]', 'summary' => '{}', 'committed_at' => now()]);
        DB::table('sales_order_rows')->insert(['id' => $id, 'import_batch_id' => $id, 'planning_cycle_id' => $id, 'source_line' => 2, 'customer_code' => '001', 'customer_name' => 'Legacy', 'erp_no' => 'FG', 'raw_values' => '[]']);
        DB::table('sales_order_quantities')->insert(['id' => $id, 'sales_order_row_id' => $id, 'planning_period_id' => $id, 'quantity' => $id * 10]);
    }
    $conflict = false;
    try {
        $migration->up();
    } catch (RuntimeException $e) {
        $conflict = str_contains($e->getMessage(), 'SO aktif');
    }
    $check($conflict && ! Schema::hasTable('planning_state'), 'Ambiguous overlapping legacy demand must fail before any mutation.');
    DB::table('sales_order_rows')->where('id', 2)->update(['destination' => 'B']);
    $migration->up();
    $check(PlanningState::current()->revision === 9 && PlanningPeriod::count() === 1, 'Upgrade keeps the revision and merges duplicate months.');
    $check(SalesOrderQuantity::orderBy('id')->pluck('quantity')->all() === ['10.000000', '20.000000'], 'Upgrade preserves all quantity values and IDs.');
    $check(SalesOrderQuantity::where('planning_period_id', 1)->count() === 2, 'Upgrade remaps SO quantities to the canonical month.');
    $check(ImportBatch::find(2)->summary['legacy_cycle']['name'] === 'Second', 'Legacy batch metadata is preserved.');
    $check(Artisan::call('migrate:reset', ['--database' => 'sqlite', '--force' => true]) === 0, 'Complete migration rollback must succeed.');
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Migrations must run again after rollback.');

    $check(Schema::hasTable('import_calculation_inputs'), 'Primary migrations create the Calculation Import input table.');
    $check(DB::table('import_calculation_inputs')->count() === 0, 'Calculation Import migration starts without example inputs.');
    $check((new ImportCalculationInput)->getTable() === 'import_calculation_inputs',
        'Calculation Import uses the primary database table without a separate connection.');

    app(RolePermissionSeeder::class)->run();
    app(UnitSeeder::class)->run();
    $user = User::create(['name' => 'Plan check', 'email' => 'plan@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->guard('web')->setUser($user->fresh());
    $staff = new User(['name' => 'Staff', 'is_active' => true]);
    $staff->setRelation('roles', Role::where('name', 'Staff RMC')->get());
    $viewer = new User(['name' => 'Viewer', 'is_active' => true]);
    $viewer->setRelation('roles', Role::where('name', 'Viewer')->get());
    $denied = new User(['name' => 'Denied', 'is_active' => true]);
    $denied->setRelation('roles', collect());
    $inactive = $user->fresh();
    $inactive->is_active = false;
    $httpKernel = $app->make(HttpKernel::class);
    $cookies = [];
    $http = function ($method, $uri, $payload = []) use ($httpKernel, &$cookies) {
        $response = $httpKernel->handle(Request::create($uri, $method, $payload, $cookies, [], ['HTTP_ACCEPT' => 'application/json']));
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $initial = $http('GET', '/sales-orders/create', ['base_month' => '2026-12', 'end_month' => '2027-02']);
    $check($initial->getStatusCode() === 200 && str_contains($initial->getContent(), 'quantities[2027-01-01]'), 'Manual input must work before the first period exists.');
    $check(PlanningPeriod::count() === 0, 'Opening an input form must not create periods.');
    foreach (['/', '/sales-orders', '/bom-conversion', '/material-accumulation', '/calculation-import', '/calculation-import/input-level', '/a3-report', '/imports/so', '/imports/bom'] as $uri) {
        $page = $http('GET', $uri);
        $check($page->getStatusCode() === 200 && ! str_contains($page->getContent(), 'name="planning_cycle_id"') && ! str_contains($page->getContent(), 'name="cycle"') && ! str_contains($page->getContent(), '/cycles'), 'Empty-state page renders without cycle controls: '.$uri.' (HTTP '.$page->getStatusCode().') '.substr(strip_tags($page->getContent()), 0, 250));
    }
    foreach (['import_calculation_openings', 'import_calculation_targets', 'import_calculation_state',
        'stock_movements', 'stock_accounts', 'import_stock_accounts', 'import_stock_movements',
        'local_calculation_plans', 'local_calculation_inputs'] as $removedTable) {
        $check(! Schema::hasTable($removedTable), 'Removed modules must not create database tables: '.$removedTable);
    }
    foreach ([
        ['GET', '/calculation-local'], ['GET', '/calculation-local?export=1'],
        ['GET', '/calculation-local/'.str_repeat('a', 64).'/edit'], ['POST', '/calculation-local'],
        ['GET', '/calculation-import/targets'],
        ['GET', '/import-stock'], ['GET', '/import-stock/history'],
        ['GET', '/import-stock/create'],
        ['GET', '/stock-transactions'], ['GET', '/stock-transactions?export=1'],
        ['GET', '/stock-transactions/create'], ['GET', '/stock-transactions/opening/create'],
        ['POST', '/stock-transactions'], ['POST', '/stock-transactions/opening'],
        ['GET', '/stock-transactions/1'], ['PUT', '/stock-transactions/accounts/1/opening'],
        ['PUT', '/stock-transactions/movements/1'], ['DELETE', '/stock-transactions/movements/1'],
    ] as [$method, $uri]) {
        $check($http($method, $uri)->getStatusCode() === 404, 'Removed endpoint is unavailable: '.$method.' '.$uri);
    }
    $removedModuleDashboard = $http('GET', '/');
    $check($removedModuleDashboard->getStatusCode() === 200 &&
        str_contains($removedModuleDashboard->getContent(), 'calculation-import') &&
        ! str_contains($removedModuleDashboard->getContent(), 'calculation-local') &&
        ! str_contains($removedModuleDashboard->getContent(), 'stock-transactions'),
        'Dashboard includes Calculation Import and excludes removed modules.');
    $master = app(BomMasterService::class);
    $bom = app(BomManagementService::class)->save(['part_no_fg_erp' => 'FG-A', 'part_no_erp' => 'MAT-A', 'source' => 'LOCAL', 'supplier_raw' => 'SUP', 'use' => 2, 'snp' => 4, 'unit' => 'PCS'], $master->revision());
    $imports = app(ImportService::class);
    $headers = array_keys(ExcelHeaderMapper::SO);
    $soRow = fn ($dest, $values) => ['001', 'Customer', $dest, 'Model', 'MODEL', 'PART', 'FG-A', ...$values];
    $import = function ($mode, $start, $end, $rows, $allow = false) use ($imports, $workbook, $headers, $soRow) {
        $months = app(PlanningPeriodService::class)->range($start, $end);

        return $imports->preview('SO', ['mode' => $mode, 'base_month' => $start, 'end_month' => $end, 'allow_duplicate' => $allow],
            $workbook([...$headers, ...$months], array_map(fn ($r) => $soRow($r[0], $r[1]), $rows)));
    };
    $qty = function ($dest, $month) {
        return SalesOrderQuantity::current()->whereHas('period', fn ($q) => $q->where('month', $month))
            ->whereHas('row', fn ($q) => $q->where('destination', $dest))->value('quantity');
    };
    $first = $import('continue', '2026-12', '2027-02', [['A', [10, 20, 30]], ['B', [5, 6, 7]]]);
    $check($first->status === 'preview' && PlanningPeriod::count() === 0, 'First import previews three months without creating periods.');
    $imports->commit($first);
    $check(PlanningPeriod::count() === 3 && SalesOrderQuantity::current()->count() === 6, 'First commit creates global monthly periods and SO.');
    $blocked = $import('continue', '2027-01', '2027-01', [['A', [5]]]);
    $check($blocked->status === 'invalid', 'Tambah bulan rejects an existing active SO month.');
    $upsert = $import('upsert', '2026-12', '2027-02', [['A', [null, 0, 44]]]);
    $check($upsert->status === 'preview', 'Upsert accepts blank cells and explicit zero.');
    $imports->commit($upsert);
    $check($qty('A', '2026-12-01') === '10.000000' && $qty('A', '2027-01-01') === '0.000000' && $qty('A', '2027-02-01') === '44.000000', 'Upsert skips blanks, preserves zero and updates selected values.');
    $check($qty('B', '2027-02-01') === '7.000000' && SalesOrderQuantity::whereNotNull('superseded_at')->count() === 2, 'Upsert preserves other identities and previous versions.');
    $newMonth = $import('continue', '2027-04', '2027-04', [['A', [50]]]);
    $imports->commit($newMonth);
    $check($qty('A', '2027-04-01') === '50.000000', 'Tambah bulan accepts a new month after a calendar gap.');
    $revise = $import('revise', '2027-01', '2027-01', [['A', [8]]]);
    $imports->commit($revise);
    $check($qty('A', '2027-01-01') === '8.000000' && $qty('B', '2027-01-01') === null && $qty('B', '2026-12-01') === '5.000000', 'Revisi replaces only selected months, including omitted identities.');
    $duplicate = $imports->reprocess($revise);
    $check($duplicate->status === 'preview' && $duplicate->mode === 'revise', 'Explicit reprocess retains revision mode and creates a new reviewable preview.');
    $duplicateAllowed = $import('revise', '2027-01', '2027-01', [['A', [8]]], true);
    $check($duplicateAllowed->status === 'preview', 'Explicit duplicate authorization allows an intentional repeat.');
    $stale = $import('upsert', '2027-02', '2027-02', [['A', [99]]]);
    $change = $import('upsert', '2027-02', '2027-02', [['A', [45]]]);
    $imports->commit($change);
    $reject(fn () => $imports->commit($stale), 'A stale planning revision cannot commit.');
    $check($qty('A', '2027-02-01') === '45.000000', 'Rejected stale import changes no active values.');
    $reprocessed = $imports->reprocess($stale);
    $check($reprocessed->status === 'preview', 'Reprocessing an uncommitted stale preview refreshes its revision.');
    $bad = $import('upsert', '2027-01', '2027-01', [['A', [-1]]]);
    $check($bad->status === 'invalid', 'Negative quantities are rejected.');
    $check($import('revise', '2027-03', '2027-03', [['A', [1]]])->status === 'invalid', 'Revisi requires an existing active SO month.');
    $reject(fn () => app(PlanningPeriodService::class)->range('2027-01', '2037-01'), 'A selection cannot exceed 120 months.');

    $manual = app(SalesOrderManualService::class);
    $manualData = ['mode' => 'upsert', 'base_month' => '2027-02', 'end_month' => '2027-03', 'revision' => PlanningState::current()->revision,
        'customer_code' => '001', 'customer_name' => 'Customer', 'destination' => 'A', 'model_name' => 'Model', 'model_code' => 'MODEL', 'part_no' => 'PART', 'erp_no' => 'FG-A',
        'quantities' => ['2027-02-01' => null, '2027-03-01' => 11]];
    $context = $manual->validate($manualData);
    $check(! PlanningPeriod::where('month', '2027-03-01')->exists() && count($context['quantities']) === 1, 'Manual preview skips blank cells without creating periods.');
    $previewPage = $http('POST', '/sales-orders/preview', $manualData);
    $check($previewPage->getStatusCode() === 200 && str_contains($previewPage->getContent(), 'Dilewati'), 'Manual preview renders skipped months: '.$previewPage->getStatusCode().' '.substr($previewPage->getContent(), 0, 500));
    $saved = $manual->save($manualData, $master->revision());
    $check($qty('A', '2027-03-01') === '11.000000' && $qty('A', '2027-02-01') === '45.000000', 'Manual save adds a month and preserves skipped existing values.');
    $check(array_keys($manual->editData($saved)['quantities']) === ['2026-12-01', '2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01'], 'Manual edit combines the active identity across all batches.');
    $reject(fn () => $manual->save($manualData, $master->revision()), 'Manual stale submissions are rejected.');
    $outOfRange = [...$manualData, 'revision' => PlanningState::current()->revision, 'quantities' => ['2028-01-01' => 1]];
    $reject(fn () => $manual->validate($outOfRange), 'Manual quantities outside the selected dates are rejected.');
    $staleBom = $import('upsert', '2027-02', '2027-02', [['A', [80]]]);
    $bom = app(BomManagementService::class)->save([...$bom->only(array_values(ExcelHeaderMapper::bomInputFields())), 'bom_id' => $bom->id, 'use' => 2], $master->revision());
    $reject(fn () => $imports->commit($staleBom), 'A BOM change invalidates earlier SO previews.');

    $planning = PlanningState::current();
    $periods = PlanningPeriod::orderBy('month')->get();
    $ids = $periods->pluck('id')->all();
    $orders = app(SalesOrderDataService::class);
    $rows = collect(iterator_to_array($orders->all($orders->items($planning, $ids), $planning, $ids)));
    $check($rows->count() === 2, 'Data SO combines global active identities without cycle filtering.');
    $accum = app(MaterialAccumulationService::class)->rows($planning, $ids, 'LOCAL')->firstWhere('part_no_erp', 'MAT-A');
    $dec = $periods->first(fn ($p) => $p->month->format('Y-m') === '2026-12');
    $jan = $periods->first(fn ($p) => $p->month->format('Y-m') === '2027-01');
    $check($accum['months'][$dec->id] === '30.000000' && $accum['months'][$jan->id] === '16.000000', 'Material accumulation combines destinations and applies USE.');
    foreach (['/', '/bom', '/bom/create', '/bom/'.$bom->id, '/sales-orders', '/sales-orders/create', '/sales-orders/'.$saved->id.'/edit', '/bom-conversion', '/material-accumulation', '/imports/so', '/imports/so/history', '/imports/so/'.$first->id, '/imports/bom', '/imports/bom/history', '/units', '/categories', '/audit-logs', '/roles', '/users'] as $uri) {
        $page = $http('GET', $uri);
        $check($page->getStatusCode() === 200 && ! str_contains($page->getContent(), 'name="cycle"') && ! str_contains($page->getContent(), '/cycles'), 'Populated page renders without cycles: '.$uri);
    }
    // Column filters must include rows outside the current 15-row page.
    DB::beginTransaction();
    try {
        for ($i = 1; $i <= 32; $i++) {
            BomMaster::create([
                'part_no_fg_erp' => sprintf('FILTER-%02d', $i),
                'part_no_erp' => sprintf('FILTER-MAT-%02d', $i),
                'part_name' => 'Filter fixture',
                'source' => $i === 32 ? 'IMPORT' : 'LOCAL',
                'supplier_raw' => $i === 31 ? 'OTHER' : 'GLOBAL-SUP',
                'use' => '1.25', 'price' => $i === 32 ? null : 1250,
                'import_batch_id' => $bom->import_batch_id,
            ]);
        }
        $filteredPage = function (array $filters = [], array $extra = []) use ($http, $check) {
            $response = $http('GET', '/bom', [
                'q' => 'Filter fixture', 'filters' => json_encode($filters), ...$extra,
            ]);
            $check($response->getStatusCode() === 200, 'Global BOM filters render successfully: '.substr($response->getContent(), 0, 200));

            return $response->original->getData();
        };
        $data = $filteredPage();
        $check($data['records']->total() === 32 && $data['records']->count() === 15, 'BOM keeps pagination across all matching records.');
        $check(collect($data['columnOptions'])->every(fn ($column) => $column['options'] === null),
            'BOM page defers column choices until the header is opened.');
        $materialOptions = $http('GET', '/bom', ['q' => 'Filter fixture', 'column_options' => 'part_no_erp'])->getData(true)['options'];
        $check(in_array('FILTER-MAT-32', array_column($materialOptions, 'value'), true), 'Column choices include values from later pages.');
        $data = $filteredPage(['part_no_erp' => ['FILTER-MAT-32']]);
        $check($data['records']->total() === 1 && $data['records']->first()->part_no_erp === 'FILTER-MAT-32', 'A value on page three is found by the global filter.');
        $data = $filteredPage(['supplier_raw' => ['GLOBAL-SUP']], ['page' => 2]);
        $check($data['records']->total() === 31 && $data['records']->count() === 15 &&
            str_contains($data['records']->nextPageUrl(), 'filters='), 'Filtered pagination retains the filter and total.');
        $data = $filteredPage(['supplier_raw' => ['GLOBAL-SUP'], 'price' => ['']], ['source' => 'IMPORT']);
        $check($data['records']->total() === 1 && $data['records']->first()->part_no_erp === 'FILTER-MAT-32', 'Column filters combine with source and blank values.');
        $data = $filteredPage(['price' => ['1250.000000'], 'use' => ['1.250000']]);
        $check($data['records']->total() === 31, 'Numeric filter values use exact underlying decimals.');
        $data = $filteredPage(['part_no_erp' => []]);
        $check($data['records']->total() === 0, 'Deselecting every value returns zero records.');
        $check(str_contains($http('GET', '/bom', ['q' => 'Filter fixture', 'filters' => '{"part_no_erp":[]}'])->getContent(), 'data-column-server'), 'Zero results retain the filter controls for reset.');
        $data = $filteredPage(['validasi_so' => ['CEK']]);
        $check($data['records']->total() === 32, 'SO filter uses computed validation rather than the stored column.');
        $soFiltered = $http('GET', '/bom', ['filters' => '{"validasi_so":["OK"]}']);
        $check($soFiltered->getStatusCode() === 200 && $soFiltered->original->getData()['records']->getCollection()->every(fn ($item) => $item->validasi_so === 'OK') &&
            $soFiltered->original->getData()['records']->total() > 0, 'SO OK filter matches active committed SO.');

        $export = $http('GET', '/bom', ['q' => 'Filter fixture', 'filters' => '{"supplier_raw":["GLOBAL-SUP"]}', 'export' => 1, 'page' => 2]);
        $check($export->getStatusCode() === 200, 'Filtered BOM export succeeds.');
        ob_start();
        $export->sendContent();
        $binary = ob_get_clean();
        $exportPath = $temp.'/bom-filter-export.xlsx';
        file_put_contents($exportPath, $binary);
        $book = IOFactory::load($exportPath);
        $check($book->getActiveSheet()->getHighestDataRow() === 32, 'Export includes every filtered row across all pages.');
        $book->disconnectWorksheets();

        foreach (['{"id":["1"]}', '{"part_no_erp":"invalid"}', 'null', '123'] as $invalidFilters) {
            $check($http('GET', '/bom', ['filters' => $invalidFilters])->getStatusCode() === 422, 'Invalid filter structure or column names are rejected.');
        }
    } finally {
        DB::rollBack();
    }

    // Report column filtering must happen after conversion/accumulation and before pagination.
    DB::beginTransaction();
    try {
        for ($i = 1; $i <= 45; $i++) {
            BomMaster::create([
                'part_no_fg_erp' => 'FG-A', 'part_no_erp' => sprintf('REPORT-MAT-%02d', $i),
                'part_name' => 'Report filter fixture', 'source' => $i === 45 ? 'IMPORT' : 'LOCAL',
                'supplier_raw' => 'REPORT-SUP', 'use' => (string) ($i * 2), 'unit' => $i === 44 ? null : 'PCS',
                'price' => '1250.25', 'import_batch_id' => $bom->import_batch_id,
            ]);
        }
        // Another supplier contributes to the same accumulated material.
        BomMaster::create([
            'part_no_fg_erp' => 'FG-A', 'part_no_erp' => 'REPORT-MAT-45', 'source' => 'IMPORT',
            'supplier_raw' => 'REPORT-SUP-2', 'use' => '0.5', 'unit' => 'PCS',
            'import_batch_id' => $bom->import_batch_id,
        ]);
        $reportPage = function ($uri, array $filters = [], array $extra = []) use ($http, $check) {
            $response = $http('GET', $uri, ['q' => 'REPORT-MAT-', 'filters' => json_encode($filters), ...$extra]);
            $check($response->getStatusCode() === 200, 'Global report filter renders: '.$uri.' '.substr($response->getContent(), 0, 200));

            return $response->original->getData();
        };
        foreach (['/bom-conversion' => 46, '/material-accumulation' => 45] as $uri => $total) {
            $data = $reportPage($uri);
            $check($data['rows']->total() === $total && $data['rows']->count() === 20, 'Report retains 20-row pagination: '.$uri);
            $choices = $uri === '/bom-conversion'
                ? $http('GET', $uri, ['q' => 'REPORT-MAT-', 'column_options' => 'part_no_erp'])->getData(true)['options']
                : collect($data['columnOptions'])->firstWhere('field', 'part_no_erp')['options'];
            $check(in_array('REPORT-MAT-45', array_column($choices, 'value'), true), 'Filter choices cover page three: '.$uri);
            $data = $reportPage($uri, ['part_no_erp' => ['REPORT-MAT-45']]);
            $check($data['rows']->total() === ($uri === '/bom-conversion' ? 2 : 1), 'Global material filter reaches page three: '.$uri);
            $data = $reportPage($uri, ['source' => ['LOCAL']], ['page' => 2]);
            $check($data['rows']->total() === 44 && $data['rows']->count() === 20 &&
                str_contains($data['rows']->nextPageUrl(), 'filters='), 'Report pagination retains column filters: '.$uri);
            $data = $reportPage($uri, ['unit' => ['']], ['source' => 'LOCAL', 'period' => $dec->id]);
            $check($data['rows']->total() === 1, 'Blank filter combines with source and forecast period: '.$uri);
            $data = $reportPage($uri, ['part_no_erp' => []]);
            $check($data['rows']->total() === 0 && $data['summary'][$uri === '/bom-conversion' ? 'materials' : 'groups'] === 0,
                'Empty selection also clears report summary: '.$uri);
            $emptyPage = $http('GET', $uri, ['q' => 'REPORT-MAT-', 'filters' => '{"part_no_erp":[]}']);
            $check(str_contains($emptyPage->getContent(), 'data-column-server'), 'Zero results retain reset controls: '.$uri);

            $monthField = 'month_'.$dec->id;
            $data = $reportPage($uri, [$monthField => ['1.320']], ['period' => $dec->id]);
            $check($data['rows']->total() === 1, 'Monthly column filter uses displayed values from all rows: '.$uri);
            $row = $data['rows']->first();
            $check(($uri === '/bom-conversion' ? $row['bom']->part_no_erp : $row['part_no_erp']) === 'REPORT-MAT-44',
                'Monthly filter finds the correct material on a later page: '.$uri);
            $data = $reportPage($uri, [$monthField => ['0']], ['period' => $jan->id]);
            $check($data['rows']->total() === $total && ! array_key_exists($monthField, $data['columnFilters']),
                'Changing the forecast month clears filters for hidden month columns: '.$uri);

            $export = $http('GET', $uri, [
                'q' => 'REPORT-MAT-', 'filters' => '{"source":["LOCAL"]}', 'export' => 1, 'page' => 2, 'period' => $dec->id,
            ]);
            $check($export->getStatusCode() === 200, 'Filtered report export succeeds: '.$uri);
            ob_start();
            $export->sendContent();
            $binary = ob_get_clean();
            $exportPath = $temp.'/report-filter-export.xlsx';
            file_put_contents($exportPath, $binary);
            $book = IOFactory::load($exportPath);
            $check($book->getActiveSheet()->getHighestDataRow() === 45, 'Report export includes all 44 filtered rows: '.$uri);
            $book->disconnectWorksheets();
            foreach (['{"id":["1"]}', '{"month_999999":["0"]}', '{"part_no_erp":"invalid"}', '{"part_no_erp":{"bad":"REPORT-MAT-45"}}', 'null'] as $invalidFilters) {
                $check($http('GET', $uri, ['filters' => $invalidFilters])->getStatusCode() === 422, 'Invalid report filters are rejected: '.$uri);
            }
        }
        $data = $reportPage('/material-accumulation', ['month_'.$dec->id => ['1.358']], ['period' => $dec->id]);
        $check($data['rows']->total() === 1 && $data['rows']->first()['part_no_erp'] === 'REPORT-MAT-45' &&
            $data['rows']->first()['months'][$dec->id] === '1357.500000' && $data['summary']['bom_rows'] === 2,
            'Accumulation filters the complete sum from both suppliers without changing precision.');
        $monthChoices = $http('GET', '/bom-conversion', [
            'q' => 'REPORT-MAT-', 'column_options' => 'month_'.$dec->id,
        ]);
        $check($monthChoices->getStatusCode() === 200 &&
            in_array('1.320', array_column($monthChoices->getData(true)['options'], 'value'), true),
            'Lazy monthly choices still include forecast values from later pages.');
        $priceChoices = $http('GET', '/bom-conversion', ['q' => 'REPORT-MAT-', 'column_options' => 'price'])->getData(true)['options'];
        $check(in_array('Rp 1.250,25', array_column($priceChoices, 'value'), true),
            'Lazy numeric choices retain the displayed Rupiah format.');
        foreach (['/bom', '/bom-conversion'] as $uri) {
            $check($http('GET', $uri, ['column_options' => 'id'])->getStatusCode() === 422,
                'Lazy filter requests reject unsupported columns: '.$uri);
        }
        $data = $reportPage('/bom-conversion', ['price' => ['Rp 1.250,25']]);
        $check($data['rows']->total() === 45, 'Conversion price filters match the displayed Rupiah format.');
    } finally {
        DB::rollBack();
    }

    $editModePage = $http('GET', '/sales-orders/'.$saved->id.'/edit', ['base_month' => '2027-06', 'end_month' => '2027-06', 'mode' => 'continue']);
    $check($editModePage->getStatusCode() === 200 && str_contains($editModePage->getContent(), 'name="mode" value="continue"'), 'Edit form carries the selected mode into the preview payload.');
    $check($http('GET', '/sales-orders/'.$saved->id.'/edit', ['mode' => 'new'])->getStatusCode() === 422, 'Edit rejects the removed new-cycle mode.');
    $modePage = $http('GET', '/imports/so')->getContent();
    $modeDom = new DOMDocument;
    @$modeDom->loadHTML($modePage);
    $modeXpath = new DOMXPath($modeDom);
    $check($modeXpath->query('//select[@name="mode"]/option[@value!=""]')->length === 3, 'Import offers exactly three modes.');
    foreach (['/sales-orders', '/bom-conversion', '/material-accumulation'] as $uri) {
        $export = $http('GET', $uri, ['export' => 1, 'period' => $dec->id]);
        $check($export->getStatusCode() === 200 && str_contains($export->headers->get('Content-Disposition'), '.xlsx'), 'Global monthly export works: '.$uri);
        ob_start();
        $export->sendContent();
        $binary = ob_get_clean();
        $path = $temp.'/export.xlsx';
        file_put_contents($path, $binary);
        $book = IOFactory::load($path);
        $check($book->getActiveSheet()->getHighestRow() >= 2, 'Export contains data: '.$uri);
        if ($uri === '/sales-orders') {
            $check($book->getActiveSheet()->getCell('A2')->getValue() === '001' && $book->getActiveSheet()->getCell('H2')->getDataType() === 'n', 'SO export preserves identifier text and numeric quantities.');
        }
        $book->disconnectWorksheets();
    }
    auth()->guard('web')->setUser($viewer);
    foreach (['/sales-orders', '/bom-conversion', '/material-accumulation'] as $uri) {
        $check($http('GET', $uri)->getStatusCode() === 200, 'Viewer can read global planning: '.$uri);
    }
    foreach (['/sales-orders/create', '/imports/so', '/imports/bom'] as $uri) {
        $check($http('GET', $uri)->getStatusCode() === 403, 'Viewer cannot manage imports: '.$uri);
    }
    auth()->guard('web')->setUser($user->fresh());

    // HTTP writes must use the same month-only context as the forms.
    $httpData = [...$manualData, 'revision' => PlanningState::current()->revision, 'destination' => 'HTTP',
        'base_month' => '2027-05', 'end_month' => '2027-05', 'quantities' => ['2027-05-01' => 12]];
    $httpPreview = $http('POST', '/sales-orders/preview', $httpData);
    preg_match('/name="token" value="([^"]+)"/', $httpPreview->getContent(), $tokenMatch);
    $check($httpPreview->getStatusCode() === 200 && isset($tokenMatch[1]), 'Manual HTTP preview creates a confirmation token.');
    $httpCommit = $http('POST', '/sales-orders/commit', ['token' => $tokenMatch[1], 'confirmed' => 1]);
    $check($httpCommit->getStatusCode() === 302 && $qty('HTTP', '2027-05-01') === '12.000000', 'Manual HTTP commit saves a new month without a cycle.');
    $revisionBeforeRetry = PlanningState::current()->revision;
    $http('POST', '/sales-orders/commit', ['token' => $tokenMatch[1], 'confirmed' => 1]);
    $check(PlanningState::current()->revision === $revisionBeforeRetry, 'A used manual confirmation token cannot write twice.');
    $may = PlanningPeriod::where('month', '2027-05-01')->firstOrFail();
    $httpOrder = SalesOrderRow::where('destination', 'HTTP')->firstOrFail();
    $deleteHttp = $http('DELETE', '/sales-orders/'.$httpOrder->id, ['period' => $may->id, 'revision' => $revisionBeforeRetry, 'confirmed' => 1]);
    $check($deleteHttp->getStatusCode() === 302 && $qty('HTTP', '2027-05-01') === null &&
        $qty('A', '2027-02-01') === '45.000000', 'Deleting one identity/month leaves other SO unchanged.');
    $reused = $import('continue', '2027-05', '2027-05', [['A', [2]]]);
    $check($reused->status === 'preview', 'An emptied month can be populated again with Tambah bulan.');
    $replayed = $imports->reprocess($first);
    $check($replayed->mode === 'upsert' && $replayed->status === 'preview', 'Reprocess of the first committed import uses upsert to preserve later identities.');
    $rollbackBatch = $import('upsert', '2027-06', '2027-06', [['A', [9]]]);
    $stateBeforeFailure = PlanningState::current()->revision;
    $quantityCount = SalesOrderQuantity::count();
    $audit = $app->make(AuditLogService::class);
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $subject, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'import.commit') {
                throw new RuntimeException('Simulated audit failure');
            }

            return parent::record($action, $subject, $before, $after);
        }
    });
    $app->forgetInstance(ImportService::class);
    try {
        $reject(fn () => app(ImportService::class)->commit($rollbackBatch), 'An import failure rolls back the transaction.');
        $check(! PlanningPeriod::where('month', '2027-06-01')->exists() && SalesOrderQuantity::count() === $quantityCount &&
            PlanningState::current()->revision === $stateBeforeFailure, 'Failed import leaves no new period, quantity or revision.');
    } finally {
        $app->instance(AuditLogService::class, $audit);
        $app->forgetInstance(ImportService::class);
        $imports = app(ImportService::class);
    }

    // Material size checks share the private SQLite fixtures, with all changes rolled back.
    (function () use ($app, $check, $reject, $temp) {
        $previousUser = auth()->guard('web')->user();
        $previousRequest = app('request');
        $autofillAuditCount = AuditLog::where('action', 'bom.material_size_autofill')->count();
        $fixture = 0;
        DB::beginTransaction();
        try {
            $user = User::create([
                'name' => 'Size check', 'email' => 'size-check@example.invalid',
                'password' => bin2hex(random_bytes(20)), 'is_active' => true,
            ]);
            $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
            auth()->guard('web')->setUser($user->fresh());
            $batch = ImportBatch::create([
                'user_id' => $user->id, 'type' => 'BOM', 'mode' => 'master', 'status' => 'committed',
                'filename' => 'Size fixtures', 'file_hash' => hash('sha256', 'Size fixtures'),
                'headers' => [], 'header_mapping' => [], 'summary' => [], 'committed_at' => now(),
            ]);
            $seed = fn ($code, $part, $size = null, $extra = []) => BomMaster::create([
                'part_no_fg_erp' => 'SIZE-FG-'.$code, 'part_no_erp' => 'SIZE-MAT-'.$code,
                'source' => 'LOCAL', 'supplier_raw' => 'SIZE-SUP', 'use' => '1',
                'part_no_old' => $part, 'ukuran_material' => $size, 'import_batch_id' => $batch->id,
                'is_current' => true, 'is_active' => true, ...$extra,
            ]);
            $fields = fn ($item, $changes = []) => [
                ...$item->only(array_values(ExcelHeaderMapper::bomInputFields())), 'use' => '1', ...$changes,
            ];
            $current = fn ($item) => BomMaster::currentMaster()->where('part_no_erp', $item->part_no_erp)->firstOrFail();
            $master = app(BomMasterService::class);
            $manager = app(BomManagementService::class);
            $imports = app(ImportService::class);
            $httpKernel = $app->make(HttpKernel::class);
            $cookies = [];
            $http = function ($method, $url, $data = []) use ($httpKernel, &$cookies) {
                $response = $httpKernel->handle(Request::create(
                    $url, $method, $data, $cookies, [], ['HTTP_ACCEPT' => 'application/json'],
                ));
                foreach ($response->headers->getCookies() as $cookie) {
                    $cookies[$cookie->getName()] = $cookie->getValue();
                }

                return $response;
            };
            $file = function ($values) use ($temp, &$fixture) {
                $path = $temp.'/size-'.++$fixture.'.xlsx';
                $book = new Spreadsheet;
                $book->getActiveSheet()->fromArray([
                    array_keys(ExcelHeaderMapper::bomInputFields()),
                    ...array_map(fn ($row) => array_map(fn ($field) => $row[$field] ?? null,
                        array_values(ExcelHeaderMapper::bomInputFields())), $values),
                ], null, 'A1', true);
                (new Xlsx($book))->save($path);
                $book->disconnectWorksheets();

                return $path;
            };

            $manual = collect(range(1, 9))->map(fn ($n) => $seed('MANUAL-'.$n, '1100000 X 4800'));
            $exception = $seed('EXCEPTION', '1100000 X 4800', 4700);
            $unrelated = [
                $seed('OTHER-PART', '2200000 X 4800'),
                $seed('OTHER-CASE', '1100000 x 4800'),
                $seed('OTHER-SPACING', '1100000  X 4800'),
                $seed('LEADING-ZERO', '01100000 X 4800'),
                $seed('INACTIVE', '1100000 X 4800', null, ['is_active' => false]),
                $seed('HISTORY', '1100000 X 4800', null, ['is_current' => false, 'is_active' => false]),
            ];
            $manualData = $fields($manual->first(), ['bom_id' => $manual->first()->id, 'ukuran_material' => 4800]);
            $revision = $master->revision();
            $preview = $http('POST', '/bom/preview', $manualData);
            $check($preview->getStatusCode() === 200 && str_contains($preview->getContent(), '8 baris BOM aktif lainnya'),
                'Manual preview discloses the eight other blank rows that will be filled.');
            $check($manual->every(fn ($item) => $item->fresh()->ukuran_material === null) && $master->revision() === $revision,
                'Preview does not write material sizes or change the BOM revision.');
            $token = $preview->original->getData()['token'];
            $saved = $http('POST', '/bom/commit', ['token' => $token, 'confirmed' => 1]);
            $check($saved->getStatusCode() === 302 && $manual->every(fn ($item) => $current($item)->ukuran_material === 4800),
                'Saving one row fills all nine matching blank rows.');
            $check($exception->fresh()->ukuran_material === 4700 && $exception->fresh()->is_current &&
                collect($unrelated)->every(fn ($item) => $item->fresh()->ukuran_material === null),
                'Filled exceptions, different full text, case, spacing, leading zeros, inactive rows and history remain untouched.');
            $check($manual->every(fn ($item) => ! $item->fresh()->is_current && $item->fresh()->ukuran_material === null) &&
                AuditLog::where('action', 'bom.material_size_autofill')->count() === $autofillAuditCount + 8,
                'Autofill creates audited new versions and preserves all historical blank values.');
            $override = $current($manual[1]);
            $manager->save($fields($override, ['bom_id' => $override->id, 'ukuran_material' => 4600]), $master->revision());
            $check($current($override)->ukuran_material === 4600 && $current($manual[2])->ukuran_material === 4800 &&
                $exception->fresh()->ukuran_material === 4700,
                'An automatically filled row remains independently editable.');

            $blankPartA = $seed('BLANK-PART-A', null);
            $blankPartB = $seed('BLANK-PART-B', null);
            $manager->save($fields($blankPartA, ['bom_id' => $blankPartA->id, 'ukuran_material' => 123]), $master->revision());
            $check($blankPartB->fresh()->ukuran_material === null, 'An empty PART NO OLD never groups unrelated materials.');
            $donor = $seed('LOOKUP-DONOR', 'LOOKUP X 5500', 5500);
            $lookup = $manager->validate($fields($donor, ['part_no_fg_erp' => 'NEW-LOOKUP-FG',
                'part_no_erp' => 'NEW-LOOKUP-MAT', 'ukuran_material' => null]));
            $check($lookup['fields']['ukuran_material'] === 5500 && count($lookup['materialSizeWarnings']) === 1,
                'A new manual row with an empty size inherits a single known matching size in preview.');

            $outside = $seed('OUTSIDE-IMPORT', 'IMPORT X 4800');
            $template = $fields($outside);
            $importRows = array_map(fn ($n) => [
                ...$template, 'part_no_fg_erp' => 'IMPORT-FG-'.$n, 'part_no_erp' => 'IMPORT-MAT-'.$n,
                'ukuran_material' => $n === 10 ? 4800 : null,
            ], range(1, 10));
            $importBatch = $imports->preview('BOM', [], $file($importRows));
            $previewRows = $importBatch->rows()->orderBy('line_number')->get();
            $sizeIndex = array_search('ukuran_material', array_values(ExcelHeaderMapper::bomInputFields()), true);
            $check($importBatch->status === 'preview' && $previewRows->every(fn ($row) => $row->normalized_values['ukuran_material'] === 4800) &&
                $previewRows->first()->raw_values[$sizeIndex] === null && count($previewRows->first()->warnings) === 1,
                'A donor in the last workbook row fills earlier blank rows without altering source cells.');
            $check($outside->fresh()->ukuran_material === null && count($importBatch->summary['material_size_updates']) === 1,
                'Import preview records an outside-file update without writing the master.');
            $importPage = $http('GET', '/imports/bom/'.$importBatch->id);
            $check($importPage->getStatusCode() === 200 && str_contains($importPage->getContent(), 'Diisi otomatis') &&
                str_contains($importPage->getContent(), '1 baris BOM aktif lainnya'),
                'Import preview displays inferred sizes and the additional matching master row.');
            $imports->commit($importBatch);
            $check(BomMaster::currentMaster()->where('part_no_old', 'IMPORT X 4800')->where('ukuran_material', 4800)->count() === 11 &&
                $outside->fresh()->ukuran_material === null && ! $outside->fresh()->is_current,
                'Import commit saves all ten workbook rows and versions the outside-file blank.');

            $importException = BomMaster::currentMaster()->where('part_no_erp', 'IMPORT-MAT-1')->firstOrFail();
            $manager->save($fields($importException, ['bom_id' => $importException->id, 'ukuran_material' => 4700]), $master->revision());
            $reimport = $imports->preview('BOM', [], $file([
                [...$importRows[0], 'ukuran_material' => null],
                [...$template, 'part_no_fg_erp' => 'IMPORT-NEW-FG', 'part_no_erp' => 'IMPORT-NEW-MAT'],
            ]));
            $reimportRows = $reimport->rows()->orderBy('line_number')->get();
            $check($reimportRows[0]->normalized_values['ukuran_material'] === 4700 &&
                $reimportRows[1]->normalized_values['ukuran_material'] === null && $reimportRows[1]->warnings,
                'Reimport keeps a saved per-row exception and warns instead of choosing between conflicting master sizes.');
            $imports->commit($reimport);
            $check($current($importException)->ukuran_material === 4700,
                'Committing an empty Excel size preserves its matching saved exception.');

            $conflictTemplate = [...$template, 'part_no_old' => 'CONFLICT X 4800'];
            $conflictBatch = $imports->preview('BOM', [], $file(array_map(fn ($n, $size) => [
                ...$conflictTemplate, 'part_no_fg_erp' => 'CONFLICT-FG-'.$n, 'part_no_erp' => 'CONFLICT-MAT-'.$n,
                'ukuran_material' => $size,
            ], [1, 2, 3], [4800, 4700, null])));
            $conflictRows = $conflictBatch->rows()->orderBy('line_number')->get();
            $check($conflictBatch->status === 'preview' && $conflictRows[0]->normalized_values['ukuran_material'] === 4800 &&
                $conflictRows[1]->normalized_values['ukuran_material'] === 4700 &&
                $conflictRows[2]->normalized_values['ukuran_material'] === null && $conflictRows[2]->warnings,
                'Conflicting explicit Excel sizes remain editable and blanks receive a warning without a guessed value.');
            $invalidBatch = $imports->preview('BOM', [], $file([
                [...$conflictTemplate, 'part_no_old' => 'INVALID X 99', 'part_no_erp' => 'INVALID-A', 'use' => '-1', 'ukuran_material' => 99],
                [...$conflictTemplate, 'part_no_old' => 'INVALID X 99', 'part_no_erp' => 'INVALID-B', 'ukuran_material' => null],
            ]));
            $check($invalidBatch->status === 'invalid' &&
                $invalidBatch->rows()->orderBy('line_number')->get()[1]->normalized_values['ukuran_material'] === null,
                'Invalid workbook rows cannot provide an inferred material size.');
            $reject(fn () => $imports->commit($invalidBatch), 'Invalid imports remain blocked.');

            $rollbackPeer = $seed('ROLLBACK-PEER', 'ROLLBACK X 4200');
            $rollbackBatch = $imports->preview('BOM', [], $file([
                $fields($rollbackPeer, ['part_no_fg_erp' => 'ROLLBACK-DONOR-FG',
                    'part_no_erp' => 'ROLLBACK-DONOR-MAT', 'ukuran_material' => 4200]),
            ]));
            $snapshot = DB::table('bom_master')->orderBy('id')->get()->toJson();
            $audit = app(AuditLogService::class);
            $app->instance(AuditLogService::class, new class extends AuditLogService
            {
                public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
                {
                    if ($action === 'bom.material_size_autofill') {
                        throw new RuntimeException('Synthetic size propagation failure.');
                    }

                    return parent::record($action, $entity, $before, $after);
                }
            });
            try {
                $failed = false;
                try {
                    $imports->commit($rollbackBatch);
                } catch (RuntimeException $error) {
                    $failed = $error->getMessage() === 'Synthetic size propagation failure.';
                }
                $check($failed && DB::table('bom_master')->orderBy('id')->get()->toJson() === $snapshot &&
                    $rollbackBatch->fresh()->status === 'preview',
                    'Propagation failure rolls back workbook rows, related versions and batch status together.');
            } finally {
                $app->instance(AuditLogService::class, $audit);
            }
            $variantBase = [
                ...$template, 'part_no_fg_erp' => 'VARIANT-ERP-FG', 'part_no_erp' => 'VARIANT-MATERIAL',
                'part_no_fg' => '16302-78060', 'part_no_old' => 'VARIANT X 4800',
                'ukuran_material' => 4800, 'rasio_ng' => '1.05', 'unit' => 'PCS', 'use' => null,
            ];
            $variantRows = [
                $variantBase,
                [...$variantBase, 'part_no_fg' => '16302-E0050', 'use' => 5088],
                [...$variantBase, 'part_no_fg' => '16302-E0050', 'use' => 2256],
                [...$variantBase, 'part_no_fg' => '16302-E0050', 'use' => 2429],
                [...$variantBase, 'part_no_fg' => '16302-E0440', 'use' => 2256],
            ];
            $variantBatch = $imports->preview('BOM', [], $file($variantRows));
            $check($variantBatch->status === 'preview' && $variantBatch->valid_rows === 5 &&
                $variantBatch->rows()->orderBy('line_number')->first()->normalized_values['use'] === '0.000000',
                'Different PART NO FG or USE values form valid BOM variants and an empty USE becomes zero.');
            $variantPage = $http('GET', '/imports/bom/'.$variantBatch->id);
            $check($variantPage->getStatusCode() === 200 && str_contains($variantPage->getContent(), 'USE kosong dianggap 0'),
                'Import preview discloses the zero used for an empty source cell.');
            $imports->commit($variantBatch);
            $variants = BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')->get();
            $check($variants->count() === 5 && $variants->where('use', '2256.000000')->count() === 2 &&
                $variants->where('use', '0.000000')->count() === 1,
                'Commit retains every active variant, including identical USE with different PART NO FG.');
            $repeatedBatch = $imports->preview('BOM', [], $file($variantRows));
            $imports->commit($repeatedBatch);
            $check(BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')->count() === 5 &&
                $variants->every(fn ($item) => ! $item->fresh()->is_current),
                'Reimport updates the matching variant without replacing other variants or duplicating active rows.');
            $duplicateVariants = $imports->preview('BOM', [], $file([
                $variantRows[2], [...$variantRows[2], 'use' => '2256,0000'],
            ]));
            $check($duplicateVariants->status === 'invalid' &&
                str_contains(implode(' ', $duplicateVariants->rows()->orderBy('line_number')->get()[1]->errors), 'duplikat'),
                'The same full identity with numerically equal USE values is still rejected as a duplicate.');
            $zeroDuplicate = $imports->preview('BOM', [], $file([
                $variantBase, [...$variantBase, 'use' => 0],
            ]));
            $check($zeroDuplicate->status === 'invalid',
                'Empty USE and explicit zero represent the same identity.');
            $reject(fn () => $manager->validate($variantRows[2]),
                'Manual validation rejects an existing full BOM identity.');
            $check($master->values([...$variantBase, 'use' => '  '])['use'] === '0.000000',
                'Whitespace-only USE also normalizes to zero.');

            $variantPeriod = PlanningPeriod::firstOrCreate(['month' => '2042-01-01']);
            $variantSoBatch = ImportBatch::create([
                'user_id' => $user->id, 'type' => 'SO', 'mode' => 'upsert', 'status' => 'committed',
                'filename' => 'Variant SO fixture', 'file_hash' => hash('sha256', 'Variant SO fixture'),
                'headers' => [], 'header_mapping' => [], 'summary' => [], 'committed_at' => now(),
            ]);
            $variantOrder = SalesOrderRow::create([
                'import_batch_id' => $variantSoBatch->id, 'source_line' => 2, 'customer_code' => 'VARIANT',
                'customer_name' => 'Variant check', 'erp_no' => 'VARIANT-ERP-FG', 'raw_values' => [],
            ]);
            SalesOrderQuantity::create([
                'sales_order_row_id' => $variantOrder->id, 'planning_period_id' => $variantPeriod->id, 'quantity' => 100,
            ]);
            $conversion = app(BomConversionService::class);
            $planning = PlanningState::current();
            $converted = $conversion->convert(
                $conversion->items($planning, [$variantPeriod->id], null, 'VARIANT-ERP-FG')->get(),
                $planning, [$variantPeriod->id],
            );
            $requirements = $converted->map(fn ($row) => $row['months'][$variantPeriod->id]['requirement'])->all();
            sort($requirements);
            $expected = ['0.000000', '111.300000', '49.350000', '49.350000', '53.134374'];
            sort($expected);
            $check($converted->count() === 5 && $requirements === $expected,
                'BOM Conversion computes every variant separately and a zero USE produces a zero requirement.');
            $accumulated = app(MaterialAccumulationService::class)->rows(
                $planning, [$variantPeriod->id], null, 'VARIANT-MATERIAL',
            );
            $check($accumulated->count() === 1 && $accumulated->first()['bom_rows'] === 5 &&
                $accumulated->first()['months'][$variantPeriod->id] === '263.134374',
                'Material accumulation sums all variant requirements after their individual calculations.');

            $manualZero = $http('POST', '/bom/preview', [...$variantBase, 'part_no_fg' => 'MANUAL-ZERO', 'use' => '']);
            $check($manualZero->getStatusCode() === 200 &&
                $manualZero->original->getData()['fields']['use'] === '0.000000',
                'Manual HTTP input accepts and previews an empty USE as zero.');
            $createPage = $http('GET', '/bom/create');
            $dom = new DOMDocument;
            @$dom->loadHTML($createPage->getContent());
            $xpath = new DOMXPath($dom);
            $check($xpath->query('//input[@name="use" and @required]')->length === 0,
                'The browser permits an empty USE input.');
            $manualVariant = BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')
                ->where('part_no_fg', '16302-78060')->firstOrFail();
            $unchangedVariants = BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')
                ->whereKeyNot($manualVariant->id)->pluck('id')->all();
            $manager->save([...$variantBase, 'bom_id' => $manualVariant->id, 'use' => '10'], $master->revision());
            $check(! $manualVariant->fresh()->is_current &&
                BomMaster::currentMaster()->whereKey($unchangedVariants)->count() === 4 &&
                BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')->count() === 5,
                'Editing a targeted variant versions only that row while all other variants remain active.');

            $manager->save($fields($donor, ['bom_id' => $donor->id, 'price' => '1']), $master->revision());
            $reject(fn () => $imports->commit($rollbackBatch), 'A BOM change invalidates an earlier size propagation preview.');
            $check($rollbackPeer->fresh()->ukuran_material === null, 'A stale preview cannot modify related rows.');
        } finally {
            DB::rollBack();
            $app->instance('request', $previousRequest);
            if ($previousUser) {
                auth()->guard('web')->setUser($previousUser);
            } else {
                auth()->guard('web')->forgetUser();
            }
        }
    })();

    require __DIR__.'/checks/categories.php';
    require __DIR__.'/checks/bom-categories.php';
    require __DIR__.'/checks/units.php';
    require __DIR__.'/checks/calculation-import.php';
    echo 'Single active planning / BOM: '.$checks." checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    // Only the explicitly created temporary directory is removed.
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($temp);
}
