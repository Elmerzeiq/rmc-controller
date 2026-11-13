<?php

namespace App\Http\Requests;

class ImportCalculationLevelImportRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        return [
            'period' => ['required', 'integer', 'exists:planning_periods,id'],
            'through' => ['required', 'integer', 'exists:planning_periods,id'],
            'source' => ['sometimes', 'nullable', 'string', 'in:LOCAL,IMPORT'],
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'extensions:xlsx,xls', 'max:'.config('rmc.upload_max_kb')],
        ];
    }
}
