<?php

namespace App\Services;

use App\Models\PlanningState;
use Illuminate\Support\Facades\DB;

class PlanningLockService
{
    private static int $depth = 0;
    // Serialize writes to masters with imports; use a named MySQL lock for shared masters.
    public function masters(callable $callback): mixed
    {
        $db = DB::connection();
        $locked = (int) $db->selectOne("SELECT GET_LOCK('rmc_master_write', 15) AS acquired")->acquired === 1;
        abort_unless($locked, 409, 'Data sedang diproses pengguna lain. Silakan ulangi.');
        $outermost = self::$depth++ === 0;
        try {
            $monitor = $outermost && (app()->runningInConsole() || ! request()->isMethodSafe());
            if (! $monitor) {
                return $callback();
            }

            return DB::transaction(function () use ($callback) {
                PlanningState::whereKey(1)->lockForUpdate()->firstOrFail();
                $notifications = app(WorkspaceNotificationService::class);
                $before = $notifications->calculationSnapshot();
                $result = $callback();
                $notifications->calculationChanged($before, $notifications->calculationSnapshot());

                return $result;
            });
        } finally {
            self::$depth--;
            $db->selectOne("SELECT RELEASE_LOCK('rmc_master_write')");
        }
    }

    public function invalidateAll(): void
    {
        PlanningState::query()->increment('revision');
    }
}
