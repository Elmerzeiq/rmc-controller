<?php

namespace App\Models;

class Permission extends DomainModel
{
    public const LABELS = [
        'dashboard.view' => 'Lihat dashboard',
        'master.view' => 'Lihat master',
        'master.manage' => 'Kelola master',
        'import.view' => 'Lihat data & riwayat impor',
        'import.manage' => 'Preview, revisi & commit impor',
        'audit.view' => 'Lihat audit log',
        'a3.view' => 'Lihat A3 Report',
        'a3.manage' => 'Kelola A3 Report dan import persediaan',
        'users.view' => 'Lihat pengguna',
        'roles.view' => 'Lihat role dan permission',
    ];

    protected $table = 'permissions';

    protected $fillable = ['name', 'label'];

    protected function casts(): array
    {
        return [];
    }

    public function roles()
    {
        return $this->belongsToMany(Role::class);
    }

    public function scopeAvailable($query)
    {
        return $query->whereIn('name', array_keys(self::LABELS));
    }
}
