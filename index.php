<?php
// ============================================================
// POS Kedai Kopi - aplikasi demo UTS Basis Data 2
// PHP Native + PDO MySQL. Sesuaikan kredensial database di bawah.
// ============================================================

declare(strict_types=1);
session_start();

$dbHost = getenv('POS_DB_HOST') ?: 'localhost';
$dbName = getenv('POS_DB_NAME') ?: 'pos_kedai_kopi';
$dbUser = getenv('POS_DB_USER') ?: 'pos_app';
$dbPass = getenv('POS_DB_PASSWORD') ?: ''; // Atur melalui environment variable sebelum menjalankan server.

try {
    $pdo = new PDO(
        "mysql:host={$dbHost};dbname={$dbName};charset=utf8mb4",
        $dbUser,
        $dbPass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]
    );
} catch (PDOException $e) {
    http_response_code(500);
    exit('Koneksi database gagal. Periksa konfigurasi di bagian atas index.php dan pastikan MySQL aktif. Detail: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
}

if (!isset($_SESSION['cart']) || !is_array($_SESSION['cart'])) {
    $_SESSION['cart'] = [];
}

function h(mixed $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function rupiah(mixed $value): string
{
    return 'Rp ' . number_format((float)$value, 0, ',', '.');
}

function clearCallResults(PDOStatement $stmt): void
{
    // Mengosongkan seluruh result set dari CALL agar query berikutnya bisa dijalankan.
    while ($stmt->nextRowset()) {
        // Tidak ada hasil tambahan yang perlu ditampilkan.
    }
    $stmt->closeCursor();
}

function redirectHome(): never
{
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add') {
        $idProduk = filter_input(INPUT_POST, 'id_produk', FILTER_VALIDATE_INT);
        $qty = filter_input(INPUT_POST, 'qty', FILTER_VALIDATE_INT);
        if (!$idProduk || !$qty || $qty < 1) {
            $_SESSION['flash'] = ['type' => 'error', 'text' => 'Pilih produk dan jumlah minimal 1.'];
            redirectHome();
        }

        $stmt = $pdo->prepare('SELECT id_produk, nama_produk, stok FROM produk WHERE id_produk = ? AND aktif = 1');
        $stmt->execute([$idProduk]);
        $product = $stmt->fetch();
        if (!$product) {
            $_SESSION['flash'] = ['type' => 'error', 'text' => 'Produk tidak ditemukan.'];
        } elseif ((int)$product['stok'] < 1) {
            $_SESSION['flash'] = ['type' => 'error', 'text' => 'Stok produk sedang kosong.'];
        } else {
            $_SESSION['cart'][$idProduk] = (int)($_SESSION['cart'][$idProduk] ?? 0) + $qty;
            $_SESSION['flash'] = ['type' => 'success', 'text' => $product['nama_produk'] . ' ditambahkan ke keranjang.'];
        }
        redirectHome();
    }

    if ($action === 'remove') {
        $idProduk = (int)($_POST['id_produk'] ?? 0);
        unset($_SESSION['cart'][$idProduk]);
        $_SESSION['flash'] = ['type' => 'success', 'text' => 'Produk dihapus dari keranjang.'];
        redirectHome();
    }

    if ($action === 'clear') {
        $_SESSION['cart'] = [];
        $_SESSION['flash'] = ['type' => 'success', 'text' => 'Keranjang dikosongkan.'];
        redirectHome();
    }

    if ($action === 'checkout') {
        $bayar = filter_input(INPUT_POST, 'bayar', FILTER_VALIDATE_FLOAT);
        if (empty($_SESSION['cart'])) {
            $_SESSION['flash'] = ['type' => 'error', 'text' => 'Keranjang masih kosong.'];
            redirectHome();
        }
        if ($bayar === false || $bayar === null || $bayar < 0) {
            $_SESSION['flash'] = ['type' => 'error', 'text' => 'Masukkan nominal pembayaran yang valid.'];
            redirectHome();
        }

        try {
            $pdo->beginTransaction();

            $noTransaksi = 'TRX' . date('YmdHis') . random_int(100, 999);
            $stmt = $pdo->prepare('CALL sp_buat_penjualan(?, @p_id_penjualan)');
            $stmt->execute([$noTransaksi]);
            clearCallResults($stmt);

            $idPenjualan = (int)$pdo->query('SELECT @p_id_penjualan')->fetchColumn();
            if ($idPenjualan < 1) {
                throw new RuntimeException('ID transaksi tidak berhasil dibuat.');
            }

            // Setiap item dimasukkan melalui Stored Procedure.
            // Trigger di database akan memvalidasi stok, menguranginya,
            // dan menulis catatan ke tabel log_stok.
            $stmtDetail = $pdo->prepare('CALL sp_tambah_detail_penjualan(?, ?, ?)');
            foreach ($_SESSION['cart'] as $idProduk => $jumlah) {
                $stmtDetail->execute([$idPenjualan, (int)$idProduk, (int)$jumlah]);
                clearCallResults($stmtDetail);
            }

            $stmtFinish = $pdo->prepare('CALL sp_selesaikan_penjualan(?, ?)');
            $stmtFinish->execute([$idPenjualan, (float)$bayar]);
            clearCallResults($stmtFinish);

            $pdo->commit();
            $_SESSION['cart'] = [];
            $_SESSION['last_sale_id'] = $idPenjualan;
            $_SESSION['flash'] = ['type' => 'success', 'text' => 'Transaksi ' . $noTransaksi . ' berhasil disimpan.'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            // Keranjang dipertahankan agar pengguna dapat memperbaiki jumlah/pembayaran.
            $_SESSION['flash'] = ['type' => 'error', 'text' => 'Transaksi gagal: ' . $e->getMessage() . ' Seluruh perubahan transaksi dibatalkan.'];
        }
        redirectHome();
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$products = $pdo->query('SELECT id_produk, kode_produk, nama_produk, kategori, harga, stok FROM produk WHERE aktif = 1 ORDER BY nama_produk')->fetchAll();
$productMap = [];
foreach ($products as $product) {
    $productMap[(int)$product['id_produk']] = $product;
}

$cartRows = [];
$cartTotal = 0.0;
foreach ($_SESSION['cart'] as $idProduk => $qty) {
    if (!isset($productMap[(int)$idProduk])) {
        continue;
    }
    $product = $productMap[(int)$idProduk];
    $subtotal = (float)$product['harga'] * (int)$qty;
    $cartRows[] = ['product' => $product, 'qty' => (int)$qty, 'subtotal' => $subtotal];
    $cartTotal += $subtotal;
}

$lastSale = null;
$lastSaleItems = [];
if (!empty($_SESSION['last_sale_id'])) {
    $stmt = $pdo->prepare('SELECT id_penjualan, no_transaksi, tanggal, total, bayar, kembalian, status FROM penjualan WHERE id_penjualan = ?');
    $stmt->execute([(int)$_SESSION['last_sale_id']]);
    $lastSale = $stmt->fetch() ?: null;
    if ($lastSale) {
        $stmt = $pdo->prepare('SELECT p.nama_produk, d.qty, d.harga, d.subtotal FROM detail_penjualan d JOIN produk p ON p.id_produk = d.id_produk WHERE d.id_penjualan = ? ORDER BY d.id_detail');
        $stmt->execute([(int)$_SESSION['last_sale_id']]);
        $lastSaleItems = $stmt->fetchAll();
    }
}
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>POS Kedai Kopi</title>
<style>
:root{--ink:#20251f;--muted:#68736a;--bg:#f4f6f2;--card:#fff;--accent:#315b43;--accent2:#e7efe8;--line:#dfe6df;--danger:#a83232}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.5 Arial, sans-serif}
header{background:var(--accent);color:white;padding:24px max(20px,calc((100% - 1120px)/2))}
header h1{margin:0;font-size:26px}header p{margin:4px 0 0;color:#e6eee8}
main{max-width:1120px;margin:24px auto;padding:0 18px}.grid{display:grid;grid-template-columns:1.2fr .8fr;gap:20px}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:20px;margin-bottom:20px;box-shadow:0 3px 12px #2030200a}
h2{font-size:19px;margin:0 0 14px}.muted{color:var(--muted)}table{width:100%;border-collapse:collapse}th,td{text-align:left;padding:10px 8px;border-bottom:1px solid var(--line);vertical-align:middle}th{font-size:13px;color:var(--muted)}
button,.button{border:0;border-radius:7px;padding:9px 13px;background:var(--accent);color:white;cursor:pointer;font-weight:600}button:disabled{opacity:.4;cursor:not-allowed}.danger{background:var(--danger)}input[type=number]{width:78px;padding:8px;border:1px solid var(--line);border-radius:6px}
.inline{display:flex;gap:7px;align-items:center}.alert{padding:12px 14px;border-radius:8px;margin-bottom:16px}.success{background:#e7f4e9;color:#245b31}.error{background:#fdeaea;color:#922c2c}.total{font-size:21px;font-weight:700}.actions{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}.receipt{border:1px dashed #93a597;background:#fbfdfb;padding:15px;border-radius:9px}.tag{display:inline-block;background:var(--accent2);color:var(--accent);padding:3px 8px;border-radius:20px;font-size:12px}
@media(max-width:800px){.grid{grid-template-columns:1fr}header{padding:20px}}
</style>
</head>
<body>
<header>
  <h1>POS Kedai Kopi</h1>
  <p>Aplikasi transaksi penjualan dengan Stored Procedure dan Trigger MySQL</p>
</header>
<main>
<?php if ($flash): ?>
  <div class="alert <?= h($flash['type']) ?>"><?= h($flash['text']) ?></div>
<?php endif; ?>

<div class="grid">
<section>
  <div class="card">
    <h2>Daftar Produk</h2>
    <p class="muted">Pilih produk dan masukkan jumlah pembelian ke keranjang.</p>
    <table>
      <thead><tr><th>Produk</th><th>Harga</th><th>Stok</th><th>Jumlah</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($products as $p): ?>
        <tr>
          <td><strong><?= h($p['nama_produk']) ?></strong><br><small class="muted"><?= h($p['kode_produk']) ?> · <?= h($p['kategori']) ?></small></td>
          <td><?= rupiah($p['harga']) ?></td>
          <td><?= (int)$p['stok'] ?></td>
          <td colspan="2">
            <form method="post" class="inline">
              <input type="hidden" name="action" value="add">
              <input type="hidden" name="id_produk" value="<?= (int)$p['id_produk'] ?>">
              <input type="number" name="qty" min="1" value="1" required>
              <button type="submit" <?= (int)$p['stok'] < 1 ? 'disabled' : '' ?>>Tambah</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>

<aside>
  <div class="card">
    <h2>Keranjang Transaksi</h2>
    <?php if (!$cartRows): ?>
      <p class="muted">Belum ada produk dalam keranjang.</p>
    <?php else: ?>
      <table>
        <thead><tr><th>Produk</th><th>Qty</th><th>Subtotal</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($cartRows as $row): ?>
          <tr>
            <td><?= h($row['product']['nama_produk']) ?></td>
            <td><?= $row['qty'] ?></td>
            <td><?= rupiah($row['subtotal']) ?></td>
            <td>
              <form method="post">
                <input type="hidden" name="action" value="remove">
                <input type="hidden" name="id_produk" value="<?= (int)$row['product']['id_produk'] ?>">
                <button class="danger" type="submit">Hapus</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      <p class="total">Total sementara: <?= rupiah($cartTotal) ?></p>
      <form method="post">
        <input type="hidden" name="action" value="checkout">
        <label for="bayar"><strong>Uang pembayaran (Rp)</strong></label><br>
        <input id="bayar" type="number" name="bayar" min="0" step="1000" required style="width:100%;margin:8px 0" placeholder="Contoh: 50000">
        <div class="actions"><button type="submit">Proses Transaksi</button></div>
      </form>
      <form method="post" class="actions">
        <input type="hidden" name="action" value="clear">
        <button type="submit" class="danger">Kosongkan Keranjang</button>
      </form>
    <?php endif; ?>
  </div>

  <?php if ($lastSale): ?>
  <div class="card">
    <h2>Transaksi Terakhir</h2>
    <div class="receipt">
      <p><strong><?= h($lastSale['no_transaksi']) ?></strong><br><small class="muted"><?= h($lastSale['tanggal']) ?></small></p>
      <span class="tag"><?= h($lastSale['status']) ?></span>
      <table>
        <?php foreach ($lastSaleItems as $item): ?>
          <tr><td><?= h($item['nama_produk']) ?> × <?= (int)$item['qty'] ?></td><td><?= rupiah($item['subtotal']) ?></td></tr>
        <?php endforeach; ?>
      </table>
      <p>Total: <strong><?= rupiah($lastSale['total']) ?></strong><br>
         Bayar: <?= rupiah($lastSale['bayar']) ?><br>
         Kembalian: <strong><?= rupiah($lastSale['kembalian']) ?></strong></p>
    </div>
  </div>
  <?php endif; ?>
</aside>
</div>

<div class="card">
  <h2>Komponen Basis Data yang Digunakan</h2>
  <p><span class="tag">Stored Procedure</span> <code>sp_buat_penjualan</code>, <code>sp_tambah_detail_penjualan</code>, dan <code>sp_selesaikan_penjualan</code> mengelola proses transaksi.</p>
  <p><span class="tag">Trigger</span> <code>trg_detail_before_insert</code> memvalidasi stok, sedangkan <code>trg_detail_after_insert</code> mengurangi stok serta mencatat perubahan ke <code>log_stok</code>.</p>
  <p><span class="tag">Index</span> Index disiapkan pada nama produk dan tanggal transaksi untuk membantu pencarian data.</p>
</div>
</main>
</body>
</html>
