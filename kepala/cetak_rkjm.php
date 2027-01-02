<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/rkjm_helper.php';

if (session_status() == PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin', 'kepala_madrasah'])) redirect('../login.php');

rkjmEnsureSchema($pdo);
require_once '../config/status_otomatis.php';
statusAutoSyncRkjm($pdo);

$docId = (int)($_GET['doc'] ?? 0);
$doc = rkjmGetDocument($pdo, $docId);
if (!$doc) {
    http_response_code(404);
    echo 'Dokumen RKJM tidak ditemukan.';
    exit;
}

$fields = rkjmFields($pdo);
$years = rkjmYears($doc);
$summary = rkjmSummary($pdo, (int)$doc['id']);
$f_field = (int)($_GET['bidang'] ?? 0);
$f_tahun = (int)($_GET['tahun'] ?? 0);

$where = ['p.document_id = ?'];
$params = [(int)$doc['id']];
if ($f_field > 0) { $where[] = 'p.field_id = ?'; $params[] = $f_field; }
if ($f_tahun > 0) {
    $where[] = "EXISTS (SELECT 1 FROM rkjm_program_targets t WHERE t.program_id = p.id AND t.tahun_kalender = ? AND COALESCE(t.target,'') <> '')";
    $params[] = $f_tahun;
}
$stmt = $pdo->prepare("SELECT p.* FROM rkjm_programs p WHERE " . implode(' AND ', $where) . " ORDER BY p.bidang_nama ASC, p.urutan ASC, p.id ASC");
$stmt->execute($params);
$programs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$ids = array_map(static fn($p) => (int)$p['id'], $programs);
$targets_map = $ids ? rkjmTargetsByProgram($pdo, $ids) : [];

$monitoring_map = [];
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $ms = $pdo->prepare("SELECT * FROM rkjm_monitoring WHERE program_id IN ($in) ORDER BY tahun_kalender ASC, id ASC");
    $ms->execute($ids);
    foreach ($ms->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $monitoring_map[(int)$m['program_id']][] = $m;
    }
}

