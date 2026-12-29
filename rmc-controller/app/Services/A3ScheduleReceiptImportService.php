<?php

namespace App\Services;

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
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

class A3ScheduleReceiptImportService
{
    public const TYPE = 'A3_SCHEDULE_RECEIPT';

    public const HEADERS = [
        'SOURCE' => 'source', 'PART NO ERP' => 'part_no_erp', 'UNIT' => 'unit',
        'QTY SCHEDULE RECEIPT' => 'quantity',
        'NO INVOICE' => 'reference', 'KETERANGAN' => 'notes',
    ];

    public function __construct(
        private WorkbookService $workbook,
        private ExcelHeaderMapper $headers,
        private ImportCalculationService $calculations,
        private ImportValidationService $validation,
        private AuditLogService $audit,
    ) {}

    public function check(ImportBatch $batch): void
    {
        abort_unless($batch->type === self::TYPE && $batch->mode === 'daily_replace' &&
            ((int) $batch->user_id === (int) auth()->id() || auth()->user()?->can('admin')), 404);
    }

    private function state(): string
    {
        return hash('sha256', json_encode([
            (int) PlanningState::current()->revision,
            A3Report::orderBy('id')->get(['id', 'revision'])->toArray(),
        ], JSON_THROW_ON_ERROR));
    }

    private function quantity(mixed $value, array &$errors): ?string
    {
        if (is_float($value) && is_finite($value)) {
            $decimal = number_format($value, 6, '.', '');
            $value = (float) $decimal === $value ? $decimal : null;
        }
        $value = is_scalar($value) ? str_replace(',', '.', trim((string) $value)) : '';
        if (! preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $value)) {
            $errors[] = 'QTY SCHEDULE RECEIPT harus angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.';

            return null;
        }

        $integer = ImportCalculationFormula::roundToInteger($value);
        if (strlen(ltrim($integer, '0')) > 14) {
            $errors[] = 'QTY SCHEDULE RECEIPT setelah pembulatan maksimal 14 digit.';

            return null;
        }

