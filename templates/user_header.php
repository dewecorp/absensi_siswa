<?php
// Unified User Header template for all dashboard types (admin, guru, wali)
if (!isset($_SESSION)) {
    session_start();
}

// Include functions and database connection
require_once '../config/database.php';
require_once '../config/functions.php';
require_once __DIR__ . '/theme.php';

// Get school profile
$school_profile = getSchoolProfile($pdo);
$favicon_logo = !empty($school_profile['logo']) ? basename((string)$school_profile['logo']) : 'logo.png';
$favicon_path = __DIR__ . '/../assets/img/' . $favicon_logo;
$favicon_version = is_readable($favicon_path) ? (string)filemtime($favicon_path) : '1';

// Check if user is logged in
if (!isLoggedIn()) {
    redirect('../login.php');
}

// Pre-fetch notifications: guru/wali hanya notif tugas dikumpulkan
$unread_notifs_u = [];
$unread_count_u = 0;
$unread_count_label_u = '0';
if (in_array(getUserLevel(), ['guru', 'wali', 'tata_usaha'], true)) {
    $nav_guru_id_u = function_exists('getCurrentGuruId') ? getCurrentGuruId($pdo) : 0;
    $unread_notifs_u = getTeacherTaskNotifications($pdo, (int)$nav_guru_id_u);
    // Gabung notifikasi kehadiran siswa (audience guru/wali kelas)
    if (function_exists('getAttendanceNotifications')) {
        $unread_notifs_u = array_merge($unread_notifs_u, getAttendanceNotifications($pdo));
        usort($unread_notifs_u, function ($a, $b) {
            return strtotime($b['created_at']) <=> strtotime($a['created_at']);
        });
    }
    foreach ($unread_notifs_u as $n) {
        if (!$n['is_read']) $unread_count_u++;
    }
    $unread_count_label_u = $unread_count_u > 99 ? '99+' : (string)$unread_count_u;
}
// Dropdown modern: selalu tampil 24 jam (sudah dibaca tetap ada), scroll halus max 380px
$n_notif_nav_u = count($unread_notifs_u);
$notif_list_h_u = $n_notif_nav_u <= 0 ? 'height:auto;max-height:140px;overflow:hidden;' : 'max-height:380px;overflow-y:auto;';
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <script>document.documentElement.className += ' js';</script>
    <?php simad_theme_render_init(); ?>
    <meta charset="UTF-8">
    <meta content="width=device-width, initial-scale=1, maximum-scale=1, shrink-to-fit=no" name="viewport">
    <title><?php echo isset($page_title) ? $page_title : 'Dashboard'; ?> | Sistem Informasi Madrasah</title>
    
    <!-- Favicon -->
    <link rel="icon" type="image/png" href="../assets/img/<?php echo htmlspecialchars($favicon_logo, ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">
    <link rel="apple-touch-icon" href="../assets/img/<?php echo htmlspecialchars($favicon_logo, ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars($favicon_version, ENT_QUOTES, 'UTF-8'); ?>">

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
    $_mapp_path_u = __DIR__ . '/../assets/css/mobile-app.css';
    $_mapp_v_u = is_readable($_mapp_path_u) ? (string) filemtime($_mapp_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/mobile-app.css?v=<?php echo htmlspecialchars($_mapp_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance cards CSS -->
    <?php
    $_att_path_u = __DIR__ . '/../assets/css/attendance-cards.css';
    $_att_v_u = is_readable($_att_path_u) ? (string) filemtime($_att_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-cards.css?v=<?php echo htmlspecialchars($_att_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Jadwal seragam cards CSS -->
    <?php
    $_srgg_path_u = __DIR__ . '/../assets/css/seragam-cards.css';
    $_srgg_v_u = is_readable($_srgg_path_u) ? (string) filemtime($_srgg_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/seragam-cards.css?v=<?php echo htmlspecialchars($_srgg_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance daily recap timeline CSS -->
    <?php
    $_att_tl_path_u = __DIR__ . '/../assets/css/attendance-timeline.css';
    $_att_tl_v_u = is_readable($_att_tl_path_u) ? (string) filemtime($_att_tl_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-timeline.css?v=<?php echo htmlspecialchars($_att_tl_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance monthly recap cards CSS -->
    <?php
    $_att_mc_path_u = __DIR__ . '/../assets/css/attendance-cards-monthly.css';
    $_att_mc_v_u = is_readable($_att_mc_path_u) ? (string) filemtime($_att_mc_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-cards-monthly.css?v=<?php echo htmlspecialchars($_att_mc_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Attendance semester recap cards CSS (mobile) -->
    <?php
    $_att_sc_path_u = __DIR__ . '/../assets/css/attendance-cards-semester.css';
    $_att_sc_v_u = is_readable($_att_sc_path_u) ? (string) filemtime($_att_sc_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-cards-semester.css?v=<?php echo htmlspecialchars($_att_sc_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <noscript><style>table#semesterTable, table.semester-card-source, .att-semester-wrap-hidden { display: block !important; }</style></noscript>
    <!-- Attendance student detail (per siswa) cards CSS (mobile) -->
    <?php
    $_att_sd_path_u = __DIR__ . '/../assets/css/attendance-student-detail.css';
    $_att_sd_v_u = is_readable($_att_sd_path_u) ? (string) filemtime($_att_sd_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/attendance-student-detail.css?v=<?php echo htmlspecialchars($_att_sd_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Quick actions mobile app CSS -->
    <?php
    $_qa_path_u = __DIR__ . '/../assets/css/quick-actions-app.css';
    $_qa_v_u = is_readable($_qa_path_u) ? (string) filemtime($_qa_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/quick-actions-app.css?v=<?php echo htmlspecialchars($_qa_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Dashboard app cards CSS -->
    <?php
    $_dac_path_u = __DIR__ . '/../assets/css/dashboard-app-cards.css';
    $_dac_v_u = is_readable($_dac_path_u) ? (string) filemtime($_dac_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/dashboard-app-cards.css?v=<?php echo htmlspecialchars($_dac_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Gaji Mobile App CSS -->
    <?php
    $_gaji_css_path_u = __DIR__ . '/../assets/css/gaji-app.css';
    $_gaji_css_v_u = is_readable($_gaji_css_path_u) ? (string) filemtime($_gaji_css_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/gaji-app.css?v=<?php echo htmlspecialchars($_gaji_css_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <?php if (!empty($gaji_module_page)): ?>
    <!-- Modul Gaji: helper tampilan mobile app (tabel jadi kartu di layar kecil) -->
    <?php
    $_gaji_js_path_u = __DIR__ . '/../assets/js/gaji-app.js';
    $_gaji_js_v_u = is_readable($_gaji_js_path_u) ? (string) filemtime($_gaji_js_path_u) : '1';
    ?>
    <script defer src="../assets/js/gaji-app.js?v=<?php echo htmlspecialchars($_gaji_js_v_u, ENT_QUOTES, 'UTF-8'); ?>"></script>
    <?php endif; ?>
    <!-- RAB Mobile App CSS -->
    <?php
    $_rab_css_path_u = __DIR__ . '/../assets/css/rab-app.css';
    $_rab_css_v_u = is_readable($_rab_css_path_u) ? (string) filemtime($_rab_css_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/rab-app.css?v=<?php echo htmlspecialchars($_rab_css_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Nilai Harian Mobile App CSS -->
    <?php
    $_nh_css_path_u = __DIR__ . '/../assets/css/nilai-harian-app.css';
    $_nh_css_v_u = is_readable($_nh_css_path_u) ? (string) filemtime($_nh_css_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/nilai-harian-app.css?v=<?php echo htmlspecialchars($_nh_css_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Toastr Library -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.css">
    <script src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.js"></script>

    <!-- Attendance auto-save JS -->
    <?php
    $_attjs_path_u = __DIR__ . '/../assets/js/attendance-autosave.js';
    $_attjs_v_u = is_readable($_attjs_path_u) ? (string) filemtime($_attjs_path_u) : '1';
    ?>
    <script src="../assets/js/attendance-autosave.js?v=<?php echo htmlspecialchars($_attjs_v_u, ENT_QUOTES, 'UTF-8'); ?>"></script>
    
    <!-- Additional CSS for this specific page -->
    <?php if (isset($css_page) && is_array($css_page)): ?>
        <?php foreach ($css_page as $css): ?>
            <style><?php echo $css; ?></style>
        <?php endforeach; ?>
    <?php endif; ?>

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
        /* Chip tanggal & jam ala mobile app */
        .wb-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 12px;
            border-radius: 999px;
            font-size: 0.85rem;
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
        /* Tombol status kehadiran: teks selalu satu baris agar konsisten */
        @media (max-width: 575.98px) {
            #attendanceFormReg .btn,
            #attendanceForm .btn {
                white-space: nowrap;
                padding-left: 2px !important;
                padding-right: 2px !important;
            }
            #attendanceFormReg .btn span,
            #attendanceForm .btn span {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                white-space: nowrap;
            }
            .selectgroup-button {
                white-space: nowrap;
            }
            .selectgroup-button i {
                margin-right: 4px;
            }
        }
        @media (max-width: 374.98px) {
            #attendanceFormReg .btn span,
            #attendanceForm .btn span {
                font-size: .72rem;
            }
        }
        /* Data identitas di hero: 2 kolom rapi saat mobile */
        @media (max-width: 767.98px) {
            .hero .row .col-auto {
                flex: 0 0 50%;
                max-width: 50%;
                padding-left: 8px;
                padding-right: 8px;
                margin-bottom: 14px;
            }
            .hero .row .col-auto > div:last-child {
                word-break: normal;
                overflow-wrap: break-word;
                font-size: .9rem;
                line-height: 1.35;
            }
            /* Angka panjang (NUPTK) tetap boleh pecah per huruf */
            .hero .row .col-auto:first-child > div:last-child {
                word-break: break-all;
            }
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

        /* Responsive Breakpoints */

        /* Mobile (<= 575px) */
        @media (max-width: 575.98px) {
            .mobile-header {
                padding: 10px 15px;
            }
            .mobile-header-title {
                flex: 1 1 auto;
                min-width: 0;
            }
            .mobile-header-title .mobile-app-name,
            .mobile-header-title .mobile-school-name {
                white-space: nowrap;
                overflow: hidden;
                text-overflow: ellipsis;
                display: block;
            }
            .mobile-header-date {
                flex: 0 0 auto;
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
        .notification-toggle { position: relative; }

        /* Navbar Styling - High Contrast White Text with Clean Frosted Glass Frame (Konsisten dengan header.php) */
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
    </style>

    <!-- Gaya tombol global: satu sumber untuk semua halaman (dimuat paling akhir) -->
    <?php
    $_btn_css_path_u = __DIR__ . '/../assets/css/buttons-global.css';
    $_btn_css_v_u = is_readable($_btn_css_path_u) ? (string) filemtime($_btn_css_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/buttons-global.css?v=<?php echo htmlspecialchars($_btn_css_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Tema warna: variabel dan komponen pemilih (dimuat paling akhir) -->
    <?php
    $_theme_css_path_u = __DIR__ . '/../assets/css/theme.css';
    $_theme_css_v_u = is_readable($_theme_css_path_u) ? (string) filemtime($_theme_css_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/theme.css?v=<?php echo htmlspecialchars($_theme_css_v_u, ENT_QUOTES, 'UTF-8'); ?>">
    <!-- Gaya filter global: bentuk seragam untuk semua kontrol filter (dimuat paling akhir) -->
    <?php
    $_filter_css_path_u = __DIR__ . '/../assets/css/filters-global.css';
    $_filter_css_v_u = is_readable($_filter_css_path_u) ? (string) filemtime($_filter_css_path_u) : '1';
    ?>
    <link rel="stylesheet" href="../assets/css/filters-global.css?v=<?php echo htmlspecialchars($_filter_css_v_u, ENT_QUOTES, 'UTF-8'); ?>">
</head>

<body class="<?php echo in_array(basename($_SERVER['PHP_SELF']), ['dashboard.php', 'simple_dashboard.php']) ? 'mobile-no-app-header' : 'mobile-has-app-header'; ?><?php echo !empty($gaji_module_page) ? ' gaji-app' : ''; ?>">
    <div id="app">
        <div class="main-wrapper">

            <?php if (!in_array(basename($_SERVER['PHP_SELF']), ['dashboard.php', 'simple_dashboard.php'])): ?>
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
                    <?php if (in_array(getUserLevel(), ['guru', 'wali', 'tata_usaha'], true)): ?>
                    <li class="dropdown dropdown-list-toggle">
                        <a href="#" data-toggle="dropdown" class="nav-link nav-link-lg notification-toggle <?php echo $unread_count_u > 0 ? 'beep' : ''; ?>" title="Notifikasi Tugas Dikumpulkan">
                            <i class="far fa-bell"></i>
                            <?php if ($unread_count_u > 0): ?>
                                <span class="notif-count-badge" data-count="<?php echo (int)$unread_count_u; ?>"><?php echo htmlspecialchars($unread_count_label_u, ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        </a>
                        <div class="dropdown-menu dropdown-list dropdown-menu-right modern-notif-dropdown">
                            <div class="dropdown-header">Tugas Dikumpulkan
                                <div class="float-right">
                                    <a href="#" id="mark-all-read">Tandai semua dibaca</a>
                                </div>
                            </div>
                            <div class="dropdown-list-content dropdown-list-icons navbar-notifikasi-scroll modern-notif-scroll" style="<?= $notif_list_h_u ?>">
                                <?php if (count($unread_notifs_u) > 0): ?>
                                    <?php foreach ($unread_notifs_u as $notif): ?>
                                        <?php
                                            $notif_link = $notif['link'];
                                            if (strpos($notif_link, '../') !== 0 && strpos($notif_link, 'http') !== 0) {
                                                $notif_link = '../guru/' . ltrim($notif_link, '/');
                                            }
                                            $is_unread_u = empty($notif['is_read']);
                                        ?>
                                        <a href="#" onclick="readNotification(<?php echo $notif['id']; ?>, '<?php echo $notif_link; ?>', this); return false;" class="dropdown-item modern-notif-item <?php echo $is_unread_u ? 'is-unread' : 'is-read'; ?>">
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
                    <li class="dropdown">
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
                            <div class="d-sm-none d-lg-inline-block"><?php echo htmlspecialchars($display_name); ?></div>
                        </a>
                        <div class="dropdown-menu dropdown-menu-right">
                            <a href="#" onclick="confirmLogoutInline('../logout.php?level=<?php echo getUserLevel(); ?>'); return false;" class="dropdown-item has-icon text-danger">
                                <i class="fas fa-sign-out-alt"></i> Logout
                            </a>
                        </div>
                    </li>
                </ul>
            </nav>
            <?php include_once __DIR__ . '/sidebar.php'; ?>
