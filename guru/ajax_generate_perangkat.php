<?php
// Endpoint Generate Perangkat Pembelajaran AI (pola sama seperti ajax_generate_soal.php):
// generate (form + upload materi), simpan ke tb_perangkat_pembelajaran,
// detail (JSON 1 perangkat), unduh_paket (PDF/DOCX/XLSX), unduh (dari preview).
@set_time_limit(0);
@ini_set('memory_limit', '512M');
@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
ob_start();

// Jaring pengaman JSON: bila ada warning/fatal error dari hosting, tetap balas
// JSON valid agar jQuery tidak menampilkan pesan generik "Gagal generate perangkat."
$GLOBALS['ai_json_guard'] = true;
register_shutdown_function(function () {
    if (empty($GLOBALS['ai_json_guard'])) return;
    $buf = ob_get_level() > 0 ? (string)ob_get_contents() : '';
    $last = error_get_last();
    $fatal = $last && in_array((int)$last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true);
    $json = null;
    $pos = strpos($buf, '{"ok"');
    if ($pos !== false) {
        $json = ltrim(substr($buf, $pos));
    }
    if ($json === null && !$fatal && trim($buf) === '') {
        return;
    }
    if ($json === null) {
        if ($fatal) {
            $msg = 'Kesalahan server: ' . $last['message'] . ' (' . basename((string)$last['file']) . ':' . (int)$last['line'] . ')';
        } else {
            $clean = trim(preg_replace('/\s+/', ' ', strip_tags($buf)));
            $msg = 'Respons server tidak valid' . ($clean !== '' ? ': ' . mb_substr($clean, 0, 300) : '.');
        }
        $json = json_encode(['ok' => false, 'msg' => $msg]);
    }
    while (ob_get_level() > 0) { ob_end_clean(); }
    if (!headers_sent()) { header('Content-Type: application/json; charset=utf-8'); }
    echo $json;
});
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/learning_schema.php';
require_once '../config/kurikulum_helper.php';
require_once '../config/ai_helper.php';

ensure_learning_schema($pdo);
ai_helper_schema($pdo);

// Buang BOM/sisa output dari file yang di-include agar respons JSON murni
// (BOM di awal file PHP membuat jQuery gagal mem-parse JSON -> "Gagal").
if (ob_get_level() > 0 && ob_get_contents() !== '') {
    ob_clean();
}

if (!isAuthorized(['guru', 'wali', 'admin', 'tata_usaha', 'kepala_madrasah'])) {
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Akses ditolak.']);
    exit;
}

$guru_id = getCurrentGuruId($pdo);
if ($guru_id <= 0 && isset($_SESSION['user_id'])) {
    $guru_id = (int)$_SESSION['user_id'];
}
if ($guru_id <= 0) {
    while (ob_get_level()) { ob_end_clean(); }
    header('Content-Type: application/json');
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Identitas guru tidak ditemukan.']);
    exit;
}

$aksi = $_POST['aksi'] ?? $_GET['aksi'] ?? null;
if ($aksi === null) {
    $raw_aksi = file_get_contents('php://input');
    $j_aksi = json_decode((string)$raw_aksi, true);
    if (is_array($j_aksi) && isset($j_aksi['aksi'])) {
        $aksi = $j_aksi['aksi'];
    }
}
if (!is_string($aksi) || $aksi === '') {
    $aksi = 'generate';
}
// Hanya endpoint JSON yang dijaga oleh shutdown handler (unduhan biner dibiarkan).
$GLOBALS['ai_json_guard'] = in_array($aksi, ['generate', 'simpan', 'detail', 'resolve_image'], true);
$stage = trim((string)($_POST['stage'] ?? ''));

// Ambil teks materi dari upload (.pdf/.docx/.txt) + textarea manual (maks 20MB).
function ai_perangkat_extract_materi(): array {
    $manual = trim((string)($_POST['materi'] ?? ''));
    $from_file = '';
    if (!empty($_FILES['materi_file']) && (int)$_FILES['materi_file']['error'] !== UPLOAD_ERR_NO_FILE) {
        $err_upload = (int)$_FILES['materi_file']['error'];
        if ($err_upload !== UPLOAD_ERR_OK) {
            if ($err_upload === UPLOAD_ERR_INI_SIZE || $err_upload === UPLOAD_ERR_FORM_SIZE) {
                return ['', 'File materi melebihi batas upload server. Perbesar upload_max_filesize/post_max_size di php.ini atau unggah file yang lebih kecil.'];
            }
            return ['', 'Upload materi gagal (kode ' . $err_upload . '). Coba lagi atau gunakan file lain.'];
        }
        $tmp = (string)$_FILES['materi_file']['tmp_name'];
        $name = strtolower((string)$_FILES['materi_file']['name']);
        $size = (int)$_FILES['materi_file']['size'];
        if ($size > 20 * 1024 * 1024) {
            return ['', 'Ukuran file materi maksimal 20 MB.'];
        }
        [$from_file, $err_file] = ai_extract_document_text($tmp, $name);
        if ($err_file !== '') {
            return ['', $err_file];
        }
    }
    $gabung = trim($manual . ($from_file !== '' ? "\n\n" . $from_file : ''));
    $kw_raw = trim((string)($_POST['topik'] ?? '')) . ' ' . trim((string)($_POST['sub_topik'] ?? ''));
    $keywords = preg_split('/\s+/', mb_strtolower($kw_raw)) ?: [];
    $keywords = array_values(array_filter($keywords, function ($w) { return mb_strlen((string)$w) >= 4; }));
    $gabung = ai_materi_potong_relevan($gabung, $keywords, 20000);
    return [$gabung, ''];
}

function ai_perangkat_nama_mapel_kelas(PDO $pdo, $id_mapel, $id_kelas): array {
    $mapel = '-';
    $kelas = '-';
    if ((int)$id_mapel > 0) {
        $st = $pdo->prepare("SELECT nama_mapel FROM tb_mata_pelajaran WHERE id_mapel = ? LIMIT 1");
        $st->execute([(int)$id_mapel]);
        $mapel = $st->fetchColumn() ?: '-';
    }
    if ((int)$id_kelas > 0) {
        $st = $pdo->prepare("SELECT nama_kelas FROM tb_kelas WHERE id_kelas = ? LIMIT 1");
        $st->execute([(int)$id_kelas]);
        $kelas = $st->fetchColumn() ?: '-';
    }
    return [$mapel, $kelas];
}

$jenis_allow = [
    'CP/TP',
    'ATP',
    'Modul Ajar',
    'RPP',
    'Silabus',
    'Program Tahunan (Prota)',
    'Program Semester (Promes)',
    'Kriteria Ketercapaian (KKTP)',
    'LKPD (Lembar Kerja Peserta Didik)',
    'PPT (Slide Show) Materi Pembelajaran',
    'Materi Kokurikuler',
    'Lainnya'
];

