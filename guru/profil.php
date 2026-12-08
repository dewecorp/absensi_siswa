<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/ai_helper.php';

if (!isAuthorized(['guru', 'wali'])) {
    redirect('../login.php');
}

ai_helper_schema($pdo);

$school_profile = getSchoolProfile($pdo);

if ($_SESSION['level'] == 'guru' || $_SESSION['level'] == 'wali') {
    $stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
} else {
    $stmt = $pdo->prepare("SELECT g.* FROM tb_guru g JOIN tb_pengguna p ON g.id_guru = p.id_guru WHERE p.id_pengguna = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
}

if (!$teacher) {
    redirect('../login.php');
}

if (!isset($_SESSION['nama_guru']) || empty($_SESSION['nama_guru'])) {
    $_SESSION['nama_guru'] = $teacher['nama_guru'];
}

$message = null;

// Handle profile update via modal (AJAX)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_profile_modal'])) {
    header('Content-Type: application/json');
    $nama_guru = trim((string)($_POST['nama_guru'] ?? ''));
    $jenis_kelamin = trim((string)($_POST['jenis_kelamin'] ?? ''));
    $tempat_lahir = trim((string)($_POST['tempat_lahir'] ?? ''));
    $tanggal_lahir = !empty($_POST['tanggal_lahir']) ? $_POST['tanggal_lahir'] : null;
    $tmt = !empty($_POST['tmt']) ? $_POST['tmt'] : null;

    if ($nama_guru === '') {
        echo json_encode(['success' => false, 'message' => 'Nama guru wajib diisi.']);
        exit;
    }
    if (!in_array($jenis_kelamin, ['Laki-laki', 'Perempuan'], true)) {
        echo json_encode(['success' => false, 'message' => 'Jenis kelamin tidak valid.']);
        exit;
    }
    if ($tanggal_lahir !== null) {
        $parts = explode('-', $tanggal_lahir);
        if (count($parts) !== 3 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
            echo json_encode(['success' => false, 'message' => 'Tanggal lahir tidak valid.']);
            exit;
        }
    }

    try {
        $stmt = $pdo->prepare("UPDATE tb_guru SET nama_guru=?, jenis_kelamin=?, tempat_lahir=?, tanggal_lahir=?, tmt=? WHERE id_guru=?");
        $stmt->execute([$nama_guru, $jenis_kelamin, ($tempat_lahir ?: null), $tanggal_lahir, $tmt, $teacher['id_guru']]);
        $_SESSION['nama_guru'] = $nama_guru;
        $_SESSION['nama'] = $nama_guru;
        logActivity($pdo, $teacher['nuptk'] ?? 'system', 'Ubah Profil', 'Guru memperbarui profil sendiri');
        echo json_encode(['success' => true, 'message' => 'Profil berhasil diperbarui!']);
    } catch (Exception $e) {
        echo json_encode(['success' => false, 'message' => 'Gagal menyimpan profil.']);
    }
    exit;
}

// Handle non-AJAX fallback
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['update_profile'])) {
    $nama_guru = trim((string)($_POST['nama_guru'] ?? ''));
    $jenis_kelamin = trim((string)($_POST['jenis_kelamin'] ?? ''));
    $tempat_lahir = trim((string)($_POST['tempat_lahir'] ?? ''));
    $tanggal_lahir = !empty($_POST['tanggal_lahir']) ? $_POST['tanggal_lahir'] : null;
    $tmt = !empty($_POST['tmt']) ? $_POST['tmt'] : null;

    if ($nama_guru === '') {
        $message = ['type' => 'warning', 'text' => 'Nama guru wajib diisi.'];
    } elseif (!in_array($jenis_kelamin, ['Laki-laki', 'Perempuan'], true)) {
        $message = ['type' => 'warning', 'text' => 'Jenis kelamin tidak valid.'];
    } elseif ($tanggal_lahir !== null) {
        $parts = explode('-', $tanggal_lahir);
        if (count($parts) !== 3 || !checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])) {
            $message = ['type' => 'warning', 'text' => 'Tanggal lahir tidak valid.'];
        }
    }

    if ($message === null) {
        try {
            $stmt = $pdo->prepare("UPDATE tb_guru SET nama_guru=?, jenis_kelamin=?, tempat_lahir=?, tanggal_lahir=?, tmt=? WHERE id_guru=?");
            $stmt->execute([$nama_guru, $jenis_kelamin, ($tempat_lahir ?: null), $tanggal_lahir, $tmt, $teacher['id_guru']]);
            $_SESSION['nama_guru'] = $nama_guru;
            $_SESSION['nama'] = $nama_guru;
            $message = ['type' => 'success', 'text' => 'Profil berhasil diperbarui.'];
            logActivity($pdo, $teacher['nuptk'] ?? 'system', 'Ubah Profil', 'Guru memperbarui profil sendiri');
            $stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
            $stmt->execute([$teacher['id_guru']]);
            $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
        } catch (Exception $e) {
            $message = ['type' => 'danger', 'text' => 'Gagal menyimpan profil.'];
        }
    }
}

