# Calculation Material (IMPORT / LOCAL)

Buka **Perencanaan → Calculation Material**, pilih **Bulan awal perhitungan**, lalu klik **Tampilkan**. Pilih filter **SOURCE: IMPORT, LOCAL, atau LOCAL & IMPORT**. Material berasal dari BOM Master aktif sesuai filter. Jika SOURCE tidak diberikan, halaman memakai IMPORT agar tautan lama tetap sesuai. Halaman tetap menampilkan material sebelum SO tersedia.

Tabel menampilkan seluruh bulan yang tersedia mulai bulan terpilih sampai periode terakhir. Setiap bulan memiliki lima kolom: **PO**, **USE**, **ESTIMASI STOK END**, **LEVEL STOCK** (proyeksi), dan **LEVEL AKTUAL** (A3). Header dikelompokkan per bulan; geser tabel ke kanan untuk bulan berikutnya. Export Excel memuat kelompok yang sama dengan nama bulan pada setiap header.

Filter SOURCE mengikuti pencarian, pagination, export, input stok awal, dan target. Rumus PO, USE, estimasi stok akhir, level proyeksi, dan level aktual sama untuk LOCAL dan IMPORT. Material dengan ERP dan UNIT yang sama tetapi SOURCE berbeda tetap memiliki stok, target, dan transaksi sendiri.

## Kolom

| Header | Sumber atau perhitungan |
| --- | --- |
| PART NO ERP | `bom_master.part_no_erp` |
| PART NO CUSTOMER | `bom_master.part_no_old` (PART NO OLD) |
| PART NAME | `part_name` |
| SPESIFIKASI | `specification` |
| STATUS | `status` |
| SUPPLIER | `supplier_raw` |
| CATEGORY | `category` |
| SNP | `snp` |
| UNIT | `unit` |
| HARGA | `price`, mempertahankan presisi BOM |
| PO bulan | Plan tersimpan per material/UNIT/SOURCE dan bulan. Dihitung ulang ketika target efektif berubah, memakai USE terkini, stok awal, dan pembulatan ke atas sesuai SNP |
| USE bulan | Hasil Akumulasi Material SOURCE IMPORT pada masing-masing bulan: qty SO × USE, dibagi UKURAN MATERIAL bila terisi, lalu dikali RASIO NG bila terisi dan bukan nol. Tabel membulatkan ke bilangan bulat; perhitungan dan export tetap presisi |
| ESTIMASI STOK END bulan | Stock end bulan sebelumnya + plan bulan ini − forecast bulan ini. Tabel membulatkan ke bilangan bulat; perhitungan dan export tetap presisi |
| LEVEL STOCK bulan | Proyeksi stock end bulan ini ÷ forecast bulan kalender berikutnya. Tabel menampilkan dua angka desimal; perhitungan dan export tetap presisi |
| LEVEL AKTUAL bulan | Saldo aktual A3 sampai tanggal acuan dibagi USE bulan kalender berikutnya. Saldo A3 = Beginning + Actual Receipt − Actual Out; Schedule Receipt tidak dihitung. Tabel dua desimal; export tetap presisi |
| JUMLAH FG | FG unik dengan SO aktif yang memakai material pada SOURCE dan bulan terpilih, sama dengan Akumulasi Material |
| SOURCE (export) | IMPORT atau LOCAL; pada tabel ditampilkan di bawah kode ERP |

Tombol **Import level stok** membuka import Excel per material dan bulan. Pilih **Bulan awal**, **Bulan akhir** (maksimal 12 bulan dalam satu file), dan **SOURCE**, lalu klik **Siapkan import**. Download template yang sudah memuat material aktif beserta target tersimpan, isi Excel, lalu **Upload & preview**. Satu baris untuk satu kombinasi PART NO ERP + UNIT + SOURCE, dengan header berikut:

| SOURCE | PART NO ERP | UNIT | 2026-11 | 2026-12 | 2027-01 |
| --- | --- | --- | --- | --- | --- |
| IMPORT | 000123 | PCS | 1,5 | 2 | 1 |
| LOCAL | MAT-B | KG | 0,7 | 1 | 1,5 |