if ($aksi === 'generate') {
    $jenis = trim((string)($_POST['jenis_perangkat'] ?? 'Modul Ajar'));
    if (!in_array($jenis, $jenis_allow, true)) {
        $jenis = 'Modul Ajar';
    }
    $kurikulum = kurikulum_ref_normalize_cp_input_key($pdo, (string)($_POST['kurikulum'] ?? ''));
    [$materi, $err] = ai_perangkat_extract_materi();
    if ($err !== '') {
        echo json_encode(['ok' => false, 'msg' => $err]);
        exit;
    }
    $id_mapel = (int)($_POST['id_mapel'] ?? 0);
    $id_kelas = (int)($_POST['id_kelas'] ?? 0);
    $semester = trim((string)($_POST['semester'] ?? ''));
    if (!in_array($semester, ['Semester 1', 'Semester 2'], true)) {
        $semester = $semester !== '' ? mb_substr($semester, 0, 20) : '';
    }
    $tahun_ajaran = trim((string)($_POST['tahun_ajaran'] ?? ''));
    [$mapel_nama, $kelas_nama] = ai_perangkat_nama_mapel_kelas($pdo, $id_mapel, $id_kelas);
    $topik = trim((string)($_POST['topik'] ?? ''));
    $is_tanpa_topik = in_array($jenis, ['CP/TP', 'ATP', 'Modul Ajar', 'RPP', 'Program Tahunan (Prota)', 'Program Semester (Promes)'], true)
                || preg_match('/(CP|ATP|Modul|RPP|Prota|Promes|Program Tahunan|Program Semester)/i', $jenis);

    if (!$is_tanpa_topik && $topik === '') {
        echo json_encode(['ok' => false, 'msg' => 'Topik / materi pokok wajib diisi.']);
        exit;
    }
    $sub_topik = trim((string)($_POST['sub_topik'] ?? ''));
    $instruksi = trim((string)($_POST['instruksi_tambahan'] ?? ''));
    // Daftar bab eksplisit yang diketik guru (mis. "Bab 6 - X, Bab 7 - Y").
    $explicit_chapters = function_exists('ai_parse_chapter_list') ? ai_parse_chapter_list($topik) : [];
    // Bila kolom Bab kosong tetapi Materi Detail berupa daftar bab ringkas
    // (mis. "1. Sunan Kalijaga", "2. Sunan Muria"), pakai daftar itu langsung.
    // Syarat: materi pendek & judul singkat agar tidak salah tafsir prosa panjang.
    if (!$explicit_chapters && $topik === '' && $materi !== '' && function_exists('ai_parse_chapter_list') && mb_strlen($materi) <= 3000) {
        $from_materi = ai_parse_chapter_list($materi);
        if (count($from_materi) >= 2) {
            $max_title = 0;
            foreach ($from_materi as $mc) {
                $max_title = max($max_title, mb_strlen((string)($mc['judul'] ?? '')));
            }
            if ($max_title <= 80) {
                $explicit_chapters = $from_materi;
            }
        }
    }

    // Identitas resmi: nama guru yang login + profil madrasah (bukan data dummy).
    $guru_nama = '';
    $guru_nip = '';
    try {
        $st_guru = $pdo->prepare("SELECT nama_guru, nuptk FROM tb_guru WHERE id_guru = ? LIMIT 1");
        $st_guru->execute([$guru_id]);
        $row_guru = $st_guru->fetch(PDO::FETCH_ASSOC) ?: [];
        $guru_nama = trim((string)($row_guru['nama_guru'] ?? ''));
        $guru_nip = trim((string)($row_guru['nuptk'] ?? ''));
    } catch (Throwable $e) {
        $guru_nama = '';
    }
    if ($guru_nama === '') {
        $guru_nama = trim((string)($_SESSION['nama_guru'] ?? $_SESSION['nama'] ?? $_SESSION['username'] ?? ''));
    }
    if ($guru_nama === '') {
        $guru_nama = 'Guru Mata Pelajaran';
    }

    $profil_sekolah = getSchoolProfile($pdo);
    $madrasah_nama = trim((string)($profil_sekolah['nama_madrasah'] ?? ''));
    if ($madrasah_nama === '') {
        $madrasah_nama = 'Madrasah';
    }
    $madrasah_alamat = trim((string)($profil_sekolah['alamat'] ?? ''));
    $kepala_nama = trim((string)($profil_sekolah['nama_kepala'] ?? ''));
    if ($kepala_nama === '') {
        $kepala_nama = trim((string)($profil_sekolah['kepala_madrasah'] ?? ''));
    }
    $nip_kepala = trim((string)($profil_sekolah['nip_kepala'] ?? ''));
    if ($nip_kepala === '-') {
        $nip_kepala = '';
    }
    $tempat_pengesahan = trim((string)($profil_sekolah['tempat_jadwal'] ?? ''));
    if ($tempat_pengesahan === '') {
        $tempat_pengesahan = $madrasah_nama;
    }

    $identitas_resmi = [
        'guru' => $guru_nama,
        'nip_guru' => $guru_nip,
        'kepala_madrasah' => $kepala_nama,
        'nip_kepala' => $nip_kepala,
        'madrasah' => $madrasah_nama,
        'tempat' => $tempat_pengesahan,
        'tanggal' => ai_tanggal_indonesia(),
        'mapel' => $mapel_nama,
        'kelas' => $kelas_nama,
        'fase' => ai_fase_from_kelas($kelas_nama),
        'semester' => $semester,
        'tahun_ajaran' => $tahun_ajaran,
    ];

    $in_base = [
        'kurikulum' => 'MENDIKDASMEN',
        'jenis_perangkat' => $jenis,
        'mapel' => $mapel_nama,
        'kelas' => $kelas_nama,
        'semester' => $semester,
        'tahun_ajaran' => $tahun_ajaran,
        'topik' => $topik,
        'sub_topik' => $sub_topik,
        'materi' => $materi,
        'instruksi_tambahan' => $instruksi,
        'guru' => $guru_nama,
        'nip_guru' => $guru_nip,
        'madrasah' => $madrasah_nama,
        'alamat_madrasah' => $madrasah_alamat,
        'kepala_madrasah' => $kepala_nama,
        'nip_kepala' => $nip_kepala,
        'tempat_pengesahan' => $tempat_pengesahan,
        'tanggal_pengesahan' => ai_tanggal_indonesia(),
    ];

    // Jaring pengaman bila AI tetap menulis placeholder identitas.
    $fix_identity = function (string $t) use ($guru_nama, $guru_nip, $madrasah_nama, $kepala_nama): string {
        $nip = $guru_nip !== '' ? $guru_nip : '................................................';
        $kep = $kepala_nama !== '' ? $kepala_nama : '..........................................';
        return str_replace(
            ['[Nama Sekolah / Madrasah]', '[Nama Sekolah]', '[Nama Madrasah]', '[Nama Guru]', '[Nama Penyusun]', '[Nama Kepala Madrasah]', '[Nama Kepala Sekolah]'],
            [$madrasah_nama, $madrasah_nama, $madrasah_nama, $guru_nama, $guru_nama, $kep, $kep],
            $t
        );
    };

    $cfg = ai_guru_config($pdo, $guru_id);
    $call_ai = function (string $p) use ($cfg): array {
        if ($cfg['provider'] === 'openai') {
            return ai_generate_perangkat('openai', $cfg['openai_key'], $cfg['openai_model'], $p, $cfg['openai_email'] ?? '');
        }
        return ai_generate_perangkat('gemini', $cfg['gemini_key'], $cfg['gemini_model'], $p, $cfg['gemini_email'] ?? '');
    };
    // Jalankan semua prompt bab sekaligus agar tidak melampaui batas waktu hosting.
    $call_ai_batch = function (array $prompts) use ($cfg): array {
        if ($cfg['provider'] === 'openai') {
            return ai_generate_perangkat_batch('openai', $cfg['openai_key'], $cfg['openai_model'], $prompts, $cfg['openai_email'] ?? '');
        }
        return ai_generate_perangkat_batch('gemini', $cfg['gemini_key'], $cfg['gemini_model'], $prompts, $cfg['gemini_email'] ?? '');
    };

    $is_modul_rpp = ($jenis === 'Modul Ajar' || $jenis === 'RPP')
        || (bool)preg_match('/Modul|RPP/i', $jenis);
    // Mode chunked: Modul Ajar / RPP tanpa 1 topik spesifik -> 1 panggilan AI PER BAB.
    // Bila guru mengetik daftar bab eksplisit (>=2 bab), tetap chunked per bab.
    // Tujuan: detail setiap bab konsisten penuh (bab akhir tidak mengecil/terpotong).
    $use_chunked = $is_modul_rpp && ($topik === '' || count($explicit_chapters) >= 2);
    // CP resmi dokumen (diisi bila berhasil diekstrak dari referensi kurikulum).
    // Mapel PAI madrasah memakai CP SK Dirjen Pendis 9941/2025, bukan CP BSKAP.
    $cp_official = kurikulum_ref_cp_text($pdo, (string)($in_base['kurikulum'] ?? ''), $mapel_nama, $kelas_nama, 2800);
    $cp_text_global = trim((string)($cp_official['text'] ?? ''));
    $acuan_catatan = ai_mapel_is_pai_madrasah($mapel_nama)
        ? 'Acuan kompetensi: SK Dirjen Pendis 9941/2025 (CP PAI & Bahasa Arab Madrasah).'
        : 'Acuan kompetensi: CP BSKAP 046/H/KR/2025.';

    // ===== Mode bertahap (anti-timeout hosting): satu bab per permintaan HTTP =====
    // Klien memanggil stage=plan sekali, lalu stage=bab untuk tiap bab secara berurutan.
    if ($stage === 'bab') {
        @set_time_limit(0);
        $c_b = [
            'no' => (int)($_POST['bab_no'] ?? 1),
            'judul' => trim((string)($_POST['bab_judul'] ?? '')),
            'cp' => trim((string)($_POST['bab_cp'] ?? '')),
            'jp' => (int)($_POST['bab_jp'] ?? 12),
            'pertemuan' => (int)($_POST['bab_pertemuan'] ?? 4),
        ];
        if ($c_b['judul'] === '') {
            echo json_encode(['ok' => false, 'msg' => 'Judul bab kosong.']);
            exit;
        }
        $scope_b = ai_chapter_scope_label($in_base);
        $in_chapter = $in_base;
        $in_chapter['topik'] = $c_b['judul'];
        $prompt_b = ai_build_single_chapter_prompt($in_chapter, $c_b, $scope_b);
        $reinforce_b = "\n\nPERINGATAN TAMBAHAN DARI SISTEM: Hasil sebelumnya TERLALU SINGKAT pada bagian I (Asesmen), J (Remedial & Pengayaan), dan K (Refleksi), dan/atau soal Pilihan Ganda tidak disertai pilihan jawaban. Tulis ULANG secara RINCI: tabel rubrik 4 level, tabel program remedial, tabel program pengayaan, tabel refleksi murid 5-7 butir, tabel pemetaan kemampuan murid, dan tabel evaluasi strategi guru. Setiap soal Pilihan Ganda WAJIB ditulis LENGKAP dengan opsi A., B., C., D. lalu kunci 1 huruf.";
        [$ok_b, $data_b] = $call_ai($prompt_b);
        if (!$ok_b || !is_array($data_b) || trim((string)($data_b['isi_dokumen'] ?? '')) === '') {
            [$ok_b, $data_b] = $call_ai($prompt_b . $reinforce_b);
        }
        if (!$ok_b || !is_array($data_b) || trim((string)($data_b['isi_dokumen'] ?? '')) === '') {
            echo json_encode(['ok' => false, 'msg' => 'Bab ' . $c_b['no'] . ' gagal: ' . (is_string($data_b) ? $data_b : 'respons kosong')]);
            exit;
        }
        $doc_b = trim($fix_identity(ai_remove_signature_block(ai_normalize_escaped_text((string)$data_b['isi_dokumen']))));
        echo json_encode([
            'ok' => true,
            'no' => $c_b['no'],
            'doc' => $doc_b,
            'tp' => trim((string)($data_b['tp'] ?? '')),
        ]);
        exit;
    }

    if ($use_chunked) {
        @set_time_limit(0);
        $t_branch = microtime(true);
        $scope_label = ai_chapter_scope_label($in_base);

        // Tahap 1: daftar bab. Bila guru mengetik daftar bab EKSPLISIT pada kolom
        // "Bab / Topik Tertentu" (mis. "Bab 6 - X, Bab 7 - Y" atau "1. X, 2. Y"),
        // pakai daftar itu langsung tanpa memanggil AI (anti-gagal & hemat waktu).
        if (count($explicit_chapters) >= 2) {
            $chapters = $explicit_chapters;
            // CP resmi sudah diambil sebelum cabang (berlaku juga untuk cabang otomatis).
            $cp_default = $cp_text_global;
            if ($cp_default === '') {
                $cp_default = ai_mapel_is_pai_madrasah($mapel_nama)
                    ? 'Capaian pembelajaran mengacu SK Dirjen Pendis Nomor 9941 Tahun 2025 tentang CP PAI dan Bahasa Arab pada Madrasah untuk fase/kelas ini.'
                    : 'Capaian pembelajaran sesuai CP BSKAP 046/H/KR/2025.';
            }
            foreach ($chapters as $i => $c) {
                if (trim((string)($c['cp'] ?? '')) === '') {
                    $cp_ringkas = function_exists('kurikulum_ref_cp_ringkas')
                        ? kurikulum_ref_cp_ringkas($cp_text_global, (string)($c['judul'] ?? ''), 220)
                        : '';
                    $chapters[$i]['cp'] = $cp_ringkas !== '' ? $cp_ringkas : $cp_default;
                }
            }
        } else {
            // Daftar bab otomatis dari AI untuk cakupan semester penuh.
            [$ok_l, $data_l] = $call_ai(ai_build_chapter_list_prompt($in_base));
            if (!$ok_l || !is_array($data_l)) {
                echo json_encode(['ok' => false, 'msg' => is_string($data_l) ? $data_l : 'Gagal mendata bab materi.']);
                exit;
            }
            $chapters = is_array($data_l['chapters'] ?? null) ? $data_l['chapters'] : [];
            $chapters = array_values(array_filter($chapters, function ($c) {
                return is_array($c) && trim((string)($c['judul'] ?? '')) !== '';
            }));
        }
        if (count($chapters) === 0) {
            echo json_encode(['ok' => false, 'msg' => 'Tidak dapat mengembalikan daftar bab. Coba lagi.']);
            exit;
        }
        if (count($chapters) > 16) {
            $chapters = array_slice($chapters, 0, 16);
        }
        // Lengkapi CP bab yang kosong dengan butir CP resmi yang relevan (bukan placeholder).
        if ($cp_text_global !== '') {
            foreach ($chapters as $i => $c) {
                if (trim((string)($c['cp'] ?? '')) === '') {
                    $cp_ringkas = function_exists('kurikulum_ref_cp_ringkas')
                        ? kurikulum_ref_cp_ringkas($cp_text_global, (string)($c['judul'] ?? ''), 220)
                        : '';
                    $chapters[$i]['cp'] = $cp_ringkas !== '' ? $cp_ringkas : $cp_text_global;
                }
            }
        }
        foreach ($chapters as $i => $c) {
            if ((int)($c['no'] ?? 0) <= 0) $chapters[$i]['no'] = $i + 1;
            if ((int)($c['jp'] ?? 0) <= 0) $chapters[$i]['jp'] = 12;
            if ((int)($c['pertemuan'] ?? 0) <= 0) $chapters[$i]['pertemuan'] = 4;
        }

        // Header dokumen + tabel pemetaan bab.
        $judul_full = $jenis . ' ' . $mapel_nama . ' ' . $kelas_nama . ' ' . $scope_label . ' (Lengkap Seluruh Bab)';
        $label_jenis = (stripos($jenis, 'rpp') !== false) ? 'RPP (RENCANA PELAKSANAAN PEMBELAJARAN)' : 'MODUL AJAR';
        $header  = $label_jenis . " KURIKULUM MERDEKA (DEEP LEARNING)\n";
        $header .= 'Nama Sekolah       : ' . $madrasah_nama . "\n";
        $header .= 'Nama Penyusun      : ' . $guru_nama . "\n";
        $header .= 'NIP/NUPTK          : ' . ($guru_nip !== '' ? $guru_nip : '................................................') . "\n";
        $header .= 'Mata Pelajaran     : ' . $mapel_nama . "\n";
        $header .= 'Fase / Kelas       : ' . $kelas_nama . "\n";
        $header .= 'Semester           : ' . $scope_label . "\n";
        $header .= 'Tahun Pelajaran    : ' . ($tahun_ajaran !== '' ? $tahun_ajaran : '2025/2026') . "\n\n";
        $header .= (ai_mapel_is_pai_madrasah($mapel_nama)
                ? "PEMETAAN MATERI & CAPAIAN PEMBELAJARAN (CP) SK DIRJEN PENDIS 9941/2025 (PAI & BAHASA ARAB):\n"
                : "PEMETAAN MATERI & CAPAIAN PEMBELAJARAN (CP) BSKAP 046/2025:\n");
        $header .= "No | Bab & Topik Materi | Alokasi Waktu | Elemen & Ringkasan CP\n";
        $materi_list = [];
        $cp_list = [];
        foreach ($chapters as $c) {
            $cp_cell = trim((string)($c['cp'] ?? '-'));
            if (mb_strlen($cp_cell) > 240) $cp_cell = mb_substr($cp_cell, 0, 240) . '...';
            $header .= (int)$c['no'] . ' | ' . trim((string)$c['judul']) . ' | '
                . (int)$c['jp'] . ' JP (' . (int)$c['pertemuan'] . ' pertemuan) | '
                . $cp_cell . "\n";
            $materi_list[] = 'Bab ' . (int)$c['no'] . ': ' . trim((string)$c['judul']);
            if (trim((string)($c['cp'] ?? '')) !== '') $cp_list[] = 'Bab ' . (int)$c['no'] . ': ' . trim((string)$c['cp']);
        }

        // Tahap 1 selesai: kembalikan rencana (daftar bab + header) agar klien dapat
        // memanggil stage=bab satu per satu tanpa melampaui batas waktu hosting.
        if ($stage === 'plan') {
            $is_lkpd_p = (stripos($jenis, 'lkpd') !== false || stripos($jenis, 'lembar kerja') !== false);
            echo json_encode([
                'ok' => true,
                'plan' => [
                    'jenis' => $jenis,
                    'judul' => $judul_full,
                    'mapel' => $mapel_nama,
                    'kelas' => $kelas_nama,
                    'scope_label' => $scope_label,
                    'header' => $header,
                    'chapters' => $chapters,
                    'materi_list' => $materi_list,
                    'cp_list' => $cp_list,
                    'cp_text_global' => $cp_text_global,
                    'signature' => $is_lkpd_p ? '' : ai_signature_canonical_text($identitas_resmi),
                    'materi_text' => $materi,
                    'catatan' => $acuan_catatan . ' Pemetaan bab/semester adalah usulan ATP berdasarkan CP + buku teks resmi; guru wajib mencocokkan dengan buku yang dipakai di madrasah.',
                ],
            ]);
            exit;
        }

        // Tahap 2: tulis setiap bab secara lengkap (1 panggilan per bab, retry bila gagal/kurang rinci).
        $chapter_docs = [];
        $tp_list = [];
        $doc_is_detailed = function (string $t): bool {
            if (mb_strlen($t) < 5000) return false;
            $has_rubrik = stripos($t, 'rubrik') !== false;
            $has_remedial = stripos($t, 'remedial') !== false;
            $has_refleksi_guru = stripos($t, 'refleksi guru') !== false;
            $has_asesmen = stripos($t, 'asesmen') !== false;
            $opsi_ok = !ai_asesmen_missing_options($t);
            return $has_rubrik && $has_remedial && $has_refleksi_guru && $has_asesmen && $opsi_ok;
        };
        $reinforce = "\n\nPERINGATAN TAMBAHAN DARI SISTEM: Hasil sebelumnya TERLALU SINGKAT pada bagian I (Asesmen), J (Remedial & Pengayaan), dan K (Refleksi), dan/atau soal Pilihan Ganda/Pilihan Ganda Kompleks tidak disertai pilihan jawaban. Tulis ULANG bagian-bagian itu secara RINCI: sertakan tabel rubrik 4 level, tabel program remedial, tabel program pengayaan, tabel refleksi murid 5-7 butir, tabel pemetaan kemampuan murid, dan tabel evaluasi strategi guru. Setiap soal Pilihan Ganda WAJIB ditulis LENGKAP dengan opsi A., B., C., D. lalu kunci 1 huruf; setiap Pilihan Ganda Kompleks WAJIB dengan opsi A., B., C., D. lalu kunci 2 huruf. DILARANG hanya menulis pertanyaan dan kunci tanpa pilihan jawaban. Tabel Program Remedial, Pengayaan, dan Refleksi WAJIB ditulis sebagai tabel BERISI BARIS DATA nyata (baris header lalu 2-3 baris data pada baris terpisah), DILARANG menulis kata \"Tabel:\" saja tanpa baris data.";

        // Prompt per bab (acuan materi difokuskan ke bab itu, bukan seluruh daftar bab).
        $chapter_prompts = [];
        foreach ($chapters as $idx => $c) {
            $in_chapter = $in_base;
            $in_chapter['topik'] = trim((string)$c['judul']);
            $chapter_prompts[$idx] = ai_build_single_chapter_prompt($in_chapter, $c, $scope_label);
        }

        // Tahap 2: tulis semua bab PARALEL (1 permintaan per bab sekaligus).
        $chapter_results = $call_ai_batch($chapter_prompts);

        // Bab yang belum rinci diulang sekali lagi (paralel) dengan peringatan tambahan.
        $retry_idx = [];
        foreach ($chapters as $idx => $c) {
            $r = $chapter_results[$idx] ?? [false, 'Tidak ada respons.'];
            $ok_c = (bool)($r[0] ?? false);
            $doc_c = $ok_c && is_array($r[1] ?? null) ? trim((string)($r[1]['isi_dokumen'] ?? '')) : '';
            if (!$ok_c || !$doc_is_detailed($doc_c)) {
                $retry_idx[] = $idx;
            }
        }
        if ($retry_idx) {
            sleep(5);
            $retry_prompts = [];
            foreach ($retry_idx as $idx) {
                $retry_prompts[$idx] = $chapter_prompts[$idx] . $reinforce;
            }
            $retry_results = $call_ai_batch($retry_prompts);
            $ri = 0;
            foreach ($retry_idx as $idx) {
                $r2 = $retry_results[$ri++] ?? [false, 'Tidak ada respons.'];
                if (!empty($r2[0]) && is_array($r2[1] ?? null) && trim((string)($r2[1]['isi_dokumen'] ?? '')) !== '') {
                    $chapter_results[$idx] = $r2;
                }
            }
        }

        // Tahap 3: bab yang masih gagal dicoba terakhir secara berurutan (maks 4 bab)
        // agar dokumen tetap lengkap walau kuota sempat menolak permintaan paralel.
        $still = [];
        foreach ($chapters as $idx => $c) {
            $r = $chapter_results[$idx] ?? [false, 'Tidak ada respons.'];
            if (empty($r[0]) || !is_array($r[1] ?? null) || trim((string)($r[1]['isi_dokumen'] ?? '')) === '') {
                $still[] = $idx;
            }
        }
        if ($still && count($still) <= 4) {
            foreach ($still as $idx) {
                for ($try3 = 1; $try3 <= 2; $try3++) {
                    sleep($try3 === 1 ? 2 : 4);
                    [$ok3, $d3] = $call_ai($chapter_prompts[$idx] . $reinforce);
                    if ($ok3 && is_array($d3) && trim((string)($d3['isi_dokumen'] ?? '')) !== '') {
                        $chapter_results[$idx] = [$ok3, $d3];
                        break;
                    }
                }
            }
        }

        $chapter_docs = [];
        $tp_list = [];
        $fail_msgs = [];
        foreach ($chapters as $idx => $c) {
            $r = $chapter_results[$idx] ?? [false, 'Tidak ada respons.'];
            $ok_c = (bool)($r[0] ?? false);
            $data_c = is_array($r[1] ?? null) ? $r[1] : null;
            $no_c = (int)$c['no'];
            if ($ok_c && is_array($data_c) && trim((string)($data_c['isi_dokumen'] ?? '')) !== '') {
                $chapter_docs[] = trim($fix_identity(ai_remove_signature_block(ai_normalize_escaped_text((string)$data_c['isi_dokumen']))));
                if (trim((string)($data_c['tp'] ?? '')) !== '') $tp_list[] = 'Bab ' . $no_c . ': ' . trim((string)$data_c['tp']);
            } else {
                $fail_msgs[] = 'Bab ' . $no_c . ': ' . (is_string($r[1] ?? null) ? $r[1] : 'respons kosong');
                $chapter_docs[] = $label_jenis . ' BAB ' . $no_c . ': ' . trim((string)$c['judul']) . "\n"
                    . "(Bagian bab ini gagal dibuat otomatis. Silakan generate ulang khusus bab ini.)";
            }
        }

        // Bila masih ada bab gagal, jangan hampir gagal: hosting tertentu memblokir
        // banyak koneksi paralel. Coba SATU panggilan biasa (pola lama yang terbukti
        // sukses untuk 4 bab) selama waktu masih memungkinkan.
        if ($fail_msgs && (microtime(true) - $t_branch) < 200) {
            $in_one = $in_base;
            $in_one['topik'] = implode(', ', array_map(function ($c) {
                return 'Bab ' . (int)$c['no'] . ' - ' . trim((string)$c['judul']);
            }, $chapters));
            [$ok_f, $data_f] = $call_ai(ai_build_perangkat_prompt($in_one));
            if (!$ok_f && is_string($data_f)) {
                // Ulangi sekali dengan peringatan rinci (materi minimum tetap terbaca).
                [$ok_f, $data_f] = $call_ai(ai_build_perangkat_prompt($in_one) . $reinforce);
            }
            if ($ok_f && is_array($data_f) && trim((string)($data_f['isi_dokumen'] ?? '')) !== '') {
                foreach (['judul', 'cp', 'tp', 'materi', 'tujuan_pembelajaran', 'indikator', 'deskripsi', 'isi_dokumen'] as $f) {
                    if (isset($data_f[$f]) && is_string($data_f[$f])) {
                        $data_f[$f] = $fix_identity($data_f[$f]);
                    }
                }
                $data_f['isi_dokumen'] = $fix_identity(ai_rewrite_signature_block((string)$data_f['isi_dokumen'], $identitas_resmi));
                echo json_encode([
                    'ok' => true,
                    'provider' => $cfg['provider'],
                    'model' => $cfg['provider'] === 'openai' ? ($cfg['openai_model'] ?: 'default') : ($cfg['gemini_model'] ?: 'auto'),
                    'jenis_perangkat' => $jenis,
                    'dokumen' => $data_f,
                    'catatan' => $acuan_catatan . ' Pemetaan bab/semester adalah usulan ATP berdasarkan CP + buku teks resmi; guru wajib mencocokkan dengan buku yang dipakai di madrasah.'
                        . ' Catatan sistem: dokumen dibuat dalam satu proses agar seluruh bab lengkap.',
                ]);
                exit;
            }
            if (count($fail_msgs) === count($chapters)) {
                $fail_msgs[] = is_string($data_f) ? $data_f : '';
                echo json_encode(['ok' => false, 'msg' => 'Semua bab gagal dibuat. ' . mb_substr(implode(' | ', array_filter($fail_msgs)), 0, 400)]);
                exit;
            }
        }

        $is_lkpd = (stripos($jenis, 'lkpd') !== false || stripos($jenis, 'lembar kerja') !== false);
        $signature = $is_lkpd ? '' : ai_signature_canonical_text($identitas_resmi);

        $isi = $fix_identity($header . "\n\n" . implode("\n\n", $chapter_docs) . ($signature !== '' ? "\n\n" . $signature : ''));
        $data = [
            'judul' => $judul_full,
            'cp' => $cp_text_global !== '' ? $cp_text_global : implode("\n", $cp_list),
            'tp' => implode("\n", $tp_list),
            'materi' => implode("\n", $materi_list),
            'tujuan_pembelajaran' => 'Tujuan pembelajaran dirinci per bab dan per pertemuan (lihat isi dokumen).',
            'indikator' => 'Indikator ketercapaian dirinci per bab (lihat isi dokumen).',
            'deskripsi' => $jenis . ' ' . $mapel_nama . ' ' . $kelas_nama . ' ' . $scope_label . ' memuat seluruh ' . count($chapters) . ' bab secara lengkap.',
            'isi_dokumen' => $isi,
        ];
        echo json_encode([
            'ok' => true,
            'provider' => $cfg['provider'],
            'model' => $cfg['provider'] === 'openai' ? ($cfg['openai_model'] ?: 'default') : ($cfg['gemini_model'] ?: 'auto'),
            'jenis_perangkat' => $jenis,
            'dokumen' => $data,
            'catatan' => $acuan_catatan . ' Pemetaan bab/semester adalah usulan ATP berdasarkan CP + buku teks resmi; guru wajib mencocokkan dengan buku yang dipakai di madrasah.'
                . ($fail_msgs ? ' Catatan sistem: ' . mb_substr(implode(' | ', $fail_msgs), 0, 300) : ''),
        ]);
        exit;
    }

    if ($stage === 'plan') {
        // Jenis perangkat ini tidak memakai mode per-bab; klien akan memakai mode normal.
        echo json_encode(['ok' => false, 'plan_unavailable' => true]);
        exit;
    }

    $prompt = ai_build_perangkat_prompt($in_base);
    [$ok, $data] = $call_ai($prompt);
    // Validasi khusus Modul/RPP: pastikan bagian Asesmen, Remedial, dan Refleksi benar-benar rinci.
    if ($ok && is_array($data) && ($jenis === 'Modul Ajar' || $jenis === 'RPP' || preg_match('/Modul|RPP/i', $jenis))) {
        $doc_check = function (string $t): bool {
            return mb_strlen($t) >= 5000
                && stripos($t, 'rubrik') !== false
                && stripos($t, 'remedial') !== false
                && stripos($t, 'refleksi guru') !== false
                && stripos($t, 'asesmen') !== false
                && !ai_asesmen_missing_options($t);
        };
        if (!$doc_check(trim((string)($data['isi_dokumen'] ?? '')))) {
            $reinforce = "\n\nPERINGATAN TAMBAHAN DARI SISTEM: Hasil sebelumnya TERLALU SINGKAT pada bagian asesmen, remedial/pengayaan, dan refleksi, dan/atau soal Pilihan Ganda/Pilihan Ganda Kompleks tidak disertai pilihan jawaban. Tulis ULANG secara RINCI: sertakan tabel rubrik 4 level, tabel program remedial, tabel program pengayaan, tabel refleksi murid 5-7 butir, tabel pemetaan kemampuan murid, dan tabel evaluasi strategi guru. Setiap soal Pilihan Ganda WAJIB dengan opsi A., B., C., D. lalu kunci 1 huruf; setiap Pilihan Ganda Kompleks WAJIB dengan opsi A., B., C., D. lalu kunci 2 huruf. DILARANG hanya menulis pertanyaan dan kunci tanpa pilihan jawaban. Tabel Program Remedial, Pengayaan, dan Refleksi WAJIB ditulis sebagai tabel BERISI BARIS DATA nyata (baris header lalu 2-3 baris data pada baris terpisah), DILARANG menulis kata \"Tabel:\" saja tanpa baris data.";
            [$ok2, $data2] = $call_ai($prompt . $reinforce);
            if ($ok2 && is_array($data2) && trim((string)($data2['isi_dokumen'] ?? '')) !== '') {
                $ok = true;
                $data = $data2;
            }
        }
    }
    if (!$ok) {
        echo json_encode(['ok' => false, 'msg' => is_string($data) ? $data : 'Gagal generate perangkat.']);
        exit;
    }
    if (is_array($data)) {
        foreach (['judul', 'cp', 'tp', 'materi', 'tujuan_pembelajaran', 'indikator', 'deskripsi', 'isi_dokumen'] as $f) {
            if (isset($data[$f]) && is_string($data[$f])) {
                $data[$f] = $fix_identity($data[$f]);
            }
        }
        $is_lkpd = (stripos($jenis, 'lkpd') !== false || stripos($jenis, 'lembar kerja') !== false);
        if (!$is_lkpd) {
            $data['isi_dokumen'] = ai_rewrite_signature_block($data['isi_dokumen'], $identitas_resmi);
            if (($jenis === 'Modul Ajar' || $jenis === 'RPP' || preg_match('/Modul|RPP/i', $jenis))
                && stripos($data['isi_dokumen'], 'Mengetahui') === false) {
                $data['isi_dokumen'] = rtrim($data['isi_dokumen']) . "\n\n" . ai_signature_canonical_text($identitas_resmi);
            }
        } else {
            $data['isi_dokumen'] = ai_remove_signature_block($data['isi_dokumen']);
        }
    }
    echo json_encode([
        'ok' => true,
        'provider' => $cfg['provider'],
        'model' => $cfg['provider'] === 'openai' ? ($cfg['openai_model'] ?: 'default') : ($cfg['gemini_model'] ?: 'auto'),
        'jenis_perangkat' => $jenis,
        'dokumen' => $data,
        'catatan' => $acuan_catatan . ' Pemetaan bab/semester adalah usulan ATP berdasarkan CP + buku teks resmi; guru wajib mencocokkan dengan buku yang dipakai di madrasah.',
    ]);
    exit;
}

