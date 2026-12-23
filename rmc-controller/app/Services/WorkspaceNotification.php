<?php

namespace App\Services;

use Illuminate\Notifications\Notification;

class WorkspaceNotification extends Notification
{
    // Preserve the stored type so existing notifications remain visible after moving this class.
    public const DATABASE_TYPE = 'App\\Notifications\\WorkspaceNotification';

    public function databaseType(object $notifiable): string
    {
        return self::DATABASE_TYPE;
    }

    public static function formatQuantity(string $value, bool $signed = false): string
    {
        $value = bcadd($value, '0', 6);
        $direction = bccomp($value, '0', 6);
        [$whole, $fraction] = array_pad(explode('.', ltrim($value, '-'), 2), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $fraction = rtrim($fraction, '0');
        $sign = $direction < 0 ? '-' : ($signed && $direction > 0 ? '+' : '');

        return $sign.$whole.($fraction === '' ? '' : '.'.$fraction);
    }

    public static function soChangeDetails(array $change): array
    {
        $context = [];
        foreach (['customer_code' => 'Customer', 'destination' => 'Tujuan', 'part_no' => 'Part', 'model_code' => 'Model'] as $field => $label) {
            if (($change[$field] ?? null) !== null && $change[$field] !== '') {
                $context[] = $label.' '.$change[$field];
            }
        }

        return [
            'erp_no' => $change['erp_no'], 'context' => implode(' | ', $context),
            'status' => match ($change['status']) {
                'added' => 'Ditambah', 'removed' => 'Dihapus', default => 'Diubah',
            },
            'quantity_before' => self::formatQuantity($change['quantity_before']),
            'quantity_after' => self::formatQuantity($change['quantity_after']),
            'difference' => self::formatQuantity($change['difference'], true),
            'direction' => bccomp($change['difference'], '0', 6),
            'changed_fields' => implode(', ', $change['changed_fields'] ?? []),
        ];
    }

    public static function a3Change(array $change): array
    {
        $before = $change['before'] ?? null;
        $after = $change['after'] ?? null;
        $change['difference'] = ! in_array($change['field'] ?? '', ['alamat material', 'Hari libur'], true) &&
            is_numeric($before) && is_numeric($after)
            ? bcsub((string) $after, (string) $before, 6)
            : null;

        return $change;
    }

    public static function a3ChangeDetails(array $change, bool $wholeNumbers = false): array
    {
        $difference = $change['difference'] ?? null;
        $quantityChange = $difference !== null;
        $format = static fn (string $value, bool $signed = false): string => $wholeNumbers
            ? self::formatUse($value, $signed) : self::formatQuantity($value, $signed);

        return [
            'part_no_erp' => $change['part_no_erp'] ?? null,
            'source' => $change['source'] ?? null,
            'unit' => $change['unit'] ?? null,
            'date' => $change['date'] ?? null,
            'field' => $change['field'] ?? 'Data A3',
            'before' => $quantityChange ? $format((string) $change['before']) : ($change['before'] ?? '—'),
            'after' => $quantityChange ? $format((string) $change['after']) : ($change['after'] ?? '—'),
            'difference' => $quantityChange ? $format((string) $difference, true) : null,
            'direction' => $quantityChange ? bccomp((string) $difference, '0', 6) : 0,
            'quantity_change' => $quantityChange,
        ];
    }

    public static function formatUse(?string $value, bool $signed = false): string
    {
        if ($value === null) {
            return 'Belum tersedia';
        }
        $rounded = bcadd(bcadd($value, str_starts_with($value, '-') ? '-0.5' : '0.5', 6), '0', 0);

        return self::formatQuantity($rounded, $signed);
    }

    public static function presentation(array $data): array
    {
        if (($data['kind'] ?? '') === 'calculation.changed') {
            foreach ($data['cards'] ?? [] as $index => $card) {
                if (($card['label'] ?? '') !== 'USE' || ! array_key_exists('forecast', $data['after'] ?? [])) {
                    continue;
                }
                $unit = $data['after']['unit'] ?? null;
                $data['cards'][$index]['value'] = self::formatUse($data['before']['forecast'] ?? null).' → '.
                    self::formatUse($data['after']['forecast']).($unit ? ' '.$unit : '');
            }

            return $data;
        }        if (! str_starts_with($data['kind'] ?? '', 'a3.')) {
            return $data;
        }
        $cards = [];
        $quantity = static fn ($value, $unit = null) => $value === null
            ? 'Belum diatur' : self::formatUse((string) $value).($unit ? ' '.$unit : '');
        $kind = $data['kind'];
        $thresholdKind = in_array($kind, ['a3.minimum', 'a3.maximum'], true);
        $recovered = $thresholdKind && ($data['alert_status'] ?? null) === 'recovered';
        $title = match ($kind) {
            'a3.minimum' => $recovered ? 'MIN - Sudah pulih' : 'Peringatan MIN',
            'a3.maximum' => $recovered ? 'MAX - Sudah normal' : 'Peringatan MAX',
            'a3.plan_use.overuse' => 'Pemakaian melebihi batas',
            'a3.plan_use.missing_out' => 'Actual Out tidak digunakan',
            default => 'Perubahan A3',
        };
        if ($kind === 'a3.plan_use.missing_out' && ! empty($data['daily_summary'])) {
            return array_replace($data, [
                'cards' => array_map(static fn ($material) => [
                    'part' => $material['part_no_erp'],
                    'label' => 'Actual Out',
                    'value' => $quantity($material['actual_out'], $material['unit']),
                    'context' => $data['date'],
                    'metrics' => [['label' => 'Plan Use', 'value' => $quantity($material['plan_use'], $material['unit'])]],
                ], $data['missing_materials'] ?? []),
                'changes' => [],
            ]);
        }
        if ($kind === 'a3.changed' && ! empty($data['import_summary'])) {
            return array_replace($data, ['cards' => []]);
        }
        if ($kind === 'a3.changed') {
            $labels = [
                'Schedule Receipt' => 'Schedule Receipt', 'Schedule Receipt diubah' => 'Schedule Receipt',
                'Actual Receipt' => 'Actual Receipt', 'Actual Receipt diubah' => 'Actual Receipt',
                'Actual Out' => 'Actual Out', 'Actual Out diubah' => 'Actual Out',
                'Transfer In' => 'Transfer In', 'Transfer Out' => 'Transfer Out',
                'Transfer Out ke Transfer In' => 'Transfer Out / Transfer In',
                'On Hand Stock' => 'On Hand Stock', 'Hari libur' => 'Hari libur',
            ];
            foreach ($data['changes'] ?? [] as $change) {
                $label = $labels[$change['field'] ?? ''] ?? null;
                if ($label === null) {
                    continue;
                }
                $cards[] = [
                    'part' => $change['part_no_erp'] ?? '-', 'label' => $label,
                    'context' => implode(' · ', array_filter([$change['source'] ?? null, $change['date'] ?? null])),
                    'value' => ($change['field'] ?? '') === 'Hari libur'
                        ? ($change['after'] ?? '—')
                        : $quantity($change['after'] ?? null, $change['unit'] ?? null),
                    'metrics' => [],
                ];
            }
            foreach ($cards as $index => &$card) {
                // Match only supported changes; old unrelated fields are skipped above.
                $supported = array_values(array_filter($data['changes'] ?? [],
                    static fn ($change) => isset($labels[$change['field'] ?? ''])));
                $change = $supported[$index];
                if (! empty($change['warehouse'])) {
                    $card['context'] = $change['warehouse'].' · '.$card['context'];
                }
                if ($card['label'] !== 'Actual Out' && array_key_exists('stock_before', $change) && $card['label'] !== 'Schedule Receipt') {
                    $card['metrics'][] = ['label' => 'On Hand sebelum', 'value' => $quantity($change['stock_before'], $change['unit'] ?? null)];
                }
                if (array_key_exists('stock_after', $change) && $card['label'] !== 'Schedule Receipt') {
                    $card['metrics'][] = ['label' => $card['label'] === 'Actual Out' ? 'Sisa On Hand' : 'On Hand sesudah',
                        'value' => $quantity($change['stock_after'], $change['unit'] ?? null)];
                }
            }
            unset($card);
            if ($cards) {
                $labels = array_unique(array_column($cards, 'label'));
                $title = count($labels) === 1 ? reset($labels) : 'Perubahan A3';
            }
        } else {
            $cards[] = [
                'part' => $data['part_no_erp'] ?? '-',
                'label' => $thresholdKind ? 'On Hand Stock' : 'Actual Out',
                'context' => implode(' | ', array_filter([$data['warehouse'] ?? null, $data['date'] ?? null])),
                'value' => $quantity($thresholdKind ? ($data['stock'] ?? null) : ($data['actual_out'] ?? null), $data['unit'] ?? null),
                'metrics' => $thresholdKind ? [[
                    'label' => $kind === 'a3.minimum' ? 'Batas MIN' : 'Batas MAX',
                    'value' => $quantity($data[$kind === 'a3.minimum' ? 'minimum' : 'maximum'] ?? null, $data['unit'] ?? null),
                ]] : [],
            ];
            if ($kind === 'a3.plan_use.overuse') {
                $cards[0]['context'] .= ' · Plan Use '.(self::formatUse(isset($data['plan_use']) ? (string) $data['plan_use'] : null).(! empty($data['unit']) ? ' '.$data['unit'] : '')).
                    ' · Batas '.(self::formatUse(isset($data['limit']) ? (string) $data['limit'] : null).(! empty($data['unit']) ? ' '.$data['unit'] : ''));
            }
        }
        // Stock-only alerts created before the new presentation retain their saved balance.
        if (! $cards && empty($data['changes'])) {
            $cards[] = ['part' => $data['part_no_erp'] ?? $data['title'] ?? '-',
                'label' => 'On Hand Stock', 'context' => implode(' | ', array_filter([$data['warehouse'] ?? null, $data['date'] ?? null])),
                'value' => array_key_exists('stock', $data) ? $quantity($data['stock'], $data['unit'] ?? null)
                    : preg_replace('/^On Hand Stock:\s*/', '', $data['message'] ?? '')];
            $title = 'On Hand Stock';
        }

        return array_replace($data, [
            'title' => $title,
            'severity' => $recovered ? 'success' : ($data['severity'] ?? 'info'),
            'message' => $thresholdKind
                ? ($kind === 'a3.minimum'
                    ? ($recovered ? 'Stok sudah pulih di atas batas MIN.' : 'Stok sudah mencapai atau berada di bawah batas MIN.')
                    : ($recovered ? 'Stok sudah kembali di bawah batas MAX.' : 'Stok sudah mencapai atau melebihi batas MAX.'))
                : ($cards ? '' : 'Tidak ada rincian penerimaan, transfer, atau stok.'),
            'cards' => $cards, 'changes' => [],
        ]);
    }

    public static function dismissalHash(array $data): ?string
    {
        if (! in_array($data['kind'] ?? '', ['a3.minimum', 'a3.maximum', 'a3.plan_use.overuse', 'a3.plan_use.missing_out'], true)) {
            return null;
        }
        if (empty($data['material_key']) || empty($data['date'])) {
            return null;
        }

        $identity = [$data['kind'], $data['material_key'], $data['date']];
        if (isset($data['warehouse_id'])) {
            $identity[] = (int) $data['warehouse_id'];
        }

        if (in_array($data['kind'] ?? '', ['a3.minimum', 'a3.maximum'], true) && isset($data['alert_key'])) {
            $identity[] = $data['alert_key'];
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    public function __construct(private array $data) {}

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
