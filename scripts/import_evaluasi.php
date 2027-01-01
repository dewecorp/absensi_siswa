<?php
/**
 * Impor isian Evaluasi & Tindak Lanjut Program Kerja (CLI).
 *
 * Dijalankan di instalasi TUJUAN (mis. hosting) setelah file JSON hasil
 * scripts/export_evaluasi.php diunggah.
 *
 * Contoh:
 *   php scripts/import_evaluasi.php --file=backups/evaluasi_tindak_lanjut_20270101_120000.json
 *   php scripts/import_evaluasi.php --file=... --dry-run
 *   php scripts/import_evaluasi.php --file=... --mode=overwrite
 *
 * Mode:
 *   empty (default) : hanya mengisi kolom yang masih kosong. Isian manual di
 *                     instalasi tujuan tidak ditimpa. Idempoten.
 *   overwrite       : menimpa kolom dengan nilai dari file (jika nilai ada).
 *
 * Pencocokan:
 *   1. Kunci tautan RKJM: rkjm_document_id + rkjm_program_id (+ tahun_ajaran
 *      untuk tb_program_kerja).
 *   2. Cadangan: komponen + nama program.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/database.php';

$file = '';
$mode = 'empty';
$dryRun = false;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--file=')) {
        $file = trim(substr($arg, 7));
    } elseif (str_starts_with($arg, '--mode=')) {
        $mode = strtolower(trim(substr($arg, 7)));
    } elseif ($arg === '--dry-run') {
        $dryRun = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Penggunaan: php scripts/import_evaluasi.php --file=path.json [--mode=empty|overwrite] [--dry-run]\n";
        exit(0);
    }
}

if (!in_array($mode, ['empty', 'overwrite'], true)) {
    fwrite(STDERR, "Mode tidak dikenal: $mode\n");
    exit(1);
}

if ($file === '') {
    $found = glob(dirname(__DIR__) . '/backups/evaluasi_tindak_lanjut_*.json') ?: [];
    if (!$found) {
        fwrite(STDERR, "Tidak ada file --file dan tidak ada backups/evaluasi_tindak_lanjut_*.json\n");
        exit(1);
    }
    rsort($found);
    $file = $found[0];
}

if (!is_file($file)) {
    fwrite(STDERR, "File tidak ditemukan: $file\n");
    exit(1);
}

$raw = file_get_contents($file);
$data = json_decode((string)$raw, true);
if (!is_array($data) || ($data['type'] ?? '') !== 'simad_evaluasi_tindak_lanjut') {
    fwrite(STDERR, "Format file tidak sesuai (bukan hasil scripts/export_evaluasi.php).\n");
    exit(1);
}

/**
 * Pastikan kolom evaluasi/tindak_lanjut tersedia.
 */
