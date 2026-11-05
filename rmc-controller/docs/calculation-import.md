# Calculation Import

Buka **Perencanaan → Calculation Import**, lalu pilih **Bulan forecast**. Sepuluh kolom identitas tetap bersumber dari BOM Master aktif SOURCE IMPORT: PART NO ERP, PART NO OLD, PART NAME, SPEK MATERIAL, STATUS, SUPPLIER, CATEGORY, SNP, UNIT, dan HARGA.

## Penggunaan

1. Klik **Target level stok**, isi target per kategori, lalu simpan. Contoh 1,5 berarti end stock minimal cukup untuk 1,5 kali forecast bulan berikutnya. Master Kategori tetap hanya menyimpan nama; target disimpan khusus untuk Calculation Import.
2. Pilih bulan perhitungan dan klik **Input stok awal** pada material. Isi end stock bulan sebelumnya. Isi 0 jika memang nol.
3. RM, forecast, end stock, dan level stok dihitung otomatis. Saldo aktual dari [transaksi stok harian](daily-stock.md) menjadi acuan bulan yang sudah dimulai jika tersedia. Bulan mendatang memakai proyeksi end stock bulan sebelumnya.
4. Untuk mengubah stok awal yang menjadi sumber, buka bulan sumbernya. Stok otomatis pada bulan berikutnya tidak dapat ditimpa manual.
5. Export Excel mengikuti bulan dan pencarian, mencakup seluruh hasil termasuk halaman lainnya.

Target dan stok awal tidak diberi nilai bawaan. Kosong tetap berarti belum tersedia. Mengosongkan nilai manual menghapusnya; cadangan manual yang sudah tersimpan tidak ditimpa oleh carry-over otomatis.

## Rumus

Forecast material adalah total kebutuhan IMPORT dari SO aktif × USE pada BOM, dikelompokkan per PART NO ERP dan UNIT.

```text
RM = maks(0, target level × forecast bulan berikutnya
            + forecast bulan ini − end stock bulan sebelumnya)

End stock bulan ini = end stock bulan sebelumnya + RM − forecast bulan ini

Level stock = end stock bulan ini ÷ forecast bulan berikutnya
```

Contoh: target 1,5; end stock sebelumnya 50; forecast bulan ini 100; forecast berikutnya 120. RM = 230, end stock = 180, dan level stock = 1,5.

RM tidak menjadi negatif saat stok sudah mencukupi. Perhitungan memakai BCMath; RM dibulatkan ke atas pada presisi enam desimal agar target minimum tidak terlewati ke bawah. Belum ada pembulatan ke kelipatan SNP.

Forecast berikutnya yang belum tersedia tidak dianggap nol; RM/end stock belum dihitung. Jika forecast berikutnya secara eksplisit 0, RM tetap dapat menutup kebutuhan bulan berjalan, sedangkan level stock kosong karena pembaginya nol. Bulan kalender yang datanya belum tersedia tidak dilompati pada carry-over.

## Pengelompokan material

Stok dan RM dihitung sekali per PART NO ERP dan UNIT, termasuk material yang dipakai beberapa FG atau supplier. Atribut supplier, spek, kategori, atau harga yang berbeda ditampilkan bersama pada baris tersebut. Harga beragam diekspor sebagai teks agar tidak memilih salah satu nilai secara diam-diam.

Jika satu material/UNIT memiliki kategori dengan target berbeda, perhitungan meminta penyamaan kategori/target. BOM nonaktif, versi lama, dan SOURCE LOCAL dikecualikan. Material IMPORT yang belum dipakai SO tetap tampil, dengan forecast belum tersedia.

SNP tampil bulat; harga memakai format Indonesia dan mempertahankan presisi BOM. Part number diekspor sebagai teks agar leading zero tetap ada. Hasil perhitungan memakai sel numerik.

## Penyimpanan dan akses

Migration 2026_11_05_000006 membuat import_calculation_state untuk revision, import_calculation_targets untuk target kategori, dan import_calculation_openings untuk input awal per bulan/material/UNIT. Tidak menambah data kategori, target contoh, stok, atau SO.

Data bersifat rencana yang dihitung dari SO, BOM, target, dan stok awal terbaru. Perubahan sumber memperbarui bulan-bulan berikutnya. Penulisan memakai transaksi, named lock bersama master, pemeriksaan revision, dan audit. Pembaruan stok/target memiliki revision tersendiri sehingga tidak membatalkan preview SO yang tidak berubah.

Permission import.view mengizinkan halaman/export; import.manage mengizinkan stok awal dan target. Pemeriksaan integrasi tersedia melalui php scripts/check-bom-master.php dan menggunakan SQLite di memori.


## Saldo aktual harian

Menu Stok → Transaksi Stok menyimpan saldo awal dan mutasi masuk/keluar/penyesuaian per tanggal. Saldo aktual pada batas awal bulan menggantikan input manual atau proyeksi apabila sudah tersedia. Pencatatan yang dimulai di tengah bulan tidak dipakai untuk mengarang saldo awal bulan itu.

Bulan yang masih mendatang tetap memakai proyeksi. Saat bulan berganti, saldo aktual akhir bulan sebelumnya menjadi acuan baru dan RM dihitung ulang. Label pada tabel membedakan Saldo aktual dan Proyeksi. Koreksi saldo/transaksi dilakukan melalui kartu stok; RM tidak otomatis menciptakan penerimaan stok.
