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

// Fallback host helpers: file store versi lama di hosting bisa belum memiliki
// helper ini. Definisi guarded mencegah fatal error saat update parsial.
if (!function_exists('simad_license_domain_host')) {
    function simad_license_domain_host(string $domain): string
    {
        $domain = trim($domain);
        if ($domain === '') return '';
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $domain)) $domain = 'https://' . $domain;
        $host = parse_url($domain, PHP_URL_HOST);
        if (!is_string($host)) return '';
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        return rtrim($host, '.');
    }
}

if (!function_exists('simad_license_host_is_local')) {
    function simad_license_host_is_local(string $host): bool
    {
        $host = simad_license_domain_host($host);
        if ($host === '') return false;
        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
    }
}

if (!function_exists('simad_license_current_host')) {
    function simad_license_current_host(): string
    {
        return simad_license_domain_host((string) ($_SERVER['HTTP_HOST'] ?? ''));
    }
}

if (!function_exists('simad_license_hosts_match')) {
    function simad_license_hosts_match(string $a, string $b): bool
    {
        $normalize = static function (string $host): string {
            $host = simad_license_domain_host($host);
            return preg_replace('/^www\./', '', $host) ?? $host;
        };
        $a = $normalize($a);
        $b = $normalize($b);
        return $a !== '' && $b !== '' && $a === $b;
    }
}

if (!function_exists('simad_license_reset_domain_host')) {
    function simad_license_reset_domain_host(string $domain): string
    {
        return simad_license_domain_host($domain);
    }
}

if (!function_exists('simad_license_reset_host_is_local')) {
    function simad_license_reset_host_is_local(string $host): bool
    {
        return simad_license_host_is_local($host);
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

if (!function_exists('simad_license_initialize_hosting_data')) {
    /**
     * Kosongkan data proyek sekali saat salinan pertama kali live di hosting.
     * Akun tb_pengguna dan tabel sistem lisensi tetap dipertahankan.
     */
    function simad_license_initialize_hosting_data(PDO $pdo): bool
    {
        if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_HOST'])) {
            return false;
        }
        $host = simad_license_current_host();
        if ($host === '' || simad_license_host_is_local($host)) {
            return false;
        }

        $cacheDir = dirname(simad_license_local_file());
        $sentinel = $cacheDir . DIRECTORY_SEPARATOR . 'hosting_data_initialized';
        if (is_file($sentinel)) {
            return false;
        }

        try {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            if (!in_array('tb_pengguna', $tables, true)) {
                return false;
            }
            $preserve = [
                'tb_pengguna', 'tb_app_license', 'tb_license_audit_log',
                'tb_fitur', 'tb_feature_registry',
            ];
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($tables as $table) {
                $table = (string) $table;
                if ($table === '' || in_array($table, $preserve, true) || !preg_match('/^[A-Za-z0-9_]+$/', $table)) {
                    continue;
                }
                $pdo->exec('TRUNCATE TABLE `' . $table . '`');
            }
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            file_put_contents($sentinel, gmdate('c'), LOCK_EX);
            error_log('[SIMAD HOSTING INIT] Data proyek dikosongkan; tb_pengguna dipertahankan.');
            return true;
        } catch (Throwable $e) {
            try { $pdo->exec('SET FOREIGN_KEY_CHECKS = 1'); } catch (Throwable $ignored) {}
            error_log('[SIMAD HOSTING INIT] Gagal mengosongkan data: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('simad_license_clear_hosting_alumni')) {
    /** Hapus data alumni tersisa dari salinan madrasah lama di hosting baru. */
    function simad_license_clear_hosting_alumni(PDO $pdo): bool
    {
        if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_HOST'])) {
            return false;
        }
        $host = simad_license_current_host();
        if ($host === '' || simad_license_host_is_local($host)) {
            return false;
        }
        $sentinel = dirname(simad_license_local_file()) . DIRECTORY_SEPARATOR . 'hosting_alumni_cleared_v1';
        if (is_file($sentinel)) {
            return false;
        }
        try {
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            if (in_array('tb_alumni', $tables, true)) {
                $pdo->exec('TRUNCATE TABLE `tb_alumni`');
            }
            $dir = dirname($sentinel);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            file_put_contents($sentinel, gmdate('c'), LOCK_EX);
            error_log('[SIMAD HOSTING INIT] Data alumni dikosongkan.');
            return true;
        } catch (Throwable $e) {
            error_log('[SIMAD HOSTING INIT] Gagal mengosongkan data alumni: ' . $e->getMessage());
            return false;
        }
    }
}

if (!function_exists('simad_license_reset_stale_copy_on_hosting')) {
    /**
     * Kosongkan lisensi salinan proyek lokal/localhost saat berjalan di hosting.
     *
     * Deteksi sengaja konservatif agar tidak pernah menghapus lisensi sah pada
     * instalasi hosting lain:
     * - domain lisensi berasal dari localhost/.test/.local, atau
     * - penanda bound_host di store lokal jelas berasal dari host lain.
     * Instalasi lama tanpa penanda host TIDAK pernah di-reset otomatis.
     */
    function simad_license_reset_stale_copy_on_hosting(PDO $pdo): bool
    {
        if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_HOST'])) {
            return false;
        }
        if (function_exists('simad_feature_is_local_environment') && simad_feature_is_local_environment()) {
            // Tandai kepemilikan host lokal hanya di store lokal agar salinan
            // yang diunggah ke hosting selalu dikenali.
            $currentHost = simad_license_current_host();
            if ($currentHost !== '') {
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
        $rowDomain = is_array($row) ? trim((string) ($row['domain'] ?? '')) : '';

        $localOrigin = simad_license_reset_has_local_origin([$localDomain, $rowDomain])
            || ($localBound !== '' && simad_license_reset_host_is_local($localBound));
        $boundMismatch = $localBound !== '' && !simad_license_hosts_match($localBound, $currentHost);

        if (!$localOrigin && !$boundMismatch) {
            return false;
        }

        simad_license_clear_local_state($pdo);
        // Identitas madrasah hanya dibersihkan untuk salinan proyek lokal.
        // Salinan antar-host hosting cukup direset lisensinya saja.
        if ($localOrigin) {
            simad_license_clear_profile_identity($pdo);
        }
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
