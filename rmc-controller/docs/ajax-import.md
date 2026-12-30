# Import AJAX tanpa worker

Upload baru pada BOM, SO, Calculation Material dan A3 tidak mengirim job queue. Pengguna membuka halaman proses; JavaScript mengirim satu POST, menunggu respons, lalu mengirim POST berikutnya. Menutup halaman menghentikan permintaan baru; membuka batch kembali melanjutkan checkpoint. Tidak membutuhkan queue:work, Redis, Supervisor atau cron import. Scheduler notifikasi merupakan fitur terpisah dan tetap mengikuti konfigurasi sebelumnya.

## Implementasi saat ini dan batasnya

- Pembacaan sel Excel dibatasi 500 baris sheet per POST. Baris kosong tetap dihitung untuk posisi checkpoint, bukan jumlah data valid.
- Hasil mentah beserta format angka dan cached formula disimpan sebagai JSON privat di `storage/app/private/imports/chunks/{batch}` (lokasi mengikuti disk local).
- Checkpoint `cursor`, `version`, jumlah baris dan fase disimpan pada `import_batches.summary.ajax`. Tidak ada migration baru. Tabel jobs/failed_jobs lama tidak perlu dihapus.
- Setiap langkah mengambil row lock pada import batch dalam transaksi. Request dengan version lama mengembalikan status terbaru tanpa menulis ulang. Version meningkat terus termasuk saat konfirmasi, sehingga retry request upload tidak memulai commit.
- Preview mengambil staging dari disk dan menjalankan aturan bisnis yang sama: pengelompokan lintas chunk, validasi, pembulatan, relasi, revisi dan perbandingan data. Preview tidak memublikasikan perubahan data utama.
- Validasi global dan commit atomik masih satu request masing-masing. Ini bukan implementasi publikasi terpecah per 500 baris. Server dengan batas keras 20 detik masih dapat timeout pada dua fase ini, terutama A3 dengan riwayat panjang. Belum layak dinyatakan memenuhi seluruh target production 20 detik.
- Bulk writer lama tetap melakukan insert/upsert per maksimal 500 perubahan. Commit dan checkpoint berada dalam transaksi yang sama: gagal berarti perubahan utama serta checkpoint dibatalkan. Retry dapat dilakukan tanpa menggandakan penulisan.
- Referensi metadata BOM pada commit domain disimpan dalam cache lokal selama operasi tersebut dan selalu dilepas lewat finally. Tidak ada cache stok/saldo lintas request.
- File JSON sementara dihapus setelah preview berhasil; arsip Excel tetap dipertahankan untuk download/reprocess. Source upload awal domain/SO dibersihkan setelah arsip preview tersimpan dan transaksi berhasil. Kegagalan cleanup dicatat, tidak mengubah hasil commit yang sudah durable.
- PhpSpreadsheet tetap menggunakan read filter dan metadata workbook. Parser masih dapat membaca struktur XML setiap kali rentang dimuat; tidak ada klaim parser Excel streaming satu kali. `setReadDataOnly(false)` dipertahankan karena kode bernol depan, tanggal header dan format angka membutuhkan styles. Formula menggunakan hasil cached, bukan dihitung ulang.

## Deployment

Tidak diperlukan command worker untuk upload baru. Gunakan deployment aplikasi normal; bangun ulang route/config cache jika deployment sebelumnya memakai cache. Jangan menjalankan migrate:fresh pada database yang masih diperlukan. Perubahan ini sendiri tidak menambah migration.

Batch queued/processing dari rilis lama tidak otomatis diadopsi. Selesaikan pekerjaan lama sebelum pergantian rilis atau unggah ulang file melalui alur baru. Jangan menjalankan worker versi lama bersamaan dengan pengujian alur baru. File Jobs dan konfigurasi queue historis dipertahankan untuk kompatibilitas kode lama, tetapi upload/konfirmasi baru tidak menggunakannya.

## Pengujian

Pengujian memakai SQLite in-memory dan direktori temporary terisolasi; bukan database production.

```sh
php scripts/check-ajax-import.php
php scripts/check-ajax-bom-so.php --rows=5000
php scripts/check-domain-import-bulk.php --rows=5000 --ajax
php scripts/check-domain-import-bulk.php --rows=5000 --ajax --only=levels
```

Script check-*-import-queue.php menguji kontrak historis queue dan bukan acceptance test alur baru.

Hasil lokal awal:

| Pengujian | Hasil |
| --- | --- |
| Calculation/A3, semua 8 jenis, retry dan duplikat lintas chunk | 169 pemeriksaan lulus (termasuk transfer, workbook rusak dan checkpoint hilang) |
| Bulk Calculation/A3/transfer 501 material, carry saldo dan rollback audit | 47 pemeriksaan lulus |
| BOM/SO 501 baris, XLS/XLSX, rollback audit, resume, akses pemilik | 30 pemeriksaan lulus |
| BOM 5.000 baris | 28,900 detik total, request maksimum 3,011 detik, 243 query termasuk pemeriksaan test |
| SO 5.000 baris | 13,059 detik total, request maksimum 2,118 detik, 219 query termasuk pemeriksaan test |
| Target level 5.000, sebelum cache referensi | 21,222 detik request maksimum |
| Target level 5.000, dengan cache referensi | 17,736 detik request maksimum; 212 query commit termasuk checkpoint |

Peak RAM proses test BOM/SO masing-masing 140/150 MiB, dan target level 126 MiB. Angka ini termasuk pembuatan fixture Excel serta objek test, bukan peak worker HTTP yang terisolasi. Belum tersedia pembandingan RAM sebelum/sesudah yang setara.

Durasi tersebut bukan hasil MySQL production, tidak termasuk waktu upload/network/browser, dan bukan jaminan SLA. Benchmark lengkap domain dan pemecahan validasi/publikasi berat masih perlu dituntaskan sebelum menyatakan bebas timeout 20 detik.
