<?php
// wali/koreksi_soal.php
// Wrapper Menu Koreksi Soal untuk Wali Kelas

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/functions.php';

if (!isAuthorized(['wali', 'guru', 'admin', 'kepala_madrasah'])) {
    redirect('../login.php');
}

// Redirect ke modul koreksi guru dengan parameter session wali
header("Location: ../guru/koreksi_soal.php?session_type=wali");
exit;
