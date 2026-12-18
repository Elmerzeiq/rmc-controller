<?php

namespace App\Http\Requests;

use App\Services\ExcelHeaderMapper;
use App\Services\ImportValidationService;
use Illuminate\Validation\Rule;

class SalesOrderRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        $rules = [
            'sales_order_id' => ['nullable', 'integer', 'exists:sales_order_rows,id'],
            'revision' => ['required', 'integer', 'min:0'],
            'mode' => ['required', Rule::in(['upsert', 'continue', 'revise'])],
            'base_month' => ['required', 'date_format:Y-m'],
            'end_month' => ['required', 'date_format:Y-m', 'after_or_equal:base_month'],
            'quantities' => ['present', 'array', 'max:120'],
            'quantities.*' => ['required', 'numeric', 'min:0', 'max:999999999999', 'regex:/^\d+(?:\.0+)?$/D'],
        ];
        foreach (ExcelHeaderMapper::SO as $field) {
            $rules[$field] = ['required', 'string', 'max:255'];
        }

        return $rules;
    }

    public function messages(): array
    {
        return ['quantities.*.regex' => 'Qty bulanan harus berupa bilangan bulat tidak negatif.'];
    }
    public function attributes(): array
    {
        return [...array_flip(ExcelHeaderMapper::SO), 'quantities' => 'Qty bulanan', 'quantities.*' => 'Qty bulanan'];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['mode' => $this->input('mode', 'upsert'), 'end_month' => $this->input('end_month') ?: $this->input('base_month')]);
        if (is_array($quantities = ($this->input('quantities') ?? []))) {
            foreach ($quantities as $month => $quantity) {
                $quantities[$month] = app(ImportValidationService::class)->normalizeSoQuantity($quantity);
            }
            $this->merge(['quantities' => $quantities]);
        }
    }
}
