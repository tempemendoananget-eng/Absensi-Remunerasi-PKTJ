<?php
session_start();
include '../config/koneksi.php';

if (!isset($_SESSION['status']) or $_SESSION['status'] !== 'login' or empty($_SESSION['id_pegawai'])) {
    header("Location: ../auth/login.php");
    exit;
}

date_default_timezone_set('Asia/Jakarta');
$id_pegawai = (int) $_SESSION['id_pegawai'];
$q_peg_sg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan WHERE p.id_pegawai='$id_pegawai' LIMIT 1");
$pegawai  = ($q_peg_sg && mysqli_num_rows($q_peg_sg) > 0) ? mysqli_fetch_assoc($q_peg_sg) : [];

// Pastikan tabel tersedia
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

// Helper simpan & kompres otomatis bukti sanggah (JPG, JPEG, PNG, PDF)
function simpanBuktiSanggah(array $fileArr, int $id_pegawai): array {
    if ($fileArr['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'msg' => 'Gagal mengunggah file bukti pendukung.'];
    }
    $ext = strtolower(pathinfo($fileArr['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf'], true)) {
        return ['ok' => false, 'msg' => 'Format file bukti harus JPG, JPEG, PNG, atau PDF.'];
    }
    if ($ext === 'pdf' && (int)$fileArr['size'] > 2 * 1024 * 1024) {
        return ['ok' => false, 'msg' => 'Ukuran file bukti PDF maksimal 2 MB.'];
    }
    if ((int)$fileArr['size'] > 5 * 1024 * 1024) {
        return ['ok' => false, 'msg' => 'Ukuran file bukti maksimal 5 MB.'];
    }

    $dir_upload = __DIR__ . '/../uploads/sanggah/';
    if (!is_dir($dir_upload)) {
        @mkdir($dir_upload, 0755, true);
    }
    if (!file_exists($dir_upload . 'index.html')) {
        @file_put_contents($dir_upload . 'index.html', '');
    }

    $nama_baru = 'sanggah_' . $id_pegawai . '_' . date('Ymd_His') . '_' . rand(100, 999) . '.' . $ext;
    $tujuan    = $dir_upload . $nama_baru;

    if ($ext === 'pdf') {
        $fh_pdf = @fopen($fileArr['tmp_name'], 'rb');
        $hdr_pdf = $fh_pdf ? @fread($fh_pdf, 5) : '';
        if ($fh_pdf) @fclose($fh_pdf);
        if ($hdr_pdf !== '%PDF-') {
            return ['ok' => false, 'msg' => 'Isi file tidak sesuai format PDF yang valid.'];
        }
        if (!move_uploaded_file($fileArr['tmp_name'], $tujuan)) {
            return ['ok' => false, 'msg' => 'Gagal menyimpan file PDF ke server.'];
        }
        return ['ok' => true, 'file' => $nama_baru];
    }

    if (@getimagesize($fileArr['tmp_name']) === false) {
        return ['ok' => false, 'msg' => 'Isi file tidak sesuai format gambar JPG/PNG yang valid.'];
    }

    // Kompresi otomatis gambar JPG/PNG jika library GD tersedia
    if (function_exists('imagecreatefromjpeg') && function_exists('imagecreatetruecolor')) {
        $info = @getimagesize($fileArr['tmp_name']);
        if ($info) {
            $img = null;
            if ($info['mime'] === 'image/jpeg') {
                $img = @imagecreatefromjpeg($fileArr['tmp_name']);
            } elseif ($info['mime'] === 'image/png') {
                $img = @imagecreatefrompng($fileArr['tmp_name']);
            }

            if ($img) {
                $w = imagesx($img);
                $h = imagesy($img);
                if ($w > 1280) {
                    $newW = 1280;
                    $newH = (int)round(($h / $w) * 1280);
                    $canvas = imagecreatetruecolor($newW, $newH);
                    if ($info['mime'] === 'image/png') {
                        imagealphablending($canvas, false);
                        imagesavealpha($canvas, true);
                    }
                    imagecopyresampled($canvas, $img, 0, 0, 0, 0, $newW, $newH, $w, $h);
                    imagedestroy($img);
                    $img = $canvas;
                }

                $saved = ($info['mime'] === 'image/png')
                    ? imagepng($img, $tujuan, 7)
                    : imagejpeg($img, $tujuan, 78);
                imagedestroy($img);

                if ($saved) {
                    return ['ok' => true, 'file' => $nama_baru];
                }
            }
        }
    }

    if (!move_uploaded_file($fileArr['tmp_name'], $tujuan)) {
        return ['ok' => false, 'msg' => 'Gagal menyimpan file gambar ke server.'];
    }
    return ['ok' => true, 'file' => $nama_baru];
}

$set_sg = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT * FROM pengaturan_sanggah WHERE id=1"));
$batas_per_bulan   = (int) ($set_sg['batas_per_bulan'] ?? 3);
$batas_hari_mundur = (int) ($set_sg['batas_hari_mundur'] ?? 7);

$bulan_ini = date('Y-m');
$q_pakai = mysqli_query($koneksi, "
    SELECT COUNT(*) AS jml 
    FROM sanggah_absensi 
    WHERE id_pegawai='$id_pegawai' 
      AND tanggal_absen LIKE '$bulan_ini%' 
      AND status IN ('Menunggu', 'Disetujui')
");
$terpakai_bulan_ini = (int) (mysqli_fetch_assoc($q_pakai)['jml'] ?? 0);
$sisa_kuota         = max(0, $batas_per_bulan - $terpakai_bulan_ini);

$pesan_sukses = '';
$pesan_error  = '';

if (isset($_POST['kirim_sanggah'])) {
    $tanggal_absen = mysqli_real_escape_string($koneksi, trim($_POST['tanggal_absen']));
    $jenis_kendala = mysqli_real_escape_string($koneksi, trim($_POST['jenis_kendala']));
    $jenis_koreksi = mysqli_real_escape_string($koneksi, trim($_POST['jenis_koreksi']));
    $jam_masuk     = trim($_POST['jam_masuk_usulan'] ?? '');
    $jam_keluar    = trim($_POST['jam_keluar_usulan'] ?? '');
    $alasan        = mysqli_real_escape_string($koneksi, trim($_POST['alasan']));

    $bulan_target = substr($tanggal_absen, 0, 7);
    $q_cek_kuota = mysqli_query($koneksi, "
        SELECT COUNT(*) AS jml 
        FROM sanggah_absensi 
        WHERE id_pegawai='$id_pegawai' 
          AND tanggal_absen LIKE '$bulan_target%' 
          AND status IN ('Menunggu', 'Disetujui')
    ");
    $terpakai_target = (int) (mysqli_fetch_assoc($q_cek_kuota)['jml'] ?? 0);

    $selisih_hari = floor((strtotime(date('Y-m-d')) - strtotime($tanggal_absen)) / 86400);

    if ($tanggal_absen === '' or $alasan === '') {
        $pesan_error = "Tanggal absensi dan alasan pengajuan wajib diisi.";
    } elseif ($tanggal_absen > date('Y-m-d')) {
        $pesan_error = "Tidak dapat mengajukan sanggah untuk tanggal yang belum berjalan.";
    } elseif ($selisih_hari > $batas_hari_mundur) {
        $pesan_error = "Batas waktu pengajuan sanggah untuk tanggal tersebut telah lewat (maksimal $batas_hari_mundur hari kalender ke belakang).";
    } elseif ($terpakai_target >= $batas_per_bulan) {
        $pesan_error = "Kuota pengajuan sanggah Anda pada bulan $bulan_target sudah habis ($batas_per_bulan kali per bulan).";
    } elseif (($jenis_koreksi === 'Masuk' or $jenis_koreksi === 'Masuk & Pulang') and $jam_masuk === '') {
        $pesan_error = "Silakan isi usulan Jam Masuk.";
    } elseif (($jenis_koreksi === 'Pulang' or $jenis_koreksi === 'Masuk & Pulang') and $jam_keluar === '') {
        $pesan_error = "Silakan isi usulan Jam Pulang.";
    } else {
        // Cek duplikasi pengajuan pada tanggal yang sama yang masih Menunggu/Disetujui
        $q_dup = mysqli_query($koneksi, "SELECT id_sanggah FROM sanggah_absensi WHERE id_pegawai='$id_pegawai' AND tanggal_absen='$tanggal_absen' AND status IN ('Menunggu','Disetujui') LIMIT 1");
        if ($q_dup and mysqli_num_rows($q_dup) > 0) {
            $pesan_error = "Anda sudah pernah mengajukan sanggah pada tanggal " . date('d/m/Y', strtotime($tanggal_absen)) . ".";
        } else {
            $nama_file_bukti = "NULL";
            if (!empty($_FILES['bukti_file']['name'])) {
                $res_up = simpanBuktiSanggah($_FILES['bukti_file'], $id_pegawai);
                if (!$res_up['ok']) {
                    $pesan_error = $res_up['msg'];
                } else {
                    $nama_file_bukti = "'" . mysqli_real_escape_string($koneksi, $res_up['file']) . "'";
                }
            }

            if ($pesan_error === '') {
                $jm_sql = ($jam_masuk !== '' and ($jenis_koreksi === 'Masuk' or $jenis_koreksi === 'Masuk & Pulang')) ? "'" . mysqli_real_escape_string($koneksi, $jam_masuk) . "'" : "NULL";
                $jp_sql = ($jam_keluar !== '' and ($jenis_koreksi === 'Pulang' or $jenis_koreksi === 'Masuk & Pulang')) ? "'" . mysqli_real_escape_string($koneksi, $jam_keluar) . "'" : "NULL";

                $ins = mysqli_query($koneksi, "INSERT INTO sanggah_absensi (id_pegawai, tanggal_absen, jenis_kendala, jenis_koreksi, jam_masuk_usulan, jam_keluar_usulan, alasan, bukti_file) VALUES ('$id_pegawai', '$tanggal_absen', '$jenis_kendala', '$jenis_koreksi', $jm_sql, $jp_sql, '$alasan', $nama_file_bukti)");
                if ($ins) {
                    $pesan_sukses = "Pengajuan sanggah perbaikan absensi berhasil dikirim dan menunggu verifikasi Admin.";
                    $terpakai_bulan_ini++;
                    $sisa_kuota = max(0, $batas_per_bulan - $terpakai_bulan_ini);
                } else {
                    $pesan_error = "Gagal mengirim pengajuan: " . mysqli_error($koneksi);
                }
            }
        }
    }
}

$q_riwayat = mysqli_query($koneksi, "SELECT * FROM sanggah_absensi WHERE id_pegawai='$id_pegawai' ORDER BY created_at DESC");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Sanggah Absensi Harian - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
</head>
<body>
<?php include 'navbar_pegawai.php'; ?>

<div class="container pb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold mb-0">Sanggah Absensi Harian</h4>
            <small class="text-muted">Ajukan koreksi jam kehadiran jika mengalami kendala jaringan/GPS atau lupa absen</small>
        </div>
        <div class="bg-white px-3 py-2 rounded shadow-sm border">
            <small class="text-muted d-block">Sisa Kuota Sanggah Bulan Ini:</small>
            <span class="fw-bold text-primary fs-6"><?= $sisa_kuota; ?> dari <?= $batas_per_bulan; ?> kali</span>
        </div>
    </div>

    <div class="alert alert-info border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 mb-3 small">
        <span><i class="bi bi-flag-fill me-1"></i>Ingin mengajukan <strong>Sanggah / Upload Bukti Apel Pagi &amp; Upacara</strong>?</span>
        <a href="apel_upacara.php#sanggah" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold">Buka Menu Apel &amp; Upacara &rarr;</a>
    </div>

    <?php if ($pesan_sukses): ?>
        <div class="alert alert-success py-2 small"><?= htmlspecialchars($pesan_sukses); ?></div>
    <?php endif; ?>
    <?php if ($pesan_error): ?>
        <div class="alert alert-danger py-2 small"><?= htmlspecialchars($pesan_error); ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-md-5">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0">Form Pengajuan Sanggah</h6>
                </div>
                <div class="card-body">
                    <form method="POST" enctype="multipart/form-data">
                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Tanggal Absensi yang Dikoreksi</label>
                            <input type="date" name="tanggal_absen" class="form-control form-control-sm" max="<?= date('Y-m-d'); ?>" min="<?= date('Y-m-d', strtotime("-{$batas_hari_mundur} days")); ?>" required>
                            <small class="text-muted" style="font-size: 0.75rem;">Maksimal <?= $batas_hari_mundur; ?> hari terakhir.</small>
                        </div>

                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Jenis Kendala</label>
                            <select name="jenis_kendala" class="form-select form-select-sm" required>
                                <option value="Kendala Jaringan / Sinyal">Kendala Jaringan / Sinyal</option>
                                <option value="Kendala GPS / Lokasi">Kendala GPS / Lokasi</option>
                                <option value="Lupa Absen Masuk">Lupa Absen Masuk</option>
                                <option value="Lupa Absen Pulang">Lupa Absen Pulang</option>
                                <option value="Mesin Fingerspot Bermasalah">Mesin Fingerspot Bermasalah</option>
                            </select>
                        </div>

                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Bagian yang Dikoreksi</label>
                            <select name="jenis_koreksi" id="jenis_koreksi" class="form-select form-select-sm" onchange="toggleInputJam()" required>
                                <option value="Masuk">Jam Masuk Saja</option>
                                <option value="Pulang">Jam Pulang Saja</option>
                                <option value="Masuk & Pulang">Jam Masuk &amp; Jam Pulang</option>
                            </select>
                        </div>

                        <div class="row g-2 mb-2">
                            <div class="col-6" id="box_jam_masuk">
                                <label class="form-label small fw-semibold mb-1">Usulan Jam Masuk</label>
                                <input type="time" name="jam_masuk_usulan" class="form-control form-control-sm" value="07:30">
                            </div>
                            <div class="col-6 d-none" id="box_jam_keluar">
                                <label class="form-label small fw-semibold mb-1">Usulan Jam Pulang</label>
                                <input type="time" name="jam_keluar_usulan" class="form-control form-control-sm" value="16:00">
                            </div>
                        </div>

                        <div class="mb-2">
                            <label class="form-label small fw-semibold mb-1">Keterangan / Alasan Lengkap</label>
                            <textarea name="alasan" rows="3" class="form-control form-control-sm" placeholder="Jelaskan kronologi kendala jaringan atau aktivitas saat lupa absen..." required></textarea>
                        </div>

                        <div class="mb-3">
                            <label class="form-label small fw-semibold mb-1">Bukti Pendukung (Screenshot / Foto / PDF, Maks. 5 MB)</label>
                            <input type="file" name="bukti_file" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.pdf">
                        </div>

                        <button type="submit" name="kirim_sanggah" class="btn btn-primary btn-sm w-100 fw-bold py-2" <?= ($sisa_kuota <= 0) ? 'disabled' : ''; ?>>
                            <?= ($sisa_kuota <= 0) ? 'Kuota Sanggah Bulan Ini Habis' : 'Kirim Pengajuan Sanggah'; ?>
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-md-7">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0">Riwayat Pengajuan Sanggah Anda</h6>
                </div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-bordered table-hover align-middle mb-0" style="font-size: 0.86rem;">
                            <thead class="table-light">
                                <tr>
                                    <th>Tanggal</th>
                                    <th>Kendala &amp; Koreksi</th>
                                    <th>Usulan Jam</th>
                                    <th>Bukti</th>
                                    <th>Status</th>
                                    <th>Catatan Admin</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php
                            if ($q_riwayat and mysqli_num_rows($q_riwayat) > 0):
                                while ($r = mysqli_fetch_assoc($q_riwayat)):
                                    $b_cls = 'bg-warning text-dark';
                                    if ($r['status'] === 'Disetujui') $b_cls = 'bg-success';
                                    elseif ($r['status'] === 'Ditolak') $b_cls = 'bg-danger';
                            ?>
                                <tr>
                                    <td class="fw-bold"><?= date('d/m/Y', strtotime($r['tanggal_absen'])); ?></td>
                                    <td>
                                        <div><?= htmlspecialchars($r['jenis_kendala']); ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($r['jenis_koreksi']); ?></small>
                                    </td>
                                    <td>
                                        <?php if (!empty($r['jam_masuk_usulan'])) echo "M: " . substr($r['jam_masuk_usulan'], 0, 5) . "<br>"; ?>
                                        <?php if (!empty($r['jam_keluar_usulan'])) echo "P: " . substr($r['jam_keluar_usulan'], 0, 5); ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if (!empty($r['bukti_file'])): ?>
                                            <a href="../uploads/sanggah/<?= urlencode($r['bukti_file']); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:0.75rem;">
                                                <i class="bi bi-paperclip"></i> Lihat
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge <?= $b_cls; ?>"><?= htmlspecialchars($r['status']); ?></span></td>
                                    <td><small class="text-muted"><?= htmlspecialchars($r['catatan_admin'] ?? '-'); ?></small></td>
                                </tr>
                            <?php
                                endwhile;
                            else:
                            ?>
                                <tr><td colspan="6" class="text-center text-muted py-3">Belum ada riwayat pengajuan sanggah.</td></tr>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function toggleInputJam() {
    const val = document.getElementById('jenis_koreksi').value;
    const boxMasuk = document.getElementById('box_jam_masuk');
    const boxKeluar = document.getElementById('box_jam_keluar');

    if (val === 'Masuk') {
        boxMasuk.classList.remove('d-none');
        boxKeluar.classList.add('d-none');
    } else if (val === 'Pulang') {
        boxMasuk.classList.add('d-none');
        boxKeluar.classList.remove('d-none');
    } else {
        boxMasuk.classList.remove('d-none');
        boxKeluar.classList.remove('d-none');
    }
}
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>