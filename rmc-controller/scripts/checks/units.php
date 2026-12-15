<?php

use App\Http\Controllers\BomController;
use App\Http\Requests\BomRequest;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\Unit;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\ReportExportService;
use App\Services\UnitManagementService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Included by check-bom-master.php; all checks use its in-memory database and transaction.
$unitEnvironment = $app->environment();
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $unitService = app(UnitManagementService::class);
    $pcs = Unit::firstOrCreate(['code' => 'PCS'], ['name' => 'Custom piece name', 'is_active' => true]);
    $pcs->update(['name' => 'Custom piece name', 'is_active' => false]);
    $reject(fn () => $unitService->register('pcs'), 'Automatic registration must not reactivate inactive units.');
    $check($pcs->fresh()->name === 'Custom piece name' && ! $pcs->fresh()->is_active,
        'Automatic registration preserves configured names and inactive status.');
    $unitCookies = [];
    $unitHttp = function ($method, $url, $payload = []) use ($httpKernel, &$unitCookies) {
        $response = $httpKernel->handle(Request::create(
            $url, $method, $payload, $unitCookies, [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        foreach ($response->headers->getCookies() as $cookie) {
            $unitCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $unitList = $unitHttp('GET', route('units.index'));
    $check($unitList->getStatusCode() === 200 && str_contains($unitList->getContent(), 'Master Unit'), 'Master Unit must render for Admin.');
    $unitDom = new DOMDocument;
    @$unitDom->loadHTML($unitList->getContent());
    $unitXpath = new DOMXPath($unitDom);
    $check(
        $unitXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Unit"]')->length === 1,
        'Master Unit must have exactly one active sidebar item.',
    );
    foreach (['/units/create', '/units/'.$pcs->id.'/edit'] as $uri) {
        $check($unitHttp('GET', $uri)->getStatusCode() === 200, 'Unit create and edit forms must render.');
    }

    auth()->guard('web')->setUser($staff);
    $unitPayload = ['code' => ' test_unit ', 'name' => ' Test unit ', 'is_active' => 1];
    $check($unitHttp('POST', route('units.store'), $unitPayload)->getStatusCode() === 302, 'Staff must be able to create a Unit.');
    $testUnit = Unit::where('code', 'TEST_UNIT')->firstOrFail();
    $check($testUnit->name === 'Test unit', 'Unit input must trim names and normalize codes to uppercase.');
    $check($unitHttp('POST', route('units.store'), $unitPayload)->getStatusCode() === 422, 'Duplicate Unit codes must be rejected after normalization.');
    foreach ([
        ['code' => 'BAD CODE'], ['code' => str_repeat('X', 33)], ['name' => ''], ['is_active' => 'bad'],
    ] as $invalidUnit) {
        $check(
            $unitHttp('POST', route('units.store'), [...$unitPayload, ...$invalidUnit])->getStatusCode() === 422,
            'Unit code, name and status must be validated.',
        );
    }
    $check(
        $unitHttp('PUT', route('units.update', $testUnit), ['code' => 'TEST_EDIT', 'name' => 'Edited unit', 'is_active' => 0])->getStatusCode() === 302 &&
            $testUnit->fresh()->code === 'TEST_EDIT' && ! $testUnit->fresh()->is_active,
        'Staff must be able to rename and deactivate an unused Unit.',
    );
    $check(
        $unitHttp('DELETE', route('units.destroy', $testUnit), ['confirmed' => 1])->getStatusCode() === 403,
        'Staff must not be able to delete a Unit.',
    );
    auth()->guard('web')->setUser($viewer);
    $check(
        $unitHttp('GET', route('units.index'))->getStatusCode() === 200 &&
            $unitHttp('GET', route('units.create'))->getStatusCode() === 403 &&
            $unitHttp('POST', route('units.store'), $unitPayload)->getStatusCode() === 403 &&
            $unitHttp('PUT', route('units.update', $testUnit), $unitPayload)->getStatusCode() === 403 &&
            $unitHttp('DELETE', route('units.destroy', $testUnit), ['confirmed' => 1])->getStatusCode() === 403,
        'Viewer can list Units but cannot create, update or delete them.',
    );
    foreach ([$denied, $inactive] as $unitDeniedUser) {
        auth()->guard('web')->setUser($unitDeniedUser);
        $check($unitHttp('GET', route('units.index'))->getStatusCode() === 403, 'Unauthorized or inactive users must not access Master Unit.');
    }
    auth()->guard('web')->forgetUser();
    $check($unitHttp('GET', route('units.index'))->getStatusCode() === 401, 'Guests must not access Master Unit.');
    auth()->guard('web')->setUser($user->fresh());
    $check(
        $unitHttp('DELETE', route('units.destroy', $testUnit))->getStatusCode() === 422 &&
            Unit::whereKey($testUnit->id)->exists(),
        'Unit deletion requires confirmation.',
    );
    $check(
        $unitHttp('DELETE', route('units.destroy', $testUnit), ['confirmed' => 1])->getStatusCode() === 302 &&
            ! Unit::whereKey($testUnit->id)->exists(),
        'Admin may delete an unused Unit.',
    );

    $unitFields = completeBomFixture(['part_no_fg_erp' => 'FG-A', 'part_no_erp' => 'UNIT-CHECK-MAT', 'source' => 'LOCAL', 'use' => '2', 'unit' => 'kg']);
    $unitBom = app(BomManagementService::class)->save(completeBomFixture($unitFields), app(BomMasterService::class)->revision());
    $kg = Unit::where('code', 'KG')->firstOrFail();
    $check(
        $unitBom->unit === 'KG' && $unitBom->unitDefinition->id === $kg->id &&
            $kg->bomRows()->whereKey($unitBom->id)->exists(),
        'Manual BOM must persist and relate a normalized Unit code.',
    );
    foreach (['BAD CODE', str_repeat('X', 33), 'PCS'] as $invalidCode) {
        $reject(
            fn () => app(BomMasterService::class)->values(completeBomFixture([...$unitFields, 'unit' => $invalidCode])),
            'Malformed or inactive Unit codes must be rejected by BOM services.',
        );
        $check(
            $unitHttp('POST', route('bom.preview'), [...$unitFields, 'unit' => $invalidCode])->getStatusCode() === 422,
            'BOM HTTP validation must reject malformed or inactive Units.',
        );
    }
    $bomForm = $unitHttp('GET', route('bom.edit', $unitBom));
    $bomUnitDom = new DOMDocument;
    @$bomUnitDom->loadHTML($bomForm->getContent());
    $bomUnitXpath = new DOMXPath($bomUnitDom);
    $check(
        $bomForm->getStatusCode() === 200 &&
            $bomUnitXpath->query('//input[@name="unit" and @value="KG" and @maxlength="32"]')->length === 1 &&
            $bomUnitXpath->query('//button[@data-master-option="PCS"]')->length === 0,
        'BOM Unit dropdown must select the saved code and exclude inactive units.',
    );
    $check(
        $unitHttp('PUT', route('units.update', $kg), ['code' => 'KG-NEW', 'name' => 'Kilogram', 'is_active' => 1])->getStatusCode() === 422 &&
            $unitHttp('PUT', route('units.update', $kg), ['code' => 'KG', 'name' => 'Kilogram', 'is_active' => 0])->getStatusCode() === 422 &&
            $unitHttp('DELETE', route('units.destroy', $kg), ['confirmed' => 1])->getStatusCode() === 422,
        'Used Unit codes cannot be renamed, deactivated while active BOM uses them, or deleted.',
    );
    $check(
        $unitHttp('PUT', route('units.update', $kg), ['code' => 'KG', 'name' => 'Kilogram updated', 'is_active' => 1])->getStatusCode() === 302,
        'A used Unit name may be corrected without changing its code.',
    );
    $unitHeaders = array_keys(ExcelHeaderMapper::BOM);
    $unitRow = fn ($fields) => array_map(fn ($field) => $fields[$field] ?? null, array_values(ExcelHeaderMapper::BOM));
    $legacyHeaders = array_slice($unitHeaders, 0, -1);
    $legacyRow = array_slice($unitRow($unitFields), 0, -1);
    $reject(fn () => $imports->preview('BOM', [], $workbook($legacyHeaders, [$legacyRow])),
        'A BOM import without the required UNIT header is rejected before preview.');
    $check(
        BomMaster::currentMaster()->where('part_no_erp', 'UNIT-CHECK-MAT')->firstOrFail()->unit === 'KG',
        'Committing a legacy workbook must not erase an assigned Unit.',
    );
    $invalidUnitBatch = $imports->preview('BOM', [], $workbook($unitHeaders, [$unitRow([...$unitFields, 'unit' => 'BAD UNIT'])]));
    $check(
        $invalidUnitBatch->status === 'invalid' && str_contains(implode(' ', $invalidUnitBatch->rows()->first()->errors), 'UNIT'),
        'Import preview must report malformed Unit codes on their source row.',
    );
    $newUnitFields = [...$unitFields, 'part_no_erp' => 'UNIT-NEW-MANUAL', 'unit' => ' auto_unit '];
    $newPreview = $unitHttp('POST', route('bom.preview'), $newUnitFields);
    $check($newPreview->getStatusCode() === 200 && ! Unit::where('code', 'AUTO_UNIT')->exists(),
        'Manual preview accepts a new normalized Unit without creating master data.');
    $newUnitDom = new DOMDocument;
    @$newUnitDom->loadHTML($newPreview->getContent());
    $newUnitToken = (new DOMXPath($newUnitDom))->query('//input[@name="token"]')->item(0)?->getAttribute('value');
    $check($unitHttp('POST', route('bom.commit'), ['token' => $newUnitToken, 'confirmed' => 1])->getStatusCode() === 302
        && Unit::where('code', 'AUTO_UNIT')->where('name', 'AUTO_UNIT')->where('is_active', true)->exists(),
        'Manual commit creates a new active Unit with its code as the initial name.');
    $unitService->register(' auto_unit ');
    $check(Unit::where('code', 'AUTO_UNIT')->count() === 1, 'Repeated registration never duplicates normalized Unit codes.');
    Unit::where('code', 'M')->delete();
    $validUnitBatch = $imports->preview('BOM', [], $workbook($unitHeaders, [$unitRow([...$unitFields, 'unit' => 'm'])]));
    $check($validUnitBatch->status === 'preview' && ! Unit::where('code', 'M')->exists(), 'Import preview accepts new Unit codes without creating master data.');
    $imports->commit($validUnitBatch);
    $check(Unit::where('code', 'M')->where('name', 'M')->where('is_active', true)->exists(), 'Import commit registers the new normalized Unit.');
    $currentUnitBoms = BomMaster::currentMaster()->where('part_no_erp', 'UNIT-CHECK-MAT')->get();
    $currentUnitBom = $currentUnitBoms->firstWhere('unit', 'KG');
    $check($currentUnitBoms->count() === 2 &&
        $currentUnitBoms->where('unit', 'KG')->count() === 1 &&
        $currentUnitBoms->where('unit', 'M')->count() === 1,
        'Importing a different Unit creates a distinct active BOM row and preserves the previous row.');

    $unitExport = $unitHttp('GET', route('bom-conversion.index'), ['q' => 'UNIT-CHECK-MAT', 'export' => 1]);
    ob_start();
    $unitExport->sendContent();
    $unitBinary = ob_get_clean();
    $unitExportPath = $temp.'/unit-conversion.xlsx';
    file_put_contents($unitExportPath, $unitBinary);
    $unitBook = IOFactory::load($unitExportPath);
    $unitSheet = $unitBook->getActiveSheet();
    $unitColumn = count(ExcelHeaderMapper::BOM);
    $exportedUnits = [
        $unitSheet->getCell([$unitColumn, 2])->getValue(),
        $unitSheet->getCell([$unitColumn, 3])->getValue(),
    ];
    $check(
        $unitSheet->getCell([$unitColumn, 1])->getValue() === 'UNIT' &&
            in_array('KG', $exportedUnits, true) && in_array('M', $exportedUnits, true) &&
            $unitSheet->getCell([$unitColumn, 2])->getDataType() === 's' &&
            $unitSheet->getCell([$unitColumn + 1, 2])->getDataType() === 'n',
        'Conversion export must include distinct BOM Units as text before numeric monthly requirements.',
    );
    $unitBook->disconnectWorksheets();

    $staleUnitBatch = $imports->preview('BOM', [], $workbook($unitHeaders, [$unitRow([...$unitFields, 'unit' => 'M'])]));
    $unitService->save(['code' => 'L', 'name' => 'Liter renamed', 'is_active' => true], Unit::firstOrCreate(['code' => 'L'], ['name' => 'Liter', 'is_active' => true]));
    $reject(fn () => $imports->commit($staleUnitBatch), 'Unit changes must invalidate earlier BOM previews.');
    app(BomManagementService::class)->deactivate($currentUnitBom, app(BomMasterService::class)->revision());
    app(BomManagementService::class)->deactivate($currentUnitBoms->firstWhere('unit', 'M'), app(BomMasterService::class)->revision());
    $meter = Unit::where('code', 'M')->firstOrFail();
    $unitService->save(['code' => 'M', 'name' => 'Meter', 'is_active' => false], $meter);
    $reject(fn () => $unitService->delete($meter), 'Historical BOM references must protect Unit deletion.');
    $check(
        AuditLog::where('action', 'unit.create')->exists() &&
            AuditLog::where('action', 'unit.update')->exists() &&
            AuditLog::where('action', 'unit.delete')->exists(),
        'Unit create, update and delete must be audited.',
    );
} finally {
    DB::rollBack();
    $app->instance('env', $unitEnvironment);
    auth()->guard('web')->setUser($user->fresh());
}

// Material details are tested here to keep all changes in existing files.
$detailEnvironment = $app->environment();
$detailRequest = app('request');
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());

    $detailRows = BomMaster::count();
    Schema::table('bom_master', function (Blueprint $table) {
        $table->dropColumn(['part_name', 'specification', 'price']);
    });
    $check(Artisan::call('rmc:upgrade-bom-details') === 0 &&
        Schema::hasColumns('bom_master', ['part_name', 'specification', 'price']) &&
        BomMaster::count() === $detailRows, 'Existing schema upgrade must add nullable fields without losing BOM rows.');
    $check(Artisan::call('rmc:upgrade-bom-details') === 0 &&
        BomMaster::count() === $detailRows, 'Repeating the schema upgrade must be safe.');
    $detailMaster = app(BomMasterService::class);
    $detailManager = app(BomManagementService::class);
    $detailImports = app(ImportService::class);
    $detailFields = completeBomFixture([
        'part_no_fg_erp' => 'TEST-DETAIL-FG', 'part_no_erp' => 'TEST-DETAIL-MATERIAL',
        'source' => 'LOCAL', 'supplier_raw' => 'TEST-DETAIL-SUPPLIER', 'use' => '1234567,1234', 'unit' => 'PCS',
        'part_name' => 'Baut M10', 'specification' => "Stainless steel\nDiameter 10 mm, panjang 50 mm",
        'ukuran_material' => '1234567', 'price' => '1500,50',
    ]);
    $detailItem = $detailManager->save(completeBomFixture($detailFields), $detailMaster->revision());
    $check($detailItem->part_name === 'Baut M10' && $detailItem->specification === $detailFields['specification'] &&
        $detailItem->use === '1234567.123400' && $detailItem->ukuran_material === 1234567 &&
        $detailItem->price === '1500.500000',
        'Manual BOM must retain four-decimal USE, material size, name, multiline specification, and comma-decimal price.');
    $check(BomMaster::formatUse($detailItem->use) === '1,234,567.1234' &&
        BomMaster::formatUse('1234.000000') === '1,234' &&
        BomMaster::formatUse('1.234500') === '1.2345',
        'USE formatting must group thousands, use a decimal point, and trim trailing zeros.');
    $check(BomMaster::formatPrice($detailItem->price) === '1,500.50' &&
        BomMaster::formatPrice('0.000001') === '0.000001' &&
        BomMaster::formatPrice('999999999999.123456') === '999,999,999,999.123456' &&
        BomMaster::formatPrice(null) === null, 'Price formatting must retain precision and distinguish missing values.');
    $detailRequestRules = new class extends BomRequest
    {
        public function normalizePrice(): void
        {
            $this->prepareForValidation();
        }
    };
    foreach (['1,234.56' => '1234.56', '1.234' => '1.234', '0.0001' => '0.0001'] as $entered => $expected) {
        $detailRequestRules->initialize([], [...$detailFields, 'use' => $entered, 'price' => $entered, 'ukuran_material' => '1,234']);
        $detailRequestRules->setMethod('POST');
        $detailRequestRules->normalizePrice();
        $check($detailRequestRules->input('use') === $expected && $detailRequestRules->input('price') === $expected &&
            $detailRequestRules->input('ukuran_material') === '1234',
            'US grouped form input preserves decimal values and normalizes thousands.');
    }
    $detailRequestRules->initialize([], $detailFields);
    $detailRequestRules->setMethod('POST');
    $detailRequestRules->normalizePrice();
    $check($detailRequestRules->input('price') === '1500.50' &&
        $detailRequestRules->input('use') === '1234567.1234' &&
        $detailRequestRules->input('ukuran_material') === '1234567' &&
        Validator::make($detailRequestRules->all(), $detailRequestRules->rules())->passes(),
        'HTTP requests must normalize grouped four-decimal USE and comma-decimal prices.');
    $formattedSizeRequest = new class extends BomRequest
    {
        public function normalizeSize(): void
        {
            $this->prepareForValidation();
        }
    };
    $formattedSizeRequest->initialize([], [...$detailFields, 'ukuran_material' => '1.234.567']);
    $formattedSizeRequest->setMethod('POST');
    $formattedSizeRequest->normalizeSize();
    $check($formattedSizeRequest->input('ukuran_material') === '1234567' &&
        Validator::make($formattedSizeRequest->all(), $formattedSizeRequest->rules())->passes(),
        'Formatted material size must normalize to an integer before request validation.');
    $formattedUseRequest = new class extends BomRequest
    {
        public function normalizeUse(): void
        {
            $this->prepareForValidation();
        }
    };
    $formattedUseRequest->initialize([], [...$detailFields, 'use' => '1.234.567,1234']);
    $formattedUseRequest->setMethod('POST');
    $formattedUseRequest->normalizeUse();
    $check($formattedUseRequest->input('use') === '1234567.1234' &&
        Validator::make($formattedUseRequest->all(), $formattedUseRequest->rules())->passes(),
        'Formatted USE must normalize to a valid four-decimal value before request validation.');
    $check(Validator::make([...$detailFields, 'ukuran_material' => '1.5'], $detailRequestRules->rules())->fails(),
        'HTTP requests must reject fractional material sizes.');
    $check(Validator::make([...$detailFields, 'use' => '1.12345'], $detailRequestRules->rules())->fails(),
        'HTTP requests must reject USE values with more than four decimal places.');
    $check($detailMaster->values(completeBomFixture([...$detailFields, 'use' => '1.2345']))['use'] === '1.234500',
        'Manual BOM validation must accept USE values with four decimal places.');
    $check($detailMaster->values(completeBomFixture([...$detailFields, 'use' => '1.234']))['use'] === '1.234000',
        'Manual USE keeps a dot followed by three decimal digits as a decimal value.');
    $reject(fn () => $detailMaster->values(completeBomFixture([...$detailFields, 'use' => '1.12345'])),
        'Manual BOM validation must reject USE values with more than four decimal places.');
    foreach (['-1', '1.234.500', '1500,50,1'] as $badPrice) {
        $reject(fn () => $detailMaster->values(completeBomFixture([...$detailFields, 'price' => $badPrice])), 'Malformed or negative prices must be rejected.');
    }
    foreach (['0', '-1', '1.5', '4294967296'] as $badSize) {
        $reject(fn () => $detailMaster->values(completeBomFixture([...$detailFields, 'ukuran_material' => $badSize])),
            'Material size must reject negative, fractional, and out-of-range values.');
    }
    $check($detailMaster->values([...$detailFields, 'ukuran_material' => '4294967295'])['ukuran_material'] === 4294967295,
        'Material size accepts the unsigned integer limit.');
    $check($detailMaster->values([...$detailFields, 'ukuran_material' => null])['ukuran_material'] === null,
        'Optional material size accepts NULL.');
    $check($detailMaster->values(completeBomFixture([...$detailFields, 'specification' => str_repeat('S', 1000)]))['specification'] === str_repeat('S', 1000),
        'Specifications must support one thousand characters.');
    $reject(fn () => $detailMaster->values(completeBomFixture([...$detailFields, 'specification' => str_repeat('S', 1001)])),
        'Specifications above one thousand characters must be rejected.');
    $detailLegacy = array_filter(ExcelHeaderMapper::BOM, fn ($field) => ! in_array($field, ['part_name', 'specification', 'ukuran_material', 'price'], true));
    $reject(fn () => $detailImports->preview('BOM', [], $workbook(array_keys($detailLegacy),
        [array_map(fn ($field) => $detailFields[$field] ?? null, array_values($detailLegacy))])),
        'Legacy Excel without required detail columns is rejected before preview.');
    $fractionalUse = $detailImports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => [...$detailFields, 'use' => '1.12345'][$field] ?? null, array_values(ExcelHeaderMapper::BOM))]));
    $check($fractionalUse->status === 'preview' &&
        $fractionalUse->rows()->first()->normalized_values['use'] === '1.123500',
        'BOM import must round USE values with more than four decimal places.');
    $validDecimalUse = $detailImports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => [...$detailFields, 'use' => '1.2345'][$field] ?? null, array_values(ExcelHeaderMapper::BOM))]));
    $check($validDecimalUse->status === 'preview' &&
        $validDecimalUse->rows()->first()->normalized_values['use'] === '1.234500',
        'BOM import must accept USE values with up to four decimal places.');
    $numericDecimalUse = $detailImports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => [...$detailFields, 'use' => 0.08][$field] ?? null, array_values(ExcelHeaderMapper::BOM))]));
    $check($numericDecimalUse->status === 'preview' &&
        $numericDecimalUse->rows()->first()->normalized_values['use'] === '0.080000',
        'BOM import must preserve numeric Excel USE values exactly to six stored decimals.');
    $roundedDecimalUse = $detailImports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => [...$detailFields, 'use' => 0.0830005][$field] ?? null, array_values(ExcelHeaderMapper::BOM))]));
    $check($roundedDecimalUse->status === 'preview' &&
        $roundedDecimalUse->rows()->first()->normalized_values['use'] === '0.083000',
        'BOM import must round numeric USE values such as 0.0830005 to four decimal places.');
    $groupedDecimalUse = $detailImports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => [...$detailFields, 'use' => '1.234.567,1234'][$field] ?? null, array_values(ExcelHeaderMapper::BOM))]));
    $check($groupedDecimalUse->status === 'preview' &&
        $groupedDecimalUse->rows()->first()->normalized_values['use'] === '1234567.123400',
        'BOM import must normalize grouped Indonesian USE values with four decimal places.');
    $detailCurrent = BomMaster::currentMaster()->where('part_no_erp', 'TEST-DETAIL-MATERIAL')->firstOrFail();
    $check($detailCurrent->part_name === 'Baut M10' && $detailCurrent->price === '1500.500000' &&
        $detailCurrent->specification === $detailFields['specification'] && $detailCurrent->ukuran_material === 1234567,
        'Legacy import must preserve every material detail, including size.');
    $detailOriginalId = $detailCurrent->id;
    $detailNewFields = [...$detailFields, 'part_name' => 'Baut M10 baru', 'price' => '1750,25'];
    $detailPreview = $detailImports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => $detailNewFields[$field] ?? null, array_values(ExcelHeaderMapper::BOM))]));
    $check($detailPreview->status === 'preview' && $detailPreview->rows()->first()->normalized_values['price'] === '1750.250000',
        'New Excel must import the optional material fields and decimal price.');
    $detailImports->commit($detailPreview);
    $detailCurrent = BomMaster::currentMaster()->where('part_no_erp', 'TEST-DETAIL-MATERIAL')
        ->where('part_name', 'Baut M10 baru')->firstOrFail();
    $check(BomMaster::currentMaster()->whereKey($detailOriginalId)->exists(),
        'Importing changed material details preserves the previous active BOM row.');
    $detailController = app(BomController::class);
    $detailListRequest = Request::create('/bom', 'GET', ['q' => 'TEST-DETAIL-MATERIAL']);
    $app->instance('request', $detailListRequest);
    $detailList = $detailController->index($detailListRequest, app(ReportExportService::class))->render();
    $detailDom = new DOMDocument;
    @$detailDom->loadHTML($detailList);
    $detailXpath = new DOMXPath($detailDom);
    $check(str_contains($detailList, 'Baut M10 baru') && str_contains($detailList, 'Rp 1,750.25') &&
        substr_count($detailList, '1,234,567') >= 1 && str_contains($detailList, '1,234,567.1234') &&
        $detailXpath->query('//*[@data-bom-master-table]//th[normalize-space(.)="SPESIFIKASI"]')->length === 1 &&
        $detailXpath->query('//*[@data-bom-master-table]//th[normalize-space(.)="UKURAN MATERIAL"]')->length === 1 &&
        $detailXpath->query('//*[@data-bom-master-table]//th[normalize-space(.)="PART NAME"]')->length === 1 &&
        $detailXpath->query('//*[@data-bom-master-table]//th[normalize-space(.)="HARGA"]')->length === 1,
        'Master BOM must display all new headers and the formatted price.');
    $check($detailController->index(Request::create('/bom', 'GET', ['q' => 'Stainless steel']),
        app(ReportExportService::class))->getData()['records']->getCollection()->contains('id', $detailCurrent->id),
        'BOM global search must find material specifications.');
    $detailExport = $detailController->index(Request::create('/bom', 'GET', ['q' => 'TEST-DETAIL-MATERIAL', 'export' => 1]),
        app(ReportExportService::class));
    ob_start();
    $detailExport->sendContent();
    $detailExportPath = $temp.'/bom-material-details.xlsx';
    file_put_contents($detailExportPath, ob_get_clean());
    $detailBook = IOFactory::load($detailExportPath);
    $detailSheet = $detailBook->getActiveSheet();
    $detailPriceColumn = array_search('price', array_values(ExcelHeaderMapper::BOM), true) + 1;
    $detailSizeColumn = array_search('ukuran_material', array_values(ExcelHeaderMapper::BOM), true) + 1;
    $detailUseColumn = array_search('use', array_values(ExcelHeaderMapper::BOM), true) + 1;
    $detailNameColumn = array_search('part_name', array_values(ExcelHeaderMapper::BOM), true) + 1;
    $detailExportRow = null;
    for ($row = 2; $row <= $detailSheet->getHighestRow(); $row++) {
        if ($detailSheet->getCell([$detailNameColumn, $row])->getValue() === 'Baut M10 baru') {
            $detailExportRow = $row;
            break;
        }
    }
    $check($detailExportRow !== null &&
        $detailSheet->getCell([$detailPriceColumn, $detailExportRow])->getDataType() === 'n' &&
        (float) $detailSheet->getCell([$detailPriceColumn, $detailExportRow])->getValue() === 1750.25 &&
        $detailSheet->getCell([$detailSizeColumn, $detailExportRow])->getDataType() === 'n' &&
        (int) $detailSheet->getCell([$detailSizeColumn, $detailExportRow])->getValue() === 1234567 &&
        $detailSheet->getCell([$detailUseColumn, $detailExportRow])->getDataType() === 'n' &&
        (float) $detailSheet->getCell([$detailUseColumn, $detailExportRow])->getValue() === 1234567.1234,
        'Excel must export part names as text, material size and prices as numeric values.');
    $detailBook->disconnectWorksheets();
    $detailBlankFields = [...$detailNewFields, 'price' => null, 'part_name' => null, 'specification' => null, 'ukuran_material' => null];
    $detailBlank = $detailImports->preview('BOM', [], $workbook(array_keys(ExcelHeaderMapper::BOM),
        [array_map(fn ($field) => $detailBlankFields[$field] ?? null, array_values(ExcelHeaderMapper::BOM))]));
    $check($detailBlank->status === 'invalid', 'Explicit empty material details are rejected.');
    $reject(fn () => $detailImports->commit($detailBlank), 'A blank detail import cannot clear required fields.');
    $detailCleared = BomMaster::currentMaster()->where('part_no_erp', 'TEST-DETAIL-MATERIAL')
        ->where('part_name', 'Baut M10 baru')->firstOrFail();
    $check($detailCleared->price === '1750.250000' && $detailCleared->part_name === 'Baut M10 baru'
        && $detailCleared->specification === $detailFields['specification'] && $detailCleared->ukuran_material === 1234567,
        'Rejected empty detail imports preserve all existing material values.');
    $detailZero = $detailManager->save(completeBomFixture([...$detailFields, 'bom_id' => $detailCleared->id, 'price' => '0']), $detailMaster->revision());
    $check($detailZero->price === '0.000000', 'Zero must be preserved as a valid price.');
} finally {
    DB::rollBack();
    $app->instance('env', $detailEnvironment);
    $app->instance('request', $detailRequest);
    auth()->guard('web')->setUser($user->fresh());
}
