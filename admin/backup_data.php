<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'backup_data');
include_once '../config/backup_helper.php';

date_default_timezone_set('Asia/Jakarta');

// Ambil nama database aktif
$db_name = 'absensi_remunerasi';
$q_db = mysqli_query($koneksi, "SELECT DATABASE() AS db");
if ($q_db and $rdb = mysqli_fetch_assoc($q_db) and !empty($rdb['db'])) {
    $db_name = $rdb['db'];
}

// Folder penyimpanan riwayat backup di server
$backup_dir = __DIR__ . '/../backups';
if (!is_dir($backup_dir)) {
    @mkdir($backup_dir, 0755, true);
}
if (!file_exists($backup_dir . '/.htaccess')) {
    @file_put_contents($backup_dir . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
}

// Generator dump SQL disediakan oleh config/backup_helper.php (buatIsiSqlBackup)

// 1. Aksi Download Langsung Backup SQL (dan simpan arsip ke folder backups/)
if (isset($_POST['backup_sql'])) {
    $sql_content = buatIsiSqlBackup($koneksi, $db_name);
    $filename    = "Backup_SIAP_PKTJ_" . date('Y-m-d_His') . ".sql";
    @file_put_contents($backup_dir . '/' . $filename, $sql_content);

    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Content-Length: ' . strlen($sql_content));
    echo $sql_content;
    exit;
}

// 2. Aksi Download Backup Lengkap (SQL + Folder Uploads/Foto jika ada dalam 1 file ZIP)
if (isset($_POST['backup_zip']) and class_exists('ZipArchive')) {
    $sql_content = buatIsiSqlBackup($koneksi, $db_name);
    $zip_name    = "FullBackup_SIAP_PKTJ_" . date('Y-m-d_His') . ".zip";
    $zip_path    = $backup_dir . '/' . $zip_name;

    $zip = new ZipArchive();
    if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $zip->addFromString("database_{$db_name}_" . date('Y-m-d') . ".sql", $sql_content);

        // Sertakan folder uploads / foto jika tersedia di root aplikasi
        $kandidat_folder = ['uploads', 'upload', 'foto', 'assets/uploads'];
        $root_app = realpath(__DIR__ . '/..');
        foreach ($kandidat_folder as $kf) {
            $target_dir = $root_app . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $kf);
            if (is_dir($target_dir)) {
                $files = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($target_dir, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::LEAVES_ONLY
                );
                foreach ($files as $file) {
                    if (!$file->isDir()) {
                        $filePath     = $file->getRealPath();
                        $relativePath = substr($filePath, strlen($root_app) + 1);
                        $zip->addFile($filePath, str_replace('\\', '/', $relativePath));
                    }
                }
            }
        }
        $zip->close();

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $zip_name . '"');
        header('Content-Length: ' . filesize($zip_path));
        readfile($zip_path);
        exit;
    }
}

// 3. Aksi Download Arsip Backup Tersimpan
if (isset($_GET['unduh'])) {
    $f_req = basename($_GET['unduh']);
    $f_full = $backup_dir . '/' . $f_req;
    if (is_file($f_full)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $f_req . '"');
        header('Content-Length: ' . filesize($f_full));
        readfile($f_full);
        exit;
    }
}

// 4. Aksi Hapus Arsip Backup Tersimpan
if (isset($_GET['hapus'])) {
    $f_req = basename($_GET['hapus']);
    $f_full = $backup_dir . '/' . $f_req;
    if (is_file($f_full)) {
        @unlink($f_full);
    }
    header("Location: backup_data.php?msg=deleted");
    exit;
}

// 5. Aksi Restore Database dari File .SQL
if (isset($_POST['restore_sql']) and isset($_FILES['file_sql'])) {
    $err_up = $_FILES['file_sql']['error'] ?? UPLOAD_ERR_NO_FILE;
    $ext    = strtolower(pathinfo($_FILES['file_sql']['name'] ?? '', PATHINFO_EXTENSION));

    if ($err_up !== UPLOAD_ERR_OK or $ext !== 'sql') {
        $alert_err = "Pilih file backup yang valid dengan ekstensi <strong>.sql</strong>.";
    } else {
        $isi_sql = file_get_contents($_FILES['file_sql']['tmp_name']);
        if (empty(trim($isi_sql))) {
            $alert_err = "File SQL kosong dan tidak dapat dipulihkan.";
        } else {
            mysqli_query($koneksi, "SET FOREIGN_KEY_CHECKS = 0");
            $ok_restore = mysqli_multi_query($koneksi, $isi_sql);
            if ($ok_restore) {
                do {
                    if ($res = mysqli_store_result($koneksi)) {
                        mysqli_free_result($res);
                    }
                } while (mysqli_more_results($koneksi) and mysqli_next_result($koneksi));
            }
            mysqli_query($koneksi, "SET FOREIGN_KEY_CHECKS = 1");

            if ($ok_restore) {
                header("Location: backup_data.php?msg=restored");
                exit;
            } else {
                $alert_err = "Terjadi kesalahan saat restore database: " . htmlspecialchars(mysqli_error($koneksi));
            }
        }
    }
}

