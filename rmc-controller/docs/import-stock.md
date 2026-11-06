# Transaksi Stok IMPORT

Menu **Perencanaan → Transaksi Stok IMPORT** mencatat persediaan aktual SOURCE IMPORT. Identitas stok adalah PART NO ERP + UNIT; perbedaan FG atau supplier tidak menggandakan stok.

## Penggunaan

1. Klik **Tambah transaksi**, pilih **Saldo awal / koreksi saldo awal**, lalu isi tanggal, material, jumlah, dan referensi/keterangan bila ada. Saldo awal nol harus diisi secara eksplisit.
2. Pilih **Barang masuk** untuk penerimaan atau **Barang keluar** untuk pemakaian. Jumlah harus positif, maksimal 14 digit dan enam desimal, dengan titik atau koma tanpa pemisah ribuan.
3. Saldo aktual = saldo awal + barang masuk − barang keluar. Filter tanggal menampilkan posisi stok sampai akhir tanggal tersebut; tanggal sebelum saldo awal tetap belum tersedia.
4. **Riwayat transaksi** menyediakan filter tanggal, ERP, dan jenis. Pembatalan memerlukan alasan dan menyimpan transaksi beserta audit, tanpa menghapus riwayat.
5. Koreksi saldo awal menggantikan saldo awal material yang sama dan memeriksa ulang seluruh transaksi. Gunakan jenis ini dengan tanggal saldo awal dan jumlah yang benar.

Tanggal tidak boleh di masa depan. Transaksi sebelum tanggal saldo awal ditolak. Urutan tanggal lalu ID transaksi menentukan ketersediaan stok; transaksi bertanggal mundur, koreksi saldo awal, dan pembatalan diperiksa agar tidak membuat saldo negatif pada titik mana pun. Saldo melebihi kapasitas 14 digit dan enam desimal juga ditolak.

Material yang sudah memiliki akun tetap bisa dilihat dan ditransaksikan walau relasi BOM-nya tidak aktif lagi, sehingga riwayat dan sisa persediaan tidak hilang. Akun baru hanya berasal dari BOM IMPORT aktif. LOCAL tidak masuk pilihan.

## Akses dan penyimpanan

Izin import.view untuk saldo, riwayat, dan export Excel; import.manage untuk input, koreksi saldo awal, dan pembatalan. Revision transaksi serta SO/BOM dan named lock master mencegah penulisan dari form lama. Data dan audit berada dalam satu transaksi database.

Migration 2026_11_06_000002_create_import_stock_tables.php membuat import_stock_accounts dan import_stock_movements pada database aplikasi, tanpa data contoh. Jalankan php artisan migrate setelah pembaruan. Kalkulasi memakai BCMath enam desimal; export mempertahankan ERP sebagai teks dan mencakup seluruh hasil filter.

Perhitungan saldo tidak menganggap plan pembelian sebagai penerimaan ataupun forecast sebagai pemakaian. Hanya transaksi aktual yang memengaruhi saldo.
