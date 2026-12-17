<?php

namespace App\Http\Requests;

class A3WarehouseTransferRequest extends A3RevisionRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'line_id' => ['required', 'integer', 'exists:a3_report_lines,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'from_warehouse_id' => ['required', 'integer', 'exists:warehouses,id', 'different:to_warehouse_id'],
            'to_warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'quantity' => ['required', 'string', 'regex:/^\d{1,14}$/D'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['quantity', 'reference', 'notes'] as $field) {
            if ($this->exists($field) && is_scalar($this->input($field))) {
                $this->merge([$field => trim((string) $this->input($field))]);
            }
        }
    }

    public function messages(): array
    {
        return [...parent::messages(),
            'quantity.regex' => 'Jumlah transfer harus berupa bilangan bulat tidak negatif, maksimal 14 digit.'];
    }
}
