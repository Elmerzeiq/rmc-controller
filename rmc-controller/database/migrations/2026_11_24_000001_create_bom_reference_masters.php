<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FIELDS = [
        'divisions' => 'div',
        'customers' => 'customer',
        'suppliers' => 'supplier_raw',
        'bom_statuses' => 'status',
    ];

    public function up(): void
    {
        foreach (self::FIELDS as $table => $field) {
            Schema::create($table, function (Blueprint $table) {
                $table->id();
                $table->string('name')->unique();
                $table->timestamps();
            });

            // Populate dropdowns from existing values without rewriting BOM history.
            DB::table('bom_master')->select($field)->whereNotNull($field)->distinct()
                ->orderBy($field)->chunk(500, function ($rows) use ($table, $field) {
                    $now = now();
                    $names = $rows->map(fn ($row) => trim((string) $row->$field))
                        ->filter(fn ($name) => $name !== '')->unique()->values();
                    if ($names->isNotEmpty()) {
                        DB::table($table)->insertOrIgnore($names->map(fn ($name) => [
                            'name' => $name, 'created_at' => $now, 'updated_at' => $now,
                        ])->all());
                    }
                });
        }
    }

    public function down(): void
    {
        foreach (array_reverse(array_keys(self::FIELDS)) as $table) {
            Schema::dropIfExists($table);
        }
    }
};
