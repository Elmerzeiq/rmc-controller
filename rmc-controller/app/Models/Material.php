<?php
namespace App\Models;
class Material extends DomainModel {
 protected $table = 'materials';
 protected $fillable = ['part_no_erp','part_no_old','category','status','snp','unit_id','unit_raw','is_active'];
 protected function casts(): array { return ['snp'=>'decimal:6','is_active'=>'boolean']; }
 public function unit() { return $this->belongsTo(Unit::class); }public function bomItems() { return $this->hasMany(BomItem::class); }public function calculationInputs() { return $this->hasMany(CalculationInput::class); }public function stocks() { return $this->hasMany(WarehouseStock::class); }
}

