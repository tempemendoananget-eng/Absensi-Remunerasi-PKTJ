<?php
session_start();

if (empty($_SESSION['status']) || $_SESSION['status'] !== 'login') {
    header("Location: login.php");
    exit;
}

$target = $_GET['to'] ?? 'pegawai';
$next_raw = basename(trim($_GET['next'] ?? ''));
$next_ok  = (preg_match('/^[a-z0-9_]+\.php$/i', $next_raw) === 1);
$id_peg = (int)($_SESSION['id_pegawai'] ?? 0);
$kode_r = $_SESSION['kode_role'] ?? 'pegawai';

if ($target === 'pegawai' && $id_peg > 0) {
    $_SESSION['role'] = 'pegawai';
    $dest_pgw = ($next_ok && file_exists(__DIR__ . '/../Pegawai/' . $next_raw)) ? $next_raw : 'dashboard.php';
    header("Location: ../Pegawai/" . $dest_pgw);
    exit;
}

if ($target === 'admin' && in_array($kode_r, ['super_admin', 'admin_unit', 'admin_poliklinik', 'admin_pusbangkar', 'pimpinan'], true)) {
    $_SESSION['role'] = 'admin';
    $is_adm_shift_only = in_array($kode_r, ['admin_unit', 'admin_poliklinik', 'admin_pusbangkar'], true);
    $default_adm = $is_adm_shift_only ? 'master_jadwal.php' : 'dashboard.php';
    $dest_adm = ($next_ok && file_exists(__DIR__ . '/../admin/' . $next_raw)) ? $next_raw : $default_adm;
    if ($is_adm_shift_only && $dest_adm === 'dashboard.php') {
        $dest_adm = 'master_jadwal.php';
    }
    header("Location: ../admin/" . $dest_adm);
    exit;
}

header("Location: login.php");
exit;
