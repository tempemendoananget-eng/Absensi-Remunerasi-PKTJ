<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'jadwal_shift');

date_default_timezone_set('Asia/Jakarta');

// Pastikan kolom unit_shift tersedia di tabel pegawai (Pusbangkar / Poliklinik)
$cek_col_unit = mysqli_query($koneksi, "SHOW COLUMNS FROM `pegawai` LIKE 'unit_shift'");
if ($cek_col_unit && mysqli_num_rows($cek_col_unit) === 0) {
    mysqli_query($koneksi, "ALTER TABLE `pegawai` ADD COLUMN `unit_shift` VARCHAR(30) NOT NULL DEFAULT 'Pusbangkar'");
}

// Normalisasi otomatis data pegawai lama/baru agar tidak tersembunyi karena role kosong atau format teks tidak seragam
mysqli_query($koneksi, "UPDATE `pegawai` SET `role` = 'pegawai' WHERE `role` IS NULL OR TRIM(`role`) = ''");
mysqli_query($koneksi, "UPDATE `pegawai` SET `tipe_kerja` = 'Shift' WHERE LOWER(TRIM(`tipe_kerja`)) = 'shift'");

// Arahkan otomatis tenaga medis/kesehatan ke Poliklinik jika unit_shift masih kosong
mysqli_query($koneksi, "UPDATE `pegawai` p
    LEFT JOIN `jabatan` j ON p.id_jabatan = j.id_jabatan
    SET p.unit_shift = 'Poliklinik'
    WHERE (p.unit_shift IS NULL OR TRIM(p.unit_shift) = '')
      AND (
          LOWER(COALESCE(j.nama_jabatan, '')) LIKE '%dokter%' OR
          LOWER(COALESCE(j.nama_jabatan, '')) LIKE '%perawat%' OR
          LOWER(COALESCE(j.nama_jabatan, '')) LIKE '%apoteker%' OR
          LOWER(COALESCE(j.nama_jabatan, '')) LIKE '%gigi%' OR
          LOWER(COALESCE(j.nama_jabatan, '')) LIKE '%perekam medis%' OR
          LOWER(COALESCE(j.nama_jabatan, '')) LIKE '%nutrisionis%' OR
          LOWER(p.nama) LIKE 'dr.%' OR
          LOWER(p.nama) LIKE 'drg.%' OR
          LOWER(p.nama) LIKE 'apt.%' OR
          LOWER(p.nama) LIKE '%s.kep%' OR
          LOWER(p.nama) LIKE '%a.mk%' OR
          LOWER(p.nama) LIKE '%a.md.kep%' OR
          LOWER(p.nama) LIKE '%a.md.farm%' OR
          LOWER(p.nama) LIKE '%a.md.kes%'
      )");

// Sisanya yang masih kosong diarahkan ke Pusbangkar
mysqli_query($koneksi, "UPDATE `pegawai` SET `unit_shift` = 'Pusbangkar' WHERE `unit_shift` IS NULL OR TRIM(`unit_shift`) = ''");

// Pastikan tabel pendukung tersedia & sinkron
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `jadwal_shift_pegawai` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pegawai` INT NOT NULL,
    `tanggal` DATE NOT NULL,
    `id_jam` INT DEFAULT NULL,
    `is_libur` TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY `unik_pegawai_tanggal` (`id_pegawai`, `tanggal`)
)");

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `jadwal_libur_shift` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pegawai` INT NOT NULL,
    `tanggal` DATE NOT NULL,
    `keterangan` VARCHAR(100) DEFAULT 'Libur Shift',
    UNIQUE KEY `unik_libur_shift` (`id_pegawai`, `tanggal`)
)");
$cek_col_ket_mj = @mysqli_query($koneksi, "SHOW COLUMNS FROM `jadwal_libur_shift` LIKE 'keterangan'");
if ($cek_col_ket_mj && mysqli_num_rows($cek_col_ket_mj) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `jadwal_libur_shift` ADD COLUMN `keterangan` VARCHAR(100) DEFAULT 'Libur Shift'");
}

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengajuan_tukar_shift` (
    `id_tukar` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pengaju` INT NOT NULL,
    `id_pengganti` INT NOT NULL DEFAULT 0,
    `id_rekan` INT NOT NULL DEFAULT 0,
    `tanggal_tukar` DATE NOT NULL,
    `id_jam_pengaju_baru` INT DEFAULT NULL,
    `id_jam_pengganti_baru` INT DEFAULT NULL,
    `alasan` TEXT DEFAULT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'Menunggu',
    `catatan_admin` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
)");
$cols_pts_mj = [];
$q_cols_pts_mj = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pengajuan_tukar_shift`");
if ($q_cols_pts_mj) {
    while ($rcp = mysqli_fetch_assoc($q_cols_pts_mj)) {
        $cols_pts_mj[$rcp['Field']] = $rcp;
    }
}
if (!isset($cols_pts_mj['id_pengganti'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_pengganti` INT NOT NULL DEFAULT 0 AFTER `id_pengaju`");
} elseif (($cols_pts_mj['id_pengganti']['Default'] ?? null) === null && strtoupper((string)($cols_pts_mj['id_pengganti']['Null'] ?? '')) === 'NO') {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` MODIFY COLUMN `id_pengganti` INT NOT NULL DEFAULT 0");
}
if (!isset($cols_pts_mj['id_rekan'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_rekan` INT NOT NULL DEFAULT 0 AFTER `id_pengganti`");
} elseif (($cols_pts_mj['id_rekan']['Default'] ?? null) === null && strtoupper((string)($cols_pts_mj['id_rekan']['Null'] ?? '')) === 'NO') {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` MODIFY COLUMN `id_rekan` INT NOT NULL DEFAULT 0");
}
if (!isset($cols_pts_mj['id_jam_pengaju_baru'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_jam_pengaju_baru` INT DEFAULT NULL");
}
if (!isset($cols_pts_mj['id_jam_pengganti_baru'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_jam_pengganti_baru` INT DEFAULT NULL");
}
if (!isset($cols_pts_mj['catatan_admin'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `catatan_admin` VARCHAR(255) DEFAULT NULL");
}
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_pengganti` = `id_rekan` WHERE (`id_pengganti` IS NULL OR `id_pengganti` = 0) AND `id_rekan` > 0");
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_rekan` = `id_pengganti` WHERE (`id_rekan` IS NULL OR `id_rekan` = 0) AND `id_pengganti` > 0");
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `status` = 'Menunggu' WHERE `status` = 'Pending' OR `status` IS NULL OR TRIM(`status`) = ''");
@mysqli_query($koneksi, "DELETE t FROM `pengajuan_tukar_shift` t
    LEFT JOIN `pegawai` p1 ON t.id_pengaju = p1.id_pegawai
    LEFT JOIN `pegawai` p2 ON COALESCE(NULLIF(t.id_pengganti, 0), t.id_rekan) = p2.id_pegawai
    WHERE p1.id_pegawai IS NULL OR p2.id_pegawai IS NULL");

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `hari_libur` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tanggal` DATE NOT NULL UNIQUE,
    `keterangan` VARCHAR(150) NOT NULL
)");

// Filter Unit Aktif: ALL (Semua), Pusbangkar, atau Poliklinik
$unit_kunci_role = function_exists('getUnitShiftKhususRole') ? getUnitShiftKhususRole($koneksi) : null;
$unit_pilih = $_GET['unit'] ?? ($_POST['unit_aktif'] ?? 'Pusbangkar');
if (!in_array($unit_pilih, ['ALL', 'Pusbangkar', 'Poliklinik'], true)) {
    $unit_pilih = 'Pusbangkar';
}
if ($unit_kunci_role !== null) {
    $unit_pilih = $unit_kunci_role;
}

$bulan_pilih = $_GET['bulan'] ?? ($_POST['bulan_aktif'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $bulan_pilih)) {
    $bulan_pilih = date('Y-m');
}
// Otomatis menyesuaikan jumlah hari dalam bulan tersebut (28, 29, 30, atau 31)
$jumlah_hari = (int) date('t', strtotime($bulan_pilih . '-01'));

// Helper URL redirect dengan mempertahankan bulan & unit aktif
$redirectBase = "master_jadwal.php?bulan=" . urlencode($bulan_pilih) . "&unit=" . urlencode($unit_pilih);

// Helper verifikasi isolasi unit bagi role khusus (admin_poliklinik / admin_pusbangkar)
$bolehKelolaPegawaiUnit = function (int $id_peg_cek) use ($koneksi, $unit_kunci_role): bool {
    if ($id_peg_cek <= 0) return false;
    if ($unit_kunci_role === null) return true;
    $q_cu = mysqli_query($koneksi, "SELECT CASE WHEN LOWER(TRIM(unit_shift)) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END AS u_norm, tipe_kerja FROM pegawai WHERE id_pegawai='$id_peg_cek' LIMIT 1");
    if (!$q_cu || mysqli_num_rows($q_cu) === 0) return false;
    $r_cu = mysqli_fetch_assoc($q_cu);
    return strcasecmp((string)$r_cu['u_norm'], $unit_kunci_role) === 0;
};

// Proses Tambah / Hapus Tanggal Merah (Hari Libur Nasional - khusus Super Admin / Admin Gabungan)
if (isset($_POST['tambah_libur'])) {
    if ($unit_kunci_role !== null) {
        header("Location: {$redirectBase}");
        exit;
    }
    $tgl_hl = mysqli_real_escape_string($koneksi, trim($_POST['tanggal_libur'] ?? ''));
    $ket_hl = mysqli_real_escape_string($koneksi, trim($_POST['keterangan_libur'] ?? 'Hari Libur Nasional'));
    $bln_ret_hl = $_POST['bulan_ret'] ?? $bulan_pilih;
    $unit_ret_hl = $_POST['unit_ret'] ?? $unit_pilih;
    if ($tgl_hl !== '') {
        mysqli_query($koneksi, "REPLACE INTO hari_libur (tanggal, keterangan) VALUES ('$tgl_hl', '$ket_hl')");
    }
    header("Location: master_jadwal.php?bulan=" . urlencode($bln_ret_hl) . "&unit=" . urlencode($unit_ret_hl) . "&msg=libur_saved");
    exit;
}

if (isset($_GET['hapus_libur'])) {
    if ($unit_kunci_role !== null) {
        header("Location: {$redirectBase}");
        exit;
    }
    $id_hl = (int) $_GET['hapus_libur'];
    if ($id_hl > 0) {
        mysqli_query($koneksi, "DELETE FROM hari_libur WHERE id='$id_hl'");
    }
    header("Location: {$redirectBase}&msg=libur_deleted");
    exit;
}

if (isset($_POST['sinkron_nasional'])) {
    if ($unit_kunci_role !== null) {
        header("Location: {$redirectBase}");
        exit;
    }
    $bln_ret_hl = $_POST['bulan_ret'] ?? $bulan_pilih;
    $unit_ret_hl = $_POST['unit_ret'] ?? $unit_pilih;
    $thn_sync = (int) substr($bln_ret_hl, 0, 4);
    if (function_exists('sinkronKalenderNasional')) {
        sinkronKalenderNasional($koneksi, $thn_sync);
    }
    header("Location: master_jadwal.php?bulan=" . urlencode($bln_ret_hl) . "&unit=" . urlencode($unit_ret_hl) . "&msg=libur_synced");
    exit;
}

// Pastikan kolom unit_shift tersedia di tabel jam_kerja & otomatis petakan nama shift Poliklinik / Pusbangkar
$cek_col_jk_u = @mysqli_query($koneksi, "SHOW COLUMNS FROM `jam_kerja` LIKE 'unit_shift'");
if ($cek_col_jk_u && mysqli_num_rows($cek_col_jk_u) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `jam_kerja` ADD COLUMN `unit_shift` VARCHAR(30) NOT NULL DEFAULT 'Semua'");
}
@mysqli_query($koneksi, "UPDATE `jam_kerja` SET `unit_shift`='Poliklinik' WHERE `kategori`='Shift' AND (`unit_shift`='Semua' OR `unit_shift`='') AND LOWER(`nama_jadwal`) LIKE '%poliklinik%'");
@mysqli_query($koneksi, "UPDATE `jam_kerja` SET `unit_shift`='Pusbangkar' WHERE `kategori`='Shift' AND (`unit_shift`='Semua' OR `unit_shift`='') AND LOWER(`nama_jadwal`) LIKE '%pusbangkar%'");

// Ambil daftar shift dari Master Absensi (tabel jam_kerja) & fungsi filter per unit (Pusbangkar / Poliklinik)
$daftar_shift = [];
$q_jk = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='Shift' ORDER BY id_jam ASC");
if ($q_jk && mysqli_num_rows($q_jk) > 0) {
    while ($r = mysqli_fetch_assoc($q_jk)) {
        $daftar_shift[$r['id_jam']] = $r;
    }
} else {
    $q_jk_all = mysqli_query($koneksi, "SELECT * FROM jam_kerja ORDER BY id_jam ASC");
    if ($q_jk_all) {
        while ($r = mysqli_fetch_assoc($q_jk_all)) {
            $daftar_shift[$r['id_jam']] = $r;
        }
    }
}

$getShiftUntukUnit = function (string $unitTarget) use ($daftar_shift): array {
    if ($unitTarget === 'ALL' || $unitTarget === '') {
        return $daftar_shift;
    }
    $hasil = [];
    foreach ($daftar_shift as $idj => $sh) {
        $u_sh = trim($sh['unit_shift'] ?? 'Semua');
        if ($u_sh === '' || $u_sh === 'Semua' || strcasecmp($u_sh, $unitTarget) === 0) {
            $hasil[$idj] = $sh;
        }
    }
    return !empty($hasil) ? $hasil : $daftar_shift;
};
$daftar_shift_tab = $getShiftUntukUnit($unit_pilih);

// Proses Aksi Massal (Perbaikan Cepat Jika Banyak Pegawai Salah Unit / Salah Masuk Shift)
if (isset($_POST['aksi_massal']) && !empty($_POST['pilih_pegawai']) && is_array($_POST['pilih_pegawai'])) {
    $ids_clean = array_values(array_filter(
        array_map('intval', $_POST['pilih_pegawai']),
        fn($v) => $v > 0 && $bolehKelolaPegawaiUnit($v)
    ));
    if (count($ids_clean) > 0) {
        $id_list = implode(',', $ids_clean);
        $aksi_m  = $_POST['aksi_massal'];
        if ($aksi_m === 'ke_poliklinik' && ($unit_kunci_role === null || $unit_kunci_role === 'Poliklinik')) {
            mysqli_query($koneksi, "UPDATE pegawai SET tipe_kerja='Shift', unit_shift='Poliklinik' WHERE id_pegawai IN ($id_list)");
            header("Location: {$redirectBase}&msg=bulk_moved");
            exit;
        } elseif ($aksi_m === 'ke_pusbangkar' && ($unit_kunci_role === null || $unit_kunci_role === 'Pusbangkar')) {
            mysqli_query($koneksi, "UPDATE pegawai SET tipe_kerja='Shift', unit_shift='Pusbangkar' WHERE id_pegawai IN ($id_list)");
            header("Location: {$redirectBase}&msg=bulk_moved");
            exit;
        } elseif ($aksi_m === 'ke_reguler') {
            $bln_esc = mysqli_real_escape_string($koneksi, $bulan_pilih);
            mysqli_query($koneksi, "UPDATE pegawai SET tipe_kerja='Reguler' WHERE id_pegawai IN ($id_list)");
            mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai IN ($id_list) AND tanggal LIKE '$bln_esc%'");
            mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai IN ($id_list) AND tanggal LIKE '$bln_esc%'");
            header("Location: {$redirectBase}&msg=bulk_removed");
            exit;
        }
    }
}

include_once '../config/apel_upacara_helper.php';

function sinkronStatusWaktuAbsensiShift($koneksi, int $id_peg, string $tgl_esc, int $id_jam, bool $has_col_id_jam): void {
    if ($id_peg <= 0) return;
    if ($id_jam > 0) {
        $q_jk_s = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE id_jam='$id_jam' LIMIT 1");
        $r_jk_s = ($q_jk_s && mysqli_num_rows($q_jk_s) > 0) ? mysqli_fetch_assoc($q_jk_s) : null;
    } else {
        $kat_def = 'Normal';
        $q_rm_mj = @mysqli_query($koneksi, "SELECT mode_ramadhan FROM pengaturan WHERE id=1 LIMIT 1");
        if ($q_rm_mj && ($r_rm_mj = mysqli_fetch_assoc($q_rm_mj)) && (int)($r_rm_mj['mode_ramadhan'] ?? 0) === 1) {
            $kat_def = 'Ramadhan';
        }
        $q_jk_s = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_def' ORDER BY id_jam ASC LIMIT 1");
        $r_jk_s = ($q_jk_s && mysqli_num_rows($q_jk_s) > 0) ? mysqli_fetch_assoc($q_jk_s) : null;
    }
    if (!$r_jk_s) return;

    $q_ab_s = @mysqli_query($koneksi, "SELECT id_absensi, jam_masuk, status_kerja FROM absensi WHERE id_pegawai='$id_peg' AND tanggal='$tgl_esc' LIMIT 1");
    $r_ab_s = ($q_ab_s && mysqli_num_rows($q_ab_s) > 0) ? mysqli_fetch_assoc($q_ab_s) : null;
    if (!$r_ab_s) return;

    $upd_s = [];
    if ($has_col_id_jam) {
        $upd_s[] = ($id_jam > 0) ? "id_jam='$id_jam'" : "id_jam=NULL";
    }
    if (!empty($r_ab_s['jam_masuk']) && strtoupper(trim((string)($r_ab_s['status_kerja'] ?? 'WFO'))) === 'WFO') {
        $is_jum = (date('D', strtotime($tgl_esc)) === 'Fri');
        $jm_sk  = $r_jk_s['jam_masuk_sen_kam'] ?? ($r_jk_s['jam_masuk_senin_kamis'] ?? ($r_jk_s['jam_masuk'] ?? '07:30:00'));
        $jm_tgt = ($is_jum && !empty($r_jk_s['jam_masuk_jumat'])) ? $r_jk_s['jam_masuk_jumat'] : $jm_sk;
        $tol_m  = (int)($r_jk_s['toleransi_telat'] ?? ($r_jk_s['toleransi'] ?? 0));
        $batas  = strtotime($jm_tgt) + ($tol_m * 60);
        $sw_new = (strtotime($r_ab_s['jam_masuk']) > $batas) ? 'Terlambat' : 'Tepat Waktu';
        $upd_s[] = "status_waktu='$sw_new'";
    }
    if (!empty($upd_s)) {
        @mysqli_query($koneksi, "UPDATE absensi SET " . implode(', ', $upd_s) . " WHERE id_absensi='" . (int)$r_ab_s['id_absensi'] . "'");
    }
}

function simpanSatuSelJadwal($koneksi, int $id_peg, string $tgl, string $val, bool $has_col_id_jam): bool {
    $tgl_esc = mysqli_real_escape_string($koneksi, $tgl);
    if ($val === '') {
        mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai='$id_peg' AND tanggal='$tgl_esc'");
        mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$id_peg' AND tanggal='$tgl_esc'");
        sinkronStatusWaktuAbsensiShift($koneksi, $id_peg, $tgl_esc, 0, $has_col_id_jam);
        return false;
    } elseif ($val === 'LIBUR') {
        mysqli_query($koneksi, "INSERT INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) 
                                VALUES ('$id_peg', '$tgl_esc', NULL, 1) 
                                ON DUPLICATE KEY UPDATE id_jam=NULL, is_libur=1");
        mysqli_query($koneksi, "INSERT IGNORE INTO jadwal_libur_shift (id_pegawai, tanggal) VALUES ('$id_peg', '$tgl_esc')");
        return true;
    } else {
        $id_jam = (int) $val;
        mysqli_query($koneksi, "INSERT INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) 
                                VALUES ('$id_peg', '$tgl_esc', '$id_jam', 0) 
                                ON DUPLICATE KEY UPDATE id_jam='$id_jam', is_libur=0");
        mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$id_peg' AND tanggal='$tgl_esc'");
        sinkronStatusWaktuAbsensiShift($koneksi, $id_peg, $tgl_esc, $id_jam, $has_col_id_jam);
        return true;
    }
}

$cek_col_abs_global = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'id_jam'");
$has_col_id_jam_abs = ($cek_col_abs_global && mysqli_num_rows($cek_col_abs_global) > 0);

// Endpoint AJAX Auto-Save (per sel atau 1 baris penuh)
if (isset($_POST['ajax_autosave_jadwal'])) {
    header('Content-Type: application/json; charset=UTF-8');
    $id_peg = (int)($_POST['id_pegawai'] ?? 0);
    if ($id_peg <= 0 || !$bolehKelolaPegawaiUnit($id_peg)) {
        echo json_encode(['ok' => false, 'msg' => 'ID pegawai tidak valid atau di luar wewenang unit Anda']);
        exit;
    }
    $ada_plot_shift = false;
    $items_raw = $_POST['items'] ?? '';
    if ($items_raw !== '') {
        $items = json_decode($items_raw, true);
        if (is_array($items)) {
            foreach ($items as $it) {
                $t = trim((string)($it['tanggal'] ?? ''));
                $v = (string)($it['nilai'] ?? '');
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) {
                    if (simpanSatuSelJadwal($koneksi, $id_peg, $t, $v, $has_col_id_jam_abs)) {
                        $ada_plot_shift = true;
                    }
                }
            }
        }
    } else {
        $t = trim((string)($_POST['tanggal'] ?? ''));
        $v = (string)($_POST['nilai'] ?? '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $t)) {
            $ada_plot_shift = simpanSatuSelJadwal($koneksi, $id_peg, $t, $v, $has_col_id_jam_abs);
        }
    }
    if ($ada_plot_shift) {
        mysqli_query($koneksi, "UPDATE pegawai SET tipe_kerja='Shift' WHERE id_pegawai='$id_peg'");
    }
    $set_au_mj = getPengaturanApelUpacara($koneksi);
    sinkronApelPegawaiKeRemunerasi($koneksi, $id_peg, $bulan_pilih, $set_au_mj['metode_absen']);
    echo json_encode(['ok' => true, 'waktu' => date('H:i:s')]);
    exit;
}

// Proses Simpan Jadwal 1 Bulan Penuh (Per Pegawai & Per Tanggal) + Sinkron ke Data Pegawai & Absensi
if (isset($_POST['simpan_jadwal_bulanan'])) {
    $jadwal_post = $_POST['jadwal'] ?? [];
    $set_au_mj_b = getPengaturanApelUpacara($koneksi);
    foreach ($jadwal_post as $id_peg => $hari_arr) {
        $id_peg = (int) $id_peg;
        if (!$bolehKelolaPegawaiUnit($id_peg)) continue;
        $ada_plot_shift = false;

        foreach ($hari_arr as $tgl => $val) {
            if (simpanSatuSelJadwal($koneksi, $id_peg, (string)$tgl, (string)$val, $has_col_id_jam_abs)) {
                $ada_plot_shift = true;
            }
        }

        // Pastikan status tipe_kerja pegawai sinkron di Data Pegawai
        if ($ada_plot_shift) {
            mysqli_query($koneksi, "UPDATE pegawai SET tipe_kerja='Shift' WHERE id_pegawai='$id_peg'");
        }
        sinkronApelPegawaiKeRemunerasi($koneksi, $id_peg, $bulan_pilih, $set_au_mj_b['metode_absen']);
    }
    header("Location: {$redirectBase}&msg=saved");
    exit;
}

// Proses Tambah Pegawai ke Jadwal Shift (dengan penentuan Unit Pusbangkar / Poliklinik)
if (isset($_POST['tambah_pegawai_shift'])) {
    $id_peg_baru = (int) ($_POST['id_pegawai_baru'] ?? 0);
    $unit_target = $_POST['unit_target'] ?? (($unit_pilih === 'Poliklinik') ? 'Poliklinik' : 'Pusbangkar');
    if (!in_array($unit_target, ['Pusbangkar', 'Poliklinik'], true)) {
        $unit_target = 'Pusbangkar';
    }
    if ($unit_kunci_role !== null) {
        $unit_target = $unit_kunci_role;
    }
    if ($id_peg_baru > 0) {
        // Cegah pemindahan pegawai yang sudah berada di unit shift lain oleh admin unit khusus
        $q_cek_reg = mysqli_query($koneksi, "SELECT tipe_kerja FROM pegawai WHERE id_pegawai='$id_peg_baru' LIMIT 1");
        $r_cek_reg = $q_cek_reg ? mysqli_fetch_assoc($q_cek_reg) : null;
        if ($r_cek_reg && ($unit_kunci_role === null || strtolower(trim((string)($r_cek_reg['tipe_kerja'] ?? ''))) !== 'shift' || $bolehKelolaPegawaiUnit($id_peg_baru))) {
            $unit_esc = mysqli_real_escape_string($koneksi, $unit_target);
            mysqli_query($koneksi, "UPDATE pegawai SET role=COALESCE(NULLIF(TRIM(role),''), 'pegawai'), tipe_kerja='Shift', unit_shift='$unit_esc' WHERE id_pegawai='$id_peg_baru'");
        }
    }
    header("Location: {$redirectBase}&msg=peg_added");
    exit;
}

// Proses Pindah Unit Shift (Pusbangkar <-> Poliklinik) cepat per pegawai
if (isset($_GET['pindah_unit']) && isset($_GET['id_peg'])) {
    if ($unit_kunci_role === null) {
        $id_peg_pindah = (int) $_GET['id_peg'];
        $unit_baru     = $_GET['pindah_unit'];
        if ($id_peg_pindah > 0 && in_array($unit_baru, ['Pusbangkar', 'Poliklinik'], true)) {
            $unit_esc = mysqli_real_escape_string($koneksi, $unit_baru);
            mysqli_query($koneksi, "UPDATE pegawai SET tipe_kerja='Shift', unit_shift='$unit_esc' WHERE id_pegawai='$id_peg_pindah'");
        }
    }
    header("Location: {$redirectBase}&msg=unit_moved");
    exit;
}

// Keluarkan pegawai yang salah masuk shift (kembalikan ke Reguler + bersihkan jadwal kosong/bulan ini)
if (isset($_GET['keluarkan_shift'])) {
    $id_peg_keluar = (int) $_GET['keluarkan_shift'];
    if ($id_peg_keluar > 0 && $bolehKelolaPegawaiUnit($id_peg_keluar)) {
        $bln_esc = mysqli_real_escape_string($koneksi, $bulan_pilih);
        mysqli_query($koneksi, "UPDATE pegawai SET tipe_kerja='Reguler' WHERE id_pegawai='$id_peg_keluar'");
        mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai='$id_peg_keluar' AND tanggal LIKE '$bln_esc%'");
        mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$id_peg_keluar' AND tanggal LIKE '$bln_esc%'");
    }
    header("Location: {$redirectBase}&msg=peg_removed");
    exit;
}

// Proses Persetujuan / Penolakan Tukar Shift
if (isset($_GET['aksi_tukar']) && isset($_GET['id_tukar'])) {
    $id_tukar = (int) $_GET['id_tukar'];
    $aksi     = $_GET['aksi_tukar'];
    $and_unit_tk = ($unit_kunci_role !== null)
        ? " AND (CASE WHEN LOWER(TRIM(COALESCE(p1.unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END) = '" . mysqli_real_escape_string($koneksi, $unit_kunci_role) . "'"
        : "";

    $qt = mysqli_query($koneksi, "SELECT pts.* FROM pengajuan_tukar_shift pts
                                  INNER JOIN pegawai p1 ON pts.id_pengaju = p1.id_pegawai
                                  WHERE pts.id_tukar='$id_tukar' AND pts.status IN ('Pending','Menunggu'){$and_unit_tk}");
    if ($qt && mysqli_num_rows($qt) > 0) {
        $dt = mysqli_fetch_assoc($qt);
        $p1 = (int) $dt['id_pengaju'];
        $p2 = (int) (!empty($dt['id_pengganti']) ? $dt['id_pengganti'] : ($dt['id_rekan'] ?? 0));
        $tgl_f_mj = date('d/m/Y', strtotime($dt['tanggal_tukar']));
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        if ($aksi === 'setujui') {
            $tgl = mysqli_real_escape_string($koneksi, $dt['tanggal_tukar']);

            $j1 = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT * FROM jadwal_shift_pegawai WHERE id_pegawai='$p1' AND tanggal='$tgl'"));
            $j2 = ($p2 > 0) ? mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT * FROM jadwal_shift_pegawai WHERE id_pegawai='$p2' AND tanggal='$tgl'")) : null;

            mysqli_query($koneksi, "DELETE FROM jadwal_shift_pegawai WHERE id_pegawai IN ('$p1','$p2') AND tanggal='$tgl'");
            mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai IN ('$p1','$p2') AND tanggal='$tgl'");

            if ($j2) {
                $ij2 = !empty($j2['id_jam']) ? "'{$j2['id_jam']}'" : "NULL";
                $lb2 = (int) $j2['is_libur'];
                mysqli_query($koneksi, "INSERT INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$p1', '$tgl', $ij2, '$lb2')");
                if ($lb2 === 1) mysqli_query($koneksi, "INSERT IGNORE INTO jadwal_libur_shift (id_pegawai, tanggal) VALUES ('$p1', '$tgl')");
                elseif (!empty($j2['id_jam'])) sinkronStatusWaktuAbsensiShift($koneksi, $p1, $tgl, (int)$j2['id_jam'], $has_col_id_jam_abs);
            } elseif ($dt['id_jam_pengaju_baru'] !== null) {
                $jm1_b = (int)$dt['id_jam_pengaju_baru'];
                $ij2 = ($jm1_b > 0) ? "'$jm1_b'" : "NULL";
                $lb2 = ($jm1_b > 0) ? 0 : 1;
                mysqli_query($koneksi, "INSERT INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$p1', '$tgl', $ij2, '$lb2')");
                if ($lb2 === 1) mysqli_query($koneksi, "INSERT IGNORE INTO jadwal_libur_shift (id_pegawai, tanggal) VALUES ('$p1', '$tgl')");
                elseif ($jm1_b > 0) sinkronStatusWaktuAbsensiShift($koneksi, $p1, $tgl, $jm1_b, $has_col_id_jam_abs);
            }

            if ($p2 > 0) {
                if ($j1) {
                    $ij1 = !empty($j1['id_jam']) ? "'{$j1['id_jam']}'" : "NULL";
                    $lb1 = (int) $j1['is_libur'];
                    mysqli_query($koneksi, "INSERT INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$p2', '$tgl', $ij1, '$lb1')");
                    if ($lb1 === 1) mysqli_query($koneksi, "INSERT IGNORE INTO jadwal_libur_shift (id_pegawai, tanggal) VALUES ('$p2', '$tgl')");
                    elseif (!empty($j1['id_jam'])) sinkronStatusWaktuAbsensiShift($koneksi, $p2, $tgl, (int)$j1['id_jam'], $has_col_id_jam_abs);
                } elseif ($dt['id_jam_pengganti_baru'] !== null) {
                    $jm2_b = (int)$dt['id_jam_pengganti_baru'];
                    $ij1 = ($jm2_b > 0) ? "'$jm2_b'" : "NULL";
                    $lb1 = ($jm2_b > 0) ? 0 : 1;
                    mysqli_query($koneksi, "INSERT INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$p2', '$tgl', $ij1, '$lb1')");
                    if ($lb1 === 1) mysqli_query($koneksi, "INSERT IGNORE INTO jadwal_libur_shift (id_pegawai, tanggal) VALUES ('$p2', '$tgl')");
                    elseif ($jm2_b > 0) sinkronStatusWaktuAbsensiShift($koneksi, $p2, $tgl, $jm2_b, $has_col_id_jam_abs);
                }
            }

            mysqli_query($koneksi, "UPDATE pengajuan_tukar_shift SET status='Disetujui' WHERE id_tukar='$id_tukar'");
            $set_au_tk_mj = getPengaturanApelUpacara($koneksi);
            $per_tk_mj    = substr($dt['tanggal_tukar'], 0, 7);
            foreach (array_unique([$p1, $p2]) as $idp_mj) {
                if ($idp_mj > 0) {
                    sinkronApelPegawaiKeRemunerasi($koneksi, $idp_mj, $per_tk_mj, $set_au_tk_mj['metode_absen']);
                    tambahNotifJikaBelumAda($koneksi, $idp_mj, "tukar_{$id_tukar}_Disetujui", "Tukar Shift Disetujui ✓", "Pengajuan tukar shift tanggal {$tgl_f_mj} telah disetujui Admin. Jadwal shift Anda otomatis diperbarui.", 'success', 'tukar_shift.php');
                }
            }
            header("Location: {$redirectBase}&msg=tukar_ok");
            exit;
        } elseif ($aksi === 'tolak') {
            mysqli_query($koneksi, "UPDATE pengajuan_tukar_shift SET status='Ditolak' WHERE id_tukar='$id_tukar'");
            foreach (array_unique([$p1, $p2]) as $idp_mj) {
                if ($idp_mj > 0) {
                    tambahNotifJikaBelumAda($koneksi, $idp_mj, "tukar_{$id_tukar}_Ditolak", "Tukar Shift Ditolak", "Pengajuan tukar shift tanggal {$tgl_f_mj} ditolak oleh Admin.", 'danger', 'tukar_shift.php');
                }
            }
            header("Location: {$redirectBase}&msg=tukar_reject");
            exit;
        }
    }
}

// Ambil semua pegawai Shift (kebal huruf besar/kecil, spasi, maupun role kosong) + Hitung per Unit
$pegawai_shift_all = [];
$jml_pusbangkar = 0;
$jml_poliklinik = 0;

$q_ps = mysqli_query($koneksi, "SELECT DISTINCT p.id_pegawai, p.nip, p.nama, p.tipe_kerja,
                                CASE WHEN LOWER(TRIM(p.unit_shift)) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END AS unit_shift,
                                j.nama_jabatan 
                                FROM pegawai p 
                                LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan 
                                LEFT JOIN jadwal_shift_pegawai jsp ON p.id_pegawai = jsp.id_pegawai AND jsp.tanggal LIKE '$bulan_pilih%'
                                WHERE (p.role IS NULL OR TRIM(p.role) = '' OR LOWER(TRIM(p.role)) = 'pegawai') 
                                  AND (LOWER(TRIM(p.tipe_kerja)) = 'shift' OR jsp.id IS NOT NULL)
                                ORDER BY p.nama ASC");
if ($q_ps) {
    while ($rp = mysqli_fetch_assoc($q_ps)) {
        $u = ($rp['unit_shift'] === 'Poliklinik') ? 'Poliklinik' : 'Pusbangkar';
        $rp['unit_shift'] = $u;
        if ($u === 'Poliklinik') {
            $jml_poliklinik++;
        } else {
            $jml_pusbangkar++;
        }
        $pegawai_shift_all[] = $rp;
    }
}

// Filter daftar pegawai shift sesuai tab unit yang dipilih
$pegawai_shift = array_values(array_filter($pegawai_shift_all, function ($item) use ($unit_pilih) {
    if ($unit_pilih === 'ALL') return true;
    return $item['unit_shift'] === $unit_pilih;
}));

// Ambil pegawai Reguler untuk opsi penambahan cepat ke jadwal Shift (kebal role kosong)
$pegawai_reguler = [];
$q_pr = mysqli_query($koneksi, "SELECT id_pegawai, nip, nama 
                                FROM pegawai 
                                WHERE (role IS NULL OR TRIM(role) = '' OR LOWER(TRIM(role)) = 'pegawai') 
                                  AND (tipe_kerja IS NULL OR LOWER(TRIM(tipe_kerja)) != 'shift') 
                                ORDER BY nama ASC");
if ($q_pr) {
    while ($rr = mysqli_fetch_assoc($q_pr)) {
        $pegawai_reguler[] = $rr;
    }
}

// Ambil seluruh plotting jadwal pada bulan terpilih
$map_jadwal = [];
$q_map = mysqli_query($koneksi, "SELECT * FROM jadwal_shift_pegawai WHERE tanggal LIKE '$bulan_pilih%'");
if ($q_map) {
    while ($rm = mysqli_fetch_assoc($q_map)) {
        $map_jadwal[$rm['id_pegawai']][$rm['tanggal']] = ((int)$rm['is_libur'] === 1) ? 'LIBUR' : (string)$rm['id_jam'];
    }
}

// Ambil pengajuan tukar shift Pending / Menunggu (difilter sesuai unit jika Admin Poliklinik / Admin Pusbangkar)
$and_tukar_pending_unit = ($unit_kunci_role !== null)
    ? " AND ((CASE WHEN LOWER(TRIM(COALESCE(p1.unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END) = '" . mysqli_real_escape_string($koneksi, $unit_kunci_role) . "'"
    . " OR (p2.id_pegawai IS NOT NULL AND (CASE WHEN LOWER(TRIM(COALESCE(p2.unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END) = '" . mysqli_real_escape_string($koneksi, $unit_kunci_role) . "'))"
    : "";
$q_tukar_pending = mysqli_query($koneksi, "SELECT pts.*, p1.nama AS nama_pengaju, p2.nama AS nama_rekan 
                                           FROM pengajuan_tukar_shift pts 
                                           INNER JOIN pegawai p1 ON pts.id_pengaju = p1.id_pegawai 
                                           INNER JOIN pegawai p2 ON COALESCE(NULLIF(pts.id_pengganti, 0), pts.id_rekan) = p2.id_pegawai 
                                           WHERE pts.status IN ('Pending','Menunggu'){$and_tukar_pending_unit}
                                           ORDER BY pts.tanggal_tukar ASC");

$nama_hari_id = ['Sun' => 'Min', 'Mon' => 'Sen', 'Tue' => 'Sel', 'Wed' => 'Rab', 'Thu' => 'Kam', 'Fri' => 'Jum', 'Sat' => 'Sab'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Master Jadwal Pegawai Shift - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body { background-color: #f4f6f9; }
        .matrix-wrapper { overflow-x: auto; overflow-y: auto; max-height: 72vh; position: relative; -webkit-overflow-scrolling: touch; touch-action: pan-x pan-y; }
        .matrix-table { border-collapse: separate; border-spacing: 0; }
        .matrix-table th, .matrix-table td { white-space: nowrap; font-size: 0.8rem; vertical-align: middle; padding: 5px 6px; border-right: 1px solid #dee2e6; border-bottom: 1px solid #dee2e6; }
        .matrix-table thead th { position: sticky; top: 0; z-index: 3; background-color: #f8f9fa; border-top: 1px solid #dee2e6; }
        .sticky-col-chk { position: sticky; left: 0; background: #fff; z-index: 2; min-width: 32px; text-align: center; }
        .sticky-col-no { position: sticky; left: 32px; background: #fff; z-index: 2; min-width: 36px; }
        .sticky-col-nama { position: sticky; left: 68px; background: #fff; z-index: 2; min-width: 245px; border-right: 2px solid #dee2e6 !important; }
        .matrix-table thead th.sticky-col-chk,
        .matrix-table thead th.sticky-col-no,
        .matrix-table thead th.sticky-col-nama { background: #f8f9fa; z-index: 5; }
        .no-freeze-cols .sticky-col-chk,
        .no-freeze-cols .sticky-col-no,
        .no-freeze-cols .sticky-col-nama { position: static !important; left: auto !important; z-index: auto !important; }
        .select-shift { min-width: 96px; font-size: 0.76rem; padding: 3px 5px; border-radius: 6px; font-weight: 600; cursor: pointer; }
        .bg-libur-cell { background-color: #fee2e2 !important; color: #b91c1c !important; border-color: #fca5a5 !important; }
        .bg-shift-cell { background-color: #e0f2fe !important; color: #0369a1 !important; border-color: #7dd3fc !important; }
        .weekend-head { background-color: #fff1f2 !important; color: #be123c; }
        .nav-unit-tabs .nav-link { font-weight: 600; color: #475569; border-radius: 10px; padding: 8px 16px; }
        .nav-unit-tabs .nav-link.active { background-color: #0d6efd; color: #fff; box-shadow: 0 3px 10px rgba(13, 110, 253, 0.25); }
        @media (max-width: 991.98px) {
            .sticky-col-chk { min-width: 28px; width: 28px; }
            .sticky-col-no { display: none; }
            .sticky-col-nama { left: 28px; min-width: 145px; max-width: 160px; }
            .sticky-col-nama .nama-peg-txt { max-width: 90px !important; font-size: 0.74rem; }
            .matrix-wrapper { max-height: 68vh; }
        }
        @media (orientation: landscape) and (max-height: 550px) {
            .matrix-wrapper { max-height: 78vh; }
        }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
                <div>
                    <h4 class="fw-bold mb-0">Master Jadwal &amp; Hari Libur Pegawai Shift</h4>
                    <small class="text-muted">SIAP PKTJ &bull; Penugasan jadwal kerja &amp; hari libur per tanggal selama 1 bulan penuh (Tanggal 1 s.d. <?= $jumlah_hari; ?>)</small>
                </div>
                <?php if (bolehAksesMenu($koneksi, 'master_absensi')): ?>
                <a href="master_absensi.php" class="btn btn-outline-primary btn-sm fw-semibold">
                    <i class="bi bi-clock me-1"></i> Kelola Master Jam Kerja
                </a>
                <?php endif; ?>
            </div>

            <?php
            if (isset($_GET['msg'])) {
                if ($_GET['msg'] === 'saved') echo '<div class="alert alert-success py-2">Jadwal kerja &amp; hari libur selama 1 bulan penuh berhasil disimpan dan disinkronkan ke portal pegawai!</div>';
                if ($_GET['msg'] === 'peg_added') echo '<div class="alert alert-success py-2">Pegawai berhasil ditambahkan ke daftar jadwal Shift (otomatis tersinkron di Data Pegawai).</div>';
                if ($_GET['msg'] === 'unit_moved') echo '<div class="alert alert-info py-2">Unit jadwal shift pegawai berhasil dipindahkan.</div>';
                if ($_GET['msg'] === 'bulk_moved') echo '<div class="alert alert-info py-2">Pegawai terpilih berhasil dipindahkan ke unit shift tujuan.</div>';
                if ($_GET['msg'] === 'peg_removed') echo '<div class="alert alert-info py-2">Status pegawai dikembalikan ke Reguler dan dikeluarkan dari jadwal Shift bulan ini.</div>';
                if ($_GET['msg'] === 'bulk_removed') echo '<div class="alert alert-info py-2">Pegawai terpilih berhasil dikembalikan ke Reguler (dikeluarkan dari Shift).</div>';
                if ($_GET['msg'] === 'tukar_ok') echo '<div class="alert alert-success py-2">Pengajuan tukar shift disetujui dan jadwal pegawai telah ditukar otomatis!</div>';
                if ($_GET['msg'] === 'tukar_reject') echo '<div class="alert alert-warning py-2">Pengajuan tukar shift ditolak.</div>';
                if ($_GET['msg'] === 'libur_saved') echo '<div class="alert alert-success py-2">Tanggal merah / hari libur berhasil ditambahkan dan otomatis menyesuaikan Rekap Absensi, BLU, &amp; Remunerasi!</div>';
                if ($_GET['msg'] === 'libur_deleted') echo '<div class="alert alert-info py-2">Tanggal merah berhasil dihapus.</div>';
                if ($_GET['msg'] === 'libur_synced') echo '<div class="alert alert-success py-2">Kalender Nasional &amp; Cuti Bersama berhasil disinkronkan!</div>';
            }
            ?>

            <!-- Tab Pembagian Unit Jadwal: Pusbangkar vs Poliklinik -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <ul class="nav nav-pills nav-unit-tabs gap-2">
                        <?php if ($unit_kunci_role === null || $unit_kunci_role === 'Pusbangkar'): ?>
                        <li class="nav-item">
                            <a class="nav-link <?= ($unit_pilih === 'Pusbangkar') ? 'active' : ''; ?>" href="master_jadwal.php?bulan=<?= urlencode($bulan_pilih); ?>&unit=Pusbangkar">
                                <i class="bi bi-building me-1"></i> Jadwal Pusbangkar
                                <span class="badge <?= ($unit_pilih === 'Pusbangkar') ? 'bg-light text-primary' : 'bg-secondary'; ?> ms-1"><?= $jml_pusbangkar; ?></span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if ($unit_kunci_role === null || $unit_kunci_role === 'Poliklinik'): ?>
                        <li class="nav-item">
                            <a class="nav-link <?= ($unit_pilih === 'Poliklinik') ? 'active' : ''; ?>" href="master_jadwal.php?bulan=<?= urlencode($bulan_pilih); ?>&unit=Poliklinik">
                                <i class="bi bi-hospital me-1"></i> Jadwal Poliklinik
                                <span class="badge <?= ($unit_pilih === 'Poliklinik') ? 'bg-light text-primary' : 'bg-secondary'; ?> ms-1"><?= $jml_poliklinik; ?></span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php if ($unit_kunci_role === null): ?>
                        <li class="nav-item">
                            <a class="nav-link <?= ($unit_pilih === 'ALL') ? 'active' : ''; ?>" href="master_jadwal.php?bulan=<?= urlencode($bulan_pilih); ?>&unit=ALL">
                                <i class="bi bi-people me-1"></i> Semua Shift
                                <span class="badge <?= ($unit_pilih === 'ALL') ? 'bg-light text-primary' : 'bg-secondary'; ?> ms-1"><?= count($pegawai_shift_all); ?></span>
                            </a>
                        </li>
                        <?php endif; ?>
                    </ul>
                    <small class="text-muted">
                        Tip perbaikan cepat: Klik badge <strong>Pusbangkar / Poliklinik</strong> untuk pindah unit, atau klik <strong>&times;</strong> untuk mengeluarkan dari Shift.
                    </small>
                </div>
            </div>

            <!-- Kelola Tanggal Merah / Hari Libur Nasional -->
            <?php
            $thn_aktif_mj = (int) substr($bulan_pilih, 0, 4);
            $cek_hl_mj_yr = @mysqli_query($koneksi, "SELECT 1 FROM hari_libur WHERE YEAR(tanggal)='$thn_aktif_mj' LIMIT 1");
            if ($cek_hl_mj_yr and mysqli_num_rows($cek_hl_mj_yr) == 0 and function_exists('sinkronKalenderNasional')) {
                sinkronKalenderNasional($koneksi, $thn_aktif_mj);
            }
            $bln_aktif_mj_esc = mysqli_real_escape_string($koneksi, $bulan_pilih);
            $q_hl_mj = mysqli_query($koneksi, "SELECT * FROM hari_libur WHERE tanggal LIKE '$bln_aktif_mj_esc%' ORDER BY tanggal ASC");
            ?>
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-header bg-white fw-bold py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span><i class="bi bi-calendar-x text-danger me-1"></i> Daftar Tanggal Merah / Hari Libur Nasional (<?= htmlspecialchars($bulan_pilih); ?>)</span>
                    <?php if ($unit_kunci_role === null): ?>
                    <form method="POST" class="d-inline">
                        <input type="hidden" name="bulan_ret" value="<?= htmlspecialchars($bulan_pilih); ?>">
                        <input type="hidden" name="unit_ret" value="<?= htmlspecialchars($unit_pilih); ?>">
                        <button type="submit" name="sinkron_nasional" class="btn btn-outline-danger btn-sm fw-semibold">
                            <i class="bi bi-arrow-repeat me-1"></i>Sinkronkan Kalender Nasional <?= $thn_aktif_mj; ?>
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
                <div class="card-body py-2">
                    <?php if ($unit_kunci_role === null): ?>
                    <form method="POST" class="row g-2 align-items-end mb-2">
                        <input type="hidden" name="bulan_ret" value="<?= htmlspecialchars($bulan_pilih); ?>">
                        <input type="hidden" name="unit_ret" value="<?= htmlspecialchars($unit_pilih); ?>">
                        <div class="col-6 col-md-3">
                            <label class="form-label small fw-semibold mb-1">Tanggal Merah</label>
                            <input type="date" name="tanggal_libur" class="form-control form-control-sm" value="<?= htmlspecialchars($bulan_pilih . '-01'); ?>" required>
                        </div>
                        <div class="col-6 col-md-6">
                            <label class="form-label small fw-semibold mb-1">Keterangan Libur</label>
                            <input type="text" name="keterangan_libur" class="form-control form-control-sm" placeholder="Contoh: Hari Raya / Cuti Bersama" required>
                        </div>
                        <div class="col-12 col-md-3">
                            <button type="submit" name="tambah_libur" class="btn btn-danger btn-sm w-100 fw-semibold">+ Tambah Tanggal Merah</button>
                        </div>
                    </form>
                    <?php endif; ?>
                    <?php if ($q_hl_mj && mysqli_num_rows($q_hl_mj) > 0): ?>
                        <div class="d-flex flex-wrap gap-2 pt-1">
                            <?php while ($hlm = mysqli_fetch_assoc($q_hl_mj)): ?>
                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-2 py-1 d-inline-flex align-items-center gap-2">
                                    <span><b><?= date('d/m/Y', strtotime($hlm['tanggal'])); ?></b>: <?= htmlspecialchars($hlm['keterangan']); ?></span>
                                    <?php if ($unit_kunci_role === null): ?>
                                    <a href="?bulan=<?= urlencode($bulan_pilih); ?>&unit=<?= urlencode($unit_pilih); ?>&hapus_libur=<?= (int)$hlm['id']; ?>" class="text-danger text-decoration-none fw-bold" onclick="return confirm('Hapus tanggal merah ini?')">&times;</a>
                                    <?php endif; ?>
                                </span>
                            <?php endwhile; ?>
                        </div>
                    <?php else: ?>
                        <small class="text-muted">Belum ada tanggal merah yang ditambahkan pada bulan <?= htmlspecialchars($bulan_pilih); ?>.</small>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Notifikasi Persetujuan Tukar Shift jika ada -->
            <?php if ($q_tukar_pending && mysqli_num_rows($q_tukar_pending) > 0): ?>
            <div class="card border-warning shadow-sm mb-3">
                <div class="card-header bg-warning bg-opacity-25 fw-bold py-2">
                    <i class="bi bi-arrow-left-right me-1"></i> Permohonan Tukar Shift Menunggu Persetujuan (<?= mysqli_num_rows($q_tukar_pending); ?>)
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Tanggal Tukar</th>
                                    <th>Pemohon</th>
                                    <th>Rekan Pengganti</th>
                                    <th>Alasan</th>
                                    <th class="text-end pe-3">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php while ($tk = mysqli_fetch_assoc($q_tukar_pending)):
                                    $tgl_cr_mj = !empty($tk['created_at']) ? substr((string)$tk['created_at'], 0, 10) : '';
                                    $is_sus_mj = ($tgl_cr_mj !== '' && $tk['tanggal_tukar'] < $tgl_cr_mj);
                                ?>
                                <tr>
                                    <td class="ps-3 fw-semibold">
                                        <?= date('d/m/Y', strtotime($tk['tanggal_tukar'])); ?>
                                        <?php if ($is_sus_mj): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle ms-1" style="font-size:10px;">Susulan</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= htmlspecialchars($tk['nama_pengaju']); ?></td>
                                    <td><?= htmlspecialchars($tk['nama_rekan']); ?></td>
                                    <td><small><?= htmlspecialchars($tk['alasan'] ?: '-'); ?></small></td>
                                    <td class="text-end pe-3">
                                        <a href="master_jadwal.php?bulan=<?= urlencode($bulan_pilih); ?>&unit=<?= urlencode($unit_pilih); ?>&aksi_tukar=setujui&id_tukar=<?= $tk['id_tukar']; ?>" class="btn btn-success btn-sm py-0 px-2" onclick="return confirm('Setujui penukaran shift ini?')">Setujui</a>
                                        <a href="master_jadwal.php?bulan=<?= urlencode($bulan_pilih); ?>&unit=<?= urlencode($unit_pilih); ?>&aksi_tukar=tolak&id_tukar=<?= $tk['id_tukar']; ?>" class="btn btn-danger btn-sm py-0 px-2" onclick="return confirm('Tolak permohonan ini?')">Tolak</a>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Filter Bulan, Tambah Pegawai ke Shift Unit, & Referensi Jam Shift -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-3">
                    <div class="row align-items-end g-3">
                        <div class="col-md-4">
                            <form method="GET">
                                <input type="hidden" name="unit" value="<?= htmlspecialchars($unit_pilih); ?>">
                                <label class="form-label fw-semibold small text-muted mb-1">
                                    <i class="bi bi-calendar3 me-1 text-primary"></i>Periode Bulan
                                </label>
                                <input type="month" name="bulan" class="form-control form-control-sm" value="<?= htmlspecialchars($bulan_pilih); ?>" onchange="this.form.submit()">
                            </form>
                        </div>
                        <div class="col-md-8">
                            <form method="POST">
                                <input type="hidden" name="bulan_aktif" value="<?= htmlspecialchars($bulan_pilih); ?>">
                                <input type="hidden" name="unit_aktif" value="<?= htmlspecialchars($unit_pilih); ?>">
                                <label class="form-label fw-semibold small text-muted mb-1">
                                    <i class="bi bi-person-plus me-1 text-primary"></i>Tambah Pegawai Reguler ke Jadwal Shift
                                </label>
                                <div class="d-flex flex-wrap flex-sm-nowrap gap-2">
                                    <select name="id_pegawai_baru" class="form-select form-select-sm" required>
                                        <option value="">-- Pilih Pegawai untuk Dimasukkan ke Shift --</option>
                                        <?php foreach ($pegawai_reguler as $pr): ?>
                                            <option value="<?= $pr['id_pegawai']; ?>"><?= htmlspecialchars($pr['nama']); ?> (<?= htmlspecialchars($pr['nip']); ?>)</option>
                                        <?php endforeach; ?>
                                    </select>
                                    <?php if ($unit_pilih === 'ALL'): ?>
                                        <select name="unit_target" class="form-select form-select-sm" style="max-width: 145px;">
                                            <option value="Pusbangkar">Pusbangkar</option>
                                            <option value="Poliklinik">Poliklinik</option>
                                        </select>
                                    <?php else: ?>
                                        <input type="hidden" name="unit_target" value="<?= htmlspecialchars($unit_pilih); ?>">
                                    <?php endif; ?>
                                    <button type="submit" name="tambah_pegawai_shift" class="btn btn-primary btn-sm text-nowrap px-3 fw-semibold">
                                        <i class="bi bi-plus-lg me-1"></i><?= ($unit_pilih === 'ALL') ? 'Tambah' : htmlspecialchars($unit_pilih); ?>
                                    </button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="border-top mt-3 pt-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <span class="small fw-semibold text-muted me-1">
                                <i class="bi bi-clock-history me-1 text-primary"></i>Referensi Jadwal Shift:
                            </span>
                            <?php foreach ($daftar_shift_tab as $sh): ?>
                                <?php
                                    $jm = $sh['jam_masuk_sen_kam'] ?? ($sh['jam_masuk_senin_kamis'] ?? ($sh['jam_masuk'] ?? '08:00'));
                                    $jp = $sh['jam_pulang_sen_kam'] ?? ($sh['jam_pulang_senin_kamis'] ?? ($sh['jam_pulang'] ?? '16:00'));
                                    $overnight = ($jp < $jm) ? ' (+1h)' : '';
                                ?>
                                <span class="badge rounded-pill bg-primary-subtle text-primary-emphasis border border-primary-subtle fw-medium px-2 py-1" style="font-size: 11.5px;">
                                    <?= htmlspecialchars($sh['nama_jadwal']); ?> <span class="opacity-75">(<?= substr($jm, 0, 5); ?>–<?= substr($jp, 0, 5) . $overnight; ?>)</span>
                                </span>
                            <?php endforeach; ?>
                            <span class="badge rounded-pill bg-danger-subtle text-danger border border-danger-subtle fw-semibold px-2 py-1" style="font-size: 11.5px;">
                                LIBUR
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabel Pengisian Jadwal Per Tanggal (Tanggal 1 s.d. 28/29/30/31) -->
            <form method="POST" id="formJadwalBulanan">
                <input type="hidden" name="bulan_aktif" value="<?= htmlspecialchars($bulan_pilih); ?>">
                <input type="hidden" name="unit_aktif" value="<?= htmlspecialchars($unit_pilih); ?>">
                <div class="card border-0 shadow-sm border-start border-warning border-4">
                    <div class="card-header bg-white py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <div>
                            <span class="fw-bold text-dark">
                                <i class="bi bi-calendar-week me-1 text-warning"></i>
                                Penugasan Jadwal <?= ($unit_pilih === 'ALL') ? 'Semua Shift' : 'Unit ' . htmlspecialchars($unit_pilih); ?>
                                &bull; <?= date('F Y', strtotime($bulan_pilih . '-01')); ?> (Tanggal 01 &ndash; <?= $jumlah_hari; ?>)
                            </span>
                            <small class="text-muted d-block">Pilih jadwal shift atau libur pada masing-masing tanggal, atau centang pegawai untuk memindahkan unit secara massal.</small>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <span id="statusAutoSaveJadwal" class="badge bg-success-subtle text-success border border-success-subtle py-2 px-2">
                                <i class="bi bi-cloud-check me-1"></i>Auto-Save Aktif
                            </span>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Mode Tampilan Jadwal">
                                <button type="button" class="btn btn-outline-primary active" id="btnModeMatriks" onclick="gantiModeTampilJadwal('matriks')">
                                    <i class="bi bi-table me-1"></i>Matriks
                                </button>
                                <button type="button" class="btn btn-outline-primary" id="btnModeHarian" onclick="gantiModeTampilJadwal('harian')">
                                    <i class="bi bi-calendar-day me-1"></i>Per Tanggal
                                </button>
                                <button type="button" class="btn btn-outline-primary" id="btnModePegawai" onclick="gantiModeTampilJadwal('pegawai')">
                                    <i class="bi bi-person-lines-fill me-1"></i>Per Pegawai
                                </button>
                            </div>
                            <button type="button" class="btn btn-outline-secondary btn-sm" id="btnToggleFreeze" onclick="toggleFreezeKolomNama()" title="Kunci atau lepas kolom nama saat geser tanggal di layar kecil">
                                <i class="bi bi-pin-angle me-1"></i><span>Lepas Kunci Nama</span>
                            </button>
                            <input type="text" id="cariPegawaiShift" class="form-control form-control-sm" style="width: 175px;" placeholder="Cari nama / NIP...">
                            <button type="submit" name="simpan_jadwal_bulanan" class="btn btn-warning text-dark btn-sm fw-bold px-3">
                                <i class="bi bi-save me-1"></i> Simpan Semua Jadwal Bulan Ini
                            </button>
                        </div>
                    </div>

                    <!-- Bar Aksi Massal (Otomatis muncul saat ada pegawai dicentang) -->
                    <div id="barAksiMassal" class="bg-primary-subtle border-bottom px-3 py-2 d-none align-items-center justify-content-between flex-wrap gap-2">
                        <span class="small fw-bold text-primary">
                            <i class="bi bi-check2-square me-1"></i> <span id="jumlahTerpilih">0</span> pegawai dipilih
                        </span>
                        <div class="d-flex gap-1 flex-wrap">
                            <?php if ($unit_pilih !== 'Poliklinik'): ?>
                            <button type="submit" name="aksi_massal" value="ke_poliklinik" class="btn btn-success btn-sm py-0 px-2" onclick="return confirm('Pindahkan pegawai terpilih ke unit Poliklinik?')">
                                <i class="bi bi-hospital me-1"></i> Pindah ke Poliklinik
                            </button>
                            <?php endif; ?>
                            <?php if ($unit_pilih !== 'Pusbangkar'): ?>
                            <button type="submit" name="aksi_massal" value="ke_pusbangkar" class="btn btn-primary btn-sm py-0 px-2" onclick="return confirm('Pindahkan pegawai terpilih ke unit Pusbangkar?')">
                                <i class="bi bi-building me-1"></i> Pindah ke Pusbangkar
                            </button>
                            <?php endif; ?>
                            <button type="submit" name="aksi_massal" value="ke_reguler" class="btn btn-outline-danger btn-sm py-0 px-2" onclick="return confirm('Keluarkan pegawai terpilih dari daftar Shift dan kembalikan ke Reguler?')">
                                <i class="bi bi-x-circle me-1"></i> Keluarkan dari Shift (Ke Reguler)
                            </button>
                        </div>
                    </div>

                    <div class="card-body p-0">
                        <?php if (count($pegawai_shift) === 0): ?>
                            <div class="p-4 text-center text-muted">
                                Belum ada pegawai shift pada unit <b><?= ($unit_pilih === 'ALL') ? 'Semua Shift' : htmlspecialchars($unit_pilih); ?></b>. Pilih pegawai pada dropdown <b>+ Tambah Pegawai ke Shift</b> di atas.
                            </div>
                        <?php else: ?>
                            <!-- Mode Ringkas Per Tanggal (Nyaman untuk HP Portrait & Landscape) -->
                            <div id="panelModeHarian" class="d-none p-3 bg-light">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                                    <div class="d-flex align-items-center gap-2">
                                        <label for="pilihTanggalMobile" class="fw-bold small mb-0 text-nowrap">Pilih Tanggal:</label>
                                        <select id="pilihTanggalMobile" class="form-select form-select-sm fw-semibold" style="width: auto;" onchange="renderModeHarian()">
                                            <?php for ($d = 1; $d <= $jumlah_hari; $d++):
                                                $tgl_opt = $bulan_pilih . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
                                                $eng_opt = date('D', strtotime($tgl_opt));
                                                $sel_opt = ($tgl_opt === date('Y-m-d')) ? 'selected' : '';
                                            ?>
                                                <option value="<?= $tgl_opt; ?>" <?= $sel_opt; ?>>
                                                    <?= str_pad($d, 2, '0', STR_PAD_LEFT); ?> <?= $nama_hari_id[$eng_opt]; ?> (<?= date('d/m/Y', strtotime($tgl_opt)); ?>)
                                                </option>
                                            <?php endfor; ?>
                                        </select>
                                    </div>
                                    <small class="text-muted">Perubahan otomatis tersimpan &amp; langsung sinkron ke Matriks.</small>
                                </div>
                                <div id="listKartuHarian" class="row g-2"></div>
                            </div>

                            <!-- Mode Ringkas Per Pegawai (1 Bulan Vertikal) -->
                            <div id="panelModePegawai" class="d-none p-3 bg-light">
                                <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                                    <div class="d-flex align-items-center gap-2">
                                        <label for="pilihPegawaiMobile" class="fw-bold small mb-0 text-nowrap">Pilih Pegawai:</label>
                                        <select id="pilihPegawaiMobile" class="form-select form-select-sm fw-semibold" style="max-width: 280px;" onchange="renderModePegawai()">
                                            <?php foreach ($pegawai_shift as $ps_m): ?>
                                                <option value="<?= (int)$ps_m['id_pegawai']; ?>"><?= htmlspecialchars($ps_m['nama']); ?> (<?= htmlspecialchars($ps_m['unit_shift']); ?>)</option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <small class="text-muted">Atur seluruh tanggal pegawai terpilih dalam 1 layar.</small>
                                </div>
                                <div id="listKartuPegawai" class="row g-2"></div>
                            </div>

                            <div class="matrix-wrapper" id="matrixWrapperShift">
                                <table class="table table-bordered table-hover matrix-table mb-0" id="tabelMatrixShift">
                                    <thead class="table-light">
                                        <tr>
                                            <th class="sticky-col-chk">
                                                <input type="checkbox" id="cekSemuaPegawai" class="form-check-input" title="Pilih semua pegawai">
                                            </th>
                                            <th class="sticky-col-no text-center">No</th>
                                            <th class="sticky-col-nama">Pegawai (<?= ($unit_pilih === 'ALL') ? 'Unit Shift' : htmlspecialchars($unit_pilih); ?>)</th>
                                            <?php for ($d = 1; $d <= $jumlah_hari; $d++): 
                                                $tgl_loop = $bulan_pilih . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
                                                $eng_day  = date('D', strtotime($tgl_loop));
                                                $is_wknd  = in_array($eng_day, ['Sat', 'Sun']);
                                            ?>
                                                <th class="text-center <?= $is_wknd ? 'weekend-head' : ''; ?>">
                                                    <div><?= str_pad($d, 2, '0', STR_PAD_LEFT); ?></div>
                                                    <small style="font-size: 10px;"><?= $nama_hari_id[$eng_day]; ?></small>
                                                </th>
                                            <?php endfor; ?>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($pegawai_shift as $idx => $ps): 
                                            $pid = $ps['id_pegawai'];
                                            $unit_row = $ps['unit_shift'];
                                            $unit_lawan = ($unit_row === 'Poliklinik') ? 'Pusbangkar' : 'Poliklinik';
                                            $shifts_row = $getShiftUntukUnit($unit_row);
                                        ?>
                                            <tr class="baris-pegawai-shift" data-search="<?= strtolower(htmlspecialchars($ps['nama'] . ' ' . $ps['nip'])); ?>">
                                                <td class="sticky-col-chk">
                                                    <input type="checkbox" name="pilih_pegawai[]" value="<?= $pid; ?>" class="form-check-input cek-item-pegawai">
                                                </td>
                                                <td class="sticky-col-no text-center fw-semibold"><?= $idx + 1; ?></td>
                                                <td class="sticky-col-nama">
                                                    <div class="d-flex justify-content-between align-items-center gap-1">
                                                        <div class="fw-bold text-truncate nama-peg-txt" style="max-width: 165px;" title="<?= htmlspecialchars($ps['nama']); ?>">
                                                            <?= htmlspecialchars($ps['nama']); ?>
                                                        </div>
                                                        <div class="d-flex align-items-center gap-1">
                                                            <a href="master_jadwal.php?bulan=<?= urlencode($bulan_pilih); ?>&unit=<?= urlencode($unit_pilih); ?>&pindah_unit=<?= urlencode($unit_lawan); ?>&id_peg=<?= $pid; ?>"
                                                               class="badge <?= ($unit_row === 'Poliklinik') ? 'bg-success' : 'bg-primary'; ?> text-decoration-none"
                                                               style="font-size: 9.5px;"
                                                               title="Salah unit? Klik untuk pindahkan ke unit <?= $unit_lawan; ?>"
                                                               onclick="return confirm('Pindahkan <?= htmlspecialchars(addslashes($ps['nama'])); ?> ke unit <?= $unit_lawan; ?>?')">
                                                                <?= htmlspecialchars($unit_row); ?>
                                                            </a>
                                                            <a href="master_jadwal.php?bulan=<?= urlencode($bulan_pilih); ?>&unit=<?= urlencode($unit_pilih); ?>&keluarkan_shift=<?= $pid; ?>"
                                                               class="text-danger text-decoration-none fw-bold"
                                                               title="Salah masuk shift? Kembalikan ke Jam Normal (Reguler)"
                                                               onclick="return confirm('Keluarkan pegawai ini dari jadwal Shift dan kembalikan ke tipe Jam Normal (Reguler)?')">&times;</a>
                                                        </div>
                                                    </div>
                                                    <div class="d-flex justify-content-between align-items-center mt-1">
                                                        <small class="text-muted" style="font-size: 11px;"><?= htmlspecialchars($ps['nip']); ?></small>
                                                        <select class="form-select form-select-sm py-0 px-1" style="width: auto; font-size: 10px;" onchange="isiSatuBaris(<?= $pid; ?>, this.value); this.value='';" title="Isi cepat 1 bulan untuk pegawai ini">
                                                            <option value="">Isi 1 Bln...</option>
                                                            <?php foreach ($shifts_row as $sh): ?>
                                                                <option value="<?= $sh['id_jam']; ?>">Semua <?= htmlspecialchars($sh['nama_jadwal']); ?></option>
                                                            <?php endforeach; ?>
                                                            <option value="LIBUR">Semua LIBUR</option>
                                                            <option value="CLEAR">Kosongkan</option>
                                                        </select>
                                                    </div>
                                                </td>
                                                <?php for ($d = 1; $d <= $jumlah_hari; $d++): 
                                                    $tgl_loop = $bulan_pilih . '-' . str_pad($d, 2, '0', STR_PAD_LEFT);
                                                    $val_cur  = $map_jadwal[$pid][$tgl_loop] ?? '';
                                                    $cls_cell = ($val_cur === 'LIBUR') ? 'bg-libur-cell' : (($val_cur !== '') ? 'bg-shift-cell' : '');
                                                ?>
                                                    <td class="p-1">
                                                        <select name="jadwal[<?= $pid; ?>][<?= $tgl_loop; ?>]" data-pegawai="<?= $pid; ?>" data-tanggal="<?= $tgl_loop; ?>" class="form-select form-select-sm select-shift <?= $cls_cell; ?>" onchange="ubahJadwalSel(this)">
                                                            <option value="">- Default -</option>
                                                            <?php foreach ($shifts_row as $sh): ?>
                                                                <option value="<?= $sh['id_jam']; ?>" <?= ($val_cur === (string)$sh['id_jam']) ? 'selected' : ''; ?>>
                                                                    <?= htmlspecialchars($sh['nama_jadwal']); ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                            <?php if ($val_cur !== '' && $val_cur !== 'LIBUR' && !isset($shifts_row[$val_cur]) && isset($daftar_shift[$val_cur])): ?>
                                                                <option value="<?= $val_cur; ?>" selected><?= htmlspecialchars($daftar_shift[$val_cur]['nama_jadwal']); ?></option>
                                                            <?php endif; ?>
                                                            <option value="LIBUR" <?= ($val_cur === 'LIBUR') ? 'selected' : ''; ?>>LIBUR</option>
                                                        </select>
                                                    </td>
                                                <?php endfor; ?>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function warnaiSel(el) {
    el.classList.remove('bg-libur-cell', 'bg-shift-cell');
    if (el.value === 'LIBUR') {
        el.classList.add('bg-libur-cell');
    } else if (el.value !== '') {
        el.classList.add('bg-shift-cell');
    }
}

function setStatusAutoSave(mode, teks) {
    const el = document.getElementById('statusAutoSaveJadwal');
    if (!el) return;
    el.className = 'badge py-2 px-2 border ';
    if (mode === 'saving') {
        el.className += 'bg-warning-subtle text-warning-emphasis border-warning-subtle';
        el.innerHTML = '<i class="bi bi-arrow-repeat me-1"></i>' + teks;
    } else if (mode === 'error') {
        el.className += 'bg-danger-subtle text-danger border-danger-subtle';
        el.innerHTML = '<i class="bi bi-exclamation-triangle me-1"></i>' + teks;
    } else {
        el.className += 'bg-success-subtle text-success border-success-subtle';
        el.innerHTML = '<i class="bi bi-cloud-check me-1"></i>' + teks;
    }
}

function kirimAutoSave(formData) {
    setStatusAutoSave('saving', 'Menyimpan...');
    formData.append('ajax_autosave_jadwal', '1');
    fetch('master_jadwal.php', { method: 'POST', body: formData })
        .then(r => r.json())
        .then(d => {
            if (d && d.ok) {
                setStatusAutoSave('ok', 'Tersimpan otomatis (' + d.waktu + ')');
            } else {
                setStatusAutoSave('error', 'Gagal auto-save');
            }
        })
        .catch(() => setStatusAutoSave('error', 'Koneksi terganggu'));
}

function ubahJadwalSel(el) {
    warnaiSel(el);
    const pid = el.getAttribute('data-pegawai');
    const tgl = el.getAttribute('data-tanggal');
    if (!pid || !tgl) return;
    const fd = new FormData();
    fd.append('id_pegawai', pid);
    fd.append('tanggal', tgl);
    fd.append('nilai', el.value);
    kirimAutoSave(fd);
}

function isiSatuBaris(idPegawai, nilai) {
    if (!nilai) return;
    const valTarget = (nilai === 'CLEAR') ? '' : nilai;
    const items = [];
    document.querySelectorAll('select.select-shift[data-pegawai="' + idPegawai + '"]').forEach(sel => {
        sel.value = valTarget;
        warnaiSel(sel);
        const tgl = sel.getAttribute('data-tanggal');
        if (tgl) items.push({ tanggal: tgl, nilai: valTarget });
    });
    if (items.length > 0) {
        const fd = new FormData();
        fd.append('id_pegawai', idPegawai);
        fd.append('items', JSON.stringify(items));
        kirimAutoSave(fd);
    }
}

// Pencarian cepat nama / NIP di tabel Master Jadwal
const inputCariShift = document.getElementById('cariPegawaiShift');
if (inputCariShift) {
    inputCariShift.addEventListener('input', function () {
        const q = this.value.toLowerCase().trim();
        document.querySelectorAll('.baris-pegawai-shift').forEach(tr => {
            const cocok = tr.getAttribute('data-search').includes(q);
            tr.style.display = cocok ? '' : 'none';
        });
        if (!document.getElementById('panelModeHarian')?.classList.contains('d-none')) {
            renderModeHarian();
        }
    });
}

let modeTampilAktif = 'matriks';
function gantiModeTampilJadwal(mode) {
    modeTampilAktif = mode;
    const wMat = document.getElementById('matrixWrapperShift');
    const pHar = document.getElementById('panelModeHarian');
    const pPeg = document.getElementById('panelModePegawai');
    const bFrz = document.getElementById('btnToggleFreeze');
    ['btnModeMatriks', 'btnModeHarian', 'btnModePegawai'].forEach(id => {
        document.getElementById(id)?.classList.remove('active');
    });
    if (wMat) wMat.classList.toggle('d-none', mode !== 'matriks');
    if (pHar) pHar.classList.toggle('d-none', mode !== 'harian');
    if (pPeg) pPeg.classList.toggle('d-none', mode !== 'pegawai');
    if (bFrz) bFrz.classList.toggle('d-none', mode !== 'matriks');

    if (mode === 'harian') {
        document.getElementById('btnModeHarian')?.classList.add('active');
        renderModeHarian();
    } else if (mode === 'pegawai') {
        document.getElementById('btnModePegawai')?.classList.add('active');
        renderModePegawai();
    } else {
        document.getElementById('btnModeMatriks')?.classList.add('active');
    }
}

function toggleFreezeKolomNama() {
    const wMat = document.getElementById('matrixWrapperShift');
    const btn = document.getElementById('btnToggleFreeze');
    if (!wMat || !btn) return;
    const dilepas = wMat.classList.toggle('no-freeze-cols');
    btn.querySelector('span').textContent = dilepas ? 'Kunci Kolom Nama' : 'Lepas Kunci Nama';
    btn.classList.toggle('btn-secondary', dilepas);
    btn.classList.toggle('btn-outline-secondary', !dilepas);
}

function buatSelectSinkronMobile(selAsli, labelTeks, subTeks) {
    const col = document.createElement('div');
    col.className = 'col-12 col-sm-6 col-lg-4';
    const card = document.createElement('div');
    card.className = 'card border-0 shadow-sm h-100';
    const body = document.createElement('div');
    body.className = 'card-body p-2 d-flex justify-content-between align-items-center gap-2';

    const info = document.createElement('div');
    info.style.minWidth = '0';
    const judul = document.createElement('div');
    judul.className = 'fw-bold small text-truncate';
    judul.textContent = labelTeks;
    const sub = document.createElement('div');
    sub.className = 'text-muted';
    sub.style.fontSize = '11px';
    sub.textContent = subTeks;
    info.appendChild(judul);
    info.appendChild(sub);

    const clone = selAsli.cloneNode(true);
    clone.removeAttribute('name');
    clone.className = 'form-select form-select-sm fw-semibold';
    clone.style.width = 'auto';
    clone.style.minWidth = '125px';
    clone.value = selAsli.value;
    warnaiSel(clone);
    clone.addEventListener('change', () => {
        selAsli.value = clone.value;
        warnaiSel(clone);
        ubahJadwalSel(selAsli);
    });

    body.appendChild(info);
    body.appendChild(clone);
    card.appendChild(body);
    col.appendChild(card);
    return col;
}

function renderModeHarian() {
    const tgl = document.getElementById('pilihTanggalMobile')?.value;
    const box = document.getElementById('listKartuHarian');
    if (!tgl || !box) return;
    box.innerHTML = '';
    const q = (document.getElementById('cariPegawaiShift')?.value || '').toLowerCase().trim();
    document.querySelectorAll('.baris-pegawai-shift').forEach(tr => {
        if (q && !(tr.getAttribute('data-search') || '').includes(q)) return;
        const nama = tr.querySelector('.nama-peg-txt')?.textContent?.trim() || 'Pegawai';
        const nip  = tr.querySelector('.sticky-col-nama small.text-muted')?.textContent?.trim() || '';
        const sel  = tr.querySelector('select.select-shift[data-tanggal="' + tgl + '"]');
        if (sel) box.appendChild(buatSelectSinkronMobile(sel, nama, nip));
    });
}

function renderModePegawai() {
    const pid = document.getElementById('pilihPegawaiMobile')?.value;
    const box = document.getElementById('listKartuPegawai');
    if (!pid || !box) return;
    box.innerHTML = '';
    document.querySelectorAll('select.select-shift[data-pegawai="' + pid + '"]').forEach(sel => {
        const tgl = sel.getAttribute('data-tanggal') || '';
        const dt = new Date(tgl + 'T00:00:00');
        const hari = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'][dt.getDay()] || '';
        const tglFmt = tgl.split('-').reverse().join('/');
        box.appendChild(buatSelectSinkronMobile(sel, tglFmt, hari));
    });
}

// Otomatis pilih mode Per Tanggal saat dibuka pertama kali di layar HP (< 768px)
document.addEventListener('DOMContentLoaded', () => {
    if (window.innerWidth < 768 && document.getElementById('panelModeHarian')) {
        gantiModeTampilJadwal('harian');
    }
});

// Kontrol checkbox & bar aksi massal
const cekSemua = document.getElementById('cekSemuaPegawai');
const barMassal = document.getElementById('barAksiMassal');
const spanJml = document.getElementById('jumlahTerpilih');

function perbaruiBarMassal() {
    const terpilih = document.querySelectorAll('.cek-item-pegawai:checked').length;
    if (spanJml) spanJml.textContent = terpilih;
    if (barMassal) {
        if (terpilih > 0) {
            barMassal.classList.remove('d-none');
            barMassal.classList.add('d-flex');
        } else {
            barMassal.classList.add('d-none');
            barMassal.classList.remove('d-flex');
        }
    }
}

if (cekSemua) {
    cekSemua.addEventListener('change', function () {
        document.querySelectorAll('.baris-pegawai-shift').forEach(tr => {
            if (tr.style.display !== 'none') {
                const cb = tr.querySelector('.cek-item-pegawai');
                if (cb) cb.checked = cekSemua.checked;
            }
        });
        perbaruiBarMassal();
    });
}

document.querySelectorAll('.cek-item-pegawai').forEach(cb => {
    cb.addEventListener('change', perbaruiBarMassal);
});
</script>
</body>
</html>