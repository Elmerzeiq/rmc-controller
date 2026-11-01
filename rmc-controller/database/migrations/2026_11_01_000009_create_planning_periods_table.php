<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planning_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('planning_cycle_id')->constrained()->restrictOnDelete();
            $table->date('month');
            $table->unique(['planning_cycle_id', 'month']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planning_periods');
    }
};
