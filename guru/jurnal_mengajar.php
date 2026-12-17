<?php
require_once '../config/database.php';
require_once '../config/functions.php';

$attendance_times = getAttendanceTimeSettings($pdo);

// Check if user is logged in and has guru or wali level
if (!isAuthorized(['guru', 'wali'])) {
    redirect('../login.php');
}

// Get teacher information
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
    die('Error: Teacher data not found');
}

// Get classes
$classes = [];
if (!empty($teacher['mengajar'])) {
    $mengajar_decoded = json_decode($teacher['mengajar'], true);
    if (is_array($mengajar_decoded) && !empty($mengajar_decoded)) {
        $all_classes_stmt = $pdo->query("SELECT * FROM tb_kelas ORDER BY nama_kelas ASC");
        $all_classes = $all_classes_stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($mengajar_decoded as $kelas_id) {
            $kelas_id_int = is_numeric($kelas_id) ? (int)$kelas_id : null;
            foreach ($all_classes as $kelas) {
                $match = false;
                if ($kelas_id_int !== null && $kelas['id_kelas'] == $kelas_id_int) {
                    $match = true;
                } elseif ((string)$kelas['id_kelas'] == (string)$kelas_id) {
                    $match = true;
                } elseif ($kelas['nama_kelas'] == $kelas_id) {
                    $match = true;
                }
                if ($match) {
                    $exists = false;
                    foreach ($classes as $existing_class) {
                        if ($existing_class['id_kelas'] == $kelas['id_kelas']) {
                            $exists = true;
                            break;
                        }
                    }
                    if (!$exists) {
                        $classes[] = $kelas;
                    }
                    break;
                }
            }
        }
    }
}

// Also add the homeroom class if not already in the list
$stmt_wali = $pdo->prepare("SELECT * FROM tb_kelas WHERE wali_kelas = ?");
$stmt_wali->execute([$teacher['nama_guru']]);
$homeroom_class = $stmt_wali->fetch(PDO::FETCH_ASSOC);

if ($homeroom_class) {
    $exists = false;
    foreach ($classes as $c) {
        if ($c['id_kelas'] == $homeroom_class['id_kelas']) {
            $exists = true;
            break;
        }
    }
    if (!$exists) {
        $classes[] = $homeroom_class;
    }
}

// Auto-select class if only one class available
if (count($classes) == 1 && (!isset($_GET['kelas']) || empty($_GET['kelas']))) {
    $_GET['kelas'] = $classes[0]['id_kelas'];
}

