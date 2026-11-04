<?php

use App\Http\Controllers\MaterialAccumulationController;
use App\Models\BomMaster;
use App\Models\PlanningCycle;
use App\Models\SalesOrderRow;
use App\Services\BomConversionService;
use App\Services\BomManagementService;
use App\Services\BomMasterService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\MaterialAccumulationService;
use App\Services\PlanningPeriodService;
use App\Services\ReportExportService;
use App\Services\SalesOrderManualService;
use Database\Seeders\UnitSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Synthetic fixtures only; this module runs inside the in-memory integration suite.
$accumulationEnvironment = $app->environment();
$app->instance('env', 'testing');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    app(UnitSeeder::class)->run();
    $accService = app(MaterialAccumulationService::class);
    $accImports = app(ImportService::class);
    $accShared = '000-SYNTH-MATERIAL';
    $accFgA = 'SYNTH-ACC-FG-A';
    $accFgB = 'SYNTH-ACC-FG-B';
    $accFgUnused = 'SYNTH-ACC-FG-UNUSED';
    $accBom = fn ($fg, $material, $source, $unit, $use, $supplier = 'SYNTH-SUPPLIER') => [
        'part_no_fg_erp' => $fg, 'part_no_fg' => 'SYNTH-PART-'.$fg, 'part_no_erp' => $material,
        'source' => $source, 'unit' => $unit, 'use' => $use, 'supplier_raw' => $supplier,
    ];
    $accBomFields = [
        $accBom($accFgA, $accShared, 'LOCAL', 'PCS', '2'),
        $accBom($accFgB, $accShared, 'LOCAL', 'PCS', '0.5'),
        $accBom($accFgA, $accShared, 'LOCAL', 'PCS', '0.25', 'SYNTH-ALT-SUPPLIER'),
        $accBom($accFgA, $accShared, 'IMPORT', 'PCS', '4'),
        $accBom($accFgB, $accShared, 'LOCAL', 'KG', '2', 'SYNTH-KG-SUPPLIER'),
        $accBom($accFgA, $accShared, 'LOCAL', null, '0.1', 'SYNTH-UNSPECIFIED-UNIT-SUPPLIER'),
        $accBom($accFgA, 'SYNTH-OTHER-MATERIAL', 'LOCAL', 'PCS', '1'),
        $accBom($accFgUnused, $accShared, 'LOCAL', 'PCS', '7'),
    ];
    $accPaddingCount = 252;
    for ($accIndex = 0; $accIndex < $accPaddingCount; $accIndex++) {
        $accBomFields[] = $accBom($accFgA, sprintf('SYNTH-PADDING-%03d', $accIndex), 'LOCAL', 'PCS', '1');
    }
    $accImports->commit($accImports->preview('BOM', [], $workbook(
        array_keys(ExcelHeaderMapper::BOM),
        array_map(
            fn ($fields) => array_map(fn ($field) => $fields[$field] ?? null, array_values(ExcelHeaderMapper::BOM)),
            $accBomFields,
        ),
    )));
    $accSoRow = fn ($fg, $qty) => [
        'SYNTH-CUSTOMER', 'Synthetic customer', 'SYNTH-DESTINATION', 'Synthetic model',
        'SYNTH-MODEL', 'SYNTH-SO-PART-'.$fg, $fg, ...$qty,
    ];
    $accSo = $accImports->commit($accImports->preview(
        'SO',
        ['mode' => 'new', 'cycle_name' => 'Synthetic material totals', 'base_month' => '2034-03', 'end_month' => '2034-04'],
        $workbook(
            [...array_keys(ExcelHeaderMapper::SO), 'Mar-34', 'Apr-34'],
            [$accSoRow($accFgA, [11, 0]), $accSoRow($accFgB, [17, 5])],
        ),
    ));
    $accCycle = $accSo->cycle;
    app(PlanningPeriodService::class)->extend($accCycle, ['2034-03-01', '2034-05-01']);
    $accPeriods = $accCycle->periods()->orderBy('month')->get();
    $accPeriodIds = $accPeriods->pluck('id')->all();
    [$accMarch, $accApril, $accMay] = $accPeriods->all();

    $accRows = $accService->rows($accCycle->fresh(), $accPeriodIds);
    $accFind = fn ($rows, $source, $unit) => $rows->first(
        fn ($row) => $row['part_no_erp'] === $accShared && $row['source'] === $source && $row['unit'] === $unit,
    );
    $accLocalPcs = $accFind($accRows, 'LOCAL', 'PCS');
    $check(
        $accRows->count() === $accPaddingCount + 5 &&
            $accLocalPcs['months'] === [$accMarch->id => '33.250000', $accApril->id => '2.500000', $accMay->id => null],
        'Material accumulation must sum every related FG and supplier across all conversion chunks, after USE multiplication.',
    );
    $check(
        $accLocalPcs['fg_count'] === 2 && $accLocalPcs['bom_rows'] === 3,
        'FG counts must remain distinct when one FG has several supplier relations for the same material.',
    );
    $check(
        $accFind($accRows, 'IMPORT', 'PCS')['months'][$accMarch->id] === '44.000000' &&
            $accFind($accRows, 'LOCAL', 'KG')['months'][$accMarch->id] === '34.000000' &&
            $accFind($accRows, 'LOCAL', null)['months'][$accMarch->id] === '1.100000',
        'Source, units and missing units must form separate accumulation groups.',
    );
    $check(
        $accFind($accRows, 'IMPORT', 'PCS')['months'][$accApril->id] === '0.000000' &&
            $accFind($accRows, 'IMPORT', 'PCS')['months'][$accMay->id] === null,
        'Material totals must preserve explicit zero while keeping months without data empty.',
    );
    $accFiltered = $accService->rows($accCycle->fresh(), $accPeriodIds, 'LOCAL', $accShared);
    $check(
        $accFiltered->count() === 3 && $accFind($accFiltered, 'LOCAL', 'PCS')['months'][$accMarch->id] === '33.250000',
        'Source and material search filters must keep contributions from all matching FGs.',
    );
    $check(
        $accService->rows($accCycle->fresh(), [$accMay->id])->isEmpty(),
        'A selected month without any active SO must return no accumulation rows.',
    );

    $accCookies = [];
    $accHttp = function ($url, $query = []) use ($httpKernel, &$accCookies) {
        $response = $httpKernel->handle(Request::create(
            $url, 'GET', $query, $accCookies, [], ['HTTP_ACCEPT' => 'application/json'],
        ));
        foreach ($response->headers->getCookies() as $cookie) {
            $accCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    };
    $accUrl = route('material-accumulation.index');
    $accPage = $accHttp($accUrl, ['cycle' => $accCycle->id, 'source' => 'LOCAL', 'q' => $accShared]);
    $accDom = new DOMDocument;
    @$accDom->loadHTML($accPage->getContent());
    $accXpath = new DOMXPath($accDom);
    $accHeaders = [];
    foreach ($accXpath->query('//*[@data-material-accumulation-table]//thead/th|//*[@data-material-accumulation-table]//thead/tr/th') as $accHeader) {
        $accHeaders[] = trim($accHeader->textContent);
    }
    $check(
        $accPage->getStatusCode() === 200 &&
            $accHeaders === ['PART NO ERP', 'SOURCE', 'UNIT', 'Jumlah FG', 'Mar-34', 'Apr-34', 'May-34'] &&
            $accXpath->query('//*[@data-material-accumulation-table]//tbody/tr')->length === 3,
        'The accumulation page must show grouped material metadata and all cycle months.',
    );
    $check(
        $accXpath->query('//a[contains(@class,"nav-link") and @aria-current="page" and normalize-space(.)="Akumulasi Material"]')->length === 1 &&
            $accXpath->query('//a[contains(@class,"nav-link") and @aria-current="page"]')->length === 1,
        'Akumulasi Material must have exactly one active sidebar link.',
    );
    $check(
        $accXpath->query('//select[@name="cycle" and @data-cycle-reload]')->length === 1 &&
            $accXpath->query('//*[@data-material-accumulation-table]//a[contains(@href,"bom-conversion")]')->length === 3,
        'The page must support cycle reload and links to underlying conversion details.',
    );
    $accController = app(MaterialAccumulationController::class);
    $accRequest = Request::create('/material-accumulation', 'GET', ['cycle' => $accCycle->id, 'q' => 'SYNTH-PADDING', 'page' => 2]);
    $accView = $accController->index($accRequest, $accService, app(BomConversionService::class), app(ReportExportService::class));
    $accViewData = $accView->getData();
    $check(
        $accViewData['rows']->total() === $accPaddingCount &&
            $accViewData['rows']->currentPage() === 2 && $accViewData['rows']->count() === 20 &&
            $accViewData['summary'] === ['materials' => $accPaddingCount, 'groups' => $accPaddingCount, 'bom_rows' => $accPaddingCount] &&
            str_contains($accViewData['rows']->url(3), 'q=SYNTH-PADDING'),
        'Grouping must happen before pagination and pagination links must preserve filters.',
    );
    $accMonthPage = $accHttp($accUrl, [
        'cycle' => $accCycle->id, 'period' => $accApril->id, 'source' => 'IMPORT', 'q' => $accShared,
    ]);
    $accMonthDom = new DOMDocument;
    @$accMonthDom->loadHTML($accMonthPage->getContent());
    $accMonthXpath = new DOMXPath($accMonthDom);
    $check(
        $accMonthPage->getStatusCode() === 200 &&
            $accMonthXpath->query('//*[@data-material-accumulation-table]//thead/tr/th')->length === 5 &&
            $accMonthXpath->query('//*[@data-material-accumulation-table]//tbody/tr')->length === 1 &&
            str_contains($accMonthPage->getContent(), '0,00'),
        'Single-month filters must retain a valid group with zero material demand.',
    );

    $accExport = $accHttp($accUrl, [
        'cycle' => $accCycle->id, 'source' => 'LOCAL', 'q' => $accShared, 'export' => 1, 'page' => 99,
    ]);
    ob_start();
    $accExport->sendContent();
    $accBinary = ob_get_clean();
    $accExportPath = $temp.'/material-totals.xlsx';
    file_put_contents($accExportPath, $accBinary);
    $accBook = IOFactory::load($accExportPath);
    $accSheet = $accBook->getActiveSheet();
    $accExportValues = [];
    for ($accRowNumber = 2; $accRowNumber <= $accSheet->getHighestDataRow(); $accRowNumber++) {
        $accExportValues[(string) $accSheet->getCell('C'.$accRowNumber)->getValue()] = $accRowNumber;
    }
    $accPcsRow = $accExportValues['PCS'];
    $check(
        $accSheet->rangeToArray('A1:G1', null, false, false)[0] === ['PART NO ERP', 'SOURCE', 'UNIT', 'JUMLAH FG', 'Mar-34', 'Apr-34', 'May-34'] &&
            $accSheet->getHighestDataRow() === 4 && $accSheet->getHighestDataColumn() === 'G',
        'Accumulation export must include all filtered groups and selected months regardless of page.',
    );
    $check(
        $accSheet->getCell('A'.$accPcsRow)->getValue() === $accShared &&
            $accSheet->getCell('A'.$accPcsRow)->getDataType() === 's' &&
            $accSheet->getCell('D'.$accPcsRow)->getDataType() === 'n' &&
            $accSheet->getCell('E'.$accPcsRow)->getDataType() === 'n' &&
            (float) $accSheet->getCell('E'.$accPcsRow)->getValue() === 33.25 &&
            in_array($accSheet->getCell('G'.$accPcsRow)->getValue(), ['', null], true),
        'Export must preserve ERP codes as text, numeric totals and empty months.',
    );
    $accBook->disconnectWorksheets();

    $accOtherCycle = PlanningCycle::create([
        'name' => 'Synthetic empty totals', 'base_month' => '2034-03-01', 'end_month' => '2034-03-01',
        'created_by' => $user->id, 'is_active' => true, 'revision' => 0,
    ]);
    app(PlanningPeriodService::class)->extend($accOtherCycle, ['2034-03-01']);
    $accForeignPeriod = $accOtherCycle->periods()->firstOrFail();
    $check(
        $accHttp($accUrl, ['cycle' => $accOtherCycle->id])->getStatusCode() === 200 &&
            $accService->rows($accOtherCycle, [$accForeignPeriod->id])->isEmpty(),
        'A cycle without SO must not inherit material demand from another cycle.',
    );
    foreach ([
        ['period' => $accForeignPeriod->id],
        ['source' => 'INVALID'], ['page' => 0], ['cycle' => 99999999],
    ] as $accInvalidQuery) {
        $check(
            $accHttp($accUrl, ['cycle' => $accCycle->id, ...$accInvalidQuery])->getStatusCode() === 422,
            'Invalid accumulation filters must be rejected.',
        );
    }

    $accImports->commit($accImports->preview(
        'SO', ['mode' => 'upsert', 'planning_cycle_id' => $accCycle->id, 'base_month' => '2034-03', 'end_month' => '2034-03'],
        $workbook([...array_keys(ExcelHeaderMapper::SO), 'Mar-34'], [$accSoRow($accFgB, [19])]),
    ));
    $accAfterSo = $accService->rows($accCycle->fresh(), $accPeriodIds, 'LOCAL', $accShared);
    $check(
        $accFind($accAfterSo, 'LOCAL', 'PCS')['months'][$accMarch->id] === '34.250000' &&
            $accFind($accAfterSo, 'LOCAL', 'PCS')['months'][$accApril->id] === '2.500000',
        'Material accumulation must use the latest SO quantity without counting superseded versions.',
    );
    $accOldBom = BomMaster::currentMaster()->where('part_no_fg_erp', $accFgA)
        ->where('part_no_erp', $accShared)->where('source', 'LOCAL')->where('unit', 'PCS')
        ->where('supplier_raw', 'SYNTH-SUPPLIER')->firstOrFail();
    $accNewBom = app(BomManagementService::class)->save([
        ...$accBom($accFgA, $accShared, 'LOCAL', 'PCS', '3'), 'bom_id' => $accOldBom->id,
    ], app(BomMasterService::class)->revision());
    $accAfterBom = $accService->rows($accCycle->fresh(), $accPeriodIds, 'LOCAL', $accShared);
    $check(
        $accFind($accAfterBom, 'LOCAL', 'PCS')['months'][$accMarch->id] === '45.250000',
        'BOM revisions must update material totals and exclude superseded BOM versions.',
    );
    app(BomManagementService::class)->deactivate($accNewBom, app(BomMasterService::class)->revision());
    $accAfterDeactivate = $accService->rows($accCycle->fresh(), $accPeriodIds, 'LOCAL', $accShared);
    $check(
        $accFind($accAfterDeactivate, 'LOCAL', 'PCS')['months'][$accMarch->id] === '12.250000',
        'Deactivated BOM relations must no longer contribute to accumulated demand.',
    );

    auth()->guard('web')->setUser($viewer);
    $check(
        $accHttp($accUrl, ['cycle' => $accCycle->id, 'q' => $accShared])->getStatusCode() === 200 &&
            $accHttp($accUrl, ['cycle' => $accCycle->id, 'q' => $accShared, 'export' => 1])->getStatusCode() === 200,
        'Viewer with import.view may read and export material accumulation.',
    );
    foreach ([$denied, $inactive] as $accForbiddenUser) {
        auth()->guard('web')->setUser($accForbiddenUser);
        $check(
            $accHttp($accUrl, ['cycle' => $accCycle->id])->getStatusCode() === 403 &&
                $accHttp($accUrl, ['cycle' => $accCycle->id, 'export' => 1])->getStatusCode() === 403,
            'Unauthorized or inactive users cannot read or export material accumulation.',
        );
    }
    auth()->guard('web')->forgetUser();
    $check($accHttp($accUrl)->getStatusCode() === 401, 'Guests must authenticate before reading material accumulation.');
} finally {
    DB::rollBack();
    $app->instance('env', $accumulationEnvironment);
    auth()->guard('web')->setUser($user->fresh());
}

