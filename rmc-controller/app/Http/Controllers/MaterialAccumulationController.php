<?php

namespace App\Http\Controllers;

use App\Models\PlanningCycle;
use App\Services\BomConversionService;
use App\Services\MaterialAccumulationService;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class MaterialAccumulationController extends Controller
{
    public function index(
        Request $request,
        MaterialAccumulationService $accumulation,
        BomConversionService $conversion,
        ReportExportService $exports,
    ) {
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
        $allRows = $cycle ? $accumulation->rows($cycle, $periodIds, $source, $data['q'] ?? null) : collect();

        if ($request->boolean('export')) {
            abort_unless($cycle, 422, 'Pilih planning cycle terlebih dahulu.');
            $headers = [
                'PART NO ERP', 'SOURCE', 'UNIT', 'JUMLAH FG',
                ...$selectedPeriods->map(fn ($period) => $period->month->format('M-y'))->all(),
            ];
            $exportRows = $allRows->map(function ($row) use ($selectedPeriods) {
                $values = [$row['part_no_erp'], $row['source'], $row['unit'], $row['fg_count']];
                foreach ($selectedPeriods as $period) {
                    $values[] = $row['months'][$period->id];
                }

                return $values;
            });

            return $exports->download(
                'akumulasi-material-cycle-'.$cycle->id,
                $headers,
                $exportRows,
                range(3, count($headers) - 1),
            );
        }

        $summary = [
            'materials' => $allRows->pluck('part_no_erp')->uniqueStrict()->count(),
            'groups' => $allRows->count(),
            'bom_rows' => $allRows->sum('bom_rows'),
        ];
        $page = $request->integer('page', 1);
        $rows = new LengthAwarePaginator(
            $allRows->forPage($page, 20)->values(),
            $allRows->count(),
            20,
            $page,
            ['path' => $request->url(), 'query' => $request->except('page')],
        );
        if ($cycle) {
            $rows->setCollection($accumulation->withForecastChanges($rows->getCollection(), $cycle, $periodIds));
        }
        $coverage = $cycle
            ? $conversion->coverage($cycle, $periodIds)
            : ['unmatched' => collect(), 'missing_period_ids' => []];

        return view('material-accumulation.index', compact(
            'cycles', 'cycle', 'periods', 'selectedPeriods', 'source', 'summary', 'rows', 'coverage',
        ));
    }
}
