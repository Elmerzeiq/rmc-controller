# Migration SO, BOM Master, dan BOM Conversion

Folder `database/migrations` berisi **22 migration (15 awal, 2 Unit, 1 Master Kategori, 1 rencana aktif, 1 Calculation Import, 1 A3 Report, dan 1 ukuran material BOM)**. Laravel menambahkan tabel teknis `migrations`, sehingga total skema adalah **23 tabel**. Seluruh data komposisi BOM disimpan pada satu tabel `bom_master`.

## Urutan migration

| No. | File | Tabel | Kegunaan |
| --- | --- | --- | --- |
| 1 | [2026_11_01_000000_create_users_table.php](../database/migrations/2026_11_01_000000_create_users_table.php) | `users` | Akun, password hash, dan status aktif. |
| 2 | [2026_11_01_000001_create_password_reset_tokens_table.php](../database/migrations/2026_11_01_000001_create_password_reset_tokens_table.php) | `password_reset_tokens` | Token reset password Laravel. |
| 3 | [2026_11_01_000002_create_sessions_table.php](../database/migrations/2026_11_01_000002_create_sessions_table.php) | `sessions` | Sesi Laravel dengan relasi user opsional. |
| 4 | [2026_11_01_000003_create_roles_table.php](../database/migrations/2026_11_01_000003_create_roles_table.php) | `roles` | Role pengguna dan penanda role sistem. |
| 5 | [2026_11_01_000004_create_permissions_table.php](../database/migrations/2026_11_01_000004_create_permissions_table.php) | `permissions` | Nama permission unik dan label. |
| 6 | [2026_11_01_000005_create_role_user_table.php](../database/migrations/2026_11_01_000005_create_role_user_table.php) | `role_user` | Relasi unik user dan role. |
| 7 | [2026_11_01_000006_create_permission_role_table.php](../database/migrations/2026_11_01_000006_create_permission_role_table.php) | `permission_role` | Relasi unik role dan permission. |
| 8 | [2026_11_01_000008_create_planning_cycles_table.php](../database/migrations/2026_11_01_000008_create_planning_cycles_table.php) | `planning_cycles` | Kelompok SO, rentang bulan, revision, dan pembuat. |
| 9 | [2026_11_01_000009_create_planning_periods_table.php](../database/migrations/2026_11_01_000009_create_planning_periods_table.php) | `planning_periods` | Bulan SO dengan pasangan cycle–month unik. |
| 10 | [2026_11_01_000010_create_import_batches_table.php](../database/migrations/2026_11_01_000010_create_import_batches_table.php) | `import_batches` | Sumber SO/BOM, preview/commit, hash/file, header, revision, dan ringkasan. |
| 11 | [2026_11_01_000011_create_import_batch_rows_table.php](../database/migrations/2026_11_01_000011_create_import_batch_rows_table.php) | `import_batch_rows` | Nilai sumber, normalisasi, validasi, serta perbedaan per baris import. |
| 12 | [2026_11_01_000012_create_sales_order_rows_table.php](../database/migrations/2026_11_01_000012_create_sales_order_rows_table.php) | `sales_order_rows` | Identitas SO dan ERP FG langsung; tanpa part_fg_id. |
| 13 | [2026_11_01_000013_create_sales_order_quantities_table.php](../database/migrations/2026_11_01_000013_create_sales_order_quantities_table.php) | `sales_order_quantities` | Qty SO per bulan serta superseded_at untuk revisi. |
| 14 | [2026_11_01_000014_create_bom_master_table.php](../database/migrations/2026_11_01_000014_create_bom_master_table.php) | `bom_master` | Satu baris komposisi FG–material–SOURCE–supplier berisi 16 kolom awal BOM. |
| 15 | [2026_11_01_000015_create_audit_logs_table.php](../database/migrations/2026_11_01_000015_create_audit_logs_table.php) | `audit_logs` | Riwayat aktivitas dan penanda revision BOM. |
| 16 | [2026_11_03_000001_create_units_table.php](../database/migrations/2026_11_03_000001_create_units_table.php) | `units` | Kode unik satuan, nama, status aktif, dan timestamps. |
| 17 | [2026_11_03_000002_add_unit_to_bom_master_table.php](../database/migrations/2026_11_03_000002_add_unit_to_bom_master_table.php) | `bom_master` | Kolom unit nullable dengan foreign key ke `units.code`. |
| 18 | [2026_11_05_000004_create_category_name_master.php](../database/migrations/2026_11_05_000004_create_category_name_master.php) | `categories` | Master nama kategori tanpa kode, status, atau data bawaan. |
| 19 | [2026_11_05_000005_use_single_active_planning.php](../database/migrations/2026_11_05_000005_use_single_active_planning.php) | `planning_state`, periode/SO/batch | Satu revision rencana, bulan global unik, arsip metadata cycle lama, dan penghapusan tabel cycle. |
| 20 | [2026_11_06_000001_create_import_calculation_inputs.php](../database/migrations/2026_11_06_000001_create_import_calculation_inputs.php) | `import_calculation_inputs` | Input stok awal dan target level per material IMPORT dan bulan. |
| 21 | [2026_11_10_000001_create_a3_report_tables.php](../database/migrations/2026_11_10_000001_create_a3_report_tables.php) | `a3_reports`, `a3_report_lines`, `a3_daily_values`, `a3_holidays` | Laporan bulanan, baris material, nilai harian, dan kalender hari libur A3. |
| 22 | [2026_11_12_000001_add_ukuran_material_to_bom_master_table.php](../database/migrations/2026_11_12_000001_add_ukuran_material_to_bom_master_table.php) | `bom_master` | Kolom bilangan bulat nullable untuk ukuran material. |

