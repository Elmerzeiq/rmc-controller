<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class WarehouseRequest extends BaseRequest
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
                Rule::unique('warehouses', 'code')->ignore($this->route('warehouse')?->id),
            ],
            'name' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'is_active' => ['required', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => is_string($this->code) ? strtoupper(trim($this->code)) : $this->code,
            'name' => is_string($this->name) ? trim($this->name) : $this->name,
            'address' => is_string($this->address) ? trim($this->address) ?: null : $this->address,
        ]);
    }
}
