<?php
// guru/detail_koreksi.php
// Halaman Detail Sesi Ujian & Koreksi Multi-Tab Lengkap SIMAD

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

$id_sesi = (int)($_GET['id'] ?? 0);
if ($id_sesi <= 0) {
    redirect('koreksi_soal.php');
}

// Otorisasi Sesi
$wali_kelas_id = 0;
try {
    $stWali = $pdo->prepare("SELECT id_kelas FROM tb_kelas WHERE wali_kelas = ? OR wali_kelas = (SELECT nama_guru FROM tb_guru WHERE id_guru = ?)");
    $stWali->execute([$guru_id, $guru_id]);
    $wali_kelas_id = (int)$stWali->fetchColumn() ?: 0;
} catch (Throwable $e) {}

$stmt = $pdo->prepare("
    SELECT s.*, m.nama_mapel, k.nama_kelas, g.nama_guru
    FROM tb_koreksi_sesi s
    LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = s.id_mapel
    LEFT JOIN tb_kelas k ON k.id_kelas = s.id_kelas
    LEFT JOIN tb_guru g ON g.id_guru = s.id_guru
    WHERE s.id_sesi = ?
");
$stmt->execute([$id_sesi]);
$sesi = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$sesi) {
    redirect('koreksi_soal.php');
}

if ($user_level !== 'admin' && $user_level !== 'kepala_madrasah') {
    if ((int)$sesi['id_guru'] !== $guru_id && ($wali_kelas_id <= 0 || (int)$sesi['id_kelas'] !== $wali_kelas_id)) {
        redirect('koreksi_soal.php');
    }
}

$page_title = 'Detail Ujian: ' . htmlspecialchars($sesi['judul']);

