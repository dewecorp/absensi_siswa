<?php
/**
 * Ekspor isian Evaluasi & Tindak Lanjut Program Kerja (CLI).
 *
 * Dipakai di instalasi LOKAL untuk memindahkan isian evaluasi/tindak lanjut
 * ke instalasi lain (mis. hosting) tanpa mengangkut seluruh database.
 *
 * Output (folder /backups):
 *   evaluasi_tindak_lanjut_<waktu>.json  -> dipakai scripts/import_evaluasi.php
 *   evaluasi_tindak_lanjut_<waktu>.sql   -> bisa diimpor lewat phpMyAdmin
 *
 * Contoh:
 *   php scripts/export_evaluasi.php
 *   php scripts/export_evaluasi.php --out=D:\temp\eval.json
 *
 * Catatan pencocokan (agar aman walau ID beda antar instalasi):
 *   - Utamakan kunci tautan RKJM: rkjm_document_id + rkjm_program_id.
 *   - Cadangan: komponen + nama program (persis, case-insensitive via collation).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once dirname(__DIR__) . '/config/database.php';

$outBase = '';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--out=')) {
        $outBase = trim(substr($arg, 6));
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "Penggunaan: php scripts/export_evaluasi.php [--out=path/tanpa-ekstensi]\n";
        exit(0);
    }
}

$stamp = date('Ymd_His');
if ($outBase === '') {
    $dir = dirname(__DIR__) . '/backups';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        fwrite(STDERR, "Gagal membuat folder backups.\n");
        exit(1);
    }
    $outBase = $dir . '/evaluasi_tindak_lanjut_' . $stamp;
} else {
    $outBase = preg_replace('/\.(json|sql)$/i', '', $outBase);
    $parent = dirname($outBase);
    if ($parent !== '' && !is_dir($parent) && !@mkdir($parent, 0775, true)) {
        fwrite(STDERR, "Gagal membuat folder tujuan: $parent\n");
        exit(1);
    }
}

$payload = [
    'type' => 'simad_evaluasi_tindak_lanjut',
    'version' => 1,
    'generated_at' => date('c'),
    'master_detail' => [],
    'program_kerja' => [],
];

try {
    // 1. Master detail (sumber komponen program kerja).
    $sql = "SELECT id, komponen, program, rkjm_document_id, rkjm_program_id, evaluasi, tindak_lanjut
            FROM tb_program_kerja_master_detail
            WHERE (evaluasi IS NOT NULL AND evaluasi <> '')
               OR (tindak_lanjut IS NOT NULL AND tindak_lanjut <> '')
            ORDER BY komponen ASC, urutan ASC, id ASC";
    foreach ($pdo->query($sql) as $r) {
        $payload['master_detail'][] = [
            'id' => (int)$r['id'],
            'komponen' => (int)$r['komponen'],
            'program' => (string)$r['program'],
            'rkjm_document_id' => (int)($r['rkjm_document_id'] ?? 0),
            'rkjm_program_id' => (int)($r['rkjm_program_id'] ?? 0),
            'evaluasi' => (string)($r['evaluasi'] ?? ''),
            'tindak_lanjut' => (string)($r['tindak_lanjut'] ?? ''),
        ];
    }

    // 2. Program Kerja Madrasah tahunan (baris PKM).
    $sql2 = "SELECT id, komponen, program, tahun_ajaran, rkjm_document_id, rkjm_program_id, evaluasi, tindak_lanjut
             FROM tb_program_kerja
             WHERE (evaluasi IS NOT NULL AND evaluasi <> '')
                OR (tindak_lanjut IS NOT NULL AND tindak_lanjut <> '')
             ORDER BY komponen ASC, id ASC";
    foreach ($pdo->query($sql2) as $r) {
        $payload['program_kerja'][] = [
            'id' => (int)$r['id'],
            'komponen' => (int)$r['komponen'],
            'program' => (string)$r['program'],
            'tahun_ajaran' => (string)($r['tahun_ajaran'] ?? ''),
            'rkjm_document_id' => (int)($r['rkjm_document_id'] ?? 0),
            'rkjm_program_id' => (int)($r['rkjm_program_id'] ?? 0),
            'evaluasi' => (string)($r['evaluasi'] ?? ''),
            'tindak_lanjut' => (string)($r['tindak_lanjut'] ?? ''),
        ];
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal membaca data: ' . $e->getMessage() . "\n");
    exit(1);
}

$jsonPath = $outBase . '.json';
$json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
if (@file_put_contents($jsonPath, $json) === false) {
    fwrite(STDERR, "Gagal menulis $jsonPath\n");
    exit(1);
}

/* -------------------------------------------------------------------------
   Bangun SQL untuk phpMyAdmin.
   Mode: hanya mengisi yang masih kosong (sesuai cara kerja import JSON).
   ------------------------------------------------------------------------- */
