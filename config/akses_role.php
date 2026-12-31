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
            'dashboard,data_jabatan,data_pegawai,unit_kerja,master_absensi,jadwal_shift,lokasi_absen,mesin_fingerspot,tukar_shift,sanggah_absensi,sanggah_apel,verifikasi_berkas,verifikasi_wfh_wfa,pengumuman,rekap_absensi,rekap_blu,rekap_apel,input_nilai_kinerja,remunerasi,statistik_absensi,radar_anomali,backup_data,ganti_background,manajemen_role'
        ],
        [
            'admin_unit',
            'Admin Poliklinik & Pusbangkar',
            'Mengelola dan memantau pengaturan jadwal kerja, plotting shift, serta persetujuan tukar shift kedua unit.',
            'jadwal_shift,tukar_shift'
        ],
        [
            'admin_poliklinik',
            'Admin Poliklinik',
            'Khusus mengelola jadwal shift dan persetujuan tukar shift unit Poliklinik.',
            'jadwal_shift,tukar_shift'
        ],
        [
            'admin_pusbangkar',
            'Admin Pusbangkar',
            'Khusus mengelola jadwal shift dan persetujuan tukar shift unit Pusbangkar.',
            'jadwal_shift,tukar_shift'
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

    // 2. Struktur Hierarki Unit Kerja (Direktur/Wadir -> Kabag Umum/Akademik -> Ketua Tim)
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `unit_kerja` (
        `id_unit` INT AUTO_INCREMENT PRIMARY KEY,
        `nama_unit` VARCHAR(100) NOT NULL,
        `parent_id` INT DEFAULT NULL,
        `tingkat` INT NOT NULL DEFAULT 1,
        `urutan` INT NOT NULL DEFAULT 0
    )");

    $cek_col_peg_unit = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pegawai` LIKE 'id_unit'");
    if ($cek_col_peg_unit && mysqli_num_rows($cek_col_peg_unit) === 0) {
        @mysqli_query($koneksi, "ALTER TABLE `pegawai` ADD COLUMN `id_unit` INT DEFAULT NULL");
    }
    $cek_col_ur_unit = @mysqli_query($koneksi, "SHOW COLUMNS FROM `user_roles` LIKE 'id_unit_kelola'");
    if ($cek_col_ur_unit && mysqli_num_rows($cek_col_ur_unit) === 0) {
        @mysqli_query($koneksi, "ALTER TABLE `user_roles` ADD COLUMN `id_unit_kelola` INT DEFAULT NULL");
    }
    $cek_tbl_adm = @mysqli_query($koneksi, "SHOW TABLES LIKE 'admin'");
    if ($cek_tbl_adm && mysqli_num_rows($cek_tbl_adm) > 0) {
        $cek_col_adm_unit = @mysqli_query($koneksi, "SHOW COLUMNS FROM `admin` LIKE 'id_unit_kelola'");
        if ($cek_col_adm_unit && mysqli_num_rows($cek_col_adm_unit) === 0) {
            @mysqli_query($koneksi, "ALTER TABLE `admin` ADD COLUMN `id_unit_kelola` INT DEFAULT NULL");
        }
    }

    $cek_uk = @mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM `unit_kerja`");
    if ($cek_uk && ($duk = mysqli_fetch_assoc($cek_uk)) && (int)$duk['jml'] <= 3) {
        include_once __DIR__ . '/sk13_unit_sync.php';
        terapkanStrukturSK13($koneksi, false);
    }
}

function getKatalogMenuAdmin() {
    return [
        'dashboard'          => 'Dashboard',
        'data_jabatan'       => 'Data Jabatan',
        'data_pegawai'       => 'Data Pegawai',
        'unit_kerja'         => 'Struktur Unit Kerja',
        'master_absensi'     => 'Master Presensi',
        'jadwal_shift'       => 'Master Jadwal',
        'lokasi_absen'       => 'Master Lokasi',
        'mesin_fingerspot'   => 'Mesin Fingerspot',
        'tukar_shift'        => 'Tukar Shift',
        'sanggah_absensi'    => 'Pengaturan Sanggah',
        'sanggah_apel'       => 'Sanggah Apel & Upacara',
        'verifikasi_berkas'  => 'Verifikasi Cuti & Dinas',
        'verifikasi_wfh_wfa' => 'Rekap & Verifikasi WFH/WFA',
        'pengumuman'         => 'Pengumuman & Info',
        'rekap_absensi'      => 'Rekap Presensi',
        'rekap_blu'          => 'Rekap Kehadiran BLU',
        'rekap_apel'         => 'Rekap Apel & Upacara',
        'input_nilai_kinerja'=> 'Input Nilai Kinerja',
        'remunerasi'         => 'Remunerasi',
        'statistik_absensi'  => 'Statistik & Audit Presensi',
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

function getUnitShiftKhususRole($koneksi) {
    $kode = getKodeRoleAktif($koneksi);
    if ($kode === 'admin_poliklinik') return 'Poliklinik';
    if ($kode === 'admin_pusbangkar') return 'Pusbangkar';
    return null;
}

function getMenuDiizinkan($koneksi) {
    $kode = getKodeRoleAktif($koneksi);
    if ($kode === 'super_admin') {
        return array_keys(getKatalogMenuAdmin());
    }
    $kode_esc = mysqli_real_escape_string($koneksi, $kode);
    $q = mysqli_query($koneksi, "SELECT daftar_menu FROM master_roles WHERE kode_role='$kode_esc' LIMIT 1");
    if ($q and $r = mysqli_fetch_assoc($q)) {
        $menus = array_values(array_filter(array_map('trim', explode(',', $r['daftar_menu']))));
        if (in_array($kode, ['admin_unit', 'admin_poliklinik', 'admin_pusbangkar'], true)) {
            $menus = array_values(array_filter($menus, fn($m) => $m !== 'dashboard'));
        }
        return $menus;
    }
    return [];
}

function getHalamanUtamaAdmin($koneksi) {
    $menus = getMenuDiizinkan($koneksi);
    if (in_array('dashboard', $menus, true)) return 'dashboard.php';
    $peta = [
        'jadwal_shift'       => 'master_jadwal.php',
        'tukar_shift'        => 'tukar_shift.php',
        'rekap_absensi'      => 'rekap_absensi.php',
        'rekap_blu'          => 'rekap_bulanan.php',
        'remunerasi'         => 'remunerasi.php',
        'data_pegawai'       => 'data_pegawai.php',
        'verifikasi_berkas'  => 'verifikasi_absensi.php',
        'verifikasi_wfh_wfa' => 'verifikasi_wfh_wfa.php',
        'sanggah_absensi'    => 'sanggah_absensi.php',
        'sanggah_apel'       => 'sanggah_apel_upacara.php',
        'pengumuman'         => 'pengumuman.php',
    ];
    foreach ($menus as $m) {
        if (isset($peta[$m])) return $peta[$m];
    }
    return 'master_jadwal.php';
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

    $is_panel_admin = ($role_ses === 'admin' or in_array($kode_role, ['super_admin', 'admin_unit', 'admin_poliklinik', 'admin_pusbangkar', 'pimpinan']));
    if (!$is_panel_admin or !bolehAksesMenu($koneksi, $kode_menu)) {
        header("Location: ../auth/login.php?akses_ditolak=1");
        exit;
    }
}

function getDaftarUnitTree($koneksi) {
    $all = [];
    $q = @mysqli_query($koneksi, "SELECT * FROM `unit_kerja` ORDER BY `tingkat` ASC, `urutan` ASC, `nama_unit` ASC");
    if ($q) {
        while ($r = mysqli_fetch_assoc($q)) {
            $all[(int)$r['id_unit']] = $r;
        }
    }
    $hasil = [];
    $walk = function ($parentId, $depth) use (&$walk, &$hasil, $all) {
        foreach ($all as $id => $u) {
            $pid = $u['parent_id'] !== null ? (int)$u['parent_id'] : null;
            if ($pid === $parentId) {
                $u['depth'] = $depth;
                $hasil[] = $u;
                $walk($id, $depth + 1);
            }
        }
    };
    $walk(null, 0);
    return $hasil;
}

function getIdUnitKelolaAktif($koneksi) {
    if (isSuperAdmin($koneksi)) return null;
    $id_peg = (int)($_SESSION['id_pegawai'] ?? 0);
    if ($id_peg > 0) {
        $q = @mysqli_query($koneksi, "SELECT id_unit_kelola FROM `user_roles` WHERE id_pegawai='$id_peg' LIMIT 1");
        if ($q && $r = mysqli_fetch_assoc($q)) {
            return $r['id_unit_kelola'] !== null ? (int)$r['id_unit_kelola'] : null;
        }
    }
    $id_adm = (int)($_SESSION['id_admin'] ?? 0);
    if ($id_adm > 0) {
        $q = @mysqli_query($koneksi, "SELECT id_unit_kelola FROM `admin` WHERE id_admin='$id_adm' LIMIT 1");
        if ($q && $r = mysqli_fetch_assoc($q)) {
            return $r['id_unit_kelola'] !== null ? (int)$r['id_unit_kelola'] : null;
        }
    }
    return null;
}

function getUnitDikelolaIds($koneksi) {
    if (isSuperAdmin($koneksi)) return null;
    $id_root = getIdUnitKelolaAktif($koneksi);
    if ($id_root === null || $id_root <= 0) {
        return null;
    }
    $q = @mysqli_query($koneksi, "SELECT id_unit, parent_id FROM `unit_kerja`");
    if (!$q) return null;
    $children = [];
    $parent_map = [];
    while ($r = mysqli_fetch_assoc($q)) {
        $id  = (int)$r['id_unit'];
        $pid = $r['parent_id'] !== null ? (int)$r['parent_id'] : 0;
        $parent_map[$id] = $pid;
        $children[$pid][] = $id;
    }
    if (!isset($parent_map[$id_root])) {
        return null;
    }
    if ($parent_map[$id_root] === 0) {
        return null;
    }
    $hasil = [];
    $queue = [$id_root];
    while (!empty($queue)) {
        $cur = array_shift($queue);
        if (in_array($cur, $hasil, true)) continue;
        $hasil[] = $cur;
        foreach ($children[$cur] ?? [] as $ch) {
            $queue[] = $ch;
        }
    }
    return $hasil;
}

function sqlFilterUnitPegawai($koneksi, $alias = 'p') {
    $ids = getUnitDikelolaIds($koneksi);
    if ($ids === null) return '';
    if (empty($ids)) return " AND 1=0 ";
    $col = ($alias !== '') ? "{$alias}.`id_unit`" : "`id_unit`";
    return " AND {$col} IN (" . implode(',', array_map('intval', $ids)) . ") ";
}

function getNamaUnitDikelola($koneksi) {
    $id_root = getIdUnitKelolaAktif($koneksi);
    if ($id_root === null || $id_root <= 0) {
        return 'Seluruh Unit (Direktur / Wadir)';
    }
    $q = @mysqli_query($koneksi, "SELECT nama_unit FROM `unit_kerja` WHERE id_unit='$id_root' LIMIT 1");
    if ($q && $r = mysqli_fetch_assoc($q)) {
        return $r['nama_unit'];
    }
    return 'Seluruh Unit';
}