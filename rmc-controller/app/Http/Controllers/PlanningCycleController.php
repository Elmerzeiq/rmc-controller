<?php

namespace App\Http\Controllers;

use App\Http\Requests\PlanningCycleRequest;
use App\Models\PlanningCycle;
use App\Services\AuditLogService;
use App\Services\PlanningCycleManagementService;
use App\Services\PlanningPeriodService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlanningCycleController extends Controller
{
    public function index()
    {
        $cycles = PlanningCycle::withCount('periods')->with('creator')->latest()->paginate(20);

        return view('planning.index', compact('cycles'));
    }

    public function create()
    {
        return view('planning.form', ['cycle' => new PlanningCycle]);
    }

    public function store(PlanningCycleRequest $request, PlanningPeriodService $periods, AuditLogService $audit)
    {
        $cycle = DB::transaction(function () use ($request, $periods, $audit) {
            $data = $request->validated();
            $months = $periods->range($data['base_month'], $data['end_month']);
            $cycle = PlanningCycle::create([
                ...$data,
                'base_month' => $months[0],
                'end_month' => end($months),
                'created_by' => auth()->id(),
            ]);
            $periods->extend($cycle, $months);
            $audit->record('cycle.create', $cycle, null, $cycle->toArray());

            return $cycle;
        });

        return redirect()
            ->route('cycles.show', $cycle)
            ->with('success', 'Siklus dibuat. Silakan import SO untuk periode siklus ini.');
    }

    public function show(PlanningCycle $cycle)
    {
        $cycle->load(['periods', 'creator']);
        $batches = $cycle
            ->importBatches()
            ->whereIn('type', ['SO', 'BOM'])
            ->with('user')
            ->latest()
            ->paginate(15);

        return view('planning.show', compact('cycle', 'batches'));
    }

    public function edit(PlanningCycle $cycle)
    {
        return view('planning.form', compact('cycle'));
    }

    public function update(PlanningCycleRequest $request, PlanningCycle $cycle, PlanningCycleManagementService $service)
    {
        $service->update($cycle, $request->validated());

        return redirect()->route('cycles.show', $cycle)->with('success', 'Siklus dan periode forecast diperbarui.');
    }

    public function destroy(Request $request, PlanningCycle $cycle, PlanningCycleManagementService $service)
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'confirmed' => ['required', 'accepted'],
        ]);
        $service->delete($cycle, (int) $data['revision']);

        return redirect()->route('cycles.index')->with('success', 'Planning cycle dihapus. Riwayat impor tetap tersedia.');
    }
}