// Ambil butir soal
$stSoal = $pdo->prepare("SELECT * FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
$stSoal->execute([$id_sesi]);
$soal_list = $stSoal->fetchAll(PDO::FETCH_ASSOC);

// Ambil hasil scan siswa
$stHasil = $pdo->prepare("
    SELECT h.*, s.nisn, s.nama_siswa AS siswa_db_nama
    FROM tb_koreksi_hasil h
    LEFT JOIN tb_siswa s ON s.id_siswa = h.id_siswa
    WHERE h.id_sesi = ?
    ORDER BY COALESCE(s.nama_siswa, h.nama_peserta) ASC
");
$stHasil->execute([$id_sesi]);
$hasil_list = $stHasil->fetchAll(PDO::FETCH_ASSOC);

// Hitung statistik sesi
$total_peserta = count($hasil_list);
$total_lulus = 0;
$total_perlu_cek = 0;
$skor_sum = 0;
$nilai_maks = 0;
$nilai_min = $total_peserta > 0 ? 100 : 0;

foreach ($hasil_list as $h) {
    $score = (float)$h['nilai_akhir'];
    $skor_sum += $score;
    if ($score >= (float)$sesi['kkm']) $total_lulus++;
    if ($h['status_koreksi'] === 'Perlu Cek') $total_perlu_cek++;
    if ($score > $nilai_maks) $nilai_maks = $score;
    if ($score < $nilai_min) $nilai_min = $score;
}

$rata_rata = $total_peserta > 0 ? round($skor_sum / $total_peserta, 1) : 0;
$persen_lulus = $total_peserta > 0 ? round(($total_lulus / $total_peserta) * 100, 1) : 0;

// Daftar siswa di kelas (untuk seleksi identitas)
$kelas_siswa = [];
if (!empty($sesi['id_kelas'])) {
    $stK = $pdo->prepare("SELECT id_siswa, nama_siswa, nisn FROM tb_siswa WHERE id_kelas = ? ORDER BY nama_siswa ASC");
    $stK->execute([$sesi['id_kelas']]);
    $kelas_siswa = $stK->fetchAll(PDO::FETCH_ASSOC);
}

// Analisis Butir Soal
$analisis_data = KoreksiHelper::getAnalisisButirSoal($pdo, $id_sesi);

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
.nav-tabs .nav-link {
    border-radius: 8px 8px 0 0 !important;
}
</style>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <div class="section-header-back">
                <a href="koreksi_soal.php" class="btn btn-icon"><i class="fas fa-arrow-left"></i></a>
            </div>
            <h1><?php echo htmlspecialchars($sesi['judul']); ?></h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item"><a href="koreksi_soal.php">Koreksi Soal</a></div>
                <div class="breadcrumb-item active">Detail Ujian</div>
            </div>
        </div>

        <div class="section-body">
            <!-- Summary Banner -->
            <div class="card bg-primary text-white shadow-sm mb-4">
                <div class="card-body py-3">
                    <div class="row align-items-center">
                        <div class="col-md-7 col-12 mb-2 mb-md-0">
                            <h4 class="font-weight-bold mb-1 text-white"><?php echo htmlspecialchars($sesi['judul']); ?></h4>
                            <p class="mb-0 text-white-50">
                                <b>Mapel:</b> <?php echo htmlspecialchars($sesi['nama_mapel'] ?: 'Umum'); ?> &nbsp;|&nbsp;
                                <b>Kelas:</b> <?php echo htmlspecialchars($sesi['nama_kelas'] ?: '-'); ?> &nbsp;|&nbsp;
                                <b>Asesmen:</b> <?php echo htmlspecialchars($sesi['jenis_asesmen']); ?> &nbsp;|&nbsp;
                                <b>Tahun:</b> <?php echo htmlspecialchars($sesi['tahun_ajaran'] ?: '-'); ?> (<?php echo htmlspecialchars($sesi['semester'] ?: '-'); ?>)
                            </p>
                        </div>
                        <div class="col-md-5 col-12 text-md-right">
                            <a href="scan_koreksi.php?id_sesi=<?php echo $id_sesi; ?>" class="btn btn-warning font-weight-bold shadow-sm mr-1">
                                <i class="fas fa-camera mr-1"></i> Scan Lembar Siswa
                            </a>
                            <a href="cetak_ljk.php?id_sesi=<?php echo $id_sesi; ?>&mode=kelas" target="_blank" class="btn btn-light font-weight-bold shadow-sm">
                                <i class="fas fa-print mr-1"></i> Cetak LJK Kelas
                            </a>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab Navigation (7 Tabs Sesuai Spesifikasi) -->
            <div class="card shadow-sm">
                <div class="card-header p-2 bg-light">
                    <ul class="nav nav-tabs card-header-tabs" id="koreksiTab" role="tablist">
                        <li class="nav-item">
                            <a class="nav-link active font-weight-bold" id="tab-info-link" data-toggle="tab" href="#tab-info" role="tab">
                                <i class="fas fa-info-circle mr-1"></i> 1. Informasi Ujian
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link font-weight-bold" id="tab-soal-link" data-toggle="tab" href="#tab-soal" role="tab">
                                <i class="fas fa-list-ol mr-1"></i> 2. Soal & Kunci Jawaban
                                <span class="badge badge-primary ml-1"><?php echo count($soal_list); ?></span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link font-weight-bold text-success" id="tab-import-link" data-toggle="tab" href="#tab-import" role="tab">
                                <i class="fas fa-file-word mr-1"></i> 3. Import Word / Excel
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link font-weight-bold" id="tab-ljk-link" data-toggle="tab" href="#tab-ljk" role="tab">
                                <i class="fas fa-print mr-1"></i> 4. Lembar Jawaban (LJK)
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link font-weight-bold text-warning" id="tab-scan-link" data-toggle="tab" href="#tab-scan" role="tab">
                                <i class="fas fa-camera mr-1"></i> 5. Pemindaian (Scan)
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link font-weight-bold" id="tab-hasil-link" data-toggle="tab" href="#tab-hasil" role="tab">
                                <i class="fas fa-user-check mr-1"></i> 6. Hasil Koreksi
                                <span class="badge badge-success ml-1"><?php echo $total_peserta; ?></span>
                            </a>
                        </li>
                        <li class="nav-item">
                            <a class="nav-link font-weight-bold text-info" id="tab-rekap-link" data-toggle="tab" href="#tab-rekap" role="tab">
                                <i class="fas fa-chart-bar mr-1"></i> 7. Rekap & Analisis
                            </a>
                        </li>
                    </ul>
                </div>
                <div class="card-body">
                    <div class="tab-content" id="koreksiTabContent">

                        <!-- =================================================== -->
                        <!-- TAB 1: INFORMASI UJIAN -->
                        <!-- =================================================== -->
                        <div class="tab-pane fade show active" id="tab-info" role="tabpanel">
                            <div class="row">
                                <div class="col-md-6 col-12">
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-striped">
                                            <tbody>
                                                <tr><th width="35%">Nama Ujian</th><td><b><?php echo htmlspecialchars($sesi['judul']); ?></b></td></tr>
                                                <tr><th>Mata Pelajaran</th><td><?php echo htmlspecialchars($sesi['nama_mapel'] ?: 'Semua Mapel'); ?></td></tr>
                                                <tr><th>Kelas</th><td><?php echo htmlspecialchars($sesi['nama_kelas'] ?: 'Semua Kelas'); ?></td></tr>
                                                <tr><th>Guru Pengampu</th><td><?php echo htmlspecialchars($sesi['nama_guru'] ?: '-'); ?></td></tr>
                                                <tr><th>Tahun & Semester</th><td><?php echo htmlspecialchars($sesi['tahun_ajaran'] ?: '-'); ?> / <?php echo htmlspecialchars($sesi['semester'] ?: '-'); ?></td></tr>
                                                <tr><th>Jenis Penilaian</th><td><span class="badge badge-info"><?php echo htmlspecialchars($sesi['jenis_asesmen']); ?></span></td></tr>
                                                <tr><th>Tanggal Ujian</th><td><?php echo htmlspecialchars($sesi['tanggal_ujian'] ?: '-'); ?></td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                                <div class="col-md-6 col-12">
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-striped">
                                            <tbody>
                                                <tr><th width="35%">Jumlah Butir Soal</th><td><b><?php echo count($soal_list) ?: (int)$sesi['jumlah_soal']; ?> Butir</b></td></tr>
                                                <tr><th>Skala Nilai</th><td><?php echo (int)$sesi['skala_nilai']; ?></td></tr>
                                                <tr><th>Standar KKM</th><td><span class="badge badge-dark"><?php echo (int)$sesi['kkm']; ?></span></td></tr>
                                                <tr><th>Bobot Benar / Salah / Kosong</th><td>+<?php echo (float)$sesi['bobot_benar']; ?> / <?php echo (float)$sesi['bobot_salah']; ?> / <?php echo (float)$sesi['bobot_kosong']; ?></td></tr>
                                                <tr><th>Status Ujian</th><td><span class="badge badge-success"><?php echo htmlspecialchars($sesi['status'] ?: 'Kunci Tersimpan'); ?></span></td></tr>
                                                <tr><th>Keterangan</th><td><?php echo nl2br(htmlspecialchars($sesi['keterangan'] ?: '-')); ?></td></tr>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                            <div class="d-flex justify-content-end mt-3">
                                <button type="button" class="btn btn-outline-danger font-weight-bold mr-2" onclick="hapusSesi(<?php echo $id_sesi; ?>, '<?php echo addslashes($sesi['judul']); ?>')">
                                    <i class="fas fa-trash-alt mr-1"></i> Hapus Ujian Ini
                                </button>
                                <button type="button" class="btn btn-primary font-weight-bold" onclick="editPengaturanSesi(<?php echo $id_sesi; ?>)">
                                    <i class="fas fa-edit mr-1"></i> Edit Pengaturan Ujian
                                </button>
                            </div>
                        </div>

                        <!-- =================================================== -->
                        <!-- TAB 2: SOAL & KUNCI JAWABAN -->
                        <!-- =================================================== -->
                        <div class="tab-pane fade" id="tab-soal" role="tabpanel">
                            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                                <div>
                                    <h6 class="font-weight-bold text-dark mb-0">Daftar Butir Soal, Kunci Jawaban & Bobot</h6>
                                    <small class="text-muted">Mendukung kombinasi Pilihan Ganda, PG Kompleks, Menjodohkan, Isian Singkat, dan Essay.</small>
                                </div>
                                <div class="mt-2 mt-md-0">
                                    <button type="button" class="btn btn-sm btn-outline-success mr-1" onclick="$('#tab-import-link').tab('show')">
                                        <i class="fas fa-file-word mr-1"></i> Import Word / Excel
                                    </button>
                                    <button type="button" class="btn btn-sm btn-primary" onclick="tambahBarisSoal()">
                                        <i class="fas fa-plus mr-1"></i> Tambah Soal
                                    </button>
                                </div>
                            </div>

                            <form id="formSimpanSoal" onsubmit="submitFormSoal(event)">
                                <div class="table-responsive">
                                    <table class="table table-bordered table-hover text-center" id="tableSoalKunci">
                                        <thead class="thead-light">
                                            <tr>
                                                <th width="4%">No</th>
                                                <th width="15%">Jenis Soal</th>
                                                <th width="20%">Kunci Jawaban</th>
                                                <th width="20%">Alternatif / Pasangan</th>
                                                <th width="10%">Bobot</th>
                                                <th width="10%">Skor Maks</th>
                                                <th width="15%">Rubrik / Catatan</th>
                                                <th width="6%">Aksi</th>
                                            </tr>
                                        </thead>
                                        <tbody id="tbodySoal">
                                            <?php if (empty($soal_list)): ?>
                                                <tr id="emptySoalRow"><td colspan="8" class="text-muted py-3">Belum ada butir soal. Klik "Tambah Soal" atau gunakan "Import Word".</td></tr>
                                            <?php else: ?>
                                                <?php foreach ($soal_list as $idx => $s): ?>
                                                    <tr data-idx="<?php echo $idx; ?>">
                                                        <td><input type="number" class="form-control form-control-sm text-center s-no" value="<?php echo $s['nomor_soal']; ?>" style="width:50px;"></td>
                                                        <td>
                                                            <select class="form-control form-control-sm s-jenis">
                                                                <option value="pg" <?php echo $s['jenis_soal'] === 'pg' ? 'selected' : ''; ?>>Pilihan Ganda (PG)</option>
                                                                <option value="pg_kompleks" <?php echo $s['jenis_soal'] === 'pg_kompleks' ? 'selected' : ''; ?>>PG Kompleks</option>
                                                                <option value="menjodohkan" <?php echo $s['jenis_soal'] === 'menjodohkan' ? 'selected' : ''; ?>>Menjodohkan</option>
                                                                <option value="isian" <?php echo $s['jenis_soal'] === 'isian' ? 'selected' : ''; ?>>Isian Singkat</option>
                                                                <option value="essay" <?php echo $s['jenis_soal'] === 'essay' ? 'selected' : ''; ?>>Essay / Uraian</option>
                                                                <option value="benar_salah" <?php echo $s['jenis_soal'] === 'benar_salah' ? 'selected' : ''; ?>>Benar / Salah</option>
                                                            </select>
                                                        </td>
                                                        <td><input type="text" class="form-control form-control-sm font-weight-bold s-kunci" value="<?php echo htmlspecialchars($s['kunci_jawaban']); ?>" placeholder="Kunci..."></td>
                                                        <td><input type="text" class="form-control form-control-sm s-alt" value="<?php echo htmlspecialchars($s['alternatif_jawaban'] ?: ''); ?>" placeholder="Alternatif / Pasangan..."></td>
                                                        <td><input type="number" step="any" class="form-control form-control-sm text-center s-bobot" value="<?php echo (float)$s['bobot']; ?>"></td>
                                                        <td><input type="number" step="any" class="form-control form-control-sm text-center s-skormaks" value="<?php echo (float)$s['skor_maks']; ?>"></td>
                                                        <td><input type="text" class="form-control form-control-sm s-rubrik" value="<?php echo htmlspecialchars($s['rubrik'] ?: ''); ?>" placeholder="Rubrik / Catatan..."></td>
                                                        <td>
                                                            <button type="button" class="btn btn-sm btn-outline-danger" onclick="$(this).closest('tr').remove()"><i class="fas fa-trash"></i></button>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mt-3">
                                    <button type="button" class="btn btn-outline-secondary" onclick="tambahBarisSoal()">
                                        <i class="fas fa-plus mr-1"></i> Tambah Baris Soal
                                    </button>
                                    <button type="submit" class="btn btn-primary font-weight-bold px-4" id="btnSimpanSoal">
                                        <i class="fas fa-save mr-1"></i> Simpan Seluruh Kunci Soal
                                    </button>
                                </div>
                            </form>
                        </div>

                        <!-- =================================================== -->
                        <!-- TAB 3: IMPORT WORD, EXCEL & PDF -->
                        <!-- =================================================== -->
                        <div class="tab-pane fade" id="tab-import" role="tabpanel">
                            <div class="row">
                                <div class="col-md-4 col-12 mb-3">
                                    <div class="card border border-success h-100">
                                        <div class="card-header bg-success text-white font-weight-bold">
                                            <i class="fas fa-file-word mr-2"></i> Microsoft Word (.docx)
                                        </div>
                                        <div class="card-body">
                                            <p class="small text-muted mb-3">
                                                Ekstrak kunci jawaban dari dokumen Word berbasis teks daftar nomor maupun format tabel dengan berbagai tipe soal (PG, Kompleks, Menjodohkan, Isian, Essay).
                                            </p>
                                            <form id="formImportTabWord" onsubmit="uploadWordTab(event)">
                                                <div class="form-group">
                                                    <label class="font-weight-bold small text-dark">Pilih File .docx</label>
                                                    <input type="file" name="file_word" id="file_word_tab" class="form-control-file border p-2 rounded" accept=".docx" required>
                                                </div>
                                                <div class="d-flex justify-content-between align-items-center">
                                                    <a href="ajax_koreksi_soal.php?action=download_template_word" class="btn btn-sm btn-outline-success font-weight-bold">
                                                        <i class="fas fa-download mr-1"></i> Template Word
                                                    </a>
                                                    <button type="submit" class="btn btn-success font-weight-bold" id="btnUploadWordTab">
                                                        <i class="fas fa-upload mr-1"></i> Upload
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-4 col-12 mb-3">
                                    <div class="card border border-info h-100">
                                        <div class="card-header bg-info text-white font-weight-bold">
                                            <i class="fas fa-file-excel mr-2"></i> Microsoft Excel (.xlsx / .csv)
                                        </div>
                                        <div class="card-body">
                                            <p class="small text-muted mb-3">
                                                Upload berkas tabel Excel yang memuat kolom Nomor, Jenis Soal, Kunci Jawaban, Alternatif, Bobot, dan Rubrik.
                                            </p>
                                            <form id="formImportTabExcel" onsubmit="uploadExcelTab(event)">
                                                <div class="form-group">
                                                    <label class="font-weight-bold small text-dark">Pilih File .xlsx / .csv</label>
                                                    <input type="file" name="file_excel" id="file_excel_tab" class="form-control-file border p-2 rounded" accept=".xlsx,.csv" required>
                                                </div>
                                                <div class="d-flex justify-content-between align-items-center">
                                                    <a href="ajax_koreksi_soal.php?action=download_template_excel" class="btn btn-sm btn-outline-info font-weight-bold">
                                                        <i class="fas fa-download mr-1"></i> Template Excel
                                                    </a>
                                                    <button type="submit" class="btn btn-info font-weight-bold" id="btnUploadExcelTab">
                                                        <i class="fas fa-upload mr-1"></i> Upload
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-4 col-12 mb-3">
                                    <div class="card border border-danger h-100">
                                        <div class="card-header bg-danger text-white font-weight-bold">
                                            <i class="fas fa-file-pdf mr-2"></i> Dokumen PDF (.pdf)
                                        </div>
                                        <div class="card-body">
                                            <p class="small text-muted mb-3">
                                                Upload dokumen naskah kunci jawaban berformat PDF berbasis teks untuk diekstrak otomatis menjadi butir soal.
                                            </p>
                                            <form id="formImportTabPdf" onsubmit="uploadPdfTab(event)">
                                                <div class="form-group">
                                                    <label class="font-weight-bold small text-dark">Pilih File .pdf</label>
                                                    <input type="file" name="file_pdf" id="file_pdf_tab" class="form-control-file border p-2 rounded" accept=".pdf,application/pdf" required>
                                                </div>
                                                <div class="d-flex justify-content-end align-items-center">
                                                    <button type="submit" class="btn btn-danger font-weight-bold" id="btnUploadPdfTab">
                                                        <i class="fas fa-upload mr-1"></i> Upload & Tinjau Kunci
                                                    </button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- =================================================== -->
                        <!-- TAB 4: LEMBAR JAWABAN (LJK) -->
                        <!-- =================================================== -->
                        <div class="tab-pane fade" id="tab-ljk" role="tabpanel">
                            <div class="row align-items-center">
                                <div class="col-md-6 col-12 mb-3">
                                    <div class="card border shadow-sm">
                                        <div class="card-header bg-light font-weight-bold text-dark">
                                            <i class="fas fa-qrcode mr-2 text-primary"></i> Lembar Jawaban Komputer Ber-QR Code
                                        </div>
                                        <div class="card-body">
                                            <p class="text-muted small">
                                                Lembar jawaban SIMAD dirancang presisi dengan 4 corner fiducial marker untuk koreksi perspektif otomatis, serta QR Code unik untuk identifikasi siswa instan saat scan.
                                            </p>
                                            <ul class="small text-muted pl-3">
                                                <li>Format standar A4 Portrait.</li>
                                                <li>Mendukung pilihan bubble A - E dan nomor soal otomatis.</li>
                                                <li>Dapat dicetak blanko (tanpa nama) atau dicetak massal seluruh siswa kelas dengan identitas tercetak.</li>
                                            </ul>
                                            <div class="mt-4">
                                                <a href="cetak_ljk.php?id_sesi=<?php echo $id_sesi; ?>&mode=kelas" target="_blank" class="btn btn-primary font-weight-bold mr-2 mb-2">
                                                    <i class="fas fa-users mr-1"></i> Cetak LJK Seluruh Siswa Kelas (Massal)
                                                </a>
                                                <a href="cetak_ljk.php?id_sesi=<?php echo $id_sesi; ?>&mode=blanko" target="_blank" class="btn btn-outline-info font-weight-bold mb-2">
                                                    <i class="fas fa-file-alt mr-1"></i> Cetak LJK Lembar Blanko
                                                </a>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-6 col-12 mb-3 text-center">
                                    <div class="border p-3 rounded bg-light d-inline-block shadow-sm">
                                        <img src="../assets/img/icon_ljk_preview.png" onerror="this.src='https://placehold.co/300x420?text=Preview+LJK+A4+SIMAD'" style="max-height: 380px; width: auto; border: 1px solid #ccc; border-radius: 4px;" alt="LJK Preview">
                                        <div class="small text-muted mt-2 font-weight-bold">Contoh Desain LJK A4 Otomatis SIMAD</div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- =================================================== -->
                        <!-- TAB 5: PEMINDAIAN (SCAN) -->
                        <!-- =================================================== -->
                        <div class="tab-pane fade" id="tab-scan" role="tabpanel">
                            <div class="row">
                                <div class="col-md-4 col-12 mb-3">
                                    <div class="card border border-warning h-100 text-center">
                                        <div class="card-body py-4">
                                            <div class="mb-3 text-warning"><i class="fas fa-camera fa-3x"></i></div>
                                            <h5 class="font-weight-bold text-dark">Kamera HP & Webcam</h5>
                                            <p class="small text-muted">Buka pemindai browser kamera belakang HP atau webcam laptop dengan auto-guide overlay.</p>
                                            <a href="scan_koreksi.php?id_sesi=<?php echo $id_sesi; ?>" class="btn btn-warning font-weight-bold px-4">
                                                <i class="fas fa-video mr-1"></i> Buka Kamera Scan
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-4 col-12 mb-3">
                                    <div class="card border border-primary h-100 text-center">
                                        <div class="card-body py-4">
                                            <div class="mb-3 text-primary"><i class="fas fa-image fa-3x"></i></div>
                                            <h5 class="font-weight-bold text-dark">Upload Gambar Scan</h5>
                                            <p class="small text-muted">Upload berkas foto lembar jawaban siswa dalam format JPG, JPEG, PNG, atau WEBP.</p>
                                            <a href="scan_koreksi.php?id_sesi=<?php echo $id_sesi; ?>&mode=upload" class="btn btn-primary font-weight-bold px-4">
                                                <i class="fas fa-upload mr-1"></i> Upload Foto Lembar
                                            </a>
                                        </div>
                                    </div>
                                </div>
                                <div class="col-md-4 col-12 mb-3">
                                    <div class="card border border-success h-100 text-center">
                                        <div class="card-body py-4">
                                            <div class="mb-3 text-success"><i class="fas fa-file-pdf fa-3x"></i></div>
                                            <h5 class="font-weight-bold text-dark">Scan Scanner / PDF Batch</h5>
                                            <p class="small text-muted">Proses massal 1 file PDF hasil scanner printer yang berisi banyak lembar jawaban siswa.</p>
                                            <a href="scan_koreksi.php?id_sesi=<?php echo $id_sesi; ?>&mode=batch" class="btn btn-success font-weight-bold px-4">
                                                <i class="fas fa-copy mr-1"></i> Upload PDF Scanner
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- =================================================== -->
                        <!-- TAB 6: HASIL KOREKSI SISWA -->
                        <!-- =================================================== -->
                        <div class="tab-pane fade" id="tab-hasil" role="tabpanel">
                            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
                                <div>
                                    <h6 class="font-weight-bold text-dark mb-0">Hasil Pemindaian & Verifikasi Nilai Siswa</h6>
                                    <small class="text-muted">Total: <?php echo $total_peserta; ?> Siswa terperiksa | KKM: <?php echo (int)$sesi['kkm']; ?></small>
                                </div>
                                <div>
                                    <button type="button" class="btn btn-sm btn-success font-weight-bold" onclick="syncRekap(<?php echo $id_sesi; ?>)">
                                        <i class="fas fa-sync mr-1"></i> Sinkronkan Nilai ke SIMAD
                                    </button>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-striped table-hover mb-0 text-center">
                                    <thead class="thead-light">
                                        <tr>
                                            <th width="4%">No</th>
                                            <th class="text-left">Nama Siswa</th>
                                            <th>NISN / No</th>
                                            <th>Benar</th>
                                            <th>Salah</th>
                                            <th>Kosong</th>
                                            <th>Nilai Akhir</th>
                                            <th>Status</th>
                                            <th width="15%">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($hasil_list)): ?>
                                            <tr>
                                                <td colspan="9" class="text-center py-4 text-muted">
                                                    <i class="fas fa-folder-open fa-2x mb-2 text-secondary d-block"></i>
                                                    Belum ada lembar siswa yang dipindai. Buka tab <b>"Pemindaian (Scan)"</b> untuk mulai memindai.
                                                </td>
                                            </tr>
                                        <?php else: ?>
                                            <?php $no = 1; foreach ($hasil_list as $h): ?>
                                                <tr>
                                                    <td><?php echo $no++; ?></td>
                                                    <td class="text-left font-weight-bold text-dark">
                                                        <?php echo htmlspecialchars($h['siswa_db_nama'] ?: $h['nama_peserta'] ?: 'Siswa #' . $h['id_hasil']); ?>
                                                    </td>
                                                    <td><?php echo htmlspecialchars($h['nisn'] ?: $h['nomor_peserta'] ?: '-'); ?></td>
                                                    <td><span class="badge badge-success"><?php echo (int)$h['total_benar']; ?></span></td>
                                                    <td><span class="badge badge-danger"><?php echo (int)$h['total_salah']; ?></span></td>
                                                    <td><span class="badge badge-secondary"><?php echo (int)$h['total_kosong']; ?></span></td>
                                                    <td>
                                                        <h6 class="mb-0 font-weight-bold <?php echo (float)$h['nilai_akhir'] >= (float)$sesi['kkm'] ? 'text-success' : 'text-danger'; ?>">
                                                            <?php echo round((float)$h['nilai_akhir'], 1); ?>
                                                        </h6>
                                                    </td>
                                                    <td>
                                                        <?php if ($h['status_koreksi'] === 'Perlu Cek'): ?>
                                                            <span class="badge badge-warning"><i class="fas fa-exclamation-triangle mr-1"></i>Perlu Cek</span>
                                                        <?php else: ?>
                                                            <span class="badge badge-success"><i class="fas fa-check-circle mr-1"></i>Tervalidasi</span>
                                                        <?php endif; ?>
                                                    </td>
                                                    <td>
                                                        <button type="button" class="btn btn-sm btn-info" onclick="bukaModalVerifikasi(<?php echo $h['id_hasil']; ?>)" title="Verifikasi & Edit Jawaban">
                                                            <i class="fas fa-search-plus"></i> Verifikasi
                                                        </button>
                                                        <button type="button" class="btn btn-sm btn-outline-danger" onclick="hapusHasil(<?php echo $h['id_hasil']; ?>, '<?php echo addslashes($h['nama_peserta'] ?: 'Siswa'); ?>')">
                                                            <i class="fas fa-trash"></i>
                                                        </button>
                                                    </td>
                                                </tr>
                                            <?php endforeach; ?>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- =================================================== -->
                        <!-- TAB 7: REKAP & ANALISIS BUTIR SOAL -->
                        <!-- =================================================== -->
                        <div class="tab-pane fade" id="tab-rekap" role="tabpanel">
                            <div class="row mb-4">
                                <div class="col-md-3 col-6 mb-2">
                                    <div class="card bg-light border text-center p-3 mb-0">
                                        <div class="text-muted small">Rata-rata Kelas</div>
                                        <h3 class="font-weight-bold mb-0 text-primary"><?php echo $rata_rata; ?></h3>
                                    </div>
                                </div>
                                <div class="col-md-3 col-6 mb-2">
                                    <div class="card bg-light border text-center p-3 mb-0">
                                        <div class="text-muted small">Nilai Tertinggi</div>
                                        <h3 class="font-weight-bold mb-0 text-success"><?php echo $nilai_maks; ?></h3>
                                    </div>
                                </div>
                                <div class="col-md-3 col-6 mb-2">
                                    <div class="card bg-light border text-center p-3 mb-0">
                                        <div class="text-muted small">Nilai Terendah</div>
                                        <h3 class="font-weight-bold mb-0 text-danger"><?php echo $nilai_min; ?></h3>
                                    </div>
                                </div>
                                <div class="col-md-3 col-6 mb-2">
                                    <div class="card bg-light border text-center p-3 mb-0">
                                        <div class="text-muted small">Ketuntasan (&ge; <?php echo (int)$sesi['kkm']; ?>)</div>
                                        <h3 class="font-weight-bold mb-0 text-info"><?php echo $persen_lulus; ?>%</h3>
                                    </div>
                                </div>
                            </div>

                            <div class="d-flex justify-content-between align-items-center mb-3">
                                <h6 class="font-weight-bold text-dark mb-0"><i class="fas fa-chart-pie mr-1 text-primary"></i> Analisis Butir Soal Aktual</h6>
                                <div>
                                    <button type="button" class="btn btn-sm btn-outline-success font-weight-bold mr-1" onclick="window.print()">
                                        <i class="fas fa-print mr-1"></i> Cetak Analisis
                                    </button>
                                </div>
                            </div>

                            <div class="table-responsive">
                                <table class="table table-bordered table-sm text-center mb-0">
                                    <thead class="thead-light">
                                        <tr>
                                            <th width="5%">No</th>
                                            <th width="12%">Jenis Soal</th>
                                            <th width="15%">Kunci</th>
                                            <th width="10%">Bobot</th>
                                            <th width="12%">Menjawab Benar</th>
                                            <th width="12%">Persen Benar</th>
                                            <th width="15%">Tingkat Kesukaran</th>
                                            <th width="15%">Daya Pembeda</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($analisis_data['items'])): ?>
                                            <tr><td colspan="8" class="text-muted py-3">Belum ada data butir soal.</td></tr>
                                        <?php else: ?>
                                            <?php foreach ($analisis_data['items'] as $item): ?>
                                                <tr>
                                                    <td><b><?php echo $item['nomor']; ?></b></td>
                                                    <td><span class="badge badge-light border"><?php echo strtoupper($item['jenis']); ?></span></td>
                                                    <td class="font-weight-bold"><?php echo htmlspecialchars($item['kunci']); ?></td>
                                                    <td><?php echo (float)$item['bobot']; ?></td>
                                                    <td><span class="text-success font-weight-bold"><?php echo $item['peserta_benar']; ?></span> / <?php echo $item['total_siswa']; ?></td>
                                                    <td><b><?php echo $item['persen_benar']; ?>%</b></td>
                                                    <td>
                                                        <?php
                                                        $bColor = 'secondary';
                                                        if ($item['tingkat_kesukaran'] === 'Mudah') $bColor = 'success';
                                                        elseif ($item['tingkat_kesukaran'] === 'Sedang') $bColor = 'primary';
                                                        elseif ($item['tingkat_kesukaran'] === 'Sukar') $bColor = 'danger';
                                                        ?>
                                                        <span class="badge badge-<?php echo $bColor; ?>"><?php echo $item['tingkat_kesukaran']; ?></span>
                                                    </td>
                                                    <td>
                                                        <span class="font-weight-bold"><?php echo $item['daya_pembeda']; ?></span>
                                                        <div class="small text-muted"><?php echo $item['status_dp'] ?? ''; ?></div>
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
            </div>

        </div>
    </section>
