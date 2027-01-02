<?php
session_start();
if (empty($_SESSION['status']) || $_SESSION['status'] !== 'login' || empty($_SESSION['id_pegawai'])) {
    if (!empty($_GET['qr_token'])) {
        $qs_apel = ['qr_token' => preg_replace('/[^a-zA-Z0-9]/', '', (string)$_GET['qr_token'])];
        if (!empty($_GET['qr_id'])) {
            $qs_apel['qr_id'] = (int)$_GET['qr_id'];
        }
        $_SESSION['redirect_apel_qr'] = '../Pegawai/apel_upacara.php?' . http_build_query($qs_apel);
    }
    header("Location: ../auth/login.php");
    exit;
}

include '../config/koneksi.php';
include '../config/handler_data_dukung.php';
include '../config/apel_upacara_helper.php';
include '../config/keamanan_absensi.php';

date_default_timezone_set('Asia/Jakarta');

$id_pegawai = (int) ($_SESSION['id_pegawai'] ?? 0);
$q_peg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan WHERE p.id_pegawai='$id_pegawai' LIMIT 1");
$pegawai = ($q_peg && mysqli_num_rows($q_peg) > 0) ? mysqli_fetch_assoc($q_peg) : [];
$is_tubel = ((int)($pegawai['is_tugas_belajar'] ?? 0) === 1);

$set_au            = getPengaturanApelUpacara($koneksi);
$metode_global     = $set_au['metode_absen'];
$wajib_data_dukung = $set_au['wajib_data_dukung'];
$jam_buka_web      = $set_au['jam_buka_web'];
$wajib_lokasi_web  = $set_au['wajib_lokasi_web'];
$id_lokasi_wajib   = (int)($set_au['id_lokasi_wajib'] ?? 0);
$set_keamanan_au   = getPengaturanKeamananAbsen($koneksi);

$periode = $_GET['periode'] ?? ($_POST['periode'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $periode)) {
    $periode = date('Y-m');
}
$periode_esc      = mysqli_real_escape_string($koneksi, $periode);
$tanggal_hari_ini = date('Y-m-d');
$jam_sekarang     = date('H:i:s');

function hitungJarakApelMeter($lat1, $lon1, $lat2, $lon2) {
    $earth = 6371000;
    $dLat  = deg2rad($lat2 - $lat1);
    $dLon  = deg2rad($lon2 - $lon1);
    $a     = sin($dLat / 2) * sin($dLat / 2) + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) * sin($dLon / 2);
    return round($earth * (2 * atan2(sqrt($a), sqrt(1 - $a))));
}

