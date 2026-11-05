<?php

namespace App\Services;

use App\Models\BomMaster;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ImportCalculationService
{
    public const COLUMNS = [
        'PART NO ERP' => 'part_no_erp',
        'PART NO OLD' => 'part_no_old',
        'PART NAME' => 'part_name',
        'SPEK MATERIAL' => 'specification',
        'STATUS' => 'status',
        'SUPPLIER' => 'supplier_raw',
        'CATEGORY' => 'category',
        'SNP' => 'snp',
        'UNIT' => 'unit',
        'HARGA' => 'price',
    ];

    public function rows(?string $search = null): Collection
    {
        $query = BomMaster::currentMaster()->source('IMPORT');
        if ($search !== null && $search !== '') {
            $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
            $query->where(function (Builder $query) use ($pattern) {
                foreach (array_diff(array_values(self::COLUMNS), ['snp', 'price']) as $field) {
                    $column = $query->getQuery()->getGrammar()->wrap($field);
                    $query->orWhereRaw($column." LIKE ? ESCAPE '!'", [$pattern]);
                }
            });
        }

        $fields = array_values(self::COLUMNS);

        // A material reused by several FG appears once when every displayed attribute matches.
        // Keep differing suppliers, units, prices or other attributes as separate rows.
        return $query->orderBy('part_no_erp')->orderBy('supplier_raw')->orderBy('unit')->orderBy('price')->orderBy('id')
            ->get($fields)
            ->uniqueStrict(fn (BomMaster $bom) => json_encode($bom->only($fields), JSON_THROW_ON_ERROR))
            ->values();
    }
}
