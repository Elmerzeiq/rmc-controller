<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('bom_items', function (Blueprint $table) {
 $table->id();
 $table->foreignId('import_batch_id')->constrained()->restrictOnDelete(); $table->foreignId('planning_cycle_id')->constrained()->restrictOnDelete(); $table->foreignId('part_fg_id')->constrained()->restrictOnDelete(); $table->foreignId('material_id')->constrained()->restrictOnDelete(); $table->foreignId('supplier_id')->nullable()->constrained()->restrictOnDelete(); $table->foreignId('unit_id')->nullable()->constrained()->restrictOnDelete(); $table->string('no')->nullable(); $table->string('div')->nullable(); $table->string('customer')->nullable(); $table->string('model_name')->nullable(); $table->string('model_code')->nullable(); $table->string('part_no_fg')->nullable(); $table->string('part_no_fg_erp')->index(); $table->string('validasi_so')->nullable(); $table->string('source',10)->index(); $table->string('supplier_raw')->nullable(); $table->string('status')->nullable(); $table->string('category')->nullable(); $table->string('part_no_erp')->index(); $table->string('part_no_old')->nullable(); $table->decimal('snp',20,6)->nullable(); $table->decimal('use',20,6); $table->decimal('rasio_ng',20,6)->nullable(); $table->string('unit_raw')->nullable(); $table->json('raw_values'); $table->boolean('is_active')->default(true);
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('bom_items'); }
};

