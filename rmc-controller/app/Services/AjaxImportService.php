<?php

namespace App\Services;

use App\Models\ImportBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Reader\Exception;

/** Browser-driven staging. Each step is serialized by the import batch row. */
class AjaxImportService
{
    public const ACTIVE = ['chunk_reading', 'chunk_validating', 'chunk_commit'];

    public function stage(ImportBatch $batch, string $phase, ?string $kind = null): void
    {
        if (! in_array($phase, ['preview', 'commit'], true)) {
            throw new \InvalidArgumentException('Unknown import phase.');
        }
        $batch->update(['status' => $phase === 'preview' ? 'chunk_reading' : 'chunk_commit',
            'summary' => [...$batch->summary, 'ajax' => ['phase' => $phase === 'preview' ? 'reading' : 'commit',
                'kind' => $kind, 'cursor' => 2, 'version' => (int) ($batch->summary['ajax']['version'] ?? -1) + 1, 'read' => $phase === 'commit' ? (int) $batch->total_rows : 0, 'total' => $phase === 'commit' ? (int) $batch->total_rows : null]],
            'failure_message' => null]);
    }

    public function authorize(ImportBatch $batch): void
    {
        abort_unless(auth()->user()?->is_active && (auth()->user()->can('admin') || (int) $batch->user_id === (int) auth()->id()), 404);
        abort_if(! isset($batch->summary['ajax']) && in_array($batch->status, ['queued', 'processing', 'commit_queued', 'committing'], true), 409, 'Batch berasal dari alur lama. Upload ulang file untuk memakai import browser.');
        if (in_array($batch->type, ['BOM', 'SO'], true)) {
            abort_unless(auth()->user()->hasPermission('import.manage'), 403);
        } else {
            $kind = $batch->summary['ajax']['kind'] ?? null;
            abort_unless(is_string($kind), 409, 'Import lama perlu dibuat preview ulang.');
            app(QueuedDomainImportService::class)->check($kind, $batch);
        }
    }

    public function snapshot(ImportBatch $batch): array
    {
        $state = $batch->summary['ajax'] ?? [];
        $terminal = ! in_array($batch->status, self::ACTIVE, true);
        $total = $state['total'] ?? 0;
        $read = $state['read'] ?? 0;

        return ['status' => $batch->status, 'phase' => $state['phase'] ?? $batch->status,
            'version' => (int) ($state['version'] ?? 0), 'done' => $terminal,
            'percent' => $terminal ? 100 : ($total ? min(95, (int) floor($read / $total * 90)) : 0),
            'read' => $read, 'total' => $total, 'valid' => (int) $batch->valid_rows,
            'failed' => (int) $batch->failed_rows];
    }

    public function directory(ImportBatch $batch): string
    {
        return 'imports/chunks/'.$batch->id;
    }

    /** Stale versions return current progress without repeating their writes. */
    public function step(ImportBatch $batch, int $version): array
    {
        $this->authorize($batch);
        $source = $batch->stored_path;
        $result = DB::transaction(function () use ($batch, $version) {
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            $this->authorize($batch);
            $state = $batch->summary['ajax'] ?? [];
            if (! in_array($batch->status, self::ACTIVE, true) || $version !== (int) ($state['version'] ?? 0)) {
                return $this->snapshot($batch);
            }
            if ($state['phase'] === 'reading') {
                try {
                    $this->read($batch, $state);
                } catch (Exception $e) {
                    report($e);
                    throw ValidationException::withMessages(['file' => 'Workbook tidak dapat dibaca. Upload ulang berkas Excel yang valid.']);
                }
            } elseif ($state['phase'] === 'validate') {
                $this->validate($batch, $state);
            } elseif ($state['phase'] === 'commit') {
                $batch->update(['status' => 'committing']);
                match ($batch->type) {
                    'BOM' => app(BomMasterImportService::class)->commit($batch, true),
                    'SO' => app(QueuedSoImportService::class)->commitStored($batch),
                    default => app(QueuedDomainImportService::class)->commitStored($state['kind'], $batch),
                };
            } else {
                abort(409, 'Checkpoint import tidak dikenali.');
            }
            $batch->refresh();
            $batch->update(['summary' => [...$batch->summary, 'ajax' => [...$state, 'version' => $version + 1]]]);

            return $this->snapshot($batch);
        }, 1);
        // Files are disposable; checkpoint and database changes are already durable.
        if ($result['done']) {
            try {
                Storage::disk('local')->deleteDirectory($this->directory($batch));
                if ($source && $source !== $batch->fresh()->stored_path) {
                    Storage::disk('local')->delete($source);
                }
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $result;
    }

    private function read(ImportBatch $batch, array &$state): void
    {
        $path = Storage::disk('local')->path($batch->stored_path);
        $workbook = app(WorkbookService::class);
        if ($batch->type === 'SO' && ! isset($state['sheet'])) {
            $months = app(PlanningPeriodService::class)->range($batch->base_month->format('Y-m-d'), $batch->end_month->format('Y-m-d'));
            $inspection = $workbook->inspectSoSheets($path, $months);
            $state['sheet'] = $batch->summary['queued_input']['sheet_name'] ?? $inspection['recommended'];
            if ($state['sheet'] === null) {
                throw ValidationException::withMessages(['file' => 'Pilih satu sheet SO yang sesuai sebelum import.']);
            }
        }
        $last = null;
        foreach ($workbook->readChunks($path, 500, $state['sheet'] ?? null, $state['cursor'], $state['cursor'] + 499) as $chunk) {
            $last = $chunk;
        }
        if ($last === null) {
            throw ValidationException::withMessages(['file' => 'Workbook tidak memiliki worksheet.']);
        }
        if (! Storage::disk('local')->put($this->directory($batch).'/'.$state['cursor'].'.json', json_encode($last, JSON_THROW_ON_ERROR))) {
            throw new \RuntimeException('Tidak dapat menyimpan staging import.');
        }
        $state['total'] = $last['total_sheet_rows'];
        $state['read'] = min($state['cursor'] + 498, $state['total']);
        $state['cursor'] += 500;
        $state['data_rows'] = ($state['data_rows'] ?? 0) + count($last['rows']);
        $batch->update(['total_rows' => $state['data_rows']]);
        if ($state['read'] >= $state['total']) {
            $state['phase'] = 'validate';
            $batch->update(['status' => 'chunk_validating']);
        }
    }

    private function validate(ImportBatch $batch, array $state): void
    {
        $batch->update(['status' => 'processing']);
        $path = Storage::disk('local')->path($batch->stored_path);
        $workbook = app(WorkbookService::class);
        $workbook->useStaging($path, Storage::disk('local')->path($this->directory($batch)), $state['cursor']);
        try {
            match ($batch->type) {
                'BOM' => app(BomMasterImportService::class)->previewStored($batch),
                'SO' => app(QueuedSoImportService::class)->previewStored($batch),
                default => app(QueuedDomainImportService::class)->previewStored($state['kind'], $batch),
            };
        } finally {
            $workbook->clearStaging();
        }
    }
}
