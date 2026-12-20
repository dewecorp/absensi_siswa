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
$assert(isset($manifest['finance.extracurricular_budget']), 'extracurricular budget feature is registered');
$assert(simad_feature_code_for_path('admin/rab_ekstrakurikuler.php') === 'finance.extracurricular_budget', 'extracurricular budget page uses finance.extracurricular_budget');
$assert(simad_feature_code_for_path('admin/cetak_rab_ekstra.php') === 'finance.extracurricular_budget', 'extracurricular budget print uses finance.extracurricular_budget');
$assert(simad_feature_code_for_path('admin/export_excel_rab_ekstra.php') === 'finance.extracurricular_budget', 'extracurricular budget export uses finance.extracurricular_budget');
$assert(isset($manifest['letters.decree']), 'decree letter feature is registered');
$assert(simad_feature_code_for_path('admin/surat_keputusan.php') === 'letters.decree', 'decree page uses letters.decree');
$assert(simad_feature_code_for_path('kepala/rekap_sholat.php') === 'attendance.prayer', 'headmaster prayer recap uses attendance.prayer');
$assert(simad_feature_code_for_path('kepala/rekap_sholat_dhuha.php') === 'attendance.prayer', 'headmaster dhuha recap uses attendance.prayer');
$assert(simad_feature_code_for_path('bendahara/gaji/pages/honor/index.php') === 'finance.honor', 'nested honor page uses finance.honor');
$assert(simad_feature_code_for_path('bendahara/gaji/pages/gaji_pokok/index.php') === 'finance.payroll', 'nested payroll page uses finance.payroll');
$assert(simad_feature_code_for_path('bendahara/tabungan/api/saldo.php') === 'finance.savings', 'nested savings API uses finance.savings');

