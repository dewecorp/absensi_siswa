<?php
/**
 * Pembersihan otomatis salinan lisensi lokal saat proyek diunggah ke hosting.
 *
 * Proyek yang dikembangkan di localhost/.test (mis. simad.test) dapat membawa
 * baris tb_app_license atau cache/license_local.json milik proyek utama.
 * Bila salinan itu berjalan di domain hosting, kredensial/installation_id lama
 * membuat aktivasi baru ditolak Superadmin. Deteksi hanya berlaku untuk domain
 * asal lokal pengembangan, sehingga instalasi hosting yang sah tidak terhapus.
 */

require_once __DIR__ . '/license_store.php';

if (!function_exists('simad_license_reset_domain_host')) {
    function simad_license_reset_domain_host(string $domain): string
    {
        return function_exists('simad_license_domain_host')
            ? simad_license_domain_host($domain)
            : '';
    }
}

if (!function_exists('simad_license_reset_host_is_local')) {
    function simad_license_reset_host_is_local(string $host): bool
    {
        return function_exists('simad_license_host_is_local')
            ? simad_license_host_is_local($host)
            : false;
    }
}

if (!function_exists('simad_license_reset_has_local_origin')) {
    /**
     * @param array<int,string> $domains
     */
    function simad_license_reset_has_local_origin(array $domains): bool
    {
        foreach ($domains as $domain) {
            $host = simad_license_reset_domain_host((string) $domain);
            if ($host !== '' && simad_license_reset_host_is_local($host)) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('simad_license_clear_profile_identity')) {
    /**
     * Identitas madrasah pada salinan proyek utama tidak boleh terbawa ke
     * instalasi hosting baru. Kosongkan identitas profil saja, bukan data
     * operasional (siswa, guru, jadwal, presensi).
     */
    function simad_license_clear_profile_identity(PDO $pdo): void
    {
        $columns = [];
        try {
            $stmt = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah');
            while ($col = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $name = (string) ($col['Field'] ?? '');
                if ($name !== '') {
                    $columns[$name] = true;
                }
            }
        } catch (Throwable $e) {
            try {
                $stmt = $pdo->query('PRAGMA table_info(tb_profil_madrasah)');
                while ($col = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $name = (string) ($col['name'] ?? '');
                    if ($name !== '') {
                        $columns[$name] = true;
                    }
                }
            } catch (Throwable $e) {
            }
        }
        $clearFields = [
            'nama_yayasan', 'nama_madrasah', 'nsm', 'npsn', 'alamat',
            'email_madrasah', 'website_madrasah', 'kepala_madrasah',
            'nip_kepala', 'ttd_kepala', 'logo', 'dashboard_hero_image',
        ];
        $set = [];
        foreach ($clearFields as $field) {
            if (isset($columns[$field])) {
                $set[] = $field . " = ''";
            }
        }
        if ($set) {
            try {
                $pdo->exec('UPDATE tb_profil_madrasah SET ' . implode(', ', $set));
            } catch (Throwable $e) {
            }
        }
    }
}

if (!function_exists('simad_license_clear_local_state')) {
    /**
     * Kosongkan seluruh data lisensi lokal server-side dan cache fitur/token.
     * URL Superadmin dipertahankan agar aktivasi ulang bisa langsung dilakukan.
     */
    function simad_license_clear_local_state(PDO $pdo): void
    {
        $local = simad_license_local_read();
        $superadmin = rtrim(trim((string) ($local['superadmin_base'] ?? '')), '/');

        $cacheFile = '';
        if (function_exists('simad_feature_client_config')) {
            try {
                $cacheFile = (string) (simad_feature_client_config()['cache_file'] ?? '');
            } catch (Throwable $e) {
                $cacheFile = '';
            }
        }
        if ($cacheFile === '') {
            $cacheFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'feature_config.json';
        }

        try {
            $stmt = $pdo->query('SELECT superadmin_base FROM tb_app_license WHERE id = 1 LIMIT 1');
            $rowSuper = $stmt ? $stmt->fetchColumn() : false;
            if ($superadmin === '' && is_string($rowSuper)) {
                $superadmin = rtrim(trim($rowSuper), '/');
            }
        } catch (Throwable $e) {
        }

        try {
            $pdo->exec('DELETE FROM tb_app_license WHERE id = 1');
        } catch (Throwable $e) {
        }
        try {
            $pdo->exec('DELETE FROM tb_license_audit_log');
        } catch (Throwable $e) {
        }

        // Kosongkan lisensi lokal; hanya URL Superadmin yang dipertahankan.
        simad_license_local_write(['superadmin_base' => $superadmin]);

        $cacheDir = dirname($cacheFile);
        $files = [
            $cacheFile,
            $cacheFile . '.informational.json',
            $cacheDir . DIRECTORY_SEPARATOR . 'feature_config_check',
            $cacheDir . DIRECTORY_SEPARATOR . 'license_token.json',
            $cacheDir . DIRECTORY_SEPARATOR . 'hosting_trial_started_at',
            $cacheDir . DIRECTORY_SEPARATOR . 'feature_trial_started_at',
        ];
        foreach (glob($cacheFile . '.tmp-*') ?: [] as $tmp) {
            $files[] = $tmp;
        }
        $localDir = dirname(simad_license_local_file());
        if ($localDir !== $cacheDir) {
            foreach (['license_token.json', 'feature_config.json', 'feature_config.json.informational.json', 'feature_config_check', 'hosting_trial_started_at', 'feature_trial_started_at'] as $name) {
                $files[] = $localDir . DIRECTORY_SEPARATOR . $name;
            }
        }
        foreach (array_unique($files) as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }

        if (function_exists('simad_feature_client_config')) {
            simad_feature_client_config(true);
        }
        if (function_exists('simad_feature_cache_state')) {
            simad_feature_cache_state(true);
        }
    }
}

if (!function_exists('simad_license_reset_stale_copy_on_hosting')) {
    /**
     * Kosongkan lisensi yang berasal dari localhost/.test atau salinan host
     * lain bila aplikasi berjalan di hosting. Kembalikan true bila dibersihkan.
     */
    function simad_license_reset_stale_copy_on_hosting(PDO $pdo): bool
    {
        if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_HOST'])) {
            return false;
        }
        if (function_exists('simad_feature_is_local_environment') && simad_feature_is_local_environment()) {
            // Tandai kepemilikan host lokal agar salinan yang diunggah ke
            // hosting selalu dikenali walau kolom domain sudah diubah.
            $currentHost = simad_license_current_host();
            if ($currentHost !== '') {
                try {
                    $stmt = $pdo->prepare("UPDATE tb_app_license SET bound_host = ? WHERE id = 1 AND (bound_host IS NULL OR bound_host = '')");
                    $stmt->execute([$currentHost]);
                } catch (Throwable $e) {
                }
                $local = simad_license_local_read();
                if (trim((string) ($local['installation_id'] ?? '')) !== '' && trim((string) ($local['bound_host'] ?? '')) === '') {
                    $local['bound_host'] = $currentHost;
                    simad_license_local_write($local);
                }
            }
            return false;
        }

        $currentHost = simad_license_current_host();
        if ($currentHost === '') {
            return false;
        }
        $local = simad_license_local_read();
        $row = null;
        try {
            $stmt = $pdo->query('SELECT * FROM tb_app_license WHERE id = 1 LIMIT 1');
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
        } catch (Throwable $e) {
            $row = null;
        }

        $localDomain = trim((string) ($local['domain'] ?? ''));
        $localBound = trim((string) ($local['bound_host'] ?? ''));
        $localHasCred = trim((string) ($local['installation_id'] ?? '')) !== ''
            || trim((string) ($local['api_secret'] ?? '')) !== '';
        $rowDomain = is_array($row) ? trim((string) ($row['domain'] ?? '')) : '';
        $rowBound = is_array($row) ? trim((string) ($row['bound_host'] ?? '')) : '';
        $rowLicenseType = is_array($row) ? strtolower(trim((string) ($row['license_type'] ?? ''))) : '';
        $rowStatus = is_array($row) ? strtolower(trim((string) ($row['status'] ?? ''))) : '';
        $rowHasLicense = is_array($row) && (
            trim((string) ($row['license_key_hash'] ?? '')) !== ''
            || trim((string) ($row['license_key_masked'] ?? '')) !== ''
            || trim((string) ($row['license_number'] ?? '')) !== ''
            || trim((string) ($row['activated_at'] ?? '')) !== ''
            || !empty($row['perpetual_token'])
            || in_array($rowStatus, ['active', 'trial', 'grace_period', 'expired', 'suspended', 'revoked', 'pending_payment'], true)
        );

        $stale = false;
        if (simad_license_reset_has_local_origin([$localDomain, $rowDomain])) {
            $stale = true;
        } elseif ($localBound !== '' && !simad_license_hosts_match($localBound, $currentHost)) {
            $stale = true;
        } elseif ($rowBound !== '' && !simad_license_hosts_match($rowBound, $currentHost)) {
            $stale = true;
        } elseif ($rowHasLicense && $rowBound === '' && $rowLicenseType === 'internal') {
            // Lisensi internal legacy tanpa penanda host di hosting adalah
            // salinan proyek utama; client baru harus aktivasi lisensi sendiri.
            $stale = true;
        } elseif ($rowHasLicense && $rowDomain === '' && $rowBound === '') {
            $stale = true;
        }

        if (!$stale) {
            return false;
        }

        simad_license_clear_local_state($pdo);
        simad_license_clear_profile_identity($pdo);
        error_log('[SIMAD LICENSE] Lisensi salinan host lokal/lain dikosongkan otomatis di hosting.');
        return true;
    }
}

if (!function_exists('simad_license_force_reset_hosting')) {
    /**
     * Reset manual dari halaman lisensi hosting (admin) saat data lama masih
     * terbawa tetapi penanda domain lokal sudah tidak tersedia.
     */
    function simad_license_force_reset_hosting(PDO $pdo): bool
    {
        if (simad_feature_is_local_environment()) {
            return false;
        }
        simad_license_clear_local_state($pdo);
        error_log('[SIMAD LICENSE] Lisensi lokal dikosongkan manual di hosting.');
        return true;
    }
}
