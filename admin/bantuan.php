<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';
require_once __DIR__ . '/../features/support_client.php';
require_once __DIR__ . '/../features/support_inbox.php';

if (!isAuthorized(['admin', 'kepala_madrasah', 'tata_usaha'])) {
    redirect('../login.php');
}

$userLevel = getUserLevel();
$csrf = appCsrfToken();
$message = null;

if (!function_exists('simad_support_redirect_self')) {
    function simad_support_redirect_self(): void
    {
        $base = 'bantuan.php';
        $sessionType = $_GET['session_type'] ?? ($_POST['session_type'] ?? '');
        if (is_string($sessionType) && $sessionType !== '') {
            $base .= '?' . http_build_query(['session_type' => $sessionType]);
        }
        header('Location: ' . $base);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
        $_SESSION['support_flash'] = ['type' => 'danger', 'text' => 'Token keamanan tidak valid. Muat ulang halaman.'];
        simad_support_redirect_self();
    }

    $action = (string) ($_POST['action'] ?? '');
    $reportedBy = trim((string) ($_SESSION['nama'] ?? $_SESSION['username'] ?? ''));
    try {
        if ($action === 'ticket') {
            $res = simad_support_submit_ticket([
                'category' => $_POST['category'] ?? 'technical',
                'priority' => $_POST['priority'] ?? 'normal',
                'subject' => $_POST['subject'] ?? '',
                'description' => $_POST['description'] ?? '',
                'reported_by' => $reportedBy,
            ]);
        } elseif ($action === 'feature_request') {
            $res = simad_support_submit_feature_request([
                'title' => $_POST['title'] ?? '',
                'module' => $_POST['module'] ?? '',
                'urgency' => $_POST['urgency'] ?? 'normal',
                'description' => $_POST['description'] ?? '',
                'reason' => $_POST['reason'] ?? '',
            ]);
        } else {
            $res = ['ok' => false, 'error' => 'Aksi tidak dikenal.', 'data' => []];
        }

        $number = '';
        if (!empty($res['data']) && is_array($res['data'])) {
            $number = (string) ($res['data']['ticket_number'] ?? $res['data']['request_number'] ?? '');
        }
        if (!empty($res['ok'])) {
            $_SESSION['support_flash'] = [
                'type' => 'success',
                'text' => ($action === 'ticket' ? 'Tiket berhasil dikirim ke Superadmin.' : 'Permintaan fitur berhasil dikirim ke Superadmin.')
                    . ($number !== '' ? ' Nomor: ' . $number : ''),
            ];
        } else {
            $_SESSION['support_flash'] = [
                'type' => 'danger',
                'text' => (string) ($res['error'] ?? '') ?: 'Gagal mengirim permintaan. Coba lagi.',
            ];
        }
    } catch (Throwable $e) {
        error_log('Support action error: ' . $e->getMessage());
        $_SESSION['support_flash'] = ['type' => 'danger', 'text' => 'Terjadi kesalahan saat mengirim permintaan. Coba lagi.'];
    }
    simad_support_redirect_self();
}

if (!empty($_SESSION['support_flash'])) {
    $message = $_SESSION['support_flash'];
    unset($_SESSION['support_flash']);
}

$connected = simad_feature_credentials_configured();

// Sinkronkan balasan Superadmin (throttle internal; paksa saat tombol muat ulang).
if (isset($_GET['refresh']) && (string) $_GET['refresh'] === '1') {
    try { simad_support_inbox_sync($pdo, true); } catch (Throwable $e) { error_log('Support inbox force sync: ' . $e->getMessage()); }
} else {
    try { simad_support_inbox_sync($pdo); } catch (Throwable $e) { error_log('Support inbox sync: ' . $e->getMessage()); }
}
if (isset($_GET['mark_support_read'])) {
    simad_support_inbox_mark_read($pdo);
    simad_support_redirect_self();
}

$recentTickets = [];
$recentFeatureRequests = [];
if ($connected) {
    try {
        $recentTickets = simad_support_list_tickets();
        $recentFeatureRequests = simad_support_list_feature_requests();
    } catch (Throwable $e) {
        error_log('Support list error: ' . $e->getMessage());
    }
}

