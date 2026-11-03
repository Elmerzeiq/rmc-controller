<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Unit extends DomainModel
{
    protected $fillable = ['code', 'name', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function bomRows(): HasMany
    {
        return $this->hasMany(BomMaster::class, 'unit', 'code');
    }
}
