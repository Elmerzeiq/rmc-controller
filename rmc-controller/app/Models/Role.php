<?php

namespace App\Models;

class Role extends DomainModel
{
    protected $table = 'roles';

    protected $fillable = ['name', 'is_system'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean'];
    }

    public static function systemPermissions(string $name): ?array
    {
        return match ($name) {
            'Admin' => array_keys(Permission::LABELS),
            'Warehouse' => ['a3.view', 'a3.manage'],
            'Viewer' => array_values(array_filter(array_keys(Permission::LABELS), fn ($key) => str_ends_with($key, '.view'))),
            default => null,
        };
    }

    public function permissions()
    {
        return $this->belongsToMany(Permission::class);
    }

    public function users()
    {
        return $this->belongsToMany(User::class);
    }
}
