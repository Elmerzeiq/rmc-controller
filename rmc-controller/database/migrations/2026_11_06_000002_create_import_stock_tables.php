<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_stock_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('material_key', 64)->unique();
            $table->string('part_no_erp');
            $table->string('unit', 32)->nullable();
            $table->date('opening_date');
            $table->decimal('opening_quantity', 20, 6);
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('import_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_stock_account_id')->constrained()->restrictOnDelete();
            $table->date('transaction_date');
            $table->string('type', 3);
            $table->decimal('quantity', 20, 6);
            $table->string('reference', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancellation_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['import_stock_account_id', 'transaction_date'], 'import_stock_movement_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_stock_movements');
        Schema::dropIfExists('import_stock_accounts');
    }
};
