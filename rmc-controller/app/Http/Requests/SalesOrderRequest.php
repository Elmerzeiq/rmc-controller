<?php

namespace App\Http\Requests;

use App\Services\ExcelHeaderMapper;
use App\Services\ImportValidationService;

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
            'planning_cycle_id' => ['required', 'integer', 'exists:planning_cycles,id'],
            'revision' => ['required', 'integer', 'min:0'],
            'quantities' => ['required', 'array', 'min:1', 'max:120'],
            'quantities.*' => ['nullable', 'numeric', 'min:0', 'max:999999999999', 'decimal:0,6'],
        ];
        foreach (ExcelHeaderMapper::SO as $field) {
            $rules[$field] = [
                in_array($field, ['customer_code', 'customer_name', 'erp_no'], true) ? 'required' : 'nullable',
                'string',
                'max:255',
            ];
        }

        return $rules;
    }

    public function attributes(): array
    {
        return [
            ...array_flip(ExcelHeaderMapper::SO),
            'planning_cycle_id' => 'Planning cycle',
            'quantities' => 'Qty bulanan',
            'quantities.*' => 'Qty bulanan',
        ];
    }

    protected function prepareForValidation(): void
    {
        $quantities = $this->input('quantities');
        if (is_array($quantities)) {
            foreach ($quantities as $period => $quantity) {
                $quantities[$period] = app(ImportValidationService::class)->normalizeDecimal($quantity, true);
            }
            $this->merge(['quantities' => $quantities]);
        }
    }
}
