<?php
// Sidebar template for the attendance system
// This file should be included after the header

// Cegah render ganda. templates/header.php sudah menyertakan sidebar ini
// (include_once), sementara banyak halaman masih memanggil
// include '../templates/sidebar.php' lagi. Dua sidebar di DOM membuat
// salinan paling atas menutupi salinan yang sudah di-scroll, sehingga
// anak menu aktif di bawah layar tidak pernah terlihat.
if (defined('SIMAD_SIDEBAR_RENDERED')) {
    return;
}
define('SIMAD_SIDEBAR_RENDERED', true);

// Determine active menu based on current page
$current_page = basename($_SERVER['PHP_SELF']);
$current_dir = basename(dirname($_SERVER['PHP_SELF'] ?? ''));
$current_uri = (string)($_SERVER['REQUEST_URI'] ?? '');
$is_ekskul_kehadiran_page = in_array($current_page, ['kehadiran_ekstra.php', 'rekap_kehadiran_ekstra.php'], true);
$is_wali_tl_uri = function_exists('str_contains') ? str_contains($current_uri, 'wali/tindak_lanjut.php') : (strpos($current_uri, 'wali/tindak_lanjut.php') !== false);
$is_wali_tl_page = ($current_page === 'tindak_lanjut.php' && ($is_wali_tl_uri || $current_dir === 'wali'));
$is_kepala_tl_page = ($current_page === 'tindak_lanjut.php' && !$is_wali_tl_page);
require_once __DIR__ . '/../config/sims_surat_helper.php';
$nilai_ujian_praktik_menu_active = ($current_page === 'nilai_ujian.php' && isset($_GET['nilai_mode']) && $_GET['nilai_mode'] === 'praktik');
$nilai_ujian_biasa_menu_active = ($current_page === 'nilai_ujian.php' && !$nilai_ujian_praktik_menu_active);

// Define menu items based on user level
$user_level = isset($_GET['session_type']) && in_array($_GET['session_type'], ['guru', 'wali', 'admin', 'kepala_madrasah', 'tata_usaha', 'bendahara', 'siswa'], true) 
    ? $_GET['session_type'] 
    : (($current_dir === 'wali') ? 'wali' : getUserLevel());
global $menu_items;
$menu_items = [];

// Badge balasan tiket Superadmin (variabel disiapkan templates/header.php).
$support_badge = null;
$__support_unread = (int) ($support_inbox_unread ?? 0);
if ($__support_unread > 0) {
    $support_badge = $__support_unread > 99 ? '99+' : $__support_unread;
}

// Function to get dynamic breadcrumb based on current page and menu structure
if (!function_exists('get_dynamic_breadcrumb')) {
    function get_dynamic_breadcrumb($menu_items, $current_page, $page_title = '') {
        // Always start with Dashboard
        $breadcrumb = [
            ['title' => 'Dashboard', 'url' => 'dashboard.php', 'active' => false]
        ];

        // If current page is Dashboard, just return that as active
        if ($current_page === 'dashboard.php') {
            $breadcrumb[0]['active'] = true;
            return $breadcrumb;
        }

        $cur_dir = basename(dirname($_SERVER['PHP_SELF'] ?? ''));
        $cur_ekskul = isset($_GET['ekskul']) ? (int)$_GET['ekskul'] : 0;
        $score = function($url) use ($current_page, $cur_dir, $cur_ekskul){
            $p = parse_url((string)$url, PHP_URL_PATH);
            if (basename((string)$p) !== $current_page) return 0;
            $q = [];
            parse_str((string)parse_url((string)$url, PHP_URL_QUERY), $q);
            if (array_key_exists('ekskul', $q) && (int)$q['ekskul'] !== $cur_ekskul) return 0;
            $d = basename(dirname((string)$p));
            if ($d !== '' && $d !== '.' && $d === $cur_dir) return 2;
            return 1;
        };
        // Search through menu items (dua putaran: cocok folder dulu, baru nama file)
        for ($pass = 2; $pass >= 1; $pass--) {
            foreach ($menu_items as $menu) {
                // Check if this menu is the direct match (no submenu)
                if (isset($menu['url']) && $score($menu['url']) >= $pass) {
                    $breadcrumb[] = [
                        'title' => $menu['title'],
                        'url' => $menu['url'],
                        'active' => true
                    ];
                    return $breadcrumb;
                }

                // Check submenu
                if (isset($menu['submenu']) && is_array($menu['submenu'])) {
                    foreach ($menu['submenu'] as $submenu) {
                        if (isset($submenu['url']) && $score($submenu['url']) >= $pass) {
                            $breadcrumb[] = [
                                'title' => $menu['title'],
                                'url' => null,
                                'active' => false
                            ];
                            $breadcrumb[] = [
                                'title' => $submenu['title'],
                                'url' => $submenu['url'],
                                'active' => true
                            ];
                            return $breadcrumb;
                        }
                    }
                }
            }
        }

        // Fallback if no match found in menu
        if ($page_title) {
            $breadcrumb[] = [
                'title' => $page_title,
                'url' => null,
                'active' => true
            ];
        }

        return $breadcrumb;
    }
}

// Function to render dynamic breadcrumb - SIMPLE TO USE!
if (!function_exists('render_breadcrumb')) {
    function render_breadcrumb() {
        global $menu_items, $current_page, $page_title;
        return render_dynamic_breadcrumb($menu_items, $current_page, $page_title);
    }
}

// Function to render dynamic breadcrumb
if (!function_exists('render_dynamic_breadcrumb')) {
    function render_dynamic_breadcrumb($menu_items, $current_page, $page_title = '') {
        $breadcrumb = get_dynamic_breadcrumb($menu_items, $current_page, $page_title);
        $html = '<div class="section-header-breadcrumb">';

        foreach ($breadcrumb as $index => $item) {
            $is_active = $item['active'];
            if ($is_active || $item['url'] === null) {
                $html .= '<div class="breadcrumb-item active">' . htmlspecialchars($item['title']) . '</div>';
            } else {
                // Fix URL path for different directories
                $full_url = $item['url'];
                // If URL doesn't start with http and doesn't have ../, adjust it
                if (strpos($full_url, 'http') !== 0 && strpos($full_url, '../') === false) {
                    // Check if we're in a subdirectory
                    $request_uri = $_SERVER['REQUEST_URI'];
                    $subdir_count = substr_count(trim($request_uri, '/'), '/') - 1;
                    if ($subdir_count > 0) {
                        $full_url = str_repeat('../', $subdir_count) . $full_url;
                    }
                }
                $html .= '<div class="breadcrumb-item active"><a href="' . htmlspecialchars(app_url($full_url)) . '">' . htmlspecialchars($item['title']) . '</a></div>';
            }
        }

        $html .= '</div>';
        return $html;
    }
}

if (!function_exists('normalize_person_name_for_match')) {
    function normalize_person_name_for_match(?string $name): string {
        $v = strtolower(trim((string)$name));
        // Hapus semua selain huruf & angka agar tahan variasi: "Nur Huda, S.Pd.I." vs "Nur Huda SPdI"
        $v = preg_replace('/[^a-z0-9]+/u', '', $v);
        return (string)$v;
    }
}

if (!function_exists('is_current_guru_pembina_pramuka')) {
    function is_current_guru_pembina_pramuka(\PDO $pdo): bool
    {
        $idGuru = 0;
        $candidateNames = [];

        $sessionNames = [
            (string)($_SESSION['nama'] ?? ''),
            (string)($_SESSION['nama_guru'] ?? ''),
            (string)($_SESSION['username'] ?? ''),
        ];
        foreach ($sessionNames as $nm) {
            $nm = trim($nm);
            if ($nm !== '') {
                $candidateNames[] = $nm;
            }
        }

        if (isset($_SESSION['user_id'])) {
            $idGuru = (int)$_SESSION['user_id'];
            if (isset($_SESSION['login_source']) && $_SESSION['login_source'] === 'tb_pengguna') {
                try {
                    $st = $pdo->prepare("SELECT id_guru FROM tb_pengguna WHERE id_pengguna = ? LIMIT 1");
                    $st->execute([$idGuru]);
                    $idGuru = (int)($st->fetchColumn() ?: 0);
                } catch (Exception $e) {
                    $idGuru = 0;
                }
            }
        }

        if ($idGuru > 0) {
            try {
                $stG = $pdo->prepare("SELECT nama_guru FROM tb_guru WHERE id_guru = ? LIMIT 1");
                $stG->execute([$idGuru]);
                $nmGuru = trim((string)($stG->fetchColumn() ?: ''));
                if ($nmGuru !== '') {
                    $candidateNames[] = $nmGuru;
                }
            } catch (Exception $e) {
            }
        }

        $normalizedCandidates = [];
        foreach ($candidateNames as $raw) {
            $n = normalize_person_name_for_match($raw);
            if ($n !== '') {
                $normalizedCandidates[] = $n;
            }
            $parts = preg_split('/\s+/', trim((string)$raw));
            if (is_array($parts) && count($parts) >= 2) {
                $firstTwo = normalize_person_name_for_match($parts[0] . ' ' . $parts[1]);
                if ($firstTwo !== '') {
                    $normalizedCandidates[] = $firstTwo;
                }
            }
        }
        $normalizedCandidates = array_values(array_unique($normalizedCandidates));

        try {
            if ($idGuru > 0) {
                $stId = $pdo->prepare("SELECT COUNT(*) FROM tb_pembina_pramuka WHERE id_guru = ?");
                $stId->execute([$idGuru]);
                if ((int)$stId->fetchColumn() > 0) {
                    return true;
                }
            }

            if ($normalizedCandidates === []) {
                return false;
            }

            $rows = $pdo->query("SELECT nama_pembina FROM tb_pembina_pramuka")->fetchAll(PDO::FETCH_COLUMN, 0);
            foreach ($rows as $nmPbRaw) {
                $nmPb = normalize_person_name_for_match((string)$nmPbRaw);
                if ($nmPb === '') {
                    continue;
                }
                foreach ($normalizedCandidates as $cand) {
                    if (
                        $cand === $nmPb ||
                        strpos($nmPb, $cand) !== false ||
                        strpos($cand, $nmPb) !== false
                    ) {
                        return true;
                    }
                }
            }
        } catch (Exception $e) {
            return false;
        }

        return false;
    }
}

// Helper function to sort menu items alphabetically, keeping Dashboard first and Logout last
if (!function_exists('sort_all_menu_items')) {
    function sort_all_menu_items(?array &$items): void {
        if (empty($items)) return;
        
        $dashboard = null;
        $logout = null;
        $middle = [];
        $seen_titles = [];

        foreach ($items as $item) {
            $title = isset($item['title']) ? trim(strip_tags($item['title'])) : 'Untitled';
            
            // Normalize title for deduplication (e.g. Profil & Pengaturan vs Profil &amp; Pengaturan)
            $normalized_title = html_entity_decode($title);
            
            if (isset($seen_titles[$normalized_title])) continue;
            $seen_titles[$normalized_title] = true;

            if (strcasecmp($normalized_title, 'Dashboard') === 0) {
                $dashboard = $item;
            } elseif (strcasecmp($normalized_title, 'Logout') === 0) {
                $logout = $item;
            } else {
                if (isset($item['submenu']) && is_array($item['submenu']) && (strpos($normalized_title, 'Kehadiran') !== false)) {
                    // Do not sort submenu A-Z. Only move "Scan Kehadiran" to the very top
                    // while preserving the existing order of the other items.
                    $scan_index = null;
                    foreach ($item['submenu'] as $idx => $sub) {
                        $t = trim(strip_tags($sub['title'] ?? ''));
                        if (strcasecmp($t, 'Scan Kehadiran') === 0) {
                            $scan_index = $idx;
                            break;
                        }
                    }
                    if ($scan_index !== null) {
                        $scan_item = $item['submenu'][$scan_index];
                        array_splice($item['submenu'], $scan_index, 1);
                        array_unshift($item['submenu'], $scan_item);
                    }
                }
                $middle[] = $item;
            }
        }
        
        // No auto-sorting for middle items (revert to original order)
        
        // Reconstruct
        $new_items = [];
        if ($dashboard) $new_items[] = $dashboard;
        foreach ($middle as $m) $new_items[] = $m;
        if ($logout) $new_items[] = $logout;
        
        $items = $new_items;
    }
}

// Menu anggota ekskul dinamis mengikuti tb_ekstrakurikuler (selain Pramuka)
if (!function_exists('build_ekskul_anggota_menu')) {
    function build_ekskul_anggota_menu($pdo, string $session_suffix = ''): array {
        $items = [];
        $rows = [];
        try {
            if ($pdo instanceof PDO) {
                $rows = $pdo->query("SELECT id_ekstrakurikuler, nama_ekstrakurikuler FROM tb_ekstrakurikuler WHERE LOWER(nama_ekstrakurikuler) NOT LIKE '%pramuka%' ORDER BY nama_ekstrakurikuler ASC")->fetchAll(PDO::FETCH_ASSOC);
            }
        } catch (Exception $e) {
            $rows = [];
        }
        $cur_page = basename($_SERVER['PHP_SELF'] ?? '');
        $cur_ekskul = isset($_GET['ekskul']) ? (int)$_GET['ekskul'] : 0;
        $legacy_page = $cur_page === 'data_anggota_pencak_silat.php' ? 'pencak silat' : ($cur_page === 'data_anggota_rebana.php' ? 'rebana' : '');
        foreach ((array)$rows as $r) {
            $eid = (int)($r['id_ekstrakurikuler'] ?? 0);
            $nm = trim((string)($r['nama_ekstrakurikuler'] ?? ''));
            if ($nm === '') continue;
            $q = 'ekskul=' . $eid . ($session_suffix !== '' ? '&session_type=' . $session_suffix : '');
            $active_anggota = ($cur_page === 'data_anggota_ekskul.php' && $cur_ekskul === $eid)
                || ($legacy_page !== '' && strtolower($nm) === $legacy_page);
            $items[] = ['title' => 'Data Anggota ' . $nm, 'url' => '../admin/data_anggota_ekskul.php?' . $q, 'active' => $active_anggota];
            $items[] = [
                'title' => 'Kehadiran ' . $nm,
                'url' => '../admin/kehadiran_ekstra.php?' . $q,
                'active' => $cur_page === 'kehadiran_ekstra.php' && $cur_ekskul === $eid,
            ];
            $items[] = [
                'title' => 'Rekap ' . $nm,
                'url' => '../admin/rekap_kehadiran_ekstra.php?' . $q,
                'active' => $cur_page === 'rekap_kehadiran_ekstra.php' && $cur_ekskul === $eid,
            ];
        }
        return $items;
    }
}

// Urutkan submenu ekstrakurikuler sesuai abjad agar rapi
if (!function_exists('sort_ekskul_submenu_by_title')) {
    function sort_ekskul_submenu_by_title(array $items): array {
        usort($items, static function ($a, $b) {
            return strcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
        });
        return $items;
    }
}

$forum_unread_list = (isset($pdo) && $pdo && function_exists('get_forum_notifications')) ? get_forum_notifications($pdo, 15) : [];
$forum_new_count = (isset($pdo) && $pdo && function_exists('get_forum_new_count')) ? get_forum_new_count($pdo) : 0;
$forum_badge = $forum_new_count > 0 ? ($forum_new_count > 99 ? '99+' : $forum_new_count) : null;

$diskusi_unread_list = (isset($pdo) && $pdo && function_exists('get_diskusi_notifications')) ? get_diskusi_notifications($pdo, 15) : [];
$diskusi_new_count = (isset($pdo) && $pdo && function_exists('get_diskusi_new_count')) ? get_diskusi_new_count($pdo) : 0;
$diskusi_badge = $diskusi_new_count > 0 ? ($diskusi_new_count > 99 ? '99+' : $diskusi_new_count) : null;

