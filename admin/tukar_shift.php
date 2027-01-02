<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'tukar_shift');

date_default_timezone_set('Asia/Jakarta');

// Pastikan tabel & seluruh kolom pendukung tersedia serta tersinkron otomatis (migrasi aman cPanel)
$cek_col_unit_ts = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pegawai` LIKE 'unit_shift'");
if ($cek_col_unit_ts && mysqli_num_rows($cek_col_unit_ts) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `pegawai` ADD COLUMN `unit_shift` VARCHAR(30) NOT NULL DEFAULT 'Pusbangkar'");
}
@mysqli_query($koneksi, "UPDATE `pegawai` p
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
@mysqli_query($koneksi, "UPDATE `pegawai` SET `unit_shift` = 'Pusbangkar' WHERE `unit_shift` IS NULL OR TRIM(`unit_shift`) = ''");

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

$cols_pts_adm = [];
$q_cols_pts_adm = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pengajuan_tukar_shift`");
if ($q_cols_pts_adm) {
    while ($rcp = mysqli_fetch_assoc($q_cols_pts_adm)) {
        $cols_pts_adm[$rcp['Field']] = $rcp;
    }
}
if (!isset($cols_pts_adm['id_pengganti'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_pengganti` INT NOT NULL DEFAULT 0 AFTER `id_pengaju`");
} elseif (($cols_pts_adm['id_pengganti']['Default'] ?? null) === null && strtoupper((string)($cols_pts_adm['id_pengganti']['Null'] ?? '')) === 'NO') {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` MODIFY COLUMN `id_pengganti` INT NOT NULL DEFAULT 0");
}
if (!isset($cols_pts_adm['id_rekan'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_rekan` INT NOT NULL DEFAULT 0 AFTER `id_pengganti`");
} elseif (($cols_pts_adm['id_rekan']['Default'] ?? null) === null && strtoupper((string)($cols_pts_adm['id_rekan']['Null'] ?? '')) === 'NO') {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` MODIFY COLUMN `id_rekan` INT NOT NULL DEFAULT 0");
}
if (!isset($cols_pts_adm['id_jam_pengaju_baru'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_jam_pengaju_baru` INT DEFAULT NULL");
}
if (!isset($cols_pts_adm['id_jam_pengganti_baru'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_jam_pengganti_baru` INT DEFAULT NULL");
}
if (!isset($cols_pts_adm['catatan_admin'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `catatan_admin` VARCHAR(255) DEFAULT NULL");
}
if (!isset($cols_pts_adm['created_at'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP");
}
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_pengganti` = `id_rekan` WHERE (`id_pengganti` IS NULL OR `id_pengganti` = 0) AND `id_rekan` > 0");
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_rekan` = `id_pengganti` WHERE (`id_rekan` IS NULL OR `id_rekan` = 0) AND `id_pengganti` > 0");
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `status` = 'Menunggu' WHERE `status` = 'Pending' OR `status` IS NULL OR TRIM(`status`) = ''");
// Bersihkan baris yatim / dummy lama yang ID pegawainya sudah tidak ada di tabel pegawai (contoh: Pegawai #4)
@mysqli_query($koneksi, "DELETE t FROM `pengajuan_tukar_shift` t
    LEFT JOIN `pegawai` p1 ON t.id_pengaju = p1.id_pegawai
    LEFT JOIN `pegawai` p2 ON COALESCE(NULLIF(t.id_pengganti, 0), t.id_rekan) = p2.id_pegawai
    WHERE p1.id_pegawai IS NULL OR p2.id_pegawai IS NULL");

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
    UNIQUE KEY `unik_peg_tgl` (`id_pegawai`, `tanggal`)
)");
$cek_col_ket_jls = @mysqli_query($koneksi, "SHOW COLUMNS FROM `jadwal_libur_shift` LIKE 'keterangan'");
if ($cek_col_ket_jls && mysqli_num_rows($cek_col_ket_jls) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `jadwal_libur_shift` ADD COLUMN `keterangan` VARCHAR(100) DEFAULT 'Libur Shift'");
}

// Helper menerapkan jadwal shift baru ke tabel jadwal_shift_pegawai, jadwal_libur_shift & sinkronkan status_waktu di absensi
function terapkanJadwalShift($koneksi, $id_peg, $tgl, $id_jam_baru) {
    $id_peg = (int)$id_peg;
    $tgl_e  = mysqli_real_escape_string($koneksi, (string)$tgl);
    if ($id_jam_baru <= 0) {
        mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$id_peg', '$tgl_e', NULL, 1)");
        mysqli_query($koneksi, "REPLACE INTO jadwal_libur_shift (id_pegawai, tanggal, keterangan) VALUES ('$id_peg', '$tgl_e', 'Libur (Tukar Shift)')");
    } else {
        $id_j = (int)$id_jam_baru;
        mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$id_peg', '$tgl_e', '$id_j', 0)");
        mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$id_peg' AND tanggal='$tgl_e'");
        $q_jk_s = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE id_jam='$id_j' LIMIT 1");
        $r_jk_s = ($q_jk_s && mysqli_num_rows($q_jk_s) > 0) ? mysqli_fetch_assoc($q_jk_s) : null;
        $q_ab_s = @mysqli_query($koneksi, "SELECT id_absensi, jam_masuk, status_kerja FROM absensi WHERE id_pegawai='$id_peg' AND tanggal='$tgl_e' LIMIT 1");
        $r_ab_s = ($q_ab_s && mysqli_num_rows($q_ab_s) > 0) ? mysqli_fetch_assoc($q_ab_s) : null;
        if ($r_jk_s && $r_ab_s) {
            $upd_s = [];
            $cek_cj = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'id_jam'");
            if ($cek_cj && mysqli_num_rows($cek_cj) > 0) $upd_s[] = "id_jam='$id_j'";
            if (!empty($r_ab_s['jam_masuk']) && strtoupper(trim((string)($r_ab_s['status_kerja'] ?? 'WFO'))) === 'WFO') {
                $is_jum = (date('D', strtotime($tgl_e)) === 'Fri');
                $jm_sk  = $r_jk_s['jam_masuk_sen_kam'] ?? ($r_jk_s['jam_masuk_senin_kamis'] ?? ($r_jk_s['jam_masuk'] ?? '07:30:00'));
                $jm_tgt = ($is_jum && !empty($r_jk_s['jam_masuk_jumat'])) ? $r_jk_s['jam_masuk_jumat'] : $jm_sk;
                $tol_m  = (int)($r_jk_s['toleransi_telat'] ?? ($r_jk_s['toleransi'] ?? 0));
                $sw_new = (strtotime($r_ab_s['jam_masuk']) > (strtotime($jm_tgt) + $tol_m * 60)) ? 'Terlambat' : 'Tepat Waktu';
                $upd_s[] = "status_waktu='$sw_new'";
            }
            if (!empty($upd_s)) {
                @mysqli_query($koneksi, "UPDATE absensi SET " . implode(', ', $upd_s) . " WHERE id_absensi='" . (int)$r_ab_s['id_absensi'] . "'");
            }
        }
    }
}

$unit_kunci_ts = function_exists('getUnitShiftKhususRole') ? getUnitShiftKhususRole($koneksi) : null;
$expr_u_p1 = "(CASE WHEN LOWER(TRIM(COALESCE(p1.unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END)";
$expr_u_p2 = "(CASE WHEN LOWER(TRIM(COALESCE(p2.unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END)";
$unit_kunci_esc = ($unit_kunci_ts !== null) ? mysqli_real_escape_string($koneksi, $unit_kunci_ts) : '';
$where_unit_ts = ($unit_kunci_ts !== null)
    ? "WHERE ($expr_u_p1 = '$unit_kunci_esc' OR $expr_u_p2 = '$unit_kunci_esc')"
    : "";

// Helper mengambil jadwal shift pegawai pada tanggal tertentu (untuk input manual Admin)
function getJadwalTanggalAdmin($koneksi, int $pid, string $tgl): array {
    $tgl_e = mysqli_real_escape_string($koneksi, $tgl);
    $q = mysqli_query($koneksi, "SELECT jsp.is_libur, jsp.id_jam, jk.nama_jadwal
                                 FROM jadwal_shift_pegawai jsp
                                 LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam
                                 WHERE jsp.id_pegawai='$pid' AND jsp.tanggal='$tgl_e' LIMIT 1");
    if ($q && mysqli_num_rows($q) > 0) {
        $d = mysqli_fetch_assoc($q);
        if ((int)$d['is_libur'] === 1) return ['id_jam' => 0, 'label' => 'Libur Shift'];
        return ['id_jam' => (int)$d['id_jam'], 'label' => $d['nama_jadwal'] ?? 'Shift Terjadwal'];
    }
    $q_lib = mysqli_query($koneksi, "SELECT id FROM jadwal_libur_shift WHERE id_pegawai='$pid' AND tanggal='$tgl_e' LIMIT 1");
    if ($q_lib && mysqli_num_rows($q_lib) > 0) {
        return ['id_jam' => 0, 'label' => 'Libur Shift'];
    }
    $qp_u = mysqli_query($koneksi, "SELECT unit_shift FROM pegawai WHERE id_pegawai='$pid' LIMIT 1");
    $rp_u = $qp_u ? mysqli_fetch_assoc($qp_u) : null;
    $u_peg = (strtolower(trim((string)($rp_u['unit_shift'] ?? ''))) === 'poliklinik') ? 'Poliklinik' : 'Pusbangkar';
    $q_def = @mysqli_query($koneksi, "SELECT id_jam, nama_jadwal FROM jam_kerja WHERE kategori='Shift' AND (unit_shift='$u_peg' OR unit_shift='Semua' OR unit_shift='' OR unit_shift IS NULL) ORDER BY (unit_shift='$u_peg') DESC, id_jam ASC LIMIT 1");
    if ($q_def && $dd = mysqli_fetch_assoc($q_def)) {
        return ['id_jam' => (int)$dd['id_jam'], 'label' => $dd['nama_jadwal']];
    }
    return ['id_jam' => 0, 'label' => 'Libur Shift'];
}

// Proses Input & Setujui Langsung Tukar Shift oleh Admin (jika pegawai melapor via WA / pengajuan sebelumnya sebelum update)
if (isset($_POST['tambah_tukar_admin'])) {
    $p1_adm   = (int)($_POST['id_pengaju_adm'] ?? 0);
    $p2_adm   = (int)($_POST['id_pengganti_adm'] ?? 0);
    $tgl_adm  = mysqli_real_escape_string($koneksi, trim($_POST['tanggal_tukar_adm'] ?? ''));
    $als_adm  = mysqli_real_escape_string($koneksi, trim($_POST['alasan_adm'] ?? 'Tukar jadwal shift'));
    $langsung = (($_POST['langsung_acc'] ?? '1') === '1');

    if ($p1_adm > 0 && $p2_adm > 0 && $p1_adm !== $p2_adm && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_adm)) {
        $boleh_adm = true;
        if ($unit_kunci_ts !== null) {
            $q_cu_adm = mysqli_query($koneksi, "SELECT COUNT(*) AS jml FROM pegawai p1 WHERE p1.id_pegawai IN ('$p1_adm','$p2_adm') AND $expr_u_p1 = '$unit_kunci_esc'");
            $r_cu_adm = $q_cu_adm ? mysqli_fetch_assoc($q_cu_adm) : null;
            if ((int)($r_cu_adm['jml'] ?? 0) < 2) $boleh_adm = false;
        }
        if ($boleh_adm) {
            $jd1 = getJadwalTanggalAdmin($koneksi, $p1_adm, $tgl_adm);
            $jd2 = getJadwalTanggalAdmin($koneksi, $p2_adm, $tgl_adm);
            $j1_baru = (int)$jd2['id_jam'];
            $j2_baru = (int)$jd1['id_jam'];
            $st_awal = $langsung ? 'Disetujui' : 'Menunggu';
            mysqli_query($koneksi, "INSERT INTO pengajuan_tukar_shift (id_pengaju, id_pengganti, id_rekan, tanggal_tukar, id_jam_pengaju_baru, id_jam_pengganti_baru, alasan, status, catatan_admin)
                                    VALUES ('$p1_adm', '$p2_adm', '$p2_adm', '$tgl_adm', '$j1_baru', '$j2_baru', '$als_adm', '$st_awal', 'Dicatat oleh Admin')");
            $id_baru_ts = (int)mysqli_insert_id($koneksi);
            if ($langsung) {
                terapkanJadwalShift($koneksi, $p1_adm, $tgl_adm, $j1_baru);
                terapkanJadwalShift($koneksi, $p2_adm, $tgl_adm, $j2_baru);
                include_once '../config/apel_upacara_helper.php';
                $set_au_ts1 = getPengaturanApelUpacara($koneksi);
                $per_ts1    = substr($tgl_adm, 0, 7);
                sinkronApelPegawaiKeRemunerasi($koneksi, $p1_adm, $per_ts1, $set_au_ts1['metode_absen']);
                sinkronApelPegawaiKeRemunerasi($koneksi, $p2_adm, $per_ts1, $set_au_ts1['metode_absen']);
                include_once '../config/notifikasi_pegawai.php';
                siapkanTabelNotifikasiPegawai($koneksi);
                $tgl_f_adm = date('d/m/Y', strtotime($tgl_adm));
                foreach ([$p1_adm, $p2_adm] as $idp_n) {
                    tambahNotifJikaBelumAda($koneksi, $idp_n, "tukar_{$id_baru_ts}_Disetujui", "Tukar Shift Disetujui ✓", "Pertukaran jadwal shift tanggal {$tgl_f_adm} telah dicatat & disetujui Admin.", 'success', 'tukar_shift.php');
                }
                header("Location: tukar_shift.php?msg=approved");
                exit;
            }
            header("Location: tukar_shift.php?msg=added");
            exit;
        }
    }
}

// Proses Persetujuan / Penolakan Admin (terkunci sesuai hak unit jika Admin Poliklinik / Admin Pusbangkar)
if (isset($_POST['proses_tukar'])) {
    $id_tukar = (int) ($_POST['id_tukar'] ?? 0);
    $aksi     = $_POST['aksi_keputusan'] ?? '';
    $catatan  = mysqli_real_escape_string($koneksi, trim($_POST['catatan_admin'] ?? ''));
    $and_unit_post = ($unit_kunci_ts !== null)
        ? " AND ($expr_u_p1 = '$unit_kunci_esc' OR $expr_u_p2 = '$unit_kunci_esc')"
        : "";

    $q_tk = mysqli_query($koneksi, "SELECT t.* FROM pengajuan_tukar_shift t
                                    INNER JOIN pegawai p1 ON t.id_pengaju = p1.id_pegawai
                                    INNER JOIN pegawai p2 ON COALESCE(NULLIF(t.id_pengganti, 0), t.id_rekan) = p2.id_pegawai
                                    WHERE t.id_tukar='$id_tukar' AND t.status IN ('Menunggu','Pending'){$and_unit_post}");
    if ($q_tk and $dt = mysqli_fetch_assoc($q_tk)) {
        $tgl   = $dt['tanggal_tukar'];
        $p1    = (int) $dt['id_pengaju'];
        $p2    = (int) (!empty($dt['id_pengganti']) ? $dt['id_pengganti'] : ($dt['id_rekan'] ?? 0));
        $tgl_f = date('d/m/Y', strtotime($tgl));
        $cat_r = trim($_POST['catatan_admin'] ?? '');
        $cat_t = ($cat_r !== '') ? " Catatan Admin: {$cat_r}." : "";
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        if ($aksi === 'Disetujui') {
            $jam1 = ($dt['id_jam_pengaju_baru'] !== null) ? (int)$dt['id_jam_pengaju_baru'] : null;
            $jam2 = ($dt['id_jam_pengganti_baru'] !== null) ? (int)$dt['id_jam_pengganti_baru'] : null;

            // Fallback ambil dari jadwal_shift_pegawai jika kolom id_jam_*_baru kosong
            if ($jam1 === null || $jam2 === null) {
                $tgl_e = mysqli_real_escape_string($koneksi, $tgl);
                $j_p1 = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT id_jam, is_libur FROM jadwal_shift_pegawai WHERE id_pegawai='$p1' AND tanggal='$tgl_e' LIMIT 1"));
                $j_p2 = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT id_jam, is_libur FROM jadwal_shift_pegawai WHERE id_pegawai='$p2' AND tanggal='$tgl_e' LIMIT 1"));
                if ($jam1 === null) $jam1 = ($j_p2 && (int)($j_p2['is_libur'] ?? 0) === 0) ? (int)$j_p2['id_jam'] : 0;
                if ($jam2 === null) $jam2 = ($j_p1 && (int)($j_p1['is_libur'] ?? 0) === 0) ? (int)$j_p1['id_jam'] : 0;
            }

            // Tukar jadwal kedua pegawai di database
            terapkanJadwalShift($koneksi, $p1, $tgl, (int)$jam1);
            if ($p2 > 0) {
                terapkanJadwalShift($koneksi, $p2, $tgl, (int)$jam2);
            }
            include_once '../config/apel_upacara_helper.php';
            $set_au_ts2 = getPengaturanApelUpacara($koneksi);
            $per_ts2    = substr($tgl, 0, 7);
            sinkronApelPegawaiKeRemunerasi($koneksi, $p1, $per_ts2, $set_au_ts2['metode_absen']);
            if ($p2 > 0) {
                sinkronApelPegawaiKeRemunerasi($koneksi, $p2, $per_ts2, $set_au_ts2['metode_absen']);
            }

            mysqli_query($koneksi, "UPDATE pengajuan_tukar_shift SET status='Disetujui', catatan_admin='$catatan' WHERE id_tukar='$id_tukar'");
            foreach (array_unique([$p1, $p2]) as $idp_ts) {
                if ($idp_ts > 0) {
                    tambahNotifJikaBelumAda(
                        $koneksi,
                        $idp_ts,
                        "tukar_{$id_tukar}_Disetujui",
                        "Tukar Shift Disetujui ✓",
                        "Pengajuan tukar shift tanggal {$tgl_f} telah disetujui Admin. Jadwal shift Anda otomatis diperbarui.{$cat_t}",
                        'success',
                        'tukar_shift.php'
                    );
                }
            }
            header("Location: tukar_shift.php?msg=approved");
            exit;
        } elseif ($aksi === 'Ditolak') {
            mysqli_query($koneksi, "UPDATE pengajuan_tukar_shift SET status='Ditolak', catatan_admin='$catatan' WHERE id_tukar='$id_tukar'");
            foreach (array_unique([$p1, $p2]) as $idp_ts) {
                if ($idp_ts > 0) {
                    tambahNotifJikaBelumAda(
                        $koneksi,
                        $idp_ts,
                        "tukar_{$id_tukar}_Ditolak",
                        "Tukar Shift Ditolak",
                        "Pengajuan tukar shift tanggal {$tgl_f} ditolak oleh Admin.{$cat_t}",
                        'danger',
                        'tukar_shift.php'
                    );
                }
            }
            header("Location: tukar_shift.php?msg=rejected");
            exit;
        }
    }
}

$daftar_pengajuan = mysqli_query($koneksi, "SELECT t.*, p1.nama AS nama_pengaju, p1.nip AS nip_pengaju,
                                            p2.nama AS nama_pengganti, p2.nip AS nip_pengganti,
                                            jk1.nama_jadwal AS shift_p1_baru, jk2.nama_jadwal AS shift_p2_baru
                                            FROM pengajuan_tukar_shift t
                                            INNER JOIN pegawai p1 ON t.id_pengaju = p1.id_pegawai
                                            INNER JOIN pegawai p2 ON COALESCE(NULLIF(t.id_pengganti, 0), t.id_rekan) = p2.id_pegawai
                                            LEFT JOIN jam_kerja jk1 ON t.id_jam_pengaju_baru = jk1.id_jam
                                            LEFT JOIN jam_kerja jk2 ON t.id_jam_pengganti_baru = jk2.id_jam
                                            $where_unit_ts
                                            ORDER BY FIELD(t.status, 'Menunggu', 'Pending', 'Disetujui', 'Ditolak'), t.id_tukar DESC");

$and_peg_opt_ts = ($unit_kunci_ts !== null)
    ? " AND (CASE WHEN LOWER(TRIM(COALESCE(unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END) = '$unit_kunci_esc'"
    : "";
$pegawai_shift_opt = [];
$q_ps_opt = mysqli_query($koneksi, "SELECT id_pegawai, nama, nip, CASE WHEN LOWER(TRIM(COALESCE(unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END AS u_sh FROM pegawai WHERE LOWER(TRIM(COALESCE(tipe_kerja,''))) = 'shift'{$and_peg_opt_ts} ORDER BY u_sh ASC, nama ASC");
if ($q_ps_opt) {
    while ($rpo = mysqli_fetch_assoc($q_ps_opt)) {
        $pegawai_shift_opt[] = $rpo;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Persetujuan Tukar Shift - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
                <div>
                    <h4 class="fw-bold mb-1">Persetujuan Pengajuan Tukar Shift</h4>
                    <small class="text-muted">Kelola permohonan pertukaran jadwal kerja antar pegawai Shift<?= ($unit_kunci_ts !== null) ? ' — Unit ' . htmlspecialchars($unit_kunci_ts) : ''; ?></small>
                </div>
                <button class="btn btn-primary btn-sm fw-semibold" type="button" data-bs-toggle="collapse" data-bs-target="#boxInputTukarAdmin">
                    + Bantu Catat Tukar Shift
                </button>
            </div>

            <?php
            if (isset($_GET['msg']) and $_GET['msg'] == 'approved') {
                echo '<div class="alert alert-success">✓ Pengajuan tukar shift <strong>disetujui</strong>. Jadwal kedua pegawai pada tanggal tersebut otomatis diperbarui!</div>';
            } elseif (isset($_GET['msg']) and $_GET['msg'] == 'added') {
                echo '<div class="alert alert-info">Pengajuan tukar shift berhasil dicatat ke dalam antrean persetujuan.</div>';
            } elseif (isset($_GET['msg']) and $_GET['msg'] == 'rejected') {
                echo '<div class="alert alert-warning">Pengajuan tukar shift telah <strong>ditolak</strong>.</div>';
            }
            ?>

            <div class="collapse mb-3" id="boxInputTukarAdmin">
                <div class="card border-0 shadow-sm">
                    <div class="card-header bg-white fw-bold py-2">Bantu Catat / Input Tukar Shift Pegawai</div>
                    <div class="card-body">
                        <form method="POST" class="row g-2 align-items-end">
                            <input type="hidden" name="tambah_tukar_admin" value="1">
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold mb-1">Tanggal Tukar</label>
                                <input type="date" name="tanggal_tukar_adm" class="form-control form-control-sm" value="<?= date('Y-m-d'); ?>" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">Pegawai Pengaju</label>
                                <select name="id_pengaju_adm" class="form-select form-select-sm" required>
                                    <option value="">-- Pilih Pengaju --</option>
                                    <?php foreach ($pegawai_shift_opt as $pso): ?>
                                        <option value="<?= (int)$pso['id_pegawai']; ?>">[<?= htmlspecialchars($pso['u_sh']); ?>] <?= htmlspecialchars($pso['nama']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-semibold mb-1">Rekan Pengganti</label>
                                <select name="id_pengganti_adm" class="form-select form-select-sm" required>
                                    <option value="">-- Pilih Pengganti --</option>
                                    <?php foreach ($pegawai_shift_opt as $pso): ?>
                                        <option value="<?= (int)$pso['id_pegawai']; ?>">[<?= htmlspecialchars($pso['u_sh']); ?>] <?= htmlspecialchars($pso['nama']); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-2">
                                <label class="form-label small fw-semibold mb-1">Alasan</label>
                                <input type="text" name="alasan_adm" class="form-control form-control-sm" placeholder="Contoh: Tukar pagi ke siang" required>
                            </div>
                            <div class="col-md-2">
                                <input type="hidden" name="langsung_acc" value="1">
                                <button type="submit" class="btn btn-success btn-sm w-100 fw-semibold">Simpan &amp; Setujui</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>

            <div class="card border-0 shadow-sm">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">No</th>
                                    <th>Tanggal Tukar</th>
                                    <th>Pegawai Pengaju</th>
                                    <th>Pegawai Pengganti</th>
                                    <th>Perubahan Jadwal Jika Disetujui</th>
                                    <th>Alasan</th>
                                    <th>Status</th>
                                    <th class="pe-3" style="width:230px;">Tindakan Admin</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if ($daftar_pengajuan and mysqli_num_rows($daftar_pengajuan) > 0): ?>
                                <?php $no = 1; while ($row = mysqli_fetch_assoc($daftar_pengajuan)):
                                    $st = $row['status'];
                                    $badge = ($st == 'Disetujui') ? 'bg-success' : (($st == 'Ditolak') ? 'bg-danger' : 'bg-warning text-dark');
                                    $s1 = $row['id_jam_pengaju_baru'] > 0 ? ($row['shift_p1_baru'] ?? 'Shift') : 'Libur Shift';
                                    $s2 = $row['id_jam_pengganti_baru'] > 0 ? ($row['shift_p2_baru'] ?? 'Shift') : 'Libur Shift';
                                    $tgl_dibuat_adm = !empty($row['created_at']) ? substr((string)$row['created_at'], 0, 10) : '';
                                    $is_susulan_adm = ($tgl_dibuat_adm !== '' && $row['tanggal_tukar'] < $tgl_dibuat_adm);
                                ?>
                                <tr>
                                    <td class="ps-3"><?= $no++; ?></td>
                                    <td class="fw-semibold text-nowrap">
                                        <div><?= date('d/m/Y', strtotime($row['tanggal_tukar'])); ?></div>
                                        <?php if ($is_susulan_adm): ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size:10px;">Susulan</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="fw-bold"><?= htmlspecialchars($row['nama_pengaju']); ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($row['nip_pengaju']); ?></small>
                                    </td>
                                    <td>
                                        <div class="fw-bold"><?= htmlspecialchars($row['nama_pengganti']); ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($row['nip_pengganti']); ?></small>
                                    </td>
                                    <td class="small">
                                        <div><?= htmlspecialchars($row['nama_pengaju']); ?> → <span class="badge bg-primary"><?= htmlspecialchars($s1); ?></span></div>
                                        <div class="mt-1"><?= htmlspecialchars($row['nama_pengganti']); ?> → <span class="badge bg-info text-dark"><?= htmlspecialchars($s2); ?></span></div>
                                    </td>
                                    <td class="small"><?= htmlspecialchars($row['alasan']); ?></td>
                                    <td><span class="badge <?= $badge; ?>"><?= htmlspecialchars($st); ?></span></td>
                                    <td class="pe-3">
                                        <?php if (in_array($st, ['Menunggu', 'Pending'], true)): ?>
                                            <form method="POST" class="d-flex flex-column gap-1">
                                                <input type="hidden" name="id_tukar" value="<?= $row['id_tukar']; ?>">
                                                <input type="text" name="catatan_admin" class="form-control form-control-sm" placeholder="Catatan admin (opsional)">
                                                <div class="d-flex gap-1">
                                                    <button type="submit" name="proses_tukar" value="1" onclick="this.form.aksi_keputusan.value='Disetujui'" class="btn btn-success btn-sm w-50 fw-semibold">Setujui</button>
                                                    <button type="submit" name="proses_tukar" value="1" onclick="this.form.aksi_keputusan.value='Ditolak'" class="btn btn-danger btn-sm w-50 fw-semibold">Tolak</button>
                                                </div>
                                                <input type="hidden" name="aksi_keputusan" value="">
                                            </form>
                                        <?php else: ?>
                                            <small class="text-muted"><?= !empty($row['catatan_admin']) ? htmlspecialchars($row['catatan_admin']) : 'Selesai diproses'; ?></small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="8" class="text-center py-4 text-muted">Belum ada pengajuan tukar shift dari pegawai.</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>