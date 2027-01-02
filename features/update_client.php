<?php
/**
 * SIMAD online update client.
 *
 * Pull-based, signed and rollback-safe. The client verifies the update
 * entitlement/policy from Superadmin, verifies the Ed25519 signature and
 * SHA-256 checksum, backs up files and database, enters maintenance mode,
 * runs migrations, performs a health check, and can roll back.
 *
 * Customer data (database rows, uploads, config, sessions) is never deleted.
 */

require_once __DIR__ . '/../config/feature_client.php';
require_once __DIR__ . '/client.php';

if (!function_exists('simad_update_root')) {
    function simad_update_root(): string
    {
        return dirname(__DIR__);
    }
}

if (!function_exists('simad_update_version')) {
    function simad_update_version(): string
    {
        $file = simad_update_root() . '/version.txt';
        return is_file($file) ? trim((string) file_get_contents($file)) : '0.0.0';
    }
}

if (!function_exists('simad_update_dirs')) {
    function simad_update_dirs(): array
    {
        $root = simad_update_root();
        return [
            'work' => $root . '/cache/updates',
            'backup' => $root . '/backups/updates',
            'maintenance' => $root . '/cache/maintenance.flag',
            'public_keys' => $root . '/config/signing_public_keys.php',
        ];
    }
}