echo "Coverage: manifest categories follow sidebar parent\n";
$manifestCategories = [];
foreach ($manifest as $code => $feature) {
    $category = trim((string) ($feature['category'] ?? ''));
    $group = trim((string) ($feature['group'] ?? ''));
    $manifestCategories[$code] = $category;
    $assert($category !== '' && $category === $group, "{$code} has grouped category");
}
$assert(($manifestCategories['finance.savings'] ?? '') === 'Tabungan', 'tabungan category is Tabungan');
$assert(($manifestCategories['finance.honor'] ?? '') === 'Honor & Insentif', 'honor category is Honor & Insentif');
$assert(($manifestCategories['finance.payroll'] ?? '') === 'Gaji Guru', 'payroll category is Gaji Guru');
$assert(($manifestCategories['finance.payments'] ?? '') === 'Pembayaran Siswa', 'payments category is Pembayaran Siswa');
$assert(($manifestCategories['finance.budget'] ?? '') === 'Keuangan', 'budget category is Keuangan');
$assert(($manifestCategories['finance.extracurricular_budget'] ?? '') === 'Keuangan', 'extracurricular budget category is Keuangan');
$assert(($manifestCategories['academic.grades'] ?? '') === 'Nilai Siswa', 'grades category is Nilai Siswa');
$assert(($manifestCategories['academic.remedial'] ?? '') === 'Remidial', 'remedial category is Remidial');
$assert(($manifestCategories['academic.journal'] ?? '') === 'Pembelajaran', 'journal category is Pembelajaran');
$assert(($manifestCategories['attendance.lessons'] ?? '') === 'Kehadiran', 'lesson attendance category is Kehadiran');
$assert(($manifestCategories['schedule.teaching_hours'] ?? '') === 'Master Data', 'teaching hours category is Master Data');
foreach (['schedule.regular', 'schedule.ramadhan', 'schedule.imam_dhuha', 'schedule.teacher_uniform', 'schedule.student_uniform', 'schedule.teacher_picket', 'schedule.ceremony_officer', 'schedule.lessons'] as $scheduleCode) {
    $assert(($manifestCategories[$scheduleCode] ?? '') === 'Jadwal', "{$scheduleCode} category is Jadwal");
    $assert(isset($manifest[$scheduleCode]), "{$scheduleCode} exists in manifest");
}
$assert(($manifestCategories['classroom.management'] ?? '') === 'Pengelolaan Kelas', 'classroom management category is Pengelolaan Kelas');
$assert(($manifestCategories['management.agenda'] ?? '') === 'Agenda', 'agenda category is Agenda');
$assert(($manifestCategories['communication.forum'] ?? '') === 'Forum Guru', 'forum category is Forum Guru');
$assert(($manifestCategories['communication.classroom'] ?? '') === 'Pembelajaran', 'classroom communication category is Pembelajaran');
$assert(($manifestCategories['communication.student_discussion'] ?? '') === 'Diskusi Kelas', 'student discussion category is Diskusi Kelas');
$assert(($manifestCategories['core.profile'] ?? '') === 'Profil', 'profile category is Profil');
$assert(($manifestCategories['letters.certificates'] ?? '') === 'Pramuka', 'certificate letter category is Pramuka');
$assert(($manifestCategories['letters.graduation'] ?? '') === 'Surat-Surat', 'graduation letter category is Surat-Surat');
$assert(simad_feature_code_for_path('admin/absensi_les_guru.php') === 'attendance.lessons', 'lesson attendance page uses attendance.lessons');
$assert(simad_feature_code_for_path('admin/jurnal_mengajar.php') === 'academic.journal', 'teaching journal page uses academic.journal');
$assert(simad_feature_code_for_path('admin/jam_mengajar.php') === 'schedule.teaching_hours', 'teaching hours page uses schedule.teaching_hours');
$assert(simad_feature_code_for_path('admin/jadwal_ramadhan.php') === 'schedule.ramadhan', 'ramadhan schedule uses schedule.ramadhan');
$assert(simad_feature_code_for_path('tata_usaha/jadwal_ramadhan.php') === 'schedule.ramadhan', 'treasurer ramadhan schedule uses schedule.ramadhan');
$assert(simad_feature_code_for_path('admin/jadwal_imam.php') === 'schedule.imam_dhuha', 'imam schedule uses schedule.imam_dhuha');
$assert(simad_feature_code_for_path('admin/jadwal_seragam.php') === 'schedule.teacher_uniform', 'teacher uniform schedule uses schedule.teacher_uniform');
$assert(simad_feature_code_for_path('admin/jadwal_seragam_siswa.php') === 'schedule.student_uniform', 'student uniform schedule uses schedule.student_uniform');
$assert(simad_feature_code_for_path('admin/jadwal_piket.php') === 'schedule.teacher_picket', 'teacher picket schedule uses schedule.teacher_picket');
$assert(simad_feature_code_for_path('admin/export_jadwal_piket_pdf.php') === 'schedule.teacher_picket', 'teacher picket export uses schedule.teacher_picket');
$assert(simad_feature_code_for_path('admin/jadwal_pembina_upacara.php') === 'schedule.ceremony_officer', 'ceremony schedule uses schedule.ceremony_officer');
$assert(simad_feature_code_for_path('admin/cetak_jadwal_pembina_upacara.php') === 'schedule.ceremony_officer', 'ceremony print uses schedule.ceremony_officer');
$assert(simad_feature_code_for_path('admin/export_jadwal_pembina_upacara_excel.php') === 'schedule.ceremony_officer', 'ceremony export uses schedule.ceremony_officer');
$assert(simad_feature_code_for_path('admin/jadwal_reguler.php') === 'schedule.regular', 'regular schedule uses schedule.regular');
$assert(simad_feature_code_for_path('admin/program_remidi.php') === 'academic.remedial', 'remedial page uses academic.remedial');
$assert(simad_feature_code_for_path('admin/scan_qr.php') === 'attendance.students', 'attendance QR scan uses attendance.students');
$assert(simad_feature_code_for_path('wali/agenda_kelas.php') === 'classroom.management', 'class agenda uses classroom.management');
$assert(simad_feature_code_for_path('kepala/data_agenda.php') === 'management.agenda', 'agenda page uses management.agenda');
$assert(simad_feature_code_for_path('guru/forum.php') === 'communication.forum', 'teacher forum uses communication.forum');
$assert(simad_feature_code_for_path('guru/komunikasi_kelas.php') === 'communication.classroom', 'class communication uses communication.classroom');
$assert(simad_feature_code_for_path('siswa/diskusi.php') === 'communication.student_discussion', 'student discussion uses communication.student_discussion');
$assert(simad_feature_code_for_path('guru/profil.php') === 'core.profile', 'teacher profile uses core.profile');
$assert(simad_feature_code_for_path('admin/cetak_surat_kelulusan.php') === 'letters.graduation', 'graduation letter uses letters.graduation');

