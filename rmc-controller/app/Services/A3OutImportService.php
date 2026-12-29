<?php

namespace App\Services;

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\A3WarehouseTransfer;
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

class A3OutImportService
{
    public const TYPE = 'A3_OUT';

    public const HEADERS = [
        'SOURCE' => 'source', 'PART NO ERP' => 'part_no_erp', 'UNIT' => 'unit',
        'QTY KELUAR' => 'quantity',
    ];

    public const TRANSFER_HEADERS = [
        'SOURCE' => 'source', 'PART NO ERP' => 'part_no_erp', 'UNIT' => 'unit',
        'QTY TRANSFER' => 'quantity',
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
        $transactionType = $batch->summary['transaction_type'] ?? 'actual_out';
        $modeMatches = ($batch->mode === 'daily_replace' && $transactionType === 'actual_out') ||
            ($batch->mode === 'transfer_append' && $transactionType === 'transfer');
        abort_unless($batch->type === self::TYPE && $modeMatches &&
            ((int) $batch->user_id === (int) auth()->id() || auth()->user()?->can('admin')), 404);
    }

    private function state(): string
    {
        return hash('sha256', json_encode([
            (int) PlanningState::current()->revision,
            A3Report::orderBy('id')->get(['id', 'revision'])->toArray(),
        ], JSON_THROW_ON_ERROR));
    }

