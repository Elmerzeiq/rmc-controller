# Arsitektur RMC Control

Lingkup aktif: SO, BOM Master, dan BOM Conversion. BOM mempunyai satu tabel `bom_master` dengan 16 kolom data sesuai sumber. Tidak ada master customer, supplier, FG, material, satuan, atau state BOM terpisah.

## Alur data

```mermaid
flowchart LR
  Workbook[Excel BOM / input manual: 16 kolom] --> Master[(bom_master)]
  SO[Excel SO per bulan] --> Validation[ERP FG harus ada pada BOM aktif]
  Master --> Validation
  Validation --> Orders[(sales_order_rows + quantities)]
  Master --> Conversion[BOM Conversion]
  Orders --> Conversion
  Conversion --> Result[Total qty SO FG/bulan × USE]
  Result --> Output[Tabel dan export Excel]
```

Supplier, FG, dan material adalah nilai pada masing-masing baris BOM. Satu ERP FG dapat mempunyai banyak baris material dengan USE berbeda. Identitas komposisi memakai ERP FG, ERP material, SOURCE, dan nama supplier. Satu customer/model yang sama dapat muncul pada beberapa baris sesuai workbook; pengeditan satu baris hanya mengubah versi baris tersebut.

## Penyimpanan

```mermaid
erDiagram
 USERS ||--o{ IMPORT_BATCHES : mengunggah
 IMPORT_BATCHES ||--o{ IMPORT_BATCH_ROWS : menyimpan_sumber
 IMPORT_BATCHES ||--o{ BOM_MASTER : memversikan
 IMPORT_BATCHES ||--o{ SALES_ORDER_ROWS : memversikan
 PLANNING_CYCLES ||--o{ SALES_ORDER_ROWS : mengelompokkan
 PLANNING_CYCLES ||--o{ PLANNING_PERIODS : memiliki
 SALES_ORDER_ROWS ||--o{ SALES_ORDER_QUANTITIES : mempunyai
 PLANNING_PERIODS ||--o{ SALES_ORDER_QUANTITIES : menentukan_bulan
 USERS o|--o{ AUDIT_LOGS : mencatat
```

Matching SO/BOM menggunakan string ERP secara langsung, tanpa foreign key FG/material/supplier/customer. Customer pada BOM berada pada kolom `customer`; kode/nama customer dari SO disimpan pada baris SO tanpa mengubah nilai CUSTOMER BOM. Keduanya mempertahankan data sumber masing-masing. Enam kolom teknis BOM menyimpan ID, asal batch, versi/status aktif, dan timestamps. File/header/nilai mentah tetap disimpan pada riwayat import. Revisi menambah versi BOM; versi lama tetap ada pada tabel yang sama. SO memisahkan identitas dan qty bulanan agar revisi sebagian bulan tidak menimpa bulan lain.

Framework tetap memakai users, roles/permissions beserta pivot, sesi, token reset password, dan catatan migration. Total akhir: 16 tabel dari 15 migration.

## Service

| Service | Tanggung jawab |
| --- | --- |
| BomMasterService | Validasi 16 nilai, identitas, versi baris, dan revision dari audit |
| BomMasterImportService | Preview/commit Excel langsung ke bom_master |
| BomManagementService | Preview, input/edit manual, dan nonaktifkan baris |
| ImportService | Preview/commit/reprocess SO dengan referensi ERP BOM langsung |
| BomConversionService | Jumlah qty SO per ERP FG/bulan × USE setiap baris BOM |
| PlanningPeriodService / ImportDiffService | Periode SO dan perbandingan revisi |
| WorkbookService / ExcelHeaderMapper | Workbook serta 16 header BOM dan 7 header SO |
| ReportExportService | Export sumber, master, dan hasil conversion |
| CycleLockService / AuditLogService | Lock penulisan dan riwayat perubahan |

Seluruh route bisnis memakai middleware bawaan `auth` dan `can`. Gate permission memanggil `User::hasPermission`, sedangkan Gate `admin` mensyaratkan pengguna aktif dengan role Admin. Gate didefinisikan di `AppServiceProvider`; tidak ada middleware custom aplikasi. Konfigurasi redirect tamu menuju login berada di `bootstrap/app.php`, sesuai struktur Laravel 12.

Perubahan master diserialkan melalui named lock MySQL dan transaksi. ID audit terbaru dengan action `bom.master_changed` menjadi revision global; preview lama ditolak setelah perubahan, termasuk nonaktifkan BOM. Audit dan revisi ditulis dalam transaksi yang sama sehingga commit gagal tidak meninggalkan perubahan sebagian.

## Verifikasi

Pemeriksaan pemakaian file menemukan seluruh 12 controller dan 12 model yang tersisa terhubung ke route, pewarisan, atau relasi aktif. Controller/model customer, supplier, FG, material, warehouse, forecast, dan calculation lama tidak lagi tersedia. `PlanningCycleController`, `PlanningCycle`, dan `PlanningPeriod` masih mendukung periode SO; `ImportController`, `ImportBatch`, dan `ImportBatchRow` masih menangani preview/commit serta riwayat SO/BOM.

Service pembungkus `SoImportService` dan `BomImportService`, serta enum `Source`, `ImportType`, dan `ImportMode` dihapus karena tidak mempunyai pemanggil. Controller import menggunakan `ImportService` dan `BomMasterImportService` yang aktif.

`php scripts/check-bom-master.php` memakai SQLite `:memory:` dan direktori sementara. Pemeriksaan meliputi skema tunggal, migrate/rollback, seed, import/revisi, ketepatan ERP tanpa ID FG, desimal, SOURCE/supplier, rollback transaksi, preview kedaluwarsa, conversion/export, permission, dan render halaman. Named lock MySQL diganti callback pada pengujian SQLite; MySQL lokal juga diperiksa terpisah.
