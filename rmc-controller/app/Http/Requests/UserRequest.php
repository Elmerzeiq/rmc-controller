<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use App\Models\Role;

class UserRequest extends BaseRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('Admin');
    }

    public function rules(): array
    {
        $user = $this->route('user');

        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user?->id)],
            'password' => [$user ? 'nullable' : 'required', 'confirmed', Password::min(12)->mixedCase()->numbers()],
            'is_active' => ['required', 'boolean'],
            'roles' => ['required', 'array', 'min:1'],
            'roles.*' => ['required', 'integer', 'distinct', 'exists:roles,id'],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('is_active', true)],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $warehouseRole = Role::where('name', 'Warehouse')->value('id');
            $hasWarehouseRole = in_array((int) $warehouseRole, array_map('intval', $this->input('roles', [])), true);
            if ($hasWarehouseRole && ! $this->filled('warehouse_id')) {
                $validator->errors()->add('warehouse_id', 'Pengguna dengan role Warehouse wajib memiliki gudang.');
            }
        });
    }
}
