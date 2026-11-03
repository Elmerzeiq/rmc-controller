<?php

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\Unit;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\UnitManagementService;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Included by check-bom-master.php; all checks use its in-memory database and transaction.
$unitEnvironment = $app->environment();
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    $unitService = app(UnitManagementService::class);
    $unitSeeder = app(UnitSeeder::class);
    $unitSeeder->run();
    $check(Unit::count() === 5, 'Unit seeding must provide the five initial units.');
    $pcs = Unit::where('code', 'PCS')->firstOrFail();
    $pcs->update(['name' => 'Custom piece name', 'is_active' => false]);
    $unitSeeder->run();
    $check(
        $pcs->fresh()->name === 'Custom piece name' && ! $pcs->fresh()->is_active,
        'Repeated Unit seeding must preserve configured names and status.',
    );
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

    $unitFields = ['part_no_fg_erp' => 'FG-A', 'part_no_erp' => 'UNIT-CHECK-MAT', 'source' => 'LOCAL', 'use' => '2', 'unit' => 'kg'];
    $unitBom = app(BomManagementService::class)->save($unitFields, app(BomMasterService::class)->revision());
    $kg = Unit::where('code', 'KG')->firstOrFail();
    $check(
        $unitBom->unit === 'KG' && $unitBom->unitDefinition->id === $kg->id &&
            $kg->bomRows()->whereKey($unitBom->id)->exists(),
        'Manual BOM must persist and relate a normalized Unit code.',
    );
    foreach (['NOT_REGISTERED', 'PCS'] as $invalidCode) {
        $reject(
            fn () => app(BomMasterService::class)->values([...$unitFields, 'unit' => $invalidCode]),
            'Unknown or inactive Unit codes must be rejected by BOM services.',
        );
        $check(
            $unitHttp('POST', route('bom.preview'), [...$unitFields, 'unit' => $invalidCode])->getStatusCode() === 422,
            'BOM HTTP validation must reject unknown or inactive Units.',
        );
    }
    $bomForm = $unitHttp('GET', route('bom.edit', $unitBom));
    $bomUnitDom = new DOMDocument;
    @$bomUnitDom->loadHTML($bomForm->getContent());
    $bomUnitXpath = new DOMXPath($bomUnitDom);
    $check(
        $bomForm->getStatusCode() === 200 &&
            $bomUnitXpath->query('//select[@name="unit"]/option[@value="KG" and @selected]')->length === 1 &&
            $bomUnitXpath->query('//select[@name="unit"]/option[@value="PCS"]')->length === 0,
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
    $legacyUnitBatch = $imports->preview('BOM', [], $workbook($legacyHeaders, [$legacyRow]));
    $check(
        $legacyUnitBatch->status === 'preview' && $legacyUnitBatch->rows()->first()->normalized_values['unit'] === 'KG',
        'Legacy imports without UNIT must preserve the existing BOM Unit.',
    );
    $imports->commit($legacyUnitBatch);
    $check(
        BomMaster::currentMaster()->where('part_no_erp', 'UNIT-CHECK-MAT')->firstOrFail()->unit === 'KG',
        'Committing a legacy workbook must not erase an assigned Unit.',
    );
    $invalidUnitBatch = $imports->preview('BOM', [], $workbook($unitHeaders, [$unitRow([...$unitFields, 'unit' => 'BAD_UNIT'])]));
    $check(
        $invalidUnitBatch->status === 'invalid' && str_contains(implode(' ', $invalidUnitBatch->rows()->first()->errors), 'UNIT'),
        'Import preview must report unknown Unit codes on their source row.',
    );
    $validUnitBatch = $imports->preview('BOM', [], $workbook($unitHeaders, [$unitRow([...$unitFields, 'unit' => 'm'])]));
    $check($validUnitBatch->status === 'preview', 'Import must accept registered Unit codes and normalize case.');
    $imports->commit($validUnitBatch);
    $currentUnitBom = BomMaster::currentMaster()->where('part_no_erp', 'UNIT-CHECK-MAT')->firstOrFail();
    $check($currentUnitBom->unit === 'M', 'Import commit must store the selected Unit.');

    $unitExport = $unitHttp('GET', route('bom-conversion.index'), ['cycle' => $cycle->id, 'q' => 'UNIT-CHECK-MAT', 'export' => 1]);
    ob_start();
    $unitExport->sendContent();
    $unitBinary = ob_get_clean();
    $unitExportPath = $temp.'/unit-conversion.xlsx';
    file_put_contents($unitExportPath, $unitBinary);
    $unitBook = IOFactory::load($unitExportPath);
    $unitSheet = $unitBook->getActiveSheet();
    $check(
        $unitSheet->getCell('Q1')->getValue() === 'UNIT' &&
            $unitSheet->getCell('Q2')->getValue() === 'M' &&
            $unitSheet->getCell('Q2')->getDataType() === 's' &&
            $unitSheet->getCell('R2')->getDataType() === 'n',
        'Conversion export must include Unit as text before numeric monthly requirements.',
    );
    $unitBook->disconnectWorksheets();

    $staleUnitBatch = $imports->preview('BOM', [], $workbook($unitHeaders, [$unitRow([...$unitFields, 'unit' => 'M'])]));
    $unitService->save(['code' => 'L', 'name' => 'Liter renamed', 'is_active' => true], Unit::where('code', 'L')->firstOrFail());
    $reject(fn () => $imports->commit($staleUnitBatch), 'Unit changes must invalidate earlier BOM previews.');
    app(BomManagementService::class)->deactivate($currentUnitBom, app(BomMasterService::class)->revision());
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
