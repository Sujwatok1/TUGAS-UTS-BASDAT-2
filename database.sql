-- ============================================================
-- BASIS DATA 2 - UTS
-- Aplikasi Point of Sale (POS) Kedai Kopi
-- DBMS: MySQL / MariaDB (XAMPP)
-- Jalankan file ini melalui phpMyAdmin > Import.
-- ============================================================

CREATE DATABASE IF NOT EXISTS pos_kedai_kopi
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE pos_kedai_kopi;

-- 1. TABEL PRODUK
CREATE TABLE IF NOT EXISTS produk (
    id_produk INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    kode_produk VARCHAR(20) NOT NULL UNIQUE,
    nama_produk VARCHAR(100) NOT NULL,
    kategori VARCHAR(50) NOT NULL,
    harga DECIMAL(12,2) NOT NULL,
    stok INT NOT NULL DEFAULT 0,
    aktif TINYINT(1) NOT NULL DEFAULT 1,
    dibuat_pada TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_produk_nama (nama_produk)
) ENGINE=InnoDB;

-- 2. TABEL PENJUALAN
CREATE TABLE IF NOT EXISTS penjualan (
    id_penjualan BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    no_transaksi VARCHAR(40) NOT NULL UNIQUE,
    tanggal TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    total DECIMAL(12,2) NOT NULL DEFAULT 0,
    bayar DECIMAL(12,2) NOT NULL DEFAULT 0,
    kembalian DECIMAL(12,2) NOT NULL DEFAULT 0,
    status ENUM('DRAFT','SELESAI') NOT NULL DEFAULT 'DRAFT',
    INDEX idx_penjualan_tanggal (tanggal)
) ENGINE=InnoDB;

-- 3. TABEL DETAIL PENJUALAN
CREATE TABLE IF NOT EXISTS detail_penjualan (
    id_detail BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_penjualan BIGINT UNSIGNED NOT NULL,
    id_produk INT UNSIGNED NOT NULL,
    qty INT NOT NULL,
    harga DECIMAL(12,2) NOT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    CONSTRAINT fk_detail_penjualan
      FOREIGN KEY (id_penjualan) REFERENCES penjualan(id_penjualan)
      ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_detail_produk
      FOREIGN KEY (id_produk) REFERENCES produk(id_produk)
      ON UPDATE CASCADE ON DELETE RESTRICT,
    INDEX idx_detail_penjualan (id_penjualan),
    INDEX idx_detail_produk (id_produk)
) ENGINE=InnoDB;

-- 4. TABEL LOG PERUBAHAN STOK
CREATE TABLE IF NOT EXISTS log_stok (
    id_log BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_produk INT UNSIGNED NOT NULL,
    id_penjualan BIGINT UNSIGNED NULL,
    aktivitas VARCHAR(40) NOT NULL,
    jumlah INT NOT NULL,
    stok_sebelum INT NOT NULL,
    stok_sesudah INT NOT NULL,
    waktu TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_log_produk
      FOREIGN KEY (id_produk) REFERENCES produk(id_produk)
      ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_log_penjualan
      FOREIGN KEY (id_penjualan) REFERENCES penjualan(id_penjualan)
      ON UPDATE CASCADE ON DELETE SET NULL,
    INDEX idx_log_waktu (waktu)
) ENGINE=InnoDB;

-- Data contoh. INSERT IGNORE mencegah produk contoh menjadi duplikat
-- ketika file dijalankan kembali.
INSERT IGNORE INTO produk
  (kode_produk, nama_produk, kategori, harga, stok, aktif)
VALUES
  ('KOP001', 'Kopi Susu Aren', 'Coffee', 18000, 30, 1),
  ('KOP002', 'Americano', 'Coffee', 15000, 25, 1),
  ('KOP003', 'Cappuccino', 'Coffee', 20000, 20, 1),
  ('NKN001', 'Croissant', 'Food', 12000, 15, 1),
  ('NKN002', 'Donat Cokelat', 'Food', 10000, 18, 1);

-- Hapus objek lama agar pembuatan ulang trigger/procedure tidak gagal.
DROP TRIGGER IF EXISTS trg_detail_before_insert;
DROP TRIGGER IF EXISTS trg_detail_after_insert;
DROP PROCEDURE IF EXISTS sp_buat_penjualan;
DROP PROCEDURE IF EXISTS sp_tambah_detail_penjualan;
DROP PROCEDURE IF EXISTS sp_selesaikan_penjualan;

DELIMITER $$

-- TRIGGER 1: validasi jumlah pembelian dan ketersediaan stok.
CREATE TRIGGER trg_detail_before_insert
BEFORE INSERT ON detail_penjualan
FOR EACH ROW
BEGIN
    DECLARE v_stok INT DEFAULT NULL;

    IF NEW.qty IS NULL OR NEW.qty <= 0 THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Jumlah pembelian harus lebih dari 0';
    END IF;

    SELECT stok INTO v_stok
    FROM produk
    WHERE id_produk = NEW.id_produk AND aktif = 1;

    IF v_stok IS NULL THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Produk tidak ditemukan atau tidak aktif';
    END IF;

    IF v_stok < NEW.qty THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Stok tidak mencukupi untuk transaksi ini';
    END IF;
