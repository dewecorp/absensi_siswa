<?php
// Konektor AI per guru untuk generate soal (Gemini + OpenAI/ChatGPT).
// Kunci API milik masing-masing guru (tersimpan di tb_guru, bukan admin).

if (!function_exists('ai_helper_schema')) {
    // Tambah kolom AI ke tb_guru bila belum ada. Dipanggil di halaman profil guru.
    function ai_helper_schema(PDO $pdo): void {
        foreach ([
            "ai_provider VARCHAR(20) NULL DEFAULT 'gemini'",
            "ai_gemini_email VARCHAR(255) NULL",
            "ai_gemini_key VARCHAR(255) NULL",
            "ai_gemini_model VARCHAR(100) NULL",
            "ai_openai_email VARCHAR(255) NULL",
            "ai_openai_key VARCHAR(255) NULL",
            "ai_openai_model VARCHAR(100) NULL",
        ] as $col) {
            $name = explode(' ', $col, 2)[0];
            try {
                $has = $pdo->query("SHOW COLUMNS FROM tb_guru LIKE '" . addslashes($name) . "'")->fetch(PDO::FETCH_ASSOC);
                if (!$has) {
                    $pdo->exec("ALTER TABLE tb_guru ADD COLUMN {$col}");
                }
            } catch (Throwable $e) { /* abaikan */
            }
        }
    }
}

if (!function_exists('ai_get_system_gemini_key')) {
    // Ambil Master Key Gemini tingkat madrasah dari database/env bila guru belum isi
    function ai_get_system_gemini_key(PDO $pdo): string {
        $k = trim((string)getenv('GEMINI_API_KEY'));
        if ($k === '') { $k = trim((string)getenv('GOOGLE_API_KEY')); }
        if ($k === '') {
            try {
                $st = $pdo->prepare("SELECT nilai FROM tb_pengaturan_aplikasi WHERE kunci = 'master_gemini_key' LIMIT 1");
                $st->execute();
                $k = trim((string)$st->fetchColumn());
            } catch (Throwable $e) {}
        }
        return $k;
    }
}

if (!function_exists('ai_guru_config')) {
    // Ambil konfigurasi AI milik satu guru. Kembalikan ['provider','gemini_email','gemini_key','gemini_model','openai_email','openai_key','openai_model'].
    function ai_guru_config(PDO $pdo, int $guru_id): array {
        $out = [
            'provider' => 'gemini',
            'gemini_email' => '',
            'gemini_key' => '',
            'gemini_key_pribadi' => '',
            'gemini_model' => '',
            'openai_email' => '',
            'openai_key' => '',
            'openai_model' => '',
            'is_system_key' => false,
        ];
        try {
            $st = $pdo->prepare("SELECT ai_provider, ai_gemini_email, ai_gemini_key, ai_gemini_model, ai_openai_email, ai_openai_key, ai_openai_model FROM tb_guru WHERE id_guru = ? LIMIT 1");
            $st->execute([$guru_id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                if (in_array($row['ai_provider'] ?? '', ['gemini', 'openai'], true)) {
                    $out['provider'] = $row['ai_provider'];
                }
                $out['gemini_email'] = trim((string)($row['ai_gemini_email'] ?? ''));
                $out['gemini_key'] = trim((string)($row['ai_gemini_key'] ?? ''));
                $out['gemini_key_pribadi'] = $out['gemini_key'];
                $gm = trim((string)($row['ai_gemini_model'] ?? ''));
                if ($gm !== '' && function_exists('ai_normalize_gemini_model')) {
                    $gm = ai_normalize_gemini_model($gm);
                }
                $out['gemini_model'] = $gm;
                $out['openai_email'] = trim((string)($row['ai_openai_email'] ?? ''));
                $out['openai_key'] = trim((string)($row['ai_openai_key'] ?? ''));
                $out['openai_model'] = trim((string)($row['ai_openai_model'] ?? ''));
            }
        } catch (Throwable $e) { /* tabel/kolom belum ada */
        }
        if ($out['gemini_key'] === '') {
            $sys = ai_get_system_gemini_key($pdo);
            if ($sys !== '') {
                $out['gemini_key'] = $sys;
                $out['is_system_key'] = true;
            }
        }
        return $out;
    }
}

if (!function_exists('ai_http_post_json')) {
    // POST JSON via cURL (fallback stream). Kembalikan [http_code, body, error].
    function ai_http_post_json(string $url, array $payload, array $headers = [], int $timeout = 90): array {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 15,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $body = curl_exec($ch);
            $err = (string)curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [$code, (string)$body, $err];
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", array_merge(['Content-Type: application/json'], $headers)),
                'content' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ((array)($http_response_header ?? []) as $h) {
            if (preg_match('#HTTP/\S+\s+(\d+)#', (string)$h, $m)) {
                $code = (int)$m[1];
                break;
            }
        }
        return [$code, (string)$body, $body === false ? 'Koneksi gagal.' : ''];
    }
}

if (!function_exists('ai_asesmen_list')) {
    // Daftar jenis asesmen baku (juga dipakai sebagai nama file unduhan).
    function ai_asesmen_list(): array {
        return [
            'Asesmen Formatif Harian',
            'Asesmen Sumatif Tengah Semester',
            'Asesmen Sumatif Akhir Semester',
            'Asesmen Sumatif Akhir Tahun',
            'AKM/ANBK',
        ];
    }
}

if (!function_exists('ai_asesmen_short')) {
    // Singkatan baku jenis asesmen untuk nama file.
    function ai_asesmen_short(string $jenis): string {
        $map = [
            'Asesmen Formatif Harian' => 'AFH',
            'Asesmen Sumatif Tengah Semester' => 'ASTS',
            'Asesmen Sumatif Akhir Semester' => 'ASAS',
            'Asesmen Sumatif Akhir Tahun' => 'ASAT',
            'AKM/ANBK' => 'AKM-ANBK',
        ];
        $jenis = trim($jenis);
        if (isset($map[$jenis])) {
            return $map[$jenis];
        }
        return 'SOAL';
    }
}

if (!function_exists('ai_slug_part')) {
    // Slug satu segmen nama file: huruf-angka, spasi jadi strip, kosong jadi '-'.
    function ai_slug_part(string $v, int $max = 30): string {
        $v = trim($v);
        if ($v === '' || $v === '-') {
            return '-';
        }
        // Tahun ajaran 2025/2026 -> 2025-2026 agar aman di semua OS.
        $v = str_replace('/', '-', $v);
        $v = preg_replace('/[^A-Za-z0-9\-]+/', '-', $v);
        $v = preg_replace('/-+/', '-', $v);
        $v = trim($v, '-');
        if ($v === '') {
            return '-';
        }
        return substr($v, 0, $max);
    }
}

if (!function_exists('ai_nama_file_asesmen')) {
    // Pola: SINGKATAN_mapel_kelas_semester_tahun.ext, contoh AFH_Matematika_7_Ganjil_2025-2026.pdf
    function ai_nama_file_asesmen(string $jenis, string $ext, array $ctx = []): string {
        $short = ai_asesmen_short($jenis);
        $mapel = ai_slug_part((string)($ctx['mapel'] ?? ''));
        $kelas = ai_slug_part((string)($ctx['kelas'] ?? ''));
        $semester = ai_slug_part((string)($ctx['semester'] ?? ''));
        $tahun = ai_slug_part((string)($ctx['tahun'] ?? ''), 12);
        $base = $short . '_' . $mapel . '_' . $kelas . '_' . $semester . '_' . $tahun;
        $base = substr($base, 0, 120);
        return $base . '.' . ltrim($ext, '.');
    }
}

if (!function_exists('ai_zip_stored')) {
    // Bangun berkas ZIP standar (kompresi Deflate bila tersedia, fallback Stored) untuk berkas DOCX valid.
    function ai_zip_stored(array $files): string {
        $local = '';
        $central = '';
        $offset = 0;
        $time = time();
        $dtime = getdate($time);
        $dosTime = ($dtime['hours'] << 11) | ($dtime['minutes'] << 5) | floor($dtime['seconds'] / 2);
        $dosDate = (($dtime['year'] - 1980) << 9) | ($dtime['mon'] << 5) | $dtime['mday'];

        foreach ($files as $name => $data) {
            $name = str_replace('\\', '/', (string)$name);
            $data = (string)$data;
            $uncompressedSize = strlen($data);
            $crc = crc32($data) & 0xFFFFFFFF;

            $method = 0;
            $cdata = $data;
            $compressedSize = $uncompressedSize;
            if (function_exists('gzdeflate')) {
                $compressed = gzdeflate($data);
                if ($compressed !== false && strlen($compressed) < $uncompressedSize) {
                    $method = 8;
                    $cdata = $compressed;
                    $compressedSize = strlen($cdata);
                }
            }

            $nlen = strlen($name);

            $lh = pack('V', 0x04034b50)
                . pack('v', 20)
                . pack('v', 0)
                . pack('v', $method)
                . pack('v', $dosTime)
                . pack('v', $dosDate)
                . pack('V', $crc)
                . pack('V', $compressedSize)
                . pack('V', $uncompressedSize)
                . pack('v', $nlen)
                . pack('v', 0);

            $local .= $lh . $name . $cdata;

            $cd = pack('V', 0x02014b50)
                . pack('v', 20)
                . pack('v', 20)
                . pack('v', 0)
                . pack('v', $method)
                . pack('v', $dosTime)
                . pack('v', $dosDate)
                . pack('V', $crc)
                . pack('V', $compressedSize)
                . pack('V', $uncompressedSize)
                . pack('v', $nlen)
                . pack('v', 0)
                . pack('v', 0)
                . pack('v', 0)
                . pack('v', 0)
                . pack('V', 0x20)
                . pack('V', $offset)
                . $name;

            $central .= $cd;
            $offset += strlen($lh) + $nlen + $compressedSize;
        }

        $eocd = pack('V', 0x06054b50)
            . pack('v', 0)
            . pack('v', 0)
            . pack('v', count($files))
            . pack('v', count($files))
            . pack('V', strlen($central))
            . pack('V', $offset)
            . pack('v', 0);

        return $local . $central . $eocd;
    }
}

if (!function_exists('ai_mapel_is_pai_madrasah')) {
    // Mapel PAI & Bahasa Arab madrasah: CP-nya diatur SK Dirjen Pendis 9941/2025,
    // BUKAN CP BSKAP 046 (BSKAP tidak mengatur mapel agama madrasah).
    function ai_mapel_is_pai_madrasah(string $mapel): bool {
        $m = strtoupper(preg_replace('/[^A-Za-z0-9]+/u', ' ', $mapel));
        $m = preg_replace('/\s+/', ' ', trim($m));
        if ($m === '') return false;
        if (strpos($m, 'SKI') !== false || strpos($m, 'SEJARAH KEBUDAYAAN') !== false || strpos($m, 'SEJARAH PERADABAN') !== false) return true;
        if ((strpos($m, 'QUR') !== false && strpos($m, 'HADIS') !== false) || strpos($m, 'QURDIS') !== false) return true;
        if (strpos($m, 'AKIDAH') !== false || strpos($m, 'AKHLAK') !== false) return true;
        if (strpos($m, 'FIKIH') !== false || strpos($m, 'FIQIH') !== false) return true;
        if (strpos($m, 'BAHASA ARAB') !== false || strpos($m, 'BAHASAARAB') !== false) return true;
        return false;
    }
}

if (!function_exists('ai_kelas_level_number')) {
    // Ambil nomor tingkat/kelas dari teks kelas (angka atau Romawi), mis. "VII A" -> 7, "1A" -> 1.
    function ai_kelas_level_number(string $kelas): int
    {
        $k = strtoupper(trim($kelas));
        if ($k === '') {
            return 0;
        }
        $k = preg_replace('/^\s*KELAS\s+/u', '', $k);
        if (preg_match('/(?<!\d)(1[0-3]|[1-9])(?!\d)/', $k, $m)) {
            return (int)$m[1];
        }
        $roman = [
            'I' => 1, 'II' => 2, 'III' => 3, 'IV' => 4, 'V' => 5, 'VI' => 6,
            'VII' => 7, 'VIII' => 8, 'IX' => 9, 'X' => 10, 'XI' => 11, 'XII' => 12, 'XIII' => 13,
        ];
        if (preg_match('/(?<![A-Z])(XIII|XII|XI|X|IX|VIII|VII|VI|V|IV|III|II|I)(?![A-Z])/', $k, $m) && isset($roman[$m[1]])) {
            return (int)$roman[$m[1]];
        }
        return 0;
    }
}

if (!function_exists('ai_jenjang_from_madrasah')) {
    // Deteksi jenjang madrasah/sekolah dari nama resmi pada profil (RA, MI, MTs, MA, SD, SMP, SMA, SMK, PAUD).
    // Nama sekolah adalah sumber utama; kelas hanya fallback bila nama hanya menyebut "Madrasah"/"Sekolah" generik.
    function ai_jenjang_from_madrasah(string $nama, string $kelas = ''): array
    {
        $hasil = [
            'kode' => '',
            'label' => '',
            'kelompok' => '',
            'rentang' => '',
            'fase' => '',
        ];
        $nama = trim($nama);
        if ($nama === '') {
            return $hasil;
        }
        $dotless = strtoupper(str_replace('.', '', $nama));
        $dotless = str_replace(['’', '`'], "'", $dotless);
        $teks = trim((string)preg_replace('/\s+/', ' ', (string)preg_replace('/[^A-Z0-9]+/u', ' ', $dotless)));
        $peta = [
            'RA' => ['kode' => 'RA', 'label' => 'RA (Raudhatul Athfal)', 'kelompok' => 'madrasah', 'rentang' => 'usia dini (RA/PAUD/TK)', 'fase' => 'Fase Fondasi (PAUD/RA)'],
            'MI' => ['kode' => 'MI', 'label' => 'MI (Madrasah Ibtidaiyah)', 'kelompok' => 'madrasah', 'rentang' => 'kelas 1-6', 'fase' => 'Fase A, B, dan C'],
            'MTs' => ['kode' => 'MTs', 'label' => 'MTs (Madrasah Tsanawiyah)', 'kelompok' => 'madrasah', 'rentang' => 'kelas 7-9', 'fase' => 'Fase D'],
            'MA' => ['kode' => 'MA', 'label' => 'MA (Madrasah Aliyah)', 'kelompok' => 'madrasah', 'rentang' => 'kelas 10-12', 'fase' => 'Fase E dan F'],
            'SD' => ['kode' => 'SD', 'label' => 'SD (Sekolah Dasar)', 'kelompok' => 'sekolah', 'rentang' => 'kelas 1-6', 'fase' => 'Fase A, B, dan C'],
            'SMP' => ['kode' => 'SMP', 'label' => 'SMP (Sekolah Menengah Pertama)', 'kelompok' => 'sekolah', 'rentang' => 'kelas 7-9', 'fase' => 'Fase D'],
            'SMA' => ['kode' => 'SMA', 'label' => 'SMA (Sekolah Menengah Atas)', 'kelompok' => 'sekolah', 'rentang' => 'kelas 10-12', 'fase' => 'Fase E dan F'],
            'SMK' => ['kode' => 'SMK', 'label' => 'SMK (Sekolah Menengah Kejuruan)', 'kelompok' => 'sekolah', 'rentang' => 'kelas 10-12', 'fase' => 'Fase E dan F'],
            'PAUD' => ['kode' => 'PAUD', 'label' => 'PAUD/TK (Pendidikan Anak Usia Dini)', 'kelompok' => 'sekolah', 'rentang' => 'usia dini', 'fase' => 'Fase Fondasi (PAUD/RA)'],
        ];
        $kode = '';
        $frasa = [
            '/\bRAUDHATUL\s+ATHFAL\b|\bRAUDHATULATHFAL\b/i' => 'RA',
            '/\bMADRASAH\s+IBTIDAIYAH\b|\bIBTIDAIYAH\b|\bIBTIDAIYYAH\b/i' => 'MI',
            '/\bMADRASAH\s+TSANAWIYAH\b|\bTSANAWIYAH\b|\bTSANAWIYYAH\b/i' => 'MTs',
            '/\bMADRASAH\s+ALIYAH\b|\bALIYAH\b|\bALIYYAH\b/i' => 'MA',
            '/\bSEKOLAH\s+DASAR\b/i' => 'SD',
            '/\bSEKOLAH\s+MENENGAH\s+PERTAMA\b/i' => 'SMP',
            '/\bSEKOLAH\s+MENENGAH\s+ATAS\b/i' => 'SMA',
            '/\bSEKOLAH\s+MENENGAH\s+KEJURUAN\b/i' => 'SMK',
            '/\bTAMAN\s+KANAK\b|\bKELOMPOK\s+BERMAIN\b/i' => 'PAUD',
        ];
        foreach ($frasa as $pola => $kode_frasa) {
            if (preg_match($pola, $teks)) {
                $kode = $kode_frasa;
                break;
            }
        }
        if ($kode === '') {
            $token_map = [
                'RA' => 'RA',
                'MI' => 'MI', 'MIN' => 'MI',
                'MTS' => 'MTs', 'MTSN' => 'MTs',
                'MA' => 'MA', 'MAN' => 'MA', 'MAK' => 'MA',
                'SD' => 'SD', 'SDN' => 'SD',
                'SMP' => 'SMP', 'SMPN' => 'SMP',
                'SMA' => 'SMA', 'SMAN' => 'SMA',
                'SMK' => 'SMK', 'SMKN' => 'SMK',
                'PAUD' => 'PAUD', 'TK' => 'PAUD',
            ];
            if (preg_match_all("/[A-Z]+(?:'[A-Z]+)*/", $dotless, $matches)) {
                foreach ($matches[0] as $token) {
                    if (isset($token_map[$token])) {
                        $kode = $token_map[$token];
                        break;
                    }
                }
            }
        }
        if ($kode === '') {
            $level = ai_kelas_level_number($kelas);
            if ($level > 0) {
                if (strpos($dotless, 'MADRASAH') !== false) {
                    $kode = $level <= 6 ? 'MI' : ($level <= 9 ? 'MTs' : 'MA');
                } elseif (strpos($dotless, 'SEKOLAH') !== false) {
                    $kode = $level <= 6 ? 'SD' : ($level <= 9 ? 'SMP' : 'SMA');
                }
            }
        }
        if ($kode !== '' && isset($peta[$kode])) {
            $hasil = array_merge($hasil, $peta[$kode]);
        }
        return $hasil;
    }
}

if (!function_exists('ai_curriculum_knowledge')) {
    // Pengetahuan resmi terpusat Capaian Pembelajaran (CP) BSKAP No. 046/H/KR/2025
    // dan KMA No. 1503 Tahun 2025 (KBC Madrasah).
    function ai_curriculum_knowledge(array $in, $pdo = null): array {
        $kurikulum_raw = $in['kurikulum'] ?? '';
        $is_kma = in_array((string)$kurikulum_raw, ['KMA', 'KMA_1503_KBC', 'CP_PAI_9941'], true);
        $mapel = trim((string)($in['mapel'] ?? ''));
        $kelas = trim((string)($in['kelas'] ?? ''));
        $is_pai_madrasah = ai_mapel_is_pai_madrasah($mapel);

        // Deteksi jenjang dari nama sekolah + fase otomatis dari kelas.
        $jenjang_info = ai_jenjang_from_madrasah((string)($in['madrasah'] ?? ''), $kelas);
        $jenjang_kode = (string)($jenjang_info['kode'] ?? '');
        $jenjang_label = (string)($jenjang_info['label'] ?? '');
        $level = ai_kelas_level_number($kelas);
        $satuan_a = ($jenjang_kode === 'MI') ? 'MI/SD' : 'SD/MI';
        $satuan_d = ($jenjang_kode === 'MTs') ? 'MTs/SMP' : 'SMP/MTs';
        $satuan_e = ($jenjang_kode === 'MA') ? 'MA/SMA/SMK' : (($jenjang_kode === 'SMA') ? 'SMA/MA/SMK' : (($jenjang_kode === 'SMK') ? 'SMK/MA/SMA' : 'SMA/MA/SMK'));
        $fase = 'Fase C (Kelas 5 - 6 ' . $satuan_a . ')';
        if ($jenjang_kode === 'RA' || $jenjang_kode === 'PAUD' || preg_match('/\b(paud|ra|tk|kelompok\s*(?:bermain|[ab])|taman\s*kanak)\b/i', $kelas)) {
            $fase = 'Fase Fondasi (PAUD/RA)';
        } elseif ($level >= 1 && $level <= 2) {
            $fase = 'Fase A (Kelas 1 - 2 ' . $satuan_a . ')';
        } elseif ($level >= 3 && $level <= 4) {
            $fase = 'Fase B (Kelas 3 - 4 ' . $satuan_a . ')';
        } elseif ($level >= 5 && $level <= 6) {
            $fase = 'Fase C (Kelas 5 - 6 ' . $satuan_a . ')';
        } elseif ($level >= 7 && $level <= 9) {
            $fase = 'Fase D (Kelas 7 - 9 ' . $satuan_d . ')';
        } elseif ($level === 10) {
            $fase = 'Fase E (Kelas 10 ' . $satuan_e . ')';
        } elseif ($level >= 11 && $level <= 13) {
            $fase = 'Fase F (Kelas 11 - 12 ' . $satuan_e . ')';
        } elseif ($jenjang_kode === 'MI' || $jenjang_kode === 'SD') {
            $fase = 'Fase A - C (Kelas 1 - 6 ' . $satuan_a . ')';
        } elseif ($jenjang_kode === 'MTs' || $jenjang_kode === 'SMP') {
            $fase = 'Fase D (Kelas 7 - 9 ' . $satuan_d . ')';
        } elseif ($jenjang_kode === 'MA' || $jenjang_kode === 'SMA' || $jenjang_kode === 'SMK') {
            $fase = 'Fase E - F (Kelas 10 - 12 ' . $satuan_e . ')';
        }

        $lines = [];
        $lines[] = '=======================================================';
        if ($is_pai_madrasah) {
            $lines[] = 'UPDATE PENGETAHUAN CAPAIAN PEMBELAJARAN (CP) TERBARU — SK DIRJEN PENDIS 9941/2025 (PAI & BAHASA ARAB MADRASAH):';
        } else {
            $lines[] = 'UPDATE PENGETAHUAN CAPAIAN PEMBELAJARAN (CP) TERBARU — BSKAP 046/2025:';
        }
        if ($jenjang_kode !== '') {
            $lines[] = 'JENJANG SEKOLAH (TERDETEKSI DARI NAMA SEKOLAH): ' . $jenjang_label . '.';
            $lines[] = '   - Rentang: ' . (string)($jenjang_info['rentang'] ?? '-') . '. Fase: ' . (string)($jenjang_info['fase'] ?? '-') . '.';
            $lines[] = '   - WAJIB menyesuaikan seluruh CP, TP, indikator, bahasa, contoh, tingkat kesulitan, kegiatan pembelajaran, dan asesmen dengan jenjang ' . $jenjang_kode . '. DILARANG memakai konteks jenjang lain.';
            if (($jenjang_info['kelompok'] ?? '') === 'madrasah') {
                $lines[] = '   - Konteks madrasah: gunakan istilah madrasah/murid dan karakteristik pembelajaran madrasah yang sesuai jenjang ' . $jenjang_kode . '.';
            }
            if ($jenjang_kode === 'RA') {
                $lines[] = '   - Khusus RA/PAUD: pembelajaran berpusat pada bermain, pengalaman konkret, motorik, bahasa, sosial-emosional, dan pembiasaan nilai; DILARANG menyusun materi setingkat SD/MI (baca-tulis-hitung formal berat).';
            } elseif ($jenjang_kode === 'MI') {
                $lines[] = '   - Khusus MI: kelas 1-6 (Fase A/B/C), gunakan bahasa dan contoh konkret sesuai usia SD/MI.';
            } elseif ($jenjang_kode === 'MTs') {
                $lines[] = '   - Khusus MTs: kelas 7-9 (Fase D), tingkat abstraksi dan penalaran sesuai usia SMP/MTs.';
            } elseif ($jenjang_kode === 'MA') {
                $lines[] = '   - Khusus MA: kelas 10-12 (Fase E/F), tingkat abstraksi, analisis, dan penalaran sesuai usia SMA/MA/SMK.';
            }
        } else {
            $lines[] = 'JENJANG SEKOLAH: tidak terdeteksi dari nama sekolah. Gunakan fase/kelas yang diberikan; jangan berasumsi jenjang di luar kelas.';
        }

        // Referensi kurikulum yang diupload admin (prioritas tertinggi).
        $ref_block = ['lines' => [], 'sources' => [], 'has_upload' => false];
        if (!($pdo instanceof PDO) && isset($GLOBALS['pdo']) && $GLOBALS['pdo'] instanceof PDO) {
            $pdo = $GLOBALS['pdo'];
        }
        if ($pdo instanceof PDO) {
            $helper = dirname(__DIR__) . '/config/kurikulum_helper.php';
            if (!function_exists('kurikulum_ref_prompt_block') && is_file($helper)) {
                require_once $helper;
            }
            if (function_exists('kurikulum_ref_prompt_block')) {
                $ref_block = kurikulum_ref_prompt_block($pdo, (string)$kurikulum_raw, $mapel, $kelas);
            }
        }
        if (!empty($ref_block['has_upload'])) {
            $lines[] = '0. REFERENSI RESMI YANG DIUNGGAH ADMIN (PRIORITAS UTAMA, WAJIB DIPAKAI):';
            $lines[] = '   - Gunakan dokumen referensi berikut sebagai acuan utama. Jika ada perbedaan dengan ingatan model, ikuti dokumen referensi admin ini.';
            foreach (($ref_block['sources'] ?? []) as $src) {
                $lines[] = '   - Sumber: ' . $src;
            }
            $lines[] = '   - Isi/ringkasan referensi:';
            $lines = array_merge($lines, array_map(static function ($l) { return '     ' . $l; }, $ref_block['lines'] ?? []));
        } else {
            $lines[] = '0. STATUS REFERENSI ADMIN: BELUM ADA DOKUMEN KURIKULUM DIUNGGAH ADMIN.';
            $lines[] = '   - WAJIB gunakan regulasi/kurikulum resmi TERBARU yang berlaku (BSKAP/Kemendikdasmen/Kemenag).';
            $lines[] = '   - Jangan mengarang nama regulasi/nomor/tahun. Jika ragu, pakai acuan resmi yang sudah disebut di bawah dan beri catatan "perlu verifikasi dokumen terbaru dari admin".';
        }

        $lines[] = '1. RUJUKAN YURIDIS RESMI (WAJIB PATUH 100%):';
        if ($is_pai_madrasah) {
            $lines[] = '   - Dokumen Regulasi Utama CP MAPEL INI: KEPUTUSAN DIREKTUR JENDERAL PENDIDIKAN ISLAM NOMOR 9941 TAHUN 2025 TENTANG CAPAIAN PEMBELAJARAN MATA PELAJARAN PENDIDIKAN AGAMA ISLAM DAN BAHASA ARAB PADA MADRASAH (ditetapkan 28 November 2025).';
            $lines[] = '   - BSKAP 046/H/KR/2025 TIDAK mengatur CP mapel PAI madrasah (Al-Qur\'an Hadis, Akidah Akhlak, Fikih, SKI, Bahasa Arab). DILARANG memakai CP PAI terpadu BSKAP untuk mapel ini.';
        } else {
            $lines[] = '   - Dokumen Regulasi Utama: KEPUTUSAN KEPALA BADAN STANDAR, KURIKULUM, DAN ASESMEN PENDIDIKAN (BSKAP) KEMENTERIAN PENDIDIKAN DASAR DAN MENENGAH REPUBLIK INDONESIA NOMOR 046/H/KR/2025 TENTANG CAPAIAN PEMBELAJARAN PADA PAUD, JENJANG PENDIDIKAN DASAR, DAN JENJANG PENDIDIKAN MENENGAH (Ditetapkan 16 Juli 2025).';
        }
        $lines[] = '   - Regulasi Payung: Permendikdasmen Nomor 10 Tahun 2025 (Standar Kompetensi Lulusan - 8 Dimensi Profil Lulusan), Permendikdasmen Nomor 12 Tahun 2025 (Standar Isi), dan Permendikdasmen Nomor 13 Tahun 2025 (Pedoman Kurikulum).';
        if ($is_pai_madrasah) {
            $lines[] = '   - KHUSUS MAPEL PAI & BAHASA ARAB MADRASAH (Al-Qur\'an Hadis, Akidah Akhlak, Fikih, SKI, Bahasa Arab):';
            $lines[] = '     * Acuan CP WAJIB: SK Direktur Jenderal Pendidikan Islam Nomor 9941 Tahun 2025 tentang Capaian Pembelajaran Mata Pelajaran Pendidikan Agama Islam dan Bahasa Arab pada Madrasah.';
            $lines[] = '     * Gunakan rumusan CP per mapel dan per fase dari SK Dirjen Pendis 9941/2025. DILARANG memakai CP PAI terpadu BSKAP 046 untuk mapel ini karena BSKAP tidak mengatur CP mapel agama madrasah.';
        }
        $lines[] = '2. LARANGAN KERAS MENGGUNAKAN MATERI & CP LAMA:';
        $lines[] = '   - Kepka BSKAP Nomor 046/H/KR/2025 secara tegas MENCABUT DAN MENYATAKAN TIDAK BERLAKU:';
        $lines[] = '     * Keputusan Kepala BSKAP No. 032/H/KR/2024';
        $lines[] = '     * Keputusan Kepala BSKAP No. 033/H/KR/2022';
        $lines[] = '     * Kompetensi Dasar (KD) Kurikulum 2013 (K13 / Permendikbud 37/2018).';
        $lines[] = '   - DILARANG KERAS mengambil rumusan kalimat, urutan bab lama, materi usang, atau kompetensi dari kurikulum lama.';
        $lines[] = '   - Subjek didik resmi dalam rumusan CP 046/2025 adalah "Murid" (contoh: "Murid memahami...", "Murid menganalisis...").';
        $lines[] = '3. SASARAN FASE & KARAKTER PENDIDIKAN:';
        $lines[] = '   - Target Pembelajaran Saat Ini: ' . $fase . '.';
        $lines[] = '   - Terapkan 8 Dimensi Profil Lulusan (DPL): Keimanan dan Ketakwaan terhadap Tuhan YME, Kewarganegaraan, Penalaran Kritis, Kreativitas, Kolaborasi, Kemandirian, Kesehatan, Komunikasi.';
        $lines[] = '4. ELEMEN & MATERI ESENSIAL RESMI ' . ($is_pai_madrasah ? 'SK DIRJEN PENDIS 9941/2025 (PAI & BAHASA ARAB)' : 'BSKAP 046/H/KR/2025') . ':';

        $mLower = strtolower($mapel);
        if ($is_pai_madrasah) {
            $lines[] = '   [MAPEL ' . strtoupper($mapel) . ' - CP PAI & BAHASA ARAB MADRASAH]';
            $lines[] = '   * Gunakan Capaian Pembelajaran resmi per fase dari SK Dirjen Pendis Nomor 9941 Tahun 2025 (dokumen referensi admin "CP PAI BAHASA ARAB").';
            $lines[] = '   * CP memuat Pemahaman Konsep dan Keterampilan Proses. Turunkan TP dan materi dari CP tersebut, sesuai fase/kelas dan semester.';
            $lines[] = '   * JANGAN memakai CP PAI terpadu BSKAP 046 (Al-Qur\'an Hadis/Akidah/Akhlak/Fikih/Sejarah Peradaban Islam) untuk mapel madrasah ini, dan JANGAN mengarang CP.';
        } elseif (strpos($mLower, 'matematika') !== false) {
            $lines[] = '   [MATEMATIKA CP 046/2025 - 5 ELEMEN: Bilangan, Aljabar, Pengukuran, Geometri, Analisis Data dan Peluang]';
            $lines[] = '   * Fase A (Kelas 1-2): Bilangan cacah s.d. 100, nilai tempat, penjumlahan & pengurangan s.d. 20 benda konkret, pecahan 1/2 dan 1/4; makna simbol "=" kalimat matematika, pola bukan bilangan; panjang & berat satuan tidak baku, durasi waktu; bangun datar (segitiga, segiempat, segi banyak, lingkaran) & bangun ruang (balok, kubus, kerucut, bola); urutkan/sajikan data piktogram.';
            $lines[] = '   * Fase B (Kelas 3-4): Bilangan cacah s.d. 10.000, operasi tambah-kurang s.d. 1.000, kali-bagi s.d. 100 (faktor & kelipatan), pecahan senilai, desimal, dan persen; kalimat matematika nilai tidak diketahui sifat bilangan, pola bilangan membesar-mengecil; satuan baku panjang (cm, m) & berat (g, kg), estimasi luas & volume; deskripsi & dekomposisi bangun datar; tabel, diagram gambar/piktogram, diagram batang skala satu satuan.';
            $lines[] = '   * Fase C (Kelas 5-6): Bilangan cacah s.d. 1.000.000, operasi hitung s.d. 100.000, KPK dan FPB, operasi pecahan campuran & desimal, penalaran rasio dan proporsi satuan dalam masalah sehari-hari; bangun ruang kubus & balok serta jaring-jaring dan visualisasi spasial; keliling & luas bangun datar gabungan, durasi waktu & besar sudut; analisis data tabel frekuensi, piktogram, diagram batang, dan peluang kejadian acak sederhana.';
            $lines[] = '   * Fase D (Kelas 7-9): Bilangan real, bilangan berpangkat bulat dan bentuk akar, notasi ilmiah, rasio/laju perubahan; aljabar linear ekuivalen, relasi dan fungsi, SPLDV; transformasi geometri; ukuran pemusatan data (mean, median, modus, jangkauan) dan peluang kejadian.';
        } elseif (strpos($mLower, 'pancasila') !== false || strpos($mLower, 'pkn') !== false) {
            $lines[] = '   [PENDIDIKAN PANCASILA CP 046/2025 - 4 ELEMEN: Pancasila, UUD Negara Republik Indonesia 1945, Bhinneka Tunggal Ika, NKRI]';
            $lines[] = '   * Fokus CP 046: Mengidentifikasi makna sila Pancasila dan penerapannya di lingkungan sekitar; menerapkan aturan sekolah & tempat tinggal; menerapkan hak yang didapat dan kewajiban sebagai anggota keluarga dan warga sekolah; membedakan dan menghargai identitas serta keragaman sosial budaya di lingkungan sekitar; perilaku kerja sama dalam keberagaman suku, sosial, dan budaya terikat persatuan bangsa.';
        } elseif (strpos($mLower, 'indonesia') !== false) {
            $lines[] = '   [BAHASA INDONESIA CP 046/2025 - 4 ELEMEN: Menyimak, Membaca dan Memirsa, Berbicara dan Mempresentasikan, Menulis]';
            $lines[] = '   * Fokus CP 046: Memahami teks sastra dan nonsastra multimodal (teks aural yang dibacakan/didengarkan, cetak, elektronik, dan tayangan dipirsa); membaca kata fasih, memahami ide pokok, ide pendukung, pesan, dan informasi; menyajikan pendapat dengan gestur & intonasi santun; menanggapi diskusi secara aktif; menulis berbagai tipe teks sederhana/majemuk dengan kalimat beragam serta kaidah kebahasaan baku kontekstual.';
        } elseif (strpos($mLower, 'ipas') !== false || strpos($mLower, 'alam dan sosial') !== false) {
            $lines[] = '   [IPAS SD/MI CP 046/H/KR/2025 (Acuan: Keputusan Kepala BSKAP 046/H/KR/2025, Lampiran) - 2 ELEMEN: Pemahaman IPAS dan Keterampilan Proses]';
            $lines[] = '   * Fase B (Kelas 3-4) Pemahaman IPAS: mengidentifikasi ragam hewan/tumbuhan sesuai habitatnya; menjelaskan fungsi pancaindra; mendemonstrasikan siklus hidup makhluk hidup dan pelestariannya; mengidentifikasi masalah pelestarian SDA sebagai upaya mitigasi perubahan iklim; mendemonstrasikan perubahan wujud zat; mengidentifikasi bentuk energi dan perubahannya; mendeskripsikan gaya dan pengaruhnya; menjelaskan interaksi sosial; membuat peta lingkungan sekitar (kab/kota/provinsi) konvensional/digital; menjelaskan bentang alam & profesi masyarakat; menjelaskan keragaman budaya lokal; memahami peran diri dan anggota keluarga, mengenal nilai uang sebagai alat tukar, serta praktik jual beli.';
            $lines[] = '   * Fase B Keterampilan Proses: mengamati; mempertanyakan & memprediksi; merencanakan & melakukan penyelidikan; memproses/menganalisis data; mengevaluasi & refleksi; mengomunikasikan hasil.';
            $lines[] = '   * Fase C (Kelas 5-6) Pemahaman IPAS (sesuai CP 046/2025): merefleksikan sistem organ tubuh manusia yang dikaitkan dengan cara menjaga kesehatan tubuhnya; menganalisis hubungan antar komponen biotik dan abiotik, serta pengaruhnya terhadap ekosistem; menjelaskan fenomena gelombang bunyi dan cahaya dalam kehidupan sehari-hari; menghasilkan upaya penghematan energi, serta pemanfaatan sumber energi alternatif dari sumber daya yang ada di sekitarnya sebagai upaya mitigasi perubahan iklim; menjelaskan sistem tata surya, serta kaitannya dengan rotasi dan revolusi bumi; menjelaskan letak dan kondisi geografis negara Indonesia dengan menggunakan peta konvensional/digital; meninjau sejarah perjuangan para pahlawan di lingkungan sekitar tempat tinggalnya; menemukan keragaman budaya nasional dalam konteks kebhinekaan berdasarkan pemahaman terhadap nilai-nilai kearifan lokal yang berlaku di wilayah tempat tinggal; serta menerapkan kegiatan ekonomi masyarakat di lingkungan sekitar.';
            $lines[] = '   * Fase C Keterampilan Proses: mengamati; mempertanyakan & memprediksi; merencanakan & melakukan penyelidikan; memproses/menganalisis data & informasi; mengevaluasi & refleksi; mengomunikasikan hasil secara utuh dengan argumen.';
            $lines[] = '   * CATATAN PENTING: CP di atas adalah kompetensi/capaian, bukan daftar bab per semester. Pembagian bab/semester harus mengikuti buku teks IPAS resmi Kemendikdasmen yang dipakai madrasah/sekolah. Jangan menukar bab Semester 1 dan Semester 2.';
        } elseif (strpos($mLower, 'ipa') !== false) {
            $lines[] = '   [IPA CP 046/2025]: Pemahaman sains dan Keterampilan Proses ilmiah (pengukuran, zat materi dan wujudnya, gerak & gaya, energi & usaha, suhu & kalor, sel s.d. sistem organ, pewarisan sifat, bioteknologi, ekologi, bumi & antariksa).';
        } elseif (strpos($mLower, 'ips') !== false) {
            $lines[] = '   [IPS CP 046/2025]: Pemahaman konsep dan Keterampilan Proses sosial (kondisi keruangan, interaksi sosial, dinamika penduduk, perubahan sosial budaya, kelangkaan & kegiatan ekonomi, pembangunan berkelanjutan).';
        } elseif (strpos($mLower, 'inggris') !== false) {
            $lines[] = '   [BAHASA INGGRIS CP 046/2025 - 3 ELEMEN: Menyimak-Berbicara, Membaca-Memirsa, Menulis-Mempresentasikan teks fungsional otentik dan interaksi komunikatif].';
        } elseif (strpos($mLower, 'informatika') !== false) {
            $lines[] = '   [INFORMATIKA CP 046/2025 - 8 ELEMEN: Berpikir Komputasional (BK), TIK, Sistem Komputer, Jaringan Komputer/Internet, Analisis Data, Algoritma Pemrograman, Dampak Sosial Informatika, Praktik Lintas Bidang].';
        } else {
            $lines[] = '   [MATA PELAJARAN ' . strtoupper($mapel) . ' CP 046/2025]: Jabarkan Capaian Pembelajaran resmi BSKAP 046/2025 untuk ' . $fase . ' pada elemen esensialnya, integrasikan bernalar kritis, literasi, dan karakter murid.';
        }
        $lines[] = '=======================================================';
        return $lines;
    }
}

if (!function_exists('ai_extract_document_text')) {
    // Ekstrak teks dari materi upload (.pdf/.docx/.txt/.md).
    // PDF memakai rantai aman kurikulum_helper: pdftotext -> smalot -> parser bawaan.
    // Kembalikan ['text' => string, 'err' => string].
    function ai_extract_document_text(string $tmp, string $name): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (!is_file($tmp)) {
            return ['', 'File materi tidak ditemukan.'];
        }
        if ($ext === 'txt' || $ext === 'md') {
            $text = trim((string)@file_get_contents($tmp));
            return [$text, $text === '' ? 'File teks materi kosong.' : ''];
        }
        if ($ext === 'doc') {
            return ['', 'Format .doc lama tidak didukung. Simpan ulang sebagai .docx, .pdf, atau .txt.'];
        }
        if ($ext !== 'docx' && $ext !== 'pdf') {
            return ['', 'Format file materi harus .pdf, .docx, atau .txt.'];
        }
        require_once __DIR__ . '/kurikulum_helper.php';
        if (!function_exists('kurikulum_ref_extract_text')) {
            return ['', 'Mesin ekstraksi dokumen tidak tersedia.'];
        }

        // kurikulum_ref_extract_text memilih mesin berdasarkan ekstensi path,
        // sedangkan tmp upload tanpa ekstensi. Salin ke file sementara ber-ekstensi.
        $base = @tempnam(sys_get_temp_dir(), 'materi_');
        if ($base === false) {
            return ['', 'Gagal menyiapkan file sementara untuk ekstraksi.'];
        }
        $work = $base . '.' . $ext;
        $copied = @copy($tmp, $work);
        @unlink($base);
        if (!$copied) {
            @unlink($work);
            return ['', 'Gagal menyalin file materi untuk ekstraksi.'];
        }

        $text = '';
        try {
            $text = trim((string)kurikulum_ref_extract_text($work));
        } catch (Throwable $e) {
            $text = '';
        } finally {
            @unlink($work);
        }

        if ($text === '') {
            return ['', 'Gagal mengekstrak teks dari file .' . $ext . '. Pastikan PDF berbasis teks (bukan hasil scan/gambar) dan file tidak rusak.'];
        }
        return [$text, ''];
    }
}

