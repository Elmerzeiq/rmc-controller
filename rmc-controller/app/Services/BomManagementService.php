<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BomManagementService
{
    public function __construct(private AuditLogService $audit, private BomMasterService $master) {}

    public function validate(array $data): array
    {
        $old = empty($data['bom_id']) ? null : BomMaster::findOrFail($data['bom_id']);
        if ($old && (! $old->is_current || ! $old->is_active)) {
            throw ValidationException::withMessages(['bom' => 'BOM bukan versi master aktif.']);
        }
        $fields = $this->master->values($data);
        $duplicate = $this->master->identityQuery($fields)->currentMaster()
            ->when($old, fn ($q) => $q->whereKeyNot($old->id))
            ->exists();
        if ($duplicate) {
            throw ValidationException::withMessages([
                'Seluruh data BOM yang sama sudah dipakai master BOM aktif.',
            ]);
        }

        $sizePlan = $this->master->planMaterialSizes(
            [$fields], $old ? [$old->id] : [], preferEnteredSize: true,
        );
        $fields = $sizePlan['values'][0];
        $materialSizeUpdates = $sizePlan['updates'];
        $materialSizeWarnings = $sizePlan['warnings'][0] ?? [];

        return compact('old', 'fields', 'materialSizeUpdates', 'materialSizeWarnings');
    }

    public function save(array $data, int $revision): BomMaster
    {
        return app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($data, $revision) {
                $this->master->assertRevision($revision);
                $notifications = app(WorkspaceNotificationService::class);
                $bomBefore = $notifications->bomSnapshot();
                $missingBefore = $notifications->missingBomSnapshot();
                $ctx = $this->validate($data);
                $old = $ctx['old'];
                $fields = $ctx['fields'];
                $before = $old?->toArray();
                $raw = [];
                foreach (ExcelHeaderMapper::BOM as $field) {
                    $raw[] = $fields[$field] ?? null;
                }
                $headers = array_keys(ExcelHeaderMapper::BOM);
                $batch = ImportBatch::create([
                    'user_id' => auth()->id(),
                    'type' => 'BOM',
                    'mode' => 'master',
                    'status' => 'committed',
                    'filename' => 'Input manual master BOM',
                    'file_hash' => hash('sha256', json_encode($data).microtime()),
                    'bom_revision' => $revision,
                    'headers' => $headers,
                    'header_mapping' => app(ExcelHeaderMapper::class)->map($headers, 'BOM', [])['mapping'],
                    'summary' => [
                        'errors' => [],
                        'months' => [],
                        'ignored_headers' => [],
                        'totals' => [],
                        'removed_rows' => [],
                        'master_bom' => true,
                        'manual' => true,
                        'previous_item_id' => $old?->id,
                        'material_size_updates' => $ctx['materialSizeUpdates'],
                    ],
                    'total_rows' => 1,
                    'valid_rows' => 1,
                    'failed_rows' => 0,
                    'committed_at' => now(),
                ]);
                $item = $old
                    ? $this->master->updateImported($old, $batch, $fields)
                    : $this->master->saveImported($batch, $fields);
                $normalized = collect($fields)->only(array_values(ExcelHeaderMapper::BOM))->all();
                $batch->rows()->create([
                    'line_number' => 2,
                    'status' => 'committed',
                    'raw_values' => $raw,
                    'normalized_values' => $normalized,
                    'errors' => [],
                    'warnings' => $ctx['materialSizeWarnings'],
                    'differences' => ['before' => $before, 'after' => $item->toArray()],
                ]);
                $this->master->saveMaterialSizeUpdates($batch, $ctx['materialSizeUpdates']);
                $this->master->changed();
                $notifications->bomChanged($bomBefore, $missingBefore);
                $this->audit->record($old ? 'bom.revise' : 'bom.create', $item, $before, $item->toArray());

                return $item;
            }, 3),
        );
    }

    public function delete(BomMaster $item, int $revision): void
    {
        app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($item, $revision) {
                $this->master->assertRevision($revision);
                $notifications = app(WorkspaceNotificationService::class);
                $bomBefore = $notifications->bomSnapshot();
                $missingBefore = $notifications->missingBomSnapshot();
                $item = BomMaster::lockForUpdate()->findOrFail($item->id);
                $before = $item->toArray();
                $item->delete();
                $this->master->changed();
                $notifications->bomChanged($bomBefore, $missingBefore);
                $this->audit->record('bom.delete', $item, $before, null);
            }, 3),
        );
    }

    public function deactivate(BomMaster $item, int $revision): void
    {
        app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($item, $revision) {
                $this->master->assertRevision($revision);
                $notifications = app(WorkspaceNotificationService::class);
                $bomBefore = $notifications->bomSnapshot();
                $missingBefore = $notifications->missingBomSnapshot();
                $item = BomMaster::lockForUpdate()->findOrFail($item->id);
                if (! $item->is_current || ! $item->is_active) {
                    throw ValidationException::withMessages(['bom' => 'BOM bukan versi master aktif.']);
                }
                $before = $item->toArray();
                $item->update(['is_active' => false]);
                $this->master->changed();
                $notifications->bomChanged($bomBefore, $missingBefore);
                $this->audit->record('bom.deactivate', $item, $before, $item->toArray());
            }, 3),
        );
    }
}
