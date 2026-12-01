<?php

/**
 * Cek apakah jenis bayar berlaku untuk siswa.
 * Di form admin, tagihan_kelas berisi nama_kelas (mis. "6"); tetap dukung id_kelas string untuk data lama.
 */
function jenis_bayar_berlaku_untuk_kelas($tagihan_kelas_raw, $id_kelas_siswa, $nama_kelas_siswa) {
    $tagihan_kelas_raw = trim((string) $tagihan_kelas_raw);
    if ($tagihan_kelas_raw === '') {
        return true;
    }
    $allowed = array_map('trim', explode(',', $tagihan_kelas_raw));
    $nama = trim((string) $nama_kelas_siswa);
    $id = trim((string) $id_kelas_siswa);
    return in_array($nama, $allowed) || in_array($id, $allowed);
}

function kelas_adalah_alumni($nama_kelas) {
    return stripos(trim((string) $nama_kelas), 'alumni') !== false;
}

/**
 * Deteksi kolom tb_siswa dengan aman lintas instalasi.
 *
 * Skema asli SIMAD hanya punya `nama_siswa`. Kolom virtual `nama`, `nama_wali`,
 * `tahun_masuk`, dan `tgl_lahir` dibuat oleh pembayaran/migrasi_db.php. Di hosting
 * yang migrasinya belum dijalankan, query yang memakai `s.nama` gagal total
 * sehingga seluruh daftar (ringkasan, tagihan, riwayat, transaksi, laporan)
 * tampil kosong. Helper ini memilih kolom yang tersedia tanpa perlu ALTER TABLE.
 */
if (!function_exists('pembayaran_kolom_siswa_ada')) {
    function pembayaran_kolom_siswa_ada($koneksi, $kolom) {
        static $cache = [];
        $key = is_object($koneksi)
            ? (function_exists('spl_object_id') ? (string) spl_object_id($koneksi) : spl_object_hash($koneksi))
            : (string) $koneksi;
        $kolom = preg_replace('/[^a-z0-9_]/i', '', (string) $kolom);
        if ($kolom === '') {
            return false;
        }
        if (!isset($cache[$key])) {
            $cache[$key] = [];
        }
        if (!array_key_exists($kolom, $cache[$key])) {
            $ada = false;
            $q = mysqli_query($koneksi, "SHOW COLUMNS FROM tb_siswa LIKE '$kolom'");
            if ($q && mysqli_num_rows($q) > 0) {
                $ada = true;
            }
            $cache[$key][$kolom] = $ada;
        }
        return $cache[$key][$kolom];
    }
}

/**
 * Ekspresi SQL nama siswa. Selalu menghasilkan kolom bernama `nama`.
 * Contoh: pembayaran_nama_siswa_sql($koneksi, 's') => "s.nama" atau "s.nama_siswa".
 */
if (!function_exists('pembayaran_nama_siswa_sql')) {
    function pembayaran_nama_siswa_sql($koneksi, $alias = 's') {
        $alias = preg_replace('/[^a-z0-9_]/i', '', (string) $alias);
        if ($alias === '') {
            $alias = 's';
        }
        return $alias . '.' . (pembayaran_kolom_siswa_ada($koneksi, 'nama') ? 'nama' : 'nama_siswa');
    }
}

/**
 * Ambil nama siswa dari baris hasil query, mendukung `nama` maupun `nama_siswa`.
 */
if (!function_exists('pembayaran_nama_siswa_dari_baris')) {
    function pembayaran_nama_siswa_dari_baris($row) {
        if (!is_array($row)) {
            return '';
        }
        return (string) ($row['nama'] ?? $row['nama_siswa'] ?? '');
    }
}

/**
 * Cache data pembayaran per koneksi.
 *
 * Halaman ringkasan/dashboard memanggil cek_tagihan_tunggakan() untuk setiap siswa.
 * Tanpa cache, satu siswa menghasilkan puluhan query (jenis bayar, pembayaran,
 * arsip, pengaturan) sehingga di hosting dengan batas waktu ketat halaman
 * molor/freeze. Cache ini memuat semua data sekali per request.
 */
if (!function_exists('pembayaran_cache_ref')) {
    function &pembayaran_cache_ref($koneksi) {
        static $caches = [];
        $key = is_object($koneksi)
            ? (function_exists('spl_object_id') ? (string) spl_object_id($koneksi) : spl_object_hash($koneksi))
            : (string) $koneksi;
        if (!isset($caches[$key])) {
            $caches[$key] = [
                'loaded' => false,
                'tahun_aktif' => '',
                'tanggal_mulai' => '',
                'jenis' => [],
                'siswa' => [],
                'bayar' => [],
                'tahun_siswa' => [],
            ];
        }
        return $caches[$key];
    }
}

