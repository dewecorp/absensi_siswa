<?php
/**
 * CLI tests for clearing local/main-project license copies on hosting.
 * Run: php features/tests/license_reset_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'simad_license_reset_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tempDir, 0775, true);
$cacheFile = $tempDir . DIRECTORY_SEPARATOR . 'feature_config.json';
$localFile = $tempDir . DIRECTORY_SEPARATOR . 'license_local.json';

putenv('SIMAD_FEATURE_CACHE_FILE=' . $cacheFile);
putenv('SIMAD_LICENSE_LOCAL_FILE=' . $localFile);
putenv('SIMAD_FEATURE_TRIAL_DAYS=30');

require_once dirname(__DIR__) . '/gate.php';
require_once dirname(__DIR__) . '/license_reset.php';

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

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE tb_app_license (id INTEGER PRIMARY KEY, installation_id TEXT, client_id TEXT, domain TEXT, status TEXT, license_type TEXT, license_key_masked TEXT, license_key_hash TEXT, license_number TEXT, activated_at TEXT, perpetual_token TEXT, superadmin_base TEXT)');
$pdo->exec('CREATE TABLE tb_license_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT)');
$pdo->exec('CREATE TABLE tb_profil_madrasah (id INTEGER PRIMARY KEY, nama_madrasah TEXT, nsm TEXT, npsn TEXT, alamat TEXT, logo TEXT)');

$seedDb = static function (string $domain, string $type = 'subscription', string $status = 'active') use ($pdo): void {
    $pdo->exec('DELETE FROM tb_app_license');
    $stmt = $pdo->prepare('INSERT INTO tb_app_license (id, installation_id, client_id, domain, status, license_type, license_key_masked, license_key_hash, license_number, activated_at, superadmin_base) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $stmt->execute(['INS-OLD-MAIN', 'CL-OLD-MAIN', $domain, $status, $type, 'a24a****f653', 'oldhash', 'LIC-OLD', '2026-12-18 14:39:28', 'https://superadmin.example.id']);
};
$seedLocal = static function (string $domain, ?string $boundHost = null) use ($localFile): void {
    file_put_contents($localFile, json_encode([
        'installation_id' => 'INS-OLD-MAIN',
        'client_id' => 'CL-OLD-MAIN',
        'api_secret' => 'old-secret-main',
        'superadmin_base' => 'https://superadmin.example.id',
        'domain' => $domain,
        'license_number' => 'LIC-OLD',
        'bound_host' => $boundHost,
    ], JSON_UNESCAPED_SLASHES));
};
$seedCache = static function () use ($tempDir, $cacheFile): void {
    file_put_contents($cacheFile, '{"old":true}');
    file_put_contents($cacheFile . '.informational.json', '{}');
    file_put_contents($tempDir . DIRECTORY_SEPARATOR . 'license_token.json', '{}');
    file_put_contents($tempDir . DIRECTORY_SEPARATOR . 'feature_config_check', '1');
    file_put_contents($tempDir . DIRECTORY_SEPARATOR . 'hosting_trial_started_at', (string) (time() - 3600));
};

echo "License reset: local-origin host detection\n";
$assert('simad.test detected local', simad_license_reset_host_is_local('simad.test'));
$assert('localhost detected local', simad_license_reset_host_is_local('http://localhost:8080'));
$assert('hosting domain not local', !simad_license_reset_host_is_local('sekolah.example.id'));

echo "License reset: localhost keeps main project license\n";
$_SERVER['HTTP_HOST'] = 'simad.test';
$seedDb('https://simad.test');
$seedLocal('https://simad.test');
$assert('local credentials exposed on localhost', (simad_license_local_credentials()['installation_id'] ?? '') === 'INS-OLD-MAIN');
$seedCache();
$assert('no reset on local environment', simad_license_reset_stale_copy_on_hosting($pdo) === false);
$assert('main license row stays on local', (int) $pdo->query('SELECT COUNT(*) FROM tb_app_license')->fetchColumn() === 1);
$assert('main local credential stays on local', (simad_license_local_read()['installation_id'] ?? '') === 'INS-OLD-MAIN');
$assert('local host binding stamped in local store', (simad_license_local_read()['bound_host'] ?? '') === 'simad.test');

echo "License reset: hosted request never uses local-origin credentials\n";
$_SERVER['HTTP_HOST'] = 'sekolah.example.id';
$hostedCreds = simad_license_local_credentials();
$assert('stale installation_id hidden on hosted', ($hostedCreds['installation_id'] ?? '') === '');
$assert('stale api_secret hidden on hosted', ($hostedCreds['api_secret'] ?? '') === '');
$assert('superadmin URL still exposed on hosted', ($hostedCreds['superadmin_base'] ?? '') === 'https://superadmin.example.id');

echo "License reset: hosted first request clears copied main license\n";
$pdo->exec("INSERT INTO tb_profil_madrasah (id, nama_madrasah, nsm, npsn, alamat, logo) VALUES (1, 'MI Proyek Utama', '111', '222', 'Jl Lama', 'logo.png')");
$pdo->exec("INSERT INTO tb_license_audit_log (action) VALUES ('old_audit')");
$assert('stale copy detected and reset', simad_license_reset_stale_copy_on_hosting($pdo) === true);
$assert('license row cleared from hosted DB', (int) $pdo->query('SELECT COUNT(*) FROM tb_app_license')->fetchColumn() === 0);
$assert('audit history cleared from hosted DB', (int) $pdo->query('SELECT COUNT(*) FROM tb_license_audit_log')->fetchColumn() === 0);
$localAfter = simad_license_local_read();
$assert('local installation_id cleared', trim((string) ($localAfter['installation_id'] ?? '')) === '');
$assert('local api_secret cleared', trim((string) ($localAfter['api_secret'] ?? '')) === '');
$assert('local domain cleared', trim((string) ($localAfter['domain'] ?? '')) === '');
$assert('local license_number cleared', trim((string) ($localAfter['license_number'] ?? '')) === '');
$assert('superadmin URL preserved', ($localAfter['superadmin_base'] ?? '') === 'https://superadmin.example.id');
$assert('feature config cache removed', !is_file($cacheFile));
$assert('informational cache removed', !is_file($cacheFile . '.informational.json'));
$assert('license token cache removed', !is_file($tempDir . DIRECTORY_SEPARATOR . 'license_token.json'));
$assert('config check marker removed', !is_file($tempDir . DIRECTORY_SEPARATOR . 'feature_config_check'));
$assert('old hosted trial marker removed', !is_file($tempDir . DIRECTORY_SEPARATOR . 'hosting_trial_started_at'));
$profileAfter = $pdo->query('SELECT * FROM tb_profil_madrasah WHERE id = 1')->fetch(PDO::FETCH_ASSOC);
$assert('profile madrasah preserved on license reset', trim((string) ($profileAfter['nama_madrasah'] ?? '')) === 'MI Proyek Utama');
$assert('profile identity columns preserved', trim((string) $profileAfter['nsm']) === '111' && trim((string) $profileAfter['npsn']) === '222' && trim((string) $profileAfter['alamat']) === 'Jl Lama');
$assert('profile logo preserved', trim((string) $profileAfter['logo']) === 'logo.png');
$assert('second hosted call is no-op', simad_license_reset_stale_copy_on_hosting($pdo) === false);

echo "License reset: existing hosted license without bound_host stays\n";
$pdo->exec("UPDATE tb_profil_madrasah SET nama_madrasah = 'MI Hosting Lama', nsm = '999', npsn = '888', alamat = 'Jl Hosting', logo = 'hosting.png' WHERE id = 1");
$seedDb('https://sekolah.example.id', 'internal', 'active');
$seedLocal('https://sekolah.example.id');
$seedCache();
$assert('old hosted internal license not reset', simad_license_reset_stale_copy_on_hosting($pdo) === false);
$assert('old hosted license row remains', (int) $pdo->query('SELECT COUNT(*) FROM tb_app_license')->fetchColumn() === 1);
$assert('old hosted credential remains', (simad_license_local_read()['installation_id'] ?? '') === 'INS-OLD-MAIN');
$assert('old hosted profile identity stays', trim((string) $pdo->query('SELECT nama_madrasah FROM tb_profil_madrasah WHERE id = 1')->fetchColumn()) === 'MI Hosting Lama');

echo "License reset: legacy hosted license with empty domain stays\n";
$seedDb('', 'internal', 'active');
$seedLocal('https://sekolah.example.id');
$assert('empty-domain hosted license not reset', simad_license_reset_stale_copy_on_hosting($pdo) === false);
$assert('empty-domain hosted row remains', (int) $pdo->query('SELECT COUNT(*) FROM tb_app_license')->fetchColumn() === 1);

echo "License reset: local-store bound host mismatch is cleared\n";
$pdo->exec("UPDATE tb_profil_madrasah SET nama_madrasah = 'MI Proyek Utama' WHERE id = 1");
$seedDb('https://sekolah.example.id', 'subscription', 'active');
$seedLocal('https://sekolah.example.id', 'old-host.example.id');
$assert('bound host mismatch reset', simad_license_reset_stale_copy_on_hosting($pdo) === true);
$assert('bound host mismatch row cleared', (int) $pdo->query('SELECT COUNT(*) FROM tb_app_license')->fetchColumn() === 0);
$assert('cross-host reset keeps profile identity', trim((string) $pdo->query('SELECT nama_madrasah FROM tb_profil_madrasah WHERE id = 1')->fetchColumn()) === 'MI Proyek Utama');

echo "License reset: local file copy without DB row is cleared\n";
$pdo->exec('DELETE FROM tb_app_license');
$seedLocal('https://simad.test');
$assert('file-only stale copy reset', simad_license_reset_stale_copy_on_hosting($pdo) === true);
$assert('file-only credentials cleared', trim((string) (simad_license_local_read()['installation_id'] ?? '')) === '');

echo "License reset: CLI without HTTP_HOST is skipped\n";
$_SERVER['HTTP_HOST'] = '';
$seedDb('https://simad.test');
$seedLocal('https://simad.test');
$assert('CLI no-host does not reset', simad_license_reset_stale_copy_on_hosting($pdo) === false);
$assert('CLI no-host license remains', (int) $pdo->query('SELECT COUNT(*) FROM tb_app_license')->fetchColumn() === 1);

foreach (glob($tempDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
    if (is_file($file)) {
        @unlink($file);
    }
}
@rmdir($tempDir);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
