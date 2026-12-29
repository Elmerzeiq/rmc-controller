<?php

namespace App\Services;

use App\Models\A3DailyValue;
use App\Models\A3Report;
use App\Models\A3ReportLine;
use App\Models\A3WarehouseStock;
use App\Models\A3WarehouseTransfer;
use App\Models\ImportCalculationInput;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Import-only writer. Call inside the planning/master lock and one database transaction. */
class ImportBulkWriter
{
    private array $pending = [];

    public function save(Model $model, string $action, ?array $before): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException('Bulk import requires a transaction.');
        }
        if ($model instanceof A3WarehouseTransfer && (bccomp($model->quantity, '0', 6) <= 0 ||
            bccomp($model->quantity, bcadd($model->quantity, '0', 0), 6) !== 0)) {
            throw ValidationException::withMessages(['quantity' => 'Jumlah transfer harus berupa bilangan bulat lebih dari nol.']);
        }
        $integerFields = match (get_class($model)) {
            A3DailyValue::class, A3WarehouseTransfer::class => ['quantity'],
            A3WarehouseStock::class => ['beginning_stock'],
            A3ReportLine::class => ['snp', 'forecast_usage', 'minimum_stock', 'maximum_stock', 'beginning_stock'],
            ImportCalculationInput::class => [],
            default => throw new \LogicException('Unsupported bulk import model.'),
        };
        foreach ($integerFields as $field) {
            if ($model->isDirty($field) && $model->{$field} !== null) {
                $model->{$field} = ImportCalculationFormula::roundToInteger((string) $model->{$field});
            }
        }
        $model->updated_at = $model->freshTimestampString();
        if (! $model->exists) {
            $model->created_at = $model->updated_at;
        }
        $this->pending[] = [$model, clone $model, $action, $before];
        if (count($this->pending) >= 500) {
            $this->flush();
        }
    }

    public function flush(): void
    {
        if (! $this->pending) {
            return;
        }
        // Bulk writes skip Eloquent hooks; perform their integer/closing/access checks explicitly.
        $ids = [];
        foreach ($this->pending as [, $model]) {
            if ($model instanceof A3DailyValue || $model instanceof A3WarehouseStock || $model instanceof A3WarehouseTransfer) {
                $ids[] = $model->a3_report_line_id;
                $ids[] = $model->getOriginal('a3_report_line_id');
            }
        }
        $lines = A3ReportLine::with('report')->whereIn('id', array_unique(array_filter($ids)))->get()->keyBy('id');
        $reportIds = $lines->pluck('a3_report_id')->all();
        foreach ($this->pending as [, $model]) {
            if ($model instanceof A3ReportLine) {
                $reportIds[] = $model->a3_report_id;
            }
        }
        $reports = A3Report::whereIn('id', array_unique($reportIds))->get()->keyBy('id');
        $guard = app(MaterialMonthClosingGuard::class);
        $groups = [];
        foreach ($this->pending as $change) {
            [, $model] = $change;
            if ($model instanceof ImportCalculationInput) {
                $guard->assertMaterialWritable($model->month->format('Y-m-d'), $model->material_key,
                    $guard->sourceForMaterial($model->part_no_erp, $model->unit, $model->material_key));
            } else {
                $affected = $model instanceof A3ReportLine ? [$model] : array_map(
                    fn ($id) => $lines->get($id) ?? throw new \LogicException('Missing A3 line.'),
                    array_unique(array_filter([$model->a3_report_line_id, $model->getOriginal('a3_report_line_id')])),
                );
                foreach ($affected as $line) {
                    $report = $reports->get($line->a3_report_id) ?? throw new \LogicException('Missing A3 report.');
                    $guard->assertMaterialWritable($report->month->format('Y-m-d'), $line->material_key,
                        $guard->sourceForMaterial($line->part_no_erp, $line->unit, $line->material_key));
                }
                if ($model instanceof A3WarehouseTransfer && auth()->user()?->isWarehouseUser()) {
                    abort_unless((int) $model->from_warehouse_id === (int) auth()->user()->warehouseScopeId(), 403);
                }
            }
            // Keep inserts separate from updates so existing nullable fields are never overwritten by defaults.
            $groups[get_class($model)][$model->exists ? 'update' : 'insert'][] = $change;
        }
        foreach ($groups as $class => $operations) {
            foreach ($operations as $operation => $changes) {
                $records = array_map(fn ($c) => $c[1]->getAttributes(), $changes);
                // Every statement must use the same columns, including optional/null fields on new rows.
                $columns = array_unique(array_merge(...array_map('array_keys', $records)));
                $records = array_map(fn ($r) => array_replace(array_fill_keys($columns, null), $r), $records);
                if ($operation === 'update') {
                    $class::query()->upsert($records, ['id'], array_values(array_diff($columns, ['id', 'created_at'])));
                } else {
                    $watermark = (int) ($class::query()->max('id') ?? 0);
                    $class::query()->insert($records);
                    // All domain writers share the master lock. Resolve generated IDs without assuming contiguous IDs.
                    $fresh = $class::query()->where('id', '>', $watermark)->orderBy('id')->get();
                    $identity = fn ($m) => match ($class) {
                        ImportCalculationInput::class => $m->month->format('Y-m-d').'|'.$m->material_key,
                        A3WarehouseStock::class => $m->a3_report_line_id.'|'.$m->warehouse_id,
                        A3DailyValue::class => $m->a3_report_line_id.'|'.$m->warehouse_id.'|'.$m->date->format('Y-m-d').'|'.$m->type,
                        A3WarehouseTransfer::class => $m->a3_report_line_id.'|'.$m->from_warehouse_id.'|'.$m->to_warehouse_id.'|'.$m->date->format('Y-m-d'),
                        default => throw new \LogicException('Unsupported bulk insert identity.'),
                    };
                    $fresh = $fresh->groupBy($identity);
                    foreach ($changes as [$original, $model]) {
                        $matches = $fresh->get($identity($model));
                        if (! $matches || $matches->count() !== 1) {
                            throw new \LogicException('Ambiguous inserted import row.');
                        }
                        $model->setRawAttributes($matches->first()->getAttributes());
                        $model->exists = true;
                        $original->setAttribute('id', $model->id);
                        $original->exists = true;
                    }
                }
                foreach ($changes as [, $model, $action, $before]) {
                    app(AuditLogService::class)->record($action, $model, $before, $model->attributesToArray());
                }
            }
        }
        $this->pending = [];
    }
}
