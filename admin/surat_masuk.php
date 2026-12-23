<?php
error_reporting(E_ALL & ~E_DEPRECATED);

require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/endpoint_registry.php';
require_once '../config/sims_surat_helper.php';

if (session_status() == PHP_SESSION_NONE) {
    session_start();
}

if (!isAuthorized(['admin', 'kepala_madrasah', 'tata_usaha'])) {
    redirect('../login.php');
}

$page_title = 'Surat Masuk';

$css_libs = [
    'https://cdn.datatables.net/1.10.25/css/dataTables.bootstrap4.min.css',
];
$js_libs = [
    'https://cdn.datatables.net/1.10.25/js/jquery.dataTables.min.js',
    'https://cdn.datatables.net/1.10.25/js/dataTables.bootstrap4.min.js',
];

$search = trim((string)($_GET['search'] ?? ''));
$params = ['limit' => 1000];
if ($search !== '') {
    $params['search'] = $search;
}

$force_refresh = isset($_GET['refresh']) && $_GET['refresh'] === '1';
if ($force_refresh) {
    get_sims_surat_counts(true);
}

$response = fetch_sims_surat('surat-masuk', $params, $force_refresh);
$all_surat_rows = $response['data'] ?? [];
$fetch_error = null;
if (($response['status'] ?? '') === 'error') {
    $fetch_error = $response['message'] ?? 'Gagal mengambil data dari SIMS';
} elseif (!empty($response['from_cache'])) {
    $cache_at = (string)($response['cache_time'] ?? '');
    $sync_err = (string)($response['sync_error'] ?? '');
    $fetch_error = 'Data ditampilkan dari cache' . ($cache_at !== '' ? ' (' . $cache_at . ')' : '') . '. Gagal sinkron live ke SIMS' . ($sync_err !== '' ? ': ' . $sync_err : '.');
}

$selected_tahun = trim((string)($_GET['tahun'] ?? ''));
$selected_pengirim = trim((string)($_GET['pengirim'] ?? ''));

$tahun_list = [];
$pengirim_list = [];
foreach ($all_surat_rows as $r) {
    $tgl = !empty($r['tgl_surat']) ? $r['tgl_surat'] : ($r['tgl_terima'] ?? '');
    if ($tgl) {
        $y = date('Y', strtotime($tgl));
        if ($y && !in_array($y, $tahun_list, true)) {
            $tahun_list[] = $y;
        }
    }
    $p = trim((string)($r['pengirim'] ?? ''));
    if ($p !== '' && !in_array($p, $pengirim_list, true)) {
        $pengirim_list[] = $p;
    }
}
rsort($tahun_list);
natcasesort($pengirim_list);

$surat_rows = $all_surat_rows;
if ($selected_tahun !== '' || $selected_pengirim !== '') {
    $surat_rows = array_filter($all_surat_rows, static function($r) use ($selected_tahun, $selected_pengirim) {
        if ($selected_tahun !== '') {
            $tgl = !empty($r['tgl_surat']) ? $r['tgl_surat'] : ($r['tgl_terima'] ?? '');
            $y = $tgl ? date('Y', strtotime($tgl)) : '';
            if ($y !== $selected_tahun) return false;
        }
        if ($selected_pengirim !== '') {
            $p = trim((string)($r['pengirim'] ?? ''));
            if (strcasecmp($p, $selected_pengirim) !== 0) return false;
        }
        return true;
    });
}

$js_page = [<<<'JS'
$(document).ready(function() {
    if ($('#table-surat-masuk').length) {
        $('#table-surat-masuk').DataTable({
            'order': [[0, 'asc']],
            'columnDefs': [
                { 'sortable': false, 'targets': [6] }
            ],
            'language': {
                'lengthMenu': 'Tampilkan _MENU_ entri',
                'zeroRecords': 'Tidak ada surat masuk yang ditemukan',
                'info': 'Menampilkan _START_ sampai _END_ dari _TOTAL_ entri',
                'infoEmpty': 'Menampilkan 0 sampai 0 dari 0 entri',
                'search': 'Cari:',
                'paginate': {
                    'first': 'Pertama',
                    'last': 'Terakhir',
                    'next': 'Selanjutnya',
                    'previous': 'Sebelumnya'
                }
            }
        });
    }

    $(document).on('click', '.btn-preview-surat', function(e) {
        e.preventDefault();
        var url = $(this).data('file');
        var title = $(this).data('title') || 'Preview Surat Masuk';
        if (!url) {
            Swal.fire({ icon: 'warning', title: 'Perhatian', text: 'File surat tidak tersedia.' });
            return;
        }
        var targetUrl = 'view_surat.php?url=' + encodeURIComponent(url) + '&title=' + encodeURIComponent(title);
        window.open(targetUrl, '_blank');
    });
});
JS
];

