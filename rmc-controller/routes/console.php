<?php

use App\Models\PlanningState;
use App\Services\ImportCalculationService;
use App\Services\ImportProgressService;
use App\Services\PlanningLockService;
use App\Services\WorkspaceNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('rmc:upgrade-bom-details', function () {
    if (! Schema::hasTable('bom_master')) {
        $this->error('Tabel bom_master belum tersedia. Jalankan migration terlebih dahulu.');

        return 1;
    }

    $added = app(PlanningLockService::class)->masters(function () {
        $added = [];
        foreach (['part_name', 'specification', 'price'] as $field) {
            if (Schema::hasColumn('bom_master', $field)) {
                continue;
            }
            Schema::table('bom_master', function (Blueprint $table) use ($field) {
                match ($field) {
                    'part_name' => $table->string('part_name')->nullable()->after('part_no_erp'),
                    'specification' => $table->text('specification')->nullable()->after('part_name'),
                    'price' => $table->decimal('price', 20, 6)->nullable()->after('specification'),
                };
            });
            $added[] = $field;
        }

        return $added;
    });
    $this->info($added
        ? 'Kolom detail BOM ditambahkan: '.implode(', ', $added).'.'
        : 'Kolom detail BOM sudah tersedia.');

    return 0;
})->purpose('Tambahkan kolom nama, spesifikasi, dan harga BOM pada database yang sudah terpasang');

Artisan::command('rmc:check-stock-notifications', function (WorkspaceNotificationService $service) {
    $service->syncLowStock();
    $service->syncPlanUseAlerts();
    $this->info('Pemeriksaan notifikasi stok dan Plan Use A3 selesai.');
})->purpose('Periksa notifikasi stok minimum dan penggunaan harian A3');

Schedule::command('rmc:check-stock-notifications')->everyMinute()->withoutOverlapping();

Artisan::command('rmc:upgrade-a3-integers', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->error('Upgrade database terpasang ini memerlukan MySQL. Backup database sebelum menjalankan.');

        return 1;
    }

    // MySQL ALTER TABLE commits implicitly: use a named lock without a transaction wrapper.
    $database = DB::connection();
    $locked = (int) $database->selectOne("SELECT GET_LOCK('rmc_master_write', 15) AS acquired")->acquired === 1;
    if (! $locked) {
        $this->error('Data sedang diproses. Ulangi upgrade setelah proses selesai.');

        return 1;
    }
    try {
        $columns = [
            'a3_report_lines' => ['snp', 'forecast_usage', 'minimum_stock', 'maximum_stock', 'beginning_stock'],
            'a3_daily_values' => ['quantity'],
            'a3_warehouse_stocks' => ['beginning_stock'],
            'a3_warehouse_transfers' => ['quantity'],
        ];
        foreach ($columns as $table => $fields) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            foreach ($fields as $field) {
                if (Schema::getColumnType($table, $field) === 'bigint') {
                    continue;
                }
                $nullable = $table === 'a3_report_lines' || $table === 'a3_warehouse_stocks';
                DB::table($table)->whereNotNull($field)
                    ->update([$field => DB::raw('ROUND(`'.$field.'`, 0)')]);
                Schema::table($table, function (Blueprint $blueprint) use ($field, $nullable) {
                    $column = $blueprint->bigInteger($field);
                    if ($nullable) {
                        $column->nullable();
                    }
                    $column->change();
                });
                $this->info($table.'.'.$field.' -> BIGINT');
            }
        }
    } finally {
        $database->selectOne("SELECT RELEASE_LOCK('rmc_master_write')");
    }
    $this->info('Kolom jumlah A3 sudah berupa bilangan bulat.');

    return 0;
})->purpose('Bulatkan biasa dan ubah kolom jumlah A3 menjadi BIGINT; backup database terlebih dahulu');
Artisan::command('rmc:upgrade-so-integers', function () {
    $database = DB::connection();
    if ($database->getDriverName() !== 'mysql') {
        $this->error('Upgrade database terpasang ini memerlukan MySQL. Backup database terlebih dahulu.');

        return 1;
    }
    $locked = (int) $database->selectOne("SELECT GET_LOCK('rmc_master_write', 15) AS acquired")->acquired === 1;
    if (! $locked) {
        $this->error('Data sedang diproses. Ulangi setelah proses selesai.');

        return 1;
    }
    try {
        if (Schema::getColumnType('sales_order_quantities', 'quantity') !== 'bigint') {
            $changed = $database->table('sales_order_quantities')->whereRaw('quantity <> ROUND(quantity, 0)')->exists();
            $database->table('sales_order_quantities')->update(['quantity' => $database->raw('ROUND(quantity, 0)')]);
            Schema::table('sales_order_quantities', fn (Blueprint $table) => $table->bigInteger('quantity')->change());
            if ($changed) {
                $database->transaction(function () {
                    PlanningState::query()->increment('revision');
                    app(ImportCalculationService::class)->refreshPlans();
                });
            }
        }
        $this->info('Forecast SO bulanan sudah menggunakan BIGINT.');
    } finally {
        $database->selectOne("SELECT RELEASE_LOCK('rmc_master_write')");
    }

    return 0;
})->purpose('Bulatkan biasa dan ubah quantity SO menjadi BIGINT; backup database terlebih dahulu');
Artisan::command('rmc:import-status', function (ImportProgressService $progress) {
    $health = $progress->health();
    $this->info('Queue: imports / imports');
    $this->line($health['recent'] ? 'Sinyal worker: terdeteksi dalam 90 detik terakhir.'
        : 'Sinyal worker: belum terdeteksi baru-baru ini; worker mungkin sibuk, berhenti, atau perlu restart setelah deploy.');
    $database = DB::connection(config('queue.connections.imports.connection'));
    $table = config('queue.connections.imports.table');
    if (! $database->getSchemaBuilder()->hasTable($table)) {
        $this->error('Tabel queue belum tersedia. Periksa migration database yang digunakan.');

        return 1;
    }
    $jobs = $database->table($table)->where('queue', 'imports');
    $this->line('Job menunggu: '.(clone $jobs)->whereNull('reserved_at')->count());
    $this->line('Job berstatus reserved: '.(clone $jobs)->whereNotNull('reserved_at')->count());
    $this->line('Reserved bukan jaminan proses masih hidup; periksa log jika tidak ada progres.');

    return 0;
})->purpose('Lihat status antrean import SO/BOM dan sinyal worker tanpa mengubah data');
