<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('calculation_runs', function (Blueprint $table) {
 $table->id();
 $table->foreignId('planning_cycle_id')->constrained()->restrictOnDelete(); $table->foreignId('user_id')->constrained()->restrictOnDelete(); $table->string('source',10); $table->string('demand_basis',15); $table->unsignedBigInteger('cycle_revision'); $table->json('warnings'); $table->json('formula_version');
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('calculation_runs'); }
};

