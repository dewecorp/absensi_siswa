<?php
/**
 * Signed client for Superadmin feature configuration.
 *
 * Request signature: HMAC-SHA256(secret, installationId|timestamp|nonce|sha256(body))
 * Response signature: HMAC-SHA256(secret, rawBody)  (header X-Signature-Response)
 */

require_once __DIR__ . '/../config/feature_client.php';
require_once __DIR__ . '/registry.php';

if (!function_exists('simad_feature_sign')) {
    function simad_feature_sign(string $secret, string $installationId, string $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', $installationId . '|' . $timestamp . '|' . $nonce . '|' . hash('sha256', $body), $secret);
    }
}

if (!function_exists('simad_feature_http_json')) {
    /**
     * @return array{status:int, body:string, headers:array<string,string>, error:?string}
     */
    function simad_feature_http_json(string $method, string $url, string $body, array $headers, ?int $timeout = null): array
    {
        $config = simad_feature_client_config();
        $timeout = ($timeout !== null && $timeout > 0) ? $timeout : (int) $config['timeout'];
        $headerLines = [];
        foreach ($headers as $name => $value) {
            if ($name === 'Content-Type' && $method === 'GET') {
                continue;
            }
            $headerLines[] = $name . ': ' . $value;
        }

        if (function_exists('curl_init')) {
            $responseHeaders = [];
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headerLines,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => $config['verify_ssl'],
                CURLOPT_SSL_VERIFYHOST => $config['verify_ssl'] ? 2 : 0,
                CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
                    $pos = strpos($line, ':');
                    if ($pos !== false) {
                        $responseHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                    }
                    return strlen($line);
                },
            ]);
            if ($method !== 'GET') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            $responseBody = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $error = $responseBody === false ? (curl_error($ch) ?: 'request_failed') : null;
            curl_close($ch);
            return [
                'status' => $status,
                'body' => is_string($responseBody) ? $responseBody : '',
                'headers' => $responseHeaders,
                'error' => $error,
            ];
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headerLines),
                'content' => $method === 'GET' ? '' : $body,
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer' => $config['verify_ssl'],
                'verify_peer_name' => $config['verify_ssl'],
            ],
        ]);
        $responseBody = @file_get_contents($url, false, $context);
        $responseHeaders = [];
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
                $responseHeaders = [];
                continue;
            }
            $pos = strpos($line, ':');
            if ($pos !== false) {
                $responseHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
        }
        return [
            'status' => $status,
            'body' => is_string($responseBody) ? $responseBody : '',
            'headers' => $responseHeaders,
            'error' => $responseBody === false ? 'request_failed' : null,
        ];
    }
}

if (!function_exists('simad_feature_request_headers')) {
    function simad_feature_request_headers(string $body, string $method = 'GET'): array
    {
        $config = simad_feature_client_config();
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $headers = [
            'X-Installation-Id' => $config['installation_id'],
            'X-Timestamp' => $timestamp,
            'X-Nonce' => $nonce,
            'X-Signature' => simad_feature_sign($config['api_secret'], $config['installation_id'], $timestamp, $nonce, $body),
            'Accept' => 'application/json',
            'User-Agent' => $config['user_agent'],
        ];
        if ($method !== 'GET') {
            $headers['Content-Type'] = 'application/json';
        }
        return $headers;
    }
}

if (!function_exists('simad_feature_verify_response')) {
    function simad_feature_verify_response(string $body, array $headers): bool
    {
        $config = simad_feature_client_config();
        $signature = $headers['x-signature-response'] ?? '';
        if ($signature === '') {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $body, $config['api_secret']), $signature);
    }
}

if (!function_exists('simad_feature_cache_write')) {
    function simad_feature_cache_write(PDO $pdo, string $rawBody, string $signature, array $payload): bool
    {
        $config = simad_feature_client_config();
        $dir = dirname($config['cache_file']);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }
        $cache = [
            'payload' => $payload,
            'raw_body' => $rawBody,
            'signature' => $signature,
            'checksum' => hash('sha256', $rawBody),
            'fetched_at' => date('c'),
        ];
        $tmp = $config['cache_file'] . '.tmp-' . bin2hex(random_bytes(4));
        $ok = @file_put_contents($tmp, json_encode($cache, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false;
        if ($ok) {
            $ok = @rename($tmp, $config['cache_file']);
        }
        if (!$ok) {
            @unlink($tmp);
            return false;
        }
        simad_feature_registry_meta_set($pdo, 'config_version', (string) ($payload['config_version'] ?? ''));
        simad_feature_registry_meta_set($pdo, 'config_checksum', (string) ($payload['checksum'] ?? ''));
        simad_feature_registry_meta_set($pdo, 'config_fetched_at', date('Y-m-d H:i:s'));
        simad_feature_registry_meta_set($pdo, 'last_error', '');
        return true;
    }
}

if (!function_exists('simad_feature_push_manifest')) {
    function simad_feature_push_manifest(PDO $pdo, ?int $timeout = null): array
    {
        $config = simad_feature_client_config();
        if (!simad_feature_credentials_configured()) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        $payload = simad_feature_manifest_payload($pdo);
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $url = $config['superadmin_base'] . '/api/v1/features/sync';
        $response = simad_feature_http_json('POST', $url, $body, simad_feature_request_headers($body, 'POST'), $timeout);

        if ($response['error'] !== null) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'manifest: ' . $response['error']);
            return ['ok' => false, 'error' => $response['error']];
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'manifest_http_' . $response['status']);
            return ['ok' => false, 'error' => 'http_' . $response['status'], 'body' => $response['body']];
        }
        if (!simad_feature_verify_response($response['body'], $response['headers'])) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'manifest_signature_invalid');
            return ['ok' => false, 'error' => 'signature_invalid'];
        }
        simad_feature_registry_meta_set($pdo, 'manifest_version', (string) $payload['manifest_version']);
        simad_feature_registry_meta_set($pdo, 'manifest_synced_at', date('Y-m-d H:i:s'));
        simad_feature_registry_meta_set($pdo, 'manifest_feature_count', (string) count($payload['features']));
        simad_feature_registry_meta_set($pdo, 'last_error', '');
        return ['ok' => true, 'manifest_version' => $payload['manifest_version'], 'features' => count($payload['features'])];
    }
}