Kolom bulan mengikuti periode yang dipilih dan harus sesuai dengan template. Titik atau koma desimal diterima, maksimal enam digit sebelum dan setelah desimal, tanpa pemisah ribuan. Angka **0** adalah target yang valid. **Sel kosong dilewati** sehingga tidak menghapus target tersimpan. Isi **IKUTI** untuk menghapus target bulan tersebut. Target hanya berlaku pada bulan yang diisi dan tidak diteruskan ke bulan berikutnya. Material yang tidak dimuat di file tidak diperbarui; baris tanpa target diisi dilewati. Template memakai format teks untuk ERP agar leading zero tidak hilang. Hanya worksheet pertama dibaca; batas mengikuti import lain: 5.000 baris, 200 kolom, dan 10 MB secara bawaan.

Preview menampilkan target tersimpan → target baru per bulan, kesalahan tiap baris, dan baris yang dilewati. Duplikat material, SOURCE/UNIT salah, header tidak sesuai, dan angka tidak valid menolak seluruh import; tidak ada sebagian baris yang tersimpan. Konfirmasi menyimpan semua perubahan target dan audit dalam satu transaksi. Preview berlaku 30 menit; perubahan target, periode, SO, atau BOM meminta upload ulang. Riwayat dan file asli hanya dapat dibuka pengunggah dengan izin kelola. Import ulang file yang sama tidak menggandakan perubahan atau revision target. Penyimpanan tetap memakai tabel import_calculation_inputs dan riwayat import yang sudah ada, tanpa migration tambahan.

Pada kolom ESTIMASI STOK END bulan pertama tetap tersedia tombol **Input stok awal** atau **Ubah stok awal**. Form tabel input banyak material/bulan sebelumnya telah diganti oleh import Excel.

Kolom **PART NO ERP** memiliki ikon corong seperti BOM Conversion untuk mencari dan memilih beberapa kode ERP. Filter kolom berlaku pada baris di halaman yang sedang dibuka. Label SOURCE tidak menjadi bagian nilai filter; gunakan filter SOURCE untuk membedakan LOCAL dan IMPORT. Reset kolom atau reset semua kolom untuk menampilkan kembali baris halaman tersebut.

Header bulan memakai warna bergantian; kolom ERP dan header tetap terlihat saat tabel digeser. Badge level stok berwarna hijau jika mencapai target, kuning jika di bawah target, dan abu-abu jika belum dapat dihitung.

## Input manual dan rumus

1. Pada bulan pertama perhitungan, klik **Input stok awal** pada material yang dipilih. Isi **Stok akhir bulan sebelumnya** sebagai saldo awal. Contoh: perhitungan November memakai stok akhir Oktober. Isi 0 jika stok nol; kosong berarti belum tersedia.
2. Isi **Target level stok (bulan)**, misalnya 1,5. Target ini berarti stok akhir minimal mencukupi 1,5 kali forecast bulan berikutnya.
3. Klik **Simpan & hitung**. Perubahan target efektif menghitung dan menyimpan Plan dengan USE bulan ini dan berikutnya, stok awal, serta SNP terkini. Plan yang tersimpan selalu bilangan bulat kelipatan SNP.
4. Bulan berikutnya membawa stock end bulan sebelumnya secara otomatis; setelah tutup bulan, saldo aktual A3 yang disahkan menjadi dasar stok awal berikutnya. Gunakan **Import level stok** untuk mengubah target bulan tersebut; level aktual tetap dihitung. Input saldo awal hanya tersedia pada bulan pertama tiap material dan UNIT. Jika forecast terputus, lengkapi data sumber agar penerusan stok dapat dilanjutkan.
5. Untuk mengoreksi saldo awal sebelum ada penutupan, kembali ke bulan pertama dan klik **Ubah stok awal**. Jika sudah terkait penutupan, buka kembali bulan yang diperlukan terlebih dahulu. Perubahan menghitung ulang stok akhir dan saldo awal bulan berikutnya. Untuk mengganti target, gunakan **Import level stok**; import Excel dapat mengatur beberapa bulan sekaligus tanpa mengubah saldo awal.
6. Target hanya berlaku pada bulan input. Setiap bulan harus memiliki target sendiri; bulan tanpa target tidak menghitung PO/Plan, estimasi stok akhir, atau level proyeksi. Pada import Excel, isi IKUTI untuk menghapus target bulan tersebut; sel kosong dilewati dan mempertahankan target tersimpan. Pada form manual satu material, mengosongkan target menghapus target bulan tersebut.
7. **LEVEL STOCK** adalah proyeksi akhir bulan. **LEVEL AKTUAL** mengikuti stok yang tersedia di A3 dan berubah saat Actual Receipt atau Actual Out disimpan. Perubahan USE saja mempertahankan PO/Plan tersimpan; estimasi stok akhir dan level proyeksi dihitung dengan USE terbaru. Transaksi aktual tetap tidak langsung mengubah proyeksi PO dan estimasi stok akhir. Setelah tutup bulan disahkan, saldo aktual akhir bulan menggantikan dasar stok awal bulan berikutnya.

