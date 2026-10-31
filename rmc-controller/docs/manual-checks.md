# Catatan pemeriksaan manual

## Pemeriksaan master BOM tetap — 31 Oktober 2026

### Format BOM Conversion: 16 kolom BOM dan hasil bulanan

Tabel dan export memakai urutan header BOM yang diminta pengguna, langsung diikuti satu kolom kebutuhan material per bulan forecast. Baris SO dengan FG yang sama, termasuk destination dan batch revisi berbeda, dijumlahkan per bulan sebelum dikalikan USE. Satu relasi BOM ditampilkan sekali.

`php scripts/check-bom-master.php`: **133 pemeriksaan lulus** pada SQLite di memori dan storage sementara privat. Pemeriksaan mencakup urutan header tabel/export, horizon Oct-26 sampai Feb-27, satu baris per relasi BOM, agregasi destination dan revisi sebagian bulan, presisi pecahan kecil, nol eksplisit/bulan kosong, supplier berbeda, filter dan permission. Pemeriksaan tidak mengubah data SO/BOM operasional.

### Implementasi awal BOM Conversion

Menu baru berada di **Sales order → BOM Conversion**, dengan tautan siklus dari detail batch SO setelah commit. Tabel menggabungkan identitas SO dan seluruh material BOM aktif berdasarkan ERP FG, lalu menampilkan qty SO serta qty SO × USE per bulan forecast. Filter meliputi siklus, bulan, SOURCE, dan pencarian; export mencakup seluruh 7 identitas SO, 16 atribut BOM, dan hasil bulan terpilih.

- `php scripts/check-bom-master.php`: **127 pemeriksaan lulus** pada SQLite `:memory:` dan storage sementara privat. Termasuk banyak material per FG, destination dan material bersama, kedua SOURCE, USE desimal, nol eksplisit, bulan kosong, batas siklus, revisi SO sebagian bulan, pembaruan/nonaktifkan BOM, batch yang belum commit, filter, render/sidebar, export dengan tipe sel yang benar, dan permission halaman/export.
- Empat request halaman konversi pada MySQL lokal (tanpa filter, LOCAL, IMPORT, pencarian FG) merespons 200. Pemeriksaan MySQL hanya membaca data operasional.
- Tidak ada tabel baru atau perubahan data SO/BOM operasional dari pemeriksaan fitur ini.
- `npm.cmd run build`, `php artisan view:cache`, syntax PHP, dan `git diff --check` berhasil. Simulasi JavaScript memastikan pergantian siklus menghapus filter bulan/nomor halaman lama dan mempertahankan SOURCE serta pencarian.

### Dukungan desimal koma pada BOM

SNP, USE, dan RASIO NG pada import/input manual BOM menerima koma atau titik sebagai tanda desimal, tanpa pemisah ribuan. Contoh 2,344 → 2.344000 dan 1,05 → 1.050000. Field opsional berisi spasi nonbreaking dinormalisasi menjadi kosong. Format angka SO tetap mengikuti aturan sebelumnya.

`php scripts/check-bom-master.php`: **95 pemeriksaan lulus**, termasuk angka koma/titik, presisi, batas nilai, pemisah campuran yang ditolak, input manual, import Excel, dan normalisasi HTTP. Seluruh pemeriksaan regresi tetap memakai SQLite di memori. Data operasional pengguna disimpan melalui batch import aplikasi dan source workbook privat, tanpa ditambahkan ke source code.



### Pembaruan SO menjadi 7 kolom dan bulan forecast

Input SO memakai tepat Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., Erp No. Bulan forecast dipilih sebelum upload; bulan akhir otomatis mengikuti bulan awal untuk satu bulan, dengan rentang beberapa bulan tetap tersedia. Template menambahkan qty tiap bulan setelah Erp No. Preview revisi menjumlahkan identitas lama yang sebelumnya dibedakan oleh kolom status/IMPORT.

- `php scripts/check-bom-master.php`: **78 pemeriksaan lulus**, termasuk 7 identitas SO, pemilihan bulan wajib, default satu bulan, header qty wajib sesuai bulan, template lintas tahun, dan kompatibilitas revisi lama.
- Pemeriksaan JavaScript dengan kontrol form simulasi lulus untuk upload terkunci, pergantian bulan, akhir bulan otomatis, rentang khusus, pilihan siklus, dan alur Forecast yang sudah ada.
- `npm.cmd run build` dan `php artisan view:cache` berhasil; syntax PHP yang berubah dan `git diff --check` lulus.
- Halaman SO dan Forecast berhasil dirender pada MySQL lokal; template satu bulan diverifikasi berisi 7 identitas + Jan-27. Data operasional tidak diubah oleh pemeriksaan ini.



