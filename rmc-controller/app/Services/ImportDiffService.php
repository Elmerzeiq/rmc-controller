<?php

namespace App\Services;

use App\Models\SalesOrderQuantity;
use Illuminate\Validation\ValidationException;

class ImportDiffService
{
    public const SO_IDENTITY = ['customer_code', 'destination', 'erp_no', 'part_no', 'model_code'];

    public function identity(string $type, array $values): string
    {
        $keys = match ($type) {
            'SO' => self::SO_IDENTITY,
            'BOM' => ['part_no_fg_erp', 'part_no_erp', 'source', 'supplier_raw'],
            default => throw ValidationException::withMessages([
                'import' => 'Jenis import yang tersedia hanya SO dan BOM.',
            ]),
        };

        return hash('sha256', json_encode(array_map(fn ($k) => $values[$k] ?? null, $keys), JSON_UNESCAPED_UNICODE));
    }

    public function existing(string $type, int $cycle, array $months): array
    {
        if ($type !== 'SO') {
            throw ValidationException::withMessages(['import' => 'Perbandingan bulanan hanya tersedia untuk SO.']);
        }
        $items = SalesOrderQuantity::current()
            ->with(['row', 'period'])
            ->whereHas('row', fn ($q) => $q->where('planning_cycle_id', $cycle))
            ->whereHas('period', fn ($q) => $q->whereIn('month', $months))
            ->get();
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
