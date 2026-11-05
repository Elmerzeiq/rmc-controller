<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\Category;
use App\Models\ImportCalculationOpening;
use App\Models\ImportCalculationState;
use App\Models\ImportCalculationTarget;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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

    public function __construct(private MaterialAccumulationService $accumulation, private AuditLogService $audit, private StockLedgerService $ledger) {}

    public function key(string $erp, ?string $unit): string
    {
        return StockLedgerService::key($erp, $unit);
    }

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

        return $query->orderBy('part_no_erp')->orderBy('supplier_raw')->orderBy('unit')->orderBy('price')->orderBy('id')
            ->get($fields)
            ->uniqueStrict(fn (BomMaster $bom) => json_encode($bom->only($fields), JSON_THROW_ON_ERROR))->values();
    }

    public function calculate(?string $opening, ?string $forecast, ?string $nextForecast, ?string $target): array
    {
        if ($opening === null || $forecast === null || $nextForecast === null || $target === null) {
            return ['rm' => null, 'end_stock' => null, 'stock_level' => null];
        }
        $need = bcsub(bcadd(bcmul($target, $nextForecast, 12), $forecast, 12), $opening, 12);
        $rm = '0.000000';
        if (bccomp($need, '0', 12) > 0) {
            $rm = bcadd($need, '0', 6);
            // Round upward at storage precision so the target is never undershot.
            if (bccomp($rm, $need, 12) < 0) {
                $rm = bcadd($rm, '0.000001', 6);
            }
        }
        $end = bcsub(bcadd($opening, $rm, 6), $forecast, 6);

        return [
            'rm' => $rm, 'end_stock' => $end,
            'stock_level' => bccomp($nextForecast, '0', 6) > 0 ? bcdiv($end, $nextForecast, 6) : null,
        ];
    }

    private function materialGroups(?string $search): Collection
    {
        // Quantities belong to one ERP/unit, regardless of supplier, price or FG.
        $groups = $this->rows()->groupBy(fn ($bom) => $this->key($bom->part_no_erp, $bom->unit));

        return $groups->map(function ($items, $key) {
            $row = ['material_key' => $key, 'part_no_erp' => $items->first()->part_no_erp, 'unit' => $items->first()->unit];
            foreach (array_values(self::COLUMNS) as $field) {
                $row['metadata'][$field] = $items->pluck($field)->filter(fn ($v) => $v !== null && $v !== '')->uniqueStrict()->values()->all();
            }
            $row['category_missing'] = $items->contains(fn ($bom) => $bom->category === null || $bom->category === '');

            return $row;
        })->filter(function ($row) use ($search) {
            if ($search === null || $search === '') {
                return true;
            }
            foreach (array_diff(array_values(self::COLUMNS), ['snp', 'price']) as $field) {
                foreach ($row['metadata'][$field] as $value) {
                    if (mb_stripos($value, $search) !== false) {
                        return true;
                    }
                }
            }

            return false;
        })->sort(fn ($a, $b) => strcmp($a['part_no_erp'], $b['part_no_erp']) ?: strcmp($a['unit'] ?? '', $b['unit'] ?? ''))->values();
    }

    private function target(array $row, Collection $categories, Collection $targets): array
    {
        if ($row['category_missing'] || ! $row['metadata']['category']) {
            return [null, 'Lengkapi kategori material pada BOM Master.'];
        }
        $levels = [];
        foreach ($row['metadata']['category'] as $name) {
            $category = $categories->get($name);
            $target = $category ? $targets->get($category->id) : null;
            if (! $target) {
                return [null, 'Isi target level stok kategori '.$name.'.'];
            }
            $levels[] = $target->target_level;
        }
        $levels = array_values(array_unique($levels));

        return count($levels) === 1 ? [$levels[0], null]
            : [null, 'Target kategori berbeda untuk material dan UNIT yang sama. Samakan target atau kategori pada BOM.'];
    }

    public function monthlyRows(?PlanningPeriod $period, ?string $search = null): Collection
    {
        $groups = $this->materialGroups($search);
        $categories = Category::all()->keyBy('name');
        $targets = ImportCalculationTarget::all()->keyBy('category_id');
        $openings = collect();
        $forecast = [];
        $actual = [];
        $selectedMonth = $period?->month->format('Y-m-d');
        $start = $selectedMonth;
        if ($period && $groups->isNotEmpty()) {
            $openings = ImportCalculationOpening::with('period')->whereIn('material_key', $groups->pluck('material_key'))
                ->whereHas('period', fn ($query) => $query->where('month', '<=', $selectedMonth))->get();
            $start = $openings->map(fn ($input) => $input->period->month->format('Y-m-d'))->min() ?? $selectedMonth;
            $actual = $this->ledger->monthlyOpenings($groups->pluck('material_key')->all(), $selectedMonth);
            $actualStart = collect($actual)->flatMap(fn ($values) => array_keys($values))->min();
            $start = min($start, $actualStart ?? $start);
            $periods = PlanningPeriod::whereBetween('month', [$start, $period->month->copy()->addMonth()->format('Y-m-d')])->get()->keyBy('id');
            foreach ($this->accumulation->rows(PlanningState::current(), $periods->keys()->all(), 'IMPORT') as $demand) {
                $key = $this->key($demand['part_no_erp'], $demand['unit']);
                foreach ($demand['months'] as $id => $value) {
                    $forecast[$key][$periods[$id]->month->format('Y-m-d')] = $value;
                }
            }
        }
        $inputs = $openings->keyBy(fn ($input) => $input->material_key.'|'.$input->period->month->format('Y-m-d'));

        return $groups->map(function ($row) use ($period, $categories, $targets, $inputs, $forecast, $actual, $start, $selectedMonth) {
            [$row['target_level'], $row['target_error']] = $this->target($row, $categories, $targets);
            $row += ['forecast' => null, 'next_forecast' => null, 'opening_stock' => null, 'opening_auto' => false,
                'manual_opening' => null, 'opening_source' => null, 'rm' => null, 'end_stock' => null, 'stock_level' => null];
            if (! $period) {
                return $row;
            }
            $previousEnd = null;
            for ($month = CarbonImmutable::parse($start); $month->format('Y-m-d') <= $selectedMonth; $month = $month->addMonth()) {
                $date = $month->format('Y-m-d');
                $manual = $inputs->get($row['material_key'].'|'.$date)?->opening_stock;
                $isActual = array_key_exists($date, $actual[$row['material_key']] ?? []);
                $openingAuto = $isActual || $previousEnd !== null;
                $opening = $isActual ? $actual[$row['material_key']][$date] : ($openingAuto ? $previousEnd : $manual);
                $openingSource = $isActual ? 'actual' : ($openingAuto ? 'projection' : ($manual !== null ? 'manual' : null));
                $current = $forecast[$row['material_key']][$date] ?? null;
                $next = $forecast[$row['material_key']][$month->addMonth()->format('Y-m-d')] ?? null;
                $calculation = $this->calculate($opening, $current, $next, $row['target_level']);
                $previousEnd = $calculation['end_stock'];
                if ($date === $selectedMonth) {
                    $row = array_replace($row, $calculation, [
                        'forecast' => $current, 'next_forecast' => $next, 'opening_stock' => $opening,
                        'opening_auto' => $openingAuto, 'manual_opening' => $manual, 'opening_source' => $openingSource,
                    ]);
                }
            }

            return $row;
        });
    }

    private function lockState(array $data): ImportCalculationState
    {
        $planning = PlanningState::lockForUpdate()->findOrFail(1);
        $state = ImportCalculationState::lockForUpdate()->findOrFail(1);
        if ((int) $data['planning_revision'] !== $planning->revision || (int) $data['revision'] !== $state->revision) {
            throw ValidationException::withMessages(['revision' => 'Data berubah sejak halaman dibuka. Muat ulang sebelum menyimpan.']);
        }

        return $state;
    }

    public function saveOpening(array $data): string
    {
        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($data) {
            $state = $this->lockState($data);
            $period = PlanningPeriod::findOrFail($data['period']);
            $row = $this->monthlyRows($period)->firstWhere('material_key', $data['material_key']);
            if (! $row) {
                throw ValidationException::withMessages(['material_key' => 'Material IMPORT sudah tidak tersedia.']);
            }
            if ($row['opening_auto']) {
                throw ValidationException::withMessages(['opening_stock' => 'Stok awal sudah otomatis dari saldo aktual atau proyeksi bulan sebelumnya dan tidak dapat ditimpa.']);
            }
            $input = ImportCalculationOpening::firstOrNew(['planning_period_id' => $period->id, 'material_key' => $row['material_key']]);
            $before = $input->exists ? $input->toArray() : null;
            if (($data['opening_stock'] ?? null) === null) {
                if ($input->exists) {
                    $input->delete();
                }
                $after = null;
            } else {
                $input->fill(['part_no_erp' => $row['part_no_erp'], 'unit' => $row['unit'],
                    'opening_stock' => bcadd(str_replace(',', '.', $data['opening_stock']), '0', 6)])->save();
                $after = $input->fresh()->toArray();
            }
            $state->increment('revision');
            $this->audit->record('calculation.import.opening', $input, $before, $after);

            return $row['part_no_erp'];
        }, 3));
    }

    public function saveTargets(array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($data) {
            $state = $this->lockState($data);
            $ids = array_keys($data['targets']);
            if (Category::whereKey($ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['targets' => 'Kategori berubah. Muat ulang pengaturan.']);
            }
            $before = ImportCalculationTarget::whereIn('category_id', $ids)->get()->toArray();
            foreach ($data['targets'] as $categoryId => $value) {
                if ($value === null || $value === '') {
                    ImportCalculationTarget::where('category_id', $categoryId)->delete();
                } else {
                    ImportCalculationTarget::updateOrCreate(['category_id' => $categoryId], ['target_level' => bcadd(str_replace(',', '.', $value), '0', 6)]);
                }
            }
            $state->increment('revision');
            $this->audit->record('calculation.import.targets', $state, ['targets' => $before],
                ['targets' => ImportCalculationTarget::whereIn('category_id', $ids)->get()->toArray()]);
        }, 3));
    }
}
