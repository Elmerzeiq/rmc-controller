<?php

namespace App\Http\Controllers;

use App\Models\ImportBatch;
use App\Services\AjaxImportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class AjaxImportController extends Controller
{
    public function show(ImportBatch $batch, AjaxImportService $imports)
    {
        $imports->authorize($batch);

        return response()->json($imports->snapshot($batch));
    }

    public function step(Request $request, ImportBatch $batch, AjaxImportService $imports)
    {
        $data = $request->validate(['version' => ['required', 'integer', 'min:0']]);
        try {
            return response()->json($imports->step($batch, (int) $data['version']));
        } catch (ValidationException $e) {
            // The failed step has rolled back. Keep its source for a new preview.
            DB::transaction(function () use ($batch, $data, $e) {
                $current = ImportBatch::lockForUpdate()->findOrFail($batch->id);
                if (in_array($current->status, AjaxImportService::ACTIVE, true)
                    && (int) ($current->summary['ajax']['version'] ?? -1) === (int) $data['version']) {
                    $current->update(['status' => 'failed', 'failure_message' => implode(' ', array_merge(...array_values($e->errors())))]);
                }
            });
            if ($batch->fresh()->status === 'failed') {
                try {
                    Storage::disk('local')->deleteDirectory($imports->directory($batch));
                } catch (\Throwable $cleanupError) {
                    report($cleanupError);
                }
            }
            throw $e;
        }
    }
}