### Pembaruan input BOM menjadi 16 kolom

Input manual, template, daftar BOM, dan export mengikuti persis urutan Div sampai RASIO NG yang diminta pengguna. FG, material, dan supplier dapat dibuat langsung dari form BOM. Kolom NO/UNIT tidak menjadi input master baru; satuan lama dipertahankan sebagai metadata internal.

`php scripts/check-bom-master.php`: **64 pemeriksaan lulus**, termasuk urutan 16 field pada HTML, payload form tanpa ID master/unit, import Excel tanpa unit, pembuatan referensi manual, penyimpanan atribut, pemeliharaan satuan lama, template/export 16 kolom, dan tipe numerik USE. Pemeriksaan memakai SQLite di memori dan tidak mengubah database operasional.



Perubahan BOM sebagai master lintas bulan/siklus telah diterapkan melalui migration `2026_10_31_000027` pada MySQL lokal. Seluruh 28 migration berstatus Ran. Saat konversi, database lokal belum berisi BOM, SO, atau snapshot operasional.

- `php scripts/check-bom-master.php`: **54 pemeriksaan integrasi lulus** pada SQLite `:memory:` dan direktori sementara. Mencakup pemilihan dataset lama, FG dengan banyak material, material bersama, destination, SOURCE, lintas bulan/siklus, lanjut/revisi SO, Forecast Marketing, master invalid, revisi/nonaktifkan manual, preview kedaluwarsa, rollback commit, snapshot, template/export, dan render halaman.
- Tujuh halaman aplikasi berhasil dirender dengan database MySQL lokal dan pengguna aktif: daftar/form BOM, import/riwayat BOM, import SO, dashboard, dan laporan.
- Syntax PHP pada file yang berubah dan `git diff --check` lulus.
- Pemeriksaan SQLite mengganti named lock dengan callback langsung. Hasil ini tidak menyatakan bahwa konkurensi MySQL telah diuji.

Catatan pemeriksaan 29 Oktober berikut adalah arsip sebelum BOM diubah menjadi master tetap; aturan BOM bulanan di dalamnya sudah digantikan oleh [alur baru](bom-master.md).



Tanggal: **29 Oktober 2026**, Asia/Jakarta. Tidak memakai tests/, PHPUnit, Pest, atau automated test suite. Pemeriksaan dilakukan melalui terminal, request HTTP, Chrome headless lokal, MySQL lokal, dan Microsoft Excel.

Lingkungan: PHP 8.3.30; Laravel 12.70.2; MySQL 8.4.3; PhpSpreadsheet 5.10.0; Vite 6.4.5; Node 24.11.1. Database yang diperiksa: **rmc-controller**. Seluruh 28 tabel (termasuk repository migrations Laravel) menggunakan InnoDB.

## Perintah dan hasil

| Pemeriksaan | Hasil aktual |
| --- | --- |
| Syntax source PHP | 148 file PHP pada pemeriksaan awal lolos; pemeriksaan akhir dicatat di akhir dokumen |
| php artisan route:list --except-vendor | 115 route aplikasi terdaftar |
| php artisan migrate --seed --force | Berhasil dari database lokal kosong; 27 migration terpisah |
| php artisan migrate:status | Seluruh 27 berstatus Ran |
| php artisan view:cache | Berhasil |
| PHP lint hasil kompilasi Blade | 222 file pada pemeriksaan setelah render, 0 kegagalan |
| npm.cmd run build | Berhasil; CSS, JS, font ikon dan manifest produksi terbentuk |
| Composer compatibility/dependency audit saat pemasangan | Dependency terpasang; tidak ada vulnerability advisory yang dilaporkan Composer |
| npm dependency audit saat pemasangan | 0 vulnerabilities |
| Login browser/HTTP | GET login 200, POST login berhasil menuju dashboard 200 |
| Halaman dengan data DUMMY pada transaksi sementara | 36 halaman/detail/edit utama merespons 200, termasuk SO/BOM/forecast preview, calculation, input, laporan, master, users, roles |
| Browser desktop/tablet | Dashboard diperiksa pada 1440 px dan 820 px; tidak ada overflow dokumen pada 820 px |
| Penguncian upload | Input file disabled sebelum cycle/periode lengkap, enabled setelah rentang valid |
| Upload browser sampai preview | Workbook DUMMY SO berhasil diunggah; halaman batch #9 tampil, commit tersedia, tidak ada alert error |
| Export sumber | Seluruh 16 header contoh SO, termasuk bulan tambahan dan CATATAN DUMMY, sama persis setelah XLSX dibaca kembali |
| Export aman | Sel =1+1 memiliki tipe sel string, tidak dievaluasi sebagai formula |