if (!function_exists('pembayaran_cache_load')) {
    function pembayaran_cache_load($koneksi) {
        $c = &pembayaran_cache_ref($koneksi);
        if (!empty($c['loaded'])) {
            return $c;
        }
        $c['loaded'] = true;

        // Pastikan skema tambahan sudah ada sebelum query cache.
        ensure_pengaturan_tanggal_mulai_column($koneksi);
        ensure_pembayaran_tahun_ajaran_column($koneksi);
        ensure_pembayaran_arsip_table($koneksi);
        ensure_siswa_tanggal_masuk_column($koneksi);

        // Pengaturan tahun ajaran aktif.
        $q = mysqli_query($koneksi, "SELECT tahun_ajaran, tanggal_mulai_tahun_ajaran FROM pengaturan WHERE id_pengaturan = 1 LIMIT 1");
        $row = $q ? mysqli_fetch_assoc($q) : null;
        if ($row) {
            $c['tahun_aktif'] = trim((string) ($row['tahun_ajaran'] ?? ''));
            $c['tanggal_mulai'] = trim((string) ($row['tanggal_mulai_tahun_ajaran'] ?? ''));
        }
        if ($c['tahun_aktif'] === '') {
            $year = (int) date('Y');
            $month = (int) date('n');
            $c['tahun_aktif'] = $month >= 7 ? $year . '/' . ($year + 1) : ($year - 1) . '/' . $year;
        }
        if ($c['tanggal_mulai'] === '') {
            $c['tanggal_mulai'] = default_tanggal_mulai_tahun_ajaran($c['tahun_aktif']);
        }

        // Seluruh jenis bayar aktif.
        $q = mysqli_query($koneksi, "SELECT * FROM jenis_bayar WHERE status = 'Aktif' ORDER BY tipe_bayar ASC");
        if ($q) {
            while ($jb = mysqli_fetch_assoc($q)) {
                $c['jenis'][] = $jb;
            }
        }

        // Seluruh siswa beserta kelasnya (kolom tanggal opsional agar tetap jalan
        // di hosting yang tidak mengizinkan ALTER TABLE).
        $has_tanggal = false;
        $has_tahun_masuk = false;
        $q_col = mysqli_query($koneksi, "SHOW COLUMNS FROM tb_siswa LIKE 'tanggal_masuk'");
        if ($q_col && mysqli_num_rows($q_col) > 0) {
            $has_tanggal = true;
        }
        $q_col = mysqli_query($koneksi, "SHOW COLUMNS FROM tb_siswa LIKE 'tahun_masuk'");
        if ($q_col && mysqli_num_rows($q_col) > 0) {
            $has_tahun_masuk = true;
        }
        $sel_tanggal = $has_tanggal ? 's.tanggal_masuk' : "'' AS tanggal_masuk";
        $sel_tahun_masuk = $has_tahun_masuk ? 's.tahun_masuk' : "'' AS tahun_masuk";
        $sel_nama = pembayaran_nama_siswa_sql($koneksi, 's');
        $q = mysqli_query($koneksi, "
            SELECT s.nisn, $sel_nama AS nama, s.id_kelas, k.nama_kelas, $sel_tanggal, $sel_tahun_masuk
            FROM tb_siswa s
            JOIN tb_kelas k ON s.id_kelas = k.id_kelas
        ");
        if ($q) {
            while ($s = mysqli_fetch_assoc($q)) {
                $c['siswa'][(string) $s['nisn']] = $s;
            }
        }

        // Rekap pembayaran + arsip per (nisn, jenis, tahun) dalam SATU query.
        $add_rekap = static function (array &$cache, array $r): void {
            $nisn = (string) ($r['nisn'] ?? '');
            $id_jenis = (string) ($r['id_jenis_bayar'] ?? '');
            $tahun = trim((string) ($r['tahun_ajaran'] ?? ''));
            if ($nisn === '' || $tahun === '') {
                return;
            }
            $months_baru = normalisasi_bulan_bayar_list($r['bulan_bayar'] ?? '');
            $total_baru = (int) ($r['total'] ?? 0);
            if (isset($cache['bayar'][$nisn][$id_jenis][$tahun])) {
                $lama = $cache['bayar'][$nisn][$id_jenis][$tahun];
                $months_baru = array_values(array_unique(array_merge($lama['months'], $months_baru)));
                $total_baru += (int) ($lama['total'] ?? 0);
            }
            $cache['bayar'][$nisn][$id_jenis][$tahun] = [
                'months' => $months_baru,
                'total' => $total_baru,
            ];
            $cache['tahun_siswa'][$nisn][$tahun] = true;
        };

        $sql_rekap = "
            SELECT nisn, id_jenis_bayar, tahun_ajaran,
                   GROUP_CONCAT(bulan_bayar SEPARATOR ',') AS bulan_bayar,
                   COALESCE(SUM(jumlah_bayar), 0) AS total
            FROM (
                SELECT nisn, id_jenis_bayar, tahun_ajaran, bulan_bayar, jumlah_bayar FROM pembayaran
                UNION ALL
                SELECT nisn, id_jenis_bayar, tahun_ajaran, bulan_bayar, jumlah_bayar FROM pembayaran_arsip
            ) t
            WHERE tahun_ajaran IS NOT NULL AND tahun_ajaran <> ''
            GROUP BY nisn, id_jenis_bayar, tahun_ajaran
        ";
        $q = mysqli_query($koneksi, $sql_rekap);
        if ($q) {
            while ($r = mysqli_fetch_assoc($q)) {
                $add_rekap($c, $r);
            }
        } else {
            // Fallback: query per tabel bila UNION/GROUP_CONCAT tidak didukung
            // atau salah satu tabel punya skema berbeda.
            foreach (['pembayaran', 'pembayaran_arsip'] as $tabel) {
                $qt = mysqli_query($koneksi, "
                    SELECT nisn, id_jenis_bayar, tahun_ajaran,
                           GROUP_CONCAT(bulan_bayar SEPARATOR ',') AS bulan_bayar,
                           COALESCE(SUM(jumlah_bayar), 0) AS total
                    FROM $tabel
                    WHERE tahun_ajaran IS NOT NULL AND tahun_ajaran <> ''
                    GROUP BY nisn, id_jenis_bayar, tahun_ajaran
                ");
                if (!$qt) {
                    continue;
                }
                while ($r = mysqli_fetch_assoc($qt)) {
                    $add_rekap($c, $r);
                }
            }
        }
        foreach ($c['tahun_siswa'] as $nisn => $tahun_map) {
            $c['tahun_siswa'][$nisn] = array_keys($tahun_map);
        }

        return $c;
    }
}


/**
 * Cek apakah alumni masih memiliki tagihan/tunggakan yang belum dibayar.
 * Alumni tetap ditampilkan (dan tidak dihapus) sampai tagihannya dibayarkan.
 */
function alumni_masih_punya_tagihan($koneksi, $nisn) {
    $nisn = trim((string) $nisn);
    if ($nisn === '') {
        return false;
    }

    if (cek_tunggakan_tahun_ajaran_lama($koneksi, $nisn)) {
        return true;
    }

    $berjalan = trim((string) tahun_ajaran_berjalan($koneksi));
    if ($berjalan === '') {
        return false;
    }

    // Alumni tidak ditagih untuk tahun ajaran baru; acuan = tahun terakhir mereka.
    $aktif = trim((string) get_tahun_ajaran_aktif($koneksi));
    $tahun_alumni = ($berjalan === $aktif) ? tahun_ajaran_sebelumnya($berjalan) : $berjalan;
    if (trim((string) $tahun_alumni) === '') {
        return false;
    }

    return (bool) cek_tagihan_tunggakan($koneksi, $nisn, $tahun_alumni);
}

/**
 * Data siswa adalah milik SIMAD (`tb_siswa`). Modul Pembayaran tidak boleh
 * menghapus siswa, termasuk alumni yang sudah lunas.
 */
function hapus_siswa_alumni_jika_lunas($koneksi, $nisn, $tahun_ajaran_aktif = null) {
    return false;
}

function daftar_siswa_alumni_lunas($koneksi, $tahun_ajaran_aktif = null, $limit = 200) {
    $tahun_ajaran_aktif = trim((string) ($tahun_ajaran_aktif ?? get_tahun_ajaran_aktif($koneksi)));
    $limit = max(1, (int) $limit);
    $sel_nama = pembayaran_nama_siswa_sql($koneksi, 's');
    $q_alumni = mysqli_query(
        $koneksi,
        "SELECT s.nisn, $sel_nama AS nama
         FROM tb_siswa s
         JOIN tb_kelas k ON s.id_kelas = k.id_kelas
         WHERE LOWER(k.nama_kelas) LIKE '%alumni%'
         ORDER BY $sel_nama ASC
         LIMIT $limit"
    );
    if (!$q_alumni) {
        return [];
    }

    $alumni_lunas = [];
    while ($row = mysqli_fetch_assoc($q_alumni)) {
        $nisn = trim((string) ($row['nisn'] ?? ''));
        if ($nisn !== '' && !alumni_masih_punya_tagihan($koneksi, $nisn)) {
            $alumni_lunas[] = $row;
        }
    }

    return $alumni_lunas;
}

/**
 * Tidak ada lagi penghapusan siswa dari modul Pembayaran: data siswa dikelola SIMAD.
 * Fungsi dipertahankan agar pemanggil lama tidak error.
 */
function hapus_semua_siswa_alumni_lunas($koneksi, $tahun_ajaran_aktif = null, $limit = 200) {
    return 0;
}

/**
 * Map bulan akademik (nama: Juli..Juni) => pembayaran pertama yang melunasi bulan itu.
 * Satu baris pembayaran bisa berisi banyak bulan di kolom bulan_bayar (dipisah koma), seperti di transaksi.
 *
 * @return array<string, array<string, mixed>>
 */
function bulanan_map_pembayaran_per_bulan($koneksi, $nisn, $id_jenis_bayar, $tahun_ajaran = null) {
    $nisn_esc = mysqli_real_escape_string($koneksi, (string) $nisn);
    $id_esc = mysqli_real_escape_string($koneksi, (string) $id_jenis_bayar);
    $tahun_filter = '';
    if ($tahun_ajaran !== null && trim((string) $tahun_ajaran) !== '') {
        ensure_pembayaran_tahun_ajaran_column($koneksi);
        $tahun_esc = mysqli_real_escape_string($koneksi, (string) $tahun_ajaran);
        $tahun_filter = " AND tahun_ajaran = '$tahun_esc'";
    }
    $q = mysqli_query(
        $koneksi,
        "SELECT bulan_bayar, tgl_bayar, jumlah_bayar FROM pembayaran
         WHERE nisn = '$nisn_esc' AND id_jenis_bayar = '$id_esc'$tahun_filter
         ORDER BY tgl_bayar ASC, id_pembayaran ASC"
    );
    $map = [];
    if (!$q) {
        return $map;
    }
    while ($row = mysqli_fetch_assoc($q)) {
        $raw = trim((string) ($row['bulan_bayar'] ?? ''));
        if ($raw === '') {
            continue;
        }
        $parts = array_map('trim', explode(',', $raw));
        $parts = array_values(array_filter($parts, static function ($x) {
            return $x !== '';
        }));
        $n = count($parts);
        if ($n < 1) {
            continue;
        }
        $amt = (int) ($row['jumlah_bayar'] ?? 0);
        $per = (int) round($amt / $n);
        foreach ($parts as $pm) {
            if (!isset($map[$pm])) {
                $map[$pm] = [
                    'tgl_bayar' => $row['tgl_bayar'],
                    'jumlah' => $per,
                ];
            }
        }
    }
    return $map;
}

function get_tahun_ajaran_aktif($koneksi) {
    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }
    if (!empty($c['tahun_aktif'])) {
        return $c['tahun_aktif'];
    }

    $year = (int) date('Y');
    $month = (int) date('n');
    return $month >= 7 ? $year . '/' . ($year + 1) : ($year - 1) . '/' . $year;
}

function default_tanggal_mulai_tahun_ajaran($tahun_ajaran) {
    if (preg_match('/^(\d{4})\s*\/\s*(\d{4})$/', trim((string) $tahun_ajaran), $m)) {
        return $m[1] . '-07-01';
    }

    return date('Y') . '-07-01';
}

function ensure_pengaturan_tanggal_mulai_column($koneksi) {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $col = mysqli_query($koneksi, "SHOW COLUMNS FROM pengaturan LIKE 'tanggal_mulai_tahun_ajaran'");
    if ($col && mysqli_num_rows($col) > 0) {
        $q = mysqli_query($koneksi, "SELECT tahun_ajaran, tanggal_mulai_tahun_ajaran FROM pengaturan WHERE id_pengaturan = 1 LIMIT 1");
        if ($q && $row = mysqli_fetch_assoc($q)) {
            if (trim((string)($row['tanggal_mulai_tahun_ajaran'] ?? '')) === '') {
                $default = mysqli_real_escape_string($koneksi, default_tanggal_mulai_tahun_ajaran($row['tahun_ajaran'] ?? ''));
                mysqli_query($koneksi, "UPDATE pengaturan SET tanggal_mulai_tahun_ajaran = '$default' WHERE id_pengaturan = 1");
            }
        }
        return;
    }

    mysqli_query($koneksi, "ALTER TABLE pengaturan ADD tanggal_mulai_tahun_ajaran DATE NULL AFTER tahun_ajaran");
    $q = mysqli_query($koneksi, "SELECT tahun_ajaran FROM pengaturan WHERE id_pengaturan = 1 LIMIT 1");
    $row = $q ? mysqli_fetch_assoc($q) : null;
    $default = mysqli_real_escape_string($koneksi, default_tanggal_mulai_tahun_ajaran($row['tahun_ajaran'] ?? ''));
    mysqli_query($koneksi, "UPDATE pengaturan SET tanggal_mulai_tahun_ajaran = '$default' WHERE id_pengaturan = 1");
}

function get_tanggal_mulai_tahun_ajaran_aktif($koneksi) {
    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }
    if (!empty($c['tanggal_mulai']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $c['tanggal_mulai'])) {
        return $c['tanggal_mulai'];
    }
    return default_tanggal_mulai_tahun_ajaran(get_tahun_ajaran_aktif($koneksi));
}

