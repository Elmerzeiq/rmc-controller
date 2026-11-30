<?php

namespace App\Http\Requests;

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
            'quantity' => ['required', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        $values['warehouse_id'] = $this->input('warehouse_id')
            ?? $this->user()?->warehouseScopeId()
            ?? \App\Models\Warehouse::where('code', 'UTAMA')->value('id');
        foreach (['quantity', 'reference', 'notes'] as $field) {
            if ($this->exists($field) && is_scalar($this->input($field))) {
                $values[$field] = trim((string) $this->input($field));
            }
        }
        $this->merge($values);
    }

    public function messages(): array
    {
        return [...parent::messages(),
            'quantity.regex' => 'Jumlah harus angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.'];
    }
}
