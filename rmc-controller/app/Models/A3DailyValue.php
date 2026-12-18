<?php

namespace App\Models;

class A3DailyValue extends DomainModel
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        $guard = function (self $value) {
            foreach (['quantity'] as $field) {
                if ($value->isDirty($field) && $value->{$field} !== null) {
                    $value->{$field} = \App\Services\ImportCalculationFormula::roundToInteger((string) $value->{$field});
                }
            }

            $ids = array_unique(array_filter([$value->a3_report_line_id, $value->getOriginal('a3_report_line_id')]));
            foreach ($ids as $id) {
                $line = A3ReportLine::with('report')->findOrFail($id);
                $closingGuard = app(\App\Services\MaterialMonthClosingGuard::class);
                $closingGuard->assertMaterialWritable(
                    $line->report->month->format('Y-m-d'), $line->material_key,
                    $closingGuard->sourceForMaterial($line->part_no_erp, $line->unit, $line->material_key),
                );
            }
        };
        static::saving(function (self $value) use ($guard) {
            if ($value->isDirty()) {
                if (! $value->warehouse_id) {
                    $value->warehouse_id = auth()->user()?->warehouseScopeId()
                        ?? Warehouse::where('code', 'UTAMA')->value('id');
                }
                $guard($value);
            }
        });
        static::deleting($guard);
    }

    protected function casts(): array
    {
        return ['date' => 'date:Y-m-d', 'quantity' => 'decimal:6'];
    }

    public function line()
    {
        return $this->belongsTo(A3ReportLine::class, 'a3_report_line_id');
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }
}
