<?php
declare(strict_types=1);

/*
 * Pengaturan koneksi MySQL.
 * Nilai bawaan cocok untuk instalasi XAMPP/Laragon (user root tanpa sandi).
 * Ubah di sini bila server MySQL kamu memakai sandi.
 */
const DB_HOST = '127.0.0.1';
const DB_PORT = '3306';
const DB_NAME = 'pencatat_peminjaman';
const DB_USER = 'root';
const DB_PASS = '';

/**
 * Mengembalikan koneksi PDO tunggal. Pada pemanggilan pertama, database dan
 * tabel dibuat otomatis bila belum ada. Data yang sudah tersimpan tidak
 * pernah dihapus atau ditimpa saat halaman dibuka ulang.
 */
function db(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $opsi = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $server = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            $opsi
        );
        $server->exec(
            'CREATE DATABASE IF NOT EXISTS `' . DB_NAME . '`
             CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );

        $pdo = new PDO(
            'mysql:host=' . DB_HOST . ';port=' . DB_PORT . ';dbname=' . DB_NAME . ';charset=utf8mb4',
            DB_USER,
            DB_PASS,
            $opsi
        );
    } catch (PDOException $e) {
        gagal_koneksi($e);
    }

    siapkan_skema($pdo);

    return $pdo;
}

/** Menyiapkan tabel dan isi awal. Aman dipanggil berkali-kali. */
function siapkan_skema(PDO $pdo): void
{
    $peminjamanBaru = !tabel_ada($pdo, 'peminjaman');

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS pengguna (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            nama        VARCHAR(80)  NOT NULL,
            username    VARCHAR(40)  NOT NULL UNIQUE,
            sandi_hash  VARCHAR(255) NOT NULL,
            dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Daftar barang yang boleh dipinjam beserta stoknya.
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS barang (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            kode        VARCHAR(16)  NOT NULL UNIQUE,
            nama        VARCHAR(120) NOT NULL,
            kategori    VARCHAR(60)  NOT NULL DEFAULT \'\',
            stok        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            satuan      VARCHAR(20)  NOT NULL DEFAULT \'unit\',
            dibuat_pada DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_nama (nama)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS peminjaman (
            id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            kode            VARCHAR(24) NOT NULL UNIQUE,
            barang_id       INT UNSIGNED DEFAULT NULL,
            peminjam        VARCHAR(80) NOT NULL,
            divisi          VARCHAR(60) NOT NULL DEFAULT \'\',
            barang          VARCHAR(120) NOT NULL,
            jumlah          SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            tgl_pinjam      DATE NOT NULL,
            tgl_jatuh_tempo DATE NOT NULL,
            tgl_kembali     DATE DEFAULT NULL,
            catatan         VARCHAR(255) NOT NULL DEFAULT \'\',
            dibuat_pada     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            diubah_pada     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_jatuh_tempo (tgl_jatuh_tempo),
            INDEX idx_kembali (tgl_kembali),
            INDEX idx_barang (barang_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );

    // Akun demo. Dibuat hanya bila tabel pengguna masih kosong.
    if ((int) $pdo->query('SELECT COUNT(*) FROM pengguna')->fetchColumn() === 0) {
        $pdo->prepare('INSERT INTO pengguna (nama, username, sandi_hash) VALUES (?, ?, ?)')
            ->execute(['Petugas Gudang', 'admin', password_hash('admin123', PASSWORD_DEFAULT)]);
    }

    // Daftar barang awal. Tidak diisi ulang bila sudah ada isinya.
    if ((int) $pdo->query('SELECT COUNT(*) FROM barang')->fetchColumn() === 0) {
        isi_barang_awal($pdo);
    }

    // Database lama: tabel peminjaman sudah ada sebelum kolom barang_id dibuat.
    if (!$peminjamanBaru && !kolom_ada($pdo, 'peminjaman', 'barang_id')) {
        $pdo->exec(
            'ALTER TABLE peminjaman
                ADD COLUMN barang_id INT UNSIGNED DEFAULT NULL AFTER kode,
                ADD INDEX idx_barang (barang_id)'
        );
    }

    // Sambungkan catatan lama (yang masih berupa teks) ke daftar barang.
    lengkapi_barang_id($pdo);

    // Contoh catatan hanya untuk pemasangan baru, supaya catatan yang sudah
    // dihapus pengguna tidak muncul kembali.
    if ($peminjamanBaru) {
        contoh_catatan($pdo);
    }
}

function tabel_ada(PDO $pdo, string $tabel): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?'
    );
    $stmt->execute([DB_NAME, $tabel]);
    return (int) $stmt->fetchColumn() > 0;
}

function kolom_ada(PDO $pdo, string $tabel, string $kolom): bool
{
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) FROM information_schema.COLUMNS
          WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
    );
    $stmt->execute([DB_NAME, $tabel, $kolom]);
    return (int) $stmt->fetchColumn() > 0;
}

