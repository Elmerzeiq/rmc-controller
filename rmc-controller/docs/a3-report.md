# A3 Report

Menu **Perencanaan → A3 Report** menampilkan material SOURCE IMPORT dan LOCAL dari BOM aktif untuk bulan yang tersedia di Calculation Material. Pilih **SOURCE** untuk IMPORT, LOCAL, atau LOCAL & IMPORT. Tautan lama tanpa SOURCE tetap menampilkan IMPORT. Kolom `PART ERP`, deskripsi, `UNIT`, `SNP`, `PLAN PRODUCTION` (jumlah FG pada Calculation Import), dan `FORECAST USAGE` memakai data Calculation Material; A3 tidak menggandakan rumus forecast.

Stok, transaksi harian, alamat, batas stok, serta rollover dibedakan berdasarkan ERP, UNIT, dan SOURCE. Kalender hari libur tetap berlaku bersama untuk kedua SOURCE. Filter SOURCE dipertahankan setelah penyimpanan.

## Import banyak material dalam satu hari

Klik **Import barang keluar**, pilih **Tanggal pengeluaran** dan SOURCE, lalu upload Excel. Satu file memuat banyak material untuk satu tanggal; satu baris merupakan total Actual Out harian satu ERP, UNIT, dan SOURCE. Pilih LOCAL & IMPORT jika file memuat kedua sumber.

Download template dengan header **SOURCE**, **PART NO ERP**, **UNIT**, **QTY KELUAR**, serta **REFERENSI** dan **KETERANGAN** opsional. UNIT kosong hanya untuk material tanpa UNIT. Part number dipertahankan sebagai teks; qty menerima titik atau koma desimal tanpa pemisah ribuan, maksimal enam desimal. Jangan mengulang kombinasi material/UNIT/SOURCE dalam satu file.

Buka laporan A3 bulan tersebut dan isi Beginning terlebih dahulu. Tanggal harus hari kerja dan bukan hari libur A3. Preview menampilkan qty lama, total baru, stok setelah import pada tanggal itu, dan kesalahan tiap baris. Kesalahan pada satu baris menahan seluruh file, termasuk jika perubahan membuat stok negatif pada hari berikutnya atau laporan bulan berikutnya.

Total baru **mengganti** Actual Out material pada tanggal yang dipilih; import ulang tidak menambah pengeluaran dua kali. Qty 0 mengosongkan total. Material dan tanggal di luar file, Actual Receipt, serta Schedule Receipt tetap tersimpan. Referensi/keterangan kosong tidak menghapus metadata lama. Periksa preview, centang konfirmasi, lalu simpan semua. Saldo A3, Beginning laporan berikutnya, dan Level Aktual Calculation Material mengikuti perubahan ini.

Preview berlaku 30 menit dan harus diulang jika A3/BOM berubah. File asli serta riwayat disimpan secara privat dan hanya tersedia bagi pengunggah dengan izin kelola. Penulisan seluruh baris, audit, revisi, serta rollover berada dalam satu transaksi. Modul memakai tabel import dan A3 yang sudah tersedia; tidak membutuhkan migration tambahan.

## Input dan perhitungan

