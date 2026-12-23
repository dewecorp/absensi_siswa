<?php
require_once '../config/database.php';
require_once '../config/functions.php';

// Check if user is logged in and has admin level
if (!isAuthorized(['admin'])) {
    redirect('../login.php');
}

// Pastikan kolom alamat / email / website ada (instalasi lama tanpa kolom ini)
try {
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('alamat', $cols, true)) {
        $pdo->exec('ALTER TABLE tb_profil_madrasah ADD COLUMN alamat VARCHAR(500) DEFAULT NULL AFTER nama_madrasah');
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('email_madrasah', $cols, true)) {
        $after = in_array('alamat', $cols, true) ? 'alamat' : 'nama_madrasah';
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN email_madrasah VARCHAR(255) DEFAULT NULL AFTER {$after}");
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('website_madrasah', $cols, true)) {
        $after = in_array('email_madrasah', $cols, true) ? 'email_madrasah' : (in_array('alamat', $cols, true) ? 'alamat' : 'nama_madrasah');
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN website_madrasah VARCHAR(512) DEFAULT NULL AFTER {$after}");
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('hari_libur_mingguan', $cols, true)) {
        $after = in_array('tempat_jadwal', $cols, true) ? 'tempat_jadwal' : 'semester';
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN hari_libur_mingguan VARCHAR(20) NOT NULL DEFAULT 'jumat' AFTER {$after}");
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('id_kepala', $cols, true)) {
        $after = in_array('nama_madrasah', $cols, true) ? 'nama_madrasah' : 'nama_yayasan';
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN id_kepala INT NULL AFTER {$after}");
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('id_bendahara', $cols, true)) {
        $after = in_array('nip_kepala', $cols, true) ? 'nip_kepala' : 'kepala_madrasah';
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN id_bendahara INT NULL AFTER {$after}");
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('nsm', $cols, true)) {
        $after = in_array('nama_madrasah', $cols, true) ? 'nama_madrasah' : 'nama_yayasan';
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN nsm VARCHAR(255) DEFAULT NULL AFTER {$after}");
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('npsn', $cols, true)) {
        $after = in_array('nsm', $cols, true) ? 'nsm' : (in_array('nama_madrasah', $cols, true) ? 'nama_madrasah' : 'nama_yayasan');
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN npsn VARCHAR(255) DEFAULT NULL AFTER {$after}");
    }
    $cols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah')->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('tanggal_mulai_tahun_ajaran', $cols, true)) {
        $after = in_array('tahun_ajaran', $cols, true) ? 'tahun_ajaran' : (in_array('semester', $cols, true) ? 'semester' : 'nama_madrasah');
        $pdo->exec("ALTER TABLE tb_profil_madrasah ADD COLUMN tanggal_mulai_tahun_ajaran DATE NULL AFTER {$after}");
    }
} catch (Throwable $e) {
    error_log('Profil madrasah: pastikan kolom extended — ' . $e->getMessage());
}

// Set page title
$page_title = 'Profil Madrasah';

// Get school profile
$school_profile = getSchoolProfile($pdo);

// Get kepala madrasah (guru dengan jabatan Kepala Madrasah)
$kepalaMadrasah = null;
try {
    $stmt = $pdo->query("SELECT id_guru, nama_guru, nuptk FROM tb_guru WHERE jabatan = 'Kepala Madrasah' ORDER BY id_guru LIMIT 1");
    $kepalaMadrasah = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    error_log('Error fetching kepala madrasah: ' . $e->getMessage());
}