function tahun_ajaran_aktif_sudah_mulai($koneksi) {
    $mulai = DateTime::createFromFormat('Y-m-d', get_tanggal_mulai_tahun_ajaran_aktif($koneksi));
    if (!$mulai) {
        return true;
    }

    $today = new DateTime(date('Y-m-d'));
    return $today >= $mulai;
}

/**
 * Tahun ajaran yang sedang berjalan (acuan tagihan aktif).
 * - Sebelum Tanggal Mulai Tahun Ajaran aktif → tahun ajaran sebelumnya masih berjalan.
 * - Pada/sesudah Tanggal Mulai Tahun Ajaran aktif → tahun ajaran aktif berjalan,
 *   dan tahun ajaran sebelumnya berubah menjadi tunggakan.
 */
function tahun_ajaran_berjalan($koneksi) {
    $aktif = get_tahun_ajaran_aktif($koneksi);
    if (tahun_ajaran_aktif_sudah_mulai($koneksi)) {
        return $aktif;
    }

    $sebelumnya = tahun_ajaran_sebelumnya($aktif);
    return $sebelumnya !== '' ? $sebelumnya : $aktif;
}

function tahun_ajaran_boleh_ditagihkan($koneksi, $tahun_ajaran) {
    $tahun_ajaran = trim((string) $tahun_ajaran);
    if ($tahun_ajaran !== get_tahun_ajaran_aktif($koneksi)) {
        return true;
    }

    return tahun_ajaran_aktif_sudah_mulai($koneksi);
}

