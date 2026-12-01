# Import stok awal Calculation Material

Stok awal diisi melalui **Import stok awal**, terpisah dari **Import level stok**. Pilih bulan perhitungan dan SOURCE, download template, isi saldo akhir bulan sebelumnya, upload, periksa preview, lalu konfirmasi. Input manual stok awal pada tabel diganti dengan import ini; tautan edit lama diarahkan ke halaman import.

Template: SOURCE, PART NO ERP, UNIT, STOK AWAL YYYY-MM. Bulan pada header adalah bulan perhitungan; Desember menggunakan saldo akhir November. ERP disimpan sebagai teks agar nol di depan tetap ada. Template hanya memuat material yang dapat diisi pada bulan tersebut dan tidak terkunci penutupan.

Sel kosong dilewati. Angka 0 sah. Maksimal 14 digit dan 6 desimal, titik atau koma desimal tanpa pemisah ribuan. Nilai negatif, duplikat material, identitas tidak sesuai, dan stok awal otomatis ditolak. Seluruh file harus valid sebelum dapat disimpan. Preview berlaku 30 menit; perubahan data memerlukan preview ulang. File asli dan riwayat hanya tersedia bagi pengunggah berizin kelola.

Import mempertahankan target level dan data A3, menghitung ulang Plan serta proyeksi material terkait mulai bulan stok awal, dan menyimpan audit dalam transaksi. Tidak memerlukan migration atau tabel baru.
