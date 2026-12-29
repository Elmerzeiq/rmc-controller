<?php

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\SalesOrderQuantity;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\PlanningLockService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

require dirname(__DIR__).'/vendor/autoload.php';
require __DIR__.'/checks/input-fixtures.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// These checks only use an isolated in-memory database and private temporary files.
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null, 'session.driver' => 'array', 'cache.default' => 'array',
    'logging.default' => 'null', 'queue.default' => 'sync', 'queue.connections.imports.connection' => 'sqlite',
    'queue.failed.database' => 'sqlite']);
DB::purge('sqlite');
$app->instance('env', 'testing');
$app->instance(PlanningLockService::class, new class extends PlanningLockService
{
    public function masters(callable $callback): mixed
    {
        return $callback();
    }
});
$temp = sys_get_temp_dir().'/rmc-bom-queue-'.bin2hex(random_bytes(8));
mkdir($temp);
config(['filesystems.disks.local.root' => $temp, 'view.compiled' => $temp.'/views']);
Storage::forgetDisk('local');
view()->share('errors', new ViewErrorBag);
$checks = $fixture = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$reject = function (callable $callback, string $message) use ($check) {
    try {
        $callback();
    } catch (ValidationException $e) {
        $check(true, $message);

        return;
    }
    throw new RuntimeException($message);
};
$write = function (array $rows, array $months = ['Jan-27', 'Feb-27']) use ($temp, &$fixture) {
    $path = $temp.'/spool-'.++$fixture.'.xlsx';
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([[...array_keys(ExcelHeaderMapper::SO), ...$months], ...$rows], null, 'A1', true);
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};
$row = fn ($destination, $qty) => ['001', 'Customer', $destination, 'Model', 'MODEL', 'PART', 'SPOOL-FG', ...$qty];
try {
    Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Spool checks', 'email' => 'spool@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->setUser($user->fresh());
    $master = app(BomMasterService::class);
    app(BomManagementService::class)->save(completeBomFixture(['part_no_fg_erp' => 'SPOOL-FG']), $master->revision());
    $imports = app(ImportService::class);
    $data = ['mode' => 'upsert', 'base_month' => '2027-01', 'end_month' => '2027-02'];
    $rows = array_fill(0, 500, $row('A', [4, 0]));
    $rows[] = $row('A', [6, 1]);
    $rows[] = $row('A', [4, 0]);
    $rows[] = $row('B', [3, 2]);
    $batch = $imports->preview('SO', $data, $write($rows));
    $group = $batch->summary['so_grouping'];
    $check($batch->status === 'preview' && $batch->total_rows === 503, 'Every cross-chunk source row archived.');
    $check($group['effective_rows'] === 2 && $group['merged_rows'] === 1 && $group['duplicate_rows'] === 500, 'Distinct vectors summed, identical vectors deduplicated across chunks.');
    $check($batch->summary['totals']['2027-01-01']['after'] === '13.000000' && $batch->summary['totals']['2027-02-01']['after'] === '3.000000', 'Global preview totals preserved.');
    $first = $batch->rows()->orderBy('line_number')->firstOrFail();
    $check($first->raw_values[7] === 4 && $first->normalized_values['months']['2027-01-01']['quantity'] === '4.000000', 'Spool preserves raw and source normalized quantities instead of replacing them with aggregates.');
    $check($first->warnings !== [], 'Grouping warnings restored to source rows.');
    $imports->commit($batch);
    $qty = function ($dest, $month) {
        return SalesOrderQuantity::current()->whereHas('row', fn ($q) => $q->where('destination', $dest))->whereHas('period', fn ($q) => $q->whereDate('month', $month))->value('quantity');
    };
    $check($qty('A', '2027-01-01') === '10.000000' && $qty('A', '2027-02-01') === '1.000000', 'Grouped totals committed once.');
    $patch = $imports->preview('SO', $data, $write([$row('A', [9, 8])]));
    $difference = $patch->rows()->firstOrFail()->differences['2027-01-01'];
    $check($difference['before']['quantity'] === '10.000000' && $difference['after']['quantity'] === '9.000000', 'Before/after differences preserved from old-data lazy reads.');
    $imports->commit($patch);
    $check($qty('A', '2027-01-01') === '9.000000' && $qty('B', '2027-01-01') === '3.000000', 'Upsert updates one identity and keeps others active.');
    $revise = $imports->preview('SO', ['mode' => 'revise', 'base_month' => '2027-02', 'end_month' => '2027-02'], $write([$row('A', [0])], ['Feb-27']));
    $imports->commit($revise);
    $check($qty('A', '2027-02-01') === '0.000000' && $qty('B', '2027-02-01') === null && $qty('B', '2027-01-01') === '3.000000', 'Revise supersedes omitted identities only in selected months.');
    $snapshot = DB::table('sales_order_quantities')->orderBy('id')->get()->toJson();
    $invalid = $imports->preview('SO', $data, $write([$row('A', ['bad', 1])]));
    $check($invalid->status === 'invalid', 'Invalid source row remains invalid after spooling.');
    $reject(fn () => $imports->commit($invalid), 'Invalid batch cannot commit.');
    $check(DB::table('sales_order_quantities')->orderBy('id')->get()->toJson() === $snapshot, 'Rejected commit does not mutate operational quantities.');
    $rollback = $imports->preview('SO', $data, $write([$row('A', [11, 12])]));
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'import.commit') {
                throw new RuntimeException('Synthetic post-write failure.');
            }

return parent::record($action, $entity, $before, $after);
        }
    });
    $reject(fn () => app(ImportService::class)->commit($rollback), 'Post-write failure rejects commit.');
    $app->offsetUnset(AuditLogService::class);
    $check(DB::table('sales_order_quantities')->orderBy('id')->get()->toJson() === $snapshot, 'All insertions and superseded quantities roll back together.');
    $check($rollback->rows()->where('status', 'valid')->count() === 1 && $rollback->fresh()->status === 'failed', 'Failed transaction preserves preview source and exposes failure.');
    echo 'SO spooling/grouping: '.$checks." checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }rmdir($temp);
}
