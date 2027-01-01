<?php
/**
 * PKM (Program Kerja Madrasah) dokumen helper.
 * Menyimpan pengaturan dokumen yang dipakai cetak_program_kerja.php,
 * sejajar dengan rkt_documents / rkjm_documents.
 */

if (!function_exists('pkmDefaultNarasi')) {
    /**
     * Template narasi contoh untuk dokumen PKM.
     * Dipakai bila dokumen PKM belum disimpan / field masih kosong,
     * sekaligus sebagai contoh isian di editor pengaturan cetak.
     */
    function pkmDefaultNarasi(string $field, ?array $profil = null, string $tahun_ajaran = ''): string
    {
        $nama = $profil ? trim((string)($profil['nama_madrasah'] ?? 'Madrasah')) : 'Madrasah';
        $ta = $tahun_ajaran !== '' ? $tahun_ajaran : (date('Y') . '/' . (date('Y') + 1));
        switch ($field) {
            case 'kata_pengantar':
                return '<p>Puji dan syukur kami panjatkan ke hadirat Allah SWT karena atas rahmat dan karunia-Nya, penyusunan Program Kerja Madrasah (PKM) ' . htmlspecialchars($nama) . ' Tahun Ajaran ' . htmlspecialchars($ta) . ' dapat diselesaikan dengan baik.</p>'
                    . '<p>Program Kerja Madrasah ini memuat program dan kegiatan madrasah, jadwal pelaksanaan, penanggung jawab, kebutuhan anggaran, serta mekanisme monitoring dan evaluasi sebagai pedoman penyelenggaraan kegiatan madrasah selama satu tahun ajaran.</p>'
                    . '<p>Penyusunan Program Kerja Madrasah ini melibatkan seluruh pemangku kepentingan madrasah, yaitu pendidik, tenaga kependidikan, dan Komite Madrasah. Kami mengucapkan terima kasih kepada semua pihak yang telah memberikan dukungan dan kontribusinya.</p>'
                    . '<p>Kami menyadari bahwa Program Kerja Madrasah ini masih memiliki kekurangan. Oleh karena itu, saran dan masukan yang membangun sangat kami harapkan demi perbaikan penyusunan program kerja madrasah pada tahun-tahun berikutnya. Semoga Program Kerja Madrasah ini bermanfaat bagi kemajuan madrasah.</p>';
            case 'latar_belakang':
                return '<p>Program Kerja Madrasah (PKM) merupakan dokumen perencanaan operasional ' . htmlspecialchars($nama) . ' yang memuat program dan kegiatan madrasah dalam satu tahun ajaran, yakni Tahun Ajaran ' . htmlspecialchars($ta) . '. Program Kerja Madrasah disusun sebagai pedoman pelaksanaan kegiatan madrasah agar setiap program terarah, terukur, dan dapat dipertanggungjawabkan.</p>'
                    . '<p>Penyusunan Program Kerja Madrasah berpijak pada hasil Evaluasi Diri Madrasah (EDM), analisis kondisi internal dan eksternal, serta peraturan perundang-undangan yang berlaku. Setiap program dirumuskan secara partisipatif bersama seluruh pemangku kepentingan madrasah agar sesuai dengan kebutuhan peningkatan mutu pendidikan.</p>';
            case 'dasar_penyusunan':
                return '<ol>'
                    . '<li>Undang-Undang Nomor 20 Tahun 2003 tentang Sistem Pendidikan Nasional.</li>'
                    . '<li>Peraturan Pemerintah Nomor 19 Tahun 2005 jo. PP Nomor 13 Tahun 2015 tentang Standar Nasional Pendidikan.</li>'
                    . '<li>Peraturan Menteri Agama Nomor 90 Tahun 2013 jo. PMA Nomor 60 Tahun 2015 tentang Penyelenggaraan Pendidikan Madrasah.</li>'
                    . '<li>Keputusan Menteri Agama Nomor 347 Tahun 2022 tentang Pedoman Implementasi Kurikulum Merdeka pada Madrasah.</li>'
                    . '<li>Hasil Evaluasi Diri Madrasah (EDM) dan rapat kerja madrasah sebagai bahan penyusunan program kerja.</li>'
                    . '<li>Program kerja madrasah tahun ajaran sebelumnya sebagai bahan evaluasi dan perbaikan penyusunan program.</li>'
                    . '</ol>';
            default:
                return '';
        }
    }
}

