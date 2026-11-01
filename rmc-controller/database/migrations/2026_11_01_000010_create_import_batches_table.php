<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('planning_cycle_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->string('mode', 20);
            $table->string('status', 30)->index();
            $table->date('base_month')->nullable();
            $table->date('end_month')->nullable();
            $table->string('cycle_name')->nullable();
            $table->string('filename');
            $table->string('stored_path')->nullable();
            $table->string('file_hash', 64)->index();
            $table->unsignedBigInteger('cycle_revision')->nullable();
            $table->unsignedBigInteger('bom_revision')->nullable();
            $table->json('headers');
            $table->json('header_mapping');
            $table->json('summary');
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('failed_rows')->default(0);
            $table->timestamp('committed_at')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_batches');
    }
};
