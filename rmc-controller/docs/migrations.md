# Migration terpisah per tabel

Urutan berikut dipakai pada database MySQL kosong. Semua file berada di database/migrations. 27 migration awal membuat tabel terpisah; migration ke-28 mengubah BOM menjadi master tetap dan menambah state revision. Tidak ada kolom per nama bulan. ID dan timestamps tersedia pada tabel domain/pivot; password_reset_tokens dan sessions menggunakan primary key teknis Laravel.

Semua foreign key domain memakai **RESTRICT ON DELETE** agar sumber, input, dan snapshot historis tidak ikut terhapus. Hanya sessions.user_id yang memakai SET NULL karena sesi teknis boleh kehilangan relasi akun. MySQL otomatis mengindeks foreign key; indeks tambahan untuk pencocokan, pencarian versi, dan identitas unik disebut di bawah.

## 1. 0001_01_01_000000_create_users_table.php

**Tabel users:** akun autentikasi dengan name, email unik, password hash, is_active, email_verified_at, remember_token, timestamps. Semua relasi actor menunjuk tabel ini. Password tidak diikutkan serialisasi atau audit.

## 2. 2026_01_01_000001_create_password_reset_tokens_table.php

**Tabel password_reset_tokens:** Token reset password Laravel disimpan terpisah dari akun; belum ada flow reset email pada UI.

Field penting: `email`, `token`, `created_at`.

## 3. 2026_01_01_000002_create_sessions_table.php

**Tabel sessions:** Session Laravel opsional bila SESSION_DRIVER=database. Konfigurasi awal memakai file.

Field penting: `id`, `user_id`, `ip_address`, `user_agent`, `payload`.

Relasi berindeks: `user_id` → nullable, SET NULL.

## 4. 2026_01_01_000003_create_roles_table.php

**Tabel roles:** Role internal tunggal, termasuk Admin, Staff RMC, Viewer; nama unik, is_system menjaga nama role sistem.

Field penting: `name`, `is_system`.

Indeks unik: `name`.

## 5. 2026_01_01_000004_create_permissions_table.php

**Tabel permissions:** Katalog izin modul aplikasi; nama unik dan label Indonesia.

Field penting: `name`, `label`.

Indeks unik: `name`.

## 6. 2026_01_01_000005_create_role_user_table.php

**Tabel role_user:** Pivot penugasan role pengguna; pasangan user_id + role_id unik.

Field penting: `user_id`, `role_id`.

Relasi berindeks: `user_id` → RESTRICT; `role_id` → RESTRICT.

Indeks unik: `[user_id,role_id]`.

## 7. 2026_01_01_000006_create_permission_role_table.php

**Tabel permission_role:** Pivot izin role; pasangan role_id + permission_id unik.

Field penting: `role_id`, `permission_id`.

Relasi berindeks: `role_id` → RESTRICT; `permission_id` → RESTRICT.

Indeks unik: `[role_id,permission_id]`.

## 8. 2026_01_01_000007_create_customers_table.php

**Tabel customers:** Master Customer Code unik dan Customer Name. default_destination opsional; destination transaksi tetap disimpan pada SO.

Field penting: `customer_code`, `customer_name`, `default_destination`, `is_active`.

Indeks unik: `customer_code`.

## 9. 2026_01_01_000008_create_units_table.php

**Tabel units:** Kode UNIT mentah unik, nama opsional, status aplikasi. Tidak ada konversi otomatis.

Field penting: `unit_code`, `unit_name`, `is_active`.

Indeks unik: `unit_code`.

## 10. 2026_01_01_000009_create_warehouses_table.php

**Tabel warehouses:** Identitas gudang; kode unik, seed WH1/WH2. Tidak memuat stok aktual.

Field penting: `warehouse_code`, `warehouse_name`, `is_active`.

Indeks unik: `warehouse_code`.

## 11. 2026_01_01_000010_create_suppliers_table.php

**Tabel suppliers:** Nama SUPPLIER unik dan kode opsional unik, kontak/alamat, status aplikasi; nama sumber tetap berada pada BOM.

