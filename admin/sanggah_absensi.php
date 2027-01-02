<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'sanggah_absensi');
$is_super_admin = isSuperAdmin($koneksi);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_super_admin) {
    wajibSuperAdminAksi($koneksi, "sanggah_absensi.php");
}
date_default_timezone_set('Asia/Jakarta');

// 1. Pastikan tabel sanggah_absensi & pengaturan_sanggah tersedia
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `sanggah_absensi` (
    `id_sanggah` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pegawai` INT NOT NULL,
    `tanggal_absen` DATE NOT NULL,
    `jenis_kendala` VARCHAR(60) NOT NULL,
    `jenis_koreksi` VARCHAR(40) NOT NULL,
    `jam_masuk_usulan` TIME DEFAULT NULL,
    `jam_keluar_usulan` TIME DEFAULT NULL,
    `alasan` TEXT NOT NULL,
    `bukti_file` VARCHAR(255) DEFAULT NULL,
    `status` ENUM('Menunggu','Disetujui','Ditolak') NOT NULL DEFAULT 'Menunggu',
    `catatan_admin` TEXT DEFAULT NULL,
    `diproses_oleh` VARCHAR(100) DEFAULT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengaturan_sanggah` (
    `id` INT PRIMARY KEY,
    `batas_per_bulan` INT NOT NULL DEFAULT 3,
    `batas_hari_mundur` INT NOT NULL DEFAULT 7
)");
mysqli_query($koneksi, "INSERT IGNORE INTO `pengaturan_sanggah` (`id`, `batas_per_bulan`, `batas_hari_mundur`) VALUES (1, 3, 7)");

$pesan_sukses = '';
$pesan_error  = '';
if (!empty($_SESSION['flash_error'])) {
    $pesan_error = $_SESSION['flash_error'];
    unset($_SESSION['flash_error']);
}

// 2. Simpan Pengaturan Batas Sanggah per Bulan
if (isset($_POST['simpan_setting'])) {
    $batas_bulan  = max(1, (int) $_POST['batas_per_bulan']);
    $batas_mundur = max(1, (int) $_POST['batas_hari_mundur']);
    mysqli_query($koneksi, "UPDATE pengaturan_sanggah SET batas_per_bulan='$batas_bulan', batas_hari_mundur='$batas_mundur' WHERE id=1");
    $pesan_sukses = "Pengaturan batas pengajuan sanggah berhasil disimpan ($batas_bulan kali per bulan, maksimal $batas_mundur hari ke belakang).";
}

// 3. Proses Persetujuan atau Penolakan Sanggah
if (isset($_POST['proses_sanggah'])) {
    $id_sanggah = (int) $_POST['id_sanggah'];
    $aksi       = $_POST['aksi_status']; // Disetujui / Ditolak
    $catatan    = mysqli_real_escape_string($koneksi, trim($_POST['catatan_admin']));
    $admin_nama = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? 'Admin');

    $q_sg = mysqli_query($koneksi, "SELECT * FROM sanggah_absensi WHERE id_sanggah='$id_sanggah' LIMIT 1");
    if ($q_sg and $sg = mysqli_fetch_assoc($q_sg)) {
        if ($aksi === 'Disetujui') {
            $idp     = (int) $sg['id_pegawai'];
            $tgl_abs = mysqli_real_escape_string($koneksi, $sg['tanggal_absen']);
            $jk      = $sg['jenis_koreksi'];
            $jm_baru = !empty($sg['jam_masuk_usulan']) ? "'" . mysqli_real_escape_string($koneksi, $sg['jam_masuk_usulan']) . "'" : "NULL";
            $jp_baru = !empty($sg['jam_keluar_usulan']) ? "'" . mysqli_real_escape_string($koneksi, $sg['jam_keluar_usulan']) . "'" : "NULL";

            $cols_abs_sg = [];
            $meta_abs_sg = [];
            $q_cols_sg = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
            if ($q_cols_sg) {
                while ($csg = mysqli_fetch_assoc($q_cols_sg)) {
                    $cols_abs_sg[] = $csg['Field'];
                    $meta_abs_sg[$csg['Field']] = $csg;
                }
            }

            // Cek apakah data absensi pada tanggal tersebut sudah ada
            $q_cek_abs = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$idp' AND tanggal='$tgl_abs' LIMIT 1");
            if ($q_cek_abs and mysqli_num_rows($q_cek_abs) > 0) {
                $abs_old = mysqli_fetch_assoc($q_cek_abs);
                $id_abs  = (int) $abs_old['id_absensi'];
                $set_upd = ["status='Hadir'"];

                if (in_array('status_kerja', $cols_abs_sg)) {
                    $sk_old = $abs_old['status_kerja'] ?? '';
                    if ($sk_old === '' || in_array($sk_old, ['Alpha', 'Tidak Hadir', 'Izin', 'Sakit', 'Cuti', 'TK'])) {
                        $set_upd[] = "status_kerja='WFO'";
                    }
                }
                if (in_array('status_verif', $cols_abs_sg)) {
                    $set_upd[] = "status_verif='Disetujui'";
                }

                if ($jk === 'Masuk' or $jk === 'Masuk & Pulang') {
                    if ($jm_baru !== "NULL") {
                        $set_upd[] = "jam_masuk=$jm_baru";
                    }
                    if (in_array('status_waktu', $cols_abs_sg)) {
                        $set_upd[] = "status_waktu='Tepat Waktu'";
                    }
                }
                if ($jk === 'Pulang' or $jk === 'Masuk & Pulang') {
                    if ($jp_baru !== "NULL") {
                        if (in_array('jam_keluar', $cols_abs_sg)) {
                            $set_upd[] = "jam_keluar=$jp_baru";
                        }
                        if (in_array('jam_pulang', $cols_abs_sg)) {
                            $set_upd[] = "jam_pulang=$jp_baru";
                        }
                    }
                }
                if (in_array('keterangan', $cols_abs_sg)) {
                    $ket_sg = mysqli_real_escape_string($koneksi, 'Sanggah Disetujui: ' . ($sg['jenis_kendala'] ?? 'Koreksi'));
                    $set_upd[] = "keterangan='$ket_sg'";
                }
                mysqli_query($koneksi, "UPDATE absensi SET " . implode(', ', $set_upd) . " WHERE id_absensi='$id_abs'");
            } else {
                // Insert record absensi baru jika belum ada log sama sekali di tanggal itu
                $map_ins = [
                    'id_pegawai' => "'$idp'",
                    'tanggal'    => "'$tgl_abs'",
                    'jam_masuk'  => $jm_baru,
                    'status'     => "'Hadir'",
                ];
                if (in_array('jam_keluar', $cols_abs_sg))   $map_ins['jam_keluar']   = $jp_baru;
                if (in_array('jam_pulang', $cols_abs_sg))   $map_ins['jam_pulang']   = $jp_baru;
                if (in_array('status_kerja', $cols_abs_sg)) $map_ins['status_kerja'] = "'WFO'";
                if (in_array('status_waktu', $cols_abs_sg)) $map_ins['status_waktu'] = "'Tepat Waktu'";
                if (in_array('status_verif', $cols_abs_sg)) $map_ins['status_verif'] = "'Disetujui'";
                if (in_array('keterangan', $cols_abs_sg)) {
                    $ket_sg = mysqli_real_escape_string($koneksi, 'Sanggah Disetujui: ' . ($sg['jenis_kendala'] ?? 'Koreksi'));
                    $map_ins['keterangan'] = "'$ket_sg'";
                }
                foreach ($meta_abs_sg as $fd => $mc) {
                    if (!isset($map_ins[$fd]) && ($mc['Null'] ?? '') === 'NO' && ($mc['Default'] ?? null) === null && stripos($mc['Extra'] ?? '', 'auto_increment') === false) {
                        $tp_m = strtolower((string)($mc['Type'] ?? ''));
                        if (strpos($tp_m, 'int') !== false || strpos($tp_m, 'decimal') !== false || strpos($tp_m, 'float') !== false) $map_ins[$fd] = "'0'";
                        elseif (strpos($tp_m, 'date') !== false) $map_ins[$fd] = "'$tgl_abs'";
                        elseif (strpos($tp_m, 'time') !== false) $map_ins[$fd] = "'07:30:00'";
                        else $map_ins[$fd] = "'-'";
                    }
                }
                $kol_ins = array_map(fn($c) => "`$c`", array_keys($map_ins));
                $val_ins = array_values($map_ins);
                mysqli_query($koneksi, "INSERT INTO absensi (" . implode(', ', $kol_ins) . ") VALUES (" . implode(', ', $val_ins) . ")");
            }

            mysqli_query($koneksi, "UPDATE sanggah_absensi SET status='Disetujui', catatan_admin='$catatan', diproses_oleh='$admin_nama' WHERE id_sanggah='$id_sanggah'");
            include_once '../config/notifikasi_pegawai.php';
            siapkanTabelNotifikasiPegawai($koneksi);
            $cat_sg_raw = trim($_POST['catatan_admin'] ?? '');
            $cat_sg_txt = ($cat_sg_raw !== '') ? " Catatan Admin: {$cat_sg_raw}." : "";
            tambahNotifJikaBelumAda(
                $koneksi,
                (int)$sg['id_pegawai'],
                "sg_abs_{$id_sanggah}_Disetujui",
                "Sanggah Presensi Disetujui ✓",
                "Pengajuan sanggah presensi tanggal " . date('d/m/Y', strtotime($sg['tanggal_absen'])) . " telah disetujui oleh Admin dan data kehadiran Anda sudah diperbarui.{$cat_sg_txt}",
                'success',
                'sanggah_absensi.php'
            );
            $pesan_sukses = "Pengajuan sanggah disetujui dan data kehadiran pegawai telah otomatis diperbarui.";
        } elseif ($aksi === 'Ditolak') {
            mysqli_query($koneksi, "UPDATE sanggah_absensi SET status='Ditolak', catatan_admin='$catatan', diproses_oleh='$admin_nama' WHERE id_sanggah='$id_sanggah'");
            include_once '../config/notifikasi_pegawai.php';
            siapkanTabelNotifikasiPegawai($koneksi);
            $cat_sg_raw = trim($_POST['catatan_admin'] ?? '');
            $cat_sg_txt = ($cat_sg_raw !== '') ? " Catatan Admin: {$cat_sg_raw}." : "";
            tambahNotifJikaBelumAda(
                $koneksi,
                (int)$sg['id_pegawai'],
                "sg_abs_{$id_sanggah}_Ditolak",
                "Sanggah Presensi Ditolak",
                "Pengajuan sanggah presensi tanggal " . date('d/m/Y', strtotime($sg['tanggal_absen'])) . " ditolak oleh Admin.{$cat_sg_txt}",
                'danger',
                'sanggah_absensi.php'
            );
            $pesan_sukses = "Pengajuan sanggah telah ditolak.";
        }
    }
}

