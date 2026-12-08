<?php
// Helper referensi kurikulum (upload admin -> dipakai generator AI)
if (!function_exists('kurikulum_ref_ensure_schema')) {
    function kurikulum_ref_ensure_schema(PDO $pdo): void {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS tb_kurikulum_referensi (
                id INT AUTO_INCREMENT PRIMARY KEY,
                kurikulum_key VARCHAR(60) NOT NULL,
                nama_dokumen VARCHAR(255) NOT NULL,
                jenis_dokumen VARCHAR(40) NOT NULL DEFAULT 'umum',
                file_path VARCHAR(500) NULL,
                file_hash CHAR(64) NULL,
                sumber_url VARCHAR(1000) NULL,
                isi_ringkas LONGTEXT NULL,
                ekstrak_status VARCHAR(20) NOT NULL DEFAULT 'none',
                ekstrak_error TEXT NULL,
                ekstrak_at DATETIME NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_by INT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_kur_aktif (kurikulum_key, is_active)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            // Migrasi tabel lama: tambah kolom status ekstraksi bila belum ada.
            $cols = [];
            try {
                $cols = $pdo->query("SHOW COLUMNS FROM tb_kurikulum_referensi")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            } catch (Throwable $e) { $cols = []; }
            if (!in_array('file_hash', $cols, true)) {
                $pdo->exec("ALTER TABLE tb_kurikulum_referensi ADD COLUMN file_hash CHAR(64) NULL");
            }
            if (!in_array('ekstrak_status', $cols, true)) {
                $pdo->exec("ALTER TABLE tb_kurikulum_referensi ADD COLUMN ekstrak_status VARCHAR(20) NOT NULL DEFAULT 'none'");
            }
            if (!in_array('ekstrak_error', $cols, true)) {
                $pdo->exec("ALTER TABLE tb_kurikulum_referensi ADD COLUMN ekstrak_error TEXT NULL");
            }
            if (!in_array('ekstrak_at', $cols, true)) {
                $pdo->exec("ALTER TABLE tb_kurikulum_referensi ADD COLUMN ekstrak_at DATETIME NULL");
            }
            // Inisialisasi status untuk data lama (tanpa mengubah isi teks).
            $pdo->exec("UPDATE tb_kurikulum_referensi SET ekstrak_status='done' WHERE ekstrak_status='none' AND isi_ringkas IS NOT NULL AND isi_ringkas<>''");
            $pdo->exec("UPDATE tb_kurikulum_referensi SET ekstrak_status='pending' WHERE ekstrak_status='none' AND file_path IS NOT NULL AND file_path<>'' AND (isi_ringkas IS NULL OR isi_ringkas='')");
        } catch (Throwable $e) {
            // jangan gagalkan halaman bila DDL tidak diizinkan
        }
    }
}

