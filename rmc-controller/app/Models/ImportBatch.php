<?php

namespace App\Models;

class ImportBatch extends DomainModel
{
    protected $table = 'import_batches';

    protected $fillable = [
        'user_id',
        'type',
        'mode',
        'status',
        'base_month',
        'end_month',
        'filename',
        'stored_path',
        'file_hash',
        'planning_revision',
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

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function rows()
    {
        return $this->hasMany(ImportBatchRow::class);
    }

    /**
     * Store preview rows in batches, retaining the model's JSON casts.
     * The caller owns the transaction so a failed insert rolls back the batch.
     */
    public function storePreviewRows(array $rows): void
    {
        $timestamp = $this->freshTimestampString();
        foreach (array_chunk($rows, 500) as $chunk) {
            $records = [];
            foreach ($chunk as $values) {
                $row = new ImportBatchRow($values);
                $row->import_batch_id = $this->getKey();
                $row->created_at = $timestamp;
                $row->updated_at = $timestamp;
                $records[] = $row->getAttributes();
            }
            ImportBatchRow::query()->insert($records);
        }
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
