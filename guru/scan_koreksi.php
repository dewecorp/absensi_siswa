<?php
// guru/scan_koreksi.php
// Pemindai Lembar Jawaban Universal Cerdas (Kamera HP / Webcam & Scanner Berkas)

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/koreksi_schema.php';

ensure_koreksi_schema($pdo);

if (!isAuthorized(['guru', 'wali'])) {
    redirect('../login.php');
}

$user_level = getUserLevel();
$guru_id = getCurrentGuruId($pdo);
if ($guru_id <= 0 && isset($_SESSION['user_id'])) {
    $guru_id = (int)$_SESSION['user_id'];
}

$id_sesi = (int)($_GET['id_sesi'] ?? 0);
if ($id_sesi <= 0) {
    redirect('koreksi_soal.php');
}

// Ambil info sesi koreksi
$stmt = $pdo->prepare("
    SELECT s.*, m.nama_mapel, k.nama_kelas
    FROM tb_koreksi_sesi s
    LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = s.id_mapel
    LEFT JOIN tb_kelas k ON k.id_kelas = s.id_kelas
    WHERE s.id_sesi = ?
");
$stmt->execute([$id_sesi]);
$sesi = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$sesi) {
    redirect('koreksi_soal.php');
}

$page_title = 'Scan Lembar Jawaban - ' . $sesi['judul'];

// Kunci jawaban sesi: gabungkan dari tb_koreksi_soal dan tb_koreksi_sesi
$kunci_jawaban = [];
$stSoalKunci = $pdo->prepare("SELECT nomor_soal, kunci_jawaban, jenis_soal FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
$stSoalKunci->execute([$id_sesi]);
$soal_db_list = $stSoalKunci->fetchAll(PDO::FETCH_ASSOC);
foreach ($soal_db_list as $rk) {
    if (!empty($rk['kunci_jawaban'])) {
        $kunci_jawaban[(string)$rk['nomor_soal']] = strtoupper(trim($rk['kunci_jawaban']));
    }
}

// Fallback jika ada di json kolom tb_koreksi_sesi
$sesi_kunci_raw = json_decode($sesi['kunci_jawaban'] ?? '{}', true) ?: [];
foreach ($sesi_kunci_raw as $no => $kVal) {
    if (!empty($kVal) && empty($kunci_jawaban[(string)$no])) {
        $kunci_jawaban[(string)$no] = strtoupper(trim($kVal));
    }
}

$jumlah_soal = (int)$sesi['jumlah_soal'];
$jumlah_opsi = (int)$sesi['jumlah_opsi'];
$opsi_list = array_slice(['A', 'B', 'C', 'D', 'E'], 0, $jumlah_opsi);

// Ambil data siswa di kelas ini (untuk pencocokan otomatis atau pilihan manual)
$siswa_list = [];
if (!empty($sesi['id_kelas'])) {
    $stSiswa = $pdo->prepare("SELECT id_siswa, nama_siswa, nisn FROM tb_siswa WHERE id_kelas = ? ORDER BY nama_siswa ASC");
    $stSiswa->execute([$sesi['id_kelas']]);
    $siswa_list = $stSiswa->fetchAll(PDO::FETCH_ASSOC);
} else {
    // Jika sesi umum, ambil semua siswa
    $siswa_list = $pdo->query("SELECT s.id_siswa, s.nama_siswa, s.nisn, k.nama_kelas FROM tb_siswa s LEFT JOIN tb_kelas k ON k.id_kelas = s.id_kelas ORDER BY s.nama_siswa ASC LIMIT 200")->fetchAll(PDO::FETCH_ASSOC);
}

// Ambil siswa yang sudah pernah discan pada sesi ini
$stSudah = $pdo->prepare("SELECT id_siswa, nilai_akhir FROM tb_koreksi_hasil WHERE id_sesi = ? AND id_siswa IS NOT NULL");
$stSudah->execute([$id_sesi]);
$sudah_discan = $stSudah->fetchAll(PDO::FETCH_KEY_PAIR);

include '../templates/header.php';
include '../templates/sidebar.php';
?>

<style>
/* Styling Scanner & Canvas */
.scanner-viewport-box {
    position: relative;
    background: #111;
    border-radius: 8px;
    overflow: hidden;
    min-height: 420px;
    display: flex;
    align-items: center;
    justify-content: center;
    box-shadow: inset 0 0 20px rgba(0,0,0,0.8);
}
#video_stream {
    width: 100%;
    max-height: 520px;
    object-fit: cover;
}
#scan_canvas, #overlay_canvas {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
}
.guide-overlay-box {
    position: absolute;
    top: 5%;
    left: 8%;
    right: 8%;
    bottom: 5%;
    border: 2px dashed rgba(40, 167, 69, 0.85);
    border-radius: 8px;
    pointer-events: none;
    box-shadow: 0 0 0 9999px rgba(0, 0, 0, 0.45);
    display: flex;
    flex-direction: column;
    justify-content: space-between;
}
.guide-corner {
    width: 28px;
    height: 28px;
    position: absolute;
    border-color: #00ff66;
    border-style: solid;
    border-width: 0;
}
.guide-corner.tl { top: -2px; left: -2px; border-top-width: 4px; border-left-width: 4px; }
.guide-corner.tr { top: -2px; right: -2px; border-top-width: 4px; border-right-width: 4px; }
.guide-corner.bl { bottom: -2px; left: -2px; border-bottom-width: 4px; border-left-width: 4px; }
.guide-corner.br { bottom: -2px; right: -2px; border-bottom-width: 4px; border-right-width: 4px; }

/* Drag and Drop Zone */
.dropzone-scanner {
    border: 2.5px dashed #007bff;
    background-color: #f8fbff;
    border-radius: 10px;
    padding: 30px 20px;
    text-align: center;
    cursor: pointer;
    transition: all 0.25s ease-in-out;
}
.dropzone-scanner:hover, .dropzone-scanner.dragover {
    background-color: #e6f2ff;
    border-color: #0056b3;
}

/* Hasil Pembacaan Jawaban */
.q-result-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 4px 6px;
    border-radius: 4px;
    margin-bottom: 3px;
    font-size: 0.88rem;
    background: #fdfdfd;
    border: 1px solid #eee;
}
.q-result-row.correct {
    background-color: #e8f5e9;
    border-color: #c8e6c9;
}
.q-result-row.incorrect {
    background-color: #ffebee;
    border-color: #ffcdd2;
}
.q-result-row.empty {
    background-color: #fffde7;
    border-color: #fff9c4;
}
.opt-choice-btn {
    width: 26px;
    height: 26px;
    padding: 0;
    line-height: 24px;
    font-size: 0.78rem;
    font-weight: bold;
    border-radius: 50%;
    margin-left: 2px;
}
.badge-score-big {
    font-size: 2.4rem;
    font-weight: 800;
    line-height: 1;
}

/* Modern Rounded Styling */
.btn:not(.opt-choice-btn) {
    border-radius: 12px !important;
}
.btn-round, .btn-pill {
    border-radius: 12px !important;
}
.card {
    border-radius: 12px !important;
}
.modal-content {
    border-radius: 14px !important;
}
.form-control, .form-control-sm, .custom-select {
    border-radius: 8px !important;
}
.badge:not(.badge-score-big) {
    border-radius: 6px !important;
}

/* Device Mode Button Tabs */
.device-mode-btn {
    border-radius: 12px !important;
    font-weight: 700 !important;
    font-size: 0.88rem !important;
    padding: 7px 18px !important;
    margin-right: 8px !important;
    margin-bottom: 6px !important;
    transition: all 0.2s ease-in-out;
}
.device-mode-btn.active {
    box-shadow: 0 4px 14px rgba(0, 123, 255, 0.35) !important;
}
.video-mirrored {
    transform: scaleX(-1);
}
.student-chip-btn {
    border-radius: 20px !important;
    font-size: 0.75rem !important;
    padding: 2px 10px !important;
}

/* Fix Select2 Scroll Reset Bug & Kotak Pencarian */
.select2-results > .select2-results__options {
    scroll-behavior: auto !important;
    max-height: 280px !important;
    overflow-y: auto !important;
    -webkit-overflow-scrolling: touch !important;
}
.select2-container--default .select2-results__option--highlighted[aria-selected] {
    scroll-behavior: auto !important;
}

