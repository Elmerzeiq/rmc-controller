<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportCalculationLevelImportRequest;
use App\Http\Requests\ImportCalculationRequest;
use App\Http\Requests\ImportCommitRequest;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Services\AuditLogService;
use App\Services\ImportCalculationFormula;
use App\Services\ImportCalculationLevelImportService;
use App\Services\ImportCalculationService;
use App\Services\MaterialMonthClosingGuard;
use App\Services\PlanningLockService;
use App\Services\QueuedDomainImportService;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;

class ImportCalculationController extends Controller
{
    private function context(Request $request): array
    {
        $request->validate([
            'period' => 'nullable|integer|exists:planning_periods,id', 'q' => 'nullable|string|max:255',
            'page' => 'nullable|integer|min:1', 'export' => 'nullable|boolean',
            'source' => ['nullable', 'string', 'in:IMPORT,LOCAL'],
        ]);
        $periods = PlanningPeriod::orderBy('month')->get();
        $period = $request->filled('period') ? $periods->firstWhere('id', $request->integer('period'))
            : $periods->first(fn ($item) => $item->month->format('Y-m') === now()->format('Y-m')) ?? $periods->first();

        return [$periods, $period, $request->input('source', 'IMPORT')];
    }

    public function index(Request $request, ImportCalculationService $service, ReportExportService $exports)
    {
        $allMonths = ! $request->filled('period') || $request->input('period') === 'all';
        $contextRequest = clone $request;
        if ($allMonths) {
            $contextRequest->merge(['period' => null]);
        }
        [$periods, $period, $source] = $this->context($contextRequest);
        if ($allMonths) {
            $period = $periods->first();
        }
        $warningLevel = PlanningState::calculationWarningLevel();
        $perPage = $this->tablePageSize($request);
        $columns = ImportCalculationService::COLUMNS;
        $monthColumns = ImportCalculationService::MONTH_COLUMNS;
        $projectionPeriods = $period
            ? $periods->filter(fn ($item) => $item->month->gte($period->month))->values()
            : collect([null]);
        // Monthly filters and options use projections across all pages.
        $all = $service->calculateRows(
            $service->materialsForPeriod($period, $request->input('q'), $source),
            $period, $projectionPeriods->last(), $source,
        );
        $filterColumns = [];
        foreach ($columns as $field) {
            // Filter grouped metadata without removing compositions from the calculation.
            $filterColumns[$field] = fn ($row) => $row['metadata'][$field];
        }
        foreach ($projectionPeriods as $projectionPeriod) {
            $month = $projectionPeriod?->month->format('Y-m-d');
            foreach ($monthColumns as $field) {
                $filterColumns[($month ?? 'forecast').':'.$field] = function ($row) use ($month, $field) {
                    $value = $month ? ($row['months'][$month][$field] ?? null) : ($row[$field] ?? null);
                    if ($value === null) {
                        return null;
                    }

                    return match ($field) {
                        'stock_level', 'actual_stock_level' => ImportCalculationFormula::formatTwoDecimals($value),
                        'forecast', 'stock_end' => ImportCalculationFormula::formatInteger($value),
                        default => ImportCalculationFormula::format($value),
                    };
                };
            }
        }
        $allowedMonthFields = [];
        foreach ($periods as $option) {
            foreach ($monthColumns as $field) {
                $allowedMonthFields[] = $option->month->format('Y-m-d').':'.$field;
            }
        }
        ['columnFilters' => $columnFilters, 'columnOptions' => $columnOptions, 'matchingKeys' => $matchingKeys] =
            $this->filterTableColumns(
                $request, $all, $filterColumns,
                fn ($row, $index) => $index, $allowedMonthFields,
            );
        if ($columnFilters) {
            $all = $all->only($matchingKeys)->values();
        }
        $query = array_filter(['period' => $allMonths ? 'all' : $period?->id, 'q' => $request->input('q')], fn ($value) => $value !== null && $value !== '');
        $query['source'] = $source ?? '';
        if ($columnFilters) {
            $query['filters'] = json_encode($columnFilters);
        }
        if ($request->boolean('export')) {

            $headers = array_keys($columns);
            $numberFormats = [7 => '#,##0.######', 9 => '#,##0.00####'];
            foreach ($projectionPeriods as $projectionPeriod) {
                foreach ($monthColumns as $label => $field) {
                    $index = count($headers);
                    $headers[] = $label.' '.($projectionPeriod?->month->format('M-Y') ?? 'BULAN FORECAST');
                    if (in_array($field, ['plan', 'stock_level', 'actual_stock_level'], true)) {
                        $numberFormats[$index] = $field === 'plan' ? '#,##0' : '0.######';
                    }
                }
            }
            $numberFormats[count($headers)] = '#,##0';
            $headers[] = 'JUMLAH FG';
            $headers[] = 'SOURCE';
            $values = $all->map(function ($row) use ($columns, $monthColumns, $projectionPeriods) {
                $values = [];
                foreach ($columns as $field) {
                    $items = $row['metadata'][$field];
                    $values[] = count($items) === 1 ? $items[0] : ($items ? implode(' / ', $items) : null);
                }

                foreach ($projectionPeriods as $projectionPeriod) {
                    $calculation = $projectionPeriod ? $row['months'][$projectionPeriod->month->format('Y-m-d')] : $row;
                    foreach ($monthColumns as $field) {
                        $values[] = $calculation[$field];
                    }
                }

                return [...$values, $row['fg_count'], $row['source']];
            });

            return $exports->download('calculation-material-'.strtolower($source ?? 'all').($period ? '-'.$period->month->format('Y-m') : ''),
                $headers, $values, [7, 9, ...range(count($columns), count($headers) - 2)], $numberFormats);
        }
        $page = $request->integer('page', 1);
        $rows = new LengthAwarePaginator($all->forPage($page, $perPage)->values(), $all->count(), $perPage, $page,
            ['path' => $request->url(), 'query' => [...$query, 'per_page' => $perPage]]);

        $poChanges = $service->poChanges($rows);

        return view('calculation-import.index', compact('rows', 'columns', 'periods', 'period', 'query', 'monthColumns', 'projectionPeriods', 'source', 'columnOptions', 'columnFilters', 'allMonths', 'warningLevel', 'poChanges'));
    }