if (!function_exists('simad_update_ensure_dirs')) {
    function simad_update_ensure_dirs(): void
    {
        foreach (['work', 'backup'] as $key) {
            $dir = simad_update_dirs()[$key];
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
    }
}

if (!function_exists('simad_update_public_keys')) {
    function simad_update_public_keys(): array
    {
        $file = simad_update_dirs()['public_keys'];
        $keys = is_file($file) ? include $file : [];
        return is_array($keys) ? $keys : [];
    }
}

if (!function_exists('simad_update_verify_checksum_signature')) {
    function simad_update_verify_checksum_signature(string $checksum, string $signature, ?string $keyId = null, ?string $publicKeyOverride = null): bool
    {
        if ($checksum === '' || $signature === '') {
            return false;
        }
        $keys = simad_update_public_keys();
        $keyId = $keyId ?: 'simad-release-v1';
        // Key release dapat dikenali otomatis setelah aktivasi lisensi.
        // Pakai hanya key yang diterima server-side dari Superadmin.
        if (($publicKeyOverride === null || trim($publicKeyOverride) === '') && $keyId === 'simad-release-v1') {
            $localStore = dirname(__DIR__) . '/features/license_store.php';
            if (is_file($localStore)) {
                require_once $localStore;
                if (function_exists('simad_license_local_read')) {
                    $stored = simad_license_local_read();
                    $publicKeyOverride = trim((string) ($stored['release_signing_public_key'] ?? '')) ?: null;
                }
            }
        }
        $hasOverride = $publicKeyOverride !== null && trim($publicKeyOverride) !== '';
        if (!$hasOverride && empty($keys[$keyId])) {
            return false;
        }
        // Header/database dapat membawa whitespace atau URL-encoding dari hosting.
        $decodeBase64 = static function (string $value): string|false {
            $value = trim(rawurldecode($value));
            $value = preg_replace('/\s+/', '', $value) ?? $value;
            $padding = strlen($value) % 4;
            if ($padding !== 0) {
                $value .= str_repeat('=', 4 - $padding);
            }
            return base64_decode($value, true);
        };
        $public = $decodeBase64($hasOverride ? $publicKeyOverride : (string) $keys[$keyId]);
        $sig = $decodeBase64($signature);
        if ($public === false || $sig === false || strlen($public) !== 32 || strlen($sig) !== 64) {
            return false;
        }

        if (function_exists('sodium_crypto_sign_verify_detached')) {
            try {
                return sodium_crypto_sign_verify_detached($sig, strtolower(trim($checksum)), $public);
            } catch (Throwable $e) {
                // Lanjut fallback OpenSSL.
            }
        }

        // Fallback hosting tanpa ext-sodium: verifikasi Ed25519 via OpenSSL.
        if (function_exists('openssl_verify') && function_exists('openssl_pkey_get_public')) {
            $spki = hex2bin('302a300506032b6570032100') . $public;
            $pem = "-----BEGIN PUBLIC KEY-----\n"
                . chunk_split(base64_encode($spki), 64, "\n")
                . "-----END PUBLIC KEY-----\n";
            $key = @openssl_pkey_get_public($pem);
            if ($key !== false) {
                $result = @openssl_verify($checksum, $sig, $key, 0);
                if ($result === 1) {
                    return true;
                }
                if ($result === 0) {
                    return false; // signature memang tidak cocok
                }
                // result -1: OpenSSL build tidak mendukung Ed25519
            }
        }

        // Tanpa verifier Ed25519 lokal (sodium off, OpenSSL tidak support Ed25519),
        // tanda tangan tidak dapat diverifikasi sehingga pemasangan wajib ditolak.
        return false;
    }
}

if (!function_exists('simad_update_history_schema')) {
    function simad_update_history_schema(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS simad_update_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            release_id INT UNSIGNED NULL,
            version VARCHAR(30) NULL,
            from_version VARCHAR(30) NULL,
            action VARCHAR(30) NOT NULL,
            status VARCHAR(30) NOT NULL,
            signature_verified TINYINT(1) NOT NULL DEFAULT 0,
            checksum_verified TINYINT(1) NOT NULL DEFAULT 0,
            backup_path VARCHAR(255) NULL,
            backup_db_path VARCHAR(255) NULL,
            health_status VARCHAR(30) NULL,
            message TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_simad_update_history_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }
}

if (!function_exists('simad_update_record')) {
    function simad_update_record(PDO $pdo, array $row): int
    {
        simad_update_history_schema($pdo);
        $stmt = $pdo->prepare('INSERT INTO simad_update_history (release_id, version, from_version, action, status, signature_verified, checksum_verified, backup_path, backup_db_path, health_status, message, created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)');
        $stmt->execute([
            $row['release_id'] ?? null,
            $row['version'] ?? null,
            $row['from_version'] ?? simad_update_version(),
            $row['action'] ?? 'update',
            $row['status'] ?? 'unknown',
            !empty($row['signature_verified']) ? 1 : 0,
            !empty($row['checksum_verified']) ? 1 : 0,
            $row['backup_path'] ?? null,
            $row['backup_db_path'] ?? null,
            $row['health_status'] ?? null,
            $row['message'] ?? null,
            date('Y-m-d H:i:s'),
        ]);
        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('simad_update_history')) {
    function simad_update_history(PDO $pdo, int $limit = 30): array
    {
        simad_update_history_schema($pdo);
        return $pdo->query('SELECT * FROM simad_update_history ORDER BY id DESC LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('simad_update_api')) {
    function simad_update_api(PDO $pdo, string $method, string $path, array $payload = []): array
    {
        $config = simad_feature_client_config();
        if (!simad_feature_credentials_configured()) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        $body = $method === 'GET' ? '' : (json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        $url = $config['superadmin_base'] . $path;
        $response = simad_feature_http_json($method, $url, $body, simad_feature_request_headers($body, $method));
        if ($response['error'] !== null) {
            return ['ok' => false, 'error' => $response['error']];
        }
        if (!simad_feature_verify_response($response['body'], $response['headers'])) {
            return ['ok' => false, 'error' => 'response_signature_invalid', 'status' => $response['status']];
        }
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'error' => 'payload_invalid', 'status' => $response['status']];
        }
        if ($response['status'] < 200 || $response['status'] >= 300 || empty($decoded['success'])) {
            return ['ok' => false, 'error' => $decoded['code'] ?? ('http_' . $response['status']), 'message' => $decoded['message'] ?? '', 'status' => $response['status']];
        }
        return ['ok' => true, 'data' => $decoded['data'] ?? null, 'message' => $decoded['message'] ?? '', 'policy' => $decoded['policy'] ?? null];
    }
}

if (!function_exists('simad_update_check')) {
    function simad_update_check(PDO $pdo): array
    {
        $result = simad_update_api($pdo, 'GET', '/api/v1/release/latest');
        if (!$result['ok']) {
            return $result;
        }
        $release = $result['data'];
        if (!$release) {
            return ['ok' => true, 'release' => null, 'message' => $result['message'] ?: 'Belum ada rilis yang diizinkan.', 'policy' => $result['policy']];
        }
        // Jangan pernah menawarkan/memasang rilis yang lebih lama dari versi
        // terpasang. Deployment lama yang masih pending di Superadmin bisa
        // menunjuk rilis usang dan akan menimpa kode yang lebih baru.
        $currentVersion = simad_update_version();
        $candidateVersion = trim((string) ($release['version'] ?? ''));
        if ($currentVersion !== '' && $candidateVersion !== '') {
            if (ctype_digit($currentVersion) && ctype_digit($candidateVersion)) {
                $cmp = strlen($currentVersion) <=> strlen($candidateVersion);
                if ($cmp === 0) {
                    $cmp = strcmp($currentVersion, $candidateVersion) <=> 0;
                }
            } else {
                $cmp = version_compare($currentVersion, $candidateVersion);
            }
            if ($cmp >= 0) {
                return [
                    'ok' => true,
                    'release' => null,
                    'message' => 'Aplikasi sudah memakai versi terbaru (' . $currentVersion . ').',
                    'policy' => $result['policy'],
                ];
            }
        }
        // Tanda tangan paket melekat pada release_files dan menandatangani checksum ZIP.
        // Pakai signature file lebih dulu; signature level rilis hanya fallback untuk data lama.
        $file = is_array($release['file'] ?? null) ? $release['file'] : [];
        $remotePublicKey = trim((string) ($release['signing_public_key'] ?? ''));
        $checksum = strtolower(trim((string) ($file['checksum_sha256'] ?? '')));
        $candidates = [
            ['source' => 'file', 'signature' => trim((string) ($file['signature'] ?? '')), 'key_id' => trim((string) ($file['signing_key_id'] ?? ''))],
            ['source' => 'release', 'signature' => trim((string) ($release['signature'] ?? '')), 'key_id' => trim((string) ($release['signing_key_id'] ?? ''))],
        ];
        $verified = null;
        foreach ($candidates as $candidate) {
            $candidateKey = $candidate['key_id'] !== '' ? $candidate['key_id'] : 'simad-release-v1';
            if (simad_update_verify_checksum_signature($checksum, $candidate['signature'], $candidateKey, $remotePublicKey)) {
                $verified = ['source' => $candidate['source'], 'signature' => $candidate['signature'], 'key_id' => $candidateKey];
                break;
            }
        }
        $release['signature_verified'] = $verified !== null;
        $release['signature_source'] = $verified['source'] ?? null;
        $release['signature_error'] = $release['signature_verified'] ? null : 'checksum_signature_mismatch';
        $release['signature_key_id'] = $verified['key_id'] ?? null;
        return ['ok' => true, 'release' => $release, 'policy' => $result['policy'], 'message' => $result['message']];
    }
}

if (!function_exists('simad_update_http_download')) {
    function simad_update_http_download(string $path, string $destination, array &$headers = []): array
    {
        $config = simad_feature_client_config();
        $url = $config['superadmin_base'] . $path;
        $body = '';
        $requestHeaders = simad_feature_request_headers($body, 'GET');
        $headerLines = [];
        foreach ($requestHeaders as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        if (function_exists('curl_init')) {
            $headers = [];
            $fh = fopen($destination, 'wb');
            if ($fh === false) return ['ok' => false, 'error' => 'destination_unwritable'];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FILE => $fh,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_TIMEOUT => max(60, $config['timeout'] * 4),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => $config['verify_ssl'],
                CURLOPT_SSL_VERIFYHOST => $config['verify_ssl'] ? 2 : 0,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                    $pos = strpos($line, ':');
                    if ($pos !== false) $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                    return strlen($line);
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = $ok === false ? (curl_error($ch) ?: 'download_failed') : null;
            fclose($fh);
            if ($error !== null) return ['ok' => false, 'error' => $error];
            if ($status < 200 || $status >= 300) return ['ok' => false, 'error' => 'http_' . $status];
            return ['ok' => true, 'headers' => $headers, 'status' => $status];
        }
        $context = stream_context_create(['http' => [
            'method' => 'GET',
            'header' => implode("\r\n", $headerLines),
            'timeout' => max(60, $config['timeout'] * 4),
            'ignore_errors' => true,
        ], 'ssl' => [
            'verify_peer' => $config['verify_ssl'],
            'verify_peer_name' => $config['verify_ssl'],
        ]]);
        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) return ['ok' => false, 'error' => 'download_failed'];
        $out = fopen($destination, 'wb');
        stream_copy_to_stream($in, $out);
        fclose($in);
        fclose($out);
        foreach ($http_response_header ?? [] as $line) {
            $pos = strpos($line, ':');
            if ($pos !== false) $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }
        return ['ok' => true, 'headers' => $headers, 'status' => 200];
    }
}

if (!function_exists('simad_update_download')) {
    function simad_update_download(PDO $pdo, array $release): array
    {
        $file = $release['file'] ?? null;
        if (!$file || empty($file['download_path'])) {
            return ['ok' => false, 'error' => 'release_file_missing'];
        }
        simad_update_ensure_dirs();
        $path = simad_update_dirs()['work'] . '/release-' . preg_replace('/[^0-9A-Za-z._-]/', '_', (string) $release['version']) . '.zip';
        @unlink($path);
        $headers = [];
        $download = simad_update_http_download((string) $file['download_path'], $path, $headers);
        if (!$download['ok']) {
            simad_update_record($pdo, ['release_id' => $release['release_id'] ?? null, 'version' => $release['version'] ?? null, 'action' => 'download', 'status' => 'failed', 'message' => $download['error']]);
            return $download;
        }
        $checksum = hash_file('sha256', $path) ?: '';
        $expected = (string) ($file['checksum_sha256'] ?? '');
        if (!hash_equals($expected, $checksum)) {
            @unlink($path);
            simad_update_record($pdo, ['release_id' => $release['release_id'] ?? null, 'version' => $release['version'] ?? null, 'action' => 'download', 'status' => 'failed', 'checksum_verified' => false, 'message' => 'checksum_mismatch']);
            return ['ok' => false, 'error' => 'checksum_mismatch'];
        }
        // Header download menjadi sumber utama; fallback ke signature file lalu release.
        $signature = trim((string) ($headers['x-signature'] ?? ($file['signature'] ?? ($release['signature'] ?? ''))));
        $keyId = trim((string) ($headers['x-signing-key-id'] ?? ($file['signing_key_id'] ?? ($release['signing_key_id'] ?? 'simad-release-v1'))));
        $downloadSignatureValid = simad_update_verify_checksum_signature($checksum, $signature, $keyId, $release['signing_public_key'] ?? null);
        if (!$downloadSignatureValid) {
            // Sebagian proxy menghapus header X-Signature. Coba signature metadata file/release.
            $fallbacks = [
                [(string) ($file['signature'] ?? ''), (string) ($file['signing_key_id'] ?? 'simad-release-v1')],
                [(string) ($release['signature'] ?? ''), (string) ($release['signing_key_id'] ?? 'simad-release-v1')],
            ];
            foreach ($fallbacks as [$fallbackSignature, $fallbackKey]) {
                $fallbackKey = trim($fallbackKey) ?: 'simad-release-v1';
                if (simad_update_verify_checksum_signature($checksum, trim($fallbackSignature), $fallbackKey, $release['signing_public_key'] ?? null)) {
                    $signature = trim($fallbackSignature);
                    $keyId = $fallbackKey;
                    $downloadSignatureValid = true;
                    break;
                }
            }
        }
        if (!$downloadSignatureValid) {
            @unlink($path);
            simad_update_record($pdo, ['release_id' => $release['release_id'] ?? null, 'version' => $release['version'] ?? null, 'action' => 'download', 'status' => 'failed', 'checksum_verified' => true, 'signature_verified' => false, 'message' => 'signature_invalid']);
            return ['ok' => false, 'error' => 'signature_invalid'];
        }
        simad_update_record($pdo, ['release_id' => $release['release_id'] ?? null, 'version' => $release['version'] ?? null, 'action' => 'download', 'status' => 'verified', 'checksum_verified' => true, 'signature_verified' => true]);
        return ['ok' => true, 'path' => $path, 'checksum' => $checksum, 'signature' => $signature, 'key_id' => $keyId];
    }
}

if (!function_exists('simad_update_is_protected_path')) {
    function simad_update_is_protected_path(string $relative, bool $restoring = false): bool
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if ($relative === '') {
            return true;
        }
        $top = explode('/', $relative)[0];
        $protectedTop = [
            'uploads', 'cache', 'backups', 'sessions', 'vendor', 'node_modules',
            '.git', '.agents', 'Temp', 'tests', 'logs', 'storage',
        ];
        if (in_array($top, $protectedTop, true)) {
            return true;
        }
        if (str_starts_with($relative, 'assets/uploads/')) {
            return true;
        }
        $protectedFiles = [
            '.env',
            'config/database.php',
            'config/runtime_settings.php',
            'config/feature_client.php',
            'config/signing_public_keys.php',
            'config/.htaccess',
            'features/license_store.php',
            'cache/license_local.json',
        ];
        if (!$restoring) {
            $protectedFiles[] = 'version.txt';
        }
        return in_array($relative, $protectedFiles, true);
    }
}

if (!function_exists('simad_update_zip_root_prefix')) {
    function simad_update_zip_root_prefix(ZipArchive $zip): string
    {
        $tops = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            $pos = strpos($name, '/');
            if ($pos === false) {
                return '';
            }
            $top = substr($name, 0, $pos);
            if ($top === '') {
                return '';
            }
            $tops[$top] = true;
            if (count($tops) > 1) {
                return '';
            }
        }
        return count($tops) === 1 ? array_key_first($tops) . '/' : '';
    }
}

if (!function_exists('simad_update_zip_is_legacy_updater')) {
    function simad_update_zip_is_legacy_updater(ZipArchive $zip, string $prefix): bool
    {
        $needle = $prefix . 'admin/perbarui_aplikasi.php';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if ($name !== $needle) {
                continue;
            }
            $stream = @$zip->getStream((string) $zip->getNameIndex($i));
            if (!$stream) {
                return true;
            }
            $content = stream_get_contents($stream, 60000);
            fclose($stream);
            if (!is_string($content)) {
                return true;
            }
            // Endpoint modern selalu memuat client update bertanda tangan.
            return strpos($content, 'features/update_client.php') === false
                && strpos($content, 'simad_update_check') === false;
        }
        return true;
    }
}

