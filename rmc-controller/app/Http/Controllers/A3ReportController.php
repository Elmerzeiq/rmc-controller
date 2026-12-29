<?php

namespace App\Http\Controllers;

use App\Http\Requests\A3ActualReceiptImportRequest;
use App\Http\Requests\A3DailyValueRequest;
use App\Http\Requests\A3HolidayRequest;
use App\Http\Requests\A3MaterialSettingsRequest;
use App\Http\Requests\A3OutImportRequest;
use App\Http\Requests\A3RevisionRequest;
use App\Http\Requests\A3ScheduleReceiptImportRequest;
use App\Http\Requests\A3StockSettingsImportRequest;
use App\Http\Requests\A3WarehouseTransferRequest;
use App\Http\Requests\ImportCommitRequest;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\Warehouse;
use App\Services\A3ActualReceiptImportService;
use App\Services\A3DashboardService;
use App\Services\A3OutImportService;
use App\Services\A3ReportExportService;
use App\Services\A3ReportService;
use App\Services\A3ScheduleReceiptImportService;
use App\Services\A3StockSettingsImportService;
use App\Services\ImportCalculationFormula;
use App\Services\ImportCalculationService;
use App\Services\PlanningLockService;
use App\Services\QueuedDomainImportService;
use App\Services\ReportExportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class A3ReportController extends Controller
{
    private const CONTROL_LABELS = [
        'schedule_receipt' => 'Schedule Receipt',
        'actual_receipt' => 'Actual Receipt',
        'transfer_in' => 'Transfer In',
        'outstanding_receipt' => 'Outstanding Receipt',
        'plan_use' => 'Plan Use',
        'actual_out' => 'Actual Out',
        'transfer_out' => 'Transfer Out',
        'simulated_stock' => 'Simulated Stock',
        'actual_stock' => 'On Hand Stock',
    ];

    public function index(Request $request, A3ReportService $service)
    {
        $request->validate([
            'period' => ['nullable', 'integer', 'exists:planning_periods,id'],
            'controls' => ['nullable', 'array', 'max:9'],
            'controls.*' => ['required', 'string', 'distinct', Rule::in(array_keys(self::CONTROL_LABELS))],
            'page' => ['nullable', 'integer', 'min:1'],
            'source' => ['nullable', 'string', 'in:IMPORT,LOCAL'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d'],
            'warehouse' => ['nullable', 'integer', 'exists:warehouses,id'],
        ]);
        $controlOptions = self::CONTROL_LABELS;
        $selectedControls = $request->input('controls') ?? [];
        $perPage = $this->tablePageSize($request);
        $warehouses = Warehouse::where('is_active', true)->orderBy('code')->get();
        $warehouseId = $request->user()->warehouseScopeId();
        if ($request->user()->isWarehouseUser()) {
            abort_if($warehouseId === null, 403, 'Akun Warehouse belum memiliki gudang.');
            abort_if(
                $request->filled('warehouse') && $request->integer('warehouse') !== $warehouseId,
                403,
                'Anda tidak memiliki akses ke gudang ini.',
            );
        } else {
            $warehouseId = $request->filled('warehouse') ? $request->integer('warehouse') : null;
        }
        $selectedWarehouse = $warehouseId === null ? null : $warehouses->firstWhere('id', $warehouseId);
        abort_if($warehouseId !== null && ! $selectedWarehouse, 404);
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
            $reports = $service->reportsForRange($periods, $dateFrom, $dateTo, $source, $warehouseId);
        }
        $allRows = $reports->flatMap(fn ($monthly) => $monthly['rows']);
        ['columnFilters' => $columnFilters, 'columnOptions' => $columnOptions, 'matchingKeys' => $matchingKeys] =
            $this->filterTableColumns(
                $request, $allRows,
                ['part_no_erp' => fn ($row) => $row['line']->part_no_erp],
                fn ($row, $index) => $index,
                ['control'],
            );
        if ($columnFilters) {
            $matchingIds = $allRows->only($matchingKeys)->mapWithKeys(fn ($row) => [$row['line']->id => true]);
            $reports = $reports->map(function ($monthly) use ($matchingIds) {
                $monthly['rows'] = $monthly['rows']->filter(fn ($row) => isset($matchingIds[$row['line']->id]))->values();

                return $monthly;
            });
        }
        $requestedColumnFilters = json_decode($request->input('filters') ?? '{}', true);
        if (array_key_exists('control', $requestedColumnFilters)) {
            validator(['controls' => $requestedColumnFilters['control']], [
                'controls' => ['array', 'max:9'],
                'controls.*' => ['required', 'string', 'distinct', Rule::in(array_keys($controlOptions))],
            ])->validate();
            $selectedControls = $requestedColumnFilters['control'];
            $columnFilters['control'] = $selectedControls;
        } elseif ($selectedControls) {
            $columnFilters['control'] = $selectedControls;
        }
        $columnOptions[] = ['field' => 'control', 'options' => collect($controlOptions)
            ->map(fn ($label, $type) => ['value' => $type, 'label' => $label])->values()->all()];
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
        if ($request->routeIs('a3-report.export')) {
            $exportControls = array_key_exists('control', $columnFilters)
                ? array_intersect_key($controlOptions, array_flip($selectedControls)) : $controlOptions;

            return app(A3ReportExportService::class)->download(
                $reports, $exportControls, $warehouseId,
                $selectedWarehouse ? $selectedWarehouse->code.' - '.$selectedWarehouse->name : 'Semua gudang',
                $dateFrom, $dateTo, $source,
            );
        }
        $page = max(1, $request->integer('page', 1));
        $rangeRows = new LengthAwarePaginator(
            $rangeRows->forPage($page, $perPage)->values(), $rangeRows->count(), $perPage, $page,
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
                    'warehouse' => $warehouseId, 'controls' => $selectedControls,
                    'filters' => $columnFilters ? json_encode($columnFilters) : null,
                    'page' => $rangeRows->currentPage(),
                    'per_page' => $rangeRows->perPage(),
                ]),
                'revision' => $monthly['revision'], 'planningRevision' => $monthly['planning_revision'],
            ],
        ])->all();

        return view('a3-report.index', compact('periods', 'period', 'data', 'dateFrom', 'dateTo', 'source', 'columnOptions', 'columnFilters', 'reports', 'rangeSummary', 'reportContexts', 'rangeRows', 'warehouses', 'selectedWarehouse', 'warehouseId', 'controlOptions', 'selectedControls'));
    }

    public function dashboard(Request $request, A3DashboardService $dashboard,
        ImportCalculationService $calculations)
    {
        $request->validate([
            'source' => ['nullable', 'string', 'in:IMPORT,LOCAL'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'warehouse' => ['nullable', 'integer', 'exists:warehouses,id'],
        ]);
        $warehouses = Warehouse::where('is_active', true)->orderBy('code')->get();
        $warehouseId = $request->user()->warehouseScopeId();
        if ($request->user()->isWarehouseUser()) {
            abort_if($warehouseId === null, 403, 'Akun Warehouse belum memiliki gudang.');
            abort_if(
                $request->filled('warehouse') && $request->integer('warehouse') !== $warehouseId,
                403,
                'Anda tidak memiliki akses ke gudang ini.',
            );
        } else {
            $warehouseId = $request->filled('warehouse') ? $request->integer('warehouse') : null;
        }
        $selectedWarehouse = $warehouseId === null ? null : $warehouses->firstWhere('id', $warehouseId);
        abort_if($warehouseId !== null && ! $selectedWarehouse, 404);
        $source = $request->input('source', 'IMPORT');
        $search = trim((string) $request->input('q', ''));
        $today = CarbonImmutable::today();
        $period = PlanningPeriod::whereDate('month', $today->startOfMonth()->format('Y-m-d'))->first();
        $sourceRows = $period ? $calculations->rows($period, null, null, $source) : collect();
        $keys = $sourceRows->pluck('material_key');
        $sourceByMaterial = $sourceRows->pluck('source', 'material_key');
        $categoryByMaterial = $sourceRows->mapWithKeys(fn ($row) => [
            $row['material_key'] => implode(' / ', $row['metadata']['category'] ?? []),
        ]);
        $perPage = $this->tablePageSize($request);
        $lines = A3ReportLine::query()
            ->whereIn('material_key', $keys)
            ->whereHas('report', fn ($query) => $query->whereDate('month', $today->startOfMonth()->format('Y-m-d')))
            ->when($search !== '', fn ($query) => $query->where('part_no_erp', 'like', '%'.$search.'%'))
            ->orderBy('part_no_erp')->orderBy('unit')->orderBy('id')->get();
        $allRows = $dashboard->rows(
            $lines->map(fn ($line) => ['line' => $line]),
            $warehouseId,
        );
        $format = [ImportCalculationFormula::class, 'format'];
        ['columnFilters' => $columnFilters, 'columnOptions' => $columnOptions, 'matchingKeys' => $matchingKeys] =
            $this->filterTableColumns($request, $allRows, [
                'part_no_erp' => fn ($row) => $row['line']->part_no_erp,
                'part_name' => fn ($row) => $row['line']->part_name,
                'category' => fn ($row) => $categoryByMaterial->get($row['line']->material_key),
                'unit' => fn ($row) => $row['line']->unit,
                'source' => fn ($row) => $sourceByMaterial->get($row['line']->material_key),
                'on_hand' => fn ($row) => $row['on_hand'] === null ? '' : $format($row['on_hand']),
                'minimum' => fn ($row) => $row['minimum'] === null ? '' : $format($row['minimum']),
                'status' => fn ($row) => $row['status'],
                'day_life' => fn ($row) => $row['day_life_display'] ?? '',
            ], fn ($row, $index) => $index);
        $filtered = $allRows->only($matchingKeys)->values();
        $page = max(1, $request->integer('page', 1));
        $dashboardRows = $filtered->forPage($page, $perPage)->values();
        $materials = new LengthAwarePaginator(
            $dashboardRows->pluck('line'), $filtered->count(), $perPage, $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('a3-report.dashboard', compact('dashboardRows', 'materials', 'source', 'search', 'today',
            'sourceByMaterial', 'categoryByMaterial', 'columnFilters', 'columnOptions', 'warehouses', 'warehouseId', 'selectedWarehouse'));
    }

    public function stockImport(Request $request, string $kind, A3StockSettingsImportService $imports, A3ReportService $reports)
    {
        return $this->stockImportPage($request, $kind, $imports, $reports);
    }

    public function stockImportTemplate(Request $request, string $kind, A3StockSettingsImportService $imports, ReportExportService $exports)
    {
        $data = $this->stockImportSelection($request, $kind);
        abort_unless($data['period'], 422, 'Tambahkan bulan forecast melalui SO terlebih dahulu.');
        $template = $imports->template($kind, $data);

        $textColumns = $kind === 'minimum' ? [0, 1, 2, 3, 4] : [0, 1, 2, 3];

        return $exports->download('template-a3-'.$kind, $template['headers'], $template['rows'], textColumns: $textColumns);
    }

    public function previewStockImport(A3StockSettingsImportRequest $request, string $kind, A3StockSettingsImportService $imports)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->preview($kind, $request->validated(), $request->file('file'));

        return $queue->result($kind, $batch);
    }

    public function showStockImport(Request $request, string $kind, ImportBatch $batch, A3StockSettingsImportService $imports, A3ReportService $reports)
    {
        if ($response = app(QueuedDomainImportService::class)->pending($kind, $batch)) {
            return $response;
        }
        $imports->check($batch, $kind);

        return $this->stockImportPage($request, $kind, $imports, $reports, $batch);
    }

    public function commitStockImport(ImportCommitRequest $request, string $kind, ImportBatch $batch, A3StockSettingsImportService $imports)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->commit($kind, $batch);

        return $queue->result($kind, $batch);
    }

    public function stockImportSource(string $kind, ImportBatch $batch, A3StockSettingsImportService $imports)
    {
        $imports->check($batch, $kind);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    private function stockImportSelection(Request $request, string $kind): array
    {
        abort_if($kind === 'overuse' && ! $request->user()->can('admin'), 403);
        $request->validate([
            'period' => ['nullable', 'integer', 'exists:planning_periods,id'],
            'source' => ['nullable', 'string', 'in:LOCAL,IMPORT'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = $request->filled('period') ? $periods->firstWhere('id', $request->integer('period'))
            : ($periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first());
        $warehouseId = null;
        if ($kind === 'beginning') {
            abort_if($request->user()->isWarehouseUser() && $request->user()->warehouseScopeId() === null, 403);
            $warehouseId = $request->filled('warehouse_id') ? $request->integer('warehouse_id')
                : ($request->user()->warehouseScopeId() ?? Warehouse::where('code', 'UTAMA')->value('id'));
            abort_if($request->user()->isWarehouseUser() && (int) $warehouseId !== (int) $request->user()->warehouseScopeId(), 403);
            abort_unless(Warehouse::where('is_active', true)->whereKey($warehouseId)->exists(), 404);
        }

        return ['period' => $period?->id, 'source' => null, 'warehouse_id' => $warehouseId];
    }

    private function stockImportPage(Request $request, string $kind, A3StockSettingsImportService $imports, A3ReportService $reports, ?ImportBatch $batch = null)
    {
        $definition = $imports->definition($kind);
        if ($batch) {
            $request->validate(['page' => ['nullable', 'integer', 'min:1']]);
            $selection = $batch->summary;
        } else {
            $selection = $this->stockImportSelection($request, $kind);
            if ($selection['period']) {
                app(PlanningLockService::class)->masters(fn () => $reports->report(
                    PlanningPeriod::findOrFail($selection['period']), $selection['source'], $selection['warehouse_id'],
                ));
            }
        }
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = $periods->firstWhere('id', $selection['period']);
        $source = $selection['source'];
        $warehouseId = $selection['warehouse_id'];
        $warehouses = Warehouse::where('is_active', true)->orderBy('code')->get();
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', $definition['type'])->where('user_id', auth()->id());
        if ($kind === 'beginning' && $request->user()->isWarehouseUser()) {
            $history->where('summary->warehouse_id', $request->user()->warehouseScopeId());
        }
        $history = $history->latest()->limit(10)->get();

        return view('a3-report.import-stock-settings', compact(
            'kind', 'definition', 'periods', 'period', 'source', 'warehouseId', 'warehouses', 'rows', 'batch', 'history',
        ));
    }

    public function importOut(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'], 'source' => ['nullable', 'string', 'in:LOCAL,IMPORT'],
            'warehouse' => ['nullable', 'integer', 'exists:warehouses,id'],
            'transaction_type' => ['nullable', 'in:actual_out,transfer'],
            'to_warehouse' => ['nullable', 'integer', 'exists:warehouses,id']]);

        return $this->outImportPage($request);
    }

    public function outImportTemplate(Request $request, ReportExportService $exports)
    {
        $request->validate(['transaction_type' => ['nullable', 'in:actual_out,transfer']]);
        $transactionType = $request->input('transaction_type', 'actual_out');
        $headers = $transactionType === 'transfer'
            ? A3OutImportService::TRANSFER_HEADERS
            : A3OutImportService::HEADERS;

        return $exports->download(
            $transactionType === 'transfer' ? 'template-a3-transfer' : 'template-a3-barang-keluar',
            array_keys($headers),
            [],
            textColumns: [0, 1, 2],
        );
    }

    public function previewOutImport(A3OutImportRequest $request, A3OutImportService $service)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->preview('out', $request->validated(), $request->file('file'));

        return $queue->result('out', $batch);
    }

    public function showOutImport(Request $request, ImportBatch $batch, A3OutImportService $service)
    {
        if ($response = app(QueuedDomainImportService::class)->pending('out', $batch)) {
            return $response;
        }
        $service->check($batch);

        return $this->outImportPage($request, $batch);
    }

    public function commitOutImport(ImportCommitRequest $request, ImportBatch $batch, A3OutImportService $service)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->commit('out', $batch);

        return $queue->result('out', $batch);
    }

    public function outImportSource(ImportBatch $batch, A3OutImportService $service)
    {
        $service->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    public function scheduleReceiptImport(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'],
            'warehouse' => ['nullable', 'integer', 'exists:warehouses,id']]);
        $date = $request->input('date') ?? now()->format('Y-m-d');

        return $this->scheduleReceiptImportPage($date, request: $request);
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
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->preview('schedule', $request->validated(), $request->file('file'));

        return $queue->result('schedule', $batch);
    }

    public function showScheduleReceiptImport(ImportBatch $batch, A3ScheduleReceiptImportService $service)
    {
        if ($response = app(QueuedDomainImportService::class)->pending('schedule', $batch)) {
            return $response;
        }
        $service->check($batch);

        return $this->scheduleReceiptImportPage($batch->summary['date'], $batch);
    }

    public function commitScheduleReceiptImport(ImportCommitRequest $request, ImportBatch $batch, A3ScheduleReceiptImportService $service)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->commit('schedule', $batch);

        return $queue->result('schedule', $batch);
    }

    public function scheduleReceiptImportSource(ImportBatch $batch, A3ScheduleReceiptImportService $service)
    {
        $service->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    private function scheduleReceiptImportPage(string $date, ?ImportBatch $batch = null, ?Request $request = null)
    {
        $warehouseId = $batch?->summary['warehouse_id'] ?? $this->importWarehouseId($request ?? request());
        $warehouses = Warehouse::where('is_active', true)->orderBy('code')->get();
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', A3ScheduleReceiptImportService::TYPE)
            ->where('user_id', auth()->id())->latest()->limit(10)->get();

        return view('a3-report.import-schedule-receipt', compact('date', 'batch', 'rows', 'history', 'warehouses', 'warehouseId'));
    }

    public function actualReceiptImport(Request $request)
    {
        $request->validate(['date' => ['nullable', 'date_format:Y-m-d'],
            'warehouse' => ['nullable', 'integer', 'exists:warehouses,id']]);
        $date = $request->input('date') ?? now()->format('Y-m-d');

        return $this->actualReceiptImportPage($date, request: $request);
    }

    public function actualReceiptImportTemplate(ReportExportService $exports)
    {
        return $exports->download(
            'template-a3-actual-receipt',
            array_keys(A3ActualReceiptImportService::HEADERS),
            [],
            textColumns: [0, 1, 2, 4, 5],
        );
    }

    public function previewActualReceiptImport(A3ActualReceiptImportRequest $request, A3ActualReceiptImportService $service)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->preview('receipt', $request->validated(), $request->file('file'));

        return $queue->result('receipt', $batch);
    }

    public function showActualReceiptImport(ImportBatch $batch, A3ActualReceiptImportService $service)
    {
        if ($response = app(QueuedDomainImportService::class)->pending('receipt', $batch)) {
            return $response;
        }
        $service->check($batch);

        return $this->actualReceiptImportPage($batch->summary['date'], $batch);
    }

    public function commitActualReceiptImport(ImportCommitRequest $request, ImportBatch $batch, A3ActualReceiptImportService $service)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->commit('receipt', $batch);

        return $queue->result('receipt', $batch);
    }

    public function actualReceiptImportSource(ImportBatch $batch, A3ActualReceiptImportService $service)
    {
        $service->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    private function actualReceiptImportPage(string $date, ?ImportBatch $batch = null, ?Request $request = null)
    {
        $warehouseId = $batch?->summary['warehouse_id'] ?? $this->importWarehouseId($request ?? request());
        $warehouses = Warehouse::where('is_active', true)->orderBy('code')->get();
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', A3ActualReceiptImportService::TYPE)
            ->where('user_id', auth()->id())->latest()->limit(10)->get();

        return view('a3-report.import-actual-receipt', compact('date', 'batch', 'rows', 'history', 'warehouses', 'warehouseId'));
    }

    private function outImportPage(Request $request, ?ImportBatch $batch = null)
    {
        $date = $batch ? $batch->summary['date'] : ($request->input('date') ?? now()->format('Y-m-d'));
        $source = $batch ? $batch->summary['source'] : null;
        $warehouseId = $batch?->summary['warehouse_id'] ?? $this->importWarehouseId($request);
        $transactionType = $batch?->summary['transaction_type'] ?? $request->input('transaction_type', 'actual_out');
        $toWarehouseId = $batch?->summary['to_warehouse_id'] ?? $request->input('to_warehouse');
        $warehouses = Warehouse::where('is_active', true)->orderBy('code')->get();
        $destinationWarehouses = $warehouses;
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', A3OutImportService::TYPE)->where('user_id', auth()->id())->latest()->limit(10)->get();

        return view('a3-report.import-out', compact(
            'date', 'source', 'batch', 'rows', 'history', 'warehouses', 'warehouseId',
            'transactionType', 'toWarehouseId', 'destinationWarehouses',
        ));
    }

    private function importWarehouseId(Request $request): int
    {
        $user = $request->user();
        $warehouseId = $user->warehouseScopeId() ?? ($request->filled('warehouse') ? $request->integer('warehouse') : null);
        if ($user->isWarehouseUser() && $warehouseId === null) {
            abort(403, 'Akun Warehouse belum memiliki gudang.');
        }
        $warehouseId ??= Warehouse::where('is_active', true)->orderBy('code')->value('id');
        if (! $warehouseId || ! Warehouse::where('is_active', true)->whereKey($warehouseId)->exists()) {
            throw ValidationException::withMessages(['warehouse' => 'Pilih gudang aktif untuk import A3.']);
        }

        return (int) $warehouseId;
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

    public function saveTransfer(
        A3WarehouseTransferRequest $request,
        A3Report $a3Report,
        A3ReportService $service,
    ) {
        $service->saveTransfer($a3Report, $request->validated());

        return redirect()->route('a3-report.index', ['period' => $this->periodId($a3Report), ...$this->dateFilters($request)])
            ->with('success', 'Transfer antar-gudang berhasil disimpan.');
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
            $request->only(['date_from', 'date_to', 'filters', 'page', 'per_page', 'warehouse', 'controls']),
            fn ($value) => $value !== null && $value !== '',
        ), 'source' => $request->input('source', 'IMPORT') ?? ''];
    }
}