if (!function_exists('ai_materi_potong_relevan')) {
    // Batasi materi agar prompt tidak kepanjangan, dengan memilih bagian relevan
    // terhadap topik/sub-topik (penting untuk ebook PDF yang panjang).
    function ai_materi_potong_relevan(string $text, array $keywords, int $max_chars = 20000): string
    {
        $text = trim($text);
        if ($text === '' || mb_strlen($text) <= $max_chars) {
            return $text;
        }
        require_once __DIR__ . '/kurikulum_helper.php';
        // Tanpa topik/kata kunci (mis. mode Modul Ajar semua bab), jangan hanya
        // mengambil awal dokumen: ambil jendela tersebar agar materi semester 2
        // yang berada di bagian akhir tetap terbaca.
        if (empty($keywords)) {
            $total = mb_strlen($text);
            $head = mb_substr($text, 0, 700);
            $budget = $max_chars - mb_strlen($head) - 300;
            if ($budget > 0) {
                $win = 1400;
                $count = max(4, (int)floor($budget / ($win + 20)));
                $span = $total / max(1, $count);
                $parts = [$head];
                $used = mb_strlen($head);
                for ($i = 0; $i < $count; $i++) {
                    $start = (int)round($i * $span);
                    $piece = mb_substr($text, $start, $win);
                    if ($used + mb_strlen($piece) > $max_chars - 250) break;
                    $parts[] = $piece;
                    $used += mb_strlen($piece);
                }
                return implode("\n...\n", $parts)
                    . "\n\n[...potongan materi tersebar; teks lengkap " . number_format($total, 0, ',', '.') . " karakter. Untuk hasil lebih fokus, unggah/tempel RINGKASAN bab yang relevan saja.]";
            }
        }
        if (function_exists('kurikulum_ref_excerpt')) {
            $out = kurikulum_ref_excerpt($text, $keywords, $max_chars);
            $out = preg_replace(
                '/\n\n\[\.\.\.potongan relevan; teks lengkap ([^\]]+?) tersimpan di Pengaturan Kurikulum\]/u',
                "\n\n[...potongan materi relevan; teks lengkap $1]",
                $out
            );
            return (string)$out;
        }
        return mb_substr($text, 0, $max_chars);
    }
}

if (!function_exists('ai_reflow_materi_items')) {
    // AI kadang memecah satu butir "Materi Pokok" menjadi banyak baris karena
    // word-wrap, sehingga tampil "1. Menghormati / Perbedaan Budaya / ...".
    // Fungsi ini menyatukan kembali baris terpotong lalu menaruh tiap nomor di baris sendiri.
    function ai_reflow_materi_items(?string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", (string)$text);
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        // Gabungkan semua whitespace (termasuk newline hasil word-wrap) jadi spasi.
        $flat = preg_replace('/\s+/u', ' ', $text);
        $flat = (string)$flat;
        // Sisipkan baris baru sebelum penanda butir agar tiap butir di baris sendiri:
        // nomor "1." "2.", "Bab 3", dan huruf "a." "b.".
        $flat = preg_replace('/(?<=\S)\s+(?=\d{1,2}\.\s)/u', "\n", $flat);
        $flat = preg_replace('/(?<=\S)\s+(?=Bab\s+\d)/ui', "\n", $flat);
        $flat = preg_replace('/(?<=\S)\s+(?=(?:Pertemuan|Topik|Sub\s*Topik|Unit)\s+\d)/ui', "\n", $flat);
        $flat = preg_replace('/(?<=\S)\s+(?=[a-e]\.\s)/u', "\n", $flat);
        $flat = preg_replace('/[ \t]+/u', ' ', (string)$flat);
        return trim((string)$flat);
    }
}

if (!function_exists('ai_materi_pokok_combined')) {
    // Gabungkan materi_tp + materi untuk tampilan, rapikan nomor, dan buang butir duplikat.
    function ai_materi_pokok_combined(?string $a, ?string $b): string
    {
        $parts = [];
        $seen = [];
        foreach ([$a, $b] as $src) {
            $reflow = ai_reflow_materi_items($src);
            if ($reflow === '') {
                continue;
            }
            foreach (preg_split('/\n+/u', $reflow) ?: [] as $item) {
                $item = trim((string)$item);
                if ($item === '') {
                    continue;
                }
                $key = mb_strtolower(preg_replace('/\s+/u', ' ', $item));
                if (!isset($seen[$key])) {
                    $seen[$key] = true;
                    $parts[] = $item;
                }
            }
        }
        return implode("\n", $parts);
    }
}

if (!function_exists('ai_build_soal_prompt')) {
    // Susun prompt generate 1 PAKET soal multi-bentuk + kisi-kisi.
    // $in['paket'] = ['Pilihan Ganda'=>5, 'Uraian'=>2, ...]; fallback legacy $in['bentuk']+$in['jumlah'].
    function ai_build_soal_prompt(array $in): string {
        $is_kma = strtoupper($in['kurikulum'] ?? '') === 'KMA' || ($in['kurikulum'] ?? '') === 'KMA_1503_KBC';
        $allow = ['Pilihan Ganda', 'Pilihan Ganda Kompleks', 'Menjodohkan', 'Isian Singkat', 'Uraian'];
        $paket = [];
        if (!empty($in['paket']) && is_array($in['paket'])) {
            foreach ($allow as $b) {
                $n = (int)($in['paket'][$b] ?? 0);
                if ($n > 0) {
                    $paket[$b] = $n;
                }
            }
        }
        if (!$paket) {
            $b = trim((string)($in['bentuk'] ?? 'Pilihan Ganda'));
            if (!in_array($b, $allow, true)) {
                $b = 'Pilihan Ganda';
            }
            $paket = [$b => max(1, (int)($in['jumlah'] ?? 5))];
        }
        // Total butir = jumlah semua termasuk tiap baris pasangan Menjodohkan
        // (contoh: 10+5+5+5+5 = 30 butir; 1 butir soal Menjodohkan berisi N baris tabel).
        $total = array_sum($paket);
        $n_menjodohkan = (int)($paket['Menjodohkan'] ?? 0);
        $total_soal_item = $total - ($n_menjodohkan > 0 ? $n_menjodohkan - 1 : 0);
        $rincian = [];
        foreach ($paket as $b => $n) {
            if ($b === 'Menjodohkan') {
                $rincian[] = '- ' . $n . ' butir Menjodohkan = 1 butir soal berisi 1 tabel 4 kolom dengan tepat ' . $n . ' baris pasangan (pernyataan no 1-' . $n . ', pilihan jawaban huruf A-' . chr(64 + $n) . ') + dijabarkan menjadi ' . $n . ' baris kisi-kisi';
            } else {
                $rincian[] = '- ' . $n . ' butir ' . $b;
            }
        }
        $lines = [];
        $lines[] = 'Anda adalah penyusun soal profesional untuk madrasah/sekolah di Indonesia.';
        $lines[] = 'Buatkan 1 PAKET soal berjumlah ' . $total . ' butir beserta kisi-kisi (' . $total . ' baris kisi-kisi), kunci jawaban, dan pembahasan singkat.';
        $lines[] = 'Komposisi paket (WAJIB dipenuhi tepat, tiap butir beri field "bentuk" sesuai jenisnya):';
        $lines = array_merge($lines, $rincian);
        if (empty($in['batch_only'])) {
            $lines[] = 'KOMPOSISI MINIMUM WAJIB (DILARANG KURANG): 10 soal Pilihan Ganda, 5 soal Pilihan Ganda Kompleks, 5 soal Isian Singkat, dan 5 soal Uraian. Jumlah pada komposisi paket di atas WAJIB dipenuhi tepat, tidak boleh dikurangi.';
        }
        $lines[] = 'SKOR NILAI MAKSIMAL 100: isi field "bobot" pada SETIAP butir soal dan baris kisi-kisi sehingga TOTAL SELURUH BOBOT BUTIR TEPAT 100 (bukan lebih, bukan kurang). Bobot butir sulit/HOTS/uraian boleh lebih besar, butir mudah lebih kecil, tetapi jumlah akhirnya harus 100.';

        // Update Pengetahuan CP BSKAP 046/2025 & Kurikulum
        $curriculum_info = ai_curriculum_knowledge($in);
        $lines = array_merge($lines, $curriculum_info);
        $lines[] = 'Konteks pembelajaran:';
        $lines[] = '- Mata pelajaran: ' . $in['mapel'];
        $lines[] = '- Kelas: ' . $in['kelas'];
        $madrasah_nama = trim((string)($in['madrasah'] ?? ''));
        if ($madrasah_nama !== '') {
            $lines[] = '- Nama madrasah/sekolah resmi (dari profil): ' . $madrasah_nama;
            $lines[] = 'ATURAN NAMA SEKOLAH: Jika stimulus atau butir soal menyebut nama sekolah/madrasah, WAJIB memakai nama resmi di atas PERSIS. DILARANG mengarang nama sekolah lain, memakai nama sekolah fiktif, atau menulis nama sekolah generik.';
        } else {
            $lines[] = 'ATURAN NAMA SEKOLAH: Jika stimulus atau butir soal menyebut nama sekolah/madrasah, gunakan nama resmi dari profil madrasah. DILARANG mengarang nama sekolah fiktif.';
        }
        $jenjang_info_soal = ai_jenjang_from_madrasah($madrasah_nama, (string)($in['kelas'] ?? ''));
        if (($jenjang_info_soal['kode'] ?? '') !== '') {
            $lines[] = '- Jenjang sekolah (dari nama sekolah): ' . $jenjang_info_soal['label'] . ' (' . $jenjang_info_soal['rentang'] . ', ' . $jenjang_info_soal['fase'] . '). Sesuaikan seluruh soal dengan jenjang ini.';
        }
        if (trim((string)($in['jenis_asesmen'] ?? '')) !== '') $lines[] = '- Jenis asesmen: ' . trim((string)$in['jenis_asesmen']) . ' (sesuaikan cakupan dan kedalaman: formatif harian fokus 1 topik; sumatif tengah/akhir semester mencakup materi semester berjalan; sumatif akhir tahun mencakup 2 semester; AKM/ANBK fokus literasi-numerasi dengan stimulus).';
        if (trim((string)($in['semester'] ?? '')) !== '') $lines[] = '- Semester: ' . trim((string)$in['semester']) . ' (FOKUS hanya pada materi semester ini, JANGAN mengambil materi semester lain).';
        $lines[] = '- Topik / Pokok bahasan (WAJIB, fokus utama): ' . trim((string)($in['topik'] ?? ''));
        if (trim((string)($in['sub_topik'] ?? '')) !== '') $lines[] = '- Sub topik (fokus turunan): ' . trim((string)$in['sub_topik']);
        if (trim((string)($in['materi'] ?? '')) !== '') {
            $lines[] = '- Materi detail: ' . $in['materi'];
            $lines[] = 'BATASAN TOPIK: hanya buat soal dari topik/sub-topik dan materi di atas. JANGAN melebar ke bab lain di luar itu.';
        } else {
            $lines[] = '- Materi detail: tidak diberikan (opsional). Susun soal dari topik/sub-topik di atas sesuai mapel/kelas/semester dan kurikulum.';
        }
        if (trim((string)($in['instruksi_tambahan'] ?? '')) !== '') {
            $lines[] = '- Instruksi / Perintah Tambahan Khusus: ' . trim((string)$in['instruksi_tambahan']) . ' (PENTING: Wajib dipatuhi dan diimplementasikan pada pembuatan butir soal/kisi-kisi terkait).';
        }

        // Penanganan Karakteristik Khusus & Gambar
        $d_kar = [];
        $has_hots = false;
        $has_literacy = false;
        $has_numeracy = false;
        $has_with_image = false;
        if (!empty($in['karakteristik']) && is_array($in['karakteristik'])) {
            foreach ($in['karakteristik'] as $kn => $kn_jml) {
                $kn_clean = trim((string)$kn);
                $jml_kar = (int)$kn_jml;
                if ($jml_kar > 0) {
                    $d_kar[] = $jml_kar . ' butir ' . $kn_clean;
                    $kl = strtolower($kn_clean);
                    if (strpos($kl, 'hots') !== false) $has_hots = true;
                    if (strpos($kl, 'literacy') !== false || strpos($kl, 'literasi') !== false) $has_literacy = true;
                    if (strpos($kl, 'numeracy') !== false || strpos($kl, 'numerasi') !== false) $has_numeracy = true;
                    if (strpos($kl, 'image') !== false || strpos($kl, 'gambar') !== false) $has_with_image = true;
                }
            }
        }

        if (!$has_with_image) {
            $lines[] = '- ATURAN PENTING GAMBAR / VISUAL: Karakteristik "With Image" TIDAK DIPILIH oleh pengguna. DILARANG KERAS membuat gambar/ilustrasi pada butir soal mana pun! JANGAN menuliskan blok [GAMBAR: ...] dan field "gambar" pada JSON WAJIB string kosong "". DILARANG menambahkan tag "With Image" pada karakteristik!';
        } else {
            $lines[] = '- ATURAN GAMBAR / ILUSTRASI SOAL (Hanya untuk butir yang diminta With Image):';
            $lines[] = '  1. RELEVANSI 100%: Gambar WAJIB langsung terkait dengan materi pokok dan berupa diagram teknis ilmiah atau posisi gerak.';
            $lines[] = '  2. FORMAT BLOK: [GAMBAR: Nama objek teknis dalam bahasa Indonesia | search: english search keywords for Wikimedia]';
        }

        // Aturan Level Kesulitan & Taksonomi Bloom / Karakteristik
        $d_kesulitan = [];
        if (!empty($in['kesulitan_dist']) && is_array($in['kesulitan_dist'])) {
            foreach ($in['kesulitan_dist'] as $kd => $kv) {
                if ((int)$kv > 0) {
                    $d_kesulitan[] = (int)$kv . ' butir ' . $kd;
                }
            }
        }
        if ($d_kesulitan) {
            $lines[] = '- Distribusi tingkat kesulitan (WAJIB dipenuhi persis): ' . implode(', ', $d_kesulitan) . '. Tandai tiap butir pada field "kesulitan" dengan nilai persis "Mudah", "Sedang", atau "Sukar".';
        } else {
            $lines[] = '- Tingkat kesulitan: ACAK dan MERATA untuk tiap bentuk soal (Mudah, Sedang, Sukar). Tandai tiap butir pada field "kesulitan".';
        }

        $d_bloom = [];
        if (!empty($in['bloom']) && is_array($in['bloom'])) {
            $d_bloom = array_map('strtoupper', $in['bloom']);
        }
        if ($d_bloom) {
            $lines[] = '- Level Kognitif Taksonomi Bloom (WAJIB gunakan hanya level berikut: ' . implode(', ', $d_bloom) . '). Sebar butir soal secara proporsional ke level-level tersebut dan cantumkan pada field "level_kognitif".';
        } else {
            $lines[] = 'Level kognitif (WAJIB untuk tiap butir kisi-kisi dan soal, cantumkan field "level_kognitif" dengan nilai persis C1, C2, C3, C4, C5, atau C6):';
            $lines[] = '- Kognitif C1 (Mengingat), C2 (Memahami), C3 (Mengaplikasikan), C4 (Menganalisis), C5 (Mengevaluasi), C6 (Mencipta).';
        }
        if ($d_kar) {
            $lines[] = '=======================================================';
            $lines[] = 'DISIPLIN IMPLEMENTASI KARAKTERISTIK / BENTUK KHUSUS SOAL (MUTLAK WAJIB DIPENUHI):';
            $lines[] = 'Target komposisi karakteristik: ' . implode(', ', $d_kar) . '.';
            $lines[] = 'PRINSIP PENTING TINGKAT KESULITAN & KARAKTERISTIK:';
            $lines[] = '- Karakteristik khusus (HOTS, Literacy, Numeracy, With Image) BUKAN HANYA untuk tingkat kesulitan Sukar!';
            $lines[] = '- Soal dengan tingkat kesulitan "Mudah" maupun "Sedang" JUGA BISA dan WAJIB dibuat dengan karakteristik HOTS / Literacy / Numeracy jika diminta pada komposisi.';
            $lines[] = '  * HOTS level Mudah/Sedang: stimulus kasus kontekstual sederhana atau situasi sehari-hari yang dekat dengan siswa, menganalisis hubungan sebab-akibat sederhana tanpa jebakan rumit.';
            $lines[] = '  * Literacy level Mudah/Sedang: wacana bacaan ringkas dan lugas (1-2 paragraf jelas), pertanyaan menguji pemahaman ide pokok, pesan tersirat, atau hubungan sebab-akibat dalam teks.';
            $lines[] = '  * Numeracy level Mudah/Sedang: data tabel/angka sederhana dengan perhitungan atau interpretasi langsung yang terukur.';
            $lines[] = '- PISAHKAN butir: Jika pengguna meminta ' . implode(' dan ', $d_kar) . ' dari total ' . $total . ' butir, PASTIKAN JUMLAH BUTIR YANG DIBERI LABEL DAN CIRI MASING-MASING KARAKTERISTIK TEPAT SESUAI TARGET TERSEBUT! Jangan menggabungkan seluruh karakteristik ke dalam butir yang sama sehingga butir lain kosong.';
            $lines[] = '- Tiap butir soal dan kisi-kisi WAJIB memiliki field "karakteristik" yang diisi persis sesuai jenisnya ("HOTS", "Literacy", "Numeracy", "With Image", atau jika satu butir memenuhi dua kriteria tulis misal "HOTS, Literacy"). Jika butir reguler, isi "".';
            $lines[] = 'DILARANG KERAS MEMBUAT SOAL TEKSTUAL HAFALAN BIASA untuk butir-butir berkarakteristik khusus! Ikuti panduan baku berikut:';

            if ($has_hots) {
                $lines[] = '--- STANDAR BAKU BUTIR HOTS (HIGHER ORDER THINKING SKILLS) ---';
                $lines[] = '1. DILARANG KERAS membuat pertanyaan hafalan definisi langsung, pengertian, atau hafalan langkah prosedural teoritis polos (contoh DILARANG: "Jelaskan bagaimana cara melakukan teknik...", "Sebutkan pengertian...", "Apa fungsi...", "Sebutkan tahapan...").';
                $lines[] = '2. WAJIB DIAWALI STIMULUS KASUS / SITUASI OTENTIK (2-4 kalimat): ceritakan skenario masalah nyata, dinamika pertandingan/lapangan, dilema taktis/strategi, situasi krisis, atau fenomena empiris yang relevan dengan topik materi.';
                $lines[] = '3. Dapat diterapkan pada tingkat kesulitan Mudah, Sedang, maupun Sukar (dengan menyesuaikan kompleksitas kasus stimulus).';
                $lines[] = '4. Siswa diminta mengidentifikasi akar masalah dari stimulus tersebut, membandingkan efektivitas opsi tindakan, memecahkan kebuntuan situasi, atau merumuskan strategi perbaikan berbasis prinsip materi.';
            }

            if ($has_literacy) {
                $lines[] = '--- STANDAR BAKU BUTIR LITERACY (LITERASI MEMBACA & ANALISIS TEKS) ---';
                $lines[] = '1. WAJIB MENYAJIKAN TEKS STIMULUS BACAAN yang utuh, bermakna, dan informatif (1-2 paragraf narasi deskriptif, artikel populer edukatif, studi kasus, atau dialog bermakna) sebelum kalimat pertanyaan.';
                $lines[] = '2. Dapat diterapkan pada tingkat kesulitan Mudah, Sedang, maupun Sukar.';
                $lines[] = '3. Format penulisan pada field "pertanyaan": Awali dengan teks bacaan terstruktur, contoh:';
                $lines[] = '   "Bacalah wacana berikut dengan cermat!\n\n[Teks bacaan narasi/artikel 1-2 paragraf kaya informasi]\n\nBerdasarkan wacana di atas, [kalimat pertanyaan analitis]..."';
                $lines[] = '4. Pertanyaan harus menguji kompetensi literasi: menemukan informasi tersirat, menganalisis hubungan kausalitas antar-peristiwa dalam bacaan, menyimpulkan pesan utama, atau mengevaluasi sudut pandang penulis.';
                $lines[] = '5. DILARANG membuat soal literasi yang berdiri sendiri tanpa teks bacaan!';
            }

            if ($has_numeracy) {
                $lines[] = '--- STANDAR BAKU BUTIR NUMERACY (NUMERASI & INTERPRETASI DATA) ---';
                $lines[] = '1. WAJIB MENYAJIKAN DATA KUANTITATIF (angka statistik, tabel data mini, persentase, perbandingan rasio, skor/waktu, atau kalkulasi logis) di dalam stimulus soal, disesuaikan dengan konteks materi yang sedang diuji.';
                $lines[] = '2. Siswa dituntut membaca data numerik, melakukan perbandingan atau perhitungan matematis logis, lalu mengambil keputusan/kesimpulan berbasis data tersebut.';
                $lines[] = '3. DILARANG membuat soal numerasi tanpa mencantumkan data angka/kuantitatif di dalam soal!';
            }

            if ($has_with_image) {
                $lines[] = '--- STANDAR BAKU BUTIR WITH IMAGE (SOAL BERGAMBAR / BERILUSTRASI VISUAL) ---';
                $lines[] = '1. WAJIB menyertakan blok dengan format persis:';
                $lines[] = '   [GAMBAR: Nama objek/diagram edukatif dalam bahasa Indonesia | search: english search keywords for Wikimedia]';
                $lines[] = '   Contoh:';
                $lines[] = '   - Mapel PJOK: [GAMBAR: Diagram teknik operan di atas kepala bola tangan | search: handball overhead pass technique]';
                $lines[] = '   - Mapel IPA: [GAMBAR: Diagram sistem pencernaan manusia dengan label organ | search: human digestive system diagram]';
                $lines[] = '   - Mapel Matematika: [GAMBAR: Jaring-jaring bangun ruang prisma segitiga | search: triangular prism net geometry]';
                $lines[] = '   - Mapel IPS: [GAMBAR: Peta persebaran flora dan fauna di Indonesia | search: map of fauna regions of indonesia]';
                $lines[] = '2. Pada teks pertanyaan, WAJIB MERUJUK SECARA LANGSUNG ke gambar tersebut (contoh: "Perhatikan gambar teknik gerakan di atas! Analisislah posisi kedua lengan saat...").';
                $lines[] = '3. DILARANG membuat deskripsi puitis/cerita orang tersenyum/suasana hati! Tuliskan objek visual materi pelajaran secara presisi dan teknis.';
                $lines[] = '4. Field "gambar" pada JSON diisi persis sama dengan teks di dalam blok [GAMBAR: ...] tersebut.';
                $lines[] = '5. Soal TIDAK BOLEH bisa dijawab tanpa melihat gambar!';
            }
            $lines[] = '=======================================================';
        }
        $lines[] = 'ATURAN MUTLAK FORMAT JENIS SOAL (DILARANG DILANGGAR):';
        $lines[] = '- Pilihan Ganda: pertanyaan WAJIB berupa kalimat tanya/perintah LENGKAP (BUKAN kalimat rumpang), field "opsi" WAJIB terisi A, B, C, D (4 opsi nyata dan masuk akal), kunci TEPAT 1 huruf. DILARANG memakai titik-titik (....) pada pertanyaan Pilihan Ganda.';
        $lines[] = '- Pilihan Ganda Kompleks: pertanyaan LENGKAP tanpa titik-titik, opsi A-D terisi, kunci TEPAT 2 huruf (contoh "A,C" atau "B,D").';
        $lines[] = '- Isian Singkat: pertanyaan WAJIB berupa kalimat rumpang yang memuat bagian "......" untuk diisi, DILARANG punya opsi, kunci 1-5 kata. Pertanyaan tanpa titik-titik JANGAN diberi label Isian Singkat.';
        $lines[] = '- Uraian: pertanyaan terbuka LENGKAP tanpa titik-titik, TANPA opsi, kunci berupa uraian 1-3 kalimat sebagai acuan penskoran.';
        $lines[] = 'LARANGAN KERAS: butir berkalimat titik-titik (contoh "Ibu kota Indonesia adalah .....") TIDAK BOLEH berlabel "Pilihan Ganda" atau "Pilihan Ganda Kompleks". Butir tanpa opsi A-D TIDAK BOLEH berlabel "Pilihan Ganda". Field "bentuk" pada "soal" dan "kisi_kisi" WAJIB sama persis dengan wujud butir.';
        $lines[] = '- Menjodohkan: Pada bagian "soal", HANYA DIBUAT 1 BUTIR SOAL yang memuat 1 tabel 4 kolom ("no", "kiri", "huruf", "kanan") dengan tepat ' . $n_menjodohkan . ' baris pasangan. TETAPI pada bagian "kisi_kisi", WAJIB DIBUAT TEPAT ' . $n_menjodohkan . ' BARIS KISI-KISI terpisah (masing-masing nomor urut untuk tiap baris pasangan yang dijodohkan dengan indikator spesifik per baris pasangan).';
        $lines[] = 'KUNCI JAWABAN WAJIB LENGKAP UNTUK SEMUA JENIS SOAL (DILARANG KOSONG, DILARANG HANYA MENGISI KUNCI PG):';
        $lines[] = '- Pilihan Ganda: "kunci" = 1 huruf benar; "pembahasan" = 1-2 kalimat alasan mengapa benar dan mengapa opsi lain salah.';
        $lines[] = '- Pilihan Ganda Kompleks: "kunci" = tepat 2 huruf benar; "pembahasan" = alasan tiap pilihan benar dan alasan pilihan lain salah.';
        $lines[] = '- Isian Singkat: "kunci" = kata/frasa jawaban persis (1-5 kata); "pembahasan" = sumber/alasan jawaban tersebut.';
        $lines[] = '- Uraian: "kunci" = jawaban model LENGKAP (3-6 kalimat, memuat semua poin yang dinilai); "pembahasan" = pedoman penskoran poin per poin.';
        $lines[] = '- Menjodohkan: "tabel" memuat pasangan "huruf" yang benar untuk tiap baris; "kunci" = ringkasan pasangan (contoh "1-B, 2-D, 3-A"); "pembahasan" = alasan tiap pasangan cocok.';
        $lines[] = '- Setiap butir WAJIB memiliki field "kunci" dan "pembahasan" terisi. Butir tanpa kunci/pembahasan dianggap cacat.';
        $lines[] = 'Kisi-kisi WAJIB memuat kolom: no, materi, cp, tp, indikator, bentuk, level_kognitif (L1-L4), kesulitan, karakteristik, bobot.';
        $lines[] = 'CP = rumuskan persis sesuai capaian pembelajaran resmi (fase/kelas terkait). TP = jabaran operasional topik/sub-topik di atas (1-2 kalimat, diawali kata kerja operasional).';
        $lines[] = 'Jawab HANYA dengan JSON valid (tanpa markdown, tanpa penjelasan di luar JSON) memakai skema persis ini:';
        $lines[] = '{"kisi_kisi":[{"no":1,"materi":"...","cp":"...","tp":"...","indikator":"...","bentuk":"Pilihan Ganda","level_kognitif":"L2","kesulitan":"Sedang","karakteristik":"HOTS","bobot":1}],"soal":[{"no":1,"bentuk":"Pilihan Ganda","karakteristik":"HOTS","pertanyaan":"...","gambar":"...","opsi":{"A":"...","B":"...","C":"...","D":"..."},"tabel":[],"kunci":"A","pembahasan":"...","cp":"...","tp":"...","indikator":"...","level_kognitif":"L2","kesulitan":"Sedang","bobot":1}]}';
        if (!$has_with_image) {
            $lines[] = 'Field "gambar", "gambar_caption", dan "gambar_svg" pada tiap butir soal: WAJIB STRING KOSONG "" karena pengguna TIDAK MEMILIH opsi With Image. DILARANG MENULISKAN BLOK [GAMBAR: ...] DI DALAM TEKS PERTANYAAN!';
        } else {
            $lines[] = 'KETENTUAN KHUSUS UNTUK BUTIR WITH IMAGE (ILUSTRASI VISUAL ASLI GENERATOR):';
            $lines[] = '1. Generator WAJIB membuat ilustrasi/diagram edukatif sendiri menggunakan format SVG mandiri pada field "gambar_svg" (DILARANG mengambil URL web luar).';
            $lines[] = '2. Pada field "gambar_caption", tuliskan judul formal diagram (contoh: "Diagram Lapangan Bola Voli dan Ukuran Garis Serang").';
            $lines[] = '3. Pada field "gambar_svg", tuliskan kode XML SVG utuh diawali <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 500 300"> dan diakhiri </svg>. Diagram harus memiliki latar belakang terang, garis dimensi berpanah, serta label teks nama/angka yang tajam dan presisi sesuai materi soal.';
            $lines[] = '4. Field "gambar" diisi sama dengan gambar_caption. Pada teks "pertanyaan", cantumkan kalimat stimulus pengantar (misal: "Perhatikan diagram berikut!") dan sertakan blok [GAMBAR: {gambar_caption}].';
            $lines[] = '5. Untuk butir soal reguler yang TIDAK memiliki karakteristik With Image, field "gambar_svg", "gambar_caption", dan "gambar" WAJIB diisi string kosong "".';
        }
        $lines[] = 'Untuk bentuk selain Pilihan Ganda / Pilihan Ganda Kompleks, isi "opsi" dengan {} dan "kunci" dengan jawaban benar sesuai aturan bentuk di atas. Untuk Menjodohkan, "opsi" tetap {} dan "tabel" WAJIB diisi sesuai aturan. Nomor "no" pada "kisi_kisi" urut 1 sampai ' . $total . '. Nomor "no" pada "soal" urut 1 sampai ' . $total_soal_item . ' (Menjodohkan hanya 1 nomor karena hanya 1 butir soal).';
        return implode("\n", $lines);
    }
}

