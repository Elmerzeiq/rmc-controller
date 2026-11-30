<?php

namespace App\Models;

class Warehouse extends DomainModel
{
    protected $fillable = ['code', 'name', 'address', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    public function stocks()
    {
        return $this->hasMany(A3WarehouseStock::class);
    }
}
