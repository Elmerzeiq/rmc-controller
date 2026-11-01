<?php

namespace App\Services;

use App\Models\AuditLog;

class AuditLogService
{
    public function record(string $action, object|string $entity, ?array $before = null, ?array $after = null): AuditLog
    {
        $clean = fn ($data) => $data === null
            ? null
            : collect($data)
                ->except(['password', 'remember_token', 'token'])
                ->all();

        return AuditLog::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'entity_type' => is_object($entity) ? get_class($entity) : $entity,
            'entity_id' => is_object($entity) ? $entity->id : null,
            'before' => $clean($before),
            'after' => $clean($after),
            'ip_address' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }
}
