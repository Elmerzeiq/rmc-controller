<?php

namespace App\Http\Requests;

use App\Models\StockMovement;
use Illuminate\Validation\Rule;

class StockTransactionRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        if ($this->routeIs('stock-transactions.opening.*')) {
            $rules = [
                'opening_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'opening_stock' => ['required', 'string', 'numeric', 'min:0', 'regex:/^\d{1,14}(\.\d{1,6})?$/D'],
                'opening_reference' => ['nullable', 'string', 'max:100'],
                'opening_notes' => ['nullable', 'string', 'max:1000'],
            ];

            return $this->routeIs('stock-transactions.opening.store')
                ? [...$rules, 'material_key' => ['required', 'regex:/^[a-f0-9]{64}$/D'], 'planning_revision' => ['required', 'integer', 'min:0']]
                : [...$rules, 'revision' => ['required', 'integer', 'min:0']];
        }
        $rules = [
            'revision' => ['required', 'integer', 'min:0'],
            'transaction_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'type' => ['required', Rule::in(array_keys(StockMovement::TYPES))],
            'quantity' => ['required', 'string', 'numeric', 'regex:/^\d{1,14}(\.\d{1,6})?$/D', 'gt:0'],
            'reference' => ['nullable', 'string', 'max:100'],
            'notes' => [Rule::requiredIf(in_array($this->input('type'), ['ADJUST_IN', 'ADJUST_OUT'], true)), 'nullable', 'string', 'max:1000'],
        ];

        return $this->routeIs('stock-transactions.store')
            ? [...$rules, 'stock_account_id' => ['required', 'integer', 'exists:stock_accounts,id'], 'entry_key' => ['required', 'uuid']]
            : $rules;
    }

    protected function prepareForValidation(): void
    {
        $values = [];
        foreach (['opening_stock', 'quantity'] as $field) {
            if (is_scalar($this->input($field))) {
                $values[$field] = str_replace(',', '.', trim((string) $this->input($field)));
            }
        }
        foreach (['opening_reference', 'opening_notes', 'reference', 'notes'] as $field) {
            if (is_scalar($this->input($field))) {
                $value = trim((string) $this->input($field));
                $values[$field] = $value === '' ? null : $value;
            }
        }
        $this->merge($values);
    }

    public function attributes(): array
    {
        return ['opening_date' => 'tanggal saldo awal', 'opening_stock' => 'saldo awal', 'transaction_date' => 'tanggal transaksi',
            'quantity' => 'jumlah', 'notes' => 'keterangan penyesuaian', 'material_key' => 'material'];
    }

    public function messages(): array
    {
        return [...parent::messages(), '*.regex' => ':attribute harus angka tanpa pemisah ribuan, maksimal 6 desimal.',
            '*.before_or_equal' => ':attribute tidak boleh melewati hari ini.', 'quantity.gt' => 'Jumlah transaksi harus lebih dari nol.'];
    }
}
