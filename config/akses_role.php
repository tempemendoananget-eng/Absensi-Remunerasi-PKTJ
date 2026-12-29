<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// 1. Pastikan tabel master_roles & user_roles tersedia otomatis
if (isset($koneksi)) {
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `master_roles` (
        `kode_role` VARCHAR(40) PRIMARY KEY,
        `nama_role` VARCHAR(80) NOT NULL,
        `deskripsi` TEXT DEFAULT NULL,
        `daftar_menu` TEXT NOT NULL
    )");

    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `user_roles` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `id_pegawai` INT NOT NULL UNIQUE,
        `kode_role` VARCHAR(40) NOT NULL DEFAULT 'pegawai',
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");

    // Seed 4 Role Utama sesuai struktur SIAP PKTJ
    $seed_roles = [
        [
            'super_admin',
            'Super Admin',
            'Akses penuh ke seluruh menu konfigurasi, mesin, jadwal, sanggah, rekap absensi, remunerasi, dan manajemen role.',
            'dashboard,data_jabatan,data_pegawai,master_absensi,jadwal_shift,lokasi_absen,mesin_fingerspot,tukar_shift,sanggah_absensi,sanggah_apel,verifikasi_berkas,verifikasi_wfh_wfa,pengumuman,rekap_absensi,rekap_blu,rekap_apel,input_nilai_kinerja,remunerasi,statistik_absensi,radar_anomali,backup_data,ganti_background,manajemen_role'
        ],
        [
            'admin_unit',
            'Admin Poliklinik & Pusbangkar',
            'Mengelola dan memantau pengaturan jadwal kerja, plotting shift, serta persetujuan tukar shift.',
            'dashboard,jadwal_shift,tukar_shift'
        ],
        [
            'pimpinan',
            'Pimpinan',
            'Memantau rekapitulasi absensi pegawai, rekap kehadiran BLU, dan laporan remunerasi.',
            'dashboard,rekap_absensi,rekap_blu,remunerasi'
        ],
        [
            'pegawai',
            'Pegawai',
            'Akses portal absensi mandiri, daftar kehadiran pribadi, pengajuan tukar shift, dan sanggah absensi.',
            'portal_pegawai'
        ]
    ];

    foreach ($seed_roles as $sr) {
        $kr = mysqli_real_escape_string($koneksi, $sr[0]);
        $nr = mysqli_real_escape_string($koneksi, $sr[1]);
        $ds = mysqli_real_escape_string($koneksi, $sr[2]);
        $dm = mysqli_real_escape_string($koneksi, $sr[3]);
        mysqli_query($koneksi, "INSERT IGNORE INTO master_roles (kode_role, nama_role, deskripsi, daftar_menu) VALUES ('$kr', '$nr', '$ds', '$dm')");
    }
}

function getKatalogMenuAdmin() {
    return [
        'dashboard'          => 'Dashboard',
        'data_jabatan'       => 'Data Jabatan',
        'data_pegawai'       => 'Data Pegawai',
        'master_absensi'     => 'Master Absensi',
        'jadwal_shift'       => 'Master Jadwal',
        'lokasi_absen'       => 'Master Lokasi',
        'mesin_fingerspot'   => 'Mesin Fingerspot',
        'tukar_shift'        => 'Tukar Shift',
        'sanggah_absensi'    => 'Sanggah Absensi',
        'sanggah_apel'       => 'Sanggah Apel & Upacara',
        'verifikasi_berkas'  => 'Verifikasi Berkas',
        'verifikasi_wfh_wfa' => 'Verifikasi WFH / WFA',
        'pengumuman'         => 'Pengumuman & Info',
        'rekap_absensi'      => 'Rekap Absensi',
        'rekap_blu'          => 'Rekap Kehadiran BLU',
        'rekap_apel'         => 'Rekap Apel & Upacara',
        'input_nilai_kinerja'=> 'Input Nilai Kinerja',
        'remunerasi'         => 'Remunerasi',
        'statistik_absensi'  => 'Statistik & Audit Absensi',
        'radar_anomali'      => 'Radar Anomali & Fake GPS',
        'backup_data'        => 'Backup Data',
        'ganti_background'   => 'Tampilan & Warna',
        'manajemen_role'     => 'Role & Wewenang'
    ];
}

function getKodeRoleAktif($koneksi) {
    $id_peg = (int)($_SESSION['id_pegawai'] ?? 0);
    if ($id_peg > 0 and isset($koneksi)) {
        $q = @mysqli_query($koneksi, "SELECT kode_role FROM user_roles WHERE id_pegawai='$id_peg' LIMIT 1");
        if ($q and $r = mysqli_fetch_assoc($q)) {
            $_SESSION['kode_role'] = $r['kode_role'];
            return $r['kode_role'];
        }
        $_SESSION['kode_role'] = 'pegawai';
        return 'pegawai';
    }
    if (!empty($_SESSION['kode_role'])) {
        return $_SESSION['kode_role'];
    }
    if (($_SESSION['role'] ?? '') === 'admin') {
        $_SESSION['kode_role'] = 'super_admin';
        return 'super_admin';
    }
    return 'pegawai';
}

function getNamaRoleAktif($koneksi) {
    $kode = getKodeRoleAktif($koneksi);
    if (isset($koneksi)) {
        $kode_esc = mysqli_real_escape_string($koneksi, $kode);
        $q = mysqli_query($koneksi, "SELECT nama_role FROM master_roles WHERE kode_role='$kode_esc' LIMIT 1");
        if ($q and $r = mysqli_fetch_assoc($q)) {
            return $r['nama_role'];
        }
    }
    return ($kode === 'super_admin') ? 'Super Admin' : ucwords(str_replace('_', ' ', $kode));
}

function getMenuDiizinkan($koneksi) {
    $kode = getKodeRoleAktif($koneksi);
    if ($kode === 'super_admin') {
        return array_keys(getKatalogMenuAdmin());
    }
    $kode_esc = mysqli_real_escape_string($koneksi, $kode);
    $q = mysqli_query($koneksi, "SELECT daftar_menu FROM master_roles WHERE kode_role='$kode_esc' LIMIT 1");
    if ($q and $r = mysqli_fetch_assoc($q)) {
        return array_filter(array_map('trim', explode(',', $r['daftar_menu'])));
    }
    return [];
}

function bolehAksesMenu($koneksi, $kode_menu) {
    if (getKodeRoleAktif($koneksi) === 'super_admin') return true;
    return in_array($kode_menu, getMenuDiizinkan($koneksi));
}

function isSuperAdmin($koneksi) {
    return getKodeRoleAktif($koneksi) === 'super_admin';
}

function wajibSuperAdminAksi($koneksi, $redirect_url = '') {
    if (!isSuperAdmin($koneksi)) {
        $_SESSION['flash_error'] = "Akses ditolak: Mode Pimpinan hanya dapat melihat/memantau data. Perubahan hanya dapat dilakukan oleh Super Admin.";
        if ($redirect_url !== '') {
            header("Location: $redirect_url");
        } else {
            header("HTTP/1.1 403 Forbidden");
        }
        exit;
    }
}

function wajibAksesMenu($koneksi, $kode_menu) {
    $role_ses = $_SESSION['role'] ?? '';
    $kode_role = getKodeRoleAktif($koneksi);

    $is_panel_admin = ($role_ses === 'admin' or in_array($kode_role, ['super_admin', 'admin_unit', 'pimpinan']));
    if (!$is_panel_admin or !bolehAksesMenu($koneksi, $kode_menu)) {
        header("Location: ../auth/login.php?akses_ditolak=1");
        exit;
    }
}