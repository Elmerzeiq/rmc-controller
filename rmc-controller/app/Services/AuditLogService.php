<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Str;

class AuditLogService
{
    private static ?string $activityId = null;

    private static ?array $importRecords = null;

    /** Flush before the enclosing import transaction commits, including the final partial batch. */
    public static function bulk(callable $callback): mixed
    {
        if (self::$importRecords !== null) {
            return $callback();
        }
        self::$importRecords = [];
        try {
            $result = $callback();
            self::flushImportRecords();

            return $result;
        } finally {
            self::$importRecords = null;
        }
    }

    private static function flushImportRecords(): void
    {
        if (self::$importRecords) {
            AuditLog::query()->insert(self::$importRecords);
            self::$importRecords = [];
        }
    }

    public static function batch(callable $callback): mixed
    {
        if (self::$activityId !== null) {
            return $callback();
        }
        self::$activityId = (string) Str::uuid();
        try {
            return $callback();
        } finally {
            self::$activityId = null;
        }
    }

    public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
    {
        $clean = fn ($data) => $data === null
            ? null
            : collect($data)->except(['password', 'remember_token', 'token'])->all();
        $activityId = self::$activityId;
        if ($activityId === null && ! app()->runningInConsole()) {
            $activityId = request()->attributes->get('audit_activity_id');
            if ($activityId === null) {
                $activityId = (string) Str::uuid();
                request()->attributes->set('audit_activity_id', $activityId);
            }
        }

        $attributes = [
            'user_id' => auth()->id(),
            'action' => $action,
            'entity_type' => is_object($entity) ? get_class($entity) : $entity,
            'entity_id' => is_object($entity) ? $entity->id : null,
            'before' => $clean($before),
            'after' => array_merge($clean($after) ?? [], [
                '_audit_activity_id' => $activityId ?? (string) Str::uuid(),
                '_audit_after_null' => $after === null,
            ]),
            'ip_address' => app()->runningInConsole() ? null : request()->ip(),
        ];
        if (self::$importRecords !== null) {
            $model = new AuditLog($attributes);
            $model->created_at = $model->freshTimestampString();
            $model->updated_at = $model->created_at;
            self::$importRecords[] = $model->getAttributes();
            if (count(self::$importRecords) >= 500) {
                self::flushImportRecords();
            }

            return $model;
        }

        return AuditLog::create($attributes);
    }
}
