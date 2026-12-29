<?php

use App\Http\Controllers\BomImportController;
use App\Jobs\ProcessBomImport;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BomMasterImportService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\PlanningLockService;
use App\Services\QueuedBomImportService;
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
$queryCount = 0;
DB::listen(function () use (&$queryCount) {
    $queryCount++;
});
$worker = function () use ($check, &$queryCount) {
    $beforeQueries = $queryCount;
    $beforeTime = microtime(true);
    $check(Artisan::call('queue:work', ['connection' => 'imports', '--queue' => 'imports',
        '--once' => true, '--tries' => 1, '--timeout' => 1800, '--memory' => 256]) === 0,
        'Database queue worker command must finish.');

    return ['seconds' => round(microtime(true) - $beforeTime, 3), 'queries' => $queryCount - $beforeQueries];
};
$start = microtime(true);
try {
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Fresh migrations pass.');
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Queue test', 'email' => 'bom-queue@example.invalid',
        'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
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
    $path = $workbook(5000, 'BULK-');
    echo "Fixture and reader parity ready.\n";
    $chunks = $sourceRows = 0;
    foreach (app(WorkbookService::class)->readChunks($path) as $chunk) {
        if (! $chunk['rows']) {
            continue;
        }
        $chunks++;
        $check(count($chunk['rows']) <= 500, 'No read chunk exceeds 500 rows.');
        $sourceRows += count($chunk['rows']);
    }
    $check($chunks === 10 && $sourceRows === 5000, 'All 5000 rows are read in ten chunks.');
    $queued = app(QueuedBomImportService::class);
    $batch = $queued->preview($path);
    $check($batch->status === 'queued' && $batch->rows()->count() === 0 && BomMaster::count() === 0,
        'Upload queues work without parsing rows or changing masters even with sync as default.');
    $check(DB::table('jobs')->where('queue', 'imports')->count() === 1, 'Preview uses persistent dedicated queue.');
    $html = app(BomImportController::class)->show($batch)->render();
    $check(str_contains($html, 'Import menunggu giliran') && ! str_contains($html, 'name="confirmed"'), 'Busy page renders without allowing commit.');
    auth()->forgetUser();
    $previewStats = $worker();
    $batch->refresh();
    $check($batch->status === 'preview' && $batch->total_rows === 5000 && $batch->valid_rows === 5000,
        'Queued preview archives and validates 5000 rows.');
    $check($batch->summary['bom_grouping']['effective_rows'] === 4999 && $batch->summary['bom_grouping']['duplicate_rows'] === 1,
        'Identical rows in first and final chunks merge globally.');
    $first = $batch->rows()->orderBy('line_number')->firstOrFail();
    $last = $batch->rows()->orderByDesc('line_number')->firstOrFail();
    $check($first->normalized_values['ukuran_material'] === 7 && $last->normalized_values['ukuran_material'] === 7,
        'A size found in a later chunk fills earlier and later rows.');
    $check(count($first->warnings) === 2 && count($last->warnings) === 2, 'Duplicate and size warnings survive across chunks.');
    $check(auth()->user() === null && (int) AuditLog::where('action', 'import.preview')->latest('id')->firstOrFail()->user_id === $user->id,
        'Worker audits the uploader and clears its authentication context.');
    $check(BomMaster::count() === 0, 'Preview never changes master BOM.');
    echo "5000-row queued preview passed.\n";
    (new ProcessBomImport($batch->id, 'preview'))->handle(app(BomMasterImportService::class));
    $check($batch->rows()->count() === 5000, 'Duplicate preview delivery does not archive rows twice.');
    auth()->setUser($user->fresh());
    $queued->commit($batch);
    $check($batch->fresh()->status === 'commit_queued' && BomMaster::count() === 0, 'Commit returns before master writes.');
    $reject(fn () => $queued->commit($batch), 'A second confirmation cannot enqueue duplicate writes.');
    auth()->forgetUser();
    $commitStats = $worker();
    $batch->refresh();
    $check($batch->status === 'committed' && BomMaster::currentMaster()->count() === 4999
        && $batch->rows()->where('status', 'committed')->count() === 5000, 'Commit stores 4999 masters and all 5000 source rows.');
    $check((int) AuditLog::where('action', 'import.commit')->latest('id')->firstOrFail()->user_id === $user->id,
        'Commit audit retains uploader attribution.');
    (new ProcessBomImport($batch->id, 'commit'))->handle(app(BomMasterImportService::class));
    $check(BomMaster::currentMaster()->count() === 4999, 'Duplicate commit delivery cannot duplicate master rows.');
    $check($previewStats['queries'] < 500 && $commitStats['queries'] < 500,
        '5000-row preview and commit avoid per-row database validation and writes.');
    echo '5000-row queued commit passed. Preview '.json_encode($previewStats).'; commit '.json_encode($commitStats)."\n";

    auth()->setUser($user->fresh());
    auth()->setUser($user->fresh());
    $bulkRepeat = $queued->preview($path);
    $repeatStats = $worker();
    $check($bulkRepeat->fresh()->status === 'preview'
        && $bulkRepeat->fresh()->summary['bom_grouping']['unchanged_rows'] === 4999
        && $repeatStats['queries'] < 500, '5000 existing rows use batch comparisons without per-row lookup queries.');
    echo '5000-row repeat preview '.json_encode($repeatStats)."\n";
    $invalid = $queued->preview($workbook(501, 'INVALID-', true));
    $worker();
    $check($invalid->fresh()->status === 'invalid' && $invalid->fresh()->failed_rows === 1, 'Invalid row in a later chunk blocks confirmation.');
    $reject(fn () => $queued->commit($invalid), 'Invalid preview cannot be committed.');

    $stale = $queued->preview($workbook(2, 'STALE-'));
    $worker();
    $queued->commit($stale);
    app(BomMasterService::class)->changed();
    $worker();
    $check($stale->fresh()->status === 'failed' && str_contains($stale->fresh()->failure_message, 'Master BOM berubah')
        && BomMaster::where('part_no_erp', 'like', 'STALE-%')->count() === 0, 'Worker rechecks revision after queuing commit.');

    $rollback = $queued->preview($workbook(2, 'ROLLBACK-'));
    $worker();
    $queued->commit($rollback);
    $app->bind(AuditLogService::class, fn () => new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'import.commit') {
                throw new RuntimeException('Synthetic failure after BOM writes.');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    $worker();
    $app->offsetUnset(AuditLogService::class);
    $check($rollback->fresh()->status === 'failed' && BomMaster::where('part_no_erp', 'like', 'ROLLBACK-%')->count() === 0
        && $rollback->rows()->where('status', 'valid')->count() === 2, 'Commit failure rolls back all masters and source statuses.');
    $new = $queued->reprocess($rollback);
    $worker();
    $check($new->fresh()->status === 'preview' && $new->id !== $rollback->id, 'Failed batch can create a fresh queued preview.');

    $corruptPath = $temp.'/corrupt.xlsx';
    file_put_contents($corruptPath, 'Invalid Excel content');
    $corrupt = $queued->preview($corruptPath);
    $worker();
    $check($corrupt->fresh()->status === 'failed' && $corrupt->fresh()->failure_message !== null, 'Unreadable workbook exposes a recoverable failed status.');
    $check(DB::table('failed_jobs')->count() === 3 && DB::table('jobs')->count() === 0, 'Failed jobs are recorded and not automatically retried.');
    $repeatPath = $workbook(2, 'REPEAT-');
    $repeat = $queued->preview($repeatPath);
    $worker();
    $queued->commit($repeat);
    $worker();
    $revision = app(BomMasterService::class)->revision();
    $masters = BomMaster::count();
    $same = $queued->preview($repeatPath);
    $worker();
    $check($same->fresh()->summary['bom_grouping']['unchanged_rows'] === 2, 'Existing identical masters are recognized in preview.');
    $queued->commit($same);
    $worker();
    $check(BomMaster::count() === $masters && app(BomMasterService::class)->revision() === $revision,
        'Bulk writer skips unchanged rows without changing the master revision.');
    BomMaster::where('part_no_erp', 'REPEAT-00001')->where('is_current', true)->update(['is_active' => false]);
    $reactivate = $queued->preview($repeatPath);
    $worker();
    $queued->commit($reactivate);
    $worker();
    $check(BomMaster::count() === $masters + 1
        && BomMaster::where('part_no_erp', 'REPEAT-00001')->where('is_current', true)->count() === 1
        && BomMaster::currentMaster()->where('part_no_erp', 'REPEAT-00001')->count() === 1,
        'Bulk writer retires an identical inactive version and creates exactly one active replacement.');
    echo 'BOM chunk/queue: '.$checks.' checks passed; 5000-row preview and commit; '.round(microtime(true) - $start, 2)
        .' seconds; peak '.round(memory_get_peak_usage(true) / 1048576, 1)." MiB (including fixture generation).\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($temp);
}