```text
Kebutuhan = maks(0, forecast bulan ini
                    + target level × forecast bulan berikutnya
                    − stock end bulan sebelumnya)

Plan = pembulatan kebutuhan ke atas ke kelipatan SNP

Stock end = stock end bulan sebelumnya + plan − forecast bulan ini

Level stock proyeksi = stock end bulan ini ÷ forecast bulan berikutnya
```

Contoh: stok awal 50, forecast 110, forecast berikutnya 135, target 1,5, SNP 25. Kebutuhan = 262,5; plan = 275; stock end = 215; level stock proyeksi = 1,592592.

Perhitungan menggunakan BCMath. Perkalian target mempertahankan dua belas desimal sebelum pembulatan SNP; saldo dan level memakai enam desimal. Forecast dan estimasi stock end di tabel dibulatkan sebagai bilangan bulat, sedangkan level stock ditampilkan dengan dua angka desimal. Perhitungan dan nilai export tidak berubah.

## Level aktual dari A3

LEVEL AKTUAL membaca saldo A3 per material, UNIT, dan SOURCE sampai hari ini dalam zona waktu aplikasi. Untuk bulan lampau, saldo dibatasi sampai akhir bulan tersebut. Bulan mendatang belum menampilkan level aktual; transaksi bertanggal mendatang belum mengurangi saldo hari ini.

Contoh: Beginning 1.000, Actual Receipt 200, dan Actual Out 500 menghasilkan saldo 700. Jika USE bulan berikutnya 1.000, level aktual tampil **0,70**. Schedule Receipt dan PO yang belum diterima tidak menambah saldo aktual.

Kolom aktual menampilkan saldo sumber dan tautan A3 beserta tanggal acuannya. Isi Beginning di A3 agar saldo dapat dihitung. Jika Beginning belum tersedia atau USE berikutnya kosong/nol, level aktual ditampilkan kosong, bukan dianggap nol. Perubahan transaksi dibaca saat halaman dibuka atau dimuat ulang. Pembacaan Calculation Import tidak membuat laporan atau mengubah transaksi A3.

## Data kosong, pengelompokan, dan pencarian

- Satu stok dan plan per PART NO ERP + UNIT + SOURCE. Seluruh FG dan supplier berkontribusi sesuai Akumulasi Material tanpa membuat salinan stok.
- Atribut supplier, customer part, spesifikasi, harga, atau kategori yang beragam ditampilkan bersama. Harga beragam diekspor sebagai teks; satu harga termasuk nol diekspor numerik.
- SNP harus tunggal, bulat, dan positif pada seluruh komposisi BOM material/UNIT. SNP kosong, berbeda, nol, atau pecahan meminta perbaikan pada BOM sebelum plan dihitung.
- Perhitungan berjalan berurutan sesuai bulan kalender, termasuk pergantian tahun. Setiap kelompok memakai stok akhir bulan sebelumnya dan target yang berlaku pada bulan tersebut. Target pada bulan mendatang hanya berlaku untuk bulan tersebut tanpa mengubah target bulan lain.
- Bulan terakhir tetap menampilkan forecast. Plan, estimasi stok end, dan level stock tetap kosong jika forecast bulan berikutnya belum tersedia; data yang belum tersedia tidak dianggap nol.
- Forecast yang belum tersedia tetap kosong. Forecast berikutnya nol tetap memungkinkan plan; stock level kosong karena pembaginya nol.
- Stock end atau target yang belum diisi tidak dianggap nol. Bulan kalender yang datanya belum tersedia tidak dilompati saat meneruskan stok.
- Material tanpa SO tetap terlihat, dengan forecast kosong dan jumlah FG nol. Jumlah FG mengikuti bulan terpilih, bukan gabungan seluruh bulan.
- Pencarian mencakup part no ERP/customer, nama, spesifikasi, status, supplier, kategori, dan UNIT. Ada 20 material per halaman. Export mengikuti bulan awal serta pencarian dan mencakup seluruh halaman.
- Part number dipertahankan sebagai teks saat export agar leading zero tidak hilang.