function simpanFotoLiveApel($base64, $id_pegawai, $fileKey = 'foto_live_apel_file') {
    $folder = dirname(__DIR__) . '/uploads/data_dukung/';
    if (!is_dir($folder)) @mkdir($folder, 0755, true);
    $nama = 'apel_live_' . (int)$id_pegawai . '_' . date('YmdHis') . '.jpg';

    // Prioritas 1: File JPEG biner via multipart/form-data (aman dari blokir ModSecurity cPanel)
    if (!empty($_FILES[$fileKey]['tmp_name']) && ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $tmp = $_FILES[$fileKey]['tmp_name'];
        if (@getimagesize($tmp) !== false && @move_uploaded_file($tmp, $folder . $nama)) {
            @chmod($folder . $nama, 0644);
            return $nama;
        }
    }

    // Prioritas 2: Fallback base64 (dengan atau tanpa prefix data:image/...)
    if (empty($base64) || $base64 === 'FILE_UPLOADED') return '';
    if (strpos($base64, ',') !== false) {
        $parts = explode(',', $base64, 2);
        $raw = $parts[1] ?? '';
    } else {
        $raw = $base64;
    }
    $bin = base64_decode($raw, true);
    if ($bin === false || strlen($bin) > 5 * 1024 * 1024) return '';
    if (function_exists('getimagesizefromstring')) {
        $inf_ap = @getimagesizefromstring($bin);
        if ($inf_ap === false || !in_array((int)($inf_ap[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return '';
        }
    }
    if (@file_put_contents($folder . $nama, $bin)) {
        @chmod($folder . $nama, 0644);
        return $nama;
    }
    return '';
}

// Ambil daftar lokasi kampus untuk validasi GPS & WiFi
$kolom_lok_db = [];
$q_cl = mysqli_query($koneksi, "SHOW COLUMNS FROM lokasi_absen");
if ($q_cl) {
    while ($cl = mysqli_fetch_assoc($q_cl)) $kolom_lok_db[] = $cl['Field'];
}
$lok_col_id   = in_array('id_lokasi', $kolom_lok_db) ? 'id_lokasi' : ($kolom_lok_db[0] ?? 'id_lokasi');
$lok_col_nama = in_array('nama_lokasi', $kolom_lok_db) ? 'nama_lokasi' : 'nama';
$lok_col_lat  = in_array('latitude', $kolom_lok_db) ? 'latitude' : 'lat';
$lok_col_lng  = in_array('longitude', $kolom_lok_db) ? 'longitude' : 'lng';
$lok_col_rad  = in_array('radius', $kolom_lok_db) ? 'radius' : 'radius_meter';

$list_lokasi_au = [];
$lokasi_by_id   = [];
$q_lok_au = mysqli_query($koneksi, "SELECT * FROM lokasi_absen ORDER BY `$lok_col_id` ASC");
if ($q_lok_au) {
    while ($rl = mysqli_fetch_assoc($q_lok_au)) {
        $lid = (int)$rl[$lok_col_id];
        $item_l = [
            'id'      => $lid,
            'nama'    => $rl[$lok_col_nama] ?? 'Kampus',
            'lat'     => (float)($rl[$lok_col_lat] ?? 0),
            'lng'     => (float)($rl[$lok_col_lng] ?? 0),
            'radius'  => (int)($rl[$lok_col_rad] ?? 100),
            'ip_wifi' => trim($rl['ip_wifi'] ?? '')
        ];
        $list_lokasi_au[]    = $item_l;
        $lokasi_by_id[$lid]  = $item_l;
    }
}

$pesan_sukses = '';
$pesan_error  = '';
if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'ok') {
        $pesan_sukses = "Absensi & data dukung Apel/Upacara berhasil dikirim dan langsung tersambung ke Rekap Apel & Upacara.";
    } elseif ($_GET['msg'] === 'ok_sanggah') {
        $pesan_sukses = "Pengajuan sanggah Apel/Upacara berhasil dikirim dan sedang menunggu verifikasi Admin.";
    } elseif ($_GET['msg'] === 'err_mode') {
        $pesan_error = "Metode absen pada jadwal ini menggunakan Mesin Finger, sehingga absen via Web dinonaktifkan oleh Admin.";
    }
}

// Proses Ajukan Sanggah Apel / Upacara (Jika Kendala, Lewat Batas Jam, atau Lupa Absen)
if (isset($_POST['ajukan_sanggah_au'])) {
    $id_jadwal_sg  = (int) ($_POST['id_jadwal_sanggah'] ?? 0);
    $jenis_kendala = trim($_POST['jenis_kendala'] ?? 'Lupa Absen');
    $status_usulan = ($_POST['status_usulan'] ?? 'Hadir') === 'Izin/Tugas' ? 'Izin/Tugas' : 'Hadir';
    $alasan_sg     = trim($_POST['alasan_sanggah'] ?? '');

    $q_jsg = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE id_jadwal='$id_jadwal_sg' LIMIT 1");
    if (!$q_jsg || mysqli_num_rows($q_jsg) === 0) {
        $pesan_error = "Jadwal Apel/Upacara yang disanggah tidak ditemukan.";
    } elseif ($alasan_sg === '') {
        $pesan_error = "Alasan kendala / sanggah wajib diisi.";
    } else {
        $q_dup = mysqli_query($koneksi, "SELECT id_sanggah_au FROM sanggah_apel_upacara WHERE id_jadwal='$id_jadwal_sg' AND id_pegawai='$id_pegawai' AND status='Menunggu' LIMIT 1");
        if ($q_dup && mysqli_num_rows($q_dup) > 0) {
            $pesan_error = "Anda sudah memiliki pengajuan sanggah yang masih Menunggu verifikasi untuk jadwal ini.";
        } else {
            $file_sg = '';
            $ada_file_sg = (isset($_FILES['file_dukung_sanggah']) && $_FILES['file_dukung_sanggah']['error'] !== UPLOAD_ERR_NO_FILE);
            if ($ada_file_sg) {
                $up_sg = prosesUploadDataDukung('file_dukung_sanggah', $id_pegawai, 'sanggah_apel');
                if (!$up_sg['status']) {
                    $pesan_error = $up_sg['pesan'];
                } else {
                    $file_sg = $up_sg['file'];
                }
            } else {
                $pesan_error = "Bukti pendukung sanggah wajib diunggah (foto kehadiran, tangkapan layar kendala, atau surat tugas).";
            }

            if ($pesan_error === '') {
                $jk_esc   = mysqli_real_escape_string($koneksi, $jenis_kendala);
                $su_esc   = mysqli_real_escape_string($koneksi, $status_usulan);
                $al_esc   = mysqli_real_escape_string($koneksi, $alasan_sg);
                $fl_esc   = mysqli_real_escape_string($koneksi, $file_sg);

                mysqli_query($koneksi, "INSERT INTO sanggah_apel_upacara
                    (id_jadwal, id_pegawai, jenis_kendala, status_usulan, alasan, file_dukung, status)
                    VALUES
                    ('$id_jadwal_sg', '$id_pegawai', '$jk_esc', '$su_esc', '$al_esc', '$fl_esc', 'Menunggu')");

                header("Location: apel_upacara.php?periode=" . urlencode($periode) . "&msg=ok_sanggah");
                exit;
            }
        }
    }
}

// Proses Submit Absen Web Apel & Upacara (Hybrid Cerdas: Live Camera + GPS/WiFi untuk Hadir, File Upload untuk Izin/Tugas)
if (isset($_POST['simpan_absen_apel'])) {
    $id_jadwal_post = (int) ($_POST['id_jadwal'] ?? 0);
    $st_post        = ($_POST['status_kehadiran'] ?? 'Hadir') === 'Izin/Tugas' ? 'Izin/Tugas' : 'Hadir';
    $cat_post       = trim($_POST['catatan'] ?? '');
    $id_lok_post    = (int) ($_POST['id_lokasi'] ?? 0);
    $lat_post       = (float) ($_POST['lat_user'] ?? 0);
    $lng_post       = (float) ($_POST['lng_user'] ?? 0);
    $foto_live_b64  = $_POST['foto_live_apel'] ?? '';
    $qr_token_post  = trim($_POST['qr_token_apel'] ?? '');
    $qr_valid_post  = ($qr_token_post !== '' && validasiTokenQrJadwal($koneksi, $id_jadwal_post, $qr_token_post));

    $q_jcek = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE id_jadwal='$id_jadwal_post' LIMIT 1");
    if (!$q_jcek || mysqli_num_rows($q_jcek) === 0) {
        $pesan_error = "Jadwal Apel/Upacara tidak ditemukan.";
    } else {
        $jad_row      = mysqli_fetch_assoc($q_jcek);
        $mode_efektif = getMetodeJadwalEfektif($jad_row, $metode_global);
        $batas_jad    = !empty($jad_row['batas_jam_finger']) ? $jad_row['batas_jam_finger'] : '08:15:00';
        $is_jad_online = ((int)($jad_row['is_online'] ?? 0) === 1);
        $wajib_lok_efektif = ($wajib_lokasi_web === 1 && !$is_jad_online);

        if ($mode_efektif === 'Finger') {
            header("Location: apel_upacara.php?periode=" . urlencode($periode) . "&msg=err_mode");
            exit;
        }

        $q_old_log = mysqli_query($koneksi, "SELECT file_dukung FROM log_apel_upacara_pegawai WHERE id_jadwal='$id_jadwal_post' AND id_pegawai='$id_pegawai' LIMIT 1");
        $old_file  = ($q_old_log && mysqli_num_rows($q_old_log) > 0) ? (mysqli_fetch_assoc($q_old_log)['file_dukung'] ?? '') : '';
        $file_final = $old_file;

        if ($st_post === 'Hadir') {
            if (($pegawai['status_verif_wajah'] ?? 'Belum') !== 'Disetujui') {
                $pesan_error = "Registrasi wajah Anda belum disetujui oleh Admin. Silakan tunggu verifikasi Admin di halaman Beranda sebelum absen Apel/Upacara.";
            } elseif (!$qr_valid_post) {
                $pesan_error = "Absen <b>Hadir</b> Apel/Upacara wajib melalui <b>Scan QR Code</b> yang ditampilkan Admin di lokasi pelaksanaan.";
            }
            // 1. Validasi jendela waktu pelaksanaan apel
            elseif ($jad_row['tanggal'] !== $tanggal_hari_ini) {
                $pesan_error = "Absen Hadir Web hanya dapat dilakukan pada tanggal pelaksanaan (" . date('d/m/Y', strtotime($jad_row['tanggal'])) . "). Untuk tanggal lain silakan ajukan melalui <b>Sanggah Apel &amp; Upacara</b>.";
            } elseif ($jam_sekarang < $jam_buka_web || $jam_sekarang > $batas_jad) {
                $pesan_error = "Absen Hadir Web hanya dibuka pukul <b>" . substr($jam_buka_web, 0, 5) . " – " . substr($batas_jad, 0, 5) . "</b>. Jika melewati batas waktu, silakan ajukan melalui menu <b>Sanggah Apel &amp; Upacara</b>.";
            }

            // 2. Validasi Lokasi Kampus (GPS Radius otomatis dilewati jika jadwal Apel Online / Zoom)
            if ($pesan_error === '' && $wajib_lok_efektif && !empty($lokasi_by_id)) {
                if ($id_lokasi_wajib > 0 && isset($lokasi_by_id[$id_lokasi_wajib]) && $id_lok_post !== $id_lokasi_wajib) {
                    $pesan_error = "Admin menentukan lokasi absen Apel/Upacara hanya di <b>" . htmlspecialchars($lokasi_by_id[$id_lokasi_wajib]['nama']) . "</b>.";
                } elseif (!isset($lokasi_by_id[$id_lok_post])) {
                    $pesan_error = "Pilih titik lokasi kampus pelaksanaan apel terlebih dahulu.";
                } else {
                    $lok_sel = $lokasi_by_id[$id_lok_post];
                    if ($pesan_error === '' && $lok_sel['lat'] != 0 && $lok_sel['lng'] != 0) {
                        if ($lat_post == 0 || $lng_post == 0) {
                            $pesan_error = "Koordinat GPS belum terbaca! Aktifkan izin lokasi lalu klik <b>Refresh GPS</b>.";
                        } else {
                            $jrk_m = hitungJarakApelMeter($lat_post, $lng_post, $lok_sel['lat'], $lok_sel['lng']);
                            if ($jrk_m > $lok_sel['radius']) {
                                $pesan_error = "Jarak Anda <b>{$jrk_m} m</b> dari " . htmlspecialchars($lok_sel['nama']) . " (Maksimal radius: <b>{$lok_sel['radius']} m</b>).";
                            }
                        }
                    }
                }
            }

            // 2b. Validasi Anti-Titip Absen sesuai batas maksimal akun per perangkat di Pengaturan Keamanan
            $dev_raw  = trim($_POST['device_token_apel'] ?? ($_COOKIE['siap_dev_token'] ?? ''));
            $dev_hash = hash('sha256', ($dev_raw !== '' ? $dev_raw : getClientIPAbsen()) . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
            $dev_hash_esc = mysqli_real_escape_string($koneksi, $dev_hash);
            $maks_dev_au  = (int)($set_keamanan_au['maks_akun_per_perangkat'] ?? 2);
            if ($pesan_error === '' && $maks_dev_au > 0) {
                $q_cek_dev = @mysqli_query($koneksi, "SELECT COUNT(DISTINCT l.id_pegawai) AS jml_lain,
                                                             GROUP_CONCAT(DISTINCT p.nama SEPARATOR ', ') AS daftar_nama
                                                      FROM log_apel_upacara_pegawai l
                                                      INNER JOIN pegawai p ON l.id_pegawai = p.id_pegawai
                                                      WHERE l.id_jadwal='$id_jadwal_post' AND l.device_hash='$dev_hash_esc'
                                                        AND l.id_pegawai != '$id_pegawai' AND l.status_kehadiran='Hadir'");
                if ($q_cek_dev && $r_dev = mysqli_fetch_assoc($q_cek_dev)) {
                    if ((int)$r_dev['jml_lain'] >= $maks_dev_au) {
                        $pesan_error = "Perangkat ini sudah mencapai batas maksimal ({$maks_dev_au} akun) pada jadwal ini karena telah dipakai oleh <b>" . htmlspecialchars($r_dev['daftar_nama'] ?? '-') . "</b>.";
                    }
                }
            }

            // 3. Wajib Foto Kamera Langsung (atau Screenshot Zoom jika Apel Online & kamera HP sedang dipakai Zoom)
            if ($pesan_error === '') {
                $nama_live = simpanFotoLiveApel($foto_live_b64, $id_pegawai);
                if ($nama_live === '' && $is_jad_online && isset($_FILES['foto_screenshot_zoom']) && $_FILES['foto_screenshot_zoom']['error'] === UPLOAD_ERR_OK) {
                    $up_zm = prosesUploadDataDukung('foto_screenshot_zoom', $id_pegawai, 'apel_zoom');
                    if ($up_zm['status']) {
                        $nama_live = $up_zm['file'];
                    } else {
                        $pesan_error = $up_zm['pesan'];
                    }
                }
                if ($pesan_error === '') {
                    if ($nama_live !== '') {
                        $file_final = $nama_live;
                    } elseif (trim($old_file) === '') {
                        $pesan_error = $is_jad_online
                            ? "Ambil foto kamera atau unggah <b>Screenshot layar Zoom</b> terlebih dahulu sebagai bukti mengikuti Apel Online."
                            : "Ambil foto langsung melalui kamera terlebih dahulu (klik tombol <b>Ambil Foto Langsung</b>).";
                    }
                }
            }
        } else {
            // Mode Izin/Tugas: upload surat tugas / bukti izin
            $ada_file_baru = (isset($_FILES['file_dukung']) && $_FILES['file_dukung']['error'] !== UPLOAD_ERR_NO_FILE);
            if ($ada_file_baru) {
                $up = prosesUploadDataDukung('file_dukung', $id_pegawai, 'apel_upacara');
                if (!$up['status']) {
                    $pesan_error = $up['pesan'];
                } else {
                    $file_final = $up['file'];
                }
            } elseif ($wajib_data_dukung === 1 && trim($old_file) === '') {
                $pesan_error = "Surat tugas / bukti izin wajib diunggah (JPG, PNG, atau PDF).";
            }
        }

        if ($pesan_error === '') {
            $st_esc   = mysqli_real_escape_string($koneksi, $st_post);
            $lok_tag  = ($st_post === 'Hadir')
                ? ($is_jad_online ? ' [Apel Online / Zoom]' : (isset($lokasi_by_id[$id_lok_post]) ? ' [' . $lokasi_by_id[$id_lok_post]['nama'] . ']' : ''))
                : '';
            $qr_tag   = ($st_post === 'Hadir' && $qr_valid_post) ? ' [QR Dinamis]' : '';
            $cat_def  = ($st_post === 'Hadir') ? ('Absen Apel Live Web' . $lok_tag . $qr_tag) : 'Izin/Tugas Web';
            $cat_esc  = mysqli_real_escape_string($koneksi, $cat_post !== '' ? ($cat_post . $lok_tag . $qr_tag) : $cat_def);
            $file_esc = mysqli_real_escape_string($koneksi, $file_final);
            $jam_now  = date('Y-m-d H:i:s');
            $sv_auto  = ($st_post === 'Hadir' && $qr_valid_post) ? 'Disetujui' : 'Menunggu';
            $dev_save = ($st_post === 'Hadir' && isset($dev_hash_esc)) ? "'$dev_hash_esc'" : "NULL";

            mysqli_query($koneksi, "INSERT INTO log_apel_upacara_pegawai
                (id_jadwal, id_pegawai, status_kehadiran, catatan, metode_absen, jam_absen_web, file_dukung, status_verif, device_hash)
                VALUES
                ('$id_jadwal_post', '$id_pegawai', '$st_esc', '$cat_esc', 'Web', '$jam_now', '$file_esc', '$sv_auto', $dev_save)
                ON DUPLICATE KEY UPDATE
                    status_kehadiran='$st_esc',
                    catatan='$cat_esc',
                    metode_absen='Web',
                    device_hash=$dev_save,
                    jam_absen_web='$jam_now',
                    file_dukung='$file_esc',
                    status_verif='$sv_auto'");

            sinkronApelPegawaiKeRemunerasi($koneksi, $id_pegawai, $jad_row['periode'] ?: $periode, $metode_global);
            header("Location: apel_upacara.php?periode=" . urlencode($periode) . "&msg=ok");
            exit;
        }
    }
}

// Ambil Jadwal Periode Terpilih
$jadwal_list = [];
$q_jad = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$periode_esc' ORDER BY tanggal ASC, id_jadwal ASC");
if ($q_jad) {
    while ($rj = mysqli_fetch_assoc($q_jad)) {
        $jadwal_list[] = $rj;
    }
}

// Daftar jadwal untuk Form Sanggah: utamakan periode terpilih, jika kosong tampilkan jadwal 60 hari terakhir
$jadwal_sanggah_opts = $jadwal_list;
$sanggah_dari_periode_lain = false;
if (empty($jadwal_sanggah_opts)) {
    $q_jad_rec = @mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE tanggal >= DATE_SUB('$tanggal_hari_ini', INTERVAL 60 DAY) ORDER BY tanggal DESC, id_jadwal DESC LIMIT 15");
    if ($q_jad_rec) {
        while ($rjr = mysqli_fetch_assoc($q_jad_rec)) {
            $jadwal_sanggah_opts[] = $rjr;
        }
        if (!empty($jadwal_sanggah_opts)) {
            $sanggah_dari_periode_lain = true;
        }
    }
}

// Cek jadwal Libur Shift pegawai pada tanggal-tanggal tersebut
$map_libur_shift_pgw = [];
$q_ls1 = @mysqli_query($koneksi, "SELECT tanggal FROM jadwal_shift_pegawai WHERE id_pegawai='$id_pegawai' AND is_libur=1 AND tanggal LIKE '$periode_esc%'");
if ($q_ls1) {
    while ($rls1 = mysqli_fetch_assoc($q_ls1)) $map_libur_shift_pgw[$rls1['tanggal']] = true;
}
$q_ls2 = @mysqli_query($koneksi, "SELECT tanggal FROM jadwal_libur_shift WHERE id_pegawai='$id_pegawai' AND tanggal LIKE '$periode_esc%'");
if ($q_ls2) {
    while ($rls2 = mysqli_fetch_assoc($q_ls2)) $map_libur_shift_pgw[$rls2['tanggal']] = true;
}

// Ambil Log Pegawai & Data Absensi pada tanggal-tanggal jadwal
$log_map = [];
$absensi_map = [];
if (!empty($jadwal_list)) {
    $ids_j = implode(',', array_column($jadwal_list, 'id_jadwal'));
    $q_lg = mysqli_query($koneksi, "SELECT * FROM log_apel_upacara_pegawai WHERE id_pegawai='$id_pegawai' AND id_jadwal IN ($ids_j)");
    if ($q_lg) {
        while ($rl = mysqli_fetch_assoc($q_lg)) {
            $log_map[(int)$rl['id_jadwal']] = $rl;
        }
    }

    $tgl_in = "'" . implode("','", array_unique(array_column($jadwal_list, 'tanggal'))) . "'";
    $q_ab = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal IN ($tgl_in)");
    if ($q_ab) {
        while ($rab = mysqli_fetch_assoc($q_ab)) {
            $absensi_map[$rab['tanggal']] = $rab;
        }
    }
}

$total_jadwal = count($jadwal_list);
$jml_hadir_izin = 0;
$jml_absen_apel = 0;
$jml_absen_upacara = 0;
$daftar_tampil = [];

foreach ($jadwal_list as $j) {
    $id_j   = (int)$j['id_jadwal'];
    $ov_row = $log_map[$id_j] ?? null;
    $ab_row = $absensi_map[$j['tanggal']] ?? null;
    $is_lsh = isset($map_libur_shift_pgw[$j['tanggal']]);
    $eval   = evaluasiKehadiranApelUpacara($j, $ov_row, $ab_row, $metode_global, $is_tubel, $tanggal_hari_ini, $is_lsh);

    if ($eval['is_potong']) {
        if ($j['jenis'] === 'Upacara') $jml_absen_upacara++;
        else $jml_absen_apel++;
    } elseif ($eval['status_label'] !== 'Terjadwal') {
        $jml_hadir_izin++;
    }

    $daftar_tampil[] = [
        'jadwal'      => $j,
        'ov'          => $ov_row,
        'ab'          => $ab_row,
        'eval'        => $eval,
        'libur_shift' => $is_lsh
    ];
}

include_once '../config/tarif_potongan.php';
$tarif_p2_ap = getTarifPotonganP2($koneksi);
$pot_persen = $is_tubel ? 0.00 : round(($jml_absen_apel * $tarif_p2_ap['apel']) + ($jml_absen_upacara * $tarif_p2_ap['upacara']), 2);

// Ambil Riwayat Sanggah Apel & Upacara Pegawai pada periode terpilih
$riwayat_sanggah_au = [];
$sanggah_pending_jadwal = [];
$q_rsg = mysqli_query($koneksi, "SELECT s.*, j.tanggal, j.jenis, j.keterangan AS ket_jadwal
    FROM sanggah_apel_upacara s
    INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
    WHERE s.id_pegawai = '$id_pegawai' AND j.periode = '$periode_esc'
    ORDER BY s.created_at DESC");
if ($q_rsg) {
    while ($rsg = mysqli_fetch_assoc($q_rsg)) {
        $riwayat_sanggah_au[] = $rsg;
        if ($rsg['status'] === 'Menunggu') {
            $sanggah_pending_jadwal[(int)$rsg['id_jadwal']] = true;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Absen Apel Pagi &amp; Upacara - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        .cam-box-apel {
            position: relative;
            width: 100%;
            max-width: 340px;
            aspect-ratio: 4 / 3;
            margin: 0 auto;
            border-radius: 12px;
            overflow: hidden;
            background: #0f172a;
        }
        .cam-box-apel video,
        .cam-box-apel img {
            width: 100%;
            height: 100%;
            object-fit: cover;
        }
        .cam-box-apel video { transform: scaleX(-1); }
        #qrReaderApel { width: 100%; max-width: 340px; min-height: 260px; margin: 0 auto; background: #0f172a; border-radius: 12px; overflow: hidden; position: relative; }
        #qrReaderApel video { width: 100% !important; height: 260px !important; object-fit: cover !important; display: block !important; visibility: visible !important; opacity: 1 !important; }
    </style>
</head>
<body class="bg-light">

<?php include 'navbar_pegawai.php'; ?>

<div class="container pb-4">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <h4 class="fw-bold mb-0"><i class="bi bi-flag-fill text-primary me-2"></i>Absen Apel Pagi &amp; Upacara</h4>
            <small class="text-muted">Hybrid Cerdas: Finger otomatis atau Absen Web (Kamera Langsung + GPS/WiFi) pada jam apel.</small>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <?php if ($metode_global !== 'Finger'): ?>
                <button type="button" class="btn btn-dark btn-sm fw-bold px-3" onclick="bukaScannerQrApel()">
                    <i class="bi bi-qr-code-scan me-1"></i>Scan QR Apel
                </button>
            <?php endif; ?>
            <form method="GET" class="d-flex align-items-center gap-2">
                <input type="month" name="periode" class="form-control form-control-sm" value="<?= htmlspecialchars($periode); ?>" onchange="this.form.submit()">
            </form>
        </div>
    </div>

    <?php if ($pesan_sukses !== ''): ?>
        <div class="alert alert-success alert-dismissible fade show"><?= htmlspecialchars($pesan_sukses); ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>
    <?php if ($pesan_error !== ''): ?>
        <div class="alert alert-danger alert-dismissible fade show"><?= $pesan_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
    <?php endif; ?>

    <!-- Info Sistem Absen Aktif dari Admin -->
    <div class="alert <?= $metode_global === 'Finger' ? 'alert-warning' : ($metode_global === 'Web' ? 'alert-primary' : 'alert-info'); ?> border-0 shadow-sm d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div class="small">
            <i class="bi bi-shield-check me-1"></i>
            <strong>Sistem Absen Aktif:</strong>
            <span class="badge bg-dark ms-1"><?= htmlspecialchars($metode_global); ?></span>
            <?php if ($metode_global === 'Finger'): ?>
                <span class="ms-1">Kehadiran dinilai otomatis dari mesin Finger sebelum batas jam jadwal.</span>
            <?php else: ?>
                <span class="ms-1">Absen <strong>Hadir</strong> wajib melalui <strong>Scan QR Code</strong> di lokasi pukul <strong><?= substr($jam_buka_web, 0, 5); ?></strong> s.d. batas jam jadwal memakai <strong>Kamera Langsung<?= $wajib_lokasi_web ? ' + GPS Kampus' : ''; ?></strong>.
                <?php if ($id_lokasi_wajib > 0 && isset($lokasi_by_id[$id_lokasi_wajib])): ?>
                    Lokasi wajib: <span class="badge bg-primary"><?= htmlspecialchars($lokasi_by_id[$id_lokasi_wajib]['nama']); ?></span>
                <?php endif; ?>
                </span>
            <?php endif; ?>
        </div>
        <span class="badge bg-light text-dark border">Bobot: Apel <?= number_format($tarif_p2_ap['apel'], 2, ',', '.'); ?>% &bull; Upacara <?= number_format($tarif_p2_ap['upacara'], 2, ',', '.'); ?>%</span>
    </div>

    <!-- Ringkasan Bulan Terpilih -->
    <div class="row g-3 mb-4">
        <div class="col-6 col-md-3">
            <div class="card card-modern h-100">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold">Total Jadwal</div>
                    <h4 class="fw-bold mb-0 mt-1"><?= $total_jadwal; ?></h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card card-modern h-100">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold">Hadir / Izin / Libur</div>
                    <h4 class="fw-bold text-success mb-0 mt-1"><?= $jml_hadir_izin; ?></h4>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card card-modern h-100">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold">Tidak Hadir</div>
                    <h4 class="fw-bold text-danger mb-0 mt-1"><?= ($jml_absen_apel + $jml_absen_upacara); ?></h4>
                    <small class="text-muted" style="font-size: 0.72rem;"><?= $jml_absen_apel; ?> Apel &bull; <?= $jml_absen_upacara; ?> Upacara</small>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3">
            <div class="card card-modern h-100">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold">Potongan P2</div>
                    <h4 class="fw-bold text-warning mb-0 mt-1"><?= number_format($pot_persen, 2, ',', '.'); ?>%</h4>
                </div>
            </div>
        </div>
    </div>

    <!-- Daftar Jadwal Apel & Upacara -->
    <div class="card card-modern">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h6 class="fw-bold mb-0"><i class="bi bi-calendar-event me-2 text-primary"></i>Jadwal &amp; Absensi Apel Pagi / Upacara (<?= htmlspecialchars($periode); ?>)</h6>
        </div>
        <div class="card-body p-0">
            <?php if (empty($daftar_tampil)): ?>
                <div class="text-center text-muted py-5">
                    <i class="bi bi-calendar-x fs-1 d-block mb-2 opacity-50"></i>
                    Belum ada jadwal Apel Pagi atau Upacara pada periode <?= htmlspecialchars($periode); ?>.
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Tanggal</th>
                                <th>Jenis &amp; Keterangan</th>
                                <th>Metode</th>
                                <th>Status Kehadiran</th>
                                <th>Data Dukung</th>
                                <th class="text-end pe-3">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($daftar_tampil as $item):
                                $j         = $item['jadwal'];
                                $ov        = $item['ov'];
                                $eval      = $item['eval'];
                                $mode      = $eval['mode'];
                                $bts_j     = !empty($j['batas_jam_finger']) ? $j['batas_jam_finger'] : '08:15:00';
                                $is_future = ($j['tanggal'] > $tanggal_hari_ini);
                                $is_today  = ($j['tanggal'] === $tanggal_hari_ini);
                                $in_window = ($is_today && $jam_sekarang >= $jam_buka_web && $jam_sekarang <= $bts_j);
                                $bisa_web  = (!$is_tubel && !$item['libur_shift'] && $mode !== 'Finger' && !$is_future && ($in_window || $is_today));
                            ?>
                            <tr>
                                <td class="ps-3">
                                    <div class="fw-bold"><?= date('d/m/Y', strtotime($j['tanggal'])); ?></div>
                                    <small class="text-muted">Jam Web: <?= substr($jam_buka_web, 0, 5); ?>–<?= substr($bts_j, 0, 5); ?></small>
                                </td>
                                <td>
                                    <span class="badge <?= $j['jenis'] === 'Upacara' ? 'bg-danger' : 'bg-primary'; ?>"><?= htmlspecialchars($j['jenis']); ?></span>
                                    <?php if ((int)($j['is_online'] ?? 0) === 1): ?>
                                        <span class="badge bg-info text-dark"><i class="bi bi-camera-video-fill me-1"></i>Online / Zoom</span>
                                    <?php endif; ?>
                                    <div class="small fw-semibold mt-1"><?= htmlspecialchars($j['keterangan'] ?: ($j['jenis'] === 'Upacara' ? 'Upacara Bendera' : 'Apel Pagi')); ?></div>
                                </td>
                                <td>
                                    <span class="badge bg-secondary bg-opacity-75"><?= htmlspecialchars($mode); ?></span>
                                </td>
                                <td>
                                    <?php if ($eval['status_label'] === 'Terjadwal'): ?>
                                        <span class="badge bg-light text-dark border">Terjadwal</span>
                                    <?php elseif (!$eval['is_potong']): ?>
                                        <span class="badge bg-success"><?= htmlspecialchars($eval['status_label']); ?></span>
                                    <?php else: ?>
                                        <span class="badge bg-danger"><?= htmlspecialchars($eval['status_label']); ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($ov['catatan'])): ?>
                                        <div class="small text-muted mt-1"><?= htmlspecialchars($ov['catatan']); ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($eval['file_dukung'])): ?>
                                        <a href="../uploads/data_dukung/<?= urlencode($eval['file_dukung']); ?>" target="_blank" class="btn btn-outline-primary btn-sm">
                                            <i class="bi bi-file-earmark-arrow-down me-1"></i>Lihat Berkas
                                        </a>
                                        <?php if ($eval['status_verif'] === 'Menunggu'): ?>
                                            <span class="badge bg-warning text-dark d-block mt-1" style="width:fit-content;">Menunggu Verif</span>
                                        <?php elseif ($eval['status_verif'] === 'Disetujui'): ?>
                                            <span class="badge bg-success d-block mt-1" style="width:fit-content;">Disetujui</span>
                                        <?php elseif ($eval['status_verif'] === 'Ditolak'): ?>
                                            <span class="badge bg-danger d-block mt-1" style="width:fit-content;">Ditolak</span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="text-muted small">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex flex-wrap justify-content-end gap-1">
                                        <?php if ($bisa_web): ?>
                                            <?php if ($in_window): ?>
                                                <button type="button" class="btn btn-dark btn-sm fw-semibold" onclick="bukaScannerQrApel(<?= (int)$j['id_jadwal']; ?>, <?= ((int)($j['is_online'] ?? 0) === 1) ? 'true' : 'false'; ?>)">
                                                    <i class="bi bi-qr-code-scan me-1"></i><?= ((int)($j['is_online'] ?? 0) === 1) ? 'Token / QR Zoom' : 'Scan QR Hadir'; ?>
                                                </button>
                                            <?php endif; ?>
                                            <button type="button"
                                                class="btn btn-outline-primary btn-sm fw-semibold"
                                                onclick="bukaModalAbsenApel(<?= (int)$j['id_jadwal']; ?>, '<?= htmlspecialchars(addslashes($j['jenis'] . ' - ' . date('d/m/Y', strtotime($j['tanggal'])))); ?>', 'Izin/Tugas', '<?= htmlspecialchars(addslashes($ov['catatan'] ?? '')); ?>', false, <?= ((int)($j['is_online'] ?? 0) === 1) ? 'true' : 'false'; ?>)">
                                                <i class="bi bi-file-earmark-text me-1"></i>Izin / Tugas
                                            </button>
                                        <?php elseif ($item['libur_shift']): ?>
                                            <span class="badge bg-info text-dark align-self-center">Libur Shift</span>
                                        <?php elseif ($mode === 'Finger'): ?>
                                            <span class="badge bg-light text-muted border align-self-center"><i class="bi bi-fingerprint me-1"></i>Via Finger</span>
                                        <?php elseif ($is_future): ?>
                                            <span class="badge bg-light text-muted border align-self-center">Belum Mulai</span>
                                        <?php elseif ($is_tubel): ?>
                                            <span class="badge bg-info text-dark align-self-center">Tubel</span>
                                        <?php else: ?>
                                            <span class="badge bg-light text-muted border align-self-center">Tutup</span>
                                        <?php endif; ?>

                                        <?php if (!$is_tubel && !$item['libur_shift'] && !$is_future): ?>
                                            <?php if (!empty($sanggah_pending_jadwal[(int)$j['id_jadwal']])): ?>
                                                <span class="badge bg-warning text-dark align-self-center">Sanggah Menunggu</span>
                                            <?php else: ?>
                                                <button type="button"
                                                    class="btn btn-outline-warning text-dark btn-sm fw-semibold"
                                                    onclick="pilihJadwalSanggah(<?= (int)$j['id_jadwal']; ?>)">
                                                    <i class="bi bi-exclamation-triangle me-1"></i>Sanggah
                                                </button>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Form & Riwayat Pengajuan Sanggah Apel & Upacara (Format Seperti Sanggah Absensi) -->
    <div id="sanggah" class="row g-4 mt-2">
        <div class="col-md-5">
            <div class="card card-modern h-100">
                <div class="card-header bg-warning text-dark fw-bold py-3">
                    <i class="bi bi-exclamation-triangle-fill me-1"></i> Form Pengajuan Sanggah Apel / Upacara
                </div>
                <div class="card-body">
                    <?php if ($is_tubel): ?>
                        <div class="alert alert-info small mb-0">Pegawai dengan status Tugas Belajar bebas dari kewajiban absensi Apel &amp; Upacara.</div>
                    <?php else: ?>
                        <?php if (empty($jadwal_list) && $sanggah_dari_periode_lain): ?>
                            <div class="alert alert-info py-2 px-3 small mb-3">
                                <i class="bi bi-info-circle me-1"></i>Belum ada jadwal Apel/Upacara di periode <b><?= htmlspecialchars($periode); ?></b>. Menampilkan jadwal Apel/Upacara terbaru yang dapat disanggah:
                            </div>
                        <?php elseif (empty($jadwal_sanggah_opts)): ?>
                            <div class="alert alert-light border py-2 px-3 small text-muted mb-3">
                                <i class="bi bi-info-circle me-1"></i>Belum ada jadwal Apel/Upacara yang diterbitkan Admin pada periode <b><?= htmlspecialchars($periode); ?></b>. Pilihan jadwal akan otomatis terisi setelah Admin menjadwalkan Apel/Upacara.
                            </div>
                        <?php endif; ?>
                        <form method="POST" enctype="multipart/form-data">
                            <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Pilih Jadwal Apel / Upacara <span class="text-danger">*</span></label>
                                <select name="id_jadwal_sanggah" id="selectJadwalSanggah" class="form-select form-select-sm" required>
                                    <?php if (empty($jadwal_sanggah_opts)): ?>
                                        <option value="">-- Belum ada jadwal Apel / Upacara --</option>
                                    <?php else: ?>
                                        <?php foreach ($jadwal_sanggah_opts as $j_opt): ?>
                                            <option value="<?= (int)$j_opt['id_jadwal']; ?>">
                                                <?= date('d/m/Y', strtotime($j_opt['tanggal'])); ?> &mdash; <?= htmlspecialchars($j_opt['jenis']); ?> (<?= htmlspecialchars($j_opt['keterangan'] ?: 'Jadwal'); ?>)
                                            </option>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Jenis Kendala</label>
                                <select name="jenis_kendala" class="form-select form-select-sm" required>
                                    <option value="Lupa Absen">Lupa Absen</option>
                                    <option value="Jadwal Kerja Shift">Jadwal Kerja Shift</option>
                                    <option value="Kendala Jaringan / Aplikasi">Kendala Jaringan / Aplikasi</option>
                                    <option value="Dinas Luar / Tugas Mendadak">Dinas Luar / Tugas Mendadak</option>
                                    <option value="Lainnya">Lainnya</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Status Kehadiran Usulan</label>
                                <select name="status_usulan" class="form-select form-select-sm" required>
                                    <option value="Hadir">Hadir Mengikuti Apel / Upacara</option>
                                    <option value="Izin/Tugas">Izin / Dinas Luar</option>
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Alasan / Kronologi Kendala <span class="text-danger">*</span></label>
                                <textarea name="alasan_sanggah" class="form-control form-control-sm" rows="3" placeholder="Jelaskan kendala aplikasi/jaringan, jadwal kerja shift, atau alasan lupa absen..." required></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label small fw-bold">Upload Bukti Pendukung <span class="text-danger">*</span></label>
                                <input type="file" name="file_dukung_sanggah" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.pdf" required>
                                <small class="text-muted">Foto kehadiran, tangkapan layar kendala, atau surat tugas (JPG/PNG/PDF, maks. 5 MB).</small>
                            </div>
                            <button type="submit" name="ajukan_sanggah_au" class="btn btn-warning text-dark btn-sm w-100 fw-bold py-2">
                                <i class="bi bi-send me-1"></i>Kirim Pengajuan Sanggah
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="col-md-7">
            <div class="card card-modern h-100">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0"><i class="bi bi-chat-square-text text-warning me-2"></i>Riwayat Sanggah Apel &amp; Upacara (<?= htmlspecialchars($periode); ?>)</h6>
                    <small class="text-muted">Status verifikasi Admin</small>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($riwayat_sanggah_au)): ?>
                        <div class="text-center text-muted py-5 small">Belum ada pengajuan sanggah Apel/Upacara pada periode ini.</div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0 small">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-3">Jadwal</th>
                                        <th>Kendala &amp; Alasan</th>
                                        <th>Usulan</th>
                                        <th>Bukti</th>
                                        <th>Status</th>
                                        <th class="pe-3">Catatan Admin</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($riwayat_sanggah_au as $rsg): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <span class="badge <?= $rsg['jenis'] === 'Upacara' ? 'bg-danger' : 'bg-primary'; ?>"><?= htmlspecialchars($rsg['jenis']); ?></span>
                                            <div class="fw-semibold mt-1"><?= date('d/m/Y', strtotime($rsg['tanggal'])); ?></div>
                                        </td>
                                        <td>
                                            <strong><?= htmlspecialchars($rsg['jenis_kendala']); ?></strong>
                                            <div class="text-muted"><?= htmlspecialchars($rsg['alasan']); ?></div>
                                        </td>
                                        <td><span class="badge bg-info text-dark"><?= htmlspecialchars($rsg['status_usulan']); ?></span></td>
                                        <td>
                                            <?php if (!empty($rsg['file_dukung'])): ?>
                                                <a href="../uploads/data_dukung/<?= urlencode($rsg['file_dukung']); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2">Lihat</a>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge <?= $rsg['status'] === 'Disetujui' ? 'bg-success' : ($rsg['status'] === 'Ditolak' ? 'bg-danger' : 'bg-warning text-dark'); ?>">
                                                <?= htmlspecialchars($rsg['status']); ?>
                                            </span>
                                        </td>
                                        <td class="pe-3"><?= !empty($rsg['catatan_admin']) ? htmlspecialchars($rsg['catatan_admin']) : '<span class="text-muted">-</span>'; ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Absen Web (Kamera Langsung + GPS/WiFi untuk Hadir, Upload Berkas untuk Izin/Tugas) -->
<div class="modal fade" id="modalAbsenApel" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" enctype="multipart/form-data" class="modal-content" onsubmit="return validasiSubmitApelWeb();">
            <div class="modal-header bg-primary text-white">
                <h6 class="modal-title fw-bold"><i class="bi bi-flag me-2"></i>Absen Apel / Upacara via Web</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" onclick="hentikanKameraApel()"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                <input type="hidden" name="id_jadwal" id="apelIdJadwal">
                <input type="hidden" name="qr_token_apel" id="apelQrToken" value="">
                <input type="hidden" name="lat_user" id="apelLatUser" value="0">
                <input type="hidden" name="lng_user" id="apelLngUser" value="0">
                <input type="hidden" name="foto_live_apel" id="apelFotoLive" value="">
                <input type="file" name="foto_live_apel_file" id="apelFotoLiveFile" class="d-none" accept="image/jpeg">
                <input type="hidden" name="device_token_apel" id="apelDeviceToken" value="">

                <div class="mb-2">
                    <label class="form-label small fw-bold">Jadwal Pelaksanaan</label>
                    <input type="text" id="apelLabelJadwal" class="form-control form-control-sm bg-light" readonly>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-bold">Status Kehadiran</label>
                    <select name="status_kehadiran" id="apelStatusPilih" class="form-select form-select-sm" onchange="toggleModeModalApel()" required>
                        <option value="Hadir" id="optApelHadir">Hadir Mengikuti Apel / Upacara (Kamera Langsung &amp; GPS)</option>
                        <option value="Izin/Tugas">Izin / Dinas Luar / Tugas Khusus (Upload Surat)</option>
                    </select>
                </div>

                <!-- Blok Hadir: Kamera Langsung + Lokasi Kampus (atau Mode Online Zoom) -->
                <div id="blokApelHadir">
                    <div id="infoApelOnlineBanner" class="alert alert-info py-2 px-3 small d-none mb-3">
                        <i class="bi bi-camera-video-fill me-1"></i><strong>Mode Apel Online (Zoom):</strong> Bebas radius GPS kampus. Jika kamera HP sedang dipakai Zoom, Anda dapat memilih tombol <strong>Pilih Screenshot Zoom</strong> di bawah.
                    </div>
                    <?php if ($wajib_lokasi_web === 1 && !empty($list_lokasi_au)): ?>
                    <div class="mb-3" id="blokLokasiKampusApel">
                        <label class="form-label small fw-bold">Lokasi Kampus Pelaksanaan</label>
                        <select name="id_lokasi" id="apelLokasi" class="form-select form-select-sm mb-2" onchange="cekJarakApel()">
                            <?php foreach ($list_lokasi_au as $lk):
                                if ($id_lokasi_wajib > 0 && isset($lokasi_by_id[$id_lokasi_wajib]) && $lk['id'] !== $id_lokasi_wajib) continue;
                            ?>
                                <option value="<?= $lk['id']; ?>" data-lat="<?= $lk['lat']; ?>" data-lng="<?= $lk['lng']; ?>" data-rad="<?= $lk['radius']; ?>">
                                    <?= htmlspecialchars($lk['nama']); ?> (Radius <?= $lk['radius']; ?>m)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="p-2 bg-light border rounded small d-flex justify-content-between align-items-center">
                            <div>
                                <span>GPS: <strong id="apelStatusGps" class="text-warning">Mencari...</strong></span>
                                <div id="apelInfoJarak" class="text-muted" style="font-size:11px;"></div>
                            </div>
                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" onclick="ambilGpsApel()">Refresh GPS</button>
                        </div>
                    </div>
                    <?php endif; ?>

                    <div class="mb-3 text-center">
                        <label class="form-label small fw-bold d-block text-start" id="labelFotoApelHadir">Ambil Foto Langsung di Lapangan Apel</label>
                        <div class="cam-box-apel mb-2">
                            <video id="videoApel" autoplay playsinline muted></video>
                            <img id="previewApel" class="d-none" alt="Preview Foto Apel">
                        </div>
                        <canvas id="canvasApel" class="d-none"></canvas>
                        <input type="file" name="foto_screenshot_zoom" id="apelScreenshotZoomInput" accept="image/*" class="d-none" onchange="pilihScreenshotZoomApel(this)">
                        <div class="d-flex justify-content-center flex-wrap gap-2">
                            <button type="button" class="btn btn-success btn-sm fw-semibold" onclick="ambilFotoLiveApel()">
                                <i class="bi bi-camera-fill me-1"></i>Ambil Foto Kamera
                            </button>
                            <button type="button" id="btnPilihScreenshotZoom" class="btn btn-primary btn-sm fw-semibold d-none" onclick="document.getElementById('apelScreenshotZoomInput').click()">
                                <i class="bi bi-image me-1"></i>Pilih Screenshot Zoom
                            </button>
                            <button type="button" id="btnUlangApel" class="btn btn-outline-secondary btn-sm d-none" onclick="ulangFotoApel()">Ulangi</button>
                        </div>
                    </div>
                </div>

                <!-- Blok Izin/Tugas: Upload Berkas -->
                <div id="blokApelIzin" class="mb-3 d-none">
                    <label class="form-label small fw-bold">Upload Surat Tugas / Bukti Izin <?= $wajib_data_dukung ? '<span class="text-danger">*</span>' : ''; ?></label>
                    <input type="file" name="file_dukung" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.pdf">
                    <small class="text-muted">Format: JPG, JPEG, PNG, atau PDF (Maks. 5 MB).</small>
                </div>

                <div class="mb-0">
                    <label class="form-label small fw-bold">Catatan / Keterangan</label>
                    <textarea name="catatan" id="apelCatatan" class="form-control form-control-sm" rows="2" placeholder="Opsional..."></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal" onclick="hentikanKameraApel()">Batal</button>
                <button type="submit" name="simpan_absen_apel" class="btn btn-primary btn-sm fw-bold px-3">
                    <i class="bi bi-check-circle me-1"></i>Simpan Absensi
                </button>
            </div>
        </form>
    </div>
</div>

<!-- Modal Scan QR Code Dinamis Apel -->
<div class="modal" id="modalScanQrApel" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header bg-dark text-white">
                <h6 class="modal-title fw-bold"><i class="bi bi-qr-code-scan me-2"></i>Scan QR Code Apel / Upacara</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" onclick="hentikanScannerQrApel()"></button>
            </div>
            <div class="modal-body text-center">
                <!-- Input Kode Token Cepat (Sangat Mudah untuk Pegawai yang Zoom di HP yang Sama) -->
                <div class="bg-light border rounded p-2 mb-3 text-start">
                    <label class="form-label small fw-bold mb-1 text-primary">
                        <i class="bi bi-key-fill me-1"></i>Sedang Zoom di HP? Ketik Kode Token Apel:
                    </label>
                    <div class="input-group input-group-sm">
                        <input type="text" id="inputManualTokenApel" class="form-control font-monospace" placeholder="Tempel / ketik Kode Token dari Zoom...">
                        <button type="button" class="btn btn-primary fw-semibold" onclick="submitTokenManualApel()">Verifikasi</button>
                    </div>
                    <small class="text-muted d-block mt-1" style="font-size:11px;">Atau klik langsung <b>Link Presensi</b> yang dibagikan Host di kolom Chat Zoom.</small>
                </div>

                <div id="qrStatusApel" class="small text-primary fw-semibold mb-2">Menyiapkan kamera belakang...</div>
                <div id="qrReaderApel" style="width:100%;max-width:340px;margin:0 auto;"></div>
                <div id="qrKameraControls" class="mt-2 d-none">
                    <div class="d-flex justify-content-center align-items-center gap-2">
                        <select id="qrPilihKamera" class="form-select form-select-sm" style="max-width:250px;" onchange="gantiKameraQrApel()"></select>
                    </div>
                </div>
                <div class="mt-3 pt-2 border-top">
                    <input type="file" id="qrGaleriFallback" accept="image/*" class="d-none" onchange="scanQrDariFoto(this)">
                    <input type="file" id="qrFileFallback" accept="image/*" capture="environment" class="d-none" onchange="scanQrDariFoto(this)">
                    <div class="d-flex justify-content-center flex-wrap gap-2">
                        <button type="button" class="btn btn-outline-primary btn-sm fw-semibold" onclick="document.getElementById('qrGaleriFallback').click()">
                            <i class="bi bi-images me-1"></i>Pilih Screenshot QR dari Galeri
                        </button>
                        <button type="button" class="btn btn-outline-dark btn-sm fw-semibold" onclick="document.getElementById('qrFileFallback').click()">
                            <i class="bi bi-camera-fill me-1"></i>Foto QR via Kamera HP
                        </button>
                    </div>
                    <small class="text-muted d-block mt-1" style="font-size:11px;">Jika Zoom menggunakan HP, cukup <b>screenshot layar QR Zoom</b> lalu klik <b>Pilih Screenshot QR dari Galeri</b>.</small>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://unpkg.com/html5-qrcode@2.3.8/html5-qrcode.min.js"></script>
<script>
let streamApel = null;
let apelModeOnlineAktif = false;
let qrTargetJadwalId = 0;

function bukaModalAbsenApel(idJadwal, label, statusNow, catatanNow, inWindow, isOnline) {
    apelModeOnlineAktif = !!isOnline;
    document.getElementById('apelIdJadwal').value = idJadwal;
    document.getElementById('apelLabelJadwal').value = label;
    document.getElementById('apelCatatan').value = catatanNow || '';
    document.getElementById('apelFotoLive').value = '';
    var ssInp = document.getElementById('apelScreenshotZoomInput');
    if (ssInp) ssInp.value = '';
    var optHadir = document.getElementById('optApelHadir');
    if (optHadir) {
        optHadir.disabled = !inWindow;
        optHadir.textContent = apelModeOnlineAktif
            ? 'Hadir Mengikuti Apel Online / Zoom (Foto atau Screenshot Zoom)'
            : 'Hadir Mengikuti Apel / Upacara (Kamera Langsung & GPS)';
    }

    var bannerOn = document.getElementById('infoApelOnlineBanner');
    var blokLok  = document.getElementById('blokLokasiKampusApel');
    var btnSsZm  = document.getElementById('btnPilihScreenshotZoom');
    var lblFoto  = document.getElementById('labelFotoApelHadir');
    if (bannerOn) bannerOn.classList.toggle('d-none', !apelModeOnlineAktif);
    if (blokLok)  blokLok.classList.toggle('d-none', apelModeOnlineAktif);
    if (btnSsZm)  btnSsZm.classList.toggle('d-none', !apelModeOnlineAktif);
    if (lblFoto)  lblFoto.textContent = apelModeOnlineAktif
        ? 'Bukti Kehadiran Apel Online (Kamera atau Screenshot Layar Zoom)'
        : 'Ambil Foto Langsung di Lapangan Apel';

    var sel = document.getElementById('apelStatusPilih');
    sel.value = (!inWindow || statusNow === 'Izin/Tugas') ? 'Izin/Tugas' : 'Hadir';
    toggleModeModalApel();

    var modal = new bootstrap.Modal(document.getElementById('modalAbsenApel'));
    modal.show();
}

function getOrCreateDeviceTokenApel() {
    var tok = '';
    try {
        tok = localStorage.getItem('siap_dev_token') || '';
        if (!tok) {
            var arr = new Uint8Array(16);
            (window.crypto || window.msCrypto).getRandomValues(arr);
            tok = Array.from(arr, function(b) { return ('0' + b.toString(16)).slice(-2); }).join('');
            localStorage.setItem('siap_dev_token', tok);
        }
        document.cookie = 'siap_dev_token=' + encodeURIComponent(tok) + '; path=/; max-age=31536000; SameSite=Lax';
    } catch (e) {}
    return tok;
}

window.addEventListener('DOMContentLoaded', function() {
    var devInp = document.getElementById('apelDeviceToken');
    if (devInp) devInp.value = getOrCreateDeviceTokenApel();
});

function toggleModeModalApel() {
    var st = document.getElementById('apelStatusPilih').value;
    var bHadir = document.getElementById('blokApelHadir');
    var bIzin  = document.getElementById('blokApelIzin');
    if (st === 'Hadir') {
        bHadir.classList.remove('d-none');
        bIzin.classList.add('d-none');
        mulaiKameraApel();
        if (!apelModeOnlineAktif) {
            ambilGpsApel();
        }
    } else {
        bHadir.classList.add('d-none');
        bIzin.classList.remove('d-none');
        hentikanKameraApel();
    }
}

function mulaiKameraApel() {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) return;
    if (streamApel) return;
    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' }, audio: false })
        .then(function(stream) {
            streamApel = stream;
            var vid = document.getElementById('videoApel');
            if (vid) vid.srcObject = stream;
        })
        .catch(function() {});
}

function hentikanKameraApel() {
    if (streamApel) {
        streamApel.getTracks().forEach(function(t) { t.stop(); });
        streamApel = null;
    }
}

function ambilFotoLiveApel() {
    var vid = document.getElementById('videoApel');
    var cvs = document.getElementById('canvasApel');
    var img = document.getElementById('previewApel');
    var inp = document.getElementById('apelFotoLive');
    var fileInp = document.getElementById('apelFotoLiveFile');
    var btnU = document.getElementById('btnUlangApel');
    if (!vid || !vid.videoWidth) {
        alert('Kamera belum siap. Pastikan izin kamera diizinkan di browser.');
        return;
    }
    var origW = vid.videoWidth;
    var origH = vid.videoHeight;
    var targetW = Math.min(origW, 480);
    var targetH = Math.round(origH * (targetW / origW));

    cvs.width = targetW;
    cvs.height = targetH;
    var ctx = cvs.getContext('2d');
    ctx.setTransform(1, 0, 0, 1, 0, 0);
    ctx.translate(cvs.width, 0);
    ctx.scale(-1, 1);
    ctx.drawImage(vid, 0, 0, cvs.width, cvs.height);

    var dataUrl = cvs.toDataURL('image/jpeg', 0.80);
    img.src = dataUrl;
    img.classList.remove('d-none');
    vid.classList.add('d-none');
    if (btnU) btnU.classList.remove('d-none');

    if (fileInp && typeof DataTransfer !== 'undefined' && cvs.toBlob) {
        cvs.toBlob(function(blob) {
            try {
                if (blob) {
                    var dt = new DataTransfer();
                    dt.items.add(new File([blob], 'apel_live.jpg', { type: 'image/jpeg' }));
                    fileInp.files = dt.files;
                    inp.value = 'FILE_UPLOADED';
                } else {
                    inp.value = dataUrl.replace(/^data:image\/[a-z]+;base64,/i, '');
                }
            } catch (e) {
                inp.value = dataUrl.replace(/^data:image\/[a-z]+;base64,/i, '');
            }
        }, 'image/jpeg', 0.80);
    } else {
        inp.value = dataUrl.replace(/^data:image\/[a-z]+;base64,/i, '');
    }
}

function ulangFotoApel() {
    var vid = document.getElementById('videoApel');
    var img = document.getElementById('previewApel');
    var inp = document.getElementById('apelFotoLive');
    var fileInp = document.getElementById('apelFotoLiveFile');
    var ssInp = document.getElementById('apelScreenshotZoomInput');
    var btnU = document.getElementById('btnUlangApel');
    inp.value = '';
    if (fileInp) fileInp.value = '';
    if (ssInp) ssInp.value = '';
    img.classList.add('d-none');
    vid.classList.remove('d-none');
    if (btnU) btnU.classList.add('d-none');
}

function pilihScreenshotZoomApel(inputEl) {
    if (!inputEl || !inputEl.files || !inputEl.files[0]) return;
    var file = inputEl.files[0];
    var reader = new FileReader();
    reader.onload = function(ev) {
        var im = new Image();
        im.onload = function() {
            var cvs = document.getElementById('canvasApel');
            var imgPrev = document.getElementById('previewApel');
            var vid = document.getElementById('videoApel');
            var inp = document.getElementById('apelFotoLive');
            var fileInp = document.getElementById('apelFotoLiveFile');
            var btnU = document.getElementById('btnUlangApel');
            var maxW = 960;
            var w = im.width;
            var h = im.height;
            if (w > maxW && h > 0) {
                h = Math.round(h * (maxW / w));
                w = maxW;
            }
            cvs.width = w;
            cvs.height = h;
            var ctx = cvs.getContext('2d');
            ctx.setTransform(1, 0, 0, 1, 0, 0);
            ctx.drawImage(im, 0, 0, w, h);
            var dataUrl = cvs.toDataURL('image/jpeg', 0.82);
            imgPrev.src = dataUrl;
            imgPrev.classList.remove('d-none');
            if (vid) vid.classList.add('d-none');
            if (btnU) btnU.classList.remove('d-none');
            if (fileInp && typeof DataTransfer !== 'undefined' && cvs.toBlob) {
                cvs.toBlob(function(blob) {
                    try {
                        if (blob) {
                            var dt = new DataTransfer();
                            dt.items.add(new File([blob], 'apel_zoom.jpg', { type: 'image/jpeg' }));
                            fileInp.files = dt.files;
                            inp.value = 'FILE_UPLOADED';
                        } else {
                            inp.value = dataUrl.replace(/^data:image\/[a-z]+;base64,/i, '');
                        }
                    } catch (e) {
                        inp.value = dataUrl.replace(/^data:image\/[a-z]+;base64,/i, '');
                    }
                }, 'image/jpeg', 0.82);
            } else {
                inp.value = dataUrl.replace(/^data:image\/[a-z]+;base64,/i, '');
            }
        };
        im.src = ev.target.result;
    };
    reader.readAsDataURL(file);
}

function ambilGpsApel() {
    var stEl = document.getElementById('apelStatusGps');
    if (!stEl || !navigator.geolocation) return;
    stEl.textContent = 'Mencari...';
    stEl.className = 'text-warning';
    navigator.geolocation.getCurrentPosition(
        function(pos) {
            document.getElementById('apelLatUser').value = pos.coords.latitude;
            document.getElementById('apelLngUser').value = pos.coords.longitude;
            stEl.textContent = 'GPS Aktif';
            stEl.className = 'text-success';
            cekJarakApel();
        },
        function() {
            stEl.textContent = 'GPS Tidak Aktif';
            stEl.className = 'text-danger';
        },
        { enableHighAccuracy: true, timeout: 10000 }
    );
}

function cekJarakApel() {
    var sel = document.getElementById('apelLokasi');
    var info = document.getElementById('apelInfoJarak');
    if (!sel || !info) return;
    var lat = parseFloat(document.getElementById('apelLatUser').value || 0);
    var lng = parseFloat(document.getElementById('apelLngUser').value || 0);
    if (!lat || !lng) return;
    var opt = sel.options[sel.selectedIndex];
    var lk = parseFloat(opt.getAttribute('data-lat') || 0);
    var lg = parseFloat(opt.getAttribute('data-lng') || 0);
    var rad = parseInt(opt.getAttribute('data-rad') || 100, 10);
    if (!lk || !lg) return;
    var R = 6371000;
    var dLat = (lk - lat) * Math.PI / 180;
    var dLon = (lg - lng) * Math.PI / 180;
    var a = Math.sin(dLat / 2) * Math.sin(dLat / 2) + Math.cos(lat * Math.PI / 180) * Math.cos(lk * Math.PI / 180) * Math.sin(dLon / 2) * Math.sin(dLon / 2);
    var jrk = Math.round(R * (2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a))));
    info.innerHTML = (jrk <= rad)
        ? '<span class="text-success fw-bold">Jarak: ' + jrk + ' m (Dalam Radius ' + rad + ' m)</span>'
        : '<span class="text-danger fw-bold">Jarak: ' + jrk + ' m (Di luar radius ' + rad + ' m)</span>';
}

function validasiSubmitApelWeb() {
    var st = document.getElementById('apelStatusPilih').value;
    var ssInp = document.getElementById('apelScreenshotZoomInput');
    var adaSs = (ssInp && ssInp.files && ssInp.files.length > 0);
    if (st === 'Hadir' && document.getElementById('apelFotoLive').value === '' && !adaSs) {
        alert(apelModeOnlineAktif
            ? 'Ambil foto kamera atau klik "Pilih Screenshot Zoom" terlebih dahulu sebelum menyimpan.'
            : 'Klik tombol "Ambil Foto Kamera" terlebih dahulu sebelum menyimpan.');
        return false;
    }
    return true;
}

function pilihJadwalSanggah(idJadwal) {
    var sel = document.getElementById('selectJadwalSanggah');
    if (sel) sel.value = idJadwal;
    var el = document.getElementById('sanggah');
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

document.getElementById('modalAbsenApel')?.addEventListener('hidden.bs.modal', hentikanKameraApel);
document.getElementById('modalScanQrApel')?.addEventListener('hidden.bs.modal', hentikanScannerQrApel);

let qrScannerObj = null;
let qrCamerasList = [];

function tutupSemuaVideoHalaman() {
    document.querySelectorAll('video').forEach(function(v) {
        try {
            if (v.srcObject && typeof v.srcObject.getTracks === 'function') {
                v.srcObject.getTracks().forEach(function(t) { t.stop(); });
                v.srcObject = null;
            }
        } catch (e) {}
    });
}

function ekstrakTujuanAmanQrApel(teks) {
    var s = String(teks || '').trim();
    if (!s) return '';
    try {
        var u = new URL(s, window.location.href);
        if ((u.protocol === 'http:' || u.protocol === 'https:') && u.pathname.indexOf('apel_upacara.php') !== -1) {
            var tok = (u.searchParams.get('qr_token') || '').replace(/[^a-zA-Z0-9]/g, '');
            var qid = parseInt(u.searchParams.get('qr_id') || '0', 10) || 0;
            if (tok) {
                var target = 'apel_upacara.php?periode=<?= urlencode($periode); ?>&qr_token=' + encodeURIComponent(tok);
                if (qid > 0) target += '&qr_id=' + qid;
                return target;
            }
        }
    } catch (e) {}
    if (/^[a-zA-Z0-9]{6,64}$/.test(s)) {
        var t2 = 'apel_upacara.php?periode=<?= urlencode($periode); ?>&qr_token=' + encodeURIComponent(s);
        if (qrTargetJadwalId > 0) t2 += '&qr_id=' + qrTargetJadwalId;
        return t2;
    }
    return '';
}

function prosesHasilQrApel(decodedText) {
    hentikanScannerQrApel();
    var tujuan = ekstrakTujuanAmanQrApel(decodedText);
    if (tujuan) {
        window.location.href = tujuan;
    } else {
        alert('QR Code tidak dikenali untuk presensi Apel SIAP PKTJ.');
    }
}

function mulaiScannerDenganKamera(cameraIdOrConfig) {
    var statusEl = document.getElementById('qrStatusApel');
    var readerEl = document.getElementById('qrReaderApel');
    if (readerEl) readerEl.innerHTML = '';
    qrScannerObj = new Html5Qrcode('qrReaderApel');
    var cfg = { fps: 10, qrbox: { width: 220, height: 220 } };

    return qrScannerObj.start(
        cameraIdOrConfig,
        cfg,
        function(decodedText) {
            prosesHasilQrApel(decodedText);
        },
        function() {}
    ).then(function() {
        var vidQr = document.querySelector('#qrReaderApel video');
        if (vidQr) {
            vidQr.setAttribute('playsinline', 'true');
            vidQr.setAttribute('webkit-playsinline', 'true');
            vidQr.muted = true;
            vidQr.autoplay = true;
            vidQr.style.width = '100%';
            vidQr.style.height = '260px';
            vidQr.style.objectFit = 'cover';
            vidQr.play().catch(function() {});
        }
        if (statusEl) {
            statusEl.className = 'small text-success fw-semibold mb-2';
            statusEl.textContent = 'Kamera aktif — arahkan ke QR Code Apel';
        }
    });
}

function isiDropdownKameraQr() {
    var ctrlEl = document.getElementById('qrKameraControls');
    var selEl  = document.getElementById('qrPilihKamera');
    if (!selEl || !ctrlEl || !navigator.mediaDevices || !navigator.mediaDevices.enumerateDevices) return;
    navigator.mediaDevices.enumerateDevices().then(function(devs) {
        var cams = devs.filter(function(d) { return d.kind === 'videoinput'; });
        qrCamerasList = cams;
        if (cams.length <= 1) {
            ctrlEl.classList.add('d-none');
            return;
        }
        selEl.innerHTML = '<option value="__ENV__">Kamera Belakang (Otomatis)</option><option value="__USER__">Kamera Depan</option>';
        cams.forEach(function(cam, idx) {
            if (!cam.deviceId) return;
            var opt = document.createElement('option');
            opt.value = cam.deviceId;
            opt.textContent = cam.label || ('Kamera ' + (idx + 1));
            selEl.appendChild(opt);
        });
        ctrlEl.classList.remove('d-none');
    }).catch(function() {});
}

function submitTokenManualApel() {
    var inp = document.getElementById('inputManualTokenApel');
    var raw = (inp ? inp.value : '').trim();
    if (!raw) {
        alert('Masukkan Kode Token atau tempel Link Presensi Apel terlebih dahulu.');
        return;
    }
    hentikanScannerQrApel();
    var tujuan = ekstrakTujuanAmanQrApel(raw);
    if (!tujuan) {
        alert('Kode Token atau Link Presensi Apel tidak valid.');
        return;
    }
    window.location.href = tujuan;
}

function bukaScannerQrApel(idJadwal, isOnline) {
    qrTargetJadwalId = idJadwal || 0;
    hentikanKameraApel();
    tutupSemuaVideoHalaman();
    var mEl = document.getElementById('modalScanQrApel');
    var m = bootstrap.Modal.getOrCreateInstance(mEl);
    m.show();

    if (isOnline) {
        var inpTok = document.getElementById('inputManualTokenApel');
        if (inpTok) setTimeout(function() { inpTok.focus(); }, 250);
    }

    var statusEl = document.getElementById('qrStatusApel');
    if (typeof Html5Qrcode === 'undefined') {
        if (statusEl) {
            statusEl.className = 'small text-danger fw-semibold mb-2';
            statusEl.textContent = 'Library scanner QR gagal dimuat. Periksa koneksi internet lalu muat ulang.';
        }
        return;
    }

    if (statusEl) {
        statusEl.className = 'small text-primary fw-semibold mb-2';
        statusEl.textContent = 'Membuka kamera belakang...';
    }

    hentikanScannerQrApel().then(function() {
        setTimeout(function() {
            // Mulai langsung dengan facingMode: environment agar Android tidak lock lensa ganda via probe getCameras()
            mulaiScannerDenganKamera({ facingMode: 'environment' })
                .then(function() {
                    isiDropdownKameraQr();
                })
                .catch(function() {
                    // Fallback ke kamera depan jika perangkat hanya punya 1 kamera / laptop
                    setTimeout(function() {
                        mulaiScannerDenganKamera({ facingMode: 'user' })
                            .then(function() {
                                isiDropdownKameraQr();
                            })
                            .catch(function(err) {
                                isiDropdownKameraQr();
                                if (statusEl) {
                                    statusEl.className = 'small text-danger fw-semibold mb-2';
                                    statusEl.textContent = 'Kamera browser sedang sibuk/tidak terbaca (' + (err && err.name ? err.name : 'NotReadableError') + '). Tutup tab kamera lain atau gunakan tombol "Scan QR via Kamera Bawaan HP" di bawah.';
                                }
                            });
                    }, 500);
                });
        }, 450);
    });
}

function gantiKameraQrApel() {
    var selEl = document.getElementById('qrPilihKamera');
    var statusEl = document.getElementById('qrStatusApel');
    if (!selEl || !selEl.value) return;
    var val = selEl.value;
    var target = (val === '__ENV__') ? { facingMode: 'environment' } : ((val === '__USER__') ? { facingMode: 'user' } : { deviceId: { exact: val } });

    if (statusEl) {
        statusEl.className = 'small text-primary fw-semibold mb-2';
        statusEl.textContent = 'Mengganti kamera...';
    }
    hentikanScannerQrApel().then(function() {
        tutupSemuaVideoHalaman();
        // Jeda 600ms agar hardware kamera Android benar-benar dilepas sebelum dibuka lensa lain
        setTimeout(function() {
            mulaiScannerDenganKamera(target).catch(function(err) {
                if (statusEl) {
                    statusEl.className = 'small text-danger fw-semibold mb-2';
                    statusEl.textContent = 'Gagal membuka lensa ini (' + (err && err.name ? err.name : 'NotReadableError') + '). Coba pilih opsi lain atau gunakan tombol "Scan QR via Kamera Bawaan HP" di bawah.';
                }
            });
        }, 600);
    });
}

function scanQrDariFoto(inputEl) {
    if (!inputEl || !inputEl.files || !inputEl.files[0]) return;
    var file = inputEl.files[0];
    var statusEl = document.getElementById('qrStatusApel');
    if (statusEl) {
        statusEl.className = 'small text-primary fw-semibold mb-2';
        statusEl.textContent = 'Membaca QR Code dari foto...';
    }
    hentikanScannerQrApel().then(function() {
        var readerEl = document.getElementById('qrReaderApel');
        if (readerEl) readerEl.innerHTML = '';
        var tmpScanner = new Html5Qrcode('qrReaderApel');
        tmpScanner.scanFile(file, true)
            .then(function(decodedText) {
                inputEl.value = '';
                prosesHasilQrApel(decodedText);
            })
            .catch(function() {
                inputEl.value = '';
                if (statusEl) {
                    statusEl.className = 'small text-danger fw-semibold mb-2';
                    statusEl.textContent = 'QR Code tidak terbaca di foto. Pastikan foto QR fokus & tidak buram lalu coba lagi.';
                }
            });
    });
}

function hentikanScannerQrApel() {
    if (!qrScannerObj) return Promise.resolve();
    var ref = qrScannerObj;
    qrScannerObj = null;
    return ref.stop()
        .catch(function() {})
        .then(function() {
            tutupSemuaVideoHalaman();
            try { return ref.clear(); } catch (e) {}
        });
}

<?php
if (isset($_GET['qr_token'])) {
    $qr_tok_get = trim($_GET['qr_token']);
    $qr_id_get  = (int)($_GET['qr_id'] ?? 0);
    if ($qr_id_get <= 0 && function_exists('cariJadwalByTokenQr')) {
        $j_found_tok = cariJadwalByTokenQr($koneksi, $qr_tok_get, $tanggal_hari_ini);
        if ($j_found_tok) {
            $qr_id_get = (int)$j_found_tok['id_jadwal'];
        }
    }
    if ($qr_id_get > 0 && validasiTokenQrJadwal($koneksi, $qr_id_get, $qr_tok_get)) {
        $ditemukan_qr = false;
        foreach ($daftar_tampil as $it_qr) {
            if ((int)$it_qr['jadwal']['id_jadwal'] === $qr_id_get) {
                $ditemukan_qr = true;
                $j_qr = $it_qr['jadwal'];
                $is_on_qr = ((int)($j_qr['is_online'] ?? 0) === 1);
                $bts_qr = !empty($j_qr['batas_jam_finger']) ? $j_qr['batas_jam_finger'] : '08:15:00';
                $lbl_qr = $j_qr['jenis'] . ' - ' . date('d/m/Y', strtotime($j_qr['tanggal'])) . ($is_on_qr ? ' (Online Zoom Tervalidasi)' : ' (QR Tervalidasi)');
                if ($j_qr['tanggal'] !== $tanggal_hari_ini) {
                    echo "window.addEventListener('DOMContentLoaded', function() { alert('Token / QR Code ini hanya berlaku pada tanggal pelaksanaan (" . date('d/m/Y', strtotime($j_qr['tanggal'])) . "). Silakan ajukan melalui Sanggah Apel & Upacara jika diperlukan.'); });";
                } elseif ($jam_sekarang < $jam_buka_web || $jam_sekarang > $bts_qr) {
                    echo "window.addEventListener('DOMContentLoaded', function() { alert('Waktu presensi Apel (" . substr($jam_buka_web, 0, 5) . " - " . substr($bts_qr, 0, 5) . ") telah berakhir atau belum dibuka. Silakan ajukan melalui menu Sanggah Apel & Upacara.'); });";
                } else {
                    echo "window.addEventListener('DOMContentLoaded', function() {
                        document.getElementById('apelQrToken').value = " . json_encode($qr_tok_get) . ";
                        bukaModalAbsenApel({$qr_id_get}, " . json_encode($lbl_qr) . ", 'Hadir', '', true, " . ($is_on_qr ? 'true' : 'false') . ");
                    });";
                }
                break;
            }
        }
        if (!$ditemukan_qr) {
            echo "window.addEventListener('DOMContentLoaded', function() { alert('Jadwal Apel/Upacara tidak ditemukan pada periode ini.'); });";
        }
    } else {
        echo "window.addEventListener('DOMContentLoaded', function() { alert('Token / Link QR Apel tidak valid atau sudah ditutup/diperbarui oleh Admin.'); });";
    }
}
?>
</script>
</body>
</html>
