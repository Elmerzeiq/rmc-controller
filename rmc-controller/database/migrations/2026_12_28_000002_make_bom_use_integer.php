<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('bom_master')->select('id', 'use')->orderBy('id')->cursor() as $row) {
            if (! preg_match('/^\d+(?:\.0+)?$/D', (string) $row->use) || bccomp((string) $row->use, '999999999999', 14) > 0) {
                throw new RuntimeException("USE BOM ID {$row->id} harus bilangan bulat antara 0 dan 999999999999. Koreksi data sebelum migrasi.");
            }
        }

        Schema::table('bom_master', function (Blueprint $table) {
            $table->unsignedBigInteger('use')->change();
        });
    }

    public function down(): void
    {
        // USE remains an integer when rolling back this compatibility migration.
    }
};