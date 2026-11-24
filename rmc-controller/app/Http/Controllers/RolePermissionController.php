<?php

namespace App\Http\Controllers;

use App\Http\Requests\RoleRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RolePermissionController extends Controller
{
    public function index()
    {
        $roles = Role::with(['permissions' => fn ($q) => $q->available()])
            ->withCount('users')
            ->orderBy('id')
            ->get();

        return view('users.roles.index', compact('roles'));
    }

    public function create()
    {
        return view('users.roles.form', ['role' => new Role, 'permissions' => Permission::available()->get()]);
    }

    public function edit(Role $role)
    {
        $role->load('permissions');

        return view('users.roles.form', ['role' => $role, 'permissions' => Permission::available()->get()]);
    }

    public function store(RoleRequest $request)
    {
        return $this->save($request);
    }

    public function update(RoleRequest $request, Role $role)
    {
        return $this->save($request, $role);
    }

    private function save(RoleRequest $request, ?Role $role = null)
    {
        DB::transaction(function () use ($request, $role) {
            $data = $request->validated();
            $role = $role ? Role::lockForUpdate()->findOrFail($role->id) : new Role;
            $before = $role->exists ? $role->load('permissions')->toArray() : null;
            if ($role->is_system && $role->name !== $data['name']) {
                throw ValidationException::withMessages(['name' => 'Nama role sistem tidak dapat diubah.']);
            }
            $systemPermissions = Role::systemPermissions($role->name ?? $data['name']);
            if ($role->is_system && $systemPermissions !== null) {
                $expected = Permission::whereIn('name', $systemPermissions)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
                $submitted = collect($data['permissions'])->map(fn ($id) => (int) $id)->sort()->values()->all();
                if ($expected !== $submitted) {
                    throw ValidationException::withMessages(['permissions' => 'Permission role '.$role->name.' mengikuti profil sistem dan tidak dapat diubah.']);
                }
            }
            $role->fill(['name' => $data['name']])->save();
            $role->permissions()->sync($data['permissions']);
            $role->unsetRelation('permissions');
            app(AuditLogService::class)->record(
                $before ? 'role.update' : 'role.create',
                $role,
                $before,
                $role->load('permissions')->toArray(),
            );
        });

        return redirect()->route('roles.index')->with('success', 'Role dan permission berhasil disimpan.');
    }
}
