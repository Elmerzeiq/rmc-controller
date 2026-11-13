<?php

namespace App\Http\Requests;

class A3RevisionRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        return [
            'source' => ['sometimes', 'nullable', 'string', 'in:IMPORT,LOCAL'],
            'revision' => ['required', 'integer', 'min:0'],
            'planning_revision' => ['required', 'integer', 'min:0'],
        ];
    }
}
