<?php
namespace App\Models;
class CalculationRunItem extends DomainModel {
 protected $table = 'calculation_run_items';
 protected $fillable = ['calculation_run_id','planning_period_id','material_id','supplier_id','po_before_origin','po_before_period_id','values'];
 protected function casts(): array { return ['values'=>'array']; }
 public function run() { return $this->belongsTo(CalculationRun::class, 'calculation_run_id'); }public function period() { return $this->belongsTo(PlanningPeriod::class, 'planning_period_id'); }public function material() { return $this->belongsTo(Material::class); }public function supplier() { return $this->belongsTo(Supplier::class); }public function poBeforePeriod() { return $this->belongsTo(PlanningPeriod::class, 'po_before_period_id'); }
}

