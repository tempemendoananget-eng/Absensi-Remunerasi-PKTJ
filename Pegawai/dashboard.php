<?php
session_start();
include '../config/koneksi.php';
include '../config/apel_upacara_helper.php';
include '../config/keamanan_absensi.php';
include '../config/pengajuan_helper.php';

if (empty($_SESSION['status']) or $_SESSION['status'] !== 'login' or empty($_SESSION['id_pegawai'])) {
    header("Location: ../auth/login.php");
    exit;
}

siapkanSkemaKeamananAbsen($koneksi);

date_default_timezone_set('Asia/Jakarta');
$id_pegawai   = (int)$_SESSION['id_pegawai'];
$tanggal      = date('Y-m-d');
$kemarin      = date('Y-m-d', strtotime('-1 day'));
$jam_sekarang = date('H:i:s');
$hari_ini     = date('l');

// 1. Pastikan kolom tambahan pada tabel pegawai & jam_kerja tersedia
$cek1 = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai LIKE 'foto_wajah_master'");
if ($cek1 and mysqli_num_rows($cek1) == 0) {
    mysqli_query($koneksi, "ALTER TABLE pegawai ADD COLUMN foto_wajah_master VARCHAR(255) DEFAULT NULL");
}

$cek_tk_p = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai LIKE 'tipe_kerja'");
if ($cek_tk_p and mysqli_num_rows($cek_tk_p) == 0) {
    mysqli_query($koneksi, "ALTER TABLE pegawai ADD COLUMN `tipe_kerja` VARCHAR(20) NOT NULL DEFAULT 'Reguler'");
}

$cek_lh = mysqli_query($koneksi, "SHOW COLUMNS FROM jam_kerja LIKE 'lintas_hari'");
if ($cek_lh and mysqli_num_rows($cek_lh) == 0) {
    mysqli_query($koneksi, "ALTER TABLE jam_kerja ADD COLUMN `lintas_hari` TINYINT(1) NOT NULL DEFAULT 0");
    mysqli_query($koneksi, "UPDATE jam_kerja SET lintas_hari = 1 WHERE jam_pulang_sen_kam < jam_masuk_sen_kam OR jam_pulang_jumat < jam_masuk_jumat");
}

// 2. Pastikan seluruh kolom yang dibutuhkan tabel absensi tersedia otomatis (termasuk file_dukung)
$kolom_absensi_wajib = [
    'jam_keluar'   => "TIME DEFAULT NULL",
    'status'       => "VARCHAR(30) DEFAULT 'Hadir'",
    'status_kerja' => "VARCHAR(50) DEFAULT 'WFO'",
    'status_waktu' => "VARCHAR(30) DEFAULT 'Tepat Waktu'",
    'id_lokasi'    => "INT DEFAULT NULL",
    'keterangan'   => "TEXT DEFAULT NULL",
    'lat_absen'    => "VARCHAR(50) DEFAULT NULL",
    'lng_absen'    => "VARCHAR(50) DEFAULT NULL",
    'jarak_meter'  => "INT DEFAULT 0",
    'foto_masuk'   => "VARCHAR(255) DEFAULT NULL",
    'foto_pulang'  => "VARCHAR(255) DEFAULT NULL",
    'file_dukung'  => "VARCHAR(255) DEFAULT NULL",
    'device_hash'  => "VARCHAR(64) DEFAULT NULL"
];

foreach ($kolom_absensi_wajib as $nama_kol => $tipe_kol) {
    $cek_kol = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE '$nama_kol'");
    if ($cek_kol and mysqli_num_rows($cek_kol) == 0) {
        mysqli_query($koneksi, "ALTER TABLE absensi ADD COLUMN `$nama_kol` $tipe_kol");
    }
}

$col_pulang = 'jam_keluar';
$cek_jp = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'jam_pulang'");
if ($cek_jp and mysqli_num_rows($cek_jp) > 0) {
    $col_pulang = 'jam_pulang';
}

