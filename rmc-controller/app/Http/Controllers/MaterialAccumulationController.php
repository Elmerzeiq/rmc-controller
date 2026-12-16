<?php

namespace App\Http\Controllers;

use App\Models\PlanningState;
use App\Services\BomConversionService;
use App\Services\ImportCalculationFormula;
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

            'period' => 'nullable|integer|exists:planning_periods,id',
            'source' => 'nullable|in:LOCAL,IMPORT',
            'q' => 'nullable|string|max:255',
            'export' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);
        $perPage = $this->tablePageSize($request);
        $planning = PlanningState::current();
        $periods = $planning->periods()->orderBy('month')->get();
        if ($request->filled('period')) {
            abort_unless(
                $periods->contains('id', $request->integer('period')),
                422,
                'Bulan forecast tidak tersedia.',
            );
        }
        $selectedPeriods = $request->filled('period') ? $periods->where('id', $request->integer('period')) : $periods;
        $periodIds = $selectedPeriods->pluck('id')->all();
        $source = $data['source'] ?? null;
        $allRows = $planning ? $accumulation->rows($planning, $periodIds, $source, $data['q'] ?? null) : collect();

        $columns = [
            'part_no_erp' => fn ($row) => $row['part_no_erp'],
            'source' => fn ($row) => $row['source'],
            'unit' => fn ($row) => $row['unit'],
            'fg_count' => fn ($row) => number_format($row['fg_count']),
        ];
        foreach ($selectedPeriods as $period) {
            $columns['month_'.$period->id] = fn ($row) => $row['months'][$period->id] === null
                ? null : ImportCalculationFormula::formatInteger($row['months'][$period->id]);
        }
        ['columnFilters' => $columnFilters, 'columnOptions' => $columnOptions, 'matchingKeys' => $matchingKeys] =
            $this->filterTableColumns(
                $request, $allRows, $columns, fn ($row, $index) => $index,
                $periods->map(fn ($period) => 'month_'.$period->id)->all(),
            );
        if ($columnFilters) {
            $allRows = $allRows->only($matchingKeys)->values();
        }

        if ($request->boolean('export')) {
            abort_unless($planning, 422, 'Belum ada periode. Tambahkan SO terlebih dahulu.');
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
                'akumulasi-material',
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
            $allRows->forPage($page, $perPage)->values(),
            $allRows->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->except('page')],
        );
        if ($planning) {
            $rows->setCollection($accumulation->withForecastChanges($rows->getCollection(), $planning, $periodIds));
        }
        $coverage = $planning
            ? $conversion->coverage($planning, $periodIds)
            : ['unmatched' => collect(), 'missing_period_ids' => []];

        return view('material-accumulation.index', compact(
            'planning', 'periods', 'selectedPeriods', 'source', 'summary', 'rows', 'coverage', 'columnOptions', 'columnFilters',
        ));
    }
}
