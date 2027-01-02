<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/program_kerja_master.php';
require_once '../config/program_kerja_rkjm.php';
require_once '../config/proker_dokumen.php';

if (session_status() == PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin', 'kepala_madrasah'])) redirect('../login.php');

prokerRkjmEnsureSchema($pdo);
require_once '../config/status_otomatis.php';
statusAutoSyncProker($pdo);

$school = getSchoolProfile($pdo);
$nama_madrasah = trim((string)($school['nama_madrasah'] ?? 'Madrasah'));
$nama_yayasan  = trim((string)($school['nama_yayasan'] ?? ''));
$alamat        = trim((string)($school['alamat'] ?? ''));
$email_m       = trim((string)($school['email_madrasah'] ?? ''));
$website_m     = trim((string)($school['website_madrasah'] ?? ''));
$nsm           = trim((string)($school['nsm'] ?? ''));
$npsn          = trim((string)($school['npsn'] ?? ''));
// Kepala madrasah diturunkan getSchoolProfile() dari jabatan guru (sinkron otomatis).
$nama_kepala = trim((string)($school['nama_kepala'] ?? ($school['kepala_madrasah'] ?? '')));
$nip_kepala    = trim((string)($school['nip_kepala'] ?? ''));
$tahun_ajaran  = trim((string)($school['tahun_ajaran'] ?? (date('Y') . '/' . (date('Y') + 1))));
$tahun_awal_berjalan = (int)preg_replace('/[^0-9].*/', '', $tahun_ajaran);
$tahun_ajaran_sebelumnya = $tahun_awal_berjalan > 0 ? ($tahun_awal_berjalan - 1) . '/' . $tahun_awal_berjalan : '';
$semester      = trim((string)($school['semester'] ?? ''));
$kota          = trim((string)($school['kota'] ?? ($school['tempat_jadwal'] ?? '')));
$logo          = trim((string)($school['logo'] ?? ''));
$logo_path     = $logo !== '' ? '../assets/img/' . basename($logo) : '';

// Nama ketua komite madrasah (sama dengan RKJM/RKT).
$nama_ketua_komite = '';
try {
    $ks = $pdo->query("SELECT nama FROM tb_komite_madrasah WHERE jabatan LIKE '%ketua%' ORDER BY id ASC LIMIT 1");
    $nama_ketua_komite = trim((string)($ks->fetchColumn() ?: ''));
} catch (Throwable $e) {
    $nama_ketua_komite = '';
}

// Dokumen PKM (pengaturan cetak) + sumber jatuh ke dokumen ini bila ada.
pkmEnsureSchema($pdo);
$pkm_doc = pkmGetDocument($pdo, $tahun_ajaran);
$pkm_own = $pkm_doc;
$pk_kota = $kota; // nama kota tetap dari profil

// Dokumen RKJM acuan (visi/misi/tujuan/dasar penyusunan/identitas).
$rkjm_doc = null;
try {
    $rd = $pdo->query("SELECT * FROM rkjm_documents ORDER BY tahun_awal DESC, id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($rd) $rkjm_doc = $rd;
} catch (Throwable $e) {
    $rkjm_doc = null;
}

$prokerEnsureMaster = true;
$komponen_list = prokerGetKomponenList($pdo);

// ---- Filter (sama seperti halaman program_kerja.php) ----
$status_opts = ['belum_terlaksana' => 'Belum Terlaksana', 'proses' => 'Proses', 'terlaksana' => 'Terlaksana'];
$komp = (int)($_GET['komponen'] ?? 0);
$st = trim((string)($_GET['status'] ?? ''));
if (!isset($status_opts[$st])) $st = '';

$where = [];
$params = [];
if ($komp >= 1) { $where[] = "komponen = ?"; $params[] = $komp; }
if ($st !== '') { $where[] = "status = ?"; $params[] = $st; }
$rows = [];
try {
    if ($where) {
        $stmt = $pdo->prepare("SELECT * FROM tb_program_kerja WHERE " . implode(' AND ', $where) . " ORDER BY komponen ASC, id ASC");
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $rows = $pdo->query("SELECT * FROM tb_program_kerja ORDER BY komponen ASC, id ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $rows = [];
}

// Data program tahun ajaran sebelumnya untuk BAB III.A. Jangan gunakan data tahun berjalan.
$previous_rows = [];
try {
    if ($tahun_ajaran_sebelumnya !== '') {
        $previous_stmt = $pdo->prepare("SELECT * FROM tb_program_kerja WHERE tahun_ajaran = ? ORDER BY komponen ASC, id ASC");
        $previous_stmt->execute([$tahun_ajaran_sebelumnya]);
        $previous_rows = $previous_stmt->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {
    $previous_rows = [];
}
$previous_count_by_status = ['belum_terlaksana' => 0, 'proses' => 0, 'terlaksana' => 0];
foreach ($previous_rows as $previous_row) {
    $previous_status = (string)($previous_row['status'] ?? 'belum_terlaksana');
    if (isset($previous_count_by_status[$previous_status])) $previous_count_by_status[$previous_status]++;
}

// Waktu / rentang
function cetak_pk_waktu(?string $mulai, ?string $selesai, ?string $waktu): string
{
    $w = '-';
    if (!empty($mulai)) {
        $w = date('d-m-Y', strtotime($mulai));
        if (!empty($selesai)) $w .= ' s/d ' . date('d-m-Y', strtotime($selesai));
    } elseif ($w === '-' && !empty($waktu)) {
        $w = (string)$waktu;
    }
    return $w;
}

function cetak_pk_nl(?string $text): string
{
    $text = trim((string)$text);
    return $text === '' ? '-' : nl2br(htmlspecialchars($text));
}

function cetak_pk_rich(?string $value, string $fallback = '-'): string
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

// Rekap per komponen
$by_komp = [];
$total_anggaran = 0.0;
$count_by_status = ['belum_terlaksana' => 0, 'proses' => 0, 'terlaksana' => 0];
foreach ($rows as $r) {
    $k = (int)$r['komponen'];
    if (!isset($by_komp[$k])) $by_komp[$k] = ['count' => 0, 'anggaran' => 0.0];
    $by_komp[$k]['count']++;
    $by_komp[$k]['anggaran'] += (float)$r['anggaran'];
    $total_anggaran += (float)$r['anggaran'];
    if (isset($count_by_status[$r['status']])) $count_by_status[$r['status']]++;
}

// Kata pengantar / latar belakang / dasar: pakai dokumen PKM, fallback template contoh PKM
// (bukan narasi RKJM agar tidak ada nuansa RKJM/RKT pada dokumen PKM).
if (!function_exists('pk_text')) {
    function pk_text(?array $pkm, ?array $rkjm, string $field, ?array $profil = null, string $tahun_ajaran = ''): string
    {
        $v = trim((string)($pkm[$field] ?? ''));
        if ($v === '') $v = trim((string)(pkmDefaultNarasi($field, $profil, $tahun_ajaran) ?? ''));
        return $v;
    }
}

// Profil Pendidik & Tenaga Kependidikan
$guru_rows = [];
try { $guru_rows = $pdo->query("SELECT nama_guru, jenis_kelamin, pendidikan, jabatan, mengajar FROM tb_guru ORDER BY nama_guru ASC")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $guru_rows = []; }
// Profil Peserta Didik
$siswa_rows = [];
try { $siswa_rows = $pdo->query("SELECT nama_siswa, nisn, jenis_kelamin, id_kelas FROM tb_siswa ORDER BY nama_siswa ASC")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $siswa_rows = []; }
$arsip_peserta = [];
foreach ($siswa_rows as $s) {
    $kk = (int)($s['id_kelas'] ?? 0);
    if (!isset($arsip_peserta[$kk])) $arsip_peserta[$kk] = 0;
    if (strcasecmp((string)$s['jenis_kelamin'], 'L') === 0) $arsip_peserta[$kk] += 1;
    else $arsip_peserta[$kk] += 100000;
}
$rombel_rows = [];
try { $rombel_rows = $pdo->query("SELECT id_kelas, nama_kelas, wali_kelas FROM tb_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $rombel_rows = []; }

// Sarana & Prasarana
$inventaris_rows = [];
try { $inventaris_rows = $pdo->query("SELECT i.nama_inventaris, i.jumlah, i.kondisi, i.status, c.nama_kategori
    FROM tb_inventaris i
    LEFT JOIN tb_kategori_inventaris c ON c.id = i.id_kategori
    ORDER BY i.nama_inventaris ASC")->fetchAll(PDO::FETCH_ASSOC); } catch (Throwable $e) { $inventaris_rows = []; }

// Sumber pembiayaan (grup berdasarkan sumber_dana)
$sumber_pembiayaan = [];
foreach ($rows as $r) {
    $src = trim((string)($r['sumber_dana'] ?? ''));
    if ($src === '') continue;
    if (!isset($sumber_pembiayaan[$src])) $sumber_pembiayaan[$src] = ['jumlah' => 1, 'anggaran' => 0.0];
    $sumber_pembiayaan[$src]['jumlah']++;
    $sumber_pembiayaan[$src]['anggaran'] += (float)$r['anggaran'];
}

// Pemetaan komponen -> 8 bidang program kerja (BAB IV)
$bidang_map = [
    'Kurikulum dan Pembelajaran' => [2],
    'Kesiswaan' => [3],
    'Pendidik dan Tenaga Kependidikan' => [4],
    'Sarana dan Prasarana' => [6],
    'Keuangan dan Pembiayaan' => [5],
    'Hubungan Masyarakat dan Kemitraan' => [9, 14],
    'Tata Kelola dan Administrasi Madrasah' => [1, 7],
    'Penjaminan Mutu dan Pengembangan Madrasah' => [10, 11],
];
$bidang_lain = [8, 12, 13, 15];

// Sajikan komponen yang DIINGINKAN per bidang (urut tetap), lalu tambahan/terpakai.
$bidang_display = [];
foreach ($bidang_map as $bn => $list) {
    $bidang_display[$bn] = ['wajib' => [], 'tambahan' => []];
    foreach ($list as $no) {
        if (isset($komponen_list[$no])) $bidang_display[$bn]['wajib'][] = $no;
    }
}
// Komponen lain yang benar-benar dipakai tetapi belum ada di peta
$used_komp = array_keys($by_komp);
$extra_used = [];
foreach ($used_komp as $k) {
    $in_map = false;
    foreach ($bidang_map as $list) { if (in_array($k, $list, true)) { $in_map = true; break; } }
    if (!$in_map) $extra_used[] = $k;
}
$last_bn = 'Penjaminan Mutu dan Pengembangan Madrasah';
foreach ($extra_used as $k) {
    if (!isset($komponen_list[$k])) continue;
    $bidang_display[$last_bn]['tambahan'][] = $k;
}

function rupiah_pk($n): string
{
    return 'Rp ' . number_format((float)$n, 0, ',', '.');
}

// QR code tanda tangan digital (api.qrserver.com, pola yang sama dgn cetak lain).
function qr_url_pk(string $text, int $size = 100): string
{
    return 'https://api.qrserver.com/v1/create-qr-code/?size=' . $size . 'x' . $size . '&data=' . urlencode($text);
}
$qr_nama_madrasah = $nama_madrasah;
$qr_komite = trim((string)($nama_ketua_komite !== '' ? $nama_ketua_komite : 'Komite Madrasah'));
$qr_kepala = trim((string)($nama_kepala !== '' ? $nama_kepala : 'Kepala Madrasah'));
$qr_pengawas = trim((string)($pkm_doc['nama_pengawas'] ?? ''));
if ($qr_pengawas === '') $qr_pengawas = trim((string)($rkjm_doc['nama_pengawas'] ?? ''));
if ($qr_pengawas === '') $qr_pengawas = 'Pengawas Madrasah';
$qr_url_komite  = qr_url_pk('Tanda Tangan Digital Komite Madrasah: ' . $qr_komite . ' - ' . $qr_nama_madrasah . ' - PKM ' . $tahun_ajaran);
$qr_url_kepala  = qr_url_pk('Tanda Tangan Digital Kepala Madrasah: ' . $qr_kepala . ' - ' . $qr_nama_madrasah . ' - PKM ' . $tahun_ajaran);
$qr_url_pengawas = qr_url_pk('Tanda Tangan Digital Pengawas Madrasah: ' . $qr_pengawas . ' - ' . $qr_nama_madrasah . ' - PKM ' . $tahun_ajaran);
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ($logo_path !== '' && is_file(__DIR__ . '/' . $logo_path)): ?><link rel="icon" type="image/png" href="<?= htmlspecialchars($logo_path) ?>">
<link rel="shortcut icon" href="<?= htmlspecialchars($logo_path) ?>"><?php endif; ?>
<title>Cetak Program Kerja Madrasah - <?= htmlspecialchars($nama_madrasah) ?> - <?= htmlspecialchars($tahun_ajaran) ?></title>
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
.sign td, .sign p, .note, .ident td, .ident td p { text-indent:0; }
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
.cover { text-align:center; padding:0; page-break-after:always; height:259mm; display:flex; flex-direction:column; justify-content:space-between; align-items:center; }
.cover-head { width:100%; }
.cover-logo { flex:1 1 auto; display:flex; flex-direction:column; align-items:center; justify-content:center; width:100%; position:relative; }
.cover-madrasah { position:absolute; top:0; left:0; font-size:20pt; font-weight:bold; text-transform:uppercase; letter-spacing:.3px; width:100%; }
.cover-foot { width:100%; }
.cover .logo { display:block; margin:0 auto; max-height:240px; max-width:70%; width:auto; height:auto; object-fit:contain; }
.cover h1 { font-size:20pt; letter-spacing:.3px; margin-bottom:6px; text-align:center; width:100%; white-space:nowrap; }
.cover h2 { border:none; font-size:16pt; margin:0 0 6px; text-align:center; width:100%; }
.cover .periode { font-size:16pt; font-weight:bold; margin:14px 0 4px; width:100%; }
.cover .yayasan { font-size:12pt; margin-bottom:6px; width:100%; }
.cover .instansi { font-size:14pt; font-weight:bold; width:100%; text-transform:uppercase; letter-spacing:.5px; }
.cover .alamat { font-size:11pt; margin-top:4px; width:100%; }
.page-break { page-break-before:always; }
.sign { margin-top:26px; margin-left:0 !important; max-width:100% !important; width:100%; }
.sign td { border:none; text-align:center; padding:4px 6px; vertical-align:middle; }
.sign .space { height:16px; }
.sign .space.qr-space { height:auto; padding:8px 0 2px; }
.sign .qr { display:inline-block; vertical-align:middle; }
.sign strong { text-decoration:underline; }
.toolbar { max-width:210mm; margin:0 auto 8px; display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; padding:8px 0; }
.toolbar button, .toolbar a { font-family:Arial, sans-serif; font-size:12px; padding:7px 14px; border-radius:6px; border:1px solid #333; background:#fff; cursor:pointer; text-decoration:none; color:#111; }
.toolbar .primary { background:#3b5bdb; border-color:#3b5bdb; color:#fff; }
.toc { margin-left:var(--cx); }
.toc div { display:flex; align-items:baseline; margin:3px 0; }
.toc .dots { flex:1; border-bottom:1px dotted #666; margin:0 6px; }
.toc .pg { min-width:2.5em; text-align:right; }
.toc .lvl1 { font-weight:bold; }
.toc .lvl2 { margin-left:22px; }
.rich-text { margin-left:var(--cx); }
h2 + .rich-text { padding-top:12px; }
.rich-text p { margin:0 0 6px; text-indent:1.25cm; }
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
.note { font-size:9.5pt; color:#444; font-style:italic; }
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
        <select name="komponen" class="form-control form-control-sm" style="width:auto">
            <option value="">Semua Komponen</option>
            <?php foreach ($komponen_list as $kk => $kv): ?>
                <option value="<?= (int)$kk ?>" <?= $komp === $kk ? 'selected' : '' ?>><?= (int)$kk ?>. <?= htmlspecialchars($kv['nama']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="status" class="form-control form-control-sm" style="width:auto">
            <option value="">Semua Status</option>
            <?php foreach ($status_opts as $sk => $sv): ?>
                <option value="<?= htmlspecialchars($sk) ?>" <?= $st === $sk ? 'selected' : '' ?>><?= htmlspecialchars($sv) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit">Terapkan Filter</button>
    </form>
    <a href="program_kerja.php">Kembali ke Program Kerja</a>
    <button type="button" class="primary" onclick="window.print()">Cetak / Simpan PDF</button>
</div>
<div id="pkk-content">
    <!-- 1. Sampul -->
    <div class="cover">
        <div class="cover-head">
            <h1>PROGRAM KERJA MADRASAH</h1>
            <h2>(PKM)</h2>
            <div class="periode">TAHUN AJARAN <?= htmlspecialchars($tahun_ajaran) ?></div>
        </div>
        <div class="cover-logo">
            <div class="cover-madrasah"><?= htmlspecialchars($nama_madrasah) ?></div>
            <?php if ($logoPath && is_file(__DIR__ . '/' . $logoPath)): ?>
                <img src="<?= htmlspecialchars($logoPath) ?>" class="logo" alt="Logo Madrasah">
            <?php endif; ?>
        </div>
        <div class="cover-foot">
            <?php if ($nama_yayasan !== ''): ?>
                <div class="yayasan"><?= htmlspecialchars($nama_yayasan) ?></div>
            <?php endif; ?>
            <div class="instansi"><?= htmlspecialchars($nama_madrasah) ?></div>
            <div class="alamat"><?= htmlspecialchars($alamat) ?></div>
            <div class="alamat"><?= htmlspecialchars($kota) ?></div>
        </div>
    </div>

    <!-- 2. Halaman Identitas Madrasah -->
    <h2 data-sec="identitas">Identitas Madrasah</h2>
    <table class="ident">
        <tr><th style="width:34%">Nama Madrasah</th><td><?= htmlspecialchars($nama_madrasah) ?></td></tr>
        <tr><th>Nama Yayasan / Penyelenggara</th><td><?= htmlspecialchars($nama_yayasan ?: '-') ?></td></tr>
        <tr><th>NSM</th><td><?= htmlspecialchars($nsm ?: '-') ?></td></tr>
        <tr><th>NPSN</th><td><?= htmlspecialchars($npsn ?: '-') ?></td></tr>
        <tr><th>Alamat</th><td><?= htmlspecialchars($alamat ?: '-') ?></td></tr>
        <tr><th>Email</th><td><?= htmlspecialchars($email_m ?: '-') ?></td></tr>
        <tr><th>Website</th><td><?= htmlspecialchars($website_m ?: '-') ?></td></tr>
        <tr><th>Tahun Ajaran</th><td><?= htmlspecialchars($tahun_ajaran) ?></td></tr>
        <tr><th>Kepala Madrasah</th><td><?= htmlspecialchars($nama_kepala ?: '-') ?></td></tr>
        <tr><th>NIP Kepala</th><td><?= htmlspecialchars($nip_kepala ?: '-') ?></td></tr>
    </table>
    <?php $pk_nomor = trim((string)($pkm_doc['nomor_dokumen'] ?? ''));
    if ($pk_nomor !== ''): ?>
        <p class="note">Program Kerja Madrasah ini disusun dengan Nomor <?= htmlspecialchars($pk_nomor) ?> untuk Tahun Ajaran <?= htmlspecialchars($tahun_ajaran) ?>.</p>
    <?php elseif ($rkjm_doc && !empty($rkjm_doc['nomor_dokumen'])): ?>
        <p class="note">Program Kerja Madrasah ini disusun sebagai penjabaran RKJM Nomor <?= htmlspecialchars((string)$rkjm_doc['nomor_dokumen']) ?> (<?= (int)$rkjm_doc['tahun_awal'] ?>–<?= (int)$rkjm_doc['tahun_akhir'] ?>).</p>
    <?php endif; ?>

    <!-- 3. Lembar Pengesahan -->
    <?php $pk_kec = trim((string)($pkm_doc['kecamatan'] ?? '')); ?>
    <h2 data-sec="lembar-pengesahan">Lembar Pengesahan</h2>
    <p>Setelah mendapat pertimbangan dan persetujuan dari Komite Madrasah dan Pengawas Madrasah Kecamatan <?= htmlspecialchars($pk_kec !== '' ? $pk_kec : '................................') ?>, maka Program Kerja Madrasah (PKM) ini mulai diberlakukan pada Tahun Ajaran <?= htmlspecialchars($tahun_ajaran) ?>.</p>
    <?php $pk_tanggal = trim((string)($pkm_doc['tanggal_penyusunan'] ?? ''));
    $tanggal_pk = $pk_tanggal !== '' ? date('d F Y', strtotime($pk_tanggal)) : '........................'; ?>
    <p style="text-align:right;margin-top:14px"><?= htmlspecialchars($kota !== '' ? $kota : '....................') ?>, <?= htmlspecialchars($tanggal_pk) ?></p>
    <table class="sign avoid-break">
        <tr>
            <td style="width:50%">Menyetujui,<br>Komite Madrasah</td>
            <td style="width:50%">Mengesahkan,<br>Kepala Madrasah</td>
        </tr>
        <tr>
            <td><div class="space qr-space">
                <img class="qr" src="<?= htmlspecialchars($qr_url_komite) ?>" alt="QR Komite" width="84" height="84">
            </div></td>
            <td><div class="space qr-space">
                <img class="qr" src="<?= htmlspecialchars($qr_url_kepala) ?>" alt="QR Kepala" width="84" height="84">
            </div></td>
        </tr>
        <tr>
            <td><strong><?= htmlspecialchars($nama_ketua_komite !== '' ? $nama_ketua_komite : '(.............................................)') ?></strong></td>
            <td><strong><?= htmlspecialchars($nama_kepala ?: '(.............................................)') ?></strong></td>
        </tr>
    </table>
    <?php $pk_pengawas = trim((string)($pkm_doc['nama_pengawas'] ?? '')); ?>
    <table class="sign avoid-break" style="margin-top:26px">
        <tr>
            <td>Mengetahui,<br>Pengawas Madrasah Kecamatan <?= htmlspecialchars($pk_kec !== '' ? $pk_kec : '................................') ?></td>
        </tr>
        <tr>
            <td><div class="space qr-space">
                <img class="qr" src="<?= htmlspecialchars($qr_url_pengawas) ?>" alt="QR Pengawas" width="84" height="84">
            </div></td>
        </tr>
        <tr>
            <td><strong><?= htmlspecialchars($pk_pengawas !== '' ? $pk_pengawas : '(.............................................)') ?></strong></td>
        </tr>
    </table>

    <!-- 4. Kata Pengantar -->
    <h2 data-sec="kata-pengantar">Kata Pengantar</h2>
    <div class="rich-text"><?php
        $kp = pk_text($pkm_doc, $rkjm_doc, 'kata_pengantar', $school, $tahun_ajaran);
        echo $kp !== '' ? cetak_pk_rich($kp) : '<p>Puji syukur ke hadirat Tuhan Yang Maha Esa atas terselesaikannya Program Kerja Madrasah (PKM) ' . htmlspecialchars($nama_madrasah) . ' Tahun Ajaran ' . htmlspecialchars($tahun_ajaran) . '. Dokumen ini disusun sebagai acuan pelaksanaan program dan kegiatan madrasah dalam satu tahun ajaran, sekaligus penjabaran dari Rencana Kerja Jangka Menengah (RKJM) madrasah.</p><p>Program Kerja Madrasah memuat arah pengembangan, prioritas program, jadwal pelaksanaan, penanggung jawab, kebutuhan anggaran, serta mekanisme monitoring dan evaluasi. Seluruh program disusun secara partisipatif bersama pendidik, tenaga kependidikan, dan Komite Madrasah sebagai wujud komitmen bersama dalam meningkatkan mutu pendidikan madrasah.</p><p>Ucapan terima kasih disampaikan kepada seluruh pihak yang telah mendukung penyusunan dokumen ini. Semoga Program Kerja Madrasah ini bermanfaat bagi kemajuan madrasah dan dapat dipertanggungjawabkan kepada seluruh pemangku kepentingan.</p>';
    ?></div>

    <!-- 5. Daftar Isi -->
    <h2 data-sec="daftar-isi">Daftar Isi</h2>
    <div class="toc">
        <div class="lvl1"><span class="txt">Halaman Identitas Madrasah</span><span class="dots"></span><span class="pg" data-toc="identitas"></span></div>
        <div class="lvl1"><span class="txt">Lembar Pengesahan</span><span class="dots"></span><span class="pg" data-toc="lembar-pengesahan"></span></div>
        <div class="lvl1"><span class="txt">Kata Pengantar</span><span class="dots"></span><span class="pg" data-toc="kata-pengantar"></span></div>
        <div class="lvl1"><span class="txt">Daftar Isi</span><span class="dots"></span><span class="pg" data-toc="daftar-isi"></span></div>
        <div class="lvl1"><span class="txt">Daftar Tabel</span><span class="dots"></span><span class="pg" data-toc="daftar-tabel"></span></div>
        <div class="lvl1"><span class="txt">BAB I &mdash; PENDAHULUAN</span><span class="dots"></span><span class="pg" data-toc="bab1"></span></div>
        <div class="lvl2"><span class="txt">A. Latar Belakang</span><span class="dots"></span><span class="pg" data-toc="bab1a"></span></div>
        <div class="lvl2"><span class="txt">B. Dasar Hukum</span><span class="dots"></span><span class="pg" data-toc="bab1b"></span></div>
        <div class="lvl2"><span class="txt">C. Maksud dan Tujuan</span><span class="dots"></span><span class="pg" data-toc="bab1c"></span></div>
        <div class="lvl2"><span class="txt">D. Ruang Lingkup Program Kerja</span><span class="dots"></span><span class="pg" data-toc="bab1d"></span></div>
        <div class="lvl2"><span class="txt">E. Prinsip Penyusunan Program Kerja</span><span class="dots"></span><span class="pg" data-toc="bab1e"></span></div>
        <div class="lvl2"><span class="txt">F. Hubungan Program Kerja dengan RKJM dan RKT</span><span class="dots"></span><span class="pg" data-toc="bab1f"></span></div>
        <div class="lvl1"><span class="txt">BAB II &mdash; PROFIL DAN KONDISI MADRASAH</span><span class="dots"></span><span class="pg" data-toc="bab2"></span></div>
        <div class="lvl2"><span class="txt">A. Identitas Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab2a"></span></div>
        <div class="lvl2"><span class="txt">B. Visi Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab2b"></span></div>
        <div class="lvl2"><span class="txt">C. Misi Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab2c"></span></div>
        <div class="lvl2"><span class="txt">D. Tujuan Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab2d"></span></div>
        <div class="lvl2"><span class="txt">E. Struktur Organisasi dan Tata Kerja</span><span class="dots"></span><span class="pg" data-toc="bab2e"></span></div>
        <div class="lvl2"><span class="txt">F. Kondisi Pendidik dan Tenaga Kependidikan</span><span class="dots"></span><span class="pg" data-toc="bab2f"></span></div>
        <div class="lvl2"><span class="txt">G. Kondisi Peserta Didik</span><span class="dots"></span><span class="pg" data-toc="bab2g"></span></div>
        <div class="lvl2"><span class="txt">H. Kondisi Sarana dan Prasarana</span><span class="dots"></span><span class="pg" data-toc="bab2h"></span></div>
        <div class="lvl2"><span class="txt">I. Kondisi Pembiayaan dan Sumber Dana</span><span class="dots"></span><span class="pg" data-toc="bab2i"></span></div>
        <div class="lvl1"><span class="txt">BAB III &mdash; ANALISIS DAN ARAH PENGEMBANGAN MADRASAH</span><span class="dots"></span><span class="pg" data-toc="bab3"></span></div>
        <div class="lvl2"><span class="txt">A. Evaluasi Pelaksanaan Program Sebelumnya</span><span class="dots"></span><span class="pg" data-toc="bab3a"></span></div>
        <div class="lvl2"><span class="txt">B. Identifikasi Permasalahan dan Kebutuhan Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab3b"></span></div>
        <div class="lvl2"><span class="txt">C. Analisis Kondisi dan Tantangan Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab3c"></span></div>
        <div class="lvl2"><span class="txt">D. Prioritas Pengembangan Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab3d"></span></div>
        <div class="lvl2"><span class="txt">E. Strategi Pencapaian Tujuan Madrasah</span><span class="dots"></span><span class="pg" data-toc="bab3e"></span></div>
        <div class="lvl1"><span class="txt">BAB IV &mdash; PROGRAM KERJA MADRASAH</span><span class="dots"></span><span class="pg" data-toc="bab4"></span></div>
        <div class="lvl1"><span class="txt">BAB V &mdash; RENCANA PELAKSANAAN PROGRAM</span><span class="dots"></span><span class="pg" data-toc="bab5"></span></div>
        <div class="lvl2"><span class="txt">A. Jadwal Pelaksanaan Program</span><span class="dots"></span><span class="pg" data-toc="bab5a"></span></div>
        <div class="lvl2"><span class="txt">B. Pembagian Tugas dan Penanggung Jawab</span><span class="dots"></span><span class="pg" data-toc="bab5b"></span></div>
        <div class="lvl2"><span class="txt">C. Rencana Kebutuhan Anggaran</span><span class="dots"></span><span class="pg" data-toc="bab5c"></span></div>
        <div class="lvl2"><span class="txt">D. Sumber Pembiayaan</span><span class="dots"></span><span class="pg" data-toc="bab5d"></span></div>
        <div class="lvl2"><span class="txt">E. Indikator Keberhasilan Program</span><span class="dots"></span><span class="pg" data-toc="bab5e"></span></div>
        <div class="lvl1"><span class="txt">BAB VI &mdash; MONITORING, EVALUASI, DAN PELAPORAN</span><span class="dots"></span><span class="pg" data-toc="bab6"></span></div>
        <div class="lvl2"><span class="txt">A. Monitoring Pelaksanaan Program</span><span class="dots"></span><span class="pg" data-toc="bab6a"></span></div>
        <div class="lvl2"><span class="txt">B. Evaluasi Ketercapaian Program</span><span class="dots"></span><span class="pg" data-toc="bab6b"></span></div>
        <div class="lvl2"><span class="txt">C. Instrumen dan Mekanisme Evaluasi</span><span class="dots"></span><span class="pg" data-toc="bab6c"></span></div>
        <div class="lvl2"><span class="txt">D. Pelaporan Hasil Pelaksanaan Program</span><span class="dots"></span><span class="pg" data-toc="bab6d"></span></div>
        <div class="lvl2"><span class="txt">E. Tindak Lanjut Hasil Evaluasi</span><span class="dots"></span><span class="pg" data-toc="bab6e"></span></div>
        <div class="lvl1"><span class="txt">BAB VII &mdash; PENUTUP</span><span class="dots"></span><span class="pg" data-toc="bab7"></span></div>
        <div class="lvl2"><span class="txt">A. Kesimpulan</span><span class="dots"></span><span class="pg" data-toc="bab7a"></span></div>
        <div class="lvl2"><span class="txt">B. Harapan dan Komitmen Pelaksanaan</span><span class="dots"></span><span class="pg" data-toc="bab7b"></span></div>
    </div>

    <!-- 6. Daftar Tabel -->
    <h2 data-sec="daftar-tabel">Daftar Tabel</h2>
    <div class="toc toc-lines">
        <div class="lvl1"><span class="txt">Tabel 1.1 Kondisi Pendidik dan Tenaga Kependidikan</span><span class="dots"></span><span class="pg" data-toc="tabel-guru"></span></div>
        <div class="lvl1"><span class="txt">Tabel 1.2 Rekapitulasi Peserta Didik per Rombongan Belajar</span><span class="dots"></span><span class="pg" data-toc="tabel-siswa"></span></div>
        <div class="lvl1"><span class="txt">Tabel 1.3 Kondisi Sarana dan Prasarana</span><span class="dots"></span><span class="pg" data-toc="tabel-inventaris"></span></div>
        <div class="lvl1"><span class="txt">Tabel 1.4 Sumber Pembiayaan</span><span class="dots"></span><span class="pg" data-toc="tabel-sumber"></span></div>
        <div class="lvl1"><span class="txt">Tabel 1.5 Rekapitulasi Program Kerja per Bidang</span><span class="dots"></span><span class="pg" data-toc="tabel-bab4"></span></div>
    </div>

    <!-- BAB I Pendahuluan -->
    <h2 data-bab="BAB I" data-sec="bab1">Pendahuluan</h2>
    <h3 data-sec="bab1a">A. Latar Belakang</h3>
    <div class="rich-text"><?php
        $lb = pk_text($pkm_doc, $rkjm_doc, 'latar_belakang', $school, $tahun_ajaran);
        echo $lb !== '' ? cetak_pk_rich($lb) : '<p>Program Kerja Madrasah (PKM) merupakan dokumen perencanaan operasional ' . htmlspecialchars($nama_madrasah) . ' yang memuat program dan kegiatan madrasah dalam satu tahun ajaran, yakni Tahun Ajaran ' . htmlspecialchars($tahun_ajaran) . '. PKM disusun sebagai penjabaran dari Rencana Kerja Jangka Menengah (RKJM) madrasah serta selaras dengan Rencana Kerja Tahunan (RKT) yang memuat prioritas program tahun berjalan.</p><p>Penyusunan PKM berpijak pada hasil Evaluasi Diri Madrasah (EDM), analisis kondisi internal dan eksternal, serta peraturan perundang-undangan yang berlaku. Setiap program dirumuskan secara partisipatif bersama seluruh pemangku kepentingan madrasah agar terukur, terarah, dan dapat dipertanggungjawabkan.</p>';
    ?></div>
    <h3 data-sec="bab1b">B. Dasar Hukum</h3>
    <div class="rich-text"><?php
        $ds = pk_text($pkm_doc, $rkjm_doc, 'dasar_penyusunan', $school, $tahun_ajaran);
        echo $ds !== '' ? cetak_pk_rich($ds) : '<ol><li>Undang-Undang Nomor 20 Tahun 2003 tentang Sistem Pendidikan Nasional.</li><li>Peraturan Pemerintah Nomor 19 Tahun 2005 jo. PP Nomor 13 Tahun 2015 tentang Standar Nasional Pendidikan.</li><li>Peraturan Menteri Agama Nomor 90 Tahun 2013 jo. PMA Nomor 60 Tahun 2015 tentang Penyelenggaraan Pendidikan Madrasah.</li><li>Keputusan Menteri Agama Nomor 347 Tahun 2022 tentang Pedoman Implementasi Kurikulum Merdeka pada Madrasah.</li><li>Rencana Kerja Jangka Menengah (RKJM) madrasah dan Rencana Kerja Tahunan (RKT).</li><li>Hasil Evaluasi Diri Madrasah (EDM) dan rapat kerja madrasah sebagai bahan penyusunan program kerja.</li></ol>';
    ?></div>
    <h3 data-sec="bab1c">C. Maksud dan Tujuan</h3>
    <p>PKM disusun dengan maksud memberikan arah dan pedoman pelaksanaan program serta kegiatan madrasah selama satu tahun ajaran. Tujuannya adalah:</p>
    <ol>
        <li>Menjabarkan RKJM dan RKT ke dalam program kerja operasional satu tahun ajaran.</li>
        <li>Menetapkan prioritas program, jadwal pelaksanaan, penanggung jawab, dan kebutuhan anggaran.</li>
        <li>Menjamin keselarasan program dengan visi, misi, dan tujuan madrasah.</li>
        <li>Meningkatkan akuntabilitas pengelolaan program dan anggaran madrasah.</li>
    </ol>
    <h3 data-sec="bab1d">D. Ruang Lingkup Program Kerja</h3>
    <p>Ruang lingkup Program Kerja Madrasah meliputi delapan bidang utama, yaitu: (1) kurikulum dan pembelajaran; (2) kesiswaan; (3) pendidik dan tenaga kependidikan; (4) sarana dan prasarana; (5) keuangan dan pembiayaan; (6) hubungan masyarakat dan kemitraan; (7) tata kelola dan administrasi madrasah; serta (8) penjaminan mutu dan pengembangan madrasah.</p>
    <h3 data-sec="bab1e">E. Prinsip Penyusunan Program Kerja</h3>
    <p>Penyusunan Program Kerja Madrasah dilandasi prinsip-prinsip berikut:</p>
    <ol>
        <li>Berbasis data dan hasil evaluasi diri madrasah.</li>
        <li>Partisipatif dan kolaboratif bersama seluruh warga madrasah serta Komite Madrasah.</li>
        <li>Terarah, terukur, dan realistis sesuai kemampuan madrasah.</li>
        <li>Selaras dengan kebutuhan peserta didik dan harapan masyarakat.</li>
        <li>Akuntabel dan dapat dipertanggungjawabkan kepada pemangku kepentingan.</li>
    </ol>
    <h3 data-sec="bab1f">F. Hubungan Program Kerja dengan RKJM dan RKT</h3>
    <p>Program Kerja Madrasah berada dalam satu kesatuan perencanaan madrasah. RKJM memuat arah pengembangan jangka menengah (empat tahun), RKT menjabarkan prioritas program tahun berjalan, sedangkan PKM menjabarkan RKT ke dalam program kerja yang operasional. Setiap program pada PKM yang memiliki keterkaitan ditandai dengan kode RKJM sehingga keselarasan antar dokumen perencanaan dapat terlacak.</p>

    <!-- BAB II Profil dan Kondisi Madrasah -->
    <h2 class="page-break" data-bab="BAB II" data-sec="bab2">Profil dan Kondisi Madrasah</h2>
    <h3 data-sec="bab2a">A. Identitas Madrasah</h3>
    <table class="ident">
        <tr><th style="width:34%">Nama Madrasah</th><td><?= htmlspecialchars($nama_madrasah) ?></td></tr>
        <tr><th>Nama Yayasan / Penyelenggara</th><td><?= htmlspecialchars($nama_yayasan ?: '-') ?></td></tr>
        <tr><th>NSM</th><td><?= htmlspecialchars($nsm ?: '-') ?></td></tr>
        <tr><th>NPSN</th><td><?= htmlspecialchars($npsn ?: '-') ?></td></tr>
        <tr><th>Alamat</th><td><?= htmlspecialchars($alamat ?: '-') ?></td></tr>
        <tr><th>Email</th><td><?= htmlspecialchars($email_m ?: '-') ?></td></tr>
        <tr><th>Website</th><td><?= htmlspecialchars($website_m ?: '-') ?></td></tr>
        <tr><th>Tahun Ajaran</th><td><?= htmlspecialchars($tahun_ajaran) ?></td></tr>
        <tr><th>Kepala Madrasah</th><td><?= htmlspecialchars($nama_kepala ?: '-') ?></td></tr>
    </table>
    <h3 data-sec="bab2b">B. Visi Madrasah</h3>
    <div class="rich-text"><?= cetak_pk_rich($rkjm_doc ? ($rkjm_doc['visi'] ?? '') : '') ?></div>
    <h3 data-sec="bab2c">C. Misi Madrasah</h3>
    <div class="rich-text"><?= cetak_pk_rich($rkjm_doc ? ($rkjm_doc['misi'] ?? '') : '') ?></div>
    <h3 data-sec="bab2d">D. Tujuan Madrasah</h3>
    <div class="rich-text"><?= cetak_pk_rich($rkjm_doc ? ($rkjm_doc['tujuan_pengembangan'] ?? '') : '') ?></div>
    <h3 data-sec="bab2e">E. Struktur Organisasi dan Tata Kerja</h3>
    <p>Kepala madrasah dibantu oleh tenaga pendidik dan tenaga kependidikan dalam melaksanakan pengelolaan madrasah. Uraian tugas masing-masing unsur organisasi disusun sesuai peraturan yang berlaku dan tertuang dalam tata kerja madrasah.</p>
    <table>
        <tr><th style="width:50%">Unsur Organisasi</th><th>Uraian Tugas Pokok</th></tr>
        <tr><td>Kepala Madrasah</td><td>Memimpin, mengelola, dan bertanggung jawab atas penyelenggaraan pendidikan di madrasah.</td></tr>
        <tr><td>Guru / Pendidik</td><td>Melaksanakan pembelajaran, pembimbingan, dan penilaian hasil belajar peserta didik.</td></tr>
        <tr><td>Tenaga Kependidikan</td><td>Menunjang penyelenggaraan administrasi, pengelolaan data, dan layanan teknis madrasah.</td></tr>
        <tr><td>Komite Madrasah</td><td>Memberikan pertimbangan, dukungan, dan pengawasan terhadap penyelenggaraan madrasah.</td></tr>
    </table>
    <h3 data-sec="bab2f">F. Kondisi Pendidik dan Tenaga Kependidikan</h3>
    <table data-toc="tabel-guru">
        <thead><tr><th style="width:6%">No.</th><th style="width:26%">Nama</th><th style="width:12%">L/P</th><th style="width:16%">Pendidikan</th><th>Tugas Utama</th></tr></thead>
        <tbody>
            <?php $i = 0; foreach ($guru_rows as $g): $i++;
                $tugas = trim((string)($g['jabatan'] ?? ''));
                if ($tugas === '') $tugas = 'Guru'; ?>
                <tr><td class="center"><?= $i ?></td><td><?= htmlspecialchars($g['nama_guru']) ?></td><td class="center"><?= htmlspecialchars($g['jenis_kelamin'] ?? '-') ?></td><td class="center"><?= htmlspecialchars($g['pendidikan'] ?? '-') ?></td><td><?= htmlspecialchars($tugas) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$guru_rows): ?><tr><td colspan="5" class="center muted">Belum ada data.</td></tr><?php endif; ?>
            <tr><th colspan="4">Jumlah</th><th><?= count($guru_rows) ?> orang</th></tr>
        </tbody>
    </table>
    <p class="note">* Data pendidik dan tenaga kependidikan diambil dari data kepegawaian madrasah.</p>
    <h3 data-sec="bab2g">G. Kondisi Peserta Didik</h3>
    <table data-toc="tabel-siswa">
        <thead><tr><th style="width:8%">No.</th><th>Rombongan Belajar</th><th style="width:14%">Jumlah</th><th style="width:16%">Laki-laki</th><th style="width:16%">Perempuan</th></tr></thead>
        <tbody>
            <?php $no = 0; $tot = 0; $totL = 0; $totP = 0;
            foreach ($rombel_rows as $k): $no++;
                $kk = (int)$k['id_kelas']; $v = (int)($arsip_peserta[$kk] ?? 0);
                $l = $v % 100000; $p = (int)($v / 100000); $tot += $l + $p; $totL += $l; $totP += $p; ?>
                <tr><td class="center"><?= $no ?></td><td><?= htmlspecialchars($k['nama_kelas']) ?></td><td class="center"><?= $l + $p ?></td><td class="center"><?= $l ?></td><td class="center"><?= $p ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$rombel_rows): ?><tr><td colspan="5" class="center muted">Belum ada data.</td></tr><?php endif; ?>
            <tr><th colspan="2">Jumlah</th><th><?= $tot ?></th><th><?= $totL ?></th><th><?= $totP ?></th></tr>
        </tbody>
    </table>
    <p class="note">* Data peserta didik dihitung dari data kesiswaan per rombongan belajar.</p>
    <h3 data-sec="bab2h">H. Kondisi Sarana dan Prasarana</h3>
    <table data-toc="tabel-inventaris">
        <thead><tr><th style="width:6%">No.</th><th>Nama Sarana</th><th style="width:12%">Jumlah</th><th style="width:14%">Kondisi</th><th style="width:14%">Status</th></tr></thead>
        <tbody>
            <?php $i = 0; foreach ($inventaris_rows as $iv): $i++; ?>
                <tr><td class="center"><?= $i ?></td><td><?= htmlspecialchars($iv['nama_inventaris']) ?></td><td class="center"><?= htmlspecialchars((string)$iv['jumlah']) ?></td><td><?= htmlspecialchars($iv['kondisi'] ?? '-') ?></td><td><?= htmlspecialchars($iv['status'] ?? '-') ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$inventaris_rows): ?><tr><td colspan="5" class="center muted">Belum ada data.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <h3 data-sec="bab2i">I. Kondisi Pembiayaan dan Sumber Dana</h3>
    <p>Pembiayaan program madrasah bersumber dari berbagai sumber pendanaan (BOS, yayasan, komite, dan sumber lainnya) sesuai ketentuan yang berlaku. Rincian sumber pembiayaan disajikan pada BAB V.</p>

    <!-- BAB III Analisis -->
    <h2 class="page-break" data-bab="BAB III" data-sec="bab3">Analisis dan Arah Pengembangan Madrasah</h2>
    <h3 data-sec="bab3a">A. Evaluasi Pelaksanaan Program Sebelumnya</h3>
    <?php if (!$previous_rows): ?>
    <p>Belum ada data program yang tercatat untuk Tahun Ajaran <?= htmlspecialchars($tahun_ajaran_sebelumnya ?: 'sebelumnya') ?>. Evaluasi program sebelumnya belum dapat disajikan.</p>
    <?php else: ?>
    <p>Evaluasi pelaksanaan program Tahun Ajaran <?= htmlspecialchars($tahun_ajaran_sebelumnya) ?> disusun berdasarkan data program yang tercatat. Hasil evaluasi menjadi bahan penyusunan program Tahun Ajaran <?= htmlspecialchars($tahun_ajaran) ?>.</p>
    <table>
        <thead><tr><th>Status Pelaksanaan</th><th class="center">Jumlah Program</th></tr></thead>
        <tbody>
            <tr><td>Belum Terlaksana</td><td class="center"><?= (int)$previous_count_by_status['belum_terlaksana'] ?></td></tr>
            <tr><td>Dalam Proses</td><td class="center"><?= (int)$previous_count_by_status['proses'] ?></td></tr>
            <tr><td>Terlaksana</td><td class="center"><?= (int)$previous_count_by_status['terlaksana'] ?></td></tr>
            <tr><th>Jumlah</th><th class="center"><?= count($previous_rows) ?></th></tr>
        </tbody>
    </table>
    <table><thead><tr><th>Program Sebelumnya</th><th>Evaluasi</th><th>Tindak Lanjut</th></tr></thead><tbody>
    <?php foreach ($previous_rows as $previous_row): ?><tr><td><?= htmlspecialchars($previous_row['program'] ?? '-') ?></td><td><?= nl2br(htmlspecialchars($previous_row['evaluasi'] ?? '-')) ?></td><td><?= nl2br(htmlspecialchars($previous_row['tindak_lanjut'] ?? '-')) ?></td></tr><?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <h3 data-sec="bab3b">B. Identifikasi Permasalahan dan Kebutuhan Madrasah</h3>
    <p>Identifikasi permasalahan dan kebutuhan madrasah dilakukan berdasarkan hasil evaluasi diri madrasah serta masukan dari pendidik, tenaga kependidikan, dan Komite Madrasah. Permasalahan yang teridentifikasi menjadi dasar penetapan program prioritas pada tahun berjalan.</p>
    <h3 data-sec="bab3c">C. Analisis Kondisi dan Tantangan Madrasah</h3>
    <p>Analisis kondisi dan tantangan madrasah mempertimbangkan kekuatan dan kelemahan internal madrasah, serta peluang dan tantangan eksternal yang memengaruhi penyelenggaraan pendidikan. Hasil analisis digunakan untuk menentukan arah pengembangan dan strategi pencapaian tujuan madrasah.</p>
    <h3 data-sec="bab3d">D. Prioritas Pengembangan Madrasah</h3>
    <p>Berdasarkan analisis kondisi dan tantangan, prioritas pengembangan madrasah tahun berjalan meliputi delapan bidang program sebagaimana dirinci pada BAB IV, dengan fokus pada peningkatan mutu pembelajaran, penguatan karakter, peningkatan kompetensi pendidik dan tenaga kependidikan, serta pengembangan sarana prasarana dan tata kelola madrasah.</p>
    <h3 data-sec="bab3e">E. Strategi Pencapaian Tujuan Madrasah</h3>
    <p>Strategi pencapaian tujuan madrasah diwujudkan melalui penetapan program, penjadwalan kegiatan, pembagian tugas dan penanggung jawab, penyusunan kebutuhan anggaran, serta monitoring dan evaluasi secara berkala sebagaimana dituangkan dalam BAB IV sampai dengan BAB VI.</p>

    <!-- BAB IV Program Kerja Madrasah -->
    <h2 class="page-break" data-bab="BAB IV" data-sec="bab4">Program Kerja Madrasah</h2>
    <p>Program Kerja Madrasah Tahun Ajaran <?= htmlspecialchars($tahun_ajaran) ?> disusun dalam <strong>delapan bidang</strong> program. Rekapitulasi program per bidang adalah sebagai berikut:</p>
    <table data-toc="tabel-bab4">
        <thead><tr><th class="center">No.</th><th>Bidang Program</th><th class="center">Jumlah Program</th><th class="right">Estimasi Anggaran</th></tr></thead>
        <tbody>
            <?php $bi = 0; $btot = 0.0; $btotn = 0;
            foreach ($bidang_display as $bn => $grp):
                $ids = array_merge($grp['wajib'], $grp['tambahan']);
                $cnt = 0; $sum = 0.0;
                foreach ($ids as $k) { $cnt += isset($by_komp[$k]) ? $by_komp[$k]['count'] : 0; $sum += isset($by_komp[$k]) ? $by_komp[$k]['anggaran'] : 0.0; }
                if ($cnt === 0) continue;
                $bi++; $btot += $sum; $btotn += $cnt; ?>
                <tr><td class="center"><?= $bi ?></td><td><?= htmlspecialchars($bn) ?></td><td class="center"><?= $cnt ?></td><td class="right"><?= rupiah_pk($sum) ?></td></tr>
            <?php endforeach; ?>
            <tr><th colspan="2">Total</th><th><?= $btotn ?></th><th class="right"><?= rupiah_pk($btot) ?></th></tr>
        </tbody>
    </table>
    <?php
    // Rincian per bidang (8 bagian sesuai urutan BAB IV)
    $bi = 0;
    foreach ($bidang_display as $bn => $grp):
        $ids = array_merge($grp['wajib'], $grp['tambahan']);
        $group_rows = [];
        foreach ($rows as $r) { if (in_array((int)$r['komponen'], $ids, true)) $group_rows[] = $r; }
        $gsum = array_sum(array_map(static fn($r) => (float)$r['anggaran'], $group_rows));
        $bi++;
        if (!$group_rows) continue;
    ?>
        <h3><?= $bi ?>. <?= htmlspecialchars($bn) ?> (<?= count($group_rows) ?> program)</h3>
        <?php foreach ($group_rows as $pi => $r): ?>
            <table>
                <tr><th style="width:26%">Program</th><td><strong><?= htmlspecialchars($r['program']) ?></strong><?php if (!empty($r['rkjm_kode'])): ?> <span class="muted">(RKJM: <?= htmlspecialchars($r['rkjm_kode']) ?>)</span><?php endif; ?></td></tr>
                <tr><th>Kegiatan</th><td style="white-space:pre-line"><?= htmlspecialchars($r['kegiatan']) ?></td></tr>
                <tr><th>Tujuan</th><td style="white-space:pre-line"><?= htmlspecialchars($r['tujuan'] ?? '-') ?></td></tr>
                <tr><th>Indikator Keberhasilan</th><td style="white-space:pre-line"><?= htmlspecialchars($r['indikator'] ?? '-') ?></td></tr>
                <tr><th>Target</th><td><?= htmlspecialchars($r['target'] ?? '-') ?></td></tr>
                <tr><th>Waktu Pelaksanaan</th><td><?= htmlspecialchars(cetak_pk_waktu($r['waktu_mulai'] ?? null, $r['waktu_selesai'] ?? null, $r['waktu'] ?? null)) ?></td></tr>
                <tr><th>Penanggung Jawab</th><td><?= htmlspecialchars($r['penanggung_jawab'] ?? '-') ?></td></tr>
                <tr><th>Anggaran</th><td><?= (float)$r['anggaran'] > 0 ? rupiah_pk($r['anggaran']) : '-' ?></td></tr>
                <tr><th>Sumber Dana</th><td><?= htmlspecialchars($r['sumber_dana'] ?? '-') ?></td></tr>
                <?php if (!empty($r['evaluasi'])): ?><tr><th>Evaluasi</th><td style="white-space:pre-line"><?= htmlspecialchars($r['evaluasi']) ?></td></tr><?php endif; ?>
                <?php if (!empty($r['tindak_lanjut'])): ?><tr><th>Tindak Lanjut</th><td style="white-space:pre-line"><?= htmlspecialchars($r['tindak_lanjut']) ?></td></tr><?php endif; ?>
                <tr><th>Status</th><td><?= htmlspecialchars($status_opts[$r['status']] ?? $r['status']) ?></td></tr>
            </table>
        <?php endforeach; ?>
    <?php endforeach; ?>
    <?php if (!$rows): ?><p class="muted">Belum ada program pada filter ini.</p><?php endif; ?>

    <!-- BAB V Rencana Pelaksanaan Program -->
    <h2 class="page-break" data-bab="BAB V" data-sec="bab5">Rencana Pelaksanaan Program</h2>
    <h3 data-sec="bab5a">A. Jadwal Pelaksanaan Program</h3>
    <p>Seluruh program dilaksanakan sepanjang Tahun Ajaran <?= htmlspecialchars($tahun_ajaran) ?> sesuai rentang waktu yang telah ditetapkan. Rincian jadwal pelaksanaan tercantum pada BAB IV.</p>
    <h3 data-sec="bab5b">B. Pembagian Tugas dan Penanggung Jawab</h3>
    <table>
        <thead><tr><th style="width:6%">No.</th><th>Program</th><th style="width:30%">Penanggung Jawab</th></tr></thead>
        <tbody>
            <?php $i = 0; foreach ($rows as $r): $i++; ?>
                <tr><td class="center"><?= $i ?></td><td><?= htmlspecialchars($r['program']) ?></td><td><?= htmlspecialchars($r['penanggung_jawab'] ?? '-') ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?><tr><td colspan="3" class="center muted">Belum ada data.</td></tr><?php endif; ?>
        </tbody>
    </table>
    <h3 data-sec="bab5c">C. Rencana Kebutuhan Anggaran</h3>
    <table>
        <thead><tr><th style="width:6%">No.</th><th>Program</th><th class="right">Anggaran</th></tr></thead>
        <tbody>
            <?php $i = 0; $sum = 0.0; foreach ($rows as $r): $i++; $sum += (float)$r['anggaran']; ?>
                <tr><td class="center"><?= $i ?></td><td><?= htmlspecialchars($r['program']) ?></td><td class="right"><?= (float)$r['anggaran'] > 0 ? rupiah_pk($r['anggaran']) : '-' ?></td></tr>
            <?php endforeach; ?>
            <tr><th colspan="2">Total</th><th class="right"><?= rupiah_pk($sum) ?></th></tr>
        </tbody>
    </table>
    <h3 data-sec="bab5d">D. Sumber Pembiayaan</h3>
    <table data-toc="tabel-sumber">
        <thead><tr><th style="width:6%">No.</th><th>Sumber Dana</th><th class="center">Jumlah Program</th><th class="right">Estimasi Anggaran</th></tr></thead>
        <tbody>
            <?php $i = 0; $stot = 0.0; foreach ($sumber_pembiayaan as $src => $agg): $i++; $stot += $agg['anggaran']; ?>
                <tr><td class="center"><?= $i ?></td><td><?= htmlspecialchars($src) ?></td><td class="center"><?= (int)$agg['jumlah'] ?></td><td class="right"><?= rupiah_pk($agg['anggaran']) ?></td></tr>
            <?php endforeach; ?>
            <?php if (!$sumber_pembiayaan): ?><tr><td colspan="4" class="center muted">Belum ada data.</td></tr><?php endif; ?>
            <tr><th colspan="3">Total</th><th class="right"><?= rupiah_pk($stot) ?></th></tr>
        </tbody>
    </table>
    <h3 data-sec="bab5e">E. Indikator Keberhasilan Program</h3>
    <p>Keberhasilan pelaksanaan program diukur melalui indikator keberhasilan yang telah ditetapkan pada setiap program (BAB IV), meliputi capaian target, keterlaksanaan kegiatan sesuai jadwal, penyerapan anggaran, serta hasil evaluasi dan tindak lanjut program.</p>

    <!-- BAB VI Monitoring, Evaluasi, dan Pelaporan -->
    <h2 data-bab="BAB VI" data-sec="bab6">Monitoring, Evaluasi, dan Pelaporan</h2>
    <h3 data-sec="bab6a">A. Monitoring Pelaksanaan Program</h3>
    <p>Monitoring pelaksanaan program dilakukan secara berkala oleh kepala madrasah terhadap keterlaksanaan kegiatan, capaian target, dan penggunaan anggaran. Temuan monitoring dicatat untuk bahan perbaikan pelaksanaan program.</p>
    <h3 data-sec="bab6b">B. Evaluasi Ketercapaian Program</h3>
    <p>Evaluasi ketercapaian program dilakukan terhadap setiap program, meliputi realisasi kegiatan, capaian indikator, kendala yang dihadapi, serta tindak lanjut perbaikan. Hasil evaluasi menjadi dasar penetapan program pada tahun berikutnya.</p>
    <h3 data-sec="bab6c">C. Instrumen dan Mekanisme Evaluasi</h3>
    <p>Evaluasi menggunakan instrumen catatan evaluasi dan tindak lanjut pada setiap program, serta rapat evaluasi berkala bersama pendidik, tenaga kependidikan, dan Komite Madrasah.</p>
    <h3 data-sec="bab6d">D. Pelaporan Hasil Pelaksanaan Program</h3>
    <p>Hasil pelaksanaan program dilaporkan secara berkala oleh penanggung jawab kepada kepala madrasah dan dipertanggungjawabkan dalam laporan pelaksanaan program kerja madrasah.</p>
    <h3 data-sec="bab6e">E. Tindak Lanjut Hasil Evaluasi</h3>
    <p>Hasil evaluasi ditindaklanjuti melalui perbaikan pelaksanaan program berjalan dan pertimbangan penyusunan program tahun berikutnya agar capaian madrasah meningkat secara berkelanjutan.</p>

    <!-- BAB VII Penutup -->
    <h2 data-bab="BAB VII" data-sec="bab7">Penutup</h2>
    <h3 data-sec="bab7a">A. Kesimpulan</h3>
    <p>Program Kerja Madrasah Tahun Ajaran <?= htmlspecialchars($tahun_ajaran) ?> memuat program dan kegiatan madrasah dalam delapan bidang, lengkap dengan tujuan, indikator, target, jadwal, penanggung jawab, dan kebutuhan anggaran. Dokumen ini menjadi pedoman pelaksanaan program madrasah serta selaras dengan RKJM dan RKT.</p>
    <h3 data-sec="bab7b">B. Harapan dan Komitmen Pelaksanaan</h3>
    <p>Diharapkan seluruh program dapat dilaksanakan dengan baik dan akuntabel. Seluruh warga madrasah berkomitmen melaksanakan program ini secara bersama-sama serta melakukan monitoring, evaluasi, dan tindak lanjut secara berkelanjutan demi peningkatan mutu pendidikan madrasah.</p>
</div>
<script>
(function () {
    'use strict';
    var content = document.getElementById('pkk-content');
    if (!content) return;

    var container = document.createElement('div');
    container.id = 'pkk-paged';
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
        for (var a = 0; a < table.attributes.length; a++) {
            var at = table.attributes[a];
            if (at.name === 'style') t.setAttribute('style', at.value);
            else if (at.name === 'class') t.className = at.value;
            else t.setAttribute(at.name, at.value);
        }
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

    function place(node) {
        if (node.nodeType !== 1) return;
        var clone = node.cloneNode(true);

        if (clone.classList.contains('page-break') || (clone.tagName === 'H2' && cur.flow.children.length > 0)) {
            newSheet();
            if (clone.classList.contains('page-break')) {
                cur.flow.appendChild(clone);
                if (overflows(cur.flow)) { cur.flow.style.height = 'auto'; }
                return;
            }
        }

        if (clone.classList.contains('toc') || clone.classList.contains('toc-lines')) {
            // Bungkus tiap baris dengan wrapper .toc agar CSS flex & titik-titik
            // (dot leader) tetap berlaku seperti pada cetak RKJM/RKT.
            var lines = Array.prototype.slice.call(clone.children);
            var wrapCls = clone.className;
            lines.forEach(function (ln) {
                if (ln.nodeType !== 1) return;
                var wrap = document.createElement('div');
                wrap.className = wrapCls;
                var lineClone = ln.cloneNode(true);
                wrap.appendChild(lineClone);
                cur.flow.appendChild(wrap);
                if (overflows(cur.flow)) {
                    cur.flow.removeChild(wrap);
                    if (cur.flow.children.length === 0) {
                        cur.flow.appendChild(wrap);
                        cur.flow.style.height = 'auto';
                        return;
                    }
                    newSheet();
                    cur.flow.appendChild(wrap);
                    if (overflows(cur.flow)) cur.flow.style.height = 'auto';
                }
            });
            return;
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
    }

    nodes.forEach(place);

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
        var target = container.querySelector('[data-sec="' + key + '"]') || container.querySelector('table[data-toc="' + key + '"]');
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


