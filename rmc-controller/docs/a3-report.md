# A3 Report

Menu **Perencanaan → A3 Report** menampilkan material SOURCE IMPORT dan LOCAL dari BOM aktif untuk bulan yang tersedia di Calculation Material. Pilih **SOURCE** untuk IMPORT, LOCAL, atau LOCAL & IMPORT. Tautan lama tanpa SOURCE tetap menampilkan IMPORT. Kolom `PART ERP`, deskripsi, `UNIT`, `SNP`, `PLAN PRODUCTION` (jumlah FG pada Calculation Import), dan `FORECAST USAGE` memakai data Calculation Material; A3 tidak menggandakan rumus forecast.

Stok dan transaksi harian dibedakan berdasarkan gudang, ERP, UNIT, dan SOURCE. User dengan role Warehouse hanya dapat melihat serta mengubah gudang yang ditugaskan kepadanya; pilihan gudang pada URL tidak dapat mengganti penugasan itu. Admin dan Viewer dapat memilih gudang aktif atau tampilan seluruh gudang. Tampilan seluruh gudang menjumlahkan On Hand semua gudang sebagai final stock. Kalender hari libur tetap berlaku bersama untuk kedua SOURCE. Filter gudang dan SOURCE dipertahankan setelah penyimpanan.

## Import banyak material dalam satu hari

Klik **Import barang keluar**, pilih **Tanggal pengeluaran**, gudang, dan SOURCE, lalu upload Excel. User Warehouse otomatis dibatasi ke gudangnya; Admin dapat memilih gudang. Satu file memuat banyak material untuk satu tanggal; satu baris merupakan total Actual Out harian satu ERP, UNIT, SOURCE, dan gudang. Pilih LOCAL & IMPORT jika file memuat kedua sumber.

Download template dengan header **SOURCE**, **PART NO ERP**, **UNIT**, **QTY KELUAR**, serta **REFERENSI** dan **KETERANGAN** opsional. UNIT kosong hanya untuk material tanpa UNIT. Part number dipertahankan sebagai teks; qty menerima titik atau koma desimal tanpa pemisah ribuan, maksimal enam desimal. Jangan mengulang kombinasi material/UNIT/SOURCE dalam satu file.

Buka laporan A3 bulan tersebut dan isi Beginning gudang terlebih dahulu. Tanggal harus hari kerja dan bukan hari libur A3. Preview menampilkan qty lama, total baru, stok gudang setelah import pada tanggal itu, dan kesalahan tiap baris. Kesalahan pada satu baris menahan seluruh file, termasuk jika perubahan membuat stok negatif pada hari berikutnya atau laporan bulan berikutnya.

Total baru **mengganti** Actual Out material pada tanggal yang dipilih; import ulang tidak menambah pengeluaran dua kali. Qty 0 mengosongkan total. Material dan tanggal di luar file, Actual Receipt, serta Schedule Receipt tetap tersimpan. Referensi/keterangan kosong tidak menghapus metadata lama. Periksa preview, centang konfirmasi, lalu simpan semua. Saldo A3, Beginning laporan berikutnya, dan Level Aktual Calculation Material mengikuti perubahan ini.

Preview berlaku 30 menit dan harus diulang jika A3/BOM berubah. File asli serta riwayat disimpan secara privat dan hanya tersedia bagi pengunggah dengan izin kelola. Penulisan seluruh baris, audit, revisi, serta rollover berada dalam satu transaksi. Import menggunakan tabel yang sudah tersedia; dukungan gudang menggunakan migration tersendiri yang dijelaskan pada [panduan migration](migrations.md).

## Import Beginning dan MIN

Gunakan **Import Beginning** untuk saldo awal per material/gudang dan **Import MIN** untuk batas minimum per material/bulan. Keduanya menyediakan template berisi material aktif, preview nilai lama dan baru, serta konfirmasi. Sel kosong dilewati; 0 sah. Beginning otomatis dari saldo bulan sebelumnya dan material terkait bulan tertutup tidak dapat diubah. MIN tidak boleh melebihi MAX tersimpan. Form pengaturan material mengatur Batas Overuse (kolom Address) dan MAX. Hanya Admin yang dapat mengubah atau mengosongkan Batas Overuse. Akun lain dapat melihat nilainya dan tetap mengubah MAX jika memiliki izin kelola A3. Request langsung yang membawa perubahan Batas Overuse dari akun selain Admin ditolak; nilai tersebut tetap dapat diteruskan otomatis ke bulan baru.

Panduan lengkap: [Import Beginning dan MIN](a3-stock-settings-import.md).

## Input dan perhitungan

