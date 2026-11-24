# RMC Control

Aplikasi Laravel berada di [rmc-controller](rmc-controller), yaitu direktori yang berisi `artisan`.

Mulai dari [README instalasi](rmc-controller/README.md), [arsitektur](rmc-controller/docs/architecture.md), dan [hasil pemeriksaan manual](rmc-controller/docs/manual-checks.md).

```powershell
cd rmc-controller
php scripts/publish-assets.php
php artisan serve --host=127.0.0.1 --port=8000 --no-reload
```

Admin awal dibuat oleh `php artisan migrate --seed --force` menggunakan `RMC_ADMIN_EMAIL` dan `RMC_ADMIN_PASSWORD` pada `.env` server. Seed ulang mempertahankan akun yang sudah ada. Lihat README instalasi untuk konfigurasi kredensial.

ZIP lengkap: `RMC-Control-Laravel12.zip` (dibuat oleh scripts/package.php; tidak menyertakan rahasia atau data operasional).

