# Lanjutan pengujian skenario - 26 November 2026

Pengujian dijalankan pada commit `0f7d7e4` menggunakan PHP 8.3.33, tanggal 26 November 2026 (Asia/Jakarta). Seluruh skrip berikut selesai dengan exit code 0.

| Perintah | Hasil aktual |
| --- | --- |
| `php scripts/check-bom-master.php` | 1.399 pemeriksaan lulus |
| `php scripts/check-a3-report.php` | 84 pemeriksaan lulus |
| `php scripts/check-notifications.php` | 69 pemeriksaan lulus |
| `php scripts/check-admin-seeder.php` | 24 pemeriksaan lulus |
| Syntax PHP pada app, bootstrap, config, database, routes, scripts, dan artisan | 168 file valid; 0 gagal |
| Syntax hasil kompilasi Blade yang tersedia setelah pengujian | 122 file valid; 0 gagal |

Total: **1.576 pemeriksaan integrasi lulus; tidak ada skrip yang gagal**.

Cakupan skenario yang dijalankan:

- SO/BOM: migration dan rollback, import/manual/revisi, validasi wajib, preview lama, transaksi, export, kategori, referensi master, Unit, Calculation Material, serta akses Admin/Warehouse/Viewer.
- Master Unit: normalisasi kode, duplikasi, validasi, CRUD sesuai izin, relasi UNIT pada BOM, perlindungan unit yang dipakai, dan header UNIT pada import/export.
- Fixture 500 material: proyeksi dihitung untuk 20 baris pada halaman dan 1 baris setelah filter; SO dibaca sekali lintas chunk BOM Conversion. Ini pemeriksaan pola pemrosesan, bukan benchmark waktu atau kapasitas maksimum.
- A3: saldo harian dan rollover lintas bulan; perubahan mundur ditolak bila membuat saldo negatif pada hari mana pun di bulan berjalan atau berikutnya, termasuk saat saldo akhir kembali positif. Penolakan mempertahankan nilai harian, stok awal, revision, dan audit. Saldo tepat nol diterima, sedangkan kelebihan pengeluaran 0,000001 ditolak.
- A3 lintas bulan/tahun: rentang terbalik dan bulan forecast yang hilang ditolak, tanggal 29 Februari ditampilkan, serta material yang baru muncul di bulan berikutnya tetap selaras. Pengujian SO/BOM juga menjalankan impor Actual Out dan Schedule Receipt.
- Notifikasi: pemicu SO/BOM/A3, akses pengguna, feed/riwayat, baca/hapus, serta pencegahan muncul kembali alert aktif setelah penghapusan.
- Admin awal: instalasi dengan seed, login, password hash, validasi konfigurasi, serta seed ulang yang mempertahankan akun, password, dan status aktif/nonaktif.

## Rencana UAT: Adjustment STO sebagai basis PO

Skenario ini merupakan kebutuhan verifikasi berikutnya dan **belum dinyatakan terimplementasi atau teruji**:

- Input Adjustment STO di A3 harus menyimpan tanggal dan alasan, tercatat pada audit, serta menghasilkan ON HAND terkoreksi.
- Setelah bulan ditutup, Calculation Material menggunakan ON HAND A3 terkoreksi sebagai stok awal untuk menghitung ulang PO periode berikutnya. Tampilkan penanda **Basis Stok: Proyeksi/Aktual STO** agar basis yang dipakai jelas.
- Verifikasi rumus PO: kebutuhan = (Target Level × USE bulan berikutnya) + USE bulan berjalan − ON HAND terkoreksi; Plan PO dibulatkan ke atas sesuai SNP.
- Verifikasi estimasi stok end = ON HAND terkoreksi + Plan PO − USE bulan berjalan; Level Stock = estimasi stok end ÷ USE bulan berikutnya; Level Aktual = ON HAND A3 ÷ USE bulan berikutnya.
- Uji perubahan adjustment bertanggal, saldo terkoreksi, audit, dan hasil PO; pastikan periode yang masih terbuka tetap memakai proyeksi.

Data sintetis memakai SQLite `:memory:`; workbook uji memakai direktori sementara. Database operasional tidak dipakai oleh skrip pengujian. Named lock MySQL diganti callback dalam pengujian ini. Browser interaktif, workbook produksi, dan konkurensi MySQL belum diverifikasi pada sesi ini.

## Verifikasi notifikasi perubahan A3 - 26 November 2026

- `php scripts/check-notifications.php`: **92 pemeriksaan lulus**, mencakup pembuatan dan perubahan report A3, pengaturan material, nilai harian, import Actual Out/Schedule Receipt, hari libur, rollover stok, detail PART NO ERP dan qty sebelum/sesudah/selisih pada feed dan riwayat, penerima berizin A3 (termasuk role Warehouse), tautan ke report, perubahan identik, dan rollback transaksi.
- `php scripts/check-a3-report.php`: **84 pemeriksaan lulus**; `php scripts/check-bom-master.php`: **1.399 pemeriksaan lulus**.
- Pint memvalidasi format PHP, `php artisan view:cache` berhasil dan cache view dibersihkan, serta `npm.cmd run build` berhasil menerbitkan aset lokal.

