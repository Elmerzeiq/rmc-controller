<?php

use App\Models\A3Report;
use App\Models\PlanningPeriod;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3ReportExportService;
use App\Services\A3ReportService;
use App\Services\AuditLogService;
use App\Services\ImportCalculationService;
use App\Services\PlanningLockService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\StreamedResponse;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
config([
    'database.default' => 'sqlite',
    'database.connections.sqlite.database' => ':memory:',
    'database.connections.sqlite.url' => null,
    'session.driver' => 'array',
    'cache.default' => 'array',
    'logging.default' => 'null',
]);
DB::purge('sqlite');
$app->instance('env', 'testing');
$app->instance(PlanningLockService::class, new class extends PlanningLockService
{
    public function masters(callable $callback): mixed
    {
        return $callback();
    }
});

$checks = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$reject = function (callable $action, string $message) use ($check) {
    try {
        $action();
    } catch (ValidationException) {
        $check(true, $message);

        return;
    }
    throw new RuntimeException($message);
};

try {
    Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    app(RolePermissionSeeder::class)->run();
    CarbonImmutable::setTestNow('2027-01-05');
    $warehouse = Warehouse::where('code', 'UTAMA')->firstOrFail();
    $second = Warehouse::create(['code' => 'SECOND', 'name' => 'Second', 'is_active' => true]);
    $missing = Warehouse::create(['code' => 'MISSING', 'name' => 'Missing', 'is_active' => true]);
    $report = A3Report::create(['month' => '2027-01-01']);
    $key = hash('sha256', 'DASHBOARD');
    DB::table('a3_report_lines')->insert([
        'a3_report_id' => $report->id, 'material_key' => $key, 'part_no_erp' => 'DASHBOARD',
        'unit' => 'KG', 'forecast_usage' => '210', 'minimum_stock' => '50',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $line = $report->lines()->firstOrFail();
    foreach ([$warehouse->id => '40', $second->id => '200'] as $id => $stock) {
        DB::table('a3_warehouse_stocks')->insert([
            'a3_report_line_id' => $line->id, 'warehouse_id' => $id, 'beginning_stock' => $stock,
        ]);
    }
    PlanningPeriod::create(['month' => '2027-01-01']);
    $calculation = new class extends ImportCalculationService
    {
        public function __construct() {}

        public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
        {
            return collect([['material_key' => hash('sha256', 'DASHBOARD'), 'source' => 'IMPORT', 'metadata' => [], 'part_no_erp' => 'DASHBOARD', 'unit' => 'KG', 'snp' => '1', 'forecast' => '210', 'fg_count' => 1]]);
        }
    };
    $app->instance(ImportCalculationService::class, $calculation);
    $app->instance(A3ReportService::class, new A3ReportService($calculation, app(AuditLogService::class)));
    $user = User::create(['name' => 'Control check', 'email' => 'controls@example.invalid',
        'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    $kernel = $app->make(HttpKernel::class);
    $http = function (array $params = []) use ($kernel, $user) {
        auth()->guard('web')->setUser($user->fresh());

        return $kernel->handle(Request::create('/a3-report', 'GET', $params, [], [],
            ['HTTP_ACCEPT' => 'application/json']));
    };
    $calculation = new class extends ImportCalculationService
    {
        public function __construct() {}

        public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
        {
            return collect(range(0, 20))->map(fn ($i) => [
                'material_key' => $i === 0 ? hash('sha256', 'DASHBOARD') : hash('sha256', 'EXPORT-'.$i),
                'source' => $i === 20 ? 'LOCAL' : 'IMPORT', 'metadata' => ['part_no_old' => ['000-OLD']],
                'part_no_erp' => $i === 0 ? 'DASHBOARD' : sprintf('EXPORT-%02d', $i),
                'unit' => 'KG', 'snp' => '1', 'forecast' => '210', 'fg_count' => 1,
            ])->filter(fn ($row) => $source === null || $row['source'] === $source)->values();
        }
    };
    $app->instance(ImportCalculationService::class, $calculation);
    $app->instance(A3ReportService::class, new A3ReportService($calculation, app(AuditLogService::class)));
    DB::table('a3_daily_values')->insert([
        ['a3_report_line_id' => $line->id, 'warehouse_id' => $warehouse->id, 'type' => 'actual_receipt', 'date' => '2027-01-05', 'quantity' => '5.25'],
        ['a3_report_line_id' => $line->id, 'warehouse_id' => $warehouse->id, 'type' => 'actual_out', 'date' => '2027-01-05', 'quantity' => '2.5'],
    ]);
    $tempFile = sys_get_temp_dir().'/a3-export-check-'.bin2hex(random_bytes(8)).'.xlsx';
    $export = function (array $params = []) use ($kernel, $user, $warehouse) {
        auth()->guard('web')->setUser($user->fresh());

        return $kernel->handle(Request::create('/a3-report/export', 'GET', $params + [
            'date_from' => '2027-01-04', 'date_to' => '2027-01-05', 'warehouse' => $warehouse->id,
        ], [], [], ['HTTP_ACCEPT' => 'application/json']));
    };
    $load = function ($response) use ($tempFile, $check) {
        $check($response->getStatusCode() === 200 && $response instanceof StreamedResponse, 'Export responds with a streamed workbook.');
        ob_start();
        $response->sendContent();
        $binary = ob_get_clean();
        $check(str_starts_with($binary, 'PK'), 'Export contains an XLSX archive.');
        file_put_contents($tempFile, $binary);

        return IOFactory::load($tempFile);
    };
    try {
        $response = $export(['per_page' => 10, 'page' => 2]);
        $check(str_contains($response->headers->get('Content-Disposition'), '.xlsx'), 'Download has an Excel filename.');
        $book = $load($response);
        $sheet = $book->getSheet(0);
        $check($sheet->getHighestDataRow() === 185, 'Export includes all 20 IMPORT materials across pages, with nine controls each.');
        $check($sheet->getCell('O5')->getValue() === '2027-01-04' && $sheet->getCell('P5')->getValue() === '2027-01-05' &&
            $sheet->getHighestDataColumn() === 'P', 'Only selected date columns are exported.');
        $check($sheet->getCell('C6')->getValue() === 'DASHBOARD' && $sheet->getCell('D6')->getValue() === '000-OLD' &&
            $sheet->getCell('D6')->getDataType() === 's', 'Material identity and leading zeros remain text.');
        $check((float) $sheet->getCell('K6')->getValue() === 40.0 && $sheet->getCell('P14')->getValue() === 42.75 &&
            $sheet->getCell('P14')->getDataType() === 'n' &&
            $sheet->getStyle('P14')->getNumberFormat()->getFormatCode() === '#,##0',
            'Selected warehouse stock and actual movements retain precision and display as whole numbers.');
        $check($sheet->getFreezePane() === 'N6' && in_array('C6:C14', $sheet->getMergeCells(), true), 'Headers and material identity remain readable in Excel.');
        $book->disconnectWorksheets();
        $page = $http(['date_from' => '2027-01-04', 'date_to' => '2027-01-05', 'warehouse' => $warehouse->id]);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$page->getContent());
        $xpath = new DOMXPath($dom);
        $check(trim($xpath->evaluate('string(//button[@data-type="actual_receipt" and @data-date="2027-01-05"])')) === '5' &&
            trim($xpath->evaluate('string(//button[@data-type="actual_out" and @data-date="2027-01-05"])')) === '3',
            'A3 Report rounds all displayed daily quantities to whole numbers.');
        $params = ['filters' => json_encode(['part_no_erp' => ['DASHBOARD'], 'control' => ['actual_out']])];
        $book = $load($export($params));
        $sheet = $book->getSheet(0);
        $check($sheet->getHighestDataRow() === 6 && $sheet->getCell('M6')->getValue() === 'Actual Out' &&
            $sheet->getCell('P6')->getValue() === 2.5 &&
            $sheet->getStyle('P6')->getNumberFormat()->getFormatCode() === '#,##0',
            'Part No ERP and Control filters are applied to export with whole-number formatting.');
        $book->disconnectWorksheets();
        $book = $load($export(['filters' => json_encode(['control' => ['plan_use', 'simulated_stock']])]));
        $check($book->getSheet(0)->getStyle('P6')->getNumberFormat()->getFormatCode() === '#,##0', 'Plan Use displays whole numbers.');
        $book->disconnectWorksheets();
        $book = $load($export(['source' => 'LOCAL']));
        $check($book->getSheet(0)->getHighestDataRow() === 14 && $book->getSheet(0)->getCell('G6')->getValue() === 'LOCAL', 'SOURCE filter applies.');
        $book->disconnectWorksheets();
        $book = $load($export(['filters' => json_encode(['part_no_erp' => []])]));
        $check($book->getSheet(0)->getHighestDataRow() === 5, 'Empty material selection exports headers without unrelated data.');
        $book->disconnectWorksheets();
        $book = $load($export(['filters' => json_encode(['control' => []])]));
        $check($book->getSheet(0)->getHighestDataRow() === 5, 'Empty Control selection exports no material rows.');
        $book->disconnectWorksheets();
        PlanningPeriod::create(['month' => '2027-02-01']);
        $book = $load($export(['date_to' => '2027-02-02', 'controls' => ['actual_out']]));
        $check($book->getSheetNames() === ['2027-01', '2027-02'] && $book->getSheet(1)->getCell('O5')->getValue() === '2027-02-01',
            'Cross-month selection creates one correctly dated sheet per month.');
        $book->disconnectWorksheets();
        $check($export(['filters' => json_encode(['control' => ['unknown']])])->getStatusCode() === 422, 'Invalid control is rejected.');
        $check($export(['date_from' => '2027-01-06', 'date_to' => '2027-01-04'])->getStatusCode() === 422, 'Invalid date range is rejected.');
        $book = $load($export(['source' => '']));
        $check($book->getSheet(0)->getHighestDataRow() === 194, 'All SOURCE values include LOCAL and IMPORT.');
        $book->disconnectWorksheets();
        $emptyResponse = app(A3ReportExportService::class)->download(collect(), [], null, 'Semua gudang', null, null, null);
        $book = $load($emptyResponse);
        $check($book->getSheetCount() === 1 && $book->getSheet(0)->getCell('A1')->getValue() === 'Tidak ada laporan A3 pada rentang terpilih.', 'No periods still produces a readable workbook.');
        $book->disconnectWorksheets();
        $page = $http(['filters' => json_encode(['part_no_erp' => ['DASHBOARD'], 'control' => ['actual_out']]), 'warehouse' => $warehouse->id]);
        $dom = new DOMDocument;
        @$dom->loadHTML($page->getContent());
        $node = (new DOMXPath($dom))->query('//a[@data-a3-export]')->item(0);
        parse_str(parse_url($node->getAttribute('href'), PHP_URL_QUERY), $linkQuery);
        $check(json_decode($linkQuery['filters'], true)['control'] === ['actual_out'] && (int) $linkQuery['warehouse'] === $warehouse->id &&
            ! isset($linkQuery['page']), 'Download button retains active filters and drops pagination.');
        $user->roles()->sync([Role::where('name', 'Warehouse')->firstOrFail()->id]);
        $user->update(['warehouse_id' => $warehouse->id]);
        $check($export(['warehouse' => $second->id])->getStatusCode() === 403, 'Warehouse cannot export another warehouse.');
        $book = $load($export(['warehouse' => '', 'filters' => json_encode(['part_no_erp' => ['DASHBOARD'], 'control' => ['actual_stock']])]));
        $check((float) $book->getSheet(0)->getCell('K6')->getValue() === 40.0, 'Warehouse account without query selection stays scoped.');
        $book->disconnectWorksheets();
        $user->roles()->detach();
        $check($export()->getStatusCode() === 403, 'Export requires A3 view permission.');
        echo 'Passed '.$checks." isolated A3 Excel export checks.\n";
    } finally {
        if (is_file($tempFile)) {
            unlink($tempFile);
        }
    }
} finally {
    CarbonImmutable::setTestNow();
    auth()->guard('web')->forgetUser();
}
