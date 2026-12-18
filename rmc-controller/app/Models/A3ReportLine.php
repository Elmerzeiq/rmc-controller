<?php

namespace App\Models;

use Illuminate\Support\Facades\Schema;

class A3ReportLine extends DomainModel
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        $guard = function (self $line) {
            foreach (['snp', 'forecast_usage', 'minimum_stock', 'maximum_stock', 'beginning_stock'] as $field) {
                if ($line->isDirty($field) && $line->{$field} !== null) {
                    $line->{$field} = \App\Services\ImportCalculationFormula::roundToInteger((string) $line->{$field});
                }
            }

            $month = A3Report::findOrFail($line->a3_report_id)->month->format('Y-m-d');
            $closingGuard = app(\App\Services\MaterialMonthClosingGuard::class);
            $closingGuard->assertMaterialWritable($month, $line->material_key,
                $closingGuard->sourceForMaterial($line->part_no_erp, $line->unit, $line->material_key));
        };
        static::saving(function (self $line) use ($guard) {
            if ($line->isDirty()) {
                $guard($line);
            }
        });
        static::deleting($guard);
        static::saved(function (self $line) {
            if (! $line->wasChanged('beginning_stock') || ! Schema::hasTable('a3_warehouse_stocks')) {
                return;
            }
            $stocks = $line->warehouseStocks()->get();
            if ($stocks->count() === 1 && $stocks->first()->beginning_stock !== $line->beginning_stock) {
                $stocks->first()->update(['beginning_stock' => $line->beginning_stock]);
            }
        });
    }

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

    public function overuseTolerancePercent(): string
    {
        $value = str_replace(',', '.', trim((string) $this->address));
        if ($value !== '' && preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', $value) &&
            bccomp($value, '100000', 2) <= 0) {
            return bcadd($value, '0', 2);
        }

        return bcadd((string) config('rmc.a3_overuse_default_percent', 0), '0', 2);
    }

    public function report()
    {
        return $this->belongsTo(A3Report::class, 'a3_report_id');
    }

    public function actualStockAt(string $date): ?string
    {
        $stocks = $this->relationLoaded('warehouseStocks')
            ? $this->warehouseStocks
            : $this->warehouseStocks()->with('line.report')->get();
        if ($stocks->isNotEmpty()) {
            $total = '0.000000';
            foreach ($stocks as $stock) {
                $value = $stock->actualStockAt($date);
                if ($value === null) {
                    return null;
                }
                $total = bcadd($total, $value, 6);
            }

            return $total;
        }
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

    public function warehouseStocks()
    {
        return $this->hasMany(A3WarehouseStock::class, 'a3_report_line_id');
    }

    public function transfers()
    {
        return $this->hasMany(A3WarehouseTransfer::class, 'a3_report_line_id');
    }
}