- `ADDRESS`, `MIN`, dan `MAX` disimpan per material dan bulan karena belum tersedia pada master BOM. Address dan MAX diteruskan ke bulan baru. MIN wajib diisi manual setiap bulan dan tidak disalin dari bulan sebelumnya.
- `BEGINNING` dikelola per gudang dan otomatis memakai On Hand gudang yang sama pada bulan sebelumnya. Laporan pertama atau gudang yang belum memiliki saldo bulan sebelumnya memerlukan Import Beginning; sistem tidak menganggap saldo gudang baru otomatis nol. Perubahan saldo aktual bulan sebelumnya merambat ke laporan bulan berikutnya.
- Filter hanya memakai rentang tanggal; bulan laporan ditentukan otomatis dari tanggal awal. Rentang dapat melewati bulan berikutnya dan pergantian tahun, selama setiap bulan forecast dalam rentang tersedia. Seluruh tanggal disambung dalam satu tabel dengan header bulan. Setiap material tampil sekali dengan sembilan baris kontrol yang berlanjut antarbulan: Schedule Receipt, Actual Receipt, Transfer In, Outstanding Receipt, Plan Use, Actual Out, Transfer Out, Simulated Stock, dan On Hand Stock. Beginning Stock, pengaturan material, forecast, dan total tetap ditampilkan per bulan. Filter hanya membatasi tanggal yang terlihat; total bulanan dan pembagian Plan Use tetap memakai seluruh hari kerja bulan tersebut. Input harian, pengaturan material, dan hari libur otomatis diarahkan ke laporan bulan yang sesuai. Filter PART NO ERP berlaku pada seluruh bulan yang dipilih dan tetap terbawa setelah penyimpanan.
- Kalender menampilkan semua tanggal. Hari kerja berwarna biru; akhir pekan dan hari libur custom berwarna merah. Schedule Receipt dan Actual Receipt boleh diinput pada Sabtu/Minggu, tetapi tetap ditolak pada hari libur custom A3. Actual Out dan transfer hanya boleh pada hari kerja. Hari libur nasional dapat ditambahkan manual sebagai hari libur custom A3.
- `Schedule Receipt`, `Actual Receipt`, dan `Actual Out` dapat diinput untuk tanggal kerja dari modal pada sel harian. Schedule Receipt juga dapat diimpor sekaligus melalui **Import Schedule Receipt** pada A3; aplikasi belum menarik jadwal otomatis dari sumber data PO atau receiving schedule. Pilih satu tanggal kerja, lalu isi template dengan satu baris per material: `PART NO ERP`, `UNIT`, `QTY SCHEDULE RECEIPT`, `NO INVOICE` (wajib), serta `SOURCE` dan `KETERANGAN` opsional. SOURCE dideteksi otomatis jika kombinasi PART NO ERP dan UNIT hanya ada pada satu SOURCE di BOM aktif; isi kolom SOURCE untuk kombinasi yang cocok dengan lebih dari satu SOURCE. Invoice dan material mengidentifikasi jadwal: import ulang dengan tanggal atau qty baru memindahkan/memperbarui jadwal lama, termasuk lintas bulan. Jika tanggal tujuan sudah memiliki invoice lain untuk material tersebut, baris ditolak agar jadwal lain tidak tertimpa. Preview memvalidasi material aktif, tanggal kerja, duplikasi, dan nilai lama sebelum konfirmasi. Preview berlaku 30 menit dan seluruh file disimpan atau ditolak bersama.
- Transfer stok antar gudang dicatat melalui **Transfer** pada tanggal kerja. Jumlah transfer mengurangi gudang asal dan menambah gudang tujuan; total final seluruh gudang tidak berubah. User Warehouse hanya dapat mengirim dari gudang penugasannya.
- Input `Jumlah` memakai pemisah ribuan otomatis dan maksimal dua angka desimal; pemisah tampilan diubah ke format angka biasa saat disimpan.
- `Plan Use` membagi Forecast Usage rata pada semua hari kerja; selisih pembulatan enam desimal ditambahkan ke hari kerja terakhir agar total sama dengan forecast.
- `Outstanding Receipt` adalah schedule kumulatif dikurangi actual receipt kumulatif. `Simulated Stock` adalah Beginning + Schedule Receipt kumulatif − Plan Use kumulatif. `On Hand Stock` per gudang adalah Beginning + Actual Receipt + Transfer In − Actual Out − Transfer Out secara kumulatif. Final stock adalah jumlah On Hand seluruh gudang.
- Plan Use dibagi ke hari kerja Senin–Jumat yang tidak ditandai sebagai hari libur custom. Hari yang sudah memiliki transaksi harian tidak dapat diubah menjadi hari libur. Kalender harus menyisakan setidaknya satu hari kerja setiap bulan jika forecast tidak nol.
- Status stok: merah saat actual stock ≤ MIN; kuning saat di atas MIN sampai MIN + 1 SNP; hijau di atas ambang tersebut. Status kosong jika MIN atau beginning stock belum tersedia.

