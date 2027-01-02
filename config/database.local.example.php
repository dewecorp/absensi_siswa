<?php
/**
 * Contoh konfigurasi kredensial database untuk hosting.
 *
 * Cara pakai:
 *   1. Salin file ini menjadi  config/database.local.php
 *   2. Isi nilai sesuai cPanel hosting
 *   3. File config/database.local.php TIDAK ikut git (lihat .gitignore)
 *
 * Alternatif tanpa file: set environment variable DB_HOST, DB_USER, DB_PASS, DB_NAME
 * lewat panel hosting. Env var diprioritaskan di atas file ini.
 */
return [
    'DB_HOST' => 'localhost',
    'DB_USER' => 'namauser_namadb',
    'DB_PASS' => 'ganti-dengan-password-db',
    'DB_NAME' => 'namauser_namadb',
];
