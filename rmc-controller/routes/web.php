<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers as C;
use App\Models as M;
Route::model('cycle',M\PlanningCycle::class);
Route::model('bom',M\BomItem::class);
Route::model('batch',M\ImportBatch::class);
Route::model('run',M\CalculationRun::class);
Route::model('user',M\User::class);
Route::model('role',M\Role::class);
Route::model('customer',M\Customer::class);
Route::model('part_fg',M\PartFg::class);
Route::model('material',M\Material::class);
Route::model('supplier',M\Supplier::class);
Route::model('warehouse',M\Warehouse::class);
Route::model('unit',M\Unit::class);
Route::middleware('guest')->group(function () {
 Route::get('/login',[C\AuthController::class,'create'])->name('login');
 Route::post('/login',[C\AuthController::class,'store'])->name('login.store');
});
Route::middleware('auth')->group(function () {
 Route::post('/logout',[C\AuthController::class,'destroy'])->name('logout');
 Route::get('/',C\DashboardController::class)->middleware('permission:dashboard.view')->name('dashboard');
 Route::resource('customers',C\CustomerController::class)->parameters(['customers'=>'customer'])->only(['create','store','edit','update','destroy'])->middleware('permission:master.manage');
 Route::resource('customers',C\CustomerController::class)->parameters(['customers'=>'customer'])->only(['index','show'])->middleware('permission:master.view');
 Route::resource('part_fgs',C\PartFgController::class)->parameters(['part_fgs'=>'part_fg'])->only(['create','store','edit','update','destroy'])->middleware('permission:master.manage');
 Route::resource('part_fgs',C\PartFgController::class)->parameters(['part_fgs'=>'part_fg'])->only(['index','show'])->middleware('permission:master.view');
 Route::resource('materials',C\MaterialController::class)->parameters(['materials'=>'material'])->only(['create','store','edit','update','destroy'])->middleware('permission:master.manage');
 Route::resource('materials',C\MaterialController::class)->parameters(['materials'=>'material'])->only(['index','show'])->middleware('permission:master.view');
 Route::resource('suppliers',C\SupplierController::class)->parameters(['suppliers'=>'supplier'])->only(['create','store','edit','update','destroy'])->middleware('permission:master.manage');
 Route::resource('suppliers',C\SupplierController::class)->parameters(['suppliers'=>'supplier'])->only(['index','show'])->middleware('permission:master.view');
 Route::resource('warehouses',C\WarehouseController::class)->parameters(['warehouses'=>'warehouse'])->only(['create','store','edit','update','destroy'])->middleware('permission:master.manage');
 Route::resource('warehouses',C\WarehouseController::class)->parameters(['warehouses'=>'warehouse'])->only(['index','show'])->middleware('permission:master.view');
 Route::resource('units',C\UnitController::class)->parameters(['units'=>'unit'])->only(['create','store','edit','update','destroy'])->middleware('permission:master.manage');
 Route::resource('units',C\UnitController::class)->parameters(['units'=>'unit'])->only(['index','show'])->middleware('permission:master.view');
 Route::resource('cycles',C\PlanningCycleController::class)->parameters(['cycles'=>'cycle'])->only(['create','store','edit','update'])->middleware('permission:planning.manage');
 Route::resource('cycles',C\PlanningCycleController::class)->parameters(['cycles'=>'cycle'])->only(['index','show'])->middleware('permission:planning.view');
 Route::middleware('permission:master.manage')->group(function () {
  Route::get('bom/create',[C\BomController::class,'create'])->name('bom.create');
  Route::get('bom/{bom}/edit',[C\BomController::class,'edit'])->name('bom.edit');
  Route::post('bom/preview',[C\BomController::class,'preview'])->name('bom.preview');
  Route::post('bom/commit',[C\BomController::class,'commit'])->name('bom.commit');
  Route::post('bom/{bom}/deactivate-preview',[C\BomController::class,'deactivatePreview'])->name('bom.deactivate-preview');
 });
 Route::get('bom',[C\BomController::class,'index'])->middleware('permission:master.view')->name('bom.index');
 Route::get('bom/{bom}',[C\BomController::class,'show'])->middleware('permission:master.view')->name('bom.show');
 Route::get('bom-conversion',[C\BomConversionController::class,'index'])->middleware('permission:import.view')->name('bom-conversion.index');
 Route::prefix('imports/so')->name('imports.so.')->group(function () {
  Route::middleware('permission:import.manage')->group(function () {
   Route::get('/',[C\SoImportController::class,'index'])->name('index');
   Route::get('/template',[C\SoImportController::class,'template'])->name('template');
   Route::get('/example',[C\SoImportController::class,'example'])->name('example');
   Route::post('/preview',[C\SoImportController::class,'preview'])->name('preview');
   Route::post('/{batch}/commit',[C\SoImportController::class,'commit'])->name('commit');
   Route::post('/{batch}/reprocess',[C\SoImportController::class,'reprocess'])->name('reprocess');
  });
  Route::middleware('permission:import.view')->group(function () {
   Route::get('/history',[C\SoImportController::class,'history'])->name('history');
   Route::get('/{batch}',[C\SoImportController::class,'show'])->name('show');
   Route::get('/{batch}/export',[C\SoImportController::class,'export'])->name('export');
   Route::get('/{batch}/source',[C\SoImportController::class,'source'])->name('source');
  });
 });
 Route::prefix('imports/bom')->name('imports.bom.')->group(function () {
  Route::middleware('permission:import.manage')->group(function () {
   Route::get('/',[C\BomImportController::class,'index'])->name('index');
   Route::get('/template',[C\BomImportController::class,'template'])->name('template');
   Route::post('/preview',[C\BomImportController::class,'preview'])->name('preview');
   Route::post('/{batch}/commit',[C\BomImportController::class,'commit'])->name('commit');
   Route::post('/{batch}/reprocess',[C\BomImportController::class,'reprocess'])->name('reprocess');
  });
  Route::middleware('permission:import.view')->group(function () {
   Route::get('/history',[C\BomImportController::class,'history'])->name('history');
   Route::get('/{batch}',[C\BomImportController::class,'show'])->name('show');
   Route::get('/{batch}/export',[C\BomImportController::class,'export'])->name('export');
   Route::get('/{batch}/source',[C\BomImportController::class,'source'])->name('source');
  });
 });
 Route::prefix('imports/forecast')->name('imports.forecast.')->group(function () {
  Route::middleware('permission:import.manage')->group(function () {
   Route::get('/',[C\ForecastImportController::class,'index'])->name('index');
   Route::get('/template',[C\ForecastImportController::class,'template'])->name('template');
   Route::post('/preview',[C\ForecastImportController::class,'preview'])->name('preview');
   Route::post('/{batch}/commit',[C\ForecastImportController::class,'commit'])->name('commit');
   Route::post('/{batch}/reprocess',[C\ForecastImportController::class,'reprocess'])->name('reprocess');
  });
  Route::middleware('permission:import.view')->group(function () {
   Route::get('/history',[C\ForecastImportController::class,'history'])->name('history');
   Route::get('/{batch}',[C\ForecastImportController::class,'show'])->name('show');
   Route::get('/{batch}/export',[C\ForecastImportController::class,'export'])->name('export');
   Route::get('/{batch}/source',[C\ForecastImportController::class,'source'])->name('source');
  });
 });
 Route::prefix('calculations/local')->name('calculations.local.')->group(function () {
 Route::get('/',[C\CalculationLocalController::class,'index'])->middleware('permission:calculation.view')->name('index');
 Route::middleware('permission:calculation.manage')->group(function () {
  Route::get('/{material}/input',[C\CalculationLocalController::class,'edit'])->name('edit');
  Route::post('/preview',[C\CalculationLocalController::class,'preview'])->name('preview');
  Route::post('/commit',[C\CalculationLocalController::class,'commit'])->name('commit');
  Route::post('/run',[C\CalculationLocalController::class,'run'])->name('run');
 });
 });
 Route::prefix('calculations/import')->name('calculations.import.')->group(function () {
 Route::get('/',[C\CalculationImportController::class,'index'])->middleware('permission:calculation.view')->name('index');
 Route::middleware('permission:calculation.manage')->group(function () {
  Route::get('/{material}/input',[C\CalculationImportController::class,'edit'])->name('edit');
  Route::post('/preview',[C\CalculationImportController::class,'preview'])->name('preview');
  Route::post('/commit',[C\CalculationImportController::class,'commit'])->name('commit');
  Route::post('/run',[C\CalculationImportController::class,'run'])->name('run');
 });
 });
 Route::get('calculation-runs/{run}',[C\CalculationRunController::class,'show'])->middleware('permission:calculation.view')->name('calculation-runs.show');
 Route::middleware('permission:forecast.manage')->group(function () {
  Route::get('forecast-marketing/create',[C\ForecastMarketingController::class,'create'])->name('forecast-marketing.create');
  Route::post('forecast-marketing/preview',[C\ForecastMarketingController::class,'preview'])->name('forecast-marketing.preview');
  Route::post('forecast-marketing/commit',[C\ForecastMarketingController::class,'commit'])->name('forecast-marketing.commit');
 });
 Route::get('forecast-marketing',[C\ForecastMarketingController::class,'index'])->middleware('permission:forecast.view')->name('forecast-marketing.index');
 Route::get('forecast-marketing/history',[C\ForecastMarketingController::class,'history'])->middleware('permission:forecast.view')->name('forecast-marketing.history');
 Route::get('reports',[C\ReportController::class,'index'])->middleware('permission:report.view')->name('reports.index');
 Route::get('audit-logs',[C\AuditLogController::class,'index'])->middleware('permission:audit.view')->name('audit.index');
 Route::middleware('admin')->group(function () {
  Route::resource('users',C\UserController::class)->except('destroy');
  Route::resource('roles',C\RolePermissionController::class)->except(['show','destroy']);
 });
});

