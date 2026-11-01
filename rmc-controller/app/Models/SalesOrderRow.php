<?php

namespace App\Models;

class SalesOrderRow extends DomainModel
{
    protected $table = 'sales_order_rows';

    protected $fillable = [
        'import_batch_id',
        'planning_cycle_id',
        'source_line',
        'customer_code',
        'customer_name',
        'destination',
        'model_name',
        'model_code',
        'part_no',
        'erp_no',
        'part_name',
        'status_1',
        'status_2',
        'import',
        'raw_values',
    ];

    protected function casts(): array
    {
        return ['raw_values' => 'array'];
    }

    public function batch()
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }

    public function cycle()
    {
        return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id');
    }

    public function quantities()
    {
        return $this->hasMany(SalesOrderQuantity::class);
    }
}
