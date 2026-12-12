<?php
/**
 * Kirim heartbeat metadata operasional SIMAD ke Superadmin (cron / manual CLI).
 *
 * Contoh cron harian:
 *   0 3 * * * /usr/bin/php /path/simad/scripts/heartbeat.php >> /path/simad/cache/heartbeat.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/features/license.php';

if (!function_exists('simad_license_heartbeat')) {
    fwrite(STDERR, "Modul heartbeat tidak tersedia.\n");
    exit(1);
}

$result = simad_license_heartbeat($pdo, false);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
exit(!empty($result['ok']) ? 0 : 1);