$sidebarSource = (string) file_get_contents($root . '/templates/sidebar.php');
$guardStart = strpos($sidebarSource, "if (defined('SIMAD_SIDEBAR_RENDERED'))");
$guardEndNeedle = "define('SIMAD_SIDEBAR_RENDERED', true);";
$guardEnd = strpos($sidebarSource, $guardEndNeedle);
if ($guardStart !== false && $guardEnd !== false) {
    $sidebarSource = substr($sidebarSource, 0, $guardStart) . substr($sidebarSource, $guardEnd + strlen($guardEndNeedle));
}
$sidebarTemp = $root . '/templates/sidebar_coverage_' . getmypid() . '.php';
file_put_contents($sidebarTemp, $sidebarSource);
simad_feature_config_override([
    'package' => ['is_internal' => true],
    'features' => array_keys($manifest),
]);
simad_feature_cache_state(true);
$knownParents = [];
$adminPathParents = [];
$roleParents = [];
try {
    foreach (['admin', 'kepala_madrasah', 'tata_usaha', 'bendahara', 'guru', 'wali', 'siswa'] as $sidebarRole) {
        $_GET['session_type'] = $sidebarRole;
        $_SESSION = ['user_id' => 1, 'level' => $sidebarRole, 'nama' => 'Coverage', 'nama_guru' => 'Coverage'];
        $GLOBALS['menu_items'] = [];
        ob_start();
        include $sidebarTemp;
        ob_end_clean();
        foreach (($GLOBALS['menu_items'] ?? []) as $menuItem) {
            $parentTitle = trim((string) ($menuItem['title'] ?? ''));
            if ($parentTitle === '' || $parentTitle === 'Logout') {
                continue;
            }
            $knownParents[$parentTitle] = true;
            $roleParents[$sidebarRole][$parentTitle] = true;
            $menuLinks = [];
            if (!empty($menuItem['url'])) {
                $menuLinks[] = $menuItem['url'];
            }
            foreach (($menuItem['submenu'] ?? []) as $subMenu) {
                if (!empty($subMenu['url'])) {
                    $menuLinks[] = $subMenu['url'];
                }
            }
            foreach ($menuLinks as $menuUrl) {
                $menuPath = parse_url($menuUrl, PHP_URL_PATH);
                $menuPath = ltrim(preg_replace('#^\.\./#', '', (string) $menuPath), '/');
                if ($menuPath === '' || $menuPath === '#' || simad_feature_path_is_exempt($menuPath)) {
                    continue;
                }
                if ($sidebarRole === 'admin') {
                    $adminPathParents[$menuPath] = $parentTitle;
                }
            }
        }
    }
} finally {
    @unlink($sidebarTemp);
    unset($_GET['session_type']);
    $_SESSION = [];
    simad_feature_config_override(null);
    simad_feature_cache_state(true);
}
$unknownCategory = [];
foreach ($manifestCategories as $code => $category) {
    if ($category === '' || !isset($knownParents[$category])) {
        $unknownCategory[] = $code . ' => ' . $category;
    }
}
$assert($unknownCategory === [], 'all manifest categories are sidebar parent menus');
foreach ($unknownCategory as $item) {
    echo '       unknown category: ' . $item . PHP_EOL;
}
$categoryMismatches = [];
foreach ($adminPathParents as $menuPath => $parentTitle) {
    $menuCode = simad_feature_code_for_path($menuPath);
    $menuCategory = $menuCode !== null ? (string) ($manifest[$menuCode]['category'] ?? '') : '';
    if ($menuCode === null || $menuCategory !== $parentTitle) {
        $categoryMismatches[] = $menuPath . ' => ' . (string) $menuCode . ' (' . $menuCategory . ') vs ' . $parentTitle;
    }
}
$assert($categoryMismatches === [], 'every admin sidebar page uses its parent menu as feature category');
foreach ($categoryMismatches as $item) {
    echo '       category mismatch: ' . $item . PHP_EOL;
}

echo "Coverage: theme picker entitlement\n";
require_once $root . '/templates/theme.php';
simad_feature_config_override(['package' => ['is_internal' => false], 'features' => []]);
simad_feature_cache_state(true);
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

echo "Coverage: client license feature box hides unavailable features\n";
require_once $root . '/features/license.php';
$catalogRows = [
    ['code' => 'core.dashboard', 'name' => 'Dashboard'],
    ['code' => 'academic.curriculum_reference', 'name' => 'Referensi Kurikulum'],
    ['code' => 'academic.grades', 'name' => 'Nilai Akademik'],
];
$visible = simad_license_available_features($catalogRows, ['core.dashboard', 'academic.curriculum_reference'], false);
$visibleCodes = array_column($visible, 'code');
$assert($visibleCodes === ['core.dashboard'], 'unentitled and internal-only features are hidden for client package');
$internalVisible = simad_license_available_features($catalogRows, ['core.dashboard', 'academic.curriculum_reference'], true);
$assert(array_column($internalVisible, 'code') === ['core.dashboard', 'academic.curriculum_reference'], 'internal package still sees its entitled internal feature');
$licenseView = (string) file_get_contents($root . '/admin/lisensi.php');
$assert(strpos($licenseView, '<th class="text-center">No</th>') !== false && strpos($licenseView, '<?= $index + 1 ?>') !== false, 'license feature table renders row number column');

echo PHP_EOL . ($failures === 0 ? "Coverage OK: {$total} checks passed" : "{$failures} of {$total} checks failed") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
