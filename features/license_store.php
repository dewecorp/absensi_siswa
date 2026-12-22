<?php
/**
 * Penyimpanan kredensial/identitas lisensi lokal (server-side only).
 *
 * File ini sengaja dipisah agar bisa dibaca oleh config/feature_client.php
 * tanpa bergantung pada bootstrap database. Kredensial TIDAK boleh dikirim
 * ke browser / JS / log.
 */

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
        return [
            'superadmin_base' => rtrim(trim((string) ($d['superadmin_base'] ?? '')), '/'),
            'installation_id' => trim((string) ($d['installation_id'] ?? '')),
            'api_secret' => trim((string) ($d['api_secret'] ?? '')),
            'client_id' => trim((string) ($d['client_id'] ?? '')),
            'domain' => trim((string) ($d['domain'] ?? '')),
            'license_number' => trim((string) ($d['license_number'] ?? '')),
        ];
    }
}
