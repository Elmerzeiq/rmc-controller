<?php

use App\Http\Controllers as C;
use App\Models as M;
use Illuminate\Support\Facades\Route;

Route::model('bom', M\BomMaster::class);
Route::model('unit', M\Unit::class);
Route::model('category', M\Category::class);
Route::model('batch', M\ImportBatch::class);
Route::model('user', M\User::class);
Route::model('role', M\Role::class);
Route::model('salesOrder', M\SalesOrderRow::class);
Route::model('stockAccount', M\StockAccount::class);
Route::model('stockMovement', M\StockMovement::class);
Route::middleware('guest')->group(function () {
    Route::get('/login', [C\AuthController::class, 'create'])->name('login');
    Route::post('/login', [C\AuthController::class, 'store'])->name('login.store');
});
Route::middleware('auth')->group(function () {
    Route::post('/logout', [C\AuthController::class, 'destroy'])->name('logout');
    Route::get('/', C\DashboardController::class)->middleware('can:dashboard.view')->name('dashboard');
    Route::resource('units', C\UnitController::class)
        ->parameters(['units' => 'unit'])
        ->only(['index'])
        ->middleware('can:master.view');
    Route::resource('units', C\UnitController::class)
        ->parameters(['units' => 'unit'])
        ->only(['create', 'store', 'edit', 'update'])
        ->middleware('can:master.manage');
    Route::delete('units/{unit}', [C\UnitController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('units.destroy');
    Route::resource('categories', C\CategoryController::class)
        ->parameters(['categories' => 'category'])
        ->only(['index'])
        ->middleware('can:master.view');
    Route::resource('categories', C\CategoryController::class)
        ->parameters(['categories' => 'category'])
        ->only(['create', 'store', 'edit', 'update'])
        ->middleware('can:master.manage');
    Route::delete('categories/{category}', [C\CategoryController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('categories.destroy');
    Route::middleware('can:master.manage')->group(function () {
        Route::get('bom/create', [C\BomController::class, 'create'])->name('bom.create');
        Route::get('bom/{bom}/edit', [C\BomController::class, 'edit'])->name('bom.edit');
        Route::post('bom/preview', [C\BomController::class, 'preview'])->name('bom.preview');
        Route::post('bom/commit', [C\BomController::class, 'commit'])->name('bom.commit');
        Route::post('bom/{bom}/deactivate-preview', [C\BomController::class, 'deactivatePreview'])->name(
            'bom.deactivate-preview',
        );
    });
    Route::delete('bom/{bom}', [C\BomController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('bom.destroy');
    Route::get('bom', [C\BomController::class, 'index'])
        ->middleware('can:master.view')
        ->name('bom.index');
    Route::get('bom/{bom}', [C\BomController::class, 'show'])
        ->middleware('can:master.view')
        ->name('bom.show');
    Route::middleware('can:import.manage')->group(function () {
        Route::get('sales-orders/create', [C\SalesOrderController::class, 'create'])->name('sales-orders.create');
        Route::get('sales-orders/{salesOrder}/edit', [C\SalesOrderController::class, 'edit'])->name('sales-orders.edit');
        Route::post('sales-orders/preview', [C\SalesOrderController::class, 'preview'])->name('sales-orders.preview');
        Route::post('sales-orders/commit', [C\SalesOrderController::class, 'commit'])->name('sales-orders.commit');
    });
    Route::delete('sales-orders/{salesOrder}', [C\SalesOrderController::class, 'destroy'])
        ->middleware('can:admin')
        ->name('sales-orders.destroy');
    Route::get('sales-orders', [C\SalesOrderController::class, 'index'])
        ->middleware('can:import.view')
        ->name('sales-orders.index');
    Route::get('bom-conversion', [C\BomConversionController::class, 'index'])
        ->middleware('can:import.view')
        ->name('bom-conversion.index');
    Route::get('material-accumulation', [C\MaterialAccumulationController::class, 'index'])
        ->middleware('can:import.view')
        ->name('material-accumulation.index');
    Route::get('stock-transactions', [C\StockTransactionController::class, 'index'])->middleware('can:import.view')->name('stock-transactions.index');
    Route::middleware('can:import.manage')->group(function () {
        Route::get('stock-transactions/create', [C\StockTransactionController::class, 'create'])->name('stock-transactions.create');
        Route::get('stock-transactions/opening/create', [C\StockTransactionController::class, 'openingCreate'])->name('stock-transactions.opening.create');
        Route::post('stock-transactions/opening', [C\StockTransactionController::class, 'openingStore'])->name('stock-transactions.opening.store');
        Route::get('stock-transactions/accounts/{stockAccount}/opening/edit', [C\StockTransactionController::class, 'openingEdit'])->whereNumber('stockAccount')->name('stock-transactions.opening.edit');
        Route::put('stock-transactions/accounts/{stockAccount}/opening', [C\StockTransactionController::class, 'openingUpdate'])->whereNumber('stockAccount')->name('stock-transactions.opening.update');
        Route::post('stock-transactions', [C\StockTransactionController::class, 'store'])->name('stock-transactions.store');
        Route::get('stock-transactions/movements/{stockMovement}/edit', [C\StockTransactionController::class, 'edit'])->whereNumber('stockMovement')->name('stock-transactions.edit');
        Route::put('stock-transactions/movements/{stockMovement}', [C\StockTransactionController::class, 'update'])->whereNumber('stockMovement')->name('stock-transactions.update');
    });
    Route::delete('stock-transactions/movements/{stockMovement}', [C\StockTransactionController::class, 'destroy'])->middleware('can:admin')->whereNumber('stockMovement')->name('stock-transactions.destroy');
    Route::get('stock-transactions/{stockAccount}', [C\StockTransactionController::class, 'show'])->middleware('can:import.view')->whereNumber('stockAccount')->name('stock-transactions.show');

    Route::get('calculation-import', [C\ImportCalculationController::class, 'index'])
        ->middleware('can:import.view')->name('calculation-import.index');
    Route::middleware('can:import.manage')->group(function () {
        Route::get('calculation-import/targets', [C\ImportCalculationController::class, 'targets'])->name('calculation-import.targets');
        Route::put('calculation-import/targets', [C\ImportCalculationController::class, 'updateTargets'])->name('calculation-import.targets.update');
        Route::get('calculation-import/{key}/edit', [C\ImportCalculationController::class, 'edit'])->name('calculation-import.edit');
        Route::post('calculation-import', [C\ImportCalculationController::class, 'store'])->name('calculation-import.store');
    });
    Route::get('calculation-local', [C\LocalCalculationController::class, 'index'])
        ->middleware('can:import.view')->name('calculation-local.index');
    Route::get('calculation-local/{key}/edit', [C\LocalCalculationController::class, 'edit'])
        ->middleware('can:import.manage')->name('calculation-local.edit');
    Route::post('calculation-local', [C\LocalCalculationController::class, 'store'])
        ->middleware('can:import.manage')->name('calculation-local.store');
    Route::prefix('imports/so')
        ->name('imports.so.')
        ->group(function () {
            Route::middleware('can:import.manage')->group(function () {
                Route::get('/', [C\SoImportController::class, 'index'])->name('index');
                Route::get('/template', [C\SoImportController::class, 'template'])->name('template');
                Route::get('/example', [C\SoImportController::class, 'example'])->name('example');
                Route::post('/preview', [C\SoImportController::class, 'preview'])->name('preview');
                Route::post('/{batch}/commit', [C\SoImportController::class, 'commit'])->name('commit');
                Route::post('/{batch}/reprocess', [C\SoImportController::class, 'reprocess'])->name('reprocess');
            });
            Route::middleware('can:import.view')->group(function () {
                Route::get('/history', [C\SoImportController::class, 'history'])->name('history');
                Route::get('/{batch}', [C\SoImportController::class, 'show'])->name('show');
                Route::get('/{batch}/export', [C\SoImportController::class, 'export'])->name('export');
                Route::get('/{batch}/source', [C\SoImportController::class, 'source'])->name('source');
            });
        });
    Route::prefix('imports/bom')
        ->name('imports.bom.')
        ->group(function () {
            Route::middleware('can:import.manage')->group(function () {
                Route::get('/', [C\BomImportController::class, 'index'])->name('index');
                Route::get('/template', [C\BomImportController::class, 'template'])->name('template');
                Route::post('/preview', [C\BomImportController::class, 'preview'])->name('preview');
                Route::post('/{batch}/commit', [C\BomImportController::class, 'commit'])->name('commit');
                Route::post('/{batch}/reprocess', [C\BomImportController::class, 'reprocess'])->name('reprocess');
            });
            Route::middleware('can:import.view')->group(function () {
                Route::get('/history', [C\BomImportController::class, 'history'])->name('history');
                Route::get('/{batch}', [C\BomImportController::class, 'show'])->name('show');
                Route::get('/{batch}/export', [C\BomImportController::class, 'export'])->name('export');
                Route::get('/{batch}/source', [C\BomImportController::class, 'source'])->name('source');
            });
        });
    Route::get('audit-logs', [C\AuditLogController::class, 'index'])
        ->middleware('can:audit.view')
        ->name('audit.index');
    Route::middleware('can:admin')->group(function () {
        Route::resource('users', C\UserController::class)->except('destroy');
        Route::resource('roles', C\RolePermissionController::class)->except(['show', 'destroy']);
    });
});
