<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('calculation_inputs', function (Blueprint $table) {
 $table->id();
 $table->foreignId('planning_cycle_id')->constrained()->restrictOnDelete(); $table->foreignId('planning_period_id')->constrained()->restrictOnDelete(); $table->foreignId('material_id')->constrained()->restrictOnDelete(); $table->string('source',10); $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete(); $table->decimal('initial_po_before',20,6)->nullable(); $table->decimal('po',20,6); $table->decimal('add',20,6); $table->foreignId('updated_by')->constrained('users')->restrictOnDelete(); $table->unique(['planning_cycle_id','planning_period_id','material_id','source'],'calculation_input_unique');
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('calculation_inputs'); }
};

