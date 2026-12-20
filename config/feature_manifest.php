<?php
/**
 * SIMAD feature manifest.
 *
 * The feature CODE is permanent. Menus, page titles and URLs may change
 * without changing the code, so entitlements keep working across releases.
 * Never delete a code here when a feature is renamed; update the label only.
 *
 * Categories follow the sidebar parent menu so a feature never lands in
 * another menu's category. New features must be added here (or via
 * simad_feature_register()) before they can be sold or assigned to a package
 * in Superadmin.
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
                'category' => 'Dashboard',
                'group' => 'Dashboard',
                'module' => 'Dashboard',
                'version' => '1.0.0',
            ],
            'core.students' => [
                'name' => 'Data Siswa',
                'description' => 'Data induk siswa, alumni, prestasi, kartu QR, dan kenaikan kelas.',
                'category' => 'Master Data',
                'group' => 'Master Data',
                'module' => 'Kesiswaan',
                'version' => '1.0.0',
            ],
            'core.teachers' => [
                'name' => 'Data Guru',
                'description' => 'Data guru, jabatan, kartu QR, dan penugasan.',
                'category' => 'Master Data',
                'group' => 'Master Data',
                'module' => 'Kepegawaian',
                'version' => '1.0.0',
            ],
            'core.classes' => [
                'name' => 'Data Kelas',
                'description' => 'Data kelas dan pemetaan kelas siswa.',
                'category' => 'Master Data',
                'group' => 'Master Data',
                'module' => 'Kesiswaan',
                'version' => '1.0.0',
            ],
            'core.users' => [
                'name' => 'Pengguna & Hak Akses',
                'description' => 'Akun pengguna dan pembatasan akses per level.',
                'category' => 'Pengguna',
                'group' => 'Pengguna',
                'module' => 'Pengguna',
                'version' => '1.0.0',
            ],
            'core.institution_profile' => [
                'name' => 'Profil Madrasah',
                'description' => 'Identitas, logo, kepala madrasah, waktu presensi, dan tanda tangan digital.',
                'category' => 'Pengaturan',
                'group' => 'Pengaturan',
                'module' => 'Pengaturan',
                'version' => '1.0.0',
            ],
            'core.profile' => [
                'name' => 'Profil Pengguna',
                'description' => 'Profil akun guru, wali, siswa, dan unggah foto profil.',
                'category' => 'Profil',
                'group' => 'Profil',
                'module' => 'Akun',
                'version' => '1.0.0',
            ],
            'settings.theme' => [
                'name' => 'Tema Warna Tampilan',
                'description' => 'Pilihan tema warna solid dan gradasi untuk antarmuka SIMAD.',
                'category' => 'Pengaturan',
                'group' => 'Pengaturan',
                'module' => 'Tampilan',
                'version' => '1.0.0',
            ],
            'academic.subjects' => [
                'name' => 'Mata Pelajaran',
                'description' => 'Master mata pelajaran dan pemetaannya.',
                'category' => 'Master Data',
                'group' => 'Master Data',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
            ],
            'academic.curriculum' => [
                'name' => 'Kurikulum',
                'description' => 'Generator perangkat pembelajaran dan bank soal berbasis kurikulum.',
                'category' => 'Pembelajaran',
                'group' => 'Pembelajaran',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
            ],
            'academic.curriculum_reference' => [
                'name' => 'Referensi Kurikulum',
                'description' => 'Unggah dan kelola dokumen referensi kurikulum untuk perangkat pembelajaran. Khusus proyek utama dan paket internal.',
                'category' => 'Referensi Kurikulum',
                'group' => 'Referensi Kurikulum',
                'module' => 'Kurikulum',
                'version' => '1.0.0',
                'internal_only' => true,
            ],
            'academic.grades' => [
                'name' => 'Nilai Akademik',
                'description' => 'Input dan rekap nilai harian, UTS, UAS, PAT, dan kokurikuler.',
                'category' => 'Nilai Siswa',
                'group' => 'Nilai Siswa',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.exams' => [
                'name' => 'Ujian & Peserta Ujian',
                'description' => 'Data peserta, nilai ujian, dan cetak LJK.',
                'category' => 'Master Data',
                'group' => 'Master Data',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.reports' => [
                'name' => 'Rekap & Legger Nilai',
                'description' => 'Rekapitulasi nilai lintas kelas dan semester.',
                'category' => 'Nilai Siswa',
                'group' => 'Nilai Siswa',
                'module' => 'Penilaian',
                'version' => '1.0.0',
            ],
            'academic.lesson_plans' => [
                'name' => 'Perangkat Pembelajaran',
                'description' => 'Perangkat pembelajaran, bahan ajar, buku ajar, dan catatan perkembangan.',
                'category' => 'Pembelajaran',
                'group' => 'Pembelajaran',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.remedial' => [
                'name' => 'Program Remidi & Pengayaan',
                'description' => 'Program remidi dan pengayaan siswa beserta cetak dan ekspornya.',
                'category' => 'Remidial',
                'group' => 'Remidial',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.question_bank' => [
                'name' => 'Bank Soal',
                'description' => 'Bank soal, pembuatan soal, dan penugasan siswa.',
                'category' => 'Pembelajaran',
                'group' => 'Pembelajaran',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.online_exam' => [
                'name' => 'Ujian Online & Koreksi',
                'description' => 'Pelaksanaan ujian daring, koreksi otomatis, dan analisis soal.',
                'category' => 'Pembelajaran',
                'group' => 'Pembelajaran',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'academic.journal' => [
                'name' => 'Jurnal Mengajar & Les',
                'description' => 'Jurnal mengajar, jurnal les, dan ekspornya.',
                'category' => 'Pembelajaran',
                'group' => 'Pembelajaran',
                'module' => 'Pembelajaran',
                'version' => '1.0.0',
            ],
            'attendance.students' => [
                'name' => 'Absensi Siswa',
                'description' => 'Absensi harian, scan QR, dan rekap kehadiran siswa.',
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
                'category' => 'Ekstrakurikuler',
                'group' => 'Ekstrakurikuler',
                'module' => 'Kehadiran',
                'version' => '1.0.0',
            ],
            'attendance.lessons' => [
                'name' => 'Kehadiran Les',
                'description' => 'Kehadiran les siswa, les guru, rekap, cetak, dan ekspor.',
                'category' => 'Kehadiran',
                'group' => 'Kehadiran',
                'module' => 'Kehadiran Les',
                'version' => '1.0.0',
            ],
            'schedule.regular' => [
                'name' => 'Jadwal Reguler',
                'description' => 'Jadwal pelajaran reguler, jadwal pelajaran siswa, dan pengelolaan slot jadwal.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.ramadhan' => [
                'name' => 'Jadwal Ramadhan',
                'description' => 'Jadwal pelajaran khusus bulan Ramadhan untuk semua peran.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.imam_dhuha' => [
                'name' => 'Jadwal Imam Dhuha',
                'description' => 'Penugasan imam sholat dhuha.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.teacher_uniform' => [
                'name' => 'Jadwal Seragam Guru',
                'description' => 'Jadwal penggunaan seragam guru.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.student_uniform' => [
                'name' => 'Jadwal Seragam Siswa',
                'description' => 'Jadwal penggunaan seragam siswa.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.teacher_picket' => [
                'name' => 'Jadwal Guru Piket',
                'description' => 'Jadwal guru piket harian beserta cetak dan ekspornya.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.ceremony_officer' => [
                'name' => 'Jadwal Pembina Upacara',
                'description' => 'Jadwal petugas pembina upacara beserta cetak dan ekspornya.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.lessons' => [
                'name' => 'Jadwal Les',
                'description' => 'Jadwal les untuk semua peran beserta cetak dan ekspornya.',
                'category' => 'Jadwal',
                'group' => 'Jadwal',
                'module' => 'Penjadwalan',
                'version' => '1.0.0',
            ],
            'schedule.teaching_hours' => [
                'name' => 'Jam Mengajar',
                'description' => 'Pengaturan jam mengajar dan slot waktu pelajaran.',
                'category' => 'Master Data',
                'group' => 'Master Data',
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
                'category' => 'Pramuka',
                'group' => 'Pramuka',
                'module' => 'Pramuka',
                'version' => '1.0.0',
            ],
            'classroom.management' => [
                'name' => 'Pengelolaan Kelas & BK',
                'description' => 'Struktur kelas, kelompok belajar, agenda kelas, konseling, pelanggaran, pembinaan, projek kokurikuler, dan komunikasi orang tua.',
                'category' => 'Pengelolaan Kelas',
                'group' => 'Pengelolaan Kelas',
                'module' => 'Pengelolaan Kelas',
                'version' => '1.0.0',
            ],
            'finance.budget' => [
                'name' => 'RAB & Anggaran',
                'description' => 'Rencana anggaran madrasah, ujian, dan kategori anggaran.',
                'category' => 'Keuangan',
                'group' => 'Keuangan',
                'module' => 'Anggaran',
                'version' => '1.0.0',
            ],
            'finance.extracurricular_budget' => [
                'name' => 'RAB Ekstrakurikuler',
                'description' => 'Rencana anggaran ekstrakurikuler, sumber dana, pengeluaran, cetak, dan ekspor.',
                'category' => 'Keuangan',
                'group' => 'Keuangan',
                'module' => 'Anggaran',
                'version' => '1.0.0',
            ],
            'finance.payments' => [
                'name' => 'Pembayaran Siswa',
                'description' => 'Tagihan, pembayaran, dan rekonsiliasi keuangan siswa.',
                'category' => 'Pembayaran Siswa',
                'group' => 'Pembayaran Siswa',
                'module' => 'Pembayaran',
                'version' => '1.0.0',
            ],
            'finance.payroll' => [
                'name' => 'Gaji Guru',
                'description' => 'Komponen gaji, potongan, dan legger penggajian.',
                'category' => 'Gaji Guru',
                'group' => 'Gaji Guru',
                'module' => 'Penggajian',
                'version' => '1.0.0',
            ],
            'finance.savings' => [
                'name' => 'Tabungan Siswa',
                'description' => 'Setoran, penarikan, kas, kartu, dan laporan tabungan siswa.',
                'category' => 'Tabungan',
                'group' => 'Tabungan',
                'module' => 'Tabungan',
                'version' => '1.0.0',
            ],
            'finance.honor' => [
                'name' => 'Honor & Insentif',
                'description' => 'Data honor, insentif, pembina, dan ekstrakurikuler untuk pembayaran honor.',
                'category' => 'Honor & Insentif',
                'group' => 'Honor & Insentif',
                'module' => 'Honor',
                'version' => '1.0.0',
            ],
            'inventory.management' => [
                'name' => 'Inventaris',
                'description' => 'Data inventaris, kategori, dan mutasi aset madrasah.',
                'category' => 'Inventaris',
                'group' => 'Inventaris',
                'module' => 'Inventaris',
                'version' => '1.0.0',
            ],
            'letters.incoming' => [
                'name' => 'Surat Masuk',
                'description' => 'Registrasi dan tindak lanjut surat masuk.',
                'category' => 'Surat-Surat',
                'group' => 'Surat-Surat',
                'module' => 'Persuratan',
                'version' => '1.0.0',
            ],
            'letters.outgoing' => [
                'name' => 'Surat Keluar',
                'description' => 'Pembuatan dan registrasi surat keluar.',
                'category' => 'Surat-Surat',
                'group' => 'Surat-Surat',
                'module' => 'Persuratan',
                'version' => '1.0.0',
            ],
            'letters.certificates' => [
                'name' => 'Surat Keterangan',
                'description' => 'Surat keterangan siswa dan pengaturan cetak suket.',
                'category' => 'Pramuka',
                'group' => 'Pramuka',
                'module' => 'Persuratan',
                'version' => '1.0.0',
            ],
            'letters.decree' => [
                'name' => 'Surat Keputusan',
                'description' => 'Daftar, pratinjau, dan pengelolaan surat keputusan.',
                'category' => 'Surat-Surat',
                'group' => 'Surat-Surat',
                'module' => 'Persuratan',
                'version' => '1.0.0',
            ],
            'letters.graduation' => [
                'name' => 'Surat Kelulusan',
                'description' => 'Informasi kelulusan siswa dan cetak surat kelulusan.',
                'category' => 'Surat-Surat',
                'group' => 'Surat-Surat',
                'module' => 'Persuratan',
                'version' => '1.0.0',
            ],
            'calendar.education' => [
                'name' => 'Kalender Pendidikan',
                'description' => 'Kalender akademik, hari efektif, dan agenda madrasah.',
                'category' => 'Master Data',
                'group' => 'Master Data',
                'module' => 'Kalender',
                'version' => '1.0.0',
            ],
            'management.work_program' => [
                'name' => 'Program Kerja, RKJM & RKT',
                'description' => 'Komponen program kerja, program kerja tahunan, RKJM, RKT, laporan, cetak, dan ekspor.',
                'category' => 'Program Kerja',
                'group' => 'Program Kerja',
                'module' => 'Perencanaan',
                'version' => '1.0.0',
            ],
            'management.committee' => [
                'name' => 'Komite Madrasah',
                'description' => 'Susunan, cetak, dan ekspor data komite madrasah.',
                'category' => 'Master Data',
                'group' => 'Master Data',
                'module' => 'Kelembagaan',
                'version' => '1.0.0',
            ],
            'management.agenda' => [
                'name' => 'Agenda & Rapat',
                'description' => 'Data agenda, agenda kepala madrasah, jenis rapat, rapat, cetak, dan ekspornya.',
                'category' => 'Agenda',
                'group' => 'Agenda',
                'module' => 'Agenda',
                'version' => '1.0.0',
            ],
            'supervision.management' => [
                'name' => 'Supervisi',
                'description' => 'Program, jadwal, dan hasil supervisi pembelajaran.',
                'category' => 'Supervisi',
                'group' => 'Supervisi',
                'module' => 'Supervisi',
                'version' => '1.0.0',
            ],
            'communication.forum' => [
                'name' => 'Forum Guru',
                'description' => 'Forum diskusi internal guru madrasah.',
                'category' => 'Forum Guru',
                'group' => 'Forum Guru',
                'module' => 'Komunikasi',
                'version' => '1.0.0',
            ],
            'communication.classroom' => [
                'name' => 'Komunikasi & Diskusi Kelas',
                'description' => 'Komunikasi kelas untuk guru dan wali serta diskusi kelas guru.',
                'category' => 'Pembelajaran',
                'group' => 'Pembelajaran',
                'module' => 'Komunikasi',
                'version' => '1.0.0',
            ],
            'communication.student_discussion' => [
                'name' => 'Diskusi Kelas Siswa',
                'description' => 'Ruang diskusi kelas untuk siswa.',
                'category' => 'Diskusi Kelas',
                'group' => 'Diskusi Kelas',
                'module' => 'Komunikasi',
                'version' => '1.0.0',
            ],
            'integration.api' => [
                'name' => 'Integrasi API',
                'description' => 'Pengaturan endpoint keluar/masuk dan kunci API.',
                'category' => 'Integrasi API',
                'group' => 'Integrasi API',
                'module' => 'Integrasi',
                'version' => '1.0.0',
            ],
            'system.backup' => [
                'name' => 'Backup & Restore',
                'description' => 'Pencadangan dan pemulihan basis data aplikasi.',
                'category' => 'Backup & Restore',
                'group' => 'Backup & Restore',
                'module' => 'Sistem',
                'version' => '1.0.0',
            ],
            'system.activity_log' => [
                'name' => 'Log Aktivitas',
                'description' => 'Jejak aktivitas pengguna dan peristiwa sistem.',
                'category' => 'Pengaturan',
                'group' => 'Pengaturan',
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
            ['core.profile', '#^(?:(?:guru|siswa|wali)/profil\.php|siswa/upload_foto\.php)$#'],

            // Dashboard semua peran.
            ['core.dashboard', '#^(?:admin/(?:simple_)?dashboard|guru/dashboard|tata_usaha/dashboard|bendahara/(?:dashboard|_summary)|kepala/dashboard|wali/dashboard|siswa/dashboard|dashboard|admin/mark_notification_read|siswa/mark_message_read)\.php$#'],
            ['core.dashboard', '#^(?:admin|guru|tata_usaha|bendahara|kepala|wali|siswa)/m_menu\.php$#'],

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
            ['finance.savings', '#^(bendahara/tabungan_[a-z_]+\.php|bendahara/tabungan/.+|siswa/tabungan_siswa\.php)$#'],
            ['finance.honor', '#^(bendahara/(gaji_honor|gaji_legger_honor|gaji_insentif|gaji_ekstrakurikuler|gaji_pembina)\.php|bendahara/gaji/pages/(honor|legger_honor|insentif|pembina|ekstrakurikuler)/.+)$#'],
            ['finance.payments', '#^(pembayaran/|bendahara/(tagihan_siswa|ringkasan_spp|laporan_pembayaran|_pembayaran_summary)\.php$|siswa/(tagihan_siswa|laporan_pembayaran|biaya_ujian)\.php$|config/pembayaran_(db|local)\.php$)#'],
            ['finance.extracurricular_budget', '#^admin/(rab_ekstrakurikuler|cetak_rab_ekstra|export_excel_rab_ekstra)\.php$#'],
            ['finance.budget', '#^admin/(rab_madrasah|rab_ujian|kategori_anggaran|cetak_rab_madrasah|cetak_rab_ujian|export_excel_rab_(madrasah|ujian)|export_.*rab.*)\.php$#'],
            ['finance.payroll', '#^(bendahara/gaji_[a-z_]+\.php|bendahara/gaji/.+|guru/data_gaji\.php|config/gaji_sync\.php)$#'],
            ['extracurricular.management', '#^admin/(data_ekstrakurikuler|data_pembina_ekstrakurikuler|data_anggota_ekskul|data_anggota_ekskul_legacy_redirect|data_anggota_rebana|data_anggota_pencak_silat)\.php$#'],

            // Sarana, persuratan, dan kalender.
            ['inventory.management', '#^(admin/(data_inventaris|kategori_inventaris)\.php|config/export_inventaris_(excel|pdf)\.php)$#'],
            ['letters.incoming', '#^(admin/surat_masuk\.php|config/sims_surat_helper\.php)$#'],
            ['letters.outgoing', '#^admin/surat_keluar\.php$#'],
            ['letters.decree', '#^admin/surat_keputusan\.php$#'],
            ['letters.graduation', '#^(admin/cetak_surat_kelulusan\.php|siswa/(info_kelulusan|cetak_surat_kelulusan)\.php)$#'],
            ['letters.certificates', '#^admin/(surat_keterangan|print_surat_keterangan|view_surat|pengaturan_cetak_suket|export_surat_keterangan_pdf)\.php$#'],
            ['calendar.education', '#^admin/(kalender_pendidikan|setup_kalender|export_kalender|ajax_kalender)\.php$#'],

            // Manajemen madrasah.
            ['management.agenda', '#^(kepala/(data_agenda|agenda_kepala|jenis_rapat|rapat|cetak_agenda_kepala|cetak_detail_agenda_kepala|cetak_rapat|cetak_detail_rapat)\.php|config/agenda\.php)$#'],
            ['management.work_program', '#^(kepala/(program_kerja|komponen_program_kerja|laporan_program_kerja|cetak_program_kerja|cetak_komponen_program_kerja|cetak_progja|export_program_kerja_excel|export_komponen_program_kerja_excel|export_progja_excel|rkjm|rkjm_ajax|rkjm_template|cetak_rkjm|rkt|rkt_ajax|rkt_template|cetak_rkt)\.php|admin/(program_kerja|cetak_program_kerja|cetak_progja|export_program_kerja_excel|export_progja_excel)\.php|config/(program_kerja_master|rkjm_helper|rkjm_templates_default|rkt_helper|rkt_templates_default)\.php)$#'],
            ['management.committee', '#^admin/(komite_madrasah|cetak_komite_madrasah|export_komite_excel)\.php$#'],

            // Komunikasi dan pengelolaan kelas.
            ['communication.forum', '#^guru/forum\.php$#'],
            ['communication.classroom', '#^(guru/(komunikasi_kelas|diskusi)\.php|config/diskusi_helper\.php)$#'],
            ['communication.student_discussion', '#^siswa/diskusi\.php$#'],
            ['classroom.management', '#^(admin/(struktur_kelas|kelompok_belajar)\.php|guru/(kelompok_belajar|cetak_kelompok_belajar|export_kelompok_belajar_excel)\.php|wali/(agenda_kelas|data_konseling|data_pelanggaran|data_pembinaan|data_projek|data_tindak_lanjut|jadwal_piket_kelas|komunikasi_ortu|konseling_awal|pelanggaran_siswa|pembinaan_siswa|projek_kokurikuler|tindak_lanjut|export_(konseling|pelanggaran|pembinaan|piket|projek|tindak_lanjut)_(excel|pdf))\.php|config/kelompok_belajar_helper\.php)$#'],

            // Akademik.
            ['academic.online_exam', '#^(guru/(koreksi_soal|ajax_koreksi_soal|detail_koreksi|cetak_analisis_soal|scan_koreksi|export_analisis_soal_.*)\.php|wali/koreksi_soal\.php|siswa/kerjakan_kuis\.php|config/(koreksi_helper|koreksi_schema)\.php)$#'],
            ['academic.question_bank', '#^(guru/(bank_soal|generate_soal|preview_bank_soal|download_bank_soal|buat_soal_tugas|detail_tugas|preview_tugas|export_pengumpulan_tugas_.*|ajax_generate_soal|download_template_soal|tugas)\.php|siswa/tugas\.php)$#'],
            ['academic.lesson_plans', '#^(guru/(perangkat_pembelajaran|generate_perangkat|preview_perangkat|download_perangkat|bahan_ajar|buku_ajar|catatan_perkembangan|data_perkembangan|preview_bahan|export_perangkat_.*|export_buku_ajar_.*|export_catatan_.*|cetak_buku_ajar)\.php|siswa/bahan_ajar\.php|config/learning_schema\.php)$#'],
            ['academic.remedial', '#^((admin|tata_usaha|guru)/(program_pengayaan|program_remidi)\.php|guru/export_program_(pengayaan|remidi)_(excel|pdf)\.php|config/export_program_(pengayaan|remidi)_(excel|pdf)\.php)$#'],
            ['academic.curriculum_reference', '#^admin/(pengaturan_kurikulum|ajax_ekstrak_kurikulum)\.php$#'],
            ['academic.curriculum', '#^(guru/ajax_generate_perangkat\.php|config/kurikulum_helper\.php)$#'],
            ['academic.reports', '#^(admin|guru)/rekap_nilai\.php$#'],
            ['academic.exams', '#^(admin/(data_peserta_ujian|data_nilai_ujian)\.php|guru/cetak_ljk\.php)$#'],
            ['academic.subjects', '#^admin/mata_pelajaran\.php$#'],
            ['academic.grades', '#^((admin|guru|wali)/(nilai_harian|nilai_uts|nilai_uas|nilai_pat|nilai_pra_ujian|nilai_ujian|nilai_kokurikuler|rekap_nilai)\.php|guru/(ajax_nilai_.*|setup_nilai_semester|add_nilai_jadi_column|export_nilai_.*|export_rekap_nilai_.*)\.php|siswa/(nilai_pra_ujian|nilai_ujian|rekap_nilai)\.php)$#'],

            // Jurnal dan jadwal.
            ['academic.journal', '#^(admin/(jurnal_les|jurnal_mengajar|setup_jurnal_les)\.php|guru/(jurnal_les|jurnal_mengajar)\.php|kepala/jurnal_mengajar\.php|config/export_jurnal_(excel|pdf)\.php|config/export_jurnal_les_(excel|pdf)\.php)$#'],
            ['schedule.teaching_hours', '#^admin/jam_mengajar\.php$#'],
            ['schedule.lessons', '#^(ajax/check_jam_terisi\.php|admin/(jadwal_les|cetak_jadwal_les.*)\.php|guru/jadwal_les\.php|tata_usaha/jadwal_les\.php|kepala/jadwal_les\.php|wali/jadwal_les\.php|siswa/jadwal_les\.php|config/export_jadwal_les_(excel|pdf)\.php)$#'],
            ['schedule.ramadhan', '#^(admin|tata_usaha|kepala|guru|wali)/jadwal_ramadhan\.php$#'],
            ['schedule.imam_dhuha', '#^(admin|tata_usaha)/jadwal_imam\.php$#'],
            ['schedule.teacher_uniform', '#^(admin|tata_usaha)/jadwal_seragam\.php$#'],
            ['schedule.student_uniform', '#^(admin|tata_usaha)/jadwal_seragam_siswa\.php$#'],
            ['schedule.teacher_picket', '#^admin/(jadwal_piket|export_jadwal_piket_(excel|pdf))\.php$#'],
            ['schedule.ceremony_officer', '#^admin/(jadwal_pembina_upacara|cetak_jadwal_pembina_upacara|export_jadwal_pembina_upacara_excel)\.php$#'],
            ['schedule.regular', '#^(admin/(jadwal_reguler|alter_schedule_schema|process_jadwal|add_jadwal_ajax|update_jadwal_ajax|delete_jadwal_ajax)\.php|tata_usaha/(jadwal_reguler|add_jadwal_ajax|update_jadwal_ajax|delete_jadwal_ajax|update_day_guru_ajax)\.php|kepala/jadwal_reguler\.php|guru/jadwal_reguler\.php|wali/jadwal_reguler\.php|siswa/jadwal_pelajaran\.php|config/export_jadwal_(excel|pdf)\.php)$#'],

            // Kehadiran.
            ['attendance.lessons', '#^(admin/(absensi_les_siswa|absensi_les_guru|rekap_absensi_les_siswa|rekap_absensi_les_guru|cetak_rekap_les.*)\.php|siswa/(cetak_rekap_les|rekap_absensi_les)\.php|config/export_rekap_les_(excel|pdf)\.php|config/export_rekap_les_guru_(excel|pdf)\.php)$#'],
            ['attendance.prayer', '#^((admin|guru|wali|kepala)/(sholat_berjamaah|sholat_dhuha|rekap_sholat|rekap_sholat_dhuha|cetak_rekap_sholat)\.php|siswa/rekap_sholat(_dhuha)?\.php)$#'],
            ['attendance.teachers', '#^(admin/(absensi_guru|rekap_absensi_guru|cetak_rekap_absensi_guru)|kepala/rekap_absensi_guru)\.php$#'],
            ['attendance.students', '#^(admin/(absensi_harian|rekap_absensi|cetak_rekap_absensi|scan_qr|process_scan)|guru/(absensi_kelas|rekap_absensi)|wali/(absensi_kelas|rekap_absensi)|kepala/rekap_absensi|siswa/rekap_absensi)\.php$#'],

            // Supervisi menangkap sisa halaman kepala madrasah.
            ['supervision.management', '#^(admin/master_supervisi\.php|kepala/.*\.php|config/supervisi(_ajax)?\.php)$#'],

            // Siswa, wali, dan guru yang tidak punya fitur tersendiri.
            ['core.students', '#^(admin/(data_siswa|siswa_baru|data_alumni|get_students|import_handler|manual_filter|kenaikan_kelas|data_prestasi_siswa|cetak_qr_siswa|download_template|export_siswa_baru_.*|export_prestasi_siswa_.*|export_siswa_baru_table_pdf)\.php|config/(deduplicate_siswa_nisn|export_grafik_alumni_pdf)\.php)$#'],
            ['core.teachers', '#^admin/(data_guru|reorder_kode_guru|data_jabatan|cetak_qr_guru|update_foto_guru|update_day_guru_ajax|get_guru_jam_mengajar)\.php$#'],
            ['core.classes', '#^admin/(data_kelas|kelompok_belajar)\.php$#'],
        ];
    }
}
