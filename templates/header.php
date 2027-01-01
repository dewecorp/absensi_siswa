<?php
// Header template for the attendance system
if (!isset($_SESSION)) {
    session_start();
}

// Include functions and database connection
require_once '../config/database.php';
require_once '../config/functions.php';
require_once __DIR__ . '/theme.php';

// Check if user is logged in
if (!isset($_SESSION['user_id']) && !isset($_SESSION['username'])) {
    // If not logged in, redirect to login page (optional, depending on page logic)
    // redirect('../login.php'); 
}

// Get user level
$user_level = function_exists('getUserLevel') ? getUserLevel() : null;

// Get school profile
$school_profile = getSchoolProfile($pdo);
$raw_logo = trim((string)($school_profile['logo'] ?? ''));
$favicon_logo = $raw_logo !== '' ? basename($raw_logo) : 'logo.png';
$favicon_path = __DIR__ . '/../assets/img/' . $favicon_logo;
if (!is_readable($favicon_path)) {
    $candidates = glob(__DIR__ . '/../assets/img/logo_*.png') ?: [];
    $candidates = array_merge($candidates, glob(__DIR__ . '/../assets/img/user_*_LOGO.png') ?: []);
    $candidates = array_merge($candidates, glob(__DIR__ . '/../assets/img/hero_*.png') ?: []);
    foreach ($candidates as $c) { if (is_readable($c)) { $favicon_logo = basename($c); $favicon_path = $c; break; } }
    if (!is_readable($favicon_path) && is_readable(__DIR__ . '/../assets/img/favicon.svg')) { $favicon_logo = 'favicon.svg'; $favicon_path = __DIR__ . '/../assets/img/favicon.svg'; }
}
$favicon_version = is_readable($favicon_path) ? (string)filemtime($favicon_path) : '1';

// Check if user is logged in
// TEMPORARY: Bypass authentication for testing
/*
if (!isLoggedIn()) {
    redirect('../login.php');
}
*/

// Get current page title
$page_title = isset($page_title) ? $page_title : 'Dashboard';

// Status masa uji / read-only / masa aktif lisensi
$feature_trial = function_exists('simad_feature_trial_status') ? simad_feature_trial_status() : null;
$feature_renewal = (is_array($feature_trial) && is_array($feature_trial['license'] ?? null))
    ? $feature_trial['license']
    : (function_exists('simad_feature_license_snapshot') ? simad_feature_license_snapshot() : null);
$renewal_expired = is_array($feature_renewal) && !empty($feature_renewal['expired']);
$renewal_locked = is_array($feature_renewal) && !empty($feature_renewal['locked']);
$renewal_grace_days_left = 0;
if (is_array($feature_renewal) && !empty($feature_renewal['in_grace']) && !empty($feature_renewal['lock_at'])) {
    $renewal_grace_days_left = max(0, (int) ceil(((int) $feature_renewal['lock_at'] - time()) / 86400));
}
$show_license_banner = in_array($user_level, ['admin', 'kepala_madrasah', 'tata_usaha'], true)
    && (
        $renewal_expired
        || (is_array($feature_trial) && in_array((string) ($feature_trial['phase'] ?? ''), ['evaluation', 'restricted'], true))
    );

// Kotak masuk balasan tiket Superadmin (untuk admin/kepala/TU). Throttle internal 5 menit.
$support_inbox_unread = 0;
if (isset($_SESSION['user_id'])
    && in_array($user_level, ['admin', 'kepala_madrasah', 'tata_usaha'], true)
    && is_file(__DIR__ . '/../features/support_inbox.php')) {
    require_once __DIR__ . '/../features/support_inbox.php';
    try {
        simad_support_inbox_sync($pdo);
        $support_inbox_unread = simad_support_inbox_unread_count($pdo);
    } catch (Throwable $e) {
        error_log('Support inbox error: ' . $e->getMessage());
    }
}

// Pre-fetch notifications: tampil 24 jam (sudah dibaca tetap ada, badge hitung yg belum dibaca)
$unread_notifs = [];
$unread_count = 0;
$unread_count_label = '0';
if (in_array(getUserLevel(), ['admin', 'kepala_madrasah', 'tata_usaha'], true)) {
    $unread_notifs = function_exists('getNotifications') ? getNotifications($pdo) : getUnreadNotifications($pdo);
    foreach($unread_notifs as $n) {
        if(!$n['is_read']) $unread_count++;
    }
    $unread_count_label = $unread_count > 99 ? '99+' : (string)$unread_count;
} elseif (in_array(getUserLevel(), ['guru', 'wali'], true)) {
    $nav_guru_id = function_exists('getCurrentGuruId') ? getCurrentGuruId($pdo) : 0;
    $unread_notifs = getTeacherTaskNotifications($pdo, (int)$nav_guru_id);
    // Gabung notifikasi kehadiran siswa (audience guru/wali kelas)
    if (function_exists('getAttendanceNotifications')) {
        $unread_notifs = array_merge($unread_notifs, getAttendanceNotifications($pdo));
        usort($unread_notifs, function ($a, $b) {
            return strtotime($b['created_at']) <=> strtotime($a['created_at']);
        });
    }
    foreach($unread_notifs as $n) {
        if(!$n['is_read']) $unread_count++;
    }
    $unread_count_label = $unread_count > 99 ? '99+' : (string)$unread_count;
}
// Dropdown modern: selalu tampil 24 jam (sudah dibaca tetap ada), scroll halus max 380px
$n_notif_nav = count($unread_notifs);
$notif_list_h = $n_notif_nav <= 0 ? 'height:auto;max-height:140px;' : 'height:auto;max-height:380px;';

// Pre-fetch student notifications (pesan, pengumuman, dan tugas aktif yang belum dikumpulkan)
$student_unread_messages = [];
$student_unread_msg_count = 0;
$student_pending_tasks = [];
$student_pending_task_count = 0;
$student_total_notif_count = 0;
$student_notifications = [];

