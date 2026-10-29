# RMC Control — Laravel 12 + MySQL

Aplikasi internal Raw Material Control System berbasis Laravel 12, PHP 8.3+, MySQL, Blade, Bootstrap 5.3, dan Vite. Implementasi berada pada folder ini: `rmc-controller/` di dalam workspace induk.

## Fitur yang terhubung

- Login/logout, pembatasan percobaan login, akun aktif/nonaktif, pengguna, role, dan permission. RBAC internal memakai tabel relasional; tidak ada Spatie atau sistem izin kedua.
- CRUD Customer, Part FG, Material, Supplier, Warehouse, dan Unit: pencarian, filter status, sort, pagination, detail, audit, nonaktifkan, dan export XLSX.
- BOM dengan atribut sumber lengkap, baris FG–material–SOURCE–supplier, detail bulanan dinamis, input manual berversi, preview revisi/nonaktifkan, dan export.
- SO, BOM, dan Forecast Marketing: template dinamis, upload Excel, pemeriksaan header, preview, kesalahan per baris, perbandingan revisi, konfirmasi commit, riwayat, reprocess, file asli, dan export seluruh kolom sumber.
- Planning cycle independen, periode `YYYY-MM-01`, lanjut berurutan, revisi sebagian rentang bulan, dan siklus baru.
- Kebutuhan material per SOURCE; Calculation Local/Import; input PO/ADD/stok; preview perubahan berantai; PO BEFORE manual/otomatis; snapshot historis.
- Forecast Marketing per FG/bulan, input/revisi berversi, import, riwayat, dan export.
- Laporan kebutuhan bulanan, temuan SO–BOM, posisi stok/level stock day, export XLSX, dan audit aktivitas.
- Tidak ada folder aplikasi `tests/`, PHPUnit, Pest, ataupun automated test suite.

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

## Penggunaan SO/BOM

1. Buka Sales order → Import SO, atau Import BOM.
2. Pilih mode dan siklus/nama siklus, Base Month, lalu bulan akhir. Upload terkunci sampai langkah ini lengkap.
3. Unduh template sesuai periode bila diperlukan. Pakai worksheet pertama, header pada baris 1.
4. Unggah .xlsx/.xls. Semua header tetap wajib ada; kapitalisasi dan spasi header dinormalisasi secara aman.
5. Periksa header yang hilang, angka invalid, referensi master, SOURCE, duplikasi, dan selisih lama/baru.
6. Baca catatan bulan tambahan yang diabaikan. Semua nilai mentah, termasuk kolom tambahan, tetap tersimpan.
7. Centang konfirmasi dan commit. Seluruh operasi dalam satu transaksi; tidak ada partial commit.

SO mempertahankan 11 header tetap, termasuk Destination, Status 1/2, dan IMPORT. Identitas baris boleh memakai FG yang sama untuk destination berbeda. BOM mempertahankan 18 header tetap, termasuk STATUS mentah, USE, RASIO NG, SOURCE dan SUPPLIER di level baris.

Bulan dapat berupa `Nov-28`, `November 2028`, `Okt-28`, `2028-11`, serta format tanggal Excel yang ditampilkan sebagai bulan. Dua digit tahun diartikan 2000–2099; gunakan empat digit untuk tahun di luar itu. Semua periode dinormalisasi menjadi tanggal awal bulan. Tidak ada kolom fisik per bulan.

BOM membutuhkan **FORECAST <bulan>** dan **<bulan>** untuk setiap bulan terpilih. Sel kosong atau angka teks ambigu bukan nol. Pakai angka Excel atau desimal bertitik dengan maksimum enam desimal; maksimum input numerik 999999999999. Kode berupa teks dianjurkan; format angka Excel dengan leading zero juga dibaca dari tampilan sel. Kode FG/material dicocokkan persis setelah trim; perbedaan kapitalisasi terhadap master dilaporkan.

Pembentukan master baru dari sumber harus diizinkan melalui checkbox. Preview menyebut referensi yang akan dibentuk. Master lama tidak ditimpa; nilai sumber yang berbeda tetap berada di baris/raw values. Master nonaktif ditolak untuk pemakaian baru.

Formula pada file input memakai hasil numerik cached dari workbook, tanpa menjalankan formula sumber. Buka, hitung, dan simpan ulang di Excel bila cached value tidak tersedia. Versi file asli tetap tersedia bagi pengguna yang memiliki izin lihat import.

