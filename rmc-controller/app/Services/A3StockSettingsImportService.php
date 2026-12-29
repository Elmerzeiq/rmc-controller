<?php

namespace App\Services;

use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class A3StockSettingsImportService
{
    public function __construct(
        private WorkbookService $workbook,
        private ExcelHeaderMapper $headers,
        private ImportCalculationService $calculations,
        private ImportValidationService $validation,
        private A3ReportService $reports,
        private AuditLogService $audit,
    ) {}

    public function definition(string $kind): array
    {
        return match ($kind) {
            'beginning' => ['type' => 'A3_BEGINNING', 'label' => 'Beginning', 'field' => 'beginning_stock'],
            'minimum' => ['type' => 'A3_MIN', 'label' => 'MIN / MAX', 'field' => 'minimum_stock'],
            'overuse' => ['type' => 'A3_OVERUSE', 'label' => 'Overuse', 'field' => 'address'],
            default => abort(404),
        };
    }

    public function check(ImportBatch $batch, string $kind): void
    {
        abort_unless($batch->type === $this->definition($kind)['type'] && $batch->mode === 'stock_settings' &&
            (int) $batch->user_id === (int) auth()->id(), 404);
        abort_if($kind === 'overuse' && ! auth()->user()->can('admin'), 403);
        if ($kind === 'beginning') {
            $this->warehouse((int) $batch->summary['warehouse_id']);
        }
    }

    private function warehouse(int $id): Warehouse
    {
        abort_if(auth()->user()?->isWarehouseUser() &&
            (int) auth()->user()->warehouseScopeId() !== $id, 403);

        return Warehouse::where('is_active', true)->findOrFail($id);
    }

    private function context(string $kind, array $data): array
    {
        abort_unless(auth()->user()?->hasPermission('a3.manage'), 403);
        abort_if($kind === 'overuse' && ! auth()->user()->can('admin'), 403);
        abort_if(auth()->user()->isWarehouseUser() && auth()->user()->warehouseScopeId() === null, 403);
        $definition = $this->definition($kind);
        $period = PlanningPeriod::findOrFail($data['period']);
        $source = $data['source'] ?? null;
        $warehouse = $kind === 'beginning' ? $this->warehouse((int) ($data['warehouse_id'] ?? 0)) : null;
        $report = A3Report::whereDate('month', $period->month->format('Y-m-d'))->first();
        if (! $report) {
            throw ValidationException::withMessages(['period' => 'Buka A3 Report bulan ini terlebih dahulu.']);
        }
        $materials = $this->calculations->materialOptions($source)->keyBy('material_key');
        $lines = $report->lines()->with(['report', 'warehouseStocks', 'dailyValues', 'transfers'])
            ->whereIn('material_key', $materials->keys())->get()->keyBy('material_key');
        $previous = $kind === 'beginning' ? A3ReportLine::whereIn('material_key', $materials->keys())
            ->whereHas('report', fn ($q) => $q->where('month', '<', $period->month->format('Y-m-d')))
            ->with(['report', 'warehouseStocks'])->get()
            ->sortByDesc(fn ($line) => $line->report->month->format('Y-m-d'))->unique('material_key')->keyBy('material_key') : collect();
        $future = $kind === 'beginning' ? A3ReportLine::whereIn('material_key', $materials->keys())
            ->whereHas('report', fn ($q) => $q->where('month', '>', $period->month->format('Y-m-d')))
            ->with(['report', 'dailyValues', 'transfers'])->get()
            ->sortBy(fn ($line) => $line->report->month->format('Y-m-d'))->groupBy('material_key') : collect();

        return compact('definition', 'period', 'source', 'warehouse', 'report', 'materials', 'lines', 'previous', 'future');
    }

    private function state(): string
    {
        return hash('sha256', json_encode([
            PlanningState::current()->revision, $this->calculations->revision(),
            A3Report::orderBy('id')->get(['id', 'revision'])->toArray(),
            PlanningPeriod::orderBy('id')->get(['id', 'month'])->toArray(),
        ], JSON_THROW_ON_ERROR));
    }

    public function template(string $kind, array $data): array
    {
        $context = $this->context($kind, $data);
        $month = $context['period']->month->format('Y-m-d');
        $rows = $context['materials']->filter(function ($material, $key) use ($kind, $context, $month) {
            return $context['lines']->has($key) &&
                ! app(MaterialMonthClosingGuard::class)->isMaterialLocked($month, $key, $material['source']) &&
                ($kind !== 'beginning' || ! $context['previous']->get($key)?->warehouseStocks
                    ->contains('warehouse_id', $context['warehouse']->id));
        })->map(function ($material, $key) use ($kind, $context) {
            $line = $context['lines']->get($key);
            $format = fn ($value) => $value === null ? null : str_replace(',', '', ImportCalculationFormula::formatInteger($value));
            if ($kind === 'minimum') {
                return [$material['source'], $material['part_no_erp'], $material['unit'],
                    $format($line->minimum_stock), $format($line->maximum_stock)];
            }
            if ($kind === 'overuse') {
                return [$material['source'], $material['part_no_erp'], $material['unit'], $line->address];
            }
            $value = $line->warehouseStocks->firstWhere('warehouse_id', $context['warehouse']->id)?->beginning_stock;

            return [$material['source'], $material['part_no_erp'], $material['unit'], $format($value)];
        })->values();
        if ($rows->count() > config('rmc.max_rows')) {
            throw ValidationException::withMessages(['source' => 'Material melebihi batas import. Pilih satu SOURCE atau gunakan sebagian material.']);
        }

        $headers = ['SOURCE', 'PART NO ERP', 'UNIT'];
        if ($kind === 'minimum') {
            $headers = [...$headers, 'MIN '.$context['period']->month->format('Y-m'), 'MAX '.$context['period']->month->format('Y-m')];
        } elseif ($kind === 'overuse') {
            $headers[] = 'OVERUSE % '.$context['period']->month->format('Y-m');
        } else {
            $headers[] = 'BEGINNING '.$context['period']->month->format('Y-m');
        }

        return ['headers' => $headers, 'rows' => $rows];
    }

    private function quantity(mixed $value, array &$errors): ?string
    {
        if (is_float($value) && is_finite($value)) {
            $decimal = number_format($value, 6, '.', '');
            $value = (float) $decimal === $value ? $decimal : null;
        }
        $value = is_string($value) || is_int($value) ? str_replace(',', '.', trim((string) $value)) : '';
        if (! preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $value)) {
            $errors[] = 'Gunakan angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.';

            return null;
        }

        $integer = ImportCalculationFormula::roundToInteger($value);
        if (strlen(ltrim($integer, '0')) > 14) {
            $errors[] = 'Nilai setelah pembulatan maksimal 14 digit.';

            return null;
        }

        return bcadd($integer, '0', 6);
    }

    private function percentage(mixed $value, array &$errors): ?string
    {
        $value = is_string($value) || is_int($value) || is_float($value) ? str_replace(',', '.', trim((string) $value)) : '';
        if (! preg_match('/^\d{1,6}(?:\.\d{1,2})?$/D', $value) || bccomp($value, '100000', 2) > 0) {
            $errors[] = 'Batas overuse harus angka dari 0 sampai 100000, maksimal 2 angka desimal.';

            return null;
        }

        return bcadd($value, '0', 2);
    }

    private function before(array $context, string $kind, string $key): ?string
    {
        $line = $context['lines']->get($key);

        return $kind === 'beginning'
            ? $line?->warehouseStocks->firstWhere('warehouse_id', $context['warehouse']->id)?->beginning_stock
            : ($kind === 'overuse' ? $line?->address : $line?->minimum_stock);
    }

    private function errors(array $context, string $kind, array $entry): array
    {
        $key = $entry['material_key'];
        $line = $context['lines']->get($key);
        $errors = [];
        if (! in_array($entry['source'], ['IMPORT', 'LOCAL'], true) ||
            ($context['source'] !== null && $entry['source'] !== $context['source'])) {
            $errors[] = 'SOURCE harus sesuai pilihan import.';
        }
        if (! $context['materials']->has($key) || ! $line) {
            $errors[] = 'PART NO ERP, UNIT, dan SOURCE tidak ditemukan pada material aktif A3. Buka A3 untuk SOURCE ini terlebih dahulu.';

            return $errors;
        }
        if ($kind === 'overuse') {
            if ($entry['value'] !== null && app(MaterialMonthClosingGuard::class)->isMaterialLocked(
                $context['period']->month->format('Y-m-d'), $key, $entry['source'])) {
                $errors[] = 'Material terkait bulan yang sudah ditutup. Buka kembali penutupan terlebih dahulu.';
            }

            return $errors;
        }
        if ($kind === 'minimum') {
            if (($entry['minimum'] ?? null) === null && ($entry['maximum'] ?? null) === null) {
                return $errors;
            }
            if (app(MaterialMonthClosingGuard::class)->isMaterialLocked(
                $context['period']->month->format('Y-m-d'), $key, $entry['source'])) {
                $errors[] = 'Material terkait bulan yang sudah ditutup. Buka kembali penutupan terlebih dahulu.';
            }
            $minimum = $entry['minimum'] ?? $line->minimum_stock;
            $maximum = $entry['maximum'] ?? $line->maximum_stock;
            if ($minimum !== null && $maximum !== null && bccomp($minimum, $maximum, 6) > 0) {
                $errors[] = 'MIN tidak boleh melebihi MAX.';
            }

            return $errors;
        }
        if ($entry['value'] === null) {
            return $errors;
        }
        if (app(MaterialMonthClosingGuard::class)->isMaterialLocked(
            $context['period']->month->format('Y-m-d'), $key, $entry['source'])) {
            $errors[] = 'Material terkait bulan yang sudah ditutup. Buka kembali penutupan terlebih dahulu.';
        }
        if ($context['previous']->get($key)?->warehouseStocks->contains('warehouse_id', $context['warehouse']->id)) {
            $errors[] = 'Beginning mengikuti saldo gudang pada bulan sebelumnya. Ubah bulan sumbernya.';
        } elseif (! $line->warehouseStocks->contains('warehouse_id', $context['warehouse']->id)) {
            $errors[] = 'Buka A3 untuk gudang ini terlebih dahulu.';
        } else {
            $opening = $entry['value'];
            foreach (collect([$line])->concat($context['future']->get($key, collect())) as $monthly) {
                $result = $this->closing($monthly, $context['warehouse']->id, $opening);
                if ($result['error'] !== null) {
                    $errors[] = $result['error'];
                    break;
                }
                $opening = $result['stock'];
            }
        }

        return $errors;
    }

    private function closing(A3ReportLine $line, int $warehouseId, string $opening): array
    {
        $days = [];
        foreach ($line->dailyValues as $value) {
            if ((int) $value->warehouse_id !== $warehouseId || ! in_array($value->type, ['actual_receipt', 'actual_out'], true)) {
                continue;
            }
            $date = $value->date->format('Y-m-d');
            $days[$date][$value->type] = bcadd($days[$date][$value->type] ?? '0', $value->quantity, 6);
        }
        foreach ($line->transfers as $transfer) {
            $date = $transfer->date->format('Y-m-d');
            if ((int) $transfer->from_warehouse_id === $warehouseId) {
                $days[$date]['actual_out'] = bcadd($days[$date]['actual_out'] ?? '0', $transfer->quantity, 6);
            } elseif ((int) $transfer->to_warehouse_id === $warehouseId) {
                $days[$date]['actual_receipt'] = bcadd($days[$date]['actual_receipt'] ?? '0', $transfer->quantity, 6);
            }
        }
        ksort($days);
        foreach ($days as $date => $values) {
            $opening = bcsub(bcadd($opening, $values['actual_receipt'] ?? '0', 6), $values['actual_out'] ?? '0', 6);
            if (bccomp($opening, '0', 6) < 0) {
                return ['stock' => null, 'error' => 'Beginning membuat stok gudang negatif pada '.$date.'.'];
            }
        }

        return ['stock' => $opening, 'error' => null];
    }

    public function preview(string $kind, UploadedFile|string $file, array $data, ?string $filename = null, ?ImportBatch $targetBatch = null): ImportBatch
    {
        $this->definition($kind);
        $path = is_string($file) ? $file : $file->getRealPath();
        $filename ??= is_string($file) ? basename($file) : $file->getClientOriginalName();
        try {
            $book = $this->workbook->readBuffered($path, $targetBatch);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['file' => 'Workbook tidak dapat dibaca. Gunakan file Excel yang valid.']);
        }

        return app(PlanningLockService::class)->masters(function () use ($kind, $book, $data, $path, $filename, $targetBatch) {
            $context = $this->context($kind, $data);
            $expected = ['SOURCE' => 'source', 'PART NO ERP' => 'part_no_erp', 'UNIT' => 'unit'];
            if ($kind === 'minimum') {
                $expected['MIN '.$context['period']->month->format('Y-m')] = 'minimum';
                $expected['MAX '.$context['period']->month->format('Y-m')] = 'maximum';
            } elseif ($kind === 'overuse') {
                $expected['OVERUSE % '.$context['period']->month->format('Y-m')] = 'value';
            } else {
                $expected['BEGINNING '.$context['period']->month->format('Y-m')] = 'value';
            }
            [$mapping, $headerErrors] = $this->headers->fixedColumns($book['headers'], $expected, array_values($expected));
            [$book, $mapping] = $this->workbook->selectColumns($book, $headerErrors, $mapping);
            $errors = [];
            $rows = new ImportRowBuffer;
            $duplicates = [];
            foreach ($book['rows'] as $row) {
                $rowErrors = $row['errors'];
                $entry = ['source' => '', 'part_no_erp' => null, 'unit' => null, 'value' => null,
                    'minimum' => null, 'maximum' => null];
                foreach ($mapping as $field => $index) {
                    $raw = $row['raw'][$index] ?? null;
                    $value = $this->workbook->scalar($raw);
                    if (in_array($field, ['value', 'minimum', 'maximum'], true)) {
                        if ($value !== null && (! is_string($value) || trim($value) !== '')) {
                            $entry[$field] = $kind === 'overuse' ? $this->percentage($value, $rowErrors) : $this->quantity($value, $rowErrors);
                        }
                    } else {
                        if (is_numeric($value) && ! is_array($raw)) {
                            $value = $row['formatted'][$index] ?? $value;
                        }
                        $entry[$field] = $this->validation->text($value, array_search($field, $expected, true),
                            $rowErrors, $field !== 'unit', $field === 'unit' ? 32 : 255);
                    }
                }
                $entry['source'] = strtoupper($entry['source'] ?? '');
                $entry['unit'] = $entry['unit'] === null ? null : strtoupper($entry['unit']);
                $key = $this->calculations->key($entry['part_no_erp'] ?? '', $entry['unit'], $entry['source']);
                $entry['material_key'] = $key;
                $rowErrors = [...$rowErrors, ...$this->errors($context, $kind, $entry)];
                $duplicates[$key] = ($duplicates[$key] ?? 0) + 1;
                $rows[] = ['line_number' => $row['line'], 'raw_values' => $row['raw'], 'normalized_values' => $entry,
                    'errors' => $rowErrors, 'warnings' => [], 'differences' => $kind === 'minimum'
                        ? ['minimum_before' => $context['lines']->get($key)?->minimum_stock,
                            'minimum_after' => $entry['minimum'], 'maximum_before' => $context['lines']->get($key)?->maximum_stock,
                            'maximum_after' => $entry['maximum']]
                        : ['before' => $this->before($context, $kind, $key), 'after' => $entry['value']]];
            }
            $valid = $failed = $skipped = 0;
            foreach ($rows as $bufferIndex => $row) {
                try {
                    if ($duplicates[$row['normalized_values']['material_key']] > 1) {
                        $row['errors'][] = 'Material, UNIT, dan SOURCE berulang. Gunakan satu baris per material.';
                    }
                    $hasValue = $kind === 'minimum'
                        ? $row['normalized_values']['minimum'] !== null || $row['normalized_values']['maximum'] !== null
                        : $row['normalized_values']['value'] !== null;
                    $row['status'] = $row['errors'] ? 'invalid' : (! $hasValue ? 'skipped' : 'valid');
                    $valid += (int) ($row['status'] === 'valid');
                    $failed += (int) ($row['status'] === 'invalid');
                    $skipped += (int) ($row['status'] === 'skipped');
                } finally {
                    $rows[$bufferIndex] = $row;
                }
            }
            unset($row);
            if ($valid === 0) {
                $errors[] = 'Isi minimal satu nilai valid untuk disimpan. Sel kosong dilewati; 0 adalah nilai yang sah.';
            }
            $snapshot = $this->state();
            $stored = 'imports/a3-stock-settings/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (! Storage::disk('local')->put($stored, file_get_contents($path))) {
                throw ValidationException::withMessages(['file' => 'File asli tidak dapat disimpan.']);
            }
            try {
                return DB::transaction(function () use ($kind, $context, $book, $mapping, $rows, $valid, $failed, $skipped, $errors, $snapshot, $stored, $filename, $path, $targetBatch) {
                    $batch = ImportBatch::savePreview([
                        'user_id' => auth()->id(), 'type' => $context['definition']['type'], 'mode' => 'stock_settings',
                        'status' => $errors || $failed ? 'invalid' : 'preview', 'filename' => $filename,
                        'file_hash' => hash_file('sha256', $path), 'stored_path' => $stored,
                        'base_month' => $context['period']->month->format('Y-m-d'), 'end_month' => $context['period']->month->format('Y-m-d'),
                        'planning_revision' => PlanningState::current()->revision,
                        'headers' => $book['headers'], 'header_mapping' => $mapping,
                        'summary' => ['kind' => $kind, 'period' => $context['period']->id, 'report_id' => $context['report']->id,
                            'source' => $context['source'], 'warehouse_id' => $context['warehouse']?->id,
                            'state' => $snapshot, 'errors' => $errors, 'skipped_rows' => $skipped,
                            'ignored_column_count' => $book['ignored_column_count']],
                        'total_rows' => count($rows), 'valid_rows' => $valid, 'failed_rows' => $failed,
                    ], $targetBatch);
                    $batch->storePreviewRows($rows);
                    $this->audit->record('a3.stock_import.preview', $batch, null, ['kind' => $kind, 'valid' => $valid, 'failed' => $failed]);

                    return $batch;
                });
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($stored);
                throw $e;
            }
        });
    }

    public function commit(string $kind, ImportBatch $batch, bool $queued = false): ImportBatch
    {
        return ImportCommitScope::run(fn () => $this->commitActivity($kind, $batch, $queued));
    }

    private function commitActivity(string $kind, ImportBatch $batch, bool $queued): ImportBatch
    {
        $this->check($batch, $kind);

        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($kind, $batch, $queued) {
            PlanningState::lockForUpdate()->findOrFail(1);
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            $this->check($batch, $kind);
            if ($batch->status === 'committed') {
                return $batch;
            }
            A3Report::orderBy('id')->lockForUpdate()->get(['id']);
            if ($batch->status !== ($queued ? 'committing' : 'preview') || $batch->failed_rows || ($batch->summary['errors'] ?? []) ||
                CarbonImmutable::parse($batch->summary['previewed_at'] ?? $batch->created_at)->lt(now()->subMinutes(30)) || ! hash_equals($batch->summary['state'], $this->state())) {
                throw ValidationException::withMessages(['import' => 'Preview tidak valid, kedaluwarsa, atau data berubah. Upload ulang untuk preview terbaru.']);
            }
            $context = $this->context($kind, $batch->summary);
            $rowCount = $batch->rows()->count();
            $validCount = $batch->rows()->where('status', 'valid')->count();
            $entries = $batch->rows()->where('status', 'valid')->select(['id', 'normalized_values'])->lazyById(500)->pluck('normalized_values');
            if ($rowCount !== (int) $batch->total_rows || $validCount !== (int) $batch->valid_rows) {
                throw ValidationException::withMessages(['import' => 'Baris preview tidak lengkap. Upload ulang file.']);
            }
            $changed = 0;
            $writer = new ImportBulkWriter;
            $changes = [];
            $keys = [];
            foreach ($entries as $entry) {
                $errors = $this->errors($context, $kind, $entry);
                if ($errors) {
                    throw ValidationException::withMessages(['import' => $errors]);
                }
                $line = $context['lines']->get($entry['material_key']);
                if ($kind === 'minimum') {
                    $settings = array_filter(['minimum_stock' => $entry['minimum'] ?? null,
                        'maximum_stock' => $entry['maximum'] ?? null], fn ($v) => $v !== null);
                    $settings = array_filter($settings, fn ($v, $f) => $line->{$f} !== $v, ARRAY_FILTER_USE_BOTH);
                    if (! $settings) {
                        continue;
                    }
                } else {
                    if ($entry['value'] === null) {
                        throw ValidationException::withMessages(['import' => 'Nilai preview tidak tersedia.']);
                    }
                    if ($this->before($context, $kind, $entry['material_key']) === $entry['value']) {
                        continue;
                    }
                    $settings = [$context['definition']['field'] => $entry['value']];
                }
                if ($kind === 'beginning') {
                    $stock = $line->warehouseStocks->firstWhere('warehouse_id', $context['warehouse']->id);
                    $before = $stock->attributesToArray();
                    $stock->beginning_stock = $entry['value'];
                    $writer->save($stock, 'a3.warehouse.beginning_stock', $before);
                } else {
                    $before = $line->attributesToArray();
                    $line->fill($settings);
                    $writer->save($line, 'a3.material.settings', $before);
                }
                foreach ($settings as $field => $value) {
                    $changes[] = WorkspaceNotification::a3Change([
                        'part_no_erp' => $line->part_no_erp, 'source' => $entry['source'], 'unit' => $line->unit,
                        'date' => $context['period']->month->format('Y-m-d'),
                        'field' => ['beginning_stock' => 'stok awal', 'minimum_stock' => 'MIN', 'maximum_stock' => 'MAX', 'address' => 'batas overuse (%)'][$field],
                        'before' => $before[$field] ?? null, 'after' => $value,
                    ]);
                }
                $keys[] = $entry['material_key'];
                $changed++;
            }
            $writer->flush();
            if ($changed) {
                if ($kind === 'beginning') {
                    app(A3ImportStockService::class)->refresh($keys, $context['period']->month->format('Y-m-d'),
                        [(int) $context['warehouse']->id], [(int) $context['warehouse']->id], true);
                }
                $context['report']->increment('revision');
                app(WorkspaceNotificationService::class)->a3Changed($context['report'], 'import '.$context['definition']['label'], $changes);
                app(WorkspaceNotificationService::class)->syncLowStock($keys);
            }
            $batch->update(['status' => 'committed', 'committed_at' => now(), 'summary' => [...$batch->summary, 'changed_rows' => $changed]]);
            $this->audit->record('a3.stock_import.commit', $batch, null, ['kind' => $kind, 'changed_rows' => $changed]);

            return $batch->fresh();
        }, 3));
    }
}
