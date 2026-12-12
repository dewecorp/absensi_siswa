<?php
/**
 * Sinkronisasi fitur SIMAD dengan Superadmin (cron / manual CLI).
 *
 * Contoh cron harian:
 *   15 2 * * * /usr/bin/php /path/simad/scripts/sync_features.php >> /path/simad/cache/feature_sync.log 2>&1
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/database.php';

if (!function_exists('simad_feature_sync')) {
    fwrite(STDERR, "Modul fitur tidak tersedia.\n");
    exit(1);
}

$result = simad_feature_sync($pdo);
echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
exit((!empty($result['manifest']['ok']) && !empty($result['config']['ok'])) ? 0 : 1);
