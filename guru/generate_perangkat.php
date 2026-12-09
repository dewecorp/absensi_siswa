<?php
require_once '../config/database.php';
require_once '../config/functions.php';
require_once '../config/learning_schema.php';
require_once '../config/kurikulum_helper.php';
require_once '../config/ai_helper.php';

ensure_learning_schema($pdo);
ai_helper_schema($pdo);

if (!isAuthorized(['guru', 'wali', 'admin', 'kepala_madrasah'])) {
    redirect('../login.php');
}

$guru_id = getCurrentGuruId($pdo);
if ($guru_id <= 0 && isset($_SESSION['user_id'])) {
    $guru_id = (int)$_SESSION['user_id'];
}

$session_q = isset($_GET['session_type']) ? '?session_type=' . urlencode((string)$_GET['session_type']) : '';

// Master lists: mapel + kelas sesuai guru login (fallback semua bila belum ada jadwal)
$mapel_list = function_exists('getGuruTaughtMapels') ? getGuruTaughtMapels($pdo, $guru_id) : getFilteredSubjects($pdo);
$kelas_list = function_exists('getGuruTaughtClasses') ? getGuruTaughtClasses($pdo, $guru_id) : $pdo->query("SELECT id_kelas, nama_kelas FROM tb_kelas ORDER BY nama_kelas ASC")->fetchAll(PDO::FETCH_ASSOC);
$jenis_options = [
    'CP/TP',
    'ATP',
    'Modul Ajar',
    'RPP',
    'Silabus',
    'Program Tahunan (Prota)',
    'Program Semester (Promes)',
    'Kriteria Ketercapaian (KKTP)',
    'LKPD (Lembar Kerja Peserta Didik)',
    'PPT (Slide Show) Materi Pembelajaran',
    'Materi Kokurikuler',
    'Lainnya'
];
$kurikulum_options = kurikulum_ref_cp_options($pdo);
$school_profile = getSchoolProfile($pdo);
$tahun_default = $school_profile['tahun_ajaran'] ?? date('Y') . '/' . (date('Y') + 1);

$page_title = 'Generate Perangkat';
$ai_cfg = ai_guru_config($pdo, $guru_id);

