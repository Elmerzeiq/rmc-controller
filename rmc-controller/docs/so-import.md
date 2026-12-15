# SO dalam satu rencana aktif

Buka **Data SO → Input SO → Import Excel**, pilih bulan awal, bulan akhir, dan mode. Tidak perlu membuat atau memilih planning cycle. Impor pertama menggunakan rencana yang sama dengan impor berikutnya.

Import SO mendukung workbook dengan beberapa sheet dan kolom yang berbeda. Header setiap sheet diperiksa pada baris 1 menggunakan tujuh kolom identitas SO yang sama dengan template. Nama sheet bebas. Setelah memilih file, form menampilkan sheet yang sesuai dan rincian kolom yang belum cocok; sheet dengan kolom bulan terpilih paling lengkap disarankan otomatis. Jika beberapa sheet sama-sama sesuai, pilih satu sheet sebelum preview. Hanya sheet pilihan yang diimpor, tanpa menggabungkan sheet lain.

Nama sheet tersimpan pada metadata batch dan ditampilkan pada preview/riwayat. Reprocess mempertahankan sheet sumber. Pemeriksaan file yang sama mempertimbangkan sheet pilihan. Tidak ada migration baru. Pengujian terisolasi: php scripts/check-so-sheets.php.

| Mode | Perilaku |
| --- | --- |
| Tambah/perbarui SO | Tambah identitas baru atau ganti qty identitas yang sama pada seluruh bulan terpilih. Sel kosong atau kolom bulan terpilih yang tidak tersedia otomatis disimpan sebagai 0. SO lain tetap aktif. |
| Tambah bulan | Isi bulan yang belum memiliki SO aktif. Bulan boleh berada sebelum atau sesudah periode yang tersedia; tidak wajib langsung berurutan dengan impor sebelumnya. |
| Revisi bulan | Ganti seluruh SO pada rentang terpilih. Identitas yang tidak ada di file berhenti aktif pada bulan itu. Bulan lain dan riwayat tetap tersimpan. |

Identitas SO memakai Customer Code, Destination, Erp No, PART NO., dan Model Code. Ketujuh kolom identitas wajib diisi. Erp No harus cocok persis dengan PART NO FG ERP pada master BOM aktif.

Rentang per unggahan maksimal 120 bulan. Hanya kolom bulan dalam rentang yang diproses; sumber asli tetap tersimpan. Angka negatif ditolak. Baris valid dengan identitas yang sama dikelompokkan: setiap kombinasi qty seluruh bulan terpilih yang sama dihitung sekali, lalu kombinasi qty yang berbeda dijumlahkan per bulan. Qty kosong dinormalisasi menjadi 0 sebelum pengelompokan, sehingga sel kosong dan angka 0 dianggap sama. Dua baris yang sama pada satu bulan tetapi berbeda pada bulan lain tetap merupakan dua kontribusi; qty tidak dideduplikasi per sel.

Preview tidak membuat periode atau mengubah SO. Setelah konfirmasi, periode bulanan dibuat otomatis dan qty aktif diperbarui sesuai mode. Perubahan SO atau master setelah preview membatalkan preview lama; gunakan Reprocess untuk meninjau ulang.

File dan rentang yang pernah dikonfirmasi memerlukan pilihan penggunaan ulang file pada Tambah/perbarui SO atau Revisi bulan. Reprocess selalu membuat preview baru. Batch Tambah bulan yang sudah dikonfirmasi diproses ulang sebagai Tambah/perbarui SO agar SO tambahan tetap tersimpan.

Input manual memakai rentang dan mode yang sama. Revisi manual hanya memperbarui identitas SO yang sedang diisi; penggantian seluruh dataset bulan dilakukan melalui Revisi bulan pada impor Excel. Qty manual yang kosong otomatis menjadi 0 pada seluruh mode. Saat edit, mengosongkan qty mengganti nilai sebelumnya menjadi 0; bulan di luar rentang pilihan tidak diubah. Pilih **Tampilkan bulan**, isi identitas dan qty, lalu periksa preview sebelum konfirmasi.

Data SO, BOM Conversion, dan Akumulasi Material membaca periode global yang sama. Menghapus SO tidak menghapus periodenya. Tidak ada menu atau tabel planning cycle pada skema akhir.

## Pengelompokan baris sumber

Preview menampilkan jumlah baris sumber, jumlah identitas SO hasil pengelompokan, baris yang dijumlahkan, pengulangan yang dihitung sekali, dan qty efektif per bulan. Seluruh baris mentah serta nilai normalisasi aslinya tetap tersimpan pada arsip import dan export sumber. Baris invalid tidak menjadi kontribusi dan tetap memblokir konfirmasi seluruh batch.

Penyimpanan mengelompokkan kembali sumber dengan aturan yang sama, lalu memperbarui satu identitas SO sekali untuk seluruh bulan yang diisi. Pada Tambah/perbarui SO, hasil kelompok mengganti qty aktif identitas tersebut pada bulan terkait; hasil tidak ditambahkan ke qty batch sebelumnya. Import ulang tidak menggandakan qty. Tambah bulan dan Revisi bulan menggunakan hasil pengelompokan yang sama.

Data SO serta export membaca qty efektif yang tersimpan. BOM Conversion memakai qty tersebut pada setiap baris BOM aktif dengan ERP FG yang sama; USE, ukuran material, dan rasio NG tetap dihitung per baris BOM. Akumulasi Material menjumlahkan hasil konversinya per ERP material, SOURCE, dan UNIT. Banyaknya baris BOM tidak menggandakan qty SO. Kode PART NO. pada sumber tidak diganti otomatis; pencocokan SO dengan BOM tetap memakai ERP FG.
