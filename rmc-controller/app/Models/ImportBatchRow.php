<?php

namespace App\Models;

class ImportBatchRow extends DomainModel
{
    protected $table = 'import_batch_rows';

    protected $fillable = [
        'import_batch_id',
        'line_number',
        'status',
        'raw_values',
        'normalized_values',
        'errors',
        'warnings',
        'differences',
    ];

    protected function casts(): array
    {
        return [
            'raw_values' => 'array',
            'normalized_values' => 'array',
            'errors' => 'array',
            'warnings' => 'array',
            'differences' => 'array',
        ];
    }

    public function batch()
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}
