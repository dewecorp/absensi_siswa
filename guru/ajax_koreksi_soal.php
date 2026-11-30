<?php
// guru/ajax_koreksi_soal.php
// Backend REST/AJAX API Terpadu Koreksi Soal & Penilaian SIMAD

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../config/koreksi_schema.php';
require_once __DIR__ . '/../config/koreksi_helper.php';

ensure_koreksi_schema($pdo);

// Handle download template langsung (bukan format json)
$action = trim((string)($_REQUEST['action'] ?? ''));
if ($action === 'download_template_word') {
    if (!isAuthorized(['guru', 'wali', 'admin', 'kepala_madrasah'])) {
        die("Akses ditolak.");
    }
    $file = KoreksiHelper::generateWordTemplate();
    header('Content-Description: File Transfer');
    header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
    header('Content-Disposition: attachment; filename="Template_Kunci_Jawaban_SIMAD.docx"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

if ($action === 'download_template_excel') {
    if (!isAuthorized(['guru', 'wali', 'admin', 'kepala_madrasah'])) {
        die("Akses ditolak.");
    }
    $file = KoreksiHelper::generateExcelTemplate();
    header('Content-Description: File Transfer');
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Template_Kunci_Jawaban_SIMAD.xlsx"');
    header('Expires: 0');
    header('Cache-Control: must-revalidate');
    header('Pragma: public');
    header('Content-Length: ' . filesize($file));
    readfile($file);
    exit;
}

// Untuk response JSON
header('Content-Type: application/json; charset=utf-8');

if (!isAuthorized(['guru', 'wali', 'admin', 'kepala_madrasah'])) {
    echo json_encode(['success' => false, 'message' => 'Sesi login telah berakhir atau akses ditolak.']);
    exit;
}

$user_level = getUserLevel();
$guru_id = getCurrentGuruId($pdo);
if ($guru_id <= 0 && isset($_SESSION['user_id'])) {
    $guru_id = (int)$_SESSION['user_id'];
}

// Cek wali kelas ID jika role wali
$wali_kelas_id = 0;
try {
    $stWali = $pdo->prepare("SELECT id_kelas FROM tb_kelas WHERE wali_kelas = ? OR wali_kelas = (SELECT nama_guru FROM tb_guru WHERE id_guru = ?)");
    $stWali->execute([$guru_id, $guru_id]);
    $wali_kelas_id = (int)$stWali->fetchColumn() ?: 0;
} catch (Throwable $e) {}

// Upload direktori
$upload_dir = __DIR__ . '/../uploads/koreksi_soal/';
if (!is_dir($upload_dir)) {
    @mkdir($upload_dir, 0777, true);
}

// Helper validasi hak akses per sesi
$checkSesiAuth = function(PDO $pdo, int $id_sesi, int $guru_id, string $user_level, int $wali_kelas_id): ?array {
    $stmt = $pdo->prepare("SELECT * FROM tb_koreksi_sesi WHERE id_sesi = ?");
    $stmt->execute([$id_sesi]);
    $sesi = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$sesi) return null;

    if ($user_level === 'admin' || $user_level === 'kepala_madrasah') {
        return $sesi;
    }
    if ((int)$sesi['id_guru'] === $guru_id) {
        return $sesi;
    }
    if ($wali_kelas_id > 0 && (int)$sesi['id_kelas'] === $wali_kelas_id) {
        return $sesi;
    }
    return null;
};

try {
    switch ($action) {

        // =====================================================================
        // 1. SIMPAN ATAU PERBARUI SESI KOREKSI
        // =====================================================================
        case 'save_sesi': {
            $id_sesi = (int)($_POST['id_sesi'] ?? 0);
            $judul = trim((string)($_POST['judul'] ?? ''));
            $id_mapel = !empty($_POST['id_mapel']) ? (int)$_POST['id_mapel'] : null;
            $id_kelas = !empty($_POST['id_kelas']) ? (int)$_POST['id_kelas'] : null;
            $tahun_ajaran = trim((string)($_POST['tahun_ajaran'] ?? '2025/2026'));
            $semester = trim((string)($_POST['semester'] ?? 'Semester 1'));
            $tanggal_ujian = !empty($_POST['tanggal_ujian']) ? $_POST['tanggal_ujian'] : date('Y-m-d');
            $jenis_asesmen = trim((string)($_POST['jenis_asesmen'] ?? 'Ulangan Harian'));
            $kode_paket = !empty($_POST['kode_paket']) ? trim((string)$_POST['kode_paket']) : null;
            $jumlah_soal = max(1, min(100, (int)($_POST['jumlah_soal'] ?? 20)));
            $jumlah_opsi = max(3, min(6, (int)($_POST['jumlah_opsi'] ?? 4)));
            $skala_nilai = floatval($_POST['skala_nilai'] ?? 100);
            $bobot_benar = floatval($_POST['bobot_benar'] ?? 1);
            $bobot_salah = floatval($_POST['bobot_salah'] ?? 0);
            $bobot_kosong = floatval($_POST['bobot_kosong'] ?? 0);
            $kkm = floatval($_POST['kkm'] ?? 75);
            $keterangan = trim((string)($_POST['keterangan'] ?? ''));

            if ($judul === '') {
                echo json_encode(['success' => false, 'message' => 'Nama / Judul ujian wajib diisi.']);
                exit;
            }

            // Komposisi & Fleksibilitas Jenis Soal
            $komposisi_raw = $_POST['komposisi_soal'] ?? null;
            $komposisi_data = [];
            if (!empty($komposisi_raw)) {
                if (is_string($komposisi_raw)) {
                    $komposisi_data = json_decode($komposisi_raw, true) ?: [];
                } elseif (is_array($komposisi_raw)) {
                    $komposisi_data = $komposisi_raw;
                }
            }

            // Hitung total soal & total skor dari komposisi jika dipilih
            $hitung_soal_komposisi = 0;
            $generated_butir = [];
            if (!empty($komposisi_data)) {
                $noUrut = 1;
                foreach ($komposisi_data as $jKey => $jConf) {
                    $aktif = !empty($jConf['aktif']);
                    $jml = max(0, (int)($jConf['jumlah'] ?? 0));
                    $skorPerItem = (float)($jConf['skor'] ?? 1);
                    if ($aktif && $jml > 0) {
                        $hitung_soal_komposisi += $jml;
                        for ($k = 1; $k <= $jml; $k++) {
                            $metodeKoreksi = ($jKey === 'essay' ? 'manual' : ($jKey === 'isian' ? 'semi_otomatis' : 'omr'));
                            $metodePenilaian = ($jKey === 'pg_kompleks' || $jKey === 'menjodohkan' ? 'parsial' : 'penuh');
                            $defaultKunci = ($jKey === 'pg' ? 'A' : '');

                            $generated_butir[] = [
                                'nomor_soal' => $noUrut++,
                                'jenis_soal' => $jKey,
                                'pertanyaan' => '',
                                'kunci_jawaban' => $defaultKunci,
                                'alternatif_jawaban' => '',
                                'bobot' => $skorPerItem,
                                'skor_maks' => $skorPerItem,
                                'metode_koreksi' => $metodeKoreksi,
                                'metode_penilaian' => $metodePenilaian,
                                'rubrik' => '',
                                'pasangan' => ''
                            ];
                        }
                    }
                }
            }

            if ($hitung_soal_komposisi > 0) {
                $jumlah_soal = $hitung_soal_komposisi;
            }

            $komposisi_json = !empty($komposisi_data) ? json_encode($komposisi_data, JSON_UNESCAPED_UNICODE) : null;
            // Format kunci sederhana ringkas
            $kunci_jawaban_raw = $_POST['kunci_jawaban'] ?? [];
            if (is_string($kunci_jawaban_raw)) {
                $decoded = json_decode($kunci_jawaban_raw, true);
                if (is_array($decoded)) {
                    $kunci_jawaban_raw = $decoded;
                } else {
                    $arr = [];
                    $letters = str_split(strtoupper(preg_replace('/[^A-F]/', '', $kunci_jawaban_raw)));
                    foreach ($letters as $idx => $char) {
                        $arr[$idx + 1] = $char;
                    }
                    $kunci_jawaban_raw = $arr;
                }
            }

            $kunci_final = [];
            for ($i = 1; $i <= $jumlah_soal; $i++) {
                $ans = strtoupper(trim((string)($kunci_jawaban_raw[$i] ?? $kunci_jawaban_raw[(string)$i] ?? '')));
                $kunci_final[$i] = $ans;
            }
            $kunci_json = json_encode($kunci_final, JSON_UNESCAPED_UNICODE);

            if ($id_sesi > 0) {
                $sesiOld = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
                if (!$sesiOld) {
                    echo json_encode(['success' => false, 'message' => 'Anda tidak memiliki hak untuk mengedit ujian ini.']);
                    exit;
                }

                $stmt = $pdo->prepare("
                    UPDATE tb_koreksi_sesi SET
                        judul = ?, id_mapel = ?, id_kelas = ?, tahun_ajaran = ?,
                        semester = ?, tanggal_ujian = ?, jenis_asesmen = ?, kode_paket = ?,
                        jumlah_soal = ?, jumlah_opsi = ?, kunci_jawaban = ?,
                        komposisi_soal = ?,
                        skala_nilai = ?, bobot_benar = ?, bobot_salah = ?, bobot_kosong = ?,
                        kkm = ?, keterangan = ?, updated_at = NOW()
                    WHERE id_sesi = ?
                ");
                $stmt->execute([
                    $judul, $id_mapel, $id_kelas, $tahun_ajaran,
                    $semester, $tanggal_ujian, $jenis_asesmen, $kode_paket,
                    $jumlah_soal, $jumlah_opsi, $kunci_json,
                    $komposisi_json,
                    $skala_nilai, $bobot_benar, $bobot_salah, $bobot_kosong,
                    $kkm, $keterangan, $id_sesi
                ]);

                // Jika ada butir yang digenerate dari komposisi dan user meminta reset butir
                if (!empty($generated_butir) && !empty($_POST['apply_komposisi_items'])) {
                    $pdo->prepare("DELETE FROM tb_koreksi_soal WHERE id_sesi = ?")->execute([$id_sesi]);
                    $stInsSoal = $pdo->prepare("
                        INSERT INTO tb_koreksi_soal (id_sesi, nomor_soal, jenis_soal, kunci_jawaban, bobot, skor_maks, metode_koreksi, metode_penilaian, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    foreach ($generated_butir as $gb) {
                        $stInsSoal->execute([
                            $id_sesi,
                            $gb['nomor_soal'],
                            $gb['jenis_soal'],
                            $gb['kunci_jawaban'],
                            $gb['bobot'],
                            $gb['skor_maks'],
                            $gb['metode_koreksi'],
                            $gb['metode_penilaian']
                        ]);
                    }
                }

                KoreksiHelper::log($pdo, $id_sesi, null, "Memperbarui info sesi ujian $judul", $sesiOld, $_POST);

                echo json_encode(['success' => true, 'message' => 'Sesi ujian berhasil diperbarui.', 'id_sesi' => $id_sesi]);
            } else {
                $stmt = $pdo->prepare("
                    INSERT INTO tb_koreksi_sesi (
                        id_guru, judul, id_mapel, id_kelas, tahun_ajaran,
                        semester, tanggal_ujian, jenis_asesmen, kode_paket,
                        jumlah_soal, jumlah_opsi, kunci_jawaban, komposisi_soal,
                        skala_nilai, bobot_benar, bobot_salah, bobot_kosong,
                        kkm, keterangan, status, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Kunci Tersimpan', NOW())
                ");
                $stmt->execute([
                    $guru_id, $judul, $id_mapel, $id_kelas, $tahun_ajaran,
                    $semester, $tanggal_ujian, $jenis_asesmen, $kode_paket,
                    $jumlah_soal, $jumlah_opsi, $kunci_json, $komposisi_json,
                    $skala_nilai, $bobot_benar, $bobot_salah, $bobot_kosong,
                    $kkm, $keterangan
                ]);
                $new_id = (int)$pdo->lastInsertId();

                // Generate butir soal di tb_koreksi_soal sesuai komposisi jika ada
                $stInsSoal = $pdo->prepare("
                    INSERT INTO tb_koreksi_soal (id_sesi, nomor_soal, jenis_soal, kunci_jawaban, bobot, skor_maks, metode_koreksi, metode_penilaian, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                if (!empty($generated_butir)) {
                    foreach ($generated_butir as $gb) {
                        $stInsSoal->execute([
                            $new_id,
                            $gb['nomor_soal'],
                            $gb['jenis_soal'],
                            $gb['kunci_jawaban'],
                            $gb['bobot'],
                            $gb['skor_maks'],
                            $gb['metode_koreksi'],
                            $gb['metode_penilaian']
                        ]);
                    }
                } else {
                    for ($i = 1; $i <= $jumlah_soal; $i++) {
                        $k = $kunci_final[$i] ?? '';
                        $stInsSoal->execute([$new_id, $i, 'pg', $k, $bobot_benar, $bobot_benar, 'omr', 'penuh']);
                    }
                }

                KoreksiHelper::log($pdo, $new_id, null, "Membuat sesi ujian baru $judul");

                echo json_encode(['success' => true, 'message' => 'Sesi ujian baru berhasil dibuat.', 'id_sesi' => $new_id]);
            }
            break;
        }

        // =====================================================================
        // 2. AMBIL DETAIL SESI KOREKSI & DAFTAR SOAL
        // =====================================================================
        case 'get_sesi': {
            $id_sesi = (int)($_GET['id_sesi'] ?? 0);
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Ujian tidak ditemukan atau akses ditolak.']);
                exit;
            }

            // Ambil nama mapel & kelas
            $stExtra = $pdo->prepare("
                SELECT m.nama_mapel, k.nama_kelas, g.nama_guru
                FROM tb_koreksi_sesi s
                LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = s.id_mapel
                LEFT JOIN tb_kelas k ON k.id_kelas = s.id_kelas
                LEFT JOIN tb_guru g ON g.id_guru = s.id_guru
                WHERE s.id_sesi = ?
            ");
            $stExtra->execute([$id_sesi]);
            $extra = $stExtra->fetch(PDO::FETCH_ASSOC);
            $sesi = array_merge($sesi, $extra ?: []);

            // Ambil daftar butir soal
            $stSoal = $pdo->prepare("SELECT * FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
            $stSoal->execute([$id_sesi]);
            $soal_list = $stSoal->fetchAll(PDO::FETCH_ASSOC);

            // Jika tb_koreksi_soal masih kosong, bangun dari kunci_jawaban ringkas
            if (empty($soal_list)) {
                $kunciArr = json_decode($sesi['kunci_jawaban'] ?? '{}', true) ?: [];
                $soal_list = [];
                for ($i = 1; $i <= (int)$sesi['jumlah_soal']; $i++) {
                    $k = $kunciArr[$i] ?? $kunciArr[(string)$i] ?? '';
                    $soal_list[] = [
                        'id_soal' => 0,
                        'id_sesi' => $id_sesi,
                        'nomor_soal' => $i,
                        'jenis_soal' => 'pg',
                        'pertanyaan' => '',
                        'kunci_jawaban' => $k,
                        'alternatif_jawaban' => '',
                        'bobot' => (float)$sesi['bobot_benar'],
                        'skor_maks' => (float)$sesi['bobot_benar'],
                        'metode_koreksi' => 'omr',
                        'metode_penilaian' => 'penuh',
                        'rubrik' => '',
                        'pasangan' => '',
                        'is_dibatalkan' => 0
                    ];
                }
            }

            echo json_encode(['success' => true, 'data' => $sesi, 'soal' => $soal_list]);
            break;
        }

        // =====================================================================
        // 3. SIMPAN DAFTAR BUTIR SOAL & KUNCI LENGKAP
        // =====================================================================
        case 'save_soal_kunci': {
            $id_sesi = (int)($_POST['id_sesi'] ?? 0);
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Ujian tidak ditemukan atau akses ditolak.']);
                exit;
            }

            $items = $_POST['items'] ?? [];
            if (is_string($items)) {
                $items = json_decode($items, true) ?: [];
            }

            if (empty($items)) {
                echo json_encode(['success' => false, 'message' => 'Data butir soal tidak boleh kosong.']);
                exit;
            }

            $pdo->beginTransaction();
            try {
                // Hapus butir soal lama untuk sesi ini
                $pdo->prepare("DELETE FROM tb_koreksi_soal WHERE id_sesi = ?")->execute([$id_sesi]);

                $stIns = $pdo->prepare("
                    INSERT INTO tb_koreksi_soal (
                        id_sesi, nomor_soal, jenis_soal, pertanyaan,
                        kunci_jawaban, alternatif_jawaban, bobot, skor_maks,
                        metode_koreksi, metode_penilaian, rubrik, pasangan,
                        aturan_pencocokan, is_dibatalkan, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                $kunciSimple = [];
                $jumlahSoal = 0;

                foreach ($items as $item) {
                    $no = (int)($item['nomor_soal'] ?? 0);
                    if ($no <= 0) continue;

                    $jenis = $item['jenis_soal'] ?? 'pg';
                    $pertanyaan = trim((string)($item['pertanyaan'] ?? ''));
                    $kunci = trim((string)($item['kunci_jawaban'] ?? ''));
                    $alt = trim((string)($item['alternatif_jawaban'] ?? ''));
                    $bobot = (float)($item['bobot'] ?? 1.0);
                    $skorMaks = (float)($item['skor_maks'] ?? $bobot);
                    $metodeKoreksi = $item['metode_koreksi'] ?? 'omr';
                    $metodePenilaian = $item['metode_penilaian'] ?? 'penuh';
                    $rubrik = trim((string)($item['rubrik'] ?? ''));
                    $pasangan = trim((string)($item['pasangan'] ?? ''));
                    $isBatal = !empty($item['is_dibatalkan']) ? 1 : 0;

                    if ($bobot <= 0) $bobot = 1.0;
                    if ($skorMaks <= 0) $skorMaks = $bobot;

                    $stIns->execute([
                        $id_sesi, $no, $jenis, $pertanyaan,
                        $kunci, $alt, $bobot, $skorMaks,
                        $metodeKoreksi, $metodePenilaian, $rubrik, $pasangan,
                        $item['aturan_pencocokan'] ?? null, $isBatal
                    ]);

                    $kunciSimple[$no] = $kunci;
                    $jumlahSoal = max($jumlahSoal, $no);
                }

                // Update info sesi: jumlah_soal dan kunci_jawaban summary
                $pdo->prepare("
                    UPDATE tb_koreksi_sesi 
                    SET jumlah_soal = ?, kunci_jawaban = ?, status = 'Kunci Tersimpan', updated_at = NOW() 
                    WHERE id_sesi = ?
                ")->execute([$jumlahSoal, json_encode($kunciSimple, JSON_UNESCAPED_UNICODE), $id_sesi]);

                KoreksiHelper::log($pdo, $id_sesi, null, "Menyimpan $jumlahSoal butir soal dan kunci jawaban");
                $pdo->commit();

                echo json_encode([
                    'success' => true,
                    'message' => 'Semua butir soal dan kunci jawaban berhasil disimpan.',
                    'jumlah_soal' => $jumlahSoal
                ]);
            } catch (Throwable $e) {
                $pdo->rollBack();
                echo json_encode(['success' => false, 'message' => 'Gagal menyimpan kunci: ' . $e->getMessage()]);
            }
            break;
        }

        // =====================================================================
        // 4. IMPORT KUNCI DARI MICROSOFT WORD (.DOCX) - PRIORITAS UTAMA
        // =====================================================================
        case 'import_word': {
            if (!isset($_FILES['file_word']) || $_FILES['file_word']['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['success' => false, 'message' => 'Silakan pilih file Word (.docx) yang akan diupload.']);
                exit;
            }

            $fileName = $_FILES['file_word']['name'];
            $fileTmp = $_FILES['file_word']['tmp_name'];
            $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            if ($fileExt !== 'docx') {
                echo json_encode(['success' => false, 'message' => 'Format file harus Microsoft Word (.docx).']);
                exit;
            }

            try {
                $extracted = KoreksiHelper::parseDocx($fileTmp);
                if (empty($extracted)) {
                    echo json_encode([
                        'success' => false,
                        'message' => 'Tidak ada butir soal atau kunci jawaban yang berhasil diekstraksi dari dokumen Word. Gunakan template resmi SIMAD untuk hasil maksimal.'
                    ]);
                    exit;
                }

                echo json_encode([
                    'success' => true,
                    'message' => 'Berhasil membaca ' . count($extracted) . ' butir soal dari dokumen Word.',
                    'data' => $extracted
                ]);
            } catch (Throwable $e) {
                echo json_encode(['success' => false, 'message' => 'Gagal membaca Word: ' . $e->getMessage()]);
            }
            break;
        }

        // =====================================================================
        // 5. IMPORT KUNCI DARI EXCEL (.XLSX / .CSV)
        // =====================================================================
        case 'import_excel': {
            if (!isset($_FILES['file_excel']) || $_FILES['file_excel']['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['success' => false, 'message' => 'Silakan pilih file Excel (.xlsx/.csv) yang akan diupload.']);
                exit;
            }

            $fileTmp = $_FILES['file_excel']['tmp_name'];
            try {
                $extracted = KoreksiHelper::parseExcel($fileTmp);
                if (empty($extracted)) {
                    echo json_encode(['success' => false, 'message' => 'Tidak ada butir soal yang terbaca dari file Excel.']);
                    exit;
                }

                echo json_encode([
                    'success' => true,
                    'message' => 'Berhasil membaca ' . count($extracted) . ' butir soal dari file Excel.',
                    'data' => $extracted
                ]);
            } catch (Throwable $e) {
                echo json_encode(['success' => false, 'message' => 'Gagal membaca Excel: ' . $e->getMessage()]);
            }
            break;
        }

        // =====================================================================
        // 5B. IMPORT KUNCI DARI DOKUMEN PDF (.PDF)
        // =====================================================================
        case 'import_pdf': {
            // Cek jika teks sudah diekstrak oleh client-side PDF.js
            $clientText = trim((string)($_POST['text_content'] ?? ''));
            if ($clientText !== '') {
                try {
                    $extracted = KoreksiHelper::parseTextLinesToItems($clientText);
                    if (empty($extracted)) {
                        echo json_encode(['success' => false, 'message' => 'Tidak ada butir soal yang dikenali dari teks PDF.']);
                        exit;
                    }
                    echo json_encode([
                        'success' => true,
                        'message' => 'Berhasil membaca ' . count($extracted) . ' butir soal dari dokumen PDF.',
                        'data' => $extracted
                    ]);
                    exit;
                } catch (Throwable $e) {
                    echo json_encode(['success' => false, 'message' => 'Gagal memproses teks PDF: ' . $e->getMessage()]);
                    exit;
                }
            }

            // Jika upload file PDF langsung
            if (!isset($_FILES['file_pdf']) || $_FILES['file_pdf']['error'] !== UPLOAD_ERR_OK) {
                echo json_encode(['success' => false, 'message' => 'Silakan pilih file dokumen PDF (.pdf) yang akan diupload.']);
                exit;
            }

            $fileName = $_FILES['file_pdf']['name'];
            $fileTmp = $_FILES['file_pdf']['tmp_name'];
            $fileExt = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

            if ($fileExt !== 'pdf') {
                echo json_encode(['success' => false, 'message' => 'Format file harus dokumen PDF (.pdf).']);
                exit;
            }

            try {
                $extracted = KoreksiHelper::parsePdf($fileTmp);
                if (empty($extracted)) {
                    echo json_encode(['success' => false, 'message' => 'Tidak ada butir soal yang berhasil diekstraksi dari PDF.']);
                    exit;
                }

                echo json_encode([
                    'success' => true,
                    'message' => 'Berhasil membaca ' . count($extracted) . ' butir soal dari dokumen PDF.',
                    'data' => $extracted
                ]);
            } catch (Throwable $e) {
                echo json_encode(['success' => false, 'message' => 'Gagal membaca PDF: ' . $e->getMessage()]);
            }
            break;
        }

        // =====================================================================
        // 6. SIMPAN HASIL SCAN LEMBAR SISWA & EVALUASI OTOMATIS
        // =====================================================================
        case 'save_hasil_scan': {
            $id_sesi = (int)($_POST['id_sesi'] ?? 0);
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Ujian tidak valid atau akses ditolak.']);
                exit;
            }

            // Ambil butir soal
            $stSoal = $pdo->prepare("SELECT * FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
            $stSoal->execute([$id_sesi]);
            $soalList = $stSoal->fetchAll(PDO::FETCH_ASSOC);

            if (empty($soalList)) {
                echo json_encode(['success' => false, 'message' => 'Kunci jawaban ujian belum disimpan. Atur kunci soal terlebih dahulu.']);
                exit;
            }

            $id_siswa = !empty($_POST['id_siswa']) ? (int)$_POST['id_siswa'] : null;
            $nomor_peserta = trim((string)($_POST['nomor_peserta'] ?? ''));
            $nama_peserta = trim((string)($_POST['nama_peserta'] ?? ''));
            $kelas_nama = trim((string)($_POST['kelas'] ?? ''));
            $metode_scan = trim((string)($_POST['metode_scan'] ?? 'kamera'));
            $confidence = floatval($_POST['confidence'] ?? 95);
            $catatan = trim((string)($_POST['catatan'] ?? ''));

            // Jawaban siswa dari request
            $raw_answers = $_POST['jawaban_siswa'] ?? [];
            if (is_string($raw_answers)) {
                $raw_answers = json_decode($raw_answers, true) ?: [];
            }

            // Coba identifikasi siswa jika id_siswa belum terisi
            if (!$id_siswa && $nomor_peserta !== '') {
                $stS = $pdo->prepare("SELECT id_siswa, nama_siswa, id_kelas FROM tb_siswa WHERE nisn = ? LIMIT 1");
                $stS->execute([$nomor_peserta]);
                $findS = $stS->fetch(PDO::FETCH_ASSOC);
                if ($findS) {
                    $id_siswa = (int)$findS['id_siswa'];
                    if ($nama_peserta === '') $nama_peserta = $findS['nama_siswa'];
                }
            }

            // Simpan gambar scan jika ada
            $file_scan_name = null;
            if (!empty($_POST['image_base64'])) {
                $img_data = $_POST['image_base64'];
                if (preg_match('/^data:image\/(\w+);base64,/', $img_data, $type)) {
                    $img_data = substr($img_data, strpos($img_data, ',') + 1);
                    $type = strtolower($type[1]);
                    if (in_array($type, ['jpg', 'jpeg', 'png', 'webp'])) {
                        $binary = base64_decode($img_data);
                        if ($binary !== false) {
                            $file_scan_name = 'scan_' . $id_sesi . '_' . uniqid() . '.' . ($type === 'jpeg' ? 'jpg' : $type);
                            file_put_contents($upload_dir . $file_scan_name, $binary);
                        }
                    }
                }
            } elseif (isset($_FILES['file_scan']) && $_FILES['file_scan']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['file_scan']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'])) {
                    $file_scan_name = 'scan_' . $id_sesi . '_' . uniqid() . '.' . ($ext === 'jpeg' ? 'jpg' : $ext);
                    move_uploaded_file($_FILES['file_scan']['tmp_name'], $upload_dir . $file_scan_name);
                }
            }

            // Hitung evaluasi nilai menggunakan engine terpadu
            $eval = KoreksiHelper::evaluateAllAnswers($soalList, $raw_answers, [
                'skala_nilai' => (float)$sesi['skala_nilai']
            ]);

            $status_koreksi = ($eval['total_ganda'] > 0 || $confidence < 80) ? 'Perlu Cek' : 'Selesai';

            // Cek apakah siswa ini sudah pernah discan pada sesi ini
            $existing_id = 0;
            if ($id_siswa) {
                $stEx = $pdo->prepare("SELECT id_hasil, file_scan FROM tb_koreksi_hasil WHERE id_sesi = ? AND id_siswa = ?");
                $stEx->execute([$id_sesi, $id_siswa]);
                $exRow = $stEx->fetch(PDO::FETCH_ASSOC);
                if ($exRow) {
                    $existing_id = (int)$exRow['id_hasil'];
                    if (!$file_scan_name && !empty($exRow['file_scan'])) {
                        $file_scan_name = $exRow['file_scan'];
                    }
                }
            }

            if ($existing_id > 0) {
                $stmtUpd = $pdo->prepare("
                    UPDATE tb_koreksi_hasil SET
                        nomor_peserta = ?, nama_peserta = ?, kelas = ?,
                        jawaban_siswa = ?, detail_koreksi = ?,
                        total_benar = ?, total_salah = ?, total_kosong = ?, total_ganda = ?,
                        skor_diperoleh = ?, skor_maksimal = ?, nilai_akhir = ?,
                        file_scan = ?, metode_scan = ?, confidence = ?,
                        status_koreksi = ?, catatan = ?, is_verified = 1, updated_at = NOW()
                    WHERE id_hasil = ?
                ");
                $stmtUpd->execute([
                    $nomor_peserta, $nama_peserta, $kelas_nama,
                    json_encode($raw_answers, JSON_UNESCAPED_UNICODE),
                    json_encode($eval['detail_koreksi'], JSON_UNESCAPED_UNICODE),
                    $eval['total_benar'], $eval['total_salah'], $eval['total_kosong'], $eval['total_ganda'],
                    $eval['skor_diperoleh'], $eval['skor_maksimal'], $eval['nilai_akhir'],
                    $file_scan_name, $metode_scan, $confidence,
                    $status_koreksi, $catatan, $existing_id
                ]);
                $saved_id = $existing_id;
                KoreksiHelper::log($pdo, $id_sesi, $saved_id, "Memperbarui lembar scan siswa {$nama_peserta} (Nilai: {$eval['nilai_akhir']})");
            } else {
                $stmtIns = $pdo->prepare("
                    INSERT INTO tb_koreksi_hasil (
                        id_sesi, id_siswa, nomor_peserta, nama_peserta, kelas,
                        jawaban_siswa, detail_koreksi,
                        total_benar, total_salah, total_kosong, total_ganda,
                        skor_diperoleh, skor_maksimal, nilai_akhir,
                        file_scan, metode_scan, confidence, status_koreksi, catatan, is_verified, created_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())
                ");
                $stmtIns->execute([
                    $id_sesi, $id_siswa, $nomor_peserta, $nama_peserta, $kelas_nama,
                    json_encode($raw_answers, JSON_UNESCAPED_UNICODE),
                    json_encode($eval['detail_koreksi'], JSON_UNESCAPED_UNICODE),
                    $eval['total_benar'], $eval['total_salah'], $eval['total_kosong'], $eval['total_ganda'],
                    $eval['skor_diperoleh'], $eval['skor_maksimal'], $eval['nilai_akhir'],
                    $file_scan_name, $metode_scan, $confidence,
                    $status_koreksi, $catatan
                ]);
                $saved_id = (int)$pdo->lastInsertId();
                KoreksiHelper::log($pdo, $id_sesi, $saved_id, "Menyimpan lembar scan siswa {$nama_peserta} (Nilai: {$eval['nilai_akhir']})");
            }

            echo json_encode([
                'success' => true,
                'message' => 'Lembar jawaban berhasil dinilai dan disimpan.',
                'id_hasil' => $saved_id,
                'id_siswa' => $id_siswa,
                'nama_peserta' => $nama_peserta,
                'nilai_akhir' => $eval['nilai_akhir'],
                'total_benar' => $eval['total_benar'],
                'total_salah' => $eval['total_salah'],
                'total_kosong' => $eval['total_kosong'],
                'total_ganda' => $eval['total_ganda'],
                'detail_koreksi' => $eval['detail_koreksi'],
                'file_scan' => $file_scan_name
            ]);
            break;
        }

        // =====================================================================
        // 7. AMBIL DETAIL HASIL KOREKSI SISWA UNTUK VERIFIKASI / EDIT
        // =====================================================================
        case 'get_hasil_detail': {
            $id_hasil = (int)($_GET['id_hasil'] ?? 0);
            $stH = $pdo->prepare("
                SELECT h.*, s.judul, s.skala_nilai, s.kkm, s.id_kelas AS sesi_kelas,
                       sw.nama_siswa AS db_nama_siswa, sw.nisn AS db_nisn, k.nama_kelas AS db_kelas
                FROM tb_koreksi_hasil h
                JOIN tb_koreksi_sesi s ON s.id_sesi = h.id_sesi
                LEFT JOIN tb_siswa sw ON sw.id_siswa = h.id_siswa
                LEFT JOIN tb_kelas k ON k.id_kelas = sw.id_kelas
                WHERE h.id_hasil = ?
            ");
            $stH->execute([$id_hasil]);
            $hasil = $stH->fetch(PDO::FETCH_ASSOC);

            if (!$hasil) {
                echo json_encode(['success' => false, 'message' => 'Data hasil tidak ditemukan.']);
                exit;
            }

            // Ambil daftar butir soal
            $stSoal = $pdo->prepare("SELECT * FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
            $stSoal->execute([(int)$hasil['id_sesi']]);
            $soalList = $stSoal->fetchAll(PDO::FETCH_ASSOC);

            $hasil['jawaban_siswa'] = json_decode($hasil['jawaban_siswa'] ?? '{}', true) ?: [];
            $hasil['detail_koreksi'] = json_decode($hasil['detail_koreksi'] ?? '{}', true) ?: [];

            echo json_encode([
                'success' => true,
                'data' => $hasil,
                'soal' => $soalList
            ]);
            break;
        }

        // =====================================================================
        // 8. UPDATE MANUAL / VERIFIKASI JAWABAN & SKOR SISWA
        // =====================================================================
        case 'update_hasil_manual': {
            $id_hasil = (int)($_POST['id_hasil'] ?? 0);
            $stH = $pdo->prepare("SELECT * FROM tb_koreksi_hasil WHERE id_hasil = ?");
            $stH->execute([$id_hasil]);
            $hasilOld = $stH->fetch(PDO::FETCH_ASSOC);

            if (!$hasilOld) {
                echo json_encode(['success' => false, 'message' => 'Data hasil tidak ditemukan.']);
                exit;
            }

            $id_sesi = (int)$hasilOld['id_sesi'];
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
                exit;
            }

            $stSoal = $pdo->prepare("SELECT * FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
            $stSoal->execute([$id_sesi]);
            $soalList = $stSoal->fetchAll(PDO::FETCH_ASSOC);

            $id_siswa = !empty($_POST['id_siswa']) ? (int)$_POST['id_siswa'] : $hasilOld['id_siswa'];
            $nama_peserta = trim((string)($_POST['nama_peserta'] ?? $hasilOld['nama_peserta']));
            $nomor_peserta = trim((string)($_POST['nomor_peserta'] ?? $hasilOld['nomor_peserta']));

            $raw_answers = $_POST['jawaban_siswa'] ?? [];
            if (is_string($raw_answers)) {
                $raw_answers = json_decode($raw_answers, true) ?: [];
            }

            // Evaluasi ulang
            $eval = KoreksiHelper::evaluateAllAnswers($soalList, $raw_answers, [
                'skala_nilai' => (float)$sesi['skala_nilai']
            ]);

            // Jika ada override skor essay / manual khusus dari form verifikasi
            if (!empty($_POST['skor_manual']) && is_array($_POST['skor_manual'])) {
                foreach ($_POST['skor_manual'] as $num => $customScore) {
                    $num = (int)$num;
                    if (isset($eval['detail_koreksi'][$num])) {
                        $cScore = max(0, floatval($customScore));
                        $maxS = $eval['detail_koreksi'][$num]['skor_maks'];
                        if ($cScore > $maxS) $cScore = $maxS;

                        // Sesuaikan selisih skor
                        $diff = $cScore - $eval['detail_koreksi'][$num]['skor'];
                        $eval['detail_koreksi'][$num]['skor'] = $cScore;
                        $eval['detail_koreksi'][$num]['status'] = ($cScore >= $maxS) ? 'benar' : ($cScore > 0 ? 'parsial' : 'salah');
                        $eval['skor_diperoleh'] += $diff;
                    }
                }
                // Hitung ulang nilai akhir
                $eval['nilai_akhir'] = $eval['skor_maksimal'] > 0 ? round(($eval['skor_diperoleh'] / $eval['skor_maksimal']) * (float)$sesi['skala_nilai'], 2) : 0;
            }

            $stmtUpd = $pdo->prepare("
                UPDATE tb_koreksi_hasil SET
                    id_siswa = ?, nama_peserta = ?, nomor_peserta = ?,
                    jawaban_siswa = ?, detail_koreksi = ?,
                    total_benar = ?, total_salah = ?, total_kosong = ?, total_ganda = ?,
                    skor_diperoleh = ?, skor_maksimal = ?, nilai_akhir = ?,
                    status_koreksi = 'Selesai', is_verified = 1, updated_at = NOW()
                WHERE id_hasil = ?
            ");
            $stmtUpd->execute([
                $id_siswa, $nama_peserta, $nomor_peserta,
                json_encode($raw_answers, JSON_UNESCAPED_UNICODE),
                json_encode($eval['detail_koreksi'], JSON_UNESCAPED_UNICODE),
                $eval['total_benar'], $eval['total_salah'], $eval['total_kosong'], $eval['total_ganda'],
                $eval['skor_diperoleh'], $eval['skor_maksimal'], $eval['nilai_akhir'],
                $id_hasil
            ]);

            KoreksiHelper::log($pdo, $id_sesi, $id_hasil, "Verifikasi & Koreksi Manual siswa {$nama_peserta} (Nilai: {$eval['nilai_akhir']})", $hasilOld);

            echo json_encode([
                'success' => true,
                'message' => 'Verifikasi dan koreksi berhasil disimpan.',
                'nilai_akhir' => $eval['nilai_akhir'],
                'detail_koreksi' => $eval['detail_koreksi']
            ]);
            break;
        }

        // =====================================================================
        // 9. HAPUS SATU HASIL KOREKSI SISWA
        // =====================================================================
        case 'delete_hasil': {
            $id_hasil = (int)($_POST['id_hasil'] ?? 0);
            $stRow = $pdo->prepare("SELECT id_sesi, nama_peserta, file_scan FROM tb_koreksi_hasil WHERE id_hasil = ?");
            $stRow->execute([$id_hasil]);
            $row = $stRow->fetch(PDO::FETCH_ASSOC);

            if ($row) {
                $sesi = $checkSesiAuth($pdo, (int)$row['id_sesi'], $guru_id, $user_level, $wali_kelas_id);
                if (!$sesi) {
                    echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
                    exit;
                }

                if (!empty($row['file_scan']) && file_exists($upload_dir . $row['file_scan'])) {
                    @unlink($upload_dir . $row['file_scan']);
                }

                $pdo->prepare("DELETE FROM tb_koreksi_hasil WHERE id_hasil = ?")->execute([$id_hasil]);
                KoreksiHelper::log($pdo, (int)$row['id_sesi'], $id_hasil, "Menghapus hasil ujian siswa {$row['nama_peserta']}");
            }

            echo json_encode(['success' => true, 'message' => 'Hasil koreksi berhasil dihapus.']);
            break;
        }

        // =====================================================================
        // 10. HAPUS SESI UJIAN
        // =====================================================================
        case 'delete_sesi': {
            $id_sesi = (int)($_POST['id_sesi'] ?? 0);
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Akses ditolak atau ujian tidak ditemukan.']);
                exit;
            }

            // Hapus file scan disk
            $stF = $pdo->prepare("SELECT file_scan FROM tb_koreksi_hasil WHERE id_sesi = ?");
            $stF->execute([$id_sesi]);
            $files = $stF->fetchAll(PDO::FETCH_COLUMN);
            foreach ($files as $f) {
                if ($f && file_exists($upload_dir . $f)) {
                    @unlink($upload_dir . $f);
                }
            }

            KoreksiHelper::log($pdo, $id_sesi, null, "Menghapus sesi ujian {$sesi['judul']}", $sesi);
            $pdo->prepare("DELETE FROM tb_koreksi_log WHERE id_sesi = ?")->execute([$id_sesi]);
            $pdo->prepare("DELETE FROM tb_koreksi_hasil WHERE id_sesi = ?")->execute([$id_sesi]);
            $pdo->prepare("DELETE FROM tb_koreksi_soal WHERE id_sesi = ?")->execute([$id_sesi]);
            $pdo->prepare("DELETE FROM tb_koreksi_sesi WHERE id_sesi = ?")->execute([$id_sesi]);

            echo json_encode(['success' => true, 'message' => 'Sesi ujian beserta semua data koreksi berhasil dihapus.']);
            break;
        }

        // =====================================================================
        // 11. SINKRONISASI KE REKAP NILAI SIMAD
        // =====================================================================
        case 'sync_rekap': {
            $id_sesi = (int)($_POST['id_sesi'] ?? 0);
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
                exit;
            }

            $res = KoreksiHelper::syncToSimadGrades($pdo, $id_sesi);
            echo json_encode([
                'success' => true,
                'message' => "Berhasil menyinkronkan {$res['count']} nilai siswa ke {$res['target']} SIMAD!"
            ]);
            break;
        }

        // =====================================================================
        // 12. AMBIL ANALISIS BUTIR SOAL
        // =====================================================================
        case 'get_analisis_soal': {
            $id_sesi = (int)($_GET['id_sesi'] ?? 0);
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
                exit;
            }

            $analisis = KoreksiHelper::getAnalisisButirSoal($pdo, $id_sesi);
            echo json_encode(['success' => true, 'data' => $analisis]);
            break;
        }

        // =====================================================================
        // 13. DUPLIKASI SESI UJIAN
        // =====================================================================
        case 'duplicate_sesi': {
            $id_sesi = (int)($_POST['id_sesi'] ?? 0);
            $sesi = $checkSesiAuth($pdo, $id_sesi, $guru_id, $user_level, $wali_kelas_id);
            if (!$sesi) {
                echo json_encode(['success' => false, 'message' => 'Akses ditolak.']);
                exit;
            }

            $newJudul = $sesi['judul'] . ' (Salinan)';
            $stmtIns = $pdo->prepare("
                INSERT INTO tb_koreksi_sesi (
                    id_guru, judul, id_mapel, id_kelas, tahun_ajaran, semester, tanggal_ujian,
                    jenis_asesmen, kode_paket, jumlah_soal, jumlah_opsi, kunci_jawaban, soal_data,
                    skala_nilai, bobot_benar, bobot_salah, bobot_kosong, kkm, keterangan, status, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, CURDATE(), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Kunci Tersimpan', NOW())
            ");
            $stmtIns->execute([
                $guru_id, $newJudul, $sesi['id_mapel'], $sesi['id_kelas'], $sesi['tahun_ajaran'],
                $sesi['semester'], $sesi['jenis_asesmen'], $sesi['kode_paket'], $sesi['jumlah_soal'],
                $sesi['jumlah_opsi'], $sesi['kunci_jawaban'], $sesi['soal_data'], $sesi['skala_nilai'],
                $sesi['bobot_benar'], $sesi['bobot_salah'], $sesi['bobot_kosong'], $sesi['kkm'], $sesi['keterangan']
            ]);
            $newId = (int)$pdo->lastInsertId();

            // Duplikasi butir soal
            $stOldSoal = $pdo->prepare("SELECT * FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
            $stOldSoal->execute([$id_sesi]);
            $soals = $stOldSoal->fetchAll(PDO::FETCH_ASSOC);

            $stInsS = $pdo->prepare("
                INSERT INTO tb_koreksi_soal (
                    id_sesi, nomor_soal, jenis_soal, pertanyaan, kunci_jawaban, alternatif_jawaban,
                    bobot, skor_maks, metode_koreksi, metode_penilaian, rubrik, pasangan, aturan_pencocokan, is_dibatalkan, created_at
                ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            foreach ($soals as $s) {
                $stInsS->execute([
                    $newId, $s['nomor_soal'], $s['jenis_soal'], $s['pertanyaan'],
                    $s['kunci_jawaban'], $s['alternatif_jawaban'], $s['bobot'], $s['skor_maks'],
                    $s['metode_koreksi'], $s['metode_penilaian'], $s['rubrik'], $s['pasangan'],
                    $s['aturan_pencocokan'], 0
                ]);
            }

            KoreksiHelper::log($pdo, $newId, null, "Menduplikasi sesi dari ID #$id_sesi");

            echo json_encode([
                'success' => true,
                'message' => 'Ujian berhasil diduplikasi.',
                'new_id' => $newId
            ]);
            break;
        }

        default:
            echo json_encode(['success' => false, 'message' => 'Aksi tidak dikenali.']);
            break;
    }
} catch (Throwable $e) {
    echo json_encode(['success' => false, 'message' => 'Kesalahan server: ' . $e->getMessage()]);
}
