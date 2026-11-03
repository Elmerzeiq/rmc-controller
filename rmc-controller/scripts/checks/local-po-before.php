<?php

use App\Models\LocalCalculationPlan;
use App\Models\PlanningCycle;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

// Runs inside the synthetic Calculation Local fixture; rollback keeps the parent checks unchanged.
DB::beginTransaction();
try {
    $beforeFind = fn ($period, $unit = 'PCS') => $local->rows($localCycle->fresh(), $period, $localMaterial)
        ->firstWhere('material_key', $local->key($localMaterial, $unit));
    $beforeRevision = fn ($period) => LocalCalculationPlan::where('planning_period_id', $period->id)->value('revision') ?? 0;
    $beforeSave = function ($period, array $changes) use ($local, $localCycle, $localPayload, $beforeRevision) {
        return $local->save([
            ...$localPayload, 'period' => $period->id, 'revision' => $beforeRevision($period),
            'cycle_revision' => $localCycle->fresh()->revision, ...$changes,
        ]);
    };
    $beforeDecember = $beforeFind($localDecember);
    $beforeJanuary = $beforeFind($localJanuary);
    $check(! $beforeDecember['po_before_auto'] && $beforeDecember['po_before'] === '28.000000', 'The first month must retain its manual opening PO BEFORE.');
    $check($beforeJanuary['po_before_auto'] && $beforeJanuary['po_before'] === '16.000000' && $beforeJanuary['percentage'] === '-87.500000', 'January must use December main PO plus ADD and calculate its percentage before any January input exists.');

    $beforeJanuaryEdit = route('calculation-local.edit', ['key' => $localKey, 'cycle' => $localCycle->id, 'period' => $localJanuary->id]);
    $beforeForm = $localHttp('GET', $beforeJanuaryEdit);
    $beforeDom = new DOMDocument;
    @$beforeDom->loadHTML($beforeForm->getContent());
    $beforeXpath = new DOMXPath($beforeDom);
    $check($beforeForm->getStatusCode() === 200 && $beforeXpath->query('//input[@id="po_before" and @readonly and not(@name) and @value="16.000000"]')->length === 1, 'Automatic PO BEFORE must be readonly and omitted from submitted manual fields.');
    $beforeManualForm = $localHttp('GET', $localEdit);
    $beforeDom = new DOMDocument;
    @$beforeDom->loadHTML($beforeManualForm->getContent());
    $beforeXpath = new DOMXPath($beforeDom);
    $check($beforeXpath->query('//input[@name="po_before" and not(@readonly)]')->length === 1, 'A missing previous month must allow entering the opening PO BEFORE.');

    $beforeSave($localJanuary, ['po_before' => '99', 'po_quantity' => '6', 'additional_po' => '1']);
    $beforeJanuary = $beforeFind($localJanuary);
    $check($beforeJanuary['po_before'] === '16.000000' && $beforeJanuary['input']->po_before === null, 'A crafted manual value must not override or be stored as automatic PO BEFORE.');
    $check($beforeFind($localFebruary)['po_before'] === '7.000000', 'The next month must use its immediate predecessor instead of the original opening PO.');
    $beforeSave($localDecember, ['po_quantity' => '14', 'additional_po' => '4']);
    $beforeJanuary = $beforeFind($localJanuary);
    $check($beforeJanuary['po_before'] === '18.000000' && $beforeJanuary['percentage'] === '-88.888888', 'Changing previous-month PO must refresh both PO BEFORE and its dependent percentage.');

    $beforeExport = $localHttp('GET', $localUrl, [
        'cycle' => $localCycle->id, 'period' => $localJanuary->id, 'q' => $localMaterial, 'export' => 1,
    ]);
    ob_start();
    $beforeExport->sendContent();
    $beforeBytes = ob_get_clean();
    $beforeExportPath = $temp.'/local-po-before.xlsx';
    file_put_contents($beforeExportPath, $beforeBytes);
    $beforeBook = IOFactory::load($beforeExportPath);
    $beforeSheet = $beforeBook->getActiveSheet();
    $beforeExcelRow = null;
    for ($beforeIndex = 2; $beforeIndex <= $beforeSheet->getHighestRow(); $beforeIndex++) {
        if ($beforeSheet->getCell('H'.$beforeIndex)->getValue() === 'PCS') {
            $beforeExcelRow = $beforeIndex;
        }
    }
    $check($beforeExport->getStatusCode() === 200 && $beforeExcelRow !== null &&
        (float) $beforeSheet->getCell('J'.$beforeExcelRow)->getValue() === 18.0 &&
        (float) $beforeSheet->getCell('L'.$beforeExcelRow)->getValue() === -88.888888,
        'Excel must export automatic PO BEFORE and its recomputed percentage as numeric cells.',
    );
    $beforeBook->disconnectWorksheets();

    $beforeJanuary['input']->update(['po_before' => '99']);
    $beforeSave($localJanuary, ['po_before' => '123']);
    $beforeJanuary = $beforeFind($localJanuary);
    $check($beforeJanuary['po_before'] === '18.000000' && $beforeJanuary['input']->po_before === '99.000000', 'Existing manual opening values must remain stored but must not override a complete previous-month total.');
    $beforeHttpSaved = $localHttp('POST', $localStore, [
        ...$localPayload, 'period' => $localJanuary->id, 'revision' => $beforeRevision($localJanuary),
        'cycle_revision' => $localCycle->fresh()->revision, 'po_before' => '123',
    ]);
    $check($beforeHttpSaved->getStatusCode() === 302 && $beforeFind($localJanuary)['input']->po_before === '99.000000', 'HTTP submissions must also preserve automatic PO BEFORE against a supplied manual override.');

    $beforeSave($localDecember, ['po_quantity' => '0', 'additional_po' => '0']);
    $beforeJanuary = $beforeFind($localJanuary);
    $check($beforeJanuary['po_before_auto'] && $beforeJanuary['po_before'] === '0.000000' && $beforeJanuary['percentage'] === null, 'A complete zero previous-month PO must be automatic rather than falling back to the manual opening value.');
    $beforeSave($localDecember, ['po_quantity' => '0', 'additional_po' => null]);
    $beforeJanuary = $beforeFind($localJanuary);
    $check(! $beforeJanuary['po_before_auto'] && $beforeJanuary['po_before'] === '99.000000', 'An incomplete previous-month total must use the saved manual opening value without assuming missing ADD is zero.');

    $beforeClear = $localHttp('POST', $localStore, [
        ...$localPayload, 'period' => $localJanuary->id, 'revision' => $beforeRevision($localJanuary),
        'cycle_revision' => $localCycle->fresh()->revision, 'po_before' => '',
    ]);
    $check($beforeClear->getStatusCode() === 302 && $beforeFind($localJanuary)['po_before'] === null, 'Clearing an opening PO BEFORE must leave it unknown when previous-month data is incomplete.');
    $check(! $beforeFind($localJanuary, 'KG')['po_before_auto'] && $beforeFind($localJanuary, 'KG')['po_before'] === null &&
        ! $beforeFind($localJanuary, null)['po_before_auto'], 'Previous PO must not cross between PCS, KG and an unspecified unit.');

    $beforeForeignCycle = PlanningCycle::create([
        'name' => 'Synthetic foreign previous PO', 'base_month' => '2037-12-01', 'end_month' => '2037-12-01',
        'is_active' => true, 'created_by' => $user->id,
    ]);
    $beforeForeignPeriod = $beforeForeignCycle->periods()->create(['month' => '2037-12-01']);
    $beforeForeignPlan = LocalCalculationPlan::create(['planning_period_id' => $beforeForeignPeriod->id]);
    $beforeForeignPlan->inputs()->create([
        'material_key' => $localKey, 'part_no_erp' => $localMaterial, 'unit' => 'PCS',
        'po_quantity' => '40', 'additional_po' => '10',
    ]);
    $check($beforeFind($localJanuary)['po_before'] === null, 'Another planning cycle must not supply an otherwise missing previous-month PO.');
    $beforeSave($localDecember, ['po_quantity' => '10', 'additional_po' => '2']);
    $check($beforeFind($localJanuary)['po_before_auto'] && $beforeFind($localJanuary)['po_before'] === '12.000000', 'Completing previous-month PO must automatically replace the opening fallback without editing the following month.');
    $beforeSave($localJanuary, ['additional_po' => null]);
    $check(! $beforeFind($localFebruary)['po_before_auto'] && $beforeFind($localFebruary)['po_before'] === null, 'An incomplete immediate previous month must not be skipped in favor of an earlier complete month.');
} finally {
    DB::rollBack();
}
