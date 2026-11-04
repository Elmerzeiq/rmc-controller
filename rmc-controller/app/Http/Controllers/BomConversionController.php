<?php

namespace App\Http\Controllers;

use App\Models\PlanningCycle;
use App\Services\BomConversionService;
use App\Services\ExcelHeaderMapper;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class BomConversionController extends Controller
{
    public function index(Request $request, BomConversionService $conversion, ReportExportService $exports)
    {
        $data = $request->validate([
            'cycle' => 'nullable|integer|exists:planning_cycles,id',
            'period' => 'nullable|integer|exists:planning_periods,id',
            'source' => 'nullable|in:LOCAL,IMPORT',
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
        $source = $data['source'] ?? null;
        $bomFields = ExcelHeaderMapper::BOM;
        $query = $cycle ? $conversion->items($cycle, $periodIds, $source, $data['q'] ?? null) : null;
        if ($request->boolean('export')) {
            abort_unless($query, 422, 'Pilih planning cycle terlebih dahulu.');
            $headers = [
                ...array_keys($bomFields),
                ...$selectedPeriods->map(fn ($period) => $period->month->format('M-y'))->all(),
            ];
            $rows = (function () use ($conversion, $query, $cycle, $periodIds, $selectedPeriods, $bomFields) {
                foreach ($conversion->all($query, $cycle, $periodIds) as $row) {
                    $values = [];
                    foreach ($bomFields as $field) {
                        $values[] = $row['bom']->$field;
                    }
                    foreach ($selectedPeriods as $period) {
                        $values[] = $row['months'][$period->id]['requirement'];
                    }
                    yield $values;
                }
            })();

            return $exports->download('bom-conversion-cycle-'.$cycle->id, $headers, $rows, [
                13,
                14,
                15,
                ...count($headers) > count($bomFields) ? range(count($bomFields), count($headers) - 1) : [],
            ]);
        }
        $summary = [
            'fg' => $query ? (clone $query)->distinct()->count('bom.part_no_fg_erp') : 0,
            'materials' => $query ? (clone $query)->distinct()->count('bom.part_no_erp') : 0,
        ];
        $rows = $query ? $query->paginate(20)->withQueryString() : new LengthAwarePaginator([], 0, 20);
        if ($query) {
            $rows->setCollection($conversion->withForecastChanges(
                $conversion->convert($rows->getCollection(), $cycle, $periodIds), $cycle, $periodIds,
            ));
        }
        $coverage = $cycle
            ? $conversion->coverage($cycle, $periodIds)
            : ['unmatched' => collect(), 'missing_period_ids' => []];

        return view(
            'bom-conversion.index',
            compact(
                'cycles',
                'cycle',
                'periods',
                'selectedPeriods',
                'source',
                'summary',
                'rows',
                'coverage',
                'bomFields',
            ),
        );
    }
}