    private function context(string $date, ?string $source, int $warehouseId): array
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date);
        if (! $day || $day->format('Y-m-d') !== $date || ! $day->isWeekday() ||
            A3Holiday::whereDate('date', $date)->exists()) {
            throw ValidationException::withMessages(['date' => 'Pilih tanggal kerja yang bukan hari libur A3.']);
        }
        $month = $day->startOfMonth()->format('Y-m-d');
        $period = PlanningPeriod::whereDate('month', $month)->first();
        $report = A3Report::whereDate('month', $month)->first();
        if (! $period || ! $report) {
            throw ValidationException::withMessages(['date' => 'Buka A3 Report untuk bulan ini terlebih dahulu dan isi Beginning material.']);
        }
        $warehouse = Warehouse::where('is_active', true)->findOrFail($warehouseId);
        if (auth()->user()?->isWarehouseUser() && (int) auth()->user()->warehouseScopeId() !== $warehouseId) {
            abort(403);
        }

        return [
            'report' => $report,
            'materials' => $this->calculations->materialOptions($source)->keyBy('material_key'),
            'lines' => $report->lines()->with(['report', 'dailyValues', 'warehouseStocks', 'transfers'])->get()->keyBy('material_key'),
            'warehouse' => $warehouse,
        ];
    }

    private function quantity(mixed $value, array &$errors, string $header): ?string
    {
        if (is_float($value) && is_finite($value)) {
            $decimal = number_format($value, 6, '.', '');
            $value = (float) $decimal === $value ? $decimal : null;
        }
        $value = is_scalar($value) ? str_replace(',', '.', trim((string) $value)) : '';
        if (! preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $value)) {
            $errors[] = $header.' harus angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.';

            return null;
        }

        $integer = ImportCalculationFormula::roundToInteger($value);
        if (strlen(ltrim($integer, '0')) > 14) {
            $errors[] = $header.' setelah pembulatan maksimal 14 digit.';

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
            $date = $data['date'];
            $transactionType = $data['transaction_type'] ?? 'actual_out';
            if (! in_array($transactionType, ['actual_out', 'transfer'], true)) {
                throw ValidationException::withMessages(['transaction_type' => 'Pilih Barang keluar atau Transfer gudang.']);
            }
            $source = $data['source'] ?? null;
            $warehouseId = (int) ($data['warehouse_id'] ?? auth()->user()?->warehouseScopeId()
                ?? Warehouse::where('code', 'UTAMA')->value('id'));
            $toWarehouseId = null;
            if ($transactionType === 'transfer') {
                $toWarehouseId = (int) ($data['to_warehouse_id'] ?? 0);
                if (! $toWarehouseId || $toWarehouseId === $warehouseId ||
                    ! Warehouse::where('is_active', true)->whereKey($toWarehouseId)->exists()) {
                    throw ValidationException::withMessages([
                        'to_warehouse_id' => 'Pilih gudang tujuan aktif yang berbeda dari gudang asal.',
                    ]);
                }
            }
            $headers = $transactionType === 'transfer' ? self::TRANSFER_HEADERS : self::HEADERS;
            $quantityHeader = $transactionType === 'transfer' ? 'QTY TRANSFER' : 'QTY KELUAR';
            [$mapping, $headerErrors] = $this->headers->fixedColumns($book['headers'], $headers, array_values($headers));
            [$book, $mapping] = $this->workbook->selectColumns($book, $headerErrors, $mapping);
            $errors = [];

            $snapshot = $this->state();
            $context = $this->context($date, $source, $warehouseId);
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
                    $values[$field] = $field === 'quantity' ? $this->quantity($value, $rowErrors, $quantityHeader)
                        : $this->validation->text($value, array_search($field, $headers, true), $rowErrors,
                            in_array($field, ['source', 'part_no_erp'], true),
                            match ($field) {
                                'unit' => 32, 'source' => 10, 'reference' => 100, 'notes' => 2000, default => 255
                            });
                }
                if (! array_key_exists('quantity', $values)) {
                    $values['quantity'] = $this->quantity(null, $rowErrors, $quantityHeader);
                }

                $values['source'] = strtoupper($values['source'] ?? '');
                $values['unit'] = isset($values['unit']) ? strtoupper($values['unit']) : null;
                if (! in_array($values['source'], ['LOCAL', 'IMPORT'], true) ||
                    ($source !== null && $values['source'] !== $source)) {
                    $rowErrors[] = 'SOURCE harus sesuai pilihan import: '.($source ?? 'LOCAL atau IMPORT').'.';
                }
                $key = $this->calculations->key($values['part_no_erp'] ?? '', $values['unit'], $values['source']);
                $values['material_key'] = $key;
                $line = $context['lines']->get($key);
                if (app(MaterialMonthClosingGuard::class)->isMaterialLocked(substr($date, 0, 7).'-01', $key, $values['source'])) {
                    $rowErrors[] = $transactionType === 'transfer'
                        ? 'Bulan terkait sudah ditutup. Buka kembali penutupan sebelum mengubah transfer.'
                        : 'Bulan terkait sudah ditutup. Buka kembali penutupan sebelum mengubah Actual Out.';
                }
                if (! $context['materials']->has($key)) {
                    $rowErrors[] = 'Kombinasi PART NO ERP, UNIT, dan SOURCE tidak ditemukan pada BOM aktif.';
                }
                if (! $line) {
                    $rowErrors[] = 'Material belum tersedia pada A3 bulan ini. Buka A3 dengan SOURCE yang sesuai terlebih dahulu.';
                } elseif ($line->warehouseStocks->firstWhere('warehouse_id', $warehouseId)?->beginning_stock === null) {
                    $rowErrors[] = 'Isi Beginning material pada A3 terlebih dahulu.';
                }
                $old = $line?->dailyValues->first(fn ($entry) => (int) $entry->warehouse_id === $warehouseId &&
                    $entry->type === 'actual_out' && $entry->date->format('Y-m-d') === $date);
                $oldTransferTotal = $transactionType === 'transfer'
                    ? $line?->transfers->filter(fn ($transfer) => $transfer->date->format('Y-m-d') === $date &&
                        (int) $transfer->from_warehouse_id === $warehouseId &&
                        (int) $transfer->to_warehouse_id === $toWarehouseId)
                        ->reduce(fn (string $sum, $transfer) => bcadd($sum, $transfer->quantity, 6), '0.000000')
                    : null;
                $values['warehouse_id'] = $warehouseId;
                $values['line_id'] = $line?->id;
                if ($transactionType === 'transfer') {
                    $values['to_warehouse_id'] = $toWarehouseId;
                    $values['before_transfer_total'] = $oldTransferTotal ?? '0.000000';
                } else {
                    $values['reference'] = $values['reference'] ?? $old?->reference;
                    $values['notes'] = $values['notes'] ?? $old?->notes;
                }
                if ($transactionType !== 'transfer' || $values['quantity'] === null || bccomp($values['quantity'], '0', 6) !== 0) {
                    $keys[$key] = ($keys[$key] ?? 0) + 1;
                }
                $rows[] = [
                    'line_number' => $row['line'], 'raw_values' => $row['raw'],
                    'normalized_values' => $values, 'errors' => $rowErrors, 'warnings' => $transactionType === 'transfer' && $values['quantity'] !== null && bccomp($values['quantity'], '0', 6) === 0
                        ? ['Dilewati: jumlah transfer 0 setelah pembulatan; tidak ada perubahan stok.'] : [],
                    'differences' => [
                        'before' => $transactionType === 'transfer' ? ($oldTransferTotal ?? '0.000000') : ($old?->quantity ?? '0.000000'),
                        'after' => $transactionType === 'transfer'
                            ? bcadd($oldTransferTotal ?? '0.000000', $values['quantity'] ?? '0', 6)
                            : ($values['quantity'] ?? null),
                    ],
                ];
            }
            if (count($rows) === 0) {
                $errors[] = 'File tidak memuat baris data.';
            }
            foreach ($rows as $bufferIndex => $row) {
                try {
                    if (($keys[$row['normalized_values']['material_key']] ?? 0) > 1) {
                        $row['errors'][] = $transactionType === 'transfer'
                            ? 'Material, UNIT, dan SOURCE berulang. Gabungkan transfer material yang sama menjadi satu baris.'
                            : 'Material, UNIT, dan SOURCE berulang. Gabungkan total harian menjadi satu baris.';
                    }
                } finally {
                    $rows[$bufferIndex] = $row;
                }
            }
            unset($row);
            $validRows = $rows->column('normalized_values', fn ($row) => ! $row['errors']);
            $simulation = $this->simulate(
                $context,
                $validRows,
                $date,
                $transactionType,
                $toWarehouseId,
            );
            $valid = 0;
            foreach ($rows as $bufferIndex => $row) {
                try {
                    $key = $row['normalized_values']['material_key'];
                    if (isset($simulation['errors'][$key])) {
                        $row['errors'][] = $simulation['errors'][$key];
                    }
                    $row['differences']['stock_after'] = $simulation['stocks'][$key] ?? null;
                    $row['status'] = $row['errors'] ? 'invalid' : 'valid';
                    $valid += (int) ! $row['errors'];
                } finally {
                    $rows[$bufferIndex] = $row;
                }
            }
            unset($row);
            $stored = 'imports/a3-out/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (! Storage::disk('local')->put($stored, file_get_contents($path))) {
                throw ValidationException::withMessages(['file' => 'File asli tidak dapat disimpan.']);
            }
            try {
                return DB::transaction(function () use (
                    $context, $date, $source, $warehouseId, $toWarehouseId, $transactionType,
                    $filename, $path, $stored, $book, $mapping, $errors, $rows, $valid, $snapshot, $targetBatch) {
                    $batch = ImportBatch::savePreview([
                        'user_id' => auth()->id(), 'type' => self::TYPE,
                        'mode' => $transactionType === 'transfer' ? 'transfer_append' : 'daily_replace',
                        'status' => $errors || $valid !== count($rows) ? 'invalid' : 'preview',
                        'filename' => $filename, 'file_hash' => hash_file('sha256', $path), 'stored_path' => $stored,
                        'base_month' => $context['report']->month->format('Y-m-d'),
                        'end_month' => $context['report']->month->format('Y-m-d'),
                        'planning_revision' => PlanningState::current()->revision,
                        'headers' => $book['headers'], 'header_mapping' => $mapping,
                        'summary' => [
                            'date' => $date, 'source' => $source, 'warehouse_id' => $warehouseId,
                            'transaction_type' => $transactionType, 'to_warehouse_id' => $toWarehouseId,
                            'report_id' => $context['report']->id,
                            'state' => $snapshot, 'errors' => $errors, 'ignored_column_count' => $book['ignored_column_count']],
                        'total_rows' => count($rows), 'valid_rows' => $valid, 'failed_rows' => count($rows) - $valid,
                    ], $targetBatch);
                    $batch->storePreviewRows($rows);
                    $this->audit->record(
                        $transactionType === 'transfer' ? 'a3.transfer_import.preview' : 'a3.out_import.preview',
                        $batch,
                        null,
                        ['date' => $date, 'valid' => $valid, 'failed' => count($rows) - $valid],
                    );

                    return $batch;
                });
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($stored);
                throw $e;
            }
        });
    }

    private function trace(
        A3ReportLine $line,
        string $opening,
        int $warehouseId,
        ?string $date = null,
        ?string $quantity = null,
        ?array $addedTransfer = null,
    ): array {
        $days = [];
        foreach ($line->dailyValues as $value) {
            if ((int) $value->warehouse_id !== $warehouseId ||
                ! in_array($value->type, ['actual_receipt', 'actual_out'], true) ||
                $value->date->format('Y-m') !== $line->report->month->format('Y-m')) {
                continue;
            }
            $day = $value->date->format('Y-m-d');
            $days[$day][$value->type] = bcadd($days[$day][$value->type] ?? '0', $value->quantity, 6);
        }
        foreach ($line->transfers as $transfer) {
            $day = $transfer->date->format('Y-m-d');
            if ((int) $transfer->from_warehouse_id === $warehouseId) {
                $days[$day]['transfer_out'] = bcadd($days[$day]['transfer_out'] ?? '0', $transfer->quantity, 6);
            } elseif ((int) $transfer->to_warehouse_id === $warehouseId) {
                $days[$day]['transfer_in'] = bcadd($days[$day]['transfer_in'] ?? '0', $transfer->quantity, 6);
            }
        }
        if ($date !== null && $quantity !== null) {
            $days[$date]['actual_out'] = $quantity;
        }
        if ($addedTransfer !== null) {
            $transferDate = $addedTransfer['date'];
            if ((int) $addedTransfer['from_warehouse_id'] === $warehouseId) {
                $days[$transferDate]['transfer_out'] = bcadd(
                    $days[$transferDate]['transfer_out'] ?? '0',
                    $addedTransfer['quantity'],
                    6,
                );
            } elseif ((int) $addedTransfer['to_warehouse_id'] === $warehouseId) {
                $days[$transferDate]['transfer_in'] = bcadd(
                    $days[$transferDate]['transfer_in'] ?? '0',
                    $addedTransfer['quantity'],
                    6,
                );
            }
        }
        ksort($days);
        $stock = $opening;
        $atDate = null;
        foreach ($days as $day => $amounts) {
            $stock = bcsub(
                bcadd(bcadd($stock, $amounts['actual_receipt'] ?? '0', 6), $amounts['transfer_in'] ?? '0', 6),
                bcadd($amounts['actual_out'] ?? '0', $amounts['transfer_out'] ?? '0', 6),
                6,
            );
            if (bccomp($stock, '0', 6) < 0) {
                return ['error' => 'Import membuat stok negatif pada '.$day.'.'];
            }
            if ($day === $date) {
                $atDate = $stock;
            }
        }

        return ['closing' => $stock, 'at_date' => $atDate];
    }

    private function simulate(
        array $context,
        array $entries,
        string $date,
        string $transactionType = 'actual_out',
        ?int $toWarehouseId = null,
    ): array {
        $warehouseId = (int) $context['warehouse']->id;
        $keys = array_column($entries, 'material_key');
        $future = $keys ? A3ReportLine::whereIn('material_key', $keys)
            ->whereHas('report', fn ($query) => $query->where('month', '>', $context['report']->month->format('Y-m-d')))
            ->with(['report', 'dailyValues', 'warehouseStocks', 'transfers'])->get()
            ->sortBy(fn ($line) => $line->report->month->format('Y-m-d'))->groupBy('material_key') : collect();
        $errors = $stocks = $rollover = [];
        foreach ($entries as $entry) {
            if ($transactionType === 'transfer' && $entry['quantity'] !== null && bccomp($entry['quantity'], '0', 6) === 0) {
                continue;
            }
            $key = $entry['material_key'];
            $line = $context['lines']->get($key);
            $stock = $line?->warehouseStocks->firstWhere('warehouse_id', $warehouseId);
            if (! $context['materials']->has($key) || ! $line || $stock?->beginning_stock === null || $entry['quantity'] === null) {
                $errors[$key] = 'Material atau saldo awal berubah. Buka A3 dan buat preview ulang.';

                continue;
            }
            $result = $transactionType === 'transfer'
                ? $this->trace($line, $stock->beginning_stock, $warehouseId, $date, addedTransfer: [
                    'date' => $date,
                    'from_warehouse_id' => $warehouseId,
                    'to_warehouse_id' => $toWarehouseId,
                    'quantity' => $entry['quantity'],
                ])
                : $this->trace($line, $stock->beginning_stock, $warehouseId, $date, $entry['quantity']);
            if (isset($result['error'])) {
                $errors[$key] = $result['error'];

                continue;
            }
            $stocks[$key] = $result['at_date'];
            $closing = $result['closing'];
            foreach ($future->get($key, collect()) as $futureLine) {
                $futureStock = $futureLine->warehouseStocks->firstWhere('warehouse_id', $warehouseId);
                if (! $futureStock) {
                    $errors[$key] = 'Gudang belum tersedia pada laporan A3 bulan berikutnya.';
                    break;
                }
                $next = $this->trace($futureLine, $closing, $warehouseId);
                if (isset($next['error'])) {
                    $errors[$key] = $next['error'];
                    break;
                }
                $rollover[$futureStock->id] = ['stock' => $futureStock, 'line' => $futureLine, 'beginning' => $closing];
                $closing = $next['closing'];
            }
        }

        return compact('errors', 'stocks', 'rollover');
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
                throw ValidationException::withMessages(['import' => 'Preview tidak valid, kedaluwarsa, atau data A3/BOM berubah. Upload ulang untuk preview terbaru.']);
            }
            $date = $batch->summary['date'];
            $warehouseId = (int) $batch->summary['warehouse_id'];
            $transactionType = $batch->summary['transaction_type'] ?? 'actual_out';
            $toWarehouseId = isset($batch->summary['to_warehouse_id']) ? (int) $batch->summary['to_warehouse_id'] : null;
            $context = $this->context($date, $batch->summary['source'], $warehouseId);
            A3Report::whereKey($context['report']->id)->lockForUpdate()->firstOrFail();
            $entries = $batch->rows()->select(['id', 'normalized_values'])->lazyById(500)->pluck('normalized_values')->all();
            $simulation = $this->simulate($context, $entries, $date, $transactionType, $toWarehouseId);
            if ($simulation['errors'] || count($entries) !== (int) $batch->total_rows) {
                throw ValidationException::withMessages(['import' => array_values($simulation['errors']) ?: ['Baris preview tidak lengkap.']]);
            }
            if ($transactionType === 'transfer') {
                $entries = array_values(array_filter($entries, fn ($entry) => bccomp($entry['quantity'], '0', 6) !== 0));
                if ($entries === []) {
                    $batch->update(['status' => 'committed', 'committed_at' => now()]);
                    $this->audit->record('a3.transfer_import.commit', $batch, null, [
                        'date' => $date, 'transaction_type' => $transactionType, 'rows' => 0,
                        'skipped_rows' => (int) $batch->total_rows,
                    ]);

                    return $batch->fresh();
                }
                $destination = Warehouse::where('is_active', true)->findOrFail($toWarehouseId);
                abort_if((int) $destination->id === $warehouseId, 422, 'Gudang tujuan harus berbeda.');
                $writer = new ImportBulkWriter;
                $stocks = app(A3ImportStockService::class);
                $changes = [];
                foreach ($entries as $entry) {
                    $line = $context['lines']->get($entry['material_key']);
                    $transfer = new A3WarehouseTransfer(['a3_report_line_id' => $line->id,
                        'from_warehouse_id' => $warehouseId, 'to_warehouse_id' => $toWarehouseId,
                        'date' => $date, 'quantity' => $entry['quantity'], 'reference' => $entry['reference'] ?? null,
                        'notes' => $entry['notes'] ?? null, 'created_by' => auth()->id()]);
                    $beforeFrom = $stocks->balance($line, $warehouseId, $date);
                    $beforeTo = $stocks->balance($line, $toWarehouseId, $date);
                    $writer->save($transfer, 'a3.warehouse.transfer', null);
                    $line->transfers->push($transfer);
                    foreach ([[$context['warehouse'], $beforeFrom, 'Transfer Out'], [$destination, $beforeTo, 'Transfer In']] as [$warehouse, $beforeStock, $field]) {
                        $changes[] = WorkspaceNotification::a3Change([
                            'part_no_erp' => $line->part_no_erp, 'source' => $entry['source'], 'unit' => $line->unit,
                            'date' => $date, 'field' => $field, 'status' => 'added', 'before' => '0.000000',
                            'after' => $entry['quantity'], 'warehouse' => $warehouse->code,
                            'stock_before' => $beforeStock, 'stock_after' => $stocks->balance($line, (int) $warehouse->id, $date),
                        ]);
                    }
                }
                $writer->flush();
                $keys = array_column($entries, 'material_key');
                $stocks->refresh($keys, $context['report']->month->format('Y-m-d'), [$warehouseId, (int) $toWarehouseId], [$warehouseId]);
                $context['report']->increment('revision');
                app(WorkspaceNotificationService::class)->a3Changed($context['report'], 'transfer antar-gudang', $changes);
                app(WorkspaceNotificationService::class)->syncLowStock($keys);
                $batch->update(['status' => 'committed', 'committed_at' => now()]);
                $this->audit->record('a3.transfer_import.commit', $batch, null, [
                    'date' => $date, 'transaction_type' => $transactionType, 'rows' => count($entries),
                ]);

                return $batch->fresh();
            }
            $writer = new ImportBulkWriter;
            $changedReports = [];
            $notificationChanges = [];
            foreach ($entries as $entry) {
                $line = $context['lines']->get($entry['material_key']);
                $value = $line->dailyValues->first(fn ($value) => (int) $value->warehouse_id === $warehouseId &&
                    $value->type === 'actual_out' && $value->date->format('Y-m-d') === $date);
                $before = $value?->toArray();
                $value ??= new A3DailyValue(['a3_report_line_id' => $line->id, 'warehouse_id' => $warehouseId, 'date' => $date,
                    'type' => 'actual_out', 'created_by' => auth()->id()]);
                $value->fill(['quantity' => $entry['quantity'], 'reference' => $entry['reference'], 'notes' => $entry['notes']]);
                if (! $value->exists || $value->isDirty()) {
                    $writer->save($value, 'a3.daily.actual_out', $before);
                    $changedReports[$line->a3_report_id] = true;
                    $notificationChanges[$line->a3_report_id][] = WorkspaceNotification::a3Change([
                        'part_no_erp' => $line->part_no_erp,
                        'source' => $batch->summary['source'],
                        'unit' => $line->unit,
                        'date' => $date,
                        'warehouse' => $context['warehouse']->code,
                        'stock_after' => $simulation['stocks'][$entry['material_key']],
                        'field' => 'Actual Out',
                        'status' => $before === null ? 'added' : 'updated',
                        'before' => $before['quantity'] ?? '0.000000',
                        'after' => $entry['quantity'],
                    ]);
                }
            }
            $writer->flush();
            app(A3ImportStockService::class)->refresh(array_column($entries, 'material_key'),
                $context['report']->month->format('Y-m-d'), [$warehouseId], [$warehouseId]);
            if ($changedReports) {
                A3Report::whereIn('id', array_keys($changedReports))->increment('revision');
            }
            $batch->update(['status' => 'committed', 'committed_at' => now()]);
            app(WorkspaceNotificationService::class)->syncOveruseAlerts(
                $date, array_column($entries, 'material_key'),
            );
            app(WorkspaceNotificationService::class)->syncLowStock(array_column($entries, 'material_key'));
            $this->audit->record('a3.out_import.commit', $batch, null, ['date' => $date, 'rows' => count($entries)]);
            foreach (A3Report::whereIn('id', array_keys($changedReports))->get() as $changedReport) {
                app(WorkspaceNotificationService::class)->a3Changed(
                    $changedReport,
                    'import Actual Out tanggal '.$date,
                    $notificationChanges[$changedReport->id] ?? [],
                );
            }

            return $batch->fresh();
        })));
    }
}
