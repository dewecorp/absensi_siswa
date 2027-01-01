<?php
// Keterkaitan Program Kerja Madrasah (PKM) dengan RKJM.
// PKM adalah penjabaran RKJM ke program/kegiatan tahunan yang lebih teknis.
// File ini menyediakan skema penghubung, pemeriksaan kesinkronan, dan penarikan
// program RKJM menjadi baris tb_program_kerja.

if (!function_exists('prokerRkjmEnsureSchema')) {
    /**
     * Pastikan kolom keterkaitan RKJM tersedia.
     * Tautan disimpan di MASTER komponen (tb_program_kerja_master_detail),
     * karena PKM tahunan ditarik dari komponen. Kolom rkjm_* pada
     * tb_program_kerja hanya salinan referensi saat baris dibuat.
     */
    function prokerRkjmEnsureSchema(PDO $pdo): void
    {
        try {
            // Master komponen/detail (sumber) menampung tautan RKJM.
            $cols = $pdo->query("SHOW COLUMNS FROM tb_program_kerja_master_detail")->fetchAll(PDO::FETCH_COLUMN, 0);
            foreach ([
                'rkjm_document_id' => 'INT NULL AFTER urutan',
                'rkjm_program_id'  => 'INT NULL AFTER rkjm_document_id',
                'rkjm_kode'        => 'VARCHAR(30) NULL AFTER rkjm_program_id',
                'penanggung_jawab' => 'VARCHAR(255) NULL AFTER target',
                'anggaran'         => 'DECIMAL(15,2) NOT NULL DEFAULT 0 AFTER penanggung_jawab',
                'sumber_dana'      => 'VARCHAR(255) NULL AFTER anggaran',
            ] as $col => $def) {
                if (!in_array($col, $cols, true)) {
                    $pdo->exec("ALTER TABLE tb_program_kerja_master_detail ADD COLUMN `$col` $def");
                }
            }
            $idx = $pdo->query("SHOW INDEX FROM tb_program_kerja_master_detail WHERE Key_name='idx_proker_master_rkjm'")->fetchAll(PDO::FETCH_ASSOC);
            if (!$idx) {
                $pdo->exec("ALTER TABLE tb_program_kerja_master_detail ADD INDEX idx_proker_master_rkjm (rkjm_document_id, rkjm_program_id)");
            }

            // Salinan referensi pada baris PKM tahunan (dipakai badge & filter).
            $cols2 = $pdo->query("SHOW COLUMNS FROM tb_program_kerja")->fetchAll(PDO::FETCH_COLUMN, 0);
            foreach (['rkjm_document_id' => 'INT NULL AFTER tahun_ajaran', 'rkjm_program_id' => 'INT NULL AFTER rkjm_document_id', 'rkjm_kode' => 'VARCHAR(30) NULL AFTER rkjm_program_id'] as $col => $def) {
                if (!in_array($col, $cols2, true)) {
                    $pdo->exec("ALTER TABLE tb_program_kerja ADD COLUMN `$col` $def");
                }
            }
            $idx2 = $pdo->query("SHOW INDEX FROM tb_program_kerja WHERE Key_name='idx_proker_rkjm'")->fetchAll(PDO::FETCH_ASSOC);
            if (!$idx2) {
                $pdo->exec("ALTER TABLE tb_program_kerja ADD INDEX idx_proker_rkjm (rkjm_document_id, rkjm_program_id)");
            }
        } catch (Throwable $e) {
            error_log('prokerRkjmEnsureSchema: ' . $e->getMessage());
        }
    }
}

