<?php

namespace App\Models;

class MaterialMonthClosingLine extends DomainModel
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['actual_stock' => 'decimal:6', 'variance' => 'decimal:6',
            'material_snapshot' => 'array', 'calculation_snapshot' => 'array'];
    }

    public function closing()
    {
        return $this->belongsTo(MaterialMonthClosing::class, 'material_month_closing_id');
    }
}
