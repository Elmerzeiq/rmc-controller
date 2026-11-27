<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

class MaterialMonthClosing extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d', 'closed_at' => 'datetime', 'reopened_at' => 'datetime'];
    }

    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereNull('reopened_at');
    }

    public function lines()
    {
        return $this->hasMany(MaterialMonthClosingLine::class);
    }

    public function closedBy()
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    public function reopenedBy()
    {
        return $this->belongsTo(User::class, 'reopened_by');
    }
}
