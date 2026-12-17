<?php
error_reporting(E_ALL & ~E_DEPRECATED);

require_once '../config/database.php';
require_once '../config/functions.php';

if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

if (!isAuthorized(['admin'])) {
    redirect('../login.php');
}

$page_title = 'Pengaturan Waktu Presensi';

simad_ensure_attendance_time_columns($pdo);

$message = null;
$time_fields = [
    'presensi_siswa_mulai' => 'hm',
    'presensi_siswa_selesai' => 'hm',
    'presensi_guru_mulai' => 'hm',
    'presensi_guru_selesai' => 'hm',
    'jurnal_mulai' => 'hm',
    'jurnal_selesai' => 'hm',
    'batas_jam_masuk' => 'hms',
    'batas_jam_masuk_siswa' => 'hms',
];
$field_labels = [
    'presensi_siswa_mulai' => 'Jam mulai presensi siswa',
    'presensi_siswa_selesai' => 'Jam selesai presensi siswa',
    'presensi_guru_mulai' => 'Jam mulai presensi guru',
    'presensi_guru_selesai' => 'Jam selesai presensi guru',
    'jurnal_mulai' => 'Jam mulai pengisian jurnal',
    'jurnal_selesai' => 'Jam selesai pengisian jurnal',
    'batas_jam_masuk' => 'Batas jam masuk guru (terlambat)',
    'batas_jam_masuk_siswa' => 'Batas jam masuk siswa (terlambat)',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['simpan_waktu_presensi'])) {
    if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $message = ['type' => 'danger', 'text' => 'Sesi tidak valid. Muat ulang halaman lalu coba lagi.'];
    } else {
        $values = [];
        $errors = [];
        foreach ($time_fields as $field => $kind) {
            $raw = trim((string)($_POST[$field] ?? ''));
            if ($kind === 'hm') {
                if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d$/', $raw)) {
                    $errors[] = $field_labels[$field] . ' harus berformat HH:MM.';
                    continue;
                }
                $values[$field] = simad_normalize_time_hm($raw, simad_attendance_time_defaults()[$field]);
            } else {
                if (!preg_match('/^([01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $raw)) {
                    $errors[] = $field_labels[$field] . ' harus berformat HH:MM.';
                    continue;
                }
                if (strlen($raw) === 4) {
                    $raw = '0' . $raw;
                }
                $values[$field] = simad_normalize_time_hms($raw, simad_attendance_time_defaults()[$field]);
            }
        }
        if (empty($errors)) {
            $pairs = [
                ['presensi_siswa_mulai', 'presensi_siswa_selesai', 'Presensi siswa'],
                ['presensi_guru_mulai', 'presensi_guru_selesai', 'Presensi guru'],
                ['jurnal_mulai', 'jurnal_selesai', 'Pengisian jurnal'],
            ];
            foreach ($pairs as [$start_key, $end_key, $label]) {
                if ($values[$end_key] <= $values[$start_key]) {
                    $errors[] = $label . ': jam selesai harus lebih besar dari jam mulai.';
                }
            }
        }
        if (!empty($errors)) {
            $message = ['type' => 'danger', 'text' => implode(' ', $errors)];
        } else {
            try {
                $stmt = $pdo->prepare("UPDATE tb_profil_madrasah SET
                    presensi_siswa_mulai = ?, presensi_siswa_selesai = ?,
                    presensi_guru_mulai = ?, presensi_guru_selesai = ?,
                    jurnal_mulai = ?, jurnal_selesai = ?,
                    batas_jam_masuk = ?, batas_jam_masuk_siswa = ?
                    WHERE id = 1");
                $stmt->execute([
                    $values['presensi_siswa_mulai'],
                    $values['presensi_siswa_selesai'],
                    $values['presensi_guru_mulai'],
                    $values['presensi_guru_selesai'],
                    $values['jurnal_mulai'],
                    $values['jurnal_selesai'],
                    $values['batas_jam_masuk'],
                    $values['batas_jam_masuk_siswa'],
                ]);
                if (function_exists('logActivity')) {
                    logActivity($pdo, $_SESSION['username'] ?? 'admin', 'Pengaturan Waktu Presensi', 'Memperbarui pengaturan waktu presensi siswa, guru, dan jurnal.');
                }
                $message = ['type' => 'success', 'text' => 'Pengaturan waktu presensi dan jurnal berhasil disimpan.'];
            } catch (Throwable $e) {
                $message = ['type' => 'danger', 'text' => 'Gagal menyimpan pengaturan: ' . $e->getMessage()];
            }
        }
    }
}

