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
                    $field === 'snp' => number_format((float) $value, 0, ',', '.'),
                    $field === 'rasio_ng' => number_format((float) $value, 2, ',', '.'),
                    default => (string) $value,
                };
            };
        }
        foreach ($selectedPeriods as $period) {
            $columns['month_'.$period->id] = fn ($row) => $row['months'][$period->id]['requirement'] === null
                ? null : ImportCalculationFormula::formatInteger($row['months'][$period->id]['requirement']);
        }
        $filterRows = $query && (! $request->boolean('export') || $request->filled('filters'))
            ? $conversion->all(clone $query, $planning, $periodIds) : [];
        ['columnFilters' => $columnFilters, 'columnOptions' => $columnOptions, 'matchingKeys' => $matchingKeys] =
            $this->filterTableColumns(
                $request, $filterRows, $columns, fn ($row) => $row['bom']->id,
                $periods->map(fn ($period) => 'month_'.$period->id)->all(),
            );
        if ($query && $columnFilters) {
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
            ]);
        }
        $summary = [
            'fg' => $query ? (clone $query)->distinct()->count('bom.part_no_fg_erp') : 0,
            'materials' => $query ? (clone $query)->distinct()->count('bom.part_no_erp') : 0,
        ];
        $rows = $query ? $query->paginate(20)->withQueryString() : new LengthAwarePaginator([], 0, 20);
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
