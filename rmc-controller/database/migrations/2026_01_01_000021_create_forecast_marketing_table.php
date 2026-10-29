<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('forecast_marketing', function (Blueprint $table) {
 $table->id();
 $table->foreignId('planning_cycle_id')->constrained()->restrictOnDelete(); $table->foreignId('planning_period_id')->constrained()->restrictOnDelete(); $table->foreignId('part_fg_id')->constrained()->restrictOnDelete(); $table->foreignId('import_batch_id')->constrained()->restrictOnDelete(); $table->decimal('quantity',20,6); $table->json('raw_values'); $table->timestamp('superseded_at')->nullable()->index(); $table->index(['planning_cycle_id','planning_period_id','part_fg_id'],'forecast_lookup');
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('forecast_marketing'); }
};

