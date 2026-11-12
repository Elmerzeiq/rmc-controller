# Arsitektur RMC Control

Aplikasi memakai satu rencana aktif dan periode bulanan global. Tidak ada pengelompokan planning cycle.

## Alur data

```mermaid
flowchart LR
  BOM[Excel BOM atau input manual] --> Master[(bom_master)]
  SO[Excel SO atau input manual] --> Preview[Validasi dan preview]
  Master --> Preview
  Preview --> Orders[(sales_order_rows + quantities)]
  Months[(planning_periods)] --> Orders
  Master --> Conversion[BOM Conversion: qty SO × USE ÷ ukuran material × RASIO NG bila nonzero]
  Orders --> Conversion
  Conversion --> Accum[Akumulasi per material, SOURCE dan UNIT]
  Accum --> Local[Calculation Local]
  Conversion --> Export[Tabel dan export Excel]
```

## Penyimpanan

- `planning_state` berisi satu baris ID 1 dengan revision global untuk mencegah penyimpanan preview kedaluwarsa.
- `planning_periods.month` unik secara global. Periode dibuat saat penyimpanan SO, tanpa membuat data pada GET atau preview.
- `sales_order_rows` menyimpan tujuh identitas sumber. `sales_order_quantities` menyimpan qty per periode dan riwayat melalui `superseded_at`.
- `import_batches` dan `import_batch_rows` menyimpan sumber, mapping, preview, hasil commit, dan revision. Metadata cycle lama disimpan dalam summary batch saat migrasi.
- `bom_master` menyimpan seluruh atribut BOM dan versinya. Master kategori hanya menyimpan nama; input manual atau import BOM dapat mendaftarkan kategori baru saat commit.
- `units` menyimpan satuan. Calculation Local mengelompokkan stok/PO berdasarkan ERP material dan UNIT, dengan draft hari kerja per bulan.
- `local_calculation_plans` dan `local_calculation_inputs` menyimpan draft; PO BEFORE membaca total PO bulan kalender sebelumnya, FC+1/FC+2 membaca dua bulan berikutnya.

Matching ERP memakai nilai string secara tepat. Identitas SO terdiri dari Customer Code, Destination, Erp No, PART NO., dan Model Code. Qty seluruh destination dijumlahkan sebelum dihitung kebutuhan setiap relasi BOM sebagai qty × USE, dibagi UKURAN MATERIAL jika terisi, lalu dikalikan RASIO NG bila terisi dan bukan nol. RASIO NG kosong atau nol tidak mengubah kebutuhan setelah pembagian ukuran.

## Penulisan dan revisi

`PlanningLockService` memakai named lock MySQL `rmc_master_write` untuk menyerialkan penulisan master, SO, dan draft. Transaksi mencakup perubahan data, audit, serta revision. Perubahan master membatalkan preview lama; revision draft melindungi input stok dan PO.

Mode SO tersedia sebagai Tambah/perbarui SO, Tambah bulan, dan Revisi bulan. Aturan rinci ada pada [panduan import SO](so-import.md). Data SO, conversion, akumulasi, dan calculation tidak memerlukan parameter cycle.

Route memakai middleware Laravel `auth` dan `can`. `import.view` mengizinkan pembacaan/ekspor, `import.manage` mengizinkan input, dan penghapusan SO/master memerlukan Admin aktif.

## Verifikasi

`php scripts/check-bom-master.php` menggunakan SQLite di memori dan direktori sementara. Pemeriksaan mencakup migrasi baru/rollback/upgrade lama, konflik data lama, mode import, input manual, revision, perhitungan lintas tahun, export, akses HTTP, serta master kategori dan unit. Database operasional tidak dipakai oleh skrip tersebut.