// This module only runs inside the isolated SQLite :memory: integration suite.
$forecastEnvironment = $app->environment();
$forecastClock = Carbon::getTestNow();
$app->instance('env', 'testing');
Carbon::setTestNow('2036-02-03 10:11:12');
DB::beginTransaction();
try {
    auth()->guard('web')->setUser($user->fresh());
    app(UnitSeeder::class)->run();
    $forecastImports = app(ImportService::class);
    $forecastConversion = app(BomConversionService::class);
    $forecastAccumulation = app(MaterialAccumulationService::class);
    $forecastFgA = 'TEST-FORECAST-A';
    $forecastFgB = 'TEST-FORECAST-B';
    $forecastFgC = 'TEST-FORECAST-C';
    $forecastMaterial = 'TEST-FORECAST-MATERIAL';
    foreach ([
        [$forecastFgA, $forecastMaterial, 'LOCAL', 'PCS', '2', 'TEST-MAIN'],
        [$forecastFgA, $forecastMaterial, 'LOCAL', 'PCS', '0.5', 'TEST-ALT'],
        [$forecastFgB, $forecastMaterial, 'LOCAL', 'PCS', '1', 'TEST-MAIN'],
        [$forecastFgA, $forecastMaterial, 'IMPORT', 'PCS', '1', 'TEST-MAIN'],
        [$forecastFgA, $forecastMaterial, 'LOCAL', 'KG', '0.1', 'TEST-KG'],
        [$forecastFgC, 'TEST-FORECAST-ZERO', 'LOCAL', 'PCS', '1', 'TEST-MAIN'],
    ] as [$fg, $material, $source, $unit, $use, $supplier]) {
        app(BomManagementService::class)->save([
            'part_no_fg_erp' => $fg, 'part_no_erp' => $material, 'source' => $source,
            'unit' => $unit, 'use' => $use, 'supplier_raw' => $supplier,
        ], app(BomMasterService::class)->revision());
    }
    $forecastRow = fn ($fg, $values) => [
        'TEST-FORECAST-CUSTOMER', 'Synthetic customer', 'TEST-DESTINATION',
        'Synthetic model', 'TEST-MODEL', 'TEST-PART-'.$fg, $fg, ...$values,
    ];
    $forecastHeaders = [...array_keys(ExcelHeaderMapper::SO), 'Jun-36', 'Jul-36'];
    $forecastInitial = $forecastImports->commit($forecastImports->preview(
        'SO', ['mode' => 'new', 'cycle_name' => 'Forecast changes', 'base_month' => '2036-06', 'end_month' => '2036-07'],
        $workbook($forecastHeaders, [
            $forecastRow($forecastFgA, [1000, 500]),
            $forecastRow($forecastFgB, [500, 0]),
            $forecastRow($forecastFgC, [0, 50]),
        ]),
    ));
    $forecastCycle = $forecastInitial->cycle;
    $forecastPeriodIds = $forecastCycle->periods()->orderBy('month')->pluck('id')->all();
    [$forecastJune, $forecastJuly] = $forecastPeriodIds;
    $forecastConverted = fn () => $forecastConversion->withForecastChanges(
        $forecastConversion->convert(
            $forecastConversion->items($forecastCycle, $forecastPeriodIds)->get(), $forecastCycle, $forecastPeriodIds,
        ), $forecastCycle, $forecastPeriodIds,
    );
    $forecastAccumulated = fn () => $forecastAccumulation->withForecastChanges(
        $forecastAccumulation->rows($forecastCycle, $forecastPeriodIds), $forecastCycle, $forecastPeriodIds,
    );
    $forecastFindA = fn ($rows) => $rows->first(fn ($row) => $row['bom']->part_no_fg_erp === $forecastFgA && $row['bom']->source === 'LOCAL' &&
        $row['bom']->unit === 'PCS' && $row['bom']->supplier_raw === 'TEST-MAIN');
    $forecastFindGroup = fn ($rows, $source = 'LOCAL', $unit = 'PCS') => $rows->first(fn ($row) => $row['part_no_erp'] === $forecastMaterial &&
            $row['source'] === $source && $row['unit'] === $unit);
    $check(
        $forecastInitial->fresh()->summary['forecast_before'] === ['2036-06-01' => [], '2036-07-01' => []],
        'Initial SO must record a zero baseline without inventing a historical forecast.',
    );

    $forecastUpsertData = [
        'mode' => 'upsert', 'planning_cycle_id' => $forecastCycle->id,
        'base_month' => '2036-06', 'end_month' => '2036-07',
    ];
    $forecastFirstRevision = $forecastImports->commit($forecastImports->preview(
        'SO', $forecastUpsertData, $workbook($forecastHeaders, [$forecastRow($forecastFgA, [1200, null])]),
    ));
    $forecastFirstSummary = $forecastFirstRevision->fresh()->summary;
    $check(
        $forecastFirstSummary['forecast_before']['2036-06-01'][$forecastFgA] === '1000.000000' &&
        $forecastFirstSummary['forecast_before']['2036-06-01'][$forecastFgB] === '500.000000',
        'Upsert must capture all FG quantities before replacing a subset of identities.',
    );
    $forecastA = $forecastFindA($forecastConverted());
    $check(
        $forecastA['months'][$forecastJune]['requirement'] === '2400.000000' &&
        $forecastA['previous_months'][$forecastJune] === '2000.000000',
        'Conversion comparison must use the prior same-month SO multiplied by current USE.',
    );
    $check(
        $forecastA['months'][$forecastJuly]['requirement'] === '1000.000000' &&
        $forecastA['previous_months'][$forecastJuly] === '0.000000',
        'A blank upsert month must retain its own last saved comparison.',
    );
    $forecastGroup = $forecastFindGroup($forecastAccumulated());
    $check(
        $forecastGroup['months'][$forecastJune] === '3500.000000' &&
        $forecastGroup['previous_months'][$forecastJune] === '3000.000000',
        'Accumulation comparison must include unchanged FG contributions and every supplier relation.',
    );
    $forecastLegacySummary = $forecastFirstSummary;
    unset($forecastLegacySummary['forecast_before']);
    $forecastFirstRevision->update(['summary' => $forecastLegacySummary]);
    $check(
        $forecastFindA($forecastConverted())['previous_months'][$forecastJune] === '2000.000000' &&
        $forecastFindGroup($forecastAccumulated())['previous_months'][$forecastJune] === '3000.000000',
        'Existing upsert histories must recover a reliable baseline from recorded differences.',
    );
    $forecastFirstRevision->update(['summary' => $forecastFirstSummary]);

    $forecastSecondRevision = $forecastImports->commit($forecastImports->preview(
        'SO', $forecastUpsertData, $workbook($forecastHeaders, [$forecastRow($forecastFgB, [400, null])]),
    ));
    $check(
        $forecastFirstRevision->committed_at->equalTo($forecastSecondRevision->committed_at) &&
        $forecastFindA($forecastConverted())['previous_months'][$forecastJune] === '2400.000000',
        'Same-second commits must compare against the last revision, including unchanged FG values.',
    );
    $forecastGroup = $forecastFindGroup($forecastAccumulated());
    $check(
        $forecastGroup['months'][$forecastJune] === '3400.000000' &&
        $forecastGroup['previous_months'][$forecastJune] === '3500.000000',
        'A second save must compare against the immediate prior material total, not the first imported total.',
    );

    $forecastFullRevision = $forecastImports->commit($forecastImports->preview(
        'SO', [...$forecastUpsertData, 'mode' => 'revise', 'end_month' => '2036-06'],
        $workbook([...array_keys(ExcelHeaderMapper::SO), 'Jun-36'], [
            $forecastRow($forecastFgA, [600]), $forecastRow($forecastFgC, [100]),
        ]),
    ));
    $forecastFullSummary = $forecastFullRevision->fresh()->summary;
    $forecastGroup = $forecastFindGroup($forecastAccumulated());
    $check(
        $forecastGroup['months'][$forecastJune] === '1500.000000' &&
        $forecastGroup['previous_months'][$forecastJune] === '3400.000000',
        'Full replacement must retain removed FG contributions in the previous material total.',
    );
    $forecastLegacySummary = $forecastFullSummary;
    unset($forecastLegacySummary['forecast_before']);
    $forecastFullRevision->update(['summary' => $forecastLegacySummary]);
    $check(
        $forecastFindA($forecastConverted())['previous_months'][$forecastJune] === null,
        'Incomplete legacy full-replacement histories must not display an invented percentage.',
    );
    $forecastFullRevision->update(['summary' => $forecastFullSummary]);

    $forecastOld = SalesOrderRow::where('import_batch_id', $forecastFullRevision->id)
        ->where('erp_no', $forecastFgA)->firstOrFail();
    $forecastManualData = [
        ...$forecastOld->only(array_values(ExcelHeaderMapper::SO)),
        'planning_cycle_id' => $forecastCycle->id, 'revision' => $forecastCycle->fresh()->revision,
        'sales_order_id' => $forecastOld->id,
        'quantities' => [$forecastJune => '900', $forecastJuly => '500'],
    ];
    $forecastManual = app(SalesOrderManualService::class)->save(
        $forecastManualData, app(BomMasterService::class)->revision(),
    )->batch;
    $forecastManualSummary = $forecastManual->summary;
    $check(
        $forecastManualSummary['forecast_before']['2036-06-01'][$forecastFgA] === '600.000000' &&
        $forecastManualSummary['forecast_before']['2036-07-01'][$forecastFgA] === '500.000000',
        'Manual edits must capture a separate before value for every saved month.',
    );
    $forecastA = $forecastFindA($forecastConverted());
    $check(
        $forecastA['previous_months'][$forecastJune] === '1200.000000' &&
        $forecastA['months'][$forecastJune]['requirement'] === '1800.000000' &&
        $forecastA['previous_months'][$forecastJuly] === '1000.000000',
        'Manual edits must show an increase in the changed month and no change in an unchanged month.',
    );
    $forecastGroups = $forecastAccumulated();
    $check(
        $forecastFindGroup($forecastGroups, 'IMPORT')['previous_months'][$forecastJune] === '600.000000' &&
        $forecastFindGroup($forecastGroups, 'LOCAL', 'KG')['previous_months'][$forecastJune] === '60.000000',
        'Historical material totals must not mix SOURCE or UNIT groups.',
    );
    $forecastLegacySummary = $forecastManualSummary;
    unset($forecastLegacySummary['forecast_before']);
    $forecastManual->update(['summary' => $forecastLegacySummary]);
    $check(
        $forecastFindA($forecastConverted())['previous_months'][$forecastJune] === '1200.000000',
        'Legacy manual edits must recover before quantities from the manual difference record.',
    );
    $forecastManual->update(['summary' => $forecastManualSummary]);
    $forecastImports->preview(
        'SO', $forecastUpsertData, $workbook($forecastHeaders, [$forecastRow($forecastFgA, [1500, null])]),
    );
    $check(
        $forecastFindA($forecastConverted())['previous_months'][$forecastJune] === '1200.000000',
        'Uncommitted previews must never change the displayed comparison.',
    );

    foreach ([
        ['1200', '1000', 'up', '20%'],
        ['800', '1000', 'down', '20%'],
        ['1000', '1000', 'same', '0%'],
        ['300', '0', 'new', 'Baru'],
        ['0', '0', 'same', '0%'],
        ['0', '250', 'down', '100%'],
        ['12', null, 'unavailable', 'Belum ada pembanding'],
        [null, '10', 'missing', 'Belum ada data'],
        ['1000000.000001', '1000000', 'up', '<0,01%'],
    ] as [$forecastValue, $forecastPrevious, $forecastDirection, $forecastLabel]) {
        $forecastIndicator = BomConversionService::forecastChange($forecastValue, $forecastPrevious);
        $check(
            $forecastIndicator['direction'] === $forecastDirection &&
                $forecastIndicator['label'] === $forecastLabel,
            'Forecast badge must correctly show '.$forecastDirection.' for '.($forecastPrevious ?? 'unknown').
                ' to '.($forecastValue ?? 'missing').'.',
        );
    }
} finally {
    DB::rollBack();
    Carbon::setTestNow($forecastClock);
    $app->instance('env', $forecastEnvironment);
    auth()->guard('web')->setUser($user->fresh());
}
