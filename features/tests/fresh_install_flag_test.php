<?php
// Self-check: pembersihan data hanya untuk instalasi baru (belum ada lisensi).
require_once __DIR__ . '/../license_reset.php';

$fail = 0;
$check = static function (string $label, bool $ok) use (&$fail): void {
    echo ($ok ? '[OK]   ' : '[FAIL] ') . $label . PHP_EOL;
    if (!$ok) $fail++;
};

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Tabel lisensi belum ada -> dianggap sudah pernah aktivasi (data aman).
$check('tb_app_license tidak ada -> ever_activated true', simad_license_ever_activated($pdo) === true);

$pdo->exec('CREATE TABLE tb_app_license (id INTEGER PRIMARY KEY, status TEXT)');
$check('tabel lisensi kosong -> ever_activated false', simad_license_ever_activated($pdo) === false);

$pdo->exec("INSERT INTO tb_app_license (id, status) VALUES (1, 'active')");
$check('ada lisensi -> ever_activated true', simad_license_ever_activated($pdo) === true);

// Flag manual tetap berfungsi sebagai paksa ulang.
$flag = dirname(__DIR__, 2) . '/cache/fresh_install.flag';
if (is_file($flag)) @unlink($flag);
putenv('SIMAD_FRESH_INSTALL');
$check('tanpa flag -> fresh_install_requested false', simad_license_fresh_install_requested() === false);
file_put_contents($flag, '1');
$check('dengan flag -> fresh_install_requested true', simad_license_fresh_install_requested() === true);
@unlink($flag);

exit($fail === 0 ? 0 : 1);