$settings = getAttendanceTimeSettings($pdo);

include '../templates/header.php';
include '../templates/sidebar.php';
?>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Pengaturan Waktu Presensi</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Pengaturan Waktu Presensi</div>
            </div>
        </div>

        <div class="section-body">
            <?php if ($message): ?>
            <script>
                document.addEventListener('DOMContentLoaded', function() {
                    Swal.fire({
                        title: '<?php echo $message['type'] === 'success' ? 'Berhasil!' : 'Perhatian!'; ?>',
                        text: <?php echo json_encode($message['text'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT); ?>,
                        icon: <?php echo json_encode($message['type']); ?>,
                        confirmButtonText: 'OK'
                    });
                });
            </script>
            <?php endif; ?>

            <div class="alert alert-info">
                <i class="fas fa-info-circle"></i> Pengaturan ini berlaku untuk seluruh guru dan wali kelas di madrasah ini. Rentang waktu tampil pada kotak informasi di dashboard serta halaman kehadiran dan jurnal.
            </div>

            <div class="card">
                <div class="card-header">
                    <h4>Jam Presensi dan Jurnal</h4>
                </div>
                <div class="card-body">
                    <form method="POST" action="">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(appCsrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="simpan_waktu_presensi" value="1">

                        <h6 class="font-weight-bold text-primary"><i class="fas fa-user-check mr-1"></i> Presensi Siswa</h6>
                        <div class="row">
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Jam Mulai</label>
                                    <input type="time" class="form-control" name="presensi_siswa_mulai" value="<?= htmlspecialchars($settings['presensi_siswa_mulai']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Jam Selesai</label>
                                    <input type="time" class="form-control" name="presensi_siswa_selesai" value="<?= htmlspecialchars($settings['presensi_siswa_selesai']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Batas Jam Masuk (Terlambat)</label>
                                    <input type="time" class="form-control" name="batas_jam_masuk_siswa" value="<?= htmlspecialchars(substr($settings['batas_jam_masuk_siswa'], 0, 5)) ?>" required>
                                    <small class="text-muted">Kehadiran siswa setelah jam ini berstatus Terlambat.</small>
                                </div>
                            </div>
                        </div>

                        <hr>

                        <h6 class="font-weight-bold text-primary"><i class="fas fa-chalkboard-teacher mr-1"></i> Presensi Guru</h6>
                        <div class="row">
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Jam Mulai</label>
                                    <input type="time" class="form-control" name="presensi_guru_mulai" value="<?= htmlspecialchars($settings['presensi_guru_mulai']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Jam Selesai</label>
                                    <input type="time" class="form-control" name="presensi_guru_selesai" value="<?= htmlspecialchars($settings['presensi_guru_selesai']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Batas Jam Masuk (Terlambat)</label>
                                    <input type="time" class="form-control" name="batas_jam_masuk" value="<?= htmlspecialchars(substr($settings['batas_jam_masuk'], 0, 5)) ?>" required>
                                    <small class="text-muted">Kehadiran guru setelah jam ini berstatus Terlambat.</small>
                                </div>
                            </div>
                        </div>

                        <hr>

                        <h6 class="font-weight-bold text-primary"><i class="fas fa-book-open mr-1"></i> Jurnal Mengajar</h6>
                        <div class="row">
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Jam Mulai</label>
                                    <input type="time" class="form-control" name="jurnal_mulai" value="<?= htmlspecialchars($settings['jurnal_mulai']) ?>" required>
                                </div>
                            </div>
                            <div class="col-md-4">
                                <div class="form-group">
                                    <label>Jam Selesai</label>
                                    <input type="time" class="form-control" name="jurnal_selesai" value="<?= htmlspecialchars($settings['jurnal_selesai']) ?>" required>
                                </div>
                            </div>
                        </div>

                        <div class="form-group mt-4 mb-0">
                            <button type="submit" class="btn btn-primary">
                                <i class="fas fa-save mr-1"></i> Simpan Pengaturan
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </section>
</div>

<?php include '../templates/footer.php'; ?>
