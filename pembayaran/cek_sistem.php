<?php
/**
 * Diagnosa modul Pembayaran untuk hosting.
 * Buka sekali: https://domain/pembayaran/cek_sistem.php
 * Hapus file ini setelah selesai.
 */
require_once __DIR__ . '/config/config.php';

header('Content-Type: text/plain; charset=utf-8');
@set_time_limit(120);
@ini_set('display_errors', '1');
error_reporting(E_ALL);

if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}

// Versi file helper di hosting bisa lebih lama dari halaman. Diagnosa tetap
// jalan dengan fallback lokal, dan status versi helper dilaporkan di output.
$helper_ok = function_exists('pembayaran_nama_siswa_sql');
if (!$helper_ok) {
    function pembayaran_kolom_siswa_ada($koneksi, $kolom) {
        static $cache = [];
        $kolom = preg_replace('/[^a-z0-9_]/i', '', (string) $kolom);
        if (!isset($cache[$kolom])) {
            $q = mysqli_query($koneksi, "SHOW COLUMNS FROM tb_siswa LIKE '$kolom'");
            $cache[$kolom] = ($q && mysqli_num_rows($q) > 0);
        }
        return $cache[$kolom];
    }
    function pembayaran_nama_siswa_sql($koneksi, $alias = 's') {
        $alias = preg_replace('/[^a-z0-9_]/i', '', (string) $alias) ?: 's';
        return $alias . '.' . (pembayaran_kolom_siswa_ada($koneksi, 'nama') ? 'nama' : 'nama_siswa');
    }
}

$out = [];
$line = function ($text = '') use (&$out) {
    $out[] = $text;
};

$line('=== DIAGNOSA PEMBAYARAN ===');
$line('Waktu        : ' . date('Y-m-d H:i:s'));
$line('PHP          : ' . PHP_VERSION . ' (' . PHP_SAPI . ')');
$line('Host         : ' . ($_SERVER['HTTP_HOST'] ?? '-'));
$line('DB_NAME      : ' . DB_NAME);
$line('DB_HOST      : ' . DB_HOST);
$line('mysqli       : ' . (function_exists('mysqli_connect') ? 'ada' : 'TIDAK ADA'));
$line('pdo_mysql    : ' . (extension_loaded('pdo_mysql') ? 'ada' : 'TIDAK ADA'));
$line('memory_limit : ' . ini_get('memory_limit'));
$line('max_exec     : ' . ini_get('max_execution_time'));
$line('Server MySQL : ' . mysqli_get_server_info($koneksi));
$line('File helper  : ' . __DIR__ . '/include/laporan_helper.php');
$line('Helper baru  : ' . ($helper_ok ? 'ADA' : 'TIDAK ADA - file laporan_helper.php di hosting masih versi lama'));
$line();

$line('=== TABEL WAJIB ===');
$tables = ['tb_siswa', 'tb_kelas', 'pembayaran', 'pembayaran_arsip', 'jenis_bayar', 'pengaturan', 'pengguna', 'siswa', 'kelas'];
foreach ($tables as $t) {
    $q = mysqli_query($koneksi, "SELECT COUNT(*) AS n FROM `$t`");
    if ($q) {
        $n = (int) (mysqli_fetch_assoc($q)['n'] ?? 0);
        $line(sprintf('%-18s : ADA (%d baris)', $t, $n));
    } else {
        $line(sprintf('%-18s : TIDAK ADA / ERROR -> %s', $t, mysqli_error($koneksi)));
    }
}
$line();

$line('=== KOLOM tb_siswa ===');
$q = mysqli_query($koneksi, 'SHOW COLUMNS FROM tb_siswa');
$cols = [];
if ($q) {
    while ($r = mysqli_fetch_assoc($q)) {
        $cols[] = $r['Field'];
        $line(sprintf('%-20s %-28s %s', $r['Field'], $r['Type'], $r['Extra']));
    }
} else {
    $line('ERROR -> ' . mysqli_error($koneksi));
}
$line();
$line('Kolom `nama`      : ' . (in_array('nama', $cols, true) ? 'ADA' : 'TIDAK ADA (pakai nama_siswa)'));
$line('Kolom `tahun_masuk`: ' . (in_array('tahun_masuk', $cols, true) ? 'ADA' : 'TIDAK ADA'));
$line('Kolom `tanggal_masuk`: ' . (in_array('tanggal_masuk', $cols, true) ? 'ADA' : 'TIDAK ADA'));
$line();

