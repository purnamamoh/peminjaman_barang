<?php
declare(strict_types=1);

/*
 * Pencatat Peminjaman Barang
 * Satu halaman PHP: login + buku peminjaman (tambah, ubah, kembalikan, hapus).
 */

require __DIR__ . '/config/db.php';

session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

/* ============================================================
   Pembantu umum
   ============================================================ */

function e(?string $teks): string
{
    return htmlspecialchars((string) $teks, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function alihkan(string $tujuan = 'index.php'): never
{
    header('Location: ' . $tujuan);
    exit;
}

function panjang(?string $teks): int
{
    $teks = (string) $teks;
    return function_exists('mb_strlen') ? mb_strlen($teks, 'UTF-8') : strlen($teks);
}

function token_csrf(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

function periksa_csrf(): void
{
    $dikirim = (string) ($_POST['csrf'] ?? '');
    if ($dikirim === '' || !hash_equals(token_csrf(), $dikirim)) {
        http_response_code(419);
        exit('Sesi sudah kedaluwarsa. Muat ulang halaman lalu coba lagi.');
    }
}

/** Menyimpan pesan sekali-tampil untuk halaman berikutnya. */
function catat_pesan(string $jenis, string $pesan, array $bayangan = []): void
{
    $_SESSION['pesan'] = ['jenis' => $jenis, 'pesan' => $pesan, 'bayangan' => $bayangan];
}

function ambil_pesan(): ?array
{
    $pesan = $_SESSION['pesan'] ?? null;
    unset($_SESSION['pesan']);
    return $pesan;
}

function wajib_masuk(): void
{
    if (empty($_SESSION['uid'])) {
        alihkan('index.php');
    }
}

/* ============================================================
   Tanggal dalam bahasa Indonesia
   ============================================================ */

const BULAN_PENDEK = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
const BULAN_PANJANG = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
const HARI_PANJANG  = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

function tanggal_pendek(?string $iso): string
{
    if (!$iso) {
        return '—';
    }
    $t = date_create_immutable($iso);
    return $t->format('j') . ' ' . BULAN_PENDEK[(int) $t->format('n') - 1] . ' ' . $t->format('Y');
}

function tanggal_panjang(?string $iso): string
{
    if (!$iso) {
        return '—';
    }
    $t = date_create_immutable($iso);
    return HARI_PANJANG[(int) $t->format('w')] . ', ' . tanggal_pendek($iso);
}

function tanggal_sah(?string $iso): bool
{
    if (!$iso) {
        return false;
    }
    $t = DateTimeImmutable::createFromFormat('!Y-m-d', $iso);
    return $t !== false && $t->format('Y-m-d') === $iso;
}

/* ============================================================
   Koneksi & pengguna yang sedang masuk
   ============================================================ */

$pdo = db();

$pengguna = null;
if (!empty($_SESSION['uid'])) {
    $stmt = $pdo->prepare('SELECT id, nama, username FROM pengguna WHERE id = ? LIMIT 1');
    $stmt->execute([(int) $_SESSION['uid']]);
    $pengguna = $stmt->fetch() ?: null;

    if (!$pengguna) {
        unset($_SESSION['uid']);
    }
}

/* ============================================================
   Aksi (semua lewat POST)
   ============================================================ */

function aksi_login(PDO $pdo): never
{
    $username = trim((string) ($_POST['username'] ?? ''));
    $sandi    = (string) ($_POST['sandi'] ?? '');

    $stmt = $pdo->prepare('SELECT * FROM pengguna WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $baris = $stmt->fetch();

    if (!$baris || !password_verify($sandi, $baris['sandi_hash'])) {
        catat_pesan('galat', 'Nama pengguna atau kata sandi tidak cocok. Coba lagi.', [
            'username' => $username,
        ]);
        alihkan();
    }

    session_regenerate_id(true);
    $_SESSION['uid'] = (int) $baris['id'];
    unset($_SESSION['csrf']);
    catat_pesan('sukses', 'Selamat bekerja, ' . $baris['nama'] . '.');
    alihkan();
}

function aksi_logout(): never
{
    $_SESSION = [];
    session_destroy();
    alihkan();
}

function aksi_simpan(PDO $pdo): never
{
    wajib_masuk();

    $id = (int) ($_POST['id'] ?? 0);
    $data = [
        'peminjam'        => trim((string) ($_POST['peminjam'] ?? '')),
        'divisi'          => trim((string) ($_POST['divisi'] ?? '')),
        'barang_id'       => trim((string) ($_POST['barang_id'] ?? '')),
        'jumlah'          => trim((string) ($_POST['jumlah'] ?? '1')),
        'tgl_pinjam'      => trim((string) ($_POST['tgl_pinjam'] ?? '')),
        'tgl_jatuh_tempo' => trim((string) ($_POST['tgl_jatuh_tempo'] ?? '')),
        'tgl_kembali'     => trim((string) ($_POST['tgl_kembali'] ?? '')),
        'catatan'         => trim((string) ($_POST['catatan'] ?? '')),
    ];

    $galat = [];

    // Barang wajib dipilih dari daftar gudang.
    $barang = null;
    if ($data['barang_id'] === '' || !ctype_digit($data['barang_id'])) {
        $galat['barang_id'] = 'Pilih barang yang dipinjam dari daftar.';
    } else {
        $stmt = $pdo->prepare('SELECT id, nama, stok, satuan FROM barang WHERE id = ? LIMIT 1');
        $stmt->execute([(int) $data['barang_id']]);
        $barang = $stmt->fetch() ?: null;

        if (!$barang) {
            $galat['barang_id'] = 'Barang tidak ada di daftar. Pilih ulang dari dropdown.';
        }
    }

    if (panjang($data['peminjam']) < 2) {
        $galat['peminjam'] = 'Tulis nama peminjam, minimal 2 huruf.';
    } elseif (panjang($data['peminjam']) > 80) {
        $galat['peminjam'] = 'Nama peminjam maksimal 80 huruf.';
    }

    if (panjang($data['divisi']) > 60) {
        $galat['divisi'] = 'Nama divisi maksimal 60 huruf.';
    }

    if (!ctype_digit($data['jumlah']) || (int) $data['jumlah'] < 1 || (int) $data['jumlah'] > 999) {
        $galat['jumlah'] = 'Jumlah harus angka 1 sampai 999.';
    } elseif ($barang) {
        // Sisa stok di luar catatan yang sedang diubah.
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(jumlah), 0) FROM peminjaman
              WHERE barang_id = ? AND tgl_kembali IS NULL AND id <> ?'
        );
        $stmt->execute([(int) $barang['id'], $id]);
        $tersedia = (int) $barang['stok'] - (int) $stmt->fetchColumn();

        if ((int) $data['jumlah'] > $tersedia) {
            $galat['jumlah'] = $tersedia > 0
                ? 'Stok kurang. ' . $barang['nama'] . ' tersedia ' . $tersedia . ' ' . $barang['satuan'] . '.'
                : 'Stok ' . $barang['nama'] . ' sedang habis.';
        }
    }

    if (!tanggal_sah($data['tgl_pinjam'])) {
        $galat['tgl_pinjam'] = 'Isi tanggal pinjam.';
    }
    if (!tanggal_sah($data['tgl_jatuh_tempo'])) {
        $galat['tgl_jatuh_tempo'] = 'Isi tanggal jatuh tempo.';
    } elseif (!isset($galat['tgl_pinjam']) && $data['tgl_jatuh_tempo'] < $data['tgl_pinjam']) {
        $galat['tgl_jatuh_tempo'] = 'Jatuh tempo tidak boleh lebih awal dari tanggal pinjam.';
    }
    if ($data['tgl_kembali'] !== '') {
        if (!tanggal_sah($data['tgl_kembali'])) {
            $galat['tgl_kembali'] = 'Tanggal kembali tidak valid.';
        } elseif (!isset($galat['tgl_pinjam']) && $data['tgl_kembali'] < $data['tgl_pinjam']) {
            $galat['tgl_kembali'] = 'Tanggal kembali tidak boleh sebelum tanggal pinjam.';
        }
    }
    if (panjang($data['catatan']) > 255) {
        $galat['catatan'] = 'Catatan maksimal 255 huruf.';
    }

    if ($galat) {
        catat_pesan('galat', 'Ada isian yang perlu diperbaiki.', [
            'data'  => $data,
            'galat' => $galat,
            'id'    => $id,
        ]);
        alihkan();
    }

    $nilai = [
        $data['peminjam'],
        $data['divisi'],
        $barang['nama'],
        (int) $barang['id'],
        (int) $data['jumlah'],
        $data['tgl_pinjam'],
        $data['tgl_jatuh_tempo'],
        $data['tgl_kembali'] !== '' ? $data['tgl_kembali'] : null,
        $data['catatan'],
    ];

    if ($id > 0) {
        $stmt = $pdo->prepare(
            'UPDATE peminjaman
                SET peminjam = ?, divisi = ?, barang = ?, barang_id = ?, jumlah = ?,
                    tgl_pinjam = ?, tgl_jatuh_tempo = ?, tgl_kembali = ?, catatan = ?
              WHERE id = ?'
        );
        $stmt->execute([...$nilai, $id]);

        catat_pesan('sukses', 'Catatan peminjaman diperbarui.');
        alihkan();
    }

    try {
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO peminjaman
                (kode, peminjam, divisi, barang, barang_id, jumlah, tgl_pinjam, tgl_jatuh_tempo, tgl_kembali, catatan)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute(['TMP-' . bin2hex(random_bytes(6)), ...$nilai]);

        $baru = (int) $pdo->lastInsertId();
        $kode = sprintf('PJM-%s-%03d', date('Y'), $baru);
        $pdo->prepare('UPDATE peminjaman SET kode = ? WHERE id = ?')->execute([$kode, $baru]);

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        catat_pesan('galat', 'Catatan gagal disimpan. Coba sekali lagi.');
        alihkan();
    }

    catat_pesan('sukses', 'Peminjaman ' . $kode . ' tercatat di buku.');
    alihkan();
}

function aksi_kembalikan(PDO $pdo): never
{
    wajib_masuk();

    $id = (int) ($_POST['id'] ?? 0);
    $stmt = $pdo->prepare(
        'UPDATE peminjaman SET tgl_kembali = CURDATE() WHERE id = ? AND tgl_kembali IS NULL'
    );
    $stmt->execute([$id]);

    catat_pesan(
        $stmt->rowCount() > 0 ? 'sukses' : 'galat',
        $stmt->rowCount() > 0
            ? 'Barang ditandai kembali pada ' . tanggal_pendek(date('Y-m-d')) . '.'
            : 'Catatan ini sudah ditandai kembali sebelumnya.'
    );
    alihkan();
}

function aksi_hapus(PDO $pdo): never
{
    wajib_masuk();

    $id = (int) ($_POST['id'] ?? 0);
    $stmt = $pdo->prepare('DELETE FROM peminjaman WHERE id = ?');
    $stmt->execute([$id]);

    catat_pesan(
        $stmt->rowCount() > 0 ? 'sukses' : 'galat',
        $stmt->rowCount() > 0 ? 'Catatan peminjaman dihapus dari buku.' : 'Catatan tidak ditemukan.'
    );
    alihkan();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    periksa_csrf();

    match ((string) ($_POST['aksi'] ?? '')) {
        'login'      => aksi_login($pdo),
        'logout'     => aksi_logout(),
        'simpan'     => aksi_simpan($pdo),
        'kembalikan' => aksi_kembalikan($pdo),
        'hapus'      => aksi_hapus($pdo),
        default      => alihkan(),
    };
}

$pesan = ambil_pesan();

/* ============================================================
   Data buku peminjaman
   ============================================================ */

$daftar       = [];
$daftarBarang = [];
$stat         = ['aktif' => 0, 'terlambat' => 0, 'kembali_bulan_ini' => 0, 'kembali_total' => 0, 'total' => 0];
$cari         = trim((string) ($_GET['q'] ?? ''));
$saring       = (string) ($_GET['status'] ?? 'semua');
$saring       = in_array($saring, ['dipinjam', 'terlambat', 'kembali'], true) ? $saring : 'semua';

if ($pengguna) {
    $hitung = $pdo->query(
        "SELECT
            COUNT(*) AS total,
            COALESCE(SUM(tgl_kembali IS NULL AND tgl_jatuh_tempo >= CURDATE()), 0) AS aktif,
            COALESCE(SUM(tgl_kembali IS NULL AND tgl_jatuh_tempo < CURDATE()), 0)  AS terlambat,
            COALESCE(SUM(tgl_kembali IS NOT NULL), 0) AS kembali_total,
            COALESCE(SUM(tgl_kembali IS NOT NULL
                AND DATE_FORMAT(tgl_kembali, '%Y-%m') = DATE_FORMAT(CURDATE(), '%Y-%m')), 0) AS kembali_bulan_ini
         FROM peminjaman"
    )->fetch();

    foreach ($stat as $kunci => $nilai) {
        $stat[$kunci] = (int) ($hitung[$kunci] ?? 0);
    }

    // Stok tersedia = stok gudang dikurangi barang yang belum kembali.
    $terpakai = $pdo->query(
        'SELECT barang_id, SUM(jumlah) AS total
           FROM peminjaman
          WHERE tgl_kembali IS NULL AND barang_id IS NOT NULL
       GROUP BY barang_id'
    )->fetchAll(PDO::FETCH_KEY_PAIR);

    foreach ($pdo->query('SELECT * FROM barang ORDER BY nama') as $item) {
        $item['dipakai']  = (int) ($terpakai[$item['id']] ?? 0);
        $item['tersedia'] = max(0, (int) $item['stok'] - $item['dipakai']);
        $daftarBarang[]   = $item;
    }

    $syarat = [];
    $nilaiSyarat = [];

    if ($cari !== '') {
        $syarat[] = '(p.peminjam LIKE ? OR p.barang LIKE ? OR p.kode LIKE ? OR p.divisi LIKE ? OR m.nama LIKE ?)';
        $pola = '%' . $cari . '%';
        array_push($nilaiSyarat, $pola, $pola, $pola, $pola, $pola);
    }

    $syarat[] = match ($saring) {
        'dipinjam'  => 'p.tgl_kembali IS NULL AND p.tgl_jatuh_tempo >= CURDATE()',
        'terlambat' => 'p.tgl_kembali IS NULL AND p.tgl_jatuh_tempo < CURDATE()',
        'kembali'   => 'p.tgl_kembali IS NOT NULL',
        default     => '1 = 1',
    };

    $sql = "SELECT p.*, m.nama AS nama_barang, m.satuan,
                CASE
                    WHEN p.tgl_kembali IS NOT NULL THEN 'kembali'
                    WHEN p.tgl_jatuh_tempo < CURDATE() THEN 'terlambat'
                    ELSE 'dipinjam'
                END AS status
            FROM peminjaman p
            LEFT JOIN barang m ON m.id = p.barang_id
            WHERE " . implode(' AND ', $syarat) . "
            ORDER BY (p.tgl_kembali IS NOT NULL) ASC,
                     CASE WHEN p.tgl_kembali IS NULL THEN p.tgl_jatuh_tempo END ASC,
                     p.tgl_kembali DESC
            LIMIT 300";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($nilaiSyarat);
    $daftar = $stmt->fetchAll();
}

$labelStatus = ['dipinjam' => 'Dipinjam', 'terlambat' => 'Terlambat', 'kembali' => 'Kembali'];

/** Sisa stok per barang, dikirim ke browser untuk petunjuk di dialog form. */
$petaBarang = [];
foreach ($daftarBarang as $item) {
    $petaBarang[(int) $item['id']] = [
        'tersedia' => (int) $item['tersedia'],
        'stok'     => (int) $item['stok'],
        'satuan'   => $item['satuan'],
    ];
}

/** Nilai awal dialog form: dari isian yang gagal disimpan, atau bawaan. */
$bayangan = $pesan['bayangan'] ?? [];
$isian    = $bayangan['data'] ?? [];
$galat    = $bayangan['galat'] ?? [];
$idUbah   = (int) ($bayangan['id'] ?? 0);
$nilaiIsian = static fn (string $kunci, string $bawaan = ''): string => (string) ($isian[$kunci] ?? $bawaan);

$tautanStatus = static function (string $status) use ($cari): string {
    $kueri = ['status' => $status];
    if ($cari !== '') {
        $kueri['q'] = $cari;
    }
    return 'index.php?' . http_build_query($kueri);
};
?>
<!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $pengguna ? 'Buku peminjaman' : 'Masuk' ?> · Pencatat Peminjaman Barang</title>
<meta name="color-scheme" content="light">
<link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Bricolage+Grotesque:opsz,wght@12..96,500;12..96,700&family=Inter+Tight:wght@400;500;600&family=JetBrains+Mono:wght@400;500;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="assets/style.css">
</head>
<body class="<?= $pengguna ? 'halaman-buku' : 'halaman-masuk' ?>">

<?php if (!$pengguna): ?>

<!-- ==================== Layar masuk ==================== -->
<main class="masuk">
    <section class="masuk__merek">
        <div class="merek">
            <span class="merek__cap" aria-hidden="true">PB</span>
            <span class="merek__teks">
                <strong>Pencatat</strong>
                <span>Peminjaman Barang</span>
            </span>
        </div>

        <div class="masuk__pembuka">
            <p class="eyebrow eyebrow--terang">Buku inventaris &middot; <?= e((string) date('Y')) ?></p>
            <h1>Barang keluar.<br>Barang kembali.<br><em>Tercatat.</em></h1>
            <p class="masuk__keterangan">
                Satu buku untuk semua peminjaman: siapa yang membawa, apa yang dibawa,
                dan kapan barangnya harus kembali.
            </p>
        </div>

        <div class="cap-besar" aria-hidden="true">
            <span class="cap-besar__judul">Peminjaman</span>
            <span class="cap-besar__sub">Barang inventaris</span>
        </div>
    </section>

    <section class="masuk__form">
        <div class="masuk__dalam">
            <p class="eyebrow"><?= e(tanggal_panjang(date('Y-m-d'))) ?></p>
            <h2>Masuk ke buku</h2>
            <p class="masuk__petunjuk">Gunakan akun petugas untuk mencatat peminjaman.</p>

            <?php if ($pesan): ?>
                <div class="pesan pesan--<?= e($pesan['jenis']) ?>" role="alert">
                    <span class="pesan__tanda" aria-hidden="true">!</span>
                    <p><?= e($pesan['pesan']) ?></p>
                </div>
            <?php endif; ?>

            <form method="post" class="form" autocomplete="on">
                <input type="hidden" name="csrf" value="<?= e(token_csrf()) ?>">
                <input type="hidden" name="aksi" value="login">

                <div class="isian">
                    <label for="username">Nama pengguna</label>
                    <input type="text" id="username" name="username" required autofocus
                           autocomplete="username" placeholder="admin"
                           value="<?= e((string) ($pesan['bayangan']['username'] ?? '')) ?>">
                </div>

                <div class="isian">
                    <label for="sandi">Kata sandi</label>
                    <input type="password" id="sandi" name="sandi" required
                           autocomplete="current-password" placeholder="••••••••">
                </div>

                <button type="submit" class="tombol tombol--utama tombol--lebar">
                    Masuk ke buku
                </button>
            </form>

            <p class="akun-demo">
                Akun demo <span class="mono">admin</span> / <span class="mono">admin123</span>
            </p>
        </div>
    </section>
</main>

<?php else: ?>

<!-- ==================== Buku peminjaman ==================== -->
<header class="bar-atas">
    <div class="bar-atas__dalam">
        <div class="merek merek--kecil">
            <span class="merek__cap" aria-hidden="true">PB</span>
            <span class="merek__teks">
                <strong>Pencatat</strong>
                <span>Peminjaman Barang</span>
            </span>
        </div>

        <div class="bar-atas__kanan">
            <p class="siapa">Masuk sebagai <strong><?= e($pengguna['nama']) ?></strong></p>
            <form method="post" class="inline">
                <input type="hidden" name="csrf" value="<?= e(token_csrf()) ?>">
                <input type="hidden" name="aksi" value="logout">
                <button type="submit" class="tombol tombol--garis">Keluar</button>
            </form>
        </div>
    </div>
</header>

<main class="isi">
    <section class="kepala">
        <p class="eyebrow">Buku peminjaman &middot; <span class="mono"><?= e(tanggal_panjang(date('Y-m-d'))) ?></span></p>

        <div class="kepala__baris">
            <h1>Catatan peminjaman</h1>
            <button type="button" class="tombol tombol--utama" data-form-baru>
                Catat peminjaman
            </button>
        </div>

        <dl class="rekap">
            <div class="rekap__butir">
                <dt>Sedang dipinjam</dt>
                <dd><?= $stat['aktif'] ?></dd>
            </div>
            <div class="rekap__butir<?= $stat['terlambat'] > 0 ? ' rekap__butir--telat' : '' ?>">
                <dt>Lewat jatuh tempo</dt>
                <dd><?= $stat['terlambat'] ?></dd>
            </div>
            <div class="rekap__butir">
                <dt>Kembali bulan ini</dt>
                <dd><?= $stat['kembali_bulan_ini'] ?></dd>
            </div>
            <div class="rekap__butir">
                <dt>Seluruh catatan</dt>
                <dd><?= $stat['total'] ?></dd>
            </div>
        </dl>
    </section>

    <?php if ($pesan): ?>
        <div class="pesan pesan--<?= e($pesan['jenis']) ?>" role="status">
            <span class="pesan__tanda" aria-hidden="true"><?= $pesan['jenis'] === 'sukses' ? '✓' : '!' ?></span>
            <p><?= e($pesan['pesan']) ?></p>
            <button type="button" class="pesan__tutup" data-tutup-pesan aria-label="Tutup pesan">&times;</button>
        </div>
    <?php endif; ?>

    <section class="alat">
        <form method="get" class="cari" role="search">
            <?php if ($saring !== 'semua'): ?>
                <input type="hidden" name="status" value="<?= e($saring) ?>">
            <?php endif; ?>
            <label class="cari__label" for="q">Cari</label>
            <input type="search" id="q" name="q" value="<?= e($cari) ?>"
                   placeholder="Nama peminjam, barang, atau kode">
            <button type="submit" class="tombol tombol--garis">Cari</button>
            <?php if ($cari !== ''): ?>
                <a class="cari__hapus" href="<?= e($tautanStatus($saring)) ?>">Hapus pencarian</a>
            <?php endif; ?>
        </form>

        <nav class="tab" aria-label="Saring berdasarkan status">
            <a href="<?= e($tautanStatus('semua')) ?>" class="tab__butir<?= $saring === 'semua' ? ' tab__butir--aktif' : '' ?>">
                Semua <span class="tab__hitung"><?= $stat['total'] ?></span>
            </a>
            <a href="<?= e($tautanStatus('dipinjam')) ?>" class="tab__butir<?= $saring === 'dipinjam' ? ' tab__butir--aktif' : '' ?>">
                Dipinjam <span class="tab__hitung"><?= $stat['aktif'] ?></span>
            </a>
            <a href="<?= e($tautanStatus('terlambat')) ?>" class="tab__butir<?= $saring === 'terlambat' ? ' tab__butir--aktif' : '' ?>">
                Terlambat <span class="tab__hitung"><?= $stat['terlambat'] ?></span>
            </a>
            <a href="<?= e($tautanStatus('kembali')) ?>" class="tab__butir<?= $saring === 'kembali' ? ' tab__butir--aktif' : '' ?>">
                Kembali <span class="tab__hitung"><?= $stat['kembali_total'] ?></span>
            </a>
        </nav>
    </section>

    <section class="buku" aria-label="Daftar peminjaman">
        <?php if (!$daftar): ?>
            <div class="kosong">
                <p class="kosong__judul">
                    <?= $cari !== '' || $saring !== 'semua'
                        ? 'Tidak ada catatan yang cocok.'
                        : 'Buku ini masih kosong.' ?>
                </p>
                <p class="kosong__pesan">
                    <?= $cari !== '' || $saring !== 'semua'
                        ? 'Coba kata kunci lain, atau tampilkan semua catatan.'
                        : 'Mulai dari peminjaman pertama supaya barang gudang tidak lepas tanpa catatan.' ?>
                </p>
                <?php if ($cari !== '' || $saring !== 'semua'): ?>
                    <a class="tombol tombol--garis" href="index.php">Tampilkan semua catatan</a>
                <?php else: ?>
                    <button type="button" class="tombol tombol--utama" data-form-baru>Catat peminjaman</button>
                <?php endif; ?>
            </div>
        <?php else: ?>
            <table class="tabel">
                <caption class="sr-only">Daftar peminjaman barang beserta status dan tindakan</caption>
                <thead>
                    <tr>
                        <th scope="col" class="tabel__no">No</th>
                        <th scope="col">Peminjam</th>
                        <th scope="col">Barang</th>
                        <th scope="col">Jatuh tempo</th>
                        <th scope="col">Status</th>
                        <th scope="col" class="tabel__aksi">Tindakan</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($daftar as $i => $baris): ?>
                    <?php
                    $status = $baris['status'];
                    $telat  = 0;
                    if ($status === 'terlambat') {
                        $telat = (int) (new DateTimeImmutable($baris['tgl_jatuh_tempo']))
                            ->diff(new DateTimeImmutable('today'))->days;
                    }
                    ?>
                    <tr class="tabel__baris<?= $status === 'terlambat' ? ' tabel__baris--telat' : '' ?><?= $status === 'kembali' ? ' tabel__baris--selesai' : '' ?>">
                        <td class="tabel__no mono" data-label="No">
                            <?= str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT) ?>
                        </td>

                        <td data-label="Peminjam">
                            <div class="sel">
                                <span class="nama"><?= e($baris['peminjam']) ?></span>
                                <span class="sub mono"><?= e($baris['kode']) ?><?= $baris['divisi'] !== '' ? ' · ' . e($baris['divisi']) : '' ?></span>
                            </div>
                        </td>

                        <td data-label="Barang">
                            <div class="sel">
                                <span class="nama"><?= e($baris['barang']) ?></span>
                                <span class="sub"><?= (int) $baris['jumlah'] ?> <?= e($baris['satuan'] ?? 'unit') ?></span>
                            </div>
                        </td>

                        <td data-label="Jatuh tempo">
                            <div class="sel">
                                <span class="mono tenggat"><?= e(tanggal_pendek($baris['tgl_jatuh_tempo'])) ?></span>
                                <?php if ($status === 'terlambat'): ?>
                                    <span class="sub sub--telat"><?= $telat ?> hari lewat</span>
                                <?php elseif ($status === 'kembali'): ?>
                                    <span class="sub">kembali <?= e(tanggal_pendek($baris['tgl_kembali'])) ?></span>
                                <?php else: ?>
                                    <span class="sub">dipinjam <?= e(tanggal_pendek($baris['tgl_pinjam'])) ?></span>
                                <?php endif; ?>
                            </div>
                        </td>

                        <td data-label="Status">
                            <span class="cap cap--<?= e($status) ?>"><?= e($labelStatus[$status]) ?></span>
                        </td>

                        <td class="tabel__aksi" data-label="Tindakan">
                            <div class="aksi">
                                <button type="button" class="tautan"
                                        data-form-ubah
                                        data-id="<?= (int) $baris['id'] ?>"
                                        data-peminjam="<?= e($baris['peminjam']) ?>"
                                        data-divisi="<?= e($baris['divisi']) ?>"
                                        data-barang="<?= e($baris['barang']) ?>"
                                        data-barang_id="<?= (int) $baris['barang_id'] ?>"
                                        data-jumlah="<?= (int) $baris['jumlah'] ?>"
                                        data-tgl_pinjam="<?= e($baris['tgl_pinjam']) ?>"
                                        data-tgl_jatuh_tempo="<?= e($baris['tgl_jatuh_tempo']) ?>"
                                        data-tgl_kembali="<?= e((string) $baris['tgl_kembali']) ?>"
                                        data-catatan="<?= e($baris['catatan']) ?>"
                                        data-kode="<?= e($baris['kode']) ?>">Ubah</button>

                                <?php if ($status !== 'kembali'): ?>
                                    <form method="post" class="inline"
                                          data-konfirmasi="Tandai &quot;<?= e($baris['barang']) ?>&quot; sudah kembali hari ini?">
                                        <input type="hidden" name="csrf" value="<?= e(token_csrf()) ?>">
                                        <input type="hidden" name="aksi" value="kembalikan">
                                        <input type="hidden" name="id" value="<?= (int) $baris['id'] ?>">
                                        <button type="submit" class="tautan">Kembalikan</button>
                                    </form>
                                <?php endif; ?>

                                <form method="post" class="inline"
                                      data-konfirmasi="Hapus catatan <?= e($baris['kode']) ?>? Catatan yang dihapus tidak bisa dikembalikan.">
                                    <input type="hidden" name="csrf" value="<?= e(token_csrf()) ?>">
                                    <input type="hidden" name="aksi" value="hapus">
                                    <input type="hidden" name="id" value="<?= (int) $baris['id'] ?>">
                                    <button type="submit" class="tautan tautan--bahaya">Hapus</button>
                                </form>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>

    <footer class="kaki">
        <p>
            Menampilkan <?= count($daftar) ?> dari <?= $stat['total'] ?> catatan.
            <?php if ($stat['terlambat'] > 0): ?>
                <strong><?= $stat['terlambat'] ?> peminjaman</strong> sudah lewat jatuh tempo.
            <?php endif; ?>
        </p>
    </footer>
</main>

<!-- Dialog form catat / ubah -->
<dialog class="dialog" id="dialog-form"<?= $bayangan && $galat ? ' data-buka="1"' : '' ?>>
    <form method="post" class="dialog__isi" novalidate>
        <input type="hidden" name="csrf" value="<?= e(token_csrf()) ?>">
        <input type="hidden" name="aksi" value="simpan">
        <input type="hidden" name="id" id="f-id" value="<?= $idUbah ?>">

        <header class="dialog__kepala">
            <div>
                <p class="eyebrow">Buku peminjaman</p>
                <h2 data-judul><?= $idUbah > 0 ? 'Ubah catatan' : 'Catat peminjaman' ?></h2>
            </div>
            <button type="button" class="dialog__tutup" data-tutup aria-label="Tutup">&times;</button>
        </header>

        <div class="dialog__badan">
            <div class="isian">
                <label for="f-peminjam">Nama peminjam</label>
                <input type="text" id="f-peminjam" name="peminjam" required maxlength="80"
                       value="<?= e($nilaiIsian('peminjam')) ?>" placeholder="Contoh: Rizky Ananda">
                <?php if (isset($galat['peminjam'])): ?><p class="galat"><?= e($galat['peminjam']) ?></p><?php endif; ?>
            </div>

            <div class="isian">
                <label for="f-divisi">Divisi <span class="isian__opsi">opsional</span></label>
                <input type="text" id="f-divisi" name="divisi" maxlength="60"
                       value="<?= e($nilaiIsian('divisi')) ?>" placeholder="Contoh: Divisi Media">
                <?php if (isset($galat['divisi'])): ?><p class="galat"><?= e($galat['divisi']) ?></p><?php endif; ?>
            </div>

            <div class="isian isian--lebar">
                <label for="f-barang">Barang yang dipinjam</label>
                <?php $terpilih = (int) $nilaiIsian('barang_id'); ?>
                <select id="f-barang" name="barang_id" required>
                    <option value="">— Pilih barang yang tersedia —</option>
                    <?php foreach ($daftarBarang as $itemBarang): ?>
                        <?php
                        $punyaSendiri = $terpilih === (int) $itemBarang['id'];
                        $bisaDipilih  = (int) $itemBarang['tersedia'] > 0 || $punyaSendiri;
                        ?>
                        <option value="<?= (int) $itemBarang['id'] ?>"<?= $punyaSendiri ? ' selected' : '' ?><?= $bisaDipilih ? '' : ' disabled' ?>><?= e($itemBarang['nama']) ?> — tersedia <?= (int) $itemBarang['tersedia'] ?> <?= e($itemBarang['satuan']) ?><?= $bisaDipilih ? '' : ' (habis)' ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="petunjuk-stok" data-petunjuk-stok>Pilih barang untuk melihat sisa stok.</p>
                <?php if (isset($galat['barang_id'])): ?><p class="galat"><?= e($galat['barang_id']) ?></p><?php endif; ?>
            </div>

            <div class="isian">
                <label for="f-jumlah">Jumlah</label>
                <input type="number" id="f-jumlah" name="jumlah" min="1" max="999" step="1" required
                       value="<?= e($nilaiIsian('jumlah', '1')) ?>">
                <?php if (isset($galat['jumlah'])): ?><p class="galat"><?= e($galat['jumlah']) ?></p><?php endif; ?>
            </div>

            <div class="isian">
                <label for="f-pinjam">Tanggal pinjam</label>
                <input type="date" id="f-pinjam" name="tgl_pinjam" required
                       value="<?= e($nilaiIsian('tgl_pinjam', date('Y-m-d'))) ?>">
                <?php if (isset($galat['tgl_pinjam'])): ?><p class="galat"><?= e($galat['tgl_pinjam']) ?></p><?php endif; ?>
            </div>

            <div class="isian">
                <label for="f-tempo">Jatuh tempo</label>
                <input type="date" id="f-tempo" name="tgl_jatuh_tempo" required
                       value="<?= e($nilaiIsian('tgl_jatuh_tempo', date('Y-m-d', strtotime('+7 day')))) ?>">
                <?php if (isset($galat['tgl_jatuh_tempo'])): ?><p class="galat"><?= e($galat['tgl_jatuh_tempo']) ?></p><?php endif; ?>
            </div>

            <div class="isian">
                <label for="f-kembali">Tanggal kembali <span class="isian__opsi">kosongkan bila belum</span></label>
                <input type="date" id="f-kembali" name="tgl_kembali" value="<?= e($nilaiIsian('tgl_kembali')) ?>">
                <?php if (isset($galat['tgl_kembali'])): ?><p class="galat"><?= e($galat['tgl_kembali']) ?></p><?php endif; ?>
            </div>

            <div class="isian isian--lebar">
                <label for="f-catatan">Catatan <span class="isian__opsi">opsional</span></label>
                <input type="text" id="f-catatan" name="catatan" maxlength="255"
                       value="<?= e($nilaiIsian('catatan')) ?>" placeholder="Untuk keperluan apa barang ini dipinjam">
                <?php if (isset($galat['catatan'])): ?><p class="galat"><?= e($galat['catatan']) ?></p><?php endif; ?>
            </div>
        </div>

        <footer class="dialog__kaki">
            <button type="button" class="tombol tombol--garis" data-tutup>Batal</button>
            <button type="submit" class="tombol tombol--utama" data-simpan>Simpan catatan</button>
        </footer>
    </form>
</dialog>

<!-- Dialog konfirmasi -->
<dialog class="dialog dialog--kecil" id="dialog-konfirmasi">
    <div class="dialog__isi">
        <header class="dialog__kepala">
            <h2>Konfirmasi</h2>
        </header>
        <div class="dialog__badan">
            <p id="teks-konfirmasi" class="konfirmasi__teks"></p>
        </div>
        <footer class="dialog__kaki">
            <button type="button" class="tombol tombol--garis" id="batal-konfirmasi">Batal</button>
            <button type="button" class="tombol tombol--bahaya" id="lanjut-konfirmasi">Lanjutkan</button>
        </footer>
    </div>
</dialog>

<script type="application/json" id="data-barang"><?= json_encode($petaBarang, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script src="assets/app.js"></script>

<?php endif; ?>
</body>
</html>
