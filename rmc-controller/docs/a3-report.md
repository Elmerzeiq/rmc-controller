# A3 Report

Menu **Perencanaan → A3 Report** menampilkan material SOURCE IMPORT dan LOCAL dari BOM aktif untuk bulan yang tersedia di Calculation Material. Pilih **SOURCE** untuk IMPORT, LOCAL, atau LOCAL & IMPORT. Tautan lama tanpa SOURCE tetap menampilkan IMPORT. Kolom `PART ERP`, deskripsi, `UNIT`, `SNP`, `PLAN PRODUCTION` (jumlah FG pada Calculation Import), dan `FORECAST USAGE` memakai data Calculation Material; A3 tidak menggandakan rumus forecast.

Stok, transaksi harian, alamat, batas stok, serta rollover dibedakan berdasarkan ERP, UNIT, dan SOURCE. Kalender hari libur tetap berlaku bersama untuk kedua SOURCE. Filter SOURCE dipertahankan setelah penyimpanan.

## Input dan perhitungan

- `ADDRESS`, `MIN`, dan `MAX` disimpan per material dan bulan karena belum tersedia pada master BOM. Nilainya otomatis diteruskan ke bulan baru dan dapat diubah terpisah pada setiap bulan.
- `BEGINNING` otomatis memakai Actual Stock bulan sebelumnya. Laporan pertama memerlukan input beginning stock manual. Perubahan saldo aktual bulan sebelumnya merambat ke laporan bulan berikutnya.
- Filter hanya memakai rentang tanggal; bulan laporan ditentukan otomatis dari tanggal awal. Rentang dibatasi pada satu bulan laporan, dan filter membatasi kolom kalender tanpa mengubah total bulanan atau perhitungan forecast.
- Kalender menampilkan semua tanggal. Hari kerja berwarna biru; akhir pekan dan hari libur custom berwarna merah dan tidak dapat diinput. Hari libur nasional dapat ditambahkan manual sebagai hari libur custom A3.
- `Schedule Receipt`, `Actual Receipt`, dan `Actual Out` diinput untuk tanggal kerja dari modal pada sel harian. Schedule Receipt masih manual karena aplikasi belum memiliki sumber data PO atau receiving schedule.
- Input `Jumlah` memakai pemisah ribuan otomatis dan maksimal dua angka desimal; pemisah tampilan diubah ke format angka biasa saat disimpan.
- `Plan Use` membagi Forecast Usage rata pada semua hari kerja; selisih pembulatan enam desimal ditambahkan ke hari kerja terakhir agar total sama dengan forecast.
- `Outstanding Receipt` adalah schedule kumulatif dikurangi actual receipt kumulatif. `Simulated Stock` adalah beginning stock + schedule receipt kumulatif − plan use kumulatif. `Actual Stock` adalah beginning stock + actual receipt kumulatif − actual out kumulatif.
- Plan Use dibagi ke hari kerja Senin–Jumat yang tidak ditandai sebagai hari libur custom. Hari yang sudah memiliki transaksi harian tidak dapat diubah menjadi hari libur. Kalender harus menyisakan setidaknya satu hari kerja setiap bulan jika forecast tidak nol.
- Status stok: merah saat actual stock ≤ MIN; kuning saat di atas MIN sampai MIN + 1 SNP; hijau di atas ambang tersebut. Status kosong jika MIN atau beginning stock belum tersedia.

Calculation Material menampilkan **LEVEL AKTUAL** berdasarkan saldo A3 (Beginning + Actual Receipt − Actual Out) sampai hari ini dibagi USE bulan berikutnya. Actual Receipt menaikkan level dan Actual Out menurunkannya; Schedule Receipt tidak berpengaruh. Level proyeksi tetap ditampilkan terpisah. Untuk bulan lampau digunakan saldo akhir bulan, sedangkan transaksi bertanggal mendatang belum dihitung.

Seluruh kuantitas dihitung memakai BCMath enam desimal. Plan Use dan Simulated Stock ditampilkan sebagai bilangan bulat dengan pembulatan standar, tanpa mengubah presisi perhitungannya. Actual Stock tidak boleh negatif pada hari mana pun. Perubahan tersimpan dalam transaksi database, mengunci revisi laporan dan revisi planning, serta dicatat pada audit log.

Migration A3 `2026_11_10_000001_create_a3_report_tables.php` membuat tabel laporan bulanan, baris material, nilai harian, dan hari libur. Seluruh transaksi aktual baru dicatat langsung di A3 Report.