/** Daftar barang gudang beserta stoknya. */
function isi_barang_awal(PDO $pdo): void
{
    $barang = [
        ['Proyektor Epson EB-X06',   'Elektronik',     3,  'unit'],
        ['Laptop Lenovo ThinkPad E14', 'Komputer',     5,  'unit'],
        ['Kamera Canon EOS 200D',    'Dokumentasi',    2,  'unit'],
        ['Kabel HDMI 10 meter',      'Kabel',          8,  'batang'],
        ['Tenda lipat 3 x 3',        'Perlengkapan',   4,  'unit'],
        ['Speaker portabel JBL',     'Audio',          2,  'unit'],
        ['Router Mikrotik RB4011',   'Jaringan',       2,  'unit'],
        ['Kursi lipat',              'Furnitur',       40, 'unit'],
        ['Mikrofon wireless Shure',  'Audio',          4,  'unit'],
        ['Tripod kamera Manfrotto',  'Dokumentasi',    3,  'unit'],
        ['Layar proyektor 100 inci', 'Perlengkapan',   2,  'unit'],
        ['Stabilizer listrik 1000W', 'Elektronik',     1,  'unit'],
    ];

    $stmt = $pdo->prepare(
        'INSERT INTO barang (kode, nama, kategori, stok, satuan) VALUES (?, ?, ?, ?, ?)'
    );

    foreach ($barang as $i => [$nama, $kategori, $stok, $satuan]) {
        $stmt->execute([sprintf('BRG-%03d', $i + 1), $nama, $kategori, $stok, $satuan]);
    }
}

/** Mengambil id barang berdasarkan nama (dipakai saat mengisi contoh data). */
function id_barang(PDO $pdo, string $nama): int
{
    $stmt = $pdo->prepare('SELECT id FROM barang WHERE nama = ? LIMIT 1');
    $stmt->execute([$nama]);
    $id = $stmt->fetchColumn();

    if ($id === false) {
        throw new RuntimeException('Barang tidak ada di daftar: ' . $nama);
    }

    return (int) $id;
}

/** Beberapa catatan contoh supaya buku tidak kosong saat pertama dibuka. */
function contoh_catatan(PDO $pdo): void
{
    $hari_ini = new DateTimeImmutable('today');
    $d = static fn (int $selisih): string => $hari_ini
        ->modify(($selisih >= 0 ? '+' : '') . $selisih . ' day')
        ->format('Y-m-d');

    $contoh = [
        ['Rizky Ananda',   'Divisi Media', 'Proyektor Epson EB-X06',     1, $d(-3),  $d(-1),  null,   'Untuk rapat divisi di ruang 2A.'],
        ['Fajar Nugroho',  'Divisi Umum',  'Kabel HDMI 10 meter',        3, $d(-10), $d(-4),  null,   'Dipakai saat perbaikan layar lobi.'],
        ['Sinta Maharani', 'Divisi Acara', 'Tenda lipat 3 x 3',          2, $d(-1),  $d(6),   null,   'Persiapan bazar Sabtu depan.'],
        ['Nadia Puspita',  'Divisi Media', 'Kamera Canon EOS 200D',      1, $d(-2),  $d(3),   null,   ''],
        ['Dimas Saputra',  'Divisi IT',    'Router Mikrotik RB4011',     1, $d(-5),  $d(2),   null,   'Pengganti unit cadangan yang mati.'],
        ['Bayu Prasetyo',  'Divisi IT',    'Laptop Lenovo ThinkPad E14', 1, $d(-14), $d(-7),  $d(-8), 'Sudah dikembalikan lebih awal.'],
        ['Ayu Lestari',    'Divisi Acara', 'Speaker portabel JBL',       1, $d(-20), $d(-13), $d(-14), ''],
        ['Wulan Andini',   'Divisi Humas', 'Kursi lipat',                5, $d(-9),  $d(-2),  $d(-2), 'Dikembalikan usai acara donor darah.'],
    ];

    $stmt = $pdo->prepare(
        'INSERT INTO peminjaman
            (kode, barang_id, peminjam, divisi, barang, jumlah, tgl_pinjam, tgl_jatuh_tempo, tgl_kembali, catatan)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );

    foreach ($contoh as $i => [$peminjam, $divisi, $namaBarang, $jumlah, $pinjam, $tempo, $kembali, $catatan]) {
        $kode = sprintf('PJM-%s-%03d', substr($pinjam, 0, 4), $i + 1);
        $stmt->execute([
            $kode,
            id_barang($pdo, $namaBarang),
            $peminjam,
            $divisi,
            $namaBarang,
            $jumlah,
            $pinjam,
            $tempo,
            $kembali,
            $catatan,
        ]);
    }
}

