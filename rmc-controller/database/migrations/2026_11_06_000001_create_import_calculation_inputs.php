<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_calculation_inputs', function (Blueprint $table) {
            $table->id();
            $table->date('month');
            $table->string('material_key', 64);
            $table->string('part_no_erp');
            $table->string('unit', 32)->nullable();
            $table->decimal('opening_stock', 20, 6)->nullable();
            $table->decimal('target_level', 12, 6)->nullable();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
            $table->unique(['month', 'material_key'], 'import_calculation_month_material');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_calculation_inputs');
    }
};
