<?php
// guru/cetak_ljk.php
// Generator Lembar Jawaban Siswa (LJK OMR Printable)

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/koreksi_schema.php';

ensure_koreksi_schema($pdo);

if (!isAuthorized(['guru', 'wali'])) {
    redirect('../login.php');
}

$id_sesi = (int)($_GET['id_sesi'] ?? 0);
$id_kelas_req = (int)($_GET['id_kelas'] ?? 0);
$mode_cetak = trim((string)($_GET['mode'] ?? 'blanko')); // 'blanko' atau 'kelas'

$sesi = null;
if ($id_sesi > 0) {
    $stmt = $pdo->prepare("
        SELECT s.*, m.nama_mapel, k.nama_kelas
        FROM tb_koreksi_sesi s
        LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = s.id_mapel
        LEFT JOIN tb_kelas k ON k.id_kelas = s.id_kelas
        WHERE s.id_sesi = ?
    ");
    $stmt->execute([$id_sesi]);
    $sesi = $stmt->fetch(PDO::FETCH_ASSOC);
}

// Default parameter jika cetak LJK umum tanpa sesi
$jumlah_soal = $sesi ? (int)$sesi['jumlah_soal'] : max(10, min(50, (int)($_GET['jumlah_soal'] ?? 20)));
$jumlah_opsi = $sesi ? (int)$sesi['jumlah_opsi'] : max(4, min(5, (int)($_GET['jumlah_opsi'] ?? 4)));
$judul_ujian = $sesi ? $sesi['judul'] : 'LEMBAR JAWABAN KOMPUTER (LJK)';
$nama_mapel = $sesi['nama_mapel'] ?? 'Mata Pelajaran';
$nama_kelas = $sesi['nama_kelas'] ?? '';
$id_kelas = $sesi['id_kelas'] ?? $id_kelas_req;

// Ambil profil madrasah untuk kop surat
$school_profile = getSchoolProfile($pdo);
$school_name = strtoupper($school_profile['nama_madrasah'] ?? 'MADRASAH');
$school_address = $school_profile['alamat'] ?? '';
$raw_logo = trim((string)($school_profile['logo'] ?? ''));
$logo_file = $raw_logo !== '' ? basename($raw_logo) : 'logo.png';
$logo_path = __DIR__ . '/../assets/img/' . $logo_file;
$logo_url = is_readable($logo_path) ? '../assets/img/' . rawurlencode($logo_file) : '';

// Jika mode 'kelas', ambil daftar siswa kelas terkait
$students = [];
if ($mode_cetak === 'kelas' && $id_kelas > 0) {
    $stSiswa = $pdo->prepare("SELECT id_siswa, nama_siswa, nisn FROM tb_siswa WHERE id_kelas = ? ORDER BY nama_siswa ASC");
    $stSiswa->execute([$id_kelas]);
    $students = $stSiswa->fetchAll(PDO::FETCH_ASSOC);
}

// Jika blanko atau siswa kosong, buat satu lembar contoh blanko
if (empty($students)) {
    $students = [
        [
            'id_siswa' => 0,
            'nama_siswa' => '',
            'nisn' => ''
        ]
    ];
}

$opsi_labels = array_slice(['A', 'B', 'C', 'D', 'E'], 0, $jumlah_opsi);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<?php $favicon_logo = trim((string)(($school_profile["logo"] ?? ($school["logo"] ?? "")))); if ($favicon_logo !== ""): ?><link rel="icon" type="image/png" href="../assets/img/<?= htmlspecialchars(basename($favicon_logo), ENT_QUOTES, "UTF-8") ?>">
<?php endif; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cetak LJK - <?php echo htmlspecialchars($judul_ujian); ?></title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.3.1/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        @page {
            size: A4 portrait;
            margin: 8mm;
        }
        * {
            box-sizing: border-box;
            -webkit-print-color-adjust: exact !important;
            print-color-adjust: exact !important;
        }
        body {
            background-color: #525659;
            font-family: Arial, sans-serif;
            margin: 0;
            padding: 20px 0;
            color: #000;
        }
        .no-print-bar {
            max-width: 210mm;
            margin: 0 auto 15px auto;
            background: #fff;
            padding: 12px 20px;
            border-radius: 6px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .ljk-page {
            width: 210mm;
            height: 297mm;
            margin: 0 auto 20px auto;
            background: #ffffff;
            box-shadow: 0 4px 15px rgba(0,0,0,0.3);
            position: relative;
            padding: 10mm;
            page-break-after: always;
            break-after: page;
            overflow: hidden;
        }
        @media print {
            body {
                background: none;
                padding: 0;
            }
            .no-print-bar {
                display: none !important;
            }
            .ljk-page {
                box-shadow: none;
                margin: 0;
                width: 100%;
                height: 100vh;
                page-break-after: always;
                break-after: page;
            }
        }

        /* 4 Fiducial Markers di 4 Sudut LJK untuk auto-align scanner */
        .fiducial {
            position: absolute;
            width: 16mm;
            height: 16mm;
            background-color: #000000;
            z-index: 100;
        }
        .fiducial-inner {
            position: absolute;
            width: 8mm;
            height: 8mm;
            background-color: #ffffff;
            top: 4mm;
            left: 4mm;
        }
        .fiducial-dot {
            position: absolute;
            width: 4mm;
            height: 4mm;
            background-color: #000000;
            top: 6mm;
            left: 6mm;
        }
        .fiducial.tl { top: 7mm; left: 7mm; }
        .fiducial.tr { top: 7mm; right: 7mm; }
        .fiducial.bl { bottom: 7mm; left: 7mm; }
        .fiducial.br { bottom: 7mm; right: 7mm; }

        /* Timing bar samping untuk sinkronisasi vertikal baris */
        .timing-bar-left {
            position: absolute;
            left: 7.5mm;
            top: 30mm;
            bottom: 30mm;
            width: 3.5mm;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: center;
        }
        .timing-mark {
            width: 3.5mm;
            height: 2mm;
            background-color: #000;
        }

        /* Konten LJK */
        .ljk-content {
            margin: 12mm 10mm 10mm 10mm;
            height: calc(100% - 24mm);
            display: flex;
            flex-direction: column;
        }
        .ljk-header {
            border-bottom: 2.5px solid #000;
            padding-bottom: 8px;
            margin-bottom: 12px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .school-logo-img {
            max-height: 52px;
            max-width: 60px;
            object-fit: contain;
        }
        .school-title {
            text-align: center;
            flex-grow: 1;
            padding: 0 10px;
        }
        .school-title h4 {
            font-size: 14pt;
            font-weight: 800;
            margin: 0;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }
        .school-title h5 {
            font-size: 11pt;
            font-weight: 700;
            margin: 2px 0 0 0;
            color: #111;
        }
        .school-title p {
            font-size: 8pt;
            margin: 2px 0 0 0;
            color: #333;
        }

        /* Kotak Info Siswa & Panduan */
        .info-row {
            display: flex;
            gap: 12px;
            margin-bottom: 12px;
        }
        .info-box {
            flex: 1.6;
            border: 1.5px solid #000;
            padding: 8px 10px;
            border-radius: 4px;
            font-size: 9pt;
        }
        .info-table {
            width: 100%;
        }
        .info-table td {
            padding: 3px 2px;
            vertical-align: middle;
        }
        .info-fill-line {
            border-bottom: 1px dotted #444;
            display: inline-block;
            width: 98%;
            min-height: 16px;
            font-weight: bold;
            font-size: 9.5pt;
        }
        .guide-box {
            flex: 1.1;
            border: 1.5px solid #000;
            padding: 6px 10px;
            border-radius: 4px;
            font-size: 8pt;
            background-color: #fafafa;
        }
        .guide-box strong {
            display: block;
            margin-bottom: 3px;
            font-size: 8.5pt;
        }
        .qr-id-box {
            flex: 0.7;
            border: 1.5px solid #000;
            border-radius: 4px;
            padding: 4px;
            text-align: center;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
        }
        .qr-id-box img {
            width: 65px;
            height: 65px;
            object-fit: contain;
        }
        .qr-meta-code {
            font-family: monospace;
            font-size: 6.5pt;
            font-weight: bold;
            margin-top: 2px;
        }

        /* Area Grid Jawaban (OMR Grid) */
        .omr-grid-container {
            flex-grow: 1;
            border: 2px solid #000;
            border-radius: 6px;
            padding: 12px 14px;
            display: flex;
            gap: 15px;
            background-color: #fff;
        }
        .omr-column {
            flex: 1;
            display: flex;
            flex-direction: column;
        }
        .omr-col-header {
            background-color: #000;
            color: #fff;
            text-align: center;
            font-weight: bold;
            font-size: 8.5pt;
            padding: 3px 0;
            margin-bottom: 6px;
            border-radius: 3px;
            display: flex;
            justify-content: space-around;
        }
        .omr-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 3.5px 0;
            border-bottom: 0.5px dashed #ccc;
        }
        .omr-num {
            font-size: 9pt;
            font-weight: bold;
            width: 22px;
            text-align: right;
            padding-right: 6px;
        }
        .omr-bubbles {
            display: flex;
            gap: 5px;
            align-items: center;
            flex-grow: 1;
            justify-content: space-around;
        }
        .bubble {
            width: 17px;
            height: 17px;
            border: 1.8px solid #000;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 8pt;
            font-weight: 800;
            color: #000;
            background: #fff;
            user-select: none;
            line-height: 1;
        }
        .ljk-footer {
            margin-top: 8px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 7.5pt;
            color: #444;
            border-top: 1px solid #999;
            padding-top: 4px;
        }
    </style>
</head>
<body>

    <!-- Bar Kontrol Navigasi (Hanya di Layar, Tersembunyi saat Cetak) -->
    <div class="no-print-bar d-print-none">
        <div>
            <a href="koreksi_soal.php" class="btn btn-outline-secondary btn-sm mr-2">
                <i class="fas fa-arrow-left"></i> Kembali ke Menu Koreksi
            </a>
            <span class="font-weight-bold text-dark">
                <?php echo htmlspecialchars($judul_ujian); ?>
            </span>
            <span class="badge badge-primary ml-2"><?php echo $jumlah_soal; ?> Soal (A-<?php echo end($opsi_labels); ?>)</span>
            <span class="badge badge-info ml-1"><?php echo count($students); ?> Lembar</span>
        </div>
        <div>
            <?php if ($id_sesi > 0): ?>
                <a href="scan_koreksi.php?id_sesi=<?php echo $id_sesi; ?>" class="btn btn-info btn-sm mr-2">
                    <i class="fas fa-camera"></i> Mulai Scan Lembar
                </a>
            <?php endif; ?>
            <button onclick="window.print()" class="btn btn-success btn-sm font-weight-bold">
                <i class="fas fa-print"></i> CETAK LJK (PRINT / PDF)
            </button>
        </div>
    </div>

    <!-- Render Tiap Lembar LJK (Loop per Siswa atau Lembar Blanko) -->
    <?php foreach ($students as $idx => $st): 
        // Metadata QR Code untuk auto-detection
        $qr_payload = "LJK:" . ($id_sesi ?: '0') . ":" . ($st['id_siswa'] ?: '0') . ":" . ($st['nisn'] ?: '0');
        $qr_url = "https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=" . urlencode($qr_payload);
    ?>
    <div class="ljk-page">
        <!-- 4 Corner Fiducial Markers -->
        <div class="fiducial tl"><div class="fiducial-inner"></div><div class="fiducial-dot"></div></div>
        <div class="fiducial tr"><div class="fiducial-inner"></div><div class="fiducial-dot"></div></div>
        <div class="fiducial bl"><div class="fiducial-inner"></div><div class="fiducial-dot"></div></div>
        <div class="fiducial br"><div class="fiducial-inner"></div><div class="fiducial-dot"></div></div>

        <!-- Left Vertical Timing Marks (30 titik sinkronisasi pemindai) -->
        <div class="timing-bar-left">
            <?php for ($tm = 0; $tm < 32; $tm++): ?>
                <div class="timing-mark"></div>
            <?php endfor; ?>
        </div>

        <div class="ljk-content">
            <!-- Kop / Header Madrasah -->
            <div class="ljk-header">
                <div style="width: 60px;">
                    <?php if ($logo_url !== ''): ?>
                        <img src="<?php echo htmlspecialchars($logo_url); ?>" alt="Logo" class="school-logo-img">
                    <?php endif; ?>
                </div>
                <div class="school-title">
                    <h4><?php echo htmlspecialchars($school_name); ?></h4>
                    <h5>LEMBAR JAWABAN KOMPUTER (LJK) STANDAR OMR</h5>
                    <p><?php echo htmlspecialchars($school_address); ?></p>
                </div>
                <div style="width: 60px; text-align: right;">
                    <span class="badge badge-dark" style="font-size: 8pt; border: 1px solid #000;">A4</span>
                </div>
            </div>

            <!-- Identitas Siswa, Panduan, & QR Code -->
            <div class="info-row">
                <!-- Info Siswa -->
                <div class="info-box">
                    <table class="info-table">
                        <tr>
                            <td style="width: 85px;"><strong>Nama Siswa</strong></td>
                            <td style="width: 8px;">:</td>
                            <td>
                                <span class="info-fill-line">
                                    <?php echo htmlspecialchars($st['nama_siswa'] ?: ''); ?>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td><strong>Nomor / NISN</strong></td>
                            <td>:</td>
                            <td>
                                <span class="info-fill-line">
                                    <?php echo htmlspecialchars($st['nisn'] ?: ''); ?>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td><strong>Kelas / Mapel</strong></td>
                            <td>:</td>
                            <td>
                                <span class="info-fill-line">
                                    <?php echo htmlspecialchars(($nama_kelas ?: '......') . ' / ' . ($nama_mapel ?: '......')); ?>
                                </span>
                            </td>
                        </tr>
                        <tr>
                            <td><strong>Materi / Ujian</strong></td>
                            <td>:</td>
                            <td>
                                <span class="info-fill-line">
                                    <?php echo htmlspecialchars($judul_ujian); ?>
                                </span>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Panduan Pengisian -->
                <div class="guide-box">
                    <strong><i class="fas fa-info-circle"></i> PETUNJUK PENGISIAN:</strong>
                    1. Hitamkan bulatan penuh menggunakan pensil 2B atau pulpen hitam tebal.<br>
                    2. Contoh pengisian yang benar: 
                       <span style="display:inline-flex; align-items:center; margin-left:4px;">
                           <span style="width:14px; height:14px; border-radius:50%; background:#000; color:#fff; display:inline-flex; align-items:center; justify-content:center; font-size:7pt; font-weight:bold;">A</span>
                       </span> (bukan &#10003; atau &#10007;)<br>
                    3. Lembar tidak boleh terlipat, robek, atau kotor di area sudut hitam.
                </div>

                <!-- QR Code Metadata LJK -->
                <div class="qr-id-box">
                    <img src="<?php echo htmlspecialchars($qr_url); ?>" alt="QR LJK">
                    <span class="qr-meta-code"><?php echo htmlspecialchars($qr_payload); ?></span>
                </div>
            </div>

            <!-- Grid Bulatan Jawaban (OMR Area) -->
            <?php
            // Hitung pembagian kolom: 
            // <= 20 soal: 2 kolom (10 per kolom)
            // 21 - 30 soal: 2 kolom (15 per kolom)
            // 31 - 50 soal: 2 kolom (25 per kolom)
            $col_count = 2;
            $items_per_col = ceil($jumlah_soal / $col_count);
            ?>
            <div class="omr-grid-container">
                <?php for ($col = 0; $col < $col_count; $col++): 
                    $start_num = ($col * $items_per_col) + 1;
                    $end_num = min($jumlah_soal, ($col + 1) * $items_per_col);
                    if ($start_num > $jumlah_soal) continue;
                ?>
                <div class="omr-column">
                    <div class="omr-col-header">
                        <span style="width: 25px;">NO</span>
                        <span>PILIHAN JAWABAN</span>
                    </div>

                    <?php for ($q = $start_num; $q <= $end_num; $q++): ?>
                    <div class="omr-row" data-q="<?php echo $q; ?>">
                        <div class="omr-num"><?php echo $q; ?>.</div>
                        <div class="omr-bubbles">
                            <?php foreach ($opsi_labels as $opt): ?>
                            <div class="bubble" data-opt="<?php echo $opt; ?>"><?php echo $opt; ?></div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endfor; ?>
                </div>
                <?php endfor; ?>
            </div>

            <!-- Footer LJK -->
            <div class="ljk-footer">
                <span>Sistem Penilaian Cerdas SIMAD &copy; <?php echo date('Y'); ?></span>
                <span>Kode Dokumen: LJK-OMR-<?php echo ($id_sesi ?: 'STD'); ?> | Format Terstandarisasi Kamera & Scanner</span>
                <span>Tanda Tangan Siswa: ____________________</span>
            </div>
        </div>
    </div>
    <?php endforeach; ?>

</body>
</html>
