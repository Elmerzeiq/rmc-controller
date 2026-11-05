# Verifikasi transaksi stok harian - 5 November 2026

- **365 pemeriksaan integrasi lulus**, mencakup saldo awal, mutasi harian, masuk/keluar/penyesuaian, saldo negatif, transaksi mundur, koreksi/hapus, kirim ganda, revision, audit rollback, pagination, export, permission, dan hubungan saldo aktual ke Calculation Import.
- Saldo aktual diuji melintasi pergantian tahun. Bulan yang belum berjalan tetap memakai proyeksi, dan pencatatan di tengah bulan tidak mengarang saldo bulan sebelumnya.
- **9 pemeriksaan halaman/export MySQL lulus**, termasuk menu stok, form kosong, Calculation Import, Calculation Local, dan kategori.
- Migration 000007 diterapkan setelah backup. Fingerprint **22 tabel lama tetap sama**; stock_accounts dan stock_movements dimulai kosong.
- Pemeriksaan baca/export mempertahankan seluruh **25 tabel**. Tidak ada transaksi atau saldo contoh pada database operasional.
- Pint, kompilasi Blade, dan git diff --check lulus.

---

# Verifikasi Calculation Import bulanan - 5 November 2026

- **289 pemeriksaan integrasi lulus**, termasuk RM minimum, target kategori, input awal manual, carry-over lintas tahun, forecast kosong/nol, isolasi UNIT, revisi SO/BOM, stok desimal, konflik kategori, transaksi rollback, export bulanan, dan permission.
- **6 pemeriksaan MySQL HTTP/export lulus**, meliputi bulan terpilih, header RM/forecast, pengaturan kategori, stok awal, master kategori, dan Calculation Local.
- Migration 000006 sudah diterapkan setelah backup. Fingerprint **19 tabel lama tetap sama**. Tabel target dan stok awal baru dimulai kosong; singleton revision teknis diinisialisasi.
- Pemeriksaan baca/export setelah migrasi mempertahankan fingerprint seluruh **23 tabel**.
- PHP syntax, Pint, kompilasi Blade, dan git diff --check lulus.
- Contoh teruji: stok sebelumnya 50, forecast berjalan 100, forecast berikutnya 120, target 1,5 → RM 230, end stock 180, level 1,5.

---

# Verifikasi header Calculation Import - 5 November 2026

- **230 pemeriksaan integrasi lulus** melalui `php scripts/check-bom-master.php`, termasuk 34 pemeriksaan Calculation Import.
- Halaman menampilkan sepuluh header sesuai permintaan, mengambil material aktif SOURCE IMPORT dari BOM Master, tanpa memerlukan SO atau pilihan bulan.
- Pengujian mencakup pemakaian material pada beberapa FG, perbedaan supplier/unit/harga, versi BOM, pencarian literal, nilai kosong/nol, pagination, format SNP/harga, export seluruh hasil, serta permission.
- Pemeriksaan MySQL lokal: halaman HTTP 200, sepuluh header berurutan, satu entri sidebar aktif, satu baris material IMPORT, dan export XLSX berhasil. Fingerprint **10 tabel bisnis tetap sama** setelah pemeriksaan baca/ekspor.
- Halaman ini menampilkan atribut material sebagai tahap awal Calculation Import.

---

# Verifikasi satu rencana aktif - 5 November 2026

- `php scripts/check-bom-master.php`: **196 pemeriksaan lulus** pada SQLite di memori, mencakup migrasi baru/rollback/upgrade, konflik rencana lama, tiga mode SO, input manual, revision, rollback transaksi, Calculation Local lintas tahun, export, permission, kategori, dan unit.
- **29 pemeriksaan HTTP dan export MySQL lulus** dengan data lokal. Halaman tidak lagi memuat pemilihan cycle; route `/cycles` menghasilkan 404.
- **10 pemeriksaan JavaScript form import lulus**: upload terkunci sebelum periode dipilih, bulan akhir otomatis, rentang khusus, tiga mode, dan tautan template.
- Syntax **98 file PHP** lulus, Blade berhasil dikompilasi, aset lokal diterbitkan, dan perubahan PHP lolos Pint.
- Database dicadangkan sebelum migrasi. Fingerprint kolom bisnis pada **18 tabel cocok** sebelum/sesudah perubahan skema: **2 baris SO**, **10 qty termasuk riwayat (7 aktif)**, **22 baris BOM**, serta **7 periode** tetap tersedia. Revision rencana menjadi **22**.
- `planning_cycles` diganti satu baris `planning_state`; bulan pada `planning_periods` unik secara global. Metadata cycle lama disimpan pada summary batch.

Hasil di bawah merupakan riwayat pemeriksaan sebelum perubahan arsitektur ini.

---

