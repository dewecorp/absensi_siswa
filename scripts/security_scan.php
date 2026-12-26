<?php
/**
 * Diagnosa keamanan SIMAD (cron / manual CLI).
 *
 * Contoh cron setiap 6 jam (menit 0, jam 0/6/12/18):
 *   0 0,6,12,18 * * * /usr/bin/php /path/simad/scripts/security_scan.php >> /path/simad/cache/security_scan.log 2>&1
 *
 * Flag:
 *   --no-send   jalankan scan lokal saja, jangan kirim ke Superadmin
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/features/license.php';
require_once dirname(__DIR__) . '/features/security_diagnostics.php';

if (!function_exists('simad_security_diagnostics_run')) {
    fwrite(STDERR, "Modul diagnosa keamanan tidak tersedia.\n");
    exit(1);
}

$send = !in_array('--no-send', $argv ?? [], true);
$result = simad_security_diagnostics_run($pdo, $send);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
exit(!empty($result['ok']) || ($send === false) ? 0 : 1);
