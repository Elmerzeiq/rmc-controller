<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bom_master', function (Blueprint $table) {
            $table->id();
            $table->string('div')->nullable();
            $table->string('customer')->nullable();
            $table->string('model_name')->nullable();
            $table->string('model_code')->nullable();
            $table->string('part_no_fg')->nullable();
            $table->string('part_no_fg_erp')->index();
            $table->string('validasi_so')->nullable();
            $table->string('source', 10)->index();
            $table->string('supplier_raw')->nullable();
            $table->string('status')->nullable();
            $table->string('category')->nullable();
            $table->string('part_no_erp')->index();
            $table->string('part_name')->nullable();
            $table->text('specification')->nullable();
            $table->decimal('price', 20, 6)->nullable();
            $table->string('part_no_old')->nullable();
            $table->decimal('snp', 20, 6)->nullable();
            $table->unsignedBigInteger('use');
            $table->decimal('rasio_ng', 20, 6)->nullable();
            $table->foreignId('import_batch_id')->constrained()->restrictOnDelete();
            $table->boolean('is_current')->default(true)->index();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['part_no_fg_erp', 'part_no_erp', 'source'], 'bom_master_identity_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bom_master');
    }
};