// Informasi statistik tabel database saat ini
$info_tabel = [];
$total_baris_db = 0;
$total_ukuran_kb = 0;
$q_status = mysqli_query($koneksi, "SHOW TABLE STATUS");
if ($q_status) {
    while ($st = mysqli_fetch_assoc($q_status)) {
        $rows = (int) ($st['Rows'] ?? 0);
        $size = round((($st['Data_length'] ?? 0) + ($st['Index_length'] ?? 0)) / 1024, 2);
        $total_baris_db += $rows;
        $total_ukuran_kb += $size;
        $info_tabel[] = [
            'nama' => $st['Name'],
            'rows' => $rows,
            'size' => $size
        ];
    }
}

// Jalankan backup otomatis harian jika dipicu manual
if (isset($_POST['jalankan_auto_backup_sekarang'])) {
    $res_ab = jalankanBackupOtomatis($koneksi, 14, true);
    header("Location: backup_data.php?msg=" . ($res_ab['ok'] ? 'auto_ok' : 'auto_err'));
    exit;
}

// Bersihkan foto selfie harian lama (> X hari) untuk menjaga kapasitas disk server
if (isset($_POST['bersihkan_selfie_lama'])) {
    $umur_h = (int)($_POST['umur_selfie_hari'] ?? 180);
    if (!in_array($umur_h, [90, 180, 365], true)) $umur_h = 180;
    $res_cl = bersihkanFotoSelfieLama($umur_h);
    $_SESSION['flash_clean_info'] = "Pembersihan foto selfie absensi lebih dari <b>{$umur_h} hari</b> selesai: <b>{$res_cl['terhapus']} file</b> dihapus (<b>{$res_cl['mb_bebas']} MB</b> ruang dibebaskan). Data rekap absensi &amp; Wajah Master tetap utuh.";
    header("Location: backup_data.php?msg=clean_ok");
    exit;
}

$stat_selfie   = hitungUkuranFolderStorage(__DIR__ . '/../assets/uploads/absensi');
$stat_master   = hitungUkuranFolderStorage(__DIR__ . '/../assets/uploads/wajah_master');
$stat_uploads  = hitungUkuranFolderStorage(__DIR__ . '/../uploads');
$stat_backups  = hitungUkuranFolderStorage($backup_dir);
$total_disk_mb = round(($stat_selfie['bytes'] + $stat_master['bytes'] + $stat_uploads['bytes'] + $stat_backups['bytes']) / (1024 * 1024), 2);
$flash_clean_info = $_SESSION['flash_clean_info'] ?? '';
unset($_SESSION['flash_clean_info']);

