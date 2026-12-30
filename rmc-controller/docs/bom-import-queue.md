> Dokumen historis alur queue. Implementasi aktif memakai [AJAX import](ajax-import.md); perintah worker di bawah tidak diperlukan untuk import baru.

# Import BOM dengan chunk dan queue

Upload dan Reprocess BOM menyimpan file lalu mengantrekan preview. Worker membaca worksheet pertama per 500 baris, memvalidasi dan menyimpan arsip preview per chunk. Penggabungan duplikat, kapitalisasi kode, dan pengisian ukuran material diperiksa lintas seluruh chunk. Semua sumber tetap diarsipkan. Preview tidak mengubah master.

Pengguna meninjau preview sebelum konfirmasi. Konfirmasi mengantrekan commit; worker membaca arsip per 500 baris dan menyimpan perubahan dalam satu transaksi dengan master write lock. Jika commit gagal, perubahan master dibatalkan seluruhnya. Perubahan revisi master sejak preview tetap membatalkan commit. SO juga memakai queue `imports` yang sama; lihat [panduan queue SO](so-import-queue.md). Import Calculation Material dan A3 juga memakai queue per jenis; lihat [panduan import per jenis](domain-import-queue.md).

## Deployment server

1. Deploy kode dan jalankan `php artisan migrate --force` untuk menambahkan tabel `jobs` dan `failed_jobs`. Jalankan backup/deployment sesuai prosedur perusahaan. Jika tabel queue sudah pernah dibuat manual, sesuaikan migration dengan skema server sebelum menjalankannya.
2. Jalankan `php artisan config:cache`.
3. Jalankan worker permanen: `php artisan queue:work imports --queue=imports --timeout=1800 --tries=1 --memory=256`. Gunakan Supervisor/systemd atau Windows service agar worker kembali berjalan setelah berhenti atau server restart. Pastikan PHP CLI menggunakan database, storage, ekstensi PHP, dan izin file yang sama dengan aplikasi web. Aktifkan `pcntl` pada PHP CLI Linux agar batas timeout job dapat ditegakkan.
4. Jika worker sudah berjalan saat deploy, jalankan `php artisan queue:restart` dan pastikan process manager menjalankannya lagi.
5. Uji upload, preview, konfirmasi dan riwayat dengan akun import. Jangan menjalankan dua proses commit master secara manual bersamaan.

Import BOM memakai koneksi database queue khusus bernama `imports`, sehingga tetap berjalan di background meskipun `QUEUE_CONNECTION=sync` digunakan untuk fitur lain. Worker default tanpa argumen `imports --queue=imports` tidak mengambil job ini. Koneksi memakai database aplikasi, atau `DB_QUEUE_CONNECTION` bila dikonfigurasi. Web dan worker wajib berbagi database queue dan direktori storage yang sama.

Timeout job 1800 detik dan retry_after 1860 detik. Job gagal tidak otomatis diulang (`tries=1`), agar penyimpanan tidak terulang tanpa tinjauan. IT perlu memeriksa log dan `php artisan queue:failed`, lalu pengguna dapat memilih Reprocess untuk membuat preview baru. Jika worker mati paksa sebelum callback kegagalan, status mungkin tertinggal; setelah retry_after job akan diambil kembali dan ditandai gagal karena batas satu percobaan. Setelah gangguan antrean saat upload/konfirmasi, batch menampilkan kegagalan dan dapat di-reprocess.

PhpSpreadsheet masih membutuhkan memori untuk metadata workbook (termasuk shared strings dan styles); chunk mengurangi sel yang dimuat sekaligus, bukan menjamin konsumsi memori tetap untuk semua format Excel. Batas upload, jumlah baris, kolom, dan ukuran ekstraksi tetap berlaku. Bila 500 tetap terlalu berat, periksa struktur workbook dan memory_limit PHP CLI. Error HTTP 413/upload sebelum file diterima tetap perlu ditangani di konfigurasi web/PHP.

## Kecepatan penyimpanan

Validasi commit memuat referensi kode dan unit nonaktif sekali dalam satu transaksi. Registrasi referensi dilakukan sekali per nilai unik. Master baru dimasukkan per 500 record, preview diperbarui secara bulk, dan pembandingan terhadap master lama dibaca per batch. Batas validasi, deteksi duplikat global, audit, dan rollback tetap berlaku. Tidak ada migration tambahan untuk optimasi ini. Restart worker setelah deploy agar proses mengambil kode terbaru.

## Progres dan pemeriksaan worker

Halaman proses membedakan antrean, pembacaan sheet, penyiapan preview, dan commit. Jumlah baris sheet terperiksa berbeda dari jumlah baris data karena baris kosong/kolom diabaikan tidak dihitung sebagai data. Periksa `php artisan rmc:import-status` untuk sinyal worker dan jumlah job menunggu/reserved; `php artisan queue:failed` menampilkan kegagalan. Sinyal yang tidak baru tidak otomatis berarti worker mati: worker mungkin sibuk atau memakai cache berbeda. Restart worker setelah deploy agar monitoring baru aktif. Tidak ada service otomatis yang dipasang.

Pengujian progres terisolasi: `php scripts/check-import-progress.php`. Tes USE menolak pecahan/kosong dan mempertahankan zero eksplisit; harga dan hasil kebutuhan material tetap memiliki presisi masing-masing. Regression check utama: `php -d memory_limit=512M scripts/check-bom-master.php`.

Pemeriksaan inti BOM/SO (termasuk kontrak USE dan input wajib) secara terpisah dari Calculation/A3: `php -d memory_limit=512M scripts/check-bom-master.php --bom-so-core`. Perintah tanpa flag tetap menjalankan suite lengkap beserta pemeriksaan performanya.
