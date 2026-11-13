<?php

namespace App\Http\Requests;

class A3OutImportRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'source' => ['sometimes', 'nullable', 'string', 'in:LOCAL,IMPORT'],
            'file' => ['required', 'file', 'mimes:xlsx,xls', 'extensions:xlsx,xls', 'max:'.config('rmc.upload_max_kb')],
        ];
    }
}
