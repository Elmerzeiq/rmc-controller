<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_order_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->restrictOnDelete();
            $table->foreignId('planning_cycle_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('source_line');
            $table->string('customer_code');
            $table->string('customer_name');
            $table->string('destination')->nullable();
            $table->string('model_name')->nullable();
            $table->string('model_code')->nullable();
            $table->string('part_no')->nullable();
            $table->string('erp_no')->index();
            $table->string('part_name')->nullable();
            $table->string('status_1')->nullable();
            $table->string('status_2')->nullable();
            $table->string('import')->nullable();
            $table->json('raw_values');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_rows');
    }
};
