<?php

namespace App\Http\Controllers;

use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\PlanningCycle;
use App\Models\SalesOrderRow;
use App\Services\BomConversionService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, BomConversionService $conversion)
    {
        $request->validate(['cycle' => 'nullable|integer|exists:planning_cycles,id']);
        $cycles = PlanningCycle::latest()->get();
        $cycle = $request->filled('cycle')
            ? $cycles->firstWhere('id', $request->integer('cycle'))
            : $cycles->firstWhere('is_active', true);
        $bom = BomMaster::currentMaster()->get();
        $counts = [
            'materials' => $bom->pluck('part_no_erp')->unique()->count(),
            'fgs' => $bom->pluck('part_no_fg_erp')->unique()->count(),
        ];
        $counts['local'] = $bom->where('source', 'LOCAL')->pluck('part_no_erp')->unique()->count();
        $counts['import'] = $bom->where('source', 'IMPORT')->pluck('part_no_erp')->unique()->count();
        $batches = ImportBatch::with(['cycle', 'user'])
            ->whereIn('type', ['SO', 'BOM'])
            ->when(
                $cycle,
                fn ($q) => $q->where(fn ($q) => $q->where('planning_cycle_id', $cycle->id)->orWhere('type', 'BOM')),
            )
            ->latest()
            ->limit(6)
            ->get();
        $periods = $cycle ? $cycle->periods()->orderBy('month')->get() : collect();
        $coverage = $cycle
            ? $conversion->coverage($cycle, $periods->pluck('id')->all())
            : ['unmatched' => collect(), 'missing_period_ids' => []];
        $issueCount = $coverage['unmatched']->count() + count($coverage['missing_period_ids']);
        $soRowCount = $cycle
            ? SalesOrderRow::where('planning_cycle_id', $cycle->id)
                ->whereHas('batch', fn ($q) => $q->where('type', 'SO')->whereNotNull('committed_at'))
                ->whereHas('quantities', fn ($q) => $q->current())
                ->count()
            : 0;

        return view(
            'dashboard.index',
            compact('counts', 'cycles', 'cycle', 'batches', 'issueCount', 'periods', 'soRowCount'),
        );
    }
}
