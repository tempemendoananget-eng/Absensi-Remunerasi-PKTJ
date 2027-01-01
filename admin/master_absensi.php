<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'master_absensi');

date_default_timezone_set('Asia/Jakarta');

// Pastikan kolom kategori mendukung Normal, Shift, Ramadhan & WFA (bukan ENUM terbatas) + lintas_hari & unit_shift
$q_kat_jk = @mysqli_query($koneksi, "SHOW COLUMNS FROM jam_kerja LIKE 'kategori'");
if ($q_kat_jk && $r_kat_jk = mysqli_fetch_assoc($q_kat_jk)) {
    if (stripos((string)($r_kat_jk['Type'] ?? ''), 'enum(') !== false) {
        @mysqli_query($koneksi, "ALTER TABLE jam_kerja MODIFY COLUMN `kategori` VARCHAR(30) NOT NULL DEFAULT 'Normal'");
    }
}
$cek_lh = mysqli_query($koneksi, "SHOW COLUMNS FROM jam_kerja LIKE 'lintas_hari'");
if ($cek_lh and mysqli_num_rows($cek_lh) == 0) {
    mysqli_query($koneksi, "ALTER TABLE jam_kerja ADD COLUMN `lintas_hari` TINYINT(1) NOT NULL DEFAULT 0");
    mysqli_query($koneksi, "UPDATE jam_kerja SET lintas_hari = 1 WHERE jam_pulang_sen_kam < jam_masuk_sen_kam OR jam_pulang_jumat < jam_masuk_jumat");
}
$cek_ush_jk = mysqli_query($koneksi, "SHOW COLUMNS FROM jam_kerja LIKE 'unit_shift'");
if ($cek_ush_jk and mysqli_num_rows($cek_ush_jk) == 0) {
    mysqli_query($koneksi, "ALTER TABLE jam_kerja ADD COLUMN `unit_shift` VARCHAR(30) NOT NULL DEFAULT 'Semua'");
    mysqli_query($koneksi, "UPDATE jam_kerja SET unit_shift='Poliklinik' WHERE kategori='Shift' AND LOWER(nama_jadwal) LIKE '%poliklinik%'");
    mysqli_query($koneksi, "UPDATE jam_kerja SET unit_shift='Pusbangkar' WHERE kategori='Shift' AND LOWER(nama_jadwal) LIKE '%pusbangkar%'");
}

// Pastikan tabel jadwal_shift_pegawai, jadwal_libur_shift & pengajuan_tukar_shift tersedia otomatis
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

// Pastikan kolom mode_ramadhan, ramadhan_mulai, ramadhan_selesai tersedia di tabel pengaturan
$cek_rm1 = @mysqli_query($koneksi, "SHOW COLUMNS FROM pengaturan LIKE 'mode_ramadhan'");
if ($cek_rm1 and mysqli_num_rows($cek_rm1) == 0) {
    @mysqli_query($koneksi, "ALTER TABLE pengaturan ADD COLUMN `mode_ramadhan` TINYINT(1) NOT NULL DEFAULT 0");
    @mysqli_query($koneksi, "ALTER TABLE pengaturan ADD COLUMN `ramadhan_mulai` DATE DEFAULT NULL");
    @mysqli_query($koneksi, "ALTER TABLE pengaturan ADD COLUMN `ramadhan_selesai` DATE DEFAULT NULL");
}