// Handle konektor guru (simpan salah satu penyedia: Gemini atau OpenAI)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['simpan_konektor_ai'])) {
    $provider = in_array($_POST['ai_provider'] ?? '', ['gemini', 'openai'], true) ? $_POST['ai_provider'] : 'gemini';
    $gemail = trim((string)($_POST['ai_gemini_email'] ?? ''));
    $gkey = trim((string)($_POST['ai_gemini_key'] ?? ''));
    $oemail = trim((string)($_POST['ai_openai_email'] ?? ''));
    $okey = trim((string)($_POST['ai_openai_key'] ?? ''));
    try {
        if ($provider === 'gemini') {
            $stmt = $pdo->prepare("UPDATE tb_guru SET ai_provider=?, ai_gemini_email=?, ai_gemini_key=?, ai_gemini_model=NULL WHERE id_guru=?");
            $stmt->execute(['gemini', ($gemail !== '' ? $gemail : null), ($gkey !== '' ? $gkey : null), $teacher['id_guru']]);
        } else {
            $stmt = $pdo->prepare("UPDATE tb_guru SET ai_provider=?, ai_openai_email=?, ai_openai_key=?, ai_openai_model=NULL WHERE id_guru=?");
            $stmt->execute(['openai', ($oemail !== '' ? $oemail : null), ($okey !== '' ? $okey : null), $teacher['id_guru']]);
        }
        $message = ['type' => 'success', 'text' => 'Konektor berhasil disimpan.'];
        $stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
        $stmt->execute([$teacher['id_guru']]);
        $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $message = ['type' => 'danger', 'text' => 'Gagal menyimpan konektor: ' . $e->getMessage()];
    }
}

// Handle tes koneksi guru (pakai nilai dari form saat itu, fallback ke tersimpan)
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['tes_konektor_ai'])) {
    $provider = in_array($_POST['ai_provider'] ?? '', ['gemini', 'openai'], true) ? $_POST['ai_provider'] : 'gemini';
    $cfg = ai_guru_config($pdo, (int)$teacher['id_guru']);
    if ($provider === 'openai') {
        $tkey = trim((string)($_POST['ai_openai_key'] ?? ''));
        $tmodel = trim((string)($_POST['ai_openai_model'] ?? ''));
        $temail = trim((string)($_POST['ai_openai_email'] ?? ''));
        [$ok, $note] = ai_test_connection('openai', ($tkey !== '' ? $tkey : $cfg['openai_key']), ($tmodel !== '' ? $tmodel : $cfg['openai_model']), ($temail !== '' ? $temail : $cfg['openai_email']));
    } else {
        $tkey = trim((string)($_POST['ai_gemini_key'] ?? ''));
        $tmodel = trim((string)($_POST['ai_gemini_model'] ?? ''));
        $temail = trim((string)($_POST['ai_gemini_email'] ?? ''));
        $pakai_bersama = ($tkey === '' && !empty($cfg['is_system_key']));
        [$ok, $note] = ai_test_connection('gemini', ($tkey !== '' ? $tkey : $cfg['gemini_key']), ($tmodel !== '' ? $tmodel : $cfg['gemini_model']), ($temail !== '' ? $temail : $cfg['gemini_email']));
        if ($ok && $pakai_bersama) {
            $note .= ' (memakai kunci server madrasah)';
        }
    }
    $message = ['type' => $ok ? 'success' : 'danger', 'text' => $note];
}

// Handle password change
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['ubah_password'])) {
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if (empty($current_password) || empty($new_password) || empty($confirm_password)) {
        $message = ['type' => 'warning', 'text' => 'Harap lengkapi semua field!'];
    } elseif ($new_password !== $confirm_password) {
        $message = ['type' => 'warning', 'text' => 'Password baru dan konfirmasi password tidak sama!'];
    } elseif (strlen($new_password) < 6) {
        $message = ['type' => 'warning', 'text' => 'Password baru minimal 6 karakter!'];
    } else {
        if ($teacher['password'] && password_verify($current_password, $teacher['password'])) {
            $hashed_password = hashPassword($new_password);
            $stmt = $pdo->prepare("UPDATE tb_guru SET password=?, password_plain=? WHERE id_guru=?");
            if ($stmt->execute([$hashed_password, $new_password, $teacher['id_guru']])) {
                $message = ['type' => 'success', 'text' => 'Password berhasil diubah!'];
                logActivity($pdo, $teacher['nuptk'] ?? 'system', 'Ubah Password', 'Guru mengubah password sendiri');
                $stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
                $stmt->execute([$teacher['id_guru']]);
                $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
            } else {
                $message = ['type' => 'danger', 'text' => 'Gagal mengubah password!'];
            }
        } else {
            $message = ['type' => 'danger', 'text' => 'Password lama tidak benar!'];
        }
    }
}

