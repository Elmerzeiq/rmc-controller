> Dokumen historis alur queue. Implementasi aktif memakai [AJAX import](ajax-import.md); perintah worker di bawah tidak diperlukan untuk import baru.

# Import SO melalui queue

SO dan BOM memakai tabel antrean `jobs` dan `failed_jobs`, koneksi `imports`, dan worker yang sama. Tidak perlu migration baru atau migrate:fresh untuk perubahan SO ini jika tabel queue BOM sudah tersedia.

Upload SO langsung membuat batch berstatus queued dan menyimpan file sumber. Worker membaca sheet pilihan dengan filter per 500 baris, membuat preview pada batch yang sama, lalu pengguna meninjau hasil sebelum mengonfirmasi commit. Konfirmasi juga diantrekan. Riwayat menyimpan semua status. Kegagalan ditampilkan pada batch dan file sumber tetap tersedia untuk reprocess. Duplikat dan penggabungan qty diperiksa lintas chunk; tidak ada penjumlahan qty per chunk yang terpisah.

Preview membaca chunk secara langsung, menormalisasi baris, lalu menaruh hasil sementara pada spool privat yang beralih ke disk setelah 2 MiB. Seluruh baris mentah/normalisasi tidak lagi dikumpulkan sebagai satu array; arsip preview disimpan per 500 baris. Commit membaca sumber dan data lama melalui lazy batch, serta mengambil raw_values hanya untuk kelompok yang sedang disimpan (maksimal 500). Metadata identitas, vektor qty unik, total bulanan, dan rincian pengelompokan masih dipertahankan untuk menjaga aturan lintas chunk, sehingga pemakaian memori belum sepenuhnya konstan. Server perlu menyediakan folder temporary PHP yang dapat ditulis dan ruang disk yang cukup. Spool dilepas otomatis ketika proses selesai atau objek ditutup. Penyimpanan preview dan commit SO mempertahankan bulk insert per 500 yang sudah ada. Import Calculation Material dan A3 juga memakai queue per jenis; lihat [panduan import per jenis](domain-import-queue.md).

Setelah deploy restart worker lama agar memuat kode baru:

```sh
php artisan queue:restart
php artisan queue:work imports --queue=imports --timeout=1800 --tries=1 --memory=256
```

Perintah kedua dijalankan oleh service di server permanen, atau terminal terpisah saat uji lokal. Pastikan worker dan web memakai database dan storage yang sama. Validasi isi file/sheet sekarang berlangsung di worker; validasi form dan izin tetap dilakukan sebelum antrean dibuat.

Tes terisolasi: `php scripts/check-so-import-queue.php` dan `php scripts/check-so-sheets.php`.

Pemeriksaan permission commit Actual Receipt A3: `php scripts/check-import-commit-permissions.php`. Akun Warehouse memakai izin `a3.manage` untuk seluruh commit import A3; commit SO/BOM/Calculation tetap membutuhkan `import.manage`. Pengujian SO queue juga memblokir pemakaian pembaca yang mengumpulkan seluruh workbook dan memeriksa agar tidak ada query sumber tanpa batas.

## Progres dan pemeriksaan worker

Halaman proses membedakan antrean, pembacaan sheet, penyiapan preview, dan commit. Jumlah baris sheet terperiksa berbeda dari jumlah baris data karena baris kosong/kolom diabaikan tidak dihitung sebagai data. Periksa `php artisan rmc:import-status` untuk sinyal worker dan jumlah job menunggu/reserved; `php artisan queue:failed` menampilkan kegagalan. Sinyal yang tidak baru tidak otomatis berarti worker mati: worker mungkin sibuk atau memakai cache berbeda. Restart worker setelah deploy agar monitoring baru aktif. Tidak ada service otomatis yang dipasang.

Pengujian progres terisolasi: `php scripts/check-import-progress.php`. Tes USE menolak pecahan/kosong dan mempertahankan zero eksplisit; harga dan hasil kebutuhan material tetap memiliki presisi masing-masing. Regression check utama: `php -d memory_limit=512M scripts/check-bom-master.php`.

Pemeriksaan inti BOM/SO (termasuk kontrak USE dan input wajib) secara terpisah dari Calculation/A3: `php -d memory_limit=512M scripts/check-bom-master.php --bom-so-core`. Perintah tanpa flag tetap menjalankan suite lengkap beserta pemeriksaan performanya.
