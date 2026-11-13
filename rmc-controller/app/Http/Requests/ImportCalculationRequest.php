<?php

namespace App\Http\Requests;

class ImportCalculationRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        return [
            'source' => ['sometimes', 'nullable', 'string', 'in:IMPORT,LOCAL'],
            'period' => ['required', 'integer', 'exists:planning_periods,id'],
            'material_key' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'planning_revision' => ['required', 'integer', 'min:0'],
            'opening_stock' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'],
            'target_level' => ['present', 'nullable', 'string', 'regex:/^\d{1,6}([.,]\d{1,6})?$/D'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        foreach (['opening_stock', 'target_level'] as $field) {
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
            'opening_stock.regex' => 'Stok harus angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.',
            'target_level.regex' => 'Target harus angka tidak negatif, maksimal 6 digit dan 6 desimal, tanpa pemisah ribuan.',
            'material_key.regex' => 'Identitas material tidak valid.',
            'revision.regex' => 'Versi data tidak valid. Muat ulang halaman.'];
    }
}
