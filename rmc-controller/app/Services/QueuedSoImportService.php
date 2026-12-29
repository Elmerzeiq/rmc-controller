<?php

namespace App\Services;

use App\Jobs\ProcessSoImport;
use App\Models\ImportBatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class QueuedSoImportService
{
    public function preview(array $data, UploadedFile|string $file, ?string $filename = null): ImportBatch
    {
        unset($data['file']);
        $months = app(PlanningPeriodService::class)->range($data['base_month'], $data['end_month'] ?? $data['base_month']);
        $path = is_string($file) ? $file : $file->getRealPath();
        $filename ??= is_string($file) ? basename($file) : $file->getClientOriginalName();
        $stored = 'imports/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => 'File tidak dapat dibaca.']);
        }
        try {
            if (! Storage::disk('local')->put($stored, $stream)) {
                throw ValidationException::withMessages(['file' => 'File tidak dapat disimpan.']);
            }
            $batch = ImportBatch::create(['user_id' => auth()->id(), 'type' => 'SO', 'mode' => $data['mode'], 'status' => 'queued',
                'base_month' => $months[0], 'end_month' => end($months), 'filename' => $filename, 'stored_path' => $stored,
                'file_hash' => hash_file('sha256', $path), 'headers' => [], 'header_mapping' => [], 'summary' => ['queued_input' => $data]]);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($stored);
            throw $e;
        } finally {
            fclose($stream);
        }
        $this->dispatch($batch, 'preview');

        return $batch;
    }

    public function previewStored(ImportBatch $batch): ImportBatch
    {
        $stored = $batch->stored_path;
        $result = app(ImportService::class)->preview('SO', $batch->summary['queued_input'], Storage::disk('local')->path($stored), $batch->filename, $batch);
        Storage::disk('local')->delete($stored);

        return $result;
    }

    public function commit(ImportBatch $batch): ImportBatch
    {
        $batch = DB::transaction(function () use ($batch) {
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            if ($batch->type !== 'SO' || $batch->status !== 'preview' || $batch->rows()->where('status', '!=', 'valid')->exists()) {
                throw ValidationException::withMessages(['import' => 'Batch belum siap atau sudah sedang diproses.']);
            }
            $batch->update(['status' => 'commit_queued', 'failure_message' => null]);

            return $batch;
        });
        $this->dispatch($batch, 'commit');

        return $batch;
    }

    public function commitStored(ImportBatch $batch): ImportBatch
    {
        return app(ImportService::class)->commit($batch, true);
    }

    public function reprocess(ImportBatch $batch): ImportBatch
    {
        $batch->refresh();
        if (in_array($batch->status, ['queued', 'processing', 'commit_queued', 'committing'], true)) {
            throw ValidationException::withMessages(['import' => 'Import masih diproses.']);
        }
        if (! $batch->stored_path || ! Storage::disk('local')->exists($batch->stored_path)) {
            throw ValidationException::withMessages(['file' => 'File sumber tidak tersedia. Upload ulang.']);
        }
        $mode = $batch->mode;
        if ($mode === 'new' || ($batch->committed_at && $mode === 'continue')) {
            $mode = 'upsert';
        }
        $sheet = $batch->summary['sheet_name'] ?? $batch->summary['queued_input']['sheet_name'] ?? null;
        if ($sheet === null) {
            $months = app(PlanningPeriodService::class)->range($batch->base_month->format('Y-m-d'), $batch->end_month->format('Y-m-d'));
            $sheet = app(WorkbookService::class)->inspectSoSheets(Storage::disk('local')->path($batch->stored_path), $months)['sheets'][0]['name'];
        }

        return $this->preview(['mode' => $mode, 'base_month' => $batch->base_month->format('Y-m-d'),
            'end_month' => $batch->end_month->format('Y-m-d'), 'sheet_name' => $sheet,
            'allow_duplicate' => (bool) $batch->committed_at || ($batch->summary['allow_duplicate'] ?? false)],
            Storage::disk('local')->path($batch->stored_path), $batch->filename);
    }

    private function dispatch(ImportBatch $batch, string $phase): void
    {
        try {
            Bus::dispatch(new ProcessSoImport($batch->id, $phase));
        } catch (Throwable $e) {
            report($e);
            $batch->update(['status' => 'failed', 'failure_message' => 'Tidak dapat masuk antrean. Periksa queue server lalu reprocess.']);
        }
    }
}
