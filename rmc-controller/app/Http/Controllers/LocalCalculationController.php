<?php

namespace App\Http\Controllers;

use App\Http\Requests\LocalCalculationRequest;
use App\Models\LocalCalculationPlan;
use App\Models\PlanningCycle;
use App\Services\BomConversionService;
use App\Services\LocalCalculationService;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class LocalCalculationController extends Controller
{
    public function index(Request $request, LocalCalculationService $service, ReportExportService $exports, BomConversionService $conversion)
    {
        [$cycles, $cycle, $periods, $period] = $this->context($request);
        $plan = $period ? LocalCalculationPlan::where('planning_period_id', $period->id)->first() : null;
        $all = $period ? $service->rows($cycle, $period, $request->input('q')) : collect();
        if ($request->boolean('export')) {
            abort_unless($period, 422, 'Pilih siklus dan bulan terlebih dahulu.');
            $headers = [
                'SUPPLIER', 'D.I.V', 'STATUS', 'CATEGORY', 'PART NO ERP', 'PART NO OLD', 'PART NAME', 'UNIT',
                'SNP', 'PO BEFORE', 'SO/PLAN '.$period->month->format('M-Y'), 'PERSENTASE (%)',
                'STOCK WH1', 'STOCK WH2', 'TOTAL STOCK', 'KEKURANGAN SEBELUM PO',
                'PO '.$period->month->format('M-Y'), 'ADD', 'TOTAL PO', 'ESTIMASI STOCK END',
                'FC+1 '.$period->month->copy()->addMonth()->format('M-Y'),
                'FC+2 '.$period->month->copy()->addMonths(2)->format('M-Y'),
                'USE/DAY', 'LEVEL STOCK (HARI)', 'SARAN PO (SNP)',
            ];
            $values = $all->map(fn ($row) => [
                $row['supplier'] ?? implode(' / ', $row['metadata']['supplier_raw']),
                implode(' / ', $row['metadata']['div']), implode(' / ', $row['metadata']['status']),
                implode(' / ', $row['metadata']['category']), $row['part_no_erp'],
                implode(' / ', $row['metadata']['part_no_old']), $row['input']?->part_name, $row['unit'],
                count($row['metadata']['snp']) === 1 ? $row['metadata']['snp'][0] : null,
                $row['po_before'], $row['demand'], $row['percentage'],
                $row['input']?->stock_wh1, $row['input']?->stock_wh2, $row['stock_total'], $row['balance'],
                $row['input']?->po_quantity, $row['input']?->additional_po, $row['total_po'],
                $row['estimated_stock_end'], $row['fc1'], $row['fc2'], $row['use_per_day'], $row['stock_level'], $row['recommended_po'],
            ]);

            return $exports->download('calculation-local-'.$period->month->format('Y-m').'-cycle-'.$cycle->id, $headers, $values, range(8, count($headers) - 1));
        }
        $page = $request->integer('page', 1);
        $rows = new LengthAwarePaginator($all->forPage($page, 20)->values(), $all->count(), 20, $page, [
            'path' => $request->url(), 'query' => $request->except('page'),
        ]);
        $coverage = $period ? $conversion->coverage($cycle, [$period->id]) : ['unmatched' => collect(), 'missing_period_ids' => []];

        return view('calculation-local.index', compact('cycles', 'cycle', 'periods', 'period', 'plan', 'rows', 'coverage'));
    }

    public function edit(Request $request, string $key, LocalCalculationService $service)
    {
        [$cycles, $cycle, $periods, $period] = $this->context($request);
        abort_unless($period && $cycle->is_active && preg_match('/^[a-f0-9]{64}$/D', $key), 404);
        $row = $service->rows($cycle, $period)->firstWhere('material_key', $key);
        abort_unless($row, 404);
        $plan = LocalCalculationPlan::where('planning_period_id', $period->id)->first();

        return view('calculation-local.edit', compact('cycle', 'period', 'row', 'plan'));
    }

    public function store(LocalCalculationRequest $request, LocalCalculationService $service)
    {
        $data = $request->validated();
        $plan = $service->save($data);
        $query = ['cycle' => $data['cycle'], 'period' => $data['period']];
        if ($data['kind'] === 'material') {
            $query['q'] = $plan->inputs()->where('material_key', $data['material_key'])->value('part_no_erp');
        }

        return redirect()->route('calculation-local.index', $query)
            ->with('success', 'Draft Calculation Local berhasil disimpan.');
    }

    private function context(Request $request): array
    {
        $request->validate([
            'cycle' => 'nullable|integer|exists:planning_cycles,id',
            'period' => 'nullable|integer|exists:planning_periods,id',
            'q' => 'nullable|string|max:255',
            'export' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);
        $cycles = PlanningCycle::orderByDesc('id')->get();
        $cycle = $request->filled('cycle') ? $cycles->firstWhere('id', $request->integer('cycle'))
            : $cycles->firstWhere('is_active', true) ?? $cycles->first();
        $periods = $cycle ? $cycle->periods()->orderBy('month')->get() : collect();
        $period = $request->filled('period') ? $periods->firstWhere('id', $request->integer('period'))
            : $periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first();
        abort_if($request->filled('period') && ! $period, 422, 'Bulan bukan anggota siklus terpilih.');

        return [$cycles, $cycle, $periods, $period];
    }
}
