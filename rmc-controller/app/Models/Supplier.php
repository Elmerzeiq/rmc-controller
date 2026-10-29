<?php
namespace App\Models;
class Supplier extends DomainModel {
 protected $table = 'suppliers';
 protected $fillable = ['supplier_code','supplier_name','contact','address','is_active'];
 protected function casts(): array { return ['is_active'=>'boolean']; }
 public function bomItems() { return $this->hasMany(BomItem::class); }public function calculationInputs() { return $this->hasMany(CalculationInput::class); }
}

