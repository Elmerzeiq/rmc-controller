# Arsitektur RMC Control

## Batas modul dan aliran data

```mermaid
flowchart LR
  Browser[Blade + Bootstrap + Vite] --> Route[Auth + Permission middleware]
  Route --> Request[Form Requests]
  Request --> Controller[Controller per modul]
  Controller --> Service[Domain services]
  Service --> DB[(MySQL rmc-controller)]
  Service --> Workbook[PhpSpreadsheet]
  Workbook --> Private[Private source workbook]
  Service --> Audit[Audit logs]
  Controller --> View[Blade components + pagination]
```

Controller mengatur request/response; validasi input ada di Form Request; formula, parsing, perubahan versi, agregasi, dan transaksi berada di Services. MasterController menggunakan metadata terbatas pada config/masters.php untuk keenam CRUD, dengan controller dan Store/Update Request terpisah per domain. View setiap master memakai partial dan komponen bersama.

## Diagram relasi tabel

```mermaid
erDiagram
 USERS ||--o{ ROLE_USER : memiliki
 ROLES ||--o{ ROLE_USER : diberikan
 ROLES ||--o{ PERMISSION_ROLE : mengizinkan
 PERMISSIONS ||--o{ PERMISSION_ROLE : diberikan
 USERS ||--o{ PLANNING_CYCLES : membuat
 PLANNING_CYCLES ||--o{ PLANNING_PERIODS : memiliki
 USERS ||--o{ IMPORT_BATCHES : mengunggah
 PLANNING_CYCLES o|--o{ IMPORT_BATCHES : menampung
 IMPORT_BATCHES ||--o{ IMPORT_BATCH_ROWS : memvalidasi
 IMPORT_BATCHES ||--o{ SALES_ORDER_ROWS : memversikan
 CUSTOMERS ||--o{ SALES_ORDER_ROWS : memesan
 PART_FGS ||--o{ SALES_ORDER_ROWS : mengidentifikasi
 SALES_ORDER_ROWS ||--o{ SALES_ORDER_QUANTITIES : memiliki
 PLANNING_PERIODS ||--o{ SALES_ORDER_QUANTITIES : menentukan
 IMPORT_BATCHES ||--o{ BOM_ITEMS : memversikan
 PLANNING_CYCLES o|--o{ BOM_ITEMS : arsip_lama
 PART_FGS ||--o{ BOM_ITEMS : menggunakan
 MATERIALS ||--o{ BOM_ITEMS : digunakan
 SUPPLIERS o|--o{ BOM_ITEMS : memasok
 UNITS o|--o{ BOM_ITEMS : mengukur
 UNITS o|--o{ MATERIALS : mengukur
 BOM_ITEMS ||--o{ BOM_PERIOD_VALUES : memiliki
 PLANNING_PERIODS ||--o{ BOM_PERIOD_VALUES : menentukan
 PART_FGS ||--o{ FORECAST_MARKETING : diproyeksikan
 PLANNING_CYCLES ||--o{ FORECAST_MARKETING : merencanakan
 PLANNING_PERIODS ||--o{ FORECAST_MARKETING : menentukan
 IMPORT_BATCHES ||--o{ FORECAST_MARKETING : memversikan
 PLANNING_CYCLES ||--o{ CALCULATION_INPUTS : menyimpan
 PLANNING_PERIODS ||--o{ CALCULATION_INPUTS : menentukan
 MATERIALS ||--o{ CALCULATION_INPUTS : dihitung
 SUPPLIERS o|--o{ CALCULATION_INPUTS : dipilih
 PLANNING_CYCLES ||--o{ WAREHOUSE_STOCKS : menyimpan
 PLANNING_PERIODS ||--o{ WAREHOUSE_STOCKS : menentukan
 MATERIALS ||--o{ WAREHOUSE_STOCKS : dialokasikan
 WAREHOUSES ||--o{ WAREHOUSE_STOCKS : menyimpan
 PLANNING_CYCLES ||--o{ CALCULATION_RUNS : menghasilkan
 USERS ||--o{ CALCULATION_RUNS : menjalankan
 CALCULATION_RUNS ||--o{ CALCULATION_RUN_ITEMS : membekukan
 PLANNING_PERIODS ||--o{ CALCULATION_RUN_ITEMS : menentukan
 MATERIALS ||--o{ CALCULATION_RUN_ITEMS : dihitung
 PLANNING_PERIODS o|--o{ CALCULATION_RUN_ITEMS : asal_PO_BEFORE
 USERS o|--o{ AUDIT_LOGS : melakukan
 USERS o|--o{ SESSIONS : masuk
```

