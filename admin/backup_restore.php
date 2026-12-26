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
    $redirectSelf = static function (): void {
        header('Location: backup_restore.php');
        exit;
    };
    if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION['db_backup_flash'] = ['type' => 'danger', 'title' => 'Gagal', 'text' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'];
        $redirectSelf();
    }
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'backup_now') {
        $res = simad_db_backup_run($pdo, ['label' => 'manual']);
        if (!empty($res['ok'])) {
            @logActivity($pdo, $actorName, 'Backup Database', 'Backup database manual dibuat: ' . (string) ($res['file'] ?? '') . ' (' . (string) ($res['size_label'] ?? '') . ').');
            $_SESSION['db_backup_flash'] = [
                'type' => 'success',
                'title' => 'Backup Berhasil',
                'text' => (string) ($res['message'] ?? 'Backup database berhasil dibuat.') . ' Metode: ' . (string) ($res['method'] ?? '-') . '.',
            ];
        } else {
            @logActivity($pdo, $actorName, 'Backup Database Gagal', mb_substr((string) ($res['message'] ?? 'Backup database gagal.'), 0, 400));
            $_SESSION['db_backup_flash'] = [
                'type' => 'danger',
                'title' => 'Backup Gagal',
                'text' => (string) ($res['message'] ?? 'Backup database gagal dibuat.'),
            ];
        }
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

<div class="row">
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-<?= $health === 'ok' ? 'success' : ($health === 'failed' ? 'danger' : 'secondary') ?> shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-<?= $health === 'ok' ? 'success' : ($health === 'failed' ? 'danger' : 'secondary') ?> text-uppercase mb-1">Status Backup</div>
                <div class="h5 mb-0 font-weight-bold text-gray-800">
                    <span class="badge badge-<?= htmlspecialchars($statusBadge, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($statusLabels[$health] ?? strtoupper($health), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="small text-muted mt-1">Terakhir dicoba: <?= htmlspecialchars($lastAttemptAt !== '' ? $lastAttemptAt : '-', ENT_QUOTES, 'UTF-8') ?></div>
                <?php if ($lastError !== ''): ?>
                    <div class="small text-danger mt-1" style="word-break: break-word;"><?= htmlspecialchars($lastError, ENT_QUOTES, 'UTF-8') ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-primary shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Backup Sukses Terakhir</div>
                <div class="h6 mb-0 font-weight-bold text-gray-800"><?= htmlspecialchars($lastSuccessAt !== '' ? $lastSuccessAt : 'Belum pernah', ENT_QUOTES, 'UTF-8') ?></div>
                <div class="small text-muted mt-1"><?= htmlspecialchars($lastFile !== '' ? $lastFile : 'Belum ada file backup.', ENT_QUOTES, 'UTF-8') ?><?= $lastMethod !== '' ? ' &middot; ' . htmlspecialchars($lastMethod, ENT_QUOTES, 'UTF-8') : '' ?></div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-info shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Jumlah Backup Tersimpan</div>
                <div class="h5 mb-0 font-weight-bold text-gray-800"><?= (int) $stats['count'] ?> file</div>
                <div class="small text-muted mt-1">Retensi otomatis: <?= (int) $settings['retention_count'] ?> file terbaru</div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-warning shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Total Ukuran Backup</div>
                <div class="h5 mb-0 font-weight-bold text-gray-800"><?= htmlspecialchars((string) $stats['total_size_label'], ENT_QUOTES, 'UTF-8') ?></div>
                <div class="small text-muted mt-1">Jadwal otomatis: <?= !empty($settings['enabled']) ? 'setiap ' . (int) $settings['interval_hours'] . ' jam' : 'nonaktif' ?></div>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-lg-7 mb-4">
        <div class="card shadow h-100">
            <div class="card-header">
                <h4>Backup Database</h4>
            </div>
            <div class="card-body d-flex flex-column">
                <p class="text-muted small mb-3">
                    Membuat salinan lengkap database SIMAD saat ini. File disimpan di folder <code>backups/database</code> yang diblokir dari akses web langsung.
                    Backup berisi data sensitif madrasah (termasuk hash kata sandi); unduh hanya di perangkat aman.
                </p>
                <form method="POST" action="" class="backup-now-form mb-3" data-message="Buat backup database sekarang? Proses dapat berjalan beberapa saat pada data besar.">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="action" value="backup_now">
                    <button type="submit" class="btn btn-primary">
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
        <div class="card shadow h-100">
            <div class="card-header">
                <h4>Pengaturan Backup Otomatis</h4>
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
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-save mr-1"></i> Simpan Pengaturan
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <div class="col-12">
        <div class="card">
            <div class="card-header">
                <h4>Riwayat File Backup</h4>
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
    document.querySelectorAll('form.js-confirm-backup, form.backup-now-form').forEach(function(form) {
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
});
</script>

</div>
        </div>
    </section>
</div>

<?php include '../templates/footer.php'; ?>
