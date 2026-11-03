# Calculation Local

Menu **Perencanaan → Calculation Local** menampilkan kebutuhan material SOURCE LOCAL. Pilih siklus dan satu bulan. Baris dikelompokkan per PART NO ERP dan UNIT; kebutuhan seluruh FG dan supplier mengikuti Akumulasi Material. Stok dan PO dihitung sekali untuk setiap kelompok.

## Penggunaan

1. Pilih planning cycle dan bulan perhitungan. Pencarian memakai PART NO ERP.
2. Isi hari kerja bulan tersebut, lalu simpan. Hari kerja berlaku untuk seluruh material pada periode yang dipilih.
3. Klik **Input / ubah** pada material. Pilih supplier dari BOM aktif jika tersedia.
4. PO BEFORE otomatis mengambil TOTAL PO (PO utama + ADD) bulan kalender sebelumnya pada siklus, material, dan UNIT yang sama. Input awal manual hanya tersedia jika total bulan sebelumnya belum tersedia atau belum lengkap. Isi stok awal WH1/WH2, PO utama, serta ADD. PART NAME opsional diisi pada draft karena BOM belum memiliki atribut nama material khusus.
5. Klik **Simpan & hitung**. Data tersimpan dan hasil dihitung ulang. Export Excel mencakup seluruh hasil filter, termasuk halaman lainnya.

Stok yang dipakai adalah stok awal bulan, bukan stok aktual pertengahan bulan. Input memakai angka tanpa pemisah ribuan; titik atau koma dapat dipakai sebagai tanda desimal, maksimal enam angka desimal. Isi nol secara eksplisit jika nilainya memang nol. Kolom kosong tetap belum tersedia; total stok memerlukan WH1 dan WH2, sedangkan total PO memerlukan PO utama dan ADD.

Supplier berbeda tidak menggandakan kebutuhan/stok. Versi awal memilih satu supplier pembelian untuk total rencana material; pembagian PO ke beberapa supplier belum tersedia. Atribut BOM yang berbeda ditampilkan bersama, dan SNP beragam tidak dipilih diam-diam.

## Rumus

| Hasil | Perhitungan |
| --- | --- |
| SO/PLAN | Akumulasi kebutuhan LOCAL bulan terpilih |
| FC+1 / FC+2 | Kebutuhan satu / dua bulan kalender berikutnya dalam siklus yang sama |
| PO BEFORE | TOTAL PO bulan sebelumnya; memakai input awal manual jika data sebelumnya belum lengkap |
| Persentase | (SO/PLAN − PO BEFORE) ÷ PO BEFORE × 100% |
| Total stok | WH1 + WH2 |
| Kekurangan sebelum PO | SO/PLAN − total stok; nilai negatif berarti stok berlebih |
| Total PO | PO utama + ADD |
| Estimasi stock end | Total stok + total PO − SO/PLAN |
| USE/DAY | SO/PLAN ÷ hari kerja |
| Level stok (hari) | Estimasi stock end × hari kerja ÷ SO/PLAN |
| Saran PO | Kekurangan positif, dibulatkan ke atas sesuai kelipatan SNP yang tunggal dan positif |

Saran PO tidak otomatis mengubah input PO. Tanpa SNP yang konsisten dan positif, saran memakai kekurangan positif tanpa pembulatan. Persentase tetap kosong jika PO BEFORE nol; level stok kosong jika SO/PLAN nol. Forecast yang belum tersedia tetap kosong. Perhitungan memakai BCMath enam desimal; pembulatan tampilan tidak menjadi dasar level stok.

## Penyimpanan dan akses

Migration penambahan membuat dua tabel: `local_calculation_plans` untuk periode/hari kerja/revisi dan `local_calculation_inputs` untuk kuantitas per material-UNIT. Tidak menambah data contoh ataupun mengubah SO/BOM. Untuk instalasi yang sudah berjalan, jalankan `php artisan migrate`.

Seluruh hasil masih berupa **draft** yang mengikuti revisi SO dan BOM aktif. Belum ada persetujuan, snapshot final, penerbitan PO, ataupun carry-over stok otomatis. Input stok dan PO antarbulan/siklus terpisah. PO BEFORE membaca total PO bulan kalender sebelumnya dalam siklus yang sama, termasuk pergantian tahun, tanpa menyalin nilai ke input manual. Perubahan PO sebelumnya langsung memperbarui PO BEFORE dan persentase saat halaman atau export dibuka. Total nol yang lengkap tetap diambil otomatis; bulan yang kosong tidak dilompati. Nilai awal manual lama tetap tersimpan sebagai cadangan dan tidak menimpa nilai otomatis. Mengganti kode material atau UNIT di BOM membentuk identitas berbeda; input lama tidak dipindahkan otomatis.

Permission `import.view` mengizinkan baca dan export. `import.manage` mengizinkan pengisian. Siklus nonaktif hanya dapat dibaca. Penulisan memakai transaksi, lock bersama master, pemeriksaan revisi draft dan SO/BOM, serta audit. Rentang siklus tidak boleh mengeluarkan periode yang memiliki draft. Penghapusan siklus secara eksplisit menghapus draft terkait dengan salinan pada audit penghapusan.
