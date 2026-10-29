<?php
namespace App\Models;
class Unit extends DomainModel {
 protected $table = 'units';
 protected $fillable = ['unit_code','unit_name','is_active'];
 protected function casts(): array { return ['is_active'=>'boolean']; }
 public function materials() { return $this->hasMany(Material::class); }public function bomItems() { return $this->hasMany(BomItem::class); }
}

