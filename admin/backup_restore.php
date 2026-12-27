<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once dirname(__DIR__) . '/features/database_backup.php';

// Check if user is logged in and has admin/TU level
if (!isAuthorized(['admin', 'tata_usaha'])) {
    redirect('../login.php');
}

$school_profile = getSchoolProfile($pdo);
$csrf = appCsrfToken();
$flash = null;
$actorName = (string) ($_SESSION['username'] ?? $_SESSION['nama'] ?? $_SESSION['name'] ?? 'admin');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $isAjaxRequest = (isset($_POST['ajax']) && (string) $_POST['ajax'] === '1')
        || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $jsonResponse = static function (array $payload): void {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        exit;
    };
    $redirectSelf = static function (): void {
        header('Location: backup_restore.php');
        exit;
    };
    if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        if ($isAjaxRequest) {
            $jsonResponse(['ok' => false, 'title' => 'Gagal', 'message' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.']);
        }
        $_SESSION['db_backup_flash'] = ['type' => 'danger', 'title' => 'Gagal', 'text' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'];
        $redirectSelf();
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'backup_now') {
        $res = simad_db_backup_run($pdo, ['label' => 'manual']);
        $backupOk = !empty($res['ok']);
        if ($backupOk) {
            @logActivity($pdo, $actorName, 'Backup Database', 'Backup database manual dibuat: ' . (string) ($res['file'] ?? '') . ' (' . (string) ($res['size_label'] ?? '') . ').');
            $flashPayload = [
                'type' => 'success',
                'title' => 'Backup Berhasil',
                'text' => (string) ($res['message'] ?? 'Backup database berhasil dibuat.') . ' Metode: ' . (string) ($res['method'] ?? '-') . '.',
            ];
        } else {
            @logActivity($pdo, $actorName, 'Backup Database Gagal', mb_substr((string) ($res['message'] ?? 'Backup database gagal.'), 0, 400));
            $flashPayload = [
                'type' => 'danger',
                'title' => 'Backup Gagal',
                'text' => (string) ($res['message'] ?? 'Backup database gagal dibuat.'),
            ];
        }

        // Kirim heartbeat otomatis setelah backup agar status segera sampai ke
        // Superadmin tanpa menunggu heartbeat manual/cron. Best-effort.
        try {
            if (!function_exists('simad_license_heartbeat_after')) {
                $licenseFile = dirname(__DIR__) . '/features/license.php';
                if (is_file($licenseFile)) {
                    require_once $licenseFile;
                }
            }
            if (function_exists('simad_license_heartbeat_after')) {
                simad_license_heartbeat_after($pdo, 'backup');
            }
        } catch (Throwable $e) {
            error_log('Auto heartbeat setelah backup gagal: ' . $e->getMessage());
        }

        if ($isAjaxRequest) {
            $jsonResponse([
                'ok' => $backupOk,
                'title' => (string) $flashPayload['title'],
                'message' => (string) $flashPayload['text'],
                'type' => (string) $flashPayload['type'],
                'file' => (string) ($res['file'] ?? ''),
                'size_label' => (string) ($res['size_label'] ?? ''),
                'method' => (string) ($res['method'] ?? ''),
                'duration_ms' => (int) ($res['duration_ms'] ?? 0),
                'backup_count' => (int) ($res['backup_count'] ?? 0),
            ]);
        }

        $_SESSION['db_backup_flash'] = $flashPayload;
        $redirectSelf();
    }

    if ($action === 'save_settings') {
        $settings = simad_db_backup_save_settings([
            'enabled' => isset($_POST['enabled']) && (string) $_POST['enabled'] === '1',
            'interval_hours' => (int) ($_POST['interval_hours'] ?? SIMAD_DB_BACKUP_DEFAULT_INTERVAL_HOURS),
            'retention_count' => (int) ($_POST['retention_count'] ?? SIMAD_DB_BACKUP_DEFAULT_RETENTION),
        ]);
        @logActivity($pdo, $actorName, 'Pengaturan Backup Database', 'Otomatis: ' . (!empty($settings['enabled']) ? 'aktif' : 'nonaktif') . ', interval ' . (int) $settings['interval_hours'] . ' jam, retensi ' . (int) $settings['retention_count'] . ' file.');
        $_SESSION['db_backup_flash'] = [
            'type' => 'success',
            'title' => 'Pengaturan Disimpan',
            'text' => 'Jadwal backup otomatis: ' . (!empty($settings['enabled']) ? 'aktif setiap ' . (int) $settings['interval_hours'] . ' jam' : 'nonaktif') . ', menyimpan maksimal ' . (int) $settings['retention_count'] . ' file backup.',
        ];
        $redirectSelf();
    }

    if ($action === 'delete_backup') {
        $file = (string) ($_POST['file'] ?? '');
        $res = simad_db_backup_delete($pdo, $file);
        if (!empty($res['ok'])) {
            @logActivity($pdo, $actorName, 'Hapus Backup Database', 'File backup database dihapus: ' . (string) ($res['file'] ?? $file));
            $_SESSION['db_backup_flash'] = ['type' => 'success', 'title' => 'Backup Dihapus', 'text' => (string) ($res['message'] ?? 'Backup berhasil dihapus.')];
        } else {
            $_SESSION['db_backup_flash'] = ['type' => 'danger', 'title' => 'Gagal Menghapus', 'text' => (string) ($res['message'] ?? 'Gagal menghapus backup.')];
        }
        $redirectSelf();
    }

    if ($action === 'restore_backup') {
        $file = (string) ($_POST['file'] ?? '');
        $res = simad_db_backup_restore($pdo, $file, true);
        if (!empty($res['ok'])) {
            @logActivity($pdo, $actorName, 'Restore Database', 'Restore database dari file backup: ' . (string) ($res['file'] ?? $file));
            $_SESSION['db_backup_flash'] = ['type' => 'success', 'title' => 'Restore Berhasil', 'text' => (string) ($res['message'] ?? 'Database berhasil dipulihkan.')];
        } else {
            @logActivity($pdo, $actorName, 'Restore Database Gagal', mb_substr((string) ($res['message'] ?? 'Restore database gagal.'), 0, 400));
            $_SESSION['db_backup_flash'] = ['type' => 'danger', 'title' => 'Restore Gagal', 'text' => (string) ($res['message'] ?? 'Database gagal dipulihkan.')];
        }
        $redirectSelf();
    }

    if ($action === 'download_backup') {
        $file = (string) ($_POST['file'] ?? '');
        $path = simad_db_backup_safe_path($file);
        if ($path === null) {
            $_SESSION['db_backup_flash'] = ['type' => 'danger', 'title' => 'File Tidak Ditemukan', 'text' => 'File backup tidak ditemukan atau nama file tidak valid.'];
            $redirectSelf();
        }
        $safeName = basename($path);
        @logActivity($pdo, $actorName, 'Unduh Backup Database', 'File backup database diunduh: ' . $safeName);
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        readfile($path);
        exit;
    }

    $_SESSION['db_backup_flash'] = ['type' => 'warning', 'title' => 'Aksi Tidak Dikenal', 'text' => 'Permintaan tidak dikenali.'];
    $redirectSelf();
}

if (!empty($_SESSION['db_backup_flash'])) {
    $flash = $_SESSION['db_backup_flash'];
    unset($_SESSION['db_backup_flash']);
}

$settings = simad_db_backup_settings();
$status = simad_db_backup_read_status();
$health = simad_db_backup_health();
$stats = simad_db_backup_list_stats();
$backups = $stats['list'];
$statusLabels = ['ok' => 'OK', 'failed' => 'Gagal', 'unknown' => 'Belum diketahui'];
$statusBadge = $health === 'ok' ? 'success' : ($health === 'failed' ? 'danger' : 'secondary');
$healthLabel = $statusLabels[$health] ?? strtoupper((string) $health);
$healthTitle = $health === 'ok' ? 'Aman' : ($health === 'failed' ? 'Perlu Perhatian' : 'Belum Diketahui');
$healthIcon = $health === 'ok' ? 'fa-shield-alt' : ($health === 'failed' ? 'fa-exclamation-triangle' : 'fa-question-circle');
$healthAccent = $health === 'ok' ? '#059669' : ($health === 'failed' ? '#dc2626' : '#64748b');
$healthSoft = $health === 'ok' ? '#ecfdf5' : ($health === 'failed' ? '#fef2f2' : '#f8fafc');
$lastSuccessAt = is_array($status) ? (string) ($status['last_success_at'] ?? '') : '';
$lastAttemptAt = is_array($status) ? (string) ($status['last_attempt_at'] ?? '') : '';
$lastError = is_array($status) ? (string) ($status['last_error'] ?? '') : '';
$lastFile = is_array($status) ? (string) ($status['last_file'] ?? '') : '';
$lastMethod = is_array($status) ? (string) ($status['last_method'] ?? '') : '';
$lastRestoreAt = is_array($status) ? (string) ($status['last_restore_at'] ?? '') : '';
$lastRestoreFile = is_array($status) ? (string) ($status['last_restore_file'] ?? '') : '';

$page_title = 'Backup & Restore Database';
include '../templates/header.php';
include '../templates/sidebar.php';
?>

<style>
.backup-stat-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 16px;
    margin-bottom: 24px;
}
.backup-stat-card {
    --accent: #2563eb;
    --soft: #eff6ff;
    position: relative;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    min-height: 172px;
    padding: 18px 18px 16px;
    background: #fff;
    border: 1px solid #e2e8f0;
    border-radius: 18px;
    box-shadow: 0 10px 28px rgba(15, 23, 42, .06);
    transition: transform .18s ease, box-shadow .18s ease;
}
.backup-stat-card:hover {
    transform: translateY(-2px);
    box-shadow: 0 16px 36px rgba(15, 23, 42, .10);
}
.backup-stat-card::before {
    content: "";
    position: absolute;
    right: -38px;
    top: -38px;
    width: 132px;
    height: 132px;
    border-radius: 50%;
    background: var(--soft);
    opacity: .9;
}
.backup-stat-card::after {
    content: "";
    position: absolute;
    left: 0;
    right: 0;
    top: 0;
    height: 4px;
    background: linear-gradient(90deg, var(--accent), transparent 78%);
}
.backup-stat-head {
    position: relative;
    z-index: 1;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    margin-bottom: 14px;
}
.backup-stat-icon {
    width: 40px;
    height: 40px;
    border-radius: 12px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: var(--soft);
    color: var(--accent);
    font-size: 16px;
    box-shadow: inset 0 0 0 1px rgba(15, 23, 42, .03);
    flex-shrink: 0;
}
.backup-stat-badge {
    padding: 5px 9px;
    border-radius: 999px;
    background: var(--soft);
    color: var(--accent);
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .06em;
    text-transform: uppercase;
    white-space: nowrap;
}
.backup-stat-label {
    position: relative;
    z-index: 1;
    margin-bottom: 4px;
    color: #64748b;
    font-size: 12px;
    font-weight: 800;
    letter-spacing: .04em;
    text-transform: uppercase;
}
.backup-stat-value {
    position: relative;
    z-index: 1;
    margin-bottom: 10px;
    color: #0f172a;
    font-size: clamp(20px, 2vw, 26px);
    font-weight: 800;
    line-height: 1.15;
    letter-spacing: -.02em;
    word-break: break-word;
}
.backup-stat-value.small {
    font-size: 16px;
    line-height: 1.25;
}
.backup-stat-meta {
    position: relative;
    z-index: 1;
    margin-top: auto;
    display: flex;
    flex-direction: column;
    gap: 5px;
    color: #64748b;
    font-size: 12px;
    line-height: 1.4;
}
.backup-stat-meta strong { color: #334155; font-weight: 700; }
.backup-stat-file { color: #334155; font-weight: 700; word-break: break-all; }
.backup-stat-error {
    position: relative;
    z-index: 1;
    margin-top: 8px;
    padding: 7px 9px;
    border-radius: 9px;
    background: #fef2f2;
    color: #b91c1c;
    font-size: 11px;
    line-height: 1.35;
    word-break: break-word;
    max-height: 48px;
    overflow: hidden;
}
.backup-inline-pill {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    width: max-content;
    max-width: 100%;
    padding: 3px 7px;
    border-radius: 999px;
    background: #f1f5f9;
    color: #334155;
    font-size: 10px;
    font-weight: 700;
}
.backup-panel {
    border: 1px solid #e2e8f0 !important;
    border-radius: 18px !important;
    box-shadow: 0 10px 28px rgba(15, 23, 42, .06) !important;
    overflow: hidden;
}
.backup-panel .card-header {
    background: #fff !important;
    border-bottom: 1px solid #eef2f7 !important;
    padding: 18px 20px;
}
.backup-panel-head {
    display: flex;
    align-items: center;
    gap: 12px;
}
.backup-panel-icon {
    width: 40px;
    height: 40px;
    border-radius: 12px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    font-size: 16px;
}
.backup-panel-title {
    margin: 0;
    color: #0f172a;
    font-size: 17px;
    font-weight: 800;
}
.backup-panel-sub {
    margin: 2px 0 0;
    color: #64748b;
    font-size: 12px;
}
.backup-primary-btn {
    border: 0 !important;
    border-radius: 12px !important;
    padding: 11px 18px !important;
    color: #fff !important;
    font-weight: 800 !important;
    background: linear-gradient(135deg, #2563eb, #1d4ed8) !important;
    box-shadow: 0 10px 22px rgba(37, 99, 235, .25) !important;
    transition: transform .18s ease, box-shadow .18s ease;
}
.backup-primary-btn:hover {
    transform: translateY(-1px);
    box-shadow: 0 14px 26px rgba(37, 99, 235, .32) !important;
}
.simad-backup-progress { text-align: left; color: #0f172a; }
.simad-backup-progress-head {
    display: flex;
    align-items: center;
    gap: 11px;
    margin-bottom: 14px;
}
.simad-backup-progress-icon {
    width: 38px;
    height: 38px;
    border-radius: 11px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex: 0 0 auto;
    color: #1d4ed8;
    background: #eff6ff;
    font-size: 15px;
}
.simad-backup-progress-title { font-size: 14px; font-weight: 800; color: #0f172a; }
.simad-backup-progress-status { margin-top: 2px; font-size: 12px; color: #64748b; }
.simad-backup-track {
    height: 12px;
    overflow: hidden;
    border-radius: 999px;
    background: #e2e8f0;
    box-shadow: inset 0 1px 2px rgba(15, 23, 42, .08);
}
.simad-backup-bar {
    width: 6%;
    height: 100%;
    border-radius: 999px;
    background: linear-gradient(90deg, #2563eb, #22c55e, #2563eb);
    background-size: 200% 100%;
    transition: width .35s ease;
    animation: simadBackupShimmer 1.4s linear infinite;
}
.simad-backup-foot {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    margin-top: 8px;
    color: #64748b;
    font-size: 11px;
}
.simad-backup-foot strong { color: #1d4ed8; }
.simad-backup-result {
    margin-top: 12px;
    padding: 10px 12px;
    border-radius: 10px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    color: #334155;
    font-size: 12px;
    line-height: 1.55;
    text-align: left;
    word-break: break-word;
}
@keyframes simadBackupShimmer {
    from { background-position: 200% 0; }
    to { background-position: -200% 0; }
}
@media (max-width: 1199.98px) {
    .backup-stat-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 575.98px) {
    .backup-stat-grid { grid-template-columns: 1fr; }
    .backup-stat-card { min-height: 0; }
}
</style>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Backup &amp; Restore Database</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Backup &amp; Restore</div>
            </div>
        </div>

        <div class="section-body">
<div class="container-fluid px-0">

<?php if ($flash): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var type = <?= json_encode((string) ($flash['type'] ?? 'info'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
    var icon = type === 'danger' ? 'error' : (type === 'warning' ? 'warning' : (type === 'success' ? 'success' : 'info'));
    if (typeof Swal !== 'undefined') {
        Swal.fire({
            icon: icon,
            title: <?= json_encode((string) ($flash['title'] ?? 'Informasi'), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            text: <?= json_encode((string) ($flash['text'] ?? ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>,
            confirmButtonText: 'OK'
        });
    }
});
</script>
<?php endif; ?>

<div class="backup-stat-grid">
    <div class="backup-stat-card" style="--accent: <?= htmlspecialchars($healthAccent, ENT_QUOTES, 'UTF-8') ?>; --soft: <?= htmlspecialchars($healthSoft, ENT_QUOTES, 'UTF-8') ?>;">
        <div class="backup-stat-head">
            <span class="backup-stat-icon"><i class="fas <?= htmlspecialchars($healthIcon, ENT_QUOTES, 'UTF-8') ?>"></i></span>
            <span class="backup-stat-badge"><?= htmlspecialchars($healthLabel, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="backup-stat-label">Status Backup</div>
        <div class="backup-stat-value"><?= htmlspecialchars($healthTitle, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="backup-stat-meta">
            <span><i class="far fa-clock mr-1"></i>Terakhir dicoba: <strong><?= htmlspecialchars($lastAttemptAt !== '' ? $lastAttemptAt : '-', ENT_QUOTES, 'UTF-8') ?></strong></span>
        </div>
        <?php if ($lastError !== ''): ?>
            <div class="backup-stat-error" title="<?= htmlspecialchars($lastError, ENT_QUOTES, 'UTF-8') ?>"><i class="fas fa-circle-exclamation mr-1"></i><?= htmlspecialchars($lastError, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>
    </div>

    <div class="backup-stat-card" style="--accent: #2563eb; --soft: #eff6ff;">
        <div class="backup-stat-head">
            <span class="backup-stat-icon"><i class="fas fa-check-circle"></i></span>
            <span class="backup-stat-badge"><?= $lastSuccessAt !== '' ? 'Sukses' : 'Belum Ada' ?></span>
        </div>
        <div class="backup-stat-label">Backup Sukses Terakhir</div>
        <div class="backup-stat-value small"><?= htmlspecialchars($lastSuccessAt !== '' ? $lastSuccessAt : 'Belum pernah', ENT_QUOTES, 'UTF-8') ?></div>
        <div class="backup-stat-meta">
            <span><i class="fas fa-file-code mr-1"></i><span class="backup-stat-file"><?= htmlspecialchars($lastFile !== '' ? $lastFile : 'Belum ada file backup.', ENT_QUOTES, 'UTF-8') ?></span></span>
            <?php if ($lastMethod !== ''): ?>
                <span class="backup-inline-pill"><i class="fas fa-bolt"></i> <?= htmlspecialchars($lastMethod, ENT_QUOTES, 'UTF-8') ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="backup-stat-card" style="--accent: #0891b2; --soft: #ecfeff;">
        <div class="backup-stat-head">
            <span class="backup-stat-icon"><i class="fas fa-layer-group"></i></span>
            <span class="backup-stat-badge">Tersimpan</span>
        </div>
        <div class="backup-stat-label">Jumlah Backup</div>
        <div class="backup-stat-value"><?= (int) $stats['count'] ?> file</div>
        <div class="backup-stat-meta">
            <span><i class="fas fa-retweet mr-1"></i>Retensi: <strong><?= (int) $settings['retention_count'] ?> file terbaru</strong></span>
            <span><i class="fas fa-clock mr-1"></i>Otomatis: <strong><?= !empty($settings['enabled']) ? 'setiap ' . (int) $settings['interval_hours'] . ' jam' : 'nonaktif' ?></strong></span>
        </div>
    </div>

    <div class="backup-stat-card" style="--accent: #d97706; --soft: #fffbeb;">
        <div class="backup-stat-head">
            <span class="backup-stat-icon"><i class="fas fa-hdd"></i></span>
            <span class="backup-stat-badge">Ukuran</span>
        </div>
        <div class="backup-stat-label">Total Ukuran Backup</div>
        <div class="backup-stat-value"><?= htmlspecialchars((string) $stats['total_size_label'], ENT_QUOTES, 'UTF-8') ?></div>
        <div class="backup-stat-meta">
            <span><i class="fas fa-database mr-1"></i>Dari <strong><?= (int) $stats['count'] ?> file</strong> tersimpan</span>
            <span><i class="fas fa-sync-alt mr-1"></i><?= !empty($settings['enabled']) ? 'Backup otomatis aktif' : 'Hanya backup manual' ?></span>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-7 mb-4">
        <div class="card backup-panel shadow h-100">
            <div class="card-header">
                <div class="backup-panel-head">
                    <span class="backup-panel-icon" style="background:#eff6ff;color:#2563eb;"><i class="fas fa-database"></i></span>
                    <div>
                        <h4 class="backup-panel-title">Backup Database</h4>
                        <p class="backup-panel-sub">Buat salinan lengkap database SIMAD saat ini.</p>
                    </div>
                </div>
            </div>
            <div class="card-body d-flex flex-column">
                <p class="text-muted small mb-3">
                    Membuat salinan lengkap database SIMAD saat ini. File disimpan di folder <code>backups/database</code> yang diblokir dari akses web langsung.
                    Backup berisi data sensitif madrasah (termasuk hash kata sandi); unduh hanya di perangkat aman.
                </p>
                <form method="POST" action="" class="backup-now-form mb-3" data-message="Buat backup database sekarang? Proses dapat berjalan beberapa saat pada data besar.">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="backup_now">
                    <button type="submit" class="btn backup-primary-btn">
                        <i class="fas fa-database mr-1"></i> Buat Backup Sekarang
                    </button>
                </form>
                <div class="alert alert-light border small mb-0">
                    <i class="fas fa-clock mr-1 text-primary"></i>
                    Backup otomatis berjalan saat heartbeat/sinkronisasi lisensi atau via cron:
                    <code>php scripts/backup_database.php</code>.
                    <?php if ($lastRestoreAt !== ''): ?>
                        <br><i class="fas fa-history mr-1 text-secondary"></i>
                        Restore terakhir: <strong><?= htmlspecialchars($lastRestoreAt, ENT_QUOTES, 'UTF-8') ?></strong> dari <code><?= htmlspecialchars($lastRestoreFile !== '' ? $lastRestoreFile : '-', ENT_QUOTES, 'UTF-8') ?></code>.
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-5 mb-4">
        <div class="card backup-panel shadow h-100">
            <div class="card-header">
                <div class="backup-panel-head">
                    <span class="backup-panel-icon" style="background:#ecfeff;color:#0891b2;"><i class="fas fa-cogs"></i></span>
                    <div>
                        <h4 class="backup-panel-title">Pengaturan Backup Otomatis</h4>
                        <p class="backup-panel-sub">Atur jadwal dan retensi file backup.</p>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="save_settings">
                    <div class="form-group">
                        <label>Status</label>
                        <select name="enabled" class="form-control">
                            <option value="1" <?= !empty($settings['enabled']) ? 'selected' : '' ?>>Aktif — buat backup otomatis</option>
                            <option value="0" <?= empty($settings['enabled']) ? 'selected' : '' ?>>Nonaktif — hanya backup manual</option>
                        </select>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-6">
                            <label>Interval (jam)</label>
                            <input type="number" name="interval_hours" class="form-control" min="1" max="168" step="1" value="<?= (int) $settings['interval_hours'] ?>" required>
                            <small class="form-text text-muted">1–168 jam (default 24).</small>
                        </div>
                        <div class="form-group col-6">
                            <label>Retensi (file)</label>
                            <input type="number" name="retention_count" class="form-control" min="1" max="60" step="1" value="<?= (int) $settings['retention_count'] ?>" required>
                            <small class="form-text text-muted">1–60 file terbaru (default 7).</small>
                        </div>
                    </div>
                    <div class="alert alert-warning border small">
                        <i class="fas fa-exclamation-triangle mr-1"></i>
                        Backup hanya mencakup database. Folder <code>uploads</code> sudah termasuk dalam backup file saat update aplikasi.
                    </div>
                    <button type="submit" class="btn backup-primary-btn">
                        <i class="fas fa-save mr-1"></i> Simpan Pengaturan
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card backup-panel">
            <div class="card-header">
                <div class="backup-panel-head">
                    <span class="backup-panel-icon" style="background:#fffbeb;color:#d97706;"><i class="fas fa-history"></i></span>
                    <div>
                        <h4 class="backup-panel-title">Riwayat File Backup</h4>
                        <p class="backup-panel-sub">Unduh, restore, atau hapus file backup tersimpan.</p>
                    </div>
                </div>
            </div>
            <div class="card-body">
                <div class="alert alert-warning border small">
                    <i class="fas fa-exclamation-triangle mr-1"></i>
                    <strong>Perhatian:</strong> Restore akan mengganti seluruh data database saat ini. Sistem otomatis membuat backup pengaman sebelum restore. Pastikan Anda memilih file yang benar.
                </div>
                <div class="table-responsive">
                    <table class="table table-striped" id="backupTable">
                        <thead>
                            <tr>
                                <th style="width:50px;">#</th>
                                <th>Nama File</th>
                                <th>Waktu Backup</th>
                                <th>Ukuran</th>
                                <th style="width:260px;">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($backups)): ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-4">Belum ada file backup database.</td>
                                </tr>
                            <?php else: ?>
                                <?php $no = 1; foreach ($backups as $item): ?>
                                <?php $fname = (string) ($item['file'] ?? ''); ?>
                                <tr>
                                    <td><?= $no++ ?></td>
                                    <td><code><?= htmlspecialchars($fname, ENT_QUOTES, 'UTF-8') ?></code></td>
                                    <td><?= htmlspecialchars((string) ($item['created_at'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td><?= htmlspecialchars((string) ($item['size_label'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                    <td>
                                        <form method="POST" action="" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="download_backup">
                                            <input type="hidden" name="file" value="<?= htmlspecialchars($fname, ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit" class="btn btn-success btn-sm" title="Unduh"><i class="fas fa-download"></i></button>
                                        </form>
                                        <form method="POST" action="" class="d-inline js-confirm-backup" data-message="<?= htmlspecialchars('Restore database dari ' . $fname . '? Seluruh data saat ini akan diganti. Backup pengaman akan dibuat terlebih dahulu.', ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="restore_backup">
                                            <input type="hidden" name="file" value="<?= htmlspecialchars($fname, ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit" class="btn btn-warning btn-sm" title="Restore"><i class="fas fa-upload"></i> Restore</button>
                                        </form>
                                        <form method="POST" action="" class="d-inline js-confirm-backup" data-message="<?= htmlspecialchars('Hapus file backup ' . $fname . '? File yang dihapus tidak dapat dikembalikan.', ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="delete_backup">
                                            <input type="hidden" name="file" value="<?= htmlspecialchars($fname, ENT_QUOTES, 'UTF-8') ?>">
                                            <button type="submit" class="btn btn-danger btn-sm" title="Hapus"><i class="fas fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    // Konfirmasi biasa (restore/hapus) -> submit form normal.
    document.querySelectorAll('form.js-confirm-backup').forEach(function(form) {
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            var message = form.getAttribute('data-message') || 'Lanjutkan proses backup/restore database?';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Konfirmasi',
                    text: message,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Ya, Lanjutkan',
                    cancelButtonText: 'Batal'
                }).then(function(result) {
                    if (result.isConfirmed) {
                        form.submit();
                    }
                });
            } else if (window.confirm(message)) {
                form.submit();
            }
        });
    });

    // Backup manual -> konfirmasi, lalu proses AJAX dengan progress bar modern.
    document.querySelectorAll('form.backup-now-form').forEach(function(form) {
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            var message = form.getAttribute('data-message') || 'Buat backup database sekarang?';

            var runBackup = function() {
                var bar = null;
                var pctLabel = null;
                var statusLabel = null;
                var timer = null;
                var fake = 6;

                var tick = function() {
                    if (fake < 90) {
                        fake += Math.max(1, Math.round((90 - fake) / 12));
                        if (fake > 90) { fake = 90; }
                        if (bar) { bar.style.width = fake + '%'; }
                        if (pctLabel) { pctLabel.textContent = fake + '%'; }
                    }
                };

                if (typeof Swal !== 'undefined') {
                    Swal.fire({
                        title: '',
                        html:
                            '<div class="simad-backup-progress">' +
                                '<div class="simad-backup-progress-head">' +
                                    '<span class="simad-backup-progress-icon"><i class="fas fa-database"></i></span>' +
                                    '<div>' +
                                        '<div class="simad-backup-progress-title">Membuat backup database</div>' +
                                        '<div class="simad-backup-progress-status" data-status>Menyiapkan proses…</div>' +
                                    '</div>' +
                                '</div>' +
                                '<div class="simad-backup-track"><div class="simad-backup-bar" data-bar></div></div>' +
                                '<div class="simad-backup-foot">' +
                                    '<span>Mohon tunggu, jangan tutup halaman.</span>' +
                                    '<strong data-pct>0%</strong>' +
                                '</div>' +
                            '</div>',
                        allowOutsideClick: false,
                        allowEscapeKey: false,
                        showConfirmButton: false,
                        didOpen: function() {
                            var root = Swal.getHtmlContainer();
                            bar = root ? root.querySelector('[data-bar]') : null;
                            pctLabel = root ? root.querySelector('[data-pct]') : null;
                            statusLabel = root ? root.querySelector('[data-status]') : null;
                            if (bar) { bar.style.width = '6%'; }
                            if (pctLabel) { pctLabel.textContent = '6%'; }
                            timer = window.setInterval(tick, 320);
                        }
                    });
                }

                var payload = new URLSearchParams(new FormData(form));
                payload.append('ajax', '1');

                fetch(window.location.pathname + window.location.search, {
                    method: 'POST',
                    body: payload.toString(),
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
                    credentials: 'same-origin'
                }).then(function(resp) {
                    return resp.text().then(function(text) {
                        var data = null;
                        try { data = JSON.parse(text); } catch (err) { data = null; }
                        if (!data) {
                            var clean = text ? text.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 220) : '';
                            throw new Error('HTTP ' + resp.status + (clean ? ': ' + clean : ''));
                        }
                        return data;
                    });
                }).then(function(data) {
                    if (timer) { window.clearInterval(timer); }
                    if (bar) { bar.style.width = '100%'; }
                    if (pctLabel) { pctLabel.textContent = '100%'; }
                    if (statusLabel) { statusLabel.textContent = 'Selesai.'; }

                    if (typeof Swal !== 'undefined') { Swal.close(); }

                    var ok = !!data.ok;
                    var icon = ok ? 'success' : 'error';
                    var title = data.title || (ok ? 'Backup Berhasil' : 'Backup Gagal');
                    var text = data.message || (ok ? 'Backup database berhasil dibuat.' : 'Backup database gagal dibuat.');

                    if (typeof Swal !== 'undefined') {
                        Swal.fire({
                            icon: icon,
                            title: title,
                            html: '<div style="font-size:13px;line-height:1.6;color:#334155;text-align:left;">' +
                                    '<div style="margin-bottom:8px;">' + String(text).replace(/</g, '&lt;') + '</div>' +
                                    (ok && data.file ? '<div class="simad-backup-result"><div><i class="fas fa-file-code mr-1"></i><strong>' + String(data.file).replace(/</g, '&lt;') + '</strong></div>' +
                                        '<div style="margin-top:4px;color:#64748b;">' +
                                        (data.size_label ? 'Ukuran: ' + String(data.size_label).replace(/</g, '&lt;') + ' &middot; ' : '') +
                                        (data.method ? 'Metode: ' + String(data.method).replace(/</g, '&lt;') : '') +
                                        (data.duration_ms ? ' &middot; ' + (Math.round(Number(data.duration_ms)) / 1000).toFixed(1) + ' detik' : '') +
                                        '</div></div>' : '') +
                                  '</div>',
                            confirmButtonText: ok ? 'OK' : 'Tutup'
                        }).then(function() {
                            if (ok) {
                                window.location.reload();
                            }
                        });
                    } else {
                        window.alert((ok ? '' : 'Gagal: ') + text);
                        if (ok) { window.location.reload(); }
                    }
                }).catch(function(err) {
                    if (timer) { window.clearInterval(timer); }
                    if (typeof Swal !== 'undefined') { Swal.close(); }
                    var msg = (err && err.message) ? err.message : 'Terjadi kesalahan saat memproses backup.';
                    if (typeof Swal !== 'undefined') {
                        Swal.fire({ icon: 'error', title: 'Backup Gagal', text: msg });
                    } else {
                        window.alert('Backup Gagal: ' + msg);
                    }
                });
            };

            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Konfirmasi Backup',
                    text: message,
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonText: 'Ya, Buat Backup',
                    cancelButtonText: 'Batal'
                }).then(function(result) {
                    if (result.isConfirmed) { runBackup(); }
                });
            } else if (window.confirm(message)) {
                runBackup();
            }
        });
    });
});
</script>

</div>
        </div>
    </section>
</div>

<?php include '../templates/footer.php'; ?>
