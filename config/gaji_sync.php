<?php
/**
 * Sinkronisasi data guru SIMAD (tb_guru) dengan modul gaji (tabel `guru`).
 *
 * Modul gaji menyimpan daftar tenaga pendidik pada tabel `guru`.
 * Supaya data gaji guru/wali di akun SIMAD selalu sama dengan modul gaji,
 * setiap guru di tb_guru harus punya baris yang tertaut lewat `simad_id_guru`.
 *
 * Fungsi ini aman dipanggil berkali-kali (idempoten) dan tidak menghapus data gaji.
 */

if (!function_exists('gaji_normalisasi_nama')) {
    function gaji_normalisasi_nama($nama): string
    {
        $nama = strtolower(trim((string)$nama));
        $nama = preg_replace('/[^a-z0-9]+/', ' ', $nama);
        return trim((string)$nama);
    }
}

if (!function_exists('gaji_jenis_kelamin_modul')) {
    /**
     * tb_guru menyimpan 'Laki-laki'/'Perempuan', modul gaji memakai 'L'/'P'.
     */
    function gaji_jenis_kelamin_modul($jk): string
    {
        $jk = strtolower(trim((string)$jk));
        if ($jk === 'l' || strpos($jk, 'laki') === 0 || $jk === 'pria' || $jk === 'male' || $jk === 'cowok') {
            return 'L';
        }
        if ($jk === 'p' || strpos($jk, 'perem') === 0 || $jk === 'wanita' || $jk === 'female' || $jk === 'cewek') {
            return 'P';
        }
        return '';
    }
}

