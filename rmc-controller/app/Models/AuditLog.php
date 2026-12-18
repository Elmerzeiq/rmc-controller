<?php

namespace App\Models;

class AuditLog extends DomainModel
{
    protected $table = 'audit_logs';

    protected $fillable = ['user_id', 'action', 'entity_type', 'entity_id', 'before', 'after', 'ip_address'];

    protected function casts(): array
    {
        return ['before' => 'array', 'after' => 'array'];
    }

    public function getActivityIdAttribute(): ?string
    {
        return $this->after['_audit_activity_id'] ?? null;
    }

    public function getAuditAfterAttribute(): ?array
    {
        if ($this->after === null || ($this->after['_audit_after_null'] ?? false)) {
            return null;
        }

        return array_diff_key($this->after, array_flip(['_audit_activity_id', '_audit_after_null']));
    }
    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
