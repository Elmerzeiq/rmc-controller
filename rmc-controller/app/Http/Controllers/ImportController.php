<?php

namespace App\Http\Controllers;

use App\Http\Requests\ImportCommitRequest;
use App\Http\Requests\ImportPreviewRequest;
use App\Models\ImportBatch;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportService;
use App\Services\PlanningPeriodService;
use App\Services\QueuedBomImportService;
use App\Services\QueuedSoImportService;
use App\Services\ReportExportService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

abstract class ImportController extends Controller
{
    protected string $type;

    protected function routeKey(): string
    {
        return 'imports.'.strtolower($this->type);
    }

    protected function check(ImportBatch $batch): void
    {
        abort_unless($batch->type === $this->type, 404);
        abort_unless(
            auth()->user()->can('admin') || (int) $batch->user_id === (int) auth()->id(),
            404,
        );
    }

    public function index()
    {
        return view('imports.'.strtolower($this->type).'.index', [
            'type' => $this->type,
            'routeKey' => $this->routeKey(),

        ]);
    }

    public function preview(ImportPreviewRequest $request, ImportService $service)
    {
        $batch = $this->type === 'BOM'
            ? app(QueuedBomImportService::class)->preview($request->file('file'))
            : app(QueuedSoImportService::class)->preview($request->validated(), $request->file('file'));

        return redirect()->route($this->routeKey().'.show', $batch);
    }

    public function show(ImportBatch $batch)
    {
        $this->check($batch);
        if (in_array($batch->status, ['queued', 'processing', 'commit_queued', 'committing', 'chunk_reading', 'chunk_validating', 'chunk_commit'], true)) {
            return view('imports.bom.processing', ['batch' => $batch, 'routeKey' => $this->routeKey()]);
        }
        $batch->load(['user']);
        $rows = $batch
            ->rows()
            ->when(request('status'), fn ($q) => $q->where('status', request('status')))
            ->orderBy('line_number')
            ->paginate(25)
            ->withQueryString();

        $previewHeaders = $batch->headers;
        if ($this->type === 'SO') {
            $firstMonth = $batch->base_month->format('Y-m-d');
            $lastMonth = $batch->end_month->format('Y-m-d');
            $mapping = $batch->header_mapping;
            $previewHeaders = array_filter($previewHeaders, function ($column) use ($mapping, $firstMonth, $lastMonth) {
                $month = $mapping[$column]['month'] ?? null;

                return $month === null || ($month >= $firstMonth && $month <= $lastMonth);
            }, ARRAY_FILTER_USE_KEY);
        }

        return view('imports.'.strtolower($this->type).'.preview', [
            'batch' => $batch,
            'previewHeaders' => $previewHeaders,
            'rows' => $rows,
            'type' => $this->type,
            'routeKey' => $this->routeKey(),
        ]);
    }

    public function commit(ImportCommitRequest $request, ImportBatch $batch, ImportService $service)
    {
        $this->check($batch);
        if ($this->type === 'BOM') {
            $batch = app(QueuedBomImportService::class)->commit($batch);

            return redirect()->route($this->routeKey().'.show', $batch)
                ->with('info', 'Konfirmasi diterima. Penyimpanan BOM siap diproses melalui browser.');
        }
        $batch = app(QueuedSoImportService::class)->commit($batch);

        return redirect()
            ->route($this->routeKey().'.show', $batch)
            ->with(
                'info',
                $this->type === 'BOM'
                    ? 'Master BOM diperbarui untuk seluruh periode. Riwayat tetap tersimpan.'
                    : 'Konfirmasi diterima. Penyimpanan SO siap diproses melalui browser.',
            );
    }

    public function history(Request $request)
    {
        $batches = ImportBatch::with(['user'])
            ->where('type', $this->type)
            ->when(! $request->user()->can('admin'), fn ($q) => $q->where('user_id', $request->user()->id))
            ->when($request->filled('q'), fn ($q) => $q->where('filename', 'like', '%'.$request->q.'%'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('imports.history', ['batches' => $batches, 'type' => $this->type, 'routeKey' => $this->routeKey()]);
    }

    public function reprocess(ImportBatch $batch, ImportService $service)
    {
        $this->check($batch);
        $new = $this->type === 'BOM'
            ? app(QueuedBomImportService::class)->reprocess($batch)
            : app(QueuedSoImportService::class)->reprocess($batch);

        return redirect()
            ->route($this->routeKey().'.show', $new)
            ->with('info', $this->type === 'BOM'
                ? 'Preview baru siap diproses melalui browser. Tinjau hasilnya sebelum commit.'
                : 'Preview baru siap diproses melalui browser. Tinjau hasilnya sebelum commit.');
    }

    public function export(ImportBatch $batch, ReportExportService $exports)
    {
        $this->check($batch);

        return $exports->batch($batch);
    }

    public function source(ImportBatch $batch)
    {
        $this->check($batch);
        abort_unless($batch->stored_path && Storage::disk('local')->exists($batch->stored_path), 404);

        return Storage::disk('local')->download($batch->stored_path, basename($batch->filename));
    }

    public function template(Request $request, PlanningPeriodService $periods, ReportExportService $exports)
    {
        if ($this->type === 'BOM') {
            return $exports->download('template-master-BOM', array_keys(ExcelHeaderMapper::bomInputFields()), []);
        }
        if ($this->type === 'SO' && ! $request->filled('end_month')) {
            $request->merge(['end_month' => $request->input('base_month')]);
        }
        $data = $request->validate([
            'base_month' => 'required|date_format:Y-m',
            'end_month' => 'required|date_format:Y-m|after_or_equal:base_month',
        ]);
        $months = $periods->range($data['base_month'], $data['end_month']);
        $headers = array_keys(constant(ExcelHeaderMapper::class.'::'.$this->type));
        foreach ($months as $m) {
            $headers[] = CarbonImmutable::parse($m)->format('M-y');
        }

        return $exports->download('template-'.$this->type, $headers, []);
    }
}
