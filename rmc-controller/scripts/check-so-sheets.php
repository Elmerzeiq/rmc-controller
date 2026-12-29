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
    $user = User::create(['name' => 'Sheet check', 'email' => 'sheets@example.invalid', 'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    auth()->guard('web')->setUser($user->fresh());
    $master = app(BomMasterService::class);
    app(BomManagementService::class)->save(completeBomFixture(['part_no_fg_erp' => 'SHEET-FG']), $master->revision());
    $headers = [...array_keys(ExcelHeaderMapper::SO), 'Jan-27'];
    $identity = ['001', 'Customer', 'Destination', 'Model', 'M1', 'Part', 'SHEET-FG'];
    $make = function (array $sheets, string $format = 'Xlsx') use ($temp, &$fixture) {
        $book = new Spreadsheet;
        foreach ($sheets as $index => $spec) {
            $sheet = $index === 0 ? $book->getActiveSheet() : $book->createSheet();
            $sheet->setTitle($spec['name']);
            $sheet->fromArray($spec['rows'], null, 'A1', true);
        }
        $path = $temp.'/sheets-'.++$fixture.'.'.($format === 'Xls' ? 'xls' : 'xlsx');
        IOFactory::createWriter($book, $format)->save($path);
        $book->disconnectWorksheets();
        return $path;
    };
    $reader = app(\App\Services\WorkbookService::class);
    $months = ['2027-01-01'];
    foreach (['Xlsx', 'Xls'] as $format) {
        $path = $make([
            ['name' => 'Summary', 'rows' => [['Description', 'Amount'], ['Other', 999]]],
            ['name' => 'Pesanan Januari', 'rows' => [$headers, [...$identity, 10]]],
        ], $format);
        $inspection = $reader->inspectSoSheets($path, $months);
        $check($inspection['recommended'] === 'Pesanan Januari' && ! $inspection['sheets'][0]['matches'] && $inspection['sheets'][1]['matches'], 'SO headers detected outside first sheet: '.$format);
        $book = $reader->readSo($path, $months);
        $check($book['sheet_name'] === 'Pesanan Januari' && count($book['rows']) === 1 && $book['rows'][0]['raw'][7] === 10, 'Read only selected data: '.$format);
        $check($reader->read($path)['headers'] === ['Description', 'Amount'], 'Other imports retain first-sheet behavior.');
        $reject(fn () => $reader->readSo($path, $months, 'Summary'), 'Unrelated sheet cannot be selected.');
        $reject(fn () => $reader->readSo($path, $months, 'Unknown'), 'Unknown sheet rejected.');
    }
    $path = $make([
        ['name' => 'Summary', 'rows' => [['Description'], ['Other']]],
        ['name' => 'SO A', 'rows' => [$headers, [...$identity, 10]]],
        ['name' => 'SO B', 'rows' => [$headers, [...$identity, 25]]],
    ]);
    $check($reader->inspectSoSheets($path, $months)['recommended'] === null, 'Multiple matching sheets require a choice.');
    $reject(fn () => $reader->readSo($path, $months), 'No silent first-match selection.');
    $check($reader->readSo($path, $months, 'SO B')['rows'][0]['raw'][7] === 25, 'Explicit selection respected.');
    $before = ImportBatch::count();
    $service = app(ImportService::class);
    $options = ['mode' => 'upsert', 'base_month' => '2027-01', 'end_month' => '2027-01'];
    $reject(fn () => $service->preview('SO', $options, $path), 'Ambiguous preview rejected before storing batch.');
    $check(ImportBatch::count() === $before, 'Inspection and rejected preview do not create import batches.');
    $batch = $service->preview('SO', $options + ['sheet_name' => 'SO B'], $path);
    $check($batch->status === 'preview' && $batch->summary['sheet_name'] === 'SO B' && $batch->rows->first()->normalized_values['months']['2027-01-01']['quantity'] === '25.000000', 'Preview metadata and quantities use selected sheet.');
    $reprocessed = $service->reprocess($batch);
    $check($reprocessed->summary['sheet_name'] === 'SO B' && $reprocessed->rows->first()->normalized_values['months']['2027-01-01']['quantity'] === '25.000000', 'Reprocess retains selected sheet.');
    $service->commit($batch);
    $duplicate = $service->preview('SO', $options + ['sheet_name' => 'SO B'], $path);
    $check($duplicate->summary['duplicate_detected'] && $duplicate->status === 'invalid', 'Same workbook and same sheet is a duplicate.');
    $other = $service->preview('SO', $options + ['sheet_name' => 'SO A'], $path);
    $check(! $other->summary['duplicate_detected'] && $other->status === 'preview', 'Different sheet in the same workbook can be previewed independently.');
    $kernel = $app->make(HttpKernel::class);
    $http = function (string $uri, array $data = [], bool $upload = true) use ($kernel, $user, $options, $path) {
        auth()->guard('web')->setUser($user->fresh());
        return $kernel->handle(Request::create($uri, 'POST', $options + $data, [], $upload
            ? ['file' => new \Illuminate\Http\UploadedFile($path, 'multi.xlsx', null, null, true)] : [], ['HTTP_ACCEPT' => 'application/json']));
    };
    $inspection = $http('/imports/so/sheets');
    $check($inspection->getStatusCode() === 200 && count($inspection->getData(true)['sheets']) === 3, 'Inspection endpoint lists workbook sheets.');
    $check($http('/imports/so/sheets', [], false)->getStatusCode() === 422, 'Inspection validates uploaded file.');
    $check($http('/imports/so/preview', ['sheet_name' => 'SO A'])->getStatusCode() === 302, 'HTTP preview accepts selected sheet.');
    $check($http('/imports/so/preview', ['sheet_name' => 'Unknown'])->getStatusCode() === 422, 'HTTP preview rejects unknown sheet.');
    $response = $kernel->handle(Request::create('/imports/so/'.$other->id, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']));
    $check($response->getStatusCode() === 200 && str_contains($response->getContent(), 'Sheet sumber:') && str_contains($response->getContent(), 'SO A'), 'Preview shows source sheet name.');
    $user->roles()->sync([Role::where('name', 'Viewer')->firstOrFail()->id]);
    $check($http('/imports/so/sheets')->getStatusCode() === 403, 'Inspection obeys import permissions.');
    $bad = $make([['name' => 'Only summary', 'rows' => [['Description'], ['Other']]]]);
    $reject(fn () => $reader->readSo($bad, $months), 'No compatible sheets rejected with column details.');
    $formulaHeaders = $headers; $formulaHeaders[0] = '=1+1';
    $bad = $make([['name' => 'Formula headers', 'rows' => [$formulaHeaders, [...$identity, 1]]]]);
    $check(! $reader->inspectSoSheets($bad, $months)['sheets'][0]['matches'], 'Formula headers cannot match SO.');
    $empty = $make([['name' => 'Empty SO', 'rows' => [$headers]]]);
    $check(! $reader->inspectSoSheets($empty, $months)['sheets'][0]['matches'], 'Header-only sheets are not recommended.');
    $preferred = $make([
        ['name' => 'Other months', 'rows' => [[...array_keys(ExcelHeaderMapper::SO), 'Feb-27'], [...$identity, 1]]],
        ['name' => 'Selected month', 'rows' => [$headers, [...$identity, 2]]],
    ]);
    $check($reader->inspectSoSheets($preferred, $months)['recommended'] === 'Selected month', 'Matching forecast period is preferred.');
    $legacyPath = $make([
        ['name' => 'Original first SO', 'rows' => [$headers, [...$identity, 10]]],
        ['name' => 'Another SO', 'rows' => [$headers, [...$identity, 99]]],
    ]);
    auth()->guard('web')->setUser($user->fresh());
    $legacy = $service->preview('SO', $options + ['sheet_name' => 'Original first SO'], $legacyPath);
    $summary = $legacy->summary; unset($summary['sheet_name']); $legacy->update(['summary' => $summary]);
    $again = $service->reprocess($legacy);
    $check($again->summary['sheet_name'] === 'Original first SO', 'Legacy reprocess preserves original first sheet.');
    $single = $make([['name' => 'Simple SO', 'rows' => [$headers, [...$identity, 1]]]]);
    $check($reader->readSo($single, $months)['sheet_name'] === 'Simple SO', 'Single-sheet import works without selection.');
    $noDates = $make([['name' => 'Identity only', 'rows' => [array_keys(ExcelHeaderMapper::SO), $identity]]]);
    $check($reader->readSo($noDates, $months)['sheet_name'] === 'Identity only', 'Existing missing-month behavior remains supported.');
    $limits = config('rmc.max_rows'); config(['rmc.max_rows' => 1]);
    $limited = $make([
        ['name' => 'Large unrelated', 'rows' => [['Summary'], ['a'], ['b']]],
        ['name' => 'Small SO', 'rows' => [$headers, [...$identity, 1]]],
    ]);
    $check($reader->readSo($limited, $months)['sheet_name'] === 'Small SO', 'Oversized unrelated sheets do not block valid SO sheet.');
    config(['rmc.max_rows' => $limits]);
    // Cross multiple insert batches and verify IDs, casts, rounding, and upsert history.
    $bulkRows = [];
    for ($i = 0; $i < 5001; $i++) {
        $values = $identity;
        $values[5] = 'BULK-'.$i;
        $bulkRows[] = [...$values, 1.6, 3.2];
    }
    $bulkRows[] = $bulkRows[0]; // An exact duplicate must still count only once.
    $bulkPath = $make([['name' => 'Bulk SO', 'rows' => [
        [...array_keys(ExcelHeaderMapper::SO), 'Jan-27', 'Feb-27'], ...$bulkRows,
    ]]]);
    $bulkOptions = ['mode' => 'upsert', 'base_month' => '2027-01', 'end_month' => '2027-02'];
    DB::enableQueryLog();
    DB::flushQueryLog();
    $bulk = $service->preview('SO', $bulkOptions, $bulkPath);
    $previewInserts = count(array_filter(DB::getQueryLog(), fn ($query) =>
        str_starts_with($query['query'], 'insert into "import_batch_rows"')));
    DB::disableQueryLog();
    DB::flushQueryLog();
    $check($bulk->status === 'preview' && $bulk->rows()->count() === 5002, 'Bulk preview stores every source row.');
    $check($previewInserts === 11, '5002 preview rows use 11 insert queries.');
    $check(is_array($bulk->rows()->firstOrFail()->normalized_values), 'Bulk preview retains JSON casts.');

    DB::enableQueryLog();
    DB::flushQueryLog();
    $service->commit($bulk);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();
    DB::flushQueryLog();
    $orderInserts = count(array_filter($queries, fn ($query) =>
        str_starts_with($query['query'], 'insert into "sales_order_rows"')));
    $quantityInserts = count(array_filter($queries, fn ($query) =>
        str_starts_with($query['query'], 'insert into "sales_order_quantities"')));
    $check($orderInserts === 11 && $quantityInserts === 21, 'Bulk SO and quantities use bounded insert batches.');
    $orders = $bulk->salesOrderRows()->with('quantities')->get();
    $check($orders->count() === 5001, 'Bulk commit groups exact duplicates.');
    $check($orders->every(fn ($order) => $order->quantities->count() === 2), 'Every bulk SO has quantities for both months.');
    $check($orders->every(fn ($order) =>
        $order->quantities->pluck('quantity')->sort()->values()->all() === ['2.000000', '3.000000']),
        'Bulk quantities retain integer rounding and the correct SO IDs.');
    $check($orders->every(fn ($order) => is_array($order->raw_values) && $order->created_at !== null),
        'Bulk SO retains JSON values and timestamps.');
    $oldQuantityIds = SalesOrderQuantity::whereIn('sales_order_row_id', $orders->pluck('id'))->pluck('id');
    $replacementPath = $make([['name' => 'Replace bulk', 'rows' => [
        [...array_keys(ExcelHeaderMapper::SO), 'Jan-27', 'Feb-27'],
        [...array_slice($bulkRows[0], 0, 7), 9, 8],
    ]]]);
    $replacement = $service->preview('SO', $bulkOptions, $replacementPath);
    $service->commit($replacement);
    $check(SalesOrderQuantity::whereIn('id', $oldQuantityIds)->whereNotNull('superseded_at')->count() === 2,
        'Bulk upsert supersedes only matching identity and months.');
    $check($bulk->fresh()->status === 'partially_superseded', 'Bulk upsert preserves the active history of other SOs.');
    $check($replacement->salesOrderRows()->firstOrFail()->quantities()->pluck('quantity')->sort()->values()->all()
        === ['8.000000', '9.000000'], 'Bulk upsert saves replacement quantities.');

    echo 'Passed '.$checks." isolated SO worksheet checks.\n";
} finally {
    auth()->guard('web')->forgetUser();
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($temp);
}
