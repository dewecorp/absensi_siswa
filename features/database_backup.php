<?php
/**
 * Backup & restore database lokal SIMAD.
 *
 * Tujuan: menyediakan salinan database yang aman dan otomatis sebelum
 * perubahan besar/update, serta jalur pemulihan jika terjadi masalah pada
 * instalasi client. File backup disimpan di backups/database (diblokir web)
 * dan tidak pernah dikirim ke Superadmin; hanya metadata status yang
 * dilaporkan lewat heartbeat.
 */

if (!defined('SIMAD_DB_BACKUP_DEFAULT_INTERVAL_HOURS')) {
    define('SIMAD_DB_BACKUP_DEFAULT_INTERVAL_HOURS', 24);
}
if (!defined('SIMAD_DB_BACKUP_DEFAULT_RETENTION')) {
    define('SIMAD_DB_BACKUP_DEFAULT_RETENTION', 7);
}

if (!function_exists('simad_db_backup_root')) {
    function simad_db_backup_root(): string
    {
        return dirname(__DIR__);
    }
}

if (!function_exists('simad_db_backup_dir')) {
    function simad_db_backup_dir(): string
    {
        return simad_db_backup_root() . DIRECTORY_SEPARATOR . 'backups' . DIRECTORY_SEPARATOR . 'database';
    }
}

if (!function_exists('simad_db_backup_cache_dir')) {
    function simad_db_backup_cache_dir(): string
    {
        return simad_db_backup_root() . DIRECTORY_SEPARATOR . 'cache';
    }
}

if (!function_exists('simad_db_backup_status_file')) {
    function simad_db_backup_status_file(): string
    {
        return simad_db_backup_cache_dir() . DIRECTORY_SEPARATOR . 'database_backup_status.json';
    }
}

if (!function_exists('simad_db_backup_settings_file')) {
    function simad_db_backup_settings_file(): string
    {
        return simad_db_backup_cache_dir() . DIRECTORY_SEPARATOR . 'database_backup_settings.json';
    }
}

if (!function_exists('simad_db_backup_format_bytes')) {
    function simad_db_backup_format_bytes(int $size, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = max(0, $size);
        $i = 0;
        while ($value >= 1024 && $i < count($units) - 1) {
            $value /= 1024;
            $i++;
        }
        return round($value, $precision) . ' ' . $units[$i];
    }
}

if (!function_exists('simad_db_backup_write_json')) {
    function simad_db_backup_write_json(string $file, array $data): bool
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            return false;
        }
        $ok = @file_put_contents($tmp, $json, LOCK_EX) !== false;
        if ($ok) {
            $ok = @rename($tmp, $file);
        }
        if (!$ok) {
            @unlink($tmp);
        }
        return $ok;
    }
}

if (!function_exists('simad_db_backup_ensure_storage')) {
    function simad_db_backup_ensure_storage(): bool
    {
        $dir = simad_db_backup_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "Options -Indexes\n\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n",
                LOCK_EX
            );
        }
        $index = $dir . DIRECTORY_SEPARATOR . 'index.html';
        if (!is_file($index)) {
            @file_put_contents($index, '');
        }
        return true;
    }
}

if (!function_exists('simad_db_backup_settings')) {
    function simad_db_backup_settings(): array
    {
        $defaults = [
            'enabled' => true,
            'interval_hours' => SIMAD_DB_BACKUP_DEFAULT_INTERVAL_HOURS,
            'retention_count' => SIMAD_DB_BACKUP_DEFAULT_RETENTION,
        ];
        $file = simad_db_backup_settings_file();
        if (is_file($file)) {
            $decoded = json_decode((string) @file_get_contents($file), true);
            if (is_array($decoded)) {
                $enabledRaw = $decoded['enabled'] ?? true;
                $enabled = is_bool($enabledRaw)
                    ? $enabledRaw
                    : !in_array(strtolower((string) $enabledRaw), ['0', 'false', 'no', 'off', ''], true);
                $defaults['enabled'] = $enabled;
                $defaults['interval_hours'] = max(1, min(168, (int) ($decoded['interval_hours'] ?? $defaults['interval_hours'])));
                $defaults['retention_count'] = max(1, min(60, (int) ($decoded['retention_count'] ?? $defaults['retention_count'])));
            }
        }
        // Environment opsional untuk deployment yang mengatur jadwal dari server.
        $envInterval = trim((string) getenv('SIMAD_BACKUP_INTERVAL_HOURS'));
        if ($envInterval !== '' && is_numeric($envInterval)) {
            $defaults['interval_hours'] = max(1, min(168, (int) $envInterval));
        }
        $envRetention = trim((string) getenv('SIMAD_BACKUP_RETENTION'));
        if ($envRetention !== '' && is_numeric($envRetention)) {
            $defaults['retention_count'] = max(1, min(60, (int) $envRetention));
        }
        return $defaults;
    }
}

if (!function_exists('simad_db_backup_save_settings')) {
    function simad_db_backup_save_settings(array $input): array
    {
        $settings = [
            'enabled' => !empty($input['enabled']),
            'interval_hours' => max(1, min(168, (int) ($input['interval_hours'] ?? SIMAD_DB_BACKUP_DEFAULT_INTERVAL_HOURS))),
            'retention_count' => max(1, min(60, (int) ($input['retention_count'] ?? SIMAD_DB_BACKUP_DEFAULT_RETENTION))),
        ];
        simad_db_backup_write_json(simad_db_backup_settings_file(), $settings);
        return simad_db_backup_settings();
    }
}

