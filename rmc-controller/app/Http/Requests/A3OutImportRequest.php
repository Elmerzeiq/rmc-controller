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
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'extensions:xlsx,xls', 'max:'.config('rmc.upload_max_kb')],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['warehouse_id' => $this->input('warehouse_id')
            ?? $this->user()?->warehouseScopeId()
            ?? \App\Models\Warehouse::where('code', 'UTAMA')->value('id')]);
    }
}
