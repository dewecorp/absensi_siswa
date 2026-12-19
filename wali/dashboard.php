<?php
require_once '../config/database.php';
require_once '../config/functions.php';

$attendance_times = getAttendanceTimeSettings($pdo);

// Check if user is logged in and has wali level
if (!isAuthorized(['wali'])) {
    redirect('../login.php');
}

// Get school profile
$school_profile = getSchoolProfile($pdo);

// Get teacher information
$teacher = null;
if (isset($_SESSION['login_source']) && $_SESSION['login_source'] == 'tb_guru') {
    // Direct login via NUPTK
    $stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
} elseif (isset($_SESSION['login_source']) && $_SESSION['login_source'] == 'tb_pengguna') {
    // Login via tb_pengguna
    $stmt = $pdo->prepare("SELECT g.* FROM tb_guru g JOIN tb_pengguna p ON g.id_guru = p.id_guru WHERE p.id_pengguna = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
} else {
    // Fallback for sessions without login_source (legacy/existing sessions)
    // Try direct first
    $stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    
    // If not found, try join
    if (!$teacher) {
        $stmt = $pdo->prepare("SELECT g.* FROM tb_guru g JOIN tb_pengguna p ON g.id_guru = p.id_guru WHERE p.id_pengguna = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    }
}

if ($teacher) {
    $teacher_name = $teacher['nama_guru'];
    if (!isset($_SESSION['nama_guru']) || empty($_SESSION['nama_guru'])) {
        $_SESSION['nama_guru'] = $teacher['nama_guru'];
    }
} else {
    $teacher_name = $_SESSION['username'];
}

// Get the class that the wali teaches and all accessible classes
$wali_kelas_stmt = $pdo->prepare("SELECT id_kelas, nama_kelas, wali_kelas FROM tb_kelas WHERE wali_kelas = ?");
$wali_kelas_stmt->execute([$teacher_name]);
$wali_kelas = $wali_kelas_stmt->fetch(PDO::FETCH_ASSOC);

// Get all accessible classes for multi-class wali/guru
$teacher_classes = [];
if ($teacher && !empty($teacher['id_guru'])) {
    $teacher_classes = getTeacherAccessibleClasses($pdo, (int)$teacher['id_guru']);
}
if (empty($teacher_classes) && $wali_kelas) {
    $teacher_classes = [$wali_kelas];
}

// Per-class stats and student list for each class
$class_students = [];
$class_stats = [];
$today = date('Y-m-d');
$student_attendance_table = 'tb_absensi';

foreach ($teacher_classes as $cls) {
    $cid = (int)$cls['id_kelas'];
    
    // Students list with today attendance
    $stStu = $pdo->prepare("
        SELECT s.*, a.keterangan 
        FROM tb_siswa s 
        LEFT JOIN $student_attendance_table a ON s.id_siswa = a.id_siswa AND a.tanggal = ? 
        WHERE s.id_kelas = ? 
        ORDER BY s.nama_siswa ASC
    ");
    $stStu->execute([$today, $cid]);
    $stuList = $stStu->fetchAll(PDO::FETCH_ASSOC);
    $class_students[$cid] = $stuList;

    // Student counts
    $stCount = $pdo->prepare("SELECT COUNT(*) as total, 
                               SUM(CASE WHEN jenis_kelamin = 'L' THEN 1 ELSE 0 END) as total_l,
                               SUM(CASE WHEN jenis_kelamin = 'P' THEN 1 ELSE 0 END) as total_p
                               FROM tb_siswa WHERE id_kelas = ?");
    $stCount->execute([$cid]);
    $cData = $stCount->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'total_l' => 0, 'total_p' => 0];

    $cHadir = 0; $cSakit = 0; $cIzin = 0; $cAlpa = 0; $cBerhalangan = 0;
    foreach ($stuList as $st) {
        $ket = $st['keterangan'] ?? '';
        if ($ket === 'Hadir') $cHadir++;
        elseif ($ket === 'Sakit') $cSakit++;
        elseif ($ket === 'Izin') $cIzin++;
        elseif ($ket === 'Alpa') $cAlpa++;
        elseif ($ket === 'Berhalangan') $cBerhalangan++;
    }

    $class_stats[$cid] = [
        'total_siswa' => (int)($cData['total'] ?? 0),
        'total_l' => (int)($cData['total_l'] ?? 0),
        'total_p' => (int)($cData['total_p'] ?? 0),
        'hadir' => $cHadir,
        'sakit' => $cSakit,
        'izin' => $cIzin,
        'alpa' => $cAlpa,
        'berhalangan' => $cBerhalangan
    ];
}

// Get student count for the wali's primary class
if ($wali_kelas) {
    $primary_cid = (int)$wali_kelas['id_kelas'];
    $total_siswa = $class_stats[$primary_cid]['total_siswa'] ?? 0;
    $total_laki = $class_stats[$primary_cid]['total_l'] ?? 0;
    $total_perempuan = $class_stats[$primary_cid]['total_p'] ?? 0;
} elseif (!empty($teacher_classes)) {
    $first_cid = (int)$teacher_classes[0]['id_kelas'];
    $total_siswa = $class_stats[$first_cid]['total_siswa'] ?? 0;
    $total_laki = $class_stats[$first_cid]['total_l'] ?? 0;
    $total_perempuan = $class_stats[$first_cid]['total_p'] ?? 0;
} else {
    $total_siswa = 0;
    $total_laki = 0;
    $total_perempuan = 0;
}

// Get today's attendance statistics for the wali's primary class
$holiday = isSchoolHoliday($pdo, $today);

// Check if there is a tutoring schedule today (for Grade 6)
$is_grade_6_wali = false;
foreach ($teacher_classes as $cls) {
    $cname = strtoupper($cls['nama_kelas']);
    if (strpos($cname, '6') !== false || strpos($cname, 'VI') !== false) {
        $is_grade_6_wali = true;
        break;
    }
}

// Hanya true jika guru ini punya jadwal les pada tanggal tersebut (bukan sekadar ada jadwal untuk guru lain)
$has_les_schedule = false;
if ($teacher && !empty($teacher['id_guru'])) {
    $stmt_check_sched = $pdo->prepare("SELECT COUNT(*) FROM tb_jadwal_les WHERE tanggal = ? AND id_guru = ?");
    $stmt_check_sched->execute([$today, $teacher['id_guru']]);
    $has_les_schedule = (int)$stmt_check_sched->fetchColumn() > 0;
}

// Get tutoring attendance if schedule exists
$today_les_attendance = null;
if ($has_les_schedule && $teacher && isset($teacher['id_guru'])) {
    $stmt_check_les = $pdo->prepare("SELECT * FROM tb_absensi_les_guru WHERE id_guru = ? AND tanggal = ?");
    $stmt_check_les->execute([$teacher['id_guru'], $today]);
    $today_les_attendance = $stmt_check_les->fetch(PDO::FETCH_ASSOC);
}

// Attendance stats for primary class
$primary_id = $wali_kelas ? (int)$wali_kelas['id_kelas'] : (!empty($teacher_classes) ? (int)$teacher_classes[0]['id_kelas'] : 0);
$jumlah_hadir = $class_stats[$primary_id]['hadir'] ?? 0;
$jumlah_sakit = $class_stats[$primary_id]['sakit'] ?? 0;
$jumlah_izin = $class_stats[$primary_id]['izin'] ?? 0;
$jumlah_alpa = $class_stats[$primary_id]['alpa'] ?? 0;
$jumlah_berhalangan = $class_stats[$primary_id]['berhalangan'] ?? 0;

$attendance_stats = [];
if ($primary_id > 0) {
    $stmt = $pdo->prepare("
        SELECT a.keterangan, COUNT(*) as jumlah 
        FROM $student_attendance_table a 
        JOIN tb_siswa s ON a.id_siswa = s.id_siswa 
        WHERE s.id_kelas = ? AND a.tanggal = ? 
        GROUP BY a.keterangan
    ");
    $stmt->execute([$primary_id, $today]);
    $attendance_stats = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Initialize counts
$jumlah_hadir = 0;
$jumlah_sakit = 0;
$jumlah_izin = 0;
$jumlah_alpa = 0;
$jumlah_berhalangan = 0;
foreach ($attendance_stats as $stat) {
    switch ($stat['keterangan']) {
        case 'Hadir':
            $jumlah_hadir = $stat['jumlah'];
            break;
        case 'Sakit':
            $jumlah_sakit = $stat['jumlah'];
            break;
        case 'Izin':
            $jumlah_izin = $stat['jumlah'];
            break;
        case 'Alpa':
            $jumlah_alpa = $stat['jumlah'];
            break;
        case 'Berhalangan':
            $jumlah_berhalangan = $stat['jumlah'];
            break;
    }
}

// Include Berhalangan from sholat data (siswa putri berhalangan)
if ($wali_kelas) {
    $berhalangan_stmt = $pdo->prepare("
        SELECT COUNT(DISTINCT s.id_siswa) AS jumlah
        FROM tb_sholat sh
        JOIN tb_siswa s ON sh.id_siswa = s.id_siswa
        WHERE s.id_kelas = ? 
          AND sh.tanggal = ? 
          AND sh.status = 'Berhalangan'
    ");
    $berhalangan_stmt->execute([$wali_kelas['id_kelas'], $today]);
    $berhalangan_row = $berhalangan_stmt->fetch(PDO::FETCH_ASSOC);
    $jumlah_berhalangan_sholat = (int)($berhalangan_row['jumlah'] ?? 0);

    if ($jumlah_berhalangan_sholat > $jumlah_berhalangan) {
        $jumlah_berhalangan = $jumlah_berhalangan_sholat;
    }
}

// Get attendance trend data for the current month
$trend_stmt = null;
$attendance_trends = [];

if ($wali_kelas) {
    $trend_stmt = $pdo->prepare(
        "SELECT 
            DATE(a.tanggal) as tanggal,
            SUM(CASE WHEN a.keterangan = 'Hadir' THEN 1 ELSE 0 END) as hadir,
            SUM(CASE WHEN a.keterangan = 'Sakit' THEN 1 ELSE 0 END) as sakit,
            SUM(CASE WHEN a.keterangan = 'Izin' THEN 1 ELSE 0 END) as izin,
            SUM(CASE WHEN a.keterangan = 'Alpa' THEN 1 ELSE 0 END) as alpa,
            SUM(CASE WHEN a.keterangan = 'Berhalangan' THEN 1 ELSE 0 END) as berhalangan
        FROM tb_absensi a
        JOIN tb_siswa s ON a.id_siswa = s.id_siswa
        WHERE s.id_kelas = ? AND a.tanggal >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
        GROUP BY DATE(a.tanggal)
        ORDER BY DATE(a.tanggal) ASC"
    );
    $trend_stmt->execute([$wali_kelas['id_kelas']]);
    $attendance_trends = $trend_stmt->fetchAll(PDO::FETCH_ASSOC);

    // Get Berhalangan trend from tb_sholat to merge with attendance
    $sholat_trend_stmt = $pdo->prepare(
        "SELECT 
            DATE(sh.tanggal) as tanggal,
            COUNT(DISTINCT sh.id_siswa) as berhalangan_sholat
        FROM tb_sholat sh
        JOIN tb_siswa s ON sh.id_siswa = s.id_siswa
        WHERE s.id_kelas = ? 
          AND sh.tanggal >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
          AND sh.status = 'Berhalangan'
        GROUP BY DATE(sh.tanggal)"
    );
    $sholat_trend_stmt->execute([$wali_kelas['id_kelas']]);
    $sholat_trends = $sholat_trend_stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    // Merge sholat trends into attendance trends
    foreach ($attendance_trends as &$trend) {
        $tgl = $trend['tanggal'];
        if (isset($sholat_trends[$tgl])) {
            // Take the higher count (similar to daily logic)
            if ($sholat_trends[$tgl] > $trend['berhalangan']) {
                $trend['berhalangan'] = $sholat_trends[$tgl];
            }
        }
    }
    unset($trend); // break reference
}

// Prepare data for chart
$dates = [];
$hadir_data = [];
$sakit_data = [];
$izin_data = [];
$alpa_data = [];
$berhalangan_data = [];

foreach ($attendance_trends as $trend) {
    $dates[] = $trend['tanggal'] ? date('d M', strtotime($trend['tanggal'])) : '';
    $hadir_data[] = isset($trend['hadir']) ? (int)$trend['hadir'] : 0;
    $sakit_data[] = isset($trend['sakit']) ? (int)$trend['sakit'] : 0;
    $izin_data[] = isset($trend['izin']) ? (int)$trend['izin'] : 0;
    $alpa_data[] = isset($trend['alpa']) ? (int)$trend['alpa'] : 0;
    $berhalangan_data[] = isset($trend['berhalangan']) ? (int)$trend['berhalangan'] : 0;
}

// Convert arrays to JSON-safe format
$dates_json = json_encode($dates);
$hadir_data_json = json_encode($hadir_data);
$sakit_data_json = json_encode($sakit_data);
$izin_data_json = json_encode($izin_data);
$alpa_data_json = json_encode($alpa_data);
$berhalangan_data_json = json_encode($berhalangan_data);

// Calculate total classes taught by this wali (as a teacher)
$total_kelas_ajar = !empty($teacher_classes) ? count($teacher_classes) : 0;

// Background Image
$hero_bg = !empty($school_profile['dashboard_hero_image']) 
    ? '../assets/img/' . $school_profile['dashboard_hero_image'] 
    : '../assets/img/unsplash/eberhard-grossgasteiger-1207565-unsplash.jpg';

// Handle Attendance Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $current_teacher_id = 0;
    if (isset($teacher['id_guru'])) {
        $current_teacher_id = $teacher['id_guru'];
    } elseif (isset($_SESSION['user_id']) && ($_SESSION['level'] == 'guru' || $_SESSION['level'] == 'wali')) {
         $current_teacher_id = $_SESSION['user_id'];
    }
    
    if ($current_teacher_id > 0) {
        $current_date = date('Y-m-d');
        $now_time = date('Y-m-d H:i:s');
        $nama_guru = $_SESSION['nama_guru'] ?? 'Wali Kelas';

        if (isset($_POST['submit_attendance'])) {
            // Time validation for teacher attendance
            if (!isAttendanceTimeAllowed($pdo, 'guru', date('H:i'))) {
                $window_message_wali = json_encode(getAttendanceTimeWindowMessage($pdo, 'guru'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT);
                echo "<script>document.addEventListener('DOMContentLoaded',function(){Swal.fire({title:'Diluar Jam Kehadiran',text:" . $window_message_wali . ",icon:'warning',confirmButtonText:'OK'});});</script>";
            } else {
            $attendance_status = $_POST['attendance_status'];
            $attendance_note = $_POST['attendance_note'] ?? '';
            // Dashboard attendance is ALWAYS regular (tb_absensi_guru)
            // Regular attendance still checks holidays
            $holiday = isSchoolHoliday($pdo, $current_date);
            if ($holiday['is_holiday']) {
                echo "<script>
                    document.addEventListener('DOMContentLoaded', function() {
                        Swal.fire({
                            title: 'Hari Libur',
                            text: 'Kehadiran ditutup pada hari libur: " . addslashes($holiday['name']) . "',
                            icon: 'warning',
                            timer: 4000,
                            showConfirmButton: true
                        });
                    });
                </script>";
                goto after_submission_wali;
            }
            
            // Check if already attended regular
            $check_stmt = $pdo->prepare("SELECT id_absensi FROM tb_absensi_guru WHERE id_guru = ? AND tanggal = ?");
            $check_stmt->execute([$current_teacher_id, $current_date]);
            
            $status_to_save = ucfirst($_POST['attendance_status']);
            $attendance_note = $_POST['attendance_note'] ?? '';
            
            // Late check mengikuti batas jam masuk madrasah (hanya untuk status Hadir)
            $is_late_wali = time() > strtotime(date('Y-m-d') . ' ' . $attendance_times['batas_jam_masuk']);
            $late_note_wali = ($status_to_save === 'Hadir') ? ($is_late_wali ? 'Terlambat' : 'Tepat Waktu') : '';
            $keterangan_wali = trim(implode(' | ', array_filter([$attendance_note, $late_note_wali])));
            $late_text_wali = ($status_to_save === 'Hadir' && $is_late_wali) ? ' Maaf anda terlambat.' : '';
            
            if ($check_stmt->rowCount() > 0) {
                // Update existing
                 $update_stmt = $pdo->prepare("UPDATE tb_absensi_guru SET status = ?, keterangan = ?, waktu_input = ? WHERE id_guru = ? AND tanggal = ?");
                 if ($update_stmt->execute([$status_to_save, $keterangan_wali, $now_time, $current_teacher_id, $current_date])) {
                     echo "<script>
                        document.addEventListener('DOMContentLoaded', function() {
                            if (typeof toastr !== 'undefined') {
                                toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 2500 };
                                toastr.success('Kehadiran berhasil diperbarui.$late_text_wali', 'Berhasil!');
                            } else if (window.Swal) {
                                Swal.fire({ title: 'Berhasil!', text: 'Kehadiran berhasil diperbarui.$late_text_wali', icon: 'success', timer: 2500, showConfirmButton: false });
                            }
                        });
                     </script>";
                 }
            } else {
                // Insert new
                $insert_stmt = $pdo->prepare("INSERT INTO tb_absensi_guru (id_guru, tanggal, status, keterangan, waktu_input) VALUES (?, ?, ?, ?, ?)");
                if ($insert_stmt->execute([$current_teacher_id, $current_date, $status_to_save, $keterangan_wali, $now_time])) {
                     
                     // Send notification to admin
                     $waktu = date('H:i');
                     $tanggal_indo = date('d-m-Y');
                     $notif_msg = "$nama_guru (Wali) telah mengirim kehadiran pada pukul $waktu tanggal $tanggal_indo";
                     createNotification($pdo, $notif_msg, 'absensi_guru.php', 'absensi_guru');

                     // Log activity
                     $log_desc = "$nama_guru (Wali) memperbarui kehadiran: " . $_POST['attendance_status'];
                     if ($attendance_note) $log_desc .= " ($attendance_note)";
                     logActivity($pdo, $nama_guru, 'Absensi Guru', $log_desc);

                     echo "<script>
                        document.addEventListener('DOMContentLoaded', function() {
                            if (typeof toastr !== 'undefined') {
                                toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 2500 };
                                toastr.success('Kehadiran berhasil disimpan.$late_text_wali', 'Berhasil!');
                            } else if (window.Swal) {
                                Swal.fire({ title: 'Berhasil!', text: 'Kehadiran berhasil disimpan.$late_text_wali', icon: 'success', timer: 2500, showConfirmButton: false });
                            }
                        });
                     </script>";
                }
            }
        }
        } elseif (isset($_POST['submit_attendance_les'])) {
            // Tutoring attendance - specific for Grade 6
            // Check if there is a schedule today
            $stmt_check_sched_post = $pdo->prepare("SELECT COUNT(*) FROM tb_jadwal_les WHERE tanggal = ? AND id_guru = ?");
            $stmt_check_sched_post->execute([$current_date, $current_teacher_id]);
            
            if ($stmt_check_sched_post->fetchColumn() > 0) {
                $status_to_save_les = isset($_POST['attendance_status_les']) ? ucfirst($_POST['attendance_status_les']) : '';
                $attendance_note_les = $_POST['attendance_note_les'] ?? '';

                $check_stmt = $pdo->prepare("SELECT id_absensi, status, keterangan FROM tb_absensi_les_guru WHERE id_guru = ? AND tanggal = ?");
                $check_stmt->execute([$current_teacher_id, $current_date]);
                
                if ($check_stmt->rowCount() > 0) {
                    $existing_les = $check_stmt->fetch(PDO::FETCH_ASSOC);
                    $prev_status = strtolower((string)($existing_les['status'] ?? ''));
                    $prev_ket = (string)($existing_les['keterangan'] ?? '');
                    
                    if ($prev_status === strtolower($status_to_save_les) && $prev_ket === (string)$attendance_note_les) {
                        $msg_text = 'Kehadiran les sudah tercatat.';
                        goto show_les_toast_wali;
                    }

                    $update_stmt = $pdo->prepare("UPDATE tb_absensi_les_guru SET status = ?, keterangan = ?, waktu_input = ? WHERE id_guru = ? AND tanggal = ?");
                    $update_stmt->execute([$status_to_save_les, $attendance_note_les, $now_time, $current_teacher_id, $current_date]);
                    $msg_text = 'Kehadiran les berhasil diperbarui.';
                } else {
                    $insert_stmt = $pdo->prepare("INSERT INTO tb_absensi_les_guru (id_guru, tanggal, status, keterangan, waktu_input) VALUES (?, ?, ?, ?, ?)");
                    $insert_stmt->execute([$current_teacher_id, $current_date, $status_to_save_les, $attendance_note_les, $now_time]);
                    $msg_text = 'Kehadiran les berhasil disimpan.';
                }
                
                createNotification($pdo, "$nama_guru (Wali) telah mengirim kehadiran les", 'absensi_les_guru.php', 'absensi_les_guru');
                logActivity($pdo, $nama_guru, 'Absensi Les Guru', "$nama_guru mengisi kehadiran les: $status_to_save_les");
                
                show_les_toast_wali:
                echo "<script>
                    document.addEventListener('DOMContentLoaded', function() {
                        if (typeof toastr !== 'undefined') {
                            toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 2500 };
                            toastr.success('$msg_text', 'Berhasil!');
                        } else if (window.Swal) {
                            Swal.fire({ title: 'Berhasil!', text: '$msg_text', icon: 'success', timer: 2500, showConfirmButton: false });
                        }
                    });
                </script>";
            } else {
                echo "<script>
                    document.addEventListener('DOMContentLoaded', function() {
                        Swal.fire({ title: 'Gagal', text: 'Tidak ada jadwal les untuk hari ini.', icon: 'error' });
                    });
                </script>";
            }
        }
    }
    after_submission_wali:
}

$page_title = 'Dashboard Wali Kelas';

// Define CSS libraries for this page (only essential ones)
$css_libs = [
    'https://cdn.datatables.net/1.10.25/css/dataTables.bootstrap4.min.css'
    // Removed JQVMap since files don't exist
];

// Define JS libraries for this page (only essential ones)
$js_libs = [
    'https://cdn.datatables.net/1.10.25/js/jquery.dataTables.min.js',
    'https://cdn.datatables.net/1.10.25/js/dataTables.bootstrap4.min.js'
    // Removed JQVMap since files don't exist
];

// Define page-specific JS
$js_page = [
    "
    document.addEventListener('DOMContentLoaded', function() {
        setTimeout(function() {
            var isMobile = window.matchMedia('(max-width: 576px)').matches;
            if (typeof Chart === 'undefined') {
                console.error('Chart.js library not loaded');
                return;
            }
            if (typeof Chart.defaults !== 'undefined') {
                if (typeof Chart.defaults.font !== 'undefined') {
                    Chart.defaults.font.family = 'Nunito, Segoe UI, Arial';
                    Chart.defaults.font.size = isMobile ? 13 : 12;
                    Chart.defaults.color = '#999';
                } else if (typeof Chart.defaults.global !== 'undefined') {
                    Chart.defaults.global.defaultFontFamily = 'Nunito, Segoe UI, Arial';
                    Chart.defaults.global.defaultFontSize = isMobile ? 13 : 12;
                    Chart.defaults.global.defaultFontColor = '#999';
                }
            }
            
            // Daily Attendance Chart
            var ctx = document.getElementById('myChart');
            if (ctx) {
                try {
                    var ctx2d = ctx.getContext('2d');
                    ctx.style.height = isMobile ? '280px' : '220px';
                    var myChart = new Chart(ctx2d, {
                        type: 'bar',
                        data: {
                            labels: ['Hadir', 'Sakit', 'Izin', 'Alpa', 'Berhalangan'],
                            datasets: [{
                                label: 'Jumlah Siswa',
                                data: [
                                    " . $jumlah_hadir . ",
                                    " . $jumlah_sakit . ",
                                    " . $jumlah_izin . ",
                                    " . $jumlah_alpa . ",
                                    " . $jumlah_berhalangan . "
                                ],
                                backgroundColor: [
                                    'rgba(75, 192, 192, 0.2)',
                                    'rgba(255, 206, 86, 0.2)',
                                    'rgba(54, 162, 235, 0.2)',
                                    'rgba(255, 99, 132, 0.2)',
                                    'rgba(149, 87, 245, 0.2)'
                                ],
                                borderColor: [
                                    'rgba(75, 192, 192, 1)',
                                    'rgba(255, 206, 86, 1)',
                                    'rgba(54, 162, 235, 1)',
                                    'rgba(255, 99, 132, 1)',
                                    'rgba(149, 87, 245, 1)'
                                ],
                                borderWidth: 1
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                legend: {
                                    position: 'top',
                                },
                                title: {
                                    display: true,
                                    text: 'Statistik Kehadiran Harian'
                                }
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    ticks: {
                                        callback: function(value) { if (Number.isInteger(value)) { return value; } },
                                        font: { size: isMobile ? 12 : 11 }
                                    },
                                    title: {
                                        display: true,
                                        text: 'Jumlah Siswa'
                                    }
                                },
                                x: {
                                    ticks: { maxRotation: 0, autoSkip: true, font: { size: isMobile ? 12 : 11 } },
                                    title: {
                                        display: true,
                                        text: 'Status Kehadiran'
                                    }
                                }
                            }
                        }
                    });
                } catch (e) {
                    console.error('Error creating daily attendance chart:', e);
                }
            }
            
            // Trend Chart
            var trendCtx = document.getElementById('trendChart');
            if (trendCtx) {
                try {
                    var trendCtx2d = trendCtx.getContext('2d');
                    trendCtx.style.height = isMobile ? '300px' : '240px';
                    var trendChart = new Chart(trendCtx2d, {
                        type: 'line',
                        data: {
                            labels: " . $dates_json . ",
                            datasets: [{
                                label: 'Hadir',
                                data: " . $hadir_data_json . ",
                                borderColor: 'rgb(75, 192, 192)',
                                backgroundColor: 'rgba(75, 192, 192, 0.2)',
                                fill: false
                            }, {
                                label: 'Sakit',
                                data: " . $sakit_data_json . ",
                                borderColor: 'rgb(255, 206, 86)',
                                backgroundColor: 'rgba(255, 206, 86, 0.2)',
                                fill: false
                            }, {
                                label: 'Izin',
                                data: " . $izin_data_json . ",
                                borderColor: 'rgb(54, 162, 235)',
                                backgroundColor: 'rgba(54, 162, 235, 0.2)',
                                fill: false
                            }, {
                                label: 'Alpa',
                                data: " . $alpa_data_json . ",
                                borderColor: 'rgb(255, 99, 132)',
                                backgroundColor: 'rgba(255, 99, 132, 0.2)',
                                fill: false
                            }, {
                                label: 'Berhalangan',
                                data: " . $berhalangan_data_json . ",
                                borderColor: 'rgb(149, 87, 245)',
                                backgroundColor: 'rgba(149, 87, 245, 0.2)',
                                fill: false
                            }]
                        },
                        options: {
                            responsive: true,
                            maintainAspectRatio: false,
                            plugins: {
                                title: {
                                    display: true,
                                    text: 'Trend Kehadiran Bulan Ini'
                                }
                            },
                            scales: {
                                y: {
                                    beginAtZero: true,
                                    ticks: { font: { size: isMobile ? 12 : 11 } },
                                    title: {
                                        display: true,
                                        text: 'Jumlah Siswa'
                                    }
                                },
                                x: {
                                    ticks: { maxRotation: 40, minRotation: 40, autoSkip: false, includeBounds: true, font: { size: isMobile ? 12 : 11 } },
                                    title: {
                                        display: true,
                                        text: 'Tanggal'
                                    }
                                }
                            }
                        }
                    });
                } catch (e) {
                    console.error('Error creating trend chart:', e);
                }
            }
        }, 500);
    });
    "
];

include '../templates/user_header.php';

include_once '../templates/sidebar.php';

// Start HTML output after including templates
?>

<!-- Main Content -->
            <div class="main-content">
                <?php include '../templates/mobile_navbar.php'; ?>
                <?php
                $mapp_greet_name = isset($teacher_name) ? $teacher_name : 'Wali Kelas';
                $mapp_greet_role = 'Wali Kelas' . (isset($wali_kelas['nama_kelas']) && $wali_kelas['nama_kelas'] !== '' ? ' ' . $wali_kelas['nama_kelas'] : '');
                include '../templates/mobile_greeting.php';
                ?>

                <section class="section mapp-ordered">
                    <div class="section-header">
                        <h1>Dashboard Wali Kelas</h1>
                        <div class="section-header-breadcrumb">
                            <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                        </div>
                    </div>

                    <!-- Profile Box -->
                    <div class="row mapp-row-profile">
                        <div class="col-12 mb-3">
                            <div class="card border-0 shadow-lg" style="background: var(--simad-hero-gradient); border-radius: 12px; overflow: hidden; color: #fff; position: relative;">
                                <div style="position: absolute; right: -20px; bottom: -20px; width: 180px; height: 180px; background: rgba(255,255,255,0.07); border-radius: 50%; pointer-events: none;"></div>
                                <div class="card-body p-4 p-md-4">
                                    <div class="row align-items-center">
                                        <div class="col-12 col-md-auto text-center mb-3 mb-md-0">
                                            <div class="d-inline-block position-relative text-center">
                                                <?php
                                                $avatar_img = getTeacherAvatarImage($teacher, 96);
                                                $avatar_img = str_replace("class='rounded-circle'", "class='rounded-circle shadow-lg border border-white' style='border-width: 3px !important; object-fit: cover; width: 96px; height: 96px;'", $avatar_img);
                                                echo $avatar_img;
                                                ?>
                                                <div class="mt-2">
                                                    <span class="badge badge-success px-3 py-1 shadow-sm" style="font-size: 11px; font-weight: 800; background: var(--simad-primary-dark) !important; color: #ffffff !important; border: 1px solid var(--simad-primary-light);"><i class="fas fa-circle mr-1" style="font-size: 6px; color: var(--simad-primary-light);"></i> Aktif</span>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-12 col-md text-center text-md-left">
                                            <div class="d-flex flex-column flex-md-row align-items-center justify-content-between mb-3" style="gap: 12px;">
                                                <div class="text-center text-md-left mb-2 mb-md-0">
                                                    <div class="text-uppercase mb-1" style="font-size: 10.5px; letter-spacing: 1.5px; font-weight: 800; color: var(--simad-primary-tint-text);">Selamat Datang Kembali</div>
                                                    <h3 class="font-weight-bold text-white mb-2" style="font-size: 1.45rem; text-shadow: 0 2px 4px rgba(0,0,0,0.2); word-break: break-word;">Assalamualaikum, <?php echo htmlspecialchars($teacher_name); ?></h3>
                                                    <div class="d-inline-block px-3 py-1 rounded-pill" style="background: rgba(255,255,255,0.2) !important; backdrop-filter: blur(6px); border: 1px solid rgba(255,255,255,0.3); color: #ffffff !important;">
                                                        <i class="fas fa-user-graduate mr-1" style="color: var(--simad-primary-tint-text);"></i>
                                                        <span style="font-size: 12px; font-weight: 600; color: #ffffff !important;">Wali Kelas <b><?php echo $wali_kelas ? htmlspecialchars($wali_kelas['nama_kelas']) : '-'; ?></b> (<b><?php echo $total_siswa; ?></b> Siswa)</span>
                                                    </div>
                                                </div>
                                                <div class="text-center text-md-right flex-shrink-0">
                                                    <a href="../guru/profil.php" class="btn btn-light font-weight-bold px-3.5 py-2 shadow-sm" style="border-radius: 10px; font-size: 12px; color: var(--simad-primary-dark); white-space: nowrap;">
                                                        <i class="fas fa-user-cog mr-2" style="color: var(--simad-primary);"></i> Profil & Pengaturan
                                                    </a>
                                                </div>
                                            </div>

                                            <div class="p-3 mt-3 rounded d-none d-md-block" style="background: rgba(15, 23, 42, 0.25); border: 1px solid rgba(255, 255, 255, 0.25); backdrop-filter: blur(8px); box-shadow: inset 0 1px 2px rgba(0,0,0,0.1); border-radius: 10px !important;">
                                                <div class="row text-center text-md-left align-items-center">
                                                    <div class="col mb-2 mb-md-0 pr-md-3 border-right border-light border-opacity-15">
                                                        <span class="d-block" style="color: var(--simad-primary-tint-text); font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px;">NUPTK</span>
                                                        <span class="font-weight-bold text-white" style="font-size: 12.5px;"><?php echo !empty($teacher['nuptk']) ? htmlspecialchars($teacher['nuptk']) : '-'; ?></span>
                                                    </div>
                                                    <div class="col mb-2 mb-md-0 px-md-3 border-right border-light border-opacity-15">
                                                        <span class="d-block" style="color: var(--simad-primary-tint-text); font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px;">Status</span>
                                                        <span class="badge badge-success px-2 py-0.5 mt-1" style="font-size: 10px; font-weight: 800; background: var(--simad-primary-dark);"><?php echo !empty($teacher['status_kepegawaian']) ? htmlspecialchars($teacher['status_kepegawaian']) : 'Aktif'; ?></span>
                                                    </div>
                                                    <div class="col mb-2 mb-md-0 px-md-3 border-right border-light border-opacity-15">
                                                        <span class="d-block" style="color: var(--simad-primary-tint-text); font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px;">TMT</span>
                                                        <span class="font-weight-bold text-white" style="font-size: 12.5px;"><?php echo !empty($teacher['tmt']) ? date('d/m/Y', strtotime($teacher['tmt'])) : '-'; ?></span>
                                                    </div>
                                                    <div class="col mb-2 mb-md-0 px-md-3 border-right border-light border-opacity-15">
                                                        <span class="d-block" style="color: var(--simad-primary-tint-text); font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px;">Masa Bakti</span>
                                                        <span class="font-weight-bold" style="color: var(--simad-primary-tint-text); font-size: 12.5px;"><?php echo calculateMasaBakti($teacher['tmt'] ?? null); ?></span>
                                                    </div>
                                                    <div class="col mt-2 mt-md-0 pl-md-3">
                                                        <span class="d-block" style="color: var(--simad-primary-tint-text); font-size: 10px; font-weight: 700; text-transform: uppercase; letter-spacing: 0.8px;">Tempat, Tgl Lahir</span>
                                                        <span class="font-weight-bold text-white" style="font-size: 12px;">
                                                            <?php
                                                            $ttl = [];
                                                            if (!empty($teacher['tempat_lahir'])) $ttl[] = $teacher['tempat_lahir'];
                                                            if (!empty($teacher['tanggal_lahir'])) $ttl[] = date('d/m/Y', strtotime($teacher['tanggal_lahir']));
                                                            echo !empty($ttl) ? implode(', ', $ttl) : '-';
                                                            ?>
                                                        </span>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php
                    // Box Jadwal Reguler Hari Ini (khusus wali/guru login)
                    $jd_hari_map = ['Monday' => 'Senin', 'Tuesday' => 'Selasa', 'Wednesday' => 'Rabu', 'Thursday' => 'Kamis', 'Friday' => 'Jumat', 'Saturday' => 'Sabtu', 'Sunday' => 'Ahad'];
                    $jd_hari_ini = $jd_hari_map[date('l')] ?? date('l');
                    $jd_tanggal_ini = date('d F Y');
                    $jd_guru_id = (int)($teacher['id_guru'] ?? 0);
                    $jadwal_hari_ini = [];
                    if ($jd_guru_id > 0) {
                        try {
                            $jd_cari = [$jd_hari_ini];
                            if ($jd_hari_ini === 'Ahad') { $jd_cari[] = 'Minggu'; }
                            if ($jd_hari_ini === 'Jumat') { $jd_cari[] = "Jum'at"; }
                            $jd_in = implode(',', array_fill(0, count($jd_cari), '?'));
                            $stJd = $pdo->prepare("
                                SELECT j.jam_ke, j.hari, k.nama_kelas, m.nama_mapel,
                                       jm.waktu_mulai, jm.waktu_selesai
                                FROM tb_jadwal_pelajaran j
                                LEFT JOIN tb_kelas k ON k.id_kelas = j.kelas_id
                                LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = j.mapel_id
                                LEFT JOIN tb_jam_mengajar jm ON jm.jam_ke = j.jam_ke AND jm.jenis = 'Reguler'
                                WHERE j.guru_id = ? AND j.jenis = 'Reguler' AND j.hari IN ($jd_in)
                                ORDER BY jm.waktu_mulai ASC, j.jam_ke ASC
                            ");
                            $stJd->execute(array_merge([$jd_guru_id], $jd_cari));
                            $jadwal_hari_ini = array_values(array_filter($stJd->fetchAll(PDO::FETCH_ASSOC), static function ($jd) {
                                return preg_match('/^[0-9]+$/', (string)($jd['jam_ke'] ?? ''));
                            }));
                            usort($jadwal_hari_ini, static function ($a, $b) {
                                $d = ((int)$a['jam_ke']) <=> ((int)$b['jam_ke']);
                                if ($d !== 0) return $d;
                                return strcmp((string)($a['waktu_mulai'] ?? ''), (string)($b['waktu_selesai'] ?? ''));
                            });
                        } catch (Throwable $e) {
                            $jadwal_hari_ini = [];
                        }
                    }

                    // Kelompokkan jam pelajaran berurutan untuk mapel & kelas yang sama
                    $jadwal_grouped = [];
                    if (!empty($jadwal_hari_ini)) {
                        $cur = null;
                        foreach ($jadwal_hari_ini as $jd) {
                            $jam = (int)($jd['jam_ke'] ?? 0);
                            $mapel = (string)($jd['nama_mapel'] ?? '');
                            $kelas = (string)($jd['nama_kelas'] ?? '');
                            $wm = (string)($jd['waktu_mulai'] ?? '');
                            $ws = (string)($jd['waktu_selesai'] ?? '');

                            if ($cur !== null && $cur['nama_mapel'] === $mapel && $cur['nama_kelas'] === $kelas && $jam === $cur['jam_akhir'] + 1) {
                                $cur['jam_akhir'] = $jam;
                                if ($ws !== '') {
                                    $cur['waktu_selesai'] = $ws;
                                }
                                $cur['jumlah_jam']++;
                            } else {
                                if ($cur !== null) {
                                    $jadwal_grouped[] = $cur;
                                }
                                $cur = [
                                    'nama_mapel' => $mapel,
                                    'nama_kelas' => $kelas,
                                    'jam_awal' => $jam,
                                    'jam_akhir' => $jam,
                                    'waktu_mulai' => $wm,
                                    'waktu_selesai' => $ws,
                                    'jumlah_jam' => 1
                                ];
                            }
                        }
                        if ($cur !== null) {
                            $jadwal_grouped[] = $cur;
                        }
                    }

                    // Ambil jadwal pembina upacara untuk guru/wali yang sedang login (sebagai pengingat)
                    $upacara_schedules = [];
                    if ($jd_guru_id > 0) {
                        try {
                            $stUpacara = $pdo->prepare("
                                SELECT * FROM tb_jadwal_pembina_upacara 
                                WHERE id_guru = ? AND tanggal >= CURDATE() 
                                ORDER BY tanggal ASC 
                                LIMIT 5
                            ");
                            $stUpacara->execute([$jd_guru_id]);
                            $upacara_schedules = $stUpacara->fetchAll(PDO::FETCH_ASSOC);
                        } catch (Throwable $e) {
                            $upacara_schedules = [];
                        }
                    }
                    ?>

                    <!-- Baris 1: Box Informasi KBM sejajar dengan Box Jadwal Hari Ini -->
                    <div class="row align-items-stretch">
                        <?php if (!$holiday['is_holiday']): ?>
                        <div class="col-12 col-md-6 mb-4 d-flex">
                            <div class="card w-100 h-100 mapp-kbm-card">
                                <div class="mapp-kbm-header">
                                    <div class="mapp-kbm-title-group">
                                        <div class="mapp-kbm-icon-pulse">
                                            <i class="fas fa-bell"></i>
                                        </div>
                                        <div>
                                            <h5 class="mapp-kbm-title">Informasi &amp; Jadwal KBM Hari Ini</h5>
                                            <p class="mapp-kbm-subtitle">Pastikan aktivitas harian tercatat tepat waktu demi kelancaran proses pembelajaran.</p>
                                        </div>
                                    </div>
                                    <span class="badge badge-primary px-2.5 py-1.5 font-weight-bold d-none d-sm-inline-block" style="border-radius: 8px; font-size: 11px;">Aktif</span>
                                </div>

                                <div class="mapp-kbm-notice">
                                    <div class="mapp-kbm-notice-icon">
                                        <i class="fas fa-exclamation-triangle"></i>
                                    </div>
                                    <p class="mapp-kbm-notice-text">
                                        <b>Catatan Penting:</b> Mohon segera lakukan pengisian <b>Kehadiran Siswa</b> sebelum memulai jam pelajaran pertama.
                                    </p>
                                </div>

                                <div class="mapp-kbm-badges-grid">
                                    <div class="mapp-kbm-pill-card">
                                        <div class="mapp-kbm-pill-icon tone-green">
                                            <i class="fas fa-user-check"></i>
                                        </div>
                                        <div class="mapp-kbm-pill-label">Kehadiran Siswa</div>
                                        <span class="mapp-kbm-pill-time time-green"><?= htmlspecialchars(getAttendanceTimeWindowLabel($pdo, 'siswa', $attendance_times)) ?></span>
                                    </div>
                                    <div class="mapp-kbm-pill-card">
                                        <div class="mapp-kbm-pill-icon tone-blue">
                                            <i class="fas fa-chalkboard-teacher"></i>
                                        </div>
                                        <div class="mapp-kbm-pill-label">Kehadiran Guru</div>
                                        <span class="mapp-kbm-pill-time time-blue"><?= htmlspecialchars(getAttendanceTimeWindowLabel($pdo, 'guru', $attendance_times)) ?></span>
                                    </div>
                                    <div class="mapp-kbm-pill-card">
                                        <div class="mapp-kbm-pill-icon tone-amber">
                                            <i class="fas fa-book-open"></i>
                                        </div>
                                        <div class="mapp-kbm-pill-label">Jurnal Mengajar</div>
                                        <span class="mapp-kbm-pill-time time-amber"><?= htmlspecialchars(getAttendanceTimeWindowLabel($pdo, 'jurnal', $attendance_times)) ?></span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <div class="col-12 <?php echo (!$holiday['is_holiday']) ? 'col-md-6' : 'col-md-12'; ?> mb-4 d-flex">
                            <div class="card w-100 h-100 mapp-jadwal-card">
                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:8px;">
                                    <h4 class="mb-0"><i class="fas fa-calendar-day text-primary mr-2"></i>Jadwal Mengajar Hari Ini</h4>
                                    <a href="jadwal_reguler.php?session_type=wali" class="btn btn-light btn-sm font-weight-bold"><i class="fas fa-table mr-1"></i> Lihat Jadwal Penuh</a>
                                </div>
                                <div class="card-body p-3">
                                    <?php
                                    $mapp_bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
                                    $mapp_day_sub = htmlspecialchars($jd_tanggal_ini);
                                    if ($wali_kelas) { $mapp_day_sub .= ' • Wali Kelas ' . htmlspecialchars($wali_kelas['nama_kelas']); }
                                    ?>
                                    <div class="mapp-day-banner">
                                        <div class="mapp-day-date">
                                            <span class="d"><?= date('d') ?></span>
                                            <span class="m"><?= $mapp_bulan[(int)date('n')] ?></span>
                                        </div>
                                        <div class="mapp-day-info">
                                            <div class="mapp-day-name"><?= htmlspecialchars($jd_hari_ini) ?></div>
                                            <div class="mapp-day-sub"><?= $mapp_day_sub ?></div>
                                        </div>
                                        <div class="mapp-day-stats">
                                            <div class="mapp-day-stat">
                                                <span class="num"><?= count($jadwal_hari_ini) ?></span>
                                                <span class="lbl">Jam</span>
                                            </div>
                                            <div class="mapp-day-stat">
                                                <span class="num"><?= count($jadwal_grouped) ?></span>
                                                <span class="lbl">Sesi</span>
                                            </div>
                                        </div>
                                    </div>

                                    <?php if (!empty($jadwal_grouped)): ?>
                                        <div class="mapp-agenda-list">
                                            <?php foreach ($jadwal_grouped as $g): ?>
                                                <div class="mapp-agenda-item">
                                                    <div class="mapp-agenda-clock">
                                                        <span class="jam">Jam</span>
                                                        <span class="val"><?= $g['jam_awal'] == $g['jam_akhir'] ? $g['jam_awal'] : $g['jam_awal'] . '–' . $g['jam_akhir'] ?></span>
                                                    </div>
                                                    <div class="mapp-agenda-body">
                                                        <div class="mapp-agenda-mapel"><?= htmlspecialchars($g['nama_mapel'] ?? '-') ?></div>
                                                        <div class="mapp-agenda-meta">
                                                            <span class="mapp-chip"><i class="fas fa-door-open"></i> Kelas <?= htmlspecialchars($g['nama_kelas'] ?? '-') ?></span>
                                                            <?php if (!empty($g['waktu_mulai'])): ?>
                                                            <span class="mapp-chip"><i class="far fa-clock"></i> <?= str_replace(':', '.', substr($g['waktu_mulai'], 0, 5)) ?><?= !empty($g['waktu_selesai']) ? '–' . str_replace(':', '.', substr($g['waktu_selesai'], 0, 5)) : '' ?> WIB</span>
                                                            <?php endif; ?>
                                                        </div>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="mapp-empty-state">
                                            <h6>Tidak Ada Jadwal Mengajar Hari <?= htmlspecialchars($jd_hari_ini) ?></h6>
                                            <p>Hari ini (<?= htmlspecialchars($jd_tanggal_ini) ?>) Anda tidak terjadwal mengajar.</p>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <!-- Baris 2: Box Kehadiran Harian sejajar dengan Box Kehadiran Les Guru -->
                    <div class="row align-items-stretch">
                        <?php
                        // Box les selalu muncul untuk kelas 6 jika ada jadwal dan bukan hari libur
                        $show_les_box_wali = !$holiday['is_holiday'] && $is_grade_6_wali && $has_les_schedule;
                        $col_class_wali = $show_les_box_wali ? 'col-12 col-md-6 mb-4 d-flex' : 'col-12 col-md-12 mb-4 d-flex';

                        if (!$holiday['is_holiday']):
                        ?>
                        <div class="<?php echo $col_class_wali; ?> mapp-col-absen">
                            <div class="card w-100 h-100 mapp-absen-card">
                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:8px;">
                                    <h4 class="mb-0"><i class="fas fa-user-check text-primary mr-2"></i>Kehadiran Hari Ini</h4>
                                    <span class="badge badge-light border text-muted font-weight-bold"><?php echo date('d M Y'); ?></span>
                                </div>
                                <div class="card-body">
                                    <?php
                                    // Check current attendance status - ONLY use regular table for dashboard
                                    $today_attendance = null;
                                    if (isset($teacher['id_guru'])) {
                                        $stmt_check = $pdo->prepare("SELECT * FROM tb_absensi_guru WHERE id_guru = ? AND tanggal = CURDATE()");
                                        $stmt_check->execute([$teacher['id_guru']]);
                                        $today_attendance = $stmt_check->fetch(PDO::FETCH_ASSOC);
                                    }
                                    $wali_status = $today_attendance ? strtolower($today_attendance['status']) : '';
                                    $wali_time = ($today_attendance && !empty($today_attendance['waktu_input'])) ? date('H.i', strtotime($today_attendance['waktu_input'])) . ' WIB' : '';
                                    $wali_hero_cls = 'is-empty';
                                    $wali_hero_icon = 'fas fa-hourglass-half';
                                    $wali_hero_title = 'Belum Mengisi Kehadiran';
                                    $wali_hero_sub = 'Silakan pilih status kehadiran Anda hari ini.';
                                    if ($wali_status === 'hadir') {
                                        $wali_att_ts = !empty($today_attendance['waktu_input']) ? strtotime($today_attendance['waktu_input']) : time();
                                        $wali_att_late = simad_is_late_at_time($wali_att_ts, $attendance_times['batas_jam_masuk']);
                                        $wali_hero_cls = $wali_att_late ? 'is-late' : 'is-hadir';
                                        $wali_hero_icon = $wali_att_late ? 'fas fa-clock' : 'fas fa-check-circle';
                                        $wali_hero_title = $wali_att_late ? 'Hadir - Terlambat' : 'Hadir - Tepat Waktu';
                                        $wali_hero_sub = $wali_time !== '' ? 'Kehadiran dicatat pukul ' . $wali_time : 'Kehadiran Anda sudah tercatat.';
                                    } elseif ($wali_status === 'sakit') {
                                        $wali_hero_cls = 'is-sakit';
                                        $wali_hero_icon = 'fas fa-procedures';
                                        $wali_hero_title = 'Sakit';
                                        $wali_hero_sub = !empty($today_attendance['keterangan']) ? htmlspecialchars($today_attendance['keterangan']) : 'Semoga lekas sembuh.';
                                    } elseif ($wali_status === 'izin') {
                                        $wali_hero_cls = 'is-izin';
                                        $wali_hero_icon = 'fas fa-paper-plane';
                                        $wali_hero_title = 'Izin';
                                        $wali_hero_sub = !empty($today_attendance['keterangan']) ? htmlspecialchars($today_attendance['keterangan']) : 'Izin Anda sudah tercatat.';
                                    }
                                    ?>
                                    <div class="mapp-att-hero <?= $wali_hero_cls ?>">
                                        <div class="mapp-att-hero-ico"><i class="<?= $wali_hero_icon ?>"></i></div>
                                        <div class="mapp-att-hero-txt">
                                            <div class="mapp-att-hero-title"><?= $wali_hero_title ?></div>
                                            <div class="mapp-att-hero-sub"><?= $wali_hero_sub ?></div>
                                        </div>
                                    </div>

                                    <div class="mapp-att-hint">
                                        <i class="far fa-bell"></i>
                                        <span>Jangan lupa mengisi <b>Kehadiran</b>, <b>Kehadiran Siswa</b>, dan <b>Jurnal Mengajar</b> hari ini.</span>
                                    </div>

                                    <form method="POST" action="" id="attendanceForm">
                                        <div class="mapp-att-label">Pilih Status Kehadiran</div>
                                        <div class="mapp-att-actions">
                                            <button type="button" onclick="waliAutoAtt('hadir')" class="mapp-att-btn is-hadir <?php echo ($wali_status === 'hadir') ? 'active' : ''; ?>">
                                                <i class="fas fa-check"></i><span>Hadir</span>
                                            </button>
                                            <button type="button" onclick="waliAutoAtt('sakit')" class="mapp-att-btn is-sakit <?php echo ($wali_status === 'sakit') ? 'active' : ''; ?>">
                                                <i class="fas fa-procedures"></i><span>Sakit</span>
                                            </button>
                                            <button type="button" onclick="waliAutoAtt('izin')" class="mapp-att-btn is-izin <?php echo ($wali_status === 'izin') ? 'active' : ''; ?>">
                                                <i class="fas fa-paper-plane"></i><span>Izin</span>
                                            </button>
                                        </div>

                                        <div id="waliAttBadge" style="display:none;"></div>

                                        <div class="form-group mapp-att-note" id="keteranganArea" style="display: <?php echo in_array($wali_status, ['izin', 'sakit']) ? 'block' : 'none'; ?>; margin-top: 14px;">
                                            <label class="font-weight-bold" id="lblKeteranganWali">Alasan <?php echo ($wali_status === 'sakit') ? 'Sakit' : 'Izin'; ?></label>
                                            <textarea name="attendance_note" id="noteWali" class="form-control" placeholder="Tuliskan keterangan..."><?php echo $today_attendance ? htmlspecialchars($today_attendance['keterangan']) : ''; ?></textarea>
                                            <button type="submit" class="btn btn-info btn-lg btn-block mt-2"><i class="fas fa-save mr-2"></i> Simpan Keterangan</button>
                                        </div>

                                        <input type="hidden" name="attendance_status" id="attStatusWali" value="">
                                        <input type="hidden" name="submit_attendance" value="1">
                                    </form>
                                    <script>
                                    function waliAutoAtt(status) {
                                        var form = document.getElementById('attendanceForm');
                                        var cur = '<?php echo $today_attendance ? strtolower($today_attendance['status']) : ''; ?>';
                                        if (cur !== '' && status === cur) { return; }
                                        var badge = document.getElementById('waliAttBadge');
                                        if (badge) badge.style.display = (status === 'hadir') ? '' : 'none';
                                        document.getElementById('attStatusWali').value = status;
                                        var area = document.getElementById('keteranganArea');
                                        var lbl = document.getElementById('lblKeteranganWali');
                                        if (status === 'izin' || status === 'sakit') {
                                            if (lbl) lbl.innerText = 'Alasan ' + (status === 'sakit' ? 'Sakit' : 'Izin');
                                            area.style.display = 'block';
                                            return;
                                        }
                                        area.style.display = 'none';
                                        form.submit();
                                    }
                                    </script>
                                </div>
                            </div>
                        </div>
                        <?php else: ?>
                        <div class="<?php echo $col_class_wali; ?> mapp-col-absen">
                            <div class="card w-100 h-100 mapp-absen-card">
                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:8px;">
                                    <h4 class="mb-0"><i class="fas fa-user-check text-danger mr-2"></i>Kehadiran Hari Ini</h4>
                                </div>
                                <div class="card-body">
                                    <div class="mapp-att-hero is-holiday">
                                        <div class="mapp-att-hero-ico"><i class="fas fa-calendar-check"></i></div>
                                        <div class="mapp-att-hero-txt">
                                            <div class="mapp-att-hero-title">Hari Libur Sekolah</div>
                                            <div class="mapp-att-hero-sub">Hari ini, <strong><?php echo formatDateIndonesia(date('Y-m-d')); ?></strong> adalah <strong><?php echo $holiday['name']; ?></strong>. Kehadiran harian ditutup.</div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>

                        <!-- Box Kehadiran Les Guru (Kelas 6) -->
                        <?php if ($show_les_box_wali): 
                            $les_status_wali = $today_les_attendance ? strtolower($today_les_attendance['status']) : '';
                            $les_time_wali = ($today_les_attendance && !empty($today_les_attendance['waktu_input'])) ? date('H.i', strtotime($today_les_attendance['waktu_input'])) . ' WIB' : '';
                            $les_hero_cls_wali = 'is-empty';
                            $les_hero_icon_wali = 'fas fa-hourglass-half';
                            $les_hero_title_wali = 'Belum Mengisi Kehadiran Les';
                            $les_hero_sub_wali = 'Silakan pilih status kehadiran les Anda hari ini.';

                            if ($les_status_wali === 'hadir') {
                                $les_hero_cls_wali = 'is-hadir';
                                $les_hero_icon_wali = 'fas fa-check-circle';
                                $les_hero_title_wali = 'Hadir Les';
                                $les_hero_sub_wali = $les_time_wali !== '' ? 'Kehadiran les dicatat pukul ' . $les_time_wali : 'Kehadiran les Anda sudah tercatat.';
                            } elseif ($les_status_wali === 'sakit') {
                                $les_hero_cls_wali = 'is-sakit';
                                $les_hero_icon_wali = 'fas fa-procedures';
                                $les_hero_title_wali = 'Sakit (Les)';
                                $les_hero_sub_wali = !empty($today_les_attendance['keterangan']) ? htmlspecialchars($today_les_attendance['keterangan']) : 'Semoga lekas sembuh.';
                            } elseif ($les_status_wali === 'izin') {
                                $les_hero_cls_wali = 'is-izin';
                                $les_hero_icon_wali = 'fas fa-paper-plane';
                                $les_hero_title_wali = 'Izin (Les)';
                                $les_hero_sub_wali = !empty($today_les_attendance['keterangan']) ? htmlspecialchars($today_les_attendance['keterangan']) : 'Izin les Anda sudah tercatat.';
                            }
                        ?>
                        <div class="col-12 col-md-6 mb-4 d-flex mapp-col-absen">
                            <div class="card w-100 h-100 mapp-absen-card">
                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:8px;">
                                    <h4 class="mb-0"><i class="fas fa-book-reader text-primary mr-2"></i>Kehadiran Les Guru (Kelas 6)</h4>
                                </div>
                                <div class="card-body">
                                    <?php if ($has_les_schedule): ?>
                                    <div class="mapp-att-hero <?= $les_hero_cls_wali ?>">
                                        <div class="mapp-att-hero-ico"><i class="<?= $les_hero_icon_wali ?>"></i></div>
                                        <div class="mapp-att-hero-txt">
                                            <div class="mapp-att-hero-title"><?= $les_hero_title_wali ?></div>
                                            <div class="mapp-att-hero-sub"><?= $les_hero_sub_wali ?></div>
                                        </div>
                                    </div>

                                    <div class="mapp-att-hint">
                                        <i class="far fa-bell"></i>
                                        <span>Jangan lupa mengisi <b>Kehadiran Les</b>, <b>Kehadiran Siswa Les</b>, dan <b>Jurnal Les</b> sesuai jadwal.</span>
                                    </div>

                                    <form method="POST" action="" id="attendanceFormLes">
                                        <div class="mapp-att-label">Pilih Status Kehadiran Les</div>
                                        <div class="mapp-att-actions">
                                            <button type="button" onclick="lesAutoAttWali('hadir')" class="mapp-att-btn is-hadir <?php echo ($les_status_wali === 'hadir') ? 'active' : ''; ?>">
                                                <i class="fas fa-check"></i><span>Hadir</span>
                                            </button>
                                            <button type="button" onclick="lesAutoAttWali('sakit')" class="mapp-att-btn is-sakit <?php echo ($les_status_wali === 'sakit') ? 'active' : ''; ?>">
                                                <i class="fas fa-procedures"></i><span>Sakit</span>
                                            </button>
                                            <button type="button" onclick="lesAutoAttWali('izin')" class="mapp-att-btn is-izin <?php echo ($les_status_wali === 'izin') ? 'active' : ''; ?>">
                                                <i class="fas fa-paper-plane"></i><span>Izin</span>
                                            </button>
                                        </div>

                                        <div class="form-group mapp-att-note" id="keteranganAreaLesWali" style="display: <?php echo in_array($les_status_wali, ['izin', 'sakit']) ? 'block' : 'none'; ?>; margin-top: 14px;">
                                            <label class="font-weight-bold" id="lblKeteranganLesWali">Alasan <?php echo ($les_status_wali === 'sakit') ? 'Sakit' : 'Izin'; ?></label>
                                            <textarea name="attendance_note_les" id="noteLesWali" class="form-control" placeholder="Tuliskan keterangan..."><?php echo $today_les_attendance ? htmlspecialchars($today_les_attendance['keterangan']) : ''; ?></textarea>
                                            <button type="submit" name="submit_attendance_les" class="btn btn-info btn-lg btn-block mt-2"><i class="fas fa-save mr-2"></i> Simpan Keterangan Les</button>
                                        </div>

                                        <input type="hidden" name="attendance_status_les" id="attStatusLesWali" value="<?php echo htmlspecialchars($les_status_wali); ?>">
                                        <input type="hidden" name="submit_attendance_les" value="1">
                                    </form>
                                    <script>
                                    var isSubmittingLesWali = false;
                                    function lesAutoAttWali(status) {
                                        if (isSubmittingLesWali) return;
                                        var form = document.getElementById('attendanceFormLes');
                                        var cur = '<?php echo $les_status_wali; ?>';
                                        if (cur !== '' && status === cur) { return; }
                                        document.getElementById('attStatusLesWali').value = status;
                                        var area = document.getElementById('keteranganAreaLesWali');
                                        var lbl = document.getElementById('lblKeteranganLesWali');
                                        if (status === 'izin' || status === 'sakit') {
                                            if (lbl) lbl.innerText = 'Alasan ' + (status === 'sakit' ? 'Sakit' : 'Izin');
                                            area.style.display = 'block';
                                            return;
                                        }
                                        area.style.display = 'none';
                                        isSubmittingLesWali = true;
                                        form.submit();
                                    }
                                    </script>
                                    <?php else: ?>
                                    <div class="alert alert-info shadow-sm d-flex flex-column justify-content-center mb-0">
                                        <div class="alert-body text-center py-3">
                                            <div class="alert-title font-weight-bold mb-1">Informasi</div>
                                            <p class="mb-3">Tidak ada jadwal les untuk hari ini (<?php echo date('d-m-Y'); ?>).</p>
                                            <a href="../guru/jurnal_les.php?session_type=wali" class="btn btn-primary btn-lg btn-block shadow-sm mt-auto"><i class="fas fa-book mr-2"></i> Lihat Jurnal Les</a>
                                        </div>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>

                    <?php if (!empty($upacara_schedules)): ?>
                    <!-- Box Jadwal Pembina Upacara (Mobile Apps Styled) -->
                    <div class="row mapp-row-upacara">
                        <div class="col-12 mb-4">
                            <div class="card w-100 mapp-absen-card">
                                <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap:8px;">
                                    <h4 class="mb-0"><i class="fas fa-flag text-danger mr-2"></i>Jadwal Pembina Upacara</h4>
                                    <a href="../admin/jadwal_pembina_upacara.php?session_type=wali" class="btn btn-outline-danger btn-sm font-weight-bold px-2.5 py-1" style="border-radius: 8px; font-size: 11px;">
                                        Lihat Semua <i class="fas fa-arrow-right ml-1"></i>
                                    </a>
                                </div>
                                <div class="card-body">
                                    <div class="d-flex flex-column" style="gap: 8px;">
                                        <?php foreach ($upacara_schedules as $upc): ?>
                                        <?php
                                            $upc_tgl = formatDateIndonesia($upc['tanggal']);
                                            $upc_hari = getHariIndonesia($upc['tanggal']);
                                            $today_str = date('Y-m-d');
                                            $is_today = $upc['tanggal'] === $today_str;
                                            $is_past = $upc['tanggal'] < $today_str;
                                            $nama_guru_pembina = $teacher['nama_guru'] ?? ($_SESSION['nama_guru'] ?? 'Anda');
                                        ?>
                                        <div class="d-flex align-items-center justify-content-between p-2.5 px-3 rounded" style="border-radius: 12px; gap: 10px;">
                                            <div class="d-flex align-items-center" style="gap: 10px; min-width: 0;">
                                                <div style="width: 38px; height: 38px; border-radius: 10px; background: <?= $is_today ? '#ef4444' : ($is_past ? '#94a3b8' : '#3b82f6') ?>; color: #fff; display: flex; flex-direction: column; align-items: center; justify-content: center; flex-shrink: 0; line-height: 1;">
                                                    <span style="font-size: 13px; font-weight: 800;"><?= date('d', strtotime($upc['tanggal'])) ?></span>
                                                    <span style="font-size: 9px; text-transform: uppercase; font-weight: 700;"><?= date('M', strtotime($upc['tanggal'])) ?></span>
                                                </div>
                                                <div style="min-width: 0;">
                                                    <div class="font-weight-bold <?= $is_today ? 'text-danger' : ($is_past ? 'text-muted' : 'text-dark') ?>" style="font-size: 13px; line-height: 1.3;">
                                                        <?= htmlspecialchars($upc_hari . ', ' . $upc_tgl) ?>
                                                    </div>
                                                    <div class="text-dark font-weight-600 text-truncate" style="font-size: 11.5px; margin-top: 2px;">
                                                        <i class="fas fa-user-tie mr-1 text-primary" style="font-size: 11px;"></i>Pembina: <b><?= htmlspecialchars($nama_guru_pembina) ?></b>
                                                    </div>
                                                    <?php if (!empty($upc['keterangan'])): ?>
                                                    <div class="text-muted text-truncate" style="font-size: 11px; margin-top: 1px;">
                                                        <i class="fas fa-bullhorn mr-1 text-danger" style="font-size: 9.5px;"></i><?= htmlspecialchars($upc['keterangan']) ?>
                                                    </div>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                            <div class="flex-shrink-0 text-right">
                                                <?php if ($is_today): ?>
                                                <span class="badge badge-success font-weight-bold px-3 py-1.5" style="font-size: 13px; border-radius: 8px; background-color: #10b981 !important; color: #fff !important; box-shadow: 0 2px 4px rgba(16,185,129,0.35); letter-spacing: 0.3px;">Hari Ini</span>
                                                <?php elseif ($is_past): ?>
                                                <span class="badge badge-secondary font-weight-bold px-3 py-1.5" style="font-size: 13px; border-radius: 8px; background-color: #64748b !important; color: #fff !important; letter-spacing: 0.3px;">Dilaksanakan</span>
                                                <?php else: ?>
                                                <span class="badge badge-primary font-weight-bold px-3 py-1.5" style="font-size: 13px; border-radius: 8px; background-color: #2563eb !important; color: #fff !important; box-shadow: 0 2px 4px rgba(37,99,235,0.25); letter-spacing: 0.3px;">Mendatang</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="row d-md-none">
                        <div class="col-12">
                            <div class="card mapp-link-card">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h4 class="mb-0"><i class="fas fa-bolt text-warning mr-2"></i>Tautan Cepat</h4>
                                    <span class="badge badge-light border text-muted">Aksi Cepat</span>
                                </div>
                                <div class="card-body">
                                    <div class="quick-app-grid">
                                        <a href="../guru/jurnal_mengajar.php?session_type=wali" class="quick-app-card">
                                            <div class="quick-app-icon tone-cyan">
                                                <i class="bi bi-book-half"></i>
                                            </div>
                                            <div class="quick-app-info">
                                                <div class="quick-app-title">Jurnal Mengajar</div>
                                                <div class="quick-app-sub">Catat materi harian</div>
                                            </div>
                                            <div class="quick-app-arrow">
                                                <i class="bi bi-chevron-right"></i>
                                            </div>
                                        </a>

                                        <?php if ($is_grade_6_wali): ?>
                                        <a href="../guru/jurnal_les.php?session_type=wali" class="quick-app-card">
                                            <div class="quick-app-icon tone-blue">
                                                <i class="bi bi-journal-bookmark-fill"></i>
                                            </div>
                                            <div class="quick-app-info">
                                                <div class="quick-app-title">Jurnal Les</div>
                                                <div class="quick-app-sub">Kelas 6 intensif</div>
                                            </div>
                                            <div class="quick-app-arrow">
                                                <i class="bi bi-chevron-right"></i>
                                            </div>
                                        </a>
                                        <?php endif; ?>

                                        <button type="button" class="quick-app-card border-0" data-toggle="modal" data-target="#qrCodeModal">
                                            <div class="quick-app-icon tone-amber">
                                                <i class="bi bi-qr-code"></i>
                                            </div>
                                            <div class="quick-app-info">
                                                <div class="quick-app-title">QR Code Saya</div>
                                                <div class="quick-app-sub">Scan presensi cepat</div>
                                            </div>
                                            <div class="quick-app-arrow">
                                                <i class="bi bi-chevron-right"></i>
                                            </div>
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <?php echo renderDashboardAgendaBulanBerjalan($pdo); ?>

                    <!-- Mobile Menu -->
                    <div class="row d-lg-none">
                        <div class="col-12 mb-4">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <h6 class="mb-0 font-weight-bold">Menu Utama</h6>
                                        <span class="badge badge-success badge-pill">Semua Fitur</span>
                                    </div>
                                    <?php
                                    global $menu_items;
                                    $mobile_menu_groups = function_exists('get_mobile_menu_groups') ? get_mobile_menu_groups($menu_items) : ['single' => [], 'grouped' => []];
                                    $single_items = $mobile_menu_groups['single'];
                                    $grouped_items = $mobile_menu_groups['grouped'];
                                    ?>
                                    <?php if (!empty($single_items) || !empty($grouped_items)): ?>
                                        <div class="row mapp-menu-grid">
                                            <?php if (!empty($single_items)): ?>
                                                <?php foreach ($single_items as $mg_idx => $item): ?>
                                                    <div class="col-3 mb-3">
                                                        <a href="<?php echo $item['url']; ?>" class="text-decoration-none text-center d-block">
                                                            <div class="mx-auto mb-2 menu-grid-icon mg-c<?php echo ($mg_idx % 8) + 1; ?>">
                                                                <i class="<?php echo $item['icon']; ?>"></i>
                                                            </div>
                                                            <div class="mobile-menu-label small text-dark"><?php echo $item['title']; ?></div>
                                                        </a>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                            <?php if (!empty($grouped_items)): ?>
                                                <?php $tile_base = count($single_items); ?>
                                                <?php foreach ($grouped_items as $g_idx => $group): ?>
                                                    <div class="col-3 mb-3">
                                                        <a href="<?php echo htmlspecialchars(mapp_tile_url($group['title']), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-center d-block">
                                                            <div class="mx-auto mb-2 menu-grid-icon mg-c<?php echo (($tile_base + $g_idx) % 8) + 1; ?>">
                                                                <i class="<?php echo $group['icon']; ?>"></i>
                                                            </div>
                                                            <div class="mobile-menu-label small text-dark"><?php echo $group['title']; ?></div>
                                                        </a>
                                                    </div>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                        </div>
                    </div>

                    <style>
                    /* Custom styles for attendance buttons */
                    .selectgroup-button-icon {
                        border: 1px solid #e4e6fc !important;
                        background-color: #fff !important;
                        color: #6c757d !important;
                        transition: all 0.3s ease;
                    }
                    
                    .selectgroup-input:checked + .selectgroup-button-icon[data-status="hadir"],
                    .selectgroup-button-icon.active-hadir {
                        background-color: #28a745 !important;
                        border-color: #28a745 !important;
                        color: #fff !important;
                    }
                    
                    .selectgroup-input:checked + .selectgroup-button-icon[data-status="sakit"],
                    .selectgroup-button-icon.active-sakit {
                        background-color: #ffc107 !important;
                        border-color: #ffc107 !important;
                        color: #212529 !important;
                    }
                    
                    .selectgroup-input:checked + .selectgroup-button-icon[data-status="izin"],
                    .selectgroup-button-icon.active-izin {
                        background-color: #17a2b8 !important;
                        border-color: #17a2b8 !important;
                        color: #fff !important;
                    }
                    </style>

                    <script>
                    // Function to edit keterangan
                    function editKeterangan(formId, boxId, infoId) {
                        const keteranganBox = document.getElementById(boxId);
                        const keteranganInfo = document.getElementById(infoId);
                        
                        if (keteranganBox && keteranganInfo) {
                            keteranganBox.style.display = 'block';
                            keteranganInfo.style.display = 'none';
                            
                            // Focus on textarea
                            const textarea = keteranganBox.querySelector('textarea');
                            if (textarea) {
                                textarea.focus();
                            }
                        }
                    }

                    document.addEventListener('DOMContentLoaded', function() {
                        const radioButtons = document.querySelectorAll('input[name="attendance_status"], input[name="attendance_status_les"]');
                        const statusButtons = document.querySelectorAll('.selectgroup-button-icon');
                        const keteranganBox = document.getElementById('keterangan_box');
                        const keteranganBoxLes = document.getElementById('keterangan_box_les');

                        const alreadyHadirReg = <?php echo ($today_attendance && strtolower($today_attendance['status']) === 'hadir') ? 'true' : 'false'; ?>;
                        const alreadyHadirLes = <?php echo ($today_les_attendance && strtolower($today_les_attendance['status']) === 'hadir') ? 'true' : 'false'; ?>;

                        function updateSubmitBtn(radio) {
                            const form = radio.closest('form');
                            const btn = form ? form.querySelector('button[type="submit"]') : null;
                            if (!btn) return;
                            const alreadyHadir = (form && form.id === 'attendanceFormLes') ? alreadyHadirLes : alreadyHadirReg;
                            if (radio.value === 'hadir' && alreadyHadir) {
                                btn.disabled = true;
                            } else {
                                btn.disabled = false;
                            }
                        }
                        
                        function updateKeteranganBox(radio) {
                            const form = radio.closest('form');
                            const status = radio.value;
                            
                            if (form.id === 'attendanceForm') {
                                if (keteranganBox) {
                                    const keteranganTextarea = keteranganBox.querySelector('textarea');
                                    if (status === 'izin' || status === 'sakit') {
                                        keteranganBox.style.display = 'block';
                                        keteranganTextarea.required = (status === 'izin');
                                    } else {
                                        keteranganBox.style.display = 'none';
                                        keteranganTextarea.required = false;
                                    }
                                }
                            } else if (form.id === 'attendanceFormLes') {
                                if (keteranganBoxLes) {
                                    const keteranganTextarea = keteranganBoxLes.querySelector('textarea');
                                    if (status === 'izin' || status === 'sakit') {
                                        keteranganBoxLes.style.display = 'block';
                                        keteranganTextarea.required = (status === 'izin');
                                    } else {
                                        keteranganBoxLes.style.display = 'none';
                                        keteranganTextarea.required = false;
                                    }
                                }
                            }
                        }

                        radioButtons.forEach(radio => {
                            radio.addEventListener('change', function() {
                                const form = this.closest('form');
                                form.querySelectorAll('.selectgroup-button-icon').forEach(btn => {
                                    btn.classList.remove('active-hadir', 'active-sakit', 'active-izin');
                                });
                                
                                // Add active class to clicked button
                                const label = this.closest('label');
                                const btn = label.querySelector('.selectgroup-button-icon');
                                if (this.value === 'hadir') btn.classList.add('active-hadir');
                                if (this.value === 'sakit') btn.classList.add('active-sakit');
                                if (this.value === 'izin') btn.classList.add('active-izin');
                                
                                updateKeteranganBox(this);
                                updateSubmitBtn(this);
                            });
                        });

                        // Inisialisasi status tombol simpan untuk radio yang sudah terpilih
                        radioButtons.forEach(radio => {
                            if (radio.checked) updateSubmitBtn(radio);
                        });
                    });
                    </script>



                    <!-- ── RINGKASAN KELAS ── -->
                    <div class="dash-section-head d-flex justify-content-between align-items-center flex-wrap">
                        <div class="dsh-title">
                            <span class="dsh-dot" style="background:#2563eb;"></span>
                            Ringkasan Kelas
                        </div>
                        <?php if (count($teacher_classes) >= 2): ?>
                        <ul class="nav nav-pills" id="ringkasanWaliPills" role="tablist" style="gap:4px;">
                            <?php foreach ($teacher_classes as $idx => $cls): ?>
                            <li class="nav-item" role="presentation">
                                <a class="nav-link <?= $idx === 0 ? 'active' : '' ?> py-1 px-3" id="rw-tab-<?= (int)$cls['id_kelas'] ?>" data-toggle="pill" href="#rw-panel-<?= (int)$cls['id_kelas'] ?>" role="tab" style="font-size:12px; border-radius:16px;">Kelas <?= htmlspecialchars($cls['nama_kelas']) ?></a>
                            </li>
                            <?php endforeach; ?>
                        </ul>
                        <?php endif; ?>
                    </div>

                    <?php if (count($teacher_classes) >= 2): ?>
                    <div class="tab-content" id="ringkasanWaliTabContent">
                        <?php foreach ($teacher_classes as $idx => $cls): ?>
                            <?php
                            $cStat = $class_stats[(int)$cls['id_kelas']] ?? ['total_siswa' => 0, 'total_l' => 0, 'total_p' => 0, 'hadir' => 0];
                            $isWaliThis = ($wali_kelas && (int)$wali_kelas['id_kelas'] === (int)$cls['id_kelas']);
                            ?>
                            <div class="tab-pane fade <?= $idx === 0 ? 'show active' : '' ?>" id="rw-panel-<?= (int)$cls['id_kelas'] ?>" role="tabpanel">
                                <div class="row dash-stat-row">
                                    <div class="col-12 col-sm-6 col-lg-4">
                                        <div class="dash-stat-card tint-blue">
                                            <div class="dash-stat-ico dsi-blue"><i class="fas fa-users"></i></div>
                                            <div class="dash-stat-body">
                                                <div class="dash-stat-label">Total Siswa <?= htmlspecialchars($cls['nama_kelas']) ?></div>
                                                <div class="dash-stat-value"><?= $cStat['total_siswa'] ?></div>
                                                <div class="dash-stat-sub">
                                                    <span><i class="fas fa-mars" style="color:#3b82f6;"></i> <?= $cStat['total_l'] ?> L</span>
                                                    <span><i class="fas fa-venus" style="color:#ec4899;"></i> <?= $cStat['total_p'] ?> P</span>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-6 col-sm-6 col-lg-4">
                                        <div class="dash-stat-card tint-indigo">
                                            <div class="dash-stat-ico dsi-indigo"><i class="fas fa-chalkboard"></i></div>
                                            <div class="dash-stat-body">
                                                <div class="dash-stat-label">Peran di Kelas</div>
                                                <div class="dash-stat-value" style="font-size:18px; font-weight:700;"><?= $isWaliThis ? 'Wali Kelas' : 'Guru Mapel' ?></div>
                                                <div class="dash-stat-sub"><span style="color:#4338ca;">Kelas <?= htmlspecialchars($cls['nama_kelas']) ?></span></div>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="col-6 col-sm-6 col-lg-4">
                                        <div class="dash-stat-card tint-green">
                                            <div class="dash-stat-ico dsi-green"><i class="fas fa-user-check"></i></div>
                                            <div class="dash-stat-body">
                                                <div class="dash-stat-label">Siswa Hadir</div>
                                                <div class="dash-stat-value"><?= $cStat['hadir'] ?></div>
                                                <div class="dash-stat-sub"><span style="color:#15803d;">dari <?= $cStat['total_siswa'] ?> siswa</span></div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                    <?php else: ?>
                    <div class="row dash-stat-row">
                        <div class="col-12 col-sm-6 col-lg-4">
                            <div class="dash-stat-card tint-blue">
                                <div class="dash-stat-ico dsi-blue"><i class="fas fa-users"></i></div>
                                <div class="dash-stat-body">
                                    <div class="dash-stat-label">Total Siswa</div>
                                    <div class="dash-stat-value"><?= $total_siswa ?></div>
                                    <div class="dash-stat-sub">
                                        <span><i class="fas fa-mars" style="color:#3b82f6;"></i> <?= $total_laki ?> L</span>
                                        <span><i class="fas fa-venus" style="color:#ec4899;"></i> <?= $total_perempuan ?> P</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-sm-6 col-lg-4">
                            <div class="dash-stat-card tint-indigo">
                                <div class="dash-stat-ico dsi-indigo"><i class="fas fa-chalkboard"></i></div>
                                <div class="dash-stat-body">
                                    <div class="dash-stat-label">Kelas Ajar</div>
                                    <div class="dash-stat-value"><?= $total_kelas_ajar ?></div>
                                    <div class="dash-stat-sub"><span style="color:#4338ca;">kelas</span></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-sm-6 col-lg-4">
                            <div class="dash-stat-card tint-green">
                                <div class="dash-stat-ico dsi-green"><i class="fas fa-user-check"></i></div>
                                <div class="dash-stat-body">
                                    <div class="dash-stat-label">Siswa Hadir</div>
                                    <div class="dash-stat-value"><?= $jumlah_hadir ?></div>
                                    <div class="dash-stat-sub"><span style="color:#15803d;">dari <?= $total_siswa ?></span></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- ── KEHADIRAN SISWA HARI INI ── -->
                    <div class="dash-section-head" style="margin-top:4px;">
                        <div class="dsh-title">
                            <span class="dsh-dot" style="background:#15803d;"></span>
                            Kehadiran Siswa — Hari Ini
                        </div>
                        <span class="dsh-date"><?= date('d M Y') ?></span>
                    </div>
                    <div class="row dash-stat-row">
                        <div class="col-6 col-sm-3 col-lg-3">
                            <div class="dash-stat-card tint-amber">
                                <div class="dash-stat-ico dsi-amber"><i class="fas fa-heartbeat"></i></div>
                                <div class="dash-stat-body">
                                    <div class="dash-stat-label">Sakit</div>
                                    <div class="dash-stat-value"><?= $jumlah_sakit ?></div>
                                    <div class="dash-stat-sub"><span style="color:#d97706;">siswa</span></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3 col-lg-3">
                            <div class="dash-stat-card tint-indigo">
                                <div class="dash-stat-ico dsi-indigo"><i class="fas fa-file-alt"></i></div>
                                <div class="dash-stat-body">
                                    <div class="dash-stat-label">Izin</div>
                                    <div class="dash-stat-value"><?= $jumlah_izin ?></div>
                                    <div class="dash-stat-sub"><span style="color:#4338ca;">siswa</span></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3 col-lg-3">
                            <div class="dash-stat-card tint-rose">
                                <div class="dash-stat-ico dsi-rose"><i class="fas fa-times-circle"></i></div>
                                <div class="dash-stat-body">
                                    <div class="dash-stat-label">Alpa</div>
                                    <div class="dash-stat-value"><?= $jumlah_alpa ?></div>
                                    <div class="dash-stat-sub"><span style="color:#be123c;">siswa</span></div>
                                </div>
                            </div>
                        </div>
                        <div class="col-6 col-sm-3 col-lg-3">
                            <div class="dash-stat-card tint-violet">
                                <div class="dash-stat-ico dsi-violet"><i class="fas fa-ban"></i></div>
                                <div class="dash-stat-body">
                                    <div class="dash-stat-label">Berhalangan</div>
                                    <div class="dash-stat-value"><?= $jumlah_berhalangan ?></div>
                                    <div class="dash-stat-sub"><span style="color:#7c3aed;">siswa</span></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header">
                                    <h4>Grafik Kehadiran Siswa Hari Ini</h4>
                                </div>
                                <div class="card-body">
                                    <canvas id="myChart" style="width:100%; height: 220px;"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header">
                                    <h4>Trend Kehadiran Bulan Ini</h4>
                                </div>
                                <div class="card-body">
                                    <canvas id="trendChart" style="width:100%; height: 240px;"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-12">
                            <div class="card mapp-hide-mobile">
                                <div class="card-header">
                                    <h4>Status Kehadiran Siswa Hari Ini</h4>
                                </div>
                                <div class="card-body">
                                    <?php if (!empty($teacher_classes)): ?>
                                        <?php $use_class_tabs = count($teacher_classes) >= 2; ?>

                                        <?php if ($use_class_tabs): ?>
                                            <ul class="nav nav-tabs mb-3" id="attendanceClassTabsWali" role="tablist">
                                                <?php foreach ($teacher_classes as $tab_index => $kelas): ?>
                                                    <?php $is_active_tab = $tab_index === 0; ?>
                                                    <li class="nav-item" role="presentation">
                                                        <a
                                                            class="nav-link <?php echo $is_active_tab ? 'active' : ''; ?>"
                                                            id="wali-kelas-tab-<?php echo (int)$kelas['id_kelas']; ?>"
                                                            data-toggle="tab"
                                                            href="#wali-kelas-panel-<?php echo (int)$kelas['id_kelas']; ?>"
                                                            role="tab"
                                                            aria-controls="wali-kelas-panel-<?php echo (int)$kelas['id_kelas']; ?>"
                                                            aria-selected="<?php echo $is_active_tab ? 'true' : 'false'; ?>"
                                                        >
                                                            Kelas <?php echo htmlspecialchars($kelas['nama_kelas']); ?>
                                                        </a>
                                                    </li>
                                                <?php endforeach; ?>
                                            </ul>
                                        <?php endif; ?>

                                        <div class="tab-content" id="attendanceClassTabsWaliContent">
                                            <?php foreach ($teacher_classes as $panel_index => $kelas): ?>
                                                <?php
                                                $is_active_panel = $panel_index === 0;
                                                $students_in_class = $class_students[$kelas['id_kelas']] ?? [];
                                                ?>
                                                <div
                                                    class="tab-pane fade <?php echo $is_active_panel ? 'show active' : ''; ?>"
                                                    id="wali-kelas-panel-<?php echo (int)$kelas['id_kelas']; ?>"
                                                    role="tabpanel"
                                                    aria-labelledby="wali-kelas-tab-<?php echo (int)$kelas['id_kelas']; ?>"
                                                >
                                                    <div class="table-responsive">
                                                        <table class="table table-striped table-bordered mb-0">
                                                            <thead>
                                                                <tr>
                                                                    <th style="width: 60px;">No</th>
                                                                    <th>Nama Siswa</th>
                                                                    <th style="width: 180px;">NISN</th>
                                                                    <th style="width: 180px;">Status Kehadiran</th>
                                                                </tr>
                                                            </thead>
                                                            <tbody>
                                                                <?php if (!empty($students_in_class)): ?>
                                                                    <?php foreach ($students_in_class as $idx => $siswa): ?>
                                                                        <?php
                                                                        $status = $siswa['keterangan'] ?? 'Belum Mengisi Kehadiran';
                                                                        $badge_class = '';
                                                                        switch (strtolower($status)) {
                                                                            case 'hadir':
                                                                                $badge_class = 'badge-success';
                                                                                break;
                                                                            case 'sakit':
                                                                                $badge_class = 'badge-warning';
                                                                                break;
                                                                            case 'izin':
                                                                                $badge_class = 'badge-info';
                                                                                break;
                                                                            case 'alpa':
                                                                            case 'berhalangan':
                                                                                $badge_class = 'badge-danger';
                                                                                break;
                                                                            default:
                                                                                $badge_class = 'badge-secondary';
                                                                        }
                                                                        ?>
                                                                        <tr>
                                                                            <td><?php echo $idx + 1; ?></td>
                                                                            <td><?php echo htmlspecialchars($siswa['nama_siswa']); ?></td>
                                                                            <td><?php echo htmlspecialchars($siswa['nisn']); ?></td>
                                                                            <td>
                                                                                <span class="badge <?php echo $badge_class; ?>">
                                                                                    <?php echo htmlspecialchars($status); ?>
                                                                                </span>
                                                                            </td>
                                                                        </tr>
                                                                    <?php endforeach; ?>
                                                                <?php else: ?>
                                                                    <tr>
                                                                        <td colspan="4" class="text-center">Tidak ada data siswa untuk kelas ini.</td>
                                                                    </tr>
                                                                <?php endif; ?>
                                                            </tbody>
                                                        </table>
                                                    </div>
                                                </div>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="text-center py-4 text-muted">
                                            Tidak ada data kelas yang dapat diakses.
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
            
    <!-- Modal QR Code -->
    <div class="modal fade" id="qrCodeModal" tabindex="-1" role="dialog" aria-labelledby="qrCodeModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="qrCodeModalLabel">QR Code Guru</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <div class="modal-body text-center">
                    <p>Gunakan QR Code ini untuk kehadiran.</p>
                    <?php if (!empty($teacher['nuptk'])): ?>
                        <img src="https://api.qrserver.com/v1/create-qr-code/?size=250x250&data=<?php echo $teacher['nuptk']; ?>" alt="QR Code" class="img-fluid" style="width: 250px; height: 250px;">
                        <h5 class="mt-3"><?php echo htmlspecialchars($teacher['nama_guru']); ?></h5>
                        <p class="text-muted">NUPTK: <?php echo htmlspecialchars($teacher['nuptk']); ?></p>
                    <?php else: ?>
                        <div class="alert alert-warning">NUPTK belum tersedia. Silakan hubungi admin.</div>
                    <?php endif; ?>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>
    <?php
    include '../templates/user_footer.php'; 
    ?>
