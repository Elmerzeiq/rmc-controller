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
    foreach ([$warehouse->id => '40.4', $second->id => '200'] as $id => $stock) {
        DB::table('a3_warehouse_stocks')->insert([
            'a3_report_line_id' => $line->id, 'warehouse_id' => $id, 'beginning_stock' => $stock,
        ]);
    }
    PlanningPeriod::create(['month' => '2027-01-01']);
    $calculation = new class extends ImportCalculationService {
        public function __construct() {}
        public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
        {
            return collect([['material_key' => hash('sha256', 'DASHBOARD'), 'source' => 'IMPORT', 'metadata' => []]]);
        }
    };
    $app->instance(ImportCalculationService::class, $calculation);
    $dashboard = app(A3DashboardService::class);
    $row = $dashboard->rows(collect([['line' => $line]]), $warehouse->id)->first();
    $check($row['on_hand'] === '40.400000' && $row['status'] === 'Sudah mencapai MIN' &&
        $row['day_life'] === '4.040000', 'Selected stock, MIN status, and Day Life use only the selected warehouse.');
    $check($dashboard->rows(collect([['line' => $line]]), $missing->id)->first()['on_hand'] === null,
        'Missing beginning stock is not reported as zero.');
    $check($dashboard->rows(collect([['line' => $line]]))->first()['on_hand'] === null,
        'Global totals still detect incomplete stock in another active warehouse.');
    DB::table('a3_warehouse_stocks')->insert([
        'a3_report_line_id' => $line->id, 'warehouse_id' => $missing->id, 'beginning_stock' => '0',
    ]);
    $check($dashboard->rows(collect([['line' => $line]]))->first()['on_hand'] === '240.400000',
        'All warehouses sums all stock.');

    $user = User::create(['name' => 'Dashboard', 'email' => 'dashboard@example.invalid',
        'password' => bin2hex(random_bytes(20)), 'is_active' => true]);
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    $kernel = $app->make(HttpKernel::class);
    $http = function (array $parameters = []) use ($kernel, &$user) {
        auth()->guard('web')->setUser($user->fresh());
        return $kernel->handle(Request::create('/dashboard-a3', 'GET', $parameters, [], [],
            ['HTTP_ACCEPT' => 'application/json']));
    };
    $response = $http(['warehouse' => $warehouse->id, 'q' => 'DASHBOARD']);
    $check($response->getStatusCode() === 200, 'Dashboard renders.');
    $data = $response->original->getData();
    $dom = new DOMDocument;
    @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$response->getContent());
    $xpath = new DOMXPath($dom);
    $check($data['warehouseId'] === $warehouse->id && $data['dashboardRows']->first()['on_hand'] === '40.400000' &&
        trim($xpath->evaluate("string(//tr[td[1]='DASHBOARD']/td[6])")) === '40' &&
        str_contains($data['materials']->url(2), 'warehouse='.$warehouse->id),
        'Dashboard displays On Hand as a whole number while retaining precise data.');
    $check($http()->original->getData()['dashboardRows']->first()['on_hand'] === '240.400000',
        'Admin defaults to all warehouses.');
    $check($http(['warehouse' => 999999])->getStatusCode() === 422, 'Unknown warehouse is rejected.');
    $second->update(['is_active' => false]);
    $check($http(['warehouse' => $second->id])->getStatusCode() === 404, 'Inactive selection is rejected.');
    $user->roles()->sync([Role::where('name', 'Warehouse')->firstOrFail()->id]);
    $user->update(['warehouse_id' => $warehouse->id]);
    $response = $http();
    $check($response->getStatusCode() === 200 &&
        $response->original->getData()['dashboardRows']->first()['on_hand'] === '40.400000' &&
        ! str_contains($response->getContent(), '<select id="dashboard-warehouse"'),
        'Warehouse user is automatically scoped and cannot select another warehouse.');
    $check($http(['warehouse' => $second->id])->getStatusCode() === 403, 'Warehouse URL tampering is denied.');
    $user->update(['warehouse_id' => null]);
    $check($http()->getStatusCode() === 403, 'Warehouse account without assignment is denied.');
    echo 'Passed '.$checks." isolated A3 dashboard checks.\n";
} finally {
    CarbonImmutable::setTestNow();
    auth()->guard('web')->forgetUser();
}