$js_page = [<<<'JS'
var aiLastDoc = null;

function isPerangkatMakro(jenis) {
    jenis = (jenis || '').toLowerCase().trim();
    return jenis.indexOf('cp') !== -1 ||
           jenis.indexOf('atp') !== -1 ||
           jenis.indexOf('prota') !== -1 ||
           jenis.indexOf('promes') !== -1 ||
           jenis.indexOf('program tahunan') !== -1 ||
           jenis.indexOf('program semester') !== -1;
}

function isPerangkatModulRpp(jenis) {
    jenis = (jenis || '').toLowerCase().trim();
    return jenis.indexOf('modul') !== -1 || jenis.indexOf('rpp') !== -1;
}

function updatePerangkatFormFields() {
    var jenis = $('#ai_jenis').val() || '';
    var isMakro = isPerangkatMakro(jenis);
    var isModulRpp = isPerangkatModulRpp(jenis);

    if (isMakro) {
        $('#wrapper_ai_topik, #wrapper_ai_sub_topik, #wrapper_ai_file, #wrapper_ai_materi').hide();
        $('#ai_topik').prop('required', false);
        $('#wrapper_ai_instruksi_tambahan').removeClass('col-md-6').addClass('col-md-12');
    } else if (isModulRpp) {
        $('#wrapper_ai_topik, #wrapper_ai_sub_topik, #wrapper_ai_file, #wrapper_ai_materi').show();
        $('#wrapper_ai_topik label').html('Bab / Topik Tertentu <span class="text-muted">(opsional — kosongkan untuk buat semua bab)</span>');
        $('#ai_topik').prop('required', false).attr('placeholder', 'Contoh: Bab 1 (kosongkan untuk buat SEMUA bab semester ini)');
        $('#wrapper_ai_instruksi_tambahan').removeClass('col-md-12').addClass('col-md-6');
    } else {
        $('#wrapper_ai_topik, #wrapper_ai_sub_topik, #wrapper_ai_file, #wrapper_ai_materi').show();
        $('#wrapper_ai_topik label').html('Topik / Materi Pokok <span class="text-danger">*</span>');
        $('#ai_topik').prop('required', true).attr('placeholder', 'Contoh: Sistem Pencernaan Manusia');
        $('#wrapper_ai_instruksi_tambahan').removeClass('col-md-12').addClass('col-md-6');
    }
}

$(document).ready(function() {
    $('#ai_jenis').on('change', updatePerangkatFormFields);
    updatePerangkatFormFields();
});

$('#formGeneratePerangkat').on('submit', function(e) {
    e.preventDefault();
    var formEl = this;
    var jenis = $('#ai_jenis').val() || '';
    var isMakro = isPerangkatMakro(jenis);
    var isModulRpp = isPerangkatModulRpp(jenis);
    if (!isMakro && !isModulRpp && ($('#ai_topik').val() || '').trim() === '') {
        Swal.fire({ icon: 'warning', title: 'Topik kosong', text: 'Topik / materi pokok wajib diisi.' });
        return;
    }
    var mapelText = $('#ai_mapel option:selected').text() || '';
    if (mapelText.indexOf('--') !== -1) mapelText = '';
    var kelasText = $('#ai_kelas option:selected').text() || '';
    if (kelasText.indexOf('--') !== -1) kelasText = '';
    $('#btnProsesAI').prop('disabled', true);
    if (typeof aiShowOverlay === 'function') {
        aiShowOverlay({
            jenis: jenis,
            mapel: mapelText.trim(),
            kelas: kelasText.trim(),
            topik: ($('#ai_topik').val() || '').trim()
        });
    }
    $('#aiHasilWrap').hide();

    function finishAlways() {
        $('#btnProsesAI').prop('disabled', false);
        if (typeof aiHideOverlay === 'function') aiHideOverlay();
    }

    function failMsg(xhr) {
        var msg = 'Gagal generate perangkat.';
        try {
            var r = JSON.parse(xhr.responseText);
            if (r && r.msg) msg = r.msg;
        } catch (e) {
            var txt = (xhr.responseText || '').replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
            msg = 'HTTP ' + ((xhr && xhr.status) ? xhr.status : 0) + (txt ? ': ' + txt.substring(0, 240) : '');
        }
        Swal.fire({ icon: 'error', title: 'Gagal', text: msg });
    }

    function postFd(fd) {
        return $.ajax({
            url: 'ajax_generate_perangkat.php',
            type: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json',
            timeout: 0
        });
    }

    function setOverlay(msg) {
        if ($('#aiOverlayMsg').length) { $('#aiOverlayMsg').stop(true, true).text(msg); }
    }

    function postNormal() {
        var fd = new FormData(formEl);
        fd.append('aksi', 'generate');
        postFd(fd).done(function(res) { aiRenderPerangkatResult(res); finishAlways(); })
            .fail(function(xhr) { failMsg(xhr); finishAlways(); });
    }

    function placeholderDoc(plan, c) {
        return (plan.jenis || 'Perangkat') + ' BAB ' + (c.no || '') + ': ' + (c.judul || '') + "\n"
            + '(Bagian bab ini gagal dibuat otomatis. Silakan generate ulang khusus bab ini.)';
    }

    function runSequential(plan) {
        var chapters = plan.chapters || [];
        if (!chapters.length) { postNormal(); return; }
        var docs = [];
        var tps = [];
        var okCount = 0;
        var idx = 0;
        function next() {
            if (idx >= chapters.length) { assemble(plan, docs, tps, okCount); return; }
            var c = chapters[idx];
            setOverlay('Menulis Bab ' + (c.no || (idx + 1)) + ' dari ' + chapters.length + ': ' + (c.judul || '') + ' ...');
            var fdB = new FormData(formEl);
            try { fdB.delete('materi_file'); } catch (e) {}
            if (plan.materi_text) { fdB.set('materi', plan.materi_text); }
            if (!fdB.has('aksi')) { fdB.append('aksi', 'generate'); }
            fdB.append('stage', 'bab');
            fdB.append('bab_no', c.no || (idx + 1));
            fdB.append('bab_judul', c.judul || '');
            fdB.append('bab_cp', c.cp || '');
            fdB.append('bab_jp', c.jp || 12);
            fdB.append('bab_pertemuan', c.pertemuan || 4);
            postFd(fdB).done(function(r) {
                if (r && r.ok && r.doc) {
                    docs.push(r.doc);
                    okCount++;
                    if (r.tp) tps.push('Bab ' + (c.no || (idx + 1)) + ': ' + r.tp);
                } else {
                    docs.push(placeholderDoc(plan, c));
                }
                idx++;
                next();
            }).fail(function() {
                docs.push(placeholderDoc(plan, c));
                idx++;
                next();
            });
        }
        next();
    }

    function assemble(plan, docs, tps, okCount) {
        if (!okCount) {
            Swal.fire({ icon: 'error', title: 'Gagal', text: 'Semua bab gagal dibuat. Periksa koneksi/kuota API lalu coba lagi.' });
            finishAlways();
            return;
        }
        var jn = (plan.jenis || '').toLowerCase();
        var isLkpd = jn.indexOf('lkpd') !== -1 || jn.indexOf('lembar kerja') !== -1;
        var isi = (plan.header || '') + "\n\n" + docs.join("\n\n") + (!isLkpd && plan.signature ? "\n\n" + plan.signature : '');
        var res = {
            ok: true,
            jenis_perangkat: plan.jenis,
            dokumen: {
                judul: plan.judul || '',
                cp: (plan.cp_text_global && plan.cp_text_global !== '') ? plan.cp_text_global : (plan.cp_list || []).join("\n"),
                tp: tps.join("\n"),
                materi: (plan.materi_list || []).join("\n"),
                tujuan_pembelajaran: 'Tujuan pembelajaran dirinci per bab dan per pertemuan (lihat isi dokumen).',
                indikator: 'Indikator ketercapaian dirinci per bab (lihat isi dokumen).',
                deskripsi: (plan.jenis || 'Perangkat') + ' ' + (plan.mapel || '') + ' ' + (plan.kelas || '') + ' ' + (plan.scope_label || '') + ' memuat seluruh ' + docs.length + ' bab secara lengkap.',
                isi_dokumen: isi
            },
            catatan: plan.catatan || ''
        };
        aiRenderPerangkatResult(res);
        finishAlways();
    }

    // Tahap 1: minta rencana bab. Bila jenis ini tidak mendukung mode bertahap,
    // otomatis kembali ke mode normal (satu permintaan).
    var planFd = new FormData(formEl);
    planFd.append('aksi', 'generate');
    planFd.append('stage', 'plan');
    postFd(planFd).done(function(planRes) {
        if (planRes && planRes.ok && planRes.plan) {
            runSequential(planRes.plan);
        } else {
            postNormal();
        }
    }).fail(function() {
        postNormal();
    });
});

function aiRenderPerangkatResult(res) {
    if (!res || !res.ok) {
        Swal.fire({ icon: 'error', title: 'Gagal', text: (res && res.msg) ? res.msg : 'Gagal generate perangkat.' });
        return;
    }
    aiLastDoc = res.dokumen || {};
    $('#aiJudulHasil').text((res.jenis_perangkat || 'Perangkat') + ' - ' + (aiLastDoc.judul || ''));
    var fields = [
        ['CP', aiLastDoc.cp], ['TP', aiLastDoc.tp], ['Materi', aiLastDoc.materi],
        ['Tujuan Pembelajaran', aiLastDoc.tujuan_pembelajaran], ['Indikator', aiLastDoc.indikator],
        ['Deskripsi', aiLastDoc.deskripsi]
    ];
    var html = '';
    var meta = [];
    if (res.provider) meta.push('Provider: ' + $('<div>').text(res.provider).html());
    if (res.model) meta.push('Model: ' + $('<div>').text(res.model).html());
    meta.push('Acuan CP: BSKAP 046/H/KR/2025');
    html += '<div class="alert alert-warning py-2 px-3 mb-2" style="font-size:12.5px;">'
        + '<div><i class="fas fa-info-circle mr-1"></i><strong>Catatan akurasi:</strong> ' + $('<div>').text(res.catatan || 'Pemetaan bab/semester adalah usulan ATP berdasarkan CP BSKAP 046/2025 dan buku teks resmi; guru wajib mencocokkan dengan buku yang dipakai di madrasah.').html() + '</div>'
        + '<div class="mt-1 text-muted">' + meta.join(' &bull; ') + '</div>'
        + '<div class="mt-1 text-muted">Agar hasil konsisten, isi <b>Bab/Topik</b> atau tempel <b>ringkasan materi</b> di kolom Materi Detail (atau upload ringkasan .pdf/.docx/.txt). Materi tersebut dibaca sebagai acuan; jangan unggah ebook penuh.</div>'
        + '</div>';
    fields.forEach(function(f) {
        if (f[1] && (f[1] + '').trim() !== '') {
            html += '<h6 class="font-weight-bold mt-3 mb-1 text-primary">' + $('<div>').text(f[0]).html() + '</h6>'
                + '<div class="border rounded p-2 bg-light mb-2" style="white-space:pre-wrap;font-size:13.5px;line-height:1.6;">' + $('<div>').text(f[1]).html() + '</div>';
        }
    });

    // Format Isi Dokumen (tabel pipe ditampilkan sebagai tabel Bootstrap utuh)
    function formatIsiDokumenPreview(raw) {
        if (!raw) return '<div class="text-muted">(kosong)</div>';
        var lines = (raw + '').split(/\r\n|\r|\n/);
        var out = [];
        var tbl = [];

        function flushTbl() {
            if (!tbl.length) return;
            var t = '<div class="table-responsive my-3"><table class="table table-bordered table-sm table-striped text-dark" style="font-size:12.5px;">';
            var first = true;
            tbl.forEach(function(r) {
                var cols = r.split('|').map(function(c) { return c.trim(); });
                if (cols.length && cols[0] === '') cols.shift();
                if (cols.length && cols[cols.length - 1] === '') cols.pop();
                if (!cols.length) return;
                var isSep = cols.every(function(c) { return /^:?-+:?$/.test(c); });
                if (isSep) return;

                var tag = first ? 'th' : 'td';
                var bg = first ? ' class="thead-light"' : '';
                t += '<tr' + bg + '>';
                cols.forEach(function(c) {
                    t += '<' + tag + ' style="padding:6px 8px;vertical-align:middle;">' + $('<div>').text(c).html() + '</' + tag + '>';
                });
                t += '</tr>';
                first = false;
            });
            t += '</table></div>';
            out.push(t);
            tbl = [];
        }

        lines.forEach(function(ln) {
            var tr = ln.trim();
            if (tr.indexOf('|') !== -1 && !/^[A-Z]\./.test(tr)) {
                tbl.push(tr);
            } else {
                flushTbl();
                if (tr === '') {
                    out.push('<div style="height:6px;"></div>');
                } else if (/^\[GAMBAR:\s*(.*?)\]$/i.test(tr)) {
                    var gm = /^\[GAMBAR:\s*(.*?)\]$/i.exec(tr);
                    var gDesc = gm ? gm[1] : '';
                    var imgId = 'aiImg_' + Math.random().toString(36).substr(2, 9);
                    out.push('<div class="my-3 text-center p-2 bg-white rounded border" style="max-width:650px;margin-left:auto;margin-right:auto;box-shadow:0 2px 6px rgba(0,0,0,0.08);">'
                        + '<img id="' + imgId + '" src="" alt="' + $('<div>').text(gDesc).html() + '" style="max-width:100%;height:auto;max-height:360px;border-radius:4px;display:none;">'
                        + '<div id="' + imgId + '_loading" class="text-muted small py-3"><i class="fas fa-spinner fa-spin mr-1"></i> Memuat gambar edukasi otentik...</div>'
                        + '<div class="mt-2 text-muted small font-italic"><i class="fas fa-image mr-1"></i>Gambar: ' + $('<div>').text(gDesc).html() + '</div>'
                        + '</div>');
                    setTimeout((function(id, desc) {
                        return function() {
                            $.getJSON('ajax_generate_perangkat.php', { aksi: 'resolve_image', desc: desc }, function(res) {
                                $('#' + id + '_loading').hide();
                                if (res && res.ok && res.url) {
                                    $('#' + id).attr('src', res.url).show();
                                }
                            });
                        };
                    })(imgId, gDesc), 100);
                } else if (/^[A-Z]\.\s+/.test(tr)) {
                    out.push('<h6 class="font-weight-bold mt-3 mb-1 text-primary border-bottom pb-1">' + $('<div>').text(tr).html() + '</h6>');
                } else if (/^\d+\.\s+/.test(tr)) {
                    out.push('<div class="font-weight-bold mt-2 mb-1 text-dark">' + $('<div>').text(tr).html() + '</div>');
                } else {
                    out.push('<p class="mb-1 text-dark" style="line-height:1.6;font-size:13.5px;">' + $('<div>').text(tr).html() + '</p>');
                }
            }
        });
        flushTbl();
        return out.join('');
    }

    html += '<h6 class="font-weight-bold mt-4 mb-2 text-dark border-top pt-3"><i class="fas fa-file-alt mr-1 text-warning"></i> Isi Dokumen Lengkap</h6>'
        + '<div class="border rounded p-3 bg-white" style="max-height:600px;overflow:auto;">' + formatIsiDokumenPreview(aiLastDoc.isi_dokumen) + '</div>';
    $('#aiHasil').html(html);
    $('#aiHasilWrap').show();
    Swal.fire({ icon: 'success', title: 'Selesai', text: 'Dokumen ' + (res.jenis_perangkat || '') + ' berhasil dibuat.', timer: 1800, showConfirmButton: false });
}
$(document).on('click', '#btnSimpanAI', function() {
    if (!aiLastDoc || !aiLastDoc.judul) { Swal.fire({ icon: 'warning', title: 'Kosong', text: 'Belum ada hasil untuk disimpan.' }); return; }
    var payload = {
        aksi: 'simpan',
        jenis_perangkat: $('#ai_jenis').val(),
        judul: aiLastDoc.judul,
        id_mapel: $('#ai_mapel').val(),
        id_kelas: $('#ai_kelas').val(),
        semester: $('#ai_semester').val(),
        tahun_ajaran: $('#ai_tahun').val(),
        topik: $('#ai_topik').val(),
        materi: $('#ai_materi').val(),
        status: $('#ai_status').val(),
        dokumen: aiLastDoc
    };
    $.ajax({
        url: 'ajax_generate_perangkat.php',
        type: 'POST',
        data: JSON.stringify(payload),
        contentType: 'application/json',
        dataType: 'json'
    }).done(function(res) {
        if (res && res.ok) {
            Swal.fire({ icon: 'success', title: 'Tersimpan', text: 'Dokumen masuk Perangkat Pembelajaran.' }).then(function() {
                var q = new URLSearchParams(window.location.search).get('session_type');
                window.location.href = 'perangkat_pembelajaran.php' + (q ? '?session_type=' + encodeURIComponent(q) : '');
            });
        } else {
            Swal.fire({ icon: 'error', title: 'Gagal', text: (res && res.msg) ? res.msg : 'Gagal menyimpan.' });
        }
    }).fail(function() {
        Swal.fire({ icon: 'error', title: 'Gagal', text: 'Gagal menyimpan ke server.' });
    });
});
function aiUnduhPerangkat(format) {
    if (!aiLastDoc || !aiLastDoc.judul) { Swal.fire({ icon: 'warning', title: 'Kosong', text: 'Belum ada hasil untuk diunduh.' }); return; }
    var btnId = format === 'xlsx' ? '#btnUnduhXlsx' : (format === 'docx' ? '#btnUnduhDocx' : '#btnUnduhPdf');
    var $btn = $(btnId);
    var oldHtml = $btn.html();
    $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i>');

    var payload = {
        aksi: 'unduh',
        format: format,
        jenis_perangkat: $('#ai_jenis').val(),
        mapel: $('#ai_mapel option:selected').text(),
        kelas: $('#ai_kelas option:selected').text(),
        semester: $('#ai_semester').val(),
        tahun_ajaran: $('#ai_tahun').val(),
        topik: $('#ai_topik').val(),
        dokumen: aiLastDoc
    };
    fetch('ajax_generate_perangkat.php?aksi=unduh&format=' + encodeURIComponent(format), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    })
    .then(function(r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        var disp = r.headers.get('Content-Disposition') || '';
        var fname = '';
        var m = /filename="?([^";]+)"?/i.exec(disp);
        if (m) { fname = m[1].trim(); }
        if (!fname) { fname = format === 'xlsx' ? 'perangkat.xlsx' : (format === 'docx' ? 'perangkat.docx' : 'perangkat.pdf'); }
        return r.blob().then(function(b) { return { blob: b, fname: fname }; });
    })
    .then(function(o) {
        var a = document.createElement('a');
        a.style.display = 'none';
        a.href = URL.createObjectURL(o.blob);
        a.download = o.fname;
        document.body.appendChild(a);
        a.click();
        setTimeout(function() {
            URL.revokeObjectURL(a.href);
            a.remove();
        }, 500);
    })
    .catch(function(err) {
        Swal.fire({ icon: 'error', title: 'Gagal', text: 'Gagal mengunduh file: ' + err.message });
    })
    .finally(function() {
        $btn.prop('disabled', false).html(oldHtml);
    });
}
$(document).on('click', '#btnUnduhPdf', function() { aiUnduhPerangkat('pdf'); });
$(document).on('click', '#btnUnduhXlsx', function() { aiUnduhPerangkat('xlsx'); });
$(document).on('click', '#btnUnduhDocx', function() { aiUnduhPerangkat('docx'); });
JS
];

