<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'data_jabatan');
date_default_timezone_set('Asia/Jakarta');

// Pastikan kolom kelas_jabatan & default kolom nominal tersedia di tabel jabatan (aman untuk Strict SQL cPanel)
$cek_kj_col = @mysqli_query($koneksi, "SHOW COLUMNS FROM jabatan LIKE 'kelas_jabatan'");
if ($cek_kj_col and mysqli_num_rows($cek_kj_col) == 0) {
    @mysqli_query($koneksi, "ALTER TABLE jabatan ADD COLUMN `kelas_jabatan` VARCHAR(50) DEFAULT NULL AFTER `nama_jabatan`");
}
@mysqli_query($koneksi, "ALTER TABLE jabatan MODIFY COLUMN `gaji_pokok` DECIMAL(15,2) NOT NULL DEFAULT 0.00");
@mysqli_query($koneksi, "ALTER TABLE jabatan MODIFY COLUMN `tunjangan_kinerja_maks` DECIMAL(15,2) NOT NULL DEFAULT 0.00");

// Pastikan tabel arsip riwayat perubahan jabatan & kelas jabatan tersedia
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `riwayat_jabatan` (
    `id_riwayat` INT AUTO_INCREMENT PRIMARY KEY,
    `id_jabatan` INT NOT NULL,
    `aksi` VARCHAR(20) NOT NULL,
    `nama_jabatan_lama` VARCHAR(150) DEFAULT NULL,
    `nama_jabatan_baru` VARCHAR(150) DEFAULT NULL,
    `kelas_lama` VARCHAR(50) DEFAULT NULL,
    `kelas_baru` VARCHAR(50) DEFAULT NULL,
    `p1_lama` BIGINT DEFAULT NULL,
    `p1_baru` BIGINT DEFAULT NULL,
    `p2_lama` BIGINT DEFAULT NULL,
    `p2_baru` BIGINT DEFAULT NULL,
    `diubah_oleh` VARCHAR(100) DEFAULT NULL,
    `waktu_perubahan` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
)");

$cek_kl_rw = @mysqli_query($koneksi, "SHOW COLUMNS FROM riwayat_jabatan LIKE 'kelas_lama'");
if ($cek_kl_rw and mysqli_num_rows($cek_kl_rw) == 0) {
    @mysqli_query($koneksi, "ALTER TABLE riwayat_jabatan ADD COLUMN `kelas_lama` VARCHAR(50) DEFAULT NULL AFTER `nama_jabatan_baru`");
    @mysqli_query($koneksi, "ALTER TABLE riwayat_jabatan ADD COLUMN `kelas_baru` VARCHAR(50) DEFAULT NULL AFTER `kelas_lama`");
}

function catatRiwayatJabatan($koneksi, $id_jabatan, $aksi, $nama_lama, $nama_baru, $kelas_lama, $kelas_baru) {
    $id_jab = (int)$id_jabatan;
    $aksi_esc = mysqli_real_escape_string($koneksi, $aksi);
    $nl = ($nama_lama !== null) ? "'" . mysqli_real_escape_string($koneksi, $nama_lama) . "'" : "NULL";
    $nb = ($nama_baru !== null) ? "'" . mysqli_real_escape_string($koneksi, $nama_baru) . "'" : "NULL";
    $kl = ($kelas_lama !== null) ? "'" . mysqli_real_escape_string($koneksi, $kelas_lama) . "'" : "NULL";
    $kb = ($kelas_baru !== null) ? "'" . mysqli_real_escape_string($koneksi, $kelas_baru) . "'" : "NULL";
    $oleh = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? ($_SESSION['nip'] ?? 'Admin'));
    $waktu = date('Y-m-d H:i:s');

    mysqli_query($koneksi, "INSERT INTO riwayat_jabatan 
        (id_jabatan, aksi, nama_jabatan_lama, nama_jabatan_baru, kelas_lama, kelas_baru, diubah_oleh, waktu_perubahan)
        VALUES ('$id_jab', '$aksi_esc', $nl, $nb, $kl, $kb, '$oleh', '$waktu')");
}

