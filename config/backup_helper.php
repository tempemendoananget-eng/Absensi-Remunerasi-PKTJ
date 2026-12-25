<?php
/**
 * Helper Backup Database & Berkas Upload SIAP PKTJ
 * Dipakai oleh admin/backup_data.php, admin/dashboard.php, dan config/cron_backup.php
 */

if (!function_exists('buatIsiSqlBackup')) {
    function buatIsiSqlBackup($koneksi, $db_name) {
        $out  = "-- ==========================================================\n";
        $out .= "-- BACKUP DATABASE SIAP PKTJ\n";
        $out .= "-- Database : `{$db_name}`\n";
        $out .= "-- Tanggal  : " . date('Y-m-d H:i:s') . " WIB\n";
        $out .= "-- ==========================================================\n\n";
        $out .= "SET FOREIGN_KEY_CHECKS = 0;\n";
        $out .= "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n";

        $tables = [];
        $q_tbl = mysqli_query($koneksi, "SHOW TABLES");
        if ($q_tbl) {
            while ($row = mysqli_fetch_row($q_tbl)) {
                $tables[] = $row[0];
            }
        }

        foreach ($tables as $table) {
            $out .= "-- ----------------------------------------------------------\n";
            $out .= "-- Struktur tabel `{$table}`\n";
            $out .= "-- ----------------------------------------------------------\n";
            $out .= "DROP TABLE IF EXISTS `{$table}`;\n";

            $q_create = mysqli_query($koneksi, "SHOW CREATE TABLE `{$table}`");
            if ($q_create and $rc = mysqli_fetch_row($q_create)) {
                $out .= $rc[1] . ";\n\n";
            }

            $q_data = mysqli_query($koneksi, "SELECT * FROM `{$table}`");
            if ($q_data and mysqli_num_rows($q_data) > 0) {
                $out .= "-- Data untuk tabel `{$table}`\n";
                $num_fields = mysqli_num_fields($q_data);

                while ($r = mysqli_fetch_row($q_data)) {
                    $vals = [];
                    for ($i = 0; $i < $num_fields; $i++) {
                        if ($r[$i] === null) {
                            $vals[] = "NULL";
                        } else {
                            $escaped = mysqli_real_escape_string($koneksi, $r[$i]);
                            $escaped = str_replace(["\r", "\n"], ["\\r", "\\n"], $escaped);
                            $vals[] = "'" . $escaped . "'";
                        }
                    }
                    $out .= "INSERT INTO `{$table}` VALUES (" . implode(', ', $vals) . ");\n";
                }
                $out .= "\n";
            }
        }

        $out .= "SET FOREIGN_KEY_CHECKS = 1;\n";
        return $out;
    }
}

