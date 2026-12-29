<?php

namespace App\Jobs;

use App\Models\ImportBatch;
use App\Models\User;
use App\Services\BomMasterImportService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProcessBomImport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(public int $batchId, public string $phase)
    {
        // A dedicated database connection prevents QUEUE_CONNECTION=sync from blocking uploads.
        $this->onConnection('imports');
        $this->onQueue('imports');
    }

    public function handle(BomMasterImportService $imports): void
    {
        $waiting = $this->phase === 'preview' ? 'queued' : 'commit_queued';
        $running = $this->phase === 'preview' ? 'processing' : 'committing';
        if (! ImportBatch::whereKey($this->batchId)->where('type', 'BOM')->where('status', $waiting)
            ->update(['status' => $running])) {
            return; // Ignore duplicate delivery or a previously completed job.
        }
        $batch = ImportBatch::findOrFail($this->batchId);
        $guard = Auth::guard();
        $previousUser = $guard->user();
        try {
            $user = User::find($batch->user_id);
            if (! $user || ! $user->hasPermission('import.manage')) {
                throw ValidationException::withMessages(['bom' => 'Akun pengunggah tidak lagi memiliki izin import.']);
            }
            $guard->setUser($user);
            if ($this->phase === 'preview') {
                $imports->previewStored($batch);
            } else {
                $imports->commit($batch, true);
            }
        } finally {
            $previousUser ? $guard->setUser($previousUser) : $guard->forgetUser();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $message = $exception instanceof ValidationException
            ? implode(' ', array_merge(...array_values($exception->errors())))
            : 'Import gagal atau melewati batas waktu. Hubungi IT untuk memeriksa log server, lalu lakukan reprocess.';
        ImportBatch::whereKey($this->batchId)->whereIn('status', ['queued', 'processing', 'commit_queued', 'committing'])
            ->update(['status' => 'failed', 'failure_message' => mb_substr($message, 0, 4000)]);
    }
}
