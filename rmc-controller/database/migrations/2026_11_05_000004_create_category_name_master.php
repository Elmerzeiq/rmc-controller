<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('categories')) {
            Schema::create('categories', function (Blueprint $table) {
                $table->id();
                $table->string('name', 100)->unique();
                $table->timestamps();
            });

            return;
        }

        // Reuse the table left by the discarded category implementation.
        foreach (Schema::getForeignKeys('bom_master') as $foreignKey) {
            if ($foreignKey['columns'] === ['category']) {
                Schema::table('bom_master', function (Blueprint $table) {
                    $table->dropForeign(['category']);
                });
            }
        }
        $obsolete = array_values(array_filter(
            ['code', 'is_active', 'deleted_at'],
            fn ($column) => Schema::hasColumn('categories', $column),
        ));
        foreach (Schema::getIndexes('categories') as $index) {
            if (! $index['primary'] && array_intersect($index['columns'], $obsolete)) {
                Schema::table('categories', function (Blueprint $table) use ($index) {
                    $table->dropIndex($index['name']);
                });
            }
        }
        if ($obsolete) {
            Schema::table('categories', function (Blueprint $table) use ($obsolete) {
                $table->dropColumn($obsolete);
            });
        }
        if (! Schema::hasIndex('categories', ['name'], 'unique')) {
            Schema::table('categories', function (Blueprint $table) {
                $table->unique('name');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('categories');
    }
};
