<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_order_quantities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_row_id')->constrained()->restrictOnDelete();
            $table->foreignId('planning_period_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 20, 6);
            $table->timestamp('superseded_at')->nullable()->index();
            $table->unique(['sales_order_row_id', 'planning_period_id'], 'so_row_period_unique');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_quantities');
    }
};
