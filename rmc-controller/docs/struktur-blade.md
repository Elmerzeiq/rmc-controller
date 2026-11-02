# Lokasi kode Blade

Semua path berikut relatif terhadap folder aplikasi yang berisi `artisan`: `rmc-controller/`.

## Form tambah dan edit

Isi form ditulis langsung di setiap halaman berikut. Untuk BOM, 16 kolom ditulis satu per satu agar label, posisi, dan input setiap kolom mudah diubah.

| Halaman | File Blade |
| --- | --- |
| Tambah BOM | [resources/views/master/bom/create.blade.php](../resources/views/master/bom/create.blade.php) |
| Edit BOM | [resources/views/master/bom/edit.blade.php](../resources/views/master/bom/edit.blade.php) |
| Tambah pengguna | [resources/views/users/create.blade.php](../resources/views/users/create.blade.php) |
| Edit pengguna | [resources/views/users/edit.blade.php](../resources/views/users/edit.blade.php) |

Form tambah pengguna mengirim POST ke `users.store`. Form edit mengirim POST dengan `@method('PUT')` ke `users.update`. Form BOM tambah maupun edit mengirim ke `bom.preview`; halaman edit menyertakan `bom_id`, lalu perubahan disimpan setelah konfirmasi preview.

## Layout dan komponen

`@extends('layouts.app')` memakai [resources/views/layouts/app.blade.php](../resources/views/layouts/app.blade.php) untuk kerangka halaman, sidebar, topbar, dan area konten. Isi `@section('content')` masuk ke bagian `@yield('content')` pada layout.

Komponen `<x-form.input>` berada di [resources/views/components/form/input.blade.php](../resources/views/components/form/input.blade.php). File ini berisi HTML label/input, nilai `old()`, penanda wajib, dan pesan validasi. Komponen `<x-form.select>` berada di [resources/views/components/form/select.blade.php](../resources/views/components/form/select.blade.php).

Komponen lain seperti `<x-card>` dan `<x-page-header>` berada di `resources/views/components/`. CSS ditulis di [resources/css/app.css](../resources/css/app.css), JavaScript di [resources/js/app.js](../resources/js/app.js). Jalankan `php scripts/publish-assets.php` setelah mengubah CSS/JavaScript.

## Tampilan Data SO

Tabel SO tersimpan berada di [resources/views/sales-orders/index.blade.php](../resources/views/sales-orders/index.blade.php). Filter, pemilihan siklus, dan export ditangani [app/Http/Controllers/SalesOrderController.php](../app/Http/Controllers/SalesOrderController.php). Penggabungan qty aktif per identitas dan bulan berada di [app/Services/SalesOrderDataService.php](../app/Services/SalesOrderDataService.php).

## Halaman impor SO dan BOM

[resources/views/imports/so/index.blade.php](../resources/views/imports/so/index.blade.php) memakai `@extends('imports.shared.index')`, sehingga isi form Input SO berada di [resources/views/imports/shared/index.blade.php](../resources/views/imports/shared/index.blade.php).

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
