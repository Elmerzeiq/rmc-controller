<?php

namespace App\Http\Requests;

class A3MaterialSettingsRequest extends A3RevisionRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'line_id' => ['required', 'integer', 'exists:a3_report_lines,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'address' => ['nullable', 'string', 'max:100'],
            'minimum_stock' => ['nullable', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'],
            'maximum_stock' => ['nullable', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'],
            'beginning_stock' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        foreach (['address', 'minimum_stock', 'maximum_stock', 'beginning_stock'] as $field) {
            if ($this->exists($field) && is_scalar($this->input($field))) {
                $value = trim((string) $this->input($field));
                $values[$field] = $value === '' ? null : $value;
            }
        }
        $this->merge($values);
    }

    public function messages(): array
    {
        return [...parent::messages(),
            'minimum_stock.regex' => 'MIN harus angka tidak negatif, maksimal 14 digit dan 6 desimal.',
            'maximum_stock.regex' => 'MAX harus angka tidak negatif, maksimal 14 digit dan 6 desimal.',
            'beginning_stock.regex' => 'Beginning stock harus angka tidak negatif, maksimal 14 digit dan 6 desimal.'];
    }
}
