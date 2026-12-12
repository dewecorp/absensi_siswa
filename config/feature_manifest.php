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
                'module' => 'Dashboard',
                'version' => '1.0.0',
            ],
            'core.students' => [
                'name' => 'Data Siswa',
                'description' => 'Data induk siswa, alumni, prestasi, kartu QR, dan kenaikan kelas.',
                'category' => 'Inti',
                'module' => 'Kesiswaan',
                'version' => '1.0.0',
            ],
            'core.teachers' => [
                'name' => 'Data Guru',
                'description' => 'Data guru, jabatan, kartu QR, dan penugasan.',
                'category' => 'Inti',
                'module' => 'Kepegawaian',
                'version' => '1.0.0',
            ],
            'core.classes' => [
                'name' => 'Data Kelas',
                'description' => 'Kelas, struktur kelas, dan kelompok belajar.',
                'category' => 'Inti',
                'module' => 'Akademik',
                'version' => '1.0.0',
            ],
            'core.users' => [
                'name' => 'Pengguna & Hak Akses',
                'description' => 'Akun pengguna dan pembatasan akses per level.',
                'category' => 'Inti',
                'module' => 'Pengaturan',
                'version' => '1.0.0',
            ],
            'core.institution_profile' => [
                'name' => 'Profil Madrasah',
                'description' => 'Identitas, logo, kepala madrasah, dan data resmi lembaga.',
                'category' => 'Inti',
                'module' => 'Pengaturan',
                'version' => '1.0.0',
            ],
            'academic.subjects' => [
                'name' => 'Mata Pelajaran',
                'description' => 'Master mata pelajaran dan pemetaannya.',
                'category' => 'Akademik',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
            ],
            'academic.curriculum' => [
                'name' => 'Kurikulum',
                'description' => 'Pengaturan kurikulum, capaian, dan struktur pembelajaran.',
                'category' => 'Akademik',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
            ],
            'academic.grades' => [
                'name' => 'Nilai Akademik',
                'description' => 'Input dan rekap nilai harian, UTS, UAS, PAT, dan kokurikuler.',
                'category' => 'Akademik',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.exams' => [
                'name' => 'Ujian & Peserta Ujian',
                'description' => 'Data peserta, nilai ujian, dan tingkat ujian.',
                'category' => 'Akademik',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.reports' => [
                'name' => 'Rekap & Legger Nilai',
                'description' => 'Rekapitulasi nilai lintas kelas dan semester.',
                'category' => 'Akademik',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.lesson_plans' => [
                'name' => 'Perangkat Pembelajaran',
                'description' => 'Bahan ajar, buku ajar, program pengayaan, dan remidi.',
                'category' => 'Akademik',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.question_bank' => [
                'name' => 'Bank Soal',
                'description' => 'Bank soal, pembuatan soal, dan penugasan siswa.',
                'category' => 'Akademik',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.online_exam' => [
                'name' => 'Ujian Online & Koreksi',
                'description' => 'Pelaksanaan ujian daring, koreksi otomatis, dan analisis soal.',
                'category' => 'Akademik',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'attendance.students' => [
                'name' => 'Absensi Siswa',
                'description' => 'Absensi harian dan rekap kehadiran siswa.',
                'category' => 'Kehadiran',
                'module' => 'Absensi',
                'version' => '1.0.0',
            ],
            'attendance.teachers' => [
                'name' => 'Absensi Guru',
                'description' => 'Absensi dan rekap kehadiran guru.',
                'category' => 'Kehadiran',
                'module' => 'Absensi',
                'version' => '1.0.0',
            ],
            'attendance.prayer' => [
                'name' => 'Absensi Sholat',
                'description' => 'Kehadiran sholat berjamaah dan dhuha.',
                'category' => 'Kehadiran',
                'module' => 'Absensi',
                'version' => '1.0.0',
            ],
            'attendance.extracurricular' => [
                'name' => 'Kehadiran Ekstrakurikuler',
                'description' => 'Absensi dan rekap kehadiran kegiatan ekstrakurikuler.',
                'category' => 'Kehadiran',
                'module' => 'Ekstrakurikuler',
                'version' => '1.0.0',
            ],
            'schedule.regular' => [
                'name' => 'Jadwal Reguler',
                'description' => 'Jadwal pelajaran, piket, imam, dan pembina upacara.',
                'category' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.lessons' => [
                'name' => 'Jadwal Les & Jurnal Mengajar',
                'description' => 'Jadwal les, jurnal mengajar, dan absensi les.',
                'category' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'extracurricular.management' => [
                'name' => 'Manajemen Ekstrakurikuler',
                'description' => 'Data ekstrakurikuler, pembina, anggota, dan anggaran kegiatan.',
                'category' => 'Ekstrakurikuler',
                'module' => 'Ekstrakurikuler',
                'version' => '1.0.0',
            ],
            'extracurricular.pramuka' => [
                'name' => 'Kepramukaan',
                'description' => 'Tingkat barung, pembina, latihan, dan syarat kecakapan umum.',
                'category' => 'Ekstrakurikuler',
                'module' => 'Pramuka',
                'version' => '1.0.0',
            ],
            'finance.budget' => [
                'name' => 'RAB & Anggaran',
                'description' => 'Rencana anggaran madrasah, ujian, ekstrakurikuler, dan kategori anggaran.',
                'category' => 'Keuangan',
                'module' => 'Anggaran',
                'version' => '1.0.0',
            ],
            'finance.payments' => [
                'name' => 'Pembayaran Siswa',
                'description' => 'Tagihan, pembayaran, dan rekonsiliasi keuangan siswa.',
                'category' => 'Keuangan',
                'module' => 'Pembayaran',
                'version' => '1.0.0',
            ],
            'finance.payroll' => [
                'name' => 'Gaji Guru',
                'description' => 'Komponen gaji, potongan, dan legger penggajian.',
                'category' => 'Keuangan',
                'module' => 'Penggajian',
                'version' => '1.0.0',
            ],
            'inventory.management' => [
                'name' => 'Inventaris',
                'description' => 'Data inventaris, kategori, dan mutasi aset madrasah.',
                'category' => 'Sarana',
                'module' => 'Inventaris',
                'version' => '1.0.0',
            ],
            'letters.incoming' => [
                'name' => 'Surat Masuk',
                'description' => 'Registrasi dan tindak lanjut surat masuk.',
                'category' => 'Persuratan',
                'module' => 'Surat',
                'version' => '1.0.0',
            ],
            'letters.outgoing' => [
                'name' => 'Surat Keluar',
                'description' => 'Pembuatan dan registrasi surat keluar.',
                'category' => 'Persuratan',
                'module' => 'Surat',
                'version' => '1.0.0',
            ],
            'letters.certificates' => [
                'name' => 'Surat Keterangan & Kelulusan',
                'description' => 'Surat keterangan siswa, keputusan, dan kelulusan.',
                'category' => 'Persuratan',
                'module' => 'Surat',
                'version' => '1.0.0',
            ],
            'calendar.education' => [
                'name' => 'Kalender Pendidikan',
                'description' => 'Kalender akademik, hari efektif, dan agenda madrasah.',
                'category' => 'Akademik',
                'module' => 'Kalender',
                'version' => '1.0.0',
            ],
            'management.work_program' => [
                'name' => 'Program Kerja, RKJM & RKT',
                'description' => 'Komponen program kerja, program kerja tahunan, RKJM, RKT, laporan, cetak, dan ekspor.',
                'category' => 'Manajemen',
                'module' => 'Perencanaan',
                'version' => '1.0.0',
            ],
            'management.committee' => [
                'name' => 'Komite Madrasah',
                'description' => 'Susunan, cetak, dan ekspor data komite madrasah.',
                'category' => 'Manajemen',
                'module' => 'Kelembagaan',
                'version' => '1.0.0',
            ],
            'supervision.management' => [
                'name' => 'Supervisi',
                'description' => 'Program, jadwal, dan hasil supervisi pembelajaran.',
                'category' => 'Mutu',
                'module' => 'Supervisi',
                'version' => '1.0.0',
            ],
            'communication.forum' => [
                'name' => 'Diskusi & Komunikasi',
                'description' => 'Forum guru, diskusi kelas, dan komunikasi internal.',
                'category' => 'Kolaborasi',
                'module' => 'Komunikasi',
                'version' => '1.0.0',
            ],
            'integration.api' => [
                'name' => 'Integrasi API',
                'description' => 'Pengaturan endpoint keluar/masuk dan kunci API.',
                'category' => 'Teknologi',
                'module' => 'Integrasi',
                'version' => '1.0.0',
            ],
            'system.backup' => [
                'name' => 'Backup & Restore',
                'description' => 'Pencadangan dan pemulihan basis data aplikasi.',
                'category' => 'Teknologi',
                'module' => 'Sistem',
                'version' => '1.0.0',
            ],
            'system.activity_log' => [
                'name' => 'Log Aktivitas',
                'description' => 'Jejak aktivitas pengguna dan peristiwa sistem.',
                'category' => 'Teknologi',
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
            ['integration.api', '#^admin/pengaturan_endpoint\.php$#'],
            ['system.backup', '#^admin/backup_restore\.php$#'],
            ['system.activity_log', '#^admin/activity_log\.php$#'],
            ['core.users', '#^admin/pengguna\.php$#'],
            ['core.institution_profile', '#^admin/(profil_madrasah|setup_ttd_digital)\.php$#'],
            ['core.dashboard', '#^(admin/(simple_)?dashboard|guru/dashboard|tata_usaha/dashboard|dashboard)\.php$#'],
            ['core.students', '#^api/v1/students\.php$#'],
            ['core.classes', '#^api/v1/classes\.php$#'],
            ['core.teachers', '#^api/v1/teachers\.php$#'],
            ['core.teachers', '#^ajax/update_foto_guru\.php$#'],
            ['extracurricular.management', '#^api/v1/extracurriculars\.php$#'],
            ['extracurricular.pramuka', '#^admin/(data_tingkat_barung|data_pembina_pramuka|data_barung|absensi_latihan_pramuka|rekap_absensi_latihan_pramuka|syarat_kecakapan_umum|cetak_data_barung|cetak_data_pembina_pramuka|cetak_rekap_absensi_latihan_pramuka)\.php$#'],
            ['attendance.extracurricular', '#^admin/(kehadiran_ekstra|rekap_kehadiran_ekstra|cetak_rekap_kehadiran_ekstra)\.php$#'],
            ['finance.budget', '#^admin/(rab_madrasah|rab_ujian|kategori_anggaran|cetak_rab_madrasah|cetak_rab_ujian|export_excel_rab_(madrasah|ujian)|export_.*rab.*)\.php$#'],
            ['finance.payroll', '#^(?:bendahara/|guru/data_gaji\.php$)#'],
            ['finance.payments', '#^pembayaran/#'],
            ['inventory.management', '#^admin/(data_inventaris|kategori_inventaris)\.php$#'],
            ['letters.incoming', '#^admin/surat_masuk\.php$#'],
            ['letters.outgoing', '#^admin/surat_keluar\.php$#'],
            ['letters.certificates', '#^admin/(surat_keterangan|surat_keputusan|print_surat_keterangan|view_surat|pengaturan_cetak_suket|export_surat_keterangan_pdf|cetak_surat_kelulusan)\.php$#'],
            ['calendar.education', '#^admin/(kalender_pendidikan|setup_kalender|export_kalender|ajax_kalender)\.php$#'],
            ['management.work_program', '#^(kepala/(program_kerja|komponen_program_kerja|laporan_program_kerja|cetak_program_kerja|cetak_komponen_program_kerja|export_program_kerja_excel|export_komponen_program_kerja_excel|rkjm|rkjm_ajax|rkjm_template|cetak_rkjm|rkt|rkt_ajax|rkt_template|cetak_rkt)|admin/(program_kerja|cetak_program_kerja|cetak_progja|export_program_kerja_excel|export_progja_excel))\.php$#'],
            ['management.committee', '#^admin/(komite_madrasah|cetak_komite_madrasah|export_komite_excel)\.php$#'],
            ['supervision.management', '#^(admin/master_supervisi|kepala/)#'],
            ['communication.forum', '#^guru/(forum|diskusi|komunikasi_kelas)\.php$#',],
            ['academic.online_exam', '#^guru/(koreksi_soal|ajax_koreksi_soal|detail_koreksi|cetak_analisis_soal|scan_koreksi|export_analisis_soal_.*)\.php$#'],
            ['academic.question_bank', '#^guru/(bank_soal|generate_soal|preview_bank_soal|download_bank_soal|buat_soal_tugas|detail_tugas|preview_tugas|export_pengumpulan_tugas_.*|ajax_generate_soal|download_template_soal|tugas)\.php$#'],
            ['academic.lesson_plans', '#^(guru/(perangkat_pembelajaran|generate_perangkat|preview_perangkat|download_perangkat|ajax_generate_perangkat|bahan_ajar|buku_ajar|catatan_perkembangan|data_perkembangan|preview_bahan|program_pengayaan|program_remidi|kelompok_belajar|export_perangkat_.*|export_buku_ajar_.*|export_catatan_.*|export_program_.*|export_kelompok_.*|cetak_buku_ajar|cetak_kelompok_belajar)|(admin|tata_usaha)/(program_pengayaan|program_remidi))\.php$#'],
            ['academic.curriculum', '#^(admin/(pengaturan_kurikulum|ajax_ekstrak_kurikulum)|guru/ajax_generate_perangkat)\.php$#'],
            ['academic.reports', '#^(admin|guru)/rekap_nilai\.php$#'],
            ['academic.exams', '#^(admin/(data_peserta_ujian|data_nilai_ujian|cetak_rab_ujian)|guru/cetak_ljk)\.php$#'],
            ['academic.subjects', '#^admin/mata_pelajaran\.php$#'],
            ['academic.grades', '#^(admin/(nilai_harian|nilai_uts|nilai_uas|nilai_pat|nilai_pra_ujian|nilai_ujian|nilai_kokurikuler|rekap_nilai)|guru/(nilai_harian|nilai_uts|nilai_uas|nilai_pat|nilai_pra_ujian|nilai_ujian|nilai_kokurikuler|rekap_nilai|ajax_nilai_.*|setup_nilai_semester|add_nilai_jadi_column|export_nilai_.*|export_rekap_nilai_.*))\.php$#'],
            ['schedule.lessons', '#^ajax/check_jam_terisi\.php$#'],
            ['schedule.lessons', '#^(admin/(jadwal_les|jurnal_les|jurnal_mengajar|setup_jurnal_les|absensi_les_siswa|absensi_les_guru|rekap_absensi_les_siswa|rekap_absensi_les_guru|cetak_jadwal_les.*|cetak_rekap_les.*)|guru/(jadwal_les|jurnal_les|jurnal_mengajar|jadwal_ramadhan|jadwal_reguler)|tata_usaha/jadwal_les)\.php$#'],
            ['schedule.regular', '#^(admin/(jadwal_reguler|jadwal_seragam|jadwal_seragam_siswa|jadwal_imam|jadwal_piket|jadwal_pembina_upacara|jadwal_ramadhan|alter_schedule_schema|jam_mengajar|process_jadwal|add_jadwal_ajax|update_jadwal_ajax|delete_jadwal_ajax|export_jadwal_.*|cetak_jadwal_.*)|tata_usaha/(jadwal_reguler|jadwal_seragam|jadwal_seragam_siswa|jadwal_imam|jadwal_ramadhan|add_jadwal_ajax|update_jadwal_ajax|delete_jadwal_ajax|update_day_guru_ajax))\.php$#'],
            ['attendance.prayer', '#^(admin|guru)/(sholat_berjamaah|sholat_dhuha|rekap_sholat|rekap_sholat_dhuha|cetak_rekap_sholat)\.php$#'],
            ['attendance.teachers', '#^admin/(absensi_guru|rekap_absensi_guru|cetak_rekap_absensi_guru)\.php$#'],
            ['attendance.students', '#^(admin/(absensi_harian|rekap_absensi|cetak_rekap_absensi)|guru/(absensi_kelas|rekap_absensi))\.php$#'],
            ['extracurricular.management', '#^admin/(data_ekstrakurikuler|data_pembina_ekstrakurikuler|data_anggota_ekskul|data_anggota_ekskul_legacy_redirect|data_anggota_rebana|data_anggota_pencak_silat|rab_ekstrakurikuler|export_excel_rab_ekstra|cetak_rab_ekstra)\.php$#'],
            ['core.students', '#^(admin/(data_siswa|siswa_baru|data_alumni|get_students|import_handler|manual_filter|kenaikan_kelas|data_prestasi_siswa|cetak_qr_siswa|scan_qr|process_scan|download_template|export_siswa_baru_.*|export_prestasi_siswa_.*|export_siswa_baru_table_pdf)|wali/)#'],
            ['core.teachers', '#^admin/(data_guru|reorder_kode_guru|data_jabatan|cetak_qr_guru|update_foto_guru|update_day_guru_ajax|get_guru_jam_mengajar)\.php$#'],
            ['core.classes', '#^admin/(data_kelas|struktur_kelas|kelompok_belajar)\.php$#'],
            ['core.dashboard', '#^siswa/#'],
        ];
    }
}
