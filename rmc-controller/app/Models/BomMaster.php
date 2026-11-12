<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

class BomMaster extends DomainModel
{
    protected $table = 'bom_master';

    protected $fillable = [
        'div',
        'customer',
        'model_name',
        'model_code',
        'part_no_fg',
        'part_no_fg_erp',
        'validasi_so',
        'source',
        'supplier_raw',
        'status',
        'category',
        'part_no_erp',
        'part_name',
        'specification',
        'ukuran_material',
        'price',
        'part_no_old',
        'snp',
        'use',
        'rasio_ng',
        'unit',
        'import_batch_id',
        'is_current',
        'is_active',
    ];

    public static function formatPrice(?string $price): ?string
    {
        if ($price === null) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', $price, 2), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole);

        return $whole.','.str_pad(rtrim($fraction, '0'), 2, '0');
    }

    public static function formatUse(?string $use): ?string
    {
        if ($use === null) {
            return null;
        }
        [$whole, $fraction] = array_pad(explode('.', $use, 2), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole);
        $fraction = rtrim($fraction, '0');

        return $whole.($fraction === '' ? '' : ','.$fraction);
    }

    protected function casts(): array
    {
        return [
            'snp' => 'decimal:6',
            'use' => 'decimal:6',
            'rasio_ng' => 'decimal:6',
            'price' => 'decimal:6',
            'ukuran_material' => 'integer',
            'is_current' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function scopeCurrentMaster(Builder $query): Builder
    {
        return $query->where('is_current', true)->where('is_active', true);
    }

    public function unitDefinition()
    {
        return $this->belongsTo(Unit::class, 'unit', 'code');
    }

    public function batch()
    {
        return $this->belongsTo(ImportBatch::class, 'import_batch_id');
    }
}
