<?php

namespace App\Services;

use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\BomMaster;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class WorkspaceNotificationService
{
    private static ?array $importChanges = null;

    public static function batchImportChanges(callable $callback): mixed
    {
        if (self::$importChanges !== null) {
            return $callback();
        }

        return DB::transaction(function () use ($callback) {
            self::$importChanges = [];
            try {
                $result = $callback();
                $notifications = self::$importChanges;
                self::$importChanges = null;
                if ($notifications) {
                    $first = $notifications[0];
                    $changes = [];
                    foreach ($notifications as $notification) {
                        foreach ($notification['changes'] as $change) {
                            $changes[] = $change;
                        }
                    }
                    $changes = array_values($changes);
                    $added = count(array_filter($changes, fn ($change) => ($change['status'] ?? '') === 'added'));
                    $removed = count(array_filter($changes, fn ($change) => ($change['status'] ?? '') === 'removed'));
                    $updated = count($changes) - $added - $removed;
                    $actor = auth()->user()?->name ?? 'Sistem';
                    app(self::class)->send(array_replace($first, [
                        'import_summary' => true, 'changes' => $changes,
                        'title' => 'Import '.implode(', ', array_unique(array_map(fn ($change) => str_replace(' diubah', '', $change['field']), $changes))).' selesai',
                        'message' => $actor.' memperbarui data A3: '.$added.' ditambah, '.$updated.' diubah, '.$removed.' dihapus.',
                    ]), 'a3.view');
                }

                return $result;
            } finally {
                self::$importChanges = null;
            }
        });
    }

    // Compare effective data, not import batch IDs, so identical reimports stay quiet.
    public function soSnapshot(Collection $periods): array
    {
        $snapshot = [];
        $quantities = SalesOrderQuantity::current()->whereIn('planning_period_id', $periods->pluck('id'))
            ->whereHas('row.batch', fn ($query) => $query->where('type', 'SO')->whereNotNull('committed_at'))
            ->with('row')->orderBy('sales_order_row_id')->get();
        foreach ($quantities as $quantity) {
            $fields = $quantity->row->only(array_values(ExcelHeaderMapper::SO));
            $identity = app(ImportDiffService::class)->identity('SO', $fields);
            $period = $quantity->planning_period_id;
            $total = bcadd($snapshot[$period][$identity]['quantity'] ?? '0', $quantity->quantity, 6);
            $snapshot[$period][$identity] = ['fields' => $fields, 'quantity' => $total];
        }

        return $snapshot;
    }

    public function soChanged(Collection $periods, array $before): void
    {
        $after = $this->soSnapshot($periods);
        foreach ($periods as $period) {
            $old = $before[$period->id] ?? [];
            $new = $after[$period->id] ?? [];
            $changes = $this->soChanges($old, $new);
            $counts = array_count_values(array_column($changes, 'status'));
            $added = $counts['added'] ?? 0;
            $removed = $counts['removed'] ?? 0;
            $updated = $counts['updated'] ?? 0;
            if (! $changes) {
                continue;
            }
            $month = $period->month->translatedFormat('F Y');
            $actor = auth()->user()?->name ?? 'Sistem';
            $this->send([
                'kind' => 'so.changed', 'title' => 'SO '.$month.' berubah',
                'message' => $actor.' memperbarui SO: '.$added.' ditambah, '.$updated.' diubah, '.$removed.' dihapus.',
                'period_id' => $period->id, 'month' => $period->month->format('Y-m-d'),
                'added' => $added, 'updated' => $updated, 'removed' => $removed, 'changes' => $changes,
            ]);
        }
    }

    public function a3Changed(A3Report $report, string $action, array $changes = []): void
    {
        // Keep report initialization, forecast refreshes, and rollover quiet.
        $allowedFields = [
            'Schedule Receipt', 'Schedule Receipt diubah',
            'Actual Receipt', 'Actual Receipt diubah',
            'Actual Out', 'Actual Out diubah',
            'Transfer In', 'Transfer Out', 'Transfer Out ke Transfer In',
            'On Hand Stock', 'Hari libur',
        ];
        $changes = array_values(array_filter($changes,
            static fn (array $change): bool => in_array($change['field'] ?? '', $allowedFields, true),
        ));
        if (! $changes) {
            return;
        }

        if (self::$importChanges !== null) {
            self::$importChanges[] = [
                'kind' => 'a3.changed', 'report_id' => $report->id,
                'month' => $report->month->format('Y-m-d'), 'changes' => $changes,
            ];

            return;
        }
        $month = $report->month->translatedFormat('F Y');
        $actor = auth()->user()?->name ?? 'Sistem';
        $data = [
            'kind' => 'a3.changed',
            'title' => 'A3 Report '.$month.' berubah',
            'message' => $actor.' memperbarui data A3: '.$action.'.',
            'report_id' => $report->id,
            'month' => $report->month->format('Y-m-d'),
            'changes' => array_values($changes),
        ];
        $change = count($changes) === 1 ? $changes[0] : null;
        $coalescible = $change !== null && in_array($change['field'] ?? '', ['Actual Out', 'Actual Out diubah'], true);
        if ($coalescible) {
            $identity = implode('|', [
                $report->id, $change['source'] ?? '', $change['part_no_erp'] ?? '', $change['unit'] ?? '',
                $change['warehouse'] ?? '', $change['date'] ?? '',
            ]);
            $data['alert_key'] = 'a3.actual_out:'.hash('sha256', $identity);
        }

        $this->send($data, 'a3.view', $coalescible);
    }

    private function soChanges(array $before, array $after): array
    {
        $changes = [];
        foreach (array_keys($before + $after) as $identity) {
            $old = $before[$identity] ?? null;
            $new = $after[$identity] ?? null;
            if ($old === $new) {
                continue;
            }
            $fields = $new['fields'] ?? $old['fields'];
            $changedFields = [];
            if ($old !== null && $new !== null) {
                foreach (ExcelHeaderMapper::SO as $label => $field) {
                    if (($old['fields'][$field] ?? null) !== ($new['fields'][$field] ?? null)) {
                        $changedFields[] = $label;
                    }
                }
            }
            $quantityBefore = $old['quantity'] ?? '0.000000';
            $quantityAfter = $new['quantity'] ?? '0.000000';
            $changes[] = [
                'erp_no' => $fields['erp_no'], 'customer_code' => $fields['customer_code'],
                'destination' => $fields['destination'] ?? null, 'part_no' => $fields['part_no'] ?? null,
                'model_code' => $fields['model_code'] ?? null,
                'status' => $old === null ? 'added' : ($new === null ? 'removed' : 'updated'),
                'quantity_before' => $quantityBefore, 'quantity_after' => $quantityAfter,
                'difference' => bcsub($quantityAfter, $quantityBefore, 6), 'changed_fields' => $changedFields,
            ];
        }
        usort($changes, function ($a, $b) {
            foreach (ImportDiffService::SO_IDENTITY as $field) {
                // Put ERP first while keeping distinct customers, destinations, parts and models visible.
                if ($field === 'erp_no') {
                    continue;
                }
                $comparison = strcmp($a[$field] ?? '', $b[$field] ?? '');
                if ($comparison !== 0) {
                    return strcmp($a['erp_no'], $b['erp_no']) ?: $comparison;
                }
            }

            return strcmp($a['erp_no'], $b['erp_no']);
        });

        return $changes;
    }

    // Use the latest available actual balance per material, never a future transaction.
    // The planning row serializes scans with SO/A3 writes and concurrent browser polls.
    public function syncLowStock(?array $materialKeys = null): void
    {
        DB::transaction(function () use ($materialKeys) {
            PlanningState::whereKey(1)->lockForUpdate()->firstOrFail();
            $today = now()->toDateString();
            $materials = app(ImportCalculationService::class)->materialOptions(null)->keyBy('material_key');
            $keys = $materialKeys === null ? $materials->keys()->all() : array_values(array_intersect($materialKeys, $materials->keys()->all()));
            if (! $keys) {
                return;
            }
            $latest = DB::table('a3_report_lines as history')
                ->join('a3_reports as report', 'report.id', '=', 'history.a3_report_id')
                ->where('report.month', '<=', $today)->whereIn('history.material_key', $keys)
                ->selectRaw('history.material_key, MAX(report.month) as latest_month')->groupBy('history.material_key');
            $lines = A3ReportLine::query()
                ->join('a3_reports as report', 'report.id', '=', 'a3_report_lines.a3_report_id')
                ->joinSub($latest, 'latest', function ($join) {
                    $join->on('latest.material_key', '=', 'a3_report_lines.material_key')
                        ->on('latest.latest_month', '=', 'report.month');
                })->select('a3_report_lines.*')->with([
                    'report', 'warehouseStocks', 'transfers',
                    'dailyValues' => fn ($query) => $query->whereIn('type', ['actual_receipt', 'actual_out'])->where('date', '<=', $today),
                ])->get();
            $states = DB::table('a3_stock_alert_states')->whereIn('material_key', $lines->pluck('material_key'))
                ->lockForUpdate()->pluck('is_low', 'material_key');
            $activeMaximumKeys = DB::table('notifications')->where('type', WorkspaceNotification::DATABASE_TYPE)
                ->where('data->kind', 'a3.maximum')->whereNull('data->recovered_at')
                ->whereIn('data->material_key', $lines->pluck('material_key'))->pluck('data')
                ->map(fn ($data) => json_decode($data, true, 512, JSON_THROW_ON_ERROR)['material_key'])->flip();
            $stateChanges = [];
            $balances = app(A3ImportStockService::class);
            foreach ($lines as $line) {
                $stock = $line->warehouseStocks->isEmpty() ? $line->actualStockAt($today) : '0.000000';
                foreach ($line->warehouseStocks as $warehouseStock) {
                    $balance = $balances->balance($line, (int) $warehouseStock->warehouse_id, $today);
                    if ($balance === null) {
                        $stock = null;
                        break;
                    }
                    $stock = bcadd($stock, $balance, 6);
                }
                if ($stock === null) {
                    continue;
                }
                if ($line->minimum_stock !== null) {
                    $low = bccomp($stock, $line->minimum_stock, 6) <= 0;
                    $wasLow = (bool) $states->get($line->material_key, false);
                    if ($wasLow !== $low) {
                        $stateChanges[] = ['material_key' => $line->material_key, 'is_low' => $low, 'created_at' => now(), 'updated_at' => now()];
                    }
                    $date = min($today, $line->report->month->copy()->endOfMonth()->toDateString());
                    $data = [
                        'kind' => 'a3.minimum', 'title' => $line->part_no_erp,
                        'message' => 'On Hand Stock: '.$this->number($stock).' '.($line->unit ?? ''),
                        'material_key' => $line->material_key, 'part_no_erp' => $line->part_no_erp,
                        'source' => $materials[$line->material_key]['source'], 'unit' => $line->unit,
                        'stock' => $stock, 'minimum' => $line->minimum_stock,
                        'date' => $date, 'month' => $line->report->month->toDateString(),
                        'alert_status' => $low ? 'active' : 'recovered',
                        'recovered_at' => $low ? null : now()->toIso8601String(),
                    ];
                    if ($wasLow) {
                        $this->updateThresholdNotifications('a3.minimum', $line->material_key, $data);
                    } elseif ($low) {
                        $this->send($data + ['alert_key' => 'a3.minimum:'.$line->material_key.':'.Str::uuid()], 'a3.view');
                    }
                }
                $maximum = $line->maximum_stock;
                $activeMaximum = $activeMaximumKeys->has($line->material_key);
                $high = $maximum !== null && bccomp($stock, $maximum, 6) >= 0;
                if ($high || $activeMaximum) {
                    $date = min($today, $line->report->month->copy()->endOfMonth()->toDateString());
                    $data = [
                        'kind' => 'a3.maximum', 'title' => $line->part_no_erp,
                        'message' => 'On Hand Stock: '.$this->number($stock).' '.($line->unit ?? ''),
                        'material_key' => $line->material_key, 'part_no_erp' => $line->part_no_erp,
                        'source' => $materials[$line->material_key]['source'], 'unit' => $line->unit,
                        'stock' => $stock, 'maximum' => $maximum,
                        'date' => $date, 'month' => $line->report->month->toDateString(),
                        'alert_status' => $high ? 'active' : 'recovered',
                        'recovered_at' => $high ? null : now()->toIso8601String(),
                    ];
                    if ($activeMaximum) {
                        $this->updateThresholdNotifications('a3.maximum', $line->material_key, $data);
                    } elseif ($high) {
                        $this->send($data + ['alert_key' => 'a3.maximum:'.$line->material_key.':'.Str::uuid()], 'a3.view');
                    }
                }
            }
            foreach (array_chunk($stateChanges, 500) as $records) {
                DB::table('a3_stock_alert_states')->upsert($records, ['material_key'], ['is_low', 'updated_at']);
            }
        }, 3);
    }

    private function updateThresholdNotifications(string $kind, string $materialKey, array $changes): void
    {
        $alerts = DB::table('notifications')->where('type', WorkspaceNotification::DATABASE_TYPE)
            ->where('data->kind', $kind)->where('data->material_key', $materialKey)
            ->whereNull('data->recovered_at')->orderByDesc('created_at')->orderByDesc('id')->lockForUpdate()->get();
        // Only the latest episode per recipient is live; older legacy alerts remain history.
        $alerts = $alerts->sortByDesc(fn ($alert) => isset(json_decode($alert->data, true)['alert_key']))
            ->unique(fn ($alert) => $alert->notifiable_type.'|'.$alert->notifiable_id);
        foreach ($alerts as $alert) {
            $before = json_decode($alert->data, true);
            $after = array_replace($before, $changes);
            if ($before === $after) {
                continue;
            }
            // Updating payload only preserves read state, creation time, and dismissals.
            DB::table('notifications')->where('id', $alert->id)->update([
                'data' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'updated_at' => now(),
            ]);
        }
    }

    public function syncOveruseAlerts(string $date, array $materialKeys): void
    {
        $date = CarbonImmutable::parse($date);
        if (! $date->isToday() || ! $materialKeys) {
            return;
        }

        DB::transaction(function () use ($date, $materialKeys) {
            PlanningState::whereKey(1)->lockForUpdate()->firstOrFail();
            $this->syncPlanUseAlertsForDate($date, true, $materialKeys);
        }, 3);
    }

    public function syncPlanUseAlerts(): void
    {
        $today = CarbonImmutable::today();
        $yesterday = $today->subDay();

        DB::transaction(function () use ($today, $yesterday) {
            PlanningState::whereKey(1)->lockForUpdate()->firstOrFail();
            $this->syncPlanUseAlertsForDate($today, true);
            $this->syncPlanUseAlertsForDate($yesterday, false);
        }, 3);
    }

    private function syncPlanUseAlertsForDate(CarbonImmutable $date, bool $checkOveruse, ?array $materialKeys = null): void
    {
        $dateKey = $date->format('Y-m-d');
        $report = A3Report::query()->whereDate('month', $date->startOfMonth()->format('Y-m-d'))
            ->with(['lines.dailyValues.warehouse', 'lines.dailyValues' => fn ($query) => $query
                ->whereDate('date', $dateKey)->where('type', 'actual_out')])
            ->first();
        if (! $report) {
            return;
        }

        $reports = app(A3ReportService::class);
        $missingOut = [];
        foreach ($report->lines as $line) {
            if ($materialKeys !== null && ! in_array($line->material_key, $materialKeys, true)) {
                continue;
            }
            $planUse = $reports->planUseForDate($line->forecast_usage, $dateKey);
            if ($planUse === null) {
                continue;
            }

            $actualOut = $line->dailyValues->reduce(
                fn (string $total, $value) => bcadd($total, $value->quantity, 6),
                '0.000000',
            );
            $tolerance = $line->overuseTolerancePercent();
            $limit = bcadd(
                $planUse,
                bcdiv(bcmul($planUse, $tolerance, 8), '100', 6),
                6,
            );

            if ($checkOveruse) {
                foreach ($line->dailyValues->groupBy('warehouse_id') as $values) {
                    $warehouse = $values->first()->warehouse;
                    if (! $warehouse) {
                        continue;
                    }
                    $warehouseOut = $values->reduce(
                        fn (string $total, $value) => bcadd($total, $value->quantity, 6),
                        '0.000000',
                    );
                    if (bccomp($warehouseOut, $limit, 6) <= 0) {
                        continue;
                    }
                    $this->sendPlanUseAlert($line, $dateKey, 'a3.plan_use.overuse', [
                        'title' => $line->part_no_erp.' overuse Plan Use - '.$warehouse->code,
                        'warehouse_id' => $warehouse->id,
                        'warehouse' => $warehouse->code.' - '.$warehouse->name,
                        'message' => 'Gudang '.$warehouse->code.': Actual Out '.$this->number($warehouseOut).' '.($line->unit ?? '').
                            ' melebihi batas '.$this->number($limit).' (Plan Use '.$this->number($planUse).
                            ' + '.$this->number($tolerance).'%) pada '.$dateKey.'.',
                        'plan_use' => $planUse,
                        'actual_out' => $warehouseOut,
                        'tolerance_percent' => $tolerance,
                        'limit' => $limit,
                    ]);
                }
            }

            if (! $checkOveruse && bccomp($planUse, '0', 6) > 0 && bccomp($actualOut, '0', 6) === 0) {
                $missingOut[] = [
                    'material_key' => $line->material_key,
                    'part_no_erp' => $line->part_no_erp,
                    'unit' => $line->unit,
                    'plan_use' => $planUse,
                    'actual_out' => $actualOut,
                ];
            }
        }
        if (! $checkOveruse && $missingOut) {
            $this->send([
                'kind' => 'a3.plan_use.missing_out',
                'daily_summary' => true,
                'alert_key' => 'a3.plan_use.missing_out:daily:'.$dateKey,
                'material_key' => '__daily__',
                'date' => $dateKey,
                'month' => $report->month->format('Y-m-d'),
                'title' => 'Belum ada barang keluar - '.$dateKey,
                'message' => count($missingOut).' material memiliki Plan Use tetapi belum ada Actual Out pada '.$dateKey.'.',
                'missing_materials' => $missingOut,
            ], 'a3.view');
        }
    }

    private function sendPlanUseAlert(A3ReportLine $line, string $date, string $kind, array $details): void
    {
        $alertKey = $kind.':'.$line->material_key.':'.$date;
        if (isset($details['warehouse_id'])) {
            $alertKey .= ':warehouse:'.$details['warehouse_id'];
        }
        $this->send([
            'kind' => $kind,
            ...$details,
            'alert_key' => $alertKey,
            'material_key' => $line->material_key,
            'part_no_erp' => $line->part_no_erp,
            'unit' => $line->unit,
            'date' => $date,
            'month' => $line->report->month->format('Y-m-d'),
        ], 'a3.view');
    }

    private function number(string $value): string
    {
        [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $fraction = rtrim($fraction, '0');

        return $whole.($fraction === '' ? '' : '.'.$fraction);
    }

    public function calculationSnapshot(): array
    {
        $periods = PlanningPeriod::orderBy('month')->get();
        if ($periods->isEmpty()) {
            return [];
        }
        $snapshot = [];
        $warningLevel = PlanningState::calculationWarningLevel();
        $calculations = app(ImportCalculationService::class);
        foreach ($calculations->rows($periods->first(), through: $periods->last(), source: null) as $row) {
            foreach ($row['months'] as $month => $values) {
                if ($values['closed_id'] !== null) {
                    continue;
                }
                $snapshot[$row['material_key'].'|'.$month] = [
                    'material_key' => $row['material_key'], 'part_no_erp' => $row['part_no_erp'],
                    'source' => $row['source'], 'unit' => $row['unit'], 'month' => $month,
                    'forecast' => $values['forecast'], 'stock_level' => $values['stock_level'],
                    'plan' => $values['plan'], 'target_level' => $values['target_level'], 'warning_level' => $warningLevel,
                ];
            }
        }

        return $snapshot;
    }

    public function calculationChanged(array $before, array $after): void
    {
        $events = [];
        $warningLevel = PlanningState::calculationWarningLevel();
        foreach ($after as $key => $row) {
            $old = $before[$key] ?? null;
            $cards = [];
            $low = false;
            foreach (['forecast' => 'USE', 'stock_level' => 'Level Stock', 'target_level' => 'Target level stok', 'plan' => 'PO'] as $field => $label) {
                $previous = $old[$field] ?? null;
                $current = $row[$field] ?? null;
                $limit = $row['warning_level'] ?? $warningLevel;
                $crossedByLimit = $field === 'stock_level' && $current !== null && $old !== null &&
                    bccomp($current, $limit, 6) <= 0 &&
                    bccomp($current, $old['warning_level'] ?? $limit, 6) > 0;
                if (! $crossedByLimit && (($previous === null && $current === null) ||
                    ($previous !== null && $current !== null && bccomp($previous, $current, 6) === 0))) {
                    continue;
                }
                $isLow = $field === 'stock_level' && $current !== null && bccomp($current, $limit, 6) <= 0;
                $low = $low || $isLow;
                $format = static fn ($value) => $value === null ? 'Belum tersedia' :
                    ($field === 'forecast' ? WorkspaceNotification::formatUse($value) : ($field === 'plan' ? WorkspaceNotification::formatQuantity($value) : ImportCalculationFormula::formatTwoDecimals($value)));
                $cards[] = [
                    'part' => $row['part_no_erp'], 'label' => $label,
                    'value' => $format($previous).' → '.$format($current).($field === 'forecast' && $row['unit'] ? ' '.$row['unit'] : ''),
                    'context' => $row['source'].' · '.CarbonImmutable::parse($row['month'])->translatedFormat('F Y'),
                    'metrics' => [], 'low' => $isLow,
                ];
            }
            if (! $cards) {
                continue;
            }
            $events[] = [
                'kind' => 'calculation.changed',
                'title' => $low ? 'Level Stock rendah (≤ '.WorkspaceNotification::formatQuantity($limit).')' : 'Calculation Material berubah',
                'message' => '', 'severity' => $low ? 'danger' : 'info',
                'material_key' => $row['material_key'], 'part_no_erp' => $row['part_no_erp'],
                'source' => $row['source'], 'month' => $row['month'], 'cards' => $cards,
                'before' => $old, 'after' => $row, 'changes' => [],
            ];
        }
        if (! $events) {
            return;
        }
        if (count($events) === 1) {
            $this->send($events[0]);

            return;
        }
        $parts = array_unique(array_column($events, 'material_key'));
        $sources = array_unique(array_column($events, 'source'));
        $months = array_unique(array_column($events, 'month'));
        $low = in_array('danger', array_column($events, 'severity'), true);
        $this->send([
            'kind' => 'calculation.changed', 'grouped' => true,
            'title' => 'Calculation Material berubah',
            'message' => (auth()->user()?->name ?? 'Sistem').' memperbarui Calculation Material: '.count($parts).' material berubah.'.
                ($low ? ' Terdapat Level Stock rendah dalam rincian.' : ''),
            'severity' => $low ? 'danger' : 'info',
            'source' => count($sources) === 1 ? reset($sources) : '',
            'month' => count($months) === 1 ? reset($months) : null,
            'part_no_erp' => '', 'material_count' => count($parts),
            'cards' => array_merge(...array_column($events, 'cards')), 'changes' => [],
        ]);
    }

    public function dismissNotifications($query): int
    {
        return DB::transaction(function () use ($query) {
            // Serialize removal with automatic alert checks, including browser polls.
            PlanningState::whereKey(1)->lockForUpdate()->firstOrFail();
            $deleted = 0;
            foreach ((clone $query)->lockForUpdate()->get() as $notification) {
                $data = $notification->data;
                if (! empty($data['dismissed_at'])) {
                    continue;
                }
                $data['dismissed_at'] = now()->toIso8601String();
                $data['dismissal_hash'] = WorkspaceNotification::dismissalHash($data);
                $notification->forceFill(['data' => $data, 'read_at' => $notification->read_at ?? now()])->save();
                $deleted++;
            }

            return $deleted;
        }, 3);
    }

    public function bomSnapshot(): array
    {
        return BomMaster::currentMaster()->orderBy('id')->get()
            ->mapWithKeys(fn ($item) => [$item->id => $item->only(array_values(ExcelHeaderMapper::bomInputFields()))])->all();
    }

    public function missingBomSnapshot(): array
    {
        $known = BomMaster::currentMaster()->pluck('part_no_fg_erp')->all();

        return SalesOrderQuantity::current()
            ->whereHas('row.batch', fn ($query) => $query->where('type', 'SO')->whereNotNull('committed_at'))
            ->with('row')->get()->pluck('row.erp_no')->uniqueStrict()
            ->filter(fn ($code) => $code !== null && $code !== '' && ! in_array($code, $known, true))
            ->sort()->values()->all();
    }

    // Compare business fields only; batch IDs and timestamps must not produce alerts.
    public function bomChanges(array $before, array $after): array
    {
        $changes = [];
        $numeric = ['use', 'snp', 'price', 'rasio_ng', 'ukuran_material'];
        foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $id) {
            $old = $before[$id] ?? null;
            $new = $after[$id] ?? null;
            $fields = [];
            foreach (ExcelHeaderMapper::bomInputFields() as $label => $field) {
                $left = $old[$field] ?? null;
                $right = $new[$field] ?? null;
                $same = $left === $right || ($left !== null && $right !== null &&
                    (in_array($field, $numeric, true)
                        ? bccomp((string) $left, (string) $right, 6) === 0
                        : (string) $left === (string) $right));
                if (! $same) {
                    $fields[] = ['field' => $field, 'label' => $label, 'before' => $left, 'after' => $right];
                }
            }
            if ($old !== null && $new !== null && ! $fields) {
                continue;
            }
            $changes[] = ['status' => $old === null ? 'added' : ($new === null ? 'removed' : 'updated'),
                'before' => $old, 'after' => $new, 'fields' => $fields];
        }

        return $changes;
    }

    public function bomChanged(array $before, array $missingBefore): void
    {
        $changes = $this->bomChanges($before, $this->bomSnapshot());
        if ($changes) {
            $counts = array_count_values(array_column($changes, 'status'));
            $cards = [];
            foreach ($changes as $change) {
                $row = $change['after'] ?? $change['before'];
                $context = implode(' | ', array_filter([
                    'FG '.$row['part_no_fg_erp'], $row['source'] ?? null, $row['unit'] ?? null,
                    'Supplier: '.($row['supplier_raw'] ?? '-'),
                ]));
                if ($change['status'] !== 'updated') {
                    $cards[] = ['part' => $row['part_no_erp'], 'context' => $context,
                        'label' => $change['status'] === 'added' ? 'Material ditambahkan' : 'Material dihapus / dinonaktifkan',
                        'value' => 'USE '.$this->bomDisplay($row['use'] ?? null), 'metrics' => []];

                    continue;
                }
                foreach ($change['fields'] as $field) {
                    $cards[] = ['part' => $row['part_no_erp'], 'context' => $context, 'label' => $field['label'],
                        'value' => $this->bomDisplay($field['before']).' → '.$this->bomDisplay($field['after']), 'metrics' => []];
                }
            }
            $actor = auth()->user()?->name ?? 'Sistem';
            $this->notifyBom([
                'kind' => 'bom.changed', 'title' => 'Master BOM diperbarui',
                'message' => $actor.' memperbarui BOM: '.($counts['added'] ?? 0).' ditambahkan, '.
                    ($counts['updated'] ?? 0).' diubah, '.($counts['removed'] ?? 0).' dihapus / dinonaktifkan.',
                'cards' => $cards, 'bom_changes' => $changes, 'changes' => [],
            ]);
        }
        $this->missingBomChanged($missingBefore);
    }

    public function missingBomChanged(array $before): void
    {
        $missing = array_values(array_diff($this->missingBomSnapshot(), $before));
        if (! $missing) {
            return;
        }
        $this->notifyBom([
            'kind' => 'bom.missing', 'title' => 'FG pada SO belum memiliki BOM aktif',
            'message' => count($missing).' FG belum memiliki BOM aktif. Perhitungan kebutuhan material belum lengkap.',
            'severity' => 'danger', 'changes' => [],
            'cards' => array_map(fn ($code) => ['part' => $code, 'label' => 'BOM aktif',
                'value' => 'Belum tersedia', 'context' => 'FG pada SO aktif', 'metrics' => []], $missing),
        ]);
    }

    private function bomDisplay(mixed $value): string
    {
        return $value === null || $value === '' ? '(Kosong)' : (string) $value;
    }

    public function notifyBom(array $data): void
    {
        $this->send($data, 'master.view');
    }

    private function send(array $data, string $permission = 'import.view', bool $updateExisting = false): void
    {
        $recipients = User::where('is_active', true)
            ->whereHas('roles.permissions', fn ($query) => $query->where('permissions.name', $permission));
        if (($data['kind'] ?? '') === 'a3.plan_use.overuse' && isset($data['warehouse_id'])) {
            $recipients->where(function ($query) use ($data) {
                $query->whereHas('roles', fn ($roles) => $roles->where('roles.name', 'Admin'))
                    ->orWhere(function ($query) use ($data) {
                        $query->where('warehouse_id', $data['warehouse_id'])
                            ->whereHas('roles', fn ($roles) => $roles->where('roles.name', 'Warehouse'));
                    });
            });
        }
        if (! str_starts_with((string) ($data['kind'] ?? ''), 'a3.')) {
            $recipients->where(function ($query) {
                $query->whereDoesntHave('roles', fn ($roles) => $roles->where('roles.name', 'Warehouse'))
                    ->orWhereHas('roles', fn ($roles) => $roles->where('roles.name', 'Admin'));
            });
        }
        $recipients->orderBy('id')->chunkById(100, function ($users) use ($data, $updateExisting) {
            foreach ($users as $user) {
                $hash = WorkspaceNotification::dismissalHash($data);
                if ($hash !== null && $user->notifications()
                    ->where('type', WorkspaceNotification::DATABASE_TYPE)
                    ->whereNotNull('data->dismissed_at')->where('data->dismissal_hash', $hash)->exists()) {
                    continue;
                }
                if (isset($data['alert_key'])) {
                    $existing = $user->notifications()->where('type', WorkspaceNotification::DATABASE_TYPE)
                        ->where('data->alert_key', $data['alert_key'])->first();
                    if ($existing) {
                        if ((! empty($data['daily_summary']) || $updateExisting) &&
                            empty($existing->data['dismissed_at']) && $existing->data !== $data) {
                            $existing->forceFill(['data' => $data])->save();
                        }

                        continue;
                    }
                }
                $user->notify(new WorkspaceNotification($data));
            }
        });
    }
}
