<?php

namespace App\Models;

class LocalCalculationInput extends DomainModel
{
    public const QUANTITIES = ['po_before', 'stock_wh1', 'stock_wh2', 'po_quantity', 'additional_po'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return array_fill_keys(self::QUANTITIES, 'decimal:6');
    }
}