if (!function_exists('simad_update_zip_plan')) {
    function simad_update_zip_plan(ZipArchive $zip, string $root): array
    {
        $prefix = simad_update_zip_root_prefix($zip);
        $root = rtrim($root, '/\\');
        $legacyUpdater = simad_update_zip_is_legacy_updater($zip, $prefix);
        $updaterCritical = [
            'admin/perbarui_aplikasi.php',
            'config/functions.php',
            'templates/header.php',
            'features/update_client.php',
            'features/license.php',
        ];
        $changes = [];
        $migrations = [];
        $skipped = 0;
        $unchanged = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $rawName = (string) $zip->getNameIndex($i);
            $name = str_replace('\\', '/', $rawName);
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            if (strpos($name, '..') !== false || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) {
                return ['ok' => false, 'error' => 'unsafe_archive_path'];
            }
            $relative = ($prefix !== '' && str_starts_with($name, $prefix)) ? substr($name, strlen($prefix)) : $name;
            $relative = ltrim($relative, '/');
            if ($relative === '') {
                continue;
            }
            if (simad_update_is_protected_path($relative)) {
                $skipped++;
                continue;
            }
            // Rilis lama (sebelum client bertanda tangan) tidak boleh menimpa
            // endpoint/header/fungsi updater yang sudah diperbaiki.
            if ($legacyUpdater && in_array($relative, $updaterCritical, true)) {
                $skipped++;
                continue;
            }
            if (preg_match('#^(database/migrations|migrations)/[^/]+\.sql$#', $relative)) {
                $migrations[] = ['index' => $i, 'name' => $rawName, 'relative' => $relative];
            }
            $stat = $zip->statIndex($i);
            if (!is_array($stat)) {
                continue;
            }
            $target = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $changed = true;
            if (is_file($target)) {
                $localSize = @filesize($target);
                $entrySize = (int) ($stat['size'] ?? -1);
                if ($localSize !== false && $localSize === $entrySize) {
                    $localCrcHex = @hash_file('crc32b', $target);
                    $entryCrc = (int) ($stat['crc'] ?? -1);
                    if ($entryCrc < 0) {
                        $entryCrc += 4294967296;
                    }
                    if ($localCrcHex !== false && $entryCrc === (int) hexdec($localCrcHex)) {
                        $changed = false;
                    }
                }
            }
            if ($changed) {
                $changes[] = [
                    'index' => $i,
                    'name' => $rawName,
                    'relative' => $relative,
                    'target' => $target,
                    'size' => (int) ($stat['size'] ?? 0),
                ];
            } else {
                $unchanged++;
            }
        }
        return [
            'ok' => true,
            'prefix' => $prefix,
            'changes' => $changes,
            'migrations' => $migrations,
            'unchanged' => $unchanged,
            'skipped' => $skipped,
        ];
    }
}

