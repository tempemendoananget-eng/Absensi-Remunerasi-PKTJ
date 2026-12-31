<?php
// config/handler_data_dukung.php
// Otomatis menyesuaikan dengan tabel pengajuan & kolom yang sudah ada di database SIAP PKTJ

function siapkanTabelDataDukung($koneksi) {
    $kandidat_tabel = ['pengajuan_izin', 'pengajuan_cuti', 'izin', 'ketidakhadiran', 'pengajuan_ketidakhadiran'];
    $tabel_aktif = null;

    foreach ($kandidat_tabel as $tbl) {
        $cek = @mysqli_query($koneksi, "SHOW TABLES LIKE '$tbl'");
        if ($cek && mysqli_num_rows($cek) > 0) {
            $tabel_aktif = $tbl;
            break;
        }
    }

    // Jika belum ada sama sekali, buat tabel standar pengajuan_izin
    if ($tabel_aktif === null) {
        $tabel_aktif = 'pengajuan_izin';
        mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengajuan_izin` (
            `id_izin` INT AUTO_INCREMENT PRIMARY KEY,
            `id_pegawai` INT NOT NULL,
            `jenis_izin` VARCHAR(50) NOT NULL,
            `tanggal_mulai` DATE NOT NULL,
            `tanggal_selesai` DATE NOT NULL,
            `keterangan` TEXT,
            `file_dukung` VARCHAR(255) DEFAULT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'Menunggu',
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    }

    // Pastikan kolom file_dukung tersedia di tabel yang ditemukan
    $cek_col = @mysqli_query($koneksi, "SHOW COLUMNS FROM `$tabel_aktif` LIKE 'file_dukung'");
    if ($cek_col && mysqli_num_rows($cek_col) === 0) {
        mysqli_query($koneksi, "ALTER TABLE `$tabel_aktif` ADD COLUMN `file_dukung` VARCHAR(255) DEFAULT NULL");
    }

    return $tabel_aktif;
}

function prosesUploadDataDukung($file_input_name = 'file_dukung', $id_pegawai = 0, $jenis = 'pengajuan') {
    $folder_tujuan = dirname(__DIR__) . '/uploads/data_dukung/';
    if (!is_dir($folder_tujuan)) {
        @mkdir($folder_tujuan, 0755, true);
    }
    if (!file_exists($folder_tujuan . '.htaccess')) {
        @file_put_contents($folder_tujuan . '.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php|php3|php4|php5|php7|php8|phtml|phar|pl|py|jsp|asp|sh|cgi)$\">\n    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n    <IfModule !mod_authz_core.c>\n        Order allow,deny\n        Deny from all\n    </IfModule>\n</FilesMatch>\n");
    }

    if (!isset($_FILES[$file_input_name]) || $_FILES[$file_input_name]['error'] === UPLOAD_ERR_NO_FILE) {
        return ['status' => false, 'pesan' => 'Berkas data dukung wajib dilampirkan (PDF, JPG, JPEG, atau PNG).', 'file' => null];
    }

    if ($_FILES[$file_input_name]['error'] !== UPLOAD_ERR_OK) {
        return ['status' => false, 'pesan' => 'Terjadi kesalahan saat mengunggah berkas data dukung.', 'file' => null];
    }

    $ext     = strtolower(pathinfo($_FILES[$file_input_name]['name'], PATHINFO_EXTENSION));
    $allowed = ['pdf', 'jpg', 'jpeg', 'png'];
    $size    = (int) $_FILES[$file_input_name]['size'];

    if (!in_array($ext, $allowed, true)) {
        return ['status' => false, 'pesan' => 'Format berkas tidak didukung. Gunakan PDF, JPG, JPEG, atau PNG.', 'file' => null];
    }

    if ($size > 5 * 1024 * 1024) {
        return ['status' => false, 'pesan' => 'Ukuran berkas melebihi batas maksimal 5 MB.', 'file' => null];
    }

    // Validasi MIME asli file (mencegah file PHP/skrip menyamar sebagai PDF/gambar)
    $tmp_path = $_FILES[$file_input_name]['tmp_name'];
    if (function_exists('finfo_open')) {
        $finfo = @finfo_open(FILEINFO_MIME_TYPE);
        $mime  = $finfo ? @finfo_file($finfo, $tmp_path) : '';
        if ($finfo) @finfo_close($finfo);
        $mime_map = [
            'pdf'  => ['application/pdf'],
            'jpg'  => ['image/jpeg', 'image/pjpeg'],
            'jpeg' => ['image/jpeg', 'image/pjpeg'],
            'png'  => ['image/png'],
        ];
        if (!empty($mime) && isset($mime_map[$ext]) && !in_array($mime, $mime_map[$ext], true)) {
            return ['status' => false, 'pesan' => 'Isi berkas tidak sesuai dengan format ekstensi (MIME tidak valid).', 'file' => null];
        }
    }
    if ($ext === 'pdf') {
        $fh_p = @fopen($tmp_path, 'rb');
        $hdr_p = $fh_p ? (string)@fread($fh_p, 5) : '';
        if ($fh_p) @fclose($fh_p);
        if ($hdr_p !== '%PDF-') {
            return ['status' => false, 'pesan' => 'Berkas PDF tidak valid atau rusak.', 'file' => null];
        }
    } else {
        $img_chk = @getimagesize($tmp_path);
        if ($img_chk === false || !in_array((int)($img_chk[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            return ['status' => false, 'pesan' => 'Berkas gambar tidak valid atau rusak.', 'file' => null];
        }
    }

    $slug      = preg_replace('/[^a-z0-9_]/', '_', strtolower($jenis));
    $nama_baru = 'dukung_' . (int)$id_pegawai . '_' . $slug . '_' . date('YmdHis') . '.' . $ext;

    if (!move_uploaded_file($_FILES[$file_input_name]['tmp_name'], $folder_tujuan . $nama_baru)) {
        return ['status' => false, 'pesan' => 'Gagal menyimpan berkas data dukung ke folder server.', 'file' => null];
    }

    return ['status' => true, 'pesan' => 'OK', 'file' => $nama_baru];
}