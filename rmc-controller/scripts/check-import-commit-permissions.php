<?php

use App\Http\Requests\ImportCommitRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\PlanningLockService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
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
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Fresh migrations pass.');
    app(RolePermissionSeeder::class)->run();
    $actors = [];
    foreach (['Admin', 'Warehouse', 'Viewer'] as $name) {
        $actor = User::create(['name' => $name, 'email' => strtolower($name).'@permission.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
        $actor->roles()->attach(Role::where('name', $name)->firstOrFail());
        $actors[$name] = $actor->fresh();
    }
    $actors['Inactive Warehouse'] = $actors['Warehouse']->replicate();
    $actors['Inactive Warehouse']->setRelation('roles', $actors['Warehouse']->roles);
    $actors['Inactive Warehouse']->is_active = false;
    $actors['Guest'] = null;
    $check($actors['Warehouse']->hasPermission('a3.manage') && ! $actors['Warehouse']->hasPermission('import.manage'), 'Warehouse fixture has only A3 write permission.');
    foreach (['a3-report.actual-receipt-import.commit', 'a3-report.out-import.commit', 'a3-report.schedule-import.commit', 'a3-report.stock-import.commit',
        'imports.so.commit', 'imports.bom.commit', 'calculation-import.levels.commit', 'calculation-import.opening.commit'] as $name) {
        $route = Route::getRoutes()->getByName($name);
        $check($route !== null, 'Commit route exists: '.$name);
        foreach ($actors as $role => $actor) {
            $request = ImportCommitRequest::create('/', 'POST', ['confirmed' => 1]);
            $request->setRouteResolver(fn () => $route);
            $request->setUserResolver(fn () => $actor);
            $expected = $role === 'Admin' || ($role === 'Warehouse' && str_starts_with($name, 'a3-report.'));
            $check($request->authorize() === $expected, 'Permission isolation: '.$role.' / '.$name);
            $check($request->rules()['confirmed'] === ['accepted'], 'Confirmation remains mandatory: '.$name);
        }
    }
    echo 'Import commit permissions: '.$checks." checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    exit(1);
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }rmdir($temp);
}
