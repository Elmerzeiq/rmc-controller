<?php

use App\Http\Controllers\BomImportController;
use App\Http\Controllers\SoImportController;
use App\Models\ImportBatch;
use App\Models\Role;
use App\Models\User;
use App\Services\ImportProgressService;
use App\Services\PlanningLockService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;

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
try {
    Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Progress', 'email' => 'progress@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->setUser($user->fresh());
    $batch = ImportBatch::create(['user_id' => $user->id, 'type' => 'SO', 'mode' => 'upsert', 'status' => 'processing',
        'base_month' => '2027-01-01', 'end_month' => '2027-01-01', 'filename' => 'progress.xlsx', 'file_hash' => hash('sha256', 'progress'),
        'headers' => [], 'header_mapping' => [], 'summary' => ['queued_input' => ['sheet_name' => 'Orders']]]);
    $progress = app(ImportProgressService::class);
    $progress->reading($batch, ['read_sheet_rows' => 500, 'total_sheet_rows' => 1000], 400, 399);
    $check($batch->total_rows === 400 && $batch->valid_rows === 399 && $batch->failed_rows === 1, 'Data counters differ correctly from physical sheet rows.');
    $check($batch->summary['queued_input']['sheet_name'] === 'Orders', 'Progress updates preserve queued input.');
    $html = app(SoImportController::class)->show($batch)->render();
    $check(str_contains($html, '500 dari 1,000') && str_contains($html, 'Baris data terbaca: 400'), 'SO view displays physical and data counts separately.');
    $progress->finalizing($batch);
    $check($batch->summary['progress']['phase'] === 'finalizing' && $batch->summary['progress']['read_sheet_rows'] === 500, 'Finalization preserves progress metadata.');
    $html = app(SoImportController::class)->show($batch)->render();
    $check(str_contains($html, 'File selesai dibaca.') && ! str_contains($html, 'Baris sheet diperiksa:'), 'Finalizing phase is distinguished from reading.');
    Cache::forget('imports.worker.last_seen_at');
    $check(! $progress->health()['recent'], 'Missing worker heartbeat is unknown.');
    event(new Looping('database', 'default'));
    $check(! $progress->health()['recent'], 'Other queue connections cannot mark imports worker healthy.');
    event(new Looping('imports', 'imports'));
    $check($progress->health()['recent'], 'Imports looping event records a worker heartbeat.');
    $batch->update(['status' => 'queued']);
    Carbon::setTestNow(now()->addSeconds(100));
    $check(! $progress->health()['recent'], 'Old heartbeat is not presented as current.');
    $html = app(SoImportController::class)->show($batch)->render();
    $check(str_contains($html, 'sinyal worker terbaru belum terdeteksi') && str_contains($html, 'Worker juga mungkin'), 'Long wait warning does not claim that a busy worker is dead.');
    $progress->heartbeat();
    $html = app(SoImportController::class)->show($batch)->render();
    $check(str_contains($html, 'Worker import terdeteksi baru-baru ini') && ! str_contains($html, 'sinyal worker terbaru belum terdeteksi'), 'Recent worker activity replaces the missing-heartbeat warning.');
    $batch->update(['type' => 'BOM', 'mode' => 'master', 'status' => 'processing']);
    $progress->reading($batch, ['read_sheet_rows' => 500, 'total_sheet_rows' => 1000], 400, 399);
    $html = app(BomImportController::class)->show($batch)->render();
    $check(str_contains($html, 'Proses import BOM') && str_contains($html, '500 dari 1,000'), 'BOM uses the same progress display as SO.');
    $before = DB::table('jobs')->count();
    $check(Artisan::call('rmc:import-status') === 0, 'Worker status command succeeds.');
    $check(DB::table('jobs')->count() === $before && str_contains(Artisan::output(), 'Job menunggu: 0'), 'Status command reads queue counts without adding or consuming jobs.');
    echo 'Import progress and worker status: '.$checks." checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    Carbon::setTestNow();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }rmdir($temp);
}
