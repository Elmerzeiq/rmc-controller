<?php

namespace App\Services;

use App\Models\ImportBatch;
use App\Models\ImportCalculationInput;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImportCalculationOpeningImportService
{
    public const TYPE = 'CI_OPENING';

    public const HEADERS = ['SOURCE' => 'source', 'PART NO ERP' => 'part_no_erp', 'UNIT' => 'unit'];

    public function __construct(
        private WorkbookService $workbook,
        private ExcelHeaderMapper $headers,
        private ImportValidationService $validation,
        private ImportCalculationService $calculations,
        private AuditLogService $audit,
    ) {}

    public function check(ImportBatch $batch): void
    {
        abort_unless($batch->type === self::TYPE && $batch->mode === 'opening_replace' &&
            (int) $batch->user_id === (int) auth()->id(), 404);
    }

    public function periods(PlanningPeriod $period, PlanningPeriod $through): Collection
    {
        if ($period->id !== $through->id) {
            throw ValidationException::withMessages(['period' => 'Import stok awal hanya untuk satu bulan perhitungan.']);
        }

        return collect([$period]);
    }

    private function state(): string
    {
        return hash('sha256', json_encode([
            (int) PlanningState::current()->revision, $this->calculations->revision(),
            PlanningPeriod::orderBy('id')->get(['id', 'month'])->toArray(),
        ], JSON_THROW_ON_ERROR));
    }

    private function stock(mixed $value, string $month, array &$errors): ?string
    {
        if (is_float($value) && is_finite($value)) {
            $decimal = number_format($value, 6, '.', '');
            $value = (float) $decimal === $value ? $decimal : null;
        }
        $value = is_scalar($value) ? str_replace(',', '.', trim((string) $value)) : '';
        if (! preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $value)) {
            $errors[] = "$month: stok awal harus angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.";

            return null;
        }

        return bcadd($value, '0', 6);
    }

    public function template(Collection $periods, ?string $source): array
    {
        $dates = $periods->map(fn ($period) => $period->month->format('Y-m-d'));
        $materials = $this->calculations->rows($periods->first(), null, null, $source)
            ->filter(fn ($row) => $row['opening_editable'] && ! app(MaterialMonthClosingGuard::class)->isMaterialLocked(
                $periods->first()->month->format('Y-m-d'), $row['material_key'], $row['source']));
        if ($materials->count() > config('rmc.max_rows')) {
            throw ValidationException::withMessages(['source' => 'Material melebihi batas baris import. Pilih satu SOURCE atau buat file dengan sebagian material.']);
        }
        $inputs = ImportCalculationInput::whereIn('month', $dates)->whereIn('material_key', $materials->pluck('material_key'))
            ->get()->groupBy('material_key');
        $rows = $materials->map(function ($material) use ($dates, $inputs) {
            $settings = $inputs->get($material['material_key'], collect())->keyBy(fn ($input) => $input->month->format('Y-m-d'));

            return [$material['source'], $material['part_no_erp'], $material['unit'],
                ...$dates->map(fn ($date) => $settings->get($date)?->opening_stock)->all()];
        });

        return ['headers' => [...array_keys(self::HEADERS), ...$periods->map(fn ($period) => 'STOK AWAL '.$period->month->format('Y-m'))->all()],
            'rows' => $rows];
    }

    private function mapping(array $headers, Collection $periods): array
    {
        $fixed = $months = $errors = [];
        $expected = $periods->map(fn ($period) => $period->month->format('Y-m-d'))->all();
        foreach ($headers as $index => $header) {
            $field = self::HEADERS[$this->headers->normalize($header)] ?? null;
            $month = $this->headers->normalize($header) === 'STOK AWAL '.substr($expected[0], 0, 7) ? $expected[0] : null;
            if ($field) {
                if (array_key_exists($field, $fixed)) {
                    $errors[] = "Header berulang: $header.";
                }
                $fixed[$field] = $index;
            } elseif ($month && in_array($month, $expected, true)) {
                if (array_key_exists($month, $months)) {
                    $errors[] = "Bulan berulang: $header.";
                }
                $months[$month] = $index;
            }
        }
        foreach (self::HEADERS as $header => $field) {
            if (! array_key_exists($field, $fixed)) {
                $errors[] = "Header wajib belum tersedia: $header.";
            }
        }
        foreach ($expected as $month) {
            if (! array_key_exists($month, $months)) {
                $errors[] = 'Header stok awal belum tersedia: STOK AWAL '.substr($month, 0, 7).'.';
            }
        }

        return compact('fixed', 'months', 'errors');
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

        return app(PlanningLockService::class)->masters(function () use ($book, $data, $path, $filename, $targetBatch) {
            $periods = $this->periods(PlanningPeriod::findOrFail($data['period']), PlanningPeriod::findOrFail($data['through']));
            $source = array_key_exists('source', $data) ? $data['source'] : 'IMPORT';
            $mapping = $this->mapping($book['headers'], $periods);
            [$book, $mapping['fixed'], $mapping['months']] = $this->workbook->selectColumns(
                $book, $mapping['errors'], $mapping['fixed'], $mapping['months'],
            );
            unset($mapping['errors']);
            $errors = [];
            $materials = $this->calculations->rows($periods->first(), null, null, $source)->keyBy('material_key');
            $inputs = ImportCalculationInput::whereIn('month', $periods->map(fn ($period) => $period->month->format('Y-m-d')))
                ->whereIn('material_key', $materials->keys())->get()->groupBy('material_key');
            $rows = new ImportRowBuffer;
            $duplicates = [];
            foreach ($book['rows'] as $row) {
                $rowErrors = $row['errors'];
                $values = ['source' => '', 'part_no_erp' => null, 'unit' => null, 'stocks' => []];
                foreach ($mapping['fixed'] as $field => $index) {
                    $raw = $row['raw'][$index] ?? null;
                    $value = $this->workbook->scalar($raw);
                    if (is_numeric($value) && ! is_array($raw)) {
                        $value = $row['formatted'][$index] ?? $value;
                    }
                    $values[$field] = $this->validation->text($value, array_search($field, self::HEADERS, true),
                        $rowErrors, $field !== 'unit', $field === 'unit' ? 32 : 255);
                }
                $values['source'] = strtoupper($values['source'] ?? '');
                $values['unit'] = $values['unit'] === null ? null : strtoupper($values['unit']);
                $key = $this->calculations->key($values['part_no_erp'] ?? '', $values['unit'], $values['source']);
                $values['material_key'] = $key;
                if (! in_array($values['source'], ['LOCAL', 'IMPORT'], true) || ($source !== null && $values['source'] !== $source)) {
                    $rowErrors[] = 'SOURCE harus sesuai pilihan import: '.($source ?? 'LOCAL atau IMPORT').'.';
                }
                if (! $materials->has($key)) {
                    $rowErrors[] = 'Kombinasi PART NO ERP, UNIT, dan SOURCE tidak ditemukan pada BOM aktif.';
                }
                $settings = $inputs->get($key, collect())->keyBy(fn ($input) => $input->month->format('Y-m-d'));
                $differences = [];
                foreach ($mapping['months'] as $month => $index) {
                    $value = $this->workbook->scalar($row['raw'][$index] ?? null);
                    if ($value === null || (is_string($value) && trim($value) === '')) {
                        continue;
                    }
                    if (app(MaterialMonthClosingGuard::class)->isMaterialLocked($month, $key, $values['source'])) {
                        $rowErrors[] = substr($month, 0, 7).': bulan terkait sudah ditutup. Buka kembali penutupan terlebih dahulu.';
                    }
                    if ($materials->has($key) && ! $materials->get($key)['opening_editable']) {
                        $rowErrors[] = 'Stok awal bulan ini mengikuti saldo sebelumnya. Ubah stok pada bulan awal material.';
                    }
                    $stock = $this->stock($value, substr($month, 0, 7), $rowErrors);
                    $values['stocks'][$month] = $stock;
                    $differences[$month] = ['before' => $settings->get($month)?->opening_stock,
                        'after' => $stock, 'action' => 'set'];
                }
                if ($values['stocks']) {
                    $duplicates[$key] = ($duplicates[$key] ?? 0) + 1;
                }
                $rows[] = ['line_number' => $row['line'], 'raw_values' => $row['raw'],
                    'normalized_values' => $values, 'errors' => $rowErrors, 'warnings' => [],
                    'differences' => $differences];
            }
            $valid = $failed = $skipped = 0;
            foreach ($rows as $bufferIndex => $row) {
                try {
                    if ($row['normalized_values']['stocks'] && ($duplicates[$row['normalized_values']['material_key']] ?? 0) > 1) {
                        $row['errors'][] = 'Material, UNIT, dan SOURCE berulang. Gunakan satu baris per material.';
                    }
                    $row['status'] = $row['errors'] ? 'invalid' : ($row['normalized_values']['stocks'] ? 'valid' : 'skipped');
                    $valid += (int) ($row['status'] === 'valid');
                    $failed += (int) ($row['status'] === 'invalid');
                    $skipped += (int) ($row['status'] === 'skipped');
                } finally {
                    $rows[$bufferIndex] = $row;
                }
            }
            unset($row);
            if ($valid === 0) {
                $errors[] = 'Belum ada stok awal valid untuk disimpan. Isi minimal satu angka pada kolom STOK AWAL.';
            }
            $snapshot = $this->state();
            $stored = 'imports/calculation-opening/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            if (! Storage::disk('local')->put($stored, file_get_contents($path))) {
                throw ValidationException::withMessages(['file' => 'File asli tidak dapat disimpan.']);
            }
            try {
                return DB::transaction(function () use ($periods, $source, $mapping, $errors, $rows, $valid, $failed, $skipped, $snapshot, $filename, $path, $stored, $book, $targetBatch) {
                    $batch = ImportBatch::savePreview([
                        'user_id' => auth()->id(), 'type' => self::TYPE, 'mode' => 'opening_replace',
                        'status' => $errors || $failed ? 'invalid' : 'preview',
                        'filename' => $filename, 'file_hash' => hash_file('sha256', $path), 'stored_path' => $stored,
                        'base_month' => $periods->first()->month->format('Y-m-d'),
                        'end_month' => $periods->last()->month->format('Y-m-d'),
                        'planning_revision' => PlanningState::current()->revision,
                        'headers' => $book['headers'], 'header_mapping' => $mapping,
                        'summary' => ['source' => $source, 'period' => $periods->first()->id, 'through' => $periods->last()->id,
                            'months' => $periods->map(fn ($period) => $period->month->format('Y-m-d'))->all(),
                            'state' => $snapshot, 'errors' => $errors, 'skipped_rows' => $skipped,
                            'ignored_column_count' => $book['ignored_column_count']],
                        'total_rows' => count($rows), 'valid_rows' => $valid, 'failed_rows' => $failed,
                    ], $targetBatch);
                    $batch->storePreviewRows($rows);
                    $this->audit->record('calculation.opening_import.preview', $batch, null, ['valid' => $valid, 'failed' => $failed, 'skipped' => $skipped]);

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

        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($batch, $queued) {
            PlanningState::lockForUpdate()->findOrFail(1);
            $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
            $this->check($batch);
            if ($batch->status === 'committed') {
                return $batch;
            }
            if ($batch->status !== ($queued ? 'committing' : 'preview') || $batch->failed_rows || ($batch->summary['errors'] ?? []) ||
                CarbonImmutable::parse($batch->summary['previewed_at'] ?? $batch->created_at)->lt(now()->subMinutes(30)) || ! hash_equals($batch->summary['state'], $this->state())) {
                throw ValidationException::withMessages(['import' => 'Preview tidak valid, kedaluwarsa, atau data berubah. Upload ulang untuk preview terbaru.']);
            }
            $rowCount = $batch->rows()->count();
            $validCount = $batch->rows()->where('status', 'valid')->count();
            $entries = $batch->rows()->where('status', 'valid')->select(['id', 'normalized_values'])->lazyById(500)->pluck('normalized_values');
            if ($rowCount !== (int) $batch->total_rows || $validCount !== (int) $batch->valid_rows) {
                throw ValidationException::withMessages(['import' => 'Baris preview tidak lengkap. Upload ulang file.']);
            }
            $materials = $this->calculations->rows(PlanningPeriod::findOrFail($batch->summary['period']), null, null, $batch->summary['source'])->keyBy('material_key');
            $writer = new ImportBulkWriter;
            $savedInputs = ImportCalculationInput::whereIn('month', $batch->summary['months'])
                ->whereIn('material_key', $materials->keys())->get()->keyBy(fn ($input) => $input->month->format('Y-m-d').'|'.$input->material_key);
            $changed = 0;
            $changedMaterials = [];
            foreach ($entries as $entry) {
                $material = $materials->get($entry['material_key']);
                if (! $material || ! $material['opening_editable'] || ! $entry['stocks']) {
                    throw ValidationException::withMessages(['import' => 'Material preview berubah. Upload ulang file.']);
                }
                foreach ($entry['stocks'] as $month => $stock) {
                    if (! in_array($month, $batch->summary['months'], true)) {
                        throw ValidationException::withMessages(['import' => 'Bulan preview tidak sesuai. Upload ulang file.']);
                    }
                    app(MaterialMonthClosingGuard::class)->assertMaterialWritable($month, $entry['material_key'], $material['source']);
                    $input = $savedInputs->get($month.'|'.$entry['material_key']) ?? new ImportCalculationInput(['month' => $month, 'material_key' => $entry['material_key']]);
                    if ($input->opening_stock === $stock) {
                        continue;
                    }
                    $before = $input->exists ? $input->toArray() : null;
                    $input->fill(['part_no_erp' => $material['part_no_erp'], 'unit' => $material['unit'],
                        'opening_stock' => $stock, 'revision' => $input->revision + 1]);
                    $writer->save($input, 'calculation.import.input', $before);
                    $changed++;
                    $changedMaterials[$entry['material_key']] = true;
                }
            }
            $writer->flush();
            // Preserve saved plans for materials whose opening stock has not changed.
            if ($changedMaterials) {
                $planMaterials = $this->calculations->materials(null, $batch->summary['source'])
                    ->whereIn('material_key', array_keys($changedMaterials))->values();
                $this->calculations->refreshPlans($planMaterials, $batch->base_month->format('Y-m-d'), true);
            }
            $batch->update(['status' => 'committed', 'committed_at' => now(),
                'summary' => [...$batch->summary, 'changed_cells' => $changed]]);
            $this->audit->record('calculation.opening_import.commit', $batch, null, ['changed_cells' => $changed]);

            return $batch->fresh();
        }, 3));
    }
}
