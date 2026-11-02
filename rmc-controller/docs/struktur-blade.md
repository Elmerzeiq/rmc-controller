# Lokasi kode Blade

Semua path berikut relatif terhadap folder aplikasi yang berisi `artisan`: `rmc-controller/`.

## Form tambah dan edit

Isi form ditulis langsung di setiap halaman berikut. Untuk BOM, 16 kolom ditulis satu per satu agar label, posisi, dan input setiap kolom mudah diubah.

| Halaman | File Blade |
| --- | --- |
| Tambah BOM | [resources/views/master/bom/create.blade.php](../resources/views/master/bom/create.blade.php) |
| Edit BOM | [resources/views/master/bom/edit.blade.php](../resources/views/master/bom/edit.blade.php) |
| Input SO manual | [resources/views/sales-orders/create.blade.php](../resources/views/sales-orders/create.blade.php) |
| Edit SO | [resources/views/sales-orders/edit.blade.php](../resources/views/sales-orders/edit.blade.php) |
| Preview SO manual | [resources/views/sales-orders/preview.blade.php](../resources/views/sales-orders/preview.blade.php) |
| Tambah pengguna | [resources/views/users/create.blade.php](../resources/views/users/create.blade.php) |
| Edit pengguna | [resources/views/users/edit.blade.php](../resources/views/users/edit.blade.php) |

Form tambah pengguna mengirim POST ke `users.store`. Form edit mengirim POST dengan `@method('PUT')` ke `users.update`. Form BOM tambah maupun edit mengirim ke `bom.preview`; halaman edit menyertakan `bom_id`, lalu perubahan disimpan setelah konfirmasi preview.

## Layout dan komponen

`@extends('layouts.app')` memakai [resources/views/layouts/app.blade.php](../resources/views/layouts/app.blade.php) untuk kerangka halaman, sidebar, topbar, dan area konten. Isi `@section('content')` masuk ke bagian `@yield('content')` pada layout.

Komponen `<x-form.input>` berada di [resources/views/components/form/input.blade.php](../resources/views/components/form/input.blade.php). File ini berisi HTML label/input, nilai `old()`, penanda wajib, dan pesan validasi. Komponen `<x-form.select>` berada di [resources/views/components/form/select.blade.php](../resources/views/components/form/select.blade.php).

Komponen lain seperti `<x-card>` dan `<x-page-header>` berada di `resources/views/components/`. CSS ditulis di [resources/css/app.css](../resources/css/app.css), JavaScript di [resources/js/app.js](../resources/js/app.js). Jalankan `php scripts/publish-assets.php` setelah mengubah CSS/JavaScript.

## Tampilan Data SO

Tabel SO tersimpan berada di [resources/views/sales-orders/index.blade.php](../resources/views/sales-orders/index.blade.php). Filter, pemilihan siklus, dan export ditangani [app/Http/Controllers/SalesOrderController.php](../app/Http/Controllers/SalesOrderController.php). Penggabungan qty aktif per identitas dan bulan berada di [app/Services/SalesOrderDataService.php](../app/Services/SalesOrderDataService.php).

Form **Input SO manual** dan **Edit SO** memuat tujuh kolom identitas langsung di masing-masing Blade. Qty dibuat per bulan planning cycle melalui loop karena jumlah bulannya mengikuti siklus. Form mengirim POST ke `sales-orders.preview`; preview mengirim token dan konfirmasi ke `sales-orders.commit`. Validasi SO manual berada di [app/Http/Requests/SalesOrderRequest.php](../app/Http/Requests/SalesOrderRequest.php); penyimpanan versi dan qty berada di [app/Services/SalesOrderManualService.php](../app/Services/SalesOrderManualService.php).

## Halaman impor SO dan BOM

Seluruh form **Import Excel SO** ditulis langsung di [resources/views/imports/so/index.blade.php](../resources/views/imports/so/index.blade.php): pilihan bulan forecast, mode impor, planning cycle, nama siklus baru, upload Excel, pemulihan versi, tautan template/contoh, dan panduan sumber. Halaman ini memakai layout aplikasi dan komponen form yang sama dengan halaman lainnya.

Form mengirim POST multipart ke rute **imports.so.preview**, lalu berpindah ke halaman preview untuk meninjau dan mengonfirmasi data. Atribut **data-import-form**, **data-default-single-month**, **data-upload-fields**, dan **data-template-link** menghubungkan form dengan JavaScript di [resources/js/app.js](../resources/js/app.js), yang mengatur bulan akhir, pilihan siklus, penguncian upload, dan tautan template.

Preview SO dan BOM memakai [resources/views/imports/shared/preview.blade.php](../resources/views/imports/shared/preview.blade.php) untuk tabel sumber dan validasinya. Halaman upload BOM memiliki form sendiri di [resources/views/imports/bom/index.blade.php](../resources/views/imports/bom/index.blade.php).

## Validasi dan proses data

| Kebutuhan | Lokasi |
| --- | --- |
| URL dan izin akses | [routes/web.php](../routes/web.php) |
| Menyiapkan halaman dan menerima form BOM | [app/Http/Controllers/BomController.php](../app/Http/Controllers/BomController.php) |
| Aturan validasi BOM | [app/Http/Requests/BomRequest.php](../app/Http/Requests/BomRequest.php) |
| Menyimpan versi dan perubahan BOM | [app/Services/BomManagementService.php](../app/Services/BomManagementService.php) |
| Halaman dan penyimpanan pengguna | [app/Http/Controllers/UserController.php](../app/Http/Controllers/UserController.php) |
| Aturan validasi pengguna | [app/Http/Requests/UserRequest.php](../app/Http/Requests/UserRequest.php) |
| Preview, commit, dan reprocess SO | [app/Services/ImportService.php](../app/Services/ImportService.php) |

Blade menyusun tampilan. Controller, request, service, dan model menangani alur permintaan, validasi, serta penyimpanan data.
