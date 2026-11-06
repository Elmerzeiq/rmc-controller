<?php

use App\Models\ImportStockAccount;
use App\Models\ImportStockMovement;
use App\Models\PlanningState;
use App\Services\AuditLogService;
use App\Services\ImportStockService;
use PhpOffice\PhpSpreadsheet\IOFactory;

$stock = app(ImportStockService::class);
$check(ImportStockAccount::count() === 0 && ImportStockMovement::count() === 0,
    'Stock migrations start without sample accounts or movements.');
$stockRevision = fn () => ['revision' => $stock->revision(), 'planning_revision' => PlanningState::current()->revision];
$stockPayload = fn ($overrides = []) => [...$stockRevision(), 'material_key' => $ciKey,
    'type' => 'in', 'transaction_date' => '2020-12-10', 'quantity' => '75',
    'reference' => 'STOCK-REF', 'notes' => 'Synthetic stock fixture', ...$overrides];
$stockPost = fn ($overrides = []) => $http('POST', '/import-stock', $stockPayload($overrides));
$check($stock->balances('2020-12-31', '000-CI-MAT')->count() === 2 &&
    $stock->balanceAt($ciKey, '2020-12-31') === null,
    'Material stock is grouped by ERP/UNIT and stays unknown until explicitly initialized.');
$check($stockPost()->getStatusCode() === 422, 'Movement without opening stock is rejected.');
$check($stockPost(['type' => 'opening', 'transaction_date' => '2020-12-01', 'quantity' => '50'])->getStatusCode() === 302 &&
    $stockPost()->getStatusCode() === 302 &&
    $stockPost(['type' => 'out', 'transaction_date' => '2020-12-11', 'quantity' => '20'])->getStatusCode() === 302,
    'Opening stock, incoming and outgoing material transactions can be recorded.');
$stockIn = ImportStockMovement::where('type', 'in')->firstOrFail();
$stockOut = ImportStockMovement::where('type', 'out')->firstOrFail();
$check($stock->balanceAt($ciKey, '2020-11-30') === null &&
    $stock->balanceAt($ciKey, '2020-12-09') === '50.000000' &&
    $stock->balanceAt($ciKey, '2020-12-10') === '125.000000' &&
    $stock->balanceAt($ciKey, '2021-01-01') === '105.000000',
    'Historical balances respect the opening date, receipt date and year boundary.');
$stockBalance = $stock->balances('2020-12-31', '000-CI-MAT')->firstWhere('material_key', $ciKey);
$check($stockBalance['incoming'] === '75.000000' && $stockBalance['outgoing'] === '20.000000' &&
    $stockBalance['balance'] === '105.000000',
    'The stock summary uses actual receipts and issues rather than forecast or purchasing plans.');
$beforeRejectedStock = $stock->revision();
$beforeRejectedCount = ImportStockMovement::count();
foreach ([
    ['type' => 'out', 'quantity' => '106'],
    ['type' => 'out', 'quantity' => '100', 'transaction_date' => '2020-12-05'],
    ['quantity' => '1', 'transaction_date' => '2020-11-30'],
    ['quantity' => '99999999999999.999999'],
    ['quantity' => '0'], ['quantity' => '-1'], ['quantity' => '1e3'],
    ['quantity' => '1.2,3'], ['quantity' => '0.0000001'],
    ['transaction_date' => now()->addDay()->format('Y-m-d')],
    ['transaction_date' => '2020-02-30'],
    ['material_key' => str_repeat('f', 64)],
] as $badStock) {
    $check($stockPost($badStock)->getStatusCode() === 422, 'Invalid or stock-breaking transaction is rejected.');
}
$check($stock->revision() === $beforeRejectedStock && ImportStockMovement::count() === $beforeRejectedCount,
    'Rejected and backdated transactions leave balances, revisions and history unchanged.');
$saveCiBom([...$ciFields, 'part_no_erp' => 'STOCK-LOCAL-ONLY', 'source' => 'LOCAL']);
$check($stockPost(['material_key' => $ci->key('STOCK-LOCAL-ONLY', 'PCS'), 'type' => 'opening'])->getStatusCode() === 422,
    'A LOCAL-only material cannot initialize an IMPORT stock account.');
$check($stockPost(['material_key' => $kgCiKey, 'type' => 'opening', 'transaction_date' => '2020-12-01', 'quantity' => '0'])->getStatusCode() === 302 &&
    $stockPost(['material_key' => $kgCiKey, 'quantity' => '10'])->getStatusCode() === 302 &&
    $stockPost(['material_key' => $kgCiKey, 'type' => 'out', 'quantity' => '2,5'])->getStatusCode() === 302 &&
    $stock->balanceAt($kgCiKey, '2020-12-31') === '7.500000' &&
    $stock->balanceAt($ciKey, '2020-12-31') === '105.000000',
    'Explicit zero and decimal-comma quantities are supported with independent stock per UNIT.');

$staleStock = $stockPayload(['quantity' => '9']);
$check($stockPost(['quantity' => '1'])->getStatusCode() === 302 &&
    $http('POST', '/import-stock', $staleStock)->getStatusCode() === 422,
    'A stale transaction form cannot post a duplicate movement.');
$extraStock = ImportStockMovement::orderByDesc('id')->firstOrFail();
$check($http('POST', '/import-stock/'.$extraStock->id.'/cancel',
    [...$stockRevision(), 'cancellation_reason' => 'Wrong receipt'])->getStatusCode() === 302 &&
    $extraStock->fresh()->cancelled_at !== null && $stock->balanceAt($ciKey, '2020-12-31') === '105.000000',
    'Cancellation recalculates stock while preserving the transaction and reason.');
