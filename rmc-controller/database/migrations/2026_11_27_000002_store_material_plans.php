<?php

use App\Services\ImportCalculationService;
use App\Services\PlanningLockService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_calculation_inputs', function (Blueprint $table) {
            $table->decimal('plan_quantity', 20, 0)->nullable();
            $table->decimal('plan_target_level', 12, 6)->nullable();
        });

        // Capture existing eligible projections once; closed snapshots remain authoritative.
        app(PlanningLockService::class)->masters(fn () => DB::transaction(
            fn () => app(ImportCalculationService::class)->refreshPlans(),
        ));
    }

    public function down(): void
    {
        Schema::table('import_calculation_inputs', function (Blueprint $table) {
            $table->dropColumn(['plan_quantity', 'plan_target_level']);
        });
    }
};
