<?php
require_once '../config/database.php';
require_once '../config/functions.php';

// Check authorization
if (!isAuthorized(['admin', 'guru', 'wali', 'kepala_madrasah'])) {
    redirect('../login.php');
}

$students = [];
$title = "Cetak QR Code Siswa";

// Case 1: Print Single Student
if (isset($_GET['id'])) {
    $id_siswa = (int)$_GET['id'];
    $stmt = $pdo->prepare("SELECT s.*, k.nama_kelas FROM tb_siswa s LEFT JOIN tb_kelas k ON s.id_kelas = k.id_kelas WHERE s.id_siswa = ?");
    $stmt->execute([$id_siswa]);
    $student = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($student) {
        $students[] = $student;
        $title = "QR Code - " . $student['nama_siswa'];
    }
} 
// Case 2: Print All Students in a Class
elseif (isset($_GET['kelas'])) {
    $id_kelas = (int)$_GET['kelas'];
    $stmt = $pdo->prepare("SELECT s.*, k.nama_kelas FROM tb_siswa s LEFT JOIN tb_kelas k ON s.id_kelas = k.id_kelas WHERE s.id_kelas = ? ORDER BY s.nama_siswa ASC");
    $stmt->execute([$id_kelas]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    if (!empty($students)) {
        $title = "QR Code Kelas " . $students[0]['nama_kelas'];
    }
}

if (empty($students)) {
    die("Data siswa tidak ditemukan.");
}

// Get school profile for header
$school_profile = getSchoolProfile($pdo);
$school_name = strtoupper($school_profile['nama_madrasah'] ?? 'SEKOLAH');
$logo_file = basename((string)($school_profile['logo'] ?? ''));
$logo_ver = '';
if ($logo_file !== '' && is_file(__DIR__ . '/../assets/img/' . $logo_file)) {
    $logo_ver = '?v=' . filemtime(__DIR__ . '/../assets/img/' . $logo_file);
}
$logo_url = ($logo_file !== '') ? '../assets/img/' . rawurlencode($logo_file) . $logo_ver : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php $favicon_logo = trim((string)(($school_profile["logo"] ?? ($school["logo"] ?? "")))); if ($favicon_logo !== ""): ?><link rel="icon" type="image/png" href="../assets/img/<?= htmlspecialchars(basename($favicon_logo), ENT_QUOTES, "UTF-8") ?>">
<?php endif; ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $title; ?></title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.3.1/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <style>
        body {
            background-color: #f4f6f9;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .qr-grid {
            display: flex;
            flex-wrap: wrap;
            justify-content: flex-start;
            margin: 0 -0.6cm;
        }
        .qr-col {
            width: 6.6cm;
            padding: 0 0.6cm;
            margin-bottom: 45px;
            flex: 0 0 6.6cm;
        }
        .qr-card {
            width: 5.4cm;
            height: 8.6cm;
            background: #fff;
            border: 1px solid #999;
            border-radius: 8px;
            padding: 10px 5px;
            text-align: center;
            margin: 0 auto; /* Center in column */
            page-break-inside: avoid;
            box-shadow: 0 2px 5px rgba(0,0,0,0.1);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: flex-start;
            position: relative;
            overflow: hidden;
        }
        .qr-code {
            width: 3.5cm;
            height: 3.5cm;
            margin: 10px auto 6px auto;
            object-fit: contain;
        }
        .student-name {
            font-size: 11pt;
            font-weight: bold;
            margin-top: 5px;
            margin-bottom: 2px;
            line-height: 1.2;
            word-wrap: break-word;
            max-width: 100%;
        }
        .student-nisn {
            font-size: 9pt;
            color: #333;
            margin-bottom: 0;
        }
        .school-name {
            font-size: 11pt;
            font-weight: bold;
            text-transform: uppercase;
            margin-bottom: 0;
            color: #333;
            padding-bottom: 0;
            width: 100%;
            line-height: 1.2;
            text-align: center;
        }
        .school-logo {
            width: 36px;
            height: 36px;
            object-fit: contain;
            display: block;
            margin: 0 auto 0 auto;
        }
        .school-name-text {
            vertical-align: middle;
        }
        
        @media print {
            @page {
                size: 330mm 215mm; /* F4 Landscape */
                margin: 10mm;
            }
            body {
                background: none;
                margin: 0;
            }
            .container {
                width: 100% !important;
                max-width: none !important;
                padding: 0 !important;
                margin: 0 !important;
            }
            .qr-grid {
                display: block !important;
            }
            .qr-col {
                float: left !important;
                page-break-inside: avoid;
                break-inside: avoid;
            }
            .qr-card {
                border: 1px solid #000;
                box-shadow: none;
            }
            #print-controls, .no-print {
                display: none !important;
                visibility: hidden !important;
            }
        }
    </style>
</head>
<body>

    <div class="container py-4">
        <div id="print-controls" class="mb-4 text-center no-print d-print-none">
            <button onclick="window.print()" class="btn btn-icon icon-left btn-primary"><i class="fas fa-print"></i> Cetak QR Code</button>
            <button onclick="window.close()" class="btn btn-icon icon-left btn-secondary ml-2"><i class="fas fa-times"></i> Tutup</button>
        </div>

        <div class="qr-grid">
            <?php foreach ($students as $student): ?>
            <div class="qr-col">
                <div class="qr-card">
                    <div class="school-name"><?php if ($logo_url !== ''): ?><img src="<?php echo htmlspecialchars($logo_url); ?>" alt="Logo" class="school-logo" onerror="this.style.display='none'"><?php endif; ?><span class="school-name-text"><?php echo htmlspecialchars($school_name); ?></span></div>
                    
                    <img src="https://api.qrserver.com/v1/create-qr-code/?size=150x150&data=<?php echo $student['nisn']; ?>" alt="QR Code" class="qr-code">
                    
                    <div class="student-name"><?php echo htmlspecialchars($student['nama_siswa']); ?></div>
                    <div class="student-nisn">NISN: <?php echo htmlspecialchars($student['nisn']); ?></div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

</body>
</html>
