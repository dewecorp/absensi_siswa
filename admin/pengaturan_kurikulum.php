<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/kurikulum_helper.php';

if (!isAuthorized(['admin'])) {
    redirect('../login.php');
}

$page_title = 'Pengaturan Kurikulum AI';
$message = null;
kurikulum_ref_ensure_schema($pdo);

$kurikulum_options = [
    'UMUM' => 'Umum (berlaku semua kurikulum)',
    'CP_BSKAP_046' => 'CP BSKAP 046/H/KR/2025 (Nasional/Merdeka)',
    'KMA_1503_KBC' => 'KMA 1503/2025 + KBC (Madrasah)',
    'LAINNYA' => 'Lainnya',
];

$upload_dir = dirname(__DIR__) . '/uploads/kurikulum';
if (!is_dir($upload_dir)) {
    @mkdir($upload_dir, 0777, true);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aksi = $_POST['aksi'] ?? '';

    if ($aksi === 'tambah') {
        $kurikulum_key = trim((string)($_POST['kurikulum_key'] ?? 'UMUM'));
        $nama = trim((string)($_POST['nama_dokumen'] ?? ''));
        $jenis = trim((string)($_POST['jenis_dokumen'] ?? 'umum'));
        $sumber_url = trim((string)($_POST['sumber_url'] ?? ''));
        if (!isset($kurikulum_options[$kurikulum_key])) $kurikulum_key = 'UMUM';
        if ($nama === '') $nama = 'Referensi Kurikulum';
        $file_path_db = null;
        $isi_ringkas = '';
        $uploaded_abs = '';

        if (!empty($_FILES['dokumen']['name']) && (int)$_FILES['dokumen']['error'] === UPLOAD_ERR_OK) {
            $tmp = (string)$_FILES['dokumen']['tmp_name'];
            $orig = basename((string)$_FILES['dokumen']['name']);
            $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
            $allowed = ['pdf', 'docx', 'txt', 'md'];
            $size = (int)($_FILES['dokumen']['size'] ?? 0);
            if (!in_array($ext, $allowed, true)) {
                $message = ['type' => 'danger', 'text' => 'Format file harus PDF, DOCX, TXT, atau MD.'];
            } elseif ($size > 15 * 1024 * 1024) {
                $message = ['type' => 'danger', 'text' => 'Ukuran file maksimal 15 MB.'];
            } else {
                $safe = preg_replace('/[^A-Za-z0-9_\-]+/', '_', pathinfo($orig, PATHINFO_FILENAME));
                $fname = 'kur_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '_' . substr($safe, 0, 60) . '.' . $ext;
                $dest = $upload_dir . '/' . $fname;
                if (@move_uploaded_file($tmp, $dest)) {
                    $uploaded_abs = $dest;
                    $file_path_db = 'uploads/kurikulum/' . $fname;
                    $isi_ringkas = kurikulum_ref_extract_text($dest);
                } else {
                    $message = ['type' => 'danger', 'text' => 'Gagal menyimpan file upload.'];
                }
            }
        }

        if ($message === null) {
            if ($file_path_db === null && $sumber_url === '' && trim((string)($_POST['isi_ringkas_manual'] ?? '')) === '') {
                $message = ['type' => 'warning', 'text' => 'Isi file, URL sumber, atau ringkasan teks minimal salah satu.'];
            } else {
                $manual = trim((string)($_POST['isi_ringkas_manual'] ?? ''));
                if ($manual !== '') {
                    $isi_ringkas = $manual . ($isi_ringkas !== '' ? "\n\n" . $isi_ringkas : '');
                }
                try {
                    $st = $pdo->prepare("INSERT INTO tb_kurikulum_referensi (kurikulum_key, nama_dokumen, jenis_dokumen, file_path, sumber_url, isi_ringkas, is_active, created_by) VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
                    $st->execute([$kurikulum_key, $nama, $jenis, $file_path_db, ($sumber_url !== '' ? $sumber_url : null), ($isi_ringkas !== '' ? $isi_ringkas : null), (int)($_SESSION['user_id'] ?? 0)]);
                    $message = ['type' => 'success', 'text' => 'Referensi kurikulum berhasil disimpan. Generator AI akan memakainya sebagai acuan.'];
                } catch (Throwable $e) {
                    if ($uploaded_abs !== '' && is_file($uploaded_abs)) @unlink($uploaded_abs);
                    $message = ['type' => 'danger', 'text' => 'Gagal menyimpan: ' . $e->getMessage()];
                }
            }
        }
    }

    if ($aksi === 'edit') {
        $id = (int)($_POST['id'] ?? 0);
        $kurikulum_key = trim((string)($_POST['kurikulum_key'] ?? 'UMUM'));
        $nama = trim((string)($_POST['nama_dokumen'] ?? ''));
        $jenis = trim((string)($_POST['jenis_dokumen'] ?? 'umum'));
        $sumber_url = trim((string)($_POST['sumber_url'] ?? ''));
        $isi_manual = trim((string)($_POST['isi_ringkas_manual'] ?? ''));
        if (!isset($kurikulum_options[$kurikulum_key])) $kurikulum_key = 'UMUM';
        if ($id <= 0 || $nama === '') {
            $message = ['type' => 'warning', 'text' => 'Data edit tidak lengkap.'];
        } else {
            try {
                $st = $pdo->prepare("SELECT * FROM tb_kurikulum_referensi WHERE id=? LIMIT 1");
                $st->execute([$id]);
                $old = $st->fetch(PDO::FETCH_ASSOC);
                if (!$old) {
                    $message = ['type' => 'danger', 'text' => 'Data referensi tidak ditemukan.'];
                } else {
                    $file_path_db = (string)($old['file_path'] ?? '');
                    $isi_ringkas = (string)($old['isi_ringkas'] ?? '');
                    $old_file_warning = '';
                    $new_dest = '';
                    $old_file_to_delete = '';
                    if (!empty($_FILES['dokumen']['name']) && (int)$_FILES['dokumen']['error'] === UPLOAD_ERR_OK) {
                        $tmp = (string)$_FILES['dokumen']['tmp_name'];
                        $orig = basename((string)$_FILES['dokumen']['name']);
                        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
                        $allowed = ['pdf', 'docx', 'txt', 'md'];
                        $size = (int)($_FILES['dokumen']['size'] ?? 0);
                        if (!in_array($ext, $allowed, true)) {
                            $message = ['type' => 'danger', 'text' => 'Format file harus PDF, DOCX, TXT, atau MD.'];
                        } elseif ($size > 15 * 1024 * 1024) {
                            $message = ['type' => 'danger', 'text' => 'Ukuran file maksimal 15 MB.'];
                        } else {
                            $safe = preg_replace('/[^A-Za-z0-9_\-]+/', '_', pathinfo($orig, PATHINFO_FILENAME));
                            $fname = 'kur_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '_' . substr($safe, 0, 60) . '.' . $ext;
                            $dest = $upload_dir . '/' . $fname;
                            if (@move_uploaded_file($tmp, $dest)) {
                                $new_dest = $dest;
                                $old_file_to_delete = $file_path_db;
                                $file_path_db = 'uploads/kurikulum/' . $fname;
                                $isi_ringkas = kurikulum_ref_extract_text($dest);
                            } else {
                                $message = ['type' => 'danger', 'text' => 'Gagal menyimpan file upload baru.'];
                            }
                        }
                    }
                    if ($message === null) {
                        if ($isi_manual !== '') {
                            $isi_ringkas = $isi_manual; // manual override
                        }
                        $up = $pdo->prepare("UPDATE tb_kurikulum_referensi SET kurikulum_key=?, nama_dokumen=?, jenis_dokumen=?, file_path=?, sumber_url=?, isi_ringkas=? WHERE id=?");
                        $up->execute([$kurikulum_key, $nama, $jenis, ($file_path_db !== '' ? $file_path_db : null), ($sumber_url !== '' ? $sumber_url : null), ($isi_ringkas !== '' ? $isi_ringkas : null), $id]);
                        if ($old_file_to_delete !== '' && !kurikulum_ref_delete_file($old_file_to_delete)) {
                            $old_file_warning = 'File lama gagal dihapus dari direktori. Hapus manual: ' . $old_file_to_delete;
                        }
                        $message = ['type' => $old_file_warning !== '' ? 'warning' : 'success', 'text' => 'Referensi kurikulum berhasil diperbarui.' . ($old_file_warning !== '' ? ' ' . $old_file_warning : '')];
                    }
                }
            } catch (Throwable $e) {
                if (!empty($new_dest) && is_file($new_dest)) @unlink($new_dest);
                $message = ['type' => 'danger', 'text' => 'Gagal memperbarui: ' . $e->getMessage()];
            }
        }
    }

    if ($aksi === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $val = (int)($_POST['val'] ?? 0);
        try {
            $pdo->prepare("UPDATE tb_kurikulum_referensi SET is_active=? WHERE id=?")->execute([$val ? 1 : 0, $id]);
            $message = ['type' => 'success', 'text' => 'Status referensi diperbarui.'];
        } catch (Throwable $e) {
            $message = ['type' => 'danger', 'text' => 'Gagal memperbarui status.'];
        }
    }

    if ($aksi === 'ekstrak_ulang') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $st = $pdo->prepare("SELECT * FROM tb_kurikulum_referensi WHERE id=? LIMIT 1");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $message = ['type' => 'danger', 'text' => 'Data referensi tidak ditemukan.'];
            } elseif (empty($row['file_path'])) {
                $message = ['type' => 'warning', 'text' => 'Referensi ini tidak punya file upload. Isi teks acuan lewat tombol Edit.'];
            } else {
                $rel = (string)$row['file_path'];
                $abs = $rel;
                if (!preg_match('/^[A-Za-z]:[\\\\\/]|^\//', $abs)) {
                    $abs = dirname(__DIR__) . '/' . ltrim(str_replace('\\', '/', $rel), '/');
                }
                if (!is_file($abs)) {
                    $message = ['type' => 'danger', 'text' => 'File referensi tidak ditemukan di server: ' . $rel];
                } else {
                    $isi = kurikulum_ref_extract_text($abs);
                    if ($isi === '') {
                        $message = ['type' => 'warning', 'text' => 'Teks tidak bisa diekstrak dari file ini (kemungkinan PDF hasil scan/gambar). Gunakan ringkasan manual lewat Edit.'];
                    } else {
                        $pdo->prepare("UPDATE tb_kurikulum_referensi SET isi_ringkas=?, updated_at=NOW() WHERE id=?")->execute([$isi, $id]);
                        $message = ['type' => 'success', 'text' => 'Ekstraksi ulang selesai. Teks acuan: ' . number_format(mb_strlen($isi), 0, ',', '.') . ' karakter.'];
                    }
                }
            }
        } catch (Throwable $e) {
            $message = ['type' => 'danger', 'text' => 'Gagal ekstrak ulang: ' . $e->getMessage()];
        }
    }

    if ($aksi === 'hapus') {
        $id = (int)($_POST['id'] ?? 0);
        try {
            $st = $pdo->prepare("SELECT file_path FROM tb_kurikulum_referensi WHERE id=? LIMIT 1");
            $st->execute([$id]);
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $message = ['type' => 'warning', 'text' => 'Referensi tidak ditemukan.'];
            } else {
                $file_path = (string)($row['file_path'] ?? '');
                // Hapus file lebih dulu. Jika gagal, data DB tidak dihapus agar tidak ada file yatim.
                if ($file_path !== '' && !kurikulum_ref_delete_file($file_path)) {
                    $message = ['type' => 'danger', 'text' => 'File gagal dihapus dari direktori, data tidak dihapus. Periksa izin/lock file: ' . $file_path];
                } else {
                    $pdo->prepare("DELETE FROM tb_kurikulum_referensi WHERE id=?")->execute([$id]);
                    $message = ['type' => 'success', 'text' => 'Referensi dan file di direktori berhasil dihapus.'];
                }
            }
        } catch (Throwable $e) {
            $message = ['type' => 'danger', 'text' => 'Gagal menghapus referensi.'];
        }
    }
}

