<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../features/license.php';
require_once __DIR__ . '/../features/bootstrap.php';
simad_features_boot($pdo);

if (!isAuthorized(['admin', 'kepala_madrasah', 'tata_usaha'])) {
    redirect('../login.php');
}

$userLevel = getUserLevel();
$canManage = in_array($userLevel, ['admin'], true); // penggantian/aktivasi/sinkronisasi manual: admin saja
$canViewSensitiveConnection = in_array($userLevel, ['admin', 'kepala_madrasah', 'tata_usaha'], true);

$page_title = 'Lisensi & Aktivasi';
$csrf = appCsrfToken();
$message = null;

function simad_license_redirect_self(array $params = []): void
{
    $base = 'lisensi.php';
    $sessionType = $_GET['session_type'] ?? ($_POST['session_type'] ?? '');
    if (is_string($sessionType) && $sessionType !== '' && !isset($params['session_type'])) {
        $params['session_type'] = $sessionType;
    }
    if ($params) $base .= '?' . http_build_query($params);
    header('Location: ' . $base);
    exit;
}

// POST actions (admin only)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION['license_flash'] = ['type' => 'danger', 'text' => 'Token keamanan tidak valid. Muat ulang halaman.'];
        simad_license_redirect_self();
    }
    if (!$canManage) {
        simad_license_audit($pdo, 'unauthorized_action', 'failed', 'Aksi lisensi ditolak untuk level: ' . $userLevel);
        $_SESSION['license_flash'] = ['type' => 'danger', 'text' => 'Anda tidak memiliki hak untuk melakukan tindakan ini.'];
        simad_license_redirect_self();
    }

    $actor = simad_license_actor();
    try {
        if ($action === 'save_endpoint') {
            $superadminBase = trim((string) ($_POST['superadmin_base'] ?? ''));
            $superadminBase = rtrim($superadminBase, '/');
            if ($superadminBase !== '' && !preg_match('#^https?://#i', $superadminBase)) {
                $_SESSION['license_flash'] = ['type' => 'danger', 'text' => 'URL Superadmin harus diawali http:// atau https://'];
                simad_license_redirect_self();
            }
            $row = simad_license_ensure_installation($pdo);
            $local = simad_license_local_read();
            $local['superadmin_base'] = $superadminBase;

            $domain = trim((string) ($_POST['domain'] ?? ''));
            if ($domain !== '') {
                $domain = preg_replace('#^https?://#i', '', $domain);
                $domain = trim((string) $domain, "/ \t\n\r\0\x0B");
                $local['domain'] = $domain;
            }

            // Installation ID boleh disamakan dengan Superadmin HANYA jika belum aktif/terdaftar.
            $canChangeInstallId = !in_array(strtolower((string) ($row['status'] ?? '')), ['active', 'trial', 'grace_period'], true)
                && empty($row['registered_at'])
                && empty($row['activated_at']);
            $postedInstallId = strtoupper(trim((string) ($_POST['installation_id'] ?? '')));
            if ($postedInstallId !== '' && $canChangeInstallId) {
                if (!preg_match('/^[A-Z0-9\-]{6,100}$/', $postedInstallId)) {
                    $_SESSION['license_flash'] = ['type' => 'danger', 'text' => 'Format Installation ID tidak valid. Gunakan huruf/angka/tanda minus.'];
                    simad_license_redirect_self();
                }
                $local['installation_id'] = $postedInstallId;
            }

            // pastikan identitas tetap ada
            if (empty($local['installation_id'])) $local['installation_id'] = (string) ($row['installation_id'] ?? '');
            if (empty($local['client_id'])) $local['client_id'] = (string) ($row['client_id'] ?? '');
            $ok = simad_license_local_write($local);

            $dbFields = ['superadmin_base' => ($superadminBase !== '' ? $superadminBase : null), 'updated_at' => simad_license_now()];
            $set = ['superadmin_base = ?', 'updated_at = ?'];
            $params = [$dbFields['superadmin_base'], $dbFields['updated_at']];
            if ($domain !== '') { $set[] = 'domain = ?'; $params[] = $domain; }
            if ($postedInstallId !== '' && $canChangeInstallId && preg_match('/^[A-Z0-9\-]{6,100}$/', $postedInstallId)) {
                $set[] = 'installation_id = ?'; $params[] = $postedInstallId;
            }
            $params[] = 1;
            $pdo->prepare("UPDATE tb_app_license SET " . implode(', ', $set) . " WHERE id = 1")->execute($params);

            simad_feature_client_config(true);
            simad_license_audit($pdo, 'superadmin_endpoint_saved', $ok ? 'success' : 'failed', 'Konfigurasi endpoint/domain instalasi diperbarui.', $actor);
            $_SESSION['license_flash'] = [
                'type' => $ok ? 'success' : 'danger',
                'text' => $ok ? 'Konfigurasi endpoint Superadmin berhasil disimpan.' : 'Gagal menyimpan konfigurasi endpoint Superadmin.'
            ];
        } elseif ($action === 'activate') {
            $licenseKey = trim((string) ($_POST['license_key'] ?? ''));
            $confirm = trim((string) ($_POST['confirm_replace'] ?? ''));
            $row = simad_license_ensure_installation($pdo);
            $alreadyActive = in_array(strtolower((string) ($row['status'] ?? '')), ['active', 'trial', 'grace_period'], true) && !empty($row['license_key_masked']);
            if ($alreadyActive && $confirm !== 'YES') {
                $_SESSION['license_flash'] = ['type' => 'warning', 'text' => 'Konfirmasi penggantian lisensi diperlukan sebelum melanjutkan.'];
                simad_license_redirect_self();
            }
            if ($alreadyActive) {
                simad_license_audit($pdo, 'license_replace_requested', 'success', 'Permintaan penggantian lisensi diajukan.', $actor);
            }
            $overrideInstallId = strtoupper(trim((string) ($_POST['installation_id'] ?? '')));
            $overrideDomain = trim((string) ($_POST['domain'] ?? ''));
            $res = simad_license_activate($pdo, $licenseKey, $actor, $overrideInstallId, $overrideDomain);
            $_SESSION['license_flash'] = [
                'type' => $res['ok'] ? 'success' : 'danger',
                'text' => $res['message'] ?? ($res['ok'] ? 'Aktivasi berhasil.' : 'Aktivasi gagal.'),
            ];
        } elseif ($action === 'sync') {
            $res = simad_license_sync($pdo, $actor, true);
            // Jika sync lisensi gagal tapi pull feature config berhasil, tetap beri info.
            $text = $res['message'] ?? ($res['ok'] ? 'Sinkronisasi berhasil.' : 'Sinkronisasi gagal.');
            if (!$res['ok'] && !empty($res['feature_sync']['ok'])) {
                $text .= ' Namun konfigurasi paket/fitur berhasil diperbarui dari cache server.';
            }
            $_SESSION['license_flash'] = ['type' => $res['ok'] ? 'success' : 'warning', 'text' => $text];
        } elseif ($action === 'heartbeat') {
            $res = simad_license_heartbeat($pdo, true);
            $text = $res['message'] ?? ($res['ok'] ? 'Heartbeat terkirim.' : 'Heartbeat gagal dikirim.');
            if (!empty($res['ok']) && array_key_exists('recorded', $res)) {
                $text .= !empty($res['recorded'])
                    ? ' Riwayat monitoring disimpan.'
                    : ' Consent monitoring belum aktif, riwayat tidak disimpan.';
            }
            $_SESSION['license_flash'] = ['type' => $res['ok'] ? 'success' : 'warning', 'text' => $text];
        } elseif ($action === 'save_monitoring') {
            $enabled = isset($_POST['monitoring_consent']) && (string) $_POST['monitoring_consent'] === '1';
            simad_license_set_monitoring_consent($pdo, $enabled);
            simad_license_audit($pdo, 'monitoring_consent_changed', 'success', $enabled ? 'Consent monitoring operasional diaktifkan.' : 'Consent monitoring operasional dimatikan.', $actor);
            $res = simad_license_heartbeat($pdo, true);
            $text = $enabled
                ? 'Consent monitoring disimpan. Metadata operasional akan dikirim melalui heartbeat.'
                : 'Consent monitoring dimatikan. Riwayat heartbeat tidak lagi disimpan di Superadmin.';
            if (empty($res['ok'])) {
                $text .= ' Heartbeat belum terkirim: ' . (string) ($res['message'] ?? 'gagal.');
            } else {
                $text .= ' Heartbeat terkirim ke Superadmin.';
            }
            $_SESSION['license_flash'] = ['type' => $res['ok'] ? 'success' : 'warning', 'text' => $text];
        } elseif ($action === 'check_connection') {
            $res = simad_license_check_connection($pdo);
            $_SESSION['license_flash'] = ['type' => $res['ok'] ? 'success' : 'warning', 'text' => $res['message'] ?? ($res['ok'] ? 'Koneksi berhasil.' : 'Koneksi gagal.')];
        } else {
            $_SESSION['license_flash'] = ['type' => 'warning', 'text' => 'Aksi tidak dikenal.'];
        }
    } catch (Throwable $e) {
        error_log('Lisensi action error: ' . $e->getMessage());
        simad_license_audit($pdo, 'license_action_error', 'failed', 'Kesalahan internal saat memproses aksi lisensi.', $actor ?? null);
        $_SESSION['license_flash'] = ['type' => 'danger', 'text' => 'Terjadi kesalahan saat memproses permintaan. Silakan coba lagi.'];
    }
    simad_license_redirect_self();
}

