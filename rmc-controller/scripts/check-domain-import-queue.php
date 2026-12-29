<?php

use App\Jobs\ProcessDomainImport;
use App\Models\AuditLog;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3OutImportService;
use App\Services\A3ReportService;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationOpeningImportService;
use App\Services\ImportService;
use App\Services\PlanningLockService;
use App\Services\QueuedDomainImportService;
use App\Services\WorkbookService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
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
$worker = function () {
    Artisan::call('queue:work', ['connection' => 'imports', '--queue' => 'imports', '--once' => true, '--tries' => 1, '--timeout' => 1800]);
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
        $id = $batch->id;
        $staging = $batch->stored_path;
        $check($batch->status === 'queued' && $batch->rows()->count() === 0, 'Upload queues immediately: '.$kind);
        $html = $queue->pending($kind, $batch)->render();
        $check(str_contains($html, 'Import menunggu giliran'), 'Pending view and routes render: '.$kind);
        if ($kind === 'opening') {
            $batch->update(['created_at' => now()->subHour()]);
        }
        $worker();
        $batch->refresh();
        $check($batch->status === 'preview' && $batch->id === $id, 'Worker creates preview on the same batch: '.$kind.' / '.$batch->failure_message);
        $check(isset($batch->summary['previewed_at']) && $batch->summary['queued_input']['period'] === $period->id, 'Ready timestamp and replay parameters preserved: '.$kind);
        $check(! Storage::disk('local')->exists($staging) && Storage::disk('local')->exists($batch->stored_path), 'Staging cleanup keeps archive: '.$kind);
        (new ProcessDomainImport($id, $kind, 'preview'))->handle($queue);
        $check($batch->rows()->count() === count($rows), 'Duplicate preview delivery ignored: '.$kind);
        $queue->commit($kind, $batch);
        $check($batch->fresh()->status === 'commit_queued', 'Commit queues: '.$kind);
        $reject(fn () => $queue->commit($kind, $batch), 'Double confirmation blocked: '.$kind);
        $worker();
        $batch->refresh();
        $check($batch->status === 'committed', 'Queued commit finishes: '.$kind.' / '.$batch->failure_message);
        if ($kind === 'out') {
            $snapshot = fn () => [DB::table('a3_daily_values')->orderBy('id')->get()->toJson(),
                DB::table('a3_warehouse_stocks')->orderBy('id')->get()->toJson(),
                DB::table('a3_reports')->orderBy('id')->get()->toJson()];
            $before = $snapshot();
            $same = $queue->preview('out', $params, $path);
            $worker();
            $queue->commit('out', $same->fresh());
            $worker();
            $check($same->fresh()->status === 'committed' && $before === $snapshot(), 'Identical out reimport preserves data and report revisions.');
        }
        echo 'Passed queued preview/commit: '.$kind."\n";
    }
    // A duplicate in the second chunk must invalidate rows in the first chunk too.
    foreach ($fixturesByKind as $kind => [$headers, $row]) {
        $duplicates = $queue->preview($kind, $params, $file($headers, array_fill(0, 501, $row)));
        $worker();
        $duplicates->refresh();
        $check($duplicates->status === 'invalid' && (int) $duplicates->failed_rows === 501, 'Duplicates checked across chunk boundaries: '.$kind);
        $last = $duplicates->rows()->orderByDesc('line_number')->firstOrFail();
        $check($last->line_number === 502 && str_contains(implode(' ', $last->errors), 'berulang'), 'Last chunk keeps duplicate validation: '.$kind);
        $reject(fn () => $queue->commit($kind, $duplicates), 'Invalid chunked preview cannot commit: '.$kind);
    }
    // Separate transfer path retains append and warehouse-stock rules.
    $destination = Warehouse::create(['code' => 'QUEUE-DEST', 'name' => 'Queue destination', 'is_active' => true]);
    $transferData = [...$params, 'transaction_type' => 'transfer', 'to_warehouse_id' => $destination->id];
    $fields = A3OutImportService::TRANSFER_HEADERS;
    $values = ['source' => 'IMPORT', 'part_no_erp' => 'FIXTURE-MAT', 'unit' => 'PCS', 'quantity' => 1, 'reference' => 'TRANSFER', 'notes' => 'Transfer'];
    $transfer = $queue->preview('out', $transferData, $file(array_keys($fields), [array_map(fn ($f) => $values[$f] ?? 'TEST', array_values($fields))]));
    $worker();
    $transfer->refresh();
    $check($transfer->status === 'preview' && $transfer->mode === 'transfer_append', 'Transfer preview preserves its distinct mode.');
    $queue->commit('out', $transfer);
    $worker();
    $check($transfer->fresh()->status === 'committed', 'Transfer commits through queue. '.DB::table('failed_jobs')->latest('id')->value('exception'));
    foreach (array_keys($filesByKind) as $kind) {
        $path = $temp.'/bad-'.$kind.'.xlsx';
        file_put_contents($path, 'invalid workbook');
        $bad = $queue->preview($kind, $params, $path);
        $worker();
        $bad->refresh();
        $check($bad->status === 'failed' && $bad->failure_message !== null && Storage::disk('local')->exists($bad->stored_path), 'Bad workbook fails visibly with retained source: '.$kind);
        $check(str_contains($queue->pending($kind, $bad)->render(), 'Buat preview ulang'), 'Failed batch offers reprocess: '.$kind);
    }
    // Domain audit failure must roll back inputs and retain a failed source batch for reprocess.
    $service = app(ImportCalculationOpeningImportService::class);
    $template = $service->template(collect([$period]), 'IMPORT');
    $rows = collect($template['rows'])->map(fn ($r) => [...array_slice($r, 0, 3), 20])->all();
    $rollback = $queue->preview('opening', $params, $file($template['headers'], $rows));
    $worker();
    $rollback->refresh();
    $check($rollback->status === 'preview', 'Rollback fixture previews.');
    $snapshot = DB::table('import_calculation_inputs')->orderBy('id')->get()->toJson();
    $queue->commit('opening', $rollback);
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'calculation.opening_import.commit') {
                throw new RuntimeException('Synthetic domain commit failure.');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    $worker();
    $app->offsetUnset(AuditLogService::class);
    $rollback->refresh();
    $check($rollback->status === 'failed' && DB::table('import_calculation_inputs')->orderBy('id')->get()->toJson() === $snapshot, 'Calculation failure rolls back every input change.');
    $new = $queue->reprocess('opening', $rollback);
    $worker();
    $check($new->fresh()->status === 'preview' && $new->id !== $rollback->id, 'Failed import reprocess creates a fresh preview.');
    // Permissions are checked again when a delayed job actually starts.
    $revoked = $queue->preview('opening', $params, $filesByKind['opening']);
    $user->update(['is_active' => false]);
    $worker();
    $check($revoked->fresh()->status === 'failed' && $revoked->rows()->count() === 0, 'Inactive uploader cannot run a waiting preview.');
    $user->update(['is_active' => true]);
    auth()->setUser($user->fresh());
    $warehouseUser = User::create(['name' => 'Domain warehouse', 'email' => 'domain-wh@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true, 'warehouse_id' => $warehouse->id]);
    $warehouseUser->roles()->attach(Role::where('name', 'Warehouse')->firstOrFail());
    auth()->setUser($warehouseUser->fresh());
    foreach (['opening', 'levels', 'overuse', 'beginning', 'out', 'schedule', 'receipt'] as $kind) {
        $before = ImportBatch::count();
        try {
            $queue->preview($kind, [...$params, 'warehouse_id' => $destination->id], $filesByKind[$kind]);
            throw new RuntimeException('Unauthorized import was accepted: '.$kind);
        } catch (HttpException $e) {
            $check($e->getStatusCode() === 403 && ImportBatch::count() === $before, 'Unauthorized import rejected before staging: '.$kind);
        }
    }
    auth()->setUser($user->fresh());
    $check(DB::table('jobs')->where('queue', 'imports')->count() === 0, 'All domain jobs acknowledged.');
    echo 'Domain import queue: '.$checks." checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }rmdir($temp);
}
