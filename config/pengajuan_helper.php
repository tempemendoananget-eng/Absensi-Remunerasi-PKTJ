<?php
/**
 * Helper Bersama Pengajuan Ketidakhadiran & Penjadwalan Pegawai
 * Digunakan oleh Pegawai/pengajuan.php dan Pegawai/dashboard.php
 */

if (!function_exists('simpanBerkasDataDukung')) {
    function simpanBerkasDataDukung($fileArr, $id_pegawai, $status_kerja) {
        $dir = __DIR__ . "/../uploads/data_dukung/";
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        if (!file_exists($dir . 'index.html')) {
            @file_put_contents($dir . 'index.html', '');
        }
        if (!isset($fileArr) or ($fileArr['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return ['ok' => false, 'msg' => "Berkas data dukung wajib dilampirkan untuk status <b>" . htmlspecialchars($status_kerja) . "</b> (PDF, JPG, JPEG, atau PNG)."];
        }
        if ($fileArr['error'] !== UPLOAD_ERR_OK) {
            return ['ok' => false, 'msg' => "Gagal mengunggah berkas data dukung. Silakan coba lagi."];
        }
        $ext     = strtolower(pathinfo($fileArr['name'], PATHINFO_EXTENSION));
        $allowed = ['pdf', 'jpg', 'jpeg', 'png'];
        if (!in_array($ext, $allowed, true)) {
            return ['ok' => false, 'msg' => "Format berkas data dukung harus PDF, JPG, JPEG, atau PNG."];
        }
        if ($ext === 'pdf') {
            if ((int)$fileArr['size'] > 2 * 1024 * 1024) {
                return ['ok' => false, 'msg' => "Ukuran berkas PDF maksimal 2 MB."];
            }
        } elseif ((int)$fileArr['size'] > 5 * 1024 * 1024) {
            return ['ok' => false, 'msg' => "Ukuran foto data dukung maksimal 5 MB."];
        }
        if (function_exists('finfo_open')) {
            $finfo = @finfo_open(FILEINFO_MIME_TYPE);
            $mime  = $finfo ? @finfo_file($finfo, $fileArr['tmp_name']) : '';
            if ($finfo) @finfo_close($finfo);
            $mime_map = [
                'pdf'  => ['application/pdf'],
                'jpg'  => ['image/jpeg', 'image/pjpeg'],
                'jpeg' => ['image/jpeg', 'image/pjpeg'],
                'png'  => ['image/png'],
            ];
            if (!empty($mime) && isset($mime_map[$ext]) && !in_array($mime, $mime_map[$ext], true)) {
                return ['ok' => false, 'msg' => "Isi berkas tidak sesuai dengan format ekstensi (MIME tidak valid)."];
            }
        }
        $slug = preg_replace('/[^a-z0-9_]/', '_', strtolower($status_kerja));
        $base = "dukung_" . (int)$id_pegawai . "_" . $slug . "_" . date('Ymd_His') . "_" . rand(100, 999);

        // Kompresi otomatis gambar (JPG/JPEG/PNG) agar hemat kapasitas server (~150-250 KB)
        if (in_array($ext, ['jpg', 'jpeg', 'png'], true) && function_exists('imagecreatetruecolor')) {
            $src = ($ext === 'png' && function_exists('imagecreatefrompng'))
                ? @imagecreatefrompng($fileArr['tmp_name'])
                : (function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($fileArr['tmp_name']) : false);
            if ($src) {
                $ow = imagesx($src);
                $oh = imagesy($src);
                $maxW = 1280;
                if ($ow > $maxW && $oh > 0) {
                    $nw = $maxW;
                    $nh = (int)round($oh * ($maxW / $ow));
                } else {
                    $nw = $ow;
                    $nh = $oh;
                }
                $dst = imagecreatetruecolor($nw, $nh);
                $white = imagecolorallocate($dst, 255, 255, 255);
                imagefill($dst, 0, 0, $white);
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $ow, $oh);
                $nama_jpg = $base . ".jpg";
                $saved = @imagejpeg($dst, $dir . $nama_jpg, 75);
                imagedestroy($src);
                imagedestroy($dst);
                if ($saved && file_exists($dir . $nama_jpg)) {
                    @chmod($dir . $nama_jpg, 0644);
                    return ['ok' => true, 'file' => $nama_jpg];
                }
            }
        }

        $nama = $base . "." . $ext;
        if (!move_uploaded_file($fileArr['tmp_name'], $dir . $nama)) {
            return ['ok' => false, 'msg' => "Gagal menyimpan berkas data dukung ke server."];
        }
        @chmod($dir . $nama, 0644);
        return ['ok' => true, 'file' => $nama];
    }
}

if (!function_exists('getAturanJamKerjaHariIni')) {
    function getAturanJamKerjaHariIni($koneksi, $id_pegawai, $tanggal) {
        $id_pegawai = (int)$id_pegawai;
        $hari_eng   = date('D', strtotime($tanggal));
        $is_jumat   = ($hari_eng == 'Fri');

        $qp = mysqli_query($koneksi, "SELECT tipe_kerja, unit_shift FROM pegawai WHERE id_pegawai='$id_pegawai' LIMIT 1");
        $dp = $qp ? mysqli_fetch_assoc($qp) : [];
        $tipe_kerja = $dp['tipe_kerja'] ?? 'Reguler';

        // 1. PRIORITAS UTAMA: Cek plotting jadwal spesifik dari menu Master Jadwal
        $q_shift = mysqli_query($koneksi, "SELECT jsp.is_libur, jsp.id_jam AS plot_id_jam, jk.* 
                                           FROM jadwal_shift_pegawai jsp 
                                           LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam 
                                           WHERE jsp.id_pegawai='$id_pegawai' AND jsp.tanggal='$tanggal' LIMIT 1");
        if ($q_shift and mysqli_num_rows($q_shift) > 0) {
            $ds = mysqli_fetch_assoc($q_shift);
            if ((int)$ds['is_libur'] == 1) {
                return ['tipe_kerja' => 'Shift', 'status_hari' => 'Libur', 'id_jam' => 0, 'nama_jadwal' => 'Libur Shift', 'jam_masuk' => null, 'jam_pulang' => null, 'toleransi' => 0, 'lintas_hari' => 0];
            }
            if (!empty($ds['plot_id_jam'])) {
                $jm_sk  = $ds['jam_masuk_sen_kam'] ?? ($ds['jam_masuk_senin_kamis'] ?? ($ds['jam_masuk'] ?? '08:00:00'));
                $jp_sk  = $ds['jam_pulang_sen_kam'] ?? ($ds['jam_pulang_senin_kamis'] ?? ($ds['jam_pulang'] ?? '16:00:00'));
                $jm_act = ($is_jumat and !empty($ds['jam_masuk_jumat'])) ? $ds['jam_masuk_jumat'] : $jm_sk;
                $jp_act = ($is_jumat and !empty($ds['jam_pulang_jumat'])) ? $ds['jam_pulang_jumat'] : $jp_sk;
                $is_lh  = ((int)($ds['lintas_hari'] ?? 0) === 1 or strtotime($jp_act) < strtotime($jm_act)) ? 1 : 0;

                return [
                    'tipe_kerja'  => 'Shift',
                    'status_hari' => 'Kerja',
                    'id_jam'      => (int)$ds['plot_id_jam'],
                    'nama_jadwal' => $ds['nama_jadwal'] ?? 'Shift',
                    'jam_masuk'   => $jm_act,
                    'jam_pulang'  => $jp_act,
                    'toleransi'   => (int)($ds['toleransi_telat'] ?? ($ds['toleransi'] ?? 0)),
                    'lintas_hari' => $is_lh
                ];
            }
        }

        // 2. Jika tipe kerja Shift namun tanggal ini masih "- Default -", ambil shift default sesuai unit
        if ($tipe_kerja == 'Shift') {
            $unit_peg_d = mysqli_real_escape_string($koneksi, ($dp['unit_shift'] ?? 'Pusbangkar') === 'Poliklinik' ? 'Poliklinik' : 'Pusbangkar');
            $q_def_s = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='Shift' AND (unit_shift='$unit_peg_d' OR unit_shift='Semua' OR unit_shift='' OR unit_shift IS NULL) ORDER BY (unit_shift='$unit_peg_d') DESC, id_jam ASC LIMIT 1");
            if (!$q_def_s || mysqli_num_rows($q_def_s) === 0) {
                $q_def_s = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='Shift' ORDER BY id_jam ASC LIMIT 1");
            }
            if ($q_def_s and $ds = mysqli_fetch_assoc($q_def_s)) {
                $jm_sk  = $ds['jam_masuk_sen_kam'] ?? ($ds['jam_masuk_senin_kamis'] ?? ($ds['jam_masuk'] ?? '08:00:00'));
                $jp_sk  = $ds['jam_pulang_sen_kam'] ?? ($ds['jam_pulang_senin_kamis'] ?? ($ds['jam_pulang'] ?? '16:00:00'));
                $jm_act = ($is_jumat and !empty($ds['jam_masuk_jumat'])) ? $ds['jam_masuk_jumat'] : $jm_sk;
                $jp_act = ($is_jumat and !empty($ds['jam_pulang_jumat'])) ? $ds['jam_pulang_jumat'] : $jp_sk;
                $is_lh  = ((int)($ds['lintas_hari'] ?? 0) === 1 or strtotime($jp_act) < strtotime($jm_act)) ? 1 : 0;

                return [
                    'tipe_kerja'  => 'Shift',
                    'status_hari' => 'Kerja',
                    'id_jam'      => (int)($ds['id_jam'] ?? 0),
                    'nama_jadwal' => $ds['nama_jadwal'] ?? 'Shift',
                    'jam_masuk'   => $jm_act,
                    'jam_pulang'  => $jp_act,
                    'toleransi'   => (int)($ds['toleransi_telat'] ?? ($ds['toleransi'] ?? 0)),
                    'lintas_hari' => $is_lh
                ];
            }
        }

        // 3. Aturan Reguler (Sabtu & Minggu Libur)
        if (in_array($hari_eng, ['Sat', 'Sun'])) {
            return ['tipe_kerja' => 'Reguler', 'status_hari' => 'Libur', 'id_jam' => 0, 'nama_jadwal' => 'Libur Akhir Pekan', 'jam_masuk' => null, 'jam_pulang' => null, 'toleransi' => 0, 'lintas_hari' => 0];
        }

        $kat_reguler = 'Normal';
        $q_rm_cek = @mysqli_query($koneksi, "SELECT mode_ramadhan, ramadhan_mulai, ramadhan_selesai FROM pengaturan WHERE id=1 LIMIT 1");
        if ($q_rm_cek and $rm_d = mysqli_fetch_assoc($q_rm_cek)) {
            if ((int)($rm_d['mode_ramadhan'] ?? 0) === 1) {
                $rm_m = $rm_d['ramadhan_mulai'] ?? '';
                $rm_s = $rm_d['ramadhan_selesai'] ?? '';
                if (($rm_m === '' and $rm_s === '') or ($tanggal >= $rm_m and $tanggal <= $rm_s)) {
                    $kat_reguler = 'Ramadhan';
                }
            }
        }

        $q_norm = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_reguler' ORDER BY id_jam ASC LIMIT 1");
        if ((!$q_norm or mysqli_num_rows($q_norm) == 0) and $kat_reguler === 'Ramadhan') {
            $q_norm = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='Normal' ORDER BY id_jam ASC LIMIT 1");
        }
        $dn = ($q_norm and mysqli_num_rows($q_norm) > 0) ? mysqli_fetch_assoc($q_norm) : [];
        $jm_sk  = $dn['jam_masuk_sen_kam'] ?? ($dn['jam_masuk_senin_kamis'] ?? ($dn['jam_masuk'] ?? '08:00:00'));
        $jp_sk  = $dn['jam_pulang_sen_kam'] ?? ($dn['jam_pulang_senin_kamis'] ?? ($dn['jam_pulang'] ?? '16:00:00'));
        $jm_act = ($is_jumat and !empty($dn['jam_masuk_jumat'])) ? $dn['jam_masuk_jumat'] : $jm_sk;
        $jp_act = ($is_jumat and !empty($dn['jam_pulang_jumat'])) ? $dn['jam_pulang_jumat'] : $jp_sk;
        $is_lh  = ((int)($dn['lintas_hari'] ?? 0) === 1 or strtotime($jp_act) < strtotime($jm_act)) ? 1 : 0;

        return [
            'tipe_kerja'  => 'Reguler',
            'status_hari' => 'Kerja',
            'id_jam'      => (int)($dn['id_jam'] ?? 0),
            'nama_jadwal' => $dn['nama_jadwal'] ?? 'Reguler',
            'jam_masuk'   => $jm_act,
            'jam_pulang'  => $jp_act,
            'toleransi'   => (int)($dn['toleransi_telat'] ?? ($dn['toleransi'] ?? 0)),
            'lintas_hari' => $is_lh
        ];
    }
}

if (!function_exists('prosesPengajuanKetidakhadiran')) {
    function prosesPengajuanKetidakhadiran($koneksi, int $id_pegawai, array $post, array $files): array {
        $allowed_statuses = ['WFH', 'WFA', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'Sakit', 'Cuti'];
        $status = trim((string)($post['status_kerja'] ?? ''));
        if (!in_array($status, $allowed_statuses, true)) {
            return ['ok' => false, 'msg' => 'Jenis pengajuan tidak valid.'];
        }

        $today   = date('Y-m-d');
        $ket_raw = trim((string)($post['keterangan'] ?? ''));
        $tgl_mulai   = trim((string)($post['tanggal_mulai'] ?? $today));
        $tgl_selesai = trim((string)($post['tanggal_selesai'] ?? $tgl_mulai));
        $daftar_tgl_acak = [];

        if (in_array($status, ['WFH', 'WFA'], true)) {
            $raw_acak = explode(',', (string)($post['tanggal_acak_list'] ?? ''));
            foreach ($raw_acak as $ta) {
                $ta = trim($ta);
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ta)) {
                    $daftar_tgl_acak[$ta] = $ta;
                }
            }
            ksort($daftar_tgl_acak);
            $daftar_tgl_acak = array_values($daftar_tgl_acak);
            if (empty($daftar_tgl_acak)) {
                return ['ok' => false, 'msg' => "Pilih minimal 1 tanggal untuk pengajuan $status."];
            }
            $tgl_mulai   = $daftar_tgl_acak[0];
            $tgl_selesai = end($daftar_tgl_acak);
        } else {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_mulai)) $tgl_mulai = $today;
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_selesai)) $tgl_selesai = $tgl_mulai;
            if (strtotime($tgl_selesai) < strtotime($tgl_mulai)) {
                return ['ok' => false, 'msg' => 'Tanggal selesai tidak boleh lebih awal dari tanggal mulai pengajuan.'];
            }
        }

        $res_dukung = simpanBerkasDataDukung($files['file_dukung'] ?? null, $id_pegawai, $status);
        if (!$res_dukung['ok']) {
            return ['ok' => false, 'msg' => $res_dukung['msg']];
        }
        $f_dukung = mysqli_real_escape_string($koneksi, $res_dukung['file']);

        $ket_final = $ket_raw;
        if (in_array($status, ['WFH', 'WFA'], true) && count($daftar_tgl_acak) > 1) {
            $lbl_acak = implode(', ', array_map(fn($t) => date('d/m', strtotime($t)), $daftar_tgl_acak));
            $ket_final = ($ket_final !== '') ? "$ket_final (Tgl: $lbl_acak)" : "Tgl: $lbl_acak";
        } elseif (!in_array($status, ['WFH', 'WFA'], true) && $tgl_mulai !== $tgl_selesai) {
            $info_tgl = "Pengajuan " . date('d/m/Y', strtotime($tgl_mulai)) . " s.d. " . date('d/m/Y', strtotime($tgl_selesai));
            $ket_final = ($ket_final !== '') ? "$ket_final ($info_tgl)" : $info_tgl;
        }
        $ket = mysqli_real_escape_string($koneksi, $ket_final);

        $q_cols_abs = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
        $kolom_meta = [];
        if ($q_cols_abs) {
            while ($ca = mysqli_fetch_assoc($q_cols_abs)) {
                $kolom_meta[$ca['Field']] = $ca;
            }
        }
        $col_pulang = isset($kolom_meta['jam_pulang']) ? 'jam_pulang' : 'jam_keluar';

        $libur_rentang = [];
        $q_hl_r = @mysqli_query($koneksi, "SELECT tanggal FROM hari_libur WHERE tanggal BETWEEN '$tgl_mulai' AND '$tgl_selesai'");
        if ($q_hl_r) {
            while ($rhl = mysqli_fetch_assoc($q_hl_r)) {
                $libur_rentang[$rhl['tanggal']] = true;
            }
        }

        $daftar_tgl_proses = [];
        if (in_array($status, ['WFH', 'WFA'], true)) {
            $daftar_tgl_proses = $daftar_tgl_acak;
        } else {
            $curr_ts = strtotime($tgl_mulai);
            $end_ts  = strtotime($tgl_selesai);
            while ($curr_ts <= $end_ts) {
                $tgl_iter    = date('Y-m-d', $curr_ts);
                $aturan_iter = getAturanJamKerjaHariIni($koneksi, $id_pegawai, $tgl_iter);
                $lewati_hari = false;
                if ($tgl_mulai !== $tgl_selesai) {
                    if ($aturan_iter['status_hari'] === 'Libur' || isset($libur_rentang[$tgl_iter])) {
                        $lewati_hari = true;
                    }
                }
                if (!$lewati_hari) {
                    $daftar_tgl_proses[] = $tgl_iter;
                }
                $curr_ts = strtotime('+1 day', $curr_ts);
            }
        }

        if (empty($daftar_tgl_proses)) {
            return ['ok' => false, 'msg' => 'Semua tanggal yang dipilih jatuh pada hari libur/akhir pekan.'];
        }

        $jml_hari_tercatat = 0;
        $tgl_dilewati_wfo  = [];
        $is_wfh_wfa_sub    = in_array($status, ['WFH', 'WFA'], true);
        if (isset($kolom_meta['status']) && stripos((string)($kolom_meta['status']['Type'] ?? ''), 'enum(') !== false) {
            @mysqli_query($koneksi, "ALTER TABLE `absensi` MODIFY COLUMN `status` VARCHAR(40) NOT NULL DEFAULT 'Hadir'");
            $kolom_meta['status']['Type'] = 'varchar(40)';
        }
        $st_fin            = $is_wfh_wfa_sub ? 'Terjadwal' : $status;
        $st_wkt_sub        = $is_wfh_wfa_sub ? '-' : 'Tepat Waktu';
        $status_esc        = mysqli_real_escape_string($koneksi, $status);
        $st_fin_esc        = mysqli_real_escape_string($koneksi, $st_fin);
        $st_wkt_esc        = mysqli_real_escape_string($koneksi, $st_wkt_sub);
        $jam_now           = date('H:i:s');
        $ip_esc            = mysqli_real_escape_string($koneksi, function_exists('getClientIPAbsen') ? getClientIPAbsen() : ($_SERVER['REMOTE_ADDR'] ?? ''));
        $ua_esc            = mysqli_real_escape_string($koneksi, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255));

        foreach ($daftar_tgl_proses as $tgl_iter) {
            $aturan_iter = getAturanJamKerjaHariIni($koneksi, $id_pegawai, $tgl_iter);
            $is_non_kerja = in_array($status, ['Cuti', 'Izin', 'Sakit'], true);
            $jm_simpan = ($is_wfh_wfa_sub || $is_non_kerja) ? "NULL" : (!empty($aturan_iter['jam_masuk']) ? "'" . $aturan_iter['jam_masuk'] . "'" : "'07:30:00'");
            $jp_simpan = ($is_wfh_wfa_sub || $is_non_kerja) ? "NULL" : (!empty($aturan_iter['jam_pulang']) ? "'" . $aturan_iter['jam_pulang'] . "'" : "'16:00:00'");

            $cek = mysqli_query($koneksi, "SELECT id_absensi, status_kerja, jam_masuk FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl_iter' LIMIT 1");
            if ($cek && mysqli_num_rows($cek) > 0) {
                $existing = mysqli_fetch_assoc($cek);
                if (strtoupper(trim($existing['status_kerja'] ?? '')) === 'WFO' && !empty($existing['jam_masuk'])) {
                    $tgl_dilewati_wfo[] = date('d/m/Y', strtotime($tgl_iter));
                    continue;
                }
                $upd_parts = [
                    "status='$st_fin_esc'",
                    "status_kerja='$status_esc'",
                    "status_waktu='$st_wkt_esc'",
                    "keterangan='$ket'",
                    "jam_masuk=$jm_simpan",
                    "`$col_pulang`=$jp_simpan"
                ];
                if (isset($kolom_meta['file_dukung']))  $upd_parts[] = "file_dukung='$f_dukung'";
                if (isset($kolom_meta['status_verif'])) $upd_parts[] = "status_verif='Menunggu'";
                if (isset($kolom_meta['ip_absen']))     $upd_parts[] = "ip_absen='$ip_esc'";
                mysqli_query($koneksi, "UPDATE absensi SET " . implode(', ', $upd_parts) . " WHERE id_absensi='" . (int)$existing['id_absensi'] . "'");
            } else {
                $data_insert = [
                    'id_pegawai'   => "'$id_pegawai'",
                    'tanggal'      => "'$tgl_iter'",
                    'jam_masuk'    => $jm_simpan,
                    $col_pulang    => $jp_simpan,
                    'status'       => "'$st_fin_esc'",
                    'status_kerja' => "'$status_esc'",
                    'status_waktu' => "'$st_wkt_esc'",
                    'id_lokasi'    => "NULL",
                    'keterangan'   => "'$ket'",
                    'lat_absen'    => "'0'",
                    'lng_absen'    => "'0'",
                    'jarak_meter'  => "'0'",
                    'foto_masuk'   => "NULL",
                    'file_dukung'  => "'$f_dukung'",
                    'status_verif' => "'Menunggu'",
                    'ip_absen'     => "'$ip_esc'",
                    'user_agent'   => "'$ua_esc'",
                ];
                foreach ($kolom_meta as $field => $ca) {
                    if ($field === 'id_jam' || $field === 'id_jam_kerja') {
                        $val_jk = (int)($aturan_iter['id_jam'] ?? 0);
                        $data_insert[$field] = ($val_jk > 0) ? "'$val_jk'" : "NULL";
                    } elseif (!isset($data_insert[$field]) && $ca['Null'] === 'NO' && $ca['Default'] === null && strpos($ca['Extra'], 'auto_increment') === false) {
                        $tipe = strtolower($ca['Type']);
                        if (strpos($tipe, 'int') !== false || strpos($tipe, 'decimal') !== false || strpos($tipe, 'float') !== false) {
                            $data_insert[$field] = "'0'";
                        } elseif (strpos($tipe, 'date') !== false) {
                            $data_insert[$field] = "'$tgl_iter'";
                        } elseif (strpos($tipe, 'time') !== false) {
                            $data_insert[$field] = "'$jam_now'";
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

        if ($jml_hari_tercatat === 0) {
            return ['ok' => false, 'msg' => 'Tanggal yang dipilih sudah memiliki absensi WFO (' . implode(', ', $tgl_dilewati_wfo) . ').'];
        }

        $catatan_wfo = !empty($tgl_dilewati_wfo) ? " (Tanggal " . implode(', ', $tgl_dilewati_wfo) . " dilewati karena sudah tercatat WFO)" : "";
        if ($is_wfh_wfa_sub) {
            $lbl_tgl_ok = implode(', ', array_map(fn($t) => date('d/m/Y', strtotime($t)), $daftar_tgl_proses));
            $msg = "Pengajuan <b>$status</b> untuk <b>$jml_hari_tercatat tanggal</b> ($lbl_tgl_ok) berhasil dikirim$catatan_wfo. Setelah disetujui Admin, silakan lakukan <b>Absen Masuk &amp; Pulang</b> pada tanggal tersebut.";
        } else {
            $msg = "Pengajuan <b>$status</b> untuk <b>$jml_hari_tercatat hari kerja</b> (" . date('d/m/Y', strtotime($tgl_mulai)) . " s.d. " . date('d/m/Y', strtotime($tgl_selesai)) . ") berhasil dikirim dan menunggu verifikasi Admin$catatan_wfo.";
        }
        return ['ok' => true, 'msg' => $msg, 'jumlah' => $jml_hari_tercatat];
    }
}