- `ADDRESS`, `MIN`, dan `MAX` disimpan per material dan bulan karena belum tersedia pada master BOM. Nilainya otomatis diteruskan ke bulan baru dan dapat diubah terpisah pada setiap bulan.
- `BEGINNING` otomatis memakai Actual Stock bulan sebelumnya. Laporan pertama memerlukan input beginning stock manual. Perubahan saldo aktual bulan sebelumnya merambat ke laporan bulan berikutnya.
- Filter hanya memakai rentang tanggal; bulan laporan ditentukan otomatis dari tanggal awal. Rentang dapat melewati bulan berikutnya dan pergantian tahun, selama setiap bulan forecast dalam rentang tersedia. Seluruh tanggal disambung dalam satu tabel dengan header bulan. Setiap material tampil sekali dengan tujuh baris kontrol yang berlanjut antarbulan. Beginning Stock, pengaturan material, forecast, dan total tetap ditampilkan per bulan. Filter hanya membatasi tanggal yang terlihat; total bulanan dan pembagian Plan Use tetap memakai seluruh hari kerja bulan tersebut. Input harian, pengaturan material, dan hari libur otomatis diarahkan ke laporan bulan yang sesuai. Filter PART NO ERP berlaku pada seluruh bulan yang dipilih dan tetap terbawa setelah penyimpanan.
- Kalender menampilkan semua tanggal. Hari kerja berwarna biru; akhir pekan dan hari libur custom berwarna merah dan tidak dapat diinput. Hari libur nasional dapat ditambahkan manual sebagai hari libur custom A3.
- `Schedule Receipt`, `Actual Receipt`, dan `Actual Out` dapat diinput untuk tanggal kerja dari modal pada sel harian. Schedule Receipt juga dapat diimpor sekaligus melalui **Import Schedule Receipt** pada A3; aplikasi belum menarik jadwal otomatis dari sumber data PO atau receiving schedule. Pilih satu tanggal kerja, lalu isi template dengan satu baris per material: `PART NO ERP`, `UNIT`, `QTY SCHEDULE RECEIPT`, `NO INVOICE` (wajib), serta `SOURCE` dan `KETERANGAN` opsional. SOURCE dideteksi otomatis jika kombinasi PART NO ERP dan UNIT hanya ada pada satu SOURCE di BOM aktif; isi kolom SOURCE untuk kombinasi yang cocok dengan lebih dari satu SOURCE. Invoice dan material mengidentifikasi jadwal: import ulang dengan tanggal atau qty baru memindahkan/memperbarui jadwal lama, termasuk lintas bulan. Jika tanggal tujuan sudah memiliki invoice lain untuk material tersebut, baris ditolak agar jadwal lain tidak tertimpa. Preview memvalidasi material aktif, tanggal kerja, duplikasi, dan nilai lama sebelum konfirmasi. Preview berlaku 30 menit dan seluruh file disimpan atau ditolak bersama.
- Input `Jumlah` memakai pemisah ribuan otomatis dan maksimal dua angka desimal; pemisah tampilan diubah ke format angka biasa saat disimpan.
- `Plan Use` membagi Forecast Usage rata pada semua hari kerja; selisih pembulatan enam desimal ditambahkan ke hari kerja terakhir agar total sama dengan forecast.
- `Outstanding Receipt` adalah schedule kumulatif dikurangi actual receipt kumulatif. `Simulated Stock` adalah beginning stock + schedule receipt kumulatif − plan use kumulatif. `Actual Stock` adalah beginning stock + actual receipt kumulatif − actual out kumulatif.
- Plan Use dibagi ke hari kerja Senin–Jumat yang tidak ditandai sebagai hari libur custom. Hari yang sudah memiliki transaksi harian tidak dapat diubah menjadi hari libur. Kalender harus menyisakan setidaknya satu hari kerja setiap bulan jika forecast tidak nol.
- Status stok: merah saat actual stock ≤ MIN; kuning saat di atas MIN sampai MIN + 1 SNP; hijau di atas ambang tersebut. Status kosong jika MIN atau beginning stock belum tersedia.

Calculation Material menampilkan **LEVEL AKTUAL** berdasarkan saldo A3 (Beginning + Actual Receipt − Actual Out) sampai hari ini dibagi USE bulan berikutnya. Actual Receipt menaikkan level dan Actual Out menurunkannya; Schedule Receipt tidak berpengaruh. Level proyeksi tetap ditampilkan terpisah. Untuk bulan lampau digunakan saldo akhir bulan, sedangkan transaksi bertanggal mendatang belum dihitung.

Seluruh kuantitas dihitung memakai BCMath enam desimal. Plan Use dan Simulated Stock ditampilkan sebagai bilangan bulat dengan pembulatan standar, tanpa mengubah presisi perhitungannya. Actual Stock tidak boleh negatif pada hari mana pun. Perubahan tersimpan dalam transaksi database, mengunci revisi laporan dan revisi planning, serta dicatat pada audit log.

Migration A3 `2026_11_10_000001_create_a3_report_tables.php` membuat tabel laporan bulanan, baris material, nilai harian, dan hari libur. Seluruh transaksi aktual baru dicatat langsung di A3 Report.

## Perlindungan bulan yang ditutup

Penutupan dilakukan melalui **Calculation Material → Tutup bulan**, terpisah untuk IMPORT dan LOCAL. Sumber saldo adalah On Hand A3 pada hari terakhir bulan yang dipilih. Saldo yang disahkan menjadi stok awal perencanaan bulan berikutnya; estimasi dan level stok sebelumnya disimpan sebagai snapshot.

Setelah penutupan, Beginning/pengaturan dan transaksi material yang terkait tidak dapat diubah. Pemeriksaan berlaku untuk input manual, import Actual Out, serta import Schedule Receipt, termasuk pemindahan invoice dari bulan tertutup ke bulan terbuka. Perubahan pada bulan sebelumnya yang akan memengaruhi saldo awal bulan tertutup juga ditolak. Kalender bersama terkunci jika salah satu SOURCE pada bulan tersebut masih ditutup. Membuka laporan A3 tidak menyegarkan field material yang sudah dilindungi penutupan.

Untuk koreksi, buka kembali penutupan terbaru per SOURCE dari Calculation Material, isi alasan, koreksi transaksi melalui alur A3, lalu tutup ulang. Riwayat penutupan lama dipertahankan. Lihat [alur tutup bulan](calculation-import.md#tutup-bulan-dan-rekonsiliasi-stok).
