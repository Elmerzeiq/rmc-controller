<?php

namespace App\Services;

use App\Models\ImportBatch;
use App\Models\PlanningState;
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

    public function preview(string $type, array $data, UploadedFile|string $file, ?string $filename = null, ?ImportBatch $targetBatch = null): ImportBatch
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
            $months = $this->periods->range($data['base_month'], $data['end_month']);
            $chunks = $this->workbook->readSoChunks($path, $months, $data['sheet_name'] ?? null);
            $chunks->rewind();
            $book = $chunks->current();
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages([
                'file' => 'Workbook tidak dapat dibaca. Pastikan format Excel valid dan tidak diproteksi.',
            ]);
        }
        $sheetName = $book['sheet_name'];
        $sheetIndex = $book['sheet_index'];
        $planning = PlanningState::current();
        $header = $this->mapper->map($book['headers'], $type, $months);
        if ($header['errors']) {
            throw ValidationException::withMessages(['file' => $header['errors']]);
        }
        $indexes = array_flip(array_keys($header['mapping']));
        $project = static fn (array $values) => array_values(array_intersect_key($values, $indexes));
        $book['ignored_column_count'] = count($book['headers']) - count($indexes);
        $book['headers'] = $project($book['headers']);
        $header['mapping'] = array_values($header['mapping']);
        $errors = $this->periods->validateMode($type, $data);
        $hash = hash_file('sha256', $path);
        $duplicate = ImportBatch::where('type', $type)->where('file_hash', $hash)
            ->whereDate('base_month', $months[0])->whereDate('end_month', end($months))->whereNotNull('committed_at')
            ->where(function ($query) use ($sheetName, $sheetIndex) {
                $query->where('summary->sheet_name', $sheetName);
                if ($sheetIndex === 0) {
                    $query->orWhereNull('summary->sheet_name');
                }
            })->exists();
        $allowDuplicate = in_array($data['mode'], ['upsert', 'revise'], true) && ! empty($data['allow_duplicate']);
        if ($duplicate && ! $allowDuplicate) {
            $errors[] =
                'File dan rentang ini sudah diimpor. Untuk memakai ulang file, pilih Tambah/perbarui SO atau Revisi seluruh data dan izinkan file yang sama secara eksplisit.';
        }
        $old = $this->diff->existing($type, $months);
        // Spill normalized source rows to private temporary storage instead of retaining them all in RAM.
        $spool = new \SplTempFileObject(2 * 1024 * 1024);
        $total = 0;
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
        foreach ($chunks as $chunk) {
            foreach ($chunk['rows'] as $row) {
                $raw = $project($row['raw']);
                if (! count(array_filter($raw, fn ($value) => $value !== null && $value !== ''))) {
                    continue;
                }
                $row['raw'] = $raw;
                $row['formatted'] = $project($row['formatted']);
                $row['errors'] = $project($row['errors_by_column']);
                $values = ['months' => array_fill_keys($months, ['quantity' => '0.000000'])];
                $rowErrors = $row['errors'];
                $warnings = [];
                foreach ($header['mapping'] as $i => $map) {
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
                            true,
                        );
                    } elseif (isset($map['month']) && in_array($map['month'], $months, true)) {
                        $quantity = $this->validator->soQuantity($value, $label, $rowErrors);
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
                        $rowErrors[] = 'Qty seluruh bulan terpilih wajib diisi. Isi 0 jika qty nol.';
                    }
                }
                if (! $rowErrors) {
                    $valid++;
                }
                $normalized = [
                    'line_number' => $row['line'],
                    'status' => $rowErrors ? 'invalid' : 'valid',
                    'raw_values' => $row['raw'],
                    'normalized_values' => $values,
                    'errors' => $rowErrors,
                    'warnings' => $warnings,
                    'differences' => [],
                ];
                $encoded = json_encode($normalized, JSON_THROW_ON_ERROR)."\n";
                if ($spool->fwrite($encoded) !== strlen($encoded)) {
                    throw ValidationException::withMessages(['file' => 'Penyimpanan sementara import tidak cukup. Periksa ruang disk server.']);
                }
                $total++;
            }
            if ($targetBatch) {
                app(ImportProgressService::class)->reading($targetBatch, $chunk, $total, $valid);
            }
        }
        if ($total === 0) {
            throw ValidationException::withMessages(['file' => 'Workbook tidak memiliki baris data pada kolom yang sesuai template.']);
        }
        if ($targetBatch) {
            app(ImportProgressService::class)->finalizing($targetBatch);
        }
        unset($chunk, $row, $normalized);
        $groups = $this->groupSoRows($this->spooledRows($spool));
        $grouping = ['effective_rows' => count($groups), 'merged_rows' => 0, 'duplicate_rows' => 0, 'groups' => []];
        foreach ($groups as $key => $group) {
            $groupDifferences = [];
            foreach ($group['values']['months'] as $month => $incoming) {
                $previous = $old[$key]['months'][$month] ?? null;
                $totals[$month]['after'] = bcadd($totals[$month]['after'] ?? '0', $incoming['quantity'], 6);
                if ($data['mode'] === 'upsert' && $previous !== null) {
                    $totals[$month]['after'] = bcsub($totals[$month]['after'], $previous['quantity'], 6);
                }
                if ($previous !== null || $data['mode'] === 'revise') {
                    $groupDifferences[$month] = ['before' => $previous, 'after' => $incoming];
                }
            }
            $groups[$key]['differences'] = $groupDifferences;
            if (count($group['source_lines']) < 2) {
                continue;
            }
            $grouping['merged_rows'] += count($group['counted_lines']) - 1;
            $grouping['duplicate_rows'] += count($group['duplicate_lines']);
            $grouping['groups'][] = collect($group)->only([
                'values', 'source_lines', 'counted_lines', 'duplicate_lines',
            ])->all();
        }
        $removed = $data['mode'] === 'upsert'
            ? []
            : array_values(array_map(fn ($x) => $x['identity'], array_diff_key($old, $groups)));
        $summary = [
            'errors' => array_values(array_unique($errors)),
            'months' => $months,
            'ignored_column_count' => $book['ignored_column_count'],
            'totals' => $totals,
            'removed_rows' => $removed,
            'allow_duplicate' => $allowDuplicate,
            'duplicate_detected' => $duplicate,
            'so_grouping' => $grouping,
            'sheet' => 'Sheet '.$sheetName.'; header pada baris 1.',
            'sheet_name' => $sheetName,
            'roll_forward_affected' => $data['mode'] === 'upsert'
                ? $months
                : ($planning
                ? $planning
                    ->periods()
                    ->where('month', '>=', $months[0])
                    ->orderBy('month')
                    ->pluck('month')
                    ->map(fn ($m) => $m->format('Y-m-d'))
                    ->all()
                : $months),
        ];
        $stored = 'imports/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => 'Berkas sumber tidak dapat dibaca.']);
        }
        try {
            if (! Storage::disk('local')->put($stored, $stream)) {
                throw ValidationException::withMessages(['file' => 'Berkas sumber tidak dapat disimpan. Periksa izin storage sebelum mengimpor.']);
            }
        } finally {
            fclose($stream);
        }
        try {
            return DB::transaction(function () use (
                $planning,
                $type,
                $data,
                $months,
                $filename,
                $hash,
                $stored,
                $book,
                $header,
                $summary,
                $spool,
                $groups,
                $total,
                $valid,
                $bomRevision,
                $targetBatch,
            ) {
                $attributes = [

                    'user_id' => auth()->id(),
                    'type' => $type,
                    'mode' => $data['mode'],
                    'status' => $summary['errors'] || $valid !== $total ? 'invalid' : 'preview',
                    'base_month' => $months[0],
                    'end_month' => end($months),

                    'filename' => $filename,
                    'stored_path' => $stored,
                    'file_hash' => $hash,
                    'planning_revision' => $planning?->revision,
                    'headers' => $book['headers'],
                    'header_mapping' => $header['mapping'],
                    'summary' => $summary,
                    'total_rows' => $total,
                    'valid_rows' => $valid,
                    'failed_rows' => $total - $valid,
                ];
                if ($targetBatch) {
                    $targetBatch->update($attributes);
                    $batch = $targetBatch;
                } else {
                    $batch = ImportBatch::create($attributes);
                }
                $records = [];
                foreach ($this->spooledRows($spool) as $row) {
                    $key = $this->diff->identity('SO', $row['normalized_values']);
                    $group = $groups[$key] ?? null;
                    if ($row['status'] === 'valid' && $group) {
                        $row['differences'] = $group['differences'];
                        if (count($group['source_lines']) > 1) {
                            $line = $row['line_number'];
                            $row['warnings'][] = in_array($line, $group['duplicate_lines'], true)
                                ? 'Qty seluruh bulan terpilih sama dengan baris lain dalam identitas ini; dihitung sekali. Lihat hasil pengelompokan SO.'
                                : (count($group['counted_lines']) === 1
                                    ? 'Qty seluruh bulan terpilih pada baris '.implode(', ', $group['source_lines']).' sama; dihitung sekali. Lihat hasil pengelompokan SO.'
                                    : 'Identitas yang sama digabung dari baris '.implode(', ', $group['counted_lines']).'; qty bulanan berbeda dijumlahkan. Lihat hasil pengelompokan SO.');
                        }
                    }
                    $records[] = $row;
                    if (count($records) === 500) {
                        $batch->storePreviewRows($records);
                        $records = [];
                    }
                }
                if ($records) {
                    $batch->storePreviewRows($records);
                }
                if ($type === 'SO') {
                    $batch->update(['bom_revision' => $bomRevision]);
                }
                $this->audit->record('import.preview', $batch, null, [
                    'type' => $type,
                    'valid' => $valid,
                    'failed' => $total - $valid,
                ]);

                return $batch;
            });
        } catch (Throwable $e) {
            Storage::disk('local')->delete($stored);
            throw $e;
        }
    }

    public function commit(ImportBatch $batch, bool $queued = false): ImportBatch
    {
        return AuditLogService::batch(fn () => $this->commitActivity($batch, $queued));
    }

    private function commitActivity(ImportBatch $batch, bool $queued): ImportBatch
    {
        if ($batch->type === 'BOM') {
            return app(BomMasterImportService::class)->commit($batch);
        }
        if ($batch->type !== 'SO') {
            throw ValidationException::withMessages(['import' => 'Jenis import yang tersedia hanya SO dan BOM.']);
        }
        try {
            return app(PlanningLockService::class)->masters(
                fn () => DB::transaction(function () use ($batch, $queued) {
                    $planning = PlanningState::lockForUpdate()->findOrFail(1);
                    $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
                    if ($batch->status !== ($queued ? 'committing' : 'preview')) {
                        throw ValidationException::withMessages([
                            'import' => 'Batch bukan preview valid atau sudah diproses.',
                        ]);
                    }
                    if ($batch->type === 'SO') {
                        app(BomMasterService::class)->assertRevision(
                            $batch->bom_revision === null ? null : (int) $batch->bom_revision,
                        );
                    }
                    if ($batch->planning_revision === null || (int) $planning->revision !== (int) $batch->planning_revision) {
                        throw ValidationException::withMessages([
                            'import' => 'Data berubah setelah preview. Lakukan reprocess untuk preview terbaru.',
                        ]);
                    }
                    $data = [
                        'mode' => $batch->mode,
                        'base_month' => $batch->base_month->format('Y-m-d'),
                        'end_month' => $batch->end_month->format('Y-m-d'),

                    ];
                    if ($errors = $this->periods->validateMode($batch->type, $data)) {
                        throw ValidationException::withMessages(['import' => $errors]);
                    }
                    $months = $batch->summary['months'];
                    $requiredErrors = [];
                    foreach ($batch->rows()->select(['id', 'normalized_values'])->lazyById(500) as $sourceRow) {
                        $values = $sourceRow->normalized_values;
                        foreach (ExcelHeaderMapper::SO as $label => $field) {
                            $this->validator->text($values[$field] ?? null, $label, $requiredErrors, true);
                        }
                        foreach ($months as $month) {
                            $this->validator->soQuantity($values['months'][$month]['quantity'] ?? null, 'Qty '.$month, $requiredErrors, false);
                        }
                    }
                    if ($requiredErrors) {
                        throw ValidationException::withMessages(['import' => $requiredErrors]);
                    }
                    $this->periods->extend($months);
                    $periods = $planning
                        ->periods()
                        ->whereIn('month', $months)
                        ->get()
                        ->keyBy(fn ($p) => $p->month->format('Y-m-d'));
                    $forecastBefore = app(BomConversionService::class)->forecastSnapshot($planning, $periods->pluck('id')->all());
                    $notifications = app(WorkspaceNotificationService::class);
                    $soBefore = $notifications->soSnapshot($periods);
                    $missingBomBefore = app(WorkspaceNotificationService::class)->missingBomSnapshot();
                    $oldBatchIds = [];
                    if ($batch->mode === 'revise') {
                        $old = SalesOrderQuantity::current();
                        $old->whereIn('planning_period_id', $periods->pluck('id'));
                        $oldBatchIds = SalesOrderRow::whereIn('id', (clone $old)->select('sales_order_row_id'))
                            ->pluck('import_batch_id')
                            ->all();
                        $old->update(['superseded_at' => now()]);
                    }
                    if ($batch->rows()->where('status', '!=', 'valid')->exists()) {
                        throw ValidationException::withMessages(['import' => 'Batch mengandung baris invalid.']);
                    }
                    $groups = $this->groupSoRows($batch->rows()
                        ->select(['id', 'line_number', 'status', 'normalized_values'])->lazyById(500));
                    if ($batch->mode === 'upsert') {
                        $oldBatchIds = $this->supersedeSoBatch($periods, $groups);
                    }
                    foreach (array_chunk($groups, 500) as $chunk) {
                        $this->saveSoBatch($batch, $periods, $chunk);
                    }
                    $batch->rows()->update(['status' => 'committed']);
                    $batch->update([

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
                    $planning->increment('revision');
                    $notifications->soChanged($periods, $soBefore);
                    app(WorkspaceNotificationService::class)->missingBomChanged($missingBomBefore);
                    $this->audit->record('import.commit', $batch, null, [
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

    /** Iterate temporary source rows without creating a full array. */
    protected function spooledRows(\SplFileObject $spool): \Generator
    {
        $spool->rewind();
        while (! $spool->eof()) {
            $line = $spool->fgets();
            if ($line === false || $line === '') {
                continue;
            }
            yield json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        }
    }

    /**
     * Count each distinct monthly quantity vector once per SO identity, then sum those vectors.
     * Both preview and commit use source values, so reprocessing never sums an existing aggregate again.
     */
    protected function groupSoRows(iterable $rows): array
    {
        $groups = [];
        $seen = [];
        foreach ($rows as $index => $row) {
            if ($row['status'] !== 'valid') {
                continue;
            }
            $values = $row['normalized_values'];
            $key = $this->diff->identity('SO', $values);
            $quantities = [];
            foreach ($values['months'] as $month => $incoming) {
                if (isset($incoming['quantity'])) {
                    $quantities[$month] = bcadd($incoming['quantity'], '0', 6);
                }
            }
            ksort($quantities);
            $fingerprint = hash('sha256', json_encode($quantities));
            $groups[$key] ??= [
                'line_number' => $row['line_number'],
                'values' => [...$values, 'months' => []],
                'source_lines' => [], 'counted_lines' => [], 'duplicate_lines' => [],
            ];
            $groups[$key]['source_lines'][] = $row['line_number'];
            if (isset($seen[$key][$fingerprint])) {
                $groups[$key]['duplicate_lines'][] = $row['line_number'];

                continue;
            }
            $seen[$key][$fingerprint] = true;
            $groups[$key]['counted_lines'][] = $row['line_number'];
            foreach ($quantities as $month => $quantity) {
                $total = bcadd($groups[$key]['values']['months'][$month]['quantity'] ?? '0', $quantity, 6);
                if (bccomp($total, '99999999999999.999999', 6) > 0) {
                    throw ValidationException::withMessages([
                        'import' => 'Total qty gabungan pada '.$month.' melebihi kapasitas penyimpanan. Periksa baris '
                            .implode(', ', $groups[$key]['counted_lines']).'.',
                    ]);
                }
                $groups[$key]['values']['months'][$month] = ['quantity' => $total];
            }
        }

        return $groups;
    }

    protected function supersedeSoBatch($periods, array $groups): array
    {
        $incoming = [];
        foreach ($groups as $key => $group) {
            foreach (array_keys($group['values']['months']) as $month) {
                $incoming[$key][$periods[$month]->id] = true;
            }
        }
        $columns = array_map(fn ($field) => 'so.'.$field, ImportDiffService::SO_IDENTITY);
        $existing = DB::table('sales_order_quantities as quantity')
            ->join('sales_order_rows as so', 'so.id', '=', 'quantity.sales_order_row_id')
            ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')
            ->where('batch.type', 'SO')
            ->whereNotNull('batch.committed_at')
            ->whereNull('quantity.superseded_at')
            ->whereIn('quantity.planning_period_id', $periods->pluck('id')->all())
            ->select(['quantity.id', 'quantity.planning_period_id', 'so.import_batch_id', ...$columns])
            ->lazyById(500, 'quantity.id', 'id');
        $quantityIds = [];
        $batchIds = [];
        foreach ($existing as $quantity) {
            $key = $this->diff->identity('SO', (array) $quantity);
            if (isset($incoming[$key][$quantity->planning_period_id])) {
                $quantityIds[] = $quantity->id;
                $batchIds[$quantity->import_batch_id] = $quantity->import_batch_id;
                if (count($quantityIds) === 500) {
                    SalesOrderQuantity::current()->whereIn('id', $quantityIds)->update(['superseded_at' => now()]);
                    $quantityIds = [];
                }
            }
        }
        $timestamp = now();
        foreach (array_chunk($quantityIds, 500) as $ids) {
            SalesOrderQuantity::current()->whereIn('id', $ids)->update(['superseded_at' => $timestamp]);
        }

        return array_values($batchIds);
    }

    protected function saveSoBatch(ImportBatch $batch, $periods, array $groups): void
    {
        $timestamp = $batch->freshTimestampString();
        $records = [];
        $rawValues = $batch->rows()->whereIn('line_number', array_column($groups, 'line_number'))->pluck('raw_values', 'line_number');
        foreach ($groups as $group) {
            $row = new SalesOrderRow([
                ...collect($group['values'])->except('months')->all(),
                'import_batch_id' => $batch->id,
                'source_line' => $group['line_number'],
                'raw_values' => $rawValues[$group['line_number']],
            ]);
            $row->created_at = $timestamp;
            $row->updated_at = $timestamp;
            $records[] = $row->getAttributes();
        }
        SalesOrderRow::query()->insert($records);

        // Resolve generated IDs by source line, never by assuming consecutive IDs.
        $rowIds = SalesOrderRow::where('import_batch_id', $batch->id)
            ->whereIn('source_line', array_column($groups, 'line_number'))
            ->pluck('id', 'source_line');
        $quantities = [];
        foreach ($groups as $group) {
            foreach ($group['values']['months'] as $month => $quantity) {
                $quantities[] = [
                    'sales_order_row_id' => $rowIds[$group['line_number']],
                    'planning_period_id' => $periods[$month]->id,
                    // Bulk inserts bypass the model's saving hook; preserve its rounding.
                    'quantity' => ImportCalculationFormula::roundToInteger((string) $quantity['quantity']),
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
                if (count($quantities) === 500) {
                    SalesOrderQuantity::query()->insert($quantities);
                    $quantities = [];
                }
            }
        }
        if ($quantities) {
            SalesOrderQuantity::query()->insert($quantities);
        }
    }

    public function reprocess(ImportBatch $batch): ImportBatch
    {
        $batch = $batch->fresh() ?? $batch;
        if (! $batch->stored_path || ! Storage::disk('local')->exists($batch->stored_path)) {
            throw ValidationException::withMessages(['import' => 'Berkas sumber tidak tersedia. Upload ulang.']);
        }
        if ($batch->type === 'BOM') {
            return $this->preview('BOM', [], Storage::disk('local')->path($batch->stored_path), $batch->filename);
        }
        $mode = $batch->mode;
        if ($mode === 'new' || ($batch->committed_at && $mode === 'continue')) {
            $mode = 'upsert';
        }

        $sourcePath = Storage::disk('local')->path($batch->stored_path);
        $sheetName = $batch->summary['sheet_name'] ?? null;
        if ($sheetName === null) {
            // Legacy SO batches always read the first worksheet.
            $months = $this->periods->range($batch->base_month->format('Y-m-d'), $batch->end_month->format('Y-m-d'));
            $sheetName = $this->workbook->inspectSoSheets($sourcePath, $months)['sheets'][0]['name'];
        }

        return $this->preview(
            $batch->type,
            [
                'mode' => $mode,

                'base_month' => $batch->base_month->format('Y-m-d'),
                'end_month' => $batch->end_month->format('Y-m-d'),

                'sheet_name' => $sheetName,
                'allow_duplicate' => (bool) $batch->committed_at || ($batch->summary['allow_duplicate'] ?? false),
            ],
            Storage::disk('local')->path($batch->stored_path),
            $batch->filename,
        );
    }
}
