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
            $licenseDataMissing = empty($row['license_key_masked'])
                && empty($row['license_key_hash'])
                && empty($row['activated_at'])
                && empty($row['registered_at']);
            $canChangeInstallId = $licenseDataMissing || (
                !in_array(strtolower((string) ($row['status'] ?? '')), ['active', 'trial', 'grace_period'], true)
                && empty($row['registered_at'])
                && empty($row['activated_at'])
            );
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
            $pdo->prepare("UPDATE tb_app_license SET " . implode(', ', $set) . " WHERE id = ?")->execute($params);

            simad_feature_client_config(true);
            simad_license_audit($pdo, 'superadmin_endpoint_saved', $ok ? 'success' : 'failed', 'Konfigurasi endpoint/domain instalasi diperbarui.', $actor);
            $_SESSION['license_flash'] = [
                'type' => $ok ? 'success' : 'danger',
                'text' => $ok ? 'Konfigurasi endpoint Superadmin berhasil disimpan.' : 'Gagal menyimpan konfigurasi endpoint Superadmin.'
            ];
        } elseif ($action === 'reset_license_local') {
            if (simad_license_force_reset_hosting($pdo)) {
                simad_feature_client_config(true);
                simad_license_ensure_installation($pdo);
                $_SESSION['license_flash'] = ['type' => 'success', 'text' => 'Lisensi lokal dikosongkan. Identitas instalasi baru sudah dibuat dan siap diaktivasi.'];
            } else {
                $_SESSION['license_flash'] = ['type' => 'warning', 'text' => 'Reset lisensi hanya dapat dilakukan di hosting, bukan di localhost.'];
            }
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
            if (!empty($res['ok']) && function_exists('simad_license_heartbeat_after')) {
                simad_license_heartbeat_after($pdo, 'activation');
            }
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
        } elseif ($action === 'security_scan') {
            if (!function_exists('simad_security_diagnostics_run')) {
                require_once dirname(__DIR__) . '/features/security_diagnostics.php';
            }
            $res = simad_security_diagnostics_run($pdo, true);
            $summary = is_array($res['summary'] ?? null) ? $res['summary'] : [];
            $text = (string) ($res['message'] ?? 'Diagnosa keamanan selesai.');
            if (!empty($res['sent'])) {
                $scoreText = isset($summary['score']) ? ' Skor ' . (int) $summary['score'] . '/100, ' . (int) ($summary['total'] ?? 0) . ' temuan.' : '';
                $text .= $scoreText;
            } elseif (($res['error'] ?? '') === 'consent_required') {
                $text .= ' Hasil scan lokal tetap disimpan di perangkat ini.';
            }
            $flashType = !empty($res['ok']) ? 'success' : ((($res['error'] ?? '') === 'consent_required') ? 'warning' : 'danger');
            simad_license_audit(
                $pdo,
                'security_scan',
                !empty($res['ok']) ? 'success' : 'failed',
                'Diagnosa keamanan lokal dijalankan; ' . (int) ($summary['total'] ?? 0) . ' temuan, skor ' . (int) ($summary['score'] ?? 0) . '. ' . (!empty($res['sent']) ? 'Laporan terkirim.' : 'Laporan tidak terkirim.'),
                $actor
            );
            $_SESSION['license_flash'] = ['type' => $flashType, 'text' => $text];
            if (function_exists('simad_license_heartbeat_after')) {
                simad_license_heartbeat_after($pdo, 'diagnostics');
            }
        } elseif ($action === 'database_backup') {
            if (!function_exists('simad_db_backup_run')) {
                require_once dirname(__DIR__) . '/features/database_backup.php';
            }
            $res = simad_db_backup_run($pdo, ['label' => 'manual']);
            $ok = !empty($res['ok']);
            $summaryText = $ok
                ? 'Backup database lokal dibuat: ' . (string) ($res['file'] ?? '') . ' (' . (string) ($res['size_label'] ?? '') . ', metode ' . (string) ($res['method'] ?? '-') . ').'
                : 'Backup database lokal gagal: ' . (string) ($res['message'] ?? 'kesalahan tidak diketahui.');
            simad_license_audit($pdo, 'database_backup', $ok ? 'success' : 'failed', mb_substr($summaryText, 0, 500), $actor);
            $_SESSION['license_flash'] = [
                'type' => $ok ? 'success' : 'danger',
                'text' => $ok
                    ? 'Backup database berhasil dibuat: ' . (string) ($res['file'] ?? '-') . ' (' . (string) ($res['size_label'] ?? '') . ').'
                    : (string) ($res['message'] ?? 'Backup database gagal dibuat.'),
            ];
            if (function_exists('simad_license_heartbeat_after')) {
                simad_license_heartbeat_after($pdo, 'backup');
            }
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

$licenseLoadError = '';
try {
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
    $isInternalPackage = !empty($featureStatus['package']['is_internal']);
    $features = simad_license_available_features($features, $entitled, $isInternalPackage);
    $audits = $canManage ? simad_license_recent_audits($pdo, 15) : [];
    $securityLastScan = function_exists('simad_security_last_scan') ? simad_security_last_scan() : null;
} catch (Throwable $e) {
    $licenseLoadError = $e->getMessage();
    error_log('License page init failed: ' . $licenseLoadError);
    $features = [];
    $entitled = [];
    $isInternalPackage = false;
    $audits = [];
    $securityLastScan = null;
    $row = [];
    $monitoringConsent = false;
    $rowDomain = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    $featureStatus = [
        'valid' => false,
        'config_version' => null,
        'package' => ['name' => '', 'is_internal' => false],
        'features' => [],
    ];
    $status = [
        'installation' => [
            'institution_name' => 'Madrasah',
            'installation_id' => '',
            'client_id' => '',
            'installed_at' => null,
            'trial_started_at' => null,
            'app_version' => trim((string) @file_get_contents(dirname(__DIR__) . '/version.txt')) ?: 'unknown',
            'installation_type' => 'self_hosted',
            'registered_at' => null,
            'is_registered' => false,
        ],
        'license' => [
            'license_key_masked' => '',
            'type' => '',
            'type_label' => '-',
            'package_name' => '',
            'status' => 'invalid',
            'status_label' => 'Gagal memuat',
            'activated_at' => null,
            'registered_at' => null,
            'starts_at' => null,
            'ends_at' => null,
            'payment_status' => null,
            'user_limit' => null,
            'update_entitled' => null,
            'update_expires_at' => null,
            'show_expiry' => false,
        ],
        'connection' => [
            'superadmin_base' => '',
            'configured' => false,
            'has_secret' => false,
            'last_sync_at' => null,
            'last_validation_at' => null,
            'last_validation_status' => null,
            'last_error' => 'Status lisensi gagal dimuat. Periksa error log server.',
        ],
        'feature_status' => $featureStatus,
    ];
    $inst = $status['installation'];
    $lic = $status['license'];
    $conn = $status['connection'];
    $message = ['type' => 'danger', 'text' => 'Status lisensi gagal dimuat. Muat ulang halaman atau periksa error log server.'];
}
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
$connectionLabel = 'Belum dikonfigurasi';
$connectionBadge = 'secondary';
if ($superadminConfigured) {
    if (!empty($conn['last_error'])) {
        $connectionLabel = 'Gangguan';
        $connectionBadge = 'danger';
    } elseif (!empty($conn['last_sync_at'])) {
        $connectionLabel = 'Terhubung';
        $connectionBadge = 'success';
    } else {
        $connectionLabel = 'Belum pernah sinkron';
        $connectionBadge = 'warning';
    }
}

include __DIR__ . '/../templates/header.php';
include __DIR__ . '/../templates/sidebar.php';
?>

<style>
.license-page {
    --lp-ink: #0f172a;
    --lp-muted: #64748b;
    --lp-border: #e2e8f0;
    color: var(--lp-ink);
    padding-bottom: 1rem;
}
.license-page .card {
    background: #fff;
    border: 1px solid var(--lp-border);
    border-radius: 20px;
    box-shadow: 0 12px 32px rgba(15, 23, 42, .06);
    overflow: hidden;
}
.license-page .card-header {
    background: linear-gradient(180deg, #fff 0%, #fbfdff 100%);
    border-bottom: 1px solid #eef2f7;
    padding: 1.05rem 1.3rem;
}
.license-page .card-header h6 {
    color: #0f172a !important;
    font-size: .95rem;
    font-weight: 700;
    letter-spacing: -.01em;
    margin: 0;
}
.license-page .card-body { padding: 1.25rem 1.3rem; }
.license-page .license-card { display: flex; flex-direction: column; }
.license-page .license-card > .card-body { flex: 1 1 auto; min-height: 0; }
.license-card-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1rem;
}
.license-card-heading { display: flex; align-items: center; gap: .8rem; min-width: 0; }
.license-card-icon {
    width: 38px;
    height: 38px;
    border-radius: 12px;
    display: grid;
    place-items: center;
    font-size: .95rem;
    flex: 0 0 38px;
}
.license-icon-blue { background: var(--simad-primary-soft); color: var(--simad-primary); }
.license-icon-emerald { background: var(--simad-primary-tint); color: var(--simad-primary-dark); }
.license-icon-violet { background: var(--simad-primary-soft); color: var(--simad-primary-dark); }
.license-icon-sky { background: var(--simad-primary-tint); color: var(--simad-primary); }
.license-icon-slate { background: var(--simad-primary-soft); color: var(--simad-primary-dark); }
.license-card-subtitle {
    font-size: .7rem;
    color: #94a3b8 !important;
    margin-top: .15rem;
    font-weight: 500;
}
.license-count-badge {
    background: var(--simad-primary-soft);
    color: var(--simad-primary-dark) !important;
    border: 1px solid var(--simad-primary-border);
}
.license-meta-badge {
    background: #f1f5f9;
    color: #475569 !important;
    border: 1px solid #e2e8f0;
}
.license-count-badge,
.license-meta-badge {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    white-space: nowrap;
    padding: .38rem .68rem;
    border-radius: 999px;
    font-size: .68rem;
    font-weight: 700;
}

/* Hero */
.license-hero {
    position: relative;
    overflow: hidden;
    border-radius: 24px;
    padding: 1.65rem 1.75rem;
    background:
        radial-gradient(circle at 92% 8%, rgba(var(--simad-primary-rgb), .32), transparent 34%),
        var(--simad-hero-gradient);
    box-shadow: 0 22px 45px -24px rgba(15, 23, 42, .55);
    color: #fff;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 1.5rem;
    flex-wrap: wrap;
    border: 1px solid rgba(255, 255, 255, .08);
}
.license-hero::after {
    content: "";
    position: absolute;
    inset: 0;
    background-image:
        linear-gradient(rgba(255, 255, 255, .045) 1px, transparent 1px),
        linear-gradient(90deg, rgba(255, 255, 255, .045) 1px, transparent 1px);
    background-size: 28px 28px;
    mask-image: linear-gradient(120deg, transparent 10%, #000 80%);
    -webkit-mask-image: linear-gradient(120deg, transparent 10%, #000 80%);
    pointer-events: none;
}
.license-hero > * { position: relative; z-index: 1; }
.license-hero-main { display: flex; align-items: flex-start; gap: 1rem; min-width: 0; flex: 1 1 420px; }
.license-hero-icon {
    width: 54px;
    height: 54px;
    border-radius: 16px;
    display: grid;
    place-items: center;
    font-size: 1.3rem;
    color: var(--simad-primary-tint-text) !important;
    background: rgba(255, 255, 255, .1);
    border: 1px solid rgba(255, 255, 255, .16);
    box-shadow: inset 0 1px 0 rgba(255, 255, 255, .16);
    flex: 0 0 54px;
}
.license-hero-eyebrow {
    font-size: .68rem;
    letter-spacing: .14em;
    text-transform: uppercase;
    font-weight: 700;
    color: var(--simad-primary-tint-text) !important;
    margin-bottom: .35rem;
}
.license-hero h2 {
    font-size: 1.35rem;
    line-height: 1.25;
    font-weight: 700;
    letter-spacing: -.02em;
    color: #fff !important;
    margin: 0;
}
.license-hero-copy p {
    margin: .4rem 0 0;
    color: #cbd5e1 !important;
    font-size: .82rem;
    line-height: 1.55;
    max-width: 640px;
}
.license-hero-chips { display: flex; flex-wrap: wrap; gap: .45rem; margin-top: .9rem; }
.license-hero .hero-chip {
    display: inline-flex;
    align-items: center;
    gap: .4rem;
    padding: .36rem .65rem;
    border-radius: 999px;
    background: rgba(255, 255, 255, .08);
    border: 1px solid rgba(255, 255, 255, .12);
    color: #e2e8f0 !important;
    font-size: .68rem;
    font-weight: 600;
    max-width: 100%;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}
.license-hero .hero-chip i { color: var(--simad-primary-tint-text) !important; font-size: .7rem; }
.license-hero .badge {
    background: rgba(255, 255, 255, .14) !important;
    color: #fff !important;
    border: 1px solid rgba(255, 255, 255, .18);
    border-radius: 999px;
    padding: .4rem .7rem;
    font-size: .68rem;
    font-weight: 700;
}
.license-hero .badge.badge-success { background: rgba(var(--simad-primary-rgb), .42) !important; border-color: var(--simad-primary-tint-text); }
.license-hero .badge.badge-warning { background: rgba(var(--simad-primary-rgb), .30) !important; border-color: var(--simad-primary-tint-text); }
.license-hero .badge.badge-danger { background: color-mix(in srgb, var(--simad-primary-dark) 70%, transparent) !important; border-color: var(--simad-primary-tint-text); }
.license-hero .badge.badge-info { background: rgba(var(--simad-primary-rgb), .28) !important; border-color: var(--simad-primary-tint-text); }
.license-hero-actions { display: flex; flex-wrap: wrap; gap: .55rem; align-items: center; justify-content: flex-end; }
.license-hero .hero-action-form { margin: 0; display: flex; }
.license-hero .hero-btn {
    display: inline-flex;
    align-items: center;
    gap: .45rem;
    border-radius: 12px;
    border: 1px solid rgba(255, 255, 255, .18);
    background: rgba(255, 255, 255, .08);
    color: #f8fafc !important;
    padding: .62rem .9rem;
    font-size: .72rem;
    font-weight: 700;
    line-height: 1.2;
    cursor: pointer;
    transition: all .18s ease;
    -webkit-backdrop-filter: blur(8px);
    backdrop-filter: blur(8px);
}
.license-hero .hero-btn:hover:not(:disabled) {
    background: rgba(255, 255, 255, .16);
    transform: translateY(-1px);
}
.license-hero .hero-btn:disabled { opacity: .45; cursor: not-allowed; }
.license-hero .hero-btn-primary { background: #fff; color: #0f172a !important; border-color: #fff; }
.license-hero .hero-btn-primary:hover:not(:disabled) { background: var(--simad-primary-soft); }
.license-hero .hero-btn-primary i { color: var(--simad-primary) !important; }

.license-notice {
    display: flex;
    gap: .75rem;
    align-items: flex-start;
    padding: .9rem 1.05rem;
    border-radius: 14px;
    border: 1px solid var(--simad-primary-border);
    background: var(--simad-primary-soft);
    color: var(--simad-primary-dark) !important;
    font-size: .78rem;
    line-height: 1.55;
    margin-bottom: 1.25rem;
}
.license-notice i { color: var(--simad-primary-dark) !important; margin-top: .15rem; }
.license-notice strong { color: var(--simad-primary-dark) !important; }

/* Info cards */
.license-info-grid {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: .7rem;
}
.license-card-installation .card-body { display: flex; flex-direction: column; }
.license-card-installation .license-info-grid { flex: 1; align-content: start; }
.license-card-installation .license-info-grid .info-box:first-child { grid-column: 1 / -1; }
.license-info-grid .info-box,
.license-card-license .info-box {
    margin: 0;
    padding: .72rem .82rem;
    border: 1px solid #edf2f7;
    border-radius: 12px;
    background: #f8fafc;
}
.license-page .info-label {
    font-size: .64rem;
    text-transform: uppercase;
    letter-spacing: .08em;
    color: #64748b !important;
    font-weight: 700;
    margin-bottom: .28rem;
}
.license-page .info-value {
    font-size: .86rem;
    color: #0f172a !important;
    font-weight: 650;
    line-height: 1.45;
    word-break: break-word;
}
.license-page .skeleton-note { font-size: .66rem; line-height: 1.45; color: #94a3b8 !important; }
.license-card-footnote {
    display: flex;
    gap: .7rem;
    align-items: flex-start;
    margin-top: 1rem;
    padding: .8rem .9rem;
    border-radius: 12px;
    background: linear-gradient(135deg, var(--simad-primary-soft), var(--simad-primary-tint));
    border: 1px solid var(--simad-primary-border);
}
.license-footnote-icon {
    width: 28px;
    height: 28px;
    border-radius: 9px;
    background: #fff;
    color: var(--simad-primary) !important;
    display: grid;
    place-items: center;
    flex: 0 0 28px;
    font-size: .75rem;
    box-shadow: 0 2px 6px rgba(var(--simad-primary-rgb), .12);
}
.license-card-footnote strong {
    display: block;
    font-size: .72rem;
    color: var(--simad-primary-dark) !important;
    margin-bottom: .1rem;
}
.license-footnote-text { font-size: .68rem; line-height: 1.5; color: #475569 !important; }

/* Activation */
.license-activation-panel {
    margin-top: 1.1rem;
    padding: 1rem;
    border-radius: 16px;
    border: 1px solid var(--simad-primary-border);
    background: linear-gradient(180deg, var(--simad-primary-soft) 0%, #ffffff 100%);
}
.license-activation-head { display: flex; gap: .7rem; align-items: flex-start; margin-bottom: .9rem; }
.license-activation-icon {
    width: 34px;
    height: 34px;
    border-radius: 10px;
    display: grid;
    place-items: center;
    background: var(--simad-primary-tint);
    color: var(--simad-primary-dark) !important;
    flex: 0 0 34px;
    font-size: .82rem;
}
.license-activation-panel h6 { font-size: .82rem; font-weight: 700; color: #0f172a !important; margin: 0 0 .2rem; }
.license-activation-panel p { font-size: .7rem; line-height: 1.55; color: #64748b !important; margin: 0; }
.license-page .form-control {
    border-radius: 10px;
    border: 1px solid #dbe3ef;
    background: #fff;
    color: #0f172a !important;
    font-size: .78rem;
    box-shadow: none;
    transition: border-color .15s, box-shadow .15s;
}
.license-page .form-control:focus {
    border-color: var(--simad-primary-border-strong);
    box-shadow: 0 0 0 3px rgba(var(--simad-primary-rgb), .12);
}
.license-page label { font-size: .68rem; font-weight: 700; color: #475569 !important; letter-spacing: .02em; margin-bottom: .3rem; }
.license-page .form-text { font-size: .66rem; line-height: 1.45; color: #94a3b8 !important; }
.license-page .btn {
    border-radius: 10px;
    font-weight: 700;
    font-size: .72rem;
    padding: .55rem .85rem;
    transition: all .16s ease;
}
.license-page .btn-sm { font-size: .68rem; padding: .42rem .68rem; border-radius: 9px; }
.license-page .btn-warning {
    background-image: var(--simad-button-gradient) !important;
    background-color: var(--simad-primary) !important;
    border-color: transparent !important;
    box-shadow: 0 4px 12px rgba(var(--simad-primary-rgb), .28) !important;
}
.license-page .btn-outline-secondary { border-color: #cbd5e1; color: #475569 !important; background: #fff; }
.license-page .btn-outline-secondary:hover { background: #f1f5f9; color: #0f172a !important; }
.license-page .btn-outline-primary { border-color: var(--simad-primary-border); color: var(--simad-primary) !important; background: var(--simad-primary-soft); }
.license-page .btn-outline-primary:hover { background: var(--simad-primary-tint); }
.license-page .custom-control-label { font-size: .72rem; font-weight: 600; color: #475569 !important; }

/* Modern tables */
.license-page .license-modern-table { margin: 0; width: 100%; }
.license-page .license-modern-table thead th {
    background: #f8fafc !important;
    color: #64748b !important;
    font-size: .64rem;
    letter-spacing: .08em;
    text-transform: uppercase;
    font-weight: 700;
    border: 0;
    border-bottom: 1px solid #e2e8f0;
    padding: .8rem 1rem;
    white-space: nowrap;
}
.license-page .license-modern-table tbody td {
    border-top: 1px solid #f1f5f9;
    color: #0f172a !important;
    padding: .85rem 1rem;
    vertical-align: middle;
    font-size: .78rem;
}
.license-page .license-modern-table tbody tr:hover { background: var(--simad-primary-soft); }
.license-page .license-modern-table tbody tr:first-child td { border-top: 0; }
.license-feature-name { font-size: .8rem; font-weight: 700; color: #0f172a !important; margin-bottom: .15rem; }
.license-feature-desc { font-size: .68rem; line-height: 1.45; color: #64748b !important; }
.license-category-pill {
    display: inline-block;
    padding: .25rem .55rem;
    border-radius: 999px;
    background: #f1f5f9;
    color: #475569 !important;
    font-size: .66rem;
    font-weight: 600;
    white-space: nowrap;
}
.license-page .feature-pill {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    padding: .34rem .62rem;
    border-radius: 999px;
    font-size: .66rem;
    font-weight: 700;
    white-space: nowrap;
}
.license-page .feature-pill.on { background: var(--simad-primary-soft) !important; color: var(--simad-primary-dark) !important; border: 1px solid var(--simad-primary-border); }
.license-page .feature-pill.off { background: #f8fafc !important; color: #64748b !important; border: 1px solid #e2e8f0; }
.license-page .feature-pill i { color: inherit !important; }
.license-feature-note {
    margin: 0;
    padding: .8rem 1.1rem;
    border-top: 1px solid #eef2f7;
    background: var(--simad-primary-soft);
    font-size: .68rem;
    line-height: 1.5;
    color: #64748b !important;
}
.license-empty-state {
    padding: 1.4rem;
    font-size: .76rem;
    line-height: 1.55;
    color: #64748b !important;
    text-align: center;
}
.license-action-pill {
    display: inline-flex;
    align-items: center;
    gap: .35rem;
    padding: .28rem .55rem;
    border-radius: 8px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    color: #334155 !important;
    font-size: .66rem;
    font-weight: 700;
    white-space: nowrap;
}
.license-actor { display: inline-flex; align-items: center; gap: .45rem; font-size: .72rem; color: #475569 !important; }
.license-actor-dot {
    width: 24px;
    height: 24px;
    border-radius: 50%;
    background: var(--simad-primary-soft);
    color: var(--simad-primary) !important;
    display: grid;
    place-items: center;
    font-size: .6rem;
    flex: 0 0 24px;
}
.license-note-text { font-size: .7rem; line-height: 1.45; color: #475569 !important; }

/* Features + connection cards */
.license-card-features .card-body { padding: 0; }
.license-card-history .card-body { padding: 0; }
.license-card-connection .info-box {
    padding: .85rem 0;
    border-bottom: 1px solid #f1f5f9;
}
.license-card-connection .info-box:last-of-type { border-bottom: 0; }
.license-card-connection .alert-light {
    background: #f8fafc;
    border-color: #e2e8f0;
    color: #475569 !important;
    border-radius: 12px;
    font-size: .68rem;
    line-height: 1.5;
}
.license-page code {
    background: #f1f5f9;
    color: #334155 !important;
    border: 1px solid #e2e8f0;
    border-radius: 6px;
    padding: .12rem .38rem;
    font-size: .66rem;
    word-break: break-all;
}
.license-page .badge {
    border-radius: 999px;
    padding: .38em .68em;
    font-size: .64rem;
    font-weight: 700;
    letter-spacing: .01em;
}
.license-page .badge-success { background: var(--simad-primary-dark) !important; color: #fff !important; }
.license-page .badge-info { background: var(--simad-primary) !important; color: #fff !important; }
.license-page .badge-warning { background: var(--simad-primary-light) !important; color: #0f172a !important; }
.license-page .badge-danger { background: color-mix(in srgb, var(--simad-primary-dark) 75%, #000) !important; color: #fff !important; }
.license-page .badge-secondary { background: var(--simad-primary-soft) !important; color: var(--simad-primary-dark) !important; border: 1px solid var(--simad-primary-border); }
.license-page .badge-dark { background: var(--simad-primary-dark) !important; color: #fff !important; }
.license-page .text-primary { color: var(--simad-primary) !important; }
.license-page .text-success { color: var(--simad-primary-dark) !important; }
.license-page .text-warning { color: var(--simad-primary) !important; }
.license-page .text-danger { color: color-mix(in srgb, var(--simad-primary-dark) 75%, #000) !important; }

/* Scrollbars & panel sizing */
.license-scroll { max-height: 460px; overflow-y: auto; }
.license-card-history .license-scroll { max-height: none; overflow-y: visible; overflow-x: auto; }
.license-scroll thead th,
.license-package-scroll thead th { position: sticky; top: 0; z-index: 2; }
.license-card-history .license-scroll thead th { position: static; }
.license-panel-card > .card-body,
.license-scroll,
.license-package-scroll {
    scrollbar-width: thin;
    scrollbar-color: #cbd5e1 transparent;
    scroll-behavior: smooth;
    overscroll-behavior: contain;
    -webkit-overflow-scrolling: touch;
}
.license-panel-card > .card-body::-webkit-scrollbar,
.license-scroll::-webkit-scrollbar,
.license-package-scroll::-webkit-scrollbar { width: 8px; height: 8px; }
.license-panel-card > .card-body::-webkit-scrollbar-thumb,
.license-scroll::-webkit-scrollbar-thumb,
.license-package-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 999px; border: 2px solid #fff; }
.license-panel-card > .card-body::-webkit-scrollbar-thumb:hover,
.license-scroll::-webkit-scrollbar-thumb:hover,
.license-package-scroll::-webkit-scrollbar-thumb:hover { background: #94a3b8; }
@media (min-width: 992px) {
    .license-page .license-panel-row > [class*="col-"] { display: flex; }
    .license-page .license-panel-card { width: 100%; height: clamp(480px, 60vh, 620px); }
    .license-page .license-panel-card > .card-body { flex: 1 1 auto; overflow-y: auto; overflow-x: hidden; }
    .license-page .license-package-scroll { overflow: visible; max-height: none; }
}
@media (max-width: 991.98px) {
    .license-page .license-package-scroll { max-height: 440px; overflow-y: auto; overflow-x: auto; }
    .license-hero { padding: 1.3rem; }
    .license-hero-actions { width: 100%; justify-content: flex-start; }
}
@media (max-width: 575.98px) {
    .license-info-grid { grid-template-columns: 1fr; }
    .license-card-installation .license-info-grid .info-box:first-child { grid-column: auto; }
    .license-hero h2 { font-size: 1.1rem; }
    .license-page .card-header { padding: .9rem 1rem; }
    .license-page .card-body { padding: 1rem; }
    .license-card-features .card-body,
    .license-card-history .card-body { padding: 0; }
}
@keyframes simadScanShimmer {
    from { background-position: 200% 0; }
    to { background-position: -200% 0; }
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
    <div class="license-hero mb-4">
        <div class="license-hero-main">
            <div class="license-hero-icon"><i class="fas fa-shield-alt"></i></div>
            <div class="license-hero-copy">
                <div class="license-hero-eyebrow">SIMAD License Center</div>
                <h2>Lisensi &amp; Aktivasi</h2>
                <p>Pantau status lisensi, identitas instalasi, paket fitur, dan koneksi Superadmin dalam satu tempat.</p>
                <div class="license-hero-chips">
                    <span class="badge badge-<?= $statusBadge ?>"><i class="fas fa-circle mr-1" style="font-size:.45rem"></i><?= htmlspecialchars((string) $lic['status_label'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="hero-chip"><i class="fas fa-certificate"></i><?= htmlspecialchars((string) ($lic['type_label'] ?: '-'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="hero-chip"><i class="fas fa-box-open"></i><?= htmlspecialchars((string) ($lic['package_name'] ?: 'Tanpa paket'), ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="hero-chip"><i class="fas fa-server"></i><?= htmlspecialchars((string) $inst['installation_id'], ENT_QUOTES, 'UTF-8') ?></span>
                    <span class="hero-chip"><i class="fas fa-globe"></i><?= htmlspecialchars((string) ($rowDomain ?: ($_SERVER['HTTP_HOST'] ?? '-')), ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            </div>
        </div>
        <?php if ($canManage): ?>
        <div class="license-hero-actions">
            <form method="POST" class="hero-action-form" id="formHeartbeat">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="heartbeat">
                <button type="submit" class="hero-btn" <?= $superadminConfigured ? '' : 'disabled' ?>>
                    <i class="fas fa-heartbeat"></i> Kirim Heartbeat
                </button>
            </form>
            <form method="POST" class="hero-action-form" id="formCheckConnection">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="check_connection">
                <button type="submit" class="hero-btn" <?= $superadminConfigured ? '' : 'disabled' ?>>
                    <i class="fas fa-plug"></i> Periksa Koneksi
                </button>
            </form>
            <form method="POST" class="hero-action-form" id="formSyncLicense">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="action" value="sync">
                <button type="submit" class="hero-btn hero-btn-primary" <?= $superadminConfigured ? '' : 'disabled' ?>>
                    <i class="fas fa-sync-alt"></i> Sinkronkan Sekarang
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
        <div class="license-notice">
            <i class="fas fa-exclamation-triangle"></i>
            <div>URL Superadmin belum dikonfigurasi. Set environment variable <code>SIMAD_FEATURE_SUPERADMIN</code> di server, atau simpan melalui proses aktivasi yang mengembalikan konfigurasi server. Identitas instalasi lokal tetap dibuat otomatis.</div>
        </div>
    <?php endif; ?>

    <div class="row">
        <div class="col-lg-6 mb-4">
            <div class="card shadow h-100 license-card license-card-installation">
                <div class="card-header license-card-header">
                    <div class="license-card-heading">
                        <span class="license-card-icon license-icon-blue"><i class="fas fa-server"></i></span>
                        <div>
                            <h6>Informasi Instalasi</h6>
                            <div class="license-card-subtitle">Identitas perangkat &amp; domain SIMAD</div>
                        </div>
                    </div>
                    <span class="license-meta-badge"><?= !empty($inst['is_registered']) ? '<i class="fas fa-check-circle text-success"></i> Terdaftar' : 'Belum terdaftar' ?></span>
                </div>
                <div class="card-body">
                    <div class="license-info-grid">
                    <div class="info-box">
                        <div class="info-label">Nama Madrasah/Lembaga</div>
                        <div class="info-value"><?= htmlspecialchars((string) $inst['institution_name'], ENT_QUOTES, 'UTF-8') ?></div>
                    </div>
                    <div class="info-box">
                        <div class="info-label">Installation ID</div>
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="info-value mr-2" id="installationIdValue"><?= htmlspecialchars((string) $inst['installation_id'], ENT_QUOTES, 'UTF-8') ?></div>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="btnCopyInstallationId" title="Salin Installation ID">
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
                        <div class="info-label">Mulai Masa Uji Hosting</div>
                        <div class="info-value"><?= !empty($inst['trial_started_at']) ? htmlspecialchars(date('d M Y H:i', strtotime((string) $inst['trial_started_at'])), ENT_QUOTES, 'UTF-8') : '-' ?></div>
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
                    <div class="license-card-footnote">
                        <span class="license-footnote-icon"><i class="fas fa-fingerprint"></i></span>
                        <div>
                            <strong>Identitas instalasi permanen</strong>
                            <div class="license-footnote-text">Installation ID terikat pada server ini dan dipakai Superadmin untuk memverifikasi lisensi serta paket fitur.</div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-6 mb-4">
            <div class="card shadow h-100 license-card license-card-license">
                <div class="card-header license-card-header">
                    <div class="license-card-heading">
                        <span class="license-card-icon license-icon-emerald"><i class="fas fa-certificate"></i></span>
                        <div>
                            <h6>Informasi Lisensi</h6>
                            <div class="license-card-subtitle">Status langganan &amp; hak pembaruan</div>
                        </div>
                    </div>
                    <span class="badge badge-<?= $statusBadge ?> px-3 py-2"><?= htmlspecialchars((string) $lic['status_label'], ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div class="card-body">
                    <?php
                        $licenseRenewal = function_exists('simad_feature_license_snapshot') ? simad_feature_license_snapshot() : null;
                        $licenseRenewalExpired = is_array($licenseRenewal) && !empty($licenseRenewal['expired']);
                        $licenseRenewalLocked = is_array($licenseRenewal) && !empty($licenseRenewal['locked']);
                        $licenseRenewalDays = is_array($licenseRenewal) ? (int) ($licenseRenewal['days_overdue'] ?? 0) : 0;
                        $licenseRenewalDaysLabel = $licenseRenewalDays > 0 ? ($licenseRenewalDays . ' hari') : 'hari ini';
                        $licenseRenewalGraceLeft = (is_array($licenseRenewal) && !empty($licenseRenewal['in_grace']) && !empty($licenseRenewal['lock_at']))
                            ? max(0, (int) ceil(((int) $licenseRenewal['lock_at'] - time()) / 86400))
                            : 0;
                    ?>
                    <?php if ($licenseRenewalExpired): ?>
                    <div class="alert <?= $licenseRenewalLocked ? 'alert-danger' : 'alert-warning' ?> border small mb-3">
                        <div class="d-flex align-items-start">
                            <i class="fas <?= $licenseRenewalLocked ? 'fa-lock' : 'fa-hourglass-half' ?> mr-2 mt-1"></i>
                            <div>
                                <strong><?= $licenseRenewalLocked ? 'Masa aktif lisensi berakhir dan sudah melewati masa tenggang.' : 'Masa aktif lisensi sudah berakhir.' ?></strong>
                                <div class="mt-1">
                                    Berakhir <strong><?= htmlspecialchars($licenseRenewalDaysLabel, ENT_QUOTES, 'UTF-8'); ?></strong> lalu.
                                    <?php if ($licenseRenewalLocked): ?>
                                        SIMAD dalam mode <?= function_exists('simad_feature_expired_mode') && simad_feature_expired_mode() === 'locked' ? '<strong>terkunci total</strong>' : '<strong>baca saja</strong>'; ?> sampai lisensi diperpanjang.
                                    <?php else: ?>
                                        Masa tenggang tersisa <strong><?= (int) $licenseRenewalGraceLeft; ?> hari</strong><?php if (!empty($licenseRenewal['lock_at'])): ?> (sampai <?= htmlspecialchars(date('d M Y', (int) $licenseRenewal['lock_at']), ENT_QUOTES, 'UTF-8'); ?>)<?php endif; ?>. Setelah itu input/ubah/hapus dinonaktifkan.
                                    <?php endif; ?>
                                </div>
                                <div class="mt-1 small text-muted">Status keterlambatan perpanjangan ini juga dikirim otomatis ke Superadmin melalui heartbeat.</div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>
                    <div class="license-info-grid">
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

                    <?php if ($canManage): ?>
                    <div class="license-activation-panel">
                        <div class="license-activation-head">
                            <span class="license-activation-icon"><i class="fas fa-key"></i></span>
                            <div>
                                <h6><?= $isActiveLike ? 'Ganti / Aktivasi Ulang Lisensi' : 'Aktivasi Lisensi' ?></h6>
                                <p>Masukkan <strong>Token Aktivasi</strong> dari Superadmin. Installation ID dan domain harus sama persis dengan data di Superadmin. Secret/API key akan diterima otomatis dari server (tidak diinput manual).</p>
                            </div>
                        </div>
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
                                    <textarea class="form-control" id="license_key" name="license_key" rows="3" placeholder="Masukkan token aktivasi dari Superadmin" required minlength="8" autocomplete="off" spellcheck="false" style="font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; line-height: 1.5; word-break: break-all; white-space: pre-wrap; resize: vertical;"></textarea>
                                    <small class="form-text text-muted">Tempel token lengkap (64 karakter). Token diverifikasi ke Superadmin melalui backend server. Token/secret tidak disimpan dalam bentuk lengkap di log.</small>
                                </div>
                                <div class="form-group col-md-4 mb-2">
                                    <button type="button" class="btn btn-outline-secondary btn-block mb-2" id="btnToggleLicenseKey"><i class="far fa-eye mr-1"></i> Tampilkan</button>
                                    <button type="submit" class="btn btn-<?= $isActiveLike ? 'warning' : 'primary' ?> btn-block" id="btnActivateLicense">
                                        <i class="fas fa-key mr-1"></i> <?= $isActiveLike ? 'Verifikasi &amp; Ganti Lisensi' : 'Aktifkan Lisensi' ?>
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                    <?php else: ?>
                    <p class="small text-muted mt-3 mb-0"><i class="fas fa-info-circle mr-1"></i>Penggantian lisensi hanya dapat dilakukan oleh admin yang berwenang.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="row license-panel-row">
        <div class="col-lg-6 mb-4">
            <div class="card shadow license-panel-card license-card license-card-features">
                <div class="card-header license-card-header">
                    <div class="license-card-heading">
                        <span class="license-card-icon license-icon-violet"><i class="fas fa-cubes"></i></span>
                        <div>
                            <h6>Paket &amp; Fitur</h6>
                            <div class="license-card-subtitle">Fitur yang tersedia untuk paket aktif</div>
                        </div>
                    </div>
                    <span class="license-count-badge"><i class="fas fa-check"></i><?= count($features) ?> aktif</span>
                </div>
                <div class="card-body">
                    <?php if (empty($features)): ?>
                        <div class="license-empty-state">Belum ada fitur aktif untuk paket ini.</div>
                    <?php else: ?>
                        <div class="table-responsive license-package-scroll">
                            <table class="table table-sm mb-0 license-modern-table">
                                <thead>
                                    <tr>
                                        <th class="text-center">No</th>
                                        <th>Fitur</th>
                                        <th>Kategori</th>
                                        <th class="text-center">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($features as $index => $f): ?>
                                    <?php $code = strtolower((string) ($f['code'] ?? '')); $isOn = in_array($code, $entitled, true); ?>
                                    <tr>
                                        <td class="text-center align-middle text-muted"><?= $index + 1 ?></td>
                                        <td>
                                            <div class="license-feature-name"><?= htmlspecialchars((string) ($f['name'] ?? $code), ENT_QUOTES, 'UTF-8') ?></div>
                                            <div class="license-feature-desc"><?= htmlspecialchars((string) ($f['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></div>
                                        </td>
                                        <td class="align-middle"><span class="license-category-pill"><?= htmlspecialchars((string) ($f['category'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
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
                        <p class="license-feature-note mb-0">Daftar fitur mengikuti paket dari Superadmin. Penegakan akses tetap dilakukan di server (backend), bukan hanya dari tampilan menu.</p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-lg-6 mb-4">
            <div class="card shadow license-panel-card license-card license-card-connection">
                <div class="card-header license-card-header">
                    <div class="license-card-heading">
                        <span class="license-card-icon license-icon-sky"><i class="fas fa-plug"></i></span>
                        <div>
                            <h6>Status Koneksi Superadmin</h6>
                            <div class="license-card-subtitle">Sinkronisasi lisensi &amp; monitoring operasional</div>
                        </div>
                    </div>
                    <span class="badge badge-<?= $connectionBadge ?>"><?= htmlspecialchars($connectionLabel, ENT_QUOTES, 'UTF-8') ?></span>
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
                                        <small class="form-text text-muted">Installation ID terkunci karena lisensi masih aktif/terdaftar. Jika database dipulihkan tanpa data lisensi, ID dapat disamakan kembali dengan Superadmin.</small>
                                    <?php endif; ?>
                                </div>
                                <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-save mr-1"></i>Simpan Konfigurasi</button>
                                <small class="form-text text-muted mt-2">Secret/API key tidak diinput di sini. API Secret diisi otomatis saat aktivasi berhasil.</small>
                            </form>
                            <?php if (!simad_feature_is_local_environment()): ?>
                            <form method="POST" class="mt-3 pt-3 border-top" id="formResetLicenseLocal">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="action" value="reset_license_local">
                                <button type="submit" class="btn btn-outline-danger btn-sm"><i class="fas fa-sync-alt mr-1"></i>Reset Lisensi</button>
                                <small class="form-text text-muted mt-2">Mereset lisensi, secret, token, dan cache fitur lama. URL Superadmin tetap disimpan.</small>
                            </form>
                            <?php endif; ?>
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

    <?php
        $securityRisk = is_array($securityLastScan) ? (string) ($securityLastScan['summary']['risk_level'] ?? '') : '';
        $securityScore = is_array($securityLastScan) ? (int) ($securityLastScan['summary']['score'] ?? 0) : 0;
        $securityTotal = is_array($securityLastScan) ? (int) ($securityLastScan['summary']['total'] ?? 0) : 0;
        $securityByCategory = is_array($securityLastScan['summary']['by_category'] ?? null) ? $securityLastScan['summary']['by_category'] : [];
        $securityFindings = is_array($securityLastScan['findings'] ?? null) ? $securityLastScan['findings'] : [];
        $securityMeta = is_array($securityLastScan['meta'] ?? null) ? $securityLastScan['meta'] : [];

    ?>
    <div class="row">
        <div class="col-12 mb-4">
            <div class="card shadow license-card" id="diagnosa-keamanan">
                <div class="card-header license-card-header">
                    <div class="license-card-heading">
                        <span class="license-card-icon license-icon-sky"><i class="fas fa-shield-alt"></i></span>
                        <div>
                            <h6>Diagnosa Keamanan Instalasi</h6>
                            <div class="license-card-subtitle">Pengunjung &amp; aktivitas mencurigakan, malware, backdoor, kerentanan, integritas file</div>
                        </div>
                    </div>
                    <?php if (is_array($securityLastScan)): ?>
                        <span class="badge badge-<?= htmlspecialchars($securityRisk === '' ? 'secondary' : ($securityRisk === 'critical' || $securityRisk === 'high' ? 'danger' : ($securityRisk === 'medium' ? 'warning' : ($securityRisk === 'clean' ? 'success' : 'info'))), ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars(strtoupper($securityRisk ?: 'UNKNOWN') . ' · ' . $securityScore . '/100', ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <div class="d-flex flex-wrap align-items-center justify-content-between" style="gap: .75rem;">
                        <div class="small text-muted" style="max-width: 680px;">
                            Scan berjalan lokal di server SIMAD. Yang dikirim ke Superadmin hanya metadata temuan keamanan (kategori, tingkat, lokasi file/IP, waktu) — tanpa data siswa, rapor, atau dokumen madrasah.
                            <?php if (!$monitoringConsent): ?>
                                <span class="text-warning font-weight-bold">Consent monitoring belum aktif; hasil scan tidak dikirim.</span>
                            <?php endif; ?>
                        </div>
                        <?php if ($canManage): ?>
                        <form method="POST" class="d-inline" id="formSecurityScan">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="action" value="security_scan">
                            <button type="submit" class="btn btn-primary btn-sm" <?= !$monitoringConsent ? 'title="Aktifkan consent monitoring agar laporan terkirim"' : '' ?>>
                                <i class="fas fa-shield-alt mr-1"></i> Jalankan Diagnosa Keamanan
                            </button>
                        </form>
                        <?php endif; ?>
                    </div>

                    <?php if (!is_array($securityLastScan)): ?>
                        <div class="alert alert-light border small mt-3 mb-0">
                            Belum ada hasil diagnosa keamanan di perangkat ini. Klik tombol di atas atau jadwalkan <code>php scripts/security_scan.php</code> via cron.
                        </div>
                    <?php else: ?>
                        <div class="mt-3 small text-muted">
                            Scan terakhir:
                            <strong><?= htmlspecialchars((string) ($securityLastScan['scanned_at'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></strong>
                            · <?= (int) ($securityMeta['scanned_files'] ?? 0) ?> file PHP dipindai
                            · <?= (int) ($securityMeta['log_lines'] ?? 0) ?> baris access log
                            <?php if (!empty($securityLastScan['sent_ok'])): ?>
                                · <span class="text-success">terkirim ke Superadmin</span>
                            <?php elseif (!empty($securityLastScan['sent'])): ?>
                                · <span class="text-danger">gagal terkirim</span>
                            <?php else: ?>
                                · <span class="text-muted">hanya lokal</span>
                            <?php endif; ?>
                        </div>
                        <?php if (!empty($securityByCategory)): ?>
                        <div class="d-flex flex-wrap mt-2" style="gap: .4rem;">
                            <?php foreach (['visitor' => 'Pengunjung', 'activity' => 'Aktivitas', 'vulnerability' => 'Kerentanan', 'backdoor' => 'Backdoor', 'malware' => 'Malware', 'integrity' => 'Integritas', 'config' => 'Konfigurasi'] as $catKey => $catLabel): ?>
                                <?php $catCount = (int) ($securityByCategory[$catKey] ?? 0); ?>
                                <span class="badge badge-<?= $catCount > 0 ? 'warning' : 'light' ?>"><?= htmlspecialchars($catLabel, ENT_QUOTES, 'UTF-8') ?>: <?= $catCount ?></span>
                            <?php endforeach; ?>
                        </div>
                        <?php endif; ?>
                        <?php if ($securityFindings): ?>
                        <div class="table-responsive mt-3">
                            <table class="table table-sm mb-0 license-modern-table">
                                <thead>
                                    <tr>
                                        <th>Tingkat</th>
                                        <th>Kategori</th>
                                        <th>Temuan</th>
                                        <th>Lokasi</th>
                                        <th>Aktor / IP</th>
                                    </tr>
                                </thead>
                                <tbody>
                                <?php foreach ($securityFindings as $finding): ?>
                                    <?php $sev = strtolower((string) ($finding['severity'] ?? 'low')); ?>
                                    <tr>
                                        <td><span class="badge badge-<?= $sev === 'critical' || $sev === 'high' ? 'danger' : ($sev === 'medium' ? 'warning' : ($sev === 'info' ? 'secondary' : 'info')) ?>"><?= htmlspecialchars(strtoupper($sev), ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td class="small"><?= htmlspecialchars((string) ($finding['category'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td class="small">
                                            <strong><?= htmlspecialchars((string) ($finding['title'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></strong>
                                            <?php if (!empty($finding['evidence'])): ?><div class="text-muted"><?= htmlspecialchars((string) $finding['evidence'], ENT_QUOTES, 'UTF-8') ?></div><?php endif; ?>
                                        </td>
                                        <td class="small text-break"><code><?= htmlspecialchars((string) ($finding['location'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></code></td>
                                        <td class="small text-break"><?= htmlspecialchars((string) (($finding['actor'] ?? '') ?: ($finding['ip_address'] ?? '-')), ENT_QUOTES, 'UTF-8') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                        <?php if ($securityTotal > count($securityFindings)): ?>
                            <div class="small text-muted mt-2">Menampilkan <?= count($securityFindings) ?> temuan teratas dari <?= $securityTotal ?> total temuan lokal.</div>
                        <?php endif; ?>
                        <?php else: ?>
                            <div class="alert alert-success border small mt-3 mb-0"><i class="fas fa-check-circle mr-1"></i>Tidak ada temuan keamanan pada pemindaian terakhir.</div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($canManage): ?>
    <div class="row">
        <div class="col-12 mb-4">
            <div class="card shadow license-card license-card-history">
                <div class="card-header license-card-header">
                    <div class="license-card-heading">
                        <span class="license-card-icon license-icon-slate"><i class="fas fa-history"></i></span>
                        <div>
                            <h6>Riwayat Aktivitas Lisensi</h6>
                            <div class="license-card-subtitle">Otomatis dibersihkan setelah 24 jam</div>
                        </div>
                    </div>
                    <span class="license-meta-badge"><i class="far fa-clock"></i>Maks. 15 aktivitas</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive license-scroll">
                        <table class="table table-sm mb-0 license-modern-table">
                            <thead>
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
                                    <tr><td colspan="5" class="text-center text-muted py-4">Belum ada riwayat aktivitas dalam 24 jam terakhir.</td></tr>
                                <?php else: foreach ($audits as $a): ?>
                                    <tr>
                                        <td class="pl-3 small text-nowrap"><?= htmlspecialchars((string) ($a['event_time'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><span class="license-action-pill"><i class="fas fa-bolt"></i><?= htmlspecialchars((string) ($a['action'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                        <td>
                                            <?php $st = strtolower((string) ($a['status'] ?? '')); ?>
                                            <span class="badge badge-<?= $st === 'success' ? 'success' : ($st === 'failed' ? 'danger' : 'secondary') ?>">
                                                <?= htmlspecialchars((string) ($a['status'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                        <td>
                                            <span class="license-actor">
                                                <span class="license-actor-dot"><i class="fas fa-user"></i></span>
                                                <?= htmlspecialchars((string) ($a['actor_name'] ?? 'Sistem'), ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        </td>
                                        <td class="pr-3"><span class="license-note-text"><?= htmlspecialchars((string) ($a['note'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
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

    var scanForm = document.getElementById('formSecurityScan');
    if (scanForm) {
        var scanSubmitting = false;
        scanForm.addEventListener('submit', function(e) {
            e.preventDefault();
            if (scanSubmitting) { return; }
            if (typeof Swal === 'undefined') { scanForm.submit(); return; }
            scanSubmitting = true;
            var pct = 6, bar = null, pctLabel = null, timer = null;
            var tick = function() {
                if (pct < 90) {
                    pct += Math.max(1, Math.round((90 - pct) / 12));
                    if (pct > 90) { pct = 90; }
                    if (bar) { bar.style.width = pct + '%'; }
                    if (pctLabel) { pctLabel.textContent = pct + '%'; }
                }
            };
            Swal.fire({
                title: '',
                html:
                    '<div style="text-align:left;color:#0f172a;">' +
                        '<div style="display:flex;align-items:center;gap:11px;margin-bottom:14px;">' +
                            '<span style="width:38px;height:38px;border-radius:11px;display:inline-flex;align-items:center;justify-content:center;flex:0 0 auto;color:#1d4ed8;background:#eff6ff;font-size:15px;"><i class="fas fa-shield-alt"></i></span>' +
                            '<div>' +
                                '<div style="font-size:14px;font-weight:800;color:#0f172a;">Menjalankan diagnosa keamanan</div>' +
                                '<div style="margin-top:2px;font-size:12px;color:#64748b;">Memindai file, access log, dan integritas instalasi…</div>' +
                            '</div>' +
                        '</div>' +
                        '<div style="height:12px;overflow:hidden;border-radius:999px;background:#e2e8f0;box-shadow:inset 0 1px 2px rgba(15,23,42,.08);">' +
                            '<div data-bar style="width:6%;height:100%;border-radius:999px;background:linear-gradient(90deg,#2563eb,#22c55e,#2563eb);background-size:200% 100%;transition:width .35s ease;animation:simadScanShimmer 1.4s linear infinite;"></div>' +
                        '</div>' +
                        '<div style="display:flex;justify-content:space-between;gap:12px;margin-top:8px;color:#64748b;font-size:11px;">' +
                            '<span>Mohon tunggu, jangan tutup halaman.</span>' +
                            '<strong data-pct style="color:#1d4ed8;">6%</strong>' +
                        '</div>' +
                    '</div>',
                allowOutsideClick: false,
                allowEscapeKey: false,
                showConfirmButton: false,
                didOpen: function() {
                    var c = Swal.getHtmlContainer();
                    bar = c ? c.querySelector('[data-bar]') : null;
                    pctLabel = c ? c.querySelector('[data-pct]') : null;
                    timer = window.setInterval(tick, 320);
                },
                willClose: function() { if (timer) { window.clearInterval(timer); } }
            });
            window.setTimeout(function() { scanForm.submit(); }, 200);
        });
    }

    var resetForm = document.getElementById('formResetLicenseLocal');
    if (resetForm) {
        resetForm.addEventListener('submit', function(e) {
            e.preventDefault();
            Swal.fire({
                icon: 'warning',
                title: 'Reset lisensi?',
                text: 'Lisensi, secret, token, dan cache fitur lama akan dihapus. Installation ID baru akan dibuat dan siap diaktivasi ulang.',
                showCancelButton: true,
                confirmButtonText: 'Ya, kosongkan',
                cancelButtonText: 'Batal',
                confirmButtonColor: '#dc3545',
                reverseButtons: true
            }).then(function(r){ if (r.isConfirmed) { Swal.fire({title:'Memproses...', allowOutsideClick:false, didOpen:function(){Swal.showLoading();}}); resetForm.submit(); } });
        });
    }
})();
</script>

        </div><!-- /.container-fluid -->
        </div><!-- /.section-body -->
    </section>
</div><!-- /.main-content -->

<?php include __DIR__ . '/../templates/footer.php'; ?>
