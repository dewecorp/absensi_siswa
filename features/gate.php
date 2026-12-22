<?php
/**
 * Server-side feature gate for SIMAD.
 *
 * The gate always checks the signed entitlement cached from Superadmin.
 * Hiding a menu is not authorization: every mapped page/API calls this gate
 * (see simad_feature_guard_web_request / simad_feature_guard_api_request).
 */

require_once __DIR__ . '/../config/feature_client.php';

if (!function_exists('simad_feature_path_rules')) {
    require_once __DIR__ . '/../config/feature_manifest.php';
}

if (!function_exists('simad_feature_cache_max_age_days')) {
    function simad_feature_cache_max_age_days(): int
    {
        $value = getenv('SIMAD_FEATURE_CACHE_MAX_AGE_DAYS');
        return ($value !== false && (int) $value > 0) ? (int) $value : 30;
    }
}

if (!function_exists('simad_feature_trial_days')) {
    function simad_feature_trial_days(): int
    {
        $value = getenv('SIMAD_FEATURE_TRIAL_DAYS');
        if ($value === false || trim($value) === '') {
            return 30;
        }
        return max(0, (int) $value);
    }
}

if (!function_exists('simad_feature_license_row')) {
    /**
     * @return array<string,mixed>|null
     */
    function simad_feature_license_row(): ?array
    {
        $pdo = $GLOBALS['SIMAD_FEATURE_PDO'] ?? null;
        if (!$pdo instanceof PDO) {
            return null;
        }
        try {
            $stmt = $pdo->query('SELECT * FROM tb_app_license WHERE id = 1 LIMIT 1');
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('simad_feature_trial_sentinel_file')) {
    function simad_feature_trial_sentinel_file(): string
    {
        $client = simad_feature_client_config();
        return dirname((string) $client['cache_file']) . DIRECTORY_SEPARATOR . 'hosting_trial_started_at';
    }
}

if (!function_exists('simad_feature_trial_sentinel_write')) {
    function simad_feature_trial_sentinel_write(string $file, int $timestamp): void
    {
        if (is_file($file) && is_readable($file)) {
            $raw = trim((string) @file_get_contents($file));
            if ($raw !== '' && ctype_digit($raw) && (int) $raw <= $timestamp) {
                return;
            }
        }
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($file, (string) $timestamp, LOCK_EX);
    }
}

if (!function_exists('simad_feature_trial_db_column_ready')) {
    function simad_feature_trial_db_column_ready(PDO $pdo): bool
    {
        static $ready = null;
        if ($ready === true) {
            return true;
        }
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM tb_app_license LIKE 'trial_started_at'");
            if ($stmt && $stmt->fetchColumn()) {
                $ready = true;
                return true;
            }
            $pdo->exec('ALTER TABLE tb_app_license ADD COLUMN trial_started_at DATETIME NULL');
            $ready = true;
        } catch (Throwable $e) {
            $ready = false;
        }
        return $ready;
    }
}

if (!function_exists('simad_feature_trial_db_started_at')) {
    function simad_feature_trial_db_started_at(PDO $pdo): ?int
    {
        if (!simad_feature_trial_db_column_ready($pdo)) {
            return null;
        }
        try {
            $stmt = $pdo->query('SELECT trial_started_at FROM tb_app_license WHERE id = 1 LIMIT 1');
            $raw = $stmt ? $stmt->fetchColumn() : false;
            if (is_string($raw) && trim($raw) !== '') {
                $ts = strtotime($raw);
                return $ts !== false ? $ts : null;
            }
        } catch (Throwable $e) {
        }
        return null;
    }
}

if (!function_exists('simad_feature_trial_db_store_started_at')) {
    function simad_feature_trial_db_store_started_at(PDO $pdo, int $timestamp): void
    {
        if (!simad_feature_trial_db_column_ready($pdo)) {
            return;
        }
        try {
            $datetime = date('Y-m-d H:i:s', $timestamp);
            $stmt = $pdo->prepare(
                'UPDATE tb_app_license
                 SET trial_started_at = CASE
                     WHEN trial_started_at IS NULL OR trial_started_at > ? THEN ?
                     ELSE trial_started_at
                 END
                 WHERE id = 1'
            );
            $stmt->execute([$datetime, $datetime]);
        } catch (Throwable $e) {
        }
    }
}

if (!function_exists('simad_feature_trial_started_at')) {
    /**
     * Titik awal masa uji dimulai saat aplikasi pertama kali berjalan di hosting.
     * Tanggal instalasi dari installer/localhost tidak dipakai agar hitung mundur
     * tidak sudah berjalan/expired sebelum paket diunggah ke hosting.
     */
    function simad_feature_trial_started_at(): ?int
    {
        if (simad_feature_is_local_environment()) {
            return null;
        }
        if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_HOST'])) {
            return null;
        }

        $pdo = $GLOBALS['SIMAD_FEATURE_PDO'] ?? null;
        $dbStarted = $pdo instanceof PDO ? simad_feature_trial_db_started_at($pdo) : null;

        $sentinel = simad_feature_trial_sentinel_file();
        $fileStarted = null;
        if (is_file($sentinel) && is_readable($sentinel)) {
            $raw = trim((string) @file_get_contents($sentinel));
            if ($raw !== '' && ctype_digit($raw)) {
                $fileStarted = (int) $raw;
            }
        }

        $candidates = array_values(array_filter(
            [$dbStarted, $fileStarted],
            static fn($value): bool => is_int($value) && $value > 0
        ));
        if ($candidates) {
            $started = min($candidates);
            if ($pdo instanceof PDO && ($dbStarted === null || $dbStarted > $started)) {
                simad_feature_trial_db_store_started_at($pdo, $started);
            }
            if ($fileStarted === null || $fileStarted > $started) {
                simad_feature_trial_sentinel_write($sentinel, $started);
            }
            return $started;
        }

        // Upload ke hosting / request live pertama: mulai hitung mundur di sini.
        $now = time();
        if ($pdo instanceof PDO) {
            simad_feature_trial_db_store_started_at($pdo, $now);
        }
        simad_feature_trial_sentinel_write($sentinel, $now);
        return $now;
    }
}