if (!function_exists('ai_build_perangkat_prompt')) {
    // Susun prompt generate 1 dokumen Perangkat Pembelajaran (CP/TP, ATP, Modul Ajar,
    // RPP, Silabus, Prota, Promes, KKTP, Lainnya) sesuai kurikulum madrasah/sekolah.
    // $in: kurikulum, jenis_perangkat, mapel, kelas, semester, tahun_ajaran,
    //      topik, sub_topik, materi, instruksi_tambahan.
    function ai_build_perangkat_prompt(array $in): string {
        $jenis = trim((string)($in['jenis_perangkat'] ?? 'Modul Ajar'));
        $is_rpp = (stripos($jenis, 'rpp') !== false);
        $judul_jenis = $is_rpp ? 'RPP (RENCANA PELAKSANAAN PEMBELAJARAN)' : 'MODUL AJAR';
        $is_pai_madrasah = ai_mapel_is_pai_madrasah(trim((string)($in['mapel'] ?? '')));

        // Identitas resmi dari data login guru + profil madrasah (bukan dummy).
        $ident_madrasah = trim((string)($in['madrasah'] ?? ''));
        if ($ident_madrasah === '') $ident_madrasah = '[Nama Sekolah / Madrasah]';
        $ident_guru = trim((string)($in['guru'] ?? ''));
        if ($ident_guru === '') $ident_guru = '[Nama Guru]';
        $ident_nip = trim((string)($in['nip_guru'] ?? ''));
        if ($ident_nip === '') $ident_nip = '................................................';
        $ident_nip_kepala = trim((string)($in['nip_kepala'] ?? ''));
        if ($ident_nip_kepala === '') $ident_nip_kepala = '...........................................';
        $ident_kepala = trim((string)($in['kepala_madrasah'] ?? ''));
        if ($ident_kepala === '') $ident_kepala = '..........................................';
        $ident_tempat = trim((string)($in['tempat_pengesahan'] ?? ''));
        $ident_tanggal = trim((string)($in['tanggal_pengesahan'] ?? ''));
        if ($ident_tanggal === '') $ident_tanggal = ai_tanggal_indonesia();
        $lines = [];
        $lines[] = 'Anda adalah penyusun perangkat pembelajaran profesional untuk madrasah/sekolah di Indonesia.';
        $lines[] = 'Buatkan 1 dokumen "' . $jenis . '" yang lengkap, rapi, dan siap pakai beserta kunci/penjelasan bila relevan.';
        $lines[] = '';
        $lines[] = 'ATURAN AKURASI & KONSISTENSI (WAJIB, TIDAK BOLEH DILANGGAR):';
        $lines[] = '- Ini dokumen untuk mengajar siswa nyata. DILARANG mengarang fakta kurikulum, regulasi, atau materi.';
        if ($is_pai_madrasah) {
            $lines[] = '- Acuan kompetensi utama: Capaian Pembelajaran (CP) mapel PAI & Bahasa Arab madrasah dari SK Dirjen Pendis Nomor 9941 Tahun 2025 untuk fase/kelas terkait. Dokumen ini menetapkan CP (kompetensi), BUKAN daftar nama bab per semester.';
            $lines[] = '- DILARANG memakai CP PAI terpadu BSKAP 046 untuk mapel ini.';
        } else {
            $lines[] = '- Acuan kompetensi utama: Capaian Pembelajaran (CP) BSKAP Nomor 046/H/KR/2025 untuk fase/kelas terkait. BSKAP 046/2025 menetapkan CP (kompetensi), BUKAN daftar nama bab per semester.';
        }
        $lines[] = '- Daftar bab/materi per semester harus merupakan penjabaran yang wajar dari CP resmi (' . ($is_pai_madrasah ? 'SK Dirjen Pendis 9941/2025' : 'BSKAP 046/2025') . ') dan selaras dengan buku teks resmi Kurikulum Merdeka/Kemendikdasmen (atau Kemenag untuk mapel PAI/madrasah) yang berlaku untuk mapel/kelas tersebut.';
        $lines[] = '- JANGAN mengarang judul bab yang tidak lazim/tidak ada di buku teks resmi. Gunakan nama topik resmi/umum yang dapat diverifikasi.';
        $lines[] = '- Jika guru mengisi "Materi pokok/Topik" atau "Materi detail/acuan buku", itu adalah ACUAN UTAMA. Susun bab/urutan berdasarkan acuan itu, jangan mengganti dengan bab lain.';
        $lines[] = '- Untuk input yang sama (mapel, kelas, semester, topik, materi), hasil harus stabil/konsisten: urutan bab, ruang lingkup, dan istilah tidak boleh berubah-ubah.';
        $lines[] = '- Bila pembagian semester tidak ditetapkan eksplisit oleh CP (' . ($is_pai_madrasah ? 'SK Dirjen Pendis 9941/2025' : 'BSKAP yang hanya memuat CP') . '), tulis pemetaan sebagai usulan ATP berdasarkan CP resmi + buku teks resmi, dan jangan mengklaim sebagai "ketetapan resmi untuk pembagian semester".';
        $lines[] = '- Gunakan istilah murid, fase, capaian pembelajaran, tujuan pembelajaran sesuai CP resmi yang berlaku.';
        if (trim((string)($in['semester'] ?? '')) !== '') {
            $lines[] = '- SEMESTER MUTLAK: ' . trim((string)$in['semester']) . '. SELURUH bab, tujuan pembelajaran, materi, langkah pembelajaran, dan asesmen WAJIB materi semester tersebut. DILARANG KERAS menampilkan/menukar materi semester lain (mis. permintaan Semester 2 tidak boleh diisi materi Semester 1).';
        }

        // Update Pengetahuan CP BSKAP 046/2025 & Kurikulum
        $curriculum_info = ai_curriculum_knowledge($in);
        $lines = array_merge($lines, $curriculum_info);

        $lines[] = 'Konteks pembelajaran:';
        $lines[] = '- Jenis perangkat: ' . $jenis;
        $lines[] = '- Mata pelajaran: ' . trim((string)($in['mapel'] ?? '-'));
        $lines[] = '- Kelas: ' . trim((string)($in['kelas'] ?? '-'));
        if (trim((string)($in['semester'] ?? '')) !== '') $lines[] = '- Semester: ' . trim((string)$in['semester']);
        if (trim((string)($in['tahun_ajaran'] ?? '')) !== '') $lines[] = '- Tahun ajaran: ' . trim((string)$in['tahun_ajaran']);
        $jenjang_info_p = ai_jenjang_from_madrasah($ident_madrasah, (string)($in['kelas'] ?? ''));
        if (($jenjang_info_p['kode'] ?? '') !== '') {
            $lines[] = '- Jenjang sekolah (dari nama sekolah): ' . $jenjang_info_p['label'] . ' (' . $jenjang_info_p['rentang'] . ', ' . $jenjang_info_p['fase'] . '). WAJIB sesuaikan seluruh perangkat dengan jenjang ini.';
        }
        $lines[] = 'IDENTITAS RESMI (WAJIB DIPAKAI PERSIS, DILARANG MENGGANTI ATAU MEMBUAT DATA DUMMY):';
        $lines[] = '- Nama madrasah/sekolah: ' . $ident_madrasah;
        $lines[] = '- Nama penyusun (guru): ' . $ident_guru;
        $lines[] = '- NIP/NUPTK penyusun: ' . $ident_nip;
        $lines[] = '- Nama kepala madrasah (untuk lembar pengesahan): ' . $ident_kepala;
        $lines[] = '- Tempat & tanggal pengesahan: ' . trim(($ident_tempat !== '' ? $ident_tempat . ', ' : '') . $ident_tanggal);
        $lines[] = '- Tulis identitas tersebut pada bagian identitas dokumen, setiap bab, dan lembar pengesahan. JANGAN menulis nama madrasah/guru lain, JANGAN memakai placeholder.';
        $topik_clean = trim((string)($in['topik'] ?? ''));
        $sem_clean = trim((string)($in['semester'] ?? ''));
        $is_modul_rpp = (stripos($jenis, 'modul') !== false || stripos($jenis, 'rpp') !== false);

        if ($topik_clean !== '') {
            $lines[] = '- Fokus Topik / Bab Tertentu: ' . $topik_clean;
        } else {
            if ($is_modul_rpp) {
                if ($sem_clean === 'Semester 1') {
                    $cakupan_label = 'Semester 1 (Ganjil)';
                    $cakupan_mandat = 'AI WAJIB MENYUSUN MODUL PEMBELAJARAN UNTUK SELURUH BAB DALAM SEMESTER 1 (Bab 1, Bab 2, Bab 3, dst. sampai tuntas seluruh bab/materi Semester 1)';
                } elseif ($sem_clean === 'Semester 2') {
                    $cakupan_label = 'Semester 2 (Genap)';
                    $cakupan_mandat = 'AI WAJIB MENYUSUN MODUL PEMBELAJARAN UNTUK SELURUH BAB DALAM SEMESTER 2 (seluruh bab materi semester 2 sampai tuntas)';
                } else {
                    $cakupan_label = 'Semua Semester (1 Tahun Ajaran Penuh: Semester 1 & Semester 2)';
                    $cakupan_mandat = 'AI WAJIB MENYUSUN MODUL PEMBELAJARAN UNTUK SELURUH BAB DALAM 2 SEMESTER (SEMESTER 1 DAN SEMESTER 2 SECARA LENGKAP DARI BAB PERTAMA HINGGA BAB TERAKHIR 1 TAHUN PENUH)';
                }
                $lines[] = '- CAKUPAN BAB MATERI (MUTLAK WAJIB MENYUSUN SEMUA BAB DALAM SATU DOKUMEN UTUH):';
                $lines[] = '  * Guru memilih: ' . $cakupan_label . '.';
                $lines[] = '  * ' . $cakupan_mandat . ' untuk mata pelajaran ' . trim((string)($in['mapel'] ?? '')) . ' kelas ' . trim((string)($in['kelas'] ?? '')) . ' berpedoman pada Capaian Pembelajaran (CP) resmi ' . ($is_pai_madrasah ? 'SK Dirjen Pendis 9941/2025 (PAI & Bahasa Arab)' : 'BSKAP 046/2025') . ' dan buku teks resmi yang berlaku.';
                $lines[] = '  * DILARANG KERAS HANYA MEMBUAT 1 BAB! Guru membutuhkan dokumen modul ajar komprehensif yang memuat seluruh bab secara utuh dan tidak terpisah-pisah.';
                $lines[] = '  * Nama bab/topik harus selaras dengan buku teks resmi Kemendikdasmen/Kemenag untuk mapel dan kelas tersebut. Jangan mengarang judul bab. Jika guru memberikan daftar materi/bab, gunakan daftar itu persis.';
                $lines[] = '  * Judul dokumen ("judul"): "' . $jenis . ' ' . trim((string)($in['mapel'] ?? '')) . ' ' . trim((string)($in['kelas'] ?? '')) . ' ' . $cakupan_label . ' (Lengkap Seluruh Bab)"';
            } else {
                $lines[] = '- Cakupan Materi: Seluruh capaian pembelajaran / ruang lingkup materi mata pelajaran ' . trim((string)($in['mapel'] ?? '')) . ' untuk ' . trim((string)($in['kelas'] ?? '')) . (!empty($in['semester']) ? ' ' . trim((string)$in['semester']) : ' (1 Tahun Ajaran Penuh)') . ' sesuai regulasi kurikulum.';
            }
        }
        if (trim((string)($in['sub_topik'] ?? '')) !== '') $lines[] = '- Sub topik (fokus turunan): ' . trim((string)$in['sub_topik']);
        if (trim((string)($in['materi'] ?? '')) !== '') {
            $lines[] = '- ACUAN MATERI DETAIL DARI GURU (WAJIB DIBACA SELURUHNYA, DILARANG DILEWATI):';
            $lines[] = $in['materi'];
            $lines[] = 'BATASAN TOPIK: hanya susun perangkat dari topik/sub-topik dan materi di atas. JANGAN melebar ke bab lain di luar itu. Materi tersebut adalah materi ' . (!empty($sem_clean) ? $sem_clean : 'semester terpilih') . '; jangan menukarnya ke semester lain.';
        } else {
            $lines[] = '- Materi detail: tidak diberikan. Susun perangkat secara terstruktur dan komprehensif sesuai mapel/kelas/semester dan kurikulum yang ditentukan.';
        }
        if (trim((string)($in['instruksi_tambahan'] ?? '')) !== '') {
            $lines[] = '- Instruksi / Perintah Tambahan Khusus: ' . trim((string)$in['instruksi_tambahan']) . ' (PENTING: Wajib dipatuhi dan diimplementasikan pada dokumen yang dibuat. Bila instruksi meminta gambar/ilustrasi, WAJIB menuliskan blok [GAMBAR: uraian detail objek gambar agar guru dapat menggambar ulang/menempelkan gambar pada naskah cetak] pada bagian yang memerlukan gambar).';
        }
        $lines[] = 'Struktur dokumen sesuai jenis perangkat:';
        $lines[] = '- CP/TP: tulis CP (turunan kurikulum sesuai fase/kelas) + daftar TP operasional per pertemuan (diawali kata kerja operasional), masing-masing 1-2 kalimat.';
        $lines[] = '- ATP: tulis alur tujuan pembelajaran per pertemuan/bab secara berurutan (tujuan, materi pokok, perkiraan JP).';
        $lines[] = '- Modul Ajar / RPP: WAJIB disusun dengan Pendekatan DEEP LEARNING (Versi 2 CP 046-2025) dan memakai struktur A-K yang SAMA untuk keduanya (Modul Ajar dan RPP hanya beda nama dokumen). Jika guru tidak membatasi topik pada 1 bab tertentu, AI WAJIB MENYUSUN DOKUMEN UNTUK SELURUH BAB DALAM SEMESTER TERPILIH (atau 2 semester jika dipilih Semua Semester) DALAM SATU DOKUMEN UTUH DENGAN STRUKTUR BERIKUT:';
        $lines[] = '  BAGIAN AWAL:';
        $lines[] = '  ' . $judul_jenis . ' KURIKULUM MERDEKA (DEEP LEARNING)';
        $lines[] = '  Nama Sekolah       : ' . $ident_madrasah;
        $lines[] = '  Nama Penyusun      : ' . $ident_guru;
        $lines[] = '  NIP/NUPTK          : ' . $ident_nip;
        $lines[] = '  Mata Pelajaran     : ' . trim((string)($in['mapel'] ?? ''));
        $lines[] = '  Fase / Kelas       : ' . trim((string)($in['kelas'] ?? ''));
        $lines[] = '  Semester           : ' . (!empty($in['semester']) ? trim((string)$in['semester']) : 'Semester 1 & 2 (Semua Semester)');
        $lines[] = '  Tahun Pelajaran    : ' . trim((string)($in['tahun_ajaran'] ?? '2025/2026'));
        $lines[] = '';
        $lines[] = '  PEMETAAN MATERI & CAPAIAN PEMBELAJARAN (CP) ' . ($is_pai_madrasah ? 'SK DIRJEN PENDIS 9941/2025 (PAI & BAHASA ARAB)' : 'BSKAP 046/2025') . ':';
        $lines[] = '  Tuliskan tabel pemetaan seluruh bab dalam cakupan semester/tahun ini: No | Bab & Topik Materi | Alokasi Waktu (JP & Pertemuan) | Elemen & Ringkasan CP ' . ($is_pai_madrasah ? 'SK Dirjen Pendis 9941/2025' : 'BSKAP 046/2025') . '.';
        $lines[] = '  * Kolom "Elemen & Ringkasan CP" WAJIB memuat butir CP resmi yang relevan dengan bab pada baris itu. DILARANG menyalin butir CP yang sama ke semua baris dan DILARANG memakai CP bab lain.';
        $lines[] = '';
        $lines[] = '  KEMUDIAN SUSUN UNIT MODUL LENGKAP UNTUK SETIAP BAB SECARA BERURUTAN (BAB 1, BAB 2, DST.):';
        $lines[] = '  Untuk SETIAP BAB (misal Bab 1, lalu Bab 2, dst.), sajikan struktur lengkap berikut:';
        $lines[] = '  ====================================================================';
        $lines[] = '  ' . $judul_jenis . ' BAB [Nomor]: [JUDUL BAB / TOPIK MATERI]';
        $lines[] = '  (PERINGATAN SANGAT KERAS: BAGIAN A, B, C, DAN D DI BAWAH INI WAJIB DITULIS RINCI, DETAIL, DAN LENGKAP BERCABANG SUB-POIN SEPERTI DI BAWAH INI. DILARANG KERAS DIBUAT HANYA 1 BARIS SINGKAT!)';
        $lines[] = '';
        $lines[] = '  A. IDENTITAS MODUL';
        $lines[] = '     - Nama Sekolah: ' . $ident_madrasah;
        $lines[] = '     - Nama Penyusun: ' . $ident_guru;
        $lines[] = '     - NIP/NUPTK: ' . $ident_nip;
        $lines[] = '     - Mata Pelajaran: ' . trim((string)($in['mapel'] ?? ''));
        $lines[] = '     - Kelas / Fase / Semester: ' . trim((string)($in['kelas'] ?? '')) . ' / [Fase] / ' . (!empty($in['semester']) ? trim((string)$in['semester']) : 'Semester 1/2');
        $lines[] = '     - Alokasi Waktu: [Total JP] JP ([Jumlah] kali pertemuan)';
        $lines[] = '     - Tahun Pelajaran: ' . trim((string)($in['tahun_ajaran'] ?? '2025/2026'));
        $lines[] = '';
        $lines[] = '  B. IDENTIFIKASI KESIAPAN PESERTA DIDIK';
        $lines[] = '     - Pengetahuan Awal: uraikan secara detail pengetahuan dan pengalaman prasyarat yang sudah dimiliki murid sebelum mempelajari bab ini.';
        $lines[] = '     - Minat: uraikan minat belajar murid terkait topik ini dan bagaimana guru memanfaatkan minat tersebut dalam aktivitas pembelajaran.';
        $lines[] = '     - Latar Belakang: uraikan latar belakang sosial, budaya, dan lingkungan peserta didik yang relevan.';
        $lines[] = '     - Kebutuhan Belajar:';
        $lines[] = '       * Visual: jelaskan bagaimana murid visual difasilitasi dengan media gambar, diagram alur, teks tayang, dan grafik.';
        $lines[] = '       * Auditori: jelaskan bagaimana murid auditori difasilitasi lewat menyimak penjelasan guru/audio, diskusi lisan, dan tanya jawab.';
        $lines[] = '       * Kinestetik: jelaskan bagaimana murid kinestetik difasilitasi lewat bermain peran, manipulasi alat peraga nyata, dan kegiatan aktif bergerak.';
        $lines[] = '';
        $lines[] = '  C. KARAKTERISTIK MATERI PELAJARAN';
        $lines[] = '     - Jenis Pengetahuan yang Akan Dicapai:';
        $lines[] = '       * Konseptual: uraikan konsep-konsep esensial, definisi, prinsip, dan fakta penting yang dipelajari pada bab ini.';
        $lines[] = '       * Prosedural: uraikan langkah-langkah praktis, metode, dan prosedur keterampilan yang harus dikuasai murid.';
        $lines[] = '     - Relevansi dengan Kehidupan Nyata Peserta Didik: jelaskan secara kontekstual manfaat langsung dan aplikasi materi ini dalam keseharian murid.';
        $lines[] = '     - Tingkat Kesulitan: analisis tingkat kerumitan materi dan bentuk bantuan bimbingan (scaffolding) yang disiapkan guru.';
        $lines[] = '     - Struktur Materi: uraikan alur penyajian materi secara bertahap dan logis dari pengenalan awal hingga tahap penerapan nyata.';
        $lines[] = '     - Integrasi Nilai dan Karakter: uraikan nilai moral, adab madrasah, toleransi, dan karakter positif yang ditanamkan.';
        $lines[] = '';
        $lines[] = '  D. DIMENSI PROFIL LULUSAN';
        $lines[] = '     Tuliskan secara lengkap dan jelas rincian pelaksanaan 8 DIMENSI PROFIL LULUSAN pada bab ini:';
        $lines[] = '     - Keimanan dan Ketakwaan terhadap Tuhan Yang Maha Esa, dan Berakhlak Mulia: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '     - Kewargaan: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '     - Penalaran Kritis: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '     - Kreativitas: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '     - Kolaborasi: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '     - Kemandirian: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '     - Kesehatan: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '     - Komunikasi: [uraikan implementasi konkretnya pada bab ini]';
        $lines[] = '';
        $lines[] = '  E. SARANA DAN PRASARANA (Materi ajar, Alat dan bahan)';
        $lines[] = '     Materi Pokok:';
        $lines[] = '     1. [Sub bab materi pokok 1]';
        $lines[] = '     2. [Sub bab materi pokok 2]';
        $lines[] = '     3. [Sub bab materi pokok 3]';
        $lines[] = '     Alat dan bahan:';
        $lines[] = '     1. [Peralatan ruang kelas/alat peraga/perangkat digital]';
        $lines[] = '     2. [Alat tulis, kertas gambar, kartu konsep/LKPD]';
        $lines[] = '     Media :';
        $lines[] = '     Media Pembelajaran:';
        $lines[] = '     1. Buku Siswa (edisi revisi ' . ($is_pai_madrasah ? 'CP SK Dirjen Pendis 9941/2025' : 'CP BSKAP 046/2025') . ')';
        $lines[] = '     2. LCD Projector / tayangan multimedia visual interaktif';
        $lines[] = '     3. Kartu kata / bagan gambar / spesimen alat peraga nyata';
        $lines[] = '     Sumber Belajar:';
        $lines[] = '     1. Buku Panduan Guru (edisi revisi ' . ($is_pai_madrasah ? 'CP SK Dirjen Pendis 9941/2025' : 'CP BSKAP 046/2025') . ')';
        $lines[] = '     2. Buku teks pendamping / bacaan fiksi-nonfiksi yang relevan';
        $lines[] = '     3. Lingkungan sekitar sekolah/madrasah dan sumber daring edukatif';
        $lines[] = '';
        $lines[] = '  F. DESAIN PEMBELAJARAN BAB:';
        $lines[] = $is_pai_madrasah
            ? '     - Capaian Pembelajaran (CP) elemen terkait dari SK Dirjen Pendis 9941/2025 (PAI & Bahasa Arab).'
            : '     - Capaian Pembelajaran (CP) elemen terkait dari BSKAP 046/2025.';
        $lines[] = '     - Lintas Disiplin Ilmu (kaitan materi dengan mapel lain).';
        $lines[] = '     - Tujuan Pembelajaran dirinci per pertemuan: Pertemuan 1: ... (.. JP), Pertemuan 2: ... (.. JP), dst.';
        $lines[] = '     - Indikator Ketercapaian TP & Topik Kontekstual.';
        $lines[] = '     - Pemahaman Bermakna & Pertanyaan Pemantik (Mindful, Meaningful, Joyful).';
        $lines[] = '';
        $lines[] = '  G. MODEL PEMBELAJARAN:';
        $lines[] = '     Model & Pendekatan: Pembelajaran Mendalam (Deep Learning: Mindful, Meaningful, Joyful Learning) dengan Model (Problem-Based Learning / Project-Based Learning / Pembelajaran Berbasis Teks / Kooperatif).';
        $lines[] = '     1. Metode:';
        $lines[] = '        a. Diskusi kelompok';
        $lines[] = '        b. Tanya jawab interaktif';
        $lines[] = '        c. Eksplorasi / demonstrasi langsung';
        $lines[] = '        d. Penugasan bermakna';
        $lines[] = '     2. Teknik:';
        $lines[] = '        a. Pembelajaran berbasis masalah kontekstual';
        $lines[] = '        b. Bimbingan bertingkat (scaffolding) & bermain peran';
        $lines[] = '        c. Berpikir-berpasangan-berbagi (Think-Pair-Share)';
        $lines[] = '     3. Strategi Pembelajaran Berdiferensiasi (Diferensiasi Konten, Proses, dan Produk).';
        $lines[] = '';
        $lines[] = '  H. LANGKAH-LANGKAH PEMBELAJARAN BERDIFERENSIASI (MUTLAK WAJIB LENGKAP SEMUA PERTEMUAN, WAJIB BERBENTUK TABEL):';
        $lines[] = '     Tulis langkah KBM untuk SETIAP PERTEMUAN bab ini (Pertemuan 1, Pertemuan 2, dst. sampai selesai).';
        $lines[] = '     Setiap pertemuan diawali baris judul: PERTEMUAN [n] ([..] JP / [..] MENIT) - Topik: [Topik Pertemuan]';
        $lines[] = '     Di bawah judul pertemuan, WAJIB tulis TABEL dengan pemisah kolom " | " dan kolom persis (urutan WAJIB):';
        $lines[] = '     No | Pertemuan | Tahap Kegiatan | Uraian Kegiatan Pembelajaran | Diferensiasi | Alokasi Waktu';
        $lines[] = '     Kolom "Alokasi Waktu" WAJIB berada PALING AKHIR dan kolom "No" di paling awal. Isi tepat 3 baris kegiatan: Pendahuluan, Inti, dan Penutup (JANGAN digabung, JANGAN dikosongkan).';
        $lines[] = '     Contoh format yang benar:';
        $lines[] = '     No | Pertemuan | Tahap Kegiatan | Uraian Kegiatan Pembelajaran | Diferensiasi | Alokasi Waktu';
        $lines[] = '     1 | Pertemuan 1 | Pendahuluan | Salam, doa, presensi, apersepsi (Joyful), motivasi (Meaningful), penyampaian tujuan pembelajaran. | Semua murid mengikuti pembukaan; murid yang perlu bimbingan duduk dekat guru. | 10 menit';
        $lines[] = '     2 | Pertemuan 1 | Inti | Aktivitas 1 (Mindful): ...; Aktivitas 2 (Meaningful): ...; Aktivitas 3 (Joyful): .... | Murid cepat: tugas pengayaan/HOTS; murid sedang: diskusi kelompok dengan panduan; murid perlu bimbingan: pendampingan guru dan LKPD bergambar. | 60 menit';
        $lines[] = '     3 | Pertemuan 1 | Penutup | Refleksi (Mindful), rangkuman bersama, penugasan tindak lanjut, doa dan salam. | Murid menyampaikan refleksi lisan atau tertulis sesuai kesiapan. | 10 menit';
        $lines[] = '     (lanjutkan menulis judul + tabel yang sama untuk Pertemuan 2, 3, 4, dst. sampai seluruh pertemuan bab ini selesai)';
        $lines[] = '';
        $lines[] = '  I. ASESMEN PEMBELAJARAN BAB (WAJIB RINCI DAN DETAIL â€” DILARANG HANYA 1 BARIS PER JENIS!):';
        $lines[] = '     1. ASESMEN DIAGNOSTIK';
        $lines[] = '        - Tanya Jawab: [tuliskan 3-5 pertanyaan lisan untuk mengukur pengetahuan awal murid tentang materi bab ini]';
        $lines[] = '        - Kuis/Aktivitas Singkat: [tuliskan permainan/aktivitas pembuka untuk memetakan kesiapan dan minat awal murid]';
        $lines[] = '        - Tindak Lanjut Diagnostik: [uraikan bagaimana hasil diagnostik dipakai untuk mengelompokkan murid dan menyiapkan diferensiasi]';
        $lines[] = '     2. ASESMEN FORMATIF (DILAKUKAN SELAMA PROSES PEMBELAJARAN)';
        $lines[] = '        - Tanya Jawab Lisan: [contoh pertanyaan pemahaman konsep pada bab ini]';
        $lines[] = '        - Observasi Diskusi Kelompok: [aspek yang diamati: partisipasi aktif, kemampuan berpendapat, kerja sama, dan sikap santun]';
        $lines[] = '        - Latihan Soal / LKPD: [tuliskan 3-5 butir latihan konkret sesuai materi bab ini beserta kunci pedoman]';
        $lines[] = '        - Observasi Performa: [aspek yang diamati: fokus menyimak, keaktifan tanya jawab, antusiasme praktik/bermain peran]';
        $lines[] = '        - Rubrik Penilaian Formatif: tuliskan tabel rubrik dengan kriteria Belum Berkembang (1), Mulai Berkembang (2), Berkembang Sesuai Harapan (3), Sangat Berkembang (4).';
        $lines[] = '     3. ASESMEN SUMATIF (AKHIR BAB)';
        $lines[] = '        - Produk / Proyek: [tuliskan nama tugas produk/karya akhir bab beserta aspek penilaiannya: isi, struktur, kerapian, kreativitas]';
        $lines[] = '        - Praktik / Kinerja: [tuliskan bentuk unjuk kerja/performansi/presentasi beserta aspek penilaiannya]';
        $lines[] = '        - Tes Tertulis: [tuliskan NASKAH SOAL LENGKAP (BUKAN hanya kisi-kisi/tabel ringkas) MINIMAL 10 soal Pilihan Ganda + 5 soal Pilihan Ganda Kompleks + 5 soal Isian Singkat + 5 soal Uraian beserta KUNCI LENGKAP dan bobot skor dengan TOTAL SKOR MAKSIMAL 100]. ATURAN JENIS TERTULIS: (1) Pilihan Ganda WAJIB ditulis LENGKAP dengan pertanyaan + pilihan jawaban A., B., C., D. (4 opsi nyata) + kunci 1 huruf â€” DILARANG menulis soal PG hanya berisi pertanyaan dan kunci tanpa pilihan jawaban; (2) Pilihan Ganda Kompleks WAJIB pertanyaan + pilihan A., B., C., D. (4 opsi) + kunci 2 huruf (mis. A,C) â€” DILARANG hanya kunci tanpa opsi; (3) Isian Singkat WAJIB kalimat rumpang bertitik-titik + kunci kata; (4) Uraian WAJIB kunci jawaban model lengkap. DILARANG menyebut "Pilihan Ganda" untuk kalimat titik-titik, dan DILARANG mengosongkan kunci jenis apa pun. Contoh format PG yang BENAR: "1. (PG) Ibu kota Provinsi Jawa Barat adalah ... A. Bandung B. Semarang C. Surabaya D. Medan â€” Kunci: A".';
        $lines[] = '';
        $lines[] = '  J. KEGIATAN REMEDIAL DAN PENGAYAAN (WAJIB RINCI DAN DETAIL):';
        $lines[] = '     1. KEGIATAN REMEDIAL (BAGI MURID YANG BELUM MENCAPAI TUJUAN PEMBELAJARAN):';
        $lines[] = '        - Identifikasi Murid: murid yang belum mencapai KKTP pada asesmen formatif/sumatif bab ini.';
        $lines[] = '        - Bentuk Kegiatan: (a) pengulangan materi esensial dengan pendekatan individual/kelompok kecil; (b) bimbingan bertahap (scaffolding) sesuai kesulitan murid; (c) pemberian tugas individual tambahan yang sifatnya memperbaiki pemahaman; (d) pendampingan tutor sebaya dari murid yang sudah tuntas.';
        $lines[] = '        - Waktu Pelaksanaan: di luar jam KBM utama atau pada kegiatan pendampingan khusus.';
        $lines[] = '        - Kriteria Keberhasilan: murid mampu menunjukkan capaian minimal sesuai indikator ketercapaian tujuan pembelajaran.';
        $lines[] = '        - Tabel Program Remedial (WAJIB tabel NYATA, bukan teks "Tabel: ..."): tulis baris header "No | Nama Murid | Indikator Belum Tuntas | Bentuk Kegiatan Remedial | Hasil" lalu LANGSUNG 2-3 baris data pada baris terpisah (contoh: "1 | Ahmad | Menjelaskan konsep ... | Bimbingan terbimbing | Tuntas (78)"). DILARANG menulis kata "Tabel:" saja tanpa baris data.';
        $lines[] = '     2. KEGIATAN PENGAYAAN (BAGI MURID YANG TELAH MENCAPAI/MELEBIHI TUJUAN PEMBELAJARAN):';
        $lines[] = '        - Identifikasi Murid: murid dengan daya tangkap cepat dan hasil belajar di atas capaian teman sekelas.';
        $lines[] = '        - Bentuk Kegiatan: (a) penugasan proyek tambahan yang lebih menantang; (b) eksplorasi soal-soal HOTS (Higher Order Thinking Skills); (c) kegiatan tutor sebaya untuk membantu teman; (d) pengayaan literasi terkait materi dengan sumber bacaan lebih luas.';
        $lines[] = '        - Waktu Pelaksanaan: menyatu dalam kegiatan pembelajaran atau penugasan mandiri terstruktur.';
        $lines[] = '        - Kriteria Keberhasilan: murid mampu menghasilkan karya/analisis mendalam melebihi capaian standar minimum.';
        $lines[] = '        - Tabel Program Pengayaan (WAJIB tabel NYATA, bukan teks "Tabel: ..."): tulis baris header "No | Nama Murid | Bentuk Pengayaan | Target Capaian | Hasil" lalu LANGSUNG 2-3 baris data pada baris terpisah (contoh: "1 | Siti | Proyek poster kampanye | Menganalisis kasus baru | Sangat baik"). DILARANG menulis kata "Tabel:" saja tanpa baris data.';
        $lines[] = '';
        $lines[] = '  K. REFLEKSI PESERTA DIDIK DAN GURU (WAJIB RINCI DAN DETAIL):';
        $lines[] = '     1. REFLEKSI PESERTA DIDIK';
        $lines[] = '        - Tabel refleksi murid (WAJIB tabel NYATA): tulis header "No | Pernyataan Refleksi Bab Ini | Sudah Dapat | Masih Perlu Belajar Lagi" lalu LANGSUNG 5-7 baris pernyataan pada baris terpisah (contoh: "1 | Saya dapat menjelaskan konsep utama | [ ] | [ ]"). DILARANG menulis kata "Tabel:" saja tanpa baris data.';
        $lines[] = '        - Sertakan 5-7 butir pernyataan reflektif yang relevan dengan tujuan pembelajaran bab ini (contoh: "Saya dapat menjelaskan konsep utama bab ini dengan bahasa sendiri.").';
        $lines[] = '        - Sertakan pertanyaan refleksi terbuka: "Apa hal paling menarik yang kamu pelajari pada bab ini?", "Bagian mana yang masih sulit kamu pahami?", "Bagaimana materi ini bermanfaat dalam kehidupanmu?".';
        $lines[] = '     2. REFLEKSI GURU';
        $lines[] = '        - Pemetaan Kemampuan Murid (WAJIB tabel NYATA): tulis header "No | Nama Murid | Belum Berkembang | Mulai Berkembang | Berkembang Sesuai Harapan | Sangat Berkembang" lalu LANGSUNG 2-3 baris nama murid (contoh: "1 | Ahmad |  | [ ] | [ ] | [ ]"). DILARANG menulis kata "Tabel:" saja tanpa baris data.';
        $lines[] = '        - Refleksi Strategi Pembelajaran (WAJIB tabel NYATA): tulis header "No | Pendekatan/Strategi Mengajar | Sudah Saya Lakukan | Sudah Dilakukan Tetapi Belum Efektif | Masih Perlu Ditingkatkan" lalu LANGSUNG 4-6 baris strategi pada baris terpisah, bukan teks instruksi "Tabel:".';
        $lines[] = '        - Sertakan 6-8 butir pernyataan evaluasi diri guru (kesiapan media/alat peraga, keterlibatan aktif murid, kejelasan instruksi, pengelolaan diferensiasi, pengelolaan waktu, dan penilaian).';
        $lines[] = '        - Rencana Tindak Lanjut: uraikan perbaikan konkret yang akan dilakukan guru pada pembelajaran berikutnya.';
        $lines[] = '  ====================================================================';
        $lines[] = '  (LALU LANGSUNG LANJUTKAN MENULIS BAB BERIKUTNYA DENGAN STRUKTUR LENGKAP YANG SAMA, SAMPAI SELURUH BAB PADA SEMESTER TERPILIH SELESAI TUNTAS!)';
        $lines[] = '';
        $lines[] = '  BAGIAN PENGESAHAN DOKUMEN:';
        $lines[] = '  Mengetahui,                                 ' . trim(($ident_tempat !== '' ? $ident_tempat . ', ' : '') . $ident_tanggal);
        $lines[] = '  Kepala Sekolah                              Guru Mata Pelajaran';
        $lines[] = '  ( ' . $ident_kepala . ' )            ( ' . $ident_guru . ' )';
        $lines[] = '  NIP. ' . $ident_nip_kepala . '       NIP/NUPTK. ' . $ident_nip;
        $lines[] = '- Silabus: tulis tabel identitas, KI/KD atau CP, materi pokok, kegiatan pembelajaran, indikator, penilaian, alokasi waktu, sumber belajar.';
        $lines[] = '- Program Tahunan (Prota): tulis tabel semester, bab/topik, alokasi JP per semester sesuai kalender pendidikan.';
        $lines[] = '- Program Semester (Promes): tulis tabel minggu efektif, bab/topik, JP, keterangan per bulan.';
        $lines[] = '- Kriteria Ketercapaian (KKTP): tulis tabel tujuan/indikator, rentang nilai, kriteria ketuntasan, dan tindak lanjut.';
        $lines[] = '- LKPD (Lembar Kerja Peserta Didik): tulis identitas kelompok/nama siswa, capaian & tujuan pembelajaran, petunjuk pengerjaan, stimulus materi/kasus kontekstual, langkah kegiatan bertahap, tabel pengamatan/pengisian data peserta didik, pertanyaan diskusi analitis, dan lembar kesimpulan/refleksi.';
        $lines[] = '- PPT (Slide Show) Materi Pembelajaran: susun naskah presentasi slide demi slide secara lengkap dan menarik (Slide 1: Judul & Identitas, Slide 2: Tujuan Pembelajaran & Apersepsi, Slide 3-7: Materi Pokok & Visualisasi [GAMBAR: ...], Slide 8: Aktivitas/Diskusi Interaktif Siswa, Slide 9: Rangkuman & Refleksi, Slide 10: Penugasan & Penutup); sertakan poin-poin teks tampilan slide dan narasi catatan pembicara (speaker notes) untuk guru.';
        $lines[] = '- Materi Kokurikuler: tulis modul/panduan kegiatan kokurikuler lengkap (tema projek/kokurikuler, alokasi JP/waktu, dimensi profil Pancasila & PPRA, tujuan projek, latar belakang & stimulus kontekstual, alur tahapan aktivitas kokurikuler (tahap pengenalan, kontekstualisasi, aksi nyata, refleksi & tindak lanjut), tabel rubrik penilaian observasi kokurikuler, dan panduan aksi peserta didik).';
        $lines[] = '- Lainnya: susun dokumen pembelajaran yang rapi sesuai topik (judul, tujuan, uraian materi, penutup).';
        $lines[] = 'PEDOMAN MUTLAK & DISIPLIN TINGGI VISUALISASI GAMBAR [GAMBAR: ...]:';
        $lines[] = '1. RELEVANSI TOTAL DENGAN TEMA & SUBJEK: Setiap blok [GAMBAR: ...] WAJIB 100% fokus pada konsep materi pokok yang sedang dipelajari. DILARANG KERAS membuat deskripsi gambar yang tidak sesuai tema atau menyimpang ke hal-hal umum.';
        $lines[] = '2. KESESUAIAN JENJANG & SUBJEK DIDIK (SANGAT PENTING):';
        $lines[] = '   - Bila konteks materi/kegiatan adalah madrasah/sekolah (RA, MI/SD, MTs, MA): Subjek yang digambarkan WAJIB adalah PESERTA DIDIK / MURID MADRASAH (anak-anak usia sekolah berseragam sekolah rapi di lingkungan madrasah/kelas).';
        $lines[] = '   - DILARANG KERAS mendeskripsikan warga masyarakat dewasa, orang kampung, atau petani jika konteksnya adalah kegiatan murid madrasah.';
        $lines[] = '   - WAJIB buat ilustrasi visual KONKRET yang sangat spesifik dan relevan dengan materi bab/topik yang sedang dibahas. DILARANG KERAS membuat ilustrasi generik/kosong/asal.';
        $lines[] = '   - Format wajib: [GAMBAR: Uraian deskripsi visual yang detail dan akurat sesuai materi, misal objek sejarah, diagram sains, peta, atau aktivitas belajar siswa madrasah terkait topik bab ini]';
        $lines[] = '3. MATERI SAINS / DIAGRAM / ANATOMI:';
        $lines[] = '   - Jika materi sains (anatomi tubuh manusia, organ pencernaan, pernapasan, tata surya, siklus air, tumbuhan, metamorfosis): Tuliskan istilah ilmiah dan bagian spesifiknya dengan presisi.';
        $lines[] = '   - Contoh BENAR: [GAMBAR: Diagram sistem pencernaan manusia dengan label organ mulut, kerongkongan, lambung, usus halus, usus besar, anus]';
        $lines[] = '   - DILARANG menggunakan bahasa kiasan atau umum yang ambigu.';
        $lines[] = '4. JANGAN MEMBUAT GAMBAR JIKA TIDAK DIBUTUHKAN: Hanya cantumkan blok [GAMBAR: ...] bila materi atau jenis perangkat (seperti LKPD, PPT, Modul Ajar) benar-benar memerlukan stimulus visual untuk pembelajaran siswa.';
        $lines[] = 'Jawab HANYA dengan JSON valid (tanpa markdown, tanpa penjelasan di luar JSON) memakai skema persis ini:';
        $lines[] = '{"judul":"...","cp":"...","tp":"...","materi":"...","tujuan_pembelajaran":"...","indikator":"...","deskripsi":"...","isi_dokumen":"..."}';
        $lines[] = 'Field "isi_dokumen": teks UTUH, DETAIL, dan LENGKAP dari awal Judul hingga Tanda Tangan penutup (format teks biasa dengan baris baru; bagian tabel ditulis sebagai teks berkolom memakai pemisah " | "). WAJIB diisi PENUH dan TUNTAS. Bagian H (Langkah Pembelajaran Berdiferensiasi) WAJIB menguraikan SELURUH pertemuan (Pertemuan 1, Pertemuan 2, Pertemuan 3, Pertemuan 4, dst.) tanpa ada yang dilewati satupun, dan WAJIB ditulis sebagai tabel berkolom: "Tahap Kegiatan | Alokasi Waktu | Uraian Kegiatan Pembelajaran | Diferensiasi". Bagian I (Asesmen), J (Remedial & Pengayaan), dan K (Refleksi) WAJIB diuraikan RINCI dan DETAIL, bukan hanya 1 baris ringkas. Pada bagian I (Tes Tertulis), WAJIB menulis NASKAH SOAL LENGKAP (bukan kisi-kisi/tabel ringkas); setiap soal Pilihan Ganda WAJIB disertai pilihan jawaban A., B., C., D. dan setiap Pilihan Ganda Kompleks WAJIB disertai pilihan A., B., C., D. â€” DILARANG hanya menulis pertanyaan dan kunci tanpa pilihan jawaban. DILARANG KERAS berhenti di tengah jalan atau hanya membuat pertemuan 1! Field "deskripsi": ringkasan 1-2 kalimat isi dokumen.';
        return implode("\n", $lines);
    }
}

if (!function_exists('ai_chapter_scope_label')) {
    // Label cakupan bab untuk Modul Ajar / RPP.
    function ai_chapter_scope_label(array $in): string {
        $sem = trim((string)($in['semester'] ?? ''));
        if ($sem === 'Semester 1') return 'Semester 1 (Ganjil)';
        if ($sem === 'Semester 2') return 'Semester 2 (Genap)';
        return 'Semester 1 & Semester 2 (1 Tahun Ajaran Penuh)';
    }
}

if (!function_exists('ai_parse_chapter_list')) {
    // Deteksi daftar bab EKSPLISIT yang diketik guru pada kolom "Bab / Topik Tertentu".
    // Contoh yang didukung:
    //   "Bab 6 - Sunan Kalijaga, Bab 7 - Sunan Muria"
    //   "Bab 6: Sunan Kalijaga; Bab 7: Sunan Muria"
    //   "1. Sunan Kalijaga, 2. Sunan Muria, 3. Sunan Ampel"
    //   "1. Sunan Kalijaga\n2. Sunan Muria\n3. Sunan Ampel"
    // Mengembalikan [] bila bukan daftar (mis. topik tunggal biasa).
    function ai_parse_chapter_list(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return [];
        }
        $t = str_replace(["\r\n", "\r"], "\n", $text);
        $items = [];

        // Format berprefix "Bab N - Judul" atau baris yang mengandung Bab N.
        if (preg_match_all('/(?:Bab\s*(\d+)\s*[-–—:.)]?\s*([^\n,;]+)|(\d+)\s*[.)]\s*([^\n,;]+))/iu', $t, $m, PREG_SET_ORDER)) {
            foreach ($m as $row) {
                $num = !empty($row[1]) ? (int)$row[1] : (!empty($row[3]) ? (int)$row[3] : 0);
                $title = trim(preg_replace('/\s+/u', ' ', (string)(!empty($row[2]) ? $row[2] : $row[4])));
                $title = trim($title, " \t-–—:.");
                if ($title !== '' && mb_strlen($title) > 2) {
                    // Abaikan jika judulnya hanya berupa sub-butir A/B/C
                    if (preg_match('/^[A-Z]\.\s*$/u', $title)) continue;
                    $items[] = ['no' => $num, 'judul' => $title];
                }
            }
        }

        // Format bernomor "1. Judul, 2. Judul" atau "1) Judul" atau sub-item huruf "A. Iklan".
        if (count($items) < 2) {
            $items = [];
            $parts = preg_split('/\s*[,;\n]\s*/u', $t) ?: [];
            foreach ($parts as $p) {
                $p_trimmed = trim($p);
                if (preg_match('/^(?:\bBab\s*(\d+)|\b(\d+)\s*[.)]|[A-Z]\s*[.)])\s*(.+)$/u', $p_trimmed, $mm)) {
                    $chapter_no = !empty($mm[1]) ? (int)$mm[1] : (!empty($mm[2]) ? (int)$mm[2] : 0);
                    $judul = trim(preg_replace('/\s+/u', ' ', (string)end($mm)));
                    $judul = trim($judul, " \t-–—:.");
                    if ($judul !== '' && mb_strlen($judul) > 2) {
                        // Jika ada nomor bab eksplisit (misal Bab 6), pakai itu; jika sub-item huruf (A. Iklan), kita lewati atau kelompokkan jika perlu, tapi fokus pada Bab utama.
                        $items[] = ['no' => $chapter_no, 'judul' => $judul];
                    }
                }
            }
        }

        if (count($items) < 2) {
            return [];
        }

        // Pertahankan nomor bab asli bila ada (mis. "Bab 6" tetap 6);
        // bila hanya nomor urut daftar, tetap dipakai. Buang duplikat judul.
        $out = [];
        $seen = [];
        foreach ($items as $it) {
            $key = mb_strtolower(trim((string)$it['judul']));
            if ($key === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $no = (int)($it['no'] ?? 0);
            $out[] = ['no' => $no > 0 ? $no : count($out) + 1, 'judul' => $it['judul']];
        }

        return count($out) >= 2 ? $out : [];
    }
}