Kesalahan encoding package.json dan satu kesalahan Blade preview ditemukan saat pemeriksaan dan telah diperbaiki. Syntax source saja tidak cukup untuk memvalidasi Blade; hasil kompilasinya juga diperiksa dengan PHP lint.

## CRUD dan hak akses

CRUD keenam master diperiksa lewat request Laravel kernel ke route asli dalam transaksi MySQL. POST customers/units/suppliers/warehouses/part_fgs/materials masing-masing 302 dan record tersimpan. PUT masing-masing 302 dan is_active berubah menjadi 0. Transaksi kemudian di-rollback.

Read/show/edit keenam master juga merespons 200 dengan data DUMMY. Pencarian/filter/sort/pagination tersedia pada backend dan form; dataset besar lintas beberapa halaman belum diuji interaktif penuh.

| Role | GET master | GET tambah master | GET import SO | GET calculation | GET users / roles | POST master |
| --- | --- | --- | --- | --- | --- | --- |
| Admin | 200 | 200 | 200 | 200 | 200 | Berhasil dengan CSRF valid |
| Staff RMC | 200 | 200 | 200 | 200 | 403 | Permission manage tersedia |
| Viewer | 200 | 403 | 403 | 200 | 403 | 403 |

Percobaan POST tanpa CSRF valid menghasilkan 419, lalu pemeriksaan POST dilakukan ulang dengan token sesi valid. Tidak ada CSRF bypass yang ditambahkan.

## Import, revisi, dan transaksi

Workbook DUMMY memiliki bulan Nov-28, Dec-28, Jan-29, Feb-29. Rentang yang dipilih Nov 2028–Jan 2029, di luar Oktober 2026–Maret 2027 dan melewati pergantian tahun.

| Skenario | Hasil aktual |
| --- | --- |
| Preview SO | 3 baris valid, 0 gagal; Feb-29 dilaporkan sebagai kolom tidak diproses |
| Preview BOM | 3 baris valid, 0 gagal; kedua kelompok bulan dibaca dinamis |
| SO dengan FG sama, destination berbeda | Kedua baris dipertahankan dan dijumlahkan untuk demand FG |
| Commit SO melalui route POST | 302, batch committed |
| Commit SO/BOM via service | Data identitas dan detail bulan terbentuk dalam transaksi |
| Import duplikat/rentang lama mode lanjut | Ditolak: periode sudah ada, urutan salah, dan hash file duplikat dilaporkan |
| SOURCE invalid | Batch invalid, 1 baris gagal, pesan SOURCE harus LOCAL atau IMPORT |
| Header Jan-29 hilang | Batch invalid, pesan header bulan terpilih Jan-29 tidak ditemukan |
| Revisi SO Januari saja | Preview jumlah lama 250 → baru 320; batch lama partially_superseded; Nov/Dec tetap aktif |
| Forecast import | Preview dan commit berhasil memakai FG yang ada |
| Lanjut SO Februari | Berhasil; period siklus diperpanjang |
| BOM Februari belum tersedia | Error data BOM dan SO tanpa BOM ditampilkan; tidak dianggap lengkap |
| Preview/simpan Calculation melalui POST | Preview 200, token tersedia, commit 302 dan input tersimpan |
| Forecast manual preview/commit melalui POST | 200/302, record baru berversi tersimpan |
| BOM manual revisi melalui POST | 200/302, baris lama nonaktif, versi baru tersimpan; batch lama partially_superseded |

Untuk memeriksa kegagalan di tengah commit, preview revisi BOM dibuat valid dengan izin file duplikat eksplisit. Supplier IMPORT dibuat nonaktif **di dalam transaksi pemeriksaan**, setelah preview, tanpa revision aplikasi untuk mensimulasikan perubahan database eksternal. Commit gagal pada baris BOM ketiga setelah dua baris sebelumnya diproses. Hasil: kuantitas aktif sebelum/sesudah tetap **9/9**, item dari batch gagal **0**, batch semula tetap committed. Seluruh transaksi pemeriksaan kemudian di-rollback.

Setelah pemeriksaan transaksi: planning_cycles operasional **0**. Data master/kuantitas/input/snapshot DUMMY dari pemeriksaan terminal tidak ditinggalkan. Satu batch **preview browser DUMMY** #9 dengan file DUMMY tetap tersimpan sebagai riwayat pemeriksaan, tanpa commit atau pembentukan master operasional. File tersebut jelas berlabel DUMMY.

## Kebutuhan material dan roll-forward

Contoh SO: FG_A = 100+20 / 120+30 / 140+40; FG_B = 50 / 60 / 70.

BOM LOCAL: FG_A memakai material L dengan USE 2; FG_B memakai material L dengan USE 3. BOM IMPORT: FG_A memakai material I dengan USE 0,5. RASIO NG 0,25 disimpan dan tidak dikalikan.

