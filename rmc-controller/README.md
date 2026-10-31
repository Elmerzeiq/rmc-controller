# RMC Control — Laravel 12 + MySQL

Aplikasi internal Raw Material Control System berbasis Laravel 12, PHP 8.3+, MySQL, Blade, Bootstrap 5.3, dan Vite. Implementasi berada pada folder ini: `rmc-controller/` di dalam workspace induk.

## Fitur yang terhubung

- Login/logout, pembatasan percobaan login, akun aktif/nonaktif, pengguna, role, dan permission. RBAC internal memakai tabel relasional; tidak ada Spatie atau sistem izin kedua.
- CRUD Customer, Part FG, Material, Supplier, Warehouse, dan Unit: pencarian, filter status, sort, pagination, detail, audit, nonaktifkan, dan export XLSX.
- Master BOM tetap dengan relasi FG–material–SOURCE–supplier, USE, import tanpa periode, input manual berversi, preview revisi/nonaktifkan, dan export.
- BOM Conversion: 16 kolom BOM diikuti kebutuhan material per bulan forecast, dihitung dari total qty SO per FG/bulan × USE, dengan filter dan export Excel.
- SO, master BOM, dan Forecast Marketing: template sesuai jenis sumber, upload Excel, pemeriksaan header, preview, kesalahan per baris, perbandingan revisi, konfirmasi commit, riwayat, reprocess, file asli, dan export seluruh kolom sumber.
- Planning cycle independen, periode `YYYY-MM-01`, lanjut berurutan, revisi sebagian rentang bulan, dan siklus baru.
- Kebutuhan material per SOURCE; Calculation Local/Import; input PO/ADD/stok; preview perubahan berantai; PO BEFORE manual/otomatis; snapshot historis.
- Forecast Marketing per FG/bulan, input/revisi berversi, import, riwayat, dan export.
- Laporan kebutuhan bulanan, temuan SO–BOM, posisi stok/level stock day, export XLSX, dan audit aktivitas.
- Pemeriksaan integrasi terisolasi tersedia melalui `php scripts/check-bom-master.php` (SQLite di memori, tanpa mengubah database operasional). Tidak memerlukan PHPUnit/Pest.

Dokumentasi lengkap: [arsitektur dan diagram](docs/architecture.md), [seluruh migration](docs/migrations.md), [daftar file](docs/FILES.md), dan [hasil pemeriksaan manual](docs/manual-checks.md). Lihat juga [screenshot dashboard](docs/screenshots/dashboard-desktop.png) dan [tampilan tablet](docs/screenshots/dashboard-tablet.png).

## Kebutuhan lingkungan

- PHP >= 8.3 dengan bcmath, PDO MySQL, mbstring, intl, ctype, curl, dom, fileinfo, gd, iconv, libxml, SimpleXML, xml, xmlreader, xmlwriter, zip, zlib.
- MySQL 8+ dengan InnoDB dan utf8mb4; Composer 2.
- Node.js 20.19+ atau Node 22.12+ untuk membangun aset (lingkungan ini memakai Node 24).
- Browser modern; JavaScript aktif untuk modal konfirmasi, sidebar tablet, dan penguncian upload.
- PhpSpreadsheet `~5.0` sebagai engine XLS/XLSX, tanpa dependency framework Excel tambahan. Versi terkunci dalam composer.lock.
- Bootstrap `~5.3.8`, Bootstrap Icons, Popper, Vite 6. Versi terkunci dalam package-lock.json.

