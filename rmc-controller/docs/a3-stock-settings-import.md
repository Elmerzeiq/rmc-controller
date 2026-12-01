# Import Beginning dan MIN A3

A3 Report menyediakan dua menu terpisah: **Import Beginning** dan **Import MIN**. Pilih bulan laporan serta SOURCE, siapkan import, download template, isi nilainya, upload, periksa preview, lalu konfirmasi. Beginning juga memerlukan satu gudang. Warehouse hanya dapat mengimpor Beginning ke gudang penugasannya. MIN tetap berlaku per material/bulan untuk seluruh gudang, sesuai pengaturan A3 yang sudah ada.

Template memiliki SOURCE, PART NO ERP, UNIT, dan BEGINNING YYYY-MM atau MIN YYYY-MM. Header bulan harus sesuai pilihan laporan. Kolom ERP dan kuantitas memakai format teks agar nol di depan kode dan presisi desimal tetap tersimpan. UNIT kosong hanya untuk material tanpa UNIT. Sel kosong dilewati; 0 sah. Angka menerima titik/koma desimal, maksimal 14 digit dan 6 desimal, tanpa pemisah ribuan.

Beginning awal hanya dapat diisi atau dikoreksi pada bulan sumber yang belum mengikuti saldo gudang bulan sebelumnya. Template mengecualikan Beginning otomatis. Perubahan Beginning mempertahankan MIN, MAX, Address, dan transaksi serta meneruskan saldo ke bulan berikutnya. Preview menolak saldo yang membuat stok gudang negatif pada hari mana pun, termasuk bulan berikutnya dan transaksi transfer.

Import MIN mempertahankan Beginning, MAX, Address, serta transaksi. MIN tidak boleh melebihi MAX tersimpan. Indikator stok dan notifikasi MIN mengikuti nilai baru. MIN disalin saat laporan bulan baru dibuat; perubahan pada satu bulan tidak menulis ulang MIN pada laporan bulan lain yang sudah ada.

Material terkait penutupan tidak dapat diubah. Duplikat material, identitas tidak cocok, header berbeda bulan, dan angka invalid menolak seluruh import. Preview berlaku 30 menit dan harus diulang jika data berubah. Konfirmasi menyimpan seluruh perubahan, rollover, audit, serta status batch dalam satu transaksi. Konfirmasi ulang tidak menggandakan perubahan; import ulang nilai yang sama tidak menambah revision laporan.

File asli dan riwayat hanya dapat diakses pengunggah berizin kelola A3; akses Beginning juga memeriksa penugasan gudang saat ini. Form pengaturan material kini hanya mengatur Address dan MAX; input manual Beginning dan MIN ditolak oleh endpoint form. Tidak memerlukan tabel atau migration baru.

Pemeriksaan: php scripts/check-bom-master.php --a3-stock-import. Pengujian memakai SQLite di memori dan file sementara.
