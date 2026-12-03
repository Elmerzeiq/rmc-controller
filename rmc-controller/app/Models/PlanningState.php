<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

class PlanningState extends DomainModel
{
    protected $table = 'planning_state';

    protected $fillable = ['revision'];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'calculation_warning_level' => 'decimal:6'];
    }

    public static function calculationWarningLevel(): string
    {
        return static::current()->calculation_warning_level ?? '0.500000';
    }
    public static function current(): self
    {
        return static::findOrFail(1);
    }

    public function periods(): Builder
    {
        return PlanningPeriod::query();
    }

    public function getNameAttribute(): string
    {
        return 'Rencana aktif';
    }
}
