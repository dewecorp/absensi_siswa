<?php
/**
 * Diagnosa keamanan SIMAD (agen lokal).
 *
 * Mengumpulkan temuan keamanan dari sisi instalasi:
 * - pengunjung mencurigakan (request probe, brute force login, access log)
 * - aktivitas mencurigakan (log aktivitas & percobaan login)
 * - kerentanan/konfigurasi (PHP, file sensitif, folder uploads)
 * - malware/virus (file executable di uploads, signature EICAR, PHP tersembunyi)
 * - backdoor/webshell (pola kode berbahaya)
 * - integritas file inti (baseline hash per versi aplikasi)
 *
 * Tidak mengirim konten madrasah. Hanya metadata temuan yang dikirim ke
 * Superadmin melalui endpoint bertanda tangan /api/v1/security/report.
 */

if (!function_exists('simad_security_root')) {
    function simad_security_root(): string
    {
        return dirname(__DIR__);
    }
}

if (!function_exists('simad_security_severity_rank')) {
    function simad_security_severity_rank(string $severity): int
    {
        return match ($severity) {
            'critical' => 5,
            'high' => 4,
            'medium' => 3,
            'low' => 2,
            'info' => 1,
            default => 0,
        };
    }
}

if (!function_exists('simad_security_clean')) {
    function simad_security_clean($value, int $max): string
    {
        $value = str_replace("\0", '', trim((string) $value));
        if ($value === '') {
            return '';
        }
        return mb_substr($value, 0, $max);
    }
}

if (!function_exists('simad_security_add_finding')) {
    function simad_security_add_finding(array &$findings, string $category, string $severity, string $title, string $description = '', string $location = '', string $evidence = '', array $extra = []): void
    {
        if (count($findings) >= 280) {
            return;
        }
        $title = simad_security_clean($title, 200);
        if ($title === '') {
            return;
        }
        $description = simad_security_clean($description, 2000);
        $location = simad_security_clean($location, 500);
        $evidence = simad_security_clean($evidence, 2000);
        $actor = simad_security_clean($extra['actor'] ?? '', 150);
        $ip = simad_security_clean($extra['ip_address'] ?? '', 45);
        $key = simad_security_clean($extra['key'] ?? '', 120);
        $fingerprint = hash('sha256', implode('|', [$category, $title, $location, $actor, $ip, $key]));
        $finding = [
            'fingerprint' => $fingerprint,
            'category' => $category,
            'severity' => $severity,
            'title' => $title,
            'description' => $description,
            'location' => $location,
            'evidence' => $evidence,
            'actor' => $actor,
            'ip_address' => $ip,
            'occurred_at' => $extra['occurred_at'] ?? null,
        ];
        if (isset($findings[$fingerprint])) {
            if (simad_security_severity_rank($severity) > simad_security_severity_rank((string) $findings[$fingerprint]['severity'])) {
                $findings[$fingerprint] = $finding;
            }
            return;
        }
        $findings[$fingerprint] = $finding;
    }
}

if (!function_exists('simad_security_is_local_context')) {
    function simad_security_is_local_context(): bool
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        if ($host === '' && function_exists('simad_license_local_read')) {
            try {
                $local = simad_license_local_read();
                $host = (string) ($local['domain'] ?? '');
            } catch (Throwable $e) {
                $host = '';
            }
        }
        if ($host === '') {
            $host = (string) (getenv('SIMAD_DOMAIN') ?: '');
        }
        if (function_exists('simad_license_host_is_local')) {
            return simad_license_host_is_local($host);
        }
        $host = strtolower(trim($host));
        return $host === '' || $host === 'localhost' || $host === '127.0.0.1'
            || str_ends_with($host, '.test') || str_ends_with($host, '.local');
    }
}