function limit_index_bulan_tahun_ajaran($koneksi, $tahun_ajaran) {
    if ($tahun_ajaran !== get_tahun_ajaran_aktif($koneksi)) {
        return 11;
    }

    $mulai = DateTime::createFromFormat('Y-m-d', get_tanggal_mulai_tahun_ajaran_aktif($koneksi));
    if (!$mulai) {
        return -1;
    }

    $today = new DateTime(date('Y-m-d'));
    if ($today < $mulai) {
        return -1;
    }

    $diff = $mulai->diff($today);
    $index = ($diff->y * 12) + $diff->m;
    return max(0, min(11, $index));
}

/**
 * Daftar bulan yang ditampilkan pada cetak tagihan.
 * Semua bulan yang sudah berjalan (awal tahun ajaran s/d bulan sekarang).
 * Tahun ajaran lampau (tunggakan): semua bulan.
 */
function daftar_bulan_tagihan_tampil($koneksi, $tahun_ajaran) {
    $months = bulan_akademik_list();
    $limit_index = limit_index_bulan_tahun_ajaran($koneksi, $tahun_ajaran);

    if ($limit_index < 0) {
        return [];
    }

    // Tampilkan semua bulan yang sudah berjalan
    return array_slice($months, 0, $limit_index + 1);
}

