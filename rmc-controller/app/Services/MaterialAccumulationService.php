<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\PlanningState;
use Illuminate\Support\Collection;

class MaterialAccumulationService
{
    public function __construct(private BomConversionService $conversion) {}

    public function rows(
        PlanningState $planning,
        array $periodIds,
        ?string $source = null,
        ?string $search = null,
        ?array $materialCodes = null,
    ): Collection {
        $query = $this->conversion->items($planning, $periodIds, $source);
        if ($search !== null && $search !== '') {
            $query->whereLike('bom.part_no_erp', '%'.$search.'%');
        }

        if ($materialCodes !== null) {
            $query->whereIn('bom.part_no_erp', $materialCodes);
        }

        $groups = [];
        // Sum every conversion row before pagination so contributions on other pages are included.
        foreach ($this->conversion->all($query, $planning, $periodIds) as $row) {
            $bom = $row['bom'];
            $key = json_encode([$bom->part_no_erp, $bom->source, $bom->unit], JSON_THROW_ON_ERROR);
            $groups[$key] ??= [
                'part_no_erp' => $bom->part_no_erp,
                'source' => $bom->source,
                'unit' => $bom->unit,
                'fg_codes' => [],
                'period_fg_codes' => [],
                'bom_rows' => 0,
                'months' => array_fill_keys($periodIds, null),
            ];
            $groups[$key]['fg_codes'][$bom->part_no_fg_erp] = true;
            $groups[$key]['bom_rows']++;
            foreach ($periodIds as $periodId) {
                $requirement = $row['months'][$periodId]['requirement'];
                if ($requirement !== null) {
                    $groups[$key]['period_fg_codes'][$periodId][$bom->part_no_fg_erp] = true;
                    $groups[$key]['months'][$periodId] = bcadd(
                        $groups[$key]['months'][$periodId] ?? '0',
                        $requirement,
                        6,
                    );
                }
            }
        }

        return collect($groups)->map(function (array $row) {
            $row['fg_count'] = count($row['fg_codes']);
            $row['fg_counts'] = array_map('count', $row['period_fg_codes']);
            unset($row['fg_codes'], $row['period_fg_codes']);

            return $row;
        })->sort(fn ($a, $b) => strcmp($a['part_no_erp'], $b['part_no_erp'])
            ?: strcmp($a['source'], $b['source'])
            ?: strcmp($a['unit'] ?? '', $b['unit'] ?? ''))->values();
    }

    private function materialKey(string $code, string $source, ?string $unit): string
    {
        return json_encode([$code, $source, $unit], JSON_THROW_ON_ERROR);
    }

    public function withForecastChanges(Collection $rows, PlanningState $planning, array $periodIds): Collection
    {
        if ($rows->isEmpty()) {
            return $rows;
        }
        $previous = $this->conversion->previousForecastQuantities($planning, $periodIds);
        $totals = [];
        $keys = $rows->mapWithKeys(fn ($row) => [
            $this->materialKey($row['part_no_erp'], $row['source'], $row['unit']) => true,
        ]);
        // Include FG removed by the last full revision when their material still
        // exists in the current table. Keep SOURCE and UNIT groups independent.
        $bom = BomMaster::currentMaster()->whereIn('part_no_erp', $rows->pluck('part_no_erp')->unique())->get();
        foreach ($bom as $item) {
            $key = $this->materialKey($item->part_no_erp, $item->source, $item->unit);
            if (! $keys->has($key)) {
                continue;
            }
            foreach ($previous as $periodId => $quantities) {
                $totals[$key][$periodId] = bcadd(
                    $totals[$key][$periodId] ?? '0',
                    $this->conversion->requirement(
                        $quantities[$item->part_no_fg_erp] ?? '0',
                        $item->use,
                        $item->rasio_ng,
                        $item->ukuran_material,
                    ),
                    6,
                );
            }
        }

        return $rows->map(function (array $row) use ($previous, $totals, $periodIds) {
            $key = $this->materialKey($row['part_no_erp'], $row['source'], $row['unit']);
            $row['previous_months'] = [];
            foreach ($periodIds as $periodId) {
                $row['previous_months'][$periodId] = isset($previous[$periodId])
                    ? ($totals[$key][$periodId] ?? '0.000000')
                    : null;
            }

            return $row;
        });
    }
}
