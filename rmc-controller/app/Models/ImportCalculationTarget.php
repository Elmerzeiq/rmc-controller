<?php

namespace App\Models;

class ImportCalculationTarget extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['target_level' => 'decimal:6'];
    }
}