if (!empty($_SESSION['license_flash'])) {
    $message = $_SESSION['license_flash'];
    unset($_SESSION['license_flash']);
}

$status = simad_license_status($pdo);
$inst = $status['installation'];
$lic = $status['license'];
$conn = $status['connection'];
$featureStatus = $status['feature_status'];
$row = simad_license_get_installation_row($pdo) ?: [];
$monitoringConsent = (int) ($row['monitoring_consent'] ?? 0) === 1;
$rowDomain = trim((string) ($row['domain'] ?? (simad_license_local_read()['domain'] ?? ($_SERVER['HTTP_HOST'] ?? ''))));
$features = function_exists('simad_feature_registry_all') ? simad_feature_registry_all($pdo) : [];
$entitled = array_map('strtolower', array_map('strval', $featureStatus['features'] ?? []));
$audits = $canManage ? simad_license_recent_audits($pdo, 15) : [];
$canShowExpiry = !empty($lic['show_expiry']);
$isActiveLike = in_array(strtolower((string) $lic['status']), ['active', 'trial', 'grace_period'], true);
$superadminConfigured = trim((string) $conn['superadmin_base']) !== '';

$badgeMap = [
    'active' => 'success',
    'pending_activation' => 'secondary',
    'pending_payment' => 'warning',
    'expired' => 'danger',
    'suspended' => 'danger',
    'revoked' => 'dark',
    'invalid' => 'danger',
    'trial' => 'info',
    'grace_period' => 'warning',
];
$statusBadge = $badgeMap[strtolower((string) $lic['status'])] ?? 'secondary';

