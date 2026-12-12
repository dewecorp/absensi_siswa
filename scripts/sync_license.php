<?php
/**
 * Sinkronisasi lisensi + paket/fitur SIMAD dengan Superadmin (cron / manual CLI).
 *
 * Contoh cron harian:
 *   30 2 * * * /usr/bin/php /path/simad/scripts/sync_license.php >> /path/simad/cache/license_sync.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/features/license.php';

if (!function_exists('simad_license_sync')) {
    fwrite(STDERR, "Modul lisensi tidak tersedia.\n");
    exit(1);
}

$result = simad_license_sync($pdo, ['type' => 'cron', 'id' => '', 'name' => 'Cron'], false);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
exit(!empty($result['ok']) ? 0 : 1);
