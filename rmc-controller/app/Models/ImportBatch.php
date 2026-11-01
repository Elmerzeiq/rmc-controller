<?php

namespace App\Models;

class ImportBatch extends DomainModel
{
    protected $table = 'import_batches';

    protected $fillable = [
        'planning_cycle_id',
        'user_id',
        'type',
        'mode',
        'status',
        'base_month',
        'end_month',
        'cycle_name',
        'filename',
        'stored_path',
        'file_hash',
        'cycle_revision',
        'bom_revision',
        'headers',
        'header_mapping',
        'summary',
        'total_rows',
        'valid_rows',
        'failed_rows',
        'committed_at',
        'failure_message',
    ];

    protected function casts(): array
    {
        return [
            'base_month' => 'date:Y-m-d',
            'end_month' => 'date:Y-m-d',
            'headers' => 'array',
            'header_mapping' => 'array',
            'summary' => 'array',
            'committed_at' => 'datetime',
        ];
    }

    public function cycle()
    {
        return $this->belongsTo(PlanningCycle::class, 'planning_cycle_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function rows()
    {
        return $this->hasMany(ImportBatchRow::class);
    }

    public function salesOrderRows()
    {
        return $this->hasMany(SalesOrderRow::class);
    }

    public function bomMasters()
    {
        return $this->hasMany(BomMaster::class);
    }
}