$set_sg = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT * FROM pengaturan_sanggah WHERE id=1"));
$filter_status = $_GET['status'] ?? 'Semua';
$where_st = "";
if (in_array($filter_status, ['Menunggu', 'Disetujui', 'Ditolak'])) {
    $st_esc = mysqli_real_escape_string($koneksi, $filter_status);
    $where_st = "WHERE s.status = '$st_esc'";
}

$q_list = mysqli_query($koneksi, "
    SELECT s.*, p.nama, p.nip, j.nama_jabatan 
    FROM sanggah_absensi s
    JOIN pegawai p ON s.id_pegawai = p.id_pegawai
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    $where_st
    ORDER BY FIELD(s.status, 'Menunggu', 'Disetujui', 'Ditolak'), s.created_at DESC
");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengaturan &amp; Verifikasi Sanggah Presensi - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: Arial, sans-serif; }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div>
                    <h4 class="fw-bold mb-0">Pengaturan &amp; Verifikasi Sanggah Presensi</h4>
                    <small class="text-muted">Kelola pengajuan koreksi absensi pegawai akibat kendala jaringan atau lupa melakukan presensi</small>
                </div>
                <?php if (!$is_super_admin): ?>
                    <span class="badge bg-secondary-subtle text-secondary border px-3 py-2">Mode Baca-Saja</span>
                <?php endif; ?>
            </div>

            <?php if ($pesan_sukses): ?>
                <div class="alert alert-success alert-dismissible fade show py-2 small" role="alert">
                    <?= htmlspecialchars($pesan_sukses); ?>
                    <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if ($pesan_error): ?>
                <div class="alert alert-danger alert-dismissible fade show py-2 small" role="alert">
                    <?= htmlspecialchars($pesan_error); ?>
                    <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (!$is_super_admin): ?>
                <div class="alert alert-info py-2 small border-0 shadow-sm">
                    <i class="bi bi-eye me-1"></i><strong>Mode Pantau (Read-Only):</strong> Anda hanya dapat melihat daftar pengajuan sanggah. Perubahan pengaturan atau persetujuan/penolakan hanya dapat dilakukan oleh <strong>Super Admin</strong>.
                </div>
            <?php endif; ?>

            <?php if ($is_super_admin): ?>
            <!-- Pengaturan Kuota Batas Pengajuan Sanggah -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold text-primary mb-0">Pengaturan Batas Pengajuan Sanggah Pegawai</h6>
                </div>
                <div class="card-body">
                    <form method="POST" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold mb-1">Maksimal Pengajuan Sanggah dalam 1 Bulan</label>
                            <div class="input-group input-group-sm">
                                <input type="number" name="batas_per_bulan" min="1" max="31" class="form-control" value="<?= (int)$set_sg['batas_per_bulan']; ?>" required>
                                <span class="input-group-text">kali / bulan per pegawai</span>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold mb-1">Batas Waktu Pengajuan Setelah Tanggal Absen</label>
                            <div class="input-group input-group-sm">
                                <input type="number" name="batas_hari_mundur" min="1" max="30" class="form-control" value="<?= (int)$set_sg['batas_hari_mundur']; ?>" required>
                                <span class="input-group-text">hari kalender</span>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" name="simpan_setting" class="btn btn-primary btn-sm fw-bold px-4">Simpan Pengaturan</button>
                        </div>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <!-- Filter & Daftar Pengajuan Sanggah -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h6 class="fw-bold mb-0">Daftar Pengajuan Sanggah Pegawai</h6>
                    <div class="btn-group btn-group-sm">
                        <a href="?status=Semua" class="btn <?= ($filter_status == 'Semua') ? 'btn-primary' : 'btn-outline-primary'; ?>">Semua</a>
                        <a href="?status=Menunggu" class="btn <?= ($filter_status == 'Menunggu') ? 'btn-warning fw-bold' : 'btn-outline-warning text-dark'; ?>">Menunggu</a>
                        <a href="?status=Disetujui" class="btn <?= ($filter_status == 'Disetujui') ? 'btn-success' : 'btn-outline-success'; ?>">Disetujui</a>
                        <a href="?status=Ditolak" class="btn <?= ($filter_status == 'Ditolak') ? 'btn-danger' : 'btn-outline-danger'; ?>">Ditolak</a>
                    </div>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle" style="font-size: 0.88rem;">
                            <thead class="table-light">
                                <tr>
                                    <th width="4%" class="text-center">No</th>
                                    <th width="18%">Pegawai</th>
                                    <th width="12%">Tanggal Absen</th>
                                    <th width="16%">Kendala &amp; Koreksi</th>
                                    <th width="14%">Usulan Jam</th>
                                    <th width="18%">Alasan &amp; Bukti</th>
                                    <th width="18%" class="text-center">Status &amp; Verifikasi</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php
                            if ($q_list and mysqli_num_rows($q_list) > 0):
                                $no = 1;
                                while ($row = mysqli_fetch_assoc($q_list)):
                                    $badge_cls = 'bg-warning text-dark';
                                    if ($row['status'] === 'Disetujui') $badge_cls = 'bg-success';
                                    elseif ($row['status'] === 'Ditolak') $badge_cls = 'bg-danger';
                            ?>
                                <tr>
                                    <td class="text-center"><?= $no++; ?></td>
                                    <td>
                                        <strong><?= htmlspecialchars($row['nama']); ?></strong><br>
                                        <small class="text-muted">NIP: <?= htmlspecialchars($row['nip']); ?></small>
                                    </td>
                                    <td class="fw-bold"><?= date('d/m/Y', strtotime($row['tanggal_absen'])); ?></td>
                                    <td>
                                        <span class="badge bg-info text-dark mb-1"><?= htmlspecialchars($row['jenis_kendala']); ?></span><br>
                                        <small class="fw-semibold">Koreksi: <?= htmlspecialchars($row['jenis_koreksi']); ?></small>
                                    </td>
                                    <td>
                                        <?php if (!empty($row['jam_masuk_usulan'])): ?>
                                            <div>Masuk: <strong><?= substr($row['jam_masuk_usulan'], 0, 5); ?></strong></div>
                                        <?php endif; ?>
                                        <?php if (!empty($row['jam_keluar_usulan'])): ?>
                                            <div>Pulang: <strong><?= substr($row['jam_keluar_usulan'], 0, 5); ?></strong></div>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div class="mb-1"><?= nl2br(htmlspecialchars($row['alasan'])); ?></div>
                                        <?php if (!empty($row['bukti_file'])): ?>
                                            <a href="../uploads/sanggah/<?= urlencode($row['bukti_file']); ?>" target="_blank" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size: 0.78rem;">Lihat Bukti</a>
                                        <?php endif; ?>
                                    </td>
                                    <td class="text-center">
                                        <span class="badge <?= $badge_cls; ?> mb-2"><?= htmlspecialchars($row['status']); ?></span>
                                        <?php if ($row['status'] === 'Menunggu'): ?>
                                            <?php if ($is_super_admin): ?>
                                                <form method="POST" class="text-start border-top pt-2 mt-1">
                                                    <input type="hidden" name="id_sanggah" value="<?= $row['id_sanggah']; ?>">
                                                    <input type="text" name="catatan_admin" class="form-control form-control-sm mb-1" placeholder="Catatan verifikasi (opsional)">
                                                    <div class="d-flex gap-1">
                                                        <button type="submit" name="proses_sanggah" onclick="this.form.aksi_status.value='Disetujui'" class="btn btn-success btn-sm w-50 fw-semibold">Setujui</button>
                                                        <button type="submit" name="proses_sanggah" onclick="this.form.aksi_status.value='Ditolak'" class="btn btn-danger btn-sm w-50 fw-semibold">Tolak</button>
                                                        <input type="hidden" name="aksi_status" value="">
                                                    </div>
                                                </form>
                                            <?php else: ?>
                                                <div class="small text-muted fst-italic border-top pt-2 mt-1">Hanya Super Admin</div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <?php if (!empty($row['catatan_admin'])): ?>
                                                <div class="small text-muted fst-italic">"<?= htmlspecialchars($row['catatan_admin']); ?>"</div>
                                            <?php endif; ?>
                                            <small class="text-muted d-block" style="font-size: 0.75rem;">Oleh: <?= htmlspecialchars($row['diproses_oleh'] ?? '-'); ?></small>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php
                                endwhile;
                            else:
                            ?>
                                <tr><td colspan="7" class="text-center text-muted py-3">Belum ada pengajuan sanggah absensi.</td></tr>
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