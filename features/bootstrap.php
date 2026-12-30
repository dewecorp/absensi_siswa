<?php
/**
 * SIMAD feature module bootstrap.
 * Loaded from config/database.php and config/functions.php (non-invasive hooks).
 */

if (!defined('SIMAD_FEATURE_MODULE')) {
    define('SIMAD_FEATURE_MODULE', true);
}

require_once __DIR__ . '/../config/feature_client.php';
require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/client.php';
require_once __DIR__ . '/gate.php';
require_once __DIR__ . '/license_reset.php';
require_once __DIR__ . '/security_diagnostics.php';
require_once __DIR__ . '/database_backup.php';

if (!function_exists('simad_features_boot')) {
    function simad_features_boot(PDO $pdo): void
    {
        static $booted = false;
        if ($booted) {
            return;
        }
        $booted = true;
        // Dipakai gate untuk menghitung masa uji sebelum aktivasi.
        $GLOBALS['SIMAD_FEATURE_PDO'] = $pdo;
        try {
            // Pembersihan data contoh untuk instalasi baru berjalan otomatis di hosting
            // selama belum pernah ada lisensi terdaftar. Flag manual hanya untuk paksa ulang.
            simad_license_reset_stale_copy_on_hosting($pdo);
            try {
                simad_license_clear_main_project_data_on_first_hosting($pdo);
            } catch (Throwable $e) {
                error_log('Hosting init data clear failed: ' . $e->getMessage());
            }
        } catch (Throwable $e) {
            error_log('License hosting reset failed: ' . $e->getMessage());
        }
        try {
            simad_feature_registry_schema($pdo);
            simad_feature_registry_seed($pdo);
        } catch (Throwable $e) {
            error_log('Feature registry bootstrap failed: ' . $e->getMessage());
            return;
        }

        // Pencatat request mencurigakan sisi lokal (tanpa mengganggu request utama).
        try {
            if (function_exists('simad_security_monitor_request')) {
                simad_security_monitor_request($pdo);
            }
        } catch (Throwable $e) {
            error_log('Security request monitor failed: ' . $e->getMessage());
        }

        // API endpoints do not start a session, so they are gated here.
        $path = simad_feature_script_path();
        if (preg_match('#^api/#', $path) === 1) {
            simad_feature_guard_api_request();
        }
    }
}
