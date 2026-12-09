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
$kesulitan_options = ['Mudah (Easy)', 'Sedang (Medium)', 'Sukar (Hard)'];
$bloom_options = [
    'C1 - Mengingat' => 'Mengingat kembali fakta, istilah, atau konsep dasar',
    'C2 - Memahami' => 'Menjelaskan ide atau konsep materi',
    'C3 - Mengaplikasikan' => 'Menggunakan informasi pada situasi baru',
    'C4 - Menganalisis' => 'Membedakan bagian dan struktur materi',
    'C5 - Mengevaluasi' => 'Memberikan penilaian atau keputusan berbasis kriteria',
    'C6 - Mencipta' => 'Menghasilkan karya baru atau asli'
];
$khusus_options = ['HOTS', 'Literacy', 'Numeracy', 'With Image'];
$kurikulum_options = kurikulum_ref_cp_options($pdo);
$asesmen_options = ai_asesmen_list();

$page_title = 'Generate Soal';
$ai_cfg = ai_guru_config($pdo, $guru_id);

$js_page = [<<<'JS'
var aiLastSoal = [];
var aiLastKisi = [];
var aiLastAsesmen = '';
function aiHitungTotal() {
    var total = 0;
    $('#aiPaketWrap .ai-paket-num').each(function() {
        if (!$(this).prop('disabled')) {
            total += parseInt($(this).val() || '0', 10) || 0;
        }
    });
    $('#aiTotalPaket').text(total);
    
    var totalKesulitan = 0;
    $('.ai-kesulitan-num').each(function() {
        totalKesulitan += parseInt($(this).val() || '0', 10) || 0;
    });
    
    var $badge = $('#aiMatchBadge');
    if (!$badge.length) {
        // Cari label pada section Level Kesulitan (field 2)
        $('.ai-kesulitan-num').first().closest('.col-12').find('label').first().append(' <span id="aiMatchBadge" class="badge ml-2" style="font-size:12px;"></span>');
        $badge = $('#aiMatchBadge');
    }
    if (totalKesulitan === total) {
        $badge.removeClass('badge-danger').addClass('badge-success').text('Matched (' + totalKesulitan + ' = ' + total + ')');
    } else {
        $badge.removeClass('badge-success').addClass('badge-danger').text('Tidak Cocok (' + totalKesulitan + ' ≠ ' + total + ')');
    }
    
    return total;
}
$(document).on('input', '.ai-kesulitan-num', function() {
    var v = parseInt($(this).val() || '0', 10) || 0;
    if (v < 0) { $(this).val(0); }
    aiHitungTotal();
});
$(document).on('change', '.ai-paket-check', function() {
    var num = $(this).closest('.border').find('.ai-paket-num');
    if ($(this).is(':checked')) {
        num.prop('disabled', false);
        if (parseInt(num.val() || '0', 10) <= 0) { num.val(2); }
    } else {
        num.prop('disabled', true);
        num.val(0);
    }
    aiHitungTotal();
});
$(document).on('change', '.ai-kar-check', function() {
    var $box = $(this).closest('.ai-kar-box');
    var $num = $box.find('.ai-kar-num');
    if ($(this).is(':checked')) {
        $num.prop('disabled', false);
        if (parseInt($num.val() || '0', 10) <= 0) { $num.val(2); }
        $box.addClass('border-primary bg-light');
    } else {
        $num.prop('disabled', true);
        $box.removeClass('border-primary bg-light');
    }
});
$(document).on('input', '.ai-paket-num', function() {
    var v = parseInt($(this).val() || '0', 10) || 0;
    if (v < 0) { $(this).val(0); }
    aiHitungTotal();
});
aiHitungTotal();
$('#formGenerateAI').on('submit', function(e) {
    e.preventDefault();
    var total = aiHitungTotal();
    if (total < 1) {
        Swal.fire({ icon: 'warning', title: 'Paket kosong', text: 'Centang minimal 1 bentuk soal dan isi jumlahnya.' });
        return;
    }
    var totalKesulitan = 0;
    $('.ai-kesulitan-num').each(function() {
        totalKesulitan += parseInt($(this).val() || '0', 10) || 0;
    });
    if (totalKesulitan !== total) {
        Swal.fire({ icon: 'warning', title: 'Jumlah Tidak Cocok', text: 'Jumlah total level kesulitan (' + totalKesulitan + ') harus sama persis dengan total butir soal (' + total + ').' });
        return;
    }
    if (($('#ai_topik').val() || '').trim() === '') {
        Swal.fire({ icon: 'warning', title: 'Topik kosong', text: 'Topik/pokok bahasan wajib diisi.' });
        return;
    }
    var formEl = this;
    $('#btnProsesAI').prop('disabled', true);
    $('#aiKisiWrap').hide();
    $('#aiHasilWrap').hide();
    if (typeof aiShowOverlay === 'function') {
        aiShowOverlay('soal');
        // Hentikan rotasi pesan overlay agar progres per-batch tidak tertimpa.
        if (typeof _aiMsgTimer !== 'undefined' && _aiMsgTimer) {
            clearInterval(_aiMsgTimer);
            _aiMsgTimer = null;
        }
    }

    function readPaket() {
        var p = {};
        $('#aiPaketWrap .ai-paket-num').each(function() {
            var n = $(this).attr('name') || '';
            var m = n.match(/^paket\[(.+)\]$/);
            if (!m) return;
            if ($(this).prop('disabled')) return;
            var v = parseInt($(this).val() || '0', 10) || 0;
            if (v > 0) p[m[1]] = v;
        });
        return p;
    }

    // Distribusi kesulitan & karakteristik untuk SELURUH paket, diurai sebagai
    // urutan label. Tiap batch mengambil potongan sesuai porsi butirnya agar
    // total paket tetap tepat dan tidak ada label yang hilang/berlebih.
    function readKesulitanSeq() {
        var seq = [];
        $('.ai-kesulitan-num').each(function() {
            var m = ($(this).attr('name') || '').match(/^kesulitan_dist\[(.+)\]$/);
            if (!m) return;
            var c = parseInt($(this).val() || '0', 10) || 0;
            for (var i = 0; i < c; i++) seq.push(m[1]);
        });
        return seq;
    }
    function readKarakteristikSeq() {
        var seq = [];
        $('.ai-kar-check:checked').each(function() {
            var label = $(this).val();
            var n = parseInt($(this).closest('.ai-kar-box').find('.ai-kar-num').val() || '0', 10) || 0;
            for (var i = 0; i < n; i++) seq.push(label);
        });
        return seq;
    }

    function postFd(fd) {
        return $.ajax({
            url: 'ajax_generate_soal.php',
            type: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json',
            timeout: 0
        });
    }

    function finishAlways() {
        $('#btnProsesAI').prop('disabled', false);
        if (typeof aiHideOverlay === 'function') aiHideOverlay();
    }

    function failMsg(xhr, status) {
        var msg = 'Terjadi kendala saat memproses permintaan ke server.';
        if (status === 'timeout') {
            msg = 'Waktu permintaan habis. Coba kurangi jumlah butir atau ulangi generate.';
        } else if (xhr && xhr.responseText) {
            try { var r = JSON.parse(xhr.responseText); if (r && r.msg) msg = r.msg; }
            catch (e) {
                var clean = $('<div>').html(xhr.responseText).text().trim();
                if (clean) msg = clean.substring(0, 300);
            }
        } else if (xhr && xhr.status) {
            msg = 'Server gagal memproses permintaan (HTTP ' + xhr.status + ').';
        }
        Swal.fire({ icon: 'error', title: 'Generate Belum Berhasil', text: msg, confirmButtonText: 'Tutup' });
    }

    function renormBobot(soal, kisi) {
        var total = 0;
        soal.forEach(function(s) { total += parseFloat(s.bobot || 0) || 0; });
        if (total <= 0) return;
        var factor = 100 / total;
        var acc = 0;
        for (var i = 0; i < soal.length; i++) {
            var v = (i === soal.length - 1)
                ? Math.round((100 - acc) * 100) / 100
                : Math.round((parseFloat(soal[i].bobot || 0) || 0) * factor * 100) / 100;
            acc += v;
            soal[i].bobot = v;
        }
        if (kisi.length === soal.length) {
            for (var j = 0; j < kisi.length; j++) { kisi[j].bobot = soal[j].bobot; }
        }
    }

    function aiRenderSoalResult(res) {
        try {
        if (!res || !res.ok) {
            var errIcon = 'error';
            var errTitle = 'Generate Gagal';
            var detail = res && res.msg ? res.msg : 'Server tidak memberikan respons yang valid.';
            var swalHtml = '<div style="text-align:left;line-height:1.65;font-size:13.5px;">';
            if (res && res.msg) {
                swalHtml += '<p style="margin-bottom:8px;">' + $('<div>').text(res.msg).html() + '</p>';
            } else {
                swalHtml += '<p style="margin-bottom:8px;">Server tidak mengembalikan data soal yang valid. Coba ulangi generate.</p>';
            }
            if (res && res.debug) {
                swalHtml += '<details style="margin-top:8px;"><summary style="cursor:pointer;font-size:12px;color:#64748b;">Detail teknis (klik untuk lihat)</summary>'
                    + '<pre style="font-size:11px;background:#f1f5f9;padding:8px;border-radius:6px;white-space:pre-wrap;margin-top:6px;">'
                    + $('<div>').text(res.debug).html() + '</pre></details>';
            }
            swalHtml += '</div>';
            Swal.fire({ icon: errIcon, title: errTitle, html: swalHtml, confirmButtonText: 'Tutup' });
            return;
        }
        aiLastSoal = res.soal || [];
        aiLastKisi = res.kisi_kisi || [];
        aiLastAsesmen = res.jenis_asesmen || $('#ai_asesmen').val() || '';
        if (aiLastAsesmen) { $('#aiJudulHasil').text(aiLastAsesmen); }
        var kisi = aiLastKisi;
        var kBody = '';
        kisi.forEach(function(k) {
            var karBadge = '';
            if (k.karakteristik) {
                var kls = String(k.karakteristik).split(/[,;]/);
                kls.forEach(function(kl) {
                    kl = kl.trim();
                    if (!kl) return;
                    var c = 'badge-secondary';
                    if (/hots/i.test(kl)) c = 'badge-danger';
                    else if (/liter/i.test(kl)) c = 'badge-warning';
                    else if (/num/i.test(kl)) c = 'badge-info text-white" style="background:#8b5cf6;';
                    else if (/image|gambar/i.test(kl)) c = 'badge-success';
                    karBadge += '<span class="badge ' + c + ' mr-1 mb-1">' + $('<div>').text(kl).html() + '</span>';
                });
            } else {
                karBadge = '<span class="text-muted small">-</span>';
            }
            kBody += '<tr><td>' + (k.no || '') + '</td><td><span class="badge badge-light border">' + $('<div>').text(k.bentuk || '').html() + '</span></td><td>' + karBadge + '</td><td>' + $('<div>').text(k.materi || '').html() + '</td><td>' + $('<div>').text(k.cp || '-').html() + '</td><td>' + $('<div>').text(k.tp || '-').html() + '</td><td>' + $('<div>').text(k.indikator || '').html() + '</td><td><span class="badge badge-info">' + $('<div>').text(k.level_kognitif || 'L2').html() + '</span></td><td>' + $('<div>').text(k.kesulitan || '').html() + '</td><td>' + (k.bobot || '') + '</td></tr>';
        });
        if (kBody !== '') {
            $('#aiKisiTable tbody').html(kBody);
            $('#aiKisiWrap').show();
        }
        function aiTabelJodoh(rows) {
            if (!rows || !rows.length) { return ''; }
            var h = '<div class="table-responsive mt-2"><table class="table table-sm table-bordered mb-1"><thead><tr><th width="8%">No</th><th>Soal</th><th width="10%">Huruf</th><th>Pilihan Jawaban</th></tr></thead><tbody>';
            rows.forEach(function(r) {
                h += '<tr><td class="text-center">' + (r.no || '') + '</td><td>' + $('<div>').text(r.kiri || '').html() + '</td><td class="text-center font-weight-bold">' + $('<div>').text(r.huruf || '').html() + '</td><td>' + $('<div>').text(r.kanan || '').html() + '</td></tr>';
            });
            return h + '</tbody></table></div>';
        }
        function aiPisahGambar(pertanyaan, gambarField) {
            var teks = (pertanyaan || '') + '';
            var gbr = (gambarField || '') + '';
            var m = teks.match(/\[GAMBAR:\s*([\s\S]*?)\]/i);
            if (m) {
                if (!gbr.trim()) { gbr = (m[1] || '').trim(); }
                teks = teks.replace(/\[GAMBAR:\s*[\s\S]*?\]/i, '').replace(/[ \t]{2,}/g, ' ').replace(/\n{3,}/g, '\n\n').trim();
            }
            return { teks: teks, gambar: (gbr || '').trim() };
        }
        var html = '<ol class="pl-3 mb-0">';
        aiLastSoal.forEach(function(s) {
            var pg = aiPisahGambar(s.pertanyaan, s.gambar);
            s.gambar = pg.gambar;
            html += '<li class="mb-3"><span class="badge badge-primary mb-1">' + $('<div>').text(s.bentuk || '').html() + '</span> <span class="badge badge-info mb-1">' + $('<div>').text(s.level_kognitif || 'L2').html() + '</span>';
            if (s.karakteristik) {
                var kList = String(s.karakteristik).split(/[,;]/);
                kList.forEach(function(kl) {
                    kl = kl.trim();
                    if (!kl) return;
                    var badgeColor = 'badge-secondary';
                    if (/hots/i.test(kl)) badgeColor = 'badge-danger';
                    else if (/liter/i.test(kl)) badgeColor = 'badge-warning';
                    else if (/num/i.test(kl)) badgeColor = 'badge-info text-white" style="background:#8b5cf6;';
                    else if (/image|gambar/i.test(kl)) badgeColor = 'badge-success';
                    html += ' <span class="badge ' + badgeColor + ' mb-1 font-weight-bold"><i class="fas fa-star mr-1"></i>' + $('<div>').text(kl).html() + '</span>';
                });
            }
            if (s.gambar_svg && typeof s.gambar_svg === 'string' && s.gambar_svg.indexOf('<svg') !== -1) {
                var cleanCap = (s.gambar_caption || pg.gambar || 'Diagram Edukasi').replace(/\|\s*search:.*$/i, '').trim();
                var gesc = $('<div>').text(cleanCap).html();
                html += '<div class="my-2 p-2 bg-white rounded border shadow-sm ai-gambar-box" style="max-width:540px;text-align:center;">'
                    + '<div class="ai-svg-wrapper mb-1" style="width:100%;max-width:500px;display:inline-block;overflow:hidden;border-radius:6px;border:1px solid #cbd5e1;background:#fff;">' + s.gambar_svg + '</div>'
                    + '<div class="ai-gambar-cap small text-muted font-weight-bold"><i class="fas fa-project-diagram mr-1 text-primary"></i>' + gesc + '</div>'
                    + '</div>';
            } else if (pg.gambar !== '') {
                var cleanCap = pg.gambar.replace(/\|\s*search:.*$/i, '').trim();
                var gesc = $('<div>').text(cleanCap).html();
                var rawDesc = $('<div>').text(pg.gambar).html();
                html += '<div class="my-2 p-2 bg-white rounded border shadow-sm ai-gambar-box" data-desc="' + rawDesc + '" style="max-width:540px;text-align:center;">'
                    + '<div class="ai-gambar-loading py-3 text-muted small"><i class="fas fa-circle-notch fa-spin text-primary mr-1"></i> Menyusun diagram mandiri: <b>' + gesc + '</b>...</div>'
                    + '<div class="ai-svg-holder mb-1" style="display:none;width:100%;max-width:500px;margin:0 auto;border-radius:6px;overflow:hidden;border:1px solid #cbd5e1;background:#fff;"></div>'
                    + '<img class="ai-gambar-img img-fluid rounded" src="" alt="' + gesc + '" style="max-width:100%;max-height:300px;display:none;" loading="lazy">'
                    + '<div class="ai-gambar-cap small text-muted font-weight-bold mt-1" style="display:none;"><i class="fas fa-project-diagram mr-1 text-primary"></i>' + gesc + '</div>'
                    + '<div class="ai-gambar-fallback alert alert-light border small text-muted my-1" style="display:none;font-size:11.5px;padding:8px 12px;"><i class="fas fa-info-circle mr-1 text-info"></i><b>Area Ilustrasi Soal:</b> ' + gesc + '</div>'
                    + '</div>';
            }
            html += '<div class="font-weight-bold" style="white-space:pre-wrap;">' + $('<div>').text(pg.teks || '').html() + '</div>';
            if (s.bentuk === 'Menjodohkan' && s.tabel && s.tabel.length) {
                html += aiTabelJodoh(s.tabel);
            } else if (s.opsi && typeof s.opsi === 'object' && (s.opsi.A || s.opsi.B || s.opsi.C || s.opsi.D)) {
                html += '<ul class="pl-3 mb-1">';
                ['A','B','C','D'].forEach(function(k) {
                    if (s.opsi[k]) { html += '<li><b>' + k + '.</b> ' + $('<div>').text(s.opsi[k]).html() + '</li>'; }
                });
                html += '</ul>';
            }
            html += '<div class="small">Kunci: <b class="text-success">' + $('<div>').text(s.kunci || '-').html() + '</b></div>';
            html += '<div class="small text-muted">' + $('<div>').text(s.pembahasan || '').html() + '</div></li>';
        });
        html += '</ol>';
        $('#aiHasil').html(html);
        // Muat gambar resmi / diagram materi via endpoint resolve_image
        $('.ai-gambar-box').each(function() {
            var box = $(this);
            var desc = box.data('desc') || '';
            if (!desc) {
                box.find('.ai-gambar-loading').hide();
                return;
            }
            $.getJSON('ajax_generate_soal.php', { aksi: 'resolve_image', desc: desc }).done(function(r) {
                box.find('.ai-gambar-loading').hide();
                if (r && r.ok) {
                    if (r.svg && r.svg.indexOf('<svg') !== -1) {
                        box.find('.ai-svg-holder').html(r.svg).show();
                        box.find('.ai-gambar-cap').show();
                    } else if (r.url) {
                        box.find('.ai-gambar-img').attr('src', r.url).show();
                        box.find('.ai-gambar-cap').show();
                    } else {
                        box.find('.ai-gambar-fallback').show();
                    }
                } else {
                    box.find('.ai-gambar-fallback').show();
                }
            }).fail(function() {
                box.find('.ai-gambar-loading').hide();
                box.find('.ai-gambar-fallback').show();
            });
        });
        // Hitung total butir: tiap baris pasangan Menjodohkan dihitung 1 butir
        var totalButir = 0;
        aiLastSoal.forEach(function(s) {
            if (s.bentuk === 'Menjodohkan' && s.tabel && s.tabel.length) {
                totalButir += s.tabel.length;
            } else {
                totalButir += 1;
            }
        });
        $('#aiCount').text(totalButir);
        $('#aiHasilWrap').show();
        Swal.fire({ icon: 'success', title: 'Selesai', text: totalButir + ' butir (1 paket) berhasil dibuat.', timer: 1800, showConfirmButton: false });
        } catch (renderErr) {
            console.error('Error saat merender hasil soal:', renderErr);
            Swal.fire({
                icon: 'warning',
                title: 'Data Berhasil Dibuat, Tampilan Terkendala',
                html: '<div style="text-align:left;line-height:1.6;font-size:13px;">'
                    + '<p>Soal berhasil diterima dari server, namun ada kendala saat menampilkan di layar.</p>'
                    + '<p class="text-muted small">Detail: ' + $('<div>').text(renderErr.message || renderErr).html() + '</p>'
                    + '<p class="small">Silakan coba klik <b>Generate Soal</b> sekali lagi.</p>'
                    + '</div>',
                confirmButtonText: 'Mengerti'
            });
        }
    }

    var jenisAsesmen = $('#ai_asesmen').val() || '';
    var paket = readPaket();
    var batches = [];
    Object.keys(paket).forEach(function(b) {
        var n = paket[b];
        while (n > 0) {
            var take = Math.min(n, 5);
            var one = {}; one[b] = take;
            batches.push(one);
            n -= take;
        }
    });

    var soalAll = [];
    var kisiAll = [];
    var cachedMateri = '';
    var bi = 0;
    var kesulitanSeq = readKesulitanSeq();
    var karakteristikSeq = readKarakteristikSeq();
    var itemOffset = 0;

    function nextBatch() {
        if (bi >= batches.length) {
            if (!soalAll.length) {
                Swal.fire({ icon: 'error', title: 'Generate Belum Berhasil', text: 'Tidak ada soal yang berhasil dibuat. Coba lagi.', confirmButtonText: 'Tutup' });
                finishAlways();
                return;
            }
            renormBobot(soalAll, kisiAll);
            aiRenderSoalResult({ ok: true, jenis_asesmen: jenisAsesmen, paket: paket, soal: soalAll, kisi_kisi: kisiAll });
            finishAlways();
            return;
        }
        var one = batches[bi];
        var labels = Object.keys(one);
        if ($('#aiOverlayMsg').length) {
            $('#aiOverlayMsg').stop(true, true).text('Menyusun soal ' + (bi + 1) + ' dari ' + batches.length + ': ' + labels.join(', ') + ' ...');
        }
        var fd = new FormData(formEl);
        try { fd.delete('materi_file'); } catch (e) {}
        if (cachedMateri) { fd.set('materi', cachedMateri); }
        fd.set('aksi', 'generate');
        fd.set('batch_mode', '1');
        fd.set('total_all', String(total));
        var takeTotal = 0;
        Object.keys(one).forEach(function(b) { takeTotal += one[b]; });
        var kslice = kesulitanSeq.slice(itemOffset, itemOffset + takeTotal);
        var karslice = karakteristikSeq.slice(itemOffset, itemOffset + takeTotal);
        var kcount = {};
        var karcount = {};
        kslice.forEach(function(l) { kcount[l] = (kcount[l] || 0) + 1; });
        karslice.forEach(function(l) { karcount[l] = (karcount[l] || 0) + 1; });
        itemOffset += takeTotal;
        try {
            ['Pilihan Ganda', 'Pilihan Ganda Kompleks', 'Menjodohkan', 'Isian Singkat', 'Uraian'].forEach(function(b) {
                fd.delete('paket[' + b + ']');
            });
            $('.ai-kesulitan-num').each(function() {
                var nm = $(this).attr('name');
                if (nm) { try { fd.delete(nm); } catch (e) {} }
            });
            $('.ai-kar-check, .ai-kar-num').each(function() {
                var nm = $(this).attr('name');
                if (nm) { try { fd.delete(nm); } catch (e) {} }
            });
        } catch (e) {}
        labels.forEach(function(b) { fd.append('paket[' + b + ']', one[b]); });
        Object.keys(kcount).forEach(function(l) { fd.append('kesulitan_dist[' + l + ']', kcount[l]); });
        Object.keys(karcount).forEach(function(l) {
            fd.append('karakteristik[]', l);
            fd.append('karakteristik_jml[' + l + ']', karcount[l]);
        });

        postFd(fd).done(function(res) {
            if (!res || !res.ok) {
                failMsg({ status: 200, responseText: JSON.stringify(res) }, '');
                finishAlways();
                return;
            }
            if (res.materi_extracted) { cachedMateri = res.materi_extracted; }
            (res.soal || []).forEach(function(s) { soalAll.push(s); });
            (res.kisi_kisi || []).forEach(function(k) { kisiAll.push(k); });
            bi++;
            nextBatch();
        }).fail(function(xhr, status) {
            failMsg(xhr, status);
            finishAlways();
        });
    }
    nextBatch();
});
function aiCommonPayload() {
    var bentuk0 = (aiLastSoal.length && aiLastSoal[0].bentuk) ? aiLastSoal[0].bentuk : 'Pilihan Ganda';
    return {
        bentuk: bentuk0,
        jenis_asesmen: $('#ai_asesmen').val(),
        kurikulum: $('#ai_kurikulum').val(),
        id_mapel: $('#ai_mapel').val(),
        id_kelas: $('#ai_kelas').val(),
        semester: $('#ai_semester').val(),
        topik: $('#ai_topik').val(),
        sub_topik: $('#ai_sub_topik').val(),
        materi: $('#ai_materi').val(),
        instruksi_tambahan: $('#ai_instruksi_tambahan').val(),
        status: $('#ai_status').val(),
        items: aiLastSoal,
        kisi_kisi: aiLastKisi
    };
}
$(document).on('click', '#btnSimpanAI', function() {
    if (!aiLastSoal.length) { Swal.fire({ icon: 'warning', title: 'Kosong', text: 'Belum ada hasil untuk disimpan.' }); return; }
    var payload = aiCommonPayload();
    if (!(payload.topik || '').trim()) { Swal.fire({ icon: 'warning', title: 'Topik kosong', text: 'Topik/pokok bahasan wajib diisi.' }); return; }
    payload.aksi = 'simpan';
    $.ajax({
        url: 'ajax_generate_soal.php',
        type: 'POST',
        data: JSON.stringify(payload),
        contentType: 'application/json',
        dataType: 'json'
    }).done(function(res) {
        if (res && res.ok) {
            Swal.fire({ icon: 'success', title: 'Tersimpan', text: res.tersimpan + ' soal masuk Bank Soal.' }).then(function() {
                var q = new URLSearchParams(window.location.search).get('session_type');
                window.location.href = 'bank_soal.php' + (q ? '?session_type=' + encodeURIComponent(q) : '');
            });
        } else {
            Swal.fire({ icon: 'error', title: 'Gagal', text: (res && res.msg) ? res.msg : 'Gagal menyimpan.' });
        }
    }).fail(function() {
        Swal.fire({ icon: 'error', title: 'Gagal', text: 'Gagal menyimpan ke server.' });
    });
});
function aiUnduh(format) {
    if (!aiLastSoal.length) { Swal.fire({ icon: 'warning', title: 'Kosong', text: 'Belum ada hasil untuk diunduh.' }); return; }
    var payload = aiCommonPayload();
    payload.aksi = 'unduh';
    payload.format = format;
    fetch('ajax_generate_soal.php', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload) })
        .then(function(r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            var disp = r.headers.get('Content-Disposition') || '';
            var fname = '';
            var m = /filename="([^"]+)"/.exec(disp);
            if (m) { fname = m[1]; }
            if (!fname) { fname = format === 'xlsx' ? 'soal.xlsx' : (format === 'docx' ? 'soal.docx' : 'soal.pdf'); }
            return r.blob().then(function(b) { return { blob: b, fname: fname }; });
        })
        .then(function(o) {
            var a = document.createElement('a');
            a.href = URL.createObjectURL(o.blob);
            a.download = o.fname;
            document.body.appendChild(a);
            a.click();
            a.remove();
        })
        .catch(function() { Swal.fire({ icon: 'error', title: 'Gagal', text: 'Gagal mengunduh file.' }); });
}
$(document).on('click', '#btnUnduhPdf', function() { aiUnduh('pdf'); });
$(document).on('click', '#btnUnduhXlsx', function() { aiUnduh('xlsx'); });
$(document).on('click', '#btnUnduhDocx', function() { aiUnduh('docx'); });

