<?php
namespace App\Models;
class Warehouse extends DomainModel {
 protected $table = 'warehouses';
 protected $fillable = ['warehouse_code','warehouse_name','is_active'];
 protected function casts(): array { return ['is_active'=>'boolean']; }
 public function stocks() { return $this->hasMany(WarehouseStock::class); }
}

