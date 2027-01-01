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
     * @return array{inserted:int,updated:int,skipped:int,error:?string,errors:array,failed:array,total:int}
     */
    function prokerRkjmSync(PDO $pdo, int $documentId, string $tahunAjaran, array $komponenList, array $opts = []): array
    {
        // errors/failed: satu program gagal tidak menggagalkan program lain, sehingga
        // penyebab kegagalan per program bisa ditampilkan (penting di hosting yang
        // skema/enjin tabelnya berbeda dari lokal).
        $out = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'error' => null,
            'errors' => [], 'failed' => [], 'total' => 0];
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
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
            $linkOnly = $pdo->prepare("UPDATE tb_program_kerja_master_detail
                SET rkjm_document_id=?, rkjm_program_id=?, rkjm_kode=?,
                    evaluasi=COALESCE(NULLIF(evaluasi,''), ?),
                    tindak_lanjut=COALESCE(NULLIF(tindak_lanjut,''), ?)
                WHERE id=? AND (rkjm_program_id IS NULL OR rkjm_program_id = 0)");

            $out['total'] = count($programs);
            // Panjang kolom aktual (instalasi tujuan bisa punya VARCHAR lebih pendek).
            $limits = prokerRkjmColumnLimits($pdo, 'tb_program_kerja_master_detail');
            // Mulai dari urutan terbesar + 1 agar tidak bentrok dengan indeks unik
            // pada sebagian instalasi lama (lokal memakai urutan=0 untuk semua baris).
            $urutanNext = 0;
            try {
                $urutanNext = (int)$pdo->query("SELECT COALESCE(MAX(urutan),0) FROM tb_program_kerja_master_detail")->fetchColumn();
            } catch (Throwable $e) {
                $urutanNext = 0;
            }

            foreach ($programs as $p) {
                $pid = (int)$p['id'];
                $nama = trim((string)($p['nama_program'] ?? ''));
                try {
                    $komponen = prokerKomponenUntukBidang($komponenList, (string)($p['bidang_nama'] ?? ''));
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
                    $kodeVal = ($kode !== '' ? $kode : null);

                    // Jaga-jaga bila kolom di instalasi tujuan lebih pendek dari lokal.
                    $limProgram = $limits['program'] ?? null;
                    $limTarget = $limits['target'] ?? null;
                    $limPj = $limits['penanggung_jawab'] ?? null;
                    $limSumber = $limits['sumber_dana'] ?? null;
                    $limKode = $limits['rkjm_kode'] ?? null;
                    if ($limProgram) $nama = prokerRkjmClip($nama, $limProgram);
                    if ($limTarget) $target = prokerRkjmClip($target, $limTarget);
                    if ($limPj) $pj = prokerRkjmClip($pj, $limPj);
                    if ($limSumber) $sumber = prokerRkjmClip($sumber, $limSumber);
                    if ($limKode && $kodeVal !== null) $kodeVal = prokerRkjmClip($kodeVal, $limKode);

                    $findLinked->execute([$pid]);
                    $existingId = (int)$findLinked->fetchColumn();
                    if ($existingId <= 0) {
                        $findByName->execute([$nama]);
                        $existingId = (int)$findByName->fetchColumn();
                    }

                    if ($existingId > 0) {
                        if ($update) {
                            $updateRow->execute([$documentId, $pid, $kodeVal,
                                $komponen, $nama, $kegiatan, $tujuan, $indikator, $target, $pj, $anggaran, $sumber,
                                $mon['evaluasi'], $mon['tindak_lanjut'], $existingId]);
                            $out['updated']++;
                        } else {
                            // minimal tautkan referensi tanpa menimpa isian manual
                            $linkOnly->execute([$documentId, $pid, $kodeVal,
                                $mon['evaluasi'], $mon['tindak_lanjut'], $existingId]);
                            $out['skipped']++;
                        }
                        continue;
                    }

                    $insert->execute([$komponen, $nama, $kegiatan, $tujuan, $indikator, $target, $pj,
                        $anggaran, $sumber, $mon['evaluasi'], $mon['tindak_lanjut'], ++$urutanNext,
                        $documentId, $pid, $kodeVal]);
                    $out['inserted']++;
                } catch (Throwable $e) {
                    // Catat, lanjut ke program berikutnya.
                    $out['failed'][] = ['id' => $pid, 'program' => $nama, 'error' => $e->getMessage()];
                    $out['errors'][] = ($nama !== '' ? $nama : '#' . $pid) . ': ' . $e->getMessage();
                }
            }
            if ($ownTx) $pdo->commit();
        } catch (Throwable $e) {
            if ($ownTx && $pdo->inTransaction()) $pdo->rollBack();
            $out['error'] = 'Gagal sinkronisasi: ' . $e->getMessage();
        }
        if (!$out['error'] && $out['failed']) {
            $out['error'] = count($out['failed']) . ' program gagal disinkronkan. Lihat rincian di halaman Diagnostik Sinkron RKJM.';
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

if (!function_exists('prokerRkjmColumnLimits')) {
    /**
     * Panjang maksimum kolom VARCHAR pada tabel komponen (program/target/...).
     * Dipakai untuk memotong teks sebelum INSERT agar sinkron tidak gagal
     * dengan "Data too long" pada instalasi yang kolomnya lebih pendek.
     *
     * @return array<string,int>
     */
    function prokerRkjmColumnLimits(PDO $pdo, string $table = 'tb_program_kerja_master_detail'): array
    {
        static $cache = [];
        $key = $table;
        if (isset($cache[$key])) return $cache[$key];

        $out = [];
        try {
            $st = $pdo->prepare("SELECT COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CHARACTER_MAXIMUM_LENGTH IS NOT NULL");
            $st->execute([$table]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $out[(string)$r['COLUMN_NAME']] = (int)$r['CHARACTER_MAXIMUM_LENGTH'];
            }
        } catch (Throwable $e) {
            $out = [];
        }
        $cache[$key] = $out;
        return $out;
    }
}

if (!function_exists('prokerRkjmClip')) {
    /** Potong teks agar sesuai panjang kolom (0/null = tanpa batas). */
    function prokerRkjmClip(string $value, ?int $max): string
    {
        if ($max === null || $max <= 0) return $value;
        if (function_exists('mb_substr')) {
            return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
        }
        return strlen($value) > $max ? substr($value, 0, $max) : $value;
    }
}

if (!function_exists('prokerRkjmBestDocumentId')) {
    /**
     * Dokumen RKJM terbaik untuk tahun ajaran: yang mencakup tahun tersebut dan
     * memiliki program terbanyak. Mencegah sinkron "hanya 1 program" karena
     * dokumen kosong/baru ikut terpilih sebagai default.
     */
    function prokerRkjmBestDocumentId(PDO $pdo, string $tahunAjaran = ''): int
    {
        $tahun = (int)substr($tahunAjaran, 0, 4);
        try {
            $sql = "SELECT d.id, d.tahun_awal, d.tahun_akhir,
                    (SELECT COUNT(*) FROM rkjm_programs p WHERE p.document_id = d.id) AS jml
                FROM rkjm_documents d";
            $rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return prokerRkjmDefaultDocumentId($pdo, $tahunAjaran);
        }
        if (!$rows) return 0;

        $best = 0;
        $bestScore = -1;
        foreach ($rows as $d) {
            $covers = $tahun > 0 && $tahun >= (int)$d['tahun_awal'] && $tahun <= (int)$d['tahun_akhir'];
            $jml = (int)$d['jml'];
            if ($jml <= 0) continue;
            // Dokumen yang mencakup tahun ajaran selalu diutamakan.
            $score = ($covers ? 100000 : 0) + $jml;
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = (int)$d['id'];
            }
        }
        if ($best > 0) return $best;
        return prokerRkjmDefaultDocumentId($pdo, $tahunAjaran);
    }
}

