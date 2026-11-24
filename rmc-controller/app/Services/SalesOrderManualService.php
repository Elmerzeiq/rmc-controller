<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\PlanningPeriod;
use App\Models\PlanningState;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesOrderManualService
{
    public function __construct(private SalesOrderDataService $data, private ImportValidationService $validator, private AuditLogService $audit, private PlanningPeriodService $periods) {}

    public function editData(SalesOrderRow $order, ?string $start = null, ?string $end = null): array
    {
        $planning = PlanningState::current();
        $allPeriods = PlanningPeriod::orderBy('month')->get();
        $ids = $allPeriods->pluck('id')->all();
        $rowIds = $this->data->identityRows($planning, $order, $ids)->pluck('so.id')->all();
        if (! in_array($order->id, $rowIds, true)) {
            throw ValidationException::withMessages(['sales_order_id' => 'SO ini sudah bukan data aktif. Muat ulang Data SO.']);
        }
        $present = $this->data->present([(object) ['row_id' => $order->id]], $planning, $ids)->first();
        $quantities = [];
        foreach ($allPeriods as $period) {
            if (($present['months'][$period->id] ?? null) !== null) {
                $quantities[$period->month->format('Y-m-d')] = $present['months'][$period->id];
            }
        }
        $baseMonth = $start ?? substr(array_key_first($quantities), 0, 7);
        $endMonth = $end ?? substr(array_key_last($quantities), 0, 7);
        $periods = $this->periods->selected($baseMonth, $endMonth);

        return compact('planning', 'periods', 'quantities', 'rowIds', 'baseMonth', 'endMonth');
    }

    public function validate(array $data): array
    {
        $planning = PlanningState::current();
        if ((int) $planning->revision !== (int) $data['revision']) {
            throw ValidationException::withMessages(['revision' => 'Rencana berubah setelah form dibuka. Muat ulang dan buat preview baru.']);
        }
        $mode = $data['mode'] ?? 'upsert';
        if ($errors = $this->periods->validateMode('SO', [...$data, 'mode' => $mode])) {
            throw ValidationException::withMessages(['mode' => $errors]);
        }
        $periods = $this->periods->selected($data['base_month'], $data['end_month']);
        $allowed = $periods->map(fn ($period) => $period->month->format('Y-m-d'))->all();
        $fields = [];
        $errors = [];
        foreach (ExcelHeaderMapper::SO as $label => $field) {
            $fields[$field] = $this->validator->text($data[$field] ?? null, $label, $errors, in_array($field, ['customer_code', 'customer_name', 'erp_no'], true));
        }
        if ($errors) {
            throw ValidationException::withMessages(['sales_order' => $errors]);
        }
        if (! BomMaster::currentMaster()->where('part_no_fg_erp', $fields['erp_no'])->get()->contains(fn ($bom) => $bom->part_no_fg_erp === $fields['erp_no'])) {
            throw ValidationException::withMessages(['erp_no' => 'Erp No harus cocok persis dengan PART NO FG ERP pada master BOM aktif.']);
        }
        $allIds = PlanningPeriod::pluck('id')->all();
        $candidate = new SalesOrderRow($fields);
        $old = empty($data['sales_order_id']) ? null : SalesOrderRow::findOrFail($data['sales_order_id']);
        $rowIds = $this->data->identityRows($planning, $old ?? $candidate, $allIds)->pluck('so.id')->all();
        if ($old && ! in_array($old->id, $rowIds, true)) {
            throw ValidationException::withMessages(['sales_order_id' => 'SO ini sudah bukan data aktif.']);
        }
        if ($old && app(ImportDiffService::class)->identity('SO', $old->toArray()) !== app(ImportDiffService::class)->identity('SO', $fields) &&
            $this->data->identityRows($planning, $candidate, $periods->pluck('id')->filter()->all())->exists()) {
            throw ValidationException::withMessages(['sales_order' => 'Identitas baru sudah memiliki SO pada periode terpilih.']);
        }
        if ($mode === 'revise' && ! $rowIds) {
            throw ValidationException::withMessages(['mode' => 'SO belum memiliki data untuk direvisi. Gunakan Tambah/perbarui SO.']);
        }
        $old ??= $rowIds ? SalesOrderRow::find(max($rowIds)) : null;
        $quantities = [];
        foreach ($data['quantities'] as $month => $value) {
            if (! in_array((string) $month, $allowed, true)) {
                throw ValidationException::withMessages(['quantities' => 'Qty memuat bulan di luar rentang yang dipilih.']);
            }
            if ($value === null || $value === '') {
                continue;
            }
            $numberErrors = [];
            $quantity = $this->validator->number($value, 'Qty', $numberErrors, false, true);
            if ($numberErrors) {
                throw ValidationException::withMessages(['quantities.'.$month => $numberErrors]);
            }
            $quantities[$month] = $quantity;
        }
        if (! $quantities || ($mode !== 'upsert' && count($quantities) !== count($allowed))) {
            throw ValidationException::withMessages(['quantities' => $mode === 'upsert' ? 'Isi sedikitnya satu qty. Kosong dilewati; isi 0 untuk qty nol.' : 'Isi qty seluruh bulan terpilih. Isi 0 jika qty nol.']);
        }
        ksort($quantities);

        return compact('planning', 'old', 'fields', 'periods', 'quantities', 'rowIds');
    }

    public function save(array $data, int $bomRevision): SalesOrderRow
    {
        return app(PlanningLockService::class)->masters(fn () => DB::transaction(function () use ($data, $bomRevision) {
            $planning = PlanningState::lockForUpdate()->findOrFail(1);
            app(BomMasterService::class)->assertRevision($bomRevision);
            $context = $this->validate($data);
            ['old' => $old, 'fields' => $fields, 'quantities' => $quantities, 'rowIds' => $rowIds] = $context;
            $this->periods->extend($context['periods']->map(fn ($period) => $period->month->format('Y-m-d'))->all());
            $periods = PlanningPeriod::whereIn('month', array_keys($quantities))->orderBy('month')->get();
            $periodIds = $periods->pluck('id')->all();
            $notifications = app(WorkspaceNotificationService::class);
            $soBefore = $notifications->soSnapshot($periods);
            $forecastBefore = app(BomConversionService::class)->forecastSnapshot($planning, $periodIds);
            $previous = SalesOrderQuantity::current()->whereIn('sales_order_row_id', $rowIds)->whereIn('planning_period_id', $periodIds);
            $before = $old ? ['order' => $old->toArray(), 'quantities' => (clone $previous)->get()->toArray()] : null;
            $oldBatchIds = SalesOrderRow::whereIn('id', (clone $previous)->select('sales_order_row_id'))->pluck('import_batch_id')->unique();
            $previous->update(['superseded_at' => now()]);
            $headers = array_keys(ExcelHeaderMapper::SO);
            $raw = array_map(fn ($field) => $fields[$field], array_values(ExcelHeaderMapper::SO));
            $months = [];
            foreach ($periods as $period) {
                $month = $period->month->format('Y-m-d');
                $months[$month] = ['quantity' => $quantities[$month]];
                $headers[] = $period->month->format('M-y');
                $raw[] = $quantities[$month];
            }
            $batch = ImportBatch::create([
                'user_id' => auth()->id(), 'type' => 'SO', 'mode' => 'manual', 'status' => 'committed',
                'base_month' => $periods->first()->month, 'end_month' => $periods->last()->month,
                'filename' => $old ? 'Edit manual SO' : 'Input manual SO', 'file_hash' => hash('sha256', json_encode($data).Str::uuid()),
                'planning_revision' => $planning->revision, 'bom_revision' => $bomRevision,
                'headers' => $headers, 'header_mapping' => app(ExcelHeaderMapper::class)->map($headers, 'SO', array_keys($months))['mapping'],
                'summary' => ['manual' => true, 'previous_item_id' => $old?->id, 'forecast_before' => $forecastBefore, 'months' => array_keys($months), 'errors' => [], 'ignored_headers' => [], 'removed_rows' => [], 'totals' => []],
                'total_rows' => 1, 'valid_rows' => 1, 'failed_rows' => 0, 'committed_at' => now(),
            ]);
            $order = SalesOrderRow::create([...$fields, 'import_batch_id' => $batch->id, 'source_line' => 2, 'raw_values' => $raw]);
            foreach ($periods as $period) {
                $order->quantities()->create(['planning_period_id' => $period->id, 'quantity' => $quantities[$period->month->format('Y-m-d')]]);
            }
            $after = ['order' => $order->toArray(), 'quantities' => $quantities];
            $batch->rows()->create(['line_number' => 2, 'status' => 'committed', 'raw_values' => $raw,
                'normalized_values' => [...$fields, 'months' => $months], 'errors' => [], 'warnings' => [], 'differences' => ['before' => $before, 'after' => $after]]);
            foreach ($oldBatchIds as $id) {
                $active = SalesOrderQuantity::current()->whereHas('row', fn ($query) => $query->where('import_batch_id', $id))->exists();
                ImportBatch::whereKey($id)->update(['status' => $active ? 'partially_superseded' : 'superseded']);
            }
            $planning->increment('revision');
            $notifications->soChanged($periods, $soBefore);
            $this->audit->record($old ? 'so.revise' : 'so.create', $order, $before, $after);

            return $order;
        }, 3));
    }
}