if (!function_exists('simad_feature_is_local_environment')) {
    /**
     * Lingkungan lokal (localhost/127.0.0.1/::1/.test/.local) adalah proyek utama
     * yang terhubung ke Superadmin, sehingga seluruh fitur harus tetap berfungsi.
     */
    function simad_feature_is_local_environment(): bool
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        if ($host === '') {
            return false;
        }
        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
    }
}

if (!function_exists('simad_feature_license_phase')) {
    /**
     * evaluation | restricted | licensed | enforced
     */
    function simad_feature_license_phase(): string
    {
        if (simad_feature_is_local_environment()) {
            return 'licensed';
        }
        $client = simad_feature_client_config();
        if (!$client['enforce']) {
            return 'enforced';
        }
        if (simad_feature_credentials_configured()) {
            return 'licensed';
        }

        $startedAt = simad_feature_trial_started_at();
        if ($startedAt === null) {
            return 'evaluation';
        }
        $trialDays = simad_feature_trial_days();
        if ($trialDays <= 0) {
            return 'restricted';
        }
        return (time() - $startedAt) < ($trialDays * 86400) ? 'evaluation' : 'restricted';
    }
}

if (!function_exists('simad_feature_is_read_only')) {
    function simad_feature_is_read_only(): bool
    {
        if (simad_feature_is_local_environment()) {
            return false;
        }
        return simad_feature_license_phase() === 'restricted';
    }
}

if (!function_exists('simad_feature_trial_status')) {
    /**
     * @return array{phase:string,trial_days:int,started_at:?string,ends_at:?string,days_left:int,read_only:bool,enforce:bool}
     */
    function simad_feature_trial_status(): array
    {
        $phase = simad_feature_license_phase();
        $trialDays = simad_feature_trial_days();
        $startedAt = in_array($phase, ['evaluation', 'restricted'], true) ? simad_feature_trial_started_at() : null;
        $endsAt = $startedAt !== null ? $startedAt + ($trialDays * 86400) : null;
        $daysLeft = 0;
        if ($phase === 'evaluation' && $endsAt !== null && $endsAt > time()) {
            $daysLeft = (int) ceil(($endsAt - time()) / 86400);
        }
        return [
            'phase' => $phase,
            'trial_days' => $trialDays,
            'started_at' => $startedAt !== null ? date('c', $startedAt) : null,
            'ends_at' => $endsAt !== null ? date('c', $endsAt) : null,
            'days_left' => $daysLeft,
            'read_only' => $phase === 'restricted',
            'enforce' => simad_feature_client_config()['enforce'],
        ];
    }
}

if (!function_exists('simad_feature_request_method')) {
    function simad_feature_request_method(): string
    {
        return strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    }
}

