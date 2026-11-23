<?php

namespace App\Http\Controllers;

use App\Http\Requests\A3DailyValueRequest;
use App\Http\Requests\A3HolidayRequest;
use App\Http\Requests\A3MaterialSettingsRequest;
use App\Http\Requests\A3OutImportRequest;
use App\Http\Requests\A3RevisionRequest;
use App\Http\Requests\A3ScheduleReceiptImportRequest;
use App\Http\Requests\ImportCommitRequest;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Services\A3OutImportService;
use App\Services\A3ReportService;
use App\Services\A3ScheduleReceiptImportService;
use App\Services\ReportExportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class A3ReportController extends Controller
{
    public function index(Request $request, A3ReportService $service)
    {
        $request->validate([
            'period' => ['nullable', 'integer', 'exists:planning_periods,id'],
            'page' => ['nullable', 'integer', 'min:1'],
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
        $reports = collect();
        if ($period) {
            $monthStart = CarbonImmutable::parse($period->month)->startOfMonth();
            $dateFrom = $request->input('date_from') ?: $monthStart->format('Y-m-d');
            $dateTo = $request->input('date_to') ?: $monthStart->endOfMonth()->format('Y-m-d');
            $reports = $service->reportsForRange($periods, $dateFrom, $dateTo, $source);
        }
        $allRows = $reports->flatMap(fn ($monthly) => $monthly['rows']);
        ['columnFilters' => $columnFilters, 'columnOptions' => $columnOptions, 'matchingKeys' => $matchingKeys] =
            $this->filterTableColumns(
                $request, $allRows,
                ['part_no_erp' => fn ($row) => $row['line']->part_no_erp],
                fn ($row, $index) => $index,
            );
        if ($columnFilters) {
            $matchingIds = $allRows->only($matchingKeys)->mapWithKeys(fn ($row) => [$row['line']->id => true]);
            $reports = $reports->map(function ($monthly) use ($matchingIds) {
                $monthly['rows'] = $monthly['rows']->filter(fn ($row) => isset($matchingIds[$row['line']->id]))->values();

                return $monthly;
            });
        }
        $rangeRows = [];
        foreach ($reports as $monthly) {
            $monthKey = $monthly['period']->month->format('Y-m');
            foreach ($monthly['rows'] as $row) {
                $key = $row['source']['material_key'];
                $rangeRows[$key] ??= ['line' => $row['line'], 'source' => $row['source'], 'months' => []];
                $rangeRows[$key]['months'][$monthKey] = $row;
            }
        }
        $rangeRows = collect($rangeRows)->sort(fn ($a, $b) => strcmp($a['line']->part_no_erp, $b['line']->part_no_erp)
            ?: strcmp($a['source']['source'], $b['source']['source'])
            ?: strcmp($a['line']->unit ?? '', $b['line']->unit ?? ''))->values();
        $page = max(1, $request->integer('page', 1));
        $rangeRows = new LengthAwarePaginator(
            $rangeRows->forPage($page, 5)->values(), $rangeRows->count(), 5, $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );
        $data = $reports->first();
        $rangeSummary = [
            'materials' => $reports->flatMap(fn ($monthly) => $monthly['rows'])->pluck('source.material_key')->uniqueStrict()->count(),
            'dates' => $reports->sum(fn ($monthly) => count($monthly['dates'])),
            'working_days' => $reports->sum('displayed_working_days'),
        ];
        $reportContexts = $reports->mapWithKeys(fn ($monthly) => [
            $monthly['period']->month->format('Y-m') => [
                'action' => route('a3-report.holidays.store', [
                    $monthly['report'], 'date_from' => $dateFrom, 'date_to' => $dateTo,
                    'filters' => $columnFilters ? json_encode($columnFilters) : null,
                    'page' => $rangeRows->currentPage(),
                ]),
                'revision' => $monthly['revision'], 'planningRevision' => $monthly['planning_revision'],
            ],
        ])->all();

        return view('a3-report.index', compact('periods', 'period', 'data', 'dateFrom', 'dateTo', 'source', 'columnOptions', 'columnFilters', 'reports', 'rangeSummary', 'reportContexts', 'rangeRows'));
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

    public function scheduleReceiptImport(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $date = $request->input('date') ?? now()->format('Y-m-d');

        return $this->scheduleReceiptImportPage($date);
    }

    public function scheduleReceiptImportTemplate(ReportExportService $exports)
    {
        return $exports->download(
            'template-a3-schedule-receipt',
            array_keys(A3ScheduleReceiptImportService::HEADERS),
            [],
            textColumns: [0, 1, 2, 4, 5],
        );
    }

    public function previewScheduleReceiptImport(A3ScheduleReceiptImportRequest $request, A3ScheduleReceiptImportService $service)
    {
        $batch = $service->preview($request->file('file'), $request->validated());

        return redirect()->route('a3-report.schedule-import.show', $batch);
    }

    public function showScheduleReceiptImport(ImportBatch $batch, A3ScheduleReceiptImportService $service)
    {
        $service->check($batch);

        return $this->scheduleReceiptImportPage($batch->summary['date'], $batch);
    }

    public function commitScheduleReceiptImport(ImportCommitRequest $request, ImportBatch $batch, A3ScheduleReceiptImportService $service)
    {
        $batch = $service->commit($batch);

        return redirect()->route('a3-report.schedule-import.show', $batch)
            ->with('success', 'Import Schedule Receipt berhasil disimpan.');
    }

    public function scheduleReceiptImportSource(ImportBatch $batch, A3ScheduleReceiptImportService $service)
    {
        $service->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    private function scheduleReceiptImportPage(string $date, ?ImportBatch $batch = null)
    {
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', A3ScheduleReceiptImportService::TYPE)
            ->where('user_id', auth()->id())->latest()->limit(10)->get();

        return view('a3-report.import-schedule-receipt', compact('date', 'batch', 'rows', 'history'));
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
            $request->only(['date_from', 'date_to', 'filters', 'page']),
            fn ($value) => $value !== null && $value !== '',
        ), 'source' => $request->input('source', 'IMPORT') ?? ''];
    }
}
