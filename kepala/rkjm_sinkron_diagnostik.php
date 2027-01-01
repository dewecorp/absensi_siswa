<?php
/**
 * Diagnostik Sinkron RKJM -> Komponen Program Kerja.
 *
 * Halaman ini dipakai saat sinkron tidak berjalan seperti di lokal (mis. hanya
 * sebagian program yang tertaut). Isinya:
 *  - info server & sql_mode
 *  - kesehatan skema/enjin tabel (InnoDB, panjang kolom, indeks unik urutan)
 *  - daftar dokumen RKJM + jumlah program + jumlah yang sudah dipetakan
 *  - rincian program yang belum dipetakan
 *  - hasil sinkron terakhir beserta error per program
 *  - aksi: perbaiki skema, sinkron satu dokumen, sinkron semua dokumen,
 *    perbaiki tautan tidak valid
 */
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/program_kerja_master.php';
require_once '../config/program_kerja_rkjm.php';

if (session_status() == PHP_SESSION_NONE) session_start();
if (!isAuthorized(['admin', 'kepala_madrasah'])) redirect('../login.php');

$page_title = 'Diagnostik Sinkron RKJM';
$user_level = getUserLevel();
$is_editable = in_array($user_level, ['admin', 'kepala_madrasah'], true);

$school_profile = getSchoolProfile($pdo);
$tahun_ajaran = $school_profile['tahun_ajaran'] ?? date('Y') . '/' . (date('Y') + 1);
$tahun_kalender = (int)substr($tahun_ajaran, 0, 4);

prokerEnsureMaster($pdo);
prokerRkjmEnsureSchema($pdo);
$komponen_list = prokerGetKomponenList($pdo);

$flash = null;
if (isset($_SESSION['flash_message'])) {
    $flash = $_SESSION['flash_message'];
    unset($_SESSION['flash_message']);
}

/* ------------------------------------------------------------------ aksi */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $is_editable) {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'fix_schema') {
        $done = prokerRkjmSchemaFix($pdo);
        $_SESSION['flash_message'] = [
            'type' => 'success',
            'text' => 'Perbaikan skema dijalankan: ' . implode(' ', $done),
        ];
        logActivity($pdo, $_SESSION['username'] ?? 'system', 'Perbaiki Skema Sinkron RKJM', implode(' | ', $done));
        header('Location: rkjm_sinkron_diagnostik.php');
        exit;
    }

    if ($action === 'repair_links') {
        $n = prokerRkjmRepairLinks($pdo);
        $_SESSION['flash_message'] = ['type' => 'success', 'text' => "Tautan tidak valid dibersihkan: $n komponen."];
        header('Location: rkjm_sinkron_diagnostik.php');
        exit;
    }

    if ($action === 'sync_doc' || $action === 'sync_all') {
        if ($action === 'sync_all') {
            $res = prokerRkjmSyncSemuaDokumen($pdo, $tahun_ajaran, $komponen_list, ['update' => !empty($_POST['sync_update'])]);
            $failed = 0;
            $detail = [];
            foreach ($res['docs'] as $d) {
                $failed += count($d['errors']);
                $detail[] = 'Doc ' . $d['id'] . ' (' . $d['periode'] . '): +' . $d['inserted'] . ' ~' . $d['updated'] . ' =' . $d['skipped'];
            }
            $text = 'Sinkron semua dokumen: ' . $res['inserted'] . ' masuk, ' . $res['updated'] . ' diperbarui, '
                . $res['skipped'] . ' sudah tertaut.' . ($failed ? " $failed program gagal (lihat rincian di bawah)." : '');
            $_SESSION['flash_message'] = ['type' => $failed ? 'warning' : 'success', 'text' => $text . ' ' . implode(' | ', $detail)];
            $_SESSION['rkjm_sync_result'] = ['mode' => 'semua', 'result' => $res];
        } else {
            $docId = (int)($_POST['rkjm_document_id'] ?? 0);
            $res = prokerRkjmSync($pdo, $docId, $tahun_ajaran, $komponen_list, ['update' => !empty($_POST['sync_update'])]);
            $text = 'Sinkron dokumen #' . $docId . ': ' . $res['inserted'] . ' masuk, ' . $res['updated']
                . ' diperbarui, ' . $res['skipped'] . ' sudah tertaut.'
                . ($res['failed'] ? ' ' . count($res['failed']) . ' program gagal.' : '');
            $_SESSION['flash_message'] = ['type' => $res['failed'] ? 'warning' : 'success', 'text' => $text];
            $_SESSION['rkjm_sync_result'] = ['mode' => 'dokumen', 'result' => $res];
        }
        header('Location: rkjm_sinkron_diagnostik.php');
        exit;
    }
}

