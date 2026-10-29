<?php
namespace App\Models;
class BomPeriodValue extends DomainModel {
 protected $table = 'bom_period_values';
 protected $fillable = ['bom_item_id','planning_period_id','forecast_fg','material_requirement','superseded_at'];
 protected function casts(): array { return ['forecast_fg'=>'decimal:6','material_requirement'=>'decimal:6','superseded_at'=>'datetime']; }
 public function item() { return $this->belongsTo(BomItem::class, 'bom_item_id'); }public function period() { return $this->belongsTo(PlanningPeriod::class, 'planning_period_id'); }
}