include '../templates/header.php';
include '../templates/sidebar.php';
?>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Surat Masuk</h1>
            <?php echo render_breadcrumb(); ?>
        </div>

        <div class="section-body">
            <?php if ($fetch_error): ?>
                <div class="alert alert-warning alert-dismissible show fade">
                    <div class="alert-body">
                        <button class="close" data-dismiss="alert"><span>&times;</span></button>
                        <i class="fas fa-exclamation-triangle mr-2"></i><?= htmlspecialchars($fetch_error) ?>
                    </div>
                </div>
            <?php endif; ?>

            <div class="card">
                <div class="card-header">
                    <h4>Daftar Surat Masuk (SIMS)</h4>
                    <div class="card-header-action">
                        <a href="?refresh=1" class="btn btn-outline-primary mr-2" title="Sinkron Ulang Data SIMS">
                            <i class="fas fa-sync-alt"></i> Sinkron
                        </a>
                        <span class="badge badge-primary font-weight-bold" style="font-size:14px; padding:6px 12px;">
                            Total: <?= count($surat_rows) ?> Surat
                        </span>
                    </div>
                </div>
                <div class="card-body">
                    <form method="GET" class="form-inline mb-3">
                        <?php if (isset($_GET['session_type'])): ?>
                            <input type="hidden" name="session_type" value="<?= htmlspecialchars($_GET['session_type']) ?>">
                        <?php endif; ?>
                        <div class="form-group mr-3 mb-2">
                            <label for="filterTahun" class="mr-2 font-weight-bold">Tahun:</label>
                            <select name="tahun" id="filterTahun" class="form-control form-control-sm" onchange="this.form.submit()">
                                <option value="">-- Semua Tahun --</option>
                                <?php foreach ($tahun_list as $y): ?>
                                    <option value="<?= htmlspecialchars($y) ?>" <?= $selected_tahun === (string)$y ? 'selected' : '' ?>><?= htmlspecialchars($y) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group mr-3 mb-2">
                            <label for="filterPengirim" class="mr-2 font-weight-bold">Pengirim:</label>
                            <select name="pengirim" id="filterPengirim" class="form-control form-control-sm" onchange="this.form.submit()">
                                <option value="">-- Semua Pengirim --</option>
                                <?php foreach ($pengirim_list as $p): ?>
                                    <option value="<?= htmlspecialchars($p) ?>" <?= strcasecmp($selected_pengirim, $p) === 0 ? 'selected' : '' ?>><?= htmlspecialchars($p) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <?php if ($selected_tahun !== '' || $selected_pengirim !== ''): ?>
                            <a href="surat_masuk.php<?= isset($_GET['session_type']) ? '?session_type=' . urlencode($_GET['session_type']) : '' ?>" class="btn btn-sm btn-secondary mb-2">
                                <i class="fas fa-undo"></i> Reset Filter
                            </a>
                        <?php endif; ?>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-striped" id="table-surat-masuk">
                            <thead>
                                <tr>
                                    <th class="text-center" width="5%">No</th>
                                    <th>Tanggal Terima</th>
                                    <th>No Surat</th>
                                    <th>Tanggal Surat</th>
                                    <th>Perihal</th>
                                    <th>Pengirim</th>
                                    <th class="text-center" width="12%">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($surat_rows as $i => $row): ?>
                                    <tr>
                                        <td class="text-center"><?= $i + 1 ?></td>
                                        <td><?= formatDateDMY($row['tgl_terima'] ?? '') ?></td>
                                        <td><strong><?= htmlspecialchars($row['no_surat'] ?? '-') ?></strong></td>
                                        <td><?= formatDateDMY($row['tgl_surat'] ?? '') ?></td>
                                        <td><?= htmlspecialchars($row['perihal'] ?? '-') ?></td>
                                        <td><?= htmlspecialchars($row['pengirim'] ?? '-') ?></td>
                                        <td class="text-center">
                                            <?php if (!empty($row['file_url'])): ?>
                                                <a href="view_surat.php?url=<?= urlencode($row['file_url']) ?>&amp;title=<?= urlencode('Surat Masuk: ' . ($row['no_surat'] ?? '')) ?>"
                                                   target="_blank"
                                                   class="btn btn-info btn-sm btn-preview-surat"
                                                   data-file="<?= htmlspecialchars($row['file_url'], ENT_QUOTES) ?>"
                                                   data-title="Surat Masuk: <?= htmlspecialchars($row['no_surat'] ?? '', ENT_QUOTES) ?>">
                                                    <i class="fas fa-eye"></i> Lihat
                                                </a>
                                            <?php else: ?>
                                                <span class="badge badge-secondary">Tidak ada file</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<?php include '../templates/footer.php'; ?>
