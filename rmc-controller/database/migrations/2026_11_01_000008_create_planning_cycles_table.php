<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planning_cycles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->date('base_month');
            $table->date('end_month');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('revision')->default(0);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('planning_cycles');
    }
};
