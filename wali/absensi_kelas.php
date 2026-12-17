<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/pramuka_latihan.php';

$attendance_times = getAttendanceTimeSettings($pdo);

// Check if user is logged in and has admin, wali, or guru level
if (!isAuthorized(['admin', 'wali', 'guru'])) {
    redirect('../login.php');
}

// Get school profile
$school_profile = getSchoolProfile($pdo);

// Get teacher information
if (isset($_SESSION['nama_guru']) && !empty($_SESSION['nama_guru'])) {
    $teacher_name = $_SESSION['nama_guru'];
} else {
    // For traditional login via tb_pengguna, get teacher name
    if ($_SESSION['level'] == 'wali' || $_SESSION['level'] == 'guru') {
        // Check if user_id is id_guru or id_pengguna
        $stmt = $pdo->prepare("SELECT nama_guru FROM tb_guru WHERE id_guru = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $teacher_result = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if (!$teacher_result) {
            // Try to find via tb_pengguna
            $stmt = $pdo->prepare("SELECT g.nama_guru FROM tb_guru g JOIN tb_pengguna p ON g.id_guru = p.id_guru WHERE p.id_pengguna = ?");
            $stmt->execute([$_SESSION['user_id']]);
            $teacher_result = $stmt->fetch(PDO::FETCH_ASSOC);
        }
    } else {
        // Traditional login via tb_pengguna
        $stmt = $pdo->prepare("SELECT g.nama_guru FROM tb_guru g JOIN tb_pengguna p ON g.id_guru = p.id_guru WHERE p.id_pengguna = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $teacher_result = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    $teacher_name = $teacher_result['nama_guru'] ?? $_SESSION['username'];
    
    // Ensure nama_guru is set in session for consistent navbar display
    if ($teacher_result && isset($teacher_result['nama_guru'])) {
        $_SESSION['nama_guru'] = $teacher_result['nama_guru'];
    }
}

// Get teacher info and accessible classes
$id_guru = null;
if ($_SESSION['level'] == 'guru' || $_SESSION['level'] == 'wali') {
    $stmt = $pdo->prepare("SELECT * FROM tb_guru WHERE id_guru = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($teacher) {
        $id_guru = (int)$teacher['id_guru'];
    }
} else {
    $stmt = $pdo->prepare("SELECT g.* FROM tb_guru g JOIN tb_pengguna p ON g.id_guru = p.id_guru WHERE p.id_pengguna = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $teacher = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($teacher) {
        $id_guru = (int)$teacher['id_guru'];
    }
}
if (!$id_guru && isset($_SESSION['user_id'])) {
    $id_guru = (int)$_SESSION['user_id'];
}

// Get the class that the wali teaches
$wali_kelas_stmt = $pdo->prepare("SELECT id_kelas, nama_kelas FROM tb_kelas WHERE wali_kelas = ?");
$wali_kelas_stmt->execute([$teacher_name]);
$wali_kelas = $wali_kelas_stmt->fetch(PDO::FETCH_ASSOC);

// Accessible classes for multi-class guru/wali
$classes = [];
if ($id_guru > 0) {
    $classes = getTeacherAccessibleClasses($pdo, $id_guru);
}
if (empty($classes) && $wali_kelas) {
    $classes = [$wali_kelas];
}

// Determine selected class
$selected_class_id = 0;
if (isset($_GET['kelas']) && !empty($_GET['kelas'])) {
    $selected_class_id = (int)$_GET['kelas'];
} elseif (isset($_POST['id_kelas']) && !empty($_POST['id_kelas'])) {
    $selected_class_id = (int)$_POST['id_kelas'];
} elseif ($wali_kelas) {
    $selected_class_id = (int)$wali_kelas['id_kelas'];
} elseif (!empty($classes)) {
    $selected_class_id = (int)$classes[0]['id_kelas'];
}

// Find current class info
$current_class_info = null;
foreach ($classes as $c) {
    if ((int)$c['id_kelas'] === $selected_class_id) {
        $current_class_info = $c;
        break;
    }
}
if (!$current_class_info && $wali_kelas) {
    $current_class_info = $wali_kelas;
    $selected_class_id = (int)$wali_kelas['id_kelas'];
}

// Kehadiran disimpan per kelas lewat tombol "Simpan Kehadiran Kelas" (bukan auto-save per siswa)

// Handle form submission for attendance
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['save_attendance'])) {
    // Time validation mengikuti pengaturan madrasah
    if (!isAttendanceTimeAllowed($pdo, 'siswa', date('H:i'))) {
        $message = ['type' => 'danger', 'text' => getAttendanceTimeWindowMessage($pdo, 'siswa', $attendance_times)];
    } else {
    $id_kelas = (int)($_POST['id_kelas'] ?? $selected_class_id);
    $tanggal = $_POST['tanggal'];
    $holiday = isSchoolHoliday($pdo, $tanggal);
    if ($holiday['is_holiday']) {
        $message = ['type' => 'danger', 'text' => 'Hari libur: ' . $holiday['name'] . '. Kehadiran siswa tidak dapat disimpan untuk tanggal ini.'];
    } else {
        // Only process students that are actually in the POST data
        // This prevents DataTables pagination from affecting students on other pages
        $saved_count = 0;
        foreach ($_POST as $key => $value) {
            // Check if this is a keterangan field (keterangan_[id_siswa])
            if (strpos($key, 'keterangan_') === 0) {
                $id_siswa = (int)str_replace('keterangan_', '', $key);
                $keterangan = $value;

                // Check if attendance already exists for this student and date
                $check_stmt = $pdo->prepare("SELECT * FROM tb_absensi WHERE id_siswa = ? AND tanggal = ?");
                $check_stmt->execute([$id_siswa, $tanggal]);
                $existing_row = $check_stmt->fetch(PDO::FETCH_ASSOC);

                // Reset ke Belum Absen (klik ulang tombol aktif)
                if ($keterangan === '') {
                    if ($existing_row) {
                        $delete_stmt = $pdo->prepare("DELETE FROM tb_absensi WHERE id_siswa = ? AND tanggal = ?");
                        $delete_stmt->execute([$id_siswa, $tanggal]);
                        $saved_count++;
                        if (function_exists('updateSholatAttendance')) {
                            updateSholatAttendance($pdo, (int)$id_siswa, (string)$tanggal, '');
                        }
                    }
                    if (function_exists('pramukaLatihanSyncFromDaily')) {
                        $id_guru_sync = in_array($_SESSION['level'] ?? '', ['admin', 'tata_usaha'], true) ? null : ($_SESSION['user_id'] ?? null);
                        pramukaLatihanSyncFromDaily($pdo, (int)$id_siswa, (string)$tanggal, '', $id_guru_sync);
                    }
                    continue;
                }

                // Validate keterangan value
                if (!in_array($keterangan, ['Hadir', 'Sakit', 'Izin', 'Alpa'])) {
                    continue; // Skip invalid values
                }
                
                $current_time = date('H:i:s');
                
                if ($existing_row) {
                    // Update existing record
                    $update_stmt = $pdo->prepare("UPDATE tb_absensi SET keterangan = ?, jam_masuk = IF(? = 'Hadir', IF(jam_masuk IS NULL, ?, jam_masuk), NULL) WHERE id_siswa = ? AND tanggal = ?");
                    $update_stmt->execute([$keterangan, $keterangan, $current_time, $id_siswa, $tanggal]);
                } else {
                    // Insert new record
                    // For admin users logging in as wali, id_guru should be NULL
                    $id_guru = ($_SESSION['level'] === 'admin') ? NULL : $_SESSION['user_id'];
                    $jam_masuk = ($keterangan == 'Hadir') ? $current_time : NULL;
                    $insert_stmt = $pdo->prepare("INSERT INTO tb_absensi (id_siswa, tanggal, keterangan, id_guru, jam_masuk) VALUES (?, ?, ?, ?, ?)");
                    $insert_stmt->execute([$id_siswa, $tanggal, $keterangan, $id_guru, $jam_masuk]);
                }
                $saved_count++;

                // Sinkron otomatis ke Sholat Dhuha dan Sholat Berjamaah
                if (function_exists('updateSholatAttendance')) {
                    updateSholatAttendance($pdo, (int)$id_siswa, (string)$tanggal, (string)$keterangan);
                }
                // Sinkron otomatis ke kehadiran latihan Pramuka (sesuai jadwal ekstrakurikuler)
                if (function_exists('pramukaLatihanSyncFromDaily')) {
                    $id_guru_sync = in_array($_SESSION['level'] ?? '', ['admin', 'tata_usaha'], true) ? null : ($_SESSION['user_id'] ?? null);
                    pramukaLatihanSyncFromDaily($pdo, (int)$id_siswa, (string)$tanggal, (string)$keterangan, $id_guru_sync);
                }
            }
        }
        
        $message = ['type' => 'success', 'text' => "Data kehadiran berhasil disimpan untuk $saved_count siswa!"];
        
        // Notifikasi satu kali per kelas (dibaca admin & kepala)
        if ($saved_count > 0 && function_exists('simadNotifKehadiranKelas')) {
            simadNotifKehadiranKelas($pdo, (int)$id_kelas, (string)$tanggal, (int)$saved_count);
        }

        $username = isset($_SESSION['username']) ? $_SESSION['username'] : (isset($teacher['nuptk']) ? $teacher['nuptk'] : 'system');
        $log_result = logActivity($pdo, $username, 'Input Absensi', "Wali " . $username . " melakukan input absensi harian kelas ID: $id_kelas untuk $saved_count siswa");
        if (!$log_result) error_log("Failed to log activity for Input Kehadiran: kelas ID $id_kelas");
    }
    }
}