## Penyimpanan dan migration

Seluruh modul memakai database aplikasi yang sudah ada. Input perhitungan IMPORT maupun LOCAL disimpan pada tabel `import_calculation_inputs`, dibuat oleh migration `database/migrations/2026_11_06_000001_create_import_calculation_inputs.php`.

```powershell
php artisan migrate
```

Migration menyimpan bulan kalender, identitas ERP/UNIT, stok awal manual, target level, dan revision. Identitas IMPORT yang sudah tersimpan dipertahankan. Identitas LOCAL menyertakan SOURCE agar tidak memakai saldo IMPORT; tabel dan kolom yang sudah ada tetap digunakan, tanpa migration tambahan. Tidak ada stok atau target contoh. Forecast, jumlah FG, plan, stock end, dan stock level dihitung dari sumber terbaru, tanpa tabel hasil terpisah. Transaksi Actual Receipt dan Actual Out dicatat pada [A3 Report](a3-report.md).

Penulisan input dan audit memakai satu transaksi database serta named lock master. Revision input dan revision SO/BOM menolak form lama agar tidak menimpa data baru. Rollback migration menghapus tabel input; pengujian migrate–rollback–migrate memakai SQLite di memori.

Izin `import.view` untuk baca/export dan `import.manage` untuk input stok/target. Pengujian `php scripts/check-bom-master.php` memakai SQLite di memori tanpa menyentuh database operasional.

## Tutup bulan dan rekonsiliasi stok

Pada Calculation Material, klik **Tutup bulan IMPORT** atau **Tutup bulan LOCAL** untuk bulan awal yang dipilih. SOURCE diproses terpisah; pencarian, filter kolom, dan pagination tidak membatasi material penutupan.

1. Penutupan hanya tersedia setelah hari terakhir bulan tersebut berakhir dalam zona waktu aplikasi. Penutupan pertama dapat dimulai pada bulan lampau yang dipilih; setelah itu harus berurutan per bulan kalender dan SOURCE.
2. Preview membaca saldo On Hand A3 pada akhir bulan, bukan saldo tanggal tombol diklik. Seluruh material aktif pada SOURCE tersebut harus mempunyai laporan dan Beginning A3. Nilai 0 valid; nilai kosong dan saldo harian negatif menahan seluruh penutupan.
3. Tabel memperlihatkan estimasi akhir, On Hand akhir A3, selisih (aktual dikurangi estimasi), target level, level proyeksi, serta level aktual. Level aktual memakai USE bulan berikutnya sebagai pembagi. Forecast berikutnya kosong/nol menghasilkan level aktual kosong, bukan nol; saldo yang lengkap tetap dapat ditutup meskipun proyeksi belum lengkap.
4. Verifikasi transaksi dan stok fisik, isi catatan rekonsiliasi/alasan selisih, lalu centang konfirmasi. Preview berlaku 30 menit. Perubahan planning, input, saldo A3, atau penutupan lain meminta preview baru.
5. Sistem menyimpan snapshot seluruh material, SNP, forecast, target, rencana pembelian, estimasi, level proyeksi, level aktual, serta tanggal acuan. Pembacaan Calculation Material dan export bulan tertutup memakai snapshot tersebut, termasuk material yang kemudian dinonaktifkan pada BOM.
6. Estimasi bulan yang ditutup tetap menjadi pembanding. On Hand aktual yang disahkan menjadi stok awal bulan berikutnya; PO rencana, estimasi, dan level proyeksi selanjutnya dihitung ulang dengan target yang berlaku dan pembulatan SNP. Override target masa depan tetap berlaku.

Contoh: November mempunyai estimasi akhir 1.500 dan aktual akhir 700. Forecast Desember 1.000, Januari 800, target Desember 1,5, dan SNP 100. November tetap memperlihatkan level proyeksi 1,50 dan level aktual 0,70. Stok awal Desember menjadi 700; kebutuhan penerimaan 1.500, estimasi akhir Desember 1.200, dan level proyeksi Desember 1,50.