if (!function_exists('ai_build_chapter_list_prompt')) {
    // Prompt tahap 1 (chunked generation): minta AI mendaftar SEMUA bab pada cakupan semester.
    // Output JSON: {"judul":"...","chapters":[{"no":1,"judul":"...","cp":"...","jp":12,"pertemuan":4}]}
    function ai_build_chapter_list_prompt(array $in): string {
        $scope = ai_chapter_scope_label($in);
        $is_pai_madrasah_l = ai_mapel_is_pai_madrasah(trim((string)($in['mapel'] ?? '')));
        $acuan_cp_l = $is_pai_madrasah_l
            ? 'Capaian Pembelajaran (CP) resmi SK Dirjen Pendis Nomor 9941 Tahun 2025 (PAI & Bahasa Arab pada Madrasah)'
            : 'Capaian Pembelajaran (CP) resmi Kepka BSKAP No. 046/H/KR/2025';
        $lines = [];
        $lines[] = 'Anda adalah penyusun kurikulum profesional madrasah/sekolah Indonesia.';
        $lines[] = 'Tugas Anda HANYA mendata SELURUH bab/topik materi (bukan membuat dokumennya) untuk:';
        $lines[] = '- Mata pelajaran: ' . trim((string)($in['mapel'] ?? '-'));
        $lines[] = '- Kelas: ' . trim((string)($in['kelas'] ?? '-'));
        $lines[] = '- Cakupan: ' . $scope;
        $lines[] = '- Kurikulum: ' . $acuan_cp_l;
        $jenjang_info_l = ai_jenjang_from_madrasah((string)($in['madrasah'] ?? ''), (string)($in['kelas'] ?? ''));
        if (($jenjang_info_l['kode'] ?? '') !== '') {
            $lines[] = '- Jenjang sekolah (dari nama sekolah): ' . $jenjang_info_l['label'] . ' (' . $jenjang_info_l['rentang'] . ', ' . $jenjang_info_l['fase'] . '). WAJIB sesuaikan daftar bab dengan jenjang ini.';
        }
        $materi_acuan = trim((string)($in['materi'] ?? ''));
        if ($materi_acuan !== '') {
            $lines[] = '';
            $lines[] = 'ACUAN MATERI/BAB DARI GURU (WAJIB DIBACA SELURUHNYA, DILARANG DILEWATI):';
            $lines[] = $materi_acuan;
            $lines[] = 'INSTRUKSI ACUAN: daftar bab WAJIB diambil/diturunkan dari acuan materi di atas. Jangan mengganti dengan bab lain. Acuan ini dianggap materi ' . $scope . '; jangan memindahkannya ke semester lain.';
        }
        if (trim((string)($in['instruksi_tambahan'] ?? '')) !== '') {
            $lines[] = '- Instruksi Tambahan Khusus (WAJIB DIPATUHI): ' . trim((string)$in['instruksi_tambahan']);
        }
        $curriculum_info = ai_curriculum_knowledge($in);
        $lines = array_merge($lines, $curriculum_info);
        $lines[] = 'ATURAN AKURASI (WAJIB):';
        $lines[] = '1. ' . ($is_pai_madrasah_l ? 'CP SK Dirjen Pendis 9941/2025' : 'CP BSKAP 046/H/KR/2025') . ' adalah acuan kompetensi, BUKAN daftar nama bab. Nama bab/topik harus selaras dengan buku teks resmi Kurikulum Merdeka/Kemendikdasmen (atau Kemenag untuk PAI/madrasah) yang berlaku untuk mapel/kelas tersebut. JANGAN mengarang judul bab.';
        $lines[] = '2. Daftarkan SEMUA bab secara berurutan dan konsisten. Untuk input yang sama, daftar bab harus sama.';
        $lines[] = '3. SEMESTER TERPILIH = ' . $scope . '. Daftar bab WAJIB hanya bab pada semester ini (umumnya 4-6 bab). DILARANG KERAS memasukkan bab/materi semester lain. Bila guru memilih Semester 2, bab pertama daftar adalah bab pertama Semester 2 (bukan Bab 1 buku) dan DILARANG mengulang bab Semester 1 (Ganjil).';
        $lines[] = '4. Jika guru memberikan materi/bab acuan, gunakan PERSIS acuan itu sebagai daftar bab (nomor, urutan, dan nama bab). Jangan menambah/mengganti dengan bab lain.';
        $lines[] = '5. Setiap bab memuat: nomor urut, judul bab konkret (sesuai buku teks resmi/acuan guru), ringkasan CP elemen ' . ($is_pai_madrasah_l ? 'SK Dirjen Pendis 9941/2025' : 'BSKAP 046/2025') . ' yang relevan dengan JUDUL BAB ITU, perkiraan JP, dan jumlah pertemuan.';
        $lines[] = '6. Jangan mencampur materi semester lain ke semester yang dipilih. Jangan memindahkan materi yang guru berikan ke semester lain.';
        $lines[] = 'Jawab HANYA JSON valid tanpa markdown memakai skema persis:';
        $lines[] = '{"judul":"Daftar Bab ' . trim((string)($in['mapel'] ?? '')) . ' ' . trim((string)($in['kelas'] ?? '')) . '","chapters":[{"no":1,"judul":"Judul Bab 1","cp":"ringkasan CP elemen bab 1","jp":12,"pertemuan":4},{"no":2,"judul":"Judul Bab 2","cp":"ringkasan CP elemen bab 2","jp":10,"pertemuan":3}]}';
        return implode("\n", $lines);
    }
}

if (!function_exists('ai_build_single_chapter_prompt')) {
    // Prompt tahap 2 (chunked generation): minta AI menulis 1 BAB secara LENGKAP & RINCI (A-K).
    // Dipanggil sekali per bab sehingga detail setiap bab konsisten (tidak mengecil di bab akhir).
    function ai_build_single_chapter_prompt(array $in, array $chapter, string $scope_label): string {
        $mapel = trim((string)($in['mapel'] ?? ''));
        $kelas = trim((string)($in['kelas'] ?? ''));
        $ta = trim((string)($in['tahun_ajaran'] ?? '2025/2026'));
        $is_pai_madrasah_p = ai_mapel_is_pai_madrasah($mapel);
        $no = (int)($chapter['no'] ?? 0);
        $judul_bab = trim((string)($chapter['judul'] ?? ''));
        $cp_bab = trim((string)($chapter['cp'] ?? ''));
        $jp = (int)($chapter['jp'] ?? 12);
        $pertemuan = (int)($chapter['pertemuan'] ?? 4);
        if ($jp <= 0) $jp = 12;
        if ($pertemuan <= 0) $pertemuan = 4;

        $jenis_p = trim((string)($in['jenis_perangkat'] ?? 'Modul Ajar'));
        $label_p = (stripos($jenis_p, 'rpp') !== false) ? 'RPP' : 'MODUL AJAR';

        // Identitas resmi dari data login guru + profil madrasah (bukan dummy).
        $id_madrasah = trim((string)($in['madrasah'] ?? ''));
        if ($id_madrasah === '') $id_madrasah = '[Nama Sekolah / Madrasah]';
        $id_guru = trim((string)($in['guru'] ?? ''));
        if ($id_guru === '') $id_guru = '[Nama Guru]';
        $id_nip = trim((string)($in['nip_guru'] ?? ''));
        if ($id_nip === '') $id_nip = '................................................';

        $lines = [];
        $lines[] = 'Anda adalah penyusun perangkat pembelajaran profesional madrasah/sekolah Indonesia.';
        $lines[] = 'Tugas Anda: menulis SATU BAB ' . $jenis_p . ' secara SANGAT LENGKAP, RINCI, dan DETAIL (setara dokumen cetak resmi).';
        $lines[] = 'CATATAN KONSEP: Modul Ajar dan RPP memakai struktur serta kedalaman isi yang SAMA (bagian A-K). Perbedaan hanya pada nama dokumen, sehingga seluruh bagian di bawah ini wajib diikuti untuk keduanya.';
        $lines[] = 'IDENTITAS RESMI (WAJIB DIPAKAI PERSIS, DILARANG DIGANTI ATAU DIBUAT DUMMY):';
        $lines[] = '- Nama madrasah/sekolah: ' . $id_madrasah;
        $lines[] = '- Nama penyusun (guru): ' . $id_guru;
        $lines[] = '- NIP/NUPTK penyusun: ' . $id_nip;
        $lines[] = 'KONTEKS:';
        $lines[] = '- Mata pelajaran: ' . $mapel;
        $lines[] = '- Kelas / Fase: ' . $kelas;
        $jenjang_info_c = ai_jenjang_from_madrasah($id_madrasah, $kelas);
        if (($jenjang_info_c['kode'] ?? '') !== '') {
            $lines[] = '- Jenjang sekolah (dari nama sekolah): ' . $jenjang_info_c['label'] . ' (' . $jenjang_info_c['rentang'] . ', ' . $jenjang_info_c['fase'] . '). WAJIB sesuaikan seluruh isi bab dengan jenjang ini.';
        }
        $lines[] = '- Semester: ' . $scope_label;
        $lines[] = '- Tahun Pelajaran: ' . $ta;
        $lines[] = '- Bab: Bab ' . $no . ' â€” ' . $judul_bab;
        $lines[] = '- Ringkasan CP elemen: ' . $cp_bab;
        $lines[] = '- CP WAJIB SPESIFIK BAB INI: pilih butir CP resmi yang benar-benar relevan dengan "' . $judul_bab . '". Bila teks CP resmi memuat beberapa sub-butir/elemen, kutip HANYA sub-butir yang membahas topik bab ini. DILARANG menyalin butir CP milik bab lain atau CP umum yang tidak membahas topik ini.';
        $lines[] = '- Alokasi: ' . $jp . ' JP (' . $pertemuan . ' kali pertemuan)';
        $lines[] = '- SEMESTER MUTLAK: seluruh isi bab ini harus materi ' . $scope_label . '. DILARANG memasukkan/menukar materi semester lain.';
        $materi_acuan = trim((string)($in['materi'] ?? ''));
        if ($materi_acuan !== '') {
            // Fokuskan acuan ke bab ini agar tidak kebanjiran materi bab lain.
            $kw_raw = $judul_bab . ' ' . trim((string)($in['topik'] ?? '')) . ' ' . trim((string)($in['sub_topik'] ?? ''));
            $kw = preg_split('/\s+/', mb_strtolower($kw_raw)) ?: [];
            $kw = array_values(array_filter($kw, static function ($w) { return mb_strlen((string)$w) >= 4; }));
            $materi_bab = function_exists('ai_materi_potong_relevan')
                ? ai_materi_potong_relevan($materi_acuan, $kw, 9000)
                : $materi_acuan;
            $lines[] = '';
            $lines[] = 'ACUAN MATERI DARI GURU (WAJIB DIBACA SELURUHNYA, DILARANG DILEWATI):';
            $lines[] = $materi_bab;
            $lines[] = 'INSTRUKSI ACUAN: pakai acuan materi di atas sebagai sumber utama isi bab ini (materi pokok, langkah pembelajaran, asesmen, remedial, refleksi). Jangan melebar ke materi lain di luar acuan. Acuan ini adalah materi ' . $scope_label . '.';
        }
        if (trim((string)($in['instruksi_tambahan'] ?? '')) !== '') {
            $lines[] = '- Instruksi Tambahan Khusus (WAJIB DIPATUHI): ' . trim((string)$in['instruksi_tambahan']);
        }
        $curriculum_info = ai_curriculum_knowledge($in);
        $lines = array_merge($lines, $curriculum_info);
        $lines[] = '';
        $lines[] = 'DASAR KURIKULUM & AKURASI:';
        if ($is_pai_madrasah_p) {
            $lines[] = '- Acuan kompetensi CP WAJIB: SK Dirjen Pendis Nomor 9941 Tahun 2025 tentang CP PAI dan Bahasa Arab pada Madrasah (bukan CP BSKAP 046). Pakai rumusan CP per mapel+fase yang disuntikkan di atas, dan pilih sub-butir yang relevan dengan bab ini.';
        } else {
            $lines[] = '- Acuan kompetensi: CP BSKAP Nomor 046/H/KR/2025 (ditetapkan 16 Juli 2025). BSKAP 046/2025 menetapkan CP, bukan nama bab per semester.';
        }
        $lines[] = '- Nama bab/topik harus selaras dengan buku teks resmi Kurikulum Merdeka/Kemendikdasmen (atau Kemenag untuk PAI/madrasah) yang berlaku. Jangan mengarang judul bab.';
        $lines[] = '- DILARANG memakai CP lama (SK BSKAP 032/2024, 033/2022) atau KI/KD Kurikulum 2013.';
        $lines[] = '- Gunakan istilah resmi "Murid".';
        $lines[] = '- Isi harus faktual untuk mengajar siswa. Jangan mengisi materi ngawur/di luar acuan.';
        $lines[] = '- Integrasikan 8 Dimensi Profil Lulusan (Permendikdasmen 10/2025).';
        $lines[] = '';
        $lines[] = 'STRUKTUR WAJIB (tulis berurutan, jangan diringkas, jangan digabung):';
        $lines[] = $label_p . ' BAB ' . $no . ': ' . $judul_bab;
        $lines[] = 'A. IDENTITAS MODUL';
        $lines[] = '     - Nama Sekolah / Madrasah: ' . $id_madrasah;
        $lines[] = '     - Nama Penyusun: ' . $id_guru;
        $lines[] = '     - NIP/NUPTK: ' . $id_nip;
        $lines[] = '     - Mata Pelajaran, Kelas/Fase/Semester, Alokasi Waktu (' . $jp . ' JP / ' . $pertemuan . ' pertemuan), Tahun Pelajaran. Tulis persis sesuai konteks di atas.';
        $lines[] = 'B. IDENTIFIKASI KESIAPAN PESERTA DIDIK';
        $lines[] = '     - Pengetahuan Awal, Minat, Latar Belakang, serta Kebutuhan Belajar (Visual, Auditori, Kinestetik) â€” uraikan masing-masing 1-2 kalimat.';
        $lines[] = 'C. KARAKTERISTIK MATERI PELAJARAN';
        $lines[] = '     - Jenis Pengetahuan (Konseptual & Prosedural), Relevansi Kehidupan Nyata, Tingkat Kesulitan, Struktur Materi, Integrasi Nilai & Karakter.';
        $lines[] = 'D. DIMENSI PROFIL LULUSAN';
        $lines[] = '     - Uraikan 8 dimensi satu per satu dengan implementasi konkret pada bab ini (Keimanan & Ketakwaan, Kewargaan, Penalaran Kritis, Kreativitas, Kolaborasi, Kemandirian, Kesehatan, Komunikasi).';
        $lines[] = 'E. SARANA DAN PRASARANA (Materi ajar, Alat dan bahan)';
        $lines[] = '     - Materi Pokok: 1. ... 2. ... 3. ...';
        $lines[] = '     - Alat dan bahan: 1. ... 2. ...';
        $lines[] = '     - Media Pembelajaran: 1. Buku Siswa 2. ... 3. ...';
        $lines[] = '     - Sumber Belajar: 1. Buku Guru 2. ... 3. ...';
        $lines[] = 'F. DESAIN PEMBELAJARAN BAB';
        $lines[] = $is_pai_madrasah_p
            ? '     - Capaian Pembelajaran (CP) per elemen sesuai SK Dirjen Pendis 9941/2025 (PAI & Bahasa Arab).'
            : '     - Capaian Pembelajaran (CP) BSKAP 046/2025 per elemen.';
        $lines[] = '     - Lintas Disiplin Ilmu (2-3 mapel lain).';
        $lines[] = '     - Tujuan Pembelajaran dirinci untuk ' . $pertemuan . ' pertemuan (Pertemuan 1 .. ' . $pertemuan . ', masing-masing 1 kalimat operasional).';
        $lines[] = '     - Indikator Ketercapaian TP & Topik Kontekstual.';
        $lines[] = '     - Pemahaman Bermakna & Pertanyaan Pemantik (Mindful, Meaningful, Joyful).';
        $lines[] = 'G. MODEL PEMBELAJARAN';
        $lines[] = '     - Model & Pendekatan: Deep Learning (Mindful, Meaningful, Joyful) + model (PBL/PjBL/Kooperatif, sebutkan per pertemuan).';
        $lines[] = '     - 1. Metode: a. ... b. ... c. ...';
        $lines[] = '     - 2. Teknik: a. ... b. ... c. ...';
        $lines[] = '     - 3. Strategi Pembelajaran Berdiferensiasi (Konten, Proses, Produk).';
        $lines[] = 'H. LANGKAH-LANGKAH PEMBELAJARAN BERDIFERENSIASI (WAJIB BERBENTUK TABEL)';
        $lines[] = '     WAJIB tulis LENGKAP untuk SELURUH ' . $pertemuan . ' pertemuan (Pertemuan 1 s.d. Pertemuan ' . $pertemuan . '). Setiap pertemuan memuat:';
        $lines[] = '     - Baris judul: PERTEMUAN [n] ([..] JP / [..] MENIT) - Topik: [Topik Pertemuan].';
        $lines[] = '     - Tepat di bawah judul, TABEL dengan pemisah kolom " | " dan kolom persis (urutan WAJIB):';
        $lines[] = '       No | Pertemuan | Tahap Kegiatan | Uraian Kegiatan Pembelajaran | Diferensiasi | Alokasi Waktu';
        $lines[] = '       Kolom "No" di paling awal dan kolom "Alokasi Waktu" di PALING AKHIR (mis. 1 | Pertemuan 1 | Pendahuluan | ... | ... | 10 menit).';
        $lines[] = '     - Isi tepat 3 baris: Pendahuluan (pembukaan, apersepsi Joyful, motivasi Meaningful, penyampaian tujuan), Inti (Aktivitas 1 Mindful, Aktivitas 2 Meaningful, Aktivitas 3 Joyful), Penutup (refleksi Mindful, rangkuman, tindak lanjut, doa & salam).';
        $lines[] = '     - Kolom Diferensiasi berisi panduan konkret untuk murid cepat, murid sedang, dan murid yang perlu bimbingan.';
        $lines[] = '     DILARANG menyingkat dengan "idem", "sama seperti pertemuan sebelumnya", berhenti di pertemuan 1, atau menulis langkah sebagai paragraf panjang tanpa tabel.';
        $lines[] = 'I. ASESMEN PEMBELAJARAN BAB (WAJIB RINCI DAN DETAIL â€” DILARANG HANYA 1 BARIS!)';
        $lines[] = '     Tulis ketiga jenis asesmen berikut dengan uraian lengkap sesuai materi bab ini:';
        $lines[] = '     1. ASESMEN DIAGNOSTIK';
        $lines[] = '        - Tanya Jawab: tuliskan 3-5 pertanyaan lisan KONKRET yang benar-benar mengukur pengetahuan awal murid pada bab ini (bukan kalimat umum).';
        $lines[] = '        - Kuis/Aktivitas Singkat: tuliskan nama dan mekanisme permainan/aktivitas pembuka untuk memetakan kesiapan serta minat murid.';
        $lines[] = '        - Tindak Lanjut Diagnostik: uraikan bagaimana hasil diagnostik dipakai untuk mengelompokkan murid (siap / perlu bimbingan) dan menyiapkan diferensiasi.';
        $lines[] = '     2. ASESMEN FORMATIF (SELAMA PROSES PEMBELAJARAN)';
        $lines[] = '        - Tanya Jawab Lisan: tuliskan 2-4 contoh pertanyaan pemahaman konsep pada bab ini.';
        $lines[] = '        - Observasi Diskusi Kelompok: sebutkan aspek yang diamati (partisipasi aktif, kemampuan berpendapat, kerja sama, sikap santun).';
        $lines[] = '        - Latihan Soal / LKPD: tuliskan 3-5 butir latihan konkret sesuai materi bab ini beserta kunci/pedoman penskoran.';
        $lines[] = '        - Observasi Performa: sebutkan aspek yang diamati (fokus menyimak, keaktifan tanya jawab, antusiasme praktik/bermain peran).';
        $lines[] = '        - Rubrik Penilaian Formatif: tulis TABEL rubrik dengan kolom: No | Aspek/Kriteria | Belum Berkembang (1) | Mulai Berkembang (2) | Berkembang Sesuai Harapan (3) | Sangat Berkembang (4). Isi minimal 3 baris kriteria.';
        $lines[] = '     3. ASESMEN SUMATIF (AKHIR BAB)';
        $lines[] = '        - Produk / Proyek: tuliskan nama tugas produk/karya akhir bab ini beserta aspek penilaiannya (isi, struktur, kerapian, kreativitas).';
        $lines[] = '        - Praktik / Kinerja: tuliskan bentuk unjuk kerja/presentasi beserta aspek penilaiannya.';
        $lines[] = '        - Tes Tertulis: tuliskan NASKAH SOAL LENGKAP (BUKAN hanya kisi-kisi/tabel ringkas) 5 soal Pilihan Ganda + 2 soal Pilihan Ganda Kompleks + 2 soal Isian Singkat + 3 soal Uraian KONKRET sesuai materi bab ini beserta kunci jawaban dan bobot skor. WAJIB: setiap soal Pilihan Ganda ditulis LENGKAP dengan pilihan jawaban A., B., C., D. (4 opsi nyata) lalu kunci 1 huruf; setiap soal Pilihan Ganda Kompleks ditulis LENGKAP dengan pilihan A., B., C., D. lalu kunci 2 huruf (mis. A,C); soal Isian Singkat berupa kalimat rumpang bertitik-titik + kunci kata; soal Uraian dengan kunci model lengkap. DILARANG KERAS menulis soal PG/PGK hanya berisi pertanyaan dan kunci TANPA pilihan jawaban.';
        $lines[] = 'J. KEGIATAN REMEDIAL DAN PENGAYAAN (WAJIB RINCI DAN DETAIL â€” DILARANG HANYA 1 BARIS!)';
        $lines[] = '     1. KEGIATAN REMEDIAL (MURID YANG BELUM MENCAPAI TUJUAN PEMBELAJARAN)';
        $lines[] = '        - Identifikasi Murid: murid yang belum mencapai KKTP pada asesmen formatif/sumatif bab ini.';
        $lines[] = '        - Bentuk Kegiatan: (a) pengulangan materi esensial secara individual/kelompok kecil; (b) bimbingan bertahap (scaffolding) sesuai kesulitan murid; (c) tugas individual tambahan yang bersifat memperbaiki pemahaman; (d) pendampingan tutor sebaya dari murid yang sudah tuntas.';
        $lines[] = '        - Waktu Pelaksanaan: di luar jam KBM utama atau pada kegiatan pendampingan khusus.';
        $lines[] = '        - Kriteria Keberhasilan: murid menunjukkan capaian minimal sesuai indikator ketercapaian tujuan pembelajaran bab ini.';
        $lines[] = '        - Tabel Program Remedial (WAJIB tabel NYATA, bukan teks "Tabel: ..."): tulis baris header "No | Nama Murid | Indikator Belum Tuntas | Bentuk Kegiatan Remedial | Hasil" lalu LANGSUNG 2-3 baris data pada baris terpisah (contoh: "1 | Ahmad | Menjelaskan konsep ... | Bimbingan terbimbing | Tuntas (78)"). DILARANG menulis kata "Tabel:" saja tanpa baris data.';
        $lines[] = '     2. KEGIATAN PENGAYAAN (MURID YANG TELAH MENCAPAI/MELEBIHI TUJUAN PEMBELAJARAN)';
        $lines[] = '        - Identifikasi Murid: murid dengan daya tangkap cepat dan hasil belajar di atas capaian teman sekelas.';
        $lines[] = '        - Bentuk Kegiatan: (a) proyek tambahan yang lebih menantang; (b) eksplorasi soal HOTS; (c) menjadi tutor sebaya; (d) literasi lanjutan dengan sumber bacaan lebih luas.';
        $lines[] = '        - Waktu Pelaksanaan: menyatu dalam pembelajaran atau penugasan mandiri terstruktur.';
        $lines[] = '        - Kriteria Keberhasilan: murid menghasilkan karya/analisis mendalam melebihi capaian standar minimum.';
        $lines[] = '        - Tabel Program Pengayaan (WAJIB tabel NYATA, bukan teks "Tabel: ..."): tulis baris header "No | Nama Murid | Bentuk Pengayaan | Target Capaian | Hasil" lalu LANGSUNG 2-3 baris data pada baris terpisah (contoh: "1 | Siti | Proyek poster kampanye | Menganalisis kasus baru | Sangat baik"). DILARANG menulis kata "Tabel:" saja tanpa baris data.';
        $lines[] = 'K. REFLEKSI PESERTA DIDIK DAN GURU (WAJIB RINCI DAN DETAIL â€” DILARANG HANYA 1 BARIS!)';
        $lines[] = '     1. REFLEKSI PESERTA DIDIK';
        $lines[] = '        - Tabel refleksi murid (WAJIB tabel NYATA): tulis header "No | Pernyataan Refleksi Bab Ini | Sudah Dapat | Masih Perlu Belajar Lagi" lalu LANGSUNG 5-7 baris pernyataan pada baris terpisah (contoh: "1 | Saya dapat menjelaskan konsep utama | [ ] | [ ]"). DILARANG menulis kata "Tabel:" saja tanpa baris data.';
        $lines[] = '        - Isi 5-7 butir pernyataan reflektif yang spesifik relevan dengan tujuan pembelajaran bab ini (contoh format: "Saya dapat menjelaskan ... dengan bahasa sendiri.").';
        $lines[] = '        - Sertakan 3 pertanyaan refleksi terbuka: hal paling menarik yang dipelajari, bagian yang masih sulit, dan manfaat materi bagi kehidupan murid.';
        $lines[] = '     2. REFLEKSI GURU';
        $lines[] = '        - Pemetaan Kemampuan Murid (WAJIB tabel NYATA): tulis header "No | Nama Murid | Belum Berkembang | Mulai Berkembang | Berkembang Sesuai Harapan | Sangat Berkembang" lalu LANGSUNG 2-3 baris nama murid, bukan teks instruksi "Tabel:".';
        $lines[] = '        - Refleksi Strategi Pembelajaran (WAJIB tabel NYATA): tulis header "No | Pendekatan/Strategi Mengajar | Sudah Saya Lakukan | Sudah Dilakukan Tetapi Belum Efektif | Masih Perlu Ditingkatkan" lalu LANGSUNG 4-6 baris strategi pada baris terpisah, bukan teks instruksi "Tabel:".';
        $lines[] = '        - Sertakan 6-8 butir pernyataan evaluasi diri guru (kesiapan media/alat peraga, keterlibatan aktif murid, kejelasan instruksi, pengelolaan diferensiasi, pengelolaan waktu, dan penilaian).';
        $lines[] = '        - Rencana Tindak Lanjut: uraikan perbaikan konkret yang akan dilakukan guru pada pembelajaran berikutnya.';
        $lines[] = '';
        $lines[] = 'PEDOMAN GAMBAR [GAMBAR: ...]: hanya cantumkan bila perlu; subjek murid madrasah berseragam; istilah ilmiah presisi untuk sains.';
        $lines[] = 'PANJANG MINIMUM: dokumen bab ini WAJIB panjang dan rinci (minimal 150 baris teks). Bagian I (Asesmen), J (Remedial & Pengayaan), dan K (Refleksi) masing-masing WAJIB minimal 10 baris dengan tabel lengkap â€” DILARANG meringkas menjadi 2-3 baris.';
        $lines[] = 'Jawab HANYA JSON valid tanpa markdown:';
        $lines[] = '{"judul":"' . ($label_p === 'RPP' ? 'RPP' : 'Modul Ajar') . ' Bab ' . $no . ': ' . $judul_bab . '","cp":"...","tp":"...","materi":"...","tujuan_pembelajaran":"...","indikator":"...","deskripsi":"...","isi_dokumen":"..."}';
        $lines[] = 'Field "isi_dokumen": seluruh isi bab A-K versi teks utuh (tabel ditulis memakai pemisah " | "). WAJIB lengkap dari judul bab sampai refleksi guru. Bagian I (Tes Tertulis) WAJIB berupa NASKAH SOAL LENGKAP (bukan kisi-kisi ringkas) dan WAJIB memuat pilihan jawaban A., B., C., D. untuk setiap soal Pilihan Ganda dan Pilihan Ganda Kompleks, bukan hanya kunci jawaban.';
        return implode("\n", $lines);
    }
}

if (!function_exists('ai_parse_soal_json')) {
    // Ambil blok JSON dari teks AI (tahan bungkus markdown) lalu validasi struktur minimal.
    function ai_parse_soal_json(string $text): array {
        $t = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $t, $m)) {
            $t = $m[1];
        } elseif (($p1 = strpos($t, '{')) !== false && ($p2 = strrpos($t, '}')) !== false && $p2 > $p1) {
            $t = substr($t, $p1, $p2 - $p1 + 1);
        }
        $t = preg_replace('/[\x00-\x1F\x7F]/u', '', $t);
        $data = json_decode($t, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            // Coba perbaiki koma menggantung
            $t_fix = preg_replace('/,\s*([\]}])/', '$1', $t);
            $data = json_decode($t_fix, true);
        }

        // Jika JSON terputus di tengah jalan (misal output token panjang), coba tutup kurung kurawal/siku
        if (!is_array($data)) {
            $t_closed = $t;
            $open_curly = substr_count($t_closed, '{') - substr_count($t_closed, '}');
            $open_square = substr_count($t_closed, '[') - substr_count($t_closed, ']');
            // Hapus trailing koma atau properti yang terpotong di akhir
            $t_closed = preg_replace('/,\s*"[^"]*"?\s*:\s*[^,}\]]*$/s', '', $t_closed);
            $t_closed = preg_replace('/,\s*$/', '', $t_closed);
            for ($i = 0; $i < $open_square; $i++) { $t_closed .= ']'; }
            for ($i = 0; $i < $open_curly; $i++) { $t_closed .= '}'; }
            $data = json_decode($t_closed, true);
        }

        if (!is_array($data) || empty($data['soal']) || !is_array($data['soal'])) {
            $arr_alt = json_decode($t, true);
            if (is_array($arr_alt) && array_is_list($arr_alt)) {
                $data = ['kisi_kisi' => [], 'soal' => $arr_alt];
            } else {
                $errMsg = 'Format respons dari model tidak dapat dibaca sebagai naskah soal. Hal ini biasanya terjadi jika jumlah butir terlalu banyak sehingga respons terpotong. Silakan coba kurangi jumlah soal atau klik Generate ulang.';
                return [false, $errMsg, $errMsg];
            }
        }

        // Normalisasi: bila AI membungkus butir soal ke dalam index numerik internal [0=>..., 1=>...]
        $unwrap_list = function(array $items): array {
            $out = [];
            foreach ($items as $k => $v) {
                if (!is_array($v)) continue;
                $has_numeric_sub = false;
                foreach ($v as $subk => $subv) {
                    if (is_numeric($subk) && is_array($subv) && (isset($subv['pertanyaan']) || isset($subv['indikator']) || isset($subv['bentuk']))) {
                        $out[] = $subv;
                        $has_numeric_sub = true;
                    }
                }
                if (!$has_numeric_sub) {
                    $out[] = $v;
                }
            }
            return array_values($out);
        };

        if (!empty($data['soal']) && is_array($data['soal'])) {
            $data['soal'] = $unwrap_list($data['soal']);
        }
        if (!empty($data['kisi_kisi']) && is_array($data['kisi_kisi'])) {
            $data['kisi_kisi'] = $unwrap_list($data['kisi_kisi']);
        } else {
            $data['kisi_kisi'] = [];
        }
        return [true, $data, ''];
    }
}

if (!function_exists('ai_normalize_escaped_text')) {
    // Perbaiki teks dari AI yang menulis baris baru sebagai escape literal ("\n"/"\\n").
    // Bisa terjadi hanya pada sebagian bab (campuran baris normal + escape literal),
    // sehingga diperiksa per baris. Tanpa ini satu bab menumpuk jadi satu baris dan tabel rusak.
    function ai_normalize_escaped_text(string $s): string
    {
        if ($s === '' || strpos($s, '\\') === false) {
            return $s;
        }
        $lines = preg_split('/\r\n|\r|\n/', $s);
        $changed = false;
        foreach ($lines as $i => $line) {
            if (strpos($line, '\\') === false) {
                continue;
            }
            $literal = substr_count($line, '\\n') + substr_count($line, '\\r') + substr_count($line, '\\t');
            if ($literal < 2) {
                continue;
            }
            // Lindungi contoh kode/escape pendek (mis. materi Informatika) agar tidak ikut diubah.
            if (strlen($line) < 200 && preg_match('/`|<\/?code|printf|echo|escape|\\\\n.*\\\\t|\'\\\\n\'|"\\\\n"/i', $line)) {
                continue;
            }
            $new = $line;
            for ($k = 0; $k < 4; $k++) {
                $before = $new;
                $new = str_replace(
                    ['\\\\r\\\\n', '\\\\n', '\\\\r', '\\\\t', '\\r\\n', '\\n', '\\r', '\\t'],
                    ["\n", "\n", "\n", "\t", "\n", "\n", "\n", "\t"],
                    $new
                );
                if ($new === $before) {
                    break;
                }
            }
            if ($new !== $line) {
                $lines[$i] = $new;
                $changed = true;
            }
        }
        return $changed ? implode("\n", $lines) : $s;
    }
}

if (!function_exists('ai_parse_perangkat_json')) {
    // Ambil blok JSON dokumen perangkat dari teks AI lalu validasi struktur minimal.
    function ai_parse_perangkat_json(string $text): array {
        $t = trim($text);
        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $t, $m)) {
            $t = $m[1];
        } elseif (($p1 = strpos($t, '{')) !== false && ($p2 = strrpos($t, '}')) !== false && $p2 > $p1) {
            $t = substr($t, $p1, $p2 - $p1 + 1);
        }
        $data = json_decode($t, true);
        if (!is_array($data) || trim((string)($data['judul'] ?? '')) === '') {
            // Kembalikan 2 elemen [bool, pesan] agar konsisten dengan kontrak
            // ai_generate_perangkat(). Sebelumnya 3 elemen -> pesan error hilang
            // dan endpoint hanya menampilkan "Gagal generate perangkat."
            return [false, 'Respons model bukan JSON perangkat yang valid (judul kosong). Kemungkinan jawaban terpotong karena materi terlalu panjang. Coba pilih/isi lebih sedikit bab, atau ulangi.'];
        }
        foreach (['judul', 'cp', 'tp', 'materi', 'tujuan_pembelajaran', 'indikator', 'deskripsi', 'isi_dokumen'] as $f) {
            if (!isset($data[$f]) || !is_string($data[$f])) {
                $data[$f] = trim((string)($data[$f] ?? ''));
            }
            $data[$f] = ai_normalize_escaped_text($data[$f]);
        }
        return [true, $data, ''];
    }
}

