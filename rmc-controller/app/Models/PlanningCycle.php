<?php
namespace App\Models;
class PlanningCycle extends DomainModel {
 protected $table = 'planning_cycles';
 protected $fillable = ['name','base_month','end_month','is_active','revision','created_by'];
 protected function casts(): array { return ['base_month'=>'date:Y-m-d','end_month'=>'date:Y-m-d','is_active'=>'boolean']; }
 public function periods() { return $this->hasMany(PlanningPeriod::class); }public function importBatches() { return $this->hasMany(ImportBatch::class); }public function bomItems() { return $this->hasMany(BomItem::class); }public function salesOrderRows() { return $this->hasMany(SalesOrderRow::class); }public function calculationRuns() { return $this->hasMany(CalculationRun::class); }public function creator() { return $this->belongsTo(User::class, 'created_by'); }
}

