<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batch_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_batch_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('line_number');
            $table->string('status', 20);
            $table->json('raw_values');
            $table->json('normalized_values');
            $table->json('errors');
            $table->json('warnings');
            $table->json('differences')->nullable();
            $table->unique(['import_batch_id', 'line_number']);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_batch_rows');
    }
};
