<?php
namespace App\Models;
class BomItem extends DomainModel {
 protected $table = 'bom_items';
 protected $fillable = ['import_batch_id','planning_cycle_id','part_fg_id','material_id','supplier_id','unit_id','no','div','customer','model_name','model_code','part_no_fg','part_no_fg_erp','validasi_so','source','supplier_raw','status','category','part_no_erp','part_no_old','snp','use','rasio_ng','unit_raw','raw_values','is_active','is_current'];
 protected function casts(): array { return ['snp'=>'decimal:6','use'=>'decimal:6','rasio_ng'=>'decimal:6','raw_values'=>'array','is_active'=>'boolean','is_current'=>'boolean']; }
 public function scopeCurrentMaster(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder { return $query->where('is_current',true)->where('is_active',true); }
 public function batch() { return $this->belongsTo(ImportBatch::class, 'import_batch_id'); }public function cycle() { return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id'); }public function partFg() { return $this->belongsTo(PartFg::class); }public function material() { return $this->belongsTo(Material::class); }public function supplier() { return $this->belongsTo(Supplier::class); }public function unit() { return $this->belongsTo(Unit::class); }public function periodValues() { return $this->hasMany(BomPeriodValue::class); }
}