if (!function_exists('ai_builtin_diagram_svg')) {
    // Generator vektor SVG bawaan untuk materi kurikulum madrasah & sekolah (PJOK, MTK, IPA, IPS, PAI)
    // Menghasilkan diagram bersih, presisi secara proporsi, dan berlabel jelas tanpa ketergantungan web luar.
    function ai_builtin_diagram_svg(string $desc): string {
        $clean = mb_strtolower(trim($desc), 'UTF-8');
        $clean = preg_replace('/\|\s*search:.*$/i', '', $clean);

        // 1. PJOK: Lapangan Bola Voli
        if (strpos($clean, 'voli') !== false || strpos($clean, 'volleyball') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 620 380" font-family="Arial, sans-serif">'
                . '<rect width="620" height="380" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="590" height="350" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="310" y="42" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e293b">DIAGRAM LAPANGAN BOLA VOLI STANDAR FIVB</text>'
                . '<rect x="70" y="80" width="480" height="240" fill="#2563eb" stroke="#ffffff" stroke-width="4"/>'
                . '<line x1="310" y1="80" x2="310" y2="320" stroke="#ffffff" stroke-width="4"/>'
                . '<line x1="230" y1="80" x2="230" y2="320" stroke="#ffffff" stroke-width="3"/>'
                . '<line x1="390" y1="80" x2="390" y2="320" stroke="#ffffff" stroke-width="3"/>'
                . '<rect x="307" y="70" width="6" height="260" fill="#ef4444" fill-opacity="0.85"/>'
                . '<text x="310" y="65" font-size="12" font-weight="bold" text-anchor="middle" fill="#dc2626">JARING / NET</text>'
                . '<defs><marker id="arrV" markerWidth="8" markerHeight="6" refX="4" refY="3" orient="auto"><polygon points="0 0, 8 3, 0 6" fill="#0f172a"/></marker></defs>'
                . '<line x1="70" y1="345" x2="550" y2="345" stroke="#0f172a" stroke-width="1.8" marker-start="url(#arrV)" marker-end="url(#arrV)"/>'
                . '<text x="310" y="365" font-size="13" font-weight="bold" text-anchor="middle" fill="#0f172a">Panjang Total = 18 Meter</text>'
                . '<line x1="570" y1="80" x2="570" y2="320" stroke="#0f172a" stroke-width="1.8" marker-start="url(#arrV)" marker-end="url(#arrV)"/>'
                . '<text x="590" y="205" font-size="13" font-weight="bold" text-anchor="middle" fill="#0f172a" transform="rotate(90, 590, 205)">Lebar = 9 Meter</text>'
                . '<line x1="230" y1="95" x2="310" y2="95" stroke="#ffffff" stroke-width="1.5" marker-start="url(#arrV)" marker-end="url(#arrV)"/>'
                . '<text x="270" y="115" font-size="11" font-weight="bold" text-anchor="middle" fill="#ffffff">3 Meter</text>'
                . '<text x="230" y="72" font-size="11" text-anchor="middle" fill="#475569" font-weight="bold">Garis Serang</text>'
                . '<text x="390" y="72" font-size="11" text-anchor="middle" fill="#475569" font-weight="bold">Garis Serang</text>'
                . '<text x="150" y="205" font-size="12" fill="#ffffff" text-anchor="middle" font-weight="bold">Daerah Belakang</text>'
                . '<text x="270" y="205" font-size="12" fill="#ffffff" text-anchor="middle" font-weight="bold">Daerah Serang</text>'
                . '<text x="350" y="205" font-size="12" fill="#ffffff" text-anchor="middle" font-weight="bold">Daerah Serang</text>'
                . '<text x="470" y="205" font-size="12" fill="#ffffff" text-anchor="middle" font-weight="bold">Daerah Belakang</text>'
                . '</svg>';
        }

        // 2. PJOK: Lapangan Sepak Bola
        if (strpos($clean, 'sepak bola') !== false || strpos($clean, 'football') !== false || strpos($clean, 'soccer') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 620 380" font-family="Arial, sans-serif">'
                . '<rect width="620" height="380" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="590" height="350" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="310" y="42" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e293b">DIAGRAM LAPANGAN SEPAK BOLA STANDAR FIFA</text>'
                . '<rect x="60" y="70" width="500" height="260" fill="#16a34a" stroke="#ffffff" stroke-width="3"/>'
                . '<line x1="310" y1="70" x2="310" y2="330" stroke="#ffffff" stroke-width="3"/>'
                . '<circle cx="310" cy="200" r="45" fill="none" stroke="#ffffff" stroke-width="3"/>'
                . '<circle cx="310" cy="200" r="3" fill="#ffffff"/>'
                . '<rect x="60" y="125" width="75" height="150" fill="none" stroke="#ffffff" stroke-width="2.5"/>'
                . '<rect x="60" y="155" width="30" height="90" fill="none" stroke="#ffffff" stroke-width="2"/>'
                . '<rect x="485" y="125" width="75" height="150" fill="none" stroke="#ffffff" stroke-width="2.5"/>'
                . '<rect x="530" y="155" width="30" height="90" fill="none" stroke="#ffffff" stroke-width="2"/>'
                . '<defs><marker id="arrF" markerWidth="8" markerHeight="6" refX="4" refY="3" orient="auto"><polygon points="0 0, 8 3, 0 6" fill="#0f172a"/></marker></defs>'
                . '<line x1="60" y1="350" x2="560" y2="350" stroke="#0f172a" stroke-width="1.8" marker-start="url(#arrF)" marker-end="url(#arrF)"/>'
                . '<text x="310" y="368" font-size="12" font-weight="bold" text-anchor="middle" fill="#0f172a">Panjang Lapangan: 100 - 110 Meter</text>'
                . '<line x1="580" y1="70" x2="580" y2="330" stroke="#0f172a" stroke-width="1.8" marker-start="url(#arrF)" marker-end="url(#arrF)"/>'
                . '<text x="600" y="205" font-size="12" font-weight="bold" text-anchor="middle" fill="#0f172a" transform="rotate(90, 600, 205)">Lebar: 64 - 75 M</text>'
                . '</svg>';
        }

        // 3. PJOK: Lapangan Bola Basket
        if (strpos($clean, 'basket') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 620 380" font-family="Arial, sans-serif">'
                . '<rect width="620" height="380" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="590" height="350" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="310" y="42" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e293b">DIAGRAM LAPANGAN BOLA BASKET STANDAR FIBA</text>'
                . '<rect x="70" y="75" width="480" height="250" fill="#ea580c" stroke="#ffffff" stroke-width="3"/>'
                . '<line x1="310" y1="75" x2="310" y2="325" stroke="#ffffff" stroke-width="3"/>'
                . '<circle cx="310" cy="200" r="40" fill="none" stroke="#ffffff" stroke-width="3"/>'
                . '<rect x="70" y="155" width="80" height="90" fill="none" stroke="#ffffff" stroke-width="2.5"/>'
                . '<circle cx="150" cy="200" r="30" fill="none" stroke="#ffffff" stroke-width="2"/>'
                . '<rect x="470" y="155" width="80" height="90" fill="none" stroke="#ffffff" stroke-width="2.5"/>'
                . '<circle cx="470" cy="200" r="30" fill="none" stroke="#ffffff" stroke-width="2"/>'
                . '<text x="310" y="358" font-size="12" font-weight="bold" text-anchor="middle" fill="#0f172a">Panjang: 28 Meter | Lebar: 15 Meter</text>'
                . '</svg>';
        }

        // 4. PJOK: Lapangan Bulu Tangkis
        if (strpos($clean, 'bulu tangkis') !== false || strpos($clean, 'bulutangkis') !== false || strpos($clean, 'badminton') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 620 380" font-family="Arial, sans-serif">'
                . '<rect width="620" height="380" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="590" height="350" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="310" y="42" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e293b">DIAGRAM LAPANGAN BULU TANGKIS STANDAR BWF</text>'
                . '<rect x="80" y="80" width="460" height="230" fill="#059669" stroke="#ffffff" stroke-width="3"/>'
                . '<line x1="310" y1="80" x2="310" y2="310" stroke="#ef4444" stroke-width="4"/>'
                . '<line x1="250" y1="80" x2="250" y2="310" stroke="#ffffff" stroke-width="2"/>'
                . '<line x1="370" y1="80" x2="370" y2="310" stroke="#ffffff" stroke-width="2"/>'
                . '<line x1="80" y1="195" x2="250" y2="195" stroke="#ffffff" stroke-width="2"/>'
                . '<line x1="370" y1="195" x2="540" y2="195" stroke="#ffffff" stroke-width="2"/>'
                . '<text x="310" y="355" font-size="12" font-weight="bold" text-anchor="middle" fill="#0f172a">Panjang: 13,40 M | Lebar Ganda: 6,10 M | Lebar Tunggal: 5,18 M</text>'
                . '</svg>';
        }

        // 5. Matematika: Bangun Ruang Kubus
        if (strpos($clean, 'kubus') !== false || strpos($clean, 'cube') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 540 360" font-family="Arial, sans-serif">'
                . '<rect width="540" height="360" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="510" height="330" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="270" y="45" font-size="16" font-weight="bold" text-anchor="middle" fill="#1e293b">BANGUN RUANG: KUBUS</text>'
                . '<path d="M 160 140 L 320 140 L 320 300 L 160 300 Z" fill="#93c5fd" fill-opacity="0.35" stroke="#1d4ed8" stroke-width="2.5"/>'
                . '<path d="M 230 70 L 390 70 L 390 230 L 230 230 Z" fill="none" stroke="#1d4ed8" stroke-width="2.5" stroke-dasharray="6,4"/>'
                . '<line x1="160" y1="140" x2="230" y2="70" stroke="#1d4ed8" stroke-width="2.5"/>'
                . '<line x1="320" y1="140" x2="390" y2="70" stroke="#1d4ed8" stroke-width="2.5"/>'
                . '<line x1="320" y1="300" x2="390" y2="230" stroke="#1d4ed8" stroke-width="2.5"/>'
                . '<line x1="160" y1="300" x2="230" y2="230" stroke="#1d4ed8" stroke-width="2.5" stroke-dasharray="6,4"/>'
                . '<text x="240" y="325" font-size="14" font-weight="bold" text-anchor="middle" fill="#0f172a">s (sisi/rusuk)</text>'
                . '<text x="135" y="225" font-size="14" font-weight="bold" text-anchor="middle" fill="#0f172a">s</text>'
                . '<text x="375" y="180" font-size="14" font-weight="bold" text-anchor="middle" fill="#0f172a">s</text>'
                . '<text x="270" y="340" font-size="12" fill="#475569" text-anchor="middle">Volume = s Ã— s Ã— s = sÂ³ | Luas Permukaan = 6 Ã— sÂ²</text>'
                . '</svg>';
        }

        // 6. Matematika: Bangun Ruang Balok
        if (strpos($clean, 'balok') !== false || strpos($clean, 'cuboid') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 560 360" font-family="Arial, sans-serif">'
                . '<rect width="560" height="360" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="530" height="330" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="280" y="45" font-size="16" font-weight="bold" text-anchor="middle" fill="#1e293b">BANGUN RUANG: BALOK</text>'
                . '<rect x="120" y="150" width="260" height="130" fill="#a7f3d0" fill-opacity="0.4" stroke="#047857" stroke-width="2.5"/>'
                . '<line x1="120" y1="150" x2="200" y2="90" stroke="#047857" stroke-width="2.5"/>'
                . '<line x1="380" y1="150" x2="460" y2="90" stroke="#047857" stroke-width="2.5"/>'
                . '<line x1="380" y1="280" x2="460" y2="220" stroke="#047857" stroke-width="2.5"/>'
                . '<line x1="200" y1="90" x2="460" y2="90" stroke="#047857" stroke-width="2.5"/>'
                . '<line x1="460" y1="90" x2="460" y2="220" stroke="#047857" stroke-width="2.5"/>'
                . '<line x1="120" y1="280" x2="200" y2="220" stroke="#047857" stroke-width="2" stroke-dasharray="6,4"/>'
                . '<line x1="200" y1="220" x2="460" y2="220" stroke="#047857" stroke-width="2" stroke-dasharray="6,4"/>'
                . '<line x1="200" y1="90" x2="200" y2="220" stroke="#047857" stroke-width="2" stroke-dasharray="6,4"/>'
                . '<text x="250" y="305" font-size="14" font-weight="bold" text-anchor="middle" fill="#0f172a">Panjang (p)</text>'
                . '<text x="95" y="220" font-size="14" font-weight="bold" text-anchor="middle" fill="#0f172a">Tinggi (t)</text>'
                . '<text x="435" y="145" font-size="14" font-weight="bold" text-anchor="middle" fill="#0f172a">Lebar (l)</text>'
                . '<text x="280" y="340" font-size="12" fill="#475569" text-anchor="middle">Volume = p Ã— l Ã— t | Luas Permukaan = 2 Ã— (pl + pt + lt)</text>'
                . '</svg>';
        }

        // 7. Matematika: Tabung (Silinder)
        if (strpos($clean, 'tabung') !== false || strpos($clean, 'silinder') !== false || strpos($clean, 'cylinder') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 540 360" font-family="Arial, sans-serif">'
                . '<rect width="540" height="360" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="510" height="330" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="270" y="45" font-size="16" font-weight="bold" text-anchor="middle" fill="#1e293b">BANGUN RUANG: TABUNG</text>'
                . '<ellipse cx="270" cy="110" rx="100" ry="30" fill="#fed7aa" fill-opacity="0.5" stroke="#ea580c" stroke-width="2.5"/>'
                . '<path d="M 170 110 L 170 250 A 100 30 0 0 0 370 250 L 370 110 Z" fill="#fed7aa" fill-opacity="0.3" stroke="none"/>'
                . '<line x1="170" y1="110" x2="170" y2="250" stroke="#ea580c" stroke-width="2.5"/>'
                . '<line x1="370" y1="110" x2="370" y2="250" stroke="#ea580c" stroke-width="2.5"/>'
                . '<path d="M 170 250 A 100 30 0 0 0 370 250" fill="none" stroke="#ea580c" stroke-width="2.5"/>'
                . '<path d="M 170 250 A 100 30 0 0 1 370 250" fill="none" stroke="#ea580c" stroke-width="2" stroke-dasharray="6,4"/>'
                . '<line x1="270" y1="110" x2="370" y2="110" stroke="#0f172a" stroke-width="2"/>'
                . '<text x="320" y="100" font-size="13" font-weight="bold" fill="#0f172a">r (jari-jari)</text>'
                . '<line x1="140" y1="110" x2="140" y2="250" stroke="#0f172a" stroke-width="1.8"/>'
                . '<text x="120" y="185" font-size="13" font-weight="bold" text-anchor="middle" fill="#0f172a">t</text>'
                . '<text x="270" y="325" font-size="12" fill="#475569" text-anchor="middle">Volume = Ï€ Ã— rÂ² Ã— t | Luas Selimut = 2 Ã— Ï€ Ã— r Ã— t</text>'
                . '</svg>';
        }

        // 8. Matematika: Koordinat Kartesius
        if (strpos($clean, 'kartesius') !== false || strpos($clean, 'koordinat') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 540 360" font-family="Arial, sans-serif">'
                . '<rect width="540" height="360" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="510" height="330" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="270" y="42" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e293b">SISTEM KOORDINAT KARTESIUS</text>'
                . '<g stroke="#e2e8f0" stroke-width="1">'
                . '<line x1="70" y1="100" x2="470" y2="100"/><line x1="70" y1="150" x2="470" y2="150"/><line x1="70" y1="250" x2="470" y2="250"/><line x1="70" y1="300" x2="470" y2="300"/>'
                . '<line x1="120" y1="60" x2="120" y2="320"/><line x1="170" y1="60" x2="170" y2="320"/><line x1="220" y1="60" x2="220" y2="320"/>'
                . '<line x1="320" y1="60" x2="320" y2="320"/><line x1="370" y1="60" x2="370" y2="320"/><line x1="420" y1="60" x2="420" y2="320"/>'
                . '</g>'
                . '<line x1="70" y1="200" x2="470" y2="200" stroke="#0f172a" stroke-width="2.5"/>'
                . '<line x1="270" y1="60" x2="270" y2="320" stroke="#0f172a" stroke-width="2.5"/>'
                . '<text x="480" y="205" font-size="14" font-weight="bold" fill="#0f172a">X</text>'
                . '<text x="270" y="55" font-size="14" font-weight="bold" text-anchor="middle" fill="#0f172a">Y</text>'
                . '<circle cx="370" cy="150" r="6" fill="#dc2626"/>'
                . '<text x="380" y="145" font-size="12" font-weight="bold" fill="#dc2626">Titik A (2, 1)</text>'
                . '<circle cx="170" cy="250" r="6" fill="#2563eb"/>'
                . '<text x="110" y="265" font-size="12" font-weight="bold" fill="#2563eb">Titik B (-2, -1)</text>'
                . '</svg>';
        }

        // 9. IPA: Siklus Air (Daur Air)
        if (strpos($clean, 'siklus air') !== false || strpos($clean, 'daur air') !== false || strpos($clean, 'water cycle') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 370" font-family="Arial, sans-serif">'
                . '<rect width="600" height="370" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="570" height="340" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="300" y="42" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e293b">SKEMA SIKLUS AIR (DAUR HIDROLOGI)</text>'
                . '<circle cx="80" cy="90" r="35" fill="#f59e0b"/>'
                . '<rect x="230" y="70" width="140" height="40" rx="20" fill="#94a3b8" fill-opacity="0.7"/>'
                . '<text x="300" y="95" font-size="12" font-weight="bold" text-anchor="middle" fill="#0f172a">2. Kondensasi (Awan)</text>'
                . '<rect x="420" y="160" width="130" height="35" rx="6" fill="#60a5fa" fill-opacity="0.3" stroke="#2563eb"/>'
                . '<text x="485" y="182" font-size="12" font-weight="bold" text-anchor="middle" fill="#1d4ed8">3. Presipitasi (Hujan)</text>'
                . '<path d="M 40 320 Q 200 260 380 290 Q 480 310 560 320 L 560 340 L 40 340 Z" fill="#0284c7"/>'
                . '<text x="300" y="325" font-size="13" font-weight="bold" text-anchor="middle" fill="#ffffff">Laut / Danau / Sungai</text>'
                . '<rect x="60" y="200" width="125" height="35" rx="6" fill="#fef08a" stroke="#ca8a04"/>'
                . '<text x="122" y="222" font-size="12" font-weight="bold" text-anchor="middle" fill="#854d0e">1. Evaporasi (Uap)</text>'
                . '<text x="300" y="275" font-size="12" font-weight="bold" fill="#0f172a">4. Infiltrasi (Penyerapan Tanah)</text>'
                . '</svg>';
        }

        // 10. IPA: Sistem Organ Pencernaan / Pernapasan (Bagan Alir Edukasi)
        if (strpos($clean, 'pencernaan') !== false || strpos($clean, 'lambung') !== false || strpos($clean, 'usus') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 600 360" font-family="Arial, sans-serif">'
                . '<rect width="600" height="360" fill="#f8fafc"/>'
                . '<rect x="15" y="15" width="570" height="330" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
                . '<text x="300" y="42" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e293b">BAGAN URUTAN SISTEM PENCERNAAN MANUSIA</text>'
                . '<g font-size="13" font-weight="bold" text-anchor="middle">'
                . '<rect x="40" y="80" width="130" height="50" rx="8" fill="#dbeafe" stroke="#2563eb" stroke-width="2"/><text x="105" y="110" fill="#1e40af">1. Mulut</text>'
                . '<rect x="235" y="80" width="130" height="50" rx="8" fill="#dbeafe" stroke="#2563eb" stroke-width="2"/><text x="300" y="110" fill="#1e40af">2. Kerongkongan</text>'
                . '<rect x="430" y="80" width="130" height="50" rx="8" fill="#fef3c7" stroke="#d97706" stroke-width="2"/><text x="495" y="110" fill="#92400e">3. Lambung</text>'
                . '<rect x="430" y="200" width="130" height="50" rx="8" fill="#fef3c7" stroke="#d97706" stroke-width="2"/><text x="495" y="230" fill="#92400e">4. Usus Halus</text>'
                . '<rect x="235" y="200" width="130" height="50" rx="8" fill="#dcfce7" stroke="#16a34a" stroke-width="2"/><text x="300" y="230" fill="#166534">5. Usus Besar</text>'
                . '<rect x="40" y="200" width="130" height="50" rx="8" fill="#dcfce7" stroke="#16a34a" stroke-width="2"/><text x="105" y="230" fill="#166534">6. Anus</text>'
                . '</g>'
                . '<defs><marker id="arrS" markerWidth="8" markerHeight="6" refX="4" refY="3" orient="auto"><polygon points="0 0, 8 3, 0 6" fill="#475569"/></marker></defs>'
                . '<line x1="170" y1="105" x2="235" y2="105" stroke="#475569" stroke-width="2" marker-end="url(#arrS)"/>'
                . '<line x1="365" y1="105" x2="430" y2="105" stroke="#475569" stroke-width="2" marker-end="url(#arrS)"/>'
                . '<line x1="495" y1="130" x2="495" y2="200" stroke="#475569" stroke-width="2" marker-end="url(#arrS)"/>'
                . '<line x1="430" y1="225" x2="365" y2="225" stroke="#475569" stroke-width="2" marker-end="url(#arrS)"/>'
                . '<line x1="235" y1="225" x2="170" y2="225" stroke="#475569" stroke-width="2" marker-end="url(#arrS)"/>'
                . '<text x="300" y="310" font-size="12" fill="#64748b" text-anchor="middle">Proses pencernaan mekanik dan kimiawi berlangsung secara berurutan.</text>'
                . '</svg>';
        }

        // 11. Lingkungan / Poster / Pohon / Reboisasi / Sampah
        if (strpos($clean, 'poster') !== false || strpos($clean, 'pohon') !== false || strpos($clean, 'lingkungan') !== false || strpos($clean, 'menanam') !== false || strpos($clean, 'reboisasi') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 560 380" font-family="Arial, sans-serif">'
                . '<rect width="560" height="380" fill="#f0fdf4"/>'
                . '<rect x="15" y="15" width="530" height="350" rx="10" fill="#ffffff" stroke="#16a34a" stroke-width="3"/>'
                . '<rect x="35" y="30" width="490" height="46" rx="6" fill="#15803d"/>'
                . '<text x="280" y="60" font-size="17" font-weight="bold" text-anchor="middle" fill="#ffffff" letter-spacing="1">POSTER AJAKAN MENANAM POHON</text>'
                . '<!-- Pohon Rindang -->'
                . '<rect x="265" y="170" width="30" height="110" fill="#78350f" rx="3"/>'
                . '<circle cx="280" cy="150" r="65" fill="#22c55e" fill-opacity="0.95"/>'
                . '<circle cx="230" cy="165" r="50" fill="#16a34a" fill-opacity="0.95"/>'
                . '<circle cx="330" cy="165" r="50" fill="#15803d" fill-opacity="0.95"/>'
                . '<circle cx="280" cy="115" r="45" fill="#4ade80" fill-opacity="0.95"/>'
                . '<!-- Slogan Badges -->'
                . '<rect x="40" y="100" width="140" height="32" rx="16" fill="#dcfce7" stroke="#16a34a" stroke-width="1.5"/>'
                . '<text x="110" y="121" font-size="11" font-weight="bold" fill="#14532d" text-anchor="middle">Oksigen Bersih</text>'
                . '<rect x="40" y="145" width="140" height="32" rx="16" fill="#dcfce7" stroke="#16a34a" stroke-width="1.5"/>'
                . '<text x="110" y="166" font-size="11" font-weight="bold" fill="#14532d" text-anchor="middle">Cegah Banjir</text>'
                . '<rect x="380" y="100" width="140" height="32" rx="16" fill="#dcfce7" stroke="#16a34a" stroke-width="1.5"/>'
                . '<text x="450" y="121" font-size="11" font-weight="bold" fill="#14532d" text-anchor="middle">Cegah Longsor</text>'
                . '<rect x="380" y="145" width="140" height="32" rx="16" fill="#dcfce7" stroke="#16a34a" stroke-width="1.5"/>'
                . '<text x="450" y="166" font-size="11" font-weight="bold" fill="#14532d" text-anchor="middle">Bumi Lebih Sejuk</text>'
                . '<!-- Tanah & Rumput -->'
                . '<path d="M 40 280 Q 280 260 520 280 L 520 295 L 40 295 Z" fill="#84cc16"/>'
                . '<!-- Call To Action -->'
                . '<rect x="60" y="310" width="440" height="38" rx="6" fill="#fef08a" stroke="#ca8a04" stroke-width="2"/>'
                . '<text x="280" y="334" font-size="13" font-weight="bold" text-anchor="middle" fill="#854d0e">"Satu Pohon Hari Ini, Berjuta Nafas Untuk Masa Depan"</text>'
                . '</svg>';
        }

        // 12. PAI / SKI: Wayang Kulit / Wali Sanga / Dakwah Nusantara
        if (strpos($clean, 'wayang') !== false || strpos($clean, 'sunan') !== false || strpos($clean, 'wali') !== false || strpos($clean, 'dakwah') !== false) {
            return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 580 370" font-family="Arial, sans-serif">'
                . '<rect width="580" height="370" fill="#fffbeb"/>'
                . '<rect x="15" y="15" width="550" height="340" rx="8" fill="#ffffff" stroke="#d97706" stroke-width="2.5"/>'
                . '<rect x="35" y="30" width="510" height="42" rx="6" fill="#b45309"/>'
                . '<text x="280" y="57" font-size="15" font-weight="bold" text-anchor="middle" fill="#ffffff">ILUSTRASI MATERI: ' . htmlspecialchars(mb_strtoupper(mb_substr($desc, 0, 42))) . '</text>'
                . '<!-- Panggung / Kelir Wayang -->'
                . '<rect x="70" y="90" width="440" height="195" rx="4" fill="#fef3c7" stroke="#92400e" stroke-width="2"/>'
                . '<!-- Siluet Tokoh Wayang (Pusat) -->'
                . '<path d="M 280 110 C 275 110 270 118 273 125 C 278 135 282 145 280 160 C 275 175 260 190 250 210 C 245 220 255 235 265 240 L 265 270 C 265 275 275 275 275 270 L 275 245 C 280 245 285 245 290 245 L 290 270 C 290 275 300 275 300 270 L 300 240 C 310 235 320 220 315 210 C 305 190 290 175 285 160 C 283 145 287 135 292 125 C 295 118 290 110 280 110 Z" fill="#78350f"/>'
                . '<circle cx="280" cy="102" r="10" fill="#78350f"/>'
                . '<path d="M 245 155 Q 280 170 315 155" fill="none" stroke="#78350f" stroke-width="3" stroke-linecap="round"/>'
                . '<!-- Murid Menyimak (Kiri & Kanan) -->'
                . '<circle cx="130" cy="180" r="14" fill="#1e3a8a"/><path d="M 110 240 Q 130 195 150 240 Z" fill="#1e3a8a"/>'
                . '<circle cx="450" cy="180" r="14" fill="#1e3a8a"/><path d="M 430 240 Q 450 195 470 240 Z" fill="#1e3a8a"/>'
                . '<text x="280" y="315" font-size="13" font-weight="bold" text-anchor="middle" fill="#78350f">' . htmlspecialchars($desc) . '</text>'
                . '<text x="280" y="338" font-size="11" fill="#475569" text-anchor="middle">Media Pembelajaran Kontekstual Madrasah Ibtidaiyah / Sekolahan</text>'
                . '</svg>';
        }

        // 13. Generic Card Diagram Pendidikan (Fallback Bersih - Menampilkan deskripsi persis)
        $title = htmlspecialchars(mb_strtoupper(mb_substr($desc, 0, 52), 'UTF-8'));
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 580 350" font-family="Arial, sans-serif">'
            . '<rect width="580" height="350" fill="#f8fafc"/>'
            . '<rect x="15" y="15" width="550" height="320" rx="8" fill="#ffffff" stroke="#2563eb" stroke-width="2"/>'
            . '<rect x="30" y="30" width="520" height="42" rx="6" fill="#1e40af"/>'
            . '<text x="280" y="56" font-size="14" font-weight="bold" text-anchor="middle" fill="#ffffff">ILUSTRASI &amp; STIMULUS PEMBELAJARAN</text>'
            . '<rect x="40" y="90" width="500" height="150" rx="6" fill="#eff6ff" stroke="#93c5fd" stroke-width="1.5"/>'
            . '<text x="280" y="145" font-size="15" font-weight="bold" text-anchor="middle" fill="#1e3a8a" width="460">' . $title . '</text>'
            . '<text x="280" y="185" font-size="13" fill="#334155" text-anchor="middle" font-style="italic">"Stimulus Visual / Kasus Kontekstual untuk Diskusi Peserta Didik"</text>'
            . '<rect x="40" y="260" width="500" height="50" rx="6" fill="#f8fafc" stroke="#cbd5e1" stroke-width="1"/>'
            . '<text x="280" y="291" font-size="12" font-weight="bold" text-anchor="middle" felil="#475569">Amati ilustrasi di atas dan diskusikan bersama kelompok belajar Anda!</text>'
            . '</svg>';
        $title = htmlspecialchars(mb_strtoupper(mb_substr($clean, 0, 48), 'UTF-8'));
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 540 340" font-family="Arial, sans-serif">'
            . '<rect width="540" height="340" fill="#f8fafc"/>'
            . '<rect x="15" y="15" width="510" height="310" rx="8" fill="#ffffff" stroke="#cbd5e1" stroke-width="2"/>'
            . '<rect x="30" y="30" width="480" height="42" rx="6" fill="#f1f5f9"/>'
            . '<text x="270" y="56" font-size="14" font-weight="bold" text-anchor="middle" fill="#1e293b">DIAGRAM EDUKASI: ' . $title . '</text>'
            . '<rect x="50" y="95" width="440" height="180" rx="6" fill="#f8fafc" stroke="#94a3b8" stroke-dasharray="6,4"/>'
            . '<circle cx="270" cy="185" r="50" fill="#dbeafe" stroke="#2563eb" stroke-width="2"/>'
            . '<text x="270" y="190" font-size="13" font-weight="bold" text-anchor="middle" fill="#1d4ed8">Stimulus Soal</text>'
            . '<text x="270" y="305" font-size="12" fill="#64748b" text-anchor="middle">Gunakan data visual pada diagram di atas untuk menjawab pertanyaan.</text>'
            . '</svg>';
    }
}

if (!function_exists('ai_generate_diagram_svg')) {
    // Meminta AI Gemini menyusun ilustrasi/diagram edukatif presisi dalam format XML SVG murni
    function ai_generate_diagram_svg(string $provider, string $api_key, string $model, string $desc, string $materi = ''): string {
        if ($api_key === '') {
            return ai_builtin_diagram_svg($desc);
        }

        $prompt = "Buatkan ilustrasi atau diagram edukasi dalam format stand-alone valid SVG untuk stimulus naskah soal madrasah berikut:\n"
            . "\"$desc\"\n"
            . ($materi !== '' ? "Konteks Materi: $materi\n" : "")
            . "\nKetentuan pembuatan SVG:\n"
            . "1. Keluarkan HANYA kode XML SVG utuh (diawali <svg dan diakhiri </svg>) tanpa penjelasan teks dan tanpa markdown backtick.\n"
            . "2. Gunakan atribut viewBox=\"0 0 600 360\" dengan latar belakang putih/terang yang elegan dan bersih.\n"
            . "3. Sajikan diagram secara terukur dan presisi (misal garis lapangan olahraga dengan ukuran resmi, bangun ruang geometri bergaris dimensi, bagan organ dengan panah label nama, grafik berangka).\n"
            . "4. Gunakan font sans-serif bersih, ukuran font 12-16px dengan warna kontras tajam agar mudah dibaca oleh siswa madrasah.\n"
            . "5. Pastikan semua elemen visual relevan dan matematis/ilmiah tepat.";

        $candidates = ai_gemini_model_candidates($api_key, $model);

        foreach ($candidates as $try) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($try) . ':generateContent?key=' . urlencode($api_key);
            $payload = [
                'contents' => [['parts' => [['text' => $prompt]]]],
                'generationConfig' => [
                    'temperature' => 0.2,
                    'maxOutputTokens' => 8192
                ]
            ];
            [$code, $body] = ai_http_post_json($url, $payload, [], 35);
            if ($code >= 200 && $code < 300) {
                $j = json_decode($body, true);
                $text = $j['candidates'][0]['content']['parts'][0]['text'] ?? '';
                if (preg_match('/<svg[\s\S]*?<\/svg>/i', $text, $m_svg)) {
                    return $m_svg[0];
                }
            } elseif (!in_array($code, [404, 429, 503], true)) {
                break; // masalah nyata (kunci/jaringan), tidak perlu ganti model
            }
        }

        return ai_builtin_diagram_svg($desc);
    }
}

if (!function_exists('ai_resolve_image_file')) {
    // Menghasilkan diagram/ilustrasi edukasi mandiri berbasis SVG (tanpa ketergantungan web luar/scraping).
    // Prioritas: SVG Cache lokal -> Gemini SVG Generator -> Fallback Vektor Edukasi Bawaan.
    function ai_resolve_image_file(string $description, ?PDO $pdo = null, int $guru_id = 0): array {
        $desc = trim($description);
        if ($desc === '') return ['', ''];

        $hash = md5($desc);
        $dir = __DIR__ . '/../uploads/ai_images';
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }

        // 1. Cek apakah file SVG sudah pernah dibuat sebelumnya
        $svgPath = $dir . '/img_' . $hash . '.svg';
        if (is_file($svgPath) && filesize($svgPath) > 80) {
            return [$svgPath, (string)file_get_contents($svgPath)];
        }

        // 2. Cek apakah ada file JPG/PNG lokal sebelumnya
        $jpgPath = $dir . '/img_' . $hash . '.jpg';
        if (is_file($jpgPath) && filesize($jpgPath) > 2000) {
            return [$jpgPath, (string)file_get_contents($jpgPath)];
        }

        // 3. Buat ilustrasi diagram baru secara mandiri via Gemini atau engine bawaan
        $svgContent = '';
        if ($pdo instanceof PDO && $guru_id > 0) {
            $cfg = ai_guru_config($pdo, $guru_id);
            if (!empty($cfg['gemini_key'])) {
                $svgContent = ai_generate_diagram_svg($cfg['provider'], $cfg['gemini_key'], $cfg['gemini_model'], $desc);
            }
        } elseif (isset($GLOBALS['pdo']) && !empty($_SESSION['user_id'])) {
            $cfg = ai_guru_config($GLOBALS['pdo'], (int)$_SESSION['user_id']);
            if (!empty($cfg['gemini_key'])) {
                $svgContent = ai_generate_diagram_svg($cfg['provider'], $cfg['gemini_key'], $cfg['gemini_model'], $desc);
            }
        }

        // 4. Jika generator AI belum menghasilkan, gunakan engine vektor bawaan
        if ($svgContent === '' || stripos($svgContent, '<svg') === false) {
            $svgContent = ai_builtin_diagram_svg($desc);
        }

        // Simpan file SVG mandiri
        @file_put_contents($svgPath, $svgContent);
        return [$svgPath, $svgContent];
    }
}

if (!function_exists('ai_normalize_langkah_tables')) {
    // Rapikan bagian "Langkah-Langkah Pembelajaran": format teks lama
    // (Pertemuan 1 / Kegiatan Pendahuluan ...) diubah menjadi tabel pipa
    // agar tampil rapi di pratinjau, PDF, Word, dan Excel.
    function ai_normalize_langkah_tables(string $raw): string
    {
        if ($raw === '' || stripos($raw, 'LANGKAH-LANGKAH PEMBELAJARAN') === false) {
            return $raw;
        }

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $out = [];
        $in_section = false;
        $rows = [];
        $current_pertemuan = '';
        $after_blank = false;

        $flush = function () use (&$out, &$rows) {
            if (empty($rows)) return;
            if (count($rows) >= 2) {
                // Jika semua baris untuk pertemuan yang sama, kolom Pertemuan tidak perlu (sudah ada heading).
                $same_pertemuan = true;
                $first_p = (string)($rows[0]['pertemuan'] ?? '');
                foreach ($rows as $r) {
                    if ((string)($r['pertemuan'] ?? '') !== $first_p) { $same_pertemuan = false; break; }
                }
                $show_pertemuan_col = !($same_pertemuan && $first_p !== '');

                if ($show_pertemuan_col) {
                    $out[] = 'No | Pertemuan | Tahap Kegiatan | Uraian Kegiatan Pembelajaran | Diferensiasi | Alokasi Waktu';
                } else {
                    $out[] = 'No | Tahap Kegiatan | Uraian Kegiatan Pembelajaran | Diferensiasi | Alokasi Waktu';
                }
                $no = 1;
                foreach ($rows as $r) {
                    $diferensiasi = trim((string)($r['diferensiasi'] ?? '-'));
                    if ($diferensiasi === '') $diferensiasi = '-';
                    if ($show_pertemuan_col) {
                        $out[] = $no . ' | ' . ($r['pertemuan'] !== '' ? $r['pertemuan'] : '-')
                            . ' | ' . $r['label']
                            . ' | ' . trim((string)$r['uraian'])
                            . ' | ' . $diferensiasi
                            . ' | ' . ($r['alokasi'] !== '' ? $r['alokasi'] : '-');
                    } else {
                        $out[] = $no . ' | ' . $r['label']
                            . ' | ' . trim((string)$r['uraian'])
                            . ' | ' . $diferensiasi
                            . ' | ' . ($r['alokasi'] !== '' ? $r['alokasi'] : '-');
                    }
                    $no++;
                }
            } else {
                foreach ($rows as $r) {
                    $line = '- ' . $r['label'];
                    if ($r['alokasi'] !== '') $line .= ' (' . $r['alokasi'] . ')';
                    $uraian = trim((string)$r['uraian']);
                    if ($uraian !== '') $line .= ': ' . $uraian;
                    $out[] = $line;
                }
            }
            $rows = [];
        };

        $is_list_line = function (string $t): bool {
            return (bool)preg_match('/^(?:[-*â€¢]\s+|\d+[\.\)]\s+)/u', trim($t));
        };

        // Pecah tabel pipa yang punya kolom "Pertemuan" menjadi satu tabel per pertemuan.
        $split_pipe_table = function (array $pipe_lines) use (&$out): void {
            $rows = [];
            foreach ($pipe_lines as $pl) {
                $t = trim((string)$pl);
                if ($t === '') continue;
                if (preg_match('/^\|?\s*:?-{2,}:?\s*(?:\|\s*:?-{2,}:?\s*)*\|?$/', $t)) continue;
                $cols = array_map('trim', explode('|', $t));
                if (isset($cols[0]) && $cols[0] === '') array_shift($cols);
                if (!empty($cols) && end($cols) === '') array_pop($cols);
                if (empty($cols)) continue;
                $rows[] = $cols;
            }

            if (count($rows) < 2) {
                foreach ($pipe_lines as $pl) $out[] = $pl;
                return;
            }

            $header = $rows[0];
            $p_idx = null;
            foreach ($header as $ci => $h) {
                if (stripos((string)$h, 'pertemuan') !== false) { $p_idx = $ci; break; }
            }
            if ($p_idx === null) {
                foreach ($pipe_lines as $pl) $out[] = $pl;
                return;
            }

            $groups = [];
            for ($ri = 1, $rn = count($rows); $ri < $rn; $ri++) {
                $row = $rows[$ri];
                $pval = trim((string)($row[$p_idx] ?? ''));
                if ($pval === '' || $pval === '-') $pval = 'Pertemuan ' . (count($groups) + 1);
                $groups[$pval][] = $row;
            }

            $hdr = [];
            foreach ($header as $ci => $h) {
                if ($ci === $p_idx) continue;
                $hdr[] = $h;
            }

            $first_group = true;
            foreach ($groups as $pval => $group_rows) {
                if (!$first_group) $out[] = '';
                $first_group = false;
                $out[] = (stripos((string)$pval, 'pertemuan') !== false ? (string)$pval : 'Pertemuan ' . $pval);
                $out[] = implode(' | ', $hdr);
                $no = 1;
                foreach ($group_rows as $row) {
                    $cells = [];
                    foreach ($row as $ci => $c) {
                        if ($ci === $p_idx) continue;
                        $cells[] = (string)$c;
                    }
                    if (!empty($cells)) $cells[0] = (string)$no;
                    $out[] = implode(' | ', $cells);
                    $no++;
                }
            }
        };

        for ($li = 0, $ln_count = count($lines); $li < $ln_count; $li++) {
            $line = $lines[$li];
            $trimmed = trim($line);

            if (!$in_section) {
                if (preg_match('/^[A-Z][\.\)]\s*(LANGKAH|KEGIATAN)\s*[- ]?\s*(LANGKAH\s*)?PEMBELAJARAN/i', $trimmed)) {
                    $in_section = true;
                    $current_pertemuan = '';
                }
                $out[] = $line;
                continue;
            }

            // Bagian berikutnya (I. ASESMEN, dst.) menutup bagian langkah.
            if (preg_match('/^[A-Z][\.\)]\s+\S/', $trimmed) && !preg_match('/^[A-Z][\.\)]\s*(LANGKAH|KEGIATAN)\s*[- ]?\s*(LANGKAH\s*)?PEMBELAJARAN/i', $trimmed)) {
                $flush();
                $in_section = false;
                $current_pertemuan = '';
                $out[] = $line;
                continue;
            }

            if ($trimmed === '') {
                if (!empty($rows)) {
                    $after_blank = true;
                } else {
                    $flush();
                    $out[] = $line;
                }
                continue;
            }

            // Tabel yang sudah disusun AI. Baris list/bullet (mis. "- Materi Pokok: a | b")
            // bukan tabel, jadi jangan dimasukkan ke buffer tabel.
            if (strpos($trimmed, '|') !== false && !$is_list_line($trimmed)) {
                $flush();
                $pipe_lines = [];
                while ($li < $ln_count) {
                    $pl = $lines[$li];
                    $plt = trim($pl);
                    if ($plt === '' || strpos($plt, '|') === false || $is_list_line($plt)) break;
                    if (preg_match('/^[A-Z][\.\)]\s+\S/', $plt)) break;
                    $pipe_lines[] = $pl;
                    $li++;
                }
                $li--;
                $split_pipe_table($pipe_lines);
                continue;
            }

            // Judul pertemuan: pertahankan sebagai heading, tabel dimulai di bawahnya.
            // Mendukung format: "Pertemuan 1 ...", "- Pertemuan 1 ...", "* Pertemuan 1 ...", "### Pertemuan 1 ...".
            if (preg_match('/^[\s\-\*â€¢#]*(?:Pertemuan|PERTEMUAN)\s+[0-9IVX]+/u', $trimmed)) {
                $flush();
                $current_pertemuan = trim(preg_replace('/\s+/u', ' ', $trimmed), " \t-*â€¢#");
                $after_blank = false;
                $out[] = $current_pertemuan;
                continue;
            }

            // Topik/subjudul yang muncul tepat setelah heading pertemuan.
            if ($current_pertemuan !== '' && empty($rows) && !$after_blank && preg_match('/^(Topik|Materi|Sub\s*Tema|Tema|Fokus)\s*[:\-]/iu', $trimmed)) {
                $lastOut = count($out) - 1;
                if ($lastOut >= 0) {
                    $out[$lastOut] = rtrim((string)$out[$lastOut]) . ' â€” ' . $trimmed;
                    $current_pertemuan = (string)$out[$lastOut];
                }
                continue;
            }

            // Baris tahap kegiatan: [1.] [Kegiatan] Pendahuluan/Inti/Penutup (10 menit): uraian
            if (preg_match('/^[\s\-â€¢*#]*(?:\d+[\.\)]\s*)?((?:Kegiatan\s+)?(?:Pendahuluan|Inti|Penutup|Kegiatan Awal|Kegiatan Akhir))\b\s*(?:\(([^)]*)\))?\s*(?:[:\-â€“]\s*)?(.*)$/iu', $trimmed, $m)) {
                $label = preg_replace('/^Kegiatan\s+/i', '', trim($m[1]));
                $rows[] = [
                    'pertemuan' => $current_pertemuan,
                    'label' => $label,
                    'alokasi' => trim((string)($m[2] ?? ''), " \t*"),
                    'uraian' => trim((string)($m[3] ?? ''), " \t*"),
                ];
                $after_blank = false;
                continue;
            }

            // Lanjutan uraian tahap sebelumnya (mis. rincian Aktivitas 1/2/3).
            if (!empty($rows) && !$after_blank) {
                $last = count($rows) - 1;
                $rows[$last]['uraian'] = trim((string)$rows[$last]['uraian'] . ' ' . $trimmed);
                continue;
            }

            $flush();
            $after_blank = false;
            $out[] = $line;
        }

        $flush();
        return implode("\n", $out);
    }
}

