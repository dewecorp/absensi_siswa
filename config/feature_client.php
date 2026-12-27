<?php
/**
 * SIMAD feature/lisensi client configuration.
 *
 * Isi melalui environment variable di server (disarankan) atau langsung
 * pada array di bawah untuk instalasi lokal. Secret TIDAK pernah dikirim
 * ke browser; hanya dipakai untuk menandatangani request ke Superadmin.
 *
 *   SIMAD_FEATURE_SUPERADMIN   contoh: https://superadmin.example.com
 *   SIMAD_FEATURE_INSTALLATION_ID
 *   SIMAD_FEATURE_API_SECRET
 *   SIMAD_FEATURE_ENFORCE      1 (default) | 0
 *   SIMAD_FEATURE_TRIAL_DAYS   30 (default) masa uji penuh sebelum aktivasi
 *   SIMAD_FEATURE_RENEWAL_GRACE_DAYS 30 (default) masa tenggang setelah lisensi berakhir
 *   SIMAD_FEATURE_EXPIRED_MODE read_only (default) | locked
 *   SIMAD_FEATURE_LEGACY_ALLOW 0 (default) | 1 (izinkan tanpa batas, perilaku lama)
 *   SIMAD_FEATURE_CACHE_FILE   path cache konfigurasi
 */

if (!function_exists('simad_feature_client_config')) {
    function simad_feature_client_config(bool $refresh = false): array
    {
        static $config = null;
        if ($refresh) {
            $config = null;
        }
        if (is_array($config)) {
            return $config;
        }

        $env = static function (string $key, string $fallback = ''): string {
            $value = getenv($key);
            return ($value !== false && trim($value) !== '') ? trim($value) : $fallback;
        };

        $cacheFile = $env('SIMAD_FEATURE_CACHE_FILE', dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'feature_config.json');

        // Kredensial lokal (hasil aktivasi lisensi) dipakai sebagai fallback
        // bila environment variable belum diisi. Env tetap prioritas tertinggi.
        $local = [];
        $localStore = dirname(__DIR__) . '/features/license_store.php';
        if (is_file($localStore)) {
            require_once $localStore;
            if (function_exists('simad_license_local_credentials')) {
                try {
                    $local = simad_license_local_credentials();
                } catch (Throwable $e) {
                    $local = [];
                }
            }
        }

        $config = [
            'superadmin_base' => rtrim($env('SIMAD_FEATURE_SUPERADMIN', (string) ($local['superadmin_base'] ?? '')), '/'),
            'installation_id' => $env('SIMAD_FEATURE_INSTALLATION_ID', (string) ($local['installation_id'] ?? '')),
            'api_secret' => $env('SIMAD_FEATURE_API_SECRET', (string) ($local['api_secret'] ?? '')),
            'timeout' => max(3, (int) $env('SIMAD_FEATURE_TIMEOUT', '15')),
            'verify_ssl' => $env('SIMAD_FEATURE_VERIFY_SSL', '1') === '1',
            'enforce' => $env('SIMAD_FEATURE_ENFORCE', '1') === '1',
            'legacy_allow_without_credentials' => $env('SIMAD_FEATURE_LEGACY_ALLOW', '0') === '1',
            'cache_file' => $cacheFile,
            'user_agent' => 'SIMAD-Feature-Client/1.0',
        ];

        return $config;
    }
}

if (!function_exists('simad_feature_credentials_configured')) {
    function simad_feature_credentials_configured(bool $refresh = false): bool
    {
        $config = simad_feature_client_config($refresh);
        return $config['superadmin_base'] !== ''
            && $config['installation_id'] !== ''
            && $config['api_secret'] !== '';
    }
}