$page_title = 'Profil & Pengaturan';
include '../templates/user_header.php';
?>
<style>
.profile-card .card-body {
    font-size: 12pt;
}
/* Konektor modern */
.connector-card { border: 0; border-radius: 18px; overflow: hidden; box-shadow: 0 12px 32px rgba(15,23,42,.08); }
.connector-card-header { display: flex; align-items: center; justify-content: space-between; padding: 18px 22px; background: linear-gradient(135deg,#eef6ff 0%,#f5f3ff 100%); border-bottom: 1px solid #e6edf8; }
.connector-head-left { display: flex; align-items: center; gap: 12px; }
.connector-icon { width: 46px; height: 46px; border-radius: 14px; display: inline-flex; align-items: center; justify-content: center; background: linear-gradient(135deg,#3b82f6,#6366f1); color: #fff; font-size: 18px; box-shadow: 0 8px 18px rgba(59,130,246,.32); }
.connector-title { margin: 0; font-size: 17px; font-weight: 800; color: #0f172a; letter-spacing: -.01em; }
.connector-subtitle { font-size: 12px; color: #64748b; }
.connector-badge { display: inline-flex; align-items: center; gap: 6px; border-radius: 999px; padding: 6px 12px; font-size: 12px; font-weight: 700; background: #e0f2fe; color: #0369a1; }
.connector-body-note { font-size: 13px; color: #64748b; margin-bottom: 16px; }
.connector-provider-row { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 18px; }
.connector-provider-row .custom-control { padding: 10px 16px 10px 2.25rem; margin: 0; border: 1px solid #e2e8f0; border-radius: 12px; background: #fff; transition: all .18s ease; }
.connector-provider-row .custom-control:hover { border-color: #93c5fd; box-shadow: 0 6px 16px rgba(59,130,246,.12); }
.connector-provider-row .custom-control.active { border-color: #3b82f6; background: #eff6ff; box-shadow: 0 8px 18px rgba(59,130,246,.16); }
.connector-provider-row .custom-control-label { cursor: pointer; }
.connector-panel { border-radius: 16px; border: 1px solid #e2e8f0; padding: 18px; }
.connector-panel.is-gemini { border-color: #bbf7d0; background: linear-gradient(180deg,#f0fdf4 0%,#f7fefb 100%); }
.connector-panel.is-openai { border-color: #bfdbfe; background: linear-gradient(180deg,#eff6ff 0%,#f8fbff 100%); }
.connector-panel-title { font-size: 13px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; margin-bottom: 14px; display: flex; align-items: center; gap: 8px; }
.connector-key-wrap { position: relative; }
.connector-key-wrap .form-control { border-radius: 10px; padding-right: 42px; height: auto; padding-top: 10px; padding-bottom: 10px; }
.connector-key-wrap .key-toggle { position: absolute; right: 10px; top: 50%; transform: translateY(-50%); border: 0; background: transparent; color: #64748b; padding: 4px 6px; line-height: 1; cursor: pointer; z-index: 4; transition: .18s; }
.connector-key-wrap .key-toggle:hover { color: #2563eb; }
.connector-key-wrap .key-toggle:focus { outline: none; color: #2563eb; }
.connector-actions { display: flex; gap: 10px; flex-wrap: wrap; margin-top: 6px; }
.connector-actions .btn { border-radius: 11px; font-weight: 700; padding: 10px 18px; }
.connector-actions .btn-primary { background: linear-gradient(135deg,#3b82f6,#4f46e5); border: 0; box-shadow: 0 8px 18px rgba(59,130,246,.28); }
.connector-actions .btn-outline-info { border-color: #38bdf8; color: #0284c7; }
.connector-actions .btn-outline-info:hover { background: #38bdf8; color: #fff; }
.connector-mobile .profile-section-header { background: linear-gradient(135deg,#eef6ff,#f5f3ff); border-radius: 16px 16px 0 0; }
.key-toggle i { pointer-events: none; }
</style>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Profil & Pengaturan</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Profil & Pengaturan</div>
            </div>
        </div>

        <div class="section-body">
            <!-- ==========================================
                 DESKTOP VIEW (ORIGINAL LAYOUT UNCHANGED)
                 ========================================== -->
            <div class="nilai-desktop-view">
            <div class="row">
                <div class="col-12 col-lg-6 mb-4">
                    <div class="card profile-card shadow-sm h-100">
                        <div class="card-header">
                            <h4><i class="fas fa-id-card mr-2"></i>Data Diri</h4>
                            <div class="card-header-action">
                                <a href="#" class="text-primary" data-toggle="modal" data-target="#editProfileModal" title="Edit Profil">
                                    <i class="fas fa-pen fa-lg"></i>
                                </a>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="text-center mb-3">
                                <div class="d-inline-block position-relative">
                                    <?php echo getTeacherAvatarImage($teacher, 110); ?>
                                    <button type="button" class="btn btn-light btn-sm rounded-circle shadow position-absolute" style="bottom:4px;right:4px;width:34px;height:34px;padding:0;" title="Ubah Foto Profil" onclick="document.getElementById('foto_profil_input').click()"><i class="fas fa-camera text-primary"></i></button>
                                    <input type="file" id="foto_profil_input" accept="image/jpeg,image/png,image/jpg" style="display:none;">
                                </div>
                                <h4 class="mt-2 mb-1 font-weight-bold"><?php echo htmlspecialchars($teacher['nama_guru']); ?></h4>
                                <span class="badge badge-primary"><?php echo htmlspecialchars($teacher['kode_guru'] ?? '-'); ?></span>
                                <span class="badge badge-info"><?php echo htmlspecialchars($teacher['pendidikan'] ?? '-'); ?></span>
                            </div>
                            <hr>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">Nama Lengkap</div>
                                <div class="col-7"><?php echo htmlspecialchars($teacher['nama_guru']); ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">Kode Guru</div>
                                <div class="col-7"><?php echo htmlspecialchars($teacher['kode_guru'] ?? '-'); ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">NUPTK</div>
                                <div class="col-7"><?php echo htmlspecialchars($teacher['nuptk']); ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">Jenis Kelamin</div>
                                <div class="col-7"><?php echo htmlspecialchars($teacher['jenis_kelamin']); ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">Tempat Lahir</div>
                                <div class="col-7"><?php echo htmlspecialchars($teacher['tempat_lahir'] ?? '-'); ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">Tanggal Lahir</div>
                                <div class="col-7"><?php echo !empty($teacher['tanggal_lahir']) ? date('d-m-Y', strtotime($teacher['tanggal_lahir'])) : '-'; ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">Pendidikan</div>
                                <div class="col-7"><?php echo htmlspecialchars(!empty($teacher['pendidikan']) ? $teacher['pendidikan'] : '-'); ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold">TMT</div>
                                <div class="col-7"><?php echo !empty($teacher['tmt']) ? date('d-m-Y', strtotime($teacher['tmt'])) : '-'; ?></div>
                            </div>
                            <div class="row mb-2">
                                <div class="col-5 font-weight-bold text-success">Masa Bakti</div>
                                <div class="col-7 font-weight-bold text-success"><?php echo calculateMasaBakti($teacher['tmt'] ?? null); ?></div>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-12 col-lg-6 mb-4">
                    <div class="card shadow-sm h-100">
                        <div class="card-header">
                            <h4><i class="fas fa-key mr-2"></i>Ubah Password</h4>
                        </div>
                        <div class="card-body">
                            <form method="POST" action="">
                                <div class="form-group">
                                    <label>Password Lama</label>
                                    <input type="password" class="form-control" name="current_password" required>
                                </div>
                                <div class="form-group">
                                    <label>Password Baru</label>
                                    <input type="password" class="form-control" name="new_password" minlength="6" required>
                                    <small class="form-text text-muted">Minimal 6 karakter</small>
                                </div>
                                <div class="form-group">
                                    <label>Konfirmasi Password Baru</label>
                                    <input type="password" class="form-control" name="confirm_password" minlength="6" required>
                                </div>
                                <button type="submit" name="ubah_password" class="btn btn-primary"><i class="fas fa-key mr-2"></i>Ubah Password</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            <div class="row">
                <div class="col-12">
                    <?php $ai_cfg = ai_guru_config($pdo, (int)$teacher['id_guru']); ?>
                    <div class="card connector-card">
                        <div class="connector-card-header">
                            <div class="connector-head-left">
                                <span class="connector-icon"><i class="fas fa-plug"></i></span>
                                <div>
                                    <h4 class="connector-title">Konektor</h4>
                                    <div class="connector-subtitle">Akun Guru &middot; penyedia pembuatan soal otomatis</div>
                                </div>
                            </div>
                            <span class="connector-badge"><i class="fas fa-circle" style="font-size:7px;"></i> <?= htmlspecialchars($ai_cfg['provider'] === 'openai' ? 'ChatGPT' : 'Gemini') ?></span>
                        </div>
                        <div class="card-body" style="padding:22px;">
                            <p class="connector-body-note">Pilih <strong>salah satu penyedia</strong> yang ingin dipakai. Tidak wajib mengisi keduanya.</p>
                            <form method="POST" action="">
                                <div class="row">
                                    <div class="col-md-12 mb-3">
                                        <label class="font-weight-bold d-block">Pilih Penyedia yang Ingin Digunakan:</label>
                                        <div class="connector-provider-row">
                                            <div class="custom-control custom-radio custom-control-inline mr-4">
                                                <input type="radio" id="prov_gemini" name="ai_provider" value="gemini" class="custom-control-input" <?= $ai_cfg['provider'] === 'gemini' ? 'checked' : '' ?>>
                                                <label class="custom-control-label font-weight-bold text-success" for="prov_gemini">
                                                    <i class="fas fa-check-circle mr-1"></i> Google Gemini <span class="badge badge-success ml-1">Rekomendasi</span>
                                                </label>
                                            </div>
                                            <div class="custom-control custom-radio custom-control-inline">
                                                <input type="radio" id="prov_openai" name="ai_provider" value="openai" class="custom-control-input" <?= $ai_cfg['provider'] === 'openai' ? 'checked' : '' ?>>
                                                <label class="custom-control-label font-weight-bold text-primary" for="prov_openai">
                                                    <i class="fas fa-robot mr-1"></i> ChatGPT (OpenAI)
                                                </label>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <!-- Form Gemini -->
                                <div class="connector-panel is-gemini mb-3" id="wrap_gemini" style="<?= $ai_cfg['provider'] === 'openai' ? 'display:none;' : '' ?>">
                                    <h6 class="connector-panel-title text-success"><i class="fas fa-check-circle"></i> Pengaturan Google Gemini</h6>

                                    <?php if (!empty($ai_cfg['is_system_key'])): ?>
                                        <div class="alert alert-success small mb-3">
                                            <i class="fas fa-check-circle mr-1"></i> <strong>Kunci server madrasah AKTIF.</strong>
                                            Generate soal langsung bisa dipakai.
                                        </div>
                                    <?php endif; ?>

                                    <div class="row">
                                        <div class="col-md-12 form-group">
                                            <label class="small font-weight-bold mb-1">Gemini API Key: <span class="text-danger">*</span></label>
                                            <div class="connector-key-wrap">
    <input type="password" name="ai_gemini_key" class="form-control" value="<?= htmlspecialchars($ai_cfg['gemini_key_pribadi'] ?? '') ?>" placeholder="AIzaSy..." autocomplete="new-password">
    <button type="button" class="key-toggle" aria-label="Tampilkan API key" title="Tampilkan / sembunyikan"><i class="fas fa-eye"></i></button>
</div>
                                            <small class="text-muted d-block mt-1">Belum punya API key? Buat gratis di <a href="https://aistudio.google.com/apikey" target="_blank" rel="noopener"><i class="fas fa-external-link-alt fa-xs mr-1"></i>Buat API Key &raquo;</a></small>
                                        </div>
                                    </div>
                                </div>

                                <!-- Form ChatGPT OpenAI -->
                                <div class="connector-panel is-openai mb-3" id="wrap_openai" style="<?= $ai_cfg['provider'] === 'gemini' ? 'display:none;' : '' ?>">
                                    <h6 class="connector-panel-title text-primary"><i class="fas fa-robot"></i> Pengaturan ChatGPT (OpenAI)</h6>
                                    <div class="row">
                                        <div class="col-md-6 form-group">
                                            <label class="small font-weight-bold mb-1">Email Akun ChatGPT:</label>
                                            <input type="email" name="ai_openai_email" class="form-control" value="<?= htmlspecialchars($ai_cfg['openai_email']) ?>" placeholder="nama@email.com">
                                            <small class="text-muted d-block mt-1">Email akun OpenAI Anda.</small>
                                        </div>
                                        <div class="col-md-6 form-group">
                                            <label class="small font-weight-bold mb-1">OpenAI API Key: <span class="text-danger">*</span></label>
                                            <div class="connector-key-wrap">
    <input type="password" name="ai_openai_key" class="form-control" value="<?= htmlspecialchars($ai_cfg['openai_key']) ?>" placeholder="sk-..." autocomplete="new-password">
    <button type="button" class="key-toggle" aria-label="Tampilkan API key" title="Tampilkan / sembunyikan"><i class="fas fa-eye"></i></button>
</div>
                                            <small class="text-muted d-block mt-1">Lihat di <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener">platform.openai.com &raquo;</a></small>
                                        </div>
                                    </div>
                                </div>

                                <div class="connector-actions">
                                    <button type="submit" name="simpan_konektor_ai" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Konektor</button>
                                    <button type="submit" name="tes_konektor_ai" class="btn btn-outline-info"><i class="fas fa-plug mr-1"></i>Tes Koneksi</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
            </div> <!-- End .nilai-desktop-view -->

            <!-- ==========================================
                 MOBILE APP VIEW (MODERN APP UX)
                 ========================================== -->
            <div class="nilai-mobile-app">
                <div class="profile-mobile-app">
                    <!-- Hero Profile Header -->
                    <div class="profile-hero-card">
                        <div class="profile-avatar-wrap">
                            <?php 
                            $avatarHtml = getTeacherAvatarImage($teacher, 96);
                            // Ensure class profile-avatar-img
                            $avatarHtml = preg_replace('/class="([^"]*)"/', 'class="$1 profile-avatar-img"', $avatarHtml);
                            echo $avatarHtml;
                            ?>
                            <button type="button" class="profile-avatar-camera-btn" title="Ubah Foto Profil" onclick="document.getElementById('foto_profil_input_m').click()">
                                <i class="fas fa-camera"></i>
                            </button>
                            <input type="file" id="foto_profil_input_m" accept="image/jpeg,image/png,image/jpg" style="display:none;" onchange="$('#foto_profil_input')[0].files = this.files; $('#foto_profil_input').trigger('change');">
                        </div>

                        <div class="profile-user-name"><?php echo htmlspecialchars($teacher['nama_guru']); ?></div>
                        <div class="profile-badge-row">
                            <span class="profile-pill-badge"><i class="fas fa-id-badge mr-1"></i>Kode: <?php echo htmlspecialchars($teacher['kode_guru'] ?? '-'); ?></span>
                            <span class="profile-pill-badge"><i class="fas fa-graduation-cap mr-1"></i><?php echo htmlspecialchars($teacher['pendidikan'] ?? '-'); ?></span>
                            <span class="profile-pill-badge"><i class="fas fa-user-tie mr-1"></i><?= ucfirst($_SESSION['level'] ?? 'Guru') ?></span>
                        </div>

                        <div class="profile-hero-actions">
                            <button type="button" class="profile-hero-btn" data-toggle="modal" data-target="#editProfileModal">
                                <i class="fas fa-pen"></i> Edit Profil
                            </button>
                            <button type="button" class="profile-hero-btn" data-toggle="modal" data-target="#modalPasswordMobile">
                                <i class="fas fa-key"></i> Password
                            </button>
                        </div>
                    </div>

                    <!-- Shortcut Tiles -->
                    <div class="profile-section-card">
                        <div class="profile-section-header">
                            <span class="profile-section-title">
                                <i class="fas fa-bolt text-warning"></i> Menu Pintas
                            </span>
                        </div>
                        <div class="profile-shortcut-grid">
                            <a href="dashboard.php" class="profile-shortcut-tile">
                                <div class="profile-shortcut-icon" style="background:#e0f2fe;color:#0284c7;">
                                    <i class="fas fa-home"></i>
                                </div>
                                <div>
                                    <div class="profile-shortcut-name">Dashboard</div>
                                    <div class="profile-shortcut-sub">Beranda</div>
                                </div>
                            </a>
                            <a href="nilai_harian.php" class="profile-shortcut-tile">
                                <div class="profile-shortcut-icon" style="background:#ecfdf5;color:#059669;">
                                    <i class="fas fa-pen-alt"></i>
                                </div>
                                <div>
                                    <div class="profile-shortcut-name">Nilai Harian</div>
                                    <div class="profile-shortcut-sub">Entri Nilai</div>
                                </div>
                            </a>
                            <a href="rekap_nilai.php" class="profile-shortcut-tile">
                                <div class="profile-shortcut-icon" style="background:#fef3c7;color:#d97706;">
                                    <i class="fas fa-trophy"></i>
                                </div>
                                <div>
                                    <div class="profile-shortcut-name">Rekap Nilai</div>
                                    <div class="profile-shortcut-sub">Peringkat</div>
                                </div>
                            </a>
                            <a href="jadwal_mengajar.php" class="profile-shortcut-tile">
                                <div class="profile-shortcut-icon" style="background:#f3e8ff;color:#9333ea;">
                                    <i class="fas fa-calendar-alt"></i>
                                </div>
                                <div>
                                    <div class="profile-shortcut-name">Jadwal</div>
                                    <div class="profile-shortcut-sub">Mengajar</div>
                                </div>
                            </a>
                        </div>
                    </div>

                    <!-- Detail Data Diri -->
                    <div class="profile-section-card">
                        <div class="profile-section-header">
                            <span class="profile-section-title">
                                <i class="fas fa-id-card text-primary"></i> Data Pribadi & Kepegawaian
                            </span>
                            <button type="button" class="btn btn-sm btn-light text-primary font-weight-bold" data-toggle="modal" data-target="#editProfileModal" style="border-radius:8px;">
                                <i class="fas fa-pen mr-1"></i>Ubah
                            </button>
                        </div>
                        <div class="profile-cell-list">
                            <div class="profile-cell-item">
                                <div class="profile-cell-left"><i class="fas fa-fingerprint"></i> NUPTK</div>
                                <div class="profile-cell-right"><?php echo htmlspecialchars($teacher['nuptk'] ?: '-'); ?></div>
                            </div>
                            <div class="profile-cell-item">
                                <div class="profile-cell-left"><i class="fas fa-venus-mars"></i> Jenis Kelamin</div>
                                <div class="profile-cell-right"><?php echo htmlspecialchars($teacher['jenis_kelamin'] ?: '-'); ?></div>
                            </div>
                            <div class="profile-cell-item">
                                <div class="profile-cell-left"><i class="fas fa-map-marker-alt"></i> Tempat Lahir</div>
                                <div class="profile-cell-right"><?php echo htmlspecialchars($teacher['tempat_lahir'] ?? '-'); ?></div>
                            </div>
                            <div class="profile-cell-item">
                                <div class="profile-cell-left"><i class="fas fa-birthday-cake"></i> Tanggal Lahir</div>
                                <div class="profile-cell-right"><?php echo !empty($teacher['tanggal_lahir']) ? date('d-m-Y', strtotime($teacher['tanggal_lahir'])) : '-'; ?></div>
                            </div>
                            <div class="profile-cell-item">
                                <div class="profile-cell-left"><i class="fas fa-calendar-check"></i> TMT</div>
                                <div class="profile-cell-right"><?php echo !empty($teacher['tmt']) ? date('d-m-Y', strtotime($teacher['tmt'])) : '-'; ?></div>
                            </div>
                            <div class="profile-cell-item">
                                <div class="profile-cell-left"><i class="fas fa-clock text-success"></i> Masa Bakti</div>
                                <div class="profile-cell-right text-success font-weight-bold"><?php echo calculateMasaBakti($teacher['tmt'] ?? null); ?></div>
                            </div>
                        </div>
                    </div>

                    <!-- Konektor Collapsible Card -->
                    <div class="profile-section-card connector-mobile">
                        <div class="profile-section-header" style="cursor:pointer;" onclick="$('#collapseAiMobile').slideToggle(200);">
                            <span class="profile-section-title">
                                <i class="fas fa-plug text-info"></i> Konektor
                            </span>
                            <span class="badge badge-info"><?= htmlspecialchars($ai_cfg['provider'] === 'openai' ? 'ChatGPT' : 'Gemini') ?> <i class="fas fa-chevron-down ml-1"></i></span>
                        </div>
                        <div id="collapseAiMobile" style="display:none; padding:16px;">
                            <form method="POST" action="">
                                <div class="form-group mb-2">
                                    <label class="small font-weight-bold">Penyedia:</label>
                                    <div class="connector-provider-row">
                                        <div class="custom-control custom-radio">
                                            <input type="radio" id="prov_gemini_m" name="ai_provider" value="gemini" class="custom-control-input" <?= $ai_cfg['provider'] === 'gemini' ? 'checked' : '' ?> onchange="$('input[name=ai_provider][value=gemini]').prop('checked', true).trigger('change');">
                                            <label class="custom-control-label small font-weight-bold text-success" for="prov_gemini_m">Gemini</label>
                                        </div>
                                        <div class="custom-control custom-radio">
                                            <input type="radio" id="prov_openai_m" name="ai_provider" value="openai" class="custom-control-input" <?= $ai_cfg['provider'] === 'openai' ? 'checked' : '' ?> onchange="$('input[name=ai_provider][value=openai]').prop('checked', true).trigger('change');">
                                            <label class="custom-control-label small font-weight-bold text-primary" for="prov_openai_m">OpenAI</label>
                                        </div>
                                    </div>
                                </div>
                                <div class="form-group mb-3" id="wrap_gemini_m" style="<?= $ai_cfg['provider'] === 'openai' ? 'display:none;' : '' ?>">
                                    <label class="small font-weight-bold">Gemini API Key:</label>
                                    <div class="connector-key-wrap">
    <input type="password" name="ai_gemini_key" class="form-control form-control-sm" value="<?= htmlspecialchars($ai_cfg['gemini_key_pribadi'] ?? '') ?>" placeholder="Kunci API..." autocomplete="new-password">
    <button type="button" class="key-toggle" aria-label="Tampilkan API key" title="Tampilkan / sembunyikan"><i class="fas fa-eye"></i></button>
</div>
                                </div>
                                <div class="form-group mb-3" id="wrap_openai_m" style="<?= $ai_cfg['provider'] === 'gemini' ? 'display:none;' : '' ?>">
                                    <label class="small font-weight-bold">Email Akun ChatGPT:</label>
                                    <input type="email" name="ai_openai_email" class="form-control form-control-sm mb-2" value="<?= htmlspecialchars($ai_cfg['openai_email']) ?>" placeholder="nama@email.com">
                                    <label class="small font-weight-bold">OpenAI API Key:</label>
                                    <div class="connector-key-wrap">
    <input type="password" name="ai_openai_key" class="form-control form-control-sm" value="<?= htmlspecialchars($ai_cfg['openai_key']) ?>" placeholder="sk-..." autocomplete="new-password">
    <button type="button" class="key-toggle" aria-label="Tampilkan API key" title="Tampilkan / sembunyikan"><i class="fas fa-eye"></i></button>
</div>
                                </div>
                                <div class="d-flex" style="gap:6px;">
                                    <button type="submit" name="simpan_konektor_ai" class="btn btn-primary btn-sm flex-fill font-weight-bold">
                                        <i class="fas fa-save mr-1"></i>Simpan
                                    </button>
                                    <button type="submit" name="tes_konektor_ai" class="btn btn-outline-info btn-sm flex-fill font-weight-bold">
                                        <i class="fas fa-plug mr-1"></i>Tes
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Logout Button Tile -->
                    <div class="profile-section-card">
                        <a href="../logout.php" class="d-flex align-items-center justify-content-between p-3 text-danger text-decoration-none" onclick="return confirm('Apakah Anda yakin ingin keluar?');">
                            <span class="font-weight-bold d-flex align-items-center" style="gap:10px;">
                                <i class="fas fa-sign-out-alt fa-lg"></i> Keluar dari Aplikasi
                            </span>
                            <i class="fas fa-chevron-right text-muted"></i>
                        </a>
                    </div>
                </div>
            </div> <!-- End .nilai-mobile-app -->
        </div>
    </section>
</div>

<!-- Edit Profile Modal -->
<div class="modal fade" id="editProfileModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Edit Profil</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <form id="editProfileForm" method="POST">
                <div class="modal-body">
                    <input type="hidden" name="update_profile_modal" value="1">
                    <div class="form-group">
                        <label>Nama Guru</label>
                        <input type="text" class="form-control" name="nama_guru" value="<?php echo htmlspecialchars($teacher['nama_guru']); ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Jenis Kelamin</label>
                        <select class="form-control" name="jenis_kelamin" required>
                            <option value="Laki-laki" <?php echo $teacher['jenis_kelamin'] == 'Laki-laki' ? 'selected' : ''; ?>>Laki-laki</option>
                            <option value="Perempuan" <?php echo $teacher['jenis_kelamin'] == 'Perempuan' ? 'selected' : ''; ?>>Perempuan</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Tempat Lahir</label>
                        <input type="text" class="form-control" name="tempat_lahir" value="<?php echo htmlspecialchars($teacher['tempat_lahir'] ?? ''); ?>">
                    </div>
                    <div class="form-group">
                        <label>Tanggal Lahir</label>
                        <input type="date" class="form-control" name="tanggal_lahir" value="<?php echo !empty($teacher['tanggal_lahir']) ? $teacher['tanggal_lahir'] : ''; ?>">
                    </div>
                    <div class="form-group">
                        <label>Tanggal Mulai Tugas (TMT)</label>
                        <input type="date" class="form-control" name="tmt" id="modalTmt" value="<?php echo !empty($teacher['tmt']) ? $teacher['tmt'] : ''; ?>">
                    </div>
                    <div class="form-group">
                        <label>Masa Bakti</label>
                        <input type="text" class="form-control" id="modalMasaBakti" readonly value="<?php echo calculateMasaBakti($teacher['tmt'] ?? null); ?>">
                    </div>
                </div>
                <div class="modal-footer bg-whitesmoke br">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Ubah Password Mobile -->
<div class="modal fade" id="modalPasswordMobile" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content" style="border-radius:18px;overflow:hidden;">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-key mr-2 text-warning"></i>Ubah Password</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            </div>
            <form method="POST" action="">
                <div class="modal-body">
                    <div class="form-group">
                        <label class="small font-weight-bold">Password Lama</label>
                        <input type="password" class="form-control" name="current_password" required placeholder="Masukkan password lama">
                    </div>
                    <div class="form-group">
                        <label class="small font-weight-bold">Password Baru</label>
                        <input type="password" class="form-control" name="new_password" minlength="6" required placeholder="Minimal 6 karakter">
                        <small class="form-text text-muted">Minimal 6 karakter</small>
                    </div>
                    <div class="form-group">
                        <label class="small font-weight-bold">Konfirmasi Password Baru</label>
                        <input type="password" class="form-control" name="confirm_password" minlength="6" required placeholder="Ulangi password baru">
                    </div>
                </div>
                <div class="modal-footer bg-whitesmoke br">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" name="ubah_password" class="btn btn-primary font-weight-bold"><i class="fas fa-key mr-1"></i>Simpan Password</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php
$js_page = [];

if ($message) {
    $js_page[] = "
    $(document).ready(function() {
        Swal.fire({
            title: " . json_encode($message['type'] === 'success' ? 'Berhasil!' : 'Perhatian!') . ",
            text: " . json_encode((string)$message['text']) . ",
            icon: '" . ($message['type'] === 'success' ? 'success' : ($message['type'] === 'danger' ? 'error' : 'warning')) . "',
            timer: " . ($message['type'] === 'success' ? '3000' : '5000') . ",
            timerProgressBar: true,
            showConfirmButton: false
        });
    });
    ";
}

$js_page[] = "
$(document).ready(function() {
    function hitungMasaBakti(tmt) {
        if (!tmt) return '';
        var p = tmt.split('-');
        var s = new Date(p[0], p[1]-1, p[2]);
        var e = new Date();
        var y = e.getFullYear() - s.getFullYear();
        var m = e.getMonth() - s.getMonth();
        if (m < 0) { y--; m += 12; }
        return y + ' tahun ' + m + ' bulan';
    }
    $('#modalTmt').on('change', function() {
        $('#modalMasaBakti').val(hitungMasaBakti($(this).val()));
    });

    function toggleAiProvider() {
        var p = $('input[name=\"ai_provider\"]:checked').val() || 'gemini';
        $('#wrap_openai, #wrap_openai_m').toggle(p === 'openai');
        $('#wrap_gemini, #wrap_gemini_m').toggle(p !== 'openai');
        $('.connector-provider-row .custom-control').removeClass('active');
        $('.connector-provider-row input[name=\"ai_provider\"]:checked').closest('.custom-control').addClass('active');
    }
    $(document).on('change', 'input[name=\"ai_provider\"]', toggleAiProvider);
    toggleAiProvider();
    $(document).on('click', '.key-toggle', function() {
        var btn = $(this);
        var input = btn.closest('.connector-key-wrap, .input-group, .connector-key-group').find('input').first();
        var show = input.attr('type') === 'password';
        input.attr('type', show ? 'text' : 'password');
        btn.find('i').toggleClass('fa-eye', !show).toggleClass('fa-eye-slash', show);
        btn.attr('aria-label', show ? 'Sembunyikan API key' : 'Tampilkan API key');
    });
    $('#foto_profil_input').on('change', function() {
        if (this.files && this.files[0]) {
            var formData = new FormData();
            formData.append('foto', this.files[0]);
            Swal.fire({ title: 'Mengupload...', text: 'Mohon tunggu sebentar', allowOutsideClick: false, didOpen: () => { Swal.showLoading(); } });
            fetch('../ajax/update_foto_guru.php', { method: 'POST', body: formData })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    Swal.fire({ icon: 'success', title: 'Berhasil', text: data.message, timer: 2000, showConfirmButton: false }).then(() => { location.reload(); });
                } else {
                    Swal.fire({ icon: 'error', title: 'Gagal', text: data.message });
                }
            })
            .catch(error => {
                console.error('Error:', error);
                Swal.fire({ icon: 'error', title: 'Error', text: 'Terjadi kesalahan saat mengupload foto.' });
            });
        }
        $(this).val('');
    });
    $('#editProfileForm').on('submit', function(e) {
        e.preventDefault();
        var btn = $(this).find('button[type=submit]');
        btn.prop('disabled', true).html('<i class=\"fas fa-spinner fa-spin mr-1\"></i>Menyimpan...');
        $.ajax({
            url: 'profil.php',
            type: 'POST',
            data: $(this).serialize(),
            dataType: 'json',
            success: function(r) {
                if (r.success) {
                    $('#editProfileModal').modal('hide');
                    Swal.fire({ title: 'Berhasil!', text: r.message, icon: 'success', timer: 2000, showConfirmButton: false })
                    .then(function() { location.reload(); });
                } else {
                    Swal.fire('Gagal!', r.message, 'error');
                    btn.prop('disabled', false).html('<i class=\"fas fa-save mr-1\"></i>Simpan');
                }
            },
            error: function() {
                Swal.fire('Error!', 'Terjadi kesalahan.', 'error');
                btn.prop('disabled', false).html('<i class=\"fas fa-save mr-1\"></i>Simpan');
            }
        });
    });
});
";

include '../templates/user_footer.php';
?>

