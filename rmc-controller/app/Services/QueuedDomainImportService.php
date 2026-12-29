<?php

namespace App\Services;

use App\Jobs\ProcessDomainImport;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class QueuedDomainImportService
{
    public function definition(string $kind): array
    {
        return match ($kind) {
            'opening' => [ImportCalculationOpeningImportService::class, 'CI_OPENING', 'opening_replace', 'calculation-import.opening', 'calculation-import.opening.create', 'Stok awal Calculation Material'],
            'levels' => [ImportCalculationLevelImportService::class, 'CI_LEVEL', 'target_replace', 'calculation-import.levels', 'calculation-import.create', 'Target level Calculation Material'],
            'out' => [A3OutImportService::class, 'A3_OUT', 'daily_replace', 'a3-report.out-import', 'a3-report.out-import.index', 'Barang keluar / Transfer A3'],
            'schedule' => [A3ScheduleReceiptImportService::class, 'A3_SCHEDULE_RECEIPT', 'daily_replace', 'a3-report.schedule-import', 'a3-report.schedule-import.index', 'Schedule Receipt A3'],
            'receipt' => [A3ActualReceiptImportService::class, 'A3_ACTUAL_RECEIPT', 'daily_create', 'a3-report.actual-receipt-import', 'a3-report.actual-receipt-import.index', 'Actual Receipt A3'],
            'beginning','minimum','overuse' => [A3StockSettingsImportService::class, app(A3StockSettingsImportService::class)->definition($kind)['type'], 'stock_settings', 'a3-report.stock-import', 'a3-report.stock-import.index', app(A3StockSettingsImportService::class)->definition($kind)['label'].' A3'],
            default => abort(404),
        };
    }

    public function authorize(string $kind): void
    {
        abort_unless(auth()->user()?->hasPermission(in_array($kind, ['opening', 'levels'], true) ? 'import.manage' : 'a3.manage'), 403);
        if ($kind === 'overuse') {
            abort_unless(auth()->user()->can('admin'), 403);
        }
    }

    public function check(string $kind, ImportBatch $batch): void
    {
        $this->authorize($kind);
        [$class,$type] = $this->definition($kind);
        abort_unless($batch->type === $type, 404);
        $class === A3StockSettingsImportService::class ? app($class)->check($batch, $kind) : app($class)->check($batch);
    }

    private function parameters(string $kind, ImportBatch $batch): array
    {
        if (isset($batch->summary['queued_input'])) {
            return $batch->summary['queued_input'];
        }
        $summary = $batch->summary;
        $period = $summary['period'] ?? PlanningPeriod::whereDate('month', $batch->base_month)->value('id');

        return ['period' => $period, 'through' => $summary['through'] ?? $period, 'source' => $summary['source'] ?? null,
            'date' => $summary['date'] ?? $batch->base_month?->format('Y-m-d'), 'warehouse_id' => $summary['warehouse_id'] ?? null,
            'transaction_type' => $summary['transaction_type'] ?? 'actual_out', 'to_warehouse_id' => $summary['to_warehouse_id'] ?? null];
    }

    public function preview(string $kind, array $data, UploadedFile|string $file, ?string $filename = null): ImportBatch
    {
        $this->authorize($kind);
        [, $type,$mode] = $this->definition($kind);
        unset($data['file']);
        $path = is_string($file) ? $file : $file->getRealPath();
        $filename ??= is_string($file) ? basename($file) : $file->getClientOriginalName();
        $period = isset($data['period']) ? PlanningPeriod::findOrFail($data['period']) : null;
        $month = $period?->month->format('Y-m-d') ?? CarbonImmutable::parse($data['date'])->startOfMonth()->format('Y-m-d');
        if ($kind === 'out' && ($data['transaction_type'] ?? 'actual_out') === 'transfer') {
            $mode = 'transfer_append';
        }
        $warehouse = $data['warehouse_id'] ?? auth()->user()->warehouseScopeId() ?? Warehouse::where('code', 'UTAMA')->value('id');
        if (! in_array($kind, ['opening', 'levels'], true)) {
            $user = auth()->user();
            abort_if($user->isWarehouseUser() && $user->warehouseScopeId() === null, 403);
            if (in_array($kind, ['beginning', 'out', 'schedule', 'receipt'], true)) {
                abort_if($user->isWarehouseUser() && (int) $user->warehouseScopeId() !== (int) $warehouse, 403);
                Warehouse::where('is_active', true)->findOrFail($warehouse);
                $data['warehouse_id'] = (int) $warehouse;
            }
        }
        $stored = 'imports/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => 'File tidak dapat dibaca.']);
        }
        try {
            if (! Storage::disk('local')->put($stored, $stream)) {
                throw ValidationException::withMessages(['file' => 'File tidak dapat disimpan.']);
            }
            $batch = ImportBatch::create(['user_id' => auth()->id(), 'type' => $type, 'mode' => $mode, 'status' => 'queued',
                'base_month' => $month, 'end_month' => $month, 'filename' => $filename, 'stored_path' => $stored, 'file_hash' => hash_file('sha256', $path),
                'headers' => [], 'header_mapping' => [], 'summary' => ['queued_input' => $data, 'warehouse_id' => $warehouse]]);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($stored);
            throw $e;
        } finally {
            fclose($stream);
        }
        $this->dispatch($kind, $batch, 'preview');

        return $batch;
    }

    public function commit(string $kind, ImportBatch $batch): ImportBatch
    {
        $this->check($kind, $batch);
        $batch = DB::transaction(function () use ($batch) {
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            if ($batch->status !== 'preview' || $batch->failed_rows || ($batch->summary['errors'] ?? []) || $batch->rows()->where('status', 'invalid')->exists()) {
                throw ValidationException::withMessages(['import' => 'Batch belum siap atau sedang diproses.']);
            }
            $batch->update(['status' => 'commit_queued', 'failure_message' => null]);

            return $batch;
        });
        $this->dispatch($kind, $batch, 'commit');

        return $batch;
    }

    public function previewStored(string $kind, ImportBatch $batch): ImportBatch
    {
        $this->authorize($kind);
        [$class] = $this->definition($kind);
        $stored = $batch->stored_path;
        $path = Storage::disk('local')->path($stored);
        $data = $this->parameters($kind, $batch);
        $result = $class === A3StockSettingsImportService::class ? app($class)->preview($kind, $path, $data, $batch->filename, $batch) : app($class)->preview($path, $data, $batch->filename, $batch);
        Storage::disk('local')->delete($stored);

        return $result;
    }

    public function commitStored(string $kind, ImportBatch $batch): ImportBatch
    {
        $this->check($kind, $batch);
        [$class] = $this->definition($kind);

        return $class === A3StockSettingsImportService::class ? app($class)->commit($kind, $batch, true) : app($class)->commit($batch, true);
    }

    public function reprocess(string $kind, ImportBatch $batch): ImportBatch
    {
        $this->check($kind, $batch);
        $batch->refresh();
        if (in_array($batch->status, ['queued', 'processing', 'commit_queued', 'committing'], true)) {
            throw ValidationException::withMessages(['import' => 'Import masih diproses.']);
        }
        if (! $batch->stored_path || ! Storage::disk('local')->exists($batch->stored_path)) {
            throw ValidationException::withMessages(['file' => 'File sumber tidak tersedia. Upload ulang.']);
        }

        return $this->preview($kind, $this->parameters($kind, $batch), Storage::disk('local')->path($batch->stored_path), $batch->filename);
    }

    private function dispatch(string $kind, ImportBatch $batch, string $phase): void
    {
        try {
            Bus::dispatch(new ProcessDomainImport($batch->id, $kind, $phase));
        } catch (Throwable $e) {
            report($e);
            $batch->update(['status' => 'failed', 'failure_message' => 'Tidak dapat masuk antrean. Periksa queue server lalu reprocess.']);
        }
    }

    public function result(string $kind, ImportBatch $batch)
    {
        [,,,$route] = $this->definition($kind);
        $parameters = ['batch' => $batch];
        if (in_array($kind, ['beginning', 'minimum', 'overuse'], true)) {
            $parameters['kind'] = $kind;
        }

        return redirect()->route($route.'.show', $parameters);
    }

    public function pending(string $kind, ImportBatch $batch)
    {
        $this->check($kind, $batch);
        if (! in_array($batch->status, ['queued', 'processing', 'commit_queued', 'committing', 'failed'], true)) {
            return null;
        }
        [,,,$route,$back,$label] = $this->definition($kind);
        $params = ['batch' => $batch];
        $backParams = [];
        if (in_array($kind, ['beginning', 'minimum', 'overuse'], true)) {
            $params['kind'] = $kind;
            $backParams['kind'] = $kind;
        }

        return view('imports.bom.processing', ['batch' => $batch, 'routeKey' => $route, 'statusUrl' => route($route.'.show', $params),
            'backUrl' => route($back, $backParams), 'displayType' => $label, 'reprocessKind' => $kind]);
    }
}
