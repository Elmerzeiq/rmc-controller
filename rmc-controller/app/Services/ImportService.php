<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\PlanningCycle;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ImportService
{
    public function __construct(
        protected ExcelHeaderMapper $mapper,
        protected PlanningPeriodService $periods,
        protected WorkbookService $workbook,
        protected ImportValidationService $validator,
        protected ImportDiffService $diff,
        protected AuditLogService $audit,
    ) {}

    public function preview(string $type, array $data, UploadedFile|string $file, ?string $filename = null): ImportBatch
    {
        if ($type === 'BOM') {
            return app(BomMasterImportService::class)->preview($data, $file, $filename);
        }
        if ($type !== 'SO') {
            throw ValidationException::withMessages(['import' => 'Jenis import yang tersedia hanya SO dan BOM.']);
        }
        if ($type === 'SO') {
            if (empty($data['base_month'])) {
                throw ValidationException::withMessages([
                    'base_month' => 'Pilih bulan forecast sebelum mengunggah SO.',
                ]);
            }
            if (empty($data['end_month'])) {
                $data['end_month'] = $data['base_month'];
            }
        }
        $bomRevision = $type === 'SO' ? app(BomMasterService::class)->revision() : null;
        $path = is_string($file) ? $file : $file->getRealPath();
        $filename ??= is_string($file) ? basename($file) : $file->getClientOriginalName();
        try {
            $book = $this->workbook->read($path);
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages([
                'file' => 'Workbook tidak dapat dibaca. Pastikan format Excel valid dan tidak diproteksi.',
            ]);
        }
        $months = $this->periods->range($data['base_month'], $data['end_month']);
        $cycle = empty($data['planning_cycle_id']) ? null : PlanningCycle::findOrFail($data['planning_cycle_id']);
        $header = $this->mapper->map($book['headers'], $type, $months);
        $errors = [...$header['errors'], ...$this->periods->validateMode($type, $data, $cycle)];
        $hash = hash_file('sha256', $path);
        $duplicate = $cycle
            ? ImportBatch::where('planning_cycle_id', $cycle->id)
                ->where('type', $type)
                ->where('file_hash', $hash)
                ->whereDate('base_month', $months[0])
                ->whereDate('end_month', end($months))
                ->whereNotNull('committed_at')
                ->exists()
            : false;
        $allowDuplicate = in_array($data['mode'], ['upsert', 'revise'], true) && ! empty($data['allow_duplicate']);
        if ($duplicate && ! $allowDuplicate) {
            $errors[] =
                'File dan rentang ini sudah diimpor. Untuk memakai ulang file, pilih Tambah/perbarui SO atau Revisi seluruh data dan izinkan file yang sama secara eksplisit.';
        }
        $bomFgs = BomMaster::currentMaster()->get()->groupBy('part_no_fg_erp');
        $old = $cycle ? $this->diff->existing($type, $cycle->id, $months) : [];
        $seen = [];
        $rows = [];
        $valid = 0;
        $totals = [];
        foreach ($old as $item) {
            foreach ($item['months'] as $month => $quantity) {
                $totals[$month]['before'] = bcadd($totals[$month]['before'] ?? '0', $quantity['quantity'], 6);
            }
        }
        if ($data['mode'] === 'upsert') {
            foreach ($months as $month) {
                $totals[$month]['before'] ??= '0.000000';
                $totals[$month]['after'] = $totals[$month]['before'];
            }
        }
        $incomingKeys = [];
        foreach ($book['rows'] as $row) {
            $values = [];
            $rowErrors = array_values(array_filter(
                $row['errors_by_column'],
                fn ($column) => ! ($header['mapping'][$column]['ignored'] ?? false),
                ARRAY_FILTER_USE_KEY,
            ));
            $warnings = [];
            foreach ($header['mapping'] as $i => $map) {
                if ($map['ignored'] ?? false) {
                    continue;
                }
                $value = $this->workbook->scalar($row['raw'][$i] ?? null);
                $label = $map['header'];
                if (isset($map['field'])) {
                    $field = $map['field'];
                    $values[$field] = $this->validator->text(
                        is_numeric($value) && ! is_array($row['raw'][$i] ?? null)
                            ? $row['formatted'][$i] ?? $value
                            : $value,
                        $label,
                        $rowErrors,
                        in_array(
                            $field,
                            $type === 'SO' ? ['customer_code', 'customer_name', 'erp_no'] : ['part_no_fg_erp'],
                        ),
                    );
                } elseif (isset($map['month']) && in_array($map['month'], $months, true)) {
                    $quantity = $this->validator->number(
                        $value,
                        $label,
                        $rowErrors,
                        $data['mode'] === 'upsert' && $map['group'] === 'quantity',
                    );
                    if ($quantity !== null) {
                        $values['months'][$map['month']][$map['group']] = $quantity;
                    }
                }
            }
            if ($data['mode'] === 'upsert') {
                $values['months'] = array_filter(
                    $values['months'] ?? [],
                    fn ($quantity) => isset($quantity['quantity']),
                );
                if (! $values['months']) {
                    $rowErrors[] = 'Isi qty untuk sedikitnya satu bulan. Sel kosong dilewati; isi 0 untuk qty nol.';
                }
            }
            if ($type === 'SO') {
                $code = $values['erp_no'] ?? '';
                if (! $bomFgs->has($code)) {
                    $rowErrors[] = "FG '$code' belum memiliki master BOM aktif. Import atau lengkapi BOM terlebih dahulu.";
                } else {
                    $warnings[] =
                        'FG terhubung dengan '.
                        $bomFgs->get($code)->count().
                        ' baris material master BOM. Kebutuhan dihitung dari qty SO × USE.';
                }
            }
            $key = $this->diff->identity($type, $values);
            if (isset($seen[$key])) {
                $rowErrors[] =
                    'Identitas baris duplikat dengan baris '.
                    $seen[$key].
                    '. Gabungkan kuantitas atau bedakan identitas sumber.';
            }
            $seen[$key] = $row['line'];
            $incomingKeys[] = $key;
            $differences = [];
            foreach ($months as $m) {
                $incoming = $values['months'][$m] ?? [];
                $previous = $old[$key]['months'][$m] ?? null;
                if (($previous !== null && isset($incoming['quantity'])) || $data['mode'] === 'revise') {
                    $differences[$m] = ['before' => $previous, 'after' => $incoming];
                }
                if (isset($incoming['quantity'])) {
                    $totals[$m]['after'] = bcadd($totals[$m]['after'] ?? '0', $incoming['quantity'], 6);
                    if ($data['mode'] === 'upsert' && $previous !== null) {
                        $totals[$m]['after'] = bcsub($totals[$m]['after'], $previous['quantity'], 6);
                    }
                }
            }
            if (! $rowErrors) {
                $valid++;
            }
            $rows[] = [
                'line_number' => $row['line'],
                'status' => $rowErrors ? 'invalid' : 'valid',
                'raw_values' => $row['raw'],
                'normalized_values' => $values,
                'errors' => $rowErrors,
                'warnings' => $warnings,
                'differences' => $differences,
            ];
        }
        $removed = $data['mode'] === 'upsert'
            ? []
            : array_values(array_map(fn ($x) => $x['identity'], array_diff_key($old, array_flip($incomingKeys))));
        $summary = [
            'errors' => array_values(array_unique($errors)),
            'months' => $months,
            'ignored_headers' => $header['ignored'],
            'totals' => $totals,
            'removed_rows' => $removed,
            'allow_duplicate' => $allowDuplicate,
            'duplicate_detected' => $duplicate,
            'sheet' => 'Worksheet pertama; header pada baris 1.',
            'cycle_range' => [
                'before' => $cycle ? [
                    'start' => $cycle->base_month->format('Y-m-d'),
                    'end' => $cycle->end_month->format('Y-m-d'),
                ] : null,
                'after' => [
                    'start' => $cycle ? min($cycle->base_month->format('Y-m-d'), $months[0]) : $months[0],
                    'end' => $cycle ? max($cycle->end_month->format('Y-m-d'), end($months)) : end($months),
                ],
            ],
            'roll_forward_affected' => $data['mode'] === 'upsert'
                ? $months
                : ($cycle
                ? $cycle
                    ->periods()
                    ->where('month', '>=', $months[0])
                    ->orderBy('month')
                    ->pluck('month')
                    ->map(fn ($m) => $m->format('Y-m-d'))
                    ->all()
                : $months),
        ];
        $stored = 'imports/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! Storage::disk('local')->put($stored, file_get_contents($path))) {
            throw ValidationException::withMessages([
                'file' => 'Berkas sumber tidak dapat disimpan. Periksa izin storage sebelum mengimpor.',
            ]);
        }
        try {
            return DB::transaction(function () use (
                $cycle,
                $type,
                $data,
                $months,
                $filename,
                $hash,
                $stored,
                $book,
                $header,
                $summary,
                $rows,
                $valid,
                $bomRevision,
            ) {
                $batch = ImportBatch::create([
                    'planning_cycle_id' => $cycle?->id,
                    'user_id' => auth()->id(),
                    'type' => $type,
                    'mode' => $data['mode'],
                    'status' => $summary['errors'] || $valid !== count($rows) ? 'invalid' : 'preview',
                    'base_month' => $months[0],
                    'end_month' => end($months),
                    'cycle_name' => $data['cycle_name'] ?? null,
                    'filename' => $filename,
                    'stored_path' => $stored,
                    'file_hash' => $hash,
                    'cycle_revision' => $cycle?->revision,
                    'headers' => $book['headers'],
                    'header_mapping' => $header['mapping'],
                    'summary' => $summary,
                    'total_rows' => count($rows),
                    'valid_rows' => $valid,
                    'failed_rows' => count($rows) - $valid,
                ]);
                foreach ($rows as $row) {
                    $batch->rows()->create($row);
                }
                if ($type === 'SO') {
                    $batch->update(['bom_revision' => $bomRevision]);
                }
                $this->audit->record('import.preview', $batch, null, [
                    'type' => $type,
                    'valid' => $valid,
                    'failed' => count($rows) - $valid,
                ]);

                return $batch;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($stored);
            throw $e;
        }
    }

    public function commit(ImportBatch $batch): ImportBatch
    {
        if ($batch->type === 'BOM') {
            return app(BomMasterImportService::class)->commit($batch);
        }
        if ($batch->type !== 'SO') {
            throw ValidationException::withMessages(['import' => 'Jenis import yang tersedia hanya SO dan BOM.']);
        }
        try {
            return app(CycleLockService::class)->masters(
                fn () => DB::transaction(function () use ($batch) {
                    // Lock the cycle before the batch: all writes share this ordering.
                    $cycle = $batch->planning_cycle_id
                        ? PlanningCycle::lockForUpdate()->find($batch->planning_cycle_id)
                        : null;
                    if ($batch->planning_cycle_id && ! $cycle) {
                        throw ValidationException::withMessages(['import' => 'Planning cycle telah dihapus. Unggah ulang SO ke siklus lain.']);
                    }
                    $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
                    if ($batch->status !== 'preview') {
                        throw ValidationException::withMessages([
                            'import' => 'Batch bukan preview valid atau sudah diproses.',
                        ]);
                    }
                    if ($batch->type === 'SO') {
                        app(BomMasterService::class)->assertRevision(
                            $batch->bom_revision === null ? null : (int) $batch->bom_revision,
                        );
                    }
                    if ($cycle && (int) $cycle->revision !== (int) $batch->cycle_revision) {
                        throw ValidationException::withMessages([
                            'import' => 'Data berubah setelah preview. Lakukan reprocess untuk preview terbaru.',
                        ]);
                    }
                    $data = [
                        'mode' => $batch->mode,
                        'base_month' => $batch->base_month->format('Y-m-d'),
                        'end_month' => $batch->end_month->format('Y-m-d'),
                        'cycle_name' => $batch->cycle_name,
                    ];
                    if ($errors = $this->periods->validateMode($batch->type, $data, $cycle)) {
                        throw ValidationException::withMessages(['import' => $errors]);
                    }
                    if (! $cycle) {
                        $cycle = PlanningCycle::create([
                            'name' => $batch->cycle_name,
                            'base_month' => $batch->base_month,
                            'end_month' => $batch->end_month,
                            'created_by' => auth()->id(),
                        ]);
                    }
                    $months = $batch->summary['months'];
                    $this->periods->extend($cycle, $months);
                    $periods = $cycle
                        ->periods()
                        ->whereIn('month', $months)
                        ->get()
                        ->keyBy(fn ($p) => $p->month->format('Y-m-d'));
                    $forecastBefore = app(BomConversionService::class)->forecastSnapshot($cycle, $periods->pluck('id')->all());
                    $oldBatchIds = [];
                    if ($batch->mode === 'revise') {
                        $old = SalesOrderQuantity::current()->whereHas(
                            'row',
                            fn ($q) => $q->where('planning_cycle_id', $cycle->id),
                        );
                        $old->whereIn('planning_period_id', $periods->pluck('id'));
                        $oldBatchIds = SalesOrderRow::whereIn('id', (clone $old)->select('sales_order_row_id'))
                            ->pluck('import_batch_id')
                            ->all();
                        $old->update(['superseded_at' => now()]);
                    }
                    foreach ($batch->rows()->orderBy('line_number')->cursor() as $row) {
                        if ($row->status !== 'valid') {
                            throw ValidationException::withMessages(['import' => 'Batch mengandung baris invalid.']);
                        }
                        $v = $row->normalized_values;
                        $raw = $row->raw_values;
                        if ($batch->mode === 'upsert') {
                            $oldBatchIds = [...$oldBatchIds, ...$this->supersedeSo($cycle, $periods, $v)];
                        }
                        $this->saveSo($batch, $cycle, $periods, $row->line_number, $v, $raw);
                        $row->update(['status' => 'committed']);
                    }
                    $batch->update([
                        'planning_cycle_id' => $cycle->id,
                        'status' => 'committed',
                        'summary' => [...$batch->summary, 'forecast_before' => $forecastBefore],
                        'committed_at' => now(),
                        'failure_message' => null,
                    ]);
                    foreach (array_unique($oldBatchIds) as $id) {
                        $oldBatch = ImportBatch::findOrFail($id);
                        $active = SalesOrderQuantity::current()
                            ->whereHas('row', fn ($q) => $q->where('import_batch_id', $id))
                            ->exists();
                        $oldBatch->update(['status' => $active ? 'partially_superseded' : 'superseded']);
                    }
                    $cycle->increment('revision');
                    $this->audit->record('import.commit', $batch, null, [
                        'cycle' => $cycle->id,
                        'mode' => $batch->mode,
                        'superseded_batches' => array_values(array_unique($oldBatchIds)),
                        'months' => $months,
                    ]);

                    return $batch;
                }, 3),
            );
        } catch (ValidationException $e) {
            $this->audit->record('import.commit_rejected', $batch, null, ['errors' => $e->errors()]);
            throw $e;
        } catch (Throwable $e) {
            report($e);
            $batch->fresh()?->update([
                'status' => 'failed',
                'failure_message' => 'Commit gagal. Seluruh perubahan operasional dibatalkan. Reprocess untuk mencoba kembali.',
            ]);
            $this->audit->record('import.failed', $batch, null, ['message' => 'Database transaction rolled back']);
            throw ValidationException::withMessages([
                'import' => 'Commit gagal dan transaksi dibatalkan. Periksa log internal, lalu reprocess batch.',
            ]);
        }
    }

    protected function supersedeSo(PlanningCycle $cycle, $periods, array $values): array
    {
        $periodIds = $periods->toBase()->only(array_keys($values['months']))->pluck('id')->all();
        $rowIds = app(SalesOrderDataService::class)
            ->identityRows($cycle, new SalesOrderRow($values), $periodIds)
            ->pluck('so.id');
        $old = SalesOrderQuantity::current()
            ->whereIn('sales_order_row_id', $rowIds)
            ->whereIn('planning_period_id', $periodIds);
        $batchIds = SalesOrderRow::whereIn('id', (clone $old)->select('sales_order_row_id'))
            ->pluck('import_batch_id')->all();
        $old->update(['superseded_at' => now()]);

        return $batchIds;
    }

    protected function saveSo($batch, $cycle, $periods, int $line, array $v, array $raw): void
    {
        if (
            ! BomMaster::currentMaster()
                ->where('part_no_fg_erp', $v['erp_no'])
                ->get()
                ->contains(fn ($bom) => $bom->part_no_fg_erp === $v['erp_no'])
        ) {
            throw ValidationException::withMessages([
                'import' => "FG '{$v['erp_no']}' tidak memiliki master BOM aktif. Ulangi preview.",
            ]);
        }
        $row = SalesOrderRow::create([
            ...collect($v)->except('months')->all(),
            'import_batch_id' => $batch->id,
            'planning_cycle_id' => $cycle->id,
            'source_line' => $line,
            'raw_values' => $raw,
        ]);
        foreach ($v['months'] as $m => $q) {
            $row->quantities()->create(['planning_period_id' => $periods[$m]->id, 'quantity' => $q['quantity']]);
        }
    }

    public function reprocess(ImportBatch $batch): ImportBatch
    {
        $batch = $batch->fresh() ?? $batch;
        if ($batch->type === 'SO' && isset($batch->summary['deleted_cycle'])) {
            throw ValidationException::withMessages([
                'import' => 'Planning cycle telah dihapus. Unduh file sumber lalu unggah ulang SO ke siklus lain.',
            ]);
        }
        if (! $batch->stored_path || ! Storage::disk('local')->exists($batch->stored_path)) {
            throw ValidationException::withMessages(['import' => 'Berkas sumber tidak tersedia. Upload ulang.']);
        }
        if ($batch->type === 'BOM') {
            return $this->preview('BOM', [], Storage::disk('local')->path($batch->stored_path), $batch->filename);
        }
        $mode = $batch->mode;
        if ($batch->committed_at && in_array($mode, ['new', 'continue'], true)) {
            $mode = 'upsert';
        }

        return $this->preview(
            $batch->type,
            [
                'mode' => $mode,
                'planning_cycle_id' => $batch->planning_cycle_id,
                'base_month' => $batch->base_month->format('Y-m-d'),
                'end_month' => $batch->end_month->format('Y-m-d'),
                'cycle_name' => $batch->cycle_name,
                'allow_duplicate' => (bool) $batch->committed_at || ($batch->summary['allow_duplicate'] ?? false),
            ],
            Storage::disk('local')->path($batch->stored_path),
            $batch->filename,
        );
    }
}