// Handle Form Submission (Add/Edit)
$jurnal_time_allowed = isAttendanceTimeAllowed($pdo, 'jurnal', date('H:i'));
if (!$jurnal_time_allowed && $_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_journal'])) {
    $message = ['type' => 'error', 'text' => getAttendanceTimeWindowMessage($pdo, 'jurnal', $attendance_times)];
}
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_journal']) && $jurnal_time_allowed) {
    $id_kelas = (int)$_POST['id_kelas'];
    
    // Handle jam_ke array
    $jam_ke_input = isset($_POST['jam_ke']) ? $_POST['jam_ke'] : [];
    if (is_array($jam_ke_input)) {
        $jam_ke = implode(',', $jam_ke_input);
    } else {
        $jam_ke = $jam_ke_input;
    }

    $mapel = $_POST['mapel'];
    $materi = $_POST['materi'];
    $tanggal = $_POST['tanggal'];
    $jenis = $_POST['jenis'] ?? 'Reguler'; // Capture jenis input
    $id_guru = $teacher['id_guru'];
    
    // Holiday Validation
    $holiday_check = isHoliday($pdo, $tanggal);
    if ($holiday_check['is_holiday']) {
        $message = ['type' => 'error', 'text' => 'Gagal menyimpan jurnal. Tanggal ' . date('d-m-Y', strtotime($tanggal)) . ' adalah hari libur (' . $holiday_check['name'] . ').'];
    } else {
        // Check for duplicate jam_ke (only for new entries)
        if (!isset($_POST['id_jurnal']) || empty($_POST['id_jurnal'])) {
            $jam_ke_array = is_array($jam_ke_input) ? $jam_ke_input : explode(',', $jam_ke);
            $duplicate_jam = [];
            
            foreach ($jam_ke_array as $jam) {
                $jam = trim($jam);
                if (empty($jam)) continue;
                
                $check_jam = $pdo->prepare("SELECT id FROM tb_jurnal WHERE tanggal = ? AND id_kelas = ? AND jenis = ? AND FIND_IN_SET(?, jam_ke)");
                $check_jam->execute([$tanggal, $id_kelas, $jenis, $jam]);
                
                if ($check_jam->rowCount() > 0) {
                    $duplicate_jam[] = $jam;
                }
            }
            
            if (!empty($duplicate_jam)) {
                $jam_list = implode(', ', $duplicate_jam);
                $message = ['type' => 'error', 'text' => 'Jam ke-' . $jam_list . ' sudah terisi pada tanggal ini. Pilih jam lain.'];
                $has_duplicate = true;
            }
        }
        
        if (!isset($has_duplicate)) {
        if (isset($_POST['id_jurnal']) && !empty($_POST['id_jurnal'])) {
        // Edit
        $id_jurnal = (int)$_POST['id_jurnal'];
        // Check ownership
        $check_stmt = $pdo->prepare("SELECT id FROM tb_jurnal WHERE id = ? AND id_guru = ?");
        $check_stmt->execute([$id_jurnal, $id_guru]);
        if ($check_stmt->rowCount() > 0) {
            $stmt = $pdo->prepare("UPDATE tb_jurnal SET id_kelas=?, jam_ke=?, mapel=?, materi=?, tanggal=?, jenis=? WHERE id=?");
            $stmt->execute([$id_kelas, $jam_ke, $mapel, $materi, $tanggal, $jenis, $id_jurnal]);

            $nama_guru = $teacher['nama_guru'];
            $role_label = ($_SESSION['level'] == 'wali') ? 'Wali' : 'Guru';
            $nama_kelas_log = $id_kelas;
            foreach ($classes as $c) {
                if ($c['id_kelas'] == $id_kelas) {
                    $nama_kelas_log = $c['nama_kelas'];
                    break;
                }
            }
            
            $notif_msg = "$nama_guru ($role_label) memperbarui jurnal $mapel kelas $nama_kelas_log pada " . date('d-m-Y H:i');
            createNotification($pdo, $notif_msg, 'jurnal_mengajar.php?kelas=' . $id_kelas, 'jurnal_mengajar');

            // Log activity
            $log_desc = "$nama_guru memperbarui jurnal mengajar kelas $nama_kelas_log ($mapel)";
            logActivity($pdo, $teacher['nama_guru'], 'Edit Jurnal', $log_desc);

            $message = ['type' => 'success', 'text' => 'Jurnal berhasil diperbarui!'];
        } else {
            $message = ['type' => 'error', 'text' => 'Anda tidak memiliki akses untuk mengedit jurnal ini.'];
        }
    } else {
        // Add
        $stmt = $pdo->prepare("INSERT INTO tb_jurnal (id_kelas, id_guru, jam_ke, mapel, materi, tanggal, jenis) VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$id_kelas, $id_guru, $jam_ke, $mapel, $materi, $tanggal, $jenis]);
        
        // Send notification to admin
        $nama_guru = $teacher['nama_guru'];
        $role_label = ($_SESSION['level'] == 'wali') ? 'Wali' : 'Guru';
        $nama_kelas_log = $id_kelas;
        foreach ($classes as $c) {
            if ($c['id_kelas'] == $id_kelas) {
                $nama_kelas_log = $c['nama_kelas'];
                break;
            }
        }
        $notif_msg = "$nama_guru ($role_label) telah mengisi jurnal $mapel kelas $nama_kelas_log pada " . date('d-m-Y H:i');
        createNotification($pdo, $notif_msg, 'jurnal_mengajar.php?kelas=' . $id_kelas, 'jurnal_mengajar');
        
        $log_desc = "$nama_guru menambahkan jurnal mengajar kelas $nama_kelas_log ($mapel)";
        logActivity($pdo, $teacher['nama_guru'], 'Tambah Jurnal', $log_desc);

        $message = ['type' => 'success', 'text' => 'Jurnal berhasil ditambahkan!'];
    }
    }
}
}

// Handle Delete
if (isset($_POST['delete_journal'])) {
    $id_jurnal = (int)$_POST['id_jurnal'];
    $id_guru = $teacher['id_guru'];
    
    $check_stmt = $pdo->prepare("SELECT id FROM tb_jurnal WHERE id = ? AND id_guru = ?");
    $check_stmt->execute([$id_jurnal, $id_guru]);
    
    if ($check_stmt->rowCount() > 0) {
        $stmt = $pdo->prepare("DELETE FROM tb_jurnal WHERE id = ?");
        $stmt->execute([$id_jurnal]);
        
        // Log activity
        logActivity($pdo, $teacher['nama_guru'], 'Hapus Jurnal', "Menghapus jurnal mengajar ID: $id_jurnal");
        
        $message = ['type' => 'success', 'text' => 'Jurnal berhasil dihapus!'];
    } else {
        $message = ['type' => 'error', 'text' => 'Anda tidak memiliki akses untuk menghapus jurnal ini.'];
    }
}

// Handle Multiple Delete Action
if (isset($_POST['delete_multiple_journal'])) {
    $ids = $_POST['ids'] ?? [];
    $id_guru = $teacher['id_guru'];
    
    if (!empty($ids)) {
        try {
            // Filter IDs that belong to this teacher
            $placeholders = str_repeat('?,', count($ids) - 1) . '?';
            $check_sql = "SELECT id FROM tb_jurnal WHERE id IN ($placeholders) AND id_guru = ?";
            $check_params = array_merge($ids, [$id_guru]);
            
            $check_stmt = $pdo->prepare($check_sql);
            $check_stmt->execute($check_params);
            $valid_ids = $check_stmt->fetchAll(PDO::FETCH_COLUMN);
            
            if (!empty($valid_ids)) {
                $delete_placeholders = str_repeat('?,', count($valid_ids) - 1) . '?';
                $delete_stmt = $pdo->prepare("DELETE FROM tb_jurnal WHERE id IN ($delete_placeholders)");
                $delete_stmt->execute($valid_ids);
                
                $count = count($valid_ids);
                logActivity($pdo, $teacher['nama_guru'], 'Hapus Jurnal Massal', "Guru menghapus $count jurnal");
                
                $message = ['type' => 'success', 'text' => "$count data jurnal berhasil dihapus!"];
            } else {
                $message = ['type' => 'error', 'text' => 'Tidak ada jurnal yang dapat dihapus (mungkin bukan milik Anda).'];
            }
        } catch (Exception $e) {
            $message = ['type' => 'error', 'text' => 'Gagal menghapus data: ' . $e->getMessage()];
        }
    }
}

