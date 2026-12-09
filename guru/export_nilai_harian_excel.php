<?php
require_once '../config/database.php';
require_once '../config/functions.php';

// PhpSpreadsheet opsional: jika folder vendor tidak ter-upload ke hosting,
// ekspor tetap jalan memakai fallback HTML-Excel tanpa dependensi.
$vendorAutoload = __DIR__ . '/../vendor/autoload.php';
$hasPhpSpreadsheet = false;
if (file_exists($vendorAutoload)) {
    require_once $vendorAutoload;
    $hasPhpSpreadsheet = class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet');
}

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;

// Check auth
if (!isAuthorized(['guru', 'wali', 'kepala_madrasah', 'tata_usaha', 'admin'])) {
    die('Unauthorized');
}

// Get parameters
$selected_class_id = isset($_GET['kelas']) ? $_GET['kelas'] : null;
$selected_mapel_id = isset($_GET['mapel']) ? $_GET['mapel'] : null;

if (!$selected_class_id || !$selected_mapel_id) {
    die('Parameter tidak lengkap');
}

// Get Active Semester
$school_profile = getSchoolProfile($pdo);
$tahun_ajaran = $school_profile['tahun_ajaran'];
$semester_aktif = $school_profile['semester'];

// Get teacher data
// Logic: Try to find the actual teacher of the subject from Schedule -> Daily Grades -> Kokurikuler
// If all fail, and user is a guru, fallback to current user.

// 1. Try Jadwal Pelajaran (Most reliable)
$stmt = $pdo->prepare("SELECT DISTINCT guru_id FROM tb_jadwal_pelajaran WHERE kelas_id = ? AND mapel_id = ? LIMIT 1");
$stmt->execute([$selected_class_id, $selected_mapel_id]);
$id_guru = $stmt->fetchColumn();

// 2. If not found, try Daily Grades
if (!$id_guru) {
    $stmt = $pdo->prepare("SELECT DISTINCT id_guru FROM tb_nilai_harian_header WHERE id_kelas = ? AND id_mapel = ? AND tahun_ajaran = ? AND semester = ? LIMIT 1");
    $stmt->execute([$selected_class_id, $selected_mapel_id, $tahun_ajaran, $semester_aktif]);
    $id_guru = $stmt->fetchColumn();
}

// 3. If not found, try Kokurikuler
if (!$id_guru) {
    $stmt = $pdo->prepare("SELECT DISTINCT id_guru FROM tb_nilai_kokurikuler_header WHERE id_kelas = ? AND id_mapel = ? AND tahun_ajaran = ? AND semester = ? LIMIT 1");
    $stmt->execute([$selected_class_id, $selected_mapel_id, $tahun_ajaran, $semester_aktif]);
    $id_guru = $stmt->fetchColumn();
}