if (!function_exists('kurikulum_ref_extract_text')) {
    function kurikulum_ref_extract_text(string $file_path): string {
        $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
        $text = '';
        if (!is_file($file_path)) return '';
        if ($ext === 'txt' || $ext === 'md') {
            $text = (string)@file_get_contents($file_path);
        } elseif ($ext === 'docx') {
            if (!class_exists('ZipArchive')) return '';
            try {
                $zip = new ZipArchive();
                if ($zip->open($file_path) === true) {
                    $xml = $zip->getFromName('word/document.xml');
                    $zip->close();
                    if ($xml !== false) {
                        $xml = preg_replace('/<w:p[^>]*>/i', "\n", (string)$xml);
                        $xml = preg_replace('/<w:tab[^>]*\/>/i', "\t", (string)$xml);
                        $xml = preg_replace('/<[^>]+>/', ' ', (string)$xml);
                        $text = html_entity_decode($xml, ENT_QUOTES | ENT_XML1, 'UTF-8');
                    }
                }
            } catch (Throwable $e) {
                return '';
            }
        } elseif ($ext === 'pdf') {
            // 1) Coba pdftotext (Poppler) jika shell tersedia.
            if (function_exists('shell_exec')) {
                $candidates = [
                    'D:\\laragon\\bin\\git\\mingw64\\bin\\pdftotext.exe',
                    '/usr/bin/pdftotext',
                    '/usr/local/bin/pdftotext',
                    'pdftotext',
                ];
                foreach ($candidates as $bin) {
                    $outFile = tempnam(sys_get_temp_dir(), 'kurref_');
                    if (!$outFile) break;
                    if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
                        $cmd = '"' . $bin . '" -layout -enc UTF-8 ' . escapeshellarg($file_path) . ' ' . escapeshellarg($outFile) . ' 2>NUL';
                    } else {
                        $cmd = escapeshellcmd($bin) . ' -layout -enc UTF-8 ' . escapeshellarg($file_path) . ' ' . escapeshellarg($outFile) . ' 2>/dev/null';
                    }
                    @shell_exec($cmd);
                    if (is_file($outFile) && filesize($outFile) > 0) {
                        $text = (string)@file_get_contents($outFile);
                        @unlink($outFile);
                        if (trim($text) !== '') break;
                    }
                    @unlink($outFile);
                }
            }
            // 2) Fallback pure-PHP (tanpa shell_exec) untuk shared hosting.
            if (trim($text) === '') {
                $autoload = dirname(__DIR__) . '/vendor/autoload.php';
                if (!class_exists('\\Smalot\\PdfParser\\Parser') && is_file($autoload)) {
                    require_once $autoload;
                }
                if (class_exists('\\Smalot\\PdfParser\\Parser')) {
                    try {
                        $parser = new \Smalot\PdfParser\Parser();
                        $pdf = $parser->parseFile($file_path);
                        $text = (string)$pdf->getText();
                    } catch (Throwable $e) {
                        $text = '';
                    }
                }
            }
        }
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", $text);
        $text = trim($text);
        // Simpan teks lengkap. Pemotongan hanya dilakukan saat menyusun prompt.
        return $text;
    }
}

if (!function_exists('kurikulum_ref_has_column')) {
    function kurikulum_ref_has_column(PDO $pdo, string $col): bool {
        static $cache = [];
        if (array_key_exists($col, $cache)) return $cache[$col];
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM tb_kurikulum_referensi")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $cache[$col] = in_array($col, $cols, true);
        } catch (Throwable $e) {
            $cache[$col] = false;
        }
        return $cache[$col];
    }
}

if (!function_exists('kurikulum_ref_extract_safe')) {
    // Ekstraksi aman: tidak pernah fatal, selalu mengembalikan status + pesan.
    function kurikulum_ref_extract_safe(string $file_path): array {
        try {
            if (!is_file($file_path)) {
                return ['ok' => false, 'text' => '', 'error' => 'File tidak ditemukan di server.'];
            }
            $ext = strtolower(pathinfo($file_path, PATHINFO_EXTENSION));
            if ($ext === 'docx' && !class_exists('ZipArchive')) {
                return ['ok' => false, 'text' => '', 'error' => 'Ekstensi PHP ZipArchive tidak tersedia di server. Upload TXT/MD atau isi ringkasan manual.'];
            }
            if ($ext === 'pdf') {
                $autoload = dirname(__DIR__) . '/vendor/autoload.php';
                $has_parser = class_exists('\\Smalot\\PdfParser\\Parser') || is_file($autoload);
                if (!function_exists('shell_exec') && !$has_parser) {
                    return ['ok' => false, 'text' => '', 'error' => 'Ekstraksi PDF butuh shell_exec/pdftotext atau library PDF, tetapi tidak tersedia di hosting. Upload DOCX/TXT atau isi ringkasan manual.'];
                }
            }
            $text = kurikulum_ref_extract_text($file_path);
            if (trim($text) === '') {
                $msg = $ext === 'pdf'
                    ? 'PDF tidak mengandung teks yang bisa dibaca (kemungkinan hasil scan/gambar) atau pdftotext tidak tersedia.'
                    : 'Teks tidak bisa diekstrak dari file ini.';
                return ['ok' => false, 'text' => '', 'error' => $msg];
            }
            return ['ok' => true, 'text' => $text, 'error' => ''];
        } catch (Throwable $e) {
            return ['ok' => false, 'text' => '', 'error' => 'Gagal ekstraksi: ' . $e->getMessage()];
        }
    }
}

