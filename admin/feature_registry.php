<?php
/**
 * Status registry fitur lokal + sinkronisasi bertanda tangan ke Superadmin.
 * Halaman ini tidak masuk paket komersial; hanya untuk admin/teknisi.
 */

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../features/bootstrap.php';
simad_features_boot($pdo);

if (!isAuthorized(['admin'])) {
    redirect('../login.php');
}

$page_title = 'Registry Fitur';
$message = null;
$syncResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['sync_features'])) {
    if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $message = ['type' => 'danger', 'text' => 'Token keamanan tidak valid. Muat ulang halaman.'];
    } elseif (!simad_feature_credentials_configured()) {
        $message = ['type' => 'warning', 'text' => 'Kredensial instalasi belum diisi. Set SIMAD_FEATURE_SUPERADMIN, SIMAD_FEATURE_INSTALLATION_ID, dan SIMAD_FEATURE_API_SECRET di server.'];
    } else {
        try {
            $syncResult = simad_feature_sync($pdo);
            $manifestOk = !empty($syncResult['manifest']['ok']);
            $configOk = !empty($syncResult['config']['ok']);
            if ($manifestOk && $configOk) {
                $message = ['type' => 'success', 'text' => 'Manifest fitur terkirim dan konfigurasi paket terbaru berhasil diverifikasi.'];
            } else {
                $parts = [];
                if (!$manifestOk) $parts[] = 'manifest: ' . ($syncResult['manifest']['error'] ?? 'gagal');
                if (!$configOk) $parts[] = 'konfigurasi: ' . ($syncResult['config']['error'] ?? 'gagal');
                $message = ['type' => 'warning', 'text' => 'Sinkronisasi belum lengkap — ' . implode('; ', $parts) . '.'];
            }
        } catch (Throwable $e) {
            $message = ['type' => 'danger', 'text' => 'Sinkronisasi gagal: ' . $e->getMessage()];
        }
    }
}

$status = simad_feature_status();
$features = simad_feature_registry_all($pdo);
$meta = static function (string $key) use ($pdo): string {
    return (string) (simad_feature_registry_meta_get($pdo, $key) ?? '');
};
$entitled = array_map('strtolower', $status['features'] ?? []);
$package = is_array($status['package'] ?? null) ? $status['package'] : null;

include '../templates/header.php';
include '../templates/sidebar.php';
?>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Registry Fitur</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Registry Fitur</div>
            </div>
        </div>

        <div class="section-body">
<div class="container-fluid px-0">

