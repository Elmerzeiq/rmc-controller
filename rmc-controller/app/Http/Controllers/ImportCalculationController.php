<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportCalculationRequest;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Services\ImportCalculationService;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class ImportCalculationController extends Controller
{
    private function context(Request $request): array
    {
        $request->validate([
            'period' => 'nullable|integer|exists:planning_periods,id', 'q' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1', 'export' => 'nullable|boolean',
            'source' => ['nullable', 'string', 'in:IMPORT,LOCAL'],
        ]);
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = $request->filled('period') ? $periods->firstWhere('id', $request->integer('period'))
            : $periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first();

        return [$periods, $period, $request->input('source', 'IMPORT')];
    }

    public function index(Request $request, ImportCalculationService $service, ReportExportService $exports)
    {
        [$periods, $period, $source] = $this->context($request);
        $columns = ImportCalculationService::COLUMNS;
        $monthColumns = ImportCalculationService::MONTH_COLUMNS;
        $projectionPeriods = $period
            ? $periods->filter(fn ($item) => $item->month->gte($period->month))->values()
            : collect([null]);
        $all = $service->rows($period, $request->input('q'), $projectionPeriods->last(), $source);
        $query = array_filter(['period' => $period?->id, 'q' => $request->input('q')], fn ($value) => $value !== null && $value !== '');
        $query['source'] = $source ?? '';
        if ($request->boolean('export')) {
            $headers = array_keys($columns);
            $numberFormats = [7 => '#,##0.######', 9 => '#,##0.00####'];
            foreach ($projectionPeriods as $projectionPeriod) {
                foreach ($monthColumns as $label => $field) {
                    $index = count($headers);
                    $headers[] = $label.' '.($projectionPeriod?->month->format('M-Y') ?? 'BULAN FORECAST');
                    if (in_array($field, ['plan', 'stock_level', 'actual_stock_level'], true)) {
                        $numberFormats[$index] = $field === 'plan' ? '#,##0' : '0.######';
                    }
                }
            }
            $numberFormats[count($headers)] = '#,##0';
            $headers[] = 'JUMLAH FG';
            $headers[] = 'SOURCE';
            $values = $all->map(function ($row) use ($columns, $monthColumns, $projectionPeriods) {
                $values = [];
                foreach ($columns as $field) {
                    $items = $row['metadata'][$field];
                    $values[] = count($items) === 1 ? $items[0] : ($items ? implode(' / ', $items) : null);
                }

                foreach ($projectionPeriods as $projectionPeriod) {
                    $calculation = $projectionPeriod ? $row['months'][$projectionPeriod->month->format('Y-m-d')] : $row;
                    foreach ($monthColumns as $field) {
                        $values[] = $calculation[$field];
                    }
                }

                return [...$values, $row['fg_count'], $row['source']];
            });

            return $exports->download('calculation-material-'.strtolower($source ?? 'all').($period ? '-'.$period->month->format('Y-m') : ''),
                $headers, $values, [7, 9, ...range(count($columns), count($headers) - 2)], $numberFormats);
        }
        $page = $request->integer('page', 1);
        $rows = new LengthAwarePaginator($all->forPage($page, 20)->values(), $all->count(), 20, $page,
            ['path' => $request->url(), 'query' => $query]);

        return view('calculation-import.index', compact('rows', 'columns', 'periods', 'period', 'query', 'monthColumns', 'projectionPeriods', 'source'));
    }

    public function create(Request $request, ImportCalculationService $service)
    {
        [$periods, $period, $source] = $this->context($request);
        $materials = $service->materialOptions($source);
        $planning = PlanningState::current();
        $revision = $service->revision();

        return view('calculation-import.create', compact('periods', 'period', 'materials', 'planning', 'revision', 'source'));
    }

    public function edit(Request $request, string $key, ImportCalculationService $service)
    {
        [, $period, $source] = $this->context($request);
        abort_unless($period && preg_match('/^[a-f0-9]{64}$/D', $key), 404);
        $planning = PlanningState::current();
        $revision = $service->revision();
        $row = $service->rows($period, null, null, $source)->firstWhere('material_key', $key);
        abort_unless($row, 404);

        return view('calculation-import.edit', compact('period', 'row', 'revision', 'planning', 'source'));
    }

    public function store(ImportCalculationRequest $request, ImportCalculationService $service)
    {
        $data = $request->validated();
        $erp = $service->save($data);

        return redirect()->route('calculation-import.index', ['period' => $data['period'], 'q' => $erp,
            'source' => array_key_exists('source', $data) ? ($data['source'] ?? '') : 'IMPORT'])
            ->with('success', 'Input tersimpan. Plan, stock end, dan level stok dihitung ulang mengikuti SNP dan forecast terbaru.');
    }
}