switch ($user_level) {
    case 'admin':
        $agenda_submenu_admin = [
            ['title' => 'Data Agenda', 'url' => '../kepala/data_agenda.php?session_type=admin', 'active' => $current_page === 'data_agenda.php'],
            ['title' => 'Agenda Kepala', 'url' => '../kepala/agenda_kepala.php?session_type=admin', 'active' => $current_page === 'agenda_kepala.php'],
            ['title' => 'Jenis Rapat', 'url' => '../kepala/jenis_rapat.php?session_type=admin', 'active' => $current_page === 'jenis_rapat.php'],
            ['title' => 'Rapat', 'url' => '../kepala/rapat.php?session_type=admin', 'active' => $current_page === 'rapat.php'],
        ];
        $supervisi_submenu_admin = [
            ['title' => 'Dashboard Supervisi', 'url' => '../kepala/dashboard_supervisi.php?session_type=admin', 'active' => $current_page === 'dashboard_supervisi.php'],
            ['title' => 'Program Supervisi', 'url' => '../kepala/program_supervisi.php?session_type=admin', 'active' => $current_page === 'program_supervisi.php'],
            ['title' => 'Sasaran Supervisi', 'url' => '../kepala/sasaran_supervisi.php?session_type=admin', 'active' => $current_page === 'sasaran_supervisi.php'],
            ['title' => 'Jadwal Supervisi', 'url' => '../kepala/jadwal_supervisi.php?session_type=admin', 'active' => $current_page === 'jadwal_supervisi.php'],
            ['title' => 'Daftar Instrumen', 'url' => '../kepala/instrumen_supervisi.php?session_type=admin', 'active' => $current_page === 'instrumen_supervisi.php'],
            ['title' => 'Komponen Instrumen', 'url' => '../kepala/komponen_instrumen.php?session_type=admin', 'active' => $current_page === 'komponen_instrumen.php'],
            ['title' => 'Master Supervisi', 'url' => '../admin/master_supervisi.php', 'active' => $current_page === 'master_supervisi.php'],
            ['title' => 'Data Monitoring', 'url' => '../kepala/data_monitoring.php?session_type=admin', 'active' => $current_page === 'data_monitoring.php'],
            ['title' => 'Indikator Penilaian', 'url' => '../kepala/indikator_instrumen.php?session_type=admin', 'active' => $current_page === 'indikator_instrumen.php'],
            ['title' => 'Supervisi Administrasi', 'url' => '../kepala/supervisi_administrasi.php?session_type=admin', 'active' => $current_page === 'supervisi_administrasi.php'],
            ['title' => 'Supervisi Akademik', 'url' => '../kepala/supervisi_akademik.php?session_type=admin', 'active' => $current_page === 'supervisi_akademik.php'],
            ['title' => 'Supervisi Manajerial', 'url' => '../kepala/supervisi_manajerial.php?session_type=admin', 'active' => $current_page === 'supervisi_manajerial.php'],
            ['title' => 'Hasil Supervisi', 'url' => '../kepala/hasil_supervisi.php?session_type=admin', 'active' => $current_page === 'hasil_supervisi.php'],
            ['title' => 'Tindak Lanjut Supervisi', 'url' => '../kepala/tindak_lanjut.php?session_type=admin', 'active' => $is_kepala_tl_page],
            ['title' => 'Monitoring Tindak Lanjut', 'url' => '../kepala/monitoring_tindak_lanjut.php?session_type=admin', 'active' => $current_page === 'monitoring_tindak_lanjut.php'],
            ['title' => 'Rekapitulasi Supervisi', 'url' => '../kepala/rekapitulasi_supervisi.php?session_type=admin', 'active' => $current_page === 'rekapitulasi_supervisi.php'],
            ['title' => 'Laporan Supervisi', 'url' => '../kepala/laporan_supervisi.php?session_type=admin', 'active' => $current_page === 'laporan_supervisi.php'],
            ['title' => 'Arsip/Bukti Supervisi', 'url' => '../kepala/arsip_supervisi.php?session_type=admin', 'active' => $current_page === 'arsip_supervisi.php'],
        ];
        $absensi_submenu_admin = [
            ['title' => 'Scan Kehadiran', 'url' => '../admin/scan_qr.php', 'active' => $current_page === 'scan_qr.php'],
            ['title' => 'Kehadiran Guru', 'url' => '../admin/absensi_guru.php', 'active' => $current_page === 'absensi_guru.php'],
            ['title' => 'Kehadiran Les Guru', 'url' => '../admin/absensi_les_guru.php', 'active' => $current_page === 'absensi_les_guru.php'],
            ['title' => 'Kehadiran Les Siswa', 'url' => '../admin/absensi_les_siswa.php', 'active' => $current_page === 'absensi_les_siswa.php'],
            ['title' => 'Kehadiran Sholat Berjamaah', 'url' => '../admin/sholat_berjamaah.php', 'active' => $current_page === 'sholat_berjamaah.php'],
            ['title' => 'Kehadiran Sholat Dhuha', 'url' => '../admin/sholat_dhuha.php', 'active' => $current_page === 'sholat_dhuha.php'],
            ['title' => 'Kehadiran Siswa', 'url' => '../admin/absensi_harian.php', 'active' => $current_page === 'absensi_harian.php'],
            ['title' => 'Rekap Kehadiran Guru', 'url' => '../admin/rekap_absensi_guru.php', 'active' => $current_page === 'rekap_absensi_guru.php'],
            ['title' => 'Rekap Kehadiran Les', 'url' => '../admin/rekap_absensi_les_siswa.php', 'active' => $current_page === 'rekap_absensi_les_siswa.php'],
            ['title' => 'Rekap Kehadiran Les Guru', 'url' => '../admin/rekap_absensi_les_guru.php', 'active' => $current_page === 'rekap_absensi_les_guru.php'],
            ['title' => 'Rekap Kehadiran Siswa', 'url' => '../admin/rekap_absensi.php', 'active' => $current_page === 'rekap_absensi.php'],
            ['title' => 'Rekap Sholat Berjamaah', 'url' => '../admin/rekap_sholat.php', 'active' => $current_page === 'rekap_sholat.php'],
            ['title' => 'Rekap Sholat Dhuha', 'url' => '../admin/rekap_sholat_dhuha.php', 'active' => $current_page === 'rekap_sholat_dhuha.php']
        ];

        $ekstrakurikuler_submenu_admin = sort_ekskul_submenu_by_title([
            ['title' => 'Data Ekstrakurikuler', 'url' => '../admin/data_ekstrakurikuler.php', 'active' => $current_page === 'data_ekstrakurikuler.php'],
            ['title' => 'Data Pembina Ekstra', 'url' => '../admin/data_pembina_ekstrakurikuler.php', 'active' => $current_page === 'data_pembina_ekstrakurikuler.php'],
            ...build_ekskul_anggota_menu($pdo ?? null),
        ]);

        $pramuka_submenu_admin = [
            ['title' => 'Data Tingkat Pramuka', 'url' => '../admin/data_tingkat_barung.php', 'active' => $current_page === 'data_tingkat_barung.php'],
            ['title' => 'Data Pembina Pramuka', 'url' => '../admin/data_pembina_pramuka.php', 'active' => $current_page === 'data_pembina_pramuka.php'],
            ['title' => 'Data Anggota Pramuka', 'url' => '../admin/data_barung.php', 'active' => $current_page === 'data_barung.php'],
            ['title' => 'Kehadiran Latihan', 'url' => '../admin/absensi_latihan_pramuka.php', 'active' => $current_page === 'absensi_latihan_pramuka.php'],
            ['title' => 'Rekap Kehadiran Latihan', 'url' => '../admin/rekap_absensi_latihan_pramuka.php', 'active' => $current_page === 'rekap_absensi_latihan_pramuka.php'],
            ['title' => 'Syarat Kecakapan Umum', 'url' => '../admin/syarat_kecakapan_umum.php', 'active' => $current_page === 'syarat_kecakapan_umum.php'],
            ['title' => 'Pengaturan Cetak Suket', 'url' => '../admin/pengaturan_cetak_suket.php', 'active' => $current_page === 'pengaturan_cetak_suket.php'],
            ['title' => 'Surat Keterangan', 'url' => '../admin/surat_keterangan.php', 'active' => $current_page === 'surat_keterangan.php'],
        ];

        $master_data_submenu = [
            ['title' => 'Komite Madrasah', 'url' => '../admin/komite_madrasah.php', 'active' => $current_page === 'komite_madrasah.php'],
            ['title' => 'Data Guru', 'url' => '../admin/data_guru.php', 'active' => $current_page === 'data_guru.php'],
            ['title' => 'Data Jabatan', 'url' => '../admin/data_jabatan.php', 'active' => $current_page === 'data_jabatan.php'],
            ['title' => 'Data Kelas', 'url' => '../admin/data_kelas.php', 'active' => $current_page === 'data_kelas.php'],
            ['title' => 'Data Siswa', 'url' => '../admin/data_siswa.php', 'active' => $current_page === 'data_siswa.php'],
            ['title' => 'Data Peserta Ujian', 'url' => '../admin/data_peserta_ujian.php', 'active' => $current_page === 'data_peserta_ujian.php'],
            ['title' => 'Data Prestasi Siswa', 'url' => '../admin/data_prestasi_siswa.php', 'active' => $current_page === 'data_prestasi_siswa.php'],
            ['title' => 'Data Siswa Baru', 'url' => '../admin/siswa_baru.php', 'active' => $current_page === 'siswa_baru.php'],
            ['title' => 'Data Alumni', 'url' => '../admin/data_alumni.php', 'active' => $current_page === 'data_alumni.php'],
            ['title' => 'Data Nilai Ujian', 'url' => '../admin/data_nilai_ujian.php', 'active' => $current_page === 'data_nilai_ujian.php'],
            ['title' => 'Mata Pelajaran', 'url' => '../admin/mata_pelajaran.php', 'active' => $current_page === 'mata_pelajaran.php'],
            ['title' => 'Jam Mengajar', 'url' => '../admin/jam_mengajar.php', 'active' => $current_page === 'jam_mengajar.php'],
            ['title' => 'Kenaikan Kelas', 'url' => '../admin/kenaikan_kelas.php', 'active' => $current_page === 'kenaikan_kelas.php'],
            ['title' => 'Kalender Pendidikan', 'url' => '../admin/kalender_pendidikan.php', 'active' => $current_page === 'kalender_pendidikan.php']
        ];

        // Urutkan submenu Master Data admin secara ascending
        usort($master_data_submenu, static function ($a, $b) {
            return strcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
        });

        $surat_counts_admin = function_exists('get_sims_surat_counts') ? get_sims_surat_counts() : ['masuk' => 0, 'keluar' => 0, 'keputusan' => 0, 'total' => 0];
        $surat_submenu_admin = [
            ['title' => 'Surat Masuk', 'url' => '../admin/surat_masuk.php', 'active' => $current_page === 'surat_masuk.php', 'badge' => $surat_counts_admin['masuk'] > 0 ? $surat_counts_admin['masuk'] : null],
            ['title' => 'Surat Keluar', 'url' => '../admin/surat_keluar.php', 'active' => $current_page === 'surat_keluar.php', 'badge' => $surat_counts_admin['keluar'] > 0 ? $surat_counts_admin['keluar'] : null],
            ['title' => 'Surat Keputusan', 'url' => '../admin/surat_keputusan.php', 'active' => $current_page === 'surat_keputusan.php', 'badge' => $surat_counts_admin['keputusan'] > 0 ? $surat_counts_admin['keputusan'] : null],
        ];

        $pembelajaran_submenu_admin = [
            ['title' => 'Bahan Ajar', 'url' => '../guru/bahan_ajar.php?session_type=admin', 'active' => $current_page === 'bahan_ajar.php'],
            ['title' => 'Data Buku Ajar', 'url' => '../guru/buku_ajar.php?session_type=admin', 'active' => $current_page === 'buku_ajar.php'],
            ['title' => 'Bank Soal', 'url' => '../guru/bank_soal.php?session_type=admin', 'active' => in_array($current_page, ['bank_soal.php', 'preview_bank_soal.php'])],
            ['title' => 'Catatan Perkembangan', 'url' => '../guru/catatan_perkembangan.php?session_type=admin', 'active' => $current_page === 'catatan_perkembangan.php'],
            ['title' => 'Data Perkembangan', 'url' => '../guru/data_perkembangan.php?session_type=admin', 'active' => $current_page === 'data_perkembangan.php'],
            ['title' => 'Komunikasi Kelas', 'url' => '../guru/komunikasi_kelas.php?session_type=admin', 'active' => $current_page === 'komunikasi_kelas.php'],
            ['title' => 'Perangkat Pembelajaran', 'url' => '../guru/perangkat_pembelajaran.php?session_type=admin', 'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php'])],
            ['title' => 'Tugas Siswa', 'url' => '../guru/tugas.php?session_type=admin', 'active' => in_array($current_page, ['tugas.php', 'detail_tugas.php'])],
            ['title' => 'Jurnal Mengajar', 'url' => '../admin/jurnal_mengajar.php?session_type=admin', 'active' => $current_page === 'jurnal_mengajar.php'],
            ['title' => 'Jurnal Les', 'url' => '../admin/jurnal_les.php?session_type=admin', 'active' => $current_page === 'jurnal_les.php'],
        ];
        usort($pembelajaran_submenu_admin, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });
        usort($pembelajaran_submenu_admin, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $pengelolaan_kelas_submenu_admin = [
            ['title' => 'Agenda Kelas', 'url' => '../wali/agenda_kelas.php?session_type=admin', 'active' => $current_page === 'agenda_kelas.php'],
            ['title' => 'Data Konseling', 'url' => '../wali/data_konseling.php?session_type=admin', 'active' => $current_page === 'data_konseling.php'],
            ['title' => 'Data Pelanggaran', 'url' => '../wali/data_pelanggaran.php?session_type=admin', 'active' => $current_page === 'data_pelanggaran.php'],
            ['title' => 'Data Pembinaan', 'url' => '../wali/data_pembinaan.php?session_type=admin', 'active' => $current_page === 'data_pembinaan.php'],
            ['title' => 'Data Tindak Lanjut', 'url' => '../wali/data_tindak_lanjut.php?session_type=admin', 'active' => $current_page === 'data_tindak_lanjut.php'],
            ['title' => 'Jadwal Piket', 'url' => '../wali/jadwal_piket_kelas.php?session_type=admin', 'active' => $current_page === 'jadwal_piket_kelas.php'],
            ['title' => 'Kelompok Belajar', 'url' => '../guru/kelompok_belajar.php?session_type=admin', 'active' => $current_page === 'kelompok_belajar.php'],
            ['title' => 'Komunikasi Orang Tua', 'url' => '../wali/komunikasi_ortu.php?session_type=admin', 'active' => $current_page === 'komunikasi_ortu.php'],
            ['title' => 'Konseling Siswa', 'url' => '../wali/konseling_awal.php?session_type=admin', 'active' => $current_page === 'konseling_awal.php'],
            ['title' => 'Pelanggaran Siswa', 'url' => '../wali/pelanggaran_siswa.php?session_type=admin', 'active' => $current_page === 'pelanggaran_siswa.php'],
            ['title' => 'Pembinaan Siswa', 'url' => '../wali/pembinaan_siswa.php?session_type=admin', 'active' => $current_page === 'pembinaan_siswa.php'],
            ['title' => 'Tindak Lanjut Pembinaan', 'url' => '../wali/tindak_lanjut.php?session_type=admin', 'active' => $is_wali_tl_page],
            ['title' => 'Projek / Kokurikuler', 'url' => '../wali/projek_kokurikuler.php?session_type=admin', 'active' => $current_page === 'projek_kokurikuler.php'],
            ['title' => 'Data Projek Kokurikuler', 'url' => '../wali/data_projek.php?session_type=admin', 'active' => $current_page === 'data_projek.php'],
            ['title' => 'Struktur Kelas', 'url' => '../admin/struktur_kelas.php', 'active' => $current_page === 'struktur_kelas.php'],
        ];

        $is_pembayaran_path_admin = strpos(str_replace('\\', '/', $current_uri), '/pembayaran/') !== false;
        $pembayaran_submenu_admin = [
            ['title' => 'Ringkasan', 'url' => '../pembayaran/index.php?session_type=admin', 'active' => $is_pembayaran_path_admin && $current_page === 'index.php'],
            ['title' => 'Jenis Bayar', 'url' => '../pembayaran/jenis_bayar.php?session_type=admin', 'active' => $is_pembayaran_path_admin && $current_page === 'jenis_bayar.php'],
            ['title' => 'Transaksi', 'url' => '../pembayaran/transaksi.php?session_type=admin', 'active' => $is_pembayaran_path_admin && $current_page === 'transaksi.php'],
            ['title' => 'Riwayat Transaksi', 'url' => '../pembayaran/riwayat.php?session_type=admin', 'active' => $is_pembayaran_path_admin && $current_page === 'riwayat.php'],
            ['title' => 'Tagihan', 'url' => '../pembayaran/tagihan.php?session_type=admin', 'active' => $is_pembayaran_path_admin && $current_page === 'tagihan.php'],
            ['title' => 'Laporan', 'url' => '../pembayaran/laporan.php?session_type=admin', 'active' => $is_pembayaran_path_admin && $current_page === 'laporan.php'],
        ];

        $menu_items = [
            [
                'title' => 'Dashboard',
                'icon' => 'fas fa-fire',
                'url' => '../admin/dashboard.php',
                'active' => $current_page === 'dashboard.php'
            ],
            [
                'title' => 'Pembelajaran',
                'icon' => 'fas fa-chalkboard-teacher',
                'submenu' => $pembelajaran_submenu_admin,
                'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php', 'tugas.php', 'detail_tugas.php', 'bank_soal.php', 'preview_bank_soal.php', 'bahan_ajar.php', 'catatan_perkembangan.php', 'data_perkembangan.php', 'komunikasi_kelas.php'])
            ],
            [
                'title' => 'Pengelolaan Kelas',
                'icon' => 'fas fa-user-graduate',
                'submenu' => $pengelolaan_kelas_submenu_admin,
                'active' => (in_array($current_page, ['pembinaan_siswa.php', 'data_pembinaan.php', 'pelanggaran_siswa.php', 'data_pelanggaran.php', 'konseling_awal.php', 'data_konseling.php', 'data_tindak_lanjut.php', 'komunikasi_ortu.php', 'agenda_kelas.php', 'jadwal_piket_kelas.php', 'projek_kokurikuler.php', 'data_projek.php', 'struktur_kelas.php', 'kelompok_belajar.php']) || $is_wali_tl_page)
            ],
            [
                'title' => 'Master Data',
                'icon' => 'fas fa-database',
                'submenu' => $master_data_submenu,
                'active' => in_array($current_page, ['data_guru.php', 'data_kelas.php', 'data_siswa.php', 'data_peserta_ujian.php', 'siswa_baru.php', 'data_alumni.php', 'data_nilai_ujian.php', 'mata_pelajaran.php', 'jam_mengajar.php', 'kenaikan_kelas.php', 'kalender_pendidikan.php', 'data_prestasi_siswa.php', 'komite_madrasah.php'])
            ],
            [
                'title' => 'Kehadiran',
                'icon' => 'fas fa-calendar-check',
                'submenu' => $absensi_submenu_admin,
                'active' => in_array($current_page, ['scan_qr.php', 'absensi_guru.php', 'rekap_absensi_guru.php', 'absensi_harian.php', 'absensi_les_siswa.php', 'rekap_absensi.php', 'rekap_absensi_les_siswa.php', 'sholat_berjamaah.php', 'rekap_sholat.php', 'sholat_dhuha.php', 'rekap_sholat_dhuha.php', 'absensi_les_guru.php', 'rekap_absensi_les_guru.php'])
            ],
            [
                'title' => 'Ekstrakurikuler',
                'icon' => 'fas fa-users',
                'submenu' => $ekstrakurikuler_submenu_admin,
                'active' => in_array($current_page, ['data_ekstrakurikuler.php', 'data_pembina_ekstrakurikuler.php', 'data_anggota_ekskul.php', 'data_anggota_pencak_silat.php', 'data_anggota_rebana.php']) || $is_ekskul_kehadiran_page
            ],
            [
                'title' => 'Pramuka',
                'icon' => 'fas fa-campground',
                'submenu' => $pramuka_submenu_admin,
                'active' => in_array($current_page, ['data_tingkat_barung.php', 'data_pembina_pramuka.php', 'data_barung.php', 'absensi_latihan_pramuka.php', 'rekap_absensi_latihan_pramuka.php', 'syarat_kecakapan_umum.php', 'pengaturan_cetak_suket.php', 'surat_keterangan.php'])
            ],
            [
                'title' => 'Surat-Surat',
                'icon' => 'fas fa-envelope-open-text',
                'badge' => $surat_counts_admin['total'] > 0 ? $surat_counts_admin['total'] : null,
                'submenu' => $surat_submenu_admin,
                'active' => in_array($current_page, ['surat_masuk.php', 'surat_keluar.php', 'surat_keputusan.php'])
            ],
            [
                'title' => 'Jadwal',
                'icon' => 'fas fa-calendar-alt',
                'submenu' => [
                    ['title' => 'Jadwal Reguler', 'url' => '../admin/jadwal_reguler.php', 'active' => $current_page === 'jadwal_reguler.php'],
                    ['title' => 'Jadwal Ramadhan', 'url' => '../admin/jadwal_ramadhan.php', 'active' => $current_page === 'jadwal_ramadhan.php'],
                    ['title' => 'Jadwal Les', 'url' => '../admin/jadwal_les.php', 'active' => $current_page === 'jadwal_les.php'],
                    ['title' => 'Jadwal Imam Dhuha', 'url' => '../admin/jadwal_imam.php', 'active' => $current_page === 'jadwal_imam.php'],
                    ['title' => 'Jadwal Seragam Guru', 'url' => '../admin/jadwal_seragam.php', 'active' => $current_page === 'jadwal_seragam.php'],
                    ['title' => 'Jadwal Seragam Siswa', 'url' => '../admin/jadwal_seragam_siswa.php', 'active' => $current_page === 'jadwal_seragam_siswa.php'],
                    ['title' => 'Jadwal Guru Piket', 'url' => '../admin/jadwal_piket.php', 'active' => $current_page === 'jadwal_piket.php'],
                    ['title' => 'Jadwal Pembina Upacara', 'url' => '../admin/jadwal_pembina_upacara.php', 'active' => $current_page === 'jadwal_pembina_upacara.php']
                ],
                'active' => in_array($current_page, ['jadwal_reguler.php', 'jadwal_ramadhan.php', 'jadwal_les.php', 'jadwal_imam.php', 'jadwal_seragam.php', 'jadwal_seragam_siswa.php', 'jadwal_piket.php', 'jadwal_pembina_upacara.php'])
            ],

            [
                'title' => 'Inventaris',
                'icon' => 'fas fa-boxes',
                'submenu' => [
                    ['title' => 'Kategori Inventaris', 'url' => '../admin/kategori_inventaris.php', 'active' => $current_page === 'kategori_inventaris.php'],
                    ['title' => 'Data Inventaris Sarpras', 'url' => '../admin/data_inventaris.php', 'active' => $current_page === 'data_inventaris.php']
                ],
                'active' => in_array($current_page, ['kategori_inventaris.php', 'data_inventaris.php'])
            ],
            [
                'title' => 'Keuangan',
                'icon' => 'fas fa-money-bill-wave',
                'submenu' => [
                    ['title' => 'Kategori Anggaran', 'url' => '../admin/kategori_anggaran.php?session_type=admin', 'active' => $current_page === 'kategori_anggaran.php'],
                    ['title' => 'RAB Madrasah', 'url' => '../admin/rab_madrasah.php?session_type=admin', 'active' => $current_page === 'rab_madrasah.php'],
                    ['title' => 'RAB Ekstrakurikuler', 'url' => '../admin/rab_ekstrakurikuler.php?session_type=admin', 'active' => $current_page === 'rab_ekstrakurikuler.php'],
                    ['title' => 'RAB Ujian', 'url' => '../admin/rab_ujian.php?session_type=admin', 'active' => $current_page === 'rab_ujian.php']
                ],
                'active' => in_array($current_page, ['kategori_anggaran.php', 'rab_madrasah.php', 'rab_ekstrakurikuler.php', 'rab_ujian.php'])
            ],
            [
                'title' => 'Pembayaran Siswa',
                'icon' => 'fas fa-wallet',
                'submenu' => $pembayaran_submenu_admin,
                'active' => $is_pembayaran_path_admin
            ],
            [
                'title' => 'Tabungan',
                'icon' => 'fas fa-piggy-bank',
                'submenu' => [
                    ['title' => 'Ringkasan Tabungan', 'url' => '../bendahara/tabungan_ringkasan.php?session_type=admin', 'active' => $current_page === 'tabungan_ringkasan.php' && $current_dir === 'bendahara'],
                    ['title' => 'Setoran', 'url' => '../bendahara/tabungan_setor.php?session_type=admin', 'active' => $current_page === 'tabungan_setor.php' && $current_dir === 'bendahara'],
                    ['title' => 'Penarikan', 'url' => '../bendahara/tabungan_tarik.php?session_type=admin', 'active' => $current_page === 'tabungan_tarik.php' && $current_dir === 'bendahara'],
                    ['title' => 'Info Kas', 'url' => '../bendahara/tabungan_kas.php?session_type=admin', 'active' => $current_page === 'tabungan_kas.php' && $current_dir === 'bendahara'],
                    ['title' => 'Data Tabungan', 'url' => '../bendahara/tabungan_data.php?session_type=admin', 'active' => $current_page === 'tabungan_data.php' && $current_dir === 'bendahara'],
                    ['title' => 'Laporan Tabungan', 'url' => '../bendahara/tabungan_laporan.php?session_type=admin', 'active' => $current_page === 'tabungan_laporan.php' && $current_dir === 'bendahara'],
                    ['title' => 'Riwayat Transaksi', 'url' => '../bendahara/tabungan_riwayat.php?session_type=admin', 'active' => $current_page === 'tabungan_riwayat.php' && $current_dir === 'bendahara'],
                ],
                'active' => $current_dir === 'bendahara' && in_array($current_page, ['tabungan_ringkasan.php', 'tabungan_setor.php', 'tabungan_tarik.php', 'tabungan_kas.php', 'tabungan_data.php', 'tabungan_laporan.php', 'tabungan_riwayat.php'], true)
            ],
            [
                'title' => 'Gaji Guru',
                'icon' => 'fas fa-money-bill-wave',
                'submenu' => [
                    ['title' => 'Ringkasan Gaji', 'url' => '../bendahara/gaji_ringkasan.php?session_type=admin', 'active' => $current_page === 'gaji_ringkasan.php'],
                    ['title' => 'Gaji Pokok', 'url' => '../bendahara/gaji_pokok.php?session_type=admin', 'active' => $current_page === 'gaji_pokok.php'],
                    ['title' => 'Tunjangan', 'url' => '../bendahara/gaji_tunjangan.php?session_type=admin', 'active' => in_array($current_page, ['gaji_tunjangan.php', 'gaji_tunjangan_detail.php'], true)],
                    ['title' => 'Potongan', 'url' => '../bendahara/gaji_potongan.php?session_type=admin', 'active' => in_array($current_page, ['gaji_potongan.php', 'gaji_potongan_detail.php'], true)],
                    ['title' => 'Legger Gaji', 'url' => '../bendahara/gaji_legger.php?session_type=admin', 'active' => $current_page === 'gaji_legger.php'],
                    ['title' => 'Pengaturan Gaji', 'url' => '../bendahara/gaji_pengaturan.php?session_type=admin', 'active' => $current_page === 'gaji_pengaturan.php'],
                ],
                'active' => in_array($current_page, ['gaji_ringkasan.php', 'gaji_pokok.php', 'gaji_tunjangan.php', 'gaji_tunjangan_detail.php', 'gaji_potongan.php', 'gaji_potongan_detail.php', 'gaji_legger.php', 'gaji_pengaturan.php'], true)
            ],
            [
                'title' => 'Honor & Insentif',
                'icon' => 'fas fa-award',
                'submenu' => [
                    ['title' => 'Data Ekstrakurikuler', 'url' => '../bendahara/gaji_ekstrakurikuler.php?session_type=admin', 'active' => $current_page === 'gaji_ekstrakurikuler.php'],
                    ['title' => 'Data Pembina', 'url' => '../bendahara/gaji_pembina.php?session_type=admin', 'active' => $current_page === 'gaji_pembina.php'],
                    ['title' => 'Honor', 'url' => '../bendahara/gaji_honor.php?session_type=admin', 'active' => $current_page === 'gaji_honor.php'],
                    ['title' => 'Legger Honor', 'url' => '../bendahara/gaji_legger_honor.php?session_type=admin', 'active' => $current_page === 'gaji_legger_honor.php'],
                    ['title' => 'Insentif', 'url' => '../bendahara/gaji_insentif.php?session_type=admin', 'active' => $current_page === 'gaji_insentif.php'],
                ],
                'active' => in_array($current_page, ['gaji_insentif.php', 'gaji_ekstrakurikuler.php', 'gaji_pembina.php', 'gaji_honor.php', 'gaji_legger_honor.php'], true)
            ],
            [
                'title' => 'Nilai Siswa',
                'icon' => 'fas fa-chart-bar',
                'submenu' => [
                    ['title' => 'Nilai Harian', 'url' => '../guru/nilai_harian.php', 'active' => $current_page === 'nilai_harian.php'],
                    ['title' => 'Nilai Tengah Semester', 'url' => '../guru/nilai_uts.php', 'active' => $current_page === 'nilai_uts.php'],
                    ['title' => 'Nilai Akhir Semester', 'url' => '../guru/nilai_uas.php', 'active' => $current_page === 'nilai_uas.php'],
                    ['title' => 'Nilai Akhir Tahun', 'url' => '../guru/nilai_pat.php', 'active' => $current_page === 'nilai_pat.php'],
                    ['title' => 'Nilai Kokurikuler', 'url' => '../guru/nilai_kokurikuler.php', 'active' => $current_page === 'nilai_kokurikuler.php'],
                    ['title' => 'Nilai Pra Ujian', 'url' => '../guru/nilai_pra_ujian.php', 'active' => $current_page === 'nilai_pra_ujian.php'],
                    ['title' => 'Nilai Ujian', 'url' => '../guru/nilai_ujian.php', 'active' => $nilai_ujian_biasa_menu_active],
                    ['title' => 'Nilai Ujian Praktik', 'url' => '../guru/nilai_ujian.php?nilai_mode=praktik', 'active' => $nilai_ujian_praktik_menu_active],
                    ['title' => 'Rekap Nilai', 'url' => '../guru/rekap_nilai.php', 'active' => $current_page === 'rekap_nilai.php']
                ],
                'active' => in_array($current_page, ['nilai_harian.php', 'nilai_uts.php', 'nilai_uas.php', 'nilai_pat.php', 'nilai_kokurikuler.php', 'nilai_pra_ujian.php', 'nilai_ujian.php', 'rekap_nilai.php'])
            ],
            [
                'title' => 'Remidial',
                'icon' => 'fas fa-graduation-cap',
                'submenu' => [
                    ['title' => 'Program Remidi', 'url' => '../admin/program_remidi.php', 'active' => $current_page === 'program_remidi.php'],
                    ['title' => 'Program Pengayaan', 'url' => '../admin/program_pengayaan.php', 'active' => $current_page === 'program_pengayaan.php']
                ],
                'active' => in_array($current_page, ['program_remidi.php', 'program_pengayaan.php'])
            ],
            [
                'title' => 'Supervisi',
                'icon' => 'fas fa-clipboard-check',
                'submenu' => $supervisi_submenu_admin,
                'active' => (in_array($current_page, ['dashboard_supervisi.php', 'program_supervisi.php', 'sasaran_supervisi.php', 'jadwal_supervisi.php', 'instrumen_supervisi.php', 'komponen_instrumen.php', 'indikator_instrumen.php', 'supervisi_administrasi.php', 'supervisi_akademik.php', 'supervisi_manajerial.php', 'hasil_supervisi.php', 'hasil_supervisi_detail.php', 'monitoring_tindak_lanjut.php', 'data_monitoring.php', 'rekapitulasi_supervisi.php', 'laporan_supervisi.php', 'arsip_supervisi.php', 'pengaturan_laporan_supervisi.php', 'master_supervisi.php']) || $is_kepala_tl_page)
            ],
            [
                'title' => 'Agenda',
                'icon' => 'fas fa-calendar-check',
                'submenu' => $agenda_submenu_admin,
                'active' => in_array($current_page, ['data_agenda.php', 'agenda_kepala.php', 'jenis_rapat.php', 'rapat.php'])
            ],
            [
                'title' => 'Program Kerja',
                'icon' => 'fas fa-tasks',
                'submenu' => [
                    ['title' => 'Komponen Program Kerja', 'url' => '../kepala/komponen_program_kerja.php?session_type=admin', 'active' => $current_page === 'komponen_program_kerja.php'],
                    ['title' => 'Program Kerja Tahunan', 'url' => '../kepala/program_kerja.php?session_type=admin', 'active' => $current_page === 'program_kerja.php'],
                    ['title' => 'RKJM', 'url' => '../kepala/rkjm.php', 'active' => in_array($current_page, ['rkjm.php', 'cetak_rkjm.php'], true)],
                    ['title' => 'Kelola Template RKJM', 'url' => '../kepala/rkjm_template.php', 'active' => $current_page === 'rkjm_template.php'],
                    ['title' => 'RKT', 'url' => '../kepala/rkt.php', 'active' => in_array($current_page, ['rkt.php', 'cetak_rkt.php'], true)],
                    ['title' => 'Kelola Template RKT', 'url' => '../kepala/rkt_template.php', 'active' => $current_page === 'rkt_template.php'],
                    ['title' => 'Laporan Program Kerja', 'url' => '../kepala/laporan_program_kerja.php?session_type=admin', 'active' => $current_page === 'laporan_program_kerja.php'],
                ],
                'active' => in_array($current_page, ['program_kerja.php', 'komponen_program_kerja.php', 'laporan_program_kerja.php', 'rkjm.php', 'rkjm_template.php', 'cetak_rkjm.php', 'rkt.php', 'rkt_template.php', 'cetak_rkt.php'])
            ],
            [
                'title' => 'Integrasi API',
                'icon' => 'fas fa-plug',
                'url' => '../admin/pengaturan_endpoint.php',
                'active' => $current_page === 'pengaturan_endpoint.php'
            ],
            [
                'title' => 'Registry Fitur',
                'icon' => 'fas fa-cubes',
                'url' => '../admin/feature_registry.php',
                'active' => $current_page === 'feature_registry.php'
            ],
            [
                'title' => 'Update Center',
                'icon' => 'fas fa-cloud-download-alt',
                'url' => '../admin/update_center.php',
                'active' => $current_page === 'update_center.php'
            ],
            [
                'title' => 'Referensi Kurikulum',
                'icon' => 'fas fa-book-open',
                'url' => '../admin/pengaturan_kurikulum.php',
                'active' => $current_page === 'pengaturan_kurikulum.php'
            ],
            [
                'title' => 'Pengaturan',
                'icon' => 'fas fa-school',
                'submenu' => [
                    ['title' => 'Profil Madrasah', 'url' => '../admin/profil_madrasah.php', 'active' => $current_page === 'profil_madrasah.php'],
                    ['title' => 'Lisensi & Aktivasi', 'url' => '../admin/lisensi.php', 'active' => $current_page === 'lisensi.php'],
                    ['title' => 'Bantuan & Permintaan', 'url' => '../admin/bantuan.php', 'active' => $current_page === 'bantuan.php', 'badge' => $support_badge],
                ],
                'active' => in_array($current_page, ['profil_madrasah.php', 'lisensi.php', 'bantuan.php'])
            ],
            [
                'title' => 'Pengguna',
                'icon' => 'fas fa-users',
                'url' => '../admin/pengguna.php',
                'active' => $current_page === 'pengguna.php'
            ],
            [
                'title' => 'Forum Guru',
                'icon' => 'fas fa-comments',
                'url' => '../guru/forum.php?session_type=admin',
                'badge' => $forum_badge,
                'active' => $current_page === 'forum.php'
            ],
            [
                'title' => 'Backup & Restore',
                'icon' => 'fas fa-hdd',
                'url' => '../admin/backup_restore.php',
                'active' => $current_page === 'backup_restore.php'
            ],
            [
                'title' => 'Logout',
                'icon' => 'fas fa-sign-out-alt',
                'url' => '#',
                'active' => false,
                'attributes' => 'onclick="confirmLogoutInline(\'../logout.php?level=' . htmlspecialchars($user_level, ENT_QUOTES, 'UTF-8') . '\'); return false;"'
            ]
        ];
        $tail_order_admin = ['Pengaturan', 'Pengguna', 'Backup & Restore', 'Logout'];
        $menu_head_admin = [];
        $menu_mid_admin = [];
        $menu_tail_admin = [];
        foreach ($menu_items as $m) {
            $t = $m['title'] ?? '';
            if (in_array($t, ['Dashboard', 'Master Data', 'Kehadiran'], true)) $menu_head_admin[] = $m;
            elseif (in_array($t, $tail_order_admin, true)) $menu_tail_admin[] = $m;
            else $menu_mid_admin[] = $m;
        }
        usort($menu_mid_admin, function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });
        usort($menu_tail_admin, function ($a, $b) use ($tail_order_admin) {
            $pa = array_search($a['title'] ?? '', $tail_order_admin, true);
            $pb = array_search($b['title'] ?? '', $tail_order_admin, true);
            return ($pa === false ? 99 : $pa) <=> ($pb === false ? 99 : $pb);
        });
        $menu_items = array_merge($menu_head_admin, $menu_mid_admin, $menu_tail_admin);
        break;

    case 'kepala_madrasah':
        $rekap_absensi_submenu_kepala = [
            ['title' => 'Rekap Kehadiran Guru', 'url' => '../kepala/rekap_absensi_guru.php', 'active' => $current_page === 'rekap_absensi_guru.php'],
            ['title' => 'Rekap Kehadiran Les', 'url' => '../admin/rekap_absensi_les_siswa.php?session_type=kepala_madrasah', 'active' => $current_page === 'rekap_absensi_les_siswa.php'],
            ['title' => 'Rekap Kehadiran Les Guru', 'url' => '../admin/rekap_absensi_les_guru.php?session_type=kepala_madrasah', 'active' => $current_page === 'rekap_absensi_les_guru.php'],
            ['title' => 'Rekap Kehadiran Siswa', 'url' => '../kepala/rekap_absensi.php', 'active' => $current_page === 'rekap_absensi.php'],
            ['title' => 'Rekap Sholat Berjamaah', 'url' => '../kepala/rekap_sholat.php', 'active' => $current_page === 'rekap_sholat.php'],
            ['title' => 'Rekap Sholat Dhuha', 'url' => '../kepala/rekap_sholat_dhuha.php', 'active' => $current_page === 'rekap_sholat_dhuha.php']
        ];
        $ekstrakurikuler_submenu_kepala = sort_ekskul_submenu_by_title([
            ['title' => 'Data Ekstrakurikuler', 'url' => '../admin/data_ekstrakurikuler.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_ekstrakurikuler.php'],
            ['title' => 'Data Pembina Ekskul', 'url' => '../admin/data_pembina_ekstrakurikuler.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_pembina_ekstrakurikuler.php'],
            ...build_ekskul_anggota_menu($pdo ?? null, 'kepala_madrasah'),
        ]);
        $pramuka_submenu_kepala = [
            ['title' => 'Data Pembina Pramuka', 'url' => '../admin/data_pembina_pramuka.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_pembina_pramuka.php'],
            ['title' => 'Data Tingkat Pramuka', 'url' => '../admin/data_tingkat_barung.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_tingkat_barung.php'],
            ['title' => 'Data Anggota Pramuka', 'url' => '../admin/data_barung.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_barung.php'],
            ['title' => 'Rekap Kehadiran Latihan', 'url' => '../admin/rekap_absensi_latihan_pramuka.php?session_type=kepala_madrasah', 'active' => $current_page === 'rekap_absensi_latihan_pramuka.php'],
        ];

        $surat_counts_kepala = function_exists('get_sims_surat_counts') ? get_sims_surat_counts() : ['masuk' => 0, 'keluar' => 0, 'keputusan' => 0, 'total' => 0];
        $surat_submenu_kepala = [
            ['title' => 'Surat Masuk', 'url' => '../admin/surat_masuk.php?session_type=kepala_madrasah', 'active' => $current_page === 'surat_masuk.php', 'badge' => $surat_counts_kepala['masuk'] > 0 ? $surat_counts_kepala['masuk'] : null],
            ['title' => 'Surat Keluar', 'url' => '../admin/surat_keluar.php?session_type=kepala_madrasah', 'active' => $current_page === 'surat_keluar.php', 'badge' => $surat_counts_kepala['keluar'] > 0 ? $surat_counts_kepala['keluar'] : null],
            ['title' => 'Surat Keputusan', 'url' => '../admin/surat_keputusan.php?session_type=kepala_madrasah', 'active' => $current_page === 'surat_keputusan.php', 'badge' => $surat_counts_kepala['keputusan'] > 0 ? $surat_counts_kepala['keputusan'] : null],
        ];

        $pembelajaran_submenu_kepala = [
            ['title' => 'Bahan Ajar', 'url' => '../guru/bahan_ajar.php?session_type=kepala_madrasah', 'active' => $current_page === 'bahan_ajar.php'],
            ['title' => 'Data Buku Ajar', 'url' => '../guru/buku_ajar.php?session_type=kepala_madrasah', 'active' => $current_page === 'buku_ajar.php'],
            ['title' => 'Bank Soal', 'url' => '../guru/bank_soal.php?session_type=kepala_madrasah', 'active' => in_array($current_page, ['bank_soal.php', 'preview_bank_soal.php'])],
            ['title' => 'Catatan Perkembangan', 'url' => '../guru/catatan_perkembangan.php?session_type=kepala_madrasah', 'active' => $current_page === 'catatan_perkembangan.php'],
            ['title' => 'Komunikasi Kelas', 'url' => '../guru/komunikasi_kelas.php?session_type=kepala_madrasah', 'active' => $current_page === 'komunikasi_kelas.php'],
            ['title' => 'Perangkat Pembelajaran', 'url' => '../guru/perangkat_pembelajaran.php?session_type=kepala_madrasah', 'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php'])],
            ['title' => 'Tugas Siswa', 'url' => '../guru/tugas.php?session_type=kepala_madrasah', 'active' => in_array($current_page, ['tugas.php', 'detail_tugas.php'])],
            ['title' => 'Jurnal Mengajar', 'url' => '../admin/jurnal_mengajar.php?session_type=kepala_madrasah', 'active' => $current_page === 'jurnal_mengajar.php'],
            ['title' => 'Jurnal Les', 'url' => '../admin/jurnal_les.php?session_type=kepala_madrasah', 'active' => $current_page === 'jurnal_les.php'],
        ];
        usort($pembelajaran_submenu_kepala, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $pengelolaan_kelas_submenu_kepala = [
            ['title' => 'Agenda Kelas', 'url' => '../wali/agenda_kelas.php?session_type=kepala_madrasah', 'active' => $current_page === 'agenda_kelas.php'],
            ['title' => 'Jadwal Piket', 'url' => '../wali/jadwal_piket_kelas.php?session_type=kepala_madrasah', 'active' => $current_page === 'jadwal_piket_kelas.php'],
            ['title' => 'Kelompok Belajar', 'url' => '../guru/kelompok_belajar.php?session_type=kepala_madrasah', 'active' => $current_page === 'kelompok_belajar.php'],
            ['title' => 'Komunikasi Orang Tua', 'url' => '../wali/komunikasi_ortu.php?session_type=kepala_madrasah', 'active' => $current_page === 'komunikasi_ortu.php'],
            ['title' => 'Konseling Siswa', 'url' => '../wali/konseling_awal.php?session_type=kepala_madrasah', 'active' => $current_page === 'konseling_awal.php'],
            ['title' => 'Pelanggaran Siswa', 'url' => '../wali/pelanggaran_siswa.php?session_type=kepala_madrasah', 'active' => $current_page === 'pelanggaran_siswa.php'],
            ['title' => 'Pembinaan Siswa', 'url' => '../wali/pembinaan_siswa.php?session_type=kepala_madrasah', 'active' => $current_page === 'pembinaan_siswa.php'],
            ['title' => 'Projek / Kokurikuler', 'url' => '../wali/projek_kokurikuler.php?session_type=kepala_madrasah', 'active' => $current_page === 'projek_kokurikuler.php'],
            ['title' => 'Data Projek Kokurikuler', 'url' => '../wali/data_projek.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_projek.php'],
            ['title' => 'Struktur Kelas', 'url' => '../admin/struktur_kelas.php?session_type=kepala_madrasah', 'active' => $current_page === 'struktur_kelas.php'],
            ['title' => 'Tindak Lanjut Pembinaan', 'url' => '../wali/tindak_lanjut.php?session_type=kepala_madrasah', 'active' => $is_wali_tl_page],
        ];
        usort($pengelolaan_kelas_submenu_kepala, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $menu_items = [
            [
                'title' => 'Dashboard',
                'icon' => 'fas fa-fire',
                'url' => '../kepala/dashboard.php',
                'active' => $current_page === 'dashboard.php'
            ],
            [
                'title' => 'Data Utama',
                'icon' => 'fas fa-database',
                'submenu' => [
                    ['title' => 'Mata Pelajaran', 'url' => '../admin/mata_pelajaran.php?session_type=kepala_madrasah', 'active' => $current_page === 'mata_pelajaran.php'],
                    ['title' => 'Kalender Pendidikan', 'url' => '../admin/kalender_pendidikan.php?session_type=kepala_madrasah', 'active' => $current_page === 'kalender_pendidikan.php'],
                    ['title' => 'Data Siswa Baru', 'url' => '../admin/siswa_baru.php?session_type=kepala_madrasah', 'active' => $current_page === 'siswa_baru.php'],
                    ['title' => 'Komite Madrasah', 'url' => '../admin/komite_madrasah.php?session_type=kepala_madrasah', 'active' => $current_page === 'komite_madrasah.php'],
                ],
                'active' => in_array($current_page, ['mata_pelajaran.php', 'kalender_pendidikan.php', 'siswa_baru.php', 'komite_madrasah.php'])
            ],
            [
                'title' => 'Pembelajaran',
                'icon' => 'fas fa-chalkboard-teacher',
                'submenu' => $pembelajaran_submenu_kepala,
                'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php', 'tugas.php', 'detail_tugas.php', 'bank_soal.php', 'preview_bank_soal.php', 'bahan_ajar.php', 'catatan_perkembangan.php', 'data_perkembangan.php', 'komunikasi_kelas.php'])
            ],
            [
                'title' => 'Pengelolaan Kelas',
                'icon' => 'fas fa-user-graduate',
                'submenu' => $pengelolaan_kelas_submenu_kepala,
                'active' => (in_array($current_page, ['konseling_awal.php', 'data_konseling.php', 'komunikasi_ortu.php', 'agenda_kelas.php', 'jadwal_piket_kelas.php', 'projek_kokurikuler.php', 'data_projek.php', 'struktur_kelas.php', 'kelompok_belajar.php']) || $is_wali_tl_page)
            ],
            [
                'title' => 'Program Kerja',
                'icon' => 'fas fa-tasks',
                'submenu' => [
                    ['title' => 'Komponen Program Kerja', 'url' => '../kepala/komponen_program_kerja.php', 'active' => $current_page === 'komponen_program_kerja.php'],
                    ['title' => 'Program Kerja Tahunan', 'url' => '../kepala/program_kerja.php', 'active' => $current_page === 'program_kerja.php'],
                    ['title' => 'RKJM', 'url' => '../kepala/rkjm.php', 'active' => in_array($current_page, ['rkjm.php', 'cetak_rkjm.php'], true)],
                    ['title' => 'Kelola Template RKJM', 'url' => '../kepala/rkjm_template.php', 'active' => $current_page === 'rkjm_template.php'],
                    ['title' => 'RKT', 'url' => '../kepala/rkt.php', 'active' => in_array($current_page, ['rkt.php', 'cetak_rkt.php'], true)],
                    ['title' => 'Kelola Template RKT', 'url' => '../kepala/rkt_template.php', 'active' => $current_page === 'rkt_template.php'],
                    ['title' => 'Laporan Program Kerja', 'url' => '../kepala/laporan_program_kerja.php', 'active' => $current_page === 'laporan_program_kerja.php'],
                ],
                'active' => in_array($current_page, ['program_kerja.php', 'komponen_program_kerja.php', 'laporan_program_kerja.php', 'rkjm.php', 'rkjm_template.php', 'cetak_rkjm.php', 'rkt.php', 'rkt_template.php', 'cetak_rkt.php'])
            ],
            [
                'title' => 'Ekstrakurikuler',
                'icon' => 'fas fa-users',
                'submenu' => $ekstrakurikuler_submenu_kepala,
                'active' => in_array($current_page, ['data_ekstrakurikuler.php', 'data_pembina_ekstrakurikuler.php', 'data_anggota_ekskul.php', 'data_anggota_pencak_silat.php', 'data_anggota_rebana.php']) || $is_ekskul_kehadiran_page
            ],
            [
                'title' => 'Pramuka',
                'icon' => 'fas fa-campground',
                'submenu' => $pramuka_submenu_kepala,
                'active' => in_array($current_page, ['data_pembina_pramuka.php', 'data_tingkat_barung.php', 'data_barung.php', 'rekap_absensi_latihan_pramuka.php'])
            ],
            [
                'title' => 'Surat-Surat',
                'icon' => 'fas fa-envelope-open-text',
                'badge' => $surat_counts_kepala['total'] > 0 ? $surat_counts_kepala['total'] : null,
                'submenu' => $surat_submenu_kepala,
                'active' => in_array($current_page, ['surat_masuk.php', 'surat_keluar.php', 'surat_keputusan.php'])
            ],
            [
                'title' => 'Rekap Kehadiran',
                'icon' => 'fas fa-file-alt',
                'submenu' => $rekap_absensi_submenu_kepala,
                'active' => in_array($current_page, ['rekap_absensi_guru.php', 'rekap_absensi.php', 'rekap_sholat.php', 'rekap_sholat_dhuha.php', 'rekap_absensi_les_siswa.php', 'rekap_absensi_les_guru.php'])
            ],
            [
                'title' => 'Jadwal',
                'icon' => 'fas fa-calendar-alt',
                'submenu' => [
                    ['title' => 'Jadwal Reguler', 'url' => '../kepala/jadwal_reguler.php', 'active' => $current_page === 'jadwal_reguler.php'],
                    ['title' => 'Jadwal Ramadhan', 'url' => '../kepala/jadwal_ramadhan.php', 'active' => $current_page === 'jadwal_ramadhan.php'],
                    ['title' => 'Jadwal Les Kelas 6', 'url' => '../kepala/jadwal_les.php', 'active' => $current_page === 'jadwal_les.php'],
                    ['title' => 'Jadwal Imam Dhuha', 'url' => '../admin/jadwal_imam.php?session_type=kepala_madrasah', 'active' => $current_page === 'jadwal_imam.php'],
                    ['title' => 'Jadwal Seragam Guru', 'url' => '../admin/jadwal_seragam.php?session_type=kepala_madrasah', 'active' => $current_page === 'jadwal_seragam.php'],
                    ['title' => 'Jadwal Seragam Siswa', 'url' => '../admin/jadwal_seragam_siswa.php?session_type=kepala_madrasah', 'active' => $current_page === 'jadwal_seragam_siswa.php'],
                    ['title' => 'Jadwal Guru Piket', 'url' => '../admin/jadwal_piket.php?session_type=kepala_madrasah', 'active' => $current_page === 'jadwal_piket.php'],
                    ['title' => 'Jadwal Pembina Upacara', 'url' => '../admin/jadwal_pembina_upacara.php?session_type=kepala_madrasah', 'active' => $current_page === 'jadwal_pembina_upacara.php']
                ],
                'active' => in_array($current_page, ['jadwal_reguler.php', 'jadwal_ramadhan.php', 'jadwal_les.php', 'jadwal_imam.php', 'jadwal_seragam.php', 'jadwal_seragam_siswa.php', 'jadwal_piket.php', 'jadwal_pembina_upacara.php'])
            ],

            [
                'title' => 'Keuangan',
                'icon' => 'fas fa-money-bill-wave',
                'submenu' => [
                    ['title' => 'RAB Madrasah', 'url' => '../admin/rab_madrasah.php', 'active' => $current_page === 'rab_madrasah.php'],
                    ['title' => 'RAB Ekstrakurikuler', 'url' => '../admin/rab_ekstrakurikuler.php', 'active' => $current_page === 'rab_ekstrakurikuler.php'],
                    ['title' => 'RAB Ujian', 'url' => '../admin/rab_ujian.php', 'active' => $current_page === 'rab_ujian.php']
                ],
                'active' => in_array($current_page, ['kategori_anggaran.php', 'rab_madrasah.php', 'rab_ekstrakurikuler.php', 'rab_ujian.php'])
            ],
            [
                'title' => 'Nilai Siswa',
                'icon' => 'fas fa-chart-bar',
                'submenu' => [
                    ['title' => 'Nilai Harian', 'url' => '../guru/nilai_harian.php', 'active' => $current_page === 'nilai_harian.php'],
                    ['title' => 'Nilai Tengah Semester', 'url' => '../guru/nilai_uts.php', 'active' => $current_page === 'nilai_uts.php'],
                    ['title' => 'Nilai Akhir Semester', 'url' => '../guru/nilai_uas.php', 'active' => $current_page === 'nilai_uas.php'],
                    ['title' => 'Nilai Akhir Tahun', 'url' => '../guru/nilai_pat.php', 'active' => $current_page === 'nilai_pat.php'],
                    ['title' => 'Nilai Kokurikuler', 'url' => '../guru/nilai_kokurikuler.php', 'active' => $current_page === 'nilai_kokurikuler.php'],
                    ['title' => 'Nilai Pra Ujian', 'url' => '../guru/nilai_pra_ujian.php', 'active' => $current_page === 'nilai_pra_ujian.php'],
                    ['title' => 'Nilai Ujian', 'url' => '../guru/nilai_ujian.php', 'active' => $nilai_ujian_biasa_menu_active],
                    ['title' => 'Nilai Ujian Praktik', 'url' => '../guru/nilai_ujian.php?session_type=kepala_madrasah&nilai_mode=praktik', 'active' => $nilai_ujian_praktik_menu_active],
                    ['title' => 'Data Nilai Ujian', 'url' => '../admin/data_nilai_ujian.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_nilai_ujian.php'],
                    ['title' => 'Rekap Nilai', 'url' => '../guru/rekap_nilai.php', 'active' => $current_page === 'rekap_nilai.php']
                ],
                'active' => in_array($current_page, ['nilai_harian.php', 'nilai_uts.php', 'nilai_uas.php', 'nilai_pat.php', 'nilai_kokurikuler.php', 'nilai_pra_ujian.php', 'nilai_ujian.php', 'data_nilai_ujian.php', 'rekap_nilai.php'])
            ],
            [
                'title' => 'Inventaris',
                'icon' => 'fas fa-boxes',
                'submenu' => [
                    ['title' => 'Data Inventaris Sarpras', 'url' => '../admin/data_inventaris.php?session_type=kepala_madrasah', 'active' => $current_page === 'data_inventaris.php']
                ],
                'active' => $current_page === 'data_inventaris.php'
            ],
            [
                'title' => 'Supervisi',
                'icon' => 'fas fa-clipboard-check',
                'submenu' => [
                    ['title' => 'Dashboard Supervisi', 'url' => '../kepala/dashboard_supervisi.php', 'active' => $current_page === 'dashboard_supervisi.php'],
                    ['title' => 'Program Supervisi', 'url' => '../kepala/program_supervisi.php', 'active' => $current_page === 'program_supervisi.php'],
                    ['title' => 'Sasaran Supervisi', 'url' => '../kepala/sasaran_supervisi.php', 'active' => $current_page === 'sasaran_supervisi.php'],
                    ['title' => 'Jadwal Supervisi', 'url' => '../kepala/jadwal_supervisi.php', 'active' => $current_page === 'jadwal_supervisi.php'],
                    ['title' => 'Daftar Instrumen', 'url' => '../kepala/instrumen_supervisi.php', 'active' => $current_page === 'instrumen_supervisi.php'],
                    ['title' => 'Komponen Instrumen', 'url' => '../kepala/komponen_instrumen.php', 'active' => $current_page === 'komponen_instrumen.php'],
                    ['title' => 'Master Supervisi', 'url' => '../admin/master_supervisi.php?session_type=kepala_madrasah', 'active' => $current_page === 'master_supervisi.php'],
                    ['title' => 'Data Monitoring', 'url' => '../kepala/data_monitoring.php', 'active' => $current_page === 'data_monitoring.php'],
                    ['title' => 'Indikator Penilaian', 'url' => '../kepala/indikator_instrumen.php', 'active' => $current_page === 'indikator_instrumen.php'],
                    ['title' => 'Supervisi Administrasi', 'url' => '../kepala/supervisi_administrasi.php', 'active' => $current_page === 'supervisi_administrasi.php'],
                    ['title' => 'Supervisi Akademik', 'url' => '../kepala/supervisi_akademik.php', 'active' => $current_page === 'supervisi_akademik.php'],
                    ['title' => 'Supervisi Manajerial', 'url' => '../kepala/supervisi_manajerial.php', 'active' => $current_page === 'supervisi_manajerial.php'],
                    ['title' => 'Hasil Supervisi', 'url' => '../kepala/hasil_supervisi.php', 'active' => $current_page === 'hasil_supervisi.php'],
                    ['title' => 'Tindak Lanjut Supervisi', 'url' => '../kepala/tindak_lanjut.php', 'active' => $is_kepala_tl_page],
                    ['title' => 'Monitoring Tindak Lanjut', 'url' => '../kepala/monitoring_tindak_lanjut.php', 'active' => $current_page === 'monitoring_tindak_lanjut.php'],
                    ['title' => 'Rekapitulasi Supervisi', 'url' => '../kepala/rekapitulasi_supervisi.php', 'active' => $current_page === 'rekapitulasi_supervisi.php'],
                    ['title' => 'Laporan Supervisi', 'url' => '../kepala/laporan_supervisi.php', 'active' => $current_page === 'laporan_supervisi.php'],
                    ['title' => 'Arsip/Bukti Supervisi', 'url' => '../kepala/arsip_supervisi.php', 'active' => $current_page === 'arsip_supervisi.php'],
                ],
                'active' => (in_array($current_page, ['dashboard_supervisi.php', 'program_supervisi.php', 'sasaran_supervisi.php', 'jadwal_supervisi.php', 'instrumen_supervisi.php', 'komponen_instrumen.php', 'indikator_instrumen.php', 'supervisi_administrasi.php', 'supervisi_akademik.php', 'supervisi_manajerial.php', 'hasil_supervisi.php', 'hasil_supervisi_detail.php', 'monitoring_tindak_lanjut.php', 'data_monitoring.php', 'rekapitulasi_supervisi.php', 'laporan_supervisi.php', 'arsip_supervisi.php', 'pengaturan_laporan_supervisi.php', 'master_supervisi.php']) || $is_kepala_tl_page)
            ],
            [
                'title' => 'Agenda',
                'icon' => 'fas fa-calendar-check',
                'submenu' => [
                    ['title' => 'Data Agenda', 'url' => '../kepala/data_agenda.php', 'active' => $current_page === 'data_agenda.php'],
                    ['title' => 'Agenda Kepala', 'url' => '../kepala/agenda_kepala.php', 'active' => $current_page === 'agenda_kepala.php'],
                    ['title' => 'Jenis Rapat', 'url' => '../kepala/jenis_rapat.php', 'active' => $current_page === 'jenis_rapat.php'],
                    ['title' => 'Rapat', 'url' => '../kepala/rapat.php', 'active' => $current_page === 'rapat.php'],
                ],
                'active' => in_array($current_page, ['data_agenda.php', 'agenda_kepala.php', 'jenis_rapat.php', 'rapat.php'])
            ],
            [
                'title' => 'Lisensi & Aktivasi',
                'icon' => 'fas fa-key',
                'url' => '../admin/lisensi.php?session_type=kepala_madrasah',
                'active' => $current_page === 'lisensi.php'
            ],
            [
                'title' => 'Bantuan & Permintaan',
                'icon' => 'fas fa-headset',
                'url' => '../admin/bantuan.php?session_type=kepala_madrasah',
                'active' => $current_page === 'bantuan.php',
                'badge' => $support_badge
            ],
            [
                'title' => 'Forum Guru',
                'icon' => 'fas fa-comments',
                'url' => '../guru/forum.php?session_type=kepala_madrasah',
                'badge' => $forum_badge,
                'active' => $current_page === 'forum.php'
            ],
            [
                'title' => 'Logout',
                'icon' => 'fas fa-sign-out-alt',
                'url' => '#',
                'active' => false,
                'attributes' => 'onclick="confirmLogoutInline(\'../logout.php?level=' . htmlspecialchars($user_level, ENT_QUOTES, 'UTF-8') . '\'); return false;"'
            ]
        ];
        $menu_top_kepala = array_slice($menu_items, 0, 2);
        $menu_bottom_kepala = array_slice($menu_items, -1);
        $menu_mid_kepala = array_slice($menu_items, 2, -1);
        usort($menu_mid_kepala, function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });
        $menu_items = array_merge($menu_top_kepala, $menu_mid_kepala, $menu_bottom_kepala);
        break;
        
    case 'tata_usaha':
        $absensi_submenu_tu = [
            ['title' => 'Scan Kehadiran', 'url' => '../admin/scan_qr.php', 'active' => $current_page === 'scan_qr.php'],
            ['title' => 'Kehadiran Guru', 'url' => '../admin/absensi_guru.php', 'active' => $current_page === 'absensi_guru.php'],
            ['title' => 'Kehadiran Sholat Berjamaah', 'url' => '../admin/sholat_berjamaah.php', 'active' => $current_page === 'sholat_berjamaah.php'],
            ['title' => 'Kehadiran Sholat Dhuha', 'url' => '../admin/sholat_dhuha.php', 'active' => $current_page === 'sholat_dhuha.php'],
            ['title' => 'Kehadiran Siswa', 'url' => '../admin/absensi_harian.php', 'active' => $current_page === 'absensi_harian.php'],
            ['title' => 'Rekap Kehadiran Guru', 'url' => '../admin/rekap_absensi_guru.php', 'active' => $current_page === 'rekap_absensi_guru.php'],
            ['title' => 'Rekap Kehadiran Siswa', 'url' => '../admin/rekap_absensi.php', 'active' => $current_page === 'rekap_absensi.php'],
            ['title' => 'Rekap Sholat Berjamaah', 'url' => '../admin/rekap_sholat.php', 'active' => $current_page === 'rekap_sholat.php'],
            ['title' => 'Rekap Sholat Dhuha', 'url' => '../admin/rekap_sholat_dhuha.php', 'active' => $current_page === 'rekap_sholat_dhuha.php']
        ];
        usort($absensi_submenu_tu, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $ekstrakurikuler_submenu_tu = sort_ekskul_submenu_by_title([
            ['title' => 'Data Ekstrakurikuler', 'url' => '../admin/data_ekstrakurikuler.php?session_type=tata_usaha', 'active' => $current_page === 'data_ekstrakurikuler.php'],
            ['title' => 'Data Pembina Ekstra', 'url' => '../admin/data_pembina_ekstrakurikuler.php?session_type=tata_usaha', 'active' => $current_page === 'data_pembina_ekstrakurikuler.php'],
            ...build_ekskul_anggota_menu($pdo ?? null, 'tata_usaha'),
        ]);
        $pramuka_submenu_tu = [
            ['title' => 'Data Pembina Pramuka', 'url' => '../admin/data_pembina_pramuka.php?session_type=tata_usaha', 'active' => $current_page === 'data_pembina_pramuka.php'],
            ['title' => 'Data Tingkat Pramuka', 'url' => '../admin/data_tingkat_barung.php?session_type=tata_usaha', 'active' => $current_page === 'data_tingkat_barung.php'],
            ['title' => 'Data Anggota Pramuka', 'url' => '../admin/data_barung.php?session_type=tata_usaha', 'active' => $current_page === 'data_barung.php'],
            ['title' => 'Kehadiran Latihan', 'url' => '../admin/absensi_latihan_pramuka.php?session_type=tata_usaha', 'active' => $current_page === 'absensi_latihan_pramuka.php'],
            ['title' => 'Rekap Kehadiran Latihan', 'url' => '../admin/rekap_absensi_latihan_pramuka.php?session_type=tata_usaha', 'active' => $current_page === 'rekap_absensi_latihan_pramuka.php'],
            ['title' => 'Pengaturan Cetak Suket', 'url' => '../admin/pengaturan_cetak_suket.php?session_type=tata_usaha', 'active' => $current_page === 'pengaturan_cetak_suket.php'],
            ['title' => 'Syarat Kecakapan Umum', 'url' => '../admin/syarat_kecakapan_umum.php?session_type=tata_usaha', 'active' => $current_page === 'syarat_kecakapan_umum.php'],
            ['title' => 'Surat Keterangan', 'url' => '../admin/surat_keterangan.php?session_type=tata_usaha', 'active' => $current_page === 'surat_keterangan.php'],
        ];

        $menu_top_tu = [
            [
                'title' => 'Dashboard',
                'icon' => 'fas fa-fire',
                'url' => '../tata_usaha/dashboard.php',
                'active' => $current_page === 'dashboard.php'
            ],
            [
                'title' => 'Data Utama',
                'icon' => 'fas fa-database',
                'submenu' => [
                    ['title' => 'Data Nilai Ujian', 'url' => '../admin/data_nilai_ujian.php?session_type=tata_usaha', 'active' => $current_page === 'data_nilai_ujian.php'],
                    ['title' => 'Data Peserta Ujian', 'url' => '../admin/data_peserta_ujian.php?session_type=tata_usaha', 'active' => $current_page === 'data_peserta_ujian.php'],
                    ['title' => 'Data Prestasi Siswa', 'url' => '../admin/data_prestasi_siswa.php?session_type=tata_usaha', 'active' => $current_page === 'data_prestasi_siswa.php'],
                    ['title' => 'Data Siswa Baru', 'url' => '../admin/siswa_baru.php?session_type=' . $_SESSION['level'], 'active' => $current_page === 'siswa_baru.php'],
                    ['title' => 'Kalender Pendidikan', 'url' => '../admin/kalender_pendidikan.php?session_type=' . $_SESSION['level'], 'active' => $current_page === 'kalender_pendidikan.php'],
                    ['title' => 'Mata Pelajaran', 'url' => '../admin/mata_pelajaran.php?session_type=tata_usaha', 'active' => $current_page === 'mata_pelajaran.php'],
                    ['title' => 'Struktur Kelas', 'url' => '../admin/struktur_kelas.php?session_type=tata_usaha', 'active' => $current_page === 'struktur_kelas.php']
                ],
                'active' => in_array($current_page, ['struktur_kelas.php', 'mata_pelajaran.php', 'kalender_pendidikan.php', 'siswa_baru.php', 'data_peserta_ujian.php', 'data_prestasi_siswa.php', 'data_nilai_ujian.php'])
            ],
            [
                'title' => 'Pembelajaran',
                'icon' => 'fas fa-chalkboard-teacher',
                'submenu' => [
                    ['title' => 'Data Buku Ajar', 'url' => '../guru/buku_ajar.php?session_type=tata_usaha', 'active' => $current_page === 'buku_ajar.php'],
                    ['title' => 'Bahan Ajar', 'url' => '../guru/bahan_ajar.php?session_type=tata_usaha', 'active' => $current_page === 'bahan_ajar.php'],
                    ['title' => 'Bank Soal', 'url' => '../guru/bank_soal.php?session_type=tata_usaha', 'active' => in_array($current_page, ['bank_soal.php', 'preview_bank_soal.php'])],
                    ['title' => 'Perangkat Pembelajaran', 'url' => '../guru/perangkat_pembelajaran.php?session_type=tata_usaha', 'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php'])],
                ],
                'active' => in_array($current_page, ['buku_ajar.php', 'bahan_ajar.php', 'bank_soal.php', 'preview_bank_soal.php', 'perangkat_pembelajaran.php', 'preview_perangkat.php'])
            ]
        ];

        $menu_mid_tu = [
            [
                'title' => 'Ekstrakurikuler',
                'icon' => 'fas fa-users',
                'submenu' => $ekstrakurikuler_submenu_tu,
                'active' => in_array($current_page, ['data_ekstrakurikuler.php', 'data_pembina_ekstrakurikuler.php', 'data_anggota_ekskul.php', 'data_anggota_pencak_silat.php', 'data_anggota_rebana.php']) || $is_ekskul_kehadiran_page
            ],
            [
                'title' => 'Pramuka',
                'icon' => 'fas fa-campground',
                'submenu' => $pramuka_submenu_tu,
                'active' => in_array($current_page, ['data_pembina_pramuka.php', 'data_tingkat_barung.php', 'data_barung.php', 'absensi_latihan_pramuka.php', 'rekap_absensi_latihan_pramuka.php', 'syarat_kecakapan_umum.php', 'pengaturan_cetak_suket.php', 'surat_keterangan.php'])
            ],
            [
                'title' => 'Forum Guru',
                'icon' => 'fas fa-comments',
                'url' => '../guru/forum.php?session_type=tata_usaha',
                'badge' => $forum_badge,
                'active' => $current_page === 'forum.php'
            ],
            [
                'title' => 'Inventaris',
                'icon' => 'fas fa-boxes',
                'submenu' => [
                    ['title' => 'Data Inventaris Sarpras', 'url' => '../admin/data_inventaris.php?session_type=tata_usaha', 'active' => $current_page === 'data_inventaris.php']
                ],
                'active' => $current_page === 'data_inventaris.php'
            ],
            [
                'title' => 'Jadwal',
                'icon' => 'fas fa-calendar-alt',
                'submenu' => [
                    ['title' => 'Jadwal Guru Piket', 'url' => '../admin/jadwal_piket.php?session_type=tata_usaha', 'active' => $current_page === 'jadwal_piket.php'],
                    ['title' => 'Jadwal Imam Dhuha', 'url' => '../tata_usaha/jadwal_imam.php', 'active' => $current_page === 'jadwal_imam.php'],
                    ['title' => 'Jadwal Les Kelas 6', 'url' => '../tata_usaha/jadwal_les.php', 'active' => $current_page === 'jadwal_les.php'],
                    ['title' => 'Jadwal Ramadhan', 'url' => '../tata_usaha/jadwal_ramadhan.php', 'active' => $current_page === 'jadwal_ramadhan.php'],
                    ['title' => 'Jadwal Reguler', 'url' => '../tata_usaha/jadwal_reguler.php', 'active' => $current_page === 'jadwal_reguler.php'],
                    ['title' => 'Jadwal Seragam Guru', 'url' => '../tata_usaha/jadwal_seragam.php', 'active' => $current_page === 'jadwal_seragam.php'],
                    ['title' => 'Jadwal Seragam Siswa', 'url' => '../tata_usaha/jadwal_seragam_siswa.php', 'active' => $current_page === 'jadwal_seragam_siswa.php'],
                    ['title' => 'Jadwal Pembina Upacara', 'url' => '../admin/jadwal_pembina_upacara.php?session_type=tata_usaha', 'active' => $current_page === 'jadwal_pembina_upacara.php']
                ],
                'active' => in_array($current_page, ['jadwal_reguler.php', 'jadwal_ramadhan.php', 'jadwal_les.php', 'jadwal_imam.php', 'jadwal_seragam.php', 'jadwal_seragam_siswa.php', 'jadwal_piket.php', 'jadwal_pembina_upacara.php'])
            ],

            [
                'title' => 'Kehadiran',
                'icon' => 'fas fa-calendar-check',
                'submenu' => $absensi_submenu_tu,
                'active' => in_array($current_page, ['scan_qr.php', 'absensi_guru.php', 'rekap_absensi_guru.php', 'absensi_harian.php', 'rekap_absensi.php', 'sholat_berjamaah.php', 'rekap_sholat.php', 'sholat_dhuha.php', 'rekap_sholat_dhuha.php'])
            ],
            [
                'title' => 'Keuangan',
                'icon' => 'fas fa-money-bill-wave',
                'submenu' => [
                    ['title' => 'Kategori Anggaran', 'url' => '../admin/kategori_anggaran.php', 'active' => $current_page === 'kategori_anggaran.php'],
                    ['title' => 'RAB Ekstrakurikuler', 'url' => '../admin/rab_ekstrakurikuler.php', 'active' => $current_page === 'rab_ekstrakurikuler.php'],
                    ['title' => 'RAB Madrasah', 'url' => '../admin/rab_madrasah.php', 'active' => $current_page === 'rab_madrasah.php'],
                    ['title' => 'RAB Ujian', 'url' => '../admin/rab_ujian.php', 'active' => $current_page === 'rab_ujian.php']
                ],
                'active' => in_array($current_page, ['kategori_anggaran.php', 'rab_madrasah.php', 'rab_ekstrakurikuler.php', 'rab_ujian.php'])
            ],
            [
                'title' => 'Nilai Siswa',
                'icon' => 'fas fa-chart-bar',
                'submenu' => [
                    ['title' => 'Nilai Akhir Semester', 'url' => '../guru/nilai_uas.php', 'active' => $current_page === 'nilai_uas.php'],
                    ['title' => 'Nilai Akhir Tahun', 'url' => '../guru/nilai_pat.php', 'active' => $current_page === 'nilai_pat.php'],
                    ['title' => 'Nilai Harian', 'url' => '../guru/nilai_harian.php', 'active' => $current_page === 'nilai_harian.php'],
                    ['title' => 'Nilai Kokurikuler', 'url' => '../guru/nilai_kokurikuler.php', 'active' => $current_page === 'nilai_kokurikuler.php'],
                    ['title' => 'Nilai Pra Ujian', 'url' => '../guru/nilai_pra_ujian.php', 'active' => $current_page === 'nilai_pra_ujian.php'],
                    ['title' => 'Nilai Tengah Semester', 'url' => '../guru/nilai_uts.php', 'active' => $current_page === 'nilai_uts.php'],
                    ['title' => 'Nilai Ujian', 'url' => '../guru/nilai_ujian.php', 'active' => $nilai_ujian_biasa_menu_active],
                    ['title' => 'Nilai Ujian Praktik', 'url' => '../guru/nilai_ujian.php?session_type=tata_usaha&nilai_mode=praktik', 'active' => $nilai_ujian_praktik_menu_active],
                    ['title' => 'Rekap Nilai', 'url' => '../guru/rekap_nilai.php', 'active' => $current_page === 'rekap_nilai.php']
                ],
                'active' => in_array($current_page, ['nilai_harian.php', 'nilai_uts.php', 'nilai_uas.php', 'nilai_pat.php', 'nilai_kokurikuler.php', 'nilai_pra_ujian.php', 'nilai_ujian.php', 'rekap_nilai.php'])
            ],
            [
                'title' => 'Remidial',
                'icon' => 'fas fa-graduation-cap',
                'submenu' => [
                    ['title' => 'Program Pengayaan', 'url' => '../tata_usaha/program_pengayaan.php', 'active' => $current_page === 'program_pengayaan.php'],
                    ['title' => 'Program Remidi', 'url' => '../tata_usaha/program_remidi.php', 'active' => $current_page === 'program_remidi.php']
                ],
                'active' => in_array($current_page, ['program_remidi.php', 'program_pengayaan.php'])
            ]
        ];

        usort($menu_mid_tu, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $menu_bottom_tu = [
            [
                'title' => 'Lisensi & Aktivasi',
                'icon' => 'fas fa-key',
                'url' => '../admin/lisensi.php?session_type=tata_usaha',
                'active' => $current_page === 'lisensi.php'
            ],
            [
                'title' => 'Bantuan & Permintaan',
                'icon' => 'fas fa-headset',
                'url' => '../admin/bantuan.php?session_type=tata_usaha',
                'active' => $current_page === 'bantuan.php',
                'badge' => $support_badge
            ],
            [
                'title' => 'Backup & Restore',
                'icon' => 'fas fa-hdd',
                'url' => '../admin/backup_restore.php',
                'active' => $current_page === 'backup_restore.php'
            ],
            [
                'title' => 'Logout',
                'icon' => 'fas fa-sign-out-alt',
                'url' => '#',
                'active' => false,
                'attributes' => 'onclick="confirmLogoutInline(\'../logout.php?level=' . htmlspecialchars($user_level, ENT_QUOTES, 'UTF-8') . '\'); return false;"'
            ]
        ];

        $menu_items = array_merge($menu_top_tu, $menu_mid_tu, $menu_bottom_tu);
        break;

    case 'bendahara':
        $is_pembayaran_path = strpos(str_replace('\\', '/', $current_uri), '/pembayaran/') !== false;
        $menu_items = [
            [
                'title' => 'Dashboard',
                'icon' => 'fas fa-fire',
                'url' => '../bendahara/dashboard.php',
                'active' => $current_page === 'dashboard.php' && $current_dir === 'bendahara'
            ],
            [
                'title' => 'Anggaran',
                'icon' => 'fas fa-file-invoice-dollar',
                'submenu' => [
                    ['title' => 'Kategori Anggaran', 'url' => '../admin/kategori_anggaran.php?session_type=bendahara', 'active' => $current_page === 'kategori_anggaran.php'],
                    ['title' => 'RAB Madrasah', 'url' => '../admin/rab_madrasah.php?session_type=bendahara', 'active' => $current_page === 'rab_madrasah.php'],
                    ['title' => 'RAB Ekstrakurikuler', 'url' => '../admin/rab_ekstrakurikuler.php?session_type=bendahara', 'active' => $current_page === 'rab_ekstrakurikuler.php'],
                    ['title' => 'RAB Ujian', 'url' => '../admin/rab_ujian.php?session_type=bendahara', 'active' => $current_page === 'rab_ujian.php'],
                ],
                'active' => in_array($current_page, ['kategori_anggaran.php', 'rab_madrasah.php', 'rab_ekstrakurikuler.php', 'rab_ujian.php'], true)
            ],
            [
                'title' => 'Gaji Guru',
                'icon' => 'fas fa-money-bill-wave',
                'submenu' => [
                    ['title' => 'Ringkasan Gaji', 'url' => '../bendahara/gaji_ringkasan.php', 'active' => $current_page === 'gaji_ringkasan.php'],
                    ['title' => 'Gaji Pokok', 'url' => '../bendahara/gaji_pokok.php', 'active' => $current_page === 'gaji_pokok.php'],
                    ['title' => 'Tunjangan', 'url' => '../bendahara/gaji_tunjangan.php', 'active' => in_array($current_page, ['gaji_tunjangan.php', 'gaji_tunjangan_detail.php'], true)],
                    ['title' => 'Potongan', 'url' => '../bendahara/gaji_potongan.php', 'active' => in_array($current_page, ['gaji_potongan.php', 'gaji_potongan_detail.php'], true)],
                    ['title' => 'Legger Gaji', 'url' => '../bendahara/gaji_legger.php', 'active' => $current_page === 'gaji_legger.php'],
                    ['title' => 'Pengaturan Gaji', 'url' => '../bendahara/gaji_pengaturan.php', 'active' => $current_page === 'gaji_pengaturan.php'],
                ],
                'active' => in_array($current_page, ['gaji_ringkasan.php', 'gaji_pokok.php', 'gaji_tunjangan.php', 'gaji_tunjangan_detail.php', 'gaji_potongan.php', 'gaji_potongan_detail.php', 'gaji_legger.php', 'gaji_pengaturan.php'], true)
            ],
            [
                'title' => 'Honor & Insentif',
                'icon' => 'fas fa-award',
                'submenu' => [
                    ['title' => 'Data Ekstrakurikuler', 'url' => '../bendahara/gaji_ekstrakurikuler.php', 'active' => $current_page === 'gaji_ekstrakurikuler.php'],
                    ['title' => 'Data Pembina', 'url' => '../bendahara/gaji_pembina.php', 'active' => $current_page === 'gaji_pembina.php'],
                    ['title' => 'Honor', 'url' => '../bendahara/gaji_honor.php', 'active' => $current_page === 'gaji_honor.php'],
                    ['title' => 'Legger Honor', 'url' => '../bendahara/gaji_legger_honor.php', 'active' => $current_page === 'gaji_legger_honor.php'],
                    ['title' => 'Insentif', 'url' => '../bendahara/gaji_insentif.php', 'active' => $current_page === 'gaji_insentif.php'],
                ],
                'active' => in_array($current_page, ['gaji_insentif.php', 'gaji_ekstrakurikuler.php', 'gaji_pembina.php', 'gaji_honor.php', 'gaji_legger_honor.php'], true)
            ],
            [
                'title' => 'Pembayaran Siswa',
                'icon' => 'fas fa-wallet',
                'submenu' => [
                    ['title' => 'Ringkasan', 'url' => '../pembayaran/index.php', 'active' => $is_pembayaran_path && $current_page === 'index.php'],
                    ['title' => 'Jenis Bayar', 'url' => '../pembayaran/jenis_bayar.php', 'active' => $is_pembayaran_path && $current_page === 'jenis_bayar.php'],
                    ['title' => 'Transaksi', 'url' => '../pembayaran/transaksi.php', 'active' => $is_pembayaran_path && $current_page === 'transaksi.php'],
                    ['title' => 'Riwayat Transaksi', 'url' => '../pembayaran/riwayat.php', 'active' => $is_pembayaran_path && $current_page === 'riwayat.php'],
                    ['title' => 'Tagihan', 'url' => '../pembayaran/tagihan.php', 'active' => $is_pembayaran_path && $current_page === 'tagihan.php'],
                    ['title' => 'Laporan', 'url' => '../pembayaran/laporan.php', 'active' => $is_pembayaran_path && $current_page === 'laporan.php'],
                ],
                'active' => $is_pembayaran_path
            ],
            [
                'title' => 'Tabungan',
                'icon' => 'fas fa-piggy-bank',
                'submenu' => [
                    ['title' => 'Ringkasan Tabungan', 'url' => '../bendahara/tabungan_ringkasan.php', 'active' => $current_page === 'tabungan_ringkasan.php'],
                    ['title' => 'Setoran', 'url' => '../bendahara/tabungan_setor.php', 'active' => $current_page === 'tabungan_setor.php'],
                    ['title' => 'Penarikan', 'url' => '../bendahara/tabungan_tarik.php', 'active' => $current_page === 'tabungan_tarik.php'],
                    ['title' => 'Info Kas', 'url' => '../bendahara/tabungan_kas.php', 'active' => $current_page === 'tabungan_kas.php'],
                    ['title' => 'Data Tabungan', 'url' => '../bendahara/tabungan_data.php', 'active' => $current_page === 'tabungan_data.php'],
                    ['title' => 'Laporan Tabungan', 'url' => '../bendahara/tabungan_laporan.php', 'active' => $current_page === 'tabungan_laporan.php'],
                    ['title' => 'Riwayat Transaksi', 'url' => '../bendahara/tabungan_riwayat.php', 'active' => $current_page === 'tabungan_riwayat.php'],
                ],
                'active' => in_array($current_page, ['tabungan_ringkasan.php', 'tabungan_setor.php', 'tabungan_tarik.php', 'tabungan_kas.php', 'tabungan_data.php', 'tabungan_laporan.php', 'tabungan_riwayat.php'], true)
            ],
            [
                'title' => 'Logout',
                'icon' => 'fas fa-sign-out-alt',
                'url' => '#',
                'active' => false,
                'attributes' => 'onclick="confirmLogoutInline(\'../logout.php?level=' . htmlspecialchars($user_level, ENT_QUOTES, 'UTF-8') . '\'); return false;"'
            ],
        ];
        break;

    case 'guru':
        $is_grade_6_guru = false;
        $is_guru_pembina_pramuka = is_current_guru_pembina_pramuka($pdo);
        $is_bendahara = isBendahara($pdo);
        $id_guru_login = 0;
        if (isset($_SESSION['user_id'])) {
            $id_guru_check = $_SESSION['user_id'];
            if (isset($_SESSION['login_source']) && $_SESSION['login_source'] == 'tb_pengguna') {
                $stmt_uid = $pdo->prepare("SELECT id_guru FROM tb_pengguna WHERE id_pengguna = ?");
                $stmt_uid->execute([$_SESSION['user_id']]);
                $id_guru_check = $stmt_uid->fetchColumn();
            }
            $id_guru_login = (int)$id_guru_check;
            
            if ($id_guru_check) {
                $stmt_g = $pdo->prepare("SELECT mengajar FROM tb_guru WHERE id_guru = ?");
                $stmt_g->execute([$id_guru_check]);
                $mengajar_json = (string)$stmt_g->fetchColumn();
                $mengajar_arr = json_decode($mengajar_json, true) ?? [];
                
                if (!empty($mengajar_arr)) {
                    // Check if any class is grade 6
                    $placeholders = str_repeat('?,', count($mengajar_arr) - 1) . '?';
                    // We need to check both IDs and Names because mengajar might contain either
                    // Ideally we fetch all classes and check
                    // For simplicity, let's fetch classes that match IDs or Names
                    $params = array_merge($mengajar_arr, $mengajar_arr);
                    $stmt_cls = $pdo->prepare("SELECT nama_kelas FROM tb_kelas WHERE id_kelas IN ($placeholders) OR nama_kelas IN ($placeholders)");
                    $stmt_cls->execute($params);
                    $classes_taught = $stmt_cls->fetchAll(PDO::FETCH_COLUMN);
                    
                    foreach ($classes_taught as $nk) {
                        $nk = strtoupper($nk);
                        if (strpos($nk, '6') !== false || strpos($nk, 'VI') !== false) {
                            $is_grade_6_guru = true;
                            break;
                        }
                    }
                }
            }
        }
        // is_guru_pembina_pramuka sudah ditentukan lewat helper yang robust.

        $ekstrakurikuler_submenu_guru = sort_ekskul_submenu_by_title([
            ['title' => 'Data Ekstrakurikuler', 'url' => '../admin/data_ekstrakurikuler.php?session_type=guru', 'active' => $current_page === 'data_ekstrakurikuler.php'],
            ['title' => 'Data Pembina Ekskul', 'url' => '../admin/data_pembina_ekstrakurikuler.php?session_type=guru', 'active' => $current_page === 'data_pembina_ekstrakurikuler.php'],
            ...build_ekskul_anggota_menu($pdo ?? null, 'guru'),
        ]);
        $pramuka_submenu_guru = [
            ['title' => 'Data Pembina Pramuka', 'url' => '../admin/data_pembina_pramuka.php?session_type=guru', 'active' => $current_page === 'data_pembina_pramuka.php'],
            ['title' => 'Data Anggota Pramuka', 'url' => '../admin/data_barung.php?session_type=guru', 'active' => $current_page === 'data_barung.php'],
            ['title' => 'Kehadiran Latihan', 'url' => '../admin/absensi_latihan_pramuka.php?session_type=guru', 'active' => $current_page === 'absensi_latihan_pramuka.php'],
            ['title' => 'Rekap Kehadiran Latihan', 'url' => '../admin/rekap_absensi_latihan_pramuka.php?session_type=guru', 'active' => $current_page === 'rekap_absensi_latihan_pramuka.php'],
        ];
        if ($is_guru_pembina_pramuka) {
            $pramuka_submenu_guru[] = ['title' => 'Syarat Kecakapan Umum', 'url' => '../admin/syarat_kecakapan_umum.php?session_type=guru', 'active' => $current_page === 'syarat_kecakapan_umum.php'];
            $pramuka_submenu_guru[] = ['title' => 'Surat Keterangan', 'url' => '../admin/surat_keterangan.php?session_type=guru', 'active' => $current_page === 'surat_keterangan.php'];
        }

        $nilai_submenu_guru = [
            ['title' => 'Nilai Harian', 'url' => '../guru/nilai_harian.php', 'active' => $current_page === 'nilai_harian.php'],
            ['title' => 'Nilai Tengah Semester', 'url' => '../guru/nilai_uts.php', 'active' => $current_page === 'nilai_uts.php'],
            ['title' => 'Nilai Akhir Semester', 'url' => '../guru/nilai_uas.php', 'active' => $current_page === 'nilai_uas.php'],
            ['title' => 'Nilai Akhir Tahun', 'url' => '../guru/nilai_pat.php', 'active' => $current_page === 'nilai_pat.php'],
            ['title' => 'Nilai Kokurikuler', 'url' => '../guru/nilai_kokurikuler.php', 'active' => $current_page === 'nilai_kokurikuler.php']
        ];

        if ($is_grade_6_guru) {
            $nilai_submenu_guru[] = ['title' => 'Nilai Pra Ujian', 'url' => '../guru/nilai_pra_ujian.php', 'active' => $current_page === 'nilai_pra_ujian.php'];
            $nilai_submenu_guru[] = ['title' => 'Nilai Ujian', 'url' => '../guru/nilai_ujian.php', 'active' => $nilai_ujian_biasa_menu_active];
            $nilai_submenu_guru[] = ['title' => 'Nilai Ujian Praktik', 'url' => '../guru/nilai_ujian.php?nilai_mode=praktik', 'active' => $nilai_ujian_praktik_menu_active];
        }
        
        // Menu Rekap Nilai untuk semua guru
        $nilai_submenu_guru[] = ['title' => 'Rekap Nilai', 'url' => '../guru/rekap_nilai.php', 'active' => $current_page === 'rekap_nilai.php'];
        
        $nilai_urls_guru = array_map(function($item) {
            return basename($item['url']);
        }, $nilai_submenu_guru);

        $absensi_submenu_guru = [
            ['title' => 'Kehadiran Harian', 'url' => '../guru/absensi_kelas.php', 'active' => $current_page === 'absensi_kelas.php'],
            ['title' => 'Kehadiran Sholat Berjamaah', 'url' => '../guru/sholat_berjamaah.php', 'active' => $current_page === 'sholat_berjamaah.php'],
            ['title' => 'Kehadiran Sholat Dhuha', 'url' => '../guru/sholat_dhuha.php', 'active' => $current_page === 'sholat_dhuha.php'],
            ['title' => 'Rekap Kehadiran Harian', 'url' => '../guru/rekap_absensi.php', 'active' => $current_page === 'rekap_absensi.php'],
            ['title' => 'Rekap Sholat Berjamaah', 'url' => '../guru/rekap_sholat.php', 'active' => $current_page === 'rekap_sholat.php'],
            ['title' => 'Rekap Sholat Dhuha', 'url' => '../guru/rekap_sholat_dhuha.php', 'active' => $current_page === 'rekap_sholat_dhuha.php']
        ];

        if ($is_grade_6_guru) {
            $absensi_submenu_guru[] = ['title' => 'Kehadiran Les Siswa', 'url' => '../admin/absensi_les_siswa.php?session_type=guru', 'active' => $current_page === 'absensi_les_siswa.php'];
            $absensi_submenu_guru[] = ['title' => 'Rekap Kehadiran Les', 'url' => '../admin/rekap_absensi_les_siswa.php?session_type=guru', 'active' => $current_page === 'rekap_absensi_les_siswa.php'];
            $absensi_submenu_guru[] = ['title' => 'Rekap Kehadiran Les Guru', 'url' => '../admin/rekap_absensi_les_guru.php?session_type=guru', 'active' => $current_page === 'rekap_absensi_les_guru.php'];
        }

        $pembelajaran_submenu_guru = [
            ['title' => 'Data Buku Ajar', 'url' => '../guru/buku_ajar.php', 'active' => $current_page === 'buku_ajar.php'],
            ['title' => 'Perangkat Pembelajaran', 'url' => '../guru/perangkat_pembelajaran.php', 'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php'])],
            ['title' => 'Koreksi Soal', 'url' => '../guru/koreksi_soal.php', 'active' => in_array($current_page, ['koreksi_soal.php', 'cetak_ljk.php', 'detail_koreksi.php'])],
            ['title' => 'Tugas Siswa', 'url' => '../guru/tugas.php', 'active' => in_array($current_page, ['tugas.php', 'detail_tugas.php'])],
            ['title' => 'Bank Soal', 'url' => '../guru/bank_soal.php', 'active' => in_array($current_page, ['bank_soal.php', 'preview_bank_soal.php'])],
            ['title' => 'Bahan Ajar', 'url' => '../guru/bahan_ajar.php', 'active' => $current_page === 'bahan_ajar.php'],
            ['title' => 'Catatan Perkembangan', 'url' => '../guru/catatan_perkembangan.php', 'active' => $current_page === 'catatan_perkembangan.php'],
            ['title' => 'Data Perkembangan', 'url' => '../guru/data_perkembangan.php', 'active' => $current_page === 'data_perkembangan.php'],
            ['title' => 'Komunikasi Kelas', 'url' => '../guru/komunikasi_kelas.php', 'active' => $current_page === 'komunikasi_kelas.php'],
            ['title' => 'Diskusi Kelas', 'url' => '../guru/diskusi.php', 'badge' => $diskusi_badge, 'active' => $current_page === 'diskusi.php'],
            ['title' => 'Jurnal Mengajar', 'url' => '../guru/jurnal_mengajar.php', 'active' => $current_page === 'jurnal_mengajar.php'],
        ];
        if ($is_grade_6_guru) {
            $pembelajaran_submenu_guru[] = ['title' => 'Jurnal Les', 'url' => '../guru/jurnal_les.php', 'active' => $current_page === 'jurnal_les.php'];
        }
        $pembelajaran_submenu_guru[] = ['title' => 'Data Projek Kokurikuler', 'url' => '../wali/data_projek.php', 'active' => in_array($current_page, ['data_projek.php', 'projek_kokurikuler.php'])];
        usort($pembelajaran_submenu_guru, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $pengelolaan_kelas_submenu_guru = [
            ['title' => 'Agenda Kelas', 'url' => '../wali/agenda_kelas.php?session_type=guru', 'active' => $current_page === 'agenda_kelas.php'],
            ['title' => 'Jadwal Piket', 'url' => '../wali/jadwal_piket_kelas.php?session_type=guru', 'active' => $current_page === 'jadwal_piket_kelas.php'],
            ['title' => 'Kelompok Belajar', 'url' => '../guru/kelompok_belajar.php?session_type=guru', 'active' => $current_page === 'kelompok_belajar.php'],
            ['title' => 'Komunikasi Orang Tua', 'url' => '../wali/komunikasi_ortu.php?session_type=guru', 'active' => $current_page === 'komunikasi_ortu.php'],
            ['title' => 'Projek / Kokurikuler', 'url' => '../wali/projek_kokurikuler.php?session_type=guru', 'active' => $current_page === 'projek_kokurikuler.php'],
            ['title' => 'Data Projek Kokurikuler', 'url' => '../wali/data_projek.php?session_type=guru', 'active' => $current_page === 'data_projek.php'],
            ['title' => 'Struktur Kelas', 'url' => '../admin/struktur_kelas.php?session_type=guru', 'active' => $current_page === 'struktur_kelas.php'],
        ];
        usort($pengelolaan_kelas_submenu_guru, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $menu_items = [
            [
                'title' => 'Dashboard',
                'icon' => 'fas fa-fire',
                'url' => '../guru/dashboard.php',
                'active' => $current_page === 'dashboard.php'
            ],
            [
                'title' => 'Pembelajaran',
                'icon' => 'fas fa-chalkboard-teacher',
                'submenu' => $pembelajaran_submenu_guru,
                'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php', 'koreksi_soal.php', 'cetak_ljk.php', 'detail_koreksi.php', 'scan_koreksi.php', 'tugas.php', 'detail_tugas.php', 'bank_soal.php', 'preview_bank_soal.php', 'generate_soal.php', 'generate_perangkat.php', 'bahan_ajar.php', 'catatan_perkembangan.php', 'data_perkembangan.php', 'komunikasi_kelas.php', 'diskusi.php'])
            ],
            [
                'title' => 'Pengelolaan Kelas',
                'icon' => 'fas fa-user-graduate',
                'submenu' => $pengelolaan_kelas_submenu_guru,
                'active' => in_array($current_page, ['komunikasi_ortu.php', 'agenda_kelas.php', 'jadwal_piket_kelas.php', 'projek_kokurikuler.php', 'data_projek.php', 'struktur_kelas.php', 'kelompok_belajar.php'])
            ],
            [
                'title' => 'Forum Guru',
                'icon' => 'fas fa-comments',
                'url' => '../guru/forum.php',
                'badge' => $forum_badge,
                'active' => $current_page === 'forum.php'
            ],
            [
                'title' => 'Data Utama',
                'icon' => 'fas fa-database',
                'submenu' => [
                    ['title' => 'Mata Pelajaran', 'url' => '../admin/mata_pelajaran.php?session_type=guru', 'active' => $current_page === 'mata_pelajaran.php'],
                    ['title' => 'Kalender Pendidikan', 'url' => '../admin/kalender_pendidikan.php?session_type=guru', 'active' => $current_page === 'kalender_pendidikan.php']
                ],
                'active' => in_array($current_page, ['mata_pelajaran.php', 'kalender_pendidikan.php'])
            ],
            [
                'title' => 'Kehadiran',
                'icon' => 'fas fa-calendar-check',
                'submenu' => $absensi_submenu_guru,
                'active' => in_array($current_page, ['absensi_kelas.php', 'rekap_absensi.php', 'sholat_berjamaah.php', 'rekap_sholat.php', 'sholat_dhuha.php', 'rekap_sholat_dhuha.php', 'absensi_les_siswa.php', 'rekap_absensi_les_siswa.php', 'rekap_absensi_les_guru.php'])
            ],
            [
                'title' => 'Ekstrakurikuler',
                'icon' => 'fas fa-users',
                'submenu' => $ekstrakurikuler_submenu_guru,
                'active' => in_array($current_page, ['data_ekstrakurikuler.php', 'data_pembina_ekstrakurikuler.php', 'data_anggota_ekskul.php', 'data_anggota_pencak_silat.php', 'data_anggota_rebana.php']) || $is_ekskul_kehadiran_page
            ],
            [
                'title' => 'Pramuka',
                'icon' => 'fas fa-campground',
                'submenu' => $pramuka_submenu_guru,
                'active' => in_array($current_page, ['data_pembina_pramuka.php', 'data_barung.php', 'absensi_latihan_pramuka.php', 'rekap_absensi_latihan_pramuka.php', 'syarat_kecakapan_umum.php', 'surat_keterangan.php'])
            ],
            [
                'title' => 'Jadwal',
                'icon' => 'fas fa-calendar-alt',
                'submenu' => [
                    ['title' => 'Jadwal Reguler', 'url' => '../guru/jadwal_reguler.php', 'active' => $current_page === 'jadwal_reguler.php'],
                    ['title' => 'Jadwal Ramadhan', 'url' => '../guru/jadwal_ramadhan.php', 'active' => $current_page === 'jadwal_ramadhan.php'],
                    ['title' => 'Jadwal Imam Dhuha', 'url' => '../admin/jadwal_imam.php?session_type=guru', 'active' => $current_page === 'jadwal_imam.php'],
                    ['title' => 'Jadwal Seragam Guru', 'url' => '../admin/jadwal_seragam.php?session_type=guru', 'active' => $current_page === 'jadwal_seragam.php'],
                    ['title' => 'Jadwal Seragam Siswa', 'url' => '../admin/jadwal_seragam_siswa.php?session_type=guru', 'active' => $current_page === 'jadwal_seragam_siswa.php'],
                    ['title' => 'Jadwal Piket', 'url' => '../admin/jadwal_piket.php?session_type=guru', 'active' => $current_page === 'jadwal_piket.php'],
                    ['title' => 'Jadwal Pembina Upacara', 'url' => '../admin/jadwal_pembina_upacara.php?session_type=guru', 'active' => $current_page === 'jadwal_pembina_upacara.php']
                ],
                'active' => in_array($current_page, ['jadwal_reguler.php', 'jadwal_ramadhan.php', 'jadwal_imam.php', 'jadwal_seragam.php', 'jadwal_seragam_siswa.php', 'jadwal_piket.php', 'jadwal_pembina_upacara.php'])
            ],
            [
                'title' => 'Nilai Siswa',
                'icon' => 'fas fa-graduation-cap',
                'submenu' => $nilai_submenu_guru,
                'active' => in_array($current_page, $nilai_urls_guru)
            ],
            [
                'title' => 'Remidial',
                'icon' => 'fas fa-notes-medical',
                'submenu' => [
                    ['title' => 'Program Remidi', 'url' => '../guru/program_remidi.php', 'active' => $current_page === 'program_remidi.php'],
                    ['title' => 'Program Pengayaan', 'url' => '../guru/program_pengayaan.php', 'active' => $current_page === 'program_pengayaan.php']
                ],
                'active' => in_array($current_page, ['program_remidi.php', 'program_pengayaan.php'])
            ],
        ];

        $menu_items[] = [
            'title' => 'Keuangan',
            'icon' => 'fas fa-money-bill-wave',
            'submenu' => [
                    ['title' => 'RAB Madrasah', 'url' => '../admin/rab_madrasah.php', 'active' => $current_page === 'rab_madrasah.php'],
                ['title' => 'RAB Ekstrakurikuler', 'url' => '../admin/rab_ekstrakurikuler.php', 'active' => $current_page === 'rab_ekstrakurikuler.php'],
                ['title' => 'RAB Ujian', 'url' => '../admin/rab_ujian.php', 'active' => $current_page === 'rab_ujian.php'],
                ['title' => 'Data Gaji Guru', 'url' => '../guru/data_gaji.php', 'active' => $current_page === 'data_gaji.php']
            ],
            'active' => in_array($current_page, ['kategori_anggaran.php', 'rab_madrasah.php', 'rab_ekstrakurikuler.php', 'rab_ujian.php', 'data_gaji.php'])
        ];

        // Jurnal menu for all teachers (sudah digabung ke Pembelajaran)
        if ($is_grade_6_guru) {
            // Add Jadwal Les into Jadwal submenu for Grade 6 Teachers
            foreach ($menu_items as &$m_item) {
                if ($m_item['title'] === 'Jadwal') {
                    $m_item['submenu'][] = ['title' => 'Jadwal Les Kelas 6', 'url' => '../guru/jadwal_les.php', 'active' => $current_page === 'jadwal_les.php'];
                    break;
                }
            }
        }

        $menu_items[] = [
            'title' => 'Profil',
            'icon' => 'fas fa-user',
            'url' => '../guru/profil.php',
            'active' => $current_page === 'profil.php'
        ];
        $menu_items[] = [
            'title' => 'Logout',
            'icon' => 'fas fa-sign-out-alt',
            'url' => '#',
            'active' => false,
            'attributes' => 'onclick="confirmLogoutInline(\'../logout.php?level=' . htmlspecialchars($user_level, ENT_QUOTES, 'UTF-8') . '\'); return false;"'
        ];

        // Urutkan menu guru: Dashboard -> Data Utama -> [Tengah urut ASC] -> Profil -> Logout
        $dashboard_guru = null;
        $data_utama_guru = null;
        $profil_guru = null;
        $logout_guru = null;
        $middle_guru = [];

        foreach ($menu_items as $m) {
            $t = trim((string)($m['title'] ?? ''));
            if (strcasecmp($t, 'Dashboard') === 0) {
                $dashboard_guru = $m;
            } elseif (strcasecmp($t, 'Data Utama') === 0) {
                $data_utama_guru = $m;
            } elseif (strcasecmp($t, 'Profil') === 0 || strcasecmp($t, 'Profil & Pengaturan') === 0) {
                $profil_guru = $m;
            } elseif (strcasecmp($t, 'Logout') === 0) {
                $logout_guru = $m;
            } else {
                $middle_guru[] = $m;
            }
        }

        usort($middle_guru, static function ($a, $b) {
            return strcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
        });

        $menu_items = [];
        if ($dashboard_guru) $menu_items[] = $dashboard_guru;
        if ($data_utama_guru) $menu_items[] = $data_utama_guru;
        foreach ($middle_guru as $mi) {
            $menu_items[] = $mi;
        }
        if ($profil_guru) $menu_items[] = $profil_guru;
        if ($logout_guru) $menu_items[] = $logout_guru;
        break;
        
    case 'wali':
        $is_grade_6 = false;
        $is_wali_pembina_pramuka = is_current_guru_pembina_pramuka($pdo);
        $is_bendahara = isBendahara($pdo);
        
        // Cek jika Wali Kelas 6
        if (isset($_SESSION['nama_guru'])) {
            $stmt_cls = $pdo->prepare("SELECT nama_kelas FROM tb_kelas WHERE wali_kelas = ?");
            $stmt_cls->execute([$_SESSION['nama_guru']]);
            $cls = $stmt_cls->fetch(PDO::FETCH_ASSOC);
            if ($cls) {
                $nk = strtoupper($cls['nama_kelas']);
                if (strpos($nk, '6') !== false || strpos($nk, 'VI') !== false) {
                    $is_grade_6 = true;
                }
            }
        }

        // Cek jika Guru Mapel Kelas 6 (Wali juga Guru)
        if (!$is_grade_6 && isset($_SESSION['user_id'])) {
            $id_guru_check = $_SESSION['user_id'];
            if (isset($_SESSION['login_source']) && $_SESSION['login_source'] == 'tb_pengguna') {
                $stmt_uid = $pdo->prepare("SELECT id_guru FROM tb_pengguna WHERE id_pengguna = ?");
                $stmt_uid->execute([$_SESSION['user_id']]);
                $id_guru_check = $stmt_uid->fetchColumn();
            }
            
            if ($id_guru_check) {
                $stmt_g = $pdo->prepare("SELECT mengajar FROM tb_guru WHERE id_guru = ?");
                $stmt_g->execute([$id_guru_check]);
                $mengajar_json = $stmt_g->fetchColumn();
                $mengajar_arr = json_decode($mengajar_json, true) ?? [];
                
                if (!empty($mengajar_arr)) {
                    $placeholders = str_repeat('?,', count($mengajar_arr) - 1) . '?';
                    $params = array_merge($mengajar_arr, $mengajar_arr);
                    $stmt_cls = $pdo->prepare("SELECT nama_kelas FROM tb_kelas WHERE id_kelas IN ($placeholders) OR nama_kelas IN ($placeholders)");
                    $stmt_cls->execute($params);
                    $classes_taught = $stmt_cls->fetchAll(PDO::FETCH_COLUMN);
                    
                    foreach ($classes_taught as $nk) {
                        $nk = strtoupper($nk);
                        if (strpos($nk, '6') !== false || strpos($nk, 'VI') !== false) {
                            $is_grade_6 = true;
                            break;
                        }
                    }
                }
            }
        }
        
        // Gunakan file guru agar wali bisa input nilai sebagai guru mapel
        $nilai_submenu = [
             ['title' => 'Nilai Harian', 'url' => '../guru/nilai_harian.php?session_type=wali', 'active' => $current_page === 'nilai_harian.php'],
             ['title' => 'Nilai Tengah Semester', 'url' => '../guru/nilai_uts.php?session_type=wali', 'active' => $current_page === 'nilai_uts.php'],
             ['title' => 'Nilai Akhir Semester', 'url' => '../guru/nilai_uas.php?session_type=wali', 'active' => $current_page === 'nilai_uas.php'],
             ['title' => 'Nilai Akhir Tahun', 'url' => '../guru/nilai_pat.php?session_type=wali', 'active' => $current_page === 'nilai_pat.php'],
             ['title' => 'Nilai Kokurikuler', 'url' => '../guru/nilai_kokurikuler.php?session_type=wali', 'active' => $current_page === 'nilai_kokurikuler.php']
        ];
        
        if ($is_grade_6) {
             $nilai_submenu[] = ['title' => 'Nilai Pra Ujian', 'url' => '../guru/nilai_pra_ujian.php?session_type=wali', 'active' => $current_page === 'nilai_pra_ujian.php'];
             $nilai_submenu[] = ['title' => 'Nilai Ujian', 'url' => '../guru/nilai_ujian.php?session_type=wali', 'active' => $nilai_ujian_biasa_menu_active];
             $nilai_submenu[] = ['title' => 'Nilai Ujian Praktik', 'url' => '../guru/nilai_ujian.php?session_type=wali&nilai_mode=praktik', 'active' => $nilai_ujian_praktik_menu_active];
        }

        // Menu Rekap Nilai untuk wali kelas
        $nilai_submenu[] = ['title' => 'Rekap Nilai', 'url' => '../guru/rekap_nilai.php?session_type=wali', 'active' => $current_page === 'rekap_nilai.php'];
        
        $nilai_urls = array_map(function($item) {
            return basename($item['url']);
        }, $nilai_submenu);

        $absensi_submenu_wali = [
            ['title' => 'Kehadiran Harian', 'url' => '../wali/absensi_kelas.php', 'active' => $current_page === 'absensi_kelas.php'],
            ['title' => 'Kehadiran Sholat Berjamaah', 'url' => '../wali/sholat_berjamaah.php', 'active' => $current_page === 'sholat_berjamaah.php'],
            ['title' => 'Kehadiran Sholat Dhuha', 'url' => '../wali/sholat_dhuha.php', 'active' => $current_page === 'sholat_dhuha.php'],
            ['title' => 'Rekap Kehadiran', 'url' => '../wali/rekap_absensi.php', 'active' => $current_page === 'rekap_absensi.php'],
            ['title' => 'Rekap Sholat Berjamaah', 'url' => '../wali/rekap_sholat.php', 'active' => $current_page === 'rekap_sholat.php'],
            ['title' => 'Rekap Sholat Dhuha', 'url' => '../wali/rekap_sholat_dhuha.php', 'active' => $current_page === 'rekap_sholat_dhuha.php']
        ];

        if ($is_grade_6) {
            $absensi_submenu_wali[] = ['title' => 'Kehadiran Les Siswa', 'url' => '../admin/absensi_les_siswa.php?session_type=wali', 'active' => $current_page === 'absensi_les_siswa.php'];
            $absensi_submenu_wali[] = ['title' => 'Rekap Kehadiran Les', 'url' => '../admin/rekap_absensi_les_siswa.php?session_type=wali', 'active' => $current_page === 'rekap_absensi_les_siswa.php'];
            $absensi_submenu_wali[] = ['title' => 'Rekap Kehadiran Les Guru', 'url' => '../admin/rekap_absensi_les_guru.php?session_type=wali', 'active' => $current_page === 'rekap_absensi_les_guru.php'];
        }

        // Urutkan submenu Kehadiran wali secara ascending
        usort($absensi_submenu_wali, static function ($a, $b) {
            return strcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
        });

        $data_utama_submenu_wali = [
            ['title' => 'Mata Pelajaran', 'url' => '../admin/mata_pelajaran.php?session_type=wali', 'active' => $current_page === 'mata_pelajaran.php'],
            ['title' => 'Kalender Pendidikan', 'url' => '../admin/kalender_pendidikan.php?session_type=wali', 'active' => $current_page === 'kalender_pendidikan.php']
        ];
        if ($is_grade_6) {
            $data_utama_submenu_wali[] = ['title' => 'Data Nilai Ujian', 'url' => '../admin/data_nilai_ujian.php?session_type=wali', 'active' => $current_page === 'data_nilai_ujian.php'];
            $data_utama_submenu_wali[] = ['title' => 'Data Peserta Ujian', 'url' => '../admin/data_peserta_ujian.php?session_type=wali', 'active' => $current_page === 'data_peserta_ujian.php'];
        }

        // Urutkan submenu Data Utama wali secara ascending
        usort($data_utama_submenu_wali, static function ($a, $b) {
            return strcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
        });

        $data_utama_urls_wali = array_map(function($item) {
            return basename($item['url']);
        }, $data_utama_submenu_wali);
        $ekstrakurikuler_submenu_wali = sort_ekskul_submenu_by_title([
            ['title' => 'Data Ekstrakurikuler', 'url' => '../admin/data_ekstrakurikuler.php?session_type=wali', 'active' => $current_page === 'data_ekstrakurikuler.php'],
            ['title' => 'Data Pembina Ekskul', 'url' => '../admin/data_pembina_ekstrakurikuler.php?session_type=wali', 'active' => $current_page === 'data_pembina_ekstrakurikuler.php'],
            ...build_ekskul_anggota_menu($pdo ?? null, 'wali'),
        ]);
        $pramuka_submenu_wali = [
            ['title' => 'Data Pembina Pramuka', 'url' => '../admin/data_pembina_pramuka.php?session_type=wali', 'active' => $current_page === 'data_pembina_pramuka.php'],
            ['title' => 'Data Anggota Pramuka', 'url' => '../admin/data_barung.php?session_type=wali', 'active' => $current_page === 'data_barung.php'],
            ['title' => 'Kehadiran Latihan', 'url' => '../admin/absensi_latihan_pramuka.php?session_type=wali', 'active' => $current_page === 'absensi_latihan_pramuka.php'],
            ['title' => 'Rekap Kehadiran Latihan', 'url' => '../admin/rekap_absensi_latihan_pramuka.php?session_type=wali', 'active' => $current_page === 'rekap_absensi_latihan_pramuka.php'],
        ];
        if ($is_wali_pembina_pramuka) {
            $pramuka_submenu_wali[] = ['title' => 'Syarat Kecakapan Umum', 'url' => '../admin/syarat_kecakapan_umum.php?session_type=wali', 'active' => $current_page === 'syarat_kecakapan_umum.php'];
            $pramuka_submenu_wali[] = ['title' => 'Surat Keterangan', 'url' => '../admin/surat_keterangan.php?session_type=wali', 'active' => $current_page === 'surat_keterangan.php'];
        }

        $pembelajaran_submenu_wali = [
            ['title' => 'Data Buku Ajar', 'url' => '../guru/buku_ajar.php?session_type=wali', 'active' => $current_page === 'buku_ajar.php'],
            ['title' => 'Jurnal Mengajar', 'url' => '../guru/jurnal_mengajar.php?session_type=wali', 'active' => $current_page === 'jurnal_mengajar.php'],
            ['title' => 'Perangkat Pembelajaran', 'url' => '../guru/perangkat_pembelajaran.php?session_type=wali', 'active' => in_array($current_page, ['perangkat_pembelajaran.php', 'preview_perangkat.php'])],
            ['title' => 'Koreksi Soal', 'url' => '../guru/koreksi_soal.php?session_type=wali', 'active' => in_array($current_page, ['koreksi_soal.php', 'cetak_ljk.php', 'detail_koreksi.php', 'scan_koreksi.php'])],
            ['title' => 'Tugas Siswa', 'url' => '../guru/tugas.php?session_type=wali', 'active' => in_array($current_page, ['tugas.php', 'detail_tugas.php'])],
            ['title' => 'Bank Soal', 'url' => '../guru/bank_soal.php?session_type=wali', 'active' => in_array($current_page, ['bank_soal.php', 'preview_bank_soal.php'])],
            ['title' => 'Bahan Ajar', 'url' => '../guru/bahan_ajar.php?session_type=wali', 'active' => $current_page === 'bahan_ajar.php'],
            ['title' => 'Catatan Perkembangan', 'url' => '../guru/catatan_perkembangan.php?session_type=wali', 'active' => $current_page === 'catatan_perkembangan.php'],
            ['title' => 'Data Perkembangan', 'url' => '../guru/data_perkembangan.php?session_type=wali', 'active' => $current_page === 'data_perkembangan.php'],
            ['title' => 'Komunikasi Kelas', 'url' => '../guru/komunikasi_kelas.php?session_type=wali', 'active' => $current_page === 'komunikasi_kelas.php'],
            ['title' => 'Diskusi Kelas', 'url' => '../guru/diskusi.php?session_type=wali', 'badge' => $diskusi_badge, 'active' => $current_page === 'diskusi.php'],
        ];
        if ($is_grade_6) {
            $pembelajaran_submenu_wali[] = ['title' => 'Jurnal Les', 'url' => '../guru/jurnal_les.php?session_type=wali', 'active' => $current_page === 'jurnal_les.php'];
        }
        usort($pembelajaran_submenu_wali, static function ($a, $b) { return strcasecmp($a['title'] ?? '', $b['title'] ?? ''); });

        $pengelolaan_kelas_submenu_wali = [
            ['title' => 'Agenda Kelas', 'url' => '../wali/agenda_kelas.php', 'active' => $current_page === 'agenda_kelas.php'],
            ['title' => 'Data Konseling', 'url' => '../wali/data_konseling.php', 'active' => $current_page === 'data_konseling.php'],
            ['title' => 'Data Pelanggaran', 'url' => '../wali/data_pelanggaran.php', 'active' => $current_page === 'data_pelanggaran.php'],
            ['title' => 'Data Pembinaan', 'url' => '../wali/data_pembinaan.php', 'active' => $current_page === 'data_pembinaan.php'],
            ['title' => 'Data Tindak Lanjut', 'url' => '../wali/data_tindak_lanjut.php', 'active' => $current_page === 'data_tindak_lanjut.php'],
            ['title' => 'Jadwal Piket', 'url' => '../wali/jadwal_piket_kelas.php', 'active' => $current_page === 'jadwal_piket_kelas.php'],
            ['title' => 'Kelompok Belajar', 'url' => '../guru/kelompok_belajar.php?session_type=wali', 'active' => $current_page === 'kelompok_belajar.php'],
            ['title' => 'Komunikasi Orang Tua', 'url' => '../wali/komunikasi_ortu.php', 'active' => $current_page === 'komunikasi_ortu.php'],
            ['title' => 'Konseling Siswa', 'url' => '../wali/konseling_awal.php', 'active' => $current_page === 'konseling_awal.php'],
            ['title' => 'Pelanggaran Siswa', 'url' => '../wali/pelanggaran_siswa.php', 'active' => $current_page === 'pelanggaran_siswa.php'],
            ['title' => 'Pembinaan Siswa', 'url' => '../wali/pembinaan_siswa.php', 'active' => $current_page === 'pembinaan_siswa.php'],
            ['title' => 'Tindak Lanjut Pembinaan', 'url' => '../wali/tindak_lanjut.php', 'active' => $is_wali_tl_page],
            ['title' => 'Projek / Kokurikuler', 'url' => '../wali/projek_kokurikuler.php', 'active' => $current_page === 'projek_kokurikuler.php'],
            ['title' => 'Data Projek Kokurikuler', 'url' => '../wali/data_projek.php', 'active' => $current_page === 'data_projek.php'],
            ['title' => 'Struktur Kelas', 'url' => '../admin/struktur_kelas.php?session_type=wali', 'active' => $current_page === 'struktur_kelas.php'],
        ];

        $menu_items = [
            [
                'title' => 'Dashboard',
                'icon' => 'fas fa-fire',
                'url' => '../wali/dashboard.php',
                'active' => $current_page === 'dashboard.php'
            ],
            [
                'title' => 'Pengelolaan Kelas',
                'icon' => 'fas fa-user-graduate',
                'submenu' => $pengelolaan_kelas_submenu_wali,
                'active' => (in_array($current_page, ['pembinaan_siswa.php', 'data_pembinaan.php', 'pelanggaran_siswa.php', 'data_pelanggaran.php', 'konseling_awal.php', 'data_konseling.php', 'data_tindak_lanjut.php', 'struktur_kelas.php', 'komunikasi_ortu.php', 'agenda_kelas.php', 'jadwal_piket_kelas.php', 'projek_kokurikuler.php', 'data_projek.php', 'kelompok_belajar.php']) || $is_wali_tl_page)
            ],
            [
                'title' => 'Pembelajaran',
                'icon' => 'fas fa-chalkboard-teacher',
                'submenu' => $pembelajaran_submenu_wali,
                'active' => in_array($current_page, ['koreksi_soal.php', 'cetak_ljk.php', 'detail_koreksi.php', 'scan_koreksi.php', 'jurnal_mengajar.php', 'jurnal_les.php', 'perangkat_pembelajaran.php', 'preview_perangkat.php', 'tugas.php', 'detail_tugas.php', 'bank_soal.php', 'preview_bank_soal.php', 'generate_soal.php', 'generate_perangkat.php', 'bahan_ajar.php', 'catatan_perkembangan.php', 'data_perkembangan.php', 'komunikasi_kelas.php', 'diskusi.php'])
            ],
            [
                'title' => 'Forum Guru',
                'icon' => 'fas fa-comments',
                'url' => '../guru/forum.php?session_type=wali',
                'badge' => $forum_badge,
                'active' => $current_page === 'forum.php'
            ],
            [
                'title' => 'Data Utama',
                'icon' => 'fas fa-database',
                'submenu' => $data_utama_submenu_wali,
                'active' => in_array($current_page, $data_utama_urls_wali)
            ],
            [
                'title' => 'Kehadiran',
                'icon' => 'fas fa-calendar-check',
                'submenu' => $absensi_submenu_wali,
                'active' => in_array($current_page, ['absensi_kelas.php', 'rekap_absensi.php', 'sholat_berjamaah.php', 'rekap_sholat.php', 'sholat_dhuha.php', 'rekap_sholat_dhuha.php', 'absensi_les_siswa.php', 'rekap_absensi_les_siswa.php', 'rekap_absensi_les_guru.php'])
            ],
            [
                'title' => 'Ekstrakurikuler',
                'icon' => 'fas fa-users',
                'submenu' => $ekstrakurikuler_submenu_wali,
                'active' => in_array($current_page, ['data_ekstrakurikuler.php', 'data_pembina_ekstrakurikuler.php', 'data_anggota_ekskul.php', 'data_anggota_pencak_silat.php', 'data_anggota_rebana.php']) || $is_ekskul_kehadiran_page
            ],
            [
                'title' => 'Pramuka',
                'icon' => 'fas fa-campground',
                'submenu' => $pramuka_submenu_wali,
                'active' => in_array($current_page, ['data_pembina_pramuka.php', 'data_barung.php', 'absensi_latihan_pramuka.php', 'rekap_absensi_latihan_pramuka.php', 'syarat_kecakapan_umum.php', 'surat_keterangan.php'])
            ],
            [
                'title' => 'Jadwal',
                'icon' => 'fas fa-calendar-alt',
                'submenu' => [
                    ['title' => 'Jadwal Reguler', 'url' => '../wali/jadwal_reguler.php', 'active' => $current_page === 'jadwal_reguler.php'],
                    ['title' => 'Jadwal Ramadhan', 'url' => '../wali/jadwal_ramadhan.php', 'active' => $current_page === 'jadwal_ramadhan.php'],
                    ['title' => 'Jadwal Imam Dhuha', 'url' => '../admin/jadwal_imam.php?session_type=wali', 'active' => $current_page === 'jadwal_imam.php'],
                    ['title' => 'Jadwal Seragam Guru', 'url' => '../admin/jadwal_seragam.php?session_type=wali', 'active' => $current_page === 'jadwal_seragam.php'],
                    ['title' => 'Jadwal Seragam Siswa', 'url' => '../admin/jadwal_seragam_siswa.php?session_type=wali', 'active' => $current_page === 'jadwal_seragam_siswa.php'],
                    ['title' => 'Jadwal Piket', 'url' => '../admin/jadwal_piket.php?session_type=wali', 'active' => $current_page === 'jadwal_piket.php'],
                    ['title' => 'Jadwal Pembina Upacara', 'url' => '../admin/jadwal_pembina_upacara.php?session_type=wali', 'active' => $current_page === 'jadwal_pembina_upacara.php']
                ],
                'active' => in_array($current_page, ['jadwal_reguler.php', 'jadwal_ramadhan.php', 'jadwal_imam.php', 'jadwal_seragam.php', 'jadwal_seragam_siswa.php', 'jadwal_piket.php', 'jadwal_pembina_upacara.php'])
            ],
            [
                'title' => 'Nilai Siswa',
                'icon' => 'fas fa-graduation-cap',
                'submenu' => $nilai_submenu,
                'active' => in_array($current_page, $nilai_urls)
            ],
            [
                'title' => 'Remidial',
                'icon' => 'fas fa-notes-medical',
                'submenu' => [
                    ['title' => 'Program Remidi', 'url' => '../guru/program_remidi.php?session_type=wali', 'active' => $current_page === 'program_remidi.php'],
                    ['title' => 'Program Pengayaan', 'url' => '../guru/program_pengayaan.php?session_type=wali', 'active' => $current_page === 'program_pengayaan.php']
                ],
                'active' => in_array($current_page, ['program_remidi.php', 'program_pengayaan.php'])
            ],
        ];

        $menu_items[] = [
            'title' => 'Keuangan',
            'icon' => 'fas fa-money-bill-wave',
            'submenu' => [
                ['title' => 'RAB Madrasah', 'url' => '../admin/rab_madrasah.php?session_type=wali', 'active' => $current_page === 'rab_madrasah.php'],
                ['title' => 'RAB Ekstrakurikuler', 'url' => '../admin/rab_ekstrakurikuler.php?session_type=wali', 'active' => $current_page === 'rab_ekstrakurikuler.php'],
                ['title' => 'RAB Ujian', 'url' => '../admin/rab_ujian.php?session_type=wali', 'active' => $current_page === 'rab_ujian.php'],
                ['title' => 'Data Gaji Guru', 'url' => '../guru/data_gaji.php?session_type=wali', 'active' => $current_page === 'data_gaji.php']
            ],
            'active' => in_array($current_page, ['kategori_anggaran.php', 'rab_madrasah.php', 'rab_ekstrakurikuler.php', 'rab_ujian.php', 'data_gaji.php'])
        ];



        if ($is_grade_6) {
            // Add Jadwal Les into Jadwal submenu for Grade 6 Wali
            foreach ($menu_items as &$m_item) {
                if ($m_item['title'] === 'Jadwal') {
                    $m_item['submenu'][] = ['title' => 'Jadwal Les Kelas 6', 'url' => '../wali/jadwal_les.php', 'active' => $current_page === 'jadwal_les.php'];
                    break;
                }
            }
        }

        $menu_items[] = [
            'title' => 'Profil & Pengaturan',
            'icon' => 'fas fa-user-cog',
            'url' => '../wali/profil.php?session_type=wali',
            'active' => $current_page === 'profil.php'
        ];
        $menu_items[] = [
            'title' => 'Logout',
            'icon' => 'fas fa-sign-out-alt',
            'url' => '#',
            'active' => false,
            'attributes' => 'onclick="confirmLogoutInline(\'../logout.php?level=' . htmlspecialchars($user_level, ENT_QUOTES, 'UTF-8') . '\'); return false;"'
        ];

        // Urutkan menu wali: Dashboard -> Data Utama -> [Tengah urut ASC] -> Profil & Pengaturan -> Logout
        $dashboard_wali = null;
        $data_utama_wali = null;
        $profil_wali = null;
        $logout_wali = null;
        $middle_wali = [];

        foreach ($menu_items as $m) {
            $t = trim((string)($m['title'] ?? ''));
            if (strcasecmp($t, 'Dashboard') === 0) {
                $dashboard_wali = $m;
            } elseif (strcasecmp($t, 'Data Utama') === 0) {
                $data_utama_wali = $m;
            } elseif (strcasecmp($t, 'Profil') === 0 || strcasecmp($t, 'Profil & Pengaturan') === 0) {
                $profil_wali = $m;
            } elseif (strcasecmp($t, 'Logout') === 0) {
                $logout_wali = $m;
            } else {
                $middle_wali[] = $m;
            }
        }

        usort($middle_wali, static function ($a, $b) {
            return strcasecmp((string)($a['title'] ?? ''), (string)($b['title'] ?? ''));
        });

        $menu_items = [];
        if ($dashboard_wali) $menu_items[] = $dashboard_wali;
        if ($data_utama_wali) $menu_items[] = $data_utama_wali;
        foreach ($middle_wali as $mi) {
            $menu_items[] = $mi;
        }
        if ($profil_wali) $menu_items[] = $profil_wali;
        if ($logout_wali) $menu_items[] = $logout_wali;
        break;

    case 'siswa':
        // Check for Grade 6
        $is_grade_6_siswa = false;
        if (isset($_SESSION['user_id'])) {
            $stmt_cls = $pdo->prepare("SELECT k.nama_kelas FROM tb_siswa s JOIN tb_kelas k ON s.id_kelas = k.id_kelas WHERE s.id_siswa = ?");
            $stmt_cls->execute([$_SESSION['user_id']]);
            $cls_name = $stmt_cls->fetchColumn();
            if ($cls_name) {
                $cls_name = strtoupper($cls_name);
                if (strpos($cls_name, '6') !== false || strpos($cls_name, 'VI') !== false) {
                    $is_grade_6_siswa = true;
                }
            }
        }

        $nilai_submenu_siswa = [
            ['title' => 'Rekap Nilai', 'url' => '../siswa/rekap_nilai.php', 'active' => $current_page === 'rekap_nilai.php']
        ];

        if ($is_grade_6_siswa) {
            $nilai_submenu_siswa[] = ['title' => 'Nilai Pra Ujian', 'url' => '../siswa/nilai_pra_ujian.php', 'active' => $current_page === 'nilai_pra_ujian.php'];
            $nilai_submenu_siswa[] = ['title' => 'Nilai Ujian', 'url' => '../siswa/nilai_ujian.php', 'active' => $nilai_ujian_biasa_menu_active];
            $nilai_submenu_siswa[] = ['title' => 'Nilai Ujian Praktik', 'url' => '../siswa/nilai_ujian.php?nilai_mode=praktik', 'active' => $nilai_ujian_praktik_menu_active];
        }

        // Hitung tugas siswa yang belum dikumpulkan
        $tugas_belum_kumpul = 0;
        if (!empty($_SESSION['user_id'])) {
            try {
                $stKls = $pdo->prepare("SELECT id_kelas FROM tb_siswa WHERE id_siswa = ?");
                $stKls->execute([(int)$_SESSION['user_id']]);
                $skls = (int)$stKls->fetchColumn();
                if ($skls > 0) {
                    $stCnt = $pdo->prepare("
                        SELECT COUNT(*)
                        FROM tb_tugas t
                        LEFT JOIN tb_tugas_pengumpulan tp ON tp.id_tugas = t.id AND tp.id_siswa = ?
                        WHERE t.id_kelas = ? AND t.status = 'Aktif' AND tp.id IS NULL
                    ");
                    $stCnt->execute([(int)$_SESSION['user_id'], $skls]);
                    $tugas_belum_kumpul = (int)$stCnt->fetchColumn();
                }
            } catch (Throwable $e) {}
        }

        $menu_items = [
            [
                'title' => 'Dashboard',
                'icon' => 'fas fa-fire',
                'url' => '../siswa/dashboard.php',
                'active' => $current_page === 'dashboard.php'
            ],
            [
                'title' => 'Tugas Siswa',
                'icon' => 'fas fa-tasks',
                'badge' => $tugas_belum_kumpul > 0 ? $tugas_belum_kumpul : null,
                'url' => '../siswa/tugas.php',
                'active' => $current_page === 'tugas.php'
            ],
            [
                'title' => 'Bahan Ajar',
                'icon' => 'fas fa-book-reader',
                'url' => '../siswa/bahan_ajar.php',
                'active' => $current_page === 'bahan_ajar.php'
            ],
            [
                'title' => 'Diskusi Kelas',
                'icon' => 'fas fa-comments',
                'url' => '../siswa/diskusi.php',
                'badge' => $diskusi_badge,
                'active' => $current_page === 'diskusi.php'
            ],
            [
                'title' => 'Kehadiran',
                'icon' => 'fas fa-calendar-check',
                'submenu' => [
                    ['title' => 'Rekap Kehadiran Harian', 'url' => '../siswa/rekap_absensi.php', 'active' => $current_page === 'rekap_absensi.php'],
                    ['title' => 'Rekap Sholat Berjamaah', 'url' => '../siswa/rekap_sholat.php', 'active' => $current_page === 'rekap_sholat.php'],
                    ['title' => 'Rekap Sholat Dhuha', 'url' => '../siswa/rekap_sholat_dhuha.php', 'active' => $current_page === 'rekap_sholat_dhuha.php']
                ],
                'active' => in_array($current_page, ['rekap_absensi.php', 'rekap_sholat.php', 'rekap_sholat_dhuha.php', 'rekap_absensi_les.php'])
            ],
            [
                'title' => 'Jadwal',
                'icon' => 'fas fa-calendar-alt',
                'submenu' => [
                    ['title' => 'Jadwal Pelajaran', 'url' => '../siswa/jadwal_pelajaran.php', 'active' => $current_page === 'jadwal_pelajaran.php'],
                    ['title' => 'Jadwal Seragam Siswa', 'url' => '../admin/jadwal_seragam_siswa.php?session_type=siswa', 'active' => $current_page === 'jadwal_seragam_siswa.php']
                ],
                'active' => in_array($current_page, ['jadwal_pelajaran.php', 'jadwal_les.php', 'jadwal_seragam_siswa.php'])
            ],
            [
                'title' => 'Nilai Siswa',
                'icon' => 'fas fa-book',
                'submenu' => $nilai_submenu_siswa,
                'active' => in_array($current_page, ['rekap_nilai.php', 'nilai_pra_ujian.php', 'nilai_ujian.php'])
            ],
            [
                'title' => 'Keuangan',
                'icon' => 'fas fa-money-bill-wave',
                'submenu' => array_filter([
                    ['title' => 'Tagihan Siswa', 'url' => '../siswa/tagihan_siswa.php', 'active' => $current_page === 'tagihan_siswa.php'],
                    ['title' => 'Laporan Pembayaran', 'url' => '../siswa/laporan_pembayaran.php', 'active' => $current_page === 'laporan_pembayaran.php'],
                    ['title' => 'Tabungan Siswa', 'url' => '../siswa/tabungan_siswa.php', 'active' => $current_page === 'tabungan_siswa.php'],
                    $is_grade_6_siswa ? ['title' => 'Biaya Ujian', 'url' => '../siswa/biaya_ujian.php', 'active' => $current_page === 'biaya_ujian.php'] : null
                ]),
                'active' => in_array($current_page, ['tagihan_siswa.php', 'laporan_pembayaran.php', 'tabungan_siswa.php', 'biaya_ujian.php'])
            ],
            [
                'title' => 'Kalender Pendidikan',
                'icon' => 'fas fa-calendar-alt',
                'url' => '../admin/kalender_pendidikan.php?session_type=siswa',
                'active' => $current_page === 'kalender_pendidikan.php'
            ],
            [
                'title' => 'Profil',
                'icon' => 'fas fa-user-circle',
                'url' => '../siswa/profil.php',
                'active' => $current_page === 'profil.php'
            ]
        ];

        if ($is_grade_6_siswa) {
            // Slot navigasi Info Kelulusan diganti Diskusi Kelas di posisi atas (hindari duplikat).
            $menu_items = array_values(array_filter($menu_items, static function ($it) {
                return ($it['title'] ?? '') !== 'Diskusi Kelas';
            }));
            array_splice($menu_items, 1, 0, [[
                'title' => 'Diskusi Kelas',
                'icon' => 'fas fa-comments',
                'url' => '../siswa/diskusi.php',
                'badge' => $diskusi_badge,
                'active' => $current_page === 'diskusi.php'
            ]]);
            // Add Jadwal Les into Jadwal submenu for Grade 6 Students
            foreach ($menu_items as &$m_item) {
                if ($m_item['title'] === 'Jadwal') {
                    $m_item['submenu'][] = ['title' => 'Jadwal Les Kelas 6', 'url' => '../siswa/jadwal_les.php', 'active' => $current_page === 'jadwal_les.php'];
                }
                if ($m_item['title'] === 'Kehadiran') {
                    $m_item['submenu'][] = ['title' => 'Rekap Kehadiran Les', 'url' => '../siswa/rekap_absensi_les.php', 'active' => $current_page === 'rekap_absensi_les.php'];
                }
            }
        }

        $menu_items[] = [
            'title' => 'Logout',
            'icon' => 'fas fa-sign-out-alt',
            'url' => '#',
            'active' => false,
            'attributes' => 'onclick="confirmLogoutInline(\'../logout.php?level=' . htmlspecialchars($user_level, ENT_QUOTES, 'UTF-8') . '\'); return false;"'
        ];
        break;

    default:
        $menu_items = [];
        break;
}