function tahun_ajaran_sebelumnya($tahun_ajaran) {
    if (preg_match('/^(\d{4})\s*\/\s*(\d{4})$/', trim((string) $tahun_ajaran), $m)) {
        return ((int) $m[1] - 1) . '/' . ((int) $m[2] - 1);
    }

    return '';
}

function tahun_ajaran_awal($tahun_ajaran) {
    if (preg_match('/^(\d{4})\s*\/\s*(\d{4})$/', trim((string) $tahun_ajaran), $m)) {
        return (int) $m[1];
    }

    return null;
}

function bulan_akademik_list() {
    return ['Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni'];
}

function normalisasi_bulan_bayar_list($raw) {
    $months = bulan_akademik_list();
    $allowed = array_flip($months);
    $items = is_array($raw) ? $raw : explode(',', (string) $raw);
    $result = [];

    foreach ($items as $item) {
        $bulan = trim((string) $item);
        if ($bulan !== '' && isset($allowed[$bulan])) {
            $result[$bulan] = true;
        }
    }

    return array_values(array_filter($months, static function ($bulan) use ($result) {
        return isset($result[$bulan]);
    }));
}

function ensure_pembayaran_arsip_table($koneksi) {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    mysqli_query(
        $koneksi,
        "CREATE TABLE IF NOT EXISTS pembayaran_arsip (
            id_arsip INT AUTO_INCREMENT PRIMARY KEY,
            nisn VARCHAR(50) NOT NULL,
            id_jenis_bayar INT NOT NULL,
            tahun_ajaran VARCHAR(20) NOT NULL,
            bulan_bayar TEXT NULL,
            jumlah_bayar INT NOT NULL DEFAULT 0,
            cicilan_ke INT NOT NULL DEFAULT 0,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_pembayaran_arsip (nisn, id_jenis_bayar, tahun_ajaran),
            KEY idx_tahun_ajaran (tahun_ajaran)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    );
}

function daftar_tahun_ajaran_pembayaran_tersimpan($koneksi, $nisn) {
    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }

    $nisn = (string) $nisn;
    return isset($c['tahun_siswa'][$nisn]) ? array_values($c['tahun_siswa'][$nisn]) : [];
}

function ambil_bulan_bayar_tersimpan($koneksi, $nisn, $id_jenis_bayar, $tahun_ajaran) {
    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }

    $nisn = (string) $nisn;
    $id_jenis = (string) $id_jenis_bayar;
    $tahun = trim((string) $tahun_ajaran);
    return $c['bayar'][$nisn][$id_jenis][$tahun]['months'] ?? [];
}

function ambil_total_bayar_tersimpan($koneksi, $nisn, $id_jenis_bayar, $tahun_ajaran) {
    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }

    $nisn = (string) $nisn;
    $id_jenis = (string) $id_jenis_bayar;
    $tahun = trim((string) $tahun_ajaran);
    return (int) ($c['bayar'][$nisn][$id_jenis][$tahun]['total'] ?? 0);
}

