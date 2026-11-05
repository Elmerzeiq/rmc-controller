<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('material_key', 64)->unique();
            $table->string('part_no_erp');
            $table->text('part_name')->nullable();
            $table->string('unit', 32)->nullable();
            $table->date('opening_date');
            $table->decimal('opening_stock', 20, 6);
            $table->string('opening_reference', 100)->nullable();
            $table->text('opening_notes')->nullable();
            $table->unsignedBigInteger('revision')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_account_id')->constrained()->restrictOnDelete();
            $table->uuid('entry_key')->unique();
            $table->date('transaction_date');
            $table->string('type', 20);
            $table->decimal('quantity', 20, 6);
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->index(['stock_account_id', 'transaction_date', 'id'], 'stock_movement_chronology');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_accounts');
    }
};
