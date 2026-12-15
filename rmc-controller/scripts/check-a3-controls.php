<?php

use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3DashboardService;
use App\Services\A3ReportService;
use App\Services\AuditLogService;
use App\Services\ImportCalculationService;
use App\Services\PlanningLockService;
use App\Services\WorkspaceNotification;
use App\Services\WorkspaceNotificationService;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
    $calculation = new class extends ImportCalculationService {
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
    $response = $http();
    $check($response->getStatusCode() === 200, 'Report renders.');
    preg_match_all('/data-control="([^"]+)"/', $response->getContent(), $matches);
    $check(count($matches[1]) === 9, 'Default displays all nine controls.');
    foreach ([['plan_use'], ['actual_out'], ['actual_out', 'plan_use'], ['actual_stock']] as $selected) {
        $response = $http(['controls' => $selected, 'warehouse' => $warehouse->id]);
        $check($response->getStatusCode() === 200, 'Selected controls render.');
        $html = $response->getContent();
        preg_match_all('/data-control="([^"]+)"/', $html, $matches);
        $actual = $matches[1]; sort($actual); $expected = $selected; sort($expected);
        $check($actual === $expected, 'Only selected rows are rendered.');
        $check(str_contains($html, 'rowspan="'.count($selected).'"'), 'Identity rowspan matches visible controls.');
        $view = $response->original->getData();
        parse_str(parse_url($view['rangeRows']->url(2), PHP_URL_QUERY), $query);
        $check($query['controls'] === $selected, 'Pagination retains controls.');
        $check(str_contains($html, 'controls%5B0%5D='), 'Editing actions retain controls.');
    }
    foreach ([['plan_use'], ['actual_out', 'plan_use'], []] as $selected) {
        $response = $http(['filters' => json_encode(['control' => $selected, 'part_no_erp' => ['DASHBOARD']])]);
        $check($response->getStatusCode() === 200, 'Shared column filter renders.');
        preg_match_all('/data-control="([^"]+)"/', $response->getContent(), $matches);
        $actual = $matches[1]; sort($actual); $expected = $selected; sort($expected);
        $check($actual === $expected, 'Shared filter supports selections and deselecting all.');
        $view = $response->original->getData();
        $check($view['columnFilters']['control'] === $selected &&
            count(collect($view['columnOptions'])->firstWhere('field', 'control')['options']) === 9 &&
            str_contains($response->getContent(), 'data-column-filter-field="control"') &&
            ! str_contains($response->getContent(), 'a3-controls-popover'),
            'Control uses the same filter component as Part No ERP.');
    }
    $check($http(['filters' => json_encode(['control' => ['unknown']])])->getStatusCode() === 422,
        'Shared control filter rejects unknown options.');
    foreach (['plan_use', ['unknown'], ['plan_use', 'plan_use'], ['']] as $invalid) {
        $check($http(['controls' => $invalid])->getStatusCode() === 422, 'Invalid controls rejected.');
    }
    $check($http(['controls' => []])->getStatusCode() === 200, 'Empty selection shows all controls.');
    $controller = app(\App\Http\Controllers\A3ReportController::class);
    $method = new ReflectionMethod($controller, 'dateFilters');
    $request = Request::create('/a3-report?controls[]=plan_use&controls[]=actual_out', 'POST');
    $check($method->invoke($controller, $request)['controls'] === ['plan_use', 'actual_out'],
        'Post-save redirect retains control selection.');
    echo 'Passed '.$checks." isolated A3 control filter checks.\n";
} finally {
    CarbonImmutable::setTestNow();
    auth()->guard('web')->forgetUser();
}