# SIPusing — Laravel 12 + MySQL

Aplikasi internal SIPusing (Sistem Informasi Purchasing) berbasis Laravel 12, PHP 8.3+, MySQL, Blade, Bootstrap 5.3, dan aset CSS/JavaScript lokal tanpa npm atau Vite. Implementasi berada pada folder ini: `rmc-controller/` di dalam workspace induk.

## Fitur yang terhubung

- Login/logout, pembatasan percobaan login, akun aktif/nonaktif, pengguna, role, dan permission. RBAC internal memakai tabel relasional; tidak ada Spatie atau sistem izin kedua.
- Satu tabel `bom_master` berisi 20 kolom BOM, termasuk FG, material, SOURCE, supplier, dan USE; import tanpa periode, input manual berversi, preview revisi/nonaktifkan, dan export.
- BOM Conversion: 20 kolom BOM diikuti kebutuhan material per bulan forecast, dihitung dari total qty SO per FG/bulan × USE, dengan filter dan export Excel.
- SO dan master BOM: template sesuai jenis sumber, upload Excel, pemeriksaan header, preview, kesalahan per baris, perbandingan revisi, konfirmasi commit, riwayat, reprocess, file asli, dan export seluruh kolom sumber.
- Calculation Material: filter SOURCE IMPORT/LOCAL, harga, jumlah FG, plan bulat kelipatan SNP, import Excel stok awal terpisah dari target level per material/bulan, stock end lintas bulan, dan export; input disimpan melalui migration pada database aplikasi. Panduan: [Calculation Material](docs/calculation-import.md).
- A3 Report: kontrol bulanan material IMPORT/LOCAL dari BOM aktif dan Calculation Material, import Beginning dan MIN, input receipt/out harian, import Excel banyak material untuk pengeluaran satu tanggal, rollover stok awal, kalender hari libur, dan audit. Panduan: [A3 Report](docs/a3-report.md).
- Satu rencana aktif, periode `YYYY-MM-01` global, tambah bulan, tambah/perbarui SO, dan revisi bulan.
- Pemeriksaan integrasi terisolasi tersedia melalui `php scripts/check-bom-master.php` dan `php scripts/check-a3-report.php` (SQLite di memori, tanpa mengubah database operasional). Tidak memerlukan PHPUnit/Pest.

Dokumentasi lengkap: [arsitektur dan diagram](docs/architecture.md), [seluruh migration](docs/migrations.md), [daftar file](docs/FILES.md), dan [hasil pemeriksaan manual](docs/manual-checks.md). Lihat juga [screenshot dashboard](docs/screenshots/dashboard-desktop.png) dan [tampilan tablet](docs/screenshots/dashboard-tablet.png).

Panduan lokasi form, komponen, dan proses data: [struktur Blade](docs/struktur-blade.md).

## Kebutuhan lingkungan

