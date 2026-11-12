# POS Kedai Kopi
Aplikasi Point of Sale sederhana untuk UTS Basis Data 2. Dibangun dengan PHP Native (PDO) dan MariaDB/MySQL.

## Fitur
- Menampilkan daftar produk, harga, dan stok.
- Menambahkan produk ke keranjang dan menghapus item.
- Membuat transaksi melalui Stored Procedure.
- Validasi jumlah dan stok melalui Trigger.
- Mengurangi stok dan mencatat perubahan ke `log_stok` secara otomatis.
- Menghitung total, memvalidasi pembayaran, dan menghitung kembalian melalui Stored Procedure.
- Checkout menggunakan transaksi database; jika proses gagal, perubahan di-rollback.

## Teknologi
- PHP 8.3+ dengan ekstensi `pdo_mysql`.
- MariaDB 10.11+ atau MySQL yang mendukung Trigger, Stored Procedure, dan `SIGNAL`.
- Browser modern.

## Struktur file
- `index.php` — antarmuka dan alur aplikasi.
- `database.sql` — database, tabel, index, data contoh, Trigger, dan Stored Procedure.
- `README.md` — dokumentasi ringkas.
- `TUTORIAL_PENGGUNAAN.md` — tutorial instalasi, penggunaan, dan pengujian.

## Instalasi pada Ubuntu + MariaDB native

### 1. Pasang PHP dan ekstensi database
```bash
sudo apt update
sudo apt install php-cli php-mysql
php -v
php -m | grep -Ei 'pdo_mysql|mysqli'
```
Pastikan `pdo_mysql` muncul.

### 2. Buat database dan objek SQL
Jika database belum ada, masuk ke MariaDB sebagai administrator:
```bash
sudo mariadb
```
Lalu keluar dan impor file dari terminal:
```bash
mariadb -u root -p < database.sql
```
Jika akun root menggunakan autentikasi socket, jalankan:
```bash
sudo mariadb < database.sql
```
File SQL membuat database `pos_kedai_kopi`, empat tabel, tiga Stored Procedure, dua Trigger, index, dan lima produk contoh.

### 3. Buat akun aplikasi terbatas
Masuk sebagai administrator:
```bash
sudo mariadb
```
Jalankan:
```sql
CREATE USER 'pos_app'@'localhost' IDENTIFIED BY 'GANTI_DENGAN_PASSWORD_KUAT';
GRANT SELECT, EXECUTE ON pos_kedai_kopi.* TO 'pos_app'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```
Aplikasi membaca data dengan `SELECT` dan menjalankan transaksi melalui `EXECUTE` Stored Procedure. Trigger bekerja sebagai bagian dari operasi database. Jangan memakai akun root pada aplikasi.

### 4. Jalankan aplikasi
Dari folder proyek:
```bash
export POS_DB_HOST=localhost
export POS_DB_NAME=pos_kedai_kopi
export POS_DB_USER=pos_app
export POS_DB_PASSWORD='GANTI_DENGAN_PASSWORD_KUAT'
php -S 127.0.0.1:8000
```
Buka `http://127.0.0.1:8000` di browser. Biarkan terminal server tetap berjalan.

## Catatan
- Jangan memasukkan password database ke repositori publik.
- Gunakan data salinan untuk pengujian yang mengubah stok.
- Aplikasi ini prototipe akademik, belum mencakup autentikasi kasir, pengelolaan produk, pajak, diskon, dan pencetakan struk.
