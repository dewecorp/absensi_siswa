<?php
/**
 * RKT (Rencana Kerja Tahunan) helper.
 * Skema, seed template, dan utilitas. Terintegrasi dengan RKJM yang sudah ada.
 * Tidak mengubah tabel/data RKJM.
 */

require_once __DIR__ . '/rkjm_helper.php';
require_once __DIR__ . '/status_otomatis.php';

if (!function_exists('rktEnsureSchema')) {

    function rktEnsureSchema(PDO $pdo): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;

        if (function_exists('rkjmEnsureSchema')) {
            rkjmEnsureSchema($pdo);
        }

        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS rkt_documents (
                id INT PRIMARY KEY AUTO_INCREMENT,
                nama_madrasah VARCHAR(255) NULL,
                kecamatan VARCHAR(100) NULL,
                nama_pengawas VARCHAR(255) NULL,
                nomor_dokumen VARCHAR(100) NULL,
                tahun YEAR NOT NULL,
                rkjm_document_id INT NULL,
                visi TEXT NULL,
                misi TEXT NULL,
                tujuan_pengembangan TEXT NULL,
                prioritas TEXT NULL,
                dasar_penyusunan TEXT NULL,
                kata_pengantar TEXT NULL,
                latar_belakang TEXT NULL,
                tanggal_penyusunan DATE NULL,
                nama_kepala VARCHAR(255) NULL,
                status ENUM('draf','penyusunan','menunggu','disahkan','diarsipkan') NOT NULL DEFAULT 'draf',
                catatan TEXT NULL,
                created_by VARCHAR(100) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_rkt_doc_tahun_madrasah (tahun, nama_madrasah),
                INDEX idx_rkt_doc_tahun (tahun),
                INDEX idx_rkt_doc_status (status),
                INDEX idx_rkt_doc_rkjm (rkjm_document_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $pdo->exec("CREATE TABLE IF NOT EXISTS rkt_template_programs (
                id INT PRIMARY KEY AUTO_INCREMENT,
                kode VARCHAR(30) NOT NULL,
                field_id INT NULL,
                bidang_nama VARCHAR(255) NULL,
                nama_program VARCHAR(255) NOT NULL,
                latar_belakang TEXT NULL,
                tujuan TEXT NULL,
                sasaran TEXT NULL,
                indikator TEXT NULL,
                target TEXT NULL,
                penanggung_jawab VARCHAR(255) NULL,
                estimasi_anggaran DECIMAL(15,2) DEFAULT 0,
                sumber_dana VARCHAR(255) NULL,
                output TEXT NULL,
                monitoring_evaluasi TEXT NULL,
                catatan TEXT NULL,
                bulan_mulai TINYINT NULL,
                bulan_selesai TINYINT NULL,
                is_active TINYINT(1) DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_rkt_tpl_kode (kode),
                INDEX idx_rkt_tpl_field (field_id),
                INDEX idx_rkt_tpl_active (is_active),
                INDEX idx_rkt_tpl_nama (nama_program(120))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $pdo->exec("CREATE TABLE IF NOT EXISTS rkt_template_activities (
                id INT PRIMARY KEY AUTO_INCREMENT,
                template_program_id INT NOT NULL,
                nama_kegiatan VARCHAR(255) NOT NULL,
                tujuan TEXT NULL,
                indikator TEXT NULL,
                target_volume VARCHAR(100) NULL,
                satuan VARCHAR(50) NULL,
                bulan_mulai TINYINT NULL,
                bulan_selesai TINYINT NULL,
                penanggung_jawab VARCHAR(255) NULL,
                estimasi_biaya DECIMAL(15,2) DEFAULT 0,
                sumber_dana VARCHAR(255) NULL,
                output TEXT NULL,
                urutan INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_rkt_ta_tpl (template_program_id),
                INDEX idx_rkt_ta_urutan (urutan)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $pdo->exec("CREATE TABLE IF NOT EXISTS rkt_programs (
                id INT PRIMARY KEY AUTO_INCREMENT,
                document_id INT NOT NULL,
                rkjm_program_id INT NULL,
                rkjm_document_id INT NULL,
                rkjm_referensi VARCHAR(255) NULL,
                template_id INT NULL,
                field_id INT NULL,
                bidang_nama VARCHAR(255) NULL,
                kode_program VARCHAR(30) NULL,
                nama_program VARCHAR(255) NOT NULL,
                kondisi_awal TEXT NULL,
                tujuan TEXT NULL,
                sasaran TEXT NULL,
                indikator TEXT NULL,
                target_tahunan TEXT NULL,
                jadwal_mulai DATE NULL,
                jadwal_selesai DATE NULL,
                penanggung_jawab VARCHAR(255) NULL,
                estimasi_anggaran DECIMAL(15,2) DEFAULT 0,
                sumber_dana VARCHAR(255) NULL,
                output TEXT NULL,
                monitoring_evaluasi TEXT NULL,
                catatan TEXT NULL,
                status ENUM('belum_dimulai','berjalan','selesai','tertunda','tidak_terlaksana') DEFAULT 'belum_dimulai',
                urutan INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_rkt_prog_doc (document_id),
                INDEX idx_rkt_prog_rkjm (rkjm_program_id),
                INDEX idx_rkt_prog_field (field_id),
                INDEX idx_rkt_prog_status (status),
                INDEX idx_rkt_prog_pj (penanggung_jawab(120)),
                INDEX idx_rkt_prog_nama (nama_program(120))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $pdo->exec("CREATE TABLE IF NOT EXISTS rkt_activities (
                id INT PRIMARY KEY AUTO_INCREMENT,
                program_id INT NOT NULL,
                template_activity_id INT NULL,
                nama_kegiatan VARCHAR(255) NOT NULL,
                tujuan TEXT NULL,
                indikator TEXT NULL,
                target_volume VARCHAR(100) NULL,
                satuan VARCHAR(50) NULL,
                jadwal_mulai DATE NULL,
                jadwal_selesai DATE NULL,
                penanggung_jawab VARCHAR(255) NULL,
                estimasi_biaya DECIMAL(15,2) DEFAULT 0,
                sumber_dana VARCHAR(255) NULL,
                output TEXT NULL,
                status ENUM('belum_dimulai','berjalan','selesai','tertunda','tidak_terlaksana') DEFAULT 'belum_dimulai',
                urutan INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_rkt_act_prog (program_id),
                INDEX idx_rkt_act_status (status),
                INDEX idx_rkt_act_nama (nama_kegiatan(120))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

            $pdo->exec("CREATE TABLE IF NOT EXISTS rkt_monitoring (
                id INT PRIMARY KEY AUTO_INCREMENT,
                program_id INT NOT NULL,
                activity_id INT NULL,
                tanggal_pelaksanaan DATE NULL,
                target TEXT NULL,
                realisasi TEXT NULL,
                persentase_capaian DECIMAL(5,2) NULL,
                penilaian_kualitatif VARCHAR(50) NULL,
                status_pelaksanaan ENUM('belum_dimulai','berjalan','selesai','tertunda','tidak_terlaksana') DEFAULT 'belum_dimulai',
                kendala TEXT NULL,
                tindak_lanjut TEXT NULL,
                output_aktual TEXT NULL,
                bukti TEXT NULL,
                catatan_evaluasi TEXT NULL,
                petugas_evaluasi VARCHAR(255) NULL,
                realisasi_biaya DECIMAL(15,2) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_rkt_mon_prog (program_id),
                INDEX idx_rkt_mon_act (activity_id),
                INDEX idx_rkt_mon_status (status_pelaksanaan)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } catch (PDOException $e) {
            error_log('RKT schema error: ' . $e->getMessage());
            return;
        }

        rktEnsureColumns($pdo);
        rktSeedTemplates($pdo);
        rktSeedMonitoringExamples($pdo);
        rktEnsureForeignKeys($pdo);
    }

    /** Tambahkan kolom baru pada instalasi lama tanpa mereset data. */
    function rktEnsureColumns(PDO $pdo): void
    {
        $cols = [
            ['kecamatan', 'VARCHAR(100) NULL AFTER `nama_madrasah`'],
            ['nama_pengawas', 'VARCHAR(255) NULL AFTER `kecamatan`'],
            ['kata_pengantar', 'TEXT NULL AFTER `dasar_penyusunan`'],
            ['latar_belakang', 'TEXT NULL AFTER `kata_pengantar`'],
        ];
        foreach ($cols as [$col, $def]) {
            try {
                $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rkt_documents' AND COLUMN_NAME = ?");
                $check->execute([$col]);
                if ((int)$check->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE `rkt_documents` ADD COLUMN `$col` $def");
                }
            } catch (PDOException $e) {
                error_log('RKT column skip (' . $col . '): ' . $e->getMessage());
            }
        }

        // Tautan RKT ke Komponen Program Kerja (master detail) dan PKM tahunan.
        // Alur: RKJM -> Komponen -> PKM (tb_program_kerja) -> RKT.
        $progCols = [
            ['proker_detail_id', 'INT NULL AFTER `rkjm_referensi`'],
            ['proker_kerja_id', 'INT NULL AFTER `proker_detail_id`'],
        ];
        foreach ($progCols as [$col, $def]) {
            try {
                $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'rkt_programs' AND COLUMN_NAME = ?");
                $check->execute([$col]);
                if ((int)$check->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE `rkt_programs` ADD COLUMN `$col` $def");
                }
            } catch (PDOException $e) {
                error_log('RKT proker column skip (' . $col . '): ' . $e->getMessage());
            }
        }
        try {
            $idx = $pdo->query("SHOW INDEX FROM rkt_programs WHERE Key_name='idx_rkt_prog_proker'")->fetchAll(PDO::FETCH_ASSOC);
            if (!$idx) {
                $pdo->exec("ALTER TABLE `rkt_programs` ADD INDEX idx_rkt_prog_proker (proker_detail_id, proker_kerja_id)");
            }
        } catch (PDOException $e) {
            error_log('RKT proker index skip: ' . $e->getMessage());
        }
    }

    /** Tambahkan foreign key bila belum ada (aman untuk database berjalan). */
    function rktEnsureForeignKeys(PDO $pdo): void
    {
        $fks = [
            ['rkt_documents', 'fk_rkt_doc_rkjm', 'rkjm_document_id', 'rkjm_documents', 'id', 'SET NULL'],
            ['rkt_template_programs', 'fk_rkt_tpl_field', 'field_id', 'rkjm_fields', 'id', 'SET NULL'],
            ['rkt_template_activities', 'fk_rkt_ta_tpl', 'template_program_id', 'rkt_template_programs', 'id', 'CASCADE'],
            ['rkt_programs', 'fk_rkt_prog_doc', 'document_id', 'rkt_documents', 'id', 'CASCADE'],
            ['rkt_programs', 'fk_rkt_prog_rkjm', 'rkjm_program_id', 'rkjm_programs', 'id', 'SET NULL'],
            ['rkt_programs', 'fk_rkt_prog_rkjm_doc', 'rkjm_document_id', 'rkjm_documents', 'id', 'SET NULL'],
            ['rkt_programs', 'fk_rkt_prog_field', 'field_id', 'rkjm_fields', 'id', 'SET NULL'],
            ['rkt_programs', 'fk_rkt_prog_tpl', 'template_id', 'rkt_template_programs', 'id', 'SET NULL'],
            ['rkt_activities', 'fk_rkt_act_prog', 'program_id', 'rkt_programs', 'id', 'CASCADE'],
            ['rkt_activities', 'fk_rkt_act_ta', 'template_activity_id', 'rkt_template_activities', 'id', 'SET NULL'],
            ['rkt_monitoring', 'fk_rkt_mon_prog', 'program_id', 'rkt_programs', 'id', 'CASCADE'],
            ['rkt_monitoring', 'fk_rkt_mon_act', 'activity_id', 'rkt_activities', 'id', 'CASCADE'],
        ];
        foreach ($fks as [$table, $name, $column, $refTable, $refColumn, $onDelete]) {
            try {
                $check = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
                    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'");
                $check->execute([$table, $name]);
                if ((int)$check->fetchColumn() > 0) {
                    continue;
                }
                $pdo->exec("ALTER TABLE `$table` ADD CONSTRAINT `$name` FOREIGN KEY (`$column`)
                    REFERENCES `$refTable` (`$refColumn`) ON DELETE $onDelete ON UPDATE CASCADE");
            } catch (PDOException $e) {
                error_log('RKT FK skip (' . $name . '): ' . $e->getMessage());
            }
        }
    }

    function rktSeedTemplates(PDO $pdo): void
    {
        $flagKey = 'rkt_templates_seeded';
        try {
            $flagged = $pdo->prepare("SELECT meta_value FROM rkjm_meta WHERE meta_key = ? LIMIT 1");
            $flagged->execute([$flagKey]);
            if ((string)$flagged->fetchColumn() === '1') {
                return;
            }

            $count = (int)$pdo->query("SELECT COUNT(*) FROM rkt_template_programs")->fetchColumn();
            if ($count > 0) {
                $pdo->prepare("INSERT INTO rkjm_meta (meta_key, meta_value) VALUES (?, '1')
                    ON DUPLICATE KEY UPDATE meta_value = '1'")->execute([$flagKey]);
                return;
            }
        } catch (PDOException $e) {
            error_log('RKT seed flag error: ' . $e->getMessage());
            return;
        }

        $fields = [];
        foreach ($pdo->query("SELECT id, kode FROM rkjm_fields")->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $fields[$f['kode']] = (int)$f['id'];
        }

        $insP = $pdo->prepare("INSERT INTO rkt_template_programs
            (kode, field_id, bidang_nama, nama_program, latar_belakang, tujuan, sasaran, indikator, target,
             penanggung_jawab, estimasi_anggaran, sumber_dana, output, monitoring_evaluasi, catatan,
             bulan_mulai, bulan_selesai, is_active)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1)");
        $insA = $pdo->prepare("INSERT INTO rkt_template_activities
            (template_program_id, nama_kegiatan, tujuan, indikator, target_volume, satuan,
             bulan_mulai, bulan_selesai, penanggung_jawab, estimasi_biaya, sumber_dana, output, urutan)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");

        $pdo->beginTransaction();
        try {
            foreach (rktDefaultCatalog() as $bidang) {
                $fieldId = $fields[$bidang['kode']] ?? null;
                $def = $bidang['defaults'] ?? [];
                foreach ($bidang['programs'] as $p) {
                    $insP->execute([
                        $p['kode'],
                        $fieldId,
                        $bidang['nama'],
                        $p['nama'],
                        $p['latar'] ?? '',
                        $p['tujuan'] ?? '',
                        $p['sasaran'] ?? '',
                        $p['indikator'] ?? '',
                        $p['target'] ?? '',
                        $p['pj'] ?? ($def['pj'] ?? 'Kepala Madrasah'),
                        (float)($p['anggaran'] ?? 0),
                        $p['sumber'] ?? ($def['sumber'] ?? 'BOS/BOSDA (contoh)'),
                        $p['output'] ?? '',
                        $p['monev'] ?? ($def['monev'] ?? ''),
                        $p['catatan'] ?? ($def['catatan'] ?? 'Nilai contoh, sesuaikan dengan kondisi dan kemampuan madrasah.'),
                        (int)($p['mulai'] ?? 7),
                        (int)($p['selesai'] ?? 12),
                    ]);
                    $pid = (int)$pdo->lastInsertId();
                    $i = 0;
                    foreach (($p['kegiatan'] ?? []) as $a) {
                        $i++;
                        $insA->execute([
                            $pid,
                            $a['nama'],
                            $a['tujuan'] ?? '',
                            $a['indikator'] ?? '',
                            $a['target'] ?? '',
                            $a['satuan'] ?? 'kegiatan',
                            (int)($a['mulai'] ?? ($p['mulai'] ?? 7)),
                            (int)($a['selesai'] ?? ($p['selesai'] ?? 12)),
                            $a['pj'] ?? ($p['pj'] ?? ($def['pj'] ?? 'Kepala Madrasah')),
                            (float)($a['biaya'] ?? 0),
                            $a['sumber'] ?? ($p['sumber'] ?? ($def['sumber'] ?? 'BOS/BOSDA (contoh)')),
                            $a['output'] ?? '',
                            $i,
                        ]);
                    }
                }
            }
            $pdo->commit();
            $pdo->prepare("INSERT INTO rkjm_meta (meta_key, meta_value) VALUES (?, '1')
                ON DUPLICATE KEY UPDATE meta_value = '1'")->execute([$flagKey]);
        } catch (PDOException $e) {
            $pdo->rollBack();
            error_log('RKT seed error: ' . $e->getMessage());
        }
    }

    function rktDefaultCatalog(): array
    {
        static $catalog = null;
        if ($catalog === null) {
            $path = __DIR__ . '/rkt_templates_default.php';
            $catalog = is_file($path) ? (require $path) : [];
        }
        return $catalog;
    }

    /**
     * Seed data contoh monitoring & evaluasi untuk kegiatan RKT yang belum punya catatan monitoring.
     * Bersifat referensi / draf awal; Kepala Madrasah dapat mengubah, melengkapi, atau menghapus kapan saja.
     */
    function rktSeedMonitoringExamples(PDO $pdo): int
    {
        try {
            $monevByBidang = [
                'Pengembangan Kurikulum dan Pembelajaran' => [
                    'target'              => 'Terlaksana sesuai jadwal dan indikator program',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Baik',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Lakukan evaluasi dan penyesuaian pada semester berikutnya',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'Pengembangan Kompetensi Pendidik dan Tenaga Kependidikan' => [
                    'target'              => 'Minimal 80% peserta mengikuti kegiatan pengembangan kompetensi',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Cukup Baik',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Tindak lanjuti dengan pendampingan dan observasi pasca-pelatihan',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'Pengembangan Peserta Didik' => [
                    'target'              => 'Peserta didik mencapai perkembangan sesuai indikator yang ditetapkan',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Baik',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Berikan pendampingan lanjutan bagi peserta didik yang belum mencapai target',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'Pengembangan Sarana dan Prasarana' => [
                    'target'              => 'Sarana/prasarana dalam kondisi layak dan terpelihara',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Cukup',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Lakukan pemeliharaan berkala dan evaluasi kondisi fisik tiap semester',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'Pengembangan Tata Kelola dan Manajemen Madrasah' => [
                    'target'              => 'Administrasi tertib dan laporan tersedia tepat waktu',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Baik',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Evaluasi sistem administrasi dan perbaiki prosedur yang belum optimal',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'Pengembangan Keuangan dan Pembiayaan' => [
                    'target'              => 'Realisasi anggaran sesuai RAB dengan deviasi maksimal 10%',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Baik',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Lakukan reviu anggaran dan pertanggungjawaban secara berkala',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'Pengembangan Budaya dan Lingkungan Madrasah' => [
                    'target'              => 'Pembiasaan berjalan rutin; nilai observasi minimal 80',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Cukup Baik',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Perkuat pembiasaan melalui keteladanan guru dan apresiasi warga madrasah',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'Pengembangan Hubungan Masyarakat dan Kemitraan' => [
                    'target'              => 'Komunikasi berjalan rutin; minimal 2 pertemuan per tahun',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Baik',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Tingkatkan keterlibatan mitra melalui kanal komunikasi yang konsisten',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
                'default' => [
                    'target'              => 'Kegiatan terlaksana sesuai rencana',
                    'realisasi'           => '(Isi realisasi setelah kegiatan berlangsung)',
                    'penilaian_kualitatif'=> 'Cukup',
                    'kendala'             => '(Isi kendala jika ada)',
                    'tindak_lanjut'       => 'Evaluasi dan tindak lanjuti temuan pada siklus berikutnya',
                    'catatan_evaluasi'    => 'Data contoh/referensi. Perbarui setelah pelaksanaan kegiatan.',
                ],
            ];

            // 1. Kegiatan yang belum punya monitoring
            $stmtAct = $pdo->query("
                SELECT a.id AS act_id, a.program_id, a.nama_kegiatan, a.jadwal_mulai, a.jadwal_selesai,
                       a.target_volume, a.satuan, a.penanggung_jawab,
                       p.bidang_nama, p.nama_program
                FROM rkt_activities a
                JOIN rkt_programs p ON p.id = a.program_id
                WHERE (SELECT COUNT(*) FROM rkt_monitoring m WHERE m.activity_id = a.id) = 0
            ");
            $activities = $stmtAct->fetchAll(PDO::FETCH_ASSOC);

            // 2. Program yang belum punya monitoring level-program
            $stmtProg = $pdo->query("
                SELECT p.id AS prog_id, p.bidang_nama, p.nama_program, p.penanggung_jawab
                FROM rkt_programs p
                WHERE (SELECT COUNT(*) FROM rkt_monitoring m WHERE m.program_id = p.id AND m.activity_id IS NULL) = 0
            ");
            $programs = $stmtProg->fetchAll(PDO::FETCH_ASSOC);

            if (empty($activities) && empty($programs)) {
                return 0;
            }

            $ins = $pdo->prepare("
                INSERT INTO rkt_monitoring
                    (program_id, activity_id, tanggal_pelaksanaan, target, realisasi,
                     persentase_capaian, penilaian_kualitatif, status_pelaksanaan,
                     kendala, tindak_lanjut, output_aktual, bukti, catatan_evaluasi, petugas_evaluasi, realisasi_biaya)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ");

            $count = 0;
            foreach ($activities as $a) {
                $bidang = $a['bidang_nama'] ?? '';
                $tmpl = $monevByBidang[$bidang] ?? $monevByBidang['default'];
                $tanggal = $a['jadwal_mulai'] ?: $a['jadwal_selesai'] ?: date('Y-m-d');
                $vol = trim(($a['target_volume'] ? $a['target_volume'] . ' ' . $a['satuan'] : ''));
                $target_txt = $vol ?: $tmpl['target'];
                $keg = trim($a['nama_kegiatan'] ?? '');
                $out = trim($a['output'] ?? '');

                if ($vol !== '' && $out !== '') {
                    $realisasi_txt = "Terlaksana {$vol} kegiatan {$keg}; {$out} tersusun dan terdokumentasi.";
                } elseif ($vol !== '') {
                    $realisasi_txt = "Terlaksana {$vol}; kegiatan {$keg} berjalan sesuai jadwal.";
                } elseif ($out !== '') {
                    $realisasi_txt = "Kegiatan {$keg} terlaksana; {$out} terpenuhi.";
                } else {
                    $realisasi_txt = "Kegiatan {$keg} terlaksana sesuai rencana kerja.";
                }

                $ins->execute([
                    $a['program_id'],
                    $a['act_id'],
                    $tanggal,
                    $target_txt,
                    $realisasi_txt,
                    0.00,
                    $tmpl['penilaian_kualitatif'],
                    'belum_dimulai',
                    $tmpl['kendala'],
                    $tmpl['tindak_lanjut'],
                    '',
                    '',
                    $tmpl['catatan_evaluasi'],
                    $a['penanggung_jawab'] ?: 'Kepala Madrasah',
                    null,
                ]);
                $count++;
            }

            foreach ($programs as $p) {
                $bidang = $p['bidang_nama'] ?? '';
                $tmpl = $monevByBidang[$bidang] ?? $monevByBidang['default'];
                $prog = trim($p['nama_program'] ?? '');
                $realisasi_txt = "Seluruh rangkaian kegiatan pada program '{$prog}' terlaksana sesuai target tahunan.";

                $ins->execute([
                    $p['prog_id'],
                    null,
                    date('Y-m-d'),
                    $tmpl['target'],
                    $realisasi_txt,
                    0.00,
                    $tmpl['penilaian_kualitatif'],
                    'belum_dimulai',
                    $tmpl['kendala'],
                    $tmpl['tindak_lanjut'],
                    '',
                    '',
                    $tmpl['catatan_evaluasi'],
                    $p['penanggung_jawab'] ?: 'Kepala Madrasah',
                    null,
                ]);
                $count++;
            }

            return $count;
        } catch (Throwable $e) {
            error_log('RKT seed monitoring examples error: ' . $e->getMessage());
            return 0;
        }
    }

    function rktDocStatusOptions(): array
    {
        return [
            'draf' => 'Draf',
            'penyusunan' => 'Dalam Penyusunan',
            'menunggu' => 'Menunggu Persetujuan',
            'disahkan' => 'Disahkan',
            'diarsipkan' => 'Diarsipkan',
        ];
    }

    function rktProgramStatusOptions(): array
    {
        return [
            'belum_dimulai' => 'Belum Dimulai',
            'berjalan' => 'Berjalan',
            'selesai' => 'Selesai',
            'tertunda' => 'Tertunda',
            'tidak_terlaksana' => 'Tidak Terlaksana',
        ];
    }

    function rktProgramStatusBadge(string $status): string
    {
        $map = [
            'belum_dimulai' => 'badge-secondary',
            'berjalan' => 'badge-warning',
            'selesai' => 'badge-success',
            'tertunda' => 'badge-info',
            'tidak_terlaksana' => 'badge-danger',
        ];
        return $map[$status] ?? 'badge-secondary';
    }

    function rktRupiah($value, bool $withPrefix = true): string
    {
        $n = (float)$value;
        return ($withPrefix ? 'Rp ' : '') . number_format($n, 0, ',', '.');
    }

    function rktTanggal(?string $date): string
    {
        if (!$date) {
            return '-';
        }
        $ts = strtotime($date);
        return $ts ? date('d/m/Y', $ts) : '-';
    }

    /**
     * Sinkronkan rentang jadwal program RKT dari jadwal kegiatan-kegiatan di dalamnya
     * (MIN(jadwal_mulai) s.d. MAX(jadwal_selesai)).
     */
    function rktSyncProgramSchedule(PDO $pdo, int $programId): array
    {
        if ($programId <= 0) {
            return ['jadwal_mulai' => null, 'jadwal_selesai' => null];
        }

        $stmt = $pdo->prepare("SELECT 
                MIN(COALESCE(jadwal_mulai, jadwal_selesai)) AS min_mulai, 
                MAX(COALESCE(jadwal_selesai, jadwal_mulai)) AS max_selesai,
                COUNT(*) AS total_activities
            FROM rkt_activities 
            WHERE program_id = ?");
        $stmt->execute([$programId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        $totalAct = (int)($row['total_activities'] ?? 0);
        $minMulai = !empty($row['min_mulai']) ? $row['min_mulai'] : null;
        $maxSelesai = !empty($row['max_selesai']) ? $row['max_selesai'] : null;

        // Jadwal program sendiri tidak dihapus saat kegiatan belum berjadwal.
        // Rentang kegiatan digabung dengan jadwal program yang sudah ada.
        $own = $pdo->prepare("SELECT jadwal_mulai, jadwal_selesai FROM rkt_programs WHERE id = ?");
        $own->execute([$programId]);
        $ownRow = $own->fetch(PDO::FETCH_ASSOC) ?: [];
        $progMulai = !empty($ownRow['jadwal_mulai']) ? $ownRow['jadwal_mulai'] : null;
        $progSelesai = !empty($ownRow['jadwal_selesai']) ? $ownRow['jadwal_selesai'] : null;

        $newMulai = $progMulai;
        $newSelesai = $progSelesai;
        if ($minMulai !== null && ($newMulai === null || $minMulai < $newMulai)) {
            $newMulai = $minMulai;
        }
        if ($maxSelesai !== null && ($newSelesai === null || $maxSelesai > $newSelesai)) {
            $newSelesai = $maxSelesai;
        }

        if ($totalAct > 0 && ($newMulai !== $progMulai || $newSelesai !== $progSelesai)) {
            $upd = $pdo->prepare("UPDATE rkt_programs SET jadwal_mulai = ?, jadwal_selesai = ? WHERE id = ?");
            $upd->execute([$newMulai, $newSelesai, $programId]);
        }

        return ['jadwal_mulai' => $newMulai, 'jadwal_selesai' => $newSelesai];
    }

    /**
     * Sinkronkan seluruh jadwal program RKT dalam suatu dokumen berdasarkan kegiatan aktual.
     */
    function rktSyncAllProgramsSchedule(PDO $pdo, int $documentId = 0): int
    {
        $sql = "SELECT DISTINCT program_id FROM rkt_activities";
        $params = [];
        if ($documentId > 0) {
            $sql = "SELECT DISTINCT a.program_id 
                    FROM rkt_activities a 
                    INNER JOIN rkt_programs p ON p.id = a.program_id 
                    WHERE p.document_id = ?";
            $params = [$documentId];
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $progIds = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $synced = 0;
        foreach ($progIds as $pid) {
            rktSyncProgramSchedule($pdo, (int)$pid);
            $synced++;
        }
        return $synced;
    }

    /** Dokumen RKT berdasarkan id, tahun, atau terbaru. */
    function rktGetDocument(PDO $pdo, int $id = 0, int $tahun = 0): ?array
    {
        if ($id > 0) {
            $stmt = $pdo->prepare("SELECT * FROM rkt_documents WHERE id = ? LIMIT 1");
            $stmt->execute([$id]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        }
        if ($tahun > 0) {
            $stmt = $pdo->prepare("SELECT * FROM rkt_documents WHERE tahun = ? ORDER BY id DESC LIMIT 1");
            $stmt->execute([$tahun]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        }
        $row = $pdo->query("SELECT * FROM rkt_documents ORDER BY tahun DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    function rktDocuments(PDO $pdo): array
    {
        return $pdo->query("SELECT id, tahun, status, nama_madrasah FROM rkt_documents ORDER BY tahun DESC, id DESC")
            ->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Cari dokumen RKJM yang mencakup tahun tertentu. */
    function rktFindRkjmDocForYear(PDO $pdo, int $tahun): ?array
    {
        if ($tahun <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM rkjm_documents WHERE tahun_awal <= ? AND tahun_akhir >= ?
            ORDER BY tahun_awal DESC, id DESC LIMIT 1");
        $stmt->execute([$tahun, $tahun]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Target tahunan program RKJM pada tahun kalender tertentu. */
    function rktRkjmTarget(PDO $pdo, int $rkjmProgramId, int $tahun): ?string
    {
        if ($rkjmProgramId <= 0 || $tahun <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT target FROM rkjm_program_targets
            WHERE program_id = ? AND tahun_kalender = ? ORDER BY tahun_ke ASC LIMIT 1");
        $stmt->execute([$rkjmProgramId, $tahun]);
        $val = $stmt->fetchColumn();
        return $val === false ? null : (string)$val;
    }

    /** Hitung alokasi estimasi anggaran tahunan dari program RKJM berdasarkan target aktif per tahun. */
    function rktCalcAnnualBudget(PDO $pdo, int $rkjmProgramId, float $totalAnggaran): float
    {
        if ($totalAnggaran <= 0 || $rkjmProgramId <= 0) {
            return 0.0;
        }
        $cnt = (int)$pdo->query("SELECT COUNT(*) FROM rkjm_program_targets WHERE program_id = " . (int)$rkjmProgramId . " AND COALESCE(target,'') <> ''")->fetchColumn();
        if ($cnt <= 0) {
            $cnt = 1;
        }
        return round($totalAnggaran / $cnt, 2);
    }

    /** Ringkasan dari data aktual. */
    function rktSummary(PDO $pdo, int $documentId): array
    {
        $summary = [
            'program' => 0,
            'kegiatan' => 0,
            'belum' => 0,
            'berjalan' => 0,
            'selesai' => 0,
            'tertunda' => 0,
            'tidak_terlaksana' => 0,
            'anggaran' => 0.0,
            'anggaran_kegiatan' => 0.0,
            'realisasi' => 0.0,
            'per_bidang' => [],
        ];
        if ($documentId <= 0) {
            return $summary;
        }

        $stmt = $pdo->prepare("SELECT status, COUNT(*) AS c, COALESCE(SUM(estimasi_anggaran),0) AS total
            FROM rkt_programs WHERE document_id = ? GROUP BY status");
        $stmt->execute([$documentId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $c = (int)$r['c'];
            $summary['program'] += $c;
            $summary['anggaran'] += (float)$r['total'];
            switch ($r['status']) {
                case 'berjalan':
                    $summary['berjalan'] += $c;
                    break;
                case 'selesai':
                    $summary['selesai'] += $c;
                    break;
                case 'tertunda':
                    $summary['tertunda'] += $c;
                    break;
                case 'tidak_terlaksana':
                    $summary['tidak_terlaksana'] += $c;
                    break;
                default:
                    $summary['belum'] += $c;
            }
        }

        $stmt = $pdo->prepare("SELECT COUNT(*) AS c, COALESCE(SUM(a.estimasi_biaya),0) AS total
            FROM rkt_activities a INNER JOIN rkt_programs p ON p.id = a.program_id
            WHERE p.document_id = ?");
        $stmt->execute([$documentId]);
        $act = $stmt->fetch(PDO::FETCH_ASSOC);
        $summary['kegiatan'] = (int)($act['c'] ?? 0);
        $summary['anggaran_kegiatan'] = (float)($act['total'] ?? 0);

        // Realisasi anggaran: program yang sudah berjalan/selesai dianggap telah
        // menyerap anggarannya. Program belum_dimulai/tertunda/tidak_terlaksana = 0.
        $stmt = $pdo->prepare("SELECT
                COALESCE(SUM(CASE WHEN status IN ('berjalan','selesai') AND COALESCE(estimasi_anggaran,0) > 0
                    THEN estimasi_anggaran ELSE 0 END), 0) AS prog,
                COALESCE(SUM(CASE WHEN status IN ('berjalan','selesai') AND COALESCE(estimasi_anggaran,0) <= 0
                    THEN (SELECT COALESCE(SUM(a.estimasi_biaya),0) FROM rkt_activities a WHERE a.program_id = rkt_programs.id)
                    ELSE 0 END), 0) AS act
            FROM rkt_programs WHERE document_id = ?");
        $stmt->execute([$documentId]);
        $r = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $summary['realisasi'] = (float)($r['prog'] ?? 0) + (float)($r['act'] ?? 0);

        $stmt = $pdo->prepare("SELECT COALESCE(bidang_nama,'Lainnya') AS bidang, COUNT(*) AS c
            FROM rkt_programs WHERE document_id = ? GROUP BY bidang_nama ORDER BY bidang_nama ASC");
        $stmt->execute([$documentId]);
        $summary['per_bidang'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return $summary;
    }

    /** Kegiatan per program (map program_id => rows). */
    function rktActivitiesByProgram(PDO $pdo, array $programIds): array
    {
        if (!$programIds) {
            return [];
        }
        $in = implode(',', array_fill(0, count($programIds), '?'));
        $stmt = $pdo->prepare("SELECT * FROM rkt_activities WHERE program_id IN ($in) ORDER BY urutan ASC, id ASC");
        $stmt->execute(array_map('intval', $programIds));
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int)$r['program_id']][] = $r;
        }
        return $out;
    }

    /** Hitung tanggal dari bulan contoh template pada tahun RKT. */
    function rktMonthStart(int $tahun, int $bulan): string
    {
        $bulan = max(1, min(12, $bulan));
        return sprintf('%04d-%02d-01', $tahun, $bulan);
    }

    function rktMonthEnd(int $tahun, int $bulan): string
    {
        $bulan = max(1, min(12, $bulan));
        $ts = strtotime(sprintf('%04d-%02d-01', $tahun, $bulan));
        return date('Y-m-t', $ts ?: time());
    }

    /** Apakah target RKT berbeda dari target tahunan RKJM. */
    function rktTargetMismatch(?string $rktTarget, ?string $rkjmTarget): bool
    {
        $a = trim((string)$rktTarget);
        $b = trim((string)$rkjmTarget);
        if ($a === '' || $b === '') {
            return false;
        }
        return mb_strtolower(preg_replace('/\s+/', ' ', $a)) !== mb_strtolower(preg_replace('/\s+/', ' ', $b));
    }

    /** Pecah teks kegiatan_utama RKJM menjadi daftar nama kegiatan (max 20, max 255 char). */
    function rktParseKegiatanUtama(?string $text): array
    {
        $text = (string)$text;
        if (trim($text) === '') {
            return [];
        }
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<\/?(p|li|ul|ol|div)[^>]*>/i', "\n", $text);
        $text = strip_tags($text);
        $items = [];
        $lines = preg_split('/\r\n|\r|\n/', $text);
        foreach ($lines as $line) {
            foreach (preg_split('/;/', $line) as $part) {
                $p = trim($part);
                $p = preg_replace('/^[\-\*\•\d\.\()]+/u', '', $p);
                $p = trim($p);
                if ($p !== '' && mb_strlen($p) <= 255) {
                    $items[] = $p;
                }
            }
        }
        $seen = [];
        $out = [];
        foreach ($items as $it) {
            $k = mb_strtolower($it);
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $it;
            if (count($out) >= 20) {
                break;
            }
        }
        return $out;
    }

    /**
     * Cek apakah program RKT boleh berstatus "berjalan" berdasarkan status program RKJM yang dipetakan.
     * Mengembalikan ['ok' => bool, 'message' => string|null, 'rkjm_status' => string|null].
     */
    function rktRkjmStatusGate(PDO $pdo, int $rktProgramId): array
    {
        // Status RKJM yang mengizinkan program RKT menjadi "berjalan".
        $allowed = ['berjalan', 'tercapai'];
        if ($rktProgramId <= 0) {
            return ['ok' => true, 'message' => null, 'rkjm_status' => null];
        }
        $stmt = $pdo->prepare("SELECT rp.status AS rkjm_status, rp.nama_program AS rkjm_nama, p.rkjm_program_id
            FROM rkt_programs p
            LEFT JOIN rkjm_programs rp ON rp.id = p.rkjm_program_id
            WHERE p.id = ?");
        $stmt->execute([$rktProgramId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['ok' => true, 'message' => null, 'rkjm_status' => null];
        }
        if (empty($row['rkjm_program_id'])) {
            return ['ok' => true, 'message' => null, 'rkjm_status' => null];
        }
        $rkjmStatus = (string)($row['rkjm_status'] ?? '');
        if (in_array($rkjmStatus, $allowed, true)) {
            return ['ok' => true, 'message' => null, 'rkjm_status' => $rkjmStatus];
        }
        $labels = [
            'belum_dimulai' => 'Belum Dimulai',
            'ditunda' => 'Ditunda',
            'tidak_tercapai' => 'Tidak Tercapai',
            '' => 'tidak ditemukan',
        ];
        $label = $labels[$rkjmStatus] ?? $rkjmStatus;
        return [
            'ok' => false,
            'message' => 'Program RKJM terkait ("' . ($row['rkjm_nama'] ?? '-') . '") berstatus ' . $label . '. Program RKT baru dapat berstatus "Berjalan" setelah program RKJM berstatus "Berjalan".',
            'rkjm_status' => $rkjmStatus,
        ];
    }

    /** Dokumen RKJM yang terkait dengan dokumen RKT (eksplisit atau berdasarkan tahun). */
    function rktLinkedRkjmDocument(PDO $pdo, array $doc): ?array
    {
        $id = (int)($doc['rkjm_document_id'] ?? 0);
        if ($id > 0) {
            $row = rkjmGetDocument($pdo, $id);
            if ($row) {
                return $row;
            }
        }
        return rktFindRkjmDocForYear($pdo, (int)($doc['tahun'] ?? 0));
    }

    /** Program RKJM (milik dokumen RKJM terkait) beserta target tahunan, atau null bila tidak valid. */
    function rktRkjmProgramForYear(PDO $pdo, int $rkjmDocId, int $rkjmProgramId, int $tahun): ?array
    {
        if ($rkjmDocId <= 0 || $rkjmProgramId <= 0 || $tahun <= 0) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT p.*, t.target AS target_tahunan, t.tahun_kalender
            FROM rkjm_programs p
            INNER JOIN rkjm_program_targets t ON t.program_id = p.id AND t.tahun_kalender = ?
            WHERE p.id = ? AND p.document_id = ? AND COALESCE(t.target,'') <> '' LIMIT 1");
        $stmt->execute([$tahun, $rkjmProgramId, $rkjmDocId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Daftar program RKJM yang valid untuk tahun RKT (untuk mapping program). */
    function rktRkjmProgramOptions(PDO $pdo, int $rkjmDocId, int $tahun): array
    {
        if ($rkjmDocId <= 0 || $tahun <= 0) {
            return [];
        }
        $stmt = $pdo->prepare("SELECT p.id, p.field_id, p.bidang_nama, p.kode_program, p.nama_program,
                p.kondisi_awal, p.tujuan, p.sasaran, p.indikator, p.estimasi_anggaran, p.sumber_dana,
                p.kegiatan_utama, p.monitoring_evaluasi, t.target AS target_tahunan
            FROM rkjm_programs p
            INNER JOIN rkjm_program_targets t ON t.program_id = p.id AND t.tahun_kalender = ?
            WHERE p.document_id = ? AND COALESCE(t.target,'') <> ''
            ORDER BY p.bidang_nama ASC, p.urutan ASC, p.id ASC");
        $stmt->execute([$tahun, $rkjmDocId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['anggaran_tahunan'] = rktCalcAnnualBudget($pdo, (int)$r['id'], (float)($r['estimasi_anggaran'] ?? 0));
            $out[(int)$r['id']] = $r;
        }
        return $out;
    }

    /** Total RAB madrasah (rencana pengeluaran) bila tabel tersedia. */
    function rktRabTotal(PDO $pdo): array
    {
        $out = ['available' => false, 'rencana' => 0.0, 'sumber' => 0.0];
        try {
            $rencana = $pdo->query("SELECT COALESCE(SUM(total),0) FROM tb_rencana_pengeluaran")->fetchColumn();
            $sumber = $pdo->query("SELECT COALESCE(SUM(total),0) FROM tb_sumber_anggaran")->fetchColumn();
            $out['available'] = true;
            $out['rencana'] = (float)$rencana;
            $out['sumber'] = (float)$sumber;
        } catch (PDOException $e) {
            // Tabel RAB belum dibuat: anggaran RKT dianggap belum tersinkron.
        }
        return $out;
    }

    /**
     * Total pagu anggaran RKT untuk satu dokumen.
     * Pagu = jumlah estimasi anggaran program; kegiatan hanya dihitung untuk program
     * yang belum memiliki estimasi anggaran (agar tidak dobel hitung).
     */
    function rktTotalAnggaranDocument(PDO $pdo, int $documentId): float
    {
        $stmt = $pdo->prepare("SELECT
                COALESCE(SUM(estimasi_anggaran), 0) AS program,
                COALESCE(SUM(CASE WHEN COALESCE(estimasi_anggaran,0) = 0 THEN
                    (SELECT COALESCE(SUM(a.estimasi_biaya),0) FROM rkt_activities a WHERE a.program_id = rkt_programs.id)
                    ELSE 0 END), 0) AS kegiatan
            FROM rkt_programs WHERE document_id = ?");
        $stmt->execute([$documentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return (float)($row['program'] ?? 0) + (float)($row['kegiatan'] ?? 0);
    }

    /**
     * Validasi pagu anggaran RKT terhadap pagu RAB madrasah (total sumber anggaran).
     * Mengembalikan ['ok' => bool, 'available' => bool, 'total' => float, 'rab' => float, 'message' => string|null].
     */
    function rktValidateRab(PDO $pdo, int $documentId, float $tambahan = 0.0): array
    {
        $rab = rktRabTotal($pdo);
        $total = rktTotalAnggaranDocument($pdo, $documentId) + $tambahan;
        if (!$rab['available']) {
            return [
                'ok' => false,
                'available' => false,
                'total' => $total,
                'rab' => 0.0,
                'message' => 'RAB madrasah belum tersedia. Anggaran RKT tidak dapat disinkronkan sebelum RAB madrasah diisi.',
            ];
        }
        // Pagu RAB madrasah = total sumber anggaran; bila belum ada, pakai total rencana pengeluaran.
        $batas = $rab['sumber'] > 0 ? $rab['sumber'] : $rab['rencana'];
        if ($batas <= 0) {
            return [
                'ok' => false,
                'available' => true,
                'total' => $total,
                'rab' => 0.0,
                'message' => 'RAB madrasah belum memiliki sumber anggaran. Isi sumber anggaran RAB terlebih dahulu.',
            ];
        }
        if ($total > $batas + 0.005) {
            return [
                'ok' => false,
                'available' => true,
                'total' => $total,
                'rab' => $batas,
                'message' => 'Pagu anggaran RKT (' . rktRupiah($total) . ') melebihi pagu RAB madrasah (' . rktRupiah($batas) . ').',
            ];
        }
        return [
            'ok' => true,
            'available' => true,
            'total' => $total,
            'rab' => $batas,
            'message' => null,
        ];
    }

    /**
     * Program RKT yang terhubung ke RKJM tetapi tidak valid untuk dokumen RKJM/tahun tsb.
     */
    function rktRkjmMismatchPrograms(PDO $pdo, int $rktDocId, int $rkjmDocId, int $tahun): array
    {
        $stmt = $pdo->prepare("SELECT p.id, p.nama_program, p.rkjm_program_id
            FROM rkt_programs p
            LEFT JOIN rkjm_programs rp ON rp.id = p.rkjm_program_id AND rp.document_id = ?
            LEFT JOIN rkjm_program_targets rt ON rt.program_id = rp.id AND rt.tahun_kalender = ? AND COALESCE(rt.target,'') <> ''
            WHERE p.document_id = ? AND p.rkjm_program_id IS NOT NULL AND p.rkjm_program_id > 0
              AND (rp.id IS NULL OR rt.id IS NULL)");
        $stmt->execute([$rkjmDocId, $tahun, $rktDocId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Validasi program RKT terhadap program RKJM yang dipetakan.
     * Mengembalikan ['error' => string|null, 'warnings' => string[], 'rkjm' => array|null, 'rkjm_doc' => array|null].
     */
    function rktValidateRkjmMapping(PDO $pdo, array $doc, int $rkjmProgramId, array $data): array
    {
        $res = ['error' => null, 'warnings' => [], 'rkjm' => null, 'rkjm_doc' => null];
        if ($rkjmProgramId <= 0) {
            $res['warnings'][] = 'Program ini belum dipetakan ke program RKJM. Program RKT sebaiknya berasal dari RKJM.';
            return $res;
        }
        $tahun = (int)($doc['tahun'] ?? 0);
        $rkjmDoc = rktLinkedRkjmDocument($pdo, $doc);
        if (!$rkjmDoc) {
            $res['error'] = 'Dokumen RKT belum terhubung ke RKJM. Pilih referensi RKJM pada Pengaturan RKT terlebih dahulu.';
            return $res;
        }
        $res['rkjm_doc'] = $rkjmDoc;
        if ($tahun < (int)$rkjmDoc['tahun_awal'] || $tahun > (int)$rkjmDoc['tahun_akhir']) {
            $res['error'] = 'Tahun RKT (' . $tahun . ') berada di luar periode RKJM ' . (int)$rkjmDoc['tahun_awal'] . '-' . (int)$rkjmDoc['tahun_akhir'] . '.';
            return $res;
        }
        $rkjm = rktRkjmProgramForYear($pdo, (int)$rkjmDoc['id'], $rkjmProgramId, $tahun);
        if (!$rkjm) {
            $res['error'] = 'Program RKJM yang dipilih tidak sesuai dengan RKJM ' . (int)$rkjmDoc['tahun_awal'] . '-' . (int)$rkjmDoc['tahun_akhir'] . ' pada tahun ' . $tahun . ' (tidak ditemukan atau belum memiliki target tahunan).';
            return $res;
        }
        $res['rkjm'] = $rkjm;
        if (rktTargetMismatch($data['target_tahunan'] ?? '', $rkjm['target_tahunan'] ?? '')) {
            $res['warnings'][] = 'Target tahunan RKT berbeda dari target RKJM (' . $rkjm['target_tahunan'] . ').';
        }
        return $res;
    }

    /** Tahun ajaran PKM yang sepadan dengan tahun pelaksanaan RKT. */
    function rktProkerTahunAjaran(int $tahun): string
    {
        return $tahun > 0 ? $tahun . '/' . ($tahun + 1) : '';
    }

    /**
     * Baris Komponen Program Kerja (master detail) yang tertaut dokumen RKJM tertentu.
     * Komponen adalah master; PKM tahunan dan RKT ditarik dari sini.
     */
    function rktProkerDetails(PDO $pdo, int $rkjmDocId): array
    {
        if ($rkjmDocId <= 0) {
            return [];
        }
        try {
            $st = $pdo->prepare("SELECT id, komponen, program, kegiatan, tujuan, indikator, target,
                    penanggung_jawab, anggaran, sumber_dana, rkjm_document_id, rkjm_program_id, rkjm_kode
                FROM tb_program_kerja_master_detail
                WHERE rkjm_document_id = ?
                ORDER BY komponen ASC, urutan ASC, id ASC");
            $st->execute([$rkjmDocId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }

    /**
     * Opsi penarikan RKT dari Komponen/PKM beserta status sudah/belum masuk RKT.
     */
    function rktProkerOptions(PDO $pdo, array $doc): array
    {
        $out = [];
        $tahun = (int)($doc['tahun'] ?? 0);
        if ($tahun <= 0) {
            return $out;
        }
        $rkjmDoc = rktLinkedRkjmDocument($pdo, $doc);
        $rkjmDocId = $rkjmDoc ? (int)$rkjmDoc['id'] : 0;

        $imported = [];
        try {
            $st = $pdo->prepare("SELECT proker_detail_id, proker_kerja_id, LOWER(TRIM(nama_program)) AS nama
                FROM rkt_programs WHERE document_id = ?");
            $st->execute([(int)($doc['id'] ?? 0)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                if (!empty($r['proker_detail_id'])) $imported['d:' . (int)$r['proker_detail_id']] = true;
                if (!empty($r['proker_kerja_id'])) $imported['k:' . (int)$r['proker_kerja_id']] = true;
                $imported['n:' . (string)$r['nama']] = true;
            }
        } catch (Throwable $e) {
            // abaikan
        }

        // PKM tahunan pada tahun ajaran yang sama (induk dari RKT tahun ini).
        $pkMap = [];
        try {
            $st = $pdo->prepare("SELECT id, program, rkjm_program_id, rkjm_document_id, waktu_mulai, waktu_selesai
                FROM tb_program_kerja WHERE tahun_ajaran = ? ORDER BY komponen ASC, id ASC");
            $st->execute([rktProkerTahunAjaran($tahun)]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = $r['rkjm_program_id'] ? 'r:' . (int)$r['rkjm_program_id'] : 'n:' . mb_strtolower(trim((string)$r['program']));
                if (!isset($pkMap[$k])) $pkMap[$k] = $r;
            }
        } catch (Throwable $e) {
            // abaikan
        }

        foreach (rktProkerDetails($pdo, $rkjmDocId) as $d) {
            $id = (int)$d['id'];
            $kegiatan = rktParseKegiatanUtama($d['kegiatan'] ?? '');
            $nama = trim((string)$d['program']);
            $rkjmPid = (int)($d['rkjm_program_id'] ?? 0);
            $pakaiPk = $rkjmPid > 0 ? ($pkMap['r:' . $rkjmPid] ?? null) : ($pkMap['n:' . mb_strtolower($nama)] ?? null);

            $anggaran = (float)($d['anggaran'] ?? 0);
            if ($rkjmPid > 0) {
                $anggaran = rktCalcAnnualBudget($pdo, $rkjmPid, $anggaran);
            }

            $out[$id] = [
                'detail_id' => $id,
                'proker_kerja_id' => $pakaiPk ? (int)$pakaiPk['id'] : null,
                'komponen' => (int)$d['komponen'],
                'rkjm_program_id' => $rkjmPid ?: null,
                'rkjm_document_id' => (int)($d['rkjm_document_id'] ?? $rkjmDocId),
                'rkjm_kode' => (string)($d['rkjm_kode'] ?? ''),
                'nama_program' => $nama,
                'kegiatan' => $kegiatan,
                'tujuan' => (string)($d['tujuan'] ?? ''),
                'indikator' => (string)($d['indikator'] ?? ''),
                'target_tahunan' => (string)($d['target'] ?? ''),
                'penanggung_jawab' => (string)($d['penanggung_jawab'] ?? ''),
                'estimasi_anggaran' => $anggaran,
                'sumber_dana' => (string)($d['sumber_dana'] ?? ''),
                'jadwal_mulai' => $pakaiPk ? (string)($pakaiPk['waktu_mulai'] ?? '') : '',
                'jadwal_selesai' => $pakaiPk ? (string)($pakaiPk['waktu_selesai'] ?? '') : '',
                'imported' => isset($imported['d:' . $id])
                    || ($pakaiPk && isset($imported['k:' . (int)$pakaiPk['id']]))
                    || isset($imported['n:' . mb_strtolower($nama)]),
            ];
        }
        return $out;
    }

    /**
     * Tarik baris Komponen Program Kerja menjadi program RKT.
     * Idempoten: detail yang sudah tertaut tidak ditambahkan ulang.
     *
     * @return array{added:int,skipped:int,message:string,error:?string}
     */
    function rktApplyProker(PDO $pdo, array $doc, array $detailIds, string $userId = 'system'): array
    {
        $res = ['added' => 0, 'skipped' => 0, 'message' => '', 'error' => null];
        $docId = (int)($doc['id'] ?? 0);
        $tahun = (int)($doc['tahun'] ?? 0);
        $ids = [];
        foreach ($detailIds as $v) {
            $n = (int)$v;
            if ($n > 0) $ids[$n] = $n;
        }
        if ($docId <= 0 || !$ids) {
            $res['error'] = 'Tidak ada komponen Program Kerja yang dipilih.';
            return $res;
        }

        $options = rktProkerOptions($pdo, $doc);
        $urutan = (int)$pdo->query("SELECT COALESCE(MAX(urutan),0) FROM rkt_programs WHERE document_id = " . $docId)->fetchColumn();

        $ownTx = !$pdo->inTransaction();
        try {
            if ($ownTx) $pdo->beginTransaction();
            $ins = $pdo->prepare("INSERT INTO rkt_programs
                (document_id, rkjm_program_id, rkjm_document_id, rkjm_referensi, proker_detail_id, proker_kerja_id,
                 field_id, bidang_nama, kode_program, nama_program, kondisi_awal, tujuan, sasaran, indikator,
                 target_tahunan, jadwal_mulai, jadwal_selesai, penanggung_jawab, estimasi_anggaran, sumber_dana, output, monitoring_evaluasi,
                 catatan, status, urutan)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $insAct = $pdo->prepare("INSERT INTO rkt_activities
                (program_id, nama_kegiatan, jadwal_mulai, jadwal_selesai, penanggung_jawab, sumber_dana, status, urutan)
                VALUES (?,?,?,?,?,?,?,?)");

            foreach ($ids as $id) {
                $o = $options[$id] ?? null;
                if (!$o || !empty($o['imported'])) {
                    $res['skipped']++;
                    continue;
                }
                $urutan++;
                $ref = trim((string)$o['rkjm_kode']);
                if ($ref !== '') {
                    $ref = $ref . ' - ' . $o['nama_program'];
                } else {
                    $ref = $o['nama_program'];
                }
                $ins->execute([
                    $docId,
                    $o['rkjm_program_id'] ?: null,
                    $o['rkjm_document_id'] ?: null,
                    $ref,
                    $id,
                    $o['proker_kerja_id'] ?: null,
                    null,
                    null,
                    $o['rkjm_kode'] !== '' ? $o['rkjm_kode'] : null,
                    $o['nama_program'],
                    '',
                    $o['tujuan'],
                    '',
                    $o['indikator'],
                    $o['target_tahunan'],
                    ($o['jadwal_mulai'] ?? '') !== '' ? $o['jadwal_mulai'] : null,
                    ($o['jadwal_selesai'] ?? '') !== '' ? $o['jadwal_selesai'] : null,
                    $o['penanggung_jawab'],
                    (float)$o['estimasi_anggaran'],
                    $o['sumber_dana'],
                    implode('; ', $o['kegiatan']),
                    '',
                    'Ditarik dari Komponen Program Kerja.',
                    statusAutoDariJadwal($o['jadwal_mulai'] ?? '', $o['jadwal_selesai'] ?? '', 'rkt'),
                    $urutan,
                ]);
                $newId = (int)$pdo->lastInsertId();
                $i = 0;
                $statusAct = statusAutoDariJadwal($o['jadwal_mulai'] ?? '', $o['jadwal_selesai'] ?? '', 'rkt');
                foreach ($o['kegiatan'] as $keg) {
                    $i++;
                    $insAct->execute([
                        $newId,
                        $keg,
                        ($o['jadwal_mulai'] ?? '') !== '' ? $o['jadwal_mulai'] : null,
                        ($o['jadwal_selesai'] ?? '') !== '' ? $o['jadwal_selesai'] : null,
                        $o['penanggung_jawab'],
                        $o['sumber_dana'],
                        $statusAct,
                        $i,
                    ]);
                }
                $res['added']++;
            }
            if ($ownTx) $pdo->commit();
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            $res['error'] = 'Gagal menarik komponen: ' . $e->getMessage();
            return $res;
        }

        $res['message'] = $res['added'] . ' program ditarik dari Komponen Program Kerja.'
            . ($res['skipped'] > 0 ? ' ' . $res['skipped'] . ' dilewati karena sudah ada.' : '');
        return $res;
    }

    /**
     * Ringkasan sinkron RKT terhadap Komponen Program Kerja.
     * @return array{total:int,tertaut:int,lepas:int,tanpa_rkjm:int,persen:int,missing:array}
     */
    function rktProkerCoverage(PDO $pdo, array $doc): array
    {
        $out = ['total' => 0, 'tertaut' => 0, 'lepas' => 0, 'tanpa_rkjm' => 0, 'persen' => 0, 'missing' => []];
        $docId = (int)($doc['id'] ?? 0);
        if ($docId <= 0) {
            return $out;
        }
        try {
            $st = $pdo->prepare("SELECT id, nama_program, proker_detail_id, proker_kerja_id, rkjm_program_id
                FROM rkt_programs WHERE document_id = ? ORDER BY urutan ASC, id ASC");
            $st->execute([$docId]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return $out;
        }
        $out['total'] = count($rows);
        foreach ($rows as $r) {
            $linked = !empty($r['proker_detail_id']) || !empty($r['proker_kerja_id']);
            if ($linked) {
                $out['tertaut']++;
            } else {
                $out['lepas']++;
                $out['missing'][] = $r;
            }
            if (empty($r['rkjm_program_id'])) {
                $out['tanpa_rkjm']++;
            }
        }
        $out['persen'] = $out['total'] > 0 ? (int)round(($out['tertaut'] / $out['total']) * 100) : 0;
        return $out;
    }

    /**
     * Lengkapi tautan RKT <-> PKM/komponen untuk baris yang masih lepas
     * (cocok berdasarkan rkjm_program_id atau nama program pada komponen).
     * @return array{pk:int,g:?string}
     */
    function rktProkerRepairLinks(PDO $pdo, array $doc): array
    {
        $out = ['ok' => 0, 'error' => null];
        $docId = (int)($doc['id'] ?? 0);
        if ($docId <= 0) {
            return $out;
        }
        $rkjmDoc = rktLinkedRkjmDocument($pdo, $doc);
        $rkjmDocId = $rkjmDoc ? (int)$rkjmDoc['id'] : 0;
        $details = rktProkerDetails($pdo, $rkjmDocId);
        if (!$details) {
            return $out;
        }
        $byRkjm = [];
        $byName = [];
        foreach ($details as $d) {
            if (!empty($d['rkjm_program_id'])) $byRkjm[(int)$d['rkjm_program_id']] = (int)$d['id'];
            $byName[mb_strtolower(trim((string)$d['program']))] = (int)$d['id'];
        }
        $pkMap = [];
        try {
            $st = $pdo->prepare("SELECT id, program, rkjm_program_id, waktu_mulai, waktu_selesai
                FROM tb_program_kerja WHERE tahun_ajaran = ?");
            $st->execute([rktProkerTahunAjaran((int)($doc['tahun'] ?? 0))]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = $r['rkjm_program_id'] ? 'r:' . (int)$r['rkjm_program_id'] : 'n:' . mb_strtolower(trim((string)$r['program']));
                if (!isset($pkMap[$k])) $pkMap[$k] = $r;
            }
        } catch (Throwable $e) {
            // abaikan
        }
        // Detail komponen -> baris PKM (sumber tautan kerja + tanggal pelaksanaan).
        $detailPk = [];
        foreach ($details as $d) {
            $rkjmPid = (int)($d['rkjm_program_id'] ?? 0);
            $nama = mb_strtolower(trim((string)$d['program']));
            $pkRow = $rkjmPid > 0 ? ($pkMap['r:' . $rkjmPid] ?? null) : ($pkMap['n:' . $nama] ?? null);
            if ($pkRow) $detailPk[(int)$d['id']] = $pkRow;
        }
        try {
            $st = $pdo->prepare("SELECT id, nama_program, rkjm_program_id, proker_detail_id, proker_kerja_id,
                    jadwal_mulai, jadwal_selesai
                FROM rkt_programs WHERE document_id = ?");
            $st->execute([$docId]);
            $upd = $pdo->prepare("UPDATE rkt_programs SET proker_detail_id = ?, proker_kerja_id = ?,
                    jadwal_mulai = ?, jadwal_selesai = ? WHERE id = ?");
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $rkjmPid = (int)($r['rkjm_program_id'] ?? 0);
                $nama = mb_strtolower(trim((string)$r['nama_program']));
                $detailId = (int)($r['proker_detail_id'] ?? 0);
                if ($detailId <= 0) {
                    $detailId = $rkjmPid > 0 ? ($byRkjm[$rkjmPid] ?? 0) : 0;
                    if ($detailId <= 0) $detailId = $byName[$nama] ?? 0;
                }
                $pkRow = $detailId > 0 ? ($detailPk[$detailId] ?? null) : null;
                $kerjaId = (int)($r['proker_kerja_id'] ?? 0);
                if ($kerjaId <= 0 && $pkRow) $kerjaId = (int)$pkRow['id'];
                $mulai = substr((string)($r['jadwal_mulai'] ?? ''), 0, 10);
                $selesai = substr((string)($r['jadwal_selesai'] ?? ''), 0, 10);
                if ($mulai === '' && $pkRow && !empty($pkRow['waktu_mulai'])) {
                    $mulai = substr((string)$pkRow['waktu_mulai'], 0, 10);
                }
                if ($selesai === '' && $pkRow && !empty($pkRow['waktu_selesai'])) {
                    $selesai = substr((string)$pkRow['waktu_selesai'], 0, 10);
                }
                $newDetail = $detailId > 0 ? $detailId : null;
                $newKerja = $kerjaId > 0 ? $kerjaId : null;
                $oldDetail = !empty($r['proker_detail_id']) ? (int)$r['proker_detail_id'] : null;
                $oldKerja = !empty($r['proker_kerja_id']) ? (int)$r['proker_kerja_id'] : null;
                $oldMulai = substr((string)($r['jadwal_mulai'] ?? ''), 0, 10);
                $oldSelesai = substr((string)($r['jadwal_selesai'] ?? ''), 0, 10);
                if ($newDetail === $oldDetail && $newKerja === $oldKerja
                    && $mulai === $oldMulai && $selesai === $oldSelesai) {
                    continue;
                }
                $upd->execute([
                    $newDetail,
                    $newKerja,
                    $mulai !== '' ? $mulai : null,
                    $selesai !== '' ? $selesai : null,
                    (int)$r['id'],
                ]);
                $out['ok']++;
            }
        } catch (Throwable $e) {
            $out['error'] = $e->getMessage();
        }
        // Status mengikuti jadwal setelah tautan & tanggal diperbaiki.
        statusAutoSyncRkt($pdo, $docId);
        return $out;
    }
}