Persyaratan PhpSpreadsheet diverifikasi dari [manifest resmi](https://github.com/PHPOffice/PhpSpreadsheet/blob/master/composer.json); pola alias middleware mengikuti [dokumentasi Laravel 12](https://laravel.com/docs/12.x/middleware#middleware-aliases). Composer memeriksa kompatibilitas dengan platform lokal.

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

Seeder membuat role **Admin**, **Staff RMC**, **Viewer**, permission, WH1/Warehouse 1, dan WH2/Warehouse 2. Tidak ada seeder data operasional palsu.

Pilihan akun awal:

1. Jalankan `php artisan rmc:admin`. Perintah meminta email, nama, dan password melalui input rahasia, termasuk konfirmasi. Minimal 12 karakter dengan huruf besar/kecil dan angka.
2. Atau isi `RMC_ADMIN_NAME`, `RMC_ADMIN_EMAIL`, `RMC_ADMIN_PASSWORD` secara pribadi di .env sebelum `php artisan db:seed`. Password minimal 12 karakter; tidak ada password produksi yang di-hardcode.

Seeder tidak mengganti password akun yang sudah ada. Gunakan perintah interaktif untuk reset. Role sistem tidak dapat diganti namanya; permission Admin dan minimal satu Admin aktif dipertahankan. Seeder tidak menimpa pengaturan permission yang sudah sengaja diubah.

Pada checkout lokal yang dikerjakan, admin `admin@rmc.local` telah dibuat dengan password acak yang hanya disimpan pada `RMC_ADMIN_PASSWORD` di .env. Baca secara lokal atau reset melalui perintah interaktif. Rahasia tersebut tidak masuk ZIP.

Helper opsional `php scripts/configure-local.php` mengatur lingkungan Laragon lokal dan membuat password acak jika belum tersedia. Helper ini untuk development lokal; konfigurasi server lain dilakukan lewat .env.example.

## Penggunaan master BOM dan SO

1. Import **master BOM terlebih dahulu** melalui Master data → Import BOM. Tidak perlu planning cycle, bulan, forecast, atau kebutuhan material bulanan.
2. Gunakan 16 header identitas BOM pada template. Setiap relasi FG–material–SOURCE–supplier memiliki USE sendiri; satu FG boleh mempunyai banyak material. Checkbox pembentukan master menyiapkan FG, material, dan supplier yang belum ada.
3. Preview menampilkan validasi dan perubahan atribut. Commit menambah atau memperbarui identitas yang ada. Relasi yang tidak ada di file tetap tersimpan; gunakan nonaktifkan pada master BOM untuk menghentikannya.
4. Import SO dengan memilih **bulan forecast terlebih dahulu**, lalu siklus dan mode. Untuk satu bulan cukup pilih bulan forecast; bulan akhir mengikuti bulan yang sama. Bulan akhir lain dapat dipilih untuk rentang beberapa bulan. Matching tepat memakai `SO.Erp No = BOM.PART NO FG ERP`. FG harus mempunyai master BOM aktif; SO tidak membuat master FG baru. Pembentukan customer baru dari SO tetap tersedia.
5. Kebutuhan seluruh material FG dihitung sebagai **jumlah qty SO FG/bulan × USE setiap relasi BOM**, kemudian dijumlahkan per material dan SOURCE. Hanya material FG dalam demand siklus yang masuk perhitungan; material FG lain tidak meminta input PO/stok.
6. Setelah konfirmasi SO, buka **Sales order → BOM Conversion** atau tombol **Lihat BOM Conversion** pada detail batch. Tabel dan export Excel memakai 16 kolom BOM, lalu satu kolom hasil per bulan seperti Oct-26 sampai Feb-27. Setiap relasi BOM muncul sekali; qty SO dari ERP FG yang sama dijumlahkan per bulan sebelum dikalikan USE. Hasil mengikuti SO aktif serta master BOM terbaru.
6. Isi PO, ADD, dan stok, tinjau hasil, lalu simpan snapshot.

Gunakan worksheet pertama dengan header pada baris 1. SO memiliki tepat 7 kolom identitas: Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., dan Erp No. Template menambahkan kolom qty setelah Erp No untuk setiap bulan forecast yang dipilih. File wajib memuat qty untuk bulan tersebut. FG yang sama boleh muncul pada destination berbeda; kuantitasnya dijumlahkan untuk kebutuhan material.

Master BOM berlaku lintas bulan dan siklus hingga direvisi atau dinonaktifkan. Kolom bulan/FORECAST dari workbook BOM lama diabaikan dalam pembentukan master, tetapi seluruh nilai sumber tetap disimpan untuk audit dan export. Form manual menerima 16 kolom yang sama dengan template, dalam urutan yang sama. Satuan yang sudah ada di master material dipertahankan sebagai metadata internal. Master nonaktif tidak diaktifkan ulang secara diam-diam.

Bulan SO/Forecast dapat berupa `Nov-28`, `November 2028`, `Okt-28`, `2028-11`, atau tanggal Excel yang ditampilkan sebagai bulan. Dua digit tahun diartikan 2000–2099. Angka wajib valid dan tidak negatif; sel kosong bukan nol. Pada SNP, USE, dan RASIO NG BOM, koma atau titik diterima sebagai tanda desimal tanpa pemisah ribuan: `2,344` disimpan sebagai `2.344000`. Nilai dengan pemisah campuran ditolak. Kode dicocokkan persis setelah trim, termasuk kapitalisasi dan leading zero.

## Aturan periode, revisi, dan versi master

- **SO/Forecast siklus baru:** siklus dan input PO BEFORE awal tersendiri.
- **Lanjut SO/Forecast:** menambah bulan berurutan untuk jenis sumber tersebut.
- **Revisi SO/Forecast:** mengganti seluruh dataset jenis sumber pada bulan terpilih, termasuk mengeluarkan identitas yang tidak lagi ada di file. Versi sebelumnya diarsipkan dengan `superseded_at`.
- **BOM:** tidak memiliki coverage bulanan. Import memperbarui identitas FG–material–SOURCE–supplier; input manual merevisi satu relasi. Perubahan supplier/SOURCE pada file membentuk identitas lain, sehingga relasi lama perlu dinonaktifkan bila sudah tidak dipakai.
- Revisi/nonaktifkan BOM memengaruhi perhitungan aktif semua siklus dan membuat snapshot lama ditandai historis. Angka dalam snapshot tidak ditimpa.
- Preview SO dan BOM mencatat revision master. Jika master berubah sebelum commit, preview ditolak dan harus dibuat ulang, termasuk SO yang akan membuat siklus baru.
- Reprocess membuat preview baru; BOM lama diproses sebagai master tetap. Tidak ada commit otomatis.

Migrasi `2026_10_31_000027` mempertahankan seluruh data lama dan mempromosikan dataset BOM pada periode terbaru menjadi master awal. Satu dataset lengkap dipilih agar versi lama dan material yang sudah dikeluarkan tidak digabungkan kembali. Lihat [rincian master BOM](docs/bom-master.md).

## Perhitungan

Matching memakai `SO.Erp No = BOM.PART NO FG ERP`. Semua baris SO untuk FG/bulan dijumlahkan, dikalikan USE setiap BOM item, lalu dijumlahkan berdasarkan material dan SOURCE.

Basis demand harus dipilih secara eksplisit:

- SO: kuantitas sales order × USE (default).
- MARKETING: kuantitas Forecast Marketing × USE.

BOM hanya menyimpan komposisi material dan USE. Kolom bulanan lama menjadi arsip sumber. RASIO NG tersimpan dan tidak dikalikan. Temuan demand tanpa BOM, satuan berbeda, bulan demand belum tersedia, dan master invalid ditampilkan pada laporan. Data sumber yang tidak lengkap memblokir snapshot; warning dapat ditinjau tanpa menyembunyikan temuannya.

```text
TOTAL STOCK END    = WH1 + WH2
BALANCE            = TOTAL STOCK END - SO PLAN
TOTAL              = PO + ADD
ESTIMASI STOCK END = TOTAL + BALANCE
USE/DAY            = SO PLAN / 21
LEVEL STOCK DAY    = ESTIMASI STOCK END / USE/DAY
PRESENTASE         = (SO PLAN - PO BEFORE) / PO BEFORE × 100
```

LEVEL STOCK DAY dan PRESENTASE bernilai 0 bila penyebutnya nol, sesuai IFERROR. PRESENTASE disimpan sebagai angka persen (misalnya 30 berarti 30%, bukan 0,30). UI menampilkan dua desimal; nilai sumber disimpan enam desimal, dan formula menggunakan BCMath sampai 12 desimal untuk menghindari pembulatan berantai yang besar. Estimasi negatif dipertahankan, tidak dipaksa menjadi nol.

PO BEFORE awal hanya pada Base Month. Bulan selanjutnya mengambil TOTAL bulan sebelumnya dalam siklus/material/SOURCE yang sama. Jika input pendahulu atau urutan belum lengkap, tampilkan error; tidak ada fallback nol. Simpan input menggunakan preview: tabel dampak menampilkan bulan ini dan seluruh bulan berikutnya. Setelah commit, hasil dihitung ulang secara kronologis dari input tersimpan.

WH1/WH2 disimpan di warehouse_stocks berdasarkan cycle, material, period, warehouse, **dan SOURCE**. Angka stok LOCAL/IMPORT adalah **alokasi stok**. Bila material yang sama dipakai pada kedua SOURCE, bagi stok fisiknya ke masing-masing alokasi; jangan memasukkan seluruh stok yang sama dua kali. Satuan mentah tidak dikonversi otomatis.

## Pengamanan dan batas operasional

Semua route bisnis memerlukan auth dan permission; halaman pengguna/role juga mewajibkan role Admin di backend. CSRF aktif, session diregenerasi saat login, dan password Laravel-hashed. Nonaktifkan master menggantikan hard delete; perubahan kode kunci yang sudah terhubung diblokir. Audit tidak memiliki route hapus.

Input .xlsx/.xls dibatasi MIME, ekstensi, workbook type, ukuran upload (default 10 MB), baris (default 5000), kolom (200), serta ukuran XML terkompresi (100 MB setelah ekstraksi). Rentang siklus maksimal 120 bulan; jumlah kolom file tetap mengikuti batas 200. Import sinkron dengan batas tersebut; tidak ada tombol/progress queue yang belum terhubung.

Transaksi dan lock cycle menyerialisasi commit, preview memakai optimistic revision, dan lock MySQL `rmc_master_write` menjaga penulisan master lintas siklus. Export memakai tipe sel eksplisit untuk menghindari formula injection. Export sumber mempertahankan semua header/nilai, termasuk formula sebagai teks aman. Download file asli mengembalikan workbook unggahan asli.

Untuk produksi: APP_DEBUG=false, APP_ENV=production, APP_URL/HTTPS benar, SESSION_SECURE_COOKIE=true, kredensial DB terbatas, folder storage/bootstrap/cache writable, dan backup database serta storage/app/private bersama-sama. Password dari .env hanya untuk bootstrap; kosongkan setelah akun dibuat. Jalankan `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache` setelah konfigurasi final.

## Pemeriksaan manual

Jalankan `php scripts/check-bom-master.php` untuk regresi master BOM/SO menggunakan database SQLite di memori. Lengkapi dengan pemeriksaan operator berikut:

- [ ] CRUD semua master, pencarian/filter/sort/pagination/export, Admin/Staff/Viewer.
- [ ] Header tetap SO (7) dan BOM (16), kolom tambahan, leading zero, dan header asli pada export.
- [ ] Import BOM tanpa periode; upload SO/Forecast terkunci sebelum periode dipilih.
- [ ] Bulan SO/Forecast lintas tahun; master BOM yang sama dipakai pada bulan/siklus berbeda.
- [ ] Bulan/header wajib hilang, duplikasi baris, angka kosong/invalid, SOURCE invalid, referensi nonaktif.
- [ ] Matching ERP, beberapa destination untuk FG sama, beberapa FG ke material sama, pemisahan LOCAL/IMPORT.
- [ ] RASIO NG tidak mengubah kebutuhan; perbedaan nilai kebutuhan Excel dilaporkan.
- [ ] Semua rumus terhadap Excel, penyebut nol, dan estimasi stok negatif.
- [ ] PO BEFORE awal manual; berikutnya otomatis; preview revisi PO/ADD dan dampak berantai.
- [ ] Lanjut periode, revisi satu bulan tanpa kehilangan bulan lain, siklus baru independen.
- [ ] Gagal commit tidak menyisakan perubahan setengah jadi; preview kedaluwarsa tidak bisa commit.
- [ ] Input stok tidak menimpa periode/source lain; snapshot historis dan audit tersimpan.
- [ ] Forecast input/import/revisi/export serta laporan kebutuhan, mismatch, dan stok.
- [ ] Seluruh halaman utama dan tablet; pagination pada dataset lebih dari satu halaman.
- [ ] `php artisan route:list --except-vendor`, `php artisan migrate:status`, syntax PHP dan Blade terkompilasi.

Hasil yang benar-benar dijalankan tercatat terpisah di [docs/manual-checks.md](docs/manual-checks.md). Workbook di [docs/samples](docs/samples) **semuanya DUMMY, bukan data perusahaan**. Workbook formula sudah dihitung ulang dan disimpan oleh Microsoft Excel pada komputer ini. Untuk membuat ulang contoh: `php scripts/create-dummy-workbooks.php` (hanya menulis file, tidak mengisi database).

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
- **PO BEFORE bulan berikutnya kosong:** lengkapi input mulai Base Month tanpa lompatan; jangan mengisi PO BEFORE manual di bulan lanjutan.
- **Gagal lock:** tunggu proses commit pengguna lain selesai lalu ulangi.
- **MySQL max_allowed_packet/memory:** pecah sumber mengikuti horizon dan batas import; backup sebelum revisi operasional.
- **Office interop PowerShell rusak:** ini tidak memengaruhi aplikasi. Excel tidak diperlukan server-side; pembacaan/penulisan XLSX memakai PhpSpreadsheet.

## Distribusi

`php scripts/package.php` membuat `RMC-Control-Laravel12.zip` di workspace induk. Script menyertakan source, dependency PHP, aset produksi, dokumentasi, dan workbook DUMMY; mengecualikan rahasia dan runtime. Diagram relasi, uraian migration/index/FK, daftar model/controller/request/service, daftar seluruh file, dan hasil pemeriksaan tersedia di folder docs.

