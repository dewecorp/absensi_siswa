<?php
/**
 * Signed client for sending support tickets and feature requests to Superadmin.
 */

require_once __DIR__ . '/client.php';

if (!function_exists('simad_support_configured')) {
    function simad_support_configured(): bool
    {
        return function_exists('simad_feature_credentials_configured') && simad_feature_credentials_configured(true);
    }
}

if (!function_exists('simad_support_request')) {
    /**
     * @return array{ok:bool,data:array,error:?string,status:int}
     */
    function simad_support_request(string $method, string $path, array $payload = []): array
    {
        if (!simad_support_configured()) {
            return ['ok' => false, 'data' => [], 'error' => 'Kredensial instalasi belum tersedia. Aktivasi lisensi terlebih dahulu.', 'status' => 0];
        }
        $config = simad_feature_client_config(true);
        $body = $method === 'GET' ? '' : (json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}');
        $url = $config['superadmin_base'] . '/api/v1/support/' . ltrim($path, '/');
        $response = simad_feature_http_json($method, $url, $body, simad_feature_request_headers($body, $method));

        if ($response['error'] !== null) {
            return ['ok' => false, 'data' => [], 'error' => $response['error'], 'status' => 0];
        }
        if (!simad_feature_verify_response($response['body'], $response['headers'])) {
            return ['ok' => false, 'data' => [], 'error' => 'Tanda tangan respons Superadmin tidak valid.', 'status' => $response['status']];
        }
        $decoded = json_decode($response['body'], true);
        if (!is_array($decoded)) {
            return ['ok' => false, 'data' => [], 'error' => 'Respons Superadmin bukan JSON yang valid.', 'status' => $response['status']];
        }
        if ($response['status'] < 200 || $response['status'] >= 300 || empty($decoded['success'])) {
            return [
                'ok' => false,
                'data' => is_array($decoded['data'] ?? null) ? $decoded['data'] : [],
                'error' => (string) ($decoded['message'] ?? ('HTTP ' . $response['status'])),
                'status' => $response['status'],
            ];
        }
        return [
            'ok' => true,
            'data' => is_array($decoded['data'] ?? null) ? $decoded['data'] : [],
            'error' => null,
            'status' => $response['status'],
        ];
    }
}

if (!function_exists('simad_support_submit_ticket')) {
    function simad_support_submit_ticket(array $data): array
    {
        return simad_support_request('POST', 'tickets', $data);
    }
}

if (!function_exists('simad_support_submit_feature_request')) {
    function simad_support_submit_feature_request(array $data): array
    {
        return simad_support_request('POST', 'feature-requests', $data);
    }
}

if (!function_exists('simad_support_ticket_thread')) {
    /**
     * Percakapan satu tiket (tanpa catatan internal Superadmin).
     *
     * @return array{ok:bool,data:array,error:?string,status:int}
     */
    function simad_support_ticket_thread(int $ticketId): array
    {
        if ($ticketId <= 0) {
            return ['ok' => false, 'data' => [], 'error' => 'ID tiket tidak valid.', 'status' => 0];
        }
        return simad_support_request('GET', 'tickets/' . $ticketId);
    }
}

if (!function_exists('simad_support_list_tickets')) {
    function simad_support_list_tickets(): array
    {
        $res = simad_support_request('GET', 'tickets');
        return $res['ok'] ? (array) ($res['data']['tickets'] ?? []) : [];
    }
}

if (!function_exists('simad_support_list_feature_requests')) {
    function simad_support_list_feature_requests(): array
    {
        $res = simad_support_request('GET', 'feature-requests');
        return $res['ok'] ? (array) ($res['data']['feature_requests'] ?? []) : [];
    }
}