---

# Calculation Import dengan migration pada database aplikasi - 6 November 2026

- Calculation Import memakai migration standar `database/migrations/2026_11_06_000001_create_import_calculation_inputs.php`, dijalankan lewat `php artisan migrate`.
- Tabel `import_calculation_inputs` berada pada database utama `rmc-controller`. Koneksi, variabel konfigurasi, script pembuat database terpisah, dan subfolder migration khusus dihapus.
- **1 input yang sudah ada dipertahankan** beserta ID, nilai stok/target, revision, dan timestamp; checksum data sebelum/sesudah pemindahan cocok. Database terpisah yang dibuat sebelumnya sudah dihapus setelah verifikasi salinan.
- **291 pemeriksaan integrasi lulus** pada SQLite di memori, termasuk migrate–rollback–migrate otomatis, perhitungan, jumlah FG, stale form, export, dan hak akses.
- **14 pemeriksaan MySQL lulus**, termasuk halaman/form/export, kecocokan forecast/FG, penyimpanan pada database utama, dan rollback input/audit.
- Database utama kini memiliki **21 tabel**. Tabel baru hanya `import_calculation_inputs`; data seluruh tabel sebelumnya tetap sama, dengan catatan `migrations` bertambah.

---

# Verifikasi penghapusan Calculation Import dan Transaksi Stok - 6 November 2026

- Menu, route, controller, request, model, service, view, export, dokumentasi fitur, dan pengujian khusus kedua modul dihapus.
- Migration pembuat tabel kedua modul dan file `remove_import_calculation_tables` dihapus. Tidak ada database, tabel, atau migration baru.
- Dua tabel stok dihapus langsung dari database lokal `rmc-controller`; tiga tabel perhitungan impor sudah dihapus pada langkah sebelumnya. Tiga catatan migration terkait dibersihkan.
- **216 pemeriksaan integrasi lulus** pada SQLite di memori, termasuk instalasi baru, rollback, endpoint yang dihapus, SO, BOM, kategori.
- **23 pemeriksaan MySQL lulus**, mencakup halaman, export, endpoint 404, ketiadaan lima tabel modul, serta catatan migration yang dibersihkan.
- Database lokal kini berisi **20 tabel**. Fingerprint data **19 tabel lainnya tetap sama**; hanya catatan `migrations` yang berubah.

---

# Verifikasi satu rencana aktif - 5 November 2026

- `php scripts/check-bom-master.php`: **196 pemeriksaan lulus** pada SQLite di memori, mencakup migrasi baru/rollback/upgrade, konflik rencana lama, tiga mode SO, input manual, revision, rollback transaksi, export, permission, kategori, dan unit.
- **29 pemeriksaan HTTP dan export MySQL lulus** dengan data lokal. Halaman tidak lagi memuat pemilihan cycle; route `/cycles` menghasilkan 404.
- **10 pemeriksaan JavaScript form import lulus**: upload terkunci sebelum periode dipilih, bulan akhir otomatis, rentang khusus, tiga mode, dan tautan template.
- Syntax **98 file PHP** lulus, Blade berhasil dikompilasi, aset lokal diterbitkan, dan perubahan PHP lolos Pint.
- Database dicadangkan sebelum migrasi. Fingerprint kolom bisnis pada **18 tabel cocok** sebelum/sesudah perubahan skema: **2 baris SO**, **10 qty termasuk riwayat (7 aktif)**, **22 baris BOM**, serta **7 periode** tetap tersedia. Revision rencana menjadi **22**.
- `planning_cycles` diganti satu baris `planning_state`; bulan pada `planning_periods` unik secara global. Metadata cycle lama disimpan pada summary batch.

Hasil di bawah merupakan riwayat pemeriksaan sebelum perubahan arsitektur ini.

---

# Verifikasi Akumulasi Material - 3 November 2026

- `php scripts/check-bom-master.php`: **513 pemeriksaan lulus** pada SQLite `:memory:`, tanpa perubahan database operasional.
- Akumulasi menjumlahkan kebutuhan material per PART NO ERP, SOURCE, UNIT, dan bulan dari seluruh FG yang sesuai, termasuk kontribusi lintas halaman pemrosesan.
- Pemeriksaan mencakup filter, pagination, ekspor seluruh hasil filter, pemisahan SOURCE dan UNIT, qty nol, bulan kosong, perubahan SO/BOM, serta hak akses baca dan ekspor.
- Semua data pengujian sintetis. Fitur membaca SO dan BOM aktif tanpa menambah tabel atau migration.

---

# Verifikasi tambah/perbarui SO — 3 November 2026

