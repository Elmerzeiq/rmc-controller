# Satu tabel BOM Master

Data BOM disimpan pada **`bom_master`**. Dua puluh satu kolom data mengikuti urutan workbook: Div, CUSTOMER, MODEL NAME, MODEL CODE, PART NO FG, PART NO FG ERP, VALIDASI SO, SOURCE, SUPPLIER, STATUS, CATEGORY, PART NO ERP, PART NAME, SPESIFIKASI, UKURAN MATERIAL, HARGA, PART NO OLD, SNP, USE, RASIO NG, UNIT. Daftar nama kolom database tersedia pada [migration](migrations.md).

FG, material, dan supplier disimpan sebagai teks pada baris BOM tersebut. DIV, customer, supplier, dan status memiliki [master nama terpisah](bom-references.md) untuk pilihan dropdown dan input bebas. BOM tetap menyimpan teks tanpa ID relasi ke master nama. Satu FG boleh mempunyai banyak baris material dengan USE masing-masing. ERP FG, PART NO FG, ERP material, SOURCE, supplier, USE, MODEL CODE, dan MODEL NAME menentukan satu identitas komposisi. Perbedaan PART NO FG, USE, MODEL CODE, atau MODEL NAME membentuk baris aktif terpisah; nilai USE seperti 1 dan 1,0000 dianggap sama. SOURCE/supplier berbeda tetap menjadi baris terpisah.

Enam kolom teknis menyimpan ID, batch import, versi/status aktif, dan waktu perubahan. Header/nilai sumber lengkap disimpan pada riwayat import. Revisi membuat versi baru pada tabel BOM yang sama, dengan `is_current` untuk versi terbaru dan `is_active` untuk pemakaiannya.

## Import dan input manual

Baris import dengan identitas dan seluruh nilai input BOM yang sama setelah normalisasi digabung menjadi satu baris master. USE tidak dijumlahkan. Preview menampilkan jumlah baris yang akan disimpan, identitas yang tidak berubah, serta rincian baris duplikat yang digabung; seluruh baris sumber tetap valid dan diarsipkan. Jika identitas dan seluruh nilainya sama dengan BOM aktif, import tidak membuat versi baru atau menaikkan revision master. Identitas yang sama dengan perbedaan data lain seperti harga, status, SNP, RASIO NG, atau UNIT tetap ditolak agar tidak ada nilai yang dibuang. Perbedaan MODEL CODE atau MODEL NAME tetap membentuk identitas terpisah. Identitas yang sama tetapi nilainya berubah tetap diperbarui melalui mekanisme versi biasa.

Import dan form manual menggunakan 20 kolom input. VALIDASI SO merupakan kolom hasil otomatis, sehingga tidak ada input manualnya dan tidak disertakan pada template baru. File lama yang masih memiliki kolom VALIDASI SO tetap diterima; nilainya diarsipkan dan diabaikan. UKURAN MATERIAL wajib berupa bilangan bulat positif (1–4294967295). Tidak perlu planning cycle, bulan, master FG/material/supplier lain, atau opsi pembentukan master. Import menambah atau memperbarui identitas yang ada; identitas lain tetap tersimpan. Gunakan nonaktifkan untuk menghentikan baris yang tidak dipakai.

USE wajib diisi pada form maupun import; isi 0 jika tidak ada kebutuhan material. Input manual menerima USE nonnegatif dengan maksimal empat desimal; saat import, nilai USE dengan desimal berlebih dibulatkan ke empat desimal. USE ditampilkan dengan pemisah ribuan serta koma desimal. SNP dan RASIO NG menerima desimal koma atau titik tanpa pemisah ribuan. HARGA pada form manual memformat pemisah ribuan otomatis; gunakan koma untuk desimal, maksimal enam angka. Angka negatif dan format angka yang tidak valid ditolak. Kode ERP mempertahankan leading zero dan kapitalisasi; variasi kapitalisasi ERP yang membingungkan ditolak pada validasi. DIV, CUSTOMER, SUPPLIER, STATUS, dan CATEGORY otomatis menjadi huruf besar. Perbedaan kapitalisasi supplier memakai identitas BOM yang sama.

Supplier/FG/material pada satu baris dapat direvisi melalui form BOM. Perubahan nama/kode hanya berlaku pada versi baris tersebut; baris lain mempertahankan nilai sumbernya. Perubahan PART NO FG, USE, supplier, SOURCE, MODEL CODE, atau MODEL NAME melalui file membentuk identitas lain, sehingga nonaktifkan identitas lama bila perubahan itu merupakan penggantian.

