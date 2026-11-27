<?php

namespace App\Models;

class ImportCalculationInput extends DomainModel
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::saving(function (self $input) {
            if ($input->isDirty()) {
                $closingGuard = app(\App\Services\MaterialMonthClosingGuard::class);
                $closingGuard->assertMaterialWritable($input->month->format('Y-m-d'), $input->material_key,
                    $closingGuard->sourceForMaterial($input->part_no_erp, $input->unit, $input->material_key));
            }
        });
        static::deleting(function (self $input) {
            $closingGuard = app(\App\Services\MaterialMonthClosingGuard::class);
            $closingGuard->assertMaterialWritable($input->month->format('Y-m-d'), $input->material_key,
                $closingGuard->sourceForMaterial($input->part_no_erp, $input->unit, $input->material_key));
        });
    }

    protected $attributes = ['revision' => 0];

    protected $table = 'import_calculation_inputs';

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d', 'opening_stock' => 'decimal:6',
            'target_level' => 'decimal:6', 'plan_quantity' => 'decimal:0', 'plan_target_level' => 'decimal:6', 'revision' => 'integer'];
    }
}