/* Spacing Tombol Header Aksi */
.top-action-btns {
    display: inline-flex;
    flex-wrap: wrap;
    gap: 8px;
}
.top-action-btns .btn {
    border-radius: 12px !important;
    margin-right: 8px !important;
    margin-bottom: 6px !important;
    box-shadow: 0 2px 5px rgba(0,0,0,0.06);
    white-space: nowrap;
}
.top-action-btns .btn:last-child {
    margin-right: 0 !important;
}
</style>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1><i class="fas fa-camera text-primary mr-2"></i>Pindai Lembar Jawaban (Scan LJK)</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item"><a href="koreksi_soal.php">Koreksi Soal</a></div>
                <div class="breadcrumb-item active">Scan LJK</div>
            </div>
        </div>

        <div class="section-body">
            <!-- Header Informasi Ujian & Tombol Aksi -->
            <div class="card shadow-sm mb-3" style="border-radius: 12px; border: 1px solid #e2e8f0;">
                <div class="card-body p-3">
                    <div class="d-flex flex-wrap align-items-center justify-content-between pb-3 mb-3 border-bottom">
                        <div class="d-flex flex-wrap align-items-center mb-2 mb-md-0">
                            <span class="badge badge-primary font-weight-bold px-3 py-2 mr-2 mb-1" style="font-size: 0.95rem; border-radius: 20px;">
                                <i class="fas fa-file-signature mr-1"></i> <?php echo htmlspecialchars($sesi['judul']); ?>
                            </span>
                            <span class="badge badge-light border text-dark font-weight-bold px-3 py-2 mr-2 mb-1" style="font-size: 0.85rem; border-radius: 20px;">
                                <i class="fas fa-book text-primary mr-1"></i> <?php echo htmlspecialchars($sesi['nama_mapel'] ?: 'Umum'); ?>
                            </span>
                            <span class="badge badge-light border text-dark font-weight-bold px-3 py-2 mr-2 mb-1" style="font-size: 0.85rem; border-radius: 20px;">
                                <i class="fas fa-users text-info mr-1"></i> Kelas: <?php echo htmlspecialchars($sesi['nama_kelas'] ?: 'Semua'); ?>
                            </span>
                            <span class="badge badge-light border text-dark font-weight-bold px-3 py-2 mr-2 mb-1" style="font-size: 0.85rem; border-radius: 20px;">
                                <i class="fas fa-list-ol text-warning mr-1"></i> <?php echo $jumlah_soal; ?> Soal (A-<?php echo end($opsi_list); ?>)
                            </span>
                        </div>
                        <div>
                            <span class="badge badge-success font-weight-bold px-3 py-2 mb-1" style="border-radius: 20px; font-size: 0.85rem;">
                                <i class="fas fa-check-circle mr-1"></i> <?php echo count($sudah_discan); ?> Siswa Terperiksa
                            </span>
                        </div>
                    </div>

                    <!-- Baris Tombol Aksi Rapi Berjarak -->
                    <div class="d-flex flex-wrap align-items-center justify-content-between">
                        <div class="small font-weight-bold text-muted mb-2 mb-md-0">
                            <i class="fas fa-tools text-primary mr-1"></i> Menu Aksi Ujian & Lembar Jawaban:
                        </div>
                        <div class="top-action-btns">
                            <button type="button" class="btn btn-round btn-sm btn-outline-info font-weight-bold px-3 py-2 mr-2 mb-1" onclick="bukaModalPanduan()">
                                <i class="fas fa-question-circle mr-1"></i> Panduan Scan
                            </button>
                            <a href="cetak_ljk.php?id_sesi=<?php echo $id_sesi; ?>&mode=kelas" target="_blank" class="btn btn-round btn-sm btn-outline-primary font-weight-bold px-3 py-2 mr-2 mb-1">
                                <i class="fas fa-print mr-1"></i> Cetak LJK Kelas
                            </a>
                            <a href="detail_koreksi.php?id_sesi=<?php echo $id_sesi; ?>" class="btn btn-round btn-sm btn-outline-success font-weight-bold px-3 py-2 mr-2 mb-1">
                                <i class="fas fa-chart-line mr-1"></i> Rekap Nilai Sesi Ini
                            </a>
                            <a href="koreksi_soal.php" class="btn btn-round btn-sm btn-secondary font-weight-bold px-3 py-2 mb-1">
                                <i class="fas fa-arrow-left mr-1"></i> Kembali
                            </a>
                        </div>
                    </div>
                </div>
            </div>

            <!-- PILIHAN MODE PERANGKAT SCANNER (SCANNER PRINTER / WEB CAM / KAMERA HP / UPLOAD) -->
            <div class="card shadow-sm mb-3" style="border-radius: 12px;">
                <div class="card-body p-2 d-flex flex-wrap align-items-center justify-content-between">
                    <div class="d-flex flex-wrap align-items-center" id="device_mode_btn_group">
                        <button type="button" class="btn btn-round device-mode-btn btn-primary mr-2 mb-1" id="tab_btn_scanner" onclick="switchDeviceMode('scanner')">
                            <i class="fas fa-print mr-1"></i> Mode Scanner Printer (Flatbed / ADF)
                        </button>
                        <button type="button" class="btn btn-round device-mode-btn btn-outline-primary mr-2 mb-1" id="tab_btn_webcam" onclick="switchDeviceMode('webcam')">
                            <i class="fas fa-video mr-1"></i> Mode Web Cam (PC / Laptop)
                        </button>
                        <button type="button" class="btn btn-round device-mode-btn btn-outline-primary mr-2 mb-1" id="tab_btn_mobile" onclick="switchDeviceMode('mobile')">
                            <i class="fas fa-mobile-alt mr-1"></i> Kamera HP / Mobile
                        </button>
                        <button type="button" class="btn btn-round device-mode-btn btn-outline-primary mb-1" id="tab_btn_upload" onclick="switchDeviceMode('upload')">
                            <i class="fas fa-folder-open mr-1"></i> Upload Berkas / Batch
                        </button>
                    </div>
                    <div class="d-flex align-items-center mt-1 mt-md-0">
                        <span class="badge badge-light text-primary font-weight-bold p-2 mr-2" style="border-radius: 20px; font-size: 0.8rem; border: 1px solid #cce5ff;">
                            <i class="fas fa-magic text-warning mr-1"></i> OCR Tulisan Tangan: <strong id="ocr_status_badge" class="text-success">Aktif (Auto-Match Kelas)</strong>
                        </span>
                    </div>
                </div>
            </div>

            <!-- Kontrol Format Template LJK & Pengaturan OMR -->
            <div class="card shadow-sm mb-3">
                <div class="card-body py-2 px-3">
                    <div class="row align-items-center">
                        <div class="col-md-5 col-12 mb-2 mb-md-0">
                            <label class="font-weight-bold mb-1 small text-dark">
                                <i class="fas fa-layer-group text-primary mr-1"></i> Format Lembar Jawaban (Mendukung Semua Jenis):
                            </label>
                            <select id="sel_template_ljk" class="form-control form-control-sm font-weight-bold" onchange="changeTemplatePreset()">
                                <option value="madrasah_asas_tabel" selected>1. LJK Tabel Matriks Silang (ASAS / PAS Madrasah / SD / MI - 1-15 & 16-30)</option>
                                <option value="simad_omr">2. Lembar LJK SIMAD (Auto-Marker & QR Code)</option>
                                <option value="standar_dinas_20">3. LJK Standar Ujian Madrasah / Dinas (20 Soal A-D)</option>
                                <option value="standar_dinas_25">4. LJK Standar Ujian Madrasah / Dinas (25 Soal A-D)</option>
                                <option value="standar_dinas_40">5. LJK Standar Ujian Madrasah / SPMB (40 Soal A-D/E)</option>
                                <option value="standar_dinas_50">6. LJK Standar Ujian Sekolah / Nasional (50 Soal A-E)</option>
                                <option value="universal_grid">7. LJK Universal / Fotokopi Bebas (Auto Detect Kontur Bulatan)</option>
                            </select>
                        </div>
                        <div class="col-md-4 col-12 mb-2 mb-md-0">
                            <label class="font-weight-bold mb-1 small text-dark">
                                <i class="fas fa-sliders-h text-primary mr-1"></i> Sensitivitas Hitam (Threshold Pensil/Pulpen):
                            </label>
                            <div class="d-flex align-items-center">
                                <input type="range" class="custom-range" id="sensitivitas_omr" min="20" max="75" value="40" oninput="$('#sens_val').text(this.value + '%')">
                                <span class="badge badge-info ml-2" id="sens_val" style="width: 45px;">40%</span>
                            </div>
                        </div>
                        <div class="col-md-3 col-12 text-md-right">
                            <div class="custom-control custom-checkbox d-inline-block text-left">
                                <input type="checkbox" class="custom-control-input" id="chk_auto_read_handwriting" checked>
                                <label class="custom-control-label small font-weight-bold text-dark" for="chk_auto_read_handwriting">
                                    <i class="fas fa-signature text-primary mr-1"></i> Baca Tulisan Tangan Nama
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Workspace Utama: Area Scanner (Kiri) & Panel Verifikasi Hasil (Kanan) -->
            <div class="row">
                <!-- SISI KIRI: INPUT LEMBAR JAWABAN SESUAI PERANGKAT -->
                <div class="col-lg-7 col-12 mb-3">
                    <div class="card shadow-sm h-100">
                        <div class="card-header py-2 d-flex justify-content-between align-items-center bg-light">
                            <h6 class="mb-0 text-dark font-weight-bold" id="panel_input_title">
                                <i class="fas fa-print text-primary mr-1"></i> Mode Perangkat Scanner Printer (Flatbed / ADF)
                            </h6>
                            <!-- Kontrol Kamera / Webcam jika mode kamera aktif -->
                            <div id="camera_controls" class="d-flex align-items-center" style="display: none !important;">
                                <select id="sel_camera_device" class="form-control form-control-sm mr-2" style="max-width: 170px;" onchange="startCameraStream()">
                                    <option value="">Pilih Kamera / Webcam</option>
                                </select>
                                <button type="button" class="btn btn-sm btn-round btn-outline-primary mr-1" id="btn_mirror_webcam" onclick="toggleWebcamMirror()" title="Flip / Cermin Video">
                                    <i class="fas fa-arrows-alt-h"></i> Flip
                                </button>
                                <button type="button" class="btn btn-sm btn-round btn-outline-secondary" onclick="restartCamera()" title="Refresh Kamera">
                                    <i class="fas fa-sync-alt"></i>
                                </button>
                            </div>
                        </div>

                        <div class="card-body p-3 d-flex flex-column justify-content-between">
                            <!-- VIEW 1: MODE PERANGKAT SCANNER PRINTER (FLATBED / ADF MULTI-PAGE) -->
                            <div id="view_scanner_printer_mode">
                                <div class="dropzone-scanner mb-3" id="drop_area_scanner" onclick="triggerFileInput('file_input_scanner_printer', event)" style="background: #f4f9ff; border: 2.5px dashed #007bff; border-radius: 12px; padding: 28px 20px; cursor: pointer;">
                                    <div class="text-center">
                                        <i class="fas fa-print fa-3x text-primary mb-2"></i>
                                        <h6 class="font-weight-bold text-dark mb-1">Tarik atau Klik untuk Pilih Berkas Hasil Scan Printer</h6>
                                        <p class="text-muted small mb-3">
                                            Mendukung <strong>PDF Multi-halaman (tumpukan scan feeder ADF puluhan lembar)</strong>, atau file <strong>JPG, PNG, TIFF</strong> dari scanner flatbed (Epson, Canon, HP, Brother, dsb).
                                        </p>
                                        <label for="file_input_scanner_printer" class="btn btn-round btn-primary font-weight-bold px-4 py-2 shadow-sm text-white mb-0" style="cursor: pointer; font-size: 0.95rem;">
                                            <i class="fas fa-folder-open mr-2"></i> Pilih Berkas dari Komputer / Scanner
                                        </label>
                                    </div>
                                    <input type="file" id="file_input_scanner_printer" accept=".pdf,application/pdf,image/jpeg,image/png,image/webp,image/*" multiple style="display: none;" onchange="handleFilesSelected(this.files)" onclick="this.value=null;">
                                </div>

                                <!-- Fitur Optimasi Kertas Scanner Printer -->
                                <div class="card bg-light border p-2 mb-2" style="border-radius: 8px;">
                                    <span class="small font-weight-bold text-dark mb-1 d-block"><i class="fas fa-magic text-primary mr-1"></i> Fitur Pintar Scanner Printer:</span>
                                    <div class="d-flex flex-wrap gap-3 small text-muted">
                                        <div class="custom-control custom-checkbox mr-3">
                                            <input type="checkbox" class="custom-control-input" id="opt_deskew" checked>
                                            <label class="custom-control-label" for="opt_deskew">Auto-Deskew (Luruskan Kertas Otomatis)</label>
                                        </div>
                                        <div class="custom-control custom-checkbox mr-3">
                                            <input type="checkbox" class="custom-control-input" id="opt_clean_shadow" checked>
                                            <label class="custom-control-label" for="opt_clean_shadow">Hapus Bayangan Tepi Kaca Flatbed</label>
                                        </div>
                                        <div class="custom-control custom-checkbox">
                                            <input type="checkbox" class="custom-control-input" id="opt_paper_contrast" checked>
                                            <label class="custom-control-label" for="opt_paper_contrast">Tingkatkan Kontras Kertas Scanner</label>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- VIEW 2: MODE WEB CAM (PC / LAPTOP USB CAMERA) -->
                            <div id="view_webcam_mode" style="display: none;">
                                <div class="scanner-viewport-box mb-2" id="webcam_container">
                                    <video id="video_stream" autoplay playsinline muted></video>
                                    <div class="guide-overlay-box" id="guide_box">
                                        <div class="guide-corner tl"></div>
                                        <div class="guide-corner tr"></div>
                                        <div class="guide-corner bl"></div>
                                        <div class="guide-corner br"></div>
                                        <div class="text-center text-white small pt-2" style="background: rgba(0,0,0,0.55); border-radius: 4px; margin: 4px auto; padding: 2px 10px;">
                                            <i class="fas fa-video mr-1 text-info"></i> Hadapkan lembar LJK ke depan Web Cam hingga pas pada bingkai
                                        </div>
                                    </div>
                                    <canvas id="hidden_process_canvas" style="display:none;"></canvas>
                                </div>
                                <div class="text-center">
                                    <button type="button" class="btn btn-round btn-primary btn-lg px-4 shadow font-weight-bold" id="btn_snap_webcam" onclick="captureAndProcessFromCamera()">
                                        <i class="fas fa-camera mr-2"></i> AMBIL FOTO WEBCAM & PERIKSA LJK
                                    </button>
                                </div>
                            </div>

                            <!-- VIEW 3: MODE KAMERA SMARTPHONE / HP -->
                            <div id="view_mobile_mode" style="display: none;">
                                <div class="scanner-viewport-box mb-2" id="mobile_container">
                                    <div class="text-center text-white small pt-2" style="position: absolute; top: 10px; z-index: 10; background: rgba(0,0,0,0.6); border-radius: 20px; padding: 4px 14px;">
                                        <i class="fas fa-mobile-alt mr-1 text-success"></i> Arahkan kamera HP tegak lurus di atas lembar LJK
                                    </div>
                                </div>
                                <div class="text-center">
                                    <button type="button" class="btn btn-round btn-primary btn-lg px-4 shadow font-weight-bold" onclick="captureAndProcessFromCamera()">
                                        <i class="fas fa-camera mr-2"></i> POTRET DARI KAMERA HP
                                    </button>
                                </div>
                            </div>

                            <!-- VIEW 4: MODE UPLOAD BERKAS MANUAL / BATCH -->
                            <div id="view_upload_mode" style="display: none;">
                                <div class="dropzone-scanner mb-3" id="drop_area_general" onclick="triggerFileInput('file_input_scanner_general', event)" style="background: #f8fbff; border: 2.5px dashed #007bff; border-radius: 12px; padding: 28px 20px; cursor: pointer;">
                                    <div class="text-center">
                                        <i class="fas fa-cloud-upload-alt fa-3x text-primary mb-2"></i>
                                        <h6 class="font-weight-bold mb-1">Klik atau Tarik Berkas Foto/Scan LJK ke Sini</h6>
                                        <p class="text-muted small mb-3">
                                            Mendukung berkas <strong>JPG, PNG, WEBP, dan PDF</strong>.<br>
                                            <span class="badge badge-info mt-1">Bisa pilih banyak file sekaligus</span>
                                        </p>
                                        <label for="file_input_scanner_general" class="btn btn-round btn-primary font-weight-bold px-4 py-2 shadow-sm text-white mb-0" style="cursor: pointer; font-size: 0.95rem;">
                                            <i class="fas fa-folder-open mr-2"></i> Pilih Berkas
                                        </label>
                                    </div>
                                    <input type="file" id="file_input_scanner_general" accept=".pdf,application/pdf,image/jpeg,image/png,image/webp,image/*" multiple style="display: none;" onchange="handleFilesSelected(this.files)" onclick="this.value=null;">
                                </div>
                            </div>

                            <!-- Antrean Berkas Batch (ADF Feeder / Multi-Upload) -->
                            <div id="batch_queue_container" style="display: none;" class="card bg-light border p-2 mb-2">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="small font-weight-bold text-dark" id="batch_status_text">Antrean Scanner ADF: 0 Lembar</span>
                                    <button type="button" class="btn btn-xs btn-round btn-outline-danger" onclick="clearBatchQueue()">Batal Antrean</button>
                                </div>
                                <div class="progress" style="height: 8px; border-radius: 4px;">
                                    <div class="progress-bar progress-bar-striped progress-bar-animated bg-success" id="batch_progress_bar" style="width: 0%;"></div>
                                </div>
                                <div id="batch_file_chips" class="d-flex flex-wrap gap-1 mt-2" style="max-height: 80px; overflow-y: auto;"></div>
                            </div>

                            <!-- Preview Canvas Gambar yang Sedang Diproses -->
                            <div class="scanner-viewport-box mb-2" id="canvas_preview_container" style="display: none; height: 380px;">
                                <canvas id="file_preview_canvas" style="max-width: 100%; max-height: 100%; object-fit: contain;"></canvas>
                            </div>

                            <!-- Status Pembacaan & Notifikasi Scanner -->
                            <div id="scanner_status_msg" class="mt-2 text-center text-muted small font-weight-bold">
                                Siap memindai. Pilih berkas dari scanner printer atau buka kamera.
                            </div>
                        </div>
                    </div>
                </div>

                <!-- SISI KANAN: VERIFIKASI & HASIL NILAI SISWA -->
                <div class="col-lg-5 col-12 mb-3">
                    <div class="card shadow-sm h-100">
                        <div class="card-header py-2 bg-light d-flex justify-content-between align-items-center">
                            <h6 class="mb-0 text-dark font-weight-bold">
                                <i class="fas fa-clipboard-check text-success mr-1"></i> Hasil Koreksi & Nilai
                            </h6>
                            <span class="badge badge-secondary" id="detection_badge">Menunggu Lembar</span>
                        </div>

                        <div class="card-body p-3">
                            <!-- HASIL PEMBACAAN TULISAN TANGAN SISWA (HANDWRITING OCR) -->
                            <div id="handwriting_preview_box" class="card border border-primary mb-2 p-2 shadow-none" style="display: none; background: #f0f7ff; border-radius: 10px;">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <span class="small font-weight-bold text-dark">
                                        <i class="fas fa-signature text-primary mr-1"></i> Tulisan Tangan Terbaca (OCR):
                                    </span>
                                    <span id="ocr_confidence_badge" class="badge badge-success px-2 py-1">Cocok 95%</span>
                                </div>
                                <div class="d-flex align-items-center mb-1">
                                    <canvas id="handwriting_crop_canvas" style="height: 50px; max-width: 200px; border: 1.5px solid #007bff; border-radius: 6px; background: #fff; object-fit: contain;" title="Potongan Identitas & Tulisan Tangan Siswa"></canvas>
                                    <div class="ml-2 small flex-grow-1" style="overflow: hidden;">
                                        <div class="text-muted" style="font-size: 0.75rem;">Teks Terdeteksi:</div>
                                        <strong id="ocr_detected_text" class="text-primary text-truncate d-block" style="max-width: 200px; font-size: 0.9rem;">-</strong>
                                    </div>
                                </div>
                                <div id="ocr_match_alert" class="small text-success font-weight-bold mb-1">
                                    <i class="fas fa-check-circle mr-1"></i> Sesuai data siswa kelas: <span id="ocr_matched_student_name">-</span>
                                </div>
                                <!-- Chip Saran Alternatif jika ada beberapa kemiripan -->
                                <div id="student_suggestion_wrap" style="display: none;">
                                    <span class="small text-muted d-block" style="font-size: 0.72rem;">Saran Siswa Lainnya (Klik 1x untuk memilih):</span>
                                    <div id="student_suggestion_chips" class="d-flex flex-wrap gap-1 mt-1"></div>
                                </div>
                            </div>

                            <!-- Identitas Siswa -->
                            <div class="form-group mb-2">
                                <label class="font-weight-bold small text-muted mb-1">Nama Siswa / Peserta (Kelas Guru Login):</label>
                                <select id="res_id_siswa" class="form-control select2 no-gds" style="width: 100%;" onchange="onStudentSelectChanged()">
                                    <option value="">-- Pilih Nama Siswa Terdaftar --</option>
                                    <?php foreach ($siswa_list as $sw): 
                                        $is_done = isset($sudah_discan[$sw['id_siswa']]);
                                    ?>
                                        <option value="<?php echo $sw['id_siswa']; ?>" data-nisn="<?php echo htmlspecialchars($sw['nisn'] ?: ''); ?>" data-nama="<?php echo htmlspecialchars($sw['nama_siswa']); ?>">
                                            <?php echo htmlspecialchars($sw['nama_siswa']); ?> <?php echo !empty($sw['nisn']) ? '('.$sw['nisn'].')' : ''; ?> <?php echo $is_done ? '✓' : ''; ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="row">
                                <div class="col-6 form-group mb-2">
                                    <label class="font-weight-bold small text-muted mb-1">Nomor Peserta / NISN:</label>
                                    <input type="text" id="res_nomor_peserta" class="form-control form-control-sm font-weight-bold" placeholder="Auto / Manual...">
                                </div>
                                <div class="col-6 form-group mb-2">
                                    <label class="font-weight-bold small text-muted mb-1">Nama Peserta (Scan):</label>
                                    <input type="text" id="res_nama_peserta" class="form-control form-control-sm" placeholder="Auto terdeteksi...">
                                </div>
                            </div>

                            <!-- Ringkasan Skor & Nilai Akhir -->
                            <div class="card bg-light border p-2 mb-3 text-center">
                                <div class="row align-items-center">
                                    <div class="col-5 border-right">
                                        <span class="text-muted small font-weight-bold text-uppercase d-block">Nilai Akhir</span>
                                        <span class="badge-score-big text-primary" id="res_nilai_akhir">0</span>
                                        <div class="small font-weight-bold text-muted" id="res_status_kkm">KKM: <?php echo (int)$sesi['kkm']; ?></div>
                                    </div>
                                    <div class="col-7">
                                        <div class="d-flex justify-content-around text-center">
                                            <div>
                                                <span class="text-success font-weight-bold h5 mb-0 d-block" id="res_total_benar">0</span>
                                                <small class="text-muted">Benar</small>
                                            </div>
                                            <div>
                                                <span class="text-danger font-weight-bold h5 mb-0 d-block" id="res_total_salah">0</span>
                                                <small class="text-muted">Salah</small>
                                            </div>
                                            <div>
                                                <span class="text-warning font-weight-bold h5 mb-0 d-block" id="res_total_kosong">0</span>
                                                <small class="text-muted">Kosong</small>
                                            </div>
                                            <div>
                                                <span class="text-secondary font-weight-bold h5 mb-0 d-block" id="res_total_ganda">0</span>
                                                <small class="text-muted">Ganda</small>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Daftar Rincian Jawaban per Nomor (Bisa Dikoreksi Manual jika Kurang Tebal) -->
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <label class="font-weight-bold small text-dark mb-0">
                                    <i class="fas fa-list mr-1"></i> Rincian Jawaban Butir Soal:
                                </label>
                                <small class="text-muted">Klik opsi untuk koreksi manual</small>
                            </div>

                            <div id="answers_list_container" class="border rounded p-2 mb-3 bg-white" style="max-height: 230px; overflow-y: auto;">
                                <!-- Diisi dinamis oleh JavaScript -->
                            </div>

                            <!-- Tombol Aksi Simpan -->
                            <button type="button" class="btn btn-round btn-success btn-block btn-lg font-weight-bold shadow-sm" id="btn_save_result" onclick="saveCurrentResult(false)">
                                <i class="fas fa-check-circle mr-1"></i> SIMPAN NILAI & LANJUT KE LEMBAR BERIKUTNYA
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<!-- MODAL PANDUAN SCAN MULTI-PERANGKAT (SCANNER PRINTER, WEBCAM, KAMERA HP) -->
<div class="modal fade" id="modalPanduanScan" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content" style="border-radius: 14px;">
            <div class="modal-header bg-primary text-white py-3">
                <h5 class="modal-title font-weight-bold"><i class="fas fa-question-circle mr-2"></i>Panduan Lengkap Scan Lembar Jawaban Siswa</h5>
                <button type="button" class="close text-white" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body p-4">
                <ul class="nav nav-pills mb-3 nav-justified" id="pills-tab" role="tablist">
                    <li class="nav-item">
                        <a class="nav-link active font-weight-bold btn-round" id="pills-printer-tab" data-toggle="pill" href="#pills-printer" role="tab">
                            <i class="fas fa-print mr-1"></i> 1. Scanner Printer (Flatbed / ADF)
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link font-weight-bold btn-round" id="pills-webcam-tab" data-toggle="pill" href="#pills-webcam" role="tab">
                            <i class="fas fa-video mr-1"></i> 2. Web Cam Laptop / PC
                        </a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link font-weight-bold btn-round" id="pills-hp-tab" data-toggle="pill" href="#pills-hp" role="tab">
                            <i class="fas fa-mobile-alt mr-1"></i> 3. Kamera HP / Mobile
                        </a>
                    </li>
                </ul>
                <div class="tab-content" id="pills-tabContent">
                    <div class="tab-pane fade show active" id="pills-printer" role="tabpanel">
                        <div class="alert alert-primary" style="border-radius: 8px;">
                            <h6 class="font-weight-bold mb-1"><i class="fas fa-print mr-1"></i> Cara Memindai Menggunakan Scanner Printer:</h6>
                            <p class="mb-0 small">Sangat direkomendasikan untuk koreksi massal 1 kelas (30-40 siswa) dengan akurasi 100% tanpa distorsi kamera.</p>
                        </div>
                        <ol class="small text-dark pl-3">
                            <li class="mb-2"><strong>Scanner ADF (Automatic Feeder):</strong> Masukkan tumpukan lembar jawaban siswa ke tray feeder scanner printer (Epson, Brother, Canon, HP). Scan seluruh lembar menjadi <strong>1 file PDF multi-halaman</strong>.</li>
                            <li class="mb-2"><strong>Scanner Flatbed (Kaca Scanner):</strong> Letakkan lembar LJK di atas kaca scanner, scan dengan format PDF atau JPG.</li>
                            <li class="mb-2"><strong>Buka / Tarik Berkas ke SIMAD:</strong> Beralih ke <em>"Mode Scanner Printer"</em>, klik atau tarik file PDF/JPG hasil scan ke kotak dropzone.</li>
                            <li class="mb-2"><strong>Pemeriksaan Otomatis & Tulisan Tangan:</strong> Sistem langsung membaca bulatan jawaban, dan <strong>membaca tulisan tangan nama siswa</strong> lalu mencocokkannya ke daftar nama siswa kelas guru login secara otomatis!</li>
                            <li><strong>Simpan & Lanjut:</strong> Klik tombol hijau <em>Simpan Nilai & Lanjut</em> untuk memproses lembar siswa berikutnya dalam antrean berkas.</li>
                        </ol>
                    </div>
                    <div class="tab-pane fade" id="pills-webcam" role="tabpanel">
                        <div class="alert alert-info" style="border-radius: 8px;">
                            <h6 class="font-weight-bold mb-1"><i class="fas fa-video mr-1"></i> Cara Memindai Menggunakan Web Cam (Laptop / USB):</h6>
                            <p class="mb-0 small">Gunakan Web Cam laptop atau kamera USB external untuk koreksi cepat di meja guru.</p>
                        </div>
                        <ol class="small text-dark pl-3">
                            <li class="mb-2"><strong>Izin Kamera:</strong> Pastikan Anda telah mengizinkan browser mengakses kamera (klik <em>Allow/Izinkan</em>).</li>
                            <li class="mb-2"><strong>Fitur Flip / Mirror:</strong> Jika tampilan tulisan pada webcam terbalik seperti cermin, klik tombol <strong>"Flip"</strong> di pojok kanan atas kamera.</li>
                            <li class="mb-2"><strong>Posisikan Lembar:</strong> Dekatkan lembar LJK tegak di depan webcam hingga 4 sudut kotak panduan hijau sejajar dengan 4 sudut hitam LJK.</li>
                            <li><strong>Ambil Foto:</strong> Klik tombol <em>"AMBIL FOTO WEBCAM & PERIKSA LJK"</em>.</li>
                        </ol>
                    </div>
                    <div class="tab-pane fade" id="pills-hp" role="tabpanel">
                        <div class="alert alert-success" style="border-radius: 8px;">
                            <h6 class="font-weight-bold mb-1"><i class="fas fa-mobile-alt mr-1"></i> Cara Memindai Menggunakan Kamera HP / Smartphone:</h6>
                            <p class="mb-0 small">Buka browser HP Anda (Chrome/Safari), login SIMAD, dan masuk ke menu Koreksi Soal.</p>
                        </div>
                        <ol class="small text-dark pl-3">
                            <li class="mb-2">Letakkan lembar LJK siswa di atas meja datar dengan pencahayaan yang merata (hindari bayangan kepala/tangan).</li>
                            <li class="mb-2">Pegang smartphone sejajar horizontal tegak lurus di atas lembar LJK.</li>
                            <li>Pastikan seluruh area lembar terlihat jelas, lalu ketuk tombol <em>"POTRET DARI KAMERA HP"</em>.</li>
                        </ol>
                    </div>
                </div>
            </div>
            <div class="modal-footer bg-light py-2">
                <button type="button" class="btn btn-round btn-secondary font-weight-bold px-4" data-dismiss="modal">Tutup Panduan</button>
            </div>
        </div>
    </div>