$statusOpts = rkjmProgramStatusOptions();
$school = getSchoolProfile($pdo);
$nama_kepala = trim((string)($doc['nama_kepala'] ?? ''));
if ($nama_kepala === '') { $nama_kepala = trim((string)($school['nama_kepala'] ?? '')); }
if ($nama_kepala === '') { $nama_kepala = trim((string)($school['kepala_madrasah'] ?? '')); }
$kota = trim((string)($school['kota'] ?? ($school['tempat_jadwal'] ?? '')));
$nama_madrasah = trim((string)($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')));
$kecamatan = trim((string)($doc['kecamatan'] ?? ''));

// Ketua Komite Madrasah (dari tb_komite_madrasah)
$nama_ketua_komite = '';
try {
    $ks = $pdo->query("SELECT nama FROM tb_komite_madrasah WHERE jabatan LIKE '%ketua%' ORDER BY id ASC LIMIT 1");
    $nama_ketua_komite = trim((string)($ks->fetchColumn() ?: ''));
} catch (PDOException $e) {
    $nama_ketua_komite = '';
}

$pengawas_nama = trim((string)($doc['nama_pengawas'] ?? ''));
$nama_yayasan  = trim((string)($school['nama_yayasan'] ?? ''));
$alamat        = trim((string)($school['alamat'] ?? ''));
$email_m       = trim((string)($school['email_madrasah'] ?? ''));
$website_m     = trim((string)($school['website_madrasah'] ?? ''));
$nip_kepala    = trim((string)($school['nip_kepala'] ?? ''));

// Dasar penyusunan default referensial (dipakai hanya bila kolom kosong)
$dasar_default = '<ol>
<li>Undang-Undang Nomor 20 Tahun 2003 tentang Sistem Pendidikan Nasional.</li>
<li>Peraturan Pemerintah Nomor 19 Tahun 2005 jo. PP Nomor 13 Tahun 2015 tentang Standar Nasional Pendidikan.</li>
<li>Peraturan Menteri Agama Nomor 90 Tahun 2013 jo. PMA Nomor 60 Tahun 2015 tentang Penyelenggaraan Pendidikan Madrasah.</li>
<li>Keputusan Menteri Agama Nomor 347 Tahun 2022 tentang Pedoman Implementasi Kurikulum Merdeka pada Madrasah.</li>
<li>Keputusan Direktur Jenderal Pendidikan Islam Nomor 3451 Tahun 2024 tentang Petunjuk Teknis Penyusunan RKJM Madrasah.</li>
<li>Rencana Strategis Kementerian Agama Tahun 2025–2029.</li>
<li>Hasil Evaluasi Diri Madrasah (EDM) Tahun ' . (int)$doc['tahun_awal'] . '.</li>
<li>Rapat Kerja Madrasah dan masukan dari Komite Madrasah sebagai bahan penyusunan program prioritas.</li>
</ol>';

$total_anggaran = 0.0;
$by_field = [];
foreach ($programs as $p) {
    $total_anggaran += (float)$p['estimasi_anggaran'];
    $bn = $p['bidang_nama'] ?: 'Lainnya';
    if (!isset($by_field[$bn])) $by_field[$bn] = ['count' => 0, 'anggaran' => 0.0];
    $by_field[$bn]['count']++;
    $by_field[$bn]['anggaran'] += (float)$p['estimasi_anggaran'];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
<?php $favicon_logo = trim((string)($school_profile['logo'] ?? $school['logo'] ?? '')); if ($favicon_logo !== ''): ?><link rel="icon" href="../assets/img/<?= htmlspecialchars(basename($favicon_logo)) ?>">
<?php endif; ?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>RKJM <?= (int)$doc['tahun_awal'] ?>–<?= (int)$doc['tahun_akhir'] ?> - <?= htmlspecialchars($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')) ?></title>
<style>
@page { size: 215mm 330mm; margin: 0; }
:root { --cx: 0.62cm; }
* { box-sizing: border-box; }
body { font-family: Arial, Helvetica, sans-serif; color:#111; font-size:12pt; line-height:1.6; margin:0; background:#f5f6f8; }
.sheet { background:#fff; width:215mm; height:330mm; margin:0 auto; padding:15mm; position:relative; box-shadow:0 0 10px rgba(0,0,0,.08); overflow:hidden; }
.sheet .flow { height:300mm; overflow:hidden; }
.sheet .pgnum { position:absolute; bottom:8mm; right:15mm; text-align:right; font-size:11pt; color:#333; }
h1,h2,h3,h4 { font-family: Arial, Helvetica, sans-serif; margin:0 0 8px; }
h1 { font-size:20pt; text-align:center; }
h2 { font-size:14pt; font-weight:bold; text-align:center; text-transform:uppercase; letter-spacing:.4px; margin:26px 0 20px; }
h2 + p, h2 + table, h2 + .toc, h2 + .rich-text, h2 + h3 { margin-top:16px !important; padding-top:8px; }
h3 + p, h3 + table, h3 + .toc, h3 + .rich-text { margin-top:12px !important; padding-top:6px; }
.sheet > h2 + .toc { padding-top:12px; }
h2[data-bab]::before { content: attr(data-bab); display:block; margin-bottom:6px; }
h3 { font-size:12pt; margin:18px 0 6px; }
h3 .mk { display:inline-block; width:var(--cx); }
h3.nomk { padding-left:var(--cx); }
p { margin:6px 0 6px var(--cx); text-align:justify; text-indent:1.25cm; }
.sign p, .sign td, .toc p, .sign td p { text-indent:0; }
ol, ul { margin:6px 0 6px var(--cx); padding:0; list-style:none; counter-reset:cxli; }
li { margin:3px 0; text-align:justify; position:relative; padding-left:var(--cx); }
ol > li { counter-increment:cxli; }
ol > li::before { content: counter(cxli) "."; position:absolute; left:0; top:0; width:var(--cx); }
table { width:100%; border-collapse:collapse; font-size:12pt; margin:10px 0 14px var(--cx); max-width:calc(100% - var(--cx)); }
th,td { border:1px solid #333; padding:4px 6px; vertical-align:top; }
th { background:#e9e9e9; text-align:center; }
tbody th { text-align:left; }
.center { text-align:center; }
.right { text-align:right; }
.muted { color:#555; }
.cover { text-align:center; padding:0; page-break-after:always; height:295mm; display:flex; flex-direction:column; justify-content:space-between; align-items:center; }
.cover-head { width:100%; }
.cover-logo { flex:1 1 auto; display:flex; flex-direction:column; align-items:center; justify-content:center; width:100%; gap:10px; position:relative; }
.cover-madrasah { position:absolute; top:0; left:0; font-size:20pt; font-weight:bold; text-transform:uppercase; letter-spacing:.3px; width:100%; }
.cover-foot { width:100%; }
.cover .logo { display:block; margin:0 auto; max-height:240px; max-width:70%; width:auto; height:auto; object-fit:contain; }
.cover h1 { font-size:20pt; letter-spacing:.3px; margin-bottom:6px; text-align:center; width:100%; white-space:nowrap; }
.cover h2 { border:none; font-size:16pt; margin:0 0 6px; text-align:center; width:100%; }
.cover .periode { font-size:15pt; font-weight:bold; margin:14px 0 4px; width:100%; }
.cover .yayasan { font-size:12pt; margin-bottom:6px; width:100%; }
.cover .instansi { font-size:14pt; font-weight:bold; width:100%; text-transform:uppercase; letter-spacing:.5px; }
.cover .alamat { font-size:11pt; margin-top:4px; width:100%; }
.page-break { page-break-before:always; }
.sign { margin-top:26px; margin-left:0 !important; max-width:100% !important; width:100%; }
.sign td { border:none; text-align:center; padding:4px 6px; vertical-align:middle; }
.sign .space { height:80px; }
.sign strong { text-decoration:underline; }
.toolbar { max-width:215mm; margin:0 auto 8px; display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; padding:8px 0; }
.toolbar button, .toolbar a { font-family:Arial, sans-serif; font-size:12px; padding:7px 14px; border-radius:6px; border:1px solid #333; background:#fff; cursor:pointer; text-decoration:none; color:#111; }
.toolbar .primary { background:#3b5bdb; border-color:#3b5bdb; color:#fff; }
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
if (!function_exists('cetak_rkjm_rich')) {
    function cetak_rkjm_rich(?string $value, string $fallback = '-'): string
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
}
?>
<?php $logo = trim((string)($school['logo'] ?? '')); $logoPath = $logo !== '' ? '../assets/img/' . basename($logo) : ''; ?>
<div class="toolbar">
    <form method="GET" class="d-flex flex-wrap" style="gap:6px;align-items:center">
        <input type="hidden" name="doc" value="<?= (int)$doc['id'] ?>">
        <select name="bidang" class="form-control form-control-sm" style="width:auto">
            <option value="">Semua Bidang</option>
            <?php foreach ($fields as $f): ?>
                <option value="<?= (int)$f['id'] ?>" <?= $f_field === (int)$f['id'] ? 'selected' : '' ?>><?= htmlspecialchars($f['nama']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="tahun" class="form-control form-control-sm" style="width:auto">
            <option value="">Semua Tahun</option>
            <?php foreach ($years as $tk => $th): ?>
                <option value="<?= (int)$th ?>" <?= $f_tahun === (int)$th ? 'selected' : '' ?>>Tahun <?= (int)$tk ?> (<?= (int)$th ?>)</option>
            <?php endforeach; ?>
        </select>
        <button type="submit" class="btn btn-sm btn-light">Terapkan Filter</button>
    </form>
    <a href="rkjm.php?doc=<?= (int)$doc['id'] ?>">Kembali ke RKJM</a>
    <button type="button" class="primary" onclick="window.print()">Cetak / Simpan PDF</button>
</div>
<div id="rkjm-content">

    <!-- 1. Sampul -->
    <div class="cover">
        <div class="cover-head">
            <h1>RENCANA KERJA JANGKA MENENGAH</h1>
            <h2>(RKJM)</h2>
            <div class="periode">TAHUN AJARAN <?= (int)$doc['tahun_awal'] ?>/<?= (int)$doc['tahun_awal'] + 1 ?> s.d. <?= (int)$doc['tahun_akhir'] ?>/<?= (int)$doc['tahun_akhir'] + 1 ?></div>
        </div>
        <div class="cover-logo">
            <div class="cover-madrasah"><?= htmlspecialchars($nama_madrasah) ?></div>
            <?php if ($logoPath && is_file(__DIR__ . '/' . $logoPath)): ?>
                <img src="<?= htmlspecialchars($logoPath) ?>" alt="Logo" class="logo">
            <?php endif; ?>
        </div>
        <div class="cover-foot">
            <?php if ($nama_yayasan !== ''): ?>
                <div class="yayasan"><?= htmlspecialchars($nama_yayasan) ?></div>
            <?php endif; ?>
            <div class="instansi"><?= htmlspecialchars($nama_madrasah) ?></div>
            <div class="alamat"><?= htmlspecialchars($alamat) ?></div>
            <?php if ($kota !== ''): ?><div class="alamat"><?= htmlspecialchars($kota) ?></div><?php endif; ?>
        </div>
    </div>

    <!-- 2. Lembar Pengesahan -->
    <h2 data-sec="lembar-pengesahan">Lembar Pengesahan</h2>
    <p>Setelah mendapat pertimbangan dan persetujuan dari Komite Madrasah dan Pengawas Madrasah Kecamatan <?= htmlspecialchars($kecamatan !== '' ? $kecamatan : '....................') ?>, maka Rencana Kerja Jangka Menengah (RKJM) ini mulai diberlakukan pada Tahun Ajaran <?= (int)$doc['tahun_awal'] ?>/<?= (int)$doc['tahun_awal'] + 1 ?>.</p>
    <p style="text-align:right;margin-top:14px"><?= htmlspecialchars($kota !== '' ? $kota : '....................') ?>, <?= $doc['tanggal_penyusunan'] ? htmlspecialchars(date('d F Y', strtotime($doc['tanggal_penyusunan']))) : '........................' ?></p>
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
        echo $kp !== '' ? cetak_rkjm_rich($kp) : '<p>Puji syukur ke hadirat Tuhan Yang Maha Esa atas terselesaikannya Rencana Kerja Jangka Menengah (RKJM) ' . htmlspecialchars($nama_madrasah) . ' periode ' . (int)$doc['tahun_awal'] . '–' . (int)$doc['tahun_akhir'] . '. Dokumen ini disusun sebagai arah pengembangan madrasah selama empat tahun ke depan.</p><p>Ucapan terima kasih disampaikan kepada seluruh pihak yang telah mendukung penyusunan dokumen ini. Semoga RKJM ini bermanfaat bagi pengembangan madrasah.</p>';
    ?></div>

    <!-- 4. Daftar Isi -->
    <h2 data-sec="daftar-isi">Daftar Isi</h2>
    <div class="toc">
        <div class="lvl1"><span class="txt">Lembar Pengesahan</span><span class="dots"></span><span class="pg" data-toc="lembar-pengesahan"></span></div>
        <div class="lvl1"><span class="txt">Kata Pengantar</span><span class="dots"></span><span class="pg" data-toc="kata-pengantar"></span></div>
        <div class="lvl1"><span class="txt">Daftar Isi</span><span class="dots"></span><span class="pg" data-toc="daftar-isi"></span></div>
        <div class="lvl1"><span class="txt">Profil Madrasah</span><span class="dots"></span><span class="pg" data-toc="profil-madrasah"></span></div>
        <div class="lvl1"><span class="txt">BAB I &mdash; PENDAHULUAN</span><span class="dots"></span><span class="pg" data-toc="bab1"></span></div>
        <div class="lvl2"><span class="txt">A. Latar Belakang</span><span class="dots"></span><span class="pg" data-toc="bab1a"></span></div>
        <div class="lvl2"><span class="txt">B. Landasan Hukum</span><span class="dots"></span><span class="pg" data-toc="bab1b"></span></div>
        <div class="lvl2"><span class="txt">C. Maksud dan Tujuan</span><span class="dots"></span><span class="pg" data-toc="bab1c"></span></div>
        <div class="lvl2"><span class="txt">D. Profil Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab1d"></span></div>
        <div class="lvl1"><span class="txt">BAB II &mdash; VISI MISI DAN TUJUAN MADRASAH</span><span class="dots"></span><span class="pg" data-toc="bab2"></span></div>
        <div class="lvl2"><span class="txt">A. Visi Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab2a"></span></div>
        <div class="lvl2"><span class="txt">B. Misi Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab2b"></span></div>
        <div class="lvl2"><span class="txt">C. Tujuan Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab2c"></span></div>
        <div class="lvl1"><span class="txt">BAB III &mdash; ANALISIS KEBUTUHAN DAN PRIORITAS PENGEMBANGAN</span><span class="dots"></span><span class="pg" data-toc="bab3"></span></div>
        <div class="lvl1"><span class="txt">BAB IV &mdash; RENCANA KERJA EMPAT TAHUN</span><span class="dots"></span><span class="pg" data-toc="bab4"></span></div>
        <div class="lvl1"><span class="txt">BAB V &mdash; RINCIAN PROGRAM PER BIDANG</span><span class="dots"></span><span class="pg" data-toc="bab5"></span></div>
        <div class="lvl1"><span class="txt">BAB VI &mdash; RENCANA PEMBIAYAAN</span><span class="dots"></span><span class="pg" data-toc="bab6"></span></div>
        <div class="lvl1"><span class="txt">BAB VII &mdash; MEKANISME MONITORING DAN EVALUASI</span><span class="dots"></span><span class="pg" data-toc="bab7"></span></div>
        <div class="lvl1"><span class="txt">BAB VIII &mdash; PENUTUP</span><span class="dots"></span><span class="pg" data-toc="bab8"></span></div>
    </div>

    <!-- 5. Profil Madrasah -->
    <h2 data-sec="profil-madrasah">Profil Madrasah</h2>
    <?php
    $kondisi = trim((string)($doc['kondisi_awal'] ?? ''));
    if ($kondisi !== ''): ?>
        <div class="rich-text"><?= cetak_rkjm_rich($kondisi) ?></div>
    <?php else: ?>
        <table>
            <tr><th style="width:32%">Nama Madrasah</th><td><?= htmlspecialchars($nama_madrasah) ?></td></tr>
            <?php if ($nama_yayasan !== ''): ?>
            <tr><th>Yayasan / Penyelenggara</th><td><?= htmlspecialchars($nama_yayasan) ?></td></tr>
            <?php endif; ?>
            <tr><th>Alamat Lengkap</th><td><?= htmlspecialchars($alamat ?: '-') ?></td></tr>
            <?php if ($email_m !== ''): ?><tr><th>Email</th><td><?= htmlspecialchars($email_m) ?></td></tr><?php endif; ?>
            <?php if ($website_m !== ''): ?><tr><th>Website</th><td><?= htmlspecialchars($website_m) ?></td></tr><?php endif; ?>
            <tr><th>Kepala Madrasah</th><td><?= htmlspecialchars($nama_kepala ?: '-') ?></td></tr>
            <tr><th>Tahun Ajaran</th><td><?= htmlspecialchars($school['tahun_ajaran'] ?? '-') ?></td></tr>
        </table>
        <p class="muted" style="font-size:9pt;font-style:italic">* Isi narasi profil madrasah melalui menu Pengaturan RKJM → Kondisi Awal / Profil Singkat Madrasah.</p>
    <?php endif; ?>

    <!-- BAB I Pendahuluan -->
    <h2 data-bab="BAB I" data-sec="bab1">Pendahuluan</h2>
    <h3 data-sec="bab1a">A. Latar Belakang</h3>
    <div class="rich-text"><?php
        $lb = trim((string)($doc['latar_belakang'] ?? ''));
        echo $lb !== '' ? cetak_rkjm_rich($lb) : '<p>Rencana Kerja Jangka Menengah (RKJM) merupakan dokumen perencanaan strategis ' . htmlspecialchars($nama_madrasah) . ' yang memuat arah pengembangan dan program prioritas selama empat tahun, yakni periode ' . (int)$doc['tahun_awal'] . '–' . (int)$doc['tahun_akhir'] . '. RKJM disusun berdasarkan hasil Evaluasi Diri Madrasah (EDM), analisis kekuatan dan kelemahan internal, serta peluang dan tantangan eksternal yang dihadapi madrasah dalam mewujudkan pendidikan berkualitas bagi peserta didik.</p><p>Penyusunan RKJM berpijak pada amanat peraturan perundang-undangan yang berlaku. Dokumen ini menjadi acuan utama dalam penyusunan Rencana Kerja Tahunan (RKT) dan Rencana Kegiatan dan Anggaran Madrasah (RKAM), sehingga setiap kegiatan yang direncanakan dapat terukur, terarah, dan dapat dipertanggungjawabkan kepada seluruh pemangku kepentingan.</p><p>Program-program yang tercantum disusun secara partisipatif melalui rapat kerja yang melibatkan seluruh komponen madrasah, mulai dari pimpinan, pendidik, tenaga kependidikan, hingga Komite Madrasah sebagai representasi orang tua dan masyarakat.</p>';
    ?></div>
    <h3 data-sec="bab1b">B. Landasan Hukum</h3>
    <div class="rich-text"><?php
        $ds = trim((string)($doc['dasar_penyusunan'] ?? ''));
        echo $ds !== '' ? cetak_rkjm_rich($ds) : $dasar_default;
    ?></div>
    <h3 data-sec="bab1c">C. Maksud dan Tujuan</h3>
    <p>RKJM disusun dengan maksud memberikan arah dan pedoman pengembangan madrasah selama periode <?= (int)$doc['tahun_awal'] ?>–<?= (int)$doc['tahun_akhir'] ?>. Tujuannya adalah:</p>
    <ol>
        <li>Memberikan arah dan prioritas pengembangan madrasah selama empat tahun.</li>
        <li>Menjadi acuan penyusunan Rencana Kerja Tahunan (RKT) dan Rencana Kegiatan dan Anggaran Madrasah (RKAM).</li>
        <li>Menjamin keselarasan program dengan visi, misi, dan tujuan madrasah.</li>
        <li>Meningkatkan akuntabilitas pengelolaan program dan anggaran madrasah.</li>
    </ol>
    <h3 data-sec="bab1d">D. Profil Madrasah</h3>
    <?php
    $kondisi = trim((string)($doc['kondisi_awal'] ?? ''));
    if ($kondisi !== ''): ?>
        <div class="rich-text"><?= cetak_rkjm_rich($kondisi) ?></div>
    <?php else: ?>
        <p><?= htmlspecialchars($nama_madrasah) ?> beralamat di <?= htmlspecialchars($alamat ?: '-') ?><?= $kota !== '' ? ', ' . htmlspecialchars($kota) : '' ?>. Kepala Madrasah: <?= htmlspecialchars($nama_kepala ?: '-') ?>.</p>
    <?php endif; ?>

    <!-- BAB II Visi, Misi, Tujuan -->
    <h2 data-bab="BAB II" data-sec="bab2">Visi Misi dan Tujuan Madrasah</h2>
    <h3 data-sec="bab2a">A. Visi Madrasah</h3>
    <div class="rich-text"><?= cetak_rkjm_rich($doc['visi'] ?? '') ?></div>
    <h3 data-sec="bab2b">B. Misi Madrasah</h3>
    <div class="rich-text"><?= cetak_rkjm_rich($doc['misi'] ?? '') ?></div>
    <h3 data-sec="bab2c">C. Tujuan Madrasah</h3>
    <div class="rich-text"><?= cetak_rkjm_rich($doc['tujuan_pengembangan'] ?? '') ?></div>

    <!-- BAB III Analisis kebutuhan -->
    <h2 data-bab="BAB III" data-sec="bab3">Analisis Kebutuhan dan Prioritas Pengembangan</h2>
    <p>Program disusun berdasarkan bidang pengembangan berikut. Jumlah dan anggaran dihitung dari data program pada dokumen ini.</p>
    <table>
        <thead><tr><th>No.</th><th>Bidang Pengembangan</th><th>Jumlah Program</th><th>Estimasi Anggaran</th></tr></thead>
        <tbody>
            <?php $i = 0; foreach ($by_field as $bn => $agg): $i++; ?>
                <tr><td class="center"><?= $i ?></td><td><?= htmlspecialchars($bn) ?></td><td class="center"><?= (int)$agg['count'] ?></td><td class="right"><?= rkjmRupiah($agg['anggaran']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$by_field): ?><tr><td colspan="4" class="center muted">Belum ada program.</td></tr><?php endif; ?>
            <tr><th colspan="2">Total</th><th><?= (int)count($programs) ?></th><th class="right"><?= rkjmRupiah($total_anggaran) ?></th></tr>
        </tbody>
    </table>

    <!-- 7. Rencana kerja empat tahun -->
    <h2 data-bab="BAB IV" data-sec="bab4">Rencana Kerja Empat Tahun</h2>
    <table>
        <thead>
            <tr>
                <th style="width:30px">No.</th>
                <th>Program</th>
                <?php foreach ($years as $tk => $th): ?><th>Tahun <?= (int)$tk ?><br>(<?= (int)$th ?>)</th><?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (!$programs): ?><tr><td colspan="<?= 2 + count($years) ?>" class="center muted">Belum ada program.</td></tr><?php endif; ?>
            <?php foreach ($programs as $idx => $p): ?>
                <tr>
                    <td class="center"><?= $idx + 1 ?></td>
                    <td><?= htmlspecialchars($p['nama_program']) ?></td>
                    <?php foreach ($years as $tk => $th): ?>
                        <td><?= htmlspecialchars($targets_map[(int)$p['id']][$tk]['target'] ?? '-') ?></td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>

    <!-- 8 & 9. Rincian per bidang -->
    <h2 class="page-break" data-bab="BAB V" data-sec="bab5">Rincian Program per Bidang</h2>
    <?php foreach ($by_field as $bn => $agg): ?>
        <h3><?= htmlspecialchars($bn) ?></h3>
        <?php foreach ($programs as $p): if (($p['bidang_nama'] ?: 'Lainnya') !== $bn) continue; ?>
            <table>
                <tr><th style="width:28%">Kode / Nama Program</th><td><strong><?= htmlspecialchars($p['kode_program'] ?: '-') ?></strong> — <?= htmlspecialchars($p['nama_program']) ?></td></tr>
                <tr><th>Kondisi Awal</th><td style="white-space:pre-line"><?= htmlspecialchars($p['kondisi_awal'] ?: '-') ?></td></tr>
                <tr><th>Permasalahan</th><td style="white-space:pre-line"><?= htmlspecialchars($p['permasalahan'] ?: '-') ?></td></tr>
                <tr><th>Tujuan / Sasaran</th><td style="white-space:pre-line"><?= htmlspecialchars($p['tujuan'] ?: '-') ?><?= !empty($p['sasaran']) ? "\nSasaran: " . htmlspecialchars($p['sasaran']) : '' ?></td></tr>
                <tr><th>Indikator Keberhasilan</th><td style="white-space:pre-line"><?= htmlspecialchars($p['indikator'] ?: '-') ?></td></tr>
                <tr><th>Target Akhir</th><td style="white-space:pre-line"><?= htmlspecialchars($p['target_akhir'] ?: '-') ?></td></tr>
                <tr><th>Kegiatan Utama</th><td style="white-space:pre-line"><?= htmlspecialchars($p['kegiatan_utama'] ?: '-') ?></td></tr>
                <tr><th>Target Tahunan</th><td>
                    <?php foreach ($years as $tk => $th): ?>
                        <div><strong>Tahun <?= (int)$tk ?> (<?= (int)$th ?>):</strong> <?= htmlspecialchars($targets_map[(int)$p['id']][$tk]['target'] ?? '-') ?></div>
                    <?php endforeach; ?>
                </td></tr>
                <tr><th>Penanggung Jawab</th><td><?= htmlspecialchars($p['penanggung_jawab'] ?: '-') ?></td></tr>
                <tr><th>Estimasi Anggaran / Sumber</th><td><?= rkjmRupiah($p['estimasi_anggaran']) ?> — <?= htmlspecialchars($p['sumber_dana'] ?: '-') ?></td></tr>
                <tr><th>Dokumen/Bukti</th><td><?= htmlspecialchars($p['dokumen_bukti'] ?: '-') ?></td></tr>
                <tr><th>Monitoring dan Evaluasi</th><td><?= htmlspecialchars($p['monitoring_evaluasi'] ?: '-') ?></td></tr>
                <tr><th>Status</th><td><?= htmlspecialchars($statusOpts[$p['status']] ?? $p['status']) ?></td></tr>
                <?php if (!empty($monitoring_map[(int)$p['id']])): ?>
                <tr><th>Catatan Monitoring</th><td>
                    <?php foreach ($monitoring_map[(int)$p['id']] as $m): ?>
                        <div style="margin-bottom:4px">
                            <strong><?= htmlspecialchars((string)$m['tahun_kalender']) ?>:</strong>
                            <?= htmlspecialchars($statusOpts[$m['status_pelaksanaan']] ?? $m['status_pelaksanaan']) ?>
                            <?php if ($m['persentase_capaian'] !== null): ?> — <strong><?= htmlspecialchars((string)$m['persentase_capaian']) ?>%</strong><?php elseif (!empty($m['penilaian_kualitatif'])): ?> — <?= htmlspecialchars($m['penilaian_kualitatif']) ?><?php endif; ?>
                            <?php if (!empty($m['realisasi'])): ?><br>Realisasi: <?= htmlspecialchars($m['realisasi']) ?><?php endif; ?>
                            <?php if (!empty($m['kendala'])): ?><br>Kendala: <?= htmlspecialchars($m['kendala']) ?><?php endif; ?>
                            <?php if (!empty($m['tindak_lanjut'])): ?><br>Tindak lanjut: <?= htmlspecialchars($m['tindak_lanjut']) ?><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </td></tr>
                <?php endif; ?>
                <tr><th>Catatan Tambahan</th><td style="white-space:pre-line"><?= htmlspecialchars($p['catatan'] ?: '-') ?></td></tr>
            </table>
        <?php endforeach; ?>
    <?php endforeach; ?>

    <!-- 10. Rencana pembiayaan -->
    <h2 data-bab="BAB VI" data-sec="bab6">Rencana Pembiayaan</h2>
    <table>
        <thead><tr><th>No.</th><th>Program</th><th>Tahun Mulai</th><th>Estimasi Anggaran</th><th>Sumber Dana</th></tr></thead>
        <tbody>
            <?php foreach ($programs as $idx => $p): ?>
                <?php
                $startYear = '-';
                foreach ($years as $tk => $th) {
                    if (!empty($targets_map[(int)$p['id']][$tk]['target'])) { $startYear = (string)$th; break; }
                }
                ?>
                <tr>
                    <td class="center"><?= $idx + 1 ?></td>
                    <td><?= htmlspecialchars($p['nama_program']) ?></td>
                    <td class="center"><?= htmlspecialchars($startYear) ?></td>
                    <td class="right"><?= rkjmRupiah($p['estimasi_anggaran']) ?></td>
                    <td><?= htmlspecialchars($p['sumber_dana'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$programs): ?><tr><td colspan="5" class="center muted">Belum ada program.</td></tr><?php endif; ?>
            <tr><th colspan="3">Total</th><th class="right"><?= rkjmRupiah($total_anggaran) ?></th><th></th></tr>
        </tbody>
    </table>

    <!-- 11. Monev -->
    <h2 data-bab="BAB VII" data-sec="bab7">Mekanisme Monitoring dan Evaluasi</h2>
    <p>Monitoring dilaksanakan secara berkala terhadap capaian target tahunan setiap program. Evaluasi dilakukan minimal dua kali dalam satu tahun melalui rapat tim pengembang madrasah. Hasil evaluasi dicatat pada menu RKJM, meliputi realisasi, kendala, tindak lanjut, serta status pelaksanaan program. Indikator kualitatif dinilai secara manual, sedangkan indikator kuantitatif dapat dihitung persentase capaiannya.</p>

    <!-- 12. Penutup -->
    <h2 data-bab="BAB VIII" data-sec="bab8">Penutup</h2>
    <p>RKJM ini menjadi acuan penyusunan rencana kerja tahunan dan pengelolaan anggaran madrasah. Seluruh program bersifat dinamis dan dapat disesuaikan dengan kondisi, kemampuan anggaran, serta prioritas pengembangan madrasah.</p>
</div>
<script>
(function () {
    'use strict';
    var content = document.getElementById('rkjm-content');
    if (!content) return;

    var container = document.createElement('div');
    container.id = 'rkjm-paged';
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

    // Judul sub: pisahkan penanda "A." ke kotak tetap agar teks sejajar judul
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