// 4. Fallback for Guru user if still not found
if (!$id_guru && isset($_SESSION['level']) && $_SESSION['level'] == 'guru') {
    $id_guru = $_SESSION['user_id'];
    if (isset($_SESSION['login_source']) && $_SESSION['login_source'] == 'tb_pengguna') {
        $stmt = $pdo->prepare("SELECT id_guru FROM tb_pengguna WHERE id_pengguna = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $id_guru = $stmt->fetchColumn();
    }
}

$id_guru = $id_guru ? $id_guru : 0;

// Get Class Info
$stmt = $pdo->prepare("SELECT * FROM tb_kelas WHERE id_kelas = ?");
$stmt->execute([$selected_class_id]);
$class_info = $stmt->fetch(PDO::FETCH_ASSOC);

// Get Mapel Info
$stmt = $pdo->prepare("SELECT * FROM tb_mata_pelajaran WHERE id_mapel = ?");
$stmt->execute([$selected_mapel_id]);
$mapel_info = $stmt->fetch(PDO::FETCH_ASSOC);
$class_info = $class_info ?: [];
$mapel_info = $mapel_info ?: [];

// Get Students
$stmt = $pdo->prepare("SELECT * FROM tb_siswa WHERE id_kelas = ? ORDER BY nama_siswa ASC");
$stmt->execute([$selected_class_id]);
$students = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Get Grade Headers
// School profile already fetched above

// Fetch headers without id_guru first to ensure we get data if it exists (especially for Admin view)
$stmt = $pdo->prepare("SELECT * FROM tb_nilai_harian_header WHERE id_kelas = ? AND id_mapel = ? AND tahun_ajaran = ? AND semester = ? ORDER BY created_at ASC");
$stmt->execute([$selected_class_id, $selected_mapel_id, $tahun_ajaran, $semester_aktif]);
$grade_headers = $stmt->fetchAll(PDO::FETCH_ASSOC);

// If headers exist, update id_guru from the actual data
if (!empty($grade_headers)) {
    $id_guru_from_data = $grade_headers[0]['id_guru'];
    if ($id_guru == 0 || $id_guru != $id_guru_from_data) {
        $id_guru = $id_guru_from_data;
    }
}

// Get Grades
$grades_data = [];
if (!empty($grade_headers)) {
    $header_ids = array_column($grade_headers, 'id_header');
    $placeholders = str_repeat('?,', count($header_ids) - 1) . '?';
    
    $stmt = $pdo->prepare("SELECT * FROM tb_nilai_harian_detail WHERE id_header IN ($placeholders)");
    $stmt->execute($header_ids);
    $all_grades = $stmt->fetchAll(PDO::FETCH_ASSOC);
    
    foreach ($all_grades as $g) {
        $grades_data[$g['id_siswa']][$g['id_header']] = [
            'nilai' => $g['nilai'],
            'nilai_jadi' => $g['nilai_jadi']
        ];
    }
}

// Nama file dasar (dipakai mode xlsx maupun fallback)
$filenameBase = 'Nilai_Harian_' . str_replace(' ', '_', $class_info['nama_kelas'] ?? '') . '_' . str_replace(' ', '_', $mapel_info['nama_mapel'] ?? '') . '_' . date('Y-m-d');

// Create Spreadsheet
if ($hasPhpSpreadsheet) {
    try {
    ob_start();
    $spreadsheet = new Spreadsheet();
    $sheet = $spreadsheet->getActiveSheet();

// Set Properties
$spreadsheet->getProperties()
    ->setCreator("Sistem Informasi Madrasah")
    ->setTitle("Nilai Harian " . $class_info['nama_kelas']);

// Header Info
$sheet->setCellValue('A1', strtoupper($school_profile['nama_yayasan'] ?? ''));
$sheet->setCellValue('A2', strtoupper($school_profile['nama_madrasah'] ?? ''));
$sheet->setCellValue('A3', $school_profile['alamat'] ?? '');

$sheet->setCellValue('A5', 'DAFTAR NILAI HARIAN');
$sheet->setCellValue('A6', 'KELAS: ' . $class_info['nama_kelas']);
$sheet->setCellValue('A7', 'MATA PELAJARAN: ' . $mapel_info['nama_mapel']);
$sheet->setCellValue('A8', 'GURU: ' . (getGuruName($pdo, $id_guru) ?: '.........................'));
$sheet->setCellValue('A9', 'WALI KELAS: ' . ($class_info['wali_kelas'] ?? '.........................'));

// Style School Header
$sheet->getStyle('A1')->getFont()->setSize(12);
$sheet->getStyle('A2')->getFont()->setSize(14)->setBold(true);
$sheet->getStyle('A1:A3')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

// Merge Header Cells
$sheet->mergeCells('A1:H1');
$sheet->mergeCells('A2:H2');
$sheet->mergeCells('A3:H3');

$sheet->mergeCells('A5:H5');
$sheet->mergeCells('A6:H6');
$sheet->mergeCells('A7:H7');
$sheet->mergeCells('A8:H8');
$sheet->mergeCells('A9:H9');

// Table Headers
$row = 11;
$sheet->setCellValue('A' . $row, 'NO');
$sheet->mergeCells('A' . $row . ':A' . ($row + 2));
$sheet->setCellValue('B' . $row, 'NAMA SISWA');
$sheet->mergeCells('B' . $row . ':B' . ($row + 2));

$col = 'C';
foreach ($grade_headers as $header) {
    // Determine next column letter for merge
    $currentCol = $col;
    $nextCol = ++$col; // This increments $col, so $col is now D (if start was C)
    
    // Merge for Title (e.g., UH 1)
    $sheet->setCellValue($currentCol . $row, $header['nama_penilaian']);
    $sheet->mergeCells($currentCol . $row . ':' . $nextCol . $row);
    
    // Merge for Materi (New Row)
    $materi = isset($header['materi']) ? $header['materi'] : '-';
    $sheet->setCellValue($currentCol . ($row + 1), $materi);
    $sheet->mergeCells($currentCol . ($row + 1) . ':' . $nextCol . ($row + 1));
    $sheet->getStyle($currentCol . ($row + 1))->getFont()->setItalic(true);
    
    // Sub-headers
    $sheet->setCellValue($currentCol . ($row + 2), 'Nilai');
    $sheet->setCellValue($nextCol . ($row + 2), 'Jadi');
    
    $col++; // Move to next available column for next loop (e.g., E)
}

$sheet->setCellValue($col . $row, 'RERATA');
$sheet->mergeCells($col . $row . ':' . $col . ($row + 2));
$lastCol = $col;

// Style for Headers
$headerStyle = [
    'font' => ['bold' => true],
    'alignment' => [
        'horizontal' => Alignment::HORIZONTAL_CENTER,
        'vertical' => Alignment::VERTICAL_CENTER
    ],
    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]]
];

$sheet->getStyle('A' . $row . ':' . $lastCol . ($row + 2))->applyFromArray($headerStyle);

// Data Rows
$row += 3; // Move past the 3 header rows
$no = 1;
foreach ($students as $student) {
    $sheet->setCellValue('A' . $row, $no++);
    $sheet->setCellValue('B' . $row, $student['nama_siswa']);
    
    $col = 'C';
    $total = 0;
    $count = 0;
    
    foreach ($grade_headers as $header) {
        $data = isset($grades_data[$student['id_siswa']][$header['id_header']]) 
                ? $grades_data[$student['id_siswa']][$header['id_header']] 
                : ['nilai' => '', 'nilai_jadi' => ''];
        
        $nilai = $data['nilai'];
        $nilai_jadi = $data['nilai_jadi'];
        
        // Output Nilai
        $sheet->setCellValue($col . $row, $nilai);
        $col++;
        
        // Output Nilai Jadi
        $sheet->setCellValue($col . $row, $nilai_jadi);
        $col++;
        
        if ($nilai !== '' && $nilai !== null) {
            $valFloat = (float)$nilai;
            if ($valFloat > 0) {
                $total += $valFloat;
                $count++;
            }
        }
    }
    
    $avg = $count > 0 ? round($total / $count, 1) : '-';
    $sheet->setCellValue($col . $row, $avg);
    $row++;
}

// Style for Data
$dataStyle = [
    'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]]
];
$sheet->getStyle('A' . ($row - $no) . ':' . $lastCol . ($row - 1))->applyFromArray($dataStyle);

// Auto Size Columns
foreach (range('A', 'B') as $colID) {
    $sheet->getColumnDimension($colID)->setAutoSize(true);
}
// For data columns, maybe set fixed width or auto
// Since range() only works for single characters A-Z, we need a smarter loop if columns exceed Z
// But for now let's just loop a bit or let it be.
// Better:
$curr = 'A';
while ($curr != $lastCol) {
    $sheet->getColumnDimension($curr)->setAutoSize(true);
    $curr++;
}
$sheet->getColumnDimension($lastCol)->setAutoSize(true);

// Signatures
$row += 2;
$sheet->setCellValue($lastCol . $row, 'Jepara, ' . date('d F Y'));
$row++;
$sheet->setCellValue($lastCol . $row, 'Guru Mata Pelajaran');
$row += 4;
$sheet->setCellValue($lastCol . $row, getGuruName($pdo, $id_guru) ?: '.........................');

// Output
$filename = $filenameBase . '.xlsx';

    $writer = new Xlsx($spreadsheet);
    $writer->save('php://output');
    $xlsx = ob_get_clean();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment;filename="' . $filename . '"');
    header('Cache-Control: max-age=0');
    header('Content-Length: ' . strlen($xlsx));
    echo $xlsx;
    exit;
    } catch (\Throwable $e) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        error_log('Export nilai harian xlsx gagal: ' . $e->getMessage());
        $hasPhpSpreadsheet = false;
    }
}

