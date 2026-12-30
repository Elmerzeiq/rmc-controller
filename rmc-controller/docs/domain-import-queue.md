> Dokumen historis alur queue. Implementasi aktif memakai [AJAX import](ajax-import.md); perintah worker di bawah tidak diperlukan untuk import baru.

# Import Calculation Material dan A3 melalui queue

Seluruh jenis berikut mengikuti alur upload ? antrean preview ? tinjau preview ? konfirmasi ? antrean commit. Setiap jenis tetap menggunakan validasi dan aturan penyimpanannya sendiri.

| Modul | Jenis | Aturan utama yang dipertahankan |
| --- | --- | --- |
| Calculation Material | Stok awal | SOURCE/UNIT, bulan awal dan stok otomatis dari bulan sebelumnya |
| Calculation Material | Target level | Level desimal, rentang bulan dan revisi planning |
| A3 | Beginning | Gudang, stok awal dan carry saldo |
| A3 | MIN/MAX | Batas per material dan SOURCE/UNIT |
| A3 | Overuse | Persentase desimal, khusus Admin |
| A3 | Schedule Receipt | Tanggal, referensi dan perubahan jadwal |
| A3 | Actual Receipt | Pembuatan transaksi baru, invoice dan duplikat harian |
| A3 | Barang keluar / Transfer | Simulasi stok, gudang asal/tujuan, transfer bersifat append |

## Pemrosesan dan batas memori

Worker membaca Excel per 500 baris. Baris mentah dan hasil normalisasi sementara disimpan di file temporary privat PHP; hanya offset baris dan konteks validasi yang berada di memori. Arsip preview disimpan ke `import_batch_rows` per 500 baris. Pemeriksaan duplikat tetap melintasi seluruh chunk.

Commit membaca arsip menggunakan `lazyById(500)` dan hanya mengambil field yang diperlukan. Simulasi saldo A3 dan konteks material masih membutuhkan kumpulan data normalisasi di memori. Commit Calculation Material dan A3 menggunakan insert/upsert per maksimal 500 perubahan melalui `ImportBulkWriter`, termasuk input/hasil planning, transaksi harian, stok gudang, pengaturan material dan transfer. Audit setiap entitas tetap disimpan, dengan insert audit per maksimal 500 record. Perhitungan saldo dan carry menggunakan snapshot data per kelompok material; pemeriksaan penutupan bulan dibaca sekali selama master lock dipegang. Pembulatan, izin gudang, pemeriksaan penutupan bulan, revisi, notifikasi dan rollback tetap berlaku. Penggunaan memori masih mengikuti jumlah material dan riwayat yang diperlukan oleh perhitungan. Shared strings/styles Excel juga tetap membutuhkan memori. Sediakan folder temporary PHP yang dapat ditulis dan ruang disk yang cukup.

Halaman status membedakan menunggu, membaca file, menyiapkan preview dan menyimpan hasil. Jumlah baris valid/bermasalah baru dinyatakan selesai setelah validasi. Preview yang siap tetap harus dikonfirmasi. Masa berlaku konfirmasi 30 menit dihitung sejak preview selesai dibuat; waktu menunggu antrean tidak menguranginya. Perubahan data/revisi atau penutupan bulan tetap dapat membatalkan commit.

Jika job gagal, halaman menampilkan kegagalan dan tombol **Buat preview ulang**. File sumber tetap tersedia untuk reprocess. Tinjau ulang preview baru sebelum konfirmasi. Riwayat di halaman masing-masing jenis tetap menampilkan batch milik pengguna sesuai aturan akses. Reprocess tidak mengulang commit secara langsung.

## Deployment

Tidak ada migration tambahan untuk perluasan ini. SO, BOM, Calculation Material dan A3 menggunakan tabel `jobs`/`failed_jobs`, koneksi `imports`, serta antrean `imports` yang sama. Jika tabel queue BOM sudah terpasang, tidak perlu `migrate:fresh`. Instalasi baru tetap menjalankan migration sesuai README.

Setelah deploy kode, minta worker lama berhenti setelah job selesai:

```sh
php artisan queue:restart
```

Untuk penggunaan terminal manual, jalankan kembali worker setelah worker lama berhenti:

```sh
php artisan queue:work imports --queue=imports --timeout=1800 --tries=1 --memory=256
```

Biarkan terminal aktif. Worker default tanpa koneksi dan antrean tersebut tidak mengambil import ini. `QUEUE_CONNECTION=sync` boleh tetap digunakan oleh fitur lain. Web dan worker harus memakai database, storage, konfigurasi dan versi kode yang sama. Perintah di README untuk scheduler tetap terpisah.

Pemeriksaan kondisi antrean:

```sh
php artisan rmc:import-status
php artisan queue:failed
```

Job memakai timeout 1800 detik, retry_after 1860 detik dan satu percobaan. Di Linux, PHP CLI memerlukan `pcntl` untuk menegakkan timeout. Tidak ada service otomatis yang dipasang oleh perubahan kode ini.

## Pengujian terisolasi

```sh
php scripts/check-domain-import-queue.php
php -d memory_limit=512M scripts/check-domain-import-bulk.php
php -d memory_limit=512M scripts/check-domain-import-bulk.php --rows=5000
php scripts/check-bom-master.php --opening-stock
php scripts/check-bom-master.php --a3-stock-import
php scripts/check-bom-master.php --a3-receipts
```

Pengujian queue mencakup preview/commit setiap jenis, transfer, duplikat lintas chunk, pengabaian job duplikat, workbook rusak, reprocess dan rollback saat audit gagal. Script menggunakan SQLite di memori dan folder temporary terisolasi.
Uji bulk mengukur jumlah query dan statement tulis untuk setiap jenis commit pada 1.001 material (opsi `--rows=5000` untuk 5.000), memeriksa carry saldo dua bulan dan ID audit, serta menyuntikkan kegagalan setelah beberapa batch tersimpan untuk membuktikan rollback. Waktu pada SQLite lokal merupakan hasil uji, bukan jaminan waktu pada server perusahaan.