if (!function_exists('kurikulum_ref_abs_path')) {
    function kurikulum_ref_abs_path(string $path): string {
        $path = trim($path);
        if ($path === '') return '';
        $norm = str_replace('\\', '/', $path);
        if (preg_match('/^[A-Za-z]:\//', $norm) || strpos($norm, '//') === 0) return $norm;
        return dirname(__DIR__) . '/' . ltrim($norm, '/');
    }
}

if (!function_exists('kurikulum_ref_delete_file')) {
    // Hapus file referensi. Hanya file di uploads/kurikulum yang diizinkan.
    function kurikulum_ref_delete_file(string $path): bool {
        $abs = kurikulum_ref_abs_path($path);
        if ($abs === '' || !is_file($abs)) return true;
        $base = realpath(dirname(__DIR__) . '/uploads/kurikulum');
        $real = realpath($abs);
        if ($base === false || $real === false) return false;
        $base_norm = rtrim(str_replace('\\', '/', $base), '/') . '/';
        $real_norm = str_replace('\\', '/', $real);
        if (strpos($real_norm, $base_norm) !== 0) return false;
        return @unlink($real);
    }
}

if (!function_exists('kurikulum_ref_excerpt')) {
    // Ambil potongan teks yang relevan (mapel/kelas/fase) untuk prompt.
    // Teks lengkap tetap tersimpan di DB; fungsi ini hanya memilih bagian yang dipakai AI.
    function kurikulum_ref_excerpt(string $text, array $keywords, int $max_chars = 6000, array $preferred = []): string {
        $text = trim($text);
        $total = mb_strlen($text);
        if ($total === 0 || $total <= $max_chars) return $text;

        $keywords = array_values(array_filter(array_map('trim', $keywords), static function ($k) {
            return mb_strlen($k) >= 3;
        }));

        // Awal dokumen (identitas/judul) selalu ikut.
        $head = mb_substr($text, 0, 700);
        $budget = $max_chars - mb_strlen($head) - 220;
        if ($budget <= 0) return mb_substr($text, 0, $max_chars);

        $intervals = [];
        foreach ($keywords as $kw) {
            $offset = 0;
            $positions = [];
            // Kumpulkan banyak kecocokan, lalu ambil yang tersebar (bukan hanya awal dokumen).
            while (count($positions) < 25) {
                $pos = mb_stripos($text, $kw, $offset);
                if ($pos === false) break;
                $positions[] = $pos;
                $offset = $pos + max(1, mb_strlen($kw));
            }
            if (empty($positions)) continue;
            $n = count($positions);
            $picked = [$positions[0]];
            if ($n > 2) $picked[] = $positions[(int)floor($n / 3)];
            if ($n > 3) $picked[] = $positions[(int)floor(2 * $n / 3)];
            if ($n > 1) $picked[] = $positions[$n - 1];
            $picked = array_values(array_unique($picked));
            foreach ($picked as $pos) {
                $start = max(0, $pos - 450);
                $end = min($total, $pos + 1050);
                $intervals[] = [$start, $end];
            }
        }

        if (empty($intervals) && empty($preferred)) {
            // Tidak ada kata kunci cocok: ambil beberapa jendela tersebar merata.
            $windows = 6;
            $span = (int)floor($total / $windows);
            for ($i = 0; $i < $windows; $i++) {
                $start = $i * $span;
                $intervals[] = [$start, min($total, $start + 900)];
            }
        }

        $merge = static function (array $list): array {
            usort($list, static function ($a, $b) { return $a[0] <=> $b[0]; });
            $out = [];
            foreach ($list as $iv) {
                if (empty($out)) { $out[] = $iv; continue; }
                $last = count($out) - 1;
                if ($iv[0] <= $out[$last][1]) {
                    $out[$last][1] = max($out[$last][1], $iv[1]);
                } else {
                    $out[] = $iv;
                }
            }
            return $out;
        };
        // Bagian yang benar-benar cocok (mis. Fase C dekat mapel) didahulukan.
        $merged = array_merge($merge($preferred), $merge($intervals));

        $parts = [$head];
        $used = mb_strlen($head);
        $taken = [];
        foreach ($merged as $iv) {
            if ($used >= $max_chars - 220) break;
            // Lewati potongan yang sudah tercakup potongan sebelumnya.
            $covered = false;
            foreach ($taken as $t) {
                if ($iv[0] >= $t[0] && $iv[1] <= $t[1]) { $covered = true; break; }
            }
            if ($covered) continue;
            $room = $max_chars - $used - 220;
            if ($room <= 0) break;
            $piece = mb_substr($text, $iv[0], $iv[1] - $iv[0]);
            if (mb_strlen($piece) > $room) $piece = mb_substr($piece, 0, $room);
            $parts[] = $piece;
            $used += mb_strlen($piece);
            $taken[] = $iv;
        }

        return implode("\n...\n", $parts)
            . "\n\n[...potongan relevan; teks lengkap " . number_format($total, 0, ',', '.') . " karakter tersimpan di Pengaturan Kurikulum...]";
    }
}

