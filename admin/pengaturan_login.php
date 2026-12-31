<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'ganti_background');

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS pengaturan (
    id INT(11) NOT NULL PRIMARY KEY,
    logo_login VARCHAR(255) DEFAULT '',
    bg_login VARCHAR(255) DEFAULT '',
    warna_menu VARCHAR(20) DEFAULT '#0d6efd',
    warna_teks_menu VARCHAR(20) DEFAULT '#ffffff',
    warna_latar VARCHAR(20) DEFAULT '#f8f9fa'
)");
mysqli_query($koneksi, "INSERT IGNORE INTO pengaturan (id, logo_login, bg_login) VALUES (1, '', '')");

// Pastikan kolom warna tersedia jika tabel pengaturan sudah ada sebelumnya
$kolom_warna = [
    'warna_menu'      => "VARCHAR(20) DEFAULT '#0d6efd'",
    'warna_teks_menu' => "VARCHAR(20) DEFAULT '#ffffff'",
    'warna_latar'     => "VARCHAR(20) DEFAULT '#f8f9fa'"
];
foreach ($kolom_warna as $k => $tipe) {
    $cek_k = mysqli_query($koneksi, "SHOW COLUMNS FROM pengaturan LIKE '$k'");
    if ($cek_k and mysqli_num_rows($cek_k) == 0) {
        mysqli_query($koneksi, "ALTER TABLE pengaturan ADD COLUMN `$k` $tipe");
    }
}

$folder_tujuan = "../assets/img/";
if (!is_dir($folder_tujuan)) {
    mkdir($folder_tujuan, 0777, true);
}

// Proses Upload Logo Perguruan Tinggi
if (isset($_POST['simpan_logo'])) {
    if (!empty($_FILES['gambar_logo']['name'])) {
        $nama_file = $_FILES['gambar_logo']['name'];
        $tmp_file  = $_FILES['gambar_logo']['tmp_name'];
        $ekstensi  = strtolower(pathinfo($nama_file, PATHINFO_EXTENSION));
        $izin_eks  = ['jpg', 'jpeg', 'png', 'webp'];

        if (in_array($ekstensi, $izin_eks, true) && @getimagesize($tmp_file) !== false) {
            $nama_baru = "logo_kampus_" . time() . "." . $ekstensi;
            
            $q_lama = mysqli_query($koneksi, "SELECT logo_login FROM pengaturan WHERE id=1");
            $lama = $q_lama ? mysqli_fetch_assoc($q_lama) : [];
            if (!empty($lama['logo_login']) and file_exists($folder_tujuan . $lama['logo_login'])) {
                unlink($folder_tujuan . $lama['logo_login']);
            }

            if (move_uploaded_file($tmp_file, $folder_tujuan . $nama_baru)) {
                mysqli_query($koneksi, "UPDATE pengaturan SET logo_login='$nama_baru' WHERE id=1");
                $pesan_sukses = "Logo perguruan tinggi berhasil diperbarui!";
            } else {
                $pesan_error = "Gagal mengunggah logo ke folder assets/img.";
            }
        } else {
            $pesan_error = "Format logo harus PNG, JPG, JPEG, atau WEBP!";
        }
    }
}

// Proses Hapus Logo
if (isset($_POST['hapus_logo'])) {
    $q_lama = mysqli_query($koneksi, "SELECT logo_login FROM pengaturan WHERE id=1");
    $lama = $q_lama ? mysqli_fetch_assoc($q_lama) : [];
    if (!empty($lama['logo_login']) and file_exists($folder_tujuan . $lama['logo_login'])) {
        unlink($folder_tujuan . $lama['logo_login']);
    }
    mysqli_query($koneksi, "UPDATE pengaturan SET logo_login='' WHERE id=1");
    $pesan_sukses = "Logo berhasil dihapus.";
}

// Proses Upload Background Baru
if (isset($_POST['simpan_bg'])) {
    if (!empty($_FILES['gambar_bg']['name'])) {
        $nama_file = $_FILES['gambar_bg']['name'];
        $tmp_file  = $_FILES['gambar_bg']['tmp_name'];
        $ekstensi  = strtolower(pathinfo($nama_file, PATHINFO_EXTENSION));
        $izin_eks  = ['jpg', 'jpeg', 'png', 'webp'];

        if (in_array($ekstensi, $izin_eks, true) && @getimagesize($tmp_file) !== false) {
            $nama_baru = "bg_login_" . time() . "." . $ekstensi;
            
            $q_lama = mysqli_query($koneksi, "SELECT bg_login FROM pengaturan WHERE id=1");
            $lama = $q_lama ? mysqli_fetch_assoc($q_lama) : [];
            if (!empty($lama['bg_login']) and file_exists($folder_tujuan . $lama['bg_login'])) {
                unlink($folder_tujuan . $lama['bg_login']);
            }

            if (move_uploaded_file($tmp_file, $folder_tujuan . $nama_baru)) {
                mysqli_query($koneksi, "UPDATE pengaturan SET bg_login='$nama_baru' WHERE id=1");
                $pesan_sukses = "Latar belakang halaman login berhasil diperbarui!";
            } else {
                $pesan_error = "Gagal mengunggah gambar background ke folder assets/img.";
            }
        } else {
            $pesan_error = "Format file harus JPG, JPEG, PNG, atau WEBP!";
        }
    }
}

