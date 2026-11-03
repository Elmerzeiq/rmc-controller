<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bom_master', function (Blueprint $table) {
            $table->string('unit', 32)->nullable();
            $table->foreign('unit')->references('code')->on('units')->restrictOnUpdate()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bom_master', function (Blueprint $table) {
            $table->dropForeign(['unit']);
            $table->dropColumn('unit');
        });
    }
};
