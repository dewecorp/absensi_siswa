<?php
// Excel import utility functions

require_once 'database.php';
require_once 'functions.php';

// Check if user is authorized
if (!isAuthorized(['admin'])) {
    die('Unauthorized access');
}

// Auto-create tanggal_masuk column
try {
    $pdo->exec("ALTER TABLE tb_siswa ADD COLUMN IF NOT EXISTS tanggal_masuk DATE DEFAULT NULL AFTER tanggal_lahir");
} catch (PDOException $e) {
    try { $pdo->exec("ALTER TABLE tb_siswa ADD COLUMN tanggal_masuk DATE DEFAULT NULL AFTER tanggal_lahir"); } catch (PDOException $e2) {}
}

// Try to load PhpSpreadsheet, fallback to CSV if not available
$hasSpreadsheet = false;
if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
    $hasSpreadsheet = class_exists('PhpOffice\PhpSpreadsheet\Spreadsheet');
}

/**
 * Nilai sel Excel untuk NISN sering bertipe float atau kehilangan nol di depan; samakan bentuknya agar bisa dipasangkan dengan baris yang sudah ada.
 */
function normalizeNisnFromImportCell($raw) {
    if ($raw === null || $raw === '') {
        return '';
    }
    if (is_int($raw) || is_float($raw)) {
        $x = (float) $raw;
        if ($x < 0 || floor($x) !== $x) {
            return '';
        }
        if ($x <= PHP_INT_MAX) {
            return (string)(int) $x;
        }
        return ltrim(sprintf('%.0f', $x), '+');
    }
    $s = trim((string) $raw);
    $s = preg_replace('/[\x00-\x1F\x7F\s]+/', '', $s);
    return $s === '' ? '' : $s;
}

function normalizeStudentNameForImport(?string $name): string {
    $name = strtolower(trim((string)$name));
    $name = preg_replace('/\s+/', ' ', $name);
    return $name ?? '';
}

function normalizeGender(string $gender): string {
    $gender = trim($gender);
    $lower = strtolower($gender);
    if (in_array($lower, ['p', 'perempuan', 'wanita', 'cewek'])) return 'P';
    if (in_array($lower, ['l', 'laki-laki', 'laki', 'pria', 'cowok'])) return 'L';
    return $gender;
}

function normalizeDateForImport(?string $date): ?string {
    $date = trim((string)$date);
    if ($date === '') {
        return null;
    }

    $formats = ['Y-m-d', 'd-m-Y', 'd/m/Y', 'm/d/Y'];
    foreach ($formats as $format) {
        $dt = DateTime::createFromFormat($format, $date);
        if ($dt && $dt->format($format) === $date) {
            return $dt->format('Y-m-d');
        }
    }

    $ts = strtotime($date);
    return $ts ? date('Y-m-d', $ts) : null;
}