if (getUserLevel() === 'siswa' && isset($_SESSION['user_id'])) {
    $id_siswa_nav = (int)$_SESSION['user_id'];
    if ($id_siswa_nav > 0) {
        try {
            ensure_learning_schema($pdo);
            $stClsNav = $pdo->prepare("SELECT id_kelas FROM tb_siswa WHERE id_siswa = ?");
            $stClsNav->execute([$id_siswa_nav]);
            $student_class_id_nav = (int)$stClsNav->fetchColumn();

            if ($student_class_id_nav > 0) {
                // 1. Pesan & pengumuman
                $stMsgNav = $pdo->prepare("
                    SELECT * FROM (
                        SELECT
                            k.id,
                            'ortu' AS msg_type,
                            k.tanggal,
                            COALESCE(k.tanggal_mulai, k.tanggal) AS tanggal_mulai,
                            COALESCE(k.tanggal_selesai, COALESCE(k.tanggal_mulai, k.tanggal)) AS tanggal_selesai,
                            k.waktu_mulai,
                            k.waktu_selesai,
                            k.created_at,
                            COALESCE(g.nama_guru, 'Wali Kelas') AS pengirim,
                            g.nama_guru,
                            k.jenis_informasi,
                            k.judul,
                            k.isi,
                            NULL AS lampiran,
                            k.nama_ortu,
                            k.status_dibaca
                        FROM tb_komunikasi_ortu k
                        LEFT JOIN tb_guru g ON g.id_guru = k.id_wali
                        WHERE (k.id_siswa = :sid1 OR (k.id_kelas = :cid1 AND k.jenis_informasi = 'Pengumuman Kelas'))
                          AND k.status_kirim = 'Terkirim'
                          AND COALESCE(k.created_at, k.tanggal) >= DATE_SUB(NOW(), INTERVAL 24 HOUR)

                        UNION ALL

                        SELECT
                            k.id,
                            'kelas' AS msg_type,
                            k.tanggal,
                            COALESCE(k.tanggal_mulai, k.tanggal) AS tanggal_mulai,
                            COALESCE(k.tanggal_selesai, COALESCE(k.tanggal_mulai, k.tanggal)) AS tanggal_selesai,
                            k.waktu_mulai,
                            k.waktu_selesai,
                            k.created_at,
                            COALESCE(g.nama_guru, 'Guru Mapel') AS pengirim,
                            g.nama_guru,
                            CONCAT('Komunikasi Guru (', k.jenis, ')') AS jenis_informasi,
                            k.judul,
                            k.isi,
                            k.lampiran,
                            NULL AS nama_ortu,
                            IF(kr.id IS NOT NULL, 'Sudah Dibaca', 'Belum Dibaca') AS status_dibaca
                        FROM tb_komunikasi_kelas k
                        LEFT JOIN tb_guru g ON g.id_guru = k.id_guru
                        LEFT JOIN tb_komunikasi_kelas_read kr ON kr.id_komunikasi = k.id AND kr.id_siswa = :sid2
                        WHERE k.id_kelas = :cid2
                          AND k.status = 'Terkirim'
                          AND COALESCE(k.created_at, k.tanggal) >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
                    ) AS combined_msg
                    ORDER BY tanggal DESC, id DESC
                    LIMIT 15
                ");
                $stMsgNav->execute([
                    ':sid1' => $id_siswa_nav, ':cid1' => $student_class_id_nav,
                    ':sid2' => $id_siswa_nav, ':cid2' => $student_class_id_nav,
                ]);
                $student_unread_messages = $stMsgNav->fetchAll(PDO::FETCH_ASSOC);

                foreach ($student_unread_messages as $m) {
                    $is_unread = (($m['status_dibaca'] ?? '') === 'Belum Dibaca');
                    if ($is_unread) {
                        $student_unread_msg_count++;
                    }
                    $student_notifications[] = [
                        'type' => 'message',
                        'data' => $m,
                        'is_unread' => $is_unread,
                        'date' => $m['tanggal'] ?? $m['created_at'] ?? date('Y-m-d')
                    ];
                }

                // 2. Tugas aktif yang belum dikumpulkan
                $stTaskNav = $pdo->prepare("
                    SELECT t.id, t.judul, t.deadline, t.tgl_mulai, m.nama_mapel, g.nama_guru
                    FROM tb_tugas t
                    LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = t.id_mapel
                    LEFT JOIN tb_guru g ON g.id_guru = t.id_guru
                    LEFT JOIN tb_tugas_pengumpulan tp ON tp.id_tugas = t.id AND tp.id_siswa = ?
                    WHERE t.id_kelas = ? AND t.status = 'Aktif' AND tp.id IS NULL
                    ORDER BY t.deadline ASC, t.id DESC
                    LIMIT 10
                ");
                $stTaskNav->execute([$id_siswa_nav, $student_class_id_nav]);
                $student_pending_tasks = $stTaskNav->fetchAll(PDO::FETCH_ASSOC);
                $student_pending_task_count = count($student_pending_tasks);

                foreach ($student_pending_tasks as $tk) {
                    $student_notifications[] = [
                        'type' => 'task',
                        'data' => $tk,
                        'is_unread' => true,
                        'date' => $tk['deadline'] ?? date('Y-m-d H:i:s')
                    ];
                }

                // Badge lonceng = pesan/pengumuman belum dibaca SAJA.
                // Tugas tidak dihitung agar "Tandai semua dibaca" bisa nol dan badge hilang.
                $student_total_notif_count = $student_unread_msg_count;
            }
        } catch (Throwable $e) {}
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <script>document.documentElement.className += ' js';</script>
    <?php simad_theme_render_init(); ?>
    <meta charset="UTF-8">
    <meta content="width=device-width, initial-scale=1, maximum-scale=1, shrink-to-fit=no" name="viewport">
    <title><?php echo $page_title; ?> | Sistem Informasi Madrasah</title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/png" href="../assets/img/<?php echo htmlspecialchars($favicon_logo, ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="icon" type="image/png" href="/simad/assets/img/<?php echo htmlspecialchars($favicon_logo, ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="shortcut icon" href="/simad/favicon.ico?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="shortcut icon" href="../favicon.ico?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="apple-touch-icon" href="../assets/img/<?php echo htmlspecialchars($favicon_logo, ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="apple-touch-icon" href="/simad/assets/img/<?php echo htmlspecialchars($favicon_logo, ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">

    <!-- General CSS Files -->
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.3.1/css/bootstrap.min.css" integrity="sha384-ggOyR0iXCbMQv3Xipma34MD+dH/1fQ784/j6cY/iJTQUOhcWr7x9JvoRxT2MZw1T" crossorigin="anonymous">
    <link rel="stylesheet" href="../assets/css/all.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">



    <!-- CSS Libraries -->
    <?php if (isset($css_libs) && is_array($css_libs)): ?>
        <?php foreach ($css_libs as $css): ?>
            <?php if (strpos($css, 'http://') === 0 || strpos($css, 'https://') === 0): ?>
                <link rel="stylesheet" href="<?php echo $css; ?>">
            <?php else: ?>
                <link rel="stylesheet" href="../<?php echo $css; ?>">
            <?php endif; ?>
        <?php endforeach; ?>
    <?php endif; ?>

    <!-- Template CSS -->
    <?php
    $_style_path = __DIR__ . '/../assets/css/style.css';
    $_style_v = is_readable($_style_path) ? (string) filemtime($_style_path) : '1';
    $_components_path = __DIR__ . '/../assets/css/components.css';
    $_components_v = is_readable($_components_path) ? (string) filemtime($_components_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?php echo htmlspecialchars($_style_v, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="../assets/css/components.css?v=<?php echo htmlspecialchars($_components_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Modal Fix CSS -->
    <?php
    $_modal_fix_path = __DIR__ . '/../assets/css/modal_fix.css';
    $_modal_fix_v = is_readable($_modal_fix_path) ? (string) filemtime($_modal_fix_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/modal_fix.css?v=<?php echo htmlspecialchars($_modal_fix_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Global Dropdown CSS -->
    <?php
    $_global_dropdown_path = __DIR__ . '/../assets/css/global_dropdown.css';
    $_global_dropdown_v = is_readable($_global_dropdown_path) ? (string) filemtime($_global_dropdown_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/global_dropdown.css?v=<?php echo htmlspecialchars($_global_dropdown_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- SIMAD Mobile App full-app CSS (mobile only) -->
    <?php
    $_mapp_path = __DIR__ . '/../assets/css/mobile-app.css';
    $_mapp_v = is_readable($_mapp_path) ? (string) filemtime($_mapp_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/mobile-app.css?v=<?php echo htmlspecialchars($_mapp_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance cards CSS -->
    <?php
    $_att_path = __DIR__ . '/../assets/css/attendance-cards.css';
    $_att_v = is_readable($_att_path) ? (string) filemtime($_att_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-cards.css?v=<?php echo htmlspecialchars($_att_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Jadwal seragam cards CSS -->
    <?php
    $_srgg_path = __DIR__ . '/../assets/css/seragam-cards.css';
    $_srgg_v = is_readable($_srgg_path) ? (string) filemtime($_srgg_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/seragam-cards.css?v=<?php echo htmlspecialchars($_srgg_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance daily recap timeline CSS -->
    <?php
    $_att_tl_path = __DIR__ . '/../assets/css/attendance-timeline.css';
    $_att_tl_v = is_readable($_att_tl_path) ? (string) filemtime($_att_tl_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-timeline.css?v=<?php echo htmlspecialchars($_att_tl_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance monthly recap cards CSS -->
    <?php
    $_att_mc_path = __DIR__ . '/../assets/css/attendance-cards-monthly.css';
    $_att_mc_v = is_readable($_att_mc_path) ? (string) filemtime($_att_mc_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-cards-monthly.css?v=<?php echo htmlspecialchars($_att_mc_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance semester recap cards CSS (mobile) -->
    <?php
    $_att_sc_path = __DIR__ . '/../assets/css/attendance-cards-semester.css';
    $_att_sc_v = is_readable($_att_sc_path) ? (string) filemtime($_att_sc_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-cards-semester.css?v=<?php echo htmlspecialchars($_att_sc_v, ENT_QUOTES, 'UTF-8'); ?>">
    <noscript><style>table#semesterTable, table.semester-card-source, .att-semester-wrap-hidden { display: block !important; }</style></noscript>
    <!-- Attendance student detail (per siswa) cards CSS (mobile) -->
    <?php
    $_att_sd_path = __DIR__ . '/../assets/css/attendance-student-detail.css';
    $_att_sd_v = is_readable($_att_sd_path) ? (string) filemtime($_att_sd_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-student-detail.css?v=<?php echo htmlspecialchars($_att_sd_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Quick actions mobile app CSS -->
    <?php
    $_qa_path = __DIR__ . '/../assets/css/quick-actions-app.css';
    $_qa_v = is_readable($_qa_path) ? (string) filemtime($_qa_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/quick-actions-app.css?v=<?php echo htmlspecialchars($_qa_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Dashboard app cards CSS -->
    <?php
    $_dac_path = __DIR__ . '/../assets/css/dashboard-app-cards.css';
    $_dac_v = is_readable($_dac_path) ? (string) filemtime($_dac_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/dashboard-app-cards.css?v=<?php echo htmlspecialchars($_dac_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Gaji Mobile App CSS -->
    <?php
    $_gaji_css_path = __DIR__ . '/../assets/css/gaji-app.css';
    $_gaji_css_v = is_readable($_gaji_css_path) ? (string) filemtime($_gaji_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/gaji-app.css?v=<?php echo htmlspecialchars($_gaji_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Tabungan Mobile App CSS -->
    <?php if (!empty($tabungan_module_page)): ?>
    <?php
    $_tb_css_path = __DIR__ . '/../assets/css/tabungan-app.css';
    $_tb_css_v = is_readable($_tb_css_path) ? (string) filemtime($_tb_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/tabungan-app.css?v=<?php echo htmlspecialchars($_tb_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/css/select2.min.css">
    <?php endif; ?>
    <!-- RAB Mobile App CSS -->
    <?php
    $_rab_css_path = __DIR__ . '/../assets/css/rab-app.css';
    $_rab_css_v = is_readable($_rab_css_path) ? (string) filemtime($_rab_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/rab-app.css?v=<?php echo htmlspecialchars($_rab_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Nilai Harian Mobile App CSS -->
    <?php
    $_nh_css_path = __DIR__ . '/../assets/css/nilai-harian-app.css';
    $_nh_css_v = is_readable($_nh_css_path) ? (string) filemtime($_nh_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/nilai-harian-app.css?v=<?php echo htmlspecialchars($_nh_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Toastr Library -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.js"></script>

    <!-- Attendance auto-save JS -->
    <?php
    $_attjs_path = __DIR__ . '/../assets/js/attendance-autosave.js';
    $_attjs_v = is_readable($_attjs_path) ? (string) filemtime($_attjs_path) : '1';
    ?>
    <script src="../assets/js/attendance-autosave.js?v=<?php echo htmlspecialchars($_attjs_v, ENT_QUOTES, 'UTF-8'); ?>"></script>

    <!-- Dynamic breadcrumb rendering will be handled in the page content -->
        <!-- Custom Responsive CSS -->
    <style>
        /* Ensure all elements respect box-sizing */
        *, *::before, *::after {
            box-sizing: border-box;
        }

        /* Base responsive settings */
        html {
            font-size: 16px;
            -webkit-text-size-adjust: 100%;
            text-size-adjust: 100%;
        }

        body {
            overflow-x: hidden;
            color: #0f172a !important;
        }

        /* Enforce crisp high-contrast dark fonts globally across tables, forms, labels & text */
        .table,
        table.dataTable,
        table.dataTable td,
        table.dataTable th,
        .table td,
        .table th,
        .table tbody td,
        .table thead th {
            color: #0f172a !important;
        }

        .table thead th,
        table.dataTable thead th {
            color: #0f172a !important;
            font-weight: 800 !important;
        }

        .dataTables_wrapper,
        .dataTables_wrapper .dataTables_info,
        .dataTables_wrapper .dataTables_length,
        .dataTables_wrapper .dataTables_filter,
        .dataTables_wrapper .dataTables_filter label,
        .dataTables_wrapper .dataTables_length label,
        .dataTables_paginate {
            color: #0f172a !important;
            font-weight: 600;
        }

        .card,
        .card-body,
        .card-header,
        .card-footer,
        .section-title,
        label,
        p,
        .main-content span:not(.badge):not(.pres-badge-tingkat):not(.pres-chip-count):not(.jam-slot-tag):not(.btn span):not(.btn *):not(.dt-button span):not(.dt-button *) {
            color: #0f172a;
        }

        /* Enforce white text across all solid/colored buttons in Stisla/SIMAD */
        .btn-primary,
        .btn-primary *,
        .btn-success,
        .btn-success *,
        .btn-danger,
        .btn-danger *,
        .btn-warning,
        .btn-warning *,
        .btn-info,
        .btn-info *,
        .btn-dark,
        .btn-dark *,
        .btn-secondary,
        .btn-secondary *,
        .dt-button,
        .dt-button * {
            color: #ffffff !important;
        }

        .btn-primary:hover,
        .btn-primary:hover *,
        .btn-success:hover,
        .btn-success:hover *,
        .btn-danger:hover,
        .btn-danger:hover *,
        .btn-warning:hover,
        .btn-warning:hover *,
        .btn-info:hover,
        .btn-info:hover *,
        .btn-dark:hover,
        .btn-dark:hover *,
        .btn-secondary:hover,
        .btn-secondary:hover *,
        .dt-button:hover,
        .dt-button:hover * {
            color: #ffffff !important;
        }

        /* Enforce dark high contrast text on statistic widgets */
        .card.card-statistic-1 .card-header h4,
        .card.card-statistic-2 .card-header h4 {
            color: #1e293b !important;
            font-weight: 700 !important;
            font-size: 13.5px !important;
            letter-spacing: .3px !important;
        }
        .card.card-statistic-1 .card-body,
        .card.card-statistic-2 .card-body {
            color: #0f172a !important;
            font-weight: 800 !important;
        }
        .card.card-statistic-1 .card-body strong,
        .card.card-statistic-2 .card-body strong {
            color: #0f172a !important;
        }
        .card.card-statistic-1 .text-muted,
        .card.card-statistic-2 .text-muted {
            color: #334155 !important;
            font-weight: 600 !important;
        }

        /* Navbar Styling - High Contrast White Text with Clean Frosted Glass Frame */
        .main-navbar .navbar-nav > li > .nav-link,
        .main-navbar .navbar-nav > li > .nav-link-user,
        .main-navbar .navbar-nav > li > .nav-link-user div,
        .main-navbar .navbar-nav .nav-item > div.text-white,
        .main-navbar .navbar-nav > li > .nav-link span,
        .main-navbar .navbar-nav > li > .nav-link i {
            color: #ffffff !important;
        }

        /* User Dropdown Menu - Ikon dan Teks harus kontras */
        .main-navbar .dropdown-menu {
            color: #34395e !important;
        }
        .main-navbar .dropdown-menu .dropdown-item {
            color: #34395e !important;
        }
        .main-navbar .dropdown-menu .dropdown-item i {
            color: inherit !important;
            display: inline-block !important;
            float: left !important;
            width: 16px !important;
            margin-right: 10px !important;
            text-align: center !important;
        }
        .main-navbar .dropdown-menu .dropdown-item.text-muted,
        .main-navbar .dropdown-menu .dropdown-item.text-muted i {
            color: #6c757d !important;
        }
        .main-navbar .dropdown-menu .dropdown-item.text-primary,
        .main-navbar .dropdown-menu .dropdown-item.text-primary i {
            color: var(--simad-primary) !important;
        }
        .main-navbar .dropdown-menu .dropdown-item.text-danger,
        .main-navbar .dropdown-menu .dropdown-item.text-danger i {
            color: #fc544b !important;
        }
        .main-navbar .dropdown-menu .dropdown-item.text-warning,
        .main-navbar .dropdown-menu .dropdown-item.text-warning i {
            color: #ffa426 !important;
        }

        .main-navbar .navbar-nav .nav-item > div.text-white {
            background: rgba(255, 255, 255, 0.18) !important;
            border: 1.5px solid rgba(255, 255, 255, 0.45) !important;
            border-radius: 999px !important;
            padding: 6px 16px !important;
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12) !important;
            letter-spacing: .3px;
        }

        .main-navbar .nav-link-user {
            background: rgba(255, 255, 255, 0.18) !important;
            border: 1.5px solid rgba(255, 255, 255, 0.45) !important;
            border-radius: 999px !important;
            padding: 4px 16px 4px 6px !important;
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12) !important;
            transition: all .2s ease;
        }
        .main-navbar .nav-link-user:hover {
            background: rgba(255, 255, 255, 0.28) !important;
            border-color: rgba(255, 255, 255, 0.8) !important;
        }
        .main-navbar .nav-link-user img {
            border: 2px solid #ffffff !important;
        }

        .main-navbar .nav-link-lg.notification-toggle,
        .main-navbar .nav-link-lg.nav-msg-toggle {
            background: rgba(255, 255, 255, 0.18) !important;
            border: 1.5px solid rgba(255, 255, 255, 0.45) !important;
            border-radius: 50% !important;
            width: 42px !important;
            height: 42px !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            backdrop-filter: blur(8px);
            -webkit-backdrop-filter: blur(8px);
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.12) !important;
            margin-right: 10px !important;
            transition: all .2s ease;
        }
        .main-navbar .nav-link-lg.notification-toggle:hover,
        .main-navbar .nav-link-lg.nav-msg-toggle:hover {
            background: rgba(255, 255, 255, 0.28) !important;
            border-color: rgba(255, 255, 255, 0.8) !important;
        }

        /* Glassmorphism Page Header (.section-header) */
        .section .section-header {
            background: linear-gradient(135deg, rgba(255, 255, 255, 0.78) 0%, rgba(255, 255, 255, 0.58) 100%) !important;
            backdrop-filter: blur(16px) saturate(180%) !important;
            -webkit-backdrop-filter: blur(16px) saturate(180%) !important;
            border: 1px solid rgba(255, 255, 255, 0.75) !important;
            border-top: 1.5px solid rgba(255, 255, 255, 0.95) !important;
            box-shadow: 0 8px 32px 0 rgba(31, 38, 135, 0.08), 0 2px 6px rgba(0, 0, 0, 0.02), inset 0 1px 1px rgba(255, 255, 255, 0.85) !important;
            border-radius: 16px !important;
            position: relative !important;
        }
        .section .section-header h1 {
            color: #1e293b !important;
            font-weight: 700 !important;
            letter-spacing: -0.3px !important;
        }
        .section .section-header .section-header-breadcrumb .breadcrumb-item,
        .section .section-header .section-header-breadcrumb .breadcrumb-item a {
            color: #475569 !important;
            font-weight: 600 !important;
        }
        .section .section-header .section-header-breadcrumb .breadcrumb-item.active {
            color: var(--simad-primary) !important;
        }
        .section .section-header .section-header-back .btn {
            background: rgba(255, 255, 255, 0.6) !important;
            backdrop-filter: blur(8px) !important;
            -webkit-backdrop-filter: blur(8px) !important;
            border: 1px solid rgba(255, 255, 255, 0.75) !important;
        }
        .section .section-header .section-header-back .btn:hover {
            background: var(--simad-primary) !important;
            color: #fff !important;
        }

        .text-muted {
            color: #475569 !important;
        }

        /* Responsive images */
        img {
            max-width: 100%;
            height: auto;
        }

        /* Responsive containers */
        .container-fluid {
            padding-left: 15px;
            padding-right: 15px;
        }

        /* Mobile Header */
        .mobile-header {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 56px;
            z-index: 800;
            background: #ffffff;
            padding: 8px 16px;
            box-shadow: 0 3px 12px rgba(47, 110, 240, 0.25);
            display: flex;
            align-items: center;
            border-bottom: 1px solid #e3ebff;
        }
        .mobile-menu-label {
            display: block;
            font-size: 10.5px;
            line-height: 1.3;
            text-align: center;
            width: 100%;
            margin-left: auto;
            margin-right: auto;
            padding: 0 1px;
            white-space: normal;
            overflow: visible;
            word-break: normal;
            overflow-wrap: break-word;
            font-weight: 500;
            color: #334155;
        }
        .bottom-nav-label {
            font-size: 11px !important;
            line-height: 1.3 !important;
            text-align: center;
            display: block;
            margin-top: 0;
            max-width: 84px;
            margin-left: auto;
            margin-right: auto;
            white-space: normal;
            word-break: normal;
        }
        /* Dekorasi dashboard ala mobile app */
        @media (max-width: 991.98px) {
            .main-content { position: relative; }
            .main-content::before {
                content: '';
                position: absolute;
                top: -25px;
                right: -45px;
                width: 210px;
                height: 210px;
                border-radius: 50%;
                background:
                    radial-gradient(circle at 35% 35%, rgba(47, 110, 240, .30), rgba(47, 110, 240, 0) 66%),
                    radial-gradient(circle at 68% 62%, rgba(99, 102, 241, .20), rgba(99, 102, 241, 0) 58%);
                pointer-events: none;
                z-index: -1;
            }
            .main-content::after {
                content: '';
                position: absolute;
                top: 130px;
                left: -60px;
                width: 190px;
                height: 190px;
                border-radius: 50%;
                background:
                    radial-gradient(circle at 40% 38%, rgba(16, 185, 129, .26), rgba(16, 185, 129, 0) 64%),
                    radial-gradient(circle at 66% 70%, rgba(6, 182, 212, .16), rgba(6, 182, 212, 0) 56%);
                pointer-events: none;
                z-index: -1;
            }
        }

        /* Navbar atas mobile dihapus (tampilan mobile app) */
        /* Chip tanggal & jam ala mobile app */
        .wb-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 0.88rem;
            font-weight: 700;
            line-height: 1.5;
            margin: 0 6px 6px 0;
        }
        .wb-chip i { font-size: 0.9em; }
        .wb-chip-default { background: #eef2f7; color: #1e293b; }
        .wb-chip-glass {
            background: rgba(15, 23, 42, 0.28);
            color: #ffffff !important;
            font-weight: 700 !important;
            border: 1px solid rgba(255, 255, 255, 0.35);
            text-shadow: 0 1px 2px rgba(0, 0, 0, 0.3);
            box-shadow: 0 2px 6px rgba(0, 0, 0, 0.12);
        }
        #table-siswa_wrapper {
            max-width: 100%;
            overflow-x: auto;
        }
        #table-siswa_wrapper .row {
            margin-left: 0;
            margin-right: 0;
        }
        #table-siswa_wrapper .col-sm-12,
        #table-siswa_wrapper .col-md-6 {
            padding-left: 0;
            padding-right: 0;
        }
        .notif-count-badge {
            position: absolute;
            top: -6px;
            right: -8px;
            min-width: 18px;
            height: 18px;
            padding: 0 4px;
            border-radius: 999px;
            border: 2px solid #fff;
            background: #fc544b;
            color: #fff;
            font-size: 10px;
            font-weight: 700;
            line-height: 14px;
            text-align: center;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            z-index: 2;
            box-shadow: 0 1px 3px rgba(0,0,0,.25);
        }
        .user-dropdown-menu {
            min-width: 240px;
            max-width: calc(100vw - 24px);
            overflow: hidden;
        }
        .user-dropdown-menu .dropdown-item.has-icon {
            display: flex;
            align-items: center;
            gap: 10px;
            white-space: normal;
            line-height: 1.35;
            padding-right: 16px;
        }
        .user-dropdown-menu .dropdown-item.has-icon i {
            flex: 0 0 18px;
            width: 18px;
            margin-right: 0;
            text-align: center;
        }

        /* Responsive Breakpoints */

        /* Mobile (<= 575px) */
        @media (max-width: 575.98px) {
            .mobile-header {
                padding: 10px 15px;
            }
            .main-content {
                padding: 15px !important;
                padding-top: 15px !important;
            }
            .card-body {
                padding: 1rem;
            }
            .btn {
                padding: 0.5rem 0.75rem;
                font-size: 0.9rem;
            }
            .table-responsive {
                font-size: 0.85rem;
            }
        }

        /* Mobile to Tablet (576px - 767px) */
        @media (min-width: 576px) and (max-width: 767.98px) {
            .main-content {
                padding: 20px !important;
                padding-top: 20px !important;
            }
        }

        /* Tablet (<= 991px) */
        @media (max-width: 991.98px) {
            .main-sidebar {
                display: none !important;
            }
            .main-navbar, .navbar-bg {
                display: none !important;
            }
            body.mobile-no-app-header .main-content {
                padding-top: 0 !important;
                padding-left: 16px !important;
                padding-right: 16px !important;
                padding-bottom: 84px !important;
            }
            body.mobile-has-app-header .main-content {
                padding-top: 76px !important;
                padding-left: 16px !important;
                padding-right: 16px !important;
                padding-bottom: 84px !important;
            }
        }

        /* Desktop & Proyektor (>= 992px) */
        @media (min-width: 992px) {
            .mobile-header {
                display: none !important;
            }
            .main-sidebar {
                display: block !important;
            }
            .main-navbar, .navbar-bg {
                display: flex !important;
            }
            /* Samakan tepi navbar dengan tepi konten */
            .main-navbar {
                left: 280px !important;
                right: 30px !important;
            }
            body.sidebar-mini .main-navbar {
                left: 90px !important;
            }
            .main-content {
                padding-left: 280px !important;
                padding-top: 70px !important;
            }
        }

        /* Large Proyektor (>= 1200px) */
        @media (min-width: 1200px) {
            .container-fluid {
                padding-left: 30px;
                padding-right: 30px;
            }
            .card-body {
                padding: 1.5rem;
            }
            h1, .h1 { font-size: 2.5rem; }
            h2, .h2 { font-size: 2rem; }
            h3, .h3 { font-size: 1.75rem; }
            h4, .h4 { font-size: 1.5rem; }
        }

        /* Extra Large Proyektor (>= 1400px) */
        @media (min-width: 1400px) {
            html {
                font-size: 18px;
            }
            .container-fluid {
                padding-left: 40px;
                padding-right: 40px;
            }
        }

        /* Prevent text overflow on small screens */
        .text-truncate {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }

        /* Menu grid gaya mobile app modern (Card lembut sesuai referensi) */
        .menu-grid-icon {
            width: 52px;
            height: 52px;
            border-radius: 18px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0 auto 6px;
            font-size: 26px;
            transition: transform .18s cubic-bezier(.34, 1.56, .64, 1), box-shadow .2s ease;
            position: relative;
            overflow: hidden;
            box-shadow: none !important;
            border: none !important;
            outline: none !important;
        }
        .menu-grid-icon:focus,
        .menu-grid-icon:focus-visible,
        a:focus .menu-grid-icon,
        a:focus-visible .menu-grid-icon {
            outline: none !important;
            box-shadow: none !important;
        }
        .menu-grid-icon::after {
            display: none !important;
        }
        .menu-grid-icon i {
            font-size: inherit !important;
            line-height: 1;
            border: none !important;
            outline: none !important;
            box-shadow: none !important;
        }
        a:active .menu-grid-icon {
            transform: scale(.92);
            outline: none !important;
            box-shadow: none !important;
        }

        /* Warna pastel lembut + warna icon solid */
        .mg-c1 { background: #dcfce7 !important; color: #15803d !important; } /* Emerald */
        .mg-c2 { background: #e0f2fe !important; color: #0284c7 !important; } /* Sky / Blue */
        .mg-c3 { background: #f3e8ff !important; color: #7e22ce !important; } /* Purple */
        .mg-c4 { background: #fef3c7 !important; color: #b45309 !important; } /* Amber */
        .mg-c5 { background: #fce7f3 !important; color: #be185d !important; } /* Pink */
        .mg-c6 { background: #ccfbf1 !important; color: #0f766e !important; } /* Teal */
        .mg-c7 { background: #fee2e2 !important; color: #b91c1c !important; } /* Red */
        .mg-c8 { background: #e0e7ff !important; color: #4338ca !important; } /* Indigo */
        .mg-c1 i, .mg-c2 i, .mg-c3 i, .mg-c4 i, .mg-c5 i, .mg-c6 i, .mg-c7 i, .mg-c8 i {
            color: inherit !important;
            background: transparent !important;
        }
    </style>

    <?php if (!empty($pembayaran_module)): ?>
    <!-- Pembayaran Siswa: dependensi tabel dan pilihan kelas, memakai CDN Stisla/Bootstrap -->
    <link rel="stylesheet" href="https://cdn.datatables.net/1.10.24/css/jquery.dataTables.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/css/select2.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        .pembayaran-app table.pembayaran-table th,
        .pembayaran-app table.pembayaran-table td {
            vertical-align: middle;
            white-space: nowrap;
        }
        .pembayaran-app .dataTables_wrapper .dataTables_length,
        .pembayaran-app .dataTables_wrapper .dataTables_filter {
            margin-bottom: 1rem;
        }
        .pembayaran-app .dataTables_wrapper .dataTables_filter input {
            margin-left: .5rem;
        }
        .pembayaran-app .dataTables_wrapper .dataTables_info {
            padding-top: .5rem;
            color: #6c757d !important;
            font-size: .875rem;
        }
        .pembayaran-app .dataTables_wrapper .dataTables_paginate .paginate_button {
            display: inline-block !important;
            float: none !important;
            min-width: 32px;
            margin: 0 0 0 .25rem !important;
            padding: .375rem .5rem !important;
            border: 1px solid #e4e6fc;
            border-radius: .25rem;
            background: #fff;
            color: #34395e !important;
            text-align: center;
        }
        .pembayaran-app .dataTables_wrapper .dataTables_paginate .paginate_button.current,
        .pembayaran-app .dataTables_wrapper .dataTables_paginate .paginate_button.current:hover {
            border-color: var(--simad-primary);
            background: var(--simad-primary) !important;
            color: #fff !important;
        }
        .pembayaran-app .dataTables_wrapper .dataTables_paginate .paginate_button.disabled,
        .pembayaran-app .dataTables_wrapper .dataTables_paginate .paginate_button.disabled:hover {
            border-color: #e4e6fc;
            background: #f8f9ff !important;
            color: #a1a8c3 !important;
            cursor: default;
        }
    </style>
    <!-- Pembayaran Mobile App CSS -->
    <?php
    $_pb_css_path = __DIR__ . '/../assets/css/pembayaran-app.css';
    $_pb_css_v = is_readable($_pb_css_path) ? (string) filemtime($_pb_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/pembayaran-app.css?v=<?php echo htmlspecialchars($_pb_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <?php endif; ?>

    <?php if (!empty($gaji_module_page)): ?>
    <!-- Modul Gaji & Honor: helper tampilan mobile app (tabel jadi kartu di layar kecil) -->
    <?php
    $_gj_js_path = __DIR__ . '/../assets/js/gaji-app.js';
    $_gj_js_v = is_readable($_gj_js_path) ? (string) filemtime($_gj_js_path) : '1';
    ?>
    <script defer src="<?php echo htmlspecialchars(app_base_path() . '/assets/js/gaji-app.js?v=' . $_gj_js_v, ENT_QUOTES, 'UTF-8'); ?>"></script>
    <?php endif; ?>

    <?php if (!empty($tabungan_module_page)): ?>
    <!-- Modul Tabungan: helper tampilan mobile app (tabel jadi kartu di layar kecil) -->
    <?php
    $_tb_js_path = __DIR__ . '/../assets/js/tabungan-app.js';
    $_tb_js_v = is_readable($_tb_js_path) ? (string) filemtime($_tb_js_path) : '1';
    ?>
    <script defer src="<?php echo htmlspecialchars(app_base_path() . '/assets/js/tabungan-app.js?v=' . $_tb_js_v, ENT_QUOTES, 'UTF-8'); ?>"></script>
    <?php endif; ?>

    <!-- Gaya tombol global: satu sumber untuk semua halaman (dimuat paling akhir) -->
    <?php
    $_btn_css_path = __DIR__ . '/../assets/css/buttons-global.css';
    $_btn_css_v = is_readable($_btn_css_path) ? (string) filemtime($_btn_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/buttons-global.css?v=<?php echo htmlspecialchars($_btn_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Tema warna: variabel dan komponen pemilih (dimuat paling akhir) -->
    <?php
    $_theme_css_path = __DIR__ . '/../assets/css/theme.css';
    $_theme_css_v = is_readable($_theme_css_path) ? (string) filemtime($_theme_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/theme.css?v=<?php echo htmlspecialchars($_theme_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Gaya filter global: bentuk seragam untuk semua kontrol filter (dimuat paling akhir) -->
    <?php
    $_filter_css_path = __DIR__ . '/../assets/css/filters-global.css';
    $_filter_css_v = is_readable($_filter_css_path) ? (string) filemtime($_filter_css_path) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/filters-global.css?v=<?php echo htmlspecialchars($_filter_css_v, ENT_QUOTES, 'UTF-8'); ?>">
    <style>
        /* Banner masa uji: sejajar konten, di bawah navbar, tidak menutupi sidebar. */
        .simad-license-banner {
            margin: 70px 30px 0 280px;
            border-radius: 12px;
            box-shadow: 0 4px 14px rgba(0, 0, 0, .06);
        }
        /* flow-root mencegah margin-top banner "bocor" ke body (margin collapsing). */
        body.has-license-banner .main-wrapper {
            display: flow-root;
        }
        body.sidebar-mini .simad-license-banner {
            margin-left: 90px;
        }
        @media (min-width: 992px) {
            body.has-license-banner .main-content {
                padding-top: 20px !important;
            }
        }
        @media (max-width: 991.98px) {
            .simad-license-banner {
                margin: 76px 16px 0;
            }
            body.mobile-no-app-header .simad-license-banner {
                margin-top: 12px;
            }
            body.has-license-banner .main-content {
                padding-top: 12px !important;
            }
        }
        @media (max-width: 575.98px) {
            .simad-license-banner {
                margin-left: 12px;
                margin-right: 12px;
            }
        }
    </style>
</head>

        <body class="<?php echo (in_array(basename($_SERVER['PHP_SELF']), ['dashboard.php', 'simple_dashboard.php']) || !empty($pembayaran_dashboard_home)) ? 'mobile-no-app-header' : 'mobile-has-app-header'; ?><?php echo !empty($gaji_module_page) ? ' gaji-app' : ''; ?><?php echo !empty($tabungan_module_page) ? ' tabungan-app' : ''; ?><?php echo !empty($show_license_banner) ? ' has-license-banner' : ''; ?>">
<?php
// Notifikasi aksi (flash): pesan sukses/error dari penyimpanan data (modul gaji, dsb)
$__flash_success = isset($_SESSION['success']) ? trim((string)$_SESSION['success']) : '';
$__flash_error   = isset($_SESSION['error']) ? trim((string)$_SESSION['error']) : '';
unset($_SESSION['success'], $_SESSION['error']);
if ($__flash_success !== '' || $__flash_error !== ''):
    $__flash_msg = $__flash_error !== '' ? $__flash_error : $__flash_success;
    $__flash_err = $__flash_error !== '' ? 'true' : 'false';
?>
    <script>
    (function () {
        var msg = <?php echo json_encode($__flash_msg, JSON_UNESCAPED_UNICODE); ?>;
        var isErr = <?php echo $__flash_err; ?>;
        function showFlash() {
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    icon: isErr ? 'error' : 'success',
                    title: isErr ? 'Gagal' : 'Berhasil',
                    text: msg,
                    timer: 3500,
                    showConfirmButton: false
                });
                return;
            }
            var box = document.createElement('div');
            box.className = 'alert alert-' + (isErr ? 'danger' : 'success') + ' alert-dismissible fade show m-3';
            box.setAttribute('role', 'alert');
            box.textContent = msg;
            var target = document.querySelector('.main-content') || document.body;
            target.insertBefore(box, target.firstChild);
        }
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', showFlash);
        } else {
            showFlash();
        }
    })();
    </script>
<?php endif; ?>
    <div id="app">
        <div class="main-wrapper">

            <?php if (!in_array(basename($_SERVER['PHP_SELF']), ['dashboard.php', 'simple_dashboard.php']) && empty($pembayaran_dashboard_home)): ?>
            <!-- Mobile App Page Header (mobile only) -->
            <div class="mobile-app-header d-lg-none">
                <a href="javascript:history.back()" class="mobile-app-back" aria-label="Kembali">
                    <i class="fas fa-arrow-left"></i>
                </a>
                <div class="mobile-app-title"><?php echo htmlspecialchars(trim(!empty($page_title) ? $page_title : 'Sistem Informasi Madrasah')); ?></div>
            </div>
            <?php endif; ?>
            
            <div class="navbar-bg"></div>
            <nav class="navbar navbar-expand-lg main-navbar">
                <div class="mr-auto"></div>
                <ul class="navbar-nav mr-auto">
                    <!-- Academic Year and Semester Info -->
                    <li class="nav-item d-none d-lg-flex align-items-center">
                        <div class="text-white small font-weight-bold">
                            <span class="mr-2"><?php echo htmlspecialchars($school_profile['tahun_ajaran'] ?? '-'); ?></span>
                            <span class="mx-2">|</span>
                            <span><?php echo htmlspecialchars($school_profile['semester'] ?? '-'); ?></span>
                        </div>
                    </li>
                    <!-- Date and Time Info -->
                    <li class="nav-item d-none d-lg-flex align-items-center ml-2">
                        <div class="text-white small font-weight-bold">
                            <i class="far fa-calendar-alt mr-1"></i>
                            <span id="header-date-time"></span>
                        </div>
                        <script>
                            function updateHeaderDateTime() {
                                const now = new Date();
                                const timeOptions = { hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false };
                                const pad = (n) => String(n).padStart(2, '0');
                                const hariList = ['Minggu','Senin','Selasa','Rabu','Kamis','Jumat','Sabtu'];
                                const bulanList = ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
                                const dateStr = `${hariList[now.getDay()]}, ${now.getDate()} ${bulanList[now.getMonth()]} ${now.getFullYear()}`;
                                const timeStr = now.toLocaleTimeString('id-ID', timeOptions).replace(/\./g, ':');
                                const headerDt = document.getElementById('header-date-time');
                                if (headerDt) headerDt.textContent = `${dateStr} - ${timeStr}`;
                                const mobileDate = document.getElementById('wb-date');
                                if (mobileDate) mobileDate.textContent = dateStr;
                                const mobileTime = document.getElementById('wb-time');
                                if (mobileTime) mobileTime.textContent = timeStr;
                            }
                            setInterval(updateHeaderDateTime, 1000);
                            document.addEventListener('DOMContentLoaded', updateHeaderDateTime);
                        </script>
                    </li>
                </ul>
                <ul class="navbar-nav navbar-right">
                    
                    <?php if (getUserLevel() === 'siswa'): ?>
                    <li class="dropdown dropdown-list-toggle d-none d-lg-block">
                        <a href="#" data-toggle="dropdown" class="nav-link nav-link-lg nav-msg-toggle notification-toggle <?php echo $student_total_notif_count > 0 ? 'beep' : ''; ?>" title="Notifikasi Siswa">
                            <i class="far fa-bell"></i>
                            <?php if ($student_total_notif_count > 0): ?>
                                <span class="notif-count-badge nav-msg-count" data-count="<?php echo (int)$student_total_notif_count; ?>"><?php echo $student_total_notif_count > 99 ? '99+' : (string)$student_total_notif_count; ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-list dropdown-menu-right modern-notif-dropdown">
                            <div class="dropdown-header">
                                <span>Notifikasi &amp; Tugas</span>
                                <div class="header-actions">
                                    <a href="#" id="mark-all-read-siswa" class="text-small">Tandai semua dibaca</a>
                                    <?php if ($student_pending_task_count > 0): ?>
                                        <span class="text-muted">&bull;</span>
                                        <a href="../siswa/tugas.php" class="text-small"><i class="fas fa-tasks mr-1"></i>Tugas</a>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <?php
                            $n_st_nav = count($student_notifications);
                            $st_list_h = $n_st_nav <= 0 ? 'height:auto;max-height:140px;' : 'height:auto;max-height:380px;';
                            // Peta pesan untuk lookup JS tanpa inline JSON besar (anti pecah kutip).
                            $student_msg_map = [];
                            foreach ($student_notifications as $sn) {
                                if (($sn['type'] ?? '') === 'message') {
                                    $md = $sn['data'];
                                    $student_msg_map[($md['msg_type'] ?? 'ortu') . '-' . ($md['id'] ?? 0)] = $md;
                                }
                            }
                            $has_task_nav = $student_pending_task_count > 0;
                            $has_msg_nav = $student_unread_msg_count >= 0 && count($student_msg_map) > 0;
                            ?>
                            <script>
                            window.studentMsgMap = Object.assign(window.studentMsgMap || {}, <?= json_encode($student_msg_map, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
                            window.studentPendingTaskCount = <?= (int)$student_pending_task_count ?>;
                            </script>
                            <div class="dropdown-list-content dropdown-list-icons navbar-notifikasi-scroll modern-notif-scroll" style="<?= $st_list_h ?>">
                                <?php if ($n_st_nav > 0): ?>
                                    <?php if ($has_task_nav): ?>
                                        <div class="px-3 pt-2 pb-1 text-muted small font-weight-bold">Tugas belum dikumpulkan (hilang setelah dikumpulkan)</div>
                                    <?php endif; ?>
                                    <?php foreach ($student_notifications as $snotif): ?>
                                        <?php if ($snotif['type'] === 'task'): ?>
                                            <?php $tk = $snotif['data']; ?>
                                            <a href="../siswa/tugas.php" class="dropdown-item modern-notif-item nav-task-item is-read">
                                                <div class="dropdown-item-icon bg-warning text-white">
                                                    <i class="fas fa-tasks"></i>
                                                </div>
                                                <div class="dropdown-item-desc">
                                                    <span class="font-weight-bold text-dark">
                                                        Tugas: <?= htmlspecialchars($tk['judul']) ?>
                                                    </span>
                                                    <div class="small text-muted"><?= htmlspecialchars($tk['nama_mapel'] ?? '-') ?> &bull; <?= htmlspecialchars($tk['nama_guru'] ?? 'Guru') ?></div>
                                                    <div class="time text-danger font-weight-600"><i class="far fa-clock mr-1"></i>Batas: <?= !empty($tk['deadline']) ? date('d/m/Y H:i', strtotime($tk['deadline'])) : '-' ?></div>
                                                </div>
                                            </a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    <?php if ($has_task_nav && $has_msg_nav): ?>
                                        <div class="px-3 pt-2 pb-1 text-muted small font-weight-bold">Pesan &amp; pengumuman</div>
                                    <?php endif; ?>
                                    <?php foreach ($student_notifications as $snotif): ?>
                                        <?php if ($snotif['type'] !== 'task'): ?>
                                            <?php
                                            $msg = $snotif['data'];
                                            $is_unread = ($msg['status_dibaca'] === 'Belum Dibaca');
                                            $msg_key = ($msg['msg_type'] ?? 'ortu') . '-' . ($msg['id'] ?? 0);
                                            ?>
                                            <a href="#" onclick="openStudentMsgFromNavByKey('<?= htmlspecialchars($msg_key, ENT_QUOTES, 'UTF-8') ?>', this); return false;" class="dropdown-item modern-notif-item nav-msg-item-<?= htmlspecialchars($msg_key) ?> <?= $is_unread ? 'is-unread' : 'is-read' ?>">
                                                <span class="unread-dot"></span>
                                                <div class="dropdown-item-icon bg-info text-white">
                                                    <i class="fas fa-envelope-open-text"></i>
                                                </div>
                                                <div class="dropdown-item-desc">
                                                    <span class="notif-title-text" style="<?= $is_unread ? 'font-weight: 700; color: #111;' : 'font-weight: 400; color: #555;'; ?>">
                                                        <?= htmlspecialchars($msg['judul']); ?>
                                                    </span>
                                                    <div class="small text-muted"><?= htmlspecialchars(mb_strimwidth(strip_tags($msg['isi']), 0, 45, '...')); ?></div>
                                                    <div class="time text-primary"><?= date('d/m/Y', strtotime($msg['tanggal'])); ?> &bull; <?= htmlspecialchars($msg['pengirim'] ?? $msg['nama_guru'] ?? 'Wali / Guru'); ?></div>
                                                </div>
                                            </a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="p-3 text-center text-muted">
                                        Tidak ada notifikasi 24 jam terakhir
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </li>
                    <?php endif; ?>

                    <?php if (in_array(getUserLevel(), ['admin', 'kepala_madrasah', 'tata_usaha', 'guru', 'wali'], true)): ?>
                    <li class="dropdown dropdown-list-toggle d-none d-lg-block">
                        <a href="#" data-toggle="dropdown" class="nav-link nav-link-lg notification-toggle <?php echo $unread_count > 0 ? 'beep' : ''; ?>">
                            <i class="far fa-bell"></i>
                            <?php if ($unread_count > 0): ?>
                                <span class="notif-count-badge" data-count="<?php echo (int)$unread_count; ?>"><?php echo htmlspecialchars($unread_count_label, ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-list dropdown-menu-right modern-notif-dropdown">
                            <div class="dropdown-header">
                                <span>Notifikasi</span>
                                <div class="header-actions">
                                    <a href="#" id="mark-all-read">Tandai semua dibaca</a>
                                </div>
                            </div>
                            <div class="dropdown-list-content dropdown-list-icons navbar-notifikasi-scroll modern-notif-scroll" style="<?= $notif_list_h ?>">
                                <?php if (count($unread_notifs) > 0): ?>
                                    <?php foreach ($unread_notifs as $notif): ?>
                                        <?php
                                            $notif_link = $notif['link'];
                                            if (getUserLevel() === 'kepala_madrasah') {
                                                if ($notif_link === 'absensi_guru.php') {
                                                    $notif_link = 'rekap_absensi_guru.php';
                                                }
                                            }
                                            if (in_array(getUserLevel(), ['guru', 'wali'], true)) {
                                                $notif_link = '../guru/' . ltrim($notif_link, '/');
                                            }
                                            $is_unread_nav = empty($notif['is_read']);
                                        ?>
                                        <a href="#" onclick="readNotification(<?php echo $notif['id']; ?>, '<?php echo $notif_link; ?>', this); return false;" class="dropdown-item modern-notif-item <?php echo $is_unread_nav ? 'is-unread' : 'is-read'; ?>">
                                            <span class="unread-dot"></span>
                                            <div class="dropdown-item-icon bg-primary text-white">
                                                <i class="fas fa-info"></i>
                                            </div>
                                            <div class="dropdown-item-desc">
                                                <span>
                                                    <?php echo htmlspecialchars($notif['message']); ?>
                                                </span>
                                                <div class="time text-primary"><?php echo formatHariTanggalWaktu($notif['created_at']); ?> &bull; <?php echo timeAgo($notif['created_at']); ?></div>
                                            </div>
                                        </a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="p-3 text-center text-muted">
                                        Belum ada aktivitas 24 jam terakhir
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    </li>
                    <?php endif; ?>

                    <?php simad_theme_render_menu(); ?>

                    <li class="dropdown d-none d-lg-block">
                        <?php
                        // Get user data to display personalized avatar
                        $user_level = getUserLevel();
                        
                        if ($user_level === 'guru' || $user_level === 'wali') {
                            // For guru/wali, get teacher data to show teacher avatar
                            $current_user = null;
                            $display_name = '';
                            
                            // First, try to get by nama_guru from session (most reliable)
                            if (isset($_SESSION['nama_guru']) && !empty($_SESSION['nama_guru'])) {
                                $teacher_stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE nama_guru = ?");
                                $teacher_stmt->execute([$_SESSION['nama_guru']]);
                                $current_user = $teacher_stmt->fetch(PDO::FETCH_ASSOC);
                                $display_name = $_SESSION['nama_guru'];
                            }
                            
                            // If not found, try to get by user_id (id_guru)
                            if (!$current_user && isset($_SESSION['user_id'])) {
                                $teacher_stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
                                $teacher_stmt->execute([$_SESSION['user_id']]);
                                $current_user = $teacher_stmt->fetch(PDO::FETCH_ASSOC);
                                if ($current_user) {
                                    $display_name = $current_user['nama_guru'];
                                }
                            }
                            
                            // If still not found, try by NUPTK (username might be NUPTK)
                            if (!$current_user && isset($_SESSION['username'])) {
                                $teacher_stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE nuptk = ?");
                                $teacher_stmt->execute([$_SESSION['username']]);
                                $current_user = $teacher_stmt->fetch(PDO::FETCH_ASSOC);
                                if ($current_user) {
                                    $display_name = $current_user['nama_guru'];
                                }
                            }
                            
                            // Fallback: use nama_guru from session or username
                            if (empty($display_name)) {
                                $display_name = $_SESSION['nama_guru'] ?? $_SESSION['username'] ?? 'User';
                            }
                            
                            $avatar_html = getTeacherAvatarImage($current_user ?? ['nama_guru' => $display_name], 30);
                        } elseif ($user_level === 'siswa') {
                            // Siswa logic
                            $display_name = $_SESSION['nama_siswa'] ?? $_SESSION['username'] ?? 'Siswa';
                            // Use generic avatar or student avatar if available
                            $avatar_html = '<img alt="image" src="../assets/img/avatar/avatar-1.png" class="rounded-circle mr-1">'; 
                        } else {
                            // For admin, get user data
                            $user_stmt = $pdo->prepare("SELECT * FROM tb_pengguna WHERE username = ?");
                            $user_stmt->execute([$_SESSION['username']]);
                            $current_user = $user_stmt->fetch(PDO::FETCH_ASSOC);
                            
                            $avatar_html = getUserAvatarImage($current_user ?? ['username' => $_SESSION['username']], 30);
                            $display_name = ($current_user && !empty($current_user['nama'])) ? $current_user['nama'] : $_SESSION['username'];
                        }
                        ?>
                        <a href="#" data-toggle="dropdown" class="nav-link dropdown-toggle nav-link-lg nav-link-user">
                            <?php echo $avatar_html; ?>
                            <div class="d-none d-lg-inline-block"><?php echo htmlspecialchars($display_name); ?></div>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right user-dropdown-menu">
                            <?php if (getUserLevel() === 'siswa'): ?>
                            <a href="profil.php" class="dropdown-item has-icon">
                                <i class="fas fa-user-circle"></i> Profil Saya
                            </a>
                            <div class="dropdown-divider"></div>
                            <?php endif; ?>
                            <?php if (getUserLevel() === 'admin'): ?>
                            <a href="#" id="btn-toggle-self-update" class="dropdown-item has-icon <?php echo APP_SELF_UPDATE_ENABLED ? 'text-warning' : 'text-muted'; ?>" data-enabled="<?php echo APP_SELF_UPDATE_ENABLED ? '1' : '0'; ?>">
                                <i class="fas <?php echo APP_SELF_UPDATE_ENABLED ? 'fa-toggle-on' : 'fa-toggle-off'; ?>"></i> <?php echo APP_SELF_UPDATE_ENABLED ? 'Nonaktifkan Update Sistem' : 'Aktifkan Update Sistem'; ?>
                            </a>
                            <a href="#" id="btn-perbarui-aplikasi" class="dropdown-item has-icon text-primary">
                                <i class="fas fa-sync-alt"></i> Update Sistem
                            </a>
                            <div class="dropdown-divider"></div>
                            <?php endif; ?>
                            <a href="#" onclick="confirmLogout('../logout.php?level=<?php echo getUserLevel(); ?>'); return false;" class="dropdown-item has-icon text-danger">
                                <i class="fas fa-sign-out-alt"></i> Logout
                            </a>
                        </div>
                    </li>
                </ul>
            </nav>

            <?php if (!empty($show_license_banner)): ?>
            <?php
                $renewal_days_overdue = is_array($feature_renewal) ? (int) ($feature_renewal['days_overdue'] ?? 0) : 0;
                $renewal_days_label = $renewal_days_overdue > 0 ? ($renewal_days_overdue . ' hari') : 'hari ini';
                $trial_restricted = is_array($feature_trial) && (string) ($feature_trial['phase'] ?? '') === 'restricted';
                $banner_danger = $renewal_locked || ($trial_restricted && !$renewal_expired);
            ?>
            <div class="simad-license-banner alert <?php echo $banner_danger ? 'alert-danger' : 'alert-warning'; ?> d-flex align-items-center justify-content-between flex-wrap gap-2">
                <div>
                    <?php if ($renewal_locked): ?>
                        <i class="fas fa-lock mr-2"></i>
                        Masa aktif lisensi berakhir <strong><?php echo htmlspecialchars($renewal_days_label, ENT_QUOTES, 'UTF-8'); ?></strong> lalu dan melewati masa tenggang. SIMAD <strong>terkunci</strong> sampai lisensi diperpanjang.
                    <?php elseif ($renewal_expired): ?>
                        <i class="fas fa-hourglass-half mr-2"></i>
                        Masa aktif lisensi berakhir <strong><?php echo htmlspecialchars($renewal_days_label, ENT_QUOTES, 'UTF-8'); ?></strong> lalu. Masa tenggang tersisa <strong><?php echo (int) $renewal_grace_days_left; ?> hari</strong>. Perpanjang sekarang sebelum input data dinonaktifkan.
                    <?php elseif ($trial_restricted): ?>
                        <i class="fas fa-lock mr-2"></i>
                        Masa uji berakhir. SIMAD berjalan <strong>mode baca saja</strong>: data tetap bisa dilihat, dicetak, dan diekspor, tetapi input/ubah/hapus dinonaktifkan sampai lisensi diaktivasi.
                    <?php else: ?>
                        <i class="fas fa-hourglass-half mr-2"></i>
                        Masa uji SIMAD tersisa <strong><?php echo (int) $feature_trial['days_left']; ?> hari</strong>. Aktivasi lisensi sebelum masa uji berakhir agar input data tetap berjalan.
                    <?php endif; ?>
                </div>
                <a href="<?php echo htmlspecialchars(app_url('/admin/lisensi.php'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm <?php echo $banner_danger ? 'btn-danger' : 'btn-warning'; ?>">
                    <?php echo $renewal_expired ? 'Perpanjang Lisensi' : 'Aktivasi Lisensi'; ?>
                </a>
            </div>
            <?php endif; ?>

            <script>
            document.addEventListener('DOMContentLoaded', function() {
                const updateCsrfToken = <?php echo json_encode(appCsrfToken()); ?>;
                const btnToggleUpdate = document.getElementById('btn-toggle-self-update');
                const btnUpdate = document.getElementById('btn-perbarui-aplikasi');
                let selfUpdateEnabled = btnToggleUpdate ? btnToggleUpdate.getAttribute('data-enabled') === '1' : false;

                function isLocalHost() {
                    var host = location.hostname;
                    return host === 'localhost' || host === '127.0.0.1' || host === '::1'
                        || host.endsWith('.test') || host.endsWith('.local');
                }

                function refreshUpdateToggle(enabled) {
                    selfUpdateEnabled = enabled;
                    if (!btnToggleUpdate) return;
                    btnToggleUpdate.setAttribute('data-enabled', enabled ? '1' : '0');
                    btnToggleUpdate.classList.toggle('text-warning', enabled);
                    btnToggleUpdate.classList.toggle('text-muted', !enabled);
                    btnToggleUpdate.innerHTML = enabled
                        ? '<i class="fas fa-toggle-on"></i> Nonaktifkan Update Sistem'
                        : '<i class="fas fa-toggle-off"></i> Aktifkan Update Sistem';
                }

                if (btnToggleUpdate) {
                    btnToggleUpdate.addEventListener('click', function(e) {
                        e.preventDefault();
                        const nextEnabled = !selfUpdateEnabled;
                        Swal.fire({
                            title: nextEnabled ? 'Aktifkan Update Sistem?' : 'Nonaktifkan Update Sistem?',
                            text: nextEnabled ? 'Aktifkan hanya saat maintenance.' : 'Update dari web akan dikunci kembali.',
                            icon: nextEnabled ? 'warning' : 'question',
                            showCancelButton: true,
                            confirmButtonColor: nextEnabled ? '#f59e0b' : (getComputedStyle(document.documentElement).getPropertyValue('--simad-primary').trim() || '#6777ef'),
                            cancelButtonColor: '#6c757d',
                            confirmButtonText: nextEnabled ? 'Ya, Aktifkan' : 'Ya, Nonaktifkan',
                            cancelButtonText: 'Batal'
                        }).then((result) => {
                            if (!result.isConfirmed) return;

                            $.ajax({
                                url: 'perbarui_aplikasi.php',
                                type: 'POST',
                                data: { action: 'set_self_update', enabled: nextEnabled ? '1' : '0', csrf_token: updateCsrfToken },
                                dataType: 'json',
                                success: function(response) {
                                    if (response.success) {
                                        refreshUpdateToggle(!!response.enabled);
                                        Swal.fire({ icon: 'success', title: 'Berhasil', text: response.message });
                                    } else {
                                        Swal.fire({ icon: 'error', title: 'Gagal', text: response.message });
                                    }
                                },
                                error: function() {
                                    Swal.fire({ icon: 'error', title: 'Error', text: 'Gagal menyimpan pengaturan update.' });
                                }
                            });
                        });
                    });
                }

                if (btnUpdate) {
                    btnUpdate.addEventListener('click', function(e) {
                        e.preventDefault();

                        Swal.fire({
                            title: 'Update Sistem Sekarang?',
                            text: 'Aplikasi akan diperbarui ke versi terbaru.',
                            icon: 'warning',
                            showCancelButton: true,
                            confirmButtonColor: '#3085d6',
                            cancelButtonColor: '#6c757d',
                            confirmButtonText: 'Ya, Update',
                            cancelButtonText: 'Batal'
                        }).then((result) => {
                            if (!result.isConfirmed) return;
                            runUpdateProcess();
                        });
                    });
                }

                // Auto-check update on page load (hosting only, skip local)
                <?php if (getUserLevel() === 'admin'): ?>
                (function checkUpdate() {
                    if (isLocalHost()) return;
                    $.ajax({
                        url: 'perbarui_aplikasi.php',
                        type: 'POST',
                        data: { action: 'check_update', csrf_token: updateCsrfToken },
                        dataType: 'json',
                        timeout: 15000,
                        success: function(res) {
                            if (!res.success || !res.update_available || !res.release) return;
                            var release = res.release || {};
                            if (!release.release_id && !release.version) return;
                            var versionText = release.version ? 'v' + release.version : 'baru';
                            var releaseName = release.name ? String(release.name) : '';
                            // Selalu tampilkan konfirmasi selama Superadmin membuka
                            // rilis yang belum terpasang. Jangan simpan status "Nanti"
                            // di localStorage karena membuat notifikasi rilis baru diam saja.
                            Swal.fire({
                                title: 'Pembaruan Tersedia!',
                                html: '<div style="font-size:14px;line-height:1.55">Versi <b>' + versionText + '</b> telah tersedia.'
                                    + (releaseName ? '<br><span style="color:#64748b">' + releaseName.replace(/[<>&]/g, '') + '</span>' : '')
                                    + '<br><br>Pasang pembaruan sekarang?</div>',
                                icon: 'info',
                                showCancelButton: true,
                                confirmButtonColor: '#3085d6',
                                cancelButtonColor: '#6c757d',
                                confirmButtonText: 'Ya, Update!',
                                cancelButtonText: 'Nanti'
                            }).then((result) => {
                                if (result.isConfirmed) {
                                    runUpdateProcess();
                                }
                            });
                        }
                    });
                })();
                <?php endif; ?>

                function runUpdateProcess() {
                    function doUpdate() {
                        Swal.fire({
                            title: 'Sedang Update...',
                            text: 'Mohon tunggu sebentar.',
                            allowOutsideClick: false,
                            didOpen: () => { Swal.showLoading(); }
                        });

                        $.ajax({
                            url: 'perbarui_aplikasi.php',
                            type: 'POST',
                            data: { action: 'update_app', csrf_token: updateCsrfToken },
                            dataType: 'json',
                            success: function(response) {
                                if (response.success) {
                                    selfUpdateEnabled = false;
                                    if (btnToggleUpdate) {
                                        btnToggleUpdate.setAttribute('data-enabled', '0');
                                        btnToggleUpdate.classList.toggle('text-warning', false);
                                        btnToggleUpdate.classList.toggle('text-muted', true);
                                        btnToggleUpdate.innerHTML = '<i class="fas fa-toggle-off"></i> Aktifkan Update Sistem';
                                    }
                                    Swal.fire({
                                        icon: 'success',
                                        title: 'Berhasil!',
                                        text: response.message,
                                        allowOutsideClick: false,
                                        allowEscapeKey: false,
                                        confirmButtonText: 'OK'
                                    }).then((result) => {
                                        if (result.isConfirmed) {
                                            window.location.reload();
                                        }
                                    });
                                } else {
                                    Swal.fire({ icon: 'error', title: 'Gagal Update', text: response.message });
                                }
                            },
                            error: function(xhr, status, error) {
                                var msg = 'Kesalahan sistem saat update.';
                                if (xhr.responseJSON && xhr.responseJSON.message) {
                                    msg = xhr.responseJSON.message;
                                } else if (xhr.responseText) {
                                    try {
                                        var pj = JSON.parse(xhr.responseText);
                                        if (pj.message) msg = pj.message;
                                    } catch(e) {
                                        var clean = xhr.responseText.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
                                        if (clean.length > 0) {
                                            msg = clean.substring(0, 300);
                                        }
                                    }
                                } else if (status === 'timeout') {
                                    msg = 'Waktu permintaan habis (timeout). Server hosting memerlukan waktu lebih lama.';
                                }
                                Swal.fire({ icon: 'error', title: 'Error Update', text: msg });
                            }
                        });
                    }

                    if (!selfUpdateEnabled && !isLocalHost()) {
                        $.ajax({
                            url: 'perbarui_aplikasi.php',
                            type: 'POST',
                            data: { action: 'set_self_update', enabled: '1', csrf_token: updateCsrfToken },
                            dataType: 'json',
                            success: function(res) {
                                if (res.success) {
                                    selfUpdateEnabled = true;
                                    if (btnToggleUpdate) {
                                        btnToggleUpdate.setAttribute('data-enabled', '1');
                                        btnToggleUpdate.classList.toggle('text-warning', true);
                                        btnToggleUpdate.classList.toggle('text-muted', false);
                                        btnToggleUpdate.innerHTML = '<i class="fas fa-toggle-on"></i> Nonaktifkan Update Sistem';
                                    }
                                    doUpdate();
                                } else {
                                    Swal.fire({ icon: 'error', title: 'Gagal', text: res.message });
                                }
                            },
                            error: function() {
                                Swal.fire({ icon: 'error', title: 'Error', text: 'Gagal mengaktifkan update.' });
                            }
                        });
                    } else {
                        doUpdate();
                    }
                }
            });
            </script>


            <?php if (in_array(getUserLevel(), ['admin', 'kepala_madrasah', 'tata_usaha', 'guru', 'wali'], true)): ?>
            <!-- Mobile Notification Modal (dibuka dari lonceng navbar; tombol melayang dihapus) -->
            <div class="modal fade" id="mobileNotificationModal" tabindex="-1" role="dialog" aria-labelledby="mobileNotificationModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="mobileNotificationModalLabel"><?= in_array(getUserLevel(), ['guru', 'wali'], true) ? 'Tugas Dikumpulkan' : 'Notifikasi' ?></h5>
                            <div class="ml-auto">
                                <a href="#" id="mark-all-read-mobile" class="text-small">Tandai semua dibaca</a>
                            </div>
                            <button type="button" class="close ml-2" data-dismiss="modal" aria-label="Close">
                                <span aria-hidden="true">&times;</span>
                            </button>
                        </div>
                        <div class="modal-body p-0" style="overflow:hidden;max-height:70vh;">
                            <?php
                            $n_notif_mob = count($unread_notifs);
                            $notif_mob_h = $n_notif_mob <= 0 ? 'height:auto;max-height:180px;overflow:hidden;' : 'max-height:calc(70vh - 2px);overflow-y:auto;overflow-x:hidden;overscroll-behavior:contain;scroll-behavior:smooth;scrollbar-width:thin;scrollbar-color:#b9c4d8 transparent;';
                            ?>
                            <div class="list-group list-group-flush modern-notif-scroll" style="<?= $notif_mob_h ?>;scrollbar-width:thin;">
                                <?php if (count($unread_notifs) > 0): ?>
                                    <?php foreach ($unread_notifs as $notif): ?>
                                        <?php
                                            $notif_link = $notif['link'];
                                            if (getUserLevel() === 'kepala_madrasah') {
                                                if ($notif_link === 'absensi_guru.php') {
                                                    $notif_link = 'rekap_absensi_guru.php';
                                                }
                                            }
                                            if (in_array(getUserLevel(), ['guru', 'wali'], true)) {
                                                $notif_link = '../guru/' . ltrim($notif_link, '/');
                                            }
                                        ?>
                                        <?php $is_unread_m = empty($notif['is_read']); ?>
                                        <a href="#" onclick="readNotification(<?php echo $notif['id']; ?>, '<?php echo $notif_link; ?>', this); return false;" class="list-group-item list-group-item-action modern-notif-item <?php echo $is_unread_m ? 'is-unread' : 'is-read'; ?>">
                                            <span class="unread-dot"></span>
                                            <span style="flex:1;">
                                                <span class="d-flex w-100 justify-content-between">
                                                    <span class="mb-1 text-primary"><i class="fas fa-info-circle mr-1"></i> Info</span>
                                                    <small class="text-muted"><?php echo formatHariTanggalWaktu($notif['created_at']); ?> &bull; <?php echo timeAgo($notif['created_at']); ?></small>
                                                </span>
                                                <span class="mb-1 d-block"><?php echo htmlspecialchars($notif['message']); ?></span>
                                            </span>
                                        </a>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="p-4 text-center text-muted">
                                        <i class="far fa-bell-slash fa-3x mb-3"></i><br>
                                        Belum ada aktivitas 24 jam terakhir
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary btn-block" data-dismiss="modal">Tutup</button>
                        </div>
                    </div>
                </div>
            </div>
            
            <script>
            document.addEventListener('DOMContentLoaded', function() {
                // Handle mobile mark all read
                const markAllReadMobile = document.getElementById('mark-all-read-mobile');
                if(markAllReadMobile) {
                    markAllReadMobile.addEventListener('click', function(e) {
                        e.preventDefault();
                        // Use jQuery as existing project uses it
                        if(typeof $ !== 'undefined') {
                            $.ajax({
                                url: '../admin/mark_notification_read.php',
                                type: 'POST',
                                data: { action: 'mark_all' },
                                success: function(response) {
                                    window.location.reload();
                                }
                            });
                        }
                    });
                }
            });
            </script>
            <?php endif; ?>
            <?php if (getUserLevel() === 'siswa'): ?>
            <!-- Mobile Student Notification Modal (dibuka dari lonceng navbar siswa) -->
            <div class="modal fade" id="mobileNotificationModal" tabindex="-1" role="dialog" aria-labelledby="mobileNotificationModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="mobileNotificationModalLabel"><i class="far fa-bell text-warning mr-2"></i>Notifikasi &amp; Tugas</h5>
                            <div class="ml-auto mr-2">
                                <a href="#" id="mark-all-read-siswa-mobile" class="text-small mr-2">Tandai semua dibaca</a>
                                <?php if ($student_pending_task_count > 0): ?>
                                    <a href="../siswa/tugas.php" class="text-small"><i class="fas fa-tasks mr-1"></i>Tugas</a>
                                <?php endif; ?>
                            </div>
                            <button type="button" class="close ml-1" data-dismiss="modal" aria-label="Close">
                                <span aria-hidden="true">&times;</span>
                            </button>
                        </div>
                        <div class="modal-body p-0">
                            <?php
                            $n_st_mob = count($student_notifications);
                            $st_mob_h = $n_st_mob <= 0 ? 'height:auto;max-height:140px;overflow:hidden;' : 'height:auto;max-height:420px;overflow-y:auto;overflow-x:hidden;';
                            ?>
                            <div class="dropdown-list-content dropdown-list-icons modern-notif-scroll" style="<?= $st_mob_h ?>">
                                <?php if ($n_st_mob > 0): ?>
                                    <?php if ($student_pending_task_count > 0): ?>
                                        <div class="px-3 pt-2 pb-1 text-muted small font-weight-bold">Tugas belum dikumpulkan</div>
                                    <?php endif; ?>
                                    <?php foreach ($student_notifications as $snotif): ?>
                                        <?php if ($snotif['type'] === 'task'): ?>
                                            <?php $tk = $snotif['data']; ?>
                                            <a href="../siswa/tugas.php" class="dropdown-item modern-notif-item nav-task-item is-read">
                                                <div class="dropdown-item-icon bg-warning text-white">
                                                    <i class="fas fa-tasks"></i>
                                                </div>
                                                <div class="dropdown-item-desc">
                                                    <span class="font-weight-bold text-dark">
                                                        Tugas: <?= htmlspecialchars($tk['judul']) ?>
                                                    </span>
                                                    <div class="small text-muted"><?= htmlspecialchars($tk['nama_mapel'] ?? '-') ?> &bull; <?= htmlspecialchars($tk['nama_guru'] ?? 'Guru') ?></div>
                                                    <div class="time text-danger font-weight-600"><i class="far fa-clock mr-1"></i>Batas: <?= !empty($tk['deadline']) ? date('d/m/Y H:i', strtotime($tk['deadline'])) : '-' ?></div>
                                                </div>
                                            </a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                    <?php if ($student_pending_task_count > 0 && count($student_msg_map) > 0): ?>
                                        <div class="px-3 pt-2 pb-1 text-muted small font-weight-bold">Pesan &amp; pengumuman</div>
                                    <?php endif; ?>
                                    <?php foreach ($student_notifications as $snotif): ?>
                                        <?php if ($snotif['type'] !== 'task'): ?>
                                            <?php
                                            $msg = $snotif['data'];
                                            $is_unread_m = ($msg['status_dibaca'] === 'Belum Dibaca');
                                            $msg_key_m = ($msg['msg_type'] ?? 'ortu') . '-' . ($msg['id'] ?? 0);
                                            ?>
                                            <a href="#" onclick="$('#mobileNotificationModal').modal('hide'); setTimeout(function(){ openStudentMsgFromNavByKey('<?= htmlspecialchars($msg_key_m, ENT_QUOTES, 'UTF-8') ?>', null); }, 300); return false;" class="dropdown-item modern-notif-item nav-msg-item-<?= htmlspecialchars($msg_key_m) ?> <?= $is_unread_m ? 'is-unread' : 'is-read'; ?>">
                                                <span class="unread-dot"></span>
                                                <div class="dropdown-item-icon bg-info text-white">
                                                    <i class="fas fa-envelope-open-text"></i>
                                                </div>
                                                <div class="dropdown-item-desc">
                                                    <span class="notif-title-text" style="<?= $is_unread_m ? 'font-weight: 700; color: #111;' : 'font-weight: 400; color: #555;'; ?>">
                                                        <?= htmlspecialchars($msg['judul']); ?>
                                                    </span>
                                                    <div class="small text-muted"><?= htmlspecialchars(mb_strimwidth(strip_tags($msg['isi']), 0, 50, '...')); ?></div>
                                                    <div class="time text-primary"><?= date('d/m/Y', strtotime($msg['tanggal'])); ?> &bull; <?= htmlspecialchars($msg['pengirim'] ?? $msg['nama_guru'] ?? 'Wali / Guru'); ?></div>
                                                </div>
                                            </a>
                                        <?php endif; ?>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <div class="p-4 text-center text-muted">
                                        <i class="far fa-bell-slash fa-3x mb-3 text-muted"></i><br>
                                        Tidak ada notifikasi 24 jam terakhir
                                    </div>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="modal-footer p-2">
                            <a href="../siswa/tugas.php" class="btn btn-primary btn-sm flex-fill">Buka Daftar Tugas</a>
                            <button type="button" class="btn btn-secondary btn-sm px-3" data-dismiss="modal">Tutup</button>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <?php include_once __DIR__ . '/sidebar.php'; ?>
