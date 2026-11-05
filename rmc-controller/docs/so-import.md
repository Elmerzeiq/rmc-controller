# SO dalam satu rencana aktif

Buka **Data SO → Input SO → Import Excel**, pilih bulan awal, bulan akhir, dan mode. Tidak perlu membuat atau memilih planning cycle. Impor pertama menggunakan rencana yang sama dengan impor berikutnya.

| Mode | Perilaku |
| --- | --- |
| Tambah/perbarui SO | Tambah identitas baru atau ganti qty identitas yang sama hanya pada bulan yang diisi. Sel kosong dilewati; angka 0 disimpan sebagai nol. SO lain tetap aktif. |
| Tambah bulan | Isi bulan yang belum memiliki SO aktif. Bulan boleh berada sebelum atau sesudah periode yang tersedia; tidak wajib langsung berurutan dengan impor sebelumnya. |
| Revisi bulan | Ganti seluruh SO pada rentang terpilih. Identitas yang tidak ada di file berhenti aktif pada bulan itu. Bulan lain dan riwayat tetap tersimpan. |

Identitas SO memakai Customer Code, Destination, Erp No, PART NO., dan Model Code. Customer Code, Customer Name, dan Erp No wajib diisi. Erp No harus cocok persis dengan PART NO FG ERP pada master BOM aktif.

Rentang per unggahan maksimal 120 bulan. Hanya kolom bulan dalam rentang yang diproses; sumber asli tetap tersimpan. Angka negatif dan identitas duplikat dalam satu file ditolak.

Preview tidak membuat periode atau mengubah SO. Setelah konfirmasi, periode bulanan dibuat otomatis dan qty aktif diperbarui sesuai mode. Perubahan SO atau master setelah preview membatalkan preview lama; gunakan Reprocess untuk meninjau ulang.

File dan rentang yang pernah dikonfirmasi memerlukan pilihan penggunaan ulang file pada Tambah/perbarui SO atau Revisi bulan. Reprocess selalu membuat preview baru. Batch Tambah bulan yang sudah dikonfirmasi diproses ulang sebagai Tambah/perbarui SO agar SO tambahan tetap tersimpan.

Input manual memakai rentang dan mode yang sama. Revisi manual hanya memperbarui identitas SO yang sedang diisi; penggantian seluruh dataset bulan dilakukan melalui Revisi bulan pada impor Excel. Qty manual yang kosong dilewati pada Tambah/perbarui SO. Pilih **Tampilkan bulan**, isi identitas dan qty, lalu periksa preview sebelum konfirmasi.

Data SO, BOM Conversion, Akumulasi Material, dan Calculation Local membaca periode global yang sama. Menghapus SO tidak menghapus periodenya. Tidak ada menu atau tabel planning cycle pada skema akhir.
