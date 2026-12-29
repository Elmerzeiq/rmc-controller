<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportBatch;

/** Cross-chunk size decisions without retaining raw rows or model collections. */
class BomImportSizePlanner
{
    public function __construct(private ImportDiffService $diff) {}

    public function plan(ImportBatch $batch): array
    {
        $parts = $replaced = $known = [];
        foreach ($batch->rows()->where('status', 'valid')->select(['id', 'normalized_values'])->lazyById(500) as $row) {
            $values = $row->normalized_values;
            $replaced[$this->diff->identity('BOM', $values)] = true;
            $part = $values['part_no_old'] ?? null;
            if ($part === null || $part === '') {
                continue;
            }
            $parts['part:'.$part] = $part;
            if (($values['ukuran_material'] ?? null) !== null) {
                $known['part:'.$part][(int) $values['ukuran_material']] = true;
            }
        }
        foreach ($this->peers($parts, $replaced) as $peer) {
            if ($peer->ukuran_material !== null) {
                $known['part:'.$peer->part_no_old][$peer->ukuran_material] = true;
            }
        }
        $sizes = $updates = $incomplete = [];
        foreach ($known as $key => $choices) {
            if (count($choices) === 1) {
                $sizes[$key] = (int) array_key_first($choices);
            }
        }
        foreach ($this->peers($parts, $replaced) as $peer) {
            $key = 'part:'.$peer->part_no_old;
            if ($peer->ukuran_material !== null || ! isset($sizes[$key])) {
                continue;
            }
            $missing = array_filter(ExcelHeaderMapper::bomInputFields(), fn ($field) => ! in_array($field, ['ukuran_material', 'price'], true)
                && ($peer->$field === null || trim((string) $peer->$field) === ''));
            if ($missing) {
                $incomplete[$key] = ($incomplete[$key] ?? 0) + 1;

                continue;
            }
            $updates[] = [...$peer->only(['id', 'part_no_old', 'part_no_fg_erp', 'part_no_erp', 'source', 'supplier_raw']),
                'ukuran_material' => $sizes[$key]];
        }

        return compact('known', 'sizes', 'updates', 'incomplete');
    }

    private function peers(array $parts, array $replaced): \Generator
    {
        foreach (array_chunk(array_values($parts), 500) as $codes) {
            foreach (BomMaster::currentMaster()->whereIn('part_no_old', $codes)->lazyById(500) as $peer) {
                if (in_array($peer->part_no_old, $codes, true)
                    && ! isset($replaced[$this->diff->identity('BOM', $peer->toArray())])) {
                    yield $peer;
                }
            }
        }
    }
}
