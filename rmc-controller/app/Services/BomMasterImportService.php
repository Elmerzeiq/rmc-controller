<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\BomReference;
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
        $rows = [];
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
                        ? $this->validator->bomUse($value, $map['header'], $errors, true)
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
            $key = $this->diff->identity('BOM', $values);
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
        $groups = $this->groupRows($rows);
        $valid = count(array_filter($rows, fn ($row) => $row['status'] === 'valid'));
        $summary = [
            'errors' => $header['errors'],
            'bom_grouping' => [
                'effective_rows' => count($groups),
                'duplicate_rows' => array_sum(array_map(fn ($group) => count($group['duplicate_lines']), $groups)),
                'groups' => array_values(array_map(
                    fn ($group) => ['first_line' => $group['first_line'], 'duplicate_lines' => $group['duplicate_lines']],
                    array_filter($groups, fn ($group) => $group['duplicate_lines']),
                )),
            ],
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

    /**
     * Keep one row per identity only when every normalized BOM input field agrees.
     * Source rows remain valid and archived; conflicting values require correction.
     */
    private function groupRows(array &$rows): array
    {
        $groups = [];
        foreach ($rows as $index => $row) {
            if ($row['status'] !== 'valid') {
                continue;
            }
            $values = $row['normalized_values'];
            $key = $this->diff->identity('BOM', $values);
            $inputs = array_map(
                fn ($field) => $values[$field] ?? null,
                array_values(ExcelHeaderMapper::bomInputFields()),
            );
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'values' => $values,
                    'inputs' => $inputs,
                    'first_index' => $index,
                    'first_line' => $row['line_number'],
                    'duplicate_lines' => [],
                ];

                continue;
            }
            $group = $groups[$key];
            if ($inputs !== $group['inputs']) {
                $rows[$index]['status'] = 'invalid';
                $rows[$index]['errors'][] =
                    'Identitas ERP FG, PART NO FG, material, SOURCE, supplier, USE, MODEL CODE dan MODEL NAME sama dengan baris '
                    .$group['first_line'].', tetapi data BOM lainnya berbeda. Samakan data atau koreksi identitas sebelum import.';

                continue;
            }
            $groups[$key]['duplicate_lines'][] = $row['line_number'];
            $rows[$index]['warnings'][] =
                'Data BOM sama persis dengan baris '.$group['first_line']
                .'; digabung menjadi satu baris master BOM tanpa menjumlahkan USE.';
            $rows[$group['first_index']]['warnings'][] =
                'Baris '.$row['line_number'].' sama persis dan digabung ke baris ini; disimpan sekali.';
        }

        return $groups;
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
                $rows = $batch->rows()->orderBy('line_number')->get()->map(fn ($row) => $row->toArray())->all();
                if (array_filter($rows, fn ($row) => $row['status'] !== 'valid')) {
                    throw ValidationException::withMessages(['bom' => 'Batch mengandung baris invalid.']);
                }
                $groups = $this->groupRows($rows);
                if (array_filter($rows, fn ($row) => $row['status'] !== 'valid')) {
                    throw ValidationException::withMessages(['bom' => 'Identitas BOM sama memiliki data berbeda. Lakukan reprocess.']);
                }
                foreach ($groups as $group) {
                    $this->master->saveImported($batch, $group['values']);
                }
                $batch->rows()->update(['status' => 'committed']);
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
