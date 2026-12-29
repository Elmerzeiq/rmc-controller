<?php

use App\Http\Controllers\SoImportController;
use App\Jobs\ProcessSoImport;
use App\Models\Role;
use App\Models\User;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\PlanningLockService;
use App\Services\QueuedSoImportService;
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
try {
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Fresh migrations pass.');
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'SO queue', 'email' => 'soqueue@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->setUser($user->fresh());
    $master = app(BomMasterService::class);
    app(BomManagementService::class)->save(completeBomFixture(['part_no_fg_erp' => 'QUEUE-SO']), $master->revision());
    $path = $temp.'/so.xlsx';
    $book = new Spreadsheet;
    $sheet = $book->getActiveSheet();
    $sheet->setTitle('Orders');
    $sheet->fromArray([...array_keys(ExcelHeaderMapper::SO), 'Jan-27'], null, 'A1', true);
    for ($i = 0; $i < 5001; $i++) {
        $sheet->fromArray([['001', 'Customer', 'DEST', 'Model', 'MODEL', 'PART-'.$i, 'QUEUE-SO', 2]], null, 'A'.($i + 2), true);
    }
    $sheet->fromArray([['001', 'Customer', 'DEST', 'Model', 'MODEL', 'PART-0', 'QUEUE-SO', 2]], null, 'A5003', true);
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();
    unset($sheet,$book);
    gc_collect_cycles();
    $unboundedSourceReads = 0;
    DB::listen(function ($event) use (&$unboundedSourceReads) {
        $sql = strtolower($event->sql);
        if (str_starts_with($sql, 'select * from "import_batch_rows"')
            && ! str_contains($sql, 'limit ') && ! str_contains($sql, ' in (')) {
            $unboundedSourceReads++;
        }
    });
    $app->instance(WorkbookService::class, new class extends WorkbookService
    {
        public function readSo(string $path, array $months, ?string $sheetName = null): array
        {
            throw new RuntimeException('Import must consume readSoChunks instead of collecting the full workbook.');
        }
    });
    $imports = app(QueuedSoImportService::class);
    $data = ['mode' => 'upsert', 'base_month' => '2027-01', 'end_month' => '2027-01', 'sheet_name' => 'Orders'];
    $batch = $imports->preview($data, $path);
    $check($batch->status === 'queued' && $batch->rows()->count() === 0, 'Upload queues without parsing.');
    $stored = $batch->stored_path;
    $id = $batch->id;
    $html = app(SoImportController::class)->show($batch)->render();
    $check(str_contains($html, 'Proses import SO'), 'SO status page renders.');
    auth()->forgetUser();
    $worker();
    $batch->refresh();
    $check($batch->id === $id && $batch->status === 'preview' && $batch->total_rows === 5002, 'Worker fills the same batch with all 5002 source rows.');
    $check($batch->summary['so_grouping']['effective_rows'] === 5001 && $batch->summary['so_grouping']['duplicate_rows'] === 1, 'Cross-chunk duplicate counted once.');
    $check(! Storage::disk('local')->exists($stored) && Storage::disk('local')->exists($batch->stored_path), 'Staging file cleaned; archived source retained.');
    $check(auth()->user() === null, 'Worker clears actor.');
    (new ProcessSoImport($id, 'preview'))->handle($imports);
    $check($batch->rows()->count() === 5002, 'Duplicate preview delivery ignored.');
    auth()->setUser($user->fresh());
    $imports->commit($batch);
    $check($batch->fresh()->status === 'commit_queued' && $batch->salesOrderRows()->count() === 0, 'Confirmation queues commit without writes.');
    $reject(fn () => $imports->commit($batch), 'Duplicate confirmation blocked.');
    $worker();
    $batch->refresh();
    $check($batch->status === 'committed' && $batch->salesOrderRows()->count() === 5001, 'Queue commit persists grouped SO.');
    $check($batch->salesOrderRows()->where('part_no', 'PART-0')->firstOrFail()->quantities()->firstOrFail()->quantity === '2.000000', 'Duplicate across chunks does not double quantity.');
    (new ProcessSoImport($id, 'commit'))->handle($imports);
    $check($batch->salesOrderRows()->count() === 5001, 'Duplicate commit ignored.');
    $again = $imports->reprocess($batch);
    $worker();
    $again->refresh();
    $check($again->status === 'preview' && $again->summary['sheet_name'] === 'Orders', 'Queued reprocess retains source sheet.');
    $check($again->summary['allow_duplicate'] === true, 'Committed file can be explicitly reused during reprocess.');
    $bad = $imports->preview([...$data, 'sheet_name' => 'Unknown'], $path);
    $worker();
    $bad->refresh();
    $check($bad->status === 'failed' && $bad->failure_message !== null && Storage::disk('local')->exists($bad->stored_path), 'Bad sheet fails visibly and retains original file.');
    $check(DB::table('jobs')->count() === 0, 'All jobs acknowledged.');
    $check($unboundedSourceReads === 0, 'SO processing never fetches every source row with an unbounded query.');
    echo 'SO queue: '.$checks." checks passed, including 5002 rows.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }rmdir($temp);
}