if (!function_exists('jalankanBackupOtomatis')) {
    /**
     * Membuat backup harian otomatis (SQL + ZIP folder uploads) maksimal 1x per hari
     * dan menghapus arsip otomatis lama melebihi batas $max_hari_simpan.
     */
    function jalankanBackupOtomatis($koneksi, int $max_hari_simpan = 14, bool $paksa = false): array {
        $backup_dir = __DIR__ . '/../backups';
        if (!is_dir($backup_dir)) {
            @mkdir($backup_dir, 0755, true);
        }
        if (!file_exists($backup_dir . '/.htaccess')) {
            @file_put_contents($backup_dir . '/.htaccess', "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
        }

        $tgl_hari_ini = date('Y-m-d');
        $sudah_ada = glob($backup_dir . '/AutoBackup_SIAP_PKTJ_' . $tgl_hari_ini . '_*.sql');
        if (!$paksa && !empty($sudah_ada)) {
            return ['ok' => true, 'skipped' => true, 'file_sql' => basename($sudah_ada[0])];
        }

        $db_name = 'db_absensi_remunerasi';
        $q_db = @mysqli_query($koneksi, "SELECT DATABASE() AS db");
        if ($q_db && $rdb = mysqli_fetch_assoc($q_db)) {
            if (!empty($rdb['db'])) $db_name = $rdb['db'];
        }

        $sql_file = "AutoBackup_SIAP_PKTJ_{$tgl_hari_ini}_" . date('His') . ".sql";
        $sql_content = buatIsiSqlBackup($koneksi, $db_name);
        $ok_sql = (@file_put_contents($backup_dir . '/' . $sql_file, $sql_content) !== false);

        // Backup folder uploads & assets/uploads ke ZIP mingguan (maks. 2 salinan terbaru agar hemat disk server)
        $max_zip_simpan = 2;
        $zip_file = "AutoBackup_Files_{$tgl_hari_ini}.zip";
        $zip_path = $backup_dir . '/' . $zip_file;
        $ok_zip = false;
        $existing_zips = glob($backup_dir . '/AutoBackup_Files_*.zip') ?: [];
        $zip_terbaru_ts = 0;
        foreach ($existing_zips as $ez) {
            $mt = @filemtime($ez) ?: 0;
            if ($mt > $zip_terbaru_ts) $zip_terbaru_ts = $mt;
        }
        $perlu_zip_mingguan = ($zip_terbaru_ts === 0) || ((time() - $zip_terbaru_ts) >= (7 * 86400));

        if (class_exists('ZipArchive') && ($paksa || ($perlu_zip_mingguan && !file_exists($zip_path)))) {
            $zip = new ZipArchive();
            if ($zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
                $sumber_dirs = [
                    'uploads'        => realpath(__DIR__ . '/../uploads'),
                    'assets_uploads' => realpath(__DIR__ . '/../assets/uploads')
                ];
                foreach ($sumber_dirs as $prefix => $dir_real) {
                    if ($dir_real && is_dir($dir_real)) {
                        $it = new RecursiveIteratorIterator(
                            new RecursiveDirectoryIterator($dir_real, RecursiveDirectoryIterator::SKIP_DOTS)
                        );
                        foreach ($it as $f) {
                            if ($f->isFile() && $f->getFilename() !== '.htaccess') {
                                $rel = substr($f->getPathname(), strlen($dir_real) + 1);
                                $zip->addFile($f->getPathname(), $prefix . '/' . str_replace('\\', '/', $rel));
                            }
                        }
                    }
                }
                $zip->close();
                $ok_zip = file_exists($zip_path);
            }
        }

        // Rotasi arsip otomatis lama: SQL simpan 14 hari terbaru, ZIP simpan maksimal 2 salinan terbaru
        $rotasi_map = [
            'AutoBackup_SIAP_PKTJ_*.sql' => $max_hari_simpan,
            'AutoBackup_Files_*.zip'     => $max_zip_simpan
        ];
        foreach ($rotasi_map as $pola => $batas_simpan) {
            $files = glob($backup_dir . '/' . $pola);
            if ($files && count($files) > $batas_simpan) {
                usort($files, function ($a, $b) { return filemtime($b) <=> filemtime($a); });
                foreach (array_slice($files, $batas_simpan) as $lama) {
                    @unlink($lama);
                }
            }
        }

        return ['ok' => $ok_sql, 'skipped' => false, 'file_sql' => $sql_file, 'file_zip' => $ok_zip ? $zip_file : null];
    }
}

if (!function_exists('hitungUkuranFolderStorage')) {
    function hitungUkuranFolderStorage(string $dir): array {
        $files = 0;
        $bytes = 0;
        $real = realpath($dir);
        if ($real && is_dir($real)) {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($real, RecursiveDirectoryIterator::SKIP_DOTS)
            );
            foreach ($it as $f) {
                if ($f->isFile() && $f->getFilename() !== '.htaccess') {
                    $files++;
                    $bytes += (int)$f->getSize();
                }
            }
        }
        return ['files' => $files, 'bytes' => $bytes, 'mb' => round($bytes / (1024 * 1024), 2)];
    }
}

if (!function_exists('bersihkanFotoSelfieLama')) {
    /**
     * Menghapus hanya file foto selfie harian lama di assets/uploads/absensi/ (> $umur_hari).
     * Tidak menghapus foto Wajah Master, berkas Data Dukung, maupun data rekap absensi di database.
     */
    function bersihkanFotoSelfieLama(int $umur_hari = 180): array {
        $umur_hari = max(30, $umur_hari);
        $dir = realpath(__DIR__ . '/../assets/uploads/absensi');
        $terhapus = 0;
        $bytes = 0;
        if ($dir && is_dir($dir)) {
            $batas_ts = time() - ($umur_hari * 86400);
            foreach (scandir($dir) as $fn) {
                if ($fn === '.' || $fn === '..' || $fn === '.htaccess') continue;
                $fp = $dir . DIRECTORY_SEPARATOR . $fn;
                if (!is_file($fp)) continue;
                $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png'], true)) continue;
                $mt = @filemtime($fp);
                if ($mt !== false && $mt < $batas_ts) {
                    $sz = (int)@filesize($fp);
                    if (@unlink($fp)) {
                        $terhapus++;
                        $bytes += $sz;
                    }
                }
            }
        }
        return ['terhapus' => $terhapus, 'mb_bebas' => round($bytes / (1024 * 1024), 2)];
    }
}
?>
