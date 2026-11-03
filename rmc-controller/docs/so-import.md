# Impor SO per identitas dan bulan

Gunakan **Input SO → Import Excel → Tambah/perbarui SO** pada siklus aktif yang sama. Jika belum ada siklus, gunakan **Buat siklus baru** untuk impor pertama.

## Aturan penyimpanan

- Identitas SO mengikuti Customer Code, Destination, Erp No, PART NO., dan Model Code. ERP berbeda disimpan terpisah; ERP yang sama dengan destination/customer/part/model code berbeda juga tetap terpisah.
- SO yang tidak diunggah tetap tersimpan.
- Identitas dan bulan yang sama diperbarui dengan nilai baru. Nilai baru mengganti qty aktif pada SO dan bulan tersebut.
- Sel kosong pada mode Tambah/perbarui SO dilewati, termasuk jika bulan itu sebelumnya sudah mempunyai qty. Angka 0 secara eksplisit menyimpan qty nol.
- Setiap baris harus mempunyai sedikitnya satu qty valid. Nilai negatif, teks, formula bermasalah, dan identitas duplikat dalam file ditolak.
- Rentang siklus otomatis diperluas ke awal/akhir gabungan periode, maksimal 120 bulan. Bulan sela disediakan sebagai periode kosong.
- ERP wajib cocok persis dengan PART NO FG ERP pada BOM aktif.
- Preview belum mengubah data. Commit memakai transaksi, lock, serta revision; preview yang tertinggal karena perubahan lain harus di-reprocess.
- Riwayat qty sebelumnya, file asli, dan audit tetap tersimpan. Reprocess batch Tambah/perbarui SO memakai mode yang sama. Reprocess batch siklus baru atau lanjut yang sudah dikonfirmasi juga memakai Tambah/perbarui SO sehingga penambahan SO setelahnya tetap tersimpan.

## Mode lain

**Buat siklus baru** memisahkan rencana. **Lanjut periode baru** tetap memerlukan bulan berurutan setelah periode SO terakhir. **Revisi seluruh SO pada bulan terpilih** mengganti semua data aktif pada rentang itu, termasuk mengeluarkan SO yang tidak ada pada file; pilih hanya untuk penggantian dataset secara menyeluruh.

File yang sama untuk siklus dan rentang yang sudah pernah diimpor diblokir kecuali opsi penggunaan ulang file dipilih secara eksplisit pada Tambah/perbarui SO atau Revisi seluruh SO.
