<?php
/**
 * SIMAD feature manifest.
 *
 * The feature CODE is permanent. Menus, page titles and URLs may change
 * without changing the code, so entitlements keep working across releases.
 * Never delete a code here when a feature is renamed; update the label only.
 *
 * New features must be added here (or via simad_feature_register()) before
 * they can be sold or assigned to a package in Superadmin.
 */

if (!defined('SIMAD_FEATURE_MANIFEST_LOADED')) {
    define('SIMAD_FEATURE_MANIFEST_LOADED', true);
}

if (!function_exists('simad_feature_manifest')) {
    function simad_feature_manifest(): array
    {
        return [
            'core.dashboard' => [
                'name' => 'Dashboard',
                'description' => 'Ringkasan operasional madrasah dan pintasan modul.',
                'category' => 'Inti',
                'group' => 'Inti',
                'module' => 'Dashboard',
                'version' => '1.0.0',
            ],
            'core.students' => [
                'name' => 'Data Siswa',
                'description' => 'Data induk siswa, alumni, prestasi, kartu QR, dan kenaikan kelas.',
                'category' => 'Inti',
                'group' => 'Inti',
                'module' => 'Kesiswaan',
                'version' => '1.0.0',
            ],
            'core.teachers' => [
                'name' => 'Data Guru',
                'description' => 'Data guru, jabatan, kartu QR, dan penugasan.',
                'category' => 'Inti',
                'group' => 'Inti',
                'module' => 'Kepegawaian',
                'version' => '1.0.0',
            ],
            'core.classes' => [
                'name' => 'Data Kelas',
                'description' => 'Kelas, struktur kelas, dan kelompok belajar.',
                'category' => 'Inti',
                'group' => 'Inti',
                'module' => 'Kesiswaan',
                'version' => '1.0.0',
            ],
            'core.users' => [
                'name' => 'Pengguna & Hak Akses',
                'description' => 'Akun pengguna dan pembatasan akses per level.',
                'category' => 'Inti',
                'group' => 'Inti',
                'module' => 'Pengaturan',
                'version' => '1.0.0',
            ],
            'core.institution_profile' => [
                'name' => 'Profil Madrasah',
                'description' => 'Identitas, logo, kepala madrasah, dan data resmi lembaga.',
                'category' => 'Inti',
                'group' => 'Inti',
                'module' => 'Pengaturan',
                'version' => '1.0.0',
            ],
            'settings.theme' => [
                'name' => 'Tema Warna Tampilan',
                'description' => 'Pilihan tema warna solid dan gradasi untuk antarmuka SIMAD.',
                'category' => 'Teknologi',
                'group' => 'Teknologi',
                'module' => 'Pengaturan',
                'version' => '1.0.0',
            ],
            'academic.subjects' => [
                'name' => 'Mata Pelajaran',
                'description' => 'Master mata pelajaran dan pemetaannya.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
            ],
            'academic.curriculum' => [
                'name' => 'Kurikulum',
                'description' => 'Pengaturan kurikulum, capaian, dan struktur pembelajaran.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
            ],
            'academic.curriculum_reference' => [
                'name' => 'Referensi Kurikulum',
                'description' => 'Unggah dan kelola dokumen referensi kurikulum untuk perangkat pembelajaran. Khusus proyek utama dan paket internal.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
                'internal_only' => true,
            ],
            'academic.grades' => [
                'name' => 'Nilai Akademik',
                'description' => 'Input dan rekap nilai harian, UTS, UAS, PAT, dan kokurikuler.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.exams' => [
                'name' => 'Ujian & Peserta Ujian',
                'description' => 'Data peserta, nilai ujian, dan tingkat ujian.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.reports' => [
                'name' => 'Rekap & Legger Nilai',
                'description' => 'Rekapitulasi nilai lintas kelas dan semester.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.lesson_plans' => [
                'name' => 'Perangkat Pembelajaran',
                'description' => 'Bahan ajar, buku ajar, program pengayaan, dan remidi.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.question_bank' => [
                'name' => 'Bank Soal',
                'description' => 'Bank soal, pembuatan soal, dan penugasan siswa.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.online_exam' => [
                'name' => 'Ujian Online & Koreksi',
                'description' => 'Pelaksanaan ujian daring, koreksi otomatis, dan analisis soal.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'attendance.students' => [
                'name' => 'Absensi Siswa',
                'description' => 'Absensi harian dan rekap kehadiran siswa.',
                'category' => 'Kehadiran',
                'group' => 'Kehadiran',
                'module' => 'Absensi',
                'version' => '1.0.0',
            ],
            'attendance.teachers' => [
                'name' => 'Absensi Guru',
                'description' => 'Absensi dan rekap kehadiran guru.',
                'category' => 'Kehadiran',
                'group' => 'Kehadiran',
                'module' => 'Absensi',
                'version' => '1.0.0',
            ],
            'attendance.prayer' => [
                'name' => 'Absensi Sholat',
                'description' => 'Kehadiran sholat berjamaah dan dhuha.',
                'category' => 'Kehadiran',
                'group' => 'Kehadiran',
                'module' => 'Absensi',
                'version' => '1.0.0',
            ],
            'attendance.extracurricular' => [
                'name' => 'Kehadiran Ekstrakurikuler',
                'description' => 'Absensi dan rekap kehadiran kegiatan ekstrakurikuler.',
                'category' => 'Kehadiran',
                'group' => 'Kehadiran',
                'module' => 'Ekstrakurikuler',
                'version' => '1.0.0',
            ],
            'schedule.regular' => [
                'name' => 'Jadwal Reguler',
                'description' => 'Jadwal pelajaran, piket, imam, dan pembina upacara.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.lessons' => [
                'name' => 'Jadwal Les & Jurnal Mengajar',
                'description' => 'Jadwal les, jurnal mengajar, dan absensi les.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'extracurricular.management' => [
                'name' => 'Manajemen Ekstrakurikuler',
                'description' => 'Data ekstrakurikuler, pembina, anggota, dan anggaran kegiatan.',
                'category' => 'Ekstrakurikuler',
                'group' => 'Ekstrakurikuler',
                'module' => 'Ekstrakurikuler',
                'version' => '1.0.0',
            ],
            'extracurricular.pramuka' => [
                'name' => 'Kepramukaan',
                'description' => 'Tingkat barung, pembina, latihan, dan syarat kecakapan umum.',
                'category' => 'Ekstrakurikuler',
                'group' => 'Pramuka',
                'module' => 'Pramuka',
                'version' => '1.0.0',
            ],
            'finance.budget' => [
                'name' => 'RAB & Anggaran',
                'description' => 'Rencana anggaran madrasah, ujian, ekstrakurikuler, dan kategori anggaran.',
                'category' => 'Keuangan',
                'group' => 'Keuangan',
                'module' => 'Anggaran',
                'version' => '1.0.0',
            ],
            'finance.payments' => [
                'name' => 'Pembayaran Siswa',
                'description' => 'Tagihan, pembayaran, dan rekonsiliasi keuangan siswa.',
                'category' => 'Keuangan',
                'group' => 'Keuangan',
                'module' => 'Pembayaran',
                'version' => '1.0.0',
            ],
            'finance.payroll' => [
                'name' => 'Gaji Guru',
                'description' => 'Komponen gaji, potongan, dan legger penggajian.',
                'category' => 'Keuangan',
                'group' => 'Keuangan',
                'module' => 'Penggajian',
                'version' => '1.0.0',
            ],
            'finance.savings' => [
                'name' => 'Tabungan Siswa',
                'description' => 'Setoran, penarikan, kas, kartu, dan laporan tabungan siswa.',
                'category' => 'Keuangan',
                'group' => 'Keuangan',
                'module' => 'Tabungan',
                'version' => '1.0.0',
            ],
            'finance.honor' => [
                'name' => 'Honor & Insentif',
                'description' => 'Data honor, insentif, pembina, dan ekstrakurikuler untuk pembayaran honor.',
                'category' => 'Keuangan',
                'group' => 'Keuangan',
                'module' => 'Honor',
                'version' => '1.0.0',
            ],
            'inventory.management' => [
                'name' => 'Inventaris',
                'description' => 'Data inventaris, kategori, dan mutasi aset madrasah.',
                'category' => 'Sarana',
                'group' => 'Sarana',
                'module' => 'Inventaris',
                'version' => '1.0.0',
            ],
            'letters.incoming' => [
                'name' => 'Surat Masuk',
                'description' => 'Registrasi dan tindak lanjut surat masuk.',
                'category' => 'Persuratan',
                'group' => 'Persuratan',
                'module' => 'Surat',
                'version' => '1.0.0',
            ],
            'letters.outgoing' => [
                'name' => 'Surat Keluar',
                'description' => 'Pembuatan dan registrasi surat keluar.',
                'category' => 'Persuratan',
                'group' => 'Persuratan',
                'module' => 'Surat',
                'version' => '1.0.0',
            ],
            'letters.certificates' => [
                'name' => 'Surat Keterangan & Kelulusan',
                'description' => 'Surat keterangan siswa, keputusan, dan kelulusan.',
                'category' => 'Persuratan',
                'group' => 'Persuratan',
                'module' => 'Surat',
                'version' => '1.0.0',
            ],
            'calendar.education' => [
                'name' => 'Kalender Pendidikan',
                'description' => 'Kalender akademik, hari efektif, dan agenda madrasah.',
                'category' => 'Akademik',
                'group' => 'Akademik',
                'module' => 'Kalender',
                'version' => '1.0.0',
            ],
            'management.work_program' => [
                'name' => 'Program Kerja, RKJM & RKT',
                'description' => 'Komponen program kerja, program kerja tahunan, RKJM, RKT, laporan, cetak, dan ekspor.',
                'category' => 'Manajemen',
                'group' => 'Manajemen',
                'module' => 'Perencanaan',
                'version' => '1.0.0',
            ],
            'management.committee' => [
                'name' => 'Komite Madrasah',
                'description' => 'Susunan, cetak, dan ekspor data komite madrasah.',
                'category' => 'Manajemen',
                'group' => 'Manajemen',
                'module' => 'Kelembagaan',
                'version' => '1.0.0',
            ],
            'supervision.management' => [
                'name' => 'Supervisi',
                'description' => 'Program, jadwal, dan hasil supervisi pembelajaran.',
                'category' => 'Mutu',
                'group' => 'Mutu',
                'module' => 'Supervisi',
                'version' => '1.0.0',
            ],
            'communication.forum' => [
                'name' => 'Diskusi & Komunikasi',
                'description' => 'Forum guru, diskusi kelas, dan komunikasi internal.',
                'category' => 'Kolaborasi',
                'group' => 'Kolaborasi',
                'module' => 'Komunikasi',
                'version' => '1.0.0',
            ],
            'integration.api' => [
                'name' => 'Integrasi API',
                'description' => 'Pengaturan endpoint keluar/masuk dan kunci API.',
                'category' => 'Teknologi',
                'group' => 'Teknologi',
                'module' => 'Integrasi',
                'version' => '1.0.0',
            ],
            'system.backup' => [
                'name' => 'Backup & Restore',
                'description' => 'Pencadangan dan pemulihan basis data aplikasi.',
                'category' => 'Teknologi',
                'group' => 'Teknologi',
                'module' => 'Sistem',
                'version' => '1.0.0',
            ],
            'system.activity_log' => [
                'name' => 'Log Aktivitas',
                'description' => 'Jejak aktivitas pengguna dan peristiwa sistem.',
                'category' => 'Teknologi',
                'group' => 'Teknologi',
                'module' => 'Sistem',
                'version' => '1.0.0',
            ],
        ];
    }
}

if (!function_exists('simad_feature_path_rules')) {
    /**
     * Ordered path -> feature code rules. First match wins.
     * Rules exist so direct URL/API access is authorized server-side,
     * even when a menu item is simply hidden.
     */
    function simad_feature_path_rules(): array
    {
        return [
            // Administrasi inti dan halaman sistem.
            ['integration.api', '#^admin/pengaturan_endpoint\.php$#'],
            ['system.backup', '#^admin/backup_restore\.php$#'],
            ['system.activity_log', '#^admin/activity_log\.php$#'],
            ['core.users', '#^admin/pengguna\.php$#'],
            ['core.institution_profile', '#^admin/(profil_madrasah|pengaturan_presensi|setup_ttd_digital)\.php$#'],

            // Dashboard semua peran.
            ['core.dashboard', '#^(admin/(simple_)?dashboard|guru/dashboard|tata_usaha/dashboard|bendahara/(dashboard|_summary)|kepala/dashboard|wali/dashboard|siswa/dashboard|admin/mark_notification_read|dashboard)\.php$#'],

            // API dan identitas inti.
            ['core.students', '#^api/v1/students\.php$#'],
            ['core.classes', '#^api/v1/classes\.php$#'],
            ['core.teachers', '#^api/v1/teachers\.php$#'],
            ['core.teachers', '#^ajax/update_foto_guru\.php$#'],
            ['extracurricular.management', '#^api/v1/extracurriculars\.php$#'],

            // Kepramukaan dan ekstrakurikuler.
            ['extracurricular.pramuka', '#^(admin/(data_tingkat_barung|data_pembina_pramuka|data_barung|absensi_latihan_pramuka|rekap_absensi_latihan_pramuka|syarat_kecakapan_umum|cetak_data_barung|cetak_data_pembina_pramuka|cetak_rekap_absensi_latihan_pramuka)\.php|config/pramuka_latihan\.php)$#'],
            ['attendance.extracurricular', '#^(admin/(kehadiran_ekstra|rekap_kehadiran_ekstra|cetak_rekap_kehadiran_ekstra)\.php|config/ekstra_kehadiran\.php)$#'],

            // Keuangan: tabungan, honor, pembayaran, anggaran, penggajian.
            ['finance.savings', '#^(bendahara/tabungan_[a-z_]+\.php|siswa/tabungan_siswa\.php)$#'],
            ['finance.honor', '#^bendahara/(gaji_honor|gaji_legger_honor|gaji_insentif|gaji_ekstrakurikuler|gaji_pembina)\.php$#'],
            ['finance.payments', '#^(pembayaran/|bendahara/(tagihan_siswa|ringkasan_spp|laporan_pembayaran|_pembayaran_summary)\.php$|siswa/(tagihan_siswa|laporan_pembayaran|biaya_ujian)\.php$|config/pembayaran_(db|local)\.php$)#'],
            ['finance.budget', '#^admin/(rab_madrasah|rab_ujian|kategori_anggaran|cetak_rab_madrasah|cetak_rab_ujian|export_excel_rab_(madrasah|ujian)|export_.*rab.*)\.php$#'],
            ['finance.payroll', '#^(bendahara/gaji_[a-z_]+\.php|guru/data_gaji\.php|config/gaji_sync\.php)$#'],
            ['extracurricular.management', '#^admin/(data_ekstrakurikuler|data_pembina_ekstrakurikuler|data_anggota_ekskul|data_anggota_ekskul_legacy_redirect|data_anggota_rebana|data_anggota_pencak_silat|rab_ekstrakurikuler|export_excel_rab_ekstra|cetak_rab_ekstra)\.php$#'],

            // Sarana, persuratan, dan kalender.
            ['inventory.management', '#^(admin/(data_inventaris|kategori_inventaris)\.php|config/export_inventaris_(excel|pdf)\.php)$#'],
            ['letters.incoming', '#^(admin/surat_masuk\.php|config/sims_surat_helper\.php)$#'],
            ['letters.outgoing', '#^admin/surat_keluar\.php$#'],
            ['letters.certificates', '#^(admin/(surat_keterangan|surat_keputusan|print_surat_keterangan|view_surat|pengaturan_cetak_suket|export_surat_keterangan_pdf|cetak_surat_kelulusan)\.php|siswa/(info_kelulusan|cetak_surat_kelulusan)\.php)$#'],
            ['calendar.education', '#^(admin/(kalender_pendidikan|setup_kalender|export_kalender|ajax_kalender)\.php|wali/agenda_kelas\.php|config/agenda\.php)$#'],

            // Manajemen madrasah.
            ['management.work_program', '#^(kepala/(program_kerja|komponen_program_kerja|laporan_program_kerja|cetak_program_kerja|cetak_komponen_program_kerja|cetak_progja|export_program_kerja_excel|export_komponen_program_kerja_excel|export_progja_excel|rkjm|rkjm_ajax|rkjm_template|cetak_rkjm|rkt|rkt_ajax|rkt_template|cetak_rkt)\.php|admin/(program_kerja|cetak_program_kerja|cetak_progja|export_program_kerja_excel|export_progja_excel)\.php|config/(program_kerja_master|rkjm_helper|rkjm_templates_default|rkt_helper|rkt_templates_default)\.php)$#'],
            ['management.committee', '#^admin/(komite_madrasah|cetak_komite_madrasah|export_komite_excel)\.php$#'],
            ['communication.forum', '#^(guru/(forum|diskusi|komunikasi_kelas)\.php|wali/komunikasi_ortu\.php|siswa/diskusi\.php|config/diskusi_helper\.php)$#'],

            // Akademik.
            ['academic.online_exam', '#^(guru/(koreksi_soal|ajax_koreksi_soal|detail_koreksi|cetak_analisis_soal|scan_koreksi|export_analisis_soal_.*)\.php|wali/koreksi_soal\.php|siswa/kerjakan_kuis\.php|config/(koreksi_helper|koreksi_schema)\.php)$#'],
            ['academic.question_bank', '#^(guru/(bank_soal|generate_soal|preview_bank_soal|download_bank_soal|buat_soal_tugas|detail_tugas|preview_tugas|export_pengumpulan_tugas_.*|ajax_generate_soal|download_template_soal|tugas)\.php|siswa/tugas\.php)$#'],
            ['academic.lesson_plans', '#^(guru/(perangkat_pembelajaran|generate_perangkat|preview_perangkat|download_perangkat|bahan_ajar|buku_ajar|catatan_perkembangan|data_perkembangan|preview_bahan|program_pengayaan|program_remidi|kelompok_belajar|export_perangkat_.*|export_buku_ajar_.*|export_catatan_.*|export_program_.*|export_kelompok_.*|cetak_buku_ajar|cetak_kelompok_belajar)\.php|(admin|tata_usaha)/(program_pengayaan|program_remidi)\.php|siswa/bahan_ajar\.php|config/(export_program_(pengayaan|remidi)_(excel|pdf)|learning_schema|kelompok_belajar_helper)\.php)$#'],
            ['academic.curriculum_reference', '#^admin/(pengaturan_kurikulum|ajax_ekstrak_kurikulum)\.php$#'],
            ['academic.curriculum', '#^(guru/ajax_generate_perangkat\.php|config/kurikulum_helper\.php)$#'],
            ['academic.reports', '#^(admin|guru)/rekap_nilai\.php$#'],
            ['academic.exams', '#^(admin/(data_peserta_ujian|data_nilai_ujian|cetak_rab_ujian)\.php|guru/cetak_ljk\.php)$#'],
            ['academic.subjects', '#^admin/mata_pelajaran\.php$#'],
            ['academic.grades', '#^((admin|guru|wali)/(nilai_harian|nilai_uts|nilai_uas|nilai_pat|nilai_pra_ujian|nilai_ujian|nilai_kokurikuler|rekap_nilai)\.php|guru/(ajax_nilai_.*|setup_nilai_semester|add_nilai_jadi_column|export_nilai_.*|export_rekap_nilai_.*)\.php|siswa/(nilai_pra_ujian|nilai_ujian|rekap_nilai)\.php)$#'],

            // Jadwal.
            ['schedule.lessons', '#^(ajax/check_jam_terisi\.php|admin/(jadwal_les|jurnal_les|jurnal_mengajar|setup_jurnal_les|absensi_les_siswa|absensi_les_guru|rekap_absensi_les_siswa|rekap_absensi_les_guru|cetak_jadwal_les.*|cetak_rekap_les.*)\.php|guru/(jadwal_les|jurnal_les|jurnal_mengajar|jadwal_ramadhan|jadwal_reguler)\.php|tata_usaha/jadwal_les\.php|kepala/(jadwal_les|jurnal_mengajar)\.php|wali/jadwal_les\.php|siswa/(jadwal_les|cetak_rekap_les|rekap_absensi_les)\.php|config/export_(jadwal_les|jurnal_les|rekap_les|rekap_les_guru)_(excel|pdf)\.php|config/export_jurnal_(excel|pdf)\.php)$#'],
            ['schedule.regular', '#^(admin/(jadwal_reguler|jadwal_seragam|jadwal_seragam_siswa|jadwal_imam|jadwal_piket|jadwal_pembina_upacara|jadwal_ramadhan|alter_schedule_schema|jam_mengajar|process_jadwal|add_jadwal_ajax|update_jadwal_ajax|delete_jadwal_ajax|export_jadwal_.*|cetak_jadwal_.*)\.php|tata_usaha/(jadwal_reguler|jadwal_seragam|jadwal_seragam_siswa|jadwal_imam|jadwal_ramadhan|add_jadwal_ajax|update_jadwal_ajax|delete_jadwal_ajax|update_day_guru_ajax)\.php|kepala/(jadwal_reguler|jadwal_ramadhan)\.php|wali/(jadwal_reguler|jadwal_ramadhan|jadwal_piket_kelas)\.php|siswa/jadwal_pelajaran\.php|config/export_jadwal_(excel|pdf)\.php)$#'],

            // Kehadiran.
            ['attendance.prayer', '#^((admin|guru|wali)/(sholat_berjamaah|sholat_dhuha|rekap_sholat|rekap_sholat_dhuha|cetak_rekap_sholat)\.php|siswa/rekap_sholat(_dhuha)?\.php)$#'],
            ['attendance.teachers', '#^(admin/(absensi_guru|rekap_absensi_guru|cetak_rekap_absensi_guru)|kepala/rekap_absensi_guru)\.php$#'],
            ['attendance.students', '#^(admin/(absensi_harian|rekap_absensi|cetak_rekap_absensi)|guru/(absensi_kelas|rekap_absensi)|wali/(absensi_kelas|rekap_absensi)|kepala/rekap_absensi|siswa/rekap_absensi)\.php$#'],

            // Supervisi menangkap sisa halaman kepala madrasah.
            ['supervision.management', '#^(admin/master_supervisi\.php|kepala/.*\.php|config/supervisi(_ajax)?\.php)$#'],

            // Siswa dan wali yang tidak punya fitur tersendiri.
            ['core.students', '#^(?:(?:admin/(data_siswa|siswa_baru|data_alumni|get_students|import_handler|manual_filter|kenaikan_kelas|data_prestasi_siswa|cetak_qr_siswa|scan_qr|process_scan|download_template|export_siswa_baru_.*|export_prestasi_siswa_.*|export_siswa_baru_table_pdf)\.php|config/(deduplicate_siswa_nisn|export_grafik_alumni_pdf)\.php)$|wali/)#'],
            ['core.teachers', '#^(admin/(data_guru|reorder_kode_guru|data_jabatan|cetak_qr_guru|update_foto_guru|update_day_guru_ajax|get_guru_jam_mengajar)\.php|guru/profil\.php)$#'],
            ['core.classes', '#^admin/(data_kelas|struktur_kelas|kelompok_belajar)\.php$#'],
            ['core.dashboard', '#^(siswa/|(admin|guru|tata_usaha|bendahara|kepala|wali)/m_menu\.php$)#'],
        ];
    }
}
