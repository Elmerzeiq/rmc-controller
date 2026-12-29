<?php

namespace App\Services;

use App\Models\ImportBatch;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ImportProgressService
{
    private int $lastHeartbeat = 0;

    public function heartbeat(): void
    {
        $time = now()->timestamp;
        if ($time - $this->lastHeartbeat < 10) {
            return;
        }
        $this->lastHeartbeat = $time;
        try {
            Cache::put('imports.worker.last_seen_at', $time, 300);
        } catch (Throwable $e) {
            report($e);
        } // Monitoring must not abort an import.
    }

    public function health(): array
    {
        try {
            $seen = Cache::get('imports.worker.last_seen_at');
        } catch (Throwable) {
            $seen = null;
        }

        return ['last_seen_at' => is_numeric($seen) ? (int) $seen : null,
            'recent' => is_numeric($seen) && now()->timestamp - (int) $seen <= 90];
    }

    public function reading(ImportBatch $batch, array $chunk, int $total, int $valid, bool $validationPending = false): void
    {
        $batch->update(['total_rows' => $total, 'valid_rows' => $valid, 'failed_rows' => $validationPending ? 0 : $total - $valid,
            'summary' => [...($batch->summary ?? []), 'progress' => [
                'phase' => 'reading', 'validation_pending' => $validationPending, 'read_sheet_rows' => $chunk['read_sheet_rows'],
                'total_sheet_rows' => $chunk['total_sheet_rows'],
            ]]]);
    }

    public function finalizing(ImportBatch $batch): void
    {
        $batch->update(['summary' => [...($batch->summary ?? []),
            'progress' => [...($batch->summary['progress'] ?? []), 'phase' => 'finalizing']]]);
    }
}