include '../templates/header.php';
include '../templates/sidebar.php';
?>

<div class="main-content">
    <section class="section">
        <div class="section-header">
            <h1>Generate Perangkat</h1>
            <?php echo render_breadcrumb(); ?>
        </div>

        <div class="section-body">
            <div class="card mb-3">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h4><i class="fas fa-sliders-h mr-2"></i>Pengaturan Generate</h4>
                    <div>
                        <a href="perangkat_pembelajaran.php<?= $session_q ?>" class="btn btn-secondary btn-sm mr-2"><i class="fas fa-arrow-left mr-1"></i> Kembali ke Perangkat</a>
                        <?php if (!empty($ai_cfg['gemini_email'])): ?>
                            <span class="badge badge-success" title="Akun resmi Kemenag Gemini Pro"><i class="fas fa-check-circle mr-1"></i>Gemini Pro: <?= htmlspecialchars($ai_cfg['gemini_email']) ?></span>
                        <?php elseif (!empty($ai_cfg['gemini_key'])): ?>
                            <span class="badge badge-info"><i class="fas fa-robot mr-1"></i>Gemini</span>
                        <?php elseif (!empty($ai_cfg['openai_key'])): ?>
                            <span class="badge badge-info"><i class="fas fa-robot mr-1"></i>ChatGPT</span>
                        <?php else: ?>
                            <a href="profil.php" class="badge badge-warning text-dark"><i class="fas fa-exclamation-triangle mr-1"></i>Atur Konektor (Email Kemenag) &raquo;</a>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="card-body">
                    <form id="formGeneratePerangkat" enctype="multipart/form-data">
                        <div class="row">
                            <div class="col-md-4 form-group">
                                <label class="font-weight-bold">Jenis Perangkat <span class="text-danger">*</span></label>
                                <select name="jenis_perangkat" id="ai_jenis" class="form-control">
                                    <?php foreach ($jenis_options as $j): ?>
                                        <option value="<?= htmlspecialchars($j) ?>" <?= $j === 'Modul Ajar' ? 'selected' : '' ?>><?= htmlspecialchars($j) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Kurikulum</label>
                                <select name="kurikulum" id="ai_kurikulum" class="form-control">
                                    <?php foreach ($kurikulum_options as $val => $label): ?>
                                        <option value="<?= $val ?>"><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Semester</label>
                                <select name="semester" id="ai_semester" class="form-control">
                                    <option value="">-- Semua --</option>
                                    <option value="Semester 1">Semester 1 (Ganjil)</option>
                                    <option value="Semester 2">Semester 2 (Genap)</option>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Status Simpan</label>
                                <select id="ai_status" class="form-control">
                                    <option value="Aktif">Aktif</option>
                                    <option value="Draft">Draft</option>
                                    <option value="Arsip">Arsip</option>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Mata Pelajaran</label>
                                <select name="id_mapel" id="ai_mapel" class="form-control">
                                    <option value="">-- Pilih Mapel --</option>
                                    <?php foreach ($mapel_list as $m): ?>
                                        <option value="<?= (int)($m['id_mapel'] ?? 0) ?>"><?= htmlspecialchars($m['nama_mapel'] ?? '-') ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Kelas</label>
                                <select name="id_kelas" id="ai_kelas" class="form-control">
                                    <option value="">-- Pilih Kelas --</option>
                                    <?php foreach ($kelas_list as $k): ?>
                                        <option value="<?= (int)$k['id_kelas'] ?>"><?= htmlspecialchars($k['nama_kelas']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Tahun Ajaran</label>
                                <input type="text" name="tahun_ajaran" id="ai_tahun" class="form-control" value="<?= htmlspecialchars($tahun_default) ?>" placeholder="Contoh: 2025/2026">
                            </div>
                            <div class="col-md-4 form-group" id="wrapper_ai_topik">
                                <label>Topik / Materi Pokok <span class="text-danger">*</span></label>
                                <input type="text" name="topik" id="ai_topik" class="form-control" required placeholder="Contoh: Sistem Pencernaan Manusia">
                            </div>
                            <div class="col-md-4 form-group" id="wrapper_ai_sub_topik">
                                <label>Sub Topik <span class="text-muted">(opsional)</span></label>
                                <input type="text" name="sub_topik" id="ai_sub_topik" class="form-control" placeholder="Contoh: Organ pencernaan">
                            </div>
                            <div class="col-md-4 form-group" id="wrapper_ai_file">
                                <label>Upload Ringkasan Materi <span class="text-muted">(opsional, .pdf/.docx/.txt, maks 20MB)</span></label>
                                <input type="file" name="materi_file" id="ai_file" class="form-control-file" accept=".pdf,.docx,.txt">
                                <small class="text-danger d-block mt-1"><i class="fas fa-exclamation-triangle mr-1"></i>Unggah <b>ringkasan/bab</b>, BUKAN ebook penuh. Ebook besar membuat proses lambat/gagal. Materi ini WAJIB dibaca sebagai acuan.</small>
                            </div>
                            <div class="col-md-6 form-group" id="wrapper_ai_materi">
                                <label class="font-weight-bold">Materi Detail <span class="text-muted small font-weight-normal">(opsional — ketik manual / tempel ringkasan materi)</span></label>
                                <textarea name="materi" id="ai_materi" class="form-control" rows="10" style="min-height: 220px;" placeholder="Contoh Format Baku:
Bab 1 Nama Judul Bab
- Submateri atau ringkasan singkat topik 1
- Submateri atau ringkasan singkat topik 2

Bab 2 Nama Judul Bab
- Ringkasan topik 1
- Ringkasan topik 2"></textarea>
                                <small class="text-muted d-block mt-1"><i class="fas fa-book-open mr-1"></i><b>Aturan Input:</b> Gunakan awalan <b>"Bab X [Judul]"</b> per bab. Jangan menempel ebook penuh atau teks acak.</small>
                            </div>
                            <div class="col-md-6 form-group" id="wrapper_ai_instruksi_tambahan">
                                <label class="font-weight-bold">Instruksi Tambahan <span class="text-muted small font-weight-normal">(opsional — perintah khusus tambahan)</span></label>
                                <textarea name="instruksi_tambahan" id="ai_instruksi_tambahan" class="form-control" rows="10" style="min-height: 220px;" placeholder="Contoh: Tambahkan deskripsi gambar/ilustrasi pada bagian yang memerlukan gambar, sertakan studi kasus kontekstual, gunakan bahasa sederhana, dll."></textarea>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-success" id="btnProsesAI"><i class="fas fa-magic mr-1"></i> Generate Perangkat</button>
                    </form>
                </div>
            </div>

            <div class="card" id="aiHasilWrap" style="display:none;">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h4>Hasil: <span id="aiJudulHasil">Dokumen</span></h4>
                    <a href="perangkat_pembelajaran.php<?= $session_q ?>" class="btn btn-secondary btn-sm"><i class="fas fa-arrow-left mr-1"></i> Kembali ke Perangkat</a>
                </div>
                <div class="card-body">
                    <div id="aiHasil" class="border rounded p-3" style="max-height:560px;overflow:auto;"></div>
                    <div class="mt-3 d-flex flex-wrap" style="gap:8px;">
                        <button type="button" class="btn btn-primary" id="btnSimpanAI"><i class="fas fa-save mr-1"></i> Simpan ke Perangkat</button>
                        <button type="button" class="btn btn-outline-danger" id="btnUnduhPdf"><i class="fas fa-file-pdf mr-1"></i> Unduh PDF</button>
                        <button type="button" class="btn btn-outline-success" id="btnUnduhXlsx"><i class="fas fa-file-excel mr-1"></i> Unduh XLSX</button>
                        <button type="button" class="btn btn-outline-primary" id="btnUnduhDocx"><i class="fas fa-file-word mr-1"></i> Unduh DOCX</button>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<!-- AI Loading Overlay -->
<div id="aiLoadingOverlay" style="display:none;position:fixed;inset:0;z-index:9999;background:rgba(15,23,42,0.55);backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);align-items:center;justify-content:center;flex-direction:column;">
    <div style="background:#fff;border-radius:20px;padding:40px 48px;text-align:center;box-shadow:0 24px 64px rgba(0,0,0,0.18);max-width:360px;width:90%;">
        <div class="ai-orbit-wrap" style="margin:0 auto 24px;width:72px;height:72px;position:relative;">
            <div class="ai-orbit-ring"></div>
            <div class="ai-orbit-core">
                <i class="fas fa-magic" style="font-size:22px;color:#6366f1;"></i>
            </div>
        </div>
        <div style="font-size:17px;font-weight:700;color:#1e293b;margin-bottom:6px;">Sedang memproses</div>
        <div style="font-size:13px;color:#64748b;min-height:36px;line-height:1.5;" id="aiOverlayMsg">Menyusun perangkat pembelajaran...</div>
        <div class="ai-dots-wrap" style="margin-top:18px;">
            <span class="ai-dot"></span><span class="ai-dot"></span><span class="ai-dot"></span>
        </div>
    </div>
</div>
<style>
.ai-orbit-wrap{display:flex;align-items:center;justify-content:center;}
.ai-orbit-ring{position:absolute;inset:0;border-radius:50%;border:3px solid transparent;border-top-color:#6366f1;border-right-color:#a5b4fc;animation:aiSpin 1.1s linear infinite;}
.ai-orbit-core{width:48px;height:48px;border-radius:50%;background:linear-gradient(135deg,#ede9fe,#dbeafe);display:flex;align-items:center;justify-content:center;}
@keyframes aiSpin{to{transform:rotate(360deg);}}
.ai-dots-wrap{display:flex;gap:8px;justify-content:center;}
.ai-dot{width:9px;height:9px;border-radius:50%;background:#a5b4fc;animation:aiDotBounce 1.2s ease-in-out infinite;}
.ai-dot:nth-child(1){animation-delay:0s;}
.ai-dot:nth-child(2){animation-delay:.2s;}
.ai-dot:nth-child(3){animation-delay:.4s;}
@keyframes aiDotBounce{0%,80%,100%{transform:scale(.6);opacity:.5;}40%{transform:scale(1);opacity:1;}}
</style>
<script>
var _aiMsgTimer = null;

function getDynamicAiNarratives(param) {
    var jenis = '';
    var mapel = '';
    var kelas = '';
    var topik = '';

    if (typeof param === 'string') {
        jenis = param;
    } else if (param && typeof param === 'object') {
        jenis = param.jenis || '';
        mapel = param.mapel || '';
        kelas = param.kelas || '';
        topik = param.topik || '';
    }

    if (!jenis) {
        jenis = $('#ai_jenis').val() || 'Perangkat Pembelajaran';
    }
    if (!mapel) {
        var mText = $('#ai_mapel option:selected').text() || '';
        mapel = (mText.indexOf('--') === -1) ? mText.trim() : '';
    }
    if (!kelas) {
        var kText = $('#ai_kelas option:selected').text() || '';
        kelas = (kText.indexOf('--') === -1) ? kText.trim() : '';
    }
    if (!topik) {
        topik = ($('#ai_topik').val() || '').trim();
    }

    var suffix = (mapel ? ' ' + mapel : '') + (kelas ? ' ' + kelas : '');
    var jLower = jenis.toLowerCase();

    // 1. Program Tahunan (Prota)
    if (jLower.indexOf('prota') !== -1 || jLower.indexOf('program tahunan') !== -1) {
        return [
            'Menganalisis kalender akademik dan alokasi waktu tahun ajaran...',
            'Menghitung jumlah minggu efektif semester ganjil dan genap' + suffix + '...',
            'Memetakan lingkup materi capaian' + (mapel ? ' ' + mapel : '') + ' dalam 1 tahun ajaran...',
            'Mendistribusikan alokasi Jam Pelajaran (JP) per bab pembelajaran...',
            'Menyusun tabel matriks Program Tahunan (Prota)...',
            'Memfinalisasi dokumen Prota...',
            'Hampir selesai, menyempurnakan format tabel...'
        ];
    }

    // 2. Program Semester (Promes)
    if (jLower.indexOf('promes') !== -1 || jLower.indexOf('program semester') !== -1) {
        return [
            'Memeriksa kalender akademik dan pekan efektif semester...',
            'Menghitung distribusi jam pelajaran per minggu' + suffix + '...',
            'Memetakan jadwal materi pokok ke dalam pekan dan bulan efektif...',
            'Mengatur agenda asesmen sumatif dan jeda tengah semester...',
            'Menyusun tabel rincian Program Semester (Promes)...',
            'Memfinalisasi jadwal Promes...',
            'Hampir selesai, menyempurnakan format tabel...'
        ];
    }

    // 3. CP / TP
    if (jLower.indexOf('cp') !== -1) {
        return [
            'Menganalisis Capaian Pembelajaran (CP)' + suffix + '...',
            'Membedah fase dan elemen kompetensi dasar kurikulum...',
            'Merumuskan Tujuan Pembelajaran (TP) operasional per lingkup materi...',
            'Menyelaraskan kata kerja operasional Taksonomi Bloom...',
            'Menyusun kriteria dan indikator bukti ketercapaian...',
            'Memfinalisasi dokumen CP & TP...',
            'Hampir selesai, menyempurnakan dokumen...'
        ];
    }

    // 4. ATP
    if (jLower.indexOf('atp') !== -1) {
        return [
            'Menelaah alur capaian pembelajaran' + suffix + '...',
            'Menyusun urutan Tujuan Pembelajaran secara logis dan bertahap...',
            'Menghitung perkiraan alokasi Jam Pelajaran (JP) per pertemuan...',
            'Memetakan materi pokok dan prasyarat kompetensi peserta didik...',
            'Merangkai matriks Alur Tujuan Pembelajaran (ATP)...',
            'Memfinalisasi dokumen ATP...',
            'Hampir selesai, menyempurnakan format dokumen...'
        ];
    }

    // 5. Modul Ajar
    if (jLower.indexOf('modul') !== -1) {
        return [
            'Memetakan seluruh bab pada semester terpilih' + suffix + '...',
            'Menyusun tabel pemetaan bab dan alokasi JP...',
            'Menulis Bab 1 secara lengkap dan rinci (A-K)...',
            'Melanjutkan Bab 2 secara lengkap dan rinci...',
            'Melanjutkan bab berikutnya sampai seluruh bab selesai...',
            'Menyusun asesmen, remedial, pengayaan, dan refleksi rinci...',
            'Memfinalisasi Modul Ajar lengkap seluruh bab...',
            'Hampir selesai, menyempurnakan format dokumen...'
        ];
    }

    // 6. RPP
    if (jLower.indexOf('rpp') !== -1) {
        return [
            'Memetakan seluruh bab pada semester terpilih' + suffix + '...',
            'Menyusun tabel pemetaan bab dan alokasi JP...',
            'Menulis RPP Bab 1 secara lengkap dan rinci (A-K)...',
            'Melanjutkan RPP Bab 2 secara lengkap dan rinci...',
            'Melanjutkan bab berikutnya sampai seluruh bab selesai...',
            'Menyusun asesmen, remedial, pengayaan, dan refleksi rinci...',
            'Memfinalisasi dokumen RPP lengkap seluruh bab...',
            'Hampir selesai, menyempurnakan format dokumen...'
        ];
    }

    // 7. Silabus
    if (jLower.indexOf('silabus') !== -1) {
        return [
            'Menganalisis standar kompetensi dan materi pokok' + suffix + '...',
            'Merumuskan indikator pencapaian dan pengalaman belajar siswa...',
            'Menentukan alokasi waktu dan sumber belajar...',
            'Menyusun tabel matriks silabus pembelajaran...',
            'Memfinalisasi dokumen silabus...',
            'Hampir selesai, menyempurnakan format dokumen...'
        ];
    }

    // 8. KKTP
    if (jLower.indexOf('kktp') !== -1 || jLower.indexOf('kriteria ketercapaian') !== -1) {
        return [
            'Menganalisis Tujuan Pembelajaran' + suffix + '...',
            'Merumuskan rubrik deskripsi kriteria ketercapaian kompetensi...',
            'Menentukan interval nilai dan skala ketuntasan belajar...',
            'Menyusun rencana intervensi remedial dan pengayaan...',
            'Memfinalisasi dokumen KKTP...',
            'Hampir selesai, menyempurnakan format dokumen...'
        ];
    }

    // 9. LKPD
    if (jLower.indexOf('lkpd') !== -1 || jLower.indexOf('lembar kerja') !== -1) {
        return [
            'Merancang stimulus kontekstual LKPD' + (topik ? ' topik ' + topik : suffix) + '...',
            'Menyusun petunjuk pengerjaan dan langkah kegiatan bertahap...',
            'Membuat tabel pengamatan dan ruang pengisian data peserta didik...',
            'Menyusun pertanyaan analitis dan bahan diskusi kelompok...',
            'Menyusun lembar kesimpulan dan refleksi mandiri siswa...',
            'Memfinalisasi lembar kerja peserta didik (LKPD)...',
            'Hampir selesai, menyempurnakan format dokumen...'
        ];
    }

    // 10. PPT Slide
    if (jLower.indexOf('ppt') !== -1 || jLower.indexOf('slide') !== -1) {
        return [
            'Merancang struktur outline presentasi slide' + (topik ? ' topik ' + topik : suffix) + '...',
            'Menyusun poin-poin materi inti dan stimulus konsep per slide...',
            'Menuliskan naskah catatan pembicara (speaker notes) untuk guru...',
            'Menyusun slide aktivitas interaktif dan rangkuman materi...',
            'Memfinalisasi naskah slide show PPT...',
            'Hampir selesai, menyempurnakan format slide...'
        ];
    }

    // 11. Materi Kokurikuler
    if (jLower.indexOf('kokurikuler') !== -1) {
        return [
            'Memetakan tema projek dan dimensi profil kelulusan...',
            'Merancang alur tahapan aktivitas kokurikuler (pengenalan hingga aksi)...',
            'Menyusun panduan kontekstual aksi nyata peserta didik...',
            'Merumuskan rubrik observasi dan asesmen kokurikuler...',
            'Memfinalisasi modul panduan kokurikuler...',
            'Hampir selesai, menyempurnakan format dokumen...'
        ];
    }

    // Default / Lainnya
    return [
        'Menelaah format dan standar dokumen ' + jenis + '...',
        'Menganalisis konteks pembelajaran' + suffix + '...',
        'Menyusun struktur naskah dan sistematika dokumen...',
        'Menyelaraskan pedoman kurikulum yang dipilih...',
        'Memfinalisasi dokumen ' + jenis + '...',
        'Hampir selesai, menyempurnakan format dokumen...'
    ];
}

function aiShowOverlay(param) {
    var msgs = getDynamicAiNarratives(param);
    var idx = 0;
    $('#aiOverlayMsg').text(msgs[0]);
    $('#aiLoadingOverlay').css('display', 'flex');
    if (_aiMsgTimer) clearInterval(_aiMsgTimer);
    _aiMsgTimer = setInterval(function(){
        idx = (idx + 1) % msgs.length;
        $('#aiOverlayMsg').fadeOut(180, function(){ $(this).text(msgs[idx]).fadeIn(180); });
    }, 2200);
}

function aiHideOverlay() {
    if (_aiMsgTimer) clearInterval(_aiMsgTimer);
    $('#aiLoadingOverlay').fadeOut(300);
}
</script>
<?php include '../templates/footer.php'; ?>