// 3. Pastikan tabel jadwal shift tersedia
mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `jadwal_shift_pegawai` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pegawai` INT NOT NULL,
    `tanggal` DATE NOT NULL,
    `id_jam` INT DEFAULT NULL,
    `is_libur` TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY `unik_pegawai_tanggal` (`id_pegawai`, `tanggal`)
)");

// 4. Deteksi nama kolom tabel lokasi_absen
$kolom_lok_db = [];
$q_cl = mysqli_query($koneksi, "SHOW COLUMNS FROM lokasi_absen");
if ($q_cl) {
    while ($c = mysqli_fetch_assoc($q_cl)) {
        $kolom_lok_db[] = $c['Field'];
    }
}
$lok_col_id   = in_array('id_lokasi', $kolom_lok_db) ? 'id_lokasi' : (in_array('id', $kolom_lok_db) ? 'id' : ($kolom_lok_db[0] ?? 'id_lokasi'));
$lok_col_nama = in_array('nama_lokasi', $kolom_lok_db) ? 'nama_lokasi' : (in_array('nama', $kolom_lok_db) ? 'nama' : 'nama_lokasi');
$lok_col_lat  = in_array('latitude', $kolom_lok_db) ? 'latitude' : (in_array('lat', $kolom_lok_db) ? 'lat' : (in_array('lintang', $kolom_lok_db) ? 'lintang' : 'latitude'));
$lok_col_lng  = in_array('longitude', $kolom_lok_db) ? 'longitude' : (in_array('lng', $kolom_lok_db) ? 'lng' : (in_array('long', $kolom_lok_db) ? 'long' : (in_array('bujur', $kolom_lok_db) ? 'bujur' : 'longitude')));
$lok_col_rad  = in_array('radius', $kolom_lok_db) ? 'radius' : (in_array('radius_meter', $kolom_lok_db) ? 'radius_meter' : (in_array('jarak', $kolom_lok_db) ? 'jarak' : 'radius'));

function simpanFotoWajah($b64, $sub, $prefix, $id, $fileKey = 'foto_wajah_file') {
    $dir = "../assets/uploads/" . $sub . "/";
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $nama = $prefix . "_" . $id . "_" . date('Ymd_His') . "_" . rand(100, 999) . ".jpg";

    // Prioritas 1: File JPEG biner via multipart/form-data (aman dari blokir ModSecurity cPanel)
    if (!empty($_FILES[$fileKey]['tmp_name']) && ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $tmp = $_FILES[$fileKey]['tmp_name'];
        if (@getimagesize($tmp) !== false && @move_uploaded_file($tmp, $dir . $nama)) {
            @chmod($dir . $nama, 0644);
            return $nama;
        }
    }

    // Prioritas 2: Fallback base64 (baik dengan atau tanpa prefix data:image/...)
    if (empty($b64) || $b64 === 'FILE_UPLOADED') return '';
    if (strpos($b64, ',') !== false) {
        $p = explode(',', $b64, 2);
        $raw_b64 = $p[1] ?? '';
    } else {
        $raw_b64 = $b64;
    }
    $img = base64_decode($raw_b64, true);
    if (!$img || strlen($img) > 5 * 1024 * 1024) return '';
    if (function_exists('getimagesizefromstring')) {
        $inf_b64 = @getimagesizefromstring($img);
        if ($inf_b64 === false || !in_array((int)($inf_b64[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return '';
        }
    }
    if (@file_put_contents($dir . $nama, $img)) {
        @chmod($dir . $nama, 0644);
        return $nama;
    }
    return '';
}

// Helper simpanBerkasDataDukung() dan getAturanJamKerjaHariIni() dimuat dari config/pengajuan_helper.php

$pegawai = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan WHERE p.id_pegawai='$id_pegawai'"));
$aturan_hari_ini = getAturanJamKerjaHariIni($koneksi, $id_pegawai, $tanggal);
$aturan_kemarin  = getAturanJamKerjaHariIni($koneksi, $id_pegawai, $kemarin);

if (isset($_POST['simpan_wajah_awal'])) {
    $sudah_wajah_post  = (!empty($pegawai['foto_wajah_master']) and file_exists("../assets/uploads/wajah_master/" . $pegawai['foto_wajah_master']));
    $status_wajah_post = $pegawai['status_verif_wajah'] ?? ($sudah_wajah_post ? 'Disetujui' : 'Belum');
    if ($sudah_wajah_post and $status_wajah_post === 'Disetujui') {
        $error = "Data wajah Anda sudah diverifikasi Admin dan terkunci. Hubungi Admin jika perlu memperbarui foto wajah.";
    } else {
        $b64 = $_POST['foto_wajah_master'] ?? '';
        $ada_file_w = !empty($_FILES['foto_wajah_file']['tmp_name']);
        if (empty($b64) && !$ada_file_w) {
            $error = "Kamera belum menangkap foto wajah Anda.";
        } else {
            $file_m = simpanFotoWajah($b64, 'wajah_master', 'master', $id_pegawai);
            if ($file_m != '') {
                if (!empty($pegawai['foto_wajah_master']) and file_exists("../assets/uploads/wajah_master/" . $pegawai['foto_wajah_master'])) {
                    unlink("../assets/uploads/wajah_master/" . $pegawai['foto_wajah_master']);
                }
                mysqli_query($koneksi, "UPDATE pegawai SET foto_wajah_master='$file_m', status_verif_wajah='Menunggu', catatan_verif_akun=NULL WHERE id_pegawai='$id_pegawai'");
                header("Location: dashboard.php?reg_wajah_ok=1");
                exit;
            }
            $error = "Gagal menyimpan foto ke folder server.";
        }
    }
}

// Cek absensi hari ini & absensi shift lintas hari kemarin yang belum pulang
$absen_hari_ini = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal'"));
$absen_lintas_kemarin = null;
if ((!$absen_hari_ini || empty($absen_hari_ini['jam_masuk'])) and $jam_sekarang < '12:00:00' and (int)$aturan_kemarin['lintas_hari'] === 1) {
    $qa_kmrn = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$kemarin' LIMIT 1");
    if ($qa_kmrn and $rk = mysqli_fetch_assoc($qa_kmrn)) {
        $jp_kmrn = $rk[$col_pulang] ?? null;
        $st_kmrn = strtoupper(trim($rk['status_kerja'] ?? ($rk['status'] ?? '')));
        if (empty($jp_kmrn) and !empty($rk['jam_masuk']) and in_array($st_kmrn, ['WFO', 'HADIR', 'WFH', 'WFA', 'DINAS LUAR', 'DINAS DALAM'], true)) {
            $absen_lintas_kemarin = $rk;
        }
    }
}

if (isset($_POST['ubah_password'])) {
    $lama = $_POST['password_lama'] ?? '';
    $baru = $_POST['password_baru'] ?? '';
    $konf = $_POST['konfirmasi_password'] ?? '';
    $db   = $pegawai['password'] ?? '';
    $nip_self = trim($pegawai['nip'] ?? '');
    $ok   = password_verify($lama, $db) or ($lama === $db);
    if (!$ok) {
        $error = "Password lama salah!";
    } elseif (strlen($baru) < 8) {
        $error = "Password baru minimal 8 karakter!";
    } elseif (!preg_match('/[A-Za-z]/', $baru) || !preg_match('/[0-9]/', $baru)) {
        $error = "Password baru wajib merupakan kombinasi huruf dan angka!";
    } elseif ($nip_self !== '' && strcasecmp(trim($baru), $nip_self) === 0) {
        $error = "Password baru tidak boleh sama dengan NIP Anda!";
    } elseif ($baru !== $konf) {
        $error = "Konfirmasi password tidak cocok!";
    } else {
        $simpan = mysqli_real_escape_string($koneksi, password_hash($baru, PASSWORD_DEFAULT));
        mysqli_query($koneksi, "UPDATE pegawai SET password='$simpan' WHERE id_pegawai='$id_pegawai'");
        header("Location: dashboard.php?pass_ok=1");
        exit;
    }
}

$kolom_id_jk = '';
$q_jk = mysqli_query($koneksi, "SHOW COLUMNS FROM jam_kerja");
if ($q_jk and mysqli_num_rows($q_jk) > 0) $kolom_id_jk = mysqli_fetch_assoc($q_jk)['Field'];

function hitungJarak($lat1, $lon1, $lat2, $lon2) {
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($dLon / 2)) * sin(deg2rad($dLon / 2));
    return round(6371000 * (2 * atan2(sqrt($a), sqrt(1 - $a))));
}

if (isset($_POST['absen_masuk'])) {
    if (($pegawai['status_verif_wajah'] ?? 'Belum') !== 'Disetujui') {
        $error = "Registrasi wajah Anda masih menunggu verifikasi &amp; persetujuan Admin sebelum dapat melakukan absensi.";
    } else {
    $id_jk   = (int) ($_POST['id_jam_kerja'] ?? 0);
    $status  = mysqli_real_escape_string($koneksi, $_POST['status_kerja']);
    $id_lok  = (int) ($_POST['id_lokasi'] ?? 0);
    $ket_raw = trim($_POST['keterangan'] ?? '');
    $lat     = (float) ($_POST['lat_user'] ?? 0);
    $lng     = (float) ($_POST['lng_user'] ?? 0);
    $b64     = $_POST['foto_wajah'] ?? '';
    $jarak   = 0;
    $valid   = true;
    $f_dukung = '';

    // Rentang tanggal untuk Dinas/Izin/Sakit/Cuti, atau daftar tanggal acak untuk WFH/WFA
    $tgl_mulai_pengajuan   = $_POST['tanggal_mulai'] ?? $tanggal;
    $tgl_selesai_pengajuan = $_POST['tanggal_selesai'] ?? $tgl_mulai_pengajuan;
    $daftar_tgl_acak       = [];
    if ($status === 'WFO') {
        $tgl_mulai_pengajuan   = $tanggal;
        $tgl_selesai_pengajuan = $tanggal;
    } elseif (in_array($status, ['WFH', 'WFA'], true)) {
        $raw_acak = explode(',', (string)($_POST['tanggal_acak_list'] ?? ''));
        foreach ($raw_acak as $ta) {
            $ta = trim($ta);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ta)) {
                $daftar_tgl_acak[$ta] = $ta;
            }
        }
        ksort($daftar_tgl_acak);
        $daftar_tgl_acak = array_values($daftar_tgl_acak);
        if (empty($daftar_tgl_acak)) {
            $valid = false;
            $error = "Pilih minimal 1 tanggal untuk pengajuan $status.";
        }
    } else {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_mulai_pengajuan)) $tgl_mulai_pengajuan = $tanggal;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_selesai_pengajuan)) $tgl_selesai_pengajuan = $tgl_mulai_pengajuan;
        if (strtotime($tgl_selesai_pengajuan) < strtotime($tgl_mulai_pengajuan)) {
            $valid = false;
            $error = "Tanggal selesai tidak boleh lebih awal dari tanggal mulai pengajuan.";
        }
    }

    // Status yang wajib melampirkan berkas data dukung
    $status_wajib_dukung = ['Cuti', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'WFH', 'WFA', 'Sakit'];

    if ($valid and $status === 'WFO' and $aturan_hari_ini['status_hari'] == 'Libur') {
        $valid = false;
        $error = "Hari ini tercatat sebagai <b>{$aturan_hari_ini['nama_jadwal']}</b>. Hubungi Admin jika ada perubahan jadwal shift.";
    }

    // Scan muka hanya wajib saat WFO
    if ($valid and $status === 'WFO' and empty($b64)) {
        $valid = false;
        $error = "Scan muka belum terbaca! Nyalakan kamera dan posisikan wajah di dalam bingkai.";
    }

    // Validasi Anti-Titip Absen WFO (1 Perangkat = 1 Pegawai per Hari)
    $dev_raw_h      = trim($_POST['device_token_harian'] ?? ($_COOKIE['siap_dev_token'] ?? ''));
    $dev_hash_h     = hash('sha256', ($dev_raw_h !== '' ? $dev_raw_h : ($_SERVER['REMOTE_ADDR'] ?? '0')) . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $set_keamanan_pgw = getPengaturanKeamananAbsen($koneksi);
    $maks_akun_dev    = (int)($set_keamanan_pgw['maks_akun_per_perangkat'] ?? 2);
    $dev_hash_h_esc   = mysqli_real_escape_string($koneksi, $dev_hash_h);
    if ($valid and $status === 'WFO' and $maks_akun_dev > 0) {
        $q_cek_dev_h = @mysqli_query($koneksi, "SELECT COUNT(DISTINCT a.id_pegawai) AS jml_lain,
                                                       GROUP_CONCAT(DISTINCT p.nama SEPARATOR ', ') AS daftar_nama
                                                FROM absensi a
                                                INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
                                                WHERE a.tanggal='$tanggal' AND a.device_hash='$dev_hash_h_esc'
                                                  AND a.id_pegawai != '$id_pegawai' AND a.status_kerja='WFO'");
        if ($q_cek_dev_h && $r_dev_h = mysqli_fetch_assoc($q_cek_dev_h)) {
            if ((int)$r_dev_h['jml_lain'] >= $maks_akun_dev) {
                $valid = false;
                $error = "Perangkat ini sudah mencapai batas maksimal ({$maks_akun_dev} akun/hari) karena telah dipakai oleh <b>" . htmlspecialchars($r_dev_h['daftar_nama'] ?? '-') . "</b> hari ini.";
            }
        }
    }

    if ($valid and in_array($status, $status_wajib_dukung, true)) {
        $res_dukung = simpanBerkasDataDukung($_FILES['file_dukung'] ?? null, $id_pegawai, $status);
        if (!$res_dukung['ok']) {
            $valid = false;
            $error = $res_dukung['msg'];
        } else {
            $f_dukung = mysqli_real_escape_string($koneksi, $res_dukung['file']);
        }
    }

    $ip_user_absen    = getClientIPAbsen();
    $ua_user_absen    = substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255);
    $akurasi_gps_post = (isset($_POST['akurasi_gps']) && $_POST['akurasi_gps'] !== '') ? (float)$_POST['akurasi_gps'] : null;
    $is_ip_kantor_now = cekIpSesuaiKantor($ip_user_absen, $set_keamanan_pgw['daftar_ip_kantor']);

    if ($valid and $status == 'WFO') {
        $ql = mysqli_query($koneksi, "SELECT * FROM lokasi_absen WHERE `$lok_col_id`='$id_lok'");
        if ($ql and mysqli_num_rows($ql) > 0) {
            $lok = mysqli_fetch_assoc($ql);
            $lk  = (float) ($lok[$lok_col_lat] ?? 0);
            $lg  = (float) ($lok[$lok_col_lng] ?? 0);
            $rad = (int) ($lok[$lok_col_rad] ?? 100);
            if ($valid and $lk != 0 and $lg != 0) {
                if ($lat == 0 or $lng == 0) {
                    $valid = false;
                    $error = "Koordinat GPS belum terbaca! Pastikan izin lokasi (GPS) aktif di browser/HP Anda, lalu klik tombol <b>Refresh GPS</b>.";
                } else {
                    $jarak = hitungJarak($lat, $lng, $lk, $lg);
                    if ($jarak > $rad) {
                        $valid = false;
                        $error = "Absen ditolak! Jarak Anda <b>{$jarak} m</b> dari titik kampus (Maksimal radius: <b>{$rad} m</b>).";
                    }
                }
            }
        } else {
            $valid = false;
            $error = "Titik lokasi kampus tidak valid! Silakan pilih lokasi kampus terlebih dahulu.";
        }
    }

    if ($valid) {
        $anomali_eval = ['flag' => 0, 'catatan' => ''];
        if (in_array($status, ['WFO', 'WFH', 'WFA']) and $set_keamanan_pgw['deteksi_anomali_gps'] === 1) {
            $anomali_eval = evaluasiAnomaliGpsDanPerangkat(
                $koneksi,
                $id_pegawai,
                $tanggal,
                $lat,
                $lng,
                $akurasi_gps_post,
                $ip_user_absen,
                $ua_user_absen,
                $is_ip_kantor_now
            );
        }
        $ip_esc_abs  = mysqli_real_escape_string($koneksi, $ip_user_absen);
        $ua_esc_abs  = mysqli_real_escape_string($koneksi, $ua_user_absen);
        $akr_sql_abs = ($akurasi_gps_post !== null) ? "'" . number_format($akurasi_gps_post, 2, '.', '') . "'" : "NULL";
        $flg_anom    = (int)$anomali_eval['flag'];
        $cat_anom    = mysqli_real_escape_string($koneksi, $anomali_eval['catatan']);

        $f_masuk = ($status === 'WFO') ? simpanFotoWajah($b64, 'absensi', 'masuk', $id_pegawai) : '';
        $st_wkt  = 'Tepat Waktu';

        if ($status === 'WFO') {
            if ($aturan_hari_ini['tipe_kerja'] == 'Shift' and $aturan_hari_ini['id_jam'] > 0) {
                $jma = $aturan_hari_ini['jam_masuk'];
                $tol = (int) $aturan_hari_ini['toleransi'];
            } else {
                $jma = $aturan_hari_ini['jam_masuk'] ?? '08:00:00';
                $tol = (int) ($aturan_hari_ini['toleransi'] ?? 0);
                $qj  = ($id_jk > 0 and $kolom_id_jk != '') ? mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE `$kolom_id_jk`='$id_jk'") : null;
                if ($qj and mysqli_num_rows($qj) > 0) {
                    $dj  = mysqli_fetch_assoc($qj);
                    $jma = ($hari_ini == 'Friday' and !empty($dj['jam_masuk_jumat'])) ? $dj['jam_masuk_jumat'] : ($dj['jam_masuk_sen_kam'] ?? ($dj['jam_masuk_senin_kamis'] ?? ($dj['jam_masuk'] ?? $jma)));
                    $tol = (int) ($dj['toleransi_telat'] ?? ($dj['toleransi'] ?? $tol));
                }
            }

            if ($jma and $jam_sekarang > date('H:i:s', strtotime($jma . " +{$tol} minutes"))) {
                $st_wkt = 'Terlambat';
            }
        }

        $st_fin = in_array($status, ['WFO', 'WFH', 'WFA']) ? 'Hadir' : $status;

        $ket_final = $ket_raw;
        if (in_array($status, ['WFH', 'WFA'], true) && count($daftar_tgl_acak) > 1) {
            $lbl_acak = implode(', ', array_map(fn($t) => date('d/m', strtotime($t)), $daftar_tgl_acak));
            $ket_final = ($ket_final !== '') ? "$ket_final (Tgl: $lbl_acak)" : "Tgl: $lbl_acak";
        } elseif (!in_array($status, ['WFO', 'WFH', 'WFA'], true) and $tgl_mulai_pengajuan !== $tgl_selesai_pengajuan) {
            $info_tgl = "Pengajuan " . date('d/m/Y', strtotime($tgl_mulai_pengajuan)) . " s.d. " . date('d/m/Y', strtotime($tgl_selesai_pengajuan));
            $ket_final = ($ket_final !== '') ? "$ket_final ($info_tgl)" : $info_tgl;
        }
        $ket = mysqli_real_escape_string($koneksi, $ket_final);

        // Deteksi kolom tabel absensi yang tersedia
        $q_cols_abs = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
        $kolom_meta = [];
        if ($q_cols_abs) {
            while ($ca = mysqli_fetch_assoc($q_cols_abs)) {
                $kolom_meta[$ca['Field']] = $ca;
            }
        }

        // Daftar hari libur nasional dalam rentang tanggal pengajuan
        $libur_rentang = [];
        $q_hl_r = @mysqli_query($koneksi, "SELECT tanggal FROM hari_libur WHERE tanggal BETWEEN '$tgl_mulai_pengajuan' AND '$tgl_selesai_pengajuan'");
        if ($q_hl_r) {
            while ($rhl = mysqli_fetch_assoc($q_hl_r)) {
                $libur_rentang[$rhl['tanggal']] = true;
            }
        }

        // Susun daftar tanggal yang diproses (WFH/WFA pakai tanggal acak terpilih; lainnya pakai rentang)
        $daftar_tgl_proses = [];
        if (in_array($status, ['WFH', 'WFA'], true)) {
            $daftar_tgl_proses = $daftar_tgl_acak;
        } else {
            $curr_ts = strtotime($tgl_mulai_pengajuan);
            $end_ts  = strtotime($tgl_selesai_pengajuan);
            while ($curr_ts <= $end_ts) {
                $tgl_iter = date('Y-m-d', $curr_ts);
                $aturan_iter = getAturanJamKerjaHariIni($koneksi, $id_pegawai, $tgl_iter);
                $lewati_hari = false;
                if ($status !== 'WFO' and $tgl_mulai_pengajuan !== $tgl_selesai_pengajuan) {
                    if ($aturan_iter['status_hari'] === 'Libur' or isset($libur_rentang[$tgl_iter])) {
                        $lewati_hari = true;
                    }
                }
                if (!$lewati_hari) {
                    $daftar_tgl_proses[] = $tgl_iter;
                }
                $curr_ts = strtotime('+1 day', $curr_ts);
            }
        }

        $jml_hari_tercatat = 0;
        foreach ($daftar_tgl_proses as $tgl_iter) {
            $aturan_iter = getAturanJamKerjaHariIni($koneksi, $id_pegawai, $tgl_iter);
            if (true) {
                $is_wfh_wfa_sub = in_array($status, ['WFH', 'WFA'], true);
                $jm_simpan = ($status === 'WFO')
                    ? "'$jam_sekarang'"
                    : ($is_wfh_wfa_sub ? "NULL" : (!empty($aturan_iter['jam_masuk']) ? "'" . $aturan_iter['jam_masuk'] . "'" : "'07:30:00'"));
                $jp_simpan = ($status === 'WFO' || $is_wfh_wfa_sub)
                    ? "NULL"
                    : (!empty($aturan_iter['jam_pulang']) ? "'" . $aturan_iter['jam_pulang'] . "'" : "'16:00:00'");

                $cek_sudah_ada = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl_iter' LIMIT 1");
                if ($cek_sudah_ada and mysqli_num_rows($cek_sudah_ada) > 0) {
                    $upd_parts = [
                        "status='$st_fin'",
                        "status_kerja='$status'",
                        "status_waktu='Tepat Waktu'",
                        "keterangan='$ket'"
                    ];
                    if ($status !== 'WFO') {
                        $upd_parts[] = "jam_masuk=$jm_simpan";
                        $upd_parts[] = "`$col_pulang`=$jp_simpan";
                    }
                    if ($f_dukung !== '' and isset($kolom_meta['file_dukung'])) {
                        $upd_parts[] = "file_dukung='$f_dukung'";
                    }
                    if ($lat != 0 and $lng != 0) {
                        if (isset($kolom_meta['lat_absen'])) $upd_parts[] = "lat_absen='$lat'";
                        if (isset($kolom_meta['lng_absen'])) $upd_parts[] = "lng_absen='$lng'";
                    }
                    if (isset($kolom_meta['ip_absen'])) {
                        $upd_parts[] = "ip_absen='$ip_esc_abs'";
                    }
                    mysqli_query($koneksi, "UPDATE absensi SET " . implode(', ', $upd_parts) . " WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl_iter'");
                } else {
                    $data_insert = [
                        'id_pegawai'   => "'$id_pegawai'",
                        'tanggal'      => "'$tgl_iter'",
                        'jam_masuk'    => $jm_simpan,
                        $col_pulang    => $jp_simpan,
                        'status'       => "'$st_fin'",
                        'status_kerja' => "'$status'",
                        'status_waktu' => "'$st_wkt'",
                        'id_lokasi'    => ($status == 'WFO' and $id_lok > 0) ? "'$id_lok'" : "NULL",
                        'keterangan'   => "'$ket'",
                        'lat_absen'    => "'$lat'",
                        'lng_absen'    => "'$lng'",
                        'jarak_meter'  => "'$jarak'",
                        'foto_masuk'      => ($f_masuk != '') ? "'$f_masuk'" : "NULL",
                        'file_dukung'     => ($f_dukung != '') ? "'$f_dukung'" : "NULL",
                        'ip_absen'        => "'$ip_esc_abs'",
                        'user_agent'      => "'$ua_esc_abs'",
                        'akurasi_gps'     => $akr_sql_abs,
                        'flag_anomali'    => "'$flg_anom'",
                        'catatan_anomali' => ($cat_anom !== '') ? "'$cat_anom'" : "NULL",
                        'device_hash'     => ($status === 'WFO') ? "'$dev_hash_h_esc'" : "NULL"
                    ];

                    foreach ($kolom_meta as $field => $ca) {
                        if ($field == 'id_jam' or $field == 'id_jam_kerja') {
                            $val_jk = ($id_jk > 0) ? $id_jk : (int)$aturan_iter['id_jam'];
                            $data_insert[$field] = ($val_jk > 0) ? "'$val_jk'" : "NULL";
                        } elseif (!isset($data_insert[$field]) and $ca['Null'] == 'NO' and $ca['Default'] === null and strpos($ca['Extra'], 'auto_increment') === false) {
                            $tipe = strtolower($ca['Type']);
                            if (strpos($tipe, 'int') !== false or strpos($tipe, 'decimal') !== false or strpos($tipe, 'float') !== false) {
                                $data_insert[$field] = "'0'";
                            } elseif (strpos($tipe, 'date') !== false) {
                                $data_insert[$field] = "'$tgl_iter'";
                            } elseif (strpos($tipe, 'time') !== false) {
                                $data_insert[$field] = "'$jam_sekarang'";
                            } else {
                                $data_insert[$field] = "'-'";
                            }
                        }
                    }

                    $cols_final = [];
                    $vals_final = [];
                    foreach ($data_insert as $k => $v) {
                        if (isset($kolom_meta[$k])) {
                            $cols_final[] = "`$k`";
                            $vals_final[] = $v;
                        }
                    }
                    mysqli_query($koneksi, "INSERT INTO absensi (" . implode(', ', $cols_final) . ") VALUES (" . implode(', ', $vals_final) . ")");
                }
                $jml_hari_tercatat++;
            }
        }

        if ($status === 'WFO') {
            header("Location: dashboard.php?sukses=1");
        } elseif (in_array($status, ['WFH', 'WFA'], true)) {
            $lbl_tgl_ok = implode(', ', array_map(fn($t) => date('d/m/Y', strtotime($t)), $daftar_tgl_acak));
            $info_sukses = urlencode("Pengajuan izin <b>$status</b> untuk <b>$jml_hari_tercatat tanggal</b> ($lbl_tgl_ok) berhasil dikirim. Setelah disetujui Admin, silakan lakukan <b>Absen Masuk &amp; Pulang</b> seperti biasa dengan GPS aktif!");
            header("Location: dashboard.php?sukses_rentang=" . $info_sukses);
        } else {
            $info_sukses = urlencode("Pengajuan <b>$status</b> berhasil dicatat otomatis untuk <b>$jml_hari_tercatat hari kerja</b> (" . date('d/m/Y', strtotime($tgl_mulai_pengajuan)) . " s.d. " . date('d/m/Y', strtotime($tgl_selesai_pengajuan)) . ") dan langsung masuk ke Rekap Absensi!");
            header("Location: dashboard.php?sukses_rentang=" . $info_sukses);
        }
        exit;
    }
    }
}

if (isset($_POST['simpan_laporan_wfa'])) {
    $link_wfa = trim($_POST['link_laporan_wfa'] ?? '');
    $aksi_lap = (($_POST['aksi_laporan'] ?? 'draft') === 'kirim') ? 'Terkirim' : 'Draft';
    $q_ab_l   = mysqli_query($koneksi, "SELECT id_absensi, status_kerja, status_laporan_wfa FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal' LIMIT 1");
    $r_ab_l   = ($q_ab_l && mysqli_num_rows($q_ab_l) > 0) ? mysqli_fetch_assoc($q_ab_l) : null;
    $st_lap_ok = strtoupper(trim($r_ab_l['status_kerja'] ?? ''));
    if (!$r_ab_l || !in_array($st_lap_ok, ['WFH', 'WFA'], true)) {
        $error = "Input link laporan harian Google Drive hanya tersedia untuk status kehadiran WFH/WFA hari ini.";
    } elseif (($r_ab_l['status_laporan_wfa'] ?? 'Draft') === 'Terkirim') {
        $error = "Laporan harian sudah dikirim (terkunci) dan tidak dapat diubah lagi tanpa izin dari Admin.";
    } elseif ($link_wfa === '' || !filter_var($link_wfa, FILTER_VALIDATE_URL)) {
        $error = "Masukkan tautan (URL) Google Drive yang valid (diawali https://).";
    } else {
        $host_wfa = strtolower(parse_url($link_wfa, PHP_URL_HOST) ?? '');
        if (!in_array($host_wfa, ['drive.google.com', 'docs.google.com'], true)) {
            $error = "Tautan laporan harus berasal dari Google Drive / Google Docs (drive.google.com atau docs.google.com).";
        } else {
            $link_wfa_esc = mysqli_real_escape_string($koneksi, $link_wfa);
            mysqli_query($koneksi, "UPDATE absensi SET link_laporan_wfa='$link_wfa_esc', status_laporan_wfa='$aksi_lap' WHERE id_absensi='" . (int)$r_ab_l['id_absensi'] . "'");
            $msg_lap = ($aksi_lap === 'Terkirim')
                ? "Laporan harian (Google Drive) berhasil dikirim & dikunci."
                : "Draft laporan harian (Google Drive) berhasil disimpan.";
            header("Location: dashboard.php?sukses=1&pesan=" . urlencode($msg_lap));
            exit;
        }
    }
}

if (isset($_POST['absen_masuk_wfh_wfa'])) {
    if (($pegawai['status_verif_wajah'] ?? 'Belum') !== 'Disetujui') {
        $error = "Registrasi wajah Anda masih menunggu verifikasi Admin.";
    } else {
        $q_ab_wfh = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal' LIMIT 1");
        $r_ab_wfh = ($q_ab_wfh && mysqli_num_rows($q_ab_wfh) > 0) ? mysqli_fetch_assoc($q_ab_wfh) : null;
        $st_wfh_db = strtoupper(trim($r_ab_wfh['status_kerja'] ?? ($r_ab_wfh['status'] ?? '')));
        $sv_wfh_raw = trim((string)($r_ab_wfh['status_verif'] ?? ''));
        $sv_wfh_ok  = ($sv_wfh_raw === 'Disetujui' || ($sv_wfh_raw === '' && empty($r_ab_wfh['file_dukung'])));
        if (!$r_ab_wfh || !in_array($st_wfh_db, ['WFH', 'WFA'], true)) {
            $error = "Data izin WFH/WFA untuk hari ini tidak ditemukan.";
        } elseif (!$sv_wfh_ok) {
            $error = ($sv_wfh_raw === 'Ditolak') ? "Pengajuan WFH/WFA Anda ditolak oleh Admin." : "Pengajuan WFH/WFA Anda belum disetujui oleh Admin.";
        } elseif (!empty($r_ab_wfh['jam_masuk'])) {
            $error = "Anda sudah mencatat absen masuk WFH/WFA hari ini.";
        } else {
            $lat_w = (float)($_POST['lat_user'] ?? 0);
            $lng_w = (float)($_POST['lng_user'] ?? 0);
            $b64_w = $_POST['foto_wajah'] ?? '';
            $ada_file_w = !empty($_FILES['foto_wajah_file']['tmp_name']);
            $akr_w = (isset($_POST['akurasi_gps']) && $_POST['akurasi_gps'] !== '') ? (int)$_POST['akurasi_gps'] : null;

            $dev_raw_w      = trim($_POST['device_token_harian'] ?? ($_COOKIE['siap_dev_token'] ?? ''));
            $dev_hash_w     = hash('sha256', ($dev_raw_w !== '' ? $dev_raw_w : getClientIPAbsen()) . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $dev_hash_w_esc = mysqli_real_escape_string($koneksi, $dev_hash_w);

            $set_keam_w     = getPengaturanKeamananAbsen($koneksi);
            $maks_dev_w     = (int)($set_keam_w['maks_akun_per_perangkat'] ?? 2);
            $dev_blocked_w  = false;
            $dev_names_w    = '';
            if ($maks_dev_w > 0) {
                $q_cek_dev_w = @mysqli_query($koneksi, "SELECT COUNT(DISTINCT a.id_pegawai) AS jml_lain,
                                                               GROUP_CONCAT(DISTINCT p.nama SEPARATOR ', ') AS daftar_nama
                                                        FROM absensi a
                                                        INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
                                                        WHERE a.tanggal='$tanggal' AND a.device_hash='$dev_hash_w_esc'
                                                          AND a.id_pegawai != '$id_pegawai'");
                if ($q_cek_dev_w && $r_dw = mysqli_fetch_assoc($q_cek_dev_w)) {
                    if ((int)$r_dw['jml_lain'] >= $maks_dev_w) {
                        $dev_blocked_w = true;
                        $dev_names_w   = $r_dw['daftar_nama'] ?? '-';
                    }
                }
            }
            if ($dev_blocked_w) {
                $error = "Perangkat ini sudah mencapai batas maksimal ({$maks_dev_w} akun/hari) karena telah dipakai oleh <b>" . htmlspecialchars($dev_names_w) . "</b> hari ini.";
            } elseif (empty($b64_w) && !$ada_file_w) {
                $error = "Scan muka belum terbaca! Nyalakan kamera dan posisikan wajah di dalam bingkai.";
            } else {
                $f_masuk_w = simpanFotoWajah($b64_w, 'absensi', 'masuk', $id_pegawai);
                $st_wkt_w  = 'Tepat Waktu';
                $jma_w     = $aturan_hari_ini['jam_masuk'] ?? '';
                $tol_w     = (int)($aturan_hari_ini['toleransi'] ?? 0);
                // Jika pegawai Reguler (bukan Shift terjadwal), gunakan jam kerja kategori WFA bila tersedia (selaras 6 menu rekap)
                if (($aturan_hari_ini['tipe_kerja'] ?? 'Reguler') !== 'Shift') {
                    $q_jkw_in = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='WFA' ORDER BY id_jam ASC LIMIT 1");
                    if ($q_jkw_in && mysqli_num_rows($q_jkw_in) > 0) {
                        $r_jkw_in = mysqli_fetch_assoc($q_jkw_in);
                        $jma_w_sk = $r_jkw_in['jam_masuk_senin_kamis'] ?? ($r_jkw_in['jam_masuk_sen_kam'] ?? ($r_jkw_in['jam_masuk'] ?? $jma_w));
                        $jma_w    = ($hari_ini === 'Friday' && !empty($r_jkw_in['jam_masuk_jumat'])) ? $r_jkw_in['jam_masuk_jumat'] : $jma_w_sk;
                        $tol_w    = (int)($r_jkw_in['toleransi_telat'] ?? ($r_jkw_in['toleransi'] ?? $tol_w));
                    }
                }
                if (!empty($jma_w)) {
                    if ($jam_sekarang > date('H:i:s', strtotime($jma_w . " +{$tol_w} minutes"))) {
                        $st_wkt_w = 'Terlambat';
                    }
                }
                $ip_esc_w  = mysqli_real_escape_string($koneksi, getClientIPAbsen());
                $ua_esc_w  = mysqli_real_escape_string($koneksi, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 250));
                $akr_sql_w = ($akr_w !== null) ? "'$akr_w'" : "NULL";
                $fm_sql_w  = ($f_masuk_w !== '') ? ", foto_masuk='$f_masuk_w'" : "";

                mysqli_query($koneksi, "UPDATE absensi SET
                                        status='Hadir',
                                        status_kerja='$st_wfh_db',
                                        status_verif='Disetujui',
                                        jam_masuk='$jam_sekarang',
                                        status_waktu='$st_wkt_w',
                                        id_lokasi=NULL,
                                        lat_absen='$lat_w',
                                        lng_absen='$lng_w',
                                        jarak_meter='0',
                                        ip_absen='$ip_esc_w',
                                        user_agent='$ua_esc_w',
                                        akurasi_gps=$akr_sql_w,
                                        device_hash='$dev_hash_w_esc'
                                        $fm_sql_w
                                        WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal'");
                header("Location: dashboard.php?sukses=1");
                exit;
            }
        }
    }
}

if (isset($_POST['absen_pulang'])) {
    $b64_p = $_POST['foto_wajah_pulang'] ?? '';
    $ada_file_p = !empty($_FILES['foto_wajah_file']['tmp_name']);
    $tgl_target_pulang = mysqli_real_escape_string($koneksi, $_POST['tanggal_target_pulang'] ?? $tanggal);

    $q_ab_plg = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl_target_pulang' LIMIT 1");
    $r_ab_plg = ($q_ab_plg && mysqli_num_rows($q_ab_plg) > 0) ? mysqli_fetch_assoc($q_ab_plg) : null;

    if (empty($b64_p) && !$ada_file_p) {
        $error = "Scan muka pulang belum terbaca!";
    } elseif (!$r_ab_plg) {
        $error = "Data absensi masuk untuk tanggal tersebut tidak ditemukan.";
    } else {
        $valid_plg = true;
        $st_plg = strtoupper(trim($r_ab_plg['status_kerja'] ?? 'WFO'));
        if ($st_plg === 'WFO') {
            $lat_p = (float)($_POST['lat_user'] ?? 0);
            $lng_p = (float)($_POST['lng_user'] ?? 0);
            $id_lok_p = (int)($_POST['id_lokasi_pulang'] ?? ($r_ab_plg['id_lokasi'] ?? 0));
            $set_keam_p = getPengaturanKeamananAbsen($koneksi);
            $ip_plg_now = getClientIPAbsen();

            $ql_p = ($id_lok_p > 0)
                ? mysqli_query($koneksi, "SELECT * FROM lokasi_absen WHERE `$lok_col_id`='$id_lok_p' LIMIT 1")
                : mysqli_query($koneksi, "SELECT * FROM lokasi_absen ORDER BY `$lok_col_id` ASC LIMIT 1");

            if ($ql_p && mysqli_num_rows($ql_p) > 0) {
                $lok_p = mysqli_fetch_assoc($ql_p);
                $lk_p  = (float)($lok_p[$lok_col_lat] ?? 0);
                $lg_p  = (float)($lok_p[$lok_col_lng] ?? 0);
                $rad_p = (int)($lok_p[$lok_col_rad] ?? 100);
                if ($valid_plg && $lk_p != 0 && $lg_p != 0) {
                    if ($lat_p == 0 || $lng_p == 0) {
                        $valid_plg = false;
                        $error = "Koordinat GPS belum terbaca! Aktifkan izin lokasi (GPS) lalu klik <b>Refresh GPS</b> sebelum absen pulang.";
                    } else {
                        $jarak_p = hitungJarak($lat_p, $lng_p, $lk_p, $lg_p);
                        if ($jarak_p > $rad_p) {
                            $valid_plg = false;
                            $error = "Absen pulang ditolak! Jarak Anda <b>{$jarak_p} m</b> dari titik kampus (Maksimal radius: <b>{$rad_p} m</b>).";
                        }
                    }
                }
            } else {
                $valid_plg = false;
                $error = "Titik lokasi kampus tidak ditemukan. Silakan hubungi Admin.";
            }
        }

        if ($valid_plg) {
            $f_pulang = simpanFotoWajah($b64_p, 'absensi', 'pulang', $id_pegawai);
            $fp_sql = ($f_pulang != '') ? ", foto_pulang='$f_pulang'" : "";
            mysqli_query($koneksi, "UPDATE absensi SET `$col_pulang`='$jam_sekarang' $fp_sql WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl_target_pulang'");
            header("Location: dashboard.php?pulang=1");
            exit;
        }
    }
}

$sudah_daftar_wajah = (!empty($pegawai['foto_wajah_master']) and file_exists("../assets/uploads/wajah_master/" . $pegawai['foto_wajah_master']));
$status_verif_wajah = $pegawai['status_verif_wajah'] ?? ($sudah_daftar_wajah ? 'Disetujui' : 'Belum');
$wajah_terkunci     = ($sudah_daftar_wajah and $status_verif_wajah === 'Disetujui');
$mode_atur_ulang    = (isset($_GET['atur_wajah']) and $_GET['atur_wajah'] == '1' and !$wajah_terkunci);
$daftar_jam_kerja   = mysqli_query($koneksi, "SELECT * FROM jam_kerja ORDER BY kategori DESC, id_jam ASC");

$list_lokasi_arr = [];
$q_lok_all = mysqli_query($koneksi, "SELECT * FROM lokasi_absen ORDER BY `$lok_col_id` ASC");
if ($q_lok_all) {
    while ($rl = mysqli_fetch_assoc($q_lok_all)) {
        $list_lokasi_arr[] = [
            'id'     => (int)($rl[$lok_col_id] ?? 0),
            'nama'   => $rl[$lok_col_nama] ?? 'Kampus',
            'lat'    => (float)($rl[$lok_col_lat] ?? 0),
            'lng'    => (float)($rl[$lok_col_lng] ?? 0),
            'radius' => (int)($rl[$lok_col_rad] ?? 100)
        ];
    }
}

// Ambil 10 riwayat absensi terakhir untuk dipantau pegawai di dashboard
$col_jk_abs = '';
$q_ca = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
while ($ca = mysqli_fetch_assoc($q_ca)) {
    if (in_array($ca['Field'], ['id_jam', 'id_jam_kerja'])) {
        $col_jk_abs = $ca['Field'];
        break;
    }
}
$join_jk = ($col_jk_abs !== '') ? "LEFT JOIN jam_kerja jk ON a.`$col_jk_abs` = jk.id_jam" : "";
$sel_jk  = ($col_jk_abs !== '') ? ", jk.nama_jadwal, jk.lintas_hari" : ", '' AS nama_jadwal, 0 AS lintas_hari";
$q_riwayat_recent = mysqli_query($koneksi, "SELECT a.* $sel_jk 
                                            FROM absensi a 
                                            $join_jk 
                                            WHERE a.id_pegawai='$id_pegawai' 
                                            ORDER BY a.tanggal DESC LIMIT 10");

// Hitung Rekap Kehadiran, Keterlambatan & Pengurang P2 Bulan Berjalan
$bln_ini_ym   = date('Y-m');
$thn_ini_num  = (int) date('Y');
$bln_ini_num  = (int) date('m');
$jml_hari_bln = cal_days_in_month(CAL_GREGORIAN, $bln_ini_num, $thn_ini_num);

$jm_std_d = '07:30:00'; $jp_std_d = '16:00:00';
$jm_jum_d = '07:30:00'; $jp_jum_d = '16:30:00';
$kat_dash_std = 'Normal';
$q_rm_dash = @mysqli_query($koneksi, "SELECT mode_ramadhan FROM pengaturan WHERE id=1 LIMIT 1");
if ($q_rm_dash and $rm_d_row = mysqli_fetch_assoc($q_rm_dash)) {
    if ((int)($rm_d_row['mode_ramadhan'] ?? 0) === 1) $kat_dash_std = 'Ramadhan';
}
$q_jks_d = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_dash_std' ORDER BY id_jam ASC LIMIT 1");
if (!$q_jks_d or mysqli_num_rows($q_jks_d) == 0) {
    $q_jks_d = mysqli_query($koneksi, "SELECT * FROM jam_kerja LIMIT 1");
}
if ($q_jks_d and mysqli_num_rows($q_jks_d) > 0) {
    $jks_d = mysqli_fetch_assoc($q_jks_d);
    $jm_std_d = $jks_d['jam_masuk_senin_kamis'] ?? ($jks_d['jam_masuk_sen_kam'] ?? ($jks_d['jam_masuk'] ?? '07:30:00'));
    $jp_std_d = $jks_d['jam_pulang_senin_kamis'] ?? ($jks_d['jam_pulang_sen_kam'] ?? ($jks_d['jam_pulang'] ?? '16:00:00'));
    $jm_jum_d = !empty($jks_d['jam_masuk_jumat']) ? $jks_d['jam_masuk_jumat'] : $jm_std_d;
    $jp_jum_d = !empty($jks_d['jam_pulang_jumat']) ? $jks_d['jam_pulang_jumat'] : $jp_std_d;
    $tol_std_d = (int)($jks_d['toleransi_telat'] ?? ($jks_d['toleransi'] ?? 0)) * 60;
} else {
    $tol_std_d = 0;
}

$jk_wfa_dash = null;
$q_wfa_dash = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='WFA' ORDER BY id_jam ASC LIMIT 1");
if ($q_wfa_dash && mysqli_num_rows($q_wfa_dash) > 0) {
    $jk_wfa_dash = mysqli_fetch_assoc($q_wfa_dash);
}

include_once '../config/jadwal_shift_helper.php';
$peta_sh_dash      = muatPetaJadwalShift($koneksi, "tanggal LIKE '$bln_ini_ym%'", (int)$id_pegawai);
$shift_by_tgl_dash = $peta_sh_dash['kerja'][(int)$id_pegawai] ?? [];

$is_tubel_dash = ((int)($pegawai['is_tugas_belajar'] ?? 0) === 1);

$map_hl_dash = [];
$q_hl_dash = @mysqli_query($koneksi, "SELECT tanggal FROM hari_libur WHERE tanggal LIKE '$bln_ini_ym%'");
if ($q_hl_dash) {
    while ($rhl_d = mysqli_fetch_assoc($q_hl_dash)) {
        $map_hl_dash[$rhl_d['tanggal']] = true;
    }
}

$hari_std_d = 0;
for ($ds = 1; $ds <= $jml_hari_bln; $ds++) {
    $tgl_ds = sprintf('%04d-%02d-%02d', $thn_ini_num, $bln_ini_num, $ds);
    if ($tgl_ds > $tanggal) break;
    if ((int)date('N', strtotime($tgl_ds)) <= 5 and !isset($map_hl_dash[$tgl_ds])) $hari_std_d++;
}
$detik_per_hari_d = ($kat_dash_std === 'Ramadhan') ? 23400 : 27000;
$detik_std_d = $hari_std_d * $detik_per_hari_d;

$d_hadir = 0; $d_telat = 0; $d_hari_pc = 0; $d_isc = 0; $d_detik_telat_m = 0; $d_detik_pc_m = 0; $d_detik_telat = 0;
$tgl_valid_dash = [];
$q_bln_ini = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal LIKE '$bln_ini_ym%' AND tanggal <= '$tanggal' AND NOT (COALESCE(status_kerja, status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND status_verif IN ('Menunggu','Ditolak'))");
if ($q_bln_ini) {
    while ($ab = mysqli_fetch_assoc($q_bln_ini)) {
        $st_ab = strtolower(!empty($ab['status_kerja']) ? $ab['status_kerja'] : ($ab['status'] ?? ''));
        $sudah_in_d = !empty($ab['jam_masuk']);
        if (in_array($st_ab, ['wfo', 'hadir', 'dinas luar', 'dinas dalam']) || (in_array($st_ab, ['wfh', 'wfa']) && $sudah_in_d)) {
            $d_hadir++;
            $tgl_valid_dash[$ab['tanggal']] = true;
        } elseif (in_array($st_ab, ['izin', 'sakit', 'cuti'])) {
            $d_isc++;
            $tgl_valid_dash[$ab['tanggal']] = true;
        }
        if ($st_ab === 'wfo' || $st_ab === 'hadir' || (in_array($st_ab, ['wfh', 'wfa']) && $sudah_in_d)) {
            $h_ab = date('N', strtotime($ab['tanggal']));
            $sh_d = $shift_by_tgl_dash[$ab['tanggal']] ?? null;
            $sh_d_jm_sk = $sh_d ? ($sh_d['jam_masuk_senin_kamis'] ?? ($sh_d['jam_masuk_sen_kam'] ?? ($sh_d['jam_masuk'] ?? ''))) : '';
            $sh_d_jp_sk = $sh_d ? ($sh_d['jam_pulang_senin_kamis'] ?? ($sh_d['jam_pulang_sen_kam'] ?? ($sh_d['jam_pulang'] ?? ''))) : '';
            $is_lh_d = false;
            if ($sh_d && (int)($sh_d['is_libur'] ?? 0) === 0 && !empty($sh_d_jm_sk)) {
                $jmt = ($h_ab == 5 && !empty($sh_d['jam_masuk_jumat'])) ? $sh_d['jam_masuk_jumat'] : $sh_d_jm_sk;
                $jpt = ($h_ab == 5 && !empty($sh_d['jam_pulang_jumat'])) ? $sh_d['jam_pulang_jumat'] : ($sh_d_jp_sk ?: $jp_std_d);
                $tol_d_sec = (int)($sh_d['toleransi_telat'] ?? ($sh_d['toleransi'] ?? 0)) * 60;
                $is_lh_d = ((int)($sh_d['lintas_hari'] ?? 0) === 1 || strtotime($jpt) < strtotime($jmt));
            } elseif (in_array($st_ab, ['wfh', 'wfa']) && $jk_wfa_dash !== null) {
                $wfa_jms = $jk_wfa_dash['jam_masuk_senin_kamis'] ?? ($jk_wfa_dash['jam_masuk_sen_kam'] ?? ($jk_wfa_dash['jam_masuk'] ?? $jm_std_d));
                $wfa_jps = $jk_wfa_dash['jam_pulang_senin_kamis'] ?? ($jk_wfa_dash['jam_pulang_sen_kam'] ?? ($jk_wfa_dash['jam_pulang'] ?? $jp_std_d));
                $jmt = ($h_ab == 5 && !empty($jk_wfa_dash['jam_masuk_jumat'])) ? $jk_wfa_dash['jam_masuk_jumat'] : $wfa_jms;
                $jpt = ($h_ab == 5 && !empty($jk_wfa_dash['jam_pulang_jumat'])) ? $jk_wfa_dash['jam_pulang_jumat'] : $wfa_jps;
                $tol_d_sec = (int)($jk_wfa_dash['toleransi_telat'] ?? ($jk_wfa_dash['toleransi'] ?? 0)) * 60;
            } else {
                $jmt = ($h_ab == 5) ? $jm_jum_d : $jm_std_d;
                $jpt = ($h_ab == 5) ? $jp_jum_d : $jp_std_d;
                $tol_d_sec = $tol_std_d;
            }

            $batas_m_d = strtotime($jmt) + $tol_d_sec;
            if (!empty($ab['jam_masuk']) and strtotime($ab['jam_masuk']) > $batas_m_d) {
                $dt_tm = (strtotime($ab['jam_masuk']) - $batas_m_d);
                $d_detik_telat_m += $dt_tm;
                $d_detik_telat += $dt_tm;
                $d_telat++;
            }
            $jp_ab_d = !empty($ab[$col_pulang]) ? $ab[$col_pulang] : ($ab['jam_keluar'] ?? '');
            if (!empty($jp_ab_d) && !$is_lh_d && strtotime($jp_ab_d) < strtotime($jpt)) {
                $dt_pm = (strtotime($jpt) - strtotime($jp_ab_d));
                $d_detik_pc_m += $dt_pm;
                $d_detik_telat += $dt_pm;
                $d_hari_pc++;
            }
        }
    }
}
$res_hk_dash  = hitungHariWajibDanTkPegawai((int)$thn_ini_num, (int)$bln_ini_num, $tanggal, $pegawai['tipe_kerja'] ?? 'Reguler', (int)$id_pegawai, $map_hl_dash, $peta_sh_dash['libur'], $peta_sh_dash['kerja'], $tgl_valid_dash);
$hari_std_d   = $res_hk_dash['hari_wajib'];
$detik_std_d  = $hari_std_d * $detik_per_hari_d;
$d_tk         = $is_tubel_dash ? 0 : $res_hk_dash['tk'];
$d_tot_kurang = $is_tubel_dash ? 0 : ($d_detik_telat + ($d_tk * $detik_per_hari_d));
$d_detik_hadir = max(0, $detik_std_d - $d_tot_kurang);
$d_persen_hadir = ($detik_std_d > 0) ? ($d_detik_hadir / $detik_std_d) * 100 : 100;
include_once '../config/tarif_potongan.php';
$tarif_p2_dash = getTarifPotonganP2($koneksi);
$d_jam_telat = ($is_tubel_dash || $d_detik_telat < 3600) ? 0 : (int)floor($d_detik_telat / 3600);
$d_persen_p2 = $is_tubel_dash ? 0.00 : (($d_jam_telat * $tarif_p2_dash['telat_jam']) + ($d_tk * $tarif_p2_dash['tk_hari']));

function fmtDurasiDash($detik) {
    $detik = max(0, (int) round($detik));
    return sprintf("%d:%02d:%02d", floor($detik / 3600), floor(($detik % 3600) / 60), $detik % 60);
}

// Hitung & Ambil Rekap Kehadiran Apel & Upacara Bulan Berjalan untuk Pegawai
$list_rekap_au_dash = [];
$d_absen_apel       = 0;
$d_absen_upacara    = 0;
$set_au_dash        = getPengaturanApelUpacara($koneksi);
$metode_global_dash = $set_au_dash['metode_absen'];

$cek_tbl_jadwal_au = @mysqli_query($koneksi, "SHOW TABLES LIKE 'jadwal_apel_upacara'");
if ($cek_tbl_jadwal_au and mysqli_num_rows($cek_tbl_jadwal_au) > 0) {
    $q_jad_au = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$bln_ini_ym' ORDER BY tanggal ASC");
    if ($q_jad_au) {
        while ($j = mysqli_fetch_assoc($q_jad_au)) {
            $id_j  = (int)$j['id_jadwal'];
            $tgl_j = $j['tanggal'];
            $jns_j = $j['jenis'] ?? 'Apel';
            $bts_j = !empty($j['batas_jam_finger']) ? $j['batas_jam_finger'] : '08:15:00';

            $ov_row_dash = null;
            $cek_tbl_log_au = @mysqli_query($koneksi, "SHOW TABLES LIKE 'log_apel_upacara_pegawai'");
            if ($cek_tbl_log_au and mysqli_num_rows($cek_tbl_log_au) > 0) {
                $q_ov = mysqli_query($koneksi, "SELECT * FROM log_apel_upacara_pegawai WHERE id_jadwal='$id_j' AND id_pegawai='$id_pegawai' LIMIT 1");
                if ($q_ov and mysqli_num_rows($q_ov) > 0) {
                    $ov_row_dash = mysqli_fetch_assoc($q_ov);
                }
            }

            // Cek catatan absensi & jadwal Libur Shift pada tanggal jadwal
            $q_ab_au = mysqli_query($koneksi, "SELECT status_kerja, status, jam_masuk, status_verif FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl_j' LIMIT 1");
            $ab_au   = ($q_ab_au and mysqli_num_rows($q_ab_au) > 0) ? mysqli_fetch_assoc($q_ab_au) : null;
            $is_lsh_d    = isset($peta_sh_dash['libur'][(int)$id_pegawai][$tgl_j]);
            $jm_sh_au_d  = ambilJamMasukShiftTanggal($peta_sh_dash['kerja'], (int)$id_pegawai, $tgl_j);
            $jam_finger_au = !empty($ab_au['jam_masuk']) ? substr($ab_au['jam_masuk'], 0, 5) : '-';
            $eval_dash     = evaluasiKehadiranApelUpacara($j, $ov_row_dash, $ab_au, $metode_global_dash, $is_tubel_dash, $tanggal, $is_lsh_d, $jm_sh_au_d);
            $status_au_txt = $eval_dash['status_label'];
            $is_tidak_hadir = $eval_dash['is_potong'];

            if ($is_tidak_hadir) {
                if ($jns_j === 'Upacara') $d_absen_upacara++;
                else $d_absen_apel++;
            }

            $list_rekap_au_dash[] = [
                'tanggal'       => $tgl_j,
                'jenis'         => $jns_j,
                'keterangan'    => $j['keterangan'] ?? '-',
                'batas_jam'     => substr($bts_j, 0, 5),
                'jam_finger'    => $jam_finger_au,
                'status'        => $status_au_txt,
                'tidak_hadir'   => $is_tidak_hadir
            ];
        }
    }
}

// Cek apakah admin mengizinkan tampilan Pengurang P2 di Portal Pegawai & ambil bobot default status
$izin_tampil_p2   = false;
$bobot_def_pns_d  = 100.0;
$bobot_def_cpns_d = 80.0;
$bobot_def_pppk_d = 20.0;
$bobot_def_blu_d  = 100.0;
$q_p2v = @mysqli_query($koneksi, "SELECT * FROM pengaturan WHERE id=1 LIMIT 1");
if ($q_p2v and $rp2v = mysqli_fetch_assoc($q_p2v)) {
    $izin_tampil_p2   = ((int)($rp2v['tampil_p2_pegawai'] ?? 0) === 1);
    $bobot_def_pns_d  = isset($rp2v['bobot_default_pns'])  ? (float)$rp2v['bobot_default_pns']  : 100.0;
    $bobot_def_cpns_d = isset($rp2v['bobot_default_cpns']) ? (float)$rp2v['bobot_default_cpns'] : 80.0;
    $bobot_def_pppk_d = isset($rp2v['bobot_default_pppk']) ? (float)$rp2v['bobot_default_pppk'] : 20.0;
    $bobot_def_blu_d  = isset($rp2v['bobot_default_blu'])  ? (float)$rp2v['bobot_default_blu']  : 100.0;
}

// Selaraskan total Pengurang P2 & Capaian P2 Berjalan di Beranda dengan Daftar Presensi & Admin Remunerasi
$d_capaian_p2 = 100.00;
if (!$is_tubel_dash) {
    $arsip_dash_found = false;
    $q_ars_d = @mysqli_query($koneksi, "SELECT pot_terlambat, pot_disiplin_cuti, pot_apel_upacara, persen_capaian_p2 FROM arsip_remunerasi WHERE periode='$bln_ini_ym' AND id_pegawai='$id_pegawai' LIMIT 1");
    if ($q_ars_d && mysqli_num_rows($q_ars_d) > 0) {
        $r_ars_d = mysqli_fetch_assoc($q_ars_d);
        $d_persen_p2  = round((float)$r_ars_d['pot_terlambat'] + (float)$r_ars_d['pot_disiplin_cuti'] + (float)$r_ars_d['pot_apel_upacara'], 2);
        $d_capaian_p2 = (float)$r_ars_d['persen_capaian_p2'];
        $arsip_dash_found = true;
    }
    if (!$arsip_dash_found) {
        $d_pot_apel_au  = round(($d_absen_apel * $tarif_p2_dash['apel']) + ($d_absen_upacara * $tarif_p2_dash['upacara']), 2);
        $d_pot_disiplin = 0.00;
        $d_nk_saved     = 0.00;
        $d_bobot_saved  = null;
        $q_prp_dash = @mysqli_query($koneksi, "SELECT nilai_kinerja, pot_disiplin_cuti, bobot_pedoman_periode FROM penilaian_remunerasi_pegawai WHERE periode='$bln_ini_ym' AND id_pegawai='$id_pegawai' LIMIT 1");
        if ($q_prp_dash && $r_prp_d = mysqli_fetch_assoc($q_prp_dash)) {
            $d_pot_disiplin = (float)($r_prp_d['pot_disiplin_cuti'] ?? 0);
            $d_nk_saved     = (float)($r_prp_d['nilai_kinerja'] ?? 0);
            $d_bobot_saved  = $r_prp_d['bobot_pedoman_periode'];
        }
        $d_persen_p2 = round($d_persen_p2 + $d_pot_disiplin + $d_pot_apel_au, 2);

        $st_kep_d = strtoupper(trim($pegawai['status_kepegawaian'] ?? 'PNS'));
        $bobot_def_d = ($st_kep_d === 'CPNS') ? $bobot_def_cpns_d : (($st_kep_d === 'PPPK') ? $bobot_def_pppk_d : ((in_array($st_kep_d, ['BLU', 'NON-ASN', 'KONTRAK'])) ? $bobot_def_blu_d : $bobot_def_pns_d));
        $d_bobot_p2  = ($d_bobot_saved !== null) ? (float)$d_bobot_saved : $bobot_def_d;
        $d_basis_nk  = ($d_nk_saved > 0) ? $d_nk_saved : 100.00;
        $d_skor_p2   = max(0, $d_basis_nk - $d_persen_p2);
        $d_capaian_p2 = round(($d_skor_p2 * $d_bobot_p2) / 100, 2);
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Portal Pegawai - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        .hero-clock-card {
            background: linear-gradient(135deg, #0f4c81 0%, #1d6fa5 100%);
            color: #ffffff;
            border-radius: 1.1rem;
            box-shadow: 0 10px 25px rgba(15, 76, 129, 0.22);
        }
        .hero-clock-time {
            font-size: clamp(2.1rem, 6vw, 3rem);
            letter-spacing: 1px;
            font-variant-numeric: tabular-nums;
        }
        .scanner-wrapper { position: relative; width: 100%; max-width: 340px; margin: 0 auto; border-radius: 16px; overflow: hidden; background: #0f172a; aspect-ratio: 4 / 3; box-shadow: 0 6px 18px rgba(15, 23, 42, 0.16); }
        .scanner-wrapper video, .scanner-wrapper img.hasil-scan { width: 100%; height: 100%; object-fit: cover; transform: scaleX(-1); }
        .face-guide { position: absolute; top: 50%; left: 50%; width: 155px; height: 198px; transform: translate(-50%, -50%); border: 3px dashed rgba(255,255,255,0.75); border-radius: 50%; pointer-events: none; }
        .face-guide.detected { border: 3px solid #22c55e; box-shadow: 0 0 0 9999px rgba(0,0,0,0.35), 0 0 18px rgba(34,197,94,0.8); }
        .scan-line { position: absolute; left: 15%; width: 70%; height: 2px; background: #38bdf8; animation: scanning 2.2s infinite ease-in-out; pointer-events: none; }
        @keyframes scanning { 0% { top: 18%; opacity: 0.2; } 50% { top: 82%; opacity: 1; } 100% { top: 18%; opacity: 0.2; } }
    </style>
</head>
<body>
<?php include 'navbar_pegawai.php'; ?>

<?php
include_once __DIR__ . '/../config/pengumuman_helper.php';
$peng_beranda_all = ambilPengumumanUntukPegawai($koneksi, $pegawai ?: ['id_pegawai' => $id_pegawai], true, 10);
$peng_beranda = array_slice(array_values(array_filter($peng_beranda_all, fn($pb) => (int)($pb['sudah_dibaca'] ?? 0) === 0)), 0, 3);
?>

<div class="container pb-5">
    <?php
    $notif_belum_baca = array_values(array_filter($pgw_notif_items ?? [], fn($ni) => (int)($ni['is_read'] ?? 0) === 0));
    if (!empty($notif_belum_baca)):
        $notif_beranda_tampil = array_slice($notif_belum_baca, 0, 5);
        $has_success_notif = false;
        $has_danger_notif  = false;
        foreach ($notif_beranda_tampil as $nb) {
            if (($nb['tipe'] ?? '') === 'success') $has_success_notif = true;
            if (($nb['tipe'] ?? '') === 'danger')  $has_danger_notif  = true;
        }
        $border_nb = $has_danger_notif ? 'border-danger' : ($has_success_notif ? 'border-success' : 'border-warning');
        $title_cls = $has_danger_notif ? 'text-danger' : ($has_success_notif ? 'text-success' : 'text-warning-emphasis');
    ?>
    <div id="kartuNotifVerifBeranda" class="card border-0 shadow-sm mb-3 rounded-4 border-start border-4 <?= $border_nb; ?>">
        <div class="card-body py-3 px-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                <span class="fw-bold <?= $title_cls; ?>" style="font-size: 14px;">
                    <i class="bi bi-patch-check-fill me-1"></i>Pemberitahuan Status &amp; Verifikasi Admin
                    <span class="badge bg-danger rounded-pill ms-1"><?= count($notif_belum_baca); ?> Baru</span>
                </span>
                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2 fw-semibold" style="font-size: 11px;" onclick="tandaiSemuaNotifDibaca()">
                    <i class="bi bi-check2-all me-1"></i>Tandai Semua Dibaca
                </button>
            </div>
            <?php foreach ($notif_beranda_tampil as $nb):
                $nb_id   = (int)$nb['id_notif'];
                $nb_tipe = $nb['tipe'] ?? 'info';
                $nb_bg   = ($nb_tipe === 'success') ? 'bg-success-subtle text-success-emphasis'
                         : (($nb_tipe === 'danger') ? 'bg-danger-subtle text-danger-emphasis'
                         : (($nb_tipe === 'warning') ? 'bg-warning-subtle text-warning-emphasis' : 'bg-info-subtle text-info-emphasis'));
                $nb_ico  = ($nb_tipe === 'success') ? 'bi-check-circle-fill text-success'
                         : (($nb_tipe === 'danger') ? 'bi-x-circle-fill text-danger'
                         : (($nb_tipe === 'warning') ? 'bi-exclamation-triangle-fill text-warning' : 'bi-info-circle-fill text-primary'));
            ?>
            <div id="itemNotifBeranda<?= $nb_id; ?>" class="py-2 px-2 mt-1 rounded-3 border d-flex flex-wrap justify-content-between align-items-center gap-2 <?= $nb_bg; ?>" style="border-color: rgba(15,23,42,0.08) !important;">
                <div class="d-flex align-items-start gap-2 flex-grow-1" style="min-width: 200px;">
                    <i class="bi <?= $nb_ico; ?> fs-5 mt-1 flex-shrink-0"></i>
                    <div>
                        <div class="fw-bold small text-dark"><?= htmlspecialchars($nb['judul']); ?></div>
                        <div class="small" style="line-height: 1.4; font-size: 12.5px;"><?= htmlspecialchars($nb['pesan']); ?></div>
                        <div class="text-muted mt-1" style="font-size: 10.5px;"><i class="bi bi-clock me-1"></i><?= date('d/m/Y H:i', strtotime($nb['created_at'])); ?></div>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                    <?php if (!empty($nb['link_tujuan']) && $nb['link_tujuan'] !== 'dashboard.php'): ?>
                        <a href="<?= htmlspecialchars($nb['link_tujuan']); ?>" onclick="tandaiSatuNotif(<?= $nb_id; ?>)" class="btn btn-primary btn-sm py-0 px-2 fw-semibold" style="font-size:11px;">Lihat</a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-light btn-sm py-0 px-2 border fw-semibold" style="font-size:11px;" onclick="tutupItemNotifBeranda(<?= $nb_id; ?>)">Mengerti</button>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php if (!empty($peng_beranda)): ?>
    <div class="card border-0 shadow-sm mb-3 rounded-4 border-start border-4 border-primary">
        <div class="card-body py-3 px-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="fw-bold text-primary" style="font-size: 14px;"><i class="bi bi-megaphone-fill me-1"></i>Pengumuman &amp; Informasi Terbaru</span>
                <a href="pengumuman.php" class="small text-decoration-none fw-semibold">Lihat Semua &rarr;</a>
            </div>
            <?php foreach ($peng_beranda as $pb):
                $p_cls = ($pb['prioritas'] === 'danger') ? 'bg-danger' : (($pb['prioritas'] === 'warning') ? 'bg-warning text-dark' : 'bg-info text-dark');
                $p_lbl = ($pb['prioritas'] === 'danger') ? 'Mendesak' : (($pb['prioritas'] === 'warning') ? 'Penting' : 'Info');
                $is_baru = ((int)($pb['sudah_dibaca'] ?? 0) === 0);
            ?>
            <div class="py-2 border-top d-flex flex-wrap justify-content-between align-items-start gap-2">
                <div class="flex-grow-1" style="min-width: 200px;">
                    <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                        <span class="badge <?= $p_cls; ?>" style="font-size:10px;"><?= $p_lbl; ?></span>
                        <?php if ($is_baru): ?><span class="badge bg-success" style="font-size:10px;">Baru</span><?php endif; ?>
                        <?php if ((int)$pb['is_pinned'] === 1): ?><i class="bi bi-pin-angle-fill text-warning" title="Disematkan"></i><?php endif; ?>
                        <strong class="text-dark small"><?= htmlspecialchars($pb['judul']); ?></strong>
                    </div>
                    <div class="text-muted small" style="line-height: 1.45;">
                        <?php $isi_bersih_pb = trim(strip_tags($pb['isi'])); ?>
                        <?= htmlspecialchars(function_exists('mb_strimwidth') ? mb_strimwidth($isi_bersih_pb, 0, 160, '...') : (strlen($isi_bersih_pb) > 160 ? substr($isi_bersih_pb, 0, 157) . '...' : $isi_bersih_pb)); ?>
                    </div>
                </div>
                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                    <?php if (!empty($pb['file_lampiran'])): ?>
                        <a href="../uploads/pengumuman/<?= rawurlencode($pb['file_lampiran']); ?>" target="_blank" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:11px;" title="Unduh Lampiran">📎</a>
                    <?php endif; ?>
                    <?php if (!empty($pb['link_lampiran'])): ?>
                        <a href="<?= htmlspecialchars($pb['link_lampiran']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success btn-sm py-0 px-2" style="font-size:11px;">Link</a>
                    <?php endif; ?>
                    <a href="pengumuman.php?id=<?= (int)$pb['id_pengumuman']; ?>" class="btn btn-primary btn-sm py-0 px-2 fw-semibold" style="font-size:11px;">Baca</a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <!-- Banner Ringkas Pasang SIAP PKTJ di Layar Utama HP (PWA) -->
    <div id="bannerPasangPwa" class="d-none card border-0 shadow-sm mb-3 rounded-4" style="background: linear-gradient(135deg, #0f4c81 0%, #1d6fa5 100%); color: #fff;">
        <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <img src="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_pgw_v ?? 1; ?>" alt="SIAP PKTJ" style="width: 34px; height: 34px; border-radius: 9px; background:#fff; padding:2px; object-fit:contain;">
                <div class="lh-sm">
                    <div class="fw-bold small">Pasang SIAP PKTJ di Layar Utama HP</div>
                    <div class="opacity-75" style="font-size: 11px;">Buka 1 ketuk seperti aplikasi &amp; hindari kendala GPS dari WhatsApp</div>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <button type="button" onclick="pasangAplikasiSiap()" class="btn btn-light btn-sm fw-bold text-primary px-3 py-1 rounded-pill" style="font-size: 11.5px;">
                    <i class="bi bi-download me-1"></i>Pasang
                </button>
                <button type="button" onclick="tutupBannerPwa()" class="btn-close btn-close-white btn-sm" aria-label="Tutup"></button>
            </div>
        </div>
    </div>

    <!-- Kartu Status Presensi Hari Ini (Ringkas & Jelas di Atas Beranda) -->
    <?php
    $st_hari_kerja_raw = strtoupper(trim($absen_hari_ini['status_kerja'] ?? ($absen_hari_ini['status'] ?? '')));
    $sv_hari_ini_raw   = trim($absen_hari_ini['status_verif'] ?? 'Disetujui');
    $jm_hari_ini_val   = !empty($absen_hari_ini['jam_masuk']) ? substr($absen_hari_ini['jam_masuk'], 0, 5) : '';
    $jp_hari_ini_val   = !empty($absen_hari_ini[$col_pulang]) ? substr($absen_hari_ini[$col_pulang], 0, 5) : '';
    $is_libur_today    = (($aturan_hari_ini['status_hari'] ?? 'Kerja') === 'Libur');

    if ($absen_hari_ini && in_array($st_hari_kerja_raw, ['CUTI', 'DINAS LUAR', 'DINAS DALAM', 'IZIN', 'SAKIT'], true)) {
        $st_card_border = ($sv_hari_ini_raw === 'Menunggu') ? 'border-warning' : 'border-info';
        $st_card_ico    = ($sv_hari_ini_raw === 'Menunggu') ? 'bi-hourglass-split text-warning' : 'bi-briefcase-fill text-info';
        $st_card_title  = 'Status Hari Ini: ' . htmlspecialchars($absen_hari_ini['status_kerja'] ?? $absen_hari_ini['status']);
        $st_card_sub    = ($sv_hari_ini_raw === 'Menunggu') ? 'Menunggu verifikasi Admin' : 'Sudah disetujui Admin — tidak perlu presensi harian ulang';
        $st_card_badge  = ($sv_hari_ini_raw === 'Menunggu') ? '<span class="badge bg-warning text-dark">Menunggu ACC</span>' : '<span class="badge bg-info text-dark">Disetujui ✓</span>';
    } elseif ($absen_hari_ini && in_array($st_hari_kerja_raw, ['WFH', 'WFA'], true) && $sv_hari_ini_raw === 'Menunggu') {
        $st_card_border = 'border-warning';
        $st_card_ico    = 'bi-hourglass-split text-warning';
        $st_card_title  = 'Pengajuan ' . htmlspecialchars($st_hari_kerja_raw) . ' Hari Ini Menunggu ACC';
        $st_card_sub    = 'Presensi masuk & pulang ' . htmlspecialchars($st_hari_kerja_raw) . ' aktif setelah disetujui Admin';
        $st_card_badge  = '<span class="badge bg-warning text-dark">Menunggu ACC</span>';
    } elseif ($jm_hari_ini_val !== '' && $jp_hari_ini_val !== '') {
        $st_card_border = 'border-success';
        $st_card_ico    = 'bi-check-circle-fill text-success';
        $st_card_title  = 'Presensi Hari Ini Lengkap ✓';
        $st_card_sub    = "Masuk: <b>{$jm_hari_ini_val}</b> &bull; Pulang: <b>{$jp_hari_ini_val}</b> &bull; Mode: <b>" . htmlspecialchars($absen_hari_ini['status_kerja'] ?? 'WFO') . "</b>";
        $st_card_badge  = '<span class="badge bg-success">Selesai</span>';
    } elseif ($jm_hari_ini_val !== '') {
        $st_card_border = 'border-primary';
        $st_card_ico    = 'bi-clock-fill text-primary';
        $st_card_title  = 'Sudah Presensi Masuk (' . $jm_hari_ini_val . ')';
        $st_card_sub    = 'Mode: <b>' . htmlspecialchars($absen_hari_ini['status_kerja'] ?? 'WFO') . '</b> &bull; Jangan lupa presensi pulang setelah jam kerja selesai';
        $st_card_badge  = '<span class="badge bg-primary">Belum Pulang</span>';
    } elseif ($is_libur_today) {
        $st_card_border = 'border-secondary';
        $st_card_ico    = 'bi-calendar-heart text-secondary';
        $st_card_title  = 'Hari Ini: ' . htmlspecialchars($aturan_hari_ini['nama_jadwal'] ?? 'Hari Libur');
        $st_card_sub    = 'Tidak ada kewajiban presensi WFO pada hari libur';
        $st_card_badge  = '<span class="badge bg-secondary">Libur</span>';
    } else {
        $st_card_border = 'border-warning';
        $st_card_ico    = 'bi-exclamation-circle-fill text-warning';
        $st_card_title  = 'Belum Presensi Masuk Hari Ini';
        $jm_jdw_s = !empty($aturan_hari_ini['jam_masuk']) ? substr($aturan_hari_ini['jam_masuk'], 0, 5) : '07:30';
        $jp_jdw_s = !empty($aturan_hari_ini['jam_pulang']) ? substr($aturan_hari_ini['jam_pulang'], 0, 5) : '16:00';
        $st_card_sub    = 'Jadwal: <b>' . htmlspecialchars($aturan_hari_ini['nama_jadwal'] ?? 'Reguler') . "</b> ({$jm_jdw_s} – {$jp_jdw_s})";
        $st_card_badge  = '<span class="badge bg-warning text-dark">Belum Masuk</span>';
    }
    ?>
    <div class="card border-0 shadow-sm mb-3 rounded-4 border-start border-4 <?= $st_card_border; ?>">
        <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div class="d-flex align-items-center gap-2">
                <i class="bi <?= $st_card_ico; ?> fs-4 flex-shrink-0"></i>
                <div class="lh-sm">
                    <div class="fw-bold text-dark small"><?= $st_card_title; ?></div>
                    <div class="text-muted" style="font-size: 11.5px;"><?= $st_card_sub; ?></div>
                </div>
            </div>
            <div class="d-flex align-items-center gap-2">
                <span class="text-muted d-none d-sm-inline" style="font-size: 11px;"><?= date('d/m/Y'); ?></span>
                <?= $st_card_badge; ?>
            </div>
        </div>
    </div>

    <div class="row justify-content-center g-4">
        <div class="col-lg-6">
            <?php
            if (isset($_GET['reg_wajah_ok'])) echo '<div class="alert alert-info">Data wajah berhasil dikirim dan berstatus <b>Menunggu Persetujuan Admin</b>. Absensi akan aktif setelah diverifikasi Admin.</div>';
            if (isset($_GET['sukses'])) echo '<div class="alert alert-success">Absensi / pengajuan kehadiran berhasil dicatat!</div>';
            if (isset($_GET['sukses_rentang'])) echo '<div class="alert alert-success">' . strip_tags($_GET['sukses_rentang'], '<b>') . '</div>';
            if (isset($_GET['pulang'])) echo '<div class="alert alert-info">Absensi pulang berhasil dicatat!</div>';
            if (isset($_GET['pass_ok'])) echo '<div class="alert alert-success">Password berhasil diubah!</div>';
            if (isset($error)) echo '<div class="alert alert-danger">' . $error . '</div>';
            ?>

            <?php if (!$sudah_daftar_wajah or $mode_atur_ulang or $status_verif_wajah === 'Ditolak'): ?>
                <div class="card card-modern">
                    <div class="card-header bg-primary text-white fw-bold py-3 d-flex justify-content-between align-items-center rounded-top-4">
                        <span>Pengaturan Awal: Registrasi Data Wajah</span>
                        <span class="badge bg-light text-primary">Wajib Verifikasi Admin</span>
                    </div>
                    <div class="card-body">
                        <?php if ($status_verif_wajah === 'Ditolak'): ?>
                            <div class="alert alert-danger small">
                                <strong>Registrasi Wajah Sebelumnya Ditolak Admin.</strong>
                                <?php if (!empty($pegawai['catatan_verif_akun'])): ?>
                                    <br>Alasan: <?= htmlspecialchars($pegawai['catatan_verif_akun']); ?>
                                <?php endif; ?>
                                <br>Silakan lakukan pemindaian ulang dengan wajah Anda yang jelas dan menghadap kamera.
                            </div>
                        <?php endif; ?>
                        <form method="POST" enctype="multipart/form-data">
                            <div class="mb-3">
                                <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                    <span>Pemindaian Wajah Master</span>
                                    <span id="status_wajah_badge_master" class="badge bg-warning text-dark">Menyiapkan Kamera...</span>
                                </label>
                                <div class="scanner-wrapper">
                                    <video id="video_master" autoplay playsinline muted></video>
                                    <img id="preview_master" class="hasil-scan d-none" alt="Wajah Master">
                                    <div id="guide_master" class="face-guide"></div>
                                    <div id="line_master" class="scan-line"></div>
                                </div>
                                <div class="text-center mt-2">
                                    <div id="teks_instruksi_master" class="small text-muted mb-2">Posisikan wajah tepat di tengah lingkaran oval...</div>
                                    <button type="button" class="btn btn-outline-primary btn-sm" onclick="mulaiKameraScan('master')">Nyalakan / Refresh Kamera</button>
                                    <button type="button" id="btn_manual_master" class="btn btn-outline-success btn-sm d-none" onclick="ambilFotoMasterManual()">Ambil Foto Manual</button>
                                    <button type="button" id="btn_scan_ulang_master" class="btn btn-outline-secondary btn-sm d-none" onclick="ulangScan('master')">Scan Ulang</button>
                                </div>
                                <input type="hidden" name="foto_wajah_master" id="foto_wajah_master">
                                <input type="file" name="foto_wajah_file" id="file_wajah_master" class="d-none" accept="image/jpeg">
                            </div>
                            <button type="submit" name="simpan_wajah_awal" id="btn_submit_master" class="btn btn-primary w-100 fw-bold py-2" disabled>Kirim Data Wajah untuk Verifikasi Admin</button>
                        </form>
                    </div>
                </div>
            <?php elseif ($status_verif_wajah !== 'Disetujui'): ?>
                <div class="card card-modern">
                    <div class="card-header bg-warning text-dark fw-bold py-3 d-flex justify-content-between align-items-center rounded-top-4">
                        <span><i class="bi bi-hourglass-split me-1"></i>Menunggu Persetujuan Admin</span>
                        <span class="badge bg-dark text-white">Verifikasi Registrasi</span>
                    </div>
                    <div class="card-body text-center py-4">
                        <?php if ($sudah_daftar_wajah): ?>
                            <img src="../assets/uploads/wajah_master/<?= htmlspecialchars($pegawai['foto_wajah_master']); ?>" alt="Foto Wajah Terdaftar" class="rounded-4 border shadow-sm mb-3" style="width: 140px; height: 140px; object-fit: cover;">
                        <?php endif; ?>
                        <h6 class="fw-bold mb-1">Data Wajah Anda Sedang Diverifikasi</h6>
                        <p class="text-muted small mb-3">
                            Untuk memastikan kebenaran data pegawai dan menghindari kecurangan, Admin/Kepegawaian harus menyetujui registrasi wajah Anda terlebih dahulu sebelum form absensi dibuka.
                        </p>
                        <a href="dashboard.php?atur_wajah=1" class="btn btn-outline-primary btn-sm fw-semibold">
                            <i class="bi bi-camera me-1"></i>Scan Ulang Foto Wajah
                        </a>
                    </div>
                </div>
            <?php else: ?>
                <div class="card card-modern">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center rounded-top-4 border-bottom">
                        <span class="fw-bold">Form Kehadiran Hari Ini</span>
                        <span class="badge bg-success-subtle text-success border border-success-subtle fw-semibold" title="Data wajah sudah diverifikasi Admin dan terkunci">
                            <i class="bi bi-patch-check-fill me-1"></i>Wajah Terverifikasi
                        </span>
                    </div>
                    <div class="card-body">
                        <?php if ($absen_lintas_kemarin): ?>
                            <div class="alert alert-warning mb-3">
                                <div class="fw-bold">Shift Lintas Hari Belum Absen Pulang</div>
                                <small>Anda tercatat masuk shift malam pada tanggal <b><?= date('d/m/Y', strtotime($kemarin)); ?></b> pukul <b><?= htmlspecialchars($absen_lintas_kemarin['jam_masuk']); ?></b>. Silakan catat absensi pulang terlebih dahulu.</small>
                            </div>
                            <form method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="tanggal_target_pulang" value="<?= $kemarin; ?>">
                                <?php if (strtoupper(trim($absen_lintas_kemarin['status_kerja'] ?? 'WFO')) === 'WFO' && !empty($list_lokasi_arr)): ?>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">Lokasi Kampus (Absen Pulang)</label>
                                    <select name="id_lokasi_pulang" id="id_lokasi" class="form-select form-select-sm mb-2" onchange="cekJarakGPS()">
                                        <?php foreach ($list_lokasi_arr as $lk_p): ?>
                                            <option value="<?= $lk_p['id']; ?>" data-lat="<?= $lk_p['lat']; ?>" data-lng="<?= $lk_p['lng']; ?>" data-rad="<?= $lk_p['radius']; ?>" <?= ((int)($absen_lintas_kemarin['id_lokasi'] ?? 0) === $lk_p['id']) ? 'selected' : ''; ?>>
                                                <?= htmlspecialchars($lk_p['nama']); ?> (Radius <?= $lk_p['radius']; ?>m)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="p-2 bg-light border rounded-3 small">
                                        <div class="d-flex justify-content-between align-items-center gap-2">
                                            <span>Status GPS: <b id="status_gps" class="text-warning">Mencari...</b></span>
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" onclick="ambilGPS()"><i class="bi bi-geo-alt-fill me-1"></i>Refresh GPS</button>
                                        </div>
                                        <div id="info_jarak" class="text-muted mt-1">Menunggu koordinat GPS...</div>
                                    </div>
                                    <input type="hidden" name="lat_user" id="lat_user" value="0">
                                    <input type="hidden" name="lng_user" id="lng_user" value="0">
                                </div>
                                <?php endif; ?>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                        <span>Verifikasi Scan Muka Pulang</span>
                                        <span id="status_wajah_badge_pulang" class="badge bg-warning text-dark">Menyiapkan Kamera...</span>
                                    </label>
                                    <div class="scanner-wrapper">
                                        <video id="video_pulang" autoplay playsinline muted></video>
                                        <img id="preview_pulang" class="hasil-scan d-none" alt="Scan Pulang">
                                        <div id="guide_pulang" class="face-guide"></div>
                                        <div id="line_pulang" class="scan-line"></div>
                                    </div>
                                    <div class="text-center mt-2">
                                        <div id="teks_instruksi_pulang" class="small text-muted mb-2">Posisikan wajah tepat di tengah lingkaran oval...</div>
                                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="mulaiKameraScan('pulang')">Nyalakan Kamera</button>
                                        <button type="button" id="btn_scan_ulang_pulang" class="btn btn-outline-secondary btn-sm d-none" onclick="ulangScan('pulang')">Scan Ulang</button>
                                    </div>
                                    <input type="hidden" name="foto_wajah_pulang" id="foto_wajah_pulang">
                                    <input type="file" name="foto_wajah_file" id="file_wajah_pulang" class="d-none" accept="image/jpeg">
                                </div>
                                <button type="submit" name="absen_pulang" id="btn_submit_pulang" class="btn btn-danger w-100 py-2 fw-bold" disabled>Catat Absensi Pulang Shift Malam</button>
                            </form>
                        <?php elseif (!$absen_hari_ini): ?>
                            <?php
                            $jk_wfo_id = (int)($aturan_hari_ini['id_jam'] ?? 0);
                            $jk_wfo_lbl = htmlspecialchars($aturan_hari_ini['nama_jadwal'] ?? 'Normal') . ' (' . ($aturan_hari_ini['status_hari'] == 'Libur' ? 'Libur' : substr($aturan_hari_ini['jam_masuk'], 0, 5) . ' - ' . substr($aturan_hari_ini['jam_pulang'], 0, 5)) . ')';
                            $jk_wfa_id = $jk_wfo_id;
                            $jk_wfa_lbl = $jk_wfo_lbl;
                            if ($aturan_hari_ini['tipe_kerja'] !== 'Shift' && $daftar_jam_kerja) {
                                mysqli_data_seek($daftar_jam_kerja, 0);
                                while ($jk_opt = mysqli_fetch_assoc($daftar_jam_kerja)) {
                                    $jid_o = (int)($jk_opt[$kolom_id_jk] ?? 0);
                                    $jm_o  = $jk_opt['jam_masuk_sen_kam'] ?? ($jk_opt['jam_masuk_senin_kamis'] ?? ($jk_opt['jam_masuk'] ?? '08:00'));
                                    $jp_o  = $jk_opt['jam_pulang_sen_kam'] ?? ($jk_opt['jam_pulang_senin_kamis'] ?? ($jk_opt['jam_pulang'] ?? '16:00'));
                                    $lbl_o = $jk_opt['nama_jadwal'] . ' (' . substr($jm_o, 0, 5) . ' - ' . substr($jp_o, 0, 5) . ')';
                                    $kat_o = strtolower(trim($jk_opt['kategori'] ?? ''));
                                    $nm_o  = strtolower(trim($jk_opt['nama_jadwal'] ?? ''));
                                    if ($kat_o === 'wfa' || $kat_o === 'wfh' || strpos($nm_o, 'wfh') !== false || strpos($nm_o, 'wfa') !== false) {
                                        $jk_wfa_id = $jid_o;
                                        $jk_wfa_lbl = $lbl_o;
                                    }
                                }
                            }
                            ?>
                            <form method="POST" enctype="multipart/form-data">
                                <div class="alert alert-light border d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 px-3 mb-3 small">
                                    <span><i class="bi bi-calendar2-plus text-primary me-1"></i>Ingin mengajukan <strong>WFH/WFA, Cuti, atau Dinas</strong> untuk hari lain jauh-jauh hari?</span>
                                    <a href="pengajuan.php" class="btn btn-outline-primary btn-sm rounded-pill px-3 fw-semibold">Buka Menu Pengajuan &rarr;</a>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                        <span>Status Kehadiran</span>
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle fw-normal">Presensi Harian Kampus</span>
                                    </label>
                                    <input type="hidden" name="status_kerja" id="status_kerja" value="WFO">
                                    <input type="text" class="form-control bg-light fw-semibold" value="WFO — Hadir di Kampus" readonly>
                                </div>

                                <div class="mb-3" id="blok_jadwal_kerja">
                                    <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                        <span>Jadwal Kerja Berlaku</span>
                                        <span class="badge bg-light text-secondary border fw-normal">Otomatis sesuai aturan</span>
                                    </label>
                                    <input type="hidden" name="id_jam_kerja" id="id_jam_kerja_auto" value="<?= $jk_wfo_id; ?>">
                                    <input type="text" id="jadwal_kerja_teks" class="form-control bg-light fw-semibold" value="<?= $jk_wfo_lbl; ?>" readonly>
                                </div>

                                <!-- Blok Rentang Tanggal Sekali Pengajuan -->
                                <div id="blok_rentang_tanggal" class="mb-3 d-none">
                                    <div class="p-3 bg-info bg-opacity-10 border border-info border-opacity-50 rounded-3">
                                        <div class="fw-bold text-dark small mb-2">
                                            <i class="bi bi-calendar-range me-1 text-primary"></i>Rentang Tanggal Pengajuan (Cukup 1x Pengajuan)
                                        </div>
                                        <div class="row g-2">
                                            <div class="col-6">
                                                <label class="form-label small fw-semibold mb-1">Dari Tanggal <span class="text-danger">*</span></label>
                                                <input type="date" name="tanggal_mulai" id="tanggal_mulai" class="form-control form-control-sm" value="<?= $tanggal; ?>">
                                            </div>
                                            <div class="col-6">
                                                <label class="form-label small fw-semibold mb-1">Sampai Tanggal <span class="text-danger">*</span></label>
                                                <input type="date" name="tanggal_selesai" id="tanggal_selesai" class="form-control form-control-sm" value="<?= $tanggal; ?>">
                                            </div>
                                        </div>
                                        <small id="info_rentang_tanggal" class="text-muted d-block mt-1">
                                            Seluruh hari kerja dalam rentang tanggal ini otomatis masuk ke <b>Rekap Absensi</b> tanpa perlu absen harian ulang.
                                        </small>
                                    </div>
                                </div>

                                <!-- Blok Pilih Tanggal Acak Khusus WFH / WFA -->
                                <div id="blok_tanggal_acak" class="mb-3 d-none">
                                    <div class="p-3 bg-light border rounded-3">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="fw-bold text-dark small"><i class="bi bi-calendar2-check me-1 text-primary"></i>Pilih Tanggal WFH / WFA</span>
                                            <span class="badge bg-primary-subtle text-primary rounded-pill" id="jml_tgl_acak_badge"><span id="jml_tgl_acak">1</span> dipilih</span>
                                        </div>
                                        <div class="d-flex flex-wrap gap-1 mb-2" id="grid_tanggal_cepat">
                                            <?php
                                            $nama_hari_id = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
                                            $cnt_btn_tgl = 0;
                                            for ($off = 0; $off < 14 && $cnt_btn_tgl < 5; $off++) {
                                                $ts_btn = strtotime("+$off day", strtotime($tanggal));
                                                $n_hari = (int)date('N', $ts_btn);
                                                if ($n_hari > 5) continue;
                                                $tgl_btn = date('Y-m-d', $ts_btn);
                                                $cnt_btn_tgl++;
                                            ?>
                                                <button type="button" class="btn btn-outline-primary btn-sm rounded-pill py-1 px-2 btn-tgl-acak" data-tgl="<?= $tgl_btn; ?>" onclick="toggleTanggalAcak('<?= $tgl_btn; ?>')" style="font-size: 11.5px;">
                                                    <?= $nama_hari_id[$n_hari]; ?> <?= date('d/m', $ts_btn); ?>
                                                </button>
                                            <?php } ?>
                                        </div>
                                        <div class="d-flex align-items-center gap-2 mb-2">
                                            <small class="text-muted text-nowrap">Tanggal lain:</small>
                                            <input type="date" id="picker_tgl_acak" class="form-control form-control-sm" value="<?= $tanggal; ?>" onchange="tambahTanggalAcakDariPicker()">
                                        </div>
                                        <div id="chip_tanggal_acak" class="d-flex flex-wrap gap-1 mb-1"></div>
                                        <input type="hidden" name="tanggal_acak_list" id="tanggal_acak_list" value="<?= $tanggal; ?>">
                                        <small class="text-muted d-block" style="font-size: 11.5px;">
                                            Tetap wajib <b>Absen Masuk &amp; Pulang</b> (kamera + GPS) setelah disetujui Admin.
                                        </small>
                                    </div>
                                </div>

                                <!-- Blok Lampiran Berkas Data Dukung -->
                                <div id="blok_data_dukung" class="mb-3 d-none">
                                    <div class="p-3 bg-primary bg-opacity-10 border border-primary border-opacity-25 rounded-3">
                                        <label class="form-label fw-bold text-primary mb-1">
                                            <i class="bi bi-file-earmark-arrow-up me-1"></i>Lampiran Berkas Data Dukung <span class="text-danger">*</span>
                                        </label>
                                        <input type="file" name="file_dukung" id="file_dukung" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png">
                                        <small id="panduan_data_dukung" class="text-dark d-block mt-1">
                                            Wajib melampirkan berkas data dukung (PDF, JPG, JPEG, atau PNG &bull; Maks. 5 MB).
                                        </small>
                                    </div>
                                </div>

                                <div id="blok_lokasi" class="mb-3">
                                    <label class="form-label fw-semibold">Lokasi Kampus</label>
                                    <select name="id_lokasi" id="id_lokasi" class="form-select mb-2" onchange="cekJarakGPS()">
                                        <?php foreach ($list_lokasi_arr as $lk): ?>
                                            <option value="<?= $lk['id']; ?>" data-lat="<?= $lk['lat']; ?>" data-lng="<?= $lk['lng']; ?>" data-rad="<?= $lk['radius']; ?>">
                                                <?= htmlspecialchars($lk['nama']); ?> (Radius <?= $lk['radius']; ?>m)
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <div class="p-3 bg-light border rounded-3 small">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                            <span>Status GPS: <b id="status_gps" class="text-warning">Mencari lokasi...</b></span>
                                            <button type="button" class="btn btn-outline-primary btn-sm" onclick="ambilGPS()">
                                                <i class="bi bi-geo-alt-fill me-1"></i>Refresh GPS
                                            </button>
                                        </div>
                                        <div id="info_jarak" class="text-muted"></div>
                                    </div>
                                </div>

                                <div id="blok_kamera_masuk" class="mb-3">
                                    <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                        <span>Verifikasi Scan Wajah</span>
                                        <span id="status_wajah_badge_masuk" class="badge bg-warning text-dark">Menyiapkan Kamera...</span>
                                    </label>
                                    <div class="scanner-wrapper">
                                        <video id="video_masuk" autoplay playsinline muted></video>
                                        <img id="preview_masuk" class="hasil-scan d-none" alt="Scan Masuk">
                                        <div id="guide_masuk" class="face-guide"></div>
                                        <div id="line_masuk" class="scan-line"></div>
                                    </div>
                                    <div class="text-center mt-2">
                                        <div id="teks_instruksi_wajah" class="small text-muted mb-2">Posisikan wajah tepat di tengah lingkaran oval...</div>
                                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="mulaiKameraScan('masuk')">Nyalakan / Refresh Kamera</button>
                                        <button type="button" id="btn_scan_ulang_masuk" class="btn btn-outline-secondary btn-sm d-none" onclick="ulangScan('masuk')">Scan Ulang</button>
                                    </div>
                                    <input type="hidden" name="foto_wajah" id="foto_wajah_masuk">
                                    <input type="file" name="foto_wajah_file" id="file_wajah_masuk" class="d-none" accept="image/jpeg">
                                </div>

                                <div class="mb-3">
                                    <label class="form-label fw-semibold">Keterangan / Catatan</label>
                                    <textarea name="keterangan" id="keterangan_absen" class="form-control" rows="2" placeholder="Opsional (wajib diisi jika Dinas/Izin/Sakit/Cuti/WFH/WFA)"></textarea>
                                </div>

                                <input type="hidden" name="lat_user" id="lat_user" value="0">
                                <input type="hidden" name="device_token_harian" id="harianDeviceToken" value="">
                                <input type="hidden" name="lng_user" id="lng_user" value="0">
                                <input type="hidden" name="akurasi_gps" id="akurasi_gps" value="">

                                <button type="submit" name="absen_masuk" id="btn_submit_absen" class="btn btn-primary btn-touch w-100 py-2 fw-bold">
                                    <i class="bi bi-check2-circle me-1"></i>Kirim Absensi Masuk
                                </button>
                            </form>
                        <?php elseif (in_array(strtoupper(trim($absen_hari_ini['status_kerja'] ?? ($absen_hari_ini['status'] ?? ''))), ['WFH', 'WFA'], true) && empty($absen_hari_ini['jam_masuk'])): ?>
                            <?php
                            $st_hi_wfa  = strtoupper(trim($absen_hari_ini['status_kerja'] ?? ($absen_hari_ini['status'] ?? 'WFA')));
                            $sv_wfh_raw = trim((string)($absen_hari_ini['status_verif'] ?? ''));
                            $sv_wfh     = ($sv_wfh_raw === '' && empty($absen_hari_ini['file_dukung'])) ? 'Disetujui' : ($sv_wfh_raw !== '' ? $sv_wfh_raw : 'Menunggu');
                            ?>
                            <?php if ($sv_wfh === 'Menunggu'): ?>
                                <div class="alert alert-warning mb-0">
                                    <div class="fw-bold"><i class="bi bi-hourglass-split me-1"></i>Pengajuan <?= htmlspecialchars($st_hi_wfa); ?> Menunggu Verifikasi Admin</div>
                                    <small>Setelah disetujui Admin, Anda dapat langsung melakukan <b>Absen Masuk &amp; Pulang</b> dari mana saja tanpa batas radius lokasi kampus.</small>
                                </div>
                            <?php elseif ($sv_wfh === 'Ditolak'): ?>
                                <div class="alert alert-danger mb-0">
                                    <div class="fw-bold">Pengajuan <?= htmlspecialchars($st_hi_wfa); ?> Ditolak</div>
                                    <small><?= !empty($absen_hari_ini['catatan_verif']) ? htmlspecialchars($absen_hari_ini['catatan_verif']) : 'Silakan hubungi Admin/Kepegawaian.'; ?></small>
                                </div>
                            <?php else: ?>
                                <div class="alert alert-info mb-3 small">
                                    <div class="fw-bold"><i class="bi bi-check-circle-fill me-1 text-success"></i>Mode <?= htmlspecialchars($st_hi_wfa); ?> Aktif — Bebas Radius Lokasi Kampus</div>
                                    Silakan lakukan <b>Absen Masuk</b> dari lokasi Anda sekarang (verifikasi wajah kamera langsung; tidak dibatasi radius kampus).
                                </div>
                                <form method="POST" enctype="multipart/form-data">
                                    <div class="mb-3 p-3 bg-light border rounded-3 small">
                                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                                            <span>Titik Lokasi Perangkat (Opsional): <b id="status_gps" class="text-warning">Mendeteksi lokasi...</b></span>
                                            <button type="button" class="btn btn-outline-primary btn-sm" onclick="ambilGPS()">
                                                <i class="bi bi-geo-alt-fill me-1"></i>Refresh GPS
                                            </button>
                                        </div>
                                        <div id="info_jarak" class="text-success fw-semibold">Bebas radius lokasi kampus (<?= htmlspecialchars($st_hi_wfa); ?>).</div>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                            <span>Verifikasi Scan Wajah Masuk (<?= htmlspecialchars($absen_hari_ini['status_kerja']); ?>)</span>
                                            <span id="status_wajah_badge_masuk" class="badge bg-warning text-dark">Menyiapkan Kamera...</span>
                                        </label>
                                        <div class="scanner-wrapper">
                                            <video id="video_masuk" autoplay playsinline muted></video>
                                            <img id="preview_masuk" class="hasil-scan d-none" alt="Scan Masuk">
                                            <div id="guide_masuk" class="face-guide"></div>
                                            <div id="line_masuk" class="scan-line"></div>
                                        </div>
                                        <div class="text-center mt-2">
                                            <div id="teks_instruksi_wajah" class="small text-muted mb-2">Posisikan wajah tepat di tengah lingkaran oval...</div>
                                            <button type="button" class="btn btn-outline-primary btn-sm" onclick="mulaiKameraScan('masuk')">Nyalakan / Refresh Kamera</button>
                                            <button type="button" id="btn_scan_ulang_masuk" class="btn btn-outline-secondary btn-sm d-none" onclick="ulangScan('masuk')">Scan Ulang</button>
                                        </div>
                                        <input type="hidden" name="foto_wajah" id="foto_wajah_masuk">
                                        <input type="file" name="foto_wajah_file" id="file_wajah_masuk" class="d-none" accept="image/jpeg">
                                    </div>
                                    <input type="hidden" name="lat_user" id="lat_user" value="0">
                                    <input type="hidden" name="lng_user" id="lng_user" value="0">
                                    <input type="hidden" name="akurasi_gps" id="akurasi_gps" value="">
                                    <input type="hidden" name="device_token_harian" id="harianDeviceToken" value="">
                                    <button type="submit" name="absen_masuk_wfh_wfa" id="btn_submit_masuk" class="btn btn-success btn-touch w-100 py-2 fw-bold" disabled>
                                        <i class="bi bi-check2-circle me-1"></i>Kirim Absensi Masuk (<?= htmlspecialchars($absen_hari_ini['status_kerja']); ?>)
                                    </button>
                                </form>
                                <?php $st_lap_db1 = $absen_hari_ini['status_laporan_wfa'] ?? 'Draft'; ?>
                                <div class="p-3 mt-3 rounded-3 border bg-light">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="fw-bold small text-primary"><i class="bi bi-google me-1"></i>Laporan Harian <?= htmlspecialchars($absen_hari_ini['status_kerja']); ?> (Link Google Drive)</span>
                                        <?php if (!empty($absen_hari_ini['link_laporan_wfa'])): ?>
                                            <a href="<?= htmlspecialchars($absen_hari_ini['link_laporan_wfa']); ?>" target="_blank" rel="noopener noreferrer" class="badge <?= $st_lap_db1 === 'Terkirim' ? 'bg-success' : 'bg-secondary'; ?> text-decoration-none">
                                                <i class="bi bi-box-arrow-up-right me-1"></i><?= $st_lap_db1 === 'Terkirim' ? 'Terkirim (Terkunci)' : 'Buka Draft'; ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Belum Diisi</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($st_lap_db1 === 'Terkirim'): ?>
                                        <div class="small text-success fw-semibold"><i class="bi bi-lock-fill me-1"></i>Laporan harian sudah dikirim &amp; terkunci. Hubungi Admin jika memerlukan izin perbaikan.</div>
                                    <?php else: ?>
                                        <?php if ($st_lap_db1 === 'Revisi'): ?>
                                            <div class="small text-warning-emphasis fw-semibold mb-2"><i class="bi bi-unlock-fill me-1"></i>Admin telah membuka izin perbaikan laporan.</div>
                                        <?php endif; ?>
                                        <form method="POST" class="d-flex flex-column gap-2">
                                            <input type="url" name="link_laporan_wfa" class="form-control form-control-sm" placeholder="Tempel link Google Drive (https://drive.google.com/...)" value="<?= htmlspecialchars($absen_hari_ini['link_laporan_wfa'] ?? ''); ?>" required>
                                            <div class="d-flex flex-wrap gap-2">
                                                <button type="submit" name="simpan_laporan_wfa" value="1" onclick="this.form.aksi_laporan.value='draft';" class="btn btn-outline-primary btn-sm fw-semibold">
                                                    <i class="bi bi-file-earmark-text me-1"></i>Simpan Draft
                                                </button>
                                                <button type="submit" name="simpan_laporan_wfa" value="1" onclick="this.form.aksi_laporan.value='kirim'; return confirm('Kirim laporan final sekarang? Setelah terkirim tidak dapat diubah kecuali atas izin Admin.');" class="btn btn-success btn-sm fw-bold">
                                                    <i class="bi bi-send-check me-1"></i>Kirim &amp; Kunci Laporan
                                                </button>
                                            </div>
                                            <input type="hidden" name="aksi_laporan" value="draft">
                                        </form>
                                        <div class="form-text mt-1" style="font-size:11px;">Pilih <b>Simpan Draft</b> jika masih akan diubah; <b>Kirim &amp; Kunci</b> jika sudah final.</div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                        <?php else: ?>
                            <div class="alert alert-success mb-3">
                                <div class="fw-bold">Kehadiran Hari Ini Sudah Tercatat</div>
                                <small>
                                    Status: <b><?= htmlspecialchars($absen_hari_ini['status_kerja']); ?></b> (<?= htmlspecialchars($absen_hari_ini['status_waktu']); ?>)<br>
                                    Jam Masuk: <b><?= htmlspecialchars($absen_hari_ini['jam_masuk']); ?></b>
                                    <?php if (!empty($absen_hari_ini[$col_pulang])): ?>
                                        &bull; Jam Pulang: <b><?= htmlspecialchars($absen_hari_ini[$col_pulang]); ?></b>
                                    <?php endif; ?>
                                    <?php if (!empty($absen_hari_ini['file_dukung'])): ?>
                                        <br><a href="../uploads/data_dukung/<?= urlencode($absen_hari_ini['file_dukung']); ?>" target="_blank" class="btn btn-outline-success btn-sm py-0 px-2 mt-2">
                                            <i class="bi bi-paperclip me-1"></i>Lihat Berkas Data Dukung
                                        </a>
                                    <?php endif; ?>
                                </small>
                            </div>

                            <?php if (in_array(strtoupper(trim($absen_hari_ini['status_kerja'] ?? '')), ['WFH', 'WFA'], true)):
                                $st_lap_db2 = $absen_hari_ini['status_laporan_wfa'] ?? 'Draft';
                            ?>
                                <div class="p-3 mb-3 rounded-3 border bg-light">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <span class="fw-bold small text-primary"><i class="bi bi-google me-1"></i>Laporan Harian <?= htmlspecialchars($absen_hari_ini['status_kerja']); ?> (Link Google Drive)</span>
                                        <?php if (!empty($absen_hari_ini['link_laporan_wfa'])): ?>
                                            <a href="<?= htmlspecialchars($absen_hari_ini['link_laporan_wfa']); ?>" target="_blank" rel="noopener noreferrer" class="badge <?= $st_lap_db2 === 'Terkirim' ? 'bg-success' : 'bg-secondary'; ?> text-decoration-none">
                                                <i class="bi bi-box-arrow-up-right me-1"></i><?= $st_lap_db2 === 'Terkirim' ? 'Terkirim (Terkunci)' : 'Buka Draft'; ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="badge bg-warning text-dark">Belum Diisi</span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($st_lap_db2 === 'Terkirim'): ?>
                                        <div class="small text-success fw-semibold"><i class="bi bi-lock-fill me-1"></i>Laporan harian sudah dikirim &amp; terkunci. Hubungi Admin jika memerlukan izin perbaikan.</div>
                                    <?php else: ?>
                                        <?php if ($st_lap_db2 === 'Revisi'): ?>
                                            <div class="small text-warning-emphasis fw-semibold mb-2"><i class="bi bi-unlock-fill me-1"></i>Admin telah membuka izin perbaikan laporan.</div>
                                        <?php endif; ?>
                                        <form method="POST" class="d-flex flex-column gap-2">
                                            <input type="url" name="link_laporan_wfa" class="form-control form-control-sm" placeholder="Tempel link Google Drive (https://drive.google.com/...)" value="<?= htmlspecialchars($absen_hari_ini['link_laporan_wfa'] ?? ''); ?>" required>
                                            <div class="d-flex flex-wrap gap-2">
                                                <button type="submit" name="simpan_laporan_wfa" value="1" onclick="this.form.aksi_laporan.value='draft';" class="btn btn-outline-primary btn-sm fw-semibold">
                                                    <i class="bi bi-file-earmark-text me-1"></i>Simpan Draft
                                                </button>
                                                <button type="submit" name="simpan_laporan_wfa" value="1" onclick="this.form.aksi_laporan.value='kirim'; return confirm('Kirim laporan final sekarang? Setelah terkirim tidak dapat diubah kecuali atas izin Admin.');" class="btn btn-success btn-sm fw-bold">
                                                    <i class="bi bi-send-check me-1"></i>Kirim &amp; Kunci Laporan
                                                </button>
                                            </div>
                                            <input type="hidden" name="aksi_laporan" value="draft">
                                        </form>
                                        <div class="form-text mt-1" style="font-size:11px;">Pilih <b>Simpan Draft</b> jika masih akan diubah; <b>Kirim &amp; Kunci</b> jika sudah final.</div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <?php if (empty($absen_hari_ini[$col_pulang]) and in_array(strtoupper(trim($absen_hari_ini['status_kerja'] ?? '')), ['WFO', 'WFH', 'WFA', 'DINAS LUAR', 'DINAS DALAM'], true)): ?>
                                <form method="POST" enctype="multipart/form-data">
                                    <input type="hidden" name="tanggal_target_pulang" value="<?= $tanggal; ?>">
                                    <?php if (strtoupper(trim($absen_hari_ini['status_kerja'] ?? 'WFO')) === 'WFO' && !empty($list_lokasi_arr)): ?>
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold">Lokasi Kampus (Absen Pulang)</label>
                                        <select name="id_lokasi_pulang" id="id_lokasi" class="form-select form-select-sm mb-2" onchange="cekJarakGPS()">
                                            <?php foreach ($list_lokasi_arr as $lk_p): ?>
                                                <option value="<?= $lk_p['id']; ?>" data-lat="<?= $lk_p['lat']; ?>" data-lng="<?= $lk_p['lng']; ?>" data-rad="<?= $lk_p['radius']; ?>" <?= ((int)($absen_hari_ini['id_lokasi'] ?? 0) === $lk_p['id']) ? 'selected' : ''; ?>>
                                                    <?= htmlspecialchars($lk_p['nama']); ?> (Radius <?= $lk_p['radius']; ?>m)
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <div class="p-2 bg-light border rounded-3 small">
                                            <div class="d-flex justify-content-between align-items-center gap-2">
                                                <span>Status GPS: <b id="status_gps" class="text-warning">Mencari...</b></span>
                                                <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" onclick="ambilGPS()"><i class="bi bi-geo-alt-fill me-1"></i>Refresh GPS</button>
                                            </div>
                                            <div id="info_jarak" class="text-muted mt-1">Menunggu koordinat GPS...</div>
                                        </div>
                                        <input type="hidden" name="lat_user" id="lat_user" value="0">
                                        <input type="hidden" name="lng_user" id="lng_user" value="0">
                                    </div>
                                    <?php elseif (in_array(strtoupper(trim($absen_hari_ini['status_kerja'] ?? '')), ['WFH', 'WFA'], true)): ?>
                                    <div class="alert alert-light border border-success-subtle text-success small py-2 px-3 mb-3">
                                        <i class="bi bi-geo-alt-fill me-1"></i><strong>Absen Pulang <?= htmlspecialchars(strtoupper(trim($absen_hari_ini['status_kerja']))); ?>:</strong> Bebas radius lokasi kampus (dapat dilakukan dari mana saja).
                                    </div>
                                    <?php endif; ?>
                                    <div class="mb-3">
                                        <label class="form-label fw-semibold d-flex justify-content-between align-items-center">
                                            <span>Verifikasi Scan Muka Pulang</span>
                                            <span id="status_wajah_badge_pulang" class="badge bg-warning text-dark">Menyiapkan Kamera...</span>
                                        </label>
                                        <div class="scanner-wrapper">
                                            <video id="video_pulang" autoplay playsinline muted></video>
                                            <img id="preview_pulang" class="hasil-scan d-none" alt="Scan Pulang">
                                            <div id="guide_pulang" class="face-guide"></div>
                                            <div id="line_pulang" class="scan-line"></div>
                                        </div>
                                        <div class="text-center mt-2">
                                            <div id="teks_instruksi_pulang" class="small text-muted mb-2">Posisikan wajah tepat di tengah lingkaran oval...</div>
                                            <button type="button" class="btn btn-outline-primary btn-sm" onclick="mulaiKameraScan('pulang')">Nyalakan Kamera</button>
                                            <button type="button" id="btn_scan_ulang_pulang" class="btn btn-outline-secondary btn-sm d-none" onclick="ulangScan('pulang')">Scan Ulang</button>
                                        </div>
                                        <input type="hidden" name="foto_wajah_pulang" id="foto_wajah_pulang">
                                        <input type="file" name="foto_wajah_file" id="file_wajah_pulang" class="d-none" accept="image/jpeg">
                                    </div>
                                    <button type="submit" name="absen_pulang" id="btn_submit_pulang" class="btn btn-danger btn-touch w-100 py-2 fw-bold" disabled>
                                        <i class="bi bi-box-arrow-right me-1"></i>Catat Absensi Pulang
                                    </button>
                                </form>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Pintasan Cepat Apel Pagi & Upacara + Sanggah -->
            <div class="card card-modern mt-3 border-start border-4 border-primary">
                <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="small">
                        <div class="fw-bold text-dark"><i class="bi bi-flag-fill text-primary me-1"></i>Apel Pagi &amp; Upacara</div>
                        <div class="text-muted" style="font-size: 0.75rem;">Mode aktif: <strong><?= htmlspecialchars($metode_global_dash); ?></strong></div>
                    </div>
                    <div class="d-flex flex-wrap gap-2">
                        <a href="apel_upacara.php" class="btn btn-primary btn-sm rounded-pill fw-semibold px-3">
                            <i class="bi bi-qr-code-scan me-1"></i>Absen / Scan QR Apel
                        </a>
                        <a href="apel_upacara.php#sanggah" class="btn btn-warning text-dark btn-sm rounded-pill fw-semibold px-3">
                            <i class="bi bi-exclamation-triangle me-1"></i>Sanggah Apel
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <!-- Kolom Kanan: Rekap Bulan Ini, Rekap Apel & Upacara, serta Riwayat Absensi Terakhir -->
        <div class="col-lg-6">
            <div class="card card-modern mb-3 mb-md-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center rounded-top-4 border-bottom">
                    <span class="fw-bold"><i class="bi bi-bar-chart-fill me-1 text-primary"></i>Rekap Kehadiran Bulan Ini</span>
                    <span class="badge bg-primary-subtle text-primary rounded-pill px-3"><?= date('F Y'); ?></span>
                </div>
                <div class="card-body p-3">
                    <div class="row g-2 text-center">
                        <div class="col-6">
                            <div class="p-2 bg-light rounded-3 border h-100">
                                <small class="text-muted d-block">Terlambat</small>
                                <div class="fw-bold text-danger fs-5"><?= fmtDurasiDash($d_detik_telat_m); ?></div>
                                <small class="text-muted"><?= $d_telat; ?> hari terlambat</small>
                            </div>
                        </div>
                        <div class="col-6">
                            <div class="p-2 bg-light rounded-3 border h-100">
                                <small class="text-muted d-block">Pulang Cepat</small>
                                <div class="fw-bold text-warning-emphasis fs-5"><?= fmtDurasiDash($d_detik_pc_m); ?></div>
                                <small class="text-muted"><?= $d_hari_pc; ?> hari pulang cepat</small>
                            </div>
                        </div>
                        <div class="<?= $izin_tampil_p2 ? 'col-4' : 'col-6'; ?>">
                            <div class="p-2 bg-light rounded-3 border h-100">
                                <small class="text-muted d-block">Hadir (H)</small>
                                <div class="fw-bold text-success"><?= $d_hadir; ?> <small class="fw-normal text-muted">/ <?= $hari_std_d; ?></small></div>
                            </div>
                        </div>
                        <div class="<?= $izin_tampil_p2 ? 'col-4' : 'col-6'; ?>">
                            <div class="p-2 bg-light rounded-3 border h-100">
                                <small class="text-muted d-block">I/S/C &bull; TK</small>
                                <div class="fw-bold"><?= $d_isc; ?> &bull; <span class="text-danger"><?= $d_tk; ?></span></div>
                            </div>
                        </div>
                        <?php if ($izin_tampil_p2): ?>
                        <div class="col-4">
                            <a href="remunerasi.php" class="text-decoration-none d-block p-2 bg-light rounded-3 border h-100" title="Lihat Rincian Remunerasi (P2)">
                                <small class="text-muted d-block">Capaian P2</small>
                                <div class="fw-bold text-primary"><?= number_format($d_capaian_p2, 2, ',', '.'); ?>%</div>
                                <small class="<?= $d_persen_p2 > 0 ? 'text-danger fw-semibold' : 'text-muted'; ?>" style="font-size: 11px;">Pot: -<?= number_format($d_persen_p2, 2, ',', '.'); ?>%</small>
                            </a>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Kartu Rekap Kehadiran Apel & Upacara (Ringkas & Rapi di HP) -->
            <div class="card card-modern mb-3 mb-md-4">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2 rounded-top-4 border-bottom">
                    <div>
                        <span class="fw-bold"><i class="bi bi-flag-fill me-1 text-info"></i>Apel &amp; Upacara</span>
                        <div class="small text-muted">Absen Apel: <strong><?= $d_absen_apel; ?>x</strong> &bull; Upacara: <strong><?= $d_absen_upacara; ?>x</strong></div>
                    </div>
                    <div class="d-flex gap-1 align-items-center">
                        <a href="apel_upacara.php" class="btn btn-primary btn-sm rounded-pill px-3 fw-semibold" style="font-size: 0.78rem;">
                            Buka Menu &rarr;
                        </a>
                        <button type="button" class="btn btn-light btn-sm rounded-pill border px-2 fw-semibold" style="font-size: 0.78rem;" data-bs-toggle="collapse" data-bs-target="#collapseApelDash" aria-expanded="false">
                            Rincian
                        </button>
                    </div>
                </div>
                <div id="collapseApelDash" class="collapse">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Tanggal</th>
                                    <th>Kegiatan</th>
                                    <th>Batas</th>
                                    <th>Finger</th>
                                    <th class="pe-3">Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($list_rekap_au_dash)): ?>
                                    <?php foreach ($list_rekap_au_dash as $rau):
                                        $badge_au = $rau['tidak_hadir']
                                            ? 'bg-danger'
                                            : (($rau['status'] === 'Terjadwal') ? 'bg-secondary' : 'bg-success');
                                    ?>
                                        <tr>
                                            <td class="ps-3 fw-semibold"><?= date('d/m/Y', strtotime($rau['tanggal'])); ?></td>
                                            <td>
                                                <span class="badge <?= ($rau['jenis'] === 'Upacara') ? 'bg-primary' : 'bg-info text-dark'; ?>">
                                                    <?= htmlspecialchars($rau['jenis']); ?>
                                                </span>
                                                <?php if (!empty($rau['keterangan']) && $rau['keterangan'] !== '-'): ?>
                                                    <div class="text-muted" style="font-size: 11px;"><?= htmlspecialchars($rau['keterangan']); ?></div>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-muted"><?= htmlspecialchars($rau['batas_jam']); ?></td>
                                            <td class="fw-bold"><?= htmlspecialchars($rau['jam_finger']); ?></td>
                                            <td class="pe-3">
                                                <span class="badge <?= $badge_au; ?>">
                                                    <?= htmlspecialchars($rau['status']); ?>
                                                </span>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="text-center py-3 text-muted">
                                            Belum ada jadwal Apel atau Upacara pada bulan ini.
                                        </td>
                                    </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
                </div>
            </div>

            <div class="card card-modern">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center rounded-top-4 border-bottom">
                    <span class="fw-bold"><i class="bi bi-clock-history me-1 text-primary"></i>Riwayat Presensi Terakhir</span>
                    <div class="d-flex gap-1">
                        <a href="riwayat_absensi.php" class="btn btn-outline-primary btn-sm rounded-pill px-3">Lihat Semua</a>
                        <button type="button" class="btn btn-light btn-sm rounded-pill border px-2 d-md-none" data-bs-toggle="collapse" data-bs-target="#collapseRiwayatDash" aria-expanded="false">
                            Tampilkan
                        </button>
                    </div>
                </div>
                <div id="collapseRiwayatDash" class="collapse d-md-block">
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Tanggal</th>
                                    <th>Jadwal</th>
                                    <th>Masuk</th>
                                    <th>Pulang</th>
                                    <th>Status &amp; Berkas</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($q_riwayat_recent and mysqli_num_rows($q_riwayat_recent) > 0): ?>
                                    <?php while ($rw = mysqli_fetch_assoc($q_riwayat_recent)):
                                        $sk_rw = strtoupper(trim($rw['status_kerja'] ?? $rw['status'] ?? ''));
                                        $is_wfa_kosong_rw = (in_array($sk_rw, ['WFH', 'WFA'], true) && empty($rw['jam_masuk']));
                                        $jdw_rw = ($sk_rw === 'WFA') ? 'Work From Anywhere (WFA)' : (($sk_rw === 'WFH') ? 'Work From Home (WFH)' : ($rw['nama_jadwal'] ?: '-'));
                                        if ($is_wfa_kosong_rw) {
                                            $lbl_st_rw = ($rw['tanggal'] > $tanggal) ? ($sk_rw . ' (Terjadwal)') : (($rw['tanggal'] === $tanggal) ? ($sk_rw . ' (Belum Presensi)') : ($sk_rw . ' (Alpa)'));
                                            $cls_st_rw = ($rw['tanggal'] > $tanggal) ? 'bg-info-subtle text-primary border' : (($rw['tanggal'] === $tanggal) ? 'bg-primary' : 'bg-danger');
                                        } else {
                                            $lbl_st_rw = $rw['status_kerja'] ?? $rw['status'];
                                            $cls_st_rw = (($rw['status_waktu'] ?? '') == 'Terlambat') ? 'bg-danger' : 'bg-success';
                                        }
                                    ?>
                                        <tr>
                                            <td class="ps-3 fw-semibold"><?= date('d/m/Y', strtotime($rw['tanggal'])); ?></td>
                                            <td><small class="text-muted"><?= htmlspecialchars($jdw_rw); ?></small></td>
                                            <td><?= htmlspecialchars($rw['jam_masuk'] ?: '-'); ?></td>
                                            <td><?= htmlspecialchars($rw[$col_pulang] ?: '-'); ?></td>
                                            <td>
                                                <span class="badge <?= $cls_st_rw; ?>">
                                                    <?= htmlspecialchars($lbl_st_rw); ?>
                                                </span>
                                                <?php if (!empty($rw['file_dukung'])): ?>
                                                    <a href="../uploads/data_dukung/<?= urlencode($rw['file_dukung']); ?>" target="_blank" class="badge bg-primary text-decoration-none ms-1" title="Lihat Berkas Data Dukung">
                                                        <i class="bi bi-paperclip"></i> Berkas
                                                    </a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="5" class="text-center py-4 text-muted">Belum ada data riwayat absensi.</td>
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
</div>

<!-- Modal Ubah Password -->
<div id="modalUbahPassword" style="display:none; position:fixed; inset:0; background:rgba(0,0,0,0.5); z-index:9999; align-items:center; justify-content:center; padding:16px;">
    <div class="card border-0 shadow" style="width:100%; max-width:400px;">
        <div class="card-header bg-primary text-white fw-bold d-flex justify-content-between align-items-center">
            <span>Ubah Password</span>
            <button type="button" class="btn-close btn-close-white" onclick="document.getElementById('modalUbahPassword').style.display='none'"></button>
        </div>
        <form method="POST">
            <div class="card-body">
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Password Lama</label>
                    <div class="input-group">
                        <input type="password" name="password_lama" id="ubahPwLama" class="form-control" required>
                        <button type="button" class="btn btn-outline-secondary" onclick="toggleLihatPassword('ubahPwLama', this)" aria-label="Tampilkan atau sembunyikan password" title="Lihat/Sembunyikan Password">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Password Baru</label>
                    <div class="input-group">
                        <input type="password" name="password_baru" id="ubahPwBaru" class="form-control" minlength="8" oninput="cekAturanPasswordBaru()" required>
                        <button type="button" class="btn btn-outline-secondary" onclick="toggleLihatPassword('ubahPwBaru', this)" aria-label="Tampilkan atau sembunyikan password" title="Lihat/Sembunyikan Password">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                    <div class="mt-1 p-2 rounded-3 bg-light border" style="font-size: 11.5px; line-height: 1.5;">
                        <div class="fw-semibold text-dark mb-1">Syarat Password Baru:</div>
                        <div id="syaratPwLen" class="text-muted"><i class="bi bi-circle me-1"></i>Minimal 8 karakter</div>
                        <div id="syaratPwMix" class="text-muted"><i class="bi bi-circle me-1"></i>Kombinasi huruf dan angka (disarankan + simbol, mis. <code>Pktj@2026</code>)</div>
                        <div id="syaratPwNip" class="text-muted"><i class="bi bi-circle me-1"></i>Tidak sama dengan NIP</div>
                    </div>
                </div>
                <div class="mb-2">
                    <label class="form-label small fw-semibold">Konfirmasi Password Baru</label>
                    <div class="input-group">
                        <input type="password" name="konfirmasi_password" id="ubahPwKonf" class="form-control" minlength="8" required>
                        <button type="button" class="btn btn-outline-secondary" onclick="toggleLihatPassword('ubahPwKonf', this)" aria-label="Tampilkan atau sembunyikan password" title="Lihat/Sembunyikan Password">
                            <i class="bi bi-eye"></i>
                        </button>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white text-end">
                <button type="button" class="btn btn-light btn-sm" onclick="document.getElementById('modalUbahPassword').style.display='none'">Batal</button>
                <button type="submit" name="ubah_password" class="btn btn-primary btn-sm">Simpan</button>
            </div>
        </form>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function cekAturanPasswordBaru() {
    var pw = document.getElementById('ubahPwBaru')?.value || '';
    var nipSelf = <?= json_encode(trim($pegawai['nip'] ?? '')); ?>;
    var setItem = function(id, ok, txt) {
        var el = document.getElementById(id);
        if (!el) return;
        el.className = pw === '' ? 'text-muted' : (ok ? 'text-success fw-semibold' : 'text-danger');
        el.innerHTML = '<i class="bi ' + (pw === '' ? 'bi-circle' : (ok ? 'bi-check-circle-fill' : 'bi-x-circle-fill')) + ' me-1"></i>' + txt;
    };
    setItem('syaratPwLen', pw.length >= 8, 'Minimal 8 karakter');
    setItem('syaratPwMix', /[A-Za-z]/.test(pw) && /[0-9]/.test(pw), 'Kombinasi huruf dan angka (disarankan + simbol, mis. <code>Pktj@2026</code>)');
    setItem('syaratPwNip', nipSelf === '' || pw.trim().toLowerCase() !== nipSelf.toLowerCase(), 'Tidak sama dengan NIP');
}
function toggleLihatPassword(inputId, btn) {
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
(function() {
    var params = new URLSearchParams(window.location.search);
    if (params.get('ubah_password') === '1') {
        var m = document.getElementById('modalUbahPassword');
        if (m) m.style.display = 'flex';
        params.delete('ubah_password');
        var cleanUrl = window.location.pathname + (params.toString() ? '?' + params.toString() : '');
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, '', cleanUrl);
        }
    }
})();
</script>
<script>
(function() {
    try {
        var tok = localStorage.getItem('siap_dev_token') || '';
        if (!tok) {
            var arr = new Uint8Array(16);
            (window.crypto || window.msCrypto).getRandomValues(arr);
            tok = Array.from(arr, function(b) { return ('0' + b.toString(16)).slice(-2); }).join('');
            localStorage.setItem('siap_dev_token', tok);
        }
        document.cookie = 'siap_dev_token=' + encodeURIComponent(tok) + '; path=/; max-age=31536000; SameSite=Lax';
        var el = document.getElementById('harianDeviceToken');
        if (el) el.value = tok;
    } catch (e) {}
})();
</script>
<script>
window.FOTO_WAJAH_MASTER_URL = <?= json_encode($sudah_daftar_wajah ? ('../assets/uploads/wajah_master/' . $pegawai['foto_wajah_master']) : ''); ?>;
</script>
<script src="https://cdn.jsdelivr.net/npm/@vladmandic/face-api@1.7.13/dist/face-api.js"></script>
<script src="scan_muka.js?v=<?= @filemtime(__DIR__ . '/scan_muka.js') ?: 4; ?>"></script>
<script>
// Jam Realtime
setInterval(() => {
    const el = document.getElementById('jam_realtime');
    if (el) {
        const now = new Date();
        el.textContent = now.toTimeString().split(' ')[0];
    }
}, 1000);

// Hitung Jarak GPS (Haversine)
function hitungJarakJS(lat1, lon1, lat2, lon2) {
    const R = 6371000;
    const dLat = (lat2 - lat1) * Math.PI / 180;
    const dLon = (lon2 - lon1) * Math.PI / 180;
    const a = Math.sin(dLat / 2) * Math.sin(dLat / 2) +
              Math.cos(lat1 * Math.PI / 180) * Math.cos(lat2 * Math.PI / 180) *
              Math.sin(dLon / 2) * Math.sin(dLon / 2);
    return Math.round(R * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a))));
}

function cekJarakGPS() {
    const lat = parseFloat(document.getElementById('lat_user')?.value || 0);
    const lng = parseFloat(document.getElementById('lng_user')?.value || 0);
    const akr = parseFloat(document.getElementById('akurasi_gps')?.value || 0);
    const sel = document.getElementById('id_lokasi');
    const info = document.getElementById('info_jarak');
    if (!sel || !info) return;

    const opt = sel.options[sel.selectedIndex];
    if (!opt) return;
    const lk = parseFloat(opt.getAttribute('data-lat') || 0);
    const lg = parseFloat(opt.getAttribute('data-lng') || 0);
    const rad = parseInt(opt.getAttribute('data-rad') || 100, 10);

    if (lat === 0 || lng === 0) {
        info.innerHTML = 'Menunggu koordinat GPS perangkat...';
        return;
    }
    const jarak = hitungJarakJS(lat, lng, lk, lg);
    const akrTxt = (akr > 0) ? ` <span class="text-muted fw-normal">(Akurasi GPS: ±${Math.round(akr)} m)</span>` : '';
    let html = (jarak <= rad)
        ? `<span class="text-success fw-bold">Jarak Anda: ${jarak} m (Dalam Radius ${rad} m)</span>${akrTxt}`
        : `<span class="text-danger fw-bold">Jarak Anda: ${jarak} m (Di luar radius ${rad} m)</span>${akrTxt}`;
    if (jarak > rad) {
        const mapsUrl = `https://www.google.com/maps?q=${encodeURIComponent(lat.toFixed(6) + ',' + lng.toFixed(6))}`;
        const infoAkr = (akr >= 50)
            ? `Sinyal GPS HP belum presisi (<b>±${Math.round(akr)} m</b>). `
            : '';
        html += `<div class="mt-2 p-2 rounded-3 bg-warning-subtle border border-warning-subtle text-dark" style="font-size:11.5px; line-height:1.45;">
            <div class="fw-bold text-warning-emphasis mb-1"><i class="bi bi-exclamation-triangle-fill me-1"></i>Tips Jika Anda Sudah di Area Kampus:</div>
            <div>${infoAkr}1) <b>Jangan buka dari WhatsApp</b> — klik titik tiga (<b>⋮</b>) kanan atas lalu pilih <b>Buka di Chrome</b>.</div>
            <div>2) Pastikan izin lokasi Chrome memakai <b>Lokasi Tepat (Precise)</b>, bukan <i>Perkiraan</i>.</div>
            <div>3) Jika di dalam gedung tertutup, buka <b>Google Maps</b> 5 detik atau mendekat ke jendela/pintu, lalu klik <b>Refresh GPS</b>.</div>
            <div class="mt-1"><a href="${mapsUrl}" target="_blank" rel="noopener noreferrer" class="fw-semibold text-primary text-decoration-none"><i class="bi bi-geo-alt-fill me-1"></i>Cek Posisi GPS HP di Google Maps &rarr;</a></div>
        </div>`;
    }
    info.innerHTML = html;
}

