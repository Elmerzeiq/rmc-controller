<?php

use App\Models\A3Report;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\User;
use App\Services\A3ReportService;
use App\Services\AuditLogService;
use App\Services\ImportCalculationService;
use App\Services\PlanningLockService;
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
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Fresh migrations must succeed.');
    $check(PlanningState::count() === 1, 'A3 uses the single active planning state.');

    $user = User::create([
        'name' => 'A3 check',
        'email' => 'a3-check@example.invalid',
        'password' => bin2hex(random_bytes(20)),
        'is_active' => true,
    ]);
    auth()->guard('web')->setUser($user);
    PlanningPeriod::create(['month' => '2027-01-01']);
    PlanningPeriod::create(['month' => '2027-02-01']);
    $key = hash('sha256', json_encode(['MAT-1', 'KG'], JSON_THROW_ON_ERROR));

    $calculation = new class extends ImportCalculationService
    {
        public function __construct() {}

        public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null): Collection
        {
            return collect([[
                'material_key' => hash('sha256', json_encode(['MAT-1', 'KG'], JSON_THROW_ON_ERROR)),
                'part_no_erp' => 'MAT-1',
                'unit' => 'KG',
                'snp' => '1.000000',
                'metadata' => ['part_name' => ['Material 1'], 'part_no_old' => ['OLD-1']],
                'fg_count' => 2,
                'forecast' => '7.000000',
            ]]);
        }
    };
    $audit = app(AuditLogService::class);
    $service = new A3ReportService($calculation, $audit);
    $jan = PlanningPeriod::whereDate('month', '2027-01-01')->firstOrFail();
    $feb = PlanningPeriod::whereDate('month', '2027-02-01')->firstOrFail();
    $january = $service->report($jan);
    $row = $january['rows']->first();
    $check($row['line']->beginning_stock === null && $row['can_set_beginning'],
        'The first A3 report requires a manual beginning stock.');
    $check(count($january['dates']) === 21, 'A3 dates exclude Saturdays and Sundays.');
    $planTotal = '0.000000';
    foreach ($row['daily'] as $day) {
        $planTotal = bcadd($planTotal, $day['plan_use'], 6);
    }
    $check($planTotal === '7.000000', 'Daily Plan Use allocation sums exactly to Forecast Usage.');
    $report = A3Report::whereDate('month', '2027-01-01')->firstOrFail();
    $revision = $report->revision;
    $planningRevision = PlanningState::current()->revision;
    $service->saveMaterialSettings($report, [
        'revision' => $revision,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'address' => 'R1',
        'minimum_stock' => '4',
        'maximum_stock' => '20',
        'beginning_stock' => '5',
    ]);
    $report = $report->fresh();
    $revision = $report->revision;
    $service->saveDailyValue($report, [
        'revision' => $revision,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-04',
        'type' => 'schedule_receipt',
        'quantity' => '10',
    ]);
    $report = $report->fresh();
    $service->saveDailyValue($report, [
        'revision' => $report->revision,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-04',
        'type' => 'actual_receipt',
        'quantity' => '2',
    ]);
    $january = $service->report($jan);
    $row = $january['rows']->first();
    $check($row['daily']['2027-01-04']['actual_receipt'] === '2.000000' &&
        $row['daily']['2027-01-04']['actual_stock'] === '7.000000',
        'A3 actual receipts are recorded and included directly in stock calculations.');
    $report = $report->fresh();
    $revisionBeforeRejectedOut = $report->revision;
    $reject(fn () => $service->saveDailyValue($report, [
        'revision' => $report->revision,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-05',
        'type' => 'actual_out',
        'quantity' => '11',
    ]), 'Actual Out that makes stock negative must be rejected.');
    $check($report->fresh()->revision === $revisionBeforeRejectedOut, 'Rejected actual transactions roll back atomically.');
    $service->saveDailyValue($report->fresh(), [
        'revision' => $revisionBeforeRejectedOut,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-05',
        'type' => 'actual_out',
        'quantity' => '1',
    ]);
    $february = $service->report($feb);
    $februaryLine = $february['rows']->first()['line'];
    $check($februaryLine->beginning_stock === '6.000000', 'Following month begins at the previous actual stock.');
    $check($februaryLine->address === 'R1' && $februaryLine->minimum_stock === '4.000000' &&
        $februaryLine->maximum_stock === '20.000000', 'Material settings carry forward into a new monthly report.');

    $report = $report->fresh();
    $service->saveDailyValue($report, [
        'revision' => $report->revision,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-05',
        'type' => 'actual_out',
        'quantity' => '2',
    ]);
    $check(
        $february['rows']->first()['line']->fresh()->beginning_stock === '5.000000',
        'Updating an earlier month rolls the change into the following month.',
    );

    $report = $report->fresh();
    $service->storeHoliday($report, [
        'revision' => $report->revision,
        'planning_revision' => $planningRevision,
        'date' => '2027-01-06',
        'name' => 'Custom holiday',
    ]);
    $updated = $service->report($jan);
    $check(! in_array('2027-01-06', array_map(fn ($date) => $date->format('Y-m-d'), $updated['dates']), true),
        'Custom holidays are excluded from the A3 calendar.');
    $planTotal = '0.000000';
    foreach ($updated['rows']->first()['daily'] as $day) {
        $planTotal = bcadd($planTotal, $day['plan_use'], 6);
    }
    $check($planTotal === '7.000000', 'Plan Use remains exact after a custom holiday is added.');
    $stale = A3Report::whereDate('month', '2027-01-01')->firstOrFail();
    $reject(fn () => $service->saveDailyValue($stale, [
        'revision' => $stale->revision - 1,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-07',
        'type' => 'schedule_receipt',
        'quantity' => '1',
    ]), 'Stale A3 revisions cannot overwrite a report.');

    app(RolePermissionSeeder::class)->run();
    $user->roles()->attach(Role::where('name', 'Admin')->firstOrFail());
    $user = $user->fresh();
    auth()->guard('web')->setUser($user);
    $app->instance(ImportCalculationService::class, $calculation);
    $app->instance(A3ReportService::class, $service);
    $kernel = $app->make(HttpKernel::class);
    $cookies = [];
    $http = function (string $method, string $uri, array $payload = []) use ($kernel, &$cookies) {
        $response = $kernel->handle(Request::create(
            $uri,
            $method,
            $payload,
            $cookies,
            [],
            ['HTTP_ACCEPT' => 'application/json'],
        ));
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $page = $http('GET', '/a3-report?period='.$jan->id);
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'Schedule Receipt') &&
        str_contains($page->getContent(), 'Actual Stock'), 'A3 report page renders the daily control table.');
    $report = A3Report::whereDate('month', '2027-01-01')->firstOrFail();
    $line = $report->lines()->where('material_key', $key)->firstOrFail();
    $write = $http('POST', '/a3-report/'.$report->id.'/daily-values', [
        'revision' => $report->revision,
        'planning_revision' => PlanningState::current()->revision,
        'line_id' => $line->id,
        'date' => '2027-01-07',
        'type' => 'actual_receipt',
        'quantity' => '1',
    ]);
    $check($write->getStatusCode() === 302 && $line->dailyValues()->whereDate('date', '2027-01-07')->exists(),
        'Authorized A3 form submissions persist daily actuals.');
    $viewer = User::create([
        'name' => 'A3 viewer',
        'email' => 'a3-viewer@example.invalid',
        'password' => bin2hex(random_bytes(20)),
        'is_active' => true,
    ]);
    $viewer->roles()->attach(Role::where('name', 'Viewer')->firstOrFail());
    auth()->guard('web')->setUser($viewer->fresh());
    $report = $report->fresh();
    $forbidden = $http('POST', '/a3-report/'.$report->id.'/daily-values', [
        'revision' => $report->revision,
        'planning_revision' => PlanningState::current()->revision,
        'line_id' => $line->id,
        'date' => '2027-01-08',
        'type' => 'actual_out',
        'quantity' => '1',
    ]);
    $check($http('GET', '/a3-report?period='.$jan->id)->getStatusCode() === 200 &&
        $forbidden->getStatusCode() === 403, 'A3 permissions allow viewer access but deny transaction writes.');

    echo 'Passed '.$checks." isolated A3 report checks.\n";
} finally {
    auth()->guard('web')->forgetUser();
}
