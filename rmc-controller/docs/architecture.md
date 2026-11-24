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
  Conversion --> Export[Tabel dan export Excel]
```

## Penyimpanan

- `planning_state` berisi satu baris ID 1 dengan revision global untuk mencegah penyimpanan preview kedaluwarsa.
- `planning_periods.month` unik secara global. Periode dibuat saat penyimpanan SO, tanpa membuat data pada GET atau preview.
- `sales_order_rows` menyimpan tujuh identitas sumber. `sales_order_quantities` menyimpan qty per periode dan riwayat melalui `superseded_at`.
- `import_batches` dan `import_batch_rows` menyimpan sumber, mapping, preview, hasil commit, dan revision. Metadata cycle lama disimpan dalam summary batch saat migrasi.
- `bom_master` menyimpan seluruh atribut BOM dan versinya. Master kategori hanya menyimpan nama; input manual atau import BOM dapat mendaftarkan kategori baru saat commit.
- `units` menyimpan satuan.

Matching ERP memakai nilai string secara tepat. Identitas SO terdiri dari Customer Code, Destination, Erp No, PART NO., dan Model Code. Qty seluruh destination dijumlahkan sebelum dihitung kebutuhan setiap relasi BOM sebagai qty × USE, dibagi UKURAN MATERIAL jika terisi, lalu dikalikan RASIO NG bila terisi dan bukan nol. RASIO NG kosong atau nol tidak mengubah kebutuhan setelah pembagian ukuran.

## Penulisan dan revisi

`PlanningLockService` memakai named lock MySQL `rmc_master_write` untuk menyerialkan penulisan master, SO, dan draft. Transaksi mencakup perubahan data, audit, serta revision. Perubahan master membatalkan preview lama; revision input melindungi input Calculation Import dan laporan A3.

Mode SO tersedia sebagai Tambah/perbarui SO, Tambah bulan, dan Revisi bulan. Aturan rinci ada pada [panduan import SO](so-import.md). Data SO, conversion, akumulasi, dan calculation tidak memerlukan parameter cycle.

Route memakai middleware Laravel `auth` dan `can`. `import.view` mengizinkan pembacaan/ekspor SO dan perhitungan, `import.manage` mengizinkan inputnya, serta `master.view/master.manage` mengatur master. A3 memakai `a3.view/a3.manage` tersendiri agar Warehouse tidak mendapat akses modul lain. `users.view` dan `roles.view` mengizinkan daftar/detail administrasi; pengelolaan pengguna/role dan penghapusan SO/master memerlukan Admin aktif.

Profil sistem tetap: Admin memiliki seluruh akses, Warehouse hanya melihat dan mengelola A3, sedangkan Viewer mendapat seluruh permission `.view` tanpa izin perubahan. Akun nonaktif tidak mendapat izin. Menu dan kontrol Blade mengikuti Gate yang sama dengan backend. Role tambahan tetap didukung; permission beberapa role digabungkan. Upgrade mengganti Staff RMC sistem menjadi Warehouse tanpa mengganti akun atau password.

## Verifikasi

`php scripts/check-bom-master.php` menggunakan SQLite di memori dan direktori sementara. Pemeriksaan mencakup migrasi baru/rollback/upgrade lama, konflik data lama, mode import, input manual, revision, perhitungan lintas tahun, export, akses HTTP, serta master kategori dan unit. Database operasional tidak dipakai oleh skrip tersebut.

