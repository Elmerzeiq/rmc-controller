<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('warehouse_stocks', function (Blueprint $table) {
 $table->id();
 $table->foreignId('planning_cycle_id')->constrained()->restrictOnDelete(); $table->foreignId('planning_period_id')->constrained()->restrictOnDelete(); $table->foreignId('material_id')->constrained()->restrictOnDelete(); $table->string('source',10); $table->foreignId('warehouse_id')->constrained()->restrictOnDelete(); $table->decimal('quantity',20,6); $table->unique(['planning_cycle_id','planning_period_id','material_id','source','warehouse_id'],'warehouse_stock_unique');
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('warehouse_stocks'); }
};

