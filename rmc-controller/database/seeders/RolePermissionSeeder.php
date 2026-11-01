<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

class RolePermissionSeeder extends Seeder
{
    public function run(): void
    {
        $labels = Permission::LABELS;
        foreach ($labels as $key => $label) {
            Permission::firstOrCreate(['name' => $key], ['label' => $label]);
        }
        $view = array_keys(
            array_filter(
                $labels,
                fn ($v, $k) => str_ends_with($k, '.view') && $k !== 'audit.view',
                ARRAY_FILTER_USE_BOTH,
            ),
        );
        foreach (
            [
                'Admin' => array_keys($labels),
                'Staff RMC' => array_keys(
                    array_filter($labels, fn ($v, $k) => $k !== 'audit.view', ARRAY_FILTER_USE_BOTH),
                ),
                'Viewer' => $view,
            ] as $name => $permissions
        ) {
            $role = Role::firstOrCreate(['name' => $name], ['is_system' => true]);
            // Preserve deliberate permission edits after the initial seed.
            if (! $role->permissions()->exists()) {
                $role->permissions()->sync(Permission::whereIn('name', $permissions)->pluck('id'));
            }
        }
    }
}
