<?php
// Konfigurasi database SIMAD.
// Kredensial TIDAK disimpan di file ini. Urutan sumber:
//   1. environment variable: DB_HOST, DB_USER, DB_PASS, DB_NAME
//   2. file config/database.local.php (tidak ikut git, untuk hosting tanpa env var)
//   3. default lokal untuk Laragon/XAMPP (host .test/.local/localhost atau CLI)
$simadEnv = static function (string $key): ?string {
    $value = getenv($key);
    if ($value !== false && $value !== '') {
        return $value;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    if (isset($_SERVER[$key]) && $_SERVER[$key] !== '') {
        return (string) $_SERVER[$key];
    }
    return null;
};

$simadLocalConfig = [];
$simadLocalConfigFile = __DIR__ . '/database.local.php';
if (is_file($simadLocalConfigFile)) {
    $simadLoaded = require $simadLocalConfigFile;
    if (is_array($simadLoaded)) {
        $simadLocalConfig = $simadLoaded;
    }
}

$simadPick = static function (string $key, string $fallback) use ($simadEnv, $simadLocalConfig): string {
    $fromEnv = $simadEnv($key);
    if ($fromEnv !== null) {
        return $fromEnv;
    }
    if (isset($simadLocalConfig[$key]) && $simadLocalConfig[$key] !== '') {
        return (string) $simadLocalConfig[$key];
    }
    return $fallback;
};

$host = $_SERVER['HTTP_HOST'] ?? '';
$isCli = (PHP_SAPI === 'cli');
$isLocalHost = $isCli || $host === 'localhost' || $host === '127.0.0.1'
    || strpos($host, '.test') !== false || strpos($host, '.local') !== false;

date_default_timezone_set('Asia/Jakarta');

if ($isLocalHost) {
    // Lingkungan lokal (Laragon, XAMPP).
    define('DB_HOST', $simadPick('DB_HOST', 'localhost'));
    define('DB_USER', $simadPick('DB_USER', 'root'));
    define('DB_PASS', $simadPick('DB_PASS', ''));
    define('DB_NAME', $simadPick('DB_NAME', 'db_absensi'));
} else {
    // Hosting: kredensial wajib berasal dari env var atau config/database.local.php.
    define('DB_HOST', $simadPick('DB_HOST', 'localhost'));
    define('DB_USER', $simadPick('DB_USER', ''));
    define('DB_PASS', $simadPick('DB_PASS', ''));
    define('DB_NAME', $simadPick('DB_NAME', ''));

    if (DB_USER === '' || DB_NAME === '') {
        error_log('simad: kredensial database belum diatur (env DB_USER/DB_NAME atau config/database.local.php).');
        http_response_code(500);
        die('Konfigurasi database belum lengkap. Silakan hubungi administrator.');
    }
}

unset($simadEnv, $simadPick, $simadLocalConfig, $simadLocalConfigFile, $simadLoaded, $host, $isCli, $isLocalHost);


try {
    // Tambahkan charset utf8mb4 untuk stabilitas data di hosting Linux
    // PHP 8.5 men-deprecate PDO::MYSQL_ATTR_INIT_COMMAND; penggantinya Pdo\Mysql::ATTR_INIT_COMMAND.
    // Pakai konstanta baru bila tersedia, kalau tidak (PHP < 8.5) tetap pakai yang lama.
    $initCmdAttr = defined('Pdo\\Mysql::ATTR_INIT_COMMAND')
        ? \Pdo\Mysql::ATTR_INIT_COMMAND
        : PDO::MYSQL_ATTR_INIT_COMMAND;

    $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS, [
        // Matikan strict mode sehingga ENUM/VARCHAR tidak memicu warning 1265
        // saat nilai seperti 'Laki-laki'/'Perempuan' masih tersimpan di kolom lama.
        $initCmdAttr => "SET time_zone = '+07:00', sql_mode = ''",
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
