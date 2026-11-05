<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class CategoryRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('master.manage');
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100', Rule::unique('categories', 'name')->ignore($this->route('category')?->id)],
        ];
    }

    public function attributes(): array
    {
        return ['name' => 'nama kategori'];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => mb_strtoupper(trim($this->input('name')))]);
        }
    }
}
