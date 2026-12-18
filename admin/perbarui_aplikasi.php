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

if (!APP_SELF_UPDATE_ENABLED && !isLocalRequest()) {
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
        $detail = is_string($result['detail'] ?? null) ? ': ' . $result['detail'] : '';
        failUpdateAndLock('Pembaruan gagal (' . $error . ')' . $detail);
    }
    appSaveRuntimeSettings(['self_update_enabled' => false]);
    logActivity($pdo, (string) ($_SESSION['username'] ?? 'admin'), 'Update Aplikasi', 'Pembaruan bertanda tangan berhasil (' . (string) ($result['version'] ?? '') . ')');
    echo json_encode([
        'success' => true,
        'message' => 'Aplikasi berhasil diperbarui. Update sistem otomatis dinonaktifkan kembali.',
        'version' => $result['version'] ?? null,
        'signature_verified' => true,
    ]);
    exit;

    $latest_source = latestSourceRelease();

    try {
        // --- METHOD 1: GIT PULL (hanya jika exec aktif dan folder .git tersedia) ---
        $git_available = isExecAvailable() && is_dir($project_root . '/.git');
        if ($git_available) {
            $output = [];
            $return_var = 1;
            @exec('git --version', $output, $return_var);

            if ($return_var === 0) {
                chdir($project_root);
                $commands = [
                    'git fetch origin main 2>&1',
                    'git pull --ff-only origin main 2>&1'
                ];

                $all_success = true;
                $last_output = [];
                foreach ($commands as $cmd) {
                    $cmd_output = [];
                    $cmd_return = 1;
                    @exec($cmd, $cmd_output, $cmd_return);
                    $last_output = $cmd_output;
                    if ($cmd_return !== 0) {
                        $all_success = false;
                        break;
                    }
                }

                if ($all_success) {
                    $version = gitHeadVersion($project_root);
                    if ($version === '') {
                        $version = $latest_source['version'] !== '' ? $latest_source['version'] : date('YmdHis');
                    }
                    writeAppVersion($project_root, $version);
                    reportUpdateCompletion($pdo);
                    appSaveRuntimeSettings(['self_update_enabled' => false]);
                    logActivity($pdo, (string)($_SESSION['username'] ?? 'admin'), 'Update Aplikasi', 'Pembaruan aplikasi berhasil');
                    echo json_encode(['success' => true, 'message' => 'Aplikasi berhasil diperbarui. Update sistem otomatis dinonaktifkan kembali.']);
                    exit;
                }

                error_log('Pembaruan aplikasi gagal: ' . implode("\n", array_slice($last_output, -20)));
            }
        }

        // --- METHOD 2: ZIP DOWNLOAD (Fallback hosting) ---
        if (!class_exists('ZipArchive')) {
            failUpdateAndLock('Fitur PHP ZipArchive belum aktif di server hosting ini.');
        }
        if (!function_exists('curl_init')) {
            failUpdateAndLock('Fitur PHP cURL belum aktif di server hosting ini.');
        }

        $zip_urls = [];
        if ($latest_source['sha'] !== '') {
            // Patok arsip ke commit yang sama dengan versi dari feed Atom agar
            // versi.txt dan rilis Superadmin tidak berbeda.
            $zip_urls[] = 'https://codeload.github.com/dewecorp/absensi_siswa/zip/' . $latest_source['sha'];
        }
        $zip_urls[] = 'https://codeload.github.com/dewecorp/absensi_siswa/zip/refs/heads/main';
        $zip_urls[] = 'https://github.com/dewecorp/absensi_siswa/archive/refs/heads/main.zip';
        $temp_zip = $project_root . '/update_temp.zip';

        $zip_content = false;
        $curl_error = '';

        foreach ($zip_urls as $url) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_USERAGENT => 'SIMAD-Auto-Updater/1.0',
                CURLOPT_TIMEOUT => 90,
                CURLOPT_SSL_VERIFYPEER => true
            ]);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

            if ($res === false && strpos($err, 'certificate') !== false) {
                // Retry tanpa verifikasi SSL jika sertifikat CA bundle di hosting bermasalah
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
                curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
                $res = curl_exec($ch);
                $err = curl_error($ch);
                $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            }
            curl_close($ch);

            if ($http_code === 200 && $res !== false && strlen($res) > 1000) {
                $zip_content = $res;
                break;
            }
            $curl_error = $err ?: "HTTP $http_code";
        }

        if ($zip_content === false) {
            failUpdateAndLock('Gagal mengunduh paket pembaruan: ' . $curl_error);
        }

        if (@file_put_contents($temp_zip, $zip_content) === false) {
            failUpdateAndLock('Gagal menyimpan file update temporary di server (periksa izin folder root).');
        }

        // Extract ZIP langsung secara diferensial (hanya menulis file yang berubah)
        $zip = new ZipArchive;
        if ($zip->open($temp_zip) === true) {
            $numFiles = $zip->numFiles;
            if ($numFiles <= 0) {
                $zip->close();
                @unlink($temp_zip);
                failUpdateAndLock('File ZIP update kosong.');
            }

            // Tentukan folder pembungkus (misal "absensi_siswa-main/")
            $firstEntry = (string)$zip->getNameIndex(0);
            $slashPos = strpos($firstEntry, '/');
            $prefix = ($slashPos !== false) ? substr($firstEntry, 0, $slashPos + 1) : '';
            $prefixLen = strlen($prefix);

            $updatedFiles = 0;

            for ($i = 0; $i < $numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if ($prefixLen > 0 && strpos($entryName, $prefix) !== 0) {
                    continue;
                }
                $relPath = ($prefixLen > 0) ? substr($entryName, $prefixLen) : $entryName;
                if ($relPath === '' || $relPath === false) {
                    continue;
                }

                // Lindungi konfigurasi dan berkas upload penting
                if (
                    strpos($relPath, 'config/database.php') !== false ||
                    strpos($relPath, 'config/runtime_settings.php') !== false ||
                    strpos($relPath, 'assets/uploads') !== false ||
                    strpos($relPath, 'backups') !== false ||
                    strpos($relPath, '.git') !== false
                ) {
                    continue;
                }

                $destPath = $project_root . '/' . $relPath;

                // Jika folder
                if (substr($relPath, -1) === '/') {
                    if (!is_dir($destPath)) {
                        @mkdir($destPath, 0755, true);
                    }
                    continue;
                }

                // OPTIMISASI CEPAT: Cek apakah file sudah sama (ukuran & CRC32). Jika sama persis, lewati (0 disk write)!
                $stat = $zip->statIndex($i);
                $entrySize = $stat['size'] ?? 0;
                if (is_file($destPath) && filesize($destPath) === $entrySize) {
                    $statCrc = $stat['crc'] ?? 0;
                    if ($statCrc > 0 && hexdec(hash_file('crc32b', $destPath)) === $statCrc) {
                        continue; // File sudah identik, tidak perlu disentuh
                    }
                }

                $destDir = dirname($destPath);
                if (!is_dir($destDir)) {
                    @mkdir($destDir, 0755, true);
                }

                // Tulis file langsung dari stream ZIP (tanpa folder temporary / tanpa copy_recursive)
                $in = $zip->getStream($entryName);
                if ($in) {
                    $out = @fopen($destPath, 'wb');
                    if ($out) {
                        stream_copy_to_stream($in, $out);
                        fclose($out);
                        $updatedFiles++;
                    }
                    fclose($in);
                }
            }

            $zip->close();
            @unlink($temp_zip);

            logActivity($pdo, (string)($_SESSION['username'] ?? 'admin'), 'Update Aplikasi', "Update via ZIP diferensial berhasil ($updatedFiles berkas disinkronkan)");
            $version = $latest_source['version'] !== '' ? $latest_source['version'] : date('YmdHis');
            writeAppVersion($project_root, $version);
            reportUpdateCompletion($pdo);
            appSaveRuntimeSettings(['self_update_enabled' => false]);
            echo json_encode([
                'success' => true,
                'message' => "Aplikasi berhasil diperbarui ($updatedFiles file disinkronkan). Update sistem otomatis dinonaktifkan kembali."
            ]);
        } else {
            failUpdateAndLock('Gagal membuka file update ZIP (file rusak atau tidak lengkap).');
        }
    } catch (Throwable $e) {
        appSaveRuntimeSettings(['self_update_enabled' => false]);
        echo json_encode(['success' => false, 'message' => 'Terjadi kendala saat update: ' . $e->getMessage()]);
    }
    exit;
}