if (!function_exists('simad_feature_request_is_write')) {
    /**
     * Read-only memblokir metode tulis dan aksi tulis legacy yang memakai GET.
     */
    function simad_feature_request_is_write(): bool
    {
        $method = simad_feature_request_method();
        if (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return true;
        }
        $query = strtolower((string) ($_SERVER['QUERY_STRING'] ?? ''));
        if ($query === '') {
            return false;
        }
        if (preg_match('/(?:^|&)(?:action|act|do|cmd)=(?:delete|hapus|remove|simpan|save|update|edit|create|add|store|proses|process|import|upload|reset|aktifkan|nonaktifkan|approve|reject|verifikasi|validasi)(?:&|$)/', $query) === 1) {
            return true;
        }
        return preg_match('/(?:^|&)(?:hapus|delete|simpan|update|tambah|create|edit|import|upload|reset|approve|reject)=/', $query) === 1;
    }
}

if (!function_exists('simad_feature_config_override')) {
    /**
     * Test/diagnostic hook. Pass null to clear the override.
     * @param array|null $payload Decoded config payload (the "data" object).
     */
    function simad_feature_config_override(?array $payload): void
    {
        if ($payload === null) {
            unset($GLOBALS['SIMAD_FEATURE_CONFIG_OVERRIDE']);
            return;
        }
        $GLOBALS['SIMAD_FEATURE_CONFIG_OVERRIDE'] = $payload;
    }
}

if (!function_exists('simad_feature_cache_state')) {
    /**
     * Read and verify the signed cached configuration.
     * @return array{config:?array,valid:bool,error:?string,fetched_at:?string}
     */
    function simad_feature_cache_state(bool $refresh = false): array
    {
        static $state = null;
        if ($refresh) {
            $state = null;
        }
        if (is_array($state)) {
            return $state;
        }
        $state = ['config' => null, 'valid' => false, 'error' => null, 'fetched_at' => null];

        if (array_key_exists('SIMAD_FEATURE_CONFIG_OVERRIDE', $GLOBALS)) {
            $override = $GLOBALS['SIMAD_FEATURE_CONFIG_OVERRIDE'];
            $state['config'] = is_array($override) ? $override : null;
            $state['valid'] = is_array($override);
            $state['fetched_at'] = is_array($override) ? date('c') : null;
            return $state;
        }

        $client = simad_feature_client_config();
        $file = $client['cache_file'];
        if (!is_file($file) || !is_readable($file)) {
            $state['error'] = 'cache_missing';
            return $state;
        }
        $raw = @file_get_contents($file);
        $cache = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($cache) || empty($cache['raw_body']) || empty($cache['signature'])) {
            $state['error'] = 'cache_corrupt';
            return $state;
        }
        if ($client['api_secret'] === '') {
            $state['error'] = 'secret_missing';
            return $state;
        }
        $expected = hash_hmac('sha256', (string) $cache['raw_body'], $client['api_secret']);
        if (!hash_equals($expected, (string) $cache['signature'])) {
            $state['error'] = 'signature_invalid';
            return $state;
        }
        $decoded = json_decode((string) $cache['raw_body'], true);
        if (!is_array($decoded) || !is_array($decoded['data'] ?? null)) {
            $state['error'] = 'payload_invalid';
            return $state;
        }
        $state['config'] = $decoded['data'];
        $state['valid'] = true;
        $state['fetched_at'] = (string) ($cache['fetched_at'] ?? ($decoded['data']['generated_at'] ?? ''));
        return $state;
    }
}

if (!function_exists('simad_feature_config')) {
    function simad_feature_config(): ?array
    {
        return simad_feature_cache_state()['config'];
    }
}

if (!function_exists('simad_feature_config_fresh')) {
    function simad_feature_config_fresh(): bool
    {
        $state = simad_feature_cache_state();
        if (!$state['valid']) {
            return false;
        }
        $fetched = $state['fetched_at'] ? strtotime($state['fetched_at']) : false;
        if ($fetched === false) {
            return true;
        }
        return (time() - $fetched) <= (simad_feature_cache_max_age_days() * 86400);
    }
}

if (!function_exists('simad_feature_is_internal_only')) {
    function simad_feature_is_internal_only(string $code): bool
    {
        if (!function_exists('simad_feature_manifest')) {
            require_once __DIR__ . '/../config/feature_manifest.php';
        }
        $manifest = simad_feature_manifest();
        $entry = $manifest[strtolower(trim($code))] ?? null;
        return is_array($entry) && !empty($entry['internal_only']);
    }
}