// Get students for the selected class
$students = [];
$tanggal = $_GET['tanggal'] ?? date('Y-m-d');
if ($selected_class_id > 0) {
    $stmt = $pdo->prepare("SELECT s.*, a.keterangan FROM tb_siswa s LEFT JOIN tb_absensi a ON s.id_siswa = a.id_siswa AND a.tanggal = ? WHERE s.id_kelas = ? ORDER BY s.nama_siswa ASC");
    $stmt->execute([$tanggal, $selected_class_id]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
}

// Set page title
$page_title = 'Kehadiran Harian';

// Define CSS libraries for this page
$css_libs = [
    'https://cdn.datatables.net/1.10.25/css/dataTables.bootstrap4.min.css'
];

include '../templates/user_header.php';
?>
<?php if (!empty($tanggal)) :
    $todayHoliday = isSchoolHoliday($pdo, $tanggal);
    if ($todayHoliday['is_holiday']) :
        $holiday_name = addslashes($todayHoliday['name']); ?>
        <script>
        document.addEventListener('DOMContentLoaded', function() {
            if (typeof toastr !== 'undefined') {
                toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 5000 };
                toastr.warning('Hari ini adalah hari libur: <?php echo $holiday_name; ?>. Kehadiran siswa ditutup untuk tanggal ini.', 'Hari Libur');
            }
        });
        </script>
