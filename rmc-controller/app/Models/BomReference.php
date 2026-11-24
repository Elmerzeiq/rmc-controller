<?php

namespace App\Models;

abstract class BomReference extends DomainModel
{
    protected $fillable = ['name'];

    public static function definitions(): array
    {
        return [
            'div' => Division::class,
            'customer' => Customer::class,
            'supplier_raw' => Supplier::class,
            'status' => BomStatus::class,
        ];
    }
}
