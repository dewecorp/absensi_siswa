<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/rkt_helper.php';

if (session_status() == PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin', 'kepala_madrasah'])) redirect('../login.php');

$user_level = getUserLevel();
$is_editable = in_array($user_level, ['admin', 'kepala_madrasah'], true);
$page_title = 'Rencana Kerja Tahunan (RKT)';

$js_libs = [
    'https://cdn.jsdelivr.net/npm/tinymce@6/tinymce.min.js',
];

rktEnsureSchema($pdo);

$school = getSchoolProfile($pdo);
$fields = rkjmFields($pdo);
$doc_status_opts = rktDocStatusOptions();
$prog_status_opts = rktProgramStatusOptions();

$docId = (int)($_GET['doc'] ?? 0);
$tahunFilter = (int)($_GET['tahun'] ?? 0);
if ($docId > 0) {
    $doc = rktGetDocument($pdo, $docId);
} elseif ($tahunFilter > 0) {
    $doc = rktGetDocument($pdo, 0, $tahunFilter);
} else {
    $doc = rktGetDocument($pdo);
}
$docs = rktDocuments($pdo);
$activeYear = $doc ? (int)$doc['tahun'] : ($tahunFilter > 0 ? $tahunFilter : (int)date('Y'));

// Status mengikuti waktu pelaksanaan (otomatis, bukan manual).
require_once '../config/status_otomatis.php';
statusAutoSyncSemua($pdo, $doc ? (int)$doc['id'] : 0);

$yearsList = [];
foreach ($docs as $d) $yearsList[(int)$d['tahun']] = (int)$d['tahun'];
$yearsList[(int)date('Y')] = (int)date('Y');
if ($activeYear > 0) $yearsList[$activeYear] = $activeYear;
krsort($yearsList);

$rkjmDocs = $pdo->query("SELECT id, nomor_dokumen, tahun_awal, tahun_akhir, status,
        visi, misi, tujuan_pengembangan, dasar_penyusunan
    FROM rkjm_documents ORDER BY tahun_awal DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$rkjmMap = [];
$rkjmSync = [];
foreach ($rkjmDocs as $rd) {
    $rkjmMap[(int)$rd['id']] = [
        'tahun_awal' => (int)$rd['tahun_awal'],
        'tahun_akhir' => (int)$rd['tahun_akhir'],
    ];
    // Nilai sinkron dari Pengaturan RKJM: simpan HTML asli agar daftar bernomor ikut.
    $rkjmSync[(int)$rd['id']] = [
        'visi' => sanitizeRichText((string)($rd['visi'] ?? '')),
        'misi' => sanitizeRichText((string)($rd['misi'] ?? '')),
        'tujuan_pengembangan' => sanitizeRichText((string)($rd['tujuan_pengembangan'] ?? '')),
        'dasar_penyusunan' => sanitizeRichText((string)($rd['dasar_penyusunan'] ?? '')),
        'label' => (int)$rd['tahun_awal'] . '-' . (int)$rd['tahun_akhir'],
    ];
}
$defaultRkjm = rktFindRkjmDocForYear($pdo, $activeYear);
$defaultRkjmId = $defaultRkjm ? (int)$defaultRkjm['id'] : 0;

$summary = $doc ? rktSummary($pdo, (int)$doc['id']) : [
    'program' => 0, 'kegiatan' => 0, 'belum' => 0, 'berjalan' => 0, 'selesai' => 0,
    'tertunda' => 0, 'tidak_terlaksana' => 0, 'anggaran' => 0.0, 'anggaran_kegiatan' => 0.0,
    'realisasi' => 0.0, 'per_bidang' => [],
];

$csrf = appCsrfToken();

$q = trim((string)($_GET['q'] ?? ''));
$f_field = (int)($_GET['bidang'] ?? 0);
$f_status = trim((string)($_GET['status'] ?? ''));
if ($f_status !== '' && !isset($prog_status_opts[$f_status])) $f_status = '';
$f_pj = trim((string)($_GET['pj'] ?? ''));
$sort = (string)($_GET['sort'] ?? 'urutan');
$dir = strtolower((string)($_GET['dir'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';

$sort_map = [
    'urutan' => 'p.urutan',
    'nama' => 'p.nama_program',
    'bidang' => 'p.bidang_nama',
    'anggaran' => 'p.estimasi_anggaran',
    'status' => 'p.status',
    'target' => 'p.target_tahunan',
];
$order_by = $sort_map[$sort] ?? 'p.urutan';
if (($sort_map[$sort] ?? '') === 'p.urutan') $dir = 'ASC';

$rows = [];
$total_rows = 0;
$pj_options = [];

if ($doc) {
    $pj_stmt = $pdo->prepare("SELECT DISTINCT penanggung_jawab FROM rkt_programs
        WHERE document_id = ? AND COALESCE(penanggung_jawab,'') <> '' ORDER BY penanggung_jawab ASC");
    $pj_stmt->execute([(int)$doc['id']]);
    $pj_options = $pj_stmt->fetchAll(PDO::FETCH_COLUMN, 0);

    $where = ['p.document_id = ?'];
    $params = [(int)$doc['id']];
    if ($q !== '') {
        $where[] = "(p.nama_program LIKE ? OR p.kode_program LIKE ? OR p.bidang_nama LIKE ? OR p.indikator LIKE ? OR p.rkjm_referensi LIKE ?)";
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }
    if ($f_field > 0) {
        $where[] = "p.field_id = ?";
        $params[] = $f_field;
    }
    if ($f_status !== '') {
        $where[] = "p.status = ?";
        $params[] = $f_status;
    }
    if ($f_pj !== '') {
        $where[] = "p.penanggung_jawab = ?";
        $params[] = $f_pj;
    }
    $where_sql = implode(' AND ', $where);

    $list_stmt = $pdo->prepare("SELECT p.*,
            COALESCE((SELECT MIN(COALESCE(a.jadwal_mulai, a.jadwal_selesai)) FROM rkt_activities a WHERE a.program_id = p.id), p.jadwal_mulai) AS jadwal_mulai,
            COALESCE((SELECT MAX(COALESCE(a.jadwal_selesai, a.jadwal_mulai)) FROM rkt_activities a WHERE a.program_id = p.id), p.jadwal_selesai) AS jadwal_selesai,
            (SELECT COUNT(*) FROM rkt_activities a WHERE a.program_id = p.id) AS activity_count
        FROM rkt_programs p WHERE $where_sql ORDER BY $order_by $dir, p.id ASC");
    $list_stmt->execute($params);
    $rows = $list_stmt->fetchAll(PDO::FETCH_ASSOC);
    $total_rows = count($rows);
    $rkjmLinkedDoc = rktLinkedRkjmDocument($pdo, $doc);
    $rkjmMismatch = $rkjmLinkedDoc ? rktRkjmMismatchPrograms($pdo, (int)$doc['id'], (int)$rkjmLinkedDoc['id'], (int)$doc['tahun']) : [];
    $rkjmOptions = $rkjmLinkedDoc ? rktRkjmProgramOptions($pdo, (int)$rkjmLinkedDoc['id'], (int)$doc['tahun']) : [];
    $rabInfo = rktRabTotal($pdo);
    $rktTotalAnggaran = rktTotalAnggaranDocument($pdo, (int)$doc['id']);
    // Pagu RAB madrasah = total sumber anggaran (fallback: total rencana pengeluaran).
    $rabBatas = $rabInfo['available'] ? ($rabInfo['sumber'] > 0 ? $rabInfo['sumber'] : $rabInfo['rencana']) : 0.0;
    $rabOk = $rabInfo['available'] && $rabBatas > 0 && $rktTotalAnggaran <= $rabBatas + 0.005;
    $rkjmMismatchNames = array_column($rkjmMismatch, 'nama_program');
    $prokerCoverage = rktProkerCoverage($pdo, $doc);
    $rkjmProgramNames = [];
    foreach ($rkjmOptions as $rp) $rkjmProgramNames[(int)$rp['id']] = (string)$rp['nama_program'];
    $rkjmProgramRefs = [];
    foreach ($rkjmOptions as $rp) {
        $rkjmProgramRefs[(int)$rp['id']] = trim((string)($rp['kode_program'] ?? '')) . (trim((string)($rp['kode_program'] ?? '')) !== '' ? ' - ' : '') . (string)$rp['nama_program'];
    }
}

$total_templates = (int)$pdo->query("SELECT COUNT(*) FROM rkt_template_programs")->fetchColumn();
$active_templates = (int)$pdo->query("SELECT COUNT(*) FROM rkt_template_programs WHERE is_active = 1")->fetchColumn();
$tpl_rows = $pdo->query("SELECT t.*,
        (SELECT COUNT(*) FROM rkt_template_activities a WHERE a.template_program_id = t.id) AS activity_count
        FROM rkt_template_programs t WHERE t.is_active = 1
        ORDER BY t.bidang_nama ASC, t.kode ASC")->fetchAll(PDO::FETCH_ASSOC);

$docDefaults = [
    'id' => $doc ? (int)$doc['id'] : 0,
    'nama_madrasah' => $doc['nama_madrasah'] ?? (string)($school['nama_madrasah'] ?? ''),
    'kecamatan' => $doc['kecamatan'] ?? '',
    'nama_pengawas' => $doc['nama_pengawas'] ?? '',
    'nomor_dokumen' => $doc['nomor_dokumen'] ?? '',
    'tahun' => $activeYear,
    'rkjm_document_id' => $doc['rkjm_document_id'] ?? ($defaultRkjmId ?: ''),
    'visi' => $doc['visi'] ?? '',
    'misi' => $doc['misi'] ?? '',
    'tujuan_pengembangan' => $doc['tujuan_pengembangan'] ?? '',
    'prioritas' => '',
    'dasar_penyusunan' => $doc['dasar_penyusunan'] ?? '',
    'kata_pengantar' => $doc['kata_pengantar'] ?? '',
    'latar_belakang' => $doc['latar_belakang'] ?? '',
    'tanggal_penyusunan' => $doc['tanggal_penyusunan'] ?? '',
    'nama_kepala' => $doc['nama_kepala'] ?? (string)($school['nama_kepala'] ?: ($school['kepala_madrasah'] ?? '')),
    'status' => $doc['status'] ?? 'draf',
    'catatan' => $doc['catatan'] ?? '',
];

function rkt_excerpt(?string $text, int $len = 60): string
{
    $text = trim(preg_replace('/\s+/', ' ', (string)$text));
    if ($text === '') return '-';
    if (function_exists('mb_strlen') && mb_strlen($text) > $len) {
        return mb_substr($text, 0, $len) . '...';
    }
    return strlen($text) > $len ? substr($text, 0, $len) . '...' : $text;
}

function rkt_qs(array $override = []): string
{
    $params = array_merge($_GET, $override);
    foreach ($params as $k => $v) {
        if ($v === '' || $v === null) unset($params[$k]);
    }
    $qs = http_build_query($params);
    return $qs !== '' ? '?' . $qs : '';
}

function rkt_rentang(?string $mulai, ?string $selesai): string
{
    if (!$mulai && !$selesai) return '-';
    if ($mulai && $selesai) return rktTanggal($mulai) . ' s.d. ' . rktTanggal($selesai);
    return rktTanggal($mulai ?: $selesai);
}

include '../templates/header.php';
include '../templates/sidebar.php';
?>
<style>
.rkt-hero{background:linear-gradient(135deg,#1f6f5c 0%,#2d9a7a 55%,#4bbf95 100%);border-radius:18px;color:#fff;padding:24px;box-shadow:0 10px 30px rgba(31,111,92,.25);position:relative;overflow:hidden}
.rkt-hero::after{content:'';position:absolute;right:-30px;top:-30px;width:180px;height:180px;border-radius:50%;background:rgba(255,255,255,.08);pointer-events:none}
.rkt-hero h1{color:#fff;font-size:1.45rem;font-weight:800;margin-bottom:6px;letter-spacing:-.01em}
.rkt-hero p{color:rgba(255,255,255,.88);margin-bottom:12px;font-size:.9rem}
.rkt-hero-badges{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:18px}
.rkt-hero .badge-soft{background:rgba(255,255,255,.18);border:1px solid rgba(255,255,255,.3);color:#fff;font-weight:600;border-radius:999px;padding:5px 13px;font-size:.78rem;display:inline-flex;align-items:center}
.rkt-hero-toolbar{background:rgba(0,0,0,.15);border:1px solid rgba(255,255,255,.18);border-radius:14px;padding:12px 14px;display:flex;flex-wrap:wrap;align-items:center;gap:10px}
.rkt-hero-toolbar .btn{border-radius:10px;font-weight:600;font-size:.82rem;padding:7px 14px;display:inline-flex;align-items:center;gap:6px;border:none;box-shadow:0 2px 6px rgba(0,0,0,.12);transition:transform .15s,box-shadow .15s}
.rkt-hero-toolbar .btn:hover{transform:translateY(-1px);box-shadow:0 4px 12px rgba(0,0,0,.18)}
.rkt-hero-toolbar .form-control{border-radius:10px;height:36px;font-size:.82rem;font-weight:600;border:1px solid rgba(255,255,255,.3);background:#fff;color:#23302c}
.rkt-chip{display:inline-flex;align-items:center;gap:6px;background:#eaf8f2;border:1px solid #c9ecdc;color:#1f6f5c;border-radius:999px;padding:4px 10px;font-size:.75rem;margin:0 6px 6px 0}
.rkt-chip.warn{background:#fff6e5;border-color:#f4dcae;color:#a56a00}
/* Program cards – RKT (borderless modern, sama nuansa dashboard kepala) */
.rkt-card-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(320px,1fr));gap:16px}
.rkt-card{background:#fff;border:none;border-radius:16px;overflow:hidden;display:flex;flex-direction:column;box-shadow:0 8px 24px rgba(15,23,42,.07),0 2px 6px rgba(15,23,42,.03);transition:transform .18s,box-shadow .18s;position:relative}
.rkt-card:hover{transform:translateY(-3px);box-shadow:0 14px 32px rgba(15,23,42,.12)}
.rkt-card-head{padding:14px 16px 12px;background:#f7fdfb;border-bottom:1px solid rgba(15,23,42,.05)}
.rkt-card-head-top{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:6px}
.rkt-card-head .rkt-kode{font-size:.72rem;font-weight:800;letter-spacing:.06em;text-transform:uppercase;color:#1f6f5c}
.rkt-card-head .rkt-nama{font-weight:800;font-size:.95rem;color:#0f172a;line-height:1.35}
.rkt-card-tags{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin-top:6px}
.rkt-card-head .rkt-bidang{display:inline-block;font-size:.7rem;font-weight:700;background:rgba(31,111,92,.12);color:#1f6f5c;border-radius:999px;padding:3px 10px}
.rkt-status-pill{display:inline-flex;align-items:center;gap:5px;font-size:.7rem;font-weight:700;letter-spacing:.03em;text-transform:uppercase;padding:3px 10px;border-radius:999px;line-height:1.4}
.rkt-status-pill.status-belum_dimulai{background:#f1f5f9;color:#475569;border:1px solid #cbd5e1}
.rkt-status-pill.status-berjalan{background:#fef3c7;color:#b45309;border:1px solid #fde68a}
.rkt-status-pill.status-selesai{background:#dcfce7;color:#15803d;border:1px solid #bbf7d0}
.rkt-status-pill.status-tertunda{background:#e0f2fe;color:#0369a1;border:1px solid #bae6fd}
.rkt-status-pill.status-tidak_terlaksana{background:#fee2e2;color:#b91c1c;border:1px solid #fecaca}
.rkt-card-body{padding:12px 16px;flex:1;display:grid;grid-template-columns:1fr 1fr;gap:8px 12px;font-size:.8rem}
.rkt-card-body .rkt-field-label{font-size:.67rem;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:#64748b;margin-bottom:2px}
.rkt-card-body .rkt-field-val{color:#1e293b;line-height:1.35;word-break:break-word}
.rkt-card-body .rkt-field-val.ellipsis{display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.rkt-card-body .rkt-field-full{grid-column:1/-1}
.rkt-card-foot{padding:12px 16px;background:#fafbfe;border-top:1px solid rgba(15,23,42,.05)}
.rkt-card-foot .rkt-actions{display:flex;gap:8px;align-items:center;width:100%}
.rkt-card-foot .rkt-actions .btn{display:inline-flex;align-items:center;justify-content:center;gap:6px;font-size:.78rem;font-weight:600;white-space:nowrap;height:34px;padding:0 12px;border-radius:10px;border:none;box-shadow:0 1px 3px rgba(0,0,0,.08);transition:transform .12s,box-shadow .12s}
.rkt-card-foot .rkt-actions .btn:hover{transform:translateY(-1px);box-shadow:0 3px 8px rgba(0,0,0,.15)}
.rkt-card-foot .rkt-actions .btn-rkt-detail{flex:1 1 0;background:#0ea5e9;color:#fff}
.rkt-card-foot .rkt-actions .btn-rkt-detail:hover{background:#0284c7;color:#fff}
.rkt-card-foot .rkt-actions .btn-rkt-edit{flex:1 1 0;background:#f59e0b;color:#fff}
.rkt-card-foot .rkt-actions .btn-rkt-edit:hover{background:#d97706;color:#fff}
.rkt-card-foot .rkt-actions .btn-icon-only{flex:0 0 34px;width:34px;padding:0}
.rkt-card-foot .rkt-actions .btn-rkt-duplicate{background:#e2e8f0;color:#334155}
.rkt-card-foot .rkt-actions .btn-rkt-duplicate:hover{background:#cbd5e1;color:#1e293b}
.rkt-card-foot .rkt-actions .btn-rkt-delete{background:#ef4444;color:#fff}
.rkt-card-foot .rkt-actions .btn-rkt-delete:hover{background:#dc2626;color:#fff}
.rkt-card-foot .rkt-actions .btn-text{display:inline}
.rkt-card-anggaran{font-weight:800;color:#0f172a;font-size:.85rem}
.rkt-card-sumber{font-size:.72rem;color:#64748b}
.rkt-card-ref{font-size:.7rem;margin-top:4px}
@media(max-width:575.98px){
  .rkt-hero{padding:16px}
  .rkt-hero-toolbar{flex-direction:column;align-items:stretch;gap:8px}
  .rkt-hero-toolbar .btn{justify-content:center;width:100%}
  .rkt-card-grid{grid-template-columns:1fr}
  .rkt-card-body{grid-template-columns:1fr}
}
.rkt-section-title{font-weight:700;color:#3b4266;font-size:.85rem;text-transform:uppercase;letter-spacing:.04em;margin:18px 0 10px;padding-bottom:6px;border-bottom:1px solid #eceff7}
.rkt-modal textarea{min-height:68px;resize:vertical}
.rkt-modal textarea[readonly],.rkt-modal input[readonly]{background:#f4f6fb;color:#5a6285;cursor:not-allowed}
.rkt-modal textarea[readonly]:focus,.rkt-modal input[readonly]:focus{background:#f4f6fb;border-color:#dfe3f0;box-shadow:none}
.rkt-empty{border:2px dashed #dfe3f0;border-radius:14px;padding:36px;text-align:center;background:#fbfcff}
.rkt-src-chip{display:inline-block;background:#eef1ff;border:1px solid #d9def8;color:#4b54a8;border-radius:6px;padding:1px 6px;font-size:.72rem}
.rkt-unlinked{display:inline-block;background:#f4f5f9;border:1px dashed #cfd4e3;color:#7b839c;border-radius:6px;padding:1px 6px;font-size:.72rem}
.rkt-tpl-row td{vertical-align:middle}
.rkt-mismatch{display:none}
#rkt-tpl-list{max-height:52vh;overflow:auto}
#rkt-rkjm-list{max-height:52vh;overflow:auto}
.rkt-detail-table th{width:31%;vertical-align:top;background:#fafbfe}
.rkt-detail-table td{white-space:pre-line}
</style>
<div class="main-content">
<section class="section">
    <div class="section-header">
        <h1>Rencana Kerja Tahunan (RKT)</h1>
        <div class="section-header-breadcrumb">
            <div class="breadcrumb-item active"><a href="<?= htmlspecialchars(app_url('kepala/dashboard.php')) ?>">Dashboard</a></div>
            <div class="breadcrumb-item">Program Kerja</div>
            <div class="breadcrumb-item">RKT</div>
        </div>
    </div>

    <div class="section-body">
        <div class="rkt-hero mb-3">
            <h1>Rencana Kerja Tahunan (RKT)</h1>
            <p>Menjabarkan prioritas RKJM menjadi rencana program dan kegiatan madrasah selama satu tahun pelaksanaan.</p>
            <div class="rkt-hero-badges">
                <?php if ($doc): ?>
                    <span class="badge-soft"><i class="fas fa-calendar-alt mr-1"></i>Tahun <?= (int)$doc['tahun'] ?></span>
                    <span class="badge-soft"><i class="fas fa-file-signature mr-1"></i><?= htmlspecialchars($doc_status_opts[$doc['status']] ?? $doc['status']) ?></span>
                    <?php if (!empty($doc['nomor_dokumen'])): ?><span class="badge-soft"><i class="fas fa-hashtag mr-1"></i><?= htmlspecialchars($doc['nomor_dokumen']) ?></span><?php endif; ?>
                    <span class="badge-soft"><i class="fas fa-school mr-1"></i><?= htmlspecialchars($doc['nama_madrasah'] ?: ($school['nama_madrasah'] ?? 'Madrasah')) ?></span>
                <?php else: ?>
                    <span class="badge-soft"><i class="fas fa-info-circle mr-1"></i>Belum ada dokumen RKT untuk tahun <?= (int)$activeYear ?></span>
                <?php endif; ?>
            </div>
            <div class="rkt-hero-toolbar">
                <div style="min-width: 140px;">
                    <select id="rkt-year-switch" class="form-control">
                        <?php foreach ($yearsList as $th): ?>
                            <option value="<?= (int)$th ?>" <?= $activeYear === (int)$th ? 'selected' : '' ?>>Tahun <?= (int)$th ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <button type="button" class="btn btn-light" id="btn-doc-form"><i class="fas fa-cog"></i><?= $doc ? 'Pengaturan RKT' : 'Buat RKT' ?></button>
                <?php if ($doc): ?>
                    <button type="button" class="btn btn-warning" id="btn-add-program"><i class="fas fa-plus"></i>Tambah Program</button>
                    <button type="button" class="btn btn-success" id="btn-use-template"><i class="fas fa-copy"></i>Gunakan Template</button>
                    <button type="button" class="btn btn-info" id="btn-import-proker" title="Tarik program dari Komponen Program Kerja"><i class="fas fa-layer-group"></i>Tarik dari Proker</button>
                    <button type="button" class="btn btn-light" id="btn-repair-proker" title="Perbaiki tautan RKT ke Komponen/PKM"><i class="fas fa-link"></i>Perbaiki Tautan</button>
                    <button type="button" class="btn btn-info" id="btn-import-rkjm"><i class="fas fa-project-diagram"></i>Ambil dari RKJM</button>
                    <button type="button" class="btn btn-light" id="btn-sync-anggaran" title="Sinkronkan anggaran program dengan RKJM"><i class="fas fa-sync-alt"></i>Sinkron Anggaran</button>
                    <button type="button" class="btn btn-light" id="btn-sync-kegiatan" title="Tarik kegiatan dari RKJM untuk program yang belum punya kegiatan"><i class="fas fa-list-check"></i>Sinkron Kegiatan</button>
                    <a href="rkt_template.php" class="btn btn-light"><i class="fas fa-layer-group"></i>Kelola Template</a>
                    <a href="cetak_rkt.php?doc=<?= (int)$doc['id'] ?>" target="_blank" class="btn btn-primary"><i class="fas fa-print"></i>Cetak RKT</a>
                <?php else: ?>
                    <a href="rkt_template.php" class="btn btn-light"><i class="fas fa-layer-group"></i>Kelola Template</a>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$doc): ?>
            <div class="rkt-empty">
                <i class="fas fa-calendar-plus fa-3x text-muted mb-3"></i>
                <h5>Belum ada dokumen RKT tahun <?= (int)$activeYear ?></h5>
                <p class="text-muted mb-3">Buat dokumen RKT untuk tahun pelaksanaan ini, lalu ambil program dari RKJM atau gunakan template bawaan.</p>
                <button type="button" class="btn btn-primary" id="btn-create-doc"><i class="fas fa-plus mr-1"></i>Buat RKT Tahun <?= (int)$activeYear ?></button>
            </div>
        <?php else: ?>
            <div class="row dash-stat-row">
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-teal">
                        <div class="dash-stat-ico dsi-teal"><i class="fas fa-tasks"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Total Program</div>
                            <div class="dash-stat-value"><?= (int)$summary['program'] ?></div>
                            <div class="dash-stat-sub"><span style="color:#0891b2;">tahun <?= (int)$activeYear ?></span></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-blue">
                        <div class="dash-stat-ico dsi-blue"><i class="fas fa-list-check"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Total Kegiatan</div>
                            <div class="dash-stat-value"><?= (int)$summary['kegiatan'] ?></div>
                            <div class="dash-stat-sub"><span style="color:#2563eb;">rincian aktivitas</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-green">
                        <div class="dash-stat-ico dsi-green"><i class="fas fa-check-circle"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Selesai</div>
                            <div class="dash-stat-value"><?= (int)$summary['selesai'] ?></div>
                            <div class="dash-stat-sub"><span style="color:#15803d;"><?= (int)$summary['program'] > 0 ? round((int)$summary['selesai'] / (int)$summary['program'] * 100) : 0 ?>% tercapai</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-amber">
                        <div class="dash-stat-ico dsi-amber"><i class="fas fa-sync"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Berjalan</div>
                            <div class="dash-stat-value"><?= (int)$summary['berjalan'] ?></div>
                            <div class="dash-stat-sub"><span style="color:#d97706;">aktif</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-indigo">
                        <div class="dash-stat-ico dsi-indigo"><i class="fas fa-clock"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Belum Mulai</div>
                            <div class="dash-stat-value"><?= (int)$summary['belum'] ?></div>
                            <div class="dash-stat-sub"><span style="color:#4338ca;">rencana</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-rose">
                        <div class="dash-stat-ico dsi-rose"><i class="fas fa-pause-circle"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Tertunda / Batal</div>
                            <div class="dash-stat-value"><?= (int)$summary['tertunda'] + (int)$summary['tidak_terlaksana'] ?></div>
                            <div class="dash-stat-sub"><span style="color:#be123c;">perlu evaluasi</span></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-violet">
                        <div class="dash-stat-ico dsi-violet"><i class="fas fa-money-bill-wave"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Pagu Anggaran RKT</div>
                            <div class="dash-stat-value dash-stat-value-sm" style="font-size:1.05rem;"><?= rktRupiah($rktTotalAnggaran) ?></div>
                            <div class="dash-stat-sub"><span style="color:#7c3aed;"><?= $rabBatas > 0 ? 'dari pagu RAB ' . rktRupiah($rabBatas) : 'RAB belum diisi' ?></span></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-sm-4 col-xl-3 mb-3">
                    <div class="dash-stat-card tint-teal">
                        <div class="dash-stat-ico dsi-teal"><i class="fas fa-receipt"></i></div>
                        <div class="dash-stat-body">
                            <div class="dash-stat-label">Realisasi Anggaran</div>
                            <div class="dash-stat-value dash-stat-value-sm" style="font-size:1.05rem;"><?= rktRupiah($summary['realisasi']) ?></div>
                            <div class="dash-stat-sub"><span style="color:#0891b2;">tercatat</span></div>
                        </div>
                    </div>
                </div>
            </div>

            <?php if (!empty($summary['per_bidang'])): ?>
            <div class="mb-3">
                <?php foreach ($summary['per_bidang'] as $pb): ?>
                    <span class="rkt-chip"><i class="fas fa-tag"></i><?= htmlspecialchars($pb['bidang']) ?> <strong>(<?= (int)$pb['c'] ?>)</strong></span>
                <?php endforeach; ?>
                <span class="rkt-chip warn"><i class="fas fa-info-circle"></i>Estimasi anggaran tidak sama dengan realisasi</span>
            </div>
            <?php endif; ?>

            <?php
            $unmapped = [];
            foreach ($rows as $r) {
                if (empty($r['rkjm_program_id'])) $unmapped[] = (string)$r['nama_program'];
            }
            ?>
            <?php if (!empty($rkjmLinkedDoc)): ?>
            <div class="alert alert-light border small mb-3 d-flex flex-wrap align-items-center justify-content-between">
                <div>
                    <i class="fas fa-link mr-1"></i>Referensi RKJM: <strong>RKJM <?= (int)$rkjmLinkedDoc['tahun_awal'] ?>-<?= (int)$rkjmLinkedDoc['tahun_akhir'] ?></strong>
                    &middot; <span class="text-muted"><?= count($rkjmOptions) ?> program RKJM memiliki target tahun <?= (int)$doc['tahun'] ?></span>
                </div>
                <span class="badge badge-light border"><?= (int)count($rows) - count($unmapped) ?> dari <?= (int)count($rows) ?> program RKT terpetakan</span>
            </div>
            <?php endif; ?>
            <?php $cov = $prokerCoverage; $cov_color = $cov['persen'] >= 100 ? '#15803d' : ($cov['persen'] >= 60 ? '#b45309' : '#b91c1c'); ?>
            <div class="card mb-3 border-0 shadow-sm" style="border-radius:14px;">
                <div class="card-body p-3">
                    <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:10px;">
                        <div class="d-flex align-items-center flex-wrap" style="gap:8px;">
                            <span class="badge badge-light border font-weight-bold" style="font-size:12px;border-radius:999px;">
                                <i class="fas fa-layer-group text-primary mr-1"></i>Komponen Program Kerja
                            </span>
                            <span class="small text-muted">Program RKT ditarik dari <strong>Komponen Program Kerja</strong> (RKJM &#8594; Komponen &#8594; PKM &#8594; RKT).</span>
                        </div>
                        <div class="d-flex align-items-center flex-wrap" style="gap:6px;">
                            <a href="komponen_program_kerja.php" class="btn btn-outline-primary btn-sm"><i class="fas fa-layer-group"></i> Kelola Komponen</a>
                            <a href="program_kerja.php" class="btn btn-outline-secondary btn-sm"><i class="fas fa-clipboard-list"></i> Program Kerja</a>
                        </div>
                    </div>
                    <div class="progress mb-2" style="height:8px;border-radius:999px;background:#eef1f8;">
                        <div class="progress-bar" role="progressbar" style="width:<?= (int)$cov['persen'] ?>%;background:<?= $cov_color ?>;" aria-valuenow="<?= (int)$cov['persen'] ?>" aria-valuemin="0" aria-valuemax="100"></div>
                    </div>
                    <div class="d-flex flex-wrap align-items-center" style="gap:8px;font-size:12px;">
                        <span class="badge" style="background:#eef1ff;color:#3d4bb3;border-radius:999px;padding:6px 12px;">
                            <strong><?= (int)$cov['tertaut'] ?>/<?= (int)$cov['total'] ?></strong> program RKT tertaut komponen (<?= (int)$cov['persen'] ?>%)
                        </span>
                        <?php if ((int)$cov['lepas'] > 0): ?>
                        <span class="badge" style="background:#fff4e5;color:#a35a00;border-radius:999px;padding:6px 12px;">
                            <i class="fas fa-unlink mr-1"></i><?= (int)$cov['lepas'] ?> belum tertaut
                        </span>
                        <?php endif; ?>
                        <?php if ((int)$cov['tanpa_rkjm'] > 0): ?>
                        <span class="badge" style="background:#f4f5f9;color:#5a6285;border-radius:999px;padding:6px 12px;">
                            <i class="fas fa-book mr-1"></i><?= (int)$cov['tanpa_rkjm'] ?> tanpa tautan RKJM
                        </span>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php if ($rkjmMismatchNames): ?>
            <div class="alert alert-danger small">
                <strong><i class="fas fa-triangle-exclamation mr-1"></i>Validasi RKJM:</strong>
                Program berikut terhubung ke RKJM tetapi tidak sesuai dengan RKJM <?= (int)$rkjmLinkedDoc['tahun_awal'] ?>-<?= (int)$rkjmLinkedDoc['tahun_akhir'] ?> tahun <?= (int)$doc['tahun'] ?> (program tidak ada atau tidak memiliki target tahunan):
                <ul class="mb-0 mt-1">
                    <?php foreach ($rkjmMismatchNames as $nm): ?><li><?= htmlspecialchars($nm) ?></li><?php endforeach; ?>
                </ul>
                <div class="mt-1">Buka Edit program lalu pilih ulang Program RKJM yang sesuai.</div>
            </div>
            <?php endif; ?>
            <?php if ($unmapped): ?>
            <div class="alert alert-warning small">
                <strong><i class="fas fa-unlink mr-1"></i>Belum terpetakan ke RKJM:</strong>
                <?= htmlspecialchars(implode(', ', $unmapped)) ?>.
                Program RKT sebaiknya berasal dari RKJM agar sinkron. Buka Edit program untuk memilih Program RKJM.
            </div>
            <?php endif; ?>
            <?php
            $rabBatas = $rabInfo['available'] ? ($rabInfo['sumber'] > 0 ? $rabInfo['sumber'] : $rabInfo['rencana']) : 0.0;
            $rabOk = $rabInfo['available'] && $rabBatas > 0 && $rktTotalAnggaran <= $rabBatas + 0.005;
            ?>
            <?php if (!$rabInfo['available']): ?>
            <div class="alert alert-secondary small"><i class="fas fa-circle-info mr-1"></i>RAB madrasah belum tersedia. Anggaran RKT belum dapat disinkronkan dengan RAB.</div>
            <?php elseif ($rabBatas <= 0): ?>
            <div class="alert alert-secondary small"><i class="fas fa-circle-info mr-1"></i>RAB madrasah belum memiliki sumber anggaran. Isi sumber anggaran RAB agar pagu RKT dapat disinkronkan.</div>
            <?php elseif (!$rabOk): ?>
            <div class="alert alert-danger small">
                <strong><i class="fas fa-triangle-exclamation mr-1"></i>Pagu anggaran RKT melebihi pagu RAB madrasah.</strong>
                Pagu RKT <strong><?= rktRupiah($rktTotalAnggaran) ?></strong> (jumlah estimasi anggaran program) melebihi pagu RAB <strong><?= rktRupiah($rabBatas) ?></strong> (total sumber anggaran).
                Kurangi anggaran program agar tidak melebihi pagu RAB.
            </div>
            <?php else: ?>
            <div class="alert alert-light border small mb-3 d-flex flex-wrap align-items-center justify-content-between">
                <div><i class="fas fa-scale-balanced mr-1"></i>Pagu anggaran RKT sinkron dengan RAB madrasah <span class="text-muted">(sisa pagu <?= rktRupiah($rabBatas - $rktTotalAnggaran) ?>)</span></div>
                <span class="badge badge-light border">Pagu RKT <?= rktRupiah($rktTotalAnggaran) ?> / Pagu RAB <?= rktRupiah($rabBatas) ?></span>
            </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                    <h4 class="mb-2 mb-md-0">Daftar Program RKT Tahun <?= (int)$doc['tahun'] ?></h4>
                    <div class="text-muted small"><?= (int)$active_templates ?> dari <?= (int)$total_templates ?> template aktif</div>
                </div>
                <div class="card-body">
                    <form method="GET" class="mb-3">
                        <input type="hidden" name="doc" value="<?= (int)$doc['id'] ?>">
                        <div class="row">
                            <div class="col-12 col-md-4 mb-2">
                                <input type="search" name="q" class="form-control simad-filter" placeholder="Cari program, kode, indikator, referensi..." value="<?= htmlspecialchars($q) ?>">
                            </div>
                            <div class="col-6 col-md-2 mb-2">
                                <select name="bidang" class="form-control simad-filter">
                                    <option value="">Semua Bidang</option>
                                    <?php foreach ($fields as $f): ?>
                                        <option value="<?= (int)$f['id'] ?>" <?= $f_field === (int)$f['id'] ? 'selected' : '' ?>><?= htmlspecialchars($f['nama']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-2 mb-2">
                                <select name="status" class="form-control simad-filter">
                                    <option value="">Semua Status</option>
                                    <?php foreach ($prog_status_opts as $k => $v): ?>
                                        <option value="<?= htmlspecialchars($k) ?>" <?= $f_status === $k ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-6 col-md-3 mb-2">
                                <select name="pj" class="form-control simad-filter">
                                    <option value="">Semua PJ</option>
                                    <?php foreach ($pj_options as $pj): ?>
                                        <option value="<?= htmlspecialchars($pj) ?>" <?= $f_pj === $pj ? 'selected' : '' ?>><?= htmlspecialchars(rkt_excerpt($pj, 28)) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap">
                            <button class="btn btn-primary mr-2 mb-1" type="submit"><i class="fas fa-filter mr-1"></i>Terapkan</button>
                            <a class="btn btn-light mb-1" href="rkt.php?doc=<?= (int)$doc['id'] ?>"><i class="fas fa-undo mr-1"></i>Reset</a>
                        </div>
                    </form>


                    <?php if (!$rows): ?>
                    <div class="rkt-empty my-2">
                        <i class="fas fa-inbox fa-2x text-muted mb-2 d-block"></i>
                        <div class="text-muted">Belum ada program pada filter ini. Tambah program, ambil dari RKJM, atau gunakan template.</div>
                    </div>
                    <?php else: ?>
                    <div class="rkt-card-grid mb-3">
                    <?php $no = 0; foreach ($rows as $r): $no++; ?>
                    <div class="rkt-card">
                        <div class="rkt-card-head">
                            <div class="rkt-card-head-top">
                                <span class="rkt-kode"><?= htmlspecialchars($r['kode_program'] ?: '—') ?></span>
                                <span class="rkt-status-pill status-<?= htmlspecialchars($r['status']) ?>">
                                    <i class="fas fa-circle" style="font-size:.5rem;"></i>
                                    <?= htmlspecialchars($prog_status_opts[$r['status']] ?? $r['status']) ?>
                                </span>
                            </div>
                            <div class="rkt-nama"><?= htmlspecialchars($r['nama_program']) ?></div>
                            <div class="rkt-card-tags">
                                <span class="rkt-bidang"><?= htmlspecialchars(rkt_excerpt($r['bidang_nama'], 40)) ?></span>
                                <?php if (!empty($r['rkjm_referensi'])): ?>
                                    <span class="rkt-src-chip"><i class="fas fa-link mr-1"></i><?= htmlspecialchars(rkt_excerpt($r['rkjm_referensi'], 46)) ?></span>
                                <?php else: ?>
                                    <span class="rkt-unlinked"><i class="fas fa-unlink mr-1"></i>Belum Terhubung ke RKJM</span>
                                <?php endif; ?>
                                <?php if (!empty($r['proker_detail_id']) || !empty($r['proker_kerja_id'])): ?>
                                    <span class="rkt-src-chip" style="background:#eaf8f2;border-color:#c9ecdc;color:#1f6f5c;"><i class="fas fa-layer-group mr-1"></i>Proker</span>
                                <?php endif; ?>
                            </div>
                        </div>
                        <div class="rkt-card-body">
                            <div>
                                <div class="rkt-field-label">Tujuan</div>
                                <div class="rkt-field-val ellipsis" title="<?= htmlspecialchars((string)$r['tujuan']) ?>"><?= htmlspecialchars(rkt_excerpt($r['tujuan'], 120)) ?></div>
                            </div>
                            <div>
                                <div class="rkt-field-label">Target Tahunan</div>
                                <div class="rkt-field-val ellipsis" title="<?= htmlspecialchars((string)$r['target_tahunan']) ?>"><?= htmlspecialchars(rkt_excerpt($r['target_tahunan'], 120)) ?></div>
                            </div>
                            <div class="rkt-field-full">
                                <div class="rkt-field-label">Indikator Keberhasilan</div>
                                <div class="rkt-field-val ellipsis" title="<?= htmlspecialchars((string)$r['indikator']) ?>"><?= htmlspecialchars(rkt_excerpt($r['indikator'], 160)) ?></div>
                            </div>
                            <div>
                                <div class="rkt-field-label">Penanggung Jawab</div>
                                <div class="rkt-field-val"><?= htmlspecialchars(rkt_excerpt($r['penanggung_jawab'], 36)) ?></div>
                            </div>
                            <div>
                                <div class="rkt-field-label">Jadwal</div>
                                <div class="rkt-field-val"><?= htmlspecialchars(rkt_rentang($r['jadwal_mulai'], $r['jadwal_selesai'])) ?></div>
                            </div>
                            <div>
                                <div class="rkt-field-label">Anggaran</div>
                                <div class="rkt-card-anggaran"><?= rktRupiah($r['estimasi_anggaran']) ?></div>
                                <div class="rkt-card-sumber"><?= htmlspecialchars(rkt_excerpt($r['sumber_dana'], 30)) ?></div>
                            </div>
                            <div>
                                <div class="rkt-field-label">Kegiatan</div>
                                <div class="rkt-field-val">
                                    <?php if ((int)$r['activity_count'] > 0): ?>
                                        <span class="badge badge-light border"><?= (int)$r['activity_count'] ?> kegiatan</span>
                                    <?php else: ?>
                                        <span class="badge badge-warning text-dark">Belum ada kegiatan</span>
                                        <div class="small text-muted mt-1">Isi kegiatan pada RKJM terkait, lalu sinkronkan.</div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        <div class="rkt-card-foot">
                            <div class="rkt-actions">
                                <button type="button" class="btn btn-rkt-detail btn-sm" data-id="<?= (int)$r['id'] ?>" title="Lihat detail">
                                    <i class="fas fa-eye"></i><span class="btn-text"> Detail</span>
                                </button>
                                <?php if ($is_editable): ?>
                                    <button type="button" class="btn btn-rkt-edit btn-sm" data-id="<?= (int)$r['id'] ?>" title="Edit">
                                        <i class="fas fa-edit"></i><span class="btn-text"> Edit</span>
                                    </button>
                                    <button type="button" class="btn btn-rkt-duplicate btn-icon-only btn-sm" data-id="<?= (int)$r['id'] ?>" title="Duplikasi">
                                        <i class="fas fa-clone"></i>
                                    </button>
                                    <button type="button" class="btn btn-rkt-delete btn-icon-only btn-sm" data-id="<?= (int)$r['id'] ?>" data-name="<?= htmlspecialchars($r['nama_program'], ENT_QUOTES) ?>" title="Hapus">
                                        <i class="fas fa-trash"></i>
                                    </button>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <div class="d-flex flex-wrap justify-content-between align-items-center">
                        <div class="text-muted small">Total <strong><?= $total_rows ?></strong> program</div>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</section>
</div>

<!-- Modal Dokumen -->
<div class="modal fade" id="docModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <form id="docForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="docModalTitle">Dokumen RKT</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body rkt-modal">
                    <input type="hidden" name="id" value="<?= (int)$docDefaults['id'] ?>">
                    <div class="row">
                        <div class="col-md-7 form-group">
                            <label>Nama Madrasah</label>
                            <input type="text" name="nama_madrasah" class="form-control" value="<?= htmlspecialchars($docDefaults['nama_madrasah']) ?>" readonly>
                            <small class="text-muted">Mengikuti pengaturan madrasah.</small>
                        </div>
                        <div class="col-md-5 form-group">
                            <label>Tahun Pelaksanaan</label>
                            <input type="number" name="tahun" class="form-control" min="1901" max="2155" value="<?= (int)$docDefaults['tahun'] ?>" required>
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Kecamatan</label>
                            <input type="text" name="kecamatan" class="form-control" value="<?= htmlspecialchars($docDefaults['kecamatan']) ?>" placeholder="Nama kecamatan">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Nama Pengawas Madrasah</label>
                            <input type="text" name="nama_pengawas" class="form-control" value="<?= htmlspecialchars($docDefaults['nama_pengawas']) ?>" placeholder="Nama pengawas madrasah">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Nomor Dokumen</label>
                            <input type="text" name="nomor_dokumen" class="form-control" value="<?= htmlspecialchars($docDefaults['nomor_dokumen']) ?>" placeholder="Opsional">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Status Dokumen</label>
                            <select name="status" class="form-control">
                                <?php foreach ($doc_status_opts as $k => $v): ?>
                                    <option value="<?= htmlspecialchars($k) ?>" <?= $docDefaults['status'] === $k ? 'selected' : '' ?>><?= htmlspecialchars($v) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Referensi Dokumen RKJM</label>
                        <select name="rkjm_document_id" class="form-control" id="doc-rkjm-select">
                            <option value="">Tanpa referensi RKJM (RKT mandiri)</option>
                            <?php foreach ($rkjmDocs as $rd): ?>
                                <option value="<?= (int)$rd['id'] ?>" <?= (int)$docDefaults['rkjm_document_id'] === (int)$rd['id'] ? 'selected' : '' ?>>
                                    <?= (int)$rd['tahun_awal'] ?>-<?= (int)$rd['tahun_akhir'] ?><?= !empty($rd['nomor_dokumen']) ? ' | ' . htmlspecialchars($rd['nomor_dokumen']) : '' ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small class="text-muted">Visi, misi, tujuan, dan dasar penyusunan otomatis mengikuti dokumen RKJM yang dipilih. Ubah data tersebut melalui menu <strong>Pengaturan RKJM</strong> agar tidak terjadi duplikasi data.</small>
                    </div>
                    <div class="alert alert-light border py-2 small d-none" id="rkt-sync-note">
                        <i class="fas fa-link mr-1"></i>Data berikut tersinkron dari Pengaturan RKJM dan hanya dapat diubah di sana.
                    </div>

                    <div class="rkt-section-title">Kata Pengantar dan Latar Belakang</div>
                    <div class="form-group">
                        <label>Kata Pengantar</label>
                        <textarea name="kata_pengantar" class="form-control rkt-editor" rows="4" placeholder="Tuliskan kata pengantar RKT..."><?= htmlspecialchars($docDefaults['kata_pengantar'], ENT_NOQUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label>Latar Belakang</label>
                        <textarea name="latar_belakang" class="form-control rkt-editor" rows="5" placeholder="Tuliskan latar belakang penyusunan RKT..."><?= htmlspecialchars($docDefaults['latar_belakang'], ENT_NOQUOTES, 'UTF-8') ?></textarea>
                    </div>

                    <div class="rkt-section-title">Visi, Misi, dan Tujuan</div>
                    <div class="form-group">
                        <label>Visi Madrasah</label>
                        <textarea name="visi" class="form-control rkt-editor rkt-sync-field" rows="4" readonly><?= htmlspecialchars($docDefaults['visi'], ENT_NOQUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label>Misi Madrasah</label>
                        <textarea name="misi" class="form-control rkt-editor rkt-sync-field" rows="5" readonly><?= htmlspecialchars($docDefaults['misi'], ENT_NOQUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label>Tujuan Pengembangan</label>
                        <textarea name="tujuan_pengembangan" class="form-control rkt-editor rkt-sync-field" rows="4" readonly><?= htmlspecialchars($docDefaults['tujuan_pengembangan'], ENT_NOQUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="form-group">
                        <label>Dasar Penyusunan</label>
                        <textarea name="dasar_penyusunan" class="form-control rkt-editor rkt-sync-field" rows="4" readonly><?= htmlspecialchars($docDefaults['dasar_penyusunan'], ENT_NOQUOTES, 'UTF-8') ?></textarea>
                    </div>
                    <div class="row">
                        <div class="col-md-4 form-group">
                            <label>Tanggal Penyusunan</label>
                            <input type="date" name="tanggal_penyusunan" class="form-control" value="<?= htmlspecialchars((string)$docDefaults['tanggal_penyusunan']) ?>">
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Nama Kepala Madrasah</label>
                            <input type="text" name="nama_kepala" class="form-control" value="<?= htmlspecialchars($docDefaults['nama_kepala']) ?>" readonly>
                            <small class="text-muted">Mengikuti pengaturan madrasah.</small>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Catatan Tambahan</label>
                            <input type="text" name="catatan" class="form-control" value="<?= htmlspecialchars($docDefaults['catatan']) ?>">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Dokumen</button>
                </div>
            </form>
        </div>
    </div>
</div>

<?php if ($doc): ?>
<!-- Modal Program -->
<div class="modal fade" id="programModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <form id="programForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="programModalTitle">Program RKT</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body rkt-modal">
                    <input type="hidden" name="id" value="0">
                    <input type="hidden" name="urutan" value="0">
                    <div class="alert alert-info py-2 rkt-mismatch" id="program-rkjm-info"></div>
                    <div class="form-group">
                        <label>Program RKJM (sinkron)</label>
                        <select name="rkjm_program_id" class="form-control" id="prog-rkjm-select">
                            <option value="">— Program mandiri (tidak terhubung ke RKJM) —</option>
                        </select>
                        <small class="text-muted" id="prog-rkjm-note">Program RKT mengikuti program RKJM yang dipilih.</small>
                    </div>
                    <div class="row">
                        <div class="col-md-7 form-group">
                            <label>Nama Program</label>
                            <input type="text" name="nama_program" class="form-control" required>
                        </div>
                        <div class="col-md-5 form-group">
                            <label>Kode Program</label>
                            <input type="text" name="kode_program" class="form-control" placeholder="Opsional">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Bidang Pengembangan</label>
                            <select name="field_id" class="form-control">
                                <option value="">Lainnya / belum ditentukan</option>
                                <?php foreach ($fields as $f): ?>
                                    <option value="<?= (int)$f['id'] ?>"><?= htmlspecialchars($f['nama']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Status Pelaksanaan</label>
                            <div class="form-control-plaintext small text-muted" style="min-height:38px;padding-top:0;">
                                Otomatis mengikuti jadwal: kosong = Belum Dimulai, ada jadwal = Berjalan, lewat tanggal selesai = Selesai.
                            </div>
                            <input type="hidden" name="status" value="belum_dimulai">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Jadwal Mulai</label>
                            <input type="date" name="jadwal_mulai" class="form-control">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Jadwal Selesai</label>
                            <input type="date" name="jadwal_selesai" class="form-control">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Kondisi Awal / Latar Belakang</label>
                        <textarea name="kondisi_awal" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Tujuan Program</label>
                        <textarea name="tujuan" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Sasaran</label>
                        <textarea name="sasaran" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Indikator Keberhasilan</label>
                        <textarea name="indikator" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Target Tahunan</label>
                        <textarea name="target_tahunan" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Penanggung Jawab</label>
                            <input type="text" name="penanggung_jawab" class="form-control">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Estimasi Anggaran (tahunan)</label>
                            <input type="text" name="estimasi_anggaran" class="form-control rkt-rupiah" inputmode="numeric" placeholder="0">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Sumber Dana</label>
                            <input type="text" name="sumber_dana" class="form-control">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Output yang Diharapkan</label>
                            <input type="text" name="output" class="form-control">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Monitoring dan Evaluasi</label>
                        <textarea name="monitoring_evaluasi" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Catatan</label>
                        <textarea name="catatan" class="form-control" rows="2"></textarea>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Program</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Detail -->
<div class="modal fade" id="detailModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Detail Program RKT</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body" id="detailBody">
                <div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Memuat...</div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Tutup</button>
                <button type="button" class="btn btn-primary" id="btn-detail-edit"><i class="fas fa-edit mr-1"></i>Edit Program</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Kegiatan -->
<div class="modal fade" id="activityModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <form id="activityForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="activityModalTitle">Kegiatan Program</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body rkt-modal">
                    <input type="hidden" name="id" value="0">
                    <input type="hidden" name="program_id" value="0">
                    <input type="hidden" name="urutan" value="0">
                    <div class="form-group">
                        <label>Nama Kegiatan</label>
                        <input type="text" name="nama_kegiatan" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Tujuan Kegiatan</label>
                        <textarea name="tujuan" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Indikator Keberhasilan</label>
                        <textarea name="indikator" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="row">
                        <div class="col-md-4 form-group">
                            <label>Target / Volume</label>
                            <input type="text" name="target_volume" class="form-control">
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Satuan</label>
                            <input type="text" name="satuan" class="form-control" placeholder="kegiatan, orang, persen...">
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Status</label>
                            <div class="form-control-plaintext small text-muted" style="min-height:38px;padding-top:0;">
                                Otomatis dari jadwal kegiatan.
                            </div>
                            <input type="hidden" name="status" value="belum_dimulai">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Jadwal Mulai</label>
                            <input type="date" name="jadwal_mulai" class="form-control">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Jadwal Selesai</label>
                            <input type="date" name="jadwal_selesai" class="form-control">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Penanggung Jawab</label>
                            <input type="text" name="penanggung_jawab" class="form-control">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Estimasi Biaya</label>
                            <input type="text" name="estimasi_biaya" class="form-control rkt-rupiah" inputmode="numeric" placeholder="0">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Sumber Dana</label>
                            <input type="text" name="sumber_dana" class="form-control">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Output yang Diharapkan</label>
                            <input type="text" name="output" class="form-control">
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Kegiatan</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Monitoring -->
<div class="modal fade" id="monitoringModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <form id="monitoringForm">
                <div class="modal-header">
                    <h5 class="modal-title" id="monitoringModalTitle">Monitoring dan Evaluasi</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
                </div>
                <div class="modal-body rkt-modal">
                    <input type="hidden" name="id" value="0">
                    <input type="hidden" name="program_id" value="0">
                    <input type="hidden" name="activity_id" value="0">
                    <div class="alert alert-light border py-2" id="monitoring-scope"></div>
                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label>Tanggal Pelaksanaan / Evaluasi</label>
                            <input type="date" name="tanggal_pelaksanaan" class="form-control">
                        </div>
                        <div class="col-md-6 form-group">
                            <label>Status Pelaksanaan</label>
                            <div class="form-control-plaintext small text-muted" style="min-height:38px;padding-top:0;">
                                Mengikuti status otomatis program/kegiatan (dari jadwal).
                            </div>
                            <input type="hidden" name="status_pelaksanaan" value="belum_dimulai">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Target</label>
                        <textarea name="target" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Realisasi</label>
                        <textarea name="realisasi" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="row">
                        <div class="col-md-4 form-group">
                            <label>Persentase Capaian (%)</label>
                            <input type="number" name="persentase_capaian" class="form-control" min="0" max="100" step="0.01" placeholder="Opsional">
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Penilaian Kualitatif</label>
                            <select name="penilaian_kualitatif" class="form-control">
                                <option value="">-</option>
                                <option value="Sangat Baik">Sangat Baik</option>
                                <option value="Baik">Baik</option>
                                <option value="Cukup">Cukup</option>
                                <option value="Kurang">Kurang</option>
                            </select>
                        </div>
                        <div class="col-md-4 form-group">
                            <label>Realisasi Biaya</label>
                            <input type="text" name="realisasi_biaya" class="form-control rkt-rupiah" inputmode="numeric" placeholder="0">
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Kendala</label>
                        <textarea name="kendala" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Tindak Lanjut</label>
                        <textarea name="tindak_lanjut" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Output Aktual</label>
                        <textarea name="output_aktual" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Bukti Pelaksanaan / Dokumen Pendukung</label>
                        <textarea name="bukti" class="form-control" rows="2" placeholder="Nama dokumen, tautan, atau nomor arsip"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Catatan Evaluasi</label>
                        <textarea name="catatan_evaluasi" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="form-group">
                        <label>Penanggung Jawab Evaluasi</label>
                        <input type="text" name="petugas_evaluasi" class="form-control">
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Monitoring</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- Modal Template -->
<div class="modal fade" id="templateModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Gunakan Template RKT</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="row mb-2">
                    <div class="col-md-7 mb-2"><input type="search" id="tpl-search" class="form-control" placeholder="Cari kode, nama program, atau bidang..."></div>
                    <div class="col-md-5 mb-2">
                        <select id="tpl-field" class="form-control">
                            <option value="">Semua Bidang</option>
                            <?php foreach ($fields as $f): ?>
                                <option value="<?= htmlspecialchars($f['nama']) ?>"><?= htmlspecialchars($f['nama']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="alert alert-light border py-2 d-flex flex-wrap justify-content-between align-items-center">
                    <span>Template aktif: <strong><?= (int)$active_templates ?></strong>. Program dan kegiatan disalin sebagai data RKT yang dapat diedit terpisah.</span>
                    <a href="rkt_template.php" target="_blank" class="btn btn-sm btn-outline-secondary mt-1"><i class="fas fa-layer-group mr-1"></i>Kelola Template</a>
                </div>
                <div class="table-responsive" id="rkt-tpl-list">
                    <table class="table table-sm table-hover rkt-table">
                        <thead>
                            <tr>
                                <th style="width:34px"><input type="checkbox" id="tpl-check-all"></th>
                                <th>Kode</th>
                                <th>Bidang</th>
                                <th>Nama Program</th>
                                <th>Kegiatan</th>
                                <th>Target</th>
                                <th>Anggaran</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (!$tpl_rows): ?>
                                <tr><td colspan="7" class="text-center text-muted py-4">Belum ada template aktif. Tambahkan melalui Kelola Template RKT.</td></tr>
                            <?php endif; ?>
                            <?php foreach ($tpl_rows as $t): ?>
                                <tr class="rkt-tpl-row" data-bidang="<?= htmlspecialchars($t['bidang_nama']) ?>" data-search="<?= htmlspecialchars(strtolower($t['kode'] . ' ' . $t['nama_program'] . ' ' . $t['bidang_nama'])) ?>">
                                    <td><input type="checkbox" class="tpl-check" value="<?= (int)$t['id'] ?>"></td>
                                    <td><small><?= htmlspecialchars($t['kode']) ?></small></td>
                                    <td><small><?= htmlspecialchars(rkt_excerpt($t['bidang_nama'], 30)) ?></small></td>
                                    <td>
                                        <div class="rkt-nama"><?= htmlspecialchars($t['nama_program']) ?></div>
                                        <small class="text-muted"><?= htmlspecialchars(rkt_excerpt($t['indikator'], 70)) ?></small>
                                    </td>
                                    <td class="text-center"><span class="badge badge-light border"><?= (int)$t['activity_count'] ?></span></td>
                                    <td><small><?= htmlspecialchars(rkt_excerpt($t['target'], 34)) ?></small></td>
                                    <td class="text-nowrap"><small><?= rktRupiah($t['estimasi_anggaran']) ?></small></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <div class="alert alert-secondary py-2 mt-3 mb-0 d-flex flex-wrap justify-content-between align-items-center">
                    <span>Dipilih: <strong id="tpl-selected-count">0</strong> program</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-1" id="tpl-clear"><i class="fas fa-eraser mr-1"></i>Bersihkan Pilihan</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-success" id="tpl-apply"><i class="fas fa-copy mr-1"></i>Terapkan ke RKT</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Komponen Program Kerja -->
<div class="modal fade" id="prokerModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Tarik Program dari Komponen Program Kerja</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-light border py-2">
                    Program ditarik dari <strong>Komponen Program Kerja</strong> (master RKJM ke-2) tahun ajaran
                    <strong><?= htmlspecialchars(rktProkerTahunAjaran((int)$doc['tahun'])) ?></strong> dan tetap menyimpan tautan RKJM.
                    Data RKT yang sudah ada tidak ditimpa.
                </div>
                <div class="row mb-2">
                    <div class="col-md-8 mb-2"><input type="search" id="proker-search" class="form-control" placeholder="Cari komponen, program, atau kegiatan..."></div>
                    <div class="col-md-4 mb-2">
                        <select id="proker-filter" class="form-control">
                            <option value="">Semua Komponen</option>
                            <option value="belum">Belum masuk RKT</option>
                            <option value="sudah">Sudah masuk RKT</option>
                        </select>
                    </div>
                </div>
                <div class="table-responsive" id="rkt-proker-list">
                    <div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Memuat komponen...</div>
                </div>
                <div class="alert alert-secondary py-2 mt-3 mb-0 d-flex flex-wrap justify-content-between align-items-center">
                    <span>Dipilih: <strong id="proker-selected-count">0</strong> program</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-1" id="proker-clear"><i class="fas fa-eraser mr-1"></i>Bersihkan Pilihan</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-success" id="proker-apply"><i class="fas fa-layer-group mr-1"></i>Tarik ke RKT</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal RKJM -->
<div class="modal fade" id="rkjmModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Ambil Program dari RKJM Tahun <?= (int)$doc['tahun'] ?></h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="alert alert-light border py-2">
                    Program RKJM yang memiliki target pada tahun <strong><?= (int)$doc['tahun'] ?></strong> akan disalin ke RKT, beserta estimasi anggaran tahunan dan sumber dana yang disinkronkan dari RKJM.
                </div>
                <div class="form-group">
                    <label>Dokumen RKJM Sumber</label>
                    <select id="rkjm-doc-select" class="form-control">
                        <?php if (!$rkjmDocs): ?><option value="">Belum ada dokumen RKJM</option><?php endif; ?>
                        <?php foreach ($rkjmDocs as $rd): ?>
                            <option value="<?= (int)$rd['id'] ?>" <?= (int)($doc['rkjm_document_id'] ?? 0) === (int)$rd['id'] ? 'selected' : '' ?>>
                                RKJM <?= (int)$rd['tahun_awal'] ?>-<?= (int)$rd['tahun_akhir'] ?><?= !empty($rd['nomor_dokumen']) ? ' | ' . htmlspecialchars($rd['nomor_dokumen']) : '' ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="table-responsive" id="rkt-rkjm-list">
                    <div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Memuat program RKJM...</div>
                </div>
                <div class="alert alert-secondary py-2 mt-3 mb-0 d-flex flex-wrap justify-content-between align-items-center">
                    <span>Dipilih: <strong id="rkjm-selected-count">0</strong> program</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-1" id="rkjm-clear"><i class="fas fa-eraser mr-1"></i>Bersihkan Pilihan</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                <button type="button" class="btn btn-success" id="rkjm-apply"><i class="fas fa-project-diagram mr-1"></i>Tambahkan ke RKT</button>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<?php include '../templates/footer.php'; ?>
<script>
(function(){
    var RKT = {
        csrf: <?= json_encode($csrf) ?>,
        docId: <?= $doc ? (int)$doc['id'] : 0 ?>,
        tahun: <?= (int)$activeYear ?>,
        editable: <?= $is_editable ? 'true' : 'false' ?>,
        hasDoc: <?= $doc ? 'true' : 'false' ?>,
        ajax: 'rkt_ajax.php',
        doc: <?= json_encode($doc, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
        defaults: <?= json_encode($docDefaults, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
        rkjmSync: <?= json_encode($rkjmSync, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
        school: {
            nama_madrasah: <?= json_encode((string)($school['nama_madrasah'] ?? '')) ?>,
            nama_kepala: <?= json_encode((string)($school['nama_kepala'] ?: ($school['kepala_madrasah'] ?? ''))) ?>
        }
    };
    window.RKT = RKT;

    // Ubah hasil $(form).serialize() menjadi objek agar tidak dipecah per karakter oleh Object.assign.
    function serializeToObject(str){
        var out = {};
        (str || '').split('&').forEach(function(pair){
            if (!pair) return;
            var idx = pair.indexOf('=');
            var key = idx < 0 ? pair : pair.slice(0, idx);
            var val = idx < 0 ? '' : pair.slice(idx + 1);
            key = decodeURIComponent(key.replace(/\+/g, ' '));
            val = decodeURIComponent(val.replace(/\+/g, ' '));
            if (!Object.prototype.hasOwnProperty.call(out, key)) {
                out[key] = val;
            } else {
                if (!Array.isArray(out[key])) out[key] = [out[key]];
                out[key].push(val);
            }
        });
        return out;
    }

    function post(action, data){
        var extra = typeof data === 'string' ? serializeToObject(data) : (data || {});
        var payload = $.extend({action: action, csrf_token: RKT.csrf, document_id: RKT.docId}, extra);
        return $.ajax({
            url: RKT.ajax,
            type: 'POST',
            data: payload,
            dataType: 'json',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-Token': RKT.csrf}
        });
    }
    window.RKTpost = post;

    function swalOk(msg){ Swal.fire({icon:'success', title:msg, timer:1800, showConfirmButton:false}); }
    function swalErr(msg){ Swal.fire({icon:'error', title:'Gagal', text: msg || 'Terjadi kesalahan'}); }
    function swalWarn(title, text){ Swal.fire({icon:'warning', title:title, text:text}); }
    function reload(){ setTimeout(function(){ location.reload(); }, 650); }
    function esc(s){ return $('<div>').text(s === null || s === undefined ? '' : s).html(); }

    function fmtRupiah(v){
        var s=(v+'').trim().replace(/[^0-9]/g,'').replace(/^0+(?=\d)/,'');
        return s ? s.replace(/\B(?=(\d{3})+(?!\d))/g,'.') : '';
    }
    // Format nilai numerik dari database (mis. 3000000.00) tanpa mencampur bagian desimal.
    function fmtRupiahValue(v){
        var n = parseFloat(v);
        if (!isFinite(n)) n = 0;
        n = Math.round(n);
        return n ? String(n).replace(/\B(?=(\d{3})+(?!\d))/g,'.') : '0';
    }
    function fmtDateIndo(s){
        if (!s) return '';
        var parts = String(s).split('-');
        if (parts.length === 3) return parts[2] + '/' + parts[1] + '/' + parts[0];
        return s;
    }
    function fmtRentangIndo(m, s){
        var fm = fmtDateIndo(m);
        var fs = fmtDateIndo(s);
        if (fm && fs) return fm + ' s.d. ' + fs;
        if (fm || fs) return fm || fs;
        return '-';
    }
    $(document).on('input', 'input.rkt-rupiah', function(){ this.value = fmtRupiah(this.value); });

    $('#rkt-year-switch').on('change', function(){ location.href = 'rkt.php?tahun=' + $(this).val(); });

    // Editor kaya teks (TinyMCE) untuk dokumen RKT.
    var rktEditorsInitialized = false;
    function initRktEditors(){
        if (typeof tinymce === 'undefined') return;
        if (rktEditorsInitialized) { syncDocFromRkjm(); return; }
        rktEditorsInitialized = true;
        tinymce.init({
            selector: '.rkt-editor',
            height: 240,
            menubar: false,
            branding: false,
            promotion: false,
            license_key: 'gpl',
            plugins: 'lists link table code fullscreen',
            toolbar: 'undo redo | blocks | bold italic underline strikethrough | bullist numlist | alignleft aligncenter alignright alignjustify | table | link hr | removeformat | code fullscreen',
            block_formats: 'Paragraf=p; Heading 3=h3; Heading 4=h4; Kutipan=blockquote',
            formats: { underline: { inline: 'u', exact: true }, strikethrough: { inline: 's', exact: true } },
            content_style: "body{font-family:system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif;font-size:14px;line-height:1.55;margin:10px 12px;color:#2b3252}"
                + " p{margin:0 0 8px}"
                + " ul{list-style:disc outside;padding-left:24px;margin:0 0 8px}"
                + " ol{list-style:decimal outside;padding-left:24px;margin:0 0 8px}"
                + " li{margin-bottom:2px}"
                + " blockquote{border-left:3px solid #d9def8;margin:0 0 8px;padding:4px 12px;color:#4b54a6}",
            setup: function (editor) {
                editor.on('change keyup', function(){ editor.save(); });
                editor.on('init', function(){ syncDocFromRkjm(); });
            }
        });
    }
    function syncDocFromRkjm(){
        var id = $('#doc-rkjm-select').val();
        var src = id && RKT.rkjmSync ? RKT.rkjmSync[id] : null;
        $('#docForm').find('.rkt-sync-field').each(function(){
            var name = this.name;
            var ta = this;
            var ed = (typeof tinymce !== 'undefined') ? tinymce.get(ta.id) : null;
            if (src) {
                if (ed) ed.setContent(src[name] || '');
                ta.value = src[name] || '';
            }
            if (ed) ed.mode.set(src ? 'readonly' : 'design');
            else ta.readOnly = !!src;
            $(ta).toggleClass('bg-light', !!src);
        });
        $('#rkt-sync-note').toggleClass('d-none', !src);
    }
    $('#doc-rkjm-select').on('change', syncDocFromRkjm);
    $('#docModal').on('shown.bs.modal', initRktEditors);

    function setFieldVal(f, name, val){
        var ta = f.find('[name=' + name + ']')[0];
        if (!ta) return;
        if (typeof tinymce !== 'undefined' && tinymce.get(ta.id)) {
            tinymce.get(ta.id).setContent(val || '');
        }
        $(ta).val(val || '');
    }
    function openDocForm(isNew){
        var d = RKT.doc || {};
        var f = $('#docForm');
        f[0].reset();
        f.find('[name=id]').val(isNew ? 0 : (d.id || 0));
        f.find('[name=nama_madrasah]').val(isNew ? (RKT.defaults.nama_madrasah || RKT.school.nama_madrasah) : (d.nama_madrasah || ''));
        f.find('[name=kecamatan]').val(isNew ? (RKT.defaults.kecamatan || '') : (d.kecamatan || ''));
        f.find('[name=nama_pengawas]').val(isNew ? (RKT.defaults.nama_pengawas || '') : (d.nama_pengawas || ''));
        f.find('[name=nomor_dokumen]').val(isNew ? '' : (d.nomor_dokumen || ''));
        f.find('[name=tahun]').val(isNew ? RKT.tahun : (d.tahun || RKT.tahun));
        f.find('[name=rkjm_document_id]').val(isNew ? (RKT.defaults.rkjm_document_id || '') : (d.rkjm_document_id || ''));
        setFieldVal(f, 'visi', isNew ? '' : (d.visi || ''));
        setFieldVal(f, 'misi', isNew ? '' : (d.misi || ''));
        setFieldVal(f, 'tujuan_pengembangan', isNew ? '' : (d.tujuan_pengembangan || ''));
        setFieldVal(f, 'dasar_penyusunan', isNew ? '' : (d.dasar_penyusunan || ''));
        setFieldVal(f, 'kata_pengantar', isNew ? '' : (d.kata_pengantar || ''));
        setFieldVal(f, 'latar_belakang', isNew ? '' : (d.latar_belakang || ''));
        f.find('[name=tanggal_penyusunan]').val(isNew ? '' : (d.tanggal_penyusunan || ''));
        f.find('[name=nama_kepala]').val(isNew ? (RKT.defaults.nama_kepala || RKT.school.nama_kepala) : (d.nama_kepala || ''));
        f.find('[name=status]').val(isNew ? 'draf' : (d.status || 'draf'));
        f.find('[name=catatan]').val(isNew ? '' : (d.catatan || ''));
        syncDocFromRkjm();
        $('#docModalTitle').text(isNew ? 'Buat Dokumen RKT' : 'Pengaturan Dokumen RKT');
        $('#docModal').modal('show');
    }
    $('#btn-doc-form').on('click', function(){ openDocForm(!RKT.hasDoc); });
    $('#btn-create-doc').on('click', function(){ openDocForm(true); });

    $('#docForm').on('submit', function(e){
        e.preventDefault();
        if (typeof tinymce !== 'undefined') tinymce.triggerSave();
        var $btn = $(this).find('button[type=submit]').prop('disabled', true);
        post('save_document', $(this).serialize()).done(function(res){
            if (res.success) {
                swalOk(res.message || 'Dokumen disimpan');
                setTimeout(function(){ location.href = 'rkt.php?doc=' + (res.document_id || RKT.docId); }, 700);
            } else {
                swalErr(res.message);
                $btn.prop('disabled', false);
            }
        }).fail(function(xhr){
            swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal menyimpan dokumen');
            $btn.prop('disabled', false);
        });
    });

    if (!RKT.editable || !RKT.hasDoc) return;

    var RKJM_OPTS = {};
    function loadRkjmOptions(cb){
        post('rkjm_program_options', {}).done(function(res){
            var $sel = $('#prog-rkjm-select');
            $sel.find('option[value!=""]').remove();
            RKJM_OPTS = {};
            if (res.success && res.data) {
                res.data.forEach(function(o){
                    RKJM_OPTS[String(o.id)] = o;
                    $sel.append($('<option>').val(o.id).text((o.kode_program ? o.kode_program + ' - ' : '') + o.nama_program + ' [' + (o.bidang_nama || '-') + ']'));
                });
                $('#prog-rkjm-note').text('Program RKJM ' + (res.source ? res.source.tahun_awal + '-' + res.source.tahun_akhir : '') + ' yang memiliki target tahun ' + res.tahun + '.');
            } else {
                $('#prog-rkjm-note').text((res && res.message) || 'Belum ada program RKJM untuk tahun ini.');
            }
            if (cb) cb();
        });
    }
    function syncProgramFromRkjm(){
        var o = RKJM_OPTS[String($('#prog-rkjm-select').val() || '')];
        var f = $('#programForm');
        if (!o) { $('#program-rkjm-info').html('<i class="fas fa-unlink mr-1"></i>Program ini belum terhubung ke RKJM.').show(); return; }
        f.find('[name=kode_program]').val(o.kode_program || '');
        f.find('[name=nama_program]').val(o.nama_program || '');
        f.find('[name=field_id]').val(o.field_id || '');
        f.find('[name=kondisi_awal]').val(o.kondisi_awal || '');
        f.find('[name=tujuan]').val(o.tujuan || '');
        f.find('[name=sasaran]').val(o.sasaran || '');
        f.find('[name=indikator]').val(o.indikator || '');
        f.find('[name=target_tahunan]').val(o.target_tahunan || '');
        f.find('[name=penanggung_jawab]').val(o.penanggung_jawab || '');
        f.find('[name=estimasi_anggaran]').val(o.anggaran_tahunan ? fmtRupiahValue(o.anggaran_tahunan) : '');
        f.find('[name=sumber_dana]').val(o.sumber_dana || '');
        f.find('[name=output]').val(o.kegiatan_utama || '');
        f.find('[name=monitoring_evaluasi]').val(o.monitoring_evaluasi || '');
        $('#program-rkjm-info').html('<i class="fas fa-link mr-1"></i>Terhubung ke RKJM. Target tahunan RKJM: <strong>' + esc(o.target_tahunan || '-') + '</strong>.').show();
    }
    $('#prog-rkjm-select').on('change', syncProgramFromRkjm);

    function fillProgram(r){
        var f = $('#programForm');
        f.find('[name=id]').val(r.id || 0);
        f.find('[name=urutan]').val(r.urutan || 0);
        f.find('[name=field_id]').val(r.field_id || '');
        ['kode_program','nama_program','kondisi_awal','tujuan','sasaran','indikator','target_tahunan','penanggung_jawab','sumber_dana','output','monitoring_evaluasi','catatan'].forEach(function(k){
            f.find('[name='+k+']').val(r[k] || '');
        });
        f.find('[name=status]').val(r.status || 'belum_dimulai');
        f.find('[name=jadwal_mulai]').val(r.jadwal_mulai || '');
        f.find('[name=jadwal_selesai]').val(r.jadwal_selesai || '');
        f.find('[name=estimasi_anggaran]').val(r.estimasi_anggaran ? fmtRupiahValue(r.estimasi_anggaran) : '');
        f.find('[name=rkjm_program_id]').val(r.rkjm_program_id || '');
        if (r.rkjm_program_id && !RKJM_OPTS[String(r.rkjm_program_id)]) {
            f.find('[name=rkjm_program_id]').append($('<option>').val(r.rkjm_program_id).text((r.rkjm_referensi || 'Program RKJM #' + r.rkjm_program_id) + ' (tidak sesuai RKJM aktif)'));
            f.find('[name=rkjm_program_id]').val(r.rkjm_program_id);
        }

        var info = '';
        if (r.rkjm_program_id) {
            info = '<i class="fas fa-link mr-1"></i>Terhubung ke RKJM. Target tahunan RKJM: <strong>' + esc(r.rkjm_target || '-') + '</strong>.';
            if (r.target_mismatch) {
                info += ' <span class="text-danger font-weight-bold">Target RKT berbeda dari target RKJM.</span>';
            }
        } else {
            info = '<i class="fas fa-unlink mr-1"></i>Program ini belum terhubung ke RKJM.';
        }
        $('#program-rkjm-info').html(info).show();
        $('#programModalTitle').text(r.id ? 'Edit Program RKT' : 'Tambah Program RKT');
    }

    $('#btn-add-program').on('click', function(){
        $('#programForm')[0].reset();
        loadRkjmOptions(function(){
            fillProgram({status:'belum_dimulai'});
            $('#programModal').modal('show');
        });
    });

    $('#programForm').on('submit', function(e){
        e.preventDefault();
        var $btn = $(this).find('button[type=submit]').prop('disabled', true);
        post('save_program', $(this).serialize()).done(function(res){
            if (res.success) {
                $('#programModal').modal('hide');
                if (res.warning) {
                    Swal.fire({icon:'warning', title:'Target berbeda dari RKJM', text:res.warning, confirmButtonText:'Mengerti'}).then(function(){ reload(); });
                } else {
                    swalOk(res.message || 'Program disimpan');
                    reload();
                }
            } else {
                swalErr(res.message);
                $btn.prop('disabled', false);
            }
        }).fail(function(xhr){
            swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal menyimpan program');
            $btn.prop('disabled', false);
        });
    });

    $(document).on('click', '.btn-rkt-edit', function(){
        var id = $(this).data('id');
        loadRkjmOptions(function(){
            post('get_program', {id: id}).done(function(res){
                if (res.success) { fillProgram(res.data); $('#programModal').modal('show'); }
                else swalErr(res.message);
            }).fail(function(){ swalErr('Gagal memuat program'); });
        });
    });

    $(document).on('click', '.btn-rkt-delete', function(){
        var id = $(this).data('id'), nm = $(this).data('name');
        Swal.fire({title:'Hapus program?', text:'Program "'+nm+'" beserta kegiatan dan monitoringnya akan dihapus.', icon:'warning', showCancelButton:true, confirmButtonColor:'#d33', confirmButtonText:'Ya, Hapus', cancelButtonText:'Batal'}).then(function(r){
            if (!r.isConfirmed) return;
            post('delete_program', {id: id}).done(function(res){
                if (res.success) { swalOk('Program dihapus'); reload(); } else swalErr(res.message);
            }).fail(function(){ swalErr('Gagal menghapus program'); });
        });
    });

    $(document).on('click', '.btn-rkt-duplicate', function(){
        post('duplicate_program', {id: $(this).data('id')}).done(function(res){
            if (res.success) { swalOk('Program diduplikasi'); reload(); } else swalErr(res.message);
        }).fail(function(){ swalErr('Gagal menduplikasi program'); });
    });

    // Detail program, kegiatan, monitoring
    var currentDetailId = 0;
    var lastDetail = null;

    function row(label, val){ return '<tr><th>'+label+'</th><td>'+esc(val || '-')+'</td></tr>'; }

    function renderDetail(d){
        lastDetail = d;
        var html = '<h6 class="font-weight-bold mb-1">'+esc(d.nama_program)+'</h6>';
        html += '<div class="text-muted small mb-2">'+esc(d.kode_program || '-')+' | '+esc(d.bidang_nama || '-')+'</div>';
        if (d.rkjm_referensi) {
            html += '<div class="alert alert-light border py-2"><i class="fas fa-link mr-1"></i>Referensi RKJM: '+esc(d.rkjm_referensi)+'</div>';
        } else {
            html += '<div class="alert alert-light border py-2"><i class="fas fa-unlink mr-1"></i>Belum Terhubung ke RKJM</div>';
        }
        html += '<div class="table-responsive"><table class="table table-sm table-bordered rkt-detail-table mb-0">';
        html += row('Kondisi Awal', d.kondisi_awal);
        html += row('Tujuan', d.tujuan);
        html += row('Sasaran', d.sasaran);
        html += row('Indikator Keberhasilan', d.indikator);
        html += row('Target Tahunan', d.target_tahunan);
        html += row('Jadwal', fmtRentangIndo(d.jadwal_mulai, d.jadwal_selesai));
        html += row('Penanggung Jawab', d.penanggung_jawab);
        html += row('Estimasi Anggaran', 'Rp ' + fmtRupiahValue(d.estimasi_anggaran || 0));
        html += row('Sumber Dana', d.sumber_dana);
        html += row('Output', d.output);
        html += row('Monitoring dan Evaluasi', d.monitoring_evaluasi);
        html += row('Catatan', d.catatan);
        html += row('Status', d.status_label);
        html += row('Sumber Program Kerja', (d.proker_detail_id || d.proker_kerja_id)
            ? ('Komponen #' + (d.proker_detail_id || '-') + (d.proker_kerja_id ? ' / PKM #' + d.proker_kerja_id : ' / PKM tahun ini belum dibuat'))
            : 'Belum tertaut komponen Program Kerja');
        if (d.rkjm_program_id) {
            html += row('Target Tahunan RKJM', d.rkjm_target || '-');
            var rkjmSt = d.rkjm_status === 'berjalan' ? 'Berjalan' : (d.rkjm_status === 'tercapai' ? 'Tercapai' : (d.rkjm_status || 'Belum Dimulai'));
            html += row('Status Program RKJM', rkjmSt + ' (periode otomatis)');
        }
        html += '</table></div>';

        html += '<div class="d-flex justify-content-between align-items-center mt-3 mb-2">';
        html += '<h6 class="font-weight-bold mb-0">Kegiatan</h6>';
        html += '<button type="button" class="btn btn-sm btn-primary btn-add-activity" data-program="'+d.id+'"><i class="fas fa-plus mr-1"></i>Tambah Kegiatan</button>';
        html += '</div>';
        html += '<div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr>';
        html += '<th>No.</th><th>Kegiatan</th><th>Target</th><th>Jadwal</th><th>PJ</th><th>Biaya</th><th>Sumber</th><th>Status</th><th></th>';
        html += '</tr></thead><tbody>';
        if (!d.activities || !d.activities.length) {
            var rkjmUrl = '<?= $rkjmLinkedDoc ? 'rkjm.php?doc=' . (int)$rkjmLinkedDoc['id'] : 'rkjm.php' ?>';
            html += '<tr><td colspan="9" class="text-center text-muted py-3">'
                + '<i class="fas fa-circle-info mr-1"></i>Kegiatan belum ada. Isi kegiatan pada '
                + '<a href="' + rkjmUrl + '" class="font-weight-bold">RKJM</a>'
                + ' (menu <em>kegiatan utama</em> program), lalu sinkronkan ulang ke RKT.'
                + '</td></tr>';
        }
        (d.activities || []).forEach(function(a, idx){
            html += '<tr>';
            html += '<td>'+(idx+1)+'</td>';
            html += '<td>'+esc(a.nama_kegiatan)+'</td>';
            html += '<td>'+esc((a.target_volume || '-') + (a.satuan ? ' ' + a.satuan : ''))+'</td>';
            html += '<td><small>'+esc(fmtRentangIndo(a.jadwal_mulai, a.jadwal_selesai))+'</small></td>';
            html += '<td><small>'+esc(a.penanggung_jawab || '-')+'</small></td>';
            html += '<td class="text-nowrap">'+ (a.estimasi_biaya ? 'Rp ' + fmtRupiahValue(a.estimasi_biaya) : '-') +'</td>';
            html += '<td><small>'+esc(a.sumber_dana || '-')+'</small></td>';
            html += '<td><span class="badge badge-light border">'+esc(a.status_label)+'</span></td>';
            html += '<td class="text-nowrap">';
            html += '<button type="button" class="btn btn-warning btn-sm px-2 mr-1 btn-act-edit" data-id="'+a.id+'" title="Edit"><i class="fas fa-edit"></i></button>';
            html += '<button type="button" class="btn btn-danger btn-sm px-2 mr-1 btn-act-delete" data-id="'+a.id+'" data-name="'+esc(a.nama_kegiatan)+'" title="Hapus"><i class="fas fa-trash"></i></button>';
            html += '<button type="button" class="btn btn-info btn-sm px-2 btn-act-monitor" data-id="'+a.id+'" data-name="'+esc(a.nama_kegiatan)+'" title="Monitoring"><i class="fas fa-clipboard-check"></i></button>';
            html += '</td></tr>';
        });
        html += '</tbody></table></div>';

        html += '<div class="d-flex justify-content-between align-items-center mt-3 mb-2">';
        html += '<h6 class="font-weight-bold mb-0">Monitoring dan Evaluasi</h6>';
        html += '<button type="button" class="btn btn-sm btn-info btn-program-monitor" data-id="'+d.id+'"><i class="fas fa-plus mr-1"></i>Catat Monitoring Program</button>';
        html += '</div>';
        html += '<div class="table-responsive"><table class="table table-sm table-bordered"><thead><tr>';
        html += '<th>Tanggal</th><th>Cakupan</th><th>Status</th><th>Target</th><th>Realisasi</th><th>Capaian</th><th>Biaya</th><th>Kendala</th><th>Tindak Lanjut</th><th></th>';
        html += '</tr></thead><tbody>';
        if (!d.monitoring || !d.monitoring.length) {
            html += '<tr><td colspan="10" class="text-center text-muted">Belum ada catatan monitoring.</td></tr>';
        }
        (d.monitoring || []).forEach(function(m){
            var cap = (m.persentase_capaian !== null && m.persentase_capaian !== undefined && m.persentase_capaian !== '') ? (m.persentase_capaian + '%') : (m.penilaian_kualitatif || '-');
            html += '<tr>';
            html += '<td><small>'+esc(fmtDateIndo(m.tanggal_pelaksanaan) || '-')+'</small></td>';
            html += '<td><small>'+esc(m.activity_id ? (m.nama_kegiatan || 'Kegiatan') : 'Program')+'</small></td>';
            html += '<td><small>'+esc(m.status_label || '-')+'</small></td>';
            html += '<td style="white-space:pre-line">'+esc(m.target || '-')+'</td>';
            html += '<td style="white-space:pre-line">'+esc(m.realisasi || '-')+'</td>';
            html += '<td>'+esc(cap)+'</td>';
            html += '<td class="text-nowrap">'+ (m.realisasi_biaya ? 'Rp ' + fmtRupiahValue(m.realisasi_biaya) : '-') +'</td>';
            html += '<td style="white-space:pre-line">'+esc(m.kendala || '-')+'</td>';
            html += '<td style="white-space:pre-line">'+esc(m.tindak_lanjut || '-')+'</td>';
            html += '<td class="text-nowrap">';
            html += '<button type="button" class="btn btn-warning btn-sm px-2 mr-1 btn-mon-edit" data-id="'+m.id+'" title="Edit"><i class="fas fa-edit"></i></button>';
            html += '<button type="button" class="btn btn-danger btn-sm px-2 btn-mon-delete" data-id="'+m.id+'" title="Hapus"><i class="fas fa-trash"></i></button>';
            html += '</td></tr>';
        });
        html += '</tbody></table></div>';
        $('#detailBody').html(html);
    }

    function loadDetail(id, keepOpen){
        currentDetailId = id;
        if (!keepOpen) {
            $('#detailBody').html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Memuat...</div>');
            $('#detailModal').modal('show');
        }
        post('get_program', {id: id}).done(function(res){
            if (!res.success) {
                $('#detailBody').html('<div class="text-danger">'+esc(res.message || 'Gagal memuat')+'</div>');
                return;
            }
            renderDetail(res.data);
        }).fail(function(){ $('#detailBody').html('<div class="text-danger">Gagal memuat detail program.</div>'); });
    }

    $(document).on('click', '.btn-rkt-detail', function(){ loadDetail($(this).data('id')); });

    $('#btn-detail-edit').on('click', function(){
        if (!lastDetail) return;
        $('#detailModal').modal('hide');
        fillProgram(lastDetail);
        $('#programModal').modal('show');
    });

    // Kegiatan
    function fillActivity(a){
        var f = $('#activityForm');
        f.find('[name=id]').val(a.id || 0);
        f.find('[name=program_id]').val(a.program_id || currentDetailId || 0);
        f.find('[name=urutan]').val(a.urutan || 0);
        ['nama_kegiatan','tujuan','indikator','target_volume','satuan','jadwal_mulai','jadwal_selesai','penanggung_jawab','sumber_dana','output'].forEach(function(k){
            f.find('[name='+k+']').val(a[k] || '');
        });
        f.find('[name=status]').val(a.status || 'belum_dimulai');
        f.find('[name=estimasi_biaya]').val(a.estimasi_biaya ? fmtRupiahValue(a.estimasi_biaya) : '');
        $('#activityModalTitle').text(a.id ? 'Edit Kegiatan' : 'Tambah Kegiatan');
    }

    $(document).on('click', '.btn-add-activity', function(){
        var pid = $(this).data('program');
        currentDetailId = pid;
        $('#activityForm')[0].reset();
        fillActivity({program_id: pid, status:'belum_dimulai'});
        $('#activityModal').modal('show');
    });

    $(document).on('click', '.btn-act-edit', function(){
        post('get_activity', {id: $(this).data('id')}).done(function(res){
            if (res.success) { fillActivity(res.data); $('#activityModal').modal('show'); }
            else swalErr(res.message);
        }).fail(function(){ swalErr('Gagal memuat kegiatan'); });
    });

    $('#activityForm').on('submit', function(e){
        e.preventDefault();
        var $btn = $(this).find('button[type=submit]').prop('disabled', true);
        post('save_activity', $(this).serialize()).done(function(res){
            if (res.success) {
                $('#activityModal').modal('hide');
                swalOk(res.message || 'Kegiatan disimpan');
                loadDetail(currentDetailId, true);
            } else {
                swalErr(res.message);
                $btn.prop('disabled', false);
            }
        }).fail(function(xhr){
            swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal menyimpan kegiatan');
            $btn.prop('disabled', false);
        });
    });

    $(document).on('click', '.btn-act-delete', function(){
        var id = $(this).data('id'), nm = $(this).data('name');
        Swal.fire({title:'Hapus kegiatan?', text:'Kegiatan "'+nm+'" akan dihapus.', icon:'warning', showCancelButton:true, confirmButtonColor:'#d33', confirmButtonText:'Ya, Hapus', cancelButtonText:'Batal'}).then(function(r){
            if (!r.isConfirmed) return;
            post('delete_activity', {id: id}).done(function(res){
                if (res.success) { swalOk('Kegiatan dihapus'); loadDetail(currentDetailId, true); } else swalErr(res.message);
            }).fail(function(){ swalErr('Gagal menghapus kegiatan'); });
        });
    });

    // Monitoring
    function fillMonitoring(m, scopeLabel){
        var f = $('#monitoringForm');
        f[0].reset();
        f.find('[name=id]').val(m.id || 0);
        f.find('[name=program_id]').val(m.program_id || currentDetailId || 0);
        f.find('[name=activity_id]').val(m.activity_id || 0);
        f.find('[name=target]').val(m.target || '');
        f.find('[name=realisasi]').val(m.realisasi || '');
        f.find('[name=persentase_capaian]').val(m.persentase_capaian !== null && m.persentase_capaian !== undefined ? m.persentase_capaian : '');
        f.find('[name=penilaian_kualitatif]').val(m.penilaian_kualitatif || '');
        f.find('[name=status_pelaksanaan]').val(m.status_pelaksanaan || 'belum_dimulai');
        f.find('[name=tanggal_pelaksanaan]').val(m.tanggal_pelaksanaan || '');
        ['kendala','tindak_lanjut','output_aktual','bukti','catatan_evaluasi','petugas_evaluasi'].forEach(function(k){ f.find('[name='+k+']').val(m[k] || ''); });
        f.find('[name=realisasi_biaya]').val(m.realisasi_biaya ? fmtRupiahValue(m.realisasi_biaya) : '');
        $('#monitoring-scope').html('<i class="fas fa-info-circle mr-1"></i>Cakupan: <strong>'+esc(scopeLabel)+'</strong>. Persentase hanya diisi jika indikator kuantitatif dan target jelas.');
        $('#monitoringModalTitle').text(m.id ? 'Edit Monitoring' : 'Catat Monitoring');
    }

    $(document).on('click', '.btn-program-monitor', function(){
        if (!lastDetail) return;
        fillMonitoring({
            program_id: lastDetail.id,
            target: lastDetail.target_tahunan || '',
            status_pelaksanaan: lastDetail.status || 'belum_dimulai'
        }, 'Program: ' + lastDetail.nama_program);
        $('#monitoringModal').modal('show');
    });

    $(document).on('click', '.btn-act-monitor', function(){
        var aid = $(this).data('id');
        var name = $(this).data('name');
        var act = null;
        if (lastDetail && lastDetail.activities) {
            lastDetail.activities.forEach(function(a){ if (parseInt(a.id, 10) === parseInt(aid, 10)) act = a; });
        }
        fillMonitoring({
            program_id: lastDetail ? lastDetail.id : currentDetailId,
            activity_id: aid,
            target: act ? ((act.target_volume || '') + (act.satuan ? ' ' + act.satuan : '')) : '',
            status_pelaksanaan: act ? act.status : 'belum_dimulai'
        }, 'Kegiatan: ' + name);
        $('#monitoringModal').modal('show');
    });

    $(document).on('click', '.btn-mon-edit', function(){
        var id = $(this).data('id');
        var m = null;
        if (lastDetail && lastDetail.monitoring) {
            lastDetail.monitoring.forEach(function(x){ if (parseInt(x.id, 10) === parseInt(id, 10)) m = x; });
        }
        if (!m) { swalErr('Data monitoring tidak ditemukan'); return; }
        var scope = m.activity_id ? ('Kegiatan: ' + (m.nama_kegiatan || '')) : ('Program: ' + (lastDetail ? lastDetail.nama_program : ''));
        fillMonitoring(m, scope);
        $('#monitoringModal').modal('show');
    });

    $('#monitoringForm').on('submit', function(e){
        e.preventDefault();
        var $btn = $(this).find('button[type=submit]').prop('disabled', true);
        post('save_monitoring', $(this).serialize()).done(function(res){
            if (res.success) {
                $('#monitoringModal').modal('hide');
                swalOk(res.message || 'Monitoring disimpan');
                loadDetail(currentDetailId, true);
            } else {
                swalErr(res.message);
                $btn.prop('disabled', false);
            }
        }).fail(function(xhr){
            swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal menyimpan monitoring');
            $btn.prop('disabled', false);
        });
    });

    $(document).on('click', '.btn-mon-delete', function(){
        var mid = $(this).data('id');
        Swal.fire({title:'Hapus catatan monitoring?', icon:'warning', showCancelButton:true, confirmButtonColor:'#d33', confirmButtonText:'Ya, Hapus', cancelButtonText:'Batal'}).then(function(r){
            if (!r.isConfirmed) return;
            post('delete_monitoring', {id: mid}).done(function(res){
                if (res.success) { swalOk('Monitoring dihapus'); loadDetail(currentDetailId, true); } else swalErr(res.message);
            }).fail(function(){ swalErr('Gagal menghapus monitoring'); });
        });
    });

    // Template
    function filterTemplates(){
        var q = ($('#tpl-search').val() || '').toLowerCase();
        var f = $('#tpl-field').val() || '';
        $('.rkt-tpl-row').each(function(){
            var okQ = !q || ($(this).data('search') || '').indexOf(q) >= 0;
            var okF = !f || $(this).data('bidang') === f;
            $(this).toggle(okQ && okF);
        });
        updateTplCount();
    }
    function updateTplCount(){
        $('#tpl-selected-count').text($('.tpl-check:checked').length);
    }
    $('#tpl-search, #tpl-field').on('input change', filterTemplates);
    $(document).on('change', '.tpl-check', updateTplCount);
    $('#tpl-check-all').on('change', function(){
        var on = this.checked;
        $('.rkt-tpl-row:visible .tpl-check').prop('checked', on);
        updateTplCount();
    });
    $('#tpl-clear').on('click', function(){
        $('.tpl-check').prop('checked', false);
        $('#tpl-check-all').prop('checked', false);
        updateTplCount();
    });
    $('#btn-use-template').on('click', function(){ $('#templateModal').modal('show'); });
    $('#tpl-apply').on('click', function(){
        var ids = $('.tpl-check:checked').map(function(){ return $(this).val(); }).get();
        if (!ids.length) { swalWarn('Belum ada pilihan', 'Pilih minimal satu template.'); return; }
        Swal.fire({title:'Terapkan template?', text:ids.length + ' program beserta kegiatannya akan ditambahkan ke RKT. Data RKT yang sudah ada tidak ditimpa.', icon:'question', showCancelButton:true, confirmButtonText:'Ya, Terapkan', cancelButtonText:'Batal'}).then(function(r){
            if (!r.isConfirmed) return;
            var $btn = $('#tpl-apply').prop('disabled', true);
            post('apply_templates', {template_ids: ids}).done(function(res){
                $btn.prop('disabled', false);
                if (res.success) { $('#templateModal').modal('hide'); swalOk(res.message || 'Template diterapkan'); reload(); }
                else swalErr(res.message);
            }).fail(function(xhr){ $btn.prop('disabled', false); swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal menerapkan template'); });
        });
    });

    // RKJM
    function renderRkjmRows(rows){
        var html = '<table class="table table-sm table-hover"><thead><tr><th style="width:34px"></th><th>Bidang</th><th>Program</th><th>Target <?= (int)$activeYear ?></th><th>Indikator</th><th>Status</th></tr></thead><tbody>';
        if (!rows || !rows.length) {
            html += '<tr><td colspan="6" class="text-center text-muted py-4">Tidak ada program RKJM dengan target pada tahun ini.</td></tr>';
        }
        (rows || []).forEach(function(r){
            html += '<tr class="'+(r.imported ? 'table-light' : '')+'">';
            html += '<td><input type="checkbox" class="rkjm-check" value="'+r.id+'" '+(r.imported ? 'disabled' : '')+'></td>';
            html += '<td><small>'+esc(r.bidang_nama || '-')+'</small></td>';
            html += '<td><div class="font-weight-bold">'+esc(r.nama_program)+'</div><small class="text-muted">'+esc(r.kode_program || '-')+'</small></td>';
            html += '<td>'+esc(r.target_tahunan || '-')+'</td>';
            html += '<td><small>'+esc(r.indikator || '-')+'</small></td>';
            html += '<td>'+ (r.imported ? '<span class="badge badge-light border">Sudah di RKT</span>' : '<span class="badge badge-success">Tersedia</span>') +'</td>';
            html += '</tr>';
        });
        html += '</tbody></table>';
        $('#rkt-rkjm-list').html(html);
        updateRkjmCount();
    }
    function updateRkjmCount(){
        $('#rkjm-selected-count').text($('.rkjm-check:checked').length);
    }
    function loadRkjmPrograms(){
        $('#rkt-rkjm-list').html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Memuat program RKJM...</div>');
        post('rkjm_programs', {rkjm_document_id: $('#rkjm-doc-select').val() || 0}).done(function(res){
            if (!res.success) { $('#rkt-rkjm-list').html('<div class="text-danger">'+esc(res.message || 'Gagal memuat')+'</div>'); return; }
            renderRkjmRows(res.data || []);
        }).fail(function(xhr){ $('#rkt-rkjm-list').html('<div class="text-danger">'+esc((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal memuat program RKJM')+'</div>'); });
    }
    $('#btn-sync-anggaran').on('click', function(){
        Swal.fire({
            title: 'Sinkronkan Anggaran dari RKJM?',
            text: 'Estimasi anggaran dan sumber dana program RKT akan dihitung dan disinkronkan dengan dokumen RKJM terkait.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, Sinkronkan',
            cancelButtonText: 'Batal'
        }).then(function(r){
            if (!r.isConfirmed) return;
            var $btn = $('#btn-sync-anggaran').prop('disabled', true);
            post('sync_rkjm_budgets', {}).done(function(res){
                $btn.prop('disabled', false);
                if (res.success) {
                    swalOk(res.message || 'Anggaran berhasil disinkronkan');
                    reload();
                } else {
                    swalErr(res.message);
                }
            }).fail(function(xhr){
                $btn.prop('disabled', false);
                swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal sinkron anggaran');
            });
        });
    });

    $('#btn-import-rkjm').on('click', function(){ $('#rkjmModal').modal('show'); loadRkjmPrograms(); });

    $('#btn-sync-kegiatan').on('click', function(){
        Swal.fire({
            title: 'Sinkronkan Kegiatan dari RKJM?',
            text: 'Kegiatan diambil dari kolom "kegiatan utama" program RKJM untuk program RKT yang belum memiliki kegiatan.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, Sinkronkan',
            cancelButtonText: 'Batal'
        }).then(function(r){
            if (!r.isConfirmed) return;
            var $btn = $('#btn-sync-kegiatan').prop('disabled', true);
            post('sync_rkjm_activities', {}).done(function(res){
                $btn.prop('disabled', false);
                if (res.success) { swalOk(res.message || 'Kegiatan disinkronkan'); reload(); }
                else swalErr(res.message);
            }).fail(function(xhr){
                $btn.prop('disabled', false);
                swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal sinkron kegiatan');
            });
        });
    });
    $('#rkjm-doc-select').on('change', loadRkjmPrograms);
    $(document).on('change', '.rkjm-check', updateRkjmCount);
    $('#rkjm-clear').on('click', function(){ $('.rkjm-check').prop('checked', false); updateRkjmCount(); });
    $('#rkjm-apply').on('click', function(){
        var ids = $('.rkjm-check:checked').map(function(){ return $(this).val(); }).get();
        if (!ids.length) { swalWarn('Belum ada pilihan', 'Pilih minimal satu program RKJM.'); return; }
        Swal.fire({title:'Ambil program RKJM?', text:ids.length + ' program beserta estimasi anggaran dan sumber dana akan disalin ke RKT tahun ' + RKT.tahun + '.', icon:'question', showCancelButton:true, confirmButtonText:'Ya, Ambil', cancelButtonText:'Batal'}).then(function(r){
            if (!r.isConfirmed) return;
            var $btn = $('#rkjm-apply').prop('disabled', true);
            post('apply_rkjm', {rkjm_document_id: $('#rkjm-doc-select').val() || 0, rkjm_program_ids: ids}).done(function(res){
                $btn.prop('disabled', false);
                if (res.success) { $('#rkjmModal').modal('hide'); swalOk(res.message || 'Program RKJM ditambahkan'); reload(); }
                else swalErr(res.message);
            }).fail(function(xhr){ $btn.prop('disabled', false); swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal mengambil program RKJM'); });
        });
    });
    // Komponen Program Kerja (sumber RKT)
    var PROKER_ROWS = [];
    function renderProkerRows(rows){
        PROKER_ROWS = rows || [];
        var html = '<table class="table table-sm table-hover"><thead><tr>'
            + '<th style="width:34px"></th><th>Komponen</th><th>Program</th><th>Kegiatan</th><th>PJ</th><th>Anggaran</th><th>Status</th>'
            + '</tr></thead><tbody>';
        if (!PROKER_ROWS.length) {
            html += '<tr><td colspan="7" class="text-center text-muted py-4">Belum ada komponen Program Kerja yang tertaut RKJM. Sinkronkan dulu di halaman Komponen Program Kerja.</td></tr>';
        }
        PROKER_ROWS.forEach(function(r){
            var sudah = !!r.imported;
            var keg = (r.kegiatan || []).slice(0, 3).join('; ');
            html += '<tr class="rkt-proker-row' + (sudah ? ' table-light' : '') + '" data-sudah="' + (sudah ? '1' : '0') + '" data-search="'
                + esc(((r.komponen + ' ' + (r.komponen_nama || '') + ' ' + (r.nama_program || '') + ' ' + (r.kegiatan_text || ''))).toLowerCase()) + '">';
            html += '<td><input type="checkbox" class="proker-check" value="' + r.detail_id + '"' + (sudah ? ' disabled' : '') + '></td>';
            html += '<td><small>' + esc((r.komponen || '') + '. ' + (r.komponen_nama || '')) + '</small></td>';
            html += '<td><div class="font-weight-bold">' + esc(r.nama_program) + '</div>'
                + '<small class="text-muted">' + esc(r.rkjm_kode || '-') + '</small></td>';
            html += '<td><small>' + esc(keg || '-') + ((r.kegiatan || []).length > 3 ? ' ...' : '') + '</small></td>';
            html += '<td><small>' + esc(r.penanggung_jawab || '-') + '</small></td>';
            html += '<td class="text-nowrap"><small>' + esc(r.estimasi_anggaran_fmt || '-') + '</small></td>';
            html += '<td>' + (sudah
                ? '<span class="badge badge-light border">Sudah di RKT</span>'
                : '<span class="badge badge-success">Tersedia</span>') + '</td>';
            html += '</tr>';
        });
        html += '</tbody></table>';
        $('#rkt-proker-list').html(html);
        filterProkerRows();
        updateProkerCount();
    }
    function filterProkerRows(){
        var q = ($('#proker-search').val() || '').toLowerCase().trim();
        var f = $('#proker-filter').val() || '';
        $('.rkt-proker-row').each(function(){
            var $r = $(this);
            var okQ = !q || ($r.data('search') || '').indexOf(q) >= 0;
            var sudah = String($r.data('sudah')) === '1';
            var okF = !f || (f === 'sudah' ? sudah : !sudah);
            $r.toggle(okQ && okF);
        });
        updateProkerCount();
    }
    function updateProkerCount(){
        $('#proker-selected-count').text($('.proker-check:checked').length);
    }
    function loadProkerOptions(){
        $('#rkt-proker-list').html('<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin mr-2"></i>Memuat komponen...</div>');
        post('proker_options', {}).done(function(res){
            if (!res.success) {
                $('#rkt-proker-list').html('<div class="text-danger">' + esc(res.message || 'Gagal memuat komponen') + '</div>');
                return;
            }
            renderProkerRows(res.data || []);
        }).fail(function(xhr){
            $('#rkt-proker-list').html('<div class="text-danger">' + esc((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal memuat komponen') + '</div>');
        });
    }
    $('#btn-import-proker').on('click', function(){ $('#prokerModal').modal('show'); loadProkerOptions(); });
    $('#proker-search, #proker-filter').on('input change', filterProkerRows);
    $(document).on('change', '.proker-check', updateProkerCount);
    $('#proker-clear').on('click', function(){ $('.proker-check').prop('checked', false); updateProkerCount(); });
    $('#proker-apply').on('click', function(){
        var ids = $('.proker-check:checked').map(function(){ return $(this).val(); }).get();
        if (!ids.length) { swalWarn('Belum ada pilihan', 'Pilih minimal satu komponen Program Kerja.'); return; }
        Swal.fire({title:'Tarik komponen ke RKT?', text:ids.length + ' program ditarik dari Komponen Program Kerja ke RKT tahun ' + RKT.tahun + ' beserta kegiatannya.', icon:'question', showCancelButton:true, confirmButtonText:'Ya, Tarik', cancelButtonText:'Batal'}).then(function(r){
            if (!r.isConfirmed) return;
            var $btn = $('#proker-apply').prop('disabled', true);
            post('apply_proker', {detail_ids: ids}).done(function(res){
                $btn.prop('disabled', false);
                if (res.success) { $('#prokerModal').modal('hide'); swalOk(res.message || 'Komponen ditarik'); reload(); }
                else swalErr(res.message);
            }).fail(function(xhr){ $btn.prop('disabled', false); swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal menarik komponen'); });
        });
    });
    $('#btn-repair-proker').on('click', function(){
        Swal.fire({
            title: 'Perbaiki tautan RKT?',
            text: 'Program RKT yang belum tertaut akan dicocokkan ke Komponen Program Kerja dan PKM tahun berjalan berdasarkan kode RKJM atau nama program.',
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Ya, Perbaiki',
            cancelButtonText: 'Batal'
        }).then(function(r){
            if (!r.isConfirmed) return;
            var $btn = $('#btn-repair-proker').prop('disabled', true);
            post('repair_proker_links', {}).done(function(res){
                $btn.prop('disabled', false);
                if (res.success) { swalOk(res.message || 'Tautan diperbaiki'); reload(); }
                else swalErr(res.message);
            }).fail(function(xhr){
                $btn.prop('disabled', false);
                swalErr((xhr.responseJSON && xhr.responseJSON.message) || 'Gagal memperbaiki tautan');
            });
        });
    });
})();
</script>
