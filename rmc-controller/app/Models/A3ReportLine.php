<?php

namespace App\Models;

class A3ReportLine extends DomainModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'snp' => 'decimal:6',
            'forecast_usage' => 'decimal:6',
            'minimum_stock' => 'decimal:6',
            'maximum_stock' => 'decimal:6',
            'beginning_stock' => 'decimal:6',
            'plan_production' => 'integer',
        ];
    }

    public function report()
    {
        return $this->belongsTo(A3Report::class, 'a3_report_id');
    }

    public function dailyValues()
    {
        return $this->hasMany(A3DailyValue::class, 'a3_report_line_id');
    }
}
