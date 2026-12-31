<?php
// Mengatur zona waktu sesuai WIB
date_default_timezone_set('Asia/Jakarta');

$is_prod_env = false;
if (php_sapi_name() !== 'cli') {
    @header_remove('X-Powered-By');
    $host_req = $_SERVER['HTTP_HOST'] ?? '';
    $is_https_req = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    $is_prod_env = ($host_req !== '' && !in_array($host_req, ['localhost', '127.0.0.1'], true) && strpos($host_req, 'localhost:') !== 0);
    if ($is_prod_env) {
        @ini_set('display_errors', '0');
    }
    if (session_status() === PHP_SESSION_NONE) {
        @ini_set('session.cookie_httponly', '1');
        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.cookie_samesite', 'Lax');
        if ($is_https_req) {
            @ini_set('session.cookie_secure', '1');
        }
    }
}

$host = "localhost";
$user = "root";
$pass = "";
$db   = "db_absensi_remunerasi";

$koneksi = @mysqli_connect($host, $user, $pass, $db);

if (!$koneksi) {
    if ($is_prod_env) {
        http_response_code(503);
        die("Sistem sedang mengalami gangguan koneksi database. Silakan coba beberapa saat lagi.");
    }
    die("Koneksi database gagal: " . mysqli_connect_error());
}

// Pastikan tabel hari_libur (Tanggal Merah) tersedia otomatis di seluruh halaman
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `hari_libur` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tanggal` DATE NOT NULL UNIQUE,
    `keterangan` VARCHAR(150) NOT NULL
)");

include_once __DIR__ . '/kalender_nasional.php';
$tahun_aktif_hl = (int) date('Y');
pastikanLiburTahunTersinkron($koneksi, $tahun_aktif_hl);
if ((int) date('m') === 12) {
    pastikanLiburTahunTersinkron($koneksi, $tahun_aktif_hl + 1);
}

// Pastikan index komposit absensi(id_pegawai, tanggal) tersedia untuk performa rekap skala besar
$cek_idx_abs = @mysqli_query($koneksi, "SHOW INDEX FROM `absensi` WHERE Key_name = 'idx_absensi_peg_tgl'");
if ($cek_idx_abs && mysqli_num_rows($cek_idx_abs) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `absensi` ADD INDEX `idx_absensi_peg_tgl` (`id_pegawai`, `tanggal`)");
}

// Pastikan kolom verifikasi akun & registrasi wajah pegawai tersedia
$cek_col_st_akun = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pegawai` LIKE 'status_akun'");
if ($cek_col_st_akun && mysqli_num_rows($cek_col_st_akun) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `pegawai` ADD COLUMN `status_akun` VARCHAR(20) NOT NULL DEFAULT 'Disetujui'");
}
$cek_col_ver_wajah = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pegawai` LIKE 'status_verif_wajah'");
if ($cek_col_ver_wajah && mysqli_num_rows($cek_col_ver_wajah) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `pegawai` ADD COLUMN `status_verif_wajah` VARCHAR(20) NOT NULL DEFAULT 'Belum'");
    @mysqli_query($koneksi, "UPDATE `pegawai` SET `status_verif_wajah` = 'Disetujui' WHERE `foto_wajah_master` IS NOT NULL AND TRIM(`foto_wajah_master`) != ''");
}
$cek_col_cat_ver = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pegawai` LIKE 'catatan_verif_akun'");
if ($cek_col_cat_ver && mysqli_num_rows($cek_col_cat_ver) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `pegawai` ADD COLUMN `catatan_verif_akun` TEXT DEFAULT NULL");
}

$cek_col_wfa_link = @mysqli_query($koneksi, "SHOW COLUMNS FROM `absensi` LIKE 'link_laporan_wfa'");
if ($cek_col_wfa_link && mysqli_num_rows($cek_col_wfa_link) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `absensi` ADD COLUMN `link_laporan_wfa` VARCHAR(500) DEFAULT NULL");
}

$cek_col_wfa_st = @mysqli_query($koneksi, "SHOW COLUMNS FROM `absensi` LIKE 'status_laporan_wfa'");
if ($cek_col_wfa_st && mysqli_num_rows($cek_col_wfa_st) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `absensi` ADD COLUMN `status_laporan_wfa` VARCHAR(20) NOT NULL DEFAULT 'Draft'");
}

include_once __DIR__ . '/csrf.php';
?>