$school_profile = getSchoolProfile($pdo);
$periode_ta = getRentangTanggalTahunAjaran($school_profile['tahun_ajaran'] ?? null);
$bulan_indo = [
    '01' => 'Januari',
    '02' => 'Februari',
    '03' => 'Maret',
    '04' => 'April',
    '05' => 'Mei',
    '06' => 'Juni',
    '07' => 'Juli',
    '08' => 'Agustus',
    '09' => 'September',
    '10' => 'Oktober',
    '11' => 'November',
    '12' => 'Desember',
];

// Get entries
$journal_entries = [];
$class_info = [];
if (isset($_GET['kelas']) && !empty($_GET['kelas'])) {
    $id_kelas = (int)$_GET['kelas'];
    
    // Verify access to class
    $has_access = false;
    foreach ($classes as $c) {
        if ($c['id_kelas'] == $id_kelas) {
            $has_access = true;
            $class_info = $c;
            break;
        }
    }
    
    if ($has_access) {
        $query = "SELECT * FROM tb_jurnal WHERE id_kelas = ? AND id_guru = ?";
        $params = [$id_kelas, $teacher['id_guru']];

        if ($periode_ta) {
            $query .= " AND tanggal >= ? AND tanggal <= ?";
            $params[] = $periode_ta['mulai'];
            $params[] = $periode_ta['sampai'];
        }

        if (isset($_GET['jenis']) && !empty($_GET['jenis'])) {
            $query .= " AND jenis = ?";
            $params[] = $_GET['jenis'];
        }

        if (isset($_GET['bulan']) && preg_match('/^\d{4}-\d{2}$/', $_GET['bulan'])) {
            $query .= " AND DATE_FORMAT(tanggal, '%Y-%m') = ?";
            $params[] = $_GET['bulan'];
        }

        $query .= " ORDER BY tanggal DESC, jam_ke DESC";
        
        $stmt = $pdo->prepare($query);
        $stmt->execute($params);
        $journal_entries = $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}

$available_months = [];
$month_query = "SELECT DISTINCT DATE_FORMAT(tanggal, '%Y-%m') AS ym FROM tb_jurnal WHERE id_guru = ?";
$month_params = [$teacher['id_guru']];
if ($periode_ta) {
    $month_query .= " AND tanggal >= ? AND tanggal <= ?";
    $month_params[] = $periode_ta['mulai'];
    $month_params[] = $periode_ta['sampai'];
}
if (isset($_GET['kelas']) && !empty($_GET['kelas'])) {
    $month_query .= " AND id_kelas = ?";
    $month_params[] = (int)$_GET['kelas'];
}
if (isset($_GET['jenis']) && !empty($_GET['jenis'])) {
    $month_query .= " AND jenis = ?";
    $month_params[] = $_GET['jenis'];
}
$month_query .= " ORDER BY ym DESC";
$month_stmt = $pdo->prepare($month_query);
$month_stmt->execute($month_params);
foreach ($month_stmt->fetchAll(PDO::FETCH_COLUMN) as $ym) {
    if (is_string($ym) && preg_match('/^\d{4}-\d{2}$/', $ym)) {
        $parts = explode('-', $ym);
        $available_months[$ym] = (count($parts) === 2 && isset($bulan_indo[$parts[1]]))
            ? ($bulan_indo[$parts[1]] . ' ' . $parts[0])
            : $ym;
    }
}

// Fetch Reference Data
$jam_reguler_stmt = $pdo->prepare("SELECT * FROM tb_jam_mengajar WHERE jenis = 'Reguler' ORDER BY jam_ke ASC");
$jam_reguler_stmt->execute();
$jam_reguler_list = $jam_reguler_stmt->fetchAll(PDO::FETCH_ASSOC);

$jam_ramadhan_stmt = $pdo->prepare("SELECT * FROM tb_jam_mengajar WHERE jenis = 'Ramadhan' ORDER BY jam_ke ASC");
$jam_ramadhan_stmt->execute();
$jam_ramadhan_list = $jam_ramadhan_stmt->fetchAll(PDO::FETCH_ASSOC);

// Combined list for frontend dropdown (tetap mengirim struktur lama ke JavaScript)
$jam_mengajar_list = array_merge($jam_reguler_list, $jam_ramadhan_list);

// Create mapping for time calculation per jenis
$jam_map = [
    'Reguler' => [],
    'Ramadhan' => []
];

foreach ($jam_reguler_list as $jam) {
    $jam_map['Reguler'][$jam['jam_ke']] = [
        'mulai' => date('H:i', strtotime($jam['waktu_mulai'])),
        'selesai' => date('H:i', strtotime($jam['waktu_selesai']))
    ];
}

foreach ($jam_ramadhan_list as $jam) {
    $jam_map['Ramadhan'][$jam['jam_ke']] = [
        'mulai' => date('H:i', strtotime($jam['waktu_mulai'])),
        'selesai' => date('H:i', strtotime($jam['waktu_selesai']))
    ];
}

$mapel_list = getFilteredSubjects($pdo);

// Get schedule map (class_id => [mapels])
$schedule_stmt = $pdo->prepare("
    SELECT DISTINCT m.nama_mapel, j.kelas_id 
    FROM tb_mata_pelajaran m
    JOIN tb_jadwal_pelajaran j ON m.id_mapel = j.mapel_id
    WHERE j.guru_id = ?
    AND m.nama_mapel NOT LIKE '%Asmaul Husna%' 
    AND m.nama_mapel NOT LIKE '%Upacara%' 
    AND m.nama_mapel NOT LIKE '%Istirahat%' 
    AND m.nama_mapel NOT LIKE '%Kepramukaan%' 
    AND m.nama_mapel NOT LIKE '%Ekstrakurikuler%'
    ORDER BY m.nama_mapel ASC
");
$schedule_stmt->execute([$teacher['id_guru']]);
$schedule_rows = $schedule_stmt->fetchAll(PDO::FETCH_ASSOC);

$schedule_map = [];
foreach ($schedule_rows as $row) {
    $schedule_map[$row['kelas_id']][] = $row['nama_mapel'];
}

// If no specific subjects found in schedule, fallback to all subjects (safety net)
// Disabled as per user request to strictly follow schedule
/*
if (empty($mapel_list)) {
$mapel_stmt = $pdo->query("SELECT DISTINCT nama_mapel FROM tb_mata_pelajaran WHERE (jenis_mapel IS NULL OR jenis_mapel = 'Akademik') AND nama_mapel NOT LIKE '%Asmaul Husna%' AND nama_mapel NOT LIKE '%Upacara%' AND nama_mapel NOT LIKE '%Istirahat%' AND nama_mapel NOT LIKE '%Kepramukaan%' AND nama_mapel NOT LIKE '%Ekstrakurikuler%' ORDER BY nama_mapel ASC");
    $mapel_list = $mapel_stmt->fetchAll(PDO::FETCH_ASSOC);
}
*/

$page_title = 'Jurnal Mengajar';

// Libraries
$css_libs = [
    'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/css/select2.min.css'
];
$js_libs = [
    'https://cdn.jsdelivr.net/npm/sweetalert2@11',
    'https://cdn.jsdelivr.net/npm/select2@4.1.0-rc.0/dist/js/select2.min.js'
];

$js_page = [
    "
    var jamRegulerList = " . json_encode($jam_reguler_list) . ";
    var jamRamadhanList = " . json_encode($jam_ramadhan_list) . ";
    var teacherSchedule = " . json_encode($schedule_map) . ";
    var allMapels = " . json_encode(array_column($mapel_list, 'nama_mapel')) . ";

    function updateMapelOptions(classId) {
        var \$mapelSelect = $('select[name=\"mapel\"]');
        \$mapelSelect.empty();
        \$mapelSelect.append('<option value=\"\">-- Pilih Mata Pelajaran --</option>');
        
        var mapels = allMapels;
        
        mapels.forEach(function(mapel) {
            var option = new Option(mapel, mapel, false, false);
            \$mapelSelect.append(option);
        });
        
        \$mapelSelect.trigger('change');
    }

    function updateJamOptions(selectedJenis, selectedValues = []) {
        var \$jamSelect = $('select[name=\"jam_ke[]\"]');
        \$jamSelect.empty();

        var sourceList = selectedJenis === 'Ramadhan' ? jamRamadhanList : jamRegulerList;

        sourceList.forEach(function(jam) {
            if (['A', 'B', 'C'].includes(jam.jam_ke)) return;

            var startTime = jam.waktu_mulai.substring(0, 5);
            var endTime = jam.waktu_selesai.substring(0, 5);
            var label = jam.jam_ke + ' (' + startTime + ' - ' + endTime + ')';

            var option = new Option(label, jam.jam_ke, false, false);
            \$jamSelect.append(option);
        });

        if (selectedValues.length > 0) {
            \$jamSelect.val(selectedValues).trigger('change');
        } else {
            \$jamSelect.val(null).trigger('change');
        }
    }

    $(document).ready(function() {
        // Initialize Select2 inside modal
        $('#jurnalModal select[name=\"mapel\"], #jurnalModal select[name=\"id_kelas\"], #jurnalModal select[name=\"jenis\"]').each(function() {
            var elItem = $(this);
            if (elItem.hasClass('select2-hidden-accessible')) { elItem.select2('destroy'); }
            elItem.select2({ width: '100%', dropdownParent: $('#jurnalModal') });
        });
        var jSelObj = $('#jurnalModal select[name=\"jam_ke[]\"]');
        if (jSelObj.hasClass('select2-hidden-accessible')) { try { jSelObj.select2('destroy'); } catch (errObj1) {} }
        jSelObj.select2({
            width: '100%',
            dropdownParent: $('#jurnalModal'),
            placeholder: 'Pilih Jam Ke',
            allowClear: true,
            closeOnSelect: false
        });


        $('#jenis_jadwal').change(function() {
            updateJamOptions($(this).val());
        });
        
        // Update mapel options when class changes in modal
        $('select[name=\"id_kelas\"]').change(function() {
            updateMapelOptions($(this).val());
        });

        // Check all functionality
        $('#check-all').click(function() {
            $('.check-item').prop('checked', this.checked);
            toggleBulkDeleteBtn();
        });

        $(document).on('change', '.check-item', function() {
            toggleBulkDeleteBtn();
            if ($('.check-item:checked').length == $('.check-item').length) {
                $('#check-all').prop('checked', true);
            } else {
                $('#check-all').prop('checked', false);
            }
        });
    });

    function toggleBulkDeleteBtn() {
        if ($('.check-item:checked').length > 0) {
            $('#btn-bulk-delete').show();
        } else {
            $('#btn-bulk-delete').hide();
        }
    }

    function bulkDelete() {
        var ids = [];
        $('.check-item:checked').each(function() {
            ids.push($(this).val());
        });

        if (ids.length > 0) {
            Swal.fire({
                title: 'Apakah Anda yakin?',
                text: ids.length + ' data jurnal akan dihapus permanen!',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#d33',
                cancelButtonColor: '#3085d6',
                confirmButtonText: 'Ya, hapus!',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed) {
                    var form = document.createElement('form');
                    form.method = 'POST';
                    form.action = '';

                    ids.forEach(function(id) {
                        var input = document.createElement('input');
                        input.type = 'hidden';
                        input.name = 'ids[]';
                        input.value = id;
                        form.appendChild(input);
                    });

                    var inputAction = document.createElement('input');
                    inputAction.type = 'hidden';
                    inputAction.name = 'delete_multiple_journal';
                    inputAction.value = '1';
                    form.appendChild(inputAction);

                    document.body.appendChild(form);
                    form.submit();
                }
            });
        }
    }

    function openModal(type, data = null) {
        if (type === 'add') {
            $('#modalTitle').text('Tambah Jurnal');
            $('#formJurnal')[0].reset();
            $('#id_jurnal').val('');
            
            // Default jenis and dynamic update
            $('#jenis_jadwal').val('Reguler');
            updateJamOptions('Reguler');
            
            // Set default date to today
            var today = new Date().toLocaleString('en-CA', { timeZone: 'Asia/Jakarta', year: 'numeric', month: '2-digit', day: '2-digit' });
            $('input[name=\"tanggal\"]').val(today);
            
            // Set class if selected
            var urlParams = new URLSearchParams(window.location.search);
            var defaultClass = '';
            if(urlParams.has('kelas')) {
                defaultClass = urlParams.get('kelas');
                $('select[name=\"id_kelas\"]').val(defaultClass);
            }
            updateMapelOptions(defaultClass);
            
        } else {
            $('#modalTitle').text('Edit Jurnal');
            $('#id_jurnal').val(data.id);
            $('select[name=\"id_kelas\"]').val(data.id_kelas);
            $('input[name=\"tanggal\"]').val(data.tanggal);
            
            // Set jenis and update options
            var jenis = data.jenis || 'Reguler';
            $('#jenis_jadwal').val(jenis);
            
            // Handle multiselect jam_ke
            var jamKeValues = data.jam_ke.toString().split(',');
            jamKeValues = jamKeValues.map(function(item) { return item.trim(); });
            
            updateJamOptions(jenis, jamKeValues);
            
            // Update mapel options first
            updateMapelOptions(data.id_kelas);
            
            // Then set the value
            // Timeout needed to ensure options are rendered if select2 is used (though standard select is fast)
            setTimeout(function() {
                $('select[name=\"mapel\"]').val(data.mapel).trigger('change');
            }, 50);
            
            $('textarea[name=\"materi\"]').val(data.materi);
        }
        $('#jurnalModal').modal('show');
    }

    function confirmDelete(id) {
        Swal.fire({
            title: 'Hapus Jurnal?',
            text: 'Data tidak bisa dikembalikan!',
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#d33',
            confirmButtonText: 'Ya, Hapus!'
        }).then((result) => {
            if (result.isConfirmed) {
                var form = document.createElement('form');
                form.method = 'POST';
                form.action = '';
                
                var inputId = document.createElement('input');
                inputId.type = 'hidden';
                inputId.name = 'id_jurnal';
                inputId.value = id;
                
                var inputDelete = document.createElement('input');
                inputDelete.type = 'hidden';
                inputDelete.name = 'delete_journal';
                inputDelete.value = '1';
                
                form.appendChild(inputId);
                form.appendChild(inputDelete);
                document.body.appendChild(form);
                form.submit();
            }
        });
    }
    "
];

include '../templates/header.php';
?>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Jurnal Mengajar</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Jurnal Mengajar</div>
            </div>
        </div>

        <div class="alert alert-info d-flex flex-wrap align-items-center" role="status">
            <div class="mr-3 mb-1 mb-md-0">
                <i class="fas fa-book-open mr-1"></i> <strong>Jam Pengisian Jurnal:</strong> <?= htmlspecialchars(getAttendanceTimeWindowLabel($pdo, 'jurnal', $attendance_times)) ?> WIB
            </div>
            <div class="small text-muted">Jurnal mengajar dapat diisi pada rentang waktu tersebut.</div>
        </div>

        <?php if (isset($message)): ?>
        <script>
            document.addEventListener('DOMContentLoaded', function() {
                Swal.fire({
                    title: '<?php echo $message['type'] === 'success' ? 'Sukses!' : 'Info!'; ?>',
                    text: '<?php echo addslashes($message['text']); ?>',
                    icon: '<?php echo $message['type']; ?>',
                    timer: 3000,
                    showConfirmButton: false
                });
            });
        </script>
        <?php endif; ?>

        <div class="row">
            <div class="col-12">
                <div class="card">
                    <div class="card-body">
                        <form method="GET" action="">
                            <?php if (isset($_GET['session_type'])): ?>
                            <input type="hidden" name="session_type" value="<?php echo htmlspecialchars($_GET['session_type']); ?>">
                            <?php endif; ?>
                            <?php if (count($classes) > 1): ?>
                            <div class="form-group row mb-4">
                                <label class="col-form-label text-md-right col-12 col-md-3 col-lg-3">Pilih Kelas</label>
                                <div class="col-sm-12 col-md-7">
                                    <select class="form-control" name="kelas" onchange="this.form.submit()">
                                        <option value="">-- Pilih Kelas --</option>
                                        <?php foreach ($classes as $class): ?>
                                            <option value="<?php echo $class['id_kelas']; ?>" <?php echo (isset($_GET['kelas']) && $_GET['kelas'] == $class['id_kelas']) ? 'selected' : ''; ?>>
                                                <?php echo htmlspecialchars($class['nama_kelas']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            </div>
                            <?php else: ?>
                                <?php if (!empty($classes)): ?>
                                <input type="hidden" name="kelas" value="<?php echo $classes[0]['id_kelas']; ?>">
                                
                                <?php endif; ?>
                            <?php endif; ?>

                            <div class="row">
                                <div class="col-12 col-md-6 mb-4">
                                    <div class="form-group mb-0">
                                        <label>Jenis Jadwal</label>
                                        <select class="form-control" name="jenis" onchange="this.form.submit()">
                                            <option value="">-- Semua Jenis --</option>
                                            <option value="Reguler" <?php echo (isset($_GET['jenis']) && $_GET['jenis'] == 'Reguler') ? 'selected' : ''; ?>>Reguler</option>
                                            <option value="Ramadhan" <?php echo (isset($_GET['jenis']) && $_GET['jenis'] == 'Ramadhan') ? 'selected' : ''; ?>>Ramadhan</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="col-12 col-md-6 mb-4">
                                    <div class="form-group mb-0">
                                        <label>Bulan</label>
                                        <select class="form-control" name="bulan" onchange="this.form.submit()">
                                            <option value="">-- Semua Bulan --</option>
                                            <?php foreach ($available_months as $bulan_value => $bulan_label): ?>
                                                <option value="<?php echo $bulan_value; ?>" <?php echo (isset($_GET['bulan']) && $_GET['bulan'] === $bulan_value) ? 'selected' : ''; ?>>
                                                    <?php echo htmlspecialchars($bulan_label); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        <?php if (isset($_GET['kelas']) && !empty($_GET['kelas'])): ?>
        <div class="row">
            <div class="col-12">
                <div class="card mb-4">
                    <div class="card-header d-flex justify-content-between align-items-center flex-wrap" style="gap: 8px;">
                        <h4>Jurnal - <?php echo isset($class_info['nama_kelas']) ? htmlspecialchars($class_info['nama_kelas']) : ''; ?> (<?= count($journal_entries) ?>)</h4>
                        <div class="d-flex align-items-center flex-wrap" style="gap: 6px;">
                            <div class="btn-group mr-1">
                                <?php
                                $sess_param = isset($_GET['session_type']) ? urlencode($_GET['session_type']) : 'guru';
                                ?>
                                <a href="../config/export_jurnal_pdf?session_type=<?php echo $sess_param; ?>&kelas=<?php echo $_GET['kelas'] ?? ''; ?>&jenis=<?php echo $_GET['jenis'] ?? ''; ?>&bulan=<?php echo $_GET['bulan'] ?? ''; ?>" target="_blank" class="btn btn-danger btn-sm">
                                    <i class="fas fa-file-pdf"></i> PDF
                                </a>
                                <a href="../config/export_jurnal_excel?session_type=<?php echo $sess_param; ?>&kelas=<?php echo $_GET['kelas'] ?? ''; ?>&jenis=<?php echo $_GET['jenis'] ?? ''; ?>&bulan=<?php echo $_GET['bulan'] ?? ''; ?>" target="_blank" class="btn btn-success btn-sm">
                                    <i class="fas fa-file-excel"></i> Excel
                                </a>
                            </div>
                            <div class="custom-checkbox custom-control mr-1" title="Pilih semua">
                                <input type="checkbox" class="custom-control-input" id="check-all">
                                <label class="custom-control-label font-weight-bold small" for="check-all">Pilih semua</label>
                            </div>
                            <button id="btn-bulk-delete" class="btn btn-danger btn-sm" style="display: none;" onclick="bulkDelete()">
                                <i class="fas fa-trash"></i>
                            </button>
                            <button class="btn btn-primary btn-sm" onclick="openModal('add')"><i class="fas fa-plus"></i> Tambah</button>
                        </div>
                    </div>
                </div>

                <style>
                .jurnal-timeline { position: relative; padding: 6px 0 6px 8px; }
                .jurnal-timeline::before { content: ''; position: absolute; left: 57px; top: 10px; bottom: 10px; width: 3px; border-radius: 3px; background: linear-gradient(180deg, #6777ef, #3abaf4); opacity: .35; }
                .jurnal-month { position: relative; z-index: 1; display: inline-block; margin: 14px 0 14px 34px; padding: 4px 16px; border-radius: 20px; background: #6777ef; color: #fff; font-weight: 800; font-size: 12px; letter-spacing: .3px; box-shadow: 0 4px 10px rgba(103,119,239,.35); }
                .jurnal-month:first-child { margin-top: 0; }
                .jurnal-item { position: relative; display: flex; gap: 14px; margin-bottom: 14px; }
                .jurnal-date { flex: 0 0 76px; text-align: center; z-index: 1; }
                .jurnal-date .d { display: block; width: 46px; height: 46px; margin: 0 auto; border-radius: 50%; background: #fff; border: 3px solid var(--tl-color, #6777ef); color: var(--tl-color, #6777ef); font-weight: 800; font-size: 17px; line-height: 40px; box-shadow: 0 3px 8px rgba(0,0,0,.10); }
                .jurnal-date .m { display: block; margin-top: 3px; font-size: 10.5px; font-weight: 800; color: #6c757d; text-transform: uppercase; }
                .jurnal-card { flex: 1; min-width: 0; background: #fff; border: 1px solid #e9edf5; border-radius: 12px; box-shadow: 0 4px 14px rgba(20,30,70,.07); padding: 12px 14px; border-left: 4px solid var(--tl-color, #6777ef); transition: box-shadow .2s ease, transform .2s ease; }
                .jurnal-card:hover { box-shadow: 0 10px 26px rgba(20,30,70,.13); transform: translateY(-2px); }
                @media (max-width: 575.98px) {
                    .jurnal-timeline::before { left: 47px; }
                    .jurnal-item { gap: 10px; }
                    .jurnal-date { flex-basis: 60px; }
                    .jurnal-date .d { width: 38px; height: 38px; font-size: 15px; line-height: 32px; }
                }
                </style>

                <?php if (empty($journal_entries)): ?>
                    <div class="card border-0 shadow-sm" style="border-radius: 12px;">
                        <div class="card-body p-5 text-center text-muted">
                            <i class="fas fa-book fa-3x mb-3"></i><br>
                            Belum ada entri jurnal pada filter ini.
                        </div>
                    </div>
                <?php else: ?>
                    <?php
                    $bulan_id = ['', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];
                    $cur_month = '';
                    ?>
                    <div class="jurnal-timeline">
                        <?php foreach ($journal_entries as $journal): ?>
                            <?php
                            $mk = date('Y-m', strtotime($journal['tanggal']));
                            if ($mk !== $cur_month) {
                                $cur_month = $mk;
                                echo '<div class="jurnal-month"><i class="far fa-calendar-alt mr-1"></i>' . $bulan_id[(int)date('n', strtotime($journal['tanggal']))] . ' ' . date('Y', strtotime($journal['tanggal'])) . '</div>';
                            }
                            $jenis_jurnal_tl = $journal['jenis'] ?? 'Reguler';
                            $tl_color = $jenis_jurnal_tl === 'Ramadhan' ? '#ffa426' : '#6777ef';
                            $is_own = $journal['id_guru'] == $teacher['id_guru'];

                            $jam_ke_arr = explode(',', (string)$journal['jam_ke']);
                            $jam_ke_arr = array_map('trim', $jam_ke_arr);
                            sort($jam_ke_arr, SORT_NUMERIC);
                            $first_jam = $jam_ke_arr[0];
                            $last_jam = end($jam_ke_arr);
                            $waktu_tl = '';
                            if (isset($jam_map[$jenis_jurnal_tl][$first_jam]) && isset($jam_map[$jenis_jurnal_tl][$last_jam])) {
                                $waktu_tl = $jam_map[$jenis_jurnal_tl][$first_jam]['mulai'] . ' - ' . $jam_map[$jenis_jurnal_tl][$last_jam]['selesai'];
                            }
                            ?>
                            <div class="jurnal-item">
                                <div class="jurnal-date" style="--tl-color: <?= $tl_color ?>;">
                                    <span class="d"><?= date('d', strtotime($journal['tanggal'])) ?></span>
                                    <span class="m"><?= mb_substr($bulan_id[(int)date('n', strtotime($journal['tanggal']))], 0, 3) ?></span>
                                </div>
                                <div class="jurnal-card" style="--tl-color: <?= $tl_color ?>;">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap mb-1" style="gap: 6px;">
                                        <div class="d-flex flex-wrap" style="gap: 6px;">
                                            <span class="badge px-2 py-1 font-weight-bold" style="background: <?= $tl_color ?>1a; color: <?= $tl_color ?>; font-size: 11px; border-radius: 6px;">
                                                <i class="fas fa-book-open mr-1"></i><?= htmlspecialchars($journal['mapel']) ?>
                                            </span>
                                            <span class="badge badge-light border font-weight-bold" style="font-size: 11px; border-radius: 6px;">Jam ke-<?= htmlspecialchars($journal['jam_ke']) ?></span>
                                            <span class="badge <?= $jenis_jurnal_tl === 'Ramadhan' ? 'badge-warning' : 'badge-primary' ?>" style="font-size: 11px; border-radius: 6px;"><?= htmlspecialchars($jenis_jurnal_tl) ?></span>
                                        </div>
                                        <?php if ($is_own): ?>
                                            <div class="custom-checkbox custom-control">
                                                <input type="checkbox" class="custom-control-input check-item" id="checkbox-<?php echo $journal['id']; ?>" value="<?php echo $journal['id']; ?>">
                                                <label class="custom-control-label" for="checkbox-<?php echo $journal['id']; ?>"></label>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                    <h6 class="font-weight-bold text-dark mb-1" style="font-size: 14px;"><?= htmlspecialchars($journal['materi']) ?></h6>
                                    <div class="small text-muted mb-2" style="font-size: 11.5px; line-height: 1.8;">
                                        <span class="mr-3"><i class="far fa-calendar-alt mr-1"></i><?= date('d/m/Y', strtotime($journal['tanggal'])) ?></span>
                                        <?php if ($waktu_tl !== ''): ?>
                                            <span class="mr-3"><i class="far fa-clock mr-1"></i><?= htmlspecialchars($waktu_tl) ?></span>
                                        <?php endif; ?>
                                        <span><i class="fas fa-history mr-1"></i>Dicatat <?= date('d/m/Y H:i', strtotime($journal['created_at'])) ?></span>
                                    </div>
                                    <?php if ($is_own): ?>
                                        <div class="pt-2 border-top d-flex flex-wrap" style="gap: 6px;">
                                            <button class="btn btn-warning btn-sm px-2 font-weight-bold" onclick='openModal("edit", <?php echo htmlspecialchars(json_encode($journal), ENT_QUOTES, 'UTF-8'); ?>)' title="Edit" style="border-radius: 6px; font-size: 11.5px;">
                                                <i class="fas fa-edit mr-1"></i>Edit
                                            </button>
                                            <button class="btn btn-danger btn-sm px-2 font-weight-bold" onclick="confirmDelete(<?php echo $journal['id']; ?>)" title="Hapus" style="border-radius: 6px; font-size: 11.5px;">
                                                <i class="fas fa-trash mr-1"></i>Hapus
                                            </button>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>
</div>

<!-- Modal -->
<div class="modal fade" id="jurnalModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="modalTitle">Tambah Jurnal</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form id="formJurnal" method="POST">
                <div class="modal-body">
                    <input type="hidden" name="save_journal" value="1">
                    <input type="hidden" name="id_jurnal" id="id_jurnal">

                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Kelas</label>
                                <select name="id_kelas" class="form-control" required>
                                    <?php foreach ($classes as $class): ?>
                                        <option value="<?php echo $class['id_kelas']; ?>"><?php echo htmlspecialchars($class['nama_kelas']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Tanggal</label>
                                <input type="date" name="tanggal" class="form-control" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Jenis Jadwal</label>
                                <select name="jenis" id="jenis_jadwal" class="form-control" required>
                                    <option value="Reguler">Reguler</option>
                                    <option value="Ramadhan">Ramadhan</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Jam Ke</label>
                                <select name="jam_ke[]" class="form-control" multiple required>
                                    <?php foreach ($jam_mengajar_list as $jam): ?>
                                        <?php if (in_array($jam['jam_ke'], ['A', 'B', 'C'])) continue; ?>
                                        <option value="<?php echo $jam['jam_ke']; ?>">
                                            <?php echo $jam['jam_ke'] . ' (' . date('H:i', strtotime($jam['waktu_mulai'])) . ' - ' . date('H:i', strtotime($jam['waktu_selesai'])) . ')'; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                <label>Mata Pelajaran</label>
                                <select name="mapel" class="form-control" required>
                                    <option value="">-- Pilih Mata Pelajaran --</option>
                                    <?php foreach ($mapel_list as $mpl): ?>
                                        <option value="<?php echo htmlspecialchars($mpl['nama_mapel']); ?>">
                                            <?php echo htmlspecialchars($mpl['nama_mapel']); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="col-12">
                            <div class="form-group mb-0">
                                <label>Materi Pokok</label>
                                <textarea name="materi" class="form-control" style="height: 100px" required></textarea>
                            </div>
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

<?php include '../templates/footer.php'; ?>
