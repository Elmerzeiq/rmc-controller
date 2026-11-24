<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            foreach (Permission::LABELS as $key => $label) {
                Permission::updateOrCreate(['name' => $key], ['label' => $label]);
            }

            $legacy = Role::where('name', 'Staff RMC')->where('is_system', true)->first();
            if ($legacy) {
                $warehouse = Role::where('name', 'Warehouse')->first();
                if (! $warehouse) {
                    $legacy->update(['name' => 'Warehouse']);
                } else {
                    foreach ($legacy->users()->get() as $user) {
                        $user->roles()->syncWithoutDetaching([$warehouse->id]);
                    }
                    $legacy->users()->detach();
                    $legacy->permissions()->detach();
                    $legacy->delete();
                }
            }

            foreach (['Admin', 'Warehouse', 'Viewer'] as $name) {
                $role = Role::updateOrCreate(['name' => $name], ['name' => $name, 'is_system' => true]);
                $role->permissions()->sync(Permission::whereIn('name', Role::systemPermissions($name))->pluck('id'));
            }
        });
    }
}
