<?php
// Diagnosa sementara: cek sumber nama kepala madrasah. Hapus setelah selesai.
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/functions.php';
if (session_status() === PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin', 'kepala_madrasah'])) { die('Login sebagai admin dulu, lalu buka halaman ini.'); }

header('Content-Type: text/plain; charset=utf-8');

echo "SIMAD DIAGNOSA KEPALA\n";
echo "=====================\n\n";

echo "[1] Versi file config/functions.php\n";
echo "    mtime : " . date('Y-m-d H:i:s', filemtime(__DIR__ . '/config/functions.php')) . "\n";
echo "    md5   : " . md5_file(__DIR__ . '/config/functions.php') . "\n";
echo "    getKepalaMadrasahAktif() ada: " . (function_exists('getKepalaMadrasahAktif') ? 'YA' : 'TIDAK (file lama!)') . "\n\n";

echo "[2] Kolom tb_profil_madrasah (nilai tersimpan)\n";
try {
    $row = $pdo->query("SELECT * FROM tb_profil_madrasah LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach (['id', 'id_kepala', 'kepala_madrasah', 'nama_kepala', 'id_bendahara'] as $k) {
        if (array_key_exists($k, $row)) {
            echo "    " . $k . " = " . var_export($row[$k], true) . "\n";
        }
    }
} catch (Throwable $e) {
    echo "    ERROR: " . $e->getMessage() . "\n";
}
echo "\n";

echo "[3] Guru yang dikenali sebagai kepala\n";
try {
    $k = getKepalaMadrasahAktif($pdo);
    echo "    hasil: " . var_export($k, true) . "\n";
} catch (Throwable $e) {
    echo "    ERROR: " . $e->getMessage() . "\n";
}
echo "\n";

echo "[4] Semua jabatan guru\n";
try {
    foreach ($pdo->query("SELECT id_guru, nama_guru, jabatan FROM tb_guru ORDER BY id_guru") as $r) {
        echo "    " . $r['id_guru'] . " | " . $r['nama_guru'] . " | [" . $r['jabatan'] . "]\n";
    }
} catch (Throwable $e) {
    echo "    ERROR: " . $e->getMessage() . "\n";
}
echo "\n";

echo "[5] Hasil getSchoolProfile()\n";
try {
    $p = getSchoolProfile($pdo);
    foreach (['id_kepala', 'nama_kepala', 'kepala_madrasah'] as $k) {
        echo "    " . $k . " = " . var_export($p[$k] ?? null, true) . "\n";
    }
} catch (Throwable $e) {
    echo "    ERROR: " . $e->getMessage() . "\n";
}
echo "\n";

echo "[6] Hasil setelah sinkron (baca ulang dari DB)\n";
try {
    $row = $pdo->query("SELECT id_kepala, kepala_madrasah FROM tb_profil_madrasah LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    echo "    " . var_export($row, true) . "\n";
} catch (Throwable $e) {
    echo "    ERROR: " . $e->getMessage() . "\n";
}
