<?php

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\LocalCalculationInput;
use App\Models\LocalCalculationPlan;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\LocalCalculationService;
use App\Services\MaterialAccumulationService;
use App\Services\PlanningLockService;
use App\Services\PlanningPeriodService;
use App\Services\SalesOrderDataService;
use App\Services\SalesOrderManualService;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Contracts\Console\Kernel;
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
    $legacyPlan = DB::table('local_calculation_plans')->insertGetId(['planning_period_id' => 2, 'revision' => 2, 'working_days' => 20]);
    DB::table('local_calculation_inputs')->insert(['local_calculation_plan_id' => $legacyPlan, 'material_key' => str_repeat('a', 64), 'part_no_erp' => 'MAT', 'po_quantity' => 0]);
    $migration->up();
    $check(PlanningState::current()->revision === 9 && PlanningPeriod::count() === 1, 'Upgrade keeps the revision and merges duplicate months.');
    $check(SalesOrderQuantity::orderBy('id')->pluck('quantity')->all() === ['10.000000', '20.000000'], 'Upgrade preserves all quantity values and IDs.');
    $check(SalesOrderQuantity::where('planning_period_id', 1)->count() === 2 && LocalCalculationPlan::find($legacyPlan)->planning_period_id === 1, 'Upgrade remaps both SO and local drafts to the canonical month.');
    $check(LocalCalculationInput::first()->po_quantity === '0.000000' && ImportBatch::find(2)->summary['legacy_cycle']['name'] === 'Second', 'Draft inputs and legacy batch metadata are preserved.');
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
    $httpKernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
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
    foreach (['/', '/sales-orders', '/bom-conversion', '/material-accumulation', '/calculation-local', '/calculation-import', '/calculation-import/input-level', '/a3-report', '/imports/so', '/imports/bom'] as $uri) {
        $page = $http('GET', $uri);
        $check($page->getStatusCode() === 200 && ! str_contains($page->getContent(), 'name="planning_cycle_id"') && ! str_contains($page->getContent(), 'name="cycle"') && ! str_contains($page->getContent(), '/cycles'), 'Empty-state page renders without cycle controls: '.$uri.' (HTTP '.$page->getStatusCode().') '.substr(strip_tags($page->getContent()), 0, 250));
    }
    foreach (['import_calculation_openings', 'import_calculation_targets', 'import_calculation_state',
        'stock_movements', 'stock_accounts', 'import_stock_accounts', 'import_stock_movements'] as $removedTable) {
        $check(! Schema::hasTable($removedTable), 'Removed modules must not create database tables: '.$removedTable);
    }
    foreach ([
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
        ! str_contains($removedModuleDashboard->getContent(), 'stock-transactions'),
        'Dashboard includes Calculation Import and excludes stock transactions.');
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
    $local = app(LocalCalculationService::class);
    $localRow = $local->rows($planning, $dec)->firstWhere('part_no_erp', 'MAT-A');
    $check($localRow['demand'] === '30.000000' && $localRow['fc1'] === '16.000000' && $localRow['fc2'] === '104.000000', 'Local FC+1/FC+2 follows calendar months across year boundaries.');
    $check($localRow['po_before'] === null && $localRow['stock_level'] === null, 'Missing calculation inputs remain blank.');
    $plan = $local->save(['period' => $dec->id, 'revision' => 0, 'planning_revision' => $planning->revision, 'kind' => 'days', 'working_days' => 20]);
    $plan = $local->save(['period' => $dec->id, 'revision' => $plan->revision, 'planning_revision' => $planning->revision, 'kind' => 'material',
        'material_key' => $localRow['material_key'], 'supplier' => 'SUP', 'stock_wh1' => 2, 'stock_wh2' => 3, 'po_quantity' => 40, 'additional_po' => 4]);
    $january = $local->rows($planning, $jan)->firstWhere('part_no_erp', 'MAT-A');
    $check($january['po_before_auto'] && $january['po_before'] === '44.000000', 'January PO BEFORE reads the previous December draft globally.');
    $computed = $local->rows($planning, $dec)->firstWhere('part_no_erp', 'MAT-A');
    $check($computed['stock_total'] === '5.000000' && $computed['recommended_po'] === '28.000000', 'Calculation uses stock and rounds recommended PO to SNP.');
    $reject(fn () => $local->save(['period' => $dec->id, 'revision' => 0, 'planning_revision' => $planning->revision, 'kind' => 'days', 'working_days' => 22]), 'Stale draft revisions cannot overwrite calculation inputs.');

    foreach (['/', '/bom', '/bom/create', '/bom/'.$bom->id, '/sales-orders', '/sales-orders/create', '/sales-orders/'.$saved->id.'/edit', '/bom-conversion', '/material-accumulation', '/calculation-local', '/calculation-local/'.$localRow['material_key'].'/edit?period='.$dec->id, '/imports/so', '/imports/so/history', '/imports/so/'.$first->id, '/imports/bom', '/imports/bom/history', '/units', '/categories', '/audit-logs', '/roles', '/users'] as $uri) {
        $page = $http('GET', $uri);
        $check($page->getStatusCode() === 200 && ! str_contains($page->getContent(), 'name="cycle"') && ! str_contains($page->getContent(), '/cycles'), 'Populated page renders without cycles: '.$uri);
    }
    $editModePage = $http('GET', '/sales-orders/'.$saved->id.'/edit', ['base_month' => '2027-06', 'end_month' => '2027-06', 'mode' => 'continue']);
    $check($editModePage->getStatusCode() === 200 && str_contains($editModePage->getContent(), 'name="mode" value="continue"'), 'Edit form carries the selected mode into the preview payload.');
    $check($http('GET', '/sales-orders/'.$saved->id.'/edit', ['mode' => 'new'])->getStatusCode() === 422, 'Edit rejects the removed new-cycle mode.');
    $modePage = $http('GET', '/imports/so')->getContent();
    $modeDom = new DOMDocument;
    @$modeDom->loadHTML($modePage);
    $modeXpath = new DOMXPath($modeDom);
    $check($modeXpath->query('//select[@name="mode"]/option[@value!=""]')->length === 3, 'Import offers exactly three modes.');
    foreach (['/sales-orders', '/bom-conversion', '/material-accumulation', '/calculation-local'] as $uri) {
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
    foreach (['/sales-orders', '/bom-conversion', '/material-accumulation', '/calculation-local'] as $uri) {
        $check($http('GET', $uri)->getStatusCode() === 200, 'Viewer can read global planning: '.$uri);
    }
    foreach (['/sales-orders/create', '/imports/so', '/imports/bom'] as $uri) {
        $check($http('GET', $uri)->getStatusCode() === 403, 'Viewer cannot manage imports: '.$uri);
    }
    auth()->guard('web')->setUser($user->fresh());

    // HTTP writes must use the same month-only context as the forms.
    $daysHttp = $http('POST', '/calculation-local', ['period' => $dec->id, 'revision' => $plan->revision,
        'planning_revision' => PlanningState::current()->revision, 'kind' => 'days', 'working_days' => 22]);
    $check($daysHttp->getStatusCode() === 302 && str_contains($daysHttp->headers->get('Location'), 'period='.$dec->id) &&
        ! str_contains($daysHttp->headers->get('Location'), 'planning='), 'Saving working days redirects using only the selected month.');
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
