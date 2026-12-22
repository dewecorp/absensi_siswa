<?php
/**
 * Modul Lisensi & Aktivasi SIMAD.
 *
 * - Identitas instalasi (installation_id/client_id) dibuat otomatis dan disimpan lokal.
 * - Aktivasi memakai License Key saja; komunikasi ke Superadmin via backend (HTTPS).
 * - Kredensial/token sensitif disimpan server-side, tidak pernah ke frontend/log.
 * - Respons lisensi/token diverifikasi dengan tanda tangan asimetris (Ed25519) bila tersedia.
 */

require_once __DIR__ . '/license_store.php';
require_once __DIR__ . '/license_reset.php';
require_once __DIR__ . '/../config/feature_client.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/client.php';
require_once __DIR__ . '/gate.php';

if (!function_exists('simad_license_schema')) {
    function simad_license_schema(PDO $pdo): void
    {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tb_app_license (
                id INT PRIMARY KEY,
                installation_id VARCHAR(100) NOT NULL,
                client_id VARCHAR(100) NULL,
                institution_name VARCHAR(190) NULL,
                installation_type VARCHAR(20) NOT NULL DEFAULT 'self_hosted',
                installed_at DATETIME NULL,
                trial_started_at DATETIME NULL,
                registered_at DATETIME NULL,
                license_key_masked VARCHAR(64) NULL,
                license_key_hash VARCHAR(128) NULL,
                license_type VARCHAR(30) NULL,
                package_name VARCHAR(120) NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'pending_activation',
                activated_at DATETIME NULL,
                starts_at DATETIME NULL,
                ends_at DATETIME NULL,
                payment_status VARCHAR(40) NULL,
                user_limit INT NULL,
                update_entitled TINYINT(1) NULL,
                update_expires_at DATETIME NULL,
                last_sync_at DATETIME NULL,
                last_validation_at DATETIME NULL,
                last_validation_status VARCHAR(40) NULL,
                monitoring_consent TINYINT(1) NOT NULL DEFAULT 0,
                last_heartbeat_at DATETIME NULL,
                last_error TEXT NULL,
                superadmin_base VARCHAR(255) NULL,
                bound_host VARCHAR(190) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS tb_license_audit_log (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                event_time DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                action VARCHAR(60) NOT NULL,
                status VARCHAR(20) NOT NULL,
                actor_type VARCHAR(30) NULL,
                actor_id VARCHAR(60) NULL,
                actor_name VARCHAR(120) NULL,
                note TEXT NULL,
                ip_address VARCHAR(64) NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Kolom tambahan untuk kompatibilitas spec Superadmin (aman jika sudah ada).
        $extraCols = [
            'domain' => "ALTER TABLE tb_app_license ADD COLUMN domain VARCHAR(190) NULL AFTER superadmin_base",
            'license_number' => "ALTER TABLE tb_app_license ADD COLUMN license_number VARCHAR(100) NULL AFTER license_key_hash",
            'perpetual_token' => "ALTER TABLE tb_app_license ADD COLUMN perpetual_token TEXT NULL AFTER update_expires_at",
            'monitoring_consent' => "ALTER TABLE tb_app_license ADD COLUMN monitoring_consent TINYINT(1) NOT NULL DEFAULT 0 AFTER last_validation_status",
            'last_heartbeat_at' => "ALTER TABLE tb_app_license ADD COLUMN last_heartbeat_at DATETIME NULL AFTER monitoring_consent",
            'trial_started_at' => "ALTER TABLE tb_app_license ADD COLUMN trial_started_at DATETIME NULL AFTER installed_at",
            'bound_host' => "ALTER TABLE tb_app_license ADD COLUMN bound_host VARCHAR(190) NULL AFTER domain",
        ];
        foreach ($extraCols as $col => $sql) {
            try {
                $stmt = $pdo->prepare("SHOW COLUMNS FROM tb_app_license LIKE ?");
                $stmt->execute([$col]);
                if (!$stmt->fetchColumn()) {
                    $pdo->exec($sql);
                }
            } catch (Throwable $e) {
                // abaikan; jangan gagalkan boot
            }
        }
    }
}

if (!function_exists('simad_license_now')) {
    function simad_license_now(): string
    {
        return date('Y-m-d H:i:s');
    }
}

if (!function_exists('simad_license_generate_installation_id')) {
    function simad_license_generate_installation_id(): string
    {
        try {
            $rand = strtoupper(bin2hex(random_bytes(8)));
        } catch (Throwable $e) {
            $rand = strtoupper(substr(sha1(uniqid((string) mt_rand(), true)), 0, 16));
        }
        return 'INS-' . date('Ymd') . '-' . $rand;
    }
}

if (!function_exists('simad_license_generate_client_id')) {
    function simad_license_generate_client_id(): string
    {
        try {
            $rand = strtoupper(bin2hex(random_bytes(6)));
        } catch (Throwable $e) {
            $rand = strtoupper(substr(sha1(uniqid((string) mt_rand(), true)), 0, 12));
        }
        return 'CL-' . $rand;
    }
}

if (!function_exists('simad_license_mask_key')) {
    function simad_license_mask_key(?string $key): string
    {
        $key = trim((string) $key);
        if ($key === '') {
            return '';
        }
        $len = strlen($key);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($key, 0, 4) . str_repeat('*', max(4, $len - 8)) . substr($key, -4);
    }
}

if (!function_exists('simad_license_hash_key')) {
    function simad_license_hash_key(string $key): string
    {
        return hash('sha256', trim($key));
    }
}

if (!function_exists('simad_license_actor')) {
    function simad_license_actor(): array
    {
        $type = 'system';
        $id = '';
        $name = 'Sistem';
        if (PHP_SAPI !== 'cli' && !empty($_SESSION['user_id'])) {
            $type = 'user';
            $id = (string) $_SESSION['user_id'];
            $name = (string) ($_SESSION['nama'] ?? $_SESSION['username'] ?? 'Pengguna');
        } elseif (PHP_SAPI === 'cli') {
            $type = 'cli';
            $name = 'CLI';
        }
        return ['type' => $type, 'id' => $id, 'name' => $name];
    }
}

if (!function_exists('simad_license_audit')) {
    function simad_license_audit(PDO $pdo, string $action, string $status, string $note = '', ?array $actor = null): void
    {
        try {
            simad_license_schema($pdo);
            $actor = $actor ?: simad_license_actor();
            $stmt = $pdo->prepare("INSERT INTO tb_license_audit_log (event_time, action, status, actor_type, actor_id, actor_name, note, ip_address) VALUES (NOW(), ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                mb_substr($action, 0, 60),
                mb_substr($status, 0, 20),
                mb_substr((string) ($actor['type'] ?? 'system'), 0, 30),
                mb_substr((string) ($actor['id'] ?? ''), 0, 60),
                mb_substr((string) ($actor['name'] ?? 'Sistem'), 0, 120),
                $note !== '' ? mb_substr($note, 0, 1000) : null,
                PHP_SAPI === 'cli' ? 'cli' : mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64),
            ]);
            simad_license_prune_audit_log($pdo, 24);
        } catch (Throwable $e) {
            error_log('License audit log failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('simad_license_prune_audit_log')) {
    /**
     * Hapus riwayat aktivitas lisensi yang lebih tua dari batas retensi.
     * Default 24 jam agar box riwayat aktivasi tidak menumpuk data lama.
     */
    function simad_license_prune_audit_log(PDO $pdo, int $hours = 24): int
    {
        $hours = max(1, $hours);
        try {
            $deleted = $pdo->exec("DELETE FROM tb_license_audit_log WHERE event_time < DATE_SUB(NOW(), INTERVAL {$hours} HOUR)");
            return $deleted !== false ? (int) $deleted : 0;
        } catch (Throwable $e) {
            error_log('License audit prune failed: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('simad_license_available_features')) {
    /**
     * Filter katalog lokal agar hanya memuat fitur yang tersedia untuk paket aktif.
     * Fitur yang tidak berhak tidak boleh terlihat oleh client.
     */
    function simad_license_available_features(array $features, array $entitledCodes, bool $isInternalPackage = false): array
    {
        $entitled = [];
        foreach ($entitledCodes as $code) {
            $normalized = strtolower(trim((string) $code));
            if ($normalized !== '') {
                $entitled[$normalized] = true;
            }
        }
        $visible = [];
        foreach ($features as $feature) {
            if (!is_array($feature)) {
                continue;
            }
            $code = strtolower(trim((string) ($feature['code'] ?? '')));
            if ($code === '' || !isset($entitled[$code])) {
                continue;
            }
            if (!$isInternalPackage && function_exists('simad_feature_is_internal_only') && simad_feature_is_internal_only($code)) {
                continue;
            }
            $visible[] = $feature;
        }
        return array_values($visible);
    }
}

if (!function_exists('simad_license_get_installation_row')) {
    function simad_license_get_installation_row(PDO $pdo): ?array
    {
        simad_license_schema($pdo);
        $stmt = $pdo->query("SELECT * FROM tb_app_license WHERE id = 1 LIMIT 1");
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('simad_license_detect_installation_type')) {
    function simad_license_detect_installation_type(): string
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
        if ($host === '' || $host === 'localhost' || $host === '127.0.0.1' || str_ends_with($host, '.test') || str_ends_with($host, '.local')) {
            return 'self_hosted';
        }
        // Default self_hosted; admin dapat melihat info ini. Cloud biasanya di domain publik.
        return 'cloud';
    }
}

if (!function_exists('simad_license_institution_name')) {
    function simad_license_institution_name(PDO $pdo): string
    {
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'tb_profil_madrasah'");
            if ($stmt && $stmt->fetchColumn()) {
                $row = $pdo->query("SELECT nama_madrasah FROM tb_profil_madrasah LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $name = trim((string) ($row['nama_madrasah'] ?? ''));
                if ($name !== '') return $name;
            }
        } catch (Throwable $e) {
        }
        try {
            $stmt = $pdo->query("SHOW TABLES LIKE 'profil_madrasah'");
            if ($stmt && $stmt->fetchColumn()) {
                $row = $pdo->query("SELECT nama_madrasah FROM profil_madrasah LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $name = trim((string) ($row['nama_madrasah'] ?? ''));
                if ($name !== '') return $name;
            }
        } catch (Throwable $e) {
        }
        return 'Madrasah';
    }
}

if (!function_exists('simad_license_ensure_installation')) {
    function simad_license_ensure_installation(PDO $pdo): array
    {
        simad_license_schema($pdo);
        try {
            simad_license_reset_stale_copy_on_hosting($pdo);
        } catch (Throwable $e) {
            error_log('License hosting reset failed: ' . $e->getMessage());
        }
        $row = simad_license_get_installation_row($pdo);
        $local = simad_license_local_read();
        $institution = simad_license_institution_name($pdo);
        $type = simad_license_detect_installation_type();
        $currentDomain = simad_license_current_host();

        if (!$row) {
            $installationId = trim((string) ($local['installation_id'] ?? '')) ?: simad_license_generate_installation_id();
            $clientId = trim((string) ($local['client_id'] ?? '')) ?: simad_license_generate_client_id();
            $stmt = $pdo->prepare("INSERT INTO tb_app_license (id, installation_id, client_id, institution_name, installation_type, installed_at, status, superadmin_base, domain, bound_host, created_at, updated_at)
                VALUES (1, ?, ?, ?, ?, NOW(), 'pending_activation', ?, ?, ?, NOW(), NOW())");
            $stmt->execute([
                $installationId,
                $clientId,
                $institution,
                $type,
                rtrim((string) ($local['superadmin_base'] ?? simad_feature_client_config()['superadmin_base']), '/'),
                $currentDomain !== '' ? $currentDomain : null,
                $currentDomain !== '' ? $currentDomain : null,
            ]);
            $local['installation_id'] = $installationId;
            $local['client_id'] = $clientId;
            if ($currentDomain !== '') {
                $local['bound_host'] = $currentDomain;
                if (trim((string) ($local['domain'] ?? '')) === '') {
                    $local['domain'] = $currentDomain;
                }
            }
            simad_license_local_write($local);
            simad_license_audit($pdo, 'installation_created', 'success', 'Identitas instalasi dibuat otomatis.');
            $row = simad_license_get_installation_row($pdo);
        } else {
            // Sinkronkan nama institusi/type terbaru tanpa mengubah installation_id.
            $updates = [];
            $params = [];
            if ($institution !== '' && $institution !== (string) $row['institution_name']) {
                $updates[] = 'institution_name = ?';
                $params[] = $institution;
            }
            if ($type !== '' && empty($row['installation_type'])) {
                $updates[] = 'installation_type = ?';
                $params[] = $type;
            }
            // Ikat identitas ke host asal. Instalasi lama tanpa penanda diikat
            // ke host saat ini agar salinan dari host lain dapat dideteksi.
            $boundHost = trim((string) ($row['bound_host'] ?? ''));
            if ($currentDomain !== '' && $boundHost === '') {
                $updates[] = 'bound_host = ?';
                $params[] = $currentDomain;
                $boundHost = $currentDomain;
            }
            // Pastikan local store punya installation_id yang sama.
            $localChanged = false;
            if (trim((string) ($local['installation_id'] ?? '')) !== (string) $row['installation_id']) {
                $local['installation_id'] = (string) $row['installation_id'];
                $localChanged = true;
            }
            if (trim((string) ($local['client_id'] ?? '')) === '' && !empty($row['client_id'])) {
                $local['client_id'] = (string) $row['client_id'];
                $localChanged = true;
            }
            if ($boundHost !== '' && trim((string) ($local['bound_host'] ?? '')) !== $boundHost) {
                $local['bound_host'] = $boundHost;
                $localChanged = true;
            }
            if ($localChanged) simad_license_local_write($local);
            if ($updates) {
                $params[] = 1;
                $pdo->prepare('UPDATE tb_app_license SET ' . implode(', ', $updates) . ', updated_at = NOW() WHERE id = ?')->execute($params);
                $row = simad_license_get_installation_row($pdo);
            }
        }

        return $row ?: [];
    }
}

if (!function_exists('simad_license_public_key')) {
    function simad_license_public_key(?string $keyId = null): ?string
    {
        $file = dirname(__DIR__) . '/config/signing_public_keys.php';
        $keys = is_file($file) ? require $file : [];
        if (!is_array($keys)) return null;
        $keyId = $keyId ?: 'simad-license-v1';
        $key = $keys[$keyId] ?? ($keys['simad-release-v1'] ?? null);
        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }
}

if (!function_exists('simad_license_verify_signature')) {
    function simad_license_verify_signature(string $payload, string $signature, ?string $keyId = null): bool
    {
        $signature = trim($signature);
        if ($payload === '' || $signature === '') return false;
        $pub = simad_license_public_key($keyId);
        if ($pub === null) return false;
        $sig = base64_decode($signature, true);
        $key = base64_decode($pub, true);
        if ($sig === false || $key === false) return false;
        if (function_exists('sodium_crypto_sign_verify_detached')) {
            try {
                if (strlen($sig) === SODIUM_CRYPTO_SIGN_BYTES && strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
                    return sodium_crypto_sign_verify_detached($sig, $payload, $key);
                }
            } catch (Throwable $e) {
                // fallback to openssl below
            }
        }
        if (function_exists('openssl_verify') && function_exists('openssl_pkey_get_public')) {
            // Ed25519 raw public key (32 bytes) -> SubjectPublicKeyInfo DER PEM.
            $ed25519PubLen = defined('SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES') ? SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES : 32;
            if (strlen($key) === $ed25519PubLen) {
                $der = hex2bin('302a300506032b6570032100') . $key;
                $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n";
                $pkey = @openssl_pkey_get_public($pem);
                if ($pkey !== false) {
                    $ok = @openssl_verify($payload, $sig, $pem, 0);
                    if ($ok === 1) return true;
                    if ($ok === 0) return false;
                    // $ok === -1: OpenSSL build may not support Ed25519; fall through.
                }
            } elseif (strlen($key) > 32) {
                $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($key), 64, "\n") . "-----END PUBLIC KEY-----\n";
                $ok = @openssl_verify($payload, $sig, $pem, OPENSSL_ALGO_SHA256);
                return $ok === 1;
            }
        }
        return false;
    }
}

if (!function_exists('simad_license_http_post')) {
    /**
     * POST JSON ke Superadmin. Untuk aktivasi awal (belum ada api_secret), signature HMAC
     * dikirim hanya bila secret tersedia; verifikasi utama respons adalah Ed25519.
     */
    function simad_license_http_post(PDO $pdo, string $path, array $payload, bool $requireEd25519 = true): array
    {
        $config = simad_feature_client_config();
        $base = rtrim((string) $config['superadmin_base'], '/');
        if ($base === '') {
            return ['ok' => false, 'error' => 'superadmin_not_configured', 'message' => 'URL Superadmin belum dikonfigurasi.'];
        }

        $row = simad_license_ensure_installation($pdo);
        $installationId = (string) ($row['installation_id'] ?? $config['installation_id']);
        $clientId = (string) ($row['client_id'] ?? '');
        $bodyArr = array_merge([
            'installation_id' => $installationId,
            'client_id' => $clientId,
            'app_version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: 'unknown',
        ], $payload);
        $body = json_encode($bodyArr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $url = $base . $path;

        // Debug ringan (tanpa token/secret): cek field wajib aktivasi.
        if (str_contains($path, '/activate')) {
            $required = ['installation_id', 'activation_token', 'domain'];
            $missing = [];
            foreach ($required as $k) {
                if (!isset($bodyArr[$k]) || trim((string) $bodyArr[$k]) === '') {
                    $missing[] = $k;
                }
            }
            error_log('[SIMAD LICENSE] activate payload: installation_id=' . (string) ($bodyArr['installation_id'] ?? '')
                . ' | domain=' . (string) ($bodyArr['domain'] ?? '')
                . ' | token_len=' . strlen((string) ($bodyArr['activation_token'] ?? ''))
                . ' | missing=' . (implode(',', $missing) ?: '-'));
        }

        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'X-Installation-Id' => $installationId,
            'X-Client-Id' => $clientId,
            'X-App-Version' => $bodyArr['app_version'],
            'User-Agent' => (string) ($config['user_agent'] ?? 'SIMAD-Feature-Client/1.0'),
        ];
        $secret = (string) ($config['api_secret'] ?? '');
        if ($secret !== '') {
            $timestamp = (string) time();
            $nonce = bin2hex(random_bytes(16));
            $headers['X-Timestamp'] = $timestamp;
            $headers['X-Nonce'] = $nonce;
            $headers['X-Signature'] = simad_feature_sign($secret, $installationId, $timestamp, $nonce, $body);
        }

        $response = simad_feature_http_json('POST', $url, $body, $headers);
        if ($response['error'] !== null) {
            $detail = trim((string) $response['error']);
            if ($detail === '' || $detail === 'request_failed') {
                $detail = 'tidak ada respons / DNS gagal';
            }
            error_log('[SIMAD LICENSE] HTTP error ke ' . $url . ': ' . $detail);
            return [
                'ok' => false,
                'error' => 'network_error',
                'message' => 'Gagal menghubungi Superadmin (' . $url . '): ' . $detail,
                'target_url' => $url,
            ];
        }
        $status = (int) ($response['status'] ?? 0);
        $raw = (string) ($response['body'] ?? '');
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'invalid_response', 'message' => 'Respons Superadmin tidak valid.', 'http_status' => $status];
        }

        $sig = (string) ($response['headers']['x-signature-ed25519'] ?? $response['headers']['x-license-signature'] ?? '');
        $keyId = (string) ($response['headers']['x-signature-key-id'] ?? 'simad-license-v1');
        $sigOk = $sig !== '' ? simad_license_verify_signature($raw, $sig, $keyId) : false;
        $hmacOk = $secret !== '' ? simad_feature_verify_response($raw, $response['headers']) : false;

        // Untuk respons penting, butuh minimal salah satu verifikasi yang valid.
        if ($requireEd25519) {
            if ($sig === '' && !$hmacOk) {
                return ['ok' => false, 'error' => 'signature_missing', 'message' => 'Respons Superadmin tidak memiliki tanda tangan yang dapat diverifikasi.', 'http_status' => $status];
            }
            if ($sig !== '' && !$sigOk && !$hmacOk) {
                return ['ok' => false, 'error' => 'signature_invalid', 'message' => 'Tanda tangan respons Superadmin tidak valid.', 'http_status' => $status];
            }
            if ($sig === '' && $secret !== '' && !$hmacOk) {
                return ['ok' => false, 'error' => 'signature_invalid', 'message' => 'Tanda tangan HMAC respons Superadmin tidak valid.', 'http_status' => $status];
            }
        }

        return [
            'ok' => $status >= 200 && $status < 300 && !empty($decoded['success']),
            'http_status' => $status,
            'data' => $decoded['data'] ?? null,
            'message' => (string) ($decoded['message'] ?? ''),
            'error' => !empty($decoded['success']) ? null : (string) ($decoded['error'] ?? 'request_failed'),
            'raw' => $decoded,
            'signature_verified' => $sigOk || $hmacOk,
        ];
    }
}

require_once __DIR__ . '/license_actions.php';