$sync_result = $_SESSION['rkjm_sync_result'] ?? null;

/* ------------------------------------------------------------------ data */
$health = prokerRkjmSchemaHealth($pdo);
$docs = prokerRkjmDocuments($pdo);
$best_id = function_exists('prokerRkjmBestDocumentId') ? prokerRkjmBestDocumentId($pdo, $tahun_ajaran) : 0;

$doc_rows = [];
foreach ($docs as $d) {
    $did = (int)$d['id'];
    $jml = 0;
    $mapped = 0;
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM rkjm_programs WHERE document_id = ?");
        $st->execute([$did]);
        $jml = (int)$st->fetchColumn();
        $st2 = $pdo->prepare("SELECT COUNT(*) FROM tb_program_kerja_master_detail k
            JOIN rkjm_programs p ON p.id = k.rkjm_program_id
            WHERE p.document_id = ?");
        $st2->execute([$did]);
        $mapped = (int)$st2->fetchColumn();
    } catch (Throwable $e) {
    }
    $doc_rows[] = [
        'id' => $did,
        'nomor' => (string)($d['nomor_dokumen'] ?? ''),
        'periode' => (int)$d['tahun_awal'] . '-' . (int)$d['tahun_akhir'],
        'status' => (string)($d['status'] ?? ''),
        'program' => $jml,
        'mapped' => $mapped,
        'covers' => $tahun_kalender >= (int)$d['tahun_awal'] && $tahun_kalender <= (int)$d['tahun_akhir'],
    ];
}

$bad_links = prokerRkjmValidasiSemua($pdo);

$missing_by_doc = [];foreach ($doc_rows as $dr) {
    if ($dr['program'] <= 0) continue;
    $progs = prokerRkjmPrograms($pdo, $dr['id'], $tahun_kalender);
    $mappedIds = [];
    try {
        $st = $pdo->prepare("SELECT DISTINCT k.rkjm_program_id FROM tb_program_kerja_master_detail k
            JOIN rkjm_programs p ON p.id = k.rkjm_program_id WHERE p.document_id = ?");
        $st->execute([$dr['id']]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN, 0) as $v) $mappedIds[(int)$v] = true;
    } catch (Throwable $e) {
    }
    foreach ($progs as $p) {
        if (isset($mappedIds[(int)$p['id']])) continue;
        $missing_by_doc[$dr['id']][] = $p;
    }
}