- `php scripts/check-bom-master.php`: **488 pemeriksaan lulus** pada SQLite `:memory:`, tanpa perubahan database operasional.
- Pengujian beberapa ERP memakai data sintetis umum dengan rentang bulanan berbeda. Data SO menampilkan baris terpisah, rentang siklus melebar otomatis, dan bulan tanpa qty tetap kosong.
- Pemeriksaan mencakup pembaruan satu ERP-bulan, sel kosong yang dilewati, qty nol, validasi angka/formula, duplikasi identitas/file, total preview, ekspor Excel, BOM Conversion, siklus nonaktif, batas gabungan 120 bulan, perluasan awal siklus, dan destination berbeda.
- Akses HTTP preview/commit, default mode dan pilihan siklus, penolakan Viewer, stale preview, rollback perubahan qty/periode/revision, serta reprocess impor pertama dan berikutnya diverifikasi.
- Mode baru memakai kolom mode yang sudah tersedia; perubahan ini tidak menambah migration.

---

# Verifikasi perapian kode — 1 November 2026

- Seluruh **12 controller**, **12 model**, dan **44 view Blade** dirapikan. Request, service, provider, command, migration, seeder, route, script, JavaScript, CSS, dan konfigurasi juga memakai format yang konsisten.
- PHP menggunakan Prettier PHP lalu Laravel Pint; Blade menggunakan Chisel. Indentasi empat spasi dan pemenggalan baris membuat blok logika, daftar field, serta markup lebih mudah dibaca. Nama variabel preview BOM dan query pencarian diperjelas; helper private BOM ditempatkan setelah aksi publik.
- `npm.cmd run format` dan `npm.cmd run format:check` tersedia. Menjalankan formatter kembali menghasilkan hash yang sama pada **145 file sumber/konfigurasi**. Dependency lama tidak berubah versi; delapan paket baru hanya mendukung formatter development.
- `php scripts/check-bom-master.php`: **231 pemeriksaan lulus** pada SQLite `:memory:`. Pemeriksaan link sidebar memakai teks DOM yang dinormalisasi agar indentasi HTML tidak memengaruhi assertion.
- Syntax **90 file PHP serta artisan** valid. Seluruh view berhasil dikompilasi; syntax **104 file PHP hasil kompilasi** valid dan cache view pengujian kemudian dibersihkan.
- `npm.cmd run build` berhasil dengan **60 module**. `composer validate --no-check-publish` valid, **49 route** aplikasi berhasil dimuat, dan `git diff --check` bersih.

---

# Verifikasi middleware bawaan Laravel 12 — 1 November 2026

- `AdminMiddleware` dan `PermissionMiddleware` custom beserta aliasnya dihapus. Seluruh pemeriksaan permission memakai middleware bawaan `can` dan Gate pada `AppServiceProvider`.
- Gate `admin` membatasi halaman pengguna/role ke akun aktif dengan role Admin. Middleware bawaan `auth`, `guest`, dan proteksi web Laravel tetap dipakai.
- `php scripts/check-bom-master.php`: **231 pemeriksaan lulus** pada SQLite `:memory:`, termasuk akses baca Viewer, penolakan aksi kelola untuk Viewer, akses kelola Staff RMC, pembatasan halaman Admin, dan penolakan akun Admin nonaktif.
- Daftar **49 route** berhasil dimuat dengan middleware bawaan. Syntax **88 file PHP** pada app, bootstrap, config, routes, database, dan scripts valid; `git diff --check` bersih.

---

# Verifikasi controller/model aktif — 1 November 2026

- Seluruh **12 controller** dan **12 model** yang tersisa mempunyai referensi aktif. Dua controller merupakan kelas dasar; satu model merupakan kelas dasar DomainModel. Controller/model modul Customer, Supplier, FG, Material, Warehouse, Forecast, dan Calculation lama tidak lagi tersedia.
- File tanpa pemanggil dihapus: `SoImportService`, `BomImportService`, serta enum `ImportMode`, `ImportType`, dan `Source`.
- `composer dump-autoload --optimize` berhasil, termasuk package discovery. Kelima kelas yang dihapus tidak dapat dimuat oleh autoload.
- **49 aksi controller** dapat di-resolve; seluruh **11 model konkret** menunjuk tabel yang tersedia. Syntax **88 file PHP** valid dan `git diff --check` bersih.
- `php scripts/check-bom-master.php`: **209 pemeriksaan lulus** pada SQLite di memori setelah pembersihan.

---

# Verifikasi tanpa tabel Customer — 1 November 2026

