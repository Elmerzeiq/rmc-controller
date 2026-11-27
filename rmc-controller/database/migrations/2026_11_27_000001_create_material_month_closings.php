<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('material_month_closings', function (Blueprint $table) {
            $table->id();
            $table->date('month');
            $table->string('source', 10);
            // NULL after reopening; the unique key prevents two active closings.
            $table->string('active_key', 32)->nullable()->unique();
            $table->text('reason');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at');
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->text('reopen_reason')->nullable();
            $table->timestamps();
            $table->index(['source', 'month']);
        });

        Schema::create('material_month_closing_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('material_month_closing_id')->constrained()->restrictOnDelete();
            $table->foreignId('a3_report_line_id')->constrained()->restrictOnDelete();
            $table->string('material_key', 64);
            $table->string('part_no_erp');
            $table->string('unit', 32)->nullable();
            $table->decimal('actual_stock', 20, 6);
            $table->decimal('variance', 20, 6)->nullable();
            $table->json('material_snapshot');
            $table->json('calculation_snapshot');
            $table->unique(['material_month_closing_id', 'material_key'], 'material_closing_line_unique');
            $table->index('material_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('material_month_closing_lines');
        Schema::dropIfExists('material_month_closings');
    }
};
