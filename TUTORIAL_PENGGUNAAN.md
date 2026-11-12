# Tutorial Penggunaan POS Kedai Kopi

## A. Persiapan
1. Pastikan MariaDB aktif.
2. Pastikan PHP CLI dan ekstensi `pdo_mysql` telah terpasang.
3. Siapkan file `index.php` dan `database.sql` dalam satu folder.
4. Impor `database.sql` satu kali untuk membuat struktur dan data contoh.

## B. Menjalankan aplikasi
1. Buka terminal pada folder proyek.
2. Atur koneksi melalui environment variable:
   - `POS_DB_HOST=localhost`
   - `POS_DB_NAME=pos_kedai_kopi`
   - `POS_DB_USER=pos_app`
   - `POS_DB_PASSWORD` diisi password akun aplikasi.
3. Jalankan `php -S 127.0.0.1:8000`.
4. Buka browser ke `http://127.0.0.1:8000`.

Contoh perintah:
```bash
export POS_DB_HOST=localhost
export POS_DB_NAME=pos_kedai_kopi
export POS_DB_USER=pos_app
export POS_DB_PASSWORD='password_yang_dibuat'
php -S 127.0.0.1:8000
```

## C. Alur penggunaan kasir
1. Lihat daftar produk, harga, dan stok pada bagian Daftar Produk.
2. Isi jumlah pembelian pada kolom Jumlah.
3. Klik Tambah untuk memasukkan produk ke keranjang.
4. Ulangi untuk produk lain jika diperlukan.
5. Periksa daftar item dan total belanja pada Keranjang Transaksi.
6. Masukkan nominal pembayaran.
7. Klik tombol checkout/selesaikan transaksi.
8. Jika berhasil, aplikasi menampilkan nomor transaksi, rincian item, total, pembayaran, kembalian, dan status transaksi.
9. Stok produk diperbarui oleh Trigger dan transaksi terakhir ditampilkan pada halaman.

## D. Komponen Stored Procedure
1. `sp_buat_penjualan(IN p_no_transaksi, OUT p_id_penjualan)`
   Membuat baris transaksi baru dengan status `DRAFT` dan mengembalikan ID penjualan.
2. `sp_tambah_detail_penjualan(IN p_id_penjualan, IN p_id_produk, IN p_qty)`
   Memastikan transaksi masih `DRAFT`, mengambil harga produk aktif, memvalidasi jumlah, lalu menyimpan detail beserta subtotal.
3. `sp_selesaikan_penjualan(IN p_id_penjualan, IN p_bayar)`
   Menghitung total dari seluruh detail, menolak transaksi tanpa detail atau pembayaran kurang, lalu menyimpan total, pembayaran, kembalian, dan status `SELESAI`.

## E. Komponen Trigger
1. `trg_detail_before_insert` — BEFORE INSERT pada `detail_penjualan`.
   Memastikan kuantitas lebih dari nol, produk ditemukan dan aktif, serta stok mencukupi. Jika tidak, Trigger menghentikan operasi dengan `SIGNAL SQLSTATE '45000'`.
2. `trg_detail_after_insert` — AFTER INSERT pada `detail_penjualan`.
   Mengurangi stok pada tabel `produk` sesuai kuantitas detail dan mencatat stok sebelum/sesudah pada `log_stok`.

## F. Pemeriksaan database
Jalankan di MariaDB:
```sql
USE pos_kedai_kopi;
SHOW TABLES;
SHOW TRIGGERS;
SHOW PROCEDURE STATUS WHERE Db = 'pos_kedai_kopi';
SELECT * FROM produk;
SELECT * FROM penjualan ORDER BY id_penjualan DESC;
SELECT * FROM log_stok ORDER BY id_log DESC;
```

## G. Skenario pengujian
- Transaksi normal: beli 2 item dengan stok mencukupi, bayar sesuai/lebih, pastikan status `SELESAI`.
- Stok tidak cukup: masukkan jumlah lebih besar dari stok. Harus ditolak oleh Trigger dan checkout di-rollback.
- Pembayaran kurang: masukkan pembayaran di bawah total. Stored Procedure menolak penyelesaian transaksi dan checkout di-rollback.
- Transaksi selesai: transaksi berstatus `SELESAI` tidak dapat ditambah detail lagi.
- Perubahan stok: setelah transaksi berhasil, stok berkurang dan log baru tercatat.

## H. Kendala umum
- `could not find driver`: pasang `php-mysql`, lalu periksa `php -m | grep pdo_mysql`.
- `Access denied`: periksa host, username, password, dan grant akun `pos_app`.
- `PROCEDURE does not exist`: pastikan file `database.sql` sudah diimpor ke database yang benar.
- `Incorrect number of arguments`: periksa parameter prosedur melalui `SHOW CREATE PROCEDURE nama_prosedur\G`.
- Port 8000 terpakai: gunakan port lain, misalnya `php -S 127.0.0.1:8080`.