- `php scripts/check-bom-master.php`: **209 pemeriksaan lulus** pada SQLite `:memory:`. Termasuk tidak adanya customers/customer_id, import SO dengan kode customer baru dan leading zero tanpa opsi pembentukan master, nilai customer SO/BOM yang tetap terpisah sesuai sumber, reprocess, export asli, serta regresi conversion.
- Seluruh **15 migration** berhasil migrate–rollback–migrate pada MySQL terpisah. Skema akhir berisi **16 tabel termasuk migrations**. Database pengujian telah dihapus.
- Tabel `customers`, foreign key/kolom `sales_order_rows.customer_id`, migration customer, menu, controller/model/request, dan scaffold CRUD customer telah dihapus. Kolom `bom_master.customer` dan `sales_order_rows.customer_code/customer_name` tetap tersedia.
- Fingerprint seluruh **15 tabel yang dipertahankan** cocok sebelum/sesudah penghapusan relasi. Data BOM, data sumber SO, dan hasil conversion seluruh siklus tetap sama.
- Backup SQL dibuat sebelum perubahan di `storage/app/private/backups`.
- **17 halaman MySQL lokal merespons HTTP 200** tanpa menu/opsi master customer. Export conversion seluruh siklus valid. `migrate:status` menunjukkan **15 migration Ran**, dan `migrate` menghasilkan **Nothing to migrate**.
- Syntax **93 file PHP** valid; daftar route aplikasi berisi **49 route** tanpa route customer.

Catatan berikut merupakan riwayat sebelum penghapusan master Customer. Skema/jumlah migration lama tidak berlaku untuk versi saat ini.

---

# Verifikasi satu tabel BOM Master — 1 November 2026

- `php scripts/check-bom-master.php`: **202 pemeriksaan lulus** menggunakan SQLite `:memory:`. Termasuk skema 16 kolom BOM beserta metadata, tidak ada master terpisah, matching ERP tanpa ID FG, migrate/rollback/seed, import/revisi/reprocess, source/supplier, stale preview, rollback transaksi, conversion/export, dan permission.
- MySQL terpisah: seluruh **16 migration** berhasil migrate–rollback–migrate. Skema akhir memiliki **17 tabel** dengan kolom, index, dan foreign key yang cocok dengan hasil migration.
- Semua **11 baris BOM** mempertahankan 16 nilai sumber, ID, batch, versi/status aktif, dan timestamps ketika dipindahkan ke `bom_master`.
- Fingerprint **15 tabel yang dipertahankan** sama sebelum penanda perubahan ditulis; SO hanya kehilangan kolom relasi `part_fg_id`. Hasil conversion pada setiap siklus tetap sama. Revision siklus dinaikkan dan satu penanda audit ditulis untuk mengakhiri preview lama.
- **18 halaman lokal merespons HTTP 200**, termasuk master/detail/edit, import SO/BOM, conversion per siklus, customer, planning, audit, dan role. Export conversion seluruh siklus menghasilkan workbook XLSX valid.
- `php artisan migrate --force`: **Nothing to migrate**. Seluruh **16 migration berstatus Ran**. Backup tersedia pada `storage/app/private/backups`.

Catatan di bawah merupakan riwayat sebelum konsolidasi BOM. Skema dan jumlah tabel/migration pada catatan lama tidak berlaku untuk versi saat ini.

---

# Verifikasi migration baru — 1 November 2026

- Seluruh **29 migration lama dihapus**, termasuk migration pengubahan BOM dan penghapusan tabel. Folder migration kini hanya memuat **21 migration baru** bertanggal `2026_11_01`.
- `php scripts/check-bom-master.php`: **190 pemeriksaan lulus** pada SQLite `:memory:`. Meliputi migrate–rollback–migrate baseline, seed dari kosong, import/revisi SO/BOM, conversion, export, permission, dan render halaman.
- Uji MySQL pada database terpisah: semua **22 tabel** cocok dengan skema lokal, termasuk kolom, index, dan foreign key. Seluruh 21 migration berhasil di-rollback dan dijalankan ulang. Database pengujian telah dihapus.
- Catatan `migrations` lokal diselaraskan menjadi **21 migration baru pada batch 1**. Fingerprint baris seluruh **21 tabel aplikasi tetap sama**. Backup SQL dibuat sebelum penyelarasan.
- `php artisan migrate --force`: **Nothing to migrate**. `migrate:status`: seluruh 21 migration baru **Ran**.
- Syntax seluruh 21 migration baru dan script pemeriksaan valid; `git diff --check` bersih.

Catatan berikut merupakan riwayat sebelum penggantian migration. Nama/jumlah migration dan uji upgrade lama di bawah tidak berlaku untuk baseline saat ini.

---

# Verifikasi lingkup SO, BOM, dan BOM Conversion — 1 November 2026

- `php scripts/check-bom-master.php`: **213 pemeriksaan lulus** pada SQLite `:memory:`. Termasuk upgrade BOM, drop/rollback tujuh tabel, penjagaan data tabel lain, instalasi/migration/seed dari kosong, import/revisi SO, perubahan master, rollback transaksi, conversion, export, autentikasi, dan render halaman.
- Migration `2026_11_01_000028_remove_unused_planning_tables` berhasil diterapkan ke MySQL lokal. Skema akhir memiliki **22 tabel**, termasuk `migrations`.
- Seluruh baris pada **21 tabel yang dipertahankan** cocok dengan backup SQL sebelum penghapusan; hanya tabel teknis `migrations` yang mendapat record migration baru.
- **20 halaman lokal dengan MySQL merespons HTTP 200**, mencakup dashboard, BOM/detail, SO/BOM import dan riwayat, conversion setiap siklus, master pendukung, audit, dan role.
- Syntax **130 file PHP** valid, Blade berhasil dikompilasi melalui `view:cache`, dan `git diff --check` bersih. Daftar route memiliki **84 route aplikasi** dan tidak menyertakan route modul yang dihapus.
- Backup SQL terkompresi berada di `storage/app/private/backups`. Ketujuh tabel yang dihapus kosong dari transaksi; `warehouses` memiliki dua master WH1/WH2.

