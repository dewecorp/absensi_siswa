<?php
/**
 * Aksi lisensi: aktivasi, sinkronisasi, pengecekan, dan view model.
 */

require_once __DIR__ . '/license.php';

if (!function_exists('simad_license_save_token')) {
    function simad_license_save_token(array $tokenData): bool
    {
        $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) return false;
        $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n", LOCK_EX);
        $file = $dir . DIRECTORY_SEPARATOR . 'license_token.json';
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        $ok = @file_put_contents($tmp, json_encode($tokenData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
        if ($ok) $ok = @rename($tmp, $file);
        if (!$ok) @unlink($tmp);
        return $ok;
    }
}

if (!function_exists('simad_license_read_token')) {
    function simad_license_read_token(): ?array
    {
        $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'license_token.json';
        if (!is_file($file)) return null;
        $raw = @file_get_contents($file);
        $d = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($d) ? $d : null;
    }
}

if (!function_exists('simad_license_apply_remote_data')) {
    /**
     * Terapkan data lisensi/paket dari Superadmin ke DB lokal (tanpa menyimpan secret ke log).
     */
    function simad_license_apply_remote_data(PDO $pdo, array $data, string $licenseKey = ''): void
    {
        $row = simad_license_ensure_installation($pdo);
        $license = is_array($data['license'] ?? null) ? $data['license'] : $data;
        $package = is_array($data['package'] ?? null) ? $data['package'] : (is_array($license['package'] ?? null) ? $license['package'] : []);
        $installation = is_array($data['installation'] ?? null) ? $data['installation'] : [];

        $clientId = trim((string) ($data['client_id'] ?? $installation['client_id'] ?? $row['client_id'] ?? ''));
        $apiSecret = trim((string) ($data['api_secret'] ?? $data['client_secret'] ?? $installation['api_secret'] ?? $installation['client_secret'] ?? ''));
        $superadminBase = rtrim(trim((string) ($data['superadmin_base'] ?? simad_feature_client_config()['superadmin_base'])), '/');

        // Simpan kredensial lokal bila diberikan (hanya server-side).
        $local = simad_license_local_read();
        if ($clientId !== '') $local['client_id'] = $clientId;
        if ($apiSecret !== '') $local['api_secret'] = $apiSecret;
        if ($superadminBase !== '') $local['superadmin_base'] = $superadminBase;
        $local['installation_id'] = (string) ($row['installation_id'] ?? $local['installation_id'] ?? '');
        $domainLocal = trim((string) ($data['domain'] ?? ''));
        if ($domainLocal === '') $domainLocal = trim((string) ($row['domain'] ?? ''));
        if ($domainLocal !== '') $local['domain'] = $domainLocal;
        $licenseNo = trim((string) ($data['license_number'] ?? ''));
        if ($licenseNo !== '') $local['license_number'] = $licenseNo;
        if (!empty($local['installation_id'])) simad_license_local_write($local);

        $status = strtolower(trim((string) ($license['status'] ?? $data['status'] ?? 'active')));
        $type = strtolower(trim((string) ($license['type'] ?? $license['license_type'] ?? $data['license_type'] ?? '')));
        $pkgName = trim((string) ($package['name'] ?? $license['package_name'] ?? $data['package_name'] ?? ''));
        $starts = $license['starts_at'] ?? $license['start_date'] ?? $data['starts_at'] ?? null;
        $ends = $license['ends_at'] ?? $license['end_date'] ?? $data['ends_at'] ?? null;
        $activatedAt = $license['activated_at'] ?? $data['activated_at'] ?? null;
        $payment = $license['payment_status'] ?? $data['payment_status'] ?? null;
        $userLimit = isset($license['user_limit']) ? (int) $license['user_limit'] : (isset($data['user_limit']) ? (int) $data['user_limit'] : null);
        $updateEntitled = $license['update_entitled'] ?? $license['update_entitlement'] ?? $package['update_entitled'] ?? $data['update_entitled'] ?? $data['update_entitlement'] ?? null;
        $updateExpires = $license['update_expires_at'] ?? $package['update_expires_at'] ?? $data['update_expires_at'] ?? null;
        $licenseNumber = trim((string) ($data['license_number'] ?? $license['license_number'] ?? ''));
        $perpetualToken = $data['perpetual_token'] ?? $license['perpetual_token'] ?? null;
        $domain = trim((string) ($data['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($row['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));

        $fields = [
            'client_id' => $clientId !== '' ? $clientId : ($row['client_id'] ?? null),
            'license_type' => $type !== '' ? $type : ($row['license_type'] ?? null),
            'package_name' => $pkgName !== '' ? $pkgName : ($row['package_name'] ?? null),
            'status' => $status !== '' ? $status : ($row['status'] ?? 'pending_activation'),
            'activated_at' => $activatedAt ?: ($row['activated_at'] ?? null),
            'starts_at' => $starts ?: null,
            'ends_at' => $ends ?: null,
            'payment_status' => $payment ?: null,
            'user_limit' => $userLimit,
            'update_entitled' => $updateEntitled === null ? null : ($updateEntitled ? 1 : 0),
            'update_expires_at' => $updateExpires ?: null,
            'last_sync_at' => simad_license_now(),
            'last_validation_at' => simad_license_now(),
            'last_validation_status' => $status !== '' ? $status : 'unknown',
            'last_error' => null,
            'superadmin_base' => $superadminBase !== '' ? $superadminBase : ($row['superadmin_base'] ?? null),
            'domain' => $domain !== '' ? $domain : ($row['domain'] ?? null),
            'license_number' => $licenseNumber !== '' ? $licenseNumber : ($row['license_number'] ?? null),
            'registered_at' => $row['registered_at'] ?? simad_license_now(),
        ];
        if ($perpetualToken !== null && $perpetualToken !== '') {
            $fields['perpetual_token'] = is_string($perpetualToken) ? $perpetualToken : json_encode($perpetualToken, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($licenseKey !== '') {
            $fields['license_key_masked'] = simad_license_mask_key($licenseKey);
            $fields['license_key_hash'] = simad_license_hash_key($licenseKey);
        }

        $sets = [];
        $params = [];
        foreach ($fields as $k => $v) {
            $sets[] = "$k = ?";
            $params[] = $v;
        }
        $params[] = 1;
        $pdo->prepare('UPDATE tb_app_license SET ' . implode(', ', $sets) . ', updated_at = NOW() WHERE id = ?')->execute($params);

        // Simpan token lisensi bertanda tangan (jika ada) untuk verifikasi offline.
        $token = $data['license_token'] ?? $data['certificate'] ?? $data['signed_token'] ?? null;
        if (is_array($token) || is_string($token)) {
            simad_license_save_token([
                'saved_at' => date('c'),
                'installation_id' => (string) ($row['installation_id'] ?? ''),
                'token' => $token,
                'signature' => $data['token_signature'] ?? null,
                'key_id' => $data['token_key_id'] ?? null,
            ]);
        }

        // Bila respons menyertakan config paket/fitur (format feature config), simpan ke cache fitur.
        $featureConfig = $data['feature_config'] ?? $data['package_config'] ?? null;
        if (is_array($featureConfig)) {
            $rawBody = json_encode(['success' => true, 'data' => $featureConfig], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $sig = (string) ($data['feature_config_signature'] ?? '');
            if ($sig !== '' && function_exists('simad_feature_cache_write')) {
                simad_feature_cache_write($pdo, $rawBody, $sig, $featureConfig);
            } else {
                // Simpan cache lokal sebagai data informatif; gate tetap memverifikasi signature normal.
                $cacheFile = simad_feature_client_config()['cache_file'];
                $dir = dirname($cacheFile);
                if (!is_dir($dir)) @mkdir($dir, 0775, true);
                $cache = ['payload' => $featureConfig, 'raw_body' => $rawBody, 'signature' => $sig, 'checksum' => hash('sha256', $rawBody), 'fetched_at' => date('c'), 'source' => 'license_activation'];
                @file_put_contents($cacheFile . '.informational.json', json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
            }
        }
    }
}

if (!function_exists('simad_license_activate')) {
    function simad_license_activate(PDO $pdo, string $licenseKey, array $actor = []): array
    {
        $licenseKey = trim($licenseKey);
        if ($licenseKey === '' || strlen($licenseKey) < 8) {
            return ['ok' => false, 'error' => 'invalid_format', 'message' => 'Token aktivasi / License Key tidak valid.'];
        }
        $row = simad_license_ensure_installation($pdo);
        $actor = $actor ?: simad_license_actor();
        $local = simad_license_local_read();
        $domain = trim((string) ($local['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($row['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $installationId = trim((string) ($row['installation_id'] ?? $local['installation_id'] ?? ''));

        // Payload sesuai spec Superadmin (activation_token) + kompatibilitas field lama.
        $payload = [
            'installation_id' => $installationId,
            'activation_token' => $licenseKey,
            'license_key' => $licenseKey, // kompatibilitas
            'domain' => $domain,
            'fingerprint' => substr(hash('sha256', php_uname('n') . '|' . php_uname('s') . '|' . $domain . '|' . $installationId), 0, 40),
            'version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: '1.0.0',
            'institution_name' => simad_license_institution_name($pdo),
            'installation_type' => (string) ($row['installation_type'] ?? simad_license_detect_installation_type()),
            'hostname' => (string) ($_SERVER['HTTP_HOST'] ?? php_uname('n')),
            'php_version' => PHP_VERSION,
        ];

        $res = simad_license_http_post($pdo, '/api/v1/license/activate', $payload, false);
        if (!$res['ok']) {
            $msg = $res['message'] ?: 'Aktivasi gagal.';
            simad_license_audit($pdo, 'activation_failed', 'failed', $msg, $actor);
            $pdo->prepare("UPDATE tb_app_license SET last_error = ?, last_validation_at = NOW(), last_validation_status = 'failed', updated_at = NOW() WHERE id = 1")
                ->execute([mb_substr($msg, 0, 500)]);
            return ['ok' => false, 'error' => $res['error'] ?? 'activation_failed', 'message' => $msg];
        }

        $data = is_array($res['data']) ? $res['data'] : [];
        simad_license_apply_remote_data($pdo, $data, $licenseKey);
        // Refresh config agar kredensial baru terbaca dalam request yang sama.
        simad_feature_client_config(true);
        simad_license_audit($pdo, 'activation_success', 'success', 'Lisensi berhasil diaktivasi dan diverifikasi.', $actor);

        // Setelah aktivasi, coba sinkronkan fitur/paket memakai mekanisme existing.
        $sync = null;
        try {
            if (simad_feature_credentials_configured(true)) {
                $sync = simad_feature_sync($pdo);
            }
        } catch (Throwable $e) {
            $sync = ['error' => $e->getMessage()];
        }

        return ['ok' => true, 'message' => $res['message'] ?: 'Lisensi berhasil diaktivasi.', 'data' => $data, 'sync' => $sync];
    }
}

if (!function_exists('simad_license_sync')) {
    function simad_license_sync(PDO $pdo, array $actor = [], bool $manual = false): array
    {
        $row = simad_license_ensure_installation($pdo);
        $actor = $actor ?: simad_license_actor();
        if (!simad_feature_credentials_configured()) {
            return ['ok' => false, 'error' => 'credentials_missing', 'message' => 'Instalasi belum teraktivasi / kredensial belum tersedia.'];
        }
        $local = simad_license_local_read();
        $domain = trim((string) ($local['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($row['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $payload = [
            'installation_id' => (string) ($row['installation_id'] ?? ''),
            'domain' => $domain,
            'manual' => $manual,
            'license_number' => (string) ($row['license_number'] ?? ($local['license_number'] ?? '')),
            'current_status' => (string) ($row['status'] ?? ''),
            'version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: '1.0.0',
        ];

        // Spec utama: POST /api/v1/license/validate
        $res = simad_license_http_post($pdo, '/api/v1/license/validate', $payload, false);
        // Kompatibilitas fallback bila endpoint validate belum ada.
        if (!$res['ok'] && in_array((string)($res['error'] ?? ''), ['request_failed', 'invalid_response'], true)) {
            $res2 = simad_license_http_post($pdo, '/api/v1/license/sync', $payload, false);
            if (!empty($res2['ok']) || !empty($res2['http_status'])) $res = $res2;
        }

        if (!$res['ok']) {
            $msg = $res['message'] ?: 'Sinkronisasi lisensi gagal.';
            simad_license_audit($pdo, 'license_sync_failed', 'failed', $msg, $actor);
            $pdo->prepare("UPDATE tb_app_license SET last_error = ?, updated_at = NOW() WHERE id = 1")->execute([mb_substr($msg, 0, 500)]);
            // Tetap coba sync feature config existing (mungkin masih bisa)
            $featureSync = null;
            try { $featureSync = simad_feature_pull_config($pdo); } catch (Throwable $e) { $featureSync = ['ok' => false, 'error' => $e->getMessage()]; }
            return ['ok' => false, 'error' => $res['error'] ?? 'sync_failed', 'message' => $msg, 'feature_sync' => $featureSync];
        }

        $data = is_array($res['data']) ? $res['data'] : [];
        simad_license_apply_remote_data($pdo, $data, '');
        simad_feature_client_config(true);
        simad_license_audit($pdo, 'license_sync_success', 'success', $manual ? 'Sinkronisasi lisensi manual berhasil.' : 'Sinkronisasi lisensi berhasil.', $actor);

        // Best-effort heartbeat (spec Superadmin).
        try {
            simad_license_http_post($pdo, '/api/v1/installations/heartbeat', [
                'installation_id' => (string) ($row['installation_id'] ?? ''),
                'domain' => $domain,
                'version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: '1.0.0',
                'status' => (string) ($data['status'] ?? $row['status'] ?? 'active'),
            ], false);
        } catch (Throwable $e) {
            // non-fatal
        }

        $featureSync = null;
        try { $featureSync = simad_feature_sync($pdo); } catch (Throwable $e) { $featureSync = ['ok' => false, 'error' => $e->getMessage()]; }

        return ['ok' => true, 'message' => $res['message'] ?: 'Sinkronisasi berhasil.', 'data' => $data, 'feature_sync' => $featureSync];
    }
}

if (!function_exists('simad_license_check_connection')) {
    function simad_license_check_connection(PDO $pdo): array
    {
        $row = simad_license_ensure_installation($pdo);
        $config = simad_feature_client_config();
        $base = rtrim((string) ($config['superadmin_base'] ?? ''), '/');
        if ($base === '') {
            return ['ok' => false, 'error' => 'superadmin_not_configured', 'message' => 'URL Superadmin belum dikonfigurasi.'];
        }

        $local = simad_license_local_read();
        $domain = trim((string) ($local['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($row['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $payload = [
            'installation_id' => (string) ($row['installation_id'] ?? ''),
            'domain' => $domain,
            'version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: '1.0.0',
        ];

        // Coba heartbeat/validate (signed bila secret ada), lalu fallback ke package/config.
        $res = simad_license_http_post($pdo, '/api/v1/installations/heartbeat', $payload, false);
        if (!$res['ok']) {
            $res = simad_license_http_post($pdo, '/api/v1/license/validate', $payload, false);
        }
        if (!$res['ok']) {
            // Fallback: coba GET package/config yang sudah ada di feature client
            try {
                simad_feature_client_config(true);
                $pull = simad_feature_pull_config($pdo);
                if (!empty($pull['ok'])) {
                    simad_license_audit($pdo, 'connection_check', 'success', 'Koneksi OK via package/config.');
                    $pdo->prepare("UPDATE tb_app_license SET last_error = NULL, updated_at = NOW() WHERE id = 1")->execute();
                    return ['ok' => true, 'message' => 'Koneksi Superadmin berhasil (via konfigurasi paket).', 'fallback' => true];
                }
                $msg = 'Koneksi gagal: ' . (string) ($pull['error'] ?? 'unknown');
                simad_license_audit($pdo, 'connection_check', 'failed', $msg);
                return ['ok' => false, 'error' => (string) ($pull['error'] ?? 'connection_failed'), 'message' => 'Superadmin tidak dapat dihubungi. Periksa URL/kredensial/domain/Installation ID.'];
            } catch (Throwable $e) {
                simad_license_audit($pdo, 'connection_check', 'failed', 'Exception saat cek koneksi.');
                return ['ok' => false, 'error' => 'connection_failed', 'message' => 'Superadmin tidak dapat dihubungi.'];
            }
        }

        simad_license_audit($pdo, 'connection_check', 'success', 'Koneksi Superadmin berhasil.');
        $pdo->prepare("UPDATE tb_app_license SET last_error = NULL, updated_at = NOW() WHERE id = 1")->execute();
        return ['ok' => true, 'message' => $res['message'] ?: 'Koneksi Superadmin berhasil.'];
    }
}

if (!function_exists('simad_license_status_label')) {
    function simad_license_status_label(string $status): string
    {
        $map = [
            'active' => 'Aktif',
            'pending_activation' => 'Menunggu aktivasi',
            'pending_payment' => 'Menunggu pembayaran',
            'expired' => 'Kedaluwarsa',
            'suspended' => 'Ditangguhkan',
            'revoked' => 'Dicabut',
            'invalid' => 'Tidak valid',
            'trial' => 'Trial',
            'grace_period' => 'Masa tenggang',
        ];
        return $map[strtolower(trim($status))] ?? ucfirst(str_replace('_', ' ', $status));
    }
}

if (!function_exists('simad_license_type_label')) {
    function simad_license_type_label(string $type): string
    {
        $map = ['subscription' => 'Subscription', 'perpetual' => 'Perpetual', 'internal' => 'Internal', 'trial' => 'Trial'];
        return $map[strtolower(trim($type))] ?? ($type !== '' ? ucfirst($type) : '-');
    }
}

if (!function_exists('simad_license_should_show_expiry')) {
    function simad_license_should_show_expiry(string $type): bool
    {
        return in_array(strtolower(trim($type)), ['subscription', 'trial', ''], true);
    }
}

if (!function_exists('simad_license_recent_audits')) {
    function simad_license_recent_audits(PDO $pdo, int $limit = 20): array
    {
        simad_license_schema($pdo);
        $limit = max(1, min(100, $limit));
        $stmt = $pdo->query("SELECT event_time, action, status, actor_type, actor_name, note FROM tb_license_audit_log ORDER BY id DESC LIMIT " . (int) $limit);
        return $stmt ? ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []) : [];
    }
}

if (!function_exists('simad_license_status')) {
    function simad_license_status(PDO $pdo): array
    {
        $row = simad_license_ensure_installation($pdo);
        $config = simad_feature_client_config();
        $featureStatus = function_exists('simad_feature_status') ? simad_feature_status() : [];
        $local = simad_license_local_credentials();

        $superadminBase = rtrim((string) ($config['superadmin_base'] ?? ''), '/');
        $hasSecret = trim((string) ($config['api_secret'] ?? '')) !== '';
        $hasInstallation = trim((string) ($config['installation_id'] ?? ($row['installation_id'] ?? ''))) !== '';
        $connectedConfigured = $superadminBase !== '' && $hasInstallation;
        $lastError = (string) ($row['last_error'] ?? '');

        return [
            'installation' => [
                'institution_name' => (string) ($row['institution_name'] ?? simad_license_institution_name($pdo)),
                'installation_id' => (string) ($row['installation_id'] ?? ''),
                'client_id' => (string) ($row['client_id'] ?? $local['client_id'] ?? ''),
                'installed_at' => $row['installed_at'] ?? null,
                'app_version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: 'unknown',
                'installation_type' => (string) ($row['installation_type'] ?? simad_license_detect_installation_type()),
                'registered_at' => $row['registered_at'] ?? null,
                'is_registered' => !empty($row['registered_at']) || $hasSecret,
            ],
            'license' => [
                'license_key_masked' => (string) ($row['license_key_masked'] ?? ''),
                'type' => (string) ($row['license_type'] ?? ''),
                'type_label' => simad_license_type_label((string) ($row['license_type'] ?? '')),
                'package_name' => (string) ($row['package_name'] ?? ($featureStatus['package']['name'] ?? '')),
                'status' => (string) ($row['status'] ?? 'pending_activation'),
                'status_label' => simad_license_status_label((string) ($row['status'] ?? 'pending_activation')),
                'activated_at' => $row['activated_at'] ?? null,
                'starts_at' => $row['starts_at'] ?? null,
                'ends_at' => $row['ends_at'] ?? null,
                'payment_status' => $row['payment_status'] ?? null,
                'user_limit' => $row['user_limit'] ?? null,
                'update_entitled' => $row['update_entitled'],
                'update_expires_at' => $row['update_expires_at'] ?? null,
                'show_expiry' => simad_license_should_show_expiry((string) ($row['license_type'] ?? '')),
            ],
            'connection' => [
                'superadmin_base' => $superadminBase,
                'configured' => $connectedConfigured,
                'has_secret' => $hasSecret,
                'last_sync_at' => $row['last_sync_at'] ?? null,
                'last_validation_at' => $row['last_validation_at'] ?? null,
                'last_validation_status' => $row['last_validation_status'] ?? null,
                'last_error' => $lastError,
            ],
            'feature_status' => $featureStatus,
        ];
    }
}
