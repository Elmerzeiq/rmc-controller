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
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Fresh migrations must succeed.');
    $check(PlanningState::count() === 1, 'A3 uses the single active planning state.');

    $user = User::create([
        'name' => 'A3 check',
        'email' => 'a3-check@example.invalid',
        'password' => bin2hex(random_bytes(20)),
        'is_active' => true,
    ]);
    app(RolePermissionSeeder::class)->run();
    $user->roles()->syncWithoutDetaching([Role::where('name', 'Admin')->firstOrFail()->id]);
    auth()->guard('web')->setUser($user->fresh());
    PlanningPeriod::create(['month' => '2027-01-01']);
    PlanningPeriod::create(['month' => '2027-02-01']);
    $key = hash('sha256', json_encode(['MAT-1', 'KG'], JSON_THROW_ON_ERROR));

    $calculation = new class extends ImportCalculationService
    {
        public function __construct() {}

        public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
        {
            return collect([[
                'material_key' => hash('sha256', json_encode(['MAT-1', 'KG'], JSON_THROW_ON_ERROR)),
                'part_no_erp' => 'MAT-1',
                'unit' => 'KG', 'source' => 'IMPORT',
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
    $warehouse = Warehouse::where('code', 'UTAMA')->firstOrFail();
    $january = $service->report($jan, 'IMPORT', $warehouse->id);
    $row = $january['rows']->first();
    $check($row['line']->beginning_stock === null && $row['can_set_beginning'],
        'The first A3 report requires a manual beginning stock.');
    $check(count($january['dates']) === 31 && $january['working_dates'] === 21 &&
        ! $january['calendar']['2027-01-02']['is_working'] &&
        $january['calendar']['2027-01-02']['name'] === 'Akhir pekan',
        'A3 shows every calendar date and identifies weekends as non-working days.');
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
        'address' => '5',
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
    $check($februaryLine->address === '5' && $februaryLine->overuseTolerancePercent() === '5.00' &&
        $februaryLine->minimum_stock === null &&
        $februaryLine->maximum_stock === '20.000000', 'Material settings carry forward into a new monthly report.');
    $check((new A3ReportLine(['address' => 'OLD-RACK']))->overuseTolerancePercent() ===
        bcadd((string) config('rmc.a3_overuse_default_percent', 0), '0', 2),
        'Legacy nonnumeric Address values use the default overuse percentage.');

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
    $check(in_array('2027-01-06', array_map(fn ($date) => $date->format('Y-m-d'), $updated['dates']), true) &&
        ! $updated['calendar']['2027-01-06']['is_working'] &&
        $updated['calendar']['2027-01-06']['name'] === 'Custom holiday',
        'Custom holidays stay visible in the A3 calendar as non-working dates.');
    $reject(fn () => $service->storeHoliday($report->fresh(), [
        'revision' => $report->fresh()->revision,
        'planning_revision' => $planningRevision,
        'date' => '2027-01-04',
        'name' => 'Holiday with existing input',
    ]), 'A date with existing daily transactions cannot be changed into a holiday.');
    $reject(fn () => $service->saveDailyValue($report->fresh(), [
        'revision' => $report->fresh()->revision,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-06',
        'type' => 'actual_receipt',
        'quantity' => '1',
    ]), 'Daily transactions on a custom holiday must be rejected.');
    $reject(fn () => $service->saveDailyValue($report->fresh(), [
        'revision' => $report->fresh()->revision,
        'planning_revision' => $planningRevision,
        'line_id' => $row['line']->id,
        'date' => '2027-01-02',
        'type' => 'actual_receipt',
        'quantity' => '1',
    ]), 'Daily transactions on weekends must be rejected.');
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

    (function () use ($service, $jan, $feb, $key, $check) {
        DB::beginTransaction();
        try {
            $january = A3Report::whereDate('month', $jan->month)->firstOrFail();
            $february = A3Report::whereDate('month', $feb->month)->firstOrFail();
            $revision = fn (A3Report $report) => [
                'revision' => $report->fresh()->revision,
                'planning_revision' => PlanningState::current()->revision,
                'line_id' => $report->lines()->where('material_key', $key)->firstOrFail()->id,
            ];
            $beginning = fn (string $quantity) => $service->saveMaterialSettings($january, [
                ...$revision($january), 'beginning_stock' => $quantity,
            ]);
            $daily = fn (A3Report $report, string $date, string $type, string $quantity) => $service->saveDailyValue($report, [...$revision($report),
                'date' => $date, 'type' => $type, 'quantity' => $quantity]);
            $stock = fn (A3Report $report, string $date) => $report->lines()->where('material_key', $key)->firstOrFail()->actualStockAt($date);
            $snapshot = fn () => collect(['a3_reports', 'a3_report_lines', 'a3_daily_values', 'audit_logs', 'planning_state'])
                ->mapWithKeys(fn ($table) => [$table => DB::table($table)->orderBy('id')->get()->toJson()])->all();
            $rejectChange = function (callable $action, string $field, string $date) use ($check, $snapshot) {
                $before = $snapshot();
                try {
                    $action();
                } catch (ValidationException $exception) {
                    $check(isset($exception->errors()[$field]) &&
                        str_contains(implode(' ', $exception->errors()[$field]), $date),
                        'Negative stock identifies the submitted field and the affected date '.$date.'.');
                    $check($snapshot() === $before,
                        'Rejected stock changes preserve every daily value, beginning, report revision, planning revision and audit entry.');

                    return;
                }
                throw new RuntimeException('A change creating negative actual stock on '.$date.' was accepted.');
            };
            $isolated = function (callable $scenario) {
                DB::beginTransaction();
                try {
                    $scenario();
                } finally {
                    DB::rollBack();
                }
            };

            $beginning('100');
            $daily($january, '2027-01-04', 'actual_receipt', '0');
            $daily($january, '2027-01-05', 'actual_out', '0');

            $isolated(function () use ($january, $daily, $beginning, $rejectChange) {
                $daily($january, '2027-01-04', 'actual_receipt', '50');
                $daily($january, '2027-01-05', 'actual_out', '120');
                $daily($january, '2027-01-07', 'actual_receipt', '100');
                // The final balance would stay positive, but January 5 would be negative.
                $rejectChange(fn () => $beginning('50'), 'beginning_stock', '2027-01-05');
            });

            $isolated(function () use ($january, $february, $daily, $rejectChange) {
                $daily($february, '2027-02-01', 'actual_out', '80');
                $daily($february, '2027-02-02', 'actual_receipt', '80');
                // February recovers later; its first day's deficit must still reject the January edit.
                $rejectChange(fn () => $daily($january, '2027-01-04', 'actual_out', '30'),
                    'quantity', '2027-02-01');
            });

            $isolated(function () use ($january, $february, $daily, $rejectChange) {
                $daily($january, '2027-01-04', 'actual_receipt', '50');
                $daily($february, '2027-02-01', 'actual_out', '130');
                $rejectChange(fn () => $daily($january, '2027-01-04', 'actual_receipt', '0'),
                    'quantity', '2027-02-01');
            });

            $isolated(function () use ($service, $january, $february, $daily, $rejectChange) {
                $daily($february, '2027-02-01', 'actual_out', '10');
                $marchPeriod = PlanningPeriod::create(['month' => '2027-03-01']);
                $march = $service->report($marchPeriod)['report'];
                $daily($march, '2027-03-01', 'actual_out', '80');
                // February can be updated safely; a failure in March must roll February back too.
                $rejectChange(fn () => $daily($january, '2027-01-04', 'actual_out', '30'),
                    'quantity', '2027-03-01');
            });

            $isolated(function () use ($february, $daily, $beginning, $rejectChange) {
                $daily($february, '2027-02-01', 'actual_out', '80');
                $rejectChange(fn () => $beginning('70'), 'beginning_stock', '2027-02-01');
            });

            $isolated(function () use ($january, $february, $daily, $stock, $check, $rejectChange) {
                $daily($february, '2027-02-01', 'actual_out', '80');
                $daily($january, '2027-01-04', 'actual_out', '20');
                $check($stock($january, '2027-01-31') === '80.000000' &&
                    $stock($february, '2027-02-28') === '0.000000',
                    'Valid backdated changes roll forward and an exact zero balance remains allowed.');
                $rejectChange(fn () => $daily($january, '2027-01-04', 'actual_out', '20.000001'),
                    'quantity', '2027-02-01');
            });
        } finally {
            DB::rollBack();
        }
    })();

    app(RolePermissionSeeder::class)->run();
    $user->roles()->syncWithoutDetaching([Role::where('name', 'Admin')->firstOrFail()->id]);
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
    $page = $http('GET', '/a3-report?period='.$jan->id.'&warehouse='.$warehouse->id);
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'Schedule Receipt') &&
        str_contains($page->getContent(), 'On Hand Stock') && ! str_contains($page->getContent(), 'name="period"') &&
        str_contains($page->getContent(), 'name="date_from"') &&
        str_contains($page->getContent(), 'name="date_to"') && str_contains($page->getContent(), 'a3-day-holiday'),
        'A3 report page renders only the date range filter and the colored calendar.');
    $filteredPage = $http('GET', '/a3-report?period='.$jan->id.'&date_from=2027-01-04&date_to=2027-01-08&warehouse='.$warehouse->id);
    $filteredDom = new DOMDocument;
    @$filteredDom->loadHTML('<?xml encoding="utf-8" ?>'.$filteredPage->getContent());
    $filteredXpath = new DOMXPath($filteredDom);
    $check($filteredPage->getStatusCode() === 200 &&
        $filteredXpath->query('//th[contains(@class,"a3-day-heading")]')->length === 5 &&
        $filteredXpath->query('//button[@data-date="2027-01-06"]')->length === 0 &&
        $filteredXpath->query('//button[@data-date="2027-01-07"]')->length > 0,
        'Date filtering shows the inclusive range, disables custom holiday input and keeps workday input enabled.');
    $februaryPage = $http('GET', '/a3-report?date_from=2027-02-01&date_to=2027-02-28&warehouse='.$warehouse->id);
    $februaryDom = new DOMDocument;
    @$februaryDom->loadHTML('<?xml encoding="utf-8" ?>'.$februaryPage->getContent());
    $februaryXpath = new DOMXPath($februaryDom);
    $februaryReport = A3Report::whereDate('month', '2027-02-01')->firstOrFail();
    $check($februaryPage->getStatusCode() === 200 &&
        $februaryXpath->query('//input[@name="date_from" and @value="2027-02-01"]')->length === 1 &&
        $februaryXpath->query('//input[@name="date_to" and @value="2027-02-28"]')->length === 1 &&
        str_contains($februaryPage->getContent(), '/a3-report/'.$februaryReport->id.'/daily-values'),
        'Selecting a date range in another month automatically opens that month report without a month filter.');
    $fullCalendarDom = new DOMDocument;
    @$fullCalendarDom->loadHTML('<?xml encoding="utf-8" ?>'.$page->getContent());
    $fullCalendarXpath = new DOMXPath($fullCalendarDom);
    $check($fullCalendarXpath->query('//th[contains(@class,"a3-day-heading")]')->length === 31 &&
        $fullCalendarXpath->query('//th[contains(@class,"a3-day-heading") and contains(@class,"a3-day-working")]')->length === 20 &&
        $fullCalendarXpath->query('//th[contains(@class,"a3-day-heading") and contains(@class,"a3-day-holiday")]')->length === 11 &&
        $fullCalendarXpath->query('//button[@data-date="2027-01-02"]')->length === 0,
        'The full calendar colors workdays blue, weekends/custom holidays red, and disables weekend input.');
    $check($http('GET', '/a3-report?period='.$jan->id.'&date_from=2027-01-08&date_to=2027-01-04')->getStatusCode() === 422 &&
        $http('GET', '/a3-report?date_from=2027-03-01&date_to=2027-03-02')->getStatusCode() === 422,
        'Date filters reject reversed ranges and months without an A3 report.');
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
    DB::beginTransaction();
    try {
        $filterCalculation = new class($calculation) extends ImportCalculationService
        {
            public function __construct(private ImportCalculationService $original) {}

            public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
            {
                $base = $this->original->rows($period)->first();
                $rows = [$base];
                for ($i = 1; $i <= 27; $i++) {
                    $code = sprintf('A3-FILTER-%02d', min($i, 25));
                    $unit = $i === 26 ? 'PCS' : 'KG';
                    $rowSource = $i === 27 ? 'LOCAL' : 'IMPORT';
                    $rows[] = [
                        ...$base,
                        'material_key' => hash('sha256', json_encode([$code, $unit, $rowSource])),
                        'part_no_erp' => $code, 'unit' => $unit, 'source' => $rowSource,
                    ];
                }

                return collect($rows)->filter(fn ($row) => $source === null || $row['source'] === $source)->values();
            }
        };
        $app->instance(A3ReportService::class, new A3ReportService($filterCalculation, $audit));
        $a3Page = function (array $filters = [], array $extra = []) use ($http, $check) {
            $response = $http('GET', '/a3-report', [
                'date_from' => '2027-01-04', 'date_to' => '2027-01-08', 'source' => '',
                'filters' => json_encode($filters), ...$extra,
            ]);
            $check($response->getStatusCode() === 200, 'A3 header filter renders: '.substr($response->getContent(), 0, 200));

            return $response;
        };
        $all = $a3Page();
        $allRangeRows = $all->original->getData()['rangeRows'];
        $check($allRangeRows->total() === 28 && $allRangeRows->count() === 10 &&
            $allRangeRows->perPage() === 10,
            'A3 Report uses the shared default pagination size across material rows.');
        $largeA3Page = $a3Page([], ['page' => 2, 'per_page' => 25]);
        $largeRangeRows = $largeA3Page->original->getData()['rangeRows'];
        $check($largeRangeRows->total() === 28 && $largeRangeRows->count() === 3 &&
            $largeRangeRows->perPage() === 25 &&
            str_contains($largeRangeRows->previousPageUrl(), 'per_page=25') &&
            str_contains($largeRangeRows->previousPageUrl(), 'date_from=2027-01-04'),
            'A3 page-size pagination retains date range and page size.');
        DB::flushQueryLog();
        DB::enableQueryLog();
        $warmPage = $a3Page();
        $lineReads = array_filter(DB::getQueryLog(), fn ($entry) => str_starts_with(strtolower($entry['query']), 'select') && str_contains($entry['query'], 'a3_report_lines'));
        DB::disableQueryLog();
        DB::flushQueryLog();
        $check(count($lineReads) <= 6, 'A3 batches current and previous material lines instead of reading each material separately.');
        $allData = $all->original->getData();
        $check($allData['data']['rows']->count() === 28 &&
            count($allData['columnOptions'][0]['options']) === 26 &&
            in_array('A3-FILTER-25', array_column($allData['columnOptions'][0]['options'], 'value'), true),
            'A3 header choices include all ERP values and deduplicate SOURCE/UNIT variants.');
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$all->getContent());
        $xpath = new DOMXPath($dom);
        $check($xpath->query('//table[contains(@class,"a3-table")]/thead/tr/th[not(@data-column-filter-skip)]')->length === 1 &&
            $xpath->query('//th[@data-column-filter-field="part_no_erp"]')->length === 1,
            'Only PART NO ERP offers a header filter.');

        $selected = $a3Page(['part_no_erp' => ['A3-FILTER-25']]);
        $selectedData = $selected->original->getData();
        $check($selectedData['data']['rows']->count() === 3 &&
            $selectedData['data']['rows']->every(fn ($row) => $row['line']->part_no_erp === 'A3-FILTER-25'),
            'A3 ERP selection includes every SOURCE/UNIT group for that ERP.');
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$selected->getContent());
        $xpath = new DOMXPath($dom);
        $check($xpath->query('//table[contains(@class,"a3-table")]/tbody/tr')->length === 27 &&
            $xpath->query('//td[contains(@class,"a3-part-erp") and @rowspan="9"]')->length === 3 &&
            $xpath->query('//th[contains(@class,"a3-day-heading")]')->length === 5,
            'Filtering preserves all nine control rows per material and the selected date range.');
        $check($xpath->query('//form[@method="GET"]//input[@name="filters"]')->length === 1 &&
            str_contains($selected->getContent(), 'filters='),
            'A3 date form and editing actions retain the ERP filter.');
        $selectedLocal = $a3Page(['part_no_erp' => ['A3-FILTER-25']], ['source' => 'LOCAL']);
        $check($selectedLocal->original->getData()['data']['rows']->count() === 1,
            'A3 ERP header filtering combines with SOURCE.');
        $multiple = $a3Page(['part_no_erp' => ['A3-FILTER-01', 'A3-FILTER-25']]);
        $check($multiple->original->getData()['data']['rows']->count() === 4, 'A3 supports selecting multiple ERP codes.');
        foreach ([[], ['UNKNOWN-ERP']] as $values) {
            $empty = $a3Page(['part_no_erp' => $values]);
            $check($empty->original->getData()['data']['rows']->isEmpty() &&
                str_contains($empty->getContent(), 'data-column-server') &&
                str_contains($empty->getContent(), 'data-column-reset-all'),
                'Empty A3 filter results retain reset controls.');
        }
        $reset = $a3Page();
        $check($reset->original->getData()['data']['rows']->count() === 28, 'Clearing A3 header filters restores every material.');
        $filteredReport = A3Report::whereDate('month', '2027-01-01')->firstOrFail();
        $filteredLine = $filteredReport->lines()->where('part_no_erp', 'A3-FILTER-25')->firstOrFail();
        $saved = $http('POST', '/a3-report/'.$filteredReport->id.'/material-settings', [
            'revision' => $filteredReport->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $filteredLine->id, 'address' => '12.5',
            'date_from' => '2027-01-04', 'date_to' => '2027-01-08', 'source' => '',
            'page' => 2, 'per_page' => 25,
            'filters' => '{"part_no_erp":["A3-FILTER-25"]}',
        ]);
        $check($saved->getStatusCode() === 302 && str_contains($saved->headers->get('Location'), 'filters=') &&
            str_contains($saved->headers->get('Location'), 'per_page=25') &&
            $filteredLine->fresh()->address === '12.5' &&
            $filteredLine->fresh()->overuseTolerancePercent() === '12.50',
            'Saving A3 settings preserves the selected ERP filter on redirect.');
        $invalidTolerance = $http('POST', '/a3-report/'.$filteredReport->id.'/material-settings', [
            'revision' => $filteredReport->fresh()->revision,
            'planning_revision' => PlanningState::current()->revision,
            'line_id' => $filteredLine->id, 'address' => 'RACK-A1',
        ]);
        $check($invalidTolerance->getStatusCode() === 422,
            'A3 rejects nonnumeric overuse percentages.');
        foreach (['{"source":["IMPORT"]}', '{"part_no_erp":"invalid"}', '{"part_no_erp":{"key":"MAT-1"}}', 'null'] as $invalidFilters) {
            $check($http('GET', '/a3-report', ['period' => $jan->id, 'filters' => $invalidFilters])->getStatusCode() === 422,
                'A3 rejects invalid header filter fields and structures.');
        }
    } finally {
        DB::rollBack();
        $app->instance(A3ReportService::class, $service);
    }

    DB::beginTransaction();
    try {
        $monthlyCalculation = new class($calculation) extends ImportCalculationService
        {
            public bool $includeLaterMaterial = false;

            public function __construct(private ImportCalculationService $original) {}

            public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
            {
                $rows = $this->original->rows($period, $search, $through, $source)->map(function ($row) use ($period) {
                    $row['forecast'] = $period?->month->format('Y-m') === '2027-02' ? '14.000000' : '7.000000';

                    return $row;
                });
                if ($this->includeLaterMaterial && $period?->month->format('Y-m') === '2027-02') {
                    $rows->push([
                        ...$rows->first(), 'part_no_erp' => 'ONLY-FEB',
                        'material_key' => hash('sha256', json_encode(['ONLY-FEB', 'KG'])),
                    ]);
                }

                return $rows;
            }
        };
        $rangeService = new A3ReportService($monthlyCalculation, $audit);
        $app->instance(A3ReportService::class, $rangeService);
        $rangeQuery = [
            'date_from' => '2027-01-29', 'date_to' => '2027-02-03', 'source' => 'IMPORT',
            'filters' => '{"part_no_erp":["MAT-1"]}', 'warehouse' => $warehouse->id,
        ];
        $rangePage = $http('GET', '/a3-report', $rangeQuery);
        $check($rangePage->getStatusCode() === 200, 'A3 accepts a range crossing into the next month: '.substr($rangePage->getContent(), 0, 200));
        $rangeData = $rangePage->original->getData();
        $monthlyReports = $rangeData['reports']->values();
        $check($monthlyReports->count() === 2 && $rangeData['rangeSummary']['dates'] === 6 &&
            $rangeData['rangeSummary']['materials'] === 1 &&
            array_map(fn ($date) => $date->format('Y-m-d'), $monthlyReports[0]['dates']) === ['2027-01-29', '2027-01-30', '2027-01-31'] &&
            array_map(fn ($date) => $date->format('Y-m-d'), $monthlyReports[1]['dates']) === ['2027-02-01', '2027-02-02', '2027-02-03'],
            'Cross-month A3 shows every selected date once and counts material identities once.');
        $januaryRow = $monthlyReports[0]['rows']->first();
        $februaryRow = $monthlyReports[1]['rows']->first();
        $check($januaryRow['totals']['plan_use'] === '7.000000' && $februaryRow['totals']['plan_use'] === '14.000000' &&
            $februaryRow['line']->beginning_stock === $januaryRow['daily']['2027-01-31']['actual_stock'],
            'Cross-month A3 retains each monthly forecast and rolls the complete previous closing stock into the next beginning.');
        $check($januaryRow['daily']['2027-01-06']['plan_use'] === '0.000000',
            'Date clipping does not redistribute the full monthly Plan Use or ignore earlier holidays.');
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$rangePage->getContent());
        $xpath = new DOMXPath($dom);
        $check($xpath->query('//table[contains(@class,"a3-table")]')->length === 1 &&
            $xpath->query('//th[@scope="colgroup" and @data-a3-month]')->length === 2 &&
            $xpath->query('//table[contains(@class,"a3-table")]/tbody/tr')->length === 9 &&
            $xpath->query('//td[contains(@class,"a3-part-erp")]')->length === 1 &&
            $xpath->query('//th[contains(@class,"a3-day-heading")]')->length === 6 &&
            $xpath->query('//td[@data-a3-month="2027-02"]//button[@data-date="2027-02-01"]')->length > 0,
            'Cross-month report renders one continuous table, one material identity and nine control rows across both month groups.');
        $datesInOrder = array_map(fn ($node) => $node->getAttribute('data-date'),
            iterator_to_array($xpath->query('//table[contains(@class,"a3-table")]/thead/tr[2]/th[@data-date]')));
        $check($datesInOrder === ['2027-01-29', '2027-01-30', '2027-01-31', '2027-02-01', '2027-02-02', '2027-02-03'],
            'Connected A3 columns continue chronologically from January into February.');
        $check(trim($xpath->evaluate('string(//tr[@data-control="plan_use"]/td[@data-a3-total-month="2027-01"])')) === '7' &&
            trim($xpath->evaluate('string(//tr[@data-control="plan_use"]/td[@data-a3-total-month="2027-02"])')) === '14' &&
            $xpath->query('//div[@data-a3-setting-field="beginning_stock"]')->length === 2 &&
            $xpath->query('//button[@data-bs-target="#a3MaterialModal"]')->length === 2,
            'Connected A3 retains separate monthly totals, beginnings and material settings actions.');
        $febReport = $monthlyReports[1]['report'];
        $febLine = $februaryRow['line'];
        $check(str_contains($xpath->evaluate('string(//td[@data-a3-month="2027-02"]//button[@data-date="2027-02-01"]/@data-action)'), '/a3-report/'.$febReport->id.'/daily-values') &&
            $xpath->evaluate('string(//td[@data-a3-month="2027-02"]//button[@data-date="2027-02-01"]/@data-revision)') === (string) $monthlyReports[1]['revision'],
            'Second-month daily buttons carry their own report action and revision.');
        $contextJson = $xpath->evaluate('string(//script[@id="a3-report-contexts"])');
        $contexts = json_decode($contextJson, true, 512, JSON_THROW_ON_ERROR);
        $check(array_keys($contexts) === ['2027-01', '2027-02'] &&
            str_contains($contexts['2027-02']['action'], '/a3-report/'.$febReport->id.'/holidays'),
            'Holiday form contexts cover both months with distinct report IDs.');
        $check($xpath->evaluate('string(//input[@id="date_to"]/@max)') === '2027-02-28',
            'The end date picker permits the next available forecast month.');

        $payload = [
            ...$rangeQuery, 'revision' => $febReport->fresh()->revision,
            'planning_revision' => PlanningState::current()->revision, 'line_id' => $febLine->id,
            'date' => '2027-02-01', 'type' => 'schedule_receipt', 'quantity' => '3',
        ];
        $saveFebruary = $http('POST', '/a3-report/'.$febReport->id.'/daily-values', $payload);
        $check($saveFebruary->getStatusCode() === 302 &&
            $febLine->dailyValues()->whereDate('date', '2027-02-01')->where('type', 'schedule_receipt')->value('quantity') === '3.000000' &&
            str_contains($saveFebruary->headers->get('Location'), 'date_from=2027-01-29') &&
            str_contains($saveFebruary->headers->get('Location'), 'date_to=2027-02-03') &&
            str_contains($saveFebruary->headers->get('Location'), 'filters='),
            'Saving in month two writes to that monthly line and preserves the full range and ERP filter.');
        $check($http('POST', '/a3-report/'.$febReport->id.'/daily-values', $payload)->getStatusCode() === 422,
            'Cross-month editing still rejects stale report revisions.');
        $janReport = $monthlyReports[0]['report'];
        $wrongMonth = $http('POST', '/a3-report/'.$janReport->id.'/daily-values', [
            ...$payload, 'revision' => $janReport->fresh()->revision, 'line_id' => $januaryRow['line']->id,
        ]);
        $check($wrongMonth->getStatusCode() === 422, 'Daily input cannot be written to a report from another month.');

        $settings = $http('POST', '/a3-report/'.$febReport->id.'/material-settings', [
            ...$rangeQuery, 'revision' => $febReport->fresh()->revision,
            'planning_revision' => PlanningState::current()->revision, 'line_id' => $febLine->id,
            'address' => '8.5', 'maximum_stock' => '20',
        ]);
        $check($settings->getStatusCode() === 302 && $febLine->fresh()->address === '8.5' &&
            $febLine->fresh()->overuseTolerancePercent() === '8.50' &&
            $januaryRow['line']->fresh()->address !== '8.5',
            'Material settings remain independent for each month in the range.');
        $holiday = $http('POST', '/a3-report/'.$febReport->id.'/holidays', [
            ...$rangeQuery, 'revision' => $febReport->fresh()->revision,
            'planning_revision' => PlanningState::current()->revision,
            'date' => '2027-02-02', 'name' => 'Range holiday',
        ]);
        $check($holiday->getStatusCode() === 302 && str_contains($holiday->headers->get('Location'), 'date_from=2027-01-29'),
            'A holiday in month two saves successfully and preserves the range.');
        $withHoliday = $http('GET', '/a3-report', $rangeQuery);
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$withHoliday->getContent());
        $xpath = new DOMXPath($dom);
        $check($xpath->query('//td[@data-a3-month="2027-02"]//button[@data-date="2027-02-02"]')->length === 0 &&
            $xpath->query('//th[@data-a3-month="2027-02" and @data-date="2027-02-02" and contains(@class,"a3-day-holiday")]')->length === 1 &&
            str_contains($xpath->evaluate('string(//div[@data-a3-holidays-month="2027-02"]//form/@action)'), '/a3-report/'.$febReport->id.'/holidays/'),
            'Cross-month holiday styling, disabled inputs and delete actions belong to the correct report.');

        $monthlyCalculation->includeLaterMaterial = true;
        $laterPage = $http('GET', '/a3-report', [...$rangeQuery, 'filters' => '{}']);
        $check($laterPage->getStatusCode() === 200 && $laterPage->original->getData()['rangeRows']->count() === 2,
            'Connected A3 includes materials that first appear in a later month.');
        $dom = new DOMDocument;
        @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$laterPage->getContent());
        $xpath = new DOMXPath($dom);
        $laterKey = hash('sha256', json_encode(['ONLY-FEB', 'KG']));
        $laterRow = '//tr[@data-material-key="'.$laterKey.'" and @data-control="plan_use"]';
        $check($xpath->query('//table[contains(@class,"a3-table")]')->length === 1 &&
            $xpath->query('//table[contains(@class,"a3-table")]/tbody/tr')->length === 18 &&
            $xpath->query($laterRow.'/td[@data-a3-month="2027-01"]')->length === 3 &&
            trim($xpath->evaluate('string('.$laterRow.'/td[@data-a3-total-month="2027-01"])')) === '—',
            'A material missing in January keeps aligned blank January cells within the same table.');
        $check($xpath->query('//tr[@data-material-key="'.$laterKey.'"]/td[@data-a3-month="2027-01"]//button')->length === 0 &&
            $xpath->query('//tr[@data-material-key="'.$laterKey.'"]/td[@data-a3-month="2027-02"]//button')->length > 0,
            'Missing-month cells are not editable and later-month cells retain their own actions.');
        $monthlyCalculation->includeLaterMaterial = false;

        PlanningPeriod::create(['month' => '2027-04-01']);
        $beforeGap = A3Report::count();
        $check($http('GET', '/a3-report', ['date_from' => '2027-02-28', 'date_to' => '2027-04-01'])->getStatusCode() === 422 &&
            A3Report::count() === $beforeGap,
            'Ranges with missing forecast months are rejected before any report is created.');
        $check($http('GET', '/a3-report', ['date_from' => '2027-02-03', 'date_to' => '2027-01-29'])->getStatusCode() === 422,
            'Cross-month reversed date ranges are rejected.');
        PlanningPeriod::create(['month' => '2026-12-01']);
        $yearPage = $http('GET', '/a3-report', ['date_from' => '2026-12-31', 'date_to' => '2027-01-01']);
        $check($yearPage->getStatusCode() === 200 && $yearPage->original->getData()['reports']->count() === 2 &&
            $yearPage->original->getData()['rangeSummary']['dates'] === 2, 'A3 date ranges can cross a year boundary.');
        PlanningPeriod::create(['month' => '2028-02-01']);
        PlanningPeriod::create(['month' => '2028-03-01']);
        $leapPage = $http('GET', '/a3-report', ['date_from' => '2028-02-28', 'date_to' => '2028-03-01']);
        $check($leapPage->getStatusCode() === 200 && $leapPage->original->getData()['rangeSummary']['dates'] === 3 &&
            str_contains($leapPage->getContent(), 'data-date="2028-02-29"'),
            'Cross-month ranges include leap day exactly once.');
    } finally {
        DB::rollBack();
        $app->instance(A3ReportService::class, $service);
    }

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

    CarbonImmutable::setTestNow('2027-01-05 12:00:00');
    try {
        $check($http('GET', '/dashboard-a3')->getStatusCode() === 200, 'Viewer can access Dashboard A3 with existing A3 view permission.');
        $notifications = app(WorkspaceNotificationService::class);
        $notifications->syncPlanUseAlerts();
        $alertRows = DB::table('notifications')
            ->where('type', WorkspaceNotification::DATABASE_TYPE)
            ->whereIn('data->kind', ['a3.plan_use.overuse', 'a3.plan_use.missing_out'])
            ->get();
        $alertData = $alertRows->map(fn ($row) => json_decode($row->data, true));
        $check($alertData->contains(fn ($item) => $item['kind'] === 'a3.plan_use.overuse' &&
            $item['date'] === '2027-01-05' && $item['tolerance_percent'] === '5.00') &&
            $alertData->contains(fn ($item) => $item['kind'] === 'a3.plan_use.missing_out' &&
                $item['date'] === '2027-01-04'),
            'A3 notifies overuse using the material percentage and missing Actual Out after the day ends.');
        $check($viewer->notifications()->where('data->kind', 'a3.plan_use.overuse')->count() === 0,
            'Viewer does not receive warehouse overuse notifications.');
        $viewerAlert = $user->notifications()
            ->where('type', WorkspaceNotification::DATABASE_TYPE)
            ->where('data->kind', 'a3.plan_use.overuse')->firstOrFail();
        auth()->guard('web')->setUser($user->fresh());
        $openedAlert = $http('POST', '/notifications/'.$viewerAlert->id.'/open');
        auth()->guard('web')->setUser($viewer->fresh());
        $check($openedAlert->getStatusCode() === 302 &&
            str_contains($openedAlert->headers->get('Location'), '/a3-report?') &&
            str_contains($openedAlert->headers->get('Location'), 'filters='),
            'Opening an A3 usage notification links to the filtered A3 report.');
        $countAfterFirstCheck = $alertRows->count();
        $notifications->syncPlanUseAlerts();
        $check(DB::table('notifications')
            ->where('type', WorkspaceNotification::DATABASE_TYPE)
            ->whereIn('data->kind', ['a3.plan_use.overuse', 'a3.plan_use.missing_out'])
            ->count() === $countAfterFirstCheck,
            'A3 plan-use notifications are deduplicated per material and date.');

        DB::beginTransaction();
        try {
            auth()->guard('web')->setUser($user->fresh());
            $secondWarehouse = Warehouse::create([
                'code' => 'A3-SECOND', 'name' => 'A3 Second', 'is_active' => true,
            ]);
            $currentReport = A3Report::whereDate('month', '2027-01-01')->firstOrFail();
            $service->report($jan, 'IMPORT', $warehouse->id);
            $line = $currentReport->lines()->where('material_key', $key)->firstOrFail();
            $primaryStock = $line->warehouseStocks()->where('warehouse_id', $warehouse->id)
                ->firstOrFail()->actualStockAt('2027-01-31');
            $service->saveMaterialSettings($currentReport->fresh(), [
                'revision' => $currentReport->fresh()->revision,
                'planning_revision' => PlanningState::current()->revision,
                'line_id' => $line->id, 'source' => 'IMPORT', 'warehouse_id' => $secondWarehouse->id,
                'beginning_stock' => '1000', 'minimum_stock' => $primaryStock,
                'maximum_stock' => bcadd($primaryStock, '100', 6),
            ]);
            $selectedWarehouseRow = $service->report($jan, 'IMPORT', $warehouse->id)['rows']->first();
            $check($selectedWarehouseRow['daily']['2027-01-31']['actual_stock'] === $primaryStock &&
                $selectedWarehouseRow['status'] === 'ok',
                'STATUS uses total stock from all warehouses while daily stock remains warehouse-filtered.');
            $dashboardRow = app(A3DashboardService::class)->rows(
                collect([['line' => $line]]), $warehouse->id,
            )->first();
            $expectedStock = $line->warehouseStocks()->where('warehouse_id', $warehouse->id)
                ->firstOrFail()->actualStockAt('2027-01-05');
            $check($dashboardRow['on_hand'] === $expectedStock && $dashboardRow['warehouses']->count() === 1,
                'Dashboard calculates stock using only the selected warehouse.');
            $globalRow = app(A3DashboardService::class)->rows(collect([['line' => $line]]))->first();
            $check($globalRow['on_hand'] === $line->fresh()->actualStockAt('2027-01-05'),
                'Dashboard retains combined stock when no warehouse is selected.');
            $warehousePage = $http('GET', '/dashboard-a3', [
                'source' => 'IMPORT', 'q' => 'MAT-1', 'warehouse' => $warehouse->id,
            ]);
            $warehouseData = $warehousePage->original->getData();
            $check($warehousePage->getStatusCode() === 200 &&
                $warehouseData['warehouseId'] === $warehouse->id &&
                $warehouseData['dashboardRows']->first()['on_hand'] === $expectedStock &&
                str_contains($warehouseData['materials']->url(2), 'warehouse='.$warehouse->id),
                'Dashboard applies and preserves the selected warehouse through pagination.');
            $check($http('GET', '/dashboard-a3', ['warehouse' => 999999])->getStatusCode() === 422,
                'Dashboard rejects unknown warehouses.');
            $check($http('GET', '/a3-report?period='.$jan->id)->getStatusCode() === 200,
                'Dashboard renders successfully with current-month data and multiple warehouses.');
            $dashboardPage = $http('GET', '/dashboard-a3?source=IMPORT&q=MAT-1');
            $check($dashboardPage->getStatusCode() === 200 &&
                $dashboardPage->original->name() === 'a3-report.dashboard' &&
                $dashboardPage->original->getData()['dashboardRows']->count() === 1 &&
                str_contains($dashboardPage->getContent(), '<h1 class="h4 mb-0">Dashboard A3</h1>'),
                'Dashboard A3 has its own route and full view with current material filters.');
            $options = $dashboardPage->original->getData()['columnOptions'];
            $check(count($options) === 8 &&
                str_contains($dashboardPage->getContent(), 'data-column-server'),
                'Dashboard exposes the shared server filters for all eight columns.');
            foreach ($options as $column) {
                $value = (string) $column['options'][0]['value'];
                $filteredPage = $http('GET', '/dashboard-a3', [
                    'q' => 'MAT-1', 'filters' => json_encode([$column['field'] => [$value]]),
                ]);
                $check($filteredPage->getStatusCode() === 200 &&
                    $filteredPage->original->getData()['materials']->total() === 1 &&
                    $filteredPage->original->getData()['columnFilters'][$column['field']] === [$value],
                    'Dashboard filters and retains selection for '.$column['field']);
            }
            $excluded = $http('GET', '/dashboard-a3', [
                'filters' => json_encode(['source' => ['NONMATCHING-SOURCE']]),
            ]);
            $check($excluded->getStatusCode() === 200 &&
                $excluded->original->getData()['materials']->total() === 0,
                'Dashboard column filtering excludes unmatched rows before pagination.');
            $check($http('GET', '/dashboard-a3', [
                'filters' => json_encode(['unknown_column' => ['x']]),
            ])->getStatusCode() === 422, 'Dashboard rejects unsupported filter columns.');
            $reportPage = $http('GET', '/a3-report?period='.$jan->id);
            $check($reportPage->getStatusCode() === 200 &&
                ! str_contains($reportPage->getContent(), 'Gudang dan proyeksi'),
                'A3 Report no longer embeds the dashboard.');
            $emptyDashboard = $http('GET', '/dashboard-a3?q=NO-MATCH-DASHBOARD');
            $check($emptyDashboard->getStatusCode() === 200 &&
                $emptyDashboard->original->getData()['materials']->total() === 0,
                'Dashboard handles filters with no matching material.');
        } finally {
            DB::rollBack();
            auth()->guard('web')->setUser($viewer->fresh());
        }
    } finally {
        CarbonImmutable::setTestNow();
    }

    $dashboard = app(A3DashboardService::class);
    $day = fn ($date, $receipt, $plan, $min = '10', $working = true) => ['date' => $date, 'receipt' => $receipt, 'plan' => $plan, 'minimum' => $min, 'working' => $working];
    $projection = $dashboard->project(['20', '30'], '10', [
        $day('2027-01-29', '1000', '20'),
        $day('2027-01-30', '0', '0', null, false),
        $day('2027-02-01', '2000', '30', null),
    ]);
    $check($projection['on_hand'] === '50.000000' &&
        $projection['projection'][0]['stock'] === '30.000000' &&
        $projection['day_life'] === 2 && $projection['reached_on'] === '2027-02-01',
        'Day Life sums warehouses and subtracts only Plan Use across months, excluding weekends and receipts.');
    $check($dashboard->project(['4', '6'], '10', [$day('2027-01-29', '0', '5')])['day_life'] === null,
        'Reaching MIN alone does not exhaust stock or set Day Life to zero.');
    $belowMin = $dashboard->project(['4', '5'], '10', [$day('2027-01-29', '0', '10')]);
    $check($belowMin['status'] === 'Sudah mencapai MIN' && $belowMin['day_life'] === 1,
        'MIN status remains separate from Day Life, including depletion below zero.');
    $check($dashboard->project(['0', '0'], null, [])['day_life'] === 0,
        'Zero total On Hand has Day Life zero even without MIN or Plan Use.');
    $check($dashboard->project(['100', null], '10', [])['on_hand'] === null &&
        $dashboard->project([], '10', [])['day_life'] === null,
        'Incomplete warehouse beginnings never produce a global stock or Day Life.');
    $missingMin = $dashboard->project(['100'], null, [
        $day('2027-02-01', '0', '10', null), $day('2027-03-01', '0', '90', null),
    ]);
    $check($missingMin['status'] === 'MIN belum diatur' && $missingMin['day_life'] === 2,
        'Missing current and future MIN do not block Day Life.');
    $check($dashboard->project(['100'], '10', [$day('2027-01-29', '0', null)])['day_life'] === null &&
        str_contains($dashboard->project(['100'], '10', [])['limitation'], 'Tidak ada proyeksi'),
        'Missing Plan Use and absent projections do not imply unlimited Day Life.');
    $check($dashboard->project(['100'], '10', [$day('2027-01-29', '0', '0')])['day_life'] === null &&
        str_contains($dashboard->project(['100'], '10', [$day('2027-01-29', '0', '1')])['limitation'], 'Stok belum habis'),
        'Zero use and a finite horizon are reported without inventing Day Life.');
    $check($dashboard->project(['10'], null, [
        $day('2027-01-29', '999', '10'), $day('2027-02-01', '0', null),
    ])['day_life'] === 1, 'Missing use after depletion does not invalidate an already determined Day Life.');

    auth()->guard('web')->setUser($user->fresh());
    $report = $report->fresh();
    $line = $line->fresh();
    $actualOutPayload = fn (string $date, string $quantity) => [
        'revision' => $report->fresh()->revision,
        'planning_revision' => PlanningState::current()->revision,
        'line_id' => $line->id,
        'warehouse_id' => $warehouse->id,
        'date' => $date,
        'type' => 'actual_out',
        'quantity' => $quantity,
    ];
    $actualOutDate = '2027-01-11';
    $integerOut = $http('POST', '/a3-report/'.$report->id.'/daily-values',
        $actualOutPayload($actualOutDate, '1'));
    $check($integerOut->getStatusCode() === 302 &&
        $line->dailyValues()->whereDate('date', $actualOutDate)->where('type', 'actual_out')->value('quantity') === '1.000000',
        'Manual Actual Out accepts whole-number quantities.');
    $fractionalOut = $http('POST', '/a3-report/'.$report->id.'/daily-values',
        $actualOutPayload($actualOutDate, '1.5'));
    $check($fractionalOut->getStatusCode() === 422 &&
        $line->dailyValues()->whereDate('date', $actualOutDate)->where('type', 'actual_out')->value('quantity') === '1.000000',
        'Manual Actual Out rejects new fractional quantities.');
    $legacyOutDate = '2027-01-12';
    $service->saveDailyValue($report->fresh(), [
        ...$actualOutPayload($legacyOutDate, '1.5'),
        'revision' => $report->fresh()->revision,
    ]);
    $unchangedFractionalOut = $http('POST', '/a3-report/'.$report->id.'/daily-values',
        $actualOutPayload($legacyOutDate, '1.500000'));
    $check($unchangedFractionalOut->getStatusCode() === 302 &&
        $line->dailyValues()->whereDate('date', $legacyOutDate)->where('type', 'actual_out')->value('quantity') === '1.500000',
        'Existing fractional Actual Out values can be preserved without allowing fractional edits.');
    foreach (['schedule_receipt', 'actual_receipt'] as $type) {
        $fractionalDaily = $http('POST', '/a3-report/'.$report->id.'/daily-values',
            [...$actualOutPayload('2027-01-13', '1.5'), 'type' => $type]);
        $check($fractionalDaily->getStatusCode() === 422,
            ucfirst(str_replace('_', ' ', $type)).' manual input rejects fractional quantities.');
    }
    $transferWarehouse = Warehouse::create([
        'code' => 'A3-FRACTIONAL-TRANSFER', 'name' => 'Fractional transfer check', 'is_active' => true,
    ]);
    $fractionalTransfer = $http('POST', '/a3-report/'.$report->id.'/warehouse-transfers', [
        'revision' => $report->fresh()->revision,
        'planning_revision' => PlanningState::current()->revision,
        'line_id' => $line->id,
        'date' => '2027-01-13',
        'from_warehouse_id' => $warehouse->id,
        'to_warehouse_id' => $transferWarehouse->id,
        'quantity' => '1.5',
    ]);
    $check($fractionalTransfer->getStatusCode() === 422,
        'Manual transfers reject fractional quantities.');

    echo 'Passed '.$checks." isolated A3 report checks.\n";
} finally {
    auth()->guard('web')->forgetUser();
}