// Proses Simpan Pengaturan Mode Ramadhan
if (isset($_POST['simpan_ramadhan'])) {
    $mode_rm = isset($_POST['mode_ramadhan']) ? 1 : 0;
    $tgl_mulai_rm   = !empty($_POST['ramadhan_mulai']) ? "'" . mysqli_real_escape_string($koneksi, $_POST['ramadhan_mulai']) . "'" : "NULL";
    $tgl_selesai_rm = !empty($_POST['ramadhan_selesai']) ? "'" . mysqli_real_escape_string($koneksi, $_POST['ramadhan_selesai']) . "'" : "NULL";

    $cek_pg_r = mysqli_query($koneksi, "SELECT id FROM pengaturan WHERE id=1 LIMIT 1");
    if ($cek_pg_r and mysqli_num_rows($cek_pg_r) > 0) {
        mysqli_query($koneksi, "UPDATE pengaturan SET mode_ramadhan='$mode_rm', ramadhan_mulai=$tgl_mulai_rm, ramadhan_selesai=$tgl_selesai_rm WHERE id=1");
    } else {
        mysqli_query($koneksi, "INSERT INTO pengaturan (id, mode_ramadhan, ramadhan_mulai, ramadhan_selesai) VALUES (1, '$mode_rm', $tgl_mulai_rm, $tgl_selesai_rm)");
    }

    // Simpan juga jam kerja Ramadhan (Senin-Kamis & Jumat terpisah) ke tabel jam_kerja
    $rm_msk_sk = mysqli_real_escape_string($koneksi, $_POST['rm_masuk_sk'] ?? '08:00');
    $rm_plg_sk = mysqli_real_escape_string($koneksi, $_POST['rm_pulang_sk'] ?? '15:00');
    $rm_msk_jm = mysqli_real_escape_string($koneksi, $_POST['rm_masuk_jm'] ?? '08:00');
    $rm_plg_jm = mysqli_real_escape_string($koneksi, $_POST['rm_pulang_jm'] ?? '15:30');
    $q_cek_rm_j = mysqli_query($koneksi, "SELECT id_jam FROM jam_kerja WHERE kategori='Ramadhan' ORDER BY id_jam ASC LIMIT 1");
    if ($q_cek_rm_j and $r_rm_j = mysqli_fetch_assoc($q_cek_rm_j)) {
        $id_rm_j = (int)$r_rm_j['id_jam'];
        mysqli_query($koneksi, "UPDATE jam_kerja SET jam_masuk_sen_kam='$rm_msk_sk', jam_pulang_sen_kam='$rm_plg_sk', jam_masuk_jumat='$rm_msk_jm', jam_pulang_jumat='$rm_plg_jm' WHERE id_jam='$id_rm_j'");
    } else {
        mysqli_query($koneksi, "INSERT INTO jam_kerja (kategori, nama_jadwal, jam_masuk_sen_kam, jam_pulang_sen_kam, jam_masuk_jumat, jam_pulang_jumat, toleransi_telat, lintas_hari)
                                VALUES ('Ramadhan', 'Jam Kerja Ramadhan', '$rm_msk_sk', '$rm_plg_sk', '$rm_msk_jm', '$rm_plg_jm', 0, 0)");
    }

    $pesan_sukses = ($mode_rm === 1)
        ? "Mode Ramadhan <b>DIAKTIFKAN</b>! Jam kerja Ramadhan (Sen-Kam &amp; Jumat) telah disimpan dan diterapkan ke seluruh sistem."
        : "Mode Ramadhan <b>DINONAKTIFKAN</b>. Pengaturan jam Ramadhan tetap tersimpan &amp; sistem menggunakan jam kerja Normal (7,5 jam/hari).";
}

$q_pg_rm = @mysqli_query($koneksi, "SELECT mode_ramadhan, ramadhan_mulai, ramadhan_selesai FROM pengaturan WHERE id=1 LIMIT 1");
$d_pg_rm = ($q_pg_rm and mysqli_num_rows($q_pg_rm) > 0) ? mysqli_fetch_assoc($q_pg_rm) : [];
$mode_ramadhan_aktif = (int)($d_pg_rm['mode_ramadhan'] ?? 0);
$ramadhan_mulai_val  = $d_pg_rm['ramadhan_mulai'] ?? '';
$ramadhan_selesai_val = $d_pg_rm['ramadhan_selesai'] ?? '';

$q_jdw_rm_set = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='Ramadhan' ORDER BY id_jam ASC LIMIT 1");
$d_jdw_rm_set = ($q_jdw_rm_set and mysqli_num_rows($q_jdw_rm_set) > 0) ? mysqli_fetch_assoc($q_jdw_rm_set) : [];
$rm_msk_sk_val = !empty($d_jdw_rm_set['jam_masuk_sen_kam']) ? date('H:i', strtotime($d_jdw_rm_set['jam_masuk_sen_kam'])) : '08:00';
$rm_plg_sk_val = !empty($d_jdw_rm_set['jam_pulang_sen_kam']) ? date('H:i', strtotime($d_jdw_rm_set['jam_pulang_sen_kam'])) : '15:00';
$rm_msk_jm_val = !empty($d_jdw_rm_set['jam_masuk_jumat']) ? date('H:i', strtotime($d_jdw_rm_set['jam_masuk_jumat'])) : '08:00';
$rm_plg_jm_val = !empty($d_jdw_rm_set['jam_pulang_jumat']) ? date('H:i', strtotime($d_jdw_rm_set['jam_pulang_jumat'])) : '15:30';

// Proses Tambah Master Jadwal Kerja Baru
if (isset($_POST['tambah_jadwal'])) {
    $kategori           = $_POST['kategori'];
    $nama_jadwal        = mysqli_real_escape_string($koneksi, $_POST['nama_jadwal']);
    $jam_masuk_sen_kam  = $_POST['jam_masuk_sen_kam'];
    $jam_pulang_sen_kam = $_POST['jam_pulang_sen_kam'];
    $jam_masuk_jumat    = $_POST['jam_masuk_jumat'];
    $jam_pulang_jumat   = $_POST['jam_pulang_jumat'];
    $toleransi_telat    = (int)$_POST['toleransi_telat'];
    $lintas_hari        = isset($_POST['lintas_hari']) ? 1 : 0;
    $unit_shift_jk      = in_array($_POST['unit_shift'] ?? 'Semua', ['Semua', 'Pusbangkar', 'Poliklinik'], true) ? $_POST['unit_shift'] : 'Semua';

    mysqli_query($koneksi, "INSERT INTO jam_kerja (kategori, nama_jadwal, unit_shift, jam_masuk_sen_kam, jam_pulang_sen_kam, jam_masuk_jumat, jam_pulang_jumat, toleransi_telat, lintas_hari) 
                            VALUES ('$kategori', '$nama_jadwal', '$unit_shift_jk', '$jam_masuk_sen_kam', '$jam_pulang_sen_kam', '$jam_masuk_jumat', '$jam_pulang_jumat', '$toleransi_telat', '$lintas_hari')");
    $pesan_sukses = "Jadwal kerja baru berhasil ditambahkan!";
}

// Proses Edit / Update Jadwal Kerja Lengkap
if (isset($_POST['edit_jadwal'])) {
    $id_jam             = (int)$_POST['id_jam'];
    $kategori           = $_POST['kategori'];
    $nama_jadwal        = mysqli_real_escape_string($koneksi, $_POST['nama_jadwal']);
    $jam_masuk_sen_kam  = $_POST['jam_masuk_sen_kam'];
    $jam_pulang_sen_kam = $_POST['jam_pulang_sen_kam'];
    $jam_masuk_jumat    = $_POST['jam_masuk_jumat'];
    $jam_pulang_jumat   = $_POST['jam_pulang_jumat'];
    $toleransi_telat    = (int)$_POST['toleransi_telat'];
    $lintas_hari        = isset($_POST['lintas_hari']) ? 1 : 0;
    $unit_shift_jk      = in_array($_POST['unit_shift'] ?? 'Semua', ['Semua', 'Pusbangkar', 'Poliklinik'], true) ? $_POST['unit_shift'] : 'Semua';

    mysqli_query($koneksi, "UPDATE jam_kerja SET 
                            kategori           = '$kategori',
                            nama_jadwal        = '$nama_jadwal',
                            unit_shift         = '$unit_shift_jk',
                            jam_masuk_sen_kam  = '$jam_masuk_sen_kam',
                            jam_pulang_sen_kam = '$jam_pulang_sen_kam',
                            jam_masuk_jumat    = '$jam_masuk_jumat',
                            jam_pulang_jumat   = '$jam_pulang_jumat',
                            toleransi_telat    = '$toleransi_telat',
                            lintas_hari        = '$lintas_hari'
                            WHERE id_jam = '$id_jam'");
    $pesan_sukses = "Data jadwal kerja berhasil diperbarui!";
}

// Proses Hapus Jadwal Kerja
if (isset($_GET['hapus'])) {
    $id_jam = (int) $_GET['hapus'];
    if ($id_jam > 0) {
        mysqli_query($koneksi, "DELETE FROM jam_kerja WHERE id_jam='$id_jam'");
        $_SESSION['flash_sukses_ma'] = "Jadwal kerja berhasil dihapus.";
    }
    header("Location: master_absensi.php");
    exit;
}

if (isset($_SESSION['flash_sukses_ma'])) {
    $pesan_sukses = $_SESSION['flash_sukses_ma'];
    unset($_SESSION['flash_sukses_ma']);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Master Presensi &amp; Jam Kerja - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
</head>
<body class="bg-light">

<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="d-flex justify-content-between align-items-center mb-4 flex-wrap gap-2">
                <div>
                    <h3 class="mb-0 fw-bold">Master Presensi &amp; Pengaturan Jam Kerja</h3>
                    <small class="text-muted">SIAP PKTJ &bull; Atur standar jam masuk, jam pulang, toleransi keterlambatan, &amp; shift lintas hari</small>
                </div>
                <a href="master_jadwal.php" class="btn btn-warning text-dark fw-bold btn-sm">
                    <i class="bi bi-calendar3 me-1"></i> Buka Master Jadwal (1 Bulan) &rarr;
                </a>
            </div>

            <?php if (isset($pesan_sukses)): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <?= $pesan_sukses; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Pengaturan Mode Ramadhan -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span><i class="bi bi-moon-stars-fill text-success me-1"></i> Pengaturan Pelaksanaan Jam Kerja Ramadhan</span>
                    <span class="badge <?= $mode_ramadhan_aktif === 1 ? 'bg-success' : 'bg-secondary'; ?>">
                        <?= $mode_ramadhan_aktif === 1 ? 'Mode Ramadhan: AKTIF' : 'Mode Ramadhan: NONAKTIF'; ?>
                    </span>
                </div>
                <div class="card-body">
                    <form method="POST" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="mode_ramadhan" id="mode_ramadhan" value="1" <?= $mode_ramadhan_aktif === 1 ? 'checked' : ''; ?>>
                                <label class="form-check-label fw-semibold" for="mode_ramadhan">
                                    Aktifkan Jam Kerja Ramadhan
                                </label>
                            </div>
                            <small class="text-muted d-block">Jika aktif, pegawai Reguler &amp; rekap otomatis memakai jadwal kategori <b>Ramadhan</b>.</small>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Tanggal Mulai (Opsional)</label>
                            <input type="date" name="ramadhan_mulai" class="form-control form-control-sm" value="<?= htmlspecialchars($ramadhan_mulai_val); ?>">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Tanggal Selesai (Opsional)</label>
                            <input type="date" name="ramadhan_selesai" class="form-control form-control-sm" value="<?= htmlspecialchars($ramadhan_selesai_val); ?>">
                        </div>
                        <div class="col-md-2">
                            <button type="submit" name="simpan_ramadhan" class="btn btn-success btn-sm w-100 fw-bold">Simpan Setting</button>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-primary">Jam Ramadhan Senin - Kamis (Masuk - Pulang)</label>
                            <div class="input-group input-group-sm">
                                <input type="time" name="rm_masuk_sk" class="form-control" value="<?= htmlspecialchars($rm_msk_sk_val); ?>" required>
                                <input type="time" name="rm_pulang_sk" class="form-control" value="<?= htmlspecialchars($rm_plg_sk_val); ?>" required>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-success">Jam Ramadhan Khusus Jumat (Masuk - Pulang)</label>
                            <div class="input-group input-group-sm">
                                <input type="time" name="rm_masuk_jm" class="form-control" value="<?= htmlspecialchars($rm_msk_jm_val); ?>" required>
                                <input type="time" name="rm_pulang_jm" class="form-control" value="<?= htmlspecialchars($rm_plg_jm_val); ?>" required>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Form Tambah Jadwal Baru -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold">Tambah Master Jam Kerja / Shift Baru</div>
                <div class="card-body">
                    <form method="POST" class="row g-3 align-items-end">
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Kategori</label>
                            <select name="kategori" id="add_kategori" class="form-select form-select-sm" required>
                                <option value="Normal">Normal</option>
                                <option value="WFA">Work From Anywhere (WFA)</option>
                                <option value="Ramadhan">Ramadhan</option>
                                <option value="Shift">Shift</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Nama Jadwal</label>
                            <input type="text" name="nama_jadwal" class="form-control form-control-sm" placeholder="Contoh: Shift Malam" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold">Unit (Khusus Shift)</label>
                            <select name="unit_shift" class="form-select form-select-sm">
                                <option value="Semua">Semua Unit</option>
                                <option value="Pusbangkar">Pusbangkar</option>
                                <option value="Poliklinik">Poliklinik</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold text-primary">Sen-Kam (Masuk - Pulang)</label>
                            <div class="input-group input-group-sm">
                                <input type="time" name="jam_masuk_sen_kam" id="add_msk_sk" class="form-control" value="08:00" onchange="cekOtomatisLintasHari('add')" required>
                                <input type="time" name="jam_pulang_sen_kam" id="add_plg_sk" class="form-control" value="16:00" onchange="cekOtomatisLintasHari('add')" required>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold text-success">Jumat (Masuk - Pulang)</label>
                            <div class="input-group input-group-sm">
                                <input type="time" name="jam_masuk_jumat" id="add_msk_jm" class="form-control" value="08:00" onchange="cekOtomatisLintasHari('add')" required>
                                <input type="time" name="jam_pulang_jumat" id="add_plg_jm" class="form-control" value="16:30" onchange="cekOtomatisLintasHari('add')" required>
                            </div>
                        </div>
                        <div class="col-md-1">
                            <label class="form-label small fw-bold">Toleransi</label>
                            <input type="number" name="toleransi_telat" class="form-control form-control-sm" value="0" min="0" required>
                        </div>
                        <div class="col-md-1">
                            <button type="submit" name="tambah_jadwal" class="btn btn-success btn-sm w-100">+ Tambah</button>
                        </div>
                        <div class="col-12 pt-1">
                            <div class="form-check form-switch">
                                <input class="form-check-input" type="checkbox" role="switch" name="lintas_hari" id="add_lintas_hari" value="1">
                                <label class="form-check-label small fw-semibold" for="add_lintas_hari">
                                    Lintas Hari (Jam Pulang Keesokan Harinya / H+1 — wajib diaktifkan untuk Shift Malam, misal 22:00 s.d. 06:00)
                                </label>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Tabel Daftar Master Jam Kerja -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold">Daftar Master Jam Kerja Berlaku</div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle text-center small">
                            <thead class="table-light">
                                <tr>
                                    <th rowspan="2" class="align-middle">Kategori</th>
                                    <th rowspan="2" class="align-middle text-start">Nama Jadwal</th>
                                    <th colspan="2" class="table-primary">Senin - Kamis</th>
                                    <th colspan="2" class="table-success">Khusus Jumat</th>
                                    <th rowspan="2" class="align-middle">Toleransi</th>
                                    <th rowspan="2" class="align-middle">Aksi</th>
                                </tr>
                                <tr>
                                    <th class="table-primary">Masuk</th>
                                    <th class="table-primary">Pulang</th>
                                    <th class="table-success">Masuk</th>
                                    <th class="table-success">Pulang</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $q_jam = mysqli_query($koneksi, "SELECT * FROM jam_kerja ORDER BY id_jam ASC");
                                while ($j = mysqli_fetch_assoc($q_jam)) :
                                    $is_lintas = ((int)($j['lintas_hari'] ?? 0) === 1 or strtotime($j['jam_pulang_sen_kam']) < strtotime($j['jam_masuk_sen_kam']));
                                ?>
                                <tr>
                                    <td>
                                        <?php
                                        $badge_kat = 'bg-warning text-dark';
                                        if ($j['kategori'] == 'Normal') $badge_kat = 'bg-info text-dark';
                                        elseif ($j['kategori'] == 'WFA') $badge_kat = 'bg-primary';
                                        elseif ($j['kategori'] == 'Ramadhan') $badge_kat = 'bg-success';
                                        ?>
                                        <span class="badge <?= $badge_kat; ?>">
                                            <?= htmlspecialchars($j['kategori']); ?>
                                        </span>
                                    </td>
                                    <td class="text-start fw-bold">
                                        <?= htmlspecialchars($j['nama_jadwal']); ?>
                                        <?php if ($j['kategori'] === 'Shift'):
                                            $u_sh_j = $j['unit_shift'] ?? 'Semua';
                                            $bg_u_j = ($u_sh_j === 'Poliklinik') ? 'bg-info text-dark' : (($u_sh_j === 'Pusbangkar') ? 'bg-primary' : 'bg-secondary');
                                        ?>
                                            <span class="badge <?= $bg_u_j; ?> ms-1"><?= ($u_sh_j === 'Semua') ? 'Semua Unit' : htmlspecialchars($u_sh_j); ?></span>
                                        <?php endif; ?>
                                        <?php if ($is_lintas): ?>
                                            <span class="badge bg-dark ms-1" title="Absen pulang tercatat pada hari berikutnya (+1 hari)">Lintas Hari</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= date('H:i', strtotime($j['jam_masuk_sen_kam'])); ?></td>
                                    <td>
                                        <?= date('H:i', strtotime($j['jam_pulang_sen_kam'])); ?>
                                        <?php if ($is_lintas): ?><sup class="text-danger fw-bold">+1</sup><?php endif; ?>
                                    </td>
                                    <td><?= date('H:i', strtotime($j['jam_masuk_jumat'])); ?></td>
                                    <td>
                                        <?= date('H:i', strtotime($j['jam_pulang_jumat'])); ?>
                                        <?php if ($is_lintas): ?><sup class="text-danger fw-bold">+1</sup><?php endif; ?>
                                    </td>
                                    <td><?= $j['toleransi_telat']; ?> mnt</td>
                                    <td class="text-nowrap">
                                        <button type="button" class="btn btn-warning btn-sm" 
                                                data-bs-toggle="modal" 
                                                data-bs-target="#modalEdit<?= $j['id_jam']; ?>">
                                            Edit
                                        </button>
                                        <a href="?hapus=<?= $j['id_jam']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Hapus jadwal ini?')">Hapus</a>
                                    </td>
                                </tr>

                                <!-- Modal Edit Jadwal -->
                                <div class="modal fade" id="modalEdit<?= $j['id_jam']; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog">
                                        <div class="modal-content text-start">
                                            <form method="POST">
                                                <div class="modal-header">
                                                    <h5 class="modal-title fw-bold">Edit Jadwal Kerja</h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body">
                                                    <input type="hidden" name="id_jam" value="<?= $j['id_jam']; ?>">
                                                    
                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold">Kategori</label>
                                                        <select name="kategori" class="form-select" required>
                                                            <option value="Normal" <?= $j['kategori'] == 'Normal' ? 'selected' : ''; ?>>Normal</option>
                                                            <option value="WFA" <?= $j['kategori'] == 'WFA' ? 'selected' : ''; ?>>Work From Anywhere (WFA)</option>
                                                            <option value="Ramadhan" <?= $j['kategori'] == 'Ramadhan' ? 'selected' : ''; ?>>Ramadhan</option>
                                                            <option value="Shift" <?= $j['kategori'] == 'Shift' ? 'selected' : ''; ?>>Shift</option>
                                                        </select>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold">Nama Jadwal</label>
                                                        <input type="text" name="nama_jadwal" class="form-control" value="<?= htmlspecialchars($j['nama_jadwal']); ?>" required>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold">Unit (Khusus Shift)</label>
                                                        <?php $u_ed_j = $j['unit_shift'] ?? 'Semua'; ?>
                                                        <select name="unit_shift" class="form-select">
                                                            <option value="Semua" <?= $u_ed_j === 'Semua' ? 'selected' : ''; ?>>Semua Unit</option>
                                                            <option value="Pusbangkar" <?= $u_ed_j === 'Pusbangkar' ? 'selected' : ''; ?>>Pusbangkar</option>
                                                            <option value="Poliklinik" <?= $u_ed_j === 'Poliklinik' ? 'selected' : ''; ?>>Poliklinik</option>
                                                        </select>
                                                    </div>
                                                    
                                                    <div class="row g-2 mb-3">
                                                        <div class="col-6">
                                                            <label class="form-label fw-bold text-primary">Masuk (Sen-Kam)</label>
                                                            <input type="time" name="jam_masuk_sen_kam" id="edit_msk_sk_<?= $j['id_jam']; ?>" class="form-control" value="<?= date('H:i', strtotime($j['jam_masuk_sen_kam'])); ?>" onchange="cekOtomatisLintasHari('edit', <?= $j['id_jam']; ?>)" required>
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label fw-bold text-primary">Pulang (Sen-Kam)</label>
                                                            <input type="time" name="jam_pulang_sen_kam" id="edit_plg_sk_<?= $j['id_jam']; ?>" class="form-control" value="<?= date('H:i', strtotime($j['jam_pulang_sen_kam'])); ?>" onchange="cekOtomatisLintasHari('edit', <?= $j['id_jam']; ?>)" required>
                                                        </div>
                                                    </div>

                                                    <div class="row g-2 mb-3">
                                                        <div class="col-6">
                                                            <label class="form-label fw-bold text-success">Masuk (Jumat)</label>
                                                            <input type="time" name="jam_masuk_jumat" id="edit_msk_jm_<?= $j['id_jam']; ?>" class="form-control" value="<?= date('H:i', strtotime($j['jam_masuk_jumat'])); ?>" onchange="cekOtomatisLintasHari('edit', <?= $j['id_jam']; ?>)" required>
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label fw-bold text-success">Pulang (Jumat)</label>
                                                            <input type="time" name="jam_pulang_jumat" id="edit_plg_jm_<?= $j['id_jam']; ?>" class="form-control" value="<?= date('H:i', strtotime($j['jam_pulang_jumat'])); ?>" onchange="cekOtomatisLintasHari('edit', <?= $j['id_jam']; ?>)" required>
                                                        </div>
                                                    </div>

                                                    <div class="mb-3">
                                                        <label class="form-label fw-bold">Toleransi Keterlambatan (Menit)</label>
                                                        <input type="number" name="toleransi_telat" class="form-control" value="<?= $j['toleransi_telat']; ?>" min="0" required>
                                                    </div>

                                                    <div class="p-2.5 bg-light rounded border">
                                                        <div class="form-check form-switch mb-0">
                                                            <input class="form-check-input" type="checkbox" role="switch" name="lintas_hari" id="edit_lintas_hari_<?= $j['id_jam']; ?>" value="1" <?= $is_lintas ? 'checked' : ''; ?>>
                                                            <label class="form-check-label fw-bold" for="edit_lintas_hari_<?= $j['id_jam']; ?>">
                                                                Shift Lintas Hari (Pulang Besok / H+1)
                                                            </label>
                                                            <small class="d-block text-muted">Aktifkan jika jam pulang melewati pukul 00:00 (tengah malam) di hari berikutnya.</small>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                                                    <button type="submit" name="edit_jadwal" class="btn btn-primary">Simpan Perubahan</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                                <?php endwhile; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Banner Pengalihan ke Master Jadwal Bulanan -->
            <div class="alert alert-warning border-0 border-start border-4 border-warning shadow-sm d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div>
                    <h6 class="fw-bold mb-1 text-dark">Penugasan Jadwal Jam Kerja &amp; Hari Libur Pegawai Shift</h6>
                    <small class="text-muted">Pengaturan jadwal shift dan hari libur per tanggal selama 1 bulan penuh (tanggal 1 s.d. 30/31) kini dialihkan ke menu <b>Master Jadwal</b>.</small>
                </div>
                <a href="master_jadwal.php" class="btn btn-warning text-dark fw-bold btn-sm text-nowrap">
                    Atur Jadwal 1 Bulan di Master Jadwal &rarr;
                </a>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function cekOtomatisLintasHari(prefix, id = '') {
    const suffix = id !== '' ? '_' + id : '';
    const mSk = document.getElementById(prefix + '_msk_sk' + suffix)?.value || '';
    const pSk = document.getElementById(prefix + '_plg_sk' + suffix)?.value || '';
    const mJm = document.getElementById(prefix + '_msk_jm' + suffix)?.value || '';
    const pJm = document.getElementById(prefix + '_plg_jm' + suffix)?.value || '';
    const chk = document.getElementById(prefix + '_lintas_hari' + suffix);
    const kat = document.getElementById('add_kategori');

    if (!chk) return;
    const isLintas = (mSk && pSk && pSk < mSk) || (mJm && pJm && pJm < mJm);
    chk.checked = isLintas;
    if (isLintas && prefix === 'add' && kat) {
        kat.value = 'Shift';
    }
}
</script>
</body>
</html>