// Get bendahara (dipilih dari Data Guru; kolom jabatan bisa berisi beberapa nilai dipisah koma)
$bendahara = null;
try {
    $id_bendahara_tersimpan = (int)($school_profile['id_bendahara'] ?? 0);
    if ($id_bendahara_tersimpan > 0) {
        $stmt = $pdo->prepare("SELECT id_guru, nama_guru, nuptk, jabatan FROM tb_guru WHERE id_guru = ? LIMIT 1");
        $stmt->execute([$id_bendahara_tersimpan]);
        $bendahara = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$bendahara) {
        $stmt = $pdo->query("SELECT id_guru, nama_guru, nuptk, jabatan FROM tb_guru WHERE LOWER(COALESCE(jabatan, '')) LIKE '%bendahara%' ORDER BY id_guru LIMIT 1");
        $bendahara = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (Exception $e) {
    error_log('Error fetching bendahara: ' . $e->getMessage());
}

// Get all teachers for fallback dropdown if needed (with NIP and NUPTK)
$teachers = $pdo->query("SELECT id_guru, nama_guru, nuptk FROM tb_guru WHERE nama_guru IS NOT NULL AND nama_guru != '' ORDER BY nama_guru ASC")->fetchAll(PDO::FETCH_ASSOC);

// Tahun ajaran yang pernah dipakai di data nilai (untuk hapus nilai + opsi dropdown)
$years = [];
$yearQueries = [
    "SELECT DISTINCT tahun_ajaran FROM tb_nilai_harian_header",
    "SELECT DISTINCT tahun_ajaran FROM tb_nilai_kokurikuler_header",
    "SELECT DISTINCT tahun_ajaran FROM tb_nilai_semester",
];
foreach ($yearQueries as $sql) {
    try {
        $stmt = $pdo->query($sql);
        if ($stmt) {
            $years = array_merge($years, $stmt->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (Exception $e) {
    }
}
$years = array_values(array_unique($years));
rsort($years, SORT_STRING);

$tahun_ajaran_dari_absensi_jurnal = gatherTahunAjaranDariTabelDenganTanggal($pdo);
$tahun_untuk_opsi_profil = array_values(array_unique(array_merge($years, $tahun_ajaran_dari_absensi_jurnal)));
rsort($tahun_untuk_opsi_profil, SORT_STRING);

// Handle form submission
    $message = '';
    if (!empty($_SESSION['profile_madrasah_flash']) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
        $message = $_SESSION['profile_madrasah_flash'];
        unset($_SESSION['profile_madrasah_flash']);
    }
    if ($_SERVER['REQUEST_METHOD'] == 'POST') {
        
        // Handle Delete Grades
        if (isset($_POST['action']) && $_POST['action'] == 'delete_grades') {
            $del_tahun = $_POST['del_tahun_ajaran'];
            $del_semester = $_POST['del_semester'];
            $del_types = isset($_POST['del_types']) ? $_POST['del_types'] : [];
            
            if (empty($del_tahun) || empty($del_semester) || empty($del_types)) {
                $message = ['type' => 'danger', 'text' => 'Mohon lengkapi data yang akan dihapus!'];
            } else {
                try {
                    $pdo->beginTransaction();
                    $count = 0;
                    
                    if (in_array('harian', $del_types)) {
                        // Delete Nilai Harian
                        $stmt = $pdo->prepare("SELECT id_header FROM tb_nilai_harian_header WHERE tahun_ajaran = ? AND semester = ?");
                        $stmt->execute([$del_tahun, $del_semester]);
                        $headers = $stmt->fetchAll(PDO::FETCH_COLUMN);
                        
                        if (!empty($headers)) {
                            $placeholders = implode(',', array_fill(0, count($headers), '?'));
                            $pdo->prepare("DELETE FROM tb_nilai_harian_detail WHERE id_header IN ($placeholders)")->execute($headers);
                            $pdo->prepare("DELETE FROM tb_nilai_harian_header WHERE id_header IN ($placeholders)")->execute($headers);
                            $count += count($headers);
                        }
                    }
                    
                    if (in_array('kokurikuler', $del_types)) {
                        // Delete Nilai Kokurikuler
                        $stmt = $pdo->prepare("SELECT id_header FROM tb_nilai_kokurikuler_header WHERE tahun_ajaran = ? AND semester = ?");
                        $stmt->execute([$del_tahun, $del_semester]);
                        $headers = $stmt->fetchAll(PDO::FETCH_COLUMN);
                        
                        if (!empty($headers)) {
                            $placeholders = implode(',', array_fill(0, count($headers), '?'));
                            $pdo->prepare("DELETE FROM tb_nilai_kokurikuler_detail WHERE id_header IN ($placeholders)")->execute($headers);
                            $pdo->prepare("DELETE FROM tb_nilai_kokurikuler_header WHERE id_header IN ($placeholders)")->execute($headers);
                            $count += count($headers);
                        }
                    }
                    
                    if (in_array('semester', $del_types)) {
                        // Delete Nilai Semester (UTS, UAS, PAT, etc)
                        $stmt = $pdo->prepare("DELETE FROM tb_nilai_semester WHERE tahun_ajaran = ? AND semester = ?");
                        $stmt->execute([$del_tahun, $del_semester]);
                        $count += $stmt->rowCount(); // This might not be exact "records" count comparable to headers, but okay.
                    }
                    
                    $pdo->commit();
                    $message = ['type' => 'success', 'text' => "Data nilai berhasil dihapus ($del_tahun - $del_semester)!"];
                } catch (Exception $e) {
                    $pdo->rollBack();
                    $message = ['type' => 'danger', 'text' => 'Gagal menghapus data: ' . $e->getMessage()];
                }
            }
        }
        // Handle Cleanup Data (Maintenance)
        elseif (isset($_POST['cleanup_data'])) {
             $confirm_cleanup = $_POST['confirm_cleanup'] ?? false;
             $cutoff_date = $_POST['cutoff_date'];
        
             if ($confirm_cleanup && $cutoff_date) {
                 try {
                     $messages = [];
        
                     // 1. Cleanup Attendance (Students)
                     if (isset($_POST['cleanup_attendance_student'])) {
                         $stmt = $pdo->prepare("DELETE FROM tb_absensi WHERE tanggal < ?");
                         $stmt->execute([$cutoff_date]);
                         $messages[] = $stmt->rowCount() . " data kehadiran siswa";
                     }
        
                     // 2. Cleanup Attendance (Teachers)
                     if (isset($_POST['cleanup_attendance_teacher'])) {
                         $stmt = $pdo->prepare("DELETE FROM tb_absensi_guru WHERE tanggal < ?");
                         $stmt->execute([$cutoff_date]);
                         $messages[] = $stmt->rowCount() . " data kehadiran guru";
                     }
        
                     // 3. Cleanup Journals
                     if (isset($_POST['cleanup_journals'])) {
                         $stmt = $pdo->prepare("DELETE FROM tb_jurnal WHERE tanggal < ?");
                         $stmt->execute([$cutoff_date]);
                         $messages[] = $stmt->rowCount() . " data jurnal mengajar";
                     }
        
                     // 4. Cleanup Activity Log
                     if (isset($_POST['cleanup_logs'])) {
                         $stmt = $pdo->prepare("DELETE FROM tb_activity_log WHERE created_at < ?");
                         $stmt->execute([$cutoff_date . ' 00:00:00']);
                         $messages[] = $stmt->rowCount() . " log aktivitas";
                     }
        
                     if (!empty($messages)) {
                         $msg_text = "Berhasil menghapus: " . implode(", ", $messages) . " (sebelum $cutoff_date).";
                         logActivity($pdo, $_SESSION['username'] ?? 'system', 'Pembersihan Data', $msg_text);
                         $message = ['type' => 'success', 'text' => $msg_text];
                     } else {
                         $message = ['type' => 'warning', 'text' => 'Tidak ada opsi pembersihan yang dipilih.'];
                     }
        
                 } catch (Exception $e) {
                     $message = ['type' => 'danger', 'text' => 'Gagal menghapus data: ' . $e->getMessage()];
                 }
             } else {
                 $message = ['type' => 'warning', 'text' => 'Harap lengkapi tanggal batas dan konfirmasi pembersihan.'];
             }
        }
        // Handle Arsip & Hapus Transaksi Pembayaran Lama
        elseif (isset($_POST['reset_data_pembayaran'])) {
            require_once __DIR__ . '/../pembayaran/config/config.php';

            $tahun_ajaran_aktif = get_tahun_ajaran_aktif($koneksi);
            $hasil_reset = arsipkan_dan_hapus_transaksi_tahun_ajaran_lama($koneksi, $tahun_ajaran_aktif);

            if (!empty($hasil_reset['ok'])) {
                $jumlah_hapus = (int)($hasil_reset['deleted'] ?? 0);
                $jumlah_arsip = (int)($hasil_reset['archived'] ?? 0);
                $tahun_dihapus = !empty($hasil_reset['years']) ? implode(', ', $hasil_reset['years']) : 'tidak ada';
                $msg_text = "Transaksi lama berhasil diarsipkan ($jumlah_arsip ringkasan). $jumlah_hapus data transaksi detail dihapus. Tahun ajaran: $tahun_dihapus.";
                pembayaran_log_activity($koneksi, 'Reset', $msg_text);
                if (function_exists('logActivity')) {
                    logActivity($pdo, $_SESSION['username'] ?? 'admin', 'Reset Pembayaran', $msg_text);
                }
                $message = ['type' => 'success', 'text' => $msg_text];
            } else {
                $message = ['type' => 'danger', 'text' => 'Gagal mereset data pembayaran: ' . ($hasil_reset['message'] ?? 'Kesalahan tidak diketahui')];
            }
        }
        // Handle Tabungan Siswa (Maintenance: reset data, import e-Tabs, bersihkan riwayat)
        elseif (isset($_POST['reset_tabungan'])) {
            if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
                $message = ['type' => 'danger', 'text' => 'Token keamanan tidak valid. Silakan muat ulang halaman.'];
            } elseif (empty($_POST['confirm_reset_tabungan'])) {
                $message = ['type' => 'warning', 'text' => 'Centang konfirmasi untuk menghapus seluruh data tabungan.'];
            } else {
                require_once __DIR__ . '/../bendahara/tabungan/config/schema.php';
                require_once __DIR__ . '/../bendahara/tabungan/config/helpers.php';
                tabungan_ensure_schema($pdo);
                $hasil_reset_tabungan = tabungan_reset_semua($pdo);
                logActivity($pdo, $_SESSION['username'] ?? 'admin', 'Reset Tabungan', $hasil_reset_tabungan['message']);
                $message = ['type' => $hasil_reset_tabungan['ok'] ? 'success' : 'danger', 'text' => $hasil_reset_tabungan['message']];
            }
        }
        elseif (isset($_POST['migrasi_tabungan_etabs'])) {
            if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
                $message = ['type' => 'danger', 'text' => 'Token keamanan tidak valid. Silakan muat ulang halaman.'];
            } else {
                require_once __DIR__ . '/../bendahara/tabungan/config/schema.php';
                require_once __DIR__ . '/../bendahara/tabungan/config/helpers.php';
                require_once __DIR__ . '/../bendahara/tabungan/config/pembayaran_bridge.php';
                require_once __DIR__ . '/../bendahara/tabungan/config/migrasi_data.php';
                tabungan_ensure_schema($pdo);
                $hasil_migrasi_tabungan = tabungan_migrasi_dari_etabs($pdo);
                if (!empty($hasil_migrasi_tabungan['ok'])) {
                    $hasil_rekonsiliasi = tabungan_rekonsiliasi_pembayaran_legacy($pdo);
                    $hasil_migrasi_tabungan['message'] .= ' ' . ($hasil_rekonsiliasi['message'] ?? '');
                }
                logActivity($pdo, $_SESSION['username'] ?? 'admin', 'Migrasi Tabungan e-Tabs', $hasil_migrasi_tabungan['message']);
                $message = ['type' => !empty($hasil_migrasi_tabungan['ok']) ? 'success' : 'danger', 'text' => $hasil_migrasi_tabungan['message']];
            }
        }
        elseif (isset($_POST['hapus_riwayat_tabungan'])) {
            if (!appVerifyCsrfToken($_POST['csrf_token'] ?? null)) {
                $message = ['type' => 'danger', 'text' => 'Token keamanan tidak valid. Silakan muat ulang halaman.'];
            } else {
                require_once __DIR__ . '/../bendahara/tabungan/config/schema.php';
                require_once __DIR__ . '/../bendahara/tabungan/config/helpers.php';
                tabungan_ensure_schema($pdo);
                $hasil_riwayat_tabungan = tabungan_hapus_riwayat_tidak_aktif($pdo);
                logActivity($pdo, $_SESSION['username'] ?? 'admin', 'Bersihkan Riwayat Tabungan', $hasil_riwayat_tabungan['message']);
                $message = ['type' => $hasil_riwayat_tabungan['ok'] ? 'success' : 'danger', 'text' => $hasil_riwayat_tabungan['message']];
            }
        }
        // Handle Reset Data Tahunan
        elseif (isset($_POST['reset_annual_data'])) {
            $tahun_ajaran = isset($_POST['tahun_ajaran']) ? $_POST['tahun_ajaran'] : $school_profile['tahun_ajaran'];
            
            // Reset massal kehadiran/jurnal dinonaktifkan: data dipertahankan per tahun ajaran (ubah TA di profil untuk kerja tahun baru).
            if (isset($_POST['reset_data']) && $_POST['reset_data'] == '1') {
                $message = ['type' => 'info', 'text' => 'Data kehadiran tidak dihapus. Penyimpanan mengikuti Tahun Ajaran aktif di profil; arsip tahun lalu tetap ada di database.'];
                    if (function_exists('logActivity')) {
                        logActivity($pdo, $_SESSION['username'] ?? 'admin', 'Info Reset TA', 'Mencoba reset absensi (dinonaktifkan; data dipertahankan) TA ' . $tahun_ajaran);
                    }
            }

            if (isset($_POST['reset_jurnal']) && $_POST['reset_jurnal'] == '1') {
                if (isset($message) && !empty($message['text'])) {
                    $message['text'] .= ' Jurnal juga tidak dihapus massal — filter mengikuti Tahun Ajaran di profil.';
                } else {
                    $message = ['type' => 'info', 'text' => 'Data jurnal tidak dihapus massal. Mengikuti Tahun Ajaran aktif di profil; arsip tetap tersimpan.'];
                }
                    if (function_exists('logActivity')) {
                        logActivity($pdo, $_SESSION['username'] ?? 'admin', 'Info Reset TA', 'Mencoba reset jurnal (dinonaktifkan; data dipertahankan) TA ' . $tahun_ajaran);
                    }
            }
            
            if (!isset($_POST['reset_data']) && !isset($_POST['reset_jurnal'])) {
                 $message = ['type' => 'warning', 'text' => 'Tidak ada opsi reset yang dipilih.'];
            }
        }
        
         // Handle Update Profile
         elseif (isset($_POST['nama_yayasan'])) {
             $nama_yayasan = sanitizeInput($_POST['nama_yayasan']);
             $nama_madrasah = sanitizeInput($_POST['nama_madrasah']);
             $alamat = sanitizeInput($_POST['alamat'] ?? '');
             $email_plain = trim(stripslashes($_POST['email_madrasah'] ?? ''));
             if ($email_plain !== '' && !filter_var($email_plain, FILTER_VALIDATE_EMAIL)) {
                 $message = ['type' => 'danger', 'text' => 'Format email madrasah tidak valid.'];
             }
             $email_madrasah = sanitizeInput($_POST['email_madrasah'] ?? '');
             $website_madrasah = '';
             $website_plain = trim(stripslashes($_POST['website_madrasah'] ?? ''));
             if (empty($message) && $website_plain !== '') {
                 $normalized = preg_match('#^https?://#i', $website_plain) ? $website_plain : 'https://' . $website_plain;
                 if (!filter_var($normalized, FILTER_VALIDATE_URL)) {
                     $message = ['type' => 'danger', 'text' => 'Format website madrasah tidak valid (contoh: https://domain.com).'];
                 } else {
                     $website_madrasah = mb_substr($normalized, 0, 512);
                 }
             }
             
             // Auto-fill id_kepala from auto-detected kepala madrasah if not manually set
             $id_kepala = !empty($_POST['id_kepala']) ? (int)$_POST['id_kepala'] : null;
             if (empty($id_kepala) && isset($kepalaMadrasah['id_guru'])) {
                 $id_kepala = $kepalaMadrasah['id_guru'];
             }
             
             // Get nama from tb_guru based on id_kepala for backward compatibility
             $kepala_madrasah = '';
             if ($id_kepala) {
                 $stmt = $pdo->prepare("SELECT nama_guru FROM tb_guru WHERE id_guru = ?");
                 $stmt->execute([$id_kepala]);
                 $guru = $stmt->fetch(PDO::FETCH_ASSOC);
                 if ($guru) {
                     $kepala_madrasah = $guru['nama_guru'];
                 }
             }
             $nip_kepala = sanitizeInput($_POST['nip_kepala']);
             $nsm = sanitizeInput($_POST['nsm'] ?? '');
             $npsn = sanitizeInput($_POST['npsn'] ?? '');
             
             // Auto-fill id_bendahara from auto-detected bendahara if not manually set
             $id_bendahara = !empty($_POST['id_bendahara']) ? (int)$_POST['id_bendahara'] : null;
             if (empty($id_bendahara) && isset($bendahara['id_guru'])) {
                 $id_bendahara = $bendahara['id_guru'];
             }
            $tahun_ajaran = sanitizeInput($_POST['tahun_ajaran']);
            $tahun_ajaran_allowed = buildTahunAjaranProfilOptions($school_profile['tahun_ajaran'] ?? null, $tahun_untuk_opsi_profil);
            if (empty($message) && !in_array($tahun_ajaran, $tahun_ajaran_allowed, true)) {
                $message = ['type' => 'danger', 'text' => 'Tahun ajaran tidak valid. Pilih dari daftar yang tersedia.'];
            }
            $semester = sanitizeInput($_POST['semester']);
             $tanggal_mulai_tahun_ajaran = trim((string)($_POST['tanggal_mulai_tahun_ajaran'] ?? ''));
             if (empty($message) && $tanggal_mulai_tahun_ajaran !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_mulai_tahun_ajaran)) {
                 $message = ['type' => 'danger', 'text' => 'Tanggal mulai tahun ajaran tidak valid.'];
             }
             if ($tanggal_mulai_tahun_ajaran === '' && preg_match('/^(\d{4})\s*\/\s*(\d{4})$/', $tahun_ajaran, $m_ta_aktif)) {
                 $tanggal_mulai_tahun_ajaran = $m_ta_aktif[1] . '-07-01';
             }
             if ($tanggal_mulai_tahun_ajaran === '') {
                 $tanggal_mulai_tahun_ajaran = null;
             }
            $tanggal_jadwal = trim((string) sanitizeInput($_POST['tanggal_jadwal'] ?? ''));
             if ($tanggal_jadwal === '') {
                 $tanggal_jadwal = null;
             }
            $tempat_jadwal = sanitizeInput($_POST['tempat_jadwal']);
            $hari_libur_mingguan = strtolower(trim((string)($_POST['hari_libur_mingguan'] ?? 'jumat')));
            if (!in_array($hari_libur_mingguan, ['jumat', 'minggu'], true)) {
                $hari_libur_mingguan = 'jumat';
            }

            // Handle logo upload
            $logo = $school_profile['logo']; // Keep existing logo if no new file is uploaded
    if (isset($_FILES['logo']) && $_FILES['logo']['error'] == 0) {
        $allowed_extensions = ['jpg', 'jpeg', 'png', 'gif'];
        $file_extension = strtolower(pathinfo($_FILES['logo']['name'], PATHINFO_EXTENSION));
        
        if (in_array($file_extension, $allowed_extensions)) {
            $new_logo_name = 'logo_' . time() . '.' . $file_extension;
            $target_dir = '../assets/img/';
            $target_file = $target_dir . $new_logo_name;
            
            if (move_uploaded_file($_FILES['logo']['tmp_name'], $target_file)) {
                // Hapus semua file logo lama (logo_*) agar direktori tidak menumpuk,
                // termasuk file lama yang masih tercatat di DB.
                foreach (glob($target_dir . 'logo_*') as $old_logo_file) {
                    if (basename($old_logo_file) !== $new_logo_name) {
                        @unlink($old_logo_file);
                    }
                }
                $logo = $new_logo_name;
            } else {
                $message = ['type' => 'danger', 'text' => 'Gagal mengupload logo!'];
            }
        } else {
            $message = ['type' => 'danger', 'text' => 'Format file logo tidak didukung!'];
        }
    }

    // Handle ttd kepala upload
    $ttd_kepala = $school_profile['ttd_kepala'] ?? null;
    if (isset($_FILES['ttd_kepala']) && $_FILES['ttd_kepala']['error'] == 0) {
        $allowed_extensions = ['jpg', 'jpeg', 'png'];
        $file_extension = strtolower(pathinfo($_FILES['ttd_kepala']['name'], PATHINFO_EXTENSION));
        
        if (in_array($file_extension, $allowed_extensions)) {
            $new_ttd_name = 'ttd_kepala_' . time() . '.' . $file_extension;
            $target_dir = '../assets/img/';
            $target_file = $target_dir . $new_ttd_name;
            
            if (move_uploaded_file($_FILES['ttd_kepala']['tmp_name'], $target_file)) {
                // Delete old ttd if it exists
                if (!empty($school_profile['ttd_kepala']) && file_exists($target_dir . $school_profile['ttd_kepala'])) {
                    unlink($target_dir . $school_profile['ttd_kepala']);
                }
                $ttd_kepala = $new_ttd_name;
            } else {
                $message = ['type' => 'danger', 'text' => 'Gagal mengupload tanda tangan!'];
            }
        } else {
            $message = ['type' => 'danger', 'text' => 'Format file tanda tangan tidak didukung!'];
        }
    }
    
            if (empty($message)) {
        try {
            $profileColumns = [
                'nama_yayasan' => $nama_yayasan,
                'nama_madrasah' => $nama_madrasah,
                'id_kepala' => $id_kepala,
                'alamat' => $alamat,
                'email_madrasah' => $email_madrasah,
                'website_madrasah' => $website_madrasah,
                'kepala_madrasah' => $kepala_madrasah,
                'nip_kepala' => $nip_kepala,
                'id_bendahara' => $id_bendahara,
                'nsm' => $nsm,
                'npsn' => $npsn,
                'tahun_ajaran' => $tahun_ajaran,
                'semester' => $semester,
                'tanggal_mulai_tahun_ajaran' => $tanggal_mulai_tahun_ajaran,
                'tanggal_jadwal' => $tanggal_jadwal,
                'tempat_jadwal' => $tempat_jadwal,
                'hari_libur_mingguan' => $hari_libur_mingguan,
                'logo' => $logo,
                'ttd_kepala' => $ttd_kepala,
            ];

            $columnMeta = [];
            $stmtCols = $pdo->query('SHOW COLUMNS FROM tb_profil_madrasah');
            while ($col = $stmtCols->fetch(PDO::FETCH_ASSOC)) {
                $name = (string) ($col['Field'] ?? '');
                if ($name !== '') {
                    $columnMeta[$name] = $col;
                }
            }
            if (empty($columnMeta)) {
                throw new RuntimeException('Struktur tabel profil madrasah tidak ditemukan.');
            }

            $profileId = $pdo->query("SELECT id FROM tb_profil_madrasah ORDER BY id ASC LIMIT 1")->fetchColumn();
            $existingRow = ($profileId !== false && $profileId !== null);
            if ($existingRow) {
                $set = [];
                $params = [];
                foreach ($profileColumns as $column => $value) {
                    if (isset($columnMeta[$column])) {
                        $set[] = "`$column` = ?";
                        $params[] = $value;
                    }
                }
                if (empty($set)) {
                    throw new RuntimeException('Tidak ada kolom profil yang dapat diperbarui.');
                }
                $params[] = $profileId;
                $stmt = $pdo->prepare("UPDATE tb_profil_madrasah SET " . implode(', ', $set) . " WHERE id = ?");
                $stmt->execute($params);
            } else {
                $insertData = [];
                foreach ($profileColumns as $column => $value) {
                    if (isset($columnMeta[$column])) {
                        $insertData[$column] = $value;
                    }
                }
                foreach ($columnMeta as $column => $meta) {
                    if (isset($insertData[$column])) {
                        continue;
                    }
                    $extra = strtolower((string) ($meta['Extra'] ?? ''));
                    if (strpos($extra, 'auto_increment') !== false || strpos($extra, 'generated') !== false) {
                        continue;
                    }
                    $nullable = strtoupper((string) ($meta['Null'] ?? 'YES')) === 'YES';
                    $hasDefault = array_key_exists('Default', $meta) && $meta['Default'] !== null;
                    if ($nullable || $hasDefault) {
                        continue;
                    }
                    $type = strtolower((string) ($meta['Type'] ?? ''));
                    if ($column === 'id') {
                        $insertData[$column] = 1;
                    } elseif (preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double|bit)/', $type)) {
                        $insertData[$column] = 0;
                    } elseif (strpos($type, 'datetime') !== false || strpos($type, 'timestamp') !== false) {
                        $insertData[$column] = date('Y-m-d H:i:s');
                    } elseif (strpos($type, 'date') !== false) {
                        $insertData[$column] = date('Y-m-d');
                    } elseif (strpos($type, 'time') !== false) {
                        $insertData[$column] = '00:00:00';
                    } else {
                        $insertData[$column] = '';
                    }
                }
                if (empty($insertData)) {
                    throw new RuntimeException('Tidak ada kolom profil yang dapat disimpan.');
                }
                $columns = array_keys($insertData);
                $placeholders = implode(',', array_fill(0, count($columns), '?'));
                $stmt = $pdo->prepare("INSERT INTO tb_profil_madrasah (`" . implode('`, `', $columns) . "`) VALUES ($placeholders)");
                $stmt->execute(array_values($insertData));
            }
            $saved = true;
        } catch (Throwable $e) {
            $saved = false;
            error_log('Simpan profil madrasah gagal: ' . $e->getMessage());
            $message = ['type' => 'danger', 'text' => 'Gagal menyimpan profil madrasah: ' . $e->getMessage()];
        }
        if ($saved) {
            $message = ['type' => 'success', 'text' => 'Profil madrasah berhasil diperbarui!'];
            // Refresh school profile
            $school_profile = getSchoolProfile($pdo);

            // Refresh bendahara terpilih (dari Data Guru)
            if (!empty($id_bendahara)) {
                try {
                    $stmt_bend = $pdo->prepare("SELECT id_guru, nama_guru, nuptk, jabatan FROM tb_guru WHERE id_guru = ? LIMIT 1");
                    $stmt_bend->execute([(int)$id_bendahara]);
                    $bendahara_terpilih = $stmt_bend->fetch(PDO::FETCH_ASSOC);
                    if ($bendahara_terpilih) {
                        $bendahara = $bendahara_terpilih;
                    }
                } catch (Exception $e) {
                    error_log('Error refreshing bendahara: ' . $e->getMessage());
                }
            }

            // Sinkronkan data sekolah + tahun ajaran + batas tagihan ke modul Pembayaran
            try {
                require_once __DIR__ . '/../pembayaran/config/config.php';
                ensure_pengaturan_tanggal_mulai_column($koneksi);
                $ta_bayar = trim((string)$tahun_ajaran);
                $tgl_mulai_bayar = trim((string)$tanggal_mulai_tahun_ajaran);
                if ($ta_bayar !== '') {
                    if ($tgl_mulai_bayar === '') {
                        $tgl_mulai_bayar = default_tanggal_mulai_tahun_ajaran($ta_bayar);
                    }
                    $nama_bendahara_bayar = trim((string)($bendahara['nama_guru'] ?? ''));
                    $nama_sekolah_bayar = trim((string)$nama_madrasah);
                    $alamat_bayar = trim((string)$alamat);
                    $stmt_bayar = mysqli_prepare($koneksi, "UPDATE pengaturan SET tahun_ajaran = ?, tanggal_mulai_tahun_ajaran = ?, nama_bendahara = COALESCE(NULLIF(?, ''), nama_bendahara), nama_sekolah = COALESCE(NULLIF(?, ''), nama_sekolah), alamat_sekolah = COALESCE(NULLIF(?, ''), alamat_sekolah) WHERE id_pengaturan = 1");
                    if ($stmt_bayar) {
                        mysqli_stmt_bind_param($stmt_bayar, 'sssss', $ta_bayar, $tgl_mulai_bayar, $nama_bendahara_bayar, $nama_sekolah_bayar, $alamat_bayar);
                        mysqli_stmt_execute($stmt_bayar);
                        mysqli_stmt_close($stmt_bayar);
                        pembayaran_log_activity($koneksi, 'Update', 'Sinkron data sekolah, bendahara, tahun ajaran & tanggal mulai tahun ajaran dari Profil Madrasah');
                    }
                }
            } catch (Throwable $e) {
                error_log('Sinkron pengaturan pembayaran: ' . $e->getMessage());
            }
        }
        $_SESSION['profile_madrasah_flash'] = $message;
        header('Location: profil_madrasah.php');
        exit;
    }
    }
}

$tahun_ajaran_profil_options = buildTahunAjaranProfilOptions($school_profile['tahun_ajaran'] ?? null, $tahun_untuk_opsi_profil);

include '../templates/header.php';
include '../templates/sidebar.php';
?>
            <!-- Main Content -->
            <div class="main-content">
                <section class="section">
                    <div class="section-header">
                        <h1>Profil Madrasah</h1>
                        <div class="section-header-breadcrumb">
                            <div class="breadcrumb-item active"><a href="dashboard.php">Dashboard</a></div>
                            <div class="breadcrumb-item">Profil Madrasah</div>
                        </div>
                    </div>

                    <?php if ($message): ?>
                    <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            Swal.fire({
                                title: '<?php echo $message['type'] === 'success' ? 'Sukses!' : 'Error!'; ?>',
                                text: '<?php echo addslashes($message['text']); ?>',
                                icon: '<?php echo $message['type']; ?>',
                                timer: <?php echo $message['type'] === 'success' ? '3000' : '5000'; ?>,
                                timerProgressBar: true,
                                showConfirmButton: false
                            });
                        });
                    </script>
                    <?php endif; ?>

                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header">
                                    <h4>Profil Madrasah</h4>
                                </div>
                                <div class="card-body">
                                    <form method="POST" action="" enctype="multipart/form-data">
                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Nama Yayasan</label>
                                                    <input type="text" class="form-control" name="nama_yayasan" value="<?php echo htmlspecialchars($school_profile['nama_yayasan'] ?? 'YAYASAN PENDIDIKAN ISLAM'); ?>" placeholder="Contoh: YAYASAN PENDIDIKAN ISLAM">
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Nama Madrasah</label>
                                                    <input type="text" class="form-control" name="nama_madrasah" value="<?php echo htmlspecialchars($school_profile['nama_madrasah']); ?>" required>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="row mt-2">
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>NPSN</label>
                                                    <input type="text" class="form-control" name="npsn" value="<?php echo htmlspecialchars($school_profile['npsn'] ?? ''); ?>" placeholder="Contoh: 20363210">
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>NSM</label>
                                                    <input type="text" class="form-control" name="nsm" value="<?php echo htmlspecialchars($school_profile['nsm'] ?? ''); ?>" placeholder="Contoh: 121233200001">
                                                </div>
                                            </div>
                                        </div>

                                        <div class="row mt-2">
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Alamat Madrasah</label>
                                                    <textarea class="form-control" name="alamat" rows="3" placeholder="Alamat lengkap madrasah"><?php echo htmlspecialchars($school_profile['alamat'] ?? ''); ?></textarea>
                                                </div>
                                                  <div class="form-group">
                                                      <label>Kepala Madrasah</label>
                                                      <input type="text" class="form-control" value="<?= htmlspecialchars($kepalaMadrasah['nama_guru'] ?? '-') ?>" readonly>
                                                      <input type="hidden" name="id_kepala" id="id_kepala" value="<?= htmlspecialchars((string)($kepalaMadrasah['id_guru'] ?? '')) ?>">
                                                      <input type="hidden" name="kepala_madrasah_name" id="kepala_madrasah_name" value="<?= htmlspecialchars($kepalaMadrasah['nama_guru'] ?? '') ?>">
                                                      <?php if (!empty($kepalaMadrasah['nama_guru'])): ?>
                                                          <small class="text-muted">Jabatan: Kepala Madrasah</small>
                                                      <?php else: ?>
                                                          <small class="text-muted">Belum ada guru dengan jabatan "Kepala Madrasah". <a href="data_jabatan.php">Atur di Data Jabatan</a>.</small>
                                                      <?php endif; ?>
                                                  </div>
                                                 <div class="form-group">
                                                     <label>NIP Kepala Madrasah</label>
                                                     <input type="text" class="form-control" name="nip_kepala" id="nip_kepala" value="<?php echo htmlspecialchars($school_profile['nip_kepala'] ?? ''); ?>" placeholder="NIP (Kosongkan jika tidak ada)">
                                                 </div>
                                                 <div class="form-group">
                                                     <label>Logo Madrasah</label>
                                                    <div class="mb-2">
                                                        <?php if ($school_profile['logo']): ?>
                                                        <img src="../assets/img/<?php echo $school_profile['logo']; ?>" alt="Logo Madrasah" width="80" height="80" class="img-thumbnail">
                                                        <?php else: ?>
                                                        <p class="text-muted">Logo belum diupload</p>
                                                        <?php endif; ?>
                                                    </div>
                                                    <input type="file" class="form-control" name="logo">
                                                    <small class="text-muted">Format: JPG, PNG, GIF. Maksimal: 2MB</small>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Email Madrasah</label>
                                                    <input type="email" class="form-control" name="email_madrasah" value="<?php echo htmlspecialchars($school_profile['email_madrasah'] ?? ''); ?>" placeholder="Contoh: info@madrasah.sch.id" autocomplete="email">
                                                </div>
                                                <div class="form-group">
                                                    <label>Website Madrasah</label>
                                                    <input type="text" class="form-control" name="website_madrasah" value="<?php echo htmlspecialchars($school_profile['website_madrasah'] ?? ''); ?>" placeholder="Contoh: https://madrasah.sch.id">
                                                </div>
                                                   <div class="form-group">
                                                       <label>Bendahara</label>
                                                       <input type="text" class="form-control" value="<?= htmlspecialchars($bendahara['nama_guru'] ?? '-') ?>" readonly>
                                                       <input type="hidden" name="id_bendahara" id="id_bendahara" value="<?= htmlspecialchars((string)($bendahara['id_guru'] ?? '')) ?>">
                                                       <?php if (!empty($bendahara['nama_guru'])): ?>
                                                           <small class="text-muted">Diambil dari Data Guru: <?= htmlspecialchars($bendahara['nama_guru']) ?><?= !empty($bendahara['jabatan']) ? ' (' . htmlspecialchars($bendahara['jabatan']) . ')' : '' ?>.</small>
                                                       <?php else: ?>
                                                           <small class="text-muted">Belum ada guru dengan jabatan "Bendahara". <a href="data_guru.php">Atur di Data Guru</a>.</small>
                                                       <?php endif; ?>
                                                   </div>
                                                 <div class="form-group">
                                                     <label>Hari libur mingguan</label>
                                                    <select class="form-control" name="hari_libur_mingguan" id="hari_libur_mingguan">
                                                        <?php
                                                        $hlm = strtolower(trim((string)($school_profile['hari_libur_mingguan'] ?? 'jumat')));
                                                        if (!in_array($hlm, ['jumat', 'minggu'], true)) {
                                                            $hlm = 'jumat';
                                                        }
                                                        ?>
                                                        <option value="jumat" <?php echo $hlm === 'jumat' ? 'selected' : ''; ?>>Jum'at</option>
                                                        <option value="minggu" <?php echo $hlm === 'minggu' ? 'selected' : ''; ?>>Ahad</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="row mt-2">
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Tanggal Jadwal Pelajaran</label>
                                                    <input type="date" class="form-control" name="tanggal_jadwal" value="<?php echo htmlspecialchars($school_profile['tanggal_jadwal'] ?? ''); ?>">
                                                    <small class="text-muted">Tanggal pada cetakan jadwal.</small>
                                                </div>
                                                <div class="form-group">
                                                    <label>Tanda Tangan Kepala Madrasah</label>
                                                    <div class="mb-2">
                                                        <?php if (!empty($school_profile['ttd_kepala'])): ?>
                                                        <img src="../assets/img/<?php echo $school_profile['ttd_kepala']; ?>" alt="TTD Kepala" height="80" class="img-thumbnail" style="object-fit: contain;">
                                                        <?php else: ?>
                                                        <p class="text-muted">Tanda tangan belum diupload</p>
                                                        <?php endif; ?>
                                                    </div>
                                                    <input type="file" class="form-control" name="ttd_kepala">
                                                    <small class="text-muted">Format: JPG, PNG. Background transparan disarankan.</small>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Tahun Ajaran</label>
                                                    <select class="form-control" name="tahun_ajaran" required>
                                                        <option value="">Pilih Tahun Ajaran</option>
                                                        <?php
                                                        $curTa = $school_profile['tahun_ajaran'] ?? '';
                                                        foreach ($tahun_ajaran_profil_options as $optTa) {
                                                            $sel = ($curTa === $optTa) ? ' selected' : '';
                                                            echo '<option value="' . htmlspecialchars($optTa) . '"' . $sel . '>' . htmlspecialchars($optTa) . '</option>';
                                                        }
                                                        ?>
                                                    </select>
                                                </div>
                                                <div class="form-group">
                                                    <label>Tanggal Mulai Tahun Ajaran</label>
                                                    <input type="date" class="form-control" name="tanggal_mulai_tahun_ajaran" value="<?php echo htmlspecialchars($school_profile['tanggal_mulai_tahun_ajaran'] ?? ''); ?>">
                                                    <small class="text-muted">Batas kemunculan tagihan tahun ajaran sebelumnya di modul Pembayaran.</small>
                                                </div>
                                                <div class="form-group">
                                                    <label>Semester</label>
                                                    <select class="form-control" name="semester" required>
                                                        <option value="">Pilih Semester</option>
                                                        <option value="Semester 1" <?php echo (isset($school_profile['semester']) && $school_profile['semester'] == 'Semester 1') ? 'selected' : ''; ?>>Semester 1</option>
                                                        <option value="Semester 2" <?php echo (isset($school_profile['semester']) && $school_profile['semester'] == 'Semester 2') ? 'selected' : ''; ?>>Semester 2</option>
                                                    </select>
                                                </div>
                                                <div class="form-group mb-0">
                                                    <label>Tempat Jadwal</label>
                                                    <input type="text" class="form-control" name="tempat_jadwal" value="<?php echo htmlspecialchars($school_profile['tempat_jadwal'] ?? ''); ?>" placeholder="Contoh: Jakarta">
                                                    <small class="text-muted">Tempat pada cetakan jadwal.</small>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <div class="row mt-4">
                                            <div class="col-12 text-center">
                                                <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="row">
                        <div class="col-12">
                            <div class="card shadow border-left-danger">
                                <div class="card-header py-3">
                                    <h6 class="m-0 font-weight-bold text-danger">Reset Data (Pergantian Tahun Ajaran)</h6>
                                </div>
                                <div class="card-body">
                                    <div class="alert alert-danger">
                                        <i class="fas fa-exclamation-triangle"></i> <b>PERHATIAN PENTING!</b><br>
                                        Fitur ini digunakan untuk <b>MENGHAPUS TOTAL</b> seluruh data untuk memulai Tahun Ajaran Baru. 
                                        Data yang dihapus <b>TIDAK DAPAT DIKEMBALIKAN</b>. Pastikan Anda sudah melakukan backup data jika diperlukan.
                                    </div>
                                    
                                    <form method="POST" data-confirm="PERINGATAN KERAS: Anda akan menghapus SELURUH DATA yang dipilih. Tindakan ini TIDAK DAPAT DIBATALKAN. Apakah Anda yakin ingin melanjutkan?" data-confirm-title="Hapus Semua Data Terpilih" data-confirm-danger="1" data-confirm-button="Ya, Hapus!">
                                        <input type="hidden" name="reset_annual_data" value="1">
                                        
                                        <div class="form-group">
                                            <div class="custom-control custom-checkbox mb-3">
                                                <input type="checkbox" class="custom-control-input" id="reset_data" name="reset_data" value="1">
                                                <label class="custom-control-label font-weight-bold text-danger" for="reset_data">Reset Total Data Kehadiran</label>
                                                <small class="d-block text-muted">Menghapus SELURUH data kehadiran Siswa dan Guru dari database (Truncate).</small>
                                            </div>
                                            
                                            <div class="custom-control custom-checkbox mb-3">
                                                <input type="checkbox" class="custom-control-input" id="reset_jurnal" name="reset_jurnal" value="1">
                                                <label class="custom-control-label font-weight-bold text-danger" for="reset_jurnal">Reset Total Jurnal Mengajar</label>
                                                <small class="d-block text-muted">Menghapus SELURUH data Jurnal Mengajar guru dari database (Truncate).</small>
                                            </div>
                                        </div>

                                        <div class="form-group">
                                            <div class="custom-control custom-checkbox my-1 mr-sm-2">
                                                <input type="checkbox" class="custom-control-input" id="confirmReset" name="confirm_reset" value="1" required>
                                                <label class="custom-control-label" for="confirmReset">Saya sadar sepenuhnya bahwa data akan hilang permanen</label>
                                            </div>
                                            <button type="submit" class="btn btn-danger mt-2">
                                                <i class="fas fa-bomb"></i> Proses Reset Data Tahunan
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="card card-danger">
                                <div class="card-header">
                                    <h4>Manajemen Data Nilai (Hapus Data Lama)</h4>
                                </div>
                                <div class="card-body">
                                    <div class="alert alert-light">
                                        <i class="fas fa-info-circle"></i> Fitur ini digunakan untuk menghapus data nilai lama yang sudah tidak diperlukan.
                                        Data yang dihapus <b>TIDAK DAPAT DIKEMBALIKAN</b>. Pastikan Anda memilih Tahun Ajaran dan Semester dengan benar.
                                    </div>
                                    <form method="POST" action="" data-confirm="PERINGATAN: Apakah Anda yakin ingin menghapus data nilai yang dipilih? Tindakan ini tidak dapat dibatalkan!" data-confirm-title="Hapus Data Nilai" data-confirm-danger="1" data-confirm-button="Ya, Hapus!">
                                        <input type="hidden" name="action" value="delete_grades">
                                        
                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Tahun Ajaran</label>
                                                    <select class="form-control" name="del_tahun_ajaran" required>
                                                        <option value="">Pilih Tahun Ajaran</option>
                                                        <?php foreach ($years as $y): ?>
                                                            <?php if (!empty($y)): ?>
                                                            <option value="<?= htmlspecialchars($y) ?>"><?= htmlspecialchars($y) ?></option>
                                                            <?php endif; ?>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="form-group">
                                                    <label>Semester</label>
                                                    <select class="form-control" name="del_semester" required>
                                                        <option value="">Pilih Semester</option>
                                                        <option value="Semester 1">Semester 1</option>
                                                        <option value="Semester 2">Semester 2</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                        
                                        <div class="form-group">
                                            <label class="d-block font-weight-bold">Pilih Data yang Akan Dihapus:</label>
                                            <div class="custom-control custom-checkbox custom-control-inline">
                                                <input type="checkbox" class="custom-control-input" name="del_types[]" value="harian" id="del_harian">
                                                <label class="custom-control-label" for="del_harian">Nilai Harian</label>
                                            </div>
                                            <div class="custom-control custom-checkbox custom-control-inline">
                                                <input type="checkbox" class="custom-control-input" name="del_types[]" value="kokurikuler" id="del_kokurikuler">
                                                <label class="custom-control-label" for="del_kokurikuler">Nilai Kokurikuler</label>
                                            </div>
                                            <div class="custom-control custom-checkbox custom-control-inline">
                                                <input type="checkbox" class="custom-control-input" name="del_types[]" value="semester" id="del_semester">
                                                <label class="custom-control-label" for="del_semester">Nilai Semester (UTS, UAS, PAT, Pra Ujian)</label>
                                            </div>
                                        </div>
                                        
                                        <div class="form-group">
                                            <button type="submit" class="btn btn-danger">Hapus Data Terpilih</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-12">
                            <div class="card shadow border-left-warning">
                                <div class="card-header py-3">
                                    <h6 class="m-0 font-weight-bold text-warning">Pembersihan Data (Maintenance)</h6>
                                </div>
                                <div class="card-body">
                                    <div class="alert alert-light">
                                        <i class="fas fa-exclamation-triangle"></i> Fitur ini digunakan untuk menghapus data lama (sebelum tanggal tertentu) yang sudah tidak diperlukan. Harap berhati-hati karena data yang dihapus tidak dapat dikembalikan.
                                    </div>
                                    
                                    <form method="POST" data-confirm="Apakah Anda yakin ingin menghapus data ini? Tindakan ini tidak dapat dibatalkan!" data-confirm-title="Hapus Data" data-confirm-danger="1" data-confirm-button="Ya, Hapus!">
                                        <input type="hidden" name="cleanup_type" value="bulk_cleanup">
                                        
                                        <div class="form-group row">
                                            <label class="col-sm-3 col-form-label">Hapus Data Sebelum Tanggal</label>
                                            <div class="col-sm-4">
                                                <input type="date" name="cutoff_date" class="form-control" required>
                                                <small class="text-muted">Semua data sebelum tanggal ini akan dihapus.</small>
                                            </div>
                                        </div>

                                        <div class="form-group row">
                                            <label class="col-sm-3 col-form-label">Pilih Data untuk Dihapus</label>
                                            <div class="col-sm-9">
                                                <div class="custom-control custom-checkbox">
                                                    <input type="checkbox" class="custom-control-input" id="cleanupAttendanceStudent" name="cleanup_attendance_student" value="1" checked>
                                                    <label class="custom-control-label" for="cleanupAttendanceStudent">Kehadiran Siswa</label>
                                                </div>
                                                <div class="custom-control custom-checkbox">
                                                    <input type="checkbox" class="custom-control-input" id="cleanupAttendanceTeacher" name="cleanup_attendance_teacher" value="1" checked>
                                                    <label class="custom-control-label" for="cleanupAttendanceTeacher">Kehadiran Guru</label>
                                                </div>
                                                <div class="custom-control custom-checkbox">
                                                    <input type="checkbox" class="custom-control-input" id="cleanupJournals" name="cleanup_journals" value="1">
                                                    <label class="custom-control-label" for="cleanupJournals">Jurnal Mengajar</label>
                                                </div>
                                                <div class="custom-control custom-checkbox">
                                                    <input type="checkbox" class="custom-control-input" id="cleanupLogs" name="cleanup_logs" value="1">
                                                    <label class="custom-control-label" for="cleanupLogs">Log Aktivitas</label>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="form-group row">
                                            <div class="col-sm-3"></div>
                                            <div class="col-sm-9">
                                                <div class="custom-control custom-checkbox my-1 mr-sm-2">
                                                    <input type="checkbox" class="custom-control-input" id="confirmCleanup" name="confirm_cleanup" value="1" required>
                                                    <label class="custom-control-label" for="confirmCleanup">Saya mengerti konsekuensinya dan ingin melanjutkan</label>
                                                </div>
                                                <button type="submit" name="cleanup_data" class="btn btn-warning mt-2">
                                                    <i class="fas fa-trash"></i> Hapus Data Terpilih
                                                </button>
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="card shadow border-left-danger">
                                <div class="card-header py-3">
                                    <h6 class="m-0 font-weight-bold text-danger">Pembayaran</h6>
                                </div>
                                <div class="card-body">
                                    <h6 class="font-weight-bold text-danger">Arsip &amp; Hapus Transaksi Lama</h6>
                                    <p class="text-muted mb-3">
                                        Transaksi pembayaran tahun ajaran lama akan diringkas ke arsip tagihan, lalu data transaksi detailnya dihapus agar database tidak penuh. Tagihan dan status bulan yang sudah dibayar tetap dipertahankan.
                                        <br><strong class="text-danger">PERINGATAN: Riwayat detail transaksi lama akan hilang dari menu transaksi setelah dihapus.</strong>
                                    </p>
                                    <form method="POST" action="" data-confirm="PERINGATAN: Transaksi tahun ajaran lama akan diarsipkan ringkas lalu dihapus dari data transaksi. Riwayat detail transaksi lama tidak akan tampil lagi. Pastikan Anda sudah backup/export data. Lanjutkan?" data-confirm-title="Arsipkan Transaksi Lama" data-confirm-danger="1" data-confirm-button="Ya, Lanjutkan">
                                        <input type="hidden" name="reset_data_pembayaran" value="1">
                                        <button type="submit" class="btn btn-danger">
                                            <i class="fas fa-archive"></i> Arsip &amp; Hapus Transaksi Lama
                                        </button>
                                    </form>
                                    <hr>
                                    <p class="text-muted mb-0">
                                        Tahun ajaran aktif dan batas kemunculan tagihan tahun ajaran sebelumnya diatur pada form <strong>Profil Madrasah</strong> di atas (kolom <strong>Tanggal Mulai Tahun Ajaran</strong>). Modul Pembayaran mengikuti nilai tersebut secara otomatis.
                                    </p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="card shadow border-left-info">
                                <div class="card-header py-3">
                                    <h6 class="m-0 font-weight-bold text-info">Tabungan Siswa</h6>
                                </div>
                                <div class="card-body">
                                    <p class="text-muted mb-3">
                                        Modul Tabungan Siswa (hasil integrasi e-Tabs ke SIMAD). Menu: <strong>Tabungan &rarr; Ringkasan Tabungan / Setoran / Penarikan / Info Kas / Data Tabungan / Laporan Tabungan / Riwayat Transaksi</strong>.
                                        Penarikan dengan tujuan <strong>Pembayaran</strong> langsung dicatat di tabel <code>pembayaran</code> (modul Pembayaran Siswa) sehingga tagihan siswa menjadi lunas.
                                    </p>

                                    <h6 class="font-weight-bold text-danger">Reset Data Tabungan</h6>
                                    <p class="text-muted">
                                        Menghapus seluruh transaksi setoran &amp; penarikan beserta riwayat auditnya. Riwayat pembayaran yang sudah tercatat di modul Pembayaran tidak ikut terhapus.
                                    </p>
                                    <form method="POST" action="" data-confirm="Seluruh data transaksi dan riwayat tabungan akan dihapus dan tidak dapat dikembalikan. Lanjutkan?" data-confirm-title="Reset Data Tabungan" data-confirm-danger="1" data-confirm-button="Ya, Reset!">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(appCsrfToken()) ?>">
                                        <input type="hidden" name="reset_tabungan" value="1">
                                        <div class="custom-control custom-checkbox my-2">
                                            <input type="checkbox" class="custom-control-input" id="confirmResetTabungan" name="confirm_reset_tabungan" value="1" required>
                                            <label class="custom-control-label" for="confirmResetTabungan">Saya mengerti konsekuensinya dan ingin melanjutkan</label>
                                        </div>
                                        <button type="submit" class="btn btn-danger">
                                            <i class="fas fa-trash"></i> Reset Data Tabungan
                                        </button>
                                    </form>

                                    <hr>
                                    <h6 class="font-weight-bold text-info">Import Data e-Tabs</h6>
                                    <p class="text-muted">
                                        Menarik data transaksi &amp; riwayat dari database e-Tabs (<code>db_tabsis</code>) ke tabel tabungan SIMAD, lalu menautkan penarikan pembayaran lama ke data Pembayaran.
                                        Proses ini idempoten &mdash; data yang sudah ada tidak diduplikasi.
                                    </p>
                                    <form method="POST" action="" data-confirm="Import data e-Tabs ke data tabungan SIMAD? Data yang sudah ada tidak akan diduplikasi." data-confirm-title="Import Data e-Tabs" data-confirm-button="Ya, Import">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(appCsrfToken()) ?>">
                                        <input type="hidden" name="migrasi_tabungan_etabs" value="1">
                                        <button type="submit" class="btn btn-info">
                                            <i class="fas fa-file-import"></i> Import Data e-Tabs
                                        </button>
                                    </form>

                                    <hr>
                                    <h6 class="font-weight-bold text-warning">Bersihkan Riwayat Tidak Aktif</h6>
                                    <p class="text-muted">Menghapus baris riwayat transaksi yang berstatus <em>Tidak Aktif</em> (sudah dihapus sebelumnya).</p>
                                    <form method="POST" action="" data-confirm="Hapus seluruh riwayat transaksi tidak aktif?" data-confirm-title="Hapus Riwayat Tidak Aktif" data-confirm-danger="1" data-confirm-button="Ya, Hapus!">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(appCsrfToken()) ?>">
                                        <input type="hidden" name="hapus_riwayat_tabungan" value="1">
                                        <button type="submit" class="btn btn-warning">
                                            <i class="fas fa-broom"></i> Hapus Riwayat Tidak Aktif
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                </section>
            </div>
<?php
include '../templates/footer.php';
?>
