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
     * Jangan pernah menghapus identitas profil madrasah secara otomatis.
     * Reset lisensi hanya membersihkan data lisensi, bukan data madrasah.
     */
    function simad_license_clear_profile_identity(PDO $pdo): void
    {
        // Sengaja no-op demi keamanan data client.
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

if (!function_exists('simad_license_fresh_install_requested')) {
    /**
     * Deteksi instalasi baru OTOMATIS — tanpa perlu membuat file flag.
     *
     * Dianggap instalasi baru bila:
     * - tidak ada penanda init sebelumnya (tb_simad_hosting_init), DAN
     * - belum pernah ada aktivasi lisensi sama sekali (tb_app_license kosong), DAN
     * - berjalan di hosting (bukan localhost).
     *
     * Override manual tetap didukung lewat SIMAD_FRESH_INSTALL=1 atau
     * cache/fresh_install.flag, tapi TIDAK wajib.
     *
     * Instalasi yang sudah live (punya lisensi terdaftar) tidak akan pernah
     * dibersihkan, termasuk saat pindah domain.
     */
    function simad_license_fresh_install_requested(): bool
    {
        $env = getenv('SIMAD_FRESH_INSTALL');
        if ($env !== false && in_array(strtolower(trim((string) $env)), ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (defined('SIMAD_FRESH_INSTALL') && SIMAD_FRESH_INSTALL) {
            return true;
        }
        $flag = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'fresh_install.flag';
        return is_file($flag);
    }
}

if (!function_exists('simad_license_ever_activated')) {
    /** Apakah instalasi ini pernah punya baris lisensi (aktif maupun tidak). */
    function simad_license_ever_activated(PDO $pdo): bool
    {
        try {
            $stmt = $pdo->query('SELECT 1 FROM tb_app_license LIMIT 1');
            return (bool) ($stmt && $stmt->fetchColumn());
        } catch (Throwable $e) {
            // Tabel lisensi belum ada / tidak terbaca: anggap sudah pernah aktivasi
            // supaya data tidak pernah terhapus karena error baca.
            return true;
        }
    }
}

if (!function_exists('simad_license_clear_main_project_data_on_first_hosting')) {
    /**
     * Hapus data contoh (guru, siswa, alumni) dan identitas profil madrasah
     * agar klien baru mendapat SIMAD yang fresh tanpa jejak data lama.
     *
     * Hanya jalan bila:
     * - penanda instalasi baru aktif (otomatis untuk lisensi kosong, atau
     *   SIMAD_FRESH_INSTALL=1 / cache/fresh_install.flag),
     * - berjalan di hosting (bukan localhost),
     * - belum pernah dijalankan sebelumnya (tb_simad_hosting_init),
     * - belum pernah ada lisensi terdaftar (tb_app_license kosong).
     *
     * Tabel lain (lisensi, program kerja, template, pengaturan, dll.)
     * TIDAK boleh disentuh.
     */
    function simad_license_clear_main_project_data_on_first_hosting(PDO $pdo): bool
    {
        // Lisensi sudah terdaftar = instalasi live. Jangan sentuh data.
        if (simad_license_ever_activated($pdo)) {
            return false;
        }
        // Lisensi kosong = instalasi baru. Flag hanya diperlukan untuk memaksa
        // ulang pada instalasi lama; pada instalasi baru tidak wajib.
        if (simad_license_host_is_local(simad_license_current_host())) {
            return false;
        }
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS tb_simad_hosting_init (id TINYINT PRIMARY KEY, initialized_at DATETIME NOT NULL)");
            $exists = (bool) $pdo->query('SELECT 1 FROM tb_simad_hosting_init WHERE id = 1 LIMIT 1')->fetchColumn();
            if ($exists) {
                return false;
            }
            $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
            $clear = ['tb_guru', 'tb_siswa', 'tb_alumni'];
            $cleared = [];
            foreach ($clear as $table) {
                if (!in_array($table, $tables, true)) {
                    continue;
                }
                $pdo->exec('DELETE FROM `' . $table . '`');
                $cleared[] = $table;
            }
            // Profil madrasah: kosongkan identitas lama tapi pertahankan satu baris
            // (id = 1) agar aplikasi tetap jalan dan klien mengisi ulang via Pengaturan.
            if (in_array('tb_profil_madrasah', $tables, true)) {
                $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
                $rowCount = (int) $pdo->query('SELECT COUNT(*) FROM tb_profil_madrasah')->fetchColumn();
                if ($rowCount > 1) {
                    $pdo->exec('DELETE FROM tb_profil_madrasah WHERE id > 1');
                }
                if ($rowCount === 0) {
                    $pdo->exec('INSERT INTO tb_profil_madrasah (id) VALUES (1)');
                }
                $setParts = [];
                foreach ($cols as $c) {
                    if ($c === 'id') continue;
                    $setParts[] = '`' . $c . '` = DEFAULT';
                }
                if ($setParts) {
                    $pdo->exec('UPDATE tb_profil_madrasah SET ' . implode(', ', $setParts) . ' WHERE id = 1');
                }
                $cleared[] = 'tb_profil_madrasah';
            }
            $pdo->prepare('INSERT INTO tb_simad_hosting_init (id, initialized_at) VALUES (1, NOW())')->execute();
            $flag = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'fresh_install.flag';
            if (is_file($flag)) {
                @unlink($flag);
            }
            error_log('[SIMAD HOSTING INIT] Data contoh dibersihkan: ' . implode(', ', $cleared));
            return true;
        } catch (Throwable $e) {
            error_log('[SIMAD HOSTING INIT] Gagal membersihkan data contoh: ' . $e->getMessage());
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
        // Jangan hapus identitas madrasah saat reset lisensi hosting.
        // Penghapusan profil pernah menyebabkan data client tampak hilang setelah simpan.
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