/**
 * Catatan lama hanya menyimpan nama barang sebagai teks. Fungsi ini
 * mencocokkannya ke daftar barang; bila belum terdaftar, barang tersebut
 * ditambahkan agar catatannya tetap bisa diubah lewat dropdown.
 */
function lengkapi_barang_id(PDO $pdo): void
{
    $lama = $pdo->query(
        'SELECT id, barang, jumlah FROM peminjaman WHERE barang_id IS NULL'
    )->fetchAll();

    if (!$lama) {
        return;
    }

    $cari = $pdo->prepare('SELECT id, nama FROM barang WHERE LOWER(nama) = LOWER(?) LIMIT 1');
    $buat = $pdo->prepare(
        'INSERT INTO barang (kode, nama, kategori, stok, satuan) VALUES (?, ?, ?, ?, ?)'
    );
    $ubah = $pdo->prepare('UPDATE peminjaman SET barang_id = ?, barang = ? WHERE id = ?');
    $urut = (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM barang')->fetchColumn();

    foreach ($lama as $catatan) {
        // Nama lama kadang membawa keterangan jumlah, misal "Kursi lipat (5 unit)".
        $nama = trim(preg_replace('/\s*\(\s*\d+\s*[a-z]*\s*\)$/i', '', $catatan['barang']) ?? '');
        if ($nama === '') {
            $nama = $catatan['barang'];
        }

        $cari->execute([$nama]);
        $barang = $cari->fetch();

        if (!$barang) {
            $urut++;
            $buat->execute([
                sprintf('BRG-%03d', $urut),
                $nama,
                'Lainnya',
                max(1, (int) $catatan['jumlah']),
                'unit',
            ]);
            $barang = ['id' => (int) $pdo->lastInsertId(), 'nama' => $nama];
        }

        $ubah->execute([(int) $barang['id'], $barang['nama'], (int) $catatan['id']]);
    }
}

/** Halaman singkat bila MySQL tidak bisa dihubungi. */
function gagal_koneksi(PDOException $e): never
{
    http_response_code(500);
    $pesan = htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8');
    echo <<<HTML
    <!doctype html>
    <html lang="id">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>Database tidak terhubung</title>
        <style>
            body { margin:0; min-height:100vh; display:grid; place-items:center;
                   font:16px/1.6 system-ui, sans-serif; background:#E6E3DA; color:#16211F; padding:24px; }
            .kotak { max-width:560px; background:#FBFAF6; border:1px solid #C7C2B4;
                     border-left:4px solid #A5391F; padding:28px 30px; }
            h1 { font-size:1.4rem; margin:0 0 8px; }
            p { margin:0 0 12px; color:#43524E; }
            ul { margin:0 0 14px; padding-left:20px; color:#43524E; }
            code { font-family:ui-monospace, monospace; background:#E6E3DA; padding:1px 5px; }
            pre { background:#16211F; color:#E6E3DA; padding:12px 14px; overflow:auto; font-size:.8rem; }
        </style>
    </head>
    <body>
        <div class="kotak">
            <h1>Database belum bisa dihubungi</h1>
            <p>Halaman ini butuh MySQL/MariaDB. Coba periksa hal berikut:</p>
            <ul>
                <li>MySQL sudah dijalankan (di XAMPP: tombol Start pada modul MySQL).</li>
                <li>Nama pengguna dan sandi di <code>config/db.php</code> sudah benar.</li>
                <li>Port <code>3306</code> tidak dipakai aplikasi lain.</li>
            </ul>
            <pre>{$pesan}</pre>
        </div>
    </body>
    </html>
    HTML;
    exit;
}
