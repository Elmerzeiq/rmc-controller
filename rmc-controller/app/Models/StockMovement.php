<?php

namespace App\Models;

class StockMovement extends DomainModel
{
    public const TYPES = [
        'IN' => 'Stok masuk',
        'OUT' => 'Stok keluar',
        'ADJUST_IN' => 'Penyesuaian tambah',
        'ADJUST_OUT' => 'Penyesuaian kurang',
    ];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['stock_account_id' => 'integer', 'transaction_date' => 'date:Y-m-d', 'quantity' => 'decimal:6'];
    }

    public function account()
    {
        return $this->belongsTo(StockAccount::class, 'stock_account_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
