<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Refuse ambiguous overlapping plans before changing any schema or data.
        $identities = [];
        foreach (DB::table('sales_order_quantities as quantity')
            ->join('sales_order_rows as row', 'row.id', '=', 'quantity.sales_order_row_id')
            ->join('planning_periods as period', 'period.id', '=', 'quantity.planning_period_id')
            ->whereNull('quantity.superseded_at')
            ->select('row.planning_cycle_id', 'row.customer_code', 'row.destination', 'row.erp_no', 'row.part_no', 'row.model_code', 'period.month')->cursor() as $row) {
            $key = json_encode([$row->customer_code, $row->destination, $row->erp_no, $row->part_no, $row->model_code, $row->month]);
            if (isset($identities[$key]) && $identities[$key] !== $row->planning_cycle_id) {
                throw new RuntimeException('Ada SO aktif yang sama pada bulan dan cycle berbeda. Tentukan rencana yang dipakai sebelum migrasi.');
            }
            $identities[$key] = $row->planning_cycle_id;
        }
        $duplicatePlans = DB::table('local_calculation_plans as plan')->join('planning_periods as period', 'period.id', '=', 'plan.planning_period_id')
            ->select('period.month')->groupBy('period.month')->havingRaw('COUNT(*) > 1')->exists();
        if ($duplicatePlans) {
            throw new RuntimeException('Ada lebih dari satu draft perhitungan untuk bulan yang sama. Gabungkan draft sebelum migrasi.');
        }
        $revision = (int) DB::table('planning_cycles')->max('revision') + 1;
        $legacyCycles = DB::table('planning_cycles')->get()->keyBy('id');
        Schema::create('planning_state', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestamps();
        });
        DB::table('planning_state')->insert(['id' => 1, 'revision' => $revision, 'created_at' => now(), 'updated_at' => now()]);

        foreach (DB::table('import_batches')->whereNotNull('planning_cycle_id')->orderBy('id')->cursor() as $batch) {
            $summary = json_decode($batch->summary, true) ?? [];
            $legacy = $legacyCycles->get($batch->planning_cycle_id);
            $summary['legacy_cycle'] = ['id' => $batch->planning_cycle_id, 'name' => $legacy?->name ?? $batch->cycle_name];
            DB::table('import_batches')->where('id', $batch->id)->update(['summary' => json_encode($summary, JSON_UNESCAPED_UNICODE)]);
        }
        $canonical = [];
        foreach (DB::table('planning_periods')->orderBy('id')->get() as $period) {
            if (! isset($canonical[$period->month])) {
                $canonical[$period->month] = $period->id;

                continue;
            }
            $target = $canonical[$period->month];
            DB::table('sales_order_quantities')->where('planning_period_id', $period->id)->update(['planning_period_id' => $target]);
            DB::table('local_calculation_plans')->where('planning_period_id', $period->id)->update(['planning_period_id' => $target]);
            DB::table('planning_periods')->where('id', $period->id)->delete();
        }
        foreach (['import_batches', 'sales_order_rows', 'planning_periods'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropForeign(['planning_cycle_id']);
            });
        }
        foreach (Schema::getIndexes('planning_periods') as $index) {
            if (in_array('planning_cycle_id', $index['columns'], true)) {
                Schema::table('planning_periods', fn (Blueprint $table) => $table->dropIndex($index['name']));
            }
        }
        Schema::table('planning_periods', function (Blueprint $table) {
            $table->dropColumn('planning_cycle_id');
            $table->unique('month');
        });
        Schema::table('sales_order_rows', fn (Blueprint $table) => $table->dropColumn('planning_cycle_id'));
        Schema::table('import_batches', function (Blueprint $table) {
            $table->renameColumn('cycle_revision', 'planning_revision');
            $table->dropColumn(['planning_cycle_id', 'cycle_name']);
        });
        Schema::drop('planning_cycles');
    }

    public function down(): void
    {
        $state = DB::table('planning_state')->first();
        Schema::create('planning_cycles', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->date('base_month');
            $table->date('end_month');
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('revision')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        DB::table('planning_cycles')->insert([
            'id' => 1, 'name' => 'Rencana aktif',
            'base_month' => DB::table('planning_periods')->min('month') ?? now()->startOfMonth()->format('Y-m-d'),
            'end_month' => DB::table('planning_periods')->max('month') ?? now()->startOfMonth()->format('Y-m-d'),
            'is_active' => true, 'revision' => $state->revision,
            'created_by' => DB::table('users')->value('id'), 'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::table('planning_periods', function (Blueprint $table) {
            $table->dropUnique(['month']);
            $table->foreignId('planning_cycle_id')->default(1)->constrained()->restrictOnDelete();
            $table->unique(['planning_cycle_id', 'month']);
        });
        Schema::table('sales_order_rows', fn (Blueprint $table) => $table->foreignId('planning_cycle_id')->default(1)->constrained()->restrictOnDelete());
        Schema::table('import_batches', function (Blueprint $table) {
            $table->renameColumn('planning_revision', 'cycle_revision');
            $table->foreignId('planning_cycle_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('cycle_name')->nullable();
        });
        DB::table('import_batches')->where('type', 'SO')->update(['planning_cycle_id' => 1, 'cycle_name' => 'Rencana aktif']);
        Schema::drop('planning_state');
    }
};
