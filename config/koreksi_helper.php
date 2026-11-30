<?php
// config/koreksi_helper.php
// Helper Komprehensif: Word/Excel Parser, Scoring Engine, OMR & Sinkronisasi SIMAD

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/koreksi_schema.php';

if (file_exists(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

class KoreksiHelper {

    // =========================================================================
    // 1. AUDIT LOGGING
    // =========================================================================
    public static function log(PDO $pdo, int $id_sesi, ?int $id_hasil, string $aksi, $data_sebelum = null, $data_sesudah = null): void {
        try {
            $user_id = $_SESSION['user_id'] ?? 0;
            $role = $_SESSION['level'] ?? $_SESSION['role'] ?? 'guru';
            $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

            $stmt = $pdo->prepare("
                INSERT INTO tb_koreksi_log (id_sesi, id_hasil, id_user, role_user, aksi, data_sebelum, data_sesudah, ip_address, created_at)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
            ");
            $stmt->execute([
                $id_sesi,
                $id_hasil,
                (int)$user_id,
                (string)$role,
                $aksi,
                $data_sebelum !== null ? (is_string($data_sebelum) ? $data_sebelum : json_encode($data_sebelum, JSON_UNESCAPED_UNICODE)) : null,
                $data_sesudah !== null ? (is_string($data_sesudah) ? $data_sesudah : json_encode($data_sesudah, JSON_UNESCAPED_UNICODE)) : null,
                $ip
            ]);
        } catch (Throwable $e) {
            error_log("Gagal mencatat audit log: " . $e->getMessage());
        }
    }

    // =========================================================================
    // 2. PARSER MICROSOFT WORD (.DOCX) - PRIORITAS UTAMA
    // =========================================================================
    public static function parseDocx(string $filePath): array {
        if (!file_exists($filePath)) {
            throw new Exception("File dokumen tidak ditemukan.");
        }

        $zip = new ZipArchive();
        if ($zip->open($filePath) !== true) {
            throw new Exception("Gagal membuka file Word (.docx). Pastikan format file valid.");
        }

        $xmlIndex = $zip->locateName('word/document.xml');
        if ($xmlIndex === false) {
            $zip->close();
            throw new Exception("File bukan dokumen Word (.docx) yang valid (word/document.xml tidak ditemukan).");
        }

        $xmlData = $zip->getFromIndex($xmlIndex);
        $zip->close();

        if (empty($xmlData)) {
            throw new Exception("Isi dokumen Word kosong.");
        }

        $dom = new DOMDocument();
        // Supress XML warning
        libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xmlData);
        libxml_clear_errors();

        if (!$loaded) {
            throw new Exception("Gagal memproses struktur XML dokumen Word.");
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $items = [];

        // 1. Cek apakah ada tabel di dalam Word
        $tables = $xpath->query('//w:tbl');
        if ($tables && $tables->length > 0) {
            foreach ($tables as $tbl) {
                $rows = $xpath->query('.//w:tr', $tbl);
                $isHeader = true;
                $colMap = [];

                foreach ($rows as $tr) {
                    $cells = $xpath->query('.//w:tc', $tr);
                    $rowData = [];
                    foreach ($cells as $tc) {
                        $textNodes = $xpath->query('.//w:t', $tc);
                        $cellText = '';
                        foreach ($textNodes as $tn) {
                            $cellText .= $tn->nodeValue;
                        }
                        $rowData[] = trim(preg_replace('/\s+/', ' ', $cellText));
                    }

                    if (empty(array_filter($rowData))) {
                        continue;
                    }

                    // Deteksi baris header
                    if ($isHeader) {
                        $isHeader = false;
                        foreach ($rowData as $idx => $headerText) {
                            $hLower = strtolower($headerText);
                            if (preg_match('/(no|nomor)/i', $hLower)) $colMap['no'] = $idx;
                            elseif (preg_match('/(jenis|tipe)/i', $hLower)) $colMap['jenis'] = $idx;
                            elseif (preg_match('/(kunci|jawaban)/i', $hLower)) $colMap['kunci'] = $idx;
                            elseif (preg_match('/(alternatif|opsi|pasangan)/i', $hLower)) $colMap['alternatif'] = $idx;
                            elseif (preg_match('/(bobot)/i', $hLower)) $colMap['bobot'] = $idx;
                            elseif (preg_match('/(skor|nilai)/i', $hLower)) $colMap['skor'] = $idx;
                            elseif (preg_match('/(rubrik|kriteria|catatan)/i', $hLower)) $colMap['rubrik'] = $idx;
                            elseif (preg_match('/(soal|pertanyaan)/i', $hLower)) $colMap['pertanyaan'] = $idx;
                        }
                        continue;
                    }

                    // Ambil isi baris tabel
                    $no = isset($colMap['no'], $rowData[$colMap['no']]) ? (int)preg_replace('/[^0-9]/', '', $rowData[$colMap['no']]) : count($items) + 1;
                    if ($no <= 0) $no = count($items) + 1;

                    $jenisRaw = isset($colMap['jenis'], $rowData[$colMap['jenis']]) ? $rowData[$colMap['jenis']] : '';
                    $kunciRaw = isset($colMap['kunci'], $rowData[$colMap['kunci']]) ? $rowData[$colMap['kunci']] : ($rowData[1] ?? '');
                    $altRaw = isset($colMap['alternatif'], $rowData[$colMap['alternatif']]) ? $rowData[$colMap['alternatif']] : '';
                    $bobot = isset($colMap['bobot'], $rowData[$colMap['bobot']]) ? (float)str_replace(',', '.', preg_replace('/[^0-9.,]/', '', $rowData[$colMap['bobot']])) : 1.0;
                    $skorMaks = isset($colMap['skor'], $rowData[$colMap['skor']]) ? (float)str_replace(',', '.', preg_replace('/[^0-9.,]/', '', $rowData[$colMap['skor']])) : $bobot;
                    $rubrikRaw = isset($colMap['rubrik'], $rowData[$colMap['rubrik']]) ? $rowData[$colMap['rubrik']] : '';
                    $pertanyaan = isset($colMap['pertanyaan'], $rowData[$colMap['pertanyaan']]) ? $rowData[$colMap['pertanyaan']] : '';

                    if ($bobot <= 0) $bobot = 1.0;
                    if ($skorMaks <= 0) $skorMaks = $bobot;

                    $norm = self::normalizeItemData($no, $jenisRaw, $kunciRaw, $altRaw, $bobot, $skorMaks, $rubrikRaw, $pertanyaan);
                    $items[$norm['nomor_soal']] = $norm;
                }
            }
        }

        // 2. Jika tidak ada tabel atau tabel tidak menghasilkan butir soal, parse teks berbasis paragraf bernomor
        if (empty($items)) {
            $paragraphs = $xpath->query('//w:p');
            $fullLines = [];
            foreach ($paragraphs as $p) {
                $textNodes = $xpath->query('.//w:t', $p);
                $pText = '';
                foreach ($textNodes as $tn) {
                    $pText .= $tn->nodeValue;
                }
                $trimmed = trim(preg_replace('/\s+/', ' ', $pText));
                if ($trimmed !== '') {
                    $fullLines[] = $trimmed;
                }
            }

            $currentNo = 0;
            foreach ($fullLines as $line) {
                // Pola nomor: "1. A" atau "1) A" atau "1. Kunci: A, C" atau "No 1: B"
                if (preg_match('/^(?:No\.?\s*)?(\d+)[\.\)\:\-]\s*(.*)$/i', $line, $matches)) {
                    $currentNo = (int)$matches[1];
                    $content = trim($matches[2]);

                    // Ekstraksi info jika ada tag jenis atau rubrik
                    $jenis = 'pg';
                    $kunci = $content;
                    $alt = '';
                    $bobot = 1.0;
                    $rubrik = '';

                    // Cek format [Jenis: ...] atau (Essay) dsb
                    if (preg_match('/\[(.*?)\]|\((.*?)\)/', $kunci, $meta)) {
                        $metaTag = trim($meta[1] ?: $meta[2]);
                        $jenis = self::detectJenisSoal($metaTag);
                        $kunci = trim(str_replace($meta[0], '', $kunci));
                    }

                    // Cek jika ada label "Rubrik:"
                    if (stripos($kunci, 'rubrik:') !== false) {
                        $parts = explode('rubrik:', $kunci);
                        $kunci = trim($parts[0]);
                        $rubrik = trim($parts[1] ?? '');
                        $jenis = 'essay';
                    }

                    $norm = self::normalizeItemData($currentNo, $jenis, $kunci, $alt, $bobot, $bobot, $rubrik, '');
                    $items[$currentNo] = $norm;
                } elseif ($currentNo > 0 && isset($items[$currentNo])) {
                    // Sambungan rubrik atau penjelasan untuk nomor sebelumnya
                    if (stripos($line, 'rubrik') !== false || stripos($line, 'skor') !== false) {
                        $items[$currentNo]['rubrik'] .= ' ' . $line;
                        $items[$currentNo]['jenis_soal'] = 'essay';
                    }
                }
            }
        }

        ksort($items);
        return array_values($items);
    }

    // =========================================================================
    // 3. PARSER EXCEL (.XLSX / .CSV)
    // =========================================================================
    public static function parseExcel(string $filePath): array {
        if (!class_exists('\PhpOffice\PhpSpreadsheet\IOFactory')) {
            throw new Exception("PhpSpreadsheet library tidak tersedia.");
        }

        $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($filePath);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, true, true);

        $items = [];
        $isHeader = true;
        $colMap = [];

        foreach ($rows as $row) {
            $filtered = array_filter(array_map('trim', array_values($row)));
            if (empty($filtered)) continue;

            if ($isHeader) {
                $isHeader = false;
                foreach ($row as $colKey => $val) {
                    $vLower = strtolower(trim((string)$val));
                    if (preg_match('/(no|nomor)/i', $vLower)) $colMap['no'] = $colKey;
                    elseif (preg_match('/(jenis|tipe)/i', $vLower)) $colMap['jenis'] = $colKey;
                    elseif (preg_match('/(kunci)/i', $vLower)) $colMap['kunci'] = $colKey;
                    elseif (preg_match('/(alternatif|pasangan)/i', $vLower)) $colMap['alternatif'] = $colKey;
                    elseif (preg_match('/(bobot)/i', $vLower)) $colMap['bobot'] = $colKey;
                    elseif (preg_match('/(skor|nilai)/i', $vLower)) $colMap['skor'] = $colKey;
                    elseif (preg_match('/(rubrik|catatan)/i', $vLower)) $colMap['rubrik'] = $colKey;
                }
                continue;
            }

            $noVal = isset($colMap['no']) ? $row[$colMap['no']] : null;
            $no = (int)preg_replace('/[^0-9]/', '', (string)$noVal);
            if ($no <= 0) $no = count($items) + 1;

            $jenisRaw = isset($colMap['jenis']) ? (string)$row[$colMap['jenis']] : '';
            $kunciRaw = isset($colMap['kunci']) ? (string)$row[$colMap['kunci']] : '';
            $altRaw = isset($colMap['alternatif']) ? (string)$row[$colMap['alternatif']] : '';
            $bobotVal = isset($colMap['bobot']) ? (float)$row[$colMap['bobot']] : 1.0;
            $skorVal = isset($colMap['skor']) ? (float)$row[$colMap['skor']] : $bobotVal;
            $rubrikRaw = isset($colMap['rubrik']) ? (string)$row[$colMap['rubrik']] : '';

            $norm = self::normalizeItemData($no, $jenisRaw, $kunciRaw, $altRaw, $bobotVal, $skorVal, $rubrikRaw, '');
            $items[$norm['nomor_soal']] = $norm;
        }

        ksort($items);
        return array_values($items);
    }

    // =========================================================================
    // 3B. PARSER PDF BERBASIS TEKS (.PDF)
    // =========================================================================
    public static function parsePdf(string $filePath): array {
        if (!file_exists($filePath)) {
            throw new Exception("File PDF tidak ditemukan.");
        }

        $content = file_get_contents($filePath);
        if (empty($content)) {
            throw new Exception("File PDF kosong.");
        }

        $text = '';
        if (preg_match_all('/stream[\r\n]+(.*?)[\r\n]+endstream/s', $content, $matches)) {
            foreach ($matches[1] as $stream) {
                $uncompressed = @gzuncompress($stream);
                if ($uncompressed === false) {
                    $uncompressed = $stream;
                }

                // 1. Ekstrak teks dalam blok BT ... ET
                if (preg_match_all('/BT(.*?)ET/s', $uncompressed, $btBlocks)) {
                    foreach ($btBlocks[1] as $block) {
                        $blockText = '';
                        if (preg_match_all('/(?<!\\\\)\((.*?)(?<!\\\\)\)/s', $block, $strMatches)) {
                            foreach ($strMatches[1] as $s) {
                                $blockText .= stripcslashes($s);
                            }
                        } elseif (preg_match_all('/<([0-9a-fA-F]+)>/s', $block, $hexMatches)) {
                            foreach ($hexMatches[1] as $hex) {
                                $blockText .= @hex2bin($hex) ?: '';
                            }
                        }
                        if (trim($blockText) !== '') {
                            $text .= trim($blockText) . "\n";
                        }
                    }
                } else {
                    // Fallback jika tidak ada pembungkus BT/ET
                    if (preg_match_all('/(?<!\\\\)\((.*?)(?<!\\\\)\)/s', $uncompressed, $strMatches)) {
                        foreach ($strMatches[1] as $s) {
                            $text .= stripcslashes($s) . "\n";
                        }
                    }
                }
            }
        }

        if (trim($text) === '') {
            if (preg_match_all('/(?<!\\\\)\((.*?)(?<!\\\\)\)/s', $content, $plainMatches)) {
                foreach ($plainMatches[1] as $pt) {
                    $text .= stripcslashes($pt) . "\n";
                }
            }
        }

        if (trim($text) === '') {
            throw new Exception("Teks di dalam PDF tidak dapat terbaca otomatis (kemungkinan PDF berupa gambar pindaian murni). Silakan gunakan Word (.docx) atau Excel (.xlsx).");
        }

        return self::parseTextLinesToItems($text);
    }

    public static function parseTextLinesToItems(string $text): array {
        $lines = preg_split('/[\r\n]+/', $text);
        $items = [];
        $currentNo = 0;

        foreach ($lines as $line) {
            $line = trim(preg_replace('/\s+/', ' ', $line));
            if ($line === '') continue;

            if (preg_match('/^(?:No\.?\s*)?(\d+)[\.\)\:\-]\s*(.*)$/i', $line, $matches)) {
                $currentNo = (int)$matches[1];
                $content = trim($matches[2]);

                $jenis = 'pg';
                $kunci = $content;
                $alt = '';
                $bobot = 1.0;
                $rubrik = '';

                if (preg_match('/\[(.*?)\]|\((.*?)\)/', $kunci, $meta)) {
                    $metaTag = trim($meta[1] ?: $meta[2]);
                    $jenis = self::detectJenisSoal($metaTag);
                    $kunci = trim(str_replace($meta[0], '', $kunci));
                }

                if (stripos($kunci, 'rubrik:') !== false) {
                    $parts = explode('rubrik:', $kunci);
                    $kunci = trim($parts[0]);
                    $rubrik = trim($parts[1] ?? '');
                    $jenis = 'essay';
                }

                $norm = self::normalizeItemData($currentNo, $jenis, $kunci, $alt, $bobot, $bobot, $rubrik, '');
                $items[$currentNo] = $norm;
            } elseif ($currentNo > 0 && isset($items[$currentNo])) {
                if (stripos($line, 'rubrik') !== false || stripos($line, 'skor') !== false) {
                    $items[$currentNo]['rubrik'] .= ' ' . $line;
                    $items[$currentNo]['jenis_soal'] = 'essay';
                }
            }
        }

        ksort($items);
        return array_values($items);
    }

    // =========================================================================
    // 4. NORMALISASI & DETEKSI JENIS SOAL
    // =========================================================================
    public static function detectJenisSoal(string $str): string {
        $str = strtolower(trim($str));
        if (strpos($str, 'kompleks') !== false || strpos($str, 'pgk') !== false || strpos($str, 'ganda kompleks') !== false) {
            return 'pg_kompleks';
        }
        if (strpos($str, 'jodoh') !== false || strpos($str, 'matching') !== false || strpos($str, 'pasang') !== false) {
            return 'menjodohkan';
        }
        if (strpos($str, 'isi') !== false || strpos($str, 'singkat') !== false || strpos($str, 'isian') !== false) {
            return 'isian';
        }
        if (strpos($str, 'essay') !== false || strpos($str, 'uraian') !== false || strpos($str, 'rubrik') !== false) {
            return 'essay';
        }
        if (strpos($str, 'benar') !== false || strpos($str, 'salah') !== false || strpos($str, 'b/s') !== false || strpos($str, 'bs') !== false) {
            return 'benar_salah';
        }
        return 'pg';
    }

    public static function normalizeItemData(int $no, string $jenisRaw, string $kunciRaw, string $altRaw, float $bobot, float $skorMaks, string $rubrikRaw, string $pertanyaan = ''): array {
        $jenis = self::detectJenisSoal($jenisRaw);
        $kunciClean = trim($kunciRaw);
        $altClean = trim($altRaw);

        // Jika jenis masih default 'pg', periksa format kunci untuk deteksi otomatis
        if ($jenis === 'pg') {
            // Jika ada koma, titik koma, spasi antar huruf A-E: misal "A, C" atau "B, C, E" -> PG Kompleks
            if (preg_match('/^[A-F](?:\s*[\,\;\|\+]\s*[A-F])+$/i', $kunciClean)) {
                $jenis = 'pg_kompleks';
            } elseif (preg_match('/^\d+\s*[\-\>\:\=]\s*[A-Z]/i', $kunciClean) || strpos($kunciClean, '->') !== false) {
                // Pasangan misal "1->B, 2->C" -> Menjodohkan
                $jenis = 'menjodohkan';
            } elseif (strlen($kunciClean) > 2 && !preg_match('/^[A-F]$/i', $kunciClean)) {
                // Kunci berupa kata panjang -> Isian Singkat atau Essay
                if ($rubrikRaw !== '' || stripos($kunciClean, 'rubrik') !== false || stripos($kunciClean, 'uraian') !== false) {
                    $jenis = 'essay';
                } else {
                    $jenis = 'isian';
                }
            }
        }

        // Tentukan metode koreksi & metode penilaian default sesuai jenis soal
        $metodeKoreksi = 'omr';
        $metodePenilaian = 'penuh';

        if ($jenis === 'pg_kompleks') {
            $metodeKoreksi = 'omr';
            $metodePenilaian = 'parsial';
        } elseif ($jenis === 'menjodohkan') {
            $metodeKoreksi = 'omr';
            $metodePenilaian = 'parsial';
        } elseif ($jenis === 'isian') {
            $metodeKoreksi = 'semi_otomatis';
            $metodePenilaian = 'penuh';
        } elseif ($jenis === 'essay') {
            $metodeKoreksi = 'manual';
            $metodePenilaian = 'rubrik';
        } elseif ($jenis === 'benar_salah') {
            $metodeKoreksi = 'omr';
            $metodePenilaian = 'penuh';
        }

        if ($bobot <= 0) $bobot = 1.0;
        if ($skorMaks <= 0) $skorMaks = $bobot;

        return [
            'nomor_soal' => $no,
            'jenis_soal' => $jenis,
            'pertanyaan' => $pertanyaan,
            'kunci_jawaban' => $kunciClean,
            'alternatif_jawaban' => $altClean,
            'bobot' => $bobot,
            'skor_maks' => $skorMaks,
            'metode_koreksi' => $metodeKoreksi,
            'metode_penilaian' => $metodePenilaian,
            'rubrik' => $rubrikRaw,
            'pasangan' => '',
            'aturan_pencocokan' => json_encode([
                'case_insensitive' => true,
                'ignore_spaces' => true,
                'ignore_punctuation' => true,
                'numeric_tolerance' => 0.0
            ]),
            'is_dibatalkan' => 0
        ];
    }

    // =========================================================================
    // 5. EVALUATION & SCORING ENGINE
    // =========================================================================
    public static function evaluateAllAnswers(array $soalList, array $studentAnswers, array $options = []): array {
        $totalBenar = 0;
        $totalSalah = 0;
        $totalKosong = 0;
        $totalGanda = 0;
        $skorDiperoleh = 0.0;
        $skorMaksimal = 0.0;

        $detailKoreksi = [];

        foreach ($soalList as $soal) {
            $no = (int)$soal['nomor_soal'];
            $jenis = $soal['jenis_soal'];
            $bobot = (float)($soal['bobot'] ?: 1.0);
            $skorMaksSoal = (float)($soal['skor_maks'] ?: $bobot);
            $isDibatalkan = !empty($soal['is_dibatalkan']);

            // Jika soal dibatalkan oleh guru, berikan nilai penuh bonus otomatis
            if ($isDibatalkan) {
                $detailKoreksi[$no] = [
                    'nomor' => $no,
                    'jenis' => $jenis,
                    'jawaban_siswa' => $studentAnswers[$no] ?? '',
                    'kunci' => $soal['kunci_jawaban'],
                    'status' => 'bonus',
                    'skor' => $skorMaksSoal,
                    'skor_maks' => $skorMaksSoal,
                    'catatan' => 'Soal dibatalkan (Nilai Maksimal Diberikan)'
                ];
                $skorDiperoleh += $skorMaksSoal;
                $skorMaksimal += $skorMaksSoal;
                $totalBenar++;
                continue;
            }

            $rawAns = $studentAnswers[$no] ?? $studentAnswers[(string)$no] ?? '';
            $evalResult = self::evaluateSingleAnswer($soal, $rawAns, $options);

            $detailKoreksi[$no] = $evalResult;
            $skorDiperoleh += $evalResult['skor'];
            $skorMaksimal += $evalResult['skor_maks'];

            if ($evalResult['status'] === 'benar') {
                $totalBenar++;
            } elseif ($evalResult['status'] === 'kosong') {
                $totalKosong++;
            } elseif ($evalResult['status'] === 'ganda') {
                $totalGanda++;
                $totalSalah++;
            } else {
                $totalSalah++;
            }
        }

        $skalaNilai = (float)($options['skala_nilai'] ?? 100.0);
        $nilaiAkhir = $skorMaksimal > 0 ? round(($skorDiperoleh / $skorMaksimal) * $skalaNilai, 2) : 0.0;
        if ($nilaiAkhir < 0) $nilaiAkhir = 0.0;
        if ($nilaiAkhir > $skalaNilai) $nilaiAkhir = $skalaNilai;

        return [
            'total_benar' => $totalBenar,
            'total_salah' => $totalSalah,
            'total_kosong' => $totalKosong,
            'total_ganda' => $totalGanda,
            'skor_diperoleh' => round($skorDiperoleh, 2),
            'skor_maksimal' => round($skorMaksimal, 2),
            'nilai_akhir' => $nilaiAkhir,
            'detail_koreksi' => $detailKoreksi
        ];
    }

    public static function evaluateSingleAnswer(array $soal, $studentAnswer, array $options = []): array {
        $jenis = $soal['jenis_soal'];
        $kunci = trim((string)$soal['kunci_jawaban']);
        $bobot = (float)($soal['bobot'] ?: 1.0);
        $skorMaks = (float)($soal['skor_maks'] ?: $bobot);

        // A. Pilihan Ganda Biasa
        if ($jenis === 'pg' || $jenis === 'benar_salah') {
            $ans = strtoupper(trim(is_string($studentAnswer) ? $studentAnswer : ''));
            $kunciUpper = strtoupper($kunci);

            if ($ans === '' || $ans === '-') {
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $ans, 'kunci' => $kunciUpper, 'status' => 'kosong', 'skor' => 0.0, 'skor_maks' => $skorMaks];
            }
            if ($ans === 'DOUBLE' || $ans === 'GANDA' || strlen($ans) > 1) {
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $ans, 'kunci' => $kunciUpper, 'status' => 'ganda', 'skor' => 0.0, 'skor_maks' => $skorMaks];
            }
            if ($ans === $kunciUpper) {
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $ans, 'kunci' => $kunciUpper, 'status' => 'benar', 'skor' => $skorMaks, 'skor_maks' => $skorMaks];
            }
            return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $ans, 'kunci' => $kunciUpper, 'status' => 'salah', 'skor' => 0.0, 'skor_maks' => $skorMaks];
        }

        // B. Pilihan Ganda Kompleks
        if ($jenis === 'pg_kompleks') {
            $studentChoices = is_array($studentAnswer) ? $studentAnswer : preg_split('/[\s\,\;\|\+]+/', strtoupper(trim((string)$studentAnswer)));
            $studentChoices = array_values(array_unique(array_filter(array_map('trim', $studentChoices))));
            sort($studentChoices);

            $keyChoices = preg_split('/[\s\,\;\|\+]+/', strtoupper($kunci));
            $keyChoices = array_values(array_unique(array_filter(array_map('trim', $keyChoices))));
            sort($keyChoices);

            if (empty($studentChoices)) {
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $studentChoices, 'kunci' => $keyChoices, 'status' => 'kosong', 'skor' => 0.0, 'skor_maks' => $skorMaks];
            }

            // Metode Penuh vs Parsial
            $metode = $soal['metode_penilaian'] ?? 'parsial';
            if ($metode === 'penuh') {
                if ($studentChoices === $keyChoices) {
                    return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $studentChoices, 'kunci' => $keyChoices, 'status' => 'benar', 'skor' => $skorMaks, 'skor_maks' => $skorMaks];
                }
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $studentChoices, 'kunci' => $keyChoices, 'status' => 'salah', 'skor' => 0.0, 'skor_maks' => $skorMaks];
            } else {
                // Skor parsial proporsional: hitung benar minus salah
                $correctPicks = count(array_intersect($studentChoices, $keyChoices));
                $wrongPicks = count(array_diff($studentChoices, $keyChoices));
                $totalKeys = count($keyChoices);

                $ratio = ($totalKeys > 0) ? ($correctPicks - (0.5 * $wrongPicks)) / $totalKeys : 0;
                if ($ratio < 0) $ratio = 0;
                $skor = round($ratio * $skorMaks, 2);

                $status = ($skor >= $skorMaks) ? 'benar' : ($skor > 0 ? 'parsial' : 'salah');
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $studentChoices, 'kunci' => $keyChoices, 'status' => $status, 'skor' => $skor, 'skor_maks' => $skorMaks];
            }
        }

        // C. Menjodohkan
        if ($jenis === 'menjodohkan') {
            // Format jawaban: "1:B, 2:C, 3:A" atau array assoc
            $studentPairs = is_array($studentAnswer) ? $studentAnswer : self::parsePairString((string)$studentAnswer);
            $keyPairs = self::parsePairString($kunci);

            if (empty($studentPairs)) {
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $studentPairs, 'kunci' => $keyPairs, 'status' => 'kosong', 'skor' => 0.0, 'skor_maks' => $skorMaks];
            }

            $totalPairs = count($keyPairs);
            $matched = 0;
            foreach ($keyPairs as $kKey => $kVal) {
                if (isset($studentPairs[$kKey]) && strtoupper(trim((string)$studentPairs[$kKey])) === strtoupper(trim((string)$kVal))) {
                    $matched++;
                }
            }

            $ratio = $totalPairs > 0 ? ($matched / $totalPairs) : 0;
            $skor = round($ratio * $skorMaks, 2);
            $status = ($skor >= $skorMaks) ? 'benar' : ($skor > 0 ? 'parsial' : 'salah');

            return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $studentPairs, 'kunci' => $keyPairs, 'status' => $status, 'skor' => $skor, 'skor_maks' => $skorMaks];
        }

        // D. Isian Singkat
        if ($jenis === 'isian') {
            $ans = trim(is_string($studentAnswer) ? $studentAnswer : '');
            if ($ans === '' || $ans === '-') {
                return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $ans, 'kunci' => $kunci, 'status' => 'kosong', 'skor' => 0.0, 'skor_maks' => $skorMaks];
            }

            // Aturan pencocokan teks fleksibel
            $cleanAns = self::cleanTextForMatching($ans);
            $cleanKey = self::cleanTextForMatching($kunci);

            $altAnswers = [];
            if (!empty($soal['alternatif_jawaban'])) {
                $altAnswers = preg_split('/[\r\n\,\;\|]+/', $soal['alternatif_jawaban']);
            }

            $isMatch = ($cleanAns === $cleanKey);
            if (!$isMatch) {
                foreach ($altAnswers as $alt) {
                    if ($cleanAns === self::cleanTextForMatching($alt)) {
                        $isMatch = true;
                        break;
                    }
                }
            }

            // Pencocokan numerik jika angka
            if (!$isMatch && is_numeric($cleanAns) && is_numeric($cleanKey)) {
                $diff = abs((float)$cleanAns - (float)$cleanKey);
                if ($diff < 0.001) $isMatch = true;
            }

            $skor = $isMatch ? $skorMaks : 0.0;
            $status = $isMatch ? 'benar' : 'salah';

            return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $ans, 'kunci' => $kunci, 'alternatif' => $altAnswers, 'status' => $status, 'skor' => $skor, 'skor_maks' => $skorMaks];
        }

        // E. Essay / Uraian
        if ($jenis === 'essay' || $jenis === 'custom') {
            // Essay dinilai manual atau rubrik
            $skor = 0.0;
            $ans = is_string($studentAnswer) ? $studentAnswer : '';
            $rubrikScores = [];

            if (is_array($studentAnswer) && isset($studentAnswer['skor'])) {
                $skor = (float)$studentAnswer['skor'];
                $ans = $studentAnswer['teks'] ?? '';
                $rubrikScores = $studentAnswer['rubrik_scores'] ?? [];
            } elseif (is_numeric($studentAnswer)) {
                $skor = (float)$studentAnswer;
            }

            if ($skor > $skorMaks) $skor = $skorMaks;
            if ($skor < 0) $skor = 0.0;

            $status = ($skor >= $skorMaks) ? 'benar' : ($skor > 0 ? 'parsial' : ($ans === '' ? 'kosong' : 'salah'));

            return [
                'nomor' => (int)$soal['nomor_soal'],
                'jenis' => $jenis,
                'jawaban_siswa' => $ans,
                'kunci' => $kunci,
                'rubrik' => $soal['rubrik'] ?? '',
                'rubrik_scores' => $rubrikScores,
                'status' => $status,
                'skor' => $skor,
                'skor_maks' => $skorMaks
            ];
        }

        return ['nomor' => (int)$soal['nomor_soal'], 'jenis' => $jenis, 'jawaban_siswa' => $studentAnswer, 'kunci' => $kunci, 'status' => 'salah', 'skor' => 0.0, 'skor_maks' => $skorMaks];
    }

    public static function cleanTextForMatching(string $text): string {
        $text = strtolower(trim($text));
        // Hilangkan tanda baca berlebih dan spasi ganda
        $text = preg_replace('/[[:punct:]]/', ' ', $text);
        $text = preg_replace('/\s+/', ' ', $text);
        return trim($text);
    }

    public static function parsePairString(string $str): array {
        $pairs = [];
        // Mendukung format "1->B, 2->C" atau "1:B; 2:C" atau "1. B\n2. C"
        $lines = preg_split('/[\r\n\,\;]+/', $str);
        foreach ($lines as $line) {
            if (preg_match('/^(\d+)[\.\-\>\:\=\s]+([A-Z0-9]+)/i', trim($line), $m)) {
                $pairs[$m[1]] = strtoupper(trim($m[2]));
            }
        }
        return $pairs;
    }

    // =========================================================================
    // 6. GENERATOR TEMPLATE RESMI (WORD & EXCEL)
    // =========================================================================
    public static function generateWordTemplate(): string {
        $filename = 'Template_Kunci_Jawaban_SIMAD.docx';
        $tempDir = __DIR__ . '/../uploads/koreksi_soal/templates/';
        if (!is_dir($tempDir)) @mkdir($tempDir, 0777, true);
        $fullPath = $tempDir . $filename;

        // XML document structure for Word
        $documentXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">
  <w:body>
    <w:p>
      <w:pPr><w:jc w:val="center"/></w:pPr>
      <w:r><w:rPr><w:b/><w:sz w:val="32"/></w:rPr><w:t>TEMPLATE KUNCI JAWABAN UJIAN SIMAD</w:t></w:r>
    </w:p>
    <w:p>
      <w:pPr><w:jc w:val="center"/></w:pPr>
      <w:r><w:rPr><w:i/><w:sz w:val="20"/></w:rPr><w:t>Petunjuk: Isi tabel di bawah ini sesuai dengan jenis soal ujian Anda. Simpan file ini dan upload ke aplikasi SIMAD.</w:t></w:r>
    </w:p>
    <w:p/>
    <w:tbl>
      <w:tblPr>
        <w:tblW w:w="5000" w:type="pct"/>
        <w:tblBorders>
          <w:top w:val="single" w:sz="4" w:space="0" w:color="auto"/>
          <w:left w:val="single" w:sz="4" w:space="0" w:color="auto"/>
          <w:bottom w:val="single" w:sz="4" w:space="0" w:color="auto"/>
          <w:right w:val="single" w:sz="4" w:space="0" w:color="auto"/>
          <w:insideH w:val="single" w:sz="4" w:space="0" w:color="auto"/>
          <w:insideV w:val="single" w:sz="4" w:space="0" w:color="auto"/>
        </w:tblBorders>
      </w:tblPr>
      <w:tr>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>No</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Jenis Soal</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Kunci Jawaban</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Alternatif / Pasangan</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Bobot</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>Rubrik / Keterangan</w:t></w:r></w:p></w:tc>
      </w:tr>
      <!-- Contoh PG -->
      <w:tr>
        <w:tc><w:p><w:r><w:t>1</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Pilihan Ganda</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>A</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>-</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>1</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Pilihan Tunggal A-D</w:t></w:r></w:p></w:tc>
      </w:tr>
      <!-- Contoh PG Kompleks -->
      <w:tr>
        <w:tc><w:p><w:r><w:t>2</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Pilihan Ganda Kompleks</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>A, C</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>-</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>2</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Lebih dari 1 jawaban benar</w:t></w:r></w:p></w:tc>
      </w:tr>
      <!-- Contoh Menjodohkan -->
      <w:tr>
        <w:tc><w:p><w:r><w:t>3</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Menjodohkan</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>1->B, 2->C, 3->A</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>-</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>3</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Format 1->B, 2->C dst</w:t></w:r></w:p></w:tc>
      </w:tr>
      <!-- Contoh Isian -->
      <w:tr>
        <w:tc><w:p><w:r><w:t>4</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Isian Singkat</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Fotosintesis</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Proses fotosintesis</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>2</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Toleransi huruf kapital</w:t></w:r></w:p></w:tc>
      </w:tr>
      <!-- Contoh Essay -->
      <w:tr>
        <w:tc><w:p><w:r><w:t>5</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Essay</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Jelaskan daur air</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>-</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>5</w:t></w:r></w:p></w:tc>
        <w:tc><w:p><w:r><w:t>Isi: 3, Penjelasan: 2</w:t></w:r></w:p></w:tc>
      </w:tr>
    </w:tbl>
    <w:p/>
  </w:body>
</w:document>';

        $contentTypesXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">
  <Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>
  <Default Extension="xml" ContentType="application/xml"/>
  <Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>
</Types>';

        $relsXml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>
<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">
  <Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>
</Relationships>';

        $zip = new ZipArchive();
        if ($zip->open($fullPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            $zip->addFromString('[Content_Types].xml', $contentTypesXml);
            $zip->addFromString('_rels/.rels', $relsXml);
            $zip->addFromString('word/document.xml', $documentXml);
            $zip->close();
        }

        return $fullPath;
    }

    public static function generateExcelTemplate(): string {
        $filename = 'Template_Kunci_Jawaban_SIMAD.xlsx';
        $tempDir = __DIR__ . '/../uploads/koreksi_soal/templates/';
        if (!is_dir($tempDir)) @mkdir($tempDir, 0777, true);
        $fullPath = $tempDir . $filename;

        if (class_exists('\PhpOffice\PhpSpreadsheet\Spreadsheet')) {
            $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Kunci Jawaban');

            $headers = ['Nomor', 'Jenis Soal', 'Kunci Jawaban', 'Alternatif Jawaban', 'Bobot', 'Nilai Maksimal', 'Catatan / Rubrik'];
            $colIdx = 1;
            foreach ($headers as $h) {
                $sheet->setCellValueByColumnAndRow($colIdx++, 1, $h);
            }

            $sampleData = [
                [1, 'Pilihan Ganda', 'A', '', 1, 1, 'Pilihan tunggal'],
                [2, 'Pilihan Ganda Kompleks', 'A, C', '', 2, 2, 'Lebih dari 1 benar'],
                [3, 'Menjodohkan', '1->B, 2->C', '', 2, 2, 'Pasangan nomor dan huruf'],
                [4, 'Isian Singkat', 'Fotosintesis', 'Proses fotosintesis', 2, 2, 'Toleransi variasi kata'],
                [5, 'Essay', 'Jelaskan rantai makanan', '', 5, 5, 'Kriteria: Isi (3), Bahasa (2)']
            ];

            $rowIdx = 2;
            foreach ($sampleData as $row) {
                $colIdx = 1;
                foreach ($row as $val) {
                    $sheet->setCellValueByColumnAndRow($colIdx++, $rowIdx, $val);
                }
                $rowIdx++;
            }

            $writer = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet);
            $writer->save($fullPath);
        }

        return $fullPath;
    }

    // =========================================================================
    // 7. SINKRONISASI KE REKAP NILAI SIMAD
    // =========================================================================
    public static function syncToSimadGrades(PDO $pdo, int $id_sesi): array {
        $stSesi = $pdo->prepare("
            SELECT s.*, m.nama_mapel, k.nama_kelas 
            FROM tb_koreksi_sesi s
            LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = s.id_mapel
            LEFT JOIN tb_kelas k ON k.id_kelas = s.id_kelas
            WHERE s.id_sesi = ?
        ");
        $stSesi->execute([$id_sesi]);
        $sesi = $stSesi->fetch(PDO::FETCH_ASSOC);

        if (!$sesi) {
            throw new Exception("Sesi ujian tidak ditemukan.");
        }

        if (empty($sesi['id_mapel']) || empty($sesi['id_kelas'])) {
            throw new Exception("Sesi ini harus terhubung dengan Mata Pelajaran dan Kelas spesifik untuk disinkronkan ke rekap nilai.");
        }

        // Ambil semua hasil siswa
        $stHasil = $pdo->prepare("SELECT * FROM tb_koreksi_hasil WHERE id_sesi = ? AND id_siswa IS NOT NULL");
        $stHasil->execute([$id_sesi]);
        $hasils = $stHasil->fetchAll(PDO::FETCH_ASSOC);

        if (empty($hasils)) {
            throw new Exception("Belum ada data lembar siswa yang terhubung dengan akun siswa.");
        }

        $jenisPenilaian = trim((string)($sesi['jenis_asesmen'] ?: 'Ulangan Harian'));
        $tahunAjaran = $sesi['tahun_ajaran'] ?: '2025/2026';
        $semester = $sesi['semester'] ?: 'Semester 1';
        $syncedCount = 0;

        // Cek target sinkronisasi: Harian vs Semester/Ujian
        $isSemesterType = in_array($jenisPenilaian, ['UTS', 'UAS', 'PAT', 'Pra Ujian', 'Ujian', 'Ujian Praktik', 'Sumatif Tengah Semester', 'Sumatif Akhir Semester']);

        $pdo->beginTransaction();
        try {
            if ($isSemesterType) {
                // Map jenis ke ENUM tb_nilai_semester: 'UTS','UAS','PAT','Pra Ujian','Ujian','Ujian Praktik'
                $jenisEnum = 'Ujian';
                if (stripos($jenisPenilaian, 'tengah') !== false || stripos($jenisPenilaian, 'uts') !== false) $jenisEnum = 'UTS';
                elseif (stripos($jenisPenilaian, 'akhir') !== false || stripos($jenisPenilaian, 'uas') !== false) $jenisEnum = 'UAS';
                elseif (stripos($jenisPenilaian, 'pat') !== false) $jenisEnum = 'PAT';
                elseif (stripos($jenisPenilaian, 'praktik') !== false) $jenisEnum = 'Ujian Praktik';

                $stCheck = $pdo->prepare("
                    SELECT id_nilai FROM tb_nilai_semester 
                    WHERE id_siswa = ? AND id_mapel = ? AND id_kelas = ? AND jenis_semester = ? AND tahun_ajaran = ? AND semester = ?
                    LIMIT 1
                ");
                $stUpd = $pdo->prepare("UPDATE tb_nilai_semester SET nilai_asli = ?, nilai_jadi = ?, id_guru = ?, updated_at = NOW() WHERE id_nilai = ?");
                $stIns = $pdo->prepare("
                    INSERT INTO tb_nilai_semester (id_siswa, id_mapel, id_kelas, id_guru, jenis_semester, tahun_ajaran, semester, nilai_asli, nilai_jadi, created_at)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
                ");

                foreach ($hasils as $h) {
                    $sid = (int)$h['id_siswa'];
                    $score = round((float)$h['nilai_akhir'], 2);

                    $stCheck->execute([$sid, $sesi['id_mapel'], $sesi['id_kelas'], $jenisEnum, $tahunAjaran, $semester]);
                    $idNilai = $stCheck->fetchColumn();

                    if ($idNilai) {
                        $stUpd->execute([$score, $score, $sesi['id_guru'], $idNilai]);
                    } else {
                        $stIns->execute([$sid, $sesi['id_mapel'], $sesi['id_kelas'], $sesi['id_guru'], $jenisEnum, $tahunAjaran, $semester, $score, $score]);
                    }
                    $syncedCount++;
                }
            } else {
                // Masukkan ke tb_nilai_harian_header & tb_nilai_harian_detail
                $stFindH = $pdo->prepare("
                    SELECT id_header FROM tb_nilai_harian_header
                    WHERE id_guru = ? AND id_mapel = ? AND id_kelas = ? AND nama_penilaian = ?
                    LIMIT 1
                ");
                $stFindH->execute([$sesi['id_guru'], $sesi['id_mapel'], $sesi['id_kelas'], $sesi['judul']]);
                $idHeader = $stFindH->fetchColumn();

                if (!$idHeader) {
                    $stInsH = $pdo->prepare("
                        INSERT INTO tb_nilai_harian_header (id_guru, id_kelas, id_mapel, nama_penilaian, materi, tahun_ajaran, semester, created_at)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $stInsH->execute([
                        $sesi['id_guru'],
                        $sesi['id_kelas'],
                        $sesi['id_mapel'],
                        $sesi['judul'],
                        $sesi['keterangan'] ?: 'Hasil Koreksi Soal ' . $sesi['judul'],
                        $tahunAjaran,
                        $semester
                    ]);
                    $idHeader = (int)$pdo->lastInsertId();
                }

                $stCheckDet = $pdo->prepare("SELECT id_detail FROM tb_nilai_harian_detail WHERE id_header = ? AND id_siswa = ?");
                $stUpdDet = $pdo->prepare("UPDATE tb_nilai_harian_detail SET nilai = ?, nilai_jadi = ? WHERE id_detail = ?");
                $stInsDet = $pdo->prepare("INSERT INTO tb_nilai_harian_detail (id_header, id_siswa, nilai, nilai_jadi) VALUES (?, ?, ?, ?)");

                foreach ($hasils as $h) {
                    $sid = (int)$h['id_siswa'];
                    $score = round((float)$h['nilai_akhir']);

                    $stCheckDet->execute([$idHeader, $sid]);
                    $idDet = $stCheckDet->fetchColumn();

                    if ($idDet) {
                        $stUpdDet->execute([$score, $score, $idDet]);
                    } else {
                        $stInsDet->execute([$idHeader, $sid, $score, $score]);
                    }
                    $syncedCount++;
                }
            }

            // Tandai status sync di tb_koreksi_hasil
            $pdo->prepare("UPDATE tb_koreksi_hasil SET sync_rekap_status = 1, sync_rekap_at = NOW() WHERE id_sesi = ?")->execute([$id_sesi]);

            self::log($pdo, $id_sesi, null, "Sinkronisasi Nilai SIMAD: $syncedCount siswa disinkronkan ke " . ($isSemesterType ? 'Nilai Semester' : 'Nilai Harian'));
            $pdo->commit();

            return [
                'success' => true,
                'count' => $syncedCount,
                'target' => $isSemesterType ? 'Nilai Semester' : 'Nilai Harian'
            ];
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // =========================================================================
    // 8. ANALISIS BUTIR SOAL AKTUAL
    // =========================================================================
    public static function getAnalisisButirSoal(PDO $pdo, int $id_sesi): array {
        $stSesi = $pdo->prepare("SELECT * FROM tb_koreksi_sesi WHERE id_sesi = ?");
        $stSesi->execute([$id_sesi]);
        $sesi = $stSesi->fetch(PDO::FETCH_ASSOC);

        if (!$sesi) return [];

        $stSoal = $pdo->prepare("SELECT * FROM tb_koreksi_soal WHERE id_sesi = ? ORDER BY nomor_soal ASC");
        $stSoal->execute([$id_sesi]);
        $soalList = $stSoal->fetchAll(PDO::FETCH_ASSOC);

        $stHasil = $pdo->prepare("SELECT id_hasil, nilai_akhir, jawaban_siswa, detail_koreksi FROM tb_koreksi_hasil WHERE id_sesi = ?");
        $stHasil->execute([$id_sesi]);
        $hasils = $stHasil->fetchAll(PDO::FETCH_ASSOC);

        $totalSiswa = count($hasils);
        if ($totalSiswa === 0) {
            // Belum ada siswa discan
            $items = [];
            foreach ($soalList as $s) {
                $items[] = [
                    'nomor' => $s['nomor_soal'],
                    'jenis' => $s['jenis_soal'],
                    'kunci' => $s['kunci_jawaban'],
                    'bobot' => $s['bobot'],
                    'skor_maks' => $s['skor_maks'],
                    'total_siswa' => 0,
                    'peserta_benar' => 0,
                    'peserta_salah' => 0,
                    'persen_benar' => 0,
                    'tingkat_kesukaran' => 'Belum ada data',
                    'daya_pembeda' => '-'
                ];
            }
            return ['total_peserta' => 0, 'items' => $items];
        }

        // Urutkan siswa dari nilai tertinggi ke terendah untuk menghitung daya pembeda (Kelompok Atas & Bawah)
        usort($hasils, fn($a, $b) => (float)$b['nilai_akhir'] <=> (float)$a['nilai_akhir']);
        $groupSize = max(1, (int)round($totalSiswa * 0.27)); // Aturan baku 27% kelompok atas & bawah
        $kelompokAtas = array_slice($hasils, 0, $groupSize);
        $kelompokBawah = array_slice($hasils, -$groupSize);

        $analisisItems = [];

        foreach ($soalList as $s) {
            $no = (int)$s['nomor_soal'];
            $benarCount = 0;
            $salahCount = 0;

            // Hitung untuk seluruh kelas
            foreach ($hasils as $h) {
                $det = json_decode($h['detail_koreksi'] ?? '{}', true) ?: [];
                $itemDet = $det[$no] ?? null;
                if ($itemDet && isset($itemDet['status']) && in_array($itemDet['status'], ['benar', 'bonus'], true)) {
                    $benarCount++;
                } else {
                    $salahCount++;
                }
            }

            $persenBenar = round(($benarCount / $totalSiswa) * 100, 1);
            $tingkatKesukaran = 'Sedang';
            if ($persenBenar >= 75) $tingkatKesukaran = 'Mudah';
            elseif ($persenBenar < 30) $tingkatKesukaran = 'Sukar';

            // Hitung daya pembeda: (Benar Kelompok Atas - Benar Kelompok Bawah) / Ukuran Kelompok
            $benarAtas = 0;
            foreach ($kelompokAtas as $h) {
                $det = json_decode($h['detail_koreksi'] ?? '{}', true) ?: [];
                if (isset($det[$no]['status']) && in_array($det[$no]['status'], ['benar', 'bonus'], true)) {
                    $benarAtas++;
                }
            }
            $benarBawah = 0;
            foreach ($kelompokBawah as $h) {
                $det = json_decode($h['detail_koreksi'] ?? '{}', true) ?: [];
                if (isset($det[$no]['status']) && in_array($det[$no]['status'], ['benar', 'bonus'], true)) {
                    $benarBawah++;
                }
            }

            $dp = round(($benarAtas - $benarBawah) / $groupSize, 2);
            $statusDp = 'Cukup';
            if ($dp >= 0.40) $statusDp = 'Sangat Baik';
            elseif ($dp >= 0.30) $statusDp = 'Baik';
            elseif ($dp < 0.20) $statusDp = 'Jelek (Perlu Revisi)';

            $analisisItems[] = [
                'nomor' => $no,
                'jenis' => $s['jenis_soal'],
                'kunci' => $s['kunci_jawaban'],
                'bobot' => $s['bobot'],
                'skor_maks' => $s['skor_maks'],
                'total_siswa' => $totalSiswa,
                'peserta_benar' => $benarCount,
                'peserta_salah' => $salahCount,
                'persen_benar' => $persenBenar,
                'tingkat_kesukaran' => $tingkatKesukaran,
                'daya_pembeda' => $dp,
                'status_dp' => $statusDp
            ];
        }

        return [
            'total_peserta' => $totalSiswa,
            'items' => $analisisItems
        ];
    }
}
