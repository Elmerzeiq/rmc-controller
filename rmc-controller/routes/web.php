<?php

use App\Http\Controllers\A3ReportController;
use App\Http\Controllers\AjaxImportController;
use App\Http\Controllers\AuditLogController;
use App\Http\Controllers\Auth\UserPasswordResetController;
use App\Http\Controllers\BomController;
use App\Http\Controllers\BomConversionController;
use App\Http\Controllers\BomImportController;
use App\Http\Controllers\BomStatusController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DivisionController;
use App\Http\Controllers\DomainImportController;
use App\Http\Controllers\ImportCalculationController;
use App\Http\Controllers\ImportCalculationOpeningController;
use App\Http\Controllers\MaterialAccumulationController;
use App\Http\Controllers\MaterialMonthClosingController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\RolePermissionController;
use App\Http\Controllers\SalesOrderController;
use App\Http\Controllers\SoImportController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WarehouseController;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\BomMaster;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\Role;
use App\Models\SalesOrderRow;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Support\Facades\Route;

Route::model('bom', BomMaster::class);
Route::model('unit', Unit::class);
Route::model('category', Category::class);
Route::model('batch', ImportBatch::class);
Route::model('user', User::class);
Route::model('warehouse', Warehouse::class);
Route::model('role', Role::class);
Route::model('salesOrder', SalesOrderRow::class);
Route::model('a3Report', A3Report::class);
Route::model('holiday', A3Holiday::class);
require __DIR__.'/auth.php';
Route::middleware(['auth', 'cache.headers:private;no_store;max_age=0;must_revalidate'])->group(function () {
    Route::get('/imports/chunks/{batch}', [AjaxImportController::class, 'show'])->name('imports.chunks.show');
    Route::post('/imports/chunks/{batch}', [AjaxImportController::class, 'step'])->name('imports.chunks.step');
    Route::middleware('can:notifications.view')->prefix('notifications')->name('notifications.')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::get('/feed', [NotificationController::class, 'feed'])->name('feed');
        Route::post('/read-all', [NotificationController::class, 'readAll'])->name('read-all');
        Route::post('/{notification}/open', [NotificationController::class, 'open'])->whereUuid('notification')->name('open');
    });
    Route::post('imports/report/{kind}/{batch}/reprocess', [DomainImportController::class, 'reprocess'])->whereNumber('batch')->name('imports.report.reprocess');
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::resource('units', UnitController::class)
        ->parameters(['units' => 'unit'])
        ->only(['index'])
        ->middleware('can:master.view');
    Route::resource('units', UnitController::class)
        ->parameters(['units' => 'unit'])
        ->only(['create', 'store', 'edit', 'update'])
        ->middleware('can:master.manage');
    Route::delete('units/{unit}', [UnitController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('units.destroy');
    Route::resource('warehouses', WarehouseController::class)
        ->only(['index'])->middleware('can:master.view');
    Route::resource('warehouses', WarehouseController::class)
        ->only(['create', 'store', 'edit', 'update'])->middleware('can:master.manage');
    Route::delete('warehouses/{warehouse}', [WarehouseController::class, 'destroy'])
        ->middleware('can:admin')->name('warehouses.destroy');
    Route::resource('categories', CategoryController::class)
        ->parameters(['categories' => 'category'])
        ->only(['index'])
        ->middleware('can:master.view');
    Route::resource('categories', CategoryController::class)
        ->parameters(['categories' => 'category'])
        ->only(['create', 'store', 'edit', 'update'])
        ->middleware('can:master.manage');
    Route::delete('categories/{category}', [CategoryController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('categories.destroy');
    foreach ([
        'divisions' => DivisionController::class,
        'customers' => CustomerController::class,
        'suppliers' => SupplierController::class,
        'bom-statuses' => BomStatusController::class,
    ] as $resource => $controller) {
        Route::resource($resource, $controller)->parameters([$resource => 'record'])->where(['record' => '[0-9]+'])
            ->only(['index'])->middleware('can:master.view');
        Route::resource($resource, $controller)->parameters([$resource => 'record'])->where(['record' => '[0-9]+'])
            ->only(['create', 'store', 'edit', 'update'])->middleware('can:master.manage');
        Route::delete($resource.'/{record}', [$controller, 'destroy'])
            ->whereNumber('record')->middleware('can:admin')->name($resource.'.destroy');
    }
    Route::middleware('can:master.manage')->group(function () {
        Route::get('bom/create', [BomController::class, 'create'])->name('bom.create');
        Route::get('bom/{bom}/edit', [BomController::class, 'edit'])->name('bom.edit');
        Route::post('bom/preview', [BomController::class, 'preview'])->name('bom.preview');
        Route::post('bom/commit', [BomController::class, 'commit'])->name('bom.commit');
        Route::post('bom/{bom}/deactivate-preview', [BomController::class, 'deactivatePreview'])->name(
            'bom.deactivate-preview',
        );
    });
    Route::delete('bom/{bom}', [BomController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('bom.destroy');
    Route::get('bom', [BomController::class, 'index'])
        ->middleware('can:master.view')
        ->name('bom.index');
    Route::get('bom/{bom}', [BomController::class, 'show'])
        ->middleware('can:master.view')
        ->name('bom.show');
    Route::middleware('can:import.manage')->group(function () {
        Route::get('sales-orders/create', [SalesOrderController::class, 'create'])->name('sales-orders.create');
        Route::get('sales-orders/{salesOrder}/edit', [SalesOrderController::class, 'edit'])->name('sales-orders.edit');
        Route::post('sales-orders/preview', [SalesOrderController::class, 'preview'])->name('sales-orders.preview');
        Route::post('sales-orders/commit', [SalesOrderController::class, 'commit'])->name('sales-orders.commit');
    });
    Route::delete('sales-orders/{salesOrder}', [SalesOrderController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('sales-orders.destroy');
    Route::get('sales-orders', [SalesOrderController::class, 'index'])
        ->middleware('can:import.view')
        ->name('sales-orders.index');
    Route::get('bom-conversion', [BomConversionController::class, 'index'])
        ->middleware('can:import.view')
        ->name('bom-conversion.index');
    Route::get('material-accumulation', [MaterialAccumulationController::class, 'index'])
        ->middleware('can:import.view')
        ->name('material-accumulation.index');
    Route::get('calculation-import', [ImportCalculationController::class, 'index'])
        ->middleware('can:import.view')->name('calculation-import.index');
    Route::post('calculation-import/warning-level', [ImportCalculationController::class, 'saveWarningLevel'])
        ->middleware('can:import.manage')->name('calculation-import.warning-level');
    Route::get('calculation-import/input-level', [ImportCalculationController::class, 'create'])
        ->middleware('can:import.manage')->name('calculation-import.create');
    Route::middleware('can:import.manage')->prefix('calculation-import/input-level')->name('calculation-import.levels.')->group(function () {
        Route::get('template', [ImportCalculationController::class, 'levelTemplate'])->name('template');
        Route::post('preview', [ImportCalculationController::class, 'previewLevels'])->name('preview');
        Route::get('{batch}', [ImportCalculationController::class, 'showLevels'])->whereNumber('batch')->name('show');
        Route::post('{batch}/commit', [ImportCalculationController::class, 'commitLevels'])->whereNumber('batch')->name('commit');
        Route::get('{batch}/source', [ImportCalculationController::class, 'levelSource'])->whereNumber('batch')->name('source');
    });
    Route::middleware('can:import.manage')->prefix('calculation-import/opening-stock')->name('calculation-import.opening.')->group(function () {
        Route::get('/', [ImportCalculationOpeningController::class, 'create'])->name('create');
        Route::get('template', [ImportCalculationOpeningController::class, 'openingTemplate'])->name('template');
        Route::post('preview', [ImportCalculationOpeningController::class, 'previewOpening'])->name('preview');
        Route::get('{batch}', [ImportCalculationOpeningController::class, 'showOpening'])->whereNumber('batch')->name('show');
        Route::post('{batch}/commit', [ImportCalculationOpeningController::class, 'commitOpening'])->whereNumber('batch')->name('commit');
        Route::get('{batch}/source', [ImportCalculationOpeningController::class, 'openingSource'])->whereNumber('batch')->name('source');
    });
    Route::middleware('can:import.manage')->prefix('calculation-import/month-closing')->name('calculation-import.closing.')->group(function () {
        Route::get('/', [MaterialMonthClosingController::class, 'index'])->name('index');
        Route::post('/', [MaterialMonthClosingController::class, 'close'])->name('close');
        Route::post('/reopen', [MaterialMonthClosingController::class, 'reopen'])->name('reopen');
    });
    Route::post('calculation-import/target-level', [ImportCalculationController::class, 'store'])
        ->middleware('can:import.manage')->name('calculation-import.store');
    Route::get('calculation-import/{key}/edit', [ImportCalculationController::class, 'edit'])
        ->middleware('can:import.manage')->where('key', '[a-f0-9]{64}')->name('calculation-import.edit');
    Route::middleware('can:a3.manage')->prefix('a3-report/import-out')->name('a3-report.out-import.')->group(function () {
        Route::get('/', [A3ReportController::class, 'importOut'])->name('index');
        Route::get('template', [A3ReportController::class, 'outImportTemplate'])->name('template');
        Route::post('preview', [A3ReportController::class, 'previewOutImport'])->name('preview');
        Route::get('{batch}', [A3ReportController::class, 'showOutImport'])->name('show');
        Route::post('{batch}/commit', [A3ReportController::class, 'commitOutImport'])->name('commit');
        Route::get('{batch}/source', [A3ReportController::class, 'outImportSource'])->name('source');
    });
    Route::middleware('can:a3.manage')->prefix('a3-report/import-schedule-receipt')->name('a3-report.schedule-import.')->group(function () {
        Route::get('/', [A3ReportController::class, 'scheduleReceiptImport'])->name('index');
        Route::get('template', [A3ReportController::class, 'scheduleReceiptImportTemplate'])->name('template');
        Route::post('preview', [A3ReportController::class, 'previewScheduleReceiptImport'])->name('preview');
        Route::get('{batch}', [A3ReportController::class, 'showScheduleReceiptImport'])->whereNumber('batch')->name('show');
        Route::post('{batch}/commit', [A3ReportController::class, 'commitScheduleReceiptImport'])->whereNumber('batch')->name('commit');
        Route::get('{batch}/source', [A3ReportController::class, 'scheduleReceiptImportSource'])->whereNumber('batch')->name('source');
    });
    Route::middleware('can:a3.manage')->prefix('a3-report/import-actual-receipt')->name('a3-report.actual-receipt-import.')->group(function () {
        Route::get('/', [A3ReportController::class, 'actualReceiptImport'])->name('index');
        Route::get('template', [A3ReportController::class, 'actualReceiptImportTemplate'])->name('template');
        Route::post('preview', [A3ReportController::class, 'previewActualReceiptImport'])->name('preview');
        Route::get('{batch}', [A3ReportController::class, 'showActualReceiptImport'])->whereNumber('batch')->name('show');
        Route::post('{batch}/commit', [A3ReportController::class, 'commitActualReceiptImport'])->whereNumber('batch')->name('commit');
        Route::get('{batch}/source', [A3ReportController::class, 'actualReceiptImportSource'])->whereNumber('batch')->name('source');
    });
    Route::middleware('can:a3.manage')->prefix('a3-report/import-stock/{kind}')->name('a3-report.stock-import.')
        ->where(['kind' => 'beginning|minimum|overuse'])->group(function () {
            Route::get('/', [A3ReportController::class, 'stockImport'])->name('index');
            Route::get('template', [A3ReportController::class, 'stockImportTemplate'])->name('template');
            Route::post('preview', [A3ReportController::class, 'previewStockImport'])->name('preview');
            Route::get('{batch}', [A3ReportController::class, 'showStockImport'])->whereNumber('batch')->name('show');
            Route::post('{batch}/commit', [A3ReportController::class, 'commitStockImport'])->whereNumber('batch')->name('commit');
            Route::get('{batch}/source', [A3ReportController::class, 'stockImportSource'])->whereNumber('batch')->name('source');
        });
    Route::get('dashboard-a3', [A3ReportController::class, 'dashboard'])
        ->middleware('can:a3.view')->name('dashboard-a3.index');
    Route::get('a3-report/export', [A3ReportController::class, 'index'])
        ->middleware('can:a3.view')->name('a3-report.export');
    Route::get('a3-report', [A3ReportController::class, 'index'])
        ->middleware('can:a3.view')->name('a3-report.index');
    Route::middleware('can:a3.manage')->prefix('a3-report/{a3Report}')->name('a3-report.')->group(function () {
        Route::post('material-settings', [A3ReportController::class, 'saveMaterialSettings'])->name('material-settings');
        Route::post('daily-values', [A3ReportController::class, 'saveDailyValue'])->name('daily-values');
        Route::post('warehouse-transfers', [A3ReportController::class, 'saveTransfer'])->name('warehouse-transfers');
        Route::post('holidays', [A3ReportController::class, 'storeHoliday'])->name('holidays.store');
        Route::delete('holidays/{holiday}', [A3ReportController::class, 'deleteHoliday'])->name('holidays.destroy');
    });
    Route::prefix('imports/so')
        ->name('imports.so.')
        ->group(function () {
            Route::middleware('can:import.manage')->group(function () {
                Route::get('/', [SoImportController::class, 'index'])->name('index');
                Route::get('/template', [SoImportController::class, 'template'])->name('template');
                Route::get('/example', [SoImportController::class, 'example'])->name('example');
                Route::post('/sheets', [SoImportController::class, 'sheets'])->name('sheets');
                Route::post('/preview', [SoImportController::class, 'preview'])->name('preview');
                Route::post('/{batch}/commit', [SoImportController::class, 'commit'])->name('commit');
                Route::post('/{batch}/reprocess', [SoImportController::class, 'reprocess'])->name('reprocess');
            });
            Route::middleware('can:import.view')->group(function () {
                Route::get('/history', [SoImportController::class, 'history'])->name('history');
                Route::get('/{batch}', [SoImportController::class, 'show'])->name('show');
                Route::get('/{batch}/export', [SoImportController::class, 'export'])->name('export');
                Route::get('/{batch}/source', [SoImportController::class, 'source'])->name('source');
            });
        });
    Route::prefix('imports/bom')
        ->name('imports.bom.')
        ->group(function () {
            Route::middleware('can:import.manage')->group(function () {
                Route::get('/', [BomImportController::class, 'index'])->name('index');
                Route::get('/template', [BomImportController::class, 'template'])->name('template');
                Route::post('/preview', [BomImportController::class, 'preview'])->name('preview');
                Route::post('/{batch}/commit', [BomImportController::class, 'commit'])->name('commit');
                Route::post('/{batch}/reprocess', [BomImportController::class, 'reprocess'])->name('reprocess');
            });
            Route::middleware('can:import.view')->group(function () {
                Route::get('/history', [BomImportController::class, 'history'])->name('history');
                Route::get('/{batch}', [BomImportController::class, 'show'])->name('show');
                Route::get('/{batch}/export', [BomImportController::class, 'export'])->name('export');
                Route::get('/{batch}/source', [BomImportController::class, 'source'])->name('source');
            });
        });
    Route::get('audit-logs', [AuditLogController::class, 'index'])
        ->middleware('can:audit.view')
        ->name('audit.index');
    Route::resource('users', UserController::class)->only(['index', 'show'])->where(['user' => '[0-9]+'])->middleware('can:users.view');
    Route::resource('roles', RolePermissionController::class)->only(['index'])->middleware('can:roles.view');
    Route::middleware('can:admin')->group(function () {
        Route::resource('users', UserController::class)->only(['create', 'store', 'edit', 'update']);
        Route::put('users/{user}/password', UserPasswordResetController::class)
            ->middleware('throttle:6,1')->name('users.password.reset');
        Route::resource('roles', RolePermissionController::class)->only(['create', 'store', 'edit', 'update']);
    });
});
