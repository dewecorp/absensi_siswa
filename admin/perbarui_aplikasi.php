<?php
require_once '../config/database.php';
require_once '../config/functions.php';
// Update Center hosting wajib memakai rilis bertanda tangan dari Superadmin.
require_once dirname(__DIR__) . '/features/update_client.php';

function isExecAvailable(): bool {
    if (!function_exists('exec')) {
        return false;
    }
    $disabled = explode(',', (string)ini_get('disable_functions'));
    $disabled = array_map('trim', $disabled);
    return !in_array('exec', $disabled, true);
}

function isLocalRequest(): bool {
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $host = (string) preg_replace('/:\d+$/', '', $host);
    if ($host === '') {
        return false;
    }
    return $host === 'localhost'
        || $host === '127.0.0.1'
        || $host === '::1'
        || str_ends_with($host, '.test')
        || str_ends_with($host, '.local');
}

/**
 * Ambil commit terbaru dari feed Atom publik. Tidak memakai API/token sehingga
 * tidak terkena batas kuota GitHub. Versi memakai waktu commit dalam WIB agar
 * sama dengan versi rilis yang ditarik Superadmin.
 *
 * @return array{sha:string,version:string}
 */
function latestSourceRelease(): array {
    $fallback = ['sha' => '', 'version' => ''];
    if (!function_exists('curl_init') || !function_exists('simplexml_load_string')) {
        return $fallback;
    }
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://github.com/dewecorp/absensi_siswa/commits/main.atom',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => 'SIMAD-Auto-Updater/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/atom+xml'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $body = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($http !== 200 || !is_string($body) || $body === '') {
        return $fallback;
    }
    $xml = @simplexml_load_string($body);
    if ($xml === false || !isset($xml->entry[0])) {
        return $fallback;
    }
    $entry = $xml->entry[0];
    $id = (string) ($entry->id ?? '');
    if (!preg_match('/[0-9a-f]{40}/i', $id, $match)) {
        return $fallback;
    }
    $updated = trim((string) ($entry->updated ?? ''));
    if ($updated === '') {
        return $fallback;
    }
    try {
        $when = (new DateTimeImmutable($updated))->setTimezone(new DateTimeZone('Asia/Jakarta'));
    } catch (Throwable $e) {
        return $fallback;
    }
    return ['sha' => strtolower($match[0]), 'version' => $when->format('YmdHis')];
}

function gitHeadVersion(string $root): string {
    if (!isExecAvailable()) {
        return '';
    }
    $output = [];
    $return = 1;
    @exec('git -C ' . escapeshellarg($root) . ' log -1 --format=%ct 2>&1', $output, $return);
    $timestamp = (int) trim((string) ($output[0] ?? ''));
    if ($return !== 0 || $timestamp <= 0) {
        return '';
    }
    return (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('Asia/Jakarta'))->format('YmdHis');
}

function writeAppVersion(string $root, string $version): void {
    if (!preg_match('/^\d{14}$/', $version)) {
        return;
    }
    @file_put_contents($root . '/version.txt', $version);
}

function reportUpdateCompletion(PDO $pdo): void {
    $file = dirname(__DIR__) . '/features/license_actions.php';
    if (!is_file($file)) {
        return;
    }
    try {
        require_once $file;
        if (function_exists('simad_license_heartbeat')) {
            simad_license_heartbeat($pdo);
        }
    } catch (Throwable $e) {
        error_log('Laporan pembaruan ke Superadmin gagal: ' . $e->getMessage());
    }
}

function failUpdateAndLock(string $message): void {
    appSaveRuntimeSettings(['self_update_enabled' => false]);
    echo json_encode(['success' => false, 'message' => $message . ' Update sistem otomatis dinonaktifkan kembali.']);
    exit;
}

// Check if user is logged in and is admin
if (!isAuthorized(['admin'])) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Unauthorized access. (Level: ' . getUserLevel() . ')']);
    exit;
}

$action = $_POST['action'] ?? '';

$request_method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($request_method === 'POST' && !appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.']);
    exit;
}

if ($request_method === 'POST' && $action === 'set_self_update') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');

    $enabled = isset($_POST['enabled']) && (string)$_POST['enabled'] === '1';
    if (!appSaveRuntimeSettings(['self_update_enabled' => $enabled])) {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan pengaturan update. Pastikan folder config bisa ditulis oleh PHP.']);
        exit;
    }

    logActivity($pdo, (string)($_SESSION['username'] ?? 'admin'), 'Pengaturan Update Sistem', $enabled ? 'Update sistem diaktifkan' : 'Update sistem dinonaktifkan');
    echo json_encode([
        'success' => true,
        'enabled' => $enabled,
        'message' => $enabled ? 'Update sistem sudah diaktifkan. Jalankan hanya saat maintenance.' : 'Update sistem sudah dinonaktifkan.'
    ]);
    exit;
}

