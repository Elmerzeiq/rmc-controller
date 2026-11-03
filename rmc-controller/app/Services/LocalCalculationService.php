<?php

namespace App\Services;

use App\Models\LocalCalculationInput;
use App\Models\LocalCalculationPlan;
use App\Models\PlanningCycle;
use App\Models\PlanningPeriod;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LocalCalculationService
{
    public function __construct(
        private MaterialAccumulationService $accumulation,
        private BomConversionService $conversion,
        private AuditLogService $audit,
    ) {}

    public function key(string $erp, ?string $unit): string
    {
        return hash('sha256', json_encode([$erp, $unit], JSON_THROW_ON_ERROR));
    }

    public function rows(PlanningCycle $cycle, PlanningPeriod $period, ?string $search = null): Collection
    {
        abort_unless($period->planning_cycle_id === $cycle->id, 422, 'Bulan bukan anggota siklus terpilih.');
        $months = collect(range(0, 2))->map(fn ($offset) => $period->month->copy()->addMonths($offset)->format('Y-m-d'));
        $periodIds = $cycle->periods()->whereIn('month', $months)->pluck('id', 'month');
        $ids = $periodIds->values()->all();
        $plan = LocalCalculationPlan::where('planning_period_id', $period->id)->first();
        $inputs = $plan?->inputs()->get()->keyBy('material_key') ?? collect();
        $previousMonth = $period->month->copy()->subMonth();
        $previousPeriod = $cycle->periods()->where('month', $previousMonth->format('Y-m-d'))->first();
        $previousPlan = $previousPeriod ? LocalCalculationPlan::where('planning_period_id', $previousPeriod->id)->first() : null;
        $previousInputs = $previousPlan?->inputs()->get()->keyBy('material_key') ?? collect();
        $metadata = [];
        foreach ($this->conversion->items($cycle, $ids, 'LOCAL')->select('bom.*')->cursor() as $bom) {
            $key = $this->key($bom->part_no_erp, $bom->unit);
            foreach (['supplier_raw', 'div', 'status', 'category', 'part_no_old', 'snp'] as $field) {
                if ($bom->$field !== null && $bom->$field !== '') {
                    $value = $field === 'snp' ? bcadd((string) $bom->$field, '0', 6) : $bom->$field;
                    $metadata[$key][$field][$value] = $value;
                }
            }
        }

        return $this->accumulation->rows($cycle, $ids, 'LOCAL', $search)->map(function ($row) use ($inputs, $metadata, $periodIds, $months, $plan, $previousInputs, $previousMonth) {
            $key = $this->key($row['part_no_erp'], $row['unit']);
            $input = $inputs->get($key);
            $meta = $metadata[$key] ?? [];
            $row['material_key'] = $key;
            $row['input'] = $input;
            $previous = $previousInputs->get($key);
            $row['po_before_auto'] = $previous?->po_quantity !== null && $previous?->additional_po !== null;
            $row['po_before_month'] = $previousMonth->format('M-Y');
            $row['po_before'] = $row['po_before_auto']
                ? bcadd($previous->po_quantity, $previous->additional_po, 6)
                : $input?->po_before;
            $calculationInput = $input?->only(LocalCalculationInput::QUANTITIES) ?? [];
            $calculationInput['po_before'] = $row['po_before'];
            foreach (['supplier_raw', 'div', 'status', 'category', 'part_no_old', 'snp'] as $field) {
                $row['metadata'][$field] = array_values($meta[$field] ?? []);
            }
            $row['supplier'] = $input?->supplier ?? (count($row['metadata']['supplier_raw']) === 1 ? $row['metadata']['supplier_raw'][0] : null);
            $row['supplier_valid'] = $row['supplier'] === null || in_array($row['supplier'], $row['metadata']['supplier_raw'], true);
            $demands = $months->map(fn ($month) => isset($periodIds[$month]) ? $row['months'][$periodIds[$month]] : null)->all();
            [$row['demand'], $row['fc1'], $row['fc2']] = $demands;
            $row += $this->calculate(
                $row['demand'], $calculationInput,
                $plan?->working_days,
                count($row['metadata']['snp']) === 1 ? $row['metadata']['snp'][0] : null,
            );

            return $row;
        });
    }

    public function calculate(?string $demand, array $input, ?int $days, ?string $snp = null): array
    {
        $before = $input['po_before'] ?? null;
        $wh1 = $input['stock_wh1'] ?? null;
        $wh2 = $input['stock_wh2'] ?? null;
        $po = $input['po_quantity'] ?? null;
        $add = $input['additional_po'] ?? null;
        $stock = $wh1 !== null && $wh2 !== null ? bcadd($wh1, $wh2, 6) : null;
        $total = $po !== null && $add !== null ? bcadd($po, $add, 6) : null;
        $balance = $demand !== null && $stock !== null ? bcsub($demand, $stock, 6) : null;
        $end = $balance !== null && $total !== null ? bcsub($total, $balance, 6) : null;
        $positiveDemand = $demand !== null && bccomp($demand, '0', 6) > 0;
        $daily = $demand !== null && $days > 0 ? bcdiv($demand, (string) $days, 6) : null;
        // Compute days of cover from the unrounded monthly demand.
        $level = $positiveDemand && $days > 0 && $end !== null
            ? bcdiv(bcmul($end, (string) $days, 6), $demand, 6) : null;
        $percentage = $demand !== null && $before !== null && bccomp($before, '0', 6) > 0
            ? bcdiv(bcmul(bcsub($demand, $before, 6), '100', 6), $before, 6) : null;
        $recommended = $balance === null ? null : (bccomp($balance, '0', 6) > 0 ? $balance : '0.000000');
        if ($recommended !== null && $snp !== null && bccomp($snp, '0', 6) > 0) {
            $packs = bcdiv($recommended, $snp, 0);
            if (bccomp(bcmul($packs, $snp, 6), $recommended, 6) < 0) {
                $packs = bcadd($packs, '1', 0);
            }
            $recommended = bcmul($packs, $snp, 6);
        }

        return [
            'stock_total' => $stock, 'balance' => $balance, 'total_po' => $total,
            'estimated_stock_end' => $end, 'percentage' => $percentage,
            'use_per_day' => $daily, 'stock_level' => $level, 'recommended_po' => $recommended,
        ];
    }

    public function save(array $data): LocalCalculationPlan
    {
        return app(CycleLockService::class)->masters(fn () => DB::transaction(function () use ($data) {
            $cycle = PlanningCycle::lockForUpdate()->findOrFail($data['cycle']);
            $period = $cycle->periods()->findOrFail($data['period']);
            abort_unless($cycle->is_active, 422, 'Siklus nonaktif hanya dapat dilihat.');
            $plan = LocalCalculationPlan::firstOrCreate(['planning_period_id' => $period->id]);
            if ($plan->revision !== (int) $data['revision'] || (int) $cycle->revision !== (int) $data['cycle_revision']) {
                throw ValidationException::withMessages(['revision' => 'Data berubah sejak halaman dibuka. Muat ulang halaman sebelum menyimpan.']);
            }
            if ($data['kind'] === 'days') {
                $before = $plan->toArray();
                $plan->update(['working_days' => $data['working_days'], 'revision' => $plan->revision + 1]);
                $this->audit->record('calculation.local.days', $plan, $before, $plan->fresh()->toArray());

                return $plan->fresh();
            }
            $row = $this->rows($cycle, $period)->firstWhere('material_key', $data['material_key']);
            abort_unless($row, 422, 'Material LOCAL sudah tidak tersedia pada periode ini.');
            $supplier = $data['supplier'] ?? null;
            if (($row['metadata']['supplier_raw'] && $supplier === null) ||
                ($supplier !== null && ! in_array($supplier, $row['metadata']['supplier_raw'], true))) {
                throw ValidationException::withMessages(['supplier' => 'Pilih supplier dari BOM LOCAL aktif yang sesuai.']);
            }
            $input = $plan->inputs()->firstOrNew(['material_key' => $data['material_key']]);
            $before = $input->exists ? $input->toArray() : null;
            $values = [];
            foreach (LocalCalculationInput::QUANTITIES as $field) {
                // Automatic PO BEFORE is derived, never stored over the opening manual value.
                if ($field === 'po_before' && ($row['po_before_auto'] || ! array_key_exists($field, $data))) {
                    continue;
                }
                $values[$field] = isset($data[$field]) ? bcadd(str_replace(',', '.', $data[$field]), '0', 6) : null;
            }
            $input->fill([
                ...$values, 'part_no_erp' => $row['part_no_erp'], 'unit' => $row['unit'],
                'supplier' => $supplier, 'part_name' => $data['part_name'] ?? null,
            ])->save();
            $plan->increment('revision');
            $this->audit->record('calculation.local.input', $input, $before, $input->fresh()->toArray());

            return $plan->fresh();
        }, 3));
    }
}
