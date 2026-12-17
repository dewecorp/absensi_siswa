<?php
/**
 * Feature coverage test.
 *
 * Fails when a user-facing page or menu item is not mapped to a feature.
 * Internal helper libraries under config/ are intentionally not scanned.
 */

declare(strict_types=1);

require_once __DIR__ . '/../gate.php';

$root = dirname(__DIR__, 2);
$failures = 0;
$total = 0;

$assert = static function (bool $ok, string $label) use (&$failures, &$total): void {
    $total++;
    if (!$ok) {
        $failures++;
    }
    echo ($ok ? '  OK   ' : '  FAIL ') . $label . PHP_EOL;
};

echo "Coverage: user-facing pages\n";
$dirs = ['admin', 'bendahara', 'guru', 'kepala', 'tata_usaha', 'wali', 'siswa', 'pembayaran', 'ajax', 'api/v1'];
$unmapped = [];
foreach ($dirs as $dir) {
    $files = glob($root . '/' . $dir . '/*.php') ?: [];
    foreach ($files as $file) {
        $path = str_replace('\\', '/', substr($file, strlen($root) + 1));
        if (simad_feature_path_is_exempt($path)) {
            continue;
        }
        if (simad_feature_code_for_path($path) === null) {
            $unmapped[] = $path;
        }
    }
}
$assert($unmapped === [], 'all user-facing pages map to a feature');
foreach ($unmapped as $path) {
    echo '       unmapped: ' . $path . PHP_EOL;
}

echo "Coverage: sidebar menus\n";
$sidebar = (string) file_get_contents($root . '/templates/sidebar.php');
preg_match_all("/'url'\s*=>\s*'([^']+)'/", $sidebar, $matches);
$unmappedMenus = [];
foreach (array_unique($matches[1] ?? []) as $url) {
    $path = preg_replace('#\?.*$#', '', html_entity_decode($url, ENT_QUOTES));
    $path = ltrim(preg_replace('#^\.\./#', '', (string) $path), '/');
    if ($path === '' || $path === '#' || simad_feature_path_is_exempt($path)) {
        continue;
    }
    if (simad_feature_code_for_path($path) === null) {
        $unmappedMenus[] = $path;
    }
}
$assert($unmappedMenus === [], 'all sidebar menus map to a feature');
foreach ($unmappedMenus as $path) {
    echo '       unmapped menu: ' . $path . PHP_EOL;
}

echo "Coverage: catalog entries\n";
$manifest = simad_feature_manifest();
$assert(isset($manifest['finance.savings']), 'tabungan feature is registered');
$assert(isset($manifest['finance.honor']), 'honor feature is registered');
$assert(isset($manifest['settings.theme']), 'theme feature is registered');
$assert(($manifest['settings.theme']['category'] ?? '') !== '' && ($manifest['settings.theme']['group'] ?? '') !== '' && ($manifest['settings.theme']['module'] ?? '') !== '', 'theme feature has catalog metadata');
$assert(simad_feature_code_for_path('bendahara/tabungan_setor.php') === 'finance.savings', 'tabungan page uses finance.savings');
$assert(simad_feature_code_for_path('bendahara/gaji_honor.php') === 'finance.honor', 'honor page uses finance.honor');
$assert(isset($manifest['academic.curriculum_reference']) && !empty($manifest['academic.curriculum_reference']['internal_only']), 'curriculum reference is internal-only');
$assert(simad_feature_code_for_path('admin/pengaturan_kurikulum.php') === 'academic.curriculum_reference', 'admin curriculum reference page uses academic.curriculum_reference');
$assert(simad_feature_code_for_path('admin/ajax_ekstrak_kurikulum.php') === 'academic.curriculum_reference', 'curriculum extraction endpoint uses academic.curriculum_reference');
$assert(simad_feature_code_for_path('guru/ajax_generate_perangkat.php') === 'academic.curriculum', 'curriculum generator stays in academic.curriculum');
$assert(simad_feature_code_for_path('admin/pengaturan_presensi.php') === 'core.institution_profile', 'attendance time settings uses core.institution_profile');

echo "Coverage: theme picker entitlement\n";
require_once $root . '/templates/theme.php';
simad_feature_config_override(['package' => ['is_internal' => false], 'features' => []]);
$assert(!simad_theme_enabled(), 'theme picker disabled without entitlement');
ob_start();
simad_theme_render_menu();
simad_theme_render_mobile();
$hidden = trim((string) ob_get_clean());
$assert($hidden === '', 'theme picker markup hidden without entitlement');
simad_feature_config_override(['package' => ['is_internal' => false], 'features' => ['settings.theme']]);
simad_feature_cache_state(true);
$assert(simad_theme_enabled(), 'theme picker enabled with entitlement');
ob_start();
simad_theme_render_menu();
simad_theme_render_mobile();
$shown = (string) ob_get_clean();
$assert(strpos($shown, 'simad-theme-menu') !== false && strpos($shown, 'simad-theme-mobile') !== false, 'theme picker markup rendered with entitlement');
simad_feature_config_override(null);
simad_feature_cache_state(true);

echo PHP_EOL . ($failures === 0 ? "Coverage OK: {$total} checks passed" : "{$failures} of {$total} checks failed") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
