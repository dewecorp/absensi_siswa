<?php
// Database configuration with environment detection.
// Di hosting, isi environment variable DB_HOST, DB_USER, DB_PASS, DB_NAME jika tersedia.
$env = static function (string $key, string $fallback): string {
    $value = getenv($key);
    return ($value !== false && $value !== '') ? $value : $fallback;
};

$host = $_SERVER['HTTP_HOST'] ?? '';
$isCli = (php_sapi_name() === 'cli');
if ($isCli || $host == 'localhost' || $host == '127.0.0.1' || strpos($host, '.test') !== false || strpos($host, '.local') !== false) {
    // Local environment (Laragon, XAMPP, etc.)
    define('DB_HOST', $env('DB_HOST', 'localhost'));
    define('DB_USER', $env('DB_USER', 'root'));
    define('DB_PASS', $env('DB_PASS', ''));
    define('DB_NAME', $env('DB_NAME', 'db_absensi'));
} else {
    // Hosting environment
    define('DB_HOST', $env('DB_HOST', 'localhost'));
    define('DB_USER', $env('DB_USER', 'kvzveyrg_simad'));
    define('DB_PASS', $env('DB_PASS', 'sultanfattah26'));
    define('DB_NAME', $env('DB_NAME', 'kvzveyrg_simad'));
}

date_default_timezone_set('Asia/Jakarta');

try {
    // Tambahkan charset utf8mb4 untuk stabilitas data di hosting Linux
    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS, [
        // Matikan strict mode sehingga ENUM/VARCHAR tidak memicu warning 1265
        // saat nilai seperti 'Laki-laki'/'Perempuan' masih tersimpan di kolom lama.
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '+07:00', sql_mode = ''",
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
    ]);
    
    // Set Timezone PHP
    date_default_timezone_set('Asia/Jakarta');

    // Samakan skema jenis kelamin guru di semua instalasi (kanonik: ENUM('L','P')).
    // Sebagian database lama memakai ENUM('Laki-laki','Perempuan') sehingga nilai
    // 'L'/'P' terpotong menjadi kosong. Blok ini mengonversi otomatis sekali.
    try {
        $jkCol = $pdo->query("SHOW COLUMNS FROM tb_guru LIKE 'jenis_kelamin'")->fetch(PDO::FETCH_ASSOC);
        if ($jkCol) {
            $jkType = strtolower((string)($jkCol['Type'] ?? ''));
            $jkCanonical = (strpos($jkType, "enum('l','p')") !== false);
            if (!$jkCanonical) {
                $pdo->exec("ALTER TABLE tb_guru MODIFY jenis_kelamin VARCHAR(20) NULL DEFAULT NULL");
                $pdo->exec("UPDATE tb_guru SET jenis_kelamin = CASE
                    WHEN LOWER(TRIM(jenis_kelamin)) IN ('l','laki','laki-laki','laki laki','pria','male','cowok') THEN 'L'
                    WHEN LOWER(TRIM(jenis_kelamin)) IN ('p','perempuan','wanita','female','cewek') THEN 'P'
                    ELSE NULL END");
                $pdo->exec("ALTER TABLE tb_guru MODIFY jenis_kelamin ENUM('L','P') NULL DEFAULT NULL");
            }
        }
    } catch (Throwable $e) {
        error_log('Normalisasi skema jenis_kelamin: ' . $e->getMessage());
    }

    // Feature/lisensi: registrar fitur lokal + gerbang otorisasi API.
    // Tidak mengubah alur database yang sudah ada.
    $featureBootstrap = dirname(__DIR__) . '/features/bootstrap.php';
    if (is_file($featureBootstrap)) {
        require_once $featureBootstrap;
        simad_features_boot($pdo);
    }
} catch(PDOException $e) {
    // Log error instead of showing it to user
    error_log("Connection failed: " . $e->getMessage());
    die("Koneksi database gagal. Silakan hubungi administrator.");
}
