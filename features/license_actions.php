<?php
/**
 * Aksi lisensi: aktivasi, sinkronisasi, pengecekan, dan view model.
 */

require_once __DIR__ . '/license.php';
require_once __DIR__ . '/database_backup.php';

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

if (!function_exists('simad_license_normalize_update_entitlement')) {
    /**
     * Superadmin mengirim enum: none | included | paid_upgrade.
     * Nilai "none" tidak boleh dianggap truthy.
     */
    function simad_license_normalize_update_entitlement($value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }
        $normalized = strtolower(trim((string) $value));
        if (in_array($normalized, ['none', 'no', 'false', '0', 'excluded', 'not_included'], true)) {
            return false;
        }
        if (in_array($normalized, ['included', 'paid_upgrade', 'yes', 'true', '1'], true)) {
            return true;
        }
        return null;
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
        // Public key rilis diterima otomatis dari respons aktivasi/validasi.
        // Private key tidak pernah dikirim atau disimpan di SIMAD.
        $releasePublicKey = trim((string) ($data['release_signing_public_key'] ?? ''));
        $releaseKeyId = trim((string) ($data['release_signing_key_id'] ?? ''));
        if ($releasePublicKey !== '' && preg_match('/^[A-Za-z0-9+\/=\s]{40,100}$/', $releasePublicKey)) {
            $local['release_signing_public_key'] = preg_replace('/\s+/', '', $releasePublicKey);
            if ($releaseKeyId !== '') $local['release_signing_key_id'] = $releaseKeyId;
        }
        if ($superadminBase !== '') $local['superadmin_base'] = $superadminBase;
        $local['installation_id'] = (string) ($row['installation_id'] ?? $local['installation_id'] ?? '');
        $domainLocal = trim((string) ($data['domain'] ?? ''));
        if ($domainLocal === '') $domainLocal = trim((string) ($row['domain'] ?? ''));
        if ($domainLocal !== '') $local['domain'] = $domainLocal;
        $currentHost = simad_license_current_host();
        if ($currentHost !== '') $local['bound_host'] = $currentHost;
        $licenseNo = trim((string) ($data['license_number'] ?? ''));
        if ($licenseNo !== '') $local['license_number'] = $licenseNo;
        if (!empty($local['installation_id'])) simad_license_local_write($local);

        $status = strtolower(trim((string) ($license['status'] ?? $data['status'] ?? 'active')));
        $type = strtolower(trim((string) ($license['type'] ?? $license['license_type'] ?? $data['license_type'] ?? '')));
        $pkgName = trim((string) ($package['name'] ?? $license['package_name'] ?? $data['package_name'] ?? ''));
        $starts = $license['starts_at'] ?? $license['start_date'] ?? $data['starts_at'] ?? null;
        $ends = $license['ends_at'] ?? $license['end_date'] ?? $data['ends_at'] ?? null;
        $activatedAt = $license['activated_at'] ?? $data['activated_at'] ?? null;
        if (empty($activatedAt) && $status === 'active' && empty($row['activated_at'])) {
            // Server lama mungkin belum mengirim activated_at; catat saat kontak sukses
            // tanpa menimpa tanggal aktivasi yang sudah tersimpan.
            $activatedAt = simad_license_now();
        }
        $payment = $license['payment_status'] ?? $data['payment_status'] ?? null;
        $userLimit = isset($license['user_limit']) ? (int) $license['user_limit'] : (isset($data['user_limit']) ? (int) $data['user_limit'] : null);
        $updateEntitled = simad_license_normalize_update_entitlement(
            $license['update_entitled'] ?? $license['update_entitlement'] ?? $package['update_entitled'] ?? $data['update_entitled'] ?? $data['update_entitlement'] ?? null
        );
        $updateExpires = $license['update_expires_at'] ?? $package['update_expires_at'] ?? $data['update_expires_at'] ?? null;
        $graceDaysRaw = $data['offline_grace_days'] ?? $license['grace_days'] ?? $license['offline_grace_days'] ?? null;
        $graceDays = ($graceDaysRaw !== null && $graceDaysRaw !== '' && is_numeric($graceDaysRaw))
            ? max(0, min(3650, (int) $graceDaysRaw))
            : null;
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
            'starts_at' => $starts ?: ($row['starts_at'] ?? null),
            'ends_at' => $ends ?: ($row['ends_at'] ?? null),
            'offline_grace_days' => $graceDays ?? ($row['offline_grace_days'] ?? null),
            'payment_status' => $payment ?: ($row['payment_status'] ?? null),
            'user_limit' => $userLimit ?? ($row['user_limit'] ?? null),
            'update_entitled' => $updateEntitled === null ? ($row['update_entitled'] ?? null) : ($updateEntitled ? 1 : 0),
            'update_expires_at' => $updateExpires ?: ($row['update_expires_at'] ?? null),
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

        // Cermin status lisensi ke file lokal (server-side). Dipakai gate sebagai
        // fallback bila baris DB hilang/kosong, dan agar masa aktif tetap terbaca.
        try {
            $mirror = simad_license_local_read();
            $mirror['installation_id'] = (string) ($row['installation_id'] ?? $mirror['installation_id'] ?? '');
            $mirror['license_type'] = (string) ($fields['license_type'] ?? '');
            $mirror['license_status'] = (string) ($fields['status'] ?? '');
            $mirror['license_ends_at'] = !empty($fields['ends_at']) ? (string) $fields['ends_at'] : '';
            $mirror['license_activated_at'] = !empty($fields['activated_at']) ? (string) $fields['activated_at'] : '';
            $mirror['license_grace_days'] = isset($fields['offline_grace_days']) ? (int) $fields['offline_grace_days'] : null;
            if ($mirror['installation_id'] !== '') {
                simad_license_local_write($mirror);
            }
        } catch (Throwable $e) {
            // non-fatal: DB tetap sumber utama
        }

        // Status lisensi berubah: buang cache snapshot gate agar penegakan
        // memakai data terbaru pada request yang sama.
        unset($GLOBALS['SIMAD_FEATURE_LICENSE_SNAPSHOT_CACHE']);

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
    function simad_license_activate(PDO $pdo, string $licenseKey, array $actor = [], string $overrideInstallationId = '', string $overrideDomain = ''): array
    {
        $licenseKey = trim($licenseKey);
        // Token berupa hex; buang spasi/baris baru akibat copy-paste.
        $licenseKey = preg_replace('/\s+/', '', $licenseKey) ?? $licenseKey;
        if ($licenseKey === '' || strlen($licenseKey) < 8) {
            return ['ok' => false, 'error' => 'invalid_format', 'message' => 'Token aktivasi / License Key tidak valid.'];
        }
        $row = simad_license_ensure_installation($pdo);
        $actor = $actor ?: simad_license_actor();
        $local = simad_license_local_read();

        $domain = trim($overrideDomain);
        if ($domain === '') $domain = trim((string) ($local['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($row['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $domain = preg_replace('#^https?://#i', '', $domain);
        $domain = trim((string) $domain, "/ \t\n\r\0\x0B");

        $installationId = strtoupper(trim($overrideInstallationId));
        if ($installationId === '') $installationId = trim((string) ($row['installation_id'] ?? ''));
        if ($installationId === '') $installationId = trim((string) ($local['installation_id'] ?? ''));
        if ($installationId === '') {
            return ['ok' => false, 'error' => 'installation_id_missing', 'message' => 'Installation ID kosong. Muat ulang halaman lalu coba lagi.'];
        }
        if ($domain === '') {
            return ['ok' => false, 'error' => 'domain_missing', 'message' => 'Domain instalasi kosong. Isi domain di Konfigurasi Koneksi Superadmin.'];
        }

        // Payload sesuai spec Superadmin (activation_token) + kompatibilitas field lama.
        $previousInstallationId = (string) ($row['installation_id'] ?? '');
        $previousDomain = (string) ($row['domain'] ?? '');
        $previousLocal = $local;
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
            // Jangan biarkan percobaan aktivasi gagal menimpa penanda host asal.
            if ($previousLocal !== $local) {
                simad_license_local_write($previousLocal);
            }
            try {
                $pdo->prepare("UPDATE tb_app_license SET installation_id = ?, domain = ?, updated_at = NOW() WHERE id = 1")
                    ->execute([$previousInstallationId, $previousDomain]);
            } catch (Throwable $e) {
            }
            $msg = $res['message'] ?: 'Aktivasi gagal.';
            simad_license_audit($pdo, 'activation_failed', 'failed', $msg, $actor);
            $pdo->prepare("UPDATE tb_app_license SET last_error = ?, last_validation_at = NOW(), last_validation_status = 'failed', updated_at = NOW() WHERE id = 1")
                ->execute([mb_substr($msg, 0, 500)]);
            return ['ok' => false, 'error' => $res['error'] ?? 'activation_failed', 'message' => $msg];
        }

        // Aktivasi berhasil: simpan override Installation ID/domain yang dipakai.
        $local['installation_id'] = $installationId;
        $local['domain'] = $domain;
        $local['bound_host'] = simad_license_current_host() ?: (string) ($local['bound_host'] ?? '');
        simad_license_local_write($local);
        try {
            $pdo->prepare("UPDATE tb_app_license SET installation_id = ?, domain = ?, updated_at = NOW() WHERE id = 1")
                ->execute([$installationId, $domain]);
        } catch (Throwable $e) {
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

if (!function_exists('simad_license_set_monitoring_consent')) {
    function simad_license_set_monitoring_consent(PDO $pdo, bool $enabled): bool
    {
        simad_license_ensure_installation($pdo);
        try {
            $stmt = $pdo->prepare('UPDATE tb_app_license SET monitoring_consent = ?, updated_at = NOW() WHERE id = 1');
            return $stmt->execute([$enabled ? 1 : 0]);
        } catch (Throwable $e) {
            error_log('License monitoring consent save failed: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('simad_license_update_status')) {
    /**
     * Status update terakhir yang benar-benar dibaca dari Superadmin.
     * Jangan pernah melaporkan "idle" bila Update Center menemukan rilis.
     */
    function simad_license_update_status(): string
    {
        $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'updates' . DIRECTORY_SEPARATOR . 'last-check.json';
        if (!is_file($file)) {
            return 'idle';
        }
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return 'idle';
        }
        if (isset($data['ok']) && !$data['ok']) {
            return 'failed';
        }
        $release = $data['release'] ?? null;
        if (is_array($release) && !empty($release['version'])) {
            return 'available';
        }
        $reason = $data['policy']['reason'] ?? null;
        $known = ['approval_required', 'update_not_entitled', 'license_inactive', 'license_not_found', 'no_compatible_release', 'min_version_not_met', 'php_version_not_supported', 'signature_missing', 'package_not_supported', 'pinned_version_missing', 'pinned_release_not_found', 'pinned_version_mismatch'];
        if (is_string($reason) && in_array($reason, $known, true)) {
            return $reason;
        }
        return 'idle';
    }
}

if (!function_exists('simad_license_heartbeat')) {
    /**
     * Kirim heartbeat metadata operasional ke Superadmin.
     * Tidak mengirim konten madrasah; riwayat hanya disimpan bila consent aktif.
     *
     * @return array{ok:bool,message:string,consent?:bool,recorded?:bool,error?:string}
     */
    function simad_license_heartbeat(PDO $pdo, bool $manual = false): array
    {
        $row = simad_license_ensure_installation($pdo);
        if (!simad_feature_credentials_configured()) {
            return ['ok' => false, 'error' => 'credentials_missing', 'message' => 'Instalasi belum teraktivasi / kredensial belum tersedia.'];
        }

        // Backup database lokal berkala (default 24 jam) — tidak dikirim ke Superadmin.
        try {
            if (function_exists('simad_db_backup_auto_run')) {
                simad_db_backup_auto_run($pdo);
            }
        } catch (Throwable $e) {
            error_log('Database backup auto-run failed: ' . $e->getMessage());
        }
        $backupPayload = function_exists('simad_db_backup_heartbeat_payload')
            ? simad_db_backup_heartbeat_payload()
            : ['status' => 'unknown', 'last_at' => null, 'last_size_mb' => null, 'count' => 0, 'auto_enabled' => false];

        $local = simad_license_local_read();
        $domain = trim((string) ($local['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($row['domain'] ?? ''));
        if ($domain === '') $domain = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));

        $consent = (int) ($row['monitoring_consent'] ?? 0) === 1;

        $storageUsed = null;
        try {
            $used = $pdo->query('SELECT SUM(data_length + index_length) FROM information_schema.TABLES WHERE table_schema = DATABASE()')->fetchColumn();
            if ($used !== false && $used !== null) $storageUsed = round(((float) $used) / 1048576, 2);
        } catch (Throwable $e) {
            $storageUsed = null;
        }
        $storageLimit = null;
        try {
            $total = @disk_total_space(dirname(__DIR__));
            if ($total !== false) $storageLimit = round(((float) $total) / 1048576, 2);
        } catch (Throwable $e) {
            $storageLimit = null;
        }

        $profile = [];
        try {
            $stmt = $pdo->query('SELECT * FROM tb_profil_madrasah LIMIT 1');
            $profile = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            $profile = [];
        }

        // Status masa aktif lisensi: dilaporkan agar Superadmin tahu pelanggan
        // yang sudah melewati tanggal perpanjangan, termasuk saat masa tenggang.
        $licenseSnapshot = function_exists('simad_feature_license_snapshot')
            ? simad_feature_license_snapshot()
            : [];
        $readOnlyActive = function_exists('simad_feature_is_read_only') ? simad_feature_is_read_only() : false;
        $lockdownActive = function_exists('simad_feature_license_lockdown') ? simad_feature_license_lockdown() : false;
        $profileValue = static function (array $row, array $keys): string {
            $normalized = [];
            foreach ($row as $key => $value) $normalized[strtolower((string) $key)] = $value;
            foreach ($keys as $key) {
                $value = trim((string) ($normalized[strtolower($key)] ?? ''));
                if ($value !== '') return $value;
            }
            return '';
        };
        $payload = [
            'domain' => $domain,
            'institution_profile' => [
                'name' => $profileValue($profile, ['nama_madrasah', 'nama_sekolah']),
                'npsn' => $profileValue($profile, ['npsn', 'npsn_madrasah', 'nomor_npsn']),
                'nsm' => $profileValue($profile, ['nsm', 'nsm_madrasah', 'nomor_nsm']),
                'level' => $profileValue($profile, ['jenjang', 'level', 'tingkat']),
                'head_name' => $profileValue($profile, ['kepala_madrasah']),
                'email' => $profileValue($profile, ['email_madrasah']),
                'address' => $profileValue($profile, ['alamat']),
            ],
            'app_version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: '1.0.0',
            'php_version' => PHP_VERSION,
            'storage_used_mb' => $storageUsed,
            'storage_limit_mb' => $storageLimit,
            'backup_status' => (string) ($backupPayload['status'] ?? 'unknown'),
            'backup_last_at' => $backupPayload['last_at'] ?? null,
            'backup_last_size_mb' => $backupPayload['last_size_mb'] ?? null,
            'backup_count' => (int) ($backupPayload['count'] ?? 0),
            'backup_auto_enabled' => !empty($backupPayload['auto_enabled']) ? 1 : 0,
            'update_status' => simad_license_update_status(),
            'monitoring_consent' => $consent ? 1 : 0,
            'manual' => $manual,
            'license_status' => (string) ($licenseSnapshot['status'] ?? ($row['status'] ?? '')),
            'license_type' => (string) ($licenseSnapshot['type'] ?? ($row['license_type'] ?? '')),
            'license_ends_at' => !empty($licenseSnapshot['ends_at']) ? date('c', (int) $licenseSnapshot['ends_at']) : null,
            'license_expired' => !empty($licenseSnapshot['expired']) ? 1 : 0,
            'license_days_overdue' => (int) ($licenseSnapshot['days_overdue'] ?? 0),
            'license_grace_days' => (int) ($licenseSnapshot['grace_days'] ?? 0),
            'license_lock_at' => !empty($licenseSnapshot['lock_at']) ? date('c', (int) $licenseSnapshot['lock_at']) : null,
            'license_locked' => !empty($licenseSnapshot['locked']) ? 1 : 0,
            'read_only' => $readOnlyActive ? 1 : 0,
            'lockdown' => $lockdownActive ? 1 : 0,
        ];

        $res = simad_license_http_post($pdo, '/api/v1/installation/heartbeat', $payload, false);
        if (empty($res['ok'])) {
            return [
                'ok' => false,
                'error' => (string) ($res['error'] ?? 'heartbeat_failed'),
                'message' => (string) ($res['message'] ?? 'Heartbeat gagal dikirim.'),
                'consent' => $consent,
            ];
        }

        try {
            $pdo->prepare('UPDATE tb_app_license SET last_heartbeat_at = NOW(), updated_at = NOW() WHERE id = 1')->execute();
        } catch (Throwable $e) {
            // non-fatal
        }

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];

        // Heartbeat kini membawa status lisensi terbaru dari Superadmin.
        // Terapkan bila ada agar klien mengikuti sumber kebenaran server.
        if (!empty($data['license']) && is_array($data['license'])) {
            try {
                simad_license_apply_remote_data($pdo, [
                    'license' => $data['license'],
                    'offline_grace_days' => $data['offline_grace_days'] ?? ($data['license']['grace_days'] ?? null),
                ], '');
            } catch (Throwable $e) {
                error_log('Heartbeat license apply failed: ' . $e->getMessage());
            }
        }

        try {
            if (function_exists('simad_security_diagnostics_auto_run')) {
                simad_security_diagnostics_auto_run($pdo);
            }
        } catch (Throwable $e) {
            error_log('Security diagnostics auto-run failed: ' . $e->getMessage());
        }
        return [
            'ok' => true,
            'message' => (string) ($res['message'] ?? 'Heartbeat terkirim.'),
            'consent' => !empty($data['monitoring_consent']),
            'recorded' => !empty($data['recorded']),
        ];
    }
}

if (!function_exists('simad_license_heartbeat_after')) {
    /**
     * Kirim heartbeat otomatis setelah event penting (aktivasi, update,
     * diagnosa, backup) agar Superadmin menerima metadata tanpa menunggu
     * heartbeat manual/cron. Best-effort: tidak boleh menggagalkan aksi utama.
     *
     * Catatan: JANGAN dipanggil dari dalam simad_db_backup_run() atau
     * simad_security_diagnostics_run() karena keduanya sudah dipicu oleh
     * heartbeat -> akan terjadi rekursi.
     */
    function simad_license_heartbeat_after(PDO $pdo, string $reason = 'event'): ?array
    {
        try {
            if (!function_exists('simad_license_heartbeat')) {
                return null;
            }
            $res = simad_license_heartbeat($pdo, false);
            if (is_array($res) && empty($res['ok'])) {
                error_log('Auto heartbeat setelah ' . $reason . ' gagal: ' . (string) ($res['message'] ?? $res['error'] ?? 'unknown'));
            }
            return $res;
        } catch (Throwable $e) {
            error_log('Auto heartbeat setelah ' . $reason . ' error: ' . $e->getMessage());
            return null;
        }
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
        $syncSnapshot = function_exists('simad_feature_license_snapshot') ? simad_feature_license_snapshot() : [];
        $payload = [
            'installation_id' => (string) ($row['installation_id'] ?? ''),
            'domain' => $domain,
            'manual' => $manual,
            'license_number' => (string) ($row['license_number'] ?? ($local['license_number'] ?? '')),
            'current_status' => (string) ($row['status'] ?? ''),
            'version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: '1.0.0',
            'license_ends_at' => !empty($syncSnapshot['ends_at']) ? date('c', (int) $syncSnapshot['ends_at']) : null,
            'license_grace_days' => (int) ($syncSnapshot['grace_days'] ?? 0),
            'license_expired' => !empty($syncSnapshot['expired']) ? 1 : 0,
            'license_days_overdue' => (int) ($syncSnapshot['days_overdue'] ?? 0),
            'read_only' => (function_exists('simad_feature_is_read_only') && simad_feature_is_read_only()) ? 1 : 0,
            'lockdown' => (function_exists('simad_feature_license_lockdown') && simad_feature_license_lockdown()) ? 1 : 0,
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

        // Heartbeat metadata operasional (path & payload mengikuti spec Superadmin).
        try {
            simad_license_heartbeat($pdo, $manual);
        } catch (Throwable $e) {
            // non-fatal
        }

        $featureSync = null;
        try { $featureSync = simad_feature_sync($pdo); } catch (Throwable $e) { $featureSync = ['ok' => false, 'error' => $e->getMessage()]; }

        // Diagnosa keamanan berkala (dibatasi interval, hanya bila consent aktif).
        try {
            if (function_exists('simad_security_diagnostics_auto_run')) {
                simad_security_diagnostics_auto_run($pdo);
            }
        } catch (Throwable $e) {
            error_log('Security diagnostics auto-run failed: ' . $e->getMessage());
        }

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

        // Coba heartbeat bertanda tangan, lalu fallback ke validate/package config.
        $hb = simad_license_heartbeat($pdo);
        $res = [
            'ok' => !empty($hb['ok']),
            'message' => (string) ($hb['message'] ?? ''),
        ];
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
                $hint = trim((string) ($res['message'] ?? ''));
                return [
                    'ok' => false,
                    'error' => (string) ($pull['error'] ?? 'connection_failed'),
                    'message' => 'Superadmin tidak dapat dihubungi (' . $base . '). '
                        . ($hint !== '' ? $hint : 'Periksa URL/kredensial/domain/Installation ID.'),
                ];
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
        simad_license_prune_audit_log($pdo, 24);
        $limit = max(1, min(100, $limit));
        $stmt = $pdo->query("SELECT event_time, action, status, actor_type, actor_name, note FROM tb_license_audit_log WHERE event_time >= DATE_SUB(NOW(), INTERVAL 24 HOUR) ORDER BY id DESC LIMIT " . (int) $limit);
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
                'trial_started_at' => $row['trial_started_at'] ?? null,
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
                'update_entitled' => $row['update_entitled'] ?? null,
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
