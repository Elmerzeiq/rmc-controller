<?php

namespace App\Services;

use App\Models\ImportBatch;
use App\Models\LocalCalculationPlan;
use App\Models\PlanningCycle;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlanningCycleManagementService
{
    public function __construct(private PlanningPeriodService $periods, private AuditLogService $audit) {}

    public function update(PlanningCycle $cycle, array $data): void
    {
        app(CycleLockService::class)->masters(
            fn () => DB::transaction(function () use ($cycle, $data) {
                $cycle = PlanningCycle::lockForUpdate()->findOrFail($cycle->id);
                $this->assertRevision($cycle, (int) $data['revision']);
                $months = $this->periods->range($data['base_month'], $data['end_month']);
                $removed = $cycle->periods()->whereNotIn('month', $months);
                if ((clone $removed)->whereHas('salesQuantities')->exists() || (clone $removed)->whereHas('localCalculationPlan')->exists()) {
                    throw ValidationException::withMessages([
                        'end_month' => 'Rentang tidak boleh mengeluarkan bulan yang memiliki data SO, riwayat revisi, atau draft Calculation Local. Hapus SO aktif lalu hapus siklus jika seluruh periode ingin dibuang.',
                    ]);
                }

                $before = $cycle->toArray();
                $removed->delete();
                foreach ($months as $month) {
                    $cycle->periods()->firstOrCreate(['month' => $month]);
                }
                $cycle->update([
                    'name' => $data['name'],
                    'base_month' => $months[0],
                    'end_month' => end($months),
                    'is_active' => $data['is_active'],
                ]);
                $cycle->increment('revision');
                $this->audit->record('cycle.update', $cycle, $before, $cycle->toArray());
            }, 3),
        );
    }

    public function delete(PlanningCycle $cycle, int $revision): void
    {
        app(CycleLockService::class)->masters(
            fn () => DB::transaction(function () use ($cycle, $revision) {
                $cycle = PlanningCycle::lockForUpdate()->findOrFail($cycle->id);
                $this->assertRevision($cycle, $revision);
                $rows = SalesOrderRow::where('planning_cycle_id', $cycle->id);
                $quantities = SalesOrderQuantity::whereIn('sales_order_row_id', (clone $rows)->select('id'));
                if ((clone $quantities)->current()->exists()) {
                    throw ValidationException::withMessages([
                        'cycle' => 'Siklus masih memiliki data SO aktif. Hapus data SO pada siklus ini terlebih dahulu melalui Data SO.',
                    ]);
                }

                $batches = ImportBatch::where('planning_cycle_id', $cycle->id)->lockForUpdate()->get();
                $before = [
                    ...$cycle->toArray(),
                    'periods' => $cycle->periods()->orderBy('month')->get()->toArray(),
                    'local_calculations' => LocalCalculationPlan::whereIn('planning_period_id', $cycle->periods()->select('id'))->with('inputs')->get()->toArray(),
                    'archived_rows' => (clone $rows)->count(),
                    'archived_quantities' => (clone $quantities)->count(),
                    'import_batch_ids' => $batches->pluck('id')->all(),
                ];
                $deletedCycle = [
                    'id' => $cycle->id,
                    'name' => $cycle->name,
                    'base_month' => $cycle->base_month->format('Y-m-d'),
                    'end_month' => $cycle->end_month->format('Y-m-d'),
                    'deleted_at' => now()->toIso8601String(),
                ];
                foreach ($batches as $batch) {
                    $changes = [
                        'planning_cycle_id' => null,
                        'cycle_name' => $cycle->name,
                        'summary' => [...($batch->summary ?? []), 'deleted_cycle' => $deletedCycle],
                    ];
                    if ($batch->type === 'SO') {
                        $changes['status'] = $batch->committed_at ? 'superseded' : 'failed';
                        $changes['failure_message'] = 'Planning cycle telah dihapus. Riwayat dan file sumber tetap tersedia. Untuk memakai data ini, unggah ulang ke siklus lain.';
                    }
                    $batch->update($changes);
                }
                $quantities->delete();
                $rows->delete();
                $cycle->periods()->delete();
                $cycle->delete();
                $this->audit->record('cycle.delete', $cycle, $before, null);
            }, 3),
        );
    }

    private function assertRevision(PlanningCycle $cycle, int $revision): void
    {
        if ((int) $cycle->revision !== $revision) {
            throw ValidationException::withMessages([
                'revision' => 'Siklus berubah sejak halaman ditampilkan. Muat ulang halaman sebelum melanjutkan.',
            ]);
        }
    }
}
