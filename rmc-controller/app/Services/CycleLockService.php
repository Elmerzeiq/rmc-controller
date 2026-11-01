<?php

namespace App\Services;

use App\Models\PlanningCycle;
use Illuminate\Support\Facades\DB;

class CycleLockService
{
    // Serialize writes to masters with imports; use a named MySQL lock for cross-cycle masters.
    public function masters(callable $callback): mixed
    {
        $db = DB::connection();
        $locked = (int) $db->selectOne("SELECT GET_LOCK('rmc_master_write', 15) AS acquired")->acquired === 1;
        abort_unless($locked, 409, 'Data sedang diproses pengguna lain. Silakan ulangi.');
        try {
            return $callback();
        } finally {
            $db->selectOne("SELECT RELEASE_LOCK('rmc_master_write')");
        }
    }

    public function invalidateAll(): void
    {
        PlanningCycle::query()->increment('revision');
    }
}
