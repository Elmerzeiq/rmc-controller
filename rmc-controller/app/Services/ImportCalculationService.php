<?php

namespace App\Services;

use App\Models\A3ReportLine;
use App\Models\AuditLog;
use App\Models\BomMaster;
use App\Models\ImportCalculationInput;
use App\Models\MaterialMonthClosing;
use App\Models\MaterialMonthClosingLine;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ImportCalculationService
{
    public const COLUMNS = [
        'PART NO ERP' => 'part_no_erp', 'PART NO CUSTOMER' => 'part_no_old',
        'PART NAME' => 'part_name', 'SPESIFIKASI' => 'specification', 'STATUS' => 'status',
        'SUPPLIER' => 'supplier_raw', 'CATEGORY' => 'category', 'SNP' => 'snp',
        'UNIT' => 'unit', 'HARGA' => 'price',
    ];

    public const MONTH_COLUMNS = [
        'PO' => 'plan', 'USE' => 'forecast',
        'ESTIMASI STOK END' => 'stock_end', 'LEVEL STOCK' => 'stock_level',
        'LEVEL AKTUAL' => 'actual_stock_level',
    ];

    public function __construct(private MaterialAccumulationService $accumulation, private ImportCalculationFormula $formula,
        private AuditLogService $audit) {}

    public function key(string $erp, ?string $unit, string $source = 'IMPORT'): string
    {
        // Preserve existing IMPORT identities and separate LOCAL stock by SOURCE.
        return hash('sha256', json_encode($source === 'IMPORT' ? [$erp, $unit] : [$source, $erp, $unit], JSON_THROW_ON_ERROR));
    }

    public function revision(): string
    {
        return hash('sha256', ImportCalculationInput::orderBy('id')->get(['id', 'revision'])->toJson());
    }

    public function materials(?string $search, ?string $source): Collection
    {
        return ImportMaterialReferenceCache::remember([$search, $source], fn () => $this->loadMaterials($search, $source));
    }

    private function loadMaterials(?string $search, ?string $source): Collection
    {
        return BomMaster::currentMaster()->when($source, fn ($query) => $query->source($source))->orderBy('part_no_erp')->orderBy('supplier_raw')->orderBy('id')
            ->get([...array_values(self::COLUMNS), 'source'])->groupBy(fn ($item) => $this->key($item->part_no_erp, $item->unit, $item->source))
            ->map(function ($items, $key) {
                $row = ['material_key' => $key, 'part_no_erp' => $items->first()->part_no_erp, 'unit' => $items->first()->unit, 'source' => $items->first()->source];
                foreach (array_values(self::COLUMNS) as $field) {
                    $row['metadata'][$field] = $items->pluck($field)->filter(fn ($value) => $value !== null && $value !== '')
                        ->uniqueStrict()->values()->all();
                }
                // A missing SNP on one active composition is not silently replaced by another.
                $row['snp'] = $items->contains(fn ($item) => $item->snp === null) || count($row['metadata']['snp']) !== 1
                    ? null : $row['metadata']['snp'][0];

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
            })->sort(fn ($a, $b) => strcmp($a['part_no_erp'], $b['part_no_erp'])
                ?: strcmp($a['source'], $b['source']) ?: strcmp($a['unit'] ?? '', $b['unit'] ?? ''))->values();
    }

    public function materialOptions(?string $source = 'IMPORT'): Collection
    {
        return $this->materials(null, $source)->map(fn ($row) => [
            'material_key' => $row['material_key'], 'part_no_erp' => $row['part_no_erp'], 'unit' => $row['unit'], 'source' => $row['source'],
        ]);
    }

    public function rows(?PlanningPeriod $period, ?string $search = null, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
    {
        return $this->calculateRows($this->materialsForPeriod($period, $search, $source), $period, $through, $source);
    }

    public function materialsForPeriod(?PlanningPeriod $period, ?string $search, ?string $source): Collection
    {
        $active = $this->materials($search, $source);
        if (! $period) {
            return $active;
        }
        $closed = MaterialMonthClosing::closed()->whereDate('month', $period->month->format('Y-m-d'))
            ->when($source, fn ($query) => $query->where('source', $source))->with('lines')->get();
        $historical = $closed->flatMap(fn ($closing) => $closing->lines->pluck('material_snapshot'))
            ->filter(function ($row) use ($search) {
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
            });

        return $active->reject(fn ($row) => $closed->contains('source', $row['source']))
            ->concat($historical)->sort(fn ($a, $b) => strcmp($a['part_no_erp'], $b['part_no_erp'])
                ?: strcmp($a['source'], $b['source']) ?: strcmp($a['unit'] ?? '', $b['unit'] ?? ''))->values();
    }

    public function calculateRows(Collection $materials, ?PlanningPeriod $period, ?PlanningPeriod $through = null, ?string $source = 'IMPORT'): Collection
    {
        return $this->calculateRowsWithPlans($materials, $period, $through, $source);
    }

    private function calculateRowsWithPlans(Collection $materials, ?PlanningPeriod $period, ?PlanningPeriod $through,
        ?string $source, bool $refreshPlans = false, ?string $forceFrom = null): Collection
    {
        if ($materials->isEmpty()) {
            return collect();
        }
        $selected = $period?->month->format('Y-m-d');
        $end = $period ? max($selected, $through?->month->format('Y-m-d') ?? $selected) : null;
        $inputs = $period && $materials->isNotEmpty()
            ? ImportCalculationInput::whereIn('material_key', $materials->pluck('material_key'))
                ->where('month', '<=', $end)->orderBy('month')->get() : collect();
        $closedLines = $period ? MaterialMonthClosingLine::whereIn('material_key', $materials->pluck('material_key'))
            ->whereHas('closing', fn ($query) => $query->closed()->where('month', '<=', $end))
            ->with('closing')->get() : collect();
        $closings = $closedLines->groupBy('material_key')->map(fn ($lines) => $lines
            ->keyBy(fn ($line) => $line->closing->month->format('Y-m-d')));
        $firstClosing = $closedLines->map(fn ($line) => $line->closing->month->format('Y-m-d'))->min();
        $start = $period ? min($selected, $inputs->map(fn ($input) => $input->month->format('Y-m-d'))->min() ?? $selected,
            $firstClosing ?? $selected) : null;
        $forecast = [];
        $counts = [];
        if ($period && $materials->isNotEmpty()) {
            $planning = PlanningState::current();
            $periods = PlanningPeriod::whereBetween('month', [$start, CarbonImmutable::parse($end)->addMonth()->format('Y-m-d')])
                ->orderBy('month')->get()->keyBy('id');
            $codes = $materials->pluck('part_no_erp')->uniqueStrict()->values()->all();
            foreach ($this->accumulation->rows($planning, $periods->keys()->all(), $source, materialCodes: $codes) as $demand) {
                $key = $this->key($demand['part_no_erp'], $demand['unit'], $demand['source']);
                $counts[$key] = $demand['fg_counts'][$period->id] ?? 0;
                foreach ($demand['months'] as $id => $value) {
                    $forecast[$key][$periods[$id]->month->format('Y-m-d')] = $value;
                }
            }

        }
        $actualStocks = $period ? $this->actualStocks($materials, $selected, $end) : [];
        $byMaterial = $inputs->groupBy('material_key');

        return $materials->map(function ($row) use ($period, $start, $selected, $end, $byMaterial, $forecast, $counts, $actualStocks, $closings, $refreshPlans, $forceFrom) {
            $row += ['opening_stock' => null, 'opening_auto' => false, 'opening_editable' => true, 'initial_month' => null, 'target_level' => null, 'target_month' => null,
                'input' => null, 'forecast' => null, 'next_forecast' => null, 'plan' => null, 'stock_end' => null,
                'stock_level' => null, 'actual_stock' => null, 'actual_stock_level' => null, 'actual_as_of' => null,
                'error' => null, 'closed_id' => null, 'opening_from_actual' => false, 'months' => [], 'fg_count' => $counts[$row['material_key']] ?? 0];
            if (! $period) {
                return $row;
            }
            $settings = $byMaterial->get($row['material_key'], collect())->keyBy(fn ($input) => $input->month->format('Y-m-d'));
            $initialMonth = $settings->first(fn ($setting) => $setting->opening_stock !== null)?->month->format('Y-m-d');
            $previousEnd = null;

            for ($month = CarbonImmutable::parse($start); $month->format('Y-m-d') <= $end; $month = $month->addMonth()) {
                $date = $month->format('Y-m-d');
                $input = $settings->get($date);
                // Each target applies only to its own calendar month.
                $target = $input?->target_level;
                $targetMonth = $target !== null ? $date : null;
                $automatic = $previousEnd !== null;
                $openingEditable = ! $automatic && ($initialMonth === null || $date <= $initialMonth);
                $opening = $automatic ? $previousEnd : ($openingEditable ? $input?->opening_stock : null);
                $current = $forecast[$row['material_key']][$date] ?? null;
                $next = $forecast[$row['material_key']][$month->addMonth()->format('Y-m-d')] ?? null;
                $recalculate = $refreshPlans && ($input?->plan_quantity === null || $input?->plan_target_level !== $target
                    || ($forceFrom !== null && $date >= $forceFrom));
                $calculation = $recalculate
                    ? $this->formula->calculate($opening, $current, $next, $target, $row['snp'])
                    : $this->formula->project($opening, $current, $next, $target !== null ? $input?->plan_quantity : null);
                if (! $recalculate && $calculation['plan'] === null) {
                    $calculation['error'] = $this->formula->calculate($opening, $current, $next, $target, $row['snp'])['error']
                        ?? $calculation['error'];
                }
                $actual = $actualStocks[$row['material_key']][$date] ?? null;
                $calculation['actual_stock'] = $actual['stock'] ?? null;
                $calculation['actual_as_of'] = $actual['as_of'] ?? null;
                $calculation['actual_stock_level'] = $calculation['actual_stock'] !== null && $next !== null && bccomp($next, '0', 6) > 0
                    ? bcdiv($calculation['actual_stock'], $next, 6) : null;
                $previousClosing = $closings->get($row['material_key'], collect())->get($month->subMonth()->format('Y-m-d'));
                $result = array_replace($calculation, ['opening_stock' => $opening, 'opening_auto' => $automatic,
                    'opening_editable' => $openingEditable, 'initial_month' => $initialMonth, 'input' => $input, 'target_level' => $target, 'target_month' => $targetMonth,
                    'forecast' => $current, 'next_forecast' => $next,
                    'closed_id' => null, 'opening_from_actual' => $previousClosing !== null]);
                $closedLine = $closings->get($row['material_key'], collect())->get($date);
                if ($closedLine) {
                    $result = array_replace($result, $closedLine->calculation_snapshot, [
                        'input' => null, 'opening_editable' => false, 'closed_id' => $closedLine->material_month_closing_id,
                    ]);
                }
                // Preserve the old estimate for display; carry only the verified actual into the next month.
                $previousEnd = $closedLine ? $closedLine->actual_stock : $result['stock_end'];
                if ($date >= $selected) {
                    $row['months'][$date] = $result;
                }
                if ($date === $selected) {
                    $row = array_replace($row, $result);
                }
            }

            return $row;
        });
    }

    // Call inside the existing planning lock/transaction after inputs change.
    // Reads never save a plan, and USE changes never replace an existing plan.
    /**
     * Compare visible PO quantities with their latest persisted plan audit.
     */
    public function poChanges(iterable $rows): array
    {
        $inputs = [];
        foreach ($rows as $row) {
            foreach ($row['months'] as $values) {
                if (! $values['closed_id'] && $values['input']?->id) {
                    $inputs[$values['input']->id] = $values['plan'];
                }
            }
        }
        if (! $inputs) {
            return [];
        }
        $latest = AuditLog::where('action', 'calculation.import.plan')
            ->where('entity_type', ImportCalculationInput::class)
            ->whereIn('entity_id', array_keys($inputs))
            ->selectRaw('MAX(id)')->groupBy('entity_id');
        $changes = [];
        foreach (AuditLog::whereIn('id', $latest)->get() as $audit) {
            $previous = $audit->before['plan_quantity'] ?? null;
            $current = $inputs[$audit->entity_id];
            $saved = $audit->audit_after['plan_quantity'] ?? null;
            if ($previous === null || $current === null || $saved === null ||
                bccomp((string) $saved, (string) $current, 6) !== 0 ||
                bccomp((string) $previous, (string) $current, 6) === 0) {
                continue;
            }
            $changes[$audit->entity_id] = BomConversionService::forecastChange((string) $current, (string) $previous);
        }

        return $changes;
    }

    public function refreshPlans(?Collection $materials = null, ?string $forceFrom = null, bool $bulkImport = false): void
    {
        $materials ??= $this->materials(null, null);
        $keys = $materials->pluck('material_key');
        $firstMonth = ImportCalculationInput::whereIn('material_key', $keys)->min('month');
        if ($materials->isEmpty() || $firstMonth === null) {
            return;
        }
        $periods = PlanningPeriod::where('month', '>=', $firstMonth)->orderBy('month')->get();
        if ($periods->isEmpty()) {
            return;
        }
        $rows = $this->calculateRowsWithPlans($materials, $periods->first(), $periods->last(), null, true, $forceFrom);
        $guard = app(MaterialMonthClosingGuard::class);
        $writer = $bulkImport ? new ImportBulkWriter : null;
        $savedInputs = $bulkImport ? ImportCalculationInput::whereIn('material_key', $keys)
            ->whereBetween('month', [$periods->first()->month->format('Y-m-d'), $periods->last()->month->format('Y-m-d')])->get()
            ->keyBy(fn ($input) => $input->month->format('Y-m-d').'|'.$input->material_key) : null;
        foreach ($rows as $row) {
            foreach ($row['months'] as $month => $calculation) {
                if ($calculation['closed_id'] || $guard->isMaterialLocked($month, $row['material_key'], $row['source'])) {
                    continue;
                }
                $input = $bulkImport
                    ? ($savedInputs->get($month.'|'.$row['material_key']) ?? new ImportCalculationInput(['month' => $month, 'material_key' => $row['material_key']]))
                    : ImportCalculationInput::firstOrNew(['month' => $month, 'material_key' => $row['material_key']]);
                if (! $input->exists && $calculation['plan'] === null) {
                    continue;
                }
                if ($input->plan_quantity === $calculation['plan'] && $input->plan_target_level === $calculation['target_level']) {
                    continue;
                }
                $before = $input->exists ? $input->toArray() : null;
                $input->fill(['part_no_erp' => $row['part_no_erp'], 'unit' => $row['unit'],
                    'plan_quantity' => $calculation['plan'], 'plan_target_level' => $calculation['target_level'],
                    'revision' => $input->revision + 1]);
                if ($writer) {
                    $writer->save($input, 'calculation.import.plan', $before);
                } else {
                    $input->save();
                    $this->audit->record('calculation.import.plan', $input, $before, $input->fresh()->toArray());
                }
            }
        }
        $writer?->flush();
    }

    private function actualStocks(Collection $materials, string $from, string $through): array
    {
        $today = CarbonImmutable::today(config('app.timezone'));
        $lastMonth = min($through, $today->startOfMonth()->format('Y-m-d'));
        if ($materials->isEmpty() || $from > $lastMonth) {
            return [];
        }
        $lines = A3ReportLine::whereIn('material_key', $materials->pluck('material_key'))
            ->whereHas('report', fn ($query) => $query->whereBetween('month', [$from, $lastMonth]))
            ->with([
                'report',
                'warehouseStocks', 'transfers',
                'dailyValues' => fn ($query) => $query->whereIn('type', ['actual_receipt', 'actual_out'])
                    ->whereDate('date', '<=', $today->format('Y-m-d')),
            ])->get();
        $balances = [];
        foreach ($lines as $line) {
            $asOf = min($today->format('Y-m-d'), $line->report->month->copy()->endOfMonth()->format('Y-m-d'));
            $stock = app(A3ImportStockService::class)->total($line, $asOf);
            if ($stock !== null) {
                $balances[$line->material_key][$line->report->month->format('Y-m-d')] = [
                    'stock' => $stock, 'as_of' => $asOf,
                ];
            }
        }

        return $balances;
    }

    public function save(array $data): string
    {
        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($data) {
            $planning = PlanningState::lockForUpdate()->findOrFail(1);
            if ($planning->revision !== (int) $data['planning_revision'] || ! hash_equals($this->revision(), $data['revision'])) {
                throw ValidationException::withMessages(['revision' => 'Data berubah sejak halaman dibuka. Muat ulang sebelum menyimpan.']);
            }
            $period = PlanningPeriod::findOrFail($data['period']);
            $source = array_key_exists('source', $data) ? $data['source'] : 'IMPORT';
            $row = $this->rows($period, null, null, $source)->firstWhere('material_key', $data['material_key']);
            if (! $row) {
                throw ValidationException::withMessages(['material_key' => 'Material tidak tersedia pada BOM aktif untuk SOURCE yang dipilih.']);
            }
            if (! $row['opening_editable'] && array_key_exists('opening_stock', $data)) {
                throw ValidationException::withMessages(['opening_stock' => $row['opening_auto']
                    ? 'Stok awal berasal dari stock end bulan sebelumnya. Ubah bulan sumbernya.'
                    : 'Stok awal hanya dapat diisi pada bulan pertama. Lengkapi forecast dan target untuk meneruskan stok antarbulan.']);
            }
            $input = ImportCalculationInput::firstOrNew(['month' => $period->month->format('Y-m-d'),
                'material_key' => $data['material_key']]);
            $before = $input->exists ? $input->toArray() : null;
            app(MaterialMonthClosingGuard::class)->assertMaterialWritable($period->month->format('Y-m-d'), $row['material_key'], $row['source']);
            $values = ['part_no_erp' => $row['part_no_erp'], 'unit' => $row['unit'],
                'target_level' => $this->decimal($data['target_level']), 'revision' => $input->revision + 1];
            if ($row['opening_editable'] && array_key_exists('opening_stock', $data)) {
                $values['opening_stock'] = $this->decimal($data['opening_stock']);
            }
            $input->fill($values)->save();
            $materials = $this->materials(null, $row['source'])->where('material_key', $row['material_key'])->values();
            $this->refreshPlans($materials);
            $this->audit->record('calculation.import.input', $input, $before, $input->fresh()->toArray());

            return $row['part_no_erp'];
        }, 3));
    }

    private function decimal(mixed $value): ?string
    {
        return $value === null ? null : bcadd(str_replace(',', '.', (string) $value), '0', 6);
    }
}
