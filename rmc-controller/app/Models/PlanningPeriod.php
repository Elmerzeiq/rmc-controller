<?php

namespace App\Models;

class PlanningPeriod extends DomainModel
{
    protected $table = 'planning_periods';

    protected $fillable = ['month'];

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d'];
    }

    public function localCalculationPlan()
    {
        return $this->hasOne(LocalCalculationPlan::class);
    }

    public function salesQuantities()
    {
        return $this->hasMany(SalesOrderQuantity::class);
    }
}