// Fallback: HTML-Excel tanpa PhpSpreadsheet / ZipArchive (hosting tanpa vendor)
$filename = $filenameBase . '.xls';
header('Content-Type: application/vnd.ms-excel; charset=utf-8');
header('Content-Disposition: attachment;filename="' . $filename . '"');
header('Cache-Control: max-age=0');
echo "\xEF\xBB\xBF";
echo '<html><head><meta charset="utf-8"></head><body>';
echo '<table border="1" cellspacing="0" cellpadding="4">';
$colspan = 2 + count($grade_headers) * 2 + 1;
echo '<tr><td colspan="' . $colspan . '" align="center"><b>' . htmlspecialchars(strtoupper($school_profile['nama_yayasan'] ?? '')) . '</b></td></tr>';
echo '<tr><td colspan="' . $colspan . '" align="center"><b>' . htmlspecialchars(strtoupper($school_profile['nama_madrasah'] ?? '')) . '</b></td></tr>';
echo '<tr><td colspan="' . $colspan . '" align="center">' . htmlspecialchars($school_profile['alamat'] ?? '') . '</td></tr>';
echo '<tr><td colspan="' . $colspan . '"></td></tr>';
echo '<tr><td colspan="' . $colspan . '" align="center"><b>DAFTAR NILAI HARIAN</b></td></tr>';
echo '<tr><td colspan="' . $colspan . '">KELAS: ' . htmlspecialchars($class_info['nama_kelas'] ?? '') . '</td></tr>';
echo '<tr><td colspan="' . $colspan . '">MATA PELAJARAN: ' . htmlspecialchars($mapel_info['nama_mapel'] ?? '') . '</td></tr>';
echo '<tr><td colspan="' . $colspan . '">GURU: ' . htmlspecialchars(getGuruName($pdo, $id_guru) ?: '.........................') . '</td></tr>';
echo '<tr><td colspan="' . $colspan . '">WALI KELAS: ' . htmlspecialchars($class_info['wali_kelas'] ?? '.........................') . '</td></tr>';
echo '<tr><td colspan="' . $colspan . '"></td></tr>';
echo '<tr><th rowspan="3">NO</th><th rowspan="3">NAMA SISWA</th>';
foreach ($grade_headers as $header) {
    echo '<th colspan="2">' . htmlspecialchars($header['nama_penilaian']) . '</th>';
}
echo '<th rowspan="3">RERATA</th></tr>';
echo '<tr>';
foreach ($grade_headers as $header) {
    echo '<th colspan="2"><i>' . htmlspecialchars($header['materi'] ?? '-') . '</i></th>';
}
echo '</tr><tr>';
foreach ($grade_headers as $header) {
    echo '<th>Nilai</th><th>Jadi</th>';
}
echo '</tr>';
$no = 1;
foreach ($students as $student) {
    echo '<tr><td align="center">' . $no++ . '</td><td>' . htmlspecialchars($student['nama_siswa']) . '</td>';
    $total = 0; $count = 0;
    foreach ($grade_headers as $header) {
        $data = $grades_data[$student['id_siswa']][$header['id_header']] ?? ['nilai' => '', 'nilai_jadi' => ''];
        echo '<td align="center">' . htmlspecialchars((string)$data['nilai']) . '</td>';
        echo '<td align="center">' . htmlspecialchars((string)$data['nilai_jadi']) . '</td>';
        if ($data['nilai'] !== '' && $data['nilai'] !== null) {
            $valFloat = (float)$data['nilai'];
            if ($valFloat > 0) { $total += $valFloat; $count++; }
        }
    }
    $avg = $count > 0 ? round($total / $count, 1) : '-';
    echo '<td align="center">' . htmlspecialchars((string)$avg) . '</td></tr>';
}
echo '</table></body></html>';
exit;
