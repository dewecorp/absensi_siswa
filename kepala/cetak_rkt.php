<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/rkt_helper.php';

if (session_status() == PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin', 'kepala_madrasah'])) redirect('../login.php');

rktEnsureSchema($pdo);
require_once '../config/status_otomatis.php';
statusAutoSyncSemua($pdo);

$docId = (int)($_GET['doc'] ?? 0);
$tahun = (int)($_GET['tahun'] ?? 0);
$doc = $docId > 0 ? rktGetDocument($pdo, $docId) : ($tahun > 0 ? rktGetDocument($pdo, 0, $tahun) : rktGetDocument($pdo));
if (!$doc) {
    http_response_code(404);
    echo 'Dokumen RKT tidak ditemukan.';
    exit;
}

$fields = rkjmFields($pdo);
$f_field = (int)($_GET['bidang'] ?? 0);
$statusOpts = rktProgramStatusOptions();
$docStatusOpts = rktDocStatusOptions();
$school = getSchoolProfile($pdo);
$csrf = appCsrfToken();

$where = ['p.document_id = ?'];
$params = [(int)$doc['id']];
if ($f_field > 0) {
    $where[] = 'p.field_id = ?';
    $params[] = $f_field;
}
$stmt = $pdo->prepare("SELECT p.*, (SELECT COUNT(*) FROM rkt_activities a WHERE a.program_id = p.id) AS activity_count
    FROM rkt_programs p WHERE " . implode(' AND ', $where) . "
    ORDER BY p.bidang_nama ASC, p.urutan ASC, p.id ASC");
$stmt->execute($params);
$programs = $stmt->fetchAll(PDO::FETCH_ASSOC);
$programIds = array_map(static fn($p) => (int)$p['id'], $programs);
$activities = $programIds ? rktActivitiesByProgram($pdo, $programIds) : [];

$monitoring = [];
$programMonev = [];
$activityMonev = [];
if ($programIds) {
    $in = implode(',', array_fill(0, count($programIds), '?'));
    $ms = $pdo->prepare("SELECT m.*, a.nama_kegiatan FROM rkt_monitoring m
        LEFT JOIN rkt_activities a ON a.id = m.activity_id
        WHERE m.program_id IN ($in) ORDER BY m.tanggal_pelaksanaan ASC, m.id ASC");
    $ms->execute($programIds);
    foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $monitoring[(int)$m['program_id']][] = $m;
        if (empty($m['activity_id'])) $programMonev[(int)$m['program_id']][] = $m;
        else $activityMonev[(int)$m['activity_id']][] = $m;
    }
}

$summary = rktSummary($pdo, (int)$doc['id']);
$rkjm = !empty($doc['rkjm_document_id']) ? rkjmGetDocument($pdo, (int)$doc['rkjm_document_id']) : null;
$kota = trim((string)($school['kota'] ?? ($school['tempat_jadwal'] ?? '')));
$nama_madrasah = trim((string)($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')));
$kecamatan = trim((string)($doc['kecamatan'] ?? ''));
$pengawas_nama = trim((string)($doc['nama_pengawas'] ?? ''));
$nama_ketua_komite = '';
try {
    $ks = $pdo->query("SELECT nama FROM tb_komite_madrasah WHERE jabatan LIKE '%ketua%' ORDER BY id ASC LIMIT 1");
    $nama_ketua_komite = trim((string)($ks->fetchColumn() ?: ''));
} catch (PDOException $e) {
    $nama_ketua_komite = '';
}
$nama_kepala = trim((string)($doc['nama_kepala'] ?? ''));
if ($nama_kepala === '') $nama_kepala = trim((string)($school['nama_kepala'] ?? ''));
if ($nama_kepala === '') $nama_kepala = trim((string)($school['kepala_madrasah'] ?? ''));
$nip_kepala = trim((string)($school['nip_kepala'] ?? ''));

// Prioritas program tahun berjalan: dari program RKT yang sudah dipilih.
$prioritas_print = '';
if ($programs) {
    $groups = [];
    foreach ($programs as $p) {
        $bn = trim((string)($p['bidang_nama'] ?: 'Lainnya'));
        $groups[$bn][] = trim((string)$p['nama_program']);
    }
    $prioritas_print = '<ol>';
    foreach ($groups as $bn => $names) {
        $prioritas_print .= '<li><strong>' . htmlspecialchars($bn) . ':</strong> ' . htmlspecialchars(implode('; ', $names)) . '</li>';
    }
    $prioritas_print .= '</ol>';
} else {
    $prioritas_print = '<p>Belum ada program pada filter ini.</p>';
}

$total_program_anggaran = 0.0;
$total_activity_anggaran = 0.0;
$total_realisasi = 0.0;
$by_field = [];
foreach ($programs as $p) {
    $total_program_anggaran += (float)$p['estimasi_anggaran'];
    $bn = $p['bidang_nama'] ?: 'Lainnya';
    if (!isset($by_field[$bn])) $by_field[$bn] = ['count' => 0, 'anggaran' => 0.0];
    $by_field[$bn]['count']++;
    $by_field[$bn]['anggaran'] += (float)$p['estimasi_anggaran'];
    foreach (($activities[(int)$p['id']] ?? []) as $a) {
        $total_activity_anggaran += (float)$a['estimasi_biaya'];
    }
    foreach (($programMonev[(int)$p['id']] ?? []) as $m) {
        $total_realisasi += (float)($m['realisasi_biaya'] ?? 0);
    }
}

function cetak_rkt_nl(?string $text): string
{
    $text = trim((string)$text);
    return $text === '' ? '-' : nl2br(htmlspecialchars($text));
}

function cetak_rkt_status(string $status, array $opts): string
{
    return htmlspecialchars($opts[$status] ?? $status);
}

function cetak_rkt_rich(?string $value, string $fallback = '-'): string
{
    $value = (string)$value;
    if (trim($value) === '') {
        return htmlspecialchars($fallback, ENT_QUOTES, 'UTF-8');
    }
    if (strpos($value, '<') === false) {
        return nl2br(htmlspecialchars($value, ENT_QUOTES, 'UTF-8'));
    }
    $html = sanitizeRichText($value);
    return $html !== '' ? $html : htmlspecialchars($fallback, ENT_QUOTES, 'UTF-8');
}

/**
 * Nilai sinkron RKT (visi/misi/tujuan/dasar) bisa tersimpan sebagai teks polos
 * dari versi lama (richTextToPlain). Bila RKT terhubung ke RKJM dan field RKT
 * tidak memuat HTML daftar, pakai HTML RKJM agar penomoran ikut benar.
 */
function cetak_rkt_sync_value(array $doc, ?array $rkjm, string $field): string
{
    $own = (string)($doc[$field] ?? '');
    $src = $rkjm ? (string)($rkjm[$field] ?? '') : '';
    if (trim($own) === '' && $src !== '') {
        return $src;
    }
    if ($own !== '' && $src !== '' && strpos($own, '<') === false && preg_match('#<(ol|ul)\b#i', $src)) {
        return $src;
    }
    return $own;
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<?php $favicon_logo = trim((string)($school_profile['logo'] ?? $school['logo'] ?? '')); if ($favicon_logo !== ''): ?><link rel="icon" href="../assets/img/<?= htmlspecialchars(basename($favicon_logo)) ?>">
<?php endif; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>RKT <?= (int)$doc['tahun'] ?> - <?= htmlspecialchars($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')) ?></title>
<style>
@page { size: A4 portrait; margin: 0; }
:root { --cx: 0.62cm; }
* { box-sizing: border-box; }
body { font-family: Arial, Helvetica, sans-serif; color:#111; font-size:12pt; line-height:1.6; margin:0; background:#f5f6f8; }
.sheet { background:#fff; width:210mm; height:297mm; margin:0 auto; padding:18mm 20mm 20mm 25mm; position:relative; box-shadow:0 0 10px rgba(0,0,0,.08); overflow:hidden; }
.sheet .flow { height:259mm; overflow:hidden; }
.sheet .pgnum { position:absolute; bottom:9mm; right:20mm; text-align:right; font-size:11pt; color:#333; }
h1,h2,h3,h4 { font-family: Arial, Helvetica, sans-serif; margin:0 0 8px; }
h1 { font-size:20pt; text-align:center; }
h2 { font-size:14pt; font-weight:bold; text-align:center; text-transform:uppercase; letter-spacing:.4px; margin:26px 0 20px; }
h2 + p, h2 + table, h2 + .toc, h2 + .rich-text, h2 + h3 { margin-top:16px !important; padding-top:8px; }
h3 + p, h3 + table, h3 + .toc, h3 + .rich-text { margin-top:12px !important; padding-top:6px; }
.sheet > h2 + .toc { padding-top:12px; }
h2[data-bab]::before { content: attr(data-bab); display:block; margin-bottom:6px; }
.sheet > h2 { page-break-before:always; }
.sheet > .cover + h2 { page-break-before:auto; }
h3 { font-size:12pt; margin:18px 0 6px; }
h3 .mk { display:inline-block; width:var(--cx); }
h3.nomk { padding-left:var(--cx); }
p { margin:6px 0 6px var(--cx); text-align:justify; text-indent:1.25cm; }
.sign td, .sign p, .note { text-indent:0; }
ol, ul { margin:6px 0 6px var(--cx); padding:0; list-style:none; counter-reset:cxli; }
li { margin:3px 0; text-align:justify; position:relative; padding-left:var(--cx); }
ol > li { counter-increment:cxli; }
ol > li::before { content: counter(cxli) "."; position:absolute; left:0; top:0; width:var(--cx); }
table { width:100%; border-collapse:collapse; font-size:12pt; margin:10px 0 14px var(--cx); max-width:calc(100% - var(--cx)); table-layout:fixed; }
th,td { border:1px solid #333; padding:4px 6px; vertical-align:top; word-wrap:break-word; overflow-wrap:anywhere; }
table.tbl-wide { font-size:8.5pt; }
table.tbl-wide th, table.tbl-wide td { padding:3px 4px; }
th { background:#e9e9e9; text-align:center; }
tbody th { text-align:left; }
.center { text-align:center; }
.right { text-align:right; }
.muted { color:#555; }
.cover { text-align:center; padding:0; page-break-after:always; height:259mm; display:flex; flex-direction:column; justify-content:space-between; align-items:center; }
.cover-head { width:100%; }
.cover-logo { flex:1 1 auto; display:flex; flex-direction:column; align-items:center; justify-content:center; width:100%; position:relative; }
.cover-madrasah { position:absolute; top:0; left:0; font-size:20pt; font-weight:bold; text-transform:uppercase; letter-spacing:.3px; width:100%; }
.cover-foot { width:100%; }
.cover .logo { display:block; margin:0 auto; max-height:240px; max-width:70%; width:auto; height:auto; object-fit:contain; }
.cover h1 { font-size:20pt; letter-spacing:.3px; margin-bottom:6px; text-align:center; width:100%; white-space:nowrap; }
.cover h2 { border:none; font-size:16pt; margin:0 0 6px; text-align:center; width:100%; }
.cover .periode { font-size:15pt; font-weight:bold; margin:14px 0 4px; width:100%; }
.cover .nomor { font-size:12pt; width:100%; }
.cover .yayasan { font-size:12pt; margin-bottom:6px; width:100%; }
.cover .instansi { font-size:14pt; font-weight:bold; width:100%; text-transform:uppercase; letter-spacing:.5px; }
.cover .alamat { font-size:11pt; margin-top:4px; width:100%; }
.page-break { page-break-before:always; }
.sign { margin-top:26px; margin-left:0 !important; max-width:100% !important; width:100%; }
.sign td { border:none; text-align:center; padding:4px 6px; vertical-align:middle; }
.sign .space { height:80px; }
.sign strong { text-decoration:underline; }
.toolbar { max-width:210mm; margin:0 auto 8px; display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; padding:8px 0; }
.toolbar button, .toolbar a { font-family:Arial, sans-serif; font-size:12px; padding:7px 14px; border-radius:6px; border:1px solid #333; background:#fff; cursor:pointer; text-decoration:none; color:#111; }
.toolbar .primary { background:#1f6f5c; border-color:#1f6f5c; color:#fff; }
.summary-table td { border:none; padding:2px 4px; }
.toc { margin-left:var(--cx); }
.toc div { display:flex; align-items:baseline; margin:3px 0; }
.toc .dots { flex:1; border-bottom:1px dotted #666; margin:0 6px; }
.toc .pg { min-width:2.5em; text-align:right; }
.toc .lvl1 { font-weight:bold; }
.toc .lvl2 { margin-left:22px; }
.rich-text { margin-left:var(--cx); }
h2 + .rich-text { padding-top:12px; }
.rich-text p { margin:0 0 6px; text-indent:1.25cm; }
/* Daftar rich text: nomor sejajar teks judul (left 0), teks menggantung. */
.rich-text ol, .rich-text ul { margin:6px 0; padding:0; list-style:none; }
.rich-text li { position:relative; padding-left:1.8em; margin:2px 0; text-align:justify; }
.rich-text ol { counter-reset:rcxli; }
.rich-text ol > li { counter-increment:rcxli; }
.rich-text ol > li::before { content:counter(rcxli) "."; position:absolute; left:0; top:0; width:1.6em; text-align:left; }
.rich-text ul > li::before { content:"\2022"; position:absolute; left:0.2em; top:0; }
.rich-text li > p { margin:0 0 2px; text-indent:0; }
.rich-text ol ol { counter-reset:rcxli2; margin-left:0; }
.rich-text ol ol > li { counter-increment:rcxli2; }
.rich-text ol ol > li::before { content:counter(rcxli2, lower-alpha) "."; }
.rich-text ul ul > li::before { content:"\25E6"; }
.rich-text ul ul ul > li::before { content:"\25AA"; }
.rich-text h1, .rich-text h2, .rich-text h3, .rich-text h4 { font-size:12pt; border:none; margin:6px 0; }
.rich-text a { color:#111; text-decoration:underline; }
.badge { display:inline-block; padding:2px 8px; border:1px solid #555; border-radius:10px; font-size:9pt; }
.note { font-size:9.5pt; color:#444; font-style:italic; }
.sub { font-size:9pt; }
@media print {
    body { background:#fff; }
    .sheet { box-shadow:none; margin:0; page-break-after:always; }
    .sheet:last-of-type { page-break-after:auto; }
    .toolbar { display:none !important; }
    table { page-break-inside:auto; }
    tr { page-break-inside:avoid; }
}
</style>
</head>
<body>
<?php
$logo = trim((string)($school['logo'] ?? ''));
$logoPath = $logo !== '' ? '../assets/img/' . basename($logo) : '';
?>
<div class="toolbar">
    <form method="GET" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
        <input type="hidden" name="doc" value="<?= (int)$doc['id'] ?>">
        <select name="bidang" class="form-control form-control-sm" style="width:auto">
            <option value="">Semua Bidang</option>
            <?php foreach ($fields as $f): ?>
                <option value="<?= (int)$f['id'] ?>" <?= $f_field === (int)$f['id'] ? 'selected' : '' ?>><?= htmlspecialchars($f['nama']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Terapkan</button>
    </form>
    <a href="rkt.php?doc=<?= (int)$doc['id'] ?>">Kembali ke RKT</a>
    <button type="button" class="primary" onclick="window.print()">Cetak / Simpan PDF</button>
</div>

<div id="rkt-content">
    <!-- 1. Sampul -->
    <div class="cover">
        <div class="cover-head">
            <h1>RENCANA KERJA TAHUNAN</h1>
            <h2>(RKT)</h2>
            <div class="periode">TAHUN AJARAN <?= (int)$doc['tahun'] ?>/<?= (int)$doc['tahun'] + 1 ?></div>
            <?php if (!empty($doc['nomor_dokumen'])): ?><div class="nomor">Nomor: <?= htmlspecialchars($doc['nomor_dokumen']) ?></div><?php endif; ?>
        </div>
        <div class="cover-logo">
            <div class="cover-madrasah"><?= htmlspecialchars($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')) ?></div>
            <?php if ($logoPath && is_file(__DIR__ . '/' . $logoPath)): ?>
                <img src="<?= htmlspecialchars($logoPath) ?>" class="logo" alt="Logo Madrasah">
            <?php endif; ?>
        </div>
        <div class="cover-foot">
            <?php if (trim((string)($school['nama_yayasan'] ?? '')) !== ''): ?>
                <div class="yayasan"><?= htmlspecialchars((string)$school['nama_yayasan']) ?></div>
            <?php endif; ?>
            <div class="instansi"><?= htmlspecialchars($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')) ?></div>
            <div class="alamat"><?= htmlspecialchars($school['alamat'] ?? '') ?></div>
            <?php if (!empty($school['email_madrasah'])): ?><div class="alamat"><?= htmlspecialchars($school['email_madrasah']) ?></div><?php endif; ?>
            <?php if (!empty($school['website_madrasah'])): ?><div class="alamat"><?= htmlspecialchars($school['website_madrasah']) ?></div><?php endif; ?>
        </div>
    </div>

    <!-- 2. Lembar Pengesahan -->
    <h2 data-sec="lembar-pengesahan">Lembar Pengesahan</h2>
    <p>Setelah mendapat pertimbangan dan persetujuan dari Komite Madrasah dan Pengawas Madrasah Kecamatan <?= htmlspecialchars($kecamatan !== '' ? $kecamatan : '....................') ?>, maka Rencana Kerja Tahunan (RKT) ini mulai diberlakukan pada Tahun Ajaran <?= (int)$doc['tahun'] ?>/<?= (int)$doc['tahun'] + 1 ?>.</p>
    <p style="text-align:right;margin-top:14px"><?= htmlspecialchars($kota !== '' ? $kota : '....................') ?>, <?= htmlspecialchars(rktTanggal($doc['tanggal_penyusunan']) !== '-' ? rktTanggal($doc['tanggal_penyusunan']) : '........................') ?></p>
    <table class="sign avoid-break">
        <tr>
            <td style="width:50%">Menyetujui,<br>Komite Madrasah</td>
            <td style="width:50%">Mengesahkan,<br>Kepala Madrasah</td>
        </tr>
        <tr>
            <td><div class="space"></div></td>
            <td><div class="space"></div></td>
        </tr>
        <tr>
            <td><strong><?= htmlspecialchars($nama_ketua_komite !== '' ? $nama_ketua_komite : '(.............................................)') ?></strong></td>
            <td><strong><?= htmlspecialchars($nama_kepala ?: '(.............................................)') ?></strong></td>
        </tr>
    </table>
    <table class="sign avoid-break" style="margin-top:34px">
        <tr>
            <td>Mengetahui,<br>Pengawas Madrasah Kecamatan <?= htmlspecialchars($kecamatan !== '' ? $kecamatan : '....................') ?></td>
        </tr>
        <tr>
            <td><div class="space"></div></td>
        </tr>
        <tr>
            <td><strong><?= htmlspecialchars($pengawas_nama !== '' ? $pengawas_nama : '(.............................................)') ?></strong></td>
        </tr>
    </table>

    <!-- 3. Kata Pengantar -->
    <h2 data-sec="kata-pengantar">Kata Pengantar</h2>
    <div class="rich-text"><?php
        $kp = trim((string)($doc['kata_pengantar'] ?? ''));
        echo $kp !== '' ? cetak_rkt_rich($kp) : '<p>Puji syukur ke hadirat Tuhan Yang Maha Esa atas terselesaikannya Rencana Kerja Tahunan (RKT) ' . htmlspecialchars($nama_madrasah) . ' tahun ' . (int)$doc['tahun'] . '. Dokumen ini disusun sebagai pedoman pelaksanaan program dan kegiatan madrasah selama satu tahun.</p><p>Ucapan terima kasih disampaikan kepada seluruh pihak yang telah mendukung penyusunan dokumen ini. Semoga RKT ini bermanfaat bagi peningkatan mutu madrasah.</p>';
    ?></div>

    <!-- 3. Daftar Isi -->
    <h2 data-sec="daftar-isi">Daftar Isi</h2>
    <div class="toc">
        <div class="lvl1"><span class="txt">Lembar Pengesahan</span><span class="dots"></span><span class="pg" data-toc="lembar-pengesahan"></span></div>
        <div class="lvl1"><span class="txt">Kata Pengantar</span><span class="dots"></span><span class="pg" data-toc="kata-pengantar"></span></div>
        <div class="lvl1"><span class="txt">Daftar Isi</span><span class="dots"></span><span class="pg" data-toc="daftar-isi"></span></div>
        <div class="lvl1"><span class="txt">Identitas Dokumen</span><span class="dots"></span><span class="pg" data-toc="identitas"></span></div>
        <div class="lvl1"><span class="txt">BAB I &mdash; PENDAHULUAN</span><span class="dots"></span><span class="pg" data-toc="bab1"></span></div>
        <div class="lvl2"><span class="txt">A. Latar Belakang</span><span class="dots"></span><span class="pg" data-toc="bab1a"></span></div>
        <div class="lvl2"><span class="txt">B. Landasan Hukum</span><span class="dots"></span><span class="pg" data-toc="bab1b"></span></div>
        <div class="lvl2"><span class="txt">C. Maksud dan Tujuan</span><span class="dots"></span><span class="pg" data-toc="bab1c"></span></div>
        <div class="lvl1"><span class="txt">BAB II &mdash; VISI, MISI, DAN TUJUAN</span><span class="dots"></span><span class="pg" data-toc="bab2"></span></div>
        <div class="lvl2"><span class="txt">A. Visi</span><span class="dots"></span><span class="pg" data-toc="bab2a"></span></div>
        <div class="lvl2"><span class="txt">B. Misi</span><span class="dots"></span><span class="pg" data-toc="bab2b"></span></div>
        <div class="lvl2"><span class="txt">C. Tujuan Pengembangan</span><span class="dots"></span><span class="pg" data-toc="bab2c"></span></div>
        <div class="lvl1"><span class="txt">BAB III &mdash; PRIORITAS PROGRAM TAHUN BERJALAN</span><span class="dots"></span><span class="pg" data-toc="bab3"></span></div>
        <div class="lvl1"><span class="txt">BAB IV &mdash; RENCANA PROGRAM DAN KEGIATAN</span><span class="dots"></span><span class="pg" data-toc="bab4"></span></div>
        <div class="lvl1"><span class="txt">BAB V &mdash; INDIKATOR DAN TARGET</span><span class="dots"></span><span class="pg" data-toc="bab5"></span></div>
        <div class="lvl1"><span class="txt">BAB VI &mdash; JADWAL PELAKSANAAN</span><span class="dots"></span><span class="pg" data-toc="bab6"></span></div>
        <div class="lvl1"><span class="txt">BAB VII &mdash; PENANGGUNG JAWAB</span><span class="dots"></span><span class="pg" data-toc="bab7"></span></div>
        <div class="lvl1"><span class="txt">BAB VIII &mdash; RENCANA ANGGARAN</span><span class="dots"></span><span class="pg" data-toc="bab8"></span></div>
        <div class="lvl1"><span class="txt">BAB IX &mdash; MONITORING DAN EVALUASI</span><span class="dots"></span><span class="pg" data-toc="bab9"></span></div>
        <div class="lvl1"><span class="txt">BAB X &mdash; PENUTUP</span><span class="dots"></span><span class="pg" data-toc="bab10"></span></div>
    </div>

    <!-- Identitas Dokumen (bagian awal) -->
    <h2 data-sec="identitas">Identitas Dokumen</h2>
    <table>
        <tr><th style="width:32%">Nama Madrasah</th><td><?= htmlspecialchars($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')) ?></td></tr>
        <?php if (trim((string)($doc['kecamatan'] ?? '')) !== ''): ?>
        <tr><th>Kecamatan</th><td><?= htmlspecialchars((string)$doc['kecamatan']) ?></td></tr>
        <?php endif; ?>
        <?php if (trim((string)($doc['nama_pengawas'] ?? '')) !== ''): ?>
        <tr><th>Nama Pengawas Madrasah</th><td><?= htmlspecialchars((string)$doc['nama_pengawas']) ?></td></tr>
        <?php endif; ?>
        <tr><th>Alamat</th><td><?= htmlspecialchars($school['alamat'] ?? '-') ?></td></tr>
        <tr><th>Nomor Dokumen</th><td><?= htmlspecialchars($doc['nomor_dokumen'] ?: '-') ?></td></tr>
        <tr><th>Tahun Pelaksanaan</th><td><?= (int)$doc['tahun'] ?></td></tr>
        <tr><th>Referensi RKJM</th><td><?= $rkjm ? 'RKJM ' . (int)$rkjm['tahun_awal'] . '-' . (int)$rkjm['tahun_akhir'] . (!empty($rkjm['nomor_dokumen']) ? ' | ' . htmlspecialchars($rkjm['nomor_dokumen']) : '') : 'Belum terhubung ke RKJM' ?></td></tr>
        <tr><th>Status Dokumen</th><td><?= cetak_rkt_status($doc['status'], $docStatusOpts) ?></td></tr>
        <tr><th>Tanggal Penyusunan</th><td><?= htmlspecialchars(rktTanggal($doc['tanggal_penyusunan'])) ?></td></tr>
        <tr><th>Kepala Madrasah</th><td><?= htmlspecialchars($nama_kepala ?: '-') ?></td></tr>
    </table>

    <!-- BAB I Pendahuluan -->
    <h2 data-bab="BAB I" data-sec="bab1">Pendahuluan</h2>
    <h3 data-sec="bab1a">A. Latar Belakang</h3>
    <div class="rich-text"><?php
        $lb = trim((string)($doc['latar_belakang'] ?? ''));
        echo $lb !== '' ? cetak_rkt_rich($lb) : '<p>Rencana Kerja Tahunan (RKT) ini disusun sebagai penjabaran tahunan dari Rencana Kerja Jangka Menengah (RKJM) madrasah. Dokumen ini memuat prioritas program, kegiatan, indikator, target, jadwal, penanggung jawab, dan rencana anggaran untuk tahun pelaksanaan ' . (int)$doc['tahun'] . '.</p><p>Program yang tercantum dapat berasal dari RKJM, template RKT, atau disusun secara mandiri. Program yang belum memiliki referensi sumber ditandai sebagai belum terhubung ke RKJM. Seluruh target, jadwal, penanggung jawab, dan anggaran perlu ditinjau sesuai kondisi aktual madrasah.</p>';
    ?></div>
    <h3 data-sec="bab1b">B. Landasan Hukum</h3>
    <div class="rich-text"><?php
        $ds = trim((string)($doc['dasar_penyusunan'] ?? ''));
        echo $ds !== '' ? cetak_rkt_rich($ds) : cetak_rkt_rich('<ol><li>Undang-Undang Nomor 20 Tahun 2003 tentang Sistem Pendidikan Nasional.</li><li>Peraturan Menteri Agama Nomor 90 Tahun 2013 jo. PMA Nomor 60 Tahun 2015 tentang Penyelenggaraan Pendidikan Madrasah.</li><li>Keputusan Menteri Agama Nomor 347 Tahun 2022 tentang Pedoman Implementasi Kurikulum Merdeka pada Madrasah.</li><li>Rencana Kerja Jangka Menengah (RKJM) madrasah.</li><li>Hasil Evaluasi Diri Madrasah (EDM) dan rapat kerja madrasah.</li></ol>');
    ?></div>
    <h3 data-sec="bab1c">C. Maksud dan Tujuan</h3>
    <p>RKT disusun dengan maksud menjabarkan RKJM ke dalam rencana kerja operasional tahunan yang terukur. Tujuannya adalah:</p>
    <ol>
        <li>Menetapkan prioritas program dan kegiatan madrasah untuk tahun pelaksanaan <?= (int)$doc['tahun'] ?>.</li>
        <li>Menjadi pedoman pelaksanaan, pemantauan, dan evaluasi program dan kegiatan madrasah.</li>
        <li>Menjamin keselarasan program tahunan dengan visi, misi, dan tujuan madrasah.</li>
        <li>Meningkatkan akuntabilitas pengelolaan program dan anggaran madrasah.</li>
    </ol>

    <!-- BAB II Visi, Misi, Tujuan -->
    <h2 data-bab="BAB II" data-sec="bab2">Visi, Misi, dan Tujuan</h2>
    <h3 data-sec="bab2a">A. Visi</h3>
    <div class="rich-text"><?= cetak_rkt_rich(cetak_rkt_sync_value($doc, $rkjm, 'visi')) ?></div>
    <h3 data-sec="bab2b">B. Misi</h3>
    <div class="rich-text"><?= cetak_rkt_rich(cetak_rkt_sync_value($doc, $rkjm, 'misi')) ?></div>
    <h3 data-sec="bab2c">C. Tujuan Pengembangan</h3>
    <div class="rich-text"><?= cetak_rkt_rich(cetak_rkt_sync_value($doc, $rkjm, 'tujuan_pengembangan')) ?></div>

    <!-- BAB III Prioritas -->
    <h2 data-bab="BAB III" data-sec="bab3">Prioritas Program Tahun Berjalan</h2>
    <div class="rich-text"><?= cetak_rkt_rich($prioritas_print) ?></div>

    <!-- BAB IV Program dan Kegiatan -->
    <h2 class="page-break" data-bab="BAB IV" data-sec="bab4">Rencana Program dan Kegiatan</h2>
    <?php if (!$programs): ?>
        <p class="muted">Belum ada program pada filter ini.</p>
    <?php endif; ?>
    <?php $no = 0; foreach ($programs as $p): $no++; ?>
        <h3><?= $no ?>. <?= htmlspecialchars($p['nama_program']) ?></h3>
        <table>
            <tr><th style="width:26%">Bidang</th><td><?= htmlspecialchars($p['bidang_nama'] ?: '-') ?></td></tr>
            <tr><th>Referensi RKJM</th><td><?= htmlspecialchars($p['rkjm_referensi'] ?: 'Belum Terhubung ke RKJM') ?></td></tr>
            <tr><th>Tujuan</th><td><?= cetak_rkt_nl($p['tujuan']) ?></td></tr>
            <tr><th>Sasaran</th><td><?= cetak_rkt_nl($p['sasaran']) ?></td></tr>
            <tr><th>Indikator Keberhasilan</th><td><?= cetak_rkt_nl($p['indikator']) ?></td></tr>
            <tr><th>Target Tahunan</th><td><?= cetak_rkt_nl($p['target_tahunan']) ?></td></tr>
            <tr><th>Jadwal</th><td><?= htmlspecialchars(rktTanggal($p['jadwal_mulai'])) ?> s.d. <?= htmlspecialchars(rktTanggal($p['jadwal_selesai'])) ?></td></tr>
            <tr><th>Penanggung Jawab</th><td><?= htmlspecialchars($p['penanggung_jawab'] ?: '-') ?></td></tr>
            <tr><th>Estimasi Anggaran</th><td><?= rktRupiah($p['estimasi_anggaran']) ?> (estimasi tahunan, bukan realisasi)</td></tr>
            <tr><th>Sumber Dana</th><td><?= htmlspecialchars($p['sumber_dana'] ?: '-') ?></td></tr>
            <tr><th>Output</th><td><?= cetak_rkt_nl($p['output']) ?></td></tr>
            <tr><th>Status</th><td><?= cetak_rkt_status($p['status'], $statusOpts) ?></td></tr>
        </table>
        <h4>Kegiatan</h4>
        <table class="tbl-wide">
            <thead>
                <tr><th style="width:5%">No.</th><th style="width:22%">Nama Kegiatan</th><th style="width:9%">Target / Volume</th><th style="width:12%">Jadwal</th><th style="width:13%">PJ</th><th style="width:11%">Estimasi Biaya</th><th style="width:8%">Sumber</th><th style="width:11%">Output</th><th style="width:9%">Status</th></tr>
            </thead>
            <tbody>
                <?php $acts = $activities[(int)$p['id']] ?? []; ?>
                <?php if (!$acts): ?><tr><td colspan="9" class="center muted">Belum ada kegiatan.</td></tr><?php endif; ?>
                <?php $an = 0; foreach ($acts as $a): $an++; ?>
                    <tr>
                        <td class="center"><?= $an ?></td>
                        <td><?= htmlspecialchars($a['nama_kegiatan']) ?></td>
                        <td><?= htmlspecialchars(trim((string)$a['target_volume'] . ' ' . (string)$a['satuan'])) ?: '-' ?></td>
                        <td class="sub"><?= htmlspecialchars(rktTanggal($a['jadwal_mulai'])) ?> s.d. <?= htmlspecialchars(rktTanggal($a['jadwal_selesai'])) ?></td>
                        <td><?= htmlspecialchars($a['penanggung_jawab'] ?: '-') ?></td>
                        <td class="right"><?= rktRupiah($a['estimasi_biaya']) ?></td>
                        <td><?= htmlspecialchars($a['sumber_dana'] ?: '-') ?></td>
                        <td><?= htmlspecialchars($a['output'] ?: '-') ?></td>
                        <td><?= cetak_rkt_status($a['status'], $statusOpts) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>

    <!-- BAB V Indikator dan Target -->
    <h2 class="page-break" data-bab="BAB V" data-sec="bab5">Indikator dan Target</h2>
    <table>
        <thead><tr><th>No.</th><th>Program</th><th>Indikator Keberhasilan</th><th>Target Tahunan</th><th>Status</th></tr></thead>
        <tbody>
            <?php $n = 0; foreach ($programs as $p): $n++; ?>
                <tr>
                    <td class="center"><?= $n ?></td>
                    <td><?= htmlspecialchars($p['nama_program']) ?></td>
                    <td><?= cetak_rkt_nl($p['indikator']) ?></td>
                    <td><?= cetak_rkt_nl($p['target_tahunan']) ?></td>
                    <td><?= cetak_rkt_status($p['status'], $statusOpts) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$programs): ?><tr><td colspan="5" class="center muted">Belum ada data.</td></tr><?php endif; ?>
        </tbody>
    </table>

    <!-- BAB VI Jadwal -->
    <h2 data-bab="BAB VI" data-sec="bab6">Jadwal Pelaksanaan</h2>
    <table>
        <thead><tr><th>No.</th><th>Cakupan</th><th>Nama</th><th>Mulai</th><th>Selesai</th><th>PJ</th></tr></thead>
        <tbody>
            <?php $n = 0; foreach ($programs as $p): $n++; ?>
                <tr>
                    <td class="center"><?= $n ?></td>
                    <td>Program</td>
                    <td><?= htmlspecialchars($p['nama_program']) ?></td>
                    <td><?= htmlspecialchars(rktTanggal($p['jadwal_mulai'])) ?></td>
                    <td><?= htmlspecialchars(rktTanggal($p['jadwal_selesai'])) ?></td>
                    <td><?= htmlspecialchars($p['penanggung_jawab'] ?: '-') ?></td>
                </tr>
                <?php foreach (($activities[(int)$p['id']] ?? []) as $a): $n++; ?>
                    <tr>
                        <td class="center"><?= $n ?></td>
                        <td>Kegiatan</td>
                        <td><?= htmlspecialchars($a['nama_kegiatan']) ?></td>
                        <td><?= htmlspecialchars(rktTanggal($a['jadwal_mulai'])) ?></td>
                        <td><?= htmlspecialchars(rktTanggal($a['jadwal_selesai'])) ?></td>
                        <td><?= htmlspecialchars($a['penanggung_jawab'] ?: '-') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
            <?php if (!$programs): ?><tr><td colspan="6" class="center muted">Belum ada data.</td></tr><?php endif; ?>
        </tbody>
    </table>

    <!-- BAB VII Penanggung Jawab -->
    <h2 data-bab="BAB VII" data-sec="bab7">Penanggung Jawab</h2>
    <table>
        <thead><tr><th>No.</th><th>Cakupan</th><th>Nama</th><th>Penanggung Jawab</th></tr></thead>
        <tbody>
            <?php $n = 0; foreach ($programs as $p): $n++; ?>
                <tr><td class="center"><?= $n ?></td><td>Program</td><td><?= htmlspecialchars($p['nama_program']) ?></td><td><?= htmlspecialchars($p['penanggung_jawab'] ?: '-') ?></td></tr>
                <?php foreach (($activities[(int)$p['id']] ?? []) as $a): $n++; ?>
                    <tr><td class="center"><?= $n ?></td><td>Kegiatan</td><td><?= htmlspecialchars($a['nama_kegiatan']) ?></td><td><?= htmlspecialchars($a['penanggung_jawab'] ?: '-') ?></td></tr>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- BAB VIII Anggaran -->
    <h2 class="page-break" data-bab="BAB VIII" data-sec="bab8">Rencana Anggaran</h2>
    <table>
        <thead><tr><th>No.</th><th>Bidang</th><th>Program</th><th>Estimasi Anggaran Program</th><th>Jumlah Estimasi Kegiatan</th><th>Sumber Dana</th></tr></thead>
        <tbody>
            <?php $n = 0; foreach ($programs as $p): $n++; $acts = $activities[(int)$p['id']] ?? []; $sumAct = 0.0; foreach ($acts as $a) $sumAct += (float)$a['estimasi_biaya']; ?>
                <tr>
                    <td class="center"><?= $n ?></td>
                    <td><?= htmlspecialchars($p['bidang_nama'] ?: '-') ?></td>
                    <td><?= htmlspecialchars($p['nama_program']) ?></td>
                    <td class="right"><?= rktRupiah($p['estimasi_anggaran']) ?></td>
                    <td class="right"><?= rktRupiah($sumAct) ?></td>
                    <td><?= htmlspecialchars($p['sumber_dana'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$programs): ?><tr><td colspan="6" class="center muted">Belum ada data.</td></tr><?php endif; ?>
        </tbody>
        <tfoot>
            <tr><th colspan="3" class="right">Total Estimasi Anggaran Program</th><th class="right"><?= rktRupiah($total_program_anggaran) ?></th><th class="right"><?= rktRupiah($total_activity_anggaran) ?></th><th></th></tr>
        </tfoot>
    </table>
    <p class="note">Nilai di atas adalah estimasi perencanaan, bukan realisasi pengeluaran. Realisasi yang telah dicatat melalui monitoring ditampilkan pada bagian Monitoring dan Evaluasi.</p>
    <?php if (!empty($by_field)): ?>
        <h3>Rekapitulasi per Bidang</h3>
        <table>
            <thead><tr><th>Bidang</th><th>Jumlah Program</th><th>Estimasi Anggaran</th></tr></thead>
            <tbody>
                <?php foreach ($by_field as $bn => $bd): ?>
                    <tr><td><?= htmlspecialchars($bn) ?></td><td class="center"><?= (int)$bd['count'] ?></td><td class="right"><?= rktRupiah($bd['anggaran']) ?></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>

    <!-- BAB IX Monitoring dan Evaluasi -->
    <h2 class="page-break" data-bab="BAB IX" data-sec="bab9">Monitoring dan Evaluasi</h2>
    <p>Monitoring dan evaluasi dilakukan terhadap ketercapaian target program dan kegiatan. Persentase capaian hanya dihitung apabila indikator bersifat kuantitatif dan targetnya jelas. Indikator kualitatif dinilai melalui hasil evaluasi atau penilaian manual.</p>
    <?php if (!$programs): ?><p class="muted">Belum ada data program.</p><?php endif; ?>
    <?php foreach ($programs as $p): ?>
        <h3><?= htmlspecialchars($p['nama_program']) ?></h3>
        <p><strong>Mekanisme monev:</strong> <?= cetak_rkt_nl($p['monitoring_evaluasi']) ?></p>
        <table class="tbl-wide">
            <thead><tr><th>Tanggal</th><th>Cakupan</th><th>Target</th><th>Realisasi</th><th>Capaian</th><th>Status</th><th>Kendala</th><th>Tindak Lanjut</th><th>Output Aktual</th><th>Bukti</th><th>Biaya Realisasi</th><th>Evaluator</th></tr></thead>
            <tbody>
                <?php $rows = $monitoring[(int)$p['id']] ?? []; ?>
                <?php if (!$rows): ?><tr><td colspan="12" class="center muted">Belum ada catatan monitoring.</td></tr><?php endif; ?>
                <?php foreach ($rows as $m): ?>
                    <tr>
                        <td class="sub"><?= htmlspecialchars(rktTanggal($m['tanggal_pelaksanaan'])) ?></td>
                        <td><?= $m['activity_id'] ? 'Kegiatan: ' . htmlspecialchars($m['nama_kegiatan'] ?: '-') : 'Program' ?></td>
                        <td><?= cetak_rkt_nl($m['target']) ?></td>
                        <td><?= cetak_rkt_nl($m['realisasi']) ?></td>
                        <td class="center"><?= ($m['persentase_capaian'] !== null && $m['persentase_capaian'] !== '') ? (float)$m['persentase_capaian'] . '%' : htmlspecialchars($m['penilaian_kualitatif'] ?: '-') ?></td>
                        <td><?= cetak_rkt_status($m['status_pelaksanaan'], $statusOpts) ?></td>
                        <td><?= cetak_rkt_nl($m['kendala']) ?></td>
                        <td><?= cetak_rkt_nl($m['tindak_lanjut']) ?></td>
                        <td><?= cetak_rkt_nl($m['output_aktual']) ?></td>
                        <td><?= cetak_rkt_nl($m['bukti']) ?></td>
                        <td class="right"><?= $m['realisasi_biaya'] !== null ? rktRupiah($m['realisasi_biaya']) : '-' ?></td>
                        <td><?= htmlspecialchars($m['petugas_evaluasi'] ?: '-') ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php endforeach; ?>
    <p><strong>Total realisasi anggaran tercatat:</strong> <?= rktRupiah($total_realisasi) ?> (berdasarkan catatan monitoring level program pada data yang ditampilkan).</p>

    <!-- BAB X Penutup -->
    <h2 data-bab="BAB X" data-sec="bab10">Penutup</h2>
    <p>Rencana Kerja Tahunan ini menjadi acuan pelaksanaan program dan kegiatan madrasah pada tahun <?= (int)$doc['tahun'] ?>. Pelaksanaan dan capaiannya akan dipantau serta dievaluasi secara berkala, dan hasil evaluasi digunakan sebagai bahan penyusunan perbaikan pada tahun berikutnya.</p>

</div>
<script>
(function () {
    'use strict';
    var content = document.getElementById('rkt-content');
    if (!content) return;

    var container = document.createElement('div');
    container.id = 'rkt-paged';
    content.parentNode.insertBefore(container, content.nextSibling);

    var sheets = [];
    var cur = null;

    function newSheet() {
        var sheet = document.createElement('div');
        sheet.className = 'sheet';
        var flow = document.createElement('div');
        flow.className = 'flow';
        var pg = document.createElement('div');
        pg.className = 'pgnum';
        sheet.appendChild(flow);
        sheet.appendChild(pg);
        container.appendChild(sheet);
        cur = { sheet: sheet, flow: flow, pg: pg };
        sheets.push(cur);
        return cur;
    }

    function overflows(flow) {
        return flow.scrollHeight > flow.clientHeight + 1;
    }

    function cloneTableWithHead(table) {
        var t = document.createElement('table');
        if (table.className) t.className = table.className;
        if (table.getAttribute('style')) t.setAttribute('style', table.getAttribute('style'));
        if (table.tHead) t.appendChild(table.tHead.cloneNode(true));
        t.appendChild(document.createElement('tbody'));
        if (table.tFoot) t.appendChild(table.tFoot.cloneNode(true));
        return t;
    }

    function isHeading(el) {
        return !!el && el.nodeType === 1 && /^H[1-6]$/i.test(el.tagName);
    }

    function pullTrailingHeadings(flow) {
        if (!flow) return [];
        var hasNonHeading = false;
        for (var i = 0; i < flow.children.length; i++) {
            if (!isHeading(flow.children[i])) { hasNonHeading = true; break; }
        }
        if (!hasNonHeading) return [];
        var pulled = [];
        while (flow.lastElementChild && isHeading(flow.lastElementChild)) {
            pulled.unshift(flow.removeChild(flow.lastElementChild));
        }
        return pulled;
    }

    function splitTableInto(table, rows) {
        var idx = 0;
        while (idx < rows.length) {
            var t = cloneTableWithHead(table);
            cur.flow.appendChild(t);
            var body = t.tBodies[0];
            while (idx < rows.length) {
                body.appendChild(rows[idx]);
                if (overflows(cur.flow)) {
                    if (body.rows.length > 1) {
                        body.removeChild(rows[idx]);
                        break;
                    }
                    idx++;
                    break;
                }
                idx++;
            }
            if (idx < rows.length) newSheet();
        }
    }

    function appendTable(table) {
        var tbody = table.tBodies[0];
        var rows = tbody ? Array.prototype.slice.call(tbody.rows) : [];

        if (rows.length === 0 || table.classList.contains('avoid-break')) {
            cur.flow.appendChild(table);
            if (!overflows(cur.flow)) return;
            cur.flow.removeChild(table);
            var pulled = pullTrailingHeadings(cur.flow);
            newSheet();
            pulled.forEach(function (h) { cur.flow.appendChild(h); });
            cur.flow.appendChild(table);
            if (overflows(cur.flow)) cur.flow.style.height = 'auto';
            return;
        }

        var t = cloneTableWithHead(table);
        cur.flow.appendChild(t);
        var body = t.tBodies[0];
        body.appendChild(rows[0]);
        if (overflows(cur.flow)) {
            cur.flow.removeChild(t);
            var pulledHeadings = pullTrailingHeadings(cur.flow);
            newSheet();
            pulledHeadings.forEach(function (h) { cur.flow.appendChild(h); });
            splitTableInto(table, rows);
            return;
        }
        var idx = 1;
        while (idx < rows.length) {
            body.appendChild(rows[idx]);
            if (overflows(cur.flow)) {
                body.removeChild(rows[idx]);
                break;
            }
            idx++;
        }
        if (idx < rows.length) {
            newSheet();
            splitTableInto(table, rows.slice(idx));
        }
    }

    Array.prototype.forEach.call(content.querySelectorAll('h3'), function (hd) {
        var t = hd.textContent;
        var m = t.match(/^([A-Za-z0-9]+\.)\s+(.*)$/);
        if (!m) { hd.classList.add('nomk'); return; }
        hd.textContent = '';
        var mk = document.createElement('span');
        mk.className = 'mk';
        mk.textContent = m[1];
        hd.appendChild(mk);
        hd.appendChild(document.createTextNode(m[2]));
    });

    var nodes = Array.prototype.slice.call(content.children);
    newSheet();

    nodes.forEach(function (node) {
        if (node.nodeType !== 1) return;
        var clone = node.cloneNode(true);

        if (clone.classList.contains('page-break') || (clone.tagName === 'H2' && cur.flow.children.length > 0)) {
            newSheet();
            if (clone.classList.contains('page-break')) return;
        }

        if (clone.tagName === 'TABLE') {
            appendTable(clone);
            return;
        }

        cur.flow.appendChild(clone);
        if (!overflows(cur.flow)) return;

        cur.flow.removeChild(clone);
        if (cur.flow.children.length === 0) {
            cur.flow.appendChild(clone);
            cur.flow.style.height = 'auto';
            return;
        }
        var pulled = pullTrailingHeadings(cur.flow);
        newSheet();
        pulled.forEach(function (h) { cur.flow.appendChild(h); });
        cur.flow.appendChild(clone);
        if (overflows(cur.flow)) cur.flow.style.height = 'auto';
    });

    sheets = sheets.filter(function (s) {
        if (s.flow.children.length === 0) {
            if (s.sheet.parentNode) s.sheet.parentNode.removeChild(s.sheet);
            return false;
        }
        return true;
    });

    var roman = ['i','ii','iii','iv','v','vi','vii','viii','ix','x','xi','xii'];
    var babStart = -1;
    for (var i = 0; i < sheets.length; i++) {
        if (sheets[i].flow.querySelector('[data-sec="bab1"]')) { babStart = i; break; }
    }
    if (babStart < 0) babStart = 0;

    sheets.forEach(function (s, i) {
        if (i === 0) { s.pg.textContent = ''; return; }
        if (i < babStart) {
            s.pg.textContent = roman[i] || String(i);
            return;
        }
        s.pg.textContent = String(i - babStart + 1);
    });

    Array.prototype.forEach.call(container.querySelectorAll('.pg[data-toc]'), function (span) {
        var key = span.getAttribute('data-toc');
        var target = container.querySelector('[data-sec="' + key + '"]');
        if (!target) { span.textContent = ''; return; }
        var sheet = target.closest('.sheet');
        if (!sheet) { span.textContent = ''; return; }
        var idx = Array.prototype.indexOf.call(container.children, sheet);
        span.textContent = sheets[idx] ? sheets[idx].pg.textContent : '';
    });

    content.style.display = 'none';
})();
</script>
</body>
</html>