    public function saveWarningLevel(Request $request)
    {
        $value = $request->input('warning_level');
        if (is_string($value)) {
            $request->merge(['warning_level' => str_replace(',', '.', trim($value))]);
        }
        $data = $request->validate([
            'warning_level' => ['required', 'numeric', 'min:0', 'max:100000', 'regex:/^\d{1,6}(?:\.\d{1,6})?$/D'],
        ], ['warning_level.regex' => 'Isi angka tanpa pemisah ribuan, maksimal 6 desimal.']);
        app(PlanningLockService::class)->masters(function () use ($data) {
            $state = PlanningState::whereKey(1)->lockForUpdate()->firstOrFail();
            $before = $state->calculation_warning_level;
            $value = bcadd((string) $data['warning_level'], '0', 6);
            if ($before !== null && bccomp($before, $value, 6) === 0) {
                return;
            }
            $state->calculation_warning_level = $value;
            $state->save();
            app(AuditLogService::class)->record('calculation.warning_level.updated', $state,
                ['warning_level' => $before], ['warning_level' => $value]);
        });

        return back()->with('success', 'Batas peringatan Level Stock berhasil disimpan.');
    }

    public function create(Request $request, ImportCalculationLevelImportService $imports)
    {
        return $this->levelImportPage($request, $imports);
    }

    public function levelTemplate(Request $request, ImportCalculationLevelImportService $imports, ReportExportService $exports)
    {
        [, $period, $source] = $this->context($request);
        $request->validate(['through' => ['required', 'integer', 'exists:planning_periods,id']]);
        abort_unless($period, 422, 'Tambahkan bulan forecast melalui SO terlebih dahulu.');
        $periods = $imports->periods($period, PlanningPeriod::findOrFail($request->integer('through')));
        $template = $imports->template($periods, $source);
        $numeric = range(3, count($template['headers']) - 1);

        return $exports->download('template-level-stok', $template['headers'], $template['rows'],
            $numeric, array_fill_keys($numeric, '0.######'), [0, 1, 2]);
    }

    public function previewLevels(ImportCalculationLevelImportRequest $request, ImportCalculationLevelImportService $imports)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->preview('levels', $request->validated(), $request->file('file'));

        return $queue->result('levels', $batch);
    }

    public function showLevels(Request $request, ImportBatch $batch, ImportCalculationLevelImportService $imports)
    {
        if ($response = app(QueuedDomainImportService::class)->pending('levels', $batch)) {
            return $response;
        }
        $imports->check($batch);

        return $this->levelImportPage($request, $imports, $batch);
    }

    public function commitLevels(ImportCommitRequest $request, ImportBatch $batch, ImportCalculationLevelImportService $imports)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->commit('levels', $batch);

        return $queue->result('levels', $batch);
    }

    public function levelSource(ImportBatch $batch, ImportCalculationLevelImportService $imports)
    {
        $imports->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    private function levelImportPage(Request $request, ImportCalculationLevelImportService $imports, ?ImportBatch $batch = null)
    {
        if ($batch) {
            $request->validate(['page' => 'nullable|integer|min:1']);
            $periods = PlanningPeriod::orderBy('month')->get();
            $period = $periods->firstWhere('id', $batch->summary['period']);
            $through = $periods->firstWhere('id', $batch->summary['through']);
            $source = $batch->summary['source'];
            $months = $batch->summary['months'];
        } else {
            [$periods, $period, $source] = $this->context($request);
            $request->validate(['through' => 'nullable|integer|exists:planning_periods,id']);
            $through = $request->filled('through') ? $periods->firstWhere('id', $request->integer('through'))
                : ($period ? $periods->filter(fn ($item) => $item->month->gte($period->month))->take(3)->last() : null);
            $months = $period && $through
                ? $imports->periods($period, $through)->map(fn ($item) => $item->month->format('Y-m-d'))->all() : [];
        }
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', ImportCalculationLevelImportService::TYPE)
            ->where('user_id', auth()->id())->latest()->limit(10)->get();

        return view('calculation-import.create', compact('periods', 'period', 'through', 'source', 'months', 'batch', 'rows', 'history'));
    }

    public function edit(Request $request, string $key, ImportCalculationService $service, MaterialMonthClosingGuard $closing)
    {
        [, $period, $source] = $this->context($request);
        abort_unless($period, 404);
        $planning = PlanningState::current();
        $revision = $service->revision();
        $material = $service->materialsForPeriod($period, null, $source)->firstWhere('material_key', $key);
        abort_unless($material, 404);
        $row = $service->calculateRows(collect([$material]), $period, source: $source)->first();
        $locked = $closing->isMaterialLocked($period->month->format('Y-m-d'), $key, $row['source']);

        return view('calculation-import.edit', compact('period', 'source', 'row', 'planning', 'revision', 'locked'));
    }

    public function store(ImportCalculationRequest $request, ImportCalculationService $service)
    {
        $request->validate(['opening_stock' => 'missing']);
        $data = $request->validated();
        $erp = $service->save($data);

        return redirect()->route('calculation-import.index', [
            'period' => $data['period'], 'source' => $request->input('source', 'IMPORT') ?? '', 'q' => $erp,
        ])->with('success', 'Target level stok berhasil disimpan.');
    }
}
