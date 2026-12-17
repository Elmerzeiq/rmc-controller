<?php

namespace App\Http\Requests;

use App\Models\A3DailyValue;
use App\Models\Warehouse;

class A3DailyValueRequest extends A3RevisionRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'line_id' => ['required', 'integer', 'exists:a3_report_lines,id'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'type' => ['required', 'in:schedule_receipt,actual_receipt,actual_out'],
            'quantity' => ['required', 'string', function ($attribute, $value, $fail) {
                if (! is_string($value)) {
                    $fail('Jumlah harus berupa teks angka yang valid.');

                    return;
                }

                $quantity = str_replace(',', '.', $value);
                if (! preg_match('/^\d{1,14}(?:\.\d{1,6})?$/D', $quantity)) {
                    $fail('Jumlah harus angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.');

                    return;
                }

                if (preg_match('/^\d{1,14}$/D', $quantity)) {
                    return;
                }

                $lineId = $this->input('line_id');
                $warehouseId = $this->input('warehouse_id');
                $date = $this->input('date');
                $type = $this->input('type');
                if (! is_scalar($lineId) || ! ctype_digit((string) $lineId) ||
                    ! is_scalar($warehouseId) || ! ctype_digit((string) $warehouseId) ||
                    ! is_string($date) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) ||
                    ! in_array($type, ['schedule_receipt', 'actual_receipt', 'actual_out'], true)) {
                    $fail('Jumlah harus berupa bilangan bulat.');

                    return;
                }

                $existingQuantity = A3DailyValue::query()
                    ->where('a3_report_line_id', $lineId)
                    ->where('warehouse_id', $warehouseId)
                    ->whereDate('date', $date)
                    ->where('type', $type)
                    ->value('quantity');

                if ($existingQuantity !== null && bccomp($quantity, $existingQuantity, 6) === 0) {
                    return;
                }

                $fail('Jumlah harus berupa bilangan bulat.');
            }],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        $values['warehouse_id'] = $this->input('warehouse_id')
            ?? $this->user()?->warehouseScopeId()
            ?? Warehouse::where('code', 'UTAMA')->value('id');
        foreach (['quantity', 'reference', 'notes'] as $field) {
            if ($this->exists($field) && is_scalar($this->input($field))) {
                $values[$field] = trim((string) $this->input($field));
            }
        }
        $this->merge($values);
    }
}
