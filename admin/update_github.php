<?php
/**
 * Endpoint lama untuk pembaruan langsung dari internet.
 *
 * Pembaruan SIMAD sekarang hanya boleh berasal dari Superadmin melalui
 * Update Center: rilis, checksum, dan tanda tangan diverifikasi terlebih
 * dahulu. Endpoint ini sengaja dinonaktifkan agar tidak ada jalur update
 * yang melewati Superadmin.
 */

require_once '../config/database.php';
require_once '../config/functions.php';

header('Content-Type: application/json; charset=utf-8');

if (!isAuthorized(['admin'])) {
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'message' => 'Akses ditolak.',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

http_response_code(410);
echo json_encode([
    'success' => false,
    'message' => 'Pembaruan langsung sudah dinonaktifkan. Buka menu Update Center agar rilis dan tanda tangan diverifikasi oleh Superadmin.',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
