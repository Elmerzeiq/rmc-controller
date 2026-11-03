<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class UnitRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('master.manage');
    }

    public function rules(): array
    {
        return [
            'code' => [
                'required', 'string', 'max:32', 'regex:/^[A-Z0-9][A-Z0-9._-]*$/D',
                Rule::unique('units', 'code')->ignore($this->route('unit')?->id),
            ],
            'name' => ['required', 'string', 'max:100'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    public function attributes(): array
    {
        return ['code' => 'kode unit', 'name' => 'nama unit', 'is_active' => 'status unit'];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => is_string($this->code) ? strtoupper(trim($this->code)) : $this->code,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
        ]);
    }
}
