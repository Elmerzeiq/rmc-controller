# Transaksi Stok Harian

Menu **Stok → Transaksi Stok** mencatat saldo aktual material IMPORT per PART NO ERP dan UNIT. Saldo harian terpisah dari RM/PO yang masih berupa rencana.

## Mulai pencatatan

1. Klik **Tambah saldo awal**, pilih material IMPORT dari BOM Master aktif dan UNIT-nya.
2. Isi tanggal mulai dan saldo nyata pada awal tanggal itu. Isi 0 apabila stok memang nol. Jika saldo ini adalah saldo awal bulan, pilih tanggal 1.
3. Klik **Tambah transaksi**, pilih material, tanggal, jenis, jumlah, referensi, dan keterangan.
4. Buka **Kartu stok** untuk melihat setiap mutasi dan saldo sebelum/sesudahnya. Filter tanggal serta export Excel tersedia.

Satu material/UNIT mempunyai satu saldo awal. Pemakaian pada banyak FG atau supplier tetap memakai stok yang sama. Material atau satuan lain mempunyai saldo sendiri. Riwayat tetap dapat dibaca setelah BOM dinonaktifkan.

## Jenis transaksi

| Jenis | Perubahan saldo |
| --- | --- |
| Stok masuk | Menambah jumlah penerimaan aktual |
| Stok keluar | Mengurangi jumlah pemakaian/pengeluaran aktual |
| Penyesuaian tambah | Menambah saldo sesuai koreksi |
| Penyesuaian kurang | Mengurangi saldo sesuai koreksi |

Jumlah transaksi selalu positif; arah perubahan mengikuti jenisnya. Penyesuaian memerlukan keterangan. Angka memakai titik atau koma desimal tanpa pemisah ribuan, maksimal enam desimal.

Saldo akhir harian = saldo awal + masuk − keluar + penyesuaian bersih. Hari tanpa transaksi membawa saldo hari sebelumnya. Saldo sebelum tanggal mulai tidak diasumsikan nol.

Tanggal transaksi tidak boleh mendahului saldo awal atau melewati hari ini. Pada tanggal yang sama, urutan mengikuti pencatatan. Transaksi bertanggal mundur, edit, perubahan saldo awal, dan hapus akan memeriksa ulang urutan saldo; perubahan yang membuat saldo negatif ditolak seluruhnya.

## Koreksi dan akses

Admin dan Staff RMC dengan import.manage dapat mencatat dan mengedit. Viewer dengan import.view dapat membaca serta export. Hapus hanya untuk Admin, memakai konfirmasi, pemeriksaan revision, dan audit; record dihapus permanen tanpa soft delete.

Form mempunyai identitas pengiriman untuk mencegah pencatatan ganda ketika permintaan yang sama dikirim ulang. Revision per material mencegah form lama menimpa transaksi baru. Seluruh perubahan dan audit berada dalam transaksi database serta lock bersama.

## Hubungan dengan Calculation Import

- Saldo aktual sebelum tanggal 1 menjadi stok awal perhitungan bulan yang sudah dimulai jika pencatatan sudah mencakup tanggal tersebut.
- Bulan mendatang tetap membawa proyeksi end stock bulan sebelumnya; saldo hari ini tidak disalin menjadi saldo aktual untuk semua bulan mendatang.
- Setelah bulan berganti, saldo aktual akhir bulan sebelumnya menggantikan proyeksi awal bulan, kemudian RM dan proyeksi berikutnya dihitung ulang.
- Pencatatan yang baru dimulai di tengah bulan tidak menciptakan saldo awal bulan sebelumnya. Input manual/proyeksi Calculation Import tetap tersedia sampai saldo aktual pada batas bulan tersedia.
- RM tidak otomatis menciptakan penerimaan barang. Stok aktual bertambah setelah transaksi stok masuk dicatat.
- Koreksi transaksi lama langsung memperbarui saldo aktual dan perhitungan terkait.

Data disimpan pada stock_accounts dan stock_movements melalui migration 2026_11_05_000007. Migration tidak membuat saldo atau transaksi contoh. Pengujian terisolasi tersedia melalui php scripts/check-bom-master.php.
