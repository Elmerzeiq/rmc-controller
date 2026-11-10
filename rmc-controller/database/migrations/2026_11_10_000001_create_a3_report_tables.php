<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('a3_reports', function (Blueprint $table) {
            $table->id();
            $table->date('month')->unique();
            $table->unsignedBigInteger('revision')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('a3_report_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('a3_report_id')->constrained()->restrictOnDelete();
            $table->string('material_key', 64);
            $table->string('part_no_erp');
            $table->string('part_name')->nullable();
            $table->string('unit', 32)->nullable();
            $table->decimal('snp', 20, 6)->nullable();
            $table->unsignedInteger('plan_production')->default(0);
            $table->decimal('forecast_usage', 20, 6)->nullable();
            $table->string('address', 100)->nullable();
            $table->decimal('minimum_stock', 20, 6)->nullable();
            $table->decimal('maximum_stock', 20, 6)->nullable();
            $table->decimal('beginning_stock', 20, 6)->nullable();
            $table->timestamps();
            $table->unique(['a3_report_id', 'material_key'], 'a3_report_material_unique');
        });

        Schema::create('a3_daily_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('a3_report_line_id')->constrained()->restrictOnDelete();
            $table->date('date');
            $table->string('type', 32);
            $table->decimal('quantity', 20, 6);
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['a3_report_line_id', 'date', 'type'], 'a3_daily_value_unique');
            $table->index(['date', 'type'], 'a3_daily_value_date_type');
        });

        Schema::create('a3_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->string('name', 100);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('a3_holidays');
        Schema::dropIfExists('a3_daily_values');
        Schema::dropIfExists('a3_report_lines');
        Schema::dropIfExists('a3_reports');
    }
};