if ($aksi === 'simpan') {
    $raw = file_get_contents('php://input');
    $payload = json_decode((string)$raw, true);
    if (!is_array($payload)) {
        $payload = $_POST;
    }
    $doc = is_array($payload['dokumen'] ?? null) ? $payload['dokumen'] : $payload;
    $jenis = trim((string)($payload['jenis_perangkat'] ?? $doc['jenis_perangkat'] ?? 'Modul Ajar'));
    if (!in_array($jenis, $jenis_allow, true)) {
        $jenis = 'Modul Ajar';
    }
    $judul = trim((string)($payload['judul'] ?? $doc['judul'] ?? ''));
    if ($judul === '') {
        $topik_j = trim((string)($payload['topik'] ?? ''));
        if ($topik_j !== '') {
            $judul = $jenis . ' — ' . mb_substr($topik_j, 0, 80);
        } else {
            [$mapel_nama_s, $kelas_nama_s] = ai_perangkat_nama_mapel_kelas($pdo, (int)($payload['id_mapel'] ?? 0), (int)($payload['id_kelas'] ?? 0));
            $judul = $jenis . ($mapel_nama_s !== '' ? ' — ' . $mapel_nama_s : '') . ($kelas_nama_s !== '' ? ' (' . $kelas_nama_s . ')' : '');
        }
    }
    if ($judul === '') {
        $judul = $jenis;
    }
    $id_mapel = (int)($payload['id_mapel'] ?? 0) ?: null;
    $id_kelas = (int)($payload['id_kelas'] ?? 0) ?: null;
    $materi_tp = trim((string)($payload['topik'] ?? $doc['topik'] ?? ''));
    $semester = trim((string)($payload['semester'] ?? ''));
    if ($semester !== '' && !in_array($semester, ['Semester 1', 'Semester 2'], true)) {
        $semester = mb_substr($semester, 0, 20);
    }
    $tahun_ajaran = trim((string)($payload['tahun_ajaran'] ?? ''));
    $status = in_array($payload['status'] ?? '', ['Draft', 'Aktif', 'Arsip'], true) ? $payload['status'] : 'Aktif';
    $cp = trim((string)($doc['cp'] ?? ''));
    $tp = trim((string)($doc['tp'] ?? ''));
    $materi = ai_reflow_materi_items(trim((string)($payload['materi'] ?? $doc['materi'] ?? '')));
    $tujuan = trim((string)($doc['tujuan_pembelajaran'] ?? ''));
    $indikator = trim((string)($doc['indikator'] ?? ''));
    $deskripsi = trim((string)($doc['deskripsi'] ?? ''));
    $isi = trim((string)($doc['isi_dokumen'] ?? ''));
    if ($deskripsi === '') {
        $deskripsi = 'Dokumen ' . $jenis . ' hasil generate otomatis.';
    }

    try {
        $stmt = $pdo->prepare("
            INSERT INTO tb_perangkat_pembelajaran (
                id_guru, jenis_perangkat, judul, id_mapel, id_kelas, materi_tp,
                semester, tahun_ajaran, file_path, status, cp, tp, materi,
                tujuan_pembelajaran, indikator, deskripsi, isi_dokumen
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $guru_id, $jenis, $judul, $id_mapel, $id_kelas, ($materi_tp !== '' ? $materi_tp : null),
            ($semester !== '' ? $semester : null), ($tahun_ajaran !== '' ? $tahun_ajaran : null),
            $status,
            ($cp !== '' ? $cp : null), ($tp !== '' ? $tp : null), ($materi !== '' ? $materi : null),
            ($tujuan !== '' ? $tujuan : null), ($indikator !== '' ? $indikator : null), $deskripsi,
            ($isi !== '' ? $isi : null),
        ]);
        $new_id = (int)$pdo->lastInsertId();
    } catch (Exception $e) {
        echo json_encode(['ok' => false, 'msg' => 'Gagal menyimpan: ' . $e->getMessage()]);
        exit;
    }
    echo json_encode(['ok' => true, 'id' => $new_id, 'judul' => $judul]);
    exit;
}

