<?php
namespace App\Models;
class CalculationInput extends DomainModel {
 protected $table = 'calculation_inputs';
 protected $fillable = ['planning_cycle_id','planning_period_id','material_id','source','supplier_id','initial_po_before','po','add','updated_by'];
 protected function casts(): array { return ['initial_po_before'=>'decimal:6','po'=>'decimal:6','add'=>'decimal:6']; }
 public function cycle() { return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id'); }public function period() { return $this->belongsTo(PlanningPeriod::class, 'planning_period_id'); }public function material() { return $this->belongsTo(Material::class); }public function supplier() { return $this->belongsTo(Supplier::class); }public function updater() { return $this->belongsTo(User::class, 'updated_by'); }
}