</div>

<!-- ========================================================================= -->
<!-- MODAL: VERIFIKASI & KOREKSI JAWABAN SISWA -->
<!-- ========================================================================= -->
<div class="modal fade" id="modalVerifikasi" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl" role="document">
        <div class="modal-content">
            <form id="formVerifikasi" onsubmit="submitVerifikasi(event)">
                <input type="hidden" name="action" value="update_hasil_manual">
                <input type="hidden" name="id_hasil" id="v_id_hasil" value="0">
                <div class="modal-header bg-info text-white">
                    <h5 class="modal-title font-weight-bold"><i class="fas fa-check-double mr-2"></i>Verifikasi & Koreksi Lembar Jawaban Siswa</h5>
                    <button type="button" class="close text-white" data-dismiss="modal">&times;</button>
                </div>
                <div class="modal-body">
                    <div class="row">
                        <!-- Kolom Kiri: Info Siswa & Foto Scan -->
                        <div class="col-md-5 col-12 mb-3">
                            <div class="card border mb-3">
                                <div class="card-body p-3">
                                    <div class="form-group mb-2">
                                        <label class="font-weight-bold small text-dark">Nama Siswa</label>
                                        <select name="id_siswa" id="v_id_siswa" class="form-control form-control-sm">
                                            <option value="">-- Bukan Siswa Terdaftar / Siswa Baru --</option>
                                            <?php foreach ($kelas_siswa as $ks): ?>
                                                <option value="<?php echo $ks['id_siswa']; ?>"><?php echo htmlspecialchars($ks['nama_siswa']); ?> (<?php echo htmlspecialchars($ks['nisn'] ?: '-'); ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="row">
                                        <div class="col-6 mb-2">
                                            <label class="font-weight-bold small text-dark">Nama di Lembar</label>
                                            <input type="text" name="nama_peserta" id="v_nama_peserta" class="form-control form-control-sm">
                                        </div>
                                        <div class="col-6 mb-2">
                                            <label class="font-weight-bold small text-dark">NISN / No Peserta</label>
                                            <input type="text" name="nomor_peserta" id="v_nomor_peserta" class="form-control form-control-sm">
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="card border">
                                <div class="card-header bg-light py-2 font-weight-bold text-dark small">
                                    <i class="fas fa-image mr-1"></i> Foto Lembar Scan Asli
                                </div>
                                <div class="card-body p-2 text-center" style="max-height: 480px; overflow-y: auto;">
                                    <img id="v_scan_img" src="" alt="Scan Lembar" class="img-fluid border rounded" style="max-width: 100%;">
                                    <p id="v_no_img" class="text-muted small py-4" style="display:none;">Tidak ada gambar scan yang tersimpan.</p>
                                </div>
                            </div>
                        </div>

                        <!-- Kolom Kanan: Rincian Butir Jawaban & Skor -->
                        <div class="col-md-7 col-12">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <h6 class="font-weight-bold text-dark mb-0">Rincian Koreksi Per Butir Soal</h6>
                                <div>
                                    <span class="badge badge-success mr-1">Hijau: Benar</span>
                                    <span class="badge badge-danger mr-1">Merah: Salah</span>
                                    <span class="badge badge-secondary mr-1">Abu: Kosong</span>
                                </div>
                            </div>
                            <div class="table-responsive" style="max-height: 520px; overflow-y: auto;">
                                <table class="table table-bordered table-sm text-center mb-0" id="tableVerifikasiItems">
                                    <thead class="thead-light">
                                        <tr>
                                            <th width="6%">No</th>
                                            <th width="14%">Jenis</th>
                                            <th width="18%">Kunci</th>
                                            <th width="20%">Jawaban Siswa</th>
                                            <th width="14%">Status</th>
                                            <th width="14%">Skor</th>
                                            <th width="14%">Skor Maks</th>
                                        </tr>
                                    </thead>
                                    <tbody id="tbodyVerifikasi">
                                        <!-- Diisi via AJAX get_hasil_detail -->
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="modal-footer bg-light">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Tutup</button>
                    <button type="submit" class="btn btn-primary font-weight-bold" id="btnSubmitVerif">
                        <i class="fas fa-save mr-1"></i> Simpan Verifikasi & Hitung Ulang
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
// Tambah Baris Soal Manual di Tab 2
function tambahBarisSoal() {
    $('#emptySoalRow').remove();
    var currentCount = $('#tbodySoal tr').length;
    var newNo = currentCount + 1;

    var rowHtml = `
        <tr>
            <td><input type="number" class="form-control form-control-sm text-center s-no" value="${newNo}" style="width:50px;"></td>
            <td>
                <select class="form-control form-control-sm s-jenis">
                    <option value="pg" selected>Pilihan Ganda (PG)</option>
                    <option value="pg_kompleks">PG Kompleks</option>
                    <option value="menjodohkan">Menjodohkan</option>
                    <option value="isian">Isian Singkat</option>
                    <option value="essay">Essay / Uraian</option>
                    <option value="benar_salah">Benar / Salah</option>
                </select>
            </td>
            <td><input type="text" class="form-control form-control-sm font-weight-bold s-kunci" value="A" placeholder="Kunci..."></td>
            <td><input type="text" class="form-control form-control-sm s-alt" value="" placeholder="Alternatif / Pasangan..."></td>
            <td><input type="number" step="any" class="form-control form-control-sm text-center s-bobot" value="1"></td>
            <td><input type="number" step="any" class="form-control form-control-sm text-center s-skormaks" value="1"></td>
            <td><input type="text" class="form-control form-control-sm s-rubrik" value="" placeholder="Rubrik / Catatan..."></td>
            <td>
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="$(this).closest('tr').remove()"><i class="fas fa-trash"></i></button>
            </td>
        </tr>
    `;
    $('#tbodySoal').append(rowHtml);
}

// Submit Kunci Soal Tab 2
function submitFormSoal(e) {
    e.preventDefault();
    var items = [];
    $('#tbodySoal tr').each(function() {
        var row = $(this);
        var no = parseInt(row.find('.s-no').val()) || 0;
        var jenis = row.find('.s-jenis').val();
        var kunci = row.find('.s-kunci').val().trim();
        var alt = row.find('.s-alt').val().trim();
        var bobot = parseFloat(row.find('.s-bobot').val()) || 1.0;
        var skorMaks = parseFloat(row.find('.s-skormaks').val()) || bobot;
        var rubrik = row.find('.s-rubrik').val().trim();

        if (no > 0) {
            items.push({
                nomor_soal: no,
                jenis_soal: jenis,
                kunci_jawaban: kunci,
                alternatif_jawaban: alt,
                bobot: bobot,
                skor_maks: skorMaks,
                metode_koreksi: (jenis === 'essay' ? 'manual' : (jenis === 'isian' ? 'semi_otomatis' : 'omr')),
                metode_penilaian: (jenis === 'pg_kompleks' || jenis === 'menjodohkan' ? 'parsial' : 'penuh'),
                rubrik: rubrik
            });
        }
    });

    if (!items.length) {
        Swal.fire('Peringatan', 'Tidak ada butir soal yang diisi.', 'warning');
        return;
    }

    $('#btnSimpanSoal').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan...');

    $.post('ajax_koreksi_soal.php', {
        action: 'save_soal_kunci',
        id_sesi: <?php echo $id_sesi; ?>,
        items: JSON.stringify(items)
    }, function(res) {
        $('#btnSimpanSoal').prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Simpan Seluruh Kunci Soal');
        if (res.success) {
            Swal.fire('Berhasil!', res.message, 'success').then(() => location.reload());
        } else {
            Swal.fire('Gagal', res.message, 'error');
        }
    }, 'json').fail(function() {
        $('#btnSimpanSoal').prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Simpan Seluruh Kunci Soal');
        Swal.fire('Error', 'Gagal menghubungi server.', 'error');
    });
}

// Upload Word di Tab 3
function uploadWordTab(e) {
    e.preventDefault();
    var fileInput = document.getElementById('file_word_tab');
    if (!fileInput.files.length) return;

    var formData = new FormData();
    formData.append('action', 'import_word');
    formData.append('file_word', fileInput.files[0]);

    $('#btnUploadWordTab').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Membaca...');

    $.ajax({
        url: 'ajax_koreksi_soal.php',
        type: 'POST',
        data: formData,
        contentType: false,
        processData: false,
        dataType: 'json',
        success: function(res) {
            $('#btnUploadWordTab').prop('disabled', false).html('<i class="fas fa-upload mr-1"></i> Upload & Tinjau Kunci');
            if (res.success) {
                // Populate ke Tab 2
                populateItemsToTableSoal(res.data);
                $('#tab-soal-link').tab('show');
                Swal.fire('Berhasil Membaca Word', res.message + ' Silakan periksa kunci lalu klik Simpan.', 'success');
            } else {
                Swal.fire('Gagal', res.message, 'error');
            }
        },
        error: function() {
            $('#btnUploadWordTab').prop('disabled', false).html('<i class="fas fa-upload mr-1"></i> Upload & Tinjau Kunci');
            Swal.fire('Error', 'Gagal memproses berkas Word.', 'error');
        }
    });
}

// Upload Excel di Tab 3
function uploadExcelTab(e) {
    e.preventDefault();
    var fileInput = document.getElementById('file_excel_tab');
    if (!fileInput.files.length) return;

    var formData = new FormData();
    formData.append('action', 'import_excel');
    formData.append('file_excel', fileInput.files[0]);

    $('#btnUploadExcelTab').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Membaca...');

    $.ajax({
        url: 'ajax_koreksi_soal.php',
        type: 'POST',
        data: formData,
        contentType: false,
        processData: false,
        dataType: 'json',
        success: function(res) {
            $('#btnUploadExcelTab').prop('disabled', false).html('<i class="fas fa-upload mr-1"></i> Upload & Tinjau Kunci');
            if (res.success) {
                populateItemsToTableSoal(res.data);
                $('#tab-soal-link').tab('show');
                Swal.fire('Berhasil Membaca Excel', res.message + ' Silakan periksa kunci lalu klik Simpan.', 'success');
            } else {
                Swal.fire('Gagal', res.message, 'error');
            }
        },
        error: function() {
            $('#btnUploadExcelTab').prop('disabled', false).html('<i class="fas fa-upload mr-1"></i> Upload & Tinjau Kunci');
            Swal.fire('Error', 'Gagal memproses berkas Excel.', 'error');
        }
    });
}

// Upload PDF di Tab 3
async function uploadPdfTab(e) {
    e.preventDefault();
    var fileInput = document.getElementById('file_pdf_tab');
    if (!fileInput.files.length) return;

    var file = fileInput.files[0];
    var formData = new FormData();
    formData.append('action', 'import_pdf');
    formData.append('file_pdf', file);

    $('#btnUploadPdfTab').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Membaca...');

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
            console.warn('Fallback PDF backend', err);
        }
    }

    $.ajax({
        url: 'ajax_koreksi_soal.php',
        type: 'POST',
        data: formData,
        contentType: false,
        processData: false,
        dataType: 'json',
        success: function(res) {
            $('#btnUploadPdfTab').prop('disabled', false).html('<i class="fas fa-upload mr-1"></i> Upload & Tinjau Kunci');
            if (res.success) {
                populateItemsToTableSoal(res.data);
                $('#tab-soal-link').tab('show');
                Swal.fire('Berhasil Membaca PDF', res.message + ' Silakan periksa kunci lalu klik Simpan.', 'success');
            } else {
                Swal.fire('Gagal', res.message, 'error');
            }
        },
        error: function() {
            $('#btnUploadPdfTab').prop('disabled', false).html('<i class="fas fa-upload mr-1"></i> Upload & Tinjau Kunci');
            Swal.fire('Error', 'Gagal memproses berkas PDF.', 'error');
        }
    });
}

