<?php

namespace App\Models;

class A3WarehouseTransfer extends DomainModel
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        $guard = function (self $transfer) {
            foreach (['quantity'] as $field) {
                if ($transfer->isDirty($field) && $transfer->{$field} !== null) {
                    $transfer->{$field} = \App\Services\ImportCalculationFormula::roundToInteger((string) $transfer->{$field});
                }
            }

            $ids = array_unique(array_filter([$transfer->a3_report_line_id, $transfer->getOriginal('a3_report_line_id')]));
            foreach ($ids as $id) {
                $line = A3ReportLine::with('report')->findOrFail($id);
                $closingGuard = app(\App\Services\MaterialMonthClosingGuard::class);
                $closingGuard->assertMaterialWritable(
                    $line->report->month->format('Y-m-d'),
                    $line->material_key,
                    $closingGuard->sourceForMaterial($line->part_no_erp, $line->unit, $line->material_key),
                );
            }

            $user = auth()->user();
            if ($user?->isWarehouseUser() && (int) $transfer->from_warehouse_id !== (int) $user->warehouseScopeId()) {
                abort(403);
            }
        };
        static::saving($guard);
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

    public function fromWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'from_warehouse_id');
    }

    public function toWarehouse()
    {
        return $this->belongsTo(Warehouse::class, 'to_warehouse_id');
    }
}