if (!function_exists('ai_tanggal_indonesia')) {
    // Tanggal pengesahan format Indonesia: "8 Desember 2026".
    function ai_tanggal_indonesia(?int $ts = null): string {
        $ts = $ts ?? time();
        $bulan = [
            1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
            5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
            9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
        ];
        return (int)date('j', $ts) . ' ' . $bulan[(int)date('n', $ts)] . ' ' . date('Y', $ts);
    }
}

if (!function_exists('ai_qr_signature_text')) {
    // Teks di dalam QR tanda tangan (pola sama dengan halaman cetak lain).
    function ai_qr_signature_text(string $name, string $role, string $date_line, string $madrasah = ''): string {
        $text = "Ditandatangani secara elektronik oleh:\n" . trim($name) . "\n" . trim($role);
        if ($madrasah !== '') {
            $text .= "\n" . trim($madrasah);
        }
        $text .= "\nTanggal: " . trim($date_line);
        return $text;
    }
}

if (!function_exists('ai_qr_signature_url')) {
    function ai_qr_signature_url(string $name, string $role, string $date_line, string $madrasah = '', int $size = 100): string {
        return 'https://api.qrserver.com/v1/create-qr-code/?size=' . $size . 'x' . $size
            . '&data=' . rawurlencode(ai_qr_signature_text($name, $role, $date_line, $madrasah));
    }
}

if (!function_exists('ai_apply_identity_placeholders')) {
    // Ganti placeholder identitas pada dokumen lama dengan data resmi.
    function ai_apply_identity_placeholders(string $text, array $identity = []): string {
        if ($text === '' || empty($identity)) {
            return $text;
        }
        $kepala = trim((string)($identity['kepala_madrasah'] ?? $identity['kepala'] ?? ''));
        $map = [];
        $madrasah = trim((string)($identity['madrasah'] ?? ''));
        $guru = trim((string)($identity['guru'] ?? ''));
        if ($madrasah !== '') {
            $map['[Nama Sekolah / Madrasah]'] = $madrasah;
            $map['[Nama Sekolah]'] = $madrasah;
            $map['[Nama Madrasah]'] = $madrasah;
        }
        if ($guru !== '') {
            $map['[Nama Guru]'] = $guru;
            $map['[Nama Penyusun]'] = $guru;
        }
        if ($kepala !== '') {
            $map['[Nama Kepala Madrasah]'] = $kepala;
            $map['[Nama Kepala Sekolah]'] = $kepala;
        }
        return $map ? str_replace(array_keys($map), array_values($map), $text) : $text;
    }
}

if (!function_exists('ai_fase_from_kelas')) {
    // Fase Kurikulum Merdeka dari nama/nomor kelas (A-F/Fondasi).
    function ai_fase_from_kelas(string $kelas): string {
        $k = strtoupper(trim($kelas));
        if ($k === '') {
            return '';
        }
        if (preg_match('/\b(PAUD|RA|TK|KELOMPOK\s*(?:BERMAIN|[AB])|TAMAN\s*KANAK)\b/i', $k)) {
            return 'Fase Fondasi';
        }
        $level = ai_kelas_level_number($k);
        if ($level <= 0) {
            return '';
        }
        if ($level <= 2) return 'Fase A';
        if ($level <= 4) return 'Fase B';
        if ($level <= 6) return 'Fase C';
        if ($level <= 9) return 'Fase D';
        if ($level === 10) return 'Fase E';
        return 'Fase F';
    }
}

if (!function_exists('ai_identity_colon_pair')) {
    // Deteksi baris identitas "Label : Nilai" agar bisa dibuat tabel rapi.
    function ai_identity_colon_pair(string $line, array $identity = []): ?array {
        $t = trim($line);
        $t = preg_replace('/^[-*â€¢]\s*/u', '', $t);
        if ($t === '' || strpos($t, ':') === false) {
            return null;
        }
        if (!preg_match('/^([A-Za-z][A-Za-z0-9 .\/()\-]{1,45}?)\s*:\s*(.*)$/u', $t, $m)) {
            return null;
        }
        $label = trim((string)$m[1]);
        $value = trim((string)$m[2]);
        if ($label === '') {
            return null;
        }
        $key = strtolower(preg_replace('/\s+/u', ' ', $label));
        $known = [
            'nama sekolah', 'nama madrasah', 'nama sekolah / madrasah', 'nama madrasah / sekolah',
            'nama penyusun', 'nama guru', 'nip', 'nip/nuptk', 'nuptk',
            'mata pelajaran', 'fase / kelas', 'fase/kelas', 'kelas / fase', 'kelas/fase',
            'semester', 'tahun pelajaran', 'tahun ajaran', 'alokasi waktu',
            'guru mata pelajaran',
            'kelas / fase / semester', 'kelas/fase/semester', 'fase / kelas / semester', 'fase/kelas/semester',
            'kelas', 'fase',
        ];
        if (!in_array($key, $known, true)) {
            return null;
        }

        // Paksa nilai identitas dari data resmi (bukan dummy dari AI).
        $force = [
            'nama sekolah' => 'madrasah',
            'nama madrasah' => 'madrasah',
            'nama sekolah / madrasah' => 'madrasah',
            'nama madrasah / sekolah' => 'madrasah',
            'nama penyusun' => 'guru',
            'nama guru' => 'guru',
            'guru mata pelajaran' => 'guru',
            'nip' => 'nip_guru',
            'nip/nuptk' => 'nip_guru',
            'nuptk' => 'nip_guru',
            'mata pelajaran' => 'mapel',
            'fase' => 'fase',
            'kelas' => 'kelas',
            'semester' => 'semester',
            'tahun pelajaran' => 'tahun_ajaran',
            'tahun ajaran' => 'tahun_ajaran',
        ];

        $kelas_val = trim((string)($identity['kelas'] ?? ''));
        $fase_val = trim((string)($identity['fase'] ?? ''));
        if ($fase_val === '') {
            $fase_val = ai_fase_from_kelas($kelas_val);
        }
        $sem_val = trim((string)($identity['semester'] ?? ''));

        $has_fase = strpos($key, 'fase') !== false;
        $has_kelas = strpos($key, 'kelas') !== false;
        $has_sem = strpos($key, 'semester') !== false;

        if ($has_fase || ($has_kelas && $has_sem)) {
            $order = [];
            if ($has_fase) {
                $order[strpos($key, 'fase')] = 'fase';
            }
            if ($has_kelas) {
                $order[strpos($key, 'kelas')] = 'kelas';
            }
            if ($has_sem) {
                $order[strpos($key, 'semester')] = 'semester';
            }
            ksort($order);
            $parts = [];
            foreach ($order as $which) {
                $v = $which === 'fase' ? $fase_val : ($which === 'kelas' ? $kelas_val : $sem_val);
                if ($v !== '' && $v !== '-') {
                    $parts[] = $v;
                }
            }
            if (!empty($parts)) {
                $value = implode(' / ', $parts);
            }
        } elseif (isset($force[$key])) {
            $replacement = trim((string)($identity[$force[$key]] ?? ''));
            if ($key === 'fase' && $replacement === '') {
                $replacement = $fase_val;
            }
            if ($replacement !== '' && $replacement !== '-') {
                $value = $replacement;
            }
        } elseif (strpos($key, 'nip') !== false && (preg_match('/^[.\s]+$/u', $value) || preg_match('/\.{3,}/u', $value))) {
            $nip = trim((string)($identity['nip_guru'] ?? ''));
            if ($nip !== '' && $nip !== '-') {
                $value = $nip;
            }
        }
        return [$label, $value];
    }
}

if (!function_exists('ai_identity_table_html')) {
    function ai_identity_table_html(array $pairs, bool $is_pdf = false): string {
        if (empty($pairs)) {
            return '';
        }
        $fs = $is_pdf ? '10pt' : '14px';
        $pad = $is_pdf ? '2px 0' : '3px 0';
        $html = '<table class="identitas-table" style="width: 100%; max-width: 860px; border-collapse: collapse; border: none; margin: 4px 0 10px; font-size: ' . $fs . '; color: #111;">';
        foreach ($pairs as $pair) {
            $label = (string)($pair[0] ?? '');
            $value = (string)($pair[1] ?? '');
            $html .= '<tr>'
                . '<td style="width: 190px; border: none; padding: ' . $pad . '; vertical-align: top; white-space: nowrap;">' . htmlspecialchars($label) . '</td>'
                . '<td style="width: 12px; border: none; padding: ' . $pad . '; vertical-align: top;">:</td>'
                . '<td style="border: none; padding: ' . $pad . '; vertical-align: top;">' . htmlspecialchars($value) . '</td>'
                . '</tr>';
        }
        return $html . '</table>';
    }
}

if (!function_exists('ai_signature_block_start')) {
    function ai_signature_block_start(string $t, bool $is_lkpd = false): bool {
        if ($is_lkpd) return false;
        if (preg_match('/^(?:Lembar\s+Pengesahan|Pengesahan|Mengetahui)\b/iu', $t)) {
            return true;
        }
        return (stripos($t, 'Kepala Sekolah') !== false || stripos($t, 'Kepala Madrasah') !== false)
            && stripos($t, 'Guru Mata Pelajaran') !== false;
    }
}

if (!function_exists('ai_signature_line_like')) {
    function ai_signature_line_like(string $t): bool {
        if ($t === '') {
            return true;
        }
        if (preg_match('/^[=\-_]{3,}$/u', $t)) {
            return true;
        }
        if (preg_match('/^Mengetahui\b/iu', $t)) {
            return true;
        }
        if (stripos($t, 'Kepala Sekolah') !== false || stripos($t, 'Kepala Madrasah') !== false) {
            return true;
        }
        if (stripos($t, 'Guru Mata Pelajaran') !== false) {
            return true;
        }
        if (preg_match('/\bNIP\b/iu', $t)) {
            return true;
        }
        if (preg_match('/^\([^)]*\)/', $t)) {
            return true;
        }
        if (preg_match('/(Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)\b/iu', $t)) {
            return true;
        }
        return false;
    }
}

if (!function_exists('ai_signature_collect')) {
    // Ambil baris-baris blok tanda tangan mulai dari indeks tertentu.
    function ai_signature_collect(array $lines, int $start): array {
        $block = [];
        $n = count($lines);
        for ($i = $start; $i < $n && count($block) < 16; $i++) {
            $t = trim((string)$lines[$i]);
            if ($t === '') {
                $j = $i + 1;
                while ($j < $n && trim((string)$lines[$j]) === '') {
                    $j++;
                }
                if ($j < $n && ai_signature_line_like(trim((string)$lines[$j]))) {
                    $block[] = '';
                    continue;
                }
                break;
            }
            if (!ai_signature_line_like($t)) {
                break;
            }
            $block[] = $t;
        }
        return $block;
    }
}

if (!function_exists('ai_signature_parse')) {
    // Pisahkan blok tanda tangan menjadi data kiri (kepala) dan kanan (guru).
    function ai_signature_parse(array $block, array $identity = []): array {
        $is_placeholder = function ($s): bool {
            $s = trim((string)$s);
            return $s === '' || (bool)preg_match('/^[.\s]+$/u', $s) || (bool)preg_match('/\.{4,}/u', $s);
        };

        $names = [];
        $nips = [];
        $nip_left_raw = '';
        $nip_right_raw = '';
        $place = '';
        $date = '';
        $left_role = 'Kepala Sekolah';
        $right_role = 'Guru Mata Pelajaran';

        foreach ($block as $t) {
            $t = trim((string)$t);
            if ($t === '') {
                continue;
            }
            if (preg_match('/^Mengetahui\b[,\s]*(.*)$/iu', $t, $m)) {
                $rest = trim((string)($m[1] ?? ''));
                if ($rest !== '') {
                    if (preg_match('/^(.{2,100}?),\s*(.+)$/u', $rest, $mm)
                        && (bool)preg_match('/(\d{4}|\.\.|Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)/iu', $mm[2])) {
                        $place = trim($mm[1]);
                        $date = trim($mm[2]);
                    } else {
                        $date = $rest;
                    }
                }
                continue;
            }

            $has_kepala = stripos($t, 'Kepala Sekolah') !== false || stripos($t, 'Kepala Madrasah') !== false;
            $has_guru = stripos($t, 'Guru Mata Pelajaran') !== false;
            if ($has_kepala && $has_guru) {
                if (stripos($t, 'Madrasah') !== false) {
                    $left_role = 'Kepala Madrasah';
                }
                $right_role = 'Guru Mata Pelajaran';
                continue;
            }
            if ($has_kepala && !$has_guru && mb_strlen($t) < 80) {
                $left_role = stripos($t, 'Madrasah') !== false ? 'Kepala Madrasah' : 'Kepala Sekolah';
                continue;
            }
            if ($has_guru && !$has_kepala && mb_strlen($t) < 80) {
                $right_role = 'Guru Mata Pelajaran';
                continue;
            }

            // Tanggal/ tempat pengesahan yang berdiri sendiri.
            if (preg_match('/^(?:(.{2,100}?),\s*)?(\d{1,2}\s+(Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)\s+\d{4})$/iu', $t, $dm)) {
                if (!empty($dm[1])) {
                    $place = trim((string)$dm[1]);
                }
                $date = trim((string)$dm[2]);
                continue;
            }

            if (preg_match('/\bNIP\b/iu', $t)) {
                $found = [];
                $parts = preg_split('/\s{2,}/u', $t);
                if (count($parts) >= 2) {
                    foreach ([0, 1] as $pi) {
                        if (preg_match('/([0-9][0-9.\-]{2,})/', (string)($parts[$pi] ?? ''), $x)) {
                            $v = trim((string)$x[1], " .-");
                            if ($pi === 0) {
                                $nip_left_raw = $v;
                            } else {
                                $nip_right_raw = $v;
                            }
                        } elseif ($pi === 0 && $nip_left_raw === '') {
                            $nip_left_raw = '-';
                        } elseif ($pi === 1 && $nip_right_raw === '') {
                            $nip_right_raw = '-';
                        }
                    }
                }
                if ($nip_left_raw === '' && $nip_right_raw === '') {
                    if (preg_match_all('/NIP(?:\.|\/NUPTK\.)?\s*[:.]?\s*([0-9][0-9.\-]{2,})/iu', $t, $mm)) {
                        foreach ($mm[1] as $v) {
                            $v = trim((string)$v, " .-");
                            if ($v !== '') {
                                $found[] = $v;
                            }
                        }
                    }
                    if (empty($found)) {
                        foreach (preg_split('/\s{2,}/u', $t) as $part) {
                            if (preg_match('/([0-9][0-9.\-]{2,})/', $part, $x)) {
                                $v = trim((string)$x[1], " .-");
                                if ($v !== '') {
                                    $found[] = $v;
                                }
                            }
                        }
                    }
                }
                foreach ($found as $v) {
                    $nips[] = $v;
                }
                continue;
            }

            if (preg_match_all('/\(([^)]*)\)/u', $t, $mm)) {
                foreach ($mm[1] as $v) {
                    $v = trim((string)$v);
                    if ($v !== '') {
                        $names[] = $v;
                    }
                }
                continue;
            }

            // Nama tanpa tanda kurung.
            if (mb_strlen($t) < 120 && !preg_match('/^[=\-_]{3,}$/u', $t)) {
                $names[] = $t;
            }
        }

        $id = [
            'guru' => trim((string)($identity['guru'] ?? '')),
            'nip_guru' => trim((string)($identity['nip_guru'] ?? '')),
            'kepala_madrasah' => trim((string)($identity['kepala_madrasah'] ?? $identity['kepala'] ?? '')),
            'nip_kepala' => trim((string)($identity['nip_kepala'] ?? '')),
            'tempat' => trim((string)($identity['tempat'] ?? '')),
            'tanggal' => trim((string)($identity['tanggal'] ?? '')),
            'madrasah' => trim((string)($identity['madrasah'] ?? '')),
        ];

        $name_left = $names[0] ?? '';
        $name_right = $names[1] ?? '';
        $nip_left = $nip_left_raw !== '' ? $nip_left_raw : ($nips[0] ?? '');
        $nip_right = $nip_right_raw !== '' ? $nip_right_raw : ($nips[1] ?? '');

        if ($id['kepala_madrasah'] !== '') {
            $name_left = $id['kepala_madrasah'];
        } elseif ($is_placeholder($name_left)) {
            $name_left = '';
        }
        if ($id['guru'] !== '') {
            $name_right = $id['guru'];
        } elseif ($is_placeholder($name_right)) {
            $name_right = '';
        }
        if ($id['nip_kepala'] !== '' && $id['nip_kepala'] !== '-') {
            $nip_left = $id['nip_kepala'];
        } elseif ($is_placeholder($nip_left)) {
            $nip_left = '';
        }
        if ($id['nip_guru'] !== '' && $id['nip_guru'] !== '-') {
            $nip_right = $id['nip_guru'];
        } elseif ($is_placeholder($nip_right)) {
            $nip_right = '';
        }

        if ($id['tempat'] !== '') {
            $place = $id['tempat'];
        }
        if ($is_placeholder($place)) {
            $place = '';
        }
        if ($id['tanggal'] !== '') {
            $date = $id['tanggal'];
        }
        if ($is_placeholder($date) || preg_match('/20\.\./u', $date)) {
            $date = ai_tanggal_indonesia();
        }

        return [
            'left_role' => $left_role,
            'right_role' => $right_role,
            'left_name' => $name_left !== '' ? $name_left : '................................',
            'right_name' => $name_right !== '' ? $name_right : '................................',
            'left_nip' => $nip_left !== '' ? $nip_left : '-',
            'right_nip' => $nip_right !== '' ? $nip_right : '-',
            'place' => $place,
            'date' => $date,
            'madrasah' => $id['madrasah'],
        ];
    }
}

if (!function_exists('ai_signature_canonical_text')) {
    // Teks tanda tangan baku (2 kolom) untuk disimpan ke dokumen.
    function ai_signature_canonical_text(array $identity = []): string {
        $d = ai_signature_parse([], $identity);
        $date_line = trim(($d['place'] !== '' ? $d['place'] . ', ' : '') . $d['date']);
        return 'Mengetahui,                                 ' . $date_line . "\n"
            . 'Kepala Sekolah                              Guru Mata Pelajaran' . "\n"
            . '( ' . $d['left_name'] . ' )            ( ' . $d['right_name'] . ' )' . "\n"
            . 'NIP. ' . $d['left_nip'] . '       NIP/NUPTK. ' . $d['right_nip'];
    }
}

if (!function_exists('ai_rewrite_signature_block')) {
    // Ganti blok tanda tangan lama/placeholder dengan blok baku berisi identitas resmi.
    function ai_rewrite_signature_block(string $text, array $identity = []): string {
        if ($text === '' || (stripos($text, 'Mengetahui') === false && stripos($text, 'Guru Mata Pelajaran') === false)) {
            return $text;
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $out = [];
        $done = false;
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $t = trim((string)$lines[$i]);
            if (!$done && ai_signature_block_start($t)) {
                $block = ai_signature_collect($lines, $i);
                if (!empty($block)) {
                    $out[] = ai_signature_canonical_text($identity);
                    $i += count($block) - 1;
                    $done = true;
                    continue;
                }
            }
            $out[] = $lines[$i];
        }
        return implode("\n", $out);
    }
}

