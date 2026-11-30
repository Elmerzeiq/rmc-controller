<?php

namespace App\Services;

use App\Models\Warehouse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WarehouseManagementService
{
    public function save(array $data, ?Warehouse $warehouse = null): Warehouse
    {
        return DB::transaction(function () use ($data, $warehouse) {
            $warehouse = $warehouse ? Warehouse::lockForUpdate()->findOrFail($warehouse->id) : new Warehouse;
            $before = $warehouse->exists ? $warehouse->toArray() : null;
            if (! $data['is_active'] && $warehouse->exists && $warehouse->users()->where('is_active', true)->exists()) {
                throw ValidationException::withMessages([
                    'is_active' => 'Gudang masih ditugaskan kepada pengguna aktif.',
                ]);
            }
            $warehouse->fill($data)->save();
            app(AuditLogService::class)->record(
                $before ? 'warehouse.update' : 'warehouse.create',
                $warehouse,
                $before,
                $warehouse->toArray(),
            );

            return $warehouse;
        }, 3);
    }

    public function delete(Warehouse $warehouse): void
    {
        DB::transaction(function () use ($warehouse) {
            $warehouse = Warehouse::lockForUpdate()->findOrFail($warehouse->id);
            if ($warehouse->users()->exists() || $warehouse->stocks()->exists()) {
                throw ValidationException::withMessages([
                    'warehouse' => 'Gudang sudah digunakan oleh pengguna atau riwayat A3 dan tidak dapat dihapus.',
                ]);
            }
            $before = $warehouse->toArray();
            $warehouse->delete();
            app(AuditLogService::class)->record('warehouse.delete', $warehouse, $before, null);
        }, 3);
    }
}
