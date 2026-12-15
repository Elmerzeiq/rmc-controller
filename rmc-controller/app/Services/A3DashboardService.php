<?php

namespace App\Services;

use App\Models\A3Holiday;
use App\Models\A3ReportLine;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

class A3DashboardService
{
    public function __construct(private A3ReportService $reports) {}

    public function rows(Collection $materials, ?int $warehouseId = null): Collection
    {
        $today = CarbonImmutable::today();
        $lines = A3ReportLine::with(['report', 'warehouseStocks.warehouse', 'dailyValues', 'transfers'])
            ->whereIn('material_key', $materials->pluck('line.material_key'))
            ->whereHas('report', fn ($q) => $q->whereDate('month', $today->startOfMonth()->format('Y-m-d')))
            ->get()->groupBy('material_key');
        $warehouseIds = Warehouse::where('is_active', true)->pluck('id');
        $holidays = A3Holiday::pluck('date')->map(fn ($date) => CarbonImmutable::parse($date)->format('Y-m-d'))->all();

        $workingDays = 0;
        for ($date = $today->startOfMonth(); $date <= $today->endOfMonth(); $date = $date->addDay()) {
            if (! $date->isWeekend() && ! in_array($date->format('Y-m-d'), $holidays, true)) {
                $workingDays++;
            }
        }

        return $materials->map(function ($material) use ($today, $lines, $warehouseIds, $workingDays, $warehouseId) {
            $monthly = ($lines->get($material['line']->material_key) ?? collect())
                ->keyBy(fn ($line) => $line->report->month->format('Y-m'));
            $current = $monthly->get($today->format('Y-m'));
            $stocks = [];
            if ($current) {
                // Global totals include every active warehouse and inactive warehouses with stock.
                $stockWarehouseIds = $warehouseId === null
                    ? $warehouseIds->merge($current->warehouseStocks->pluck('warehouse_id'))->unique()
                    : collect([$warehouseId]);
                foreach ($stockWarehouseIds as $id) {
                    $stock = $current->warehouseStocks->firstWhere('warehouse_id', $id);
                    $stocks[$id] = $stock?->actualStockAt($today->format('Y-m-d'));
                }
            }
            $result = $this->dayLife($stocks, $current?->minimum_stock, $current?->forecast_usage, $workingDays);
            $details = $current?->warehouseStocks
                ->filter(fn ($stock) => $warehouseId === null || (int) $stock->warehouse_id === $warehouseId)
                ->map(fn ($stock) => ['name' => $stock->warehouse?->name ?? 'Gudang',
                    'stock' => $stocks[$stock->warehouse_id] ?? null]) ?? collect();

            $dayLifeDisplay = $result['day_life'] !== null
                 ? (string) (int) round((float) $result['day_life'], 0).' hari kerja'
    : null;
            

            


            return $result + ['day_life_display' => $dayLifeDisplay,
                'line' => $material['line'], 'warehouses' => $details,
                'as_of' => $today->format('Y-m-d')];
        });
    }

    /** Coverage at the current month's average usage, extending beyond month end. */
    public function dayLife(array $stocks, ?string $minimum, ?string $forecast, int $workingDays): array
    {
        $result = $this->project($stocks, $minimum, []);
        $result['limitation'] = null;
        if ($result['on_hand'] === null || $result['day_life'] === 0) {
            return $result;
        }
        if ($forecast === null) {
            $result['limitation'] = 'Plan Use bulan berjalan belum tersedia';
        } elseif (bccomp($forecast, '0', 6) <= 0) {
            $result['limitation'] = 'Tidak ada pemakaian bulan berjalan';
        } elseif ($workingDays <= 0) {
            $result['limitation'] = 'Hari kerja bulan berjalan belum tersedia';
        } else {
            // Multiply before dividing to avoid rounding the daily average first.
            $result['day_life'] = bcdiv(bcmul($result['on_hand'], (string) $workingDays, 6), $forecast, 6);
        }

        return $result;
    }
    /** Pure projection: actual stock is supplied per warehouse; only future Plan Use reduces stock; receipts and MIN do not affect Day Life. */
    public function project(array $stocks, ?string $minimum, array $daily): array
    {
        $result = ['on_hand' => null, 'minimum' => $minimum, 'day_life' => null,
            'reached_on' => null, 'status' => 'Data stok awal gudang belum lengkap',
            'projection' => [], 'limitation' => null];
        if ($stocks === [] || in_array(null, $stocks, true)) {
            return $result;
        }
        $stock = array_reduce($stocks, fn ($sum, $value) => bcadd($sum, $value, 6), '0.000000');
        $result['on_hand'] = $stock;
        if ($minimum === null) {
            $result['status'] = 'MIN belum diatur';
        } elseif (bccomp($stock, $minimum, 6) <= 0) {
            $result['status'] = 'Sudah mencapai MIN';
        } else {
            $result['status'] = 'Di atas MIN';
        }
        if (bccomp($stock, '0', 6) <= 0) {
            $result['day_life'] = 0;

            return $result;
        }
        $days = 0;
        $hasUse = false;
        foreach ($daily as $day) {
            $days += $day['working'] ? 1 : 0;
            if ($day['plan'] === null) {
                $result['limitation'] = 'Plan Use belum tersedia untuk '.$day['date'];
                break;
            }
            $hasUse = $hasUse || bccomp($day['plan'], '0', 6) > 0;
            $stock = bcsub($stock, $day['plan'], 6);
            $result['projection'][] = $day + ['stock' => $stock];
            if (bccomp($stock, '0', 6) <= 0) {
                $result['day_life'] = $days;
                $result['reached_on'] = $day['date'];
                break;
            }
        }
        if ($result['day_life'] === null && $result['limitation'] === null) {
            $result['limitation'] = $hasUse
                ? 'Stok belum habis dalam periode Plan Use yang tersedia'
                : 'Tidak ada proyeksi pemakaian; Day Life belum dapat ditentukan';
        }

        return $result;
    }
}