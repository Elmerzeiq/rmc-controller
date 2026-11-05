<?php

use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ImportCalculationOpening;
use App\Models\ImportCalculationState;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\StockAccount;
use App\Models\StockMovement;
use App\Services\AuditLogService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationService;
use App\Services\ImportService;
use App\Services\StockLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;

// The parent runner provides a private SQLite database; no operational data is used.
$stockPreviousNow = Carbon::getTestNow();
$stockPreviousImmutableNow = CarbonImmutable::getTestNow();
Carbon::setTestNow('2039-01-15 10:00:00');
CarbonImmutable::setTestNow('2039-01-15 10:00:00');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $ledger = app(StockLedgerService::class);
    $calcStock = app(ImportCalculationService::class);
    $check(StockAccount::count() === 0 && StockMovement::count() === 0, 'Daily stock migration must start without example balances or transactions.');
    foreach (['/stock-transactions', '/stock-transactions/create', '/stock-transactions/opening/create'] as $uri) {
        $check($http('GET', $uri)->getStatusCode() === 200, 'Stock screens must render before any stock has been initialized: '.$uri);
    }
    $stockFields = ['part_no_fg_erp' => 'SYNTH-STOCK-FG', 'part_no_erp' => '000-STOCK-01', 'part_name' => 'Copper 50%', 'source' => 'IMPORT',
        'supplier_raw' => 'STOCK-SUPPLIER', 'use' => 2, 'unit' => 'PCS', 'category' => 'STOCK BOLT', 'snp' => 25];
    $stockBom = app(BomManagementService::class)->save($stockFields, app(BomMasterService::class)->revision());
    app(BomManagementService::class)->save([...$stockFields, 'supplier_raw' => 'STOCK-KG', 'unit' => 'KG', 'use' => 1], app(BomMasterService::class)->revision());
    $stockKey = StockLedgerService::key('000-STOCK-01', 'PCS');
    $kgStockKey = StockLedgerService::key('000-STOCK-01', 'KG');
    $openStock = ['material_key' => $stockKey, 'planning_revision' => PlanningState::current()->revision,
        'opening_date' => '2038-12-01', 'opening_stock' => '100', 'opening_reference' => 'COUNT-001', 'opening_notes' => 'Initial count'];
    $check($http('POST', '/stock-transactions/opening', $openStock)->getStatusCode() === 302, 'A material can be initialized with a dated real opening balance.');
    $stockAccount = StockAccount::where('material_key', $stockKey)->firstOrFail();
    $check($http('POST', '/stock-transactions/opening', $openStock)->getStatusCode() === 422 && StockAccount::count() === 1, 'Repeated opening input cannot duplicate one material/UNIT account.');
    $kgOpening = [...$openStock, 'material_key' => $kgStockKey, 'planning_revision' => PlanningState::current()->revision, 'opening_stock' => '0'];
    $check($http('POST', '/stock-transactions/opening', $kgOpening)->getStatusCode() === 302, 'Zero is a valid explicit opening balance.');
    $kgAccount = StockAccount::where('material_key', $kgStockKey)->firstOrFail();
    $movementData = fn ($account, $date, $type, $qty, $extra = []) => ['stock_account_id' => $account->id,
        'revision' => $account->fresh()->revision, 'entry_key' => (string) Str::uuid(), 'transaction_date' => $date,
        'type' => $type, 'quantity' => $qty, 'reference' => 'REF', 'notes' => 'Daily fixture', ...$extra];
    $receiptData = $movementData($stockAccount, '2038-12-02', 'IN', '50', ['reference' => '=SUM(1,2)']);
    $check($http('POST', '/stock-transactions', $receiptData)->getStatusCode() === 302, 'Stock receipts are saved.');
    $receipt = StockMovement::where('entry_key', $receiptData['entry_key'])->firstOrFail();
    foreach ([
        ['2038-12-02', 'OUT', '30'], ['2038-12-03', 'ADJUST_OUT', '5'], ['2038-12-04', 'OUT', '100'],
    ] as [$date, $type, $qty]) {
        $check($http('POST', '/stock-transactions', $movementData($stockAccount, $date, $type, $qty))->getStatusCode() === 302, 'Daily stock movements update the ledger: '.$type);
    }
    $stockDays = $ledger->dailyRows('2038-12-01', '2038-12-05', $stockAccount->id)->keyBy('date');
    $check($stockDays->count() === 5 && $stockDays['2038-12-01']['closing'] === '100.000000', 'A day without movement keeps its initialized balance.');
    $check($stockDays['2038-12-02']['opening'] === '100.000000' && $stockDays['2038-12-02']['in'] === '50.000000' &&
        $stockDays['2038-12-02']['out'] === '30.000000' && $stockDays['2038-12-02']['closing'] === '120.000000', 'Daily receipts and issues produce the correct closing balance.');
    $check($stockDays['2038-12-03']['adjustment'] === '-5.000000' && $stockDays['2038-12-03']['closing'] === '115.000000' &&
        $stockDays['2038-12-05']['opening'] === '15.000000', 'Adjustments and day-to-day carry-over use signed stock changes.');
    $check($ledger->dailyRows('2038-11-30', '2038-11-30', $stockAccount->id)->isEmpty(), 'A balance before initialization remains unknown rather than zero.');
    $check($ledger->dailyRows('2038-12-05', '2038-12-05', $stockAccount->id)->first()['closing'] === '15.000000', 'A narrowed report range includes all earlier stock transactions.');
    $dailyPage = $http('GET', '/stock-transactions', ['from' => '2038-12-01', 'to' => '2038-12-05', 'account' => $stockAccount->id]);
    $stockDom = new DOMDocument;
    @$stockDom->loadHTML($dailyPage->getContent());
    $stockXpath = new DOMXPath($stockDom);
    $check($dailyPage->getStatusCode() === 200 && $stockXpath->query('//*[@data-stock-daily-table]//tbody/tr')->length === 5, 'Daily stock reports render one row for each date.');
    $check($stockXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Transaksi Stok"]')->length === 1, 'Daily stock has one active sidebar link.');
    foreach ([
        '/stock-transactions/'.$stockAccount->id.'?from=2038-12-01&to=2038-12-05',
        '/stock-transactions/create?account='.$stockAccount->id,
        '/stock-transactions/accounts/'.$stockAccount->id.'/opening/edit',
        '/stock-transactions/movements/'.$receipt->id.'/edit',
    ] as $uri) {
        $check($http('GET', $uri)->getStatusCode() === 200, 'Populated stock screens must render: '.$uri);
    }
    $beforeDuplicate = [StockMovement::count(), $stockAccount->fresh()->revision, ImportCalculationState::current()->revision];
    $check($http('POST', '/stock-transactions', $receiptData)->getStatusCode() === 302 &&
        $beforeDuplicate === [StockMovement::count(), $stockAccount->fresh()->revision, ImportCalculationState::current()->revision], 'Retrying the same submitted form is idempotent.');
    $check($http('POST', '/stock-transactions', [...$receiptData, 'quantity' => 51])->getStatusCode() === 422, 'A used form key cannot be reused for a different transaction.');
    $beforeNegative = [StockMovement::count(), $stockAccount->fresh()->revision, ImportCalculationState::current()->revision];
    $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2038-12-01', 'OUT', '101'))->getStatusCode() === 422 &&
        $beforeNegative === [StockMovement::count(), $stockAccount->fresh()->revision, ImportCalculationState::current()->revision], 'An outgoing transaction cannot make any daily balance negative.');
    $editReceipt = ['revision' => $stockAccount->fresh()->revision, 'transaction_date' => '2038-12-05', 'type' => 'IN', 'quantity' => 50, 'reference' => 'REF'];
    $check($http('PUT', '/stock-transactions/movements/'.$receipt->id, $editReceipt)->getStatusCode() === 422 &&
        $receipt->fresh()->transaction_date->format('Y-m-d') === '2038-12-02', 'Moving a receipt later cannot create a negative historical balance even if the final total is positive.');
    $check($http('DELETE', '/stock-transactions/movements/'.$receipt->id,
        ['revision' => $stockAccount->fresh()->revision, 'confirmed' => 1])->getStatusCode() === 422 && $receipt->fresh() !== null, 'Deleting a needed receipt is rolled back when later stock would become negative.');
    $openingEdit = ['revision' => $stockAccount->fresh()->revision, 'opening_date' => '2038-12-03', 'opening_stock' => 100];
    $check($http('PUT', '/stock-transactions/accounts/'.$stockAccount->id.'/opening', $openingEdit)->getStatusCode() === 422, 'An opening date cannot move after existing transactions.');
    $check($http('PUT', '/stock-transactions/accounts/'.$stockAccount->id.'/opening',
        [...$openingEdit, 'opening_date' => '2038-12-01', 'opening_stock' => 0])->getStatusCode() === 422 &&
        $stockAccount->fresh()->opening_stock === '100.000000', 'An opening-stock correction must preserve every subsequent daily balance.');

    foreach (['0', '-1', '1e2', '1.2,3', '0.0000001'] as $badQty) {
        $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2039-01-15', 'IN', $badQty))->getStatusCode() === 422, 'Invalid or nonpositive stock quantity is rejected.');
    }
    $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2039-01-16', 'IN', '1'))->getStatusCode() === 422, 'Future actual stock transactions are rejected.');
    $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2038-11-30', 'IN', '1'))->getStatusCode() === 422, 'A transaction cannot predate its opening balance.');
    $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2039-01-15', 'ADJUST_IN', '1', ['notes' => null]))->getStatusCode() === 422, 'An adjustment requires a reason.');
    $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2039-01-15', 'BAD', '1'))->getStatusCode() === 422, 'Unknown movement types are rejected.');
    $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2039-01-15', 'IN', '1', ['revision' => 0]))->getStatusCode() === 422, 'A stale stock form cannot add another transaction.');
    $check($http('POST', '/stock-transactions', $movementData($kgAccount, '2038-12-02', 'IN', '2,5'))->getStatusCode() === 302, 'Daily stock accepts decimal comma.');
    $check($http('POST', '/stock-transactions', $movementData($kgAccount, '2038-12-03', 'ADJUST_IN', '7'))->getStatusCode() === 302 &&
        $ledger->dailyRows('2038-12-05', '2038-12-05', $kgAccount->id)->first()['closing'] === '9.500000' &&
        $ledger->dailyRows('2038-12-05', '2038-12-05', $stockAccount->id)->first()['closing'] === '15.000000', 'Stock adjustments and balances remain isolated by UNIT.');
    $check($ledger->accounts('%')->count() === 2 && $ledger->accounts('_')->isEmpty() && $ledger->accounts('0')->count() === 2, 'Stock search handles literal wildcard characters and zero.');

    $stockMonths = ['2038-12-01', '2039-01-01', '2039-02-01', '2039-03-01'];
    $stockSoSource = $workbook([...array_keys(ExcelHeaderMapper::SO), ...$stockMonths], [
        ['STOCK-CUST', 'Stock customer', 'A', 'Model', 'STK', 'Part', 'SYNTH-STOCK-FG', 50, 60, 20, 40],
    ]);
    $stockSo = app(ImportService::class)->preview('SO', ['mode' => 'continue', 'base_month' => '2038-12', 'end_month' => '2039-03'], $stockSoSource);
    app(ImportService::class)->commit($stockSo);
    $stockDecember = PlanningPeriod::where('month', '2038-12-01')->firstOrFail();
    $stockJanuary = PlanningPeriod::where('month', '2039-01-01')->firstOrFail();
    $stockFebruary = PlanningPeriod::where('month', '2039-02-01')->firstOrFail();
    $stockCategory = Category::where('name', 'STOCK BOLT')->firstOrFail();
    $calcStock->saveTargets(['revision' => ImportCalculationState::current()->revision, 'planning_revision' => PlanningState::current()->revision,
        'targets' => [$stockCategory->id => '1.5']]);
    ImportCalculationOpening::create(['planning_period_id' => $stockJanuary->id, 'material_key' => $stockKey,
        'part_no_erp' => $stockAccount->part_no_erp, 'unit' => 'PCS', 'opening_stock' => '777']);
    $stockMonthlyRow = fn ($period) => $calcStock->monthlyRows($period)->firstWhere('material_key', $stockKey);
    $movementCountBeforePlan = StockMovement::count();
    $januaryStockRow = $stockMonthlyRow($stockJanuary);
    $check($januaryStockRow['opening_stock'] === '15.000000' && $januaryStockRow['opening_source'] === 'actual' &&
        $januaryStockRow['manual_opening'] === '777.000000' && $januaryStockRow['rm'] === '165.000000', 'The next month uses recorded actual closing stock instead of a projection or manual fallback.');
    $check($stockMonthlyRow($stockDecember)['end_stock'] === '180.000000' &&
        $januaryStockRow['opening_stock'] !== $stockMonthlyRow($stockDecember)['end_stock'], 'Actual inventory remains distinct from planned end stock.');
    $futureStockRow = $stockMonthlyRow($stockFebruary);
    $check($futureStockRow['opening_source'] === 'projection' && $futureStockRow['opening_stock'] === '60.000000' &&
        $futureStockRow['rm'] === '100.000000', 'A future month continues the forecast chain rather than reusing today actual stock.');
    $check(StockMovement::count() === $movementCountBeforePlan, 'Calculating RM never creates a stock receipt.');
    $check($http('POST', '/calculation-import', ['period' => $stockJanuary->id, 'material_key' => $stockKey,
        'revision' => ImportCalculationState::current()->revision, 'planning_revision' => PlanningState::current()->revision,
        'opening_stock' => '888'])->getStatusCode() === 422, 'Actual opening stock cannot be overwritten in the planning form.');
    $staleCalculationForm = ['period' => $stockJanuary->id, 'material_key' => $stockKey,
        'revision' => ImportCalculationState::current()->revision, 'planning_revision' => PlanningState::current()->revision, 'opening_stock' => 999];
    $http('POST', '/stock-transactions', $movementData($stockAccount, '2039-01-10', 'IN', '5'));
    $check($http('POST', '/calculation-import', $staleCalculationForm)->getStatusCode() === 422, 'A stock transaction invalidates an already-open calculation form.');
    $check($stockMonthlyRow($stockJanuary)['opening_stock'] === '15.000000', 'Current-month transactions do not change the actual opening of that same month.');
    Carbon::setTestNow('2039-02-02 10:00:00');
    CarbonImmutable::setTestNow('2039-02-02 10:00:00');
    $check($stockMonthlyRow($stockFebruary)['opening_source'] === 'actual' && $stockMonthlyRow($stockFebruary)['opening_stock'] === '20.000000' &&
        $stockMonthlyRow($stockFebruary)['rm'] === '140.000000', 'After the calendar month ends its actual closing replaces the forecast opening and recalculates RM.');
    Carbon::setTestNow('2039-01-15 10:00:00');
    CarbonImmutable::setTestNow('2039-01-15 10:00:00');

    DB::beginTransaction();
    try {
        $issue = StockMovement::where('stock_account_id', $stockAccount->id)->where('quantity', '100')->firstOrFail();
        $correctIssue = ['revision' => $stockAccount->fresh()->revision, 'transaction_date' => '2038-12-04',
            'type' => 'OUT', 'quantity' => '90', 'notes' => 'Correction'];
        $check($http('PUT', '/stock-transactions/movements/'.$issue->id, $correctIssue)->getStatusCode() === 302 &&
            $stockMonthlyRow($stockJanuary)['opening_stock'] === '25.000000', 'Correcting a backdated movement updates actual monthly stock.');
        $check($http('DELETE', '/stock-transactions/movements/'.$issue->id,
            ['revision' => $stockAccount->fresh()->revision, 'confirmed' => 1])->getStatusCode() === 302 && StockMovement::find($issue->id) === null &&
            $stockMonthlyRow($stockJanuary)['opening_stock'] === '115.000000', 'Admin deletion is permanent, audited and recalculates actual stock.');
    } finally {
        DB::rollBack();
    }

    DB::beginTransaction();
    try {
        $updatedOpening = $http('PUT', '/stock-transactions/accounts/'.$stockAccount->id.'/opening',
            ['revision' => $stockAccount->fresh()->revision, 'opening_date' => '2038-12-01', 'opening_stock' => 110, 'opening_notes' => 'Corrected initial count']);
        $check($updatedOpening->getStatusCode() === 302 && $stockMonthlyRow($stockJanuary)['opening_stock'] === '25.000000' &&
            AuditLog::where('action', 'stock.opening.update')->exists(), 'A valid opening correction updates daily and monthly actual stock with an audit.');
    } finally {
        DB::rollBack();
    }
    $midFields = [...$stockFields, 'part_no_erp' => 'STOCK-MIDMONTH', 'supplier_raw' => 'STOCK-MID'];
    app(BomManagementService::class)->save($midFields, app(BomMasterService::class)->revision());
    $midKey = StockLedgerService::key('STOCK-MIDMONTH', 'PCS');
    $midOpening = [...$openStock, 'material_key' => $midKey, 'planning_revision' => PlanningState::current()->revision,
        'opening_date' => '2038-12-10', 'opening_stock' => 9];
    $check($http('POST', '/stock-transactions/opening', $midOpening)->getStatusCode() === 302, 'Daily stock may start in the middle of a month.');
    $midAccount = StockAccount::where('material_key', $midKey)->firstOrFail();
    $http('POST', '/stock-transactions', $movementData($midAccount, '2038-12-11', 'IN', 1));
    $midBalances = $ledger->monthlyOpenings([$midKey], '2039-02-01');
    $check(array_keys($midBalances[$midKey]) === ['2039-01-01'] && $midBalances[$midKey]['2039-01-01'] === '10.000000',
        'Mid-month initialization neither invents an earlier opening balance nor marks future months as actual.');
    $check($http('POST', '/stock-transactions/opening', [...$midOpening, 'material_key' => StockLedgerService::key('MAT-A', 'PCS'),
        'planning_revision' => PlanningState::current()->revision])->getStatusCode() === 422, 'Only active IMPORT materials can initialize daily stock.');

    $stockAudit = $app->make(AuditLogService::class);
    $beforeAuditFailure = [StockMovement::count(), $stockAccount->fresh()->revision, ImportCalculationState::current()->revision];
    $app->instance(AuditLogService::class, new class extends AuditLogService
    {
        public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
        {
            if ($action === 'stock.movement.create') {
                throw new RuntimeException('Simulated ledger audit failure');
            }

            return parent::record($action, $entity, $before, $after);
        }
    });
    try {
        $stockFailed = false;
        try {
            app(StockLedgerService::class)->createMovement($movementData($stockAccount, '2039-01-15', 'IN', 1));
        } catch (RuntimeException $e) {
            $stockFailed = true;
        }
        $check($stockFailed && $beforeAuditFailure === [StockMovement::count(), $stockAccount->fresh()->revision, ImportCalculationState::current()->revision], 'Audit failure rolls back the movement and both revisions.');
    } finally {
        $app->instance(AuditLogService::class, $stockAudit);
    }

    $dailyExport = $http('GET', '/stock-transactions', ['from' => '2038-12-01', 'to' => '2038-12-31', 'account' => $stockAccount->id, 'page' => 2, 'export' => 1]);
    ob_start();
    $dailyExport->sendContent();
    $dailyBinary = ob_get_clean();
    $dailyPath = $temp.'/stock-daily.xlsx';
    file_put_contents($dailyPath, $dailyBinary);
    $dailyBook = IOFactory::load($dailyPath);
    $dailySheet = $dailyBook->getActiveSheet();
    $check($dailyExport->getStatusCode() === 200 && $dailySheet->getHighestRow() === 32 &&
        $dailySheet->getCell('B2')->getValue() === '000-STOCK-01' && $dailySheet->getCell('E2')->getDataType() === 'n', 'Daily Excel exports every date with text identifiers and numeric quantities.');
    $dailyBook->disconnectWorksheets();
    $cardExport = $http('GET', '/stock-transactions/'.$stockAccount->id, ['from' => '2038-12-01', 'to' => '2038-12-05', 'export' => 1]);
    ob_start();
    $cardExport->sendContent();
    $cardBinary = ob_get_clean();
    $cardPath = $temp.'/stock-card.xlsx';
    file_put_contents($cardPath, $cardBinary);
    $cardBook = IOFactory::load($cardPath);
    $cardSheet = $cardBook->getActiveSheet();
    $check($cardSheet->getHighestRow() === 6 && $cardSheet->getCell('E3')->getValue() === '=SUM(1,2)' &&
        $cardSheet->getCell('E3')->getDataType() === 's', 'Stock-card exports preserve receipt references safely as text.');
    $cardBook->disconnectWorksheets();
    $check($http('GET', '/stock-transactions', ['from' => '2038-12-01', 'to' => '2038-12-31', 'account' => $stockAccount->id, 'page' => 2])->getStatusCode() === 200, 'Daily reports support pagination.');
    foreach ([['from' => '2039-01-16'], ['from' => '2039-01-15', 'to' => '2039-01-14'],
        ['from' => '2037-01-01', 'to' => '2039-01-15'], ['account' => 999999], ['q' => str_repeat('X', 256)]] as $invalidRange) {
        $check($http('GET', '/stock-transactions', $invalidRange)->getStatusCode() === 422, 'Invalid daily report filters are rejected.');
    }
    $check(AuditLog::where('action', 'stock.opening.create')->exists() && AuditLog::where('action', 'stock.movement.create')->exists(), 'Stock opening and daily transactions are audited.');
    auth()->guard('web')->setUser($viewer);
    $check($http('GET', '/stock-transactions')->getStatusCode() === 200 && $http('GET', '/stock-transactions/'.$stockAccount->id)->getStatusCode() === 200, 'Viewers can read daily stock and material cards.');
    foreach (['/stock-transactions/create', '/stock-transactions/opening/create', '/stock-transactions/movements/'.$receipt->id.'/edit'] as $uri) {
        $check($http('GET', $uri)->getStatusCode() === 403, 'Viewers cannot open stock mutation forms.');
    }
    $check($http('POST', '/stock-transactions', $movementData($stockAccount, '2039-01-15', 'IN', 1))->getStatusCode() === 403, 'Viewers cannot submit a stock transaction.');
    auth()->guard('web')->setUser($staff);
    $check($http('POST', '/stock-transactions', $movementData($kgAccount, '2039-01-15', 'IN', 1))->getStatusCode() === 302, 'Staff RMC can record daily stock.');
    $check($http('DELETE', '/stock-transactions/movements/'.$receipt->id, ['revision' => $stockAccount->fresh()->revision, 'confirmed' => 1])->getStatusCode() === 403, 'Only Admin may delete stock transactions.');
    auth()->guard('web')->setUser($inactive);
    $check($http('GET', '/stock-transactions')->getStatusCode() === 403, 'Inactive users cannot access actual stock.');
    auth()->guard('web')->forgetUser();
    $check($http('GET', '/stock-transactions')->getStatusCode() === 401, 'Guests cannot access stock transactions.');
    auth()->guard('web')->setUser($user->fresh());
    DB::beginTransaction();
    try {
        app(BomManagementService::class)->deactivate($stockBom, app(BomMasterService::class)->revision());
        $check(! $ledger->materialChoices()->has($stockKey) && $ledger->dailyRows('2038-12-05', '2038-12-05', $stockAccount->id)->first()['closing'] === '15.000000', 'Historical stock remains accessible after its BOM is deactivated.');
    } finally {
        DB::rollBack();
    }
} finally {
    DB::rollBack();
    Carbon::setTestNow($stockPreviousNow);
    CarbonImmutable::setTestNow($stockPreviousImmutableNow);
    auth()->guard('web')->setUser($user->fresh());
}