if (!function_exists('simad_update_backup_changed_files')) {
    function simad_update_backup_changed_files(array $changes): array
    {
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'error' => 'zip_extension_missing'];
        }
        simad_update_ensure_dirs();
        $root = simad_update_root();
        $target = simad_update_dirs()['backup'] . '/files-' . date('Ymd-His') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return ['ok' => false, 'error' => 'backup_open_failed'];
        }
        $count = 0;
        $seen = [];
        foreach ($changes as $change) {
            $relative = (string) ($change['relative'] ?? '');
            if ($relative === '' || isset($seen[$relative])) {
                continue;
            }
            $absolute = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if (is_file($absolute)) {
                $zip->addFile($absolute, $relative);
                $seen[$relative] = true;
                $count++;
            }
        }
        // Simpan version.txt agar rollback mengembalikan versi lama juga.
        $versionFile = $root . DIRECTORY_SEPARATOR . 'version.txt';
        if (is_file($versionFile) && !isset($seen['version.txt'])) {
            $zip->addFile($versionFile, 'version.txt');
        }
        $zip->close();
        return ['ok' => true, 'path' => $target, 'files' => $count];
    }
}

if (!function_exists('simad_update_copy_from_zip')) {
    function simad_update_copy_from_zip(ZipArchive $zip, array $changes, bool $restoring = false): array
    {
        $copied = 0;
        foreach ($changes as $change) {
            $relative = (string) ($change['relative'] ?? '');
            $target = (string) ($change['target'] ?? '');
            $name = (string) ($change['name'] ?? '');
            if ($relative === '' || $target === '' || (!$restoring && simad_update_is_protected_path($relative))) {
                continue;
            }
            $dir = dirname($target);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                return ['ok' => false, 'error' => 'mkdir_failed', 'path' => $relative];
            }
            $in = $zip->getStream($name);
            if (!$in) {
                return ['ok' => false, 'error' => 'zip_stream_failed', 'path' => $relative];
            }
            $tmp = $target . '.simad-new-' . bin2hex(random_bytes(4));
            $out = @fopen($tmp, 'wb');
            if (!$out) {
                fclose($in);
                return ['ok' => false, 'error' => 'temp_open_failed', 'path' => $relative];
            }
            $bytes = stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            if ($bytes === false) {
                @unlink($tmp);
                return ['ok' => false, 'error' => 'copy_failed', 'path' => $relative];
            }
            if (!@rename($tmp, $target)) {
                if (!@copy($tmp, $target)) {
                    @unlink($tmp);
                    return ['ok' => false, 'error' => 'copy_failed', 'path' => $relative];
                }
                @unlink($tmp);
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($target, true);
            }
            $copied++;
        }
        return ['ok' => true, 'copied' => $copied];
    }
}