Catatan di bawah merupakan riwayat pemeriksaan versi sebelumnya. Modul Forecast Marketing, calculation, dan warehouse/stok pada catatan tersebut sudah dihapus dari lingkup saat ini.

---

# Catatan pemeriksaan manual

## Pemeriksaan master BOM tetap — 31 Oktober 2026

### Format BOM Conversion: 16 kolom BOM dan hasil bulanan

Tabel dan export memakai urutan header BOM yang diminta pengguna, langsung diikuti satu kolom kebutuhan material per bulan forecast. Baris SO dengan FG yang sama, termasuk destination dan batch revisi berbeda, dijumlahkan per bulan sebelum dikalikan USE dan RASIO NG bila terisi dan bukan nol. Satu relasi BOM ditampilkan sekali.

`php scripts/check-bom-master.php`: **133 pemeriksaan lulus** pada SQLite di memori dan storage sementara privat. Pemeriksaan mencakup urutan header tabel/export, horizon Oct-26 sampai Feb-27, satu baris per relasi BOM, agregasi destination dan revisi sebagian bulan, presisi pecahan kecil, nol eksplisit/bulan kosong, supplier berbeda, filter dan permission. Pemeriksaan tidak mengubah data SO/BOM operasional.

### Implementasi awal BOM Conversion

Menu baru berada di **Sales order → BOM Conversion**, dengan tautan siklus dari detail batch SO setelah commit. Tabel menggabungkan identitas SO dan seluruh material BOM aktif berdasarkan ERP FG, lalu menampilkan kebutuhan material per bulan: qty SO × USE, dibagi UKURAN MATERIAL bila terisi, kemudian × RASIO NG bila terisi dan bukan nol. Filter meliputi siklus, bulan, SOURCE, dan pencarian; export mencakup seluruh identitas SO, atribut BOM, dan hasil bulan terpilih.

- `php scripts/check-bom-master.php`: **127 pemeriksaan lulus** pada SQLite `:memory:` dan storage sementara privat. Termasuk banyak material per FG, destination dan material bersama, kedua SOURCE, USE desimal, nol eksplisit, bulan kosong, batas siklus, revisi SO sebagian bulan, pembaruan/nonaktifkan BOM, batch yang belum commit, filter, render/sidebar, export dengan tipe sel yang benar, dan permission halaman/export.
- Empat request halaman konversi pada MySQL lokal (tanpa filter, LOCAL, IMPORT, pencarian FG) merespons 200. Pemeriksaan MySQL hanya membaca data operasional.
- Tidak ada tabel baru atau perubahan data SO/BOM operasional dari pemeriksaan fitur ini.
- `npm.cmd run build`, `php artisan view:cache`, syntax PHP, dan `git diff --check` berhasil. Simulasi JavaScript memastikan pergantian siklus menghapus filter bulan/nomor halaman lama dan mempertahankan SOURCE serta pencarian.

### Dukungan desimal koma pada BOM

USE pada input manual BOM menerima angka nonnegatif dengan maksimal empat desimal; import BOM membulatkan nilai dengan desimal berlebih ke empat desimal. Form menampilkan pemisah ribuan otomatis dan memakai koma desimal. SNP dan RASIO NG menerima koma atau titik sebagai tanda desimal tanpa pemisah ribuan. Field opsional berisi spasi nonbreaking dinormalisasi menjadi kosong. Format angka SO tetap mengikuti aturan sebelumnya.

`php scripts/check-bom-master.php`: **95 pemeriksaan lulus**, termasuk angka koma/titik, presisi, batas nilai, pemisah campuran yang ditolak, input manual, import Excel, dan normalisasi HTTP. Seluruh pemeriksaan regresi tetap memakai SQLite di memori. Data operasional pengguna disimpan melalui batch import aplikasi dan source workbook privat, tanpa ditambahkan ke source code.



### Pembaruan SO menjadi 7 kolom dan bulan forecast

Input SO memakai tepat Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., Erp No. Bulan forecast dipilih sebelum upload; bulan akhir otomatis mengikuti bulan awal untuk satu bulan, dengan rentang beberapa bulan tetap tersedia. Template menambahkan qty tiap bulan setelah Erp No. Preview revisi menjumlahkan identitas lama yang sebelumnya dibedakan oleh kolom status/IMPORT.