if ($aksi === 'detail') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id <= 0) {
        echo json_encode(['ok' => false, 'msg' => 'ID tidak valid.']);
        exit;
    }
    $st = $pdo->prepare("
        SELECT p.*, m.nama_mapel, k.nama_kelas
        FROM tb_perangkat_pembelajaran p
        LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = p.id_mapel
        LEFT JOIN tb_kelas k ON k.id_kelas = p.id_kelas
        WHERE p.id = ? AND p.id_guru = ?
    ");
    $st->execute([$id, $guru_id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        echo json_encode(['ok' => false, 'msg' => 'Dokumen tidak ditemukan.']);
        exit;
    }
    echo json_encode(['ok' => true, 'dokumen' => $row]);
    exit;
}

if ($aksi === 'resolve_image') {
    $desc = trim((string)($_GET['desc'] ?? $_POST['desc'] ?? ''));
    if ($desc === '') {
        echo json_encode(['ok' => false, 'url' => '']);
        exit;
    }
    [$filePath, $data] = ai_resolve_image_file($desc);
    $hash = md5($desc);
    if ($filePath !== '' && is_file($filePath)) {
        echo json_encode(['ok' => true, 'url' => '../uploads/ai_images/img_' . $hash . '.jpg']);
    } else {
        echo json_encode(['ok' => false, 'url' => '']);
    }
    exit;
}

if ($aksi === 'unduh' || $aksi === 'unduh_paket') {
    // Unduh PDF/DOCX/XLSX. Sumber: payload JSON preview (aksi=unduh) atau id DB (aksi=unduh_paket).
    $id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
    $format = strtolower(trim((string)($_GET['format'] ?? $_POST['format'] ?? '')));

    if ($aksi === 'unduh') {
        $raw = file_get_contents('php://input');
        $payload = json_decode((string)$raw, true);
        if (!is_array($payload)) {
            $payload = $_POST;
        }
        if ($format === '' && !empty($payload['format'])) {
            $format = strtolower(trim((string)$payload['format']));
        }
        if ($format === 'xls') $format = 'xlsx';
        if ($format === 'doc') $format = 'docx';
        if (!in_array($format, ['pdf', 'docx', 'xlsx'], true)) $format = 'pdf';

        $doc = is_array($payload['dokumen'] ?? null) ? $payload['dokumen'] : $payload;
        $jenis = trim((string)($payload['jenis_perangkat'] ?? $doc['jenis_perangkat'] ?? 'Modul Ajar'));
        if (!in_array($jenis, $jenis_allow, true)) $jenis = 'Modul Ajar';
        $judul = trim((string)($payload['judul'] ?? $doc['judul'] ?? $jenis));
        $dok = [
            'jenis_perangkat' => $jenis,
            'judul' => $judul !== '' ? $judul : $jenis,
            'cp' => trim((string)($doc['cp'] ?? '')),
            'tp' => trim((string)($doc['tp'] ?? '')),
            'materi' => trim((string)($doc['materi'] ?? '')),
            'tujuan_pembelajaran' => trim((string)($doc['tujuan_pembelajaran'] ?? '')),
            'indikator' => trim((string)($doc['indikator'] ?? '')),
            'deskripsi' => trim((string)($doc['deskripsi'] ?? '')),
            'isi_dokumen' => trim((string)($doc['isi_dokumen'] ?? '')),
            'mapel' => trim((string)($payload['mapel'] ?? '')),
            'kelas' => trim((string)($payload['kelas'] ?? '')),
            'semester' => trim((string)($payload['semester'] ?? '')),
            'tahun_ajaran' => trim((string)($payload['tahun_ajaran'] ?? '')),
            'topik' => trim((string)($payload['topik'] ?? '')),
        ];

        $profil_paket = getSchoolProfile($pdo);
        $guru_paket = trim((string)($_SESSION['nama_guru'] ?? $_SESSION['nama'] ?? $_SESSION['username'] ?? ''));
        $nip_guru_paket = '';
        try {
            $st_gp = $pdo->prepare("SELECT nama_guru, nuptk FROM tb_guru WHERE id_guru = ? LIMIT 1");
            $st_gp->execute([$guru_id]);
            $row_gp = $st_gp->fetch(PDO::FETCH_ASSOC) ?: [];
            if (trim((string)($row_gp['nama_guru'] ?? '')) !== '') {
                $guru_paket = trim((string)$row_gp['nama_guru']);
            }
            $nip_guru_paket = trim((string)($row_gp['nuptk'] ?? ''));
        } catch (Throwable $e) {
        }
        $kepala_paket = trim((string)($profil_paket['nama_kepala'] ?? ''));
        if ($kepala_paket === '') {
            $kepala_paket = trim((string)($profil_paket['kepala_madrasah'] ?? ''));
        }
        $identity_paket = [
            'guru' => $guru_paket,
            'nip_guru' => $nip_guru_paket,
            'kepala_madrasah' => $kepala_paket,
            'nip_kepala' => trim((string)($profil_paket['nip_kepala'] ?? '')),
            'madrasah' => trim((string)($profil_paket['nama_madrasah'] ?? '')),
            'tempat' => trim((string)($profil_paket['tempat_jadwal'] ?? '')),
            'tanggal' => ai_tanggal_indonesia(),
            'mapel' => $dok['mapel'],
            'kelas' => $dok['kelas'],
            'fase' => ai_fase_from_kelas($dok['kelas']),
            'semester' => $dok['semester'],
            'tahun_ajaran' => $dok['tahun_ajaran'],
        ];
    } else {
        if ($format === 'xls') $format = 'xlsx';
        if ($format === 'doc') $format = 'docx';
        if (!in_array($format, ['pdf', 'docx', 'xlsx'], true)) $format = 'pdf';

        if ($id <= 0) {
            while (ob_get_level()) { ob_end_clean(); }
            header('Content-Type: application/json');
            http_response_code(400);
            echo json_encode(['ok' => false, 'msg' => 'ID tidak valid.']);
            exit;
        }

        $user_level = getUserLevel();
        if (in_array($user_level, ['admin', 'tata_usaha', 'kepala_madrasah'], true)) {
            $st = $pdo->prepare("
                SELECT p.*, m.nama_mapel, k.nama_kelas, g.nama_guru, g.nuptk
                FROM tb_perangkat_pembelajaran p
                LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = p.id_mapel
                LEFT JOIN tb_kelas k ON k.id_kelas = p.id_kelas
                LEFT JOIN tb_guru g ON g.id_guru = p.id_guru
                WHERE p.id = ?
            ");
            $st->execute([$id]);
        } else {
            $st = $pdo->prepare("
                SELECT p.*, m.nama_mapel, k.nama_kelas, g.nama_guru, g.nuptk
                FROM tb_perangkat_pembelajaran p
                LEFT JOIN tb_mata_pelajaran m ON m.id_mapel = p.id_mapel
                LEFT JOIN tb_kelas k ON k.id_kelas = p.id_kelas
                LEFT JOIN tb_guru g ON g.id_guru = p.id_guru
                WHERE p.id = ? AND (p.id_guru = ? OR p.id_guru = 0 OR p.id_guru IS NULL)
            ");
            $st->execute([$id, $guru_id]);
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            while (ob_get_level()) { ob_end_clean(); }
            header('Content-Type: application/json');
            http_response_code(404);
            echo json_encode(['ok' => false, 'msg' => 'Dokumen tidak ditemukan.']);
            exit;
        }
        $identity_paket = ai_perangkat_identity_from_row($pdo, $row);
        $dok = [
            'jenis_perangkat' => $row['jenis_perangkat'] ?? 'Dokumen',
            'judul' => $row['judul'] ?? 'Dokumen',
            'cp' => (string)($row['cp'] ?? ''),
            'tp' => (string)($row['tp'] ?? ''),
            'materi' => (string)($row['materi'] ?? ''),
            'tujuan_pembelajaran' => (string)($row['tujuan_pembelajaran'] ?? ''),
            'indikator' => (string)($row['indikator'] ?? ''),
            'deskripsi' => (string)($row['deskripsi'] ?? ''),
            'isi_dokumen' => (function () use ($row) {
                $isi0 = trim((string)($row['isi_dokumen'] ?? ''));
                if ($isi0 !== '') return $isi0;
                // Data lama yang isi_dokumen-nya kosong: susun dari field terpisah
                $parts = [];
                $add = function ($j, $v) use (&$parts) {
                    $v = trim((string)$v);
                    if ($v !== '' && $v !== '-') $parts[] = $j . "\n" . $v;
                };
                $add('A. CAPAIAN PEMBELAJARAN (CP)', $row['cp'] ?? '');
                $add('B. TUJUAN PEMBELAJARAN (TP)', $row['tp'] ?? '');
                $add('C. MATERI POKOK', ai_materi_pokok_combined((string)($row['materi_tp'] ?? ''), (string)($row['materi'] ?? '')));
                $add('D. TUJUAN PEMBELAJARAN KHUSUS', $row['tujuan_pembelajaran'] ?? '');
                $add('E. INDIKATOR KETERCAPAIAN', $row['indikator'] ?? '');
                $add('F. DESKRIPSI / CATATAN', $row['deskripsi'] ?? '');
                return implode("\n\n", $parts);
            })(),
            'mapel' => (string)($row['nama_mapel'] ?? ''),
            'kelas' => (string)($row['nama_kelas'] ?? ''),
            'semester' => (string)($row['semester'] ?? ''),
            'tahun_ajaran' => (string)($row['tahun_ajaran'] ?? ''),
            'topik' => (string)($row['materi_tp'] ?? ''),
        ];
    }

    require_once '../vendor/autoload.php';
    while (ob_get_level()) { ob_end_clean(); }
    header_remove('Content-Type');

    $fname_base = preg_replace('/[^A-Za-z0-9_-]+/', '_', trim((string)$dok['judul']));
    if ($fname_base === '') $fname_base = 'perangkat';
    $fname_base = substr($fname_base, 0, 80);

    if ($format === 'xlsx') {
        $xlsx_out = ai_build_perangkat_xlsx($dok, $identity_paket);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $fname_base . '.xlsx"');
        header('Access-Control-Expose-Headers: Content-Disposition');
        header('Content-Length: ' . strlen($xlsx_out));
        header('Cache-Control: max-age=0');
        header('Pragma: public');
        echo $xlsx_out;
        exit;
    }

    if ($format === 'docx' || $format === 'doc') {
        $doc_out = ai_build_perangkat_docx($dok, $identity_paket);
        $ext_out = $format === 'doc' ? 'doc' : 'docx';
        $mime_out = $format === 'doc' ? 'application/msword' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

        header('Content-Type: ' . $mime_out);
        header('Content-Disposition: attachment; filename="' . $fname_base . '.' . $ext_out . '"');
        header('Access-Control-Expose-Headers: Content-Disposition');
        header('Content-Length: ' . strlen($doc_out));
        header('Cache-Control: private, max-age=0, must-revalidate');
        header('Pragma: public');
        echo $doc_out;
        exit;
    }

    // Default PDF via Dompdf (Format Kertas Landscape F4 / Folio 330mm x 215mm)
    if (!class_exists('Dompdf\Dompdf')) {
        header('Content-Type: application/json');
        http_response_code(500);
        echo json_encode(['ok' => false, 'msg' => 'Dompdf tidak tersedia.']);
        exit;
    }
    $html = '<!DOCTYPE html><html><head><meta charset="utf-8">'
        . '<style>'
        . '@page { size: 330mm 215mm landscape; margin: 12mm 15mm; }'
        . 'body { font-family: "Helvetica Neue", Helvetica, Arial, sans-serif; font-size: 9pt; color: #111; line-height: 1.45; }'
        . 'h2 { text-align: center; font-size: 14pt; font-weight: bold; margin-bottom: 2px; }'
        . 'h3 { font-size: 11pt; border-bottom: 1.5px solid #2563eb; color: #1e3a8a; padding-bottom: 3px; margin-top: 14px; }'
        . 'table { border-collapse: collapse; width: 100%; margin: 8px 0; table-layout: auto; }'
        . 'th, td { border: 1px solid #666; padding: 4px 6px; vertical-align: top; font-size: 8pt; word-wrap: break-word; }'
        . 'th { background-color: #e2e8f0; font-weight: bold; text-align: center; }'
        . '</style></head><body>';
    $html .= '<h2>' . htmlspecialchars($dok['judul']) . '</h2>';
    $html .= '<p style="text-align:center;color:#555;font-size:8.5pt;">' . htmlspecialchars($dok['jenis_perangkat'])
        . ($dok['mapel'] !== '' ? ' | ' . htmlspecialchars($dok['mapel']) : '')
        . ($dok['kelas'] !== '' ? ' | Kelas ' . htmlspecialchars($dok['kelas']) : '')
        . ($dok['semester'] !== '' ? ' | ' . htmlspecialchars($dok['semester']) : '')
        . ($dok['tahun_ajaran'] !== '' ? ' | ' . htmlspecialchars($dok['tahun_ajaran']) : '')
        . '</p>';
    $isi_raw = trim((string)$dok['isi_dokumen']);
    $isi_html = ai_format_perangkat_html($isi_raw, true, $identity_paket);
    $has_identitas_pdf = (bool)preg_match('/A\.\s+IDENTITAS/i', $isi_raw);
    if (!$has_identitas_pdf) {
        $html .= '<h3>Identitas &amp; Capaian</h3><table>';
        foreach ([
            'Topik' => $dok['topik'], 'CP' => $dok['cp'], 'TP' => $dok['tp'],
            'Materi' => $dok['materi'], 'Tujuan Pembelajaran' => $dok['tujuan_pembelajaran'],
            'Indikator' => $dok['indikator'], 'Deskripsi' => $dok['deskripsi'],
        ] as $label => $val) {
            if (trim($val) === '') continue;
            $html .= '<tr><th style="width:160px;text-align:left;">' . htmlspecialchars($label) . '</th><td>' . nl2br(htmlspecialchars($val)) . '</td></tr>';
        }
        $html .= '</table>';
    }
    $html .= '<div style="margin-top: 10px;">' . $isi_html . '</div></body></html>';
    $dompdf = new Dompdf\Dompdf(['isHtml5ParserEnabled' => true, 'isRemoteEnabled' => true, 'defaultFont' => 'sans-serif']);
    $dompdf->loadHtml($html);
    // Kertas F4 / Folio Landscape: 330mm x 215mm = 935.43pt x 609.45pt
    $dompdf->setPaper([0, 0, 609.45, 935.43], 'landscape');
    $dompdf->render();
    $pdf_out = $dompdf->output();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $fname_base . '.pdf"');
    header('Access-Control-Expose-Headers: Content-Disposition');
    header('Content-Length: ' . strlen($pdf_out));
    header('Cache-Control: private, max-age=0, must-revalidate');
    header('Pragma: public');
    echo $pdf_out;
    exit;
}

http_response_code(400);
echo json_encode(['ok' => false, 'msg' => 'Aksi tidak dikenal.']);