// Proses Reset Background
if (isset($_POST['reset_bg'])) {
    $q_lama = mysqli_query($koneksi, "SELECT bg_login FROM pengaturan WHERE id=1");
    $lama = $q_lama ? mysqli_fetch_assoc($q_lama) : [];
    if (!empty($lama['bg_login']) and file_exists($folder_tujuan . $lama['bg_login'])) {
        unlink($folder_tujuan . $lama['bg_login']);
    }
    mysqli_query($koneksi, "UPDATE pengaturan SET bg_login='' WHERE id=1");
    $pesan_sukses = "Latar belakang dikembalikan ke tampilan polos bawaan.";
}

// Proses Simpan Warna Menu & Latar Belakang
if (isset($_POST['simpan_warna'])) {
    $w_menu  = mysqli_real_escape_string($koneksi, $_POST['warna_menu'] ?? '#0d6efd');
    $w_teks  = mysqli_real_escape_string($koneksi, $_POST['warna_teks_menu'] ?? '#ffffff');
    $w_latar = mysqli_real_escape_string($koneksi, $_POST['warna_latar'] ?? '#f8f9fa');

    mysqli_query($koneksi, "UPDATE pengaturan SET warna_menu='$w_menu', warna_teks_menu='$w_teks', warna_latar='$w_latar' WHERE id=1");
    $pesan_sukses = "Warna menu dan latar belakang halaman berhasil diperbarui!";
}

// Proses Reset Warna ke Default
if (isset($_POST['reset_warna'])) {
    mysqli_query($koneksi, "UPDATE pengaturan SET warna_menu='#0d6efd', warna_teks_menu='#ffffff', warna_latar='#f8f9fa' WHERE id=1");
    $pesan_sukses = "Warna menu dan latar belakang dikembalikan ke warna bawaan.";
}

$q_data = mysqli_query($koneksi, "SELECT * FROM pengaturan WHERE id=1");
$data_pengaturan = $q_data ? mysqli_fetch_assoc($q_data) : [];
$warna_menu_aktif  = !empty($data_pengaturan['warna_menu']) ? $data_pengaturan['warna_menu'] : '#0d6efd';
$warna_teks_aktif  = !empty($data_pengaturan['warna_teks_menu']) ? $data_pengaturan['warna_teks_menu'] : '#ffffff';
$warna_latar_aktif = !empty($data_pengaturan['warna_latar']) ? $data_pengaturan['warna_latar'] : '#f8f9fa';
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengaturan Tampilan &amp; Warna - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">