function populateItemsToTableSoal(items) {
    var tbody = $('#tbodySoal');
    tbody.empty();
    items.forEach(function(s, idx) {
        var rowHtml = `
            <tr>
                <td><input type="number" class="form-control form-control-sm text-center s-no" value="${s.nomor_soal}" style="width:50px;"></td>
                <td>
                    <select class="form-control form-control-sm s-jenis">
                        <option value="pg" ${s.jenis_soal === 'pg' ? 'selected' : ''}>Pilihan Ganda (PG)</option>
                        <option value="pg_kompleks" ${s.jenis_soal === 'pg_kompleks' ? 'selected' : ''}>PG Kompleks</option>
                        <option value="menjodohkan" ${s.jenis_soal === 'menjodohkan' ? 'selected' : ''}>Menjodohkan</option>
                        <option value="isian" ${s.jenis_soal === 'isian' ? 'selected' : ''}>Isian Singkat</option>
                        <option value="essay" ${s.jenis_soal === 'essay' ? 'selected' : ''}>Essay / Uraian</option>
                        <option value="benar_salah" ${s.jenis_soal === 'benar_salah' ? 'selected' : ''}>Benar / Salah</option>
                    </select>
                </td>
                <td><input type="text" class="form-control form-control-sm font-weight-bold s-kunci" value="${s.kunci_jawaban || ''}" placeholder="Kunci..."></td>
                <td><input type="text" class="form-control form-control-sm s-alt" value="${s.alternatif_jawaban || ''}" placeholder="Alternatif / Pasangan..."></td>
                <td><input type="number" step="any" class="form-control form-control-sm text-center s-bobot" value="${s.bobot || 1}"></td>
                <td><input type="number" step="any" class="form-control form-control-sm text-center s-skormaks" value="${s.skor_maks || 1}"></td>
                <td><input type="text" class="form-control form-control-sm s-rubrik" value="${s.rubrik || ''}" placeholder="Rubrik / Catatan..."></td>
                <td>
                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="$(this).closest('tr').remove()"><i class="fas fa-trash"></i></button>
                </td>
            </tr>
        `;
        tbody.append(rowHtml);
    });
}

