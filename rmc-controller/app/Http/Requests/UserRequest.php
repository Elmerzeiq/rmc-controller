<?php

namespace App\Http\Requests;

use App\Models\Role;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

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
            'password' => $user ? ['missing'] : ['required', 'confirmed', Password::min(12)->mixedCase()->numbers()],
            'password_confirmation' => $user ? ['missing'] : ['required', 'string'],
            'is_active' => ['required', 'boolean'],
            'roles' => ['required', 'array', 'size:1'],
            'roles.*' => ['required', 'integer', 'distinct', 'exists:roles,id'],
            'warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')->where('is_active', true)],
        ];
    }

    public function messages(): array
    {
        return [
            'password.missing' => 'Gunakan form reset password pada detail pengguna.',
            'password_confirmation.missing' => 'Gunakan form reset password pada detail pengguna.',
            'roles.required' => 'Pilih satu role untuk akun ini.',
            'roles.array' => 'Pilihan role tidak valid.',
            'roles.size' => 'Setiap akun wajib memiliki tepat satu role.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->has('roles') || $validator->errors()->has('roles.*')) {
                return;
            }
            $warehouseRole = Role::where('name', 'Warehouse')->value('id');
            $hasWarehouseRole = in_array((int) $warehouseRole, array_map('intval', $this->input('roles', [])), true);
            if ($hasWarehouseRole && ! $this->filled('warehouse_id')) {
                $validator->errors()->add('warehouse_id', 'Pengguna dengan role Warehouse wajib memiliki gudang.');
            }
        });
    }
}
