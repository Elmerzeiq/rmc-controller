# Master DIV, Customer, Supplier, dan Status BOM

Menu Master data menyediakan empat master terpisah, masing-masing dengan pencarian, tambah, edit, dan hapus nama. Tabel divisions, customers, suppliers, dan bom_statuses menyimpan nama unik maksimal 255 karakter beserta ID dan timestamp. Spasi di awal/akhir dibuang. Nama otomatis menjadi huruf besar saat diketik dan divalidasi ulang saat disimpan. DIV, CUSTOMER, SUPPLIER, dan STATUS pada input manual maupun import BOM juga dinormalisasi menjadi huruf besar. Perbedaan kapitalisasi supplier memakai identitas BOM yang sama, termasuk supplier lama dengan huruf kecil/campuran. Riwayat BOM lama tetap dipertahankan.

Admin/Staff dengan izin master.manage dapat menambah/mengedit; pengguna dengan master.view dapat membaca. Hapus hanya untuk Admin aktif dan memerlukan konfirmasi. Semua perubahan dicatat di audit dan memakai lock master serta transaksi.

Pada tambah/edit BOM, DIV, CUSTOMER, SUPPLIER, dan STATUS dapat diketik atau dipilih melalui tombol Pilih seperti CATEGORY. Keempat field wajib diisi pada form maupun import Excel. Nama baru masuk master hanya ketika BOM disimpan atau import dikonfirmasi, termasuk import Excel; preview tidak menambah master. Nama yang sudah terdaftar dipakai ulang. Kegagalan simpan membatalkan seluruh pembuatan master, audit, dan BOM.

Jalankan php artisan migrate untuk menambahkan tabel. Migration memasukkan nama yang sudah ada pada BOM sebagai pilihan awal tanpa mengubah baris atau riwayat BOM. Rollback hanya menghapus empat tabel master tersebut.

BOM tetap menyimpan teks pada div, customer, supplier_raw, dan status. Mengedit/menghapus nama di master hanya mengubah pilihan dropdown, tidak mengubah teks atau identitas BOM yang sudah tersimpan. Nilai yang dihapus dari master bisa dibuat lagi jika dipakai ketika menyimpan BOM. STATUS ini adalah teks STATUS BOM, terpisah dari VALIDASI SO otomatis dan status aktif versi BOM. Customer pada SO tetap mengikuti data SO.

Uji fitur ini: php scripts/check-bom-master.php --bom-references. Regresi seluruh aplikasi: php scripts/check-bom-master.php.
