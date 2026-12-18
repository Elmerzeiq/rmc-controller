<?php

namespace App\Services;

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\A3WarehouseStock;
use App\Models\A3WarehouseTransfer;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class A3ReportService
{
    private const SCALE = 6;

    private array $planWorkingDatesCache = [];

    public function __construct(
        private ImportCalculationService $calculations,
        private AuditLogService $audit,
    ) {}

    public function report(PlanningPeriod $period, ?string $source = 'IMPORT', ?int $warehouseId = null): array
    {
        $sourceRows = $this->calculations->rows($period, null, null, $source)->map(function (array $row) {
            $row['forecast'] = $row['forecast'] === null ? null
                : bcadd(ImportCalculationFormula::roundToInteger($row['forecast']), '0', self::SCALE);

            return $row;
        });
        $month = CarbonImmutable::parse($period->month)->startOfMonth();
        $monthDate = $month->format('Y-m-d');
        [$report, $previousKeys, $reportChanged, $created, $notificationChanges, $previousLines] =
            DB::transaction(function () use ($sourceRows, $monthDate) {
                $report = A3Report::whereDate('month', $monthDate)->lockForUpdate()->first();
                $before = $report?->toArray();
                $changed = false;
                if (! $report) {
                    $report = A3Report::create([
                        'month' => $monthDate,
                        'revision' => 0,
                        'created_by' => auth()->id(),
                    ]);
                    $changed = true;
                }

                $existingLines = $report->lines()->get()->keyBy('material_key');
                $notificationChanges = [];
                $latestMonths = DB::table('a3_report_lines as history')
                    ->join('a3_reports as history_report', 'history_report.id', '=', 'history.a3_report_id')
                    ->whereIn('history.material_key', $sourceRows->pluck('material_key'))
                    ->where('history_report.month', '<', $monthDate)
                    ->selectRaw('history.material_key, MAX(history_report.month) as latest_month')
                    ->groupBy('history.material_key');
                $previousLines = A3ReportLine::query()
                    ->join('a3_reports as history_report', 'history_report.id', '=', 'a3_report_lines.a3_report_id')
                    ->joinSub($latestMonths, 'latest', function ($join) {
                        $join->on('latest.material_key', '=', 'a3_report_lines.material_key')
                            ->on('latest.latest_month', '=', 'history_report.month');
                    })
                    ->select('a3_report_lines.*')->with(['report', 'dailyValues', 'warehouseStocks.warehouse'])
                    ->get()->keyBy('material_key');

                foreach ($sourceRows as $source) {
                    $line = $existingLines->get($source['material_key']);
                    $previousLine = $previousLines->get($source['material_key']);
                    if ($line && app(MaterialMonthClosingGuard::class)->isMaterialLocked($monthDate, $source['material_key'])) {
                        continue;
                    }
                    $isNew = ! $line;
                    $line ??= new A3ReportLine(['material_key' => $source['material_key']]);
                    $beforeLine = $line->getAttributes();
                    $line->a3_report_id = $report->id;
                    $line->fill($this->sourceAttributes($source));
                    if ($isNew) {

                        if ($previousLine) {
                            $line->address = $previousLine->address;
                            // MIN is entered manually for each month; never inherit it.
                            $line->maximum_stock = $previousLine->maximum_stock;
                        }
                        $line->beginning_stock = $previousLine ? $this->stockAtEnd($previousLine) : null;
                    } elseif ($previousLine) {
                        $line->beginning_stock = $this->stockAtEnd($previousLine);
                    }
                    if ($isNew || $line->isDirty()) {
                        $dirtyFields = array_keys($line->getDirty());
                        foreach ([
                            'forecast_usage' => 'Forecast USE',
                            'beginning_stock' => 'Stok awal',
                            'plan_production' => 'Jumlah FG',
                            'snp' => 'SNP',
                        ] as $field => $label) {
                            if (in_array($field, $dirtyFields, true)) {
                                $notificationChanges[] = WorkspaceNotification::a3Change([
                                    'part_no_erp' => $line->part_no_erp,
                                    'source' => $source['source'],
                                    'unit' => $line->unit,
                                    'date' => $monthDate,
                                    'field' => $label,
                                    'before' => $beforeLine[$field] ?? null,
                                    'after' => $line->{$field},
                                ]);
                            }
                        }
                        $line->save();
                        $changed = true;
                    }
                    if ($this->syncWarehouseStocks($line, $previousLine)) {
                        $changed = true;
                    }
                }

                if ($changed) {
                    if ($before !== null) {
                        $report->revision++;
                        $report->save();
                        $this->audit->record('a3.report.refresh', $report, $before, $report->fresh()->toArray());
                    } else {
                        $this->audit->record('a3.report.create', $report, null, $report->toArray());
                    }
                }

                return [$report->fresh(), array_fill_keys($previousLines->keys()->all(), true), $changed,
                    $before === null, $notificationChanges, $previousLines];
            }, 3);
        if ($reportChanged) {
            app(WorkspaceNotificationService::class)->a3Changed(
                $report,
                $created ? 'laporan bulan dibuat' : 'data laporan disegarkan dari BOM/forecast',
                $notificationChanges,
            );
        }

        $calendar = $this->calendarDates($month);
        $lines = $report->lines()->with(['dailyValues', 'warehouseStocks.warehouse', 'transfers'])
            ->whereIn('material_key', $sourceRows->pluck('material_key'))->get()->keyBy('material_key');
        $holidays = A3Holiday::whereBetween('date', [$month->format('Y-m-d'), $month->endOfMonth()->format('Y-m-d')])
            ->orderBy('date')->get();
        $rows = $sourceRows->map(function (array $source) use ($lines, $calendar, $warehouseId, $previousLines) {
            $line = $lines->get($source['material_key']);
            $previousLine = $previousLines->get($source['material_key']);
            $hasPreviousWarehouseStock = $warehouseId !== null &&
                $previousLine?->warehouseStocks->contains('warehouse_id', $warehouseId);
            $canSetBeginning = $warehouseId !== null && ! $hasPreviousWarehouseStock;

            return $this->composeLine($source, $line, $calendar['dates'], $calendar['working_dates'], $canSetBeginning, $warehouseId);
        });

        return [
            'report' => $report,
            'rows' => $rows,
            'dates' => $calendar['dates'],
            'calendar' => $calendar['days'],
            'working_dates' => count($calendar['working_dates']),
            'holidays' => $holidays,
            'revision' => $report->revision,
            'planning_revision' => PlanningState::current()->revision,
            'warehouse_id' => $warehouseId,
        ];
    }

    public function reportsForRange(Collection $periods, string $dateFrom, string $dateTo, ?string $source = 'IMPORT', ?int $warehouseId = null): Collection
    {
        if ($dateFrom > $dateTo) {
            throw ValidationException::withMessages(['date_to' => 'Tanggal sampai harus sama atau setelah tanggal dari.']);
        }
        $byMonth = $periods->keyBy(fn ($period) => $period->month->format('Y-m-d'));
        $selected = [];
        $lastMonth = CarbonImmutable::parse($dateTo)->startOfMonth();
        for ($month = CarbonImmutable::parse($dateFrom)->startOfMonth(); $month <= $lastMonth; $month = $month->addMonth()) {
            $period = $byMonth->get($month->format('Y-m-d'));
            if (! $period) {
                throw ValidationException::withMessages([
                    'date_to' => 'Bulan forecast '.$month->translatedFormat('F Y').' belum tersedia. Pilih rentang dengan bulan forecast yang lengkap.',
                ]);
            }
            $selected[] = $period;
        }

        // Refresh months in order so each beginning follows the previous month's actual closing stock.
        return DB::transaction(function () use ($selected, $dateFrom, $dateTo, $source, $warehouseId) {
            return collect($selected)->map(function ($period) use ($dateFrom, $dateTo, $source, $warehouseId) {
                $data = $this->report($period, $source, $warehouseId);
                $data['period'] = $period;
                $data['dates'] = array_values(array_filter(
                    $data['dates'],
                    fn ($date) => $date->format('Y-m-d') >= $dateFrom && $date->format('Y-m-d') <= $dateTo,
                ));
                $data['holidays'] = $data['holidays']->filter(
                    fn ($holiday) => $holiday->date->format('Y-m-d') >= $dateFrom && $holiday->date->format('Y-m-d') <= $dateTo,
                )->values();
                $data['displayed_working_days'] = count(array_filter(
                    $data['dates'], fn ($date) => $data['calendar'][$date->format('Y-m-d')]['is_working'],
                ));

                return $data;
            });
        });
    }

    private function sourceAttributes(array $source): array
    {
        $names = $source['metadata']['part_name'] ?? [];

        return [
            'part_no_erp' => $source['part_no_erp'],
            'part_name' => $names ? implode(' / ', $names) : null,
            'unit' => $source['unit'],
            'snp' => $source['snp'],
            'plan_production' => $source['fg_count'],
            'forecast_usage' => $source['forecast'],
        ];
    }

    private function syncWarehouseStocks(A3ReportLine $line, ?A3ReportLine $previousLine): bool
    {
        $warehouses = Warehouse::where('is_active', true)->orderBy('id')->get();
        $stocks = $line->warehouseStocks()->get()->keyBy('warehouse_id');
        $previousStocks = $previousLine?->warehouseStocks?->keyBy('warehouse_id') ?? collect();
        $changed = false;
        foreach ($warehouses as $warehouse) {
            $stock = $stocks->get($warehouse->id);
            $previousStock = $previousStocks->get($warehouse->id);
            $beginning = $previousStock
                ? $previousStock->actualStockAt($previousLine->report->month->copy()->endOfMonth()->format('Y-m-d'))
                : ($previousLine === null && $warehouse->code === 'UTAMA' ? $line->beginning_stock : null);
            if (! $stock) {
                $stock = $line->warehouseStocks()->create([
                    'warehouse_id' => $warehouse->id,
                    'beginning_stock' => $beginning,
                ]);
                $stocks->put($warehouse->id, $stock);
                $changed = true;
            } elseif ($previousStock && $stock->beginning_stock !== $beginning) {
                $stock->update(['beginning_stock' => $beginning]);
                $changed = true;
            }
        }
        $line->setRelation('warehouseStocks', $stocks->values());
        $beginnings = $stocks->pluck('beginning_stock');
        $total = $beginnings->contains(null) ? null : $beginnings->reduce(
            fn (string $sum, string $value) => bcadd($sum, $value, self::SCALE),
            '0.000000',
        );
        if ($line->beginning_stock !== $total) {
            $line->beginning_stock = $total;
            $line->save();
            $changed = true;
        }

        return $changed;
    }

    private function previousStock(string $monthDate, string $materialKey): array
    {
        $month = CarbonImmutable::parse($monthDate)->startOfMonth();
        $previousMonth = $month->subMonthNoOverflow();
        $previousDate = $previousMonth->format('Y-m-d');
        $olderLine = $this->latestLineAtOrBefore($previousDate, $materialKey);
        if (! $olderLine) {
            return ['found' => false, 'quantity' => null];
        }

        $quantity = $this->stockAtEnd($olderLine);
        for (
            $gapMonth = CarbonImmutable::parse($olderLine->report->month)->startOfMonth()->addMonthNoOverflow();
            $gapMonth <= $previousMonth;
            $gapMonth = $gapMonth->addMonthNoOverflow()
        ) {
            $gapDate = $gapMonth->format('Y-m-d');
            $gapLine = A3ReportLine::query()->where('material_key', $materialKey)
                ->whereHas('report', fn ($query) => $query->whereDate('month', $gapDate))
                ->with('report')->first();
            if ($gapLine) {
                $quantity = $this->stockAtEnd($gapLine);
            }
        }

        return ['found' => true, 'quantity' => $quantity];
    }

    private function latestLineAtOrBefore(string $date, string $materialKey): ?A3ReportLine
    {
        return A3ReportLine::query()->where('material_key', $materialKey)
            ->whereHas('report', fn ($query) => $query->whereDate('month', '<=', $date))
            ->with('report')->get()->sortByDesc(fn ($line) => $line->report->month->format('Y-m-d'))->first();
    }

    private function stockAtEnd(A3ReportLine $line): ?string
    {
        return $line->actualStockAt($line->report->month->copy()->endOfMonth()->format('Y-m-d'));
    }

    private function actualAmounts(A3ReportLine $line, string $from, string $to): array
    {
        $amounts = [];
        foreach ($line->dailyValues()->whereBetween('date', [$from, $to])
            ->whereIn('type', ['actual_receipt', 'actual_out'])->get() as $value) {
            $date = $value->date->format('Y-m-d');
            $amounts[$date][$value->type] = bcadd(
                $amounts[$date][$value->type] ?? '0',
                $value->quantity,
                self::SCALE,
            );
        }
        ksort($amounts);

        return $amounts;
    }

    private function calendarDates(CarbonImmutable $month): array
    {
        $start = $month->startOfMonth();
        $end = $month->endOfMonth();
        $holidays = A3Holiday::whereBetween('date', [$start->format('Y-m-d'), $end->format('Y-m-d')])
            ->get(['date', 'name'])->keyBy(fn ($holiday) => $holiday->date->format('Y-m-d'));
        $dates = [];
        $workingDates = [];
        $days = [];
        for ($date = $start; $date <= $end; $date = $date->addDay()) {
            $key = $date->format('Y-m-d');
            $holiday = $holidays->get($key);
            $isWorking = ! $date->isWeekend() && ! $holiday;
            $dates[] = $date;
            if ($isWorking) {
                $workingDates[] = $date;
            }
            $days[$key] = [
                'is_working' => $isWorking,
                'is_holiday' => $holiday !== null,
                'name' => $holiday?->name ?? ($date->isWeekend() ? 'Akhir pekan' : null),
            ];
        }

        return ['dates' => $dates, 'working_dates' => $workingDates, 'days' => $days];
    }

    public function planUseForDate(?string $forecast, string $date): ?string
    {
        if ($forecast === null) {
            return null;
        }

        $month = CarbonImmutable::parse($date)->startOfMonth();
        $monthKey = $month->format('Y-m-d');
        if (! array_key_exists($monthKey, $this->planWorkingDatesCache)) {
            $this->planWorkingDatesCache[$monthKey] = $this->calendarDates($month)['working_dates'];
        }

        $allocation = $this->planAllocation($forecast, $this->planWorkingDatesCache[$monthKey]);

        return $allocation[$date] ?? null;
    }

    private function planAllocation(?string $forecast, array $dates): array
    {
        if ($forecast === null) {
            return array_fill_keys(array_map(fn ($date) => $date->format('Y-m-d'), $dates), null);
        }
        if ($dates === []) {
            if (bccomp($forecast, '0', self::SCALE) !== 0) {
                throw ValidationException::withMessages([
                    'calendar' => 'Forecast tidak dapat dialokasikan karena bulan ini tidak memiliki hari kerja.',
                ]);
            }

            return [];
        }

        // Round once, then distribute whole units while preserving the monthly total.
        $forecast = ImportCalculationFormula::roundToInteger($forecast);
        $perDay = bcdiv($forecast, (string) count($dates), 0);
        $remainder = bcsub($forecast, bcmul($perDay, (string) count($dates), 0), 0);

        $result = [];
        foreach ($dates as $index => $date) {
            $quantity = bcadd($perDay, bccomp((string) $index, $remainder, 0) < 0 ? '1' : '0', self::SCALE);
            $result[$date->format('Y-m-d')] = $quantity;

        }

        return $result;
    }

    private function composeLine(array $source, A3ReportLine $line, array $dates, array $workingDates,
        bool $canSetBeginning, ?int $warehouseId): array
    {
        $values = $warehouseId === null
            ? $line->dailyValues
            : $line->dailyValues->where('warehouse_id', $warehouseId);
        $stored = $values->groupBy(fn ($value) => $value->date->format('Y-m-d').'|'.$value->type);
        $warehouseStock = $warehouseId === null ? null : $line->warehouseStocks->firstWhere('warehouse_id', $warehouseId);
        $beginning = $warehouseId === null ? $line->beginning_stock : $warehouseStock?->beginning_stock;
        $transfers = $warehouseId === null
            ? collect()
            : $line->transfers->filter(fn ($transfer) => (int) $transfer->from_warehouse_id === $warehouseId ||
                (int) $transfer->to_warehouse_id === $warehouseId);
        $plan = $this->planAllocation($source['forecast'], $workingDates);
        $cumulative = array_fill_keys(['schedule_receipt', 'actual_receipt', 'actual_out', 'transfer_in', 'transfer_out'], '0.000000');
        $planCumulative = '0.000000';
        $daily = [];
        foreach ($dates as $date) {
            $key = $date->format('Y-m-d');
            $quantities = [];
            $entries = [];
            foreach (['schedule_receipt', 'actual_receipt', 'actual_out'] as $type) {
                $group = $stored->get($key.'|'.$type, collect());
                $quantities[$type] = $group->reduce(
                    fn (string $sum, A3DailyValue $value) => bcadd($sum, $value->quantity, self::SCALE),
                    '0.000000',
                );
                $entries[$type] = $warehouseId === null ? null : $group->first();
                $cumulative[$type] = bcadd($cumulative[$type], $quantities[$type], self::SCALE);
            }
            $dayTransfers = $transfers->filter(fn ($transfer) => $transfer->date->format('Y-m-d') === $key);
            $quantities['transfer_in'] = $dayTransfers->where('to_warehouse_id', $warehouseId)
                ->reduce(fn (string $sum, $transfer) => bcadd($sum, $transfer->quantity, self::SCALE), '0.000000');
            $quantities['transfer_out'] = $dayTransfers->where('from_warehouse_id', $warehouseId)
                ->reduce(fn (string $sum, $transfer) => bcadd($sum, $transfer->quantity, self::SCALE), '0.000000');
            foreach (['transfer_in', 'transfer_out'] as $type) {
                $cumulative[$type] = bcadd($cumulative[$type], $quantities[$type], self::SCALE);
            }
            $planUse = array_key_exists($key, $plan) ? $plan[$key]
                : ($source['forecast'] === null ? null : '0.000000');
            if ($planUse !== null) {
                $planCumulative = bcadd($planCumulative, $planUse, self::SCALE);
            }
            $actualStock = $beginning === null ? null : bcsub(
                bcadd(bcadd($beginning, $cumulative['actual_receipt'], self::SCALE), $cumulative['transfer_in'], self::SCALE),
                bcadd($cumulative['actual_out'], $cumulative['transfer_out'], self::SCALE),
                self::SCALE,
            );
            $daily[$key] = [
                ...$quantities,
                'outstanding_receipt' => bcsub($cumulative['schedule_receipt'], $cumulative['actual_receipt'], self::SCALE),
                'plan_use' => $planUse,
                'simulated_stock' => $beginning === null || $source['forecast'] === null ? null
                    : bcsub(bcadd($beginning, $cumulative['schedule_receipt'], self::SCALE), $planCumulative, self::SCALE),
                'actual_stock' => $actualStock,
                'entries' => $entries,
            ];
        }
        $lastDay = $daily ? end($daily) : null;

        return [
            'line' => $line,
            'source' => $source,
            'warehouse_stock' => $warehouseStock,
            'daily' => $daily,
            'totals' => [
                'schedule_receipt' => $cumulative['schedule_receipt'],
                'actual_receipt' => $cumulative['actual_receipt'],
                'outstanding_receipt' => $lastDay['outstanding_receipt'] ?? '0.000000',
                'plan_use' => $source['forecast'] ?? null,
                'actual_out' => $cumulative['actual_out'],
                'transfer_in' => $cumulative['transfer_in'],
                'transfer_out' => $cumulative['transfer_out'],
                'simulated_stock' => $lastDay['simulated_stock'] ?? $beginning,
                'actual_stock' => $lastDay['actual_stock'] ?? $beginning,
            ],
            'status' => $this->stockStatus(
                $this->allWarehouseStockAt($line, $dates[count($dates) - 1]->format('Y-m-d')),
                $line->minimum_stock,
                $line->snp,
            ),
            'can_set_beginning' => $canSetBeginning,
        ];
    }

    private function allWarehouseStockAt(A3ReportLine $line, string $date): ?string
    {
        if ($line->beginning_stock === null) {
            return null;
        }

        $stock = $line->beginning_stock;
        foreach ($line->dailyValues as $value) {
            if ($value->date->format('Y-m-d') > $date) {
                continue;
            }
            if ($value->type === 'actual_receipt') {
                $stock = bcadd($stock, $value->quantity, self::SCALE);
            } elseif ($value->type === 'actual_out') {
                $stock = bcsub($stock, $value->quantity, self::SCALE);
            }
        }

        // Transfers are internal, so they net to zero in the all-warehouse balance.
        return $stock;
    }

    private function stockStatus(?string $stock, ?string $minimum, ?string $snp): string
    {
        if ($stock === null || $minimum === null) {
            return 'empty';
        }
        if (bccomp($stock, $minimum, self::SCALE) <= 0) {
            return 'low';
        }
        $buffer = $snp !== null && bccomp($snp, '0', self::SCALE) > 0 ? $snp : '0';

        return bccomp($stock, bcadd($minimum, $buffer, self::SCALE), self::SCALE) <= 0 ? 'near' : 'ok';
    }

    private function reportPeriod(A3Report $report): PlanningPeriod
    {
        return PlanningPeriod::whereDate('month', $report->month->format('Y-m-d'))->firstOrFail();
    }

    private function lockReport(A3Report $report, array $data): A3Report
    {
        $planning = PlanningState::lockForUpdate()->findOrFail(1);
        $locked = A3Report::lockForUpdate()->findOrFail($report->id);
        if ($planning->revision !== (int) $data['planning_revision'] ||
            $locked->revision !== (int) $data['revision']) {
            throw ValidationException::withMessages([
                'revision' => 'Data berubah sejak halaman dibuka. Muat ulang sebelum menyimpan.',
            ]);
        }

        return $locked;
    }

    private function assertActiveLine(A3Report $report, int $lineId, ?string $source = null): A3ReportLine
    {
        $line = $report->lines()->whereKey($lineId)->firstOrFail();
        $active = $this->calculations->rows($this->reportPeriod($report), null, null, $source)
            ->contains(fn ($row) => $row['material_key'] === $line->material_key);
        if (! $active) {
            throw ValidationException::withMessages([
                'line_id' => 'Material tidak lagi tersedia pada BOM aktif untuk SOURCE yang dipilih.',
            ]);
        }

        return $line;
    }

    public function saveMaterialSettings(A3Report $report, array $data): void
    {
        if (array_key_exists('address', $data)) {
            abort_unless(auth()->user()?->can('admin'), 403, 'Hanya Admin yang dapat mengubah batas overuse.');
        }
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($report, $data) {
            $report = $this->lockReport($report, $data);
            $line = $this->assertActiveLine($report, (int) $data['line_id'], $data['source'] ?? null);
            $before = $line->toArray();
            foreach (['minimum_stock', 'maximum_stock'] as $field) {
                if (array_key_exists($field, $data)) {
                    $line->{$field} = $this->decimal($data[$field]);
                }
            }
            if (array_key_exists('address', $data)) {
                $line->address = $data['address'];
            }
            if (array_key_exists('beginning_stock', $data)) {
                $data['warehouse_id'] ??= auth()->user()?->warehouseScopeId()
                    ?? Warehouse::where('code', 'UTAMA')->value('id');
                $warehouse = $this->assertWarehouseAccess((int) $data['warehouse_id']);
                $stock = $line->warehouseStocks()->where('warehouse_id', $warehouse->id)->lockForUpdate()->firstOrFail();
                if ($this->previousWarehouseStock($report->month->format('Y-m-d'), $line->material_key, $warehouse->id)['found']) {
                    throw ValidationException::withMessages([
                        'beginning_stock' => 'Beginning stock berasal dari actual stock bulan sebelumnya dan tidak dapat diubah.',
                    ]);
                }
                $beforeStock = $stock->toArray();
                $stock->beginning_stock = $this->decimal($data['beginning_stock']);
                $stock->save();
                $this->assertNonNegativeWarehouseStock($stock, 'beginning_stock');
                $this->recalculateLineBeginning($line);
                $this->audit->record('a3.warehouse.beginning_stock', $stock, $beforeStock, $stock->fresh()->toArray());
            }
            if ($line->minimum_stock !== null && $line->maximum_stock !== null &&
                bccomp($line->minimum_stock, $line->maximum_stock, self::SCALE) > 0) {
                throw ValidationException::withMessages([
                    'maximum_stock' => 'MAX harus lebih besar atau sama dengan MIN.',
                ]);
            }
            $changed = $line->isDirty() || array_key_exists('beginning_stock', $data);
            $changedFields = array_keys($line->getDirty());
            $line->save();
            $report->increment('revision');
            $this->audit->record('a3.material.settings', $line, $before, $line->fresh()->toArray());
            if ($changed) {
                $labels = [
                    'beginning_stock' => 'stok awal',
                    'minimum_stock' => 'MIN',
                    'maximum_stock' => 'MAX',
                    'address' => 'batas overuse (%)',
                ];
                $action = implode(', ', array_map(
                    fn ($field) => $labels[$field] ?? $field,
                    array_intersect(array_keys($labels), $changedFields),
                ));
                $notificationChanges = [];
                foreach (array_intersect(array_keys($labels), $changedFields) as $field) {
                    $notificationChanges[] = WorkspaceNotification::a3Change([
                        'part_no_erp' => $line->part_no_erp,
                        'source' => $data['source'] ?? null,
                        'unit' => $line->unit,
                        'date' => $report->month->format('Y-m-d'),
                        'field' => $labels[$field],
                        'before' => $before[$field] ?? null,
                        'after' => $line->{$field},
                    ]);
                }
                app(WorkspaceNotificationService::class)->a3Changed(
                    $report,
                    'pengaturan material diubah ('.$action.')',
                    $notificationChanges,
                );
            }
            if (array_key_exists('beginning_stock', $data)) {
                $this->refreshFutureWarehouseBeginnings($line, (int) $data['warehouse_id'], 'beginning_stock');
            }
            app(WorkspaceNotificationService::class)->syncLowStock([$line->material_key]);
        }, 3));
    }

    public function saveDailyValue(A3Report $report, array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($report, $data) {
            $report = $this->lockReport($report, $data);
            $line = $this->assertActiveLine($report, (int) $data['line_id'], $data['source'] ?? null);
            $warehouseId = $data['warehouse_id'] ?? auth()->user()?->warehouseScopeId()
                ?? Warehouse::where('code', 'UTAMA')->value('id');
            $warehouse = $this->assertWarehouseAccess((int) $warehouseId);
            $stock = $line->warehouseStocks()->where('warehouse_id', $warehouse->id)->firstOrFail();
            $date = CarbonImmutable::parse($data['date']);
            $isReceipt = in_array($data['type'], ['schedule_receipt', 'actual_receipt'], true);
            $isAllowedDate = $isReceipt
                ? ! A3Holiday::whereDate('date', $date->format('Y-m-d'))->exists()
                : $this->isWorkingDate($date);
            if ($date->format('Y-m') !== $report->month->format('Y-m') || ! $isAllowedDate) {
                throw ValidationException::withMessages([
                    'date' => $isReceipt
                        ? 'Pilih tanggal dalam bulan laporan yang bukan hari libur tambahan A3. Sabtu dan Minggu diperbolehkan.'
                        : 'Pilih hari kerja dalam bulan laporan.',
                ]);
            }
            $stockBefore = $stock->actualStockAt($date->format('Y-m-d'));
            $quantity = $this->decimal($data['quantity']) ?? '0.000000';
            $value = A3DailyValue::where('a3_report_line_id', $line->id)
                ->where('warehouse_id', $warehouse->id)
                ->whereDate('date', $date->format('Y-m-d'))->where('type', $data['type'])
                ->lockForUpdate()->first();
            $before = $value?->toArray();
            $value ??= new A3DailyValue([
                'a3_report_line_id' => $line->id,
                'warehouse_id' => $warehouse->id,
                'date' => $date->format('Y-m-d'),
                'type' => $data['type'],
                'created_by' => auth()->id(),
            ]);
            $value->fill([
                'quantity' => $quantity,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
            ]);
            $changed = $before === null || $value->isDirty();
            $value->save();
            if (in_array($data['type'], ['actual_receipt', 'actual_out'], true)) {
                $this->assertNonNegativeWarehouseStock($stock);
            }
            $report->increment('revision');
            $this->audit->record('a3.daily.'.$data['type'], $value, $before, $value->fresh()->toArray());
            if ($changed) {
                $action = match ($data['type']) {
                    'schedule_receipt' => 'Schedule Receipt diubah',
                    'actual_receipt' => 'Actual Receipt diubah',
                    'actual_out' => 'Actual Out diubah',
                };
                app(WorkspaceNotificationService::class)->a3Changed($report, $action, [WorkspaceNotification::a3Change([
                    'part_no_erp' => $line->part_no_erp,
                    'source' => $data['source'] ?? null,
                    'unit' => $line->unit,
                    'date' => $date->format('Y-m-d'),
                    'field' => $action,
                    'status' => $before === null ? 'added' : 'updated',
                    'before' => $before['quantity'] ?? '0.000000',
                    'after' => $value->quantity,
                    'warehouse' => $warehouse->code,
                    'stock_before' => $stockBefore,
                    'stock_after' => $stock->actualStockAt($date->format('Y-m-d')),
                ])]);
            }
            if (in_array($data['type'], ['actual_receipt', 'actual_out'], true)) {
                $this->refreshFutureWarehouseBeginnings($line, $warehouse->id);
            }
            if ($data['type'] === 'actual_out') {
                app(WorkspaceNotificationService::class)->syncOveruseAlerts(
                    $date->format('Y-m-d'), [$line->material_key],
                );
            }
            app(WorkspaceNotificationService::class)->syncLowStock([$line->material_key]);
        }, 3));
    }

    public function saveTransfer(A3Report $report, array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($report, $data) {
            $report = $this->lockReport($report, $data);
            $line = $this->assertActiveLine($report, (int) $data['line_id'], $data['source'] ?? null);
            $from = $this->assertWarehouseAccess((int) $data['from_warehouse_id']);
            $to = Warehouse::where('is_active', true)->findOrFail((int) $data['to_warehouse_id']);
            if ($from->is($to)) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang tujuan harus berbeda.']);
            }
            $date = CarbonImmutable::parse($data['date']);
            if ($date->format('Y-m') !== $report->month->format('Y-m') || ! $this->isWorkingDate($date)) {
                throw ValidationException::withMessages(['date' => 'Pilih hari kerja dalam bulan laporan.']);
            }
            $quantity = isset($data['quantity']) ? bcadd(str_replace(',', '.', (string) $data['quantity']), '0', self::SCALE) : null;
            if ($quantity === null || bccomp($quantity, '0', self::SCALE) <= 0) {
                throw ValidationException::withMessages(['quantity' => 'Jumlah transfer harus lebih dari nol.']);
            }
            $this->recordTransfer(
                $line,
                $from,
                $to,
                $date,
                $quantity,
                $data['reference'] ?? null,
                $data['notes'] ?? null,
            );
            $report->increment('revision');
            app(WorkspaceNotificationService::class)->syncLowStock([$line->material_key]);
        }, 3));
    }

    public function saveTransferBatch(A3Report $report, array $data, array $entries): void
    {
        if ($entries === []) {
            throw ValidationException::withMessages(['file' => 'File tidak memuat baris transfer.']);
        }

        app(PlanningLockService::class)->masters(fn () => WorkspaceNotificationService::batchImportChanges(fn () => DB::transaction(function () use ($report, $data, $entries) {
            $report = $this->lockReport($report, $data);
            $from = $this->assertWarehouseAccess((int) $data['from_warehouse_id']);
            $to = Warehouse::where('is_active', true)->findOrFail((int) $data['to_warehouse_id']);
            if ($from->is($to)) {
                throw ValidationException::withMessages(['to_warehouse_id' => 'Gudang tujuan harus berbeda.']);
            }
            $date = CarbonImmutable::parse($data['date']);
            if ($date->format('Y-m') !== $report->month->format('Y-m') || ! $this->isWorkingDate($date)) {
                throw ValidationException::withMessages(['date' => 'Pilih hari kerja dalam bulan laporan.']);
            }

            $changes = [];
            $materialKeys = [];
            foreach ($entries as $entry) {
                $line = $this->assertActiveLine($report, (int) $entry['line_id'], $data['source'] ?? null);
                $quantity = isset($entry['quantity']) ? bcadd(str_replace(',', '.', (string) $entry['quantity']), '0', self::SCALE) : null;
                if ($quantity === null || bccomp($quantity, '0', self::SCALE) <= 0) {
                    throw ValidationException::withMessages(['quantity' => 'Jumlah transfer harus lebih dari nol.']);
                }
                $this->recordTransfer(
                    $line,
                    $from,
                    $to,
                    $date,
                    $quantity,
                    $entry['reference'] ?? null,
                    $entry['notes'] ?? null,
                );
                $materialKeys[] = $line->material_key;
                $changes[] = WorkspaceNotification::a3Change([
                    'part_no_erp' => $line->part_no_erp,
                    'source' => $data['source'] ?? null,
                    'unit' => $line->unit,
                    'date' => $date->format('Y-m-d'),
                    'field' => 'Transfer Out ke Transfer In',
                    'before' => $entry['before_transfer_total'] ?? '0.000000',
                    'after' => bcadd($entry['before_transfer_total'] ?? '0.000000', $quantity, self::SCALE),
                ]);
            }

            $report->increment('revision');
            app(WorkspaceNotificationService::class)->syncLowStock(array_values(array_unique($materialKeys)));
        }, 3)));
    }

    private function recordTransfer(
        A3ReportLine $line,
        Warehouse $from,
        Warehouse $to,
        CarbonImmutable $date,
        string $quantity,
        ?string $reference,
        ?string $notes,
    ): A3WarehouseTransfer {
        if (bccomp($quantity, '0', self::SCALE) <= 0 ||
            bccomp($quantity, bcadd($quantity, '0', 0), self::SCALE) !== 0) {
            throw ValidationException::withMessages([
                'quantity' => 'Jumlah transfer harus berupa bilangan bulat lebih dari nol.',
            ]);
        }
        $fromStock = $line->warehouseStocks()->where('warehouse_id', $from->id)->firstOrFail();
        $line->warehouseStocks()->firstOrCreate(['warehouse_id' => $to->id], ['beginning_stock' => null]);
        $toStock = $line->warehouseStocks()->where('warehouse_id', $to->id)->firstOrFail();
        $fromBefore = $fromStock->actualStockAt($date->format('Y-m-d'));
        $toBefore = $toStock->actualStockAt($date->format('Y-m-d'));
        $transfer = A3WarehouseTransfer::create([
            'a3_report_line_id' => $line->id,
            'date' => $date->format('Y-m-d'),
            'from_warehouse_id' => $from->id,
            'to_warehouse_id' => $to->id,
            'quantity' => $quantity,
            'reference' => $reference,
            'notes' => $notes,
            'created_by' => auth()->id(),
        ]);
        $this->assertNonNegativeWarehouseStock($fromStock);
        $this->audit->record('a3.warehouse.transfer', $transfer, null, $transfer->toArray());
        $this->refreshFutureWarehouseBeginnings($line, $from->id);
        $this->refreshFutureWarehouseBeginnings($line, $to->id);

        $changes = [];
        foreach ([[$from, $fromStock, $fromBefore, 'Transfer Out'], [$to, $toStock, $toBefore, 'Transfer In']] as [$warehouse, $stock, $beforeStock, $field]) {
            $changes[] = WorkspaceNotification::a3Change([
                'part_no_erp' => $line->part_no_erp, 'unit' => $line->unit,
                'date' => $date->format('Y-m-d'), 'field' => $field, 'status' => 'added',
                'before' => '0.000000', 'after' => $quantity,
                'warehouse' => $warehouse->code,
                'stock_before' => $beforeStock, 'stock_after' => $stock->actualStockAt($date->format('Y-m-d')),
            ]);
        }
        app(WorkspaceNotificationService::class)->a3Changed($line->report, 'transfer antar-gudang', $changes);

        return $transfer;
    }

    private function assertWarehouseAccess(int $warehouseId): Warehouse
    {
        $warehouse = Warehouse::where('is_active', true)->findOrFail($warehouseId);
        $user = auth()->user();
        if ($user?->isWarehouseUser() && (int) $user->warehouseScopeId() !== $warehouseId) {
            abort(403);
        }

        return $warehouse;
    }

    private function previousWarehouseStock(string $monthDate, string $materialKey, int $warehouseId): array
    {
        $line = A3ReportLine::query()->where('material_key', $materialKey)
            ->whereHas('report', fn ($query) => $query->where('month', '<', $monthDate))
            ->with(['report', 'warehouseStocks'])
            ->get()->sortByDesc(fn ($item) => $item->report->month->format('Y-m-d'))->first();
        $stock = $line?->warehouseStocks->firstWhere('warehouse_id', $warehouseId);

        return [
            'found' => $stock !== null,
            'quantity' => $stock?->actualStockAt($line->report->month->copy()->endOfMonth()->format('Y-m-d')),
        ];
    }

    private function recalculateLineBeginning(A3ReportLine $line): void
    {
        $values = $line->warehouseStocks()->pluck('beginning_stock');
        $line->beginning_stock = $values->contains(null) ? null : $values->reduce(
            fn (string $sum, string $value) => bcadd($sum, $value, self::SCALE),
            '0.000000',
        );
        $line->save();
    }

    private function assertNonNegativeWarehouseStock(A3WarehouseStock $stock, string $field = 'quantity'): void
    {
        if ($stock->beginning_stock === null) {
            throw ValidationException::withMessages([$field => 'Isi Beginning Stock gudang terlebih dahulu.']);
        }
        $line = $stock->line()->with('report')->firstOrFail();
        $from = $line->report->month->format('Y-m-d');
        $through = $line->report->month->copy()->endOfMonth()->format('Y-m-d');
        for ($date = CarbonImmutable::parse($from); $date->format('Y-m-d') <= $through; $date = $date->addDay()) {
            if (bccomp($stock->actualStockAt($date->format('Y-m-d')), '0', self::SCALE) < 0) {
                throw ValidationException::withMessages([
                    $field => 'Perubahan membuat stok gudang negatif pada '.$date->format('Y-m-d').'.',
                ]);
            }
        }
    }

    private function refreshFutureWarehouseBeginnings(A3ReportLine $line, int $warehouseId, string $field = 'quantity'): void
    {
        $previousStock = $line->warehouseStocks()->where('warehouse_id', $warehouseId)->firstOrFail();
        $futureLines = A3ReportLine::query()->where('material_key', $line->material_key)
            ->whereHas('report', fn ($query) => $query->where('month', '>', $line->report->month->format('Y-m-d')))
            ->with('report')->get()->sortBy(fn ($item) => $item->report->month->format('Y-m-d'));
        foreach ($futureLines as $futureLine) {
            $beginning = $previousStock->actualStockAt($previousStock->line->report->month->copy()->endOfMonth()->format('Y-m-d'));
            $futureStock = $futureLine->warehouseStocks()->firstOrCreate(
                ['warehouse_id' => $warehouseId],
                ['beginning_stock' => $beginning],
            );
            if ($futureStock->beginning_stock !== $beginning) {
                $before = $futureStock->toArray();
                $futureStock->update(['beginning_stock' => $beginning]);
                $this->assertNonNegativeWarehouseStock($futureStock, $field);
                $this->recalculateLineBeginning($futureLine);
                $futureLine->report->increment('revision');
                $this->audit->record('a3.warehouse.beginning_stock.rollover', $futureStock, $before, $futureStock->fresh()->toArray());
                $this->notifyBeginningStockRollover(
                    $futureLine,
                    $before['beginning_stock'] ?? null,
                    $futureStock->beginning_stock,
                );
            }
            $previousStock = $futureStock;
        }
    }

    private function isWorkingDate(CarbonImmutable $date): bool
    {
        return ! $date->isWeekend() && ! A3Holiday::whereDate('date', $date->format('Y-m-d'))->exists();
    }

    private function assertNonNegativeActualStock(A3ReportLine $line, string $field = 'quantity'): void
    {
        $month = CarbonImmutable::parse($line->report->month);
        $days = $this->actualAmounts(
            $line,
            $month->format('Y-m-d'),
            $month->endOfMonth()->format('Y-m-d'),
        );
        $stock = $line->beginning_stock ?? '0';
        if (bccomp($stock, '0', self::SCALE) < 0) {
            throw ValidationException::withMessages([
                $field => 'Perubahan membuat actual stock negatif pada '.$month->format('Y-m-d').'.',
            ]);
        }
        foreach ($days as $date => $amounts) {
            $stock = bcadd($stock, $amounts['actual_receipt'] ?? '0', self::SCALE);
            $stock = bcsub($stock, $amounts['actual_out'] ?? '0', self::SCALE);
            if (bccomp($stock, '0', self::SCALE) < 0) {
                throw ValidationException::withMessages([
                    $field => 'Perubahan membuat actual stock negatif pada '.$date.'.',
                ]);
            }
        }
    }

    private function refreshFutureBeginnings(A3ReportLine $line, string $field = 'quantity'): void
    {
        $month = CarbonImmutable::parse($line->report->month)->format('Y-m-d');
        $futureLines = A3ReportLine::query()->where('material_key', $line->material_key)
            ->whereHas('report', fn ($query) => $query->where('month', '>', $month))
            ->with('report')->get()->sortBy(fn ($item) => $item->report->month->format('Y-m-d'));
        foreach ($futureLines as $futureLine) {
            $previous = $this->previousStock($futureLine->report->month->format('Y-m-d'), $line->material_key);
            if (! $previous['found'] || $futureLine->beginning_stock === $previous['quantity']) {
                continue;
            }
            $before = $futureLine->toArray();
            $futureLine->beginning_stock = $previous['quantity'];
            $this->assertNonNegativeActualStock($futureLine, $field);
            $futureLine->save();
            $futureLine->report->increment('revision');
            $this->audit->record(
                'a3.beginning_stock.rollover',
                $futureLine,
                $before,
                $futureLine->fresh()->toArray(),
            );
            $this->notifyBeginningStockRollover(
                $futureLine,
                $before['beginning_stock'] ?? null,
                $futureLine->beginning_stock,
            );
        }
    }

    private function notifyBeginningStockRollover(A3ReportLine $line, ?string $before, ?string $after): void
    {
        app(WorkspaceNotificationService::class)->a3Changed(
            $line->report,
            'stok awal diperbarui otomatis dari bulan sebelumnya',
            [WorkspaceNotification::a3Change([
                'part_no_erp' => $line->part_no_erp,
                'source' => $line->source,
                'unit' => $line->unit,
                'date' => $line->report->month->format('Y-m-d'),
                'field' => 'Stok awal (rollover)',
                'before' => $before,
                'after' => $after,
            ])],
        );
    }

    public function storeHoliday(A3Report $report, array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($report, $data) {
            $report = $this->lockReport($report, $data);
            $date = CarbonImmutable::parse($data['date']);
            if ($date->format('Y-m') !== $report->month->format('Y-m') || $date->isWeekend()) {
                throw ValidationException::withMessages([
                    'date' => 'Pilih tanggal hari kerja dalam bulan laporan.',
                ]);
            }
            if (A3Holiday::whereDate('date', $date->format('Y-m-d'))->exists()) {
                throw ValidationException::withMessages([
                    'date' => 'Hari libur tersebut sudah terdaftar.',
                ]);
            }
            if (A3DailyValue::whereDate('date', $date->format('Y-m-d'))->exists()) {
                throw ValidationException::withMessages([
                    'date' => 'Tanggal yang sudah memiliki transaksi harian tidak dapat dijadikan hari libur.',
                ]);
            }
            $holidays = A3Holiday::whereBetween('date', [
                $date->startOfMonth()->format('Y-m-d'),
                $date->endOfMonth()->format('Y-m-d'),
            ])->pluck('date')->map(fn ($item) => CarbonImmutable::parse($item)->format('Y-m-d'))->all();
            $holidays[] = $date->format('Y-m-d');
            $remaining = 0;
            for ($day = $date->startOfMonth(); $day <= $date->endOfMonth(); $day = $day->addDay()) {
                if (! $day->isWeekend() && ! in_array($day->format('Y-m-d'), $holidays, true)) {
                    $remaining++;
                }
            }
            if ($remaining === 0) {
                throw ValidationException::withMessages([
                    'date' => 'Kalender A3 harus menyisakan minimal satu hari kerja.',
                ]);
            }
            $holiday = A3Holiday::create([
                'date' => $date->format('Y-m-d'),
                'name' => $data['name'],
                'created_by' => auth()->id(),
            ]);
            $report->increment('revision');
            $this->audit->record('a3.calendar.holiday.create', $holiday, null, $holiday->toArray());
            app(WorkspaceNotificationService::class)->a3Changed(
                $report,
                'hari libur '.$date->format('d-m-Y').' ditambahkan',
                [WorkspaceNotification::a3Change([
                    'date' => $date->format('Y-m-d'),
                    'field' => 'Hari libur',
                    'before' => null,
                    'after' => $holiday->name,
                ])],
            );
        }, 3));
    }

    public function deleteHoliday(A3Report $report, A3Holiday $holiday, array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($report, $holiday, $data) {
            $report = $this->lockReport($report, $data);
            if ($holiday->date->format('Y-m') !== $report->month->format('Y-m')) {
                throw ValidationException::withMessages([
                    'holiday' => 'Hari libur tidak termasuk bulan laporan ini.',
                ]);
            }
            $before = $holiday->toArray();
            $holiday->delete();
            $report->increment('revision');
            $this->audit->record('a3.calendar.holiday.delete', $holiday, $before, null);
            app(WorkspaceNotificationService::class)->a3Changed(
                $report,
                'hari libur '.$holiday->date->format('d-m-Y').' dihapus',
                [WorkspaceNotification::a3Change([
                    'date' => $holiday->date->format('Y-m-d'),
                    'field' => 'Hari libur',
                    'before' => $before['name'],
                    'after' => null,
                ])],
            );
        }, 3));
    }

    private function decimal(mixed $value): ?string
    {
        return $value === null || $value === '' ? null
            : bcadd(ImportCalculationFormula::roundToInteger(str_replace(',', '.', (string) $value)), '0', self::SCALE);
    }
}
