<?php

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\BomReference;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\Permission;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use App\Models\Unit;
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
require_once __DIR__.'/checks/input-fixtures.php';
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

    $check(Unit::count() === 0, 'Fresh installation starts without seeded Units.');
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Plan check', 'email' => 'plan@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->guard('web')->setUser($user->fresh());
    $staff = new User(['name' => 'Staff', 'is_active' => true]);
    $editorRole = Role::create(['name' => 'Test Master Editor', 'is_system' => false]);
    $editorRole->permissions()->sync(Permission::whereIn('name', [
        'dashboard.view', 'master.view', 'master.manage', 'import.view', 'import.manage', 'a3.view', 'a3.manage',
    ])->pluck('id'));
    $staff->setRelation('roles', collect([$editorRole->load('permissions')]));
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
    $masterTableChecks = function () use ($app, $user, $http, $check) {
        $previousRequest = app('request');
        $previousUser = auth()->user();
        DB::beginTransaction();
        try {
            auth()->guard('web')->setUser($user->fresh());
            $batch = ImportBatch::create([
                'user_id' => $user->id, 'type' => 'BOM', 'mode' => 'master', 'status' => 'committed',
                'filename' => 'pagination-check', 'file_hash' => hash('sha256', 'pagination-check'),
                'headers' => [], 'header_mapping' => [], 'summary' => [], 'committed_at' => now(),
            ]);
            for ($i = 1; $i <= 27; $i++) {
                $name = sprintf('PAGING-MASTER-%02d', $i);
                Category::create(['name' => $name]);
                foreach (BomReference::definitions() as $model) {
                    $model::create(['name' => $name]);
                }
                Unit::create(['code' => sprintf('PAGING-%02d', $i), 'name' => $name, 'is_active' => true]);
                BomMaster::create(completeBomFixture([
                    'part_no_fg_erp' => $name, 'part_no_erp' => 'MAT-'.$name, 'part_name' => $name,
                    'price' => $i, 'import_batch_id' => $batch->id,
                ]));
            }
            $previews = [];
            foreach (['categories' => 'categories', 'divisions' => 'records', 'customers' => 'records',
                'suppliers' => 'records', 'bom-statuses' => 'records', 'units' => 'units', 'bom' => 'records'] as $resource => $variable) {
                $field = $resource === 'bom' ? 'part_no_fg_erp' : 'name';
                $payload = ['q' => 'PAGING-MASTER', 'sort' => $field, 'direction' => 'desc', 'per_page' => 10, 'page' => 2];
                $page = $http('GET', '/'.$resource, $payload);
                $check($page->getStatusCode() === 200, 'Master table page renders: '.$resource);
                $records = $page->original->getData()[$variable];
                $check($records->total() === 27 && $records->count() === 10 && $records->firstItem() === 11
                    && $records->first()->$field === 'PAGING-MASTER-17',
                    'Sorting and pagination run across all matching rows: '.$resource);
                $dom = new DOMDocument;
                @$dom->loadHTML($page->getContent());
                $xpath = new DOMXPath($dom);
                $numbers = iterator_to_array($xpath->query('//*[@data-row-number]'));
                $check(array_map(fn ($cell) => (int) $cell->textContent, $numbers) === range(11, 20),
                    'Master numbering continues on page two: '.$resource);
                $check($xpath->query('//select[@name="per_page"]/option')->length === 4
                    && $xpath->query('//input[@name="sort" and @value="'.$field.'"]')->length === 1,
                    'Page size and sorting survive a filter submission: '.$resource);
                $sort = $xpath->query('//th[@aria-sort="descending"]//a')->item(0);
                parse_str(parse_url($sort?->getAttribute('href') ?? '', PHP_URL_QUERY) ?? '', $query);
                $check(($query['direction'] ?? null) === 'asc' && ! isset($query['page'])
                    && ($query['q'] ?? null) === 'PAGING-MASTER' && (int) ($query['per_page'] ?? 0) === 10,
                    'Changing sort resets the page and retains filters: '.$resource);
                parse_str(parse_url($records->nextPageUrl(), PHP_URL_QUERY), $query);
                $check(($query['sort'] ?? null) === $field && ($query['direction'] ?? null) === 'desc'
                    && (int) ($query['page'] ?? 0) === 3, 'Pagination retains ordering and filters: '.$resource);
                foreach ([25, 50, 100] as $size) {
                    $sizePage = $http('GET', '/'.$resource, [...$payload, 'per_page' => $size, 'page' => 1]);
                    $check($sizePage->getStatusCode() === 200
                        && $sizePage->original->getData()[$variable]->count() === min(27, $size),
                        'Master page size is applied on the server: '.$resource.' '.$size);
                }
                $lastPage = $http('GET', '/'.$resource, [...$payload, 'per_page' => 25, 'page' => 2]);
                $check($lastPage->getStatusCode() === 200 && $lastPage->original->getData()[$variable]->count() === 2
                    && str_contains($lastPage->getContent(), 'data-row-number>26</td>'),
                    'The final page numbers its remaining records correctly: '.$resource);
                $searched = $http('GET', '/'.$resource, ['q' => 'PAGING-MASTER-07']);
                $check($searched->getStatusCode() === 200 && $searched->original->getData()[$variable]->total() === 1,
                    'Master search includes records outside the first page: '.$resource);
                $empty = $http('GET', '/'.$resource, ['q' => 'PAGING-NO-MATCH']);
                $check($empty->getStatusCode() === 200 && $empty->original->getData()[$variable]->total() === 0,
                    'Empty master results retain a usable filter form: '.$resource);
                foreach ([['per_page' => 100000], ['sort' => 'name desc; DROP TABLE users'],
                    ['direction' => ['desc']], ['page' => -1]] as $invalid) {
                    $check($http('GET', '/'.$resource, $invalid)->getStatusCode() === 422,
                        'Invalid pagination and ordering are rejected before querying: '.$resource);
                }
                if (in_array($resource, ['bom', 'categories'], true)) {
                    $previews[$resource] = $page->getContent();
                }
            }
            $numeric = $http('GET', '/bom', ['q' => 'PAGING-MASTER', 'sort' => 'price', 'direction' => 'desc']);
            $check($numeric->getStatusCode() === 200
                && (float) $numeric->original->getData()['records']->first()->price === 27.0,
                'BOM prices sort numerically across all pages.');
            $counts = $http('GET', '/units', ['sort' => 'bom_rows_count', 'direction' => 'desc']);
            $check($counts->getStatusCode() === 200, 'Unit usage counts support server-side sorting.');

            return $previews;
        } finally {
            DB::rollBack();
            $app->instance('request', $previousRequest);
            auth()->guard('web')->setUser($previousUser ?? $user->fresh());
        }
    };
    if (in_array('--calculation-filters', $argv, true)) {
        \App\Models\Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'PCS', 'is_active' => true]);
        $batch = ImportBatch::create([
            'user_id' => $user->id, 'type' => 'BOM', 'mode' => 'master', 'status' => 'committed',
            'filename' => 'calculation-filter-check', 'file_hash' => hash('sha256', 'calculation-filter-check'),
            'headers' => [], 'header_mapping' => [], 'summary' => [], 'committed_at' => now(),
        ]);
        for ($i = 1; $i <= 12; $i++) {
            BomMaster::create(completeBomFixture([
                'part_no_erp' => sprintf('FILTER-MAT-%02d', $i), 'supplier_raw' => 'FILTER-SUP-A',
                'unit' => 'PCS', 'snp' => 25, 'price' => '1500.5', 'import_batch_id' => $batch->id,
            ]));
        }
        BomMaster::create(completeBomFixture([
            'part_no_erp' => 'FILTER-MAT-12', 'supplier_raw' => 'FILTER-SUP-B',
            'unit' => 'PCS', 'snp' => 25, 'price' => '1500.5', 'import_batch_id' => $batch->id,
        ]));
        $baseQuery = ['period' => 'all', 'source' => '', 'q' => 'FILTER-MAT', 'per_page' => 10];
        $page = $http('GET', '/calculation-import', $baseQuery);
        $check($page->getStatusCode() === 200, 'Calculation filter page renders.');
        $data = $page->original->getData();
        $check(count($data['columnOptions']) === count(\App\Services\ImportCalculationService::COLUMNS) + 5, 'Metadata and no-period forecast columns have filter options.');
        $check($data['rows']->total() === 12 && $data['rows']->count() === 10, 'Pagination counts grouped materials.');
        $options = collect($data['columnOptions'])->firstWhere('field', 'supplier_raw')['options'];
        $check(in_array('FILTER-SUP-B', array_column($options, 'value'), true), 'Options include suppliers beyond the first page.');
        foreach (\App\Services\ImportCalculationService::COLUMNS as $field) {
            $check(str_contains($page->getContent(), 'data-column-filter-field="'.$field.'"'), 'Header exposes filter: '.$field);
        }
        $filterQuery = [...$baseQuery, 'filters' => json_encode(['supplier_raw' => ['FILTER-SUP-B'], 'unit' => ['PCS']])];
        $filtered = $http('GET', '/calculation-import', $filterQuery);
        $filteredData = $filtered->original->getData();
        $check($filtered->getStatusCode() === 200 && $filteredData['rows']->total() === 1
            && $filteredData['rows']->first()['part_no_erp'] === 'FILTER-MAT-12', 'Filters match any supplier within a grouped material before pagination.');
        $check(count($filteredData['rows']->first()['metadata']['supplier_raw']) === 2, 'Filtering retains all material compositions.');
        $empty = $http('GET', '/calculation-import', [...$baseQuery, 'filters' => json_encode(['supplier_raw' => []])]);
        $check($empty->original->getData()['rows']->total() === 0, 'An empty selection matches no materials.');
        $invalid = $http('GET', '/calculation-import', [...$baseQuery, 'filters' => json_encode(['unknown_field' => ['x']])]);
        $check($invalid->getStatusCode() === 422, 'Unknown filter fields are rejected.');
        $export = $http('GET', '/calculation-import', [...$filterQuery, 'export' => 1]);
        $check($export->getStatusCode() === 200, 'Filtered export succeeds.');
        ob_start();
        $export->sendContent();
        $exportPath = $temp.'/calculation-filter-export.xlsx';
        file_put_contents($exportPath, ob_get_clean());
        $book = IOFactory::load($exportPath);
        $sheet = $book->getActiveSheet();
        $check($sheet->getHighestRow() === 2 && $sheet->getCell('A2')->getValue() === 'FILTER-MAT-12', 'Excel exports precisely the matching material.');
        $check(str_contains($sheet->getCell('F2')->getValue(), 'FILTER-SUP-A')
            && str_contains($sheet->getCell('F2')->getValue(), 'FILTER-SUP-B'), 'Excel retains all grouped suppliers.');
        $book->disconnectWorksheets();
        $monthA = PlanningPeriod::firstOrCreate(['month' => '2045-01-01']);
        $monthB = PlanningPeriod::firstOrCreate(['month' => '2045-02-01']);
        $monthlyQuery = [...$baseQuery, 'period' => $monthA->id];
        $monthPage = $http('GET', '/calculation-import', $monthlyQuery);
        $check($monthPage->getStatusCode() === 200, 'Monthly projection filters render.');
        $monthData = $monthPage->original->getData();
        foreach (['plan', 'forecast', 'stock_end', 'stock_level', 'actual_stock_level'] as $field) {
            $key = '2045-01-01:'.$field;
            $check(collect($monthData['columnOptions'])->contains('field', $key)
                && str_contains($monthPage->getContent(), 'data-column-filter-field="'.$key.'"'), 'Monthly filter is available: '.$field);
        }
        $check(str_contains($monthPage->getContent(), '"realtime":true'), 'Automatic filter application is enabled for Calculation Material.');
        $blankMonthly = $http('GET', '/calculation-import', [...$monthlyQuery, 'filters' => json_encode(['2045-01-01:plan' => ['']])]);
        $check($blankMonthly->getStatusCode() === 200 && $blankMonthly->original->getData()['rows']->total() === 12,
            'Blank monthly values match all pages.');
        $zeroMonthly = $http('GET', '/calculation-import', [...$monthlyQuery, 'filters' => json_encode(['2045-01-01:plan' => ['0']])]);
        $check($zeroMonthly->original->getData()['rows']->total() === 0, 'Missing PO is distinct from zero PO.');
        $hiddenMonth = $http('GET', '/calculation-import', [...$monthlyQuery, 'period' => $monthB->id,
            'filters' => json_encode(['2045-01-01:plan' => ['0']])]);
        $check($hiddenMonth->getStatusCode() === 200 && $hiddenMonth->original->getData()['rows']->total() === 12,
            'Changing the initial month removes filters on hidden months.');
        $combined = [...$monthlyQuery, 'filters' => json_encode(['supplier_raw' => ['FILTER-SUP-B'], '2045-01-01:plan' => ['']])];
        $combinedPage = $http('GET', '/calculation-import', $combined);
        $check($combinedPage->original->getData()['rows']->total() === 1, 'Monthly and metadata filters combine.');
        $monthlyExport = $http('GET', '/calculation-import', [...$combined, 'export' => 1]);
        ob_start();
        $monthlyExport->sendContent();
        file_put_contents($exportPath, ob_get_clean());
        $book = IOFactory::load($exportPath);
        $check($book->getActiveSheet()->getHighestRow() === 2
            && $book->getActiveSheet()->getCell('A2')->getValue() === 'FILTER-MAT-12', 'Monthly filters apply to Excel exports.');
        $book->disconnectWorksheets();
        echo 'Calculation filters: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--material-closing', $argv, true)) {
        require __DIR__.'/checks/material-month-closing.php';
        echo 'Material month closing: '.$checks." checks passed.\n";
        return;
    }
    if (in_array('--a3-receipts', $argv, true)) {
        require __DIR__.'/checks/a3-schedule-receipt-import.php';
        echo 'A3 weekend receipts: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--a3-stock-import', $argv, true)) {
        require __DIR__.'/checks/a3-stock-settings-import.php';
        echo 'A3 stock settings import: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--opening-stock', $argv, true)) {
        require __DIR__.'/checks/calculation-opening-import.php';
        echo 'Opening stock import: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--master-tables', $argv, true)) {
        \App\Models\Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'PCS', 'is_active' => true]);
        $masterTablePreviews = $masterTableChecks();
        echo 'Master tables: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--access-roles', $argv, true)) {
        require __DIR__.'/checks/access-roles.php';
        echo 'Access roles: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--required-inputs', $argv, true)) {
        require __DIR__.'/checks/required-inputs.php';
        echo 'Required BOM / SO inputs: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--bom-references', $argv, true)) {
        require __DIR__.'/checks/bom-references.php';
        echo 'BOM reference masters: '.$checks." checks passed.\n";

        return;
    }
    if (in_array('--bom-categories', $argv, true)) {
        require __DIR__.'/checks/bom-categories.php';
        echo 'BOM categories: '.$checks." checks passed.\n";

        return;
    }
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
    $bom = app(BomManagementService::class)->save(completeBomFixture(['part_no_fg_erp' => 'FG-A', 'part_no_erp' => 'MAT-A', 'source' => 'LOCAL', 'supplier_raw' => 'SUP', 'use' => 2, 'snp' => 4, 'unit' => 'PCS']), $master->revision());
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
    $upsert = $import('upsert', '2026-12', '2027-02', [['A', [10, 0, 44]]]);
    $check($upsert->status === 'preview', 'Upsert accepts complete monthly cells and explicit zero.');
    $imports->commit($upsert);
    $check($qty('A', '2026-12-01') === '10.000000' && $qty('A', '2027-01-01') === '0.000000' && $qty('A', '2027-02-01') === '44.000000', 'Upsert preserves explicit zero and updates all selected values.');
    $check($qty('B', '2027-02-01') === '7.000000' && SalesOrderQuantity::whereNotNull('superseded_at')->count() === 3, 'Upsert preserves other identities and previous versions.');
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
    $manualData = completeSoFixture(['mode' => 'upsert', 'base_month' => '2027-02', 'end_month' => '2027-03', 'revision' => PlanningState::current()->revision,
        'customer_code' => '001', 'customer_name' => 'Customer', 'destination' => 'A', 'model_name' => 'Model', 'model_code' => 'MODEL', 'part_no' => 'PART', 'erp_no' => 'FG-A',
        'quantities' => ['2027-02-01' => 45, '2027-03-01' => 11]]);
    $context = $manual->validate(completeSoFixture($manualData));
    $check(! PlanningPeriod::where('month', '2027-03-01')->exists() && count($context['quantities']) === 2, 'Manual preview validates every selected month without creating periods.');
    $previewPage = $http('POST', '/sales-orders/preview', $manualData);
    $check($previewPage->getStatusCode() === 200 && ! str_contains($previewPage->getContent(), 'Dilewati'), 'Manual preview renders all required monthly quantities: '.$previewPage->getStatusCode().' '.substr($previewPage->getContent(), 0, 500));
    $saved = $manual->save(completeSoFixture($manualData), $master->revision());
    $check($qty('A', '2027-03-01') === '11.000000' && $qty('A', '2027-02-01') === '45.000000', 'Manual save adds a month and retains explicitly supplied existing quantities.');
    $check(array_keys($manual->editData($saved)['quantities']) === ['2026-12-01', '2027-01-01', '2027-02-01', '2027-03-01', '2027-04-01'], 'Manual edit combines the active identity across all batches.');
    $reject(fn () => $manual->save(completeSoFixture($manualData), $master->revision()), 'Manual stale submissions are rejected.');
    $outOfRange = [...$manualData, 'revision' => PlanningState::current()->revision, 'quantities' => ['2028-01-01' => 1]];
    $reject(fn () => $manual->validate(completeSoFixture($outOfRange)), 'Manual quantities outside the selected dates are rejected.');
    $staleBom = $import('upsert', '2027-02', '2027-02', [['A', [80]]]);
    $bom = app(BomManagementService::class)->save(completeBomFixture([...$bom->only(array_values(ExcelHeaderMapper::bomInputFields())), 'bom_id' => $bom->id, 'use' => 2]), $master->revision());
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
    // Column filters must include rows outside the current page.
    DB::beginTransaction();
    try {
        for ($i = 1; $i <= 32; $i++) {
            BomMaster::create(completeBomFixture([
                'part_no_fg_erp' => sprintf('FILTER-%02d', $i),
                'part_no_erp' => sprintf('FILTER-MAT-%02d', $i),
                'part_name' => 'Filter fixture',
                'source' => $i === 32 ? 'IMPORT' : 'LOCAL',
                'supplier_raw' => $i === 31 ? 'OTHER' : 'GLOBAL-SUP',
                'use' => '125', 'price' => $i === 32 ? null : 1250,
                'import_batch_id' => $bom->import_batch_id,
            ]));
        }
        $filteredPage = function (array $filters = [], array $extra = []) use ($http, $check) {
            $response = $http('GET', '/bom', [
                'q' => 'Filter fixture', 'filters' => json_encode($filters), ...$extra,
            ]);
            $check($response->getStatusCode() === 200, 'Global BOM filters render successfully: '.substr($response->getContent(), 0, 200));

            return $response->original->getData();
        };
        $data = $filteredPage();
        $check($data['records']->total() === 32 && $data['records']->count() === 10, 'BOM keeps pagination across all matching records.');
        $check(collect($data['columnOptions'])->every(fn ($column) => $column['options'] === null),
            'BOM page defers column choices until the header is opened.');
        $materialOptions = $http('GET', '/bom', ['q' => 'Filter fixture', 'column_options' => 'part_no_erp'])->getData(true)['options'];
        $check(in_array('FILTER-MAT-32', array_column($materialOptions, 'value'), true), 'Column choices include values from later pages.');
        $data = $filteredPage(['part_no_erp' => ['FILTER-MAT-32']]);
        $check($data['records']->total() === 1 && $data['records']->first()->part_no_erp === 'FILTER-MAT-32', 'A value on a later page is found by the global filter.');
        $data = $filteredPage(['supplier_raw' => ['GLOBAL-SUP']], ['page' => 2]);
        $check($data['records']->total() === 31 && $data['records']->count() === 10 &&
            str_contains($data['records']->nextPageUrl(), 'filters='), 'Filtered pagination retains the filter and total.');
        $data = $filteredPage(['supplier_raw' => ['GLOBAL-SUP'], 'price' => ['']], ['source' => 'IMPORT']);
        $check($data['records']->total() === 1 && $data['records']->first()->part_no_erp === 'FILTER-MAT-32', 'Column filters combine with source and blank values.');
        $data = $filteredPage(['price' => ['1250.000000'], 'use' => ['125']]);
        $check($data['records']->total() === 31, 'Numeric filters preserve decimal prices and integer USE values.');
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
            BomMaster::create(completeBomFixture([
                'part_no_fg_erp' => 'FG-A', 'part_no_erp' => sprintf('REPORT-MAT-%02d', $i),
                'part_name' => 'Report filter fixture', 'source' => $i === 45 ? 'IMPORT' : 'LOCAL',
                'supplier_raw' => 'REPORT-SUP', 'use' => (string) ($i * 2), 'unit' => $i === 44 ? null : 'PCS',
                'price' => '1250.25', 'import_batch_id' => $bom->import_batch_id,
            ]));
        }
        // Another supplier contributes to the same accumulated material.
        BomMaster::create(completeBomFixture([
            'part_no_fg_erp' => 'FG-A', 'part_no_erp' => 'REPORT-MAT-45', 'source' => 'IMPORT',
            'supplier_raw' => 'REPORT-SUP-2', 'use' => '1', 'unit' => 'PCS',
            'import_batch_id' => $bom->import_batch_id,
        ]));
        $reportPage = function ($uri, array $filters = [], array $extra = []) use ($http, $check) {
            $response = $http('GET', $uri, ['q' => 'REPORT-MAT-', 'filters' => json_encode($filters), ...$extra]);
            $check($response->getStatusCode() === 200, 'Global report filter renders: '.$uri.' '.substr($response->getContent(), 0, 200));

            return $response->original->getData();
        };
        foreach (['/bom-conversion' => 46, '/material-accumulation' => 45] as $uri => $total) {
            $data = $reportPage($uri);
            $check($data['rows']->total() === $total && $data['rows']->perPage() === 10 && $data['rows']->count() === 10,
                'Report defaults to 10 rows per page: '.$uri);
            foreach ([10, 25, 50, 100] as $pageSize) {
                $sized = $reportPage($uri, [], ['per_page' => $pageSize]);
                $check($sized['rows']->total() === $total && $sized['rows']->perPage() === $pageSize &&
                    $sized['rows']->count() === min($pageSize, $total),
                    'Report respects selected page size '.$pageSize.': '.$uri);
            }
            $choices = $uri === '/bom-conversion'
                ? $http('GET', $uri, ['q' => 'REPORT-MAT-', 'column_options' => 'part_no_erp'])->getData(true)['options']
                : collect($data['columnOptions'])->firstWhere('field', 'part_no_erp')['options'];
            $check(in_array('REPORT-MAT-45', array_column($choices, 'value'), true), 'Filter choices include materials beyond the current page: '.$uri);
            $data = $reportPage($uri, ['part_no_erp' => ['REPORT-MAT-45']]);
            $check($data['rows']->total() === ($uri === '/bom-conversion' ? 2 : 1), 'Global material filter reaches materials beyond the current page: '.$uri);
            $data = $reportPage($uri, ['source' => ['LOCAL']], ['page' => 2]);
            $check($data['rows']->total() === 44 && $data['rows']->count() === 10 &&
                str_contains($data['rows']->nextPageUrl(), 'filters='), 'Report pagination retains column filters: '.$uri);
            $data = $reportPage($uri, ['unit' => ['']], ['source' => 'LOCAL', 'period' => $dec->id]);
            $check($data['rows']->total() === 1, 'Blank filter combines with source and forecast period: '.$uri);
            $data = $reportPage($uri, ['part_no_erp' => []]);
            $check($data['rows']->total() === 0 && $data['summary'][$uri === '/bom-conversion' ? 'materials' : 'groups'] === 0,
                'Empty selection also clears report summary: '.$uri);
            $emptyPage = $http('GET', $uri, ['q' => 'REPORT-MAT-', 'filters' => '{"part_no_erp":[]}']);
            $check(str_contains($emptyPage->getContent(), 'data-column-server'), 'Zero results retain reset controls: '.$uri);

            $monthField = 'month_'.$dec->id;
            $data = $reportPage($uri, [$monthField => ['1,320']], ['period' => $dec->id]);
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
        $data = $reportPage('/material-accumulation', ['month_'.$dec->id => ['1,365']], ['period' => $dec->id]);
        $check($data['rows']->total() === 1 && $data['rows']->first()['part_no_erp'] === 'REPORT-MAT-45' &&
            $data['rows']->first()['months'][$dec->id] === '1365.000000' && $data['summary']['bom_rows'] === 2,
            'Accumulation filters the complete sum from both suppliers without changing precision.');
        $monthChoices = $http('GET', '/bom-conversion', [
            'q' => 'REPORT-MAT-', 'column_options' => 'month_'.$dec->id,
        ]);
        $check($monthChoices->getStatusCode() === 200 &&
            in_array('1,320', array_column($monthChoices->getData(true)['options'], 'value'), true),
            'Lazy monthly choices still include forecast values from later pages.');
        $priceChoices = $http('GET', '/bom-conversion', ['q' => 'REPORT-MAT-', 'column_options' => 'price'])->getData(true)['options'];
        $check(in_array('Rp 1,250.25', array_column($priceChoices, 'value'), true),
            'Lazy numeric choices retain the displayed Rupiah format.');
        foreach (['/bom', '/bom-conversion'] as $uri) {
            $check($http('GET', $uri, ['column_options' => 'id'])->getStatusCode() === 422,
                'Lazy filter requests reject unsupported columns: '.$uri);
        }
        $data = $reportPage('/bom-conversion', ['price' => ['Rp 1,250.25']]);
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
            $sheet = $book->getActiveSheet();
            $headers = $sheet->rangeToArray('A1:'.$sheet->getHighestColumn().'1')[0];
            $quantityColumn = array_search($dec->month->format('M-y'), $headers, true);
            $check($sheet->getCell('A2')->getValue() === '001' && $quantityColumn !== false &&
                $sheet->getCell([$quantityColumn + 1, 2])->getDataType() === 'n' &&
                $sheet->getStyle([$quantityColumn + 1, 2])->getNumberFormat()->getFormatCode() === '#,##0',
                'SO export preserves identifier text and numeric quantities.');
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
            $seed = fn ($code, $part, $size = null, $extra = []) => BomMaster::create(completeBomFixture([
                'part_no_fg_erp' => 'SIZE-FG-'.$code, 'part_no_erp' => 'SIZE-MAT-'.$code,
                'source' => 'LOCAL', 'supplier_raw' => 'SIZE-SUP', 'use' => '1',
                'part_no_old' => $part, 'ukuran_material' => $size, 'import_batch_id' => $batch->id,
                'is_current' => true, 'is_active' => true, ...$extra,
            ]));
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
            $check($manual->every(fn ($item) => $current($item)->ukuran_material === 4800) &&
                AuditLog::where('action', 'bom.material_size_autofill')->count() === $autofillAuditCount + 8,
                'Autofill updates each matching active row in place and audits every changed peer.');
            $override = $current($manual[1]);
            $manager->save(completeBomFixture($fields($override, ['bom_id' => $override->id, 'ukuran_material' => 4600])), $master->revision());
            $check($current($override)->ukuran_material === 4600 && $current($manual[2])->ukuran_material === 4800 &&
                $exception->fresh()->ukuran_material === 4700,
                'An automatically filled row remains independently editable.');

            $blankPartA = $seed('BLANK-PART-A', null);
            $reject(fn () => $manager->save($fields($blankPartA, ['bom_id' => $blankPartA->id, 'ukuran_material' => 123]), $master->revision()),
                'A legacy BOM must fill PART NO OLD before a manual revision can be saved.');
            $donor = $seed('LOOKUP-DONOR', 'LOOKUP X 5500', 5500);
            $lookup = $manager->validate($fields($donor, ['part_no_fg_erp' => 'NEW-LOOKUP-FG',
                'part_no_erp' => 'NEW-LOOKUP-MAT', 'ukuran_material' => null]));
            $check($lookup['fields']['ukuran_material'] === 5500,
                'Optional material size preserves the existing lookup from a matching PART NO OLD.');

            $outside = $seed('OUTSIDE-IMPORT', 'IMPORT X 4800');
            $template = $fields($outside, ['ukuran_material' => 4800]);
            $importRows = array_map(fn ($n) => [
                ...$template, 'part_no_fg_erp' => 'IMPORT-FG-'.$n, 'part_no_erp' => 'IMPORT-MAT-'.$n,
                'ukuran_material' => 4800,
            ], range(1, 10));
            $importBatch = $imports->preview('BOM', [], $file($importRows));
            $check($importBatch->status === 'preview' && count($importBatch->summary['material_size_updates']) === 1,
                'Complete import rows can still fill a matching legacy master size.');
            $imports->commit($importBatch);
            $check(BomMaster::currentMaster()->where('part_no_old', 'IMPORT X 4800')->where('ukuran_material', 4800)->count() === 11
                && $outside->fresh()->is_current && $outside->fresh()->ukuran_material === 4800,
                'Size propagation updates the matching active legacy row in place while committing new rows.');
            $importException = BomMaster::currentMaster()->where('part_no_erp', 'IMPORT-MAT-1')->firstOrFail();
            $manager->save($fields($importException, ['bom_id' => $importException->id, 'ukuran_material' => 4700]), $master->revision());
            $reimport = $imports->preview('BOM', [], $file([[...$importRows[0], 'ukuran_material' => null]]));
            $check($reimport->status === 'preview'
                && $reimport->rows()->firstOrFail()->normalized_values['ukuran_material'] === null,
                'An optional imported size stays NULL when matching PART NO OLD sizes conflict.');
            $imports->commit($reimport);
            $check($importException->fresh()->ukuran_material === 4700, 'Optional size imports preserve an existing per-row exception.');
            $invalidBatch = $imports->preview('BOM', [], $file([
                [...$template, 'part_no_erp' => 'INVALID-A', 'use' => '-1'],
                [...$template, 'part_no_erp' => 'INVALID-B', 'ukuran_material' => 0],
            ]));
            $check($invalidBatch->status === 'invalid' && $invalidBatch->failed_rows === 2,
                'Negative USE and a zero material size are both rejected.');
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
                    'Propagation failure rolls back workbook rows, related updates and batch status together.');
            } finally {
                $app->instance(AuditLogService::class, $audit);
            }
            $useValidator = app(\App\Services\ImportValidationService::class);
            foreach (['', '   ', '0.5', '1,25', -1] as $invalidUse) {
                $useErrors = [];
                $check($useValidator->bomUse($invalidUse, 'USE', $useErrors) === null && $useErrors,
                    'USE rejects missing, fractional, and negative inputs.');
            }
            $useErrors = [];
            $check($useValidator->bomUse('0', 'USE', $useErrors) === '0' && ! $useErrors,
                'Explicit zero USE remains valid as an integer string.');
            $variantBase = completeBomFixture([
                ...$template, 'part_no_fg_erp' => 'VARIANT-ERP-FG', 'part_no_erp' => 'VARIANT-MATERIAL',
                'part_no_fg' => '16302-78060', 'part_no_old' => 'VARIANT X 4800',
                'ukuran_material' => 4800, 'rasio_ng' => '1.05', 'unit' => 'PCS', 'use' => 0,
            ]);
            $variantRows = [
                $variantBase,
                [...$variantBase, 'part_no_fg' => '16302-E0050', 'use' => 5088],
                [...$variantBase, 'part_no_fg' => '16302-E0050', 'use' => 2256],
                [...$variantBase, 'part_no_fg' => '16302-E0050', 'use' => 2429],
                [...$variantBase, 'part_no_fg' => '16302-E0440', 'use' => 2256],
            ];
            $variantBatch = $imports->preview('BOM', [], $file($variantRows));
            $check($variantBatch->status === 'preview' && $variantBatch->valid_rows === 5 &&
                $variantBatch->rows()->orderBy('line_number')->first()->normalized_values['use'] === '0',
                'Different PART NO FG or explicit USE values form valid BOM variants, including zero.');
            $variantPage = $http('GET', '/imports/bom/'.$variantBatch->id);
            $check($variantPage->getStatusCode() === 200 && ! str_contains($variantPage->getContent(), 'USE kosong dianggap 0'),
                'Import preview does not suggest that an empty USE is accepted.');
            $imports->commit($variantBatch);
            $variants = BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')->get();
            $check($variants->count() === 5 && $variants->where('use', '2256')->count() === 2 &&
                $variants->where('use', '0')->count() === 1,
                'Commit retains every active variant, including identical USE with different PART NO FG.');
            $revisionBeforeRepeat = $master->revision();
            $repeatedBatch = $imports->preview('BOM', [], $file($variantRows));
            $check($repeatedBatch->summary['bom_grouping']['unchanged_rows'] === 5 &&
                $repeatedBatch->summary['bom_grouping']['commit_rows'] === 0,
                'Preview identifies every unchanged active BOM and marks it to be skipped.');
            $imports->commit($repeatedBatch);
            $check(BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')->count() === 5 &&
                $variants->every(fn ($item) => $item->fresh()->is_current) &&
                $master->revision() === $revisionBeforeRepeat &&
                $repeatedBatch->fresh()->status === 'committed' &&
                $repeatedBatch->bomMasters()->count() === 0,
                'Identical reimport is archived without changing BOM rows or advancing master revision.');
            $duplicateVariants = $imports->preview('BOM', [], $file([
                $variantRows[2], [...$variantRows[2], 'use' => '2256,0000'],
            ]));
            $check($duplicateVariants->status === 'preview' && $duplicateVariants->valid_rows === 2 &&
                $duplicateVariants->summary['bom_grouping']['effective_rows'] === 1 &&
                $duplicateVariants->summary['bom_grouping']['duplicate_rows'] === 1 &&
                $duplicateVariants->rows()->orderBy('line_number')->get()[1]->warnings,
                'Identical normalized BOM rows with numerically equal USE remain valid and are merged.');
            $imports->commit($duplicateVariants);
            $check($duplicateVariants->bomMasters()->count() === 0 &&
                $duplicateVariants->rows()->where('status', 'committed')->count() === 2 &&
                $variants->every(fn ($item) => $item->fresh()->is_current),
                'Identical master data is skipped while both duplicate source rows remain archived as committed.');
            $zeroDuplicate = $imports->preview('BOM', [], $file([
                $variantBase, [...$variantBase, 'use' => 0],
            ]));
            $check($zeroDuplicate->status === 'preview' && $zeroDuplicate->summary['bom_grouping']['effective_rows'] === 1,
                'Repeated explicit zero USE values represent the same BOM and merge without adding usage.');
            $reject(fn () => $manager->validate(completeBomFixture($variantRows[2])),
                'Manual validation rejects an existing full BOM identity.');
            $reject(fn () => $master->values([...$variantBase, 'use' => '  ']),
                'Whitespace-only USE is rejected.');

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
            $check($manualZero->getStatusCode() === 422,
                'Manual HTTP input rejects an empty USE instead of silently converting it to zero.');
            $createPage = $http('GET', '/bom/create');
            $dom = new DOMDocument;
            @$dom->loadHTML($createPage->getContent());
            $xpath = new DOMXPath($dom);
            $check($xpath->query('//input[@name="use" and @required]')->length === 1,
                'The browser requires a USE value.');
            $manualVariant = BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')
                ->where('part_no_fg', '16302-78060')->firstOrFail();
            $manualVariantId = $manualVariant->id;
            $manualVariantUse = $manualVariant->use;
            $manualRevisionAudits = AuditLog::where('action', 'bom.revise')->count();
            $unchangedVariants = BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')
                ->whereKeyNot($manualVariant->id)->pluck('id')->all();
            $manager->save(completeBomFixture([...$variantBase, 'bom_id' => $manualVariant->id, 'use' => '10']), $master->revision());
            $check($manualVariant->fresh()->is_current && $manualVariant->fresh()->use === '10' &&
                $manualVariant->fresh()->id === $manualVariantId &&
                BomMaster::currentMaster()->whereKey($unchangedVariants)->count() === 4 &&
                BomMaster::currentMaster()->where('part_no_erp', 'VARIANT-MATERIAL')->count() === 5 &&
                AuditLog::where('action', 'bom.revise')->count() === $manualRevisionAudits + 1 &&
                AuditLog::where('action', 'bom.revise')->latest('id')->first()->before['use'] === $manualVariantUse &&
                AuditLog::where('action', 'bom.revise')->latest('id')->first()->after['use'] === '10',
                'Editing a targeted variant updates its existing row while all other variants remain active.');

            $modelBase = completeBomFixture([
                ...$variantBase, 'part_no_fg_erp' => 'MODEL-IDENTITY-FG', 'part_no_erp' => 'MODEL-IDENTITY-MAT',
                'part_no_old' => 'FIXTURE-OLD', 'ukuran_material' => 1, 'rasio_ng' => 1, 'use' => 1,
                'model_code' => 'MODEL-A', 'model_name' => 'Model A',
            ]);
            $modelRows = [
                $modelBase,
                [...$modelBase, 'model_code' => 'MODEL-B'],
                [...$modelBase, 'model_name' => 'Model B'],
                [...$modelBase, 'model_code' => 'MODEL-D', 'model_name' => 'Model D'],
            ];
            $modelBatch = $imports->preview('BOM', [], $file($modelRows));
            $check($modelBatch->status === 'preview' && $modelBatch->valid_rows === 4,
                'MODEL CODE and MODEL NAME each independently distinguish an otherwise identical BOM row; all model fields are filled.');
            $imports->commit($modelBatch);
            $modelVariants = BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')->get();
            $check($modelVariants->count() === 4,
                'Committing model variants preserves every active row instead of replacing a different model.');
            $modelRepeat = $imports->preview('BOM', [], $file($modelRows));
            $check($modelRepeat->rows()->get()->every(fn ($row) => $row->differences['before'] !== null),
                'Reimport preview finds the previous values for each matching model variant.');
            $modelRevisionBeforeRepeat = $master->revision();
            $imports->commit($modelRepeat);
            $check(BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')->count() === 4 &&
                $modelVariants->every(fn ($item) => $item->fresh()->is_current) &&
                $master->revision() === $modelRevisionBeforeRepeat &&
                $modelRepeat->bomMasters()->count() === 0,
                'Identical model variants remain unchanged and do not create new rows on reimport.');
            $modelTarget = BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')
                ->where('model_code', 'MODEL-A')->where('model_name', 'Model A')->firstOrFail();
            $modelPeerIds = BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')
                ->whereKeyNot($modelTarget->id)->pluck('id')->all();
            $modelUpdate = $imports->preview('BOM', [], $file([[...$modelBase, 'price' => 25]]));
            $modelCountBeforeUpdate = BomMaster::where('part_no_erp', 'MODEL-IDENTITY-MAT')->count();
            $imports->commit($modelUpdate);
            $modelPriceVariant = BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')
                ->where('model_code', 'MODEL-A')->where('model_name', 'Model A')->where('price', '25.000000')->firstOrFail();
            $check($modelTarget->fresh()->is_current && $modelTarget->fresh()->price !== '25.000000' &&
                $modelPriceVariant->id !== $modelTarget->id &&
                BomMaster::currentMaster()->whereKey($modelPeerIds)->count() === 3 &&
                BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')->count() === 5 &&
                BomMaster::where('part_no_erp', 'MODEL-IDENTITY-MAT')->count() === $modelCountBeforeUpdate + 1 &&
                $modelUpdate->bomMasters()->whereKey($modelPriceVariant->id)->exists(),
                'Importing a changed price creates a distinct active BOM row and preserves the previous row.');
            $duplicateModels = $imports->preview('BOM', [], $file([
                $modelBase, [...$modelBase, 'use' => '1,0000'],
            ]));
            $check($duplicateModels->status === 'preview' &&
                $duplicateModels->summary['bom_grouping']['effective_rows'] === 1 &&
                $duplicateModels->summary['bom_grouping']['duplicate_rows'] === 1,
                'Identical model identities with equal normalized input data are merged as valid rows.');
            $blankModels = $imports->preview('BOM', [], $file([
                $modelRows[3], [...$modelRows[3], 'model_code' => '', 'model_name' => '  '],
            ]));
            $check($blankModels->status === 'invalid' && $blankModels->failed_rows === 1,
                'Empty and whitespace-only model cells are rejected.');
            $reject(fn () => $manager->validate(completeBomFixture($modelBase)),
                'Manual validation also rejects an existing identity including both model fields.');
            $check($manager->validate(completeBomFixture([...$modelBase, 'model_code' => 'MODEL-C']))['fields']['model_code'] === 'MODEL-C' &&
                $manager->validate(completeBomFixture([...$modelBase, 'model_name' => 'Model C']))['fields']['model_name'] === 'Model C',
                'Manual validation accepts a new MODEL CODE or MODEL NAME independently.');
            $modelOrder = SalesOrderRow::create([
                'import_batch_id' => $variantSoBatch->id, 'source_line' => 3, 'customer_code' => 'MODEL-IDENTITY',
                'customer_name' => 'Model identity check', 'erp_no' => 'MODEL-IDENTITY-FG', 'raw_values' => [],
            ]);
            SalesOrderQuantity::create([
                'sales_order_row_id' => $modelOrder->id, 'planning_period_id' => $variantPeriod->id, 'quantity' => 100,
            ]);
            $modelConverted = $conversion->convert(
                $conversion->items($planning, [$variantPeriod->id], null, 'MODEL-IDENTITY-FG')->get(),
                $planning, [$variantPeriod->id],
            );
            $check($modelConverted->count() === 5 &&
                $modelConverted->every(fn ($row) => $row['months'][$variantPeriod->id]['requirement'] === '100.000000'),
                'BOM Conversion calculates every full-row identity separately.');
            $modelAccumulated = app(MaterialAccumulationService::class)->rows(
                $planning, [$variantPeriod->id], null, 'MODEL-IDENTITY-MAT',
            );
            $check($modelAccumulated->count() === 1 && $modelAccumulated->first()['bom_rows'] === 5 &&
                $modelAccumulated->first()['months'][$variantPeriod->id] === '500.000000',
                'Material accumulation includes every active full-row identity exactly once.');

            $dedupeFile = $file([
                $modelRows[0], [...$modelRows[0], 'use' => '1,0000'], $modelRows[1],
                $modelRows[2], $modelRows[0], $modelRows[3], $modelRows[1],
            ]);
            $dedupeHash = hash_file('sha256', $dedupeFile);
            $dedupeBatch = $imports->preview('BOM', [], $dedupeFile);
            $check($dedupeBatch->status === 'preview' && $dedupeBatch->valid_rows === 7 &&
                $dedupeBatch->failed_rows === 0 && $dedupeBatch->summary['bom_grouping']['effective_rows'] === 4 &&
                $dedupeBatch->summary['bom_grouping']['duplicate_rows'] === 3,
                'Repeated and non-adjacent identical rows are valid, while both model fields preserve distinct identities.');
            $check($dedupeBatch->summary['bom_grouping']['groups'] === [
                ['first_line' => 2, 'duplicate_lines' => [3, 6]],
                ['first_line' => 4, 'duplicate_lines' => [8]],
            ], 'Grouping retains the first source line and identifies every duplicate source line.');
            $dedupePage = $http('GET', '/imports/bom/'.$dedupeBatch->id);
            $check($dedupePage->getStatusCode() === 200 &&
                str_contains($dedupePage->getContent(), '7 baris sumber valid menghasilkan 4 baris master BOM') &&
                str_contains($dedupePage->getContent(), '3 baris duplikat identik') &&
                str_contains($dedupePage->getContent(), '0 baris BOM akan ditambahkan; 4 baris yang sama persis akan dilewati'),
                'Preview and confirmation report the unique BOM count and explain duplicate consolidation.');
            $imports->commit($dedupeBatch);
            $check($dedupeBatch->bomMasters()->count() === 0 &&
                $dedupeBatch->rows()->where('status', 'committed')->count() === 7 &&
                BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')->count() === 5 &&
                $modelVariants->every(fn ($item) => $item->fresh()->is_current),
                'A duplicate-heavy import skips exact rows while archiving every source row.');
            $check(hash_file('sha256', $dedupeFile) === $dedupeHash &&
                hash('sha256', Storage::disk('local')->get($dedupeBatch->stored_path)) === $dedupeHash,
                'Consolidating duplicate rows leaves the source workbook and stored original unchanged.');
            $dedupeConverted = $conversion->convert(
                $conversion->items($planning, [$variantPeriod->id], null, 'MODEL-IDENTITY-FG')->get(),
                $planning, [$variantPeriod->id],
            );
            $dedupeAccumulated = app(MaterialAccumulationService::class)->rows(
                $planning, [$variantPeriod->id], null, 'MODEL-IDENTITY-MAT',
            );
            $check($dedupeConverted->count() === 5 &&
                $dedupeConverted->every(fn ($row) => $row['months'][$variantPeriod->id]['requirement'] === '100.000000') &&
                $dedupeAccumulated->first()['months'][$variantPeriod->id] === '500.000000',
                'Duplicate consolidation never sums USE or multiplies conversion and material accumulation.');
            $dedupeReprocess = $imports->reprocess($dedupeBatch);
            $check($dedupeReprocess->status === 'preview' &&
                $dedupeReprocess->summary['bom_grouping']['effective_rows'] === 4 &&
                $dedupeReprocess->summary['bom_grouping']['duplicate_rows'] === 3,
                'Reprocess applies the same consolidation to the original stored workbook.');
            $imports->commit($dedupeReprocess);
            $check($dedupeReprocess->bomMasters()->count() === 0 &&
                BomMaster::currentMaster()->where('part_no_erp', 'MODEL-IDENTITY-MAT')->count() === 5,
                'Reprocessing an unchanged consolidated workbook skips all four existing rows.');
            $fullRowBase = completeBomFixture([
                ...$template, 'part_no_fg_erp' => 'ALL-FIELDS-FG', 'part_no_erp' => 'ALL-FIELDS-MAT',
                'part_no_fg' => 'ALL-FIELDS-PART',
            ]);
            $fieldVariants = [
                ['div' => 'OTHER DIV'], ['customer' => 'OTHER CUSTOMER'],
                ['status' => 'OTHER STATUS'], ['category' => 'OTHER CATEGORY'],
                ['part_name' => 'OTHER PART NAME'], ['specification' => 'OTHER SPECIFICATION'],
                ['ukuran_material' => 2], ['price' => 99], ['part_no_old' => 'OTHER OLD PART'],
                ['snp' => '2'], ['rasio_ng' => '1.5'], ['unit' => 'KG'],
            ];
            $fullRowRows = [
                $fullRowBase,
                ...array_map(fn ($changes) => [...$fullRowBase, ...$changes], $fieldVariants),
                $fullRowBase,
            ];
            $fullRowBatch = $imports->preview('BOM', [], $file($fullRowRows));
            $check($fullRowBatch->status === 'preview' && $fullRowBatch->valid_rows === 14 &&
                $fullRowBatch->summary['bom_grouping']['effective_rows'] === 13 &&
                $fullRowBatch->summary['bom_grouping']['duplicate_rows'] === 1,
                'Any changed non-key input field creates a distinct full-row import identity.');
            $imports->commit($fullRowBatch);
            $check($fullRowBatch->bomMasters()->count() === 13 &&
                BomMaster::currentMaster()->where('part_no_fg_erp', 'ALL-FIELDS-FG')->count() === 13,
                'Different complete BOM rows remain active independently while exact duplicates merge.');
            $newPriceBatch = $imports->preview('BOM', [], $file([[...$fullRowBase, 'price' => 123]]));
            $imports->commit($newPriceBatch);
            $check(BomMaster::currentMaster()->where('part_no_fg_erp', 'ALL-FIELDS-FG')->count() === 14 &&
                BomMaster::currentMaster()->where('part_no_fg_erp', 'ALL-FIELDS-FG')->where('price', 0)->exists() &&
                BomMaster::currentMaster()->where('part_no_fg_erp', 'ALL-FIELDS-FG')->where('price', '123.000000')->exists(),
                'A price-only import adds a distinct active row and leaves the previous row active.');
            $invalidDuplicates = $imports->preview('BOM', [], $file([
                [...$modelBase, 'use' => -1], [...$modelBase, 'use' => -1],
            ]));
            $check($invalidDuplicates->status === 'invalid' && $invalidDuplicates->failed_rows === 2 &&
                $invalidDuplicates->summary['bom_grouping']['duplicate_rows'] === 0,
                'Repeated invalid input remains invalid and cannot be hidden by duplicate consolidation.');

            $manager->save(completeBomFixture($fields($donor, ['bom_id' => $donor->id, 'price' => '1'])), $master->revision());
            $reject(fn () => $imports->commit($rollbackBatch), 'A BOM change invalidates an earlier size propagation preview.');
            $check($rollbackPeer->fresh()->ukuran_material === null, 'A stale preview cannot modify related rows.');

            $deactivatedBom = $manager->save(completeBomFixture([
                ...$template, 'part_no_fg_erp' => 'REMOVAL-FG', 'part_no_erp' => 'REMOVAL-MAT',
            ]), $master->revision());
            $rowsBeforeDeactivate = BomMaster::count();
            $deactivateAudits = AuditLog::where('action', 'bom.deactivate')->count();
            $manager->deactivate($deactivatedBom, $master->revision());
            $check($deactivatedBom->fresh()->is_current && ! $deactivatedBom->fresh()->is_active &&
                BomMaster::count() === $rowsBeforeDeactivate &&
                AuditLog::where('action', 'bom.deactivate')->count() === $deactivateAudits + 1,
                'Deactivation retains the BOM row and records its audit without creating another version.');

            $deletedBom = $manager->save(completeBomFixture([
                ...$template, 'part_no_fg_erp' => 'DELETED-FG', 'part_no_erp' => 'DELETED-MAT',
            ]), $master->revision());
            $deletedSnapshot = $deletedBom->toArray();
            $deleteAudits = AuditLog::where('action', 'bom.delete')->count();
            $manager->delete($deletedBom, $master->revision());
            $deleteAudit = AuditLog::where('action', 'bom.delete')->latest('id')->first();
            $check(! BomMaster::find($deletedBom->id) &&
                AuditLog::where('action', 'bom.delete')->count() === $deleteAudits + 1 &&
                $deleteAudit->before['part_no_erp'] === $deletedSnapshot['part_no_erp'] &&
                $deleteAudit->audit_after === null,
                'Deletion removes the BOM row while preserving its prior data in the audit snapshot.');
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

    // SO grouping is tested against persisted quantities and downstream reports in private SQLite.
    (function () use ($app, $check, $reject, $workbook, $user, $temp) {
        $previousRequest = app('request');
        $previousUser = auth()->guard('web')->user();
        $originalAudit = app(AuditLogService::class);
        DB::beginTransaction();
        try {
            auth()->guard('web')->setUser($user->fresh());
            $master = app(BomMasterService::class);
            $manager = app(BomManagementService::class);
            foreach ([['IMPORT', 2], ['IMPORT', 3], ['IMPORT', 0], ['LOCAL', 4]] as [$source, $use]) {
                $manager->save(completeBomFixture([
                    'part_no_fg_erp' => 'SO-GROUP-FG', 'part_no_fg' => 'SO-GROUP-PART',
                    'part_no_erp' => 'SO-GROUP-MATERIAL', 'source' => $source,
                    'supplier_raw' => 'SO-GROUP-SUP', 'use' => $use, 'unit' => 'PCS',
                    'ukuran_material' => 1, 'rasio_ng' => 1,
                ]), $master->revision());
            }
            $imports = app(ImportService::class);
            $row = fn ($destination, $quantities) => [
                'SO-GROUP-CUSTOMER', 'SO Group check', $destination, 'Group model', 'GROUP',
                'SO-GROUP-PART', 'SO-GROUP-FG', ...$quantities,
            ];
            $makeFile = fn ($rows, $monthHeaders = ['Jan-45', 'Feb-45', 'Mar-45']) => $workbook([...array_keys(ExcelHeaderMapper::SO), ...$monthHeaders], $rows);
            $data = ['mode' => 'upsert', 'base_month' => '2045-01', 'end_month' => '2045-03'];
            $path = $makeFile([
                $row('A', [4, 0, 8]), $row('A', [4, 0, 8]),
                $row('A', [6, 1, 2]), $row('A', [6, 1, 2]),
                $row('B', [3, 2, 1]), $row('B', [4, 0, 8]),
            ]);
            $beforePeriodCount = PlanningPeriod::count();
            $preview = $imports->preview('SO', $data, $path);
            $grouping = $preview->summary['so_grouping'];
            $check($preview->status === 'preview' && $preview->valid_rows === 6 && $preview->failed_rows === 0 &&
                $grouping['effective_rows'] === 2 && $grouping['merged_rows'] === 2 && $grouping['duplicate_rows'] === 2,
                'SO preview accepts six source rows as two identities with two additions and two repeated quantity vectors.');
            $check(PlanningPeriod::count() === $beforePeriodCount &&
                $preview->rows()->orderBy('line_number')->first()->normalized_values['months']['2045-01-01']['quantity'] === '4.000000',
                'Grouping preview preserves original normalized source values and never creates periods.');
            $check($preview->summary['totals']['2045-01-01']['after'] === '17.000000' &&
                $preview->summary['totals']['2045-02-01']['after'] === '3.000000' &&
                $preview->summary['totals']['2045-03-01']['after'] === '19.000000',
                'Preview totals use only distinct vectors while keeping different SO identities separate.');
            $httpKernel = $app->make(HttpKernel::class);
            $cookies = [];
            $http = function ($method, $url, $payload = []) use ($httpKernel, &$cookies) {
                $response = $httpKernel->handle(Request::create(
                    $url, $method, $payload, $cookies, [], ['HTTP_ACCEPT' => 'application/json'],
                ));
                foreach ($response->headers->getCookies() as $cookie) {
                    $cookies[$cookie->getName()] = $cookie->getValue();
                }

                return $response;
            };
            $page = $http('GET', '/imports/so/'.$preview->id);
            $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'data-so-grouping') &&
                str_contains($page->getContent(), '6 baris sumber menghasilkan 2 identitas SO valid'),
                'Preview discloses effective SO counts and the complete grouped monthly results.');
            $imports->commit($preview);
            $periods = PlanningPeriod::whereBetween('month', ['2045-01-01', '2045-03-01'])->orderBy('month')->get();
            $jan = $periods->first();
            $feb = $periods[1];
            $quantity = fn ($destination, $month) => SalesOrderQuantity::current()
                ->whereHas('row', fn ($query) => $query->where('erp_no', 'SO-GROUP-FG')->where('destination', $destination))
                ->whereHas('period', fn ($query) => $query->whereDate('month', $month))->sum('quantity');
            $check(SalesOrderRow::where('import_batch_id', $preview->id)->count() === 2 &&
                $quantity('A', '2045-01-01') == 10 && $quantity('B', '2045-01-01') == 7 &&
                $preview->rows()->where('status', 'committed')->count() === 6,
                'Commit writes one aggregated SO per identity while retaining every committed source row.');
            $orders = app(SalesOrderDataService::class);
            $planning = PlanningState::current();
            $presented = $orders->present($orders->items($planning, $periods->pluck('id')->all(), 'SO-GROUP-FG')->get(),
                $planning, $periods->pluck('id')->all());
            $check($presented->count() === 2 && $presented->sum(fn ($item) => (float) $item['months'][$jan->id]) === 17.0,
                'Data SO presents exactly the grouped quantities stored by commit.');
            $conversion = app(BomConversionService::class);
            $converted = $conversion->convert($conversion->items($planning, [$jan->id], 'IMPORT', 'SO-GROUP-FG')->get(),
                $planning, [$jan->id]);
            $requirements = $converted->map(fn ($item) => $item['months'][$jan->id]['requirement'])->all();
            sort($requirements);
            $check($converted->count() === 3 && $requirements === ['0.000000', '34.000000', '51.000000'],
                'BOM Conversion applies the grouped FG quantity to each independent USE including zero.');
            $accumulated = app(MaterialAccumulationService::class)->rows($planning, [$jan->id], null, 'SO-GROUP-MATERIAL');
            $check($accumulated->count() === 2 &&
                $accumulated->firstWhere('source', 'IMPORT')['months'][$jan->id] === '85.000000' &&
                $accumulated->firstWhere('source', 'LOCAL')['months'][$jan->id] === '68.000000',
                'Accumulation sums conversion results once and preserves separate SOURCE groups.');

            $export = $http('GET', '/sales-orders', ['period' => $jan->id, 'q' => 'SO-GROUP-FG', 'export' => 1]);
            $check($export->getStatusCode() === 200, 'Data SO export accepts a grouped import.');
            ob_start();
            $export->sendContent();
            $exportPath = $temp.'/grouped-so-export.xlsx';
            file_put_contents($exportPath, ob_get_clean());
            $exportBook = IOFactory::load($exportPath);
            $exportSheet = $exportBook->getSheet(0);
            $exportHeaders = $exportSheet->rangeToArray('A1:'.$exportSheet->getHighestColumn().'1')[0];
            $quantityColumn = array_search($jan->month->format('M-y'), $exportHeaders, true);
            $check($exportSheet->getHighestDataRow() === 3 && $quantityColumn !== false &&
                (float) $exportSheet->getCell([$quantityColumn + 1, 2])->getValue() === 10.0 &&
                (float) $exportSheet->getCell([$quantityColumn + 1, 3])->getValue() === 7.0,
                'Data SO export has two effective identities and the same quantities as Data SO and conversion.');
            $exportBook->disconnectWorksheets();
            $sourceExport = $http('GET', route('imports.so.export', $preview));
            ob_start();
            $sourceExport->sendContent();
            $sourcePath = $temp.'/grouped-so-source-export.xlsx';
            file_put_contents($sourcePath, ob_get_clean());
            $sourceBook = IOFactory::load($sourcePath);
            $sourceSheet = $sourceBook->getSheet(0);
            $check($sourceSheet->getHighestDataRow() === 7 &&
                (float) $sourceSheet->getCell('H2')->getValue() === 4.0 &&
                (float) $sourceSheet->getCell('H3')->getValue() === 4.0,
                'Source export retains all six original rows including the repeated quantities.');
            $sourceBook->disconnectWorksheets();

            $patchPath = $makeFile([
                $row('A', [0]), $row('A', [0]), $row('A', [5]),
            ], ['Feb-45']);
            $patch = $imports->preview('SO', [...$data, 'base_month' => '2045-02', 'end_month' => '2045-02'], $patchPath);
            $check($patch->summary['totals']['2045-02-01']['before'] === '3.000000' &&
                $patch->summary['totals']['2045-02-01']['after'] === '7.000000',
                'Grouped upsert subtracts the prior identity quantity once within the selected month.');
            $imports->commit($patch);
            $check($quantity('A', '2045-01-01') == 10 && $quantity('A', '2045-02-01') == 5 &&
                $quantity('A', '2045-03-01') == 10 && $quantity('B', '2045-02-01') == 2,
                'Grouped upsert preserves other months and identities and stores the sum of incoming distinct vectors.');
            $repeat = $imports->reprocess($patch);
            $imports->commit($repeat);
            $check($quantity('A', '2045-02-01') == 5 && $quantity('B', '2045-02-01') == 2 &&
                $repeat->summary['so_grouping']['effective_rows'] === 1,
                'Reprocessing grouped source never adds a previous aggregate or doubles existing quantities.');
            $partial = $imports->preview('SO', $data, $makeFile([
                $row('A', [10, null, null]), $row('A', [10, 0, null]),
            ]));
            $check($partial->status === 'preview' && $partial->summary['so_grouping']['duplicate_rows'] === 1,
                'Blank and explicit zero monthly quantities normalize to the same vector and deduplicate.');
            $bad = $imports->preview('SO', $data, $makeFile([
                $row('A', [4, 0, 8]), $row('A', [-4, 0, 8]),
            ]));
            $check($bad->status === 'invalid' && $bad->failed_rows === 1 &&
                $bad->summary['so_grouping']['effective_rows'] === 1,
                'Invalid source rows remain visible and block grouped import.');
            $reject(fn () => $imports->commit($bad), 'Grouping cannot bypass invalid-row validation.');

            $newMonth = $imports->preview('SO', [
                'mode' => 'continue', 'base_month' => '2045-04', 'end_month' => '2045-04',
            ], $makeFile([$row('A', [4]), $row('A', [4]), $row('A', [6])], ['Apr-45']));
            $imports->commit($newMonth);
            $check($quantity('A', '2045-04-01') == 10,
                'Continue mode uses the same deduplication and summation for a new month.');
            $revise = $imports->preview('SO', [
                'mode' => 'revise', 'base_month' => '2045-02', 'end_month' => '2045-02',
            ], $makeFile([$row('A', [2]), $row('A', [2]), $row('A', [3])], ['Feb-45']));
            $imports->commit($revise);
            $check($quantity('A', '2045-02-01') == 5 && $quantity('B', '2045-02-01') == 0 &&
                $quantity('B', '2045-01-01') == 7,
                'Revise mode commits one grouped total and supersedes omitted identities only in its selected month.');

            $rollback = $imports->preview('SO', [...$data, 'base_month' => '2045-01', 'end_month' => '2045-01'], $makeFile([
                $row('A', [40]), $row('A', [60]), $row('B', [30]),
            ], ['Jan-45']));
            $snapshotRows = DB::table('sales_order_rows')->orderBy('id')->get()->toJson();
            $snapshotQuantities = DB::table('sales_order_quantities')->orderBy('id')->get()->toJson();
            $revision = PlanningState::current()->revision;
            $app->instance(AuditLogService::class, new class extends AuditLogService
            {
                public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
                {
                    if ($action === 'import.commit') {
                        throw new RuntimeException('Synthetic grouped commit failure.');
                    }

                    return parent::record($action, $entity, $before, $after);
                }
            });
            $reject(fn () => app(ImportService::class)->commit($rollback),
                'A failure after writing all grouped identities rejects the entire commit.');
            $check(DB::table('sales_order_rows')->orderBy('id')->get()->toJson() === $snapshotRows &&
                DB::table('sales_order_quantities')->orderBy('id')->get()->toJson() === $snapshotQuantities &&
                PlanningState::current()->revision === $revision,
                'Failed grouping commit rolls back rows, superseded quantities and planning revision together.');
        } finally {
            $app->instance(AuditLogService::class, $originalAudit);
            DB::rollBack();
            $app->instance('request', $previousRequest);
            auth()->guard('web')->setUser($previousUser ?? $user->fresh());
        }
    })();

    require __DIR__.'/checks/categories.php';
    require __DIR__.'/checks/bom-categories.php';
    require __DIR__.'/checks/bom-references.php';
    require __DIR__.'/checks/units.php';
    require __DIR__.'/checks/required-inputs.php';
    if (in_array('--bom-so-core', $argv, true)) {
        echo 'BOM / SO core: '.$checks." checks passed.\n";
        return;
    }
    require __DIR__.'/checks/calculation-import.php';
    require __DIR__.'/checks/calculation-opening-import.php';
    require __DIR__.'/checks/a3-stock-settings-import.php';
    require __DIR__.'/checks/material-month-closing.php';
    require __DIR__.'/checks/access-roles.php';
    $masterTableChecks();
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