if (!function_exists('simad_db_backup_read_status')) {
    function simad_db_backup_read_status(): ?array
    {
        $file = simad_db_backup_status_file();
        if (!is_file($file)) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($file), true);
        return is_array($decoded) ? $decoded : null;
    }
}

if (!function_exists('simad_db_backup_write_status')) {
    function simad_db_backup_write_status(array $status): void
    {
        simad_db_backup_write_json(simad_db_backup_status_file(), $status);
    }
}

if (!function_exists('simad_db_backup_list')) {
    function simad_db_backup_list(): array
    {
        $dir = simad_db_backup_dir();
        if (!is_dir($dir)) {
            return [];
        }
        $entries = @scandir($dir);
        if (!is_array($entries)) {
            return [];
        }
        $files = [];
        foreach ($entries as $entry) {
            if (!preg_match('/^simad-db-\d{8}-\d{6}(?:-[a-f0-9]{6})?\.sql$/', $entry)) {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (!is_file($path)) {
                continue;
            }
            $size = (int) @filesize($path);
            $mtime = (int) @filemtime($path);
            $files[] = [
                'file' => $entry,
                'path' => $path,
                'size' => $size,
                'size_mb' => round($size / 1048576, 2),
                'size_label' => simad_db_backup_format_bytes($size),
                'created_at' => date('Y-m-d H:i:s', $mtime > 0 ? $mtime : time()),
                'mtime' => $mtime,
            ];
        }
        usort($files, static function (array $a, array $b): int {
            $byTime = ($b['mtime'] ?? 0) <=> ($a['mtime'] ?? 0);
            return $byTime !== 0 ? $byTime : strcmp((string) $b['file'], (string) $a['file']);
        });
        return $files;
    }
}

if (!function_exists('simad_db_backup_list_stats')) {
    function simad_db_backup_list_stats(): array
    {
        $list = simad_db_backup_list();
        $total = 0;
        foreach ($list as $item) {
            $total += (int) ($item['size'] ?? 0);
        }
        return [
            'list' => $list,
            'count' => count($list),
            'total_size_bytes' => $total,
            'total_size_label' => simad_db_backup_format_bytes($total),
        ];
    }
}

if (!function_exists('simad_db_backup_lock')) {
    function simad_db_backup_lock()
    {
        $dir = simad_db_backup_cache_dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents(
                $htaccess,
                "Options -Indexes\n\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n",
                LOCK_EX
            );
        }
        $fh = @fopen($dir . DIRECTORY_SEPARATOR . 'database_backup.lock', 'c');
        if (!is_resource($fh)) {
            return null;
        }
        if (!@flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return false;
        }
        return $fh;
    }
}

if (!function_exists('simad_db_backup_unlock')) {
    function simad_db_backup_unlock($lock): void
    {
        if (is_resource($lock)) {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }
}

if (!function_exists('simad_db_backup_sanitize_error')) {
    function simad_db_backup_sanitize_error(string $text): string
    {
        $pass = defined('DB_PASS') ? (string) DB_PASS : '';
        if ($pass !== '') {
            $text = str_replace($pass, '***', $text);
        }
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        return mb_substr($text, 0, 600);
    }
}

if (!function_exists('simad_db_backup_find_binary')) {
    function simad_db_backup_find_binary(string $envName, string $name): string
    {
        $fromEnv = trim((string) getenv($envName));
        if ($fromEnv !== '' && is_file($fromEnv)) {
            return $fromEnv;
        }
        $candidates = [];
        $roots = array_filter(array_unique([
            trim((string) getenv('LARAGON_ROOT')),
            'D:/laragon',
            'C:/laragon',
            'C:/xampp',
            'D:/xampp',
        ]));
        foreach ($roots as $root) {
            $root = rtrim(str_replace('\\', '/', $root), '/');
            $patterns = [
                $root . '/bin/mysql/*/bin/' . $name . '.exe',
                $root . '/bin/mysql/*/bin/' . $name,
                $root . '/mysql/bin/' . $name . '.exe',
                $root . '/mysql/bin/' . $name,
            ];
            foreach ($patterns as $pattern) {
                $matches = glob($pattern) ?: [];
                rsort($matches);
                foreach ($matches as $match) {
                    if (is_file($match)) {
                        $candidates[] = $match;
                    }
                }
            }
        }
        foreach (['/usr/bin', '/usr/local/bin', '/usr/local/mysql/bin', '/opt/mysql/bin'] as $binDir) {
            $path = $binDir . '/' . $name;
            if (is_file($path) && (DIRECTORY_SEPARATOR === '\\' || is_executable($path))) {
                $candidates[] = $path;
            }
        }
        if (function_exists('exec')) {
            try {
                $output = [];
                $code = 1;
                if (DIRECTORY_SEPARATOR === '\\') {
                    @exec('where ' . escapeshellarg($name) . ' 2>NUL', $output, $code);
                } else {
                    @exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null', $output, $code);
                }
                if ($code === 0 && !empty($output[0])) {
                    $found = trim((string) $output[0]);
                    if (is_file($found)) {
                        $candidates[] = $found;
                    }
                }
            } catch (Throwable $e) {
                // abaikan; cari kandidat berikutnya
            }
        }
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }
        return '';
    }
}