- `php scripts/check-bom-master.php`: **78 pemeriksaan lulus**, termasuk 7 identitas SO, pemilihan bulan wajib, default satu bulan, header qty wajib sesuai bulan, template lintas tahun, dan kompatibilitas revisi lama.
- Pemeriksaan JavaScript dengan kontrol form simulasi lulus untuk upload terkunci, pergantian bulan, akhir bulan otomatis, rentang khusus, pilihan siklus, dan alur Forecast yang sudah ada.
- `npm.cmd run build` dan `php artisan view:cache` berhasil; syntax PHP yang berubah dan `git diff --check` lulus.
- Halaman SO dan Forecast berhasil dirender pada MySQL lokal; template satu bulan diverifikasi berisi 7 identitas + Jan-27. Data operasional tidak diubah oleh pemeriksaan ini.



### Pembaruan input BOM menjadi 16 kolom

Input manual, template, daftar BOM, dan export mengikuti persis urutan Div sampai RASIO NG yang diminta pengguna. FG, material, dan supplier dapat dibuat langsung dari form BOM. Kolom NO/UNIT tidak menjadi input master baru; satuan lama dipertahankan sebagai metadata internal.

`php scripts/check-bom-master.php`: **64 pemeriksaan lulus**, termasuk urutan 16 field pada HTML, payload form tanpa ID master/unit, import Excel tanpa unit, pembuatan referensi manual, penyimpanan atribut, pemeliharaan satuan lama, template/export 16 kolom, dan tipe numerik USE. Pemeriksaan memakai SQLite di memori dan tidak mengubah database operasional.



Perubahan BOM sebagai master lintas bulan/siklus telah diterapkan melalui migration `2026_10_31_000027` pada MySQL lokal. Seluruh 28 migration berstatus Ran. Saat konversi, database lokal belum berisi BOM, SO, atau snapshot operasional.

- `php scripts/check-bom-master.php`: **54 pemeriksaan integrasi lulus** pada SQLite `:memory:` dan direktori sementara. Mencakup pemilihan dataset lama, FG dengan banyak material, material bersama, destination, SOURCE, lintas bulan/siklus, lanjut/revisi SO, Forecast Marketing, master invalid, revisi/nonaktifkan manual, preview kedaluwarsa, rollback commit, snapshot, template/export, dan render halaman.
- Tujuh halaman aplikasi berhasil dirender dengan database MySQL lokal dan pengguna aktif: daftar/form BOM, import/riwayat BOM, import SO, dashboard, dan laporan.
- Syntax PHP pada file yang berubah dan `git diff --check` lulus.
- Pemeriksaan SQLite mengganti named lock dengan callback langsung. Hasil ini tidak menyatakan bahwa konkurensi MySQL telah diuji.

Catatan pemeriksaan 29 Oktober berikut adalah arsip sebelum BOM diubah menjadi master tetap; aturan BOM bulanan di dalamnya sudah digantikan oleh [alur baru](bom-master.md).



Tanggal: **29 Oktober 2026**, Asia/Jakarta. Tidak memakai tests/, PHPUnit, Pest, atau automated test suite. Pemeriksaan dilakukan melalui terminal, request HTTP, Chrome headless lokal, MySQL lokal, dan Microsoft Excel.

Lingkungan: PHP 8.3.30; Laravel 12.70.2; MySQL 8.4.3; PhpSpreadsheet 5.10.0; Vite 6.4.5; Node 24.11.1. Database yang diperiksa: **rmc-controller**. Seluruh 28 tabel (termasuk repository migrations Laravel) menggunakan InnoDB.

## Perintah dan hasil

| Pemeriksaan | Hasil aktual |
| --- | --- |
| Syntax source PHP | 148 file PHP pada pemeriksaan awal lolos; pemeriksaan akhir dicatat di akhir dokumen |
| php artisan route:list --except-vendor | 115 route aplikasi terdaftar |
| php artisan migrate --seed --force | Berhasil dari database lokal kosong; 27 migration terpisah |
| php artisan migrate:status | Seluruh 27 berstatus Ran |
| php artisan view:cache | Berhasil |
| PHP lint hasil kompilasi Blade | 222 file pada pemeriksaan setelah render, 0 kegagalan |
| npm.cmd run build | Berhasil; CSS, JS, font ikon dan manifest produksi terbentuk |
| Composer compatibility/dependency audit saat pemasangan | Dependency terpasang; tidak ada vulnerability advisory yang dilaporkan Composer |
| npm dependency audit saat pemasangan | 0 vulnerabilities |
| Login browser/HTTP | GET login 200, POST login berhasil menuju dashboard 200 |
| Halaman dengan data DUMMY pada transaksi sementara | 36 halaman/detail/edit utama merespons 200, termasuk SO/BOM/forecast preview, calculation, input, laporan, master, users, roles |
| Browser desktop/tablet | Dashboard diperiksa pada 1440 px dan 820 px; tidak ada overflow dokumen pada 820 px |
| Penguncian upload | Input file disabled sebelum cycle/periode lengkap, enabled setelah rentang valid |
| Upload browser sampai preview | Workbook DUMMY SO berhasil diunggah; halaman batch #9 tampil, commit tersedia, tidak ada alert error |
| Export sumber | Seluruh 16 header contoh SO, termasuk bulan tambahan dan CATATAN DUMMY, sama persis setelah XLSX dibaca kembali |
| Export aman | Sel =1+1 memiliki tipe sel string, tidak dievaluasi sebagai formula |

