# W-PIS

Repository ini berisi aplikasi **W-PIS** (Web Purchasing Inventory System), yaitu aplikasi Laravel 12 untuk purchasing dan inventory dengan impor Excel ter-versioning, perencanaan bulanan, Calculation Material, serta A3 Report. Source code aplikasi berada di direktori [rmc-controller](rmc-controller), yang memuat file `artisan`.

## Teknologi

- Laravel 12 dan PHP 8.3+
- MySQL 8+
- Blade, Bootstrap 5.3, Bootstrap Icons, dan Vite
- PhpSpreadsheet untuk proses XLS/XLSX

## Langkah instalasi awal

Source aplikasi berada di subfolder `rmc-controller/`. Jalankan seluruh perintah dari folder yang berisi **`artisan`**, bukan dari folder README utama ini.

### 1. Persiapkan lingkungan

Pasang PHP 8.3+ dengan ekstensi yang dibutuhkan, MySQL 8+, Composer 2, serta Node.js/npm. Jalankan MySQL terlebih dahulu. Daftar ekstensi dan persiapan server lengkap ada di [panduan instalasi aplikasi](rmc-controller/README.md#instalasi-dan-deployment).

Contoh masuk ke folder aplikasi di Windows/Laragon:

```powershell
cd C:\laragon\www\rmc-controller\rmc-controller
```

Sesuaikan lokasi jika repository disimpan di tempat lain.

### 2. Siapkan environment dan dependency

Untuk instalasi baru yang belum memiliki `.env`:

```powershell
Copy-Item .env.example .env
composer install
npm ci
```

Di Linux gunakan `cp .env.example .env`. Jangan menimpa `.env` pada instalasi yang sudah berjalan. Isi koneksi database sesuai server; contoh lokal berikut bukan kredensial production:

```dotenv
APP_ENV=local
APP_DEBUG=false
APP_URL=http://127.0.0.1:8000
APP_TIMEZONE=Asia/Jakarta
SESSION_SECURE_COOKIE=false

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=rmc-controller
DB_USERNAME=root
DB_PASSWORD=
```

Periksa juga konfigurasi SMTP dan gunakan akun email sendiri agar OTP berfungsi; jangan memakai kredensial contoh dari repository untuk server production.

### 3. Buat database, key, dan akun awal

Pastikan database `rmc-controller` tersedia. Jika belum ada, buat melalui MySQL/phpMyAdmin, atau gunakan helper berikut setelah koneksi `.env` diperiksa:

```powershell
php scripts/create-database.php
```

Periksa kredensial Admin awal pada `database/seeders/AdminSeeder.php`, kemudian jalankan:

```powershell
php artisan config:clear
php artisan key:generate
php artisan migrate --seed
```

`key:generate` hanya untuk instalasi baru tanpa `APP_KEY`. `migrate` membuat tabel pada database yang sudah tersedia; perintah tersebut bukan pengganti pembuatan database. `--seed` membuat role, permission, dan akun Admin awal.

### 4. Jalankan aplikasi lokal

```powershell
npm run dev
```

Buka `http://127.0.0.1:8000`. Perintah tersebut menjalankan Laravel development server dan Vite sekaligus. Biarkan terminal tetap terbuka.

### 5. Jalankan worker import

Buka **terminal kedua**, masuk ke folder aplikasi yang sama, lalu jalankan:

```powershell
php artisan queue:work imports --queue=imports --timeout=1800 --tries=1 --memory=256
```

Biarkan terminal worker tetap terbuka. SO, BOM, Calculation Material, dan A3 memakai antrean `imports` yang sama; tanpa worker, upload akan berhenti di status menunggu. Jangan menjalankan worker tambahan jika worker yang sama sudah aktif. Preview tetap perlu ditinjau dan dikonfirmasi sebelum commit.

Setelah perubahan kode, jalankan `php artisan queue:restart`, lalu hidupkan kembali worker jika memakai terminal manual. Perintah restart hanya meminta worker lama berhenti setelah job selesai, bukan menghidupkannya. Import Calculation Material dan A3 juga memakai queue per jenis; lihat [panduan import per jenis](rmc-controller/docs/domain-import-queue.md).

### 6. Scheduler dan pemeriksaan awal

Jika menguji notifikasi stok/Plan Use A3 terjadwal, jalankan pada terminal tambahan:

```powershell
php artisan schedule:work
```

Scheduler berbeda dari worker queue. Uji login Admin, OTP email, import BOM kecil, lalu SO dengan ERP FG yang cocok dengan BOM aktif. Pastikan status import berakhir committed dan hasilnya sesuai. Jika gagal, periksa riwayat batch, `storage/logs/laravel.log`, dan `php artisan queue:failed`.

## Deployment production

Ikuti [urutan deployment lengkap](rmc-controller/README.md#instalasi-dan-deployment), termasuk perbedaan instalasi baru, update, dan reset database uji.

1. Siapkan database/akun server, PHP web dan CLI, domain/HTTPS, serta izin tulis untuk `storage/` dan `bootstrap/cache/`. Arahkan DocumentRoot web server ke **folder aplikasi `public/`**.
2. Pada instalasi baru saja, salin `.env.example` ke `.env` dan isi konfigurasi server. Gunakan `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL` server, serta `SESSION_SECURE_COOKIE=true` untuk HTTPS. Pertahankan `.env` dan `APP_KEY` saat update.
3. Pasang dependency dan build aset:

   ```sh
   composer install --no-dev --prefer-dist --optimize-autoloader
   composer check-platform-reqs --no-dev
   npm ci
   npm run build
   ```

   Pastikan `public/build/manifest.json` tersedia. Jika build dilakukan di mesin lain, kirim `public/build` dari rilis yang sama. Jangan menjalankan `npm run dev` atau `artisan serve` sebagai web server production.
4. Untuk database baru, buat key sekali dan jalankan `php artisan migrate --seed --force`. Untuk update server berisi data, lakukan maintenance, hentikan worker secara graceful, backup database/`.env`/storage, lalu gunakan `php artisan migrate --force`; jangan membuat ulang key. Lihat kebutuhan upgrade skema lama pada panduan lengkap.
5. Setelah konfigurasi dan migration benar, jalankan `php artisan config:cache` dan `php artisan view:cache`. Jika mengubah `.env`, jalankan `config:clear` sebelum operasi database lalu bangun ulang cache.
6. Pasang worker pada langkah 5 sebagai proses permanen melalui Supervisor/systemd di Linux atau service/Task Scheduler di Windows. Atur restart otomatis. Untuk scheduler, jalankan `php artisan schedule:run` setiap menit melalui cron/Task Scheduler. Web, worker, dan scheduler wajib memakai database dan storage yang sama.
7. Setelah deploy kode baru, restart worker dan pastikan process manager menghidupkannya lagi. Periksa login, aset, OTP, dan import kecil sebelum aplikasi dipakai pengguna. Jika memakai maintenance, buka kembali dengan `php artisan up` hanya setelah seluruh langkah berhasil.

Untuk melihat status worker/antrean SO dan BOM tanpa mengambil job, gunakan `php artisan rmc:import-status` dari folder aplikasi. Halaman import menampilkan tahap membaca, menyiapkan preview, dan menyimpan secara terpisah. Sinyal worker yang tidak baru dapat berarti worker sibuk, belum direstart, atau konfigurasi cache berbeda; periksa juga `php artisan queue:failed`.

## Reset khusus database uji

Hanya jika seluruh data uji memang boleh dihapus:

```powershell
php artisan migrate:fresh --seed
```

Perintah ini **menghapus seluruh tabel dan data** pada database yang dikonfigurasi. Periksa `.env`, hentikan worker/scheduler selama reset, lalu jalankan kembali setelah selesai. Jangan digunakan untuk update deployment atau database operasional. SO dan BOM memakai tabel queue yang sama sehingga tidak perlu reset untuk setiap penambahan fitur.

## Akun awal

Akun dan kredensial Admin awal dikelola oleh `database/seeders/AdminSeeder.php`, bukan dari variabel `RMC_ADMIN_*` pada `.env`. Sesuaikan konstanta `INITIAL_ADMIN` pada seeder sebelum instalasi atau deployment. Jalankan `php artisan migrate --seed --force` untuk instalasi awal.

## Dokumentasi

- [README instalasi aplikasi](rmc-controller/README.md)
- [Arsitektur](rmc-controller/docs/architecture.md)
- [Struktur Blade](rmc-controller/docs/struktur-blade.md)
- [Dokumentasi import Calculation Material](rmc-controller/docs/calculation-import.md)
- [Dokumentasi A3 Report](rmc-controller/docs/a3-report.md)
- [Hasil pemeriksaan manual](rmc-controller/docs/manual-checks.md)

Package/source distribution dapat dibuat dari direktori aplikasi dengan `php scripts/package.php`. Proses package menjalankan build Vite dan tidak menyertakan `.env`, `APP_KEY`, database, hasil upload pengguna, session, atau log.

Commit import Calculation Material dan A3 menggunakan insert/upsert per maksimal 500 perubahan, audit per batch, serta perhitungan saldo per kelompok material. Detail dan uji commit besar: [panduan import per jenis](rmc-controller/docs/domain-import-queue.md). Setelah deploy, restart worker agar memakai kode terbaru.
