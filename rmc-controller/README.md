# RMC Control — Laravel 12 + MySQL

Aplikasi internal Raw Material Control System berbasis Laravel 12, PHP 8.3+, MySQL, Blade, Bootstrap 5.3, dan aset CSS/JavaScript lokal tanpa npm atau Vite. Implementasi berada pada folder ini: `rmc-controller/` di dalam workspace induk.

## Fitur yang terhubung

- Login/logout, pembatasan percobaan login, akun aktif/nonaktif, pengguna, role, dan permission. RBAC internal memakai tabel relasional; tidak ada Spatie atau sistem izin kedua.
- Satu tabel `bom_master` berisi 20 kolom BOM, termasuk FG, material, SOURCE, supplier, dan USE; import tanpa periode, input manual berversi, preview revisi/nonaktifkan, dan export.
- BOM Conversion: 20 kolom BOM diikuti kebutuhan material per bulan forecast, dihitung dari total qty SO per FG/bulan × USE, dengan filter dan export Excel.
- SO dan master BOM: template sesuai jenis sumber, upload Excel, pemeriksaan header, preview, kesalahan per baris, perbandingan revisi, konfirmasi commit, riwayat, reprocess, file asli, dan export seluruh kolom sumber.
- Calculation Local: kebutuhan material LOCAL, input stok/PO dan hari kerja, perhitungan bulanan, saran SNP, serta export Excel. Panduan: [Calculation Local](docs/calculation-local.md).
- Planning cycle independen, periode `YYYY-MM-01`, lanjut berurutan, revisi sebagian rentang bulan, dan siklus baru.
- Pemeriksaan integrasi terisolasi tersedia melalui `php scripts/check-bom-master.php` (SQLite di memori, tanpa mengubah database operasional). Tidak memerlukan PHPUnit/Pest.

Dokumentasi lengkap: [arsitektur dan diagram](docs/architecture.md), [seluruh migration](docs/migrations.md), [daftar file](docs/FILES.md), dan [hasil pemeriksaan manual](docs/manual-checks.md). Lihat juga [screenshot dashboard](docs/screenshots/dashboard-desktop.png) dan [tampilan tablet](docs/screenshots/dashboard-tablet.png).

Panduan lokasi form, komponen, dan proses data: [struktur Blade](docs/struktur-blade.md).

## Kebutuhan lingkungan

- PHP >= 8.3 dengan bcmath, PDO MySQL, mbstring, intl, ctype, curl, dom, fileinfo, gd, iconv, libxml, SimpleXML, xml, xmlreader, xmlwriter, zip, zlib.
- MySQL 8+ dengan InnoDB dan utf8mb4; Composer 2.
- Node.js/npm tidak diperlukan untuk instalasi atau menjalankan aplikasi. Node.js hanya opsional untuk formatter development.
- Browser modern; JavaScript aktif untuk modal konfirmasi, sidebar tablet, dan penguncian upload.
- PhpSpreadsheet `~5.0` sebagai engine XLS/XLSX, tanpa dependency framework Excel tambahan. Versi terkunci dalam composer.lock.
- Bootstrap 5.3.8 (bundle JavaScript sudah menyertakan Popper) dan Bootstrap Icons 1.13.1 disertakan di `public/assets/vendor`, termasuk font dan lisensi.