VALIDASI SO pada daftar/detail BOM Master, BOM Conversion, dan export dihitung dari SO yang sudah disimpan dan masih memiliki qty aktif pada planning cycle terpilih. Kecocokan PART NO FG ERP dengan SO.Erp No menghasilkan **OK** pada seluruh baris material FG tersebut; tanpa kecocokan menghasilkan **CEK**. Qty nol tetap dianggap data SO. Preview yang belum dikonfirmasi, SO tersisih, SO terhapus, dan SO siklus lain tidak membuat status menjadi OK. Jika siklus tidak dipilih, tampilan memakai siklus aktif terbaru yang tersedia.

## Detail dan harga material

Seluruh 20 kolom input BOM wajib diisi, termasuk PART NAME, SPESIFIKASI, UKURAN MATERIAL, dan HARGA. VALIDASI SO dihitung otomatis. Spesifikasi menerima sampai 1.000 karakter. Ukuran material disimpan sebagai unsigned integer positif dan menjadi pembagi kebutuhan material dalam forecast. Harga disimpan sebagai angka nonnegatif dengan maksimal enam desimal dalam Rupiah per UNIT, misalnya PCS atau KG. Kolom harga ditampilkan dengan pemisah ribuan dan dapat difilter dari header tabel. Nama dan spesifikasi juga masuk pencarian umum.

File import wajib memuat seluruh 20 kolom input dengan nilai lengkap. Kolom atau nilai kosong ditolak saat preview dan commit. Nilai angka 0 diterima untuk HARGA, SNP, USE, dan RASIO NG. Template berisi 20 kolom input; export berisi 21 kolom termasuk VALIDASI SO otomatis.

Untuk database yang sudah terpasang, jalankan php artisan rmc:upgrade-bom-details dari folder aplikasi. Perintah ini hanya menambahkan kolom yang belum ada dan dapat dijalankan ulang. Instalasi baru langsung mendapat kolom tersebut dari migration dasar yang sudah ada.

## Unit material

UNIT memakai kode aktif dari **Master data → Unit** dan disimpan pada `bom_master.unit` dengan foreign key ke `units.code`. Kolom ini boleh kosong untuk data lama. Template baru menambahkan UNIT setelah RASIO NG. UNIT wajib diisi untuk input atau revisi baru. File tanpa header UNIT atau dengan UNIT kosong ditolak. Kode tidak terdaftar atau nonaktif ditolak saat preview dan commit.

Master Unit menyimpan kode unik, nama, dan status aktif. Admin/Staff dapat menambah dan mengedit; Viewer hanya melihat. Kode yang sudah digunakan BOM atau riwayatnya tidak dapat diganti maupun dihapus. Unit yang dipakai BOM aktif tidak dapat dinonaktifkan. Penghapusan unit yang belum dipakai hanya untuk Admin. Perubahan unit dicatat pada audit dan membatalkan preview lama.

## Hapus BOM khusus Admin

Tombol **Hapus** tersedia per baris pada daftar dan detail BOM hanya untuk pengguna aktif dengan role **Admin**. Route `DELETE /bom/{bom}` memakai middleware `auth` dan `can:admin`; Staff RMC, Viewer, akun tanpa role Admin, dan Admin nonaktif ditolak meskipun mengirim request langsung.

Dialog konfirmasi menyebut FG, material, dan SOURCE yang dipilih. Backend memeriksa konfirmasi dan revision master, lalu menghapus tepat satu baris di dalam transaksi dengan lock master. Data sebelum penghapusan dicatat pada audit `bom.delete`. Sumber/riwayat impor tetap tersimpan. Penghapusan baris aktif langsung memengaruhi perhitungan seluruh siklus dan membatalkan preview lama. Tidak ada versi historis yang diaktifkan ulang otomatis.

## SO dan BOM Conversion

SO memiliki 7 kolom identitas dan qty per bulan. Pilih bulan forecast sebelum upload. `SO.Erp No` harus persis cocok dengan `bom_master.part_no_fg_erp` pada baris aktif; tidak ada ID FG tambahan. ERP tanpa BOM aktif ditolak pada preview dan commit SO. Customer Code dan Customer Name SO langsung disimpan pada baris SO, tanpa tabel/opsi pembentukan master customer. CUSTOMER pada BOM tetap mengikuti nilai sumber BOM dan tidak ditimpa oleh import SO.