function arsipkan_dan_hapus_transaksi_tahun_ajaran_lama($koneksi, $tahun_ajaran_aktif) {
    ensure_pembayaran_tahun_ajaran_column($koneksi);
    ensure_pembayaran_arsip_table($koneksi);

    $tahun_aktif_awal = tahun_ajaran_awal($tahun_ajaran_aktif);
    if ($tahun_aktif_awal === null) {
        return ['ok' => false, 'message' => 'Format tahun ajaran aktif tidak valid.'];
    }

    $q_tahun = mysqli_query($koneksi, "SELECT DISTINCT tahun_ajaran FROM pembayaran WHERE tahun_ajaran IS NOT NULL AND tahun_ajaran <> ''");
    if (!$q_tahun) {
        return ['ok' => false, 'message' => mysqli_error($koneksi)];
    }

    $tahun_lama = [];
    while ($row = mysqli_fetch_assoc($q_tahun)) {
        $tahun = trim((string) ($row['tahun_ajaran'] ?? ''));
        $awal = tahun_ajaran_awal($tahun);
        if ($tahun !== '' && ($awal === null || $awal < $tahun_aktif_awal)) {
            $tahun_lama[] = $tahun;
        }
    }
    $tahun_lama = array_values(array_unique($tahun_lama));

    if (empty($tahun_lama)) {
        return ['ok' => true, 'archived' => 0, 'deleted' => 0, 'years' => []];
    }

    $archived = 0;
    $deleted = 0;
    mysqli_begin_transaction($koneksi);
    try {
        foreach ($tahun_lama as $tahun) {
            $tahun_esc = mysqli_real_escape_string($koneksi, $tahun);
            $q_group = mysqli_query(
                $koneksi,
                "SELECT nisn, id_jenis_bayar, tahun_ajaran, GROUP_CONCAT(bulan_bayar SEPARATOR ',') AS bulan_bayar, SUM(jumlah_bayar) AS jumlah_bayar, MAX(cicilan_ke) AS cicilan_ke
                 FROM pembayaran
                 WHERE tahun_ajaran = '$tahun_esc'
                 GROUP BY nisn, id_jenis_bayar, tahun_ajaran"
            );
            if (!$q_group) {
                throw new Exception(mysqli_error($koneksi));
            }

            while ($row = mysqli_fetch_assoc($q_group)) {
                $nisn = (string) $row['nisn'];
                $id_jenis = (int) $row['id_jenis_bayar'];
                $bulan_bayar = implode(', ', normalisasi_bulan_bayar_list($row['bulan_bayar'] ?? ''));
                $jumlah_bayar = (int) ($row['jumlah_bayar'] ?? 0);
                $cicilan_ke = (int) ($row['cicilan_ke'] ?? 0);

                $existing_months = ambil_bulan_bayar_tersimpan($koneksi, $nisn, $id_jenis, $tahun);
                $merged_months = implode(', ', normalisasi_bulan_bayar_list(array_merge($existing_months, normalisasi_bulan_bayar_list($bulan_bayar))));

                $nisn_esc = mysqli_real_escape_string($koneksi, $nisn);
                $bulan_esc = mysqli_real_escape_string($koneksi, $merged_months);
                mysqli_query(
                    $koneksi,
                    "INSERT INTO pembayaran_arsip (nisn, id_jenis_bayar, tahun_ajaran, bulan_bayar, jumlah_bayar, cicilan_ke)
                     VALUES ('$nisn_esc', '$id_jenis', '$tahun_esc', '$bulan_esc', '$jumlah_bayar', '$cicilan_ke')
                     ON DUPLICATE KEY UPDATE
                        bulan_bayar = VALUES(bulan_bayar),
                        jumlah_bayar = jumlah_bayar + VALUES(jumlah_bayar),
                        cicilan_ke = GREATEST(cicilan_ke, VALUES(cicilan_ke))"
                );
                if (mysqli_error($koneksi)) {
                    throw new Exception(mysqli_error($koneksi));
                }
                $archived++;
            }

            $q_count = mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM pembayaran WHERE tahun_ajaran = '$tahun_esc'");
            $row_count = $q_count ? mysqli_fetch_assoc($q_count) : ['total' => 0];
            $deleted += (int) ($row_count['total'] ?? 0);

            if (!mysqli_query($koneksi, "DELETE FROM pembayaran WHERE tahun_ajaran = '$tahun_esc'")) {
                throw new Exception(mysqli_error($koneksi));
            }
        }

        mysqli_commit($koneksi);
        return ['ok' => true, 'archived' => $archived, 'deleted' => $deleted, 'years' => $tahun_lama];
    } catch (Exception $e) {
        mysqli_rollback($koneksi);
        return ['ok' => false, 'message' => $e->getMessage()];
    }
}

function daftar_tahun_ajaran_lama_untuk_tunggakan($koneksi, $nisn, $tahun_ajaran_aktif = null) {
    ensure_pembayaran_tahun_ajaran_column($koneksi);

    // Acuan tunggakan = tahun ajaran yang sedang berjalan.
    // Sebelum Tanggal Mulai Tahun Ajaran, tahun sebelumnya masih berjalan (belum menjadi tunggakan).
    $acuan = tahun_ajaran_berjalan($koneksi);
    if (trim((string) $acuan) === '') {
        $acuan = trim((string) ($tahun_ajaran_aktif ?? get_tahun_ajaran_aktif($koneksi)));
    }
    $tahun_aktif_awal = tahun_ajaran_awal($acuan);
    $tahun_ajaran_opsi = [];

    $tahun_sebelumnya = tahun_ajaran_sebelumnya($acuan);
    if ($tahun_sebelumnya !== '') {
        $tahun_ajaran_opsi[] = $tahun_sebelumnya;
    }

    foreach (daftar_tahun_ajaran_pembayaran_tersimpan($koneksi, $nisn) as $tahun) {
        $tahun_ajaran_opsi[] = $tahun;
    }

    $tahun_ajaran_opsi = array_values(array_unique(array_filter($tahun_ajaran_opsi)));
    usort($tahun_ajaran_opsi, static function ($a, $b) {
        return (tahun_ajaran_awal($b) ?? 0) <=> (tahun_ajaran_awal($a) ?? 0);
    });

    $tahun_ajaran_lama = [];
    foreach ($tahun_ajaran_opsi as $tahun) {
        $awal = tahun_ajaran_awal($tahun);
        if ($awal === null || $tahun_aktif_awal === null || $awal < $tahun_aktif_awal) {
            $tahun_ajaran_lama[] = $tahun;
        }
    }

    return array_values(array_unique($tahun_ajaran_lama));
}