if (!function_exists('pkmEnsureSchema')) {
    function pkmEnsureSchema(PDO $pdo): void
    {
        static $done = false;
        if ($done) return;
        $done = true;
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS pkm_documents (
                id INT PRIMARY KEY AUTO_INCREMENT,
                tahun_ajaran VARCHAR(20) NOT NULL,
                tahun YEAR NULL,
                rkjm_document_id INT NULL,
                nomor_dokumen VARCHAR(100) NULL,
                kecamatan VARCHAR(100) NULL,
                nama_pengawas VARCHAR(255) NULL,
                nama_madrasah VARCHAR(255) NULL,
                kata_pengantar TEXT NULL,
                latar_belakang TEXT NULL,
                dasar_penyusunan TEXT NULL,
                tanggal_penyusunan DATE NULL,
                nama_kepala VARCHAR(255) NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'draf',
                catatan TEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_pkm_doc_ta (tahun_ajaran),
                INDEX idx_pkm_doc_ta (tahun_ajaran)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $cols = $pdo->query("SHOW COLUMNS FROM pkm_documents")->fetchAll(PDO::FETCH_COLUMN, 0);
            foreach ([
                'rkjm_document_id' => 'INT NULL',
                'nomor_dokumen' => 'VARCHAR(100) NULL',
                'kecamatan' => 'VARCHAR(100) NULL',
                'nama_pengawas' => 'VARCHAR(255) NULL',
                'nama_madrasah' => 'VARCHAR(255) NULL',
                'dasar_penyusunan' => 'TEXT NULL',
                'tanggal_penyusunan' => 'DATE NULL',
                'nama_kepala' => 'VARCHAR(255) NULL',
                'status' => "VARCHAR(20) NOT NULL DEFAULT 'draf'",
                'catatan' => 'TEXT NULL',
            ] as $col => $def) {
                if (!in_array($col, $cols, true)) {
                    $pdo->exec("ALTER TABLE pkm_documents ADD COLUMN `$col` $def");
                }
            }
        } catch (Throwable $e) {
            error_log('pkmEnsureSchema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('pkmGetDocument')) {
    /** Ambil dokumen PKM untuk satu tahun ajaran; tanpa argumen = TA berjalan. */
    function pkmGetDocument(PDO $pdo, string $tahun_ajaran = ''): ?array
    {
        $ta = trim($tahun_ajaran);
        if ($ta === '') {
            try {
                $s = getSchoolProfile($pdo);
                $ta = trim((string)($s['tahun_ajaran'] ?? ''));
            } catch (Throwable $e) {
                $ta = '';
            }
        }
        if ($ta === '') $ta = date('Y') . '/' . (date('Y') + 1);
        try {
            $st = $pdo->prepare("SELECT * FROM pkm_documents WHERE tahun_ajaran = ? ORDER BY id DESC LIMIT 1");
            $st->execute([$ta]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('pkmUpsertDocument')) {
    /** Simpan (insert/update) dokumen PKM satu tahun ajaran. */
    function pkmUpsertDocument(PDO $pdo, array $data): bool
    {
        $ta = trim((string)($data['tahun_ajaran'] ?? ''));
        if ($ta === '') {
            try {
                $s = getSchoolProfile($pdo);
                $ta = trim((string)($s['tahun_ajaran'] ?? ''));
            } catch (Throwable $e) { $ta = ''; }
        }
        if ($ta === '') $ta = date('Y') . '/' . (date('Y') + 1);
        $tahun = 0;
        if (preg_match('#^(\d{4})/#', $ta, $m)) $tahun = (int)$m[1];

        $st = $pdo->prepare("SELECT id FROM pkm_documents WHERE tahun_ajaran = ? LIMIT 1");
        $st->execute([$ta]);
        $id = (int)$st->fetchColumn();

        $set = [
            'tahun_ajaran' => $ta,
            'tahun' => $tahun,
            'rkjm_document_id' => isset($data['rkjm_document_id']) && (int)$data['rkjm_document_id'] > 0 ? (int)$data['rkjm_document_id'] : null,
            'nomor_dokumen' => trim((string)($data['nomor_dokumen'] ?? '')),
            'kecamatan' => trim((string)($data['kecamatan'] ?? '')),
            'nama_pengawas' => trim((string)($data['nama_pengawas'] ?? '')),
            'nama_madrasah' => trim((string)($data['nama_madrasah'] ?? '')),
            'dasar_penyusunan' => (string)($data['dasar_penyusunan'] ?? ''),
            'kata_pengantar' => (string)($data['kata_pengantar'] ?? ''),
            'latar_belakang' => (string)($data['latar_belakang'] ?? ''),
            'tanggal_penyusunan' => !empty($data['tanggal_penyusunan']) ? $data['tanggal_penyusunan'] : null,
            'nama_kepala' => trim((string)($data['nama_kepala'] ?? '')),
            'status' => trim((string)($data['status'] ?? 'draf')),
            'catatan' => trim((string)($data['catatan'] ?? '')),
        ];
        if ($set['status'] === '') $set['status'] = 'draf';

        try {
            if ($id > 0) {
                $fields = array_keys($set);
                $sql = "UPDATE pkm_documents SET " . implode(', ', array_map(static fn($f) => "`$f` = ?", $fields)) . " WHERE id = ?";
                $params = array_values($set);
                $params[] = $id;
                $st = $pdo->prepare($sql);
                return (bool)$st->execute($params);
            }
            $fields = array_keys($set);
            $sql = "INSERT INTO pkm_documents (" . implode(', ', array_map(static fn($f) => "`$f`", $fields)) . ") VALUES (" . implode(', ', array_fill(0, count($fields), '?')) . ")";
            $st = $pdo->prepare($sql);
            return (bool)$st->execute(array_values($set));
        } catch (Throwable $e) {
            error_log('pkmUpsertDocument: ' . $e->getMessage());
            return false;
        }
    }
}
