<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\PlanningCycle;
use App\Models\SalesOrderQuantity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BomConversionService
{
    protected function orders(PlanningCycle $cycle, array $periodIds): Builder
    {
        return DB::table('sales_order_rows as so')
            ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')
            ->where('so.planning_cycle_id', $cycle->id)
            ->whereNotNull('batch.committed_at')
            ->where('batch.type', 'SO')
            ->whereExists(function (Builder $query) use ($periodIds) {
                $query
                    ->selectRaw('1')
                    ->from('sales_order_quantities as quantity')
                    ->whereColumn('quantity.sales_order_row_id', 'so.id')
                    ->whereNull('quantity.superseded_at')
                    ->whereIn('quantity.planning_period_id', $periodIds);
            });
    }

    protected function match(Builder $query): void
    {
        $query
            ->whereColumn('bom.part_no_fg_erp', 'so.erp_no')
            ->where('bom.is_current', true)
            ->where('bom.is_active', true);
        if ($query->getConnection()->getDriverName() === 'mysql') {
            $query->whereRaw('CAST(bom.part_no_fg_erp AS BINARY) = CAST(so.erp_no AS BINARY)');
        }
    }

    public function items(
        PlanningCycle $cycle,
        array $periodIds,
        ?string $source = null,
        ?string $search = null,
    ): Builder {
        $orders = $this->orders($cycle, $periodIds)->selectRaw('1');
        $this->match($orders);
        $query = DB::table('bom_master as bom')
            ->where('bom.is_current', true)
            ->where('bom.is_active', true)
            ->whereExists($orders);
        if ($source) {
            $query->where('bom.source', $source);
        }
        if ($search !== null && $search !== '') {
            $query->where(function (Builder $query) use ($search) {
                foreach (
                    [
                        'bom.div',
                        'bom.customer',
                        'bom.model_name',
                        'bom.model_code',
                        'bom.part_no_fg',
                        'bom.part_no_fg_erp',
                        'bom.validasi_so',
                        'bom.source',
                        'bom.supplier_raw',
                        'bom.status',
                        'bom.category',
                        'bom.part_no_erp',
                        'bom.part_no_old',
                    ] as $column
                ) {
                    $query->orWhereLike($column, '%'.$search.'%');
                }
            });
        }

        return $query
            ->select('bom.id as bom_id')
            ->orderBy('bom.part_no_fg_erp')
            ->orderBy('bom.part_no_erp')
            ->orderBy('bom.source')
            ->orderBy('bom.id');
    }

    public function convert(iterable $items, PlanningCycle $cycle, array $periodIds): Collection
    {
        $items = collect($items);
        if ($items->isEmpty()) {
            return collect();
        }
        $bom = BomMaster::whereIn('id', $items->pluck('bom_id')->unique())
            ->get()
            ->keyBy('id');
        $orders = $this->orders($cycle, $periodIds)
            ->whereIn('so.erp_no', $bom->pluck('part_no_fg_erp')->unique())
            ->select('so.id');
        $demand = SalesOrderQuantity::current()
            ->whereIn('planning_period_id', $periodIds)
            ->whereIn('sales_order_row_id', $orders)
            ->with('row:id,erp_no')
            ->get();
        $quantities = [];
        foreach ($demand as $value) {
            $code = $value->row->erp_no;
            $periodId = $value->planning_period_id;
            $quantities[$code][$periodId] = bcadd($quantities[$code][$periodId] ?? '0', $value->quantity, 6);
        }

        return $items->map(function ($entry) use ($bom, $quantities, $periodIds) {
            $item = $bom->get($entry->bom_id);
            $months = [];
            foreach ($periodIds as $periodId) {
                $quantity = $quantities[$item->part_no_fg_erp][$periodId] ?? null;
                $months[$periodId] = [
                    'quantity' => $quantity,
                    'requirement' => $quantity === null ? null : bcmul($quantity, $item->use, 6),
                ];
            }

            return ['bom' => $item, 'months' => $months];
        });
    }

    public function all(Builder $query, PlanningCycle $cycle, array $periodIds): \Generator
    {
        foreach ($query->lazy(250)->chunk(250) as $chunk) {
            yield from $this->convert($chunk, $cycle, $periodIds);
        }
    }

    public function coverage(PlanningCycle $cycle, array $periodIds): array
    {
        $unmatched = $this->orders($cycle, $periodIds)
            ->whereNotExists(function (Builder $query) {
                $query->selectRaw('1')->from('bom_master as bom');
                $this->match($query);
            })
            ->distinct()
            ->orderBy('so.erp_no')
            ->pluck('so.erp_no');
        $covered = $this->orders($cycle, $periodIds)
            ->join('sales_order_quantities as active_quantity', 'active_quantity.sales_order_row_id', '=', 'so.id')
            ->whereNull('active_quantity.superseded_at')
            ->whereIn('active_quantity.planning_period_id', $periodIds)
            ->distinct()
            ->pluck('active_quantity.planning_period_id');

        return [
            'unmatched' => $unmatched,
            'missing_period_ids' => array_values(array_diff($periodIds, $covered->all())),
        ];
    }
}
