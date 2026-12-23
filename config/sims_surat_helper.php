<?php
// SIMS Surat Helper for SIMAD
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/endpoint_registry.php';

if (!function_exists('get_sims_root_url')) {
    function get_sims_root_url(string $base_url): string {
        $url = trim($base_url);
        if ($url === '') return '';
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        $parts = parse_url($url);
        $scheme = $parts['scheme'] ?? 'http';
        $host = $parts['host'] ?? '';
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        $path = $parts['path'] ?? '';

        $path = preg_replace('#/api(?:/.*)?$#i', '', $path);
        $path = rtrim($path, '/');

        return $scheme . '://' . $host . $port . $path;
    }
}

if (!function_exists('sims_surat_endpoint_candidates')) {
    function sims_surat_endpoint_candidates(string $type): array {
        switch ($type) {
            case 'surat-masuk':
                $base = 'api/v1/surat-masuk';
                break;
            case 'surat-keluar':
                $base = 'api/v1/surat-keluar';
                break;
            case 'surat-keputusan':
                $base = 'api/v1/surat-keputusan';
                break;
            default:
                $base = 'api/v1/' . ltrim($type, '/');
                break;
        }
        if (preg_match('#\.php$#i', $base)) {
            return [$base];
        }
        // SIMS mempublikasikan URL bersih tanpa .php; fallback .php untuk server tanpa rewrite.
        return [$base, $base . '.php'];
    }
}

if (!function_exists('sims_surat_endpoint_filename')) {
    function sims_surat_endpoint_filename(string $type): string {
        $candidates = sims_surat_endpoint_candidates($type);
        return (string)($candidates[0] ?? ('api/v1/' . ltrim($type, '/')));
    }
}

if (!function_exists('sims_fetch_live_surat')) {
    /**
     * Ambil data surat langsung dari SIMS tanpa cache.
     * Coba URL bersih SIMS dulu, lalu fallback .php; error detail dikembalikan agar tidak senyap.
     */
    function sims_fetch_live_surat(string $type, array $params, string $base_url, string $api_key): array {
        $root_url = get_sims_root_url($base_url);
        $headers = ['X-API-KEY: ' . $api_key, 'Accept: application/json'];
        $failures = [];

        foreach (sims_surat_endpoint_candidates($type) as $endpoint_filename) {
            $endpoint_url = rtrim($root_url, '/') . '/' . ltrim($endpoint_filename, '/');
            $query_args = array_merge(['api_key' => $api_key], $params);
            $full_target = $endpoint_url . '?' . http_build_query($query_args);

            [$body, $code, $err, $final_url] = endpoint_fetch_url($full_target, $headers);

            $json = null;
            if ($body !== false) {
                $decoded = json_decode((string)$body, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $json = $decoded;
                }
            }

            if ($body !== false && (int)$code === 200 && is_array($json) && (($json['status'] ?? '') === 'success')) {
                return [
                    'ok' => true,
                    'response' => $json,
                    'code' => (int)$code,
                    'error' => '',
                    'endpoint' => $endpoint_url,
                    'final_url' => (string)$final_url,
                ];
            }

            if ($body === false) {
                $detail = 'Gagal terhubung ke ' . $endpoint_url . ($err !== '' ? ': ' . $err : '');
            } else {
                $detail = '';
                if (is_array($json) && !empty($json['message'])) {
                    $detail = (string)$json['message'];
                } else {
                    $snippet = trim(preg_replace('/\s+/', ' ', strip_tags((string)$body)));
                    if ($snippet !== '') {
                        $detail = 'Respons bukan JSON sukses: ' . substr($snippet, 0, 160);
                    } else {
                        $detail = 'Respons SIMS tidak dikenali';
                    }
                }
                $detail = 'HTTP ' . (int)$code . ' - ' . $detail . ' [' . $endpoint_url . ']';
                if ($err !== '') $detail .= ' (' . $err . ')';
            }

            $failures[] = [
                'code' => (int)$code,
                'error' => $detail,
                'endpoint' => $endpoint_url,
                'final_url' => (string)$final_url,
                'path' => '/' . ltrim($endpoint_filename, '/'),
            ];

            // Gagal koneksi/DNS berarti host sama tidak bisa dihubungi; tidak perlu coba path lain.
            if ($body === false) break;
        }

        $chosen = $failures[0] ?? [
            'code' => 0,
            'error' => 'Tidak ada endpoint surat SIMS yang dapat dicoba.',
            'endpoint' => '',
            'final_url' => '',
            'path' => '',
        ];
        foreach ($failures as $failure) {
            if ($failure['code'] !== 404) {
                $chosen = $failure;
                break;
            }
        }
        $error = (string)$chosen['error'];
        if (count($failures) > 1) {
            $tried = array_map(static function ($f) { return (string)$f['path']; }, $failures);
            $error .= ' (path dicoba: ' . implode(', ', $tried) . ')';
        }

        return [
            'ok' => false,
            'response' => null,
            'code' => (int)$chosen['code'],
            'error' => $error,
            'endpoint' => (string)$chosen['endpoint'],
            'final_url' => (string)$chosen['final_url'],
        ];
    }
}