if (!function_exists('simad_update_backup_files')) {
    function simad_update_backup_files(): array
    {
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'error' => 'zip_extension_missing'];
        }
        simad_update_ensure_dirs();
        $root = simad_update_root();
        $target = simad_update_dirs()['backup'] . '/files-' . date('Ymd-His') . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return ['ok' => false, 'error' => 'backup_open_failed'];
        }
        $skipPrefixes = ['.git', '.agents', 'vendor', 'node_modules', 'cache/updates', 'backups/updates', 'storage', 'Temp'];
        $rootNormalized = str_replace('\\', '/', $root);
        // Pangkas folder besar (uploads/cache/backups/sessions) SEBELUM ditelusuri.
        // RecursiveDirectoryIterator biasa tetap menelusuri semua file upload sehingga
        // update di hosting bisa timeout/memory habis.
        $directory = new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator($directory, static function (SplFileInfo $current) use ($rootNormalized, $skipPrefixes): bool {
            if (!$current->isDir()) {
                return true;
            }
            $absolute = str_replace('\\', '/', $current->getPathname());
            $relative = ltrim(substr($absolute, strlen($rootNormalized)), '/');
            if ($relative === '') {
                return true;
            }
            foreach ($skipPrefixes as $prefix) {
                if ($relative === $prefix || str_starts_with($relative, $prefix . '/')) {
                    return false;
                }
            }
            return preg_match('#^(cache|logs|sessions|uploads|backups)(/|$)#', $relative) !== 1;
        });
        $iterator = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY);
        $count = 0;
        foreach ($iterator as $file) {
            if (!$file->isFile()) continue;
            $absolute = str_replace('\\', '/', $file->getPathname());
            $relative = ltrim(substr($absolute, strlen(str_replace('\\', '/', $root))), '/');
            $skip = false;
            foreach ($skipPrefixes as $prefix) {
                if ($relative === $prefix || strpos($relative, $prefix . '/') === 0) { $skip = true; break; }
            }
            if ($skip) continue;
            if (preg_match('#^(cache|logs|sessions|uploads|backups)/#', $relative)) continue;
            if (in_array($relative, ['.env'], true)) continue;
            if (preg_match('#^config/(database|feature_client|signing_public_keys)\.php$#', $relative)) continue;
            $zip->addFile($file->getPathname(), $relative);
            $count++;
        }
        $zip->close();
        return ['ok' => true, 'path' => $target, 'files' => $count];
    }
}

if (!function_exists('simad_update_backup_database')) {
    function simad_update_backup_database(PDO $pdo): array
    {
        simad_update_ensure_dirs();
        $target = simad_update_dirs()['backup'] . '/db-' . date('Ymd-His') . '.sql';
        $host = defined('DB_HOST') ? DB_HOST : 'localhost';
        $user = defined('DB_USER') ? DB_USER : '';
        $pass = defined('DB_PASS') ? DB_PASS : '';
        $name = defined('DB_NAME') ? DB_NAME : '';
        // Shared hosting sering menonaktifkan shell_exec/exec. Selalu punya jalur
        // backup PHP PDO yang tidak bergantung fungsi shell.
        $canExec = function_exists('shell_exec') && function_exists('exec');
        $mysqldump = '';
        if ($canExec) {
            $out = null;
            try {
                $out = @shell_exec('command -v mysqldump 2>/dev/null');
            } catch (Throwable $e) {
                $out = null;
            }
            $mysqldump = is_string($out) ? trim($out) : '';
            if ($mysqldump === '' && DIRECTORY_SEPARATOR === '\\') {
                try {
                    $out = @shell_exec('where mysqldump 2>NUL');
                } catch (Throwable $e) {
                    $out = null;
                }
                $mysqldump = is_string($out) ? trim($out) : '';
            }
            $mysqldump = $mysqldump !== '' ? (string) strtok($mysqldump, "\r\n") : '';
        }
        if ($mysqldump !== '') {
            try {
                $cmd = escapeshellarg($mysqldump) . ' --host=' . escapeshellarg($host) . ' --user=' . escapeshellarg($user);
                if ($pass !== '') $cmd .= ' --password=' . escapeshellarg($pass);
                $cmd .= ' --single-transaction --routines --skip-lock-tables ' . escapeshellarg($name) . ' > ' . escapeshellarg($target) . ' 2>&1';
                @exec($cmd, $output, $code);
                if (($code ?? 1) === 0 && is_file($target) && filesize($target) > 0) {
                    return ['ok' => true, 'path' => $target, 'tool' => 'mysqldump'];
                }
            } catch (Throwable $e) {
                // lanjut fallback PDO
            }
            @unlink($target);
        }
        // PHP fallback: schema + data. Slower, but works on shared hosting.
        $fh = fopen($target, 'wb');
        if ($fh === false) return ['ok' => false, 'error' => 'db_backup_open_failed'];
        fwrite($fh, "-- SIMAD database backup " . date('c') . "\nSET FOREIGN_KEY_CHECKS=0;\n");
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        // Query tidak boleh dibuffer penuh di memori PHP: tabel absensi/activity_log
        // bisa puluhan MB dan memicu fatal memory exhausted (HTTP 500 tanpa JSON).
        $bufferedBefore = null;
        // PHP 8.5 men-deprecate PDO::MYSQL_ATTR_*; penggantinya Pdo\Mysql::ATTR_*.
        $bufAttr = defined('Pdo\\Mysql::ATTR_USE_BUFFERED_QUERY')
            ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY
            : (defined('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY') ? \PDO::MYSQL_ATTR_USE_BUFFERED_QUERY : null);
        if ($bufAttr !== null) {
            try {
                $bufferedBefore = $pdo->getAttribute($bufAttr);
                $pdo->setAttribute($bufAttr, false);
            } catch (Throwable $e) {
                $bufferedBefore = null;
            }
        }
        try {
            foreach ($tables as $table) {
                $safeTable = str_replace('`', '', (string) $table);
                $create = $pdo->query('SHOW CREATE TABLE `' . $safeTable . '`')->fetch(PDO::FETCH_ASSOC);
                fwrite($fh, "\nDROP TABLE IF EXISTS `{$safeTable}`;\n" . ($create['Create Table'] ?? '') . ";\n");
                $rows = $pdo->query('SELECT * FROM `' . $safeTable . '`');
                while ($row = $rows->fetch(PDO::FETCH_ASSOC)) {
                    $columns = array_map(static fn ($c) => '`' . str_replace('`', '', $c) . '`', array_keys($row));
                    $values = array_map(static fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                    fwrite($fh, "INSERT INTO `{$safeTable}` (" . implode(',', $columns) . ') VALUES (' . implode(',', $values) . ");\n");
                }
                $rows->closeCursor();
            }
        } catch (Throwable $e) {
            fclose($fh);
            @unlink($target);
            if ($bufferedBefore !== null) {
                try { $pdo->setAttribute($bufAttr, $bufferedBefore); } catch (Throwable $ignore) {}
            }
            return ['ok' => false, 'error' => 'db_backup_failed', 'detail' => $e->getMessage()];
        }
        if ($bufferedBefore !== null) {
            try { $pdo->setAttribute($bufAttr, $bufferedBefore); } catch (Throwable $ignore) {}
        }
        fwrite($fh, "\nSET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return ['ok' => true, 'path' => $target, 'tool' => 'php'];
    }
}

if (!function_exists('simad_update_extract')) {
    function simad_update_extract(string $zipPath, string $destination): array
    {
        if (!class_exists('ZipArchive')) return ['ok' => false, 'error' => 'zip_extension_missing'];
        if (is_dir($destination)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($destination, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iterator as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($destination);
        }
        @mkdir($destination, 0775, true);
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) return ['ok' => false, 'error' => 'extract_open_failed'];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($name === '' || strpos($name, '..') !== false || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name)) {
                $zip->close();
                return ['ok' => false, 'error' => 'unsafe_archive_path'];
            }
        }
        if (!$zip->extractTo($destination)) {
            $zip->close();
            return ['ok' => false, 'error' => 'extract_failed'];
        }
        $zip->close();
        // If the archive has one top-level directory, treat it as release root.
        $entries = array_values(array_filter(scandir($destination) ?: [], static fn ($e) => $e !== '.' && $e !== '..'));
        if (count($entries) === 1 && is_dir($destination . '/' . $entries[0])) {
            return ['ok' => true, 'root' => $destination . '/' . $entries[0]];
        }
        return ['ok' => true, 'root' => $destination];
    }
}

