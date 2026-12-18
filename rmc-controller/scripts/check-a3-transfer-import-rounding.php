<?php

use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3DashboardService;
use App\Services\A3ReportService;
use App\Services\AuditLogService;
use App\Services\ImportCalculationService;
use App\Services\PlanningLockService;
use App\Services\WorkspaceNotification;
use App\Services\WorkspaceNotificationService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
$app->instance('env', 'testing');
$app->instance(PlanningLockService::class, new class extends PlanningLockService
{
    public function masters(callable $callback): mixed
    {
        return $callback();
    }
});

$checks = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$reject = function (callable $action, string $message) use ($check) {
    try {
        $action();
    } catch (ValidationException) {
        $check(true, $message);

        return;
    }
    throw new RuntimeException($message);
};

$temp = sys_get_temp_dir().'/rmc-transfer-rounding-'.bin2hex(random_bytes(8));
mkdir($temp);
config(['filesystems.disks.local.root' => $temp]);
Illuminate\Support\Facades\Storage::forgetDisk('local');
try {
    if (Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) !== 0) {
        throw new RuntimeException('Migration failed');
    }
    foreach ([
        'a3_report_lines' => ['snp', 'forecast_usage', 'minimum_stock', 'maximum_stock', 'beginning_stock'],
        'a3_daily_values' => ['quantity'],
        'a3_warehouse_stocks' => ['beginning_stock'],
        'a3_warehouse_transfers' => ['quantity'],
    ] as $table => $columns) {
        foreach ($columns as $column) {
            $check(in_array(\Illuminate\Support\Facades\Schema::getColumnType($table, $column), ['bigint', 'integer'], true),
                'A3 amount column uses integer storage: '.$table.'.'.$column);
        }
    }
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Transfer test', 'email' => 'transfer@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->guard('web')->setUser($user);
    $period = PlanningPeriod::create(['month' => '2027-01-01']);
    $calculation = new class extends ImportCalculationService {
        public function __construct() {}
        public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection {
            return collect([['material_key' => $this->key('MAT-ROUND', 'PCS', 'IMPORT'), 'part_no_erp' => 'MAT-ROUND', 'unit' => 'PCS', 'source' => 'IMPORT', 'snp' => '1.000000', 'metadata' => ['part_name' => ['Test']], 'fg_count' => 1, 'forecast' => '7.000000']]);
        }
        public function materialOptions(?string $source = 'IMPORT'): Collection { return $this->rows(null); }
    };
    app()->instance(ImportCalculationService::class, $calculation);
    $service = app(A3ReportService::class);
    $from = Warehouse::where('code', 'UTAMA')->firstOrFail();
    $to = Warehouse::create(['code' => 'ROUND-DEST', 'name' => 'Rounding destination', 'is_active' => true]);
    $data = $service->report($period, 'IMPORT', $from->id);
    $report = $data['report'];
    $line = $data['rows']->first()['line'];
    $line->warehouseStocks()->where('warehouse_id', $from->id)->update(['beginning_stock' => '100000.000000']);
    $line->warehouseStocks()->where('warehouse_id', $to->id)->update(['beginning_stock' => '0.000000']);
    $line->update(['beginning_stock' => '100000.000000']);
    $imports = app(App\Services\A3OutImportService::class);
    $sum = '0';
    foreach ([[1111.4, '1111'], [1111.5, '1112'], [1111.6, '1112'], ['1111,5', '1112'], [0.5, '1'], [12, '12'], [0.4, '0'], [0, '0'], [-1.5, null], ['abc', null]] as $index => [$input, $expected]) {
        $book = new PhpOffice\PhpSpreadsheet\Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(array_keys(App\Services\A3OutImportService::TRANSFER_HEADERS), null, 'A1');
        $sheet->fromArray(['IMPORT', 'MAT-ROUND', 'PCS', $input], null, 'A2', true);
        $file = $temp.'/case-'.$index.'.xlsx';
        (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($file);
        $book->disconnectWorksheets();
        $countBefore = App\Models\A3WarehouseTransfer::count();
        $batch = $imports->preview($file, ['date' => '2027-01-04', 'source' => 'IMPORT', 'warehouse_id' => $from->id, 'to_warehouse_id' => $to->id, 'transaction_type' => 'transfer']);
        $check(App\Models\A3WarehouseTransfer::count() === $countBefore, 'Preview must not create transfers');
        $row = $batch->rows()->firstOrFail();
        if ($expected === null) {
            $check($batch->failed_rows > 0, 'Invalid or zero-rounded transfer must fail preview');
            $reject(fn () => $imports->commit($batch), 'Invalid batch must not commit');
            $check(App\Models\A3WarehouseTransfer::count() === $countBefore, 'Invalid commit must not create transfers');
            echo json_encode($input).' -> rejected'.PHP_EOL;
            continue;
        }
        $check((int) $batch->failed_rows === 0 && bccomp($row->normalized_values['quantity'], $expected, 6) === 0, 'Preview must contain rounded integer');
        if ($expected === '0') {
            $beforeStocks = $line->warehouseStocks()->orderBy('id')->get()->toJson();
            $revision = $report->fresh()->revision;
            $check(count($row->warnings) > 0, 'Zero row must have a skipped warning');
            $imports->commit($batch);
            $check($batch->fresh()->status === 'committed' && App\Models\A3WarehouseTransfer::count() === $countBefore, 'Zero-only import commits without transfers');
            $check($beforeStocks === $line->warehouseStocks()->orderBy('id')->get()->toJson() && $revision === $report->fresh()->revision, 'Zero-only import must not change balances or report revision');
            echo json_encode($input).' -> skipped, no stock change'.PHP_EOL;
            continue;
        }
        $imports->commit($batch);
        $stored = App\Models\A3WarehouseTransfer::latest('id')->firstOrFail();
        $check($batch->fresh()->status === 'committed' && App\Models\A3WarehouseTransfer::count() === $countBefore + 1 && bccomp($stored->quantity, $expected, 6) === 0, 'Committed transfer must match preview');
        $sum = bcadd($sum, $expected, 6);
        $sourceStock = $line->warehouseStocks()->where('warehouse_id', $from->id)->firstOrFail()->actualStockAt('2027-01-04');
        $targetStock = $line->warehouseStocks()->where('warehouse_id', $to->id)->firstOrFail()->actualStockAt('2027-01-04');
        $check(bccomp($sourceStock, bcsub('100000', $sum, 6), 6) === 0 && bccomp($targetStock, $sum, 6) === 0, 'Source and destination balances must use rounded quantity');
        echo json_encode($input).' -> preview/stored '.$stored->quantity.'; balances verified'.PHP_EOL;
    }
    $book = new PhpOffice\PhpSpreadsheet\Spreadsheet;
    $book->getActiveSheet()->fromArray([
        array_keys(App\Services\A3OutImportService::TRANSFER_HEADERS),
        ['IMPORT', 'MAT-ROUND', 'PCS', 0.4],
        ['IMPORT', 'MAT-ROUND', 'PCS', 2.5],
    ]);
    $file = $temp.'/mixed.xlsx';
    (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($file);
    $book->disconnectWorksheets();
    $beforeCount = App\Models\A3WarehouseTransfer::count();
    $beforeStock = $line->warehouseStocks()->where('warehouse_id', $from->id)->firstOrFail()->actualStockAt('2027-01-04');
    $batch = $imports->preview($file, ['date' => '2027-01-04', 'source' => 'IMPORT', 'warehouse_id' => $from->id, 'to_warehouse_id' => $to->id, 'transaction_type' => 'transfer']);
    $check((int) $batch->failed_rows === 0, 'Mixed zero and positive rows must preview successfully');
    $imports->commit($batch);
    $check(App\Models\A3WarehouseTransfer::count() === $beforeCount + 1, 'Mixed import creates only the positive transfer');
    $afterStock = $line->warehouseStocks()->where('warehouse_id', $from->id)->firstOrFail()->actualStockAt('2027-01-04');
    $check(bccomp(bcsub($beforeStock, $afterStock, 6), '3', 6) === 0, 'Mixed import moves only the rounded positive quantity');
    $imports->commit($batch->fresh());
    $check(App\Models\A3WarehouseTransfer::count() === $beforeCount + 1, 'Repeated commit must not duplicate transfers');
    echo 'Mixed 0.4 + 2.5 -> zero skipped, one transfer of 3, repeated commit safe'.PHP_EOL;
    DB::beginTransaction();
    App\Models\AuditLog::query()->delete();
    $audit = app(App\Services\AuditLogService::class);
    App\Services\AuditLogService::batch(function () use ($audit) {
        for ($i = 0; $i < 35; $i++) {
            $audit->record('a3.warehouse.transfer', 'TestTransfer', null, ['quantity' => $i + 1, 'password' => 'hidden']);
        }
        $audit->record('a3.transfer_import.commit', 'TestImport', null, ['rows' => 35]);
    });
    $first = App\Models\AuditLog::firstOrFail();
    $check(App\Models\AuditLog::where('after->_audit_activity_id', $first->activity_id)->count() === 36, 'One batch retains all individual audit details');
    $check(!array_key_exists('password', $first->after), 'Sensitive fields remain excluded');
    $second = $audit->record('user.update', 'TestUser');
    $check($second->audit_after === null, 'Null after remains null in displayed audit details');
    $check(!array_key_exists('_audit_activity_id', $first->audit_after), 'Internal grouping metadata stays hidden from details');
    $check($first->activity_id !== $second->activity_id, 'Separate actions must not merge');
    $legacy = App\Models\AuditLog::create(['action' => 'legacy.one', 'entity_type' => 'Old']);
    App\Models\AuditLog::create(['action' => 'legacy.two', 'entity_type' => 'Old']);
    $controller = app(App\Http\Controllers\AuditLogController::class);
    $view = $controller->index(Request::create('/audit-logs'));
    $logs = $view->getData()['logs'];
    $check($logs->total() === 4, 'Main list paginates activities, retaining separate legacy entries');
    $check($logs->firstWhere('activity_id', $first->activity_id)->activity_count === 36, 'Summary counts all details');
    $filtered = $controller->index(Request::create('/audit-logs', 'GET', ['q' => 'warehouse.transfer']))->getData()['logs'];
    $check($filtered->total() === 1 && $filtered->first()->activity_count === 36, 'Search matches details and retains full activity count');
    $details = $controller->index(Request::create('/audit-logs', 'GET', ['details' => $filtered->first()->id]))->getData()['details'];
    $check($details->total() === 36 && $details->count() === 30, 'Details paginate large activities without truncating total');
    $check($controller->index(Request::create('/audit-logs', 'GET', ['details' => $legacy->id]))->getData()['details']->total() === 1, 'Legacy details remain isolated');
    $before = App\Models\AuditLog::count();
    try {
        App\Services\AuditLogService::batch(fn () => DB::transaction(function () use ($audit) {
            $audit->record('failed.import', 'Test');
            throw new RuntimeException('Expected rollback');
        }));
    } catch (RuntimeException $error) {
        $check($error->getMessage() === 'Expected rollback', 'Expected batch failure');
    }
    $check(App\Models\AuditLog::count() === $before, 'Failed transaction leaves no committed audit');
    $next = $audit->record('next.action', 'Test');
    $check($next->activity_id !== $first->activity_id, 'Batch state resets after failure');
    App\Services\AuditLogService::batch(function () use ($audit, $check) {
        $outer = $audit->record('outer', 'Test');
        $inner = App\Services\AuditLogService::batch(fn () => $audit->record('inner', 'Test'));
        $check($outer->activity_id === $inner->activity_id, 'Nested batching preserves one activity');
    });
    view()->share('errors', new Illuminate\Support\ViewErrorBag);
    $html = $view->render();
    $check(str_contains($html, 'Rincian (36 catatan)'), 'Main view renders grouped details link');
    $detailHtml = $controller->index(Request::create('/audit-logs', 'GET', ['details' => $first->id]))->render();
    $check(str_contains($detailHtml, 'Rincian kegiatan (36 catatan)') && str_contains($detailHtml, 'Sebelum / sesudah'), 'Detail view renders full count and before/after');
    $route = app('router')->getRoutes()->getByName('audit.index');
    $check(in_array('auth', $route->gatherMiddleware(), true) && in_array('can:audit.view', $route->gatherMiddleware(), true), 'Details protected by authentication and audit permission');
    DB::rollBack();
    DB::beginTransaction();
    $previousClock = CarbonImmutable::getTestNow();
    try {
        DB::table('notifications')->delete();
        PlanningPeriod::firstOrCreate(['month' => '2027-02-01']);
        $dailyReport = A3Report::create(['month' => '2027-02-01', 'revision' => 0, 'created_by' => $user->id]);
        $testLines = [];
        foreach (['MISSING-A', 'MISSING-B', 'HAS-OUT', 'ZERO-PLAN'] as $code) {
            $testLines[$code] = $dailyReport->lines()->create([
                'material_key' => hash('sha256', $code), 'part_no_erp' => $code, 'unit' => 'PCS',
                'snp' => '1', 'plan_production' => 1, 'forecast_usage' => $code === 'ZERO-PLAN' ? '0' : '2000',
            ]);
        }
        $actual = App\Models\A3DailyValue::create([
            'a3_report_line_id' => $testLines['HAS-OUT']->id, 'warehouse_id' => $from->id,
            'date' => '2027-02-01', 'type' => 'actual_out', 'quantity' => '1', 'created_by' => $user->id,
        ]);
        $notifications = app(App\Services\WorkspaceNotificationService::class);
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-02 12:00:00', 'Asia/Jakarta'));
        $notifications->syncPlanUseAlerts();
        $dailyQuery = fn () => $user->notifications()->where('data->kind', 'a3.plan_use.missing_out')->where('data->date', '2027-02-01');
        $check($dailyQuery()->count() === 1, 'Multiple missing materials produce one notification per day per recipient');
        $dailyNotice = $dailyQuery()->firstOrFail();
        $check(array_column($dailyNotice->data['missing_materials'], 'part_no_erp') === ['MISSING-A', 'MISSING-B'], 'Daily details exclude materials with Actual Out or no Plan Use');
        $presented = App\Services\WorkspaceNotification::presentation($dailyNotice->data);
        $check(count($presented['cards']) === 2 && str_contains($presented['title'], '2027-02-01'), 'Daily presentation contains date and complete material details');
        $check($user->notifications()->where('data->kind', 'a3.plan_use.missing_out')->where('data->date', '2027-02-02')->count() === 0, 'Current day is not treated as finished');
        $dailyNotice->markAsRead();
        $notifications->syncPlanUseAlerts();
        $check($dailyQuery()->count() === 1 && $dailyNotice->fresh()->read_at !== null, 'Repeated checks preserve one notification and read state');
        $actual->delete();
        $notifications->syncPlanUseAlerts();
        $check($dailyQuery()->count() === 1 && count($dailyNotice->fresh()->data['missing_materials']) === 3 && $dailyNotice->fresh()->read_at !== null, 'Changed material list updates existing summary without resetting read state');
        $req = Request::create('/notifications', 'GET', ['category' => 'a3']);
        $req->setUserResolver(fn () => $user);
        $html = app(App\Http\Controllers\NotificationController::class)->index($req)->render();
        $check(str_contains($html, 'Rincian material tanpa barang keluar - 2027-02-01') && str_contains($html, 'MISSING-A') && str_contains($html, 'MISSING-B'), 'Notification history renders dated collapsible details');
        $response = app(App\Http\Controllers\NotificationController::class)->open($req, $dailyNotice->id);
        $location = $response->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $check(count(json_decode($query['filters'], true)['part_no_erp']) === 3 && $query['date_to'] === '2027-02-01', 'Open report filters all materials from the daily summary');
        $notifications->dismissNotifications($dailyQuery());
        $notifications->syncPlanUseAlerts();
        $check($dailyQuery()->count() === 1 && !empty($dailyNotice->fresh()->data['dismissed_at']), 'Dismissed daily notification does not reappear');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-02-03 12:00:00', 'Asia/Jakarta'));
        $notifications->syncPlanUseAlerts();
        $check($user->notifications()->where('data->kind', 'a3.plan_use.missing_out')->where('data->date', '2027-02-02')->count() === 1, 'Next day receives its own summary despite previous dismissal');
        echo 'Daily missing-out summaries: grouping, details, repeat checks, read state, dismissal, and separate dates verified.'.PHP_EOL;
    } finally {
        CarbonImmutable::setTestNow($previousClock);
        DB::rollBack();
    }
    echo $checks.' checks passed; SQLite in-memory only.'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error.PHP_EOL);
    exit(1);
} finally {
    Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('');
    if (is_dir($temp)) { rmdir($temp); }
}