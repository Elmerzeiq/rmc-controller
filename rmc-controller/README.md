# RMC Control — Laravel 12 + MySQL

Aplikasi internal Raw Material Control System berbasis Laravel 12, PHP 8.3+, MySQL, Blade, Bootstrap 5.3, dan Vite. Implementasi berada pada folder ini: `rmc-controller/` di dalam workspace induk.

## Fitur yang terhubung

- Login/logout, pembatasan percobaan login, akun aktif/nonaktif, pengguna, role, dan permission. RBAC internal memakai tabel relasional; tidak ada Spatie atau sistem izin kedua.
- Satu tabel `bom_master` berisi 16 kolom BOM, termasuk FG, material, SOURCE, supplier, dan USE; import tanpa periode, input manual berversi, preview revisi/nonaktifkan, dan export.
- BOM Conversion: 16 kolom BOM diikuti kebutuhan material per bulan forecast, dihitung dari total qty SO per FG/bulan × USE, dengan filter dan export Excel.
- SO dan master BOM: template sesuai jenis sumber, upload Excel, pemeriksaan header, preview, kesalahan per baris, perbandingan revisi, konfirmasi commit, riwayat, reprocess, file asli, dan export seluruh kolom sumber.
- Planning cycle independen, periode `YYYY-MM-01`, lanjut berurutan, revisi sebagian rentang bulan, dan siklus baru.
- Pemeriksaan integrasi terisolasi tersedia melalui `php scripts/check-bom-master.php` (SQLite di memori, tanpa mengubah database operasional). Tidak memerlukan PHPUnit/Pest.

Dokumentasi lengkap: [arsitektur dan diagram](docs/architecture.md), [seluruh migration](docs/migrations.md), [daftar file](docs/FILES.md), dan [hasil pemeriksaan manual](docs/manual-checks.md). Lihat juga [screenshot dashboard](docs/screenshots/dashboard-desktop.png) dan [tampilan tablet](docs/screenshots/dashboard-tablet.png).

## Kebutuhan lingkungan

- PHP >= 8.3 dengan bcmath, PDO MySQL, mbstring, intl, ctype, curl, dom, fileinfo, gd, iconv, libxml, SimpleXML, xml, xmlreader, xmlwriter, zip, zlib.
- MySQL 8+ dengan InnoDB dan utf8mb4; Composer 2.
- Node.js 20.19+ atau Node 22.12+ untuk membangun aset (lingkungan ini memakai Node 24).
- Browser modern; JavaScript aktif untuk modal konfirmasi, sidebar tablet, dan penguncian upload.
- PhpSpreadsheet `~5.0` sebagai engine XLS/XLSX, tanpa dependency framework Excel tambahan. Versi terkunci dalam composer.lock.
- Bootstrap `~5.3.8`, Bootstrap Icons, Popper, Vite 6. Versi terkunci dalam package-lock.json.