if (!function_exists('simad_db_backup_credentials_file')) {
    function simad_db_backup_credentials_file(): ?string
    {
        $host = defined('DB_HOST') ? trim((string) DB_HOST) : 'localhost';
        $user = defined('DB_USER') ? (string) DB_USER : '';
        $pass = defined('DB_PASS') ? (string) DB_PASS : '';
        $port = null;
        if (preg_match('/^(\[[^\]]+\]|[^:]+):(\d+)$/', $host, $m)) {
            $host = $m[1];
            $port = $m[2];
        }
        $quote = static function (string $value): string {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
        };
        $content = "[client]\nhost=" . $quote($host) . "\n";
        if ($port !== null) {
            $content .= 'port=' . (int) $port . "\n";
        }
        $content .= 'user=' . $quote($user) . "\n";
        $content .= 'password=' . $quote($pass) . "\n";
        $file = @tempnam(sys_get_temp_dir(), 'simad-db-');
        if ($file === false || $file === '') {
            return null;
        }
        @chmod($file, 0600);
        if (@file_put_contents($file, $content, LOCK_EX) === false) {
            @unlink($file);
            return null;
        }
        return $file;
    }
}

if (!function_exists('simad_db_backup_timeout')) {
    function simad_db_backup_timeout(): int
    {
        $env = trim((string) getenv('SIMAD_BACKUP_TIMEOUT'));
        $timeout = $env !== '' && is_numeric($env) ? (int) $env : 300;
        return max(30, min(3600, $timeout));
    }
}

if (!function_exists('simad_db_backup_process')) {
    /**
     * Jalankan proses CLI tanpa shell injection dan tanpa password di argumen.
     *
     * @return array{started:bool,exit:int,timed_out:bool,stderr:string}
     */
    function simad_db_backup_process(array $args, string $stdoutTarget, ?string $stdinFile, int $timeout): array
    {
        if (!function_exists('proc_open')) {
            return ['started' => false, 'exit' => 127, 'timed_out' => false, 'stderr' => 'proc_open_unavailable'];
        }
        $descriptors = [
            0 => $stdinFile !== null && $stdinFile !== '' ? ['file', $stdinFile, 'r'] : ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $stdoutTarget, 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        try {
            if (PHP_VERSION_ID >= 70400) {
                $proc = @proc_open($args, $descriptors, $pipes, simad_db_backup_root());
            } else {
                $command = implode(' ', array_map('escapeshellarg', $args));
                $proc = @proc_open($command, $descriptors, $pipes, simad_db_backup_root());
            }
        } catch (Throwable $e) {
            return ['started' => false, 'exit' => 127, 'timed_out' => false, 'stderr' => $e->getMessage()];
        }
        if (!is_resource($proc)) {
            return ['started' => false, 'exit' => 127, 'timed_out' => false, 'stderr' => 'proc_open_failed'];
        }
        $stderr = '';
        $exitCode = null;
        $timedOut = false;
        $start = microtime(true);
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            @stream_set_blocking($pipes[2], false);
        }
        while (true) {
            if (isset($pipes[2]) && is_resource($pipes[2])) {
                $chunk = @stream_get_contents($pipes[2]);
                if (is_string($chunk) && $chunk !== '') {
                    $stderr .= $chunk;
                }
            }
            $status = @proc_get_status($proc);
            if (!is_array($status) || empty($status['running'])) {
                $exitCode = is_array($status) ? (int) ($status['exitcode'] ?? -1) : -1;
                break;
            }
            if ((microtime(true) - $start) > $timeout) {
                $timedOut = true;
                @proc_terminate($proc);
                usleep(200000);
                @proc_terminate($proc, 9);
                break;
            }
            usleep(50000);
        }
        if (isset($pipes[2]) && is_resource($pipes[2])) {
            $rest = @stream_get_contents($pipes[2]);
            if (is_string($rest) && $rest !== '') {
                $stderr .= $rest;
            }
            @fclose($pipes[2]);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                @fclose($pipe);
            }
        }
        $closeCode = @proc_close($proc);
        if ($timedOut) {
            $exitCode = 124;
            $stderr .= ' timeout';
        } elseif ($exitCode === null || $exitCode < 0) {
            $exitCode = (int) $closeCode;
        }
        return [
            'started' => true,
            'exit' => (int) $exitCode,
            'timed_out' => $timedOut,
            'stderr' => simad_db_backup_sanitize_error($stderr),
        ];
    }
}

if (!function_exists('simad_db_backup_validate_file')) {
    function simad_db_backup_validate_file(string $path): bool
    {
        clearstatcache(true, $path);
        if (!is_file($path) || (int) @filesize($path) <= 0) {
            return false;
        }
        $fh = @fopen($path, 'rb');
        if (!is_resource($fh)) {
            return false;
        }
        $head = (string) @fread($fh, 8192);
        @fclose($fh);
        if ($head === '') {
            return false;
        }
        if (stripos($head, 'CREATE TABLE') !== false || stripos($head, 'INSERT INTO') !== false) {
            return true;
        }
        $trimmed = ltrim($head);
        if (preg_match('/^--\s*(MySQL|MariaDB)\s+dump/i', $trimmed) === 1) {
            return true;
        }
        return str_starts_with($trimmed, '--') && stripos($head, 'backup') !== false;
    }
}

