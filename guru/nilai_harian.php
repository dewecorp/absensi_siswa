<?php
require_once '../config/database.php';
require_once '../config/functions.php';

if (!isAuthorized(['guru', 'wali', 'kepala_madrasah', 'tata_usaha', 'admin'])) {
    redirect('../login.php');
}

$page_title = 'Nilai Harian';
$user_role = $_SESSION['level'];
$is_admin_view = in_array($user_role, ['kepala_madrasah', 'tata_usaha', 'admin']);
$can_edit = !$is_admin_view;

ensure_nilai_harian_header_minmax($pdo);

// Get teacher data
$id_guru = null;
if (!$is_admin_view) {
    $id_guru = $_SESSION['user_id'];
    
    if (isset($_SESSION['login_source']) && $_SESSION['login_source'] == 'tb_pengguna') {
        $stmt = $pdo->prepare("SELECT id_guru FROM tb_pengguna WHERE id_pengguna = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $id_guru = $stmt->fetchColumn();
    }
    
    // Fallback for wali
    if ((!$id_guru || $id_guru == 0) && isset($_SESSION['nama_guru'])) {
        $stmt = $pdo->prepare("SELECT id_guru FROM tb_guru WHERE nama_guru = ? LIMIT 1");
        $stmt->execute([$_SESSION['nama_guru']]);
        $id_guru = $stmt->fetchColumn();
    }
}

// Fetch classes
$classes = [];
if ($is_admin_view) {
    $stmt = $pdo->query("SELECT * FROM tb_kelas ORDER BY nama_kelas ASC");
    $classes = $stmt->fetchAll(PDO::FETCH_ASSOC);
} else {
    $classes = getTeacherAccessibleClasses($pdo, $id_guru);
}

// Fetch subjects
$subjects = [];
if ($is_admin_view) {
    $subjects = getFilteredSubjects($pdo);
} else {
    // Fetch subjects from schedule - ONLY academic subjects
    $stmt = $pdo->prepare("
        SELECT DISTINCT mp.* 
        FROM tb_mata_pelajaran mp
        JOIN tb_jadwal_pelajaran jp ON mp.id_mapel = jp.mapel_id
        WHERE jp.guru_id = ?
        AND jp.jenis = 'Reguler'
        AND mp.jenis_mapel = 'Akademik'
        AND mp.nama_mapel NOT LIKE '%Asmaul Husna%'
        AND mp.nama_mapel NOT LIKE '%Upacara%'
        AND mp.nama_mapel NOT LIKE '%Istirahat%'
        AND mp.nama_mapel NOT LIKE '%Kepramukaan%'
        AND mp.nama_mapel NOT LIKE '%Ekstrakurikuler%'
        AND mp.nama_mapel NOT LIKE '%Ramadhanku%'
        ORDER BY mp.nama_mapel ASC
    ");
    $stmt->execute([$id_guru]);
    $subjects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // For wali, if no subjects from schedule, get all academic subjects
    if ($user_role === 'wali' && empty($subjects)) {
        $subjects = getFilteredSubjects($pdo);
    }
}

// Determine selected class & mapel
$selected_class_id = isset($_GET['kelas']) ? $_GET['kelas'] : null;
$selected_mapel_id = isset($_GET['mapel']) ? $_GET['mapel'] : null;
$selected_class = null;
$selected_mapel = null;

// Get active semester info
$school_profile = getSchoolProfile($pdo);
$tahun_ajaran = $school_profile['tahun_ajaran'];
$semester_aktif = $school_profile['semester'];

if (count($classes) == 1 && !$selected_class_id) {
    $selected_class_id = $classes[0]['id_kelas'];
}

if ($selected_class_id) {
    foreach ($classes as $cls) {
        if ($cls['id_kelas'] == $selected_class_id) {
            $selected_class = $cls;
            break;
        }
    }
}

if ($selected_mapel_id) {
    foreach ($subjects as $mpl) {
        if ($mpl['id_mapel'] == $selected_mapel_id) {
            $selected_mapel = $mpl;
            break;
        }
    }
}

// Fetch students and grades if class AND mapel is selected
$students = [];
$grade_headers = [];
$grades_data = [];

if ($selected_class && $selected_mapel) {
    // Get students
    $stmt = $pdo->prepare("SELECT * FROM tb_siswa WHERE id_kelas = ? ORDER BY nama_siswa ASC");
    $stmt->execute([$selected_class_id]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get grade headers
    if ($is_admin_view) {
        $stmt = $pdo->prepare("SELECT * FROM tb_nilai_harian_header WHERE id_kelas = ? AND id_mapel = ? AND tahun_ajaran = ? AND semester = ? ORDER BY created_at ASC");
        $stmt->execute([$selected_class_id, $selected_mapel_id, $tahun_ajaran, $semester_aktif]);
    } else {
        $stmt = $pdo->prepare("SELECT * FROM tb_nilai_harian_header WHERE id_guru = ? AND id_kelas = ? AND id_mapel = ? AND tahun_ajaran = ? AND semester = ? ORDER BY created_at ASC");
        $stmt->execute([$id_guru, $selected_class_id, $selected_mapel_id, $tahun_ajaran, $semester_aktif]);
    }
    $grade_headers = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get grade values
    if (!empty($grade_headers)) {
        $header_ids = array_column($grade_headers, 'id_header');
        $placeholders = str_repeat('?,', count($header_ids) - 1) . '?';
        
        $stmt = $pdo->prepare("SELECT * FROM tb_nilai_harian_detail WHERE id_header IN ($placeholders)");
        $stmt->execute($header_ids);
        $all_grades = $stmt->fetchAll(PDO::FETCH_ASSOC);
        
        // Organize grades by student_id and header_id
        foreach ($all_grades as $g) {
            $grades_data[$g['id_siswa']][$g['id_header']] = [
                'nilai' => $g['nilai'],
                'nilai_jadi' => $g['nilai_jadi']
            ];
        }

        // Calculate stats for each header (Max, Min, Avg)
        $header_stats = [];
        foreach ($grade_headers as $h) {
            $hId = $h['id_header'];
            $max = -INF;
            $min = INF;
            $max_jadi = -INF;
            $min_jadi = INF;
            $sum = 0;
            $count = 0;

            foreach ($students as $s) {
                $val_raw = $grades_data[$s['id_siswa']][$hId]['nilai'] ?? '';
                $val_jadi_raw = $grades_data[$s['id_siswa']][$hId]['nilai_jadi'] ?? '';

                if ($val_raw !== '' && is_numeric($val_raw) && (float)$val_raw > 0) {
                    $v = (float)$val_raw;
                    if ($v > $max) $max = $v;
                    if ($v < $min) $min = $v;
                    $sum += $v;
                    $count++;
                }

                if ($val_jadi_raw !== '' && is_numeric($val_jadi_raw) && (float)$val_jadi_raw > 0) {
                    $vj = (float)$val_jadi_raw;
                    if ($vj > $max_jadi) $max_jadi = $vj;
                    if ($vj < $min_jadi) $min_jadi = $vj;
                }
            }

            $header_stats[$hId] = [
                'max' => $max !== -INF ? $max : '-',
                'min' => $min !== INF ? $min : '-',
                'max_jadi' => $max_jadi !== -INF ? $max_jadi : '-',
                'min_jadi' => $min_jadi !== INF ? $min_jadi : '-',
                'avg' => $count > 0 ? round($sum / $count, 1) : '-',
                'count' => $count
            ];
        }
    }
}

require_once '../templates/header.php';
require_once '../templates/sidebar.php';
?>

<style>
    /* Sticky Column Styling */
    .sticky-col {
        position: sticky !important;
        background-color: #ffffff !important;
        z-index: 10;
        box-shadow: 2px 0 5px -2px rgba(0,0,0,0.15);
    }
    
    .sticky-col-1 {
        left: 0;
        width: 50px;
        min-width: 50px;
    }
    
    .sticky-col-2 {
        left: 50px; /* Width of col-1 */
        width: 180px;
        min-width: 180px;
        z-index: 11;
    }

    .sticky-col-footer {
        left: 0;
        width: 230px; /* 50 + 180 */
        min-width: 230px;
        z-index: 11;
    }

    thead th.sticky-col {
        z-index: 20 !important;
        background-color: #f8f9fa !important;
    }

    /* Reset Table Styling */
    .table-responsive {
        overflow-x: auto !important;
        overflow-y: visible !important;
    }

    table {
        width: 100% !important;
        border-collapse: separate !important;
        border-spacing: 0;
    }

    thead th {
        background-color: #f8f9fa !important;
        vertical-align: middle;
        padding: 8px !important;
        border: 1px solid #dee2e6 !important;
        text-align: center;
        position: sticky;
        top: 0;
        z-index: 15;
    }

    /* Input styling */
    .grade-input, .grade-input-jadi {
        min-width: 60px;
        max-width: 80px;
        display: inline-block !important;
        margin: 0 auto;
    }
    
    /* Mobile adjustments */
    @media (max-width: 768px) {
        thead th, tbody td {
            font-size: 0.8em !important;
            padding: 4px 2px !important;
        }
        .grade-input, .grade-input-jadi {
            min-width: 50px !important;
            max-width: 60px !important;
            height: 30px !important;
        }

        .sticky-col-1 {
            width: 30px !important;
            min-width: 30px !important;
        }
        .sticky-col-2 {
            left: 30px;
            width: 65px !important;
            min-width: 65px !important;
            white-space: normal !important;
            line-height: 1.1;
            word-break: break-word;
            padding: 4px !important;
        }

        .sticky-col-footer {
            width: 95px !important;
            min-width: 95px !important;
        }
    }
</style>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1><?= $page_title ?></h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item"><a href="#">Nilai Siswa</a></div>
                <div class="breadcrumb-item">Nilai Harian</div>
            </div>
        </div>

        <div class="section-body">
            <div class="card nilai-filter-card">
                <div class="card-body">
                    <div class="row mb-2 mb-md-4">
                        <?php if (count($classes) > 1): ?>
                        <div class="col-md-4">
                            <label>Kelas</label>
                            <select class="form-control select2" id="filter_kelas">
                                <option value="">-- Pilih Kelas --</option>
                                <?php foreach ($classes as $kelas): ?>
                                    <option value="<?= $kelas['id_kelas'] ?>" <?= $selected_class_id == $kelas['id_kelas'] ? 'selected' : '' ?>>
                                        <?= $kelas['nama_kelas'] ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php else: ?>
                            <input type="hidden" id="filter_kelas" value="<?= $classes[0]['id_kelas'] ?? '' ?>">
                        <?php endif; ?>
                        <div class="col-md-4">
                            <label>Pilih Mata Pelajaran</label>
                            <select class="form-control select2" id="filter_mapel">
                                <option value="">-- Pilih Mata Pelajaran --</option>
                                <?php foreach ($subjects as $mapel): ?>
                                    <option value="<?= $mapel['id_mapel'] ?>" <?= $selected_mapel_id == $mapel['id_mapel'] ? 'selected' : '' ?>>
                                        <?= $mapel['nama_mapel'] ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <?php if ($selected_class && $selected_mapel): ?>
            <!-- ==========================================
                 DESKTOP VIEW (TABLE UNCHANGED)
                 ========================================== -->
            <div class="nilai-desktop-view">
            <div class="card">
                <div class="card-header">
                    <h4>Data Nilai Harian - <?= $selected_class['nama_kelas'] ?> - <?= $selected_mapel['nama_mapel'] ?></h4>
                    <div class="card-header-action">
                        <div class="btn-group mr-2">
                            <a href="export_nilai_harian_excel?session_type=<?= $_SESSION['level'] ?>&kelas=<?= $selected_class_id ?>&mapel=<?= $selected_mapel_id ?>" target="_blank" class="btn btn-success">
                                <i class="fas fa-file-excel"></i> Export Excel
                            </a>
                            <a href="export_nilai_harian_pdf?session_type=<?= $_SESSION['level'] ?>&kelas=<?= $selected_class_id ?>&mapel=<?= $selected_mapel_id ?>" target="_blank" class="btn btn-danger">
                                <i class="fas fa-file-pdf"></i> Export PDF
                            </a>
                        </div>
                        <?php if ($can_edit): ?>
                        <button class="btn btn-primary" data-toggle="modal" data-target="#addColumnModal">
                            <i class="fas fa-plus"></i> Tambah Kolom Nilai
                        </button>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-striped table-sm" id="gradesTable">
                            <thead>
                                <tr>
                                    <th class="text-center sticky-col sticky-col-1" style="width: 50px; vertical-align: middle;" rowspan="3">No</th>
                                    <th class="sticky-col sticky-col-2" style="vertical-align: middle;" rowspan="3">Nama Siswa</th>
                                    <?php foreach ($grade_headers as $header): ?>
                                        <th class="text-center header-cell" data-header-id="<?= $header['id_header'] ?>" colspan="2" style="min-width: 220px;">
                                            <?php if ($can_edit): ?>
                                            <div class="mb-2">
                                                <button class="btn btn-sm btn-icon btn-warning edit-col-btn" data-header-id="<?= $header['id_header'] ?>" title="Edit Nilai">
                                                    <i class="fas fa-edit"></i>
                                                </button>
                                                <button class="btn btn-sm btn-icon btn-success save-col-btn d-none" data-header-id="<?= $header['id_header'] ?>" title="Simpan Nilai">
                                                    <i class="fas fa-save"></i>
                                                </button>
                                                <button class="btn btn-sm btn-icon btn-danger delete-col-btn" data-header-id="<?= $header['id_header'] ?>" data-name="<?= $header['nama_penilaian'] ?>" title="Hapus Kolom">
                                                    <i class="fas fa-trash"></i>
                                                </button>
                                            </div>
                                            <?php endif; ?>
                                            <div>
                                                <span class="nama-display"><?= htmlspecialchars($header['nama_penilaian']) ?></span>
                                                <input type="text" class="form-control form-control-sm text-center nama-input d-none" value="<?= htmlspecialchars($header['nama_penilaian']) ?>" placeholder="Nama Penilaian">
                                            </div>
                                            <div class="small text-muted range-display">
                                                Min: <?= isset($header['nilai_min_target']) && $header['nilai_min_target'] !== null ? htmlspecialchars($header['nilai_min_target']) : '-' ?>
                                                |
                                                Max: <?= isset($header['nilai_max_target']) && $header['nilai_max_target'] !== null ? htmlspecialchars($header['nilai_max_target']) : '-' ?>
                                            </div>
                                            <div class="d-none range-inputs" style="margin-top: 6px;">
                                                <div class="d-flex" style="gap: 6px;">
                                                    <input type="number" class="form-control form-control-sm text-center range-min" placeholder="Min" value="<?= isset($header['nilai_min_target']) && $header['nilai_min_target'] !== null ? htmlspecialchars($header['nilai_min_target']) : '' ?>">
                                                    <input type="number" class="form-control form-control-sm text-center range-max" placeholder="Max" min="0" max="99" value="<?= isset($header['nilai_max_target']) && $header['nilai_max_target'] !== null ? htmlspecialchars($header['nilai_max_target']) : '' ?>">
                                                </div>
                                            </div>
                                        </th>
                                    <?php endforeach; ?>
                                    <th style="width: 80px; vertical-align: middle;" rowspan="3" class="text-center">Rerata</th>
                                </tr>
                                <tr>
                                    <?php foreach ($grade_headers as $header): ?>
                                        <th class="text-center font-weight-normal materi-cell" data-header-id="<?= $header['id_header'] ?>" colspan="2" style="font-size: 0.85em; font-style: italic;">
                                            <span class="materi-display"><?= htmlspecialchars($header['materi'] ?? '-') ?></span>
                                            <textarea class="form-control form-control-sm materi-input d-none text-center" rows="2" placeholder="Materi"><?= htmlspecialchars($header['materi'] ?? '') ?></textarea>
                                        </th>
                                    <?php endforeach; ?>
                                </tr>
                                <tr>
                                    <?php foreach ($grade_headers as $header): ?>
                                        <th class="text-center sticky-header-col" style="font-size: 0.85em;">Nilai</th>
                                        <th class="text-center sticky-header-col" style="font-size: 0.85em;">Jadi</th>
                                    <?php endforeach; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($students)): ?>
                                    <tr>
                                        <td colspan="<?= count($grade_headers) + 3 ?>" class="text-center">Belum ada data siswa di kelas ini.</td>
                                    </tr>
                                <?php else: ?>
                                    <?php 
                                    $col_min = [];
                                    $col_max = [];
                                    $i = 1; 
                                    ?>
                                    <?php foreach ($students as $student): ?>
                                        <tr>
                                            <td class="text-center sticky-col sticky-col-1"><?= $i++ ?></td>
                                            <td class="sticky-col sticky-col-2"><?= htmlspecialchars($student['nama_siswa']) ?></td>
                                            <?php 
                                            $total_score = 0;
                                            $count_score = 0;
                                            $total_score_jadi = 0;
                                            $count_score_jadi = 0;
                                            ?>
                                            <?php foreach ($grade_headers as $header): ?>
                                                <?php 
                                                $data_nilai = isset($grades_data[$student['id_siswa']][$header['id_header']]) ? $grades_data[$student['id_siswa']][$header['id_header']] : [];
                                                $val = isset($data_nilai['nilai']) ? $data_nilai['nilai'] : '';
                                                $val_jadi = isset($data_nilai['nilai_jadi']) ? $data_nilai['nilai_jadi'] : '';
                                                
                                                $val_float = $val !== '' ? (float)$val : 0;
                                                if ($val_float > 0) {
                                                    $total_score += $val_float;
                                                    $count_score++;
                                                    
                                                    if (!isset($col_min[$header['id_header']]) || $val_float < $col_min[$header['id_header']]) {
                                                        $col_min[$header['id_header']] = $val_float;
                                                    }
                                                    if (!isset($col_max[$header['id_header']]) || $val_float > $col_max[$header['id_header']]) {
                                                        $col_max[$header['id_header']] = $val_float;
                                                    }
                                                }
                                                
                                                $val_jadi_float = $val_jadi !== '' ? (float)$val_jadi : 0;
                                                if ($val_jadi_float > 0) {
                                                    $total_score_jadi += $val_jadi_float;
                                                    $count_score_jadi++;
                                                }
                                                ?>
                                                <td class="text-center p-1">
                                                    <input type="number" 
                                                           class="form-control form-control-sm text-center grade-input grade-col-<?= $header['id_header'] ?>" 
                                                           data-student-id="<?= $student['id_siswa'] ?>" 
                                                           data-header-id="<?= $header['id_header'] ?>"
                                                            value="<?= $val_float > 0 ? (float)$val : '' ?>" 
                                                            disabled
                                                            placeholder="-">
                                                </td>
                                                <td class="text-center p-1">
                                                    <input type="number" 
                                                           class="form-control form-control-sm text-center grade-input-jadi grade-col-jadi-<?= $header['id_header'] ?>" 
                                                           data-student-id="<?= $student['id_siswa'] ?>" 
                                                           data-header-id="<?= $header['id_header'] ?>"
                                                           value="<?= $val_jadi_float > 0 ? (float)$val_jadi : '' ?>" 
                                                           disabled
                                                           placeholder="-">
                                                </td>
                                            <?php endforeach; ?>
                                            <td class="text-center font-weight-bold rerata-siswa" data-student-id="<?= $student['id_siswa'] ?>">
                                                <?= $count_score > 0 ? round($total_score / $count_score, 1) : '-' ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    
                                    <!-- Footer Stats -->
                                    <tr class="bg-light font-weight-bold">
                                        <td colspan="2" class="text-right sticky-col sticky-col-footer">Nilai Tertinggi</td>
                                        <?php foreach ($grade_headers as $header): ?>
                                            <td class="text-center text-success col-max-<?= $header['id_header'] ?>">
                                                <?= isset($col_max[$header['id_header']]) ? $col_max[$header['id_header']] : '-' ?>
                                            </td>
                                            <td class="text-center text-success col-max-jadi-<?= $header['id_header'] ?>">
                                                <?php 
                                                $max_jadi = -INF;
                                                $found_jadi = false;
                                                foreach ($students as $s) {
                                                    $val_j = isset($grades_data[$s['id_siswa']][$header['id_header']]['nilai_jadi']) ? $grades_data[$s['id_siswa']][$header['id_header']]['nilai_jadi'] : '';
                                                    $val_j_f = $val_j !== '' ? (float)$val_j : 0;
                                                    if ($val_j_f > 0) {
                                                        if ($val_j_f > $max_jadi) $max_jadi = $val_j_f;
                                                        $found_jadi = true;
                                                    }
                                                }
                                                echo $found_jadi ? $max_jadi : '-';
                                                ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="text-center"></td>
                                    </tr>
                                    <tr class="bg-light font-weight-bold">
                                        <td colspan="2" class="text-right sticky-col sticky-col-footer">Nilai Terendah</td>
                                        <?php foreach ($grade_headers as $header): ?>
                                            <td class="text-center text-danger col-min-<?= $header['id_header'] ?>">
                                                <?= isset($col_min[$header['id_header']]) ? $col_min[$header['id_header']] : '-' ?>
                                            </td>
                                            <td class="text-center text-danger col-min-jadi-<?= $header['id_header'] ?>">
                                                <?php 
                                                $min_jadi = INF;
                                                $found_jadi = false;
                                                foreach ($students as $s) {
                                                    $val_j = isset($grades_data[$s['id_siswa']][$header['id_header']]['nilai_jadi']) ? $grades_data[$s['id_siswa']][$header['id_header']]['nilai_jadi'] : '';
                                                    $val_j_f = $val_j !== '' ? (float)$val_j : 0;
                                                    if ($val_j_f > 0) {
                                                        if ($val_j_f < $min_jadi) $min_jadi = $val_j_f;
                                                        $found_jadi = true;
                                                    }
                                                }
                                                echo $found_jadi ? $min_jadi : '-';
                                                ?>
                                            </td>
                                        <?php endforeach; ?>
                                        <td class="text-center"></td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            </div> <!-- End .nilai-desktop-view -->

            <!-- ==========================================
                 MOBILE APP VIEW (NO HORIZONTAL SCROLL)
                 ========================================== -->
            <div class="nilai-mobile-app">
                <!-- Hero Info Card -->
                <div class="nilai-hero-card">
                    <div class="nilai-hero-top">
                        <span class="nilai-hero-badge">
                            <i class="fas fa-book-open"></i> TA <?= htmlspecialchars($school_profile['tahun_ajaran'] ?? '') ?> &bull; Sem <?= htmlspecialchars($school_profile['semester'] ?? '') ?>
                        </span>
                        <?php if (isset($selected_mapel['kktp']) && $selected_mapel['kktp'] > 0): ?>
                        <span class="nilai-kktp-badge">
                            <i class="fas fa-bullseye mr-1"></i>KKTP: <?= (float)$selected_mapel['kktp'] ?>
                        </span>
                        <?php endif; ?>
                    </div>
                    <div class="nilai-hero-title"><?= htmlspecialchars($selected_mapel['nama_mapel']) ?></div>
                    <div class="nilai-hero-sub">
                        <span><i class="fas fa-chalkboard mr-1"></i><?= htmlspecialchars($selected_class['nama_kelas']) ?></span>
                        <span>&bull;</span>
                        <span><?= count($students) ?> Siswa</span>
                        <span>&bull;</span>
                        <span><?= count($grade_headers) ?> Penilaian</span>
                    </div>

                    <div class="nilai-actions-bar">
                        <?php if ($can_edit): ?>
                        <button type="button" class="nilai-action-chip" data-toggle="modal" data-target="#addColumnModal">
                            <i class="fas fa-plus"></i> Tambah Kolom
                        </button>
                        <?php endif; ?>
                        <a href="export_nilai_harian_excel?session_type=<?= $_SESSION['level'] ?>&kelas=<?= $selected_class_id ?>&mapel=<?= $selected_mapel_id ?>" target="_blank" class="nilai-action-chip">
                            <i class="fas fa-file-excel text-success"></i> Excel
                        </a>
                        <a href="export_nilai_harian_pdf?session_type=<?= $_SESSION['level'] ?>&kelas=<?= $selected_class_id ?>&mapel=<?= $selected_mapel_id ?>" target="_blank" class="nilai-action-chip">
                            <i class="fas fa-file-pdf text-danger"></i> PDF
                        </a>
                    </div>
                </div>

                <?php if (empty($grade_headers)): ?>
                    <div class="card p-4 text-center" style="border-radius: 18px;">
                        <i class="fas fa-clipboard-list fa-3x text-muted mb-3"></i>
                        <h6 class="font-weight-bold">Belum Ada Kolom Penilaian</h6>
                        <p class="text-muted small">Tambahkan kolom penilaian seperti UH 1, Tugas 1, dll untuk mulai menginput nilai siswa.</p>
                        <?php if ($can_edit): ?>
                        <button class="btn btn-primary btn-sm mx-auto font-weight-bold" data-toggle="modal" data-target="#addColumnModal" style="border-radius: 10px;">
                            <i class="fas fa-plus mr-1"></i> Tambah Kolom Pertama
                        </button>
                        <?php endif; ?>
                    </div>
                <?php else: ?>
                    <!-- Horizontal Scrollable Assessment Tabs -->
                    <div class="nilai-tabs-container">
                        <div class="nilai-tabs-scroll" id="mobileAssessmentTabs">
                            <?php foreach ($grade_headers as $idx => $header): ?>
                                <?php 
                                $graded_count = 0;
                                foreach ($students as $s) {
                                    $v = $grades_data[$s['id_siswa']][$header['id_header']]['nilai'] ?? '';
                                    if ($v !== '' && (float)$v > 0) $graded_count++;
                                }
                                ?>
                                <div class="nilai-tab-item <?= $idx === 0 ? 'active' : '' ?>" 
                                     data-header-id="<?= $header['id_header'] ?>"
                                     data-name="<?= htmlspecialchars($header['nama_penilaian']) ?>"
                                     data-materi="<?= htmlspecialchars($header['materi'] ?? '-') ?>"
                                     data-min="<?= $header['nilai_min_target'] ?? '' ?>"
                                     data-max="<?= $header['nilai_max_target'] ?? '' ?>">
                                    <span><?= htmlspecialchars($header['nama_penilaian']) ?></span>
                                    <span class="badge-count"><?= $graded_count ?>/<?= count($students) ?></span>
                                </div>
                            <?php endforeach; ?>
                            <?php if ($can_edit): ?>
                            <div class="nilai-tab-item btn-add-tab" data-toggle="modal" data-target="#addColumnModal">
                                <i class="fas fa-plus"></i> Tambah
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Active Assessment Info Banner -->
                    <div class="nilai-banner-info" id="mobileActiveBanner">
                        <div class="nilai-banner-header">
                            <div class="nilai-banner-name">
                                <i class="fas fa-layer-group text-primary mr-1"></i>
                                <span id="mobileBannerTitle"><?= htmlspecialchars($grade_headers[0]['nama_penilaian']) ?></span>
                            </div>
                            <?php if ($can_edit): ?>
                            <div class="nilai-banner-actions">
                                <button type="button" class="nilai-banner-btn btn-edit" id="btnEditHeaderMobile" title="Edit Kolom">
                                    <i class="fas fa-pen"></i>
                                </button>
                                <button type="button" class="nilai-banner-btn btn-delete" id="btnDeleteHeaderMobile" title="Hapus Kolom">
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                            <?php endif; ?>
                        </div>
                        <div class="nilai-banner-materi" id="mobileBannerMateri">
                            <?= htmlspecialchars($grade_headers[0]['materi'] ?? 'Belum ada deskripsi materi') ?>
                        </div>
                        <div class="nilai-banner-meta">
                            <span class="nilai-banner-pill">
                                Target Min: <strong id="mobileBannerMin" class="val-min"><?= $grade_headers[0]['nilai_min_target'] ?? '-' ?></strong>
                            </span>
                            <span class="nilai-banner-pill">
                                Target Max: <strong id="mobileBannerMax" class="val-max"><?= $grade_headers[0]['nilai_max_target'] ?? '-' ?></strong>
                            </span>
                            <?php 
                            $first_h_id = $grade_headers[0]['id_header'];
                            $init_stat = $header_stats[$first_h_id] ?? ['max' => '-', 'min' => '-', 'max_jadi' => '-', 'min_jadi' => '-'];
                            ?>
                            <span class="nilai-banner-pill">
                                Tertinggi: <strong id="mobileBannerStatMax" class="val-max"><?= $init_stat['max_jadi'] !== '-' ? $init_stat['max_jadi'] : $init_stat['max'] ?></strong>
                            </span>
                            <span class="nilai-banner-pill">
                                Terendah: <strong id="mobileBannerStatMin" class="val-min"><?= $init_stat['min_jadi'] !== '-' ? $init_stat['min_jadi'] : $init_stat['min'] ?></strong>
                            </span>
                        </div>
                    </div>

                    <!-- Student List Cards -->
                    <div class="nilai-student-list" id="mobileStudentList">
                        <?php foreach ($students as $idx => $student): ?>
                            <?php
                            $st_total = 0;
                            $st_count = 0;
                            foreach ($grade_headers as $h) {
                                $v = $grades_data[$student['id_siswa']][$h['id_header']]['nilai'] ?? '';
                                if ($v !== '' && (float)$v > 0) {
                                    $st_total += (float)$v;
                                    $st_count++;
                                }
                            }
                            $st_rerata = $st_count > 0 ? round($st_total / $st_count, 1) : '-';
                            ?>
                            <div class="nilai-student-card" data-student-id="<?= $student['id_siswa'] ?>">
                                <div class="nilai-student-left">
                                    <div class="nilai-student-num"><?= $idx + 1 ?></div>
                                    <div class="nilai-student-info">
                                        <div class="nilai-student-name" title="<?= htmlspecialchars($student['nama_siswa']) ?>">
                                            <?= htmlspecialchars($student['nama_siswa']) ?>
                                        </div>
                                        <div class="nilai-student-sub">
                                            <span>Rerata: <strong class="mobile-rerata-val"><?= $st_rerata ?></strong></span>
                                        </div>
                                    </div>
                                </div>
                                <div class="nilai-student-right">
                                    <?php foreach ($grade_headers as $hIdx => $h): ?>
                                        <?php 
                                        $d_val = $grades_data[$student['id_siswa']][$h['id_header']]['nilai'] ?? '';
                                        $d_jadi = $grades_data[$student['id_siswa']][$h['id_header']]['nilai_jadi'] ?? '';
                                        $d_val_f = ($d_val !== '' && (float)$d_val > 0) ? (float)$d_val : '';
                                        $d_jadi_f = ($d_jadi !== '' && (float)$d_jadi > 0) ? (float)$d_jadi : '';
                                        ?>
                                        <div class="mobile-input-group-item mobile-hdr-group-<?= $h['id_header'] ?> <?= $hIdx === 0 ? '' : 'd-none' ?>" 
                                             data-header-id="<?= $h['id_header'] ?>" 
                                             data-student-id="<?= $student['id_siswa'] ?>">
                                            <div class="nilai-input-wrap">
                                                <input type="number" 
                                                       inputmode="numeric" 
                                                       pattern="[0-9]*"
                                                       class="mobile-grade-input <?= $d_val_f !== '' ? 'is-filled' : '' ?>" 
                                                       data-header-id="<?= $h['id_header'] ?>" 
                                                       data-student-id="<?= $student['id_siswa'] ?>"
                                                       value="<?= $d_val_f ?>" 
                                                       min="0" 
                                                       max="100" 
                                                       placeholder="-"
                                                       <?= $can_edit ? '' : 'disabled' ?>>
                                            </div>
                                            <div class="text-right mt-1">
                                                <span class="nilai-badge-jadi mobile-badge-jadi-<?= $h['id_header'] ?>-<?= $student['id_siswa'] ?> <?= $d_jadi_f !== '' ? '' : 'd-none' ?>">
                                                    Jadi: <strong class="val-jadi"><?= $d_jadi_f ?></strong>
                                                </span>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- Summary Stats Card (Footer Nilai Tertinggi & Terendah Kelas) -->
                    <div class="nilai-summary-card" id="mobileSummaryCard">
                        <div class="nilai-summary-header">
                            <span class="nilai-summary-title">
                                <i class="fas fa-chart-line text-primary mr-1"></i>
                                Rekap Penilaian <strong id="summaryAssessmentName"><?= htmlspecialchars($grade_headers[0]['nama_penilaian']) ?></strong>
                            </span>
                        </div>
                        <div class="nilai-summary-grid">
                            <div class="nilai-summary-box box-max">
                                <div class="box-label">Nilai Tertinggi</div>
                                <div class="box-value text-success" id="summaryStatMax"><?= $init_stat['max'] ?></div>
                                <div class="box-sub">Jadi: <strong id="summaryStatMaxJadi"><?= $init_stat['max_jadi'] ?></strong></div>
                            </div>
                            <div class="nilai-summary-box box-min">
                                <div class="box-label">Nilai Terendah</div>
                                <div class="box-value text-danger" id="summaryStatMin"><?= $init_stat['min'] ?></div>
                                <div class="box-sub">Jadi: <strong id="summaryStatMinJadi"><?= $init_stat['min_jadi'] ?></strong></div>
                            </div>
                            <div class="nilai-summary-box box-avg">
                                <div class="box-label">Rata-rata Kelas</div>
                                <div class="box-value text-primary" id="summaryStatAvg"><?= $init_stat['avg'] ?></div>
                                <div class="box-sub">Ternilai: <strong id="summaryStatCount"><?= $init_stat['count'] ?></strong>/<?= count($students) ?></div>
                            </div>
                        </div>
                    </div>

                    <!-- Floating Bottom Action Bar -->
                    <?php if ($can_edit): ?>
                    <div class="nilai-bottom-bar" id="mobileFloatingBar">
                        <div class="nilai-bar-info">
                            <span class="nilai-bar-title" id="mobileBarActiveName"><?= htmlspecialchars($grade_headers[0]['nama_penilaian']) ?></span>
                            <span class="nilai-bar-sub"><?= count($students) ?> Siswa Terdaftar</span>
                        </div>
                        <button type="button" class="nilai-btn-save" id="btnSaveMobileGrades">
                            <i class="fas fa-save"></i>
                            <span>Simpan Nilai</span>
                        </button>
                    </div>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- Modal Add Column -->
<div class="modal fade" id="addColumnModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Tambah Kolom Nilai</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="addColumnForm">
                <div class="modal-body">
                    <input type="hidden" name="action" value="add_column">
                    <input type="hidden" name="id_kelas" value="<?= $selected_class_id ?>">
                    <input type="hidden" name="id_mapel" value="<?= $selected_mapel_id ?>">
                    <div class="form-group">
                        <label>Nama Penilaian</label>
                        <input type="text" class="form-control" name="nama_penilaian" placeholder="Contoh: UH 1, Tugas 1, dll" required>
                    </div>
                    <div class="form-group">
                        <label>Materi</label>
                        <textarea class="form-control" name="materi" placeholder="Deskripsi materi/topik" rows="3"></textarea>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-6">
                            <label>Nilai Terendah</label>
                            <input type="number" class="form-control" name="nilai_min_target" placeholder="Kosongkan = KKTP">
                        </div>
                        <div class="form-group col-6">
                            <label>Nilai Tertinggi</label>
                            <input type="number" class="form-control" name="nilai_max_target" min="0" max="99" placeholder="Kosongkan = 99">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Edit Header Mobile -->
<div class="modal fade" id="editHeaderModalMobile" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content" style="border-radius: 18px; overflow: hidden;">
            <div class="modal-header" style="background: #f8fafc; border-bottom: 1px solid #e2e8f0;">
                <h5 class="modal-title font-weight-bold" style="font-size: 16px;"><i class="fas fa-edit text-primary mr-2"></i>Edit Penilaian</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="editHeaderFormMobile">
                <div class="modal-body">
                    <input type="hidden" name="id_header" id="mobileEditIdHeader">
                    <div class="form-group">
                        <label class="font-weight-bold">Nama Penilaian</label>
                        <input type="text" class="form-control" name="nama_penilaian" id="mobileEditNama" required>
                    </div>
                    <div class="form-group">
                        <label class="font-weight-bold">Materi / Topik</label>
                        <textarea class="form-control" name="materi" id="mobileEditMateri" rows="2" placeholder="Deskripsi materi"></textarea>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-6">
                            <label class="font-weight-bold">Target Min</label>
                            <input type="number" class="form-control" name="nilai_min_target" id="mobileEditMin" placeholder="Kosongkan = KKTP">
                        </div>
                        <div class="form-group col-6">
                            <label class="font-weight-bold">Target Max</label>
                            <input type="number" class="form-control" name="nilai_max_target" id="mobileEditMax" min="0" max="99" placeholder="Maks 99">
                        </div>
                    </div>
                </div>
                <div class="modal-footer" style="background: #f8fafc; border-top: 1px solid #e2e8f0;">
                    <button type="button" class="btn btn-secondary btn-sm" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary btn-sm font-weight-bold">Simpan Perubahan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php require_once '../templates/footer.php'; ?>

<script>
$(document).ready(function() {
    // Filter logic
    function applyFilter() {
        var kelasId = $('#filter_kelas').val();
        var mapelId = $('#filter_mapel').val();
        var url = 'nilai_harian.php?';
        var params = [];
        
        if(kelasId) params.push('kelas=' + kelasId);
        if(mapelId) params.push('mapel=' + mapelId);
        
        if(params.length > 0) {
            window.location.href = url + params.join('&');
        } else {
            window.location.href = 'nilai_harian.php';
        }
    }

    $('#filter_kelas, #filter_mapel').change(function() {
        applyFilter();
    });

    // Add Column
    $('#addColumnForm').submit(function(e) {
        e.preventDefault();

        // Validation for Min/Max Target
        var minTarget = $(this).find('input[name="nilai_min_target"]').val();
        var maxTarget = $(this).find('input[name="nilai_max_target"]').val();

        if (!minTarget || !maxTarget) {
            Swal.fire({
                icon: 'warning',
                title: 'Validasi Gagal',
                text: 'Silakan masukkan nilai Terendah (Min) dan Tertinggi (Max) yang diinginkan terlebih dahulu.',
                confirmButtonColor: '#6777ef'
            });
            return;
        }

        var kktp = <?= json_encode(isset($selected_mapel['kktp']) ? (float)$selected_mapel['kktp'] : 0) ?>;
        if (parseFloat(minTarget) < kktp) {
            Swal.fire({
                icon: 'error',
                title: 'Nilai Tidak Valid',
                text: 'Nilai Minimal (Min) tidak boleh di bawah KKTP/KKM (' + kktp + ').',
                confirmButtonColor: '#6777ef'
            });
            return;
        }

        if (parseFloat(maxTarget) > 99) {
            Swal.fire({
                icon: 'error',
                title: 'Nilai Tidak Valid',
                text: 'Nilai Maksimal (Max) tidak boleh lebih dari 99.',
                confirmButtonColor: '#6777ef'
            });
            return;
        }

        $.ajax({
            url: 'ajax_nilai_harian.php',
            type: 'POST',
            data: $(this).serialize(),
            success: function(response) {
                if(response.success) {
                    location.reload();
                } else {
                    Swal.fire('Gagal', response.message, 'error');
                }
            }
        });
    });

    // Delete Column
    $('.delete-col-btn').click(function() {
        var id = $(this).data('header-id');
        var name = $(this).data('name');
        
        Swal.fire({
            title: 'Hapus Kolom?',
            text: 'Yakin ingin menghapus kolom nilai "' + name + '"? Semua data nilai di kolom ini akan terhapus.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'Ya, Hapus!',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (result.isConfirmed) {
                $.ajax({
                    url: 'ajax_nilai_harian.php',
                    type: 'POST',
                    data: {
                        action: 'delete_column',
                        id_header: id
                    },
                    success: function(response) {
                        if(response.success) {
                            location.reload();
                        } else {
                            Swal.fire('Gagal', response.message, 'error');
                        }
                    }
                });
            }
        });
    });

    // Edit Column (Enable Inputs)
    $('.edit-col-btn').click(function() {
        var id = $(this).data('header-id');
        // Toggle buttons
        $(this).addClass('d-none');
        $(this).siblings('.save-col-btn').removeClass('d-none');
        $(this).siblings('.delete-col-btn').prop('disabled', true);
        
        // Enable inputs
        $('.grade-col-' + id).prop('disabled', false);
        $('.grade-col-jadi-' + id).prop('disabled', true);

        // Enable Materi Edit
        var materiCell = $('.materi-cell[data-header-id="' + id + '"]');
        materiCell.find('.materi-display').addClass('d-none');
        materiCell.find('.materi-input').removeClass('d-none');

        var headerCell = $('.header-cell[data-header-id="' + id + '"]');
        headerCell.find('.nama-display').addClass('d-none');
        headerCell.find('.nama-input').removeClass('d-none');
        headerCell.find('.range-display').addClass('d-none');
        headerCell.find('.range-inputs').removeClass('d-none');
    });

    // Save Column (Save Values)
    $('.save-col-btn').click(function() {
        var id = $(this).data('header-id');
        var btn = $(this);
        var inputs = $('.grade-col-' + id);
        var grades = [];
        var kktp = <?= json_encode(isset($selected_mapel['kktp']) ? (float)$selected_mapel['kktp'] : 0) ?>;

        // Get Materi Value
        var materiCell = $('.materi-cell[data-header-id="' + id + '"]');
        var materiVal = materiCell.find('.materi-input').val();

        var headerCell = $('.header-cell[data-header-id="' + id + '"]');
        var namaVal = headerCell.find('.nama-input').val();
        var minTargetRaw = headerCell.find('.range-min').val();
        var maxTargetRaw = headerCell.find('.range-max').val();

        if (!minTargetRaw || !maxTargetRaw) {
            Swal.fire({
                icon: 'warning',
                title: 'Validasi Gagal',
                text: 'Silakan masukkan nilai Terendah (Min) dan Tertinggi (Max) yang diinginkan terlebih dahulu.',
                confirmButtonColor: '#6777ef'
            });
            return;
        }

        var kktp = <?= json_encode(isset($selected_mapel['kktp']) ? (float)$selected_mapel['kktp'] : 0) ?>;
        if (parseFloat(minTargetRaw) < kktp) {
            Swal.fire({
                icon: 'error',
                title: 'Nilai Tidak Valid',
                text: 'Nilai Minimal (Min) tidak boleh di bawah KKTP/KKM (' + kktp + ').',
                confirmButtonColor: '#6777ef'
            });
            return;
        }

        if (parseFloat(maxTargetRaw) > 99) {
            Swal.fire({
                icon: 'error',
                title: 'Nilai Tidak Valid',
                text: 'Nilai Maksimal (Max) tidak boleh lebih dari 99.',
                confirmButtonColor: '#6777ef'
            });
            return;
        }

        var minTarget = minTargetRaw !== '' ? parseFloat(minTargetRaw) : null;
        var maxTarget = maxTargetRaw !== '' ? parseFloat(maxTargetRaw) : null;

        if (typeof namaVal === 'string') {
            namaVal = namaVal.trim();
        }
        if (!namaVal) {
            Swal.fire('Gagal', 'Nama penilaian tidak boleh kosong', 'error');
            return;
        }
        if (minTarget !== null) {
            if (!isFinite(minTarget)) {
                Swal.fire('Gagal', 'Nilai terendah tidak valid', 'error');
                return;
            }
            if (kktp > 0 && minTarget < kktp) {
                Swal.fire('Gagal', 'Nilai terendah tidak boleh di bawah KKTP (' + kktp + ')', 'error');
                return;
            }
        }
        if (maxTarget !== null) {
            if (!isFinite(maxTarget)) {
                Swal.fire('Gagal', 'Nilai tertinggi tidak valid', 'error');
                return;
            }
            if (maxTarget > 99) {
                Swal.fire('Gagal', 'Nilai tertinggi tidak boleh lebih dari 99', 'error');
                return;
            }
            if (kktp > 0 && maxTarget < kktp) {
                Swal.fire('Gagal', 'Nilai tertinggi tidak boleh di bawah KKTP (' + kktp + ')', 'error');
                return;
            }
        }
        if (minTarget !== null && maxTarget !== null && minTarget > maxTarget) {
            Swal.fire('Gagal', 'Nilai terendah tidak boleh lebih besar dari nilai tertinggi', 'error');
            return;
        }

        var floorVal = (minTarget !== null) ? minTarget : (kktp > 0 ? kktp : 0);

        inputs.each(function() {
            var val = $(this).val();
            var studentId = $(this).data('student-id');
            if (val !== '') {
                var n = parseFloat(val);
                if (!isFinite(n) || n < 0 || n > 100) {
                    grades = null;
                    return false;
                }
            }
            grades.push({
                id_siswa: studentId,
                nilai: val
            });
        });
        if (grades === null) {
            Swal.fire('Gagal', 'Pastikan semua nilai valid (0 s.d 100)', 'error');
            return;
        }

        var underCount = 0;
        if (floorVal > 0) {
            inputs.each(function() {
                var v = parseFloat($(this).val());
                if (isFinite(v) && v > 0 && v < floorVal) {
                    underCount++;
                }
            });
        }

        // Show loading state
        var doSave = function() {
            btn.html('<i class="fas fa-spinner fa-spin"></i>');

            $.ajax({
                url: 'ajax_nilai_harian.php',
                type: 'POST',
                data: {
                    action: 'save_grades',
                    id_header: id,
                    grades: grades,
                    materi: materiVal,
                    nama_penilaian: namaVal,
                    nilai_min_target: minTargetRaw,
                    nilai_max_target: maxTargetRaw
                },
                success: function(response) {
                    var res = (typeof response === 'string') ? JSON.parse(response) : response;

                    if(res.success) {
                        if (res.data && Array.isArray(res.data.grades)) {
                            res.data.grades.forEach(function(g) {
                                var selector = '.grade-col-jadi-' + id + '[data-student-id="' + g.id_siswa + '"]';
                                if (g.nilai_jadi === null || typeof g.nilai_jadi === 'undefined' || g.nilai_jadi <= 0) {
                                    $(selector).val('');
                                } else {
                                    $(selector).val(g.nilai_jadi);
                                }
                                updateRowAverage(g.id_siswa);
                            });
                            updateColumnStats(id);
                        }

                        Swal.fire({
                            title: 'Berhasil',
                            text: 'Data nilai dan materi berhasil disimpan',
                            icon: 'success',
                            timer: 1500,
                            showConfirmButton: false
                        });
                    
                        // Toggle buttons back
                        btn.addClass('d-none');
                        btn.siblings('.edit-col-btn').removeClass('d-none');
                        btn.siblings('.delete-col-btn').prop('disabled', false);
                        btn.html('<i class="fas fa-save"></i>');
                    
                        // Disable inputs
                        inputs.prop('disabled', true);
                        $('.grade-col-jadi-' + id).prop('disabled', true);

                        // Update Materi Display and Toggle Back
                        var displayVal = materiVal ? materiVal : '-';
                        materiCell.find('.materi-display').text(displayVal).removeClass('d-none');
                        materiCell.find('.materi-input').addClass('d-none');

                        headerCell.find('.nama-display').text(namaVal).removeClass('d-none');
                        headerCell.find('.nama-input').addClass('d-none');
                        var minText = (minTargetRaw !== '') ? minTargetRaw : '-';
                        var maxText = (maxTargetRaw !== '') ? maxTargetRaw : '-';
                        headerCell.find('.range-display').text('Min: ' + minText + ' | Max: ' + maxText).removeClass('d-none');
                        headerCell.find('.range-inputs').addClass('d-none');
                        btn.siblings('.delete-col-btn').attr('data-name', namaVal);

                    } else {
                        Swal.fire('Gagal', res.message, 'error');
                        btn.html('<i class="fas fa-save"></i>');
                    }
                },
                error: function() {
                    Swal.fire('Error', 'Terjadi kesalahan server', 'error');
                    btn.html('<i class="fas fa-save"></i>');
                }
            });
        };

        if (underCount > 0) {
            Swal.fire({
                title: 'Ada Nilai di Bawah KKTP',
                text: underCount + ' nilai di bawah batas minimal (' + floorVal + '). Nilai jadi akan otomatis dikatrol minimal ' + floorVal + '. Lanjut simpan?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonText: 'Lanjut',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    doSave();
                }
            });
        } else {
            doSave();
        }
    });

    $(document).on('input', '.grade-input, .grade-input-jadi', function() {
        var studentId = $(this).data('student-id');
        var headerId = $(this).data('header-id');

        updateRowAverage(studentId);
        updateColumnStats(headerId);
    });

    function updateRowAverage(studentId) {
        var total = 0;
        var count = 0;
        $('input.grade-input[data-student-id="' + studentId + '"]').each(function() {
            var val = $(this).val();
            if (val !== '') {
                var v = parseFloat(val);
                if (!isNaN(v) && v > 0) {
                    total += v;
                    count++;
                }
            }
        });
        var avg = count > 0 ? (total / count).toFixed(1) : '-';
        if (avg !== '-' && avg.endsWith('.0')) avg = parseInt(avg, 10).toString();
        
        var row = $('input.grade-input[data-student-id="' + studentId + '"]').first().closest('tr');
        row.find('.rerata-siswa').text(avg);
    }

    function updateColumnStats(headerId) {
        var max = -Infinity;
        var min = Infinity;
        var hasData = false;

        var maxJadi = -Infinity;
        var minJadi = Infinity;
        var hasDataJadi = false;

        $('.grade-col-' + headerId).each(function() {
            var val = $(this).val();
            if (val !== '') {
                var v = parseFloat(val);
                if (!isNaN(v) && v > 0) {
                    if (v > max) max = v;
                    if (v < min) min = v;
                    hasData = true;
                }
            }
        });

        $('.grade-col-jadi-' + headerId).each(function() {
            var val = $(this).val();
            if (val !== '') {
                var v = parseFloat(val);
                if (!isNaN(v) && v > 0) {
                    if (v > maxJadi) maxJadi = v;
                    if (v < minJadi) minJadi = v;
                    hasDataJadi = true;
                }
            }
        });

        $('.col-max-' + headerId).text(hasData ? max : '-');
        $('.col-min-' + headerId).text(hasData ? min : '-');

        $('.col-max-jadi-' + headerId).text(hasDataJadi ? maxJadi : '-');
        $('.col-min-jadi-' + headerId).text(hasDataJadi ? minJadi : '-');
    }

    // ==========================================
    // MOBILE APP INTERACTION LOGIC
    // ==========================================
    var currentActiveHeaderId = $('#mobileAssessmentTabs .nilai-tab-item.active').data('header-id');

    function updateMobileStats(headerId) {
        var max = -Infinity;
        var min = Infinity;
        var maxJadi = -Infinity;
        var minJadi = Infinity;
        var sum = 0;
        var count = 0;
        var totalStudents = $('.nilai-student-card').length;

        $('.mobile-grade-input[data-header-id="' + headerId + '"]').each(function() {
            var val = $(this).val();
            var stId = $(this).data('student-id');
            if (val !== '') {
                var v = parseFloat(val);
                if (!isNaN(v) && v > 0) {
                    if (v > max) max = v;
                    if (v < min) min = v;
                    sum += v;
                    count++;
                }
            }
            var jadiVal = $('.mobile-badge-jadi-' + headerId + '-' + stId + ' .val-jadi').text();
            if (jadiVal !== '') {
                var vj = parseFloat(jadiVal);
                if (!isNaN(vj) && vj > 0) {
                    if (vj > maxJadi) maxJadi = vj;
                    if (vj < minJadi) minJadi = vj;
                }
            }
        });

        var maxText = max !== -Infinity ? max : '-';
        var minText = min !== Infinity ? min : '-';
        var maxJadiText = maxJadi !== -Infinity ? maxJadi : '-';
        var minJadiText = minJadi !== Infinity ? minJadi : '-';
        var avgText = count > 0 ? (sum / count).toFixed(1) : '-';
        if (avgText !== '-' && avgText.endsWith('.0')) avgText = parseInt(avgText, 10).toString();

        // Top banner: isi dengan nilai jadi (jika belum ada nilai jadi, fallback ke nilai mentah)
        var bannerMax = maxJadiText !== '-' ? maxJadiText : maxText;
        var bannerMin = minJadiText !== '-' ? minJadiText : minText;
        $('#mobileBannerStatMax').text(bannerMax);
        $('#mobileBannerStatMin').text(bannerMin);

        // Bottom summary card
        $('#summaryStatMax').text(maxText);
        $('#summaryStatMaxJadi').text(maxJadiText);
        $('#summaryStatMin').text(minText);
        $('#summaryStatMinJadi').text(minJadiText);
        $('#summaryStatAvg').text(avgText);
        $('#summaryStatCount').text(count);
    }

    function syncMobileBanner(tabEl) {
        if (!tabEl || !tabEl.length) return;
        var headerId = tabEl.data('header-id');
        currentActiveHeaderId = headerId;
        var name = tabEl.data('name');
        var materi = tabEl.data('materi');
        var minVal = tabEl.data('min');
        var maxVal = tabEl.data('max');

        $('#mobileBannerTitle').text(name);
        $('#mobileBannerMateri').text(materi && materi !== '-' ? materi : 'Belum ada deskripsi materi');
        $('#mobileBannerMin').text(minVal !== '' && minVal !== null && typeof minVal !== 'undefined' ? minVal : '-');
        $('#mobileBannerMax').text(maxVal !== '' && maxVal !== null && typeof maxVal !== 'undefined' ? maxVal : '-');

        $('#mobileBarActiveName').text(name);
        $('#summaryAssessmentName').text(name);

        // Switch input columns for each student
        $('.mobile-input-group-item').addClass('d-none');
        $('.mobile-hdr-group-' + headerId).removeClass('d-none');

        // Recalculate and display min/max stats for this assessment
        updateMobileStats(headerId);
    }

    // Switch tab on tap
    $(document).on('click', '#mobileAssessmentTabs .nilai-tab-item:not(.btn-add-tab)', function() {
        $('#mobileAssessmentTabs .nilai-tab-item').removeClass('active');
        $(this).addClass('active');
        syncMobileBanner($(this));
        
        // Scroll internal container ONLY (never push entire page/body)
        var $container = $('#mobileAssessmentTabs');
        if ($container.length) {
            var scrollLeft = $container.scrollLeft();
            var itemLeft = $(this).position().left;
            var targetScroll = scrollLeft + itemLeft - ($container.width() / 2) + ($(this).outerWidth() / 2);
            $container.stop().animate({ scrollLeft: targetScroll }, 250);
        }
    });

    // Edit Header from Mobile
    $('#btnEditHeaderMobile').click(function() {
        var activeTab = $('#mobileAssessmentTabs .nilai-tab-item.active');
        if (!activeTab.length) return;

        var headerId = activeTab.data('header-id');
        var name = activeTab.data('name');
        var materi = activeTab.data('materi');
        var minVal = activeTab.data('min');
        var maxVal = activeTab.data('max');

        $('#mobileEditIdHeader').val(headerId);
        $('#mobileEditNama').val(name);
        $('#mobileEditMateri').val(materi && materi !== '-' ? materi : '');
        $('#mobileEditMin').val(minVal !== '' && minVal !== null && typeof minVal !== 'undefined' ? minVal : '');
        $('#mobileEditMax').val(maxVal !== '' && maxVal !== null && typeof maxVal !== 'undefined' ? maxVal : '');

        $('#editHeaderModalMobile').modal('show');
    });

    // Save edited header from mobile
    $('#editHeaderFormMobile').submit(function(e) {
        e.preventDefault();
        var form = $(this);
        var headerId = $('#mobileEditIdHeader').val();
        var namaVal = $('#mobileEditNama').val();
        var materiVal = $('#mobileEditMateri').val();
        var minVal = $('#mobileEditMin').val();
        var maxVal = $('#mobileEditMax').val();
        var kktp = <?= json_encode(isset($selected_mapel['kktp']) ? (float)$selected_mapel['kktp'] : 0) ?>;

        if (minVal && parseFloat(minVal) < kktp) {
            Swal.fire('Nilai Tidak Valid', 'Target Min tidak boleh di bawah KKTP (' + kktp + ').', 'error');
            return;
        }
        if (maxVal && parseFloat(maxVal) > 99) {
            Swal.fire('Nilai Tidak Valid', 'Target Max tidak boleh lebih dari 99.', 'error');
            return;
        }

        var grades = [];
        $('.mobile-grade-input[data-header-id="' + headerId + '"]').each(function() {
            grades.push({
                id_siswa: $(this).data('student-id'),
                nilai: $(this).val()
            });
        });

        var btnSubmit = form.find('button[type="submit"]');
        btnSubmit.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan...');

        $.ajax({
            url: 'ajax_nilai_harian.php',
            type: 'POST',
            data: {
                action: 'save_grades',
                id_header: headerId,
                grades: grades,
                materi: materiVal,
                nama_penilaian: namaVal,
                nilai_min_target: minVal,
                nilai_max_target: maxVal
            },
            success: function(response) {
                btnSubmit.prop('disabled', false).text('Simpan Perubahan');
                var res = (typeof response === 'string') ? JSON.parse(response) : response;
                if (res.success) {
                    $('#editHeaderModalMobile').modal('hide');
                    var tabEl = $('#mobileAssessmentTabs .nilai-tab-item[data-header-id="' + headerId + '"]');
                    tabEl.data('name', namaVal);
                    tabEl.data('materi', materiVal);
                    tabEl.data('min', minVal);
                    tabEl.data('max', maxVal);
                    tabEl.find('span:first-child').text(namaVal);

                    syncMobileBanner(tabEl);

                    Swal.fire({
                        icon: 'success',
                        title: 'Berhasil',
                        text: 'Info penilaian berhasil diperbarui',
                        timer: 1200,
                        showConfirmButton: false
                    });
                } else {
                    Swal.fire('Gagal', res.message, 'error');
                }
            },
            error: function() {
                btnSubmit.prop('disabled', false).text('Simpan Perubahan');
                Swal.fire('Error', 'Terjadi kesalahan jaringan', 'error');
            }
        });
    });

    // Delete column from mobile
    $('#btnDeleteHeaderMobile').click(function() {
        var activeTab = $('#mobileAssessmentTabs .nilai-tab-item.active');
        if (!activeTab.length) return;
        var id = activeTab.data('header-id');
        var name = activeTab.data('name');

        Swal.fire({
            title: 'Hapus Kolom?',
            text: 'Yakin ingin menghapus kolom penilaian "' + name + '"? Semua data nilai di kolom ini akan terhapus.',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            cancelButtonColor: '#3085d6',
            confirmButtonText: 'Ya, Hapus!',
            cancelButtonText: 'Batal'
        }).then((result) => {
            if (result.isConfirmed) {
                $.ajax({
                    url: 'ajax_nilai_harian.php',
                    type: 'POST',
                    data: {
                        action: 'delete_column',
                        id_header: id
                    },
                    success: function(response) {
                        if (response.success) {
                            location.reload();
                        } else {
                            Swal.fire('Gagal', response.message, 'error');
                        }
                    }
                });
            }
        });
    });

    // Quick Jump to Next Student on Enter/Done
    $(document).on('keydown', '.mobile-grade-input', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            var currentCard = $(this).closest('.nilai-student-card');
            var nextInput = currentCard.next('.nilai-student-card').find('.mobile-input-group-item:not(.d-none) .mobile-grade-input');
            if (nextInput.length) {
                nextInput.focus().select();
            } else {
                $(this).blur();
            }
        }
    });

    // Update style when filled
    $(document).on('input', '.mobile-grade-input', function() {
        var val = $(this).val();
        if (val !== '' && parseFloat(val) > 0) {
            $(this).addClass('is-filled');
        } else {
            $(this).removeClass('is-filled');
        }

        var studentId = $(this).data('student-id');
        var headerId = $(this).data('header-id');

        var desktopInput = $('.grade-col-' + headerId + '[data-student-id="' + studentId + '"]');
        if (desktopInput.length) {
            desktopInput.val(val);
        }

        updateMobileRowAverage(studentId);
    });

    function updateMobileRowAverage(studentId) {
        var total = 0;
        var count = 0;
        $('.nilai-student-card[data-student-id="' + studentId + '"] .mobile-grade-input').each(function() {
            var val = $(this).val();
            if (val !== '') {
                var v = parseFloat(val);
                if (!isNaN(v) && v > 0) {
                    total += v;
                    count++;
                }
            }
        });
        var avg = count > 0 ? (total / count).toFixed(1) : '-';
        if (avg !== '-' && avg.endsWith('.0')) avg = parseInt(avg, 10).toString();

        var card = $('.nilai-student-card[data-student-id="' + studentId + '"]');
        card.find('.mobile-rerata-val').text(avg);
    }

    // Save Mobile Grades Button
    $('#btnSaveMobileGrades').click(function() {
        var activeTab = $('#mobileAssessmentTabs .nilai-tab-item.active');
        if (!activeTab.length) return;

        var headerId = activeTab.data('header-id');
        var name = activeTab.data('name');
        var materi = activeTab.data('materi');
        var minVal = activeTab.data('min');
        var maxVal = activeTab.data('max');
        var kktp = <?= json_encode(isset($selected_mapel['kktp']) ? (float)$selected_mapel['kktp'] : 0) ?>;

        var inputs = $('.mobile-grade-input[data-header-id="' + headerId + '"]');
        var grades = [];
        var isValid = true;
        var underCount = 0;
        var floorVal = (minVal !== '' && minVal !== null && typeof minVal !== 'undefined') ? parseFloat(minVal) : (kktp > 0 ? kktp : 0);

        inputs.each(function() {
            var val = $(this).val();
            var studentId = $(this).data('student-id');
            if (val !== '') {
                var n = parseFloat(val);
                if (!isFinite(n) || n < 0 || n > 100) {
                    isValid = false;
                    return false;
                }
                if (floorVal > 0 && n > 0 && n < floorVal) {
                    underCount++;
                }
            }
            grades.push({
                id_siswa: studentId,
                nilai: val
            });
        });

        if (!isValid) {
            Swal.fire('Nilai Tidak Valid', 'Pastikan semua nilai berada di antara 0 s.d 100.', 'error');
            return;
        }

        var btn = $(this);
        var originalHtml = btn.html();

        var doSaveMobile = function() {
            btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan...');

            $.ajax({
                url: 'ajax_nilai_harian.php',
                type: 'POST',
                data: {
                    action: 'save_grades',
                    id_header: headerId,
                    grades: grades,
                    materi: materi && materi !== '-' ? materi : '',
                    nama_penilaian: name,
                    nilai_min_target: minVal,
                    nilai_max_target: maxVal
                },
                success: function(response) {
                    btn.prop('disabled', false).html(originalHtml);
                    var res = (typeof response === 'string') ? JSON.parse(response) : response;

                    if (res.success) {
                        var gradedCount = 0;
                        if (res.data && Array.isArray(res.data.grades)) {
                            res.data.grades.forEach(function(g) {
                                var badge = $('.mobile-badge-jadi-' + headerId + '-' + g.id_siswa);
                                if (g.nilai_jadi && parseFloat(g.nilai_jadi) > 0) {
                                    badge.find('.val-jadi').text(g.nilai_jadi);
                                    badge.removeClass('d-none');
                                } else {
                                    badge.addClass('d-none');
                                }

                                if (g.nilai && parseFloat(g.nilai) > 0) {
                                    gradedCount++;
                                }

                                var desktopJadi = $('.grade-col-jadi-' + headerId + '[data-student-id="' + g.id_siswa + '"]');
                                if (desktopJadi.length) {
                                    desktopJadi.val(g.nilai_jadi > 0 ? g.nilai_jadi : '');
                                }
                                updateRowAverage(g.id_siswa);
                            });
                        }

                        activeTab.find('.badge-count').text(gradedCount + '/' + inputs.length);
                        updateMobileStats(headerId);

                        Swal.fire({
                            icon: 'success',
                            title: 'Tersimpan!',
                            text: 'Nilai ' + name + ' berhasil disimpan.',
                            timer: 1400,
                            showConfirmButton: false
                        });
                    } else {
                        Swal.fire('Gagal', res.message, 'error');
                    }
                },
                error: function() {
                    btn.prop('disabled', false).html(originalHtml);
                    Swal.fire('Error', 'Terjadi kesalahan jaringan server', 'error');
                }
            });
        };

        if (underCount > 0) {
            Swal.fire({
                title: 'Ada Nilai di Bawah Batas',
                text: underCount + ' nilai berada di bawah batas minimal (' + floorVal + '). Nilai jadi akan otomatis disesuaikan minimal ' + floorVal + '. Lanjut simpan?',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#2563eb',
                confirmButtonText: 'Lanjut Simpan',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    doSaveMobile();
                }
            });
        } else {
            doSaveMobile();
        }
    });
});
</script>
