<?php
/**
 * Endpoint AJAX: detail percakapan satu tiket bantuan.
 * Dipakai oleh modal "Lihat percakapan" di admin/bantuan.php.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../features/support_client.php';
require_once __DIR__ . '/../features/support_inbox.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

if (!isAuthorized(['admin', 'kepala_madrasah', 'tata_usaha'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Anda tidak memiliki akses.']);
    exit;
}

$ticketId = (int) ($_GET['id'] ?? $_GET['ticket_id'] ?? 0);
if ($ticketId <= 0) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'ID tiket tidak valid.']);
    exit;
}

if (!simad_feature_credentials_configured()) {
    http_response_code(409);
    echo json_encode(['ok' => false, 'error' => 'Instalasi belum terhubung ke Superadmin.']);
    exit;
}

try {
    if (isset($_GET['refresh']) && (string) $_GET['refresh'] === '1') {
        simad_support_inbox_sync($pdo, true);
    }

    $res = simad_support_ticket_thread($ticketId);
    if (empty($res['ok']) || !is_array($res['data'])) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => (string) ($res['error'] ?? 'Gagal memuat percakapan tiket.')], JSON_UNESCAPED_UNICODE);
        exit;
    }

    simad_support_inbox_mark_read($pdo, $ticketId);

    $ticket = is_array($res['data']['ticket'] ?? null) ? $res['data']['ticket'] : [];
    $messages = is_array($res['data']['messages'] ?? null) ? $res['data']['messages'] : [];

    echo json_encode([
        'ok' => true,
        'ticket' => $ticket,
        'messages' => array_values($messages),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    error_log('Support thread endpoint error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Terjadi kesalahan saat memuat percakapan.']);
}