Field penting: `supplier_code`, `supplier_name`, `contact`, `address`, `is_active`.

Indeks unik: `supplier_code`; `supplier_name`.

## 12. 2026_01_01_000011_create_part_fgs_table.php

**Tabel part_fgs:** Identitas FG dan ERP unik yang menjadi jangkar pencocokan SO–BOM. raw_values menjaga sumber ambigu.

Field penting: `div`, `model_name`, `model_code`, `part_no_fg`, `part_no_fg_erp`, `part_name`, `raw_values`, `is_active`.

Indeks unik: `part_no_fg_erp`.

## 13. 2026_01_01_000012_create_materials_table.php

**Tabel materials:** Material PART NO ERP unik, atribut mentah STATUS/CATEGORY/SNP/UNIT. SOURCE/SUPPLIER/USE disimpan pada BOM.

Field penting: `part_no_erp`, `part_no_old`, `category`, `status`, `snp`, `unit_id`, `unit_raw`, `is_active`.

Relasi berindeks: `unit_id` → RESTRICT.

Indeks unik: `part_no_erp`.

## 14. 2026_01_01_000013_create_planning_cycles_table.php

**Tabel planning_cycles:** Siklus independen dengan rentang awal/akhir, pembuat, status, dan revision optimistis.

Field penting: `name`, `base_month`, `end_month`, `is_active`, `revision`, `created_by`.

Relasi berindeks: `created_by` → RESTRICT.

Indeks unik: `name`.

## 15. 2026_01_01_000014_create_planning_periods_table.php

**Tabel planning_periods:** Satu baris per awal bulan dalam cycle; pasangan planning_cycle_id + month unik.

Field penting: `planning_cycle_id`, `month`.

Relasi berindeks: `planning_cycle_id` → RESTRICT.

Indeks unik: `[planning_cycle_id,month]`.

## 16. 2026_01_01_000015_create_import_batches_table.php

**Tabel import_batches:** Audit workbook/versi/proses: hash file, original headers, mapping, summary, mode/status, periode, counts, actor, revision dan waktu commit.

Field penting: `planning_cycle_id`, `user_id`, `type`, `mode`, `status`, `base_month`, `end_month`, `cycle_name`, `filename`, `stored_path`, `file_hash`, `cycle_revision`, `headers`, `header_mapping`, `summary`, `total_rows`, `valid_rows`, `failed_rows`, `committed_at`, `failure_message`.

Relasi berindeks: `planning_cycle_id` → RESTRICT; `user_id` → RESTRICT.

Indeks tambahan: `status`; `file_hash`.

## 17. 2026_01_01_000016_create_import_batch_rows_table.php

**Tabel import_batch_rows:** Preview dan hasil per baris, raw_values positional, normalized_values, errors/warnings/differences; batch + line_number unik.

Field penting: `import_batch_id`, `line_number`, `status`, `raw_values`, `normalized_values`, `errors`, `warnings`, `differences`.

Relasi berindeks: `import_batch_id` → RESTRICT.

Indeks unik: `[import_batch_id,line_number]`.

## 18. 2026_01_01_000017_create_sales_order_rows_table.php

**Tabel sales_order_rows:** Seluruh 11 header identitas/status SO, destination transaksi, relasi customer/FG/cycle/batch, dan raw_values.

Field penting: `import_batch_id`, `planning_cycle_id`, `customer_id`, `part_fg_id`, `source_line`, `customer_code`, `customer_name`, `destination`, `model_name`, `model_code`, `part_no`, `erp_no`, `part_name`, `status_1`, `status_2`, `import`, `raw_values`.

Relasi berindeks: `import_batch_id` → RESTRICT; `planning_cycle_id` → RESTRICT; `customer_id` → RESTRICT; `part_fg_id` → RESTRICT.

Indeks tambahan: `erp_no`.

## 19. 2026_01_01_000018_create_sales_order_quantities_table.php