Kesalahan encoding package.json dan satu kesalahan Blade preview ditemukan saat pemeriksaan dan telah diperbaiki. Syntax source saja tidak cukup untuk memvalidasi Blade; hasil kompilasinya juga diperiksa dengan PHP lint.

## CRUD dan hak akses

CRUD keenam master diperiksa lewat request Laravel kernel ke route asli dalam transaksi MySQL. POST customers/units/suppliers/warehouses/part_fgs/materials masing-masing 302 dan record tersimpan. PUT masing-masing 302 dan is_active berubah menjadi 0. Transaksi kemudian di-rollback.

Read/show/edit keenam master juga merespons 200 dengan data DUMMY. Pencarian/filter/sort/pagination tersedia pada backend dan form; dataset besar lintas beberapa halaman belum diuji interaktif penuh.

| Role | GET master | GET tambah master | GET import SO | GET calculation | GET users / roles | POST master |
| --- | --- | --- | --- | --- | --- | --- |
| Admin | 200 | 200 | 200 | 200 | 200 | Berhasil dengan CSRF valid |
| Staff RMC | 200 | 200 | 200 | 200 | 403 | Permission manage tersedia |
| Viewer | 200 | 403 | 403 | 200 | 403 | 403 |

Percobaan POST tanpa CSRF valid menghasilkan 419, lalu pemeriksaan POST dilakukan ulang dengan token sesi valid. Tidak ada CSRF bypass yang ditambahkan.

## Import, revisi, dan transaksi

Workbook DUMMY memiliki bulan Nov-28, Dec-28, Jan-29, Feb-29. Rentang yang dipilih Nov 2028–Jan 2029, di luar Oktober 2026–Maret 2027 dan melewati pergantian tahun.

| Skenario | Hasil aktual |
| --- | --- |
| Preview SO | 3 baris valid, 0 gagal; Feb-29 dilaporkan sebagai kolom tidak diproses |
| Preview BOM | 3 baris valid, 0 gagal; kedua kelompok bulan dibaca dinamis |
| SO dengan FG sama, destination berbeda | Kedua baris dipertahankan dan dijumlahkan untuk demand FG |
| Commit SO melalui route POST | 302, batch committed |
| Commit SO/BOM via service | Data identitas dan detail bulan terbentuk dalam transaksi |
| Import duplikat/rentang lama mode lanjut | Ditolak: periode sudah ada, urutan salah, dan hash file duplikat dilaporkan |
| SOURCE invalid | Batch invalid, 1 baris gagal, pesan SOURCE harus LOCAL atau IMPORT |
| Header Jan-29 hilang | Batch invalid, pesan header bulan terpilih Jan-29 tidak ditemukan |
| Revisi SO Januari saja | Preview jumlah lama 250 → baru 320; batch lama partially_superseded; Nov/Dec tetap aktif |
| Forecast import | Preview dan commit berhasil memakai FG yang ada |
| Lanjut SO Februari | Berhasil; period siklus diperpanjang |
| BOM Februari belum tersedia | Error data BOM dan SO tanpa BOM ditampilkan; tidak dianggap lengkap |
| Preview/simpan Calculation melalui POST | Preview 200, token tersedia, commit 302 dan input tersimpan |
| Forecast manual preview/commit melalui POST | 200/302, record baru berversi tersimpan |
| BOM manual revisi melalui POST | 200/302, baris lama nonaktif, versi baru tersimpan; batch lama partially_superseded |

Untuk memeriksa kegagalan di tengah commit, preview revisi BOM dibuat valid dengan izin file duplikat eksplisit. Supplier IMPORT dibuat nonaktif **di dalam transaksi pemeriksaan**, setelah preview, tanpa revision aplikasi untuk mensimulasikan perubahan database eksternal. Commit gagal pada baris BOM ketiga setelah dua baris sebelumnya diproses. Hasil: kuantitas aktif sebelum/sesudah tetap **9/9**, item dari batch gagal **0**, batch semula tetap committed. Seluruh transaksi pemeriksaan kemudian di-rollback.

Setelah pemeriksaan transaksi: planning_cycles operasional **0**. Data master/kuantitas/input/snapshot DUMMY dari pemeriksaan terminal tidak ditinggalkan. Satu batch **preview browser DUMMY** #9 dengan file DUMMY tetap tersimpan sebagai riwayat pemeriksaan, tanpa commit atau pembentukan master operasional. File tersebut jelas berlabel DUMMY.

