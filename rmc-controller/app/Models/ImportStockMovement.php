<?php

namespace App\Models;

class ImportStockMovement extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['transaction_date' => 'date:Y-m-d', 'quantity' => 'decimal:6', 'cancelled_at' => 'datetime'];
    }

    public function account()
    {
        return $this->belongsTo(ImportStockAccount::class, 'import_stock_account_id');
    }
}
