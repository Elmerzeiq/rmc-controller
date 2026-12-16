<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SalesOrderDataService
{
    public function __construct(private ImportDiffService $diff) {}

    private function orders(PlanningState $planning, array $periodIds): Builder
    {
        return DB::table('sales_order_rows as so')
            ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')

            ->where('batch.type', 'SO')
            ->whereNotNull('batch.committed_at')
            ->whereExists(function (Builder $query) use ($periodIds) {
                $query->selectRaw('1')
                    ->from('sales_order_quantities as quantity')
                    ->whereColumn('quantity.sales_order_row_id', 'so.id')
                    ->whereNull('quantity.superseded_at')
                    ->whereIn('quantity.planning_period_id', $periodIds);
            });
    }

    public function items(PlanningState $planning, array $periodIds, ?string $search = null): Builder
    {
        $identities = $this->orders($planning, $periodIds)->selectRaw('MAX(so.id)');
        foreach (ImportDiffService::SO_IDENTITY as $field) {
            if ($identities->getConnection()->getDriverName() === 'mysql') {
                $identities->groupByRaw('CAST(so.'.$field.' AS BINARY)');
            } else {
                $identities->groupBy('so.'.$field);
            }
        }

        $query = DB::table('sales_order_rows as so')->whereIn('so.id', $identities);
        if ($search !== null && $search !== '') {
            $query->where(function (Builder $query) use ($search) {
                foreach (ExcelHeaderMapper::SO as $field) {
                    $query->orWhereLike('so.'.$field, '%'.$search.'%');
                }
            });
        }

        return $query->select('so.id as row_id')
            ->orderBy('so.customer_code')
            ->orderBy('so.erp_no')
            ->orderBy('so.destination')
            ->orderBy('so.part_no')
            ->orderBy('so.model_code')
            ->orderBy('so.id');
    }

    private function matchIdentity(Builder $query, SalesOrderRow $order): void
    {
        foreach (ImportDiffService::SO_IDENTITY as $field) {
            if ($order->$field === null) {
                $query->whereNull('so.'.$field);
            } elseif ($query->getConnection()->getDriverName() === 'mysql') {
                $query->whereRaw('CAST(so.'.$field.' AS BINARY) = CAST(? AS BINARY)', [$order->$field]);
            } else {
                $query->where('so.'.$field, $order->$field);
            }
        }
    }

    public function identityRows(PlanningState $planning, SalesOrderRow $order, array $periodIds): Builder
    {
        return $this->orders($planning, $periodIds)
            ->where(function (Builder $query) use ($order) {
                $this->matchIdentity($query, $order);
            })->select('so.id');
    }

    public function present(iterable $items, PlanningState $planning, array $periodIds): Collection
    {
        $items = collect($items);
        if ($items->isEmpty()) {
            return collect();
        }
        $orders = SalesOrderRow::whereIn('id', $items->pluck('row_id'))->get()->keyBy('id');
        // Recheck saved SO against the current active BOM on every read.
        $bomCodes = BomMaster::currentMaster()
            ->whereIn('part_no_fg_erp', $orders->pluck('erp_no')->uniqueStrict())
            ->pluck('part_no_fg_erp')->all();
        $sourceRows = $this->orders($planning, $periodIds)
            ->where(function (Builder $matches) use ($orders) {
                foreach ($orders as $order) {
                    $matches->orWhere(function (Builder $identity) use ($order) {
                        $this->matchIdentity($identity, $order);
                    });
                }
            })
            ->select('so.id');
        $quantities = SalesOrderQuantity::current()
            ->whereIn('planning_period_id', $periodIds)
            ->whereIn('sales_order_row_id', $sourceRows)
            ->with('row:id,customer_code,destination,erp_no,part_no,model_code')
            ->get();
        $totals = [];
        foreach ($quantities as $quantity) {
            $key = $this->diff->identity('SO', $quantity->row->toArray());
            $period = $quantity->planning_period_id;
            $totals[$key][$period] = bcadd($totals[$key][$period] ?? '0', $quantity->quantity, 6);
        }

        return $items->map(function ($item) use ($orders, $totals, $periodIds, $bomCodes) {
            $order = $orders->get($item->row_id);
            $key = $this->diff->identity('SO', $order->toArray());
            $months = [];
            foreach ($periodIds as $period) {
                $months[$period] = $totals[$key][$period] ?? null;
            }

            return [
                'order' => $order,
                'validasi_bom' => in_array($order->erp_no, $bomCodes, true) ? 'OK' : 'CEK',
                'months' => $months,
            ];
        });
    }

    public function all(Builder $query, PlanningState $planning, array $periodIds): \Generator
    {
        foreach ($query->lazy(250)->chunk(250) as $chunk) {
            yield from $this->present($chunk, $planning, $periodIds);
        }
    }
}
