<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class ImportCommitScope
{
    public static function run(callable $callback): mixed
    {
        return AuditLogService::batch(fn () => app(PlanningLockService::class)->masters(
            fn () => DB::transaction(fn () => app(MaterialMonthClosingGuard::class)->forImport(
                fn () => AuditLogService::bulk(fn () => WorkspaceNotificationService::batchImportChanges($callback)),
            )),
        ));
    }
}
