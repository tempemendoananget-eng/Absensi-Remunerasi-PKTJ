<?php
session_start();

if (empty($_SESSION['status']) || $_SESSION['status'] !== 'login') {
    header("Location: login.php");
    exit;
}

$target = $_GET['to'] ?? 'pegawai';
$id_peg = (int)($_SESSION['id_pegawai'] ?? 0);
$kode_r = $_SESSION['kode_role'] ?? 'pegawai';

if ($target === 'pegawai' && $id_peg > 0) {
    $_SESSION['role'] = 'pegawai';
    header("Location: ../Pegawai/dashboard.php");
    exit;
}

if ($target === 'admin' && in_array($kode_r, ['super_admin', 'admin_unit', 'pimpinan'], true)) {
    $_SESSION['role'] = 'admin';
    header("Location: ../admin/dashboard.php");
    exit;
}

header("Location: login.php");
exit;
