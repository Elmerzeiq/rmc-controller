<?php

namespace App\Models;

class ImportCalculationOpening extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['opening_stock' => 'decimal:6'];
    }

    public function period()
    {
        return $this->belongsTo(PlanningPeriod::class, 'planning_period_id');
    }
}
