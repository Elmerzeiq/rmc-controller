<?php
namespace App\Models;
class ForecastMarketing extends DomainModel {
 protected $table = 'forecast_marketing';
 protected $fillable = ['planning_cycle_id','planning_period_id','part_fg_id','import_batch_id','quantity','raw_values','superseded_at'];
 protected function casts(): array { return ['quantity'=>'decimal:6','raw_values'=>'array','superseded_at'=>'datetime']; }
 public function batch() { return $this->belongsTo(ImportBatch::class, 'import_batch_id'); }public function cycle() { return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id'); }public function period() { return $this->belongsTo(PlanningPeriod::class, 'planning_period_id'); }public function partFg() { return $this->belongsTo(PartFg::class); }
}

