<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('materials', function (Blueprint $table) {
 $table->id();
 $table->string('part_no_erp')->unique(); $table->string('part_no_old')->nullable(); $table->string('category')->nullable(); $table->string('status')->nullable(); $table->decimal('snp',20,6)->nullable(); $table->foreignId('unit_id')->nullable()->constrained()->restrictOnDelete(); $table->string('unit_raw')->nullable(); $table->boolean('is_active')->default(true);
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('materials'); }
};