$('#formUploadEdit').on('submit', function(e) {
    e.preventDefault();
    var fd = new FormData(this);
    fd.append('aksi', 'upload');
    if (!fd.get('id_mapel')) fd.set('id_mapel', $('#ai_mapel').val() || '');
    if (!fd.get('id_kelas')) fd.set('id_kelas', $('#ai_kelas').val() || '');
    if (!fd.get('topik')) fd.set('topik', $('#ai_topik').val() || '');
    if (!fd.get('jenis_asesmen')) fd.set('jenis_asesmen', $('#ai_asesmen').val() || '');
    if (!fd.get('kurikulum')) fd.set('kurikulum', $('#ai_kurikulum').val() || '');
    if (!fd.get('semester')) fd.set('semester', $('#ai_semester').val() || '');

    $('#btnProsesUpload').prop('disabled', true).html('<i class="fas fa-spinner fa-spin mr-1"></i> Mengupload...');
    $.ajax({
        url: 'ajax_generate_soal.php',
        type: 'POST',
        data: fd,
        processData: false,
        contentType: false,
        dataType: 'json'
    }).done(function(res) {
        if (res && res.ok) {
            Swal.fire({ icon: 'success', title: 'Berhasil', text: res.msg || 'Soal berhasil disimpan ke Bank Soal.' }).then(function() {
                var q = new URLSearchParams(window.location.search).get('session_type');
                window.location.href = 'bank_soal.php' + (q ? '?session_type=' + encodeURIComponent(q) : '');
            });
        } else {
            Swal.fire({ icon: 'error', title: 'Gagal', text: (res && res.msg) ? res.msg : 'Gagal mengupload soal.' });
        }
    }).fail(function() {
        Swal.fire({ icon: 'error', title: 'Gagal', text: 'Gagal mengupload ke server.' });
    }).always(function() {
        $('#btnProsesUpload').prop('disabled', false).html('<i class="fas fa-upload mr-1"></i> Upload ke Bank Soal');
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
            <h1>Generate Soal</h1>
            <?php echo render_breadcrumb(); ?>
        </div>

        <div class="section-body">
            <div class="card mb-3">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h4><i class="fas fa-sliders-h mr-2"></i>Pengaturan Generate</h4>
                    <div>
                        <a href="bank_soal.php<?= $session_q ?>" class="btn btn-secondary btn-sm mr-2"><i class="fas fa-arrow-left mr-1"></i> Kembali ke Bank Soal</a>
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
                    <form id="formGenerateAI" enctype="multipart/form-data">
                        <div class="row">
                            <div class="col-12 form-group">
                                <label class="font-weight-bold">1. Informasi Dasar & Kurikulum</label>
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Jenis Asesmen <span class="text-danger">*</span> <small class="text-muted">(jadi nama file)</small></label>
                                <select name="jenis_asesmen" id="ai_asesmen" class="form-control">
                                    <?php foreach ($asesmen_options as $a): ?>
                                        <option value="<?= htmlspecialchars($a) ?>"><?= htmlspecialchars($a) ?></option>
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
                                <label>Topik / Pokok Bahasan <span class="text-danger">*</span></label>
                                <input type="text" name="topik" id="ai_topik" class="form-control" required placeholder="Contoh: Metamorfosis Kupu-kupu">
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Sub Topik <span class="text-muted">(opsional)</span></label>
                                <input type="text" name="sub_topik" id="ai_sub_topik" class="form-control" placeholder="Contoh: Tahapan pupa">
                            </div>
                            <div class="col-md-4 form-group">
                                <label>Upload Ringkasan Materi <span class="text-muted">(opsional, .pdf/.docx/.txt, maks 20MB)</span></label>
                                <input type="file" name="materi_file" id="ai_file" class="form-control-file" accept=".pdf,.docx,.txt">
                                <small class="text-danger d-block mt-1"><i class="fas fa-exclamation-triangle mr-1"></i>Unggah <b>ringkasan/bab</b>, BUKAN ebook penuh. Materi ini WAJIB dibaca sebagai acuan.</small>
                            </div>
                            <div class="col-12 form-group">
                                <label class="font-weight-bold">2. Paket Bentuk Soal <small class="text-muted">(centang + isi jumlah per bentuk)</small></label>
                                <div class="row" id="aiPaketWrap">
                                    <?php foreach (['Pilihan Ganda', 'Pilihan Ganda Kompleks', 'Menjodohkan', 'Isian Singkat', 'Uraian'] as $idx => $js): ?>
                                        <?php $def_jml = ['Pilihan Ganda' => 10, 'Pilihan Ganda Kompleks' => 5, 'Menjodohkan' => 0, 'Isian Singkat' => 5, 'Uraian' => 5][$js] ?? 0; ?>
                                        <div class="col-md-4 mb-2">
                                            <div class="border rounded p-2 d-flex align-items-center">
                                                <div class="custom-control custom-checkbox mr-2">
                                                    <input type="checkbox" class="custom-control-input ai-paket-check" id="ai_chk_<?= $idx ?>" <?= $def_jml > 0 ? 'checked' : '' ?>>
                                                    <label class="custom-control-label font-weight-bold small" for="ai_chk_<?= $idx ?>"><?= $js ?><?= $js === 'Menjodohkan' ? ' <span class="text-muted font-weight-normal">(baris tabel)</span>' : '' ?></label>
                                                </div>
                                                <input type="number" name="paket[<?= $js ?>]" class="form-control form-control-sm ml-auto ai-paket-num" style="width:80px;" value="<?= $def_jml ?>" min="0" <?= $def_jml > 0 ? '' : 'disabled' ?>>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                <small class="text-muted">Total paket: <b id="aiTotalPaket">25</b> butir. Komposisi minimum: 10 Pilihan Ganda, 5 Pilihan Ganda Kompleks, 5 Isian Singkat, 5 Uraian. Skor nilai maksimal <b>100</b>.</small>
                            </div>

                            <div class="col-12 form-group">
                                <label class="font-weight-bold">3. Level Kesulitan (Difficulty Level)</label>
                                <div class="row">
                                    <?php foreach (['Mudah (Easy)', 'Sedang (Medium)', 'Sukar (Hard)'] as $idx => $dl): ?>
                                        <div class="col-md-4 mb-2">
                                            <div class="border rounded p-2 d-flex align-items-center bg-light">
                                                <div class="font-weight-bold small mr-2"><?= $dl ?></div>
                                                <input type="number" name="kesulitan_dist[<?= explode(' ', $dl)[0] ?>]" class="form-control form-control-sm ml-auto ai-kesulitan-num" style="width:90px;" value="<?= $idx === 1 ? 25 : 0 ?>" min="0">
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div class="col-12 form-group">
                                <label class="font-weight-bold">4. Taksonomi Bloom Level Kognitif (Pilih minimal 1)</label>
                                <div class="row">
                                    <?php foreach ($bloom_options as $bk => $bv): ?>
                                        <div class="col-md-4 mb-2">
                                            <div class="border rounded p-2 d-flex align-items-center">
                                                <div class="custom-control custom-checkbox mr-2">
                                                    <input type="checkbox" class="custom-control-input" name="bloom[]" value="<?= explode(' ', $bk)[0] ?>" id="bloom_<?= md5($bk) ?>" <?= in_array(explode(' ', $bk)[0], ['C1', 'C2', 'C3', 'C4'], true) ? 'checked' : '' ?>>
                                                    <label class="custom-control-label font-weight-bold small" for="bloom_<?= md5($bk) ?>"><?= $bk ?></label>
                                                </div>
                                                <small class="text-muted ml-auto" style="font-size:11px;"><?= $bv ?></small>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>

                            <div class="col-12 form-group">
                                <label class="font-weight-bold">5. Karakteristik / Bentuk Khusus Soal (Opsional)</label>
                                <div class="row">
                                    <?php foreach ($khusus_options as $ko): ?>
                                        <div class="col-md-3 mb-2">
                                            <div class="border rounded p-2 d-flex align-items-center ai-kar-box" style="transition:all .2s ease;">
                                                <div class="custom-control custom-checkbox mr-2">
                                                    <input type="checkbox" class="custom-control-input ai-kar-check" name="karakteristik[]" value="<?= $ko ?>" id="kar_<?= md5($ko) ?>">
                                                    <label class="custom-control-label font-weight-bold small" for="kar_<?= md5($ko) ?>"><?= $ko ?></label>
                                                </div>
                                                <input type="number" name="karakteristik_jml[<?= $ko ?>]" class="form-control form-control-sm ml-auto ai-kar-num" style="width:70px;" value="2" min="1" disabled>
                                            </div>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <div class="col-md-6 form-group">
                                <label class="font-weight-bold">Materi Detail <span class="text-muted small font-weight-normal">(opsional — ketik manual / tempel ringkasan materi)</span></label>
                                <textarea name="materi" id="ai_materi" class="form-control" rows="10" style="min-height: 220px;" placeholder="Tempel RINGKASAN materi di sini. Kolom ini DIBACA sebagai acuan utama... (bisa digabung dengan file upload)"></textarea>
                                <small class="text-muted d-block mt-1"><i class="fas fa-book-open mr-1"></i>Isi ringkasan/bab yang relevan saja — jangan tempel ebook penuh.</small>
                            </div>
                            <div class="col-md-6 form-group">
                                <label class="font-weight-bold">Instruksi Tambahan <span class="text-muted small font-weight-normal">(opsional — perintah khusus tambahan)</span></label>
                                <textarea name="instruksi_tambahan" id="ai_instruksi_tambahan" class="form-control" rows="10" style="min-height: 220px;" placeholder="Contoh: Tambahkan deskripsi gambar/ilustrasi pada soal yang memerlukan gambar, sertakan studi kasus kontekstual, gunakan kosakata sederhana untuk tingkat dasar, dll."></textarea>
                            </div>
                        </div>
                        <button type="submit" class="btn btn-success" id="btnProsesAI"><i class="fas fa-magic mr-1"></i> Generate Soal</button>
                    </form>
                </div>
            </div>

            <div class="card mb-3" id="aiKisiWrap" style="display:none;">
                <div class="card-header">
                    <h4>Kisi-Kisi — <span id="aiJudulHasil">Paket Soal</span></h4>
                </div>
                <div class="card-body">
                    <div class="table-responsive"><table class="table table-sm table-bordered" id="aiKisiTable"><thead><tr><th>No</th><th>Bentuk</th><th>Karakteristik</th><th>Materi</th><th>CP</th><th>TP</th><th>Indikator</th><th>Level</th><th>Kesulitan</th><th>Bobot</th></tr></thead><tbody></tbody></table></div>
                </div>
            </div>

            <div class="card" id="aiHasilWrap" style="display:none;">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h4>Preview Hasil (<span id="aiCount">0</span> butir)</h4>
                    <a href="bank_soal.php<?= $session_q ?>" class="btn btn-secondary btn-sm"><i class="fas fa-arrow-left mr-1"></i> Bank Soal</a>
                </div>
                <div class="card-body">
                    <div id="aiHasil" class="border rounded p-3" style="max-height:560px;overflow:auto;"></div>

                    <div class="row mt-4">
                        <!-- Opsi 1: Simpan Langsung -->
                        <div class="col-md-6 mb-3">
                            <div class="border rounded p-3 h-100 bg-light">
                                <h6 class="font-weight-bold text-primary"><i class="fas fa-save mr-1"></i> Pilihan 1: Simpan Langsung</h6>
                                <p class="small text-muted mb-3">Simpan butir soal yang di-generate langsung ke Bank Soal tanpa modifikasi.</p>
                                <button type="button" class="btn btn-primary" id="btnSimpanAI"><i class="fas fa-save mr-1"></i> Simpan Langsung ke Bank Soal</button>
                            </div>
                        </div>

                        <!-- Opsi 2: Unduh, Edit & Upload -->
                        <div class="col-md-6 mb-3">
                            <div class="border rounded p-3 h-100 bg-light">
                                <h6 class="font-weight-bold text-success"><i class="fas fa-file-download mr-1"></i> Pilihan 2: Unduh, Edit, lalu Upload</h6>
                                <p class="small text-muted mb-2">Unduh file, sesuaikan di komputer Anda, lalu upload kembali ke Bank Soal.</p>
                                <div class="btn-group btn-group-sm mb-3" role="group">
                                    <button type="button" class="btn btn-outline-danger" id="btnUnduhPdf"><i class="fas fa-file-pdf mr-1"></i> PDF</button>
                                    <button type="button" class="btn btn-outline-success" id="btnUnduhXlsx"><i class="fas fa-file-excel mr-1"></i> XLSX</button>
                                    <button type="button" class="btn btn-outline-primary" id="btnUnduhDocx"><i class="fas fa-file-word mr-1"></i> DOCX</button>
                                </div>
                                <form id="formUploadEdit" enctype="multipart/form-data">
                                    <div class="form-group mb-2">
                                        <label class="small font-weight-bold">Upload File Hasil Edit (.doc, .docx, .pdf, .xls, .xlsx, .txt)</label>
                                        <input type="file" name="file_soal" class="form-control-file form-control-sm" accept=".doc,.docx,.pdf,.xls,.xlsx,.txt" required>
                                    </div>
                                    <button type="submit" class="btn btn-success btn-sm" id="btnProsesUpload"><i class="fas fa-upload mr-1"></i> Upload ke Bank Soal</button>
                                </form>
                            </div>
                        </div>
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
        <div style="font-size:17px;font-weight:700;color:#1e293b;margin-bottom:6px;" id="aiOverlayTitle">Sedang memproses</div>
        <div style="font-size:13px;color:#64748b;min-height:36px;line-height:1.5;" id="aiOverlayMsg">Menyusun kisi-kisi soal...</div>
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
var _aiMsgsByType = {
    soal: [
        'Menyusun kisi-kisi soal...',
        'Menganalisis kompetensi dasar...',
        'Merancang butir pertanyaan...',
        'Memilih level kognitif Bloom...',
        'Menyusun pilihan jawaban...',
        'Memfinalisasi paket soal...',
        'Hampir selesai, mohon tunggu...'
    ],
    perangkat: [
        'Menyusun perangkat pembelajaran...',
        'Menganalisis tujuan pembelajaran...',
        'Merancang alur kegiatan...',
        'Menyusun asesmen formatif...',
        'Membuat bahan refleksi...',
        'Memfinalisasi dokumen...',
        'Hampir selesai, mohon tunggu...'
    ]
};
function aiShowOverlay(type) {
    var msgs = _aiMsgsByType[type] || _aiMsgsByType['soal'];
    var idx = 0;
    $('#aiOverlayMsg').text(msgs[0]);
    $('#aiLoadingOverlay').css('display','flex');
    _aiMsgTimer = setInterval(function(){
        idx = (idx + 1) % msgs.length;
        $('#aiOverlayMsg').fadeOut(200, function(){ $(this).text(msgs[idx]).fadeIn(200); });
    }, 2200);
}
function aiHideOverlay() {
    clearInterval(_aiMsgTimer);
    $('#aiLoadingOverlay').fadeOut(300);
}
</script>
<?php include '../templates/footer.php'; ?>