if (!function_exists('simad_security_schema')) {
    function simad_security_schema(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tb_security_events (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                event_type VARCHAR(40) NOT NULL,
                ip_address VARCHAR(45) NULL,
                method VARCHAR(10) NULL,
                path VARCHAR(500) NULL,
                user_agent VARCHAR(255) NULL,
                details VARCHAR(1000) NULL,
                created_at DATETIME NOT NULL,
                INDEX idx_sec_events_created (created_at),
                INDEX idx_sec_events_ip (ip_address, created_at),
                INDEX idx_sec_events_type (event_type, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
}

if (!function_exists('simad_security_match_request')) {
    /**
     * Deteksi pola request HTTP mencurigakan.
     *
     * @return array{event_type:string,severity:string,label:string}|null
     */
    function simad_security_match_request(string $method, string $pathQuery, string $userAgent = ''): ?array
    {
        $target = strtolower(rawurldecode($pathQuery));
        $ua = strtolower($userAgent);
        if ($target === '' && $ua === '') {
            return null;
        }
        $patterns = [
            ['sensitive_file_probe', 'high', 'Pemindaian file sensitif', '/(?:^|\/)\.(?:env|git|svn|hg|ds_store)(?:\/|$|\?)/i'],
            ['wordpress_probe', 'high', 'Pemindaian jalur WordPress', '/(?:wp-admin|wp-login\.php|wp-content|wp-includes|xmlrpc\.php|wordpress)/i'],
            ['path_traversal', 'high', 'Percobaan path traversal', '/(?:\.\.\/|\.\.\\|%2e%2e(?:%2f|\/)|etc\/passwd|win\.ini)/i'],
            ['sqli_probe', 'high', 'Percobaan SQL injection', '/(?:\bunion(?:\s+all)?\s+select\b|\binformation_schema\b|\bsleep\s*\(\s*\d+\s*\)|\bbenchmark\s*\(|or\s+1\s*=\s*1|\x27\s*or\s*\x271\x27=\x271)/i'],
            ['xss_probe', 'medium', 'Percobaan XSS', '/(?:<script|%3cscript|javascript:|onerror\s*=|onload\s*=)/i'],
            ['rce_probe', 'high', 'Percobaan eksekusi kode jarak jauh', '/(?:eval\s*\(|base64_decode\s*\(|system\s*\(|passthru\s*\(|shell_exec\s*\(|phpinfo\s*\(|\/cgi-bin\/)/i'],
            ['admin_tool_probe', 'medium', 'Pemindaian panel admin database', '/(?:phpmyadmin|pma\/|adminer\.php|myadmin|\/pma(?:\/|\?|$))/i'],
            ['backup_file_probe', 'high', 'Pemindaian file backup/konfigurasi', '/(?:\/(?:config|backup|backups|database|dump|db)\.(?:sql|zip|bak|old|json|env)\b|\.sql(?:\?|$))/i'],
        ];
        foreach ($patterns as [$type, $severity, $label, $regex]) {
            if ($target !== '' && @preg_match($regex, $target)) {
                return ['event_type' => $type, 'severity' => $severity, 'label' => $label];
            }
        }
        if ($ua !== '' && @preg_match('/(?:sqlmap|nikto|nmap|masscan|acunetix|nessus|wpscan|dirbuster|gobuster|havij|zgrab)/i', $ua)) {
            return ['event_type' => 'malicious_scanner', 'severity' => 'medium', 'label' => 'User-agent pemindai berbahaya'];
        }
        return null;
    }
}

if (!function_exists('simad_security_monitor_request')) {
    /**
     * Hook ringan di bootstrap: mencatat request mencurigakan ke tb_security_events.
     * Hanya request yang cocok pola yang disimpan.
     */
    function simad_security_monitor_request(PDO $pdo): void
    {
        if (PHP_SAPI === 'cli' || empty($_SERVER['REQUEST_METHOD'])) {
            return;
        }
        $method = strtoupper((string) $_SERVER['REQUEST_METHOD']);
        if (!in_array($method, ['GET', 'POST', 'HEAD', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)) {
            return;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        if ($uri === '') {
            return;
        }
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?: '/');
        $path = substr($path, 0, 450);
        $query = (string) (parse_url($uri, PHP_URL_QUERY) ?: '');
        $query = $query !== '' ? '?' . substr($query, 0, 450) : '';
        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
        $match = simad_security_match_request($method, $path . $query, $ua);
        if ($match === null) {
            return;
        }
        try {
            simad_security_schema($pdo);
            $stmt = $pdo->prepare('INSERT INTO tb_security_events (event_type, ip_address, method, path, user_agent, details, created_at) VALUES (?, ?, ?, ?, ?, ?, NOW())');
            $stmt->execute([
                $match['event_type'],
                substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
                $method,
                $path,
                $ua !== '' ? $ua : null,
                $match['label'] . ' ' . $match['severity'],
            ]);
            if (random_int(1, 50) === 1) {
                $pdo->exec('DELETE FROM tb_security_events WHERE created_at < (NOW() - INTERVAL 30 DAY)');
            }
        } catch (Throwable $e) {
            // Monitoring tidak boleh mengganggu request utama.
        }
    }
}

if (!function_exists('simad_security_risk_from_findings')) {
    function simad_security_risk_from_findings(array $findings): string
    {
        if ($findings === []) {
            return 'clean';
        }
        $max = 'info';
        foreach ($findings as $finding) {
            $severity = (string) ($finding['severity'] ?? 'low');
            if (simad_security_severity_rank($severity) > simad_security_severity_rank($max)) {
                $max = $severity;
            }
        }
        return match ($max) {
            'critical' => 'critical',
            'high' => 'high',
            'medium' => 'medium',
            default => 'low',
        };
    }
}

if (!function_exists('simad_security_summary')) {
    function simad_security_summary(array $findings): array
    {
        $penalties = ['critical' => 40, 'high' => 22, 'medium' => 10, 'low' => 3, 'info' => 1];
        $byCategory = array_fill_keys(['visitor', 'activity', 'vulnerability', 'backdoor', 'malware', 'integrity', 'config', 'other'], 0);
        $bySeverity = array_fill_keys(['critical', 'high', 'medium', 'low', 'info'], 0);
        $score = 100;
        foreach ($findings as $finding) {
            $category = (string) ($finding['category'] ?? 'other');
            $severity = (string) ($finding['severity'] ?? 'low');
            if (!isset($byCategory[$category])) $byCategory[$category] = 0;
            if (!isset($bySeverity[$severity])) $bySeverity[$severity] = 0;
            $byCategory[$category]++;
            $bySeverity[$severity]++;
            $score -= $penalties[$severity] ?? 3;
        }
        return [
            'total' => count($findings),
            'risk_level' => simad_security_risk_from_findings($findings),
            'score' => max(0, $score),
            'by_category' => $byCategory,
            'by_severity' => $bySeverity,
        ];
    }
}

if (!function_exists('simad_security_relative_path')) {
    function simad_security_relative_path(string $root, string $path): string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $path = str_replace('\\', '/', $path);
        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }
}

if (!function_exists('simad_security_walk_files')) {
    /**
     * @param callable(string):void $callback
     * @param array<string,bool> $skipDirs lowercase dir names
     */
    function simad_security_walk_files(string $root, array $skipDirs, callable $callback, int $maxDepth = 8): void
    {
        $stack = [[$root, 0]];
        while ($stack) {
            [$dir, $depth] = array_pop($stack);
            if ($depth > $maxDepth) {
                continue;
            }
            $entries = @scandir($dir);
            if (!is_array($entries)) {
                continue;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . DIRECTORY_SEPARATOR . $entry;
                if (@is_link($path)) {
                    continue;
                }
                if (@is_dir($path)) {
                    if (isset($skipDirs[strtolower($entry)])) {
                        continue;
                    }
                    $stack[] = [$path, $depth + 1];
                } elseif (@is_file($path)) {
                    $callback($path);
                }
            }
        }
        unset($root);
    }
}

if (!function_exists('simad_security_is_scannable_ext')) {
    function simad_security_is_scannable_ext(string $path): bool
    {
        $base = strtolower(basename($path));
        if ($base === '.htaccess') {
            return true;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return in_array($ext, ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'inc', 'pht'], true);
    }
}

if (!function_exists('simad_security_detect_suspicious_logs')) {
    /**
     * @param array<string,array<string,mixed>> $groups
     */
    function simad_security_collect_access_logs(string $root, array &$visitorGroups, int &$linesParsed): void
    {
        $files = [];
        $envLog = trim((string) (getenv('SIMAD_SECURITY_ACCESS_LOG') ?: ''));
        if ($envLog !== '' && is_file($envLog) && is_readable($envLog)) {
            $files[] = $envLog;
        }
        foreach ([
            $root . '/logs',
            $root . '/log',
            $root . '/storage/logs',
            $root . '/cache',
        ] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            foreach ((array) @glob($dir . '/*access*.log') as $file) {
                if (is_file($file) && is_readable($file)) {
                    $files[] = $file;
                }
            }
        }
        $files = array_values(array_unique($files));
        $limitBytes = 1048576;
        foreach ($files as $file) {
            $size = (int) @filesize($file);
            $handle = @fopen($file, 'rb');
            if (!$handle) {
                continue;
            }
            if ($size > $limitBytes) {
                @fseek($handle, $size - $limitBytes);
                @fgets($handle);
            }
            while (($line = fgets($handle)) !== false) {
                $linesParsed++;
                if ($linesParsed > 5000) {
                    break 2;
                }
                if (!preg_match('/^(\S+)\s+\S+\s+\S+\s+\[([^\]]+)\]\s+"([A-Z]+)\s+(\S+)(?:\s+HTTP\/[^"]+)?"\s+(\d{3})/', $line, $m)) {
                    continue;
                }
                $ip = substr($m[1], 0, 45);
                $method = strtoupper($m[3]);
                $url = $m[4];
                $status = (int) $m[5];
                $match = simad_security_match_request($method, $url, '');
                if ($match !== null && $ip !== '') {
                    $key = $match['event_type'] . '|' . $ip;
                    if (!isset($visitorGroups[$key])) {
                        $visitorGroups[$key] = [
                            'event_type' => $match['event_type'],
                            'label' => $match['label'],
                            'severity' => $match['severity'],
                            'ip' => $ip,
                            'count' => 0,
                            'latest' => null,
                            'example' => '',
                            'source' => 'access_log',
                        ];
                    }
                    $visitorGroups[$key]['count']++;
                    if (simad_security_severity_rank($match['severity']) > simad_security_severity_rank($visitorGroups[$key]['severity'])) {
                        $visitorGroups[$key]['severity'] = $match['severity'];
                    }
                    // Jangan kirim query string (bisa memuat token/sesi) ke Superadmin.
                    $safeUrl = explode('?', $url, 2)[0];
                    $visitorGroups[$key]['example'] = substr($method . ' ' . $safeUrl, 0, 300);
                    $ts = strtotime($m[2]);
                    if ($ts !== false && ($visitorGroups[$key]['latest'] === null || $ts > $visitorGroups[$key]['latest'])) {
                        $visitorGroups[$key]['latest'] = $ts;
                    }
                }
                if (in_array($status, [401, 403, 404], true) && $ip !== '') {
                    $key = 'http_error_flood|' . $ip;
                    if (!isset($visitorGroups[$key])) {
                        $visitorGroups[$key] = [
                            'event_type' => 'http_error_flood',
                            'label' => 'Lonjakan respons error dari satu IP',
                            'severity' => 'low',
                            'ip' => $ip,
                            'count' => 0,
                            'latest' => null,
                            'example' => '',
                            'source' => 'access_log',
                        ];
                    }
                    $visitorGroups[$key]['count']++;
                    if ($status === 401 || $status === 403) {
                        $visitorGroups[$key]['severity'] = 'medium';
                    }
                    $visitorGroups[$key]['example'] = substr($method . ' ' . $safeUrl . ' -> ' . $status, 0, 300);
                    $ts = strtotime($m[2]);
                    if ($ts !== false && ($visitorGroups[$key]['latest'] === null || $ts > $visitorGroups[$key]['latest'])) {
                        $visitorGroups[$key]['latest'] = $ts;
                    }
                }
            }
            fclose($handle);
        }
    }
}

if (!function_exists('simad_security_diagnostics_collect')) {
    /**
     * @return array{findings:list<array<string,mixed>>,meta:array<string,mixed>,checked_categories:list<string>}
     */
    function simad_security_diagnostics_collect(PDO $pdo): array
    {
        $root = simad_security_root();
        $findings = [];
        $meta = [
            'scanned_files' => 0,
            'log_lines' => 0,
            'baseline_files' => 0,
            'baseline_created' => false,
            'truncated' => false,
        ];
        $isLocal = simad_security_is_local_context();
        $meta['local_environment'] = $isLocal;
        $checkedCategories = ['vulnerability', 'backdoor', 'malware', 'integrity', 'config'];

        // 1) Konfigurasi & kerentanan dasar.
        if (version_compare(PHP_VERSION, '8.0.0', '<')) {
            simad_security_add_finding($findings, 'vulnerability', 'critical', 'Versi PHP sudah tidak didukung', 'PHP ' . PHP_VERSION . ' tidak lagi menerima patch keamanan. Upgrade ke PHP 8.2+.', 'php', 'PHP_VERSION=' . PHP_VERSION);
        } elseif (version_compare(PHP_VERSION, '8.1.0', '<')) {
            simad_security_add_finding($findings, 'vulnerability', 'high', 'Versi PHP mendekati/melewati masa dukungan', 'PHP ' . PHP_VERSION . ' sebaiknya diupgrade ke PHP 8.2+.', 'php', 'PHP_VERSION=' . PHP_VERSION);
        } elseif (version_compare(PHP_VERSION, '8.2.0', '<')) {
            simad_security_add_finding($findings, 'vulnerability', 'medium', 'Versi PHP perlu diupgrade', 'PHP ' . PHP_VERSION . ' sudah melewati masa dukungan keamanan aktif.', 'php', 'PHP_VERSION=' . PHP_VERSION);
        }
        if (!$isLocal && filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN)) {
            simad_security_add_finding($findings, 'config', 'medium', 'display_errors aktif di produksi', 'Pesan error PHP dapat membocorkan path, query, atau konfigurasi server.', 'php.ini', 'display_errors=' . (string) ini_get('display_errors'));
        }
        if (filter_var(ini_get('allow_url_include'), FILTER_VALIDATE_BOOLEAN)) {
            simad_security_add_finding($findings, 'config', 'high', 'allow_url_include aktif', 'Remote file inclusion dapat dieksekusi dari URL eksternal.', 'php.ini', 'allow_url_include=' . (string) ini_get('allow_url_include'));
        }
        if (!$isLocal && (int) ini_get('session.cookie_httponly') === 0) {
            simad_security_add_finding($findings, 'config', 'medium', 'Cookie sesi tanpa HttpOnly', 'cookie_httponly nonaktif meningkatkan risiko pencurian sesi lewat XSS.', 'php.ini', 'session.cookie_httponly=0');
        }

        $dbConfig = $root . '/config/database.php';
        if (is_file($dbConfig) && is_readable($dbConfig)) {
            $dbSrc = (string) @file_get_contents($dbConfig);
            if (preg_match('/\$env\(\s*[\'"]DB_PASS[\'"]\s*,\s*([\'"])([^\'"]+)\1\s*\)/', $dbSrc, $m) || preg_match('/define\(\s*[\'"]DB_PASS[\'"]\s*,\s*([\'"])([^\'"]+)\1\s*\)/', $dbSrc, $m)) {
                if (!empty($m[2])) {
                    simad_security_add_finding($findings, 'config', 'high', 'Kredensial database fallback tertanam di source', 'Password database cadangan ditemukan hardcoded pada config/database.php. Gunakan environment variable hosting dan rotasi kredensial.', 'config/database.php', 'Fallback DB_PASS tidak kosong (nilai tidak dikirim).');
                }
            }
        }

        foreach (['.env' => 'File .env dapat diakses', '.git' => 'Repositori Git berada di webroot', '.svn' => 'Metadata SVN berada di webroot', '.hg' => 'Metadata Mercurial berada di webroot'] as $name => $title) {
            // Di lingkungan pengembangan lokal file ini normal ada dan biasanya diblokir .htaccess.
            if ($isLocal) {
                continue;
            }
            $path = $root . '/' . $name;
            if (file_exists($path)) {
                simad_security_add_finding($findings, 'vulnerability', 'high', $title, 'File/folder sensitif sebaiknya tidak berada di document root atau harus diblokir di web server.', $name);
            }
        }
        $rootEntries = @scandir($root);
        if (is_array($rootEntries)) {
            foreach ($rootEntries as $entry) {
                if ($entry === '.' || $entry === '..' || $entry === '.htaccess') {
                    continue;
                }
                $full = $root . DIRECTORY_SEPARATOR . $entry;
                if (!is_file($full)) {
                    continue;
                }
                $lower = strtolower($entry);
                $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                if (in_array($ext, ['sql', 'bak', 'old', 'zip', 'tar', 'gz', 'rar', '7z'], true) || preg_match('/^(?:backup|dump|database|db)[._-]/i', $lower)) {
                    simad_security_add_finding($findings, 'vulnerability', 'high', 'File backup/dump sensitif di webroot', 'File database/backup di root web dapat membocorkan data atau kode aplikasi.', $entry);
                }
            }
        }

        // 2) Scan file inti: backdoor, malware, integritas.
        $skipDirs = [
            '.git' => true, '.svn' => true, '.hg' => true, 'vendor' => true, 'node_modules' => true,
            'cache' => true, 'temp' => true, 'backups' => true, 'uploads' => true, 'sessions' => true,
            '.agents' => true, '.qoder' => true, '.codex' => true, 'logs' => true, 'log' => true,
        ];
        $patterns = [
            ['critical', 'backdoor', 'eval() dengan fungsi dekode', '/eval\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|stripslashes|hex2bin|convert_uudecode)\s*\(/i'],
            ['critical', 'backdoor', 'Input pengguna didekode lalu dieksekusi', '/(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|hex2bin)\s*\(\s*\$_(?:POST|GET|REQUEST|COOKIE|SERVER)/i'],
            ['critical', 'backdoor', 'Eksekusi perintah shell dari input pengguna', '/(?:shell_exec|passthru|system|exec|popen|proc_open)\s*\(\s*\$_(?:POST|GET|REQUEST|COOKIE)/i'],
            ['critical', 'backdoor', 'Pemanggilan fungsi dari input pengguna', '/\$_(?:POST|GET|REQUEST|COOKIE|FILES)\s*\[[^\]]*\]\s*\(/i'],
            ['critical', 'backdoor', 'Remote file inclusion dari input pengguna', '/\b(?:include|require)(?:_once)?\s*\(?\s*\$_(?:POST|GET|REQUEST|COOKIE)/i'],
            ['high', 'backdoor', 'Penggunaan eval()', '/\beval\s*\(/i'],
            ['high', 'backdoor', 'preg_replace dengan modifier /e', '/preg_replace\s*\(\s*[\'"][^\'"]*\/[a-zA-Z]*e[a-zA-Z]*[\'"]/i'],
            ['high', 'backdoor', 'assert/create_function dari input pengguna', '/\b(?:assert|create_function)\s*\(\s*\$_(?:POST|GET|REQUEST|COOKIE)/i'],
            ['critical', 'backdoor', 'Signature webshell dikenal', '/FilesMan|b374k|r57shell|c99shell|IndoXploit|priv8shell|PHPSpy|WSO\s+(?:shell|version)|marijuana\s+shell/i'],
            ['high', 'backdoor', 'Koneksi keluar dengan data input pengguna', '/(?:fsockopen|curl_exec)\s*\([^;]{0,160}(?:base64_decode|\$_(?:POST|GET|REQUEST))/i'],
            ['high', 'backdoor', 'auto_prepend_file/auto_append_file di .htaccess', '/\b(?:php_value|php_admin_value)\s+(?:auto_prepend_file|auto_append_file)\b/i'],
        ];
        $scannerRelative = 'features/security_diagnostics.php';
        $coreFiles = [];
        $suspiciousHits = 0;
        $eicarMarker = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR';
        $maxFiles = 6000;
        simad_security_walk_files($root, $skipDirs, static function (string $path) use ($root, $patterns, $scannerRelative, $eicarMarker, &$findings, &$coreFiles, &$meta, &$suspiciousHits, $maxFiles): void {
            if (!simad_security_is_scannable_ext($path)) {
                return;
            }
            if ($meta['scanned_files'] >= $maxFiles) {
                $meta['truncated'] = true;
                return;
            }
            $relative = simad_security_relative_path($root, $path);
            $coreFiles[$relative] = $path;
            $meta['scanned_files']++;
            $size = (int) @filesize($path);
            if ($size <= 0 || $size > 2097152) {
                return;
            }
            $content = @file_get_contents($path);
            if (!is_string($content) || $content === '') {
                return;
            }
            if (strpos($content, $eicarMarker) !== false) {
                simad_security_add_finding($findings, 'malware', 'critical', 'Signature virus EICAR ditemukan', 'File mengandung signature uji antivirus EICAR. Periksa dan karantina file.', $relative);
            }
            if ($relative === $scannerRelative) {
                return;
            }
            $perFileHits = 0;
            foreach ($patterns as [$severity, $category, $label, $regex]) {
                if (@preg_match($regex, $content, $m, PREG_OFFSET_CAPTURE)) {
                    $offset = (int) ($m[0][1] ?? 0);
                    $line = substr_count(substr($content, 0, $offset), "\n") + 1;
                    simad_security_add_finding($findings, $category, $severity, $label, 'Pola kode berbahaya terdeteksi pada file aplikasi. Verifikasi apakah kode ini sah; jika tidak, karantina dan audit akses server.', $relative . ':' . $line, 'Cocok pola: ' . $label . ' (baris ' . $line . ')');
                    $suspiciousHits++;
                    $perFileHits++;
                    if ($perFileHits >= 3) {
                        break;
                    }
                }
            }
            if (strtolower(basename($path)) === '.htaccess' && preg_match('/\bRewriteRule\b[^\n]*https?:\/\//i', $content)) {
                simad_security_add_finding($findings, 'malware', 'high', 'Redirect eksternal di .htaccess', 'Aturan rewrite mengarah ke URL eksternal. Pastikan bukan injeksi redirect berbahaya.', $relative);
            }
        });

        // 3) Folder uploads: file executable, PHP tersembunyi, malware.
        $uploadsDir = $root . '/uploads';
        if (is_dir($uploadsDir)) {
            $uploadFiles = 0;
            $uploadSkip = ['.git' => true, 'node_modules' => true, 'vendor' => true];
            simad_security_walk_files($uploadsDir, $uploadSkip, static function (string $path) use ($root, $uploadsDir, &$findings, &$uploadFiles, $eicarMarker): void {
                if ($uploadFiles >= 2500) {
                    return;
                }
                $uploadFiles++;
                $relative = simad_security_relative_path($root, $path);
                $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $base = strtolower(basename($path));
                if (in_array($ext, ['php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'pht', 'cgi', 'pl', 'py', 'sh', 'exe', 'bat', 'cmd'], true)) {
                    simad_security_add_finding($findings, 'backdoor', 'critical', 'File executable ditemukan di folder uploads', 'Folder uploads hanya boleh berisi media/dokumen. File executable dapat menjadi webshell/backdoor.', $relative);
                    return;
                }
                if ($base !== '' && str_starts_with($base, '.') && $base !== '.htaccess') {
                    simad_security_add_finding($findings, 'malware', 'medium', 'File tersembunyi di folder uploads', 'File tersembunyi di uploads perlu diverifikasi.', $relative);
                }
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'svg', 'txt', 'html', 'htm', 'js', 'pdf'], true)) {
                    $size = (int) @filesize($path);
                    if ($size > 0 && $size <= 5242880) {
                        $handle = @fopen($path, 'rb');
                        if ($handle) {
                            $head = (string) fread($handle, 4096);
                            fclose($handle);
                            if (strpos($head, $eicarMarker) !== false) {
                                simad_security_add_finding($findings, 'malware', 'critical', 'Signature virus EICAR ditemukan di uploads', 'File upload mengandung signature virus EICAR.', $relative);
                            } elseif (preg_match('/<\?(?:php|=)/i', $head)) {
                                simad_security_add_finding($findings, 'backdoor', 'critical', 'Kode PHP tersembunyi di file upload', 'File media/dokumen mengandung kode PHP. Indikasi backdoor/webshell.', $relative);
                            }
                        }
                    }
                }
            });
            $meta['upload_files'] = $uploadFiles;
        }

        // 4) Baseline integritas file inti per versi aplikasi.
        $version = trim((string) @file_get_contents($root . '/version.txt')) ?: 'unknown';
        $baselineFile = $root . '/cache/security_integrity.json';
        $currentHashes = [];
        foreach ($coreFiles as $relative => $path) {
            $size = (int) @filesize($path);
            if ($size > 5242880 || $relative === $scannerRelative) {
                continue;
            }
            $hash = @hash_file('sha256', $path);
            if (is_string($hash) && $hash !== '') {
                $currentHashes[$relative] = ['hash' => $hash, 'size' => $size];
            }
        }
        $baseline = null;
        if (is_file($baselineFile)) {
            $decoded = json_decode((string) @file_get_contents($baselineFile), true);
            if (is_array($decoded) && isset($decoded['files']) && is_array($decoded['files'])) {
                $baseline = $decoded;
            }
        }
        if (!$baseline || (string) ($baseline['version'] ?? '') !== $version) {
            $cacheDir = dirname($baselineFile);
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            @file_put_contents($baselineFile, json_encode([
                'version' => $version,
                'created_at' => date('Y-m-d H:i:s'),
                'files' => $currentHashes,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
            $meta['baseline_created'] = true;
            $meta['baseline_files'] = count($currentHashes);
        } else {
            $oldFiles = (array) $baseline['files'];
            $meta['baseline_files'] = count($oldFiles);
            $modified = 0;
            $added = 0;
            $deleted = 0;
            foreach ($currentHashes as $relative => $info) {
                if (!isset($oldFiles[$relative])) {
                    $added++;
                    if ($added <= 30) {
                        simad_security_add_finding($findings, 'integrity', 'medium', 'File inti baru di luar baseline', 'File PHP/.htaccess baru muncul di area inti sejak baseline versi ini dibuat. Pastikan berasal dari perubahan resmi.', $relative);
                    }
                } elseif ((string) ($oldFiles[$relative]['hash'] ?? '') !== $info['hash']) {
                    $modified++;
                    if ($modified <= 50) {
                        simad_security_add_finding($findings, 'integrity', 'high', 'File inti berubah sejak baseline', 'Hash file berbeda dari baseline versi aplikasi ini. Bisa indikasi modifikasi tidak sah atau update manual.', $relative);
                    }
                }
            }
            foreach ($oldFiles as $relative => $info) {
                if (!isset($currentHashes[$relative])) {
                    $deleted++;
                    if ($deleted <= 30) {
                        simad_security_add_finding($findings, 'integrity', 'low', 'File inti hilang dari baseline', 'File yang sebelumnya ada tidak ditemukan lagi. Verifikasi apakah dihapus sengaja.', $relative);
                    }
                }
            }
            if ($modified > 50 || $added > 30 || $deleted > 30) {
                simad_security_add_finding($findings, 'integrity', 'high', 'Banyak perubahan file inti', 'Jumlah perubahan melebihi batas tampilan temuan: ' . $modified . ' berubah, ' . $added . ' baru, ' . $deleted . ' hilang.', 'filesystem', 'modified=' . $modified . ', added=' . $added . ', deleted=' . $deleted);
            }
        }

        // 5) Aktivitas mencurigakan dari log aplikasi & login.
        try {
            $activityRows = $pdo->query('SELECT username, action, description, ip_address, created_at FROM tb_activity_log WHERE created_at >= (NOW() - INTERVAL 24 HOUR) ORDER BY id DESC LIMIT 2000')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $activityRows = [];
        }
        $destructiveGroups = [];
        $failedGroups = [];
        foreach ($activityRows as $row) {
            $user = trim((string) ($row['username'] ?? ''));
            $ip = trim((string) ($row['ip_address'] ?? ''));
            $action = trim((string) ($row['action'] ?? ''));
            $desc = trim((string) ($row['description'] ?? ''));
            $text = $action . ' ' . $desc;
            // Hanya nama aksi yang dikirim; deskripsi bebas bisa memuat nama/data siswa.
            $actionSample = substr($action !== '' ? $action : 'activity', 0, 120);
            $createdAt = (string) ($row['created_at'] ?? '');
            $isDestructive = (bool) preg_match('/hapus|delete|drop|truncate|reset|restore|rollback|pulihkan/i', $text);
            $isFailed = (bool) preg_match('/unauthorized|tidak berhak|akses ditolak|permission denied|invalid|gagal|failed|csrf/i', $text);
            if ($isDestructive) {
                $key = $user . '|' . $ip;
                if (!isset($destructiveGroups[$key])) {
                    $destructiveGroups[$key] = ['count' => 0, 'latest' => $createdAt, 'sample' => ''];
                }
                $destructiveGroups[$key]['count']++;
                $destructiveGroups[$key]['latest'] = $createdAt;
                if ($destructiveGroups[$key]['sample'] === '') {
                    $destructiveGroups[$key]['sample'] = $actionSample;
                }
                $hour = (int) date('G', strtotime($createdAt) ?: time());
                if ($hour < 5 || $hour >= 23) {
                    simad_security_add_finding($findings, 'activity', 'medium', 'Aktivitas berisiko di luar jam kerja', 'Aksi penghapusan/reset/restore terjadi di luar jam kerja normal (23:00-05:00).', 'tb_activity_log', 'Aksi: ' . $actionSample, [
                        'actor' => $user,
                        'ip_address' => $ip,
                        'occurred_at' => $createdAt,
                    ]);
                }
            }
            if ($isFailed) {
                $key = $user . '|' . $ip;
                if (!isset($failedGroups[$key])) {
                    $failedGroups[$key] = ['count' => 0, 'latest' => $createdAt, 'sample' => ''];
                }
                $failedGroups[$key]['count']++;
                $failedGroups[$key]['latest'] = $createdAt;
                if ($failedGroups[$key]['sample'] === '') {
                    $failedGroups[$key]['sample'] = $actionSample;
                }
            }
        }
        foreach ($destructiveGroups as $key => $group) {
            if ($group['count'] < 5) {
                continue;
            }
            [$user, $ip] = array_pad(explode('|', $key, 2), 2, '');
            $severity = $group['count'] >= 10 ? 'high' : 'medium';
            simad_security_add_finding($findings, 'activity', $severity, 'Aktivitas destruktif berulang', 'Banyak aksi hapus/reset/restore dalam 24 jam terakhir dari aktor yang sama.', 'tb_activity_log', $group['count'] . ' aksi dalam 24 jam. Contoh: ' . $group['sample'], [
                'actor' => $user,
                'ip_address' => $ip,
                'occurred_at' => $group['latest'],
            ]);
        }
        foreach ($failedGroups as $key => $group) {
            if ($group['count'] < 3) {
                continue;
            }
            [$user, $ip] = array_pad(explode('|', $key, 2), 2, '');
            $severity = $group['count'] >= 5 ? 'high' : 'medium';
            simad_security_add_finding($findings, 'activity', $severity, 'Percobaan aksi gagal berulang', 'Aksi gagal/akses ditolak berulang dapat menandakan percobaan eksploitasi atau akun disalahgunakan.', 'tb_activity_log', $group['count'] . ' kejadian dalam 24 jam. Contoh: ' . $group['sample'], [
                'actor' => $user,
                'ip_address' => $ip,
                'occurred_at' => $group['latest'],
            ]);
        }
        $meta['activity_rows'] = count($activityRows);

        // 6) Brute force login.
        try {
            $attempts = $pdo->query('SELECT ip_address, COUNT(*) AS c, COUNT(DISTINCT username) AS u, MIN(attempted_at) AS first_at, MAX(attempted_at) AS last_at FROM tb_login_attempts WHERE attempted_at >= (NOW() - INTERVAL 24 HOUR) GROUP BY ip_address HAVING c >= 5 ORDER BY c DESC LIMIT 25')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $attempts = [];
        }
        foreach ($attempts as $attempt) {
            $count = (int) ($attempt['c'] ?? 0);
            $ip = (string) ($attempt['ip_address'] ?? '');
            if ($count < 5 || $ip === '') {
                continue;
            }
            simad_security_add_finding($findings, 'visitor', $count >= 15 ? 'high' : 'medium', 'Brute force login dari satu IP', 'Banyak percobaan login gagal dalam 24 jam. Pertimbangkan blokir IP dan audit akun target.', 'tb_login_attempts', $count . ' percobaan gagal, ' . (int) ($attempt['u'] ?? 0) . ' username unik, ' . (string) ($attempt['first_at'] ?? '') . ' s/d ' . (string) ($attempt['last_at'] ?? ''), [
                'ip_address' => $ip,
                'actor' => 'IP ' . $ip,
                'occurred_at' => $attempt['last_at'] ?? null,
            ]);
        }

        // 7) Pengunjung mencurigakan: event request + access log.
        $visitorGroups = [];
        try {
            $events = $pdo->query('SELECT event_type, ip_address, method, path, user_agent, created_at FROM tb_security_events WHERE created_at >= (NOW() - INTERVAL 7 DAY) ORDER BY id DESC LIMIT 2000')->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $events = [];
        }
        $labels = [
            'sensitive_file_probe' => 'Pemindaian file sensitif',
            'wordpress_probe' => 'Pemindaian jalur WordPress',
            'path_traversal' => 'Percobaan path traversal',
            'sqli_probe' => 'Percobaan SQL injection',
            'xss_probe' => 'Percobaan XSS',
            'rce_probe' => 'Percobaan eksekusi kode jarak jauh',
            'admin_tool_probe' => 'Pemindaian panel admin database',
            'backup_file_probe' => 'Pemindaian file backup/konfigurasi',
            'malicious_scanner' => 'User-agent pemindai berbahaya',
        ];
        foreach ($events as $event) {
            $type = (string) ($event['event_type'] ?? 'other');
            $ip = trim((string) ($event['ip_address'] ?? ''));
            if ($ip === '') {
                continue;
            }
            $key = $type . '|' . $ip;
            $severity = in_array($type, ['sensitive_file_probe', 'wordpress_probe', 'path_traversal', 'sqli_probe', 'rce_probe', 'backup_file_probe'], true) ? 'high' : 'medium';
            if (!isset($visitorGroups[$key])) {
                $visitorGroups[$key] = [
                    'event_type' => $type,
                    'label' => $labels[$type] ?? 'Permintaan HTTP mencurigakan',
                    'severity' => $severity,
                    'ip' => $ip,
                    'count' => 0,
                    'latest' => null,
                    'example' => '',
                    'source' => 'request_monitor',
                ];
            }
            $visitorGroups[$key]['count']++;
            $visitorGroups[$key]['example'] = substr(trim((string) ($event['method'] ?? '') . ' ' . (string) ($event['path'] ?? '')), 0, 300);
            $ts = strtotime((string) ($event['created_at'] ?? ''));
            if ($ts !== false && ($visitorGroups[$key]['latest'] === null || $ts > $visitorGroups[$key]['latest'])) {
                $visitorGroups[$key]['latest'] = $ts;
            }
        }
        simad_security_collect_access_logs($root, $visitorGroups, $meta['log_lines']);
        usort($visitorGroups, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $visitorLimit = 0;
        foreach ($visitorGroups as $group) {
            $visitorLimit++;
            if ($visitorLimit > 60) {
                break;
            }
            $count = (int) $group['count'];
            $type = (string) $group['event_type'];
            if ($type === 'http_error_flood' && $count < 30) {
                continue;
            }
            $severity = (string) $group['severity'];
            if ($count >= 10 && simad_security_severity_rank($severity) < 4) {
                $severity = 'high';
            } elseif ($count >= 3 && simad_security_severity_rank($severity) < 3) {
                $severity = 'medium';
            }
            if ($type === 'http_error_flood') {
                $severity = $count >= 100 ? 'high' : 'medium';
            }
            $latest = $group['latest'] ? date('Y-m-d H:i:s', (int) $group['latest']) : null;
            simad_security_add_finding(
                $findings,
                'visitor',
                $severity,
                (string) $group['label'],
                'Terdeteksi permintaan berulang yang menyerupai pemindaian/eksploitasi dari alamat IP yang sama.',
                $group['source'] === 'access_log' ? 'access_log' : 'tb_security_events',
                $count . ' request dalam 7 hari. Contoh: ' . (string) $group['example'],
                [
                    'ip_address' => (string) $group['ip'],
                    'actor' => 'IP ' . $group['ip'],
                    'occurred_at' => $latest,
                ]
            );
        }

        if ($suspiciousHits > 120) {
            simad_security_add_finding($findings, 'backdoor', 'high', 'Banyak indikasi kode berbahaya', 'Lebih dari 120 kecocokan pola berbahaya ditemukan. Lakukan audit menyeluruh dan karantina file terkait.', 'filesystem', 'total_hits=' . $suspiciousHits);
        }
        if ($meta['scanned_files'] >= $maxFiles) {
            $meta['truncated'] = true;
        }

        $findings = array_values($findings);
        usort($findings, static function (array $a, array $b): int {
            $rank = simad_security_severity_rank((string) $b['severity']) <=> simad_security_severity_rank((string) $a['severity']);
            return $rank !== 0 ? $rank : strcmp((string) $a['title'], (string) $b['title']);
        });
        return [
            'findings' => $findings,
            'meta' => $meta,
            'checked_categories' => $checkedCategories,
        ];
    }
}

if (!function_exists('simad_security_cache_file')) {
    function simad_security_cache_file(): string
    {
        return simad_security_root() . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'security_last_scan.json';
    }
}

if (!function_exists('simad_security_last_scan')) {
    function simad_security_last_scan(): ?array
    {
        $file = simad_security_cache_file();
        if (!is_file($file) || !is_readable($file)) {
            return null;
        }
        $decoded = json_decode((string) @file_get_contents($file), true);
        return is_array($decoded) ? $decoded : null;
    }
}

if (!function_exists('simad_security_write_last_scan')) {
    function simad_security_write_last_scan(array $data): void
    {
        $file = simad_security_cache_file();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return;
        }
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX) !== false) {
            @rename($tmp, $file);
        } else {
            @unlink($tmp);
        }
    }
}

if (!function_exists('simad_security_diagnostics_run')) {
    /**
     * Jalankan diagnosa lokal lalu (opsional) kirim ke Superadmin.
     *
     * @return array<string,mixed>
     */
    function simad_security_diagnostics_run(PDO $pdo, bool $send = true): array
    {
        $startedAt = date('Y-m-d H:i:s');
        $collected = simad_security_diagnostics_collect($pdo);
        $findings = $collected['findings'];
        $summary = simad_security_summary($findings);
        $finishedAt = date('Y-m-d H:i:s');
        $appVersion = trim((string) @file_get_contents(simad_security_root() . '/version.txt')) ?: '1.0.0';
        $payload = [
            'agent_version' => '1.0.0',
            'app_version' => $appVersion,
            'php_version' => PHP_VERSION,
            'scan_started_at' => $startedAt,
            'scan_finished_at' => $finishedAt,
            'checked_categories' => $collected['checked_categories'],
            'findings' => $findings,
            'meta' => $collected['meta'],
        ];

        $result = [
            'ok' => true,
            'sent' => false,
            'message' => 'Diagnosa keamanan lokal selesai.',
            'error' => null,
            'summary' => $summary,
            'meta' => $collected['meta'],
            'findings' => array_slice($findings, 0, 25),
            'scanned_at' => $finishedAt,
        ];

        if ($send) {
            if (!function_exists('simad_license_ensure_installation')) {
                $licenseFile = __DIR__ . '/license.php';
                if (is_file($licenseFile)) {
                    require_once $licenseFile;
                }
            }
            $row = function_exists('simad_license_ensure_installation') ? simad_license_ensure_installation($pdo) : [];
            $consent = (int) ($row['monitoring_consent'] ?? 0) === 1;
            if (!$consent) {
                $result['ok'] = false;
                $result['error'] = 'consent_required';
                $result['message'] = 'Persetujuan monitoring belum aktif. Aktifkan consent monitoring operasional terlebih dahulu agar laporan keamanan dapat dikirim ke Superadmin.';
            } elseif (!function_exists('simad_feature_credentials_configured') || !simad_feature_credentials_configured(true)) {
                $result['ok'] = false;
                $result['error'] = 'credentials_missing';
                $result['message'] = 'Kredensial instalasi belum tersedia. Aktivasi lisensi terlebih dahulu.';
            } elseif (!function_exists('simad_license_http_post')) {
                $result['ok'] = false;
                $result['error'] = 'license_client_missing';
                $result['message'] = 'Modul client lisensi tidak tersedia.';
            } else {
                try {
                    $res = simad_license_http_post($pdo, '/api/v1/security/report', $payload, false);
                    $result['sent'] = true;
                    if (!empty($res['ok'])) {
                        $result['ok'] = true;
                        $result['message'] = (string) ($res['message'] ?? 'Laporan diagnosa keamanan terkirim.');
                        $result['server'] = $res['data'] ?? null;
                    } else {
                        $result['ok'] = false;
                        $result['error'] = (string) ($res['error'] ?? 'send_failed');
                        $result['message'] = (string) ($res['message'] ?? 'Gagal mengirim laporan diagnosa keamanan.');
                        $result['http_status'] = $res['http_status'] ?? null;
                    }
                } catch (Throwable $e) {
                    $result['ok'] = false;
                    $result['sent'] = false;
                    $result['error'] = 'exception';
                    $result['message'] = 'Gagal mengirim laporan: ' . $e->getMessage();
                }
            }
        }

        $cacheData = $result;
        $cacheData['findings'] = array_slice($findings, 0, 25);
        $cacheData['sent_ok'] = (bool) ($result['ok'] && $result['sent']);
        simad_security_write_last_scan($cacheData);
        return $result;
    }
}

if (!function_exists('simad_security_diagnostics_auto_run')) {
    /**
     * Dipanggil dari sinkronisasi lisensi/heartbeat. Dibatasi interval (default 6 jam).
     */
    function simad_security_diagnostics_auto_run(PDO $pdo): ?array
    {
        try {
            $row = function_exists('simad_license_ensure_installation') ? simad_license_ensure_installation($pdo) : [];
            if ((int) ($row['monitoring_consent'] ?? 0) !== 1) {
                return null;
            }
            if (!function_exists('simad_feature_credentials_configured') || !simad_feature_credentials_configured(true)) {
                return null;
            }
            $interval = max(3600, (int) (getenv('SIMAD_SECURITY_SCAN_INTERVAL') ?: 21600));
            $file = simad_security_cache_file();
            if (is_file($file) && (time() - (int) @filemtime($file)) < $interval) {
                return null;
            }
            return simad_security_diagnostics_run($pdo, true);
        } catch (Throwable $e) {
            error_log('Security diagnostics auto-run failed: ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('simad_security_risk_badge_class')) {
    function simad_security_risk_badge_class(string $risk): string
    {
        return match ($risk) {
            'critical', 'high' => 'badge-danger',
            'medium' => 'badge-warning',
            'low' => 'badge-info',
            'clean' => 'badge-success',
            default => 'badge-secondary',
        };
    }
}