if (!function_exists('kurikulum_ref_active_for')) {
    function kurikulum_ref_active_for(PDO $pdo, string $kurikulum_key): array {
        kurikulum_ref_ensure_schema($pdo);
        $raw = strtoupper(trim($kurikulum_key));
        // Generator mengirim kode singkat (KMA / MENDIKDASMEN), sedangkan admin
        // menyimpan kode lengkap (KMA_1503_KBC / CP_BSKAP_046). Samakan di sini.
        $alias = [
            'KMA' => 'KMA_1503_KBC',
            'KMA_1503' => 'KMA_1503_KBC',
            'KMA_1503_KBC' => 'KMA_1503_KBC',
            'KBC' => 'KMA_1503_KBC',
            'MENDIKDASMEN' => 'CP_BSKAP_046',
            'MENDIKDASMEN_13_2025' => 'CP_BSKAP_046',
            'PERMENDIKDASMEN_046' => 'CP_BSKAP_046',
            'DEEPP_LEARNING' => 'CP_BSKAP_046',
            'CP_BSKAP_046' => 'CP_BSKAP_046',
            'MERDEKA' => 'CP_BSKAP_046',
        ];
        $key = $alias[$raw] ?? trim($kurikulum_key);
        $keys = array_values(array_unique([$key, $raw, 'UMUM']));
        // KMA 1503/2025 adalah implementasi kurikulum madrasah yang tetap mengacu CP BSKAP 046/2025.
        if ($key === 'KMA_1503_KBC') $keys[] = 'CP_BSKAP_046';
        $keys = array_values(array_unique($keys));
        try {
            // Ambil per kunci agar dokumen spesifik tidak tersingkir oleh duplikat.
            $out = [];
            $seen_ids = [];
            foreach ($keys as $k) {
                $st = $pdo->prepare("SELECT * FROM tb_kurikulum_referensi WHERE is_active=1 AND kurikulum_key=? ORDER BY updated_at DESC, id DESC LIMIT 3");
                $st->execute([$k]);
                foreach (($st->fetchAll(PDO::FETCH_ASSOC) ?: []) as $row) {
                    $rid = (int)($row['id'] ?? 0);
                    if ($rid > 0 && isset($seen_ids[$rid])) continue;
                    if ($rid > 0) $seen_ids[$rid] = true;
                    $out[] = $row;
                }
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('kurikulum_ref_prompt_block')) {
    function kurikulum_ref_prompt_block(PDO $pdo, string $kurikulum_key, string $mapel = '', string $kelas = ''): array {
        $rows = kurikulum_ref_active_for($pdo, $kurikulum_key);
        $lines = [];
        $sumber = [];
        // Batasi hanya untuk prompt (teks lengkap tetap tersimpan di DB).
        $per_doc_max = 7000;
        $seen_docs = [];
        $fase = '';
        if (preg_match('/\b(1|2|i|ii)\b/i', $kelas) && !preg_match('/\b(10|11|12|vii|viii|ix|x|xi|xii)\b/i', $kelas)) $fase = 'Fase A';
        elseif (preg_match('/\b(3|4|iii|iv)\b/i', $kelas)) $fase = 'Fase B';
        elseif (preg_match('/\b(5|6|v|vi)\b/i', $kelas)) $fase = 'Fase C';
        elseif (preg_match('/\b(7|8|9|vii|viii|ix)\b/i', $kelas)) $fase = 'Fase D';
        elseif (preg_match('/\b(10|x)\b/i', $kelas)) $fase = 'Fase E';
        elseif (preg_match('/\b(11|12|13|xi|xii|xiii)\b/i', $kelas)) $fase = 'Fase F';
        $keywords = array_values(array_unique(array_filter([$mapel, $fase, $kelas])));
        if ($mapel !== '') {
            // Variasi penulisan mapel (mis. "Al-Qur'an Hadis" -> "Qur'an", "Hadis").
            foreach (preg_split('/[^A-Za-z0-9]+/', $mapel) ?: [] as $w) {
                if (mb_strlen($w) >= 4) $keywords[] = $w;
            }
            $keywords = array_values(array_unique($keywords));
        }
        foreach ($rows as $r) {
            $nama = trim((string)($r['nama_dokumen'] ?? 'Dokumen Kurikulum'));
            $url = trim((string)($r['sumber_url'] ?? ''));
            // Hanya pakai teks yang sudah tersimpan. Ekstraksi dilakukan terpisah
            // lewat admin agar request generator tidak berat/timeout di hosting.
            $isi = trim((string)($r['isi_ringkas'] ?? ''));
            $label = $nama . ($url !== '' ? ' (' . $url . ')' : '');
            // Hindari dokumen duplikat (mis. upload berulang) memenuhi prompt.
            $dedupe_key = $nama . '|' . $url . '|' . mb_strlen($isi);
            if (isset($seen_docs[$dedupe_key])) continue;
            $seen_docs[$dedupe_key] = true;
            $sumber[] = $label;
            if ($isi !== '') {
                $total_chars = mb_strlen($isi);
                if ($total_chars > $per_doc_max) {
                    // Cari bagian Fase yang didahului nama mapel (bagian CP mapel tersebut).
                    $preferred = [];
                    if ($fase !== '' && $mapel !== '') {
                        $candidates = [];
                        $off = 0;
                        while (($pos = mb_stripos($isi, $fase, $off)) !== false) {
                            $pre_start = max(0, $pos - 25000);
                            $before = mb_substr($isi, $pre_start, $pos - $pre_start);
                            $mapel_pos = mb_strripos($before, $mapel);
                            if ($mapel_pos !== false) {
                                // Semakin dekat judul mapel ke Fase, semakin relevan.
                                $candidates[] = ['pos' => $pos, 'dist' => ($pos - $pre_start) - $mapel_pos];
                            }
                            $off = $pos + mb_strlen($fase);
                        }
                        usort($candidates, static function ($a, $b) { return $a['dist'] <=> $b['dist']; });
                        foreach (array_slice($candidates, 0, 4) as $c) {
                            $preferred[] = [max(0, $c['pos'] - 700), min($total_chars, $c['pos'] + 2600)];
                        }
                    }
                    $isi = kurikulum_ref_excerpt($isi, $keywords, $per_doc_max, $preferred);
                }
                $lines[] = '--- REFERENSI KURIKULUM DIUNGGAH ADMIN: ' . $label . ' ---';
                $lines[] = $isi;
            } else {
                $lines[] = '- Referensi admin: ' . $label . ' (file/teks belum bisa diekstrak; ikuti judul/sumber ini sebagai acuan utama).';
            }
        }
        return ['lines' => $lines, 'sources' => $sumber, 'has_upload' => !empty($rows)];
    }
}
