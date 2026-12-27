<?php
/**
 * Penyimpanan kredensial/identitas lisensi lokal (server-side only).
 *
 * File ini sengaja dipisah agar bisa dibaca oleh config/feature_client.php
 * tanpa bergantung pada bootstrap database. Kredensial TIDAK boleh dikirim
 * ke browser / JS / log.
 */

if (!function_exists('simad_license_domain_host')) {
    function simad_license_domain_host(string $domain): string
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

if (!function_exists('simad_license_host_is_local')) {
    function simad_license_host_is_local(string $host): bool
    {
        $host = simad_license_domain_host($host);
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

if (!function_exists('simad_license_local_file')) {
    function simad_license_local_file(): string
    {
        $override = getenv('SIMAD_LICENSE_LOCAL_FILE');
        if ($override !== false && trim($override) !== '') {
            return trim($override);
        }
        return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'license_local.json';
    }
}

if (!function_exists('simad_license_local_read')) {
    function simad_license_local_read(): array
    {
        $file = simad_license_local_file();
        if (!is_file($file) || !is_readable($file)) {
            return [];
        }
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : [];
    }
}

if (!function_exists('simad_license_local_write')) {
    function simad_license_local_write(array $data): bool
    {
        $file = simad_license_local_file();
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        // Pastikan cache tidak bisa diakses langsung via web.
        $ht = $dir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "Require all denied\nDeny from all\n", LOCK_EX);
        }

        $keep = [
            'installation_id' => trim((string) ($data['installation_id'] ?? '')),
            'client_id' => trim((string) ($data['client_id'] ?? '')),
            'api_secret' => trim((string) ($data['api_secret'] ?? '')),
            'superadmin_base' => rtrim(trim((string) ($data['superadmin_base'] ?? '')), '/'),
            'domain' => trim((string) ($data['domain'] ?? '')),
            'license_number' => trim((string) ($data['license_number'] ?? '')),
            'bound_host' => trim((string) ($data['bound_host'] ?? '')),
            'license_type' => strtolower(trim((string) ($data['license_type'] ?? ''))),
            'license_status' => strtolower(trim((string) ($data['license_status'] ?? ''))),
            'license_ends_at' => trim((string) ($data['license_ends_at'] ?? '')),
            'license_activated_at' => trim((string) ($data['license_activated_at'] ?? '')),
            'updated_at' => date('c'),
        ];
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        $ok = @file_put_contents($tmp, json_encode($keep, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX) !== false;
        if ($ok) {
            $ok = @rename($tmp, $file);
        }
        if (!$ok) {
            @unlink($tmp);
        }
        return $ok;
    }
}

if (!function_exists('simad_license_local_credentials')) {
    /**
     * Kredensial untuk feature client (fallback env var).
     * @return array{superadmin_base:string,installation_id:string,api_secret:string,client_id:string}
     */
    function simad_license_local_credentials(): array
    {
        $d = simad_license_local_read();
        $superadmin = rtrim(trim((string) ($d['superadmin_base'] ?? '')), '/');
        $installationId = trim((string) ($d['installation_id'] ?? ''));
        $apiSecret = trim((string) ($d['api_secret'] ?? ''));
        $clientId = trim((string) ($d['client_id'] ?? ''));
        $domain = trim((string) ($d['domain'] ?? ''));
        $licenseNumber = trim((string) ($d['license_number'] ?? ''));
        $boundHost = trim((string) ($d['bound_host'] ?? ''));

        // Jangan pernah memakai kredensial yang berasal dari localhost/.test
        // saat aplikasi berjalan di hosting (mis. file cache ikut terunggah).
        $currentHost = simad_license_current_host();
        if ($currentHost !== '' && !simad_license_host_is_local($currentHost) && simad_license_host_is_local($domain)) {
            $installationId = '';
            $apiSecret = '';
            $clientId = '';
            $domain = '';
            $licenseNumber = '';
        }

        return [
            'superadmin_base' => $superadmin,
            'installation_id' => $installationId,
            'api_secret' => $apiSecret,
            'client_id' => $clientId,
            'domain' => $domain,
            'license_number' => $licenseNumber,
            'bound_host' => $boundHost,
        ];
    }
}
