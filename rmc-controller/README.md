# W-PIS — Laravel 12 + MySQL

Aplikasi internal W-PIS (Web Purchasing Inventory System) berbasis Laravel 12, PHP 8.3+, MySQL, Blade, Bootstrap 5.3, dan Vite untuk aset CSS/JavaScript. Implementasi berada pada folder ini: `rmc-controller/` di dalam workspace induk.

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
- MySQL 8+ dengan InnoDB dan utf8mb4; Composer 2; Node.js/npm.
- Node.js/npm menjalankan Vite untuk aset frontend dan mode development.
- Browser modern; JavaScript aktif untuk modal konfirmasi, sidebar tablet, dan penguncian upload.
- PhpSpreadsheet `~5.0` sebagai engine XLS/XLSX, tanpa dependency framework Excel tambahan. Versi terkunci dalam composer.lock.
- Bootstrap 5.3.8 (bundle JavaScript sudah menyertakan Popper) dan Bootstrap Icons 1.13.1 dikelola melalui npm.

Persyaratan PhpSpreadsheet diverifikasi dari [manifest resmi](https://github.com/PHPOffice/PhpSpreadsheet/blob/master/composer.json). Pembatasan permission dan akses Admin memakai Gate melalui middleware bawaan `can`, mengikuti [dokumentasi Laravel 12](https://laravel.com/docs/12.x/authorization#via-middleware). Composer memeriksa kompatibilitas dengan platform lokal.

## Instalasi dan deployment

Seluruh perintah dijalankan dari **folder yang berisi `artisan`, `composer.json`, dan `package.json`**, bukan workspace induk. Contoh lokasi Windows/Laragon saat ini:

```powershell
cd C:\laragon\www\rmc-controller\rmc-controller
```

Sesuaikan lokasi pada server Linux atau Windows lain. Aplikasi web, worker, dan scheduler harus memakai rilis kode, konfigurasi `.env`, database, serta direktori storage yang sama.

| Tujuan | Langkah database | Cara menjalankan aplikasi |
| --- | --- | --- |
| Instalasi server baru dengan database kosong | `php artisan migrate --seed --force` | Web server menuju `public/`, worker import, dan scheduler |
| Update server yang sudah memiliki data | Backup lalu `php artisan migrate --force` | Pertahankan `.env`, `APP_KEY`, dan storage; restart worker setelah update |
| Uji coba dari database kosong | `php artisan migrate:fresh --seed` | Khusus database uji yang seluruh datanya boleh dihapus |

### 1. Persiapan server

- Pastikan PHP 8.3+, ekstensi pada bagian kebutuhan lingkungan, Composer 2, dan MySQL tersedia. PHP CLI untuk worker dan PHP web harus memakai ekstensi serta konfigurasi yang sesuai.
- Salin/clone rilis proyek. Gunakan `composer.lock` dan `package-lock.json` dari rilis yang sama; jangan menggunakan `composer update` untuk deploy rutin.
- Siapkan database MySQL `rmc-controller` beserta akun aplikasi dan hak akses yang dibutuhkan pada database tersebut. Kredensial server tidak harus sama dengan Laragon lokal.
- Berikan akun web server dan akun worker akses tulis ke `storage/` dan `bootstrap/cache/`. File upload dan backup tetap berada di storage privat; jangan membuka seluruh folder proyek sebagai direktori publik.
- Untuk production gunakan domain/URL dan HTTPS yang disiapkan IT. DocumentRoot Apache/Nginx/IIS harus menunjuk **folder aplikasi `public/`**. Pada Apache aktifkan rewrite dan konfigurasi yang mengizinkan aturan `public/.htaccess`.

Contoh membuat database kosong melalui MySQL:

```sql
CREATE DATABASE `rmc-controller`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Helper `php scripts/create-database.php` juga tersedia untuk membuat database `rmc-controller`; gunakan hanya setelah konfigurasi koneksi diperiksa.

### 2. Konfigurasi environment instalasi baru

Salin template **hanya jika `.env` belum ada**. Pada PowerShell:

```powershell
Copy-Item .env.example .env
```

Pada Linux gunakan `cp .env.example .env`. Jangan menimpa `.env` server yang sudah berjalan. Periksa seluruh isi template, lalu isi konfigurasi server sebenarnya. Contoh berikut memakai placeholder, bukan kredensial siap pakai:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://wpis.perusahaan.example
APP_TIMEZONE=Asia/Jakarta

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=rmc-controller
DB_USERNAME=AKUN_DATABASE_SERVER
DB_PASSWORD=PASSWORD_DATABASE_SERVER

SESSION_DRIVER=file
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
CACHE_STORE=file
FILESYSTEM_DISK=local
QUEUE_CONNECTION=sync

MAIL_MAILER=smtp
MAIL_HOST=HOST_SMTP_SERVER
MAIL_PORT=587
MAIL_SCHEME=smtp
MAIL_USERNAME=AKUN_SMTP_SERVER
MAIL_PASSWORD=PASSWORD_SMTP_SERVER
MAIL_FROM_ADDRESS=ALAMAT_EMAIL_PENGIRIM

RMC_UPLOAD_MAX_KB=10240
RMC_MAX_IMPORT_ROWS=5000
```

Gunakan `SESSION_SECURE_COOKIE=true` untuk HTTPS; pada pengujian lokal melalui HTTP gunakan `false`. Isi konfigurasi SMTP sesuai penyedia email agar OTP dapat diterima. Jangan memakai kredensial contoh dari repository untuk production atau menaruh kredensial asli dalam README. Jika kredensial SMTP nyata sudah pernah dibagikan dalam repository, ganti/rotasi melalui penyedia SMTP sebelum digunakan di server.

`QUEUE_CONNECTION=sync` boleh tetap digunakan: **SO, BOM, Calculation Material, dan A3 secara eksplisit memakai koneksi database queue `imports`**, sehingga tetap membutuhkan worker pada langkah 5. Mengubah `.env` tidak otomatis menghidupkan worker. Import Calculation Material dan A3 juga memakai queue per jenis; lihat [panduan import per jenis](docs/domain-import-queue.md).

### 3. Dependency dan aset production

```sh
composer install --no-dev --prefer-dist --optimize-autoloader
composer check-platform-reqs --no-dev
npm ci
npm run build
```

Vite berada di dev dependencies npm, sehingga jangan memakai `npm ci --omit=dev` sebelum build. Pastikan `public/build/manifest.json` terbentuk. Node.js/npm boleh dijalankan pada mesin build; jika server tidak memasangnya, kirim `public/build` dari rilis yang sama.

ZIP yang dibuat melalui `php scripts/package.php` sudah menjalankan build dan menyertakan aset. Jika ZIP menyertakan `vendor`, tetap periksa kompatibilitas PHP dan ekstensi pada server; gunakan `composer install` dari lockfile untuk memulihkan dependency bila perlu. Jangan membawa file `public/hot` dari development ke production.

### 4. Database, akun awal, dan cache instalasi baru

Sebelum seed pertama, periksa konfigurasi Admin awal pada `database/seeders/AdminSeeder.php` sesuai kebijakan IT. Jangan menyalin password ke dokumentasi atau log deployment. Seeder membuat role, permission, dan akun Admin sesuai bagian **Akun awal dan seeder** di bawah.

Jalankan pada database baru yang sudah dipastikan benar:

```sh
php artisan config:clear
php artisan key:generate --force
php artisan migrate --seed --force
php artisan config:cache
php artisan view:cache
php artisan migrate:status
```

`key:generate` hanya untuk instalasi baru yang belum memiliki `APP_KEY`. Pada update aplikasi, gunakan key lama; jangan membuat ulang key. Simpan `.env` beserta key secara aman. Setelah perubahan `.env`, bangun ulang config cache dan restart worker agar web maupun worker membaca konfigurasi terbaru.

Migration membuat tabel `jobs` dan `failed_jobs` yang dipakai bersama oleh SO, BOM, Calculation Material, dan A3. Jika tabel queue pernah dibuat manual atau database berasal dari instalasi lama, periksa skema dan riwayat migration bersama IT sebelum menjalankan migration; jangan mengatasinya dengan `migrate:fresh` pada database berisi data.

### 5. Worker wajib untuk seluruh import

Di **terminal terpisah**, dari folder aplikasi, jalankan:

```sh
php artisan queue:work imports --queue=imports --timeout=1800 --tries=1 --memory=256
```

Biarkan terminal aktif selama pengujian. Jangan menjalankan worker kedua jika worker yang sama sudah aktif. Web server tetap berjalan terpisah; worker bukan pengganti Apache/Nginx/IIS.

Untuk deploy permanen, IT perlu memasang perintah tersebut melalui Supervisor/systemd di Linux atau service/Task Scheduler di Windows, dengan folder kerja aplikasi yang benar. Atur agar otomatis berjalan setelah restart server, dijalankan kembali ketika proses berhenti, dan tidak dihentikan saat job sedang diproses. Pada Linux aktifkan `pcntl` pada PHP CLI agar batas timeout job dapat ditegakkan. Pastikan MySQL tersedia juga setelah server restart. Pemasangan otomatis ini perlu dilakukan pada server tujuan; tidak otomatis aktif hanya karena kode di-push ke GitHub.

Koneksi queue `imports` memiliki `retry_after=1860`, di atas timeout job 1800 detik. Jangan menurunkannya di bawah timeout. Job memakai satu percobaan, lalu kegagalan ditampilkan pada batch untuk ditinjau/reprocess. `php artisan queue:work` tanpa koneksi dan nama antrean di atas tidak mengambil job import ini.

`queue:restart` mengirim sinyal agar worker lama keluar setelah menyelesaikan job, **bukan menyalakan worker**. Process manager harus menghidupkannya lagi, atau jalankan ulang perintah worker secara manual. Tidak perlu mengetik perintah ini setiap upload jika worker sudah berjalan.

Detail alur: [queue BOM](docs/bom-import-queue.md) dan [queue SO](docs/so-import-queue.md).

Untuk mengecek antrean tanpa mengubah batch atau mengambil job:

```sh
php artisan rmc:import-status
php artisan queue:failed
```

`rmc:import-status` menampilkan jumlah job menunggu/reserved dan apakah sinyal worker terdeteksi dalam 90 detik terakhir. Worker mencatat sinyal saat memeriksa antrean dan di sekitar pemrosesan job. Tidak adanya sinyal baru bukan bukti worker mati: worker bisa sedang menangani job panjang, memakai cache berbeda, atau belum direstart setelah deploy. Akun web/CLI harus berbagi konfigurasi cache dan storage yang sesuai. Status reserved juga bukan jaminan proses masih hidup.

Halaman status import membedakan menunggu antrean, membaca sheet, menyiapkan preview, dan menyimpan data. Jumlah baris sheet yang diperiksa ditampilkan terpisah dari jumlah baris data valid/bermasalah; baris kosong atau kolom yang diabaikan tidak menambah jumlah baris data. Jika antrean menunggu lebih dari satu menit tanpa sinyal baru, halaman menampilkan petunjuk memeriksa worker. Ini tidak otomatis memasang service dan tidak mengubah pilihan menjalankan worker secara manual.
### 6. Scheduler notifikasi

Proyek menjadwalkan `rmc:check-stock-notifications` setiap menit melalui `routes/console.php`. Worker queue tidak menjalankan scheduler ini. Periksa daftar jadwal:

```sh
php artisan schedule:list
```

Di Linux, IT memasang satu cron setiap menit; sesuaikan lokasi proyek dan PHP:

```cron
* * * * * cd /var/www/rmc-controller && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Di Windows, buat task terpisah di Task Scheduler yang menjalankan `php.exe` dengan argumen `artisan schedule:run`, folder kerja aplikasi, dan pengulangan setiap menit. Gunakan akun yang memiliki akses storage/database, cegah instance task yang bertumpuk, dan pastikan task berjalan setelah server restart. Untuk pengujian lokal, `php artisan schedule:work` dapat dijalankan di terminal terpisah yang tetap aktif.

### 7. Verifikasi sebelum dipakai pengguna

1. Buka URL server dan pastikan login serta aset CSS/JavaScript berhasil dimuat. Gunakan akun Admin yang sudah dikonfigurasi.
2. Uji pengiriman OTP memakai email pengujian yang dapat menerima SMTP.
3. Import BOM kecil, tunggu status preview, tinjau, lalu konfirmasi. Pastikan status berakhir committed dan data master sesuai.
4. Import SO kecil dengan ERP FG yang ada pada BOM aktif. Pastikan preview, konfirmasi, dan qty yang tersimpan benar.
5. Lihat riwayat, file sumber, BOM Conversion, Calculation Material, dan A3 sesuai hak akses akun. Pastikan akun Viewer tidak dapat melakukan import.
6. Periksa `storage/logs/laravel.log`, log worker, dan `php artisan queue:failed`. Pastikan scheduler notifikasi terdaftar dan berjalan.
7. Pada server yang dipasang otomatis, uji worker dan MySQL kembali hidup setelah restart server.

Jika batch berhenti di **menunggu preview/penyimpanan**, cek worker dan antrean `imports` terlebih dahulu; jangan mengunggah file berulang. Jika status gagal, periksa log dan gunakan reprocess setelah penyebabnya diperbaiki. Sesuaikan `upload_max_filesize`, `post_max_size`, batas body web server, serta memory_limit PHP web/CLI dengan batas aplikasi. Batas worker `--memory=256` bukan pengganti konfigurasi `memory_limit` PHP.

### Update deployment tanpa menghapus data

1. Pastikan tidak ada job aktif yang masih menulis data. Masuk maintenance dengan `php artisan down`, lalu hentikan worker melalui service/terminal secara graceful dan tunggu job selesai. Hindari menghentikan paksa job atau menjalankan migration bersamaan dengan import.
2. Cadangkan database, `.env`/`APP_KEY`, dan `storage/app/private` termasuk file sumber import. Helper database tersedia:

   ```sh
   php scripts/backup-database.php
   ```

   Pastikan backup berhasil dan simpan salinan di lokasi aman sebelum lanjut. Helper menyimpan SQL terkompresi di `storage/app/private/backups`.
3. Deploy rilis kode, pertahankan `.env` dan storage. Jalankan dari folder aplikasi:

   ```sh
   composer install --no-dev --prefer-dist --optimize-autoloader
   composer check-platform-reqs --no-dev
   npm ci
   npm run build
   php artisan config:clear
   php artisan migrate --force
   ```

   Jika aset sudah dibangun pada mesin build, deploy `public/build` yang cocok dan lewati langkah npm di server. Jangan menjalankan `key:generate` atau menimpa `.env` pada update.
4. Ikuti kebutuhan upgrade khusus versi database. Perintah `rmc:upgrade-bom-details`, `rmc:upgrade-a3-integers`, dan `rmc:upgrade-so-integers` hanya digunakan bila skema lama membutuhkannya; lihat bagian upgrade terkait di README ini. Jika rilis mengubah permission sistem, jalankan `php artisan db:seed --class=RolePermissionSeeder --force` setelah meninjau perubahannya. Jangan menganggap perubahan file migration lama otomatis mengubah database yang sudah dimigrasikan.
5. Setelah migration/upgrade berhasil:

   ```sh
   php artisan config:cache
   php artisan view:cache
   php artisan queue:restart
   php artisan up
   ```

   Hidupkan kembali worker dari service/terminal dan pastikan scheduler tetap aktif. `queue:restart` saja tidak menjalankan worker yang sudah berhenti. Jika ada langkah gagal, tetap dalam maintenance sampai penyebabnya diperbaiki; jangan langsung menjalankan `up`.
6. Ulangi verifikasi login, aset, dan import kecil sebelum pengguna memakai aplikasi kembali. Jika deployment harus dibatalkan, tinjau perubahan skema bersama IT dan pulihkan rilis/backup yang sesuai; jangan melakukan reset database sebagai langkah rollback rutin.

### Development lokal dan reset database uji

Untuk setup lokal, gunakan `composer install`, `npm ci`, `.env` lokal, key baru hanya pada instalasi baru, dan `php artisan migrate --seed`. Jalankan MySQL melalui Laragon lalu `npm run dev`. Script ini menjalankan Laravel di `http://127.0.0.1:8000` dan Vite sekaligus, **belum termasuk worker import atau scheduler**. Jalankan worker pada langkah 5 di terminal lain; jika menguji notifikasi terjadwal, jalankan `schedule:work` di terminal tambahan.

Jika sengaja memulai ulang seluruh data uji:

```sh
php artisan migrate:fresh --seed
```

Perintah tersebut **menghapus seluruh tabel/data pada database yang dikonfigurasi**, lalu membuat ulang tabel dan menjalankan seeder. Verifikasi `.env` terlebih dahulu, hentikan worker dan scheduler selama reset, lalu hidupkan kembali sesudah selesai. Jangan gunakan perintah ini pada server berisi data operasional atau setiap kali deploy. Penambahan queue SO tidak membutuhkan reset jika tabel queue BOM sudah ada.

Rujukan pengoperasian: [deployment Laravel 12](https://laravel.com/docs/12.x/deployment), [queue workers](https://laravel.com/docs/12.x/queues#running-the-queue-worker), dan [scheduler](https://laravel.com/docs/12.x/scheduling#running-the-scheduler).

## Akun awal dan seeder

Seeder membuat role **Admin**, **Warehouse**, **Viewer**, permission modul, dan satu akun Admin awal. Nama, email, dan password awal diatur langsung pada konstanta `INITIAL_ADMIN` di `database/seeders/AdminSeeder.php`, bukan di `.env`.

Sesuaikan kredensial di seeder sebelum instalasi. Password minimal 12 karakter dengan huruf besar, huruf kecil, dan angka. Jalankan dari direktori yang berisi artisan:

```powershell
php artisan migrate --seed --force
```

Jika migration sudah dijalankan, cukup `php artisan db:seed --force`. Login menggunakan email dan password pada AdminSeeder. Password tersimpan sebagai hash dan tidak ditampilkan oleh seeder.

Seed ulang tidak menambah Admin lain, mengganti password, mengaktifkan akun nonaktif, atau menghapus pengguna lain. Email akun non-admin yang sudah ada tidak dipromosikan otomatis. Akun instalasi lama tetap menggunakan kredensial database; perubahan seeder bukan reset password. Kelola akun melalui menu **Pengguna**. Perintah `rmc:admin` tetap tersedia untuk pemulihan opsional. Helper `php scripts/configure-local.php` hanya untuk development lokal dan tidak membuat kredensial admin di environment.

Pemeriksaan terisolasi: `php scripts/check-admin-seeder.php` (SQLite di memori, termasuk seed pertama, seed ulang, validasi, login, dan pemeliharaan akun yang sudah ada).

Halaman detail pengguna menyediakan **Kirim OTP reset password** untuk Admin. Tidak ada perubahan password langsung melalui detail atau edit pengguna; password awal hanya ditetapkan saat membuat akun baru. Pengguna menetapkan password penggantinya setelah verifikasi OTP. Pemulihan password tersedia melalui **Lupa password?** pada halaman login. Pengguna yang sudah login memakai tombol **Ganti password**, tanpa perlu mengisi password saat ini; verifikasi dilakukan dengan OTP email. Kedua alur berjalan dalam tiga tahap: kirim OTP, verifikasi OTP, lalu isi password baru. Kolom password baru hanya muncul setelah kode valid. Bukti verifikasi terikat sesi, berlaku lima menit, dan sekali pakai. Kedua alur mengirim OTP enam digit ke email akun yang tersimpan, bukan email pada seeder. OTP berlaku 10 menit, sekali pakai, maksimal lima percobaan, dan pengiriman ulang menunggu 60 detik. Reset password membatalkan OTP dan sesi database akun tersebut; pengguna diminta login kembali.

Untuk email nyata, isi `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_SCHEME`, `MAIL_USERNAME`, `MAIL_PASSWORD`, dan `MAIL_FROM_ADDRESS` di environment server sesuai penyedia SMTP. Contoh tersedia di `.env.example`; jangan menggunakan `MAIL_MAILER=log` untuk OTP operasional. Setelah mengubah konfigurasi mail, jalankan `php artisan config:clear` atau bangun ulang config cache mengikuti proses deployment. Akun harus memiliki alamat email aktif yang bisa menerima pesan. Pengujian: `php scripts/check-admin-password-reset.php` memakai SQLite dan transport email array, tanpa mengirim email nyata.

Profil akses bawaan:

- **Admin**: akses seluruh modul, termasuk pengelolaan pengguna dan role.
- **Warehouse**: hanya A3 Report; dapat mengisi stok, mengatur hari libur, serta mengimpor barang keluar, Schedule Receipt, dan Actual Receipt. Login langsung membuka A3.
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

Jalankan `php artisan migrate` pada instalasi yang sudah ada. Unit tidak memerlukan seeder: kode baru dari input/import BOM otomatis tersimpan ke master Unit saat commit berhasil. Preview tidak menambah master Unit. Nama awal unit sama dengan kodenya dan dapat diedit melalui master Unit. Unit nonaktif tetap ditolak. BOM lama tidak diberi unit secara otomatis.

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

Bulan SO dapat berupa `Nov-28`, `November 2028`, `Okt-28`, `2028-11`, atau tanggal Excel yang ditampilkan sebagai bulan. Dua digit tahun diartikan 2000–2099. Angka wajib valid dan tidak negatif; sel kosong bukan nol. SNP wajib berupa bilangan bulat lebih dari nol. USE wajib diisi sebagai bilangan bulat tidak negatif; isi 0 secara eksplisit jika tidak ada penggunaan. USE pecahan ditolak, bukan dibulatkan. Harga dan RASIO NG tetap mendukung desimal sesuai validator; contoh RASIO NG `2,344` disimpan sebagai `2.344000`. Format angka pada form dan Excel mengikuti template masing-masing. Kode dicocokkan persis setelah trim, termasuk leading zero. Nama kategori otomatis menjadi huruf besar saat input manual maupun import.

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

Input .xlsx/.xls dibatasi MIME, ekstensi, workbook type, ukuran upload (default 10 MB), baris (default 5000), kolom (200), serta ukuran XML terkompresi (100 MB setelah ekstraksi). Pilihan rentang per impor maksimal 120 bulan; jumlah kolom file tetap mengikuti batas 200. Import Excel memakai queue `imports` dengan pembacaan chunk 500 baris. Preview dan commit berjalan melalui worker; batas file tetap berlaku.

Transaksi dan lock rencana menyerialisasi commit. Preview memakai optimistic revision, dan lock MySQL `rmc_master_write` menjaga konsistensi penulisan SO, master, serta draft. Export memakai tipe sel eksplisit untuk menghindari formula injection. Export sumber mempertahankan semua header/nilai, termasuk formula sebagai teks aman. Download file asli mengembalikan workbook unggahan asli.

Untuk produksi: APP_DEBUG=false, APP_ENV=production, APP_URL/HTTPS benar, SESSION_SECURE_COOKIE=true, kredensial DB terbatas, folder storage/bootstrap/cache writable, dan backup database serta storage/app/private bersama-sama. Password dari .env hanya untuk bootstrap; kosongkan setelah akun dibuat. Jalankan `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache` setelah konfigurasi final.

## Aset dengan Vite

Ketiga layout (aplikasi, login, dan error 403) memuat `resources/views/layouts/assets.blade.php` melalui `@vite`. Source aplikasi berada di `resources/css/app.css` dan `resources/js/app.js`; Bootstrap dan Bootstrap Icons diproses dari dependency npm. `npm run dev` menyediakan HMR saat development, sedangkan `npm run build` membuat aset produksi beserta manifest di `public/build`. Helper packaging menjalankan build produksi sebelum membuat ZIP.

## Format kode

Kode memakai indentasi empat spasi. PHP dirapikan dengan Prettier PHP untuk pemenggalan baris, kemudian Laravel Pint untuk gaya Laravel. Blade memakai [Chisel](https://github.com/fortephp/chisel), sedangkan JavaScript, CSS, dan konfigurasi JSON memakai Prettier. Formatter hanya mencakup kode proyek; vendor, node_modules, storage, build, dan `.env` tidak ikut diformat.

Formatter berikut bersifat opsional; dependency npm yang sama digunakan Vite:

```powershell
npm.cmd run format
npm.cmd run format:check
```

Per bagian tersedia `format:php`, `format:views`, dan `format:assets`. `format:check` memeriksa gaya PHP melalui Pint serta format Blade/aset melalui Prettier tanpa mengubah kode. Setelah merapikan kode, jalankan `php scripts/check-bom-master.php` dan `npm run build` untuk memeriksa regresi serta memastikan aset produksi dapat dibuat.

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
- **CSS/JavaScript tidak tampil:** jalankan `npm install`, lalu `npm run dev`. Untuk server produksi, jalankan `npm run build` dan pastikan `public/build/manifest.json` tersedia.
- **npm.ps1 diblokir di PowerShell:** gunakan `npm.cmd` sebagai pengganti `npm`.
- **Package JSON invalid/BOM pada tooling opsional:** simpan file UTF-8 tanpa BOM.
- **Upload gagal/413:** sesuaikan upload_max_filesize, post_max_size, memory_limit PHP, serta RMC_UPLOAD_MAX_KB. Restart server PHP setelah mengubah php.ini.
- **Header bulan hilang:** pastikan rentang terpilih ada di file; BOM master tidak memerlukan header bulan. Header harus berada pada baris pertama worksheet pertama.
- **Data berubah sejak preview:** gunakan Reprocess atau buat preview baru.
- **Gagal lock:** tunggu proses commit pengguna lain selesai lalu ulangi.
- **MySQL max_allowed_packet/memory:** pecah sumber mengikuti horizon dan batas import; backup sebelum revisi operasional.
- **Office interop PowerShell rusak:** ini tidak memengaruhi aplikasi. Excel tidak diperlukan server-side; pembacaan/penulisan XLSX memakai PhpSpreadsheet.

## Distribusi

`php scripts/package.php` menjalankan `npm run build`, lalu membuat `RMC-Control-Laravel12.zip` di workspace induk. Script menyertakan source, dependency PHP, aset produksi, dokumentasi, dan workbook DUMMY SO/BOM; mengecualikan rahasia dan runtime. Diagram relasi, uraian migration/index/FK, daftar model/controller/request/service, daftar seluruh file, dan hasil pemeriksaan tersedia di folder docs.

## Penyimpanan jumlah A3 sebagai bilangan bulat

Kolom SNP, Forecast USE, MIN, MAX, Beginning, quantity transaksi, dan quantity transfer A3 memakai BIGINT. Pembulatan nilai pecahan menggunakan pembulatan biasa. Level Stock, persentase overuse, dan perhitungan Calculation Material tetap memakai presisi desimal. Cast desimal model A3 dipertahankan sebagai format string untuk kompatibilitas operasi BCMath; tipe kolom fisik database adalah BIGINT.

Instalasi baru mengikuti migration yang sudah ada. Untuk database lama, perubahan file migration yang sudah dijalankan tidak otomatis mengubah struktur. Cadangkan database dan jalankan upgrade satu kali saat maintenance:

```powershell
php scripts/backup-database.php
php artisan down
php artisan rmc:upgrade-a3-integers
php artisan up
```

Pastikan backup berhasil sebelum melanjutkan. Perintah upgrade memakai MySQL, membulatkan nilai lama sebelum mengubah tipe, mempertahankan NULL, dan dapat dijalankan ulang. Periksa hasil upgrade sebelum membuka maintenance bila perintah gagal. Snapshot riwayat penutupan dan nilai variance tetap mempertahankan tipe/presisi historisnya.
## Forecast SO bulanan bilangan bulat

Quantity SO bulanan disimpan sebagai BIGINT. Input manual menerima bilangan bulat tidak negatif; kosong menjadi 0. Impor Excel membulatkan biasa sebelum preview/commit. Tampilan, filter, dan export Data SO memakai angka bulat; file sumber impor tetap diarsipkan apa adanya. USE BOM juga menggunakan bilangan bulat. Harga, persentase, dan Level Stock tetap menggunakan presisi desimal.

Instalasi baru memakai migration yang sudah ada. Database terpasang perlu backup dan upgrade saat maintenance: `php scripts/backup-database.php`, `php artisan down`, `php artisan rmc:upgrade-so-integers`, lalu `php artisan up` setelah upgrade berhasil. Perintah membulatkan data lama, mengubah kolom quantity menjadi BIGINT, serta memperbarui revision dan plan Calculation Material bila quantity berubah. Jangan menjalankan migrate:fresh untuk upgrade yang harus mempertahankan data.

## Import BOM besar

Import BOM memakai pembacaan per 500 baris dan database queue khusus. Sebelum menggunakan alur ini di server, jalankan migration dan worker sesuai [panduan deployment import BOM](docs/bom-import-queue.md). Tanpa worker, upload tetap berstatus menunggu. Pengujian terisolasi: `php scripts/check-bom-import-queue.php`.

## Antrean import SO

SO kini memakai chunk 500 baris dan queue bersama BOM. Lihat [panduan import SO melalui queue](docs/so-import-queue.md). Import Calculation Material dan A3 juga memakai queue per jenis; lihat [panduan import per jenis](docs/domain-import-queue.md).

Commit import Calculation Material dan A3 menggunakan insert/upsert per maksimal 500 perubahan, audit per batch, serta perhitungan saldo per kelompok material. Detail dan uji commit besar: [panduan import per jenis](docs/domain-import-queue.md). Setelah deploy, restart worker agar memakai kode terbaru.
