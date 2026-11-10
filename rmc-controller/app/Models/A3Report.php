<?php

namespace App\Models;

class A3Report extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['month' => 'date:Y-m-d', 'revision' => 'integer'];
    }

    public function lines()
    {
        return $this->hasMany(A3ReportLine::class);
    }
}