Conversion menjumlahkan qty SO aktif seluruh customer/destination per ERP FG/bulan. Jika UKURAN MATERIAL terisi, kebutuhan dihitung `((qty SO × USE) ÷ UKURAN MATERIAL) × RASIO NG`; bila ukuran kosong, bagian pembagiannya diabaikan. RASIO NG hanya dikalikan jika terisi dan bukan nol. UKURAN MATERIAL harus bilangan bulat positif. Tabel dan export menampilkan kolom BOM diikuti satu hasil per bulan. SOURCE/supplier/FG yang berbeda tetap terpisah. SNP tidak mengubah formula. Perhitungan memakai BCMath dengan enam desimal.

Forecast pada tabel BOM Conversion dan Akumulasi Material dibulatkan ke bilangan bulat terdekat untuk tampilan saja. Rumus dan nilai Excel export tetap memakai presisi enam desimal. Hasil mengikuti SO aktif dan versi BOM terbaru. Qty nol eksplisit ditampilkan nol, sedangkan bulan tanpa SO tetap kosong. ERP yang kehilangan seluruh BOM aktif dan bulan tanpa SO ditampilkan sebagai pemberitahuan. Export mengikuti filter cycle, bulan, SOURCE, dan pencarian; seluruh hasil diekspor tanpa dibatasi halaman tabel.

## Akumulasi Material

Menu **Sales order → Akumulasi Material** menjumlahkan hasil BOM Conversion seluruh FG per PART NO ERP, SOURCE, dan UNIT pada setiap bulan. Supplier dan FG yang berbeda dapat berkontribusi pada kelompok material yang sama. SOURCE LOCAL/IMPORT serta satuan yang berbeda tetap dipisahkan; unit kosong membentuk kelompok tersendiri.

Hasil dihitung dari seluruh baris konversi sebelum pagination. Filter siklus, bulan, SOURCE, dan pencarian kode material tersedia bersama export Excel seluruh hasil filter. Revisi SO atau perubahan master BOM langsung tercermin saat halaman dibuka. Perhitungan memakai hasil konversi yang sudah memperhitungkan USE dan RASIO NG, kemudian dijumlahkan dengan presisi enam desimal. Bulan tanpa data tetap kosong dan qty nol tetap nol.

## Revision dan riwayat

Revision diambil dari ID audit terbaru dengan action `bom.master_changed`, sehingga tidak ada tabel `bom_master_state`. Penulisan memakai named lock MySQL dan transaksi. Preview SO/BOM mencatat revision dan diperiksa ulang sebelum commit; setelah master berubah, buat preview baru atau reprocess. Kegagalan commit membatalkan versi, audit, dan perubahan baris dalam transaksi yang sama.

Database lokal telah dipindahkan setelah backup. Seluruh 11 baris BOM mempertahankan 16 nilai sumber dan metadata versinya; hasil conversion seluruh siklus tetap sama. Tabel customer, supplier, FG, material, BOM items, dan state lama telah dihapus. Dua migration tambahan membuat master `units` dan kolom `bom_master.unit`; total 17 migration dan 17 tabel termasuk tabel teknis Laravel.

`php scripts/check-bom-master.php` memeriksa migration/rollback, import, versi manual, pencocokan ERP, perhitungan dan export, stale preview, transaksi, permission, serta halaman menggunakan SQLite di memori. Named lock MySQL pada pengujian ini diganti callback; pemeriksaan MySQL dilakukan terpisah.

## Ukuran material dan data lama

UKURAN MATERIAL dan PART NO OLD wajib diisi pada input manual dan setiap baris import. Nilai yang dikosongkan tidak diganti diam-diam dengan nilai master. Data lama tetap dapat dibaca tanpa diubah secara massal; sebelum direvisi, seluruh inputnya perlu dilengkapi.

Ukuran eksplisit pada input baru yang lengkap masih dapat mengisi ukuran pada baris BOM aktif lama dengan teks PART NO OLD yang persis sama. Ukuran yang sudah terisi, baris nonaktif, dan versi historis tetap dipertahankan. Preview menampilkan baris lama yang akan ikut diperbarui; seluruh perubahan memakai transaksi yang sama dan dibatalkan jika commit gagal.

Uji aturan wajib: php scripts/check-bom-master.php --required-inputs. Regresi lengkap: php scripts/check-bom-master.php.