| Bulan | LOCAL = FG_A × 2 + FG_B × 3 | IMPORT = FG_A × 0,5 |
| --- | ---: | ---: |
| Nov 2028 | 390 | 60 |
| Dec 2028 | 480 | 75 |
| Jan 2029 | 570 | 90 |

Nilai di atas cocok dengan keluaran MaterialRequirementService. Snapshot LOCAL berhasil berisi tiga item.

| Bulan | PO BEFORE | Asal | PO | ADD | TOTAL | WH1 | WH2 | Balance | Estimasi akhir |
| --- | ---: | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Nov 2028 | 300 | MANUAL | 400 | 20 | 420 | 100 | 50 | -240 | 180 |
| Dec 2028 | 420 | AUTO | 500 | 10 | 510 | 180 | 10 | -290 | 220 |
| Jan 2029 | 510 | AUTO | 600 | 0 | 600 | 220 | 0 | -350 | 250 |

Revisi Nov menjadi PO 450 + ADD 25 memperlihatkan PO BEFORE Dec berubah 420 → 475. PO BEFORE Jan tetap 510 karena TOTAL Dec tetap 510. Preview memuat seluruh tiga periode, lalu input disimpan dengan audit.

## Pembandingan Microsoft Excel

Workbook [DUMMY_FORMULA_EXCEL_VS_PHP.xlsx](samples/DUMMY_FORMULA_EXCEL_VS_PHP.xlsx) memuat tujuh rumus Excel serta hasil PHP berdampingan. Excel asli dijalankan tersembunyi, CalculateFullRebuild dipanggil, nilai sel dibandingkan, lalu workbook disimpan ulang dengan hasil cached Excel.

Interop PowerShell Office awalnya gagal karena type library Office. Otomasi native Excel melalui IDispatch kemudian berhasil. Hasil berikut benar-benar berasal dari Excel:

| Skenario DUMMY | Selisih absolut terbesar Excel vs PHP |
| --- | ---: |
| Nov 2028 | 6,91002810526697 × 10^-13 |
| Dec 2028 | 1,42854617024568 × 10^-11 |
| Jan 2029 | 5,29407628846457 × 10^-11 |
| Penyebut nol | 0 |
| Estimasi negatif | 2,99849034490762 × 10^-12 |

Seluruh selisih lebih kecil dari 0,00000001. Selisih kecil timbul karena BCMath 12 desimal dan representasi angka Excel. UI dua desimal cocok pada seluruh skenario ini. Contoh Nov: stock 150, balance -240, total 420, estimasi 180, use/day 18,571428571428, level 9,692307692307, persentase 30%.

## Masih perlu pemeriksaan dengan pengguna

- Workbook produksi, variasi layout/merged header, business mapping STATUS/UNIT, dan kuantitas asli perusahaan. Aplikasi saat ini mensyaratkan header baris 1 worksheet pertama.
- UAT penuh seluruh tombol/filter/sort/pagination dengan dataset perusahaan yang besar.
- Pemakaian serentak banyak pengguna, batas 5000 baris/200 kolom, performance profiling, backup/restore di server tujuan.
- Perangkat/browser lain dan alur koreksi lengkap oleh operator.
- Migrasi saldo lintas siklus tidak disediakan; siklus baru selalu meminta input awal tersendiri.
- Bulk import antrean tidak diimplementasikan; import sinkron dibatasi secara eksplisit.

Tidak ada klaim bahwa workbook produksi atau kapasitas maksimum telah lolos pemeriksaan.

## Pemeriksaan akhir dan artefak

- Syntax final: 151 source PHP, 0 kesalahan.
- Blade pada pemeriksaan akhir setelah cache dibangun ulang: 152 file terkompilasi, 0 kesalahan. Jumlah 222 sebelumnya mencakup variasi kompilasi yang terbentuk saat pemeriksaan halaman.
- composer validate berhasil; route cache dapat dibuat dan dibersihkan tanpa error.
- migrate:status tetap menunjukkan seluruh 27 migration Ran.
- ZIP diperiksa: .env.example, vendor/autoload.php, public/build/manifest.json dan README ada; tidak ada .env, auth.json, tests/, SQLite, log, session, atau upload pengguna.
- Database akhir tidak berisi cycle/customer/material/BOM/input operasional DUMMY; satu preview browser DUMMY tanpa commit tetap tersimpan sebagai riwayat.
- Screenshot aktual: [desktop](screenshots/dashboard-desktop.png), [tablet](screenshots/dashboard-tablet.png), [upload SO](screenshots/import-so.png), [preview import](screenshots/preview-import.png).

