<?php

namespace App\Services;

use App\Models\ImportBatch;
use App\Models\PlanningCycle;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesOrderManagementService
{
    public function __construct(private SalesOrderDataService $data, private AuditLogService $audit) {}

    public function delete(SalesOrderRow $order, int $revision, ?int $periodId = null): void
    {
        app(CycleLockService::class)->masters(
            fn () => DB::transaction(function () use ($order, $revision, $periodId) {
                $cycle = PlanningCycle::lockForUpdate()->findOrFail($order->planning_cycle_id);
                if ((int) $cycle->revision !== $revision) {
                    throw ValidationException::withMessages([
                        'revision' => 'Data SO berubah sejak halaman ditampilkan. Muat ulang halaman sebelum menghapus.',
                    ]);
                }
                $order = SalesOrderRow::lockForUpdate()->findOrFail($order->id);
                $periods = $cycle->periods()->orderBy('month')->get();
                if ($periodId !== null && ! $periods->contains('id', $periodId)) {
                    throw ValidationException::withMessages(['period' => 'Bulan forecast bukan anggota siklus terpilih.']);
                }
                if ($periodId !== null) {
                    $periods = $periods->where('id', $periodId);
                }
                $periodIds = $periods->pluck('id')->all();
                $rows = SalesOrderRow::whereIn('id', $this->data->identityRows($cycle, $order, $periodIds))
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
                    'cycle_id' => $cycle->id,
                    'cycle_revision' => $cycle->revision,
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
                $cycle->increment('revision');
                $this->audit->record('so.delete', $order, $before, null);
            }, 3),
        );
    }
}
