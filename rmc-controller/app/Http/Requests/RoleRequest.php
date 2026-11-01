<?php

namespace App\Http\Requests;

use App\Models\Permission;
use Illuminate\Validation\Rule;

class RoleRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('Admin');
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:100',
                Rule::unique('roles', 'name')->ignore($this->route('role')?->id),
            ],
            'permissions' => ['required', 'array', 'min:1'],
            'permissions.*' => [
                'integer',
                'distinct',
                Rule::exists('permissions', 'id')->whereIn('name', array_keys(Permission::LABELS)),
            ],
        ];
    }
}