</div>

<!-- Library OMR Computer Vision, QR Decoder, PDF Engine & Tesseract OCR Tulisan Tangan -->
<script src="https://unpkg.com/html5-qrcode" type="text/javascript"></script>
<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js"></script>
<script>
if (typeof pdfjsLib !== 'undefined') {
    pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/2.16.105/pdf.worker.min.js';
}
</script>

<script>
// Konfigurasi Global
const SESI_ID = <?php echo $id_sesi; ?>;
const JUMLAH_SOAL = <?php echo $jumlah_soal; ?>;
const JUMLAH_OPSI = <?php echo $jumlah_opsi; ?>;
const KUNCI_JAWABAN = <?php echo json_encode($kunci_jawaban); ?>;
const SKALA_NILAI = <?php echo floatval($sesi['skala_nilai'] ?: 100); ?>;
const BOBOT_BENAR = <?php echo floatval($sesi['bobot_benar'] ?: 1); ?>;
const BOBOT_SALAH = <?php echo floatval($sesi['bobot_salah'] ?: 0); ?>;
const BOBOT_KOSONG = <?php echo floatval($sesi['bobot_kosong'] ?: 0); ?>;
const KKM = <?php echo floatval($sesi['kkm'] ?: 75); ?>;
const OPSI_LIST = ['A', 'B', 'C', 'D', 'E'].slice(0, JUMLAH_OPSI);