Angka PO tetap merupakan rencana kebutuhan penerimaan. Aplikasi belum mempunyai pencatatan PO terbuka yang dapat dikurangkan otomatis; cocokkan rencana dengan pesanan berjalan sebelum membuat PO baru. Penutupan tidak menerbitkan atau mengubah PO.

### Koreksi dan buka kembali

**Buka kembali bulan** memerlukan alasan dan konfirmasi. Lakukan dari bulan tertutup terbaru pada SOURCE tersebut. Penutupan berikutnya harus dibuka terlebih dahulu agar rantai stok tidak berubah diam-diam.

Saat bulan dibuka kembali, snapshot lama tetap ada dalam riwayat dan dasar aktual dari penutupan itu dilepas. Proyeksi kembali mengikuti estimasi sampai penutupan disahkan ulang. Koreksi A3 melalui alur biasa agar Beginning bulan berikutnya ikut diperbarui, kemudian periksa preview dan tutup ulang. Penutupan ulang membuat riwayat baru; snapshot lama tidak ditimpa.

Selama penutupan aktif, perubahan input Calculation Material, Beginning/pengaturan A3, transaksi manual, import Actual Out, dan import Schedule Receipt yang menyentuh material/bulan tertutup ditolak. Transaksi bulan lebih awal yang berpengaruh pada Beginning bulan tertutup juga ditolak. Pemindahan invoice memeriksa bulan asal serta tujuan. Kalender bersama tidak dapat diubah selama IMPORT atau LOCAL bulan tersebut masih ditutup.

Hak akses memakai `import.manage`; Viewer tidak dapat menutup atau membuka kembali bulan. Penutupan, snapshot, revisi planning, dan audit tersimpan dalam satu transaksi dengan penguncian yang sama seperti import.

Migration fitur: `2026_11_27_000001_create_material_month_closings.php`. Tabel `material_month_closings` menyimpan siklus penutupan/buka kembali; `material_month_closing_lines` menyimpan snapshot per material. Tidak ada file baru yang dibuat setiap kali bulan ditutup. Pemeriksaan regresi disertakan pada `scripts/checks/material-month-closing.php` dan dijalankan melalui `php scripts/check-bom-master.php`.

## PO/Plan tersimpan dan Level Stock

PO/Plan disimpan pada input per material, UNIT, SOURCE, dan bulan. Mengubah target efektif melalui form atau import menghitung ulang Plan dengan USE terkini bulan ini dan bulan berikutnya, stok awal perhitungan, serta SNP aktif. Target dibaca hanya dari input bulan yang dihitung. PO/Plan lama pada bulan tanpa target tidak dipakai dalam proyeksi dan dikosongkan saat perhitungan disimpan ulang. Menghapus target dengan IKUTI tidak mengambil target bulan sebelumnya.

Perubahan USE dari SO/BOM tidak menulis ulang Plan yang sudah tersimpan. Untuk bulan terbuka, estimasi akhir = stok awal + Plan tersimpan − USE terbaru bulan ini; Level Stock = estimasi akhir ÷ USE terbaru bulan berikutnya. Kekurangan dapat terlihat sebagai estimasi/level negatif tanpa otomatis menaikkan PO. Plan 0 adalah nilai tersimpan yang sah. Pembagi USE berikutnya yang kosong atau nol membuat level kosong.

Kolom LEVEL STOCK mempunyai dua baris: level proyeksi terbaru di atas dan **Target** yang berlaku di bawah. Menyimpan atau mengimpor ulang target numerik yang sama tidak menghitung ulang Plan yang sudah tersimpan hanya karena USE berubah.

Migration `2026_11_27_000002_store_material_plans.php` menambahkan `plan_quantity` dan `plan_target_level` ke tabel input yang sudah ada, lalu menyimpan proyeksi lama yang datanya lengkap sekali. Plan pertama untuk bulan yang datanya lengkap dibuat saat menyimpan input/target. Jika data belum lengkap atau bulan baru belum mempunyai Plan, lengkapi data dan simpan/import target; halaman menampilkan kebutuhan data tanpa menciptakan PO saat dibaca.

LEVEL AKTUAL tetap berasal dari saldo A3 dan USE bulan berikutnya. Snapshot bulan tertutup tetap dipertahankan. Tutup/buka kembali bulan tetap memperbarui dasar stok dan menghitung ulang Plan bulan terbuka sesudahnya dengan saldo yang berlaku. Fitur ini tidak terhubung ke sistem PO eksternal.