## Dua puluh satu kolom data BOM

| Header sumber | Kolom database |
| --- | --- |
| Div | `div` |
| CUSTOMER | `customer` |
| MODEL NAME | `model_name` |
| MODEL CODE | `model_code` |
| PART NO FG | `part_no_fg` |
| PART NO FG ERP | `part_no_fg_erp` |
| VALIDASI SO | `validasi_so` |
| SOURCE | `source` |
| SUPPLIER | `supplier_raw` |
| STATUS | `status` |
| CATEGORY | `category` |
| PART NO ERP | `part_no_erp` |
| PART NAME | `part_name` |
| SPESIFIKASI | `specification` |
| UKURAN MATERIAL | `ukuran_material` (unsigned integer nullable) |
| HARGA | `price` |
| PART NO OLD | `part_no_old` |
| SNP | `snp` |
| USE | `use` |
| RASIO NG | `rasio_ng` |
| UNIT | `unit` (kode dari `units.code`) |

SNP, USE, dan RASIO NG menggunakan `decimal(20,6)`; UKURAN MATERIAL menggunakan `unsignedInteger`. Input manual USE menerima angka nonnegatif dengan maksimal empat desimal; nilai import USE dengan desimal berlebih dibulatkan ke empat desimal. Kolom identitas lain menggunakan string. PART NO FG ERP, SOURCE, PART NO ERP, dan USE wajib tersedia. Kolom lain boleh null. Enam kolom teknis melengkapi data: `id`, `import_batch_id`, `is_current`, `is_active`, `created_at`, dan `updated_at`.

Satu FG boleh memiliki banyak material. Identitas versi ditentukan oleh ERP FG, ERP material, SOURCE, dan nama supplier. Supplier/FG/material disimpan sebagai nilai pada baris ini, bukan foreign key ke master lain. `bom_master` mempunyai foreign key ke batch import dan kode Master Unit. Kode unit yang dipakai dilindungi dari penghapusan/perubahan. Riwayat sumber lengkap tersedia di `import_batch_rows`.

Tabel `customers`, `suppliers`, `part_fgs`, `materials`, `bom_items`, dan `bom_master_state` tidak dibuat. Tabel forecast marketing, warehouse/stok, calculation, serta nilai bulanan BOM lama juga tidak dibuat.

## SO dan conversion

`sales_order_rows.erp_no` dicocokkan langsung dengan `bom_master.part_no_fg_erp`, termasuk kapitalisasi dan leading zero. SO tidak memiliki `part_fg_id` atau `customer_id`. CUSTOMER BOM berada langsung di `bom_master.customer`. Customer Code dan Customer Name SO mengikuti nilai asli pada `sales_order_rows.customer_code/customer_name`; tidak ada lookup, pembentukan, atau menu master customer. Jumlah qty SO aktif per ERP FG/bulan dikalikan USE setiap baris BOM, lalu dikalikan RASIO NG jika terisi dan bukan nol; hasil dibaca saat halaman/export dibuka, tanpa tabel conversion.

Revision BOM menggunakan ID audit terbaru dengan action `bom.master_changed`. Penanda ini ditulis dalam transaksi perubahan master. Preview SO/BOM memeriksa revision tersebut sebelum commit, dengan named lock MySQL untuk menyerialkan penulisan. Tidak dibutuhkan tabel state terpisah.

## Instalasi dan rollback

```powershell
php artisan migrate --seed
```