<?php
    endif;
endif;
?>

            <!-- Main Content -->
            <div class="main-content">
                <section class="section">
                    <div class="section-header">
                        <h1>Kehadiran Harian</h1>
                        <div class="section-header-breadcrumb">
                            <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                            <div class="breadcrumb-item">Kehadiran Harian</div>
                        </div>
                    </div>

                    <div class="alert alert-info d-flex flex-wrap align-items-center" role="status">
                        <div class="mr-3 mb-1 mb-md-0">
                            <i class="fas fa-user-check mr-1"></i> <strong>Jam Presensi Siswa:</strong> <?= htmlspecialchars(getAttendanceTimeWindowLabel($pdo, 'siswa', $attendance_times)) ?> WIB
                        </div>
                        <div class="small text-muted">Kehadiran siswa dapat diisi pada rentang waktu tersebut.</div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header">
                                    <h4>Form Kehadiran Harian</h4>
                                </div>
                                <div class="card-body">
                                    <form method="GET" action="" id="filterForm">
                                        <div class="row">
                                            <?php if (count($classes) > 1): ?>
                                            <div class="col-md-4">
                                                <div class="form-group">
                                                    <label>Kelas</label>
                                                    <select class="form-control" name="kelas" id="kelasSelect" onchange="document.getElementById('filterForm').submit();">
                                                        <?php foreach ($classes as $c): ?>
                                                            <option value="<?php echo (int)$c['id_kelas']; ?>" <?php echo $selected_class_id === (int)$c['id_kelas'] ? 'selected' : ''; ?>>
                                                                Kelas <?php echo htmlspecialchars($c['nama_kelas']); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            </div>
                                            <?php endif; ?>
                                            <div class="col-md-4">
                                                <div class="form-group">
                                                    <label>Tanggal</label>
                                                    <input type="date" class="form-control" name="tanggal" id="tanggalInput" value="<?php echo $tanggal; ?>" required onchange="document.getElementById('filterForm').submit();">
                                                </div>
                                            </div>
                                        </div>
                                    </form>
                                    
                                    <?php if (!empty($students)): ?>
                                    <form method="POST" action="">
                                        <input type="hidden" name="id_kelas" value="<?php echo $selected_class_id; ?>">
                                        <input type="hidden" name="tanggal" value="<?php echo $tanggal; ?>">
                                        <input type="hidden" name="save_attendance" value="1">
                                        
                                        <div class="att-grid">
                                            <?php foreach ($students as $index => $student): ?>
                                            <?php
                                                $status = $student['keterangan'] ?? null;
                                                $status_now = $status ?: '';
                                                $is_locked = !empty($status);
                                                $stat_slug = $status ? strtolower($status) : 'belum-absen';
                                                switch ($status) {
                                                    case 'Hadir': $badgeClass = 'badge-success'; break;
                                                    case 'Sakit': $badgeClass = 'badge-warning'; break;
                                                    case 'Izin': $badgeClass = 'badge-info'; break;
                                                    case 'Alpa': $badgeClass = 'badge-danger'; break;
                                                    default: $badgeClass = 'badge-secondary';
                                                }
                                                $nm = trim((string)($student['nama_siswa'] ?? ''));
                                                $parts = preg_split('/\s+/', $nm);
                                                $ini = '';
                                                foreach (array_slice($parts, 0, 2) as $w) { if ($w !== '') $ini .= strtoupper(substr($w, 0, 1)); }
                                            ?>
                                            <div class="att-card">
                                                <div class="att-card-head">
                                                    <div class="att-avatar att-avatar--<?= htmlspecialchars($stat_slug) ?>"><?= getPersonAvatarHtml($student['foto'] ?? '', htmlspecialchars($ini !== '' ? $ini : '?')) ?></div>
                                                    <div class="att-card-id">
                                                        <div class="att-name"><?= htmlspecialchars($nm) ?></div>
                                                        <div class="att-sub">
                                                            <span class="att-num">No <?= $index + 1 ?></span>
                                                            <span class="badge <?= $badgeClass ?>" id="badge_<?= $student['id_siswa'] ?>"><?= htmlspecialchars($status ?: 'Belum Mengisi Kehadiran') ?></span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="att-actions attendance-btn-group">
                                                    <button type="button" class="att-opt is-hadir btn-kehadiran-siswa <?= $status_now === 'Hadir' ? 'active' : '' ?>" data-id="<?= $student['id_siswa'] ?>" data-status="Hadir" <?= $status_now === 'Hadir' ? 'disabled' : '' ?>><i class="fas fa-check"></i><span>Hadir</span></button>
                                                    <button type="button" class="att-opt is-sakit btn-kehadiran-siswa <?= $status_now === 'Sakit' ? 'active' : '' ?>" data-id="<?= $student['id_siswa'] ?>" data-status="Sakit" <?= $status_now === 'Sakit' ? 'disabled' : '' ?>><i class="fas fa-procedures"></i><span>Sakit</span></button>
                                                    <button type="button" class="att-opt is-izin btn-kehadiran-siswa <?= $status_now === 'Izin' ? 'active' : '' ?>" data-id="<?= $student['id_siswa'] ?>" data-status="Izin" <?= $status_now === 'Izin' ? 'disabled' : '' ?>><i class="fas fa-envelope-open-text"></i><span>Izin</span></button>
                                                    <button type="button" class="att-opt is-alpa btn-kehadiran-siswa <?= $status_now === 'Alpa' ? 'active' : '' ?>" data-id="<?= $student['id_siswa'] ?>" data-status="Alpa" <?= $status_now === 'Alpa' ? 'disabled' : '' ?>><i class="fas fa-user-times"></i><span>Alpa</span></button>
                                                </div>
                                                <input type="hidden" class="student-status-input" name="keterangan_<?= $student['id_siswa'] ?>" id="status_<?= $student['id_siswa'] ?>" value="<?= htmlspecialchars($status_now, ENT_QUOTES) ?>">
                                            </div>
                                            <?php endforeach; ?>
                                        </div>
                                        
                                        <div class="att-save-bar">
                                            <button type="submit" class="btn btn-primary btn-lg btn-block shadow-sm">
                                                <i class="fas fa-save mr-2"></i> Simpan Kehadiran Kelas
                                            </button>
                                        </div>
                                        <p class="text-center text-muted mt-3 mb-0"><i class="fas fa-info-circle"></i> Pilih status setiap siswa, lalu klik <strong>Simpan Kehadiran Kelas</strong>.</p>
                                    </form>
                                    <?php elseif ($wali_kelas): ?>
                                    <div class="alert alert-info">
                                        <p class="text-center mb-0">Belum ada siswa dalam kelas ini.</p>
                                    </div>
                                    <?php else: ?>
                                    <div class="alert alert-warning">
                                        <p class="text-center mb-0">Anda belum ditugaskan sebagai wali kelas untuk kelas apapun.</p>
                                    </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </div>