// Automatically set parent active if any child is active
foreach ($menu_items as &$item) {
    if (isset($item['submenu']) && is_array($item['submenu'])) {
        foreach ($item['submenu'] as $subitem) {
            if (isset($subitem['active']) && $subitem['active']) {
                $item['active'] = true;
                break;
            }
        }
    }
}
unset($item);

// Hide menus whose feature is not entitled by the signed package config.
// Pages/APIs are still blocked server-side; this only prevents dead menu links.
if (!function_exists('simad_sidebar_menu_url_allowed')) {
    function simad_sidebar_menu_url_allowed(?string $url): bool
    {
        if (function_exists('simad_feature_menu_allowed')) {
            return simad_feature_menu_allowed($url);
        }
        return true;
    }
}

foreach ($menu_items as $idx => $item) {
    if (isset($item['submenu']) && is_array($item['submenu'])) {
        $filtered = [];
        foreach ($item['submenu'] as $sub) {
            if (simad_sidebar_menu_url_allowed($sub['url'] ?? '')) {
                $filtered[] = $sub;
            }
        }
        if ($filtered === []) {
            unset($menu_items[$idx]);
            continue;
        }
        $menu_items[$idx]['submenu'] = $filtered;
    } elseif (!simad_sidebar_menu_url_allowed($item['url'] ?? '')) {
        unset($menu_items[$idx]);
    }
}
$menu_items = array_values($menu_items);