if (!function_exists('simad_feature_entitled')) {
    function simad_feature_entitled(string $code): bool
    {
        $code = strtolower(trim($code));
        if ($code === '') {
            return true;
        }
        if (simad_feature_is_local_environment()) {
            return true;
        }
        $client = simad_feature_client_config();
        if (!$client['enforce']) {
            return true;
        }
        $hasOverride = array_key_exists('SIMAD_FEATURE_CONFIG_OVERRIDE', $GLOBALS);
        if (!$hasOverride && !simad_feature_credentials_configured() && $client['legacy_allow_without_credentials']) {
            // Mode lama: instalasi tanpa kredensial selalu diizinkan.
            return true;
        }

        // Sebelum aktivasi: masa uji penuh, lalu read-only.
        if (!$hasOverride && !simad_feature_credentials_configured()) {
            $phase = simad_feature_license_phase();
            if ($phase === 'evaluation') {
                return true;
            }
            if ($phase === 'restricted') {
                return false;
            }
        }

        $state = simad_feature_cache_state();
        if (!$state['valid'] || !is_array($state['config'])) {
            return false;
        }
        if (!simad_feature_config_fresh()) {
            return false;
        }
        $config = $state['config'];
        $features = array_map('strtolower', array_map('strval', (array) ($config['features'] ?? [])));
        if (!in_array($code, $features, true)) {
            return false;
        }
        if (simad_feature_is_internal_only($code) && empty($config['package']['is_internal'])) {
            return false;
        }
        return true;
    }
}

if (!function_exists('simad_feature_script_path')) {
    function simad_feature_script_path(): string
    {
        $script = (string) ($_SERVER['SCRIPT_FILENAME'] ?? '');
        if ($script === '') {
            return '';
        }
        $root = str_replace('\\', '/', dirname(__DIR__));
        $script = str_replace('\\', '/', $script);
        if (str_starts_with($script, $root . '/')) {
            return substr($script, strlen($root) + 1);
        }
        return ltrim(str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    }
}

if (!function_exists('simad_feature_path_is_exempt')) {
    function simad_feature_path_is_exempt(string $path): bool
    {
        $path = ltrim($path, '/');
        return $path === ''
            || $path === 'index.php'
            || preg_match('#^features/#', $path) === 1
            || preg_match('#^(login|logout)\.php$#', $path) === 1
            || preg_match('#^admin/feature_registry\.php$#', $path) === 1
            || preg_match('#^admin/perbarui_aplikasi\.php$#', $path) === 1
            || preg_match('#^admin/lisensi\.php$#', $path) === 1
            || preg_match('#^admin/bantuan\.php$#', $path) === 1
            || preg_match('#^admin/support_thread\.php$#', $path) === 1
            || preg_match('#^api/v1/feature#', $path) === 1;
    }
}

if (!function_exists('simad_feature_code_for_path')) {
    function simad_feature_code_for_path(string $path): ?string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        foreach (simad_feature_path_rules() as [$code, $pattern]) {
            if (preg_match($pattern, $path) === 1) {
                return $code;
            }
        }
        return null;
    }
}

if (!function_exists('simad_feature_menu_allowed')) {
    /**
     * Whether a sidebar/menu URL should stay visible for the current package.
     * Unmapped and exempt URLs stay visible; the page gate still protects them.
     */
    function simad_feature_menu_allowed(?string $url): bool
    {
        if (!function_exists('simad_feature_entitled')) {
            return true;
        }
        $path = trim((string) $url);
        if ($path === '' || $path === '#' || str_starts_with($path, 'javascript:')) {
            return true;
        }
        $path = (string) preg_replace('#\?.*$#', '', html_entity_decode($path, ENT_QUOTES));
        $path = (string) preg_replace('#^\.\./#', '', $path);
        $path = ltrim($path, '/');
        if ($path === '' || $path === '#') {
            return true;
        }
        if (simad_feature_path_is_exempt($path)) {
            return true;
        }
        $code = simad_feature_code_for_path($path);
        if ($code === null) {
            return true;
        }
        return simad_feature_entitled($code);
    }
}

if (!function_exists('simad_feature_is_api_request')) {
    function simad_feature_is_api_request(): bool
    {
        $path = simad_feature_script_path();
        if (preg_match('#^api/#', $path) === 1) {
            return true;
        }
        $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
        $requested = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
        return str_contains($accept, 'application/json') || $requested === 'xmlhttprequest';
    }
}

