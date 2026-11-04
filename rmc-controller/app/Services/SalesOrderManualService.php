<?php

namespace App\Services;

use App\Models\BomMaster;
use App\Models\ImportBatch;
use App\Models\PlanningCycle;
use App\Models\SalesOrderQuantity;
use App\Models\SalesOrderRow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SalesOrderManualService
{
    public function __construct(
        private SalesOrderDataService $data,
        private ImportValidationService $validator,
        private AuditLogService $audit,
    ) {}

    public function editData(SalesOrderRow $order): array
    {
        $cycle = $order->cycle;
        if (! $cycle || ! $cycle->is_active) {
            throw ValidationException::withMessages(['planning_cycle_id' => 'Pilih planning cycle aktif.']);
        }
        $periods = $cycle->periods()->orderBy('month')->get();
        $periodIds = $periods->pluck('id')->all();
        $rowIds = $this->data->identityRows($cycle, $order, $periodIds)->pluck('so.id')->all();
        if (! in_array($order->id, $rowIds, true)) {
            throw ValidationException::withMessages(['sales_order_id' => 'SO ini sudah bukan data aktif. Muat ulang Data SO.']);
        }
        $item = $this->data->present([(object) ['row_id' => $order->id]], $cycle, $periodIds)->first();
        $quantities = array_filter($item['months'], fn ($quantity) => $quantity !== null);

        return compact('cycle', 'periods', 'quantities', 'rowIds');
    }

    public function validate(array $data): array
    {
        $cycle = PlanningCycle::findOrFail($data['planning_cycle_id']);
        if (! $cycle->is_active) {
            throw ValidationException::withMessages(['planning_cycle_id' => 'Pilih planning cycle aktif.']);
        }
        if ((int) $cycle->revision !== (int) $data['revision']) {
            throw ValidationException::withMessages(['revision' => 'Data siklus berubah. Muat ulang form dan buat preview baru.']);
        }
        $old = empty($data['sales_order_id']) ? null : SalesOrderRow::findOrFail($data['sales_order_id']);
        if ($old && (int) $old->planning_cycle_id !== (int) $cycle->id) {
            throw ValidationException::withMessages(['planning_cycle_id' => 'Siklus SO tidak boleh dipindahkan saat edit.']);
        }
        $context = $old
            ? $this->editData($old)
            : ['periods' => $cycle->periods()->orderBy('month')->get(), 'quantities' => [], 'rowIds' => []];
        $periods = $context['periods'];
        $fields = [];
        $errors = [];
        foreach (ExcelHeaderMapper::SO as $label => $field) {
            $fields[$field] = $this->validator->text(
                $data[$field] ?? null, $label, $errors,
                in_array($field, ['customer_code', 'customer_name', 'erp_no'], true),
            );
        }
        if ($errors) {
            throw ValidationException::withMessages(['sales_order' => $errors]);
        }
        $fgExists = BomMaster::currentMaster()->where('part_no_fg_erp', $fields['erp_no'])->get()
            ->contains(fn ($bom) => $bom->part_no_fg_erp === $fields['erp_no']);
        if (! $fgExists) {
            throw ValidationException::withMessages(['erp_no' => 'Erp No harus cocok persis dengan PART NO FG ERP pada master BOM aktif.']);
        }
        $candidate = new SalesOrderRow($fields);
        $duplicates = $this->data->identityRows($cycle, $candidate, $periods->pluck('id')->all())
            ->whereNotIn('so.id', $context['rowIds'])->exists();
        if ($duplicates) {
            throw ValidationException::withMessages([
                'sales_order' => 'Identitas SO ini sudah digunakan pada siklus tersebut. Gunakan Edit untuk mengubah atau menambah qty.',
            ]);
        }
        $quantities = [];
        foreach ($data['quantities'] as $periodId => $value) {
            if (! $periods->contains('id', $periodId)) {
                throw ValidationException::withMessages(['quantities' => 'Bulan forecast bukan anggota siklus terpilih.']);
            }
            if ($value === null || $value === '') {
                continue;
            }
            $numberErrors = [];
            $quantity = $this->validator->number($value, 'Qty', $numberErrors, false, true);
            if ($numberErrors) {
                throw ValidationException::withMessages(['quantities.'.$periodId => $numberErrors]);
            }
            $quantities[(int) $periodId] = $quantity;
        }
        if (! $quantities) {
            throw ValidationException::withMessages(['quantities' => 'Isi qty untuk sedikitnya satu bulan forecast. Isi 0 jika qty nol.']);
        }
        foreach ($context['quantities'] as $periodId => $value) {
            if (! array_key_exists($periodId, $quantities)) {
                throw ValidationException::withMessages([
                    'quantities.'.$periodId => 'Bulan yang sudah memiliki data wajib diisi. Gunakan 0 untuk qty nol; penghapusan tersedia di Data SO.',
                ]);
            }
        }
        $periods = $periods->whereIn('id', array_keys($quantities));

        return [
            'cycle' => $cycle, 'old' => $old, 'fields' => $fields, 'periods' => $periods,
            'quantities' => $quantities, 'current' => $context['quantities'], 'rowIds' => $context['rowIds'],
        ];
    }

    public function save(array $data, int $bomRevision): SalesOrderRow
    {
        return app(CycleLockService::class)->masters(
            fn () => DB::transaction(function () use ($data, $bomRevision) {
                $cycle = PlanningCycle::lockForUpdate()->findOrFail($data['planning_cycle_id']);
                app(BomMasterService::class)->assertRevision($bomRevision);
                $context = $this->validate($data);
                ['old' => $old, 'fields' => $fields, 'periods' => $periods, 'quantities' => $quantities] = $context;
                $before = $old ? ['order' => $old->toArray(), 'quantities' => $context['current']] : null;
                $forecastBefore = app(BomConversionService::class)->forecastSnapshot($cycle, $periods->pluck('id')->all());
                $oldBatchIds = SalesOrderRow::whereKey($context['rowIds'])->pluck('import_batch_id')->unique();
                if ($old) {
                    SalesOrderQuantity::current()->whereIn('sales_order_row_id', $context['rowIds'])
                        ->update(['superseded_at' => now()]);
                }
                $months = [];
                $raw = array_map(fn ($field) => $fields[$field], array_values(ExcelHeaderMapper::SO));
                $headers = array_keys(ExcelHeaderMapper::SO);
                foreach ($periods as $period) {
                    $month = $period->month->format('Y-m-d');
                    $months[$month] = ['quantity' => $quantities[$period->id]];
                    $headers[] = $period->month->format('M-y');
                    $raw[] = $quantities[$period->id];
                }
                $batch = ImportBatch::create([
                    'planning_cycle_id' => $cycle->id,
                    'cycle_name' => $cycle->name,
                    'user_id' => auth()->id(),
                    'type' => 'SO',
                    'mode' => 'manual',
                    'status' => 'committed',
                    'base_month' => $periods->first()->month,
                    'end_month' => $periods->last()->month,
                    'filename' => $old ? 'Edit manual SO' : 'Input manual SO',
                    'file_hash' => hash('sha256', json_encode($data).Str::uuid()),
                    'cycle_revision' => $cycle->revision,
                    'bom_revision' => $bomRevision,
                    'headers' => $headers,
                    'header_mapping' => app(ExcelHeaderMapper::class)->map($headers, 'SO', array_keys($months))['mapping'],
                    'summary' => [
                        'manual' => true, 'previous_item_id' => $old?->id,
                        'forecast_before' => $forecastBefore,
                        'months' => array_keys($months), 'errors' => [], 'ignored_headers' => [],
                        'removed_rows' => [], 'totals' => [],
                    ],
                    'total_rows' => 1, 'valid_rows' => 1, 'failed_rows' => 0,
                    'committed_at' => now(),
                ]);
                $order = SalesOrderRow::create([
                    ...$fields, 'planning_cycle_id' => $cycle->id, 'import_batch_id' => $batch->id,
                    'source_line' => 2, 'raw_values' => $raw,
                ]);
                foreach ($periods as $period) {
                    $order->quantities()->create(['planning_period_id' => $period->id, 'quantity' => $quantities[$period->id]]);
                }
                $after = ['order' => $order->toArray(), 'quantities' => $quantities];
                $batch->rows()->create([
                    'line_number' => 2, 'status' => 'committed', 'raw_values' => $raw,
                    'normalized_values' => [...$fields, 'months' => $months],
                    'errors' => [], 'warnings' => [], 'differences' => ['before' => $before, 'after' => $after],
                ]);
                foreach ($oldBatchIds as $batchId) {
                    $active = SalesOrderQuantity::current()
                        ->whereHas('row', fn ($query) => $query->where('import_batch_id', $batchId))->exists();
                    ImportBatch::whereKey($batchId)->update(['status' => $active ? 'partially_superseded' : 'superseded']);
                }
                $cycle->increment('revision');
                $this->audit->record($old ? 'so.revise' : 'so.create', $order, $before, $after);

                return $order;
            }, 3),
        );
    }
}