if (!function_exists('simad_feature_pull_config')) {
    function simad_feature_pull_config(PDO $pdo, ?int $timeout = null): array
    {
        $config = simad_feature_client_config();
        if (!simad_feature_credentials_configured()) {
            return ['ok' => false, 'error' => 'credentials_missing'];
        }
        $body = '';
        $url = $config['superadmin_base'] . '/api/v1/package/config';
        $response = simad_feature_http_json('GET', $url, $body, simad_feature_request_headers($body, 'GET'), $timeout);

        if ($response['error'] !== null) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'config: ' . $response['error']);
            return ['ok' => false, 'error' => $response['error']];
        }
        if ($response['status'] < 200 || $response['status'] >= 300) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'config_http_' . $response['status']);
            return ['ok' => false, 'error' => 'http_' . $response['status'], 'body' => $response['body']];
        }
        if (!simad_feature_verify_response($response['body'], $response['headers'])) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'config_signature_invalid');
            return ['ok' => false, 'error' => 'signature_invalid'];
        }
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded) || empty($decoded['success']) || !is_array($decoded['data'] ?? null)) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'config_payload_invalid');
            return ['ok' => false, 'error' => 'payload_invalid'];
        }
        $data = $decoded['data'];
        if (!simad_feature_cache_write($pdo, $response['body'], (string) ($response['headers']['x-signature-response'] ?? ''), $data)) {
            simad_feature_registry_meta_set($pdo, 'last_error', 'config_cache_write_failed');
            return ['ok' => false, 'error' => 'cache_write_failed'];
        }

        $pushed = null;
        if (!empty($data['sync_manifest'])) {
            $pushed = simad_feature_push_manifest($pdo, $timeout);
        }

        return [
            'ok' => true,
            'config_version' => (int) ($data['config_version'] ?? 0),
            'package' => $data['package']['name'] ?? null,
            'feature_count' => count($data['features'] ?? []),
            'manifest_pushed' => $pushed,
        ];
    }
}

if (!function_exists('simad_feature_config_refresh_minutes')) {
    /**
     * How often a logged-in admin page may pull a fresh signed config.
     * Keeps menu entitlements close to Superadmin edits without a cron job.
     */
    function simad_feature_config_refresh_minutes(): int
    {
        $value = getenv('SIMAD_FEATURE_CONFIG_REFRESH_MINUTES');
        if ($value === false || trim($value) === '' || !is_numeric($value)) {
            return 5;
        }
        return max(0, (int) $value);
    }
}

if (!function_exists('simad_feature_refresh_due')) {
    function simad_feature_refresh_due(?int $cacheMtime, int $now, int $minutes): bool
    {
        if ($minutes <= 0) {
            return true;
        }
        if ($cacheMtime === null || $cacheMtime <= 0) {
            return true;
        }
        return ($now - $cacheMtime) >= ($minutes * 60);
    }
}

if (!function_exists('simad_feature_maybe_refresh_config')) {
    /**
     * Opportunistic config refresh on admin page loads.
     *
     * The Superadmin package change is pull-based. Without cron, the signed
     * cache can stay stale and the sidebar keeps showing a removed module.
     * Pull at most once per interval, and only for authenticated web users.
     */
    function simad_feature_maybe_refresh_config(PDO $pdo): void
    {
        if (PHP_SAPI === 'cli' || empty($_SESSION['user_id'])) {
            return;
        }
        if (!simad_feature_credentials_configured()) {
            return;
        }

        $config = simad_feature_client_config();
        $cacheFile = (string) $config['cache_file'];
        $minutes = simad_feature_config_refresh_minutes();
        clearstatcache(true, $cacheFile);
        $cacheMtime = is_file($cacheFile) ? (int) @filemtime($cacheFile) : null;
        if (!simad_feature_refresh_due($cacheMtime, time(), $minutes)) {
            return;
        }

        // Throttle failures too: do not retry the API on every page load.
        $marker = dirname($cacheFile) . DIRECTORY_SEPARATOR . 'feature_config_check';
        clearstatcache(true, $marker);
        $lastAttempt = is_file($marker) ? (int) @filemtime($marker) : null;
        if (!simad_feature_refresh_due($lastAttempt, time(), $minutes)) {
            return;
        }
        @touch($marker);

        try {
            $result = simad_feature_pull_config($pdo, 5);
            if (!empty($result['ok'])) {
                // Drop the per-request cache so the gate sees the new package.
                if (function_exists('simad_feature_cache_state')) {
                    simad_feature_cache_state(true);
                }
            }
        } catch (Throwable $e) {
            error_log('Feature config auto-refresh failed: ' . $e->getMessage());
        }
    }
}

if (!function_exists('simad_feature_sync')) {
    function simad_feature_sync(PDO $pdo): array
    {
        $manifest = simad_feature_push_manifest($pdo);
        $config = simad_feature_pull_config($pdo);
        return ['manifest' => $manifest, 'config' => $config];
    }
}
