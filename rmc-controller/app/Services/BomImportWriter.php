<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportBatch;

/** Called inside the master write lock and the caller's all-or-nothing transaction. */
class BomImportWriter
{
    public function __construct(private BomMasterService $master, private ImportDiffService $diff) {}

    public function write(ImportBatch $batch): bool
    {
        $existing = [];
        foreach (BomMaster::where('is_current', true)->lazyById(500) as $item) {
            $key = $this->diff->identity('BOM', $item->toArray());
            $existing[$key]['ids'][] = $item->id;
            $existing[$key]['active'] = $item->is_active;
        }
        $references = $this->master->caseReferences();
        $inactiveUnits = $this->master->inactiveUnits();
        $registered = $seen = $records = $retired = [];
        $changed = false;
        $timestamp = $batch->freshTimestampString();
        foreach ($batch->rows()->select(['id', 'normalized_values'])->lazyById(500) as $row) {
            $values = $row->normalized_values;
            $key = $this->diff->identity('BOM', $values);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            // Preserve commit-time validation, but do not re-query master references per row.
            $values = $this->master->values($values, $references, $inactiveUnits);
            $this->master->registerReferences($values, $registered);
            // Identity covers every BOM input. An identical active master is unchanged.
            if ($existing[$key]['active'] ?? false) {
                continue;
            }
            foreach ($existing[$key]['ids'] ?? [] as $id) {
                $retired[] = $id;
            }
            $item = new BomMaster([...$values, 'import_batch_id' => $batch->id,
                'is_current' => true, 'is_active' => true]);
            $item->created_at = $timestamp;
            $item->updated_at = $timestamp;
            $records[] = $item->getAttributes();
            $changed = true;
            if (count($records) === 500) {
                $this->flush($records, $retired);
            }
        }
        $this->flush($records, $retired);

        return $changed;
    }

    private function flush(array &$records, array &$retired): void
    {
        foreach (array_chunk($retired, 500) as $ids) {
            BomMaster::whereIn('id', $ids)->update(['is_current' => false, 'is_active' => false]);
        }
        if ($records) {
            BomMaster::query()->insert($records);
        }
        $records = $retired = [];
    }
}
