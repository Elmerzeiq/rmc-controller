<?php

namespace App\Services;

use App\Models\BomStatus;
use Illuminate\Support\Facades\DB;

class BomStatusManagementService
{
    public static function normalize(?string $name): ?string
    {
        return $name === null ? null : mb_strtoupper(trim($name));
    }

    public function options(): array
    {
        return BomStatus::pluck('name')->map(fn ($name) => self::normalize($name))
            ->unique()->sort()->values()->all();
    }

    // The BOM writer holds the master lock and transaction during registration.
    public function register(?string $name): void
    {
        $name = self::normalize($name);
        if ($name === null || $name === '') {
            return;
        }
        $record = BomStatus::whereRaw('UPPER(name) = ?', [$name])->first()
            ?? BomStatus::firstOrCreate(['name' => $name]);
        if ($record->wasRecentlyCreated) {
            $this->audit('create', $record);
        } elseif ($record->name !== $name) {
            $before = $record->toArray();
            $record->update(['name' => $name]);
            $this->audit('update', $record, $before);
        }
    }

    public function save(array $data, ?int $id = null): BomStatus
    {
        return app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($data, $id) {
                $record = $id === null ? new BomStatus : BomStatus::lockForUpdate()->findOrFail($id);
                $before = $record->exists ? $record->toArray() : null;
                $record->fill(['name' => self::normalize($data['name'])])->save();
                $this->audit($before ? 'update' : 'create', $record, $before);

                return $record;
            }, 3),
        );
    }

    public function delete(int $id): void
    {
        app(PlanningLockService::class)->masters(
            fn () => DB::transaction(function () use ($id) {
                $record = BomStatus::lockForUpdate()->findOrFail($id);
                $before = $record->toArray();
                $record->delete();
                $this->audit('delete', $record, $before);
            }, 3),
        );
    }

    private function audit(string $action, BomStatus $record, ?array $before = null): void
    {
        app(AuditLogService::class)->record(
            'bom_status.'.$action,
            $record,
            $before,
            $action === 'delete' ? null : $record->toArray(),
        );
    }
}
