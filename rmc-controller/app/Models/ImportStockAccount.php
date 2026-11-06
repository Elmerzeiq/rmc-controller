<?php

namespace App\Models;

class ImportStockAccount extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opening_date' => 'date:Y-m-d', 'opening_quantity' => 'decimal:6', 'revision' => 'integer'];
    }

    public function movements()
    {
        return $this->hasMany(ImportStockMovement::class);
    }
}
