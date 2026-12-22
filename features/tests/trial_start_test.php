<?php
/**
 * CLI tests for trial countdown start on hosting (not installer/localhost).
 * Run: php features/tests/trial_start_test.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'simad_trial_test_' . getmypid() . '_' . bin2hex(random_bytes(4));
@mkdir($tempDir, 0775, true);
$cacheFile = $tempDir . DIRECTORY_SEPARATOR . 'feature_config.json';

putenv('SIMAD_FEATURE_CACHE_FILE=' . $cacheFile);
putenv('SIMAD_FEATURE_TRIAL_DAYS=30');

require_once dirname(__DIR__) . '/gate.php';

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

$newSentinel = $tempDir . DIRECTORY_SEPARATOR . 'hosting_trial_started_at';
$legacySentinel = $tempDir . DIRECTORY_SEPARATOR . 'feature_trial_started_at';
$oldTimestamp = time() - (90 * 86400);
file_put_contents($legacySentinel, (string) $oldTimestamp);

echo "Trial start: localhost does not start countdown\n";
$_SERVER['HTTP_HOST'] = 'localhost:8080';
simad_feature_cache_state(true);
$assert('localhost returns no trial start', simad_feature_trial_started_at() === null);
$assert('localhost does not create hosting sentinel', !is_file($newSentinel));

echo "Trial start: first hosted request starts countdown\n";
$_SERVER['HTTP_HOST'] = 'sekolah.example.id';
$before = time();
$started = simad_feature_trial_started_at();
$after = time();
$assert('hosted request returns timestamp', is_int($started) && $started >= $before - 2 && $started <= $after + 2);
$assert('hosted timestamp ignores legacy installer sentinel', is_int($started) && $started > $oldTimestamp);
$assert('hosted sentinel file created', is_file($newSentinel));
$assert('hosted sentinel matches returned timestamp', trim((string) @file_get_contents($newSentinel)) === (string) $started);
$assert('legacy installer sentinel unchanged', trim((string) @file_get_contents($legacySentinel)) === (string) $oldTimestamp);

echo "Trial start: repeated hosted request keeps same start\n";
$again = simad_feature_trial_started_at();
$assert('subsequent request returns same timestamp', $again === $started);

echo "Trial start: localhost still returns null after hosted marker exists\n";
$_SERVER['HTTP_HOST'] = '127.0.0.1';
$assert('localhost returns null even with sentinel present', simad_feature_trial_started_at() === null);

foreach ([$newSentinel, $legacySentinel, $cacheFile] as $file) {
    if (is_file($file)) {
        @unlink($file);
    }
}
@rmdir($tempDir);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