$stockPost(['type' => 'out', 'transaction_date' => '2020-12-12', 'quantity' => '100']);
$largeStockOut = ImportStockMovement::orderByDesc('id')->firstOrFail();
$check($http('POST', '/import-stock/'.$stockIn->id.'/cancel',
    [...$stockRevision(), 'cancellation_reason' => 'Would break a later issue'])->getStatusCode() === 422 &&
    $stockIn->fresh()->cancelled_at === null && $stock->balanceAt($ciKey, '2020-12-31') === '5.000000',
    'Cancelling a receipt is rejected when later issues would create a negative balance.');
$http('POST', '/import-stock/'.$largeStockOut->id.'/cancel', [...$stockRevision(), 'cancellation_reason' => 'Wrong issue']);
$check($stockPost(['type' => 'opening', 'transaction_date' => '2020-12-15', 'quantity' => '50'])->getStatusCode() === 422 &&
    $stockPost(['type' => 'opening', 'transaction_date' => '2020-12-01', 'quantity' => '60'])->getStatusCode() === 302 &&
    $stock->balanceAt($ciKey, '2020-12-31') === '115.000000',
    'An opening correction replaces the starting quantity and cannot move its date after existing movements.');
$stockPost(['type' => 'opening', 'transaction_date' => '2020-12-01', 'quantity' => '50']);

$stockAudit = app(AuditLogService::class);
$stockBeforeFailure = $stock->revision();
$app->instance(AuditLogService::class, new class extends AuditLogService
{
    public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): \App\Models\AuditLog
    {
        if (str_starts_with($action, 'stock.import.')) {
            throw new RuntimeException('Synthetic stock audit failure');
        }

        return parent::record($action, $entity, $before, $after);
    }
});
try {
    $stockFailed = false;
    try {
        app(ImportStockService::class)->save($stockPayload());
    } catch (RuntimeException $error) {
        $stockFailed = true;
    }
    $check($stockFailed && $stock->revision() === $stockBeforeFailure &&
        $stock->balanceAt($ciKey, '2020-12-31') === '105.000000',
        'Audit failure rolls back both transaction and stock revision atomically.');
} finally {
    $app->instance(AuditLogService::class, $stockAudit);
}

$stockPage = $http('GET', '/import-stock', ['date' => '2020-12-31', 'q' => '000-CI-MAT']);
$stockForm = $http('GET', '/import-stock/create');
$stockHistory = $http('GET', '/import-stock/history', ['q' => '000-CI-MAT', 'from' => '2020-12-01', 'to' => '2020-12-31']);
$check($stockPage->getStatusCode() === 200 && $stockForm->getStatusCode() === 200 && $stockHistory->getStatusCode() === 200 &&
    $ciXpath($stockPage)->query('//*[@data-import-stock-balances]//tbody/tr')->length === 2 &&
    str_contains($stockHistory->getContent(), 'Dibatalkan'),
    'Stock balance, transaction form and history render with independent UNIT rows and visible cancellations.');
$check($http('GET', '/import-stock/history', ['to' => '2020-12-31'])->getStatusCode() === 200 &&
    $http('GET', '/import-stock/history', ['from' => '2020-12-01'])->getStatusCode() === 200 &&
    $http('GET', '/import-stock/history', ['from' => '2020-12-31', 'to' => '2020-12-01'])->getStatusCode() === 422,
    'History accepts either date boundary independently while rejecting reversed date ranges.');
$stockExport = $http('GET', '/import-stock', ['date' => '2020-12-31', 'q' => '000-CI-MAT', 'export' => 1]);
ob_start();
$stockExport->sendContent();
file_put_contents($temp.'/import-stock.xlsx', ob_get_clean());
$stockBook = IOFactory::load($temp.'/import-stock.xlsx');
$stockSheet = $stockBook->getActiveSheet();
$stockPcsRow = $stockSheet->getCell('C2')->getValue() === 'PCS' ? 2 : 3;
$check($stockExport->getStatusCode() === 200 && $stockSheet->getCell('A'.$stockPcsRow)->getValue() === '000-CI-MAT' &&
    $stockSheet->getCell('A'.$stockPcsRow)->getDataType() === 's' &&
    $stockSheet->getCell('H'.$stockPcsRow)->getValue() == 105 &&
    $stockSheet->getCell('H'.$stockPcsRow)->getDataType() === 'n',
    'Stock export preserves ERP text and numeric actual balances.');
$stockBook->disconnectWorksheets();

auth()->guard('web')->setUser($viewer);
$check($http('GET', '/import-stock')->getStatusCode() === 200 &&
    $http('GET', '/import-stock/history')->getStatusCode() === 200 &&
    $http('GET', '/import-stock/create')->getStatusCode() === 403 &&
    $stockPost()->getStatusCode() === 403 &&
    $http('POST', '/import-stock/'.$stockOut->id.'/cancel', [...$stockRevision(), 'cancellation_reason' => 'No permission'])->getStatusCode() === 403,
    'Viewers may read stock and history but cannot create or cancel transactions.');
auth()->guard('web')->forgetUser();
$check($http('GET', '/import-stock')->getStatusCode() === 401, 'Stock requires authentication.');
auth()->guard('web')->setUser($user->fresh());