if (!function_exists('simad_update_copy_files')) {
    function simad_update_copy_files(string $source, string $destination, bool $restoring = false): array
    {
        $copied = 0;
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $item) {
            $relative = ltrim(str_replace('\\', '/', substr($item->getPathname(), strlen($source))), '/');
            if (simad_update_is_protected_path($relative, $restoring)) continue;
            $target = rtrim($destination, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            if ($item->isDir()) {
                if (!is_dir($target) && !@mkdir($target, 0775, true) && !is_dir($target)) {
                    return ['ok' => false, 'error' => 'mkdir_failed', 'path' => $relative];
                }
                continue;
            }
            $dir = dirname($target);
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            $tmp = $target . '.simad-restore-' . bin2hex(random_bytes(4));
            if (!@copy($item->getPathname(), $tmp) || !@rename($tmp, $target)) {
                @unlink($tmp);
                return ['ok' => false, 'error' => 'copy_failed', 'path' => $relative];
            }
            if (function_exists('opcache_invalidate')) {
                @opcache_invalidate($target, true);
            }
            $copied++;
        }
        return ['ok' => true, 'copied' => $copied];
    }
}

if (!function_exists('simad_update_extract_migrations')) {
    function simad_update_extract_migrations(ZipArchive $zip, array $migrations, string $stage): array
    {
        if (!$migrations) {
            return ['ok' => true, 'root' => $stage];
        }
        foreach ($migrations as $migration) {
            $relative = ltrim((string) ($migration['relative'] ?? ''), '/');
            if ($relative === '' || strpos($relative, '..') !== false) {
                return ['ok' => false, 'error' => 'unsafe_archive_path'];
            }
            $target = rtrim($stage, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $dir = dirname($target);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                return ['ok' => false, 'error' => 'mkdir_failed', 'path' => $relative];
            }
            $in = $zip->getStream((string) $migration['name']);
            if (!$in) {
                return ['ok' => false, 'error' => 'zip_stream_failed', 'path' => $relative];
            }
            $out = @fopen($target, 'wb');
            if (!$out) {
                fclose($in);
                return ['ok' => false, 'error' => 'temp_open_failed', 'path' => $relative];
            }
            $bytes = stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            if ($bytes === false) {
                return ['ok' => false, 'error' => 'extract_failed', 'path' => $relative];
            }
        }
        return ['ok' => true, 'root' => rtrim($stage, '/\\')];
    }
}

if (!function_exists('simad_update_run_migrations')) {
    function simad_update_run_migrations(PDO $pdo, string $source): array
    {
        $dirs = [$source . '/database/migrations', $source . '/migrations'];
        $dir = null;
        foreach ($dirs as $candidate) {
            if (is_dir($candidate)) { $dir = $candidate; break; }
        }
        if ($dir === null) return ['ok' => true, 'applied' => 0, 'message' => 'Tidak ada migrasi pada paket.'];
        $pdo->exec('CREATE TABLE IF NOT EXISTS simad_schema_migrations (migration VARCHAR(191) NOT NULL PRIMARY KEY, applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $appliedRows = $pdo->query('SELECT migration FROM simad_schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        $files = glob($dir . '/*.sql') ?: [];
        sort($files);
        $applied = 0;
        foreach ($files as $file) {
            $name = basename($file);
            if (in_array($name, $appliedRows, true)) continue;
            $sql = (string) file_get_contents($file);
            $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?: $sql;
            $statements = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if ($statement === '') continue;
                try {
                    $pdo->exec($statement);
                } catch (Throwable $e) {
                    return ['ok' => false, 'error' => 'migration_failed', 'migration' => $name, 'message' => $e->getMessage()];
                }
            }
            $stmt = $pdo->prepare('INSERT INTO simad_schema_migrations (migration, applied_at) VALUES (?, ?)');
            $stmt->execute([$name, date('Y-m-d H:i:s')]);
            $applied++;
        }
        return ['ok' => true, 'applied' => $applied];
    }
}