// Buka Modal Verifikasi
function bukaModalVerifikasi(id_hasil) {
    Swal.fire({title: 'Memuat data...', didOpen: () => Swal.showLoading()});
    $.get('ajax_koreksi_soal.php', {action: 'get_hasil_detail', id_hasil: id_hasil}, function(res) {
        Swal.close();
        if (res.success) {
            var h = res.data;
            var soals = res.soal;

            $('#v_id_hasil').val(h.id_hasil);
            $('#v_id_siswa').val(h.id_siswa || '');
            $('#v_nama_peserta').val(h.nama_peserta || '');
            $('#v_nomor_peserta').val(h.nomor_peserta || '');

            if (h.file_scan) {
                $('#v_scan_img').attr('src', '../uploads/koreksi_soal/' + h.file_scan).show();
                $('#v_no_img').hide();
            } else {
                $('#v_scan_img').hide();
                $('#v_no_img').show();
            }

            var tbody = $('#tbodyVerifikasi');
            tbody.empty();

            var detMap = h.detail_koreksi || {};
            var rawMap = h.jawaban_siswa || {};

            soals.forEach(function(s) {
                var no = s.nomor_soal;
                var det = detMap[no] || {};
                var status = det.status || 'kosong';
                var skor = det.skor !== undefined ? det.skor : 0;
                var skorMaks = s.skor_maks || s.bobot || 1;
                var studentAns = rawMap[no] !== undefined ? rawMap[no] : (det.jawaban_siswa || '');

                if (typeof studentAns === 'object') {
                    studentAns = JSON.stringify(studentAns);
                }

                var badgeClass = 'secondary';
                if (status === 'benar' || status === 'bonus') badgeClass = 'success';
                else if (status === 'salah' || status === 'ganda') badgeClass = 'danger';
                else if (status === 'parsial') badgeClass = 'warning';

                var rowHtml = `
                    <tr>
                        <td><b>${no}</b></td>
                        <td><span class="badge badge-light border">${s.jenis_soal.toUpperCase()}</span></td>
                        <td><span class="font-weight-bold">${s.kunci_jawaban}</span></td>
                        <td>
                            <input type="text" name="jawaban_siswa[${no}]" class="form-control form-control-sm text-center font-weight-bold" value="${studentAns}">
                        </td>
                        <td><span class="badge badge-${badgeClass}">${status.toUpperCase()}</span></td>
                        <td>
                            <input type="number" step="any" name="skor_manual[${no}]" class="form-control form-control-sm text-center font-weight-bold" value="${skor}">
                        </td>
                        <td>${skorMaks}</td>
                    </tr>
                `;
                tbody.append(rowHtml);
            });

            $('#modalVerifikasi').modal('show');
        } else {
            Swal.fire('Gagal', res.message, 'error');
        }
    }, 'json');
}