$ensureColumn = static function (PDO $pdo, string $table, string $column): void {
    try {
        $cols = $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN, 0);
        if (!in_array($column, $cols, true)) {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` TEXT NULL");
            echo "[schema] $table.$column ditambahkan\n";
        }
    } catch (Throwable $e) {
        fwrite(STDERR, "[schema] gagal cek $table.$column: " . $e->getMessage() . "\n");
    }
};

$ensureColumn($pdo, 'tb_program_kerja_master_detail', 'evaluasi');
$ensureColumn($pdo, 'tb_program_kerja_master_detail', 'tindak_lanjut');
$ensureColumn($pdo, 'tb_program_kerja', 'evaluasi');
$ensureColumn($pdo, 'tb_program_kerja', 'tindak_lanjut');

/**
 * Bangun SET sesuai mode.
 */
$buildSet = static function (string $ev, string $tl, string $mode): array {
    $set = [];
    $params = [];
    if ($ev !== '') {
        if ($mode === 'overwrite') {
            $set[] = 'evaluasi = ?';
        } else {
            $set[] = "evaluasi = COALESCE(NULLIF(evaluasi, ''), ?)";
        }
        $params[] = $ev;
    }
    if ($tl !== '') {
        if ($mode === 'overwrite') {
            $set[] = 'tindak_lanjut = ?';
        } else {
            $set[] = "tindak_lanjut = COALESCE(NULLIF(tindak_lanjut, ''), ?)";
        }
        $params[] = $tl;
    }
    return [$set, $params];
};

$stats = [
    'file' => $file,
    'mode' => $mode,
    'dry_run' => $dryRun,
    'master_detail' => ['rows' => 0, 'matched' => 0, 'changed' => 0, 'unmatched' => 0],
    'program_kerja' => ['rows' => 0, 'matched' => 0, 'changed' => 0, 'unmatched' => 0],
];

/**
 * Terapkan satu UPDATE.
 * Kembalikan [matched, changed]:
 *   matched = baris yang cocok dengan WHERE (walau nilainya sudah sama)
 *   changed = baris yang nilainya benar-benar berubah
 * Dry-run memakai transaksi + rollback sehingga angka changed persis sama
 * dengan mode sungguhan.
 */
$apply = static function (
    PDO $pdo,
    string $table,
    array $set,
    array $setParams,
    string $where,
    array $whereParams,
    bool $dryRun
): array {
    $st = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE $where");
    $st->execute($whereParams);
    $matched = (int)$st->fetchColumn();
    if ($matched === 0) {
        return [0, 0];
    }

    $sql = "UPDATE `$table` SET " . implode(', ', $set) . " WHERE $where";
    $params = array_merge($setParams, $whereParams);

    if (!$dryRun) {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return [$matched, $st->rowCount()];
    }

    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $changed = $st->rowCount();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    $pdo->rollBack();
    return [$matched, $changed];
};

try {
    foreach (($data['master_detail'] ?? []) as $row) {
        $stats['master_detail']['rows']++;
        [$set, $params] = $buildSet((string)($row['evaluasi'] ?? ''), (string)($row['tindak_lanjut'] ?? ''), $mode);
        if (!$set) continue;
        $table = 'tb_program_kerja_master_detail';
        $matched = 0;
        $changed = 0;

        // 1. Kunci RKJM.
        $rkjmPid = (int)($row['rkjm_program_id'] ?? 0);
        if ($rkjmPid > 0) {
            $where = 'rkjm_program_id = ?';
            $wp = [$rkjmPid];
            $rkjmDid = (int)($row['rkjm_document_id'] ?? 0);
            if ($rkjmDid > 0) {
                $where .= ' AND rkjm_document_id = ?';
                $wp[] = $rkjmDid;
            }
            [$matched, $changed] = $apply($pdo, $table, $set, $params, $where, $wp, $dryRun);
        }

        // 2. Cadangan: komponen + nama program.
        if ($matched === 0) {
            [$matched, $changed] = $apply(
                $pdo,
                $table,
                $set,
                $params,
                'komponen = ? AND program = ?',
                [(int)($row['komponen'] ?? 0), (string)($row['program'] ?? '')],
                $dryRun
            );
        }

        $stats['master_detail']['matched'] += $matched;
        $stats['master_detail']['changed'] += $changed;
        if ($matched === 0) $stats['master_detail']['unmatched']++;
    }

    foreach (($data['program_kerja'] ?? []) as $row) {
        $stats['program_kerja']['rows']++;
        [$set, $params] = $buildSet((string)($row['evaluasi'] ?? ''), (string)($row['tindak_lanjut'] ?? ''), $mode);
        if (!$set) continue;
        $table = 'tb_program_kerja';
        $tahun = (string)($row['tahun_ajaran'] ?? '');
        $matched = 0;
        $changed = 0;

        // 1. Kunci RKJM + tahun ajaran.
        $rkjmPid = (int)($row['rkjm_program_id'] ?? 0);
        if ($rkjmPid > 0) {
            $where = 'rkjm_program_id = ?';
            $wp = [$rkjmPid];
            if ($tahun !== '') {
                $where .= ' AND tahun_ajaran = ?';
                $wp[] = $tahun;
            }
            [$matched, $changed] = $apply($pdo, $table, $set, $params, $where, $wp, $dryRun);
        }

        // 2. Cadangan: komponen + nama program (+ tahun ajaran).
        if ($matched === 0) {
            $where = 'komponen = ? AND program = ?';
            $wp = [(int)($row['komponen'] ?? 0), (string)($row['program'] ?? '')];
            if ($tahun !== '') {
                $where .= ' AND tahun_ajaran = ?';
                $wp[] = $tahun;
            }
            [$matched, $changed] = $apply($pdo, $table, $set, $params, $where, $wp, $dryRun);
        }

        $stats['program_kerja']['matched'] += $matched;
        $stats['program_kerja']['changed'] += $changed;
        if ($matched === 0) $stats['program_kerja']['unmatched']++;
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Impor gagal: ' . $e->getMessage() . "\n");
    exit(1);
}

echo json_encode(['ok' => true] + $stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