- PHP >= 8.3 dengan bcmath, PDO MySQL, mbstring, intl, ctype, curl, dom, fileinfo, gd, iconv, libxml, SimpleXML, xml, xmlreader, xmlwriter, zip, zlib.
- MySQL 8+ dengan InnoDB dan utf8mb4; Composer 2.
- Node.js/npm tidak diperlukan untuk instalasi atau menjalankan aplikasi. Node.js hanya opsional untuk formatter development.
- Browser modern; JavaScript aktif untuk modal konfirmasi, sidebar tablet, dan penguncian upload.
- PhpSpreadsheet `~5.0` sebagai engine XLS/XLSX, tanpa dependency framework Excel tambahan. Versi terkunci dalam composer.lock.
- Bootstrap 5.3.8 (bundle JavaScript sudah menyertakan Popper) dan Bootstrap Icons 1.13.1 disertakan di `public/assets/vendor`, termasuk font dan lisensi.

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
php artisan rmc:upgrade-bom-details
php scripts/publish-assets.php
php artisan serve --host=127.0.0.1 --port=8000 --no-reload
```

Buka http://127.0.0.1:8000. Jalankan MySQL dari Laragon terlebih dahulu. Untuk menjalankan aplikasi beserta penyalinan aset terbaru, gunakan `composer run dev`. Setelah mengedit `resources/css/app.css` atau `resources/js/app.js`, jalankan `php scripts/publish-assets.php`, lalu muat ulang browser. Perintah PHP ini memakai file lokal dan tidak memerlukan internet, Node.js, npm, atau Vite.

Untuk Laragon/Apache, DocumentRoot harus menunjuk **folder aplikasi ini/public**. Jangan menjadikan workspace induk, folder aplikasi, atau storage sebagai document root.

ZIP baru yang dibuat dengan `php scripts/package.php` menyertakan vendor dan public/assets, sehingga pemasangan Composer bisa dilewati bila versi PHP dan semua ekstensi cocok. ZIP lama perlu dibuat ulang untuk menyertakan perubahan aset lokal ini. `composer install` tetap tersedia untuk memulihkan dependency dari lockfile. ZIP tidak berisi .env, password, APP_KEY, database, session, hasil upload pengguna, ataupun log.

## Akun awal dan seeder

Seeder membuat role **Admin**, **Warehouse**, **Viewer**, permission modul, dan unit dasar. AdminSeeder membuat **satu akun Admin awal** dari konfigurasi `.env`; tidak memerlukan `php artisan rmc:admin`.

Sebelum pemasangan database baru, isi konfigurasi berikut pada `.env` server:

```dotenv
RMC_ADMIN_NAME=Administrator
RMC_ADMIN_EMAIL=admin@rmc.local
RMC_ADMIN_PASSWORD="<password-pribadi-Anda>"
```

Ganti placeholder password dengan password pilihan sendiri, minimal 12 karakter dengan huruf besar, huruf kecil, dan angka. Lalu jalankan dari direktori yang berisi `artisan`:

```powershell
php artisan migrate --seed --force
```

Jika migration sudah dijalankan, cukup `php artisan db:seed --force`. Login memakai `RMC_ADMIN_EMAIL` dan `RMC_ADMIN_PASSWORD` yang diatur sebelum seed pertama. Pada server dengan konfigurasi cache, perbarui konfigurasi cache sesuai proses deployment setelah mengubah environment.

Seeder hanya menyiapkan Admin pertama. Seed ulang tidak menambah Admin lain, mengganti password, mengaktifkan kembali akun nonaktif, atau menghapus pengguna lain, walaupun konfigurasi admin awal berubah. Jika belum ada Admin dan konfigurasi tidak valid, proses seed gagal dengan pesan konfigurasi yang harus diperbaiki. Email akun non-admin yang sudah ada tidak dipromosikan otomatis.

Jika database operasional diimpor dari instalasi lama, akun dan password dalam database tersebut tetap dipakai. Kredensial bootstrap di `.env` hanya berlaku ketika Admin pertama dibuat, bukan untuk reset akun lama. Sesudah login, kelola akun dan password melalui menu **Pengguna**. Perintah `rmc:admin` tetap tersedia sebagai alat pemulihan opsional.

Password awal untuk database baru disiapkan pada `RMC_ADMIN_PASSWORD` di `.env` lokal jika sebelumnya kosong. Salin konfigurasi admin ini secara pribadi ke environment server bila ingin memakainya pada instalasi baru. Password tidak dimasukkan ke source, `.env.example`, atau ZIP. Helper `php scripts/configure-local.php` hanya untuk development lokal.

Pemeriksaan terisolasi: `php scripts/check-admin-seeder.php` (SQLite di memori, termasuk seed pertama, seed ulang, validasi, login, dan pemeliharaan akun yang sudah ada).

Profil akses bawaan:

- **Admin**: akses seluruh modul, termasuk pengelolaan pengguna dan role.
- **Warehouse**: hanya A3 Report; dapat mengisi stok, mengatur hari libur, serta mengimpor barang keluar dan Schedule Receipt. Login langsung membuka A3.
- **Viewer**: melihat seluruh modul, termasuk audit, daftar pengguna, dan daftar role; tidak dapat menambah, mengedit, menghapus, atau melakukan import data.

Pilih role pada menu **Pengguna** saat membuat atau mengedit akun. Permission ketiga profil sistem tetap; role tambahan dapat disesuaikan. Jika akun diberi beberapa role, izinnya digabungkan.

Pengaturan role memakai `RolePermissionSeeder` yang sudah ada, tanpa migration role tambahan. Pada instalasi lama jalankan `php artisan db:seed --class=RolePermissionSeeder --force`. Seeder mengganti profil sistem Staff RMC menjadi Warehouse sambil mempertahankan akun, password, dan keanggotaan. Seeder ulang menerapkan kembali permission profil sistem.

Pemeriksaan akses terisolasi: `php scripts/check-bom-master.php --access-roles` (akses URL, penolakan aksi, navigasi, login Warehouse, dan pembaruan profil melalui seeder).

## Satu rencana aktif

Seluruh SO memakai satu rencana aktif dengan periode bulanan global. Tidak ada menu untuk membuat atau memilih planning cycle. Bulan ditambahkan otomatis ketika SO disimpan, baik melalui input manual maupun impor. Setiap pilihan rentang maksimal 120 bulan.

Migration `2026_11_05_000005_use_single_active_planning.php` mempertahankan SO, qty, periode, dan riwayat impor lama. Metadata cycle lama disimpan pada summary batch. Jika terdapat SO yang sama pada bulan yang sama dari cycle berbeda, migrasi berhenti sebelum perubahan agar demand tidak terhitung ganda.

## Input SO manual

Buka **Sales order → Input SO → Input manual**. Pilih rentang bulan dan mode, lalu **Tampilkan bulan**. Isi tujuh kolom identitas dan qty. Customer Code, Customer Name, dan Erp No wajib diisi; Erp No harus cocok persis dengan PART NO FG ERP pada BOM aktif.

Pada seluruh mode input SO, ketujuh kolom identitas wajib diisi. Qty kosong atau kolom bulan terpilih yang tidak tersedia di Excel otomatis menjadi 0; bulan yang tidak ingin diperbarui perlu dikeluarkan dari rentang pilihan. Tambah bulan memerlukan bulan tanpa SO aktif; qty kosong juga menjadi 0. Revisi manual memperbarui identitas SO yang sedang diisi pada bulan terpilih. Untuk mengganti seluruh dataset pada suatu bulan, gunakan Revisi bulan pada impor Excel.

Qty menerima titik atau koma desimal tanpa pemisah ribuan, maksimal enam desimal. Klik **Periksa & preview**, tinjau, lalu **Konfirmasi & simpan**. Preview berlaku 30 menit. Perubahan SO atau master setelah preview memerlukan preview baru.

Edit menggabungkan qty aktif dari seluruh batch untuk identitas yang sama. Admin atau role tambahan dengan izin `import.manage` dapat menyimpan. Penghapusan hanya tersedia untuk Admin aktif.

## Akumulasi Material

Buka **Sales order → Akumulasi Material** untuk melihat total kebutuhan per PART NO ERP dan bulan dari seluruh FG. Baris dengan PART NO ERP, SOURCE, dan UNIT yang sama dijumlahkan. LOCAL/IMPORT dan satuan yang berbeda tetap dipisahkan. Filter bulan, SOURCE, pencarian material, pagination, dan export Excel mengikuti data SO aktif dan BOM terbaru. Jumlah dihitung sebelum pagination sehingga kontribusi dari seluruh halaman ikut masuk.

Tabel Master BOM, Unit, Kategori, DIV, Customer, Supplier, dan Status BOM menyediakan pencarian, pagination 10/25/50/100 baris, serta nomor urut yang berlanjut antarhalaman. Klik judul kolom berikon panah untuk mengubah urutan menaik/menurun. Filter dan urutan tetap terbawa saat pindah halaman; mengubah jumlah baris atau urutan kembali ke halaman pertama. Pagination dan pengurutan diproses di server melalui file yang sudah ada, tanpa library tambahan. Kolom VALIDASI SO tetap otomatis dan dapat difilter.

## Master Unit

Buka **Master data → Unit** untuk menambah atau mengedit kode, nama, dan status satuan. Admin atau role tambahan memakai izin `master.manage`; Viewer dapat melihat daftar dengan izin `master.view`. Hapus hanya tersedia bagi Admin untuk unit yang belum dipakai BOM maupun riwayatnya. Kode unit yang sudah dipakai tidak dapat diganti; unit yang masih dipakai BOM aktif tidak dapat dinonaktifkan.

Dropdown **UNIT** pada tambah/edit BOM memakai unit aktif. Kolom UNIT berada setelah RASIO NG pada tabel, detail, preview, template, export BOM, dan BOM Conversion. UNIT wajib diisi menggunakan kode aktif dari Master Unit. File import wajib memuat seluruh kolom input BOM; header atau nilai kosong ditolak. Data lama tetap dapat dibaca, tetapi harus dilengkapi saat direvisi.

Jalankan `php artisan migrate` lalu `php artisan db:seed --class=UnitSeeder` pada instalasi yang sudah ada. Seeder menyediakan PCS, KG, M, L, dan SET tanpa menimpa perubahan unit yang sudah ada. BOM lama tidak diberi unit secara otomatis.

## Tampilan Data SO

Buka **Sales order → Data SO** untuk melihat SO yang sudah dikonfirmasi. Tabel berisi 7 kolom identitas sumber diikuti qty setiap bulan forecast, dengan filter bulan, pencarian, pagination, dan export Excel seluruh hasil. Admin dan Viewer dapat membukanya sesuai izin `import.view`.

Satu identitas SO (customer code, destination, ERP FG, part no, dan model code) tampil satu kali; bulan dari beberapa impor digabungkan dan hanya kuantitas aktif yang digunakan. Revisi sebagian bulan langsung tercermin tanpa menghitung ulang versi lama. Nama customer/model mengikuti baris aktif terbaru pada periode yang ditampilkan. Nilai 0 tetap nol, sedangkan tanda — berarti bulan tersebut belum memiliki data.

Jumlah **Bulan forecast**, pilihan bulan, tabel, dan export mengikuti periode global. Menghapus SO tidak menghapus periodenya. Gunakan filter bulan untuk menampilkan periode tertentu.

Tombol **Hapus** pada Data SO hanya tersedia untuk Admin aktif. Penghapusan mengikuti filter bulan dan identitas yang dipilih. SO lain, riwayat revisi, dan sumber impor tetap tersimpan; audit mencatat perubahan. Preview lama dibatalkan.

Blade halaman berada di `resources/views/sales-orders/index.blade.php`, controller di `app/Http/Controllers/SalesOrderController.php`, query/penyusunan data di `app/Services/SalesOrderDataService.php`, dan penghapusan di `app/Services/SalesOrderManagementService.php`.

## Penggunaan master BOM dan SO

1. Import **master BOM terlebih dahulu** melalui Master data → BOM Master → Import BOM. Tidak perlu memilih periode.
2. Gunakan 20 header BOM pada template. Setiap relasi FG–material–SOURCE–supplier memiliki USE sendiri; satu FG boleh mempunyai banyak material. Seluruh nilai disimpan langsung pada baris BOM; tidak ada master FG, material, atau supplier terpisah.
3. Preview menampilkan validasi dan perubahan atribut. Commit menambah atau memperbarui identitas yang ada. Relasi yang tidak ada di file tetap tersimpan; gunakan nonaktifkan pada master BOM untuk menghentikannya.
4. Import SO dengan memilih **bulan forecast terlebih dahulu**, dan mode. Untuk satu bulan cukup pilih bulan forecast; bulan akhir mengikuti bulan yang sama. Bulan akhir lain dapat dipilih untuk rentang beberapa bulan. Matching tepat memakai `SO.Erp No = BOM.PART NO FG ERP`. FG harus mempunyai master BOM aktif; SO membaca ERP FG langsung dari baris BOM aktif. Customer Code dan Customer Name langsung mengikuti data sumber SO; tidak ada master customer terpisah.
5. Kebutuhan seluruh material FG dihitung sebagai **jumlah qty SO FG/bulan × USE setiap relasi BOM**, kemudian dijumlahkan per material dan SOURCE.
6. Setelah konfirmasi SO, buka **Sales order → BOM Conversion** atau tombol **Lihat BOM Conversion** pada detail batch. Tabel dan export Excel memakai 20 kolom BOM, lalu satu kolom hasil per bulan seperti Oct-26 sampai Feb-27. Setiap relasi BOM muncul sekali; qty SO dari ERP FG yang sama dijumlahkan per bulan sebelum dikalikan USE. Hasil mengikuti SO aktif serta master BOM terbaru.

Gunakan worksheet pertama dengan header pada baris 1. SO memiliki tepat 7 kolom identitas: Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., dan Erp No. Template menambahkan kolom qty setelah Erp No untuk setiap bulan forecast yang dipilih. File wajib memuat qty untuk bulan tersebut. FG yang sama boleh muncul pada destination berbeda; kuantitasnya dijumlahkan untuk kebutuhan material.

SO hanya memproses kolom bulan dalam rentang forecast yang dipilih, termasuk bulan akhirnya. Jika bulan akhir Februari 2027 sementara Excel memuat data hingga April 2027, kolom Maret dan April diabaikan dalam preview, validasi kuantitas, penyimpanan SO bulanan, dan BOM Conversion. Kolom bulan sebelum awal forecast juga diabaikan. Sel kosong, formula bermasalah, dan header duplikat pada bulan di luar rentang tidak menghambat impor; qty kosong atau kolom bulan terpilih yang tidak tersedia otomatis menjadi 0, sedangkan angka tidak valid tetap ditolak. File asli serta seluruh nilai sumber tetap tersimpan untuk audit dan export sumber.

Master BOM berlaku untuk seluruh periode hingga direvisi atau dinonaktifkan. Kolom bulan/FORECAST dari workbook BOM lama diabaikan dalam pembentukan master, tetapi seluruh nilai sumber tetap disimpan untuk audit dan export. Form manual menerima kolom yang sama dengan template, dalam urutan yang sama. Nonaktifkan baris BOM untuk menghentikan pemakaiannya; import baru yang dikonfirmasi membentuk versi aktif baru.

Bulan SO dapat berupa `Nov-28`, `November 2028`, `Okt-28`, `2028-11`, atau tanggal Excel yang ditampilkan sebagai bulan. Dua digit tahun diartikan 2000–2099. Angka wajib valid dan tidak negatif; sel kosong bukan nol. Pada SNP, USE, dan RASIO NG BOM, koma atau titik diterima sebagai tanda desimal tanpa pemisah ribuan: `2,344` disimpan sebagai `2.344000`. Nilai dengan pemisah campuran ditolak. Kode dicocokkan persis setelah trim, termasuk leading zero. Nama kategori otomatis menjadi huruf besar saat input manual maupun import.

## Mode import SO

| Mode | Hasil |
| --- | --- |
| Tambah/perbarui SO | Tambah identitas atau perbarui seluruh bulan terpilih; qty kosong otomatis menjadi 0. |
| Tambah bulan | Isi bulan yang belum memiliki SO aktif. |
| Revisi bulan | Ganti seluruh SO pada rentang terpilih, termasuk mengeluarkan identitas yang tidak ada di file. |

Mode tersedia sejak impor pertama pada rencana yang sama. Bulan lain dan versi qty sebelumnya tetap tersimpan. File duplikat memerlukan pilihan penggunaan ulang yang eksplisit. Reprocess membuat preview baru; batch Tambah bulan yang sudah dikonfirmasi diproses sebagai Tambah/perbarui SO.

Master BOM berlaku untuk seluruh periode sampai direvisi atau dinonaktifkan. Perubahan master membatalkan preview lama. Lihat [aturan SO](docs/so-import.md) dan [master BOM](docs/bom-master.md).

## Perhitungan

Matching memakai `SO.Erp No = BOM.PART NO FG ERP`. Qty SO aktif untuk seluruh customer/destination dijumlahkan per FG dan bulan, kemudian dikalikan USE setiap relasi BOM:

```text
Kebutuhan material per relasi BOM = total qty SO FG/bulan × USE
```

Hasil ditampilkan dan diekspor melalui BOM Conversion; tidak ada tabel hasil konversi tersendiri. SOURCE/supplier/FG yang berbeda tetap menjadi baris BOM terpisah. RASIO NG dan SNP disimpan sebagai atribut tanpa mengubah rumus. Perhitungan memakai BCMath dan presisi enam desimal. Bulan tanpa SO tetap kosong; kuantitas nol eksplisit tetap nol.

## Database sesuai lingkup saat ini

Modul aktif adalah SO, BOM, BOM Conversion, Akumulasi Material, Calculation Material, dan A3 Report untuk pencatatan aktual material IMPORT/LOCAL. Atribut dan versi BOM disimpan pada `bom_master`, kategori pada `categories`, dan satuan pada `units`. Kategori hanya menyimpan nama dan dimulai tanpa data bawaan.

`planning_state` menyimpan satu revision rencana; `planning_periods.month` unik secara global. SO dan batch tidak memakai foreign key cycle.

Instalasi baru memakai `php artisan migrate --seed`, kemudian `php artisan rmc:upgrade-bom-details`. Untuk database lama, cadangkan terlebih dahulu dengan `php scripts/backup-database.php`, lalu jalankan `php artisan migrate`. Backup berada pada `storage/app/private/backups` dan tidak disertakan dalam Git.

Lihat [daftar migration](docs/migrations.md) untuk relasi dan perubahan skema.

## Pengamanan dan batas operasional

Semua route bisnis memerlukan auth dan permission; daftar/detail pengguna dan daftar role memakai permission lihat tersendiri, sedangkan pengelolaannya mewajibkan Admin di backend. CSRF aktif, session diregenerasi saat login, dan password Laravel-hashed. Tombol Hapus pada daftar/detail BOM menghapus satu baris secara permanen dan hanya dapat digunakan Admin aktif, dengan konfirmasi dan pemeriksaan revision. Penghapusan memengaruhi BOM Conversion aktif; snapshot sebelum hapus dicatat pada audit, sedangkan sumber dan riwayat impor tetap tersimpan. Opsi nonaktifkan tetap tersedia untuk menghentikan pemakaian master. Audit tidak memiliki route hapus.

Input .xlsx/.xls dibatasi MIME, ekstensi, workbook type, ukuran upload (default 10 MB), baris (default 5000), kolom (200), serta ukuran XML terkompresi (100 MB setelah ekstraksi). Pilihan rentang per impor maksimal 120 bulan; jumlah kolom file tetap mengikuti batas 200. Import sinkron dengan batas tersebut; tidak ada tombol/progress queue yang belum terhubung.

Transaksi dan lock rencana menyerialisasi commit. Preview memakai optimistic revision, dan lock MySQL `rmc_master_write` menjaga konsistensi penulisan SO, master, serta draft. Export memakai tipe sel eksplisit untuk menghindari formula injection. Export sumber mempertahankan semua header/nilai, termasuk formula sebagai teks aman. Download file asli mengembalikan workbook unggahan asli.

Untuk produksi: APP_DEBUG=false, APP_ENV=production, APP_URL/HTTPS benar, SESSION_SECURE_COOKIE=true, kredensial DB terbatas, folder storage/bootstrap/cache writable, dan backup database serta storage/app/private bersama-sama. Password dari .env hanya untuk bootstrap; kosongkan setelah akun dibuat. Jalankan `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache` setelah konfigurasi final.

## Aset lokal tanpa npm

Ketiga layout (aplikasi, login, dan error 403) memuat `resources/views/layouts/assets.blade.php`. Bootstrap, font ikon, dan aset aplikasi dilayani langsung dari `public/assets`, sehingga tampilan tidak bergantung pada CDN atau Vite manifest. Source aplikasi tetap berada di `resources/css/app.css` dan `resources/js/app.js`; `php scripts/publish-assets.php` menyalinnya menjadi file siap pakai. Jalankan perintah ini setelah mengubah source, sebelum deploy, atau gunakan `composer run dev` untuk menyalinnya sebelum server dimulai. Helper packaging juga menjalankannya otomatis. File `public/assets/app.css` dan `public/assets/app.js` adalah hasil salinan; edit source di `resources`, lalu jalankan helper.

## Format kode

Kode memakai indentasi empat spasi. PHP dirapikan dengan Prettier PHP untuk pemenggalan baris, kemudian Laravel Pint untuk gaya Laravel. Blade memakai [Chisel](https://github.com/fortephp/chisel), sedangkan JavaScript, CSS, dan konfigurasi JSON memakai Prettier. Formatter hanya mencakup kode proyek; vendor, node_modules, storage, build, dan `.env` tidak ikut diformat.

Formatter berikut bersifat opsional dan memerlukan `npm install` setelah `composer install`. Abaikan langkah ini jika hanya ingin menjalankan aplikasi tanpa npm:

```powershell
npm.cmd run format
npm.cmd run format:check
```

Per bagian tersedia `format:php`, `format:views`, dan `format:assets`. `format:check` memeriksa gaya PHP melalui Pint serta format Blade/aset melalui Prettier tanpa mengubah kode. Setelah merapikan kode, jalankan `php scripts/check-bom-master.php` dan `php scripts/publish-assets.php` untuk memeriksa regresi serta menyalin aset terbaru.

## Pemeriksaan manual

Jalankan `php scripts/check-bom-master.php` untuk regresi master BOM/SO menggunakan database SQLite di memori. Lengkapi dengan pemeriksaan operator berikut:

- [ ] CRUD BOM Master, pencarian/filter/sort/pagination/export, Admin/Staff/Viewer.
- [ ] Header tetap SO (7) dan BOM (17), kolom tambahan, leading zero, dan header asli pada export.
- [ ] Import BOM tanpa periode; upload SO terkunci sebelum periode dipilih.
- [ ] Bulan SO lintas tahun; master BOM yang sama dipakai pada bulan berbeda.
- [ ] Bulan/header wajib hilang, duplikasi baris, angka kosong/invalid, SOURCE invalid, referensi nonaktif.
- [ ] Matching ERP, beberapa destination untuk FG sama, beberapa FG ke material sama, pemisahan LOCAL/IMPORT.
- [ ] RASIO NG tidak mengubah kebutuhan; perbedaan nilai kebutuhan Excel dilaporkan.
- [ ] Tambah bulan, tambah/perbarui SO, dan revisi satu bulan tanpa kehilangan bulan lain.
- [ ] Gagal commit tidak menyisakan perubahan setengah jadi; preview kedaluwarsa tidak bisa commit.
- [ ] Seluruh halaman utama dan tablet; pagination pada dataset lebih dari satu halaman.
- [ ] `php artisan route:list --except-vendor`, `php artisan migrate:status`, syntax PHP dan Blade terkompilasi.

Hasil yang benar-benar dijalankan tercatat terpisah di [docs/manual-checks.md](docs/manual-checks.md). Workbook di [docs/samples](docs/samples) **semuanya DUMMY, bukan data perusahaan**. Untuk membuat ulang contoh: `php scripts/create-dummy-workbooks.php` (hanya menulis file, tidak mengisi database).

## Troubleshooting

- **404/403:** login dengan akun aktif; cek role/permission. Viewer tidak bisa membuka form tambah/import.
- **419:** muat ulang form, pastikan cookie/session tersimpan, APP_URL konsisten, dan folder storage writable. Jangan menonaktifkan CSRF.
- **Database tidak ditemukan:** jalankan helper create-database; nama database mengandung tanda minus dan membutuhkan backtick pada SQL.
- **Access denied DB:** sesuaikan DB_USERNAME/DB_PASSWORD; helper lokal tidak mengubah server MySQL atau user database.
- **CSS/JavaScript tidak tampil:** jalankan `php scripts/publish-assets.php` dan pastikan folder `public/assets/vendor` lengkap, termasuk font ikon. Gunakan source terbaru yang sudah memuat layout aset lokal.
- **npm.ps1 diblokir saat memakai formatter opsional:** gunakan `npm.cmd`; npm tidak diperlukan untuk menjalankan aplikasi.
- **Package JSON invalid/BOM pada tooling opsional:** simpan file UTF-8 tanpa BOM.
- **Upload gagal/413:** sesuaikan upload_max_filesize, post_max_size, memory_limit PHP, serta RMC_UPLOAD_MAX_KB. Restart server PHP setelah mengubah php.ini.
- **Header bulan hilang:** pastikan rentang terpilih ada di file; BOM master tidak memerlukan header bulan. Header harus berada pada baris pertama worksheet pertama.
- **Data berubah sejak preview:** gunakan Reprocess atau buat preview baru.
- **Gagal lock:** tunggu proses commit pengguna lain selesai lalu ulangi.
- **MySQL max_allowed_packet/memory:** pecah sumber mengikuti horizon dan batas import; backup sebelum revisi operasional.
- **Office interop PowerShell rusak:** ini tidak memengaruhi aplikasi. Excel tidak diperlukan server-side; pembacaan/penulisan XLSX memakai PhpSpreadsheet.

## Distribusi

`php scripts/package.php` membuat `RMC-Control-Laravel12.zip` di workspace induk. Script menyertakan source, dependency PHP, aset produksi, dokumentasi, dan workbook DUMMY SO/BOM; mengecualikan rahasia dan runtime. Diagram relasi, uraian migration/index/FK, daftar model/controller/request/service, daftar seluruh file, dan hasil pemeriksaan tersedia di folder docs.