// Submit Verifikasi
function submitVerifikasi(e) {
    e.preventDefault();
    var formData = $('#formVerifikasi').serialize();
    $('#btnSubmitVerif').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Menyimpan...');

    $.post('ajax_koreksi_soal.php', formData, function(res) {
        $('#btnSubmitVerif').prop('disabled', false).html('<i class="fas fa-save mr-1"></i> Simpan Verifikasi & Hitung Ulang');
        if (res.success) {
            Swal.fire('Tersimpan!', res.message, 'success').then(() => location.reload());
        } else {
            Swal.fire('Gagal', res.message, 'error');
        }
    }, 'json');
}

// Hapus Sesi Ujian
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
                    Swal.fire('Terhapus!', res.message, 'success').then(() => window.location.href = 'koreksi_soal.php');
                } else {
                    Swal.fire('Gagal', res.message, 'error');
                }
            }, 'json');
        }
    });
}

// Hapus Hasil
function hapusHasil(id_hasil, nama) {
    Swal.fire({
        title: 'Hapus Hasil Ujian Siswa?',
        text: 'Apakah Anda yakin ingin menghapus lembar jawaban ' + nama + '?',
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#d33',
        cancelButtonText: 'Batal',
        confirmButtonText: 'Ya, Hapus'
    }).then((result) => {
        if (result.isConfirmed) {
            $.post('ajax_koreksi_soal.php', {action: 'delete_hasil', id_hasil: id_hasil}, function(res) {
                if (res.success) {
                    Swal.fire('Terhapus!', res.message, 'success').then(() => location.reload());
                } else {
                    Swal.fire('Gagal', res.message, 'error');
                }
            }, 'json');
        }
    });
}

// Sinkron ke Rekap SIMAD
function syncRekap(id_sesi) {
    Swal.fire({
        title: 'Sinkronkan Nilai ke SIMAD?',
        text: 'Seluruh nilai ujian siswa yang telah diperiksa akan otomatis dimasukkan ke buku rekap nilai SIMAD.',
        icon: 'question',
        showCancelButton: true,
        confirmButtonColor: '#28a745',
        cancelButtonText: 'Batal',
        confirmButtonText: 'Ya, Sinkronkan'
    }).then((result) => {
        if (result.isConfirmed) {
            Swal.fire({title: 'Menyinkronkan...', didOpen: () => Swal.showLoading()});
            $.post('ajax_koreksi_soal.php', {action: 'sync_rekap', id_sesi: id_sesi}, function(res) {
                if (res.success) {
                    Swal.fire('Berhasil Disinkronkan!', res.message, 'success');
                } else {
                    Swal.fire('Perhatian', res.message, 'warning');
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