$line('=== KOLOM pembayaran ===');
$q = mysqli_query($koneksi, 'SHOW COLUMNS FROM pembayaran');
if ($q) {
    $pcols = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $pcols[] = $r['Field'];
    }
    $line('tahun_ajaran : ' . (in_array('tahun_ajaran', $pcols, true) ? 'ADA' : 'TIDAK ADA'));
    $line('Total kolom  : ' . count($pcols));
} else {
    $line('ERROR -> ' . mysqli_error($koneksi));
}
$line();

$line('=== UJI CACHE / TAGIHAN ===');
$t0 = microtime(true);
try {
    $c = pembayaran_cache_load($koneksi);
    $line('Cache load   : OK, siswa=' . count($c['siswa']) . ', jenis=' . count($c['jenis']) . ', rekap=' . count($c['bayar']));
    $line('Tahun aktif  : ' . ($c['tahun_aktif'] ?? '-'));
} catch (Throwable $e) {
    $line('Cache load   : ERROR -> ' . $e->getMessage());
}
$line('Waktu cache  : ' . round(microtime(true) - $t0, 3) . ' s');
$line();

$t1 = microtime(true);
$q = mysqli_query($koneksi, 'SELECT nisn FROM tb_siswa ORDER BY nisn LIMIT 1');
$nisn = $q ? (string) (mysqli_fetch_assoc($q)['nisn'] ?? '') : '';
if ($nisn !== '') {
    try {
        $tahun = get_tahun_ajaran_aktif($koneksi);
        $hasil = cek_tagihan_tunggakan($koneksi, $nisn, $tahun);
        $line('Uji tagihan  : OK nisn=' . $nisn . ' tahun=' . $tahun . ' jenis=' . (is_array($hasil) ? count($hasil) : 0));
    } catch (Throwable $e) {
        $line('Uji tagihan  : ERROR -> ' . $e->getMessage());
    }
} else {
    $line('Uji tagihan  : dilewati (tidak ada siswa)');
}
$line('Waktu tagihan: ' . round(microtime(true) - $t1, 3) . ' s');
$line();

$line('=== UJI QUERY HALAMAN ===');
$uji = [
    'ringkasan daftar siswa' => "SELECT s.nisn, " . pembayaran_nama_siswa_sql($koneksi, 's') . " AS nama, k.nama_kelas FROM tb_siswa s JOIN tb_kelas k ON s.id_kelas = k.id_kelas ORDER BY k.nama_kelas ASC, " . pembayaran_nama_siswa_sql($koneksi, 's') . " ASC",
    'riwayat pembayaran' => "SELECT pembayaran.no_transaksi, " . pembayaran_nama_siswa_sql($koneksi, 'tb_siswa') . " AS nama FROM pembayaran JOIN tb_siswa ON pembayaran.nisn = tb_siswa.nisn JOIN tb_kelas ON tb_siswa.id_kelas = tb_kelas.id_kelas JOIN jenis_bayar ON pembayaran.id_jenis_bayar = jenis_bayar.id_jenis_bayar JOIN pengguna ON pembayaran.id_petugas = pengguna.id_pengguna ORDER BY pembayaran.created_at DESC",
];
foreach ($uji as $label => $sql) {
    $q = mysqli_query($koneksi, $sql);
    if ($q) {
        $line(sprintf('%-24s : OK (%d baris)', $label, mysqli_num_rows($q)));
    } else {
        $line(sprintf('%-24s : ERROR -> %s', $label, mysqli_error($koneksi)));
    }
}
$line();
$line('Selesai. Total waktu: ' . round(microtime(true) - $t0, 3) . ' s');

echo implode("\n", $out);
