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
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $whole);
        $fraction = rtrim($fraction, '0');
        $sign = $direction < 0 ? '-' : ($signed && $direction > 0 ? '+' : '');

        return $sign.$whole.($fraction === '' ? '' : ','.$fraction);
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

    public static function a3ChangeDetails(array $change): array
    {
        $difference = $change['difference'] ?? null;
        $quantityChange = $difference !== null;

        return [
            'part_no_erp' => $change['part_no_erp'] ?? null,
            'source' => $change['source'] ?? null,
            'unit' => $change['unit'] ?? null,
            'date' => $change['date'] ?? null,
            'field' => $change['field'] ?? 'Data A3',
            'before' => $quantityChange ? self::formatQuantity((string) $change['before']) : ($change['before'] ?? '—'),
            'after' => $quantityChange ? self::formatQuantity((string) $change['after']) : ($change['after'] ?? '—'),
            'difference' => $quantityChange ? self::formatQuantity((string) $difference, true) : null,
            'direction' => $quantityChange ? bccomp((string) $difference, '0', 6) : 0,
            'quantity_change' => $quantityChange,
        ];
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