// Data Siswa Kelas Guru Login (Untuk Pencocokan Otomatis Tulisan Tangan)
const SISWA_KELAS_LIST = <?php echo json_encode($siswa_list, JSON_UNESCAPED_UNICODE); ?>;

// State Pemindai
let currentDeviceMode = 'scanner'; // 'scanner', 'webcam', 'mobile', 'upload'
let activeVideoStream = null;
let isWebcamMirrored = false;
let currentDetectedAnswers = {};
let currentSavedImageBase64 = null;
let batchFilesQueue = [];
let currentBatchIndex = 0;
let tesseractOcrWorker = null;
let isOcrWorkerReady = false;

$(document).ready(function() {
    renderEmptyAnswersList();
    initCameraDevices();
    setupDragAndDrop();
    initTesseractOcr();
    initStudentSelect2();
    switchDeviceMode('scanner'); // Default ke Mode Scanner Printer
});

function initStudentSelect2() {
    if ($.fn.select2) {
        if ($('#res_id_siswa').hasClass('select2-hidden-accessible')) {
            $('#res_id_siswa').select2('destroy');
        }
        $('#res_id_siswa').select2({
            placeholder: '-- Cari atau Pilih Nama Siswa --',
            allowClear: true,
            width: '100%',
            minimumResultsForSearch: 0 // Selalu tampilkan input cari
        });
    }
}

function bukaModalPanduan() {
    $('#modalPanduanScan').modal('show');
}

// Buka Dialog Pilih Berkas Secara Langsung & Andal
function triggerFileInput(inputId, e) {
    if (e && e.target && (e.target.tagName === 'LABEL' || e.target.closest('label'))) {
        return; // Sudah ditangani oleh elemen native label
    }
    const input = document.getElementById(inputId);
    if (input) {
        input.value = '';
        input.click();
    }
}

// Inisialisasi Tesseract OCR untuk Membaca Tulisan Tangan Siswa
async function initTesseractOcr() {
    if (typeof Tesseract === 'undefined') {
        $('#ocr_status_badge').removeClass('text-success').addClass('text-warning').text('Modul Standar (Tanpa Tesseract CDN)');
        return;
    }
    try {
        tesseractOcrWorker = await Tesseract.createWorker('ind');
        isOcrWorkerReady = true;
        $('#ocr_status_badge').text('Aktif (Engine Siap)');
    } catch (e) {
        try {
            tesseractOcrWorker = await Tesseract.createWorker('eng');
            isOcrWorkerReady = true;
            $('#ocr_status_badge').text('Aktif (Engine Siap)');
        } catch (err) {
            console.warn('OCR Worker init fallback:', err);
            $('#ocr_status_badge').text('Mode Heuristik Aktif');
        }
    }
}

// ----------------------------------------------------
// 1. MANAJEMEN MODE PERANGKAT (SCANNER PRINTER / WEBCAM / HP / UPLOAD)
// ----------------------------------------------------
function switchDeviceMode(mode) {
    currentDeviceMode = mode;

    // Reset tombol tab
    $('.device-mode-btn').removeClass('btn-primary active').addClass('btn-outline-primary');
    $('#tab_btn_' + mode).removeClass('btn-outline-primary').addClass('btn-primary active');

    // Sembunyikan semua view kiri
    $('#view_scanner_printer_mode, #view_webcam_mode, #view_mobile_mode, #view_upload_mode').hide();

    if (mode === 'scanner') {
        $('#panel_input_title').html('<i class="fas fa-print text-primary mr-1"></i> Mode Perangkat Scanner Printer (Flatbed / ADF)');
        $('#view_scanner_printer_mode').show();
        $('#camera_controls').attr('style', 'display: none !important');
        stopCameraStream();
        $('#scanner_status_msg').html('<span class="text-primary font-weight-bold"><i class="fas fa-print mr-1"></i> Mode Scanner Printer Siap. Masukkan hasil scan PDF (tumpukan ADF) atau JPG flatbed.</span>');
    } else if (mode === 'webcam') {
        $('#panel_input_title').html('<i class="fas fa-video text-primary mr-1"></i> Mode Web Cam (PC / Laptop USB)');
        $('#view_webcam_mode').show();
        $('#camera_controls').attr('style', 'display: flex !important');
        startCameraStream(false);
    } else if (mode === 'mobile') {
        $('#panel_input_title').html('<i class="fas fa-mobile-alt text-primary mr-1"></i> Mode Kamera Smartphone / HP');
        $('#view_mobile_mode').show();
        $('#camera_controls').attr('style', 'display: none !important');
        startCameraStream(true);
    } else if (mode === 'upload') {
        $('#panel_input_title').html('<i class="fas fa-folder-open text-primary mr-1"></i> Unggah Berkas Lembar Jawaban');
        $('#view_upload_mode').show();
        $('#camera_controls').attr('style', 'display: none !important');
        stopCameraStream();
    }
}

// Toggle Flip / Cermin Web Cam
function toggleWebcamMirror() {
    isWebcamMirrored = !isWebcamMirrored;
    if (isWebcamMirrored) {
        $('#video_stream').addClass('video-mirrored');
        $('#btn_mirror_webcam').removeClass('btn-outline-primary').addClass('btn-primary text-white');
    } else {
        $('#video_stream').removeClass('video-mirrored');
        $('#btn_mirror_webcam').removeClass('btn-primary text-white').addClass('btn-outline-primary');
    }
}

// ----------------------------------------------------
// 2. KAMERA ENGINE (WEBCAM & SMARTPHONE)
// ----------------------------------------------------
function initCameraDevices() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return;

    navigator.mediaDevices.enumerateDevices().then(devices => {
        const videoDevices = devices.filter(d => d.kind === 'videoinput');
        const sel = $('#sel_camera_device');
        sel.empty();

        if (videoDevices.length === 0) {
            sel.append('<option value="">Kamera Default</option>');
            return;
        }

        videoDevices.forEach((device, idx) => {
            const label = device.label || `Kamera / Webcam ${idx + 1}`;
            sel.append(`<option value="${device.deviceId}">${label}</option>`);
        });
    }).catch(err => {
        console.warn('Gagal membaca daftar kamera:', err);
    });
}

function startCameraStream(preferBackCamera = false) {
    stopCameraStream();

    const video = document.getElementById('video_stream');
    const deviceId = $('#sel_camera_device').val();
    const constraints = {
        video: {
            width: { ideal: 1920 },
            height: { ideal: 1080 }
        }
    };
    if (deviceId && !preferBackCamera) {
        constraints.video.deviceId = { exact: deviceId };
    } else {
        constraints.video.facingMode = preferBackCamera ? { ideal: 'environment' } : { ideal: 'user' };
    }

    navigator.mediaDevices.getUserMedia(constraints)
        .then(stream => {
            activeVideoStream = stream;
            video.srcObject = stream;
            video.play();
            $('#scanner_status_msg').html('<span class="text-success"><i class="fas fa-check-circle mr-1"></i> Video aktif. Sejajarkan lembar LJK ke dalam bingkai panduan lalu klik tombol Ambil Foto.</span>');
        })
        .catch(err => {
            console.error('Kamera error:', err);
            $('#scanner_status_msg').html('<span class="text-danger"><i class="fas fa-exclamation-triangle mr-1"></i> Tidak dapat mengakses kamera/webcam. Pastikan izin kamera aktif.</span>');
        });
}

function stopCameraStream() {
    if (activeVideoStream) {
        activeVideoStream.getTracks().forEach(t => t.stop());
        activeVideoStream = null;
    }
}

function restartCamera() {
    startCameraStream(currentDeviceMode === 'mobile');
}

