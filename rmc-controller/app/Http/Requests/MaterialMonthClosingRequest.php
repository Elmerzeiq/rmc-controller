<?php

namespace App\Http\Requests;

class MaterialMonthClosingRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('import.manage');
    }

    public function rules(): array
    {
        return [
            'period' => ['required', 'integer', 'exists:planning_periods,id'],
            'source' => ['required', 'string', 'in:IMPORT,LOCAL'],
            'token' => ['required', 'string', 'max:4096'],
            'reason' => ['required', 'string', 'max:1000'],
            'confirmed' => ['accepted'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('reason'))) {
            $this->merge(['reason' => trim($this->input('reason'))]);
        }
    }
}