// Sort all menu items alphabetically, keeping Dashboard first and Logout last
sort_all_menu_items($menu_items);

// Helper tab mobile (klasifikasi kategori -> halaman list bertumpuk m_*.php)
require_once __DIR__ . '/mobile_tabs.php';

if (!function_exists('mapp_tile_url')) {
    // URL halaman list bertumpuk untuk satu judul grup kategori (menu asli sistem).
    function mapp_tile_url(string $group_title): string
    {
        $url = 'm_menu.php?g=' . urlencode(trim($group_title));
        return function_exists('app_url') ? app_url($url) : $url;
    }
}

if (!function_exists('get_app_menu_icon')) {
    function get_app_menu_icon(string $title, string $default_icon = ''): string
    {
        $map = [
            'dashboard' => 'bi bi-grid-1x2-fill',
            'beranda' => 'bi bi-house-door-fill',
            'forum guru' => 'bi bi-chat-square-dots-fill',
            'forum' => 'bi bi-chat-square-dots-fill',
            'profil & pengaturan' => 'bi bi-person-gear',
            'profil' => 'bi bi-person-circle',
            'data utama' => 'bi bi-collection-fill',
            'ekstrakurikuler' => 'bi bi-trophy-fill',
            'jadwal' => 'bi bi-calendar3',
            'kehadiran' => 'bi bi-calendar-check-fill',
            'keuangan' => 'bi bi-wallet2',
            'pembayaran siswa' => 'bi bi-cash-coin',
            'ringkasan spp' => 'bi bi-receipt-cutoff',
            'tabungan' => 'bi bi-piggy-bank-fill',
            'gaji guru' => 'bi bi-cash-stack',
            'honor & insentif' => 'bi bi-award-fill',
            'anggaran' => 'bi bi-cash-coin',
            'nilai siswa' => 'bi bi-mortarboard-fill',
            'pembelajaran' => 'bi bi-book-fill',
            'pengelolaan kelas' => 'bi bi-people-fill',
            'remidial' => 'bi bi-clipboard2-check-fill',
            'supervisi' => 'bi bi-shield-check',
            'arsip / surat' => 'bi bi-envelope-paper-fill',
            'surat' => 'bi bi-envelope-fill',
            'buku tamu' => 'bi bi-journal-bookmark-fill',
            'sarana & prasarana' => 'bi bi-box-seam-fill',
            'laporan' => 'bi bi-graph-up-arrow'
        ];
        $key = strtolower(trim($title));
        return $map[$key] ?? ($default_icon !== '' ? $default_icon : 'bi bi-grid-fill');
    }
}

