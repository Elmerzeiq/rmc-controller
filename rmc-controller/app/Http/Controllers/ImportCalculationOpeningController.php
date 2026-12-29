<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportCalculationOpeningImportRequest;
use App\Http\Requests\ImportCommitRequest;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Services\ImportCalculationOpeningImportService;
use App\Services\QueuedDomainImportService;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ImportCalculationOpeningController extends Controller
{
    protected function context(Request $request): array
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

    public function create(Request $request, ImportCalculationOpeningImportService $imports)
    {
        return $this->openingImportPage($request, $imports);
    }

    public function openingTemplate(Request $request, ImportCalculationOpeningImportService $imports, ReportExportService $exports)
    {
        [, $period, $source] = $this->context($request);
        abort_unless($period, 422, 'Tambahkan bulan forecast melalui SO terlebih dahulu.');
        $periods = $imports->periods($period, $period);
        $template = $imports->template($periods, $source);

        return $exports->download('template-stok-awal', $template['headers'], $template['rows'],
            [], [], [0, 1, 2, 3]);
    }

    public function previewOpening(ImportCalculationOpeningImportRequest $request, ImportCalculationOpeningImportService $imports)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->preview('opening', [...$request->validated(), 'through' => $request->integer('period')], $request->file('file'));

        return $queue->result('opening', $batch);
    }

    public function showOpening(Request $request, ImportBatch $batch, ImportCalculationOpeningImportService $imports)
    {
        if ($response = app(QueuedDomainImportService::class)->pending('opening', $batch)) {
            return $response;
        }
        $imports->check($batch);

        return $this->openingImportPage($request, $imports, $batch);
    }

    public function commitOpening(ImportCommitRequest $request, ImportBatch $batch, ImportCalculationOpeningImportService $imports)
    {
        $queue = app(QueuedDomainImportService::class);
        $batch = $queue->commit('opening', $batch);

        return $queue->result('opening', $batch);
    }

    public function openingSource(ImportBatch $batch, ImportCalculationOpeningImportService $imports)
    {
        $imports->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    private function openingImportPage(Request $request, ImportCalculationOpeningImportService $imports, ?ImportBatch $batch = null)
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
            $through = $period;
            $months = $period && $through
                ? $imports->periods($period, $through)->map(fn ($item) => $item->month->format('Y-m-d'))->all() : [];
        }
        $rows = $batch?->rows()->orderBy('line_number')->paginate(50);
        $history = ImportBatch::where('type', ImportCalculationOpeningImportService::TYPE)
            ->where('user_id', auth()->id())->latest()->limit(10)->get();

        return view('calculation-import.opening', compact('periods', 'period', 'through', 'source', 'months', 'batch', 'rows', 'history'));
    }
}