Persyaratan PhpSpreadsheet diverifikasi dari [manifest resmi](https://github.com/PHPOffice/PhpSpreadsheet/blob/master/composer.json). Pembatasan permission dan akses Admin memakai Gate melalui middleware bawaan `can`, mengikuti [dokumentasi Laravel 12](https://laravel.com/docs/12.x/authorization#via-middleware). Composer memeriksa kompatibilitas dengan platform lokal.

## Instalasi

Jalankan perintah dari direktori yang berisi `artisan`, bukan workspace induk.

```powershell
cd C:\laragon\www\rmc-controller\rmc-controller
composer install
Copy-Item .env.example .env
php artisan key:generate
```

Sesuaikan .env menggunakan kredensial MySQL lokal:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=rmc-controller
DB_USERNAME=root
DB_PASSWORD=
APP_TIMEZONE=Asia/Jakarta
```

Nama database wajib tepat `rmc-controller`. Jalankan SQL berikut di MySQL:

```sql
CREATE DATABASE `rmc-controller`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Atau gunakan helper idempoten yang hanya membuat database tersebut:

```powershell
php scripts/create-database.php
php artisan migrate --seed
php artisan rmc:admin
npm.cmd ci
npm.cmd run build
php artisan serve --host=127.0.0.1 --port=8000 --no-reload
```

Buka http://127.0.0.1:8000. Di Linux/macOS gunakan `npm`, tanpa akhiran `.cmd`. Untuk pengembangan aset: `composer run dev`, atau jalankan `php artisan serve` dan `npm.cmd run dev` di terminal terpisah.

Untuk Laragon/Apache, DocumentRoot harus menunjuk **folder aplikasi ini/public**. Jangan menjadikan workspace induk, folder aplikasi, atau storage sebagai document root.

ZIP distribusi menyertakan vendor dan public/build, sehingga pemasangan Composer/Node bisa dilewati bila versi PHP dan semua ekstensi cocok. `composer install` tetap tersedia untuk memulihkan dependency dari lockfile. ZIP tidak berisi .env, password, APP_KEY, database, session, hasil upload pengguna, ataupun log.

## Akun awal dan seeder

Seeder membuat role **Admin**, **Staff RMC**, **Viewer**, permission untuk modul aktif. Tidak ada seeder data operasional palsu.

Pilihan akun awal:

1. Jalankan `php artisan rmc:admin`. Perintah meminta email, nama, dan password melalui input rahasia, termasuk konfirmasi. Minimal 12 karakter dengan huruf besar/kecil dan angka.
2. Atau isi `RMC_ADMIN_NAME`, `RMC_ADMIN_EMAIL`, `RMC_ADMIN_PASSWORD` secara pribadi di .env sebelum `php artisan db:seed`. Password minimal 12 karakter; tidak ada password produksi yang di-hardcode.

Seeder tidak mengganti password akun yang sudah ada. Gunakan perintah interaktif untuk reset. Role sistem tidak dapat diganti namanya; permission Admin dan minimal satu Admin aktif dipertahankan. Seeder tidak menimpa pengaturan permission yang sudah sengaja diubah.

Pada checkout lokal yang dikerjakan, admin `admin@rmc.local` telah dibuat dengan password acak yang hanya disimpan pada `RMC_ADMIN_PASSWORD` di .env. Baca secara lokal atau reset melalui perintah interaktif. Rahasia tersebut tidak masuk ZIP.

Helper opsional `php scripts/configure-local.php` mengatur lingkungan Laragon lokal dan membuat password acak jika belum tersedia. Helper ini untuk development lokal; konfigurasi server lain dilakukan lewat .env.example.

## Penggunaan master BOM dan SO

1. Import **master BOM terlebih dahulu** melalui Master data → Import BOM. Tidak perlu planning cycle, bulan, forecast, atau kebutuhan material bulanan.
2. Gunakan 16 header identitas BOM pada template. Setiap relasi FG–material–SOURCE–supplier memiliki USE sendiri; satu FG boleh mempunyai banyak material. Seluruh nilai disimpan langsung pada baris BOM; tidak ada master FG, material, atau supplier terpisah.
3. Preview menampilkan validasi dan perubahan atribut. Commit menambah atau memperbarui identitas yang ada. Relasi yang tidak ada di file tetap tersimpan; gunakan nonaktifkan pada master BOM untuk menghentikannya.
4. Import SO dengan memilih **bulan forecast terlebih dahulu**, lalu siklus dan mode. Untuk satu bulan cukup pilih bulan forecast; bulan akhir mengikuti bulan yang sama. Bulan akhir lain dapat dipilih untuk rentang beberapa bulan. Matching tepat memakai `SO.Erp No = BOM.PART NO FG ERP`. FG harus mempunyai master BOM aktif; SO membaca ERP FG langsung dari baris BOM aktif. Customer Code dan Customer Name langsung mengikuti data sumber SO; tidak ada master customer terpisah.
5. Kebutuhan seluruh material FG dihitung sebagai **jumlah qty SO FG/bulan × USE setiap relasi BOM**, kemudian dijumlahkan per material dan SOURCE.
6. Setelah konfirmasi SO, buka **Sales order → BOM Conversion** atau tombol **Lihat BOM Conversion** pada detail batch. Tabel dan export Excel memakai 16 kolom BOM, lalu satu kolom hasil per bulan seperti Oct-26 sampai Feb-27. Setiap relasi BOM muncul sekali; qty SO dari ERP FG yang sama dijumlahkan per bulan sebelum dikalikan USE. Hasil mengikuti SO aktif serta master BOM terbaru.

Gunakan worksheet pertama dengan header pada baris 1. SO memiliki tepat 7 kolom identitas: Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., dan Erp No. Template menambahkan kolom qty setelah Erp No untuk setiap bulan forecast yang dipilih. File wajib memuat qty untuk bulan tersebut. FG yang sama boleh muncul pada destination berbeda; kuantitasnya dijumlahkan untuk kebutuhan material.

Master BOM berlaku lintas bulan dan siklus hingga direvisi atau dinonaktifkan. Kolom bulan/FORECAST dari workbook BOM lama diabaikan dalam pembentukan master, tetapi seluruh nilai sumber tetap disimpan untuk audit dan export. Form manual menerima 16 kolom yang sama dengan template, dalam urutan yang sama. Nonaktifkan baris BOM untuk menghentikan pemakaiannya; import baru yang dikonfirmasi membentuk versi aktif baru.

Bulan SO dapat berupa `Nov-28`, `November 2028`, `Okt-28`, `2028-11`, atau tanggal Excel yang ditampilkan sebagai bulan. Dua digit tahun diartikan 2000–2099. Angka wajib valid dan tidak negatif; sel kosong bukan nol. Pada SNP, USE, dan RASIO NG BOM, koma atau titik diterima sebagai tanda desimal tanpa pemisah ribuan: `2,344` disimpan sebagai `2.344000`. Nilai dengan pemisah campuran ditolak. Kode dicocokkan persis setelah trim, termasuk kapitalisasi dan leading zero.

## Aturan periode, revisi, dan versi master

- **SO siklus baru:** periode dan versi SO tersendiri.
- **Lanjut SO:** menambah bulan berurutan untuk jenis sumber tersebut.
- **Revisi SO:** mengganti seluruh dataset jenis sumber pada bulan terpilih, termasuk mengeluarkan identitas yang tidak lagi ada di file. Versi sebelumnya diarsipkan dengan `superseded_at`.
- **BOM:** tidak memiliki coverage bulanan. Import memperbarui identitas FG–material–SOURCE–supplier; input manual merevisi satu relasi. Perubahan supplier/SOURCE pada file membentuk identitas lain, sehingga relasi lama perlu dinonaktifkan bila sudah tidak dipakai.
- Revisi/nonaktifkan BOM memengaruhi perhitungan aktif semua siklus. Preview lama harus dibuat ulang.
- Preview SO dan BOM mencatat revision master. Jika master berubah sebelum commit, preview ditolak dan harus dibuat ulang, termasuk SO yang akan membuat siklus baru.
- Reprocess membuat preview baru; BOM lama diproses sebagai master tetap. Tidak ada commit otomatis.

Migration langsung membuat satu tabel `bom_master`; revision perubahan diambil dari audit sehingga tidak memerlukan tabel state tambahan. Lihat [rincian master BOM](docs/bom-master.md).

## Perhitungan

Matching memakai `SO.Erp No = BOM.PART NO FG ERP`. Qty SO aktif untuk seluruh customer/destination dijumlahkan per FG dan bulan, kemudian dikalikan USE setiap relasi BOM:

```text
Kebutuhan material per relasi BOM = total qty SO FG/bulan × USE
```

Hasil ditampilkan dan diekspor melalui BOM Conversion; tidak ada tabel hasil konversi tersendiri. SOURCE/supplier/FG yang berbeda tetap menjadi baris BOM terpisah. RASIO NG dan SNP disimpan sebagai atribut tanpa mengubah rumus. Perhitungan memakai BCMath dan presisi enam desimal. Bulan tanpa SO tetap kosong; kuantitas nol eksplisit tetap nol.

## Database sesuai lingkup saat ini

Modul aktif adalah SO, BOM, dan BOM Conversion. Data BOM disimpan dalam **satu tabel `bom_master`** dengan 16 kolom sumber: Div, CUSTOMER, MODEL NAME, MODEL CODE, PART NO FG, PART NO FG ERP, VALIDASI SO, SOURCE, SUPPLIER, STATUS, CATEGORY, PART NO ERP, PART NO OLD, SNP, USE, dan RASIO NG.

ID, asal batch import, status aktif/versi, dan timestamps menjadi enam kolom teknis tambahan. Tidak ada tabel `customers`, `suppliers`, `part_fgs`, `materials`, `units`, `bom_items`, atau `bom_master_state`. Customer pada BOM tersimpan di `bom_master.customer`; kode/nama customer SO tersimpan langsung pada `sales_order_rows`. Periode, import, akun/role, dan audit tetap menjadi pendukung. Skema akhir memakai **15 migration dan 16 tabel termasuk `migrations`**.

Instalasi pada database kosong:

```powershell
php artisan migrate --seed
```

Database lokal sudah dipindahkan: seluruh 11 baris BOM mempertahankan 16 nilai sumber, ID, versi, dan timestamps. SO mempertahankan data sumber dan kuantitasnya; matching memakai ERP FG langsung tanpa foreign key ke tabel FG. Hasil conversion pada seluruh siklus tetap sama. Catatan migration lokal sudah sesuai 15 file yang aktif.

`php scripts/backup-database.php` mencadangkan skema dan data MySQL ke `storage/app/private/backups`. Backup tidak disertakan dalam Git atau ZIP. Lihat [daftar migration](docs/migrations.md) untuk skema dan relasinya.

## Pengamanan dan batas operasional

Semua route bisnis memerlukan auth dan permission; halaman pengguna/role juga mewajibkan role Admin di backend. CSRF aktif, session diregenerasi saat login, dan password Laravel-hashed. Nonaktifkan master menggantikan hard delete; perubahan kode kunci yang sudah terhubung diblokir. Audit tidak memiliki route hapus.

Input .xlsx/.xls dibatasi MIME, ekstensi, workbook type, ukuran upload (default 10 MB), baris (default 5000), kolom (200), serta ukuran XML terkompresi (100 MB setelah ekstraksi). Rentang siklus maksimal 120 bulan; jumlah kolom file tetap mengikuti batas 200. Import sinkron dengan batas tersebut; tidak ada tombol/progress queue yang belum terhubung.

Transaksi dan lock cycle menyerialisasi commit, preview memakai optimistic revision, dan lock MySQL `rmc_master_write` menjaga penulisan master lintas siklus. Export memakai tipe sel eksplisit untuk menghindari formula injection. Export sumber mempertahankan semua header/nilai, termasuk formula sebagai teks aman. Download file asli mengembalikan workbook unggahan asli.

Untuk produksi: APP_DEBUG=false, APP_ENV=production, APP_URL/HTTPS benar, SESSION_SECURE_COOKIE=true, kredensial DB terbatas, folder storage/bootstrap/cache writable, dan backup database serta storage/app/private bersama-sama. Password dari .env hanya untuk bootstrap; kosongkan setelah akun dibuat. Jalankan `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache` setelah konfigurasi final.

## Format kode

Kode memakai indentasi empat spasi. PHP dirapikan dengan Prettier PHP untuk pemenggalan baris, kemudian Laravel Pint untuk gaya Laravel. Blade memakai [Chisel](https://github.com/fortephp/chisel), sedangkan JavaScript, CSS, dan konfigurasi JSON memakai Prettier. Formatter hanya mencakup kode proyek; vendor, node_modules, storage, build, dan `.env` tidak ikut diformat.

Jalankan dari direktori aplikasi setelah `composer install` dan `npm install`:

```powershell
npm.cmd run format
npm.cmd run format:check
```

Per bagian tersedia `format:php`, `format:views`, dan `format:assets`. `format:check` memeriksa gaya PHP melalui Pint serta format Blade/aset melalui Prettier tanpa mengubah kode. Setelah merapikan kode, jalankan `php scripts/check-bom-master.php` dan `npm.cmd run build` untuk memeriksa regresi serta build aset.

## Pemeriksaan manual

Jalankan `php scripts/check-bom-master.php` untuk regresi master BOM/SO menggunakan database SQLite di memori. Lengkapi dengan pemeriksaan operator berikut:

- [ ] CRUD BOM Master, pencarian/filter/sort/pagination/export, Admin/Staff/Viewer.
- [ ] Header tetap SO (7) dan BOM (16), kolom tambahan, leading zero, dan header asli pada export.
- [ ] Import BOM tanpa periode; upload SO terkunci sebelum periode dipilih.
- [ ] Bulan SO lintas tahun; master BOM yang sama dipakai pada bulan/siklus berbeda.
- [ ] Bulan/header wajib hilang, duplikasi baris, angka kosong/invalid, SOURCE invalid, referensi nonaktif.
- [ ] Matching ERP, beberapa destination untuk FG sama, beberapa FG ke material sama, pemisahan LOCAL/IMPORT.
- [ ] RASIO NG tidak mengubah kebutuhan; perbedaan nilai kebutuhan Excel dilaporkan.
- [ ] Lanjut periode, revisi satu bulan tanpa kehilangan bulan lain, siklus baru independen.
- [ ] Gagal commit tidak menyisakan perubahan setengah jadi; preview kedaluwarsa tidak bisa commit.
- [ ] Seluruh halaman utama dan tablet; pagination pada dataset lebih dari satu halaman.
- [ ] `php artisan route:list --except-vendor`, `php artisan migrate:status`, syntax PHP dan Blade terkompilasi.

Hasil yang benar-benar dijalankan tercatat terpisah di [docs/manual-checks.md](docs/manual-checks.md). Workbook di [docs/samples](docs/samples) **semuanya DUMMY, bukan data perusahaan**. Untuk membuat ulang contoh: `php scripts/create-dummy-workbooks.php` (hanya menulis file, tidak mengisi database).

## Troubleshooting

- **404/403:** login dengan akun aktif; cek role/permission. Viewer tidak bisa membuka form tambah/import.
- **419:** muat ulang form, pastikan cookie/session tersimpan, APP_URL konsisten, dan folder storage writable. Jangan menonaktifkan CSRF.
- **Database tidak ditemukan:** jalankan helper create-database; nama database mengandung tanda minus dan membutuhkan backtick pada SQL.
- **Access denied DB:** sesuaikan DB_USERNAME/DB_PASSWORD; helper lokal tidak mengubah server MySQL atau user database.
- **Vite manifest tidak ditemukan:** `npm.cmd ci` lalu `npm.cmd run build`; hapus public/hot yang tertinggal jika dev server tidak berjalan.
- **npm.ps1 diblokir PowerShell:** gunakan `npm.cmd`; tidak perlu mengubah ExecutionPolicy.
- **Package JSON invalid/BOM:** simpan file UTF-8 tanpa BOM.
- **Upload gagal/413:** sesuaikan upload_max_filesize, post_max_size, memory_limit PHP, serta RMC_UPLOAD_MAX_KB. Restart server PHP setelah mengubah php.ini.
- **Header bulan hilang:** pastikan rentang terpilih ada di file; BOM master tidak memerlukan header bulan. Header harus berada pada baris pertama worksheet pertama.
- **Data berubah sejak preview:** gunakan Reprocess atau buat preview baru.
- **Gagal lock:** tunggu proses commit pengguna lain selesai lalu ulangi.
- **MySQL max_allowed_packet/memory:** pecah sumber mengikuti horizon dan batas import; backup sebelum revisi operasional.
- **Office interop PowerShell rusak:** ini tidak memengaruhi aplikasi. Excel tidak diperlukan server-side; pembacaan/penulisan XLSX memakai PhpSpreadsheet.

## Distribusi

`php scripts/package.php` membuat `RMC-Control-Laravel12.zip` di workspace induk. Script menyertakan source, dependency PHP, aset produksi, dokumentasi, dan workbook DUMMY SO/BOM; mengecualikan rahasia dan runtime. Diagram relasi, uraian migration/index/FK, daftar model/controller/request/service, daftar seluruh file, dan hasil pemeriksaan tersedia di folder docs.

