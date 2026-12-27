<?php
/**
 * CLI authorization tests for the SIMAD feature gate.
 * Run: php features/tests/gate_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$cacheFile = dirname(__DIR__, 2) . '/cache/feature_config_test.json';
putenv('SIMAD_FEATURE_ENFORCE=1');
putenv('SIMAD_FEATURE_LEGACY_ALLOW=0');
putenv('SIMAD_FEATURE_API_SECRET=test-secret-1234567890');
putenv('SIMAD_FEATURE_INSTALLATION_ID=TEST-INSTALLATION-0001');
putenv('SIMAD_FEATURE_SUPERADMIN=https://example.invalid');
putenv('SIMAD_FEATURE_CACHE_FILE=' . $cacheFile);
putenv('SIMAD_FEATURE_CACHE_MAX_AGE_DAYS=30');
putenv('SIMAD_FEATURE_VERIFY_SSL=0');

require_once dirname(__DIR__) . '/gate.php';
require_once dirname(__DIR__) . '/client.php';

$passed = 0;
$failed = 0;
$assert = static function (string $label, bool $condition) use (&$passed, &$failed): void {
    if ($condition) {
        $passed++;
        echo "  OK   {$label}\n";
    } else {
        $failed++;
        echo "  FAIL {$label}\n";
    }
};

$signature = static function (string $body): string {
    return hash_hmac('sha256', $body, 'test-secret-1234567890');
};

$writeCache = static function (array $data, ?string $fetchedAt = null) use ($cacheFile, $signature): void {
    $body = json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $cache = [
        'payload' => $data,
        'raw_body' => $body,
        'signature' => $signature($body),
        'checksum' => hash('sha256', $body),
        'fetched_at' => $fetchedAt ?? date('c'),
    ];
    file_put_contents($cacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
};

$baseConfig = [
    'config_version' => 7,
    'checksum' => str_repeat('a', 64),
    'generated_at' => date('c'),
    'package' => ['id' => 1, 'code' => 'starter', 'name' => 'Starter', 'is_internal' => false, 'is_trial' => false],
    'features' => ['core.dashboard', 'core.students', 'attendance.students'],
];

echo "Gate: signed entitlement cache\n";
$writeCache($baseConfig);
simad_feature_cache_state(true);
$assert('valid signed cache accepted', simad_feature_status()['valid']);
$assert('entitled feature allowed', simad_feature_entitled('core.students'));
$assert('not-entitled feature denied', !simad_feature_entitled('academic.grades'));
$assert('unknown feature denied', !simad_feature_entitled('does.not.exist'));

echo "Gate: internal package\n";
$internal = $baseConfig;
$internal['package']['is_internal'] = true;
$internal['package']['name'] = 'Internal';
$internal['features'] = ['core.dashboard', 'academic.grades'];
$writeCache($internal);
simad_feature_cache_state(true);
$assert('internal package receives assigned features', simad_feature_entitled('academic.grades'));
$assert('internal package cannot use reduced feature', !simad_feature_entitled('core.students'));

echo "Gate: signature integrity\n";
$originalBody = json_encode(['success' => true, 'data' => $baseConfig], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$tamperedBody = str_replace('core.students', 'academic.grades', (string) $originalBody);
file_put_contents($cacheFile, json_encode([
    'payload' => $baseConfig,
    'raw_body' => $tamperedBody,
    'signature' => $signature((string) $originalBody),
    'checksum' => hash('sha256', $tamperedBody),
    'fetched_at' => date('c'),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
simad_feature_cache_state(true);
$assert('tampered cache rejected', !simad_feature_status()['valid']);
$assert('tampered cache blocks feature', !simad_feature_entitled('core.students'));

echo "Gate: offline tolerance\n";
$writeCache($baseConfig, date('c', time() - (31 * 86400)));
simad_feature_cache_state(true);
$assert('cache older than 30 days rejected', !simad_feature_status()['valid']);
$assert('expired cache blocks feature', !simad_feature_entitled('core.students'));
$writeCache($baseConfig, date('c', time() - (2 * 86400)));
simad_feature_cache_state(true);
$assert('cache inside grace accepted', simad_feature_status()['valid']);
$assert('grace cache allows feature', simad_feature_entitled('core.students'));

echo "Gate: menu filtering\n";
simad_feature_config_override(['package' => ['is_internal' => false], 'features' => ['core.students']]);
simad_feature_cache_state(true);
$assert('menu allows entitled feature', simad_feature_menu_allowed('../admin/data_siswa.php?session_type=admin'));
$assert('menu hides non-entitled feature', !simad_feature_menu_allowed('../bendahara/tabungan_setor.php?session_type=admin'));
$assert('menu keeps exempt page', simad_feature_menu_allowed('../admin/lisensi.php'));
$assert('menu keeps unmapped page', simad_feature_menu_allowed('m_menu.php?g=Data'));

echo "Gate: curriculum reference is internal-only\n";
simad_feature_config_override(['package' => ['is_internal' => false], 'features' => ['academic.curriculum', 'academic.curriculum_reference']]);
simad_feature_cache_state(true);
$assert('customer package cannot use curriculum reference even if assigned', !simad_feature_entitled('academic.curriculum_reference'));
$assert('customer package still gets curriculum generator', simad_feature_entitled('academic.curriculum'));
$assert('curriculum reference menu hidden for customer package', !simad_feature_menu_allowed('../admin/pengaturan_kurikulum.php'));
$assert('curriculum generator page remains mapped to curriculum', simad_feature_code_for_path('guru/ajax_generate_perangkat.php') === 'academic.curriculum');
$assert('curriculum helper remains mapped to curriculum', simad_feature_code_for_path('config/kurikulum_helper.php') === 'academic.curriculum');
simad_feature_config_override(['package' => ['is_internal' => true], 'features' => ['academic.curriculum_reference']]);
simad_feature_cache_state(true);
$assert('internal package can use curriculum reference', simad_feature_entitled('academic.curriculum_reference'));
$assert('curriculum reference menu visible for internal package', simad_feature_menu_allowed('../admin/pengaturan_kurikulum.php'));
simad_feature_config_override(null);
simad_feature_cache_state(true);

echo "Gate: direct path mapping\n";
$assert('admin/data_siswa.php -> core.students', simad_feature_code_for_path('admin/data_siswa.php') === 'core.students');
$assert('api/v1/students.php -> core.students', simad_feature_code_for_path('api/v1/students.php') === 'core.students');
$assert('admin/nilai_harian.php -> academic.grades', simad_feature_code_for_path('admin/nilai_harian.php') === 'academic.grades');
$assert('admin/surat_masuk.php -> letters.incoming', simad_feature_code_for_path('admin/surat_masuk.php') === 'letters.incoming');
$assert('pembayaran path -> finance.payments', simad_feature_code_for_path('pembayaran/index.php') === 'finance.payments');
$assert('bendahara/tabungan_setor.php -> finance.savings', simad_feature_code_for_path('bendahara/tabungan_setor.php') === 'finance.savings');
$assert('siswa/tabungan_siswa.php -> finance.savings', simad_feature_code_for_path('siswa/tabungan_siswa.php') === 'finance.savings');
$assert('bendahara/gaji_honor.php -> finance.honor', simad_feature_code_for_path('bendahara/gaji_honor.php') === 'finance.honor');
$assert('bendahara/gaji_pokok.php -> finance.payroll', simad_feature_code_for_path('bendahara/gaji_pokok.php') === 'finance.payroll');
$assert('wali/jadwal_reguler.php -> schedule.regular', simad_feature_code_for_path('wali/jadwal_reguler.php') === 'schedule.regular');
$assert('kepala/rekap_absensi_guru.php -> attendance.teachers', simad_feature_code_for_path('kepala/rekap_absensi_guru.php') === 'attendance.teachers');
$assert('admin/pengaturan_kurikulum.php -> academic.curriculum_reference', simad_feature_code_for_path('admin/pengaturan_kurikulum.php') === 'academic.curriculum_reference');
$assert('admin/ajax_ekstrak_kurikulum.php -> academic.curriculum_reference', simad_feature_code_for_path('admin/ajax_ekstrak_kurikulum.php') === 'academic.curriculum_reference');
$assert('admin/rab_ekstrakurikuler.php -> finance.extracurricular_budget', simad_feature_code_for_path('admin/rab_ekstrakurikuler.php') === 'finance.extracurricular_budget');
$assert('admin/cetak_rab_ekstra.php -> finance.extracurricular_budget', simad_feature_code_for_path('admin/cetak_rab_ekstra.php') === 'finance.extracurricular_budget');
$assert('admin/export_excel_rab_ekstra.php -> finance.extracurricular_budget', simad_feature_code_for_path('admin/export_excel_rab_ekstra.php') === 'finance.extracurricular_budget');
$assert('admin/surat_keputusan.php -> letters.decree', simad_feature_code_for_path('admin/surat_keputusan.php') === 'letters.decree');
$assert('admin/feature_registry.php exempt', simad_feature_path_is_exempt('admin/feature_registry.php'));
$assert('features/upgrade.php exempt', simad_feature_path_is_exempt('features/upgrade.php'));
$assert('unmapped page passes through', simad_feature_code_for_path('admin/unmapped_new_page.php') === null);

echo "Gate: require() blocks denied feature\n";
$blocked = false;
try {
    simad_feature_require('academic.grades');
} catch (RuntimeException $e) {
    $blocked = true;
}
$assert('require() throws for denied feature', $blocked);
$allowed = true;
try {
    simad_feature_require('core.students');
} catch (Throwable $e) {
    $allowed = false;
}
$assert('require() passes for entitled feature', $allowed);

echo "Gate: subscription expiry\n";
$now = time();
simad_feature_license_override([
    'activated_at' => date('c', $now - 86400),
    'license_type' => 'subscription',
    'status' => 'active',
    'ends_at' => date('c', $now + 86400),
]);
$snapshot = simad_feature_license_snapshot();
$assert('active subscription not expired', empty($snapshot['expired']) && empty($snapshot['locked']));
$assert('active subscription not read-only', !simad_feature_is_read_only());

simad_feature_license_override([
    'activated_at' => date('c', $now - (40 * 86400)),
    'license_type' => 'subscription',
    'status' => 'active',
    'ends_at' => date('c', $now - (5 * 86400)),
]);
$snapshot = simad_feature_license_snapshot();
$assert('expired subscription enters grace', !empty($snapshot['expired']) && !empty($snapshot['in_grace']) && empty($snapshot['locked']));
$assert('grace period still allows writes', !simad_feature_is_read_only());

simad_feature_license_override([
    'activated_at' => date('c', $now - (80 * 86400)),
    'license_type' => 'subscription',
    'status' => 'active',
    'ends_at' => date('c', $now - (40 * 86400)),
]);
$snapshot = simad_feature_license_snapshot();
$assert('expired beyond grace is locked', !empty($snapshot['locked']));
$assert('locked license is read-only by default', simad_feature_is_read_only());
$assert('read-only mode still entitled', simad_feature_entitled('core.students'));

putenv('SIMAD_FEATURE_EXPIRED_MODE=locked');
simad_feature_license_override([
    'activated_at' => date('c', $now - (80 * 86400)),
    'license_type' => 'subscription',
    'status' => 'active',
    'ends_at' => date('c', $now - (40 * 86400)),
]);
$assert('lockdown mode blocks entitlement', !simad_feature_entitled('core.students'));
$assert('lockdown mode is not read-only', !simad_feature_is_read_only());
putenv('SIMAD_FEATURE_EXPIRED_MODE');

simad_feature_license_override([
    'activated_at' => date('c', $now - (400 * 86400)),
    'license_type' => 'perpetual',
    'status' => 'active',
    'ends_at' => date('c', $now - (300 * 86400)),
]);
$snapshot = simad_feature_license_snapshot();
$assert('perpetual license never expires', empty($snapshot['expired']) && empty($snapshot['locked']));

simad_feature_license_override([
    'activated_at' => date('c', $now - (10 * 86400)),
    'license_type' => 'subscription',
    'status' => 'revoked',
    'ends_at' => date('c', $now + 86400),
]);
$assert('revoked license locked immediately', !empty(simad_feature_license_snapshot()['locked']));

simad_feature_license_override(null);
putenv('SIMAD_FEATURE_RENEWAL_GRACE_DAYS');

echo "Gate: config refresh throttle\n";
$assert('refresh helper available', function_exists('simad_feature_maybe_refresh_config'));
$assert('missing cache is due for refresh', simad_feature_refresh_due(null, 1000, 5));
$assert('old cache is due for refresh', simad_feature_refresh_due(1000 - 301, 1000, 5));
$assert('fresh cache is not due for refresh', !simad_feature_refresh_due(1000 - 60, 1000, 5));
$assert('zero interval always refreshes', simad_feature_refresh_due(1000, 1000, 0));

echo "Gate: missing cache fail-closed after activation\n";
@unlink($cacheFile);
simad_feature_cache_state(true);
$assert('missing cache rejected', !simad_feature_status()['valid']);
$assert('missing cache blocks mapped feature', !simad_feature_entitled('core.students'));

@unlink($cacheFile);
echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
