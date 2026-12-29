<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\BomReference;
use App\Models\Category;
use App\Models\ImportBatch;
use App\Models\PlanningState;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BomMasterService
{
    public function withSoValidation(iterable $items, ?PlanningState $planning): Collection
    {
        $items = collect($items);
        $codes = $items->pluck('part_no_fg_erp')->filter(fn ($code) => $code !== null && $code !== '')->uniqueStrict()->values();
        $matched = [];
        if ($planning && $codes->isNotEmpty()) {
            $orders = DB::table('sales_order_rows as so')
                ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')

                ->where('batch.type', 'SO')
                ->whereNotNull('batch.committed_at')
                ->whereIn('so.erp_no', $codes)
                ->whereExists(function (Builder $query) {
                    $query->selectRaw('1')
                        ->from('sales_order_quantities as quantity')
                        ->join('planning_periods as period', 'period.id', '=', 'quantity.planning_period_id')
                        ->whereColumn('quantity.sales_order_row_id', 'so.id')
                        ->whereNull('quantity.superseded_at');
                })->pluck('so.erp_no');
            // Match exact ERP text even on databases with a case-insensitive collation.
            foreach ($orders as $code) {
                $matched[$code] = true;
            }
        }
        foreach ($items as $item) {
            $item->setAttribute('validasi_so', isset($matched[$item->part_no_fg_erp]) ? 'OK' : 'CEK');
        }

        return $items;
    }

    public function revision(): int
    {
        return (int) AuditLog::where('action', 'bom.master_changed')->max('id');
    }

    public function assertRevision(?int $revision): void
    {
        // Callers hold the shared master write lock throughout the transaction.
        if ($revision === null || $revision !== $this->revision()) {
            throw ValidationException::withMessages([
                'bom' => 'Master BOM berubah sejak preview. Buat preview baru atau reprocess.',
            ]);
        }
    }

    public function changed(): void
    {
        app(AuditLogService::class)->record('bom.master_changed', BomMaster::class);
        app(PlanningLockService::class)->invalidateAll();
    }

    public function caseReferences(): array
    {
        $references = [];
        foreach (['part_no_fg_erp', 'part_no_erp', 'supplier_raw'] as $field) {
            foreach (BomMaster::where('is_current', true)->whereNotNull($field)->distinct()->pluck($field) as $code) {
                $references[$field][mb_strtolower((string) $code)] = $field === 'supplier_raw'
                    ? mb_strtoupper((string) $code) : (string) $code;
            }
        }

        return $references;
    }

    public function caseErrors(array $values, array &$references): array
    {
        $errors = [];
        foreach (['part_no_fg_erp', 'part_no_erp', 'supplier_raw'] as $field) {
            $code = $values[$field] ?? null;
            if ($code === null || $code === '') {
                continue;
            }
            if ($field === 'supplier_raw') {
                $code = mb_strtoupper($code);
            }
            $folded = mb_strtolower($code);
            if (isset($references[$field][$folded]) && $references[$field][$folded] !== $code) {
                $errors[] = "Kode '$code' berbeda kapitalisasi dari BOM '".$references[$field][$folded]."'.";
            } else {
                $references[$field][$folded] = $code;
            }
        }

        return $errors;
    }

    public function unitErrors(?string $code, ?array $inactiveUnits = null): array
    {
        if ($code !== null && (mb_strlen($code) > 32 || ! preg_match('/^[A-Z0-9][A-Z0-9._-]*$/D', $code))) {
            return ['UNIT maksimal 32 karakter: huruf, angka, titik, garis bawah, atau tanda minus.'];
        }
        if ($code !== null && ($inactiveUnits === null
            ? Unit::where('code', $code)->where('is_active', false)->exists()
            : isset($inactiveUnits[$code]))) {
            return ["UNIT '$code' nonaktif. Aktifkan melalui Master data > Unit."];
        }

        return [];
    }

    public function inactiveUnits(): array
    {
        return array_fill_keys(Unit::where('is_active', false)->pluck('code')
            ->map(fn ($code) => UnitManagementService::normalize($code))->all(), true);
    }

    public function values(array $data, ?array &$references = null, ?array $inactiveUnits = null): array
    {
        $fields = ['validasi_so' => null];
        $errors = [];
        $validator = app(ImportValidationService::class);
        foreach (ExcelHeaderMapper::bomInputFields() as $label => $field) {
            $fields[$field] = $field === 'ukuran_material'
                ? $validator->integer($data[$field] ?? null, $label, $errors, true)
                : ($field === 'use'
                    ? $validator->number($data[$field] ?? null, $label, $errors, false, true, 0, 0)
                    : (in_array($field, ['snp', 'rasio_ng', 'price'], true)
                        ? ($field === 'snp' ? $validator->bomSnp($data[$field] ?? null, $label, $errors) : $validator->number($data[$field] ?? null, $label, $errors, $field === 'price', true))
                    : $validator->text(
                        $data[$field] ?? null,
                        $label,
                        $errors,
                        true,
                        match ($field) {
                            'specification' => 1000,
                            'category' => 100,
                            default => 255,
                        },
                    )));
        }
        $fields['div'] = DivisionManagementService::normalize($fields['div'] ?? null);
        $fields['customer'] = CustomerManagementService::normalize($fields['customer'] ?? null);
        $fields['supplier_raw'] = SupplierManagementService::normalize($fields['supplier_raw'] ?? null);
        $fields['status'] = BomStatusManagementService::normalize($fields['status'] ?? null);
        foreach (array_keys(BomReference::definitions()) as $field) {
            if (isset($fields[$field]) && mb_strlen($fields[$field]) > 255) {
                $errors[] = strtoupper($field).' lebih dari 255 karakter.';
            }
        }
        $fields['source'] = strtoupper($fields['source'] ?? '');
        if (! in_array($fields['source'], ['LOCAL', 'IMPORT'], true)) {
            $errors[] = 'SOURCE harus LOCAL atau IMPORT.';
        }
        $fields['category'] = isset($fields['category']) ? mb_strtoupper($fields['category']) : null;
        if ($fields['category'] !== null && mb_strlen($fields['category']) > 100) {
            $errors[] = 'CATEGORY lebih dari 100 karakter.';
        }
        $fields['unit'] = UnitManagementService::normalize($fields['unit'] ?? null);
        $references ??= $this->caseReferences();
        $errors = [...$errors, ...$this->caseErrors($fields, $references), ...$this->unitErrors($fields['unit'], $inactiveUnits)];
        if ($errors) {
            throw ValidationException::withMessages(['bom' => $errors]);
        }

        return $fields;
    }

    /**
     * Resolve the complete import before filling blanks, so workbook order never selects a size.
     * Keys in $items are retained to attach results and warnings to their original preview rows.
     */
    public function planMaterialSizes(array $items, array $excludedIds = [], bool $preferEnteredSize = false): array
    {
        $parts = collect($items)->pluck('part_no_old')
            ->filter(fn ($part) => $part !== null && $part !== '')->uniqueStrict()->values()->all();
        $result = ['values' => $items, 'warnings' => [], 'updates' => []];
        if (! $parts) {
            return $result;
        }

        $diff = app(ImportDiffService::class);
        $replaced = [];
        foreach ($items as $values) {
            $replaced[$diff->identity('BOM', $values)] = true;
        }
        $peers = BomMaster::currentMaster()->whereIn('part_no_old', $parts)
            ->whereNotIn('id', $excludedIds)->get()
            // PHP comparison preserves exact text even with a case-insensitive database collation.
            ->filter(fn ($item) => in_array($item->part_no_old, $parts, true)
                && ! isset($replaced[$diff->identity('BOM', $item->toArray())]));

        $known = [];
        $entered = [];
        foreach ($peers as $peer) {
            if ($peer->ukuran_material !== null) {
                $known['part:'.$peer->part_no_old][$peer->ukuran_material] = true;
            }
        }
        foreach ($items as $values) {
            if (($values['part_no_old'] ?? null) !== null && $values['part_no_old'] !== ''
                && ($values['ukuran_material'] ?? null) !== null) {
                $key = 'part:'.$values['part_no_old'];
                $size = (int) $values['ukuran_material'];
                $known[$key][$size] = true;
                $entered[$key][$size] = true;
            }
        }

        $sizes = [];
        foreach ($known as $key => $choices) {
            $choices = $preferEnteredSize ? ($entered[$key] ?? $choices) : $choices;
            if (count($choices) === 1) {
                $sizes[$key] = (int) array_key_first($choices);
            }
        }
        foreach ($items as $index => $values) {
            $part = $values['part_no_old'] ?? null;
            if ($part === null || $part === '') {
                continue;
            }
            $key = 'part:'.$part;
            if (isset($sizes[$key]) && ($values['ukuran_material'] ?? null) === null) {
                $result['values'][$index]['ukuran_material'] = $sizes[$key];
                $result['warnings'][$index][] = 'UKURAN MATERIAL diisi otomatis '.$sizes[$key]
                    ." dari PART NO OLD '$part' yang sama.";
            } elseif (! isset($sizes[$key]) && count($known[$key] ?? []) > 1) {
                $result['warnings'][$index][] = "PART NO OLD '$part' memiliki ukuran berbeda ("
                    .implode(', ', array_keys($known[$key]))
                    .'). Ukuran yang kosong tidak diisi otomatis; tentukan ukurannya sendiri.';
            }
        }
        $incompletePeers = [];
        foreach ($peers as $peer) {
            $key = 'part:'.$peer->part_no_old;
            if ($peer->ukuran_material === null && isset($sizes[$key])) {
                $missing = array_filter(ExcelHeaderMapper::bomInputFields(), fn ($field) => ! in_array($field, ['ukuran_material', 'price'], true)
                    && ($peer->$field === null || trim((string) $peer->$field) === ''));
                if ($missing) {
                    $incompletePeers[$key] = ($incompletePeers[$key] ?? 0) + 1;

                    continue;
                }
                $result['updates'][] = [
                    ...$peer->only(['id', 'part_no_old', 'part_no_fg_erp', 'part_no_erp', 'source', 'supplier_raw']),
                    'ukuran_material' => $sizes[$key],
                ];
            }
        }

        foreach ($items as $index => $values) {
            $count = $incompletePeers['part:'.($values['part_no_old'] ?? '')] ?? 0;
            if ($count > 0) {
                $result['warnings'][$index][] = $count.' baris BOM lama belum lengkap dan tidak ikut diperbarui otomatis. Lengkapi seluruh field wajib saat merevisi baris tersebut.';
            }
        }

        return $result;
    }

    public function saveMaterialSizeUpdates(ImportBatch $batch, array $updates): void
    {
        foreach ($updates as $update) {
            $old = BomMaster::lockForUpdate()->findOrFail($update['id']);
            if (! $old->is_current || ! $old->is_active || $old->ukuran_material !== null
                || $old->part_no_old !== $update['part_no_old']) {
                throw ValidationException::withMessages([
                    'bom' => 'BOM untuk pengisian ukuran otomatis berubah. Buat preview baru.',
                ]);
            }
            $before = $old->toArray();
            $item = $this->updateImported($old, $batch, [
                ...$old->only(array_values(ExcelHeaderMapper::bomInputFields())),
                'ukuran_material' => $update['ukuran_material'],
            ]);
            app(AuditLogService::class)->record('bom.material_size_autofill', $item, $before, $item->toArray());
        }
    }

    public function identityQuery(array $values): EloquentBuilder
    {
        $query = BomMaster::query();
        foreach (ImportDiffService::BOM_IDENTITY as $field) {
            $value = $values[$field] ?? null;
            if ($field === 'supplier_raw' && $value !== null) {
                $query->whereRaw('UPPER(supplier_raw) = ?', [mb_strtoupper($value)]);

                continue;
            }
            $query->where($field, $value);
            if ($value !== null && $field !== 'use' && $query->getConnection()->getDriverName() === 'mysql') {
                $column = $query->getQuery()->getGrammar()->wrap($field);
                $query->whereRaw('CAST('.$column.' AS BINARY) = CAST(? AS BINARY)', [$value]);
            }
        }

        return $query;
    }

    public function registerReferences(array $values, ?array &$registered = null): void
    {
        // Import callers share this map only inside one locked transaction.
        $registered ??= [];
        $services = ['unit' => UnitManagementService::class, 'div' => DivisionManagementService::class,
            'customer' => CustomerManagementService::class, 'supplier_raw' => SupplierManagementService::class,
            'status' => BomStatusManagementService::class];
        foreach ($services as $field => $service) {
            $value = $values[$field] ?? null;
            $key = $field.':'.$value;
            if ($value === null || isset($registered[$key])) {
                continue;
            }
            app($service)->register($value);
            $registered[$key] = true;
        }
        if ($values['category'] !== null && ! isset($registered['category:'.$values['category']])) {
            $category = Category::firstOrCreate(['name' => $values['category']]);
            if ($category->wasRecentlyCreated) {
                app(AuditLogService::class)->record('category.create', $category, null, $category->toArray());
            }
            $registered['category:'.$values['category']] = true;
        }
    }

    public function saveImported(ImportBatch $batch, array $values): BomMaster
    {
        $values = $this->values($values);
        $this->registerReferences($values);
        $this->identityQuery($values)->where('is_current', true)
            ->update(['is_current' => false, 'is_active' => false]);

        return BomMaster::create([
            ...$values,
            'import_batch_id' => $batch->id,
            'is_current' => true,
            'is_active' => true,
        ]);
    }

    public function updateImported(BomMaster $item, ImportBatch $batch, array $values): BomMaster
    {
        $values = $this->values($values);
        $item = BomMaster::lockForUpdate()->findOrFail($item->id);
        if (! $item->is_current || ! $item->is_active) {
            throw ValidationException::withMessages(['bom' => 'BOM bukan versi master aktif.']);
        }
        if ($this->identityQuery($values)->currentMaster()->whereKeyNot($item->id)->exists()) {
            throw ValidationException::withMessages(['bom' => 'Seluruh data BOM yang sama sudah dipakai master BOM aktif.']);
        }
        $this->registerReferences($values);
        $item->update([
            ...$values,
            'import_batch_id' => $batch->id,
            'is_current' => true,
            'is_active' => true,
        ]);

        return $item->fresh();
    }
}
