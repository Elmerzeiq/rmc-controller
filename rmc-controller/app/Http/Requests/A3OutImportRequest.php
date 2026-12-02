<?php

namespace App\Http\Requests;

class A3OutImportRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('a3.manage');
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'source' => ['sometimes', 'nullable', 'string', 'in:LOCAL,IMPORT'],
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'transaction_type' => ['required', 'in:actual_out,transfer'],
            'to_warehouse_id' => ['exclude_unless:transaction_type,transfer', 'required', 'integer', 'exists:warehouses,id', 'different:warehouse_id'],
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'extensions:xlsx,xls', 'max:'.config('rmc.upload_max_kb')],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'warehouse_id' => $this->input('warehouse_id')
                ?? $this->user()?->warehouseScopeId()
                ?? \App\Models\Warehouse::where('code', 'UTAMA')->value('id'),
            'transaction_type' => $this->input('transaction_type', 'actual_out'),
        ]);
    }
}