Calculation Material menampilkan **LEVEL AKTUAL** berdasarkan final stock gabungan A3 sampai hari ini dibagi USE bulan berikutnya. Transfer antar gudang tidak mengubah final stock. Actual Receipt menaikkan saldo dan Actual Out menurunkannya; Schedule Receipt tidak berpengaruh. Level proyeksi tetap ditampilkan terpisah. Untuk bulan lampau digunakan saldo akhir bulan, sedangkan transaksi bertanggal mendatang belum dihitung.

Seluruh kuantitas dihitung memakai BCMath enam desimal. Plan Use dan Simulated Stock ditampilkan sebagai bilangan bulat dengan pembulatan standar, tanpa mengubah presisi perhitungannya. Actual Stock tidak boleh negatif pada hari mana pun. Perubahan tersimpan dalam transaksi database, mengunci revisi laporan dan revisi planning, serta dicatat pada audit log.

Migration A3 `2026_11_10_000001_create_a3_report_tables.php` membuat tabel laporan bulanan, baris material, nilai harian, dan hari libur. Migration gudang `2026_11_30_000001_add_warehouses_to_a3.php` menambahkan master gudang, saldo per gudang, transfer antar gudang, dan penugasan gudang user; saldo lama dipindahkan ke Gudang Utama. Seluruh transaksi aktual baru dicatat langsung di A3 Report.

## Perlindungan bulan yang ditutup

Penutupan dilakukan melalui **Calculation Material → Tutup bulan**, terpisah untuk IMPORT dan LOCAL. Sumber saldo adalah On Hand A3 pada hari terakhir bulan yang dipilih. Saldo yang disahkan menjadi stok awal perencanaan bulan berikutnya; estimasi dan level stok sebelumnya disimpan sebagai snapshot.

Setelah penutupan, Beginning/pengaturan dan transaksi material yang terkait tidak dapat diubah. Pemeriksaan berlaku untuk input manual, import Actual Out, serta import Schedule Receipt, termasuk pemindahan invoice dari bulan tertutup ke bulan terbuka. Perubahan pada bulan sebelumnya yang akan memengaruhi saldo awal bulan tertutup juga ditolak. Kalender bersama terkunci jika salah satu SOURCE pada bulan tersebut masih ditutup. Membuka laporan A3 tidak menyegarkan field material yang sudah dilindungi penutupan.

Untuk koreksi, buka kembali penutupan terbaru per SOURCE dari Calculation Material, isi alasan, koreksi transaksi melalui alur A3, lalu tutup ulang. Riwayat penutupan lama dipertahankan. Lihat [alur tutup bulan](calculation-import.md#tutup-bulan-dan-rekonsiliasi-stok).

## Dashboard A3

Menu **Perencanaan → Dashboard A3** pada halaman terpisah di /dashboard-a3 memakai On Hand aktual hari ini dari seluruh gudang, terpisah dari rentang tanggal tabel. Material bulan ini mengikuti filter SOURCE, PART NO ERP, dan halaman aktif. Dashboard membaca laporan yang sudah tersedia tanpa menyegarkan atau menyimpan data. Metrik global tetap total semua gudang.

Day Life = On Hand ? (kebutuhan/pemakaian bulanan ? jumlah hari kerja bulan berjalan). Hari kerja mengecualikan Sabtu, Minggu, dan hari libur custom A3. Contoh: On Hand 100 PCS, kebutuhan bulanan 200 PCS, dan 20 hari kerja menghasilkan Day Life 10 hari kerja. Status MIN tetap terpisah; MIN kosong atau stok di bawah MIN tidak menghalangi perhitungan Day Life. Stok nol memiliki Day Life 0.

Day Life memakai rata-rata pemakaian bulan berjalan dan dapat melebihi jumlah hari kerja yang tersisa pada bulan itu. Jika kebutuhan bulanan atau hari kerja belum tersedia, atau tidak ada pemakaian, dashboard menampilkan alasan tanpa menganggap Day Life tak terbatas. Stok awal gudang yang belum lengkap tidak dianggap nol. Tampilan Day Life dibulatkan ke hari kerja penuh; perhitungan tetap mempertahankan presisi.
## Export Excel

Klik **Export Excel** pada bagian atas tabel setelah menerapkan filter. Export mengikuti rentang tanggal, SOURCE, gudang, Part No ERP, dan Control yang aktif, serta mencakup seluruh material lintas halaman. Pilihan sembunyikan kolom yang disimpan di browser tidak memengaruhi struktur Excel.

Workbook berisi satu sheet per bulan, dengan identitas material, pengaturan stok, Control, total bulan, dan kolom tanggal dalam rentang terpilih. Total bulan mengikuti TOTAL BULAN pada laporan, termasuk ketika rentang tanggal hanya mencakup sebagian bulan. Plan Use dan Simulated Stock tampil bulat; angka asli tetap disimpan sebagai nilai numerik Excel. Part number tetap teks. Akun Warehouse hanya dapat mengekspor gudang yang ditugaskan. Tidak diperlukan migration baru.

Pemeriksaan terisolasi: php scripts/check-a3-export.php.
