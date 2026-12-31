<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'manajemen_role');

// 1. Pastikan tabel admin tersedia & migrasi otomatis akun admin lama dari tabel pegawai
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `admin` (
    `id_admin` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(50) NOT NULL UNIQUE,
    `nama` VARCHAR(100) NOT NULL,
    `password` VARCHAR(255) NOT NULL,
    `kode_role` VARCHAR(40) NOT NULL DEFAULT 'super_admin',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

$cek_adm_lama = @mysqli_query($koneksi, "SELECT * FROM pegawai WHERE LOWER(TRIM(role)) = 'admin' OR LOWER(TRIM(nip)) = 'admin'");
if ($cek_adm_lama and mysqli_num_rows($cek_adm_lama) > 0) {
    while ($row_a = mysqli_fetch_assoc($cek_adm_lama)) {
        $u_esc   = mysqli_real_escape_string($koneksi, trim($row_a['nip']));
        $n_esc   = mysqli_real_escape_string($koneksi, trim($row_a['nama']));
        $p_esc   = mysqli_real_escape_string($koneksi, trim($row_a['password']));
        $idp_old = (int) $row_a['id_pegawai'];
        mysqli_query($koneksi, "INSERT IGNORE INTO admin (username, nama, password, kode_role) VALUES ('$u_esc', '$n_esc', '$p_esc', 'super_admin')");
        mysqli_query($koneksi, "DELETE FROM pegawai WHERE id_pegawai = '$idp_old'");
    }
}

$pesan_sukses = '';
$pesan_error  = '';

// 2. Proses Simpan Matriks Wewenang Menu per Role
if (isset($_POST['simpan_wewenang'])) {
    $kode_role_edit = mysqli_real_escape_string($koneksi, trim($_POST['kode_role']));
    $menu_dipilih   = $_POST['menu'] ?? [];

    if ($kode_role_edit === 'super_admin') {
        $menu_dipilih = array_keys(getKatalogMenuAdmin());
    } else {
        if (!in_array('dashboard', $menu_dipilih)) {
            array_unshift($menu_dipilih, 'dashboard');
        }
    }

    $daftar_menu_str = mysqli_real_escape_string($koneksi, implode(',', array_unique($menu_dipilih)));
    mysqli_query($koneksi, "UPDATE master_roles SET daftar_menu = '$daftar_menu_str' WHERE kode_role = '$kode_role_edit'");
    $pesan_sukses = "Konfigurasi wewenang menu berhasil diperbarui.";
}

// 3. Proses Tambah Akun Admin / Operator Baru
if (isset($_POST['tambah_admin'])) {
    $username  = mysqli_real_escape_string($koneksi, trim($_POST['username']));
    $nama      = mysqli_real_escape_string($koneksi, trim($_POST['nama']));
    $kode_role = mysqli_real_escape_string($koneksi, trim($_POST['kode_role']));
    $pass_raw  = trim($_POST['password']);

    if ($username === '' or $nama === '' or $pass_raw === '') {
        $pesan_error = "Username, Nama, dan Password wajib diisi.";
    } else {
        $cek_dup = mysqli_query($koneksi, "SELECT id_admin FROM admin WHERE username = '$username' LIMIT 1");
        if ($cek_dup and mysqli_num_rows($cek_dup) > 0) {
            $pesan_error = "Username '$username' sudah digunakan oleh akun admin lain.";
        } else {
            $pass_hash = password_hash($pass_raw, PASSWORD_DEFAULT);
            $ins = mysqli_query($koneksi, "INSERT INTO admin (username, nama, password, kode_role) VALUES ('$username', '$nama', '$pass_hash', '$kode_role')");
            if ($ins) {
                $pesan_sukses = "Akun operator '$nama' ($username) berhasil ditambahkan.";
            } else {
                $pesan_error = "Gagal menambahkan akun: " . mysqli_error($koneksi);
            }
        }
    }
}

// 4. Proses Ubah Role / Reset Password Akun Admin
if (isset($_POST['update_admin'])) {
    $id_adm    = (int) $_POST['id_admin'];
    $nama      = mysqli_real_escape_string($koneksi, trim($_POST['nama']));
    $kode_role = mysqli_real_escape_string($koneksi, trim($_POST['kode_role']));
    $pass_baru = trim($_POST['password_baru']);

    if ($pass_baru !== '') {
        $pass_hash = password_hash($pass_baru, PASSWORD_DEFAULT);
        mysqli_query($koneksi, "UPDATE admin SET nama='$nama', kode_role='$kode_role', password='$pass_hash' WHERE id_admin='$id_adm'");
    } else {
        mysqli_query($koneksi, "UPDATE admin SET nama='$nama', kode_role='$kode_role' WHERE id_admin='$id_adm'");
    }
    $pesan_sukses = "Data akun operator berhasil diperbarui.";
}

// 5. Proses Hapus Akun Admin
if (isset($_GET['hapus_admin'])) {
    $id_hapus = (int) $_GET['hapus_admin'];
    $id_aktif = (int) ($_SESSION['id_admin'] ?? 0);

    if ($id_hapus === $id_aktif) {
        $pesan_error = "Anda tidak dapat menghapus akun yang sedang digunakan untuk login.";
    } else {
        mysqli_query($koneksi, "DELETE FROM admin WHERE id_admin='$id_hapus'");
        $pesan_sukses = "Akun operator berhasil dihapus.";
    }
}

// 6. Proses Ubah Status / Role Akses Pegawai (Super Admin, Admin Poliklinik, Pimpinan, atau Pegawai)
if (isset($_POST['ubah_role_pegawai'])) {
    $id_peg_role = (int)($_POST['id_pegawai_role'] ?? 0);
    $role_baru   = trim($_POST['kode_role_pegawai'] ?? 'pegawai');
    $id_unit_kl  = (int)($_POST['id_unit_kelola'] ?? 0);
    if (!in_array($role_baru, ['pegawai', 'super_admin', 'admin_poliklinik', 'admin_pusbangkar', 'admin_unit', 'pimpinan'], true)) {
        $role_baru = 'pegawai';
    }

    if ($id_peg_role <= 0) {
        $pesan_error = "Pilih pegawai terlebih dahulu.";
    } else {
        $role_esc = mysqli_real_escape_string($koneksi, $role_baru);
        $unit_sql = ($role_baru === 'pimpinan' && $id_unit_kl > 0) ? "'$id_unit_kl'" : "NULL";
        if ($role_baru === 'pegawai') {
            mysqli_query($koneksi, "DELETE FROM user_roles WHERE id_pegawai='$id_peg_role'");
        } else {
            mysqli_query($koneksi, "INSERT INTO user_roles (id_pegawai, kode_role, id_unit_kelola) VALUES ('$id_peg_role', '$role_esc', $unit_sql)
                ON DUPLICATE KEY UPDATE kode_role='$role_esc', id_unit_kelola=$unit_sql");
        }
        if ((int)($_SESSION['id_pegawai'] ?? 0) === $id_peg_role) {
            $_SESSION['kode_role'] = $role_baru;
        }
        $nama_r_lbl = [
            'pegawai'          => 'Pegawai Biasa',
            'super_admin'      => 'Super Admin',
            'admin_poliklinik' => 'Admin Poliklinik',
            'admin_pusbangkar' => 'Admin Pusbangkar',
            'admin_unit'       => 'Admin Poliklinik & Pusbangkar',
            'pimpinan'         => 'Pimpinan'
        ][$role_baru] ?? $role_baru;
        $pesan_sukses = "Status akses pegawai berhasil diubah menjadi '$nama_r_lbl'. Pegawai tetap dapat login menggunakan NIP & password-nya.";
    }
}

$unit_tree_role = getDaftarUnitTree($koneksi);

$q_peg_roles_all = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nip, p.nama, j.nama_jabatan, COALESCE(ur.kode_role, 'pegawai') AS kode_role_aktif, ur.id_unit_kelola
    FROM pegawai p
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    LEFT JOIN user_roles ur ON p.id_pegawai = ur.id_pegawai
    ORDER BY FIELD(COALESCE(ur.kode_role, 'pegawai'), 'super_admin', 'admin_poliklinik', 'admin_pusbangkar', 'admin_unit', 'pimpinan', 'pegawai'), p.nama ASC");
$peg_roles_list = [];
$peg_admin_khusus = [];
if ($q_peg_roles_all) {
    while ($rpr = mysqli_fetch_assoc($q_peg_roles_all)) {
        $peg_roles_list[] = $rpr;
        if ($rpr['kode_role_aktif'] !== 'pegawai') {
            $peg_admin_khusus[] = $rpr;
        }
    }
}

$katalog_menu = getKatalogMenuAdmin();
$q_roles      = mysqli_query($koneksi, "SELECT * FROM master_roles WHERE kode_role != 'pegawai' ORDER BY FIELD(kode_role, 'super_admin', 'admin_poliklinik', 'admin_pusbangkar', 'admin_unit', 'pimpinan')");
$roles_list   = [];
if ($q_roles) {
    while ($r = mysqli_fetch_assoc($q_roles)) {
        $roles_list[] = $r;
    }
}

$q_admins = mysqli_query($koneksi, "
    SELECT a.*, mr.nama_role 
    FROM admin a 
    LEFT JOIN master_roles mr ON a.kode_role = mr.kode_role 
    ORDER BY FIELD(a.kode_role, 'super_admin', 'admin_poliklinik', 'admin_pusbangkar', 'admin_unit', 'pimpinan'), a.nama ASC
");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen Role &amp; Akun Admin - SIAP PKTJ</title>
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
                    <h4 class="fw-bold mb-0">Role, Wewenang &amp; Akun Operator</h4>
                    <small class="text-muted">Kelola akun khusus Panel Administrator (terpisah dari data pegawai &amp; rekap absensi)</small>
                </div>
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

            <!-- Bagian 0: Ubah Status / Role Akses Pegawai (Super Admin, Admin Poliklinik, Pimpinan) -->
            <div class="card border-0 shadow-sm mb-4 border-start border-4 border-primary">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-primary"><i class="bi bi-person-badge me-1"></i>Ubah Status Pegawai (Super Admin / Admin Poliklinik / Pimpinan)</h6>
                        <small class="text-muted">Pegawai yang diberi hak akses tetap memakai NIP &amp; password masing-masing dan data absensi/remunerasinya tetap utuh.</small>
                    </div>
                </div>
                <div class="card-body">
                    <form method="POST" class="row g-2 align-items-end bg-light p-3 rounded mb-3 border">
                        <div class="col-md-4">
                            <label class="form-label small fw-semibold mb-1">Pilih Pegawai</label>
                            <select name="id_pegawai_role" class="form-select form-select-sm" required>
                                <option value="">-- Pilih Pegawai --</option>
                                <?php foreach ($peg_roles_list as $pr): ?>
                                    <option value="<?= (int)$pr['id_pegawai']; ?>">
                                        <?= htmlspecialchars($pr['nama']); ?> (<?= htmlspecialchars($pr['nip']); ?>) &mdash; [<?= htmlspecialchars($pr['kode_role_aktif']); ?>]
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Ubah Menjadi Role</label>
                            <select name="kode_role_pegawai" id="rolePegSelectAdd" class="form-select form-select-sm" onchange="document.getElementById('wrapUnitPimpinanAdd').style.display=(this.value==='pimpinan'?'':'none')" required>
                                <option value="super_admin">Super Admin (Akses Penuh)</option>
                                <option value="admin_poliklinik">Admin Poliklinik (Khusus Shift Poliklinik)</option>
                                <option value="admin_pusbangkar">Admin Pusbangkar (Khusus Shift Pusbangkar)</option>
                                <option value="admin_unit">Admin Poliklinik &amp; Pusbangkar (Keduanya)</option>
                                <option value="pimpinan">Pimpinan</option>
                                <option value="pegawai">Pegawai Biasa (Hapus Akses Admin)</option>
                            </select>
                        </div>
                        <div class="col-md-3" id="wrapUnitPimpinanAdd" style="display:none;">
                            <label class="form-label small fw-semibold mb-1">Lingkup Bawahan (Pimpinan)</label>
                            <select name="id_unit_kelola" class="form-select form-select-sm">
                                <option value="0">Seluruh Unit (Direktur / Wadir)</option>
                                <?php foreach ($unit_tree_role as $utr): ?>
                                    <option value="<?= (int)$utr['id_unit']; ?>">
                                        <?= str_repeat('— ', (int)$utr['depth']); ?><?= htmlspecialchars($utr['nama_unit']); ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" name="ubah_role_pegawai" class="btn btn-primary btn-sm w-100 fw-bold">
                                <i class="bi bi-check-circle me-1"></i>Simpan Role
                            </button>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0" style="font-size: 0.88rem;">
                            <thead class="table-light">
                                <tr>
                                    <th width="4%" class="text-center">No</th>
                                    <th width="14%">NIP</th>
                                    <th width="22%">Nama Pegawai</th>
                                    <th width="16%">Jabatan</th>
                                    <th width="18%">Status Role</th>
                                    <th width="18%">Lingkup Unit (Pimpinan)</th>
                                    <th width="8%" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($peg_admin_khusus)): ?>
                                    <tr><td colspan="7" class="text-center text-muted py-3">Belum ada pegawai yang diangkat menjadi Super Admin / Admin Poliklinik / Pimpinan.</td></tr>
                                <?php else:
                                    $no_pr = 1;
                                    foreach ($peg_admin_khusus as $pak):
                                        $uk_cur = (int)($pak['id_unit_kelola'] ?? 0);
                                ?>
                                    <tr>
                                        <form method="POST">
                                            <input type="hidden" name="id_pegawai_role" value="<?= (int)$pak['id_pegawai']; ?>">
                                            <td class="text-center"><?= $no_pr++; ?></td>
                                            <td class="fw-bold text-primary"><?= htmlspecialchars($pak['nip']); ?></td>
                                            <td><?= htmlspecialchars($pak['nama']); ?></td>
                                            <td class="small text-muted"><?= htmlspecialchars($pak['nama_jabatan'] ?: '-'); ?></td>
                                            <td>
                                                <select name="kode_role_pegawai" class="form-select form-select-sm">
                                                    <option value="super_admin" <?= $pak['kode_role_aktif'] === 'super_admin' ? 'selected' : ''; ?>>Super Admin</option>
                                                    <option value="admin_poliklinik" <?= $pak['kode_role_aktif'] === 'admin_poliklinik' ? 'selected' : ''; ?>>Admin Poliklinik</option>
                                                    <option value="admin_pusbangkar" <?= $pak['kode_role_aktif'] === 'admin_pusbangkar' ? 'selected' : ''; ?>>Admin Pusbangkar</option>
                                                    <option value="admin_unit" <?= $pak['kode_role_aktif'] === 'admin_unit' ? 'selected' : ''; ?>>Admin Poliklinik &amp; Pusbangkar</option>
                                                    <option value="pimpinan" <?= $pak['kode_role_aktif'] === 'pimpinan' ? 'selected' : ''; ?>>Pimpinan</option>
                                                    <option value="pegawai">Kembalikan ke Pegawai Biasa</option>
                                                </select>
                                            </td>
                                            <td>
                                                <?php if ($pak['kode_role_aktif'] === 'pimpinan'): ?>
                                                    <select name="id_unit_kelola" class="form-select form-select-sm">
                                                        <option value="0" <?= $uk_cur === 0 ? 'selected' : ''; ?>>Seluruh Unit (Direktur/Wadir)</option>
                                                        <?php foreach ($unit_tree_role as $utr): ?>
                                                            <option value="<?= (int)$utr['id_unit']; ?>" <?= $uk_cur === (int)$utr['id_unit'] ? 'selected' : ''; ?>>
                                                                <?= str_repeat('— ', (int)$utr['depth']); ?><?= htmlspecialchars($utr['nama_unit']); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                <?php else: ?>
                                                    <span class="small text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <button type="submit" name="ubah_role_pegawai" class="btn btn-success btn-sm fw-semibold w-100">Simpan</button>
                                            </td>
                                        </form>
                                    </tr>
                                <?php endforeach; endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Bagian 1: Kelola Akun Admin / Operator Terpisah -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0">Daftar Akun Panel Administrator</h6>
                </div>
                <div class="card-body">
                    <form method="POST" class="row g-2 align-items-end bg-light p-3 rounded mb-3 border">
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Username Login</label>
                            <input type="text" name="username" class="form-control form-control-sm" placeholder="cth: admin_poli" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-semibold mb-1">Nama Tampilan</label>
                            <input type="text" name="nama" class="form-control form-control-sm" placeholder="cth: Admin Poliklinik" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold mb-1">Role Wewenang</label>
                            <select name="kode_role" class="form-select form-select-sm" required>
                                <?php foreach ($roles_list as $rl): ?>
                                    <option value="<?= htmlspecialchars($rl['kode_role']); ?>"><?= htmlspecialchars($rl['nama_role']); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-semibold mb-1">Password</label>
                            <div class="input-group input-group-sm">
                                <input type="password" name="password" class="form-control" placeholder="Minimal 4 karakter" required>
                                <button type="button" class="btn btn-outline-secondary" onclick="togglePassField(this)" aria-label="Tampilkan atau sembunyikan password" title="Lihat/Sembunyikan Password">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" name="tambah_admin" class="btn btn-primary btn-sm w-100 fw-bold">+ Tambah Akun</button>
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0" style="font-size: 0.9rem;">
                            <thead class="table-light">
                                <tr>
                                    <th width="5%" class="text-center">No</th>
                                    <th width="18%">Username</th>
                                    <th width="24%">Nama Operator</th>
                                    <th width="23%">Role Akses</th>
                                    <th width="18%">Reset Password (Opsional)</th>
                                    <th width="12%" class="text-center">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php
                            if ($q_admins and mysqli_num_rows($q_admins) > 0):
                                $no = 1;
                                while ($adm = mysqli_fetch_assoc($q_admins)):
                            ?>
                                <tr>
                                    <form method="POST">
                                        <input type="hidden" name="id_admin" value="<?= $adm['id_admin']; ?>">
                                        <td class="text-center"><?= $no++; ?></td>
                                        <td class="fw-bold text-primary"><?= htmlspecialchars($adm['username']); ?></td>
                                        <td>
                                            <input type="text" name="nama" class="form-control form-control-sm" value="<?= htmlspecialchars($adm['nama']); ?>" required>
                                        </td>
                                        <td>
                                            <select name="kode_role" class="form-select form-select-sm">
                                                <?php foreach ($roles_list as $rl): ?>
                                                    <option value="<?= htmlspecialchars($rl['kode_role']); ?>" <?= ($adm['kode_role'] === $rl['kode_role']) ? 'selected' : ''; ?>>
                                                        <?= htmlspecialchars($rl['nama_role']); ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td>
                                            <div class="input-group input-group-sm">
                                                <input type="password" name="password_baru" class="form-control" placeholder="Kosongkan jika tetap">
                                                <button type="button" class="btn btn-outline-secondary" onclick="togglePassField(this)" aria-label="Tampilkan atau sembunyikan password" title="Lihat/Sembunyikan Password">
                                                    <i class="bi bi-eye"></i>
                                                </button>
                                            </div>
                                        </td>
                                        <td class="text-center">
                                            <div class="btn-group btn-group-sm">
                                                <button type="submit" name="update_admin" class="btn btn-success fw-semibold">Simpan</button>
                                                <?php if ((int)$adm['id_admin'] !== (int)($_SESSION['id_admin'] ?? 0)): ?>
                                                    <a href="?hapus_admin=<?= $adm['id_admin']; ?>" onclick="return confirm('Hapus akun operator ini?')" class="btn btn-outline-danger">Hapus</a>
                                                <?php endif; ?>
                                            </div>
                                        </td>
                                    </form>
                                </tr>
                            <?php
                                endwhile;
                            else:
                            ?>
                                <tr><td colspan="6" class="text-center text-muted">Belum ada akun operator.</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Bagian 2: Matriks Wewenang Menu per Role -->
            <div class="row g-3">
                <?php foreach ($roles_list as $role_item): 
                    $kode_r     = $role_item['kode_role'];
                    $menu_aktif = array_filter(array_map('trim', explode(',', $role_item['daftar_menu'])));
                    $is_super   = ($kode_r === 'super_admin');
                ?>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white py-3">
                            <h6 class="fw-bold text-primary mb-1"><?= htmlspecialchars($role_item['nama_role']); ?></h6>
                            <small class="text-muted d-block" style="font-size: 0.8rem;"><?= htmlspecialchars($role_item['deskripsi']); ?></small>
                        </div>
                        <form method="POST" class="card-body d-flex flex-column justify-content-between">
                            <input type="hidden" name="kode_role" value="<?= htmlspecialchars($kode_r); ?>">
                            <div class="mb-3">
                                <?php foreach ($katalog_menu as $kode_m => $label_m): 
                                    $checked  = ($is_super or in_array($kode_m, $menu_aktif));
                                    $disabled = ($is_super or $kode_m === 'dashboard') ? 'disabled' : '';
                                ?>
                                <div class="form-check mb-1">
                                    <input class="form-check-input" type="checkbox" name="menu[]" value="<?= $kode_m; ?>" id="chk_<?= $kode_r . '_' . $kode_m; ?>" <?= $checked ? 'checked' : ''; ?> <?= $disabled; ?>>
                                    <?php if ($disabled and $checked): ?>
                                        <input type="hidden" name="menu[]" value="<?= $kode_m; ?>">
                                    <?php endif; ?>
                                    <label class="form-check-label small" for="chk_<?= $kode_r . '_' . $kode_m; ?>">
                                        <?= htmlspecialchars($label_m); ?>
                                    </label>
                                </div>
                                <?php endforeach; ?>
                            </div>
                            <?php if (!$is_super): ?>
                                <button type="submit" name="simpan_wewenang" class="btn btn-primary btn-sm w-100 fw-semibold">Simpan Wewenang</button>
                            <?php else: ?>
                                <button type="button" class="btn btn-secondary btn-sm w-100" disabled>Akses Penuh (Terkunci)</button>
                            <?php endif; ?>
                        </form>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function togglePassField(btn) {
    var grp = btn.closest('.input-group');
    if (!grp) return;
    var inp = grp.querySelector('input');
    if (!inp) return;
    var icon = btn.querySelector('i');
    if (inp.type === 'password') {
        inp.type = 'text';
        if (icon) { icon.classList.remove('bi-eye'); icon.classList.add('bi-eye-slash'); }
    } else {
        inp.type = 'password';
        if (icon) { icon.classList.remove('bi-eye-slash'); icon.classList.add('bi-eye'); }
    }
}
</script>
</body>
</html>