## Aturan periode dan revisi

- **Siklus baru:** ID terpisah, periode awal tersendiri, PO BEFORE awal manual. Tidak ada migrasi saldo otomatis lintas siklus.
- **Lanjut:** bulan baru untuk jenis sumber tersebut harus menyambung setelah bulan terakhir dataset jenis itu. SO dan BOM memiliki coverage sendiri, sehingga BOM awal dapat diimpor ke periode SO yang sudah ada.
- **Revisi:** hanya bulan dataset yang sudah tersedia; mengganti **seluruh dataset jenis sumber pada bulan terpilih**, termasuk identitas yang tidak ada lagi pada file baru. Preview menampilkan daftar identitas yang akan dikeluarkan. Gunakan file revisi lengkap untuk bulan itu.
- Kuantitas/detail bulanan versi terdahulu ditandai `superseded_at`. Batch berstatus `partially_superseded` bila bulan lain masih aktif, atau `superseded` jika sudah seluruhnya digantikan.
- Input manual forecast hanya merevisi satu FG/bulan. Revisi BOM manual membuat baris baru untuk seluruh periode aktif baris tersebut; baris yang hanya aktif pada sebagian horizon direvisi melalui import periode terpilih.
- Reprocess selalu membuat preview baru, tanpa commit otomatis. Pemulihan file identik memerlukan mode revisi dan persetujuan duplikat eksplisit.
- Perubahan setelah preview membuat preview lama kedaluwarsa berdasarkan revision siklus. Preview input manual berlaku 30 menit dan terikat sesi pengguna.
- Snapshot tidak diubah. Badge memperingatkan bila data siklus sudah berubah.

## Perhitungan

Matching memakai `SO.Erp No = BOM.PART NO FG ERP`. Semua baris SO untuk FG/bulan dijumlahkan, dikalikan USE setiap BOM item, lalu dijumlahkan berdasarkan material dan SOURCE.

Basis demand harus dipilih secara eksplisit:

- SO: kuantitas sales order × USE (default).
- BOM: FORECAST kuantitas FG pada setiap BOM item × USE.
- MARKETING: kuantitas Forecast Marketing × USE.

Kolom kebutuhan material sumber pada BOM dipertahankan sebagai pembanding; tidak dianggap kuantitas FG. RASIO NG tersimpan dan tidak dikalikan. Temuan SO tanpa BOM, BOM tanpa demand, satuan berbeda, data bulan belum tersedia, dan master invalid ditampilkan pada laporan. Data sumber yang tidak lengkap memblokir snapshot; warning dapat ditinjau tanpa menyembunyikan temuannya.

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

Tidak diperlukan folder tests. Lakukan dan catat pemeriksaan berikut:

- [ ] CRUD semua master, pencarian/filter/sort/pagination/export, Admin/Staff/Viewer.
- [ ] Header tetap SO (11) dan BOM (18), kolom tambahan, leading zero, dan header asli pada export.
- [ ] Upload SO dan BOM terkunci sebelum periode dipilih.
- [ ] Bulan di luar contoh awal, termasuk pergantian tahun dan dua kelompok bulan BOM.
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
- **Header bulan hilang:** pastikan rentang terpilih ada di file; BOM perlu kedua kelompok. Header harus berada pada baris pertama worksheet pertama.
- **Data berubah sejak preview:** gunakan Reprocess atau buat preview baru.
- **PO BEFORE bulan berikutnya kosong:** lengkapi input mulai Base Month tanpa lompatan; jangan mengisi PO BEFORE manual di bulan lanjutan.
- **Gagal lock:** tunggu proses commit pengguna lain selesai lalu ulangi.
- **MySQL max_allowed_packet/memory:** pecah sumber mengikuti horizon dan batas import; backup sebelum revisi operasional.
- **Office interop PowerShell rusak:** ini tidak memengaruhi aplikasi. Excel tidak diperlukan server-side; pembacaan/penulisan XLSX memakai PhpSpreadsheet.

## Distribusi

`php scripts/package.php` membuat `RMC-Control-Laravel12.zip` di workspace induk. Script menyertakan source, dependency PHP, aset produksi, dokumentasi, dan workbook DUMMY; mengecualikan rahasia dan runtime. Diagram relasi, uraian migration/index/FK, daftar model/controller/request/service, daftar seluruh file, dan hasil pemeriksaan tersedia di folder docs.