$selfParams = $userLevel !== 'admin' ? ['session_type' => $userLevel] : [];

$supportUnread = simad_support_inbox_notifications($pdo, true);
$unreadTicketIds = simad_support_inbox_unread_ticket_ids($pdo);
$markSupportReadUrl = 'bantuan.php?' . http_build_query(array_merge($selfParams, ['mark_support_read' => 1]));

$statusLabels = [
    'new' => 'Baru', 'open' => 'Dibuka', 'in_progress' => 'Diproses', 'waiting_customer' => 'Menunggu Anda',
    'resolved' => 'Selesai', 'closed' => 'Ditutup', 'submitted' => 'Diajukan', 'review' => 'Ditinjau',
    'approved' => 'Disetujui', 'rejected' => 'Ditolak', 'planned' => 'Direncanakan', 'implemented' => 'Diterapkan',
];
$page_title = 'Bantuan & Permintaan';

include __DIR__ . '/../templates/header.php';
include __DIR__ . '/../templates/sidebar.php';
?>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Bantuan &amp; Permintaan</h1>
            <div class="section-header-breadcrumb">
                <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                <div class="breadcrumb-item">Bantuan &amp; Permintaan</div>
            </div>
        </div>

        <div class="section-body">
            <div class="container-fluid px-0 support-page">
                <?php if ($message): ?>
                <script>
                document.addEventListener('DOMContentLoaded', function() {
                    var type = <?= json_encode((string) ($message['type'] ?? 'info')) ?>;
                    var icon = type === 'danger' ? 'error' : (type === 'warning' ? 'warning' : (type === 'success' ? 'success' : 'info'));
                    var title = type === 'danger' ? 'Gagal' : (type === 'warning' ? 'Perhatian' : (type === 'success' ? 'Berhasil' : 'Informasi'));
                    Swal.fire({ icon: icon, title: title, text: <?= json_encode((string) ($message['text'] ?? ''), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>, confirmButtonText: 'OK' });
                });
                </script>
                <?php endif; ?>

                <?php if ($supportUnread): ?>
                <div class="alert support-reply-alert alert-dismissible fade show" role="alert">
                    <div class="d-flex align-items-start">
                        <i class="fas fa-bell support-reply-icon"></i>
                        <div class="flex-grow-1">
                            <strong>Ada <?= count($supportUnread) > 99 ? '99+' : count($supportUnread) ?> balasan baru dari Superadmin.</strong>
                            <div class="mt-2 support-reply-list">
                                <?php foreach (array_slice($supportUnread, 0, 4) as $unread): ?>
                                    <?php
                                    $unreadTicket = 0;
                                    if (preg_match('/[?&]ticket_id=(\d+)/', (string) ($unread['link'] ?? ''), $mm)) {
                                        $unreadTicket = (int) $mm[1];
                                    }
                                    ?>
                                    <a href="#" class="support-thread-open" data-ticket-id="<?= $unreadTicket ?>">
                                        <i class="fas fa-comment-dots mr-1"></i><?= htmlspecialchars((string) ($unread['message'] ?? 'Balasan baru'), ENT_QUOTES, 'UTF-8') ?>
                                    </a>
                                <?php endforeach; ?>
                            </div>
                            <a href="<?= htmlspecialchars($markSupportReadUrl, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-outline-primary mt-2">
                                <i class="fas fa-check-double mr-1"></i> Tandai semua dibaca
                            </a>
                        </div>
                        <button type="button" class="close" data-dismiss="alert" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
                    </div>
                </div>
                <script>
                document.addEventListener('DOMContentLoaded', function() {
                    if (typeof Swal === 'undefined') return;
                    Swal.fire({
                        toast: true,
                        position: 'top-end',
                        icon: 'info',
                        title: 'Balasan baru dari Superadmin',
                        text: <?= json_encode(count($supportUnread) . ' tiket memiliki balasan baru.', JSON_UNESCAPED_UNICODE) ?>,
                        showConfirmButton: false,
                        timer: 9000,
                        timerProgressBar: true
                    });
                });
                </script>
                <?php endif; ?>
                <?php if (!$connected): ?>
                <div class="alert alert-warning d-flex align-items-start">
                    <i class="fas fa-exclamation-triangle mr-2 mt-1"></i>
                    <div>
                        <strong>Instalasi belum terhubung ke Superadmin.</strong>
                        Tiket dan permintaan fitur memerlukan lisensi aktif. Buka
                        <a href="lisensi.php<?= $userLevel !== 'admin' ? '?session_type=' . urlencode($userLevel) : '' ?>">Lisensi &amp; Aktivasi</a>
                        untuk menyelesaikan koneksi.
                    </div>
                </div>
                <?php endif; ?>

                <div class="row">
                    <div class="col-xl-6 mb-4">
                        <div class="card support-card h-100">
                            <div class="card-header">
                                <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-headset mr-2"></i>Ajukan Tiket Bantuan</h6>
                            </div>
                            <div class="card-body">
                                <p class="text-muted small mb-3">Laporkan kendala teknis, kesalahan data, atau pertanyaan penggunaan. Tiket diteruskan ke tim Superadmin.</p>
                                <form method="POST" autocomplete="off" class="support-form">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="session_type" value="<?= htmlspecialchars((string) $userLevel, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="ticket">
                                    <div class="form-row">
                                        <div class="form-group col-md-6">
                                            <label class="small font-weight-bold">Kategori</label>
                                            <select class="form-control" name="category" required>
                                                <option value="technical">Teknis</option>
                                                <option value="billing">Lisensi / Pembayaran</option>
                                                <option value="training">Pelatihan / Panduan</option>
                                                <option value="feature">Fitur</option>
                                                <option value="other">Lainnya</option>
                                            </select>
                                        </div>
                                        <div class="form-group col-md-6">
                                            <label class="small font-weight-bold">Prioritas</label>
                                            <select class="form-control" name="priority" required>
                                                <option value="low">Rendah</option>
                                                <option value="normal" selected>Normal</option>
                                                <option value="high">Tinggi</option>
                                                <option value="urgent">Mendesak</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="small font-weight-bold">Subjek</label>
                                        <input type="text" class="form-control" name="subject" maxlength="191" required placeholder="Ringkasan singkat kendala">
                                    </div>
                                    <div class="form-group">
                                        <label class="small font-weight-bold">Deskripsi</label>
                                        <textarea class="form-control" name="description" rows="6" required placeholder="Jelaskan langkah kejadian, pesan error, dan modul yang terdampak."></textarea>
                                    </div>
                                    <div class="d-flex align-items-center justify-content-between">
                                        <small class="text-muted">Dilaporkan oleh: <?= htmlspecialchars((string) ($_SESSION['nama'] ?? $_SESSION['username'] ?? 'Pengguna'), ENT_QUOTES, 'UTF-8') ?></small>
                                        <button type="submit" class="btn btn-primary px-4" <?= $connected ? '' : 'disabled' ?>>
                                            <i class="fas fa-paper-plane mr-1"></i> Kirim Tiket
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>

                    <div class="col-xl-6 mb-4">
                        <div class="card support-card h-100">
                            <div class="card-header">
                                <h6 class="m-0 font-weight-bold text-primary"><i class="fas fa-lightbulb mr-2"></i>Permintaan Fitur</h6>
                            </div>
                            <div class="card-body">
                                <p class="text-muted small mb-3">Usulkan fitur atau perubahan alur kerja. Permintaan akan ditinjau dan masuk ke roadmap Superadmin.</p>
                                <form method="POST" autocomplete="off" class="support-form">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="session_type" value="<?= htmlspecialchars((string) $userLevel, ENT_QUOTES, 'UTF-8') ?>">
                                    <input type="hidden" name="action" value="feature_request">
                                    <div class="form-group">
                                        <label class="small font-weight-bold">Judul Permintaan</label>
                                        <input type="text" class="form-control" name="title" maxlength="191" required placeholder="Contoh: Rekap kehadiran per kelas">
                                    </div>
                                    <div class="form-row">
                                        <div class="form-group col-md-7">
                                            <label class="small font-weight-bold">Modul Terkait</label>
                                            <input type="text" class="form-control" name="module" maxlength="100" placeholder="Contoh: Kehadiran / Akademik">
                                        </div>
                                        <div class="form-group col-md-5">
                                            <label class="small font-weight-bold">Urgensi</label>
                                            <select class="form-control" name="urgency" required>
                                                <option value="low">Rendah</option>
                                                <option value="normal" selected>Normal</option>
                                                <option value="high">Tinggi</option>
                                                <option value="urgent">Mendesak</option>
                                            </select>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="small font-weight-bold">Deskripsi Kebutuhan</label>
                                        <textarea class="form-control" name="description" rows="4" required placeholder="Jelaskan fitur yang dibutuhkan dan hasil yang diharapkan."></textarea>
                                    </div>
                                    <div class="form-group">
                                        <label class="small font-weight-bold">Alasan / Manfaat</label>
                                        <textarea class="form-control" name="reason" rows="2" placeholder="Dampak terhadap pekerjaan madrasah (opsional)."></textarea>
                                    </div>
                                    <div class="text-right">
                                        <button type="submit" class="btn btn-primary px-4" <?= $connected ? '' : 'disabled' ?>>
                                            <i class="fas fa-paper-plane mr-1"></i> Kirim Permintaan
                                        </button>
                                    </div>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if ($connected && ($recentTickets || $recentFeatureRequests)): ?>
                <div class="row">
                    <div class="col-xl-6 mb-4">
                        <div class="card support-card">
                            <div class="card-header d-flex align-items-center justify-content-between">
                                <h6 class="m-0 font-weight-bold"><i class="fas fa-history mr-2 text-primary"></i>Riwayat Tiket</h6>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive support-history">
                                    <table class="table table-sm mb-0">
                                        <thead>
                                            <tr><th>Nomor</th><th>Subjek</th><th>Balasan</th><th>Status</th><th class="text-right">Aksi</th></tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach (array_slice($recentTickets, 0, 10) as $ticket): ?>
                                            <?php
                                            $replyCount = (int) ($ticket['admin_reply_count'] ?? 0);
                                            $ticketIdRow = (int) ($ticket['id'] ?? 0);
                                            $isUnreadRow = isset($unreadTicketIds[$ticketIdRow]);
                                            ?>
                                            <tr class="<?= $isUnreadRow ? 'support-row-new' : '' ?>" data-ticket-row="<?= $ticketIdRow ?>" data-reply-count="<?= $replyCount ?>">
                                                <td class="text-nowrap">
                                                    <button type="button" class="btn btn-link p-0 font-weight-bold support-thread-open" data-ticket-id="<?= $ticketIdRow ?>">
                                                        <?= htmlspecialchars((string) ($ticket['ticket_number'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
                                                    </button>
                                                </td>
                                                <td>
                                                    <button type="button" class="btn btn-link p-0 text-body text-left support-thread-open" data-ticket-id="<?= $ticketIdRow ?>">
                                                        <?= htmlspecialchars((string) ($ticket['subject'] ?? '-'), ENT_QUOTES, 'UTF-8') ?>
                                                    </button>
                                                </td>
                                                <td data-reply-cell>
                                                    <?php if ($isUnreadRow): ?>
                                                    <span class="badge badge-danger">Baru · <?= $replyCount ?></span>
                                                    <?php elseif ($replyCount > 0): ?>
                                                    <span class="badge badge-primary"><?= $replyCount ?> balasan</span>
                                                    <?php else: ?>
                                                    <span class="text-muted small">-</span>
                                                    <?php endif; ?>
                                                </td>
                                                <td><span class="badge badge-light"><?= htmlspecialchars($statusLabels[(string) ($ticket['status'] ?? '')] ?? (string) ($ticket['status'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                                <td class="text-right">
                                                    <button type="button" class="btn btn-sm btn-outline-primary support-thread-open" data-ticket-id="<?= $ticketIdRow ?>">
                                                        <i class="fas fa-eye mr-1"></i>Lihat
                                                    </button>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="col-xl-6 mb-4">
                        <div class="card support-card">
                            <div class="card-header d-flex align-items-center justify-content-between">
                                <h6 class="m-0 font-weight-bold"><i class="fas fa-list-check mr-2 text-primary"></i>Riwayat Permintaan Fitur</h6>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive support-history">
                                    <table class="table table-sm mb-0">
                                        <thead>
                                            <tr><th>Nomor</th><th>Judul</th><th>Status</th></tr>
                                        </thead>
                                        <tbody>
                                        <?php foreach (array_slice($recentFeatureRequests, 0, 10) as $request): ?>
                                            <tr>
                                                <td class="text-nowrap"><?= htmlspecialchars((string) ($request['request_number'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                                <td><?= htmlspecialchars((string) ($request['title'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></td>
                                                <td><span class="badge badge-light"><?= htmlspecialchars($statusLabels[(string) ($request['status'] ?? '')] ?? (string) ($request['status'] ?? '-'), ENT_QUOTES, 'UTF-8') ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php endif; ?>

                <style>
                .support-page .card { border: 1px solid #e9edf5; border-radius: 16px; box-shadow: 0 8px 24px rgba(20, 35, 70, .06); }
                .support-page .card-header { background: #fff; border-bottom: 1px solid #f0f3f8; border-radius: 16px 16px 0 0; padding: 1rem 1.25rem; }
                .support-page .form-control { border-radius: 10px; border-color: #e1e6f0; }
                .support-page textarea.form-control { height: auto; min-height: 150px; resize: vertical; line-height: 1.6; padding: .85rem 1rem; }
                .support-page textarea[name="description"] { min-height: 180px; }
                .support-page textarea[name="reason"] { min-height: 110px; }
                .support-page .form-control:focus { border-color: #b9c6ff; box-shadow: 0 0 0 .2rem rgba(78, 115, 223, .12); }
                .support-page .btn { border-radius: 10px; font-weight: 600; }
                .support-page .table thead th { border-top: 0; border-bottom: 1px solid #e9edf5; background: #f7f9fc; color: #7b8499; font-size: .68rem; letter-spacing: .06em; text-transform: uppercase; font-weight: 700; }
                .support-page .table td { border-top: 1px solid #f2f4f9; vertical-align: middle; }
                .support-page .badge { border-radius: 999px; padding: .42em .7em; font-weight: 600; }
                .support-page .support-history { max-height: 320px; overflow-y: auto; }
                .support-page .support-bubble { max-width: 85%; border-radius: 14px; padding: .75rem 1rem; margin-bottom: .85rem; border: 1px solid #eef1f7; }
                .support-page .support-bubble-admin { background: #f7f9fc; color: #25304a; margin-right: auto; }
                .support-page .support-bubble-user { background: #eef4ff; color: #1f2a44; margin-left: auto; border-color: #dde8ff; }
                .support-page .support-bubble-meta { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #8a93a6; margin-bottom: .35rem; }
                .support-page .support-bubble-body { font-size: .9rem; line-height: 1.6; }
                .support-page .support-reply-alert { background: #fff7ed; border: 1px solid #fed7aa; color: #7c2d12; border-radius: 14px; padding: 1rem 1.1rem; }
                .support-page .support-reply-icon { color: #ea580c; font-size: 1.15rem; margin-right: .75rem; margin-top: .15rem; }
                .support-page .support-reply-list { display: flex; flex-direction: column; gap: .3rem; }
                .support-page .support-reply-list a { color: #9a3412; font-weight: 600; }
                .support-page .support-reply-list a:hover { text-decoration: underline; }
                .support-page tr.support-row-new td { background: #fff7ed; }
                .support-page tr.support-row-new td:first-child { box-shadow: inset 3px 0 0 #ea580c; }
                .support-thread-modal .modal-content { border: 0; border-radius: 16px; overflow: hidden; }
                .support-thread-modal .modal-header { background: #fff; border-bottom: 1px solid #f0f3f8; padding: 1rem 1.25rem; }
                .support-thread-modal .modal-body { background: #fbfcfe; max-height: 65vh; overflow-y: auto; padding: 1.25rem; }
                .support-thread-modal .modal-footer { background: #fff; border-top: 1px solid #f0f3f8; }
                .support-thread-modal .support-bubble { max-width: 85%; border-radius: 14px; padding: .75rem 1rem; margin-bottom: .85rem; border: 1px solid #eef1f7; }
                .support-thread-modal .support-bubble-admin { background: #fff; color: #25304a; margin-right: auto; }
                .support-thread-modal .support-bubble-user { background: #eef4ff; color: #1f2a44; margin-left: auto; border-color: #dde8ff; }
                .support-thread-modal .support-bubble-meta { font-size: .68rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: #8a93a6; margin-bottom: .35rem; }
                .support-thread-modal .support-bubble-body { font-size: .9rem; line-height: 1.6; white-space: pre-line; word-break: break-word; }
                </style>

                <script>
                (function() {
                    document.querySelectorAll('form.support-form').forEach(function(form) {
                        form.addEventListener('submit', function() {
                            var btn = form.querySelector('button[type="submit"]');
                            if (btn) {
                                btn.disabled = true;
                                btn.innerHTML = '<span class="spinner-border spinner-border-sm mr-1"></span>Mengirim...';
                            }
                        });
                    });
                })();
                </script>
            </div>
        </div>
    </section>
</div>

<div class="modal fade support-thread-modal" id="supportThreadModal" tabindex="-1" role="dialog" aria-labelledby="supportThreadTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h6 class="modal-title m-0 font-weight-bold" id="supportThreadTitle">Percakapan Tiket</h6>
                    <small class="text-muted" id="supportThreadSubject"></small>
                </div>
                <div class="d-flex align-items-center">
                    <span class="badge badge-light mr-2" id="supportThreadStatus"></span>
                    <button type="button" class="close ml-2" data-dismiss="modal" aria-label="Tutup"><span aria-hidden="true">&times;</span></button>
                </div>
            </div>
            <div class="modal-body" id="supportThreadBody">
                <div class="text-center text-muted py-4">
                    <span class="spinner-border spinner-border-sm mr-2"></span>Memuat percakapan...
                </div>
            </div>
            <div class="modal-footer d-flex justify-content-between">
                <small class="text-muted">Balasan Superadmin tampil di sini.</small>
                <div>
                    <button type="button" class="btn btn-sm btn-light" id="supportThreadRefresh"><i class="fas fa-sync-alt mr-1"></i>Muat ulang</button>
                    <button type="button" class="btn btn-sm btn-primary" data-dismiss="modal">Tutup</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var modalEl = document.getElementById('supportThreadModal');
    if (!modalEl) return;
    var $ = window.jQuery;
    if (!$ || !$.fn.modal) return;

    var bodyEl = document.getElementById('supportThreadBody');
    var titleEl = document.getElementById('supportThreadTitle');
    var subjectEl = document.getElementById('supportThreadSubject');
    var statusEl = document.getElementById('supportThreadStatus');
    var refreshBtn = document.getElementById('supportThreadRefresh');
    var currentId = 0;
    var statusLabels = <?= json_encode($statusLabels, JSON_UNESCAPED_UNICODE) ?>;

    function bubble(name, time, text, isAdmin) {
        var wrap = document.createElement('div');
        wrap.className = 'support-bubble ' + (isAdmin ? 'support-bubble-admin' : 'support-bubble-user');
        var meta = document.createElement('div');
        meta.className = 'support-bubble-meta';
        meta.textContent = (name || (isAdmin ? 'Tim Superadmin' : 'Anda')) + (time ? ' · ' + time : '');
        var content = document.createElement('div');
        content.className = 'support-bubble-body';
        content.textContent = text || '';
        wrap.appendChild(meta);
        wrap.appendChild(content);
        return wrap;
    }

    function render(data) {
        var ticket = data.ticket || {};
        titleEl.textContent = ticket.ticket_number || 'Percakapan Tiket';
        subjectEl.textContent = ticket.subject || '';
        statusEl.textContent = statusLabels[ticket.status] || ticket.status || '';
        statusEl.style.display = ticket.status ? '' : 'none';

        bodyEl.innerHTML = '';
        if (ticket.description) {
            bodyEl.appendChild(bubble('Pesan awal Anda', ticket.created_at || '', ticket.description, false));
        }
        var descriptionShown = !!(ticket.description || '').trim();
        (data.messages || []).forEach(function(msg) {
            var isAdmin = String(msg.sender_type || '').toLowerCase() === 'admin';
            if (!isAdmin && descriptionShown && String(msg.message || '').trim() === String(ticket.description || '').trim()) {
                descriptionShown = false;
                return;
            }
            bodyEl.appendChild(bubble(isAdmin ? (msg.admin_name || 'Tim Superadmin') : 'Anda', msg.created_at || '', msg.message || '', isAdmin));
        });
        if (!bodyEl.children.length) {
            var empty = document.createElement('p');
            empty.className = 'text-muted mb-0';
            empty.textContent = 'Belum ada pesan pada tiket ini.';
            bodyEl.appendChild(empty);
        }
    }

    function markRowRead(id) {
        var row = document.querySelector('tr[data-ticket-row="' + id + '"]');
        if (!row || !row.classList.contains('support-row-new')) return;
        row.classList.remove('support-row-new');
        var count = parseInt(row.getAttribute('data-reply-count') || '0', 10);
        var cell = row.querySelector('[data-reply-cell]');
        if (cell) {
            cell.innerHTML = '';
            var badge = document.createElement('span');
            badge.className = count > 0 ? 'badge badge-primary' : 'text-muted small';
            badge.textContent = count > 0 ? count + ' balasan' : '-';
            cell.appendChild(badge);
        }
        document.querySelectorAll('.notif-count-badge').forEach(function(el) {
            var n = parseInt(el.getAttribute('data-count') || '0', 10);
            if (n > 0) {
                n -= 1;
                el.setAttribute('data-count', String(n));
                el.textContent = n > 99 ? '99+' : String(n);
                if (n === 0) el.style.display = 'none';
            }
        });
        if (!document.querySelector('tr.support-row-new')) {
            var alertEl = document.querySelector('.support-reply-alert');
            if (alertEl) $(alertEl).alert('close');
        }
    }

    function load(id, force) {
        if (!id) return;
        bodyEl.innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm mr-2"></span>Memuat percakapan...</div>';
        var url = 'support_thread.php?id=' + encodeURIComponent(id) + (force ? '&refresh=1' : '');
        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function(res) { return res.json().catch(function() { return { ok: false, error: 'Respons tidak valid.' }; }); })
            .then(function(data) {
                if (!data || !data.ok) {
                    bodyEl.innerHTML = '';
                    var alertBox = document.createElement('div');
                    alertBox.className = 'alert alert-danger mb-0';
                    alertBox.textContent = (data && data.error) || 'Gagal memuat percakapan.';
                    bodyEl.appendChild(alertBox);
                    return;
                }
                render(data);
                markRowRead(id);
            })
            .catch(function() {
                bodyEl.innerHTML = '';
                var alertBox = document.createElement('div');
                alertBox.className = 'alert alert-danger mb-0';
                alertBox.textContent = 'Gagal menghubungi server. Coba lagi.';
                bodyEl.appendChild(alertBox);
            });
    }

    document.addEventListener('click', function(event) {
        var trigger = event.target.closest ? event.target.closest('.support-thread-open') : null;
        if (!trigger) return;
        event.preventDefault();
        var id = parseInt(trigger.getAttribute('data-ticket-id') || '0', 10);
        if (!id) return;
        currentId = id;
        bodyEl.innerHTML = '<div class="text-center text-muted py-4"><span class="spinner-border spinner-border-sm mr-2"></span>Memuat percakapan...</div>';
        $('#supportThreadModal').modal('show');
        load(id, false);
    });

    if (refreshBtn) {
        refreshBtn.addEventListener('click', function() {
            load(currentId, true);
        });
    }
});
</script>

<?php include __DIR__ . '/../templates/footer.php'; ?>