## Kebutuhan material dan roll-forward

Contoh SO: FG_A = 100+20 / 120+30 / 140+40; FG_B = 50 / 60 / 70.

BOM LOCAL: FG_A memakai material L dengan USE 2; FG_B memakai material L dengan USE 3. BOM IMPORT: FG_A memakai material I dengan USE 0,5. RASIO NG 0,25 disimpan dan tidak dikalikan.

| Bulan | LOCAL = FG_A × 2 + FG_B × 3 | IMPORT = FG_A × 0,5 |
| --- | ---: | ---: |
| Nov 2028 | 390 | 60 |
| Dec 2028 | 480 | 75 |
| Jan 2029 | 570 | 90 |

Nilai di atas cocok dengan keluaran MaterialRequirementService. Snapshot LOCAL berhasil berisi tiga item.

| Bulan | PO BEFORE | Asal | PO | ADD | TOTAL | WH1 | WH2 | Balance | Estimasi akhir |
| --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Nov 2028 | 300 | MANUAL | 400 | 20 | 420 | 100 | 50 | -240 | 180 |
| Dec 2028 | 420 | AUTO | 500 | 10 | 510 | 180 | 10 | -290 | 220 |
| Jan 2029 | 510 | AUTO | 600 | 0 | 600 | 220 | 0 | -350 | 250 |

Revisi Nov menjadi PO 450 + ADD 25 memperlihatkan PO BEFORE Dec berubah 420 → 475. PO BEFORE Jan tetap 510 karena TOTAL Dec tetap 510. Preview memuat seluruh tiga periode, lalu input disimpan dengan audit.

## Pembandingan Microsoft Excel

Workbook [DUMMY_FORMULA_EXCEL_VS_PHP.xlsx](samples/DUMMY_FORMULA_EXCEL_VS_PHP.xlsx) memuat tujuh rumus Excel serta hasil PHP berdampingan. Excel asli dijalankan tersembunyi, CalculateFullRebuild dipanggil, nilai sel dibandingkan, lalu workbook disimpan ulang dengan hasil cached Excel.

Interop PowerShell Office awalnya gagal karena type library Office. Otomasi native Excel melalui IDispatch kemudian berhasil. Hasil berikut benar-benar berasal dari Excel:

| Skenario DUMMY | Selisih absolut terbesar Excel vs PHP |
| --- | ---: |
| Nov 2028 | 6,91002810526697 × 10^-13 |
| Dec 2028 | 1,42854617024568 × 10^-11 |
| Jan 2029 | 5,29407628846457 × 10^-11 |
| Penyebut nol | 0 |
| Estimasi negatif | 2,99849034490762 × 10^-12 |

Seluruh selisih lebih kecil dari 0,00000001. Selisih kecil timbul karena BCMath 12 desimal dan representasi angka Excel. UI dua desimal cocok pada seluruh skenario ini. Contoh Nov: stock 150, balance -240, total 420, estimasi 180, use/day 18,571428571428, level 9,692307692307, persentase 30%.

## Masih perlu pemeriksaan dengan pengguna

- Workbook produksi, variasi layout/merged header, business mapping STATUS/UNIT, dan kuantitas asli perusahaan. Aplikasi saat ini mensyaratkan header baris 1 worksheet pertama.
- UAT penuh seluruh tombol/filter/sort/pagination dengan dataset perusahaan yang besar.
- Pemakaian serentak banyak pengguna, batas 5000 baris/200 kolom, performance profiling, backup/restore di server tujuan.
- Perangkat/browser lain dan alur koreksi lengkap oleh operator.
- Migrasi saldo lintas siklus tidak disediakan; siklus baru selalu meminta input awal tersendiri.
- Bulk import antrean tidak diimplementasikan; import sinkron dibatasi secara eksplisit.

Tidak ada klaim bahwa workbook produksi atau kapasitas maksimum telah lolos pemeriksaan.

## Pemeriksaan akhir dan artefak

- Syntax final: 151 source PHP, 0 kesalahan.
- Blade pada pemeriksaan akhir setelah cache dibangun ulang: 152 file terkompilasi, 0 kesalahan. Jumlah 222 sebelumnya mencakup variasi kompilasi yang terbentuk saat pemeriksaan halaman.
- composer validate berhasil; route cache dapat dibuat dan dibersihkan tanpa error.
- migrate:status tetap menunjukkan seluruh 27 migration Ran.
- ZIP diperiksa: .env.example, vendor/autoload.php, public/build/manifest.json dan README ada; tidak ada .env, auth.json, tests/, SQLite, log, session, atau upload pengguna.
- Database akhir tidak berisi cycle/customer/material/BOM/input operasional DUMMY; satu preview browser DUMMY tanpa commit tetap tersimpan sebagai riwayat.
- Screenshot aktual: [desktop](screenshots/dashboard-desktop.png), [tablet](screenshots/dashboard-tablet.png), [upload SO](screenshots/import-so.png), [preview import](screenshots/preview-import.png).