include __DIR__ . '/../templates/header.php';
include __DIR__ . '/../templates/sidebar.php';
?>

<style>
.license-page .info-label { font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: #858796; font-weight: 700; margin-bottom: .2rem; }
.license-page .info-value { font-size: .95rem; color: #3a3b45; font-weight: 600; word-break: break-word; }
.license-page .info-box { padding: .75rem 0; border-bottom: 1px solid #f1f1f4; }
.license-page .info-box:last-child { border-bottom: 0; }
.license-page .feature-pill { display:inline-flex; align-items:center; gap:.35rem; padding:.25rem .6rem; border-radius:999px; font-size:.72rem; font-weight:600; }
.license-page .feature-pill.on { background:#eaf7ee; color:#1f7a3f; }
.license-page .feature-pill.off { background:#f8f9fc; color:#858796; }
.license-page .skeleton-note { font-size: .78rem; color: #858796; }
.license-page .card { border: 1px solid #e9edf5; border-radius: 16px; box-shadow: 0 8px 24px rgba(20, 35, 70, .06); }
.license-page .card-header { background: #fff; border-bottom: 1px solid #f0f3f8; border-radius: 16px 16px 0 0; padding: 1rem 1.25rem; }
.license-page .card-header h6 { font-size: .95rem; letter-spacing: .01em; }
.license-page .info-label { color: #8a93a6; }
.license-page .info-value { color: #1f2a44; }
.license-page .info-box { border-bottom-color: #f1f4f9; }
.license-page .table thead th { border-top: 0; border-bottom: 1px solid #e9edf5; background: #f7f9fc; color: #7b8499; font-size: .68rem; letter-spacing: .06em; text-transform: uppercase; font-weight: 700; }
.license-page .table td { border-top: 1px solid #f2f4f9; vertical-align: middle; }
.license-page .table-hover tbody tr:hover { background: #f8faff; }
.license-page .badge { border-radius: 999px; padding: .42em .7em; font-weight: 600; letter-spacing: .01em; }
.license-page .btn { border-radius: 10px; font-weight: 600; }
.license-page .form-control { border-radius: 10px; border-color: #e1e6f0; }
.license-page .form-control:focus { border-color: #b9c6ff; box-shadow: 0 0 0 .2rem rgba(78, 115, 223, .12); }
.license-page .feature-pill { padding: .3rem .7rem; }
.license-page .license-panel-card { display: flex; flex-direction: column; }
.license-page .license-panel-card > .card-body { min-height: 0; }
.license-page .license-scroll { max-height: 460px; overflow-y: auto; }
.license-page .license-scroll thead th,
.license-page .license-package-scroll thead th { position: sticky; top: 0; z-index: 2; background: #f7f9fc; }
.license-page .license-panel-card > .card-body,
.license-page .license-scroll,
.license-page .license-package-scroll {
    scrollbar-width: thin;
    scrollbar-color: #c6ccda transparent;
    scroll-behavior: smooth;
    overscroll-behavior: contain;
    -webkit-overflow-scrolling: touch;
}
.license-page .license-panel-card > .card-body::-webkit-scrollbar,
.license-page .license-scroll::-webkit-scrollbar,
.license-page .license-package-scroll::-webkit-scrollbar { width: 8px; height: 8px; }
.license-page .license-panel-card > .card-body::-webkit-scrollbar-track,
.license-page .license-scroll::-webkit-scrollbar-track,
.license-page .license-package-scroll::-webkit-scrollbar-track { background: transparent; }
.license-page .license-panel-card > .card-body::-webkit-scrollbar-thumb,
.license-page .license-scroll::-webkit-scrollbar-thumb,
.license-page .license-package-scroll::-webkit-scrollbar-thumb { background: #c6ccda; border-radius: 999px; border: 2px solid #fff; }
.license-page .license-panel-card > .card-body::-webkit-scrollbar-thumb:hover,
.license-page .license-scroll::-webkit-scrollbar-thumb:hover,
.license-page .license-package-scroll::-webkit-scrollbar-thumb:hover { background: #9aa3b5; }
.license-page .license-panel-card > .card-body::-webkit-scrollbar-corner,
.license-page .license-scroll::-webkit-scrollbar-corner,
.license-page .license-package-scroll::-webkit-scrollbar-corner { background: transparent; }
@media (min-width: 1200px) {
    .license-page .license-panel-row > [class*="col-"] { display: flex; }
    .license-page .license-panel-card { width: 100%; height: clamp(460px, 58vh, 600px); }
    .license-page .license-panel-card > .card-body { flex: 1 1 auto; overflow-y: auto; overflow-x: hidden; }
    .license-page .license-package-scroll { overflow: visible; max-height: none; }
}
@media (max-width: 1199.98px) {
    .license-page .license-package-scroll { max-height: 440px; overflow-y: auto; overflow-x: auto; }
}
</style>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Lisensi &amp; Aktivasi</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Lisensi &amp; Aktivasi</div>
            </div>
        </div>

        <div class="section-body">
<div class="container-fluid px-0 license-page">
    <div class="d-sm-flex align-items-center justify-content-between mb-4">
        <div>
            <p class="mb-0 text-muted small">Informasi lisensi, identitas instalasi, dan status koneksi Superadmin SIMAD.</p>
        </div>
        <?php if ($canManage): ?>
        <div class="mt-3 mt-sm-0">
            <form method="POST" class="d-inline" id="formHeartbeat">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="heartbeat">
                <button type="submit" class="btn btn-outline-primary btn-sm" <?= $superadminConfigured ? '' : 'disabled' ?>>
                    <i class="fas fa-heartbeat mr-1"></i> Kirim Heartbeat
                </button>
            </form>
            <form method="POST" class="d-inline" id="formCheckConnection">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="check_connection">
                <button type="submit" class="btn btn-outline-secondary btn-sm" <?= $superadminConfigured ? '' : 'disabled' ?>>
                    <i class="fas fa-plug mr-1"></i> Periksa Koneksi
                </button>
            </form>
            <form method="POST" class="d-inline ml-1" id="formSyncLicense">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="sync">
                <button type="submit" class="btn btn-primary btn-sm" <?= $superadminConfigured ? '' : 'disabled' ?>>
                    <i class="fas fa-sync-alt mr-1"></i> Sinkronkan Sekarang
                </button>
            </form>
        </div>
        <?php endif; ?>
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

    <?php if (!$superadminConfigured && $canManage): ?>
        <div class="alert alert-warning">
            <i class="fas fa-exclamation-triangle mr-1"></i>
            URL Superadmin belum dikonfigurasi. Set environment variable <code>SIMAD_FEATURE_SUPERADMIN</code> di server, atau simpan melalui proses aktivasi yang mengembalikan konfigurasi server. Identitas instalasi lokal tetap dibuat otomatis.
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-xl-4 col-lg-5 mb-4">
            <div class="card shadow h-100">
                <div class="card-header py-3 d-flex align-items-center justify-content-between">
                    <h6 class="m-0 font-weight-bold text-primary">Informasi Instalasi</h6>
                    <span class="badge badge-<?= !empty($inst['is_registered']) ? 'success' : 'secondary' ?>"><?= !empty($inst['is_registered']) ? 'Terdaftar' : 'Belum terdaftar' ?></span>
                </div>
                <div class="card-body">
                    <div class="info-box">
                        <div class="info-label">Nama Madrasah/Lembaga</div>
                        <div class="info-value"><?= htmlspecialchars((string) $inst['institution_name'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Installation ID</div>
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="info-value mr-2" id="installationIdValue"><?= htmlspecialchars((string) $inst['installation_id'], ENT_QUOTES, 'UTF-8') ?></div>
                            <button type="button" class="btn btn-light btn-sm border" id="btnCopyInstallationId" title="Salin Installation ID">
                                <i class="far fa-copy"></i>
                            </button>
                        </div>
                        <div class="skeleton-note mt-1">ID ini dibuat otomatis, unik, dan permanen untuk instalasi ini.</div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Client ID</div>
                        <div class="info-value"><?= htmlspecialchars((string) ($inst['client_id'] ?: '-'), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Tanggal Instalasi</div>
                        <div class="info-value"><?= !empty($inst['installed_at']) ? htmlspecialchars(date('d M Y H:i', strtotime((string) $inst['installed_at'])), ENT_QUOTES, 'UTF-8') : '-' ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Versi SIMAD</div>
                        <div class="info-value"><?= htmlspecialchars((string) $inst['app_version'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Domain</div>
                        <div class="info-value"><?= htmlspecialchars((string) ($rowDomain ?: ($_SERVER['HTTP_HOST'] ?? '-')), ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Jenis Instalasi</div>
                        <div class="info-value"><?= strtolower((string) $inst['installation_type']) === 'cloud' ? 'Cloud' : 'Self-hosted' ?></div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-xl-8 col-lg-7 mb-4">
            <div class="card shadow h-100">
                <div class="card-header py-3 d-flex align-items-center justify-content-between">
                    <h6 class="m-0 font-weight-bold text-primary">Informasi Lisensi</h6>
                    <span class="badge badge-<?= $statusBadge ?> px-3 py-2"><?= htmlspecialchars((string) $lic['status_label'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="card-body">
                    <div class="row">
                        <div class="col-md-6">
                            <div class="info-box">
                                <div class="info-label">License Key / Token</div>
                                <div class="info-value"><?= htmlspecialchars((string) ($lic['license_key_masked'] ?: 'Belum ada lisensi'), ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                            <?php if (!empty($row['license_number'])): ?>
                            <div class="info-box">
                                <div class="info-label">Nomor Lisensi</div>
                                <div class="info-value"><?= htmlspecialchars((string) $row['license_number'], ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                            <?php endif; ?>
                            <div class="info-box">
                                <div class="info-label">Jenis Lisensi</div>
                                <div class="info-value"><?= htmlspecialchars((string) $lic['type_label'], ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                            <div class="info-box">
                                <div class="info-label">Nama Paket</div>
                                <div class="info-value"><?= htmlspecialchars((string) ($lic['package_name'] ?: '-'), ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                            <div class="info-box">
                                <div class="info-label">Status Pembayaran</div>
                                <div class="info-value"><?= htmlspecialchars((string) ($lic['payment_status'] ?: '-'), ENT_QUOTES, 'UTF-8') ?></div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="info-box">
                                <div class="info-label">Tanggal Aktivasi</div>
                                <div class="info-value"><?php $activationAt = $lic['activated_at'] ?: ($lic['registered_at'] ?? null); ?><?= !empty($activationAt) ? htmlspecialchars(date('d M Y H:i', strtotime((string) $activationAt)), ENT_QUOTES, 'UTF-8') : '-' ?></div>
                            </div>
                            <div class="info-box">
                                <div class="info-label">Tanggal Mulai Berlaku</div>
                                <div class="info-value"><?= !empty($lic['starts_at']) ? htmlspecialchars(date('d M Y', strtotime((string) $lic['starts_at'])), ENT_QUOTES, 'UTF-8') : '-' ?></div>
                            </div>
                            <?php if ($canShowExpiry): ?>
                            <div class="info-box">
                                <div class="info-label">Tanggal Berakhir</div>
                                <div class="info-value"><?= !empty($lic['ends_at']) ? htmlspecialchars(date('d M Y', strtotime((string) $lic['ends_at'])), ENT_QUOTES, 'UTF-8') : '-' ?></div>
                            </div>
                            <?php endif; ?>
                            <div class="info-box">
                                <div class="info-label">Hak Pembaruan Aplikasi</div>
                                <div class="info-value">
                                    <?php if ($lic['update_entitled'] === null || $lic['update_entitled'] === ''): ?>
                                        -
                                    <?php elseif (!empty($lic['update_entitled'])): ?>
                                        <span class="text-success"><i class="fas fa-check-circle mr-1"></i>Termasuk</span>
                                        <?php if (!empty($lic['update_expires_at']) && $canShowExpiry): ?>
                                            <span class="text-muted small">(sampai <?= htmlspecialchars(date('d M Y', strtotime((string) $lic['update_expires_at'])), ENT_QUOTES, 'UTF-8') ?>)</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted"><i class="fas fa-minus-circle mr-1"></i>Tidak termasuk</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="info-box">
                                <div class="info-label">Batas Pengguna</div>
                                <div class="info-value"><?= !empty($lic['user_limit']) ? htmlspecialchars((string) $lic['user_limit']) . ' pengguna' : '-' ?></div>
                            </div>
                        </div>
                    </div>

                    <?php if ($canManage): ?>
                    <hr>
                    <div class="mt-2">
                        <h6 class="font-weight-bold text-gray-800 mb-2"><?= $isActiveLike ? 'Ganti / Aktivasi Ulang Lisensi' : 'Aktivasi Lisensi' ?></h6>
                        <p class="small text-muted mb-3">Masukkan <strong>Token Aktivasi</strong> dari Superadmin. Installation ID dan domain harus sama persis dengan data di Superadmin. Secret/API key akan diterima otomatis dari server (tidak diinput manual).</p>
                        <form method="POST" id="formActivateLicense" autocomplete="off">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="activate">
                            <input type="hidden" name="confirm_replace" id="confirmReplace" value="">
                            <input type="hidden" name="superadmin_base" value="<?= htmlspecialchars((string) ($conn['superadmin_base'] ?: ''), ENT_QUOTES, 'UTF-8') ?>">
                            <div class="form-row">
                                <div class="form-group col-md-6 mb-2">
                                    <label class="small font-weight-bold">Installation ID</label>
                                    <input type="text" class="form-control form-control-sm" name="installation_id" value="<?= htmlspecialchars((string) $inst['installation_id'], ENT_QUOTES, 'UTF-8') ?>" placeholder="INS-2026-XXXXXXXX" required>
                                    <small class="form-text text-muted">Harus sama persis dengan Superadmin.</small>
                                </div>
                                <div class="form-group col-md-6 mb-2">
                                    <label class="small font-weight-bold">Domain</label>
                                    <input type="text" class="form-control form-control-sm" name="domain" value="<?= htmlspecialchars((string) $rowDomain, ENT_QUOTES, 'UTF-8') ?>" placeholder="localhost / simad.test" required>
                                    <small class="form-text text-muted">Harus sama persis dengan Superadmin.</small>
                                </div>
                            </div>
                            <div class="form-row align-items-end">
                                <div class="form-group col-md-8 mb-2">
                                    <label for="license_key" class="small font-weight-bold">Token Aktivasi</label>
                                    <textarea class="form-control" id="license_key" name="license_key" rows="4" placeholder="Masukkan token aktivasi dari Superadmin" required minlength="8" autocomplete="off" spellcheck="false" style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.5; word-break: break-all; white-space: pre-wrap; resize: vertical;"></textarea>
                                    <small class="form-text text-muted">Tempel token lengkap (64 karakter). Token diverifikasi ke Superadmin melalui backend server. Token/secret tidak disimpan dalam bentuk lengkap di log.</small>
                                </div>
                                <div class="form-group col-md-4 mb-2">
                                    <button type="button" class="btn btn-outline-secondary btn-block mb-2" id="btnToggleLicenseKey"><i class="far fa-eye mr-1"></i> Tampilkan</button>
                                    <button type="submit" class="btn btn-<?= $isActiveLike ? 'warning' : 'success' ?> btn-block" id="btnActivateLicense">
                                        <i class="fas fa-key mr-1"></i> <?= $isActiveLike ? 'Verifikasi &amp; Ganti Lisensi' : 'Aktifkan Lisensi' ?>
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                    <?php else: ?>
                    <hr>
                    <p class="small text-muted mb-0"><i class="fas fa-info-circle mr-1"></i>Penggantian lisensi hanya dapat dilakukan oleh admin yang berwenang.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row license-panel-row">
        <div class="col-xl-7 mb-4">
            <div class="card shadow license-panel-card">
                <div class="card-header py-3 d-flex align-items-center justify-content-between">
                    <h6 class="m-0 font-weight-bold text-primary">Paket &amp; Fitur</h6>
                    <span class="small text-muted"><?= count($entitled) ?> fitur aktif dari <?= count($features) ?> terdaftar</span>
                </div>
                <div class="card-body">
                    <?php if (empty($features)): ?>
                        <div class="text-muted small">Data fitur belum tersedia. Jalankan sinkronisasi setelah aktivasi.</div>
                    <?php else: ?>
                        <div class="table-responsive license-package-scroll">
                            <table class="table table-sm table-hover mb-0">
                                <thead class="thead-light">
                                    <tr>
                                        <th>Fitur</th>
                                        <th>Kategori</th>
                                        <th class="text-center">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($features as $f): ?>
                                    <?php $code = strtolower((string) ($f['code'] ?? '')); $isOn = in_array($code, $entitled, true); ?>
                                    <tr>
                                        <td>
                                            <div class="font-weight-bold text-gray-800"><?= htmlspecialchars((string) ($f['name'] ?? $code), ENT_QUOTES, 'UTF-8') ?></div>
                                            <div class="small text-muted"><?= htmlspecialchars((string) ($f['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                        </td>
                                        <td class="small align-middle"><?= htmlspecialchars((string) ($f['category'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="text-center align-middle">
                                            <?php if ($isOn): ?>
                                                <span class="feature-pill on"><i class="fas fa-check-circle"></i> Aktif</span>
                                            <?php else: ?>
                                                <span class="feature-pill off"><i class="fas fa-minus-circle"></i> Tidak tersedia</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <p class="small text-muted mt-3 mb-0">Daftar fitur mengikuti paket dari Superadmin. Penegakan akses tetap dilakukan di server (backend), bukan hanya dari tampilan menu.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-xl-5 mb-4">
            <div class="card shadow license-panel-card">
                <div class="card-header py-3">
                    <h6 class="m-0 font-weight-bold text-primary">Status Koneksi Superadmin</h6>
                </div>
                <div class="card-body">
                    <div class="info-box">
                        <div class="info-label">Status Koneksi</div>
                        <div class="info-value">
                            <?php if (!$superadminConfigured): ?>
                                <span class="badge badge-secondary">Belum dikonfigurasi</span>
                            <?php elseif (!empty($conn['last_error'])): ?>
                                <span class="badge badge-danger">Gangguan</span>
                            <?php elseif (!empty($conn['last_sync_at'])): ?>
                                <span class="badge badge-success">Terhubung / Pernah sinkron</span>
                            <?php else: ?>
                                <span class="badge badge-warning">Belum pernah sinkron</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Monitoring Operasional</div>
                        <div class="info-value">
                            <?php if ($monitoringConsent): ?>
                                <span class="text-success"><i class="fas fa-check-circle mr-1"></i>Aktif</span>
                            <?php else: ?>
                                <span class="text-muted"><i class="fas fa-minus-circle mr-1"></i>Nonaktif</span>
                            <?php endif; ?>
                            <div class="small text-muted mt-1 font-weight-normal">
                                Hanya metadata operasional: versi aplikasi, PHP, pemakaian penyimpanan, status backup/update, dan domain.
                                Tidak ada data siswa, rapor, atau dokumen madrasah yang dikirim.
                            </div>
                            <div class="small text-muted font-weight-normal">
                                Heartbeat terakhir:
                                <strong><?= !empty($row['last_heartbeat_at']) ? htmlspecialchars(date('d M Y H:i:s', strtotime((string) $row['last_heartbeat_at'])), ENT_QUOTES, 'UTF-8') : '-' ?></strong>
                            </div>
                        </div>
                        <?php if ($canManage): ?>
                        <form method="POST" class="mt-2">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="save_monitoring">
                            <div class="custom-control custom-switch">
                                <input type="checkbox" class="custom-control-input" id="monitoringConsent" name="monitoring_consent" value="1" <?= $monitoringConsent ? 'checked' : '' ?>>
                                <label class="custom-control-label small" for="monitoringConsent">Izinkan monitoring operasional</label>
                            </div>
                            <button type="submit" class="btn btn-outline-primary btn-sm mt-2">
                                <i class="fas fa-save mr-1"></i> Simpan Consent &amp; Kirim Heartbeat
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Konfigurasi Koneksi Superadmin</div>
                        <?php if ($canManage): ?>
                            <?php
                                $canEditInstallId = !in_array(strtolower((string) $lic['status']), ['active', 'trial', 'grace_period'], true) && empty($inst['registered_at']) && empty($lic['activated_at']);
                                $currentDomain = (string) ($status['connection']['superadmin_base'] ?? ''); // placeholder not used
                            ?>
                            <form method="POST" class="mt-2" autocomplete="off">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="save_endpoint">
                                <div class="form-group mb-2">
                                    <label class="small mb-1">URL Superadmin</label>
                                    <input type="url" class="form-control form-control-sm" name="superadmin_base" value="<?= htmlspecialchars((string) ($conn['superadmin_base'] ?: ''), ENT_QUOTES, 'UTF-8') ?>" placeholder="http://superadmin_simad.test">
                                </div>
                                <div class="form-group mb-2">
                                    <label class="small mb-1">Domain Instalasi SIMAD</label>
                                    <input type="text" class="form-control form-control-sm" name="domain" value="<?= htmlspecialchars((string) ($rowDomain ?? ($_SERVER['HTTP_HOST'] ?? '')), ENT_QUOTES, 'UTF-8') ?>" placeholder="localhost / domain-madrasah.sch.id">
                                    <small class="form-text text-muted">Harus sama persis dengan domain yang didaftarkan di Superadmin.</small>
                                </div>
                                <div class="form-group mb-2">
                                    <label class="small mb-1">Installation ID (harus sama dengan Superadmin)</label>
                                    <input type="text" class="form-control form-control-sm" name="installation_id" value="<?= htmlspecialchars((string) $inst['installation_id'], ENT_QUOTES, 'UTF-8') ?>" <?= $canEditInstallId ? '' : 'readonly' ?>>
                                    <?php if ($canEditInstallId): ?>
                                        <small class="form-text text-muted">Bisa disamakan dengan Installation ID dari Superadmin sebelum aktivasi. Setelah aktif, ID dikunci.</small>
                                    <?php else: ?>
                                        <small class="form-text text-muted">Installation ID terkunci karena lisensi sudah aktif/terdaftar.</small>
                                    <?php endif; ?>
                                </div>
                                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save mr-1"></i>Simpan Konfigurasi</button>
                                <small class="form-text text-muted mt-2">Secret/API key tidak diinput di sini. API Secret diisi otomatis saat aktivasi berhasil.</small>
                            </form>
                        <?php else: ?>
                            <div class="info-value"><?= htmlspecialchars((string) ($conn['superadmin_base'] ?: '-'), ENT_QUOTES, 'UTF-8') ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Endpoint Tarik Konfigurasi</div>
                        <div class="info-value small">
                            <?php if (!empty($conn['superadmin_base'])): ?>
                                <code><?= htmlspecialchars(rtrim((string)$conn['superadmin_base'], '/') . '/api/v1/package/config', ENT_QUOTES, 'UTF-8') ?></code>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Endpoint Kirim Manifest</div>
                        <div class="info-value small">
                            <?php if (!empty($conn['superadmin_base'])): ?>
                                <code><?= htmlspecialchars(rtrim((string)$conn['superadmin_base'], '/') . '/api/v1/features/sync', ENT_QUOTES, 'UTF-8') ?></code>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Waktu Sinkronisasi Terakhir</div>
                        <div class="info-value"><?= !empty($conn['last_sync_at']) ? htmlspecialchars(date('d M Y H:i:s', strtotime((string) $conn['last_sync_at'])), ENT_QUOTES, 'UTF-8') : '-' ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Status Registrasi</div>
                        <div class="info-value"><?= !empty($inst['is_registered']) ? 'Terdaftar' : 'Belum terdaftar' ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Validasi Lisensi Terakhir</div>
                        <div class="info-value">
                            <?= !empty($conn['last_validation_at']) ? htmlspecialchars(date('d M Y H:i:s', strtotime((string) $conn['last_validation_at'])), ENT_QUOTES, 'UTF-8') : '-' ?>
                            <?php if (!empty($conn['last_validation_status'])): ?>
                                <span class="small text-muted">(<?= htmlspecialchars((string) $conn['last_validation_status'], ENT_QUOTES, 'UTF-8') ?>)</span>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Status Sinkronisasi Paket &amp; Fitur</div>
                        <div class="info-value">
                            <?php if (!empty($featureStatus['valid'])): ?>
                                <span class="text-success"><i class="fas fa-check-circle mr-1"></i>Konfigurasi paket valid</span>
                            <?php else: ?>
                                <span class="text-warning"><i class="fas fa-exclamation-circle mr-1"></i>Belum valid / perlu sinkronisasi</span>
                            <?php endif; ?>
                            <?php if (!empty($featureStatus['config_version'])): ?>
                                <div class="small text-muted">Versi config: v<?= (int) $featureStatus['config_version'] ?></div>
                            <?php endif; ?>
                        </div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Informasi Kesalahan</div>
                        <div class="info-value">
                            <?php if (!empty($conn['last_error'])): ?>
                                <span class="text-danger"><?= htmlspecialchars((string) $conn['last_error'], ENT_QUOTES, 'UTF-8') ?></span>
                            <?php else: ?>
                                <span class="text-muted">Tidak ada kesalahan.</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="alert alert-light border small mt-3 mb-0">
                        <i class="fas fa-shield-alt mr-1 text-primary"></i>
                        Saat koneksi Superadmin gagal, SIMAD tetap memakai data lisensi/konfigurasi lokal terakhir. Data lisensi lokal tidak dihapus otomatis.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <?php if ($canManage): ?>
    <div class="row">
        <div class="col-12 mb-4">
            <div class="card shadow">
                <div class="card-header py-3 d-flex align-items-center justify-content-between">
                    <h6 class="m-0 font-weight-bold text-primary">Riwayat Aktivitas Lisensi</h6>
                    <span class="small text-muted">Maks. 15 aktivitas terakhir</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive license-scroll">
                        <table class="table table-sm table-hover mb-0">
                            <thead class="thead-light">
                                <tr>
                                    <th class="pl-3">Waktu</th>
                                    <th>Aktivitas</th>
                                    <th>Status</th>
                                    <th>Aktor</th>
                                    <th class="pr-3">Keterangan</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($audits)): ?>
                                    <tr><td colspan="5" class="text-center text-muted py-3">Belum ada riwayat aktivitas.</td></tr>
                                <?php else: foreach ($audits as $a): ?>
                                    <tr>
                                        <td class="pl-3 small"><?= htmlspecialchars((string) ($a['event_time'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="small"><?= htmlspecialchars((string) ($a['action'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td>
                                            <?php $st = strtolower((string) ($a['status'] ?? '')); ?>
                                            <span class="badge badge-<?= $st === 'success' ? 'success' : ($st === 'failed' ? 'danger' : 'secondary') ?>">
                                                <?= htmlspecialchars((string) ($a['status'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                        <td class="small"><?= htmlspecialchars((string) ($a['actor_name'] ?? 'Sistem'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="pr-3 small"><?= htmlspecialchars((string) ($a['note'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
(function() {
    var copyBtn = document.getElementById('btnCopyInstallationId');
    if (copyBtn) {
        copyBtn.addEventListener('click', async function() {
            var el = document.getElementById('installationIdValue');
            var text = el ? el.textContent.trim() : '';
            if (!text) return;
            try {
                await navigator.clipboard.writeText(text);
                Swal.fire({ icon: 'success', title: 'Disalin', text: 'Installation ID berhasil disalin.', timer: 1500, showConfirmButton: false });
            } catch (e) {
                var ta = document.createElement('textarea');
                ta.value = text; document.body.appendChild(ta); ta.select();
                try { document.execCommand('copy'); Swal.fire({ icon: 'success', title: 'Disalin', text: 'Installation ID berhasil disalin.', timer: 1500, showConfirmButton: false }); }
                catch(err) { Swal.fire({ icon: 'error', title: 'Gagal', text: 'Tidak dapat menyalin Installation ID.' }); }
                document.body.removeChild(ta);
            }
        });
    }

    var toggle = document.getElementById('btnToggleLicenseKey');
    var keyInput = document.getElementById('license_key');
    if (toggle && keyInput) {
        var keyHidden = true;
        var applyKeyMask = function() {
            keyInput.style.webkitTextSecurity = keyHidden ? 'disc' : '';
            keyInput.style.textSecurity = keyHidden ? 'disc' : '';
            toggle.innerHTML = keyHidden ? '<i class="far fa-eye mr-1"></i> Tampilkan' : '<i class="far fa-eye-slash mr-1"></i> Sembunyikan';
        };
        applyKeyMask();
        toggle.addEventListener('click', function() {
            keyHidden = !keyHidden;
            applyKeyMask();
        });
    }

    var form = document.getElementById('formActivateLicense');
    if (form) {
        form.addEventListener('submit', function(e) {
            e.preventDefault();
            var key = (keyInput && keyInput.value || '').trim().replace(/\s+/g, '');
            if (keyInput) keyInput.value = key;
            if (key.length < 8) {
                Swal.fire({ icon: 'warning', title: 'License Key belum valid', text: 'Masukkan License Key yang valid.' });
                return;
            }
            var isReplace = <?= $isActiveLike ? 'true' : 'false' ?>;
            var title = isReplace ? 'Ganti lisensi?' : 'Aktifkan lisensi?';
            var text = isReplace
                ? 'Lisensi baru akan diverifikasi ke Superadmin. Lisensi lama tidak dihapus sebelum lisensi baru berhasil diverifikasi. Lanjutkan?'
                : 'SIMAD akan menghubungi Superadmin untuk memverifikasi dan mengaktifkan License Key ini.';
            Swal.fire({
                icon: 'question',
                title: title,
                text: text,
                showCancelButton: true,
                confirmButtonText: 'Ya, lanjutkan',
                cancelButtonText: 'Batal',
                reverseButtons: true
            }).then(function(result) {
                if (result.isConfirmed) {
                    var confirmReplace = document.getElementById('confirmReplace');
                    if (confirmReplace) confirmReplace.value = isReplace ? 'YES' : '';
                    Swal.fire({ title: 'Memproses...', text: 'Mohon tunggu, sedang menghubungi Superadmin.', allowOutsideClick: false, didOpen: function(){ Swal.showLoading(); } });
                    form.submit();
                }
            });
        });
    }

    function confirmPostForm(formId, title, text) {
        var f = document.getElementById(formId);
        if (!f) return;
        f.addEventListener('submit', function(e) {
            e.preventDefault();
            Swal.fire({
                icon: 'question', title: title, text: text,
                showCancelButton: true, confirmButtonText: 'Ya, lanjutkan', cancelButtonText: 'Batal', reverseButtons: true
            }).then(function(r){ if (r.isConfirmed) { Swal.fire({title:'Memproses...', allowOutsideClick:false, didOpen:function(){Swal.showLoading();}}); f.submit(); } });
        });
    }
    confirmPostForm('formSyncLicense', 'Sinkronkan sekarang?', 'SIMAD akan mengambil status lisensi, paket, dan fitur terbaru dari Superadmin.');
    confirmPostForm('formCheckConnection', 'Periksa koneksi?', 'SIMAD akan menguji koneksi ke Superadmin.');
})();
</script>

        </div><!-- /.container-fluid -->
        </div><!-- /.section-body -->
    </section>
</div><!-- /.main-content -->

<?php include __DIR__ . '/../templates/footer.php'; ?>
