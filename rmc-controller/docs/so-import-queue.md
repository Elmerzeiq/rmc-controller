# Import SO melalui queue

SO dan BOM memakai tabel antrean `jobs` dan `failed_jobs`, koneksi `imports`, dan worker yang sama. Tidak perlu migration baru atau migrate:fresh untuk perubahan SO ini jika tabel queue BOM sudah tersedia.

Upload SO langsung membuat batch berstatus queued dan menyimpan file sumber. Worker membaca sheet pilihan dengan filter per 500 baris, membuat preview pada batch yang sama, lalu pengguna meninjau hasil sebelum mengonfirmasi commit. Konfirmasi juga diantrekan. Riwayat menyimpan semua status. Kegagalan ditampilkan pada batch dan file sumber tetap tersedia untuk reprocess. Duplikat dan penggabungan qty diperiksa lintas chunk; tidak ada penjumlahan qty per chunk yang terpisah.

Validasi lintas seluruh workbook masih menggunakan array gabungan, sehingga penggunaan memori belum konstan. Pembagian chunk membatasi sel PhpSpreadsheet yang dimuat sekaligus. Penyimpanan preview dan commit SO mempertahankan bulk insert per 500 yang sudah ada. Calculation Material dan A3 tetap memakai alur sebelumnya.

Setelah deploy restart worker lama agar memuat kode baru:

```sh
php artisan queue:restart
php artisan queue:work imports --queue=imports --timeout=1800 --tries=1 --memory=256
```

Perintah kedua dijalankan oleh service di server permanen, atau terminal terpisah saat uji lokal. Pastikan worker dan web memakai database dan storage yang sama. Validasi isi file/sheet sekarang berlangsung di worker; validasi form dan izin tetap dilakukan sebelum antrean dibuat.

Tes terisolasi: `php scripts/check-so-import-queue.php` dan `php scripts/check-so-sheets.php`.
