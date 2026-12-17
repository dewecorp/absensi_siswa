<?php
/**
 * CLI tests for main-project curriculum bundle distribution.
 * Run: php features/tests/kurikulum_bundle_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__, 2) . '/config/database.php';
require_once dirname(__DIR__, 2) . '/config/functions.php';
require_once dirname(__DIR__, 2) . '/config/kurikulum_helper.php';

$mainPdo = $pdo;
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

echo "Kurikulum bundle: main project export\n";
$bundlePath = kurikulum_ref_bundle_path();
$assert('bundle file exists', is_file($bundlePath));
$raw = (string)@file_get_contents($bundlePath);
$bundle = json_decode($raw, true);
$assert('bundle schema valid', is_array($bundle) && (int)($bundle['schema'] ?? 0) === 1 && is_array($bundle['documents'] ?? null));
$mainDocs = kurikulum_ref_bundle_documents($mainPdo);
$assert('bundle version matches main project active references', is_array($bundle) && ($bundle['version'] ?? '') === kurikulum_ref_bundle_hash($mainDocs));
$assert('bundle contains active references', is_array($bundle) && count($bundle['documents'] ?? []) === count($mainDocs) && count($mainDocs) > 0);
$firstDoc = is_array($bundle) ? ($bundle['documents'][0] ?? []) : [];
$assert('bundle carries extracted text', isset($firstDoc['isi_ringkas']) && strlen((string)$firstDoc['isi_ringkas']) > 0);
$assert('bundle does not reference local upload path', !array_key_exists('file_path', $firstDoc));

echo "Kurikulum bundle: client sync\n";
$suffix = bin2hex(random_bytes(4));
$tempDb = 'simad_kurikulum_test_' . $suffix;
$rootPdo = new PDO('mysql:host=' . DB_HOST . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$clientPdo = null;
$tempBundle = null;
try {
    $rootPdo->exec("CREATE DATABASE `{$tempDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $clientPdo = new PDO('mysql:host=' . DB_HOST . ';dbname=' . $tempDb . ';charset=utf8mb4', DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

    simad_feature_config_override(['package' => ['is_internal' => false], 'features' => []]);
    simad_feature_cache_state(true);
    $assert('hosting client is not authoring environment', !kurikulum_ref_is_authoring_environment());

    kurikulum_ref_ensure_schema($clientPdo);
    $row = $clientPdo->query('SELECT COUNT(*) AS c, SUM(CASE WHEN is_active=1 THEN 1 ELSE 0 END) AS active_count FROM tb_kurikulum_referensi')->fetch(PDO::FETCH_ASSOC);
    $assert('client imports active documents from bundle', (int)($row['c'] ?? 0) === count($mainDocs) && (int)($row['active_count'] ?? 0) === count($mainDocs));
    $metaVersion = kurikulum_ref_meta_get($clientPdo, 'bundle_version');
    $assert('client stores bundle version metadata', $metaVersion === ($bundle['version'] ?? ''));
    $clientRow = $clientPdo->query('SELECT * FROM tb_kurikulum_referensi ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $assert('client reference is read-only package copy', is_array($clientRow) && $clientRow['file_path'] === null && $clientRow['created_by'] === null);
    $assert('client reference text equals bundle', is_array($clientRow) && isset($firstDoc['kurikulum_key']) && $clientRow['kurikulum_key'] === $firstDoc['kurikulum_key'] && $clientRow['isi_ringkas'] === $firstDoc['isi_ringkas']);

    $again = kurikulum_ref_sync_bundle($clientPdo, true);
    $assert('unchanged bundle skips re-import', !empty($again['ok']) && !empty($again['unchanged']));

    echo "Kurikulum bundle: version update and removal\n";
    $customDocs = [[
        'kurikulum_key' => 'CP_BSKAP_046',
        'nama_dokumen' => 'Referensi Uji',
        'jenis_dokumen' => 'cp',
        'sumber_url' => null,
        'isi_ringkas' => 'Isi referensi uji dari main project.',
        'file_hash' => null,
        'updated_at' => '2026-12-17 10:00:00',
    ]];
    $tempBundle = sys_get_temp_dir() . '/simad_kurikulum_bundle_' . $suffix . '.json';
    file_put_contents($tempBundle, json_encode([
        'schema' => 1,
        'source' => 'main-project',
        'version' => kurikulum_ref_bundle_hash($customDocs),
        'documents' => $customDocs,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $imported = kurikulum_ref_import_bundle($clientPdo, $tempBundle);
    $count = (int)$clientPdo->query('SELECT COUNT(*) FROM tb_kurikulum_referensi')->fetchColumn();
    $text = (string)$clientPdo->query('SELECT isi_ringkas FROM tb_kurikulum_referensi LIMIT 1')->fetchColumn();
    $assert('new bundle version replaces client references', !empty($imported['ok']) && $count === 1 && $text === 'Isi referensi uji dari main project.');
    $repeat = kurikulum_ref_import_bundle($clientPdo, $tempBundle);
    $assert('same bundle version is unchanged', !empty($repeat['unchanged']));

    file_put_contents($tempBundle, json_encode([
        'schema' => 1,
        'source' => 'main-project',
        'version' => kurikulum_ref_bundle_hash([]),
        'documents' => [],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    $cleared = kurikulum_ref_import_bundle($clientPdo, $tempBundle);
    $countAfter = (int)$clientPdo->query('SELECT COUNT(*) FROM tb_kurikulum_referensi')->fetchColumn();
    $assert('empty bundle clears client references', !empty($cleared['ok']) && $countAfter === 0);

    simad_feature_config_override(['package' => ['is_internal' => true], 'features' => ['academic.curriculum_reference']]);
    simad_feature_cache_state(true);
    $assert('internal/main package is authoring environment', kurikulum_ref_is_authoring_environment());
    $skipped = kurikulum_ref_sync_bundle($clientPdo, true);
    $assert('authoring environment skips bundle import', !empty($skipped['skipped']) && $skipped['skipped'] === 'authoring');
} catch (Throwable $e) {
    $assert('client sync test threw error: ' . $e->getMessage(), false);
} finally {
    if ($tempBundle !== null && is_file($tempBundle)) @unlink($tempBundle);
    simad_feature_config_override(null);
    simad_feature_cache_state(true);
    if ($clientPdo instanceof PDO) $clientPdo = null;
    try { $rootPdo->exec("DROP DATABASE IF EXISTS `{$tempDb}`"); } catch (Throwable $e) {}
}

echo "Kurikulum bundle: client cannot edit reference\n";
simad_feature_config_override(['package' => ['is_internal' => false], 'features' => ['academic.curriculum', 'academic.curriculum_reference']]);
simad_feature_cache_state(true);
$assert('client is not entitled to edit curriculum reference', !simad_feature_entitled('academic.curriculum_reference'));
$assert('client menu hides curriculum reference', !simad_feature_menu_allowed('../admin/pengaturan_kurikulum.php'));
$assert('client extraction endpoint is mapped to restricted feature', simad_feature_code_for_path('admin/ajax_ekstrak_kurikulum.php') === 'academic.curriculum_reference');
$assert('client generator remains mapped to curriculum', simad_feature_code_for_path('guru/ajax_generate_perangkat.php') === 'academic.curriculum');
simad_feature_config_override(null);
simad_feature_cache_state(true);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
