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
            } ?>
            <div class="card border-0 shadow-sm mb-4 border-start border-4 border-success">
                <div class="card-body py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <div class="fw-bold text-success">Backup Otomatis Harian Aktif (Retensi 14 Hari)</div>
                        <small class="text-muted">Sistem otomatis mencadangkan database (<code>.sql</code>) dan berkas upload (<code>.zip</code>) 1x sehari saat Admin membuka Dashboard, atau melalui Cron Server: <code>0 2 * * * php <?= htmlspecialchars(realpath(__DIR__ . '/../config/cron_backup.php') ?: 'config/cron_backup.php'); ?></code></small>
                    </div>
                    <form method="POST" class="m-0">
                        <button type="submit" name="jalankan_auto_backup_sekarang" class="btn btn-outline-success btn-sm fw-semibold">Jalankan Auto-Backup Sekarang</button>
                    </form>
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