function cek_tunggakan_tahun_ajaran_lama($koneksi, $nisn, $tahun_ajaran_aktif = null) {
    $tahun_ajaran_aktif = trim((string) ($tahun_ajaran_aktif ?? get_tahun_ajaran_aktif($koneksi)));
    $hasil = [];

    // Siswa kelas 1 tidak punya tunggakan tahun lampau
    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }
    $r_k = $c['siswa'][(string) $nisn] ?? null;
    if ($r_k) {
        $nm = trim((string) ($r_k['nama_kelas'] ?? ''));
        if ($nm === '1' || $nm === 'I') return false;
    }

    foreach (daftar_tahun_ajaran_lama_untuk_tunggakan($koneksi, $nisn, $tahun_ajaran_aktif) as $tahun_ajaran_lama) {
        $tagihan = cek_tagihan_tunggakan($koneksi, $nisn, $tahun_ajaran_lama);
        if ($tagihan) {
            $hasil[$tahun_ajaran_lama] = $tagihan;
        }
    }

    return !empty($hasil) ? $hasil : false;
}

function isi_tahun_ajaran_pembayaran_kosong($koneksi) {
    mysqli_query(
        $koneksi,
        "UPDATE pembayaran
         SET tahun_ajaran = CASE
             WHEN MONTH(tgl_bayar) >= 7 THEN CONCAT(YEAR(tgl_bayar), '/', YEAR(tgl_bayar) + 1)
             ELSE CONCAT(YEAR(tgl_bayar) - 1, '/', YEAR(tgl_bayar))
         END
         WHERE tahun_ajaran IS NULL OR tahun_ajaran = ''"
    );
}

function normalisasi_tahun_ajaran_tagihan_tunggakan($koneksi) {
    mysqli_query(
        $koneksi,
        "UPDATE pembayaran
         SET tahun_ajaran = CASE
             WHEN MONTH(tgl_bayar) >= 7 THEN CONCAT(YEAR(tgl_bayar) - 1, '/', YEAR(tgl_bayar))
             ELSE CONCAT(YEAR(tgl_bayar) - 1, '/', YEAR(tgl_bayar))
         END
         WHERE (ket = 'Pembayaran Tagihan Tunggakan' OR no_transaksi LIKE 'TRX-TAG-%')
           AND (tahun_ajaran IS NULL OR tahun_ajaran = '' OR tahun_ajaran = CASE
               WHEN MONTH(tgl_bayar) >= 7 THEN CONCAT(YEAR(tgl_bayar), '/', YEAR(tgl_bayar) + 1)
               ELSE CONCAT(YEAR(tgl_bayar) - 1, '/', YEAR(tgl_bayar))
           END)"
    );
}

function ensure_pembayaran_tahun_ajaran_column($koneksi) {
    static $checked = false;
    if ($checked) {
        return;
    }
    $checked = true;

    $col = mysqli_query($koneksi, "SHOW COLUMNS FROM pembayaran LIKE 'tahun_ajaran'");
    if ($col && mysqli_num_rows($col) > 0) {
        isi_tahun_ajaran_pembayaran_kosong($koneksi);
        normalisasi_tahun_ajaran_tagihan_tunggakan($koneksi);
        return;
    }

    mysqli_query($koneksi, "ALTER TABLE pembayaran ADD tahun_ajaran VARCHAR(20) DEFAULT '' AFTER tahun_bayar");
    isi_tahun_ajaran_pembayaran_kosong($koneksi);
    normalisasi_tahun_ajaran_tagihan_tunggakan($koneksi);
}

function ensure_siswa_tanggal_masuk_column($koneksi) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $col = mysqli_query($koneksi, "SHOW COLUMNS FROM tb_siswa LIKE 'tanggal_masuk'");
    if (!$col || mysqli_num_rows($col) == 0) {
        mysqli_query($koneksi, "ALTER TABLE tb_siswa ADD tanggal_masuk DATE NULL AFTER nama_siswa");
    }

    $col_tm = mysqli_query($koneksi, "SHOW COLUMNS FROM tb_siswa LIKE 'tahun_masuk'");
    if (!$col_tm || mysqli_num_rows($col_tm) == 0) {
        mysqli_query($koneksi, "ALTER TABLE tb_siswa ADD tahun_masuk VARCHAR(10) GENERATED ALWAYS AS (CASE WHEN tanggal_masuk IS NULL THEN '' ELSE DATE_FORMAT(tanggal_masuk, '%Y') END) VIRTUAL");
    }
}