**Tabel sales_order_quantities:** Kuantitas SO per baris dan planning period. Kombinasi SO row + period unik; superseded_at menjaga versi bulanan.

Field penting: `sales_order_row_id`, `planning_period_id`, `quantity`, `superseded_at`.

Relasi berindeks: `sales_order_row_id` → RESTRICT; `planning_period_id` → RESTRICT.

Indeks unik: `[sales_order_row_id,planning_period_id],so_row_period_unique`.

Indeks tambahan: `superseded_at`.

## 20. 2026_01_01_000019_create_bom_items_table.php

**Tabel bom_items:** Atribut non-bulanan BOM lengkap, hubungan FG/material/supplier/unit/cycle/batch, SOURCE, USE, RASIO NG, raw_values, serta status aplikasi.

Field penting: `import_batch_id`, `planning_cycle_id`, `part_fg_id`, `material_id`, `supplier_id`, `unit_id`, `no`, `div`, `customer`, `model_name`, `model_code`, `part_no_fg`, `part_no_fg_erp`, `validasi_so`, `source`, `supplier_raw`, `status`, `category`, `part_no_erp`, `part_no_old`, `snp`, `use`, `rasio_ng`, `unit_raw`, `raw_values`, `is_active`.

Relasi berindeks: `import_batch_id` → RESTRICT; `planning_cycle_id` → RESTRICT; `part_fg_id` → RESTRICT; `material_id` → RESTRICT; `supplier_id` → RESTRICT; `unit_id` → RESTRICT.

Indeks tambahan: `part_no_fg_erp`; `source`; `part_no_erp`.

## 21. 2026_01_01_000020_create_bom_period_values_table.php

**Tabel bom_period_values:** FORECAST FG dan kebutuhan material sumber per BOM item/periode. Pasangan item + period unik; versi lama ditandai superseded_at.

Field penting: `bom_item_id`, `planning_period_id`, `forecast_fg`, `material_requirement`, `superseded_at`.

Relasi berindeks: `bom_item_id` → RESTRICT; `planning_period_id` → RESTRICT.

Indeks unik: `[bom_item_id,planning_period_id]`.

Indeks tambahan: `superseded_at`.

## 22. 2026_01_01_000021_create_forecast_marketing_table.php

**Tabel forecast_marketing:** Forecast mandiri per FG/periode/cycle/batch; indexed lookup cycle + period + FG. Banyak versi historis diizinkan; satu versi aktif dijaga oleh cycle lock.

Field penting: `planning_cycle_id`, `planning_period_id`, `part_fg_id`, `import_batch_id`, `quantity`, `raw_values`, `superseded_at`.

Relasi berindeks: `planning_cycle_id` → RESTRICT; `planning_period_id` → RESTRICT; `part_fg_id` → RESTRICT; `import_batch_id` → RESTRICT.

Indeks tambahan: `superseded_at`; `[planning_cycle_id,planning_period_id,part_fg_id],forecast_lookup`.

## 23. 2026_01_01_000022_create_calculation_inputs_table.php

**Tabel calculation_inputs:** Input PO, ADD, initial_po_before, supplier dan updater. Unik pada cycle + period + material + SOURCE. Tidak menyimpan hasil formula sebagai input.

Field penting: `planning_cycle_id`, `planning_period_id`, `material_id`, `source`, `supplier_id`, `initial_po_before`, `po`, `add`, `updated_by`.

Relasi berindeks: `planning_cycle_id` → RESTRICT; `planning_period_id` → RESTRICT; `material_id` → RESTRICT; `supplier_id` → RESTRICT; `updated_by` → RESTRICT.

Indeks unik: `[planning_cycle_id,planning_period_id,material_id,source],calculation_input_unique`.

## 24. 2026_01_01_000023_create_warehouse_stocks_table.php

**Tabel warehouse_stocks:** Stok material per cycle/period/warehouse/SOURCE sebagai alokasi stok; kombinasi kelima dimensi unik.

Field penting: `planning_cycle_id`, `planning_period_id`, `material_id`, `source`, `warehouse_id`, `quantity`.

