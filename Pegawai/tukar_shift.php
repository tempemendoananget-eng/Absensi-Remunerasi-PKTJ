<?php
session_start();
include '../config/koneksi.php';

if (empty($_SESSION['status']) or $_SESSION['status'] !== 'login' or empty($_SESSION['id_pegawai'])) {
    header("Location: ../auth/login.php");
    exit;
}

date_default_timezone_set('Asia/Jakarta');
$id_pegawai = (int) $_SESSION['id_pegawai'];

// Pastikan tabel pengajuan tukar shift, jadwal shift, libur shift & kolom pendukung tersinkron otomatis (migrasi aman cPanel)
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

$cols_pts_pgw = [];
$q_cols_pts_pgw = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pengajuan_tukar_shift`");
if ($q_cols_pts_pgw) {
    while ($rcp = mysqli_fetch_assoc($q_cols_pts_pgw)) {
        $cols_pts_pgw[$rcp['Field']] = $rcp;
    }
}
if (!isset($cols_pts_pgw['id_pengganti'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_pengganti` INT NOT NULL DEFAULT 0 AFTER `id_pengaju`");
} elseif (($cols_pts_pgw['id_pengganti']['Default'] ?? null) === null && strtoupper((string)($cols_pts_pgw['id_pengganti']['Null'] ?? '')) === 'NO') {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` MODIFY COLUMN `id_pengganti` INT NOT NULL DEFAULT 0");
}
if (!isset($cols_pts_pgw['id_rekan'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_rekan` INT NOT NULL DEFAULT 0 AFTER `id_pengganti`");
} elseif (($cols_pts_pgw['id_rekan']['Default'] ?? null) === null && strtoupper((string)($cols_pts_pgw['id_rekan']['Null'] ?? '')) === 'NO') {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` MODIFY COLUMN `id_rekan` INT NOT NULL DEFAULT 0");
}
if (!isset($cols_pts_pgw['id_jam_pengaju_baru'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_jam_pengaju_baru` INT DEFAULT NULL");
}
if (!isset($cols_pts_pgw['id_jam_pengganti_baru'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `id_jam_pengganti_baru` INT DEFAULT NULL");
}
if (!isset($cols_pts_pgw['catatan_admin'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `catatan_admin` VARCHAR(255) DEFAULT NULL");
}
if (!isset($cols_pts_pgw['created_at'])) {
    @mysqli_query($koneksi, "ALTER TABLE `pengajuan_tukar_shift` ADD COLUMN `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP");
}
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_pengganti` = `id_rekan` WHERE (`id_pengganti` IS NULL OR `id_pengganti` = 0) AND `id_rekan` > 0");
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `id_rekan` = `id_pengganti` WHERE (`id_rekan` IS NULL OR `id_rekan` = 0) AND `id_pengganti` > 0");
@mysqli_query($koneksi, "UPDATE `pengajuan_tukar_shift` SET `status` = 'Menunggu' WHERE `status` = 'Pending' OR `status` IS NULL OR TRIM(`status`) = ''");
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

$cek_col_up_pgw = @mysqli_query($koneksi, "SHOW COLUMNS FROM `pegawai` LIKE 'unit_shift'");
if ($cek_col_up_pgw && mysqli_num_rows($cek_col_up_pgw) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `pegawai` ADD COLUMN `unit_shift` VARCHAR(30) NOT NULL DEFAULT 'Pusbangkar'");
}
$cek_col_ujk_pgw = @mysqli_query($koneksi, "SHOW COLUMNS FROM `jam_kerja` LIKE 'unit_shift'");
if ($cek_col_ujk_pgw && mysqli_num_rows($cek_col_ujk_pgw) === 0) {
    @mysqli_query($koneksi, "ALTER TABLE `jam_kerja` ADD COLUMN `unit_shift` VARCHAR(30) NOT NULL DEFAULT 'Semua'");
}

$pegawai = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT * FROM pegawai WHERE id_pegawai='$id_pegawai'"));
$tipe_kerja_raw = trim((string)($pegawai['tipe_kerja'] ?? 'Reguler'));
$is_pegawai_shift = (strcasecmp($tipe_kerja_raw, 'Shift') === 0);
if (!$is_pegawai_shift) {
    $q_cek_plot_sh = @mysqli_query($koneksi, "SELECT id FROM jadwal_shift_pegawai WHERE id_pegawai='$id_pegawai' LIMIT 1");
    if ($q_cek_plot_sh && mysqli_num_rows($q_cek_plot_sh) > 0) {
        $is_pegawai_shift = true;
    }
}
$tipe_kerja = $is_pegawai_shift ? 'Shift' : 'Reguler';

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
    $u_peg = (strtolower(trim((string)($rp_u['unit_shift'] ?? ''))) === 'poliklinik') ? 'Poliklinik' : 'Pusbangkar';
    $q_def = @mysqli_query($koneksi, "SELECT id_jam, nama_jadwal FROM jam_kerja WHERE kategori='Shift' AND (unit_shift='$u_peg' OR unit_shift='Semua' OR unit_shift='' OR unit_shift IS NULL) ORDER BY (unit_shift='$u_peg') DESC, id_jam ASC LIMIT 1");
    if (!$q_def || mysqli_num_rows($q_def) === 0) {
        $q_def = mysqli_query($koneksi, "SELECT id_jam, nama_jadwal FROM jam_kerja WHERE kategori='Shift' ORDER BY id_jam ASC LIMIT 1");
    }
    if ($q_def and $dd = mysqli_fetch_assoc($q_def)) {
        return ['id_jam' => (int)$dd['id_jam'], 'label' => $dd['nama_jadwal']];
    }
    return ['id_jam' => 0, 'label' => 'Shift Default'];
}

// Proses Batalkan Pengajuan Tukar Shift (selama masih Menunggu)
if (isset($_POST['batalkan_tukar'])) {
    $id_batal = (int)($_POST['id_tukar_batal'] ?? 0);
    if ($id_batal > 0) {
        mysqli_query($koneksi, "DELETE FROM pengajuan_tukar_shift WHERE id_tukar='$id_batal' AND id_pengaju='$id_pegawai' AND status IN ('Menunggu','Pending')");
        header("Location: tukar_shift.php?batal=1");
        exit;
    }
}

// Proses Simpan Pengajuan Tukar Shift
if (isset($_POST['ajukan_tukar'])) {
    $id_pengganti = (int) ($_POST['id_pengganti'] ?? 0);
    $tgl_tukar    = mysqli_real_escape_string($koneksi, trim($_POST['tanggal_tukar'] ?? ''));
    $alasan       = mysqli_real_escape_string($koneksi, trim($_POST['alasan'] ?? ''));

    if ($tipe_kerja != 'Shift') {
        $error = "Fitur tukar shift hanya berlaku untuk pegawai dengan pola kerja <b>Shift</b>.";
    } elseif ($id_pengganti <= 0 or $id_pengganti == $id_pegawai) {
        $error = "Pilih rekan pegawai shift pengganti yang valid.";
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_tukar) or $tgl_tukar < date('Y-m-d')) {
        $error = "Tanggal tukar shift tidak valid atau sudah terlewat.";
    } elseif (empty($alasan)) {
        $error = "Alasan pengajuan tukar shift wajib diisi.";
    } else {
        // Cek apakah sudah ada pengajuan aktif pada tanggal tersebut
        $cek_dup = mysqli_query($koneksi, "SELECT id_tukar FROM pengajuan_tukar_shift WHERE id_pengaju='$id_pegawai' AND tanggal_tukar='$tgl_tukar' AND status IN ('Menunggu','Pending')");
        if ($cek_dup and mysqli_num_rows($cek_dup) > 0) {
            $error = "Anda sudah memiliki pengajuan tukar shift yang masih menunggu persetujuan pada tanggal tersebut.";
        } else {
            $jdw_pengaju   = getJadwalTanggal($koneksi, $id_pegawai, $tgl_tukar);
            $jdw_pengganti = getJadwalTanggal($koneksi, $id_pengganti, $tgl_tukar);

            // Jadwal ditukar: pengaju mengambil jadwal pengganti, pengganti mengambil jadwal pengaju
            $id_jam_pengaju_baru   = (int) $jdw_pengganti['id_jam'];
            $id_jam_pengganti_baru = (int) $jdw_pengaju['id_jam'];

            // Isi kedua kolom id_pengganti & id_rekan agar kompatibel penuh di seluruh menu Admin (Tukar Shift & Master Jadwal)
            $sql = "INSERT INTO pengajuan_tukar_shift 
                    (id_pengaju, id_pengganti, id_rekan, tanggal_tukar, id_jam_pengaju_baru, id_jam_pengganti_baru, alasan, status) 
                    VALUES 
                    ('$id_pegawai', '$id_pengganti', '$id_pengganti', '$tgl_tukar', '$id_jam_pengaju_baru', '$id_jam_pengganti_baru', '$alasan', 'Menunggu')";
            try {
                if (mysqli_query($koneksi, $sql)) {
                    header("Location: tukar_shift.php?ok=1");
                    exit;
                }
                $error = "Gagal mengirim pengajuan: " . mysqli_error($koneksi);
            } catch (Throwable $e) {
                $error = "Gagal menyimpan pengajuan tukar shift: " . htmlspecialchars($e->getMessage());
            }
        }
    }
}

// Daftar rekan sesama pegawai Shift pada unit yang sama (Pusbangkar / Poliklinik)
$unit_peg_login = (strtolower(trim((string)($pegawai['unit_shift'] ?? ''))) === 'poliklinik') ? 'Poliklinik' : 'Pusbangkar';
$rekan_shift = mysqli_query($koneksi, "SELECT id_pegawai, nama, nip FROM pegawai WHERE LOWER(TRIM(COALESCE(tipe_kerja,'')))='shift' AND id_pegawai != '$id_pegawai' AND (CASE WHEN LOWER(TRIM(COALESCE(unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END) = '$unit_peg_login' ORDER BY nama ASC");

// Riwayat pengajuan tukar shift pegawai ini
$riwayat = mysqli_query($koneksi, "SELECT t.*, p1.nama AS nama_pengaju, p2.nama AS nama_pengganti,
                                   jk1.nama_jadwal AS shift_pengaju_baru, jk2.nama_jadwal AS shift_pengganti_baru
                                   FROM pengajuan_tukar_shift t
                                   INNER JOIN pegawai p1 ON t.id_pengaju = p1.id_pegawai
                                   INNER JOIN pegawai p2 ON COALESCE(NULLIF(t.id_pengganti, 0), t.id_rekan) = p2.id_pegawai
                                   LEFT JOIN jam_kerja jk1 ON t.id_jam_pengaju_baru = jk1.id_jam
                                   LEFT JOIN jam_kerja jk2 ON t.id_jam_pengganti_baru = jk2.id_jam
                                   WHERE t.id_pengaju='$id_pegawai' OR t.id_pengganti='$id_pegawai' OR t.id_rekan='$id_pegawai'
                                   ORDER BY t.id_tukar DESC");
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
                    if (isset($_GET['ok'])) echo '<div class="alert alert-success small">✓ Pengajuan tukar shift berhasil dikirim dan sudah masuk ke antrean persetujuan Admin.</div>';
                    if (isset($_GET['batal'])) echo '<div class="alert alert-info small">Pengajuan tukar shift berhasil dibatalkan.</div>';
                    if (isset($error)) echo '<div class="alert alert-danger small">' . $error . '</div>';
                    ?>

                    <?php if ($tipe_kerja != 'Shift'): ?>
                        <div class="alert alert-warning mb-0 small">
                            Akun Anda terdaftar dengan pola kerja <strong>Reguler</strong>. Pengajuan tukar shift hanya tersedia untuk pegawai <strong>Shift</strong>.
                        </div>
                    <?php else: ?>
                        <form method="POST">
                            <input type="hidden" name="ajukan_tukar" value="1">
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
                            <button type="submit" name="ajukan_tukar" value="1" class="btn btn-primary w-100 fw-bold">Kirim Pengajuan Tukar Shift</button>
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
                                    <td class="pe-3">
                                        <span class="badge <?= $bg; ?>"><?= htmlspecialchars($st); ?></span>
                                        <?php if (in_array($st, ['Menunggu', 'Pending'], true) && (int)$rw['id_pengaju'] === $id_pegawai): ?>
                                            <form method="POST" class="mt-1" onsubmit="return confirm('Batalkan pengajuan tukar shift ini?')">
                                                <input type="hidden" name="id_tukar_batal" value="<?= (int)$rw['id_tukar']; ?>">
                                                <button type="submit" name="batalkan_tukar" value="1" class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:11px;">Batalkan</button>
                                            </form>
                                        <?php endif; ?>
                                    </td>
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