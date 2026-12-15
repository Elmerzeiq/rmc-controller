<?php

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\BomReference;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\Permission;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use App\Models\Unit;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BomConversionService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\MaterialAccumulationService;
use App\Services\PlanningLockService;
use App\Services\PlanningPeriodService;
use App\Services\SalesOrderDataService;
use App\Services\SalesOrderManualService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// Integration checks never connect to the operational database.
require dirname(__DIR__).'/vendor/autoload.php';
require_once __DIR__.'/checks/input-fixtures.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null, 'session.driver' => 'array', 'cache.default' => 'array', 'logging.default' => 'null']);
DB::purge('sqlite');
$app->instance('env', 'testing');
$app->instance(PlanningLockService::class, new class extends PlanningLockService
{
    public function masters(callable $callback): mixed
    {
        return $callback();
    }
});
$temp = sys_get_temp_dir().'/rmc-plan-check-'.bin2hex(random_bytes(8));
mkdir($temp);
config(['filesystems.disks.local.root' => $temp]);
Storage::forgetDisk('local');
$checks = 0;
$fixture = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$reject = function (callable $action, string $message) use ($check) {
    try {
        $action();
    } catch (ValidationException $e) {
        $check(true, $message);

        return;
    }
    throw new RuntimeException($message);
};
$workbook = function (array $headers, array $rows) use ($temp, &$fixture) {
    $path = $temp.'/fixture-'.++$fixture.'.xlsx';
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([$headers, ...$rows], null, 'A1', true);
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};
try {
    Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    app(RolePermissionSeeder::class)->run();
    $user = User::create(['name' => 'Optional price', 'email' => 'price@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->guard('web')->setUser($user->fresh());
    $master = app(BomMasterService::class);
    $manager = app(BomManagementService::class);
    $imports = app(ImportService::class);
    $fields = completeBomFixture(['part_no_fg_erp' => 'OPTIONAL-FG', 'part_no_erp' => 'OPTIONAL-MAT']);
    $request = new class extends \App\Http\Requests\BomRequest { public function normalize() { $this->prepareForValidation(); } };
    foreach ([null, '', '   ', '0', '1234.56'] as $price) {
        $data = [...$fields, 'price' => $price];
        $request->initialize([], $data); $request->setMethod('POST'); $request->normalize();
        $check(\Illuminate\Support\Facades\Validator::make($request->all(), $request->rules())->passes(), 'HTTP accepts optional price and valid numeric price.');
        $expected = trim((string) $price) === '' ? null : bcadd($price, '0', 6);
        $check($master->values($data)['price'] === $expected, 'Service preserves NULL and zero distinctly.');
    }
    $without = $fields; unset($without['price']);
    $check($master->values($without)['price'] === null, 'Missing price is optional.');
    $item = $manager->save($without, $master->revision());
    $check($item->price === null, 'Manual save stores NULL price.');
    $priced = $manager->save([...$fields, 'bom_id' => $item->id, 'price' => '12.5'], $master->revision());
    $cleared = $manager->save([...$fields, 'bom_id' => $priced->id, 'price' => null], $master->revision());
    $check($cleared->price === null, 'Editing allows clearing price.');
    foreach (['-1', 'invalid', '12.1234567'] as $bad) {
        $reject(fn () => $master->values([...$fields, 'price' => $bad]), 'Invalid supplied prices remain rejected.');
    }
    $columns = ExcelHeaderMapper::bomInputFields();
    foreach ([null, '0', '12.5'] as $index => $price) {
        $values = [...$fields, 'part_no_fg_erp' => 'IMPORT-FG-'.$index, 'part_no_erp' => 'IMPORT-MAT-'.$index, 'price' => $price];
        $path = $workbook(array_keys($columns), [array_map(fn ($field) => $values[$field] ?? null, array_values($columns))]);
        $batch = $imports->preview('BOM', [], $path);
        $check($batch->status === 'preview', 'BOM preview accepts empty or valid price.');
        $imports->commit($batch);
        $expected = $price === null ? null : bcadd($price, '0', 6);
        $check(BomMaster::currentMaster()->where('part_no_erp', $values['part_no_erp'])->firstOrFail()->price === $expected, 'BOM commit stores optional price correctly.');
    }
    $noPrice = array_filter($columns, fn ($field) => $field !== 'price');
    $values = [...$fields, 'part_no_fg_erp' => 'NO-PRICE-FG', 'part_no_erp' => 'NO-PRICE-MAT'];
    $path = $workbook(array_keys($noPrice), [array_map(fn ($field) => $values[$field] ?? null, array_values($noPrice))]);
    $batch = $imports->preview('BOM', [], $path);
    $check($batch->status === 'preview' && $batch->rows()->first()->normalized_values['price'] === null, 'HARGA column can be omitted.');
    $imports->commit($batch);
    $check(BomMaster::currentMaster()->where('part_no_erp', 'NO-PRICE-MAT')->firstOrFail()->price === null, 'Missing price column commits as NULL.');
    $missingRequired = array_filter($noPrice, fn ($field) => $field !== 'use');
    $reject(fn () => $imports->preview('BOM', [], $workbook(array_keys($missingRequired), [array_map(fn ($field) => $values[$field] ?? null, array_values($missingRequired))])), 'Other required columns remain mandatory.');
    $kernel = $app->make(HttpKernel::class);
    foreach (['/bom/create', '/bom/'.$cleared->id.'/edit'] as $uri) {
        auth()->guard('web')->setUser($user->fresh());
        $response = $kernel->handle(Request::create($uri, 'GET'));
        $dom = new DOMDocument; @$dom->loadHTML($response->getContent());
        $check($response->getStatusCode() === 200 && (new DOMXPath($dom))->query('//input[@name="price" and @required]')->length === 0, 'BOM forms do not require price.');
    }
    echo 'Passed '.$checks." isolated optional BOM price checks.\n";
} finally {
    auth()->guard('web')->forgetUser();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($temp);
}
