<?php
namespace App\Models;
class Customer extends DomainModel {
 protected $table = 'customers';
 protected $fillable = ['customer_code','customer_name','default_destination','is_active'];
 protected function casts(): array { return ['is_active'=>'boolean']; }
 public function salesOrderRows() { return $this->hasMany(SalesOrderRow::class); }
}

