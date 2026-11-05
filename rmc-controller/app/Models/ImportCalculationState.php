<?php

namespace App\Models;

class ImportCalculationState extends DomainModel
{
    protected $table = 'import_calculation_state';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revision' => 'integer'];
    }

    public static function current(): self
    {
        return static::findOrFail(1);
    }
}
