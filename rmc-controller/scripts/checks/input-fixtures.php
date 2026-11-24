<?php

// Valid base inputs for regression fixtures. Explicit null/blank overrides are preserved.
function completeBomFixture(array $values): array
{
    return array_replace([
        'div' => 'FIXTURE DIV', 'customer' => 'FIXTURE CUSTOMER',
        'model_name' => 'Model', 'model_code' => 'MODEL', 'part_no_fg' => 'PART',
        'part_no_fg_erp' => 'FIXTURE-FG', 'source' => 'LOCAL', 'supplier_raw' => 'FIXTURE-SUP',
        'status' => 'MASS', 'category' => 'FIXTURE CATEGORY', 'part_no_erp' => 'FIXTURE-MAT',
        'part_name' => 'Fixture material', 'specification' => 'Fixture specification',
        'ukuran_material' => 1, 'price' => 0, 'part_no_old' => 'FIXTURE-OLD',
        'snp' => 1, 'use' => 1, 'rasio_ng' => 1, 'unit' => 'PCS',
    ], $values);
}

function completeSoFixture(array $values): array
{
    return array_replace([
        'customer_code' => '001', 'customer_name' => 'Customer', 'destination' => 'A',
        'model_name' => 'Model', 'model_code' => 'MODEL', 'part_no' => 'PART',
    ], $values);
}
