<?php
// config/apel_upacara_helper.php
// Helper terpadu untuk Pengaturan Metode Absen (Web / Finger / Web & Finger),
// Data Dukung, dan Evaluasi Kehadiran Apel Pagi & Upacara.

function pastikanKolomApelUpacara($koneksi, $tabel, $kolom, $definisi) {
    $cek = @mysqli_query($koneksi, "SHOW COLUMNS FROM `$tabel` LIKE '$kolom'");
    if ($cek && mysqli_num_rows($cek) === 0) {
        @mysqli_query($koneksi, "ALTER TABLE `$tabel` ADD COLUMN `$kolom` $definisi");
    }
}

function siapkanSkemaApelUpacara($koneksi) {
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `pengaturan_apel_upacara` (
        `id` INT PRIMARY KEY,
        `metode_absen` ENUM('Finger','Web','Web & Finger') NOT NULL DEFAULT 'Web & Finger',
        `wajib_data_dukung` TINYINT(1) NOT NULL DEFAULT 1,
        `jam_buka_web` TIME NOT NULL DEFAULT '06:30:00',
        `wajib_lokasi_web` TINYINT(1) NOT NULL DEFAULT 1,
        `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    )");
    pastikanKolomApelUpacara($koneksi, 'pengaturan_apel_upacara', 'jam_buka_web', "TIME NOT NULL DEFAULT '06:30:00'");
    pastikanKolomApelUpacara($koneksi, 'pengaturan_apel_upacara', 'wajib_lokasi_web', "TINYINT(1) NOT NULL DEFAULT 1");
    pastikanKolomApelUpacara($koneksi, 'pengaturan_apel_upacara', 'id_lokasi_wajib', "INT NOT NULL DEFAULT 0");
    mysqli_query($koneksi, "INSERT IGNORE INTO `pengaturan_apel_upacara` (`id`, `metode_absen`, `wajib_data_dukung`, `jam_buka_web`, `wajib_lokasi_web`) VALUES (1, 'Web & Finger', 1, '06:30:00', 1)");

    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `jadwal_apel_upacara` (
        `id_jadwal` INT AUTO_INCREMENT PRIMARY KEY,
        `periode` VARCHAR(7) NOT NULL,
        `tanggal` DATE NOT NULL,
        `jenis` ENUM('Apel','Upacara') NOT NULL DEFAULT 'Apel',
        `keterangan` VARCHAR(150) DEFAULT NULL,
        `batas_jam_finger` TIME DEFAULT '08:15:00',
        `metode_absen` ENUM('Ikuti Pengaturan','Finger','Web','Web & Finger') NOT NULL DEFAULT 'Ikuti Pengaturan',
        UNIQUE KEY `uniq_tgl_jenis` (`tanggal`, `jenis`)
    )");
    pastikanKolomApelUpacara($koneksi, 'jadwal_apel_upacara', 'metode_absen', "VARCHAR(30) NOT NULL DEFAULT 'Ikuti Pengaturan'");
    pastikanKolomApelUpacara($koneksi, 'jadwal_apel_upacara', 'is_online', "TINYINT(1) NOT NULL DEFAULT 0");
    pastikanKolomApelUpacara($koneksi, 'jadwal_apel_upacara', 'qr_token', "VARCHAR(64) DEFAULT NULL");
    pastikanKolomApelUpacara($koneksi, 'jadwal_apel_upacara', 'qr_updated_at', "DATETIME DEFAULT NULL");

    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `log_apel_upacara_pegawai` (
        `id_log` INT AUTO_INCREMENT PRIMARY KEY,
        `id_jadwal` INT NOT NULL,
        `id_pegawai` INT NOT NULL,
        `status_kehadiran` ENUM('Otomatis','Hadir','Tidak Hadir','Izin/Tugas') NOT NULL DEFAULT 'Otomatis',
        `catatan` VARCHAR(255) DEFAULT NULL,
        `metode_absen` VARCHAR(20) DEFAULT NULL,
        `jam_absen_web` DATETIME DEFAULT NULL,
        `file_dukung` VARCHAR(255) DEFAULT NULL,
        `status_verif` ENUM('Menunggu','Disetujui','Ditolak') NOT NULL DEFAULT 'Disetujui',
        UNIQUE KEY `uniq_jadwal_pegawai` (`id_jadwal`, `id_pegawai`)
    )");
    pastikanKolomApelUpacara($koneksi, 'log_apel_upacara_pegawai', 'metode_absen', "VARCHAR(20) DEFAULT NULL");
    pastikanKolomApelUpacara($koneksi, 'log_apel_upacara_pegawai', 'jam_absen_web', "DATETIME DEFAULT NULL");
    pastikanKolomApelUpacara($koneksi, 'log_apel_upacara_pegawai', 'file_dukung', "VARCHAR(255) DEFAULT NULL");
    pastikanKolomApelUpacara($koneksi, 'log_apel_upacara_pegawai', 'status_verif', "ENUM('Menunggu','Disetujui','Ditolak') NOT NULL DEFAULT 'Disetujui'");
    pastikanKolomApelUpacara($koneksi, 'log_apel_upacara_pegawai', 'device_hash', "VARCHAR(64) DEFAULT NULL");

    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `sanggah_apel_upacara` (
        `id_sanggah_au` INT AUTO_INCREMENT PRIMARY KEY,
        `id_jadwal` INT NOT NULL,
        `id_pegawai` INT NOT NULL,
        `jenis_kendala` VARCHAR(60) NOT NULL,
        `status_usulan` ENUM('Hadir','Izin/Tugas') NOT NULL DEFAULT 'Hadir',
        `alasan` TEXT NOT NULL,
        `file_dukung` VARCHAR(255) DEFAULT NULL,
        `status` ENUM('Menunggu','Disetujui','Ditolak') NOT NULL DEFAULT 'Menunggu',
        `catatan_admin` TEXT DEFAULT NULL,
        `diproses_oleh` VARCHAR(100) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
}

function getPengaturanApelUpacara($koneksi) {
    siapkanSkemaApelUpacara($koneksi);
    $q = @mysqli_query($koneksi, "SELECT * FROM pengaturan_apel_upacara WHERE id=1 LIMIT 1");
    if ($q && $r = mysqli_fetch_assoc($q)) {
        return [
            'metode_absen'      => $r['metode_absen'] ?: 'Web & Finger',
            'wajib_data_dukung' => (int)($r['wajib_data_dukung'] ?? 1),
            'jam_buka_web'      => !empty($r['jam_buka_web']) ? $r['jam_buka_web'] : '06:30:00',
            'wajib_lokasi_web'  => (int)($r['wajib_lokasi_web'] ?? 1),
            'id_lokasi_wajib'   => (int)($r['id_lokasi_wajib'] ?? 0)
        ];
    }
    return ['metode_absen' => 'Web & Finger', 'wajib_data_dukung' => 1, 'jam_buka_web' => '06:30:00', 'wajib_lokasi_web' => 1, 'id_lokasi_wajib' => 0];
}

function getMetodeJadwalEfektif($jadwal, $metode_global = 'Web & Finger') {
    $m = $jadwal['metode_absen'] ?? 'Ikuti Pengaturan';
    if ($m !== '' && $m !== 'Ikuti Pengaturan') {
        return $m;
    }
    return $metode_global ?: 'Web & Finger';
}

function pastikanTokenQrJadwal($koneksi, int $id_jadwal, bool $force_rotate = false): string {
    $q = @mysqli_query($koneksi, "SELECT qr_token, qr_updated_at FROM jadwal_apel_upacara WHERE id_jadwal='$id_jadwal' LIMIT 1");
    if ($q && $r = mysqli_fetch_assoc($q)) {
        if (!$force_rotate && !empty($r['qr_token'])) {
            return $r['qr_token'];
        }
    }
    try {
        $tok = bin2hex(random_bytes(8));
    } catch (Exception $e) {
        $tok = md5(uniqid((string)$id_jadwal, true));
    }
    $tok_esc = mysqli_real_escape_string($koneksi, $tok);
    $now = date('Y-m-d H:i:s');
    @mysqli_query($koneksi, "UPDATE jadwal_apel_upacara SET qr_token='$tok_esc', qr_updated_at='$now' WHERE id_jadwal='$id_jadwal'");
    return $tok;
}

function validasiTokenQrJadwal($koneksi, int $id_jadwal, string $token_input): bool {
    $token_input = strtolower(trim($token_input));
    if ($id_jadwal <= 0 || $token_input === '') return false;
    $q = @mysqli_query($koneksi, "SELECT qr_token FROM jadwal_apel_upacara WHERE id_jadwal='$id_jadwal' LIMIT 1");
    if ($q && $r = mysqli_fetch_assoc($q)) {
        $tok_db = strtolower(trim((string)($r['qr_token'] ?? '')));
        return ($tok_db !== '' && hash_equals($tok_db, $token_input));
    }
    return false;
}

function cariJadwalByTokenQr($koneksi, string $token_input, string $tanggal_prioritas = ''): ?array {
    $tok = strtolower(trim($token_input));
    if ($tok === '' || !preg_match('/^[a-z0-9]{6,64}$/', $tok)) return null;
    $tok_esc = mysqli_real_escape_string($koneksi, $tok);
    $order_tgl = ($tanggal_prioritas !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal_prioritas))
        ? "ORDER BY (tanggal = '$tanggal_prioritas') DESC, id_jadwal DESC"
        : "ORDER BY id_jadwal DESC";
    $q = @mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE LOWER(qr_token)='$tok_esc' $order_tgl LIMIT 1");
    if ($q && mysqli_num_rows($q) > 0) {
        return mysqli_fetch_assoc($q);
    }
    return null;
}

/**
 * Evaluasi status kehadiran 1 jadwal apel/upacara untuk 1 pegawai secara seragam
 * di Admin Rekap Apel & Upacara, Admin Remunerasi, dan Portal Pegawai.
 */
function evaluasiKehadiranApelUpacara($jadwal, $ov_row, $ab_row, $metode_global = 'Web & Finger', $is_tubel = false, $tanggal_sekarang = null, $is_libur_shift = false, $jam_masuk_shift_hari = null) {
    $tgl        = $jadwal['tanggal'];
    $batas      = !empty($jadwal['batas_jam_finger']) ? $jadwal['batas_jam_finger'] : '08:15:00';
    $mode       = getMetodeJadwalEfektif($jadwal, $metode_global);
    $ov_status  = $ov_row['status_kehadiran'] ?? ($ov_row['status'] ?? 'Otomatis');
    $ov_cat     = trim($ov_row['catatan'] ?? '');
    $ov_metode  = $ov_row['metode_absen'] ?? '';
    $ov_verif   = $ov_row['status_verif'] ?? 'Disetujui';
    $ov_file    = $ov_row['file_dukung'] ?? '';
    $ov_jam_web = $ov_row['jam_absen_web'] ?? '';

    if ($is_tubel) {
        return [
            'teks'         => 'TUBEL',
            'status_label' => 'Tugas Belajar',
            'is_potong'    => false,
            'override'     => $ov_status,
            'mode'         => $mode,
            'sumber'       => 'Tubel',
            'file_dukung'  => $ov_file,
            'status_verif' => $ov_verif,
            'jam_absen_web'=> $ov_jam_web
        ];
    }

    if ($is_libur_shift) {
        return [
            'teks'         => 'LIBUR SHIFT',
            'status_label' => 'Libur Shift',
            'is_potong'    => false,
            'override'     => $ov_status,
            'mode'         => $mode,
            'sumber'       => 'Shift',
            'file_dukung'  => $ov_file,
            'status_verif' => $ov_verif,
            'jam_absen_web'=> $ov_jam_web
        ];
    }

    // Jika ditolak admin secara eksplisit
    if ($ov_verif === 'Ditolak' || $ov_status === 'Tidak Hadir') {
        return [
            'teks'         => 'WFO',
            'status_label' => ($ov_verif === 'Ditolak') ? 'Ditolak Admin' : 'Tidak Hadir',
            'is_potong'    => true,
            'override'     => 'Tidak Hadir',
            'mode'         => $mode,
            'sumber'       => ($ov_metode === 'Web') ? 'Web (Ditolak)' : 'Manual',
            'file_dukung'  => $ov_file,
            'status_verif' => $ov_verif,
            'jam_absen_web'=> $ov_jam_web
        ];
    }

    // Cek absen Web / Override Manual yang valid
    // Catatan: Jika mode 'Finger', absen Web lama hanya dianggap sah jika sudah Disetujui/Manual;
    // jika mode 'Web' atau 'Web & Finger', absen Web yang Menunggu/Disetujui langsung terhubung otomatis.
    if ($ov_status === 'Hadir' || $ov_status === 'Izin/Tugas') {
        $boleh_pakai_ov = ($ov_metode !== 'Web' || $mode !== 'Finger' || $ov_verif === 'Disetujui');
        if ($boleh_pakai_ov) {
            if ($ov_metode === 'Web') {
                $jam_w = !empty($ov_jam_web) ? date('H:i', strtotime($ov_jam_web)) : '';
                $teks_web = ($ov_status === 'Izin/Tugas') ? 'IZIN WEB' : ('WEB ' . ($jam_w !== '' ? $jam_w : 'h'));
                return [
                    'teks'         => $teks_web,
                    'status_label' => $ov_status . ' (Web' . ($ov_verif === 'Menunggu' ? ' - Menunggu Verif' : '') . ')',
                    'is_potong'    => false,
                    'override'     => $ov_status,
                    'mode'         => $mode,
                    'sumber'       => 'Web',
                    'file_dukung'  => $ov_file,
                    'status_verif' => $ov_verif,
                    'jam_absen_web'=> $ov_jam_web
                ];
            }
            $def_txt = ($ov_status === 'Izin/Tugas') ? 'DINAS LUAR' : 'h';
            $teks_ov = ($ov_cat !== '' && $ov_cat !== 'Import Excel') ? $ov_cat : $def_txt;
            return [
                'teks'         => $teks_ov,
                'status_label' => $ov_status,
                'is_potong'    => false,
                'override'     => $ov_status,
                'mode'         => $mode,
                'sumber'       => 'Manual',
                'file_dukung'  => $ov_file,
                'status_verif' => $ov_verif,
                'jam_absen_web'=> $ov_jam_web
            ];
        }
    }

    // Cek status Izin / Dinas / Cuti / Sakit yang sudah Disetujui Admin (termasuk yang sudah dijadwalkan jauh-jauh hari)
    if ($ab_row) {
        $st_pre = !empty($ab_row['status_kerja']) ? $ab_row['status_kerja'] : ($ab_row['status'] ?? '');
        $sv_pre = trim((string)($ab_row['status_verif'] ?? ''));
        if (!in_array($sv_pre, ['Menunggu', 'Ditolak'], true) && in_array($st_pre, ['Dinas Luar', 'Dinas Dalam', 'Cuti', 'Sakit', 'Izin'], true)) {
            return [
                'teks'         => strtoupper($st_pre),
                'status_label' => 'Izin/Tugas (' . $st_pre . ')',
                'is_potong'    => false,
                'override'     => $ov_status,
                'mode'         => $mode,
                'sumber'       => 'Absensi',
                'file_dukung'  => $ov_file,
                'status_verif' => $ov_verif,
                'jam_absen_web'=> $ov_jam_web
            ];
        }
    }

    // Jika pegawai terjadwal Shift Siang / Malam (jam masuk shift > batas jam apel/upacara), otomatis bebas potongan (0%)
    if ($jam_masuk_shift_hari !== null && $jam_masuk_shift_hari !== '' && strtotime($jam_masuk_shift_hari) > strtotime($batas)) {
        $jm_lbl_sh = substr($jam_masuk_shift_hari, 0, 5);
        return [
            'teks'         => 'SHIFT ' . $jm_lbl_sh,
            'status_label' => 'Bebas Apel (Shift ' . $jm_lbl_sh . ')',
            'is_potong'    => false,
            'override'     => $ov_status,
            'mode'         => $mode,
            'sumber'       => 'Shift',
            'file_dukung'  => $ov_file,
            'status_verif' => $ov_verif,
            'jam_absen_web'=> $ov_jam_web
        ];
    }

    // Jika tanggal jadwal belum terjadi (misal dijadwalkan 2 hari atau 1 minggu sebelumnya), tampilkan Terjadwal & bebas potongan (0%) di Admin maupun Pegawai
    $tgl_acuan_au = ($tanggal_sekarang !== null && $tanggal_sekarang !== '') ? $tanggal_sekarang : date('Y-m-d');
    if ($tgl > $tgl_acuan_au) {
        return [
            'teks'         => 'TERJADWAL',
            'status_label' => 'Terjadwal',
            'is_potong'    => false,
            'override'     => $ov_status,
            'mode'         => $mode,
            'sumber'       => '-',
            'file_dukung'  => $ov_file,
            'status_verif' => $ov_verif,
            'jam_absen_web'=> $ov_jam_web
        ];
    }

    // Cek status Izin / Dinas / Cuti / Sakit dari tabel absensi (berlaku untuk semua mode, wajib sudah Disetujui Admin)
    if ($ab_row) {
        $st = !empty($ab_row['status_kerja']) ? $ab_row['status_kerja'] : ($ab_row['status'] ?? '');
        $jm = $ab_row['jam_masuk'] ?? '';
        $sv_ab = trim((string)($ab_row['status_verif'] ?? ''));
        $ab_belum_acc = in_array($sv_ab, ['Menunggu', 'Ditolak'], true);

        if (!$ab_belum_acc && in_array($st, ['Dinas Luar', 'Dinas Dalam', 'Cuti', 'Sakit', 'Izin'])) {
            return [
                'teks'         => strtoupper($st),
                'status_label' => 'Izin/Tugas (' . $st . ')',
                'is_potong'    => false,
                'override'     => $ov_status,
                'mode'         => $mode,
                'sumber'       => 'Absensi',
                'file_dukung'  => $ov_file,
                'status_verif' => $ov_verif,
                'jam_absen_web'=> $ov_jam_web
            ];
        }

        // Cek Finger hanya jika mode mengizinkan Finger ('Finger' atau 'Web & Finger')
        if ($mode !== 'Web') {
            if (!empty($jm)) {
                $tepat_finger = (strtotime($jm) <= strtotime($batas));
                return [
                    'teks'         => substr($jm, 0, 8),
                    'status_label' => $tepat_finger ? 'Hadir (Finger)' : 'Tidak Hadir (Telat Finger)',
                    'is_potong'    => !$tepat_finger,
                    'override'     => $ov_status,
                    'mode'         => $mode,
                    'sumber'       => 'Finger',
                    'file_dukung'  => $ov_file,
                    'status_verif' => $ov_verif,
                    'jam_absen_web'=> $ov_jam_web
                ];
            }
        }
    }

    return [
        'teks'         => ($mode === 'Web') ? 'BELUM WEB' : 'WFO',
        'status_label' => ($mode === 'Web') ? 'Belum Absen Web' : 'Tidak Hadir',
        'is_potong'    => true,
        'override'     => $ov_status,
        'mode'         => $mode,
        'sumber'       => ($mode === 'Web') ? 'Web' : 'Finger',
        'file_dukung'  => $ov_file,
        'status_verif' => $ov_verif,
        'jam_absen_web'=> $ov_jam_web
    ];
}

/**
 * Sinkronkan otomatis hitungan Apel, Upacara, & Potongan ke penilaian_remunerasi_pegawai
 * setiap kali ada absen web, QR, verifikasi admin, atau ACC sanggah.
 */
function sinkronApelPegawaiKeRemunerasi($koneksi, int $id_pegawai, string $periode_str, string $metode_global = 'Web & Finger'): void {
    $per_esc = mysqli_real_escape_string($koneksi, $periode_str);
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `penilaian_remunerasi_pegawai` (
        `id_nilai` INT AUTO_INCREMENT PRIMARY KEY,
        `periode` VARCHAR(7) NOT NULL,
        `id_pegawai` INT NOT NULL,
        `nilai_kinerja` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
        `pot_disiplin_cuti` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
        `absen_apel` INT NOT NULL DEFAULT 0,
        `absen_upacara` INT NOT NULL DEFAULT 0,
        `absen_apel_upacara` INT NOT NULL DEFAULT 0,
        `pot_apel_upacara` DECIMAL(6,2) NOT NULL DEFAULT 0.00,
        `bobot_pedoman_periode` DECIMAL(6,2) DEFAULT NULL,
        `catatan` VARCHAR(255) DEFAULT NULL,
        UNIQUE KEY `uniq_periode_pegawai` (`periode`, `id_pegawai`)
    )");

    $q_p = @mysqli_query($koneksi, "SELECT is_tugas_belajar FROM pegawai WHERE id_pegawai='$id_pegawai' LIMIT 1");
    $rp  = ($q_p && mysqli_num_rows($q_p) > 0) ? mysqli_fetch_assoc($q_p) : [];
    $is_tubel = ((int)($rp['is_tugas_belajar'] ?? 0) === 1);

    $jad_list = [];
    $q_j = @mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$per_esc' ORDER BY tanggal ASC");
    if ($q_j) {
        while ($rj = mysqli_fetch_assoc($q_j)) $jad_list[] = $rj;
    }

    $ov_map = []; $ab_map = []; $ls_map = []; $jm_sh_map = [];
    if (!empty($jad_list)) {
        $ids_j = implode(',', array_column($jad_list, 'id_jadwal'));
        $q_ov = @mysqli_query($koneksi, "SELECT * FROM log_apel_upacara_pegawai WHERE id_pegawai='$id_pegawai' AND id_jadwal IN ($ids_j)");
        if ($q_ov) { while ($rov = mysqli_fetch_assoc($q_ov)) $ov_map[(int)$rov['id_jadwal']] = $rov; }

        $tgl_in = "'" . implode("','", array_unique(array_column($jad_list, 'tanggal'))) . "'";
        $q_ab = @mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal IN ($tgl_in)");
        if ($q_ab) { while ($rab = mysqli_fetch_assoc($q_ab)) $ab_map[$rab['tanggal']] = $rab; }

        $q_ls1 = @mysqli_query($koneksi, "SELECT jsp.tanggal, jsp.is_libur, jk.jam_masuk_sen_kam, jk.jam_masuk_jumat
                                          FROM jadwal_shift_pegawai jsp
                                          LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam
                                          WHERE jsp.id_pegawai='$id_pegawai' AND jsp.tanggal IN ($tgl_in)");
        if ($q_ls1) {
            while ($rls1 = mysqli_fetch_assoc($q_ls1)) {
                if ((int)$rls1['is_libur'] === 1) {
                    $ls_map[$rls1['tanggal']] = true;
                } else {
                    $is_j_au = ((int)date('N', strtotime($rls1['tanggal'])) === 5);
                    $jm_au_s = ($is_j_au && !empty($rls1['jam_masuk_jumat'])) ? $rls1['jam_masuk_jumat'] : ($rls1['jam_masuk_sen_kam'] ?? '');
                    if (!empty($jm_au_s)) $jm_sh_map[$rls1['tanggal']] = $jm_au_s;
                }
            }
        }
        $q_ls2 = @mysqli_query($koneksi, "SELECT tanggal FROM jadwal_libur_shift WHERE id_pegawai='$id_pegawai' AND tanggal IN ($tgl_in)");
        if ($q_ls2) { while ($rls2 = mysqli_fetch_assoc($q_ls2)) $ls_map[$rls2['tanggal']] = true; }
    }

    $absen_apel = 0; $absen_upacara = 0;
    foreach ($jad_list as $j) {
        $id_j = (int)$j['id_jadwal'];
        $tgl_ji = $j['tanggal'];
        $eval = evaluasiKehadiranApelUpacara($j, $ov_map[$id_j] ?? null, $ab_map[$tgl_ji] ?? null, $metode_global, $is_tubel, null, isset($ls_map[$tgl_ji]), $jm_sh_map[$tgl_ji] ?? null);
        if ($eval['is_potong']) {
            if (($j['jenis'] ?? '') === 'Upacara') $absen_upacara++;
            else $absen_apel++;
        }
    }

    include_once __DIR__ . '/tarif_potongan.php';
    $trf_au = getTarifPotonganP2($koneksi);
    $total_gab = $absen_apel + $absen_upacara;
    $total_pot = $is_tubel ? 0.00 : round(($absen_apel * $trf_au['apel']) + ($absen_upacara * $trf_au['upacara']), 2);

    $nk_init_au = $is_tubel ? 100.00 : 0.00;
    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai
        (periode, id_pegawai, nilai_kinerja, absen_apel, absen_upacara, absen_apel_upacara, pot_apel_upacara)
        VALUES ('$per_esc', '$id_pegawai', '$nk_init_au', '$absen_apel', '$absen_upacara', '$total_gab', '$total_pot')
        ON DUPLICATE KEY UPDATE
            absen_apel='$absen_apel',
            absen_upacara='$absen_upacara',
            absen_apel_upacara='$total_gab',
            pot_apel_upacara='$total_pot'");
}