// Tambah Jabatan
if (isset($_POST['tambah'])) {
    $nama_raw      = trim($_POST['nama_jabatan'] ?? '');
    $kelas_raw     = trim($_POST['kelas_jabatan'] ?? '');
    $nama_jabatan  = mysqli_real_escape_string($koneksi, $nama_raw);
    $kelas_jabatan = mysqli_real_escape_string($koneksi, $kelas_raw);

    if ($nama_raw !== '' and $kelas_raw !== '') {
        $ok = mysqli_query($koneksi, "INSERT INTO jabatan (nama_jabatan, kelas_jabatan, gaji_pokok, tunjangan_kinerja_maks) 
                                      VALUES ('$nama_jabatan', '$kelas_jabatan', 0, 0)");
        if ($ok) {
            $id_baru = mysqli_insert_id($koneksi);
            catatRiwayatJabatan($koneksi, $id_baru, 'Tambah', null, $nama_raw, null, $kelas_raw);
            $_SESSION['flash_sukses'] = "Jabatan <b>" . htmlspecialchars($nama_raw) . "</b> (Kelas " . htmlspecialchars($kelas_raw) . ") berhasil ditambahkan.";
        } else {
            $_SESSION['flash_error'] = "Gagal menambahkan jabatan: " . mysqli_error($koneksi);
        }
    } else {
        $_SESSION['flash_error'] = "Nama jabatan dan kelas jabatan tidak boleh kosong.";
    }
    header("Location: data_jabatan.php");
    exit;
}

// Edit Jabatan
if (isset($_POST['edit'])) {
    $id_jabatan    = (int)($_POST['id_jabatan'] ?? 0);
    $nama_raw      = trim($_POST['nama_jabatan'] ?? '');
    $kelas_raw     = trim($_POST['kelas_jabatan'] ?? '');
    $nama_jabatan  = mysqli_real_escape_string($koneksi, $nama_raw);
    $kelas_jabatan = mysqli_real_escape_string($koneksi, $kelas_raw);

    if ($id_jabatan > 0 and $nama_raw !== '' and $kelas_raw !== '') {
        $q_lama = mysqli_query($koneksi, "SELECT * FROM jabatan WHERE id_jabatan='$id_jabatan' LIMIT 1");
        $d_lama = ($q_lama and mysqli_num_rows($q_lama) > 0) ? mysqli_fetch_assoc($q_lama) : null;

        $ok = mysqli_query($koneksi, "UPDATE jabatan SET 
                                      nama_jabatan = '$nama_jabatan', 
                                      kelas_jabatan = '$kelas_jabatan' 
                                      WHERE id_jabatan = '$id_jabatan'");
        if ($ok) {
            if ($d_lama) {
                catatRiwayatJabatan(
                    $koneksi,
                    $id_jabatan,
                    'Edit',
                    $d_lama['nama_jabatan'],
                    $nama_raw,
                    $d_lama['kelas_jabatan'] ?? '-',
                    $kelas_raw
                );
            }
            $_SESSION['flash_sukses'] = "Data jabatan <b>" . htmlspecialchars($nama_raw) . "</b> (Kelas " . htmlspecialchars($kelas_raw) . ") berhasil diperbarui.";
        } else {
            $_SESSION['flash_error'] = "Gagal memperbarui jabatan: " . mysqli_error($koneksi);
        }
    }
    header("Location: data_jabatan.php");
    exit;
}

// Hapus Jabatan
if (isset($_GET['hapus'])) {
    $id_jabatan = (int)$_GET['hapus'];
    if ($id_jabatan > 0) {
        $q_pakai = mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM pegawai WHERE id_jabatan='$id_jabatan'");
        $jml_pakai = ($q_pakai) ? (int)(mysqli_fetch_assoc($q_pakai)['total'] ?? 0) : 0;

        if ($jml_pakai > 0) {
            $_SESSION['flash_error'] = "Jabatan tidak dapat dihapus karena masih digunakan oleh <b>{$jml_pakai} pegawai</b>.";
        } else {
            $q_lama = mysqli_query($koneksi, "SELECT * FROM jabatan WHERE id_jabatan='$id_jabatan' LIMIT 1");
            $d_lama = ($q_lama and mysqli_num_rows($q_lama) > 0) ? mysqli_fetch_assoc($q_lama) : null;

            $ok = mysqli_query($koneksi, "DELETE FROM jabatan WHERE id_jabatan='$id_jabatan'");
            if ($ok and $d_lama) {
                catatRiwayatJabatan(
                    $koneksi,
                    $id_jabatan,
                    'Hapus',
                    $d_lama['nama_jabatan'],
                    null,
                    $d_lama['kelas_jabatan'] ?? '-',
                    null
                );
                $_SESSION['flash_sukses'] = "Jabatan <b>" . htmlspecialchars($d_lama['nama_jabatan']) . "</b> berhasil dihapus dan diarsipkan ke riwayat.";
            }
        }
    }
    header("Location: data_jabatan.php");
    exit;
}

$flash_sukses = $_SESSION['flash_sukses'] ?? '';
$flash_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Data Jabatan & Remunerasi</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                <div>
                    <h4 class="fw-bold mb-0"><i class="bi bi-briefcase me-2 text-primary"></i>Manajemen Data Jabatan</h4>
                    <small class="text-muted">Kelola jabatan dan kelas jabatan yang digunakan pada data pegawai.</small>
                </div>
            </div>

            <?php if ($flash_sukses !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    <?= $flash_sukses; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>
            <?php if ($flash_error !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    <?= $flash_error; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <div class="row g-3 g-lg-4">
                <!-- Form Tambah Jabatan -->
                <div class="col-md-4">
                    <div class="card shadow-sm border-0 border-start border-4 border-primary h-100">
                        <div class="card-header bg-white fw-bold">
                            <i class="bi bi-plus-circle me-1 text-primary"></i>Tambah Jabatan Baru
                        </div>
                        <div class="card-body">
                            <form method="POST">
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Nama Jabatan</label>
                                    <input type="text" name="nama_jabatan" class="form-control" placeholder="Contoh: Staf Keuangan" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Kelas Jabatan</label>
                                    <input type="text" name="kelas_jabatan" class="form-control" placeholder="Contoh: 9" required>
                                </div>
                                <button type="submit" name="tambah" class="btn btn-primary w-100 fw-semibold">
                                    <i class="bi bi-save me-1"></i>Simpan Jabatan
                                </button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Tabel Daftar Jabatan -->
                <div class="col-md-8">
                    <div class="card shadow-sm border-0 h-100">
                        <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <span><i class="bi bi-list-ul me-1 text-primary"></i>Daftar Jabatan</span>
                            <small class="text-muted fw-normal">Tersinkron dengan Data Pegawai dan Remunerasi</small>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0">
                                    <thead class="table-light">
                                        <tr>
                                            <th width="50" class="text-center">No</th>
                                            <th>Nama Jabatan</th>
                                            <th class="text-center">Kelas Jabatan</th>
                                            <th class="text-center">Pegawai</th>
                                            <th width="140" class="text-center">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $no = 1;
                                        $q_jab = mysqli_query($koneksi, "SELECT j.*, COUNT(p.id_pegawai) AS jml_pegawai 
                                                                         FROM jabatan j 
                                                                         LEFT JOIN pegawai p ON j.id_jabatan = p.id_jabatan 
                                                                         GROUP BY j.id_jabatan 
                                                                         ORDER BY j.id_jabatan ASC");
                                        while ($j = mysqli_fetch_assoc($q_jab)) :
                                        ?>
                                        <tr>
                                            <td class="text-center"><?= $no++; ?></td>
                                            <td class="fw-semibold"><?= htmlspecialchars($j['nama_jabatan']); ?></td>
                                            <td class="text-center">
                                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3">
                                                    Kelas <?= htmlspecialchars($j['kelas_jabatan'] ?: '-'); ?>
                                                </span>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge bg-secondary"><?= (int)$j['jml_pegawai']; ?></span>
                                            </td>
                                            <td class="text-nowrap text-center">
                                                <button type="button" class="btn btn-outline-warning btn-sm fw-semibold" 
                                                        data-bs-toggle="modal" 
                                                        data-bs-target="#modalEdit<?= $j['id_jabatan']; ?>">
                                                    <i class="bi bi-pencil-square me-1"></i>Edit
                                                </button>
                                                <a href="?hapus=<?= $j['id_jabatan']; ?>" class="btn btn-outline-danger btn-sm fw-semibold" onclick="return confirm('Hapus jabatan ini?')">
                                                    <i class="bi bi-trash me-1"></i>Hapus
                                                </a>
                                            </td>
                                        </tr>

                                        <!-- Modal Edit Jabatan -->
                                        <div class="modal fade" id="modalEdit<?= $j['id_jabatan']; ?>" tabindex="-1" aria-hidden="true">
                                            <div class="modal-dialog">
                                                <div class="modal-content">
                                                    <form method="POST">
                                                        <div class="modal-header">
                                                            <h5 class="modal-title fw-bold">Edit Data Jabatan</h5>
                                                            <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                        </div>
                                                        <div class="modal-body">
                                                            <input type="hidden" name="id_jabatan" value="<?= $j['id_jabatan']; ?>">
                                                            <div class="mb-3">
                                                                <label class="form-label fw-bold">Nama Jabatan</label>
                                                                <input type="text" name="nama_jabatan" class="form-control" value="<?= htmlspecialchars($j['nama_jabatan']); ?>" required>
                                                            </div>
                                                            <div class="mb-3">
                                                                <label class="form-label fw-bold">Kelas Jabatan</label>
                                                                <input type="text" name="kelas_jabatan" class="form-control" value="<?= htmlspecialchars($j['kelas_jabatan'] ?? ''); ?>" required>
                                                            </div>
                                                        </div>
                                                        <div class="modal-footer">
                                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                                                            <button type="submit" name="edit" class="btn btn-primary">Simpan Perubahan</button>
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
                </div>
            </div>

            <!-- Arsip Riwayat Perubahan Data Jabatan & Remun (P1/P2) -->
            <div class="card shadow-sm border-0 border-start border-4 border-secondary mt-4">
                <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span><i class="bi bi-archive me-1 text-secondary"></i>Arsip Riwayat Perubahan Jabatan</span>
                    <span class="badge bg-secondary-subtle text-secondary border">50 riwayat terbaru</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th width="150">Waktu</th>
                                    <th width="90" class="text-center">Aksi</th>
                                    <th>Jabatan</th>
                                    <th>Perubahan Kelas Jabatan</th>
                                    <th width="140">Diubah Oleh</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php
                                $q_riw = mysqli_query($koneksi, "SELECT * FROM riwayat_jabatan ORDER BY id_riwayat DESC LIMIT 50");
                                if ($q_riw && mysqli_num_rows($q_riw) > 0):
                                    while ($rw = mysqli_fetch_assoc($q_riw)):
                                        $badge_aksi = 'bg-secondary';
                                        if ($rw['aksi'] === 'Tambah') $badge_aksi = 'bg-success';
                                        elseif ($rw['aksi'] === 'Edit') $badge_aksi = 'bg-warning text-dark';
                                        elseif ($rw['aksi'] === 'Hapus') $badge_aksi = 'bg-danger';

                                        $teks_jab = ($rw['aksi'] === 'Edit' && $rw['nama_jabatan_lama'] !== $rw['nama_jabatan_baru'])
                                            ? htmlspecialchars($rw['nama_jabatan_lama'] ?? '-') . ' &rarr; <b>' . htmlspecialchars($rw['nama_jabatan_baru'] ?? '-') . '</b>'
                                            : htmlspecialchars($rw['nama_jabatan_baru'] ?? ($rw['nama_jabatan_lama'] ?? '-'));

                                        $kl_lama_str = !empty($rw['kelas_lama']) ? 'Kelas ' . htmlspecialchars($rw['kelas_lama']) : '-';
                                        $kl_baru_str = !empty($rw['kelas_baru']) ? 'Kelas ' . htmlspecialchars($rw['kelas_baru']) : '-';
                                ?>
                                <tr>
                                    <td class="text-nowrap small"><?= date('d/m/Y H:i', strtotime($rw['waktu_perubahan'])); ?></td>
                                    <td class="text-center"><span class="badge <?= $badge_aksi; ?>"><?= htmlspecialchars($rw['aksi']); ?></span></td>
                                    <td><?= $teks_jab; ?></td>
                                    <td class="small text-nowrap"><?= $kl_lama_str; ?> &rarr; <strong class="text-primary"><?= $kl_baru_str; ?></strong></td>
                                    <td class="small"><?= htmlspecialchars($rw['diubah_oleh'] ?? '-'); ?></td>
                                </tr>
                                <?php
                                    endwhile;
                                else:
                                ?>
                                <tr>
                                    <td colspan="5" class="text-center text-muted py-3">Belum ada riwayat perubahan data jabatan.</td>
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
</body>
</html>