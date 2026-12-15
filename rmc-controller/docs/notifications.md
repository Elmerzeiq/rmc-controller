# Notifikasi lonceng

Lonceng pada topbar menampilkan jumlah belum dibaca dan sepuluh notifikasi terbaru, dengan yang belum dibaca diutamakan. Klik notifikasi untuk menandainya dibaca dan membuka Data SO bulan terkait atau A3 dengan filter ERP dan SOURCE. **Lihat semua notifikasi** membuka riwayat berpaginasi. Status dibaca tersimpan terpisah untuk setiap pengguna.

Notifikasi dikirim ke pengguna aktif yang memiliki izin `import.view`, termasuk pelaku perubahan bila memiliki izin tersebut. Pengguna tanpa izin tidak dapat membaca endpoint notifikasi. Pembukaan dan penandaan dibaca selalu dibatasi ke notifikasi milik pengguna yang login.

Tombol ikon tempat sampah di dropdown atau tombol **Hapus** di riwayat menghapus satu notifikasi milik pengguna yang login. Jumlah belum dibaca menyesuaikan setelah penghapusan. Penghapusan tidak mengubah SO, A3, keadaan pemicu MIN, atau salinan notifikasi pengguna lain. Kondisi MIN yang masih sama tidak mengirim ulang peringatan yang sudah dihapus; kondisi rendah berikutnya setelah stok pulih tetap menghasilkan notifikasi baru.

## Pemicu

- SO: satu notifikasi per bulan yang data efektifnya berubah setelah simpan manual, impor, revisi, atau penghapusan. Ringkasan memuat pelaku dan jumlah identitas ditambah, diubah, serta dihapus. Perbandingan memakai identitas, metadata SO, dan qty efektif enam desimal. Impor ulang atau simpan dengan isi yang sama tidak memicu notifikasi. Preview, validasi gagal, dan transaksi yang dibatalkan tidak menghasilkan notifikasi.
- MIN A3: Actual Stock **lebih kecil atau sama dengan MIN**, menggunakan metode saldo A3 yang sudah ada. Pemeriksaan memakai laporan terakhir per material yang bulannya sudah dimulai, dengan transaksi aktual sampai hari ini (atau akhir bulan untuk laporan lampau). Beginning atau MIN yang belum diisi tidak dianggap sebagai stok rendah. Schedule Receipt, Simulated Stock, dan transaksi masa depan tidak menurunkan stok aktual hari ini. Hanya material pada BOM aktif yang diperiksa; ERP, UNIT, dan SOURCE memakai identitas material aplikasi.
- Peringatan MIN dikirim saat pertama kali terdeteksi rendah. Selama saldo masih lebih kecil atau sama dengan MIN, angka On Hand dan MIN diperbarui pada notifikasi yang sama. ID, tanggal pembuatan, status sudah/belum dibaca, dan status dihapus tetap dipertahankan. Saat saldo pulih di atas MIN, peringatan lama ditandai **MIN - Sudah pulih** dan menampilkan saldo pemulihan. Riwayat yang sudah pulih tidak mengikuti perubahan berikutnya. Jika stok turun lagi, sistem mengirim peringatan baru, termasuk pada hari yang sama dan meskipun peringatan sebelumnya sudah dihapus. Keadaan ini dipertahankan antarbulan untuk material yang sama.

Perubahan aktual A3, pengaturan MIN/beginning, dan impor Actual Out langsung memeriksa saldo terbaru sesudah rollover. Browser memperbarui lonceng setiap 30 detik saat halaman terlihat dan memeriksa kembali transaksi yang tanggalnya sudah tiba. Pemeriksaan pertama juga mendeteksi kondisi rendah yang sudah ada. Tidak membutuhkan WebSocket atau queue worker.

## Rincian perubahan SO

Notifikasi SO baru menyimpan ERP No, identitas SO (customer, tujuan, part, model), status ditambah/diubah/dihapus, qty sebelum, qty sesudah, dan selisih **sesudah - sebelum** untuk setiap identitas yang berubah pada bulan tersebut. ERP yang sama dengan identitas berbeda tetap ditampilkan terpisah, termasuk jika kenaikan dan penurunannya saling meniadakan. Qty mempertahankan enam desimal; angka ditampilkan dengan format Indonesia tanpa pembulatan float. SO ditambah memakai qty sebelumnya 0, SO dihapus memakai qty sesudah 0. Perubahan metadata dengan qty tetap menampilkan selisih 0 serta nama kolom yang berubah.

Dropdown menampilkan tiga rincian pertama. Buka **Lihat semua notifikasi** untuk melihat seluruh rincian pada tabel **Rincian perubahan SO**. Rincian disimpan saat perubahan terjadi sehingga tidak mengikuti revisi berikutnya. Notifikasi lama yang hanya menyimpan ringkasan tetap dapat dibaca; rincian historis yang belum tersimpan tidak dibuat ulang dari data terkini. Kolom JSON notifikasi diperbesar ke LONGTEXT melalui migration tambahan agar impor banyak baris dapat menyimpan semua rincian.

## Pemasangan

Jalankan `php artisan migrate`, lalu `npm run dev` untuk menjalankan aplikasi lokal dengan Vite. Untuk pemeriksaan berkala saat tidak ada browser terbuka, jalankan Laravel scheduler (`php artisan schedule:work` saat lokal, atau `schedule:run` setiap menit pada server). Perintah `php artisan rmc:check-stock-notifications` juga tersedia. Data notifikasi dan keadaan peringatan disimpan dalam tabel baru `notifications` dan `a3_stock_alert_states`.

Pemeriksaan terisolasi: `php scripts/check-notifications.php`; memakai SQLite in-memory tanpa mengubah data aplikasi.

Pemeriksaan khusus siklus MIN: php scripts/check-notifications.php --minimum-only. Tidak diperlukan migration atau file kode baru untuk perilaku ini.
