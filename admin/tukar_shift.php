<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'tukar_shift');

date_default_timezone_set('Asia/Jakarta');

// Pastikan tabel tersedia
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengajuan_tukar_shift` (
    `id_tukar` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pengaju` INT NOT NULL,
    `id_pengganti` INT NOT NULL,
    `tanggal_tukar` DATE NOT NULL,
    `id_jam_pengaju_baru` INT DEFAULT NULL,
    `id_jam_pengganti_baru` INT DEFAULT NULL,
    `alasan` TEXT NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'Menunggu',
    `catatan_admin` VARCHAR(255) DEFAULT NULL,
    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
)");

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

// Helper menerapkan jadwal shift baru ke tabel jadwal_shift_pegawai & jadwal_libur_shift
function terapkanJadwalShift($koneksi, $id_peg, $tgl, $id_jam_baru) {
    if ($id_jam_baru <= 0) {
        mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$id_peg', '$tgl', NULL, 1)");
        mysqli_query($koneksi, "REPLACE INTO jadwal_libur_shift (id_pegawai, tanggal, keterangan) VALUES ('$id_peg', '$tgl', 'Libur (Tukar Shift)')");
    } else {
        mysqli_query($koneksi, "REPLACE INTO jadwal_shift_pegawai (id_pegawai, tanggal, id_jam, is_libur) VALUES ('$id_peg', '$tgl', '$id_jam_baru', 0)");
        mysqli_query($koneksi, "DELETE FROM jadwal_libur_shift WHERE id_pegawai='$id_peg' AND tanggal='$tgl'");
    }
}

$unit_kunci_ts = function_exists('getUnitShiftKhususRole') ? getUnitShiftKhususRole($koneksi) : null;
$where_unit_ts = ($unit_kunci_ts !== null) ? "WHERE p1.unit_shift = '" . mysqli_real_escape_string($koneksi, $unit_kunci_ts) . "'" : "";

// Proses Persetujuan / Penolakan Admin (terkunci sesuai hak unit jika Admin Poliklinik / Admin Pusbangkar)
if (isset($_POST['proses_tukar'])) {
    $id_tukar = (int) ($_POST['id_tukar'] ?? 0);
    $aksi     = $_POST['aksi_keputusan'] ?? '';
    $catatan  = mysqli_real_escape_string($koneksi, trim($_POST['catatan_admin'] ?? ''));
    $and_unit_post = ($unit_kunci_ts !== null)
        ? " AND p1.unit_shift = '" . mysqli_real_escape_string($koneksi, $unit_kunci_ts) . "'"
        : "";

    $q_tk = mysqli_query($koneksi, "SELECT t.* FROM pengajuan_tukar_shift t
                                    INNER JOIN pegawai p1 ON t.id_pengaju = p1.id_pegawai
                                    WHERE t.id_tukar='$id_tukar' AND t.status='Menunggu'{$and_unit_post}");
    if ($q_tk and $dt = mysqli_fetch_assoc($q_tk)) {
        $tgl   = $dt['tanggal_tukar'];
        $p1    = (int) $dt['id_pengaju'];
        $p2    = (int) $dt['id_pengganti'];
        $tgl_f = date('d/m/Y', strtotime($tgl));
        $cat_r = trim($_POST['catatan_admin'] ?? '');
        $cat_t = ($cat_r !== '') ? " Catatan Admin: {$cat_r}." : "";
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        if ($aksi === 'Disetujui') {
            $jam1  = (int) $dt['id_jam_pengaju_baru'];
            $jam2  = (int) $dt['id_jam_pengganti_baru'];

            // Tukar jadwal kedua pegawai di database
            terapkanJadwalShift($koneksi, $p1, $tgl, $jam1);
            terapkanJadwalShift($koneksi, $p2, $tgl, $jam2);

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
                                            JOIN pegawai p1 ON t.id_pengaju = p1.id_pegawai
                                            JOIN pegawai p2 ON t.id_pengganti = p2.id_pegawai
                                            LEFT JOIN jam_kerja jk1 ON t.id_jam_pengaju_baru = jk1.id_jam
                                            LEFT JOIN jam_kerja jk2 ON t.id_jam_pengganti_baru = jk2.id_jam
                                            $where_unit_ts
                                            ORDER BY FIELD(t.status, 'Menunggu', 'Disetujui', 'Ditolak'), t.created_at DESC");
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
            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h4 class="fw-bold mb-1">Persetujuan Pengajuan Tukar Shift</h4>
                    <small class="text-muted">Kelola permohonan pertukaran jadwal kerja antar pegawai Shift</small>
                </div>
            </div>

            <?php
            if (isset($_GET['msg']) and $_GET['msg'] == 'approved') {
                echo '<div class="alert alert-success">✓ Pengajuan tukar shift <strong>disetujui</strong>. Jadwal kedua pegawai pada tanggal tersebut otomatis diperbarui!</div>';
            } elseif (isset($_GET['msg']) and $_GET['msg'] == 'rejected') {
                echo '<div class="alert alert-warning">Pengajuan tukar shift telah <strong>ditolak</strong>.</div>';
            }
            ?>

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
                                ?>
                                <tr>
                                    <td class="ps-3"><?= $no++; ?></td>
                                    <td class="fw-semibold text-nowrap"><?= date('d/m/Y', strtotime($row['tanggal_tukar'])); ?></td>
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
                                        <?php if ($st == 'Menunggu'): ?>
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