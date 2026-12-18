<?php
session_start();

// Jika sudah login, arahkan sesuai role
if (isset($_SESSION['role'])) {
    if ($_SESSION['role'] == 'admin') {
        header("Location: admin/dashboard.php");
    } else {
        header("Location: Pegawai/dashboard.php");
    }
    exit;
}

// Jika belum login, arahkan ke halaman login
header("Location: auth/login.php");
exit;
?>