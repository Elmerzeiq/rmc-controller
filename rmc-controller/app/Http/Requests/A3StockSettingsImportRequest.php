<?php

namespace App\Http\Requests;

class A3StockSettingsImportRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('a3.manage') &&
            ($this->route('kind') !== 'overuse' || $this->user()?->can('admin'));
    }

    public function rules(): array
    {
        return [
            'period' => ['required', 'integer', 'exists:planning_periods,id'],
            'source' => ['sometimes', 'nullable', 'string', 'in:LOCAL,IMPORT'],
            'warehouse_id' => [$this->route('kind') === 'beginning' ? 'required' : 'nullable', 'integer', 'exists:warehouses,id'],
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'extensions:xlsx,xls', 'max:'.config('rmc.upload_max_kb')],
        ];
    }

    protected function prepareForValidation(): void
    {
        if ($this->route('kind') === 'beginning') {
            $this->merge(['warehouse_id' => $this->input('warehouse_id') ?? $this->user()?->warehouseScopeId()]);
        }
    }
}
