<?php

namespace App\Models;

class A3WarehouseStock extends DomainModel
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        $guard = function (self $stock) {
            foreach (['beginning_stock'] as $field) {
                if ($stock->isDirty($field) && $stock->{$field} !== null) {
                    $stock->{$field} = \App\Services\ImportCalculationFormula::roundToInteger((string) $stock->{$field});
                }
            }

            $ids = array_unique(array_filter([$stock->a3_report_line_id, $stock->getOriginal('a3_report_line_id')]));
            foreach ($ids as $id) {
                $line = A3ReportLine::with('report')->findOrFail($id);
                $closingGuard = app(\App\Services\MaterialMonthClosingGuard::class);
                $closingGuard->assertMaterialWritable(
                    $line->report->month->format('Y-m-d'),
                    $line->material_key,
                    $closingGuard->sourceForMaterial($line->part_no_erp, $line->unit, $line->material_key),
                );
            }
        };
        static::saving($guard);
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['beginning_stock' => 'decimal:6'];
    }

    public function line()
    {
        return $this->belongsTo(A3ReportLine::class, 'a3_report_line_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function actualStockAt(string $date): ?string
    {
        if ($this->beginning_stock === null) {
            return null;
        }
        if (! $this->relationLoaded('line')) {
            $this->load('line.report');
        } else {
            $this->line->loadMissing('report');
        }
        $line = $this->line;
        $from = $line->report->month->format('Y-m-d');
        $through = min($date, $line->report->month->copy()->endOfMonth()->format('Y-m-d'));
        if ($through < $from) {
            return null;
        }
        $stock = $this->beginning_stock;
        $values = A3DailyValue::where('a3_report_line_id', $line->id)
            ->where('warehouse_id', $this->warehouse_id)->whereBetween('date', [$from, $through])
            ->whereIn('type', ['actual_receipt', 'actual_out'])->orderBy('date')->get();
        foreach ($values as $value) {
            $stock = $value->type === 'actual_receipt'
                ? bcadd($stock, $value->quantity, 6)
                : bcsub($stock, $value->quantity, 6);
        }
        $transfers = A3WarehouseTransfer::where('a3_report_line_id', $line->id)
            ->whereDate('date', '<=', $through)
            ->where(fn ($query) => $query->where('from_warehouse_id', $this->warehouse_id)
                ->orWhere('to_warehouse_id', $this->warehouse_id))
            ->orderBy('date')->get();
        foreach ($transfers as $transfer) {
            $stock = (int) $transfer->to_warehouse_id === (int) $this->warehouse_id
                ? bcadd($stock, $transfer->quantity, 6)
                : bcsub($stock, $transfer->quantity, 6);
        }

        return $stock;
    }
}