include '../templates/header.php';
include '../templates/sidebar.php';
?>
<style>
.diag-head{font-weight:700;color:#3b4266;font-size:.85rem;text-transform:uppercase;letter-spacing:.04em;margin:18px 0 10px;padding-bottom:6px;border-bottom:1px solid #eceff7}
.diag-table th{font-size:.74rem;text-transform:uppercase;color:#6b7391;white-space:nowrap}
.diag-table td{font-size:.86rem;vertical-align:middle}
.diag-ok{color:#1e9e63}
.diag-bad{color:#d33}
.diag-mono{font-family:SFMono-Regular,Menlo,Consolas,monospace;font-size:.78rem;word-break:break-word}
.diag-scroll{max-height:260px;overflow:auto}
</style>
<div class="main-content">
<section class="section">
    <div class="section-header">
        <h1>Diagnostik Sinkron RKJM</h1>
        <div class="section-header-breadcrumb">
            <div class="breadcrumb-item active"><a href="<?= htmlspecialchars(app_url('kepala/dashboard.php')) ?>">Dashboard</a></div>
            <div class="breadcrumb-item">Program Kerja</div>
            <div class="breadcrumb-item"><a href="komponen_program_kerja.php">Komponen</a></div>
            <div class="breadcrumb-item">Diagnostik</div>
        </div>
    </div>
    <div class="section-body">

        <?php if ($flash): ?>
            <div class="alert alert-<?= htmlspecialchars($flash['type'] ?? 'info') ?> alert-dismissible fade show" role="alert">
                <?= htmlspecialchars($flash['text'] ?? '') ?>
                <button type="button" class="close" data-dismiss="alert" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                <div>
                    <h4 class="mb-1">Ringkasan</h4>
                    <div class="text-muted small">Tahun ajaran aktif <strong><?= htmlspecialchars($tahun_ajaran) ?></strong>.
                        Tautan dipetakan dari program RKJM ke baris Komponen / Program Kerja.</div>
                </div>
                <div class="mt-2 mt-md-0 d-flex flex-wrap" style="gap:8px;">
                    <a href="komponen_program_kerja.php" class="btn btn-light btn-sm"><i class="fas fa-arrow-left mr-1"></i>Kembali</a>
                    <?php if ($is_editable): ?>
                        <form method="POST" class="d-inline" onsubmit="return confirm('Jalankan perbaikan skema? Perintah ALTER TABLE akan dijalankan pada tabel program kerja.');">
                            <input type="hidden" name="action" value="fix_schema">
                            <button type="submit" class="btn btn-warning btn-sm"><i class="fas fa-tools mr-1"></i>Perbaiki Skema</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="card-body">
                <div class="row">
                    <div class="col-md-6">
                        <div class="diag-head">Server</div>
                        <table class="table table-sm diag-table mb-0">
                            <tr><th style="width:160px">Database</th><td class="diag-mono"><?= htmlspecialchars((string)($health['server']['database'] ?? '-')) ?></td></tr>
                            <tr><th>PHP</th><td class="diag-mono"><?= htmlspecialchars((string)($health['server']['php'] ?? '-')) ?></td></tr>
                            <tr><th>PDO / MySQL</th><td class="diag-mono"><?= htmlspecialchars((string)($health['server']['driver'] ?? '-')) ?> / <?= htmlspecialchars((string)($health['server']['server_version'] ?? '-')) ?></td></tr>
                            <tr><th>sql_mode</th><td class="diag-mono"><?= htmlspecialchars(($health['server']['sql_mode'] ?? '') !== '' ? (string)$health['server']['sql_mode'] : '(kosong)') ?></td></tr>
                        </table>
                    </div>
                    <div class="col-md-6">
                        <div class="diag-head">Jumlah data</div>
                        <table class="table table-sm diag-table mb-0">
                            <tr><th style="width:200px">Dokumen RKJM</th><td><?= (int)($health['counts']['rkjm_documents'] ?? 0) ?></td></tr>
                            <tr><th>Program RKJM</th><td><?= (int)($health['counts']['rkjm_programs'] ?? 0) ?></td></tr>
                            <tr><th>Baris Komponen</th><td><?= (int)($health['counts']['master_total'] ?? 0) ?></td></tr>
                            <tr><th>Komponen tertaut RKJM</th><td><?= (int)($health['counts']['master_linked'] ?? 0) ?></td></tr>
                        </table>
                    </div>
                </div>

                <div class="diag-head">Kesehatan skema</div>
                <?php if (!$health['issues']): ?>
                    <div class="alert alert-success py-2 mb-3"><i class="fas fa-check-circle mr-1"></i>Tidak ada masalah skema terdeteksi.</div>
                <?php else: ?>
                    <ul class="mb-3 pl-4">
                        <?php foreach ($health['issues'] as $iss): ?>
                            <li class="text-danger small mb-1"><?= htmlspecialchars($iss) ?></li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>

                <div class="table-responsive">
                    <table class="table table-sm table-bordered diag-table mb-0">
                        <thead>
                            <tr>
                                <th>Tabel</th>
                                <th>Engine</th>
                                <th>Kolom RKJM</th>
                                <th>Kolom program</th>
                                <th>Kolom target</th>
                                <th>Indeks unik urutan</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($health['tables'] as $tname => $tinfo): ?>
                            <?php
                            $colsOk = isset($tinfo['columns']['rkjm_document_id'], $tinfo['columns']['rkjm_program_id'], $tinfo['columns']['rkjm_kode']);
                            $progLen = $tinfo['columns']['program']['max_length'] ?? null;
                            $tgtLen = $tinfo['columns']['target']['max_length'] ?? null;
                            $uniqUrut = false;
                            foreach (($tinfo['indexes'] ?? []) as $ix) {
                                if ($ix['unique'] && count($ix['columns']) === 1 && $ix['columns'][0] === 'urutan') $uniqUrut = true;
                            }
                            ?>
                            <tr>
                                <td class="diag-mono"><?= htmlspecialchars($tname) ?></td>
                                <td class="<?= strcasecmp((string)$tinfo['engine'], 'InnoDB') === 0 ? 'diag-ok' : 'diag-bad font-weight-bold' ?>"><?= htmlspecialchars((string)($tinfo['engine'] ?: '-')) ?></td>
                                <td class="<?= $colsOk ? 'diag-ok' : 'diag-bad font-weight-bold' ?>"><?= $colsOk ? 'lengkap' : 'kurang' ?></td>
                                <td class="<?= ($progLen === null || $progLen >= 255) ? 'diag-ok' : 'diag-bad font-weight-bold' ?>"><?= $progLen !== null ? 'VARCHAR(' . (int)$progLen . ')' : '-' ?></td>
                                <td class="<?= ($tgtLen === null || $tgtLen >= 255) ? 'diag-ok' : 'diag-bad font-weight-bold' ?>"><?= $tgtLen !== null ? 'VARCHAR(' . (int)$tgtLen . ')' : '-' ?></td>
                                <td class="<?= $uniqUrut ? 'diag-bad font-weight-bold' : 'diag-ok' ?>"><?= $uniqUrut ? 'ADA (berbahaya)' : 'tidak ada' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>

                <?php if ($bad_links): ?>
                    <div class="alert alert-warning py-2 mt-3 mb-0">
                        <i class="fas fa-unlink mr-1"></i><?= count($bad_links) ?> komponen punya tautan RKJM tidak valid (program sudah dihapus / beda dokumen).
                        <?php if ($is_editable): ?>
                            <form method="POST" class="d-inline">
                                <input type="hidden" name="action" value="repair_links">
                                <button type="submit" class="btn btn-outline-danger btn-sm ml-2">Bersihkan Tautan</button>
                            </form>
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center">
                <div>
                    <h4 class="mb-1">Dokumen RKJM</h4>
                    <div class="text-muted small">Sinkron memakai dokumen yang dicentang. Dokumen terbaik dipilih otomatis berdasarkan tahun ajaran dan jumlah program.</div>
                </div>
                <?php if ($is_editable): ?>
                    <form method="POST" class="mt-2 mt-md-0 d-flex flex-wrap align-items-center" style="gap:8px;"
                          onsubmit="return confirm('Sinkronkan SEMUA dokumen RKJM ke Komponen Program Kerja?');">
                        <input type="hidden" name="action" value="sync_all">
                        <label class="small text-muted mb-0 d-inline-flex align-items-center" style="gap:4px;">
                            <input type="checkbox" name="sync_update" value="1"> perbarui isian kosong
                        </label>
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-sync-alt mr-1"></i>Sinkron Semua Dokumen</button>
                    </form>
                <?php endif; ?>
            </div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-hover diag-table">
                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Nomor</th>
                                <th>Periode</th>
                                <th>Mencakup <?= (int)$tahun_kalender ?></th>
                                <th>Program</th>
                                <th>Terpetakan</th>
                                <th>Status</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (!$doc_rows): ?>
                            <tr><td colspan="8" class="text-center text-muted py-4">Belum ada dokumen RKJM.</td></tr>
                        <?php endif; ?>
                        <?php foreach ($doc_rows as $dr): ?>
                            <tr>
                                <td><?= (int)$dr['id'] ?><?= $dr['id'] === $best_id ? ' <span class="badge badge-primary">default</span>' : '' ?></td>
                                <td class="diag-mono"><?= htmlspecialchars($dr['nomor'] ?: '-') ?></td>
                                <td><?= htmlspecialchars($dr['periode']) ?></td>
                                <td><?= $dr['covers'] ? '<span class="badge badge-success">ya</span>' : '<span class="badge badge-light border">tidak</span>' ?></td>
                                <td><?= (int)$dr['program'] ?></td>
                                <td>
                                    <?= (int)$dr['mapped'] ?>
                                    <?php if ($dr['program'] > 0): ?>
                                        <small class="text-muted">/ <?= (int)$dr['program'] ?> (<?= (int)round($dr['mapped'] / max(1, $dr['program']) * 100) ?>%)</small>
                                    <?php endif; ?>
                                </td>
                                <td><span class="badge badge-light border"><?= htmlspecialchars($dr['status'] ?: '-') ?></span></td>
                                <td class="text-right text-nowrap">
                                    <?php if ($is_editable && $dr['program'] > 0): ?>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="action" value="sync_doc">
                                            <input type="hidden" name="rkjm_document_id" value="<?= (int)$dr['id'] ?>">
                                            <button type="submit" class="btn btn-primary btn-sm"><i class="fas fa-sync-alt"></i> Sinkron</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <?php if ($sync_result): ?>
            <div class="card">
                <div class="card-header"><h4 class="mb-0">Hasil sinkron terakhir</h4></div>
                <div class="card-body">
                    <?php if (($sync_result['mode'] ?? '') === 'semua'): ?>
                        <?php $r = $sync_result['result']; ?>
                        <div class="mb-2"><strong><?= (int)$r['inserted'] ?></strong> masuk,
                            <strong><?= (int)$r['updated'] ?></strong> diperbarui,
                            <strong><?= (int)$r['skipped'] ?></strong> sudah tertaut.</div>
                        <div class="table-responsive diag-scroll">
                            <table class="table table-sm table-bordered diag-table">
                                <thead><tr><th>Dokumen</th><th>Periode</th><th>Program</th><th>Masuk</th><th>Diperbarui</th><th>Tertaut</th><th>Error</th></tr></thead>
                                <tbody>
                                <?php foreach ($r['docs'] as $d): ?>
                                    <tr>
                                        <td>#<?= (int)$d['id'] ?></td>
                                        <td><?= htmlspecialchars($d['periode']) ?></td>
                                        <td><?= (int)$d['program'] ?></td>
                                        <td><?= (int)$d['inserted'] ?></td>
                                        <td><?= (int)$d['updated'] ?></td>
                                        <td><?= (int)$d['skipped'] ?></td>
                                        <td class="diag-mono">
                                            <?= $d['error'] ? htmlspecialchars((string)$d['error']) : '-' ?>
                                            <?php foreach ($d['errors'] as $er): ?>
                                                <div class="text-danger"><?= htmlspecialchars($er) ?></div>
                                            <?php endforeach; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php else: ?>
                        <?php $r = $sync_result['result']; ?>
                        <div class="mb-2"><strong><?= (int)$r['inserted'] ?></strong> masuk,
                            <strong><?= (int)$r['updated'] ?></strong> diperbarui,
                            <strong><?= (int)$r['skipped'] ?></strong> sudah tertaut,
                            <strong><?= (int)($r['total'] ?? 0) ?></strong> total program pada dokumen.</div>
                        <?php if (!empty($r['failed'])): ?>
                            <div class="alert alert-danger py-2">
                                <div class="font-weight-bold mb-1">Program gagal disinkronkan (<?= count($r['failed']) ?>)</div>
                                <ul class="mb-0 pl-4 diag-scroll">
                                    <?php foreach ($r['failed'] as $f): ?>
                                        <li class="diag-mono">#<?= (int)$f['id'] ?> <?= htmlspecialchars((string)$f['program']) ?>: <span class="text-danger"><?= htmlspecialchars((string)$f['error']) ?></span></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php else: ?>
                            <div class="alert alert-success py-2 mb-0"><i class="fas fa-check-circle mr-1"></i>Tidak ada program yang gagal.</div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="card">
            <div class="card-header"><h4 class="mb-0">Program RKJM belum dipetakan</h4></div>
            <div class="card-body">
                <?php if (!$missing_by_doc): ?>
                    <div class="alert alert-success py-2 mb-0"><i class="fas fa-check-circle mr-1"></i>Semua program RKJM pada dokumen yang punya program sudah dipetakan ke komponen.</div>
                <?php else: ?>
                    <?php foreach ($missing_by_doc as $docId => $progs): ?>
                        <div class="diag-head">Dokumen #<?= (int)$docId ?> (<?= count($progs) ?> program belum dipetakan)</div>
                        <div class="table-responsive diag-scroll">
                            <table class="table table-sm diag-table mb-0">
                                <thead><tr><th style="width:60px">ID</th><th style="width:110px">Kode</th><th>Nama Program</th><th>Bidang</th></tr></thead>
                                <tbody>
                                <?php foreach ($progs as $p): ?>
                                    <tr>
                                        <td><?= (int)$p['id'] ?></td>
                                        <td class="diag-mono"><?= htmlspecialchars((string)($p['kode_program'] ?? '-')) ?></td>
                                        <td><?= htmlspecialchars((string)($p['nama_program'] ?? '')) ?></td>
                                        <td><small class="text-muted"><?= htmlspecialchars((string)($p['bidang_nama'] ?? '')) ?></small></td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>

    </div>
</section>
</div>
<?php include '../templates/footer.php'; ?>
