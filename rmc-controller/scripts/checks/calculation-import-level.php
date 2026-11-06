<?php

use Illuminate\Support\Facades\DB;

// Central level input uses the existing private SQLite fixtures and preserves stock.
$ciLevelFormResponse = $http('GET', '/calculation-import/input-level', ['period' => $ciJan->id, 'q' => '000-CI-MAT']);
$ciLevelForm = $ciXpath($ciLevelFormResponse);
$check($ciLevelFormResponse->getStatusCode() === 200 &&
    $ciLevelForm->query('//form[@data-import-level-form]//select[@name="period"]')->length === 1 &&
    $ciLevelForm->query('//form[@data-import-level-form]//select[@name="material_key"]')->length === 1 &&
    $ciLevelForm->query('//form[@data-import-level-form]//input[@name="target_level" and @required]')->length === 1 &&
    $ciLevelForm->query('//form[@data-import-level-form]//input[@name="opening_stock"]')->length === 0,
    'The central form offers exactly month, ERP material and target level without stock input.');
$check($ciLevelForm->query('//select[@name="period"]/option[@selected and @value="'.$ciJan->id.'"]')->length === 1 &&
    $ciLevelForm->query('//select[@name="material_key"]/option[@value="'.$ciKey.'"]')->length === 1 &&
    $ciLevelForm->query('//select[@name="material_key"]/option[@value="'.$kgCiKey.'"]')->length === 1 &&
    str_contains($ciLevelForm->evaluate('string(//select[@name="material_key"]/option[@value="'.$kgCiKey.'"])'), 'KG') &&
    $ciLevelForm->query('//select[@name="material_key"]/option[@value="'.$ci->key('CI-UNUSED', 'PCS').'"]')->length === 1,
    'The form preselects the month and offers all IMPORT material/unit choices independently of report search.');
$check($ci->materialOptions()->where('part_no_erp', '000-CI-MAT')->count() === 2,
    'ERP material options stay deduplicated by ERP and unit despite multiple suppliers.');

DB::beginTransaction();
try {
    $response = $http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'target_level' => '2']));
    $check($response->getStatusCode() === 302 &&
        str_contains($response->headers->get('Location', ''), 'period='.$ciJan->id) &&
        $ciRow($ciJan)['target_level'] === '2.000000' && $ciRow($ciJan)['plan'] === '25' &&
        $ciRow($ciJan)['opening_stock'] === '215.000000' &&
        $ciRow($ciJan)['input']->opening_stock === '777.000000',
        'Saving the selected ERP and month updates the target and plan without changing automatic or saved opening stock.');
    $http('POST', '/calculation-import', $ciPayload(['period' => $ciJan->id, 'material_key' => $kgCiKey, 'target_level' => '3']));
    $check($ciRow($ciJan, $kgCiKey)['target_level'] === '3.000000' &&
        $ciRow($ciJan)['target_level'] === '2.000000',
        'Central input updates the selected UNIT without changing the same ERP in another UNIT.');
} finally {
    DB::rollBack();
}