/** @return int|null id_siswa baris pertama yang cocok */
function findStudentIdForImportDuplicate(PDO $pdo, string $nisnNormalized, string $namaSiswa = '', ?string $tanggalLahir = null, string $wali = '', $idKelas = null) {
    if ($nisnNormalized !== '') {
        $exact = $pdo->prepare(
            'SELECT id_siswa FROM tb_siswa WHERE TRIM(nisn) = ? ORDER BY id_siswa ASC LIMIT 1'
        );
        $exact->execute([$nisnNormalized]);
        $found = $exact->fetch();
        if ($found) {
            return (int) $found['id_siswa'];
        }
        // Excel angka menggugurkan nol di depan; bandingkan nilai numerik jika sepenuhnya digit.
        if (ctype_digit($nisnNormalized)) {
            $num = $pdo->prepare(
                'SELECT id_siswa FROM tb_siswa
                 WHERE TRIM(nisn) REGEXP \'^[0-9]+$\'
                   AND CAST(TRIM(nisn) AS UNSIGNED) = CAST(? AS UNSIGNED)
                 ORDER BY id_siswa ASC
                 LIMIT 1'
            );
            $num->execute([$nisnNormalized]);
            $row = $num->fetch();
            if ($row) {
                return (int) $row['id_siswa'];
            }
        }
    }

    $namaSiswa = normalizeStudentNameForImport($namaSiswa);
    $tanggalLahir = normalizeDateForImport($tanggalLahir);
    if ($namaSiswa !== '' && $tanggalLahir !== null) {
        $byIdentity = $pdo->prepare(
            'SELECT id_siswa FROM tb_siswa
             WHERE LOWER(TRIM(nama_siswa)) = ? AND tanggal_lahir = ?
             ORDER BY id_siswa ASC
             LIMIT 1'
        );
        $byIdentity->execute([$namaSiswa, $tanggalLahir]);
        $row = $byIdentity->fetch();
        if ($row) {
            return (int)$row['id_siswa'];
        }
    }

    $wali = normalizeStudentNameForImport($wali);
    $idKelas = trim((string)$idKelas);
    if ($namaSiswa !== '' && $wali !== '' && $idKelas !== '') {
        $byWaliAndClass = $pdo->prepare(
            'SELECT id_siswa FROM tb_siswa
             WHERE LOWER(TRIM(nama_siswa)) = ?
               AND LOWER(TRIM(IFNULL(wali, \'\'))) = ?
               AND id_kelas = ?
             ORDER BY id_siswa ASC
             LIMIT 1'
        );
        $byWaliAndClass->execute([$namaSiswa, $wali, $idKelas]);
        $row = $byWaliAndClass->fetch();
        if ($row) {
            return (int)$row['id_siswa'];
        }
    }

    return null;
}

/**
 * Import teachers from Excel file
 */
function importTeachersFromExcel($filePath) {
    global $pdo, $hasSpreadsheet;
    
    $uploadDir = __DIR__ . '/../uploads/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }
    
    $fileExtension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    
    if ($hasSpreadsheet && in_array($fileExtension, ['xlsx', 'xls'])) {
        // Use PhpSpreadsheet for Excel files
        return importTeachersFromExcelFile($filePath);
    } else {
        return [
            'success' => false,
            'message' => 'File format not supported. Please use XLS or XLSX Excel format.'
        ];
    }
}

/**
 * Import students from Excel file
 */
function importStudentsFromExcel($filePath) {
    global $pdo, $hasSpreadsheet;
    
    $uploadDir = __DIR__ . '/../uploads/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0755, true);
    }
    
    $fileExtension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    
    if ($hasSpreadsheet && in_array($fileExtension, ['xlsx', 'xls'])) {
        // Use PhpSpreadsheet for Excel files
        return importStudentsFromExcelFile($filePath);
    } else {
        return [
            'success' => false,
            'message' => 'File format not supported. Please use XLS or XLSX Excel format.'
        ];
    }
}

/**
 * Import teachers from Excel using PhpSpreadsheet
 */
function ensureGuruImportSchema(PDO $pdo): void {
    // Pastikan enum database sama dengan format template: hanya L/P.
    // Skema kanonik biasanya sudah dibereskan otomatis oleh config/database.php,
    // jadi blok ini hanya berjalan pada instalasi yang kolomnya belum seragam.
    try {
        $col = $pdo->query("SHOW COLUMNS FROM tb_guru LIKE 'jenis_kelamin'")->fetch(PDO::FETCH_ASSOC);
        $type = strtolower((string)($col['Type'] ?? ''));
        if ($col && strpos($type, "enum('l','p')") === false) {
            $pdo->exec("ALTER TABLE tb_guru MODIFY jenis_kelamin VARCHAR(20) DEFAULT NULL");
            $pdo->exec("UPDATE tb_guru SET jenis_kelamin = CASE
                WHEN LOWER(TRIM(jenis_kelamin)) IN ('laki-laki','laki','pria','l') THEN 'L'
                WHEN LOWER(TRIM(jenis_kelamin)) IN ('perempuan','wanita','p') THEN 'P'
                ELSE NULL END");
            $pdo->exec("ALTER TABLE tb_guru MODIFY jenis_kelamin ENUM('L','P') DEFAULT NULL");
        }
    } catch (PDOException $e) {
        error_log('ensureGuruImportSchema jenis_kelamin: ' . $e->getMessage());
    }
    ensureTbGuruPendidikanColumn($pdo);
    ensureTbGuruTmtColumn($pdo);
}

function normalizeGuruImportDate(?string $date): ?string {
    return normalizeDateForImport($date);
}

function normalizeGuruImportClasses(?string $value): ?string {
    $value = trim((string)$value);
    if ($value === '') return null;
    $items = preg_split('/[,;|]+/', $value);
    $ids = [];
    global $pdo;
    foreach ($items as $item) {
        $item = trim($item);
        if ($item === '') continue;
        if (ctype_digit($item)) {
            $stmt = $pdo->prepare('SELECT id_kelas FROM tb_kelas WHERE id_kelas = ? LIMIT 1');
            $stmt->execute([(int)$item]);
        } else {
            $stmt = $pdo->prepare('SELECT id_kelas FROM tb_kelas WHERE nama_kelas = ? LIMIT 1');
            $stmt->execute([$item]);
        }
        $id = $stmt->fetchColumn();
        if ($id !== false) $ids[] = (int)$id;
    }
    return $ids ? json_encode(array_values(array_unique($ids))) : null;
}

function importTeachersFromExcelFile($filePath) {
    global $pdo;
    
    ensureGuruImportSchema($pdo);

    try {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
        $worksheet = $spreadsheet->getActiveSheet();
        $rows = $worksheet->toArray();
        
        // Skip header row
        array_shift($rows);
        
        $rowCount = 0;
        $duplicateCount = 0;
        $errors = [];
        $seenNuptk = [];
        
        foreach ($rows as $index => $row) {
            // Minimal 6 kolom (format lama). Format baru +1: Pendidikan sebelum Password.
            if (count($row) >= 6) {
                $nama_guru = trim((string)($row[0] ?? ''));
                $nuptk = trim((string)($row[1] ?? ''));
                $tempat_lahir = trim((string)($row[2] ?? ''));
                $tanggal_lahir = trim((string)($row[3] ?? ''));
                $tanggal_lahir = normalizeGuruImportDate($tanggal_lahir);
                // Format impor guru wajib satu karakter: L atau P.
                $jenis_kelamin = strtoupper(trim((string)($row[4] ?? '')));
                if ($jenis_kelamin !== '' && !in_array($jenis_kelamin, ['L', 'P'], true)) {
                    $errors[] = "Row " . ($index + 2) . ": Jenis Kelamin harus diisi L atau P";
                    continue;
                }
                $pendidikan = normalizeGuruPendidikan(trim((string)($row[5] ?? '')));
                $tmt = normalizeGuruImportDate($row[6] ?? '');
                $mengajar = normalizeGuruImportClasses($row[7] ?? '');
                $password = trim((string)($row[8] ?? ''));
                // Kompatibel dengan format lama 6/7/8 kolom.
                if (count($row) === 6) {
                    $pendidikan = null;
                    $tmt = null;
                    $mengajar = null;
                    $password = trim((string)($row[5] ?? ''));
                } elseif (count($row) === 7) {
                    $password = trim((string)($row[6] ?? ''));
                    $tmt = null;
                    $mengajar = null;
                } elseif (count($row) === 8) {
                    $password = trim((string)($row[7] ?? ''));
                    $mengajar = null;
                }
                // wali_kelas is now managed in data kelas, so set to NULL
                $wali_kelas = NULL;
                
                // Validate required fields
                if (empty($nama_guru) || empty($nuptk)) {
                    $errors[] = "Row " . ($index + 2) . ": Missing required fields (Nama Guru or NUPTK)";
                    continue;
                }
                if (isset($seenNuptk[$nuptk])) {
                    $errors[] = "Row " . ($index + 2) . ": NUPTK " . $nuptk . " sama dengan baris " . $seenNuptk[$nuptk] . ". Gunakan NUPTK unik untuk setiap guru.";
                    continue;
                }
                $seenNuptk[$nuptk] = $index + 2;
                
                // Handle empty birth date - if tanggal_lahir is empty, set to NULL
                $tanggal_lahir_val = !empty($tanggal_lahir) ? $tanggal_lahir : NULL;
                $tempat_lahir_val = !empty($tempat_lahir) ? $tempat_lahir : NULL;
                
                // Password acak per guru bila kolom password kosong.
                $has_explicit_password = ($password !== '');
                $password_to_use = $has_explicit_password ? $password : generateGuruPassword();
                $hashed_password = hashPassword($password_to_use);
                $password_plain = $password_to_use; // Store plain text password
                
                // Check if teacher with same NUPTK already exists
                $checkStmt = $pdo->prepare("SELECT id_guru FROM tb_guru WHERE nuptk = ?");
                $checkStmt->execute([$nuptk]);
                $existingTeacher = $checkStmt->fetch();
                
                if ($existingTeacher) {
                    // Update existing teacher; generate kode guru bila record lama belum punya kode.
                    try {
                        $existingCodeStmt = $pdo->prepare("SELECT kode_guru FROM tb_guru WHERE id_guru = ? LIMIT 1");
                        $existingCodeStmt->execute([(int)$existingTeacher['id_guru']]);
                        $existingCode = trim((string)$existingCodeStmt->fetchColumn());
                        $kodeGuru = $existingCode !== '' ? $existingCode : generateNextKodeGuru($pdo);
                        if ($has_explicit_password) {
                            $updateStmt = $pdo->prepare("UPDATE tb_guru SET nama_guru=?, kode_guru=?, tempat_lahir=?, tanggal_lahir=?, jenis_kelamin=?, pendidikan=?, tmt=?, mengajar=?, wali_kelas=?, password=?, password_plain=? WHERE nuptk=?");
                            $updateStmt->execute([$nama_guru, $kodeGuru, $tempat_lahir_val, $tanggal_lahir_val, $jenis_kelamin, $pendidikan, $tmt, $mengajar, $wali_kelas, $hashed_password, $password_plain, $nuptk]);
                        } else {
                            $updateStmt = $pdo->prepare("UPDATE tb_guru SET nama_guru=?, kode_guru=?, tempat_lahir=?, tanggal_lahir=?, jenis_kelamin=?, pendidikan=?, tmt=?, mengajar=?, wali_kelas=? WHERE nuptk=?");
                            $updateStmt->execute([$nama_guru, $kodeGuru, $tempat_lahir_val, $tanggal_lahir_val, $jenis_kelamin, $pendidikan, $tmt, $mengajar, $wali_kelas, $nuptk]);
                        }
                        $rowCount++; // Count as updated/saved
                        $duplicateCount++; // Track duplicate records that were overwritten
                    } catch (PDOException $e) {
                        $errors[] = "Row " . ($index + 2) . ": " . $e->getMessage();
                    }
                } else {
                    // Insert guru baru dengan kode guru otomatis.
                    try {
                        $kodeGuru = generateNextKodeGuru($pdo);
                        $insertStmt = $pdo->prepare("INSERT INTO tb_guru (nama_guru, kode_guru, nuptk, tempat_lahir, tanggal_lahir, jenis_kelamin, pendidikan, tmt, mengajar, wali_kelas, password, password_plain) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $insertStmt->execute([$nama_guru, $kodeGuru, $nuptk, $tempat_lahir_val, $tanggal_lahir_val, $jenis_kelamin, $pendidikan, $tmt, $mengajar, $wali_kelas, $hashed_password, $password_plain]);
                        $rowCount++;
                    } catch (PDOException $e) {
                        $errors[] = "Row " . ($index + 2) . ": " . $e->getMessage();
                    }
                }
            }
        }
        
        // Count failed rows from errors array
        $failedCount = count($errors);
        
        return [
            'success' => true,
            'imported_rows' => $rowCount,
            'duplicate_rows' => $duplicateCount,
            'failed_rows' => $failedCount,
            'errors' => $errors
        ];
    } catch (Exception $e) {
        return [
            'success' => false,
            'message' => 'Error reading Excel file: ' . $e->getMessage()
        ];
    }
}

/**
 * Import students from Excel using PhpSpreadsheet
 */
function importStudentsFromExcelFile($filePath) {
    global $pdo;
    ensureStudentPasswordColumns($pdo);
    
    try {
        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
        $worksheet = $spreadsheet->getActiveSheet();
        $rows = $worksheet->toArray();
        
        // Skip header row
        array_shift($rows);
        
        $rowCount = 0;
        $updatedCount = 0;
        $errors = [];
        
        foreach ($rows as $index => $row) {
            if (count($row) >= 7) { // 7 columns: nama_siswa, nisn, jenis_kelamin, tempat_lahir, tanggal_lahir, wali, id_kelas
                $is_empty = true;
                foreach ($row as $cell) {
                    if (trim((string)($cell ?? '')) !== '') { $is_empty = false; break; }
                }
                if ($is_empty) continue;
                $nama_siswa = trim((string)($row[0] ?? ''));
                $nisn = normalizeNisnFromImportCell($row[1] ?? '');
                $jenis_kelamin = trim((string)($row[2] ?? ''));
                $jenis_kelamin = normalizeGender($jenis_kelamin);
                $tempat_lahir = trim((string)($row[3] ?? ''));
                $tanggal_lahir = trim((string)($row[4] ?? ''));
                $tanggal_lahir_db = normalizeDateForImport($tanggal_lahir);
                $wali = trim((string)($row[5] ?? ''));
                $id_kelas = trim((string)($row[6] ?? ''));
                
                // Validate required fields
                if (empty($nama_siswa) || empty($nisn) || empty($id_kelas)) {
                    $errors[] = "Row " . ($index + 2) . ": Missing required fields (Nama Siswa, NISN, or ID Kelas)";
                    continue;
                }
                
                // Validate jenis_kelamin value
                if (!empty($jenis_kelamin) && $jenis_kelamin !== 'L' && $jenis_kelamin !== 'P') {
                    $errors[] = "Row " . ($index + 2) . ": Jenis Kelamin must be 'L' or 'P'";
                    continue;
                }
                
                $existingId = findStudentIdForImportDuplicate($pdo, $nisn, $nama_siswa, $tanggal_lahir_db, $wali, $id_kelas);
                
                if ($existingId !== null) {
                    // Update existing student (satu baris, hindari sisip ganda walau pola nisn di DB beda dengan sel Excel)
                    try {
                        $updateStmt = $pdo->prepare(
                            'UPDATE tb_siswa SET nama_siswa=?, nisn=?, jenis_kelamin=?, tempat_lahir=?, tanggal_lahir=?, wali=?, id_kelas=? WHERE id_siswa=?'
                        );
                        $updateStmt->execute(
                            [$nama_siswa, $nisn, $jenis_kelamin ?: null, $tempat_lahir, $tanggal_lahir_db, $wali, $id_kelas, $existingId]
                        );
                        $rowCount++;
                        $updatedCount++;
                    } catch (PDOException $e) {
                        $errors[] = "Row " . ($index + 2) . ": " . $e->getMessage();
                    }
                } else {
                    // Insert new student
                    try {
                        $plain_password = generateStudentPassword();
                        $stmt = $pdo->prepare("INSERT INTO tb_siswa (nama_siswa, nisn, password, password_plain, jenis_kelamin, tempat_lahir, tanggal_lahir, tanggal_masuk, wali, id_kelas) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        $stmt->execute([$nama_siswa, $nisn, hashPassword($plain_password), $plain_password, $jenis_kelamin ?: null, $tempat_lahir, $tanggal_lahir_db, date('Y-m-d'), $wali, $id_kelas]);
                        $rowCount++;
                    } catch (PDOException $e) {
                        $errors[] = "Row " . ($index + 2) . ": " . $e->getMessage();
                    }
                }
            }
        }
        
        return [
            'success' => true,
            'imported_rows' => $rowCount,
            'updated_rows' => $updatedCount,
            'errors' => $errors
        ];
    } catch (Exception $e) {
        return [
            'success' => false,
            'message' => 'Error reading Excel file: ' . $e->getMessage()
        ];
    }
}

/**
 * Import teachers from CSV
 */
function importTeachersFromCSV($filePath) {
    global $pdo;
    
    ensureTbGuruPendidikanColumn($pdo);

    $handle = fopen($filePath, "r");
    if (!$handle) {
        return [
            'success' => false,
            'message' => 'Could not open CSV file.'
        ];
    }
    
    $rowCount = 0;
    $duplicateCount = 0;
    $errors = [];
    
    // Skip header row
    fgetcsv($handle);
    
    while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
        if (count($data) >= 6) {
            $nama_guru = trim((string)($data[0] ?? ''));
            $nuptk = trim((string)($data[1] ?? ''));
            $tempat_lahir = trim((string)($data[2] ?? ''));
            $tanggal_lahir = trim((string)($data[3] ?? ''));
            $jenis_kelamin = trim((string)($data[4] ?? ''));
            if (count($data) >= 7) {
                $pendidikan = normalizeGuruPendidikan(trim((string)($data[5] ?? '')));
                $tmt = !empty(trim((string)($data[6] ?? ''))) ? trim((string)($data[6])) : null;
                if (count($data) >= 8) {
                    $password = trim((string)($data[7] ?? ''));
                } else {
                    $password = trim((string)($data[6] ?? ''));
                    $tmt = null;
                }
            } else {
                $pendidikan = null;
                $tmt = null;
                $password = trim((string)($data[5] ?? ''));
            }
            // wali_kelas is now managed in data kelas, so set to NULL
            $wali_kelas = NULL;
            
            // Validate required fields
            if (empty($nama_guru) || empty($nuptk)) {
                $errors[] = "Row " . ($rowCount + 2) . ": Missing required fields (Nama Guru or NUPTK)";
                continue;
            }
            
            // Handle empty birth date - if tanggal_lahir is empty, set to NULL
            $tanggal_lahir_val = !empty($tanggal_lahir) ? $tanggal_lahir : NULL;
            $tempat_lahir_val = !empty($tempat_lahir) ? $tempat_lahir : NULL;
            
            // Password acak per guru bila kolom password kosong.
            $has_explicit_password = ($password !== '');
            $password_to_use = $has_explicit_password ? $password : generateGuruPassword();
            $hashed_password = hashPassword($password_to_use);
            $password_plain = $password_to_use; // Store plain text password
            
            // Check if teacher with same NUPTK already exists
            $checkStmt = $pdo->prepare("SELECT id_guru FROM tb_guru WHERE nuptk = ?");
            $checkStmt->execute([$nuptk]);
            $existingTeacher = $checkStmt->fetch();
            
            if ($existingTeacher) {
                // Update existing teacher (overwrite duplicate); password lama dipertahankan jika kosong
                try {
                    if ($has_explicit_password) {
                        $updateStmt = $pdo->prepare("UPDATE tb_guru SET nama_guru=?, tempat_lahir=?, tanggal_lahir=?, jenis_kelamin=?, pendidikan=?, tmt=?, mengajar=?, wali_kelas=?, password=?, password_plain=? WHERE nuptk=?");
                        $updateStmt->execute([$nama_guru, $tempat_lahir_val, $tanggal_lahir_val, $jenis_kelamin, $pendidikan, $tmt, $mengajar, $wali_kelas, $hashed_password, $password_plain, $nuptk]);
                    } else {
                        $updateStmt = $pdo->prepare("UPDATE tb_guru SET nama_guru=?, tempat_lahir=?, tanggal_lahir=?, jenis_kelamin=?, pendidikan=?, tmt=?, wali_kelas=? WHERE nuptk=?");
                        $updateStmt->execute([$nama_guru, $tempat_lahir_val, $tanggal_lahir_val, $jenis_kelamin, $pendidikan, $tmt, $wali_kelas, $nuptk]);
                    }
                    $rowCount++; // Count as updated/saved
                    $duplicateCount++; // Track duplicate records that were overwritten
                } catch (PDOException $e) {
                    $errors[] = "Row " . ($rowCount + 2) . ": " . $e->getMessage();
                }
            } else {
                // Insert new teacher
                try {
                    $insertStmt = $pdo->prepare("INSERT INTO tb_guru (nama_guru, nuptk, tempat_lahir, tanggal_lahir, jenis_kelamin, pendidikan, tmt, mengajar, wali_kelas, password, password_plain) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                    $insertStmt->execute([$nama_guru, $nuptk, $tempat_lahir_val, $tanggal_lahir_val, $jenis_kelamin, $pendidikan, $tmt, $mengajar, $wali_kelas, $hashed_password, $password_plain]);
                    $rowCount++;
                } catch (PDOException $e) {
                    $errors[] = "Row " . ($rowCount + 2) . ": " . $e->getMessage();
                }
            }
        }
    }
    fclose($handle);
    
    return [
        'success' => true,
        'imported_rows' => $rowCount,
        'duplicate_rows' => $duplicateCount,
        'failed_rows' => count($errors),
        'errors' => $errors
    ];
}

/**
 * Import students from CSV
 */
function importStudentsFromCSV($filePath) {
    global $pdo;
    ensureStudentPasswordColumns($pdo);
    
    $handle = fopen($filePath, "r");
    if (!$handle) {
        return [
            'success' => false,
            'message' => 'Could not open CSV file.'
        ];
    }
    
    $rowCount = 0;
    $updatedCount = 0;
    $errors = [];
    
    // Skip header row
    fgetcsv($handle);
    
    while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
        if (count($data) >= 4) { // Assuming 4 columns: nama_siswa, nisn, jenis_kelamin, id_kelas
            $nama_siswa = trim($data[0]);
            $nisn = normalizeNisnFromImportCell($data[1]);
            $jenis_kelamin = trim($data[2]);
            $jenis_kelamin = normalizeGender($jenis_kelamin);
            $id_kelas = trim($data[3]);
            
            // Validate required fields
            if (empty($nama_siswa) || empty($nisn) || empty($id_kelas)) {
                $errors[] = "Row " . ($rowCount + 2) . ": Missing required fields (Nama Siswa, NISN, or ID Kelas)";
                continue;
            }
            
            // Validate jenis_kelamin value
            if (!empty($jenis_kelamin) && $jenis_kelamin !== 'L' && $jenis_kelamin !== 'P') {
                $errors[] = "Row " . ($rowCount + 2) . ": Jenis Kelamin must be 'L' or 'P'";
                continue;
            }
            
            $existingId = findStudentIdForImportDuplicate($pdo, $nisn, $nama_siswa, null, '', $id_kelas);
            
            if ($existingId !== null) {
                // Update existing student
                try {
                    $updateStmt = $pdo->prepare(
                        'UPDATE tb_siswa SET nama_siswa=?, nisn=?, jenis_kelamin=?, id_kelas=? WHERE id_siswa=?'
                    );
                    $updateStmt->execute([$nama_siswa, $nisn, $jenis_kelamin ?: null, $id_kelas, $existingId]);
                    $rowCount++;
                    $updatedCount++;
                } catch (PDOException $e) {
                    $errors[] = "Row " . ($rowCount + 2) . ": " . $e->getMessage();
                }
            } else {
                // Insert new student
                try {
                    $plain_password = generateStudentPassword();
                    $stmt = $pdo->prepare("INSERT INTO tb_siswa (nama_siswa, nisn, password, password_plain, jenis_kelamin, id_kelas, tanggal_masuk) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmt->execute([$nama_siswa, $nisn, hashPassword($plain_password), $plain_password, $jenis_kelamin ?: null, $id_kelas, date('Y-m-d')]);
                    $rowCount++;
                } catch (PDOException $e) {
                    $errors[] = "Row " . ($rowCount + 2) . ": " . $e->getMessage();
                }
            }
        } elseif (count($data) >= 2) { // Support for minimal columns
            $nama_siswa = trim($data[0]);
            $nisn = normalizeNisnFromImportCell($data[1]);
            $id_kelas = trim($data[2] ?? '');
            
            // Validate required fields
            if (empty($nama_siswa) || empty($nisn)) {
                $errors[] = "Row " . ($rowCount + 2) . ": Missing required fields (Nama Siswa or NISN)";
                continue;
            }
            
            $existingId = findStudentIdForImportDuplicate($pdo, $nisn, $nama_siswa, null, '', $id_kelas);
            
            if ($existingId !== null) {
                // Update existing student
                try {
                    $updateStmt = $pdo->prepare('UPDATE tb_siswa SET nama_siswa=?, nisn=?, id_kelas=? WHERE id_siswa=?');
                    $updateStmt->execute([$nama_siswa, $nisn, $id_kelas ?: null, $existingId]);
                    $rowCount++;
                    $updatedCount++;
                } catch (PDOException $e) {
                    $errors[] = "Row " . ($rowCount + 2) . ": " . $e->getMessage();
                }
            } else {
                // Insert new student
                try {
                    $plain_password = generateStudentPassword();
                    $stmt = $pdo->prepare("INSERT INTO tb_siswa (nama_siswa, nisn, password, password_plain, id_kelas) VALUES (?, ?, ?, ?, ?)");
                    $stmt->execute([$nama_siswa, $nisn, hashPassword($plain_password), $plain_password, $id_kelas ?: null]);
                    $rowCount++;
                } catch (PDOException $e) {
                    $errors[] = "Row " . ($rowCount + 2) . ": " . $e->getMessage();
                }
            }
        }
    }
    fclose($handle);
    
    return [
        'success' => true,
        'imported_rows' => $rowCount,
        'updated_rows' => $updatedCount,
        'errors' => $errors
    ];
}

/**
 * Handle file upload
 */
function handleFileUpload($fileKey) {
    $targetDir = __DIR__ . '/../uploads/';
    if (!is_dir($targetDir)) {
        mkdir($targetDir, 0755, true);
    }
    
    $targetFile = $targetDir . basename($_FILES[$fileKey]['name']);
    $uploadOk = 1;
    $fileType = strtolower(pathinfo($targetFile, PATHINFO_EXTENSION));
    
    // Check if file is a actual CSV/Excel file
    $check = $_FILES[$fileKey];
    if ($check['size'] > 5000000) { // 5MB max file size
        return ['success' => false, 'message' => 'Sorry, your file is too large.'];
    }
    
    // Allow certain file formats
    if ($fileType != "xlsx" && $fileType != "xls") {
        return ['success' => false, 'message' => 'Sorry, only XLS and XLSX files are allowed.'];
    }
    
    // Check if $uploadOk is set to 0 by an error
    if ($uploadOk == 0) {
        return ['success' => false, 'message' => 'Sorry, your file was not uploaded.'];
    } else {
        if (move_uploaded_file($_FILES[$fileKey]['tmp_name'], $targetFile)) {
            return ['success' => true, 'file_path' => $targetFile];
        } else {
            return ['success' => false, 'message' => 'Sorry, there was an error uploading your file.'];
        }
    }
}
?>
