<?php

namespace App\Services;

use App\Models\ImportBatch;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class QueuedBomImportService
{
    public function __construct(private BomMasterImportService $imports) {}

    public function preview(UploadedFile|string $file, ?string $filename = null): ImportBatch
    {
        $batch = $this->imports->stage($file, $filename);
        $this->stage($batch, 'preview');

        return $batch;
    }

    public function commit(ImportBatch $batch): ImportBatch
    {
        $batch = DB::transaction(function () use ($batch) {
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            if ($batch->type !== 'BOM' || $batch->mode !== 'master' || $batch->status !== 'preview'
                || $batch->rows()->where('status', '!=', 'valid')->exists()) {
                throw ValidationException::withMessages(['bom' => 'Batch belum siap dikonfirmasi atau sudah sedang diproses.']);
            }
            app(BomMasterService::class)->assertRevision($batch->bom_revision === null ? null : (int) $batch->bom_revision);
            $batch->update(['status' => 'commit_queued', 'failure_message' => null]);

            return $batch;
        });
        $this->stage($batch, 'commit');

        return $batch;
    }

    public function reprocess(ImportBatch $batch): ImportBatch
    {
        $batch->refresh();
        if (in_array($batch->status, ['queued', 'processing', 'commit_queued', 'committing', 'chunk_reading', 'chunk_validating', 'chunk_commit'], true)) {
            throw ValidationException::withMessages(['bom' => 'Import masih diproses. Tunggu sampai selesai.']);
        }
        if (! $batch->stored_path || ! Storage::disk('local')->exists($batch->stored_path)) {
            throw ValidationException::withMessages(['import' => 'Berkas sumber tidak tersedia. Upload ulang.']);
        }

        return $this->preview(Storage::disk('local')->path($batch->stored_path), $batch->filename);
    }

    private function stage(ImportBatch $batch, string $phase): void
    {
        app(AjaxImportService::class)->stage($batch, $phase);
    }
}
