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

    public function actualStockAt(string $date): ?string
    {
        if ($this->beginning_stock === null) {
            return null;
        }
        $from = $this->report->month->format('Y-m-d');
        $through = min($date, $this->report->month->copy()->endOfMonth()->format('Y-m-d'));
        if ($through < $from) {
            return null;
        }
        $values = $this->relationLoaded('dailyValues')
            ? $this->dailyValues
            : $this->dailyValues()->whereBetween('date', [$from, $through])
                ->whereIn('type', ['actual_receipt', 'actual_out'])->get();
        $stock = $this->beginning_stock;
        foreach ($values as $value) {
            $day = $value->date->format('Y-m-d');
            if ($day < $from || $day > $through) {
                continue;
            }
            if ($value->type === 'actual_receipt') {
                $stock = bcadd($stock, $value->quantity, 6);
            } elseif ($value->type === 'actual_out') {
                $stock = bcsub($stock, $value->quantity, 6);
            }
        }

        return $stock;
    }

    public function dailyValues()
    {
        return $this->hasMany(A3DailyValue::class, 'a3_report_line_id');
    }
}
