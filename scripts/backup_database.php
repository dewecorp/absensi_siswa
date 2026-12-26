<?php
/**
 * Backup database SIMAD lokal (CLI/cron).
 *
 * Contoh cron harian:
 *   0 2 * * * /usr/bin/php /path/simad/scripts/backup_database.php >> /path/simad/cache/backup_database.log 2>&1
 *
 * Opsi:
 *   --force           Jalankan backup walau jadwal belum jatuh tempo / otomatis dimatikan.
 *   --label=manual    Label sumber backup (default: cron).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/database.php';
require_once dirname(__DIR__) . '/features/database_backup.php';

if (!function_exists('simad_db_backup_run')) {
    fwrite(STDERR, "Modul backup database tidak tersedia.\n");
    exit(1);
}

$force = false;
$label = 'cron';
foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--force') {
        $force = true;
    } elseif (str_starts_with($arg, '--label=')) {
        $label = preg_replace('/[^a-z0-9_-]/i', '', substr($arg, 8)) ?: 'cron';
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Penggunaan: php scripts/backup_database.php [--force] [--label=manual]\n";
        exit(0);
    }
}

try {
    if ($force) {
        $result = simad_db_backup_run($pdo, ['label' => $label === 'cron' ? 'cli' : $label]);
    } else {
        $result = simad_db_backup_auto_run($pdo);
        if ($result === null) {
            $settings = simad_db_backup_settings();
            $result = [
                'ok' => true,
                'skipped' => true,
                'message' => empty($settings['enabled'])
                    ? 'Backup otomatis dinonaktifkan.'
                    : 'Backup belum jatuh tempo atau baru dicoba; gunakan --force untuk memaksa.',
            ];
        }
    }
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => 'exception', 'message' => $e->getMessage()];
}

echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . PHP_EOL;
exit(!empty($result['ok']) ? 0 : 1);