if (!function_exists('fetch_sims_surat')) {
    function fetch_sims_surat(string $type, array $params = [], bool $force = false): array {
        $cfg = getInboundEndpointConfig('sims');
        $base_url = trim((string)($cfg['base_url'] ?? ''));
        $api_key = trim((string)($cfg['api_key'] ?? ''));

        if ($base_url === '') {
            return [
                'status' => 'error',
                'message' => 'Endpoint SIMS belum dikonfigurasi. Silakan isi URL & API Key SIMS di menu Integrasi API.',
                'data' => [],
                'total_data' => 0
            ];
        }

        $live = sims_fetch_live_surat($type, $params, $base_url, $api_key);

        $cache_dir = __DIR__ . '/../cache';
        if (!is_dir($cache_dir)) @mkdir($cache_dir, 0755, true);
        $cache_file = $cache_dir . '/sims_' . str_replace('-', '_', $type) . '.json';

        if ($live['ok']) {
            $response = $live['response'];
            @file_put_contents($cache_file, json_encode($response));
            $response['from_cache'] = false;
            return $response;
        }

        if (is_file($cache_file)) {
            $cached = @json_decode(@file_get_contents($cache_file), true);
            if ($cached && isset($cached['status']) && $cached['status'] === 'success') {
                $cached['from_cache'] = true;
                $cached['cache_time'] = date('Y-m-d H:i:s', (int)@filemtime($cache_file));
                $cached['sync_error'] = (string)$live['error'];
                return $cached;
            }
        }

        return [
            'status' => 'error',
            'message' => 'Gagal mengambil data dari SIMS: ' . (string)$live['error'],
            'data' => [],
            'total_data' => 0,
            'http_code' => (int)$live['code'],
        ];
    }
}

if (!function_exists('sims_test_connection')) {
    /**
     * Tes koneksi SIMS dengan memanggil endpoint surat sungguhan (bukan sekadar base URL).
     * Kembalikan [ok(bool), http_code(int), note(string)].
     */
    function sims_test_connection(string $base_url, string $api_key = ''): array {
        $base_url = trim($base_url);
        if ($base_url === '') {
            return [false, 0, 'Base URL SIMS kosong.'];
        }
        if (trim($api_key) === '') {
            return [false, 0, 'API key SIMS kosong. Isi API key lalu Simpan Semua sebelum Tes.'];
        }
        $live = sims_fetch_live_surat('surat-masuk', ['limit' => 1], $base_url, trim($api_key));
        if ($live['ok']) {
            $total = isset($live['response']['total_data'])
                ? (int)$live['response']['total_data']
                : count((array)($live['response']['data'] ?? []));
            return [true, (int)$live['code'], 'API surat SIMS OK (HTTP ' . (int)$live['code'] . ', total ' . $total . ').'];
        }
        return [false, (int)$live['code'], (string)$live['error']];
    }
}

if (!function_exists('get_sims_surat_counts')) {
    function get_sims_surat_counts(bool $force = false): array {
        $cache_dir = __DIR__ . '/../cache';
        $cache_file = $cache_dir . '/sims_counts.json';
        if (!$force && is_file($cache_file) && (time() - filemtime($cache_file) < 60)) {
            $cached = @json_decode(@file_get_contents($cache_file), true);
            if ($cached && is_array($cached)) {
                return $cached;
            }
        }

        $masuk_res = fetch_sims_surat('surat-masuk', ['limit' => 1000], $force);
        $keluar_res = fetch_sims_surat('surat-keluar', ['limit' => 1000], $force);
        $sk_res = fetch_sims_surat('surat-keputusan', ['limit' => 1000], $force);

        $cnt_masuk = (int)($masuk_res['total_data'] ?? count($masuk_res['data'] ?? []));
        $cnt_keluar = (int)($keluar_res['total_data'] ?? count($keluar_res['data'] ?? []));
        $cnt_sk = (int)($sk_res['total_data'] ?? count($sk_res['data'] ?? []));
        $cnt_total = $cnt_masuk + $cnt_keluar + $cnt_sk;

        $res = [
            'masuk' => $cnt_masuk,
            'keluar' => $cnt_keluar,
            'keputusan' => $cnt_sk,
            'total' => $cnt_total,
        ];
        if (!is_dir($cache_dir)) @mkdir($cache_dir, 0755, true);
        @file_put_contents($cache_file, json_encode($res));
        return $res;
    }
}