Laravel membuat tabel teknis migrations sendiri sebagai repository migration. Ada 27 migration aplikasi, masing-masing membuat tepat satu tabel. Password reset tokens dan sessions dipisah dari migration users bawaan. Tabel cache/jobs tidak diperlukan karena cache/session default file dan proses import sinkron.

## Model dan relasi

Model domain memiliki fillable eksplisit, casts decimal:6/date/datetime/json/boolean yang relevan, serta belongsTo/hasMany/belongsToMany. Relasi:
- User ↔ Role ↔ Permission; User → imports, audit.
- Customer → salesOrderRows.
- PartFg → salesOrderRows, bomItems, forecasts.
- Unit → materials, bomItems; Material → unit, bomItems, inputs, stocks.
- Supplier → bomItems, calculationInputs; Warehouse → stocks.
- PlanningCycle → periods, imports, SO rows, BOM items, calculationRuns, creator.
- PlanningPeriod → cycle, SO quantities, BOM values, calculationInputs.
- ImportBatch → cycle, user, rows, SO rows, BOM items, forecasts.
- ImportBatchRow → batch.
- SalesOrderRow → batch, cycle, customer, FG, quantities; SalesOrderQuantity → row, period.
- BomItem → batch, cycle, FG, material, supplier, unit, periodValues; BomPeriodValue → item, period.
- ForecastMarketing → cycle, period, FG, batch.
- CalculationInput → cycle, period, material, supplier, updater.
- WarehouseStock → cycle, period, material, warehouse.
- CalculationRun → cycle, user, items; CalculationRunItem → run, period, material, supplier, poBeforePeriod.
- AuditLog → user.

DomainModel menyediakan scope active, current, source, search. Scope current dipakai pada detail berversi yang memiliki superseded_at. Controller memuat relasi tabel dengan eager loading; relasi satu record detail dapat dimuat secara langsung.

## Services

| Service | Tanggung jawab |
| --- | --- |
| ExcelHeaderMapper | 7 header SO, 16 header BOM, header forecast, normalisasi spasi/huruf, parser bulan, pemetaan header asli, header hilang/duplikat/bulan diabaikan |
| WorkbookService | Validasi workbook XLS/XLSX, batas dimensi/ekstraksi, worksheet pertama, raw/cached/formatted values tanpa menjalankan formula sumber |
| ImportValidationService | Angka wajib/opsional dan teks, tanpa fallback nol pada sel kosong |
| PlanningPeriodService | Rentang lintas tahun, mode per dataset, coverage aktif, perluasan periode berurutan |
| ImportDiffService | Identitas SO/BOM/forecast, pemetaan nilai lama per bulan, selisih dan identitas terhapus |
| ImportService | Preview, pembentukan master yang diizinkan, idempotency, commit transaksional, supersession bulanan, reprocess |
| SoImportService / BomImportService | Facade domain untuk preview tipe sumber terkait; controller berbagi pipeline ImportService |
| BomManagementService | Preview/revisi/nonaktifkan satu relasi master global dengan histori dan audit |
| BomMasterService | Revision master global, pembentukan referensi BOM, penggantian versi aktif dan invalidasi seluruh siklus |
| BomMasterImportService | Import master BOM tanpa periode; tambah/perbarui berdasarkan FG–material–SOURCE–supplier |
| MaterialRequirementService | Agregasi demand FG × USE berdasarkan cycle/period/material/SOURCE; laporan data tidak cocok |
| BomConversionService | Satu baris per BOM aktif yang cocok dengan ERP FG SO; agregasi qty SO per FG/bulan sebelum dikalikan USE, coverage dan pembacaan export per kelompok |
| PoBeforeRollForwardService | Base Month manual, bulan lanjutan otomatis dari TOTAL, referensi periode sumber, error bila pendahulu belum lengkap |
| CalculationService | Formula BCMath, preview/simpan input + stok, perhitungan horizon secara berurutan, snapshot historis |
| ReportExportService | XLSX dengan header sumber/dinamis, tipe sel eksplisit, export sumber/laporan/perhitungan |
| AuditLogService | Actor, waktu, action, entity, before/after aman; password/token tidak dicatat |
| CycleLockService | MySQL advisory lock penulisan master dan invalidasi revision cycle |

## Versi sumber dan integritas

ImportBatch menyimpan tipe/mode/periode, pemilik, hash SHA-256, original headers, mapping posisi kolom, revision saat preview, summary, dan status/counts. ImportBatchRow menyimpan raw_values sebagai array posisi kolom agar header duplikat/kosong tidak menghilangkan data. normalized_values menyimpan fields yang dipetakan dan months yang terpilih; errors/warnings/differences tersimpan per baris.

