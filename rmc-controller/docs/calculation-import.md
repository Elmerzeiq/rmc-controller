# Calculation Import

Buka **Perencanaan → Calculation Import** untuk melihat atribut material aktif dengan SOURCE IMPORT dari BOM Master. Data tampil meskipun material belum dipakai SO; halaman awal ini tidak memerlukan pilihan bulan.

Urutan kolom: PART NO ERP, PART NO OLD, PART NAME, SPEK MATERIAL, STATUS, SUPPLIER, CATEGORY, SNP, UNIT, HARGA. SPEK MATERIAL memakai atribut specification dan HARGA memakai price yang sudah tersedia pada BOM.

Material yang dipakai beberapa FG tampil sekali apabila seluruh sepuluh atribut tersebut sama. Perbedaan supplier, unit, harga, atau atribut lain tetap ditampilkan sebagai baris terpisah. Versi BOM lama, BOM nonaktif, dan SOURCE LOCAL dikecualikan.

SNP ditampilkan sebagai bilangan bulat. Harga memakai format angka Indonesia dengan minimal dua dan maksimal enam desimal, sesuai presisi BOM; nol tetap nol dan nilai kosong ditampilkan sebagai tanda —. Penanda mata uang tidak ditambahkan karena kolom BOM belum memiliki atribut mata uang.

Pencarian mencakup part no ERP/lama, nama, spek, status, supplier, kategori, dan unit. Halaman memuat 20 baris; export Excel mencakup seluruh hasil pencarian. Part number diekspor sebagai teks agar leading zero tetap ada. SNP dan harga merupakan sel numerik dengan format masing-masing.

Akses halaman dan export mengikuti permission import.view, sama dengan Calculation Local. Halaman membaca BOM secara langsung tanpa menambah tabel atau mengubah data operasional.

Pemeriksaan: php scripts/check-bom-master.php mencakup header, sumber data, versi aktif, deduplikasi, pencarian, pagination, format angka, export, dan permission Calculation Import.
