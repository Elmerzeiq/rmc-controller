# Master Kategori

Menu **Master data → Kategori** menyediakan tambah, edit, pencarian, dan hapus nama kategori. Form hanya berisi Nama kategori. Nama wajib diisi, maksimal 100 karakter, dinormalisasi menjadi huruf besar, dan tidak boleh duplikat. Spasi di awal dan akhir dibuang.

Master awalnya kosong tanpa seeder. Tabel `categories` hanya menyimpan `id`, `name`, `created_at`, dan `updated_at`. Penghapusan bersifat permanen, tanpa soft delete. Admin/Staff dapat menambah dan mengedit; Viewer hanya membaca. Penghapusan hanya untuk Admin setelah konfirmasi. Perubahan dicatat pada audit.

Pada form tambah dan edit BOM, CATEGORY dapat diketik langsung atau dipilih melalui tombol Pilih. Daftar pilihan mengambil Nama Kategori dari master. Nama baru disimpan dalam huruf besar dan otomatis dibuat di master ketika BOM disimpan atau import dikonfirmasi. Preview belum membuat master. Nama yang sama dipakai ulang tanpa duplikasi. CATEGORY bersifat opsional, maksimal 100 karakter. Kegagalan simpan membatalkan kategori baru bersama BOM. Kategori hanya menyimpan nama, tanpa aturan level stok.

Jalankan `php artisan migrate` untuk menambahkan master. Migration juga menyesuaikan tabel kategori yang tersisa setelah discard, dengan mempertahankan nama dan data BOM.
