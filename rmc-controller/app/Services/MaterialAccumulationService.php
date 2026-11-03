<?php

namespace App\Services;

use App\Models\PlanningCycle;
use Illuminate\Support\Collection;

class MaterialAccumulationService
{
    public function __construct(private BomConversionService $conversion) {}

    public function rows(
        PlanningCycle $cycle,
        array $periodIds,
        ?string $source = null,
        ?string $search = null,
    ): Collection {
        $query = $this->conversion->items($cycle, $periodIds, $source);
        if ($search !== null && $search !== '') {
            $query->whereLike('bom.part_no_erp', '%'.$search.'%');
        }

        $groups = [];
        // Sum every conversion row before pagination so contributions on other pages are included.
        foreach ($this->conversion->all($query, $cycle, $periodIds) as $row) {
            $bom = $row['bom'];
            $key = json_encode([$bom->part_no_erp, $bom->source, $bom->unit], JSON_THROW_ON_ERROR);
            $groups[$key] ??= [
                'part_no_erp' => $bom->part_no_erp,
                'source' => $bom->source,
                'unit' => $bom->unit,
                'fg_codes' => [],
                'bom_rows' => 0,
                'months' => array_fill_keys($periodIds, null),
            ];
            $groups[$key]['fg_codes'][$bom->part_no_fg_erp] = true;
            $groups[$key]['bom_rows']++;
            foreach ($periodIds as $periodId) {
                $requirement = $row['months'][$periodId]['requirement'];
                if ($requirement !== null) {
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
            unset($row['fg_codes']);

            return $row;
        })->sort(fn ($a, $b) => strcmp($a['part_no_erp'], $b['part_no_erp'])
            ?: strcmp($a['source'], $b['source'])
            ?: strcmp($a['unit'] ?? '', $b['unit'] ?? ''))->values();
    }
}
