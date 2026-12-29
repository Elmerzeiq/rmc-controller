<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\BomReference;
use App\Models\ImportBatch;
use App\Models\ImportBatchRow;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class BomMasterImportService
{
    public function __construct(
        private WorkbookService $workbook,
        private ExcelHeaderMapper $mapper,
        private ImportValidationService $validator,
        private ImportDiffService $diff,
        private BomMasterService $master,
        private AuditLogService $audit,
    ) {}

    /** Console compatibility; HTTP uploads are handled by QueuedBomImportService. */
    public function preview(array $data, UploadedFile|string $file, ?string $filename = null): ImportBatch
    {
        $batch = $this->stage($file, $filename);
        try {
            return $this->previewStored($batch);
        } catch (Throwable $e) {
            $batch->rows()->delete();
            $batch->delete();
            Storage::disk('local')->delete($batch->stored_path);
            throw $e;
        }
    }

    public function stage(UploadedFile|string $file, ?string $filename = null): ImportBatch
    {
        $path = is_string($file) ? $file : $file->getRealPath();
        $filename ??= is_string($file) ? basename($file) : $file->getClientOriginalName();
        $stored = 'imports/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $stream = fopen($path, 'rb');
        if ($stream === false) {
            throw ValidationException::withMessages(['file' => 'Berkas sumber tidak dapat dibaca.']);
        }
        try {
            if (! Storage::disk('local')->put($stored, $stream)) {
                throw ValidationException::withMessages(['file' => 'Berkas sumber tidak dapat disimpan.']);
            }

            return ImportBatch::create([
                'type' => 'BOM', 'mode' => 'master', 'status' => 'queued', 'user_id' => auth()->id(),
                'filename' => $filename, 'file_hash' => hash_file('sha256', $path), 'stored_path' => $stored,
                'headers' => [], 'header_mapping' => [], 'summary' => ['master_bom' => true],
            ]);
        } catch (Throwable $e) {
            Storage::disk('local')->delete($stored);
            throw $e;
        } finally {
            fclose($stream);
        }
    }

    public function previewStored(ImportBatch $batch): ImportBatch
    {
        $batch->update(['status' => 'processing', 'bom_revision' => $this->master->revision(), 'failure_message' => null]);
        $caseRefs = $this->master->caseReferences();
        $inactiveUnits = $this->master->inactiveUnits();
        $existing = $this->existingIds();
        $header = null;
        $total = $valid = $ignored = 0;
        try {
            foreach ($this->workbook->readChunks(Storage::disk('local')->path($batch->stored_path)) as $book) {
                if ($header === null) {
                    $header = $this->mapper->map($book['headers'], 'BOM', []);
                    if ($header['errors']) {
                        throw ValidationException::withMessages(['file' => $header['errors']]);
                    }
                    $columns = array_keys($header['mapping']);
                    $ignored = count($book['headers']) - count($columns);
                    $batch->update(['headers' => array_values(array_intersect_key($book['headers'], array_flip($columns))),
                        'header_mapping' => array_values($header['mapping'])]);
                }
                if (! $book['rows']) {
                    continue;
                }
                $columns = array_keys($header['mapping']);
                $rows = [];
                foreach ($book['rows'] as $row) {
                    $project = static fn (array $values) => array_values(array_intersect_key($values, array_flip($columns)));
                    $raw = $project($row['raw']);
                    if (! count(array_filter($raw, fn ($value) => $value !== null && $value !== ''))) {
                        continue;
                    }
                    $row['raw'] = $raw;
                    $row['formatted'] = $project($row['formatted']);
                    $row['errors'] = $project($row['errors_by_column']);
                    $normalized = $this->normalizeRow($row, array_values($header['mapping']), $caseRefs, $inactiveUnits);
                    $rows[] = $normalized;
                    $valid += $normalized['status'] === 'valid' ? 1 : 0;
                }
                $ids = [];
                foreach ($rows as $row) {
                    $key = $this->diff->identity('BOM', $row['normalized_values']);
                    if (isset($existing[$key])) {
                        $ids[] = $existing[$key];
                    }
                }
                $oldRows = $ids ? BomMaster::whereIn('id', array_unique($ids))->get()->keyBy('id') : collect();
                foreach ($rows as &$row) {
                    $key = $this->diff->identity('BOM', $row['normalized_values']);
                    $old = isset($existing[$key]) ? $oldRows->get($existing[$key]) : null;
                    $row['differences']['before'] = $old?->only(array_values(ExcelHeaderMapper::BOM));
                }
                unset($row, $oldRows);
                $batch->storePreviewRows($rows);
                $total += count($rows);
                app(ImportProgressService::class)->reading($batch, $book, $total, $valid);
                unset($rows, $book);
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            throw ValidationException::withMessages(['file' => 'Workbook tidak dapat dibaca atau disimpan. Periksa log server.']);
        }
        if ($total === 0) {
            throw ValidationException::withMessages(['file' => 'Workbook tidak memiliki baris data pada kolom yang sesuai template.']);
        }

        app(ImportProgressService::class)->finalizing($batch);

        return $this->finalizePreview($batch, $existing, $ignored);
    }

    private function existingIds(): array
    {
        $existing = [];
        foreach (BomMaster::where('is_current', true)->lazyById(500) as $item) {
            $existing[$this->diff->identity('BOM', $item->toArray())] = $item->id;
        }

        return $existing;
    }

    private function normalizeRow(array $row, array $mapping, array &$caseRefs, array $inactiveUnits): array
    {
        $values = ['price' => null];
        $errors = $row['errors'];
        $warnings = [];
        foreach ($mapping as $i => $map) {
            $field = $map['field'];
            $value = $this->workbook->scalar($row['raw'][$i] ?? null);
            $values[$field] = $field === 'ukuran_material'
                ? $this->validator->integer($value, $map['header'], $errors, true)
                : ($field === 'use'
                    ? $this->validator->bomUse($value, $map['header'], $errors)
                    : (in_array($field, ['snp', 'rasio_ng', 'price'], true)
                        ? ($field === 'snp' ? $this->validator->bomSnp($value, $map['header'], $errors) : $this->validator->number($value, $map['header'], $errors, $field === 'price', true))
                    : $this->validator->text(
                        is_numeric($value) && ! is_array($row['raw'][$i] ?? null)
                            ? $row['formatted'][$i] ?? $value
                            : $value,
                        $map['header'],
                        $errors,
                        true,
                        match ($field) {
                            'specification' => 1000,
                            'category' => 100,
                            default => 255,
                        },
                    )));
        }
        $values['div'] = DivisionManagementService::normalize($values['div'] ?? null);
        $values['customer'] = CustomerManagementService::normalize($values['customer'] ?? null);
        $values['supplier_raw'] = SupplierManagementService::normalize($values['supplier_raw'] ?? null);
        $values['status'] = BomStatusManagementService::normalize($values['status'] ?? null);
        foreach (array_keys(BomReference::definitions()) as $field) {
            if (isset($values[$field]) && mb_strlen($values[$field]) > 255) {
                $errors[] = strtoupper($field).' lebih dari 255 karakter.';
            }
        }
        $values['category'] = isset($values['category']) ? mb_strtoupper($values['category']) : null;
        if ($values['category'] !== null && mb_strlen($values['category']) > 100) {
            $errors[] = 'CATEGORY lebih dari 100 karakter.';
        }
        $values['validasi_so'] = null;
        $values['source'] = strtoupper(trim($values['source'] ?? ''));
        if (! in_array($values['source'], ['LOCAL', 'IMPORT'], true)) {
            $errors[] = 'SOURCE harus LOCAL atau IMPORT.';
        }
        $errors = [...$errors, ...$this->master->caseErrors($values, $caseRefs)];
        $values['unit'] = UnitManagementService::normalize($values['unit'] ?? null);
        $errors = [...$errors, ...$this->master->unitErrors($values['unit'], $inactiveUnits)];

        return [
            'line_number' => $row['line'],
            'status' => $errors ? 'invalid' : 'valid',
            'raw_values' => $row['raw'],
            'normalized_values' => $values,
            'errors' => $errors,
            'warnings' => $warnings,
            'differences' => ['before' => null, 'after' => $values],
        ];
    }

    private function finalizePreview(ImportBatch $batch, array $existing, int $ignored): ImportBatch
    {
        $plan = app(BomImportSizePlanner::class)->plan($batch);
        $groups = [];
        $unchanged = 0;
        $updates = [];
        foreach ($batch->rows()->lazyById(500)->chunk(500) as $sourceRows) {
            $ids = [];
            foreach ($sourceRows as $sourceRow) {
                $candidate = $sourceRow->normalized_values;
                $part = $candidate['part_no_old'] ?? null;
                if ($part !== null && $part !== '' && ($candidate['ukuran_material'] ?? null) === null
                    && isset($plan['sizes']['part:'.$part])) {
                    $candidate['ukuran_material'] = $plan['sizes']['part:'.$part];
                }
                $key = $this->diff->identity('BOM', $candidate);
                if (isset($existing[$key])) {
                    $ids[] = $existing[$key];
                }
            }
            $oldRows = $ids ? BomMaster::whereIn('id', array_unique($ids))->get()->keyBy('id') : collect();
            foreach ($sourceRows as $row) {
                if ($row->status !== 'valid') {
                    continue;
                }
                $values = $row->normalized_values;
                $warnings = $row->warnings;
                $part = $values['part_no_old'] ?? null;
                $key = 'part:'.$part;
                if ($part !== null && $part !== '') {
                    if (isset($plan['sizes'][$key]) && ($values['ukuran_material'] ?? null) === null) {
                        $values['ukuran_material'] = $plan['sizes'][$key];
                        $warnings[] = 'UKURAN MATERIAL diisi otomatis '.$values['ukuran_material']." dari PART NO OLD '$part' yang sama.";
                    } elseif (! isset($plan['sizes'][$key]) && count($plan['known'][$key] ?? []) > 1) {
                        $warnings[] = "PART NO OLD '$part' memiliki ukuran berbeda (".implode(', ', array_keys($plan['known'][$key]))
                            .'). Ukuran yang kosong tidak diisi otomatis; tentukan ukurannya sendiri.';
                    }
                    if ($count = $plan['incomplete'][$key] ?? 0) {
                        $warnings[] = $count.' baris BOM lama belum lengkap dan tidak ikut diperbarui otomatis. Lengkapi seluruh field wajib saat merevisi baris tersebut.';
                    }
                }
                $identity = $this->diff->identity('BOM', $values);
                if (! isset($groups[$identity])) {
                    $old = isset($existing[$identity]) ? $oldRows->get($existing[$identity]) : null;
                    $same = $old && $old->is_active && $this->sameBomInputs($values, $old->toArray());
                    $groups[$identity] = ['first_id' => $row->id, 'first_line' => $row->line_number,
                        'duplicate_lines' => [], 'unchanged' => $same];
                    $unchanged += $same ? 1 : 0;
                } else {
                    $group = $groups[$identity];
                    $groups[$identity]['duplicate_lines'][] = $row->line_number;
                    $warnings[] = 'Data BOM sama persis dengan baris '.$group['first_line'].'; digabung menjadi satu baris master BOM.';
                }
                if ($groups[$identity]['unchanged']) {
                    $warnings[] = 'Data sama dengan BOM master aktif; baris baru tidak akan dibuat.';
                }
                $row->fill(['normalized_values' => $values, 'warnings' => $warnings,
                    'differences' => [...$row->differences, 'after' => $values]]);
                $row->updated_at = $row->freshTimestampString();
                $updates[] = $row->getAttributes();
                if (count($updates) === 500) {
                    $this->savePreviewUpdates($updates);
                }
            }
        }
        $this->savePreviewUpdates($updates);
        foreach ($groups as $group) {
            if (! $group['duplicate_lines']) {
                continue;
            }
            $first = $batch->rows()->findOrFail($group['first_id']);
            $first->update(['warnings' => [...$first->warnings, ...array_map(
                fn ($line) => 'Baris '.$line.' sama persis dan digabung ke baris ini; disimpan sekali.',
                $group['duplicate_lines'],
            )]]);
        }
        $duplicates = array_values(array_map(fn ($group) => ['first_line' => $group['first_line'],
            'duplicate_lines' => $group['duplicate_lines']], array_filter($groups, fn ($group) => $group['duplicate_lines'])));

        return DB::transaction(function () use ($batch, $groups, $unchanged, $duplicates, $plan, $ignored) {
            $batch->update(['status' => $batch->failed_rows ? 'invalid' : 'preview', 'summary' => [
                'bom_grouping' => ['effective_rows' => count($groups), 'commit_rows' => count($groups) - $unchanged,
                    'unchanged_rows' => $unchanged,
                    'duplicate_rows' => array_sum(array_map(fn ($group) => count($group['duplicate_lines']), $groups)),
                    'groups' => $duplicates],
                'material_size_updates' => $plan['updates'], 'months' => [], 'totals' => [], 'removed_rows' => [],
                'ignored_column_count' => $ignored, 'master_bom' => true,
                'sheet' => 'Worksheet pertama; header pada baris 1.', 'roll_forward_affected' => [],
            ]]);
            $this->audit->record('import.preview', $batch, null, ['type' => 'BOM',
                'valid' => $batch->valid_rows, 'failed' => $batch->failed_rows]);

            return $batch;
        });
    }

    private function savePreviewUpdates(array &$records): void
    {
        if ($records) {
            ImportBatchRow::query()->upsert($records, ['id'], ['normalized_values', 'warnings', 'differences', 'updated_at']);
            $records = [];
        }
    }

    private function sameBomInputs(array $values, array $existing): bool
    {
        $numericFields = ['price', 'snp', 'use', 'rasio_ng'];
        $uppercaseFields = ['div', 'customer', 'supplier_raw', 'status', 'category', 'source', 'unit'];
        foreach (array_values(ExcelHeaderMapper::bomInputFields()) as $field) {
            $incoming = $values[$field] ?? null;
            $current = $existing[$field] ?? null;
            if ($incoming === '' || $incoming === null) {
                $incoming = null;
            }
            if ($current === '' || $current === null) {
                $current = null;
            }
            if ($incoming !== null && in_array($field, $numericFields, true)) {
                $incoming = bcadd((string) $incoming, '0', $field === 'use' ? 14 : 6);
            }
            if ($current !== null && in_array($field, $numericFields, true)) {
                $current = bcadd((string) $current, '0', $field === 'use' ? 14 : 6);
            }
            if ($incoming !== null && $field === 'ukuran_material') {
                $incoming = (int) $incoming;
            }
            if ($current !== null && $field === 'ukuran_material') {
                $current = (int) $current;
            }
            if ($incoming !== null && in_array($field, $uppercaseFields, true)) {
                $incoming = mb_strtoupper(trim((string) $incoming));
            } elseif (is_string($incoming)) {
                $incoming = trim($incoming);
            }
            if ($current !== null && in_array($field, $uppercaseFields, true)) {
                $current = mb_strtoupper(trim((string) $current));
            } elseif (is_string($current)) {
                $current = trim($current);
            }
            if ($incoming !== $current) {
                return false;
            }
        }

        return true;
    }

    public function commit(ImportBatch $batch, bool $queued = false): ImportBatch
    {
        return AuditLogService::batch(fn () => $this->commitActivity($batch, $queued));
    }

    private function commitActivity(ImportBatch $batch, bool $queued): ImportBatch
    {
        return app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($batch, $queued) {
                $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
                if ($batch->type !== 'BOM' || $batch->mode !== 'master' || $batch->status !== ($queued ? 'committing' : 'preview')) {
                    throw ValidationException::withMessages([
                        'bom' => 'Batch bukan preview master BOM yang valid. Lakukan reprocess.',
                    ]);
                }
                $this->master->assertRevision($batch->bom_revision === null ? null : (int) $batch->bom_revision);
                if ($batch->rows()->where('status', '!=', 'valid')->exists()) {
                    throw ValidationException::withMessages(['bom' => 'Batch mengandung baris invalid.']);
                }
                $notifications = app(WorkspaceNotificationService::class);
                $bomBefore = $notifications->bomSnapshot();
                $missingBefore = $notifications->missingBomSnapshot();
                $changed = app(BomImportWriter::class)->write($batch);
                $batch->rows()->update(['status' => 'committed']);
                $materialSizeUpdates = $batch->summary['material_size_updates'] ?? [];
                $this->master->saveMaterialSizeUpdates($batch, $materialSizeUpdates);
                $batch->update(['status' => 'committed', 'committed_at' => now()]);
                if ($changed || $materialSizeUpdates) {
                    $this->master->changed();
                }
                $notifications->bomChanged($bomBefore, $missingBefore);
                $this->audit->record('import.commit', $batch, null, [
                    'type' => 'BOM',
                    'master_revision' => $this->master->revision(),
                ]);

                return $batch;
            }, 3),
        );
    }
}
