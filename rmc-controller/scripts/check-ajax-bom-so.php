<?php

use App\Http\Controllers\BomImportController;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\AjaxImportService;
use App\Services\AuditLogService;
use App\Services\ExcelHeaderMapper;
use App\Services\PlanningLockService;
use App\Services\QueuedBomImportService;
use App\Services\QueuedSoImportService;
use App\Services\WorkbookService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpException;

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
$workbook = function (int $count, string $prefix, bool $invalid = false) use ($temp, &$fixture) {
    $path = $temp.'/fixture-'.++$fixture.'.xlsx';
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $fields = ExcelHeaderMapper::bomInputFields();
    $sheet->fromArray(array_keys($fields), null, 'A1', true);
    for ($i = 1; $i <= $count; $i++) {
        $values = completeBomFixture(['part_no_erp' => $prefix.sprintf('%05d', $i === $count && $count > 500 ? 1 : $i),
            'part_no_old' => $prefix.'-OLD', 'ukuran_material' => $i === 501 || $count < 500 ? 7 : null,
            'source' => $invalid && $i === $count ? 'WRONG' : 'LOCAL']);
        $sheet->fromArray([array_map(fn ($field) => $values[$field] ?? null, array_values($fields))], null, 'A'.($i + 1), true);
    }
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();
    unset($book, $sheet);
    gc_collect_cycles();

    return $path;
};
$imports = app(AjaxImportService::class);
$run = function ($batch) use ($imports, $check) {
    $measurements = [];
    for ($i = 0; $i < 100; $i++) {
        $state = $imports->snapshot($batch->refresh());
        if ($state['done']) {
            return $measurements;
        }
        $started = microtime(true);
        $state = $imports->step($batch, $state['version']);
        $measurements[] = round(microtime(true) - $started, 4);
        $check($state['version'] === $imports->step($batch->fresh(), $state['version'] - 1)['version'], 'Repeated request is ignored.');
    }
    throw new RuntimeException('Step limit exceeded.');
};
try {
    Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'AJAX', 'email' => 'ajax@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->setUser($user->fresh());
    foreach (['Xlsx' => 'xlsx', 'Xls' => 'xls'] as $format => $extension) {
        $parityPath = $temp.'/reader-parity.'.$extension;
        $book = new Spreadsheet;
        $sheet = $book->getActiveSheet();
        $sheet->fromArray([['Code', 'Month', 'Qty'], [7, 46023, 0]], null, 'A1', true);
        $sheet->getStyle('A2')->getNumberFormat()->setFormatCode('000000');
        $sheet->getStyle('B2')->getNumberFormat()->setFormatCode('mmm-yy');
        $sheet->setCellValue('A4', 'second');
        $sheet->setCellValue('C4', '=1+2');
        IOFactory::createWriter($book, $format)->save($parityPath);
        $book->disconnectWorksheets();
        unset($sheet, $book);
        $whole = app(WorkbookService::class)->read($parityPath);
        $streamed = [];
        foreach (app(WorkbookService::class)->readChunks($parityPath, 1) as $chunk) {
            $streamed = array_merge($streamed, $chunk['rows']);
        }
        $check($whole['rows'] === $streamed, $format.' chunk reader preserves formulas, formatting, zeroes, blank lines, and source line numbers.');
    }

    $count = 5000;
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--rows=')) {
            $count = (int) substr($arg, 7);
        }
    }
    $path = $workbook($count, 'AJAX-');
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $started = microtime(true);
    $batch = app(QueuedBomImportService::class)->preview($path);
    $view = app(BomImportController::class)->show($batch)->render();
    $check(str_contains($view, 'import-resume'), 'Processing view uses AJAX.');
    $check(DB::table('jobs')->count() === 0, 'Upload does not create jobs.');
    $timings = $run($batch);
    $check($batch->fresh()->status === 'preview' && $batch->fresh()->total_rows === $count, 'BOM source rows validated.');
    $check(BomMaster::count() === 0, 'Preview leaves all masters untouched.');
    $lastPreviewVersion = $imports->snapshot($batch->fresh())['version'];
    app(QueuedBomImportService::class)->commit($batch->fresh());
    $new = $imports->snapshot($batch->fresh());
    $check($new['version'] > $lastPreviewVersion, 'Checkpoint version never resets at confirmation.');
    $check($imports->step($batch->fresh(), 0)['version'] === $new['version'], 'Old upload request cannot start a confirmed commit.');
    $timings = [...$timings, ...$run($batch)];
    $check($batch->fresh()->status === 'committed', 'BOM commits atomically.');
    $check(DB::table('jobs')->count() === 0, 'Commit does not create jobs.');
    echo json_encode(['module' => 'BOM', 'rows' => $count, 'seconds' => round(microtime(true) - $started, 3),
        'max_request_seconds' => max($timings), 'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2), 'queries' => $queries], JSON_PRETTY_PRINT)."\n";

    $soPath = $temp.'/so.xlsx';
    $book = new Spreadsheet;
    $book->getActiveSheet()->setTitle('Orders');
    $book->getActiveSheet()->fromArray([...array_keys(ExcelHeaderMapper::SO), 'Jan-27'], null, 'A1', true);
    for ($i = 0; $i < $count; $i++) {
        $book->getActiveSheet()->fromArray([['001', 'Customer', 'DEST', 'Model', 'MODEL', 'PART-'.$i, 'FIXTURE-FG', 2]], null, 'A'.($i + 2), true);
    }
    (new Xlsx($book))->save($soPath);
    $book->disconnectWorksheets();
    unset($book);
    $service = app(QueuedSoImportService::class);
    $queries = 0;
    $started = microtime(true);
    $so = $service->preview(['mode' => 'upsert', 'base_month' => '2027-01', 'end_month' => '2027-01', 'sheet_name' => 'Orders'], $soPath);
    $timings = $run($so);
    $check($so->fresh()->status === 'preview' && $so->fresh()->total_rows === $count, 'SO preview preserves all rows.');
    $service->commit($so->fresh());
    $timings = [...$timings, ...$run($so)];
    $check($so->fresh()->status === 'committed' && $so->salesOrderRows()->count() === $count, 'SO persists every distinct identity.');
    $check(DB::table('jobs')->count() === 0, 'SO never dispatches jobs.');
    echo json_encode(['module' => 'SO', 'rows' => $count, 'seconds' => round(microtime(true) - $started, 3),
        'max_request_seconds' => max($timings), 'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2), 'queries' => $queries], JSON_PRETTY_PRINT)."\n";
    $retry = app(QueuedBomImportService::class)->preview($workbook(12, 'RETRY-'));
    $run($retry);
    app(QueuedBomImportService::class)->commit($retry->fresh());
    $beforeCount = BomMaster::count();
    $beforeVersion = $imports->snapshot($retry->fresh())['version'];
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'import.commit') {
                throw new RuntimeException('Injected publication failure');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    try {
        $imports->step($retry->fresh(), $beforeVersion);
        throw new RuntimeException('Expected publication failure');
    } catch (RuntimeException $e) {
        $check($e->getMessage() === 'Injected publication failure', 'Failure injected after master writes.');
    }
    $check(BomMaster::count() === $beforeCount, 'Failed publication rolls back master changes.');
    $check($imports->snapshot($retry->fresh())['version'] === $beforeVersion && $retry->fresh()->status === 'chunk_commit', 'Rollback retains a resumable checkpoint.');
    $check(Storage::disk('local')->exists($retry->fresh()->stored_path), 'Rollback retains the source archive.');
    $app->offsetUnset(AuditLogService::class);
    $run($retry);
    $check(BomMaster::count() === $beforeCount + 12, 'Retry after failure publishes once.');
    $intruder = User::create(['name' => 'Other', 'email' => 'other@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    auth()->setUser($intruder);
    try {
        $imports->authorize($retry->fresh());
        throw new RuntimeException('Cross-owner access accepted');
    } catch (HttpException $e) {
        $check($e->getStatusCode() === 404, 'Other users cannot resume another import.');
    }
    auth()->setUser($user->fresh());
    echo 'BOM/SO AJAX: '.$checks." checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($temp);
}