SO memisahkan identitas transaksi dan kuantitas bulanan. BOM adalah master global; baris aktif memakai is_current dan is_active, tanpa kewajiban cycle atau nilai bulanan. bom_period_values hanya mempertahankan arsip lama. Forecast Marketing mandiri dan berversi. Revisi SO/Forecast hanya men-supersede periode terpilih; revisi BOM membuat versi relasi master baru tanpa menghapus versi sebelumnya.

SO/Forecast memerlukan periode sebelum upload. SO memilih bulan forecast terlebih dahulu dan memakai bulan yang sama sebagai akhir jika hanya satu bulan dipilih. Template SO berisi 7 identitas dan kolom qty bulan terpilih. Identitas SO tidak lagi bergantung pada kolom status/IMPORT lama; kuantitas identitas lama yang sama dijumlahkan pada preview revisi. BOM memakai form dan template identitas tanpa periode. Commit mengunci cycle, memeriksa revision dan mode lagi, lalu menulis seluruh data dalam satu transaksi. Named lock master lintas siklus melindungi pembentukan kode unik. Jika satu baris gagal, semua insert/update/supersession transaksi itu kembali.

SO–BOM memakai master FG unik yang dibentuk dari BOM dengan pencocokan persis SO.Erp No = BOM.PART NO FG ERP. SO dilarang membuat FG baru dan ditolak bila tidak memiliki relasi BOM aktif. Revision dalam bom_master_state melindungi preview lintas siklus, termasuk SO untuk siklus baru. Penggantian kode master yang sudah berelasi diblokir agar ID relasional tidak menyembunyikan perubahan kunci sumber.

## Input dan hasil

Input PO, ADD, supplier, dan initial_po_before dipisah dari warehouse_stocks dan hasil snapshot. Warehouse stock memakai SOURCE sebagai alokasi stok untuk menghindari agregasi stok fisik yang sama di dua sumber. WH1/WH2 hanya identitas gudang di master.

PO BEFORE otomatis diturunkan dari input PO/ADD sebelumnya setiap kali horizon dihitung; tidak disalin sebagai angka manual ke setiap bulan. Asal MANUAL/AUTO dan FK periode sumber ditampilkan pada hasil berjalan dan dipersistenkan dalam calculation_run_items ketika snapshot dibuat. Dengan ini hasil historis tetap bisa direproduksi tanpa nilai otomatis mutable yang mudah kedaluwarsa.

Setiap perubahan data cycle/input menambah revision. Perubahan master BOM menambah revision master dan seluruh siklus. Snapshot menyimpan revision dan versi formula; jika revision terkini berbeda, tampilan menandai snapshot sebagai historis. Perubahan input tidak menimpa snapshot lama.

## Hak akses dan keamanan

RBAC internal tunggal menggunakan roles, permissions, role_user, permission_role. PermissionMiddleware, AdminMiddleware, dan Laravel Gate berbagi relasi User yang sama. Alias didaftarkan melalui bootstrap/app.php. Tidak diperlukan Policy terpisah karena kebijakan akses modul ditegakkan pada seluruh route dan Form Request.

Route menggunakan auth, permission, binding model eksplisit, CSRF, dan validasi. Keenam master memakai Route::resource dengan izin baca/ubah terpisah. Operasi revisi menggunakan POST preview → POST commit agar konfirmasi tidak melewati preview. Tidak ada endpoint untuk menghapus audit/import/snapshot.

## Antarmuka dan aset

Layout app memiliki sidebar navy, header akun, breadcrumb, flash/errors, footer, dan modal konfirmasi bersama. Guest layout untuk login. Komponen reusable: alert, page-header, card, summary-card, form.input/select/textarea/month-picker, table/actions, status-badge, empty-state, confirm-modal, pagination, cycle-filter.

Tabel lebar memakai horizontal scroll; bulan dibangun dari planning_periods dan diurutkan kronologis. Sidebar tablet dapat dibuka/tutup; pencarian/filter/sort/pagination berjalan di server. Upload memiliki penguncian langkah; aksi submit menampilkan loading. Semua export, form, link, dan tombol memanggil route aplikasi.

## Batas verifikasi

Tidak ada workbook produksi yang diberikan. Contoh dalam docs/samples dilabeli DUMMY dan bukan seed operasional. Pemeriksaan manual dan workbook Excel pembanding disertakan; pemeriksaan kapasitas maksimum, konkurensi banyak pengguna, browser lain, dan seluruh variasi template produksi perlu dilakukan dengan sumber perusahaan.