if (!function_exists('get_mobile_menu_groups')) {
    function get_mobile_menu_groups(array $menu_items): array
    {
        $single = [];
        $grouped = [];
        foreach ($menu_items as $item) {
            if ($item['title'] === 'Logout') {
                continue;
            }
            $icon = get_app_menu_icon($item['title'] ?? '', $item['icon'] ?? '');
            $has_submenu = isset($item['submenu']) && is_array($item['submenu']);
            if ($has_submenu) {
                $grouped[] = [
                    'title' => $item['title'],
                    'icon' => $icon,
                    'items' => $item['submenu']
                ];
            } else {
                $single[] = [
                    'title' => $item['title'],
                    'icon' => $icon,
                    'url' => $item['url']
                ];
            }
        }
        return ['single' => $single, 'grouped' => $grouped];
    }
}

if (!function_exists('get_bottom_nav_quick_links')) {
    function get_mobile_menu_anchor_id(string $title): string
    {
        return 'menu-' . preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($title));
    }

    function get_bottom_nav_quick_links(array $menu_items, int $limit = 3): array
    {
        $links = [];
        $user_level = getUserLevel();

        $ordered_items = [];
        if (in_array($user_level, ['guru', 'wali'], true)) {
            // Khusus guru & wali: urutan bottom nav adalah Kehadiran, Nilai Siswa, Forum Guru
            $priority_titles = ['Kehadiran', 'Nilai Siswa', 'Forum Guru'];
            foreach ($priority_titles as $pt) {
                foreach ($menu_items as $item) {
                    if (($item['title'] ?? '') === $pt) {
                        $ordered_items[] = $item;
                        break;
                    }
                }
            }
            foreach ($menu_items as $item) {
                if (!in_array($item['title'] ?? '', $priority_titles, true)) {
                    $ordered_items[] = $item;
                }
            }
        } else {
            foreach ($menu_items as $item) {
                if (($item['title'] ?? '') === 'Kehadiran') {
                    $ordered_items[] = $item;
                    break;
                }
            }
            foreach ($menu_items as $item) {
                if (($item['title'] ?? '') !== 'Kehadiran') {
                    $ordered_items[] = $item;
                }
            }
        }

        foreach ($ordered_items as $item) {
            if ($item['title'] === 'Logout' || $item['title'] === 'Dashboard' || $item['title'] === 'Data Utama' || $item['title'] === 'Profil' || $item['title'] === 'Profil & Pengaturan') {
                continue;
            }

            // Untuk guru dan wali, jika ekstrakurikuler masih tersisa, skip agar Nilai Siswa dan Forum tetap prioritas
            if (in_array($user_level, ['guru', 'wali'], true) && $item['title'] === 'Ekstrakurikuler') {
                continue;
            }

            $title = $item['title'];
            $icon = get_app_menu_icon($title, $item['icon'] ?? '');
            $has_submenu = isset($item['submenu']) && is_array($item['submenu']) && count($item['submenu']) > 0;
            $url = $has_submenu ? $item['submenu'][0]['url'] : $item['url'];
            $display_title = $title;

            if ($title === 'Data Utama' || $title === 'Kehadiran') {
                $display_title = 'Kehadiran';
            }
            if ($has_submenu && function_exists('mapp_tile_url')) {
                // Grup kategori -> halaman list bertumpuk (bukan anchor dashboard).
                $url = mapp_tile_url($title);
            } else if ($has_submenu) {
                $url = 'dashboard.php#' . get_mobile_menu_anchor_id($title);
            }

            $links[] = [
                'title' => $display_title,
                'icon' => $icon,
                'url' => $url
            ];

            if (count($links) >= $limit) {
                break;
            }
        }
        return $links;
    }
}
?>

