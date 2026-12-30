<?php

use App\Http\Controllers\AjaxImportController;
use App\Models\A3WarehouseTransfer;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3OutImportService;
use App\Services\A3ReportService;
use App\Services\AjaxImportService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\PlanningLockService;
use App\Services\QueuedDomainImportService;
use App\Services\WorkbookService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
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
$worker = function () use ($check) {
    $imports = app(AjaxImportService::class);
    foreach (ImportBatch::whereIn('status', AjaxImportService::ACTIVE)->get() as $pending) {
        for ($attempt = 0; $attempt < 50; $attempt++) {
            $snapshot = $imports->snapshot($pending->refresh());
            if ($snapshot['done']) {
                break;
            }
            $before = $snapshot['version'];
            $next = $imports->step($pending, $before);
            $same = $imports->step($pending->fresh(), $before);
            $check($next === $same, 'Retry with the same checkpoint does not repeat writes.');
        }
        $check($imports->snapshot($pending->refresh())['done'], 'Import terminates within the step budget.');
    }
};
$file = function (array $headers, iterable $rows) use ($temp, &$fixture) {
    $path = $temp.'/domain-'.++$fixture.'.xlsx';
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([$headers, ...collect($rows)->values()->all()], null, 'A1', true);
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};
try {
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Migrations pass without an extra queue migration.');
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Domain queue', 'email' => 'domain@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->setUser($user->fresh());
    $master = app(BomMasterService::class);
    app(BomManagementService::class)->save(completeBomFixture(['part_no_fg_erp' => 'DOMAIN-FG', 'source' => 'IMPORT']), $master->revision());
    $so = app(ImportService::class)->preview('SO', ['mode' => 'upsert', 'base_month' => '2027-01', 'end_month' => '2027-01'], $file([...array_keys(ExcelHeaderMapper::SO), 'Jan-27'], [['001', 'Customer', 'DEST', 'Model', 'MODEL', 'PART', 'DOMAIN-FG', 10]]));
    app(ImportService::class)->commit($so);
    $period = PlanningPeriod::firstOrFail();
    $warehouse = Warehouse::where('code', 'UTAMA')->firstOrFail();
    app(A3ReportService::class)->report($period, 'IMPORT', $warehouse->id);
    // Domain previews must use chunked reading, never the full-workbook reader.
    $app->instance(WorkbookService::class, new class extends WorkbookService
    {
        public function read(string $path, ?string $sheetName = null): array
        {
            throw new RuntimeException('Full workbook reading is forbidden in queued domain imports.');
        }
    });
    $queue = app(QueuedDomainImportService::class);
    $params = ['period' => $period->id, 'through' => $period->id, 'source' => 'IMPORT', 'date' => '2027-01-04', 'warehouse_id' => $warehouse->id];
    $filesByKind = [];
    $fixturesByKind = [];
    foreach (['opening', 'levels', 'beginning', 'minimum', 'overuse', 'schedule', 'receipt', 'out'] as $kind) {
        [$class] = $queue->definition($kind);
        $service = app($class);
        if (in_array($kind, ['opening', 'levels'], true)) {
            $template = $service->template(collect([$period]), 'IMPORT');
            $headers = $template['headers'];
            $rows = collect($template['rows'])->map(fn ($r) => [...array_slice($r, 0, 3), 10])->all();
        } elseif (in_array($kind, ['beginning', 'minimum', 'overuse'], true)) {
            $template = $service->template($kind, $params);
            $headers = $template['headers'];
            $rows = collect($template['rows'])->map(function ($r) {
                foreach ($r as $i => $v) {
                    if ($i >= 3) {
                        $r[$i] = 10;
                    }
                }

                return $r;
            })->all();
        } else {
            $headers = array_keys($class::HEADERS);
            $values = ['source' => 'IMPORT', 'part_no_erp' => 'FIXTURE-MAT', 'unit' => 'PCS', 'quantity' => 1, 'reference' => 'DOMAIN-'.$kind, 'notes' => 'Queue regression'];
            $rows = [array_map(fn ($f) => $values[$f] ?? 'TEST', array_values($class::HEADERS))];
        }
        $check(count($rows) > 0, 'Template contains a material: '.$kind);
        $path = $file($headers, $rows);
        $filesByKind[$kind] = $path;
        $fixturesByKind[$kind] = [$headers, $rows[0]];
        $batch = $queue->preview($kind, $params, $path);
        $check($batch->status === 'chunk_reading' && $batch->rows()->count() === 0, 'Upload stages without writing data: '.$kind);
        $check(DB::table('jobs')->count() === 0, 'Upload never dispatches a job.');
        $check(str_contains($queue->pending($kind, $batch)->render(), 'import-resume'), 'AJAX processing view renders.');
        $worker();
        $check($batch->fresh()->status === 'preview', 'AJAX preview validates: '.$kind);
        $check(! Storage::disk('local')->exists(app(AjaxImportService::class)->directory($batch)), 'Temporary chunks removed after preview.');
        $queue->commit($kind, $batch->fresh());
        $worker();
        $check($batch->fresh()->status === 'committed', 'AJAX commit succeeds: '.$kind);
        $check(DB::table('jobs')->count() === 0, 'Commit never dispatches a job.');
        echo 'AJAX preview/commit passed: '.$kind."\n";
    }
    $destination = Warehouse::create(['code' => 'AJAX-DEST', 'name' => 'AJAX destination', 'is_active' => true]);
    $transfer = $queue->preview('out', [...$params, 'transaction_type' => 'transfer', 'to_warehouse_id' => $destination->id],
        $file(array_keys(A3OutImportService::TRANSFER_HEADERS), [['IMPORT', 'FIXTURE-MAT', 'PCS', 1]]));
    $worker();
    $check($transfer->fresh()->status === 'preview', 'Transfer can be authorized before preview.');
    $queue->commit('out', $transfer->fresh());
    $worker();
    $check($transfer->fresh()->status === 'committed', 'Transfer commits through AJAX.');
    $check(A3WarehouseTransfer::count() === 1, 'Retry does not duplicate transfers.');
    foreach ($fixturesByKind as $kind => [$headers, $row]) {
        $batch = $queue->preview($kind, $params, $file($headers, array_fill(0, 501, $row)));
        $imports = app(AjaxImportService::class);
        $first = $imports->step($batch, 0);
        $check($first['read'] === 500 && ! $first['done'], 'A request reads at most 500 sheet rows.');
        $check($batch->fresh()->rows()->count() === 0, 'First chunk remains raw staging.');
        $worker();
        $check($batch->fresh()->status === 'invalid' && $batch->fresh()->failed_rows === 501, 'Duplicate validation spans chunk boundaries: '.$kind);
    }
    $check(DB::table('jobs')->count() === 0, 'No background jobs created anywhere.');
    $brokenPath = $temp.'/broken.xlsx';
    file_put_contents($brokenPath, 'invalid workbook');
    $broken = $queue->preview('opening', $params, $brokenPath);
    $controller = app(AjaxImportController::class);
    try {
        $controller->step(Request::create('/', 'POST', ['version' => 0]), $broken, app(AjaxImportService::class));
        throw new RuntimeException('Broken workbook was accepted');
    } catch (ValidationException $e) {
        $check($broken->fresh()->status === 'failed', 'Reader errors terminate visibly instead of retrying forever.');
        $check(Storage::disk('local')->exists($broken->fresh()->stored_path), 'Failed reader retains original file.');
    }
    $missing = $queue->preview('opening', $params, $filesByKind['opening']);
    $ajax = app(AjaxImportService::class);
    $state = $ajax->step($missing, 0);
    Storage::disk('local')->deleteDirectory($ajax->directory($missing));
    try {
        $controller->step(Request::create('/', 'POST', ['version' => $state['version']]), $missing->fresh(), $ajax);
        throw new RuntimeException('Missing checkpoint was accepted');
    } catch (ValidationException $e) {
        $check($missing->fresh()->status === 'failed', 'Missing staging becomes a recoverable failed preview.');
    }
    $replayed = $queue->reprocess('opening', $missing->fresh());
    $worker();
    $check($replayed->fresh()->status === 'preview', 'Reprocess recovers from missing temporary staging.');
    echo 'AJAX imports: '.$checks." checks passed.\n";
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
