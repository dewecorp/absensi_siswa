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

    $excluded_dirs = ['.git', 'backups', 'node_modules', 'vendor', 'sessions', 'cache', 'tmp', 'temp', 'update_temp_folder', 'uploads'];
    $excluded_files = ['update_temp.zip', 'source_backup.zip'];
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

            // Jangan ikut sertakan folder uploads, cache, vendor, dll agar hemat memori & cepat
            if (array_intersect($parts, $excluded_dirs) || in_array(basename($relative), $excluded_files, true)) {
                continue;
            }
            if ($file->isFile()) {
                $zip->addFile($path, $relative);
                $file_count++;
            }
        }
    } catch (Throwable $e) {
        // Abaikan error permission dir saat traversal agar tidak memicu fatal error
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

if (!APP_SELF_UPDATE_ENABLED) {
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
                    logActivity($pdo, (string)($_SESSION['username'] ?? 'admin'), 'Update Aplikasi', 'Update via Git berhasil');
                    echo json_encode(['success' => true, 'message' => 'Aplikasi berhasil diperbarui via Git. Update sistem otomatis dinonaktifkan kembali.']);
                    exit;
                }

                error_log('Git update gagal: ' . implode("\n", array_slice($last_output, -20)));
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
        $temp_extract_path = $project_root . '/update_temp_folder';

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
            failUpdateAndLock('Gagal mengunduh update dari GitHub: ' . $curl_error);
        }

        if (@file_put_contents($temp_zip, $zip_content) === false) {
            failUpdateAndLock('Gagal menyimpan file update temporary di server (periksa izin folder root).');
        }

        // Extract ZIP
        $zip = new ZipArchive;
        if ($zip->open($temp_zip) === TRUE) {
            if (!is_dir($temp_extract_path)) @mkdir($temp_extract_path, 0755, true);
            $zip->extractTo($temp_extract_path);
            $zip->close();
            @unlink($temp_zip);

            $extracted_folders = glob($temp_extract_path . '/*', GLOB_ONLYDIR);
            if (!empty($extracted_folders)) {
                $source = $extracted_folders[0]; 
                
                $copy_recursive = function($src, $dst) use (&$copy_recursive) {
                    if (!is_dir($src)) return;
                    $dir = @opendir($src);
                    if (!$dir) return;
                    if (!is_dir($dst)) @mkdir($dst, 0755, true);
                    while (false !== ($file = readdir($dir))) {
                        if ($file !== '.' && $file !== '..') {
                            $src_file = $src . '/' . $file;
                            $dst_file = $dst . '/' . $file;
                            
                            // Lindungi konfigurasi database, runtime, dan berkas uploads lokal hosting
                            $rel_dst = str_replace('\\', '/', $dst_file);
                            if (
                                strpos($rel_dst, 'config/database.php') !== false ||
                                strpos($rel_dst, 'config/runtime_settings.php') !== false ||
                                strpos($rel_dst, 'assets/uploads') !== false ||
                                strpos($rel_dst, 'backups') !== false
                            ) {
                                continue;
                            }

                            if (is_dir($src_file)) {
                                $copy_recursive($src_file, $dst_file);
                            } else {
                                @copy($src_file, $dst_file);
                            }
                        }
                    }
                    closedir($dir);
                };

                $copy_recursive($source, $project_root);
                
                // Cleanup temp folder
                $delete_recursive = function($dir) use (&$delete_recursive) {
                    if (!is_dir($dir)) return;
                    $files = array_diff(scandir($dir), ['.', '..']);
                    foreach ($files as $file) {
                        (is_dir("$dir/$file")) ? $delete_recursive("$dir/$file") : @unlink("$dir/$file");
                    }
                    return @rmdir($dir);
                };
                $delete_recursive($temp_extract_path);

                logActivity($pdo, (string)($_SESSION['username'] ?? 'admin'), 'Update Aplikasi', 'Update via ZIP berhasil');
                @file_put_contents($project_root . '/version.txt', date('YmdHis'));
                appSaveRuntimeSettings(['self_update_enabled' => false]);
                echo json_encode(['success' => true, 'message' => 'Aplikasi berhasil diperbarui. Update sistem otomatis dinonaktifkan kembali.']);
            } else {
                failUpdateAndLock('Struktur file ZIP GitHub tidak sesuai.');
            }
        } else {
            failUpdateAndLock('Gagal mengekstrak file update ZIP (file rusak atau tidak lengkap).');
        }
    } catch (Throwable $e) {
        appSaveRuntimeSettings(['self_update_enabled' => false]);
        echo json_encode(['success' => false, 'message' => 'Terjadi kendala saat update: ' . $e->getMessage()]);
    }
    exit;
}
