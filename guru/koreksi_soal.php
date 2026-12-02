<?php
// guru/koreksi_soal.php
// Modul Koreksi Soal & Penilaian Otomatis SIMAD (Guru & Wali Kelas)

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../config/koreksi_schema.php';
require_once __DIR__ . '/../config/koreksi_helper.php';

ensure_koreksi_schema($pdo);

if (!isAuthorized(['guru', 'wali', 'admin', 'kepala_madrasah'])) {
    redirect('../login.php');
}

$user_level = getUserLevel();
$guru_id = getCurrentGuruId($pdo);
if ($guru_id <= 0 && isset($_SESSION['user_id'])) {
    $guru_id = (int)$_SESSION['user_id'];
}

// Cek jika akun adalah wali kelas
$wali_kelas_id = 0;
$nama_kelas_wali = '';
try {
    $stWali = $pdo->prepare("SELECT id_kelas, nama_kelas FROM tb_kelas WHERE wali_kelas = ? OR wali_kelas = (SELECT nama_guru FROM tb_guru WHERE id_guru = ?)");
    $stWali->execute([$guru_id, $guru_id]);
    $wRow = $stWali->fetch(PDO::FETCH_ASSOC);
    if ($wRow) {
        $wali_kelas_id = (int)$wRow['id_kelas'];
        $nama_kelas_wali = $wRow['nama_kelas'];
    }
} catch (Throwable $e) {}

$page_title = 'Koreksi Soal & Penilaian Otomatis';