<?php
// Prepare JS Libraries
$js_libs = [
    'https://cdn.datatables.net/1.10.25/js/jquery.dataTables.min.js',
    'https://cdn.datatables.net/1.10.25/js/dataTables.bootstrap4.min.js',
    'https://cdn.datatables.net/select/1.3.3/js/dataTables.select.min.js'
];

// Prepare Page Specific JS
$js_page = [];

// Notifikasi pesan memakai toastr
if (isset($message)) {
    $toast_fn = ($message['type'] === 'success') ? 'success' : (($message['type'] === 'warning') ? 'warning' : 'error');
    $toast_title = ($message['type'] === 'success') ? 'Sukses!' : (($message['type'] === 'warning') ? 'Perhatian' : 'Gagal');
    $js_page[] = "
        if (typeof toastr !== 'undefined') {
            toastr.options = { closeButton: true, progressBar: true, positionClass: 'toast-top-right', timeOut: 4000 };
            toastr.$toast_fn('" . addslashes($message['text']) . "', '$toast_title');
        }
        ";
}

// Main Page JS
$js_page[] = "
    // Pass actual names to JavaScript
    var madrasahHeadName = '" . addslashes(htmlspecialchars($school_profile['kepala_madrasah'] ?? 'Kepala Madrasah', ENT_QUOTES, 'UTF-8')) . "';
    var classTeacherName = '" . addslashes(htmlspecialchars($teacher_name ?? 'Wali Kelas', ENT_QUOTES, 'UTF-8')) . "';
    var madrasahHeadSignature = '" . ($school_profile['ttd_kepala'] ?? '') . "';
    var schoolName = '" . addslashes($school_profile['nama_madrasah'] ?? 'Madrasah') . "';

    function updateBadgeByValue(studentId, selectedValue) {
        var badge = $('#badge_' + studentId);
        badge.text(selectedValue ? selectedValue : 'Belum Mengisi Kehadiran');
        badge.removeClass('badge-success badge-info badge-warning badge-danger badge-secondary');
        
        switch(selectedValue) {
            case 'Hadir':
                badge.addClass('badge-success');
                break;
            case 'Sakit':
                badge.addClass('badge-warning');
                break;
            case 'Izin':
                badge.addClass('badge-info');
                break;
            case 'Alpa':
                badge.addClass('badge-danger');
                break;
            default:
                badge.addClass('badge-secondary');
        }
    }
    
    $(document).ready(function() {
        if ($('#table-1').length) {
            $('#table-1').DataTable({
                \"columnDefs\": [
                    { \"orderable\": false, \"targets\": [2] }
                ],
                \"paging\": false,
                \"dom\": 'lfrtip',
                \"info\": true,
                \"language\": {
                    \"lengthMenu\": \"Tampilkan _MENU_ entri\",
                    \"zeroRecords\": \"Tidak ada data yang ditemukan\",
                    \"info\": \"Menampilkan _TOTAL_ siswa\",
                    \"infoEmpty\": \"Menampilkan 0 sampai 0 dari 0 entri\",
                    \"infoFiltered\": \"(disaring dari _MAX_ total entri)\",
                    \"search\": \"Cari:\",
                }
            });
        }

        $(document).on('click', '.btn-kehadiran-siswa', function() {
            var studentId = $(this).data('id');
            var status = $(this).data('status');
            var input = $('#status_' + studentId);
            var currentStatus = input.val();

            if (currentStatus === status) return false;

            var group = $(this).closest('.attendance-btn-group');
            group.find('.btn-kehadiran-siswa').removeClass('active').prop('disabled', false);
            $(this).addClass('active').prop('disabled', true);

            input.val(status);
            updateBadgeByValue(studentId, status);

            var card = $(this).closest('.att-card');
            var avatar = card.find('.att-avatar');
            avatar.removeClass(function(i, c) { return (c.match(/att-avatar--\S+/g) || []).join(' '); });
            avatar.addClass('att-avatar--' + status.toLowerCase());

        });
        
        // Handle form submission to ensure all inputs are sent
        // Intercept form submission to collect all select values from all DataTables pages
        $(document).on('submit', 'form', function(e) {
            var form = $(this);
            var table = $('#table-1');
            
            // Only process attendance form (has save_attendance input)
            if (!form.find('input[name=\"save_attendance\"]').length) {
                return; // Let other forms submit normally
            }
            
            // If DataTable is initialized, collect all status values
            if ($.fn.DataTable.isDataTable('#table-1')) {
                e.preventDefault(); // Prevent default submission
                e.stopPropagation(); // Stop event propagation
                
                var dt = table.DataTable();
                var currentPage = dt.page();
                var currentPageLength = dt.page.len();
                var pageInfo = dt.page.info();
                var allSelectValues = {};
                
                // Temporarily show all rows to collect all current values
                dt.page.len(-1).draw(false);
                
                // Wait for DOM to update, then collect all values
                setTimeout(function() {
                    // Collect all status hidden values from all rows (now all visible)
                    var collectedCount = 0;
                    table.find('tbody input.student-status-input[name^=\"keterangan_\"]').each(function() {
                        var select = $(this);
                        var name = select.attr('name');
                        var value = select.val();
                        
                        if (name) {
                            allSelectValues[name] = value;
                            collectedCount++;
                        }
                    });
                    
                    console.log('Collected ' + collectedCount + ' values from DOM');
                    console.log('Total values: ' + Object.keys(allSelectValues).length + ' (expected: ' + pageInfo.recordsTotal + ')');
                    
                    // Verify we have all values
                    if (Object.keys(allSelectValues).length < pageInfo.recordsTotal) {
                        console.warn('Warning: Not all values collected! Expected ' + pageInfo.recordsTotal + ', got ' + Object.keys(allSelectValues).length);
                    }
                    
                    // Restore pagination
                    dt.page.len(currentPageLength).page(currentPage).draw(false);
                    
                    // Remove any existing hidden inputs with the same names
                    form.find('input[type=\"hidden\"][name^=\"keterangan_\"]').remove();
                    
                    // Add hidden inputs for all select values
                    var inputCount = 0;
                    $.each(allSelectValues, function(name, value) {
                        var hiddenInput = $('<input>').attr({
                            type: 'hidden',
                            name: name,
                            value: value
                        });
                        form.append(hiddenInput);
                        inputCount++;
                    });
                    
                    console.log('Added ' + inputCount + ' hidden inputs to form');
                    
                    // Submit the form using native submit
                    form.off('submit'); // Remove this handler to avoid infinite loop
                    
                    // Use native form submit
                    var formElement = form[0];
                    if (formElement && formElement.submit) {
                        formElement.submit();
                    } else {
                        form.submit();
                    }
                }, 500);
            }
        });
    });
";

include '../templates/user_footer.php';
?>
