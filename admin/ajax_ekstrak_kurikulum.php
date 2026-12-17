<?php
// Endpoint ekstraksi teks referensi kurikulum (dipanggil AJAX dari admin).
// Dipisah dari request upload supaya upload tidak berat/timeout di hosting.
@set_time_limit(300);
@ignore_user_abort(true);
@ini_set('display_errors', '0');
@ini_set('memory_limit', '512M');
ob_start();

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/kurikulum_helper.php';

function kurikulum_json(array $data, int $code = 200): void {
    while (ob_get_level()) { ob_end_clean(); }
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

// Jaga-jaga bila hosting tetap menghasilkan fatal error: balas JSON, bukan halaman putih.
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level()) { ob_end_clean(); }
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Fatal error saat ekstraksi: ' . $err['message']], JSON_UNESCAPED_UNICODE);
    }
});

if (!isAuthorized(['admin'])) {
    kurikulum_json(['ok' => false, 'error' => 'Akses ditolak.'], 403);
}

$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);
if ($id <= 0) {
    kurikulum_json(['ok' => false, 'error' => 'ID referensi tidak valid.'], 400);
}

try {
    kurikulum_ref_ensure_schema($pdo);
    $has_status = kurikulum_ref_has_column($pdo, 'ekstrak_status');
    $st = $pdo->prepare("SELECT id, file_path FROM tb_kurikulum_referensi WHERE id=? LIMIT 1");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        kurikulum_json(['ok' => false, 'error' => 'Data referensi tidak ditemukan.'], 404);
    }
    $file_path = trim((string)($row['file_path'] ?? ''));
    if ($file_path === '') {
        kurikulum_json(['ok' => false, 'error' => 'Referensi ini tidak punya file upload. Isi teks manual lewat Edit.']);
    }

    $abs = kurikulum_ref_abs_path($file_path);
    if ($abs === '' || !is_file($abs)) {
        if ($has_status) {
            $pdo->prepare("UPDATE tb_kurikulum_referensi SET ekstrak_status='error', ekstrak_error=?, ekstrak_at=NOW() WHERE id=?")
                ->execute(['File tidak ditemukan di server: ' . $file_path, $id]);
        }
        kurikulum_json(['ok' => false, 'error' => 'File tidak ditemukan di server: ' . $file_path]);
    }

    // Klaim baris agar dua tab/refresh tidak mengekstrak dokumen sama sekaligus.
    if ($has_status) {
        $claim = $pdo->prepare("UPDATE tb_kurikulum_referensi SET ekstrak_status='processing', ekstrak_error=NULL, ekstrak_at=NOW()
            WHERE id=? AND (ekstrak_status IS NULL OR ekstrak_status<>'processing' OR ekstrak_at IS NULL OR ekstrak_at < (NOW() - INTERVAL 10 MINUTE))");
        $claim->execute([$id]);
        if ($claim->rowCount() === 0) {
            kurikulum_json(['ok' => false, 'error' => 'Dokumen ini sedang diekstrak oleh proses lain. Tunggu sampai selesai.'], 409);
        }
    }

    $res = kurikulum_ref_extract_safe($abs);
    if (!$res['ok']) {
        if ($has_status) {
            $pdo->prepare("UPDATE tb_kurikulum_referensi SET ekstrak_status='error', ekstrak_error=?, ekstrak_at=NOW() WHERE id=?")
                ->execute([(string)$res['error'], $id]);
        }
        kurikulum_json(['ok' => false, 'error' => (string)$res['error']]);
    }

    $text = (string)$res['text'];
    if ($has_status) {
        $pdo->prepare("UPDATE tb_kurikulum_referensi SET isi_ringkas=?, ekstrak_status='done', ekstrak_error=NULL, ekstrak_at=NOW() WHERE id=?")
            ->execute([$text, $id]);
    } else {
        $pdo->prepare("UPDATE tb_kurikulum_referensi SET isi_ringkas=? WHERE id=?")->execute([$text, $id]);
    }

    if (kurikulum_ref_is_authoring_environment()) {
        kurikulum_ref_export_bundle($pdo);
    }

    kurikulum_json(['ok' => true, 'chars' => mb_strlen($text), 'message' => 'Ekstraksi selesai.']);
} catch (Throwable $e) {
    try {
        if (!empty($has_status)) {
            $pdo->prepare("UPDATE tb_kurikulum_referensi SET ekstrak_status='error', ekstrak_error=?, ekstrak_at=NOW() WHERE id=?")
                ->execute(['Gagal ekstraksi: ' . $e->getMessage(), $id]);
        }
    } catch (Throwable $e2) { /* ignore */ }
    kurikulum_json(['ok' => false, 'error' => 'Gagal ekstraksi: ' . $e->getMessage()], 500);
}