function captureAndProcessFromCamera() {
    const video = document.getElementById('video_stream');
    if (!video || !video.videoWidth) {
        Swal.fire('Peringatan', 'Video kamera belum siap atau belum aktif.', 'warning');
        return;
    }

    const canvas = document.getElementById('hidden_process_canvas');
    canvas.width = video.videoWidth;
    canvas.height = video.videoHeight;
    const ctx = canvas.getContext('2d');

    // Jika video dimirror, gambarkan sesuai mirror
    if (isWebcamMirrored) {
        ctx.translate(canvas.width, 0);
        ctx.scale(-1, 1);
    }
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
    if (isWebcamMirrored) {
        ctx.setTransform(1, 0, 0, 1, 0, 0);
    }

    const base64 = canvas.toDataURL('image/jpeg', 0.94);
    currentSavedImageBase64 = base64;

    // Tampilkan canvas preview
    const previewCanvas = document.getElementById('file_preview_canvas');
    previewCanvas.width = canvas.width;
    previewCanvas.height = canvas.height;
    const prevCtx = previewCanvas.getContext('2d');
    prevCtx.drawImage(canvas, 0, 0);
    $('#canvas_preview_container').show();

    processImageOMR(canvas, base64);
}

// Drag & Drop Setup
function setupDragAndDrop() {
    ['drop_area_scanner', 'drop_area_general'].forEach(id => {
        const dropArea = document.getElementById(id);
        if (!dropArea) return;

        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(eventName => {
            dropArea.addEventListener(eventName, e => { e.preventDefault(); e.stopPropagation(); }, false);
        });

        ['dragenter', 'dragover'].forEach(eventName => {
            dropArea.addEventListener(eventName, () => dropArea.classList.add('dragover'), false);
        });
        ['dragleave', 'drop'].forEach(eventName => {
            dropArea.addEventListener(eventName, () => dropArea.classList.remove('dragover'), false);
        });

        dropArea.addEventListener('drop', (e) => {
            const files = e.dataTransfer.files;
            handleFilesSelected(files);
        });
    });
}

// ----------------------------------------------------
// 3. PRA-PEMROSESAN CITRA HASIL SCANNER PRINTER
// ----------------------------------------------------
function preprocessScannerPrinterImage(canvas) {
    if (currentDeviceMode !== 'scanner') return;

    const ctx = canvas.getContext('2d');
    const w = canvas.width;
    const h = canvas.height;

    // Bersihkan bayangan tepi penutup kaca flatbed (tepi 1.5% dibuat putih)
    if ($('#opt_clean_shadow').is(':checked')) {
        ctx.fillStyle = '#ffffff';
        const borderX = Math.round(w * 0.015);
        const borderY = Math.round(h * 0.015);
        ctx.fillRect(0, 0, w, borderY);
        ctx.fillRect(0, h - borderY, w, borderY);
        ctx.fillRect(0, 0, borderX, h);
        ctx.fillRect(w - borderX, 0, borderX, h);
    }

    // Peningkatan kontras kertas scanner (menghapus latar abu-abu scanner)
    if ($('#opt_paper_contrast').is(':checked')) {
        const imgData = ctx.getImageData(0, 0, w, h);
        const data = imgData.data;
        for (let i = 0; i < data.length; i += 4) {
            let r = data[i], g = data[i+1], b = data[i+2];
            let lum = (0.299 * r + 0.587 * g + 0.114 * b);
            if (lum > 190) {
                // Buat kertas scanner menjadi putih bersih
                data[i] = 255;
                data[i+1] = 255;
                data[i+2] = 255;
            } else if (lum < 120) {
                // Buat bulatan & tulisan tangan semakin hitam pekat
                data[i] = Math.max(0, r - 30);
                data[i+1] = Math.max(0, g - 30);
                data[i+2] = Math.max(0, b - 30);
            }
        }
        ctx.putImageData(imgData, 0, 0);
    }
}

// Detektor Batas Kertas Putih (Mengabaikan Latar Hitam/Abu-abu Scanner Flatbed)
function detectPaperBounds(pixels, w, h) {
    const colWhiteRatio = new Float32Array(w);
    const yStart = Math.floor(h * 0.10);
    const yEnd = Math.floor(h * 0.90);
    const yStep = 6;
    const sampleYCount = Math.max(1, Math.floor((yEnd - yStart) / yStep));

    for (let x = 0; x < w; x++) {
        let whiteCount = 0;
        for (let y = yStart; y < yEnd; y += yStep) {
            const idx = (y * w + x) * 4;
            const lum = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
            if (lum > 140) whiteCount++;
        }
        colWhiteRatio[x] = whiteCount / sampleYCount;
    }

    // Cari segmen horizontal putih kontinu terpanjang (minimal 30% lebar canvas)
    let bestXStart = 0;
    let bestXLen = w;
    let curXStart = -1;

    for (let x = 0; x < w; x++) {
        if (colWhiteRatio[x] >= 0.45) {
            if (curXStart === -1) curXStart = x;
        } else {
            if (curXStart !== -1) {
                const len = x - curXStart;
                if (len > bestXLen || (bestXLen === w && len > w * 0.30)) {
                    bestXLen = len;
                    bestXStart = curXStart;
                }
                curXStart = -1;
            }
        }
    }
    if (curXStart !== -1) {
        const len = w - curXStart;
        if (len > bestXLen || (bestXLen === w && len > w * 0.30)) {
            bestXLen = len;
            bestXStart = curXStart;
        }
    }

    const paperLeft = bestXStart;
    const paperRight = Math.min(w - 1, bestXStart + bestXLen);
    const paperW = paperRight - paperLeft;

    // Cari batas vertikal atas & bawah di dalam kolom kertas putih
    const rowWhiteRatio = new Float32Array(h);
    const xStep = 6;
    const sampleXStart = Math.floor(paperLeft + paperW * 0.10);
    const sampleXEnd = Math.floor(paperLeft + paperW * 0.90);

    for (let y = 0; y < h; y++) {
        let whiteCount = 0;
        let tot = 0;
        for (let x = sampleXStart; x < sampleXEnd; x += xStep) {
            tot++;
            const idx = (y * w + x) * 4;
            const lum = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
            if (lum > 140) whiteCount++;
        }
        rowWhiteRatio[y] = tot > 0 ? (whiteCount / tot) : 0;
    }

    let bestYStart = 0;
    let bestYLen = h;
    let curYStart = -1;

    for (let y = 0; y < h; y++) {
        if (rowWhiteRatio[y] >= 0.40) {
            if (curYStart === -1) curYStart = y;
        } else {
            if (curYStart !== -1) {
                const len = y - curYStart;
                if (len > bestYLen || (bestYLen === h && len > h * 0.30)) {
                    bestYLen = len;
                    bestYStart = curYStart;
                }
                curYStart = -1;
            }
        }
    }
    if (curYStart !== -1) {
        const len = h - curYStart;
        if (len > bestYLen || (bestYLen === h && len > h * 0.30)) {
            bestYLen = len;
            bestYStart = curYStart;
        }
    }

    const paperTop = bestYStart;
    const paperBottom = Math.min(h - 1, bestYStart + bestYLen);
    const paperH = paperBottom - paperTop;

    return {
        left: paperLeft,
        right: paperRight,
        top: paperTop,
        bottom: paperBottom,
        width: Math.max(100, paperW),
        height: Math.max(100, paperH)
    };
}