END$$

-- TRIGGER 2: kurangi stok dan catat riwayat perubahan secara otomatis.
CREATE TRIGGER trg_detail_after_insert
AFTER INSERT ON detail_penjualan
FOR EACH ROW
BEGIN
    DECLARE v_stok_sebelum INT DEFAULT 0;

    SELECT stok INTO v_stok_sebelum
    FROM produk
    WHERE id_produk = NEW.id_produk;

    UPDATE produk
    SET stok = stok - NEW.qty
    WHERE id_produk = NEW.id_produk;

    INSERT INTO log_stok
      (id_produk, id_penjualan, aktivitas, jumlah, stok_sebelum, stok_sesudah)
    VALUES
      (NEW.id_produk, NEW.id_penjualan, 'PENJUALAN', NEW.qty,
       v_stok_sebelum, v_stok_sebelum - NEW.qty);
END$$

-- STORED PROCEDURE 1: membuat transaksi baru dengan status DRAFT.
CREATE PROCEDURE sp_buat_penjualan(
    IN p_no_transaksi VARCHAR(40),
    OUT p_id_penjualan BIGINT UNSIGNED
)
BEGIN
    INSERT INTO penjualan (no_transaksi, status)
    VALUES (p_no_transaksi, 'DRAFT');

    SET p_id_penjualan = LAST_INSERT_ID();
END$$

-- STORED PROCEDURE 2: menambahkan satu produk ke detail transaksi.
-- Trigger akan memvalidasi dan memperbarui stok secara otomatis.
CREATE PROCEDURE sp_tambah_detail_penjualan(
    IN p_id_penjualan BIGINT UNSIGNED,
    IN p_id_produk INT UNSIGNED,
    IN p_qty INT
)
BEGIN
    DECLARE v_status VARCHAR(10) DEFAULT NULL;
    DECLARE v_harga DECIMAL(12,2) DEFAULT NULL;

    SELECT status INTO v_status
    FROM penjualan
    WHERE id_penjualan = p_id_penjualan;

    IF v_status IS NULL THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Transaksi tidak ditemukan';
    END IF;

    IF v_status <> 'DRAFT' THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Transaksi sudah selesai dan tidak dapat diubah';
    END IF;

    SELECT harga INTO v_harga
    FROM produk
    WHERE id_produk = p_id_produk AND aktif = 1;

    IF v_harga IS NULL THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Produk tidak ditemukan atau tidak aktif';
    END IF;

    IF p_qty IS NULL OR p_qty <= 0 THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Jumlah pembelian harus lebih dari 0';
    END IF;

    INSERT INTO detail_penjualan
      (id_penjualan, id_produk, qty, harga, subtotal)
    VALUES
      (p_id_penjualan, p_id_produk, p_qty, v_harga, v_harga * p_qty);
END$$

-- STORED PROCEDURE 3: hitung total, validasi pembayaran, dan selesaikan transaksi.
CREATE PROCEDURE sp_selesaikan_penjualan(
    IN p_id_penjualan BIGINT UNSIGNED,
    IN p_bayar DECIMAL(12,2)
)
BEGIN
    DECLARE v_total DECIMAL(12,2) DEFAULT 0;
    DECLARE v_jumlah_detail INT DEFAULT 0;
    DECLARE v_status VARCHAR(10) DEFAULT NULL;

    SELECT status INTO v_status
    FROM penjualan
    WHERE id_penjualan = p_id_penjualan;

    IF v_status IS NULL THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Transaksi tidak ditemukan';
    END IF;

    IF v_status <> 'DRAFT' THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Transaksi sudah selesai';
    END IF;

    SELECT COUNT(*), COALESCE(SUM(subtotal), 0)
      INTO v_jumlah_detail, v_total
    FROM detail_penjualan
    WHERE id_penjualan = p_id_penjualan;

    IF v_jumlah_detail = 0 THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Transaksi belum memiliki detail produk';
    END IF;

    IF p_bayar IS NULL OR p_bayar < v_total THEN
        SIGNAL SQLSTATE '45000'
          SET MESSAGE_TEXT = 'Uang pembayaran kurang dari total transaksi';
    END IF;

    UPDATE penjualan
    SET total = v_total,
        bayar = p_bayar,
        kembalian = p_bayar - v_total,
        status = 'SELESAI'
    WHERE id_penjualan = p_id_penjualan;
END$$

DELIMITER ;

-- Pemeriksaan awal setelah import:
-- SHOW TABLES;
-- SHOW TRIGGERS;
-- SHOW PROCEDURE STATUS WHERE Db = 'pos_kedai_kopi';
-- SHOW INDEX FROM produk;