$rows = [];
try {
    $rows = $pdo->query("SELECT * FROM tb_kurikulum_referensi ORDER BY is_active DESC, kurikulum_key ASC, updated_at DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $rows = [];
}

$js_page = [];
if ($message) {
    $swal_icon = $message['type'] === 'success' ? 'success' : ($message['type'] === 'warning' ? 'warning' : 'error');
    $swal_title = $message['type'] === 'success' ? 'Berhasil!' : 'Perhatian!';
    $js_page[] = "Swal.fire({icon:'{$swal_icon}',title:" . json_encode($swal_title) . ",text:" . json_encode($message['text']) . ",timer:2500,showConfirmButton:false});";
}
$js_page[] = <<<'JS'
document.addEventListener('submit', function(e) {
  var f = e.target;
  if (!f.classList || !f.classList.contains('form-hapus-kurikulum')) return;
  e.preventDefault();
  Swal.fire({
    title: 'Hapus referensi?',
    text: 'Dokumen referensi yang dihapus tidak bisa dikembalikan.',
    icon: 'warning',
    showCancelButton: true,
    confirmButtonColor: '#d33',
    cancelButtonColor: '#6c757d',
    confirmButtonText: 'Ya, hapus!',
    cancelButtonText: 'Batal'
  }).then(function(res){ if (res.isConfirmed) f.submit(); });
});
document.addEventListener('submit', function(e) {
  var f = e.target;
  if (!f.classList || !f.classList.contains('form-ekstrak-kurikulum')) return;
  e.preventDefault();
  Swal.fire({
    title: 'Ekstrak ulang teks?',
    text: 'Teks acuan akan dibaca ulang dari file dan menggantikan teks yang tersimpan sekarang. Proses bisa beberapa detik untuk file besar.',
    icon: 'question',
    showCancelButton: true,
    confirmButtonText: 'Ya, ekstrak ulang',
    cancelButtonText: 'Batal'
  }).then(function(res){ if (res.isConfirmed) f.submit(); });
});
document.addEventListener('click', function(e) {
  var b = e.target.closest ? e.target.closest('.btn-edit-kurikulum') : null;
  if (!b) return;
  document.getElementById('editKurId').value = b.getAttribute('data-id') || '';
  document.getElementById('editKurKey').value = b.getAttribute('data-key') || 'UMUM';
  document.getElementById('editKurNama').value = b.getAttribute('data-nama') || '';
  document.getElementById('editKurJenis').value = b.getAttribute('data-jenis') || 'umum';
  document.getElementById('editKurUrl').value = b.getAttribute('data-url') || '';
  var chars = parseInt(b.getAttribute('data-chars') || '0', 10);
  var file = b.getAttribute('data-file') || '';
  document.getElementById('editKurRingkas').value = '';
  document.getElementById('editKurInfo').innerHTML = 'Teks acuan tersimpan: <b>' + chars.toLocaleString('id-ID') + '</b> karakter'
    + (file ? ' &middot; file: <b>' + file.replace(/[<>&]/g, '') + '</b>' : '');
  $('#modalEditKurikulum').modal('show');
});
JS;

require_once '../templates/header.php';
require_once '../templates/sidebar.php';
?>
<div class="main-content">
  <section class="section">
    <div class="section-header">
      <h1><i class="fas fa-book-open mr-2"></i>Pengaturan Kurikulum AI</h1>
      <div class="section-header-breadcrumb">
        <div class="breadcrumb-item"><a href="dashboard.php">Dashboard</a></div>
        <div class="breadcrumb-item active">Kurikulum AI</div>
      </div>
    </div>

    <div class="section-body">
      <div class="alert alert-info alert-has-icon">
        <div class="alert-icon"><i class="far fa-lightbulb"></i></div>
        <div class="alert-body">
          <div class="alert-title">Cara kerja</div>
          Dokumen kurikulum yang diupload di sini dipakai sebagai acuan utama generator <b>Modul Ajar/RPP</b> dan <b>Generator Soal</b>.
          Saat kurikulum berubah, upload dokumen terbaru di sini tanpa ubah kode.
          <div class="text-muted mt-1">Jika belum ada dokumen aktif, generator memakai acuan bawaan (CP BSKAP 046/2025 &amp; KMA 1503/KBC) dan memberi instruksi agar mengikuti regulasi resmi terbaru.</div>
        </div>
      </div>

      <div class="card">
        <div class="card-header"><h4>Upload Referensi Kurikulum</h4></div>
        <div class="card-body">
          <form method="post" enctype="multipart/form-data">
            <input type="hidden" name="aksi" value="tambah">
            <div class="row">
              <div class="col-md-6">
                <div class="form-group">
                  <label>Jenis Kurikulum</label>
                  <select name="kurikulum_key" class="form-control" required>
                    <?php foreach ($kurikulum_options as $k => $v): ?>
                      <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($v) ?></option>
                    <?php endforeach; ?>
                  </select>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label>Jenis Referensi</label>
                  <select name="jenis_dokumen" class="form-control">
                    <option value="cp">CP / Capaian Pembelajaran</option>
                    <option value="kma">KMA / Kurikulum Madrasah</option>
                    <option value="kbc">Panduan KBC</option>
                    <option value="buku">Buku Teks / ATP</option>
                    <option value="umum">Umum</option>
                  </select>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label>Nama Dokumen</label>
                  <input type="text" name="nama_dokumen" class="form-control" placeholder="Contoh: CP BSKAP 046/H/KR/2025 Fase C" required>
                </div>
              </div>
              <div class="col-md-6">
                <div class="form-group">
                  <label>URL Sumber Resmi (opsional)</label>
                  <input type="url" name="sumber_url" class="form-control" placeholder="https://...">
                </div>
              </div>
              <div class="col-md-12">
                <div class="form-group">
                  <label>File Dokumen (PDF/DOCX/TXT/MD, maks 15MB)</label>
                  <input type="file" name="dokumen" class="form-control" accept=".pdf,.docx,.txt,.md">
                  <small class="form-text text-muted">Teks akan diekstrak otomatis sebagai acuan generator.</small>
                </div>
              </div>
              <div class="col-md-12">
                <div class="form-group mb-2">
                  <label>Ringkasan / Poin Penting (opsional, disarankan)</label>
                  <textarea name="isi_ringkas_manual" class="form-control" rows="4" placeholder="Tempel poin penting: ruang lingkup, daftar bab/CP, aturan asesmen, dll."></textarea>
                </div>
              </div>
            </div>
            <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Referensi</button>
          </form>
        </div>
      </div>

      <div class="card">
        <div class="card-header">
          <h4>Daftar Referensi Kurikulum</h4>
        </div>
        <div class="card-body">
          <div class="table-responsive">
            <table class="table table-striped table-hover table-md" style="table-layout:fixed; width:100%;">
              <thead>
                <tr>
                  <th class="text-center" style="width:70px;">No</th>
                  <th style="width:18%;">Kurikulum</th>
                  <th style="width:30%;">Dokumen</th>
                  <th style="width:20%;">Sumber</th>
                  <th class="text-center" style="width:90px;">Status</th>
                  <th class="text-center" style="width:190px;">Aksi</th>
                </tr>
              </thead>
              <tbody>
                    <?php if (empty($rows)): ?>
                      <tr>
                        <td colspan="6" class="text-center text-muted py-4">Belum ada referensi. Generator akan memakai acuan bawaan.</td>
                      </tr>
                    <?php else: $no = 1; foreach ($rows as $r): ?>
                      <tr>
                        <td class="text-center"><?= $no++ ?></td>
                        <td><?= htmlspecialchars($kurikulum_options[$r['kurikulum_key']] ?? $r['kurikulum_key']) ?></td>
                        <td style="word-break:break-word;">
                          <div class="font-weight-600"><?= htmlspecialchars($r['nama_dokumen']) ?></div>
                          <div class="text-muted small"><?= htmlspecialchars($r['jenis_dokumen']) ?><?= !empty($r['file_path']) ? ' · ' . htmlspecialchars(basename((string)$r['file_path'])) : '' ?></div>
                        </td>
                        <td style="word-break:break-word;">
                          <?php if (!empty($r['sumber_url'])): ?>
                            <a href="<?= htmlspecialchars($r['sumber_url']) ?>" target="_blank" rel="noopener" title="<?= htmlspecialchars((string)$r['sumber_url']) ?>">Buka link sumber</a>
                          <?php elseif (!empty($r['file_path'])): ?>
                            <span class="text-muted small" title="<?= htmlspecialchars(basename((string)$r['file_path'])) ?>">File: <?= htmlspecialchars(basename((string)$r['file_path'])) ?></span>
                          <?php else: ?>
                            <span class="text-muted small">Ringkasan manual</span>
                          <?php endif; ?>
                          <?php if (!empty($r['isi_ringkas'])): ?>
                            <div class="small text-success mt-1"><i class="fas fa-check-circle mr-1"></i>Teks acuan: <?= number_format(mb_strlen((string)$r['isi_ringkas']), 0, ',', '.') ?> karakter</div>
                          <?php else: ?>
                            <div class="small text-warning mt-1"><i class="fas fa-exclamation-circle mr-1"></i>Belum ada teks acuan</div>
                          <?php endif; ?>
                          <div class="small text-muted mt-1">Update: <?= htmlspecialchars(date('d/m/Y H:i', strtotime((string)($r['updated_at'] ?? $r['created_at'] ?? 'now')))) ?></div>
                        </td>
                        <td class="text-center">
                          <?php if ((int)$r['is_active'] === 1): ?>
                            <span class="badge badge-success">Aktif</span>
                          <?php else: ?>
                            <span class="badge badge-secondary">Nonaktif</span>
                          <?php endif; ?>
                        </td>
                        <td class="text-center" style="white-space:nowrap;">
                          <button type="button" class="btn btn-sm btn-info btn-edit-kurikulum"
                            data-id="<?= (int)$r['id'] ?>"
                            data-key="<?= htmlspecialchars((string)$r['kurikulum_key'], ENT_QUOTES) ?>"
                            data-nama="<?= htmlspecialchars((string)$r['nama_dokumen'], ENT_QUOTES) ?>"
                            data-jenis="<?= htmlspecialchars((string)$r['jenis_dokumen'], ENT_QUOTES) ?>"
                            data-url="<?= htmlspecialchars((string)($r['sumber_url'] ?? ''), ENT_QUOTES) ?>"
                            data-chars="<?= (int)mb_strlen((string)($r['isi_ringkas'] ?? '')) ?>"
                            data-file="<?= htmlspecialchars(!empty($r['file_path']) ? basename((string)$r['file_path']) : '', ENT_QUOTES) ?>"
                            title="Edit"><i class="fas fa-edit"></i></button>
                          <?php if (!empty($r['file_path'])): ?>
                          <form method="post" class="d-inline-block mb-0 form-ekstrak-kurikulum">
                            <input type="hidden" name="aksi" value="ekstrak_ulang">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="btn btn-sm btn-primary" type="submit" title="Ekstrak ulang teks dari file"><i class="fas fa-sync-alt"></i></button>
                          </form>
                          <?php endif; ?>
                          <form method="post" class="d-inline-block mb-0">
                            <input type="hidden" name="aksi" value="toggle">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <input type="hidden" name="val" value="<?= (int)$r['is_active'] === 1 ? 0 : 1 ?>">
                            <button class="btn btn-sm btn-<?= (int)$r['is_active'] === 1 ? 'warning' : 'success' ?>" type="submit" title="<?= (int)$r['is_active'] === 1 ? 'Nonaktifkan' : 'Aktifkan' ?>">
                              <i class="fas fa-<?= (int)$r['is_active'] === 1 ? 'toggle-off' : 'toggle-on' ?>"></i>
                            </button>
                          </form>
                          <form method="post" class="d-inline-block mb-0 form-hapus-kurikulum">
                            <input type="hidden" name="aksi" value="hapus">
                            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
                            <button class="btn btn-sm btn-danger" type="submit" title="Hapus"><i class="fas fa-trash"></i></button>
                          </form>
                        </td>
                      </tr>
                    <?php endforeach; endif; ?>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
    </div>
  </section>
</div>

<div class="modal fade" id="modalEditKurikulum" tabindex="-1" role="dialog" aria-hidden="true">
  <div class="modal-dialog modal-lg" role="document">
    <div class="modal-content">
      <form method="post" enctype="multipart/form-data">
        <input type="hidden" name="aksi" value="edit">
        <input type="hidden" name="id" id="editKurId">
        <div class="modal-header">
          <h5 class="modal-title">Edit Referensi Kurikulum</h5>
          <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
        </div>
        <div class="modal-body">
          <div class="row">
            <div class="col-md-6">
              <div class="form-group">
                <label>Jenis Kurikulum</label>
                <select name="kurikulum_key" id="editKurKey" class="form-control" required>
                  <?php foreach ($kurikulum_options as $k => $v): ?>
                    <option value="<?= htmlspecialchars($k) ?>"><?= htmlspecialchars($v) ?></option>
                  <?php endforeach; ?>
                </select>
              </div>
            </div>
            <div class="col-md-6">
              <div class="form-group">
                <label>Jenis Referensi</label>
                <select name="jenis_dokumen" id="editKurJenis" class="form-control">
                  <option value="cp">CP / Capaian Pembelajaran</option>
                  <option value="kma">KMA / Kurikulum Madrasah</option>
                  <option value="kbc">Panduan KBC</option>
                  <option value="buku">Buku Teks / ATP</option>
                  <option value="umum">Umum</option>
                </select>
              </div>
            </div>
            <div class="col-md-6">
              <div class="form-group">
                <label>Nama Dokumen</label>
                <input type="text" name="nama_dokumen" id="editKurNama" class="form-control" required>
              </div>
            </div>
            <div class="col-md-6">
              <div class="form-group">
                <label>URL Sumber Resmi (opsional)</label>
                <input type="url" name="sumber_url" id="editKurUrl" class="form-control" placeholder="https://...">
              </div>
            </div>
            <div class="col-md-12">
              <div class="form-group">
                <label>Ganti File Dokumen (opsional)</label>
                <input type="file" name="dokumen" class="form-control" accept=".pdf,.docx,.txt,.md">
                <small class="form-text text-muted">Kosongkan jika tidak ingin mengganti file. Jika diganti, teks acuan diekstrak ulang.</small>
              </div>
            </div>
            <div class="col-md-12">
              <div class="alert alert-light border py-2 px-3 mb-3" id="editKurInfo"></div>
              <div class="form-group mb-0">
                <label>Ganti Teks Acuan Manual (opsional)</label>
                <textarea name="isi_ringkas_manual" id="editKurRingkas" class="form-control" rows="6" placeholder="Kosongkan untuk mempertahankan teks hasil ekstraksi file..."></textarea>
                <small class="form-text text-muted">Hanya diisi jika ingin mengganti teks acuan. Jika dikosongkan, teks hasil ekstraksi file tetap dipakai. Untuk membaca ulang file, gunakan tombol <i class="fas fa-sync-alt"></i> di kolom Aksi.</small>
              </div>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
          <button type="submit" class="btn btn-primary"><i class="fas fa-save mr-1"></i>Simpan Perubahan</button>
        </div>
      </form>
    </div>
  </div>
</div>
<?php require_once '../templates/footer.php'; ?>
