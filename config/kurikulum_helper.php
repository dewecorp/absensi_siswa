<?php
// Helper referensi kurikulum (upload admin -> dipakai generator AI)
if (!function_exists('kurikulum_ref_ensure_schema')) {
    function kurikulum_ref_ensure_schema(PDO $pdo): void {
        static $done = [];
        $key = spl_object_id($pdo);
        if (empty($done[$key])) {
            $done[$key] = true;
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
                $pdo->exec("CREATE TABLE IF NOT EXISTS tb_kurikulum_referensi_meta (
                    meta_key VARCHAR(80) NOT NULL PRIMARY KEY,
                    meta_value TEXT NULL,
                    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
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
        if (function_exists('kurikulum_ref_sync_bundle')) {
            kurikulum_ref_sync_bundle($pdo);
        }
    }
}

if (!function_exists('kurikulum_ref_bundle_path')) {
    function kurikulum_ref_bundle_path(): string {
        return dirname(__DIR__) . '/data/kurikulum/referensi.json';
    }
}

if (!function_exists('kurikulum_ref_is_authoring_environment')) {
    /**
     * Main project adalah satu-satunya sumber referensi kurikulum.
     * Hosting client (paket non-internal) hanya menerima bundle read-only.
     */
    function kurikulum_ref_is_authoring_environment(): bool {
        if (function_exists('simad_feature_is_local_environment') && simad_feature_is_local_environment()) {
            return true;
        }
        if (function_exists('simad_feature_config')) {
            $config = simad_feature_config();
            if (is_array($config) && !empty($config['package']['is_internal'])) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('kurikulum_ref_bundle_hash')) {
    function kurikulum_ref_bundle_hash(array $documents): string {
        $json = json_encode($documents, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return hash('sha256', is_string($json) ? $json : '[]');
    }
}

if (!function_exists('kurikulum_ref_bundle_documents')) {
    function kurikulum_ref_bundle_documents(PDO $pdo): array {
        $rows = $pdo->query("SELECT kurikulum_key, nama_dokumen, jenis_dokumen, sumber_url, isi_ringkas, file_hash, updated_at
            FROM tb_kurikulum_referensi WHERE is_active=1
            ORDER BY kurikulum_key ASC, updated_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $docs = [];
        foreach ($rows as $row) {
            $key = trim((string)($row['kurikulum_key'] ?? ''));
            $nama = trim((string)($row['nama_dokumen'] ?? ''));
            if ($key === '' || $nama === '') continue;
            $isi = (string)($row['isi_ringkas'] ?? '');
            $url = trim((string)($row['sumber_url'] ?? ''));
            $hash = trim((string)($row['file_hash'] ?? ''));
            $updated = trim((string)($row['updated_at'] ?? ''));
            if ($updated === '') $updated = date('Y-m-d H:i:s');
            $docs[] = [
                'kurikulum_key' => $key,
                'nama_dokumen' => $nama,
                'jenis_dokumen' => trim((string)($row['jenis_dokumen'] ?? 'umum')) ?: 'umum',
                'sumber_url' => ($url !== '' ? $url : null),
                'isi_ringkas' => $isi,
                'file_hash' => ($hash !== '' ? $hash : null),
                'updated_at' => $updated,
            ];
        }
        return $docs;
    }
}

if (!function_exists('kurikulum_ref_export_bundle')) {
    /**
     * Tulis referensi aktif main project ke bundle yang ikut update aplikasi.
     * @return array{ok:bool,version?:string,documents?:int,path?:string,error?:string}
     */
    function kurikulum_ref_export_bundle(PDO $pdo, ?string $path = null): array {
        $path = $path ?: kurikulum_ref_bundle_path();
        try {
            $docs = kurikulum_ref_bundle_documents($pdo);
            $version = kurikulum_ref_bundle_hash($docs);
            $payload = [
                'schema' => 1,
                'source' => 'main-project',
                'version' => $version,
                'generated_at' => date('c'),
                'documents' => $docs,
            ];
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            if (!is_string($json)) {
                return ['ok' => false, 'error' => 'encode_failed'];
            }
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                return ['ok' => false, 'error' => 'mkdir_failed'];
            }
            $tmp = $path . '.tmp-' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
                return ['ok' => false, 'error' => 'write_failed'];
            }
            if (!@rename($tmp, $path)) {
                @unlink($path);
                if (!@rename($tmp, $path)) {
                    @unlink($tmp);
                    return ['ok' => false, 'error' => 'rename_failed'];
                }
            }
            return ['ok' => true, 'version' => $version, 'documents' => count($docs), 'path' => $path];
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('kurikulum_ref_meta_get')) {
    function kurikulum_ref_meta_get(PDO $pdo, string $key): string {
        try {
            $st = $pdo->prepare("SELECT meta_value FROM tb_kurikulum_referensi_meta WHERE meta_key=? LIMIT 1");
            $st->execute([$key]);
            $val = $st->fetchColumn();
            return is_string($val) ? $val : '';
        } catch (Throwable $e) {
            return '';
        }
    }
}

if (!function_exists('kurikulum_ref_meta_set')) {
    function kurikulum_ref_meta_set(PDO $pdo, string $key, string $value): void {
        $pdo->prepare("INSERT INTO tb_kurikulum_referensi_meta (meta_key, meta_value) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value), updated_at=NOW()")->execute([$key, $value]);
    }
}

if (!function_exists('kurikulum_ref_import_bundle')) {
    /**
     * Impor bundle main project ke DB client. Hanya berjalan bila versi bundle berubah.
     * @return array{ok:bool,unchanged?:bool,imported?:int,version?:string,error?:string}
     */
    function kurikulum_ref_import_bundle(PDO $pdo, ?string $path = null, bool $force = false): array {
        $path = $path ?: kurikulum_ref_bundle_path();
        if (!is_file($path) || !is_readable($path)) {
            return ['ok' => false, 'error' => 'bundle_missing'];
        }
        $raw = @file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return ['ok' => false, 'error' => 'bundle_empty'];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || (int)($decoded['schema'] ?? 0) !== 1 || !isset($decoded['documents']) || !is_array($decoded['documents'])) {
            return ['ok' => false, 'error' => 'bundle_invalid'];
        }
        $docs = [];
        foreach ($decoded['documents'] as $doc) {
            if (!is_array($doc)) continue;
            $key = trim((string)($doc['kurikulum_key'] ?? ''));
            $nama = trim((string)($doc['nama_dokumen'] ?? ''));
            if ($key === '' || $nama === '') continue;
            $url = trim((string)($doc['sumber_url'] ?? ''));
            $hash = trim((string)($doc['file_hash'] ?? ''));
            $updated = trim((string)($doc['updated_at'] ?? ''));
            $ts = $updated !== '' ? strtotime($updated) : false;
            if ($ts === false) $updated = date('Y-m-d H:i:s');
            $docs[] = [
                'kurikulum_key' => $key,
                'nama_dokumen' => $nama,
                'jenis_dokumen' => trim((string)($doc['jenis_dokumen'] ?? 'umum')) ?: 'umum',
                'sumber_url' => ($url !== '' ? $url : null),
                'isi_ringkas' => (string)($doc['isi_ringkas'] ?? ''),
                'file_hash' => ($hash !== '' ? $hash : null),
                'updated_at' => $updated,
            ];
        }
        $version = kurikulum_ref_bundle_hash($docs);
        if (!$force && kurikulum_ref_meta_get($pdo, 'bundle_version') === $version) {
            return ['ok' => true, 'unchanged' => true, 'imported' => 0, 'version' => $version];
        }
        try {
            $pdo->beginTransaction();
            $pdo->exec("DELETE FROM tb_kurikulum_referensi");
            $st = $pdo->prepare("INSERT INTO tb_kurikulum_referensi
                (kurikulum_key, nama_dokumen, jenis_dokumen, file_path, file_hash, sumber_url, isi_ringkas, ekstrak_status, ekstrak_error, ekstrak_at, is_active, created_by, created_at, updated_at)
                VALUES (?, ?, ?, NULL, ?, ?, ?, ?, NULL, ?, 1, NULL, ?, ?)");
            $now = date('Y-m-d H:i:s');
            foreach ($docs as $doc) {
                $text = (string)$doc['isi_ringkas'];
                $status = $text !== '' ? 'done' : 'none';
                $st->execute([
                    $doc['kurikulum_key'],
                    $doc['nama_dokumen'],
                    $doc['jenis_dokumen'],
                    $doc['file_hash'],
                    $doc['sumber_url'],
                    $text,
                    $status,
                    ($status === 'done' ? $doc['updated_at'] : null),
                    $doc['updated_at'],
                    $doc['updated_at'],
                ]);
            }
            kurikulum_ref_meta_set($pdo, 'bundle_version', $version);
            kurikulum_ref_meta_set($pdo, 'bundle_synced_at', $now);
            kurikulum_ref_meta_set($pdo, 'bundle_source', 'main-project');
            $pdo->commit();
            return ['ok' => true, 'unchanged' => false, 'imported' => count($docs), 'version' => $version];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}

if (!function_exists('kurikulum_ref_sync_bundle')) {
    /**
     * Sinkronisasi lazy di client: bundle versi baru langsung dipakai generator.
     */
    function kurikulum_ref_sync_bundle(PDO $pdo, bool $force = false): array {
        static $done = [];
        $key = spl_object_id($pdo);
        if (!$force && !empty($done[$key])) {
            return $done[$key];
        }
        if (kurikulum_ref_is_authoring_environment()) {
            $done[$key] = ['ok' => true, 'unchanged' => true, 'skipped' => 'authoring'];
            return $done[$key];
        }
        $result = kurikulum_ref_import_bundle($pdo);
        $done[$key] = $result;
        return $result;
    }
}

if (!function_exists('kurikulum_ref_pdf_parse_string')) {
    // Decode PDF literal string "(...)" mulai dari posisi $i (di dalam tanda kurung).
    function kurikulum_ref_pdf_parse_string(string $s, int &$i): string {
        $n = strlen($s);
        $out = '';
        $i++; // lewati '('
        while ($i < $n) {
            $c = $s[$i];
            if ($c === '\\') {
                $i++;
                if ($i >= $n) break;
                $e = $s[$i];
                $map = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\x0C", '(' => '(', ')' => ')', '\\' => '\\'];
                if (isset($map[$e])) {
                    $out .= $map[$e];
                    $i++;
                } elseif ($e === "\n") {
                    $i++;
                } elseif ($e === "\r") {
                    $i++;
                    if ($i < $n && $s[$i] === "\n") $i++;
                } elseif ($e >= '0' && $e <= '7') {
                    $oct = '';
                    $k = 0;
                    while ($k < 3 && $i < $n && $s[$i] >= '0' && $s[$i] <= '7') {
                        $oct .= $s[$i];
                        $i++;
                        $k++;
                    }
                    $out .= chr(octdec($oct) & 0xFF);
                } else {
                    $out .= $e;
                    $i++;
                }
            } elseif ($c === ')') {
                $i++;
                break;
            } else {
                $out .= $c;
                $i++;
            }
        }
        return $out;
    }
}

if (!function_exists('kurikulum_ref_pdf_text_ops')) {
    // Ambil teks dari operator Tj/TJ pada content stream PDF.
    function kurikulum_ref_pdf_text_ops(string $c): string {
        $out = '';
        $n = strlen($c);
        $i = 0;
        while ($i < $n) {
            $ch = $c[$i];
            if ($ch === '(') {
                $str = kurikulum_ref_pdf_parse_string($c, $i);
                $rest = substr($c, $i, 24);
                if (preg_match('/^\s*(Tj|\'|")/', $rest)) {
                    $out .= $str . ' ';
                }
            } elseif ($ch === '[') {
                $j = $i + 1;
                $arr = '';
                while ($j < $n && $c[$j] !== ']') {
                    if ($c[$j] === '(') {
                        $arr .= kurikulum_ref_pdf_parse_string($c, $j);
                    } else {
                        $j++;
                    }
                }
                if (preg_match('/^\]\s*TJ/', substr($c, $j, 8))) {
                    $out .= $arr . ' ';
                }
                $i = $j + 1;
            } elseif (substr($c, $i, 2) === 'Td' || substr($c, $i, 2) === 'TD' || substr($c, $i, 2) === 'T*') {
                $out .= "\n";
                $i += 2;
            } else {
                $i++;
            }
        }
        return $out;
    }
}

if (!function_exists('kurikulum_ref_pdf_text_builtin')) {
    // Ekstraktor PDF mandiri: tanpa shell_exec, tanpa Composer/vendor.
    // Bekerja untuk PDF bertekstual (bukan hasil scan). FlateDecode via zlib.
    function kurikulum_ref_pdf_text_builtin(string $file_path): string {
        if (!is_file($file_path) || !function_exists('gzuncompress')) return '';
        $data = @file_get_contents($file_path);
        if ($data === false || $data === '') return '';
        $text = '';
        $off = 0;
        $len = strlen($data);
        while (($p = strpos($data, 'stream', $off)) !== false) {
            $start = $p + 6;
            if ($start + 1 < $len && substr($data, $start, 2) === "\r\n") {
                $start += 2;
            } elseif ($start < $len && ($data[$start] === "\n" || $data[$start] === "\r")) {
                $start++;
            }
            $end = strpos($data, 'endstream', $start);
            if ($end === false) break;
            $raw = substr($data, $start, $end - $start);
            $dict_start = strrpos(substr($data, 0, $p), '<<');
            $dict = $dict_start !== false ? substr($data, $dict_start, $p - $dict_start) : '';
            $off = $end + 9;
            // Lewati gambar/objek non-teks.
            if (stripos($dict, '/Image') !== false || stripos($dict, '/FontFile') !== false) continue;
            $content = $raw;
            if (stripos($dict, 'FlateDecode') !== false) {
                $content = @gzuncompress($raw);
                if ($content === false) $content = @gzinflate($raw);
            }
            if (!is_string($content) || $content === '') continue;
            if (strpos($content, 'Tj') === false && strpos($content, 'TJ') === false) continue;
            $text .= kurikulum_ref_pdf_text_ops($content);
            // Batasi memori: 4 juta karakter sudah lebih dari cukup untuk acuan.
            if (strlen($text) > 8000000) break;
        }
        if ($text !== '' && !mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
        }
        return $text;
    }
}

if (!function_exists('kurikulum_ref_load_pdfparser')) {
    // Muat smalot/pdfparser tanpa Composer. Paket disalin ke config/pdfparser/
    // supaya tetap tersedia di hosting yang tidak punya vendor/ atau shell_exec.
    function kurikulum_ref_load_pdfparser(): bool {
        if (class_exists('\\Smalot\\PdfParser\\Parser')) return true;
        $vendorAutoload = dirname(__DIR__) . '/vendor/autoload.php';
        if (is_file($vendorAutoload)) {
            try { require_once $vendorAutoload; } catch (Throwable $e) { /* ignore */ }
            if (class_exists('\\Smalot\\PdfParser\\Parser')) return true;
        }
        $base = __DIR__ . '/pdfparser/Smalot/PdfParser/';
        if (is_file($base . 'Parser.php')) {
            spl_autoload_register(static function ($class) use ($base) {
                $prefix = 'Smalot\\PdfParser\\';
                if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
                $rel = str_replace('\\', '/', substr($class, strlen($prefix)));
                $file = $base . $rel . '.php';
                if (is_file($file)) require_once $file;
            });
            return class_exists('\\Smalot\\PdfParser\\Parser');
        }
        return false;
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
                if (kurikulum_ref_load_pdfparser() && class_exists('\\Smalot\\PdfParser\\Parser')) {
                    try {
                        $parser = new \Smalot\PdfParser\Parser();
                        $pdf = $parser->parseFile($file_path);
                        $text = (string)$pdf->getText();
                    } catch (Throwable $e) {
                        $text = '';
                    }
                }
            }
            // 3) Fallback mandiri (tanpa shell/vendor) untuk hosting terbatas.
            if (trim($text) === '' && function_exists('kurikulum_ref_pdf_text_builtin')) {
                try {
                    $text = (string)kurikulum_ref_pdf_text_builtin($file_path);
                } catch (Throwable $e) {
                    $text = '';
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

if (!function_exists('kurikulum_ref_pdf_engine_info')) {
    // Info diagnostik: mesin mana yang tersedia di server untuk membaca PDF.
    function kurikulum_ref_pdf_engine_info(): array {
        $has_lib = kurikulum_ref_load_pdfparser();
        return [
            'shell'   => function_exists('shell_exec'),
            'library' => $has_lib,
            'bundled' => is_file(__DIR__ . '/pdfparser/Smalot/PdfParser/Parser.php'),
            'builtin' => function_exists('kurikulum_ref_pdf_text_builtin'),
            'zip'     => class_exists('ZipArchive'),
        ];
    }
}

if (!function_exists('kurikulum_ref_text_quality_ok')) {
    // Tolak hasil ekstraksi yang isinya hampir semua newline/karakter rusak.
    function kurikulum_ref_text_quality_ok(string $text): bool {
        $len = strlen($text);
        if ($len < 200) return false;
        $nl = substr_count($text, "\n");
        if ($nl / $len > 0.35) return false;
        $sample = substr($text, 0, 20000);
        $printable = preg_match_all('/[\x20-\x7E\xA0-\xFF\n\r\t]/', $sample);
        return ($printable / max(1, strlen($sample))) > 0.85;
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
                // Muat library PDF bawaan. Ekstensi PHP "pdf"/PDFlib tidak dipakai
                // karena bukan pembaca teks PDF.
                kurikulum_ref_load_pdfparser();
            }
            $text = kurikulum_ref_extract_text($file_path);
            if (trim($text) === '' || ($ext === 'pdf' && !kurikulum_ref_text_quality_ok($text))) {
                $msg = $ext === 'pdf'
                    ? 'PDF tidak mengandung teks yang bisa dibaca. Kemungkinan hasil scan/gambar (butuh OCR). Upload DOCX/TXT atau isi ringkasan manual.'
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

if (!function_exists('kurikulum_ref_kategori_labels')) {
    // Kategori kurikulum generik. Dipakai bersama oleh halaman referensi admin
    // dan dropdown generator agar nama tidak di-hardcode di banyak tempat.
    function kurikulum_ref_kategori_labels(): array {
        return [
            'CP_BSKAP_046' => 'CP Mapel Umum',
            'CP_PAI_9941' => 'CP Mapel Agama',
            'KMA_1503_KBC' => 'Pedoman Kurikulum',
            'LAINNYA' => 'Lainnya',
        ];
    }
}

if (!function_exists('kurikulum_ref_kurikulum_options')) {
    // Opsi kurikulum: label CP diambil dari nama dokumen referensi aktif agar
    // sinkron dengan yang tampil di generator. Non-CP tetap memakai kategori.
    function kurikulum_ref_kurikulum_options(PDO $pdo): array {
        kurikulum_ref_ensure_schema($pdo);
        $out = kurikulum_ref_kategori_labels();
        try {
            $rows = $pdo->query("SELECT kurikulum_key, jenis_dokumen, nama_dokumen FROM tb_kurikulum_referensi WHERE is_active=1 ORDER BY updated_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $r) {
                $k = trim((string)($r['kurikulum_key'] ?? ''));
                if ($k === '' || $k === 'UMUM') continue;
                if (kurikulum_ref_is_cp_doc($r)) {
                    $nama = trim((string)($r['nama_dokumen'] ?? ''));
                    if ($nama !== '') $out[$k] = $nama;
                } elseif (!isset($out[$k])) {
                    $nama = trim((string)($r['nama_dokumen'] ?? ''));
                    $out[$k] = $nama !== '' ? $nama : $k;
                }
            }
        } catch (Throwable $e) {
            // biarkan kategori inti bila query gagal
        }
        return $out;
    }
}

if (!function_exists('kurikulum_ref_normalize_input_key')) {
    // Samakan nilai dari form generator (termasuk kode lama) ke kunci referensi.
    function kurikulum_ref_normalize_input_key(PDO $pdo, string $key): string {
        $opts = kurikulum_ref_kurikulum_options($pdo);
        $key = trim($key);
        if (isset($opts[$key])) return $key;
        $legacy = [
            'PERMENDIKDASMEN_046' => 'CP_BSKAP_046',
            'MENDIKDASMEN' => 'CP_BSKAP_046',
            'MERDEKA' => 'CP_BSKAP_046',
            'DEEPP_LEARNING' => 'CP_BSKAP_046',
            'KMA' => 'KMA_1503_KBC',
            'KMA_1503' => 'KMA_1503_KBC',
            'KBC' => 'KMA_1503_KBC',
        ];
        if (isset($legacy[$key]) && isset($opts[$legacy[$key]])) return $legacy[$key];
        $first = array_key_first($opts);
        return $first !== null ? $first : 'CP_BSKAP_046';
    }
}

if (!function_exists('kurikulum_ref_cp_options')) {
    // Opsi generator: HANYA dokumen CP. Pedoman implementasi (KMA/KBC) tidak
    // dimasukkan ke generator; generator cukup memakai CP resmi.
    // Label = nama dokumen CP pada referensi aktif (bukan hardcode nama kurikulum),
    // agar guru melihat nama kurikulum yang benar-benar dipakai generator.
    function kurikulum_ref_cp_options(PDO $pdo): array {
        kurikulum_ref_ensure_schema($pdo);
        $core = ['CP_BSKAP_046', 'CP_PAI_9941'];
        $out = [];
        try {
            $rows = $pdo->query("SELECT kurikulum_key, jenis_dokumen, nama_dokumen FROM tb_kurikulum_referensi WHERE is_active=1 ORDER BY updated_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($rows as $r) {
                $k = trim((string)($r['kurikulum_key'] ?? ''));
                if ($k === '' || isset($out[$k])) continue;
                if (!kurikulum_ref_is_cp_doc($r)) continue;
                $nama = trim((string)($r['nama_dokumen'] ?? ''));
                $out[$k] = $nama !== '' ? $nama : $k;
            }
        } catch (Throwable $e) {
            // biarkan fallback bila query gagal
        }
        // Kategori CP inti tetap harus ada walau dokumennya belum diunggah.
        if (!isset($out['CP_BSKAP_046'])) $out['CP_BSKAP_046'] = 'CP Mapel Umum';
        if (!isset($out['CP_PAI_9941'])) $out['CP_PAI_9941'] = 'CP Mapel Agama';
        // Urutkan kategori inti di depan, kunci CP lain menyusul sesuai referensi.
        $ordered = [];
        foreach ($core as $k) {
            if (isset($out[$k])) $ordered[$k] = $out[$k];
        }
        foreach ($out as $k => $v) {
            if (!isset($ordered[$k])) $ordered[$k] = $v;
        }
        return $ordered;
    }
}

if (!function_exists('kurikulum_ref_normalize_cp_input_key')) {
    function kurikulum_ref_normalize_cp_input_key(PDO $pdo, string $key): string {
        $opts = kurikulum_ref_cp_options($pdo);
        $key = trim($key);
        if (isset($opts[$key])) return $key;
        return 'CP_BSKAP_046';
    }
}

if (!function_exists('kurikulum_ref_is_cp_doc')) {
    // Dokumen CP saja (untuk konteks generator). KMA/KBC bukan dokumen CP.
    function kurikulum_ref_is_cp_doc(array $row): bool {
        $j = strtolower(trim((string)($row['jenis_dokumen'] ?? '')));
        if (in_array($j, ['cp', 'cp_pai', 'cp_agama'], true)) return true;
        $n = mb_strtolower((string)($row['nama_dokumen'] ?? ''));
        return (bool)preg_match('/\bcp\b|capaian pembelajaran/i', $n);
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
            'CP_PAI_9941' => 'KMA_1503_KBC',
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

if (!function_exists('kurikulum_ref_fase_letter')) {
    // Fase Kurikulum Merdeka (huruf) dari nama/nomor kelas.
    function kurikulum_ref_fase_letter(string $kelas): string {
        $k = strtoupper(trim($kelas));
        if ($k === '') return '';
        $k = preg_replace('/^KELAS\s+/u', '', $k);
        $peta = [
            'I' => 'A', '1' => 'A', 'II' => 'A', '2' => 'A',
            'III' => 'B', '3' => 'B', 'IV' => 'B', '4' => 'B',
            'V' => 'C', '5' => 'C', 'VI' => 'C', '6' => 'C',
            'VII' => 'D', '7' => 'D', 'VIII' => 'D', '8' => 'D', 'IX' => 'D', '9' => 'D',
            'X' => 'E', '10' => 'E', 'XI' => 'F', '11' => 'F', 'XII' => 'F', '12' => 'F',
        ];
        if (isset($peta[$k])) return $peta[$k];
        if (preg_match('/\b(XII|XI|X|IX|VIII|VII|VI|V|IV|III|II|I)\b/u', $k, $m) && isset($peta[$m[1]])) {
            return $peta[$m[1]];
        }
        if (preg_match('/\b(1[0-2]|[1-9])\b/u', $k, $m) && isset($peta[$m[1]])) {
            return $peta[$m[1]];
        }
        return '';
    }
}

if (!function_exists('kurikulum_ref_mapel_kind')) {
    // Jenis mapel untuk memilih sumber CP yang benar.
    // PAI madrasah (SKI, Al-Qur'an Hadis, Akidah Akhlak, Fikih, Bahasa Arab)
    // memakai CP PAI & Bahasa Arab Kemenag, BUKAN CP PAI terpadu BSKAP 046.
    function kurikulum_ref_mapel_kind(string $mapel): string {
        $m = strtoupper(preg_replace('/[^A-Za-z0-9]+/u', ' ', $mapel));
        $m = preg_replace('/\s+/', ' ', trim($m));
        if (strpos($m, 'SKI') !== false || strpos($m, 'SEJARAH KEBUDAYAAN') !== false || strpos($m, 'SEJARAH PERADABAN') !== false) return 'ski';
        if ((strpos($m, 'QUR') !== false && strpos($m, 'HADIS') !== false) || strpos($m, 'QURDIS') !== false) return 'qurdis';
        if (strpos($m, 'AKIDAH') !== false || strpos($m, 'AKHLAK') !== false) return 'akidah';
        if (strpos($m, 'FIKIH') !== false || strpos($m, 'FIQIH') !== false) return 'fikih';
        if (strpos($m, 'BAHASA ARAB') !== false || strpos($m, 'BAHASAARAB') !== false) return 'arab';
        return 'umum';
    }
}

if (!function_exists('kurikulum_ref_cp_aliases')) {
    function kurikulum_ref_cp_aliases(string $mapel): array {
        if (stripos($mapel, 'IPAS') !== false || stripos($mapel, 'alam dan sosial') !== false) {
            return ['IPAS', 'Ilmu Pengetahuan Alam dan Sosial'];
        }
        $kind = kurikulum_ref_mapel_kind($mapel);
        $out = [];
        switch ($kind) {
            case 'ski':
                $out = ['Sejarah Kebudayaan Islam', 'Sejarah Peradaban Islam'];
                break;
            case 'qurdis':
                $out = ["Al-Qur'an Hadis", "Qur'an Hadis", "Al-Qur'an", "Qur'an"];
                break;
            case 'akidah':
                $out = ['Akidah Akhlak', 'Akidah', 'Akhlak'];
                break;
            case 'fikih':
                $out = ['Fikih', 'Fiqih'];
                break;
            case 'arab':
                $out = ['Bahasa Arab'];
                break;
            default:
                $out = [$mapel];
                foreach (preg_split('/[^A-Za-z0-9]+/u', $mapel) ?: [] as $w) {
                    if (mb_strlen($w) >= 5) $out[] = $w;
                }
        }
        $out = array_values(array_unique(array_filter($out, static function ($a) {
            return mb_strlen(trim((string)$a)) >= 4;
        })));
        return $out;
    }
}

if (!function_exists('kurikulum_ref_cp_norm')) {
    function kurikulum_ref_cp_norm(string $s): string {
        $s = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $s);
        $s = str_replace(['’', '‘', '`', '´'], "'", $s);
        $s = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $s);
        $s = preg_replace('/[ ]{2,}/u', ' ', $s);
        $s = preg_replace('/\s*-\s*\d{1,3}\s*-\s*/u', ' ', $s);
        return trim($s);
    }
}

if (!function_exists('kurikulum_ref_cp_extract')) {
    // Ambil rumusan CP untuk fase tertentu dari teks dokumen kurikulum.
    // Mendukung dokumen CP PAI & Bahasa Arab (per mapel) dan CP BSKAP (per mapel/fase).
    function kurikulum_ref_cp_extract(string $text, string $fase_letter, array $aliases, int $max_chars = 2200): string {
        $flat = kurikulum_ref_cp_norm($text);
        $len = mb_strlen($flat);
        $letter = strtoupper(trim($fase_letter));
        if ($len === 0 || $letter === '' || !$aliases) return '';

        $section_starts = [];
        // Cocokkan nama mapel sebagai KATA UTUH. Tanpa ini "IPAS" ikut cocok di
        // dalam kata "berpartisipasi" dan CP mapel lain ikut terambil.
        $is_boundary = static function (string $hay, int $pos, string $alias): bool {
            if ($pos > 0) {
                $prev = mb_substr($hay, $pos - 1, 1);
                if ($prev !== '' && preg_match('/[\p{L}\p{N}]/u', $prev)) return false;
            }
            $next = mb_substr($hay, $pos + mb_strlen($alias), 1);
            if ($next !== '' && preg_match('/[\p{L}\p{N}]/u', $next)) return false;
            return true;
        };
        foreach ($aliases as $alias) {
            $off = 0;
            $found = 0;
            while (($p = mb_stripos($flat, $alias, $off)) !== false && $found < 40) {
                $off = $p + max(1, mb_strlen($alias));
                if (!$is_boundary($flat, $p, $alias)) continue;
                $found++;
                $before = rtrim(mb_substr($flat, max(0, $p - 110), min(110, $p)));
                // Judul bagian harus tepat diakhiri "CAPAIAN PEMBELAJARAN" (atau "CP")
                // sebelum nama mapel, agar frasa "Capaian Pembelajaran ... PAI dan
                // Bahasa Arab" di bagian mukadimah tidak dianggap judul mapel.
                if (preg_match('/CAPAIAN PEMBELAJARAN\s*$/iu', $before) || preg_match('/\bCP\s*$/iu', $before)) {
                    $section_starts[] = $p;
                }
            }
        }
        // Heading "CAPAIAN PEMBELAJARAN ... mapel" (nama mapel muncul setelah judul).
        if (empty($section_starts)) {
            $off = 0;
            while (($p = mb_stripos($flat, 'CAPAIAN PEMBELAJARAN', $off)) !== false) {
                $after = mb_substr($flat, $p, 260);
                foreach ($aliases as $alias) {
                    $p2 = mb_stripos($after, $alias);
                    if ($p2 !== false && $is_boundary($after, $p2, $alias)) {
                        $section_starts[] = $p;
                        break;
                    }
                }
                $off = $p + 20;
                if (count($section_starts) > 30) break;
            }
        }
        // Fallback: kemunculan mapel pertama (kata utuh).
        if (empty($section_starts)) {
            foreach ($aliases as $alias) {
                $off = 0;
                while (($p = mb_stripos($flat, $alias, $off)) !== false) {
                    if ($is_boundary($flat, $p, $alias)) { $section_starts[] = $p; break 2; }
                    $off = $p + max(1, mb_strlen($alias));
                }
            }
        }
        $section_starts = array_values(array_unique($section_starts));
        if (!$section_starts) return '';

        $best = '';
        foreach ($section_starts as $sec) {
            $fase_pos = mb_stripos($flat, 'Fase ' . $letter, $sec);
            if ($fase_pos === false) continue;
            // Batas blok: Fase berikutnya setelah fase target (D setelah C, dst.).
            $end = $len;
            $order = ['A', 'B', 'C', 'D', 'E', 'F'];
            $idx = array_search($letter, $order, true);
            if ($idx !== false) {
                for ($oi = $idx + 1; $oi < count($order); $oi++) {
                    $q = mb_stripos($flat, 'Fase ' . $order[$oi], $fase_pos + 1);
                    if ($q !== false && $q < $end) $end = $q;
                }
            }
            // Jangan menyeberang ke bagian mapel lain.
            $next_section = mb_stripos($flat, 'CAPAIAN PEMBELAJARAN', $fase_pos + 5);
            if ($next_section !== false && $next_section < $end) $end = $next_section;

            $block = mb_substr($flat, $fase_pos, max(0, $end - $fase_pos));
            $pada = mb_stripos($block, 'Pada akhir');
            $start = ($pada !== false) ? $fase_pos + $pada : $fase_pos;
            $piece = trim(mb_substr($flat, $start, min($max_chars, $end - $start)));
            // Buang hanya ekor nomor/judul fase yang ikut terbawa, JANGAN memotong
            // kalimat "Pada akhir fase X" di awal rumusan CP.
            $piece = preg_replace('/\s+\d+\.\s*$/u', '', $piece);
            $piece = preg_replace('/\s+[IVX]+\.\s*$/u', '', $piece);
            $piece = trim($piece);
            if (mb_strlen($piece) >= 40) {
                $best = $piece;
                break;
            }
        }
        return $best;
    }
}

if (!function_exists('kurikulum_ref_all_active')) {
    function kurikulum_ref_all_active(PDO $pdo): array {
        kurikulum_ref_ensure_schema($pdo);
        try {
            $st = $pdo->query("SELECT * FROM tb_kurikulum_referensi WHERE is_active=1 ORDER BY updated_at DESC, id DESC");
            return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('kurikulum_ref_is_pai_doc')) {
    // Deteksi dokumen CP PAI & Bahasa Arab madrasah dari metadata (jenis/kunci)
    // maupun nama dokumen. Dipakai agar dokumen yang diunggah dengan pilihan
    // "CP PAI & Bahasa Arab" tetap dikenali walau namanya bebas.
    function kurikulum_ref_is_pai_doc(array $row): bool {
        $k = strtoupper(trim((string)($row['kurikulum_key'] ?? '')));
        if ($k === 'CP_PAI_9941') return true;
        $j = strtolower(trim((string)($row['jenis_dokumen'] ?? '')));
        if (in_array($j, ['cp_pai', 'cp_pai_ba', 'pai', 'cp_agama'], true)) return true;
        $n = mb_strtolower((string)($row['nama_dokumen'] ?? ''));
        return (bool)preg_match('/\bpai\b|bahasa arab|pendidikan agama islam|9941|kma\s*(?:no\.?\s*)?183/i', $n);
    }
}

if (!function_exists('kurikulum_ref_cp_text')) {
    // Cari CP resmi dari referensi aktif. Kembalikan ['text'=>..,'source'=>..].
    function kurikulum_ref_cp_text(PDO $pdo, string $kurikulum_key, string $mapel = '', string $kelas = '', int $max_chars = 2600): array {
        $kind = kurikulum_ref_mapel_kind($mapel);
        $is_pai = ($kind !== 'umum');
        $fase = kurikulum_ref_fase_letter($kelas);
        if ($fase === '') return ['text' => '', 'source' => ''];

        // CP PAI & Bahasa Arab diunggah admin dengan kunci "LAINNYA", jadi
        // pencarian CP harus menjangkau SELURUH referensi aktif, bukan hanya
        // kunci kurikulum yang sedang dipilih.
        $rows = kurikulum_ref_all_active($pdo);
        if (!$rows) return ['text' => '', 'source' => ''];

        $score = static function (array $row) use ($is_pai): int {
            $n = mb_strtolower((string)($row['nama_dokumen'] ?? ''));
            $s = 0;
            $is_pai_doc = kurikulum_ref_is_pai_doc($row);
            $is_bskap = (bool)preg_match('/\bbskap\b|\b046\b|cp terbaru/i', $n);
            if ($is_pai) {
                if ($is_pai_doc) $s += 200;
                if ($is_bskap) $s -= 200;
                if (preg_match('/kma|madrasah|kbc/i', $n)) $s += 30;
            } else {
                if ($is_bskap) $s += 100;
                if ($is_pai_doc) $s -= 200;
            }
            if (preg_match('/capaian pembelajaran|\bcp\b/i', $n)) $s += 20;
            return $s;
        };
        usort($rows, static function ($a, $b) use ($score) {
            return $score($b) <=> $score($a);
        });

        $aliases = kurikulum_ref_cp_aliases($mapel);
        foreach ($rows as $r) {
            $n = mb_strtolower((string)($r['nama_dokumen'] ?? ''));
            $is_pai_doc = kurikulum_ref_is_pai_doc($r);
            $is_bskap = (bool)preg_match('/\bbskap\b|\b046\b|cp terbaru/i', $n);
            // Mapel PAI madrasah HANYA memakai dokumen CP PAI & Bahasa Arab.
            if ($is_pai && !$is_pai_doc) continue;
            if ($is_pai && $is_bskap) continue;
            // Mapel umum tidak boleh memakai dokumen CP PAI.
            if (!$is_pai && $is_pai_doc && !$is_bskap) continue;

            $isi = trim((string)($r['isi_ringkas'] ?? ''));
            if ($isi === '') continue;
            $txt = kurikulum_ref_cp_extract($isi, $fase, $aliases, $max_chars);
            if ($txt !== '') {
                return ['text' => $txt, 'source' => trim((string)($r['nama_dokumen'] ?? 'Referensi Kurikulum'))];
            }
        }
        return ['text' => '', 'source' => ''];
    }
}

if (!function_exists('kurikulum_ref_cp_ringkas')) {
    // Ambil butir CP yang relevan untuk satu bab/topik dari teks CP resmi.
    // Dipakai agar kolom "Elemen & Ringkasan CP" tidak menyalin CP umum yang sama
    // ke semua bab (mis. semua bab Wali Sanga memakai CP dakwah Rasulullah).
    function kurikulum_ref_cp_ringkas(string $cp_text, string $judul = '', int $max_chars = 240): string {
        $text = kurikulum_ref_cp_norm($cp_text);
        if ($text === '') return '';

        // Buang awalan "Pada akhir fase X, murid memiliki kemampuan sebagai berikut."
        // agar penilaian relevansi fokus ke butir CP, bukan kalimat pembuka.
        $body = preg_replace('/^Pada akhir fase\s+[A-F][^.]*\.\s*/iu', '', $text);
        if ($body === null || trim($body) === '') $body = $text;

        // Pecah per butir/sub-butir: titik koma, bullet, atau penanda nomor "2.1.".
        $parts = preg_split('/;\s*|●\s*|•\s*|\s*(?=\d{1,2}\.\d{1,2}\.?\s*[A-Z])/u', $body) ?: [];
        $parts = array_values(array_filter(array_map('trim', $parts), static function ($p) {
            return mb_strlen((string)$p) >= 20;
        }));
        if (!$parts) $parts = [trim($body)];

        $title = mb_strtolower($judul);
        $tokens = preg_split('/[^a-z0-9]+/u', $title) ?: [];
        $stop = ['bab', 'materi', 'tentang', 'dengan', 'dalam', 'untuk', 'pada', 'kelas', 'semester', 'dan', 'atau', 'yang', 'serta', 'secara', 'bagian', 'topik', 'sub'];
        $tokens = array_values(array_diff(array_unique(array_filter($tokens, static function ($t) {
            return mb_strlen((string)$t) >= 4;
        })), $stop));
        // Sinonim domain: judul "Sunan ..." / "Wali ..." merujuk Wali Sanga.
        if (preg_match('/\b(sunan|wali)\b/u', $title)) {
            $tokens[] = 'wali';
            $tokens[] = 'sanga';
        }

        $best = '';
        $best_score = 0;
        foreach ($parts as $p) {
            $pl = mb_strtolower($p);
            $score = 0;
            foreach ($tokens as $t) {
                if (mb_strpos($pl, $t) !== false) {
                    $score += max(1, min(3, (int)ceil(mb_strlen($t) / 4)));
                }
            }
            if ($score > $best_score) {
                $best_score = $score;
                $best = $p;
            }
        }
        // Tidak ada kecocokan kata kunci: pakai butir pertama sebagai ringkasan.
        if ($best === '') $best = $parts[0];

        // Bersihkan nomor butir di awal/akhir.
        $best = preg_replace('/^\d+(?:\.\d+)*\.?\s*/u', '', $best) ?? $best;
        $best = preg_replace('/\s+\d+(?:\.\d+)*\.?\s*$/u', '', $best) ?? $best;
        $best = trim($best);
        if (mb_strlen($best) > $max_chars) {
            $best = rtrim(mb_substr($best, 0, $max_chars), " ,.;:") . '...';
        }
        return $best;
    }
}

if (!function_exists('kurikulum_ref_prompt_block')) {
    function kurikulum_ref_prompt_block(PDO $pdo, string $kurikulum_key, string $mapel = '', string $kelas = ''): array {
        $rows = kurikulum_ref_active_for($pdo, $kurikulum_key);
        $lines = [];
        $sumber = [];
        $cp_kind = kurikulum_ref_mapel_kind($mapel);
        $is_pai_mapel = ($cp_kind !== 'umum');

        // CP PAI & Bahasa Arab bisa diunggah admin dengan kunci "LAINNYA".
        // Untuk mapel PAI madrasah, sertakan dokumen itu sebagai acuan utama.
        if ($is_pai_mapel) {
            foreach (kurikulum_ref_all_active($pdo) as $extra) {
                if (!kurikulum_ref_is_pai_doc($extra)) continue;
                $xid = (int)($extra['id'] ?? 0);
                $dup = false;
                foreach ($rows as $r0) {
                    if ((int)($r0['id'] ?? 0) === $xid) { $dup = true; break; }
                }
                if (!$dup) $rows[] = $extra;
            }
        }

        // Ambil CP resmi yang paling relevan (mapel + fase) dan taruh di depan prompt.
        $cp_info = kurikulum_ref_cp_text($pdo, $kurikulum_key, $mapel, $kelas, 2800);
        if (trim((string)($cp_info['text'] ?? '')) !== '') {
            $lines[] = '--- CP RESMI WAJIB DIPAKAI: ' . trim((string)($cp_info['source'] ?? 'Referensi Kurikulum')) . ' ---';
            $lines[] = trim((string)$cp_info['text']);
            $lines[] = '--- AKHIR CP RESMI ---';
        }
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
            foreach (kurikulum_ref_cp_aliases($mapel) as $alias) {
                $keywords[] = $alias;
            }
            $keywords = array_values(array_unique($keywords));
        }
        foreach ($rows as $r) {
            // Generator hanya memakai dokumen CP (KMA/KBC bukan CP).
            if (!kurikulum_ref_is_cp_doc($r)) continue;
            $nama = trim((string)($r['nama_dokumen'] ?? 'Dokumen Kurikulum'));
            $nama_l = mb_strtolower($nama);
            $is_pai_doc = kurikulum_ref_is_pai_doc($r);
            $is_bskap_doc = (bool)preg_match('/\bbskap\b|\b046\b|cp terbaru/i', $nama_l);
            // Mapel agama/Bahasa Arab madrasah WAJIB memakai CP PAI & Bahasa Arab
            // (Kemenag), bukan CP BSKAP yang tidak mengatur mapel agama.
            if ($is_pai_mapel && $is_bskap_doc) continue;
            if (!$is_pai_mapel && $is_pai_doc && !$is_bskap_doc) continue;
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
