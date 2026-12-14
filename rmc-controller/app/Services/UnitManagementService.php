<?php

namespace App\Services;

use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitManagementService
{
    public static function normalize(?string $code): ?string
    {
        return $code === null ? null : mb_strtoupper(trim($code));
    }

    // The BOM writer holds the master lock and transaction during registration.
    public function register(?string $code): void
    {
        $code = self::normalize($code);
        if ($code === null || $code === '') {
            return;
        }
        $errors = app(BomMasterService::class)->unitErrors($code);
        if ($errors) {
            throw ValidationException::withMessages(['unit' => $errors]);
        }
        $unit = Unit::firstOrCreate(['code' => $code], ['name' => $code, 'is_active' => true]);
        if ($unit->wasRecentlyCreated) {
            app(AuditLogService::class)->record('unit.create', $unit, null, $unit->toArray());
        }
    }

    public function save(array $data, ?Unit $unit = null): Unit
    {
        return app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($data, $unit) {
                $unit = $unit ? Unit::lockForUpdate()->findOrFail($unit->id) : new Unit;
                $before = $unit->exists ? $unit->toArray() : null;
                if ($unit->exists && $unit->code !== $data['code'] && $unit->bomRows()->exists()) {
                    throw ValidationException::withMessages([
                        'code' => 'Kode unit sudah dipakai BOM atau riwayatnya. Tambahkan unit baru untuk kode lain.',
                    ]);
                }
                if (! $data['is_active'] && $unit->exists && $unit->bomRows()->currentMaster()->exists()) {
                    throw ValidationException::withMessages([
                        'is_active' => 'Unit masih dipakai BOM aktif. Ubah unit pada BOM tersebut terlebih dahulu.',
                    ]);
                }
                $unit->fill($data)->save();
                app(BomMasterService::class)->changed();
                app(AuditLogService::class)->record($before ? 'unit.update' : 'unit.create', $unit, $before, $unit->toArray());

                return $unit;
            }, 3),
        );
    }

    public function delete(Unit $unit): void
    {
        app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($unit) {
                $unit = Unit::lockForUpdate()->findOrFail($unit->id);
                if ($unit->bomRows()->exists()) {
                    throw ValidationException::withMessages([
                        'unit' => 'Unit sudah dipakai BOM atau riwayatnya dan tidak dapat dihapus.',
                    ]);
                }
                $before = $unit->toArray();
                $unit->delete();
                app(BomMasterService::class)->changed();
                app(AuditLogService::class)->record('unit.delete', $unit, $before, null);
            }, 3),
        );
    }
}
