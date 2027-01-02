<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/pengajuan_helper.php';
include_once '../config/notifikasi_pegawai.php';

wajibAksesMenu($koneksi, 'verifikasi_wfh_wfa');
$is_super_admin = isSuperAdmin($koneksi);
date_default_timezone_set('Asia/Jakarta');

$warna_bg = '#f4f6f9';
$q_set_bg = @mysqli_query($koneksi, "SELECT warna_latar FROM pengaturan WHERE id=1");
if ($q_set_bg && $r_bg = mysqli_fetch_assoc($q_set_bg)) {
    if (!empty($r_bg['warna_latar'])) $warna_bg = $r_bg['warna_latar'];
}

// Pastikan tabel jadwal_wfa_massal tersedia
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `jadwal_wfa_massal` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `tanggal` DATE NOT NULL,
    `jenis` ENUM('WFA','WFH') NOT NULL DEFAULT 'WFA',
    `keterangan` VARCHAR(255) DEFAULT NULL,
    `dibuat_oleh` VARCHAR(100) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unik_tanggal` (`tanggal`)
)");

// Deteksi kolom tabel absensi & pastikan kolom status bukan ENUM lama yang menolak 'Terjadwal'
$kolom_meta = [];
$q_cm = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
if ($q_cm) {
    while ($ca = mysqli_fetch_assoc($q_cm)) {
        $kolom_meta[$ca['Field']] = $ca;
    }
}
if (isset($kolom_meta['status']) && stripos((string)($kolom_meta['status']['Type'] ?? ''), 'enum(') !== false) {
    @mysqli_query($koneksi, "ALTER TABLE `absensi` MODIFY COLUMN `status` VARCHAR(40) NOT NULL DEFAULT 'Hadir'");
    $kolom_meta['status']['Type'] = 'varchar(40)';
}
$col_pulang = isset($kolom_meta['jam_pulang']) ? 'jam_pulang' : 'jam_keluar';

$admin_nama = $_SESSION['nama_admin'] ?? ($_SESSION['username'] ?? 'Admin');

// Helper insert 1 baris WFA/WFH untuk pegawai pada tanggal tertentu
function setPegawaiWfaWfhMassal($koneksi, int $id_pegawai, string $tgl, string $jenis, string $ket_esc, array $kolom_meta, string $col_pulang): bool {
    $aturan = getAturanJamKerjaHariIni($koneksi, $id_pegawai, $tgl);
    $cek = mysqli_query($koneksi, "SELECT id_absensi, status_kerja, jam_masuk FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl' LIMIT 1");
    if ($cek && mysqli_num_rows($cek) > 0) {
        $ex = mysqli_fetch_assoc($cek);
        $st_ex = trim((string)($ex['status_kerja'] ?? ''));
        // Jangan timpa Dinas Luar, Dinas Dalam, Cuti, Izin, Sakit, atau WFO yang sudah absen masuk
        if (in_array($st_ex, ['Dinas Luar', 'Dinas Dalam', 'Cuti', 'Izin', 'Sakit'], true)) {
            return false;
        }
        if (strtoupper($st_ex) === 'WFO' && !empty($ex['jam_masuk'])) {
            return false;
        }
        $upd = [
            "status='Terjadwal'",
            "status_kerja='$jenis'",
            "status_waktu='-'",
            "keterangan='$ket_esc'"
        ];
        if (isset($kolom_meta['status_verif'])) $upd[] = "status_verif='Disetujui'";
        mysqli_query($koneksi, "UPDATE absensi SET " . implode(', ', $upd) . " WHERE id_absensi='" . (int)$ex['id_absensi'] . "'");
        return true;
    }

    $data_insert = [
        'id_pegawai'   => "'$id_pegawai'",
        'tanggal'      => "'$tgl'",
        'jam_masuk'    => "NULL",
        $col_pulang    => "NULL",
        'status'       => "'Terjadwal'",
        'status_kerja' => "'$jenis'",
        'status_waktu' => "'-'",
        'id_lokasi'    => "NULL",
        'keterangan'   => "'$ket_esc'",
        'lat_absen'    => "'0'",
        'lng_absen'    => "'0'",
        'jarak_meter'  => "'0'",
        'foto_masuk'   => "NULL",
        'file_dukung'  => "NULL",
        'status_verif' => "'Disetujui'",
    ];
    foreach ($kolom_meta as $field => $ca) {
        if ($field === 'id_jam' || $field === 'id_jam_kerja') {
            $val_jk = (int)($aturan['id_jam'] ?? 0);
            $data_insert[$field] = ($val_jk > 0) ? "'$val_jk'" : "NULL";
        } elseif (!isset($data_insert[$field]) && $ca['Null'] === 'NO' && $ca['Default'] === null && strpos($ca['Extra'], 'auto_increment') === false) {
            $tipe = strtolower($ca['Type']);
            if (strpos($tipe, 'int') !== false || strpos($tipe, 'decimal') !== false || strpos($tipe, 'float') !== false) {
                $data_insert[$field] = "'0'";
            } elseif (strpos($tipe, 'date') !== false) {
                $data_insert[$field] = "'$tgl'";
            } elseif (strpos($tipe, 'time') !== false) {
                $data_insert[$field] = "'07:30:00'";
            } else {
                $data_insert[$field] = "'-'";
            }
        }
    }
    $cols_f = [];
    $vals_f = [];
    foreach ($data_insert as $k => $v) {
        if (isset($kolom_meta[$k])) {
            $cols_f[] = "`$k`";
            $vals_f[] = $v;
        }
    }
    return (bool)mysqli_query($koneksi, "INSERT INTO absensi (" . implode(', ', $cols_f) . ") VALUES (" . implode(', ', $vals_f) . ")");
}

// 1. AKSI: TERAPKAN WFA / WFH MASSAL UNTUK SELURUH PEGAWAI REGULER (KECUALI SHIFT)
if (isset($_POST['terapkan_massal'])) {
    wajibSuperAdminAksi($koneksi, "wfa_massal.php");
    $jenis     = (($_POST['jenis'] ?? 'WFA') === 'WFH') ? 'WFH' : 'WFA';
    $ket_raw   = trim((string)($_POST['keterangan'] ?? ''));
    $raw_list  = explode(',', (string)($_POST['tanggal_list'] ?? ''));
    $tgl_list  = [];
    foreach ($raw_list as $t_item) {
        $t_item = trim($t_item);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $t_item)) {
            $tgl_list[$t_item] = $t_item;
        }
    }
    ksort($tgl_list);
    $tgl_list = array_values($tgl_list);

    if (empty($tgl_list)) {
        $_SESSION['flash_wm_err'] = "Pilih minimal 1 tanggal pelaksanaan WFA/WFH.";
        header("Location: wfa_massal.php");
        exit;
    }

    $ket_teks  = ($ket_raw !== '') ? "[$jenis Massal] $ket_raw" : "[$jenis Massal] Ketentuan $jenis Pegawai Reguler";
    $ket_esc   = mysqli_real_escape_string($koneksi, $ket_teks);
    $ket_log   = mysqli_real_escape_string($koneksi, $ket_raw !== '' ? $ket_raw : "Ketentuan $jenis Pegawai Reguler");
    $adm_esc   = mysqli_real_escape_string($koneksi, $admin_nama);

    // Libur nasional pada tanggal-tanggal terpilih
    $libur_map = [];
    $in_tgl_sql = implode(',', array_map(fn($t) => "'" . mysqli_real_escape_string($koneksi, $t) . "'", $tgl_list));
    $q_hl = @mysqli_query($koneksi, "SELECT tanggal FROM hari_libur WHERE tanggal IN ($in_tgl_sql)");
    if ($q_hl) {
        while ($hl = mysqli_fetch_assoc($q_hl)) {
            $libur_map[$hl['tanggal']] = true;
        }
    }

    // Ambil seluruh pegawai Reguler (kecuali Shift)
    $peg_reguler = [];
    $q_pr = mysqli_query($koneksi, "SELECT id_pegawai FROM pegawai WHERE COALESCE(tipe_kerja, 'Reguler') != 'Shift'");
    if ($q_pr) {
        while ($pr = mysqli_fetch_assoc($q_pr)) {
            $peg_reguler[] = (int)$pr['id_pegawai'];
        }
    }

    siapkanTabelNotifikasiPegawai($koneksi);
    $jml_hari = 0;
    $jml_set  = 0;
    $jml_skip = 0;
    $tgl_pertama_aktif = $tgl_list[0];

    foreach ($tgl_list as $tgl_i) {
        $dow = (int)date('N', strtotime($tgl_i)); // 6=Sab, 7=Min
        if ($dow <= 5 && !isset($libur_map[$tgl_i])) {
            if ($jml_hari === 0) $tgl_pertama_aktif = $tgl_i;
            $jml_hari++;
            mysqli_query($koneksi, "INSERT INTO jadwal_wfa_massal (tanggal, jenis, keterangan, dibuat_oleh)
                                    VALUES ('$tgl_i', '$jenis', '$ket_log', '$adm_esc')
                                    ON DUPLICATE KEY UPDATE jenis=VALUES(jenis), keterangan=VALUES(keterangan), dibuat_oleh=VALUES(dibuat_oleh)");
            foreach ($peg_reguler as $idp) {
                $ok = setPegawaiWfaWfhMassal($koneksi, $idp, $tgl_i, $jenis, $ket_esc, $kolom_meta, $col_pulang);
                if ($ok) {
                    $jml_set++;
                    tambahNotifJikaBelumAda(
                        $koneksi,
                        $idp,
                        "wfa_massal_{$tgl_i}_{$jenis}",
                        "Jadwal $jenis Ditetapkan Admin",
                        "Anda dijadwalkan $jenis pada tanggal " . date('d/m/Y', strtotime($tgl_i)) . ($ket_raw !== '' ? " ($ket_raw)" : "") . ". Silakan lakukan Absen Masuk & Pulang melalui Beranda.",
                        'info',
                        'dashboard.php'
                    );
                } else {
                    $jml_skip++;
                }
            }
        }
    }

    if ($jml_hari === 0) {
        $_SESSION['flash_wm_err'] = "Semua tanggal yang dipilih jatuh pada akhir pekan / hari libur nasional.";
    } else {
        $_SESSION['flash_wm_ok'] = "Berhasil menerapkan <b>$jenis Massal</b> untuk <b>$jml_hari hari kerja</b> ($jml_set data pegawai Reguler diset; $jml_skip dilewati karena sudah DL/Cuti/Izin/Sakit/WFO). Pegawai Shift tidak diubah.";
    }
    header("Location: wfa_massal.php?tanggal=" . urlencode($tgl_pertama_aktif));
    exit;
}

// 2. AKSI: UBAH 1 PEGAWAI KE WFO ATAU KEMBALIKAN KE WFA/WFH
if (isset($_POST['aksi_individu'])) {
    wajibSuperAdminAksi($koneksi, "wfa_massal.php");
    $tgl_act   = trim((string)($_POST['tanggal_aksi'] ?? date('Y-m-d')));
    $id_peg_a  = (int)($_POST['id_pegawai'] ?? 0);
    $mode_baru = trim((string)($_POST['mode_baru'] ?? 'WFO'));
    $ret_cari  = trim((string)($_POST['ret_cari'] ?? ''));

    if ($id_peg_a > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_act)) {
        if ($mode_baru === 'WFO') {
            $q_c = mysqli_query($koneksi, "SELECT id_absensi, jam_masuk, status_kerja FROM absensi WHERE id_pegawai='$id_peg_a' AND tanggal='$tgl_act' LIMIT 1");
            if ($q_c && mysqli_num_rows($q_c) > 0) {
                $rc = mysqli_fetch_assoc($q_c);
                if (empty($rc['jam_masuk'])) {
                    // Belum absen: hapus baris WFA/WFH agar Beranda kembali ke WFO normal
                    mysqli_query($koneksi, "DELETE FROM absensi WHERE id_absensi='" . (int)$rc['id_absensi'] . "' LIMIT 1");
                } else {
                    // Sudah terlanjur absen: ubah status_kerja ke WFO
                    mysqli_query($koneksi, "UPDATE absensi SET status_kerja='WFO', keterangan=CONCAT(COALESCE(keterangan,''), ' [Diubah ke WFO oleh Admin]') WHERE id_absensi='" . (int)$rc['id_absensi'] . "'");
                }
                $_SESSION['flash_wm_ok'] = "Status pegawai pada tanggal " . date('d/m/Y', strtotime($tgl_act)) . " berhasil diubah menjadi <b>WFO (Hadir di Kampus)</b>.";
            }
        } elseif (in_array($mode_baru, ['WFA', 'WFH'], true)) {
            $ket_ind = mysqli_real_escape_string($koneksi, "[$mode_baru Massal] Ditetapkan oleh Admin");
            $ok = setPegawaiWfaWfhMassal($koneksi, $id_peg_a, $tgl_act, $mode_baru, $ket_ind, $kolom_meta, $col_pulang);
            if ($ok) {
                $_SESSION['flash_wm_ok'] = "Status pegawai pada tanggal " . date('d/m/Y', strtotime($tgl_act)) . " berhasil diubah menjadi <b>$mode_baru</b>.";
            } else {
                $_SESSION['flash_wm_err'] = "Tidak dapat mengubah ke $mode_baru karena pegawai sudah memiliki absen WFO atau Dinas/Cuti/Izin/Sakit pada tanggal tersebut.";
            }
        }
    }
    header("Location: wfa_massal.php?tanggal=" . urlencode($tgl_act) . ($ret_cari !== '' ? '&cari=' . urlencode($ret_cari) : ''));
    exit;
}

// 3. AKSI: BATALKAN JADWAL WFA/WFH MASSAL PADA 1 TANGGAL
if (isset($_POST['batalkan_tanggal'])) {
    wajibSuperAdminAksi($koneksi, "wfa_massal.php");
    $tgl_batal = trim((string)($_POST['tanggal_batal'] ?? ''));
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_batal)) {
        // Hapus hanya baris WFA/WFH yang belum absen masuk (jam_masuk IS NULL) agar data pegawai yang sudah absen aman
        mysqli_query($koneksi, "DELETE FROM absensi WHERE tanggal='$tgl_batal' AND status_kerja IN ('WFA','WFH') AND jam_masuk IS NULL AND keterangan LIKE '[WF% Massal]%'");
        $jml_del = mysqli_affected_rows($koneksi);
        mysqli_query($koneksi, "DELETE FROM jadwal_wfa_massal WHERE tanggal='$tgl_batal'");
        $_SESSION['flash_wm_ok'] = "Jadwal WFA/WFH massal tanggal " . date('d/m/Y', strtotime($tgl_batal)) . " dibatalkan ($jml_del jadwal pegawai yang belum absen dikembalikan ke WFO).";
    }
    header("Location: wfa_massal.php");
    exit;
}

// Ambil daftar jadwal massal tersimpan
$list_jadwal_massal = [];
$q_jm = mysqli_query($koneksi, "SELECT * FROM jadwal_wfa_massal ORDER BY tanggal DESC LIMIT 30");
if ($q_jm) {
    while ($jm = mysqli_fetch_assoc($q_jm)) {
        $list_jadwal_massal[] = $jm;
    }
}

$tgl_pilih   = trim((string)($_GET['tanggal'] ?? ($list_jadwal_massal[0]['tanggal'] ?? date('Y-m-d'))));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_pilih)) $tgl_pilih = date('Y-m-d');
$cari_q      = trim((string)($_GET['cari'] ?? ''));
$filter_mode = trim((string)($_GET['mode'] ?? 'Semua'));
$filter_pola = trim((string)($_GET['pola'] ?? 'Semua'));
if (!in_array($filter_pola, ['Semua', 'Reguler', 'Shift'], true)) $filter_pola = 'Semua';

// Ambil daftar seluruh pegawai (Reguler & Shift) + status absensi pada $tgl_pilih agar Admin bisa set WFA/WFH individu baik Reguler maupun Shift
$where_cari = '';
if ($cari_q !== '') {
    $cq = mysqli_real_escape_string($koneksi, $cari_q);
    $where_cari .= " AND (p.nama LIKE '%$cq%' OR p.nip LIKE '%$cq%' OR j.nama_jabatan LIKE '%$cq%')";
}
if ($filter_pola === 'Reguler') {
    $where_cari .= " AND LOWER(TRIM(COALESCE(p.tipe_kerja, 'Reguler'))) != 'shift'";
} elseif ($filter_pola === 'Shift') {
    $where_cari .= " AND LOWER(TRIM(COALESCE(p.tipe_kerja, ''))) = 'shift'";
}
$q_pgw = mysqli_query($koneksi, "
    SELECT p.id_pegawai, p.nip, p.nama, p.tipe_kerja, j.nama_jabatan,
           a.id_absensi, a.status_kerja, a.jam_masuk, a.status_verif, a.keterangan
    FROM pegawai p
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    LEFT JOIN absensi a ON a.id_pegawai = p.id_pegawai AND a.tanggal = '$tgl_pilih'
    WHERE 1=1
    $where_cari
    ORDER BY p.nama ASC
");

$rows_pegawai = [];
$cnt_wfa = 0; $cnt_wfh = 0; $cnt_wfo = 0; $cnt_lain = 0;
if ($q_pgw) {
    while ($r = mysqli_fetch_assoc($q_pgw)) {
        $sk = trim((string)($r['status_kerja'] ?? ''));
        if ($sk === 'WFA') $cnt_wfa++;
        elseif ($sk === 'WFH') $cnt_wfh++;
        elseif ($sk === '' || strtoupper($sk) === 'WFO') $cnt_wfo++;
        else $cnt_lain++;

        if ($filter_mode === 'WFA_WFH' && !in_array($sk, ['WFA', 'WFH'], true)) continue;
        if ($filter_mode === 'WFO' && !($sk === '' || strtoupper($sk) === 'WFO')) continue;
        $rows_pegawai[] = $r;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Jadwal WFA / WFH Massal (Reguler) - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body { background-color: <?= htmlspecialchars($warna_bg); ?>; }
    </style>
</head>
<body class="bg-light" style="background-color: <?= htmlspecialchars($warna_bg); ?> !important;">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold mb-0"><i class="bi bi-globe-asia-australia text-primary me-2"></i>Pengaturan WFA / WFH Massal (Pegawai Reguler)</h4>
            <small class="text-muted">Tetapkan WFA/WFH untuk seluruh pegawai jam kerja Reguler (kecuali Shift) sekaligus, dan atur pengecualian pegawai yang harus/berkenan WFO.</small>
        </div>
        <a href="verifikasi_wfh_wfa.php" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-laptop me-1"></i>Verifikasi WFH / WFA
        </a>
    </div>

    <?php if (!empty($_SESSION['flash_wm_ok'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 small"><?= $_SESSION['flash_wm_ok']; ?><button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
        <?php unset($_SESSION['flash_wm_ok']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_wm_err'])): ?>
        <div class="alert alert-danger alert-dismissible fade show py-2 small"><?= $_SESSION['flash_wm_err']; ?><button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
        <?php unset($_SESSION['flash_wm_err']); ?>
    <?php endif; ?>

    <div class="row g-3 mb-4">
        <!-- Form Terapkan Massal -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-primary"><i class="bi bi-calendar2-week me-2"></i>Terapkan WFA / WFH Massal</h6>
                </div>
                <div class="card-body">
                    <?php if ($is_super_admin): ?>
                        <form method="POST" onsubmit="return confirm('Terapkan WFA/WFH massal untuk seluruh pegawai jam kerja Reguler (kecuali pegawai Shift) pada rentang tanggal tersebut?');">
                            <?= csrfField(); ?>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Mode Kerja <span class="text-danger">*</span></label>
                                <select name="jenis" class="form-select form-select-sm" required>
                                    <option value="WFA">WFA — Work From Anywhere (Bebas Lokasi + GPS)</option>
                                    <option value="WFH">WFH — Work From Home (Dari Rumah + GPS)</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <div class="p-3 bg-light border rounded-3">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <label class="form-label small fw-bold mb-0"><i class="bi bi-calendar2-check text-primary me-1"></i>Pilih Tanggal (Bebas / Acak) <span class="text-danger">*</span></label>
                                        <span class="badge bg-primary-subtle text-primary rounded-pill"><span id="wm_jml_tgl">1</span> dipilih</span>
                                    </div>
                                    <div class="d-flex flex-wrap gap-1 mb-2">
                                        <?php
                                        $nama_hari_wm = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum'];
                                        $cnt_wm = 0;
                                        for ($off = 0; $off < 21 && $cnt_wm < 6; $off++) {
                                            $ts_w = strtotime("+$off day");
                                            $nh_w = (int)date('N', $ts_w);
                                            if ($nh_w > 5) continue;
                                            $tg_w = date('Y-m-d', $ts_w);
                                            $cnt_wm++;
                                        ?>
                                            <button type="button" class="btn btn-outline-primary btn-sm rounded-pill py-0 px-2 wm-btn-tgl" data-tgl="<?= $tg_w; ?>" onclick="wmToggleTanggal('<?= $tg_w; ?>')" style="font-size:11.5px;">
                                                <?= $nama_hari_wm[$nh_w]; ?> <?= date('d/m', $ts_w); ?>
                                            </button>
                                        <?php } ?>
                                    </div>
                                    <div class="input-group input-group-sm mb-2">
                                        <input type="date" id="wm_picker_tgl" class="form-control" value="<?= date('Y-m-d'); ?>" onchange="wmTambahDariPicker()">
                                        <button type="button" class="btn btn-outline-primary" onclick="wmTambahDariPicker()"><i class="bi bi-plus-lg me-1"></i>Tambah</button>
                                    </div>
                                    <div id="wm_chip_tgl" class="d-flex flex-wrap gap-1"></div>
                                    <input type="hidden" name="tanggal_list" id="wm_tanggal_list" value="<?= date('Y-m-d'); ?>">
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Keterangan / Dasar Aturan</label>
                                <input type="text" name="keterangan" class="form-control form-control-sm" placeholder="Contoh: SE Kemenhub — WFA Pasca Libur Nasional">
                            </div>
                            <div class="alert alert-light border small text-muted py-2 mb-3">
                                <i class="bi bi-shield-check text-success me-1"></i>
                                Berlaku otomatis untuk seluruh <strong>Pegawai Reguler</strong> (<strong>Pegawai Shift dikecualikan</strong>). Akhir pekan, libur nasional, dan pegawai yang sedang DL/Cuti/Izin/Sakit/sudah WFO tidak akan tertimpa.
                            </div>
                            <button type="submit" name="terapkan_massal" class="btn btn-primary btn-sm w-100 fw-bold py-2">
                                <i class="bi bi-check2-all me-1"></i>Terapkan ke Semua Pegawai Reguler
                            </button>
                        </form>
                    <?php else: ?>
                        <div class="alert alert-info small mb-0">Hanya Super Admin yang dapat menerapkan atau mengubah jadwal WFA/WFH massal.</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- Daftar Tanggal Jadwal Massal -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0"><i class="bi bi-list-check text-primary me-2"></i>Riwayat Tanggal WFA / WFH Massal</h6>
                    <span class="badge bg-light text-dark border"><?= count($list_jadwal_massal); ?> tanggal</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive" style="max-height: 310px; overflow-y: auto;">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light sticky-top">
                                <tr>
                                    <th class="ps-3">Tanggal</th>
                                    <th>Mode</th>
                                    <th>Keterangan</th>
                                    <th class="pe-3 text-end">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($list_jadwal_massal)): ?>
                                    <?php foreach ($list_jadwal_massal as $jm): ?>
                                        <tr class="<?= ($jm['tanggal'] === $tgl_pilih) ? 'table-primary' : ''; ?>">
                                            <td class="ps-3 fw-semibold text-nowrap"><?= date('d/m/Y', strtotime($jm['tanggal'])); ?></td>
                                            <td><span class="badge <?= ($jm['jenis'] === 'WFA') ? 'bg-primary' : 'bg-info text-dark'; ?>"><?= htmlspecialchars($jm['jenis']); ?></span></td>
                                            <td><?= htmlspecialchars($jm['keterangan'] ?? '-'); ?></td>
                                            <td class="pe-3 text-end text-nowrap">
                                                <a href="wfa_massal.php?tanggal=<?= urlencode($jm['tanggal']); ?>" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:11px;">Kelola</a>
                                                <?php if ($is_super_admin): ?>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Batalkan jadwal massal tanggal <?= date('d/m/Y', strtotime($jm['tanggal'])); ?>? Pegawai yang belum absen akan kembali ke WFO.');">
                                                        <?= csrfField(); ?>
                                                        <input type="hidden" name="tanggal_batal" value="<?= htmlspecialchars($jm['tanggal']); ?>">
                                                        <button type="submit" name="batalkan_tanggal" class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:11px;">Batalkan</button>
                                                    </form>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="4" class="text-center text-muted py-4">Belum ada jadwal WFA/WFH massal yang diterapkan.</td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Tabel Pengecualian Per Pegawai -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="fw-bold mb-0"><i class="bi bi-people-fill text-primary me-2"></i>Daftar Pegawai (Reguler &amp; Shift) — Tanggal <?= date('d/m/Y', strtotime($tgl_pilih)); ?></h6>
                <div class="small text-muted mt-1">
                    <span class="badge bg-primary me-1">WFA: <?= $cnt_wfa; ?></span>
                    <span class="badge bg-info text-dark me-1">WFH: <?= $cnt_wfh; ?></span>
                    <span class="badge bg-secondary me-1">WFO / Normal: <?= $cnt_wfo; ?></span>
                    <span class="badge bg-light text-dark border">DL/Cuti/Izin/Sakit: <?= $cnt_lain; ?></span>
                </div>
            </div>
            <form method="GET" class="d-flex flex-wrap gap-2">
                <input type="date" name="tanggal" class="form-control form-control-sm" style="width:auto;" value="<?= htmlspecialchars($tgl_pilih); ?>" onchange="this.form.submit()">
                <select name="pola" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()">
                    <option value="Semua" <?= ($filter_pola === 'Semua') ? 'selected' : ''; ?>>Semua Pola (Reguler &amp; Shift)</option>
                    <option value="Reguler" <?= ($filter_pola === 'Reguler') ? 'selected' : ''; ?>>Pegawai Reguler</option>
                    <option value="Shift" <?= ($filter_pola === 'Shift') ? 'selected' : ''; ?>>Pegawai Shift</option>
                </select>
                <select name="mode" class="form-select form-select-sm" style="width:auto;" onchange="this.form.submit()">
                    <option value="Semua" <?= ($filter_mode === 'Semua') ? 'selected' : ''; ?>>Semua Status</option>
                    <option value="WFA_WFH" <?= ($filter_mode === 'WFA_WFH') ? 'selected' : ''; ?>>Hanya WFA / WFH</option>
                    <option value="WFO" <?= ($filter_mode === 'WFO') ? 'selected' : ''; ?>>Hanya WFO / Normal</option>
                </select>
                <input type="text" name="cari" class="form-control form-control-sm" style="width:200px;" placeholder="Cari Nama / NIP..." value="<?= htmlspecialchars($cari_q); ?>">
                <button type="submit" class="btn btn-primary btn-sm px-3">Cari</button>
            </form>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive" style="max-height: 520px; overflow-y: auto;">
                <table class="table table-hover align-middle mb-0 small">
                    <thead class="table-light sticky-top">
                        <tr>
                            <th class="ps-3" style="width:48px;">No</th>
                            <th>Nama &amp; NIP</th>
                            <th>Jabatan</th>
                            <th>Status Tanggal Ini</th>
                            <th>Jam Masuk</th>
                            <th class="pe-3 text-end">Ubah Mode (Pengecualian)</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (!empty($rows_pegawai)): ?>
                            <?php $no = 1; foreach ($rows_pegawai as $rp):
                                $sk = trim((string)($rp['status_kerja'] ?? ''));
                                $is_wfa_wfh = in_array($sk, ['WFA', 'WFH'], true);
                                $is_wfo_norm = ($sk === '' || strtoupper($sk) === 'WFO');
                            ?>
                                <tr>
                                    <td class="ps-3 text-muted"><?= $no++; ?></td>
                                    <td>
                                        <div class="fw-semibold">
                                            <?= htmlspecialchars($rp['nama']); ?>
                                            <?php if (strtolower(trim((string)($rp['tipe_kerja'] ?? ''))) === 'shift'): ?>
                                                <span class="badge bg-warning text-dark ms-1" style="font-size:10px;">Shift</span>
                                            <?php endif; ?>
                                        </div>
                                        <div class="text-muted" style="font-size:11px;"><?= htmlspecialchars($rp['nip']); ?></div>
                                    </td>
                                    <td><?= htmlspecialchars($rp['nama_jabatan'] ?? '-'); ?></td>
                                    <td>
                                        <?php if ($sk === 'WFA'): ?>
                                            <span class="badge bg-primary">WFA</span>
                                        <?php elseif ($sk === 'WFH'): ?>
                                            <span class="badge bg-info text-dark">WFH</span>
                                        <?php elseif ($is_wfo_norm): ?>
                                            <span class="badge bg-secondary">WFO (Kampus)</span>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark"><?= htmlspecialchars($sk); ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-nowrap">
                                        <?= !empty($rp['jam_masuk']) ? '<span class="text-success fw-semibold">' . htmlspecialchars($rp['jam_masuk']) . '</span>' : '<span class="text-muted">Belum absen</span>'; ?>
                                    </td>
                                    <td class="pe-3 text-end text-nowrap">
                                        <?php if ($is_super_admin): ?>
                                            <?php if ($is_wfa_wfh): ?>
                                                <form method="POST" class="d-inline" onsubmit="return confirm('Ubah <?= htmlspecialchars(addslashes($rp['nama'])); ?> menjadi WFO pada <?= date('d/m/Y', strtotime($tgl_pilih)); ?>?');">
                                                    <?= csrfField(); ?>
                                                    <input type="hidden" name="aksi_individu" value="1">
                                                    <input type="hidden" name="tanggal_aksi" value="<?= htmlspecialchars($tgl_pilih); ?>">
                                                    <input type="hidden" name="id_pegawai" value="<?= (int)$rp['id_pegawai']; ?>">
                                                    <input type="hidden" name="mode_baru" value="WFO">
                                                    <input type="hidden" name="ret_cari" value="<?= htmlspecialchars($cari_q); ?>">
                                                    <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2 fw-semibold" style="font-size:11.5px;">
                                                        <i class="bi bi-building me-1"></i>Ubah ke WFO
                                                    </button>
                                                </form>
                                            <?php elseif ($is_wfo_norm && empty($rp['jam_masuk'])): ?>
                                                <form method="POST" class="d-inline">
                                                    <?= csrfField(); ?>
                                                    <input type="hidden" name="aksi_individu" value="1">
                                                    <input type="hidden" name="tanggal_aksi" value="<?= htmlspecialchars($tgl_pilih); ?>">
                                                    <input type="hidden" name="id_pegawai" value="<?= (int)$rp['id_pegawai']; ?>">
                                                    <input type="hidden" name="mode_baru" value="WFA">
                                                    <input type="hidden" name="ret_cari" value="<?= htmlspecialchars($cari_q); ?>">
                                                    <button type="submit" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:11.5px;">Set WFA</button>
                                                </form>
                                                <form method="POST" class="d-inline">
                                                    <?= csrfField(); ?>
                                                    <input type="hidden" name="aksi_individu" value="1">
                                                    <input type="hidden" name="tanggal_aksi" value="<?= htmlspecialchars($tgl_pilih); ?>">
                                                    <input type="hidden" name="id_pegawai" value="<?= (int)$rp['id_pegawai']; ?>">
                                                    <input type="hidden" name="mode_baru" value="WFH">
                                                    <input type="hidden" name="ret_cari" value="<?= htmlspecialchars($cari_q); ?>">
                                                    <button type="submit" class="btn btn-outline-info btn-sm py-0 px-2" style="font-size:11.5px;">Set WFH</button>
                                                </form>
                                            <?php else: ?>
                                                <span class="text-muted" style="font-size:11px;">Terkunci (<?= htmlspecialchars($sk !== '' ? $sk : 'Sudah WFO'); ?>)</span>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4">Tidak ada pegawai Reguler yang cocok dengan filter.</td>
                            </tr>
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
<script>
let wmTanggalSet = new Set(['<?= date('Y-m-d'); ?>']);

function wmRenderTanggal() {
    const arr = Array.from(wmTanggalSet).sort();
    const inp = document.getElementById('wm_tanggal_list');
    const jml = document.getElementById('wm_jml_tgl');
    const box = document.getElementById('wm_chip_tgl');
    if (!inp || !box) return;
    inp.value = arr.join(',');
    if (jml) jml.textContent = arr.length;

    document.querySelectorAll('.wm-btn-tgl').forEach(btn => {
        const t = btn.getAttribute('data-tgl');
        if (wmTanggalSet.has(t)) {
            btn.classList.remove('btn-outline-primary');
            btn.classList.add('btn-primary');
        } else {
            btn.classList.remove('btn-primary');
            btn.classList.add('btn-outline-primary');
        }
    });

    box.innerHTML = '';
    arr.forEach(t => {
        const p = t.split('-');
        const lbl = p[2] + '/' + p[1] + '/' + p[0];
        const sp = document.createElement('span');
        sp.className = 'badge bg-primary text-white d-inline-flex align-items-center gap-1 py-1 px-2';
        sp.style.fontSize = '11px';
        sp.innerHTML = lbl + ' <button type="button" class="btn-close btn-close-white" style="font-size:8px;" aria-label="Hapus"></button>';
        sp.querySelector('button').onclick = () => {
            if (wmTanggalSet.size > 1) {
                wmTanggalSet.delete(t);
                wmRenderTanggal();
            }
        };
        box.appendChild(sp);
    });
}

function wmToggleTanggal(tgl) {
    if (wmTanggalSet.has(tgl)) {
        if (wmTanggalSet.size > 1) wmTanggalSet.delete(tgl);
    } else {
        wmTanggalSet.add(tgl);
    }
    wmRenderTanggal();
}

function wmTambahDariPicker() {
    const el = document.getElementById('wm_picker_tgl');
    if (el && el.value) {
        wmTanggalSet.add(el.value);
        wmRenderTanggal();
    }
}

document.addEventListener('DOMContentLoaded', wmRenderTanggal);
</script>
</body>
</html>
