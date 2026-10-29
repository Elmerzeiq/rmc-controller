<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
 public function up(): void { Schema::create('part_fgs', function (Blueprint $table) {
 $table->id();
 $table->string('div')->nullable(); $table->string('model_name')->nullable(); $table->string('model_code')->nullable(); $table->string('part_no_fg')->nullable(); $table->string('part_no_fg_erp')->unique(); $table->string('part_name')->nullable(); $table->json('raw_values')->nullable(); $table->boolean('is_active')->default(true);
 $table->timestamps();
 }); }
 public function down(): void { Schema::dropIfExists('part_fgs'); }
};

