<?php

namespace App\Services;

use App\Models\SalesOrderQuantity;
use Illuminate\Validation\ValidationException;

class ImportDiffService
{
    public const SO_IDENTITY = ['customer_code', 'destination', 'erp_no', 'part_no', 'model_code'];

    public const BOM_IDENTITY = [
        'div', 'customer', 'model_name', 'model_code', 'part_no_fg', 'part_no_fg_erp', 'source',
        'supplier_raw', 'status', 'category', 'part_no_erp', 'part_name', 'specification',
        'ukuran_material', 'price', 'part_no_old', 'snp', 'use', 'rasio_ng', 'unit',
    ];

    public function identity(string $type, array $values): string
    {
        $keys = match ($type) {
            'SO' => self::SO_IDENTITY,
            'BOM' => self::BOM_IDENTITY,
            default => throw ValidationException::withMessages([
                'import' => 'Jenis import yang tersedia hanya SO dan BOM.',
            ]),
        };

        if ($type === 'BOM') {
            // Supplier capitalization follows its name master, including legacy BOM rows.
            if (isset($values['supplier_raw'])) {
                $values['supplier_raw'] = mb_strtoupper(trim($values['supplier_raw']));
            }
            // Decimal formatting and an empty USE must not create different identities for zero.
            $use = $values['use'] ?? '0';
            $values['use'] = bcadd(str_replace(',', '.', (string) ($use === '' ? '0' : $use)), '0', 14);
        }

        return hash('sha256', json_encode(array_map(fn ($k) => $values[$k] ?? null, $keys), JSON_UNESCAPED_UNICODE));
    }

    public function existing(string $type, array $months): array
    {
        if ($type !== 'SO') {
            throw ValidationException::withMessages(['import' => 'Perbandingan bulanan hanya tersedia untuk SO.']);
        }
        $items = SalesOrderQuantity::current()
            ->with(['row', 'period'])
            ->whereHas('period', fn ($q) => $q->whereIn('month', $months))
            ->lazyById(500);
        $map = [];
        foreach ($items as $item) {
            $row = $item->row->toArray();
            $key = $this->identity($type, $row);
            $month = $item->period->month->format('Y-m-d');
            $map[$key]['identity'] = array_intersect_key(
                $row,
                array_flip([
                    'erp_no',
                    'customer_code',
                    'destination',
                    'part_no_fg_erp',
                    'part_no_erp',
                    'source',
                    'supplier_raw',
                ]),
            );
            $map[$key]['months'][$month] = [
                'quantity' => bcadd($map[$key]['months'][$month]['quantity'] ?? '0', $item->quantity, 6),
            ];
        }

        return $map;
    }
}