let gpsWatchId = null;
let gpsBestAcc = Infinity;
let gpsStopTimer = null;

function hentikanWatchGPS() {
    if (gpsWatchId !== null && navigator.geolocation) {
        navigator.geolocation.clearWatch(gpsWatchId);
        gpsWatchId = null;
    }
    if (gpsStopTimer !== null) {
        clearTimeout(gpsStopTimer);
        gpsStopTimer = null;
    }
}

function ambilGPS() {
    const st = document.getElementById('status_gps');
    if (!navigator.geolocation) {
        if (st) { st.textContent = 'Browser tidak mendukung GPS'; st.className = 'text-danger'; }
        return;
    }
    hentikanWatchGPS();
    gpsBestAcc = Infinity;
    if (st) { st.textContent = 'Mengunci GPS presisi...'; st.className = 'text-warning'; }

    gpsWatchId = navigator.geolocation.watchPosition(
        (pos) => {
            const acc = (typeof pos.coords.accuracy === 'number') ? pos.coords.accuracy : 9999;
            // Ambil pembacaan pertama atau yang akurasinya lebih presisi
            if (acc <= gpsBestAcc || gpsBestAcc === Infinity) {
                gpsBestAcc = acc;
                document.getElementById('lat_user').value = pos.coords.latitude;
                document.getElementById('lng_user').value = pos.coords.longitude;
                var akInp = document.getElementById('akurasi_gps');
                if (akInp && typeof pos.coords.accuracy === 'number') {
                    akInp.value = pos.coords.accuracy.toFixed(2);
                }
                if (st) {
                    st.textContent = (acc <= 100) ? 'GPS Aktif (Presisi)' : 'GPS Aktif (Akurasi Lemah)';
                    st.className = (acc <= 100) ? 'text-success' : 'text-warning';
                }
                cekJarakGPS();
            }
            if (acc <= 25) {
                hentikanWatchGPS();
            }
        },
        () => {
            hentikanWatchGPS();
            if (gpsBestAcc === Infinity && st) {
                st.textContent = 'Izin GPS ditolak / tidak aktif';
                st.className = 'text-danger';
            }
        },
        { enableHighAccuracy: true, maximumAge: 0, timeout: 12000 }
    );

    // Hentikan watch otomatis setelah 10 detik agar hemat baterai
    gpsStopTimer = setTimeout(() => {
        hentikanWatchGPS();
        if (gpsBestAcc < Infinity && st && gpsBestAcc <= 100) {
            st.textContent = 'GPS Aktif';
            st.className = 'text-success';
        }
    }, 10000);
}

