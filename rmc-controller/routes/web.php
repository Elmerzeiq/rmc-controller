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
Route::model('a3Report', M\A3Report::class);
Route::model('holiday', M\A3Holiday::class);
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
    Route::get('calculation-import', [C\ImportCalculationController::class, 'index'])
        ->middleware('can:import.view')->name('calculation-import.index');
    Route::get('calculation-import/input-level', [C\ImportCalculationController::class, 'create'])
        ->middleware('can:import.manage')->name('calculation-import.create');
    Route::middleware('can:import.manage')->prefix('calculation-import/input-level')->name('calculation-import.levels.')->group(function () {
        Route::get('template', [C\ImportCalculationController::class, 'levelTemplate'])->name('template');
        Route::post('preview', [C\ImportCalculationController::class, 'previewLevels'])->name('preview');
        Route::get('{batch}', [C\ImportCalculationController::class, 'showLevels'])->whereNumber('batch')->name('show');
        Route::post('{batch}/commit', [C\ImportCalculationController::class, 'commitLevels'])->whereNumber('batch')->name('commit');
        Route::get('{batch}/source', [C\ImportCalculationController::class, 'levelSource'])->whereNumber('batch')->name('source');
    });
    Route::get('calculation-import/{key}/edit', [C\ImportCalculationController::class, 'edit'])
        ->middleware('can:import.manage')->where('key', '[a-f0-9]{64}')->name('calculation-import.edit');
    Route::post('calculation-import', [C\ImportCalculationController::class, 'store'])
        ->middleware('can:import.manage')->name('calculation-import.store');
    Route::middleware('can:import.manage')->prefix('a3-report/import-out')->name('a3-report.out-import.')->group(function () {
        Route::get('/', [C\A3ReportController::class, 'importOut'])->name('index');
        Route::get('template', [C\A3ReportController::class, 'outImportTemplate'])->name('template');
        Route::post('preview', [C\A3ReportController::class, 'previewOutImport'])->name('preview');
        Route::get('{batch}', [C\A3ReportController::class, 'showOutImport'])->name('show');
        Route::post('{batch}/commit', [C\A3ReportController::class, 'commitOutImport'])->name('commit');
        Route::get('{batch}/source', [C\A3ReportController::class, 'outImportSource'])->name('source');
    });
    Route::get('a3-report', [C\A3ReportController::class, 'index'])
        ->middleware('can:import.view')->name('a3-report.index');
    Route::middleware('can:import.manage')->prefix('a3-report/{a3Report}')->name('a3-report.')->group(function () {
        Route::post('material-settings', [C\A3ReportController::class, 'saveMaterialSettings'])->name('material-settings');
        Route::post('daily-values', [C\A3ReportController::class, 'saveDailyValue'])->name('daily-values');
        Route::post('holidays', [C\A3ReportController::class, 'storeHoliday'])->name('holidays.store');
        Route::delete('holidays/{holiday}', [C\A3ReportController::class, 'deleteHoliday'])->name('holidays.destroy');
    });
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