$q = static function ($v) use ($pdo): string {
    return $pdo->quote((string)$v);
};
$lines = [];
$lines[] = '-- SIMAD: ekspor isian Evaluasi & Tindak Lanjut';
$lines[] = '-- Dibuat: ' . date('Y-m-d H:i:s');
$lines[] = '-- Mode: hanya mengisi kolom yang masih kosong (isian manual tidak ditimpa).';
$lines[] = '-- Jalankan di database instalasi tujuan (mis. hosting) lewat phpMyAdmin.';
$lines[] = '-- PENTING: buat backup database dulu sebelum menjalankan skrip ini.';
$lines[] = '-- Alternatif yang lebih aman: unggah file JSON-nya lalu jalankan';
$lines[] = '--   php scripts/import_evaluasi.php --file=<file.json> --dry-run';
$lines[] = '--   php scripts/import_evaluasi.php --file=<file.json>';
$lines[] = '';
$lines[] = '-- Pastikan kolom tersedia (abaikan error jika sudah ada):';
$lines[] = '-- ALTER TABLE tb_program_kerja_master_detail ADD COLUMN evaluasi TEXT NULL;';
$lines[] = '-- ALTER TABLE tb_program_kerja_master_detail ADD COLUMN tindak_lanjut TEXT NULL;';
$lines[] = '';

$buildSet = static function (string $ev, string $tl): string {
    $set = [];
    if ($ev !== '') {
        $set[] = "evaluasi = COALESCE(NULLIF(evaluasi, ''), $ev)";
    }
    if ($tl !== '') {
        $set[] = "tindak_lanjut = COALESCE(NULLIF(tindak_lanjut, ''), $tl)";
    }
    return implode(', ', $set);
};

foreach ($payload['master_detail'] as $row) {
    $set = $buildSet($q($row['evaluasi']), $q($row['tindak_lanjut']));
    if ($set === '') continue;
    $lines[] = "-- master_detail #{$row['id']} komponen {$row['komponen']}: {$row['program']}";
    if ($row['rkjm_program_id'] > 0) {
        $where = 'rkjm_program_id = ' . (int)$row['rkjm_program_id'];
        if ($row['rkjm_document_id'] > 0) {
            $where .= ' AND rkjm_document_id = ' . (int)$row['rkjm_document_id'];
        }
        $lines[] = "UPDATE tb_program_kerja_master_detail SET $set WHERE $where;";
    }
    // Cadangan berbasis nama (aman untuk baris tanpa tautan RKJM).
    $lines[] = "UPDATE tb_program_kerja_master_detail SET $set WHERE komponen = " . (int)$row['komponen']
        . ' AND program = ' . $q($row['program']) . ';';
    $lines[] = '';
}

foreach ($payload['program_kerja'] as $row) {
    $set = $buildSet($q($row['evaluasi']), $q($row['tindak_lanjut']));
    if ($set === '') continue;
    $tahun = $row['tahun_ajaran'] !== '' ? ' AND tahun_ajaran = ' . $q($row['tahun_ajaran']) : '';
    $lines[] = "-- program_kerja #{$row['id']}: {$row['program']}";
    if ($row['rkjm_program_id'] > 0) {
        $lines[] = "UPDATE tb_program_kerja SET $set WHERE rkjm_program_id = " . (int)$row['rkjm_program_id'] . $tahun . ';';
    }
    $lines[] = "UPDATE tb_program_kerja SET $set WHERE komponen = " . (int)$row['komponen']
        . ' AND program = ' . $q($row['program']) . $tahun . ';';
    $lines[] = '';
}

$sqlPath = $outBase . '.sql';
if (@file_put_contents($sqlPath, implode("\n", $lines)) === false) {
    fwrite(STDERR, "Gagal menulis $sqlPath\n");
    exit(1);
}

echo json_encode([
    'ok' => true,
    'json' => $jsonPath,
    'sql' => $sqlPath,
    'master_detail' => count($payload['master_detail']),
    'program_kerja' => count($payload['program_kerja']),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
