<?php
session_start();
include '../config/koneksi.php';

if (isset($_SESSION['status']) && $_SESSION['status'] === 'login') {
    header("Location: " . (($_SESSION['role'] ?? '') === 'admin' ? '../admin/dashboard.php' : '../Pegawai/dashboard.php'));
    exit;
}

$sukses = '';
$error  = '';

$jabatan_list = [];
$qj = @mysqli_query($koneksi, "SELECT id_jabatan, nama_jabatan, kelas_jabatan FROM jabatan ORDER BY nama_jabatan ASC");
if ($qj) {
    while ($rj = mysqli_fetch_assoc($qj)) {
        $jabatan_list[] = $rj;
    }
}

if (isset($_POST['register_pegawai'])) {
    $nip_raw   = preg_replace('/\s+/', '', trim($_POST['nip'] ?? ''));
    $nama_raw  = trim($_POST['nama'] ?? '');
    $id_jab    = (int)($_POST['id_jabatan'] ?? 0);
    $st_kep    = in_array($_POST['status_kepegawaian'] ?? '', ['PNS', 'CPNS', 'PPPK', 'BLU'], true) ? $_POST['status_kepegawaian'] : 'PNS';
    $kat_peg   = ($_POST['kategori_pegawai'] ?? 'Tendik') === 'Dosen' ? 'Dosen' : 'Tendik';
    $tipe_krj  = ($_POST['tipe_kerja'] ?? 'Reguler') === 'Shift' ? 'Shift' : 'Reguler';
    $pass1     = trim($_POST['password'] ?? '');
    $pass2     = trim($_POST['password_konfirmasi'] ?? '');

    if ($nip_raw === '' || $nama_raw === '' || $pass1 === '') {
        $error = "NIP, Nama Lengkap, dan Password wajib diisi.";
    } elseif (strlen($pass1) < 5) {
        $error = "Password minimal 5 karakter.";
    } elseif ($pass1 !== $pass2) {
        $error = "Konfirmasi password tidak cocok.";
    } else {
        $nip_esc  = mysqli_real_escape_string($koneksi, $nip_raw);
        $cek_dup  = mysqli_query($koneksi, "SELECT id_pegawai, status_akun FROM pegawai WHERE nip='$nip_esc' LIMIT 1");
        if ($cek_dup && mysqli_num_rows($cek_dup) > 0) {
            $r_dup = mysqli_fetch_assoc($cek_dup);
            if (($r_dup['status_akun'] ?? 'Disetujui') === 'Menunggu') {
                $error = "NIP tersebut sudah terdaftar dan sedang menunggu verifikasi Admin.";
            } else {
                $error = "NIP tersebut sudah terdaftar di sistem. Silakan login atau hubungi Admin.";
            }
        } else {
            $nama_esc  = mysqli_real_escape_string($koneksi, $nama_raw);
            $pass_hash = mysqli_real_escape_string($koneksi, password_hash($pass1, PASSWORD_DEFAULT));
            $jab_sql   = ($id_jab > 0) ? "'$id_jab'" : "NULL";
            $bobot_def = ($st_kep === 'PPPK') ? 20.00 : (($st_kep === 'CPNS') ? 80.00 : 100.00);

            $ins = mysqli_query($koneksi, "INSERT INTO pegawai (nip, nama, password, id_jabatan, status_kepegawaian, kategori_pegawai, tipe_kerja, bobot_pedoman, status_akun, status_verif_wajah)
                                           VALUES ('$nip_esc', '$nama_esc', '$pass_hash', $jab_sql, '$st_kep', '$kat_peg', '$tipe_krj', '$bobot_def', 'Menunggu', 'Belum')");
            if ($ins) {
                $sukses = "Registrasi akun berhasil dikirim! Akun Anda berstatus <b>Menunggu Persetujuan Admin</b>. Setelah disetujui Admin, Anda dapat login dan melakukan registrasi wajah perdana.";
            } else {
                $error = "Gagal menyimpan pendaftaran: " . htmlspecialchars(mysqli_error($koneksi));
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Halaman Registrasi Akun Pegawai SIAP PKTJ — Sistem Informasi Absensi Pegawai dan Remunerasi Politeknik Keselamatan Transportasi Jalan.">
    <meta name="robots" content="index, follow">
    <link rel="canonical" href="https://siap.pktj.ac.id/auth/register.php">
    <link rel="icon" type="image/jpeg" href="../assets/img/ikon_siap_pktj.jpg">
    <link rel="apple-touch-icon" href="../assets/img/ikon_siap_pktj.jpg">
    <title>Registrasi Akun Pegawai - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            min-height: 100vh;
            background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 55%, #0f4c81 100%);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .reg-card {
            width: 100%;
            max-width: 500px;
            background: #ffffff;
            border-radius: 18px;
            box-shadow: 0 24px 60px rgba(0, 0, 0, 0.35);
            padding: 28px 30px;
        }
    </style>
</head>
<body>
<div class="reg-card">
    <div class="text-center mb-3">
        <img src="../assets/img/ikon_siap_pktj.jpg" alt="Ikon SIAP PKTJ" style="width: 68px; height: 68px; object-fit: cover; border-radius: 16px; box-shadow: 0 6px 16px rgba(15,76,129,0.22);" class="mb-2 d-block mx-auto">
        <span class="badge bg-primary-subtle text-primary px-3 py-1 rounded-pill fw-bold mb-2">SIAP PKTJ</span>
        <h4 class="fw-bold mb-1">Registrasi Akun Pegawai</h4>
        <p class="text-muted small mb-0">Pendaftaran akun baru memerlukan verifikasi &amp; persetujuan Admin sebelum dapat digunakan.</p>
    </div>

    <?php if ($sukses !== ''): ?>
        <div class="alert alert-success small"><?= $sukses; ?></div>
        <div class="d-grid mt-3">
            <a href="login.php" class="btn btn-primary fw-bold">Kembali ke Halaman Login</a>
        </div>
    <?php else: ?>
        <?php if ($error !== ''): ?>
            <div class="alert alert-danger small"><?= htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <form method="POST" class="row g-2">
            <div class="col-12">
                <label class="form-label small fw-bold mb-1">NIP / ID Pegawai <span class="text-danger">*</span></label>
                <input type="text" name="nip" class="form-control form-control-sm" placeholder="Contoh: 199206152023212050" value="<?= htmlspecialchars($_POST['nip'] ?? ''); ?>" required>
            </div>
            <div class="col-12">
                <label class="form-label small fw-bold mb-1">Nama Lengkap &amp; Gelar <span class="text-danger">*</span></label>
                <input type="text" name="nama" class="form-control form-control-sm" placeholder="Nama lengkap sesuai SK" value="<?= htmlspecialchars($_POST['nama'] ?? ''); ?>" required>
            </div>
            <div class="col-12">
                <label class="form-label small fw-bold mb-1">Jabatan</label>
                <select name="id_jabatan" class="form-select form-select-sm">
                    <option value="0">-- Pilih Jabatan (Opsional) --</option>
                    <?php foreach ($jabatan_list as $jb): ?>
                        <option value="<?= (int)$jb['id_jabatan']; ?>" <?= ((int)($_POST['id_jabatan'] ?? 0) === (int)$jb['id_jabatan']) ? 'selected' : ''; ?>>
                            <?= htmlspecialchars($jb['nama_jabatan']); ?> (Kelas <?= htmlspecialchars($jb['kelas_jabatan'] ?? '-'); ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-4">
                <label class="form-label small fw-bold mb-1">Status</label>
                <select name="status_kepegawaian" class="form-select form-select-sm">
                    <option value="PNS">PNS</option>
                    <option value="CPNS">CPNS</option>
                    <option value="PPPK">PPPK</option>
                    <option value="BLU">BLU</option>
                </select>
            </div>
            <div class="col-4">
                <label class="form-label small fw-bold mb-1">Kategori</label>
                <select name="kategori_pegawai" class="form-select form-select-sm">
                    <option value="Tendik">Tendik</option>
                    <option value="Dosen">Dosen</option>
                </select>
            </div>
            <div class="col-4">
                <label class="form-label small fw-bold mb-1">Pola Kerja</label>
                <select name="tipe_kerja" class="form-select form-select-sm">
                    <option value="Reguler">Jam Normal</option>
                    <option value="Shift">Shift</option>
                </select>
            </div>
            <div class="col-6">
                <label class="form-label small fw-bold mb-1">Password <span class="text-danger">*</span></label>
                <div class="input-group input-group-sm">
                    <input type="password" name="password" id="regPass" class="form-control" minlength="5" required>
                    <button type="button" class="btn btn-outline-secondary" onclick="togglePassInput('regPass', this)" aria-label="Tampilkan atau sembunyikan password" title="Lihat/Sembunyikan Password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
            </div>
            <div class="col-6">
                <label class="form-label small fw-bold mb-1">Ulangi Password <span class="text-danger">*</span></label>
                <div class="input-group input-group-sm">
                    <input type="password" name="password_konfirmasi" id="regPassKonf" class="form-control" minlength="5" required>
                    <button type="button" class="btn btn-outline-secondary" onclick="togglePassInput('regPassKonf', this)" aria-label="Tampilkan atau sembunyikan password" title="Lihat/Sembunyikan Password">
                        <i class="bi bi-eye"></i>
                    </button>
                </div>
            </div>
            <div class="col-12 mt-3 d-grid">
                <button type="submit" name="register_pegawai" class="btn btn-primary fw-bold">Kirim Pendaftaran (Menunggu ACC Admin)</button>
            </div>
            <div class="col-12 text-center mt-2">
                <a href="login.php" class="small text-decoration-none">Sudah punya akun? <strong>Masuk di sini</strong></a>
            </div>
        </form>
    <?php endif; ?>
</div>
<script>
function togglePassInput(inputId, btn) {
    var inp = document.getElementById(inputId);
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