// ----------------------------------------------------
// 4. PEMBACAAN TULISAN TANGAN SISWA (HANDWRITING OCR)
// ----------------------------------------------------
async function extractAndRecognizeHandwriting(canvas, templatePreset) {
    if (!$('#chk_auto_read_handwriting').is(':checked')) {
        $('#handwriting_preview_box').hide();
        return;
    }

    const w = canvas.width;
    const h = canvas.height;
    const ctx = canvas.getContext('2d');
    const imgData = ctx.getImageData(0, 0, w, h);
    const paper = detectPaperBounds(imgData.data, w, h);

    // Area identitas siswa (Nama Peserta, Nomor/NISN, Kelas, Mapel)
    // Relatif terhadap batas kertas putih yang terdeteksi
    const cropX = paper.left + Math.round(paper.width * 0.035);
    const cropY = paper.top + Math.round(paper.height * 0.028);
    const cropW = Math.min(w - cropX, Math.round(paper.width * 0.70));
    const cropH = Math.min(h - cropY, Math.round(paper.height * 0.098));

    // Salin potongan tulisan tangan asli ke kanvas preview
    const cropCanvas = document.getElementById('handwriting_crop_canvas');
    cropCanvas.width = cropW;
    cropCanvas.height = cropH;
    const cropCtx = cropCanvas.getContext('2d');
    cropCtx.drawImage(canvas, cropX, cropY, cropW, cropH, 0, 0, cropW, cropH);

    $('#handwriting_preview_box').show();
    $('#ocr_detected_text').html('<i class="fas fa-spinner fa-spin mr-1"></i> Membaca tulisan tangan...');
    $('#ocr_confidence_badge').removeClass('badge-success badge-warning').addClass('badge-secondary').text('Memproses...');

    let rawOcrText = '';
    try {
        if (tesseractOcrWorker) {
            const res = await tesseractOcrWorker.recognize(cropCanvas);
            rawOcrText = res.data.text || '';
        } else if (typeof Tesseract !== 'undefined') {
            const res = await Tesseract.recognize(cropCanvas, 'ind+eng');
            rawOcrText = res.data.text || '';
        }
    } catch (e) {
        console.warn('Gagal membaca OCR tulisan tangan:', e);
    }

    // Ekstraksi Cerdas Baris Nama Siswa & Nomor Peserta
    let extractedName = '';
    let extractedNo = '';
    const lines = (rawOcrText || '').split(/[\r\n]+/);

    for (let line of lines) {
        const l = line.trim();
        if (!l) continue;

        // Pola NAMA [: / = / - / .] [Nama Siswa]
        const matchNama = l.match(/(?:nama\s*peserta|nama\s*siswa|nama|name)\s*[:\.\-=]?\s*([a-zA-Z\s'\.]{3,50})/i);
        if (matchNama) {
            let candidate = matchNama[1].trim();
            // Buang teks kolom tetangga jika terbaca sebaris (MAPEL, KELAS, NO, NOMOR, RUANG, dsb)
            candidate = candidate.replace(/\b(mapel|mata\s*pelajaran|kelas|no|nomor|ruang|tgl|tanggal|waktu|nis|nisn)\b.*$/i, '').trim();
            candidate = candidate.replace(/[\.\-_=\/\\]+$/g, '').trim();
            if (candidate.length >= 3) {
                extractedName = candidate;
            }
        }

        // Tangkap No. Peserta / Nomor Ujian jika ada
        const matchNo = l.match(/(?:no\.\s*peserta|nomor\s*peserta|no|nomor|nis|nisn)\s*[:\.\-=]?\s*([0-9]{1,15})/i);
        if (matchNo) {
            extractedNo = matchNo[1].trim();
        }
    }

    // Jika pola eksplisit nama belum tertangkap, bersihkan teks dari boilerplate judul umum LJK
    let cleanText = extractedName;
    if (!cleanText) {
        cleanText = rawOcrText.replace(/(lembar\s*jawab|asesmen\s*sumatif|akhir\s*semester|asas|pas|pat|madrasah\s*ibtidaiyah|semester\s*gasal|semester\s*genap|tahun\s*pelajaran|pilihan\s*ganda|komplek|nama|peserta|siswa|nomor|nisn|kelas|mapel|ujian|waktu|hari|tanggal|:|_|\-|\=|\/)/gi, ' ').trim();
        cleanText = cleanText.replace(/\s+/g, ' ');
    }

    const displayText = extractedName || cleanText;
    $('#ocr_detected_text').text(displayText || '(Tulisan tipis / tidak terdeteksi)');

    // Cocokkan teks hasil bacaan dengan data siswa kelas guru login
    if (SISWA_KELAS_LIST && SISWA_KELAS_LIST.length > 0) {
        matchStudentWithClass(extractedName, cleanText, rawOcrText, extractedNo);
    }
}

// Algoritma Pencocokan Cerdas (Fuzzy String & Token Matching Siswa Kelas)
function matchStudentWithClass(extractedName, cleanOcr, rawOcr, extractedNo) {
    if (!extractedName && !cleanOcr && !rawOcr && !extractedNo) return;

    const lowerExtracted = (extractedName || '').toLowerCase().trim();
    const lowerClean = (cleanOcr || '').toLowerCase().trim();
    const fullLowerOcr = (rawOcr || '').toLowerCase();
    const targetNo = parseInt(extractedNo) || 0;

    const scoredStudents = [];

    SISWA_KELAS_LIST.forEach((s, sIdx) => {
        const sName = s.nama_siswa.toLowerCase().trim();
        const sNisn = (s.nisn || '').trim();
        const sAbsen = sIdx + 1; // Nomor urut / absen siswa di kelas

        let score = 0;

        // 1. Kecocokan langsung NISN jika nomor berupa NISN
        if (sNisn && extractedNo && (extractedNo === sNisn || digitsIn(rawOcr).includes(sNisn))) {
            score = 1.0;
        }
        // 2. Kecocokan nama yang diekstrak dari label NAMA
        else if (lowerExtracted && (sName === lowerExtracted || sName.includes(lowerExtracted) || lowerExtracted.includes(sName))) {
            score = 0.98;
        }
        // 3. Nama lengkap siswa ada di dalam seluruh teks OCR
        else if (fullLowerOcr.includes(sName)) {
            score = 0.95;
        }
        else {
            // 4. Token Matching per kata nama siswa (misal: "Sekar", "Novi", "Arza", "Bela")
            const sTokens = sName.split(/\s+/).filter(w => w.length >= 2);
            let matchedTokens = 0;

            const searchPool = (lowerExtracted ? lowerExtracted + ' ' : '') + lowerClean + ' ' + fullLowerOcr;
            const poolTokens = searchPool.split(/\s+/).filter(w => w.length >= 2);

            sTokens.forEach(st => {
                if (poolTokens.some(pt => pt === st || pt.includes(st) || st.includes(pt) || calcLevenshtein(st, pt) <= 1)) {
                    matchedTokens++;
                }
            });

            const tokenRatio = sTokens.length > 0 ? (matchedTokens / sTokens.length) : 0;
            const sim = lowerExtracted ? calcStringSimilarity(sName, lowerExtracted) : calcStringSimilarity(sName, lowerClean);
            score = Math.max(tokenRatio * 0.95, sim);

            // Jika nomor urut / absen cocok dan ada kecocokan nama parsial, tambahkan skor
            if (targetNo > 0 && targetNo === sAbsen && score >= 0.30) {
                score = Math.min(0.99, score + 0.35);
            }
        }

        if (score >= 0.30) {
            scoredStudents.push({ student: s, score: score });
        }
    });

    function digitsIn(str) {
        return (str || '').replace(/\D/g, '');
    }

    // Urutkan dari skor tertinggi
    scoredStudents.sort((a, b) => b.score - a.score);

    if (scoredStudents.length > 0 && scoredStudents[0].score >= 0.40) {
        const best = scoredStudents[0].student;
        const bestScore = scoredStudents[0].score;

        // Otomatis pilih siswa di dropdown & form
        $('#res_id_siswa').val(best.id_siswa).trigger('change');
        $('#res_nama_peserta').val(best.nama_siswa);
        if (best.nisn) $('#res_nomor_peserta').val(best.nisn);

        const pct = Math.min(100, Math.round(bestScore * 100));
        $('#ocr_confidence_badge').removeClass('badge-secondary badge-warning').addClass('badge-success').text(`Kecocokan: ${pct}%`);
        $('#ocr_match_alert').html(`<i class="fas fa-check-circle mr-1 text-success"></i> Cocok otomatis: <strong>${best.nama_siswa}</strong>`);

        // Tampilkan saran alternatif jika ada pilihan lain
        if (scoredStudents.length > 1) {
            let chips = '';
            scoredStudents.slice(1, 4).forEach(item => {
                const altPct = Math.round(item.score * 100);
                chips += `<button type="button" class="btn btn-xs btn-outline-primary student-chip-btn mr-1 mb-1" onclick="selectStudentManual(${item.student.id_siswa})">${item.student.nama_siswa} (${altPct}%)</button>`;
            });
            $('#student_suggestion_chips').html(chips);
            $('#student_suggestion_wrap').show();
        } else {
            $('#student_suggestion_wrap').hide();
        }
    } else {
        $('#ocr_confidence_badge').removeClass('badge-success').addClass('badge-warning').text('Verifikasi Manual');
        $('#ocr_match_alert').html('<i class="fas fa-info-circle mr-1 text-warning"></i> Nama belum cocok otomatis. Silakan pilih dari dropdown.');
        $('#student_suggestion_wrap').hide();
    }
}

function selectStudentManual(idSiswa) {
    $('#res_id_siswa').val(idSiswa).trigger('change');
    const s = SISWA_KELAS_LIST.find(x => parseInt(x.id_siswa) === parseInt(idSiswa));
    if (s) {
        $('#res_nama_peserta').val(s.nama_siswa);
        if (s.nisn) $('#res_nomor_peserta').val(s.nisn);
        $('#ocr_match_alert').html(`<i class="fas fa-check-circle mr-1 text-success"></i> Dipilih: <strong>${s.nama_siswa}</strong>`);
    }
}

// Algoritma Jarak Levenshtein
function calcLevenshtein(a, b) {
    if (a.length === 0) return b.length;
    if (b.length === 0) return a.length;
    const matrix = [];
    for (let i = 0; i <= b.length; i++) matrix[i] = [i];
    for (let j = 0; j <= a.length; j++) matrix[0][j] = j;

    for (let i = 1; i <= b.length; i++) {
        for (let j = 1; j <= a.length; j++) {
            if (b.charAt(i - 1) === a.charAt(j - 1)) {
                matrix[i][j] = matrix[i - 1][j - 1];
            } else {
                matrix[i][j] = Math.min(
                    matrix[i - 1][j - 1] + 1,
                    matrix[i][j - 1] + 1,
                    matrix[i - 1][j] + 1
                );
            }
        }
    }
    return matrix[b.length][a.length];
}

function calcStringSimilarity(s1, s2) {
    let longer = s1;
    let shorter = s2;
    if (s1.length < s2.length) { longer = s2; shorter = s1; }
    const longerLength = longer.length;
    if (longerLength === 0) return 1.0;
    return (longerLength - calcLevenshtein(longer, shorter)) / parseFloat(longerLength);
}

async function handleFilesSelected(files) {
    if (!files || files.length === 0) return;

    Swal.fire({
        title: 'Mempersiapkan Berkas...',
        text: 'Memeriksa berkas gambar & halaman PDF...',
        allowOutsideClick: false,
        didOpen: () => Swal.showLoading()
    });

    const fileList = Array.from(files);
    const preparedQueue = [];

    for (let f of fileList) {
        if (f.type === 'application/pdf' || f.name.toLowerCase().endsWith('.pdf')) {
            // Render setiap halaman PDF menggunakan PDF.js
            try {
                const arrayBuffer = await f.arrayBuffer();
                const pdf = await pdfjsLib.getDocument({data: arrayBuffer}).promise;
                for (let pNum = 1; pNum <= pdf.numPages; pNum++) {
                    const page = await pdf.getPage(pNum);
                    const viewport = page.getViewport({scale: 1.5});
                    const tempCanvas = document.createElement('canvas');
                    tempCanvas.width = viewport.width;
                    tempCanvas.height = viewport.height;
                    const ctx = tempCanvas.getContext('2d');
                    await page.render({canvasContext: ctx, viewport: viewport}).promise;

                    const dataUrl = tempCanvas.toDataURL('image/jpeg', 0.92);
                    preparedQueue.push({
                        name: `${f.name} (Hal ${pNum})`,
                        dataUrl: dataUrl
                    });
                }
            } catch (err) {
                console.error('Gagal mengekstrak PDF', err);
            }
        } else {
            // Berkas Gambar
            preparedQueue.push({
                name: f.name,
                file: f
            });
        }
    }

    Swal.close();

    if (preparedQueue.length === 0) {
        Swal.fire('Gagal', 'Tidak ada lembar yang dapat diproses dari berkas yang dipilih.', 'error');
        return;
    }

    batchFilesQueue = preparedQueue;
    currentBatchIndex = 0;

    if (batchFilesQueue.length > 1) {
        $('#batch_queue_container').show();
        updateBatchChips();
    } else {
        $('#batch_queue_container').hide();
    }

    processNextFileInBatch();
}

function updateBatchChips() {
    const total = batchFilesQueue.length;
    $('#batch_status_text').text(`Antrean Berkas: ${currentBatchIndex + 1} dari ${total} Lembar`);
    const pct = Math.round(((currentBatchIndex) / total) * 100);
    $('#batch_progress_bar').css('width', pct + '%');

    let chipsHtml = '';
    batchFilesQueue.forEach((f, idx) => {
        const active = (idx === currentBatchIndex) ? 'badge-primary' : (idx < currentBatchIndex ? 'badge-success' : 'badge-light border');
        chipsHtml += `<span class="badge ${active} mr-1 mb-1 font-weight-normal">${idx + 1}. ${f.name}</span>`;
    });
    $('#batch_file_chips').html(chipsHtml);
}

function clearBatchQueue() {
    batchFilesQueue = [];
    currentBatchIndex = 0;
    $('#batch_queue_container').hide();
    $('#file_input_scanner_printer, #file_input_scanner_general, #file_input_scanner').val('');
}

function processNextFileInBatch() {
    if (currentBatchIndex >= batchFilesQueue.length) {
        Swal.fire('Selesai', 'Seluruh berkas antrean telah diproses.', 'success');
        clearBatchQueue();
        return;
    }

    const item = batchFilesQueue[currentBatchIndex];
    updateBatchChips();

    if (item.dataUrl) {
        // Dari PDF yang sudah di-render ke dataURL
        const img = new Image();
        img.onload = function() {
            const canvas = document.getElementById('file_preview_canvas');
            canvas.width = img.width;
            canvas.height = img.height;
            const ctx = canvas.getContext('2d');
            ctx.drawImage(img, 0, 0);

            $('#canvas_preview_container').show();
            currentSavedImageBase64 = item.dataUrl;

            processImageOMR(canvas, item.dataUrl);
        };
        img.src = item.dataUrl;
    } else if (item.file) {
        // Dari file gambar
        const reader = new FileReader();
        reader.onload = function(e) {
            const img = new Image();
            img.onload = function() {
                const canvas = document.getElementById('file_preview_canvas');
                canvas.width = img.width;
                canvas.height = img.height;
                const ctx = canvas.getContext('2d');
                ctx.drawImage(img, 0, 0);

                $('#canvas_preview_container').show();
                currentSavedImageBase64 = e.target.result;

                processImageOMR(canvas, e.target.result);
            };
            img.src = e.target.result;
        };
        reader.readAsDataURL(item.file);
    }
}

// Inti Pemrosesan OMR (Optical Mark Recognition Engine)
async function processImageOMR(canvas, base64Image) {
    $('#scanner_status_msg').html('<span class="text-primary"><i class="fas fa-spinner fa-spin mr-1"></i> Sedang membaca bulatan, QR Code & tulisan tangan nama...</span>');
    $('#detection_badge').removeClass().addClass('badge badge-warning').text('Menganalisis...');

    const ctx = canvas.getContext('2d');
    const w = canvas.width;
    const h = canvas.height;
    const templatePreset = $('#sel_template_ljk').val();

    // 1. Baca Tulisan Tangan Siswa (Handwriting OCR) dari citra asli & Cocokkan dengan Siswa Kelas
    try {
        await extractAndRecognizeHandwriting(canvas, templatePreset);
    } catch (e) {
        console.warn('Handwriting OCR failed:', e);
    }

    // 2. Coba baca QR Code jika ada di lembar LJK
    let qrDetected = false;
    try {
        const imgData = ctx.getImageData(0, 0, w, h);
        if (typeof jsQR !== 'undefined') {
            const qrCode = jsQR(imgData.data, w, h);
            if (qrCode && qrCode.data) {
                parseQrMetadata(qrCode.data);
                qrDetected = true;
            }
        }
    } catch (e) {
        console.warn('QR check failed', e);
    }

    // 3. Optimasi citra khusus jika menggunakan Scanner Printer Flatbed/ADF
    preprocessScannerPrinterImage(canvas);

    // 4. Ekstraksi Citra & Analisis Jawaban (Mendukung Tabel Matriks Silang & Bubble OMR)
    const thresholdSlider = parseInt($('#sensitivitas_omr').val()) || 40;
    const detectedAnswers = analyzeOmrGrid(canvas, thresholdSlider);

    currentDetectedAnswers = detectedAnswers;
    updateResultsUI(detectedAnswers);

    $('#detection_badge').removeClass().addClass('badge badge-success').text('Selesai Dipindai');
    $('#scanner_status_msg').html('<span class="text-success"><i class="fas fa-check-circle mr-1"></i> Lembar berhasil dianalisis! Silakan periksa hasil di panel kanan.</span>');
}

// ----------------------------------------------------
// ANALISIS GRID JAWABAN (MENDUKUNG FORMAT MATRIKS TABEL SILANG & BUBBLE OMR)
// ----------------------------------------------------
function analyzeOmrGrid(canvas, thresholdRatio) {
    const ctx = canvas.getContext('2d');
    const w = canvas.width;
    const h = canvas.height;
    const templatePreset = $('#sel_template_ljk').val();

    const imgData = ctx.getImageData(0, 0, w, h);
    const pixels = imgData.data;

    // 1. Coba analisis format Tabel Matriks Silang (ASAS / PAS Madrasah / SD / MI)
    const tableAnswers = analyzeTableMatrixLJK(pixels, w, h, thresholdRatio);
    let tableDetectedCount = 0;
    for (let q in tableAnswers) {
        if (tableAnswers[q] && tableAnswers[q] !== '' && tableAnswers[q] !== '-') {
            tableDetectedCount++;
        }
    }

    // Jika preset madrasah_asas_tabel dipilih ATAU terdeteksi minimal 3 jawaban di tabel matriks
    if (templatePreset === 'madrasah_asas_tabel' || tableDetectedCount >= 3) {
        return tableAnswers;
    }

    // 2. Coba analisis format Bulatan OMR Vertikal Standar
    const bubbleAnswers = analyzeStandardBubbleOMR(pixels, w, h, templatePreset, thresholdRatio);
    let bubbleDetectedCount = 0;
    for (let q in bubbleAnswers) {
        if (bubbleAnswers[q] && bubbleAnswers[q] !== '' && bubbleAnswers[q] !== '-') {
            bubbleDetectedCount++;
        }
    }

    return (tableDetectedCount > bubbleDetectedCount) ? tableAnswers : bubbleAnswers;
}

// Detektor Batas Garis Vertikal Tabel (Atas & Bawah) Di Dalam Koordinat Kertas
function findTableVerticalBounds(pixels, w, h, ySearchStartPx, ySearchEndPx, xSearchStartPx, xSearchEndPx) {
    const yStart = Math.max(0, Math.floor(ySearchStartPx));
    const yEnd = Math.min(h - 1, Math.floor(ySearchEndPx));
    const xStart = Math.max(0, Math.floor(xSearchStartPx));
    const xEnd = Math.min(w - 1, Math.floor(xSearchEndPx));
    const spanX = Math.max(1, xEnd - xStart);

    let bestTopY = -1;
    let maxTopScore = 0;

    const halfY = Math.floor((yStart + yEnd) / 2);
    for (let y = yStart; y <= halfY; y++) {
        let dark = 0;
        for (let x = xStart; x <= xEnd; x++) {
            const idx = (y * w + x) * 4;
            const lum = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
            if (lum < 155) dark++;
        }
        const score = dark / spanX;
        if (score > 0.25 && score > maxTopScore) {
            maxTopScore = score;
            bestTopY = y;
        }
    }

    let bestBottomY = -1;
    let maxBottomScore = 0;
    for (let y = halfY; y <= yEnd; y++) {
        let dark = 0;
        for (let x = xStart; x <= xEnd; x++) {
            const idx = (y * w + x) * 4;
            const lum = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
            if (lum < 155) dark++;
        }
        const score = dark / spanX;
        if (score > 0.25 && score > maxBottomScore) {
            maxBottomScore = score;
            bestBottomY = y;
        }
    }

    return { topY: bestTopY, bottomY: bestBottomY };
}

// Hitung Kepadatan Piksel Tanda Silang (X) di Dalam Kotak Sel (Mengabaikan Garis Border Tabel)
function calculateCellDarkness(pixels, imgW, imgH, cellX, cellY, cellW, cellH) {
    // Beri bantalan (padding) 25% agar piksel border hitam kotak tabel tidak pernah terhitung
    const padX = cellW * 0.25;
    const padY = cellH * 0.25;
    const xStart = Math.max(0, Math.floor(cellX + padX));
    const xEnd = Math.min(imgW - 1, Math.ceil(cellX + cellW - padX));
    const yStart = Math.max(0, Math.floor(cellY + padY));
    const yEnd = Math.min(imgH - 1, Math.ceil(cellY + cellH - padY));

    let darkPixels = 0;
    let totalPixels = 0;

    for (let py = yStart; py <= yEnd; py++) {
        for (let px = xStart; px <= xEnd; px++) {
            totalPixels++;
            const idx = (py * imgW + px) * 4;
            const lum = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
            if (lum < 160) {
                darkPixels++;
            }
        }
    }

    return totalPixels > 0 ? (darkPixels / totalPixels) : 0;
}

// Analisis Format LJK Tabel Matriks Silang (Format ASAS / PAS Madrasah / SD / MI)
function analyzeTableMatrixLJK(pixels, w, h, thresholdRatio) {
    const answers = {};
    const paper = detectPaperBounds(pixels, w, h);

    // Sensitivitas tanda silang pensil
    const minThreshold = 0.040;

    // 1. Tabel 1: Bagian I Pilihan Ganda (Soal 1 s/d 15)
    const t1SearchTop = paper.top + paper.height * 0.11;
    const t1SearchBottom = paper.top + paper.height * 0.35;
    const t1SearchLeft = paper.left + paper.width * 0.05;
    const t1SearchRight = paper.left + paper.width * 0.95;

    let t1Bounds = findTableVerticalBounds(pixels, w, h, t1SearchTop, t1SearchBottom, t1SearchLeft, t1SearchRight);
    let t1Top = (t1Bounds.topY > 0) ? t1Bounds.topY : Math.round(paper.top + paper.height * 0.155);
    let t1Bottom = (t1Bounds.bottomY > t1Top + Math.round(paper.height * 0.08)) ? t1Bounds.bottomY : Math.round(paper.top + paper.height * 0.315);
    let t1Left = Math.round(paper.left + paper.width * 0.045);
    let t1Right = Math.round(paper.left + paper.width * 0.955);

    const t1W = Math.max(10, t1Right - t1Left);
    const t1H = Math.max(10, t1Bottom - t1Top);
    const qCount1 = Math.min(15, JUMLAH_SOAL);
    const labelColW1 = t1W * 0.058;
    const qColW1 = (t1W - labelColW1) / 15;
    const rowH1 = t1H / 5; // Baris 0 = nomor 1-15, Baris 1..4 = opsi A, B, C, D

    for (let q = 1; q <= qCount1; q++) {
        const cellX = t1Left + labelColW1 + (q - 1) * qColW1;
        const optScores = {};

        ['A', 'B', 'C', 'D'].forEach((opt, oIdx) => {
            const cellY = t1Top + (oIdx + 1) * rowH1;
            optScores[opt] = calculateCellDarkness(pixels, w, h, cellX, cellY, qColW1, rowH1);
        });

        const sorted = ['A', 'B', 'C', 'D'].sort((a, b) => optScores[b] - optScores[a]);
        const bestOpt = sorted[0];
        const bestVal = optScores[bestOpt];
        const secondOpt = sorted[1];
        const secondVal = optScores[secondOpt];

        if (bestVal >= minThreshold) {
            // Hanya anggap DOUBLE jika nilai kedua juga pekat dan selisihnya sangat tipis (< 0.025)
            if (secondVal >= minThreshold && (bestVal - secondVal) < 0.025) {
                answers[q] = 'DOUBLE';
            } else {
                answers[q] = bestOpt;
            }
        } else {
            answers[q] = ''; // Kosong
        }
    }

    // 2. Tabel 2: Bagian II Pilihan Ganda Komplek (Soal 16 s/d 20)
    // Pada format ASAS Madrasah/SD, Tabel 2 HANYA berisi soal 16 s/d 20 (5 kolom)
    if (JUMLAH_SOAL > 15) {
        const qCount2End = Math.min(20, JUMLAH_SOAL);

        let t2Top = Math.round(paper.top + paper.height * 0.355);
        let t2Bottom = Math.round(paper.top + paper.height * 0.480);
        let t2Left = Math.round(paper.left + paper.width * 0.045);
        let t2Right = Math.round(paper.left + paper.width * 0.380); // Hanya 5 kolom soal

        const t2W = Math.max(10, t2Right - t2Left);
        const t2H = Math.max(10, t2Bottom - t2Top);
        const labelColW2 = t2W * 0.160;
        const qColW2 = (t2W - labelColW2) / 5;
        const rowH2 = t2H / 5;

        for (let q = 16; q <= qCount2End; q++) {
            const colIdx = q - 16;
            const cellX = t2Left + labelColW2 + colIdx * qColW2;
            const optScores = {};

            ['A', 'B', 'C', 'D'].forEach((opt, oIdx) => {
                const cellY = t2Top + (oIdx + 1) * rowH2;
                optScores[opt] = calculateCellDarkness(pixels, w, h, cellX, cellY, qColW2, rowH2);
            });

            const sorted = ['A', 'B', 'C', 'D'].sort((a, b) => optScores[b] - optScores[a]);
            const bestOpt = sorted[0];
            const bestVal = optScores[bestOpt];
            const secondOpt = sorted[1];
            const secondVal = optScores[secondOpt];

            if (bestVal >= minThreshold) {
                // Untuk PG Kompleks, ambil opsi terpekat (atau tidak menghukum DOUBLE salah)
                answers[q] = bestOpt;
            } else {
                answers[q] = '';
            }
        }

        // Soal 21 s/d JUMLAH_SOAL (Bagian III Isian & IV Uraian tulisan tangan)
        for (let q = 21; q <= JUMLAH_SOAL; q++) {
            answers[q] = ''; // Diisi manual guru / diverifikasi
        }
    }

    return answers;
}

// Analisis Format Standar Bulatan OMR (SIMAD / Dinas Vertikal 2 Kolom)
function analyzeStandardBubbleOMR(pixels, w, h, templatePreset, thresholdRatio) {
    const answers = {};
    const colCount = 2;
    const itemsPerCol = Math.ceil(JUMLAH_SOAL / colCount);

    let gridBounds = { left: 0.10, right: 0.90, top: 0.35, bottom: 0.93 };
    if (templatePreset === 'universal_grid') {
        gridBounds = { left: 0.08, right: 0.92, top: 0.25, bottom: 0.95 };
    }

    const gridW = (gridBounds.right - gridBounds.left) * w;
    const gridH = (gridBounds.bottom - gridBounds.top) * h;
    const colW = gridW / colCount;
    const rowH = gridH / itemsPerCol;

    for (let q = 1; q <= JUMLAH_SOAL; q++) {
        const colIdx = (q <= itemsPerCol) ? 0 : 1;
        const rowIdx = (colIdx === 0) ? (q - 1) : (q - 1 - itemsPerCol);

        const rowY = (gridBounds.top * h) + (rowIdx * rowH) + (rowH * 0.5);
        const colStartX = (gridBounds.left * w) + (colIdx * colW);

        const optScores = {};
        const optWidth = (colW * 0.70) / JUMLAH_OPSI;

        OPSI_LIST.forEach((opt, oIdx) => {
            const bubbleX = colStartX + (colW * 0.25) + (oIdx * optWidth);
            const radius = Math.max(4, Math.min(rowH * 0.35, optWidth * 0.40));
            const fillRatio = calculateCircleDarkness(pixels, w, h, bubbleX, rowY, radius);
            optScores[opt] = fillRatio;
        });

        const sortedOpts = Object.keys(optScores).sort((a, b) => optScores[b] - optScores[a]);
        const highestOpt = sortedOpts[0];
        const highestVal = optScores[highestOpt];
        const secondOpt = sortedOpts[1];
        const secondVal = optScores[secondOpt];

        const thresholdVal = thresholdRatio / 100;
        if (highestVal >= thresholdVal) {
            if (secondVal >= thresholdVal && (highestVal - secondVal) < 0.15) {
                answers[q] = 'DOUBLE';
            } else {
                answers[q] = highestOpt;
            }
        } else {
            answers[q] = ''; // Kosong
        }
    }

    return answers;
}

// Fungsi Helper Hitung Kegelapan Lingkaran (Darkness Density)
function calculateCircleDarkness(pixels, imgW, imgH, cx, cy, r) {
    let darkPixels = 0;
    let totalPixels = 0;
    const rSq = r * r;

    const startX = Math.max(0, Math.floor(cx - r));
    const endX = Math.min(imgW - 1, Math.ceil(cx + r));
    const startY = Math.max(0, Math.floor(cy - r));
    const endY = Math.min(imgH - 1, Math.ceil(cy + r));

    for (let y = startY; y <= endY; y++) {
        for (let x = startX; x <= endX; x++) {
            const dx = x - cx;
            const dy = y - cy;
            if (dx * dx + dy * dy <= rSq) {
                totalPixels++;
                const idx = (y * imgW + x) * 4;
                const rVal = pixels[idx];
                const gVal = pixels[idx + 1];
                const bVal = pixels[idx + 2];
                // Luminance grayscale
                const lum = (0.299 * rVal + 0.587 * gVal + 0.114 * bVal);
                if (lum < 115) { // Threshold piksel hitam
                    darkPixels++;
                }
            }
        }
    }

    return totalPixels > 0 ? (darkPixels / totalPixels) : 0;
}

// Metadata QR Decoder
function parseQrMetadata(qrText) {
    if (!qrText) return;
    // Format QR SIMAD: "LJK:id_sesi:id_siswa:nisn"
    if (qrText.startsWith('LJK:')) {
        const parts = qrText.split(':');
        const sId = parseInt(parts[2]) || 0;
        const nisn = parts[3] || '';

        if (sId > 0) {
            $('#res_id_siswa').val(sId).trigger('change');
        } else if (nisn !== '') {
            selectStudentByNisn(nisn);
        }
    } else {
        // Coba cocokkan dengan NISN siswa
        selectStudentByNisn(qrText.trim());
    }
}

function selectStudentByNisn(nisn) {
    $('#res_id_siswa option').each(function() {
        if ($(this).data('nisn') === nisn) {
            $('#res_id_siswa').val($(this).val()).trigger('change');
            return false;
        }
    });
}

function onStudentSelectChanged() {
    const opt = $('#res_id_siswa option:selected');
    if (opt.val()) {
        $('#res_nomor_peserta').val(opt.data('nisn') || '');
        $('#res_nama_peserta').val(opt.data('nama') || '');
    }
}

// ----------------------------------------------------
// 3. RENDER BARIS SOAL & UPDATE UI HASIL PERHITUNGAN
// ----------------------------------------------------
function renderEmptyAnswersList() {
    const container = $('#answers_list_container');
    container.empty();

    let html = '';
    for (let i = 1; i <= JUMLAH_SOAL; i++) {
        const key = KUNCI_JAWABAN[i] || '';
        const keyBadge = key ? `<span class="badge badge-light border text-muted mr-2" title="Kunci Jawaban">Kunci: <strong>${key}</strong></span>` : '';

        let typeLabel = '';
        if (i <= 15) {
            typeLabel = '<span class="badge badge-info mr-2">PG</span>';
        } else if (i <= 20) {
            typeLabel = '<span class="badge badge-primary mr-2">PG Komplek</span>';
        } else if (i <= 25) {
            typeLabel = '<span class="badge badge-secondary mr-2">Isian</span>';
        } else {
            typeLabel = '<span class="badge badge-dark mr-2">Uraian</span>';
        }

        html += `
        <div class="d-flex justify-content-between align-items-center py-1 border-bottom q-row" id="row_q_${i}">
            <div class="d-flex align-items-center">
                <span class="font-weight-bold mr-2 text-secondary" style="min-width: 28px;">#${i}.</span>
                ${typeLabel}
                ${keyBadge}
            </div>
            <div class="btn-group btn-group-sm">
        `;

        OPSI_LIST.forEach(opt => {
            html += `<button type="button" class="btn btn-outline-secondary opt-choice-btn py-0 px-2 font-weight-bold" id="btn_q_${i}_${opt}" onclick="manualSelectOption(${i}, '${opt}')">${opt}</button>`;
        });

        html += `
            </div>
        </div>
        `;
    }
    container.html(html);
}

function updateResultsUI(answers) {
    let totalBenar = 0;
    let totalSalah = 0;
    let totalKosong = 0;
    let totalGanda = 0;
    let skorMentah = 0;
    let countScoredQuestions = 0;

    for (let i = 1; i <= JUMLAH_SOAL; i++) {
        const ans = answers[i] || '';
        const key = KUNCI_JAWABAN[i] || '';
        const row = $(`#row_q_${i}`);

        // Hitung butir soal yang memiliki kunci
        if (key !== '') {
            countScoredQuestions++;
        }

        // Reset tombol opsi
        $(`#row_q_${i} .opt-choice-btn`).removeClass('btn-success btn-danger btn-warning btn-primary active').addClass('btn-outline-secondary');
        row.removeClass('correct incorrect empty');

        if (ans === '' || ans === '-') {
            totalKosong++;
            if (key !== '') {
                skorMentah += BOBOT_KOSONG;
            }
            row.addClass('empty');
        } else if (ans === 'DOUBLE') {
            totalGanda++;
            totalSalah++;
            skorMentah += BOBOT_SALAH;
            row.addClass('incorrect');
        } else if (key !== '' && ans === key) {
            totalBenar++;
            skorMentah += BOBOT_BENAR;
            $(`#btn_q_${i}_${ans}`).removeClass('btn-outline-secondary').addClass('btn-success active text-white');
            row.addClass('correct');
        } else {
            // Jika ada kunci tapi jawaban beda -> Salah
            // Jika belum ada kunci (soal isian/uraian), tampilkan warna biru tanpa mengurangi skor
            if (key !== '') {
                totalSalah++;
                skorMentah += BOBOT_SALAH;
                $(`#btn_q_${i}_${ans}`).removeClass('btn-outline-secondary').addClass('btn-danger active text-white');
                row.addClass('incorrect');
            } else {
                $(`#btn_q_${i}_${ans}`).removeClass('btn-outline-secondary').addClass('btn-primary active text-white');
            }
        }
    }

    const maxItems = (countScoredQuestions > 0) ? countScoredQuestions : JUMLAH_SOAL;
    const maxScore = maxItems * BOBOT_BENAR;
    let finalScore = (maxScore > 0) ? Math.round((skorMentah / maxScore) * SKALA_NILAI) : 0;
    if (finalScore < 0) finalScore = 0;
    if (finalScore > SKALA_NILAI) finalScore = SKALA_NILAI;

    $('#res_nilai_akhir').text(finalScore);
    $('#res_total_benar').text(totalBenar);
    $('#res_total_salah').text(totalSalah);
    $('#res_total_kosong').text(totalKosong);
    $('#res_total_ganda').text(totalGanda);

    if (finalScore >= KKM) {
        $('#res_status_kkm').html(`<span class="badge badge-success"><i class="fas fa-check"></i> Tuntas (KKM ${KKM})</span>`);
    } else {
        $('#res_status_kkm').html(`<span class="badge badge-danger"><i class="fas fa-times"></i> Belum Tuntas (KKM ${KKM})</span>`);
    }
}

// Koreksi Manual Jawaban oleh Guru
function manualSelectOption(qNum, opt) {
    if (currentDetectedAnswers[qNum] === opt) {
        currentDetectedAnswers[qNum] = ''; // Batalkan
    } else {
        currentDetectedAnswers[qNum] = opt;
    }
    updateResultsUI(currentDetectedAnswers);
}

// Preset Template LJK
function changeTemplatePreset() {
    const val = $('#sel_template_ljk').val();
    let text = 'Preset ' + $('#sel_template_ljk option:selected').text();
    $('#scanner_status_msg').html(`<span class="text-info"><i class="fas fa-info-circle mr-1"></i> ${text} aktif.</span>`);
}

// ----------------------------------------------------
// 4. SIMPAN HASIL & LANJUT KE LEMBAR BERIKUTNYA
// ----------------------------------------------------
function saveCurrentResult(silent) {
    const idSiswa = $('#res_id_siswa').val();
    const namaPeserta = $('#res_nama_peserta').val().trim();
    const nomorPeserta = $('#res_nomor_peserta').val().trim();

    if (!idSiswa && !namaPeserta && !nomorPeserta) {
        Swal.fire('Peringatan', 'Silakan pilih atau ketik nama siswa untuk lembar ini.', 'warning');
        return;
    }

    const btn = $('#btn_save_result');
    btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan Nilai...');

    const fd = new FormData();
    fd.append('action', 'save_hasil_scan');
    fd.append('id_sesi', SESI_ID);
    fd.append('id_siswa', idSiswa);
    fd.append('nama_peserta', namaPeserta);
    fd.append('nomor_peserta', nomorPeserta);
    fd.append('metode_scan', currentDeviceMode);
    fd.append('jawaban_siswa', JSON.stringify(currentDetectedAnswers));
    if (currentSavedImageBase64) {
        fd.append('image_base64', currentSavedImageBase64);
    }

    fetch('ajax_koreksi_soal.php', {
        method: 'POST',
        body: fd
    })
    .then(r => r.json())
    .then(res => {
        btn.prop('disabled', false).html('<i class="fas fa-check-circle mr-1"></i> SIMPAN NILAI & LANJUT KE LEMBAR BERIKUTNYA');

        if (res.success) {
            // Tandai siswa pada dropdown
            if (idSiswa) {
                const optText = $(`#res_id_siswa option[value="${idSiswa}"]`).text();
                if (!optText.includes('✓')) {
                    $(`#res_id_siswa option[value="${idSiswa}"]`).text(optText + ' ✓');
                }
            }

            if (batchFilesQueue.length > 1 && currentBatchIndex < batchFilesQueue.length - 1) {
                // Mode Batch Upload / ADF Feeder: Otomatis lanjut ke file berikutnya
                currentBatchIndex++;
                resetStudentFields();
                processNextFileInBatch();
            } else {
                Swal.fire({
                    icon: 'success',
                    title: 'Tersimpan!',
                    html: `Nilai <strong>${res.nama_peserta || 'Siswa'}</strong>: <span class="h4 text-primary font-weight-bold">${res.nilai_akhir}</span> berhasil direkap.`,
                    timer: 2000,
                    showConfirmButton: false
                });

                // Reset untuk lembar berikutnya
                resetStudentFields();
            }
        } else {
            Swal.fire('Gagal Menyimpan', res.message, 'error');
        }
    })
    .catch(err => {
        btn.prop('disabled', false).html('<i class="fas fa-check-circle mr-1"></i> SIMPAN NILAI & LANJUT KE LEMBAR BERIKUTNYA');
        Swal.fire('Kesalahan', 'Gagal menyimpan ke server.', 'error');
    });
}

function resetStudentFields() {
    $('#res_id_siswa').val('').trigger('change');
    $('#res_nomor_peserta').val('');
    $('#res_nama_peserta').val('');
    $('#handwriting_preview_box').hide();
    $('#student_suggestion_wrap').hide();
    $('#student_suggestion_chips').empty();
    currentDetectedAnswers = {};
    renderEmptyAnswersList();
    $('#res_nilai_akhir').text('0');
    $('#res_total_benar').text('0');
    $('#res_total_salah').text('0');
    $('#res_total_kosong').text('0');
    $('#res_total_ganda').text('0');
    $('#res_status_kkm').html(`KKM: ${KKM}`);
    $('#detection_badge').removeClass().addClass('badge badge-secondary').text('Menunggu Lembar');
}
</script>

<?php include '../templates/footer.php'; ?>
