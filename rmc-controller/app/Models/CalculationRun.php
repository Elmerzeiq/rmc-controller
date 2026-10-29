<?php
namespace App\Models;
class CalculationRun extends DomainModel {
 protected $table = 'calculation_runs';
 protected $fillable = ['planning_cycle_id','user_id','source','demand_basis','cycle_revision','warnings','formula_version'];
 protected function casts(): array { return ['warnings'=>'array','formula_version'=>'array']; }
 public function cycle() { return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id'); }public function user() { return $this->belongsTo(User::class); }public function items() { return $this->hasMany(CalculationRunItem::class); }
}