<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <h3 class="mb-4 fw-bold">Pengaturan Tampilan &amp; Warna Sistem</h3>

            <?php if (isset($pesan_sukses)): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <?= $pesan_sukses; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (isset($pesan_error)): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <?= $pesan_error; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Pengaturan Warna Menu & Latar Belakang -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white fw-bold py-3">Warna Menu &amp; Latar Belakang Halaman</div>
                <div class="card-body">
                    <form method="POST">
                        <div class="row g-3 align-items-end">
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Warna Menu (Sidebar &amp; Navbar)</label>
                                <div class="input-group">
                                    <input type="color" name="warna_menu" id="inputWarnaMenu" class="form-control form-control-color" value="<?= htmlspecialchars($warna_menu_aktif); ?>" oninput="updatePreviewWarna()">
                                    <input type="text" id="hexWarnaMenu" class="form-control bg-light" value="<?= htmlspecialchars($warna_menu_aktif); ?>" readonly>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Warna Teks Menu</label>
                                <div class="input-group">
                                    <input type="color" name="warna_teks_menu" id="inputWarnaTeks" class="form-control form-control-color" value="<?= htmlspecialchars($warna_teks_aktif); ?>" oninput="updatePreviewWarna()">
                                    <input type="text" id="hexWarnaTeks" class="form-control bg-light" value="<?= htmlspecialchars($warna_teks_aktif); ?>" readonly>
                                </div>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Warna Latar Belakang Halaman</label>
                                <div class="input-group">
                                    <input type="color" name="warna_latar" id="inputWarnaLatar" class="form-control form-control-color" value="<?= htmlspecialchars($warna_latar_aktif); ?>" oninput="updatePreviewWarna()">
                                    <input type="text" id="hexWarnaLatar" class="form-control bg-light" value="<?= htmlspecialchars($warna_latar_aktif); ?>" readonly>
                                </div>
                            </div>
                            <div class="col-md-3 d-flex gap-2">
                                <button type="submit" name="simpan_warna" class="btn btn-primary fw-bold w-100">Simpan Warna</button>
                                <button type="submit" name="reset_warna" class="btn btn-outline-secondary">Reset</button>
                            </div>
                        </div>

                        <!-- Kotak Pratinjau Langsung -->
                        <div class="mt-3 p-3 rounded border" id="previewLatar" style="background-color: <?= htmlspecialchars($warna_latar_aktif); ?>;">
                            <div class="small text-muted mb-2 fw-semibold">Pratinjau Tampilan:</div>
                            <div class="d-flex rounded overflow-hidden shadow-sm" style="max-width: 480px; height: 70px;">
                                <div id="previewMenu" class="p-3 fw-bold d-flex align-items-center" style="width: 180px; background-color: <?= htmlspecialchars($warna_menu_aktif); ?>; color: <?= htmlspecialchars($warna_teks_aktif); ?>;">
                                    Menu SIAP PKTJ
                                </div>
                                <div class="p-3 bg-white flex-grow-1 d-flex align-items-center text-dark small">
                                    Area Konten &amp; Latar Belakang
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <div class="row g-4">
                <!-- Pengaturan Logo Perguruan Tinggi -->
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">Logo Perguruan Tinggi</div>
                        <div class="card-body">
                            <div class="text-center p-3 mb-3 bg-light border rounded">
                                <?php if (!empty($data_pengaturan['logo_login']) and file_exists("../assets/img/" . $data_pengaturan['logo_login'])): ?>
                                    <img src="../assets/img/<?= htmlspecialchars($data_pengaturan['logo_login']); ?>" style="max-height: 100px; width: auto;">
                                <?php else: ?>
                                    <span class="text-muted small">Belum ada logo terpasang</span>
                                <?php endif; ?>
                            </div>

                            <form method="POST" enctype="multipart/form-data">
                                <div class="mb-3">
                                    <label class="form-label small fw-bold">Unggah File Logo (Disarankan PNG Transparan)</label>
                                    <input type="file" name="gambar_logo" class="form-control" accept=".jpg,.jpeg,.png,.webp" required>
                                </div>
                                <button type="submit" name="simpan_logo" class="btn btn-primary w-100">Simpan Logo</button>
                            </form>

                            <?php if (!empty($data_pengaturan['logo_login'])): ?>
                            <form method="POST" class="mt-2">
                                <button type="submit" name="hapus_logo" class="btn btn-outline-danger btn-sm w-100">Hapus Logo</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Pengaturan Background Login -->
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold">Latar Belakang Halaman Login</div>
                        <div class="card-body">
                            <div class="text-center p-2 mb-3 bg-light border rounded">
                                <?php if (!empty($data_pengaturan['bg_login']) and file_exists("../assets/img/" . $data_pengaturan['bg_login'])): ?>
                                    <img src="../assets/img/<?= htmlspecialchars($data_pengaturan['bg_login']); ?>" class="img-fluid rounded" style="max-height: 110px; width: 100%; object-fit: cover;">
                                <?php else: ?>
                                    <span class="text-muted small">Menggunakan latar polos bawaan</span>
                                <?php endif; ?>
                            </div>

                            <form method="POST" enctype="multipart/form-data">
                                <div class="mb-3">
                                    <label class="form-label small fw-bold">Unggah Gambar Background Baru</label>
                                    <input type="file" name="gambar_bg" class="form-control" accept=".jpg,.jpeg,.png,.webp" required>
                                </div>
                                <button type="submit" name="simpan_bg" class="btn btn-primary w-100">Simpan Background</button>
                            </form>

                            <?php if (!empty($data_pengaturan['bg_login'])): ?>
                            <form method="POST" class="mt-2">
                                <button type="submit" name="reset_bg" class="btn btn-outline-danger btn-sm w-100">Kembalikan Polos</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function updatePreviewWarna() {
    const wMenu  = document.getElementById('inputWarnaMenu').value;
    const wTeks  = document.getElementById('inputWarnaTeks').value;
    const wLatar = document.getElementById('inputWarnaLatar').value;

    document.getElementById('hexWarnaMenu').value  = wMenu;
    document.getElementById('hexWarnaTeks').value  = wTeks;
    document.getElementById('hexWarnaLatar').value = wLatar;

    document.getElementById('previewMenu').style.backgroundColor  = wMenu;
    document.getElementById('previewMenu').style.color            = wTeks;
    document.getElementById('previewLatar').style.backgroundColor = wLatar;
}
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>