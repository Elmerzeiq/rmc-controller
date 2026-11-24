<?php

namespace App\Services;

use App\Models\ImportBatch;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesOrderManagementService
{
    public function __construct(private SalesOrderDataService $data, private AuditLogService $audit) {}

    public function delete(SalesOrderRow $order, int $revision, ?int $periodId = null): void
    {
        app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($order, $revision, $periodId) {
                $planning = PlanningState::lockForUpdate()->findOrFail(1);
                if ((int) $planning->revision !== $revision) {
                    throw ValidationException::withMessages([
                        'revision' => 'Data SO berubah sejak halaman ditampilkan. Muat ulang halaman sebelum menghapus.',
                    ]);
                }
                $order = SalesOrderRow::lockForUpdate()->findOrFail($order->id);
                $periods = $planning->periods()->orderBy('month')->get();
                if ($periodId !== null && ! $periods->contains('id', $periodId)) {
                    throw ValidationException::withMessages(['period' => 'Bulan forecast tidak tersedia.']);
                }
                if ($periodId !== null) {
                    $periods = $periods->where('id', $periodId);
                }
                $periodIds = $periods->pluck('id')->all();
                $notifications = app(WorkspaceNotificationService::class);
                $soBefore = $notifications->soSnapshot($periods);
                $rows = SalesOrderRow::whereIn('id', $this->data->identityRows($planning, $order, $periodIds))
                    ->lockForUpdate()->get();
                if (! $rows->contains('id', $order->id)) {
                    throw ValidationException::withMessages([
                        'order' => 'Data SO pada periode ini sudah tidak tersedia. Muat ulang halaman.',
                    ]);
                }
                $quantities = SalesOrderQuantity::current()
                    ->whereIn('sales_order_row_id', $rows->pluck('id'))
                    ->whereIn('planning_period_id', $periodIds)
                    ->lockForUpdate()->get();
                $before = [

                    'planning_revision' => $planning->revision,
                    'months' => $periods->map(fn ($period) => $period->month->format('Y-m-d'))->values()->all(),
                    'rows' => $rows->toArray(),
                    'quantities' => $quantities->toArray(),
                ];
                $batchIds = $rows->pluck('import_batch_id')->unique();
                SalesOrderQuantity::whereKey($quantities->pluck('id'))->delete();
                SalesOrderRow::whereKey($rows->pluck('id'))->whereDoesntHave('quantities')->delete();
                foreach ($batchIds as $batchId) {
                    $batch = ImportBatch::lockForUpdate()->findOrFail($batchId);
                    $active = SalesOrderQuantity::current()
                        ->whereHas('row', fn ($query) => $query->where('import_batch_id', $batchId))
                        ->exists();
                    $batch->update(['status' => $active ? 'partially_superseded' : 'superseded']);
                }
                $planning->increment('revision');
                $notifications->soChanged($periods, $soBefore);
                $this->audit->record('so.delete', $order, $before, null);
            }, 3),
        );
    }
}