if (!function_exists('prokerRkjmSyncSemuaDokumen')) {
    /**
     * Sinkronkan SEMUA dokumen RKJM yang punya program (bukan hanya dokumen
     * default). Berguna saat instalasi tujuan punya beberapa dokumen RKJM.
     *
     * @return array{inserted:int,updated:int,skipped:int,docs:array}
     */
    function prokerRkjmSyncSemuaDokumen(PDO $pdo, string $tahunAjaran, array $komponenList, array $opts = []): array
    {
        $sum = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'docs' => []];
        $docs = prokerRkjmDocuments($pdo);
        foreach ($docs as $d) {
            $did = (int)$d['id'];
            $jml = 0;
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM rkjm_programs WHERE document_id = ?");
                $st->execute([$did]);
                $jml = (int)$st->fetchColumn();
            } catch (Throwable $e) {
                $jml = 0;
            }
            if ($jml <= 0) continue;
            $r = prokerRkjmSync($pdo, $did, $tahunAjaran, $komponenList, $opts);
            $sum['inserted'] += (int)$r['inserted'];
            $sum['updated'] += (int)$r['updated'];
            $sum['skipped'] += (int)$r['skipped'];
            $sum['docs'][] = [
                'id' => $did,
                'periode' => (int)$d['tahun_awal'] . '-' . (int)$d['tahun_akhir'],
                'program' => $jml,
                'inserted' => (int)$r['inserted'],
                'updated' => (int)$r['updated'],
                'skipped' => (int)$r['skipped'],
                'error' => $r['error'],
                'errors' => $r['errors'],
            ];
        }
        return $sum;
    }
}