Migration penambahan unit menghapus foreign key dan kolom unit saat rollback. Migration pembentukan tabel menghapus tabelnya; rollback penuh mengikuti urutan anak ke induk foreign key. Migrate–rollback–migrate telah diperiksa pada SQLite di memori dan MySQL terpisah.

Database lokal telah dipindahkan ke skema ini dengan backup sebelum perubahan. Seluruh 11 baris BOM mempertahankan 16 nilai sumber dan metadata versinya; data SO dan hasil conversion tetap sama. Baseline memiliki 15 migration, diikuti migration Unit, penambahan detail, dan ukuran material BOM. Instalasi lain dengan skema lama memerlukan pemindahan data dan penyelarasan catatan migration terlebih dahulu.

Instalasi dengan baseline yang sudah berjalan cukup menjalankan `php artisan migrate` dan `php artisan db:seed --class=UnitSeeder`. Migration menambah master Unit, kolom nullable, dan ukuran material BOM tanpa mengisi nilai pada BOM lama.

## Satu rencana aktif

Migration `2026_11_05_000005_use_single_active_planning.php` mengganti `planning_cycles` dengan satu baris `planning_state`. Kolom cycle pada periode, SO, dan batch dihapus; `cycle_revision` menjadi `planning_revision`. Bulan periode unik secara global.

SO, qty dan riwayatnya, serta sumber impor dipertahankan. Periode yang sama digabung dan referensi disesuaikan. Metadata cycle lama disimpan pada summary batch. Migrasi menolak SO aktif identik yang tumpang tindih antarcycle sebelum perubahan skema.

Rollback membentuk satu cycle pemulihan; pemisahan cycle lama tidak direkonstruksi. Cadangkan database sebelum upgrade. Migration awal yang membuat cycle tetap dipertahankan sebagai riwayat urutan migrasi, lalu diubah oleh migration ini.

## Calculation Import

Migration `2026_11_06_000001_create_import_calculation_inputs.php` menambahkan tabel `import_calculation_inputs` pada database aplikasi yang sama dengan SO dan BOM. Jalankan `php artisan migrate`; tidak ada koneksi atau database tambahan.

Tabel menyimpan bulan kalender, identitas ERP/UNIT, stok awal manual, target level, dan revision, tanpa data contoh. Satu input unik per bulan/material/UNIT. Forecast, jumlah FG, plan, stock end, dan level aktual dihitung dari SO/BOM terbaru. Input dan audit disimpan dalam satu transaksi database.

Rollback menghapus tabel input. Migrate–rollback–migrate diuji pada SQLite di memori. Panduan lengkap: [Calculation Import](calculation-import.md).

## A3 Report

Satu migration `2026_11_10_000001_create_a3_report_tables.php` membuat seluruh tabel A3: laporan bulanan, baris material, nilai harian, dan hari libur. Beginning stock serta transaksi aktual dikelola langsung oleh A3 tanpa tabel ledger terpisah. Rollback menghapus data A3; cadangkan database sebelum rollback. Lihat [A3 Report](a3-report.md).

## Profil akses Admin, Warehouse, dan Viewer

Profil akses dikelola oleh `RolePermissionSeeder` yang sudah ada, tanpa migration tambahan. Jalankan `php artisan db:seed --class=RolePermissionSeeder --force` pada instalasi lama atau `php artisan migrate --seed --force` pada database baru.

Seeder menambahkan permission A3 dan pembacaan administrasi serta menyelaraskan tiga profil sistem. Staff RMC sistem menjadi Warehouse; akun, password, dan keanggotaan pengguna dipertahankan. Role tambahan tetap tersedia. Pemeriksaan pembaruan profil dan pembatasan akses tersedia melalui `php scripts/check-bom-master.php --access-roles`.

## Tutup bulan Calculation Material

Migration `2026_11_27_000001_create_material_month_closings.php` menambahkan dua tabel kosong: `material_month_closings` untuk siklus penutupan per bulan/SOURCE dan `material_month_closing_lines` untuk saldo aktual serta snapshot per material.

Kunci aktif unik mencegah dua penutupan aktif untuk bulan/SOURCE yang sama; kunci dilepas ketika bulan dibuka kembali. Setiap penutupan ulang membuat siklus baru. Foreign key mempertahankan hubungan snapshot dengan baris A3 sumbernya. Migration tidak mengubah stok awal, transaksi A3, target, SO, atau BOM yang sudah ada.

Jalankan `php artisan migrate`. Rollback menghapus riwayat penutupan dan snapshot; lakukan hanya jika fitur dan ketergantungan kode sudah ditangani. Pemeriksaan migration dan alur penutupan menggunakan SQLite terisolasi melalui `php scripts/check-bom-master.php`.
