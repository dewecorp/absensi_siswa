<?php
/**
 * SIMAD Update Center.
 *
 * Memeriksa rilis yang diizinkan Superadmin, memverifikasi tanda tangan dan
 * checksum, lalu memasang pembaruan dengan backup, maintenance mode, migrasi,
 * health check, dan rollback. Hanya untuk admin/teknisi.
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../features/update_client.php';

if (!isAuthorized(['admin'])) {
    redirect('../login.php');
}

$page_title = 'Update Center';
$message = null;
$check = null;
$result = null;

function simad_update_last_check_file(): string
{
    return simad_update_dirs()['work'] . '/last-check.json';
}

function simad_update_save_check(array $check): void
{
    simad_update_ensure_dirs();
    $check['checked_at'] = date('c');
    @file_put_contents(simad_update_last_check_file(), json_encode($check, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function simad_update_load_check(): ?array
{
    $file = simad_update_last_check_file();
    if (!is_file($file)) return null;
    $decoded = json_decode((string) file_get_contents($file), true);
    return is_array($decoded) ? $decoded : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $message = ['type' => 'danger', 'text' => 'Token keamanan tidak valid. Muat ulang halaman.'];
    } elseif (!simad_feature_credentials_configured()) {
        $message = ['type' => 'warning', 'text' => 'Kredensial instalasi belum diisi. Set SIMAD_FEATURE_SUPERADMIN, SIMAD_FEATURE_INSTALLATION_ID, dan SIMAD_FEATURE_API_SECRET.'];
    } else {
        $action = (string) ($_POST['action'] ?? '');
        try {
            if ($action === 'check') {
                $check = simad_update_check($pdo);
                simad_update_save_check($check);
                if (!$check['ok']) {
                    $message = ['type' => 'warning', 'text' => 'Pemeriksaan gagal: ' . ($check['message'] ?: ($check['error'] ?? 'tidak diketahui'))];
                } elseif (empty($check['release'])) {
                    $message = ['type' => 'info', 'text' => $check['message'] ?: 'Belum ada rilis yang diizinkan.'];
                } elseif (empty($check['release']['signature_verified'])) {
                    $message = ['type' => 'danger', 'text' => 'Rilis ditemukan, tetapi tanda tangan digital tidak valid. Pemasangan diblokir.'];
                } else {
                    $message = ['type' => 'success', 'text' => 'Rilis v' . $check['release']['version'] . ' tersedia dan tanda tangan terverifikasi.'];
                }
            } elseif ($action === 'install') {
                $stored = simad_update_load_check();
                if (!$stored || empty($stored['release'])) {
                    $message = ['type' => 'warning', 'text' => 'Periksa pembaruan terlebih dahulu sebelum memasang.'];
                } elseif (empty($stored['release']['signature_verified'])) {
                    $message = ['type' => 'danger', 'text' => 'Tanda tangan rilis belum terverifikasi. Pemasangan diblokir.'];
                } else {
                    $result = simad_update_apply($pdo, $stored['release']);
                    if (!empty($result['ok'])) {
                        $message = ['type' => 'success', 'text' => 'Pembaruan ke v' . $result['version'] . ' berhasil. Migrasi: ' . (int) ($result['migrations']['applied'] ?? 0) . ', file: ' . (int) ($result['files'] ?? 0) . '.'];
                        @unlink(simad_update_last_check_file());
                    } else {
                        $message = ['type' => 'danger', 'text' => 'Pembaruan gagal: ' . ($result['error'] ?? 'tidak diketahui') . '. Backup tetap tersimpan.'];
                    }
                }
            } elseif ($action === 'rollback') {
                $result = simad_update_rollback($pdo, '', '', null, simad_update_version(), 'Rollback manual dari Update Center.');
                $message = !empty($result['ok'])
                    ? ['type' => 'success', 'text' => 'Rollback selesai. File dipulihkan dari backup terakhir.']
                    : ['type' => 'danger', 'text' => 'Rollback gagal: ' . ($result['error'] ?? 'backup tidak ditemukan')];
            } else {
                $message = ['type' => 'warning', 'text' => 'Aksi tidak dikenal.'];
            }
        } catch (Throwable $e) {
            $message = ['type' => 'danger', 'text' => 'Proses gagal: ' . $e->getMessage()];
        }
    }
}

$stored = $check ?? simad_update_load_check();
$history = simad_update_history($pdo, 30);
$currentVersion = simad_update_version();
$maintenance = is_file(simad_update_dirs()['maintenance']);
$backupDir = simad_update_dirs()['backup'];
$backups = glob($backupDir . '/files-*.zip') ?: [];
rsort($backups);
$dbBackups = glob($backupDir . '/db-*.sql') ?: [];
rsort($dbBackups);

include '../templates/header.php';
include '../templates/sidebar.php';
?>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Update Center</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Update Center</div>
            </div>
        </div>

        <div class="section-body">
<div class="container-fluid px-0">

<div class="d-sm-flex align-items-center justify-content-between mb-4">
    <div>
        <p class="mb-0 text-muted small">Pembaruan daring bertanda tangan. Data madrasah, unggahan, dan konfigurasi tidak dihapus.</p>
    </div>
    <div class="mt-3 mt-sm-0 text-sm-right">
        <span class="badge badge-primary">Versi <?= htmlspecialchars($currentVersion, ENT_QUOTES, 'UTF-8') ?></span>
        <?php if ($maintenance): ?><span class="badge badge-warning ml-1">Maintenance aktif</span><?php endif; ?>
    </div>
</div>

<?php if ($message): ?>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var type = <?= json_encode((string) ($message['type'] ?? 'info')) ?>;
    var icon = type === 'danger' ? 'error' : (type === 'warning' ? 'warning' : (type === 'success' ? 'success' : 'info'));
    var title = type === 'danger' ? 'Gagal' : (type === 'warning' ? 'Perhatian' : (type === 'success' ? 'Berhasil' : 'Informasi'));
    Swal.fire({ icon: icon, title: title, text: <?= json_encode((string) ($message['text'] ?? ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>, confirmButtonText: 'OK' });
});
</script>
<?php endif; ?>

<?php if (!simad_feature_credentials_configured()): ?>
<div class="alert alert-warning">Kredensial instalasi belum lengkap. Pembaruan daring tidak dapat digunakan sebelum tiga environment variable berikut diisi dan cache fitur disinkronkan.</div>
<?php endif; ?>

<div class="card shadow mb-4">
    <div class="card-header py-3 d-flex align-items-center justify-content-between">
        <h6 class="m-0 font-weight-bold text-primary">Status Pembaruan</h6>
        <div>
            <form method="POST" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(appCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="check">
                <button type="submit" class="btn btn-sm btn-primary"><i class="fas fa-sync-alt mr-1"></i> Periksa Pembaruan</button>
            </form>
            <?php if ($backups): ?>
            <form method="POST" class="d-inline" onsubmit="return confirm('Rollback memulihkan file dari backup terakhir. Lanjutkan?');">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(appCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="rollback">
                <button type="submit" class="btn btn-sm btn-outline-danger"><i class="fas fa-undo mr-1"></i> Rollback</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
    <div class="card-body">
        <?php if (!$stored || empty($stored['release'])): ?>
            <p class="mb-1 text-muted">Belum ada rilis tersimpan. Klik <strong>Periksa Pembaruan</strong> untuk menghubungi Superadmin.</p>
            <?php if ($stored && !empty($stored['message'])): ?><p class="mb-0 small text-muted">Pesan server: <?= htmlspecialchars((string) $stored['message'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        <?php else: ?>
            <?php $release = $stored['release']; ?>
            <div class="row">
                <div class="col-md-7">
                    <h5 class="text-gray-800">v<?= htmlspecialchars((string) $release['version'], ENT_QUOTES, 'UTF-8') ?> — <?= htmlspecialchars((string) $release['name'], ENT_QUOTES, 'UTF-8') ?></h5>
                    <p class="mb-2 small text-muted">Rilis: <?= htmlspecialchars((string) ($release['release_date'] ?? '-'), ENT_QUOTES, 'UTF-8') ?> · Channel: <?= htmlspecialchars((string) ($release['channel'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></p>
                    <?php if (!empty($release['changelog'])): ?><p class="mb-2"><?= nl2br(htmlspecialchars((string) $release['changelog'], ENT_QUOTES, 'UTF-8')) ?></p><?php endif; ?>
                    <?php if (!empty($release['file']['checksum_sha256'])): ?><p class="mb-1 small"><strong>SHA-256:</strong> <code class="small"><?= htmlspecialchars((string) $release['file']['checksum_sha256'], ENT_QUOTES, 'UTF-8') ?></code></p><?php endif; ?>
                    <p class="mb-0 small">
                        Tanda tangan:
                        <?php if (!empty($release['signature_verified'])): ?><span class="badge badge-success">Terverifikasi</span>
                        <?php else: ?><span class="badge badge-danger">Tidak valid</span><?php endif; ?>
                        <?php if (!empty($release['is_mandatory'])): ?><span class="badge badge-danger ml-1">Wajib</span><?php endif; ?>
                    </p>
                </div>
                <div class="col-md-5 text-md-right">
                    <?php if (!empty($stored['policy'])): ?>
                    <p class="mb-1 small text-muted">Kebijakan: <strong><?= htmlspecialchars((string) ($stored['policy']['name'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></strong></p>
                    <p class="mb-2 small text-muted">Hak update: <?= htmlspecialchars((string) ($stored['policy']['entitlement'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                    <?php if (!empty($release['signature_verified'])): ?>
                    <form method="POST" onsubmit="return confirm('Pasang pembaruan v<?= htmlspecialchars((string) $release['version'], ENT_QUOTES, 'UTF-8') ?>? Sistem akan backup, masuk maintenance, dan menjalankan migrasi.');">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(appCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="action" value="install">
                        <button type="submit" class="btn btn-success"><i class="fas fa-download mr-1"></i> Pasang Pembaruan</button>
                    </form>
                    <?php else: ?>
                    <button type="button" class="btn btn-secondary" disabled>Tanda tangan tidak valid</button>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>
</div>

<div class="row">
    <div class="col-lg-8">
        <div class="card shadow mb-4">
            <div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary">Riwayat Pembaruan</h6></div>
            <div class="card-body p-0">
                <?php if (!$history): ?>
                    <p class="p-3 mb-0 text-muted">Belum ada riwayat pembaruan.</p>
                <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead><tr><th>Waktu</th><th>Versi</th><th>Aksi</th><th>Status</th><th>Verifikasi</th><th>Health</th></tr></thead>
                        <tbody>
                        <?php foreach ($history as $row): ?>
                            <tr>
                                <td class="small text-muted"><?= htmlspecialchars((string) $row['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="small"><?= htmlspecialchars((string) ($row['from_version'] ?: '-'), ENT_QUOTES, 'UTF-8') ?> &rarr; <?= htmlspecialchars((string) ($row['version'] ?: '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="small"><?= htmlspecialchars(ucfirst((string) $row['action']), ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="small"><?= htmlspecialchars((string) $row['status'], ENT_QUOTES, 'UTF-8') ?></td>
                                <td class="small">
                                    <span class="badge badge-<?= $row['signature_verified'] ? 'success' : 'secondary' ?>">Sig</span>
                                    <span class="badge badge-<?= $row['checksum_verified'] ? 'success' : 'secondary' ?>">SHA</span>
                                </td>
                                <td class="small"><?= htmlspecialchars((string) ($row['health_status'] ?: '-'), ENT_QUOTES, 'UTF-8') ?></td>
                            </tr>
                            <?php if (!empty($row['message'])): ?>
                            <tr><td colspan="6" class="small text-muted pt-0"><?= htmlspecialchars((string) $row['message'], ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card shadow mb-4">
            <div class="card-header py-3"><h6 class="m-0 font-weight-bold text-primary">Backup Terakhir</h6></div>
            <div class="card-body small">
                <?php if (!$backups): ?>
                    <p class="mb-0 text-muted">Belum ada backup file.</p>
                <?php else: ?>
                    <p class="mb-1"><strong>File:</strong><br><span class="text-muted text-break"><?= htmlspecialchars(basename($backups[0]), ENT_QUOTES, 'UTF-8') ?></span></p>
                <?php endif; ?>
                <?php if ($dbBackups): ?>
                    <p class="mb-0"><strong>Database:</strong><br><span class="text-muted text-break"><?= htmlspecialchars(basename($dbBackups[0]), ENT_QUOTES, 'UTF-8') ?></span></p>
                <?php endif; ?>
                <hr>
                <p class="mb-0 text-muted">Backup disimpan di <code>backups/updates</code> dan tidak dihapus otomatis.</p>
            </div>
        </div>
    </div>
</div>

        </div><!-- /.container-fluid -->
        </div><!-- /.section-body -->
    </section>
</div><!-- /.main-content -->

<?php include '../templates/footer.php'; ?>
