<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportCalculationRequest;
use App\Models\Category;
use App\Models\ImportCalculationState;
use App\Models\ImportCalculationTarget;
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
            'period' => 'nullable|integer|exists:planning_periods,id',
            'q' => 'nullable|string|max:255', 'export' => 'nullable|boolean', 'page' => 'nullable|integer|min:1',
        ]);
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = $request->filled('period') ? $periods->firstWhere('id', $request->integer('period'))
            : $periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first();

        return [$periods, $period];
    }

    public function index(Request $request, ImportCalculationService $service, ReportExportService $exports)
    {
        [$periods, $period] = $this->context($request);
        $columns = ImportCalculationService::COLUMNS;
        $all = $service->monthlyRows($period, $request->input('q'));
        $month = $period?->month->format('M-Y') ?? 'BULAN INI';
        $previous = $period?->month->copy()->subMonth()->format('M-Y') ?? 'BULAN SEBELUMNYA';
        $next = $period?->month->copy()->addMonth()->format('M-Y') ?? 'BULAN BERIKUTNYA';
        $query = array_filter(['period' => $period?->id, 'q' => $request->input('q')], fn ($value) => $value !== null && $value !== '');
        if ($request->boolean('export')) {
            $headers = [...array_keys($columns), 'END STOCK '.$previous, 'RM '.$month, 'FORECAST '.$month,
                'END STOCK '.$month, 'LEVEL STOCK', 'FORECAST '.$next, 'TARGET LEVEL'];
            $values = $all->map(function ($row) use ($columns) {
                $values = [];
                foreach ($columns as $field) {
                    $attributes = $row['metadata'][$field];
                    $values[] = count($attributes) === 1 ? $attributes[0] : (count($attributes) ? implode(' / ', $attributes) : null);
                }

                return [...$values, $row['opening_stock'], $row['rm'], $row['forecast'], $row['end_stock'],
                    $row['stock_level'], $row['next_forecast'], $row['target_level']];
            });

            return $exports->download('calculation-import'.($period ? '-'.$period->month->format('Y-m') : ''),
                $headers, $values, [7, 9, ...range(10, 16)],
                [7 => '#,##0', 9 => '#,##0.00####', 14 => '0.######', 16 => '0.######']);
        }
        $rows = new LengthAwarePaginator($all->forPage($request->integer('page', 1), 20)->values(),
            $all->count(), 20, $request->integer('page', 1), ['path' => $request->url(), 'query' => $query]);

        return view('calculation-import.index', compact('rows', 'columns', 'periods', 'period', 'month', 'previous', 'next', 'query'));
    }

    public function edit(Request $request, string $key, ImportCalculationService $service)
    {
        [, $period] = $this->context($request);
        abort_unless($period && preg_match('/^[a-f0-9]{64}$/D', $key), 404);
        $state = ImportCalculationState::current();
        $planning = PlanningState::current();
        $row = $service->monthlyRows($period)->firstWhere('material_key', $key);
        abort_unless($row, 404);

        return view('calculation-import.edit', [
            'period' => $period, 'row' => $row, 'state' => $state, 'planning' => $planning,
        ]);
    }

    public function store(ImportCalculationRequest $request, ImportCalculationService $service)
    {
        $data = $request->validated();
        $erp = $service->saveOpening($data);

        return redirect()->route('calculation-import.index', ['period' => $data['period'], 'q' => $erp])
            ->with('success', 'Stok awal tersimpan. RM dan end stock bulan berikutnya mengikuti perhitungan terbaru.');
    }

    public function targets(Request $request)
    {
        [, $period] = $this->context($request);

        $state = ImportCalculationState::current();
        $planning = PlanningState::current();

        return view('calculation-import.targets', [
            'period' => $period, 'categories' => Category::orderBy('name')->get(),
            'targets' => ImportCalculationTarget::all()->keyBy('category_id'),
            'state' => $state, 'planning' => $planning,
        ]);
    }

    public function updateTargets(ImportCalculationRequest $request, ImportCalculationService $service)
    {
        $data = $request->validated();
        $service->saveTargets($data);

        return redirect()->route('calculation-import.targets', array_filter(['period' => $data['period'] ?? null]))
            ->with('success', 'Target level stok per kategori tersimpan.');
    }
}
