<?php
require_once '../config/database.php';
require_once '../config/functions.php';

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

function createSourceBackupBeforeUpdate(string $project_root): array {
    if (!class_exists('ZipArchive')) {
        return ['success' => false, 'message' => 'PHP ZipArchive tidak aktif, backup source sebelum update tidak bisa dibuat.'];
    }

    $backup_dir = $project_root . '/backups';
    $backup_file = $backup_dir . '/source_backup.zip';
    if (!is_dir($backup_dir) && !@mkdir($backup_dir, 0755, true)) {
        return ['success' => false, 'message' => 'Folder backups tidak bisa dibuat/ditulis.'];
    }
    if (is_file($backup_file) && !@unlink($backup_file)) {
        return ['success' => false, 'message' => 'Backup lama tidak bisa diganti.'];
    }

    $zip = new ZipArchive();
    if ($zip->open($backup_file, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['success' => false, 'message' => 'File backup source tidak bisa dibuat.'];
    }

    // Exclude folder berat dan library statis agar backup source super cepat (~1 detik)
    $excluded_dirs = [
        '.git', 'backups', 'node_modules', 'vendor', 'sessions', 'cache', 'tmp', 'temp',
        'update_temp_folder', 'uploads', 'assets/uploads', 'assets/vendor', 'assets/fonts',
        'assets/fontawesome', 'pembayaran/vendor'
    ];
    $excluded_files = ['update_temp.zip', 'source_backup.zip'];
    $allowed_exts = ['php', 'js', 'css', 'json', 'sql', 'html', 'txt'];
    $root_len = strlen(rtrim($project_root, '/\\')) + 1;
    $file_count = 0;

    try {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($project_root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $file) {
            $path = $file->getPathname();
            $relative = str_replace('\\', '/', substr($path, $root_len));
            $parts = explode('/', $relative);

            if (array_intersect($parts, $excluded_dirs) || in_array(basename($relative), $excluded_files, true)) {
                continue;
            }
            if ($file->isFile()) {
                $ext = strtolower($file->getExtension());
                if (in_array($ext, $allowed_exts, true)) {
                    $zip->addFile($path, $relative);
                    $file_count++;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('createSourceBackupBeforeUpdate warning: ' . $e->getMessage());
    }

    @$zip->close();
    if ($file_count === 0 || !is_file($backup_file) || filesize($backup_file) <= 0) {
        @unlink($backup_file);
        return ['success' => false, 'message' => 'Backup source kosong, update dibatalkan.'];
    }

    return ['success' => true, 'file' => $backup_file, 'count' => $file_count];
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

    $is_local = isLocalRequest();
    if ($is_local) {
        echo json_encode([
            'success' => true,
            'update_available' => false,
            'local' => true,
            'message' => 'Pemeriksaan pembaruan otomatis dinonaktifkan di lingkungan lokal. Update manual tetap bisa dijalankan.'
        ]);
        exit;
    }

    $local_ver = '';
    $ver_file = dirname(__DIR__) . '/version.txt';
    if (is_file($ver_file)) {
        $local_ver = trim(@file_get_contents($ver_file));
    }

    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => 'https://api.github.com/repos/dewecorp/absensi_siswa/commits/main',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10,
        CURLOPT_USERAGENT => 'SIMadrasah-Update-Checker/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/vnd.github.v3+json'],
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $resp = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($http !== 200 || $resp === false) {
        echo json_encode(['success' => true, 'update_available' => false, 'message' => 'Tidak bisa memeriksa pembaruan.']);
        exit;
    }

    $data = json_decode($resp, true);
    $remote_sha = $data['sha'] ?? '';

    echo json_encode([
        'success' => true,
        'sha' => $remote_sha
    ]);
    exit;
}

if (!APP_SELF_UPDATE_ENABLED && !isLocalRequest()) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'Update aplikasi dari web dinonaktifkan demi keamanan. Aktifkan Update Sistem dari menu akun admin hanya saat maintenance.']);
    exit;
}

if ($request_method === 'POST' && $action === 'update_from_github') {
    @ini_set('display_errors', '0');
    error_reporting(0);
    @set_time_limit(300);
    @ini_set('memory_limit', '512M');

    // Bersihkan semua output buffer sebelumnya untuk memastikan hanya JSON murni yang dikirim
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');

    $project_root = dirname(__DIR__);

    try {
        $backup = createSourceBackupBeforeUpdate($project_root);
        if (!$backup['success']) {
            appSaveRuntimeSettings(['self_update_enabled' => false]);
            echo json_encode(['success' => false, 'message' => $backup['message'] . ' Update sistem otomatis dinonaktifkan kembali.']);
            exit;
        }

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
                    @file_put_contents($project_root . '/version.txt', date('YmdHis'));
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

        $zip_urls = [
            'https://codeload.github.com/dewecorp/absensi_siswa/zip/refs/heads/main',
            'https://github.com/dewecorp/absensi_siswa/archive/refs/heads/main.zip'
        ];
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
            @file_put_contents($project_root . '/version.txt', date('YmdHis'));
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
