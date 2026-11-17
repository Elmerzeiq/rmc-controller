<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportBatch;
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

    public function preview(array $data, UploadedFile|string $file, ?string $filename = null): ImportBatch
    {
        $revision = $this->master->revision();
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
        $header = $this->mapper->map($book['headers'], 'BOM', []);
        $caseRefs = $this->master->caseReferences();
        $existing = [];
        foreach (BomMaster::where('is_current', true)->get() as $item) {
            $existing[$this->diff->identity('BOM', $item->toArray())] = $item;
        }
        $seen = [];
        $rows = [];
        $valid = 0;
        foreach ($book['rows'] as $row) {
            $values = [];
            $errors = array_values(array_filter(
                $row['errors_by_column'],
                fn ($column) => ! ($header['mapping'][$column]['ignored'] ?? false),
                ARRAY_FILTER_USE_KEY,
            ));
            $warnings = [];
            foreach ($header['mapping'] as $i => $map) {
                if (! isset($map['field']) || ($map['ignored'] ?? false)) {
                    continue;
                }
                $field = $map['field'];
                $value = $this->workbook->scalar($row['raw'][$i] ?? null);
                $values[$field] = $field === 'ukuran_material'
                    ? $this->validator->integer($value, $map['header'], $errors, true)
                    : ($field === 'use'
                        ? $this->validator->bomUse($value, $map['header'], $errors)
                        : (in_array($field, ['snp', 'rasio_ng', 'price'], true)
                            ? $this->validator->number($value, $map['header'], $errors, true, true)
                        : $this->validator->text(
                            is_numeric($value) && ! is_array($row['raw'][$i] ?? null)
                                ? $row['formatted'][$i] ?? $value
                                : $value,
                            $map['header'],
                            $errors,
                            in_array($field, ['part_no_fg_erp', 'part_no_erp', 'source'], true),
                            match ($field) {
                                'specification' => 1000,
                                'category' => 100,
                                default => 255,
                            },
                        )));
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
            $key = $this->diff->identity('BOM', $values);
            if (isset($seen[$key])) {
                $errors[] = 'Identitas ERP FG, PART NO FG, material, SOURCE, supplier dan USE duplikat dengan baris '.$seen[$key].'.';
            }
            $seen[$key] = $row['line'];
            $old = $existing[$key] ?? null;
            // Older files may omit material details already entered in the master.
            foreach (['part_name', 'specification', 'ukuran_material', 'price'] as $field) {
                if (! array_key_exists($field, $values)) {
                    $values[$field] = $old?->$field;
                }
            }
            // Reimporting an empty size must not replace a previously entered per-row exception.
            if (($values['ukuran_material'] ?? null) === null
                && ($values['part_no_old'] ?? null) !== null && $values['part_no_old'] !== ''
                && $old?->is_active && $old->part_no_old === $values['part_no_old']
                && $old->ukuran_material !== null) {
                $values['ukuran_material'] = $old->ukuran_material;
                $warnings[] = 'UKURAN MATERIAL '.$old->ukuran_material.' dipertahankan dari master BOM.';
            }
            // Legacy workbooks without UNIT retain the unit already assigned to this identity.
            $values['unit'] = array_key_exists('unit', $values)
                ? ($values['unit'] === null ? null : strtoupper($values['unit']))
                : $old?->unit;
            $errors = [...$errors, ...$this->master->unitErrors($values['unit'])];
            $before = $old ? collect($old->toArray())->only(array_values(ExcelHeaderMapper::BOM))->all() : null;
            if (! $errors) {
                $valid++;
            }
            $rows[] = [
                'line_number' => $row['line'],
                'status' => $errors ? 'invalid' : 'valid',
                'raw_values' => $row['raw'],
                'normalized_values' => $values,
                'errors' => $errors,
                'warnings' => $warnings,
                'differences' => ['before' => $before, 'after' => $values],
            ];
        }
        $validValues = [];
        foreach ($rows as $index => $row) {
            if ($row['status'] === 'valid') {
                $validValues[$index] = $row['normalized_values'];
            }
        }
        $sizePlan = $this->master->planMaterialSizes($validValues);
        foreach ($sizePlan['values'] as $index => $values) {
            $rows[$index]['normalized_values'] = $values;
            $rows[$index]['differences']['after'] = $values;
            $rows[$index]['warnings'] = [...$rows[$index]['warnings'], ...($sizePlan['warnings'][$index] ?? [])];
        }
        $summary = [
            'errors' => $header['errors'],
            'material_size_updates' => $sizePlan['updates'],
            'months' => [],
            'totals' => [],
            'removed_rows' => [],
            'ignored_headers' => $header['ignored'],
            'master_bom' => true,
            'sheet' => 'Worksheet pertama; header pada baris 1.',
            'roll_forward_affected' => [],
        ];
        $stored = 'imports/'.Str::uuid().'.'.strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if (! Storage::disk('local')->put($stored, file_get_contents($path))) {
            throw ValidationException::withMessages(['file' => 'Berkas sumber tidak dapat disimpan.']);
        }
        try {
            return DB::transaction(function () use (
                $revision,
                $filename,
                $path,
                $stored,
                $book,
                $header,
                $summary,
                $rows,
                $valid,
            ) {
                $batch = ImportBatch::create([
                    'type' => 'BOM',
                    'mode' => 'master',
                    'status' => $summary['errors'] || $valid !== count($rows) ? 'invalid' : 'preview',
                    'user_id' => auth()->id(),
                    'filename' => $filename,
                    'file_hash' => hash_file('sha256', $path),
                    'stored_path' => $stored,
                    'bom_revision' => $revision,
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
                $this->audit->record('import.preview', $batch, null, [
                    'type' => 'BOM',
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
        return app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($batch) {
                $batch = ImportBatch::lockForUpdate()->findOrFail($batch->id);
                if ($batch->type !== 'BOM' || $batch->mode !== 'master' || $batch->status !== 'preview') {
                    throw ValidationException::withMessages([
                        'bom' => 'Batch bukan preview master BOM yang valid. Lakukan reprocess.',
                    ]);
                }
                $this->master->assertRevision($batch->bom_revision === null ? null : (int) $batch->bom_revision);
                foreach ($batch->rows()->orderBy('line_number')->cursor() as $row) {
                    if ($row->status !== 'valid') {
                        throw ValidationException::withMessages(['bom' => 'Batch mengandung baris invalid.']);
                    }
                    $this->master->saveImported($batch, $row->normalized_values);
                    $row->update(['status' => 'committed']);
                }
                $this->master->saveMaterialSizeUpdates($batch, $batch->summary['material_size_updates'] ?? []);
                $batch->update(['status' => 'committed', 'committed_at' => now()]);
                $this->master->changed();
                $this->audit->record('import.commit', $batch, null, [
                    'type' => 'BOM',
                    'master_revision' => $this->master->revision(),
                ]);

                return $batch;
            }, 3),
        );
    }
}
