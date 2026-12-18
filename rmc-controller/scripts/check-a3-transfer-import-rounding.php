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
    echo $checks.' checks passed; SQLite in-memory only.'.PHP_EOL;
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error.PHP_EOL);
    exit(1);
} finally {
    Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory('');
    if (is_dir($temp)) { rmdir($temp); }
}