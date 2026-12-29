<?php
session_start();
include '../config/koneksi.php';
header('Content-Type: application/json');

if (empty($_SESSION['status']) or $_SESSION['status'] !== 'login' or empty($_SESSION['id_pegawai'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

date_default_timezone_set('Asia/Jakarta');
$hari_ini = date('l');

// Deteksi kolom ID pertama di tabel jam_kerja
$kolom_id_jk = '';
$q_col = mysqli_query($koneksi, "SHOW COLUMNS FROM jam_kerja");
if ($q_col and mysqli_num_rows($q_col) > 0) {
    $kolom_id_jk = mysqli_fetch_assoc($q_col)['Field'];
}

// Ambil data terbaru dari Master Absensi (jam_kerja)
$jadwal = [];
$q_jk = mysqli_query($koneksi, "SELECT * FROM jam_kerja");
if ($q_jk) {
    while ($jk = mysqli_fetch_assoc($q_jk)) {
        $id_val = ($kolom_id_jk != '') ? $jk[$kolom_id_jk] : 0;
        $nama_s = $jk['nama_jadwal'] ?? ($jk['jenis_jam'] ?? ($jk['nama_shift'] ?? ($jk['nama'] ?? 'Reguler')));
        $jm = ($hari_ini == 'Friday' and !empty($jk['jam_masuk_jumat'])) 
            ? $jk['jam_masuk_jumat'] 
            : ($jk['jam_masuk_senin_kamis'] ?? ($jk['jam_masuk_sen_kam'] ?? ($jk['jam_masuk'] ?? '07:30')));
        $jp = ($hari_ini == 'Friday' and !empty($jk['jam_pulang_jumat'])) 
            ? $jk['jam_pulang_jumat'] 
            : ($jk['jam_pulang_senin_kamis'] ?? ($jk['jam_pulang_sen_kam'] ?? ($jk['jam_pulang'] ?? '16:00')));
        $tol = (int) ($jk['toleransi_telat'] ?? ($jk['toleransi'] ?? 0));

        $jadwal[] = [
            'id'    => $id_val,
            'label' => $nama_s . " (" . substr($jm, 0, 5) . " - " . substr($jp, 0, 5) . " | Tol: {$tol} mnt)"
        ];
    }
}

// Ambil data terbaru dari Master Lokasi (lokasi_absen)
$lokasi = [];
$q_lok = mysqli_query($koneksi, "SELECT * FROM lokasi_absen ORDER BY id_lokasi ASC");
if ($q_lok) {
    while ($lok = mysqli_fetch_assoc($q_lok)) {
        $rad = (int) ($lok['radius'] ?? 100);
        $lokasi[] = [
            'id'    => $lok['id_lokasi'],
            'label' => $lok['nama_lokasi'] . " (Radius: {$rad}m)"
        ];
    }
}

echo json_encode([
    'jadwal' => $jadwal,
    'lokasi' => $lokasi
]);