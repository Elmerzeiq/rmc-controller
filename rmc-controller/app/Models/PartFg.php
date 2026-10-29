<?php
namespace App\Models;
class PartFg extends DomainModel {
 protected $table = 'part_fgs';
 protected $fillable = ['div','model_name','model_code','part_no_fg','part_no_fg_erp','part_name','raw_values','is_active'];
 protected function casts(): array { return ['raw_values'=>'array','is_active'=>'boolean']; }
 public function salesOrderRows() { return $this->hasMany(SalesOrderRow::class); }public function bomItems() { return $this->hasMany(BomItem::class); }public function forecasts() { return $this->hasMany(ForecastMarketing::class); }
}

