<?php

namespace App\Services;

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\A3WarehouseStock;
use App\Models\Warehouse;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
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
        'QTY KELUAR' => 'quantity', 'REFERENSI' => 'reference', 'KETERANGAN' => 'notes',
    ];

    public function __construct(
        private WorkbookService $workbook,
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

    private function quantity(mixed $value, array &$errors): ?string
    {
        if (is_float($value) && is_finite($value)) {
            $decimal = number_format($value, 6, '.', '');
            $value = (float) $decimal === $value ? $decimal : null;
        }
        $value = is_scalar($value) ? str_replace(',', '.', trim((string) $value)) : '';
        if (! preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $value)) {
            $errors[] = 'QTY KELUAR wajib berupa angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.';

            return null;
        }

        return bcadd($value, '0', 6);
    }

    public function preview(UploadedFile|string $file, array $data, ?string $filename = null): ImportBatch
    {
        $path = is_string($file) ? $file : $file->getRealPath();
        $filename ??= is_string($file) ? basename($file) : $file->getClientOriginalName();
        try {
            $book = $this->workbook->read($path);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['file' => 'Workbook tidak dapat dibaca. Gunakan file Excel yang valid.']);
        }

        return app(PlanningLockService::class)->masters(function () use ($book, $path, $data, $filename) {
            $date = $data['date'];
            $source = array_key_exists('source', $data) ? $data['source'] : 'IMPORT';
            $warehouseId = (int) ($data['warehouse_id'] ?? auth()->user()?->warehouseScopeId()
                ?? Warehouse::where('code', 'UTAMA')->value('id'));
            $snapshot = $this->state();
            $context = $this->context($date, $source, $warehouseId);
            $mapping = [];
            $errors = [];
            foreach ($book['headers'] as $index => $header) {
                $label = mb_strtoupper(preg_replace('/\s+/', ' ', trim($header)));
                if (! isset(self::HEADERS[$label])) {
                    $errors[] = 'Kolom tidak dikenal: '.$header.'. Gunakan template import A3.';
                } elseif (isset($mapping[self::HEADERS[$label]])) {
                    $errors[] = 'Header duplikat: '.$header.'.';
                } else {
                    $mapping[self::HEADERS[$label]] = $index;
                }
            }
            foreach (['source', 'part_no_erp', 'unit', 'quantity'] as $field) {
                if (! array_key_exists($field, $mapping)) {
                    $errors[] = 'Header wajib belum tersedia: '.array_search($field, self::HEADERS, true).'.';
                }
            }
            $rows = [];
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
                    $values[$field] = $field === 'quantity' ? $this->quantity($value, $rowErrors)
                        : $this->validation->text($value, array_search($field, self::HEADERS, true), $rowErrors,
                            in_array($field, ['source', 'part_no_erp'], true),
                            match ($field) {
                                'unit' => 32, 'source' => 10, 'reference' => 100, 'notes' => 2000, default => 255
                            });
                }
                if (! array_key_exists('quantity', $values)) {
                    $values['quantity'] = $this->quantity(null, $rowErrors);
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
                    $rowErrors[] = 'Bulan terkait sudah ditutup. Buka kembali penutupan sebelum mengubah Actual Out.';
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
                $values['warehouse_id'] = $warehouseId;
                $values['line_id'] = $line?->id;
                $values['reference'] = $values['reference'] ?? $old?->reference;
                $values['notes'] = $values['notes'] ?? $old?->notes;
                $keys[$key] = ($keys[$key] ?? 0) + 1;
                $rows[] = [
                    'line_number' => $row['line'], 'raw_values' => $row['raw'],
                    'normalized_values' => $values, 'errors' => $rowErrors, 'warnings' => [],
                    'differences' => ['before' => $old?->quantity ?? '0.000000', 'after' => $values['quantity'] ?? null],
                ];
            }
            foreach ($rows as &$row) {
                if ($keys[$row['normalized_values']['material_key']] > 1) {
                    $row['errors'][] = 'Material, UNIT, dan SOURCE berulang. Gabungkan total harian menjadi satu baris.';
                }
            }
            unset($row);
            $validRows = array_values(array_filter($rows, fn ($row) => ! $row['errors']));
            $simulation = $this->simulate($context, array_column($validRows, 'normalized_values'), $date);
            $valid = 0;
            foreach ($rows as &$row) {
                $key = $row['normalized_values']['material_key'];
                if (isset($simulation['errors'][$key])) {
                    $row['errors'][] = $simulation['errors'][$key];
                }
                $row['differences']['stock_after'] = $simulation['stocks'][$key] ?? null;
                $row['status'] = $row['errors'] ? 'invalid' : 'valid';
                $valid += (int) ! $row['errors'];
            }
            unset($row);
            $stored = 'imports/a3-out/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (! Storage::disk('local')->put($stored, file_get_contents($path))) {
                throw ValidationException::withMessages(['file' => 'File asli tidak dapat disimpan.']);
            }
            try {
                return DB::transaction(function () use ($context, $date, $source, $warehouseId, $filename, $path, $stored, $book, $mapping, $errors, $rows, $valid, $snapshot) {
                    $batch = ImportBatch::create([
                        'user_id' => auth()->id(), 'type' => self::TYPE, 'mode' => 'daily_replace',
                        'status' => $errors || $valid !== count($rows) ? 'invalid' : 'preview',
                        'filename' => $filename, 'file_hash' => hash_file('sha256', $path), 'stored_path' => $stored,
                        'base_month' => $context['report']->month->format('Y-m-d'),
                        'end_month' => $context['report']->month->format('Y-m-d'),
                        'planning_revision' => PlanningState::current()->revision,
                        'headers' => $book['headers'], 'header_mapping' => $mapping,
                        'summary' => ['date' => $date, 'source' => $source, 'warehouse_id' => $warehouseId,
                            'report_id' => $context['report']->id,
                            'state' => $snapshot, 'errors' => $errors],
                        'total_rows' => count($rows), 'valid_rows' => $valid, 'failed_rows' => count($rows) - $valid,
                    ]);
                    foreach ($rows as $row) {
                        $batch->rows()->create($row);
                    }
                    $this->audit->record('a3.out_import.preview', $batch, null, ['date' => $date, 'valid' => $valid, 'failed' => count($rows) - $valid]);

                    return $batch;
                });
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($stored);
                throw $e;
            }
        });
    }

    private function trace(A3ReportLine $line, string $opening, int $warehouseId, ?string $date = null, ?string $quantity = null): array
    {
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
        if ($date !== null) {
            $days[$date]['actual_out'] = $quantity;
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

    private function simulate(array $context, array $entries, string $date): array
    {
        $warehouseId = (int) $context['warehouse']->id;
        $keys = array_column($entries, 'material_key');
        $future = $keys ? A3ReportLine::whereIn('material_key', $keys)
            ->whereHas('report', fn ($query) => $query->where('month', '>', $context['report']->month->format('Y-m-d')))
            ->with(['report', 'dailyValues', 'warehouseStocks', 'transfers'])->get()
            ->sortBy(fn ($line) => $line->report->month->format('Y-m-d'))->groupBy('material_key') : collect();
        $errors = $stocks = $rollover = [];
        foreach ($entries as $entry) {
            $key = $entry['material_key'];
            $line = $context['lines']->get($key);
            $stock = $line?->warehouseStocks->firstWhere('warehouse_id', $warehouseId);
            if (! $context['materials']->has($key) || ! $line || $stock?->beginning_stock === null || $entry['quantity'] === null) {
                $errors[$key] = 'Material atau saldo awal berubah. Buka A3 dan buat preview ulang.';

                continue;
            }
            $result = $this->trace($line, $stock->beginning_stock, $warehouseId, $date, $entry['quantity']);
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

    public function commit(ImportBatch $batch): ImportBatch
    {
        $this->check($batch);

        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($batch) {
            PlanningState::lockForUpdate()->findOrFail(1);
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            $this->check($batch);
            if ($batch->status === 'committed') {
                return $batch;
            }
            A3Report::orderBy('id')->lockForUpdate()->get(['id']);
            if ($batch->status !== 'preview' || $batch->failed_rows || ($batch->summary['errors'] ?? []) ||
                $batch->created_at->lt(now()->subMinutes(30)) || ! hash_equals($batch->summary['state'], $this->state())) {
                throw ValidationException::withMessages(['import' => 'Preview tidak valid, kedaluwarsa, atau data A3/BOM berubah. Upload ulang untuk preview terbaru.']);
            }
            $date = $batch->summary['date'];
            $warehouseId = (int) $batch->summary['warehouse_id'];
            $context = $this->context($date, $batch->summary['source'], $warehouseId);
            A3Report::whereKey($context['report']->id)->lockForUpdate()->firstOrFail();
            $entries = $batch->rows()->orderBy('line_number')->get()->pluck('normalized_values')->all();
            $simulation = $this->simulate($context, $entries, $date);
            if ($simulation['errors'] || count($entries) !== (int) $batch->total_rows) {
                throw ValidationException::withMessages(['import' => array_values($simulation['errors']) ?: ['Baris preview tidak lengkap.']]);
            }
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
                    $value->save();
                    $changedReports[$line->a3_report_id] = true;
                    $notificationChanges[$line->a3_report_id][] = WorkspaceNotification::a3Change([
                        'part_no_erp' => $line->part_no_erp,
                        'source' => $batch->summary['source'],
                        'unit' => $line->unit,
                        'date' => $date,
                        'field' => 'Actual Out',
                        'before' => $before['quantity'] ?? '0.000000',
                        'after' => $entry['quantity'],
                    ]);
                    $this->audit->record('a3.daily.actual_out', $value, $before, $value->fresh()->toArray());
                }
            }
            foreach ($simulation['rollover'] as $plan) {
                $line = $plan['line'];
                $stock = $plan['stock'];
                if ($stock->beginning_stock !== $plan['beginning']) {
                    $before = $stock->toArray();
                    $stock->beginning_stock = $plan['beginning'];
                    $stock->save();
                    $beginnings = $line->warehouseStocks()->pluck('beginning_stock');
                    $line->beginning_stock = $beginnings->contains(null) ? null : $beginnings->reduce(
                        fn (string $sum, string $value) => bcadd($sum, $value, 6), '0.000000');
                    $line->save();
                    $changedReports[$line->a3_report_id] = true;
                    $notificationChanges[$line->a3_report_id][] = WorkspaceNotification::a3Change([
                        'part_no_erp' => $line->part_no_erp,
                        'source' => $batch->summary['source'],
                        'unit' => $line->unit,
                        'date' => $line->report->month->format('Y-m-d'),
                        'field' => 'Stok awal (rollover)',
                        'before' => $before['beginning_stock'] ?? null,
                        'after' => $plan['beginning'],
                    ]);
                    $this->audit->record('a3.warehouse.beginning_stock.rollover', $stock, $before, $stock->fresh()->toArray());
                }
            }
            if ($changedReports) {
                A3Report::whereIn('id', array_keys($changedReports))->increment('revision');
            }
            $batch->update(['status' => 'committed', 'committed_at' => now()]);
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
        }));
    }
}
