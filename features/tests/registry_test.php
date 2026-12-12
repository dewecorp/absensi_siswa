<?php
/**
 * CLI tests for the SIMAD local feature registry.
 * Run: php features/tests/registry_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__, 2) . '/config/database.php';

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

$manifest = simad_feature_manifest();
$all = simad_feature_registry_all($pdo);
$codes = array_column($all, 'code');
$assert('registry seeded from manifest', count($all) >= count($manifest));
$manifestGroups = array_values(array_unique(array_map(static fn(array $feature): string => (string) ($feature['group'] ?? ''), $manifest)));
$assert('catalog covers all manifest features', count($manifest) >= 35);
$assert('feature codes unique', count(array_keys($manifest)) === count(array_unique(array_keys($manifest))));
$assert('catalog has at least eight clear groups', count($manifestGroups) >= 8);
$assert('every feature has category, group, module, and description', count(array_filter($manifest, static fn(array $feature): bool => empty($feature['category']) || empty($feature['group']) || empty($feature['module']) || empty($feature['description']))) === 0);
$missing = array_diff(array_keys($manifest), $codes);
$assert('every manifest code exists locally', empty($missing));

$version = simad_feature_manifest_version($pdo);
$assert('manifest version is 16 hex chars', preg_match('/^[a-f0-9]{16}$/', $version) === 1);

$tempCode = 'test.registry.' . strtolower(bin2hex(random_bytes(4)));
$registered = simad_feature_registry_register($pdo, [
    'code' => $tempCode,
    'name' => 'Registry Test Feature',
    'description' => 'Temporary feature',
    'category' => 'Test',
    'module' => 'Registry',
    'version' => '1.0.0',
]);
$assert('new feature registered', $registered && $pdo->query("SELECT COUNT(*) FROM tb_feature_registry WHERE code = " . $pdo->quote($tempCode))->fetchColumn() == 1);
$first = $pdo->query("SELECT id, name FROM tb_feature_registry WHERE code = " . $pdo->quote($tempCode))->fetch(PDO::FETCH_ASSOC);

simad_feature_registry_register($pdo, [
    'code' => $tempCode,
    'name' => 'Registry Test Feature Renamed',
    'description' => 'Renamed feature',
    'category' => 'Test',
    'module' => 'Registry',
    'version' => '1.0.1',
]);
$second = $pdo->query("SELECT id, name FROM tb_feature_registry WHERE code = " . $pdo->quote($tempCode))->fetch(PDO::FETCH_ASSOC);
$assert('rename keeps same row identity', $first && $second && (int) $first['id'] === (int) $second['id']);
$assert('rename updates label', $second && $second['name'] === 'Registry Test Feature Renamed');
$assert('invalid code rejected', !simad_feature_registry_register($pdo, ['code' => 'Bad Code!', 'name' => 'Invalid']));

$payload = simad_feature_manifest_payload($pdo);
$payloadCodes = array_column($payload['features'], 'code');
$assert('manifest payload includes registered code', in_array($tempCode, $payloadCodes, true));
$assert('manifest payload has app version', isset($payload['app_version']));
$assert('manifest payload has grouped categories', !empty($payload['groups']) && isset($payload['groups'][0]['name'], $payload['groups'][0]['feature_count']));
$payloadFeature = current(array_filter($payload['features'], static fn(array $feature): bool => $feature['code'] === $tempCode));
$assert('manifest feature exposes category, group, and module', $payloadFeature && !empty($payloadFeature['category']) && !empty($payloadFeature['group']) && !empty($payloadFeature['module']));

$pdo->prepare('DELETE FROM tb_feature_registry WHERE code = ?')->execute([$tempCode]);
$assert('test feature cleaned up', $pdo->query("SELECT COUNT(*) FROM tb_feature_registry WHERE code = " . $pdo->quote($tempCode))->fetchColumn() == 0);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
