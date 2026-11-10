<?php

namespace App\Models;

class A3DailyValue extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'quantity' => 'decimal:6'];
    }

    public function line()
    {
        return $this->belongsTo(A3ReportLine::class, 'a3_report_line_id');
    }
}
