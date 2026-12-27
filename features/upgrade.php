<?php
/**
 * Halaman pemberitahuan paket ketika fitur tidak tersedia.
 * Tidak memakai menu agar tetap dapat diakses saat fitur lain diblokir.
 */

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

$status = function_exists('simad_feature_status') ? simad_feature_status() : ['valid' => false, 'error' => 'module_missing'];
$feature = trim((string) ($_GET['feature'] ?? ''));
$reason = trim((string) ($_GET['reason'] ?? 'feature_not_entitled'));
$package = is_array($status['package'] ?? null) ? $status['package'] : null;
$packageName = (string) ($package['name'] ?? 'Paket saat ini');
$isLoggedIn = isset($_SESSION['user_id']);
$level = strtolower((string) ($_SESSION['level'] ?? ''));
$dashboardUrl = function_exists('app_url') ? app_url('admin/dashboard') : '/admin/dashboard';
$loginUrl = function_exists('app_url') ? app_url('login') : '/login';
$registryUrl = function_exists('app_url') ? app_url('admin/feature_registry') : '/admin/feature_registry';
$licenseUrl = function_exists('app_url') ? app_url('admin/lisensi') : '/admin/lisensi';

$reasonText = match ($reason) {
    'config_unavailable' => 'Konfigurasi paket belum tersedia atau tidak dapat diverifikasi.',
    'config_expired' => 'Cache konfigurasi paket sudah melewati batas toleransi offline.',
    'read_only' => 'Masa aktif SIMAD sudah berakhir. Input, ubah, dan hapus data dinonaktifkan sampai lisensi diaktivasi/diperpanjang. Data lama tetap aman dan bisa dilihat, dicetak, serta diekspor.',
    'license_expired' => 'Masa aktif lisensi sudah berakhir dan melewati masa tenggang. SIMAD dikunci sampai lisensi diperpanjang. Data tetap aman dan dapat diakses kembali setelah lisensi diperbarui.',
    default => 'Fitur ini tidak termasuk dalam paket langganan yang aktif.',
};
$isReadOnly = $reason === 'read_only';
$isLockdown = $reason === 'license_expired';
$isAccessBlocked = $isReadOnly || $isLockdown;
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Fitur Tidak Tersedia - SIMAD</title>
    <style>
        :root { color-scheme: light; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 24px; font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", sans-serif; background: #f1f5f9; color: #0f172a; }
        .card { width: min(640px, 100%); background: #fff; border: 1px solid #e2e8f0; border-radius: 20px; padding: 32px; box-shadow: 0 20px 45px -30px rgba(15, 23, 42, .45); }
        .badge { display: inline-flex; align-items: center; gap: 8px; border-radius: 999px; background: #fef3c7; color: #92400e; padding: 6px 12px; font-size: 12px; font-weight: 700; letter-spacing: .02em; }
        h1 { margin: 18px 0 8px; font-size: 24px; line-height: 1.25; }
        p { margin: 0 0 12px; color: #475569; font-size: 14px; line-height: 1.65; }
        code { background: #f1f5f9; border: 1px solid #e2e8f0; border-radius: 6px; padding: 2px 6px; font-size: 12px; }
        .grid { display: grid; gap: 10px; margin: 20px 0; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
        .box { border: 1px solid #e2e8f0; border-radius: 12px; padding: 12px; }
        .box span { display: block; font-size: 10px; text-transform: uppercase; letter-spacing: .08em; color: #94a3b8; }
        .box strong { display: block; margin-top: 4px; font-size: 13px; color: #0f172a; word-break: break-word; }
        .actions { display: flex; flex-wrap: wrap; gap: 10px; margin-top: 22px; }
        .btn { display: inline-flex; align-items: center; justify-content: center; border-radius: 10px; padding: 10px 16px; font-size: 13px; font-weight: 700; text-decoration: none; }
        .btn-primary { background: #0f172a; color: #fff; }
        .btn-secondary { border: 1px solid #e2e8f0; color: #334155; background: #fff; }
        .muted { margin-top: 18px; font-size: 11px; color: #94a3b8; }
    </style>
</head>
<body>
<div class="card">
    <span class="badge"><?= $isLockdown ? 'Lisensi berakhir' : ($isReadOnly ? 'Masa aktif berakhir' : 'Paket perlu ditingkatkan') ?></span>
    <h1><?= $isLockdown ? 'Masa aktif lisensi berakhir' : ($isReadOnly ? 'SIMAD dalam mode baca saja' : 'Fitur ini belum tersedia pada paket Anda') ?></h1>
    <p><?= htmlspecialchars($reasonText, ENT_QUOTES, 'UTF-8') ?></p>
    <?php if ($feature !== ''): ?>
        <p>Kode fitur: <code><?= htmlspecialchars($feature, ENT_QUOTES, 'UTF-8') ?></code></p>
    <?php endif; ?>
    <div class="grid">
        <div class="box"><span>Paket aktif</span><strong><?= htmlspecialchars($packageName, ENT_QUOTES, 'UTF-8') ?></strong></div>
        <div class="box"><span>Versi konfigurasi</span><strong><?= $status['config_version'] !== null ? 'v' . (int) $status['config_version'] : 'Belum tersedia' ?></strong></div>
        <div class="box"><span>Fitur terdaftar</span><strong><?= (int) ($status['feature_count'] ?? 0) ?></strong></div>
        <div class="box"><span>Cache konfigurasi</span><strong><?= !empty($status['valid']) ? 'Valid' : 'Tidak valid' ?></strong></div>
    </div>
    <p>Hubungi administrator layanan SIMAD untuk menambahkan fitur ini ke paket, atau gunakan paket yang mencakup modul tersebut.</p>
    <div class="actions">
        <?php if ($isLoggedIn): ?>
            <a class="btn btn-primary" href="<?= htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') ?>">Kembali ke dashboard</a>
        <?php else: ?>
            <a class="btn btn-primary" href="<?= htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8') ?>">Masuk ke SIMAD</a>
        <?php endif; ?>
        <?php if (in_array($level, ['admin', 'super_admin'], true)): ?>
            <?php if ($isAccessBlocked): ?>
                <a class="btn btn-primary" href="<?= htmlspecialchars($licenseUrl, ENT_QUOTES, 'UTF-8') ?>"><?= $isLockdown ? 'Perpanjang lisensi' : 'Aktivasi lisensi' ?></a>
            <?php endif; ?>
            <a class="btn btn-secondary" href="<?= htmlspecialchars($registryUrl, ENT_QUOTES, 'UTF-8') ?>">Status fitur &amp; sinkronisasi</a>
        <?php endif; ?>
    </div>
    <p class="muted">SIMAD tidak menghapus data ketika fitur tidak tersedia. Data tetap aman dan dapat diakses kembali setelah paket diperbarui.</p>
</div>
</body>
</html>