        return bcadd($integer, '0', 6);
    }

    public function preview(UploadedFile|string $file, array $data, ?string $filename = null, ?ImportBatch $targetBatch = null): ImportBatch
    {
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

        return app(PlanningLockService::class)->masters(function () use ($book, $path, $data, $filename, $targetBatch) {
            [$mapping, $headerErrors] = $this->headers->fixedColumns($book['headers'], self::HEADERS, [
                'part_no_erp', 'unit', 'quantity', 'reference',
            ]);
            [$book, $mapping] = $this->workbook->selectColumns($book, $headerErrors, $mapping);

            $date = $data['date'];
            $warehouseId = (int) ($data['warehouse_id'] ?? auth()->user()?->warehouseScopeId()
                ?? Warehouse::where('code', 'UTAMA')->value('id'));
            $warehouse = Warehouse::where('is_active', true)->findOrFail($warehouseId);
            if (auth()->user()?->isWarehouseUser() && (int) auth()->user()->warehouseScopeId() !== $warehouseId) {
                abort(403);
            }
            $month = substr($date, 0, 7);
            $period = PlanningPeriod::where('month', $month.'-01')->first();
            $report = A3Report::where('month', $month.'-01')->first();
            if (! $period || ! $report) {
                throw ValidationException::withMessages([
                    'date' => 'Buka A3 Report untuk bulan ini terlebih dahulu agar material aktif tersedia.',
                ]);
            }
            if (A3Holiday::whereDate('date', $date)->exists()) {
                throw ValidationException::withMessages(['date' => 'Pilih tanggal yang bukan hari libur tambahan A3. Sabtu dan Minggu diperbolehkan.']);
            }
            $snapshot = $this->state();
            $materials = $this->calculations->materialOptions(null)->keyBy('material_key');
            $materialsByIdentity = $materials->groupBy(fn ($material) => json_encode(
                [$material['part_no_erp'], $material['unit']],
                JSON_THROW_ON_ERROR,
            ));
            $lines = $report->lines()->with('dailyValues')->get()->keyBy('material_key');
            $rows = new ImportRowBuffer;
            $keys = [];
            foreach ($book['rows'] as $row) {
                $rowErrors = $row['errors'];
                $values = [];
                foreach ($mapping as $field => $index) {
                    $raw = $row['raw'][$index] ?? null;
                    $value = $this->workbook->scalar($raw);
                    if ($field !== 'quantity' && is_numeric($value) && ! is_array($raw)) {
                        $value = $row['formatted'][$index] ?? $value;
                    }
                    if ($field === 'quantity') {
                        $values[$field] = $this->quantity($value, $rowErrors);
                    } else {
                        $values[$field] = $this->validation->text(
                            $value,
                            array_search($field, self::HEADERS, true),
                            $rowErrors,
                            in_array($field, ['part_no_erp', 'reference'], true),
                            match ($field) {
                                'unit' => 32, 'source' => 10, 'reference' => 100, 'notes' => 2000, default => 255,
                            },
                        );
                    }
                }
                if (! array_key_exists('quantity', $values)) {
                    $values['quantity'] = $this->quantity(null, $rowErrors);
                }
                $values['date'] = $date;
                $values['warehouse_id'] = $warehouseId;
                $values['reference'] ??= null;
                $values['unit'] = isset($values['unit']) ? strtoupper($values['unit']) : null;
                $requestedSource = isset($values['source']) ? strtoupper($values['source']) : null;
                if ($requestedSource !== null && ! in_array($requestedSource, ['LOCAL', 'IMPORT'], true)) {
                    $rowErrors[] = 'SOURCE harus LOCAL atau IMPORT.';
                }
                $identity = json_encode([$values['part_no_erp'] ?? '', $values['unit']], JSON_THROW_ON_ERROR);
                $candidates = $materialsByIdentity->get($identity, collect());
                $matches = $requestedSource === null
                    ? $candidates
                    : $candidates->filter(fn ($material) => $material['source'] === $requestedSource);
                if ($matches->count() === 1) {
                    $material = $matches->first();
                    $values['source'] = $material['source'];
                    $key = $material['material_key'];
                } else {
                    $values['source'] = $requestedSource ?? '';
                    $key = $this->calculations->key($values['part_no_erp'] ?? '', $values['unit'], $values['source']);
                    if ($matches->isEmpty()) {
                        $rowErrors[] = 'Kombinasi PART NO ERP, UNIT, dan SOURCE tidak ditemukan pada BOM aktif.';
                    } else {
                        $rowErrors[] = 'PART NO ERP dan UNIT cocok dengan lebih dari satu SOURCE. Isi SOURCE pada baris ini untuk memperjelas.';
                    }
                }
                $values['material_key'] = $key;
                $line = $lines->get($key);
                if (! $line && $matches->count() < 2) {
                    $rowErrors[] = 'Material belum tersedia pada A3 bulan ini. Buka A3 dengan SOURCE yang sesuai terlebih dahulu.';
                }
                $values['line_id'] = $line?->id;
                $duplicateKey = $date.'|'.$key;
                $keys[$duplicateKey] = ($keys[$duplicateKey] ?? 0) + 1;
                $rows[] = [
                    'line_number' => $row['line'], 'raw_values' => $row['raw'],
                    'normalized_values' => $values, 'errors' => $rowErrors, 'warnings' => [],
                    'differences' => ['before' => '0.000000', 'after' => $values['quantity'] ?? null],
                ];
            }
            $materialKeys = collect($rows->column('normalized_values.material_key'))->unique()->values();
            $invoices = collect($rows->column('normalized_values.reference'))->filter()->unique()->values();
            $existingByInvoice = A3DailyValue::query()
                ->where('type', 'schedule_receipt')
                ->where('warehouse_id', $warehouseId)
                ->whereIn('reference', $invoices)
                ->whereHas('line', fn ($query) => $query->whereIn('material_key', $materialKeys))
                ->with('line')
                ->get()
                ->groupBy(fn ($value) => json_encode(
                    [$value->line->material_key, $value->reference],
                    JSON_THROW_ON_ERROR,
                ));
            foreach ($rows as $bufferIndex => $row) {
                try {
                    $values = &$row['normalized_values'];
                    $line = $lines->get($values['material_key']);
                    $invoiceKey = json_encode([$values['material_key'], $values['reference']], JSON_THROW_ON_ERROR);
                    $invoiceValues = $existingByInvoice->get($invoiceKey, collect());
                    $target = $line?->dailyValues->first(fn ($value) => $value->type === 'schedule_receipt' &&
                        (int) $value->warehouse_id === $warehouseId &&
                        $value->date->format('Y-m-d') === $date);
                    $existing = $invoiceValues->count() === 1 ? $invoiceValues->first() : null;
                    if ($invoiceValues->count() > 1) {
                        $row['errors'][] = 'NO INVOICE ini sudah memiliki lebih dari satu Schedule Receipt untuk material tersebut. Periksa data A3 sebelum import.';
                    }
                    if ($target && $existing && $target->id !== $existing->id) {
                        $row['errors'][] = 'Tanggal tujuan sudah memiliki Schedule Receipt dengan NO INVOICE lain.';
                    } elseif ($target && ! $existing && $target->reference !== $values['reference']) {
                        $row['errors'][] = 'Tanggal tujuan sudah memiliki Schedule Receipt dengan NO INVOICE lain.';
                    }
                    $old = $existing ?? $target;
                    $closingGuard = app(MaterialMonthClosingGuard::class);
                    if ($closingGuard->isMaterialLocked($month.'-01', $values['material_key'], $values['source'] ?? null)
                        || ($old && $closingGuard->isMaterialLocked(
                            $old->date->copy()->startOfMonth()->format('Y-m-d'), $old->line->material_key,
                            $closingGuard->sourceForMaterial($old->line->part_no_erp, $old->line->unit, $old->line->material_key),
                        ))) {
                        $row['errors'][] = 'Bulan asal atau tujuan terkait penutupan. Buka kembali bulan tersebut sebelum mengubah jadwal.';
                    }
                    $values['existing_value_id'] = $old?->id;
                    $values['previous_date'] = $old?->date->format('Y-m-d');
                    $values['notes'] = $values['notes'] ?? $old?->notes;
                    $row['differences'] = [
                        'before' => $old?->quantity ?? '0.000000',
                        'after' => $values['quantity'] ?? null,
                        'from_date' => $old && $old->date->format('Y-m-d') !== $date ? $old->date->format('Y-m-d') : null,
                    ];
                    unset($values);
                } finally {
                    $rows[$bufferIndex] = $row;
                }
            }
            unset($row);
            foreach ($rows as $bufferIndex => $row) {
                try {
                    $values = $row['normalized_values'];
                    if ($keys[$values['date'].'|'.$values['material_key']] > 1) {
                        $row['errors'][] = 'Material, UNIT, dan SOURCE berulang. Gabungkan total harian menjadi satu baris.';
                    }
                } finally {
                    $rows[$bufferIndex] = $row;
                }
            }
            unset($row);
            $valid = 0;
            foreach ($rows as $bufferIndex => $row) {
                try {
                    $row['status'] = $row['errors'] ? 'invalid' : 'valid';
                    $valid += (int) ! $row['errors'];
                } finally {
                    $rows[$bufferIndex] = $row;
                }
            }
            unset($row);

            $stored = 'imports/a3-schedule-receipt/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (! Storage::disk('local')->put($stored, file_get_contents($path))) {
                throw ValidationException::withMessages(['file' => 'File asli tidak dapat disimpan.']);
            }
            try {
                return DB::transaction(function () use ($report, $date, $month, $warehouseId, $filename, $path, $stored, $book, $mapping, $rows, $valid, $snapshot, $targetBatch) {
                    $batch = ImportBatch::savePreview([
                        'user_id' => auth()->id(), 'type' => self::TYPE, 'mode' => 'daily_replace',
                        'status' => $valid !== count($rows) ? 'invalid' : 'preview',
                        'filename' => $filename, 'file_hash' => hash_file('sha256', $path), 'stored_path' => $stored,
                        'base_month' => $month.'-01', 'end_month' => $month.'-01',
                        'planning_revision' => PlanningState::current()->revision,
                        'headers' => $book['headers'], 'header_mapping' => $mapping,
                        'summary' => ['date' => $date, 'month' => $month, 'warehouse_id' => $warehouseId, 'report_id' => $report->id,
                            'state' => $snapshot, 'ignored_column_count' => $book['ignored_column_count']],
                        'total_rows' => count($rows), 'valid_rows' => $valid, 'failed_rows' => count($rows) - $valid,
                    ], $targetBatch);
                    $batch->storePreviewRows($rows);
                    $this->audit->record('a3.schedule_receipt_import.preview', $batch, null, [
                        'date' => $date, 'valid' => $valid, 'failed' => count($rows) - $valid,
                    ]);

                    return $batch;
                });
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($stored);
                throw $e;
            }
        });
    }

    public function commit(ImportBatch $batch, bool $queued = false): ImportBatch
    {
        return ImportCommitScope::run(fn () => $this->commitActivity($batch, $queued));
    }

    private function commitActivity(ImportBatch $batch, bool $queued): ImportBatch
    {
        $this->check($batch);

        return app(PlanningLockService::class)->masters(fn () => WorkspaceNotificationService::batchImportChanges(fn () => DB::transaction(function () use ($batch, $queued) {
            PlanningState::lockForUpdate()->findOrFail(1);
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            $this->check($batch);
            if ($batch->status === 'committed') {
                return $batch;
            }
            A3Report::orderBy('id')->lockForUpdate()->get(['id']);
            if ($batch->status !== ($queued ? 'committing' : 'preview') || $batch->failed_rows || ($batch->summary['errors'] ?? []) ||
                CarbonImmutable::parse($batch->summary['previewed_at'] ?? $batch->created_at)->lt(now()->subMinutes(30)) || ! hash_equals($batch->summary['state'], $this->state())) {
                throw ValidationException::withMessages([
                    'import' => 'Preview tidak valid, kedaluwarsa, atau data A3/BOM berubah. Upload ulang untuk preview terbaru.',
                ]);
            }
            $date = $batch->summary['date'];
            $warehouseId = (int) $batch->summary['warehouse_id'];
            $warehouse = Warehouse::where('is_active', true)->findOrFail($warehouseId);
            if (auth()->user()?->isWarehouseUser() && (int) auth()->user()->warehouseScopeId() !== $warehouseId) {
                abort(403);
            }
            $month = $batch->summary['month'];
            $report = A3Report::where('id', $batch->summary['report_id'])->where('month', $month.'-01')->firstOrFail();
            $period = PlanningPeriod::where('month', $month.'-01')->firstOrFail();
            $materials = $this->calculations->materialOptions(null)->keyBy('material_key');
            $lines = $report->lines()->with('dailyValues')->get()->keyBy('material_key');
            $entries = $batch->rows()->select(['id', 'normalized_values'])->lazyById(500)->pluck('normalized_values')->all();
            if (count($entries) !== (int) $batch->total_rows) {
                throw ValidationException::withMessages(['import' => 'Baris preview tidak lengkap. Upload ulang untuk membuat preview baru.']);
            }

            $writer = new ImportBulkWriter;
            $holiday = A3Holiday::whereDate('date', $date)->exists();
            $existingValues = A3DailyValue::with('line')->whereIn('id', array_filter(array_column($entries, 'existing_value_id')))
                ->lockForUpdate()->get()->keyBy('id');
            $changedReports = [];
            $notificationChanges = [];
            foreach ($entries as $entry) {
                $line = $lines->get($entry['material_key']);
                if (! $materials->has($entry['material_key']) || ! $line ||
                    (int) $line->id !== (int) $entry['line_id'] ||
                    $entry['date'] !== $date ||
                    $holiday) {
                    throw ValidationException::withMessages([
                        'import' => 'Material atau kalender berubah sejak preview dibuat. Upload ulang untuk preview terbaru.',
                    ]);
                }
                $value = null;
                $beforeReportId = null;
                if ($entry['existing_value_id'] !== null) {
                    $value = $existingValues->get($entry['existing_value_id']);
                    if (! $value || $value->line->material_key !== $entry['material_key'] ||
                        (int) $value->warehouse_id !== $warehouseId ||
                        $value->reference !== $entry['reference'] ||
                        $value->date->format('Y-m-d') !== $entry['previous_date']) {
                        throw ValidationException::withMessages([
                            'import' => 'Jadwal invoice berubah sejak preview dibuat. Upload ulang untuk preview terbaru.',
                        ]);
                    }
                    $beforeReportId = $value->line->a3_report_id;
                }
                $before = $value?->toArray();
                $value ??= new A3DailyValue([
                    'a3_report_line_id' => $line->id, 'warehouse_id' => $warehouseId, 'date' => $date,
                    'type' => 'schedule_receipt', 'created_by' => auth()->id(),
                ]);
                $value->a3_report_line_id = $line->id;
                $value->warehouse_id = $warehouseId;
                $value->date = $date;
                $value->fill([
                    'quantity' => $entry['quantity'], 'reference' => $entry['reference'], 'notes' => $entry['notes'],
                ]);
                if (! $value->exists || $value->isDirty()) {
                    $writer->save($value, 'a3.daily.schedule_receipt', $before);
                    if ($beforeReportId !== null) {
                        $changedReports[$beforeReportId] = true;
                    }
                    $changedReports[$line->a3_report_id] = true;
                    $change = WorkspaceNotification::a3Change([
                        'part_no_erp' => $line->part_no_erp,
                        'source' => $entry['source'],
                        'unit' => $line->unit,
                        'date' => $date,
                        'field' => 'Schedule Receipt',
                        'warehouse' => $warehouse->code,
                        'reference' => $entry['reference'],
                        'status' => $before === null ? 'added' : 'updated',
                        'before' => $before['quantity'] ?? '0.000000',
                        'after' => $entry['quantity'],
                    ]);
                    $notificationChanges[$line->a3_report_id][] = $change;
                }
            }
            $writer->flush();
            if ($changedReports) {
                A3Report::whereIn('id', array_keys($changedReports))->increment('revision');
            }
            $batch->update(['status' => 'committed', 'committed_at' => now()]);
            $this->audit->record('a3.schedule_receipt_import.commit', $batch, null, [
                'date' => $date, 'rows' => count($entries),
            ]);
            foreach (A3Report::whereIn('id', array_keys($changedReports))->get() as $changedReport) {
                app(WorkspaceNotificationService::class)->a3Changed(
                    $changedReport,
                    'import Schedule Receipt tanggal '.$date,
                    $notificationChanges[$changedReport->id] ?? [],
                );
            }

            return $batch->fresh();
        })));
    }
}
