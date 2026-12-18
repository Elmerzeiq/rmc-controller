<?php

namespace App\Models;

class SalesOrderQuantity extends DomainModel
{
    protected $table = 'sales_order_quantities';

    protected $fillable = ['sales_order_row_id', 'planning_period_id', 'quantity', 'superseded_at'];

    protected static function booted(): void
    {
        static::saving(function (self $quantity) {
            if ($quantity->isDirty('quantity') && $quantity->quantity !== null) {
                $quantity->quantity = \App\Services\ImportCalculationFormula::roundToInteger((string) $quantity->quantity);
            }
        });
    }
    protected function casts(): array
    {
        return ['quantity' => 'decimal:6', 'superseded_at' => 'datetime'];
    }

    public function row()
    {
        return $this->belongsTo(SalesOrderRow::class, 'sales_order_row_id');
    }

    public function period()
    {
        return $this->belongsTo(PlanningPeriod::class, 'planning_period_id');
    }
}