if ($request_method === 'POST' && $action === 'check_update') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');

    if (isLocalRequest()) {
        echo json_encode([
            'success' => true,
            'update_available' => false,
            'local' => true,
            'message' => 'Pemeriksaan pembaruan otomatis dinonaktifkan di lingkungan lokal. Update manual tetap bisa dijalankan.'
        ]);
        exit;
    }

    $signed = simad_update_check($pdo);
    if (empty($signed['ok'])) {
        echo json_encode(['success' => false, 'update_available' => false, 'message' => (string) ($signed['message'] ?? $signed['error'] ?? 'Gagal memeriksa rilis bertanda tangan.')]);
        exit;
    }
    $release = $signed['release'] ?? null;
    if (!$release) {
        echo json_encode(['success' => true, 'update_available' => false, 'message' => (string) ($signed['message'] ?? 'Belum ada rilis yang diizinkan.')]);
        exit;
    }
    echo json_encode([
        'success' => true,
        'update_available' => true,
        'signed' => true,
        'release' => $release,
        'version' => $release['version'] ?? '',
        'signature_verified' => !empty($release['signature_verified']),
    ]);
    exit;
}

if (!appRuntimeBoolFresh('self_update_enabled', appEnvBool('APP_SELF_UPDATE_ENABLED', false)) && !isLocalRequest()) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Update aplikasi dari web dinonaktifkan demi keamanan. Aktifkan Update Sistem dari menu akun admin hanya saat maintenance.']);
    exit;
}

if ($request_method === 'POST' && $action === 'update_app') {
    @ini_set('display_errors', '0');
    error_reporting(0);
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');

    // Bersihkan semua output buffer sebelumnya untuk memastikan hanya JSON murni yang dikirim
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');

    $project_root = dirname(__DIR__);
    $updateJsonSent = false;

    // Fatal error tetap dikembalikan sebagai JSON agar UI menampilkan penyebab,
    // bukan pesan generik "Kesalahan sistem saat update.".
    register_shutdown_function(function () use (&$updateJsonSent): void {
        if ($updateJsonSent) {
            return;
        }
        $err = error_get_last();
        if (!is_array($err) || !in_array((int) $err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }
        $detail = (string) ($err['message'] ?? 'Fatal error') . ' @ ' . (string) ($err['file'] ?? '') . ':' . (int) ($err['line'] ?? 0);
        error_log('[SIMAD UPDATE] fatal ' . $detail);
        while (ob_get_level()) { ob_end_clean(); }
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json');
        }
        echo json_encode([
            'success' => false,
            'message' => 'Pembaruan gagal (fatal): ' . $detail . ' Update sistem otomatis dinonaktifkan kembali.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $updateJsonSent = true;
    });

    try {
        // Jalur resmi: ambil rilis dari Superadmin, verifikasi checksum + Ed25519,
        // lalu pasang melalui client update yang sama dengan CLI.
        $signed = simad_update_check($pdo);
        if (empty($signed['ok'])) {
            failUpdateAndLock('Gagal memeriksa rilis Superadmin: ' . (string) ($signed['message'] ?? $signed['error'] ?? 'request_failed'));
        }
        $release = $signed['release'] ?? null;
        if (!is_array($release)) {
            failUpdateAndLock((string) ($signed['message'] ?? 'Belum ada rilis yang dapat dipasang.'));
        }
        if (empty($release['signature_verified'])) {
            $fileMeta = is_array($release['file'] ?? null) ? $release['file'] : [];
            $sig = trim((string) ($fileMeta['signature'] ?? ($release['signature'] ?? '')));
            $key = trim((string) ($fileMeta['signing_key_id'] ?? ($release['signing_key_id'] ?? '')));
            $sigBytes = base64_decode($sig, true);
            $diag = 'checksum=' . substr((string) ($fileMeta['checksum_sha256'] ?? ''), 0, 12)
                . ', signature_chars=' . strlen($sig)
                . ', signature_bytes=' . ($sigBytes === false ? 'invalid' : strlen($sigBytes))
                . ', key_id=' . ($key !== '' ? $key : 'default');
            error_log('[SIMAD UPDATE] signature_invalid ' . $diag);
            failUpdateAndLock('Rilis ditemukan, tetapi tanda tangan digital tidak valid. Pemasangan diblokir. Detail: ' . $diag);
        }
        $result = simad_update_apply($pdo, $release);
        if (empty($result['ok'])) {
            $error = (string) ($result['error'] ?? 'update_failed');
            $detail = $result['detail'] ?? null;
            if (is_array($detail)) {
                $detail = json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
            }
            $detail = is_string($detail) && $detail !== '' ? ': ' . $detail : '';
            failUpdateAndLock('Pembaruan gagal (' . $error . ')' . $detail);
        }
        appSaveRuntimeSettings(['self_update_enabled' => false]);
        logActivity($pdo, (string) ($_SESSION['username'] ?? 'admin'), 'Update Aplikasi', 'Pembaruan bertanda tangan berhasil (' . (string) ($result['version'] ?? '') . ')');
        // Kirim heartbeat otomatis agar Superadmin tahu versi terbaru sudah terpasang.
        reportUpdateCompletion($pdo);
        $updateJsonSent = true;
        echo json_encode([
            'success' => true,
            'message' => 'Aplikasi berhasil diperbarui. Update sistem otomatis dinonaktifkan kembali.',
            'version' => $result['version'] ?? null,
            'signature_verified' => true,
        ]);
        exit;
    } catch (Throwable $e) {
        $detail = $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine();
        error_log('[SIMAD UPDATE] exception ' . $detail);
        $updateJsonSent = true;
        failUpdateAndLock('Pembaruan gagal (exception): ' . $detail);
    }
    exit;
}
