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
try {
    Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]);
    app(RolePermissionSeeder::class)->run();
    $makeUser = function ($role) {
        $user = User::create([
            'name' => $role, 'email' => strtolower($role).'@overuse.invalid',
            'password' => bin2hex(random_bytes(20)), 'is_active' => true,
        ]);
        $user->roles()->attach(Role::where('name', $role)->firstOrFail());
        return $user;
    };
    $user = $makeUser('Admin');
    $viewer = $makeUser('Viewer');
    $warehouse = Warehouse::where('code', 'UTAMA')->firstOrFail();
    $key = hash('sha256', 'OVERUSE-TEST');
    $report = A3Report::create(['month' => '2027-01-01']);
    DB::table('a3_report_lines')->insert([
        'a3_report_id' => $report->id, 'material_key' => $key,
        'part_no_erp' => 'OVERUSE-TEST', 'unit' => 'KG',
        'forecast_usage' => '1000', 'address' => '5',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $service = app(A3ReportService::class);
    $notifications = app(WorkspaceNotificationService::class);
    CarbonImmutable::setTestNow('2027-01-05 12:00:00');
    $kernel = $app->make(HttpKernel::class);
    $http = function (string $method, string $uri) use ($kernel) {
        return $kernel->handle(Request::create($uri, $method, [], [], [], ['HTTP_ACCEPT' => 'application/json']));
    };
        DB::beginTransaction();
        try {
            $testLine = $report->lines()->where('material_key', $key)->firstOrFail();
            $testDate = '2027-01-05';
            $planUse = $service->planUseForDate($testLine->forecast_usage, $testDate);
            $limit = bcadd($planUse, bcdiv(bcmul($planUse, $testLine->overuseTolerancePercent(), 8), '100', 6), 6);
            $check(bccomp($limit, '0', 6) > 0, 'Warehouse alert fixture has positive Plan Use.');
            $warehouses = collect([$warehouse, Warehouse::create([
                'code' => 'ALERT-SECOND', 'name' => 'Alert Second', 'is_active' => true,
            ])]);
            $warehouseUsers = $warehouses->map(function ($item) {
                $account = User::create([
                    'name' => $item->code, 'email' => strtolower($item->code).'@alert.invalid',
                    'password' => bin2hex(random_bytes(20)), 'is_active' => true, 'warehouse_id' => $item->id,
                ]);
                $account->roles()->attach(Role::where('name', 'Warehouse')->firstOrFail());

                return $account;
            });
            DB::table('notifications')->where('data->kind', 'a3.plan_use.overuse')->delete();
            DB::table('a3_daily_values')->where('a3_report_line_id', $testLine->id)
                ->whereDate('date', $testDate)->where('type', 'actual_out')->delete();
            $writeOut = function ($item, $quantity) use ($testLine, $testDate) {
                DB::table('a3_daily_values')->updateOrInsert([
                    'a3_report_line_id' => $testLine->id, 'warehouse_id' => $item->id,
                    'date' => $testDate, 'type' => 'actual_out',
                ], ['quantity' => $quantity, 'created_at' => now(), 'updated_at' => now()]);
            };
            $alerts = fn ($account) => $account->notifications()->where('data->kind', 'a3.plan_use.overuse');
            foreach ($warehouses as $item) {
                $writeOut($item, bcmul($limit, '0.6', 6));
            }
            $notifications->syncOveruseAlerts($testDate, [$key]);
            $check($alerts($user)->count() === 0, 'Combined usage cannot trigger overuse when each warehouse is below its limit.');
            $writeOut($warehouses[0], bcmul($limit, '1.2', 6));
            $notifications->syncOveruseAlerts($testDate, [$key]);
            $check($alerts($user)->count() === 1 && $alerts($warehouseUsers[0])->count() === 1 &&
                $alerts($warehouseUsers[1])->count() === 0 && $alerts($viewer)->count() === 0,
                'Only Admin and the overusing warehouse receive an overuse alert.');
            $firstAlert = $alerts($user)->firstOrFail();
            $notifications->dismissNotifications($alerts($user));
            $writeOut($warehouses[1], bcmul($limit, '1.3', 6));
            $notifications->syncOveruseAlerts($testDate, [$key]);
            $notifications->syncPlanUseAlerts();
            $check($alerts($user)->count() === 2 && $alerts($warehouseUsers[0])->count() === 1 &&
                $alerts($warehouseUsers[1])->count() === 1,
                'Same material and date produce independent warehouse alerts without duplicates, including after dismissal.');
            $secondAlert = $alerts($user)->where('data->warehouse_id', $warehouses[1]->id)->firstOrFail();
            $check($firstAlert->data['alert_key'] !== $secondAlert->data['alert_key'] &&
                $firstAlert->data['tolerance_percent'] === $secondAlert->data['tolerance_percent'] &&
                $firstAlert->data['limit'] === $secondAlert->data['limit'],
                'Warehouse alerts have distinct identities and share the material tolerance and Plan Use limit.');
            $shown = WorkspaceNotification::presentation($secondAlert->data);
            $check(str_contains($shown['cards'][0]['context'], 'ALERT-SECOND'),
                'Alert presentation identifies the warehouse.');
            auth()->guard('web')->setUser($user->fresh());
            $opened = $http('POST', '/notifications/'.$secondAlert->id.'/open');
            $check(str_contains($opened->headers->get('Location'), 'warehouse='.$warehouses[1]->id),
                'Admin opens the warehouse selected by the alert.');
            $ownAlert = $alerts($warehouseUsers[0])->firstOrFail();
            $warehouseUsers[0]->update(['warehouse_id' => $warehouses[1]->id]);
            auth()->guard('web')->setUser($warehouseUsers[0]->fresh());
            $check($http('POST', '/notifications/'.$ownAlert->id.'/open')->getStatusCode() === 404,
                'Reassigned users cannot open alerts for their previous warehouse.');
        } finally {
            DB::rollBack();
            auth()->guard('web')->setUser($viewer->fresh());
        }

    echo 'Passed '.$checks." isolated warehouse overuse checks.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n".$exception->getTraceAsString()."\n");
    exit(1);
} finally {
    CarbonImmutable::setTestNow();
    auth()->guard('web')->forgetUser();
}