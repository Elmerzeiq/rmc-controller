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
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class A3ReportController extends Controller
{
    public function index(Request $request, A3ReportService $service)
    {
        $request->validate([
            'period' => ['nullable', 'integer', 'exists:planning_periods,id'],
            'source' => ['nullable', 'string', 'in:IMPORT,LOCAL'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $source = $request->input('source', 'IMPORT');
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = null;
        if ($request->filled('date_from')) {
            $monthDate = CarbonImmutable::parse($request->input('date_from'))->startOfMonth()->format('Y-m-d');
            $period = $periods->first(fn ($item) => $item->month->format('Y-m-d') === $monthDate);
            if (! $period) {
                throw ValidationException::withMessages([
                    'date_from' => 'Tidak ada laporan A3 untuk bulan pada tanggal yang dipilih.',
                ]);
            }
        } elseif ($request->filled('period')) {
            $period = $periods->firstWhere('id', $request->integer('period'));
        } else {
            $period = $periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first();
        }
        $dateFrom = $dateTo = null;
        $data = null;
        if ($period) {
            $monthStart = CarbonImmutable::parse($period->month)->startOfMonth();
            $monthEnd = $monthStart->endOfMonth();
            $dateFrom = $request->input('date_from') ?: $monthStart->format('Y-m-d');
            $dateTo = $request->input('date_to') ?: $monthEnd->format('Y-m-d');
            if (
                $dateFrom < $monthStart->format('Y-m-d') ||
                $dateTo > $monthEnd->format('Y-m-d') ||
                $dateFrom > $dateTo
            ) {
                throw ValidationException::withMessages([
                    'date_from' => 'Pilih rentang tanggal berurutan yang masih berada dalam bulan laporan.',
                ]);
            }
            $data = $service->report($period, $source);
            $data['dates'] = array_values(array_filter(
                $data['dates'],
                fn ($date) => $date->format('Y-m-d') >= $dateFrom && $date->format('Y-m-d') <= $dateTo,
            ));
            $data['holidays'] = $data['holidays']->filter(
                fn ($holiday) => $holiday->date->format('Y-m-d') >= $dateFrom && $holiday->date->format('Y-m-d') <= $dateTo,
            )->values();
            $data['displayed_working_days'] = count(array_filter(
                $data['dates'],
                fn ($date) => $data['calendar'][$date->format('Y-m-d')]['is_working'],
            ));
        }

        return view('a3-report.index', compact('periods', 'period', 'data', 'dateFrom', 'dateTo', 'source'));
    }

    public function saveMaterialSettings(
        A3MaterialSettingsRequest $request,
        A3Report $a3Report,
        A3ReportService $service,
    ) {
        $service->saveMaterialSettings($a3Report, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report), ...$this->dateFilters($request)])
            ->with('success', 'Pengaturan material A3 berhasil disimpan.');
    }

    public function saveDailyValue(
        A3DailyValueRequest $request,
        A3Report $a3Report,
        A3ReportService $service,
    ) {
        $service->saveDailyValue($a3Report, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report), ...$this->dateFilters($request)])
            ->with('success', 'Nilai harian A3 berhasil disimpan.');
    }

    public function storeHoliday(
        A3HolidayRequest $request,
        A3Report $a3Report,
        A3ReportService $service,
    ) {
        $service->storeHoliday($a3Report, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report), ...$this->dateFilters($request)])
            ->with('success', 'Hari libur kalender berhasil ditambahkan.');
    }

    public function deleteHoliday(
        A3RevisionRequest $request,
        A3Report $a3Report,
        A3Holiday $holiday,
        A3ReportService $service,
    ) {
        $service->deleteHoliday($a3Report, $holiday, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report), ...$this->dateFilters($request)])
            ->with('success', 'Hari libur kalender berhasil dihapus.');
    }

    private function periodId(A3Report $report): int
    {
        return PlanningPeriod::whereDate('month', $report->month->format('Y-m-d'))->firstOrFail()->id;
    }

    private function dateFilters(Request $request): array
    {
        return [...array_filter(
            $request->only(['date_from', 'date_to']),
            fn ($value) => $value !== null && $value !== '',
        ), 'source' => $request->input('source', 'IMPORT') ?? ''];
    }
}
