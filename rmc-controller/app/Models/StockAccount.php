<?php

namespace App\Models;

class StockAccount extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opening_date' => 'date:Y-m-d', 'opening_stock' => 'decimal:6', 'revision' => 'integer'];
    }

    public function movements()
    {
        return $this->hasMany(StockMovement::class);
    }
}
