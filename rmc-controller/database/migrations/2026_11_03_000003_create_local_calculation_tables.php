<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('local_calculation_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('planning_period_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('working_days')->nullable();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });
        Schema::create('local_calculation_inputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('local_calculation_plan_id')->constrained()->cascadeOnDelete();
            $table->string('material_key', 64);
            $table->string('part_no_erp');
            $table->string('unit', 32)->nullable();
            $table->string('supplier')->nullable();
            $table->string('part_name')->nullable();
            foreach (['po_before', 'stock_wh1', 'stock_wh2', 'po_quantity', 'additional_po'] as $column) {
                $table->decimal($column, 20, 6)->nullable();
            }
            $table->unique(['local_calculation_plan_id', 'material_key'], 'local_calculation_material_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_calculation_inputs');
        Schema::dropIfExists('local_calculation_plans');
    }
};
