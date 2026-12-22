# W-PIS

Repository ini berisi aplikasi **W-PIS** (Web Purchasing Inventory System), yaitu aplikasi Laravel 12 untuk purchasing dan inventory dengan impor Excel ter-versioning, perencanaan bulanan, Calculation Material, serta A3 Report. Source code aplikasi berada di direktori [rmc-controller](rmc-controller), yang memuat file `artisan`.

## Teknologi

- Laravel 12 dan PHP 8.3+
- MySQL 8+
- Blade, Bootstrap 5.3, Bootstrap Icons, dan Vite
- PhpSpreadsheet untuk proses XLS/XLSX

## Mulai cepat

Jalankan perintah berikut dari direktori source aplikasi:

```powershell
cd C:\laragon\www\rmc-controller\rmc-controller

composer install
npm install
Copy-Item .env.example .env
php artisan key:generate
```

Pastikan MySQL berjalan, lalu sesuaikan koneksi database di `.env`:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=rmc-controller
DB_USERNAME=root
DB_PASSWORD=
APP_TIMEZONE=Asia/Jakarta
```

Database dapat dibuat dengan:

```powershell
php scripts/create-database.php (opsional)
bisa php artisan migrate SAJA
```

Kemudian jalankan migration dan seeder:

```powershell
php artisan migrate --seed
npm run dev
```

`npm run dev` menjalankan Laravel development server dan Vite secara bersamaan. Buka `http://127.0.0.1:8000`. Untuk build aset produksi, jalankan:

```powershell
npm run build
```

Aset frontend dikelola melalui Vite (`npm run dev` atau `npm run build`).

Untuk deployment melalui Laragon/Apache, document root Apache harus diarahkan ke `rmc-controller/public`.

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
