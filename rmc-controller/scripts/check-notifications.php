<?php

use App\Models\A3Holiday;
use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\Permission;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Role;
use App\Models\SalesOrderRow;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\A3OutImportService;
use App\Services\A3ReportService;
use App\Services\A3ScheduleReceiptImportService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\PlanningLockService;
use App\Services\SalesOrderManagementService;
use App\Services\SalesOrderManualService;
use App\Services\UnitManagementService;
use App\Services\WorkspaceNotification;
use App\Services\WorkspaceNotificationService;
use Carbon\Carbon;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

// All application data stays in memory; generated workbooks live in a unique temp directory.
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
Carbon::setTestNow(Carbon::parse('2026-11-24 12:00:00', config('app.timezone')));
$temp = sys_get_temp_dir().'/rmc-notifications-'.bin2hex(random_bytes(8));
mkdir($temp);
config(['filesystems.disks.local.root' => $temp]);
Storage::forgetDisk('local');
$checks = 0;
$check = function (bool $condition, string $message) use (&$checks) {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$countKind = function (string $kind): int {
    return DB::table('notifications')->get(['data'])->filter(
        fn ($notification) => (json_decode($notification->data, true)['kind'] ?? null) === $kind,
    )->count();
};
$reject = function (callable $callback, string $message) use ($check) {
    try {
        $callback();
    } catch (ValidationException) {
        $check(true, $message);

        return;
    }
    throw new RuntimeException($message);
};
$workbook = function (array $headers, array $rows) use ($temp) {
    $path = $temp.'/'.bin2hex(random_bytes(5)).'.xlsx';
    $book = new Spreadsheet;
    $book->getActiveSheet()->fromArray([$headers, ...$rows], null, 'A1', true);
    (new Xlsx($book))->save($path);
    $book->disconnectWorksheets();

    return $path;
};
try {
    $check(Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]) === 0, 'Fresh migrations succeed.');
    app(RolePermissionSeeder::class)->run();
    $makeUser = function (string $name, ?string $role, bool $active = true, ?int $warehouseId = null) {
        $user = User::create([
            'name' => $name, 'email' => $name.'@example.invalid',
            'password' => bin2hex(random_bytes(20)), 'is_active' => $active, 'warehouse_id' => $warehouseId,
        ]);
        if ($role) {
            $user->roles()->attach(Role::where('name', $role)->firstOrFail());
        }

        return $user->fresh();
    };
    $admin = $makeUser('AdminCheck', 'Admin');
    $viewer = $makeUser('ViewerCheck', 'Viewer');
    $warehouse = $makeUser('WarehouseCheck', 'Warehouse', true, Warehouse::where('code', 'UTAMA')->firstOrFail()->id);
    $denied = $makeUser('DeniedCheck', null);
    $inactive = $makeUser('InactiveCheck', 'Viewer', false);
    auth()->guard('web')->setUser($admin);
    $batch = ImportBatch::create(['user_id' => $admin->id, 'type' => 'BOM', 'mode' => 'manual', 'status' => 'committed',
        'filename' => 'notification-fixture', 'file_hash' => str_repeat('a', 64), 'headers' => [], 'header_mapping' => [], 'summary' => [], 'committed_at' => now()]);
    // Raw BOM fixtures bypass the normal BOM writer, so register their unit explicitly.
    app(UnitManagementService::class)->register('KG');
    foreach (['IMPORT', 'LOCAL'] as $source) {
        BomMaster::create(completeBomFixture(['import_batch_id' => $batch->id, 'part_no_fg_erp' => 'FG-1', 'part_no_erp' => 'MAT-1',
            'source' => $source, 'unit' => 'KG', 'use' => '1', 'snp' => '1', 'is_current' => true, 'is_active' => true]));
    }
    $notifications = app(WorkspaceNotificationService::class);
    $manual = app(SalesOrderManualService::class);
    $master = app(BomMasterService::class);
    $data = completeSoFixture(['revision' => PlanningState::current()->revision, 'mode' => 'upsert', 'base_month' => '2026-11', 'end_month' => '2026-12',
        'customer_code' => 'C-1', 'customer_name' => 'Customer', 'erp_no' => 'FG-1', 'part_no' => 'PART-1',
        'quantities' => ['2026-11-01' => '10', '2026-12-01' => '20']]);
    $manual->validate(completeSoFixture($data));
    $check(DB::table('notifications')->count() === 0, 'Manual preview sends no notification.');
    $order = $manual->save(completeSoFixture($data), $master->revision());
    $check($admin->notifications()->count() === 2 && $viewer->notifications()->count() === 2, 'Manual input sends one notification per changed month to eligible users.');
    $check($denied->notifications()->count() === 0 && $inactive->notifications()->count() === 0, 'Ineligible and inactive users receive nothing.');
    $count = DB::table('notifications')->count();
    $data['revision'] = PlanningState::current()->revision;
    $order = $manual->save(completeSoFixture($data), $master->revision());
    $check(DB::table('notifications')->count() === $count, 'Identical manual save stays quiet despite new batch IDs.');
    $reject(fn () => $manual->save(completeSoFixture($data), $master->revision()), 'Stale manual input is rejected.');
    $check(DB::table('notifications')->count() === $count, 'Rejected save leaves no notification.');
    $data = [...$data, 'revision' => PlanningState::current()->revision, 'end_month' => '2026-11', 'quantities' => ['2026-11-01' => '8.000000']];
    $order = $manual->save(completeSoFixture($data), $master->revision());
    $check(DB::table('notifications')->count() === $count + 2, 'Only the changed month is announced.');
    $item = $admin->notifications()->latest()->get()->first(fn ($item) => $item->data['updated'] === 1);
    $check($item !== null && $item->data['month'] === '2026-11-01', 'SO summary identifies changed identities and period.');

    $change = $item->data['changes'][0];
    $check($change['erp_no'] === 'FG-1' && $change['quantity_before'] === '10.000000' &&
        $change['quantity_after'] === '8.000000' && $change['difference'] === '-2.000000', 'Manual change preserves ERP and exact before/after/difference.');
    $check(WorkspaceNotification::formatQuantity('999999999999.123456', true) === '+999,999,999,999.123456' &&
        WorkspaceNotification::formatQuantity('-0.000001', true) === '-0.000001' &&
        WorkspaceNotification::formatQuantity('0.000000', true) === '0', 'Quantity labels preserve large values, tiny differences and zero.');

    // Exercise the real Excel commit path, including identical import and whole-month revision.
    $imports = app(ImportService::class);
    $fields = array_replace(array_fill_keys(array_values(ExcelHeaderMapper::SO), null), completeSoFixture(['erp_no' => 'FG-1']));
    $fields = completeSoFixture([...$fields, 'customer_code' => 'C-1', 'customer_name' => 'Customer', 'erp_no' => 'FG-1', 'part_no' => 'PART-1']);
    $soBook = $workbook([...array_keys(ExcelHeaderMapper::SO), 'Nov-26'], [[...array_values($fields), '8.000000']]);
    $preview = $imports->preview('SO', ['base_month' => '2026-11', 'end_month' => '2026-11', 'mode' => 'upsert', 'reuse_file' => true], $soBook);
    $count = DB::table('notifications')->count();
    $check($preview->failed_rows === 0 && ! ($preview->summary['errors'] ?? []), 'SO Excel fixture passes preview.');
    $imports->commit($preview);
    $check(DB::table('notifications')->count() === $count, 'Identical Excel import emits no notification.');
    $fields['customer_code'] = 'C-2';
    $soBook = $workbook([...array_keys(ExcelHeaderMapper::SO), 'Nov-26'], [[...array_values($fields), '9']]);
    $preview = $imports->preview('SO', ['base_month' => '2026-11', 'end_month' => '2026-11', 'mode' => 'revise'], $soBook);
    $check(DB::table('notifications')->count() === $count, 'Excel preview is quiet.');
    $imports->commit($preview);
    $check(DB::table('notifications')->count() === $count + 2, 'Whole-month revision emits one event per recipient.');
    $payloads = $admin->notifications()->get()->pluck('data');
    $check($payloads->contains(fn ($d) => ($d['added'] ?? 0) === 1 && ($d['removed'] ?? 0) === 1), 'Revision reports additions and removals.');

    $a3 = app(A3ReportService::class);
    $period = PlanningPeriod::whereDate('month', '2026-11-01')->firstOrFail();
    $a3ChangesBeforeReport = $countKind('a3.changed');
    $reportData = $a3->report($period, null);
    $check($countKind('a3.changed') === $a3ChangesBeforeReport &&
        ! $warehouse->notifications()->get()->contains(fn ($item) => $item->data['kind'] === 'a3.changed'),
        'Creating an A3 report stays quiet while initializing its baseline.');
    $importLine = $reportData['rows']->firstWhere('source.source', 'IMPORT')['line'];
    $localLine = $reportData['rows']->firstWhere('source.source', 'LOCAL')['line'];
    $sources = [$importLine->id => 'IMPORT', $localLine->id => 'LOCAL'];
    $settings = function ($line, string $beginning, string $min) use ($a3, $sources) {
        $report = $line->report()->first();
        $a3->saveMaterialSettings($report, ['revision' => $report->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $line->id, 'source' => $sources[$line->id], 'beginning_stock' => $beginning, 'minimum_stock' => $min, 'maximum_stock' => '100']);
    };
    $daily = function ($line, string $date, string $type, string $qty) use ($a3, $sources) {
        $report = $line->report()->first();
        $a3->saveDailyValue($report, ['revision' => $report->revision, 'planning_revision' => PlanningState::current()->revision,
            'line_id' => $line->id, 'source' => $sources[$line->id], 'date' => $date, 'type' => $type, 'quantity' => $qty]);
    };
    $scheduleFile = $workbook(array_keys(A3ScheduleReceiptImportService::HEADERS), [
        ['IMPORT', 'MAT-1', 'KG', '3', 'INV-1', 'Schedule notification check'],
    ]);
    $scheduleImports = app(A3ScheduleReceiptImportService::class);
    $a3ChangesBeforeScheduleImport = $countKind('a3.changed');
    $schedulePreview = $scheduleImports->preview($scheduleFile, ['date' => '2026-11-26']);
    $check($schedulePreview->failed_rows === 0 && $countKind('a3.changed') === $a3ChangesBeforeScheduleImport,
        'Schedule Receipt import preview does not notify.');
    $scheduleImports->commit($schedulePreview);
    $check($countKind('a3.changed') === $a3ChangesBeforeScheduleImport + 3,
        'Committed Schedule Receipt import notifies A3 viewers.');
    $scheduleNotification = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.changed' &&
        collect($item->data['changes'] ?? [])->contains(fn ($change) => ($change['field'] ?? '') === 'Schedule Receipt' &&
            ($change['part_no_erp'] ?? '') === 'MAT-1' && ($change['date'] ?? '') === '2026-11-26'));
    $scheduleDetails = $scheduleNotification ? collect($scheduleNotification->data['changes'])->firstWhere('field', 'Schedule Receipt') : null;
    $check($scheduleDetails !== null && $scheduleDetails['source'] === 'IMPORT' &&
        $scheduleDetails['before'] === '0.000000' && $scheduleDetails['after'] === '3.000000' &&
        $scheduleDetails['difference'] === '3.000000',
        'Schedule Receipt import notification includes ERP, SOURCE, and exact quantity details.');
    $report = $importLine->report()->first();
    $a3ChangesBeforeHoliday = $countKind('a3.changed');
    $a3->storeHoliday($report, ['revision' => $report->revision, 'planning_revision' => PlanningState::current()->revision,
        'date' => '2026-11-27', 'name' => 'Notification check']);
    $check($countKind('a3.changed') === $a3ChangesBeforeHoliday + 3,
        'Adding an A3 holiday notifies A3 viewers.');
    $holidayNotification = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.changed' &&
        collect($item->data['changes'] ?? [])->contains(fn ($change) => ($change['field'] ?? '') === 'Hari libur'));
    $holidayPresentation = $holidayNotification
        ? WorkspaceNotification::presentation($holidayNotification->data)
        : [];
    $check(($holidayPresentation['cards'][0]['label'] ?? null) === 'Hari libur' &&
        ($holidayPresentation['cards'][0]['value'] ?? null) === 'Notification check',
        'Holiday notifications render their date and name without quantity formatting.');
    $holiday = A3Holiday::whereDate('date', '2026-11-27')->firstOrFail();
    $report->refresh();
    $a3ChangesBeforeHolidayDelete = $countKind('a3.changed');
    $a3->deleteHoliday($report, $holiday, ['revision' => $report->revision,
        'planning_revision' => PlanningState::current()->revision]);
    $check($countKind('a3.changed') === $a3ChangesBeforeHolidayDelete + 3,
        'Deleting an A3 holiday notifies A3 viewers.');
    $count = $countKind('a3.minimum');
    $a3ChangesBeforeWrites = $countKind('a3.changed');
    $notifications->syncLowStock();
    $check($countKind('a3.minimum') === $count, 'Missing beginning and MIN are not low stock.');
    $settings($importLine, '10', '5');
    $settings($localLine, '10', '5');
    $daily($importLine, '2026-11-24', 'schedule_receipt', '50');
    $check($countKind('a3.changed') === $a3ChangesBeforeWrites + 3,
        'Daily Schedule Receipt changes notify A3 viewers; material settings stay quiet.');
    $check($countKind('a3.minimum') === $count, 'Healthy stock and scheduled receipts do not trigger low-stock alerts.');
    $daily($importLine, '2026-11-24', 'actual_out', '5');
    $a3ChangesAfterOut = $countKind('a3.changed');
    $check($a3ChangesAfterOut === $a3ChangesBeforeWrites + 6, 'Actual Out changes notify A3 viewers.');
    $actualOutChange = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.changed' &&
        collect($item->data['changes'] ?? [])->contains(fn ($change) => str_contains($change['field'] ?? '', 'Actual Out') &&
            ($change['part_no_erp'] ?? '') === 'MAT-1' && ($change['date'] ?? '') === '2026-11-24'));
    $actualOutDetails = $actualOutChange
        ? collect($actualOutChange->data['changes'])->first(fn ($change) => str_contains($change['field'] ?? '', 'Actual Out'))
        : null;
    $check($actualOutDetails !== null && $actualOutDetails['source'] === 'IMPORT' &&
        $actualOutDetails['before'] === '0.000000' && $actualOutDetails['after'] === '5.000000' &&
        $actualOutDetails['difference'] === '5.000000',
        'A3 notification identifies ERP, SOURCE, date, and exact before/after/difference quantities.');
    $check($countKind('a3.minimum') === $count + 3 &&
        $warehouse->notifications()->get()->contains(fn ($item) => $item->data['kind'] === 'a3.minimum'),
        'Exact equality with MIN notifies active A3 viewers, including Warehouse.');
    $minimumNotification = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.minimum');
    $minimumPresentation = $minimumNotification
        ? WorkspaceNotification::presentation($minimumNotification->data)
        : [];
    $check(($minimumPresentation['title'] ?? null) === 'Peringatan MIN' &&
        str_contains($minimumPresentation['message'] ?? '', 'batas MIN') &&
        ($minimumPresentation['cards'][0]['metrics'][0]['label'] ?? null) === 'Batas MIN',
        'Low-stock notification explicitly explains the MIN threshold.');
    $maximumCount = $countKind('a3.maximum');
    $a3->saveMaterialSettings($localLine->report()->first(), [
        'revision' => $localLine->report()->first()->revision, 'planning_revision' => PlanningState::current()->revision,
        'line_id' => $localLine->id, 'source' => 'LOCAL', 'maximum_stock' => '5',
    ]);
    $maximumNotification = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.maximum' &&
        $item->data['material_key'] === $localLine->material_key);
    $maximumPresentation = $maximumNotification ? WorkspaceNotification::presentation($maximumNotification->data) : [];
    $check($countKind('a3.maximum') === $maximumCount + 3 && $maximumNotification !== null &&
        $maximumNotification->data['stock'] === '10.000000' && $maximumNotification->data['maximum'] === '5.000000' &&
        ($maximumPresentation['title'] ?? null) === 'Peringatan MAX' &&
        ($maximumPresentation['cards'][0]['metrics'][0]['label'] ?? null) === 'Batas MAX',
        'Stock at or above MAX creates an A3 alert with the current stock and MAX threshold.');
    $a3->saveMaterialSettings($localLine->report()->first(), [
        'revision' => $localLine->report()->first()->revision, 'planning_revision' => PlanningState::current()->revision,
        'line_id' => $localLine->id, 'source' => 'LOCAL', 'maximum_stock' => '11',
    ]);
    $maximumRecovered = $maximumNotification?->fresh();
    $maximumShown = $maximumRecovered ? WorkspaceNotification::presentation($maximumRecovered->data) : [];
    $check($countKind('a3.maximum') === $maximumCount + 3 &&
        ($maximumRecovered?->data['alert_status'] ?? null) === 'recovered' &&
        str_contains($maximumShown['title'] ?? '', 'Sudah normal'),
        'Stock below MAX recovers the existing MAX alert without creating a duplicate.');
    $notifications->syncLowStock();
    $daily($importLine, '2026-11-24', 'actual_out', '6');
    $a3ChangesAfterUpdate = $countKind('a3.changed');
    $check($countKind('a3.minimum') === $count + 3, 'Polling and remaining below MIN do not repeat low-stock alerts.');
    $check($a3ChangesAfterUpdate === $a3ChangesAfterOut, 'Repeated Actual Out edits update one notification without a new item.');
    $daily($importLine, '2026-11-24', 'actual_out', '6');
    $check($countKind('a3.changed') === $a3ChangesAfterUpdate, 'Saving an unchanged daily value does not duplicate A3 change notifications.');
    DB::beginTransaction();
    $clockBeforeMinimumChecks = Carbon::getTestNow();
    try {
        $settings($importLine, '500', '100');
        $daily($importLine, '2026-11-24', 'actual_out', '450');
        $minQuery = fn ($account) => $account->notifications()->where('data->kind', 'a3.minimum')
            ->where('data->material_key', $importLine->material_key);
        $liveMinimum = $minQuery($admin)->where('data->alert_status', 'active')->firstOrFail();
        $liveId = $liveMinimum->id;
        $firstKey = $liveMinimum->data['alert_key'];
        $initialMinCount = $countKind('a3.minimum');
        $check($liveMinimum->data['stock'] === '50.000000' && $liveMinimum->data['minimum'] === '100.000000',
            'On Hand 500 minus Actual Out 450 creates MIN with stock 50 and MIN 100.');
        $liveMinimum->markAsRead();
        $originalReadAt = $liveMinimum->fresh()->read_at->toDateTimeString();
        $originalCreatedAt = $liveMinimum->created_at->toDateTimeString();
        $a3History = $countKind('a3.changed');
        $daily($importLine, '2026-11-24', 'actual_out', '400');
        $updatedMinimum = $liveMinimum->fresh();
        $check($updatedMinimum->id === $liveId && $updatedMinimum->data['stock'] === '100.000000' &&
            $updatedMinimum->data['alert_status'] === 'active' && $countKind('a3.minimum') === $initialMinCount,
            'Editing Actual Out to 400 updates the same MIN at equality without duplicates.');
        $check($updatedMinimum->read_at->toDateTimeString() === $originalReadAt && $updatedMinimum->created_at->toDateTimeString() === $originalCreatedAt,
            'Quantity updates preserve read status and original notification date.');
        $viewerMinimum = $minQuery($viewer)->where('data->alert_key', $firstKey)->firstOrFail();
        $check($viewerMinimum->data['stock'] === '100.000000' && $viewerMinimum->read_at === null,
            'Unread recipients remain unread and receive the latest quantity too.');
        $check($countKind('a3.changed') === $a3History, 'Repeated Actual Out edits retain one history notification.');
        $changesBeforeRepeat = $countKind('a3.changed');
        $daily($importLine, '2026-11-24', 'actual_out', '400');
        $notifications->syncLowStock();
        $check($countKind('a3.minimum') === $initialMinCount && $countKind('a3.changed') === $changesBeforeRepeat,
            'Identical saves and polling add neither MIN nor Actual Out duplicates.');
        $daily($importLine, '2026-11-24', 'actual_out', '399');
        $recovered = $liveMinimum->fresh();
        $shown = WorkspaceNotification::presentation($recovered->data);
        $check($recovered->data['alert_status'] === 'recovered' && $recovered->data['stock'] === '101.000000' &&
            ! empty($recovered->data['recovered_at']) && str_contains($shown['title'], 'Sudah pulih') && $shown['severity'] === 'success',
            'Stock above MIN marks the existing alert recovered with its current balance.');
        $check($recovered->read_at->toDateTimeString() === $originalReadAt && $countKind('a3.minimum') === $initialMinCount,
            'Recovery creates no new MIN and does not reset read status.');
        $daily($importLine, '2026-11-24', 'actual_out', '450');
        $nextMinimum = $minQuery($admin)->where('data->alert_status', 'active')->firstOrFail();
        $check($nextMinimum->id !== $liveId && $nextMinimum->data['alert_key'] !== $firstKey && $nextMinimum->read_at === null &&
            $countKind('a3.minimum') === $initialMinCount + 3, 'Re-entering MIN creates a fresh episode on the same day.');
        $check($liveMinimum->fresh()->data['stock'] === '101.000000', 'Recovered history stays unchanged during the new episode.');
        $notifications->dismissNotifications($admin->notifications()->whereKey($nextMinimum->id));
        $dismissed = $nextMinimum->fresh()->data['dismissed_at'];
        $daily($importLine, '2026-11-24', 'actual_out', '460');
        $check($nextMinimum->fresh()->data['stock'] === '40.000000' && $nextMinimum->fresh()->data['dismissed_at'] === $dismissed &&
            $countKind('a3.minimum') === $initialMinCount + 3, 'Dismissed MIN updates quietly without being recreated.');
        $daily($importLine, '2026-11-24', 'actual_out', '390');
        $daily($importLine, '2026-11-24', 'actual_out', '450');
        $thirdMinimum = $minQuery($admin)->where('data->alert_status', 'active')->firstOrFail();
        $check($thirdMinimum->id !== $nextMinimum->id && empty($thirdMinimum->data['dismissed_at']) &&
            $thirdMinimum->read_at === null && $countKind('a3.minimum') === $initialMinCount + 6,
            'A dismissed previous episode does not suppress a new low-stock episode.');
        $legacy = $thirdMinimum->data;
        unset($legacy['alert_status'], $legacy['alert_key']);
        $thirdMinimum->forceFill(['data' => $legacy])->save();
        $daily($importLine, '2026-11-24', 'actual_out', '440');
        $check($thirdMinimum->fresh()->data['stock'] === '60.000000' &&
            $thirdMinimum->fresh()->data['alert_status'] === 'active', 'Legacy MIN payloads update in place without a migration.');
        $payloadBeforeRollback = $thirdMinimum->fresh()->data;
        DB::beginTransaction();
        try {
            $daily($importLine, '2026-11-24', 'actual_out', '390');
            $check($thirdMinimum->fresh()->data['alert_status'] === 'recovered', 'Recovery participates in the surrounding transaction.');
        } finally {
            DB::rollBack();
        }
        $check($thirdMinimum->fresh()->data === $payloadBeforeRollback &&
            (bool) DB::table('a3_stock_alert_states')->where('material_key', $importLine->material_key)->value('is_low'),
            'Rollback restores both MIN notification payload and low-stock state.');
        Carbon::setTestNow('2026-11-25 12:00:00');
        $notifications->syncLowStock();
        $check($thirdMinimum->fresh()->data['date'] === '2026-11-25' && $countKind('a3.minimum') === $initialMinCount + 6,
            'An active MIN updates across dates without creating another alert.');
    } finally {
        Carbon::setTestNow($clockBeforeMinimumChecks);
        DB::rollBack();
    }
    if (in_array('--minimum-only', $argv ?? [], true)) {
        DB::beginTransaction();
    try {
        $input = new \App\Models\ImportCalculationInput;
        $input->forceFill(['id' => 999999]);
        $audit = app(\App\Services\AuditLogService::class);
        $calculation = app(\App\Services\ImportCalculationService::class);
        $visible = fn ($plan, $closed = null) => [[
            'months' => ['2027-01-01' => ['input' => $input, 'plan' => $plan, 'closed_id' => $closed]],
        ]];
        $check($calculation->poChanges($visible('150')) === [], 'PO has no invented comparison without history.');
        $audit->record('calculation.import.plan', $input, ['plan_quantity' => '100'], ['plan_quantity' => '150']);
        $change = $calculation->poChanges($visible('150'))[$input->id] ?? null;
        $check($change !== null && $change['direction'] === 'up' && str_contains($change['description'], '100')
            && str_contains($change['description'], '150'), 'PO tooltip shows the saved before and after quantities.');
        $check($calculation->poChanges($visible('200')) === [], 'PO does not display a stale comparison.');
        $check($calculation->poChanges($visible('150', 1)) === [], 'Closed months do not show active PO change indicators.');
        $audit->record('calculation.import.plan', $input, ['plan_quantity' => '150'], ['plan_quantity' => '0']);
        $check(($calculation->poChanges($visible('0'))[$input->id]['direction'] ?? null) === 'down',
            'Latest PO history is used and zero quantities are supported.');
        $audit->record('calculation.import.plan', $input, ['plan_quantity' => '0'], ['plan_quantity' => '0']);
        $check($calculation->poChanges($visible('0')) === [], 'Unchanged PO has no change marker.');

        $old = ['material_key' => 'PO-TEST', 'part_no_erp' => 'PO-TEST', 'source' => 'IMPORT',
            'unit' => 'PCS', 'month' => '2027-01-01', 'forecast' => '100', 'stock_level' => '2',
            'target_level' => '2', 'plan' => '100'];
        $new = [...$old, 'target_level' => '3', 'plan' => '150'];
        app(WorkspaceNotificationService::class)->calculationChanged(['po' => $old], ['po' => $new]);
        $notice = $admin->notifications()->latest()->firstOrFail();
        $poCard = collect($notice->data['cards'])->firstWhere('label', 'PO');
        $check($poCard !== null && str_contains($poCard['value'], '100') && str_contains($poCard['value'], '150'),
            'Calculation notification includes PO before and after a stock target change.');
    } finally {
        DB::rollBack();
    }

    echo 'Passed '.$checks." isolated notification and MIN lifecycle checks.\n";

        return;
    }
    $daily($localLine, '2026-11-24', 'actual_out', '5');
    $check($countKind('a3.minimum') === $count + 6, 'LOCAL and IMPORT with the same ERP/unit have independent transitions.');
    $daily($importLine, '2026-11-24', 'actual_receipt', '10');
    $daily($importLine, '2026-11-25', 'actual_out', '10');
    $check($countKind('a3.minimum') === $count + 6, 'Tomorrow actual out does not trigger today.');
    Carbon::setTestNow(Carbon::parse('2026-11-25 12:00:00', config('app.timezone')));
    $notifications->syncLowStock();
    $check($countKind('a3.minimum') === $count + 9, 'Date advancement detects the next genuine low-stock transition.');
    $reject(fn () => $daily($importLine, '2026-11-25', 'actual_out', '100'), 'Negative stock transaction is rejected.');
    $check($countKind('a3.minimum') === $count + 9, 'Failed A3 write leaves no low-stock notification.');
    $daily($importLine, '2026-11-25', 'actual_out', '0');
    $outFile = $workbook(['SOURCE', 'PART NO ERP', 'UNIT', 'QTY KELUAR'], [['IMPORT', 'MAT-1', 'KG', '9']]);
    $out = app(A3OutImportService::class);
    $preview = $out->preview($outFile, ['date' => '2026-11-25', 'source' => 'IMPORT']);
    $check($preview->failed_rows === 0 && $countKind('a3.minimum') === $count + 9, 'Actual Out preview is quiet.');
    $a3ChangesBeforeImport = $countKind('a3.changed');
    $out->commit($preview);
    $check($countKind('a3.changed') === $a3ChangesBeforeImport + 3, 'Committed Actual Out import notifies A3 viewers.');
    $outNotification = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.changed' &&
        collect($item->data['changes'] ?? [])->contains(fn ($change) => ($change['field'] ?? '') === 'Actual Out' &&
            ($change['part_no_erp'] ?? '') === 'MAT-1' && ($change['date'] ?? '') === '2026-11-25'));
    $outDetails = $outNotification ? collect($outNotification->data['changes'])->firstWhere('field', 'Actual Out') : null;
    $check($outDetails !== null && $outDetails['before'] === '0.000000' && $outDetails['after'] === '9.000000' &&
        $outDetails['difference'] === '9.000000',
        'Actual Out import notification includes ERP and exact quantity details.');
    $check($countKind('a3.minimum') === $count + 12, 'Actual Out import triggers MIN after committed balances.');
    $out->commit($preview->fresh());
    $check($countKind('a3.changed') === $a3ChangesBeforeImport + 3, 'Repeated A3 commit does not duplicate change notifications.');
    $check($countKind('a3.minimum') === $count + 12, 'Repeated A3 commit does not duplicate alerts.');

    $a3ChangesBeforeFuture = $countKind('a3.changed');
    $future = $a3->report(PlanningPeriod::whereDate('month', '2026-12-01')->firstOrFail(), null);
    $check($countKind('a3.changed') === $a3ChangesBeforeFuture, 'Creating a future A3 report stays quiet.');
    $futureLine = $future['rows']->firstWhere('source.source', 'IMPORT')['line'];
    $futureReport = $futureLine->report()->first();
    $a3ChangesBeforeSettings = $countKind('a3.changed');
    $a3->saveMaterialSettings($futureReport, ['revision' => $futureReport->revision, 'planning_revision' => PlanningState::current()->revision,
        'line_id' => $futureLine->id, 'minimum_stock' => '100', 'maximum_stock' => '100']);
    $check($countKind('a3.changed') === $a3ChangesBeforeSettings, 'Future A3 settings changes stay quiet.');
    $notifications->syncLowStock();
    $check($countKind('a3.minimum') === $count + 12, 'A future report does not replace the current actual balance.');
    $beforeRollbackChanges = $countKind('a3.changed');
    $beforeRollbackMinimum = $countKind('a3.minimum');
    $daily($importLine, '2026-11-25', 'actual_out', '0');
    $afterRollbackSetup = $countKind('a3.changed');
    $check($afterRollbackSetup >= $beforeRollbackChanges,
        'The changed Actual Out has one notification before the rollback scenario.');
    DB::beginTransaction();
    $daily($importLine, '2026-11-25', 'actual_out', '9');
    DB::rollBack();
    $check($countKind('a3.changed') === $afterRollbackSetup &&
        $countKind('a3.minimum') === $beforeRollbackMinimum, 'Outer rollback also removes notifications and alert-state changes.');
    $daily($importLine, '2026-11-25', 'actual_out', '9');
    $check($countKind('a3.changed') === $afterRollbackSetup &&
        $countKind('a3.minimum') === $beforeRollbackMinimum + 3, 'Rollback does not suppress later valid A3 and low-stock notifications.');

    $otherUnreadIds = $admin->unreadNotifications()->where('id', '!=', $actualOutChange->id)->pluck('id');
    $admin->notifications()->where('id', '!=', $actualOutChange->id)->update(['read_at' => now()]);
    $kernel = $app->make(HttpKernel::class);
    $cookies = [];
    $http = function (string $method, string $uri, array $payload = []) use ($kernel, &$cookies) {
        $response = $kernel->handle(Request::create($uri, $method, $payload, $cookies, [], ['HTTP_ACCEPT' => 'application/json']));
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $feed = $http('GET', '/notifications/feed');
    $feedData = json_decode($feed->getContent(), true);
    $admin->notifications()->whereIn('id', $otherUnreadIds)->update(['read_at' => null]);
    $check($feed->getStatusCode() === 200 && count($feedData['items']) === min(10, $admin->notifications()->count()), 'Feed returns bounded latest items.');
    $a3FeedItem = collect($feedData['items'])->first(fn ($item) => $item['kind'] === 'a3.changed' &&
        collect($item['cards'] ?? [])->contains(fn ($card) => ($card['part'] ?? null) === 'MAT-1' &&
            ($card['label'] ?? '') === 'Actual Out' && str_contains($card['context'] ?? '', '2026-11-24')));
    $a3ChangeCard = $a3FeedItem
        ? collect($a3FeedItem['cards'])->first(fn ($card) => ($card['part'] ?? null) === 'MAT-1' &&
            ($card['label'] ?? '') === 'Actual Out' && str_contains($card['context'] ?? '', '2026-11-24'))
        : null;
    $check($a3ChangeCard !== null && isset($a3ChangeCard['part'], $a3ChangeCard['label'], $a3ChangeCard['value']) &&
        $a3ChangeCard['value'] === '6 KG',
        'Notification feed exposes A3 material and quantity change cards.');
    $check(str_contains($feed->headers->get('Cache-Control'), 'no-store'), 'Notification feed cannot be cached.');
    $page = $http('GET', '/notifications');
    $check($page->getStatusCode() === 200 && str_contains($page->getContent(), 'data-notification-bell') &&
        str_contains($page->getContent(), 'Tandai semua dibaca'), 'Bell and paginated history render.');
    $check(str_contains($page->getContent(), 'MAT-1') &&
        str_contains($page->getContent(), 'Actual Out') && str_contains($page->getContent(), 'Sisa On Hand'),
        'Notification history displays A3 material and stock change cards.');
    $foreign = $viewer->notifications()->first();
    $check($http('POST', '/notifications/'.$foreign->id.'/open')->getStatusCode() === 404 && $foreign->fresh()->read_at === null, 'Opening another user notification is rejected.');
    $own = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.minimum');
    $opened = $http('POST', '/notifications/'.$own->id.'/open');
    $check($opened->getStatusCode() === 302 && str_contains($opened->headers->get('Location'), '/a3-report?') && $own->fresh()->read_at !== null, 'Opening own MIN notification marks read and links to A3.');
    $ownA3Change = $actualOutChange;
    $openedA3Change = $http('POST', '/notifications/'.$ownA3Change->id.'/open');
    $check($openedA3Change->getStatusCode() === 302 && str_contains($openedA3Change->headers->get('Location'), '/a3-report?') &&
        $ownA3Change->fresh()->read_at !== null, 'Opening an A3 change notification marks it read and opens its report month.');
    $ownSo = $admin->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'so.changed');
    $check($http('POST', '/notifications/'.$ownSo->id.'/open')->getStatusCode() === 302 && $ownSo->fresh()->read_at !== null, 'SO notification opens its period and is marked read.');
    $check($http('GET', '/notifications/'.$ownSo->id.'/open')->getStatusCode() === 405, 'Opening and read changes require POST.');
    $check($http('POST', '/notifications/read-all')->getStatusCode() === 204 && $admin->unreadNotifications()->count() === 0 && $viewer->unreadNotifications()->count() > 0, 'Read all affects only the authenticated user.');
    $count = DB::table('notifications')->count();
    $http('GET', '/notifications/feed');
    $check(DB::table('notifications')->count() === $count, 'Reading and polling do not regenerate an active MIN alert.');
    auth()->guard('web')->setUser($denied);
    $check($http('GET', '/notifications/feed')->getStatusCode() === 403 && $http('GET', '/notifications')->getStatusCode() === 403, 'Users without data permission cannot access notifications.');
    auth()->guard('web')->setUser($warehouse);
    $check($http('GET', '/notifications')->getStatusCode() === 200 &&
        $http('GET', '/notifications/feed')->getStatusCode() === 200, 'A3-only users can open notification history and feed.');
    $warehouseA3 = $warehouse->notifications()->get()->first(fn ($item) => $item->data['kind'] === 'a3.changed');
    $check($warehouseA3 !== null && $http('POST', '/notifications/'.$warehouseA3->id.'/open')->getStatusCode() === 302,
        'A3-only users can open their A3 change notifications.');
    $warehouseRole = Role::where('name', 'Warehouse')->firstOrFail();
    $importView = Permission::where('name', 'import.view')->firstOrFail();
    $warehouseRole->permissions()->attach($importView);
    $warehouseNotificationCount = $warehouse->notifications()->count();
    app(WorkspaceNotificationService::class)->calculationChanged([], [
        'warehouse-notification-test' => [
            'material_key' => 'warehouse-notification-test', 'part_no_erp' => 'MAT-1',
            'source' => 'IMPORT', 'unit' => 'KG', 'month' => '2026-11',
            'forecast' => '1.000000', 'stock_level' => null, 'target_level' => null,
        ],
    ]);
    $check($warehouse->notifications()->count() === $warehouseNotificationCount,
        'Warehouse users do not receive non-A3 notifications, even with other permissions.');
    $warehouseRole->permissions()->detach($importView);
    $legacyWarehouseNotification = new WorkspaceNotification([
        'kind' => 'so.changed', 'title' => 'Legacy non-A3 notification',
        'message' => 'Should not be visible to Warehouse.', 'severity' => 'info', 'changes' => [],
    ]);
    $warehouse->notify($legacyWarehouseNotification);
    $warehouseFeed = $http('GET', '/notifications/feed');
    $warehouseHistory = $http('GET', '/notifications?category=so');
    $check(! str_contains($warehouseFeed->getContent(), 'Legacy non-A3 notification') &&
        ! str_contains($warehouseHistory->getContent(), 'Legacy non-A3 notification'),
        'Warehouse feed and history hide existing non-A3 notifications.');
    $warehouseA3Page = $http('GET', '/a3-report');
    $check($warehouseA3Page->getStatusCode() === 200 && str_contains($warehouseA3Page->getContent(), 'data-notification-bell'),
        'The A3 page shows the notification bell to A3-only users.');
    auth()->guard('web')->setUser($inactive);
    $check($http('POST', '/notifications/read-all')->getStatusCode() === 403, 'Inactive users cannot mark notifications read.');
    auth()->guard('web')->forgetUser();
    $check($http('GET', '/notifications/feed')->getStatusCode() === 401, 'Guests cannot fetch notifications.');
    auth()->guard('web')->setUser($admin);
    $row = SalesOrderRow::where('customer_code', 'C-2')->latest('id')->firstOrFail();
    $count = DB::table('notifications')->count();
    app(SalesOrderManagementService::class)->delete($row, PlanningState::current()->revision, $period->id);
    $check(DB::table('notifications')->count() === $count + 2, 'SO deletion sends one monthly notification to each recipient.');
    DB::beginTransaction();
    try {
        $beforeImport = $admin->notifications()->count();
        $sample = WorkspaceNotification::a3Change([
            'part_no_erp' => 'BATCH-1', 'field' => 'Actual Receipt', 'status' => 'added',
            'before' => '0', 'after' => '12', 'date' => '2026-11-24',
        ]);
        WorkspaceNotificationService::batchImportChanges(function () use ($report, $sample) {
            app(WorkspaceNotificationService::class)->a3Changed($report, 'import receipt', [$sample]);
            WorkspaceNotificationService::batchImportChanges(function () use ($report, $sample) {
                $sample['part_no_erp'] = 'BATCH-2';
                app(WorkspaceNotificationService::class)->a3Changed($report, 'import receipt', [$sample]);
            });
        });
        $event = $admin->notifications()->get()->first(fn ($item) => ! empty($item->data['import_summary']) && count($item->data['changes']) === 2);
        $check($admin->notifications()->count() === $beforeImport + 1 && $event !== null,
            'Nested multi-row imports create exactly one notification per recipient.');
        $presented = WorkspaceNotification::presentation($event->data);
        $check(count($presented['changes']) === 2 && $presented['cards'] === [] && str_contains($presented['message'], '2 ditambah'),
            'Import presentation keeps all table rows and the summary counts.');
        $html = view('notifications.index', [
            'notifications' => new LengthAwarePaginator([$event], 1, 20),
            'categories' => ['all' => 'Semua', 'a3' => 'A3'], 'counts' => ['all' => 0, 'a3' => 0],
            'category' => 'all', 'status' => 'all', 'search' => '', 'unreadCount' => 1, 'categoryTotal' => 1,
        ])->render();
        $check(str_contains($html, 'Rincian perubahan A3 (2)') && str_contains($html, 'BATCH-2') && str_contains($html, 'Qty sebelum'),
            'Grouped import renders an expandable quantity comparison table.');
        $beforeRollback = $admin->notifications()->count();
        try {
            WorkspaceNotificationService::batchImportChanges(function () use ($report, $sample) {
                app(WorkspaceNotificationService::class)->a3Changed($report, 'import receipt', [$sample]);
                throw new RuntimeException('batch rollback');
            });
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'batch rollback') {
                throw $exception;
            }
        }
        $check($admin->notifications()->count() === $beforeRollback, 'Failed imports emit no partial summary.');
        $calculationBefore = $admin->notifications()->count();
        $snapshot = [];
        for ($i = 1; $i <= 10; $i++) {
            $snapshot['LEVEL-'.$i] = [
                'material_key' => 'LEVEL-'.$i, 'part_no_erp' => 'LEVEL-'.$i,
                'source' => 'IMPORT', 'unit' => 'PCS', 'month' => '2026-11-01',
                'forecast' => null, 'stock_level' => null, 'target_level' => '10',
            ];
        }
        app(WorkspaceNotificationService::class)->calculationChanged([], $snapshot);
        $group = $admin->notifications()->get()->first(fn ($item) => ! empty($item->data['grouped']));
        $check($admin->notifications()->count() === $calculationBefore + 1 && $group !== null &&
            $group->data['material_count'] === 10 && count($group->data['cards']) === 10,
            'Ten imported calculation materials produce one notification with ten details.');
        $check(count(WorkspaceNotification::presentation($group->data)['cards']) === 10,
            'Grouped calculation presentation preserves every material detail.');
        app(WorkspaceNotificationService::class)->calculationChanged($snapshot, $snapshot);
        $check($admin->notifications()->count() === $calculationBefore + 1,
            'Identical calculation reimports do not add notifications.');
        echo "Grouped import checks passed (batching, table, rollback, ten calculation materials, identical reimport).\n";
    } finally {
        DB::rollBack();
    }

    $count = DB::table('notifications')->count();
    $check(Artisan::call('rmc:check-stock-notifications') === 0 && DB::table('notifications')->count() === $count, 'Scheduled command shares idempotent alert checking.');
    DB::beginTransaction();
    try {
        Carbon::setTestNow(Carbon::parse('2026-11-25 12:01:00', config('app.timezone')));
        BomMaster::create(completeBomFixture(['import_batch_id' => $batch->id, 'part_no_fg_erp' => '000-FG-2', 'part_no_erp' => 'MAT-2',
            'source' => 'IMPORT', 'unit' => 'KG', 'use' => '1', 'is_current' => true, 'is_active' => true]));
        $marchData = [...$data, 'base_month' => '2027-03', 'end_month' => '2027-03', 'mode' => 'upsert'];
        foreach (['T-1' => '10', 'T-2' => '20', 'T-3' => '7', 'T-REMOVE' => '0'] as $customer => $quantity) {
            $manual->save(completeSoFixture([...$marchData, 'revision' => PlanningState::current()->revision, 'customer_code' => $customer,
                'erp_no' => $customer === 'T-REMOVE' ? '000-FG-2' : 'FG-1', 'quantities' => ['2027-03-01' => $quantity]]), $master->revision());
        }
        $revisionRows = [];
        foreach (['T-1' => '11.000000', 'T-2' => '19.000000', 'T-3' => '7', 'T-NEW' => '0'] as $customer => $quantity) {
            $row = completeSoFixture([...$fields, 'customer_code' => $customer, 'erp_no' => $customer === 'T-NEW' ? '000-FG-2' : 'FG-1']);
            $revisionRows[] = [...array_values($row), $quantity];
        }
        $file = $workbook([...array_keys(ExcelHeaderMapper::SO), 'Mar-27'], $revisionRows);
        $revision = $imports->preview('SO', ['mode' => 'revise', 'base_month' => '2027-03', 'end_month' => '2027-03'], $file);
        $check($revision->failed_rows === 0 && ! ($revision->summary['errors'] ?? []), 'Multi-identity revision preview is valid.');
        $imports->commit($revision);
        $event = $admin->notifications()->get()->first(fn ($n) => ($n->data['month'] ?? '') === '2027-03-01' && ($n->data['updated'] ?? 0) === 2);
        $check($event !== null && count($event->data['changes']) === 4, 'Revision records only changed identities and retains zero-quantity additions/removals.');
        $changes = collect($event->data['changes'])->keyBy('customer_code');
        $check($changes['T-1']['difference'] === '1.000000' && $changes['T-2']['difference'] === '-1.000000' &&
            $changes['T-1']['erp_no'] === $changes['T-2']['erp_no'], 'Opposite changes for the same ERP remain separate rather than disappearing in a net total.');
        $check(! $changes->has('T-3') && $changes['T-NEW']['status'] === 'added' && $changes['T-REMOVE']['status'] === 'removed' &&
            $changes['T-NEW']['erp_no'] === '000-FG-2', 'Unchanged SO is omitted and ERP leading zeros are preserved.');
        $check($changes['T-NEW']['quantity_before'] === '0.000000' && $changes['T-REMOVE']['quantity_after'] === '0.000000', 'Missing side of additions/removals is represented as zero.');
        $json = json_decode($http('GET', '/notifications/feed')->getContent(), true);
        $previewItem = collect($json['items'])->first(fn ($n) => str_ends_with($n['open_url'], '/'.$event->id.'/open'));
        $check($previewItem !== null && $previewItem['changes_count'] === 4 && count($previewItem['changes']) === 3, 'Dropdown returns three details and the full count.');
        $page = $http('GET', '/notifications');
        $check($page->getStatusCode() === 200 && str_contains($page->getContent(), '+1') &&
            str_contains($page->getContent(), '-1') && str_contains($page->getContent(), '000-FG-2'), 'History renders full before/after/difference details.');
        $storedChanges = $event->data['changes'];
        $manual->save(completeSoFixture([...$marchData, 'revision' => PlanningState::current()->revision, 'customer_code' => 'T-1',
            'customer_name' => '<script>changed</script>', 'quantities' => ['2027-03-01' => '11.000000']]), $master->revision());
        $metadata = $admin->notifications()->get()->first(fn ($n) => collect($n->data['changes'] ?? [])->contains(fn ($c) => ($c['changed_fields'] ?? []) === ['Customer Name']));
        $check($metadata !== null && $metadata->data['changes'][0]['difference'] === '0.000000', 'Metadata-only revision explains changed columns with zero qty difference.');
        $check($event->fresh()->data['changes'] === $storedChanges, 'Later SO edits do not rewrite stored historical differences.');
        $legacy = $admin->notifications()->create(['id' => (string) Str::uuid(), 'type' => WorkspaceNotification::DATABASE_TYPE,
            'data' => ['kind' => 'so.changed', 'title' => 'Legacy SO notification', 'message' => 'Summary without changes', 'period_id' => $period->id]]);
        $json = json_decode($http('GET', '/notifications/feed')->getContent(), true);
        $legacyPreview = collect($json['items'])->first(fn ($n) => $n['title'] === 'Legacy SO notification');
        $check($legacyPreview !== null && $legacyPreview['changes'] === [] && $legacyPreview['changes_count'] === 0 &&
            $http('GET', '/notifications')->getStatusCode() === 200, 'Older notifications without details continue to render.');
    } finally {
        DB::rollBack();
    }
    DB::beginTransaction();
    try {
        $soData = $admin->notifications()->get()->first(fn ($n) => $n->data['kind'] === 'so.changed')->data;
        $minData = $admin->notifications()->get()->first(fn ($n) => $n->data['kind'] === 'a3.minimum')->data;
        $unread = $admin->notifications()->create(['id' => (string) Str::uuid(), 'type' => WorkspaceNotification::DATABASE_TYPE, 'data' => $soData]);
        $read = $admin->notifications()->create(['id' => (string) Str::uuid(), 'type' => WorkspaceNotification::DATABASE_TYPE, 'data' => $minData, 'read_at' => now()]);
        $differentType = $admin->notifications()->create(['id' => (string) Str::uuid(), 'type' => 'OtherNotification', 'data' => $soData]);
        $foreign = $viewer->notifications()->firstOrFail();
        $ordersBefore = DB::table('sales_order_quantities')->orderBy('id')->get()->toJson();
        $alertsBefore = DB::table('a3_stock_alert_states')->orderBy('material_key')->get()->toJson();
        $check($http('DELETE', '/notifications/'.$foreign->id)->getStatusCode() === 404 &&
            $viewer->notifications()->whereKey($foreign->id)->exists() &&
            $http('DELETE', '/notifications/'.$differentType->id)->getStatusCode() === 404 &&
            $admin->notifications()->whereKey($differentType->id)->exists() &&
            $http('DELETE', '/notifications/'.$unread->id)->getStatusCode() === 404 &&
            $admin->notifications()->whereKey($unread->id)->whereNull('read_at')->exists(),
            'Notification delete endpoints are unavailable and stored notifications remain untouched.');
        $count = DB::table('notifications')->count();
        $json = json_decode($http('GET', '/notifications/feed')->getContent(), true);
        $check(DB::table('notifications')->count() === $count &&
            DB::table('sales_order_quantities')->orderBy('id')->get()->toJson() === $ordersBefore &&
            DB::table('a3_stock_alert_states')->orderBy('material_key')->get()->toJson() === $alertsBefore,
            'Refreshing notifications does not change SO/A3 state.');
        $check(count($json['items']) > 0 && ! array_key_exists('delete_url', $json['items'][0]),
            'Dropdown provides notification details without delete actions.');
        $page = $http('GET', '/notifications');
        $check($page->getStatusCode() === 200 && ! str_contains($page->getContent(), 'Hapus notifikasi') &&
            ! str_contains($page->getContent(), 'Hapus semua'), 'History renders without notification delete controls.');
        $expectedDateCount = $admin->notifications()->where('type', WorkspaceNotification::DATABASE_TYPE)
            ->whereNull('data->dismissed_at')->whereDate('created_at', '2026-11-24')->count();
        $dateFiltered = $http('GET', '/notifications', ['date' => '2026-11-24']);
        $check($dateFiltered->getStatusCode() === 200 && str_contains($dateFiltered->getContent(), 'value="2026-11-24"') &&
            str_contains($dateFiltered->getContent(), $expectedDateCount.' notifikasi'),
            'Notification history filters by the selected calendar date.');
    } finally {
        DB::rollBack();
        auth()->guard('web')->setUser($admin);
    }
    echo 'Passed '.$checks." isolated notification checks.\n";
} catch (Throwable $error) {
    fwrite(STDERR, (string) $error.PHP_EOL);
    $failed = true;
} finally {
    Carbon::setTestNow();
    auth()->guard('web')->forgetUser();
    // Only the task-created temp directory is removed through the configured disk.
    Storage::disk('local')->deleteDirectory('imports');
    foreach (glob($temp.'/*.xlsx') as $file) {
        unlink($file);
    }
    if (is_dir($temp)) {
        @rmdir($temp);
    }
}

if (isset($failed)) {
    exit(1);
}