Persyaratan PhpSpreadsheet diverifikasi dari [manifest resmi](https://github.com/PHPOffice/PhpSpreadsheet/blob/master/composer.json). Pembatasan permission dan akses Admin memakai Gate melalui middleware bawaan `can`, mengikuti [dokumentasi Laravel 12](https://laravel.com/docs/12.x/authorization#via-middleware). Composer memeriksa kompatibilitas dengan platform lokal.

## Instalasi

Jalankan perintah dari direktori yang berisi `artisan`, bukan workspace induk.

```powershell
cd C:\laragon\www\rmc-controller\rmc-controller
composer install
Copy-Item .env.example .env
php artisan key:generate
```

Sesuaikan .env menggunakan kredensial MySQL lokal:

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=rmc-controller
DB_USERNAME=root
DB_PASSWORD=
APP_TIMEZONE=Asia/Jakarta
```

Nama database wajib tepat `rmc-controller`. Jalankan SQL berikut di MySQL:

```sql
CREATE DATABASE `rmc-controller`
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Atau gunakan helper idempoten yang hanya membuat database tersebut:

```powershell
php scripts/create-database.php
php artisan migrate --seed
php artisan rmc:upgrade-bom-details
php artisan rmc:admin
php scripts/publish-assets.php
php artisan serve --host=127.0.0.1 --port=8000 --no-reload
```

Buka http://127.0.0.1:8000. Jalankan MySQL dari Laragon terlebih dahulu. Untuk menjalankan aplikasi beserta penyalinan aset terbaru, gunakan `composer run dev`. Setelah mengedit `resources/css/app.css` atau `resources/js/app.js`, jalankan `php scripts/publish-assets.php`, lalu muat ulang browser. Perintah PHP ini memakai file lokal dan tidak memerlukan internet, Node.js, npm, atau Vite.

Untuk Laragon/Apache, DocumentRoot harus menunjuk **folder aplikasi ini/public**. Jangan menjadikan workspace induk, folder aplikasi, atau storage sebagai document root.

ZIP baru yang dibuat dengan `php scripts/package.php` menyertakan vendor dan public/assets, sehingga pemasangan Composer bisa dilewati bila versi PHP dan semua ekstensi cocok. ZIP lama perlu dibuat ulang untuk menyertakan perubahan aset lokal ini. `composer install` tetap tersedia untuk memulihkan dependency dari lockfile. ZIP tidak berisi .env, password, APP_KEY, database, session, hasil upload pengguna, ataupun log.

## Akun awal dan seeder

Seeder membuat role **Admin**, **Staff RMC**, **Viewer**, permission untuk modul aktif. Tidak ada seeder data operasional palsu.

Pilihan akun awal:

1. Jalankan `php artisan rmc:admin`. Perintah meminta email, nama, dan password melalui input rahasia, termasuk konfirmasi. Minimal 12 karakter dengan huruf besar/kecil dan angka.
2. Atau isi `RMC_ADMIN_NAME`, `RMC_ADMIN_EMAIL`, `RMC_ADMIN_PASSWORD` secara pribadi di .env sebelum `php artisan db:seed`. Password minimal 12 karakter; tidak ada password produksi yang di-hardcode.

Seeder tidak mengganti password akun yang sudah ada. Gunakan perintah interaktif untuk reset. Role sistem tidak dapat diganti namanya; permission Admin dan minimal satu Admin aktif dipertahankan. Seeder tidak menimpa pengaturan permission yang sudah sengaja diubah.

Pada checkout lokal yang dikerjakan, admin `admin@rmc.local` telah dibuat dengan password acak yang hanya disimpan pada `RMC_ADMIN_PASSWORD` di .env. Baca secara lokal atau reset melalui perintah interaktif. Rahasia tersebut tidak masuk ZIP.

Helper opsional `php scripts/configure-local.php` mengatur lingkungan Laragon lokal dan membuat password acak jika belum tersedia. Helper ini untuk development lokal; konfigurasi server lain dilakukan lewat .env.example.

## Mengelola planning cycle

Di **Planning cycle**, pengguna dengan izin `planning.manage` dapat mengedit nama, status, bulan awal, dan bulan akhir. Rentang maksimal 120 bulan. Bulan yang masih menyimpan SO atau riwayat revisi harus tetap tercakup; bulan kosong dapat ditambah atau dipangkas. Perubahan meningkatkan revision siklus sehingga preview SO sebelumnya harus dibuat ulang.

Tombol **Hapus** hanya tersedia untuk Admin aktif pada daftar dan detail siklus, dengan dialog konfirmasi. Hapus seluruh SO aktif di **Data SO** lebih dahulu; qty nol tetap termasuk SO aktif. Penghapusan siklus membersihkan periode dan arsip SO operasionalnya, sementara batch impor, nilai sumber, file asli, serta audit tetap tersimpan dengan nama siklus lama. Batch SO dari siklus yang dihapus tidak dapat di-commit atau di-reprocess; unggah ulang file sumber ke siklus lain untuk memakainya lagi. Master BOM dan siklus lain tetap tersedia.

## Input SO manual

Buka **Sales order → Input SO**, lalu pilih **Input manual** atau **Import Excel**. Untuk input manual, klik **Input manual** atau **Tambah SO** pada Data SO untuk mengisi SO seperti form Master BOM. Pilih planning cycle aktif, isi tujuh kolom identitas (Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., Erp No), lalu isi qty pada bulan forecast dalam siklus. Customer Code, Customer Name, dan Erp No wajib diisi; Erp No harus cocok persis dengan PART NO FG ERP pada BOM aktif.

Isi sedikitnya satu bulan. Kolom kosong berarti belum ada data, sedangkan 0 disimpan sebagai qty nol. Qty menerima titik atau koma desimal, tanpa pemisah ribuan, maksimal enam desimal. Form hanya menampilkan bulan sampai akhir planning cycle. Klik **Periksa & preview**, tinjau identitas dan qty, lalu **Konfirmasi & simpan**. Preview berlaku 30 menit dan diperiksa kembali saat disimpan.

Tombol **Edit** pada Data SO menggabungkan bulan aktif dari seluruh versi identitas tersebut, termasuk data hasil impor Excel. Edit memperbarui satu identitas SO untuk seluruh bulan yang dimilikinya dan boleh menambahkan qty pada bulan lain dalam siklus. Qty bulan yang sudah ada wajib tetap diisi; versi sebelumnya tetap menjadi riwayat. Identitas SO lain tidak ikut diubah. Identitas yang sama dalam satu siklus ditolak saat tambah; gunakan Edit untuk melengkapinya.

Admin dan Staff RMC dengan izin `import.manage` bisa menambah dan mengedit, sedangkan hapus tetap hanya Admin. Penyimpanan manual dicatat sebagai sumber SO beserta audit, langsung tercermin pada BOM Conversion, dan membatalkan preview lama pada siklus yang sama. Impor Excel tersedia melalui pilihan **Import Excel** pada menu **Input SO**; revisi Excel tetap mengganti seluruh dataset SO pada bulan terpilih, termasuk SO yang sebelumnya diisi manual.

Blade form berada langsung di `resources/views/sales-orders/create.blade.php` dan `edit.blade.php`; preview di `preview.blade.php`. Validasi berada di `app/Http/Requests/SalesOrderRequest.php`, sedangkan penyimpanan versi manual berada di `app/Services/SalesOrderManualService.php`.

## Akumulasi Material

Buka **Sales order → Akumulasi Material** untuk melihat total kebutuhan per PART NO ERP dan bulan dari seluruh FG. Baris dengan PART NO ERP, SOURCE, dan UNIT yang sama dijumlahkan. LOCAL/IMPORT dan satuan yang berbeda tetap dipisahkan. Filter siklus, bulan, SOURCE, pencarian material, pagination, dan export Excel mengikuti data SO aktif dan BOM terbaru. Jumlah dihitung sebelum pagination sehingga kontribusi dari seluruh halaman ikut masuk.

## Master Unit

Buka **Master data → Unit** untuk menambah atau mengedit kode, nama, dan status satuan. Admin dan Staff RMC memakai izin `master.manage`; Viewer dapat melihat daftar dengan izin `master.view`. Hapus hanya tersedia bagi Admin untuk unit yang belum dipakai BOM maupun riwayatnya. Kode unit yang sudah dipakai tidak dapat diganti; unit yang masih dipakai BOM aktif tidak dapat dinonaktifkan.

Dropdown **UNIT** pada tambah/edit BOM memakai unit aktif. Kolom UNIT berada setelah RASIO NG pada tabel, detail, preview, template, export BOM, dan BOM Conversion. UNIT opsional agar BOM lama tetap dapat dibaca. Import dengan kolom UNIT memeriksa kode pada Master Unit; file lama tanpa kolom UNIT mempertahankan unit identitas BOM yang sudah ada. Kolom UNIT kosong pada file baru berarti mengosongkan unit.

Jalankan `php artisan migrate` lalu `php artisan db:seed --class=UnitSeeder` pada instalasi yang sudah ada. Seeder menyediakan PCS, KG, M, L, dan SET tanpa menimpa perubahan unit yang sudah ada. BOM lama tidak diberi unit secara otomatis.

## Tampilan Data SO

Buka **Sales order → Data SO** untuk melihat SO yang sudah dikonfirmasi. Tabel berisi 7 kolom identitas sumber diikuti qty setiap bulan forecast, dengan filter siklus, bulan, pencarian, pagination, dan export Excel seluruh hasil. Admin, Staff RMC, dan Viewer dapat membukanya sesuai izin `import.view`.

Satu identitas SO (customer code, destination, ERP FG, part no, dan model code) tampil satu kali; bulan dari beberapa impor digabungkan dan hanya kuantitas aktif yang digunakan. Revisi sebagian bulan langsung tercermin tanpa menghitung ulang versi lama. Nama customer/model mengikuti baris aktif terbaru pada periode yang ditampilkan. Nilai 0 tetap nol, sedangkan tanda — berarti bulan tersebut belum memiliki data.

Jumlah **Bulan forecast**, pilihan bulan, kolom tabel, dan export pada Data SO serta BOM Conversion mengikuti seluruh periode planning cycle. Menghapus SO tidak mengurangi jumlah bulan rencana. Ubah rentang atau hapus planning cycle untuk mengatur periode yang ditampilkan.

Tombol **Hapus** pada Data SO hanya tersedia untuk Admin aktif dan dilindungi izin yang sama di backend. Penghapusan mengikuti filter bulan: satu bulan menghapus qty pada bulan tersebut, sedangkan semua bulan menghapus qty aktif identitas SO itu dalam siklus terpilih. Dialog konfirmasi menyebut periode dan siklus. Identitas SO di siklus lain, riwayat revisi, sumber impor, serta audit tetap tersimpan. Penghapusan langsung tercermin pada BOM Conversion dan membatalkan preview SO lama untuk siklus yang sama.

Blade halaman berada di `resources/views/sales-orders/index.blade.php`, controller di `app/Http/Controllers/SalesOrderController.php`, query/penyusunan data di `app/Services/SalesOrderDataService.php`, dan penghapusan di `app/Services/SalesOrderManagementService.php`.

## Penggunaan master BOM dan SO

1. Import **master BOM terlebih dahulu** melalui Master data → Import BOM. Tidak perlu planning cycle, bulan, forecast, atau kebutuhan material bulanan.
2. Gunakan 17 header identitas BOM pada template. Setiap relasi FG–material–SOURCE–supplier memiliki USE sendiri; satu FG boleh mempunyai banyak material. Seluruh nilai disimpan langsung pada baris BOM; tidak ada master FG, material, atau supplier terpisah.
3. Preview menampilkan validasi dan perubahan atribut. Commit menambah atau memperbarui identitas yang ada. Relasi yang tidak ada di file tetap tersimpan; gunakan nonaktifkan pada master BOM untuk menghentikannya.
4. Import SO dengan memilih **bulan forecast terlebih dahulu**, lalu siklus dan mode. Untuk satu bulan cukup pilih bulan forecast; bulan akhir mengikuti bulan yang sama. Bulan akhir lain dapat dipilih untuk rentang beberapa bulan. Matching tepat memakai `SO.Erp No = BOM.PART NO FG ERP`. FG harus mempunyai master BOM aktif; SO membaca ERP FG langsung dari baris BOM aktif. Customer Code dan Customer Name langsung mengikuti data sumber SO; tidak ada master customer terpisah.
5. Kebutuhan seluruh material FG dihitung sebagai **jumlah qty SO FG/bulan × USE setiap relasi BOM**, kemudian dijumlahkan per material dan SOURCE.
6. Setelah konfirmasi SO, buka **Sales order → BOM Conversion** atau tombol **Lihat BOM Conversion** pada detail batch. Tabel dan export Excel memakai 17 kolom BOM, lalu satu kolom hasil per bulan seperti Oct-26 sampai Feb-27. Setiap relasi BOM muncul sekali; qty SO dari ERP FG yang sama dijumlahkan per bulan sebelum dikalikan USE. Hasil mengikuti SO aktif serta master BOM terbaru.

Gunakan worksheet pertama dengan header pada baris 1. SO memiliki tepat 7 kolom identitas: Customer Code, Customer Name, Destination, Model Name, Model Code, PART NO., dan Erp No. Template menambahkan kolom qty setelah Erp No untuk setiap bulan forecast yang dipilih. File wajib memuat qty untuk bulan tersebut. FG yang sama boleh muncul pada destination berbeda; kuantitasnya dijumlahkan untuk kebutuhan material.

SO hanya memproses kolom bulan dalam rentang forecast yang dipilih, termasuk bulan akhirnya. Jika bulan akhir Februari 2027 sementara Excel memuat data hingga April 2027, kolom Maret dan April diabaikan dalam preview, validasi kuantitas, penyimpanan SO bulanan, dan BOM Conversion. Kolom bulan sebelum awal forecast juga diabaikan. Sel kosong, formula bermasalah, dan header duplikat pada bulan di luar rentang tidak menghambat impor; bulan terpilih tetap wajib lengkap dan valid. File asli serta seluruh nilai sumber tetap tersimpan untuk audit dan export sumber.

Master BOM berlaku lintas bulan dan siklus hingga direvisi atau dinonaktifkan. Kolom bulan/FORECAST dari workbook BOM lama diabaikan dalam pembentukan master, tetapi seluruh nilai sumber tetap disimpan untuk audit dan export. Form manual menerima 17 kolom yang sama dengan template, dalam urutan yang sama. Nonaktifkan baris BOM untuk menghentikan pemakaiannya; import baru yang dikonfirmasi membentuk versi aktif baru.

Bulan SO dapat berupa `Nov-28`, `November 2028`, `Okt-28`, `2028-11`, atau tanggal Excel yang ditampilkan sebagai bulan. Dua digit tahun diartikan 2000–2099. Angka wajib valid dan tidak negatif; sel kosong bukan nol. Pada SNP, USE, dan RASIO NG BOM, koma atau titik diterima sebagai tanda desimal tanpa pemisah ribuan: `2,344` disimpan sebagai `2.344000`. Nilai dengan pemisah campuran ditolak. Kode dicocokkan persis setelah trim, termasuk kapitalisasi dan leading zero.

## Tambah/perbarui SO dari Excel

Untuk siklus yang sudah ada, **Input SO → Import Excel** otomatis memilih mode **Tambah/perbarui SO** dan siklus aktif terbaru. Siklus dari halaman Data SO tetap dipertahankan. Tentukan rentang bulan pada file, unggah, tinjau dampaknya, lalu konfirmasi.

Setiap identitas SO memiliki qty per bulan sendiri. Impor SO dengan rentang bulan yang berbeda mempertahankan qty SO lain. Rentang siklus otomatis mengikuti gabungan periode, maksimal 120 bulan. Data SO dan export menampilkan seluruh bulan siklus, dengan bulan tanpa qty tetap kosong.

Pada mode ini, SO yang tidak ada di file tetap tersimpan. Untuk identitas SO yang sudah ada, hanya bulan dengan angka yang diperbarui; sel kosong dilewati dan 0 disimpan sebagai nol. Pembaruan mengganti qty bulan tersebut, tanpa menjumlahkan versi lama. Identitas SO menggunakan customer code, destination, Erp No, PART NO., dan model code. Preview menampilkan total sebelum/sesudah dengan memperhitungkan SO lain yang dipertahankan.

**Revisi seluruh SO pada bulan terpilih** tetap tersedia untuk penggantian seluruh dataset secara sengaja; SO yang tidak ada di file tidak lagi aktif pada bulan tersebut. **Lanjut periode baru** tetap tersedia untuk penambahan bulan berurutan. File duplikat memerlukan izin eksplisit. Reprocess batch Tambah/perbarui SO mempertahankan perilaku penambahan/perubahan per identitas dan bulan. Reprocess batch siklus baru atau lanjut yang sudah dikonfirmasi juga memakai Tambah/perbarui SO; hanya batch Revisi seluruh SO yang tetap mengganti seluruh dataset.

Lihat [aturan tambah/perbarui SO](docs/so-import.md).

## Aturan periode, revisi, dan versi master

- **Tambah/perbarui SO:** tambah identitas baru atau ganti qty identitas yang sama hanya pada bulan yang diisi; SO/bulan lain tetap tersimpan dan rentang siklus otomatis melebar.
- **SO siklus baru:** periode dan versi SO tersendiri.
- **Lanjut SO:** menambah bulan berurutan untuk jenis sumber tersebut.
- **Revisi SO:** mengganti seluruh dataset jenis sumber pada bulan terpilih, termasuk mengeluarkan identitas yang tidak lagi ada di file. Versi sebelumnya diarsipkan dengan `superseded_at`.
- **BOM:** tidak memiliki coverage bulanan. Import memperbarui identitas FG–material–SOURCE–supplier; input manual merevisi satu relasi. Perubahan supplier/SOURCE pada file membentuk identitas lain, sehingga relasi lama perlu dinonaktifkan bila sudah tidak dipakai.
- Revisi/nonaktifkan BOM memengaruhi perhitungan aktif semua siklus. Preview lama harus dibuat ulang.
- Preview SO dan BOM mencatat revision master. Jika master berubah sebelum commit, preview ditolak dan harus dibuat ulang, termasuk SO yang akan membuat siklus baru.
- Reprocess membuat preview baru; BOM lama diproses sebagai master tetap. Tidak ada commit otomatis.

Migration langsung membuat satu tabel `bom_master`; revision perubahan diambil dari audit sehingga tidak memerlukan tabel state tambahan. Lihat [rincian master BOM](docs/bom-master.md).

## Perhitungan

Matching memakai `SO.Erp No = BOM.PART NO FG ERP`. Qty SO aktif untuk seluruh customer/destination dijumlahkan per FG dan bulan, kemudian dikalikan USE setiap relasi BOM:

```text
Kebutuhan material per relasi BOM = total qty SO FG/bulan × USE
```

Hasil ditampilkan dan diekspor melalui BOM Conversion; tidak ada tabel hasil konversi tersendiri. SOURCE/supplier/FG yang berbeda tetap menjadi baris BOM terpisah. RASIO NG dan SNP disimpan sebagai atribut tanpa mengubah rumus. Perhitungan memakai BCMath dan presisi enam desimal. Bulan tanpa SO tetap kosong; kuantitas nol eksplisit tetap nol.

## Database sesuai lingkup saat ini

Modul aktif adalah SO, BOM, BOM Conversion, Akumulasi Material, dan Calculation Local. Data BOM disimpan dalam **satu tabel `bom_master`** dengan 17 kolom sumber: Div, CUSTOMER, MODEL NAME, MODEL CODE, PART NO FG, PART NO FG ERP, VALIDASI SO, SOURCE, SUPPLIER, STATUS, CATEGORY, PART NO ERP, PART NO OLD, SNP, USE, RASIO NG, dan UNIT.

ID, asal batch import, status aktif/versi, dan timestamps menjadi enam kolom teknis tambahan. Tidak ada tabel `customers`, `suppliers`, `part_fgs`, `materials`, `bom_items`, atau `bom_master_state`. Customer pada BOM tersimpan di `bom_master.customer`; kode/nama customer SO tersimpan langsung pada `sales_order_rows`. Periode, import, akun/role, dan audit tetap menjadi pendukung. Skema akhir memakai **18 migration dan 19 tabel termasuk `migrations`**, dengan dua tabel draft Calculation Local.

Instalasi pada database kosong:

```powershell
php artisan migrate --seed
php artisan rmc:upgrade-bom-details
```

Database lokal sudah dipindahkan: seluruh 11 baris BOM mempertahankan 16 nilai sumber, ID, versi, dan timestamps. SO mempertahankan data sumber dan kuantitasnya; matching memakai ERP FG langsung tanpa foreign key ke tabel FG. Hasil conversion pada seluruh siklus tetap sama. Skema ini dilanjutkan oleh dua migration Unit; ditambah satu migration Calculation Local, total 18 migration aktif.

`php scripts/backup-database.php` mencadangkan skema dan data MySQL ke `storage/app/private/backups`. Backup tidak disertakan dalam Git atau ZIP. Lihat [daftar migration](docs/migrations.md) untuk skema dan relasinya.

## Pengamanan dan batas operasional

Semua route bisnis memerlukan auth dan permission; halaman pengguna/role juga mewajibkan role Admin di backend. CSRF aktif, session diregenerasi saat login, dan password Laravel-hashed. Tombol Hapus pada daftar/detail BOM menghapus satu baris secara permanen dan hanya dapat digunakan Admin aktif, dengan konfirmasi dan pemeriksaan revision. Penghapusan memengaruhi BOM Conversion aktif; snapshot sebelum hapus dicatat pada audit, sedangkan sumber dan riwayat impor tetap tersimpan. Opsi nonaktifkan tetap tersedia untuk menghentikan pemakaian master. Audit tidak memiliki route hapus.

Input .xlsx/.xls dibatasi MIME, ekstensi, workbook type, ukuran upload (default 10 MB), baris (default 5000), kolom (200), serta ukuran XML terkompresi (100 MB setelah ekstraksi). Rentang siklus maksimal 120 bulan; jumlah kolom file tetap mengikuti batas 200. Import sinkron dengan batas tersebut; tidak ada tombol/progress queue yang belum terhubung.

Transaksi dan lock cycle menyerialisasi commit, preview memakai optimistic revision, dan lock MySQL `rmc_master_write` menjaga penulisan master lintas siklus. Export memakai tipe sel eksplisit untuk menghindari formula injection. Export sumber mempertahankan semua header/nilai, termasuk formula sebagai teks aman. Download file asli mengembalikan workbook unggahan asli.

Untuk produksi: APP_DEBUG=false, APP_ENV=production, APP_URL/HTTPS benar, SESSION_SECURE_COOKIE=true, kredensial DB terbatas, folder storage/bootstrap/cache writable, dan backup database serta storage/app/private bersama-sama. Password dari .env hanya untuk bootstrap; kosongkan setelah akun dibuat. Jalankan `php artisan config:cache`, `php artisan route:cache`, `php artisan view:cache` setelah konfigurasi final.

## Aset lokal tanpa npm

Ketiga layout (aplikasi, login, dan error 403) memuat `resources/views/layouts/assets.blade.php`. Bootstrap, font ikon, dan aset aplikasi dilayani langsung dari `public/assets`, sehingga tampilan tidak bergantung pada CDN atau Vite manifest. Source aplikasi tetap berada di `resources/css/app.css` dan `resources/js/app.js`; `php scripts/publish-assets.php` menyalinnya menjadi file siap pakai. Jalankan perintah ini setelah mengubah source, sebelum deploy, atau gunakan `composer run dev` untuk menyalinnya sebelum server dimulai. Helper packaging juga menjalankannya otomatis. File `public/assets/app.css` dan `public/assets/app.js` adalah hasil salinan; edit source di `resources`, lalu jalankan helper.

## Format kode

Kode memakai indentasi empat spasi. PHP dirapikan dengan Prettier PHP untuk pemenggalan baris, kemudian Laravel Pint untuk gaya Laravel. Blade memakai [Chisel](https://github.com/fortephp/chisel), sedangkan JavaScript, CSS, dan konfigurasi JSON memakai Prettier. Formatter hanya mencakup kode proyek; vendor, node_modules, storage, build, dan `.env` tidak ikut diformat.

Formatter berikut bersifat opsional dan memerlukan `npm install` setelah `composer install`. Abaikan langkah ini jika hanya ingin menjalankan aplikasi tanpa npm:

```powershell
npm.cmd run format
npm.cmd run format:check
```

Per bagian tersedia `format:php`, `format:views`, dan `format:assets`. `format:check` memeriksa gaya PHP melalui Pint serta format Blade/aset melalui Prettier tanpa mengubah kode. Setelah merapikan kode, jalankan `php scripts/check-bom-master.php` dan `php scripts/publish-assets.php` untuk memeriksa regresi serta menyalin aset terbaru.

## Pemeriksaan manual

Jalankan `php scripts/check-bom-master.php` untuk regresi master BOM/SO menggunakan database SQLite di memori. Lengkapi dengan pemeriksaan operator berikut:

- [ ] CRUD BOM Master, pencarian/filter/sort/pagination/export, Admin/Staff/Viewer.
- [ ] Header tetap SO (7) dan BOM (17), kolom tambahan, leading zero, dan header asli pada export.
- [ ] Import BOM tanpa periode; upload SO terkunci sebelum periode dipilih.
- [ ] Bulan SO lintas tahun; master BOM yang sama dipakai pada bulan/siklus berbeda.
- [ ] Bulan/header wajib hilang, duplikasi baris, angka kosong/invalid, SOURCE invalid, referensi nonaktif.
- [ ] Matching ERP, beberapa destination untuk FG sama, beberapa FG ke material sama, pemisahan LOCAL/IMPORT.
- [ ] RASIO NG tidak mengubah kebutuhan; perbedaan nilai kebutuhan Excel dilaporkan.
- [ ] Lanjut periode, revisi satu bulan tanpa kehilangan bulan lain, siklus baru independen.
- [ ] Gagal commit tidak menyisakan perubahan setengah jadi; preview kedaluwarsa tidak bisa commit.
- [ ] Seluruh halaman utama dan tablet; pagination pada dataset lebih dari satu halaman.
- [ ] `php artisan route:list --except-vendor`, `php artisan migrate:status`, syntax PHP dan Blade terkompilasi.

Hasil yang benar-benar dijalankan tercatat terpisah di [docs/manual-checks.md](docs/manual-checks.md). Workbook di [docs/samples](docs/samples) **semuanya DUMMY, bukan data perusahaan**. Untuk membuat ulang contoh: `php scripts/create-dummy-workbooks.php` (hanya menulis file, tidak mengisi database).

## Troubleshooting

- **404/403:** login dengan akun aktif; cek role/permission. Viewer tidak bisa membuka form tambah/import.
- **419:** muat ulang form, pastikan cookie/session tersimpan, APP_URL konsisten, dan folder storage writable. Jangan menonaktifkan CSRF.
- **Database tidak ditemukan:** jalankan helper create-database; nama database mengandung tanda minus dan membutuhkan backtick pada SQL.
- **Access denied DB:** sesuaikan DB_USERNAME/DB_PASSWORD; helper lokal tidak mengubah server MySQL atau user database.
- **CSS/JavaScript tidak tampil:** jalankan `php scripts/publish-assets.php` dan pastikan folder `public/assets/vendor` lengkap, termasuk font ikon. Gunakan source terbaru yang sudah memuat layout aset lokal.
- **npm.ps1 diblokir saat memakai formatter opsional:** gunakan `npm.cmd`; npm tidak diperlukan untuk menjalankan aplikasi.
- **Package JSON invalid/BOM pada tooling opsional:** simpan file UTF-8 tanpa BOM.
- **Upload gagal/413:** sesuaikan upload_max_filesize, post_max_size, memory_limit PHP, serta RMC_UPLOAD_MAX_KB. Restart server PHP setelah mengubah php.ini.
- **Header bulan hilang:** pastikan rentang terpilih ada di file; BOM master tidak memerlukan header bulan. Header harus berada pada baris pertama worksheet pertama.
- **Data berubah sejak preview:** gunakan Reprocess atau buat preview baru.
- **Gagal lock:** tunggu proses commit pengguna lain selesai lalu ulangi.
- **MySQL max_allowed_packet/memory:** pecah sumber mengikuti horizon dan batas import; backup sebelum revisi operasional.
- **Office interop PowerShell rusak:** ini tidak memengaruhi aplikasi. Excel tidak diperlukan server-side; pembacaan/penulisan XLSX memakai PhpSpreadsheet.

## Distribusi

`php scripts/package.php` membuat `RMC-Control-Laravel12.zip` di workspace induk. Script menyertakan source, dependency PHP, aset produksi, dokumentasi, dan workbook DUMMY SO/BOM; mengecualikan rahasia dan runtime. Diagram relasi, uraian migration/index/FK, daftar model/controller/request/service, daftar seluruh file, dan hasil pemeriksaan tersedia di folder docs.