<div class="d-sm-flex align-items-center justify-content-between mb-4">
    <div>
        <p class="mb-0 text-muted small">Identitas fitur memakai kode permanen. Nama menu boleh berubah tanpa menghapus kode.</p>
    </div>
    <form method="POST" class="mt-3 mt-sm-0">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(appCsrfToken(), ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit" name="sync_features" value="1" class="btn btn-primary" <?= simad_feature_credentials_configured() ? '' : 'disabled' ?>>
            <i class="fas fa-sync-alt mr-1"></i> Sinkronisasi sekarang
        </button>
    </form>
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

<div class="row">
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-primary shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Konfigurasi</div>
                <div class="h5 mb-0 font-weight-bold text-gray-800"><?= $status['config_version'] !== null ? 'v' . (int) $status['config_version'] : 'Belum tersedia' ?></div>
                <div class="small text-muted mt-1"><?= !empty($status['valid']) ? 'Terverifikasi &amp; valid' : 'Tidak valid / kedaluwarsa' ?></div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-success shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Paket aktif</div>
                <div class="h6 mb-0 font-weight-bold text-gray-800"><?= htmlspecialchars($package['name'] ?? 'Belum ada', ENT_QUOTES, 'UTF-8') ?></div>
                <div class="small text-muted mt-1"><?= (int) ($status['feature_count'] ?? 0) ?> fitur diberikan</div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-info shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Manifest lokal</div>
                <div class="h5 mb-0 font-weight-bold text-gray-800"><?= count($features) ?></div>
                <div class="small text-muted mt-1"><?= htmlspecialchars($meta('manifest_version') !== '' ? 'versi ' . $meta('manifest_version') : 'belum disinkronkan', ENT_QUOTES, 'UTF-8') ?></div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6 mb-4">
        <div class="card border-left-warning shadow h-100 py-2">
            <div class="card-body">
                <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Cache konfigurasi</div>
                <div class="h6 mb-0 font-weight-bold text-gray-800"><?= $status['age_days'] !== null ? (int) $status['age_days'] . ' hari' : '—' ?></div>
                <div class="small text-muted mt-1">Batas offline <?= (int) $status['max_age_days'] ?> hari</div>
            </div>
        </div>
    </div>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3 d-flex align-items-center justify-content-between">
        <h6 class="m-0 font-weight-bold text-primary">Status teknis</h6>
        <span class="small text-muted">Enforcement: <?= $status['enforce'] ? 'aktif' : 'nonaktif' ?></span>
    </div>
    <div class="card-body">
        <dl class="row mb-0 small">
            <dt class="col-sm-3">Kredensial</dt><dd class="col-sm-9"><?= $status['credentials_configured'] ? 'Terisi' : 'Belum diisi (mode instalasi lama)' ?></dd>
            <dt class="col-sm-3">Error terakhir</dt><dd class="col-sm-9"><?= htmlspecialchars($meta('last_error') !== '' ? $meta('last_error') : 'Tidak ada', ENT_QUOTES, 'UTF-8') ?></dd>
            <dt class="col-sm-3">Config checksum</dt><dd class="col-sm-9"><code><?= htmlspecialchars($meta('config_checksum') !== '' ? $meta('config_checksum') : '—', ENT_QUOTES, 'UTF-8') ?></code></dd>
            <dt class="col-sm-3">Konfigurasi diambil</dt><dd class="col-sm-9"><?= htmlspecialchars($meta('config_fetched_at') !== '' ? $meta('config_fetched_at') : '—', ENT_QUOTES, 'UTF-8') ?></dd>
            <dt class="col-sm-3">Manifest terkirim</dt><dd class="col-sm-9"><?= htmlspecialchars($meta('manifest_synced_at') !== '' ? $meta('manifest_synced_at') : '—', ENT_QUOTES, 'UTF-8') ?></dd>
        </dl>
        <?php if (!empty($status['error'])): ?>
            <div class="alert alert-warning mt-3 mb-0 small">Cache tidak dapat dipakai: <code><?= htmlspecialchars((string) $status['error'], ENT_QUOTES, 'UTF-8') ?></code></div>
        <?php endif; ?>
    </div>
</div>

<div class="card shadow mb-4">
    <div class="card-header py-3">
        <h6 class="m-0 font-weight-bold text-primary">Katalog fitur SIMAD (<?= count($features) ?>)</h6>
    </div>
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0">
                <thead class="thead-light">
                <tr>
                    <th class="pl-3">Kode</th>
                    <th>Nama</th>
                    <th>Kategori / modul</th>
                    <th>Versi</th>
                    <th>Status lokal</th>
                    <th>Dalam paket</th>
                    <th class="pr-3">Terakhir terlihat</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($features as $feature): ?>
                    <tr>
                        <td class="pl-3"><code><?= htmlspecialchars($feature['code'], ENT_QUOTES, 'UTF-8') ?></code></td>
                        <td>
                            <div class="font-weight-bold text-gray-800"><?= htmlspecialchars($feature['name'], ENT_QUOTES, 'UTF-8') ?></div>
                            <div class="small text-muted"><?= htmlspecialchars((string) ($feature['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                        </td>
                        <td class="small"><?= htmlspecialchars(($feature['category'] ?: '—') . ' / ' . ($feature['module'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="small"><?= htmlspecialchars((string) ($feature['version'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><span class="badge badge-<?= $feature['status'] === 'active' ? 'success' : 'secondary' ?>"><?= htmlspecialchars((string) $feature['status'], ENT_QUOTES, 'UTF-8') ?></span></td>
                        <td>
                            <?php if (in_array(strtolower($feature['code']), $entitled, true)): ?>
                                <span class="badge badge-success">Ya</span>
                            <?php else: ?>
                                <span class="badge badge-light text-muted">Tidak</span>
                            <?php endif; ?>
                        </td>
                        <td class="small pr-3"><?= htmlspecialchars((string) ($feature['last_seen_at'] ?: '—'), ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<div class="alert alert-info small">
    Fitur yang tidak tersedia diblokir di server, termasuk akses langsung melalui URL atau endpoint API.
    Instalasi tetap memakai cache konfigurasi terakhir saat API Superadmin sementara tidak dapat dihubungi,
    paling lama <?= (int) $status['max_age_days'] ?> hari.
</div>

        </div><!-- /.container-fluid -->
        </div><!-- /.section-body -->
    </section>
</div><!-- /.main-content -->

<?php include '../templates/footer.php'; ?>
