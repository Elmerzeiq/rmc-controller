<?php

namespace App\Http\Requests;

class ImportStockRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        return [
            'material_key' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'type' => ['required', 'in:opening,in,out'],
            'transaction_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'quantity' => ['required', 'string', 'regex:/^\d{1,14}([.,]\d{1,6})?$/D'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'revision' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'planning_revision' => ['required', 'integer', 'min:0'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $values = [];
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
            'quantity.regex' => 'Jumlah harus angka tidak negatif, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.',
            'transaction_date.before_or_equal' => 'Transaksi aktual tidak boleh bertanggal di masa depan.',
        ];
    }
}
