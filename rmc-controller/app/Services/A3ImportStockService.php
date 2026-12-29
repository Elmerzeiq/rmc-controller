<?php

namespace App\Services;

use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\A3WarehouseStock;
use Illuminate\Validation\ValidationException;

/** Loaded snapshots replace per-day/per-row stock queries during import commits. */
class A3ImportStockService
{
    public function total(A3ReportLine $line, string $date): ?string
    {
        if ($line->warehouseStocks->isEmpty()) {
            return $line->actualStockAt($date);
        }
        $total = '0.000000';
        foreach ($line->warehouseStocks as $stock) {
            $value = $this->balance($line, (int) $stock->warehouse_id, $date);
            if ($value === null) {
                return null;
            }
            $total = bcadd($total, $value, 6);
        }

        return $total;
    }

    public function balance(A3ReportLine $line, int $warehouseId, string $date, bool $validate = false): ?string
    {
        if ($date < $line->report->month->format('Y-m-d')) {
            return null;
        }
        $date = min($date, $line->report->month->copy()->endOfMonth()->format('Y-m-d'));
        $stock = $line->warehouseStocks->firstWhere('warehouse_id', $warehouseId)?->beginning_stock;
        if ($stock === null) {
            return null;
        }
        if ($validate && bccomp($stock, '0', 6) < 0) {
            throw ValidationException::withMessages(['quantity' => 'Perubahan membuat stok awal gudang negatif.']);
        }
        $days = [];
        foreach ($line->dailyValues as $value) {
            if ((int) $value->warehouse_id !== $warehouseId || $value->date->format('Y-m-d') > $date ||
                ! in_array($value->type, ['actual_receipt', 'actual_out'], true)) {
                continue;
            }
            $day = $value->date->format('Y-m-d');
            $days[$day] = bcadd($days[$day] ?? '0', $value->type === 'actual_out' ? '-'.$value->quantity : $value->quantity, 6);
        }
        foreach ($line->transfers as $transfer) {
            if ($transfer->date->format('Y-m-d') > $date) {
                continue;
            }
            $sign = (int) $transfer->from_warehouse_id === $warehouseId ? '-' : ((int) $transfer->to_warehouse_id === $warehouseId ? '' : null);
            if ($sign !== null) {
                $day = $transfer->date->format('Y-m-d');
                $days[$day] = bcadd($days[$day] ?? '0', $sign.$transfer->quantity, 6);
            }
        }
        ksort($days);
        foreach ($days as $day => $delta) {
            $stock = bcadd($stock, $delta, 6);
            if ($validate && bccomp($stock, '0', 6) < 0) {
                throw ValidationException::withMessages(['quantity' => 'Perubahan membuat stok gudang negatif pada '.$day.'.']);
            }
        }

        return $stock;
    }

    public function refresh(array $keys, string $month, array $warehouses, array $requiredWarehouses = [], bool $recalculateCurrent = false): void
    {
        $writer = new ImportBulkWriter;
        $changedReports = [];
        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            $history = A3ReportLine::whereIn('material_key', $chunk)
                ->whereHas('report', fn ($q) => $q->where('month', '>=', $month))
                ->with(['report', 'warehouseStocks', 'dailyValues', 'transfers'])->get()
                ->sortBy(fn ($line) => $line->report->month->format('Y-m-d'))->groupBy('material_key');
            foreach ($history as $lines) {
                $carry = [];
                foreach ($lines as $line) {
                    $current = $line->report->month->format('Y-m-d') === $month;
                    $stockChanged = $current && $recalculateCurrent;
                    foreach ($warehouses as $warehouseId) {
                        $stock = $line->warehouseStocks->firstWhere('warehouse_id', $warehouseId);
                        $before = $stock?->attributesToArray();
                        if (! $stock) {
                            if ($current && in_array($warehouseId, $requiredWarehouses, true)) {
                                throw ValidationException::withMessages(['warehouse_id' => 'Buka A3 untuk gudang ini terlebih dahulu.']);
                            }
                            $stock = new A3WarehouseStock(['a3_report_line_id' => $line->id, 'warehouse_id' => $warehouseId,
                                'beginning_stock' => $current ? null : ($carry[$warehouseId] ?? null)]);
                            $line->warehouseStocks->push($stock);
                        } elseif (! $current) {
                            $stock->beginning_stock = $carry[$warehouseId] ?? null;
                        }
                        $changed = ! $stock->exists || $stock->isDirty('beginning_stock');
                        if ($stock->beginning_stock === null && (in_array($warehouseId, $requiredWarehouses, true) || ($changed && $before !== null))) {
                            throw ValidationException::withMessages(['beginning_stock' => 'Isi Beginning Stock gudang terlebih dahulu.']);
                        }
                        $carry[$warehouseId] = $this->balance($line, $warehouseId, $line->report->month->copy()->endOfMonth()->format('Y-m-d'), true);
                        if ($changed) {
                            $stockChanged = true;
                            $writer->save($stock, $current ? 'a3.warehouse.beginning_stock' : 'a3.warehouse.beginning_stock.rollover', $before);
                            if (! $current) {
                                $changedReports[$line->a3_report_id] = true;
                            }
                        }
                    }
                    if (! $stockChanged) {
                        continue;
                    }
                    $beforeLine = $line->attributesToArray();
                    $values = $line->warehouseStocks->pluck('beginning_stock');
                    $line->beginning_stock = $values->contains(null) ? null : $values->reduce(fn ($sum, $v) => bcadd($sum, $v, 6), '0.000000');
                    if ($line->isDirty('beginning_stock')) {
                        $writer->save($line, 'a3.material.settings', $beforeLine);
                    }
                }
            }
            $writer->flush();
        }
        foreach (array_chunk(array_keys($changedReports), 500) as $ids) {
            A3Report::whereIn('id', $ids)->increment('revision');
        }
    }
}
