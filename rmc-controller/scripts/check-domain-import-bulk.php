<?php

use App\Models\A3Report;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\MaterialMonthClosing;
use App\Models\PlanningPeriod;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3OutImportService;
use App\Services\AjaxImportService;
use App\Services\AuditLogService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationService;
use App\Services\ImportService;
use App\Services\MaterialMonthClosingGuard;
use App\Services\PlanningLockService;
use App\Services\QueuedDomainImportService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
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
    Carbon::setTestNow('2027-01-04 10:00:00');
    CarbonImmutable::setTestNow('2027-01-04 10:00:00');
    $count = 1001;
    $only = null;
    foreach ($argv as $argument) {
        if (str_starts_with($argument, '--only=')) {
            $only = substr($argument, 7);
        }
        if (str_starts_with($argument, '--rows=')) {
            $count = max(501, min(5000, (int) substr($argument, 7)));
        }
    }
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Private migrations pass.');
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Bulk import', 'email' => 'bulk@example.invalid', 'password' => 'test-only', 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->setUser($user->fresh());
    $calculation = app(ImportCalculationService::class);
    $bomBatch = ImportBatch::create(['user_id' => $user->id, 'type' => 'BOM', 'mode' => 'master', 'status' => 'committed',
        'filename' => 'Bulk fixture', 'file_hash' => hash('sha256', 'bulk-fixture'), 'headers' => [], 'header_mapping' => [], 'summary' => []]);
    app(BomMasterService::class)->registerReferences(completeBomFixture([]));
    $records = $identities = [];
    for ($i = 1; $i <= $count; $i++) {
        $erp = 'BULK-'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
        $identities[] = ['IMPORT', $erp, 'PCS'];
        $model = new BomMaster([...completeBomFixture(['part_no_fg_erp' => 'BULK-FG', 'part_no_erp' => $erp, 'source' => 'IMPORT']), 'is_current' => true, 'is_active' => true, 'import_batch_id' => $bomBatch->id]);
        $records[] = $model->getAttributes();
    }
    foreach (array_chunk($records, 500) as $chunk) {
        BomMaster::query()->insert($chunk);
    }
    $so = app(ImportService::class)->preview('SO', ['mode' => 'upsert', 'base_month' => '2027-01', 'end_month' => '2027-02'],
        $file([...array_keys(ExcelHeaderMapper::SO), 'Jan-27', 'Feb-27'], [['001', 'Customer', 'DEST', 'Model', 'MODEL', 'PART', 'BULK-FG', 10, 10]]));
    app(ImportService::class)->commit($so);
    $periods = PlanningPeriod::orderBy('month')->get();
    $period = $periods->first();
    $warehouse = Warehouse::where('code', 'UTAMA')->firstOrFail();
    $destination = Warehouse::create(['code' => 'BULK-DEST', 'name' => 'Bulk destination', 'is_active' => true]);
    // Fast fixture setup; all behavior under test runs through the real domain preview/commit services.
    foreach ($periods as $planningPeriod) {
        $report = A3Report::create(['month' => $planningPeriod->month->format('Y-m-d'), 'revision' => 0]);
        $lines = [];
        foreach ($identities as [, $erp, $unit]) {
            $lines[] = ['a3_report_id' => $report->id, 'material_key' => $calculation->key($erp, $unit, 'IMPORT'),
                'part_no_erp' => $erp, 'unit' => $unit, 'snp' => 1, 'forecast_usage' => 10, 'beginning_stock' => 100];
        }
        foreach (array_chunk($lines, 500) as $chunk) {
            DB::table('a3_report_lines')->insert($chunk);
        }
        $stocks = [];
        foreach ($report->lines()->get(['id']) as $line) {
            foreach ([$warehouse->id => 100, $destination->id => 0] as $warehouseId => $beginning) {
                $stocks[] = ['a3_report_line_id' => $line->id, 'warehouse_id' => $warehouseId, 'beginning_stock' => $beginning];
            }
        }
        foreach (array_chunk($stocks, 500) as $chunk) {
            DB::table('a3_warehouse_stocks')->insert($chunk);
        }
    }
    $params = ['period' => $period->id, 'through' => $period->id, 'source' => 'IMPORT',
        'date' => '2027-01-04', 'warehouse_id' => $warehouse->id];
    $measure = false;
    $queries = $writes = 0;
    $sqlCounts = [];
    DB::listen(function ($query) use (&$measure, &$queries, &$writes, &$sqlCounts) {
        if (! $measure) {
            return;
        }
        $queries++;
        $sql = preg_replace('/\s+/', ' ', strtolower($query->sql));
        $signature = preg_replace('/\b(in|values)\s*\(.*/', '$1 (...)', $sql);
        $sqlCounts[$signature] = ($sqlCounts[$signature] ?? 0) + 1;
        if (preg_match('/^(insert into|update) ["`]?((import_calculation_inputs)|(a3_daily_values)|(a3_report_lines)|(a3_warehouse_stocks)|(a3_warehouse_transfers)|(audit_logs))/', $sql)) {
            $writes++;
        }
    });
    foreach (['opening', 'levels', 'beginning', 'minimum', 'overuse', 'schedule', 'receipt', 'out', 'transfer'] as $kind) {
        if ($only !== null && $kind !== $only) {
            continue;
        }
        $realKind = $kind === 'transfer' ? 'out' : $kind;
        [$class] = app(QueuedDomainImportService::class)->definition($realKind);
        $service = app($class);
        $data = $kind === 'transfer' ? [...$params, 'transaction_type' => 'transfer', 'to_warehouse_id' => $destination->id] : $params;
        if (in_array($kind, ['opening', 'levels'], true)) {
            $headers = $service->template(collect([$period]), 'IMPORT')['headers'];
            $rows = array_map(fn ($r) => [...$r, $kind === 'opening' ? 100 : '1.5'], $identities);
        } elseif (in_array($kind, ['beginning', 'minimum', 'overuse'], true)) {
            $headers = $service->template($kind, $data)['headers'];
            $rows = array_map(fn ($r) => [...$r, ...($kind === 'minimum' ? [10, 1000] : [$kind === 'beginning' ? 120 : '5.5'])], $identities);
        } else {
            $fields = $kind === 'transfer' ? A3OutImportService::TRANSFER_HEADERS : $class::HEADERS;
            $headers = array_keys($fields);
            $rows = array_map(function ($identity) use ($fields, $kind) {
                $values = ['source' => $identity[0], 'part_no_erp' => $identity[1], 'unit' => $identity[2],
                    'quantity' => $kind === 'receipt' || $kind === 'schedule' ? 5 : 1,
                    'reference' => $kind.'-'.$identity[1], 'notes' => 'Bulk check'];

                return array_map(fn ($field) => $values[$field] ?? null, array_values($fields));
            }, $identities);
        }
        $path = $file($headers, $rows);
        $batch = in_array($kind, ['beginning', 'minimum', 'overuse'], true)
            ? $service->preview($kind, $path, $data) : $service->preview($path, $data);
        $ajaxTimes = [];
        if (in_array('--ajax', $argv, true)) {
            // Use a new request-driven preview, then measure the same business commit.
            $batch = app(QueuedDomainImportService::class)->preview($realKind, $data, $path);
            while (in_array($batch->fresh()->status, AjaxImportService::ACTIVE, true)) {
                $ajax = app(AjaxImportService::class);
                $requestStart = microtime(true);
                $ajax->step($batch->fresh(), $ajax->snapshot($batch->fresh())['version']);
                $ajaxTimes[] = microtime(true) - $requestStart;
            }
            $batch->refresh();
        }
        $check($batch->status === 'preview' && (int) $batch->valid_rows === $count, 'Bulk fixture previews: '.$kind.' / '.json_encode($batch->summary));
        if ($kind === 'receipt') {
            $before = DB::table('a3_daily_values')->count();
            $beforeAudit = DB::table('audit_logs')->count();
            $beforeStocks = DB::table('a3_warehouse_stocks')->orderBy('id')->get()->toJson();
            $app->instance(AuditLogService::class, new class extends AuditLogService
            {
                public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
                {
                    if ($action === 'a3.actual_receipt_import.commit') {
                        throw new RuntimeException('Injected failure after bulk flush.');
                    }

                    return parent::record($action, $entity, $before, $after);
                }
            });
            $service = app($class);
            $failed = false;
            try {
                $service->commit($batch);
            } catch (RuntimeException $e) {
                $failed = $e->getMessage() === 'Injected failure after bulk flush.';
            }
            $check($failed && DB::table('a3_daily_values')->count() === $before && DB::table('audit_logs')->count() === $beforeAudit &&
                DB::table('a3_warehouse_stocks')->orderBy('id')->get()->toJson() === $beforeStocks, 'Failure after multiple SQL flushes rolls back rows, audit and future balances.');
            $app->offsetUnset(AuditLogService::class);
            $service = app($class);
        }
        $queries = $writes = 0;
        $sqlCounts = [];
        $measure = true;
        $started = microtime(true);
        if (in_array('--ajax', $argv, true)) {
            app(QueuedDomainImportService::class)->commit($realKind, $batch->fresh());
            $ajax = app(AjaxImportService::class);
            $requestStart = microtime(true);
            $ajax->step($batch->fresh(), $ajax->snapshot($batch->fresh())['version']);
            $ajaxTimes[] = microtime(true) - $requestStart;
        } else {
            in_array($kind, ['beginning', 'minimum', 'overuse'], true) ? $service->commit($kind, $batch->fresh()) : $service->commit($batch->fresh());
        }
        $seconds = round(microtime(true) - $started, 3);
        $measure = false;
        $check($batch->fresh()->status === 'committed', 'Bulk commit completes: '.$kind);
        arsort($sqlCounts);
        $check($queries < 250 + (int) ceil($count / 500) * 40, 'Commit query count must scale by batches: '.$kind.' / '.$queries.' / '.json_encode(array_slice($sqlCounts, 0, 5, true)));
        $check($writes < 15 + (int) ceil($count / 500) * 12, 'Writes use batches instead of one statement per material: '.$kind.' / '.$writes);
        echo 'peak_process_mb='.round(memory_get_peak_usage(true) / 1048576, 2).' max_ajax_request_seconds='.($ajaxTimes ? round(max($ajaxTimes), 3) : 'n/a').PHP_EOL;
        echo $kind.': '.$count.' rows, '.$queries.' queries, '.$writes.' data/audit writes, '.$seconds." seconds\n";
    }
    if ($only !== null) {
        echo 'Selected domain bulk checks passed.'.PHP_EOL;

        return;
    }
    $jan = A3Report::whereDate('month', '2027-01-01')->firstOrFail();
    $feb = A3Report::whereDate('month', '2027-02-01')->firstOrFail();
    foreach ([$jan, $feb] as $report) {
        $check(DB::table('a3_warehouse_stocks')->whereIn('a3_report_line_id', $report->lines()->select('id'))
            ->where('warehouse_id', $warehouse->id)->where('beginning_stock', $report->is($feb) ? 123 : 120)->count() === $count,
            'Every material has the expected source balance / carry: '.$report->month);
        $check(DB::table('a3_warehouse_stocks')->whereIn('a3_report_line_id', $report->lines()->select('id'))
            ->where('warehouse_id', $destination->id)->where('beginning_stock', 1)->count() === ($report->is($feb) ? $count : 0),
            'Destination opening is carried only into the following month.');
    }
    $check(DB::table('a3_daily_values')->where('type', 'actual_receipt')->count() === $count, 'Receipt inserts exactly once after rollback retry.');
    $check(DB::table('audit_logs')->where('action', 'a3.daily.actual_receipt')->count() === $count, 'Every inserted receipt retains its own audit entity.');
    $check(DB::table('audit_logs')->where('action', 'a3.daily.actual_receipt')->whereNull('entity_id')->count() === 0, 'Bulk audit resolves generated entity IDs.');
    $check(! app(MaterialMonthClosingGuard::class)->isMaterialLocked('2027-01-01', 'unknown', 'IMPORT'), 'Import closing snapshot released.');
    MaterialMonthClosing::create(['month' => '2027-01-01', 'source' => 'IMPORT', 'active_key' => 'bulk-closing', 'reason' => 'Test', 'closed_at' => now()]);
    $check(app(MaterialMonthClosingGuard::class)->isMaterialLocked('2027-01-01', 'unknown', 'IMPORT'), 'Next operation sees a newly closed scope.');
    echo 'Bulk domain import: '.$checks." checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.mb_substr($e->getMessage(), 0, 3000)."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
    rmdir($temp);
}
