<?php
// config/notifikasi_pegawai.php
// Mesin Notifikasi Web Otomatis untuk Portal Pegawai (gaya notifikasi HP / YouTube)

function siapkanTabelNotifikasiPegawai($koneksi) {
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `notifikasi_pegawai` (
        `id_notif` INT AUTO_INCREMENT PRIMARY KEY,
        `id_pegawai` INT NOT NULL,
        `judul` VARCHAR(120) NOT NULL,
        `pesan` VARCHAR(255) NOT NULL,
        `tipe` ENUM('info','success','warning','danger') NOT NULL DEFAULT 'info',
        `link_tujuan` VARCHAR(150) DEFAULT 'dashboard.php',
        `unik_key` VARCHAR(100) NOT NULL,
        `is_read` TINYINT(1) NOT NULL DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY `uniq_peg_key` (`id_pegawai`, `unik_key`)
    )");
}

function tambahNotifJikaBelumAda($koneksi, int $id_pegawai, string $unik_key, string $judul, string $pesan, string $tipe = 'info', string $link = 'dashboard.php') {
    $k_esc = mysqli_real_escape_string($koneksi, $unik_key);
    $j_esc = mysqli_real_escape_string($koneksi, $judul);
    $p_esc = mysqli_real_escape_string($koneksi, $pesan);
    $t_esc = mysqli_real_escape_string($koneksi, $tipe);
    $l_esc = mysqli_real_escape_string($koneksi, $link);
    @mysqli_query($koneksi, "INSERT IGNORE INTO notifikasi_pegawai (id_pegawai, judul, pesan, tipe, link_tujuan, unik_key)
        VALUES ('$id_pegawai', '$j_esc', '$p_esc', '$t_esc', '$l_esc', '$k_esc')");
}

function generateNotifikasiOtomatisPegawai($koneksi, int $id_pegawai) {
    if ($id_pegawai <= 0) return ['unread' => 0, 'items' => []];
    siapkanTabelNotifikasiPegawai($koneksi);

    $today = date('Y-m-d');
    $jam_now = date('H:i:s');

    // 1. Pengingat Apel Pagi / Upacara Hari Ini (jika ada jadwal hari ini & belum hadir)
    $cek_jau = @mysqli_query($koneksi, "SHOW TABLES LIKE 'jadwal_apel_upacara'");
    $cek_lau = @mysqli_query($koneksi, "SHOW TABLES LIKE 'log_apel_upacara_pegawai'");
    if ($cek_jau && mysqli_num_rows($cek_jau) > 0) {
        $q_j = @mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE tanggal='$today'");
        if ($q_j) {
            while ($j = mysqli_fetch_assoc($q_j)) {
                $id_j = (int)$j['id_jadwal'];
                $bts  = substr($j['batas_jam_finger'] ?? '08:15:00', 0, 5);
                $sudah_log = false;
                if ($cek_lau && mysqli_num_rows($cek_lau) > 0) {
                    $q_lg = @mysqli_query($koneksi, "SELECT status_kehadiran FROM log_apel_upacara_pegawai WHERE id_jadwal='$id_j' AND id_pegawai='$id_pegawai' LIMIT 1");
                    $sudah_log = ($q_lg && mysqli_num_rows($q_lg) > 0);
                }
                if (!$sudah_log) {
                    $q_ab = @mysqli_query($koneksi, "SELECT jam_masuk, status_kerja, status FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$today' LIMIT 1");
                    $ab = ($q_ab && mysqli_num_rows($q_ab) > 0) ? mysqli_fetch_assoc($q_ab) : null;
                    $sudah_finger = ($ab && !empty($ab['jam_masuk']) && strtotime($ab['jam_masuk']) <= strtotime($j['batas_jam_finger'] ?? '08:15:00'));
                    if (!$sudah_finger) {
                        $jns = $j['jenis'] ?? 'Apel';
                        tambahNotifJikaBelumAda(
                            $koneksi,
                            $id_pegawai,
                            "apel_{$today}_{$id_j}",
                            "Pengingat {$jns} Hari Ini",
                            "Ada jadwal {$jns} hari ini (" . date('d/m/Y') . "), batas jam {$bts}. Segera tap Finger atau absen Web / Scan QR.",
                            'warning',
                            'apel_upacara.php'
                        );
                    }
                }
            }
        }
    }

    // 2. Pengingat Absen Pulang (jika sudah absen masuk WFO/WFH/WFA hari ini, belum pulang, dan jam >= 15:30)
    if ($jam_now >= '15:30:00') {
        $q_ab_now = @mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$today' LIMIT 1");
        if ($q_ab_now && $rab = mysqli_fetch_assoc($q_ab_now)) {
            $sk = strtoupper(trim($rab['status_kerja'] ?? ($rab['status'] ?? '')));
            $jp = !empty($rab['jam_keluar']) ? $rab['jam_keluar'] : ($rab['jam_pulang'] ?? '');
            if (in_array($sk, ['WFO', 'WFH', 'WFA', 'HADIR'], true) && !empty($rab['jam_masuk']) && empty($jp)) {
                tambahNotifJikaBelumAda(
                    $koneksi,
                    $id_pegawai,
                    "pulang_{$today}",
                    "Jangan Lupa Absen Pulang",
                    "Anda sudah absen masuk hari ini (" . substr($rab['jam_masuk'], 0, 5) . ") dan belum melakukan absen pulang.",
                    'info',
                    'dashboard.php'
                );
            }
        }
    }

    // 3. Notifikasi Status Sanggah Absensi (Disetujui / Ditolak 7 hari terakhir)
    $cek_sg = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_absensi'");
    if ($cek_sg && mysqli_num_rows($cek_sg) > 0) {
        $q_sg = @mysqli_query($koneksi, "SELECT id_sanggah, tanggal_absen, status FROM sanggah_absensi
            WHERE id_pegawai='$id_pegawai' AND status IN ('Disetujui','Ditolak')
            AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
        if ($q_sg) {
            while ($rsg = mysqli_fetch_assoc($q_sg)) {
                $st = $rsg['status'];
                $tp = ($st === 'Disetujui') ? 'success' : 'danger';
                tambahNotifJikaBelumAda(
                    $koneksi,
                    $id_pegawai,
                    "sg_abs_{$rsg['id_sanggah']}_{$st}",
                    "Sanggah Absensi {$st}",
                    "Pengajuan sanggah absensi tanggal " . date('d/m/Y', strtotime($rsg['tanggal_absen'])) . " telah {$st} oleh Admin.",
                    $tp,
                    'sanggah_absensi.php'
                );
            }
        }
    }

    // 4. Notifikasi Status Sanggah Apel & Upacara
    $cek_sg_au = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_apel_upacara'");
    if ($cek_sg_au && mysqli_num_rows($cek_sg_au) > 0) {
        $q_sga = @mysqli_query($koneksi, "SELECT s.id_sanggah_au, s.status, j.tanggal, j.jenis
            FROM sanggah_apel_upacara s
            INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
            WHERE s.id_pegawai='$id_pegawai' AND s.status IN ('Disetujui','Ditolak')
            AND s.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
        if ($q_sga) {
            while ($rsga = mysqli_fetch_assoc($q_sga)) {
                $st = $rsga['status'];
                $tp = ($st === 'Disetujui') ? 'success' : 'danger';
                tambahNotifJikaBelumAda(
                    $koneksi,
                    $id_pegawai,
                    "sg_au_{$rsga['id_sanggah_au']}_{$st}",
                    "Sanggah {$rsga['jenis']} {$st}",
                    "Pengajuan sanggah {$rsga['jenis']} tanggal " . date('d/m/Y', strtotime($rsga['tanggal'])) . " telah {$st} oleh Admin.",
                    $tp,
                    'apel_upacara.php#sanggah'
                );
            }
        }
    }

    // 5. Notifikasi Status Tukar Shift
    $cek_ts = @mysqli_query($koneksi, "SHOW TABLES LIKE 'pengajuan_tukar_shift'");
    if ($cek_ts && mysqli_num_rows($cek_ts) > 0) {
        $cek_c_pgt = @mysqli_query($koneksi, "SHOW COLUMNS FROM pengajuan_tukar_shift LIKE 'id_pengganti'");
        $has_c_pgt = ($cek_c_pgt && mysqli_num_rows($cek_c_pgt) > 0);
        $cek_c_rek = @mysqli_query($koneksi, "SHOW COLUMNS FROM pengajuan_tukar_shift LIKE 'id_rekan'");
        $has_c_rek = ($cek_c_rek && mysqli_num_rows($cek_c_rek) > 0);
        $cond_ts_peg = "id_pengaju='$id_pegawai'";
        if ($has_c_pgt) $cond_ts_peg .= " OR id_pengganti='$id_pegawai'";
        if ($has_c_rek) $cond_ts_peg .= " OR id_rekan='$id_pegawai'";
        $q_ts = @mysqli_query($koneksi, "SELECT id_tukar, tanggal_tukar, status FROM pengajuan_tukar_shift
            WHERE ($cond_ts_peg) AND status IN ('Disetujui','Ditolak')
            AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)");
        if ($q_ts) {
            while ($rts = mysqli_fetch_assoc($q_ts)) {
                $st = $rts['status'];
                $tp = ($st === 'Disetujui') ? 'success' : 'danger';
                tambahNotifJikaBelumAda(
                    $koneksi,
                    $id_pegawai,
                    "tukar_{$rts['id_tukar']}_{$st}",
                    "Tukar Shift {$st}",
                    "Pengajuan tukar shift tanggal " . date('d/m/Y', strtotime($rts['tanggal_tukar'])) . " telah {$st}.",
                    $tp,
                    'tukar_shift.php'
                );
            }
        }
    }

    // 6. Notifikasi Hasil Verifikasi Berkas (Cuti/Izin/Sakit/WFH/WFA/DL/DD)
    $cek_sv_n = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'status_verif'");
    if ($cek_sv_n && mysqli_num_rows($cek_sv_n) > 0) {
        $st_wajib_n = "'Cuti', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'WFH', 'WFA', 'Sakit'";
        $q_vf_n = @mysqli_query($koneksi, "SELECT id_absensi, tanggal, status_kerja, status, status_verif FROM absensi
            WHERE id_pegawai='$id_pegawai'
            AND (status_kerja IN ($st_wajib_n) OR status IN ($st_wajib_n))
            AND (keterangan IS NULL OR keterangan NOT LIKE 'Digital Office:%')
            AND status_verif IN ('Disetujui','Ditolak')
            AND tanggal >= DATE_SUB('$today', INTERVAL 14 DAY)");
        if ($q_vf_n) {
            while ($rvf = mysqli_fetch_assoc($q_vf_n)) {
                $sv_n = $rvf['status_verif'];
                $jns_n = $rvf['status_kerja'] ?: $rvf['status'];
                $tp_n = ($sv_n === 'Disetujui') ? 'success' : 'danger';
                tambahNotifJikaBelumAda(
                    $koneksi,
                    $id_pegawai,
                    "verif_{$rvf['id_absensi']}_{$sv_n}",
                    "Berkas {$jns_n} {$sv_n}",
                    "Data dukung {$jns_n} tanggal " . date('d/m/Y', strtotime($rvf['tanggal'])) . " telah {$sv_n} oleh Admin.",
                    $tp_n,
                    'riwayat_absensi.php'
                );
            }
        }
    }

    // Ambil daftar notifikasi terbaru (maks 15) & hitung unread
    $items = [];
    $unread = 0;
    $q_all = @mysqli_query($koneksi, "SELECT * FROM notifikasi_pegawai WHERE id_pegawai='$id_pegawai' ORDER BY is_read ASC, created_at DESC LIMIT 15");
    if ($q_all) {
        while ($rn = mysqli_fetch_assoc($q_all)) {
            if ((int)$rn['is_read'] === 0) $unread++;
            $items[] = $rn;
        }
    }
    return ['unread' => $unread, 'items' => $items];
}