<div class="main-sidebar">
    <style>
        /* ── Glass Sidebar (Konsisten dengan Biru Header #6777ef) ─── */

        /* Brand / logo area */
        .main-sidebar .sidebar-brand,
        .main-sidebar .sidebar-brand-sm {
            background: linear-gradient(180deg, rgba(79, 99, 231, 0.96) 0%, rgba(61, 80, 214, 0.92) 100%) !important;
            backdrop-filter: blur(12px) !important;
            -webkit-backdrop-filter: blur(12px) !important;
            border-bottom: 1px solid rgba(255,255,255,0.14) !important;
        }
        .main-sidebar .sidebar-brand a,
        .main-sidebar .sidebar-brand span {
            color: #ffffff !important;
            letter-spacing: .5px !important;
            font-weight: 700 !important;
            font-size: 13px !important;
            text-shadow: 0 1px 3px rgba(0,0,0,.35) !important;
            opacity: 1 !important;
        }

        /* Section headers */
        .main-sidebar .sidebar-menu li.menu-header {
            color: rgba(255, 255, 255, 0.60) !important;
            font-weight: 700 !important;
            letter-spacing: 1.3px !important;
            font-size: 10px !important;
            text-transform: uppercase !important;
            padding: 14px 16px 4px !important;
        }

        /* Scroll area */
        .main-sidebar .sidebar-menu {
            padding: 10px 10px 24px 10px !important;
        }

        .main-sidebar .sidebar-menu li {
            margin-bottom: 2px !important;
        }

        /* Default link */
        .main-sidebar .sidebar-menu li a {
            display: flex !important;
            align-items: center !important;
            white-space: nowrap !important;
            color: rgba(255, 255, 255, 0.88) !important;
            font-weight: 500 !important;
            border-radius: 10px !important;
            padding: 10px 14px !important;
            height: auto !important;
            min-height: 44px !important;
            transition: background .18s ease, color .18s ease, box-shadow .18s ease !important;
        }

        /* Icon */
        .main-sidebar .sidebar-menu li a i {
            color: rgba(255, 255, 255, 0.80) !important;
            font-size: 15px !important;
            width: 24px !important;
            margin-right: 14px !important;
            transition: color .18s ease !important;
        }

        /* Hover — glass white tint */
        .main-sidebar .sidebar-menu li a:hover {
            color: #ffffff !important;
            background: rgba(255, 255, 255, 0.16) !important;
            backdrop-filter: blur(8px) !important;
            -webkit-backdrop-filter: blur(8px) !important;
            box-shadow: inset 0 1px 0 rgba(255,255,255,0.22) !important;
        }
        .main-sidebar .sidebar-menu li a:hover i {
            color: #ffffff !important;
        }

        /* Active single item — white glass pill */
        .main-sidebar .sidebar-menu li.active > a,
        .main-sidebar .sidebar-menu > li.active:not(.dropdown) > a {
            color: #2563eb !important;
            font-weight: 700 !important;
            background: rgba(255, 255, 255, 0.95) !important;
            backdrop-filter: blur(14px) !important;
            -webkit-backdrop-filter: blur(14px) !important;
            border: 1px solid rgba(255, 255, 255, 0.90) !important;
            box-shadow: 0 4px 16px rgba(15, 23, 42, 0.20), inset 0 1px 0 #ffffff !important;
            position: relative !important;
        }
        .main-sidebar .sidebar-menu li.active > a i,
        .main-sidebar .sidebar-menu > li.active:not(.dropdown) > a i {
            color: #2563eb !important;
        }

        /* Active dropdown parent */
        .main-sidebar .sidebar-menu > li.dropdown.active > a.has-dropdown {
            color: #ffffff !important;
            font-weight: 600 !important;
            background: rgba(255, 255, 255, 0.18) !important;
            border: 1px solid rgba(255, 255, 255, 0.22) !important;
            box-shadow: none !important;
        }
        .main-sidebar .sidebar-menu > li.dropdown.active > a.has-dropdown i {
            color: #ffffff !important;
        }

        /* Submenu wrapper */
        .main-sidebar .sidebar-menu ul.dropdown-menu {
            background: rgba(0, 0, 0, 0.12) !important;
            border-radius: 10px !important;
            margin: 2px 0 4px 0 !important;
            padding: 4px 0 !important;
            border: 1px solid rgba(255,255,255,0.12) !important;
        }

        /* Submenu links */
        .main-sidebar .sidebar-menu ul.dropdown-menu li a {
            display: flex !important;
            align-items: center !important;
            justify-content: space-between !important;
            padding: 8px 14px 8px 44px !important;
            color: rgba(255, 255, 255, 0.85) !important;
            font-weight: 500 !important;
            border-radius: 8px !important;
            transition: all .15s ease !important;
            white-space: normal !important;
            line-height: 1.35 !important;
            height: auto !important;
            min-height: 36px !important;
        }
        .main-sidebar .sidebar-menu ul.dropdown-menu li a > span {
            white-space: normal !important;
            line-height: 1.35 !important;
            flex: 1 1 auto !important;
        }

        /* Submenu hover */
        .main-sidebar .sidebar-menu ul.dropdown-menu li a:hover {
            color: #ffffff !important;
            background: rgba(255, 255, 255, 0.14) !important;
        }

        /* Submenu active */
        .main-sidebar .sidebar-menu ul.dropdown-menu li a.active,
        .main-sidebar .sidebar-menu ul.dropdown-menu li.active > a {
            color: #2563eb !important;
            font-weight: 700 !important;
            background: rgba(255, 255, 255, 0.92) !important;
            backdrop-filter: blur(10px) !important;
            -webkit-backdrop-filter: blur(10px) !important;
            border: 1px solid #ffffff !important;
            box-shadow: 0 2px 10px rgba(15, 23, 42, 0.18) !important;
            position: relative !important;
        }

        /* Active dot indicator */
        .main-sidebar .sidebar-menu ul.dropdown-menu li a.active::before,
        .main-sidebar .sidebar-menu ul.dropdown-menu li.active > a::before {
            content: '' !important;
            position: absolute !important;
            left: 28px !important;
            top: 50% !important;
            transform: translateY(-50%) !important;
            width: 6px !important;
            height: 6px !important;
            border-radius: 50% !important;
            background: #2563eb !important;
            box-shadow: 0 0 6px rgba(37, 99, 235, 0.8) !important;
        }

        /* Badge */
        .main-sidebar .sidebar-menu .badge-circle {
            display: inline-flex !important;
            align-items: center !important;
            justify-content: center !important;
            width: 20px !important;
            min-width: 20px !important;
            height: 20px !important;
            padding: 0 !important;
            border-radius: 50% !important;
            font-size: 10px !important;
            font-weight: 700 !important;
            line-height: 1 !important;
            margin-left: auto !important;
            margin-right: 2px !important;
            flex-shrink: 0 !important;
            background: rgba(239,68,68,0.92) !important;
            color: #fff !important;
            box-shadow: 0 0 10px rgba(239,68,68,0.5) !important;
        }
        .main-sidebar .sidebar-menu ul.dropdown-menu li a .badge-circle {
            margin-left: 8px !important;
            margin-right: 0 !important;
        }

        /* Span whitespace */
        .main-sidebar .sidebar-menu li a span {
            white-space: nowrap !important;
        }
        .main-sidebar .sidebar-menu li.dropdown > a.has-dropdown {
            padding-right: 35px !important;
        }

        /* Logout */
        .main-sidebar .sidebar-menu li.nav-logout {
            padding: 4px 10px !important;
        }
        .main-sidebar .sidebar-menu li.nav-logout > a.nav-link {
            color: #fee2e2 !important;
            font-weight: 700 !important;
            background: rgba(239,68,68,0.22) !important;
            border-radius: 8px !important;
            border: 1px solid rgba(255,255,255,0.22) !important;
        }
        .main-sidebar .sidebar-menu li.nav-logout > a.nav-link i {
            color: #fee2e2 !important;
        }
        .main-sidebar .sidebar-menu li.nav-logout > a.nav-link:hover {
            background: rgba(239,68,68,0.40) !important;
            color: #fff !important;
        }
        .main-sidebar .sidebar-menu li.nav-logout > a.nav-link:hover i {
            color: #fff !important;
        }

        /* NiceScroll track */
        .main-sidebar .nicescroll-rails > div {
            background: rgba(255,255,255,0.28) !important;
        }
    </style>
    <aside id="sidebar-wrapper">
        <div class="sidebar-brand">
            <a href="<?php echo htmlspecialchars(app_url('dashboard.php'), ENT_QUOTES, 'UTF-8'); ?>" style="display: flex; align-items: center; gap: 12px; line-height: 1.2; padding: 12px 20px;">
                <img src="../assets/img/<?php echo htmlspecialchars(isset($favicon_logo) ? $favicon_logo : 'logo.png', ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars(isset($favicon_version) ? $favicon_version : '1', ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" style="height: 38px; width: 38px; object-fit: contain; flex-shrink: 0;">
                <span>Sistem Informasi Madrasah</span>
            </a>
        </div>
        <div class="sidebar-brand sidebar-brand-sm">
            <a href="<?php echo htmlspecialchars(app_url('dashboard.php'), ENT_QUOTES, 'UTF-8'); ?>" title="Sistem Informasi Madrasah"><img src="../assets/img/<?php echo htmlspecialchars(isset($favicon_logo) ? $favicon_logo : 'logo.png', ENT_QUOTES, 'UTF-8'); ?>?v=<?php echo htmlspecialchars(isset($favicon_version) ? $favicon_version : '1', ENT_QUOTES, 'UTF-8'); ?>" alt="Logo" style="height: 32px; width: 32px; object-fit: contain;"></a>
        </div>
        <ul class="sidebar-menu">
            <?php
            foreach ($menu_items as &$check_item) {
                if (!empty($check_item['submenu']) && is_array($check_item['submenu'])) {
                    foreach ($check_item['submenu'] as $check_sub) {
                        if (!empty($check_sub['active'])) {
                            $check_item['active'] = true;
                            break;
                        }
                    }
                }
            }
            unset($check_item);
            ?>
            <?php foreach ($menu_items as $item): ?>
                <?php
                $is_forum_item = (strpos($item['title'], 'Forum') !== false);
                $is_diskusi_item = (strpos($item['title'], 'Diskusi') !== false);
                $ntype_main = $is_forum_item ? 'forum' : ($is_diskusi_item ? 'diskusi' : 'other');
                $has_notif_main = $is_forum_item || $is_diskusi_item;
                ?>
                <?php if (isset($item['submenu'])): ?>
                    <li class="nav-item dropdown <?php echo $item['active'] ? 'active' : ''; ?>">
                        <a href="#" class="nav-link has-dropdown"><i class="<?php echo $item['icon']; ?>"></i><span><?php echo $item['title']; ?></span><?php if (isset($item['badge']) && $item['badge'] !== null): ?><span class="badge badge-danger badge-circle ml-auto mr-3 sidebar-notif-badge" data-notif-type="<?php echo $ntype_main; ?>" data-count="<?php echo (int)$item['badge']; ?>"><?php echo htmlspecialchars((string)$item['badge']); ?></span><?php endif; ?></a>
                        <ul class="dropdown-menu"<?php echo $item['active'] ? ' style="display:block;"' : ''; ?>>
                            <?php foreach ($item['submenu'] as $subitem): ?>
                                <?php
                                $is_f = (strpos($subitem['title'], 'Forum') !== false);
                                $is_d = (strpos($subitem['title'], 'Diskusi') !== false);
                                $sntype = $is_f ? 'forum' : ($is_d ? 'diskusi' : 'other');
                                $has_sub = (isset($subitem['badge']) && $subitem['badge'] !== null) || $is_f || $is_d;
                                ?>
                                <li><a class="nav-link d-flex align-items-center justify-content-between <?php echo $has_sub ? 'has-notif-badge' : ''; ?> <?php echo $subitem['active'] ? 'active' : ''; ?>" <?php echo $has_sub ? 'data-notif-type="'.$sntype.'"' : ''; ?> href="<?php echo htmlspecialchars(app_url($subitem['url']), ENT_QUOTES, 'UTF-8'); ?>"><span><?php echo $subitem['title']; ?></span><?php if (isset($subitem['badge']) && $subitem['badge'] !== null): ?><span class="badge badge-danger badge-circle ml-2 sidebar-notif-badge" data-notif-type="<?php echo $sntype; ?>" data-count="<?php echo (int)$subitem['badge']; ?>"><?php echo htmlspecialchars((string)$subitem['badge']); ?></span><?php elseif ($is_f || $is_d): ?><span class="sidebar-notif-badge d-none" data-notif-type="<?php echo $sntype; ?>" data-count="0"></span><?php endif; ?></a></li>
                            <?php endforeach; ?>
                        </ul>
                    </li>
                <?php else: ?>
                    <?php $is_logout_item = (strcasecmp(trim((string)($item['title'] ?? '')), 'Logout') === 0); ?>
                    <li class="<?php echo $item['active'] ? 'active' : ''; ?><?php echo $is_logout_item ? ' nav-logout' : ''; ?>">
                        <a class="nav-link <?php echo ((isset($item['badge']) && $item['badge'] !== null) || $has_notif_main) ? 'has-notif-badge' : ''; ?>" <?php echo $has_notif_main ? 'data-notif-type="'.$ntype_main.'"' : ''; ?>
                           href="<?php echo htmlspecialchars(app_url($item['url']), ENT_QUOTES, 'UTF-8'); ?>"
                           <?php if (isset($item['attributes'])): ?>
                               <?php echo $item['attributes']; ?>
                           <?php endif; ?>>
                             <i class="<?php echo $item['icon']; ?>"></i>
                             <span><?php echo $item['title']; ?></span>
                             <?php if (isset($item['badge']) && $item['badge'] !== null): ?><span class="badge badge-danger badge-circle ml-auto sidebar-notif-badge" data-notif-type="<?php echo $ntype_main; ?>" data-count="<?php echo (int)$item['badge']; ?>"><?php echo htmlspecialchars((string)$item['badge']); ?></span><?php elseif ($has_notif_main): ?><span class="sidebar-notif-badge d-none" data-notif-type="<?php echo $ntype_main; ?>" data-count="0"></span><?php endif; ?>
                        </a>
                    </li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    </aside>
