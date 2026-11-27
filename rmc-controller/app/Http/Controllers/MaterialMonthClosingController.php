<?php

namespace App\Http\Controllers;

use App\Http\Requests\MaterialMonthClosingRequest;
use App\Models\MaterialMonthClosing;
use App\Models\PlanningPeriod;
use App\Services\MaterialMonthClosingService;
use Illuminate\Http\Request;

class MaterialMonthClosingController extends Controller
{
    public function index(Request $request, MaterialMonthClosingService $service)
    {
        $request->validate([
            'period' => ['nullable', 'integer', 'exists:planning_periods,id'],
            'source' => ['sometimes', 'required', 'string', 'in:IMPORT,LOCAL'],
        ]);
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = $request->filled('period') ? $periods->firstWhere('id', $request->integer('period'))
            : ($periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first());
        $source = $request->input('source', 'IMPORT');
        $preview = $period ? $service->preview($period, $source) : null;
        $history = $period ? MaterialMonthClosing::whereDate('month', $period->month->format('Y-m-d'))
            ->where('source', $source)->with(['closedBy', 'reopenedBy', 'lines'])->orderByDesc('id')->get() : collect();

        return view('calculation-import.month-closing', compact('periods', 'period', 'source', 'preview', 'history'));
    }

    public function close(MaterialMonthClosingRequest $request, MaterialMonthClosingService $service)
    {
        $data = $request->validated();
        $service->close(PlanningPeriod::findOrFail($data['period']), $data['source'], $data['token'], $data['reason']);

        return redirect()->route('calculation-import.closing.index', ['period' => $data['period'], 'source' => $data['source']])
            ->with('success', 'Bulan ditutup. On Hand A3 akhir bulan menjadi stok awal perencanaan bulan berikutnya.');
    }

    public function reopen(MaterialMonthClosingRequest $request, MaterialMonthClosingService $service)
    {
        $data = $request->validated();
        $service->reopen(PlanningPeriod::findOrFail($data['period']), $data['source'], $data['token'], $data['reason']);

        return redirect()->route('calculation-import.closing.index', ['period' => $data['period'], 'source' => $data['source']])
            ->with('success', 'Bulan dibuka kembali. Koreksi A3 dan periksa ulang preview sebelum menutup ulang. Proyeksi berikutnya kembali memakai estimasi sampai penutupan disahkan lagi.');
    }
}
