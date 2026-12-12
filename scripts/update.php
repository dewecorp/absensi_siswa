<?php
/**
 * CLI update helper for SIMAD.
 *
 * Usage:
 *   php scripts/update.php check
 *   php scripts/update.php apply
 *   php scripts/update.php rollback [--db=PATH]
 *   php scripts/update.php history
 *
 * The CLI uses the same signed client as the admin Update Center. Install only
 * releases whose Ed25519 signature verifies against config/signing_public_keys.php.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Script ini hanya untuk CLI.\n");
    exit(1);
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../features/update_client.php';

$command = $argv[1] ?? 'check';
$options = [];
foreach (array_slice($argv, 2) as $arg) {
    if (preg_match('/^--([A-Za-z0-9_-]+)=(.*)$/', $arg, $m)) {
        $options[$m[1]] = $m[2];
    }
}

function cli_out(string $message): void
{
    fwrite(STDOUT, $message . PHP_EOL);
}

function cli_json(array $data): void
{
    fwrite(STDOUT, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL);
}

if (!simad_feature_credentials_configured()) {
    cli_out('Kredensial instalasi belum diisi (SIMAD_FEATURE_SUPERADMIN / INSTALLATION_ID / API_SECRET).');
    exit(2);
}

switch ($command) {
    case 'check':
        $check = simad_update_check($pdo);
        cli_json($check);
        exit(!empty($check['ok']) ? 0 : 1);

    case 'apply':
        $check = simad_update_check($pdo);
        if (empty($check['ok']) || empty($check['release'])) {
            cli_json($check);
            exit(1);
        }
        if (empty($check['release']['signature_verified'])) {
            cli_out('Tanda tangan rilis tidak valid. Pemasangan dibatalkan.');
            exit(3);
        }
        cli_out('Memasang v' . $check['release']['version'] . ' ...');
        $result = simad_update_apply($pdo, $check['release']);
        cli_json($result);
        exit(!empty($result['ok']) ? 0 : 1);

    case 'rollback':
        $result = simad_update_rollback(
            $pdo,
            (string) ($options['file'] ?? ''),
            (string) ($options['db'] ?? ''),
            isset($options['release_id']) ? (int) $options['release_id'] : null,
            (string) ($options['version'] ?? simad_update_version()),
            'Rollback manual via CLI.'
        );
        cli_json($result);
        exit(!empty($result['ok']) ? 0 : 1);

    case 'history':
        cli_json(simad_update_history($pdo, 50));
        exit(0);

    default:
        cli_out('Perintah tidak dikenal. Gunakan: check | apply | rollback | history');
        exit(1);
}
