<?php

namespace App\Http\Controllers;

use App\Models\PlanningCycle;
use App\Services\ExcelHeaderMapper;
use App\Services\ReportExportService;
use App\Services\SalesOrderDataService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class SalesOrderController extends Controller
{
    public function index(Request $request, SalesOrderDataService $orders, ReportExportService $exports)
    {
        $data = $request->validate([
            'cycle' => 'nullable|integer|exists:planning_cycles,id',
            'period' => 'nullable|integer|exists:planning_periods,id',
            'q' => 'nullable|string|max:255',
            'export' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);
        $cycles = PlanningCycle::orderByDesc('id')->get();
        $cycle = $request->filled('cycle')
            ? $cycles->firstWhere('id', $request->integer('cycle'))
            : $cycles->firstWhere('is_active', true) ?? $cycles->first();
        $periods = $cycle ? $cycle->periods()->orderBy('month')->get() : collect();
        if ($request->filled('period')) {
            abort_unless(
                $periods->contains('id', $request->integer('period')),
                422,
                'Bulan forecast bukan anggota siklus terpilih.',
            );
        }
        $selectedPeriods = $request->filled('period') ? $periods->where('id', $request->integer('period')) : $periods;
        $periodIds = $selectedPeriods->pluck('id')->all();
        $soFields = ExcelHeaderMapper::SO;
        $query = $cycle ? $orders->items($cycle, $periodIds, $data['q'] ?? null) : null;
        if ($request->boolean('export')) {
            abort_unless($query, 422, 'Pilih planning cycle terlebih dahulu.');
            $headers = [
                ...array_keys($soFields),
                ...$selectedPeriods->map(fn ($period) => $period->month->format('M-y'))->all(),
            ];
            $values = (function () use ($orders, $query, $cycle, $periodIds, $soFields, $selectedPeriods) {
                foreach ($orders->all($query, $cycle, $periodIds) as $row) {
                    $values = [];
                    foreach ($soFields as $field) {
                        $values[] = $row['order']->$field;
                    }
                    foreach ($selectedPeriods as $period) {
                        $values[] = $row['months'][$period->id];
                    }
                    yield $values;
                }
            })();

            return $exports->download('data-so-cycle-'.$cycle->id, $headers, $values,
                count($headers) > 7 ? range(7, count($headers) - 1) : [],
            );
        }
        $summary = [
            'customers' => $query ? (clone $query)->distinct()->count('so.customer_code') : 0,
            'fgs' => $query ? (clone $query)->distinct()->count('so.erp_no') : 0,
        ];
        $rows = $query ? $query->paginate(20)->withQueryString() : new LengthAwarePaginator([], 0, 20);
        if ($query) {
            $rows->setCollection($orders->present($rows->getCollection(), $cycle, $periodIds));
        }

        return view('sales-orders.index', compact(
            'cycles', 'cycle', 'periods', 'selectedPeriods', 'soFields', 'summary', 'rows',
        ));
    }
}
