<?php
// Status otomatis berbasis waktu pelaksanaan untuk Program Kerja (PKM), RKJM, dan RKT.
// Aturan:
//   - Tanggal mulai & selesai kosong                      -> Belum Dimulai / Belum Terlaksana
//   - Hanya tanggal selesai, hari ini masih sebelum itu   -> Belum Dimulai / Belum Terlaksana
//   - Tanggal mulai belum tiba (hari ini < tanggal mulai) -> Belum Dimulai / Belum Terlaksana
//   - Waktu sudah berjalan (mulai <= hari ini <= selesai) -> Berjalan / Proses
//   - Waktu telah habis (hari ini > tanggal selesai)      -> Selesai / Terlaksana / Tercapai
// Status tidak diisi manual; fungsi sync menyesuaikan kolom status dari tanggal.

if (!function_exists('statusAutoPeta')) {
    function statusAutoPeta(): array
    {
        return [
            // kelompok => [belum, berjalan, selesai]
            'proker' => ['belum_terlaksana', 'proses', 'terlaksana'],
            'rkt'    => ['belum_dimulai', 'berjalan', 'selesai'],
            'rkjm'   => ['belum_dimulai', 'berjalan', 'tercapai'],
        ];
    }
}

if (!function_exists('statusAutoTanggal')) {
    function statusAutoTanggal($tanggal): string
    {
        $t = trim((string)$tanggal);
        if ($t === '' || strpos($t, '0000-00-00') === 0) {
            return '';
        }
        return substr($t, 0, 10);
    }
}

if (!function_exists('statusAutoDariJadwal')) {
    /**
     * Hitung status dari tanggal mulai/selesai.
     * @param string|null $mulai    tanggal mulai (Y-m-d)
     * @param string|null $selesai  tanggal selesai (Y-m-d)
     * @param string      $kelompok proker|rkt|rkjm
     * @param string|null $today    tanggal acuan (Y-m-d), default hari ini
     */
    function statusAutoDariJadwal($mulai, $selesai, string $kelompok = 'proker', ?string $today = null): string
    {
        $peta = statusAutoPeta();
        $k = isset($peta[$kelompok]) ? $kelompok : 'proker';
        [$belum, $jalan, $selesaiStatus] = $peta[$k];

        $mulai = statusAutoTanggal($mulai);
        $selesai = statusAutoTanggal($selesai);
        $today = $today ? substr($today, 0, 10) : date('Y-m-d');

        // Tidak ada tanggal sama sekali -> belum mulai.
        if ($mulai === '' && $selesai === '') {
            return $belum;
        }
        // Waktu pelaksanaan belum tiba -> belum mulai.
        if ($mulai !== '' && $today < $mulai) {
            return $belum;
        }
        // Waktu pelaksanaan sudah habis -> selesai.
        if ($selesai !== '' && $today > $selesai) {
            return $selesaiStatus;
        }
        // Tanggal mulai tidak diketahui (hanya selesai & belum lewat) -> belum mulai.
        if ($mulai === '') {
            return $belum;
        }
        return $jalan;
    }
}

if (!function_exists('statusAutoSyncProker')) {
    /** Sinkronkan status tb_program_kerja (PKM) dari waktu_mulai/waktu_selesai. */
    function statusAutoSyncProker(PDO $pdo): int
    {
        try {
            $case = "CASE
                WHEN waktu_mulai IS NULL AND waktu_selesai IS NULL THEN 'belum_terlaksana'
                WHEN waktu_mulai IS NOT NULL AND CURDATE() < waktu_mulai THEN 'belum_terlaksana'
                WHEN waktu_selesai IS NOT NULL AND CURDATE() > waktu_selesai THEN 'terlaksana'
                WHEN waktu_mulai IS NULL THEN 'belum_terlaksana'
                ELSE 'proses' END";
            return (int)$pdo->exec("UPDATE tb_program_kerja SET status = $case");
        } catch (Throwable $e) {
            error_log('statusAutoSyncProker: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('statusAutoSyncRkt')) {
    /** Sinkronkan status rkt_programs + rkt_activities dari jadwal_mulai/jadwal_selesai. */
    function statusAutoSyncRkt(PDO $pdo, int $docId = 0): int
    {
        $total = 0;
        try {
            $case = "CASE
                WHEN jadwal_mulai IS NULL AND jadwal_selesai IS NULL THEN 'belum_dimulai'
                WHEN jadwal_mulai IS NOT NULL AND CURDATE() < jadwal_mulai THEN 'belum_dimulai'
                WHEN jadwal_selesai IS NOT NULL AND CURDATE() > jadwal_selesai THEN 'selesai'
                WHEN jadwal_mulai IS NULL THEN 'belum_dimulai'
                ELSE 'berjalan' END";
            $where = $docId > 0 ? ' WHERE document_id = ' . (int)$docId : '';
            $total += (int)$pdo->exec("UPDATE rkt_programs SET status = $case$where");

            $caseA = "CASE
                WHEN a.jadwal_mulai IS NULL AND a.jadwal_selesai IS NULL THEN 'belum_dimulai'
                WHEN a.jadwal_mulai IS NOT NULL AND CURDATE() < a.jadwal_mulai THEN 'belum_dimulai'
                WHEN a.jadwal_selesai IS NOT NULL AND CURDATE() > a.jadwal_selesai THEN 'selesai'
                WHEN a.jadwal_mulai IS NULL THEN 'belum_dimulai'
                ELSE 'berjalan' END";
            $whereA = $docId > 0 ? ' WHERE p.document_id = ' . (int)$docId : '';
            $total += (int)$pdo->exec("UPDATE rkt_activities a JOIN rkt_programs p ON p.id = a.program_id SET a.status = $caseA$whereA");
        } catch (Throwable $e) {
            error_log('statusAutoSyncRkt: ' . $e->getMessage());
        }
        return $total;
    }
}

if (!function_exists('statusAutoSyncRkjm')) {
    /** Sinkronkan status rkjm_programs dari periode dokumen RKJM (tahun_awal..tahun_akhir). */
    function statusAutoSyncRkjm(PDO $pdo): int
    {
        try {
            return (int)$pdo->exec("UPDATE rkjm_programs p JOIN rkjm_documents d ON d.id = p.document_id
                SET p.status = CASE
                    WHEN d.tahun_awal IS NULL OR d.tahun_awal <= 0 THEN 'belum_dimulai'
                    WHEN CURDATE() < MAKEDATE(d.tahun_awal, 1) THEN 'belum_dimulai'
                    WHEN CURDATE() > LAST_DAY(CONCAT(d.tahun_akhir, '-12-01')) THEN 'tercapai'
                    ELSE 'berjalan' END");
        } catch (Throwable $e) {
            error_log('statusAutoSyncRkjm: ' . $e->getMessage());
            return 0;
        }
    }
}

if (!function_exists('statusAutoSyncSemua')) {
    /** Jalankan seluruh sinkron status otomatis. */
    function statusAutoSyncSemua(PDO $pdo, int $rktDocId = 0): array
    {
        return [
            'proker' => statusAutoSyncProker($pdo),
            'rkjm'   => statusAutoSyncRkjm($pdo),
            'rkt'    => statusAutoSyncRkt($pdo, $rktDocId),
        ];
    }
}
