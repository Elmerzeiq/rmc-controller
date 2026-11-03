<?php

namespace App\Models;

class LocalCalculationPlan extends DomainModel
{
    protected $attributes = ['revision' => 0];

    protected $fillable = ['planning_period_id', 'working_days', 'revision'];

    protected function casts(): array
    {
        return ['working_days' => 'integer', 'revision' => 'integer'];
    }

    public function inputs()
    {
        return $this->hasMany(LocalCalculationInput::class);
    }
}
