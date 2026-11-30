<?php
// config/koreksi_schema.php
// Skema database modular untuk fitur Koreksi Soal & Penilaian Otomatis SIMAD

function ensure_koreksi_schema(PDO $pdo): void {
    static $done = false;
    if ($done) return;

    // Helper add column safely
    $addColumnIfNotExists = function(PDO $pdo, string $table, string $column, string $definition) {
        try {
            $stmt = $pdo->prepare("
                SELECT COUNT(*) FROM information_schema.COLUMNS 
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
            ");
            $stmt->execute([$table, $column]);
            if ($stmt->fetchColumn() == 0) {
                $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
            }
        } catch (Throwable $e) {
            error_log("Gagal menambah kolom {$column} pada {$table}: " . $e->getMessage());
        }
    };

    // 1. Tabel Sesi Koreksi Soal
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tb_koreksi_sesi (
            id_sesi INT AUTO_INCREMENT PRIMARY KEY,
            id_guru INT NOT NULL,
            judul VARCHAR(200) NOT NULL,
            id_mapel INT NULL,
            id_kelas INT NULL,
            kode_paket VARCHAR(50) NULL,
            jenis_asesmen VARCHAR(50) DEFAULT 'Sumatif Harian',
            tahun_ajaran VARCHAR(30) NULL,
            semester VARCHAR(30) NULL,
            tanggal_ujian DATE NULL,
            jumlah_soal INT NOT NULL DEFAULT 20,
            jumlah_opsi INT NOT NULL DEFAULT 4,
            kunci_jawaban TEXT NOT NULL,
            soal_data LONGTEXT NULL,
            skala_nilai DECIMAL(6,2) NOT NULL DEFAULT 100.00,
            bobot_benar DECIMAL(6,2) NOT NULL DEFAULT 1.00,
            bobot_salah DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            bobot_kosong DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            kkm DECIMAL(6,2) NOT NULL DEFAULT 75.00,
            keterangan TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'Kunci Tersimpan',
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_guru (id_guru),
            INDEX idx_kelas (id_kelas),
            INDEX idx_mapel (id_mapel)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // Pastikan kolom baru di tb_koreksi_sesi jika tabel sudah pernah dibuat sebelumnya
    $addColumnIfNotExists($pdo, 'tb_koreksi_sesi', 'tahun_ajaran', "VARCHAR(30) NULL AFTER jenis_asesmen");
    $addColumnIfNotExists($pdo, 'tb_koreksi_sesi', 'semester', "VARCHAR(30) NULL AFTER tahun_ajaran");
    $addColumnIfNotExists($pdo, 'tb_koreksi_sesi', 'tanggal_ujian', "DATE NULL AFTER semester");
    $addColumnIfNotExists($pdo, 'tb_koreksi_sesi', 'soal_data', "LONGTEXT NULL AFTER kunci_jawaban");
    $addColumnIfNotExists($pdo, 'tb_koreksi_sesi', 'komposisi_soal', "LONGTEXT NULL AFTER soal_data");
    $addColumnIfNotExists($pdo, 'tb_koreksi_sesi', 'status', "VARCHAR(30) NOT NULL DEFAULT 'Kunci Tersimpan' AFTER keterangan");

    // 2. Tabel Butir Soal Fleksibel (PG, PG Kompleks, Menjodohkan, Isian, Essay, Custom)
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tb_koreksi_soal (
            id_soal INT AUTO_INCREMENT PRIMARY KEY,
            id_sesi INT NOT NULL,
            nomor_soal INT NOT NULL,
            jenis_soal VARCHAR(30) NOT NULL DEFAULT 'pg',
            pertanyaan TEXT NULL,
            kunci_jawaban TEXT NULL,
            alternatif_jawaban TEXT NULL,
            bobot DECIMAL(6,2) NOT NULL DEFAULT 1.00,
            skor_maks DECIMAL(6,2) NOT NULL DEFAULT 1.00,
            metode_koreksi VARCHAR(30) NOT NULL DEFAULT 'omr',
            metode_penilaian VARCHAR(30) NOT NULL DEFAULT 'penuh',
            rubrik LONGTEXT NULL,
            pasangan LONGTEXT NULL,
            aturan_pencocokan TEXT NULL,
            is_dibatalkan TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_soal_sesi (id_sesi),
            INDEX idx_nomor (nomor_soal),
            CONSTRAINT fk_soal_sesi FOREIGN KEY (id_sesi) REFERENCES tb_koreksi_sesi(id_sesi) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // 3. Tabel Hasil Pemindaian & Koreksi Lembar Jawaban
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tb_koreksi_hasil (
            id_hasil INT AUTO_INCREMENT PRIMARY KEY,
            id_sesi INT NOT NULL,
            id_siswa INT NULL,
            nomor_peserta VARCHAR(50) NULL,
            nama_peserta VARCHAR(150) NULL,
            kelas VARCHAR(50) NULL,
            jawaban_siswa LONGTEXT NULL,
            detail_koreksi LONGTEXT NULL,
            total_benar INT NOT NULL DEFAULT 0,
            total_salah INT NOT NULL DEFAULT 0,
            total_kosong INT NOT NULL DEFAULT 0,
            total_ganda INT NOT NULL DEFAULT 0,
            skor_diperoleh DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            skor_maksimal DECIMAL(8,2) NOT NULL DEFAULT 0.00,
            nilai_akhir DECIMAL(6,2) NOT NULL DEFAULT 0.00,
            file_scan VARCHAR(255) NULL,
            metode_scan VARCHAR(30) NOT NULL DEFAULT 'upload',
            confidence DECIMAL(5,2) NOT NULL DEFAULT 100.00,
            status_koreksi VARCHAR(30) NOT NULL DEFAULT 'Selesai',
            catatan TEXT NULL,
            is_verified TINYINT(1) NOT NULL DEFAULT 0,
            sync_rekap_status TINYINT(1) NOT NULL DEFAULT 0,
            sync_rekap_at DATETIME NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_sesi (id_sesi),
            INDEX idx_siswa (id_siswa),
            CONSTRAINT fk_koreksi_sesi FOREIGN KEY (id_sesi) REFERENCES tb_koreksi_sesi(id_sesi) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    // Pastikan kolom baru di tb_koreksi_hasil jika tabel sudah ada
    $addColumnIfNotExists($pdo, 'tb_koreksi_hasil', 'detail_koreksi', "LONGTEXT NULL AFTER jawaban_siswa");
    $addColumnIfNotExists($pdo, 'tb_koreksi_hasil', 'skor_diperoleh', "DECIMAL(8,2) NOT NULL DEFAULT 0.00 AFTER total_ganda");
    $addColumnIfNotExists($pdo, 'tb_koreksi_hasil', 'skor_maksimal', "DECIMAL(8,2) NOT NULL DEFAULT 0.00 AFTER skor_diperoleh");
    $addColumnIfNotExists($pdo, 'tb_koreksi_hasil', 'is_verified', "TINYINT(1) NOT NULL DEFAULT 0 AFTER catatan");
    $addColumnIfNotExists($pdo, 'tb_koreksi_hasil', 'sync_rekap_status', "TINYINT(1) NOT NULL DEFAULT 0 AFTER is_verified");
    $addColumnIfNotExists($pdo, 'tb_koreksi_hasil', 'sync_rekap_at', "DATETIME NULL AFTER sync_rekap_status");
    $addColumnIfNotExists($pdo, 'tb_koreksi_hasil', 'updated_at', "DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER created_at");

    // Pastikan metode_scan fleksibel mendukung 'scanner', 'webcam', 'mobile', 'upload'
    try {
        $pdo->exec("ALTER TABLE tb_koreksi_hasil MODIFY COLUMN metode_scan VARCHAR(50) NOT NULL DEFAULT 'upload'");
    } catch (Throwable $e) {}

    // 4. Tabel Log & Riwayat Audit Koreksi
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tb_koreksi_log (
            id_log INT AUTO_INCREMENT PRIMARY KEY,
            id_sesi INT NOT NULL,
            id_hasil INT NULL,
            id_user INT NOT NULL,
            role_user VARCHAR(30) NOT NULL,
            aksi VARCHAR(100) NOT NULL,
            data_sebelum LONGTEXT NULL,
            data_sesudah LONGTEXT NULL,
            ip_address VARCHAR(50) NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_log_sesi (id_sesi),
            INDEX idx_log_user (id_user)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $done = true;
}
