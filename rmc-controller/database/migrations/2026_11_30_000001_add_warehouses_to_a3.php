<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('warehouses')) {
            Schema::create('warehouses', function (Blueprint $table) {
                $table->id();
                $table->string('code', 32)->unique();
                $table->string('name', 100);
                $table->string('address', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        $defaultWarehouseId = DB::table('warehouses')->where('code', 'UTAMA')->value('id');
        if (! $defaultWarehouseId) {
            $defaultWarehouseId = DB::table('warehouses')->insertGetId([
                'code' => 'UTAMA',
                'name' => 'Gudang Utama',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (! Schema::hasColumn('users', 'warehouse_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->foreignId('warehouse_id')->nullable()->after('is_active')
                    ->constrained('warehouses')->nullOnDelete();
            });
        }

        if (! Schema::hasTable('a3_warehouse_stocks')) {
            Schema::create('a3_warehouse_stocks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('a3_report_line_id')->constrained()->cascadeOnDelete();
                $table->foreignId('warehouse_id')->constrained()->restrictOnDelete();
                $table->decimal('beginning_stock', 20, 6)->nullable();
                $table->timestamps();
                $table->unique(['a3_report_line_id', 'warehouse_id'], 'a3_line_warehouse_unique');
            });
        }

        if (! Schema::hasColumn('a3_daily_values', 'warehouse_id')) {
            if (! Schema::hasIndex('a3_daily_values', 'a3_daily_value_line_index')) {
                Schema::table('a3_daily_values', function (Blueprint $table) {
                    $table->index('a3_report_line_id', 'a3_daily_value_line_index');
                });
            }

            if (Schema::hasIndex('a3_daily_values', 'a3_daily_value_unique')) {
                Schema::table('a3_daily_values', function (Blueprint $table) {
                    $table->dropUnique('a3_daily_value_unique');
                });
            }

            Schema::table('a3_daily_values', function (Blueprint $table) {
                $table->foreignId('warehouse_id')->nullable()->after('a3_report_line_id')
                    ->constrained('warehouses')->restrictOnDelete();
                $table->unique(
                    ['a3_report_line_id', 'warehouse_id', 'date', 'type'],
                    'a3_daily_warehouse_value_unique',
                );
            });
        }

        if (! Schema::hasTable('a3_warehouse_transfers')) {
            Schema::create('a3_warehouse_transfers', function (Blueprint $table) {
                $table->id();
                $table->foreignId('a3_report_line_id')->constrained()->restrictOnDelete();
                $table->date('date');
                $table->foreignId('from_warehouse_id')->constrained('warehouses')->restrictOnDelete();
                $table->foreignId('to_warehouse_id')->constrained('warehouses')->restrictOnDelete();
                $table->decimal('quantity', 20, 6);
                $table->string('reference', 100)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['a3_report_line_id', 'date'], 'a3_transfer_line_date');
            });
        }

        DB::table('a3_report_lines')->orderBy('id')->each(function ($line) use ($defaultWarehouseId) {
            DB::table('a3_warehouse_stocks')->insertOrIgnore([
                'a3_report_line_id' => $line->id,
                'warehouse_id' => $defaultWarehouseId,
                'beginning_stock' => $line->beginning_stock,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
        DB::table('a3_daily_values')->whereNull('warehouse_id')->update(['warehouse_id' => $defaultWarehouseId]);

        $warehouseRoleId = DB::table('roles')->where('name', 'Warehouse')->value('id');
        if ($warehouseRoleId) {
            DB::table('users')->whereNull('warehouse_id')
                ->whereIn('id', DB::table('role_user')->where('role_id', $warehouseRoleId)->select('user_id'))
                ->update(['warehouse_id' => $defaultWarehouseId]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('a3_warehouse_transfers');

        Schema::table('a3_daily_values', function (Blueprint $table) {
            $table->dropUnique('a3_daily_warehouse_value_unique');
            $table->dropConstrainedForeignId('warehouse_id');
            $table->unique(['a3_report_line_id', 'date', 'type'], 'a3_daily_value_unique');
        });
        Schema::table('a3_daily_values', function (Blueprint $table) {
            $table->dropIndex('a3_daily_value_line_index');
        });

        Schema::dropIfExists('a3_warehouse_stocks');
        Schema::table('users', fn (Blueprint $table) => $table->dropConstrainedForeignId('warehouse_id'));
        Schema::dropIfExists('warehouses');
    }
};