// Daftar file backup yang tersimpan di folder backups/
$arsip_files = [];
if (is_dir($backup_dir)) {
    foreach (scandir($backup_dir) as $fn) {
        if ($fn !== '.' and $fn !== '..' and $fn !== '.htaccess' and is_file($backup_dir . '/' . $fn)) {
            $arsip_files[] = [
                'nama'  => $fn,
                'size'  => round(filesize($backup_dir . '/' . $fn) / 1024, 2),
                'waktu' => filemtime($backup_dir . '/' . $fn)
            ];
        }
    }
    usort($arsip_files, function ($a, $b) {
        return $b['waktu'] <=> $a['waktu'];
    });
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup &amp; Restore Data - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                <div>
                    <h4 class="fw-bold mb-1">Backup &amp; Restore Data Sistem</h4>
                    <small class="text-muted">Database Aktif: <strong><?= htmlspecialchars($db_name); ?></strong> &bull; Total: <strong><?= count($info_tabel); ?> Tabel</strong> (<?= number_format($total_baris_db); ?> Record / <?= number_format($total_ukuran_kb, 2); ?> KB)</small>
                </div>
            </div>

            <?php
            if (isset($_GET['msg']) and $_GET['msg'] == 'restored') {
                echo '<div class="alert alert-success">✓ Database berhasil dipulihkan (restore) dari file backup SQL!</div>';
            } elseif (isset($_GET['msg']) and $_GET['msg'] == 'deleted') {
                echo '<div class="alert alert-info">File arsip backup telah dihapus dari server.</div>';
            } elseif (isset($_GET['msg']) and $_GET['msg'] == 'auto_ok') {
                echo '<div class="alert alert-success">✓ Backup otomatis (Database SQL + Berkas Upload ZIP) berhasil dibuat dan disimpan ke folder <code>backups/</code>!</div>';
            } elseif (isset($_GET['msg']) and $_GET['msg'] == 'clean_ok' && $flash_clean_info !== '') {
                echo '<div class="alert alert-success">✓ ' . $flash_clean_info . '</div>';
            } ?>
            <div class="card border-0 shadow-sm mb-3 border-start border-4 border-success">
                <div class="card-body py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <div class="fw-bold text-success">Backup Otomatis Hemat Disk Aktif (SQL 14 Hari &bull; ZIP Mingguan Maks. 2 Salinan)</div>
                        <small class="text-muted">Database (<code>.sql</code>) dicadangkan otomatis 1x sehari (retensi 14 hari), sedangkan arsip berkas upload (<code>.zip</code>) dibuat mingguan dan dibatasi 2 salinan terbaru agar kapasitas disk server selalu lega. Cron Server: <code>0 2 * * * php <?= htmlspecialchars(realpath(__DIR__ . '/../config/cron_backup.php') ?: 'config/cron_backup.php'); ?></code></small>
                    </div>
                    <form method="POST" class="m-0">
                        <button type="submit" name="jalankan_auto_backup_sekarang" class="btn btn-outline-success btn-sm fw-semibold">Jalankan Auto-Backup Sekarang</button>
                    </form>
                </div>
            </div>

            <!-- Pemantauan Kapasitas Penyimpanan & Pembersih Foto Selfie Lama -->
            <div class="card border-0 shadow-sm mb-4 border-start border-4 border-primary">
                <div class="card-body py-3">
                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                        <div>
                            <div class="fw-bold text-primary">Pemantauan Penyimpanan &amp; Pembersih Foto Selfie Lama</div>
                            <small class="text-muted">Total ruang berkas aplikasi saat ini: <strong><?= number_format($total_disk_mb, 2); ?> MB</strong> (Database MySQL: <strong><?= number_format($total_ukuran_kb / 1024, 2); ?> MB</strong>)</small>
                        </div>
                        <form method="POST" class="d-flex flex-wrap align-items-center gap-2 m-0" onsubmit="return confirm('Hapus file foto selfie absensi lama sesuai usia yang dipilih? Data rekap absensi dan Wajah Master TIDAK akan terhapus.');">
                            <select name="umur_selfie_hari" class="form-select form-select-sm" style="width:auto;">
                                <option value="90">Foto Selfie &gt; 3 Bulan (90 hari)</option>
                                <option value="180" selected>Foto Selfie &gt; 6 Bulan (180 hari — Disarankan)</option>
                                <option value="365">Foto Selfie &gt; 1 Tahun (365 hari)</option>
                            </select>
                            <button type="submit" name="bersihkan_selfie_lama" class="btn btn-outline-danger btn-sm fw-semibold">Bersihkan Foto Lama</button>
                        </form>
                    </div>
                    <div class="row g-2 small">
                        <div class="col-6 col-md-3">
                            <div class="p-2 rounded bg-light border">
                                <div class="text-muted">Foto Selfie Absensi</div>
                                <div class="fw-bold"><?= $stat_selfie['mb']; ?> MB <span class="text-muted fw-normal">(<?= $stat_selfie['files']; ?> file)</span></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-2 rounded bg-light border">
                                <div class="text-muted">Foto Wajah Master</div>
                                <div class="fw-bold"><?= $stat_master['mb']; ?> MB <span class="text-muted fw-normal">(<?= $stat_master['files']; ?> file)</span></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-2 rounded bg-light border">
                                <div class="text-muted">Data Dukung &amp; Pengumuman</div>
                                <div class="fw-bold"><?= $stat_uploads['mb']; ?> MB <span class="text-muted fw-normal">(<?= $stat_uploads['files']; ?> file)</span></div>
                            </div>
                        </div>
                        <div class="col-6 col-md-3">
                            <div class="p-2 rounded bg-light border">
                                <div class="text-muted">Arsip Folder Backups</div>
                                <div class="fw-bold"><?= $stat_backups['mb']; ?> MB <span class="text-muted fw-normal">(<?= $stat_backups['files']; ?> file)</span></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <?php
            if (isset($alert_err)) {
                echo '<div class="alert alert-danger">' . $alert_err . '</div>';
            }
            ?>

            <div class="row g-4 mb-4">
                <!-- Kartu Backup -->
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold py-3 text-primary">1. Unduh Cadangan Data (Backup)</div>
                        <div class="card-body d-flex flex-column justify-content-between">
                            <p class="small text-muted">
                                Lakukan backup berkala sebelum menghitung remunerasi bulanan atau melakukan perubahan besar pada jadwal shift dan master jabatan. File juga otomatis diarsipkan di server.
                            </p>
                            <div class="d-flex flex-wrap gap-2 mt-2">
                                <form method="POST">
                                    <button type="submit" name="backup_sql" class="btn btn-primary fw-bold px-3">
                                        Download Backup Database (.SQL)
                                    </button>
                                </form>
                                <?php if (class_exists('ZipArchive')): ?>
                                <form method="POST">
                                    <button type="submit" name="backup_zip" class="btn btn-outline-primary fw-semibold px-3">
                                        Full Backup SQL + Foto (.ZIP)
                                    </button>
                                </form>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Kartu Restore -->
                <div class="col-md-6">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold py-3 text-danger">2. Pulihkan Data (Restore Database)</div>
                        <div class="card-body">
                            <p class="small text-muted mb-2">
                                Unggah file cadangan <strong>.sql</strong> untuk mengembalikan seluruh data pegawai, absensi, jadwal, jabatan, dan pengaturan ke kondisi saat backup dibuat.
                            </p>
                            <form method="POST" enctype="multipart/form-data" onsubmit="return confirm('PERINGATAN: Proses restore akan menimpa data saat ini dengan isi file backup. Lanjutkan?');">
                                <div class="input-group">
                                    <input type="file" name="file_sql" accept=".sql" class="form-control" required>
                                    <button type="submit" name="restore_sql" class="btn btn-danger fw-bold">Restore Sekarang</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-4">
                <!-- Riwayat Arsip Backup di Server -->
                <div class="col-md-7">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white fw-bold py-3">Arsip File Backup di Server</div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0 small">
                                    <thead class="table-light">
                                        <tr>
                                            <th class="ps-3">Nama File Backup</th>
                                            <th>Waktu Dibuat</th>
                                            <th>Ukuran</th>
                                            <th class="pe-3 text-end">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php if (!empty($arsip_files)): ?>
                                        <?php foreach ($arsip_files as $af): ?>
                                        <tr>
                                            <td class="ps-3 fw-semibold"><?= htmlspecialchars($af['nama']); ?></td>
                                            <td><?= date('d/m/Y H:i', $af['waktu']); ?></td>
                                            <td><?= number_format($af['size'], 2); ?> KB</td>
                                            <td class="pe-3 text-end text-nowrap">
                                                <a href="backup_data.php?unduh=<?= urlencode($af['nama']); ?>" class="btn btn-outline-success btn-sm py-0 px-2">Unduh</a>
                                                <a href="backup_data.php?hapus=<?= urlencode($af['nama']); ?>" onclick="return confirm('Hapus file arsip backup ini?')" class="btn btn-outline-danger btn-sm py-0 px-2">Hapus</a>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <tr><td colspan="4" class="text-center py-4 text-muted">Belum ada arsip backup tersimpan. Klik tombol Download Backup di atas untuk membuat cadangan pertama.</td></tr>
                                    <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Rincian Tabel Database -->
                <div class="col-md-5">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white fw-bold py-3">Rincian Tabel Database</div>
                        <div class="card-body p-0">
                            <div class="table-responsive" style="max-height: 360px;">
                                <table class="table table-sm table-hover align-middle mb-0 small">
                                    <thead class="table-light">
                                        <tr>
                                            <th class="ps-3">Nama Tabel</th>
                                            <th class="text-center">Jumlah Data</th>
                                            <th class="pe-3 text-end">Ukuran</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($info_tabel as $it): ?>
                                        <tr>
                                            <td class="ps-3"><code><?= htmlspecialchars($it['nama']); ?></code></td>
                                            <td class="text-center"><?= number_format($it['rows']); ?></td>
                                            <td class="pe-3 text-end"><?= number_format($it['size'], 2); ?> KB</td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>