# Master BOM tetap

Mulai perubahan 31 Oktober 2026, BOM merupakan master komposisi FG dan material yang dipakai ulang oleh SO pada seluruh bulan dan planning cycle. Matching: `SO.Erp No = BOM.PART NO FG ERP`.

Import BOM dan input manual menerima tepat 16 kolom: Div, CUSTOMER, MODEL NAME, MODEL CODE, PART NO FG, PART NO FG ERP, VALIDASI SO, SOURCE, SUPPLIER, STATUS, CATEGORY, PART NO ERP, PART NO OLD, SNP, USE, RASIO NG. Form manual membentuk FG, material, dan supplier baru dari kode/nama yang diketik. Import BOM dan input manual tidak membutuhkan siklus atau angka bulanan. Template berisi 16 header identitas BOM. Setiap identitas FG–material–SOURCE–supplier memiliki USE; satu FG dapat mempunyai banyak material dan satu material dapat digunakan oleh beberapa FG. Kebutuhan material adalah jumlah qty SO FG/bulan × USE, diagregasi per material dan SOURCE. Qty SO untuk destination berbeda dijumlahkan. SO tidak membuat master FG baru; FG tanpa BOM aktif ditolak pada preview dan commit. Input SO memiliki 7 kolom identitas: Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., Erp No. Pilih bulan forecast sebelum upload; template menambahkan qty per bulan setelah Erp No. Satu bulan cukup dipilih sekali, sedangkan rentang bulan tetap tersedia.

Import BOM menambah identitas baru atau membuat versi baru untuk identitas yang sama. Identitas lain yang tidak ada pada file tetap dipertahankan. Gunakan nonaktifkan bila relasi tidak dipakai lagi. Perubahan supplier atau SOURCE melalui file merupakan identitas baru; nonaktifkan relasi lama bila perubahan tersebut merupakan penggantian. Master FG/material/supplier yang sudah ada tidak ditimpa dari atribut sumber. Satuan yang sudah ada pada material atau versi BOM sebelumnya dipertahankan sebagai metadata internal; material baru dapat disimpan tanpa satuan. SNP, USE, dan RASIO NG menerima desimal koma atau titik tanpa pemisah ribuan. Contoh `2,344` menjadi `2.344000` dan `1,05` menjadi `1.050000`; pemisah campuran dan lebih dari enam desimal ditolak. Spasi nonbreaking pada field opsional dinormalisasi sebagai kosong.

Perhitungan SO dan Forecast Marketing memakai master aktif terbaru, termasuk pada siklus lama. Hanya material FG yang ada pada demand siklus masuk perhitungan. BOM tidak menjadi basis demand; forecast dari workbook BOM lama hanya diarsipkan. Snapshot yang sudah tersimpan tetap mempertahankan angka lamanya.

## BOM Conversion

Menu **Sales order → BOM Conversion** menampilkan tepat 16 kolom BOM dalam urutan Div sampai RASIO NG, diikuti satu kolom untuk setiap bulan forecast, misalnya `Oct-26`, `Nov-26`, `Dec-26`, `Jan-27`, `Feb-27`. Identitas berasal dari master BOM. Matching memakai `SO.Erp No = BOM.PART NO FG ERP` serta ID FG yang sama.

Setiap relasi BOM muncul satu kali. Qty SO aktif dari seluruh customer/destination dan batch dalam siklus terpilih dijumlahkan per FG/bulan, kemudian dikalikan USE relasi BOM tersebut dengan presisi enam desimal. Kolom bulan langsung berisi kebutuhan material hasil konversi. Penjumlahan sebelum perkalian juga menjaga hasil tetap konsisten dengan MaterialRequirementService untuk kontribusi pecahan kecil. Relasi supplier, SOURCE, atau FG yang berbeda tetap terpisah walaupun kode material sama. RASIO NG dan SNP ditampilkan sebagai atribut BOM tanpa mengubah rumus.

Pilih planning cycle, semua/satu bulan forecast, SOURCE LOCAL/IMPORT, dan pencarian atribut BOM seperti ERP FG/material/customer/supplier/model. Bulan tanpa demand FG tetap kosong, sedangkan nol eksplisit ditampilkan sebagai nol. ERP FG yang kehilangan seluruh BOM aktif serta bulan yang belum memiliki SO ditampilkan sebagai pemberitahuan.

Hasil langsung tersedia setelah SO dikonfirmasi dan tersimpan. Halaman detail batch SO mempunyai tombol **Lihat BOM Conversion**. Halaman konversi membaca SO aktif per bulan dan master BOM terbaru, sehingga lanjut periode, revisi sebagian bulan, serta perubahan USE langsung tercermin tanpa menyimpan salinan konversi. Data preview/invalid dan kuantitas yang superseded tidak masuk konversi. Snapshot Calculation tetap mengikuti arsipnya sendiri.

Export Excel mengikuti tabel: enam belas header BOM asli tanpa awalan tambahan, lalu nama bulan terpilih dengan hasil kebutuhan material. Export mengikuti seluruh filter dan mencakup semua baris yang cocok, bukan hanya halaman tabel saat ini. Query baris dipaginasi dan pembacaan data export dilakukan per kelompok. Halaman dan export memerlukan login serta permission `import.view`, sama dengan riwayat SO. Tidak ada migration atau tabel konversi baru.

## Penyimpanan dan migrasi

- `bom_items.is_current` menunjukkan versi relasi master terkini; `is_active` mengatur pemakaiannya. Versi lama tetap tersimpan.
- `bom_items.planning_cycle_id` menjadi nullable. Master baru tidak memiliki siklus atau `bom_period_values`; keterkaitan periode lama dipertahankan sebagai arsip.
- `import_batches.base_month/end_month` menjadi nullable untuk batch master; mode master adalah `master`.
- `bom_master_state` menyimpan satu revision global. `import_batches.bom_revision` merekam revision saat preview SO/BOM. Perubahan BOM atau master referensi membuat preview lama kedaluwarsa, termasuk preview SO dengan siklus baru.
- Perubahan master menaikkan revision seluruh siklus sehingga snapshot lama ditandai historis. Penulisan master/import memakai named lock MySQL dan transaksi yang sama.

Migration `2026_10_31_000027_make_bom_a_reusable_master` memilih dataset BOM pada periode current terbaru sebagai master awal. Jika beberapa siklus memiliki bulan terbaru yang sama, siklus dengan ID terbesar dipilih. Dalam periode tersebut, versi ID terbaru dipilih per identitas; status nonaktif dipertahankan. Seluruh baris dan nilai bulanan lama tetap ada. Dataset lama tidak digabungkan antarbulan/siklus agar material yang telah dihapus tidak muncul kembali.

Jalankan `php artisan migrate` setelah memperbarui source. Rollback migration menghapus penanda master/revision, tetapi tidak mengubah master baru menjadi data bulanan; field periode/siklus tetap nullable untuk mempertahankan record baru.

## Pemeriksaan

`php scripts/check-bom-master.php` membangun schema dan fixture hanya pada SQLite `:memory:` serta direktori sementara privat. Pemeriksaan mencakup konversi data lama, banyak material per FG, material bersama, destination berbeda, LOCAL/IMPORT, beberapa bulan dan siklus, Forecast Marketing, referensi tidak valid, revisi/nonaktifkan manual, preview kedaluwarsa, rollback commit, snapshot historis, dan render halaman. Named lock MySQL diganti callback langsung pada pemeriksaan SQLite; pengujian konkurensi MySQL penuh tidak termasuk.