# Verifikasi PO BEFORE otomatis - 3 November 2026

- `php scripts/check-bom-master.php`: **580 pemeriksaan lulus** pada SQLite `:memory:` dengan fixture sintetis.
- PO BEFORE membaca PO utama + ADD bulan kalender sebelumnya pada siklus, material, dan UNIT yang sama. Pergantian tahun, perubahan PO sumber, total nol, data belum lengkap, fallback awal manual, serta isolasi antar-UNIT/siklus diperiksa.
- Form otomatis hanya-baca; nilai manual yang dikirim tidak menimpa sumber otomatis. Nilai awal manual lama tetap tersimpan. Persentase dan Excel memakai nilai efektif yang sama dengan tabel.
- Laravel Pint lulus. Tidak ada migration tambahan atau perubahan data stok/PO operasional.

---
# Verifikasi Calculation Local - 3 November 2026

- `php scripts/check-bom-master.php`: **563 pemeriksaan lulus** pada SQLite `:memory:`; semua fixture sintetis dan tidak menyentuh database operasional.
- SOURCE LOCAL dan UNIT dipisahkan, kebutuhan seluruh FG dijumlahkan, FC mengikuti bulan kalender termasuk pergantian tahun, dan input stok/PO tidak bocor antarperiode atau siklus.
- Pemeriksaan mencakup penyimpanan hari kerja dan input, revisi bersamaan, desimal koma, angka tidak valid, nol/kosong, SNP, perhitungan presisi, pagination, ekspor penuh, alur kembali ke material setelah simpan, audit, serta hak akses.
- Draft dilindungi dari pemotongan rentang siklus. Penghapusan siklus eksplisit menghapus draft terkait dan menyertakannya dalam audit.
- Laravel Pint lulus. Migration penambahan dua tabel berhasil pada MySQL lokal; halaman dan form mengembalikan HTTP 200 dengan tepat satu sidebar aktif. Pemeriksaan lokal tidak menyimpan stok, PO, atau data contoh.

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

Tabel dan export memakai urutan header BOM yang diminta pengguna, langsung diikuti satu kolom kebutuhan material per bulan forecast. Baris SO dengan FG yang sama, termasuk destination dan batch revisi berbeda, dijumlahkan per bulan sebelum dikalikan USE. Satu relasi BOM ditampilkan sekali.

`php scripts/check-bom-master.php`: **133 pemeriksaan lulus** pada SQLite di memori dan storage sementara privat. Pemeriksaan mencakup urutan header tabel/export, horizon Oct-26 sampai Feb-27, satu baris per relasi BOM, agregasi destination dan revisi sebagian bulan, presisi pecahan kecil, nol eksplisit/bulan kosong, supplier berbeda, filter dan permission. Pemeriksaan tidak mengubah data SO/BOM operasional.

### Implementasi awal BOM Conversion

Menu baru berada di **Sales order → BOM Conversion**, dengan tautan siklus dari detail batch SO setelah commit. Tabel menggabungkan identitas SO dan seluruh material BOM aktif berdasarkan ERP FG, lalu menampilkan qty SO serta qty SO × USE per bulan forecast. Filter meliputi siklus, bulan, SOURCE, dan pencarian; export mencakup seluruh 7 identitas SO, 16 atribut BOM, dan hasil bulan terpilih.

- `php scripts/check-bom-master.php`: **127 pemeriksaan lulus** pada SQLite `:memory:` dan storage sementara privat. Termasuk banyak material per FG, destination dan material bersama, kedua SOURCE, USE desimal, nol eksplisit, bulan kosong, batas siklus, revisi SO sebagian bulan, pembaruan/nonaktifkan BOM, batch yang belum commit, filter, render/sidebar, export dengan tipe sel yang benar, dan permission halaman/export.
- Empat request halaman konversi pada MySQL lokal (tanpa filter, LOCAL, IMPORT, pencarian FG) merespons 200. Pemeriksaan MySQL hanya membaca data operasional.
- Tidak ada tabel baru atau perubahan data SO/BOM operasional dari pemeriksaan fitur ini.
- `npm.cmd run build`, `php artisan view:cache`, syntax PHP, dan `git diff --check` berhasil. Simulasi JavaScript memastikan pergantian siklus menghapus filter bulan/nomor halaman lama dan mempertahankan SOURCE serta pencarian.

### Dukungan desimal koma pada BOM

SNP, USE, dan RASIO NG pada import/input manual BOM menerima koma atau titik sebagai tanda desimal, tanpa pemisah ribuan. Contoh 2,344 → 2.344000 dan 1,05 → 1.050000. Field opsional berisi spasi nonbreaking dinormalisasi menjadi kosong. Format angka SO tetap mengikuti aturan sebelumnya.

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