if (!function_exists('gaji_modul_guru_taut')) {
    /**
     * Pasang tautan simad_id_guru pada baris modul gaji yang sudah ada.
     */
    function gaji_modul_guru_taut(PDO $pdo, int $id_modul, int $id_guru): bool
    {
        if ($id_modul <= 0 || $id_guru <= 0) {
            return false;
        }
        try {
            $st = $pdo->prepare("UPDATE `guru` SET simad_id_guru = ? WHERE id = ?
                AND (simad_id_guru IS NULL OR simad_id_guru = 0
                     OR simad_id_guru NOT IN (SELECT id_guru FROM tb_guru))");
            $st->execute([$id_guru, $id_modul]);
            return $st->rowCount() > 0;
        } catch (Throwable $e) {
            return false;
        }
    }
}

if (!function_exists('gaji_modul_guru_buat')) {
    /**
     * Buat baris baru pada tabel `guru` (modul gaji) untuk guru SIMAD.
     */
    function gaji_modul_guru_buat(PDO $pdo, array $teacher): ?array
    {
        $id_guru = (int)($teacher['id_guru'] ?? 0);
        if ($id_guru <= 0) {
            return null;
        }

        $nama = trim((string)($teacher['nama_guru'] ?? ''));
        if ($nama === '') {
            return null;
        }

        $nuptk = trim((string)($teacher['nuptk'] ?? ''));
        $tgl_lahir = trim((string)($teacher['tanggal_lahir'] ?? ''));
        if ($tgl_lahir === '' || $tgl_lahir === '0000-00-00') {
            $tgl_lahir = null;
        }
        $tmt = trim((string)($teacher['tmt'] ?? ''));
        $tmt_tahun = ($tmt !== '' && $tmt !== '0000-00-00') ? (int)substr($tmt, 0, 4) : null;

        try {
            $sql = "INSERT INTO `guru`
                (simad_id_guru, nuptk, nama_lengkap, jenis_kelamin, tmt, tempat_lahir, tanggal_lahir, jabatan, status_pegawai, jumlah_jam_mengajar, foto)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $st = $pdo->prepare($sql);
            $st->execute([
                $id_guru,
                $nuptk !== '' ? $nuptk : null,
                $nama,
                gaji_jenis_kelamin_modul($teacher['jenis_kelamin'] ?? ''),
                $tmt_tahun,
                trim((string)($teacher['tempat_lahir'] ?? '')) !== '' ? trim((string)$teacher['tempat_lahir']) : null,
                $tgl_lahir,
                trim((string)($teacher['jabatan'] ?? '')) !== '' ? trim((string)$teacher['jabatan']) : null,
                'Honorer',
                0,
                'default.jpg',
            ]);

            $id_modul = (int)$pdo->lastInsertId();
            if ($id_modul <= 0) {
                return null;
            }
        } catch (Throwable $e) {
            return null;
        }

        $st = $pdo->prepare("SELECT * FROM `guru` WHERE id = ? LIMIT 1");
        $st->execute([$id_modul]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

if (!function_exists('gaji_modul_guru_resolve')) {
    /**
     * Ambil baris modul gaji milik guru SIMAD.
     * Urutan: simad_id_guru -> nuptk -> nama. Bila baris ditemukan tanpa tautan,
     * tautan dipasang otomatis. Bila belum ada, baris baru dibuat.
     */
    function gaji_modul_guru_resolve(PDO $pdo, array $teacher): ?array
    {
        $id_guru = (int)($teacher['id_guru'] ?? 0);
        if ($id_guru <= 0) {
            return null;
        }

        $nuptk = trim((string)($teacher['nuptk'] ?? ''));
        $nama = trim((string)($teacher['nama_guru'] ?? ''));

        // 1) Sudah tertaut lewat simad_id_guru
        try {
            $st = $pdo->prepare("SELECT * FROM `guru` WHERE simad_id_guru = ? LIMIT 1");
            $st->execute([$id_guru]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return $row;
            }
        } catch (Throwable $e) {
            return null;
        }

        // 2) Cocokkan NUPTK
        if ($nuptk !== '') {
            try {
                $st = $pdo->prepare("SELECT * FROM `guru` WHERE nuptk = ? LIMIT 1");
                $st->execute([$nuptk]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    gaji_modul_guru_taut($pdo, (int)$row['id'], $id_guru);
                    $row['simad_id_guru'] = $id_guru;
                    return $row;
                }
            } catch (Throwable $e) {
                // lanjut ke pencocokan nama
            }
        }

        // 3) Cocokkan nama (persis, lalu normalisasi)
        if ($nama !== '') {
            try {
                $st = $pdo->prepare("SELECT * FROM `guru` WHERE nama_lengkap = ? LIMIT 1");
                $st->execute([$nama]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    gaji_modul_guru_taut($pdo, (int)$row['id'], $id_guru);
                    $row['simad_id_guru'] = $id_guru;
                    return $row;
                }
            } catch (Throwable $e) {
                // lanjut
            }

            try {
                $rows = $pdo->query("SELECT id, nama_lengkap FROM `guru`")->fetchAll(PDO::FETCH_ASSOC);
                $target = gaji_normalisasi_nama($nama);
                if ($target !== '') {
                    foreach ($rows as $r) {
                        if (gaji_normalisasi_nama($r['nama_lengkap'] ?? '') === $target) {
                            gaji_modul_guru_taut($pdo, (int)$r['id'], $id_guru);
                            $st = $pdo->prepare("SELECT * FROM `guru` WHERE id = ? LIMIT 1");
                            $st->execute([(int)$r['id']]);
                            $row = $st->fetch(PDO::FETCH_ASSOC);
                            if ($row) {
                                $row['simad_id_guru'] = $id_guru;
                                return $row;
                            }
                        }
                    }
                }
            } catch (Throwable $e) {
                // lanjut membuat baris baru
            }
        }

        // 4) Belum ada di modul gaji -> buat otomatis
        return gaji_modul_guru_buat($pdo, $teacher);
    }
}

if (!function_exists('gaji_ambil_gaji_pokok')) {
    /**
     * Gaji pokok bulanan guru dari tabel gaji_pokok modul gaji.
     * Urutan: baris berjalan (periode kosong) -> baris periode target -> baris periode terakhir.
     * Riwayat per-periode tidak pernah ditimpa.
     */
    function gaji_ambil_gaji_pokok(PDO $pdo, int $guru_id, string $periode = ''): float
    {
        if ($guru_id <= 0) {
            return 0.0;
        }

        try {
            $st = $pdo->prepare("SELECT jumlah FROM gaji_pokok WHERE guru_id = ? AND (periode = '' OR periode IS NULL) ORDER BY id DESC LIMIT 1");
            $st->execute([$guru_id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return (float)($row['jumlah'] ?? 0);
            }

            if ($periode !== '') {
                $st = $pdo->prepare("SELECT jumlah FROM gaji_pokok WHERE guru_id = ? AND periode = ? ORDER BY id DESC LIMIT 1");
                $st->execute([$guru_id, $periode]);
                $row = $st->fetch(PDO::FETCH_ASSOC);
                if ($row) {
                    return (float)($row['jumlah'] ?? 0);
                }
            }

            $st = $pdo->prepare("SELECT jumlah FROM gaji_pokok WHERE guru_id = ? ORDER BY periode DESC, id DESC LIMIT 1");
            $st->execute([$guru_id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                return (float)($row['jumlah'] ?? 0);
            }
        } catch (Throwable $e) {
            return 0.0;
        }

        return 0.0;
    }
}

if (!function_exists('gaji_nama_inti')) {
    /**
     * Nama inti guru tanpa gelar/honorifik, untuk mencocokkan baris lama
     * modul gaji yang namanya masih memakai gelar berbeda dengan tb_guru.
     */
    function gaji_nama_inti($nama): string
    {
        $nama = str_replace(["\xC2\xA0"], ' ', trim((string)$nama));
        if ($nama === '') {
            return '';
        }
        // Buang honorifik di depan (H., Hj., Drs., Dra., Dr., Prof., Ust.).
        do {
            $sebelum = $nama;
            $nama = preg_replace('/^\s*(?:h|hj|drs|dra|dr|prof|ust|ustadz|ustadzah)\.?\s+/iu', '', $nama);
        } while ($nama !== $sebelum);
        // Gelar akademik umumnya ditulis setelah koma atau di dalam tanda kurung.
        $bagian = preg_split('/[,()]/u', (string)$nama);
        $nama = trim((string)($bagian[0] ?? $nama));
        // Sisa gelar yang menempel tanpa koma, mis. "S.Pd.I", "A.Ma.", "M.Pd".
        $nama = preg_replace('/\b[SMAD]\.?\s?[A-Z][A-Za-z]{0,10}(?:\.[A-Z]{1,3})*\.\b/u', ' ', (string)$nama);
        return gaji_normalisasi_nama($nama);
    }
}

if (!function_exists('gaji_tabel_anak_guru')) {
    /**
     * Tabel yang menyimpan data per guru. `key` = kolom penentu duplikat saat
     * dua baris guru digabung, `jumlah` = kolom nominal pembanding.
     */
    function gaji_tabel_anak_guru(): array
    {
        return [
            'gaji_pokok' => ['id' => 'id', 'key' => ['periode'], 'jumlah' => 'jumlah'],
            'tunjangan_detail' => ['id' => 'id', 'key' => ['tunjangan_id', 'periode'], 'jumlah' => 'jumlah'],
            'potongan_detail' => ['id' => 'id', 'key' => ['potongan_id', 'periode'], 'jumlah' => 'jumlah'],
            'insentif_detail' => ['id' => 'id', 'key' => ['insentif_id', 'periode'], 'jumlah' => 'jumlah'],
            'legger_gaji' => ['id' => 'id', 'key' => ['periode'], 'jumlah' => 'gaji_bersih'],
        ];
    }
}

if (!function_exists('gaji_pindahkan_data_guru')) {
    /**
     * Pindahkan seluruh data anak dari baris guru $from ke $to.
     * Bila data dengan periode/jenis yang sama sudah ada di $to, simpan nominal
     * terbesar (hindari kehilangan angka) lalu hapus duplikatnya.
     *
     * @return array{dipindah:int,digabung:int}
     */
    function gaji_pindahkan_data_guru(PDO $pdo, int $from, int $to): array
    {
        $stat = ['dipindah' => 0, 'digabung' => 0];
        if ($from <= 0 || $to <= 0 || $from === $to) {
            return $stat;
        }
        foreach (gaji_tabel_anak_guru() as $table => $meta) {
            try {
                $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetchColumn();
                if (!$exists) {
                    continue;
                }
                $idCol = (string)($meta['id'] ?? 'id');
                $st = $pdo->prepare("SELECT * FROM `{$table}` WHERE guru_id = ?");
                $st->execute([$from]);
                $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $rowId = (int)($row[$idCol] ?? 0);
                    if ($rowId <= 0) {
                        continue;
                    }
                    $keyCols = $meta['key'] ?? null;
                    $amountCol = $meta['jumlah'] ?? null;
                    if (!is_array($keyCols) || !$keyCols) {
                        $up = $pdo->prepare("UPDATE `{$table}` SET guru_id = ? WHERE `{$idCol}` = ?");
                        $up->execute([$to, $rowId]);
                        if ($up->rowCount() > 0) {
                            $stat['dipindah']++;
                        }
                        continue;
                    }
                    $where = [];
                    $params = [$to];
                    foreach ($keyCols as $kc) {
                        $where[] = "`{$kc}` <=> ?";
                        $params[] = $row[$kc] ?? null;
                    }
                    $cek = $pdo->prepare("SELECT `{$idCol}`" . ($amountCol ? ", `{$amountCol}` AS nominal" : "") . " FROM `{$table}` WHERE guru_id = ? AND " . implode(' AND ', $where) . " LIMIT 1");
                    $cek->execute($params);
                    $target = $cek->fetch(PDO::FETCH_ASSOC);
                    if (!$target) {
                        $up = $pdo->prepare("UPDATE `{$table}` SET guru_id = ? WHERE `{$idCol}` = ?");
                        $up->execute([$to, $rowId]);
                        if ($up->rowCount() > 0) {
                            $stat['dipindah']++;
                        }
                        continue;
                    }
                    // Duplikat: pertahankan nominal terbesar, lalu buang baris lama.
                    if ($amountCol) {
                        $nominalTarget = (float)($target['nominal'] ?? 0);
                        $nominalFrom = (float)($row[$amountCol] ?? 0);
                        if (abs($nominalFrom) > abs($nominalTarget)) {
                            $up = $pdo->prepare("UPDATE `{$table}` SET `{$amountCol}` = ? WHERE `{$idCol}` = ?");
                            $up->execute([$row[$amountCol], (int)$target[$idCol]]);
                        }
                    }
                    $del = $pdo->prepare("DELETE FROM `{$table}` WHERE `{$idCol}` = ?");
                    $del->execute([$rowId]);
                    $stat['digabung']++;
                }
            } catch (Throwable $e) {
                // Lewati tabel yang skemanya berbeda; jangan gagalkan seluruh sync.
                continue;
            }
        }
        return $stat;
    }
}

if (!function_exists('gaji_sync_guru_rekonsiliasi')) {
    /**
     * Rapikan tabel `guru` modul gaji agar konsisten dengan tb_guru:
     * 1. Gabungkan baris duplikat (tautan SIMAD / NUPTK / nama inti tanpa gelar)
     *    beserta seluruh data gajinya.
     * 2. Hapus baris yatim (guru sudah tidak ada di tb_guru) yang tidak punya
     *    nilai gaji sama sekali. Riwayat bernilai tetap disimpan dan otomatis
     *    tidak tampil karena daftar gaji hanya membaca guru yang ada di tb_guru.
     * 3. Hapus duplikat gaji_pokok untuk guru+periode yang sama.
     *
     * @return array{digabung:int,dipindah:int,nonaktif:int,dihapus:int,duplikat_gaji:int}
     */
    function gaji_sync_guru_rekonsiliasi(PDO $pdo): array
    {
        $stat = ['digabung' => 0, 'dipindah' => 0, 'nonaktif' => 0, 'dihapus' => 0, 'duplikat_gaji' => 0];

        try {
            $masterIds = $pdo->query("SELECT id_guru FROM tb_guru")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        } catch (Throwable $e) {
            return $stat;
        }
        $master = [];
        foreach ($masterIds as $mid) {
            $master[(int)$mid] = true;
        }

        try {
            $rows = $pdo->query("SELECT id, simad_id_guru, nuptk, nama_lengkap FROM `guru` ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            return $stat;
        }
        if (!$rows) {
            return $stat;
        }

        // Kelompokkan baris yang jelas milik orang yang sama.
        $rowMap = [];
        foreach ($rows as $r) {
            $rowMap[(int)$r['id']] = $r;
        }
        $groups = [];      // key => [id,...]
        $rowKey = [];      // id  => key
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $sid = (int)($r['simad_id_guru'] ?? 0);
            $nuptk = trim((string)($r['nuptk'] ?? ''));
            if ($sid > 0) {
                $key = 'simad:' . $sid;
            } elseif ($nuptk !== '' && $nuptk !== '-') {
                $key = 'nuptk:' . $nuptk;
            } else {
                $namaInti = gaji_nama_inti($r['nama_lengkap'] ?? '');
                $key = 'nama:' . ($namaInti !== '' ? $namaInti : 'id-' . $id);
            }
            $groups[$key][] = $id;
            $rowKey[$id] = $key;
        }

        // Gabungkan baris lama tanpa tautan ke baris yang sudah tertaut SIMAD
        // bila nama intinya sama dan hanya ada satu kandidat (cegah salah gabung).
        $linkedByNama = [];
        foreach ($rows as $r) {
            $sid = (int)($r['simad_id_guru'] ?? 0);
            if ($sid <= 0 || !isset($master[$sid])) {
                continue;
            }
            $namaInti = gaji_nama_inti($r['nama_lengkap'] ?? '');
            if ($namaInti !== '') {
                $linkedByNama[$namaInti]['simad:' . $sid] = true;
            }
        }
        foreach ($groups as $key => $ids) {
            $isNamaGroup = strpos($key, 'nama:') === 0;
            $isOrphanGroup = false;
            if (!$isNamaGroup && strpos($key, 'simad:') === 0) {
                // Tautan SIMAD yang gurunya sudah dihapus = kandidat baris lama.
                $sid = (int)substr($key, 6);
                $isOrphanGroup = ($sid > 0 && !isset($master[$sid]));
            }
            if (!$isNamaGroup && !$isOrphanGroup) {
                continue;
            }
            $namaInti = '';
            foreach ($ids as $id) {
                $namaInti = gaji_nama_inti($rowMap[(int)$id]['nama_lengkap'] ?? '');
                if ($namaInti !== '') {
                    break;
                }
            }
            if ($namaInti === '' || empty($linkedByNama[$namaInti]) || count($linkedByNama[$namaInti]) !== 1) {
                continue;
            }
            $targetKey = array_key_first($linkedByNama[$namaInti]);
            if ($targetKey === $key || !isset($groups[$targetKey])) {
                continue;
            }
            $groups[$targetKey] = array_values(array_merge($groups[$targetKey], $ids));
            foreach ($ids as $id) {
                $rowKey[$id] = $targetKey;
            }
            unset($groups[$key]);
        }

        // Gabungkan kelompok yang punya NUPTK sama dengan kelompok SIMAD.
        $nuptkToKey = [];
        foreach ($groups as $key => $ids) {
            foreach ($ids as $id) {
                $nuptk = '';
                foreach ($rows as $r) {
                    if ((int)$r['id'] === $id) {
                        $nuptk = trim((string)($r['nuptk'] ?? ''));
                        break;
                    }
                }
                if ($nuptk === '' || $nuptk === '-') {
                    continue;
                }
                if (isset($nuptkToKey[$nuptk]) && $nuptkToKey[$nuptk] !== $key) {
                    $other = $nuptkToKey[$nuptk];
                    if (isset($groups[$other]) && isset($groups[$key])) {
                        $groups[$other] = array_values(array_merge($groups[$other], $groups[$key]));
                        foreach ($groups[$key] as $id) {
                            $rowKey[$id] = $other;
                        }
                        unset($groups[$key]);
                        $key = $other;
                    }
                } else {
                    $nuptkToKey[$nuptk] = $key;
                }
            }
        }

        // Eksekusi penggabungan: penjaga = baris yang tertaut SIMAD aktif, lalu id terkecil.
        foreach ($groups as $key => $ids) {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            if (count($ids) < 2) {
                continue;
            }
            $keeper = 0;
            foreach ($ids as $id) {
                $sid = (int)($rowMap[$id]['simad_id_guru'] ?? 0);
                if ($sid > 0 && isset($master[$sid])) {
                    $keeper = $id;
                    break;
                }
            }
            if ($keeper <= 0) {
                sort($ids);
                $keeper = $ids[0];
            }
            foreach ($ids as $id) {
                if ($id === $keeper) {
                    continue;
                }
                $moved = gaji_pindahkan_data_guru($pdo, $id, $keeper);
                $stat['dipindah'] += $moved['dipindah'];
                try {
                    $pdo->prepare("DELETE FROM `guru` WHERE id = ?")->execute([$id]);
                    $stat['digabung']++;
                } catch (Throwable $e) {
                    continue;
                }
            }
        }

        // Bersihkan baris yatim (guru sudah tidak ada di tb_guru) yang tidak
        // menyimpan nilai gaji sama sekali (sisa guru uji coba/duplikat lama).
        // Baris yatim yang masih punya nominal dipertahankan sebagai riwayat,
        // tetapi otomatis tidak tampil karena daftar gaji hanya membaca guru
        // yang punya pasangan di tb_guru.
        try {
            $orphans = $pdo->query("SELECT id FROM `guru`
                WHERE simad_id_guru IS NULL OR simad_id_guru = 0
                   OR simad_id_guru NOT IN (SELECT id_guru FROM tb_guru)")->fetchAll(PDO::FETCH_COLUMN) ?: [];
            $nominalTables = [
                'gaji_pokok' => 'jumlah',
                'tunjangan_detail' => 'jumlah',
                'potongan_detail' => 'jumlah',
                'insentif_detail' => 'jumlah',
                'legger_gaji' => 'gaji_bersih',
            ];
            foreach ($orphans as $gid) {
                $gid = (int)$gid;
                if ($gid <= 0) {
                    continue;
                }
                $total = 0.0;
                foreach ($nominalTables as $tbl => $col) {
                    try {
                        $st = $pdo->prepare("SELECT COALESCE(SUM(ABS(`{$col}`)), 0) FROM `{$tbl}` WHERE guru_id = ?");
                        $st->execute([$gid]);
                        $total += (float)$st->fetchColumn();
                    } catch (Throwable $e) {
                        $total += 1.0; // tabel tidak dikenal: jangan hapus
                    }
                }
                if ($total > 0.00001) {
                    $stat['nonaktif']++;
                    continue;
                }
                foreach (array_keys($nominalTables) as $tbl) {
                    try {
                        $pdo->prepare("DELETE FROM `{$tbl}` WHERE guru_id = ?")->execute([$gid]);
                    } catch (Throwable $e) {
                        // abaikan
                    }
                }
                try {
                    $pdo->prepare("DELETE FROM `guru` WHERE id = ?")->execute([$gid]);
                    $stat['dihapus']++;
                } catch (Throwable $e) {
                    // abaikan
                }
            }
        } catch (Throwable $e) {
            // abaikan
        }

        // Bersihkan gaji pokok ganda untuk guru+periode yang sama.
        try {
            $dups = $pdo->query("SELECT guru_id, periode, COUNT(*) AS n FROM gaji_pokok GROUP BY guru_id, periode HAVING n > 1")->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($dups as $d) {
                $st = $pdo->prepare("SELECT id, jumlah FROM gaji_pokok WHERE guru_id = ? AND periode <=> ? ORDER BY ABS(jumlah) DESC, id DESC");
                $st->execute([(int)$d['guru_id'], $d['periode']]);
                $list = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
                $keep = array_shift($list);
                if (!$keep) {
                    continue;
                }
                $del = $pdo->prepare("DELETE FROM gaji_pokok WHERE id = ?");
                foreach ($list as $x) {
                    $del->execute([(int)$x['id']]);
                    $stat['duplikat_gaji']++;
                }
            }
        } catch (Throwable $e) {
            // abaikan
        }

        return $stat;
    }
}

if (!function_exists('gaji_sync_guru_modul')) {
    /**
     * Sinkronkan seluruh data guru SIMAD ke tabel `guru` modul gaji.
     * - Rekonsiliasi baris lama/duplikat dan status aktif terhadap tb_guru.
     * - Menaut guru yang belum tertaut (berdasarkan NUPTK / nama).
     * - Membuat baris baru untuk guru yang belum ada di modul gaji.
     * - Menyesuaikan nama/NUPTK/jenis kelamin bila berubah di SIMAD.
     * Data gaji (gaji pokok, tunjangan, potongan, legger) tidak disentuh,
     * kecuali penggabungan duplikat dan perhitungan ulang gaji pokok berjalan.
     *
     * @return array{dibuat:int, ditaut:int, diperbarui:int}
     */
    function gaji_sync_guru_modul(PDO $pdo): array
    {
        $stat = ['dibuat' => 0, 'ditaut' => 0, 'diperbarui' => 0];

        // Satukan dulu baris duplikat & baris guru yang sudah dihapus dari
        // tb_guru, supaya daftar gaji tidak menampilkan guru hantu.
        try {
            gaji_sync_guru_rekonsiliasi($pdo);
        } catch (Throwable $e) {
            // rekonsiliasi tidak boleh menggagalkan sinkronisasi identitas
        }

        try {
            $teachers = $pdo->query("SELECT id_guru, nama_guru, nuptk, jenis_kelamin, tempat_lahir, tanggal_lahir, tmt, jabatan FROM tb_guru ORDER BY id_guru ASC")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            return $stat;
        }

        // Jumlah jam mengajar dari jadwal reguler (dihitung sekali per sinkronisasi)
        $jamMap = function_exists('getJumlahJamMengajarMap') ? getJumlahJamMengajarMap($pdo) : [];

        // Honor per jam untuk menghitung ulang gaji pokok berjalan
        $honorPerJam = 0.0;
        try {
            $s = $pdo->query("SELECT honor_per_jam FROM settings LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $honorPerJam = (float)($s['honor_per_jam'] ?? 0);
        } catch (Throwable $e) {
            $honorPerJam = 0.0;
        }

        foreach ($teachers as $teacher) {
            $id_guru = (int)($teacher['id_guru'] ?? 0);
            if ($id_guru <= 0) {
                continue;
            }

            $sebelum = null;
            try {
                $st = $pdo->prepare("SELECT * FROM `guru` WHERE simad_id_guru = ? LIMIT 1");
                $st->execute([$id_guru]);
                $sebelum = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            } catch (Throwable $e) {
                continue;
            }

            $row = $sebelum ?: gaji_modul_guru_resolve($pdo, $teacher);
            if (!$row) {
                continue;
            }

            if (!$sebelum) {
                $stat['dibuat']++;
            }

            // Pastikan baris modul gaji tertaut ke id guru SIMAD yang benar
            // (mis. guru pernah terhapus lalu ditambahkan lagi dengan nama lain).
            if ((int)($row['simad_id_guru'] ?? 0) !== $id_guru) {
                try {
                    $up = $pdo->prepare("UPDATE `guru` SET simad_id_guru = ? WHERE id = ?");
                    $up->execute([$id_guru, (int)$row['id']]);
                    $row['simad_id_guru'] = $id_guru;
                } catch (Throwable $e) {
                    // bentrok tautan: biarkan rekonsiliasi berikutnya merapikan
                }
            }

            // Segarkan identitas dasar bila berubah di SIMAD
            $nama = trim((string)($teacher['nama_guru'] ?? ''));
            $nuptk = trim((string)($teacher['nuptk'] ?? ''));
            $jk = gaji_jenis_kelamin_modul($teacher['jenis_kelamin'] ?? '');

            $set = [];
            $params = [];
            if ($nama !== '' && $nama !== trim((string)($row['nama_lengkap'] ?? ''))) {
                $set[] = 'nama_lengkap = ?';
                $params[] = $nama;
            }
            if ($nuptk !== '' && $nuptk !== trim((string)($row['nuptk'] ?? ''))) {
                $set[] = 'nuptk = ?';
                $params[] = $nuptk;
            }
            if ($jk !== '' && $jk !== trim((string)($row['jenis_kelamin'] ?? ''))) {
                $set[] = 'jenis_kelamin = ?';
                $params[] = $jk;
            }

            // Sinkronkan jumlah jam mengajar dari jadwal reguler SIMAD
            $jamTarget = (int)($jamMap[$id_guru] ?? 0);
            $jamSekarang = (int)($row['jumlah_jam_mengajar'] ?? 0);
            if ($jamTarget !== $jamSekarang) {
                $set[] = 'jumlah_jam_mengajar = ?';
                $params[] = $jamTarget;
            }

            if ($set) {
                $params[] = (int)$row['id'];
                try {
                    $st = $pdo->prepare("UPDATE `guru` SET " . implode(', ', $set) . " WHERE id = ?");
                    $st->execute($params);
                    if ($st->rowCount() > 0) {
                        $stat['diperbarui']++;
                    }
                } catch (Throwable $e) {
                    // abaikan
                }
            }

            // Hitung ulang gaji pokok berjalan (jumlah jam x honor per jam)
            if ($honorPerJam > 0 && $jamTarget > 0) {
                try {
                    $st = $pdo->prepare("SELECT id, jumlah FROM gaji_pokok WHERE guru_id = ? AND (periode = '' OR periode IS NULL) ORDER BY id DESC LIMIT 1");
                    $st->execute([(int)$row['id']]);
                    $gp = $st->fetch(PDO::FETCH_ASSOC);
                    if ($gp) {
                        $target = $jamTarget * $honorPerJam;
                        if (abs((float)($gp['jumlah'] ?? 0) - $target) > 0.01) {
                            $up = $pdo->prepare("UPDATE gaji_pokok SET jumlah = ? WHERE id = ?");
                            $up->execute([$target, (int)$gp['id']]);
                        }
                    }
                } catch (Throwable $e) {
                    // abaikan
                }
            }
        }

        return $stat;
    }
}
