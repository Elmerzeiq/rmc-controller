<?php

namespace App\Models;

class ImportCalculationInput extends DomainModel
{
    protected $guarded = ['id'];

    protected $attributes = ['revision' => 0];

    protected $table = 'import_calculation_inputs';

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d', 'opening_stock' => 'decimal:6',
            'target_level' => 'decimal:6', 'revision' => 'integer'];
    }
}
