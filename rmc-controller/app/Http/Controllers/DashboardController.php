<?php

namespace App\Http\Controllers;

use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\PlanningState;
use App\Models\SalesOrderRow;
use App\Services\BomConversionService;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    public function __invoke(Request $request, BomConversionService $conversion)
    {
        if (! $request->user()->can('dashboard.view')) {
            abort_unless($request->user()->can('a3.view'), 403);

            return redirect()->route('a3-report.index');
        }

        $planning = PlanningState::current();
        $periods = $planning->periods()->orderBy('month')->get();
        $bom = BomMaster::currentMaster()->get();
        $counts = [
            'materials' => $bom->pluck('part_no_erp')->unique()->count(), 'fgs' => $bom->pluck('part_no_fg_erp')->unique()->count(),
            'local' => $bom->where('source', 'LOCAL')->pluck('part_no_erp')->unique()->count(),
            'import' => $bom->where('source', 'IMPORT')->pluck('part_no_erp')->unique()->count(),
        ];
        $batches = ImportBatch::with('user')->whereIn('type', ['SO', 'BOM'])->latest()->limit(6)->get();
        $coverage = $conversion->coverage($planning, $periods->pluck('id')->all());
        $issueCount = $coverage['unmatched']->count() + count($coverage['missing_period_ids']);
        $soRowCount = SalesOrderRow::whereHas('batch', fn ($query) => $query->where('type', 'SO')->whereNotNull('committed_at'))
            ->whereHas('quantities', fn ($query) => $query->current())->count();

        return view('dashboard.index', compact('counts', 'planning', 'batches', 'issueCount', 'periods', 'soRowCount'));
    }
}
