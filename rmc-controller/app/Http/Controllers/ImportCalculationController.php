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
        $month = $period?->month->format('M-Y') ?? 'BULAN FORECAST';
        $previous = $period?->month->copy()->subMonth()->format('M-Y') ?? 'BULAN SEBELUMNYA';
        $next = $period?->month->copy()->addMonth()->format('M-Y') ?? 'BULAN BERIKUTNYA';
        $all = $service->rows($period, $request->input('q'));
        $query = array_filter(['period' => $period?->id, 'q' => $request->input('q')], fn ($value) => $value !== null && $value !== '');
        if ($request->boolean('export')) {
            $headers = [...array_keys($columns), 'PLAN '.$month, 'FORECAST '.$month, 'STOCK END '.$month, 'STOCK LEVEL', 'JUMLAH FG'];
            $values = $all->map(function ($row) use ($columns) {
                $values = [];
                foreach ($columns as $field) {
                    $items = $row['metadata'][$field];
                    $values[] = count($items) === 1 ? $items[0] : ($items ? implode(' / ', $items) : null);
                }

                return [...$values, $row['plan'], $row['forecast'], $row['stock_end'], $row['stock_level'], $row['fg_count']];
            });

            return $exports->download('calculation-import'.($period ? '-'.$period->month->format('Y-m') : ''),
                $headers, $values, [7, 9, 10, 11, 12, 13, 14],
                [7 => '#,##0.######', 9 => '#,##0.00####', 10 => '#,##0', 13 => '0.######', 14 => '#,##0']);
        }
        $page = $request->integer('page', 1);
        $rows = new LengthAwarePaginator($all->forPage($page, 20)->values(), $all->count(), 20, $page,
            ['path' => $request->url(), 'query' => $query]);

        return view('calculation-import.index', compact('rows', 'columns', 'periods', 'period', 'query', 'month', 'previous', 'next'));
    }

    public function edit(Request $request, string $key, ImportCalculationService $service)
    {
        [, $period] = $this->context($request);
        abort_unless($period && preg_match('/^[a-f0-9]{64}$/D', $key), 404);
        $planning = PlanningState::current();
        $revision = $service->revision();
        $row = $service->rows($period)->firstWhere('material_key', $key);
        abort_unless($row, 404);

        return view('calculation-import.edit', compact('period', 'row', 'revision', 'planning'));
    }

    public function store(ImportCalculationRequest $request, ImportCalculationService $service)
    {
        $data = $request->validated();
        $erp = $service->save($data);

        return redirect()->route('calculation-import.index', ['period' => $data['period'], 'q' => $erp])
            ->with('success', 'Input tersimpan. Plan, stock end, dan level stok dihitung ulang mengikuti SNP dan forecast terbaru.');
    }
}