if (!function_exists('simad_db_backup_dump_pdo')) {
    function simad_db_backup_dump_pdo(PDO $pdo, string $target): array
    {
        $fh = @fopen($target, 'wb');
        if (!is_resource($fh)) {
            throw new RuntimeException('backup_open_failed');
        }
        $bufferedBefore = null;
        $tables = 0;
        try {
            // PHP 8.5 men-deprecate PDO::MYSQL_ATTR_*; penggantinya Pdo\Mysql::ATTR_*.
            // Guard ini tetap jalan di PHP lama (termasuk hosting < 8.5).
            $bufAttr = defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
                ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY
                : (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') ? \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY : null);
            if ($bufAttr !== null) {
                try {
                    $bufferedBefore = $pdo->getAttribute($bufAttr);
                    $pdo->setAttribute($bufAttr, false);
                } catch (Throwable $e) {
                    $bufferedBefore = null;
                }
            }
            $dbName = defined('DB_NAME') ? (string) DB_NAME : '';
            $head = "-- SIMAD database backup\n-- Database: " . $dbName . "\n-- Generated: " . date('c') . "\n"
                . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n";
            if (@fwrite($fh, $head) === false) {
                throw new RuntimeException('db_backup_failed');
            }
            $tableRows = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
            foreach ($tableRows as $row) {
                $table = (string) ($row[0] ?? '');
                $type = strtoupper((string) ($row[1] ?? ''));
                if ($table === '' || ($type !== '' && $type !== 'BASE TABLE')) {
                    continue;
                }
                $safe = str_replace('`', '``', $table);
                $createStmt = $pdo->query('SHOW CREATE TABLE `' . $safe . '`');
                $createRow = $createStmt ? $createStmt->fetch(PDO::FETCH_NUM) : false;
                if ($createStmt) {
                    $createStmt->closeCursor();
                }
                $createSql = is_array($createRow) ? (string) ($createRow[1] ?? '') : '';
                if ($createSql === '') {
                    continue;
                }
                if (@fwrite($fh, "\nDROP TABLE IF EXISTS `" . $safe . "`;\n" . $createSql . ";\n") === false) {
                    throw new RuntimeException('db_backup_failed');
                }
                $rows = $pdo->query('SELECT * FROM `' . $safe . '`');
                if ($rows) {
                    while ($data = $rows->fetch(PDO::FETCH_ASSOC)) {
                        $columns = array_keys($data);
                        $quotedColumns = array_map(static fn ($c) => '`' . str_replace('`', '``', (string) $c) . '`', $columns);
                        $values = [];
                        foreach ($data as $value) {
                            if ($value === null) {
                                $values[] = 'NULL';
                            } else {
                                $values[] = $pdo->quote((string) $value);
                            }
                        }
                        $sql = 'INSERT INTO `' . $safe . '` (' . implode(',', $quotedColumns) . ') VALUES (' . implode(',', $values) . ");\n";
                        if (@fwrite($fh, $sql) === false) {
                            throw new RuntimeException('db_backup_failed');
                        }
                    }
                    $rows->closeCursor();
                }
                $tables++;
            }
            if (@fwrite($fh, "\nSET FOREIGN_KEY_CHECKS=1;\n-- Backup selesai\n") === false) {
                throw new RuntimeException('db_backup_failed');
            }
        } catch (Throwable $e) {
            if ($bufferedBefore !== null) {
                try {
                    $pdo->setAttribute($bufAttr, $bufferedBefore);
                } catch (Throwable $ignore) {
                }
            }
            @fclose($fh);
            @unlink($target);
            throw $e;
        }
        if ($bufferedBefore !== null) {
            try {
                $pdo->setAttribute($bufAttr, $bufferedBefore);
            } catch (Throwable $ignore) {
            }
        }
        if (!@fflush($fh)) {
            @fclose($fh);
            @unlink($target);
            throw new RuntimeException('db_backup_failed');
        }
        @fclose($fh);
        return ['tables' => $tables];
    }
}

if (!function_exists('simad_db_backup_prune')) {
    function simad_db_backup_prune(int $retention, string $keepFile = ''): int
    {
        $retention = max(1, min(60, $retention));
        $list = simad_db_backup_list();
        $pruned = 0;
        foreach ($list as $index => $item) {
            $file = (string) ($item['file'] ?? '');
            if ($file === '' || $file === $keepFile) {
                continue;
            }
            if ($index < $retention) {
                continue;
            }
            $path = (string) ($item['path'] ?? '');
            if ($path !== '' && @unlink($path)) {
                $pruned++;
            }
        }
        // Bersihkan sisa file sementara yang gagal/terhenti.
        $stale = glob(simad_db_backup_dir() . DIRECTORY_SEPARATOR . '.backup-*.part') ?: [];
        foreach ($stale as $path) {
            $mtime = (int) @filemtime($path);
            if ($mtime > 0 && (time() - $mtime) > 3600) {
                @unlink($path);
            }
        }
        return $pruned;
    }
}

if (!function_exists('simad_db_backup_run')) {
    /**
     * Buat satu file backup database.
     *
     * @param array{label?:string} $options
     * @return array<string,mixed>
     */
    function simad_db_backup_run(PDO $pdo, array $options = []): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $startedAt = microtime(true);
        $settings = simad_db_backup_settings();
        $label = preg_replace('/[^a-z0-9_-]/i', '', (string) ($options['label'] ?? 'manual')) ?: 'manual';
        if (!simad_db_backup_ensure_storage()) {
            return ['ok' => false, 'error' => 'storage_unwritable', 'message' => 'Folder backup database tidak dapat dibuat/ditulis.'];
        }
        $lock = simad_db_backup_lock();
        if ($lock === false) {
            return ['ok' => false, 'error' => 'backup_in_progress', 'message' => 'Proses backup database lain sedang berjalan.'];
        }
        if ($lock === null) {
            return ['ok' => false, 'error' => 'lock_failed', 'message' => 'Tidak dapat membuat kunci proses backup.'];
        }

        $dir = simad_db_backup_dir();
        $tmpPath = $dir . DIRECTORY_SEPARATOR . '.backup-' . bin2hex(random_bytes(4)) . '.part';
        $credentialsFile = null;
        $method = '';
        $detail = '';
        $errorCode = '';
        $finalName = '';

        try {
            $free = @disk_free_space($dir);
            $minFreeEnv = trim((string) getenv('SIMAD_BACKUP_MIN_FREE_MB'));
            $minFreeMb = $minFreeEnv !== '' && is_numeric($minFreeEnv) ? max(1, (int) $minFreeEnv) : 50;
            if ($free !== false && $free < ($minFreeMb * 1048576)) {
                throw new RuntimeException('insufficient_disk_space');
            }

            $dbName = defined('DB_NAME') ? (string) DB_NAME : '';
            if ($dbName === '') {
                throw new RuntimeException('database_name_missing');
            }
            $dumpBinary = simad_db_backup_find_binary('SIMAD_MYSQLDUMP_PATH', 'mysqldump');
            if ($dumpBinary !== '' && function_exists('proc_open')) {
                $credentialsFile = simad_db_backup_credentials_file();
                if ($credentialsFile !== null) {
                    $richArgs = [
                        $dumpBinary,
                        '--defaults-extra-file=' . $credentialsFile,
                        '--single-transaction',
                        '--quick',
                        '--skip-lock-tables',
                        '--triggers',
                        '--routines',
                        '--events',
                        '--no-tablespaces',
                        '--default-character-set=utf8mb4',
                        $dbName,
                    ];
                    $proc = simad_db_backup_process($richArgs, $tmpPath, null, simad_db_backup_timeout());
                    if ($proc['started'] && $proc['exit'] === 0 && simad_db_backup_validate_file($tmpPath)) {
                        $method = 'mysqldump';
                    } else {
                        $detail = $proc['stderr'] !== '' ? $proc['stderr'] : ('mysqldump_exit_' . $proc['exit']);
                        @unlink($tmpPath);
                        // Coba opsi paling kompatibel sebelum fallback PDO.
                        $basicArgs = [
                            $dumpBinary,
                            '--defaults-extra-file=' . $credentialsFile,
                            '--single-transaction',
                            '--quick',
                            '--skip-lock-tables',
                            '--default-character-set=utf8mb4',
                            $dbName,
                        ];
                        $proc2 = simad_db_backup_process($basicArgs, $tmpPath, null, simad_db_backup_timeout());
                        if ($proc2['started'] && $proc2['exit'] === 0 && simad_db_backup_validate_file($tmpPath)) {
                            $method = 'mysqldump-basic';
                            $detail = '';
                        } else {
                            if ($proc2['stderr'] !== '') {
                                $detail = $proc2['stderr'];
                            }
                            @unlink($tmpPath);
                        }
                    }
                }
            }

            if ($method === '') {
                simad_db_backup_dump_pdo($pdo, $tmpPath);
                if (!simad_db_backup_validate_file($tmpPath)) {
                    throw new RuntimeException('backup_empty');
                }
                $method = 'pdo';
            }

            $finalName = 'simad-db-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.sql';
            $finalPath = $dir . DIRECTORY_SEPARATOR . $finalName;
            if (!@rename($tmpPath, $finalPath)) {
                throw new RuntimeException('backup_rename_failed');
            }
            @chmod($finalPath, 0600);
            $size = (int) @filesize($finalPath);
            if ($size <= 0) {
                @unlink($finalPath);
                throw new RuntimeException('backup_empty');
            }

            $pruned = simad_db_backup_prune((int) $settings['retention_count'], $finalName);
            $now = date('Y-m-d H:i:s');
            $stats = simad_db_backup_list_stats();
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $status = simad_db_backup_read_status() ?: [];
            $status = array_merge($status, [
                'enabled' => !empty($settings['enabled']),
                'interval_hours' => (int) $settings['interval_hours'],
                'retention_count' => (int) $settings['retention_count'],
                'last_attempt_at' => $now,
                'last_attempt_status' => 'success',
                'last_success_at' => $now,
                'last_error' => null,
                'last_file' => $finalName,
                'last_size_bytes' => $size,
                'last_size_mb' => round($size / 1048576, 2),
                'last_duration_ms' => $durationMs,
                'last_method' => $method,
                'last_label' => $label,
                'backup_count' => (int) $stats['count'],
                'total_size_bytes' => (int) $stats['total_size_bytes'],
                'last_pruned' => $pruned,
            ]);
            simad_db_backup_write_status($status);

            return [
                'ok' => true,
                'file' => $finalName,
                'path' => $finalPath,
                'size' => $size,
                'size_mb' => round($size / 1048576, 2),
                'size_label' => simad_db_backup_format_bytes($size),
                'method' => $method,
                'duration_ms' => $durationMs,
                'pruned' => $pruned,
                'backup_count' => (int) $stats['count'],
                'label' => $label,
                'message' => 'Backup database berhasil dibuat: ' . $finalName . ' (' . simad_db_backup_format_bytes($size) . ').',
            ];
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $parts = explode('|', $message, 2);
            $errorCode = $parts[0] !== '' ? $parts[0] : 'db_backup_failed';
            $detail = simad_db_backup_sanitize_error($parts[1] ?? ($detail !== '' ? $detail : ''));
            @unlink($tmpPath);

            $status = simad_db_backup_read_status() ?: [];
            $stats = simad_db_backup_list_stats();
            $status['enabled'] = !empty($settings['enabled']);
            $status['interval_hours'] = (int) $settings['interval_hours'];
            $status['retention_count'] = (int) $settings['retention_count'];
            $status['last_attempt_at'] = date('Y-m-d H:i:s');
            $status['last_attempt_status'] = 'failed';
            $status['last_error'] = $errorCode . ($detail !== '' ? ': ' . $detail : '');
            $status['last_error_code'] = $errorCode;
            $status['last_duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);
            $status['last_label'] = $label;
            $status['last_method'] = $method;
            $status['backup_count'] = (int) $stats['count'];
            $status['total_size_bytes'] = (int) $stats['total_size_bytes'];
            simad_db_backup_write_status($status);

            $messages = [
                'storage_unwritable' => 'Folder backup database tidak dapat dibuat/ditulis.',
                'insufficient_disk_space' => 'Ruang disk tidak cukup untuk membuat backup database.',
                'backup_in_progress' => 'Proses backup database lain sedang berjalan.',
                'lock_failed' => 'Tidak dapat membuat kunci proses backup database.',
                'database_name_missing' => 'Nama database tidak terkonfigurasi.',
                'backup_empty' => 'File backup kosong atau tidak valid.',
                'backup_rename_failed' => 'Gagal menyimpan file backup akhir.',
            ];
            $baseMessage = $messages[$errorCode] ?? 'Gagal membuat backup database.';
            if ($detail !== '' && !isset($messages[$errorCode]) || ($detail !== '' && $errorCode === 'db_backup_failed')) {
                $baseMessage .= ' ' . $detail;
            }
            return [
                'ok' => false,
                'error' => $errorCode,
                'detail' => $detail,
                'message' => $baseMessage,
                'label' => $label,
            ];
        } finally {
            if ($credentialsFile !== null) {
                @unlink($credentialsFile);
            }
            @unlink($tmpPath);
            simad_db_backup_unlock($lock);
        }
    }
}

if (!function_exists('simad_db_backup_health')) {
    function simad_db_backup_health(): string
    {
        $settings = simad_db_backup_settings();
        $status = simad_db_backup_read_status();
        $list = simad_db_backup_list();
        $lastSuccess = !empty($status['last_success_at']) ? (int) strtotime((string) $status['last_success_at']) : 0;
        $lastAttempt = !empty($status['last_attempt_at']) ? (int) strtotime((string) $status['last_attempt_at']) : 0;
        $attemptFailed = is_array($status)
            && (string) ($status['last_attempt_status'] ?? '') === 'failed'
            && ($lastSuccess <= 0 || $lastAttempt >= $lastSuccess);
        if ($attemptFailed) {
            return 'failed';
        }
        if ($lastSuccess > 0) {
            if (empty($list)) {
                return !empty($settings['enabled']) ? 'failed' : 'unknown';
            }
            if (!empty($settings['enabled'])) {
                $interval = max(1, (int) $settings['interval_hours']) * 3600;
                if ((time() - $lastSuccess) > ($interval + 21600)) {
                    return 'failed';
                }
            }
            return 'ok';
        }
        return !empty($list) ? 'ok' : 'unknown';
    }
}

if (!function_exists('simad_db_backup_heartbeat_payload')) {
    function simad_db_backup_heartbeat_payload(): array
    {
        $settings = simad_db_backup_settings();
        $status = simad_db_backup_read_status();
        $list = simad_db_backup_list();
        $lastSuccess = !empty($status['last_success_at']) ? (string) $status['last_success_at'] : null;
        $lastSize = null;
        if (is_array($status) && isset($status['last_size_mb']) && is_numeric($status['last_size_mb'])) {
            $lastSize = round((float) $status['last_size_mb'], 2);
        }
        return [
            'status' => simad_db_backup_health(),
            'last_at' => $lastSuccess,
            'last_size_mb' => $lastSize,
            'count' => count($list),
            'auto_enabled' => !empty($settings['enabled']),
        ];
    }
}

if (!function_exists('simad_db_backup_auto_run')) {
    /**
     * Dipanggil dari heartbeat/sync/cron. Dibatasi interval & anti-retry beruntun.
     */
    function simad_db_backup_auto_run(PDO $pdo): ?array
    {
        try {
            $settings = simad_db_backup_settings();
            if (empty($settings['enabled'])) {
                return null;
            }
            $interval = max(1, (int) $settings['interval_hours']) * 3600;
            $status = simad_db_backup_read_status();
            $now = time();
            $lastSuccess = !empty($status['last_success_at']) ? (int) strtotime((string) $status['last_success_at']) : 0;
            if ($lastSuccess > 0 && ($now - $lastSuccess) < $interval) {
                return null;
            }
            $lastAttempt = !empty($status['last_attempt_at']) ? (int) strtotime((string) $status['last_attempt_at']) : 0;
            if ($lastAttempt > 0 && ($now - $lastAttempt) < min(900, $interval)) {
                return null;
            }
            $result = simad_db_backup_run($pdo, ['label' => 'auto']);
            if (!empty($result['ok'])) {
                if (function_exists('logActivity')) {
                    @logActivity($pdo, 'system', 'Backup Database Otomatis', 'Backup database otomatis dibuat: ' . (string) ($result['file'] ?? ''));
                }
            } else {
                error_log('SIMAD auto database backup failed: ' . (string) ($result['error'] ?? '') . ' ' . (string) ($result['detail'] ?? ''));
            }
            return $result;
        } catch (Throwable $e) {
            error_log('SIMAD auto database backup exception: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('simad_db_backup_safe_path')) {
    function simad_db_backup_safe_path(string $file): ?string
    {
        $file = basename(trim($file));
        if ($file === '' || !preg_match('/^simad-db-\d{8}-\d{6}(?:-[a-f0-9]{6})?\.sql$/', $file)) {
            return null;
        }
        $dir = simad_db_backup_dir();
        $path = $dir . DIRECTORY_SEPARATOR . $file;
        if (!is_file($path)) {
            return null;
        }
        $real = realpath($path);
        $realDir = realpath($dir);
        if ($real === false || $realDir === false || !str_starts_with($real, $realDir . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $real;
    }
}

if (!function_exists('simad_db_backup_delete')) {
    function simad_db_backup_delete(PDO $pdo, string $file): array
    {
        $path = simad_db_backup_safe_path($file);
        if ($path === null) {
            return ['ok' => false, 'error' => 'invalid_backup_file', 'message' => 'File backup tidak ditemukan atau nama file tidak valid.'];
        }
        $safeName = basename($path);
        if (!@unlink($path)) {
            return ['ok' => false, 'error' => 'delete_failed', 'message' => 'Gagal menghapus file backup.'];
        }
        $stats = simad_db_backup_list_stats();
        $status = simad_db_backup_read_status();
        if (is_array($status)) {
            if ((string) ($status['last_file'] ?? '') === $safeName) {
                $status['last_file'] = null;
            }
            $status['backup_count'] = (int) $stats['count'];
            $status['total_size_bytes'] = (int) $stats['total_size_bytes'];
            simad_db_backup_write_status($status);
        }
        return [
            'ok' => true,
            'file' => $safeName,
            'backup_count' => (int) $stats['count'],
            'message' => 'File backup ' . $safeName . ' berhasil dihapus.',
        ];
    }
}

if (!function_exists('simad_db_backup_execute_sql_file')) {
    /**
     * Fallback restore tanpa CLI mysql. Mendukung dump CREATE/INSERT standar,
     * komentar, string multi-baris, serta DELIMITER untuk trigger/routine.
     */
    function simad_db_backup_execute_sql_file(PDO $pdo, string $path): int
    {
        $fh = @fopen($path, 'rb');
        if (!is_resource($fh)) {
            throw new RuntimeException('restore_sql_failed|file_unreadable');
        }
        $delimiter = ';';
        $statement = '';
        $quote = null;
        $lineComment = false;
        $blockComment = false;
        $escape = false;
        $executed = 0;
        $lineNo = 0;
        try {
            while (!feof($fh)) {
                $line = fgets($fh);
                if ($line === false) {
                    break;
                }
                $lineNo++;
                if ($quote === null && !$blockComment && trim($statement) === '') {
                    if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', rtrim($line, "\r\n"), $m)) {
                        $delimiter = $m[1];
                        $statement = '';
                        continue;
                    }
                }
                $len = strlen($line);
                for ($i = 0; $i < $len; $i++) {
                    $ch = $line[$i];
                    if ($lineComment) {
                        continue;
                    }
                    if ($quote !== null) {
                        if ($escape) {
                            $escape = false;
                            $statement .= $ch;
                            continue;
                        }
                        if ($ch === '\\' && $quote !== '`') {
                            $escape = true;
                            $statement .= $ch;
                            continue;
                        }
                        if ($ch === $quote) {
                            if ($i + 1 < $len && $line[$i + 1] === $quote) {
                                $statement .= $ch . $ch;
                                $i++;
                                continue;
                            }
                            $quote = null;
                        }
                        $statement .= $ch;
                        continue;
                    }
                    if ($blockComment) {
                        if ($ch === '*' && $i + 1 < $len && $line[$i + 1] === '/') {
                            $blockComment = false;
                            $statement .= ' ';
                            $i++;
                        }
                        continue;
                    }
                    if ($ch === "'" || $ch === '"' || $ch === '`') {
                        $quote = $ch;
                        $statement .= $ch;
                        continue;
                    }
                    if ($ch === '-' && $i + 1 < $len && $line[$i + 1] === '-' && ($i + 2 >= $len || ctype_space($line[$i + 2]))) {
                        $lineComment = true;
                        break;
                    }
                    if ($ch === '#') {
                        $lineComment = true;
                        break;
                    }
                    if ($ch === '/' && $i + 1 < $len && $line[$i + 1] === '*') {
                        if ($i + 2 < $len && $line[$i + 2] === '!') {
                            $j = $i + 3;
                            while ($j < $len && ctype_digit($line[$j])) {
                                $j++;
                            }
                            while ($j < $len && ctype_space($line[$j])) {
                                $j++;
                            }
                            $i = $j - 1;
                            continue;
                        }
                        $blockComment = true;
                        $i++;
                        continue;
                    }
                    if ($ch === '*' && $i + 1 < $len && $line[$i + 1] === '/') {
                        $i++;
                        continue;
                    }
                    $delLen = strlen($delimiter);
                    if ($delimiter !== '' && substr($line, $i, $delLen) === $delimiter) {
                        $stmt = trim($statement);
                        if ($stmt !== '') {
                            try {
                                $pdo->exec($stmt);
                                $executed++;
                            } catch (Throwable $e) {
                                throw new RuntimeException('restore_sql_failed|' . $e->getMessage() . ' (baris ' . $lineNo . ')');
                            }
                        }
                        $statement = '';
                        $i += $delLen - 1;
                        continue;
                    }
                    $statement .= $ch;
                }
                if ($lineComment) {
                    $lineComment = false;
                }
                if ($quote === null && !$blockComment) {
                    $statement .= "\n";
                }
            }
            $stmt = trim($statement);
            if ($stmt !== '') {
                try {
                    $pdo->exec($stmt);
                    $executed++;
                } catch (Throwable $e) {
                    throw new RuntimeException('restore_sql_failed|' . $e->getMessage() . ' (akhir file)');
                }
            }
            return $executed;
        } finally {
            @fclose($fh);
        }
    }
}

if (!function_exists('simad_db_backup_restore')) {
    function simad_db_backup_restore(PDO $pdo, string $file, bool $createSafetyBackup = true): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }
        $path = simad_db_backup_safe_path($file);
        if ($path === null) {
            return ['ok' => false, 'error' => 'invalid_backup_file', 'message' => 'File backup tidak ditemukan atau nama file tidak valid.'];
        }
        $safeName = basename($path);
        $safetyFile = null;
        $safetyWarning = null;
        if ($createSafetyBackup) {
            $safety = simad_db_backup_run($pdo, ['label' => 'pre-restore']);
            if (!empty($safety['ok'])) {
                $safetyFile = (string) ($safety['file'] ?? '');
            } else {
                $safetyWarning = (string) ($safety['message'] ?? 'Backup pengaman sebelum restore gagal dibuat.');
            }
        }
        $method = '';
        $credentialsFile = null;
        try {
            $dbName = defined('DB_NAME') ? (string) DB_NAME : '';
            if ($dbName === '') {
                throw new RuntimeException('database_name_missing');
            }
            $mysqlBinary = simad_db_backup_find_binary('SIMAD_MYSQL_PATH', 'mysql');
            if ($mysqlBinary !== '' && function_exists('proc_open')) {
                $credentialsFile = simad_db_backup_credentials_file();
                if ($credentialsFile === null) {
                    throw new RuntimeException('credentials_file_failed');
                }
                $args = [
                    $mysqlBinary,
                    '--defaults-extra-file=' . $credentialsFile,
                    '--default-character-set=utf8mb4',
                    $dbName,
                ];
                $nullTarget = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
                $proc = simad_db_backup_process($args, $nullTarget, $path, max(300, simad_db_backup_timeout()));
                if (!$proc['started']) {
                    throw new RuntimeException('mysql_cli_unavailable|' . $proc['stderr']);
                }
                if ($proc['exit'] !== 0) {
                    throw new RuntimeException('restore_cli_failed|' . $proc['stderr']);
                }
                $method = 'mysql';
            } else {
                $executed = simad_db_backup_execute_sql_file($pdo, $path);
                $method = 'pdo:' . $executed;
            }
            try {
                $pdo->query('SELECT 1');
            } catch (Throwable $e) {
                throw new RuntimeException('restore_verify_failed|' . $e->getMessage());
            }
            $now = date('Y-m-d H:i:s');
            $status = simad_db_backup_read_status() ?: [];
            $stats = simad_db_backup_list_stats();
            $status['last_restore_at'] = $now;
            $status['last_restore_file'] = $safeName;
            $status['last_restore_method'] = $method;
            $status['backup_count'] = (int) $stats['count'];
            $status['total_size_bytes'] = (int) $stats['total_size_bytes'];
            simad_db_backup_write_status($status);
            $message = 'Database berhasil dipulihkan dari ' . $safeName . '.';
            if ($safetyFile !== '') {
                $message .= ' Backup pengaman sebelum restore: ' . $safetyFile . '.';
            } elseif ($safetyWarning !== null) {
                $message .= ' Catatan: backup pengaman gagal dibuat (' . $safetyWarning . ').';
            }
            return [
                'ok' => true,
                'file' => $safeName,
                'method' => $method,
                'safety_backup' => $safetyFile,
                'safety_warning' => $safetyWarning,
                'message' => $message,
            ];
        } catch (Throwable $e) {
            $message = $e->getMessage();
            $parts = explode('|', $message, 2);
            $code = $parts[0] !== '' ? $parts[0] : 'restore_failed';
            $detail = simad_db_backup_sanitize_error($parts[1] ?? '');
            $messageText = 'Gagal memulihkan database: ' . ($detail !== '' ? $detail : $code);
            if ($safetyFile !== '') {
                $messageText .= ' Backup pengaman tersedia: ' . $safetyFile . '.';
            }
            return [
                'ok' => false,
                'error' => $code,
                'detail' => $detail,
                'safety_backup' => $safetyFile,
                'message' => $messageText,
            ];
        } finally {
            if ($credentialsFile !== null) {
                @unlink($credentialsFile);
            }
        }
    }
}
