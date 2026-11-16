<?php

namespace App\Http\Controllers;

use App\Http\Requests\A3DailyValueRequest;
use App\Http\Requests\A3HolidayRequest;
use App\Http\Requests\A3MaterialSettingsRequest;
use App\Http\Requests\A3OutImportRequest;
use App\Http\Requests\A3RevisionRequest;
use App\Http\Requests\ImportCommitRequest;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Services\A3OutImportService;
use App\Services\A3ReportService;
use App\Services\ReportExportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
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

        ['columnFilters' => $columnFilters, 'columnOptions' => $columnOptions, 'matchingKeys' => $matchingKeys] =
            $this->filterTableColumns(
                $request, $data['rows'] ?? [],
                ['part_no_erp' => fn ($row) => $row['line']->part_no_erp],
                fn ($row, $index) => $index,
            );
        if ($data && $columnFilters) {
            // Filter whole material groups so all seven control rows stay together.
            $data['rows'] = $data['rows']->only($matchingKeys)->values();
        }

        return view('a3-report.index', compact('periods', 'period', 'data', 'dateFrom', 'dateTo', 'source', 'columnOptions', 'columnFilters'));
    }

    public function importOut(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'source' => ['nullable', 'string', 'in:LOCAL,IMPORT']]);

        return $this->outImportPage($request);
    }

    public function outImportTemplate(ReportExportService $exports)
    {
        return $exports->download('template-a3-barang-keluar', array_keys(A3OutImportService::HEADERS), [], textColumns: [0, 1, 2, 4, 5]);
    }

    public function previewOutImport(A3OutImportRequest $request, A3OutImportService $service)
    {
        $batch = $service->preview($request->file('file'), $request->validated());

        return redirect()->route('a3-report.out-import.show', $batch);
    }

    public function showOutImport(Request $request, ImportBatch $batch, A3OutImportService $service)
    {
        $service->check($batch);

        return $this->outImportPage($request, $batch);
    }

    public function commitOutImport(ImportCommitRequest $request, ImportBatch $batch, A3OutImportService $service)
    {
        $batch = $service->commit($batch);

        return redirect()->route('a3-report.out-import.show', $batch)->with('success', 'Import barang keluar berhasil disimpan.');
    }

    public function outImportSource(ImportBatch $batch, A3OutImportService $service)
    {
        $service->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    private function outImportPage(Request $request, ?ImportBatch $batch = null)
    {
        $date = $batch ? $batch->summary['date'] : ($request->input('date') ?? now()->format('Y-m-d'));
        $source = $batch ? $batch->summary['source'] : $request->input('source', 'IMPORT');
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', A3OutImportService::TYPE)->where('user_id', auth()->id())->latest()->limit(10)->get();

        return view('a3-report.import-out', compact('date', 'source', 'batch', 'rows', 'history'));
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
            $request->only(['date_from', 'date_to', 'filters']),
            fn ($value) => $value !== null && $value !== '',
        ), 'source' => $request->input('source', 'IMPORT') ?? ''];
    }
}