if (!function_exists('ai_remove_signature_block')) {
    // Hapus blok tanda tangan (dipakai agar tanda tangan hanya sekali di akhir dokumen).
    function ai_remove_signature_block(string $text): string {
        if ($text === '') {
            return '';
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $out = [];
        $n = count($lines);
        for ($i = 0; $i < $n; $i++) {
            $t = trim((string)$lines[$i]);
            if (preg_match('/^(?:Lembar\s+Pengesahan|Pengesahan)\b/iu', $t) || ai_signature_block_start($t)) {
                $block = ai_signature_collect($lines, $i);
                if (!empty($block)) {
                    while (!empty($out) && (preg_match('/^[=\-_]{3,}$/u', trim((string)end($out))) || trim((string)end($out)) === '')) {
                        array_pop($out);
                    }
                    $i += count($block) - 1;
                    continue;
                }
            }
            $out[] = $lines[$i];
        }
        return rtrim(implode("\n", $out));
    }
}

if (!function_exists('ai_signature_html')) {
    function ai_signature_html(array $block, array $identity = [], bool $is_pdf = false): string {
        $d = ai_signature_parse($block, $identity);
        $fs = $is_pdf ? '10pt' : '14px';
        $lh = $is_pdf ? '1.45' : '1.7';
        $date_line = trim(($d['place'] !== '' ? $d['place'] . ', ' : '') . $d['date']);
        $cell = function (string $top, string $role, string $name, string $nip_label, string $nip) use ($fs, $lh, $date_line, $d, $is_pdf): string {
            $qr_url = ai_qr_signature_url($name, $role, $date_line, (string)($d['madrasah'] ?? ''), $is_pdf ? 110 : 100);
            $qr_size = $is_pdf ? '62px' : '72px';
            return '<td style="width: 50%; border: none; padding: 0 10px; text-align: center; vertical-align: top; font-size: ' . $fs . '; line-height: ' . $lh . '; color: #111;">'
                . '<div>' . htmlspecialchars($top) . '</div>'
                . '<div style="height: 6px;"></div>'
                . '<div>' . htmlspecialchars($role) . '</div>'
                . '<div style="height: 8px;"></div>'
                . '<img src="' . htmlspecialchars($qr_url) . '" alt="QR ' . htmlspecialchars($name) . '" style="width: ' . $qr_size . '; height: ' . $qr_size . '; display: inline-block;">'
                . '<div style="height: 7px;"></div>'
                . '<div style="font-weight: 700; text-decoration: underline;">( ' . htmlspecialchars($name) . ' )</div>'
                . '<div style="margin-top: 2px;">' . htmlspecialchars($nip_label . ' ' . $nip) . '</div>'
                . '</td>';
        };
        return '<div style="margin-top: 24px; page-break-inside: avoid;">'
            . '<table style="width: 100%; border-collapse: collapse; border: none; margin: 0;">'
            . '<tr>'
            . $cell('Mengetahui,', $d['left_role'], $d['left_name'], 'NIP.', $d['left_nip'])
            . $cell($date_line, $d['right_role'], $d['right_name'], 'NIP/NUPTK.', $d['right_nip'])
            . '</tr></table></div>';
    }
}

if (!function_exists('ai_perangkat_identity_from_row')) {
    // Identitas resmi untuk pratinjau/unduhan dokumen lama.
    function ai_perangkat_identity_from_row(PDO $pdo, array $row): array {
        $prof = function_exists('getSchoolProfile') ? getSchoolProfile($pdo) : [];
        $kepala = trim((string)($prof['nama_kepala'] ?? ''));
        if ($kepala === '') {
            $kepala = trim((string)($prof['kepala_madrasah'] ?? ''));
        }
        $created = trim((string)($row['created_at'] ?? ''));
        $ts = $created !== '' ? strtotime($created) : false;
        return [
            'guru' => trim((string)($row['nama_guru'] ?? '')),
            'nip_guru' => trim((string)($row['nuptk'] ?? '')),
            'kepala_madrasah' => $kepala,
            'nip_kepala' => trim((string)($prof['nip_kepala'] ?? '')),
            'madrasah' => trim((string)($prof['nama_madrasah'] ?? '')),
            'tempat' => trim((string)($prof['tempat_jadwal'] ?? '')),
            'tanggal' => ai_tanggal_indonesia($ts !== false ? $ts : null),
            'mapel' => trim((string)($row['nama_mapel'] ?? '')),
            'kelas' => trim((string)($row['nama_kelas'] ?? '')),
            'fase' => ai_fase_from_kelas(trim((string)($row['nama_kelas'] ?? ''))),
            'semester' => trim((string)($row['semester'] ?? '')),
            'tahun_ajaran' => trim((string)($row['tahun_ajaran'] ?? '')),
        ];
    }
}

if (!function_exists('ai_numbered_label_items')) {
    // Aturan tunggal numbering untuk semua bab/section.
    // Jangan ubah baris yang memiliki pemisah vertikal (|) menjadi tabel horizontal.
    function ai_numbered_label_items(string $line): ?array
    {
        $line = trim($line);
        if ($line === '' || strpos($line, ':') === false || strpos($line, '|') !== false) {
            return null;
        }

        $prefix = '';
        $body = $line;
        if (preg_match('/^([-*â€¢])\s+(.*)$/u', $line, $pm)) {
            $prefix = $pm[1];
            $body = $pm[2];
        }

        $marker = '(?:\d{1,2}[\.\)]|[a-zA-Z][\.\)]|\(\d{1,2}\)|\([a-zA-Z]\))';
        if (!preg_match('/^(.+?):\s*(' . $marker . '\s.*)$/us', $body, $m)) {
            return null;
        }
        $label = trim($m[1]);
        $content = trim($m[2]);
        if ($label === '' || $content === '') {
            return null;
        }
        if (!preg_match('/^' . $marker . '\s+/u', $content)) {
            return null;
        }

        $chunks = preg_split('/\s*[|;]\s*(?=' . $marker . '\s)|\s*,\s*(?=' . $marker . '\s)/u', $content);
        $items = [];
        foreach ((array)$chunks as $chunk) {
            $chunk = trim((string)$chunk);
            if ($chunk === '') continue;
            $sub = preg_split('/\s+(?=' . $marker . '\s)/u', $chunk);
            foreach ((array)$sub as $s) {
                $s = trim((string)$s);
                if ($s !== '') $items[] = $s;
            }
        }

        if (count($items) < 2) {
            return null;
        }
        foreach ($items as $it) {
            if (!preg_match('/^' . $marker . '\s+/u', $it)) {
                return null;
            }
        }

        return ['prefix' => $prefix, 'label' => $label, 'items' => $items];
    }
}

if (!function_exists('ai_fix_asesmen_question_types')) {
    // Perbaiki label jenis soal pada bagian "Tes Tertulis" perangkat.
    // Soal PG/Pilihan Ganda WAJIB punya opsi A-D. Bila tidak ada opsi
    // (mis. kalimat rumpang "...") maka jenisnya adalah Isian Singkat.
    function ai_fix_asesmen_question_types(string $text): string
    {
        if ($text === '' || stripos($text, 'Tes Tertulis') === false) {
            return $text;
        }

        $lines = preg_split('/\r\n|\r|\n/', $text);
        $n = count($lines);
        $option_re = '/\bA[\.\)]\s+\S/u';

        for ($i = 0; $i < $n; $i++) {
            if (stripos($lines[$i], 'Tes Tertulis') === false) {
                continue;
            }

            // Tentukan akhir blok Tes Tertulis (heading bagian berikutnya).
            $end = $n;
            for ($j = $i + 1; $j < $n; $j++) {
                $tj = trim($lines[$j]);
                if ($tj === '') continue;
                if (preg_match('/^[A-Z][\.\)]\s+\S/u', $tj) && stripos($tj, 'TES TERTULIS') === false) {
                    $end = $j;
                    break;
                }
                if (preg_match('/^2\.\s*KEGIATAN\s+PENGAYAAN/iu', $tj)) {
                    $end = $j;
                    break;
                }
            }

            $item_count = 0;
            for ($j = $i; $j < $end; $j++) {
                if (preg_match('/^\s*(?:[-*â€¢]\s*)?\d+[\.\)]\s*\S/u', trim($lines[$j]))) {
                    $item_count++;
                }
            }
            // Blok hanya berisi ringkasan (tanpa butir soal) â†’ jangan diubah.
            if ($item_count < 2) {
                $i = $end - 1;
                continue;
            }

            // 1) Ubah label PG tanpa opsi A-D menjadi Isian Singkat.
            for ($j = $i; $j < $end; $j++) {
                $t = trim($lines[$j]);
                if ($t === '') continue;

                $window = $t;
                for ($k = $j + 1; $k <= min($j + 2, $end - 1); $k++) {
                    $window .= ' ' . trim($lines[$k]);
                }
                $has_options = true;
                foreach (['A', 'B', 'C', 'D'] as $opt) {
                    if (!preg_match('/\b' . $opt . '[\.\)]\s+\S/u', $window)) {
                        $has_options = false;
                        break;
                    }
                }
                if ($has_options) {
                    continue;
                }

                $is_item = (bool)preg_match('/^\s*(?:[-*â€¢]\s*)?\d+[\.\)]\s*/u', $t);
                $has_tag = (bool)preg_match('/\((?:PG|Pilihan\s+Ganda)\)/iu', $t);
                if (!$is_item && !$has_tag) {
                    continue;
                }
                // Hanya soal berkalimat rumpang yang salah label. Daftar kisi-kisi
                // topik PG (tanpa opsi karena ringkas) tidak boleh diubah.
                $blank_scope = $t;
                $next_line = trim($lines[$j + 1] ?? '');
                if ($next_line !== '' && !preg_match('/^(?:[-*â€¢]\s*)?(?:\d+[\.\)]|[A-Z][\.\)])\s+/u', $next_line)) {
                    $blank_scope .= ' ' . $next_line;
                }
                if (!ai_soal_has_blank($blank_scope)) {
                    continue;
                }

                $new_line = preg_replace('/\((?:PG|Pilihan\s+Ganda)\)/iu', '(Isian Singkat)', $lines[$j]);
                $new_line = preg_replace('/(\d+[\.\)]\s*)(?:PG|Pilihan\s+Ganda)(\s*[:\-])/iu', '$1Isian Singkat$2', $new_line);
                $new_line = preg_replace('/\((?:Uraikan)\)/iu', '(Uraian)', $new_line);
                $lines[$j] = $new_line;
            }

            $block_text = implode("\n", array_slice($lines, $i, $end - $i));
            $n_pg = preg_match_all('/\((?:PG|Pilihan\s+Ganda)\)/iu', $block_text)
                + preg_match_all('/^\s*(?:[-*â€¢]\s*)?\d+[\.\)]\s*(?:PG|Pilihan\s+Ganda)\s*[:\-]/imu', $block_text);
            $n_isian = preg_match_all('/\(Isian\s+Singkat\)/iu', $block_text)
                + preg_match_all('/^\s*(?:[-*â€¢]\s*)?\d+[\.\)]\s*Isian\s+Singkat\s*[:\-]/imu', $block_text);
            $n_uraian = preg_match_all('/\(Uraian\)/iu', $block_text)
                + preg_match_all('/^\s*(?:[-*â€¢]\s*)?\d+[\.\)]\s*Uraian\s*[:\-]/imu', $block_text);

            // 2) Selaraskan judul/bobot di blok bila semua PG berubah jadi isian.
            if ($n_pg === 0 && $n_isian > 0) {
                for ($j = $i; $j < $end; $j++) {
                    $lines[$j] = preg_replace('/\bPilihan\s+Ganda\b/iu', 'Isian Singkat', $lines[$j]);
                    $lines[$j] = preg_replace('/\bPG\b/i', 'Isian Singkat', $lines[$j]);
                }
            } elseif ($n_pg > 0) {
                // Ada PG valid: pastikan label "Uraikan" konsisten.
                for ($j = $i; $j < $end; $j++) {
                    $lines[$j] = preg_replace('/\((?:Uraikan)\)/iu', '(Uraian)', $lines[$j]);
                }
            }

            $i = $end - 1;
        }

        return implode("\n", $lines);
    }
}

if (!function_exists('ai_asesmen_missing_options')) {
    // Deteksi soal PG/PGK pada blok "Tes Tertulis" yang tidak disertai opsi A-D.
    // Dipakai untuk memicu penulisan ulang agar guru benar-benar mendapat pilihan jawaban.
    function ai_asesmen_missing_options(string $text): bool
    {
        if ($text === '' || stripos($text, 'Tes Tertulis') === false) {
            return false;
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $n = count($lines);
        $in_block = false;
        $block_start = null;
        $block_end = $n;
        for ($i = 0; $i < $n; $i++) {
            $t = trim($lines[$i]);
            if (stripos($t, 'Tes Tertulis') !== false) {
                $in_block = true;
                $block_start = $i + 1;
                continue;
            }
            if (!$in_block) {
                continue;
            }
            if ($t === '') {
                continue;
            }
            // Blok berakhir pada heading bagian berikutnya (J., K., dst.) atau sub-bagian pengayaan.
            if (preg_match('/^[A-Z][\.\)]\s+\S/u', $t)
                && !preg_match('/^(?:[A-E])[\.\)]\s+/iu', $t)
                && !preg_match('/^(?:PG|PGK|Pilihan)/iu', $t)) {
                $block_end = $i;
                break;
            }
            if (preg_match('/^2\.\s*KEGIATAN\s+PENGAYAAN/iu', $t)) {
                $block_end = $i;
                break;
            }
            $is_pg = (bool)preg_match('/\((?:PG|Pilihan\s+Ganda)\)/iu', $t)
                || (bool)preg_match('/^\s*(?:[-*â€¢]\s*)?\d+[\.\)]\s*(?:PG|Pilihan\s+Ganda)\b/iu', $t);
            $is_pgk = (bool)preg_match('/\((?:PGK|Pilihan\s+Ganda\s+Kompleks)\)/iu', $t)
                || (bool)preg_match('/^\s*(?:[-*â€¢]\s*)?\d+[\.\)]\s*(?:PGK|Pilihan\s+Ganda\s+Kompleks)\b/iu', $t);
            if (!$is_pg && !$is_pgk) {
                continue;
            }
            $window = $t;
            for ($k = $i + 1; $k <= min($i + 5, $n - 1); $k++) {
                $window .= ' ' . trim($lines[$k]);
            }
            $has = true;
            foreach (['A', 'B', 'C', 'D'] as $opt) {
                if (!preg_match('/\b' . $opt . '[\.\)]\s+\S/u', $window)) {
                    $has = false;
                    break;
                }
            }
            if (!$has) {
                return true;
            }
        }
        // Fallback: blok hanya berisi kisi-kisi/tabel (menyebut Pilihan Ganda)
        // tetapi tidak ada opsi A-D sama sekali.
        if ($block_start !== null && $block_end > $block_start) {
            $block = implode("\n", array_slice($lines, $block_start, $block_end - $block_start));
            $mentions_pg = (bool)preg_match('/Pilihan\s+Ganda|\bPG\b|\bPGK\b/iu', $block);
            $has_opt = (bool)preg_match('/\bA[\.\)]\s+\S[\s\S]*?\bB[\.\)]\s+\S/iu', $block);
            if ($mentions_pg && !$has_opt) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('ai_soal_has_options')) {
    // Butir punya opsi A-D/E nyata (array opsi, daftar opsi, JSON, atau inline di teks pertanyaan)?
    function ai_soal_has_options(array $it): bool
    {
        $ops = $it['opsi'] ?? ($it['pilihan_jawaban'] ?? []);
        if (is_string($ops)) {
            $decoded = json_decode($ops, true);
            $ops = is_array($decoded) ? $decoded : [];
        }
        if (is_array($ops)) {
            $n = 0;
            foreach (['A', 'B', 'C', 'D', 'E'] as $k) {
                if (trim((string)($ops[$k] ?? $ops[strtolower($k)] ?? '')) !== '') {
                    $n++;
                }
            }
            if ($n >= 2) {
                return true;
            }
            // Bentuk daftar: ["opsi A","opsi B","opsi C","opsi D"].
            $vals = [];
            foreach ($ops as $v) {
                if (is_scalar($v) && trim((string)$v) !== '') {
                    $vals[] = trim((string)$v);
                }
            }
            if (count($vals) >= 2) {
                return true;
            }
        }
        $q = (string)($it['pertanyaan'] ?? '');
        return (bool)preg_match('/\bA[\.\)]\s+\S[\s\S]*?\bB[\.\)]\s+\S/u', $q);
    }
}

if (!function_exists('ai_soal_has_blank')) {
    // Butir berupa kalimat rumpang (titik-titik / garis bawah / elipsis)?
    function ai_soal_has_blank(string $q): bool
    {
        return (bool)preg_match('/\.{3,}|_{3,}|\x{2026}/u', $q);
    }
}

if (!function_exists('ai_soal_has_pairs')) {
    // Butir menjodohkan: tabel pasangan kiri-kanan minimal 2 baris valid.
    function ai_soal_has_pairs(array $it): bool
    {
        $t = $it['tabel'] ?? [];
        if (!is_array($t)) {
            return false;
        }
        $n = 0;
        foreach ($t as $r) {
            if (!is_array($r)) {
                continue;
            }
            if (trim((string)($r['kanan'] ?? '')) !== '') {
                $n++;
            }
        }
        return $n >= 2;
    }
}

if (!function_exists('ai_soal_shape')) {
    // Bentuk soal sesungguhnya menurut isi butir.
    // Urutan prioritas: Menjodohkan > Pilihan Ganda > Isian Singkat > Uraian.
    function ai_soal_shape(array $it): string
    {
        if (ai_soal_has_pairs($it)) {
            return 'Menjodohkan';
        }
        if (ai_soal_has_options($it)) {
            $kunci = strtoupper((string)($it['kunci'] ?? ($it['jawaban_benar'] ?? '')));
            $n = preg_match_all('/[A-E]/', $kunci);
            return $n >= 2 ? 'Pilihan Ganda Kompleks' : 'Pilihan Ganda';
        }
        if (ai_soal_has_blank((string)($it['pertanyaan'] ?? ''))) {
            return 'Isian Singkat';
        }
        return 'Uraian';
    }
}

if (!function_exists('ai_coerce_soal_bentuk')) {
    // Paksa label "bentuk" sesuai isi butir. Label AI yang ngawur ditimpa,
    // mis. soal titik-titik berlabel "Pilihan Ganda" menjadi "Isian Singkat".
    function ai_coerce_soal_bentuk(array $it, string $requested = ''): string
    {
        $allow = ['Pilihan Ganda', 'Pilihan Ganda Kompleks', 'Menjodohkan', 'Isian Singkat', 'Uraian'];
        $detected = ai_soal_shape($it);
        if (!in_array($requested, $allow, true) || $requested === '') {
            return $detected;
        }
        if ($detected === 'Menjodohkan') {
            return 'Menjodohkan';
        }
        if ($detected === 'Pilihan Ganda' || $detected === 'Pilihan Ganda Kompleks') {
            return $detected;
        }
        // Tanpa opsi: permintaan PG/PGK tidak sah.
        if ($requested === 'Pilihan Ganda' || $requested === 'Pilihan Ganda Kompleks') {
            return $detected;
        }
        return $detected;
    }
}

if (!function_exists('ai_soal_sync_kunci')) {
    // Pastikan kunci + pembahasan terisi untuk semua jenis soal.
    // Menjodohkan: turunkan kunci dari pasangan tabel. Bila salah satu kosong,
    // gunakan field lain sebagai sumber agar kunci tidak hilang.
    function ai_soal_sync_kunci(array $it): array
    {
        $kunci = trim((string)($it['kunci'] ?? ($it['jawaban_benar'] ?? '')));
        $bahas = trim((string)($it['pembahasan'] ?? ''));
        $bentuk = (string)($it['bentuk'] ?? '');

        if ($bentuk === 'Menjodohkan' && $kunci === '' && !empty($it['tabel']) && is_array($it['tabel'])) {
            $pairs = [];
            foreach ($it['tabel'] as $tr) {
                if (!is_array($tr)) {
                    continue;
                }
                if (trim((string)($tr['kanan'] ?? '')) === '') {
                    continue;
                }
                $pairs[] = (int)($tr['no'] ?? 0) . '-' . strtoupper(trim((string)($tr['huruf'] ?? '')));
            }
            if ($pairs) {
                $kunci = implode(', ', $pairs);
            }
        }
        if ($kunci === '' && $bahas !== '') {
            $kunci = $bahas;
        }
        if ($bahas === '' && $kunci !== '') {
            $bahas = 'Kunci: ' . $kunci;
        }
        return [$kunci, $bahas];
    }
}

if (!function_exists('ai_soal_normalize_bobot')) {
    // Skala bobot seluruh butir agar total tepat $target (default 100).
    // Bobot relatif dari model dipertahankan; tiap butir minimal 1.
    function ai_soal_normalize_bobot(array $soal, int $target = 100): array
    {
        $n = count($soal);
        if ($n === 0) {
            return $soal;
        }
        $raws = [];
        $sum = 0.0;
        foreach ($soal as $i => $it) {
            $b = (float)($it['bobot'] ?? 0);
            if ($b <= 0) {
                $b = 1.0;
            }
            $raws[$i] = $b;
            $sum += $b;
        }
        $floor = [];
        $frac = [];
        $total = 0;
        foreach ($raws as $i => $r) {
            $exact = ($sum > 0 ? $r / $sum : 1 / $n) * $target;
            $f = (int)floor($exact);
            if ($f < 1) {
                $f = 1;
            }
            $floor[$i] = $f;
            $frac[$i] = $exact - $f;
            $total += $f;
        }
        $diff = $target - $total;
        $guard = 0;
        while ($diff !== 0 && $guard++ < 5000) {
            if ($diff > 0) {
                arsort($frac);
                $added = false;
                foreach ($frac as $i => $f) {
                    if ($diff <= 0) {
                        break;
                    }
                    $floor[$i]++;
                    $diff--;
                    $frac[$i] = -1.0;
                    $added = true;
                }
                if (!$added) {
                    break;
                }
            } else {
                arsort($floor);
                $taken = false;
                foreach ($floor as $i => $v) {
                    if ($diff >= 0) {
                        break;
                    }
                    if ($v > 1) {
                        $floor[$i]--;
                        $diff++;
                        $taken = true;
                    }
                }
                if (!$taken) {
                    break;
                }
            }
        }
        foreach ($soal as $i => &$it) {
            if (is_array($it)) {
                $it['bobot'] = $floor[$i] ?? 1;
            }
        }
        unset($it);
        return $soal;
    }
}

if (!function_exists('ai_fix_placeholder_tables')) {
    // AI kadang menulis header tabel sebagai teks instruksi, contoh:
    //   "- Tabel: No | Nama Murid | Indikator Belum Tuntas | ... | Hasil"
    // tanpa baris data. Fungsi ini mengubah baris placeholder menjadi tabel sungguhan
    // (header + satu baris kosong siap diisi) agar tidak muncul sebagai teks di preview.
    function ai_fix_placeholder_tables(string $text): string
    {
        if ($text === '' || strpos($text, '|') === false) {
            return $text;
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        if (!is_array($lines)) {
            return $text;
        }
        $n = count($lines);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $raw = $lines[$i];
            $t = trim($raw);
            $is_label = (bool)preg_match(
                '/^[\s\-â€¢*]*(?:Tabel(?:\s+Program)?(?:\s+(?:Remedial|Pengayaan))?|Table)\s*[:\-]\s*(.*)$/iu',
                $t,
                $m
            );
            if ($is_label && strpos($m[1], '|') !== false) {
                $header = trim($m[1]);
                // Buang titik penutup kalimat pada sel terakhir ("Hasil." -> "Hasil").
                $header = preg_replace('/\.\s*$/u', '', $header);
                // Pisahkan dari tabel sebelumnya agar tidak menyatu saat label dibuang.
                $out[] = '';
                $out[] = $header;
                // Apakah baris data pipe menyusul? Jika ya, jangan sisipkan baris kosong.
                $j = $i + 1;
                while ($j < $n && trim($lines[$j]) === '') {
                    $j++;
                }
                $has_rows = false;
                if ($j < $n) {
                    $nt = trim($lines[$j]);
                    if (strpos($nt, '|') !== false
                        && !preg_match('/^(?:[-*â€¢]\s+|\d+[\.\)]\s+)/u', $nt)
                        && !preg_match('/^[A-Z]\.\s/', $nt)) {
                        $has_rows = true;
                    }
                }
                if (!$has_rows) {
                    $ncol = max(2, count(explode('|', $header)));
                    $cells = [];
                    for ($c = 0; $c < $ncol; $c++) {
                        $cells[] = ($c === 0) ? '1' : '....';
                    }
                    $out[] = implode(' | ', $cells);
                }
                continue;
            }
            // Baris label saja ("- Tabel Program Remedial:", "- Tabel Refleksi Murid:")
            // yang diikuti tabel pipe nyata: buang labelnya agar tidak muncul sebagai teks.
            if (preg_match('/^[\s\-â€¢*]*(?:Tabel|Table)\b/iu', $t) && strpos($t, '|') === false) {
                $j = $i + 1;
                while ($j < $n && trim($lines[$j]) === '') {
                    $j++;
                }
                if ($j < $n) {
                    $nt = trim($lines[$j]);
                    if (strpos($nt, '|') !== false
                        && !preg_match('/^(?:[-*â€¢]\s+|\d+[\.\)]\s+)/u', $nt)
                        && !preg_match('/^[A-Z]\.\s/', $nt)) {
                        // Sisipkan baris kosong agar dua tabel tidak menyatu.
                        $out[] = '';
                        continue;
                    }
                }
            }
            $out[] = $raw;
        }
        return implode("\n", $out);
    }
}

if (!function_exists('ai_format_cp_html')) {
    // Format teks CP (satu paragraf panjang) menjadi tabel butir yang rapi.
    // Struktur: kalimat pembuka + tabel No | Butir CP, dengan nomor butir asli
    // (mis. 2.1 / 2.2) dipertahankan agar tetap sesuai dokumen resmi.
    function ai_format_cp_html(string $raw, bool $is_pdf = false): string {
        $raw = trim(ai_normalize_escaped_text($raw));
        if ($raw === '') return '';

        $text = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $raw);
        $text = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}]/u', '', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = trim($text);

        $intro = '';
        // Pisahkan kalimat pembuka "Pada akhir fase ... sebagai berikut." dari butir CP.
        if (preg_match('/^(Pada akhir[^.]{0,240}?\.)\s*(.*)$/isu', $text, $m)) {
            $intro = trim((string)$m[1]);
            $text = trim((string)$m[2]);
        }
        if ($intro === '' && preg_match('/^(.*?)(?=(?<![\d.])\d{1,2}\.\d{1,2}\.?\s|[●•])/u', $text, $m)) {
            $intro = trim((string)$m[1]);
            $text = trim(mb_substr($text, mb_strlen((string)$m[1])));
        }

        // Data lama menyimpan CP sebagai daftar "Bab 1: ... Bab 2: ..." dalam satu baris.
        $text = preg_replace('/\s*(?=Bab\s+\d+\s*:)/iu', "\n", $text) ?? $text;

        // Tandai butir bernomor dan bullet agar bisa dipecah menjadi baris tabel.
        $text = preg_replace('/(?<![\d.])(\d{1,2}\.\d{1,2}\.?)\s*/u', "\n@@$1@@ ", $text) ?? $text;
        $text = preg_replace('/\s*[●•]\s*/u', "\n@@B@@ ", $text) ?? $text;

        $items = [];
        $cur_sec = '';
        $cur_text = '';
        foreach (preg_split('/\n+/', $text) ?: [] as $chunk) {
            $chunk = trim((string)$chunk);
            if ($chunk === '') continue;
            if (preg_match('/^@@([^@]+)@@\s*(.*)$/su', $chunk, $mm)) {
                if ($cur_text !== '') {
                    $items[] = ['sec' => $cur_sec, 'text' => trim($cur_text, " \t\n\r\0\x0B.;")];
                    $cur_text = '';
                }
                if ($mm[1] !== 'B') $cur_sec = trim((string)$mm[1]);
                $chunk = trim((string)$mm[2]);
            }
            if ($chunk === '') continue;
            if ($cur_text !== '') $cur_text .= ' ';
            $cur_text .= $chunk;
        }
        if ($cur_text !== '') {
            $items[] = ['sec' => $cur_sec, 'text' => trim($cur_text, " \t\n\r\0\x0B.;")];
        }

        if (!$items) {
            $style = $is_pdf
                ? 'margin:0;font-size:10pt;line-height:1.45;color:#111;'
                : 'margin:0;font-size:14px;line-height:1.7;color:#1e293b;';
            return '<p style="' . $style . '">' . nl2br(htmlspecialchars($text !== '' ? $text : $raw)) . '</p>';
        }

        $font = $is_pdf ? '8.8pt' : '13px';
        $pad = $is_pdf ? '4px 6px' : '8px 10px';
        $html = '';
        if ($intro !== '') {
            $lead_style = $is_pdf
                ? 'margin:0 0 6px;font-size:10pt;line-height:1.45;color:#111;'
                : 'margin:0 0 10px;font-size:13.5px;line-height:1.6;color:#334155;';
            $html .= '<p style="' . $lead_style . '">' . htmlspecialchars($intro) . '</p>';
        }
        $wrap = $is_pdf ? '' : '<div style="width:100%;overflow-x:auto;">';
        $html .= $wrap . '<table style="width:100%;border-collapse:collapse;font-size:' . $font . ';">'
            . '<thead><tr>'
            . '<th style="border:1px solid #cbd5e1;background:#f1f5f9;padding:' . $pad . ';width:44px;text-align:center;color:#0f172a;">No</th>'
            . '<th style="border:1px solid #cbd5e1;background:#f1f5f9;padding:' . $pad . ';text-align:left;color:#0f172a;">Butir Capaian Pembelajaran</th>'
            . '</tr></thead><tbody>';
        foreach ($items as $i => $item) {
            $badge = '';
            if ($item['sec'] !== '') {
                $badge = '<span style="display:inline-block;min-width:34px;margin-right:6px;padding:1px 6px;border-radius:4px;background:#e0e7ff;color:#3730a3;font-weight:700;font-size:' . ($is_pdf ? '8pt' : '11.5px') . ';">' . htmlspecialchars((string)$item['sec']) . '</span>';
            }
            $html .= '<tr>'
                . '<td style="border:1px solid #cbd5e1;padding:' . $pad . ';text-align:center;vertical-align:top;color:#334155;">' . ($i + 1) . '</td>'
                . '<td style="border:1px solid #cbd5e1;padding:' . $pad . ';vertical-align:top;line-height:1.6;color:#1e293b;">' . $badge . htmlspecialchars((string)$item['text']) . '</td>'
                . '</tr>';
        }
        $html .= '</tbody></table>' . ($is_pdf ? '' : '</div>');
        return $html;
    }
}

if (!function_exists('ai_format_perangkat_html')) {
    // Format teks isi_dokumen perangkat menjadi HTML terstruktur rapi (heading, sub-heading, tabel pipe, box gambar)
    function ai_format_perangkat_html(string $raw, bool $is_pdf = false, array $identity = [], string $jenis_perangkat = ''): string {
        $is_lkpd = (stripos($jenis_perangkat, 'lkpd') !== false || stripos($jenis_perangkat, 'lembar kerja') !== false);
        $raw = ai_apply_identity_placeholders($raw, $identity);
        $raw = trim(ai_fix_placeholder_tables(ai_normalize_langkah_tables(ai_normalize_escaped_text($raw))));
        
        // Pecah baris Sarana & Prasarana serta Model Pembelajaran yang digabung pakai pipa (|)
        // menjadi baris baru (vertical list). Diproses PER BARIS agar regex tidak
        // menyeberangi baris baru dan merusak header tabel (mis. "No | Pertemuan | ...").
        $raw = preg_replace_callback('/^.*$/mu', function ($m) {
            $line = $m[0];
            if (strpos($line, '|') === false) return $line;
            if (preg_match('/^\s*(?:- (?:Materi Pokok|Alat dan Bahan|Media Pembelajaran|Sumber Belajar|Model & Pendekatan|Metode|Teknik|Strategi Pembelajaran Berdiferensiasi)\b|\d+\.\s|[a-z]\.\s)/u', $line)) {
                return preg_replace('/\s*\|\s*/u', "\n   ", $line);
            }
            return $line;
        }, $raw);
        if ($is_lkpd) {
            $raw = ai_remove_signature_block($raw);
        }
        $raw = ai_fix_asesmen_question_types($raw);
        if ($raw === '') return '(kosong)';

        $lines = preg_split('/\r\n|\r|\n/', $raw);
        $out = [];
        $table_buffer = [];

        $flush_table = function() use (&$out, &$table_buffer, $is_pdf) {
            if (empty($table_buffer)) return;
            $max_c = 0;
            $clean_rows = [];
            foreach ($table_buffer as $r) {
                $cols = array_map('trim', explode('|', $r));
                if (isset($cols[0]) && $cols[0] === '') array_shift($cols);
                if (isset($cols[count($cols)-1]) && $cols[count($cols)-1] === '') array_pop($cols);
                if (empty($cols)) continue;
                $is_sep = true;
                foreach ($cols as $c) {
                    if (!preg_match('/^:?-+:?$/', $c)) { $is_sep = false; break; }
                }
                if ($is_sep) continue;
                if (count($cols) > $max_c) $max_c = count($cols);
                $clean_rows[] = $cols;
            }

            if (empty($clean_rows)) {
                $table_buffer = [];
                return;
            }

            // Jaga-jaga: baris sangat panjang (mis. newline hilang dari AI) jangan dijadikan tabel raksasa.
            $too_wide = false;
            foreach ($clean_rows as $cols) {
                if (strlen(implode(' | ', $cols)) > 1500) { $too_wide = true; break; }
            }
            if ($too_wide) {
                foreach ($clean_rows as $cols) {
                    $p_style = $is_pdf
                        ? 'margin-bottom: 4px; line-height: 1.45; font-size: 10pt; color: #111;'
                        : 'margin-bottom: 8px; line-height: 1.7; font-size: 14px; color: #1e293b;';
                    $out[] = '<p style="' . $p_style . '">' . nl2br(htmlspecialchars(implode(' | ', $cols))) . '</p>';
                }
                $table_buffer = [];
                return;
            }

            // Samakan jumlah kolom setiap baris agar tabel tidak bergerigi.
            foreach ($clean_rows as $ri => $cols) {
                while (count($clean_rows[$ri]) < $max_c) {
                    $clean_rows[$ri][] = '';
                }
            }

            $fsize = $is_pdf ? ($max_c > 7 ? '7.5pt' : '8.5pt') : ($max_c > 7 ? '11px' : '13px');
            $pad   = $is_pdf ? ($max_c > 7 ? '3px 4px' : '4px 6px') : ($max_c > 7 ? '5px 7px' : '8px 10px');
            $wrap_open = $is_pdf ? '' : '<div style="width:100%;overflow-x:auto;margin:12px 0;">';
            $wrap_close = $is_pdf ? '' : '</div>';

            $table_style = 'width: 100%; border-collapse: collapse; margin: 6px 0; font-size: ' . $fsize . '; table-layout: auto; word-wrap: break-word;';
            $t = $wrap_open . '<table style="' . $table_style . '">';
            $first = true;
            foreach ($clean_rows as $cols) {
                $tag = $first ? 'th' : 'td';
                $th_style = $is_pdf
                    ? 'border: 1px solid #555; background: #e2e8f0; font-weight: bold; padding: ' . $pad . '; text-align: center;'
                    : 'border: 1px solid #cbd5e1; background: #f1f5f9; font-weight: 700; padding: ' . $pad . '; color: #0f172a; text-align: center;';
                $td_style = $is_pdf
                    ? 'border: 1px solid #555; background: #fff; padding: ' . $pad . ';'
                    : 'border: 1px solid #cbd5e1; background: #fff; padding: ' . $pad . '; color: #1e293b;';
                $style = $first ? $th_style : $td_style;

                $t .= '<tr>';
                foreach ($cols as $ci => $c) {
                    $align = ($first || $ci === 0 || preg_match('/^\d+(\s*JP)?$/i', $c) || $c === '-') ? 'text-align: center;' : 'text-align: left;';
                    $t .= '<' . $tag . ' style="' . $style . ' ' . $align . '">' . htmlspecialchars($c) . '</' . $tag . '>';
                }
                $t .= '</tr>';
                $first = false;
            }
            $t .= '</table>' . $wrap_close;
            $out[] = $t;
            $table_buffer = [];
        };

        for ($li = 0, $line_count = count($lines); $li < $line_count; $li++) {
            $line = $lines[$li];
            $trimmed = trim($line);
            $is_list_pipe = (bool)preg_match('/^(?:[-*â€¢]\s+|\d+[\.\)]\s+)/u', $trimmed);
            if (strpos($trimmed, '|') !== false && !preg_match('/^[A-Z]\./', $trimmed) && !$is_list_pipe) {
                $table_buffer[] = $trimmed;
                continue;
            } else {
                $flush_table();
            }

            // Blok tanda tangan: render 2 kolom rapi (kepala kiri, guru kanan) - kecuali LKPD.
            if (!$is_lkpd && ai_signature_block_start($trimmed, $is_lkpd)) {
                $block = ai_signature_collect($lines, $li);
                if (!empty($block)) {
                    $out[] = ai_signature_html($block, $identity, $is_pdf);
                    $li += count($block) - 1;
                    continue;
                }
            }

            // Baris identitas "Label : Nilai" â†’ tabel agar titik dua sejajar.
            $id_pair = ai_identity_colon_pair($trimmed, $identity);
            if ($id_pair !== null) {
                $id_pairs = [$id_pair];
                $j = $li + 1;
                while ($j < $line_count) {
                    $next_line = trim($lines[$j]);
                    if ($next_line === '') {
                        $k = $j + 1;
                        while ($k < $line_count && trim($lines[$k]) === '') {
                            $k++;
                        }
                        if ($k < $line_count && ai_identity_colon_pair(trim($lines[$k]), $identity) !== null) {
                            $j = $k;
                            continue;
                        }
                        break;
                    }
                    $next_pair = ai_identity_colon_pair($next_line, $identity);
                    if ($next_pair === null) {
                        break;
                    }
                    $id_pairs[] = $next_pair;
                    $j++;
                }
                $out[] = ai_identity_table_html($id_pairs, $is_pdf);
                $li = $j - 1;
                continue;
            }

            // Aturan numbering tunggal: dinonaktifkan sepenuhnya untuk mencegah baris bernomor berubah jadi tabel horizontal.
            /*
            $numbered = ai_numbered_label_items($trimmed);
            if ($numbered !== null) { ... }
            */

            if ($trimmed === '') {
                $out[] = '<div style="height: ' . ($is_pdf ? '6px' : '10px') . ';"></div>';
                continue;
            }

            // Real Image rendering
            if (preg_match('/^\[GAMBAR:\s*(.*?)\]$/i', $trimmed, $m)) {
                $desc = trim($m[1]);
                [$filePath, $svgContent] = ai_resolve_image_file($desc);
                $imgHash = md5($desc);

                if ($is_pdf) {
                    if ($svgContent !== '') {
                        $svgB64 = base64_encode($svgContent);
                        $out[] = '<div style="text-align: center; margin: 12px 0;">'
                            . '<img src="data:image/svg+xml;base64,' . $svgB64 . '" style="width: 520px; max-height: 320px; border-radius: 4px; border: 1px solid #cbd5e1;">'
                            . '<div style="font-size: 8pt; color: #475569; font-style: italic; margin-top: 4px;">Ilustrasi Pembelajaran: ' . htmlspecialchars($desc) . '</div>'
                            . '</div>';
                    } else {
                        $out[] = '<div style="border: 1px solid #d97706; background: #fffbeb; padding: 6px 10px; margin: 8px 0; font-size: 8.5pt; color: #92400e;"><strong>[GAMBAR: ' . htmlspecialchars($desc) . ']</strong></div>';
                    }
                } else {
                    $svgDataUri = 'data:image/svg+xml;charset=utf-8,' . rawurlencode($svgContent);
                    $out[] = '<div class="my-3 text-center p-3 bg-white rounded border" style="max-width: 680px; margin-left: auto; margin-right: auto; box-shadow: 0 2px 8px rgba(0,0,0,0.08);">'
                        . '<img src="' . $svgDataUri . '" alt="' . htmlspecialchars($desc) . '" style="max-width: 100%; height: auto; max-height: 380px; border-radius: 6px; display: block; margin: 0 auto;" />'
                        . '<div class="mt-2 text-muted small font-italic"><i class="fas fa-image mr-1 text-primary"></i>Ilustrasi Pembelajaran Kontekstual: ' . htmlspecialchars($desc) . '</div>'
                        . '</div>';
                }
                continue;
            }

            // Document main title
            if (preg_match('/^(MODUL AJAR|RPP|PROGRAM TAHUNAN|PROGRAM SEMESTER|ALUR TUJUAN|KRITERIA KETERCAPAIAN|RENCANA PELAKSANAAN|SILABUS|JURNAL MENGAJAR|PEMETAAN KOMPETENSI|LEMBAR KERJA|LKPD|PPT|SLIDE|PRESENTASI|POWERPOINT|MATERI KOKURIKULER|KOKURIKULER|PROJEK)/i', $trimmed)) {
                $title_style = $is_pdf
                    ? 'text-align: center; font-size: 14pt; font-weight: bold; margin: 10px 0 6px; color: #000; text-transform: uppercase;'
                    : 'text-align: center; font-size: 18px; font-weight: 800; margin: 16px 0 10px; color: #0f172a; letter-spacing: 0.5px; text-transform: uppercase;';
                $out[] = '<h3 style="' . $title_style . '">' . htmlspecialchars($trimmed) . '</h3>';
                continue;
            }

            // Major Section: A. IDENTITAS ..., B. CAPAIAN ..., etc.
            if (preg_match('/^([A-Z]\.\s+.*)$/', $trimmed, $m)) {
                $sec_style = $is_pdf
                    ? 'font-size: 11pt; font-weight: bold; color: #1e3a8a; border-bottom: 1px solid #93c5fd; padding-bottom: 2px; margin-top: 12px; margin-bottom: 4px; text-transform: uppercase;'
                    : 'font-size: 15px; font-weight: 800; color: #1e3a8a; border-bottom: 2px solid #bfdbfe; padding-bottom: 4px; margin-top: 22px; margin-bottom: 8px; text-transform: uppercase;';
                $out[] = '<h4 style="' . $sec_style . '">' . htmlspecialchars($m[1]) . '</h4>';
                continue;
            }

            // Sub section: 1. Pendahuluan:, 2. Inti:, etc.
            if (preg_match('/^(\d+\.\s+(Pendahuluan|Inti|Penutup|Kegiatan|Pertemuan|Asesmen|Refleksi|Pengayaan|Remedial).*?)$/i', $trimmed, $m)) {
                $subsec_style = $is_pdf
                    ? 'font-size: 10pt; font-weight: bold; color: #0f172a; margin-top: 8px; margin-bottom: 3px;'
                    : 'font-size: 14px; font-weight: 700; color: #0f172a; margin-top: 14px; margin-bottom: 4px;';
                $out[] = '<h5 style="' . $subsec_style . '">' . htmlspecialchars($m[1]) . '</h5>';
                continue;
            }

            // Judul per pertemuan di bagian langkah pembelajaran.
            if (preg_match('/^(Pertemuan|PERTEMUAN)\s+[0-9IVX]+/u', $trimmed)) {
                $pert_style = $is_pdf
                    ? 'font-size: 10.5pt; font-weight: bold; color: #1e3a8a; margin-top: 10px; margin-bottom: 4px;'
                    : 'font-size: 14.5px; font-weight: 800; color: #1e3a8a; margin-top: 16px; margin-bottom: 6px;';
                $out[] = '<h5 style="' . $pert_style . '">' . htmlspecialchars($trimmed) . '</h5>';
                continue;
            }

            // Normal text
            $p_style = $is_pdf
                ? 'margin-bottom: 4px; line-height: 1.45; font-size: 10pt; color: #111;'
                : 'margin-bottom: 8px; line-height: 1.7; font-size: 14px; color: #1e293b;';
            $out[] = '<p style="' . $p_style . '">' . nl2br(htmlspecialchars($trimmed)) . '</p>';
        }
        $flush_table();
        return implode("\n", $out);
    }
}

if (!function_exists('ai_build_perangkat_docx')) {
    // Bangun file Word (.docx) paket OpenXML lengkap (Word 2013-365 compliant, anti-corrupt).
    function ai_build_perangkat_docx(array $dok, array $identity = []): string {
        $esc = function ($s) {
            $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$s);
            return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        };
        $par = function ($text, $bold = false, $size = 22) use ($esc) {
            $b = $bold ? '<w:b/>' : '';
            return '<w:p><w:pPr><w:spacing w:after="120" w:line="240" w:lineRule="auto"/></w:pPr><w:r><w:rPr>' . $b . '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/></w:rPr><w:t xml:space="preserve">' . $esc($text) . '</w:t></w:r></w:p>';
        };
        $sig_par = function ($text, $bold = false, $underline = false, $size = 22) use ($esc) {
            $rpr = ($bold ? '<w:b/>' : '') . ($underline ? '<w:u w:val="single"/>' : '')
                . '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/>';
            return '<w:p><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/><w:jc w:val="center"/></w:pPr>'
                . '<w:r><w:rPr>' . $rpr . '</w:rPr><w:t xml:space="preserve">' . $esc($text) . '</w:t></w:r></w:p>';
        };
        $sig_blank = '<w:p><w:pPr><w:spacing w:after="0" w:line="240" w:lineRule="auto"/><w:jc w:val="center"/></w:pPr></w:p>';
        $id_par = function ($text, $bold = false) use ($esc) {
            $b = $bold ? '<w:b/>' : '';
            return '<w:p><w:pPr><w:spacing w:after="60" w:line="240" w:lineRule="auto"/></w:pPr>'
                . '<w:r><w:rPr>' . $b . '<w:sz w:val="22"/><w:szCs w:val="22"/></w:rPr><w:t xml:space="preserve">' . $esc($text) . '</w:t></w:r></w:p>';
        };
        $id_table = function (array $pairs) use ($id_par): string {
            if (empty($pairs)) {
                return '';
            }
            $xml = '<w:tbl><w:tblPr><w:tblW w:w="16500" w:type="dxa"/><w:tblLayout w:type="fixed"/></w:tblPr>'
                . '<w:tblGrid><w:gridCol w:w="3300"/><w:gridCol w:w="400"/><w:gridCol w:w="12800"/></w:tblGrid>';
            foreach ($pairs as $pair) {
                $xml .= '<w:tr>'
                    . '<w:tc><w:tcPr><w:tcW w:w="3300" w:type="dxa"/></w:tcPr>' . $id_par((string)($pair[0] ?? '')) . '</w:tc>'
                    . '<w:tc><w:tcPr><w:tcW w:w="400" w:type="dxa"/></w:tcPr>' . $id_par(':') . '</w:tc>'
                    . '<w:tc><w:tcPr><w:tcW w:w="12800" w:type="dxa"/></w:tcPr>' . $id_par((string)($pair[1] ?? '')) . '</w:tc>'
                    . '</w:tr>';
            }
            return $xml . '</w:tbl>';
        };
        $embedded_images = [];
        $sig_table = function (array $block) use ($sig_par, $sig_blank, $identity, &$embedded_images): string {
            $d = ai_signature_parse($block, $identity);
            $date_line = trim(($d['place'] !== '' ? $d['place'] . ', ' : '') . $d['date']);
            $cell = function (string $top, string $role, string $name, string $nip_label, string $nip) use ($sig_par, $sig_blank, $date_line, $d, &$embedded_images): string {
                $qr_xml = $sig_blank . $sig_blank;
                $qr_url = ai_qr_signature_url($name, $role, $date_line, (string)($d['madrasah'] ?? ''), 120);
                [$qr_code, $qr_bytes] = ai_http_get($qr_url, [], 15);
                if ($qr_code >= 200 && $qr_code < 300 && strlen($qr_bytes) > 64 && substr($qr_bytes, 0, 4) === "\x89PNG") {
                    $qr_idx = count($embedded_images) + 1;
                    $qr_rid = 'rIdQr' . $qr_idx;
                    $qr_media = 'media/qr' . $qr_idx . '.png';
                    $embedded_images[$qr_media] = ['rid' => $qr_rid, 'data' => $qr_bytes];
                    $qr_xml = '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="40"/></w:pPr><w:r><w:drawing>'
                        . '<wp:inline distT="0" distB="0" distL="0" distR="0" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
                        . '<wp:extent cx="900000" cy="900000"/><wp:docPr id="' . (3000 + $qr_idx) . '" name="QR ' . $qr_idx . '"/>'
                        . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                        . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
                        . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
                        . '<pic:nvPicPr><pic:cNvPr id="0" name="QR ' . $qr_idx . '"/><pic:cNvPicPr/></pic:nvPicPr>'
                        . '<pic:blipFill><a:blip r:embed="' . $qr_rid . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
                        . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="900000" cy="900000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
                        . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>';
                }
                return '<w:tc><w:tcPr><w:tcW w:w="8250" w:type="dxa"/></w:tcPr>'
                    . $sig_par($top)
                    . $sig_blank
                    . $sig_par($role)
                    . $qr_xml
                    . $sig_par('( ' . $name . ' )', true, true)
                    . $sig_par($nip_label . ' ' . $nip)
                    . '</w:tc>';
            };
            return '<w:tbl><w:tblPr><w:tblW w:w="16500" w:type="dxa"/><w:tblLayout w:type="fixed"/></w:tblPr>'
                . '<w:tblGrid><w:gridCol w:w="8250"/><w:gridCol w:w="8250"/></w:tblGrid><w:tr>'
                . $cell('Mengetahui,', $d['left_role'], $d['left_name'], 'NIP.', $d['left_nip'])
                . $cell($date_line, $d['right_role'], $d['right_name'], 'NIP/NUPTK.', $d['right_nip'])
                . '</w:tr></w:tbl><w:p><w:pPr><w:spacing w:after="0"/></w:pPr></w:p>';
        };

        $body = $par($dok['judul'] ?? 'Dokumen Perangkat', true, 28);
        $sub = trim((string)($dok['jenis_perangkat'] ?? ''));
        if (!empty($dok['mapel'])) $sub .= ' â€” ' . $dok['mapel'];
        if (!empty($dok['kelas'])) $sub .= ' (Kelas ' . $dok['kelas'] . ')';
        if ($sub !== '') {
            $body .= $par($sub, false, 22);
        }
        if (!empty($dok['guru'])) {
            $body .= $par('Guru: ' . $dok['guru'], false, 20);
        }

        foreach ([
            'Capaian Pembelajaran (CP)' => $dok['cp'] ?? '',
            'Tujuan Pembelajaran (TP)' => $dok['tp'] ?? '',
            'Materi Pembelajaran' => $dok['materi'] ?? '',
            'Tujuan Pembelajaran Khusus' => $dok['tujuan_pembelajaran'] ?? '',
            'Indikator Ketercapaian' => $dok['indikator'] ?? '',
            'Deskripsi Ringkas' => $dok['deskripsi'] ?? '',
        ] as $label => $val) {
            $val = trim((string)$val);
            if ($val === '' || $val === '-') continue;
            $body .= $par($label, true, 24);
            foreach (preg_split('/\r\n|\r|\n/', $val) as $ln) {
                if (trim($ln) !== '') $body .= $par(trim($ln));
            }
        }

        $body .= $par('ISI DOKUMEN LENGKAP', true, 24);
        $isi_raw = trim(ai_fix_placeholder_tables(ai_normalize_langkah_tables(ai_normalize_escaped_text(ai_apply_identity_placeholders((string)($dok['isi_dokumen'] ?? ''), $identity)))));
        $isi_raw = ai_fix_asesmen_question_types($isi_raw);

        $docx_lines = preg_split('/\r\n|\r|\n/', $isi_raw !== '' ? $isi_raw : '(kosong)');
        $tbl_buf = [];

        $flush_docx_tbl = function() use (&$body, &$tbl_buf, $par) {
            if (empty($tbl_buf)) return;
            $max_c = 0;
            $rows_data = [];
            foreach ($tbl_buf as $r) {
                $cols = array_map('trim', explode('|', $r));
                if (isset($cols[0]) && $cols[0] === '') array_shift($cols);
                if (isset($cols[count($cols)-1]) && $cols[count($cols)-1] === '') array_pop($cols);
                if (empty($cols)) continue;
                $is_sep = true;
                foreach ($cols as $c) {
                    if (!preg_match('/^:?-+:?$/', $c)) { $is_sep = false; break; }
                }
                if ($is_sep) continue;
                if (count($cols) > $max_c) $max_c = count($cols);
                $rows_data[] = $cols;
            }

            $too_wide = false;
            foreach ($rows_data as $cols) {
                if (strlen(implode(' | ', $cols)) > 1500) { $too_wide = true; break; }
            }
            if ($too_wide) {
                foreach ($rows_data as $cols) {
                    $body .= $par(implode(' | ', $cols));
                }
            } elseif ($max_c > 0 && !empty($rows_data)) {
                $total_w = 16500; // total dxa width for Landscape F4
                $col_w = floor($total_w / $max_c);
                $fontSize = ($max_c > 7) ? 17 : 20; // 8.5pt or 10pt

                $tbl_xml = '<w:tbl>'
                    . '<w:tblPr>'
                    . '<w:tblW w:w="' . $total_w . '" w:type="dxa"/>'
                    . '<w:tblBorders>'
                    . '<w:top w:val="single" w:sz="6" w:space="0" w:color="777777"/>'
                    . '<w:left w:val="single" w:sz="6" w:space="0" w:color="777777"/>'
                    . '<w:bottom w:val="single" w:sz="6" w:space="0" w:color="777777"/>'
                    . '<w:right w:val="single" w:sz="6" w:space="0" w:color="777777"/>'
                    . '<w:insideH w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
                    . '<w:insideV w:val="single" w:sz="4" w:space="0" w:color="CCCCCC"/>'
                    . '</w:tblBorders>'
                    . '</w:tblPr>'
                    . '<w:tblGrid>';
                for ($ci = 0; $ci < $max_c; $ci++) {
                    $tbl_xml .= '<w:gridCol w:w="' . $col_w . '"/>';
                }
                $tbl_xml .= '</w:tblGrid>';

                $first = true;
                foreach ($rows_data as $row_cols) {
                    $tbl_xml .= '<w:tr>';
                    for ($ci = 0; $ci < $max_c; $ci++) {
                        $val = $row_cols[$ci] ?? '';
                        $shd = $first ? '<w:shd w:val="clear" w:color="auto" w:fill="EEEEEE"/>' : '';
                        $tbl_xml .= '<w:tc><w:tcPr><w:tcW w:w="' . $col_w . '" w:type="dxa"/>' . $shd . '</w:tcPr>'
                            . $par($val, $first, $fontSize)
                            . '</w:tc>';
                    }
                    $tbl_xml .= '</w:tr>';
                    $first = false;
                }
                $tbl_xml .= '</w:tbl>';
                $body .= $tbl_xml;
            }
            $tbl_buf = [];
        };

        for ($di = 0, $dl_count = count($docx_lines); $di < $dl_count; $di++) {
            $ln = $docx_lines[$di];
            $trimmed = trim($ln);
            $is_list_pipe = (bool)preg_match('/^(?:[-*â€¢]\s+|\d+[\.\)]\s+)/u', $trimmed);
            if (strpos($trimmed, '|') !== false && !preg_match('/^[A-Z]\./', $trimmed) && !$is_list_pipe) {
                $tbl_buf[] = $trimmed;
                continue;
            } else {
                $flush_docx_tbl();
            }

            // Blok tanda tangan: tabel 2 kolom tanpa garis.
            if (ai_signature_block_start($trimmed)) {
                $block = ai_signature_collect($docx_lines, $di);
                if (!empty($block)) {
                    $body .= $sig_table($block);
                    $di += count($block) - 1;
                    continue;
                }
            }

            // Identitas "Label : Nilai" â†’ tabel agar titik dua sejajar.
            $id_pair = ai_identity_colon_pair($trimmed, $identity);
            if ($id_pair !== null) {
                $id_pairs = [$id_pair];
                $j = $di + 1;
                while ($j < $dl_count) {
                    $next_line = trim($docx_lines[$j]);
                    if ($next_line === '') {
                        $k = $j + 1;
                        while ($k < $dl_count && trim($docx_lines[$k]) === '') {
                            $k++;
                        }
                        if ($k < $dl_count && ai_identity_colon_pair(trim($docx_lines[$k]), $identity) !== null) {
                            $j = $k;
                            continue;
                        }
                        break;
                    }
                    $next_pair = ai_identity_colon_pair($next_line, $identity);
                    if ($next_pair === null) {
                        break;
                    }
                    $id_pairs[] = $next_pair;
                    $j++;
                }
                $body .= $id_table($id_pairs);
                $di = $j - 1;
                continue;
            }

            // Aturan numbering tunggal: label di satu baris, butir di baris berikutnya.
            $numbered = ai_numbered_label_items($trimmed);
            if ($numbered !== null) {
                $label_line = trim(($numbered['prefix'] !== '' ? $numbered['prefix'] . ' ' : '') . $numbered['label'] . ':');
                $body .= $par($label_line);
                foreach ($numbered['items'] as $part) {
                    $body .= $par('  ' . $part);
                }
                continue;
            }

            if (preg_match('/^\[GAMBAR:\s*(.*?)\]$/i', $trimmed, $m)) {
                $desc = trim($m[1]);
                [$filePath, $imgData] = ai_resolve_image_file($desc);
                if ($imgData !== '') {
                    $imgIndex = count($embedded_images) + 1;
                    $rId = 'rIdImg' . $imgIndex;
                    $mediaName = 'media/image' . $imgIndex . '.jpeg';
                    $embedded_images[$mediaName] = [
                        'rid' => $rId,
                        'data' => $imgData,
                    ];

                    $body .= '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:before="140" w:after="100"/></w:pPr><w:r>'
                        . '<w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
                        . '<wp:extent cx="5400000" cy="3150000"/>'
                        . '<wp:docPr id="' . $imgIndex . '" name="Picture ' . $imgIndex . '"/>'
                        . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                        . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
                        . '<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture">'
                        . '<pic:nvPicPr><pic:cNvPr id="0" name="Picture ' . $imgIndex . '"/><pic:cNvPicPr/></pic:nvPicPr>'
                        . '<pic:blipFill><a:blip r:embed="' . $rId . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
                        . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="5400000" cy="3150000"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
                        . '</pic:pic>'
                        . '</a:graphicData>'
                        . '</a:graphic>'
                        . '</wp:inline></w:drawing>'
                        . '</w:r></w:p>'
                        . '<w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="180"/></w:pPr><w:r><w:rPr><w:i/><w:sz w:val="18"/><w:szCs w:val="18"/><w:color w:val="666666"/></w:rPr><w:t>Gambar: ' . $esc($desc) . '</w:t></w:r></w:p>';
                } else {
                    $body .= $par('[GAMBAR: ' . $desc . ']');
                }
                continue;
            }

            if (preg_match('/^[A-Z]\.\s+/', $trimmed)) {
                $body .= $par($trimmed, true, 24);
            } elseif (preg_match('/^(MODUL AJAR|RPP)\s+BAB\s+/i', $trimmed)) {
                $body .= $par($trimmed, true, 26);
            } elseif (preg_match('/^\d+\.\s+(Pendahuluan|Inti|Penutup|Kegiatan|Pertemuan|Asesmen|Refleksi|Pengayaan|Remedial)/i', $trimmed)) {
                $body .= $par($trimmed, true, 22);
            } elseif (preg_match('/^(Pertemuan|PERTEMUAN)\s+[0-9IVX]+/u', $trimmed)) {
                $body .= $par($trimmed, true, 23);
            } else {
                $body .= $par($trimmed !== '' ? $ln : ' ');
            }
        }
        $flush_docx_tbl();

        $doc_xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<w:body>' . $body . '<w:sectPr><w:pgSz w:w="18709" w:h="12189" w:orient="landscape"/><w:pgMar w:top="1000" w:right="1000" w:bottom="1000" w:left="1000"/></w:sectPr></w:body></w:document>';

        $types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Default Extension="jpg" ContentType="image/jpeg"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
            . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';

        $rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';

        $word_rels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
        foreach ($embedded_images as $mediaPath => $im) {
            $word_rels .= '<Relationship Id="' . $im['rid'] . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="' . $mediaPath . '"/>';
        }
        $word_rels .= '</Relationships>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
            . '<w:docDefaults>'
            . '<w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/><w:sz w:val="22"/><w:szCs w:val="22"/></w:rPr></w:rPrDefault>'
            . '<w:pPrDefault><w:pPr><w:spacing w:after="120" w:line="240" w:lineRule="auto"/></w:pPr></w:pPrDefault>'
            . '</w:docDefaults>'
            . '</w:styles>';

        $core = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . $esc($dok['judul'] ?? 'Perangkat') . '</dc:title>'
            . '<dc:creator>SIMAD</dc:creator>'
            . '<cp:lastModifiedBy>SIMAD</cp:lastModifiedBy>'
            . '</cp:coreProperties>';

        $app = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties">'
            . '<Application>Microsoft Office Word</Application>'
            . '</Properties>';

        $docx_files = [
            '[Content_Types].xml' => $types,
            '_rels/.rels' => $rels,
            'word/_rels/document.xml.rels' => $word_rels,
            'word/document.xml' => $doc_xml,
            'word/styles.xml' => $styles,
            'docProps/core.xml' => $core,
            'docProps/app.xml' => $app,
        ];
        foreach ($embedded_images as $mediaPath => $im) {
            $docx_files['word/' . $mediaPath] = $im['data'];
        }

        return ai_zip_stored($docx_files);
    }
}

