<?php
session_start();
include '../config/koneksi.php';
include '../config/notifikasi_pegawai.php';

header('Content-Type: application/json');

if (!isset($_SESSION['id_pegawai']) || empty($_SESSION['id_pegawai'])) {
    echo json_encode(['ok' => false]);
    exit;
}

$id_pegawai = (int)$_SESSION['id_pegawai'];
siapkanTabelNotifikasiPegawai($koneksi);

if (isset($_POST['baca_semua'])) {
    mysqli_query($koneksi, "UPDATE notifikasi_pegawai SET is_read=1 WHERE id_pegawai='$id_pegawai'");
    echo json_encode(['ok' => true]);
    exit;
}

if (isset($_POST['id_notif'])) {
    $id_n = (int)$_POST['id_notif'];
    mysqli_query($koneksi, "UPDATE notifikasi_pegawai SET is_read=1 WHERE id_notif='$id_n' AND id_pegawai='$id_pegawai'");
    echo json_encode(['ok' => true]);
    exit;
}

echo json_encode(['ok' => false]);