if (!function_exists('prokerRkjmSchemaHealth')) {
    /**
     * Periksa kesehatan skema/enjin tabel yang dipakai sinkronisasi RKJM.
     * Perbedaan skema antara lokal dan hosting adalah penyebab umum sinkron
     * berhenti di tengah (mis. tabel MyISAM -> transaksi tidak membatalkan,
     * kolom terlalu pendek -> "Data too long", indeks unik urutan -> duplikat).
     *
     * @return array{server:array,tables:array,issues:array,counts:array}
     */
    function prokerRkjmSchemaHealth(PDO $pdo): array
    {
        $out = ['server' => [], 'tables' => [], 'issues' => [], 'counts' => []];
        try {
            $out['server']['php'] = PHP_VERSION;
            $out['server']['driver'] = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $out['server']['server_version'] = (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
            $out['server']['sql_mode'] = (string)$pdo->query("SELECT @@sql_mode")->fetchColumn();
            $out['server']['database'] = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();
        } catch (Throwable $e) {
            $out['issues'][] = 'Gagal membaca informasi server: ' . $e->getMessage();
        }

        $targets = [
            'tb_program_kerja_master_detail' => ['program' => 255, 'target' => 255],
            'tb_program_kerja' => ['program' => 255, 'target' => 255],
        ];

        foreach ($targets as $table => $wanted) {
            $info = ['exists' => false, 'engine' => null, 'collation' => null, 'columns' => [], 'indexes' => [], 'rows' => 0];
            try {
                $st = $pdo->prepare("SELECT ENGINE, TABLE_COLLATION, TABLE_ROWS FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?");
                $st->execute([$table]);
                $t = $st->fetch(PDO::FETCH_ASSOC);
                if ($t) {
                    $info['exists'] = true;
                    $info['engine'] = (string)($t['ENGINE'] ?? '');
                    $info['collation'] = (string)($t['TABLE_COLLATION'] ?? '');
                    $info['rows'] = (int)($t['TABLE_ROWS'] ?? 0);
                }
            } catch (Throwable $e) {
                $out['issues'][] = "Gagal membaca status tabel $table: " . $e->getMessage();
            }

            if ($info['exists']) {
                try {
                    $st = $pdo->prepare("SELECT COLUMN_NAME, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH
                        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                        ORDER BY ORDINAL_POSITION");
                    $st->execute([$table]);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        $info['columns'][$c['COLUMN_NAME']] = [
                            'type' => $c['COLUMN_TYPE'],
                            'max_length' => $c['CHARACTER_MAXIMUM_LENGTH'] !== null ? (int)$c['CHARACTER_MAXIMUM_LENGTH'] : null,
                        ];
                    }
                } catch (Throwable $e) {
                }
                try {
                    $st = $pdo->prepare("SELECT INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME
                        FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
                        ORDER BY INDEX_NAME, SEQ_IN_INDEX");
                    $st->execute([$table]);
                    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $ix) {
                        $nm = (string)$ix['INDEX_NAME'];
                        if (!isset($info['indexes'][$nm])) {
                            $info['indexes'][$nm] = ['unique' => (int)$ix['NON_UNIQUE'] === 0, 'columns' => []];
                        }
                        $info['indexes'][$nm]['columns'][] = (string)$ix['COLUMN_NAME'];
                    }
                } catch (Throwable $e) {
                }

                if (strcasecmp($info['engine'], 'InnoDB') !== 0) {
                    $out['issues'][] = "$table memakai engine {$info['engine']} (bukan InnoDB): rollback tidak bekerja, "
                        . 'sehingga sinkron bisa tersimpan sebagian lalu berhenti. Perbaiki dengan tombol "Perbaiki Skema".';
                }
                foreach (['rkjm_document_id', 'rkjm_program_id', 'rkjm_kode'] as $col) {
                    if (!isset($info['columns'][$col])) {
                        $out['issues'][] = "$table belum punya kolom $col.";
                    }
                }
                foreach ($wanted as $col => $min) {
                    $max = $info['columns'][$col]['max_length'] ?? null;
                    if ($max !== null && $max > 0 && $max < $min) {
                        $out['issues'][] = "$table.$col hanya VARCHAR($max); teks program yang lebih panjang bisa gagal disimpan (\"Data too long\").";
                    }
                }
                foreach ($info['indexes'] as $nm => $ix) {
                    if ($ix['unique'] && count($ix['columns']) === 1 && $ix['columns'][0] === 'urutan') {
                        $out['issues'][] = "$table punya indeks UNIK pada kolom urutan ($nm). Banyak baris berurutan sama akan ditolak.";
                    }
                }
            } else {
                $out['issues'][] = "Tabel $table tidak ditemukan.";
            }
            $out['tables'][$table] = $info;
        }

        try {
            $out['counts']['master_total'] = (int)$pdo->query("SELECT COUNT(*) FROM tb_program_kerja_master_detail")->fetchColumn();
            $out['counts']['master_linked'] = (int)$pdo->query("SELECT COUNT(*) FROM tb_program_kerja_master_detail
                WHERE rkjm_program_id IS NOT NULL AND rkjm_program_id > 0")->fetchColumn();
            $out['counts']['rkjm_documents'] = (int)$pdo->query("SELECT COUNT(*) FROM rkjm_documents")->fetchColumn();
            $out['counts']['rkjm_programs'] = (int)$pdo->query("SELECT COUNT(*) FROM rkjm_programs")->fetchColumn();
        } catch (Throwable $e) {
        }

        return $out;
    }
}

if (!function_exists('prokerRkjmSchemaFix')) {
    /**
     * Perbaiki masalah skema yang umum: kolom hilang, engine bukan InnoDB,
     * kolom terlalu pendek, indeks unik pada urutan.
     *
     * @return array<int,string> daftar tindakan/perubahan
     */
    function prokerRkjmSchemaFix(PDO $pdo): array
    {
        $done = [];
        prokerRkjmEnsureSchema($pdo);
        $done[] = 'Kolom keterkaitan RKJM dipastikan ada (prokerRkjmEnsureSchema).';

        foreach (['tb_program_kerja_master_detail', 'tb_program_kerja'] as $table) {
            $health = prokerRkjmSchemaHealth($pdo);
            $info = $health['tables'][$table] ?? null;
            if (!$info || empty($info['exists'])) continue;

            if (strcasecmp((string)$info['engine'], 'InnoDB') !== 0) {
                try {
                    $pdo->exec("ALTER TABLE `$table` ENGINE=InnoDB");
                    $done[] = "$table diubah ke engine InnoDB.";
                } catch (Throwable $e) {
                    $done[] = "GAGAL ubah engine $table: " . $e->getMessage();
                }
            }

            $progMax = $info['columns']['program']['max_length'] ?? null;
            if ($progMax !== null && $progMax > 0 && $progMax < 255) {
                try {
                    $pdo->exec("ALTER TABLE `$table` MODIFY program VARCHAR(255) NOT NULL");
                    $done[] = "$table.program diperlebar ke VARCHAR(255).";
                } catch (Throwable $e) {
                    $done[] = "GAGAL melebarkan $table.program: " . $e->getMessage();
                }
            }

            $targetMax = $info['columns']['target']['max_length'] ?? null;
            if ($targetMax !== null && $targetMax > 0 && $targetMax < 255) {
                try {
                    $pdo->exec("ALTER TABLE `$table` MODIFY target VARCHAR(255) NULL");
                    $done[] = "$table.target diperlebar ke VARCHAR(255).";
                } catch (Throwable $e) {
                    $done[] = "GAGAL melebarkan $table.target: " . $e->getMessage();
                }
            }

            foreach ($info['indexes'] as $nm => $ix) {
                if ($ix['unique'] && count($ix['columns']) === 1 && $ix['columns'][0] === 'urutan') {
                    try {
                        $pdo->exec("ALTER TABLE `$table` DROP INDEX `$nm`");
                        $done[] = "$table: indeks unik $nm pada urutan dihapus.";
                    } catch (Throwable $e) {
                        $done[] = "GAGAL menghapus indeks $nm di $table: " . $e->getMessage();
                    }
                }
            }
        }

        return $done;
    }
}