Relasi berindeks: `planning_cycle_id` → RESTRICT; `planning_period_id` → RESTRICT; `material_id` → RESTRICT; `warehouse_id` → RESTRICT.

Indeks unik: `[planning_cycle_id,planning_period_id,material_id,source,warehouse_id],warehouse_stock_unique`.

## 25. 2026_01_01_000024_create_calculation_runs_table.php

**Tabel calculation_runs:** Snapshot proses dan revisi cycle, actor, SOURCE, demand_basis, warnings, versi formula; tidak ditimpa oleh run baru.

Field penting: `planning_cycle_id`, `user_id`, `source`, `demand_basis`, `cycle_revision`, `warnings`, `formula_version`.

Relasi berindeks: `planning_cycle_id` → RESTRICT; `user_id` → RESTRICT.

## 26. 2026_01_01_000025_create_calculation_run_items_table.php

**Tabel calculation_run_items:** Nilai formula JSON pada run/material/periode, supplier, asal PO BEFORE dan FK periode sumber. Pasangan run + period + material unik.

Field penting: `calculation_run_id`, `planning_period_id`, `material_id`, `supplier_id`, `po_before_origin`, `po_before_period_id`, `values`.

Relasi berindeks: `calculation_run_id` → RESTRICT; `planning_period_id` → RESTRICT; `material_id` → RESTRICT; `supplier_id` → RESTRICT; `po_before_period_id` → RESTRICT.

Indeks unik: `[calculation_run_id,planning_period_id,material_id],run_item_unique`.

## 27. 2026_01_01_000026_create_audit_logs_table.php

**Tabel audit_logs:** Aktivitas user/action/entity, before/after yang aman, IP dan timestamps. Tidak ada endpoint penghapusan.

Field penting: `user_id`, `action`, `entity_type`, `entity_id`, `before`, `after`, `ip_address`.

Relasi berindeks: `user_id` → RESTRICT.

Indeks tambahan: `action`; `entity_id`.

## Alasan pemisahan dan versi

- SO identity dipisah dari quantities agar destination/status tidak hilang dan setiap bulan bisa direvisi sendiri.
- BOM item dipisah dari monthly values agar atribut SOURCE/SUPPLIER/USE tidak salah menjadi master global, serta horizon tidak memerlukan ALTER TABLE.
- Warehouse stock dipisah dari gudang dan input PO agar stok terikat periode, material, SOURCE dan gudang; master tidak menjadi tempat angka stok mutable.
- Forecast Marketing mandiri karena basis demand dapat dipilih terpisah dari SO/BOM.
- Input operasional dipisah dari snapshot agar angka manual dan hasil tidak saling menimpa.
- Import batch/rows dipisah dari SO/BOM/forecast agar preview invalid tetap tercatat tanpa menciptakan data operasional.
- Superseded detail tidak dihapus. Index current memakai superseded_at; unique identity domain tidak memasukkan bulan sebagai kolom fisik.
- Pivot RBAC dipisah per file sesuai ketentuan; tidak ada migration Spatie gabungan atau dua sistem izin.
- Tabel teknis migrations dibuat otomatis oleh Laravel, bukan digabungkan ke migration domain.

Semua 27 migration telah dijalankan dari database lokal kosong; lihat catatan pemeriksaan manual untuk kondisi verifikasi akhir.


## 28. 2026_10_31_000027_make_bom_a_reusable_master.php

Mengubah BOM menjadi master global: menambah `bom_items.is_current`, membuat `planning_cycle_id` nullable, serta membuat rentang bulan batch nullable. Menambah `import_batches.bom_revision` dan tabel singleton `bom_master_state(id, revision)` untuk pemeriksaan preview lintas siklus.

Dataset BOM pada periode current terbaru dipromosikan menjadi master awal, satu versi per FG/material/SOURCE/supplier. Seluruh record/nilai periode lama tetap disimpan. Siklus dinaikkan revision-nya agar snapshot terdahulu ditandai historis. Detail perilaku dan rollback tersedia pada [master BOM](bom-master.md).
