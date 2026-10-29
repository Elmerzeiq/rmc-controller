<?php
namespace App\Models;
class WarehouseStock extends DomainModel {
 protected $table = 'warehouse_stocks';
 protected $fillable = ['planning_cycle_id','planning_period_id','material_id','source','warehouse_id','quantity'];
 protected function casts(): array { return ['quantity'=>'decimal:6']; }
 public function cycle() { return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id'); }public function period() { return $this->belongsTo(PlanningPeriod::class, 'planning_period_id'); }public function material() { return $this->belongsTo(Material::class); }public function warehouse() { return $this->belongsTo(Warehouse::class); }
}

