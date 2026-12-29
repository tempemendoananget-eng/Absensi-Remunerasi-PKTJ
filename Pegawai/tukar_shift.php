<?php
session_start();
include '../config/koneksi.php';

if (empty($_SESSION['status']) or $_SESSION['status'] !== 'login' or empty($_SESSION['id_pegawai'])) {
    header("Location: ../auth/login.php");
    exit;
}

date_default_timezone_set('Asia/Jakarta');
$id_pegawai = (int) $_SESSION['id_pegawai'];

// Pastikan tabel pengajuan tukar shift & jadwal shift tersedia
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

$pegawai = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT * FROM pegawai WHERE id_pegawai='$id_pegawai'"));
$tipe_kerja = $pegawai['tipe_kerja'] ?? 'Reguler';

// Helper mengambil jadwal shift pegawai pada tanggal tertentu
function getJadwalTanggal($koneksi, $pid, $tgl) {
    $q = mysqli_query($koneksi, "SELECT jsp.is_libur, jsp.id_jam, jk.nama_jadwal 
                                 FROM jadwal_shift_pegawai jsp 
                                 LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam 
                                 WHERE jsp.id_pegawai='$pid' AND jsp.tanggal='$tgl'");
    if ($q and mysqli_num_rows($q) > 0) {
        $d = mysqli_fetch_assoc($q);
        if ((int)$d['is_libur'] == 1) return ['id_jam' => 0, 'label' => 'Libur Shift'];
        return ['id_jam' => (int)$d['id_jam'], 'label' => $d['nama_jadwal'] ?? 'Shift Terjadwal'];
    }
    $q_lib = mysqli_query($koneksi, "SELECT id FROM jadwal_libur_shift WHERE id_pegawai='$pid' AND tanggal='$tgl'");
    if ($q_lib and mysqli_num_rows($q_lib) > 0) {
        return ['id_jam' => 0, 'label' => 'Libur Shift'];
    }
    $qp_u = @mysqli_query($koneksi, "SELECT unit_shift FROM pegawai WHERE id_pegawai='$pid' LIMIT 1");
    $rp_u = ($qp_u) ? mysqli_fetch_assoc($qp_u) : null;
    $u_peg = (($rp_u['unit_shift'] ?? '') === 'Poliklinik') ? 'Poliklinik' : 'Pusbangkar';
    $q_def = @mysqli_query($koneksi, "SELECT id_jam, nama_jadwal FROM jam_kerja WHERE kategori='Shift' AND (unit_shift='$u_peg' OR unit_shift='Semua' OR unit_shift='' OR unit_shift IS NULL) ORDER BY (unit_shift='$u_peg') DESC, id_jam ASC LIMIT 1");
    if (!$q_def || mysqli_num_rows($q_def) === 0) {
        $q_def = mysqli_query($koneksi, "SELECT id_jam, nama_jadwal FROM jam_kerja WHERE kategori='Shift' ORDER BY id_jam ASC LIMIT 1");
    }
    if ($q_def and $dd = mysqli_fetch_assoc($q_def)) {
        return ['id_jam' => (int)$dd['id_jam'], 'label' => $dd['nama_jadwal']];
    }
    return ['id_jam' => 0, 'label' => 'Shift Default'];
}

// Proses Simpan Pengajuan Tukar Shift
if (isset($_POST['ajukan_tukar'])) {
    $id_pengganti = (int) ($_POST['id_pengganti'] ?? 0);
    $tgl_tukar    = mysqli_real_escape_string($koneksi, $_POST['tanggal_tukar'] ?? '');
    $alasan       = mysqli_real_escape_string($koneksi, trim($_POST['alasan'] ?? ''));

    if ($tipe_kerja != 'Shift') {
        $error = "Fitur tukar shift hanya berlaku untuk pegawai dengan pola kerja <b>Shift</b>.";
    } elseif ($id_pengganti <= 0 or $id_pengganti == $id_pegawai) {
        $error = "Pilih rekan pegawai shift pengganti yang valid.";
    } elseif (empty($tgl_tukar) or $tgl_tukar < date('Y-m-d')) {
        $error = "Tanggal tukar shift tidak valid atau sudah terlewat.";
    } elseif (empty($alasan)) {
        $error = "Alasan pengajuan tukar shift wajib diisi.";
    } else {
        // Cek apakah sudah ada pengajuan aktif pada tanggal tersebut
        $cek_dup = mysqli_query($koneksi, "SELECT id_tukar FROM pengajuan_tukar_shift WHERE id_pengaju='$id_pegawai' AND tanggal_tukar='$tgl_tukar' AND status='Menunggu'");
        if ($cek_dup and mysqli_num_rows($cek_dup) > 0) {
            $error = "Anda sudah memiliki pengajuan tukar shift yang masih menunggu persetujuan pada tanggal tersebut.";
        } else {
            $jdw_pengaju   = getJadwalTanggal($koneksi, $id_pegawai, $tgl_tukar);
            $jdw_pengganti = getJadwalTanggal($koneksi, $id_pengganti, $tgl_tukar);

            // Jadwal ditukar: pengaju mengambil jadwal pengganti, pengganti mengambil jadwal pengaju
            $id_jam_pengaju_baru   = (int) $jdw_pengganti['id_jam'];
            $id_jam_pengganti_baru = (int) $jdw_pengaju['id_jam'];

            $sql = "INSERT INTO pengajuan_tukar_shift 
                    (id_pengaju, id_pengganti, tanggal_tukar, id_jam_pengaju_baru, id_jam_pengganti_baru, alasan, status) 
                    VALUES 
                    ('$id_pegawai', '$id_pengganti', '$tgl_tukar', '$id_jam_pengaju_baru', '$id_jam_pengganti_baru', '$alasan', 'Menunggu')";
            if (mysqli_query($koneksi, $sql)) {
                header("Location: tukar_shift.php?ok=1");
                exit;
            }
            $error = "Gagal mengirim pengajuan: " . mysqli_error($koneksi);
        }
    }
}

// Daftar rekan sesama pegawai Shift pada unit yang sama (Pusbangkar / Poliklinik)
$unit_peg_login = (($pegawai['unit_shift'] ?? '') === 'Poliklinik') ? 'Poliklinik' : 'Pusbangkar';
$rekan_shift = mysqli_query($koneksi, "SELECT id_pegawai, nama, nip FROM pegawai WHERE tipe_kerja='Shift' AND id_pegawai != '$id_pegawai' AND (CASE WHEN LOWER(TRIM(unit_shift)) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END) = '$unit_peg_login' ORDER BY nama ASC");

// Riwayat pengajuan tukar shift pegawai ini
$riwayat = mysqli_query($koneksi, "SELECT t.*, p1.nama AS nama_pengaju, p2.nama AS nama_pengganti,
                                   jk1.nama_jadwal AS shift_pengaju_baru, jk2.nama_jadwal AS shift_pengganti_baru
                                   FROM pengajuan_tukar_shift t
                                   JOIN pegawai p1 ON t.id_pengaju = p1.id_pegawai
                                   JOIN pegawai p2 ON t.id_pengganti = p2.id_pegawai
                                   LEFT JOIN jam_kerja jk1 ON t.id_jam_pengaju_baru = jk1.id_jam
                                   LEFT JOIN jam_kerja jk2 ON t.id_jam_pengganti_baru = jk2.id_jam
                                   WHERE t.id_pengaju='$id_pegawai' OR t.id_pengganti='$id_pegawai'
                                   ORDER BY t.created_at DESC");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengajuan Tukar Shift - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
<?php include 'navbar_pegawai.php'; ?>

<div class="container pb-5">
    <div class="row g-4">
        <div class="col-md-5">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold py-3">Form Pengajuan Tukar Jadwal Shift</div>
                <div class="card-body">
                    <?php
                    if (isset($_GET['ok'])) echo '<div class="alert alert-success small">Pengajuan tukar shift berhasil dikirim dan menunggu persetujuan Admin.</div>';
                    if (isset($error)) echo '<div class="alert alert-danger small">' . $error . '</div>';
                    ?>

                    <?php if ($tipe_kerja != 'Shift'): ?>
                        <div class="alert alert-warning mb-0 small">
                            Akun Anda terdaftar dengan pola kerja <strong>Reguler</strong>. Pengajuan tukar shift hanya tersedia untuk pegawai <strong>Shift</strong>.
                        </div>
                    <?php else: ?>
                        <form method="POST">
                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Tanggal Tukar Shift</label>
                                <input type="date" name="tanggal_tukar" class="form-control" min="<?= date('Y-m-d'); ?>" value="<?= date('Y-m-d'); ?>" required>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Rekan Pengganti (Sesama Pegawai Shift)</label>
                                <select name="id_pengganti" class="form-select" required>
                                    <option value="">-- Pilih Pegawai Pengganti --</option>
                                    <?php
                                    if ($rekan_shift) {
                                        while ($rs = mysqli_fetch_assoc($rekan_shift)) {
                                            echo "<option value='{$rs['id_pegawai']}'>" . htmlspecialchars($rs['nama']) . " ({$rs['nip']})</option>";
                                        }
                                    }
                                    ?>
                                </select>
                                <small class="text-muted" style="font-size:11px;">Jadwal shift Anda dan rekan pengganti pada tanggal tersebut akan saling ditukar setelah disetujui Admin.</small>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-semibold">Alasan Tukar Shift</label>
                                <textarea name="alasan" class="form-control" rows="3" placeholder="Tuliskan alasan keperluan tukar jadwal shift..." required></textarea>
                            </div>
                            <button type="submit" name="ajukan_tukar" class="btn btn-primary w-100 fw-bold">Kirim Pengajuan Tukar Shift</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-md-7">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold py-3">Riwayat Pengajuan Tukar Shift</div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Tanggal</th>
                                    <th>Pengaju &amp; Pengganti</th>
                                    <th>Hasil Tukar Jadwal</th>
                                    <th>Alasan</th>
                                    <th class="pe-3">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if ($riwayat and mysqli_num_rows($riwayat) > 0): ?>
                                <?php while ($rw = mysqli_fetch_assoc($riwayat)): 
                                    $st = $rw['status'];
                                    $bg = ($st == 'Disetujui') ? 'bg-success' : (($st == 'Ditolak') ? 'bg-danger' : 'bg-warning text-dark');
                                    $lbl_p1 = $rw['id_jam_pengaju_baru'] > 0 ? ($rw['shift_pengaju_baru'] ?? 'Shift') : 'Libur Shift';
                                    $lbl_p2 = $rw['id_jam_pengganti_baru'] > 0 ? ($rw['shift_pengganti_baru'] ?? 'Shift') : 'Libur Shift';
                                ?>
                                <tr>
                                    <td class="ps-3 text-nowrap"><?= date('d/m/Y', strtotime($rw['tanggal_tukar'])); ?></td>
                                    <td>
                                        <div><b>Pengaju:</b> <?= htmlspecialchars($rw['nama_pengaju']); ?></div>
                                        <div><b>Pengganti:</b> <?= htmlspecialchars($rw['nama_pengganti']); ?></div>
                                    </td>
                                    <td>
                                        <div><?= htmlspecialchars($rw['nama_pengaju']); ?> → <span class="badge bg-info text-dark"><?= htmlspecialchars($lbl_p1); ?></span></div>
                                        <div class="mt-1"><?= htmlspecialchars($rw['nama_pengganti']); ?> → <span class="badge bg-secondary"><?= htmlspecialchars($lbl_p2); ?></span></div>
                                    </td>
                                    <td>
                                        <?= htmlspecialchars($rw['alasan']); ?>
                                        <?php if (!empty($rw['catatan_admin'])): ?>
                                            <div class="text-muted mt-1"><i>Catatan Admin: <?= htmlspecialchars($rw['catatan_admin']); ?></i></div>
                                        <?php endif; ?>
                                    </td>
                                    <td class="pe-3"><span class="badge <?= $bg; ?>"><?= htmlspecialchars($st); ?></span></td>
                                </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr><td colspan="5" class="text-center py-4 text-muted">Belum ada riwayat pengajuan tukar shift.</td></tr>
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