// Master data Mapel & Kelas
// Saring mapel khusus yang diajar oleh guru yang login
if ($user_level === 'admin' || $user_level === 'kepala_madrasah') {
    $mapel_list = $pdo->query("
        SELECT id_mapel, nama_mapel FROM tb_mata_pelajaran 
        WHERE (jenis_mapel IS NULL OR jenis_mapel = 'Akademik')
        ORDER BY nama_mapel ASC
    ")->fetchAll(PDO::FETCH_ASSOC);
} else {
    $mapel_list = function_exists('getGuruTaughtMapels') 
        ? getGuruTaughtMapels($pdo, $guru_id) 
        : getFilteredSubjects($pdo);
}

$kelas_list = function_exists('getGuruTaughtClasses') 
    ? getGuruTaughtClasses($pdo, $guru_id) 
    : $pdo->query("SELECT id_kelas, nama_kelas FROM tb_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);

// Jika wali kelas, pastikan kelas perwaliannya juga ada di list
if ($wali_kelas_id > 0) {
    $foundWali = false;
    foreach ($kelas_list as $k) {
        if ((int)$k['id_kelas'] === $wali_kelas_id) {
            $foundWali = true;
            break;
        }
    }
    if (!$foundWali && $nama_kelas_wali !== '') {
        $kelas_list[] = ['id_kelas' => $wali_kelas_id, 'nama_kelas' => $nama_kelas_wali];
    }
}

// Filter
$f_mapel = (int)($_GET['f_mapel'] ?? 0);
$f_kelas = (int)($_GET['f_kelas'] ?? 0);
$f_tahun = trim((string)($_GET['f_tahun'] ?? ''));
$f_semester = trim((string)($_GET['f_semester'] ?? ''));
$f_search = trim((string)($_GET['f_search'] ?? ''));

$where = [];
$params = [];

if ($user_level === 'admin' || $user_level === 'kepala_madrasah') {
    // Admin & kepala bisa lihat semua
    $where[] = "1=1";
} else {
    // Guru / Wali kelas
    if ($wali_kelas_id > 0) {
        $where[] = "(s.id_guru = ? OR s.id_kelas = ?)";
        $params[] = $guru_id;
        $params[] = $wali_kelas_id;
    } else {
        $where[] = "s.id_guru = ?";
        $params[] = $guru_id;
    }
}

if ($f_mapel > 0) {
    $where[] = "s.id_mapel = ?";
    $params[] = $f_mapel;
}
if ($f_kelas > 0) {
    $where[] = "s.id_kelas = ?";
    $params[] = $f_kelas;
}
if ($f_tahun !== '') {
    $where[] = "s.tahun_ajaran = ?";
    $params[] = $f_tahun;
}
if ($f_semester !== '') {
    $where[] = "s.semester = ?";
    $params[] = $f_semester;
}
if ($f_search !== '') {
    $where[] = "(s.judul LIKE ? OR s.jenis_asesmen LIKE ?)";
    $params[] = "%$f_search%";
    $params[] = "%$f_search%";
}

$where_sql = implode(' AND ', $where);

// Ambil data sesi ujian beserta statistik agregat hasil scan
$sql = "
    SELECT s.*, m.nama_mapel, k.nama_kelas, g.nama_guru,
           COUNT(h.id_hasil) AS total_peserta,
           AVG(h.nilai_akhir) AS rata_rata,
           MAX(h.nilai_akhir) AS nilai_maks,
           MIN(h.nilai_akhir) AS nilai_min,
           SUM(CASE WHEN h.nilai_akhir >= s.kkm THEN 1 ELSE 0 END) AS total_lulus,
           SUM(CASE WHEN h.status_koreksi = 'Perlu Cek' THEN 1 ELSE 0 END) AS total_perlu_cek,
           (SELECT COUNT(*) FROM tb_koreksi_soal ks WHERE ks.id_sesi = s.id_sesi) AS total_butir_soal
    FROM tb_koreksi_sesi s
    LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = s.id_mapel
    LEFT JOIN tb_kelas k ON k.id_kelas = s.id_kelas
    LEFT JOIN tb_guru g ON g.id_guru = s.id_guru
    LEFT JOIN tb_koreksi_hasil h ON h.id_sesi = s.id_sesi
    WHERE $where_sql
    GROUP BY s.id_sesi
    ORDER BY s.id_sesi DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$sesi_list = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Agregat statistik
$total_sesi = count($sesi_list);
$total_lembar_terperiksa = 0;
$total_lulus_semua = 0;
$grand_total_skor = 0;
$total_perlu_verif = 0;

foreach ($sesi_list as $row) {
    $peserta = (int)$row['total_peserta'];
    $total_lembar_terperiksa += $peserta;
    $total_lulus_semua += (int)$row['total_lulus'];
    $total_perlu_verif += (int)$row['total_perlu_cek'];
    if ($peserta > 0) {
        $grand_total_skor += ($row['rata_rata'] * $peserta);
    }
}
$avg_keseluruhan = $total_lembar_terperiksa > 0 ? round($grand_total_skor / $total_lembar_terperiksa, 1) : 0;
$persen_lulus = $total_lembar_terperiksa > 0 ? round(($total_lulus_semua / $total_lembar_terperiksa) * 100, 1) : 0;

include __DIR__ . '/../templates/header.php';
include __DIR__ . '/../templates/sidebar.php';
?>

<style>
/* Modern Rounded Styling untuk Seluruh Modul Koreksi Soal */
.btn {
    border-radius: 12px !important;
}
.btn-round, .btn-pill {
    border-radius: 12px !important;
}
.btn-group .btn:first-child {
    border-top-left-radius: 999px !important;
    border-bottom-left-radius: 999px !important;
}
.btn-group .btn:last-child {
    border-top-right-radius: 999px !important;
    border-bottom-right-radius: 999px !important;
}
.card {
    border-radius: 12px !important;
}
.modal-content {
    border-radius: 14px !important;
    overflow: hidden;
}
.form-control, .form-control-sm, .custom-select {
    border-radius: 8px !important;
}
.badge {
    border-radius: 6px !important;
}
</style>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1><i class="fas fa-check-double text-primary mr-2"></i>Koreksi Soal & Penilaian Otomatis</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Pembelajaran</div>
                <div class="breadcrumb-item active">Koreksi Soal</div>
            </div>
        </div>

        <div class="section-body">
            <!-- Header Aksi Utama -->
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                <div>
                    <h5 class="text-dark font-weight-bold mb-0">Kelola Ujian, Kunci Jawaban & Koreksi Lembar Siswa</h5>
                    <small class="text-muted">Buat ujian, upload kunci Word/Excel, cetak LJK ber-QR Code, scan kamera HP/scanner, dan sinkronkan nilai ke SIMAD.</small>
                </div>
                <div class="mt-2 mt-md-0 d-flex flex-wrap gap-2">
                    <a href="cetak_ljk.php" target="_blank" class="btn btn-outline-info shadow-sm mr-2 font-weight-bold">
                        <i class="fas fa-print mr-1"></i> Cetak LJK Blanko
                    </a>
                    <button type="button" class="btn btn-outline-success shadow-sm mr-2 font-weight-bold" onclick="openModalImportWord()">
                        <i class="fas fa-file-upload mr-1"></i> Upload Kunci (Word / Excel / PDF)
                    </button>
                    <button type="button" class="btn btn-primary shadow-sm font-weight-bold" onclick="openModalSesi()">
                        <i class="fas fa-plus-circle mr-1"></i> Buat Ujian Baru
                    </button>
                </div>
            </div>

            <!-- Petunjuk Alur Kerja Koreksi -->
            <div class="card bg-light border shadow-sm mb-4">
                <div class="card-body py-2 px-3">
                    <div class="row text-center text-md-left align-items-center small font-weight-bold text-dark">
                        <div class="col-md-3 col-12 py-1">
                            <span class="badge badge-primary mr-1">1</span> Buat Ujian / Import Kunci Word
                        </div>
                        <div class="col-md-3 col-12 py-1">
                            <span class="badge badge-primary mr-1">2</span> Cetak Lembar Jawaban (LJK)
                        </div>
                        <div class="col-md-3 col-12 py-1">
                            <span class="badge badge-primary mr-1">3</span> Scan Lembar (Kamera HP / Upload)
                        </div>
                        <div class="col-md-3 col-12 py-1">
                            <span class="badge badge-success mr-1">4</span> Verifikasi Guru & Masuk Rekap Nilai
                        </div>
                    </div>
                </div>
            </div>

            <!-- Kartu Statistik Komprehensif -->
            <div class="row">
                <div class="col-lg-3 col-md-6 col-sm-6 col-12">
                    <div class="card card-statistic-1 shadow-sm">
                        <div class="card-icon bg-primary">
                            <i class="fas fa-clipboard-list"></i>
                        </div>
                        <div class="card-wrap">
                            <div class="card-header">
                                <h4>Total Ujian</h4>
                            </div>
                            <div class="card-body">
                                <?php echo number_format($total_sesi); ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-md-6 col-sm-6 col-12">
                    <div class="card card-statistic-1 shadow-sm">
                        <div class="card-icon bg-info">
                            <i class="fas fa-file-invoice"></i>
                        </div>
                        <div class="card-wrap">
                            <div class="card-header">
                                <h4>Lembar Terperiksa</h4>
                            </div>
                            <div class="card-body">
                                <?php echo number_format($total_lembar_terperiksa); ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-md-6 col-sm-6 col-12">
                    <div class="card card-statistic-1 shadow-sm">
                        <div class="card-icon bg-warning">
                            <i class="fas fa-star"></i>
                        </div>
                        <div class="card-wrap">
                            <div class="card-header">
                                <h4>Rata-rata Nilai</h4>
                            </div>
                            <div class="card-body">
                                <?php echo $avg_keseluruhan > 0 ? $avg_keseluruhan : '-'; ?>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="col-lg-3 col-md-6 col-sm-6 col-12">
                    <div class="card card-statistic-1 shadow-sm">
                        <div class="card-icon bg-success">
                            <i class="fas fa-user-check"></i>
                        </div>
                        <div class="card-wrap">
                            <div class="card-header">
                                <h4>Ketuntasan KKM</h4>
                            </div>
                            <div class="card-body">
                                <?php echo $total_lembar_terperiksa > 0 ? $persen_lulus . '%' : '-'; ?>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filter & Pencarian -->
            <div class="card shadow-sm mb-4">
                <div class="card-body py-3">
                    <form method="GET" action="" class="row align-items-end">
                        <div class="col-md-2 col-6 mb-2">
                            <label class="font-weight-bold mb-1 text-muted small">Mata Pelajaran</label>
                            <select name="f_mapel" class="form-control form-control-sm">
                                <option value="0">-- Semua Mapel --</option>
                                <?php foreach ($mapel_list as $m): ?>
                                    <option value="<?php echo $m['id_mapel']; ?>" <?php echo $f_mapel == $m['id_mapel'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($m['nama_mapel']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-6 mb-2">
                            <label class="font-weight-bold mb-1 text-muted small">Kelas</label>
                            <select name="f_kelas" class="form-control form-control-sm">
                                <option value="0">-- Semua Kelas --</option>
                                <?php foreach ($kelas_list as $k): ?>
                                    <option value="<?php echo $k['id_kelas']; ?>" <?php echo $f_kelas == $k['id_kelas'] ? 'selected' : ''; ?>>
                                        <?php echo htmlspecialchars($k['nama_kelas']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2 col-6 mb-2">
                            <label class="font-weight-bold mb-1 text-muted small">Tahun Ajaran</label>
                            <select name="f_tahun" class="form-control form-control-sm">
                                <option value="">-- Semua Tahun --</option>
                                <option value="2025/2026" <?php echo $f_tahun === '2025/2026' ? 'selected' : ''; ?>>2025/2026</option>
                                <option value="2026/2027" <?php echo $f_tahun === '2026/2027' ? 'selected' : ''; ?>>2026/2027</option>
                            </select>
                        </div>
                        <div class="col-md-2 col-6 mb-2">
                            <label class="font-weight-bold mb-1 text-muted small">Semester</label>
                            <select name="f_semester" class="form-control form-control-sm">
                                <option value="">-- Semua Semester --</option>
                                <option value="Semester 1" <?php echo $f_semester === 'Semester 1' ? 'selected' : ''; ?>>Semester 1</option>
                                <option value="Semester 2" <?php echo $f_semester === 'Semester 2' ? 'selected' : ''; ?>>Semester 2</option>
                            </select>
                        </div>
                        <div class="col-md-3 col-12 mb-2">
                            <label class="font-weight-bold mb-1 text-muted small">Cari Judul Ujian</label>
                            <input type="text" name="f_search" class="form-control form-control-sm" placeholder="Contoh: Ulangan Harian..." value="<?php echo htmlspecialchars($f_search); ?>">
                        </div>
                        <div class="col-md-1 col-12 mb-2">
                            <button type="submit" class="btn btn-primary btn-sm btn-block">
                                <i class="fas fa-filter"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Tabel Daftar Ujian -->
            <div class="card shadow-sm">
                <div class="card-header py-3 d-flex justify-content-between align-items-center">
                    <h5 class="mb-0 text-dark"><i class="fas fa-list mr-2 text-primary"></i>Daftar Sesi Ujian & Koreksi</h5>
                    <span class="badge badge-light border"><?php echo count($sesi_list); ?> Ujian Terdaftar</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-striped table-hover mb-0">
                            <thead class="thead-light">
                                <tr>
                                    <th width="4%">No</th>
                                    <th>Nama Ujian & Jenis</th>
                                    <th>Mapel & Kelas</th>
                                    <th>Tahun / Smt</th>
                                    <th>Soal & Opsi</th>
                                    <th>Hasil Scan</th>
                                    <th>Rata-rata</th>
                                    <th>Status</th>
                                    <th class="text-center" style="min-width: 230px; width: 22%;">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($sesi_list)): ?>
                                    <tr>
                                        <td colspan="9" class="text-center py-4 text-muted">
                                            <i class="fas fa-inbox fa-3x mb-2 text-secondary d-block"></i>
                                            Belum ada sesi ujian koreksi. Klik <b>"Buat Ujian Baru"</b> atau <b>"Upload Kunci Word"</b> untuk memulai.
                                        </td>
                                    </tr>
                                <?php else: ?>
                                    <?php $no = 1; foreach ($sesi_list as $sesi): ?>
                                        <tr>
                                            <td><?php echo $no++; ?></td>
                                            <td>
                                                <a href="detail_koreksi.php?id=<?php echo $sesi['id_sesi']; ?>" class="font-weight-bold text-primary">
                                                    <?php echo htmlspecialchars($sesi['judul']); ?>
                                                </a>
                                                <div class="small text-muted">
                                                    <span class="badge badge-secondary py-0"><?php echo htmlspecialchars($sesi['jenis_asesmen'] ?: 'Ulangan Harian'); ?></span>
                                                    <?php if (!empty($sesi['kode_paket'])): ?>
                                                        <span class="badge badge-light border py-0">Paket: <?php echo htmlspecialchars($sesi['kode_paket']); ?></span>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td>
                                                <span class="font-weight-bold text-dark"><?php echo htmlspecialchars($sesi['nama_mapel'] ?: 'Semua Mapel'); ?></span>
                                                <div class="small text-muted">Kelas: <?php echo htmlspecialchars($sesi['nama_kelas'] ?: 'Semua'); ?></div>
                                            </td>
                                            <td>
                                                <span class="text-dark"><?php echo htmlspecialchars($sesi['tahun_ajaran'] ?: '-'); ?></span>
                                                <div class="small text-muted"><?php echo htmlspecialchars($sesi['semester'] ?: '-'); ?></div>
                                            </td>
                                            <td>
                                                <span class="badge badge-info"><?php echo (int)($sesi['total_butir_soal'] ?: $sesi['jumlah_soal']); ?> Soal</span>
                                                <div class="small text-muted">Skala <?php echo (int)$sesi['skala_nilai']; ?> | KKM <?php echo (int)$sesi['kkm']; ?></div>
                                            </td>
                                            <td>
                                                <?php if ((int)$sesi['total_peserta'] > 0): ?>
                                                    <span class="badge badge-success"><?php echo $sesi['total_peserta']; ?> Siswa</span>
                                                    <?php if ((int)$sesi['total_perlu_cek'] > 0): ?>
                                                        <span class="badge badge-warning" title="Perlu Verifikasi Guru"><?php echo $sesi['total_perlu_cek']; ?> Cek</span>
                                                    <?php endif; ?>
                                                <?php else: ?>
                                                    <span class="badge badge-light border text-muted">0 Siswa</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ((int)$sesi['total_peserta'] > 0): ?>
                                                    <span class="font-weight-bold <?php echo $sesi['rata_rata'] >= $sesi['kkm'] ? 'text-success' : 'text-danger'; ?>">
                                                        <?php echo round($sesi['rata_rata'], 1); ?>
                                                    </span>
                                                    <div class="small text-muted">Rentang: <?php echo round($sesi['nilai_min'], 1); ?> - <?php echo round($sesi['nilai_maks'], 1); ?></div>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if ((int)$sesi['total_peserta'] > 0): ?>
                                                    <span class="badge badge-success"><i class="fas fa-check mr-1"></i>Selesai</span>
                                                <?php else: ?>
                                                    <span class="badge badge-primary"><i class="fas fa-key mr-1"></i>Siap Scan</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center text-nowrap">
                                                <div class="btn-group btn-group-sm">
                                                    <a href="detail_koreksi.php?id=<?php echo $sesi['id_sesi']; ?>" class="btn btn-primary font-weight-bold" title="Buka Detail Ujian & Soal">
                                                        <i class="fas fa-folder-open"></i> Buka
                                                    </a>
                                                    <a href="scan_koreksi.php?id_sesi=<?php echo $sesi['id_sesi']; ?>" class="btn btn-success font-weight-bold" title="Mulai Scan Kamera / Scanner">
                                                        <i class="fas fa-camera"></i> Scan
                                                    </a>
                                                    <button type="button" class="btn btn-danger font-weight-bold" onclick="hapusSesi(<?php echo $sesi['id_sesi']; ?>, '<?php echo addslashes($sesi['judul']); ?>')" title="Hapus Sesi Ujian">
                                                        <i class="fas fa-trash-alt"></i> Hapus
                                                    </button>
                                                    <button type="button" class="btn btn-secondary dropdown-toggle dropdown-toggle-split" data-toggle="dropdown" data-boundary="window" title="Pilihan Lainnya">
                                                        <span class="sr-only">Toggle Dropdown</span>
                                                    </button>
                                                    <div class="dropdown-menu dropdown-menu-right shadow-sm">
                                                        <a class="dropdown-item" href="cetak_ljk.php?id_sesi=<?php echo $sesi['id_sesi']; ?>&mode=kelas" target="_blank">
                                                            <i class="fas fa-print text-info mr-2"></i>Cetak LJK Kelas
                                                        </a>
                                                        <a class="dropdown-item" href="javascript:void(0)" onclick="editSesi(<?php echo $sesi['id_sesi']; ?>)">
                                                            <i class="fas fa-edit text-warning mr-2"></i>Edit Pengaturan
                                                        </a>
                                                        <a class="dropdown-item" href="javascript:void(0)" onclick="duplikasiSesi(<?php echo $sesi['id_sesi']; ?>)">
                                                            <i class="fas fa-copy text-primary mr-2"></i>Duplikasi Ujian
                                                        </a>
                                                        <a class="dropdown-item" href="javascript:void(0)" onclick="syncRekap(<?php echo $sesi['id_sesi']; ?>)">
                                                            <i class="fas fa-sync text-success mr-2"></i>Sinkron ke Rekap SIMAD
                                                        </a>
                                                    </div>
                                                </div>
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
    </section>
</div>

<!-- ========================================================================= -->
<!-- MODAL 1: FORM BUAT / EDIT SESI UJIAN -->
<!-- ========================================================================= -->
<div class="modal fade" id="modalSesi" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <form id="formSesi" onsubmit="submitSesi(event)">
                <input type="hidden" name="action" value="save_sesi">
                <input type="hidden" name="id_sesi" id="sesi_id" value="0">
                <div class="modal-header bg-primary text-white">
                    <h5 class="modal-title font-weight-bold" id="modalSesiTitle"><i class="fas fa-plus-circle mr-2"></i>Buat Sesi Ujian Baru</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <div class="col-md-8 col-12 mb-3">
                            <label class="font-weight-bold text-dark">Nama / Judul Ujian <span class="text-danger">*</span></label>
                            <input type="text" name="judul" id="sesi_judul" class="form-control" placeholder="Contoh: Sumatif Harian Bab 1 Fiqih" required>
                        </div>
                        <div class="col-md-4 col-12 mb-3">
                            <label class="font-weight-bold text-dark">Jenis Penilaian <span class="text-danger">*</span></label>
                            <select name="jenis_asesmen" id="sesi_jenis" class="form-control" required>
                                <option value="Ulangan Harian">Ulangan Harian</option>
                                <option value="Sumatif Lingkup Materi">Sumatif Lingkup Materi</option>
                                <option value="Sumatif Tengah Semester">Sumatif Tengah Semester (UTS)</option>
                                <option value="Sumatif Akhir Semester">Sumatif Akhir Semester (UAS)</option>
                                <option value="Ujian">Ujian Madrasah</option>
                                <option value="Penilaian Praktik">Penilaian Praktik</option>
                                <option value="Penilaian Lainnya">Penilaian Lainnya</option>
                            </select>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 col-12 mb-3">
                            <label class="font-weight-bold text-dark">Mata Pelajaran <span class="text-danger">*</span></label>
                            <select name="id_mapel" id="sesi_mapel" class="form-control" required>
                                <option value="">-- Pilih Mata Pelajaran --</option>
                                <?php foreach ($mapel_list as $m): ?>
                                    <option value="<?php echo $m['id_mapel']; ?>"><?php echo htmlspecialchars($m['nama_mapel']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 col-12 mb-3">
                            <label class="font-weight-bold text-dark">Kelas <span class="text-danger">*</span></label>
                            <select name="id_kelas" id="sesi_kelas" class="form-control" required>
                                <option value="">-- Pilih Kelas --</option>
                                <?php foreach ($kelas_list as $k): ?>
                                    <option value="<?php echo $k['id_kelas']; ?>"><?php echo htmlspecialchars($k['nama_kelas']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-4 col-12 mb-3">
                            <label class="font-weight-bold text-dark">Tahun Ajaran <span class="text-danger">*</span></label>
                            <select name="tahun_ajaran" id="sesi_tahun" class="form-control" required>
                                <option value="2025/2026">2025/2026</option>
                                <option value="2026/2027">2026/2027</option>
                            </select>
                        </div>
                        <div class="col-md-4 col-12 mb-3">
                            <label class="font-weight-bold text-dark">Semester <span class="text-danger">*</span></label>
                            <select name="semester" id="sesi_semester" class="form-control" required>
                                <option value="Semester 1">Semester 1 (Ganjil)</option>
                                <option value="Semester 2">Semester 2 (Genap)</option>
                            </select>
                        </div>
                        <div class="col-md-4 col-12 mb-3">
                            <label class="font-weight-bold text-dark">Tanggal Ujian <span class="text-danger">*</span></label>
                            <input type="date" name="tanggal_ujian" id="sesi_tanggal" class="form-control" value="<?php echo date('Y-m-d'); ?>" required>
                        </div>
                    </div>

                    <!-- Pilihan Fleksibel Jenis Soal, Jumlah Butir & Skor (Acuan Guru Dalam Mengoreksi) -->
                    <div class="card border border-primary mb-3 shadow-none" style="border-radius: 12px; background: #f8fafc;">
                        <div class="card-header py-2 bg-primary text-white d-flex justify-content-between align-items-center" style="border-radius: 11px 11px 0 0;">
                            <span class="font-weight-bold small"><i class="fas fa-tasks mr-2"></i>Komposisi Jenis Soal, Jumlah & Skor (Acuan Koreksi Guru)</span>
                            <span class="badge badge-light text-primary font-weight-bold" id="badge_total_hitung_soal">20 Soal | Total Skor: 20</span>
                        </div>
                        <div class="card-body p-3">
                            <p class="small text-muted mb-2">
                                Centang jenis soal yang diujikan dalam sesi ini, tentukan jumlah soal dan skor per butir. Pilihan ini menjadi acuan mutlak sistem dalam menyusun lembar dan mengevaluasi penilaian siswa.
                            </p>
                            <input type="hidden" name="apply_komposisi_items" id="apply_komposisi_items" value="1">
                            <div class="table-responsive">
                                <table class="table table-sm table-bordered bg-white text-center mb-0" id="tableKomposisiSoal" style="border-radius: 8px; overflow: hidden;">
                                    <thead class="thead-light">
                                        <tr>
                                            <th width="8%">Gunakan</th>
                                            <th width="28%" class="text-left">Jenis Soal</th>
                                            <th width="20%">Jumlah Soal</th>
                                            <th width="22%">Skor Per Butir</th>
                                            <th width="22%">Subtotal Skor</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <tr>
                                            <td>
                                                <div class="custom-control custom-checkbox d-inline-block">
                                                    <input type="checkbox" class="custom-control-input chk-jenis" id="chk_pg" name="komposisi_soal[pg][aktif]" value="1" checked onchange="hitungKomposisiSoal()">
                                                    <label class="custom-control-label" for="chk_pg"></label>
                                                </div>
                                            </td>
                                            <td class="text-left font-weight-bold text-dark">
                                                <i class="fas fa-dot-circle text-primary mr-1"></i> Pilihan Ganda (PG)
                                                <div class="small text-muted font-weight-normal">Koreksi otomatis OMR kamera/scan</div>
                                            </td>
                                            <td>
                                                <input type="number" min="0" max="100" class="form-control form-control-sm text-center input-jml-soal" id="jml_pg" name="komposisi_soal[pg][jumlah]" value="20" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <input type="number" step="any" min="0" class="form-control form-control-sm text-center input-skor-soal" id="skor_pg" name="komposisi_soal[pg][skor]" value="1" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <span class="font-weight-bold text-primary subtotal-skor" id="sub_pg">20</span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td>
                                                <div class="custom-control custom-checkbox d-inline-block">
                                                    <input type="checkbox" class="custom-control-input chk-jenis" id="chk_pgk" name="komposisi_soal[pg_kompleks][aktif]" value="1" onchange="hitungKomposisiSoal()">
                                                    <label class="custom-control-label" for="chk_pgk"></label>
                                                </div>
                                            </td>
                                            <td class="text-left font-weight-bold text-dark">
                                                <i class="fas fa-check-square text-info mr-1"></i> Pilihan Ganda Kompleks (PGK)
                                                <div class="small text-muted font-weight-normal">Multi-jawaban benar, skor parsial proporsional</div>
                                            </td>
                                            <td>
                                                <input type="number" min="0" max="50" class="form-control form-control-sm text-center input-jml-soal" id="jml_pgk" name="komposisi_soal[pg_kompleks][jumlah]" value="0" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <input type="number" step="any" min="0" class="form-control form-control-sm text-center input-skor-soal" id="skor_pgk" name="komposisi_soal[pg_kompleks][skor]" value="2" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <span class="font-weight-bold text-primary subtotal-skor" id="sub_pgk">0</span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td>
                                                <div class="custom-control custom-checkbox d-inline-block">
                                                    <input type="checkbox" class="custom-control-input chk-jenis" id="chk_jodoh" name="komposisi_soal[menjodohkan][aktif]" value="1" onchange="hitungKomposisiSoal()">
                                                    <label class="custom-control-label" for="chk_jodoh"></label>
                                                </div>
                                            </td>
                                            <td class="text-left font-weight-bold text-dark">
                                                <i class="fas fa-project-diagram text-warning mr-1"></i> Menjodohkan (Matching)
                                                <div class="small text-muted font-weight-normal">Pasangan premis & respon berbobot</div>
                                            </td>
                                            <td>
                                                <input type="number" min="0" max="50" class="form-control form-control-sm text-center input-jml-soal" id="jml_jodoh" name="komposisi_soal[menjodohkan][jumlah]" value="0" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <input type="number" step="any" min="0" class="form-control form-control-sm text-center input-skor-soal" id="skor_jodoh" name="komposisi_soal[menjodohkan][skor]" value="3" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <span class="font-weight-bold text-primary subtotal-skor" id="sub_jodoh">0</span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td>
                                                <div class="custom-control custom-checkbox d-inline-block">
                                                    <input type="checkbox" class="custom-control-input chk-jenis" id="chk_isian" name="komposisi_soal[isian][aktif]" value="1" onchange="hitungKomposisiSoal()">
                                                    <label class="custom-control-label" for="chk_isian"></label>
                                                </div>
                                            </td>
                                            <td class="text-left font-weight-bold text-dark">
                                                <i class="fas fa-pencil-alt text-success mr-1"></i> Isian Singkat
                                                <div class="small text-muted font-weight-normal">Pencocokan kata kunci toleransi variasi</div>
                                            </td>
                                            <td>
                                                <input type="number" min="0" max="50" class="form-control form-control-sm text-center input-jml-soal" id="jml_isian" name="komposisi_soal[isian][jumlah]" value="0" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <input type="number" step="any" min="0" class="form-control form-control-sm text-center input-skor-soal" id="skor_isian" name="komposisi_soal[isian][skor]" value="2" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <span class="font-weight-bold text-primary subtotal-skor" id="sub_isian">0</span>
                                            </td>
                                        </tr>
                                        <tr>
                                            <td>
                                                <div class="custom-control custom-checkbox d-inline-block">
                                                    <input type="checkbox" class="custom-control-input chk-jenis" id="chk_essay" name="komposisi_soal[essay][aktif]" value="1" onchange="hitungKomposisiSoal()">
                                                    <label class="custom-control-label" for="chk_essay"></label>
                                                </div>
                                            </td>
                                            <td class="text-left font-weight-bold text-dark">
                                                <i class="fas fa-align-left text-danger mr-1"></i> Essay / Uraian
                                                <div class="small text-muted font-weight-normal">Koreksi guru berbasis rubrik bertingkat</div>
                                            </td>
                                            <td>
                                                <input type="number" min="0" max="30" class="form-control form-control-sm text-center input-jml-soal" id="jml_essay" name="komposisi_soal[essay][jumlah]" value="0" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <input type="number" step="any" min="0" class="form-control form-control-sm text-center input-skor-soal" id="skor_essay" name="komposisi_soal[essay][skor]" value="5" oninput="hitungKomposisiSoal()">
                                            </td>
                                            <td>
                                                <span class="font-weight-bold text-primary subtotal-skor" id="sub_essay">0</span>
                                            </td>
                                        </tr>
                                    </tbody>
                                    <tfoot class="bg-light font-weight-bold">
                                        <tr>
                                            <td colspan="2" class="text-right">TOTAL KESELURUHAN:</td>
                                            <td id="txt_total_soal_hitung">20 Butir</td>
                                            <td class="text-muted small">Skor Maksimal</td>
                                            <td id="txt_total_skor_hitung" class="text-success h6 font-weight-bold mb-0">20</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-md-3 col-6 mb-3">
                            <label class="font-weight-bold text-dark">Total Butir Soal</label>
                            <input type="number" name="jumlah_soal" id="sesi_jumlah_soal" class="form-control" value="20" min="1" max="100" readonly style="background:#e9ecef;">
                        </div>
                        <div class="col-md-3 col-6 mb-3">
                            <label class="font-weight-bold text-dark">Jumlah Opsi (PG)</label>
                            <select name="jumlah_opsi" id="sesi_jumlah_opsi" class="form-control">
                                <option value="4">4 Opsi (A - D)</option>
                                <option value="5">5 Opsi (A - E)</option>
                                <option value="3">3 Opsi (A - C)</option>
                            </select>
                        </div>
                        <div class="col-md-3 col-6 mb-3">
                            <label class="font-weight-bold text-dark">Skala Nilai Raport</label>
                            <input type="number" name="skala_nilai" id="sesi_skala_nilai" class="form-control" value="100" step="any">
                        </div>
                        <div class="col-md-3 col-6 mb-3">
                            <label class="font-weight-bold text-dark">Standar KKM</label>
                            <input type="number" name="kkm" id="sesi_kkm" class="form-control" value="75" step="any">
                        </div>
                    </div>

                    <div class="form-group mb-0">
                        <label class="font-weight-bold text-dark">Keterangan / Catatan Tambahan</label>
                        <textarea name="keterangan" id="sesi_keterangan" class="form-control" rows="2" placeholder="Catatan opsional untuk ujian ini..."></textarea>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary font-weight-bold" id="btnSubmitSesi">
                        <i class="fas fa-save mr-1"></i> Simpan Ujian
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 2: UPLOAD & IMPORT KUNCI (WORD, EXCEL, PDF) DENGAN PREVIEW -->
<!-- ========================================================================= -->
<div class="modal fade" id="modalImportWord" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <div class="modal-header bg-success text-white">
                <h5 class="modal-title font-weight-bold"><i class="fas fa-file-upload mr-2"></i>Upload Kunci Jawaban (Word .docx / Excel .xlsx / PDF .pdf)</h5>
                <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <div class="alert alert-info">
                    <i class="fas fa-info-circle mr-1"></i> <b>Format yang Didukung:</b> Microsoft Word (<b>.docx</b>), Excel (<b>.xlsx, .csv</b>), dan Dokumen PDF (<b>.pdf</b> berbasis teks). Sistem akan mengekstrak butir soal untuk Anda tinjau dan edit sebelum disimpan ke sistem.
                    <div class="mt-2">
                        <a href="ajax_koreksi_soal.php?action=download_template_word" class="btn btn-sm btn-light font-weight-bold mr-1">
                            <i class="fas fa-file-word text-primary mr-1"></i> Unduh Template Word
                        </a>
                        <a href="ajax_koreksi_soal.php?action=download_template_excel" class="btn btn-sm btn-light font-weight-bold">
                            <i class="fas fa-file-excel text-success mr-1"></i> Unduh Template Excel
                        </a>
                    </div>
                </div>

                <div class="card border mb-3">
                    <div class="card-body">
                        <form id="formUploadWord" onsubmit="prosesUploadWord(event)" enctype="multipart/form-data">
                            <div class="row align-items-end">
                                <div class="col-md-6 col-12 mb-2">
                                    <label class="font-weight-bold text-dark">Pilih File Kunci (Word .docx / Excel .xlsx / PDF .pdf) <span class="text-danger">*</span></label>
                                    <input type="file" name="file_word" id="input_file_word" class="form-control-file border p-2 rounded" accept=".docx,.xlsx,.csv,.pdf" required>
                                </div>
                                <div class="col-md-4 col-12 mb-2">
                                    <label class="font-weight-bold text-dark">Simpan ke Sesi Ujian:</label>
                                    <select id="target_sesi_import" class="form-control">
                                        <option value="0">-- Buat Sesi Baru Otomatis dari Berkas --</option>
                                        <?php foreach ($sesi_list as $s): ?>
                                            <option value="<?php echo $s['id_sesi']; ?>"><?php echo htmlspecialchars($s['judul']); ?> (Kelas <?php echo htmlspecialchars($s['nama_kelas']); ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <div class="col-md-2 col-12 mb-2">
                                    <button type="submit" class="btn btn-success btn-block font-weight-bold" id="btnEkstrakWord">
                                        <i class="fas fa-file-import mr-1"></i> Ekstrak File
                                    </button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Preview Hasil Ekstraksi Word -->
                <div id="previewWordContainer" style="display:none;">
                    <div class="d-flex justify-content-between align-items-center mb-2">
                        <h6 class="font-weight-bold text-dark mb-0">Preview Butir Soal Terdeteksi (<span id="countEkstrak">0</span> butir)</h6>
                        <button type="button" class="btn btn-sm btn-outline-primary" onclick="tambahBarisManual()">
                            <i class="fas fa-plus mr-1"></i> Tambah Soal
                        </button>
                    </div>
                    <div class="table-responsive" style="max-height: 400px; overflow-y: auto;">
                        <table class="table table-bordered table-sm text-center mb-0" id="tablePreviewWord">
                            <thead class="thead-light">
                                <tr>
                                    <th width="5%">No</th>
                                    <th width="18%">Jenis Soal</th>
                                    <th width="20%">Kunci Jawaban</th>
                                    <th width="20%">Alternatif / Pasangan</th>
                                    <th width="10%">Bobot</th>
                                    <th width="20%">Rubrik / Catatan</th>
                                    <th width="7%">Aksi</th>
                                </tr>
                            </thead>
                            <tbody id="tbodyPreviewWord">
                                <!-- Baris preview dihasilkan otomatis via JS -->
                            </tbody>
                        </table>
                    </div>
                </div>

            </div>
            <div class="modal-footer bg-light" id="footerImportWord" style="display:none;">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-primary font-weight-bold" onclick="simpanKunciDariPreview()">
                    <i class="fas fa-check-circle mr-1"></i> Konfirmasi & Simpan Kunci Jawaban
                </button>
            </div>
        </div>
    </div>
</div>

<script>
// Fungsi Kalkulator Komposisi Soal & Skor
function hitungKomposisiSoal() {
    var types = ['pg', 'pgk', 'jodoh', 'isian', 'essay'];
    var totalSoal = 0;
    var totalSkor = 0;

    types.forEach(function(t) {
        var isChecked = $('#chk_' + t).is(':checked');
        var jmlInput = $('#jml_' + t);
        var skorInput = $('#skor_' + t);

        if (!isChecked) {
            jmlInput.prop('readonly', true).addClass('bg-light');
            skorInput.prop('readonly', true).addClass('bg-light');
            $('#sub_' + t).text('0').addClass('text-muted').removeClass('text-primary');
        } else {
            jmlInput.prop('readonly', false).removeClass('bg-light');
            skorInput.prop('readonly', false).removeClass('bg-light');

            var jml = parseInt(jmlInput.val()) || 0;
            var skor = parseFloat(skorInput.val()) || 0;
            var sub = Math.round((jml * skor) * 100) / 100;

            $('#sub_' + t).text(sub).removeClass('text-muted').addClass('text-primary');
            totalSoal += jml;
            totalSkor += sub;
        }
    });

    $('#sesi_jumlah_soal').val(totalSoal);
    $('#txt_total_soal_hitung').text(totalSoal + ' Butir');
    $('#txt_total_skor_hitung').text(totalSkor);
    $('#badge_total_hitung_soal').text(totalSoal + ' Soal | Total Skor: ' + totalSkor);
}

// Open Modal Baru
function openModalSesi() {
    $('#formSesi')[0].reset();
    $('#sesi_id').val('0');
    $('#apply_komposisi_items').val('1');

    // Default komposisi
    $('#chk_pg').prop('checked', true);
    $('#jml_pg').val(20);
    $('#skor_pg').val(1);

    $('#chk_pgk').prop('checked', false);
    $('#jml_pgk').val(0);
    $('#skor_pgk').val(2);

    $('#chk_jodoh').prop('checked', false);
    $('#jml_jodoh').val(0);
    $('#skor_jodoh').val(3);

    $('#chk_isian').prop('checked', false);
    $('#jml_isian').val(0);
    $('#skor_isian').val(2);

    $('#chk_essay').prop('checked', false);
    $('#jml_essay').val(0);
    $('#skor_essay').val(5);

    hitungKomposisiSoal();
    $('#modalSesiTitle').html('<i class="fas fa-plus-circle mr-2"></i>Buat Sesi Ujian Baru');
    $('#modalSesi').modal('show');
}

// Edit Sesi
function editSesi(id) {
    Swal.fire({title: 'Memuat data...', didOpen: () => Swal.showLoading()});
    $.get('ajax_koreksi_soal.php', {action: 'get_sesi', id_sesi: id}, function(res) {
        Swal.close();
        if (res.success) {
            var d = res.data;
            $('#sesi_id').val(d.id_sesi);
            $('#sesi_judul').val(d.judul);
            $('#sesi_jenis').val(d.jenis_asesmen || 'Ulangan Harian');
            $('#sesi_mapel').val(d.id_mapel || '');
            $('#sesi_kelas').val(d.id_kelas || '');
            $('#sesi_tahun').val(d.tahun_ajaran || '2025/2026');
            $('#sesi_semester').val(d.semester || 'Semester 1');
            $('#sesi_tanggal').val(d.tanggal_ujian || '<?php echo date('Y-m-d'); ?>');
            $('#sesi_jumlah_soal').val(d.jumlah_soal);
            $('#sesi_jumlah_opsi').val(d.jumlah_opsi);
            $('#sesi_skala_nilai').val(d.skala_nilai);
            $('#sesi_kkm').val(d.kkm);
            $('#sesi_keterangan').val(d.keterangan || '');

            // Load data komposisi jika ada
            var komp = {};
            try {
                komp = typeof d.komposisi_soal === 'string' ? JSON.parse(d.komposisi_soal) : (d.komposisi_soal || {});
            } catch(e) {}

            var mapKey = {
                'pg': 'pg',
                'pg_kompleks': 'pgk',
                'menjodohkan': 'jodoh',
                'isian': 'isian',
                'essay': 'essay'
            };

            var hasKomp = Object.keys(komp).length > 0;
            if (hasKomp) {
                Object.keys(mapKey).forEach(function(k) {
                    var inputKey = mapKey[k];
                    var cfg = komp[k] || {};
                    var aktif = !!cfg.aktif;
                    $('#chk_' + inputKey).prop('checked', aktif);
                    $('#jml_' + inputKey).val(cfg.jumlah !== undefined ? cfg.jumlah : 0);
                    $('#skor_' + inputKey).val(cfg.skor !== undefined ? cfg.skor : 1);
                });
            } else {
                $('#chk_pg').prop('checked', true);
                $('#jml_pg').val(d.jumlah_soal || 20);
                $('#skor_pg').val(d.bobot_benar || 1);

                $('#chk_pgk, #chk_jodoh, #chk_isian, #chk_essay').prop('checked', false);
                $('#jml_pgk, #jml_jodoh, #jml_isian, #jml_essay').val(0);
            }

            $('#apply_komposisi_items').val('0'); // Saat edit biasa jangan timpa butir soal kecuali disengaja
            hitungKomposisiSoal();

            $('#modalSesiTitle').html('<i class="fas fa-edit mr-2"></i>Edit Pengaturan Ujian');
            $('#modalSesi').modal('show');
        } else {
            Swal.fire('Gagal', res.message, 'error');
        }
    }, 'json').fail(function() {
        Swal.fire('Error', 'Gagal menghubungi server.', 'error');
    });
}

// Submit Simpan Sesi
function submitSesi(e) {
    e.preventDefault();
    var formData = $('#formSesi').serialize();
    $('#btnSubmitSesi').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan...');

    $.ajax({
        url: 'ajax_koreksi_soal.php',
        type: 'POST',
        data: formData,
        dataType: 'json',
        success: function(res) {
            $('#btnSubmitSesi').prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Simpan Ujian');
            if (res.success) {
                Swal.fire({
                    icon: 'success',
                    title: 'Berhasil!',
                    text: res.message,
                    showConfirmButton: true
                }).then(() => {
                    window.location.href = 'detail_koreksi.php?id=' + res.id_sesi;
                });
            } else {
                Swal.fire('Perhatian', res.message, 'warning');
            }
        },
        error: function(xhr, status, error) {
            $('#btnSubmitSesi').prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Simpan Ujian');
            var msg = 'Gagal menghubungi server.';
            try {
                var json = JSON.parse(xhr.responseText);
                if (json && json.message) msg = json.message;
            } catch(e) {
                if (xhr.statusText) msg += ' (' + xhr.status + ': ' + xhr.statusText + ')';
            }
            Swal.fire('Error', msg, 'error');
        }
    });
}

// Modal Import Word
function openModalImportWord() {
    $('#formUploadWord')[0].reset();
    $('#previewWordContainer').hide();
    $('#footerImportWord').hide();
    $('#tbodyPreviewWord').empty();
    $('#modalImportWord').modal('show');
}

// Proses Ekstrak Berkas Kunci (Word, Excel, PDF)
var ekstrakItems = [];
async function prosesUploadWord(e) {
    e.preventDefault();
    var fileInput = document.getElementById('input_file_word');
    if (!fileInput.files.length) {
        Swal.fire('Peringatan', 'Silakan pilih file kunci terlebih dahulu.', 'warning');
        return;
    }

    var file = fileInput.files[0];
    var ext = file.name.split('.').pop().toLowerCase();
    var formData = new FormData();

    $('#btnEkstrakWord').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Membaca...');

    if (ext === 'docx') {
        formData.append('action', 'import_word');
        formData.append('file_word', file);
    } else if (ext === 'xlsx' || ext === 'csv') {
        formData.append('action', 'import_excel');
        formData.append('file_excel', file);
    } else if (ext === 'pdf') {
        formData.append('action', 'import_pdf');
        formData.append('file_pdf', file);

        // Jika library PDF.js tersedia, coba ekstrak teks client-side sebagai payload pendukung
        if (typeof pdfjsLib !== 'undefined') {
            try {
                var ab = await file.arrayBuffer();
                var pdf = await pdfjsLib.getDocument({data: ab}).promise;
                var fullText = '';
                for (var i = 1; i <= pdf.numPages; i++) {
                    var page = await pdf.getPage(i);
                    var tc = await page.getTextContent();
                    var pageStr = tc.items.map(s => s.str).join(' ');
                    fullText += pageStr + "\n";
                }
                if (fullText.trim()) {
                    formData.append('text_content', fullText);
                }
            } catch (err) {
                console.warn('PDF.js client extract fallback to backend', err);
            }
        }
    } else {
        $('#btnEkstrakWord').prop('disabled', false).html('<i class="fas fa-file-import mr-1"></i> Ekstrak File');
        Swal.fire('Format Tidak Didukung', 'Hanya mendukung berkas .docx, .xlsx, .csv, atau .pdf', 'warning');
        return;
    }

    $.ajax({
        url: 'ajax_koreksi_soal.php',
        type: 'POST',
        data: formData,
        contentType: false,
        processData: false,
        dataType: 'json',
        success: function(res) {
            $('#btnEkstrakWord').prop('disabled', false).html('<i class="fas fa-file-import mr-1"></i> Ekstrak File');
            if (res.success) {
                ekstrakItems = res.data;
                renderPreviewTable();
                $('#previewWordContainer').fadeIn();
                $('#footerImportWord').fadeIn();
                Swal.fire({icon: 'success', title: 'Berhasil!', text: res.message, timer: 1500, showConfirmButton: false});
            } else {
                Swal.fire('Gagal Membaca File', res.message, 'error');
            }
        },
        error: function() {
            $('#btnEkstrakWord').prop('disabled', false).html('<i class="fas fa-file-import mr-1"></i> Ekstrak File');
            Swal.fire('Error', 'Gagal memproses file di server.', 'error');
        }
    });
}

// Render Preview Table
function renderPreviewTable() {
    var tbody = $('#tbodyPreviewWord');
    tbody.empty();
    $('#countEkstrak').text(ekstrakItems.length);

    ekstrakItems.forEach(function(item, idx) {
        var rowHtml = `
            <tr data-idx="${idx}">
                <td><input type="number" class="form-control form-control-sm text-center row-no" value="${item.nomor_soal}" style="width:55px;"></td>
                <td>
                    <select class="form-control form-control-sm row-jenis">
                        <option value="pg" ${item.jenis_soal === 'pg' ? 'selected' : ''}>Pilihan Ganda (PG)</option>
                        <option value="pg_kompleks" ${item.jenis_soal === 'pg_kompleks' ? 'selected' : ''}>PG Kompleks</option>
                        <option value="menjodohkan" ${item.jenis_soal === 'menjodohkan' ? 'selected' : ''}>Menjodohkan</option>
                        <option value="isian" ${item.jenis_soal === 'isian' ? 'selected' : ''}>Isian Singkat</option>
                        <option value="essay" ${item.jenis_soal === 'essay' ? 'selected' : ''}>Essay / Uraian</option>
                        <option value="benar_salah" ${item.jenis_soal === 'benar_salah' ? 'selected' : ''}>Benar / Salah</option>
                    </select>
                </td>
                <td><input type="text" class="form-control form-control-sm font-weight-bold row-kunci" value="${item.kunci_jawaban || ''}" placeholder="Kunci..."></td>
                <td><input type="text" class="form-control form-control-sm row-alt" value="${item.alternatif_jawaban || ''}" placeholder="Alt / Pasangan..."></td>
                <td><input type="number" step="any" class="form-control form-control-sm text-center row-bobot" value="${item.bobot || 1}"></td>
                <td><input type="text" class="form-control form-control-sm row-rubrik" value="${item.rubrik || ''}" placeholder="Catatan/Rubrik..."></td>
                <td>
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="hapusBarisPreview(${idx})"><i class="fas fa-trash"></i></button>
                </td>
            </tr>
        `;
        tbody.append(rowHtml);
    });
}

function hapusBarisPreview(idx) {
    ekstrakItems.splice(idx, 1);
    renderPreviewTable();
}

function tambahBarisManual() {
    var newNo = ekstrakItems.length + 1;
    ekstrakItems.push({
        nomor_soal: newNo,
        jenis_soal: 'pg',
        kunci_jawaban: 'A',
        alternatif_jawaban: '',
        bobot: 1,
        skor_maks: 1,
        metode_koreksi: 'omr',
        metode_penilaian: 'penuh',
        rubrik: ''
    });
    renderPreviewTable();
}

// Simpan Kunci dari Preview
function simpanKunciDariPreview() {
    var targetSesiId = parseInt($('#target_sesi_import').val()) || 0;
    
    // Kumpulkan data teredit dari tabel preview
    var finalItems = [];
    $('#tbodyPreviewWord tr').each(function() {
        var row = $(this);
        var no = parseInt(row.find('.row-no').val()) || 0;
        var jenis = row.find('.row-jenis').val();
        var kunci = row.find('.row-kunci').val().trim();
        var alt = row.find('.row-alt').val().trim();
        var bobot = parseFloat(row.find('.row-bobot').val()) || 1.0;
        var rubrik = row.find('.row-rubrik').val().trim();

        if (no > 0) {
            finalItems.push({
                nomor_soal: no,
                jenis_soal: jenis,
                kunci_jawaban: kunci,
                alternatif_jawaban: alt,
                bobot: bobot,
                skor_maks: bobot,
                metode_koreksi: (jenis === 'essay' ? 'manual' : (jenis === 'isian' ? 'semi_otomatis' : 'omr')),
                metode_penilaian: (jenis === 'pg_kompleks' || jenis === 'menjodohkan' ? 'parsial' : 'penuh'),
                rubrik: rubrik
            });
        }
    });

    if (!finalItems.length) {
        Swal.fire('Peringatan', 'Tidak ada butir soal yang valid untuk disimpan.', 'warning');
        return;
    }

    if (targetSesiId === 0) {
        // Tanyakan judul untuk sesi baru
        Swal.fire({
            title: 'Buat Sesi Ujian Baru',
            text: 'Masukkan judul ujian untuk menyimpan kunci dari Word ini:',
            input: 'text',
            inputValue: 'Ujian Baru (Import Word ' + new Date().toLocaleDateString('id-ID') + ')',
            showCancelButton: true,
            confirmButtonText: 'Lanjutkan',
            cancelButtonText: 'Batal',
            inputValidator: (value) => {
                if (!value) return 'Nama ujian wajib diisi!';
            }
        }).then((result) => {
            if (result.isConfirmed) {
                var namaUjian = result.value;
                // Buat sesi baru via ajax
                $.post('ajax_koreksi_soal.php', {
                    action: 'save_sesi',
                    judul: namaUjian,
                    jumlah_soal: finalItems.length
                }, function(res) {
                    if (res.success && res.id_sesi) {
                        saveKunciToSesi(res.id_sesi, finalItems);
                    } else {
                        Swal.fire('Gagal', res.message, 'error');
                    }
                }, 'json');
            }
        });
    } else {
        saveKunciToSesi(targetSesiId, finalItems);
    }
}

function saveKunciToSesi(id_sesi, items) {
    Swal.fire({title: 'Menyimpan butir soal...', didOpen: () => Swal.showLoading()});
    $.post('ajax_koreksi_soal.php', {
        action: 'save_soal_kunci',
        id_sesi: id_sesi,
        items: JSON.stringify(items)
    }, function(res) {
        if (res.success) {
            Swal.fire({
                icon: 'success',
                title: 'Kunci Berhasil Disimpan!',
                text: res.message,
                confirmButtonText: 'Buka Halaman Ujian'
            }).then(() => {
                window.location.href = 'detail_koreksi.php?id=' + id_sesi;
            });
        } else {
            Swal.fire('Gagal', res.message, 'error');
        }
    }, 'json').fail(function() {
        Swal.fire('Error', 'Gagal menyimpan ke server.', 'error');
    });
}

// Duplikasi Sesi
function duplikasiSesi(id) {
    Swal.fire({
        title: 'Duplikasi Ujian Ini?',
        text: 'Sistem akan membuat salinan ujian beserta butir soal dan kunci jawabannya.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#3085d6',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Ya, Duplikasi',
        cancelButtonText: 'Batal'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({title: 'Memproses...', didOpen: () => Swal.showLoading()});
            $.post('ajax_koreksi_soal.php', {action: 'duplicate_sesi', id_sesi: id}, function(res) {
                if (res.success) {
                    Swal.fire('Berhasil!', res.message, 'success').then(() => location.reload());
                } else {
                    Swal.fire('Gagal', res.message, 'error');
                }
            }, 'json');
        }
    });
}

// Sinkron ke Rekap Nilai SIMAD
function syncRekap(id) {
    Swal.fire({
        title: 'Sinkronkan Nilai ke SIMAD?',
        text: 'Nilai ujian seluruh siswa yang sudah diverifikasi akan dimasukkan ke modul rekap nilai sistem.',
        icon: 'info',
        showCancelButton: true,
        confirmButtonColor: '#28a745',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Ya, Sinkronkan Sekarang',
        cancelButtonText: 'Batal'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({title: 'Menyinkronkan nilai...', didOpen: () => Swal.showLoading()});
            $.post('ajax_koreksi_soal.php', {action: 'sync_rekap', id_sesi: id}, function(res) {
                if (res.success) {
                    Swal.fire('Berhasil Disinkronkan!', res.message, 'success');
                } else {
                    Swal.fire('Perhatian', res.message, 'warning');
                }
            }, 'json');
        }
    });
}

// Hapus Sesi
function hapusSesi(id, judul) {
    Swal.fire({
        title: 'Hapus Sesi Ujian?',
        text: 'Apakah Anda yakin ingin menghapus ujian "' + judul + '" beserta semua lembar scan siswa?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonColor: '#6c757d',
        confirmButtonText: 'Ya, Hapus!',
        cancelButtonText: 'Batal'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({title: 'Menghapus...', didOpen: () => Swal.showLoading()});
            $.post('ajax_koreksi_soal.php', {action: 'delete_sesi', id_sesi: id}, function(res) {
                if (res.success) {
                    Swal.fire('Terhapus!', res.message, 'success').then(() => location.reload());
                } else {
                    Swal.fire('Gagal', res.message, 'error');
                }
            }, 'json');
        }
    });
}
</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.min.js"></script>
<script>
if (typeof pdfjsLib !== 'undefined') {
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.worker.min.js';
}
</script>

<?php
include __DIR__ . '/../templates/footer.php';
?>