function get_bulan_masuk_siswa($koneksi, $nisn, $tahun_ajaran) {
    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }
    $row = $c['siswa'][(string) $nisn] ?? null;
    if (!$row) return 0;
    if (!preg_match('/^(\d{4})\s*\/\s*(\d{4})$/', $tahun_ajaran, $m)) return 0;
    $tahun_mulai = (int)$m[1];

    // Prioritaskan tanggal_masuk (data SIMAD) agar hitungan bulan tepat.
    $tanggal_masuk = trim((string) ($row['tanggal_masuk'] ?? ''));
    if ($tanggal_masuk !== '') {
        $masuk = DateTime::createFromFormat('Y-m-d', $tanggal_masuk);
        if ($masuk) {
            $bulan_masuk = (int)$masuk->format('n');
            $tahun_masuk_int = (int)$masuk->format('Y');
            $diff = ($tahun_masuk_int - $tahun_mulai) * 12 + ($bulan_masuk - 7);
            if ($diff >= 12) return 12;
            return max(0, $diff);
        }
    }

    // Fallback: tahun_masuk (hanya tahun, tanpa bulan).
    $tahun_masuk = trim((string) ($row['tahun_masuk'] ?? ''));
    if ($tahun_masuk !== '' && ctype_digit($tahun_masuk)) {
        $tahun_masuk_int = (int)$tahun_masuk;
        $diff = ($tahun_masuk_int - $tahun_mulai) * 12;
        if ($diff >= 12) return 12;
        return max(0, $diff);
    }

    return 0;
}

/**
 * Periksa apakah siswa memiliki tagihan tunggakan.
 * Tagihan dianggap tunggakan jika melewati tahun ajaran berjalan atau sampai bulan Juli.
 * Mengembalikan array dengan detail tagihan atau false jika tidak ada.
 */
function cek_tagihan_tunggakan($koneksi, $nisn, $tahun_ajaran = null) {
    ensure_pembayaran_tahun_ajaran_column($koneksi);
    ensure_siswa_tanggal_masuk_column($koneksi);

    $tahun_ajaran = trim((string) ($tahun_ajaran ?? get_tahun_ajaran_aktif($koneksi)));
    if ($tahun_ajaran === '') {
        $tahun_ajaran = get_tahun_ajaran_aktif($koneksi);
    }
    if (!tahun_ajaran_boleh_ditagihkan($koneksi, $tahun_ajaran)) {
        return false;
    }

    $c = &pembayaran_cache_ref($koneksi);
    if (empty($c['loaded'])) {
        pembayaran_cache_load($koneksi);
    }
    $nisn = (string) $nisn;
    $d_siswa = $c['siswa'][$nisn] ?? null;
    if (!$d_siswa) {
        return false;
    }
    
    $id_kelas_siswa = $d_siswa['id_kelas'];
    $nama_kelas_siswa = $d_siswa['nama_kelas'];
    
    $months = ['Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember', 'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni'];
    $limit_index = limit_index_bulan_tahun_ajaran($koneksi, $tahun_ajaran);
    $min_index = get_bulan_masuk_siswa($koneksi, $nisn, $tahun_ajaran);
    
    $tagihan_tunggakan = [];
    
    foreach ($c['jenis'] as $jb) {
        if (jenis_bayar_berlaku_untuk_kelas($jb['tagihan_kelas'] ?? '', $id_kelas_siswa, $nama_kelas_siswa)) {
            $is_fully_paid = false;
            $unpaid_details = [];
            $sisa = 0;
            
            if ($jb['tipe_bayar'] == 'Bulanan') {
                $paid_months = ambil_bulan_bayar_tersimpan($koneksi, $nisn, $jb['id_jenis_bayar'], $tahun_ajaran);
                
                foreach ($months as $index => $m) {
                    if ($limit_index < 0) continue;
                    if ($index > $limit_index) continue;
                    if ($index < $min_index) continue;
                    
                    if (!in_array($m, $paid_months)) {
                        $unpaid_details[] = $m;
                        $sisa += (int)$jb['nominal'];
                    }
                }
                
                if (empty($unpaid_details)) {
                    $is_fully_paid = true;
                }
            } else {
                $total_bayar = ambil_total_bayar_tersimpan($koneksi, $nisn, $jb['id_jenis_bayar'], $tahun_ajaran);
                $sisa = $jb['nominal'] - $total_bayar;
                
                if ($sisa <= 0) {
                    $is_fully_paid = true;
                } else {
                    $unpaid_details[] = 'Sisa Tagihan';
                }
            }
            
            if (!$is_fully_paid && $sisa > 0) {
                $tagihan_tunggakan[] = [
                    'id_jenis_bayar' => $jb['id_jenis_bayar'],
                    'nama_pembayaran' => $jb['nama_pembayaran'],
                    'tipe_bayar' => $jb['tipe_bayar'],
                    'nominal' => $jb['nominal'],
                    'sisa' => $sisa,
                    'unpaid_details' => $unpaid_details,
                    'tahun_ajaran' => $tahun_ajaran
                ];
            }
        }
    }
    
    return !empty($tagihan_tunggakan) ? $tagihan_tunggakan : false;
}

