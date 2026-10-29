<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('bom_period_values', function (Blueprint $table) {
 $table->id();
 $table->foreignId('bom_item_id')->constrained()->restrictOnDelete(); $table->foreignId('planning_period_id')->constrained()->restrictOnDelete(); $table->decimal('forecast_fg',20,6); $table->decimal('material_requirement',20,6); $table->timestamp('superseded_at')->nullable()->index(); $table->unique(['bom_item_id','planning_period_id']);
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('bom_period_values'); }
};

