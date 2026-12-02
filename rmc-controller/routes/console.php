<?php

use App\Services\PlanningLockService;
use App\Services\WorkspaceNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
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