</div>
<script>
window.forumUnreadList = <?php echo json_encode($forum_unread_list ?? []); ?>;
window.diskusiUnreadList = <?php echo json_encode($diskusi_unread_list ?? []); ?>;

// Auto-scroll sidebar langsung (tidak terhambat penimpaan variabel $js_page)
window.ensureSidebarActiveMenuVisible = function(restoreActive, scrollTarget) {
    try {
        var sidebar = document.querySelector('.main-sidebar');
        if (!sidebar) return;

        // restoreActive=false dipakai saat user membuka menu induk lain:
        // jangan buka ulang menu induk lama yang anaknya masih bertanda aktif.
        if (restoreActive === undefined) restoreActive = true;

        var active = null;
        if (scrollTarget && scrollTarget.nodeType === 1) {
            active = scrollTarget;
        } else {
            // Cari anak menu aktif terlebih dahulu, baru fallback ke menu single
            active = sidebar.querySelector('.sidebar-menu ul.dropdown-menu a.active, .sidebar-menu ul.dropdown-menu li.active > a');
            if (!active) {
                active = sidebar.querySelector('.sidebar-menu > li.active:not(.dropdown) > a, .sidebar-menu > li:not(.dropdown) > a.active');
            }
            if (!active) {
                active = sidebar.querySelector('.sidebar-menu a.active, .sidebar-menu li.active > a');
            }
        }
        if (!active) return;

        if (restoreActive) {
            var drop = active.closest('li.dropdown');
            if (drop) {
                drop.classList.add('active');
                var dm = drop.querySelector('ul.dropdown-menu');
                if (dm) dm.style.display = 'block';
            }
        }

        var $sb = (window.jQuery && typeof window.jQuery.fn.niceScroll === 'function') ? window.jQuery(sidebar) : null;
        var ns = $sb ? $sb.getNiceScroll() : null;
        if (ns && ns.length && typeof ns.resize === 'function') {
            ns.resize();
        }

        var sRect = sidebar.getBoundingClientRect();
        var aRect = active.getBoundingClientRect();

        var curScroll = sidebar.scrollTop || 0;
        if (ns && ns[0] && typeof ns[0].getScrollTop === 'function') {
            var nVal = ns[0].getScrollTop();
            if (typeof nVal === 'number' && nVal > 0) {
                curScroll = nVal;
            }
        }

        var absActiveTop = (aRect.top - sRect.top) + curScroll;
        // Posisikan elemen aktif sekitar 30% dari atas viewport sidebar agar terlihat jelas beserta menu induk
        var targetScroll = Math.max(0, Math.round(absActiveTop - (sidebar.clientHeight * 0.3)));

        sidebar.scrollTop = targetScroll;
        if (ns && ns.length) {
            if (typeof ns.doScrollTop === 'function') {
                ns.doScrollTop(targetScroll, 0);
            } else if (ns[0] && typeof ns[0].doScrollTop === 'function') {
                ns[0].doScrollTop(targetScroll, 0);
            } else if (typeof ns.setScrollTop === 'function') {
                ns.setScrollTop(targetScroll);
            }
        }
    } catch (e) {}
};

(function() {
    var run = function() {
        // Jangan jalankan auto-restore bila user sudah membuka/menutup menu sendiri,
        // supaya menu induk yang baru dipilih tidak ditimpa menu lama.
        if (window.__svSidebarUserToggled) {
            return;
        }
        if (typeof window.ensureSidebarActiveMenuVisible === 'function') {
            window.ensureSidebarActiveMenuVisible();
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function() {
            run();
            setTimeout(run, 80);
            setTimeout(run, 250);
            setTimeout(run, 500);
            setTimeout(run, 900);
        });
    } else {
        run();
        setTimeout(run, 80);
        setTimeout(run, 250);
        setTimeout(run, 500);
        setTimeout(run, 900);
    }
})();
</script>
</div>

