<?php

namespace App\Services;

use App\Models\A3DailyValue;
use App\Models\A3Holiday;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class A3ReportService
{
    private const SCALE = 6;

    public function __construct(
        private ImportCalculationService $calculations,
        private AuditLogService $audit,
    ) {}

    public function report(PlanningPeriod $period, ?string $source = 'IMPORT'): array
    {
        $sourceRows = $this->calculations->rows($period, null, null, $source);
        $month = CarbonImmutable::parse($period->month)->startOfMonth();
        $monthDate = $month->format('Y-m-d');
        [$report, $previousKeys, $reportChanged, $created, $notificationChanges] = DB::transaction(function () use ($sourceRows, $monthDate) {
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
                ->select('a3_report_lines.*')->with(['report', 'dailyValues'])->get()->keyBy('material_key');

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
                        $line->minimum_stock = $previousLine->minimum_stock;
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

            return [$report->fresh(), array_fill_keys($previousLines->keys()->all(), true), $changed, $before === null, $notificationChanges];
        }, 3);
        if ($reportChanged) {
            app(WorkspaceNotificationService::class)->a3Changed(
                $report,
                $created ? 'laporan bulan dibuat' : 'data laporan disegarkan dari BOM/forecast',
                $notificationChanges,
            );
        }

        $calendar = $this->calendarDates($month);
        $lines = $report->lines()->with('dailyValues')
            ->whereIn('material_key', $sourceRows->pluck('material_key'))->get()->keyBy('material_key');
        $holidays = A3Holiday::whereBetween('date', [$month->format('Y-m-d'), $month->endOfMonth()->format('Y-m-d')])
            ->orderBy('date')->get();
        $rows = $sourceRows->map(function (array $source) use ($lines, $calendar, $previousKeys) {
            $line = $lines->get($source['material_key']);

            return $this->composeLine($source, $line, $calendar['dates'], $calendar['working_dates'], ! isset($previousKeys[$source['material_key']]));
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
        ];
    }

    public function reportsForRange(Collection $periods, string $dateFrom, string $dateTo, ?string $source = 'IMPORT'): Collection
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
        return DB::transaction(function () use ($selected, $dateFrom, $dateTo, $source) {
            return collect($selected)->map(function ($period) use ($dateFrom, $dateTo, $source) {
                $data = $this->report($period, $source);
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
                'name' => $holiday?->name ?? ($date->isWeekend() ? 'Akhir pekan' : null),
            ];
        }

        return ['dates' => $dates, 'working_dates' => $workingDates, 'days' => $days];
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

        $perDay = bcdiv($forecast, (string) count($dates), self::SCALE);
        $allocated = '0';
        $result = [];
        foreach ($dates as $index => $date) {
            $quantity = $index === count($dates) - 1
                ? bcsub($forecast, $allocated, self::SCALE)
                : $perDay;
            $result[$date->format('Y-m-d')] = $quantity;
            $allocated = bcadd($allocated, $quantity, self::SCALE);
        }

        return $result;
    }

    private function composeLine(array $source, A3ReportLine $line, array $dates, array $workingDates, bool $canSetBeginning): array
    {
        $stored = $line->dailyValues->keyBy(fn ($value) => $value->date->format('Y-m-d').'|'.$value->type);
        $plan = $this->planAllocation($source['forecast'], $workingDates);
        $beginning = $line->beginning_stock;
        $scheduleCumulative = '0';
        $receiptCumulative = '0';
        $outCumulative = '0';
        $planCumulative = '0';
        $daily = [];
        foreach ($dates as $date) {
            $key = $date->format('Y-m-d');
            $scheduleEntry = $stored->get($key.'|schedule_receipt');
            $receiptEntry = $stored->get($key.'|actual_receipt');
            $outEntry = $stored->get($key.'|actual_out');
            $schedule = $scheduleEntry?->quantity ?? '0.000000';
            $receipt = $receiptEntry?->quantity ?? '0.000000';
            $out = $outEntry?->quantity ?? '0.000000';
            $planUse = array_key_exists($key, $plan)
                ? $plan[$key]
                : ($source['forecast'] === null ? null : '0.000000');
            $scheduleCumulative = bcadd($scheduleCumulative, $schedule, self::SCALE);
            $receiptCumulative = bcadd($receiptCumulative, $receipt, self::SCALE);
            $outCumulative = bcadd($outCumulative, $out, self::SCALE);
            if ($planUse !== null) {
                $planCumulative = bcadd($planCumulative, $planUse, self::SCALE);
            }
            $daily[$key] = [
                'schedule_receipt' => $schedule,
                'actual_receipt' => $receipt,
                'actual_out' => $out,
                'outstanding_receipt' => bcsub($scheduleCumulative, $receiptCumulative, self::SCALE),
                'plan_use' => $planUse,
                'simulated_stock' => $beginning === null || $source['forecast'] === null
                    ? null
                    : bcsub(bcadd($beginning, $scheduleCumulative, self::SCALE), $planCumulative, self::SCALE),
                'actual_stock' => $beginning === null
                    ? null
                    : bcsub(bcadd($beginning, $receiptCumulative, self::SCALE), $outCumulative, self::SCALE),
                'entries' => [
                    'schedule_receipt' => $scheduleEntry,
                    'actual_receipt' => $receiptEntry,
                    'actual_out' => $outEntry,
                ],
            ];
        }
        $lastDay = $daily ? end($daily) : null;
        $status = $this->stockStatus($lastDay['actual_stock'] ?? null, $line->minimum_stock, $line->snp);

        return [
            'line' => $line,
            'source' => $source,
            'daily' => $daily,
            'totals' => [
                'schedule_receipt' => $scheduleCumulative,
                'actual_receipt' => $receiptCumulative,
                'outstanding_receipt' => $lastDay['outstanding_receipt'] ?? '0.000000',
                'plan_use' => $source['forecast'] ?? null,
                'actual_out' => $outCumulative,
                'simulated_stock' => $lastDay['simulated_stock'] ?? $beginning,
                'actual_stock' => $lastDay['actual_stock'] ?? $beginning,
            ],
            'status' => $status,
            'can_set_beginning' => $canSetBeginning,
        ];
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
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($report, $data) {
            $report = $this->lockReport($report, $data);
            $line = $this->assertActiveLine($report, (int) $data['line_id'], $data['source'] ?? null);
            $before = $line->toArray();
            foreach (['minimum_stock', 'maximum_stock'] as $field) {
                $line->{$field} = $this->decimal($data[$field] ?? null);
            }
            $line->address = $data['address'] ?? null;
            if (array_key_exists('beginning_stock', $data)) {
                if ($this->previousStock($report->month->format('Y-m-d'), $line->material_key)['found']) {
                    throw ValidationException::withMessages([
                        'beginning_stock' => 'Beginning stock berasal dari actual stock bulan sebelumnya dan tidak dapat diubah.',
                    ]);
                }
                $line->beginning_stock = $this->decimal($data['beginning_stock']);
                $this->assertNonNegativeActualStock($line, 'beginning_stock');
            }
            if ($line->minimum_stock !== null && $line->maximum_stock !== null &&
                bccomp($line->minimum_stock, $line->maximum_stock, self::SCALE) > 0) {
                throw ValidationException::withMessages([
                    'maximum_stock' => 'MAX harus lebih besar atau sama dengan MIN.',
                ]);
            }
            $changed = $line->isDirty();
            $changedFields = array_keys($line->getDirty());
            $line->save();
            $report->increment('revision');
            $this->audit->record('a3.material.settings', $line, $before, $line->fresh()->toArray());
            if ($changed) {
                $labels = [
                    'beginning_stock' => 'stok awal',
                    'minimum_stock' => 'MIN',
                    'maximum_stock' => 'MAX',
                    'address' => 'alamat material',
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
                $this->refreshFutureBeginnings($line, 'beginning_stock');
            }
            app(WorkspaceNotificationService::class)->syncLowStock([$line->material_key]);
        }, 3));
    }

    public function saveDailyValue(A3Report $report, array $data): void
    {
        app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($report, $data) {
            $report = $this->lockReport($report, $data);
            $line = $this->assertActiveLine($report, (int) $data['line_id'], $data['source'] ?? null);
            $date = CarbonImmutable::parse($data['date']);
            if ($date->format('Y-m') !== $report->month->format('Y-m') || ! $this->isWorkingDate($date)) {
                throw ValidationException::withMessages([
                    'date' => 'Pilih hari kerja dalam bulan laporan.',
                ]);
            }
            $quantity = $this->decimal($data['quantity']) ?? '0.000000';
            $value = A3DailyValue::where('a3_report_line_id', $line->id)
                ->whereDate('date', $date->format('Y-m-d'))->where('type', $data['type'])
                ->lockForUpdate()->first();
            $before = $value?->toArray();
            $value ??= new A3DailyValue([
                'a3_report_line_id' => $line->id,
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
                $this->assertNonNegativeActualStock($line);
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
                    'before' => $before['quantity'] ?? '0.000000',
                    'after' => $value->quantity,
                ])]);
            }
            if (in_array($data['type'], ['actual_receipt', 'actual_out'], true)) {
                $this->refreshFutureBeginnings($line);
            }
            app(WorkspaceNotificationService::class)->syncLowStock([$line->material_key]);
        }, 3));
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
            app(WorkspaceNotificationService::class)->a3Changed(
                $futureLine->report,
                'stok awal diperbarui otomatis dari bulan sebelumnya',
                [WorkspaceNotification::a3Change([
                    'part_no_erp' => $futureLine->part_no_erp,
                    'unit' => $futureLine->unit,
                    'date' => $futureLine->report->month->format('Y-m-d'),
                    'field' => 'Stok awal (rollover)',
                    'before' => $before['beginning_stock'] ?? null,
                    'after' => $futureLine->beginning_stock,
                ])],
            );
        }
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
        return $value === null || $value === '' ? null : bcadd(str_replace(',', '.', (string) $value), '0', self::SCALE);
    }
}
