<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('calculation_run_items', function (Blueprint $table) {
 $table->id();
 $table->foreignId('calculation_run_id')->constrained()->restrictOnDelete(); $table->foreignId('planning_period_id')->constrained()->restrictOnDelete(); $table->foreignId('material_id')->constrained()->restrictOnDelete(); $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete(); $table->string('po_before_origin',10); $table->foreignId('po_before_period_id')->nullable()->constrained('planning_periods')->restrictOnDelete(); $table->json('values'); $table->unique(['calculation_run_id','planning_period_id','material_id'],'run_item_unique');
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('calculation_run_items'); }
};