// Atur tampilan form berdasarkan Status Kehadiran (WFO, WFH, WFA, Dinas Luar, Dinas Dalam, Izin, Sakit, Cuti)
function aturTampilanStatus() {
    const sel = document.getElementById('status_kerja');
    if (!sel) return;
    const val = sel.value;

    const blokRentang = document.getElementById('blok_rentang_tanggal');
    const blokAcak    = document.getElementById('blok_tanggal_acak');
    const tglMulai    = document.getElementById('tanggal_mulai');
    const tglSelesai  = document.getElementById('tanggal_selesai');
    const blokLokasi  = document.getElementById('blok_lokasi');
    const blokJadwal  = document.getElementById('blok_jadwal_kerja');
    const jkAutoId    = document.getElementById('id_jam_kerja_auto');
    const jkAutoTeks  = document.getElementById('jadwal_kerja_teks');
    const blokKamera  = document.getElementById('blok_kamera_masuk');
    const blokDukung  = document.getElementById('blok_data_dukung');
    const inputDukung = document.getElementById('file_dukung');
    const panduanEl   = document.getElementById('panduan_data_dukung');
    const ketEl       = document.getElementById('keterangan_absen');
    const btnSubmit   = document.getElementById('btn_submit_absen');

    const statusWajibDukung = ['Cuti', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'WFH', 'WFA', 'Sakit'];
    const isWfhWfa     = (val === 'WFH' || val === 'WFA');
    const perluLokasi  = (val === 'WFO');
    const perluKamera  = (val === 'WFO');
    const perluDukung  = statusWajibDukung.includes(val);
    const perluRentang = (val !== 'WFO' && !isWfhWfa);

    if (blokRentang) {
        blokRentang.classList.toggle('d-none', !perluRentang);
        if (tglMulai) tglMulai.required = perluRentang;
        if (tglSelesai) tglSelesai.required = perluRentang;
    }
    if (blokAcak) {
        blokAcak.classList.toggle('d-none', !isWfhWfa);
    }

    if (blokLokasi) blokLokasi.classList.toggle('d-none', !perluLokasi);
    if (blokJadwal) {
        const perluJadwal = (val === 'WFO' || isWfhWfa);
        blokJadwal.classList.toggle('d-none', !perluJadwal);
        if (jkAutoId && jkAutoTeks) {
            jkAutoId.value = isWfhWfa ? <?= (int)($jk_wfa_id ?? 0); ?> : <?= (int)($jk_wfo_id ?? 0); ?>;
            jkAutoTeks.value = isWfhWfa ? <?= json_encode($jk_wfa_lbl ?? ''); ?> : <?= json_encode($jk_wfo_lbl ?? ''); ?>;
        }
    }
    if (blokKamera) blokKamera.classList.toggle('d-none', !perluKamera);

    if (blokDukung && inputDukung) {
        blokDukung.classList.toggle('d-none', !perluDukung);
        inputDukung.required = perluDukung;
        if (!perluDukung) {
            inputDukung.value = '';
        }
    }

    if (ketEl) {
        ketEl.required = perluDukung;
    }

    const infoRentangEl = document.getElementById('info_rentang_tanggal');
    if (infoRentangEl) {
        if (val === 'WFH' || val === 'WFA') {
            infoRentangEl.innerHTML = 'Setelah pengajuan disetujui Admin, Anda tetap wajib melakukan <b>Absen Masuk &amp; Pulang</b> harian (kamera wajah + GPS) pada tanggal tersebut.';
        } else {
            infoRentangEl.innerHTML = 'Seluruh hari kerja dalam rentang tanggal ini otomatis masuk ke <b>Rekap Absensi</b> tanpa perlu absen harian ulang.';
        }
    }

    if (btnSubmit) {
        if (val === 'WFO') {
            btnSubmit.innerHTML = '<i class="bi bi-check2-circle me-1"></i>Kirim Absensi Masuk';
            const fwMasuk = document.getElementById('foto_wajah_masuk');
            btnSubmit.disabled = !(fwMasuk && fwMasuk.value !== '');
        } else if (val === 'WFH' || val === 'WFA') {
            btnSubmit.disabled = false;
            btnSubmit.innerHTML = '<i class="bi bi-calendar-check me-1"></i>Ajukan Izin ' + val + ' (Menunggu ACC Admin)';
        } else {
            btnSubmit.disabled = false;
            btnSubmit.innerHTML = '<i class="bi bi-calendar-check me-1"></i>Ajukan ' + val + ' (Otomatis Masuk Rekap)';
        }
    }

    const panduanMap = {
        'Cuti': 'Wajib melampirkan Form / Surat Permohonan Cuti (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).',
        'Dinas Luar': 'Wajib melampirkan Surat Tugas / Undangan Dinas Luar (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).',
        'Dinas Dalam': 'Wajib melampirkan Surat Tugas / Disposisi Dinas Dalam (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).',
        'Izin': 'Wajib melampirkan Surat Permohonan Izin yang disetujui atasan (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).',
        'WFH': 'Wajib melampirkan Surat Tugas / Persetujuan WFH / Rencana Output Kerja (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).',
        'WFA': 'Wajib melampirkan Surat Tugas / Persetujuan WFA / Disposisi Pimpinan (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).',
        'Sakit': 'Wajib melampirkan Surat Keterangan Dokter / Bukti Berobat (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).'
    };
    if (panduanEl) {
        panduanEl.textContent = panduanMap[val] || 'Wajib melampirkan berkas data dukung (PDF, JPG, JPEG, atau PNG • Maks. 5 MB).';
    }
}

