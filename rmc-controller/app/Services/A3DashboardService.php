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

    public function rows(Collection $materials, ?int $detailWarehouseId = null): Collection
    {
        $today = CarbonImmutable::today();
        $lines = A3ReportLine::with(['report', 'warehouseStocks.warehouse', 'dailyValues', 'transfers'])
            ->whereIn('material_key', $materials->pluck('line.material_key'))
            ->whereHas('report', fn ($q) => $q->where('month', '>=', $today->startOfMonth()->format('Y-m-d')))
            ->get()->groupBy('material_key');
        $warehouseIds = Warehouse::where('is_active', true)->pluck('id');
        $holidays = A3Holiday::pluck('date')->map(fn ($date) => CarbonImmutable::parse($date)->format('Y-m-d'))->all();

        return $materials->map(function ($material) use ($today, $lines, $warehouseIds, $holidays, $detailWarehouseId) {
            $monthly = ($lines->get($material['line']->material_key) ?? collect())
                ->keyBy(fn ($line) => $line->report->month->format('Y-m'));
            $current = $monthly->get($today->format('Y-m'));
            $stocks = [];
            if ($current) {
                // Include inactive warehouses with existing stock, as well as every active warehouse.
                foreach ($warehouseIds->merge($current->warehouseStocks->pluck('warehouse_id'))->unique() as $id) {
                    $stock = $current->warehouseStocks->firstWhere('warehouse_id', $id);
                    $stocks[$id] = $stock?->actualStockAt($today->format('Y-m-d'));
                }
            }
            $daily = [];
            $end = $monthly->keys()->sort()->last();
            if ($end) {
                $end = CarbonImmutable::parse($end.'-01')->endOfMonth();
                for ($date = $today->addDay(); $date <= $end; $date = $date->addDay()) {
                    $key = $date->format('Y-m-d');
                    $line = $monthly->get($date->format('Y-m'));
                    $working = ! $date->isWeekend() && ! in_array($key, $holidays, true);
                    $daily[] = [
                        'date' => $key, 'working' => $working,
                        'plan' => $line === null || $line->forecast_usage === null ? null
                            : ($working ? $this->reports->planUseForDate($line->forecast_usage, $key) : '0'),
                    ];
                }
            }
            $result = $this->project($stocks, $current?->minimum_stock, $daily);
            $details = $current?->warehouseStocks
                ->filter(fn ($stock) => $detailWarehouseId === null || (int) $stock->warehouse_id === $detailWarehouseId)
                ->map(fn ($stock) => ['name' => $stock->warehouse?->name ?? 'Gudang',
                    'stock' => $stocks[$stock->warehouse_id] ?? null]) ?? collect();

            $monthEnd = $today->endOfMonth()->format('Y-m-d');
            $sufficientThisMonth = $current?->forecast_usage !== null &&
                bccomp($current->forecast_usage, '0', 6) > 0 &&
                $result['on_hand'] !== null && bccomp($result['on_hand'], '0', 6) > 0 &&
                ($today->format('Y-m-d') === $monthEnd || collect($result['projection'])->contains(
                    fn ($day) => $day['date'] === $monthEnd && bccomp($day['stock'], '0', 6) > 0,
                ));
            $dayLifeDisplay = $result['day_life'] !== null ? $result['day_life'].' hari'
                : ($sufficientThisMonth ? 'Cukup untuk bulan ini' : null);

            return $result + ['day_life_display' => $dayLifeDisplay,
                'line' => $material['line'], 'warehouses' => $details,
                'as_of' => $today->format('Y-m-d')];
        });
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