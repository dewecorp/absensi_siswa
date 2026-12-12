<?php
/**
 * Manifest registry fitur SIMAD (read-only).
 * Dipakai untuk inspeksi/integrasi. Sinkronisasi utama bersifat push
 * bertanda tangan HMAC ke Superadmin (features/client.php).
 */

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET');

require_once '../../config/database.php';

$__api_key_row = null;
try {
    $__api_key_row = $pdo->query("SELECT api_key FROM tb_pengaturan_api ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
} catch (PDOException $e) {
    $__api_key_row = null;
}
$apiKey = ($__api_key_row && !empty($__api_key_row['api_key']))
    ? (string) $__api_key_row['api_key']
    : 'SIS_CENTRAL_HUB_SECRET_2026';

$headers = function_exists('getallheaders') ? getallheaders() : [];
$provided = $_GET['api_key'] ?? ($headers['X-API-KEY'] ?? ($headers['X-Api-Key'] ?? ''));
if (!is_string($provided) || !hash_equals($apiKey, $provided)) {
    http_response_code(401);
    echo json_encode(['status' => 'error', 'message' => 'Unauthorized: invalid or missing API key.']);
    exit;
}

try {
    $payload = simad_feature_manifest_payload($pdo);
    $body = json_encode([
        'status' => 'success',
        'data' => $payload,
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    header('X-Manifest-Version: ' . $payload['manifest_version']);
    echo $body;
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => 'Manifest tidak dapat dibaca.']);
}