if (!function_exists('simad_update_maintenance')) {
    function simad_update_maintenance(bool $enable, string $message = ''): void
    {
        $file = simad_update_dirs()['maintenance'];
        if ($enable) {
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, json_encode(['enabled_at' => date('c'), 'message' => $message ?: 'Pemeliharaan sistem. Coba lagi beberapa menit lagi.'], JSON_UNESCAPED_UNICODE));
        } else {
            @unlink($file);
        }
    }
}

if (!function_exists('simad_update_health_check')) {
    function simad_update_health_check(PDO $pdo): array
    {
        try {
            $pdo->query('SELECT 1')->fetchColumn();
        } catch (Throwable $e) {
            return ['ok' => false, 'status' => 'db_unhealthy', 'message' => $e->getMessage()];
        }
        $required = ['config/database.php', 'config/functions.php', 'index.php', 'login.php'];
        foreach ($required as $relative) {
            if (!is_file(simad_update_root() . '/' . $relative)) {
                return ['ok' => false, 'status' => 'file_missing', 'message' => $relative];
            }
        }
        if (!is_readable(simad_update_root() . '/version.txt')) {
            return ['ok' => false, 'status' => 'version_missing', 'message' => 'version.txt tidak dapat dibaca'];
        }
        return ['ok' => true, 'status' => 'ok'];
    }
}

if (!function_exists('simad_update_apply')) {
    function simad_update_apply(PDO $pdo, array $release): array
    {
        $fromVersion = simad_update_version();
        $releaseId = $release['release_id'] ?? null;
        $toVersion = (string) ($release['version'] ?? '');
        if ($toVersion !== '' && $fromVersion !== '') {
            if (ctype_digit($fromVersion) && ctype_digit($toVersion)) {
                $cmp = strlen($fromVersion) <=> strlen($toVersion);
                if ($cmp === 0) {
                    $cmp = strcmp($fromVersion, $toVersion) <=> 0;
                }
            } else {
                $cmp = version_compare($fromVersion, $toVersion);
            }
            if ($cmp >= 0) {
                return ['ok' => false, 'error' => 'already_up_to_date', 'current_version' => $fromVersion, 'version' => $toVersion];
            }
        }
        if (!simad_feature_credentials_configured()) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }

        $download = simad_update_download($pdo, $release);
        if (!$download['ok']) return $download;

        // Update diferensial: baca ZIP lebih dulu, hitung file yang benar-benar
        // berubah (ukuran + CRC32), lalu backup dan tulis HANYA file itu.
        // Tanpa ini setiap update menyalin ~1000 file dan backup seluruh source
        // sehingga di hosting lambat/timeout.
        if (!class_exists('ZipArchive')) {
            return ['ok' => false, 'error' => 'zip_extension_missing'];
        }
        $zip = new ZipArchive();
        if ($zip->open($download['path']) !== true) {
            return ['ok' => false, 'error' => 'extract_open_failed'];
        }
        $plan = simad_update_zip_plan($zip, simad_update_root());
        if (empty($plan['ok'])) {
            $zip->close();
            simad_update_record($pdo, ['release_id' => $releaseId, 'version' => $toVersion, 'from_version' => $fromVersion, 'action' => 'install', 'status' => 'failed', 'message' => (string) ($plan['error'] ?? 'plan_failed')]);
            return $plan;
        }
        $changes = $plan['changes'];

        $fileBackup = simad_update_backup_changed_files($changes);
        if (!$fileBackup['ok']) {
            $zip->close();
            return ['ok' => false, 'error' => 'file_backup_failed', 'detail' => $fileBackup];
        }
        $dbBackup = ['ok' => false, 'skipped' => true];
        $dbBackupPath = null;
        // Migrasi SQL hanya butuh backup database saat paket memang membawa SQL baru.
        $pendingMigrations = [];
        if (!empty($plan['migrations'])) {
            $appliedRows = [];
            try {
                $hasTable = (bool) $pdo->query("SHOW TABLES LIKE 'simad_schema_migrations'")->fetchColumn();
                if ($hasTable) {
                    $appliedRows = $pdo->query('SELECT migration FROM simad_schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
                }
            } catch (Throwable $e) {
                $appliedRows = [];
            }
            foreach ($plan['migrations'] as $migration) {
                $name = basename((string) ($migration['relative'] ?? ''));
                if ($name !== '' && !in_array($name, $appliedRows, true)) {
                    $pendingMigrations[] = $migration;
                }
            }
            if ($pendingMigrations) {
                $dbBackup = simad_update_backup_database($pdo);
                $dbBackupPath = $dbBackup['ok'] ? $dbBackup['path'] : null;
            }
        }

        simad_update_maintenance(true, 'Memasang pembaruan SIMAD ' . $toVersion);

        $staging = simad_update_dirs()['work'] . '/stage-' . date('Ymd-His');
        if ($pendingMigrations) {
            if (is_dir($staging)) {
                $cleanup = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($cleanup as $item) {
                    $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
                }
                @rmdir($staging);
            }
            @mkdir($staging, 0775, true);
            $prepared = simad_update_extract_migrations($zip, $plan['migrations'], $staging);
            if (!$prepared['ok']) {
                $zip->close();
                simad_update_maintenance(false);
                simad_update_record($pdo, ['release_id' => $releaseId, 'version' => $toVersion, 'from_version' => $fromVersion, 'action' => 'install', 'status' => 'failed', 'message' => (string) ($prepared['error'] ?? 'extract_failed'), 'backup_path' => $fileBackup['path'], 'backup_db_path' => $dbBackupPath]);
                return $prepared;
            }
            $migrations = simad_update_run_migrations($pdo, $prepared['root']);
            if (!$migrations['ok']) {
                simad_update_restore_files($pdo, $fileBackup['path']);
                if ($dbBackupPath) {
                    simad_update_restore_database($pdo, $dbBackupPath);
                }
                $zip->close();
                simad_update_maintenance(false);
                simad_update_record($pdo, ['release_id' => $releaseId, 'version' => $toVersion, 'from_version' => $fromVersion, 'action' => 'install', 'status' => 'rolled_back', 'message' => 'Migrasi gagal: ' . ($migrations['message'] ?? $migrations['error']), 'backup_path' => $fileBackup['path'], 'backup_db_path' => $dbBackupPath]);
                return ['ok' => false, 'error' => 'migration_failed', 'detail' => $migrations];
            }
        } else {
            $migrations = ['ok' => true, 'applied' => 0, 'message' => 'Tidak ada migrasi baru pada paket.'];
        }

        $copy = simad_update_copy_from_zip($zip, $changes);
        $zip->close();
        if (!$copy['ok']) {
            simad_update_restore_files($pdo, $fileBackup['path']);
            if ($dbBackupPath) {
                simad_update_restore_database($pdo, $dbBackupPath);
            }
            simad_update_maintenance(false);
            simad_update_record($pdo, ['release_id' => $releaseId, 'version' => $toVersion, 'from_version' => $fromVersion, 'action' => 'install', 'status' => 'rolled_back', 'message' => 'Copy gagal: ' . ($copy['path'] ?? $copy['error']), 'backup_path' => $fileBackup['path'], 'backup_db_path' => $dbBackupPath]);
            return ['ok' => false, 'error' => 'copy_failed', 'detail' => $copy];
        }
        $copy['unchanged'] = $plan['unchanged'];
        $copy['skipped'] = $plan['skipped'];
        $copy['total_changes'] = count($changes);

        file_put_contents(simad_update_root() . '/version.txt', $toVersion);
        simad_update_maintenance(false);
        $health = simad_update_health_check($pdo);
        if (!$health['ok']) {
            simad_update_rollback($pdo, $fileBackup['path'], $dbBackupPath, $releaseId, $toVersion, 'Health check gagal: ' . ($health['message'] ?? $health['status']));
            return ['ok' => false, 'error' => 'health_check_failed', 'health' => $health];
        }

        $report = simad_update_api($pdo, 'POST', '/api/v1/update/report', [
            'release_id' => $releaseId,
            'version' => $toVersion,
            'status' => 'installed',
            'signature_verified' => 1,
            'checksum_verified' => 1,
            'backup_path' => basename((string) $fileBackup['path']),
            'backup_db_path' => $dbBackupPath ? basename((string) $dbBackupPath) : null,
            'health_status' => 'ok',
        ]);
        simad_update_record($pdo, [
            'release_id' => $releaseId, 'version' => $toVersion, 'from_version' => $fromVersion,
            'action' => 'install', 'status' => 'installed', 'signature_verified' => true, 'checksum_verified' => true,
            'backup_path' => $fileBackup['path'], 'backup_db_path' => $dbBackupPath, 'health_status' => 'ok',
            'message' => 'Migrasi: ' . ($migrations['applied'] ?? 0) . ', file: ' . ($copy['copied'] ?? 0) . '. Report: ' . ($report['ok'] ? 'ok' : ($report['error'] ?? 'failed')),
        ]);
        return ['ok' => true, 'version' => $toVersion, 'migrations' => $migrations, 'files' => $copy['copied'] ?? 0, 'backup' => $fileBackup['path'], 'backup_db' => $dbBackupPath, 'report' => $report];
    }
}