const setTglAcak = new Set(['<?= $tanggal; ?>']);
function renderTanggalAcak() {
    const arr = Array.from(setTglAcak).sort();
    const inp = document.getElementById('tanggal_acak_list');
    const box = document.getElementById('chip_tanggal_acak');
    const cnt = document.getElementById('jml_tgl_acak');
    if (inp) inp.value = arr.join(',');
    if (cnt) cnt.textContent = arr.length;

    document.querySelectorAll('.btn-tgl-acak').forEach(btn => {
        const t = btn.getAttribute('data-tgl');
        const aktif = setTglAcak.has(t);
        btn.classList.toggle('btn-primary', aktif);
        btn.classList.toggle('btn-outline-primary', !aktif);
    });

    if (box) {
        if (arr.length === 0) {
            box.innerHTML = '<span class="text-danger" style="font-size:11.5px;">Pilih minimal 1 tanggal di atas.</span>';
        } else {
            box.innerHTML = arr.map(t => {
                const p = t.split('-');
                const lbl = p[2] + '/' + p[1] + '/' + p[0];
                return `<span class="badge rounded-pill bg-primary d-inline-flex align-items-center gap-1 py-1 px-2">${lbl} <button type="button" class="btn-close btn-close-white" style="font-size:8px;" onclick="toggleTanggalAcak('${t}')"></button></span>`;
            }).join('');
        }
    }
}
function toggleTanggalAcak(tgl) {
    if (!tgl) return;
    if (setTglAcak.has(tgl)) setTglAcak.delete(tgl);
    else setTglAcak.add(tgl);
    renderTanggalAcak();
}
function tambahTanggalAcakDariPicker() {
    const pk = document.getElementById('picker_tgl_acak');
    if (!pk || !pk.value) return;
    setTglAcak.add(pk.value);
    renderTanggalAcak();
}

document.addEventListener('DOMContentLoaded', () => {
    renderTanggalAcak();
    aturTampilanStatus();
    const tglM = document.getElementById('tanggal_mulai');
    const tglS = document.getElementById('tanggal_selesai');
    if (tglM && tglS) {
        tglM.addEventListener('change', () => {
            if (tglS.value < tglM.value) {
                tglS.value = tglM.value;
            }
            tglS.min = tglM.value;
        });
    }
    if (document.getElementById('status_gps')) ambilGPS();
    if (typeof mulaiKameraScan === 'function') {
        if (document.getElementById('video_master')) mulaiKameraScan('master');
        if (document.getElementById('video_masuk')) mulaiKameraScan('masuk');
        if (document.getElementById('video_pulang')) mulaiKameraScan('pulang');
    }
});
</script>
</body>
</html>