if (!function_exists('ai_build_perangkat_xlsx')) {
    // Bangun file Excel (.xlsx) dengan Sheet Identitas & Sheet Matriks/Tabel utuh (Landscape F4).
    function ai_build_perangkat_xlsx(array $dok, array $identity = []): string {
        if (!class_exists('PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
            throw new Exception('PhpSpreadsheet tidak tersedia.');
        }

        $ss = new PhpOffice\PhpSpreadsheet\Spreadsheet();

        // Sheet 1: Identitas & Capaian
        $sh1 = $ss->getActiveSheet();
        $sh1->setTitle('Identitas');
        $sh1->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
        $sh1->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_FOLIO);

        $sh1->fromArray(['Bagian', 'Isi Rincian'], null, 'A1');
        $sh1->getStyle('A1:B1')->getFont()->setBold(true);
        $sh1->getStyle('A1:B1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
            ->getStartColor()->setARGB('FFE2E8F0');

        $r = 2;
        foreach ([
            'Jenis Perangkat' => $dok['jenis_perangkat'] ?? '',
            'Judul' => $dok['judul'] ?? '',
            'Mata Pelajaran' => $dok['mapel'] ?? '',
            'Kelas' => $dok['kelas'] ?? '',
            'Semester' => $dok['semester'] ?? '',
            'Tahun Ajaran' => $dok['tahun_ajaran'] ?? '',
            'Guru Pengampu' => $dok['guru'] ?? '',
            'Topik / Materi Pokok' => $dok['topik'] ?? '',
            'Capaian Pembelajaran (CP)' => $dok['cp'] ?? '',
            'Tujuan Pembelajaran (TP)' => $dok['tp'] ?? '',
            'Materi Pembelajaran' => $dok['materi'] ?? '',
            'Tujuan Pembelajaran Khusus' => $dok['tujuan_pembelajaran'] ?? '',
            'Indikator Ketercapaian' => $dok['indikator'] ?? '',
            'Deskripsi Ringkas' => $dok['deskripsi'] ?? '',
        ] as $label => $val) {
            $val = trim((string)$val);
            if ($val === '' || $val === '-') continue;
            $sh1->setCellValueExplicit('A' . $r, (string)$label, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING); $sh1->setCellValueExplicit('B' . $r, (string)$val, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sh1->getStyle('A' . $r)->getFont()->setBold(true);
            $r++;
        }
        $sh1->getColumnDimension('A')->setWidth(30);
        $sh1->getColumnDimension('B')->setWidth(100);

        // Sheet 2: Matriks & Isi Dokumen Lengkap
        $sh2 = $ss->createSheet();
        $sh2->setTitle('Matriks Dokumen');
        $sh2->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_LANDSCAPE);
        $sh2->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_FOLIO);

        // Semua teks ditulis sebagai STRING eksplisit agar baris seperti "====="
        // atau "=..." tidak dianggap formula oleh PhpSpreadsheet/Excel.
        $setStr = function (string $coord, $val) use ($sh2): void {
            $sh2->setCellValueExplicit($coord, (string)$val, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        };

        $lines = preg_split('/\r\n|\r|\n/', trim(ai_fix_placeholder_tables(ai_normalize_langkah_tables(ai_normalize_escaped_text(ai_apply_identity_placeholders((string)($dok['isi_dokumen'] ?? ''), $identity))))));
        $lines = preg_split('/\r\n|\r|\n/', ai_fix_asesmen_question_types(implode("\n", $lines)));
        $row_idx = 1;
        $max_col_idx = 1;

        for ($xi = 0, $xl_count = count($lines); $xi < $xl_count; $xi++) {
            $ln = $lines[$xi];
            $trimmed = trim($ln);
            $is_list_pipe = (bool)preg_match('/^(?:[-*â€¢]\s+|\d+[\.\)]\s+)/u', $trimmed);
            if ($trimmed === '') {
                $row_idx++;
                continue;
            }

            // Blok tanda tangan: dua kolom A/B.
            if (ai_signature_block_start($trimmed)) {
                $block = ai_signature_collect($lines, $xi);
                if (!empty($block)) {
                    $d = ai_signature_parse($block, $identity);
                    $date_line = trim(($d['place'] !== '' ? $d['place'] . ', ' : '') . $d['date']);
                    $setStr('A' . $row_idx, 'Mengetahui,');
                    $setStr('B' . $row_idx, $date_line);
                    $row_idx += 2;
                    $setStr('A' . $row_idx, $d['left_role']);
                    $setStr('B' . $row_idx, $d['right_role']);
                    $row_idx += 2;
                    $setStr('A' . $row_idx, '( ' . $d['left_name'] . ' )');
                    $setStr('B' . $row_idx, '( ' . $d['right_name'] . ' )');
                    $sh2->getStyle('A' . $row_idx . ':B' . $row_idx)->getFont()->setBold(true);
                    $row_idx++;
                    $setStr('A' . $row_idx, 'NIP. ' . $d['left_nip']);
                    $setStr('B' . $row_idx, 'NIP/NUPTK. ' . $d['right_nip']);
                    $row_idx++;
                    $xi += count($block) - 1;
                    $max_col_idx = max($max_col_idx, 2);
                    continue;
                }
            }

            // Identitas "Label : Nilai" â†’ 3 kolom (label, titik dua, nilai).
            $id_pair = ai_identity_colon_pair($trimmed, $identity);
            if ($id_pair !== null) {
                $id_pairs = [$id_pair];
                $j = $xi + 1;
                while ($j < $xl_count) {
                    $next_line = trim($lines[$j]);
                    if ($next_line === '') {
                        $k = $j + 1;
                        while ($k < $xl_count && trim($lines[$k]) === '') {
                            $k++;
                        }
                        if ($k < $xl_count && ai_identity_colon_pair(trim($lines[$k]), $identity) !== null) {
                            $j = $k;
                            continue;
                        }
                        break;
                    }
                    $next_pair = ai_identity_colon_pair($next_line, $identity);
                    if ($next_pair === null) {
                        break;
                    }
                    $id_pairs[] = $next_pair;
                    $j++;
                }
                foreach ($id_pairs as $pair) {
                    $setStr('A' . $row_idx, (string)($pair[0] ?? ''));
                    $setStr('B' . $row_idx, ':');
                    $setStr('C' . $row_idx, (string)($pair[1] ?? ''));
                    $sh2->getStyle('A' . $row_idx)->getFont()->setBold(true);
                    $row_idx++;
                }
                $max_col_idx = max($max_col_idx, 3);
                $xi = $j - 1;
                continue;
            }

            // Aturan numbering tunggal: label di baris pertama, butir di baris berikutnya.
            if (strpos($trimmed, '|') === false || $is_list_pipe) {
                $numbered = ai_numbered_label_items($trimmed);
                if ($numbered !== null) {
                    $cell = trim(($numbered['prefix'] !== '' ? $numbered['prefix'] . ' ' : '') . $numbered['label'] . ':');
                    foreach ($numbered['items'] as $part) {
                        $cell .= "\n  " . $part;
                    }
                    $setStr('A' . $row_idx, $cell);
                    $sh2->getStyle('A' . $row_idx)->getAlignment()->setWrapText(true);
                    $row_idx++;
                    continue;
                }
            }

            // Pipe table row
            if (strpos($trimmed, '|') !== false && !preg_match('/^[A-Z]\./', $trimmed)) {
                $cols = array_map('trim', explode('|', $trimmed));
                if (isset($cols[0]) && $cols[0] === '') array_shift($cols);
                if (isset($cols[count($cols)-1]) && $cols[count($cols)-1] === '') array_pop($cols);
                if (empty($cols)) continue;

                $is_sep = true;
                foreach ($cols as $c) {
                    if (!preg_match('/^:?-+:?$/', $c)) { $is_sep = false; break; }
                }
                if ($is_sep) continue;

                if (count($cols) > $max_col_idx) $max_col_idx = count($cols);
                foreach ($cols as $ci2 => $cv) { $setCol = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci2 + 1); $setStr($setCol . $row_idx, $cv); }

                if (preg_match('/^(No|Bab|Materi|Tujuan|Minggu|Bulan|Pertemuan)/i', $cols[0])) {
                    $lastColLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex(count($cols));
                    $sh2->getStyle('A' . $row_idx . ':' . $lastColLetter . $row_idx)->getFont()->setBold(true);
                    $sh2->getStyle('A' . $row_idx . ':' . $lastColLetter . $row_idx)->getFill()
                        ->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)
                        ->getStartColor()->setARGB('FFE2E8F0');
                }
                $row_idx++;
            } else {
                $setStr('A' . $row_idx, $trimmed);
                if (preg_match('/^[A-Z]\.\s+/', $trimmed) || preg_match('/^(PROGRAM|MODUL|ALUR|SILABUS|MATERI|KOKURIKULER|LEMBAR|LKPD|PPT|SLIDE)/i', $trimmed)) {
                    $sh2->getStyle('A' . $row_idx)->getFont()->setBold(true)->setSize(12);
                }
                $row_idx++;
            }
        }

        for ($ci = 1; $ci <= max($max_col_idx, 6); $ci++) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($ci);
            $sh2->getColumnDimension($colLetter)->setAutoSize(true);
        }

        $ss->setActiveSheetIndex(count($lines) > 5 && $max_col_idx > 3 ? 1 : 0);

        ob_start();
        $w = new PhpOffice\PhpSpreadsheet\Writer\Xlsx($ss);
        $w->save('php://output');
        return ob_get_clean();
    }
}

if (!function_exists('ai_generate_perangkat')) {
    // Panggil provider AI milik guru untuk menyusun dokumen perangkat pembelajaran.
    // Memakai mesin & kuota yang sama dengan generate soal (Flash dulu, Pro terakhir).
    function ai_generate_perangkat(string $provider, string $api_key, string $model, string $prompt, string $email = ''): array {
        if ($api_key === '') {
            $sys_key = trim((string)getenv('GEMINI_API_KEY'));
            if ($sys_key === '') { $sys_key = trim((string)getenv('GOOGLE_API_KEY')); }
            if ($sys_key !== '') {
                $api_key = $sys_key;
            }
        }
        if ($api_key === '') {
            return [false, 'Belum ada kunci yang bisa dipakai. Pilih salah satu: (1) isi email Kemenag saja â€” pastikan operator sudah memasang kunci server; atau (2) isi API key pribadi (gratis di aistudio.google.com).'];
        }
        if ($provider === 'openai') {
            $candidates = ai_openai_model_candidates($api_key, (string)$model);
            if (!$candidates) {
                return [false, 'Tidak ada model OpenAI yang bisa dipakai. Isi nama model di profil atau periksa kunci OpenAI.'];
            }
            $url = 'https://api.openai.com/v1/chat/completions';
            $last_err = 'Tidak ada model OpenAI yang bisa dipakai.';
            foreach ($candidates as $try_model) {
                [$code, $body] = ai_http_post_json($url, [
                    'model' => $try_model,
                    'messages' => [
                        ['role' => 'system', 'content' => 'Jawab hanya JSON valid sesuai skema yang diminta. Jawaban harus konsisten, faktual sesuai kurikulum, dan tidak mengarang materi di luar acuan resmi.'],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                    'temperature' => 0.2,
                    'top_p' => 0.9,
                    'max_tokens' => 16384,
                    'response_format' => ['type' => 'json_object'],
                ], ['Authorization: Bearer ' . $api_key]);
                if ($code >= 200 && $code < 300) {
                    $j = json_decode($body, true);
                    $text = $j['choices'][0]['message']['content'] ?? '';
                    if ($text === '') {
                        return [false, 'Respons OpenAI kosong (model: ' . $try_model . ').'];
                    }
                    return ai_parse_perangkat_json($text);
                }
                $last_err = 'OpenAI HTTP ' . $code . ' (model: ' . $try_model . '): ' . mb_substr($body, 0, 200);
                if (!in_array($code, [404, 429, 503], true)) {
                    break;
                }
            }
            return [false, $last_err];
        }
        // Default: Gemini â€” model & rollback ditentukan API, tanpa daftar versi tetap.
        $candidates = ai_gemini_model_candidates($api_key, $model);
        $last_err = 'Tidak ada model Gemini yang bisa dipakai.';
        $hit_429 = false;
        foreach ($candidates as $try) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($try) . ':generateContent?key=' . urlencode($api_key);
            // Percobaan 1: konfigurasi lengkap. Percobaan 2: konfigurasi minimal
            // (sebagian model baru menolak responseMimeType/topK -> HTTP 400).
            $configs = [
                [
                    'temperature' => 0.2,
                    'topP' => 0.9,
                    'topK' => 40,
                    'maxOutputTokens' => 16384,
                    'responseMimeType' => 'application/json',
                ],
                [
                    'temperature' => 0.3,
                    'maxOutputTokens' => 16384,
                ],
            ];
            foreach ($configs as $gc) {
                $payload = [
                    'contents' => [['parts' => [['text' => $prompt]]]],
                    'generationConfig' => $gc,
                ];
                [$code, $body, $cerr] = ai_http_post_json($url, $payload, [], 120);
                if ($code === 0) {
                    sleep(1);
                    [$code, $body, $cerr] = ai_http_post_json($url, $payload, [], 150);
                }
                if (in_array($code, [500, 502, 503], true)) {
                    sleep(2);
                    [$code, $body, $cerr] = ai_http_post_json($url, $payload, [], 150);
                }
                if ($code === 0) {
                    $why = $cerr !== '' ? $cerr : 'timeout/DNS/firewall server';
                    $last_err = 'Koneksi ke Gemini gagal (' . $why . '). Coba lagi beberapa saat.';
                    break 2;
                }
                if ($code === 429) {
                    $hit_429 = true;
                    $last_err = 'Kuota';
                    continue 2;
                }
                if ($code >= 200 && $code < 300) {
                    $j = json_decode($body, true);
                    $text = '';
                    $parts = $j['candidates'][0]['content']['parts'] ?? [];
                    if (is_array($parts)) {
                        foreach ($parts as $part) {
                            $text .= (string)($part['text'] ?? '');
                        }
                    }
                    if ($text !== '') {
                        [$ok_p, $data_p] = ai_parse_perangkat_json($text);
                        if ($ok_p) {
                            ai_remember_model('gemini', $try);
                            return [true, $data_p];
                        }
                        $last_err = is_string($data_p) ? $data_p : 'Format JSON tidak valid.';
                    } else {
                        $last_err = 'Respons Gemini kosong (model: ' . $try . ').';
                    }
                    continue; // coba konfigurasi minimal / model berikutnya
                }
                $last_err = 'Gemini HTTP ' . $code . ' (model: ' . $try . '): ' . mb_substr($body, 0, 200);
                // 404 = model pensiun, 400 = konfigurasi/model tidak didukung.
                // Selain itu (403/401/5xx) tidak akan tertolong model lain.
                if (!in_array($code, [400, 404, 500, 502, 503], true)) {
                    break 2;
                }
                if (in_array($code, [500, 502, 503], true)) {
                    continue 2;
                }
                break; // 400/404: coba model berikutnya
            }
        }
        if ($hit_429 && ($last_err === 'Kuota' || stripos($last_err, 'Tidak ada model') !== false)) {
            return [false, 'Kuota gratis Gemini habis sementara (429). Tunggu sekitar 1 menit, lalu coba lagi. Model hemat kuota (Flash) sudah dicoba otomatis.'];
        }
        return [false, $last_err];
    }
}

if (!function_exists('ai_remember_model')) {
    // Simpan model yang terbukti berhasil di sesi, supaya permintaan berikutnya
    // langsung memakai model itu (tanpa mengulang percobaan model yang pensiun).
    function ai_remember_model(string $provider, string $model): void
    {
        if ($model === '' || session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        if (!isset($_SESSION['ai_model_ok']) || !is_array($_SESSION['ai_model_ok'])) {
            $_SESSION['ai_model_ok'] = [];
        }
        $_SESSION['ai_model_ok'][$provider] = $model;
    }
}

if (!function_exists('ai_recall_model')) {
    function ai_recall_model(string $provider): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return '';
        }
        return trim((string)($_SESSION['ai_model_ok'][$provider] ?? ''));
    }
}

if (!function_exists('ai_gemini_model_candidates')) {
    // Daftar model kandidat diambil dari API Gemini (bukan daftar versi tetap),
    // jadi model baru otomatis terpakai dan model pensiun otomatis terlewati.
    // Urutan: model yang terakhir berhasil (sesi) -> pilihan guru -> daftar API.
    function ai_gemini_model_candidates(string $api_key, string $model): array
    {
        $c = [];
        $recalled = ai_recall_model('gemini');
        if ($recalled !== '') {
            $c[] = $recalled;
        }
        $want = ai_normalize_gemini_model($model);
        if ($want !== '' && !in_array($want, $c, true)) {
            $c[] = $want;
        }
        // Model non-teks (gambar/audio/embedding/riset) tidak bisa menjawab JSON teks.
        $non_teks = ['image', 'tts', 'embedding', 'embed', 'audio', 'lyria', 'veo', 'imagen', 'nano-banana', 'computer-use', 'deep-research', 'antigravity', 'gemma', 'transcribe', 'robotics'];
        foreach (ai_gemini_list_models($api_key) as $m) {
            $low = strtolower($m);
            $skip = false;
            foreach ($non_teks as $n) {
                if (strpos($low, $n) !== false) {
                    $skip = true;
                    break;
                }
            }
            if (!$skip && $m !== '' && !in_array($m, $c, true)) {
                $c[] = $m;
            }
        }
        // Darurat: bila pendaftaran model gagal (jaringan/filter hosting), pakai alias
        // dinamis milik Google yang selalu menunjuk model Flash terbaru.
        if (!$c) {
            $c[] = 'gemini-flash-latest';
        }
        return $c;
    }
}

if (!function_exists('ai_generate_perangkat_batch')) {
    // Jalankan beberapa prompt perangkat SEKALIGUS (paralel) untuk Gemini.
    // Tujuan: menulis tiap bab bersamaan agar total waktu tetap muat batas hosting
    // (mis. 4 bab berurutan ~4 menit -> paralel ~1 menit).
    // Hasil: array selaras urutan input; tiap item [ok, data|pesan].
    function ai_generate_perangkat_batch(string $provider, string $api_key, string $model, array $prompts, string $email = ''): array
    {
        $prompts = array_values($prompts);
        $n = count($prompts);
        if ($n === 0) {
            return [];
        }
        if ($n === 1 || $provider === 'openai' || !function_exists('curl_multi_init')) {
            $out = [];
            foreach ($prompts as $p) {
                $out[] = ai_generate_perangkat($provider, $api_key, $model, $p, $email);
            }
            return $out;
        }

        if ($api_key === '') {
            $sys_key = trim((string)getenv('GEMINI_API_KEY'));
            if ($sys_key === '') { $sys_key = trim((string)getenv('GOOGLE_API_KEY')); }
            if ($sys_key !== '') { $api_key = $sys_key; }
        }
        if ($api_key === '') {
            $err = 'Belum ada kunci yang bisa dipakai. Isi API key pribadi di profil atau hubungi operator.';
            return array_fill(0, $n, [false, $err]);
        }

        $candidates = ai_gemini_model_candidates($api_key, $model);
        $payload_tpl = [
            'contents' => [['parts' => [['text' => '']]]],
            'generationConfig' => [
                'temperature' => 0.2,
                'topP' => 0.9,
                'topK' => 40,
                'maxOutputTokens' => 16384,
                'responseMimeType' => 'application/json',
            ],
        ];

        // Jalankan satu kelompok prompt pada satu model (paralel via curl_multi).
        $run_group = function (array $group, string $mdl) use ($api_key, $payload_tpl): array {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($mdl) . ':generateContent?key=' . urlencode($api_key);
            $mh = curl_multi_init();
            $handles = [];
            foreach ($group as $i => $p) {
                $payload = $payload_tpl;
                $payload['contents'][0]['parts'][0]['text'] = $p;
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_POST => true,
                    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
                    CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                    CURLOPT_TIMEOUT => 280,
                    CURLOPT_CONNECTTIMEOUT => 30,
                    CURLOPT_SSL_VERIFYPEER => false,
                ]);
                curl_multi_add_handle($mh, $ch);
                $handles[$i] = $ch;
            }

            $running = null;
            do {
                $status = curl_multi_exec($mh, $running);
                if ($running) {
                    curl_multi_select($mh, 1.0);
                }
            } while ($running > 0 && $status === CURLM_OK);

            $out = [];
            foreach ($handles as $i => $ch) {
                $body = (string)curl_multi_getcontent($ch);
                $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $cerr = (string)curl_error($ch);
                curl_multi_remove_handle($mh, $ch);
                curl_close($ch);
                if ($code >= 200 && $code < 300) {
                    $j = json_decode($body, true);
                    $text = '';
                    $parts = $j['candidates'][0]['content']['parts'] ?? [];
                    if (is_array($parts)) {
                        foreach ($parts as $part) {
                            $text .= (string)($part['text'] ?? '');
                        }
                    }
                    if ($text !== '') {
                        [$ok_p, $data_p] = ai_parse_perangkat_json($text);
                        $out[$i] = ['ok' => $ok_p, 'data' => $data_p, 'code' => 200, 'msg' => $ok_p ? '' : (is_string($data_p) ? $data_p : 'JSON tidak valid.')];
                    } else {
                        $out[$i] = ['ok' => false, 'data' => null, 'code' => 204, 'msg' => 'Respons Gemini kosong (model: ' . $mdl . ').'];
                    }
                } else {
                    $err_msg = '';
                    $jerr = json_decode($body, true);
                    if (is_array($jerr) && isset($jerr['error']['message'])) {
                        $err_msg = (string)$jerr['error']['message'];
                    }
                    $out[$i] = [
                        'ok' => false,
                        'data' => null,
                        'code' => $code,
                        'msg' => 'Gemini HTTP ' . $code . ' (model: ' . $mdl . ')' . ($err_msg !== '' ? ': ' . mb_substr($err_msg, 0, 160) : ($cerr !== '' ? ': ' . $cerr : '')),
                    ];
                }
            }
            curl_multi_close($mh);
            return $out;
        };

        // Kode yang menandakan model ini sendiri tidak bisa dipakai (pensiun/kuota/beban)
        // -> rollback ke model berikutnya dari daftar API.
        $model_bad = function (int $code): bool {
            return in_array($code, [204, 404, 429, 503], true);
        };

        // Model yang sudah terbukti berhasil dipakai lebih dulu pada kelompok berikutnya.
        static $resolved = [];
        $ck = md5($api_key . '|' . $model);
        if (!empty($resolved[$ck]) && in_array($resolved[$ck], $candidates, true)) {
            $candidates = array_values(array_unique(array_merge([$resolved[$ck]], $candidates)));
        }

        $results = [];
        $groups = array_chunk($prompts, 4, true);
        foreach ($groups as $group) {
            $last = [];
            foreach ($candidates as $mdl) {
                $last = $run_group($group, $mdl);
                $any_ok = false;
                $all_model_bad = true;
                foreach ($last as $r) {
                    if (!empty($r['ok'])) {
                        $any_ok = true;
                    }
                    $code_r = (int)($r['code'] ?? 0);
                    $msg_r = (string)($r['msg'] ?? '');
                    $bad_r = $model_bad($code_r)
                        || ($code_r === 400 && (stripos($msg_r, 'not supported') !== false || stripos($msg_r, 'no longer available') !== false));
                    if (!$bad_r) {
                        $all_model_bad = false;
                    }
                }
                if ($any_ok) {
                    $resolved[$ck] = $mdl;
                    $candidates = array_values(array_unique(array_merge([$mdl], $candidates)));
                    break;
                }
                if (!$all_model_bad) {
                    break; // masalah koneksi/kuota nyata: jangan buang waktu ganti model
                }
                usleep(300000);
            }
            foreach ($last as $i => $r) {
                $results[$i] = $r;
            }
        }

        // Bentuk keluaran [ok, data|pesan] sesuai kontrak ai_generate_perangkat().
        $ordered = [];
        foreach ($prompts as $i => $p) {
            $r = $results[$i] ?? ['ok' => false, 'data' => null, 'msg' => 'Tidak ada respons.'];
            $ordered[$i] = !empty($r['ok']) ? [true, $r['data']] : [false, (string)($r['msg'] ?? 'Gagal generate.')];
        }
        return array_values($ordered);
    }
}

if (!function_exists('ai_normalize_gemini_model')) {
    // Normalisasi nama model Gemini (hanya buang prefiks "models/").
    // Tidak ada daftar model tetap: model yang dipakai ditentukan API + rollback otomatis.
    function ai_normalize_gemini_model(string $m): string {
        $m = trim($m);
        $m = preg_replace('#^models/#i', '', $m);
        return $m;
    }
}

if (!function_exists('ai_gemini_list_models')) {
    // Ambil daftar model Gemini yang mendukung generateContent. Kembalikan array nama pendek.
    function ai_gemini_list_models(string $api_key): array {
        if ($api_key === '') {
            return [];
        }
        [$code, $body] = ai_http_get('https://generativelanguage.googleapis.com/v1beta/models?key=' . urlencode($api_key), [], 30);
        if ($code < 200 || $code >= 300) {
            return [];
        }
        $j = json_decode($body, true);
        $list = is_array($j['models'] ?? null) ? $j['models'] : [];
        // Model yang tidak bisa output teks/JSON (audio, gambar, video, embedding) â€” wajib dibuang
        // karena generate soal memakai responseMimeType application/json (contoh: *-tts error 400).
        $non_teks = ['tts', 'text-to-speech', 'speech', 'imagen', 'image-generation', 'embedding', 'embed-', 'aqa', 'veo', 'robotics', 'dwelling'];
        $out = [];
        foreach ($list as $m) {
            $name = (string)($m['name'] ?? '');
            $name = preg_replace('#^models/#i', '', $name);
            if ($name === '') {
                continue;
            }
            $methods = $m['supportedGenerationMethods'] ?? [];
            if (is_array($methods) && !in_array('generateContent', $methods, true)) {
                continue;
            }
            $nl = strtolower($name);
            $skip = false;
            foreach ($non_teks as $bad) {
                if (strpos($nl, $bad) !== false) {
                    $skip = true;
                    break;
                }
            }
            if ($skip) {
                continue;
            }
            $out[] = $name;
        }
        // Prioritaskan flash terbaru agar murah & cepat.
        usort($out, function ($a, $b) {
            $score = function ($n) {
                $n = strtolower($n);
                if (strpos($n, '2.5-flash') !== false) {
                    return 0;
                }
                if (strpos($n, 'flash') !== false) {
                    return 1;
                }
                if (strpos($n, '2.5-pro') !== false) {
                    return 2;
                }
                if (strpos($n, 'pro') !== false) {
                    return 3;
                }
                return 4;
            };
            return $score($a) <=> $score($b);
        });
        return $out;
    }
}

if (!function_exists('ai_openai_model_candidates')) {
    // Daftar model OpenAI diambil LANGSUNG dari /v1/models (bukan daftar tetap),
    // lalu disaring hanya model teks/chat. Model yang dipilih pengguna ditaruh depan.
    function ai_openai_model_candidates(string $api_key, string $preferred): array
    {
        $c = [];
        $preferred = trim($preferred);
        if ($preferred !== '') {
            $c[] = $preferred;
        }
        [$code, $body] = ai_http_get('https://api.openai.com/v1/models', ['Authorization: Bearer ' . $api_key], 30);
        if ($code === 200) {
            $j = json_decode($body, true);
            $non_chat = ['embedding', 'tts', 'whisper', 'dall-e', 'moderation', 'davinci', 'babbage', 'audio', 'image', 'transcribe', 'realtime', 'search', 'sora', 'codex', 'preview-tts'];
            foreach ((array)($j['data'] ?? []) as $m) {
                $id = (string)($m['id'] ?? '');
                if ($id === '' || in_array($id, $c, true)) {
                    continue;
                }
                $low = strtolower($id);
                $skip = false;
                foreach ($non_chat as $n) {
                    if (strpos($low, $n) !== false) {
                        $skip = true;
                        break;
                    }
                }
                if (!$skip) {
                    $c[] = $id;
                }
            }
        }
        return $c;
    }
}

if (!function_exists('ai_openai_pick_model')) {
    // Kompatibilitas: ambil model pertama dari daftar dinamis.
    function ai_openai_pick_model(string $api_key, string $preferred): string {
        $c = ai_openai_model_candidates($api_key, $preferred);
        return $c[0] ?? '';
    }
}

if (!function_exists('ai_generate_soal')) {
    // Panggil provider AI milik guru. Model kosong = serahkan ke provider (otomatis).
    function ai_generate_soal(string $provider, string $api_key, string $model, string $prompt, string $email = ''): array {
        if ($api_key === '') {
            $sys_key = trim((string)getenv('GEMINI_API_KEY'));
            if ($sys_key === '') { $sys_key = trim((string)getenv('GOOGLE_API_KEY')); }
            if ($sys_key !== '') {
                $api_key = $sys_key;
            }
        }
        if ($api_key === '') {
            return [false, 'Belum ada kunci yang bisa dipakai. Pilih salah satu: (1) isi email Kemenag saja â€” pastikan operator sudah memasang kunci server; atau (2) isi API key pribadi (gratis di aistudio.google.com).'];
        }
        if ($provider === 'openai') {
            $candidates = ai_openai_model_candidates($api_key, (string)$model);
            if (!$candidates) {
                return [false, 'Tidak ada model OpenAI yang bisa dipakai. Isi nama model di profil atau periksa kunci OpenAI.'];
            }
            $url = 'https://api.openai.com/v1/chat/completions';
            $last_err = 'Tidak ada model OpenAI yang bisa dipakai.';
            foreach ($candidates as $try_model) {
                [$code, $body] = ai_http_post_json($url, [
                    'model' => $try_model,
                    'messages' => [
                        ['role' => 'system', 'content' => 'Jawab hanya JSON valid sesuai skema yang diminta.'],
                        ['role' => 'user', 'content' => $prompt],
                    ],
                    'temperature' => 0.7,
                    'response_format' => ['type' => 'json_object'],
                ], ['Authorization: Bearer ' . $api_key]);
                if ($code >= 200 && $code < 300) {
                    $j = json_decode($body, true);
                    $text = $j['choices'][0]['message']['content'] ?? '';
                    if ($text === '') {
                        return [false, 'Respons OpenAI kosong (model: ' . $try_model . ').'];
                    }
                    return ai_parse_soal_json($text);
                }
                $last_err = 'OpenAI HTTP ' . $code . ' (model: ' . $try_model . '): ' . mb_substr($body, 0, 200);
                if (!in_array($code, [404, 429, 503], true)) {
                    break;
                }
            }
            return [false, $last_err];
        }
        // Default: Gemini â€” model otomatis bila kosong / pensiun.
        // PENTING: daftar model diambil dari API Gemini (dinamis) + rollback otomatis,
        // jadi model baru langsung terpakai dan model pensiun otomatis terlewati.
        $candidates = ai_gemini_model_candidates($api_key, $model);

        $last_err = 'Tidak ada model Gemini yang bisa dipakai.';
        $hit_429 = false;
        foreach ($candidates as $try) {
            $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($try) . ':generateContent?key=' . urlencode($api_key);
            $configs = [
                [
                    'temperature' => 0.2,
                    'topP' => 0.9,
                    'topK' => 40,
                    'responseMimeType' => 'application/json',
                    'maxOutputTokens' => 65536,
                ],
                [
                    'temperature' => 0.4,
                    'maxOutputTokens' => 32768,
                ],
            ];
            foreach ($configs as $gc) {
                $payload = [
                    'contents' => [['parts' => [['text' => $prompt]]]],
                    'generationConfig' => $gc,
                ];
                [$code, $body, $cerr] = ai_http_post_json($url, $payload, [], 180);
                if ($code === 0) {
                    sleep(1);
                    [$code, $body, $cerr] = ai_http_post_json($url, $payload, [], 240);
                }
                if (in_array($code, [500, 502, 503], true)) {
                    sleep(2);
                    [$code, $body, $cerr] = ai_http_post_json($url, $payload, [], 240);
                }
                if ($code === 0) {
                    $why = $cerr !== '' ? $cerr : 'timeout/DNS/firewall server';
                    $last_err = 'Koneksi ke Gemini gagal (' . $why . '). Coba lagi beberapa saat.';
                    break 2;
                }
                if ($code === 429) {
                    $hit_429 = true;
                    $last_err = 'Batas laju pemanggilan API (429) tercapai pada model ' . $try . '. Beralih ke model lain...';
                    continue 2;
                }
                if ($code >= 200 && $code < 300) {
                    $j = json_decode($body, true);
                    $text = '';
                    $parts = $j['candidates'][0]['content']['parts'] ?? [];
                    if (is_array($parts)) {
                        foreach ($parts as $part) {
                            $text .= (string)($part['text'] ?? '');
                        }
                    }
                    if ($text !== '') {
                        $parsed = ai_parse_soal_json($text);
                        if (!empty($parsed[0])) {
                            ai_remember_model('gemini', $try);
                            return $parsed;
                        }
                        $last_err = $parsed[1] ?? 'Format JSON tidak valid.';
                    } else {
                        $last_err = 'Respons Gemini kosong (model: ' . $try . ').';
                    }
                    continue; // coba konfigurasi minimal / model berikutnya
                }
                $last_err = 'Gemini HTTP ' . $code . ' (model: ' . $try . '): ' . mb_substr($body, 0, 200);
                if (!in_array($code, [400, 404, 500, 502, 503], true)) {
                    break 2;
                }
                if (in_array($code, [500, 502, 503], true)) {
                    continue 2;
                }
                break; // 400/404: coba model berikutnya
            }
        }
        if ($hit_429 && ($last_err === 'Kuota' || stripos($last_err, 'Tidak ada model') !== false)) {
            return [false, 'Kuota gratis Gemini habis sementara (429). Tunggu sekitar 1 menit, lalu coba lagi dengan jumlah soal lebih sedikit (misal 5 butir dulu). Model hemat kuota (Flash) sudah dicoba otomatis. Cek kuota di https://aistudio.google.com/apikey bila sering terjadi.'];
        }
        return [false, $last_err];
    }
}

if (!function_exists('ai_http_get')) {
    // GET ringan via cURL (fallback stream). Kembalikan [http_code, body].
    function ai_http_get(string $url, array $headers = [], int $timeout = 30): array {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPGET => true,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => false,
            ]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return [$code, (string)$body];
        }
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers),
                'timeout' => $timeout,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        $code = 0;
        foreach ((array)($http_response_header ?? []) as $h) {
            if (preg_match('#HTTP/\S+\s+(\d+)#', (string)$h, $m)) {
                $code = (int)$m[1];
                break;
            }
        }
        return [$code, (string)$body];
    }
}

if (!function_exists('ai_test_connection')) {
    // Tes koneksi ringan per provider milik guru.
    function ai_test_connection(string $provider, string $api_key, string $model, string $email = ''): array {
        if ($api_key === '') {
            return [false, 'Belum ada kunci yang bisa dipakai. Pilih salah satu: (1) isi email Kemenag saja â€” pastikan operator sudah memasang kunci server; atau (2) isi API key pribadi (gratis di aistudio.google.com).'];
        }
        if ($provider === 'openai') {
            [$code, $body] = ai_http_get('https://api.openai.com/v1/models', ['Authorization: Bearer ' . $api_key], 30);
            if ($code === 200) {
                return [true, 'Koneksi OpenAI OK.'];
            }
            return [false, 'OpenAI HTTP ' . $code . ': ' . mb_substr(trim($body) !== '' ? $body : 'kunci tidak valid / tanpa akses model', 0, 150)];
        }
        // Daftar model dari API Gemini (dinamis) + rollback otomatis.
        $candidates = ai_gemini_model_candidates($api_key, $model);
        $hit_429 = false;
        $hit_overload = false;
        $hit_network = false;
        $last_network_err = '';
        foreach ($candidates as $try) {
            [$code, $body, $cerr] = ai_http_post_json(
                'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($try) . ':generateContent?key=' . urlencode($api_key),
                ['contents' => [['parts' => [['text' => 'Balas tepat dengan kata: OK']]]]],
                [],
                30
            );
            // HTTP 0 = tidak ada respons HTTP (timeout/DNS/SSL/firewall/jaringan).
            if ($code === 0) {
                sleep(1);
                [$code, $body, $cerr] = ai_http_post_json(
                    'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($try) . ':generateContent?key=' . urlencode($api_key),
                    ['contents' => [['parts' => [['text' => 'Balas tepat dengan kata: OK']]]]],
                    [],
                    45
                );
            }
            if ($code === 200) {
                $akun_info = trim($email) !== '' ? ' (Akun: ' . $email . ')' : '';
                return [true, 'Koneksi Gemini OK' . $akun_info . ' (model: ' . $try . ').'];
            }
            if ($code === 0) {
                $hit_network = true;
                $last_network_err = trim((string)$cerr);
                continue;
            }
            if ($code === 429) {
                $hit_429 = true;
                sleep(1);
                continue; // coba model berikutnya, jangan berhenti di Pro yang kuotanya kecil
            }
            if (in_array($code, [500, 502, 503], true)) {
                $hit_overload = true;
                sleep(2);
                continue; // server sibuk sementara - coba model berikutnya
            }
            if ($code !== 404) {
                return [false, 'Gemini HTTP ' . $code . ' (model: ' . $try . '): ' . mb_substr($body, 0, 150)];
            }
        }
        if ($hit_429) {
            return [false, 'Kuota gratis Gemini habis sementara (429). Tunggu sekitar 1 menit lalu tekan Tes Koneksi lagi. Bila sering terjadi, buat API key baru di aistudio.google.com dengan akun Gmail berbeda.'];
        }
        if ($hit_overload) {
            return [false, 'Server Gemini sedang overload (503) - lonjakan pemakaian yang biasanya sementara. Tunggu 1-2 menit lalu tekan Tes Koneksi lagi. API key Anda valid, tidak perlu diganti.'];
        }
        if ($hit_network) {
            $why = $last_network_err !== '' ? $last_network_err : 'timeout/DNS/firewall/SSL server';
            return [false, 'Tidak bisa menghubungi server Gemini (HTTP 0). Penyebab umum: koneksi internet/DNS bermasalah, firewall/antivirus memblokir, atau SSL/cURL server bermasalah. Detail: ' . mb_substr($why, 0, 160) . '. Coba lagi beberapa saat; bila terus terjadi, cek koneksi internet server/hosting.'];
        }
        return [false, 'Gemini HTTP 404: tidak ada model tersedia. Coba lagi nanti.'];
    }
}