if (!function_exists('simad_update_restore_files')) {
    function simad_update_restore_files(PDO $pdo, string $zipPath): bool
    {
        if (!is_file($zipPath) || !class_exists('ZipArchive')) return false;
        $temp = simad_update_dirs()['work'] . '/restore-' . date('Ymd-His');
        @mkdir($temp, 0775, true);
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) return false;
        $zip->extractTo($temp);
        $zip->close();
        $copy = simad_update_copy_files($temp, simad_update_root(), true);
        return (bool) ($copy['ok'] ?? false);
    }
}

if (!function_exists('simad_update_rollback')) {
    function simad_update_rollback(PDO $pdo, string $zipPath = '', string $dbPath = '', $releaseId = null, string $version = '', string $reason = ''): array
    {
        simad_update_ensure_dirs();
        if ($zipPath === '' || !is_file($zipPath)) {
            $candidates = glob(simad_update_dirs()['backup'] . '/files-*.zip') ?: [];
            rsort($candidates);
            $zipPath = $candidates[0] ?? '';
        }
        if ($zipPath === '' || !is_file($zipPath)) {
            return ['ok' => false, 'error' => 'backup_not_found'];
        }
        simad_update_maintenance(true, 'Rollback pembaruan SIMAD');
        $ok = simad_update_restore_files($pdo, $zipPath);
        if ($dbPath !== '' && is_file($dbPath)) {
            simad_update_restore_database($pdo, $dbPath);
        }
        simad_update_maintenance(false);
        simad_update_record($pdo, [
            'release_id' => $releaseId, 'version' => $version, 'from_version' => simad_update_version(),
            'action' => 'rollback', 'status' => $ok ? 'rolled_back' : 'failed',
            'backup_path' => $zipPath, 'backup_db_path' => $dbPath ?: null,
            'message' => $reason ?: 'Rollback manual dari backup.',
        ]);
        simad_update_api($pdo, 'POST', '/api/v1/update/report', [
            'release_id' => $releaseId,
            'version' => $version,
            'status' => 'rolled_back',
            'error_message' => $reason,
        ]);
        return ['ok' => $ok, 'backup' => $zipPath, 'database' => $dbPath];
    }
}

if (!function_exists('simad_update_restore_database')) {
    function simad_update_restore_database(PDO $pdo, string $sqlPath): bool
    {
        $sql = (string) file_get_contents($sqlPath);
        if ($sql === '') return false;
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
        $statements = preg_split('/;\s*(?:\r?\n|$)/', $sql) ?: [];
        try {
            foreach ($statements as $statement) {
                $statement = trim($statement);
                if ($statement === '' || str_starts_with($statement, '--')) continue;
                $pdo->exec($statement);
            }
        } catch (Throwable $e) {
            $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
            return false;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
        return true;
    }
}
