<?php

namespace App\Http\Controllers;

use App\Models\BomMaster;
use App\Models\PlanningState;
use App\Services\BomConversionService;
use App\Services\ExcelHeaderMapper;
use App\Services\ImportCalculationFormula;
use App\Services\ReportExportService;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class BomConversionController extends Controller
{
    public function index(Request $request, BomConversionService $conversion, ReportExportService $exports)
    {
        $data = $request->validate([

            'period' => 'nullable|integer|exists:planning_periods,id',
            'source' => 'nullable|in:LOCAL,IMPORT',
            'q' => 'nullable|string|max:255',
            'export' => 'nullable|boolean',
            'page' => 'nullable|integer|min:1',
        ]);
        $perPage = $this->tablePageSize($request);
        $planning = PlanningState::current();
        $periods = $planning->periods()->orderBy('month')->get();
        if ($request->filled('period')) {
            abort_unless(
                $periods->contains('id', $request->integer('period')),
                422,
                'Bulan forecast tidak tersedia.',
            );
        }
        $selectedPeriods = $request->filled('period') ? $periods->where('id', $request->integer('period')) : $periods;
        $periodIds = $selectedPeriods->pluck('id')->all();
        $source = $data['source'] ?? null;
        $bomFields = ExcelHeaderMapper::BOM;
        $query = $planning ? $conversion->items($planning, $periodIds, $source, $data['q'] ?? null) : null;
        $columns = [];
        foreach ($bomFields as $field) {
            $columns[$field] = function ($row) use ($field) {
                $value = $row['bom']->$field;

                return match (true) {
                    $value === null => null,
                    $field === 'price' => 'Rp '.BomMaster::formatPrice($value),
                    $field === 'use' => BomMaster::formatUse($value),
                    $field === 'snp' => number_format((float) $value, 0, '.', ','),
                    $field === 'rasio_ng' => number_format((float) $value, 2, '.', ','),
                    default => (string) $value,
                };
            };
        }
        foreach ($selectedPeriods as $period) {
            $columns['month_'.$period->id] = fn ($row) => $row['months'][$period->id]['requirement'] === null
                ? null : ImportCalculationFormula::formatInteger($row['months'][$period->id]['requirement']);
        }
        $allowedFields = $periods->map(fn ($period) => 'month_'.$period->id)->all();
        $request->validate(['column_options' => 'nullable|in:'.implode(',', array_keys($columns))]);
        ['columnFilters' => $columnFilters] = $this->filterTableColumns(
            $request, [], $columns, fn () => null, $allowedFields,
        );
        if ($request->filled('column_options')) {
            $field = $request->input('column_options');
            if (str_starts_with($field, 'month_')) {
                $optionRows = $conversion->all(clone $query, $planning, [(int) substr($field, 6)]);
            } elseif ($field === 'validasi_so') {
                // Every conversion item already has active, committed SO.
                return response()->json(['options' => $query->exists() ? [['value' => 'OK', 'label' => 'OK']] : []]);
            } else {
                $optionRows = BomMaster::whereIn('id', (clone $query)->reorder()->select('bom.id'))
                    ->select($field)->distinct()->get()->map(fn ($bom) => ['bom' => $bom]);
            }
            $options = $this->filterTableColumns(
                $request, $optionRows, [$field => $columns[$field]], fn () => null,
                [...array_keys($columns), ...$allowedFields],
            );

            return response()->json(['options' => $options['columnOptions'][0]['options']]);
        }
        $columnOptions = array_map(fn ($field) => ['field' => $field, 'options' => null], array_keys($columns));
        if ($query && $columnFilters) {
            foreach ($columnFilters as $field => $values) {
                if (! str_starts_with($field, 'month_') && ! in_array($field, ['validasi_so', 'price', 'snp', 'use', 'rasio_ng'], true)) {
                    $query->where(function ($filter) use ($field, $values) {
                        $filter->whereIn('bom.'.$field, $values);
                        if (in_array('', $values, true)) {
                            $filter->orWhereNull('bom.'.$field);
                        }
                    });
                }
            }
            // Monthly filters need only their selected months; metadata filters need no forecast calculation.
            $filterPeriodIds = array_map(
                fn ($field) => (int) substr($field, 6),
                array_values(array_filter(array_keys($columnFilters), fn ($field) => str_starts_with($field, 'month_'))),
            );
            ['matchingKeys' => $matchingKeys] = $this->filterTableColumns(
                $request, $conversion->all(clone $query, $planning, $filterPeriodIds),
                array_intersect_key($columns, $columnFilters), fn ($row) => $row['bom']->id,
                [...array_keys($columns), ...$allowedFields],
            );
            $query->whereIntegerInRaw('bom.id', $matchingKeys);
        }

        if ($request->boolean('export')) {
            abort_unless($query, 422, 'Belum ada periode. Tambahkan SO terlebih dahulu.');
            $headers = [
                ...array_keys($bomFields),
                ...$selectedPeriods->map(fn ($period) => $period->month->format('M-y'))->all(),
            ];
            $rows = (function () use ($conversion, $query, $planning, $periodIds, $selectedPeriods, $bomFields) {
                foreach ($conversion->all($query, $planning, $periodIds) as $row) {
                    $values = [];
                    foreach ($bomFields as $field) {
                        $values[] = $row['bom']->$field;
                    }
                    foreach ($selectedPeriods as $period) {
                        $values[] = $row['months'][$period->id]['requirement'];
                    }
                    yield $values;
                }
            })();

            return $exports->download('bom-conversion', $headers, $rows, [
                ...ExcelHeaderMapper::bomNumericColumns(),
                ...count($headers) > count($bomFields) ? range(count($bomFields), count($headers) - 1) : [],
            ], [
                array_search('use', array_values(ExcelHeaderMapper::BOM), true)
                    => '#,##0.##############;[Red]-#,##0.##############',
            ]);
        }
        $summary = [
            'fg' => $query ? (clone $query)->distinct()->count('bom.part_no_fg_erp') : 0,
            'materials' => $query ? (clone $query)->distinct()->count('bom.part_no_erp') : 0,
        ];
        $rows = $query ? $query->paginate($perPage)->withQueryString() : new LengthAwarePaginator([], 0, $perPage);
        if ($query) {
            $rows->setCollection($conversion->withForecastChanges(
                $conversion->convert($rows->getCollection(), $planning, $periodIds), $planning, $periodIds,
            ));
        }
        $coverage = $planning
            ? $conversion->coverage($planning, $periodIds)
            : ['unmatched' => collect(), 'missing_period_ids' => []];

        return view(
            'bom-conversion.index',
            compact(
                'planning',
                'periods',
                'selectedPeriods',
                'source',
                'summary',
                'rows',
                'coverage',
                'bomFields',
                'columnOptions',
                'columnFilters',
            ),
        );
    }
}
