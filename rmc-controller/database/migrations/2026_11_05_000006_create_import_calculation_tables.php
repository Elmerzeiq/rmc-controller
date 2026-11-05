<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_calculation_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });
        DB::table('import_calculation_state')->insert(['id' => 1, 'revision' => 0, 'created_at' => now(), 'updated_at' => now()]);
        Schema::create('import_calculation_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('target_level', 12, 6);
            $table->timestamps();
        });
        Schema::create('import_calculation_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('planning_period_id')->constrained()->cascadeOnDelete();
            $table->string('material_key', 64);
            $table->string('part_no_erp');
            $table->string('unit', 32)->nullable();
            $table->decimal('opening_stock', 20, 6);
            $table->unique(['planning_period_id', 'material_key'], 'import_calculation_opening_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_calculation_openings');
        Schema::dropIfExists('import_calculation_targets');
        Schema::dropIfExists('import_calculation_state');
    }
};
