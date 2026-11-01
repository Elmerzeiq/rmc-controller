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

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