if (!function_exists('prokerRkjmDocuments')) {
    function prokerRkjmDocuments(PDO $pdo): array
    {
        try {
            return $pdo->query("SELECT id, nomor_dokumen, tahun_awal, tahun_akhir, status
                FROM rkjm_documents ORDER BY tahun_awal DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('prokerRkjmDocument')) {
    function prokerRkjmDocument(PDO $pdo, int $id = 0): ?array
    {
        try {
            if ($id > 0) {
                $st = $pdo->prepare("SELECT * FROM rkjm_documents WHERE id=?");
                $st->execute([$id]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                return $row ?: null;
            }
            $row = $pdo->query("SELECT * FROM rkjm_documents ORDER BY tahun_awal DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            return $row ?: null;
        } catch (Throwable $e) {
            return null;
        }
    }
}

if (!function_exists('prokerRkjmDefaultDocumentId')) {
    /**
     * Dokumen RKJM yang mencakup tahun ajaran aktif; jika tidak ada, dokumen terbaru.
     */
    function prokerRkjmDefaultDocumentId(PDO $pdo, string $tahunAjaran = ''): int
    {
        $tahun = (int)substr($tahunAjaran, 0, 4);
        try {
            if ($tahun > 0) {
                $st = $pdo->prepare("SELECT id FROM rkjm_documents
                    WHERE tahun_awal <= ? AND tahun_akhir >= ?
                    ORDER BY tahun_awal DESC, id DESC LIMIT 1");
                $st->execute([$tahun, $tahun]);
                $id = (int)$st->fetchColumn();
                if ($id > 0) return $id;
            }
            $id = (int)$pdo->query("SELECT id FROM rkjm_documents ORDER BY tahun_awal DESC, id DESC LIMIT 1")->fetchColumn();
            return $id;
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('prokerRkjmPrograms')) {
    function prokerRkjmPrograms(PDO $pdo, int $documentId, int $tahun = 0): array
    {
        if ($documentId <= 0) return [];
        try {
            $st = $pdo->prepare("SELECT p.*, t.target AS target_tahun
                FROM rkjm_programs p
                LEFT JOIN rkjm_program_targets t
                    ON t.program_id = p.id AND t.tahun_kalender = ?
                WHERE p.document_id = ?
                ORDER BY p.field_id ASC, p.urutan ASC, p.id ASC");
            $st->execute([$tahun, $documentId]);
            return $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('prokerRkjmParseKegiatan')) {
    function prokerRkjmParseKegiatan(?string $text): array
    {
        $text = (string)$text;
        if (trim($text) === '') return [];
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text);
        $text = preg_replace('/<\/?(p|li|ul|ol|div)[^>]*>/i', "\n", $text);
        $text = strip_tags($text);
        $items = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $line) {
            foreach (preg_split('/;/', $line) as $part) {
                $p = trim(preg_replace('/^[\-\*\d\.\(\)]+/u', '', trim($part)));
                if ($p !== '') $items[] = $p;
            }
        }
        $out = [];
        $seen = [];
        foreach ($items as $it) {
            $k = mb_strtolower($it);
            if (isset($seen[$k])) continue;
            $seen[$k] = true;
            $out[] = $it;
            if (count($out) >= 20) break;
        }
        return $out;
    }
}

if (!function_exists('prokerKomponenUntukBidang')) {
    /**
     * Petakan bidang RKJM ke nomor komponen Program Kerja Madrasah.
     */
    function prokerKomponenUntukBidang(array $komponenList, string $bidang): int
    {
        if (!$komponenList) return 0;
        $b = mb_strtolower(trim($bidang));
        if ($b === '') return (int)array_key_first($komponenList);

        $rules = [
            ['kurikulum', 'pembelajaran', 'asesmen', 'literasi', 'numerasi', 'pembelajaran mendalam'],
            ['peserta didik', 'kesiswaan', 'siswa', 'murid', 'bimbingan', 'konseling', 'prestasi', 'ekstrakurikuler'],
            ['pendidik', 'tenaga kependidikan', 'guru', 'kompetensi', 'pengembangan sdm'],
            ['keuangan', 'pembiayaan', 'anggaran', 'penganggaran'],
            ['sarana', 'prasarana', 'inventaris', 'bangunan'],
            ['tata kelola', 'manajemen', 'administrasi', 'tata usaha', 'dokumen', 'akreditasi'],
            ['budaya', 'lingkungan', 'karakter', 'keagamaan', 'akhlak', 'religius'],
            ['hubungan masyarakat', 'kemitraan', 'humas', 'komite', 'masyarakat'],
            ['mutu', 'evaluasi', 'monitoring', 'supervisi', 'tindak lanjut'],
        ];

        $best = 0;
        $bestScore = 0;
        foreach ($komponenList as $no => $kom) {
            $nama = mb_strtolower((string)($kom['nama'] ?? ''));
            $ruang = mb_strtolower((string)($kom['ruang'] ?? ''));
            $score = 0;
            foreach ($rules as $i => $keys) {
                $inBidang = false;
                foreach ($keys as $kw) {
                    if ($kw !== '' && mb_strpos($b, $kw) !== false) { $inBidang = true; break; }
                }
                if (!$inBidang) continue;
                foreach ($keys as $kw) {
                    if ($kw === '') continue;
                    if (mb_strpos($nama, $kw) !== false) { $score += 12; }
                    elseif (mb_strpos($ruang, $kw) !== false) { $score += 3; }
                }
            }
            foreach (preg_split('/[^a-z0-9]+/', $b) as $tok) {
                if (mb_strlen($tok) < 4 || in_array($tok, ['dan', 'yang', 'untuk', 'dalam', 'serta', 'pada', 'dari', 'the'], true)) continue;
                if (mb_strpos($nama, $tok) !== false) $score += 3;
                if (mb_strpos($ruang, $tok) !== false) $score += 1;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = (int)$no;
            }
        }

        if ($best > 0) return $best;

        // Fallback: kecocokan kata kunci langsung pada nama komponen.
        foreach ($komponenList as $no => $kom) {
            $nama = mb_strtolower((string)($kom['nama'] ?? ''));
            foreach (['kurikulum', 'kesiswaan', 'pendidik', 'keuangan', 'sarana', 'mutu'] as $kw) {
                if (mb_strpos($b, $kw) !== false && mb_strpos($nama, $kw) !== false) return (int)$no;
            }
        }
        return (int)array_key_first($komponenList);
    }
}

if (!function_exists('prokerRkjmDocCovers')) {
    function prokerRkjmDocCovers(PDO $pdo, int $documentId, string $tahunAjaran): bool
    {
        $doc = prokerRkjmDocument($pdo, $documentId);
        if (!$doc) return false;
        $tahun = (int)substr($tahunAjaran, 0, 4);
        if ($tahun <= 0) return true;
        return $tahun >= (int)$doc['tahun_awal'] && $tahun <= (int)$doc['tahun_akhir'];
    }
}

if (!function_exists('prokerRkjmValidateLink')) {
    /**
     * Pastikan program RKJM yang dipilih memang milik dokumen RKJM yang dipilih.
     * @return array{ok:bool,message:?string,program:?array}
     */
    function prokerRkjmValidateLink(PDO $pdo, int $documentId, int $programId, string $tahunAjaran = ''): array
    {
        if ($programId <= 0) {
            return ['ok' => true, 'message' => null, 'program' => null];
        }
        if ($documentId <= 0) {
            return ['ok' => false, 'message' => 'Program RKJM dipilih tanpa dokumen RKJM induk.', 'program' => null];
        }
        if ($tahunAjaran !== '' && !prokerRkjmDocCovers($pdo, $documentId, $tahunAjaran)) {
            return ['ok' => false, 'message' => 'Dokumen RKJM tidak mencakup tahun ajaran ' . $tahunAjaran . '.', 'program' => null];
        }
        try {
            $st = $pdo->prepare("SELECT * FROM rkjm_programs WHERE id=? LIMIT 1");
            $st->execute([$programId]);
            $prog = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => 'Gagal membaca program RKJM.', 'program' => null];
        }
        if (!$prog) {
            return ['ok' => false, 'message' => 'Program RKJM tidak ditemukan.', 'program' => null];
        }
        if ((int)$prog['document_id'] !== $documentId) {
            return ['ok' => false, 'message' => 'Program RKJM bukan bagian dari dokumen RKJM yang dipilih.', 'program' => null];
        }
        return ['ok' => true, 'message' => null, 'program' => $prog];
    }
}

if (!function_exists('prokerRkjmMonitoringNilai')) {
    /**
     * Ambil evaluasi & tindak lanjut dari monitoring RKJM terakhir sebuah program.
     * Dipakai untuk mengisi komponen yang masih kosong (isian manual tidak ditimpa).
     *
     * @return array{evaluasi:string,tindak_lanjut:string}
     */
    function prokerRkjmMonitoringNilai(PDO $pdo, int $programId): array
    {
        $out = ['evaluasi' => '', 'tindak_lanjut' => ''];
        if ($programId <= 0) return $out;
        try {
            $st = $pdo->prepare("SELECT realisasi, catatan_evaluasi, kendala, tindak_lanjut
                FROM rkjm_monitoring WHERE program_id = ?
                ORDER BY tahun_kalender DESC, id DESC LIMIT 1");
            $st->execute([$programId]);
            $m = $st->fetch(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return $out;
        }
        if (!$m) return $out;

        $evaluasi = trim((string)($m['realisasi'] ?? ''));
        if ($evaluasi === '') $evaluasi = trim((string)($m['catatan_evaluasi'] ?? ''));
        $kendala = trim((string)($m['kendala'] ?? ''));
        if ($kendala !== '') {
            $evaluasi .= ($evaluasi !== '' ? "\n\n" : '') . 'Kendala: ' . $kendala;
        }
        $out['evaluasi'] = $evaluasi;
        $out['tindak_lanjut'] = trim((string)($m['tindak_lanjut'] ?? ''));
        return $out;
    }
}

if (!function_exists('prokerRkjmCoverage')) {
    /**
     * Ringkasan kesinkronan KOMPONEN Program Kerja dengan RKJM.
     * Setiap program RKJM harus dipetakan ke satu komponen master detail.
     */
    function prokerRkjmCoverage(PDO $pdo, int $documentId, string $tahunAjaran): array
    {
        $doc = prokerRkjmDocument($pdo, $documentId);
        $programs = prokerRkjmPrograms($pdo, $documentId, (int)substr($tahunAjaran, 0, 4));

        $linked = [];
        $totalRows = 0;
        $linkedRows = 0;
        try {
            $st = $pdo->prepare("SELECT rkjm_program_id, COUNT(*) AS jml
                FROM tb_program_kerja_master_detail
                WHERE rkjm_program_id IS NOT NULL AND rkjm_program_id > 0
                GROUP BY rkjm_program_id");
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $linked[(int)$r['rkjm_program_id']] = (int)$r['jml'];
            }
        } catch (Throwable $e) {
            // biarkan nol
        }

        $komponenList = function_exists('prokerGetKomponenList') ? prokerGetKomponenList($pdo) : [];
        $missing = [];
        foreach ($programs as $i => $p) {
            $pid = (int)$p['id'];
            $programs[$i]['kegiatan_list'] = prokerRkjmParseKegiatan($p['kegiatan_utama'] ?? '');
            $programs[$i]['jumlah_pk'] = $linked[$pid] ?? 0;
            $programs[$i]['terjabarkan'] = ($linked[$pid] ?? 0) > 0;
            $programs[$i]['komponen'] = prokerKomponenUntukBidang($komponenList, (string)($p['bidang_nama'] ?? ''));
            if (!$programs[$i]['terjabarkan']) $missing[] = $programs[$i];
        }

        return [
            'document' => $doc,
            'tahun_ajaran' => $tahunAjaran,
            'programs' => $programs,
            'total_program' => count($programs),
            'terjabarkan' => count($programs) - count($missing),
            'missing' => $missing,
            'total_pk' => $totalRows,
            'pk_tertaut' => $linkedRows,
            'pk_lepas' => 0,
            'persen' => count($programs) > 0 ? (int)round(((count($programs) - count($missing)) / count($programs)) * 100) : 0,
        ];
    }
}

if (!function_exists('prokerRkjmSync')) {
    /**
     * Tarik program RKJM menjadi komponen Program Kerja (master detail).
     * PKM tahunan nantinya ditarik dari komponen ini saat membuat Program Kerja.
     * Idempoten per komponen: program RKJM dipetakan sekali; baris lama
     * bernama sama tanpa tautan dilekati, bukan diduplikasi.
     *
     * @return array{inserted:int,updated:int,skipped:int,error:?string}
     */
    function prokerRkjmSync(PDO $pdo, int $documentId, string $tahunAjaran, array $komponenList, array $opts = []): array
    {
        $out = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'error' => null];
        $doc = prokerRkjmDocument($pdo, $documentId);
        if (!$doc) {
            $out['error'] = 'Dokumen RKJM tidak ditemukan.';
            return $out;
        }
        if (!prokerRkjmDocCovers($pdo, $documentId, $tahunAjaran)) {
            $out['error'] = 'Dokumen RKJM ' . (int)$doc['tahun_awal'] . '-' . (int)$doc['tahun_akhir']
                . ' tidak mencakup tahun ajaran ' . $tahunAjaran . '.';
            return $out;
        }
        $tahun = (int)substr($tahunAjaran, 0, 4);
        $programs = prokerRkjmPrograms($pdo, $documentId, $tahun);
        if (!$programs) {
            $out['error'] = 'Dokumen RKJM belum memiliki program.';
            return $out;
        }
        $update = !empty($opts['update']);

        try {
            $ownTx = !$pdo->inTransaction();
            if ($ownTx) $pdo->beginTransaction();
            $findLinked = $pdo->prepare("SELECT id FROM tb_program_kerja_master_detail
                WHERE rkjm_program_id = ? ORDER BY id ASC LIMIT 1");
            $findByName = $pdo->prepare("SELECT id FROM tb_program_kerja_master_detail
                WHERE (rkjm_program_id IS NULL OR rkjm_program_id = 0)
                  AND LOWER(TRIM(program)) = LOWER(TRIM(?)) ORDER BY id ASC LIMIT 1");
            $updateRow = $pdo->prepare("UPDATE tb_program_kerja_master_detail SET
                rkjm_document_id=?, rkjm_program_id=?, rkjm_kode=?,
                komponen=?, program=?, kegiatan=?,
                tujuan=COALESCE(NULLIF(tujuan,''), ?), indikator=COALESCE(NULLIF(indikator,''), ?),
                target=COALESCE(NULLIF(target,''), ?), penanggung_jawab=COALESCE(NULLIF(penanggung_jawab,''), ?),
                anggaran=CASE WHEN anggaran IS NULL OR anggaran=0 THEN ? ELSE anggaran END,
                sumber_dana=COALESCE(NULLIF(sumber_dana,''), ?),
                evaluasi=COALESCE(NULLIF(evaluasi,''), ?),
                tindak_lanjut=COALESCE(NULLIF(tindak_lanjut,''), ?)
                WHERE id=?");
            $insert = $pdo->prepare("INSERT INTO tb_program_kerja_master_detail
                (komponen, program, kegiatan, tujuan, indikator, target, penanggung_jawab, anggaran, sumber_dana,
                 evaluasi, tindak_lanjut, urutan, rkjm_document_id, rkjm_program_id, rkjm_kode)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,0,?,?,?)");

            foreach ($programs as $p) {
                $pid = (int)$p['id'];
                $komponen = prokerKomponenUntukBidang($komponenList, (string)($p['bidang_nama'] ?? ''));
                $nama = trim((string)($p['nama_program'] ?? ''));
                $kegiatanList = prokerRkjmParseKegiatan($p['kegiatan_utama'] ?? '');
                $kegiatan = $kegiatanList ? implode("\n", $kegiatanList) : 'Melaksanakan program ' . $nama;
                $tujuan = trim((string)($p['tujuan'] ?? ''));
                $indikator = trim((string)($p['indikator'] ?? ''));
                $target = trim((string)($p['target_tahun'] ?? ''));
                if ($target === '') $target = trim((string)($p['target_akhir'] ?? ''));
                $pj = trim((string)($p['penanggung_jawab'] ?? ''));
                $anggaran = (float)($p['estimasi_anggaran'] ?? 0);
                $sumber = trim((string)($p['sumber_dana'] ?? ''));
                $kode = trim((string)($p['kode_program'] ?? ''));
                $mon = prokerRkjmMonitoringNilai($pdo, $pid);

                $findLinked->execute([$pid]);
                $existingId = (int)$findLinked->fetchColumn();
                if ($existingId <= 0) {
                    $findByName->execute([$nama]);
                    $existingId = (int)$findByName->fetchColumn();
                }

                if ($existingId > 0) {
                    if ($update) {
                        $updateRow->execute([$documentId, $pid, ($kode !== '' ? $kode : null),
                            $komponen, $nama, $kegiatan, $tujuan, $indikator, $target, $pj, $anggaran, $sumber,
                            $mon['evaluasi'], $mon['tindak_lanjut'], $existingId]);
                        $out['updated']++;
                    } else {
                        // minimal tautkan referensi tanpa menimpa isian manual
                        $pdo->prepare("UPDATE tb_program_kerja_master_detail
                            SET rkjm_document_id=?, rkjm_program_id=?, rkjm_kode=?,
                                evaluasi=COALESCE(NULLIF(evaluasi,''), ?),
                                tindak_lanjut=COALESCE(NULLIF(tindak_lanjut,''), ?)
                            WHERE id=? AND (rkjm_program_id IS NULL OR rkjm_program_id = 0)")
                            ->execute([$documentId, $pid, ($kode !== '' ? $kode : null),
                                $mon['evaluasi'], $mon['tindak_lanjut'], $existingId]);
                        $out['skipped']++;
                    }
                    continue;
                }

                $insert->execute([$komponen, $nama, $kegiatan, $tujuan, $indikator, $target, $pj,
                    $anggaran, $sumber, $mon['evaluasi'], $mon['tindak_lanjut'],
                    $documentId, $pid, ($kode !== '' ? $kode : null)]);
                $out['inserted']++;
            }
            if ($ownTx) $pdo->commit();
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            $out['error'] = 'Gagal sinkronisasi: ' . $e->getMessage();
        }
        return $out;
    }
}

if (!function_exists('prokerRkjmIsiEvaluasiMonitoring')) {
    /**
     * Isi evaluasi & tindak lanjut komponen yang tertaut RKJM dari monitoring RKJM.
     * Hanya baris kosong yang diisi; isian manual tidak ditimpa. Idempoten.
     *
     * @return int jumlah baris yang terisi
     */
    function prokerRkjmIsiEvaluasiMonitoring(PDO $pdo): int
    {
        $n = 0;
        try {
            $rows = $pdo->query("SELECT id, rkjm_program_id FROM tb_program_kerja_master_detail
                WHERE rkjm_program_id IS NOT NULL AND rkjm_program_id > 0
                  AND (evaluasi IS NULL OR evaluasi = '' OR tindak_lanjut IS NULL OR tindak_lanjut = '')")
                ->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) return 0;
            $upd = $pdo->prepare("UPDATE tb_program_kerja_master_detail
                SET evaluasi = CASE WHEN evaluasi IS NULL OR evaluasi = '' THEN ? ELSE evaluasi END,
                    tindak_lanjut = CASE WHEN tindak_lanjut IS NULL OR tindak_lanjut = '' THEN ? ELSE tindak_lanjut END
                WHERE id = ?");
            foreach ($rows as $r) {
                $mon = prokerRkjmMonitoringNilai($pdo, (int)$r['rkjm_program_id']);
                if ($mon['evaluasi'] === '' && $mon['tindak_lanjut'] === '') continue;
                $upd->execute([$mon['evaluasi'], $mon['tindak_lanjut'], (int)$r['id']]);
                $n++;
            }
        } catch (Throwable $e) {
            return $n;
        }
        return $n;
    }
}

if (!function_exists('prokerRkjmRepairLinks')) {
    /**
     * Lepas tautan KOMPONEN yang tidak valid (program hilang / beda dokumen).
     * @return int jumlah baris yang diperbaiki
     */
    function prokerRkjmRepairLinks(PDO $pdo, string $tahunAjaran = ''): int
    {
        $bad = prokerRkjmValidasiSemua($pdo, $tahunAjaran);
        if (!$bad) return 0;
        $ids = array_map(static fn($r) => (int)$r['id'], $bad);
        $in = implode(',', array_fill(0, count($ids), '?'));
        try {
            $st = $pdo->prepare("UPDATE tb_program_kerja_master_detail
                SET rkjm_document_id=NULL, rkjm_program_id=NULL, rkjm_kode=NULL
                WHERE id IN ($in)");
            $st->execute($ids);
            return $st->rowCount();
        } catch (Throwable $e) {
            return 0;
        }
    }
}

if (!function_exists('prokerRkjmValidasiSemua')) {
    /**
     * Deteksi KOMPONEN yang tautannya tidak konsisten (program bukan milik dokumen).
     * Master komponen bersifat lintas tahun ajaran, jadi filter tahun diabaikan.
     * @return array<int,array{id:int,program:string,rkjm_kode:?string}>
     */
    function prokerRkjmValidasiSemua(PDO $pdo, string $tahunAjaran = ''): array
    {
        $bad = [];
        try {
            $sql = "SELECT k.id, k.program, k.rkjm_kode, k.rkjm_document_id, k.rkjm_program_id
                FROM tb_program_kerja_master_detail k
                LEFT JOIN rkjm_programs p ON p.id = k.rkjm_program_id
                WHERE k.rkjm_program_id IS NOT NULL AND k.rkjm_program_id > 0
                  AND (p.id IS NULL OR p.document_id <> k.rkjm_document_id)";
            $st = $pdo->prepare($sql);
            $st->execute();
            $bad = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $bad = [];
        }
        return $bad;
    }
}