if (!function_exists('simad_feature_block')) {
    function simad_feature_block(string $code, string $reason = 'feature_not_entitled'): never
    {
        if (PHP_SAPI === 'cli') {
            throw new RuntimeException('Fitur tidak tersedia: ' . $code . ' (' . $reason . ')');
        }
        $config = simad_feature_config();
        $package = is_array($config) ? (string) ($config['package']['name'] ?? '') : '';
        $message = $reason === 'config_unavailable' || $reason === 'config_expired'
            ? 'Konfigurasi paket belum tersedia atau sudah kedaluwarsa. Hubungkan ulang SIMAD ke Superadmin.'
            : ($reason === 'read_only'
                ? 'Masa uji sudah berakhir. SIMAD masuk mode baca saja sampai lisensi diaktivasi.'
                : 'Fitur ini tidak termasuk dalam paket langganan Anda.');

        if (simad_feature_is_api_request()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'status' => 'error',
                'code' => $reason,
                'feature' => $code,
                'package' => $package,
                'message' => $message,
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $target = function_exists('app_url')
            ? app_url('/features/upgrade?feature=' . rawurlencode($code) . '&reason=' . rawurlencode($reason))
            : 'features/upgrade?feature=' . rawurlencode($code) . '&reason=' . rawurlencode($reason);
        if (!headers_sent()) {
            header('Location: ' . $target, true, 302);
        }
        echo '<!doctype html><meta charset="utf-8"><title>Fitur tidak tersedia</title>'
            . '<p>Fitur <code>' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</code> tidak tersedia pada paket Anda.</p>'
            . '<p><a href="' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . '">Lihat halaman upgrade</a></p>';
        exit;
    }
}

if (!function_exists('simad_feature_require')) {
    function simad_feature_require(string $code): void
    {
        if (!simad_feature_entitled($code)) {
            simad_feature_block($code);
        }
    }
}

if (!function_exists('simad_feature_guard_web_request')) {
    /**
     * Hooked once at the end of config/functions.php.
     * Unmapped pages are left untouched so existing modules keep working.
     */
    function simad_feature_guard_web_request(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $path = simad_feature_script_path();
        if (simad_feature_path_is_exempt($path)) {
            return;
        }
        if (function_exists('isLoggedIn') && !isLoggedIn()) {
            return; // biarkan alur login normal menangani autentikasi
        }
        if (!isset($_SESSION['user_id'])) {
            return;
        }
        $code = simad_feature_code_for_path($path);
        if ($code === null) {
            return;
        }
        if (simad_feature_is_read_only()) {
            if (simad_feature_request_is_write()) {
                simad_feature_block($code, 'read_only');
            }
            return;
        }
        if (!simad_feature_entitled($code)) {
            $state = simad_feature_cache_state();
            $reason = (!$state['valid'] || !simad_feature_config_fresh()) ? 'config_unavailable' : 'feature_not_entitled';
            simad_feature_block($code, $reason);
        }
    }
}

if (!function_exists('simad_feature_guard_api_request')) {
    function simad_feature_guard_api_request(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }
        $path = simad_feature_script_path();
        if (simad_feature_path_is_exempt($path) || preg_match('#^api/#', $path) !== 1) {
            return;
        }
        $code = simad_feature_code_for_path($path);
        if ($code === null) {
            return;
        }
        if (simad_feature_is_read_only()) {
            if (simad_feature_request_is_write()) {
                simad_feature_block($code, 'read_only');
            }
            return;
        }
        if (!simad_feature_entitled($code)) {
            $state = simad_feature_cache_state();
            $reason = (!$state['valid'] || !simad_feature_config_fresh()) ? 'config_unavailable' : 'feature_not_entitled';
            simad_feature_block($code, $reason);
        }
    }
}

if (!function_exists('simad_feature_status')) {
    function simad_feature_status(): array
    {
        $state = simad_feature_cache_state();
        $config = $state['config'];
        $features = is_array($config) ? (array) ($config['features'] ?? []) : [];
        $fetched = $state['fetched_at'] ? strtotime($state['fetched_at']) : false;
        $ageDays = $fetched !== false ? (int) floor((time() - $fetched) / 86400) : null;
        return [
            'valid' => $state['valid'] && simad_feature_config_fresh(),
            'error' => $state['error'],
            'config_version' => is_array($config) ? (int) ($config['config_version'] ?? 0) : null,
            'package' => is_array($config) ? ($config['package'] ?? null) : null,
            'feature_count' => count($features),
            'features' => array_map('strval', $features),
            'fetched_at' => $state['fetched_at'],
            'age_days' => $ageDays,
            'max_age_days' => simad_feature_cache_max_age_days(),
            'credentials_configured' => simad_feature_credentials_configured(),
            'enforce' => simad_feature_client_config()['enforce'],
        ];
    }
}
