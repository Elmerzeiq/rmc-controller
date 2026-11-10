<?php

namespace App\Http\Controllers;

use App\Http\Requests\A3DailyValueRequest;
use App\Http\Requests\A3HolidayRequest;
use App\Http\Requests\A3MaterialSettingsRequest;
use App\Http\Requests\A3RevisionRequest;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\PlanningPeriod;
use App\Services\A3ReportService;
use Illuminate\Http\Request;

class A3ReportController extends Controller
{
    public function index(Request $request, A3ReportService $service)
    {
        $request->validate([
            'period' => ['nullable', 'integer', 'exists:planning_periods,id'],
        ]);
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = $request->filled('period')
            ? $periods->firstWhere('id', $request->integer('period'))
            : $periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first();
        $data = $period ? $service->report($period) : null;

        return view('a3-report.index', compact('periods', 'period', 'data'));
    }

    public function saveMaterialSettings(
        A3MaterialSettingsRequest $request,
        A3Report $a3Report,
        A3ReportService $service,
    ) {
        $service->saveMaterialSettings($a3Report, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report)])
            ->with('success', 'Pengaturan material A3 berhasil disimpan.');
    }

    public function saveDailyValue(
        A3DailyValueRequest $request,
        A3Report $a3Report,
        A3ReportService $service,
    ) {
        $service->saveDailyValue($a3Report, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report)])
            ->with('success', 'Nilai harian A3 berhasil disimpan.');
    }

    public function storeHoliday(
        A3HolidayRequest $request,
        A3Report $a3Report,
        A3ReportService $service,
    ) {
        $service->storeHoliday($a3Report, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report)])
            ->with('success', 'Hari libur kalender berhasil ditambahkan.');
    }

    public function deleteHoliday(
        A3RevisionRequest $request,
        A3Report $a3Report,
        A3Holiday $holiday,
        A3ReportService $service,
    ) {
        $service->deleteHoliday($a3Report, $holiday, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report)])
            ->with('success', 'Hari libur kalender berhasil dihapus.');
    }

    private function periodId(A3Report $report): int
    {
        return PlanningPeriod::whereDate('month', $report->month->format('Y-m-d'))->firstOrFail()->id;
    }
}
