<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class BomConversionService
{
    protected function orders(PlanningState $planning, array $periodIds): Builder
    {
        return DB::table('sales_order_rows as so')
            ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')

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
        PlanningState $planning,
        array $periodIds,
        ?string $source = null,
        ?string $search = null,
    ): Builder {
        $orders = $this->orders($planning, $periodIds)->selectRaw('1');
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
                        'bom.source',
                        'bom.supplier_raw',
                        'bom.status',
                        'bom.category',
                        'bom.part_no_erp',
                        'bom.part_name',
                        'bom.specification',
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

    public function convert(iterable $items, PlanningState $planning, array $periodIds, ?array $quantities = null): Collection
    {
        $items = collect($items);
        if ($items->isEmpty()) {
            return collect();
        }
        $bom = BomMaster::whereIn('id', $items->pluck('bom_id')->unique())
            ->get()
            ->keyBy('id');
        $bom = app(BomMasterService::class)->withSoValidation($bom, $planning);
        $quantities ??= $this->quantities($periodIds, $bom->pluck('part_no_fg_erp')->unique());

        return $items->map(function ($entry) use ($bom, $quantities, $periodIds) {
            $item = $bom->get($entry->bom_id);
            $months = [];
            foreach ($periodIds as $periodId) {
                $quantity = $quantities[$item->part_no_fg_erp][$periodId] ?? null;
                $months[$periodId] = [
                    'quantity' => $quantity,
                    'requirement' => $this->requirement(
                        $quantity,
                        $item->use,
                        $item->rasio_ng,
                        $item->ukuran_material,
                    ),
                ];
            }

            return ['bom' => $item, 'months' => $months];
        });
    }

    public function requirement(
        ?string $quantity,
        ?string $use,
        ?string $rasioNg,
        int|string|null $ukuranMaterial = null,
    ): ?string {
        if ($quantity === null || $use === null) {
            return null;
        }

        $requirement = bcmul($quantity, $use, 6);
        if ($ukuranMaterial !== null && bccomp((string) $ukuranMaterial, '0', 0) > 0) {
            $requirement = bcdiv($requirement, (string) $ukuranMaterial, 6);
        }

        return $rasioNg === null || bccomp($rasioNg, '0', 6) === 0
            ? $requirement
            : bcmul($requirement, $rasioNg, 6);
    }

    private function quantities(array $periodIds, array|Collection|Builder $codes): array
    {
        if ($periodIds === []) {
            return [];
        }
        $totals = [];
        // Read each active SO quantity once; retain decimal casts and BCMath precision.
        $demand = SalesOrderQuantity::current()
            ->join('sales_order_rows as so', 'so.id', '=', 'sales_order_quantities.sales_order_row_id')
            ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')
            ->where('batch.type', 'SO')->whereNotNull('batch.committed_at')
            ->whereIn('so.erp_no', $codes)
            ->whereIn('sales_order_quantities.planning_period_id', $periodIds)
            ->select('sales_order_quantities.quantity', 'sales_order_quantities.planning_period_id', 'so.erp_no')
            ->cursor();
        foreach ($demand as $value) {
            $code = $value->erp_no;
            $id = $value->planning_period_id;
            $totals[$code][$id] = bcadd($totals[$code][$id] ?? '0', $value->quantity, 6);
        }

        return $totals;
    }

    public function all(Builder $query, PlanningState $planning, array $periodIds): \Generator
    {
        $quantities = $this->quantities($periodIds, (clone $query)->reorder()->select('bom.part_no_fg_erp')->distinct());
        foreach ($query->lazy(250)->chunk(250) as $chunk) {
            yield from $this->convert($chunk, $planning, $periodIds, $quantities);
        }
    }

    public function coverage(PlanningState $planning, array $periodIds): array
    {
        $unmatched = $this->orders($planning, $periodIds)
            ->whereNotExists(function (Builder $query) {
                $query->selectRaw('1')->from('bom_master as bom');
                $this->match($query);
            })
            ->distinct()
            ->orderBy('so.erp_no')
            ->pluck('so.erp_no');
        $covered = $this->orders($planning, $periodIds)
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

    public function forecastSnapshot(PlanningState $planning, array $periodIds): array
    {
        $months = $planning->periods()->whereIn('id', $periodIds)->pluck('month', 'id');
        $before = [];
        foreach ($months as $month) {
            $before[$month->format('Y-m-d')] = [];
        }
        $quantities = DB::table('sales_order_quantities as quantity')
            ->join('sales_order_rows as so', 'so.id', '=', 'quantity.sales_order_row_id')
            ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')

            ->where('batch.type', 'SO')
            ->whereNotNull('batch.committed_at')
            ->whereNull('quantity.superseded_at')
            ->whereIn('quantity.planning_period_id', $periodIds)
            ->select('so.erp_no', 'quantity.planning_period_id', 'quantity.quantity')
            ->get();
        foreach ($quantities as $quantity) {
            $month = $months[$quantity->planning_period_id]->format('Y-m-d');
            $code = $quantity->erp_no;
            $before[$month][$code] = bcadd($before[$month][$code] ?? '0', $quantity->quantity, 6);
        }

        return $before;
    }

    public function previousForecastQuantities(PlanningState $planning, array $periodIds): array
    {
        // Revision numbers disambiguate saves committed within the same second.
        // Joining actual quantities skips blank months in a partial SO upsert.
        $history = DB::table('sales_order_quantities as quantity')
            ->join('sales_order_rows as so', 'so.id', '=', 'quantity.sales_order_row_id')
            ->join('import_batches as batch', 'batch.id', '=', 'so.import_batch_id')

            ->where('batch.type', 'SO')
            ->whereNotNull('batch.committed_at')
            ->whereIn('quantity.planning_period_id', $periodIds)
            ->select('quantity.planning_period_id', 'batch.id', 'batch.planning_revision', 'batch.committed_at')
            ->distinct()
            ->orderByDesc('batch.planning_revision')
            ->orderByDesc('batch.committed_at')
            ->orderByDesc('batch.id')
            ->get();
        $latest = [];
        foreach ($history as $entry) {
            $latest[$entry->planning_period_id] ??= $entry->id;
        }
        if (! $latest) {
            return [];
        }

        $batches = ImportBatch::whereKey(array_unique($latest))->get()->keyBy('id');
        $months = $planning->periods()->whereIn('id', array_keys($latest))->get()->keyBy('id');
        $previous = [];
        $current = null;
        $deletions = null;
        foreach ($latest as $periodId => $batchId) {
            $batch = $batches[$batchId];
            $month = $months[$periodId]->month->format('Y-m-d');
            $stored = $batch->summary['forecast_before'] ?? [];
            if (array_key_exists($month, $stored)) {
                $previous[$periodId] = $stored[$month];

                continue;
            }

            // Old batches can be recovered from their recorded before/after diff.
            // A full replacement with removed rows has an incomplete legacy diff.
            if ($batch->mode === 'revise' && ! empty($batch->summary['removed_rows'])) {
                continue;
            }
            $deletions ??= AuditLog::where('action', 'so.delete')->get(['before']);
            $deletedSinceSave = $deletions->contains(fn ($log) => (int) ($log->before['planning_revision'] ?? $log->before['cycle_revision'] ?? -1) > (int) $batch->planning_revision &&
                in_array($month, $log->before['months'] ?? [], true));
            if ($deletedSinceSave) {
                continue;
            }
            $current ??= $this->forecastSnapshot($planning, $periodIds);
            $before = $current[$month] ?? [];
            $batch->loadMissing('rows');
            $recoverable = true;
            foreach ($batch->rows as $row) {
                $incoming = $row->normalized_values['months'][$month]['quantity'] ?? null;
                if ($incoming === null) {
                    continue;
                }
                $code = $row->normalized_values['erp_no'];
                $before[$code] = bcsub($before[$code] ?? '0', $incoming, 6);
                if ($batch->mode === 'manual') {
                    $old = $row->differences['before'] ?? null;
                    if ($old === null && ! empty($batch->summary['previous_item_id'])) {
                        $recoverable = false;
                        break;
                    }
                    $oldCode = $old['order']['erp_no'] ?? $code;
                    $oldQuantity = $old['quantities'][$periodId] ?? '0';
                } else {
                    $oldCode = $code;
                    $oldQuantity = $row->differences[$month]['before']['quantity'] ?? '0';
                }
                $before[$oldCode] = bcadd($before[$oldCode] ?? '0', $oldQuantity, 6);
            }
            if ($recoverable && ! collect($before)->contains(fn ($quantity) => bccomp($quantity, '0', 6) < 0)) {
                $previous[$periodId] = $before;
            }
        }

        return $previous;
    }

    public function withForecastChanges(Collection $rows, PlanningState $planning, array $periodIds): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }
        $previous = $this->previousForecastQuantities($planning, $periodIds);

        return $rows->map(function (array $row) use ($previous, $periodIds) {
            $row['previous_months'] = [];
            foreach ($periodIds as $periodId) {
                $row['previous_months'][$periodId] = isset($previous[$periodId])
                    ? $this->requirement(
                        $previous[$periodId][$row['bom']->part_no_fg_erp] ?? '0',
                        $row['bom']->use,
                        $row['bom']->rasio_ng,
                        $row['bom']->ukuran_material,
                    )
                    : null;
            }

            return $row;
        });
    }

    public static function forecastChange(?string $value, ?string $previous = null): array
    {
        $direction = 'unavailable';
        $label = 'Belum ada pembanding';
        $description = 'Riwayat sebelum penyimpanan SO terakhir belum tersedia.';
        if ($value === null) {
            $direction = 'missing';
            $label = 'Belum ada data';
            $description = 'SO bulan ini belum tersedia.';
        } elseif ($previous !== null) {
            $delta = bcsub((string) $value, (string) $previous, 6);
            $comparison = bccomp($delta, '0', 6);
            $description = 'Sebelumnya '.number_format((float) $previous, 2, ',', '.').
                ' → Sekarang '.number_format((float) $value, 2, ',', '.').
                '. Pembanding: SO sebelum penyimpanan terakhir pada bulan yang sama.';
            if ($comparison === 0) {
                $direction = 'same';
                $label = '0%';
            } elseif (bccomp((string) $previous, '0', 6) === 0) {
                $direction = 'new';
                $label = 'Baru';
            } else {
                $direction = $comparison > 0 ? 'up' : 'down';
                $absolute = $comparison > 0 ? $delta : bcsub('0', $delta, 6);
                $percentage = bcdiv(bcmul($absolute, '100', 10), (string) $previous, 8);
                $label = bccomp($percentage, '0.005', 8) < 0
                    ? '<0,01%'
                    : rtrim(rtrim(number_format((float) $percentage, 2, ',', '.'), '0'), ',').'%';
            }
        }
        $color = match ($direction) {
            'up' => 'text-success',
            'down' => 'text-danger',
            'new' => 'text-primary',
            default => 'text-secondary',
        };
        $symbol = match ($direction) {
            'up' => '↑',
            'down' => '↓',
            'same' => '—',
            default => '',
        };
        $accessible = match ($direction) {
            'up' => 'Naik '.$label,
            'down' => 'Turun '.$label,
            'same' => 'Tetap 0%',
            default => $label,
        };

        return compact('direction', 'label', 'description', 'color', 'symbol', 'accessible');
    }
}
