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
        $domain = trim($domain);
        if ($domain === '') {
            return '';
        }
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $domain)) {
            $domain = 'https://' . $domain;
        }
        $host = parse_url($domain, PHP_URL_HOST);
        if (!is_string($host)) {
            return '';
        }
        $host = strtolower(trim($host, " \t\n\r\0\x0B[]"));
        $host = (string) preg_replace('/:\d+$/', '', $host);
        return rtrim($host, '.');
    }
}

if (!function_exists('simad_license_reset_host_is_local')) {
    function simad_license_reset_host_is_local(string $host): bool
    {
        $host = simad_license_reset_domain_host($host);
        if ($host === '') {
            return false;
        }
        return $host === 'localhost'
            || $host === '127.0.0.1'
            || $host === '::1'
            || str_ends_with($host, '.localhost')
            || str_ends_with($host, '.test')
            || str_ends_with($host, '.local');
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

if (!function_exists('simad_license_reset_stale_copy_on_hosting')) {
    /**
     * Kosongkan lisensi yang berasal dari localhost/.test bila aplikasi berjalan
     * di hosting. Kembalikan true bila pembersihan dilakukan.
     */
    function simad_license_reset_stale_copy_on_hosting(PDO $pdo): bool
    {
        if (PHP_SAPI === 'cli' && empty($_SERVER['HTTP_HOST'])) {
            return false;
        }
        if (function_exists('simad_feature_is_local_environment') && simad_feature_is_local_environment()) {
            return false;
        }

        $local = simad_license_local_read();
        $row = null;
        $tableExists = true;
        try {
            $stmt = $pdo->query('SELECT * FROM tb_app_license WHERE id = 1 LIMIT 1');
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
        } catch (Throwable $e) {
            $tableExists = false;
        }

        $domains = [
            trim((string) ($local['domain'] ?? '')),
            is_array($row) ? trim((string) ($row['domain'] ?? '')) : '',
        ];
        if (!simad_license_reset_has_local_origin($domains)) {
            return false;
        }

        $superadmin = rtrim(trim((string) ($local['superadmin_base'] ?? '')), '/');
        if ($superadmin === '' && is_array($row)) {
            $superadmin = rtrim(trim((string) ($row['superadmin_base'] ?? '')), '/');
        }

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

        if ($tableExists) {
            try {
                $pdo->exec('DELETE FROM tb_app_license WHERE id = 1');
            } catch (Throwable $e) {
            }
            try {
                $pdo->exec('DELETE FROM tb_license_audit_log');
            } catch (Throwable $e) {
            }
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
        return true;
    }
}
