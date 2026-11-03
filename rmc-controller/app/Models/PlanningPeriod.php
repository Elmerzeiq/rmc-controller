<?php

namespace App\Models;

class PlanningPeriod extends DomainModel
{
    protected $table = 'planning_periods';

    protected $fillable = ['planning_cycle_id', 'month'];

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d'];
    }

    public function localCalculationPlan()
    {
        return $this->hasOne(LocalCalculationPlan::class);
    }

    public function cycle()
    {
        return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id');
    }

    public function salesQuantities()
    {
        return $this->hasMany(SalesOrderQuantity::class);
    }
}
