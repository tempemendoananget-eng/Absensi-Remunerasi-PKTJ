<?php
session_start();
include '../config/koneksi.php';
include '../config/apel_upacara_helper.php';

if (empty($_SESSION['status']) or $_SESSION['status'] !== 'login' or empty($_SESSION['id_pegawai'])) {
    header("Location: ../auth/login.php");
    exit;
}

date_default_timezone_set('Asia/Jakarta');
$id_pegawai = (int)$_SESSION['id_pegawai'];
$halaman_remunerasi_only = !empty($halaman_remunerasi_only);
$bulan      = str_pad((string)((int)($_GET['bulan'] ?? date('m'))), 2, '0', STR_PAD_LEFT);
$tahun      = (int)($_GET['tahun'] ?? date('Y'));

if (isset($_POST['simpan_laporan_wfh_wfa_riwayat'])) {
    $tgl_lap  = mysqli_real_escape_string($koneksi, trim($_POST['tanggal_laporan'] ?? ''));
    $link_lap = trim($_POST['link_laporan_wfa'] ?? '');
    $aksi_lap = (($_POST['aksi_laporan'] ?? 'draft') === 'kirim') ? 'Terkirim' : 'Draft';

    $q_cek_st = mysqli_query($koneksi, "SELECT id_absensi, status_laporan_wfa FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tgl_lap' AND status_kerja IN ('WFH', 'WFA') LIMIT 1");
    $r_cek_st = ($q_cek_st && mysqli_num_rows($q_cek_st) > 0) ? mysqli_fetch_assoc($q_cek_st) : null;

    if (!$r_cek_st) {
        $_SESSION['flash_riw_err'] = "Data WFH/WFA pada tanggal tersebut tidak ditemukan.";
    } elseif (($r_cek_st['status_laporan_wfa'] ?? 'Draft') === 'Terkirim') {
        $_SESSION['flash_riw_err'] = "Laporan harian sudah dikirim (terkunci) dan tidak dapat diubah lagi tanpa izin dari Admin.";
    } elseif ($tgl_lap === '' || !filter_var($link_lap, FILTER_VALIDATE_URL)) {
        $_SESSION['flash_riw_err'] = "Masukkan tautan (URL) Google Drive yang valid (diawali https://).";
    } else {
        $host_lap = strtolower(parse_url($link_lap, PHP_URL_HOST) ?? '');
        if (!in_array($host_lap, ['drive.google.com', 'docs.google.com'], true)) {
            $_SESSION['flash_riw_err'] = "Tautan laporan harus berasal dari Google Drive / Google Docs (drive.google.com atau docs.google.com).";
        } else {
            $link_esc = mysqli_real_escape_string($koneksi, $link_lap);
            mysqli_query($koneksi, "UPDATE absensi SET link_laporan_wfa='$link_esc', status_laporan_wfa='$aksi_lap' WHERE id_absensi='" . (int)$r_cek_st['id_absensi'] . "'");
            $_SESSION['flash_riw_ok'] = ($aksi_lap === 'Terkirim')
                ? "Laporan harian tanggal " . date('d/m/Y', strtotime($tgl_lap)) . " berhasil dikirim & dikunci (tidak dapat diubah tanpa izin Admin)."
                : "Draft laporan harian tanggal " . date('d/m/Y', strtotime($tgl_lap)) . " berhasil disimpan (masih dapat diedit sebelum dikirim).";
        }
    }
    header("Location: riwayat_absensi.php?bulan=" . urlencode($bulan) . "&tahun=" . urlencode((string)$tahun));
    exit;
}

$bulan_esc = mysqli_real_escape_string($koneksi, $bulan);
$tahun_esc = mysqli_real_escape_string($koneksi, (string)$tahun);

$pegawai = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan 
                                                     FROM pegawai p 
                                                     LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan 
                                                     WHERE p.id_pegawai='$id_pegawai'"));
$tipe_kerja = $pegawai['tipe_kerja'] ?? 'Reguler';

// Deteksi kolom jam pulang & kolom relasi jam_kerja
$col_pulang = 'jam_keluar';
$cek_jp = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'jam_pulang'");
if ($cek_jp and mysqli_num_rows($cek_jp) > 0) {
    $col_pulang = 'jam_pulang';
}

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

// Standar jam kerja BLU untuk perhitungan jam kehadiran, keterlambatan & pengurang P2
$jam_masuk_std  = '07:30:00';
$jam_pulang_std = '16:00:00';
$jam_masuk_jum  = '07:30:00';
$jam_pulang_jum = '16:30:00';
$kat_std_riw = 'Normal';
$q_rm_riw = @mysqli_query($koneksi, "SELECT mode_ramadhan FROM pengaturan WHERE id=1 LIMIT 1");
if ($q_rm_riw and $rm_r = mysqli_fetch_assoc($q_rm_riw)) {
    if ((int)($rm_r['mode_ramadhan'] ?? 0) === 1) {
        $kat_std_riw = 'Ramadhan';
    }
}
$q_jk_std = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_std_riw' ORDER BY id_jam ASC LIMIT 1");
if (!$q_jk_std or mysqli_num_rows($q_jk_std) == 0) {
    $q_jk_std = mysqli_query($koneksi, "SELECT * FROM jam_kerja LIMIT 1");
}
$toleransi_telat_riw = 0;
if ($q_jk_std and mysqli_num_rows($q_jk_std) > 0) {
    $jk_s = mysqli_fetch_assoc($q_jk_std);
    $jam_masuk_std  = $jk_s['jam_masuk_senin_kamis'] ?? ($jk_s['jam_masuk_sen_kam'] ?? ($jk_s['jam_masuk'] ?? '07:30:00'));
    $jam_pulang_std = $jk_s['jam_pulang_senin_kamis'] ?? ($jk_s['jam_pulang_sen_kam'] ?? ($jk_s['jam_pulang'] ?? '16:00:00'));
    $jam_masuk_jum  = !empty($jk_s['jam_masuk_jumat']) ? $jk_s['jam_masuk_jumat'] : $jam_masuk_std;
    $jam_pulang_jum = !empty($jk_s['jam_pulang_jumat']) ? $jk_s['jam_pulang_jumat'] : $jam_pulang_std;
    $toleransi_telat_riw = (int)($jk_s['toleransi_telat'] ?? 0) * 60;
}

if (!function_exists('formatDurasiPortal')) {
    function formatDurasiPortal($detik) {
        $detik = max(0, (int) round($detik));
        $jam   = floor($detik / 3600);
        $menit = floor(($detik % 3600) / 60);
        $sisa  = $detik % 60;
        return sprintf("%d:%02d:%02d", $jam, $menit, $sisa);
    }
}

$jk_wfa_riw = null;
$q_wfa_riw = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='WFA' ORDER BY id_jam ASC LIMIT 1");
if ($q_wfa_riw && mysqli_num_rows($q_wfa_riw) > 0) {
    $jk_wfa_riw = mysqli_fetch_assoc($q_wfa_riw);
}

include_once '../config/jadwal_shift_helper.php';
$periode_sh_init = sprintf('%04d-%02d', (int)$tahun, (int)$bulan);
$peta_sh_riw     = muatPetaJadwalShift($koneksi, "tanggal LIKE '$periode_sh_init%'", (int)$id_pegawai);

// Ambil plotting jadwal shift pegawai pada bulan & tahun terpilih (jika tipe kerja = Shift)
$shift_by_tgl = [];
$q_shf = mysqli_query($koneksi, "SELECT jk.*, jsp.*
                                 FROM jadwal_shift_pegawai jsp
                                 LEFT JOIN jam_kerja jk ON jsp.id_jam = jk.id_jam
                                 WHERE jsp.id_pegawai='$id_pegawai'
                                   AND MONTH(jsp.tanggal)='$bulan_esc'
                                   AND YEAR(jsp.tanggal)='$tahun_esc'");
if ($q_shf) {
    while ($rs = mysqli_fetch_assoc($q_shf)) {
        $shift_by_tgl[$rs['tanggal']] = $rs;
    }
}
foreach (($peta_sh_riw['libur'][(int)$id_pegawai] ?? []) as $tgl_lb_only => $_v) {
    if (!isset($shift_by_tgl[$tgl_lb_only])) {
        $shift_by_tgl[$tgl_lb_only] = ['tanggal' => $tgl_lb_only, 'is_libur' => 1];
    }
}

// 1. Ambil seluruh record absensi bulan terpilih, diindeks berdasarkan tanggal (Y-m-d)
$q_abs = mysqli_query($koneksi, "SELECT a.* $sel_jk 
                                 FROM absensi a 
                                 $join_jk
                                 WHERE a.id_pegawai='$id_pegawai' 
                                   AND MONTH(a.tanggal)='$bulan_esc' 
                                   AND YEAR(a.tanggal)='$tahun_esc'
                                   AND NOT (COALESCE(a.status_kerja, a.status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND a.status_verif IN ('Menunggu','Ditolak'))");

$absensi_by_tgl = [];
$tgl_valid_riw  = [];
$stat = [
    'hadir' => 0, 'tepat' => 0, 'telat' => 0, 'hari_pc' => 0, 'izin_sakit' => 0,
    'wfo' => 0, 'wfh' => 0, 'wfa' => 0, 'dd' => 0, 'dl' => 0, 'cuti' => 0, 'sakit' => 0, 'izin' => 0,
    'detik_telat' => 0, 'detik_pc' => 0, 'detik_telat_pc' => 0, 'detik_kerja_aktual' => 0
];
$batas_stat_riw = date('Y-m-d');
if ($q_abs) {
    while ($r = mysqli_fetch_assoc($q_abs)) {
        $absensi_by_tgl[$r['tanggal']] = $r;
        if ($r['tanggal'] > $batas_stat_riw) {
            continue;
        }
        $st_raw = !empty($r['status_kerja']) ? $r['status_kerja'] : ($r['status'] ?? '');
        $st = strtolower($st_raw);
        $sw = strtolower($r['status_waktu'] ?? '');
        $sudah_presensi_wfa = !empty($r['jam_masuk']);

        if ($st === 'wfo' or $st === 'hadir') {
            $stat['wfo']++;
            $stat['hadir']++;
            $tgl_valid_riw[$r['tanggal']] = true;
        } elseif ($st === 'wfh') {
            if ($sudah_presensi_wfa) {
                $stat['wfh']++;
                $stat['hadir']++;
                $tgl_valid_riw[$r['tanggal']] = true;
            }
        } elseif ($st === 'wfa') {
            if ($sudah_presensi_wfa) {
                $stat['wfa']++;
                $stat['hadir']++;
                $tgl_valid_riw[$r['tanggal']] = true;
            }
        } elseif ($st === 'dinas dalam') {
            $stat['dd']++;
            $stat['hadir']++;
            $tgl_valid_riw[$r['tanggal']] = true;
        } elseif ($st === 'dinas luar') {
            $stat['dl']++;
            $stat['hadir']++;
            $tgl_valid_riw[$r['tanggal']] = true;
        } elseif ($st === 'cuti') {
            $stat['cuti']++;
            $stat['izin_sakit']++;
            $tgl_valid_riw[$r['tanggal']] = true;
        } elseif ($st === 'sakit') {
            $stat['sakit']++;
            $stat['izin_sakit']++;
            $tgl_valid_riw[$r['tanggal']] = true;
        } elseif ($st === 'izin') {
            $stat['izin']++;
            $stat['izin_sakit']++;
            $tgl_valid_riw[$r['tanggal']] = true;
        }

        if (in_array($st, ['dinas luar', 'dinas dalam'])) {
            $stat['tepat']++;
        }

        // Hitung keterlambatan, pulang cepat, & durasi kerja aktual (selaras dengan Rekap Absensi & Rekap BLU)
        if ($st === 'wfo' || $st === 'hadir' || (in_array($st, ['wfh', 'wfa']) && $sudah_presensi_wfa)) {
            $hari_abs = date('N', strtotime($r['tanggal']));
            $sh_r = $shift_by_tgl[$r['tanggal']] ?? null;
            $sh_jm_sk = $sh_r ? ($sh_r['jam_masuk_senin_kamis'] ?? ($sh_r['jam_masuk_sen_kam'] ?? ($sh_r['jam_masuk'] ?? ''))) : '';
            $sh_jp_sk = $sh_r ? ($sh_r['jam_pulang_senin_kamis'] ?? ($sh_r['jam_pulang_sen_kam'] ?? ($sh_r['jam_pulang'] ?? ''))) : '';
            $is_lh_riw = false;
            if ($sh_r && !empty($sh_jm_sk)) {
                $jm_target = ($hari_abs == 5 && !empty($sh_r['jam_masuk_jumat'])) ? $sh_r['jam_masuk_jumat'] : $sh_jm_sk;
                $jp_target = ($hari_abs == 5 && !empty($sh_r['jam_pulang_jumat'])) ? $sh_r['jam_pulang_jumat'] : ($sh_jp_sk ?: $jam_pulang_std);
                $tol_r_sec = (int)($sh_r['toleransi_telat'] ?? ($sh_r['toleransi'] ?? 0)) * 60;
                $is_lh_riw = ((int)($sh_r['lintas_hari'] ?? 0) === 1 || strtotime($jp_target) < strtotime($jm_target));
            } elseif (in_array($st, ['wfh', 'wfa']) && $jk_wfa_riw !== null) {
                $wfa_jm_sk = $jk_wfa_riw['jam_masuk_senin_kamis'] ?? ($jk_wfa_riw['jam_masuk_sen_kam'] ?? ($jk_wfa_riw['jam_masuk'] ?? $jam_masuk_std));
                $wfa_jp_sk = $jk_wfa_riw['jam_pulang_senin_kamis'] ?? ($jk_wfa_riw['jam_pulang_sen_kam'] ?? ($jk_wfa_riw['jam_pulang'] ?? $jam_pulang_std));
                $jm_target = ($hari_abs == 5 && !empty($jk_wfa_riw['jam_masuk_jumat'])) ? $jk_wfa_riw['jam_masuk_jumat'] : $wfa_jm_sk;
                $jp_target = ($hari_abs == 5 && !empty($jk_wfa_riw['jam_pulang_jumat'])) ? $jk_wfa_riw['jam_pulang_jumat'] : $wfa_jp_sk;
                $tol_r_sec = (int)($jk_wfa_riw['toleransi_telat'] ?? ($jk_wfa_riw['toleransi'] ?? 0)) * 60;
            } else {
                $jm_target = ($hari_abs == 5) ? $jam_masuk_jum : $jam_masuk_std;
                $jp_target = ($hari_abs == 5) ? $jam_pulang_jum : $jam_pulang_std;
                $tol_r_sec = $toleransi_telat_riw;
            }

            $batas_m_riw = strtotime($jm_target) + $tol_r_sec;
            if (!empty($r['jam_masuk']) and strtotime($r['jam_masuk']) > $batas_m_riw) {
                $dt_t = (strtotime($r['jam_masuk']) - $batas_m_riw);
                $stat['detik_telat'] += $dt_t;
                $stat['detik_telat_pc'] += $dt_t;
                $stat['telat']++;
            } else {
                $stat['tepat']++;
            }
            $jp_r_val = !empty($r[$col_pulang]) ? $r[$col_pulang] : ($r['jam_keluar'] ?? '');
            if (!empty($jp_r_val) && !$is_lh_riw && strtotime($jp_r_val) < strtotime($jp_target)) {
                $dt_p = (strtotime($jp_target) - strtotime($jp_r_val));
                $stat['detik_pc'] += $dt_p;
                $stat['detik_telat_pc'] += $dt_p;
                $stat['hari_pc']++;
            }
            if (!empty($r['jam_masuk']) and !empty($r[$col_pulang])) {
                $t_in  = strtotime('2000-01-01 ' . $r['jam_masuk']);
                $t_out = strtotime('2000-01-01 ' . $r[$col_pulang]);
                if ($t_out < $t_in) $t_out += 86400;
                if ($t_out > $t_in) $stat['detik_kerja_aktual'] += ($t_out - $t_in);
            }
        } elseif (in_array($st, ['dinas luar', 'dinas dalam'])) {
            $jp_dl_val = !empty($r[$col_pulang]) ? $r[$col_pulang] : ($r['jam_keluar'] ?? '');
            if (!empty($r['jam_masuk']) && !empty($jp_dl_val)) {
                $t_in_dl  = strtotime('2000-01-01 ' . $r['jam_masuk']);
                $t_out_dl = strtotime('2000-01-01 ' . $jp_dl_val);
                if ($t_out_dl < $t_in_dl) $t_out_dl += 86400;
                $stat['detik_kerja_aktual'] += ($t_out_dl > $t_in_dl) ? ($t_out_dl - $t_in_dl) : (8 * 3600);
            } else {
                $stat['detik_kerja_aktual'] += (8 * 3600);
            }
        }
    }
}

// Ambil jadwal Normal default untuk pegawai Reguler
$q_norm = mysqli_query($koneksi, "SELECT nama_jadwal, lintas_hari FROM jam_kerja WHERE kategori='Normal' ORDER BY id_jam ASC LIMIT 1");
$d_norm = ($q_norm and mysqli_num_rows($q_norm) > 0) ? mysqli_fetch_assoc($q_norm) : [];
$nama_jadwal_normal = $d_norm['nama_jadwal'] ?? 'Reguler';

// Ambil daftar hari libur nasional jika tabel hari_libur tersedia
$libur_nasional = [];
$cek_hl = mysqli_query($koneksi, "SHOW TABLES LIKE 'hari_libur'");
if ($cek_hl and mysqli_num_rows($cek_hl) > 0) {
    $q_hl = mysqli_query($koneksi, "SELECT tanggal, keterangan FROM hari_libur WHERE MONTH(tanggal)='$bulan_esc' AND YEAR(tanggal)='$tahun_esc'");
    if ($q_hl) {
        while ($rhl = mysqli_fetch_assoc($q_hl)) {
            $libur_nasional[$rhl['tanggal']] = $rhl['keterangan'];
        }
    }
}

// 3. Bangun daftar kalender penuh dari tanggal 1 sampai akhir bulan
$jumlah_hari = cal_days_in_month(CAL_GREGORIAN, (int)$bulan, $tahun);
$hari_ini    = date('Y-m-d');
$nama_hari   = [
    'Sun' => 'Minggu', 'Mon' => 'Senin', 'Tue' => 'Selasa',
    'Wed' => 'Rabu', 'Thu' => 'Kamis', 'Fri' => 'Jumat', 'Sat' => 'Sabtu'
];

$daftar_harian = [];
for ($d = 1; $d <= $jumlah_hari; $d++) {
    $tgl_str  = sprintf('%04d-%02d-%02d', $tahun, (int)$bulan, $d);
    $day_eng  = date('D', strtotime($tgl_str));
    $hari_txt = $nama_hari[$day_eng] ?? '';

    $row = $absensi_by_tgl[$tgl_str] ?? null;
    $shf = $shift_by_tgl[$tgl_str] ?? null;

    if ($row) {
        // Data absensi tersedia
        $jm = !empty($row['jam_masuk']) ? substr($row['jam_masuk'], 0, 5) : '-';
        $jp = !empty($row[$col_pulang]) ? substr($row[$col_pulang], 0, 5) : '-';
        $is_lh = ((int)($row['lintas_hari'] ?? 0) === 1 or ($jm !== '-' and $jp !== '-' and $jp < $jm));

        $detik_kerja_h = 0;
        $telat_mnt_h   = 0;
        $pc_mnt_h      = 0;
        $st_raw_h      = strtolower(!empty($row['status_kerja']) ? $row['status_kerja'] : ($row['status'] ?? ''));

        if ($st_raw_h === 'wfa') {
            $jadwal_txt = 'Work From Anywhere (WFA)';
        } elseif ($st_raw_h === 'wfh') {
            $jadwal_txt = 'Work From Home (WFH)';
        } else {
            $jadwal_txt = !empty($row['nama_jadwal'])
                ? $row['nama_jadwal']
                : (($shf and !empty($shf['nama_jadwal'])) ? $shf['nama_jadwal'] : $tipe_kerja);
        }

        if (in_array($st_raw_h, ['cuti', 'izin', 'sakit'], true)) {
            $jm = '-';
            $jp = '-';
            $detik_kerja_h = 0;
        } elseif (!empty($row['jam_masuk']) and !empty($row[$col_pulang])) {
            $t_in_h  = strtotime('2000-01-01 ' . $row['jam_masuk']);
            $t_out_h = strtotime('2000-01-01 ' . $row[$col_pulang]);
            if ($t_out_h < $t_in_h) $t_out_h += 86400;
            if ($t_out_h > $t_in_h) $detik_kerja_h = $t_out_h - $t_in_h;
        } elseif (in_array($st_raw_h, ['dinas luar', 'dinas dalam'])) {
            $detik_kerja_h = 8 * 3600;
        }

        if (in_array($st_raw_h, ['wfo', 'wfh', 'wfa', 'hadir'])) {
            $hari_h_n = date('N', strtotime($tgl_str));
            $shf_jm_sk = $shf ? ($shf['jam_masuk_senin_kamis'] ?? ($shf['jam_masuk_sen_kam'] ?? ($shf['jam_masuk'] ?? ''))) : '';
            $shf_jp_sk = $shf ? ($shf['jam_pulang_senin_kamis'] ?? ($shf['jam_pulang_sen_kam'] ?? ($shf['jam_pulang'] ?? ''))) : '';
            if ($shf && !empty($shf_jm_sk)) {
                $jm_t_h = ($hari_h_n == 5 && !empty($shf['jam_masuk_jumat'])) ? $shf['jam_masuk_jumat'] : $shf_jm_sk;
                $jp_t_h = ($hari_h_n == 5 && !empty($shf['jam_pulang_jumat'])) ? $shf['jam_pulang_jumat'] : ($shf_jp_sk ?: $jam_pulang_std);
                $tol_mh = (int)($shf['toleransi_telat'] ?? ($shf['toleransi'] ?? 0)) * 60;
            } elseif (in_array($st_raw_h, ['wfh', 'wfa']) && $jk_wfa_riw !== null) {
                $wfa_jm_h = $jk_wfa_riw['jam_masuk_senin_kamis'] ?? ($jk_wfa_riw['jam_masuk_sen_kam'] ?? ($jk_wfa_riw['jam_masuk'] ?? $jam_masuk_std));
                $wfa_jp_h = $jk_wfa_riw['jam_pulang_senin_kamis'] ?? ($jk_wfa_riw['jam_pulang_sen_kam'] ?? ($jk_wfa_riw['jam_pulang'] ?? $jam_pulang_std));
                $jm_t_h = ($hari_h_n == 5 && !empty($jk_wfa_riw['jam_masuk_jumat'])) ? $jk_wfa_riw['jam_masuk_jumat'] : $wfa_jm_h;
                $jp_t_h = ($hari_h_n == 5 && !empty($jk_wfa_riw['jam_pulang_jumat'])) ? $jk_wfa_riw['jam_pulang_jumat'] : $wfa_jp_h;
                $tol_mh = (int)($jk_wfa_riw['toleransi_telat'] ?? ($jk_wfa_riw['toleransi'] ?? 0)) * 60;
            } else {
                $jm_t_h = ($hari_h_n == 5) ? $jam_masuk_jum : $jam_masuk_std;
                $jp_t_h = ($hari_h_n == 5) ? $jam_pulang_jum : $jam_pulang_std;
                $tol_mh = $toleransi_telat_riw;
            }
            $batas_mh = strtotime($jm_t_h) + $tol_mh;
            if (!empty($row['jam_masuk']) and strtotime($row['jam_masuk']) > $batas_mh) {
                $telat_mnt_h = (int)floor((strtotime($row['jam_masuk']) - $batas_mh) / 60);
            }
            if (!empty($row[$col_pulang]) && !$is_lh && strtotime($row[$col_pulang]) < strtotime($jp_t_h)) {
                $pc_mnt_h = (int)floor((strtotime($jp_t_h) - strtotime($row[$col_pulang])) / 60);
            }
        }

        $st_tampil_h = $row['status'] ?? 'Hadir';
        $ketepatan_tampil_h = $row['status_waktu'] ?? '-';
        if (in_array($st_raw_h, ['wfh', 'wfa'], true) && empty($row['jam_masuk'])) {
            $ketepatan_tampil_h = '-';
            if ($tgl_str > $hari_ini) {
                $st_tampil_h = 'Terjadwal ' . strtoupper($st_raw_h);
            } elseif ($tgl_str === $hari_ini) {
                $st_tampil_h = 'Belum Presensi';
            } else {
                $st_tampil_h = 'Tidak Hadir / Alpa';
            }
        }

        $daftar_harian[] = [
            'tanggal'       => $tgl_str,
            'tanggal_fmt'   => date('d/m/Y', strtotime($tgl_str)) . " ($hari_txt)",
            'jadwal'        => $jadwal_txt,
            'is_lh'         => $is_lh,
            'jam_masuk'     => $jm,
            'jam_pulang'    => $jp,
            'detik_kerja'   => $detik_kerja_h,
            'telat_menit'   => $telat_mnt_h,
            'pc_menit'      => $pc_mnt_h,
            'status'        => $st_tampil_h,
            'status_kerja'  => $row['status_kerja'] ?? '',
            'ketepatan'     => $ketepatan_tampil_h,
            'keterangan'         => $row['keterangan'] ?? '-',
            'link_laporan_wfa'   => $row['link_laporan_wfa'] ?? '',
            'status_laporan_wfa' => $row['status_laporan_wfa'] ?? 'Draft',
            'is_libur'           => false,
            'has_record'    => true
        ];
    } else {
        // Tidak ada record absensi pada tanggal tersebut
        $is_libur = false;
        $is_lh    = false;
        $ket_auto = '-';

        if ($tipe_kerja === 'Shift') {
            if ($shf) {
                if ((int)$shf['is_libur'] === 1) {
                    $jadwal_txt = 'Libur Shift';
                    $status_txt = 'Libur Shift';
                    $is_libur   = true;
                } else {
                    $jadwal_txt = $shf['nama_jadwal'] ?? 'Shift Terjadwal';
                    $is_lh      = ((int)($shf['lintas_hari'] ?? 0) === 1);
                    if ($tgl_str > $hari_ini) {
                        $status_txt = 'Belum Berlangsung';
                    } elseif ($tgl_str === $hari_ini) {
                        $status_txt = 'Belum Absen';
                    } else {
                        $status_txt = 'Tidak Hadir / Alpa';
                    }
                }
            } else {
                if (isset($libur_nasional[$tgl_str])) {
                    $jadwal_txt = 'Libur Nasional';
                    $status_txt = 'Libur Nasional';
                    $ket_auto   = $libur_nasional[$tgl_str];
                    $is_libur   = true;
                } elseif (in_array($day_eng, ['Sat', 'Sun'])) {
                    $jadwal_txt = 'Akhir Pekan';
                    $status_txt = 'Libur';
                    $is_libur   = true;
                } else {
                    $jadwal_txt = 'Belum Diplot';
                    $status_txt = ($tgl_str > $hari_ini) ? 'Belum Berlangsung' : (($tgl_str === $hari_ini) ? 'Belum Absen' : 'Tidak Hadir / Alpa');
                }
            }
        } else {
            if (isset($libur_nasional[$tgl_str])) {
                $jadwal_txt = 'Libur Nasional';
                $status_txt = 'Libur Nasional';
                $ket_auto   = $libur_nasional[$tgl_str];
                $is_libur   = true;
            } elseif (in_array($day_eng, ['Sat', 'Sun'])) {
                $jadwal_txt = 'Akhir Pekan';
                $status_txt = 'Libur';
                $is_libur   = true;
            } else {
                $jadwal_txt = $nama_jadwal_normal;
                if ($tgl_str > $hari_ini) {
                    $status_txt = 'Belum Berlangsung';
                } elseif ($tgl_str === $hari_ini) {
                    $status_txt = 'Belum Absen';
                } else {
                    $status_txt = 'Tidak Hadir / Alpa';
                }
            }
        }

        $daftar_harian[] = [
            'tanggal_fmt'  => date('d/m/Y', strtotime($tgl_str)) . " ($hari_txt)",
            'jadwal'       => $jadwal_txt,
            'is_lh'        => $is_lh,
            'jam_masuk'    => '-',
            'jam_pulang'   => '-',
            'detik_kerja'  => 0,
            'telat_menit'  => 0,
            'pc_menit'     => 0,
            'status'       => $status_txt,
            'status_kerja' => '',
            'ketepatan'    => '-',
            'keterangan'   => $ket_auto,
            'is_libur'     => $is_libur,
            'has_record'   => false
        ];
    }
}

$nama_bulan = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

// Hitung metrik Rekap Kehadiran BLU untuk pegawai pada bulan terpilih (sesuai jadwal shift / hari libur)
$periode_riw_ym     = sprintf('%04d-%02d', $tahun, (int)$bulan);
$batas_tgl_riw      = ($periode_riw_ym === date('Y-m')) ? date('Y-m-d') : sprintf('%04d-%02d-%02d', $tahun, (int)$bulan, $jumlah_hari);
$res_hk_riw         = hitungHariWajibDanTkPegawai((int)$tahun, (int)$bulan, $batas_tgl_riw, $tipe_kerja, (int)$id_pegawai, $libur_nasional, $peta_sh_riw['libur'], $peta_sh_riw['kerja'], $tgl_valid_riw);
$hari_kerja_std_bln = $res_hk_riw['hari_wajib'];
// Ambil Detail Pegawai & Data Remunerasi (SKPK) untuk Rincian Pegawai
$q_peg_det = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan, j.kelas_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan WHERE p.id_pegawai='$id_pegawai' LIMIT 1");
$peg_det   = ($q_peg_det && mysqli_num_rows($q_peg_det) > 0) ? mysqli_fetch_assoc($q_peg_det) : [];
$is_tubel_riw  = ((int)($peg_det['is_tugas_belajar'] ?? 0) === 1);
$is_katim_riw  = ((int)($peg_det['is_ketua_tim'] ?? 0) === 1);
$st_kep_riw    = $peg_det['status_kepegawaian'] ?? 'PNS';
$kat_peg_riw   = $peg_det['kategori_pegawai'] ?? 'Tendik';
$kelas_jab_riw = $is_tubel_riw ? '7' : ($is_katim_riw ? '12' : ($peg_det['kelas_jabatan'] ?? '-'));
$nama_jab_riw  = $peg_det['nama_jabatan'] ?? '-';

$detik_per_hari_riw  = ($kat_std_riw === 'Ramadhan') ? 23400 : 27000;
$total_detik_std_bln = $hari_kerja_std_bln * $detik_per_hari_riw;
$tk_bln              = $is_tubel_riw ? 0 : $res_hk_riw['tk'];
$total_detik_kurang  = $is_tubel_riw ? 0 : ($stat['detik_telat_pc'] + ($tk_bln * $detik_per_hari_riw));
$detik_kehadiran_bln = max(0, $total_detik_std_bln - $total_detik_kurang);
$persen_hadir_bln    = ($total_detik_std_bln > 0) ? ($detik_kehadiran_bln / $total_detik_std_bln) * 100 : 100;

// Cek apakah admin mengizinkan tampilan Pengurang & Detail Remunerasi P2 di Portal Pegawai
$izin_tampil_p2 = false;
$bobot_def_pns = 100.0; $bobot_def_cpns = 80.0; $bobot_def_pppk = 20.0; $bobot_def_blu = 100.0;
$q_p2v = @mysqli_query($koneksi, "SELECT * FROM pengaturan WHERE id=1 LIMIT 1");
if ($q_p2v and $rp2v = mysqli_fetch_assoc($q_p2v)) {
    $izin_tampil_p2 = ((int)($rp2v['tampil_p2_pegawai'] ?? 0) === 1);
    $bobot_def_pns  = isset($rp2v['bobot_default_pns'])  ? (float)$rp2v['bobot_default_pns']  : 100.0;
    $bobot_def_cpns = isset($rp2v['bobot_default_cpns']) ? (float)$rp2v['bobot_default_cpns'] : 80.0;
    $bobot_def_pppk = isset($rp2v['bobot_default_pppk']) ? (float)$rp2v['bobot_default_pppk'] : 20.0;
    $bobot_def_blu  = isset($rp2v['bobot_default_blu'])  ? (float)$rp2v['bobot_default_blu']  : 100.0;
}

include_once '../config/tarif_potongan.php';
$tarif_p2_riw = getTarifPotonganP2($koneksi);

$rem_is_archived = false;
$cek_tbl_arsip = @mysqli_query($koneksi, "SHOW TABLES LIKE 'arsip_remunerasi'");
if ($cek_tbl_arsip && mysqli_num_rows($cek_tbl_arsip) > 0) {
    $q_ars_p = mysqli_query($koneksi, "SELECT * FROM arsip_remunerasi WHERE periode='$periode_riw_ym' AND id_pegawai='$id_pegawai' LIMIT 1");
    if ($q_ars_p && mysqli_num_rows($q_ars_p) > 0) {
        $ra_p = mysqli_fetch_assoc($q_ars_p);
        $rem_is_archived = true;
        $rem_detail = [
            'nilai_kinerja'     => (float)$ra_p['nilai_kinerja'],
            'jam_terlambat'     => (int)$ra_p['jam_terlambat'],
            'pot_terlambat'     => (float)$ra_p['pot_terlambat'],
            'pot_tk'            => 0.00,
            'pot_disiplin_cuti' => (float)$ra_p['pot_disiplin_cuti'],
            'absen_apel'        => 0,
            'absen_upacara'     => 0,
            'pot_apel_upacara'  => (float)$ra_p['pot_apel_upacara'],
            'bobot_pedoman'     => (float)$ra_p['bobot_pedoman'],
            'persen_capaian_p2' => (float)$ra_p['persen_capaian_p2'],
            'catatan'           => 'Data Final Terarsip SKPK'
        ];
    }
}

if (!$rem_is_archived) {
    $saved_prp = null;
    $cek_tbl_prp = @mysqli_query($koneksi, "SHOW TABLES LIKE 'penilaian_remunerasi_pegawai'");
    if ($cek_tbl_prp && mysqli_num_rows($cek_tbl_prp) > 0) {
        $q_prp = mysqli_query($koneksi, "SELECT * FROM penilaian_remunerasi_pegawai WHERE periode='$periode_riw_ym' AND id_pegawai='$id_pegawai' LIMIT 1");
        if ($q_prp && mysqli_num_rows($q_prp) > 0) {
            $saved_prp = mysqli_fetch_assoc($q_prp);
        }
    }

    // Hitung Apel & Upacara langsung dari jadwal & log agar real-time
    $au_absen_apel = 0; $au_absen_upacara = 0;
    $set_au_riw = getPengaturanApelUpacara($koneksi);
    $q_jad_r = @mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$periode_riw_ym' AND tanggal <= '$batas_tgl_riw'");
    if ($q_jad_r && mysqli_num_rows($q_jad_r) > 0) {
        while ($jr = mysqli_fetch_assoc($q_jad_r)) {
            $id_jr = (int)$jr['id_jadwal'];
            $tgl_jr = $jr['tanggal'];
            $q_ovr = @mysqli_query($koneksi, "SELECT * FROM log_apel_upacara_pegawai WHERE id_jadwal='$id_jr' AND id_pegawai='$id_pegawai' LIMIT 1");
            $ov_r  = ($q_ovr && mysqli_num_rows($q_ovr) > 0) ? mysqli_fetch_assoc($q_ovr) : null;
            $ab_r    = $absensi_by_tgl[$tgl_jr] ?? null;
            $lsh_r   = isset($peta_sh_riw['libur'][(int)$id_pegawai][$tgl_jr]);
            $jm_sh_r = ambilJamMasukShiftTanggal($peta_sh_riw['kerja'], (int)$id_pegawai, $tgl_jr);
            $ev_r    = evaluasiKehadiranApelUpacara($jr, $ov_r, $ab_r, $set_au_riw['metode_absen'], $is_tubel_riw, null, $lsh_r, $jm_sh_r);
            if ($ev_r['is_potong']) {
                if (($jr['jenis'] ?? '') === 'Upacara') $au_absen_upacara++;
                else $au_absen_apel++;
            }
        }
    } else {
        $au_absen_apel    = $is_tubel_riw ? 0 : (int)($saved_prp['absen_apel'] ?? 0);
        $au_absen_upacara = $is_tubel_riw ? 0 : (int)($saved_prp['absen_upacara'] ?? 0);
    }

    $jam_telat_riw     = ($is_tubel_riw || $stat['detik_telat_pc'] < 3600) ? 0 : (int)floor($stat['detik_telat_pc'] / 3600);
    $pot_telat_riw     = $is_tubel_riw ? 0.00 : round($jam_telat_riw * $tarif_p2_riw['telat_jam'], 2);
    $pot_tk_riw        = $is_tubel_riw ? 0.00 : round($tk_bln * $tarif_p2_riw['tk_hari'], 2);
    $nilai_kinerja_riw = $is_tubel_riw ? 100.00 : ($saved_prp ? (float)$saved_prp['nilai_kinerja'] : 0.00);
    $pot_disiplin_riw  = $is_tubel_riw ? 0.00 : ($saved_prp ? (float)$saved_prp['pot_disiplin_cuti'] : 0.00);
    $pot_apel_riw      = $is_tubel_riw ? 0.00 : round(($au_absen_apel * $tarif_p2_riw['apel']) + ($au_absen_upacara * $tarif_p2_riw['upacara']), 2);

    $sk_up = strtoupper(trim($st_kep_riw));
    $bobot_def_st = ($sk_up === 'CPNS') ? $bobot_def_cpns : (($sk_up === 'PPPK') ? $bobot_def_pppk : ((in_array($sk_up, ['BLU', 'NON-ASN', 'KONTRAK'])) ? $bobot_def_blu : $bobot_def_pns));
    $bobot_pedoman_riw = $is_tubel_riw ? 100.00 : (($saved_prp && $saved_prp['bobot_pedoman_periode'] !== null) ? (float)$saved_prp['bobot_pedoman_periode'] : $bobot_def_st);

    $tot_pengurang_riw = $pot_telat_riw + $pot_tk_riw + $pot_disiplin_riw + $pot_apel_riw;
    $basis_kinerja_riw = ($nilai_kinerja_riw > 0) ? $nilai_kinerja_riw : 100.00;
    $skor_bersih_riw   = max(0, $basis_kinerja_riw - $tot_pengurang_riw);
    $capaian_p2_riw    = $is_tubel_riw ? 100.00 : round(($skor_bersih_riw * $bobot_pedoman_riw) / 100, 2);

    $rem_detail = [
        'nilai_kinerja'     => $nilai_kinerja_riw,
        'jam_terlambat'     => $jam_telat_riw,
        'pot_terlambat'     => $pot_telat_riw + $pot_tk_riw,
        'pot_tk'            => $pot_tk_riw,
        'pot_disiplin_cuti' => $pot_disiplin_riw,
        'absen_apel'        => $au_absen_apel,
        'absen_upacara'     => $au_absen_upacara,
        'pot_apel_upacara'  => $pot_apel_riw,
        'bobot_pedoman'     => $bobot_pedoman_riw,
        'persen_capaian_p2' => $capaian_p2_riw,
        'catatan'           => $saved_prp['catatan'] ?? 'Perhitungan Berjalan (Belum Diarsip)'
    ];
}
$persen_p2_bln = round($rem_detail['pot_terlambat'] + $rem_detail['pot_disiplin_cuti'] + $rem_detail['pot_apel_upacara'], 2);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $halaman_remunerasi_only ? 'Rincian Remunerasi (SKPK / P2)' : 'Daftar Presensi Saya'; ?> - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body>
<?php include 'navbar_pegawai.php'; ?>

<div class="container pb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <?php if ($halaman_remunerasi_only): ?>
                <h4 class="fw-bold mb-0">Rincian Remunerasi (SKPK / P2)</h4>
                <small class="text-muted">Detail jabatan, nilai kinerja, unsur pengurang, dan capaian akhir P2 Anda</small>
            <?php else: ?>
                <h4 class="fw-bold mb-0">Daftar Riwayat Kehadiran Saya</h4>
                <small class="text-muted">Pantau jam masuk, jam pulang, status kehadiran, serta laporan harian WFH/WFA</small>
            <?php endif; ?>
        </div>
        <form method="GET" class="d-flex flex-wrap gap-2">
            <select name="bulan" class="form-select form-select-sm" style="width:auto;">
                <?php foreach ($nama_bulan as $k => $v): ?>
                    <option value="<?= $k; ?>" <?= $bulan == $k ? 'selected' : ''; ?>><?= $v; ?></option>
                <?php endforeach; ?>
            </select>
            <select name="tahun" class="form-select form-select-sm" style="width:auto;">
                <?php
                $thn_maks = max((int)date('Y') + 2, (int)$tahun);
                $thn_min  = min(2024, (int)date('Y') - 2, (int)$tahun);
                for ($y = $thn_maks; $y >= $thn_min; $y--): ?>
                    <option value="<?= $y; ?>" <?= $tahun == $y ? 'selected' : ''; ?>><?= $y; ?></option>
                <?php endfor; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">Tampilkan</button>
            <?php if ($halaman_remunerasi_only): ?>
                <a href="riwayat_absensi.php?bulan=<?= urlencode($bulan); ?>&tahun=<?= urlencode((string)$tahun); ?>" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-calendar-check me-1"></i>Daftar Presensi
                </a>
            <?php else: ?>
                <a href="remunerasi.php?bulan=<?= urlencode($bulan); ?>&tahun=<?= urlencode((string)$tahun); ?>" class="btn btn-outline-primary btn-sm fw-semibold">
                    <i class="bi bi-cash-coin me-1"></i>Rincian P2 &rarr;
                </a>
            <?php endif; ?>
        </form>
    </div>

    <?php if (!$halaman_remunerasi_only): ?>
    <!-- Ringkasan Kehadiran Bulanan (Terlambat & Pulang Cepat Dipisah) -->
    <div class="row g-3 mb-3">
        <div class="<?= $izin_tampil_p2 ? 'col-6 col-lg-3' : 'col-6 col-md-4'; ?>">
            <div class="card card-modern h-100 border-start border-4 border-danger">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold"><i class="bi bi-clock-history me-1 text-danger"></i>Terlambat</div>
                    <h4 class="fw-bold mb-1 mt-1 text-danger"><?= formatDurasiPortal($stat['detik_telat']); ?></h4>
                    <div class="small text-muted">Terlambat: <b><?= $stat['telat']; ?></b> hari</div>
                </div>
            </div>
        </div>
        <div class="<?= $izin_tampil_p2 ? 'col-6 col-lg-3' : 'col-6 col-md-4'; ?>">
            <div class="card card-modern h-100 border-start border-4 border-warning">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold"><i class="bi bi-box-arrow-right me-1 text-warning-emphasis"></i>Pulang Cepat</div>
                    <h4 class="fw-bold mb-1 mt-1 text-warning-emphasis"><?= formatDurasiPortal($stat['detik_pc']); ?></h4>
                    <div class="small text-muted">Pulang cepat: <b><?= $stat['hari_pc']; ?></b> hari</div>
                </div>
            </div>
        </div>
        <?php if ($izin_tampil_p2): ?>
        <div class="col-6 col-lg-3">
            <div class="card card-modern h-100 border-start border-4 border-primary">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold"><i class="bi bi-percent me-1 text-primary"></i>Pengurang P2</div>
                    <h4 class="fw-bold mb-1 mt-1 <?= $persen_p2_bln >= 5 ? 'text-danger' : 'text-dark'; ?>"><?= number_format($persen_p2_bln, 2, ',', '.'); ?>%</h4>
                    <div class="small text-muted">TK: <b class="text-danger"><?= $tk_bln; ?></b> hari</div>
                </div>
            </div>
        </div>
        <?php endif; ?>
        <div class="<?= $izin_tampil_p2 ? 'col-6 col-lg-3' : 'col-12 col-md-4'; ?>">
            <div class="card card-modern h-100 border-start border-4 border-success">
                <div class="card-body p-3">
                    <div class="text-muted small fw-semibold"><i class="bi bi-check-circle me-1 text-success"></i>Hadir Efektif (H)</div>
                    <h4 class="fw-bold mb-1 mt-1 text-success"><?= $stat['hadir']; ?> <small class="fs-6 fw-normal text-muted">/ <?= $hari_kerja_std_bln; ?> hr</small></h4>
                    <div class="small text-muted">Tepat: <b><?= $stat['tepat']; ?></b> &bull; I/S/C: <b><?= $stat['izin_sakit']; ?></b> &bull; TK: <b class="text-danger"><?= $tk_bln; ?></b></div>
                </div>
            </div>
        </div>
    </div>

    <!-- Rincian Status Kehadiran -->
    <div class="card card-modern mb-4">
        <div class="card-body py-2 px-3 d-flex flex-wrap align-items-center justify-content-between gap-2 small">
            <span class="fw-bold text-muted"><i class="bi bi-bar-chart-line me-1"></i>Rincian Status Bulan <?= $nama_bulan[$bulan] ?? $bulan; ?>:</span>
            <div class="d-flex flex-wrap gap-2">
                <span class="badge bg-success-subtle text-success border border-success-subtle">WFO: <?= $stat['wfo']; ?></span>
                <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">WFH: <?= $stat['wfh']; ?></span>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">WFA: <?= $stat['wfa']; ?></span>
                <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle">DD: <?= $stat['dd']; ?></span>
                <span class="badge bg-primary-subtle text-primary border border-primary-subtle">DL: <?= $stat['dl']; ?></span>
                <span class="badge bg-secondary-subtle text-secondary border">Cuti: <?= $stat['cuti']; ?></span>
                <span class="badge bg-secondary-subtle text-secondary border">Sakit: <?= $stat['sakit']; ?></span>
                <span class="badge bg-secondary-subtle text-secondary border">Izin: <?= $stat['izin']; ?></span>
                <span class="badge bg-danger-subtle text-danger border border-danger-subtle">TK: <?= $tk_bln; ?></span>
            </div>
        </div>
    </div>

    <?php endif; ?>

    <?php if ($halaman_remunerasi_only): ?>
    <!-- Detail Pegawai & Rincian Data Remunerasi (SKPK) -->
    <div id="rincian-remunerasi" class="card card-modern mb-4 border-start border-4 border-primary">
        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
            <div>
                <h6 class="fw-bold mb-0 text-primary"><i class="bi bi-cash-coin me-2"></i>Detail Pegawai &amp; Rincian Remunerasi (SKPK)</h6>
                <small class="text-muted">Data jabatan dan rincian perhitungan remunerasi periode <?= $nama_bulan[$bulan] ?? $bulan; ?> <?= htmlspecialchars((string)$tahun); ?></small>
            </div>
            <?php if ($rem_is_archived): ?>
                <span class="badge bg-success"><i class="bi bi-lock-fill me-1"></i>Final Terarsip SKPK</span>
            <?php else: ?>
                <span class="badge bg-info text-dark">Progres Berjalan</span>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <div class="row g-3 mb-3 small">
                <div class="col-md-3 col-6">
                    <div class="text-muted">Nama / NIP</div>
                    <div class="fw-bold"><?= htmlspecialchars($peg_det['nama'] ?? '-'); ?></div>
                    <div class="text-muted"><?= htmlspecialchars($peg_det['nip'] ?? '-'); ?></div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="text-muted">Jabatan</div>
                    <div class="fw-bold"><?= htmlspecialchars($nama_jab_riw); ?></div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="text-muted">Kelas Jabatan</div>
                    <div><span class="badge bg-primary fs-6">Kelas <?= htmlspecialchars((string)$kelas_jab_riw); ?></span></div>
                </div>
                <div class="col-md-3 col-6">
                    <div class="text-muted">Status Kepegawaian</div>
                    <div class="fw-bold"><?= htmlspecialchars($st_kep_riw); ?> &bull; <?= htmlspecialchars($kat_peg_riw); ?><?= $is_tubel_riw ? ' <span class="badge bg-info text-dark">Tubel</span>' : ''; ?></div>
                </div>
            </div>

            <?php if ($izin_tampil_p2): ?>
                <div class="table-responsive">
                    <table class="table table-bordered table-sm align-middle mb-0 small text-center">
                        <thead class="table-light">
                            <tr>
                                <th>Nilai Kinerja</th>
                                <th>Pot. Telat &amp; TK</th>
                                <th>Pot. Disiplin / Cuti</th>
                                <th>Pot. Apel &amp; Upacara</th>
                                <th>Total Pengurang P2</th>
                                <th class="bg-primary text-white">Capaian Akhir P2</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td class="fw-bold text-primary">
                                    <?= number_format($rem_detail['nilai_kinerja'], 2, ',', '.'); ?>%
                                    <?php if (!$rem_is_archived && !$is_tubel_riw && (float)$rem_detail['nilai_kinerja'] <= 0): ?>
                                        <div class="text-muted fw-normal" style="font-size:10.5px;">(Belum diunggah)</div>
                                    <?php endif; ?>
                                </td>
                                <td class="text-danger fw-semibold">
                                    -<?= number_format($rem_detail['pot_terlambat'], 2, ',', '.'); ?>%
                                    <div class="text-muted" style="font-size:11px;">(<?= $rem_detail['jam_terlambat']; ?>j telat &bull; <?= $tk_bln; ?> hr TK)</div>
                                </td>
                                <td class="text-danger fw-semibold">-<?= number_format($rem_detail['pot_disiplin_cuti'], 2, ',', '.'); ?>%</td>
                                <td class="text-danger fw-semibold">
                                    -<?= number_format($rem_detail['pot_apel_upacara'], 2, ',', '.'); ?>%
                                    <?php if (!$rem_is_archived): ?>
                                        <div class="text-muted" style="font-size:11px;">(Apel: <?= $rem_detail['absen_apel']; ?>x &bull; Upc: <?= $rem_detail['absen_upacara']; ?>x)</div>
                                    <?php endif; ?>
                                </td>
                                <td class="fw-bold text-danger">-<?= number_format($persen_p2_bln, 2, ',', '.'); ?>%</td>
                                <td class="fw-bold fs-6 text-success bg-success-subtle"><?= number_format($rem_detail['persen_capaian_p2'], 2, ',', '.'); ?>%</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <?php if (!empty($rem_detail['catatan'])): ?>
                    <div class="mt-2 small text-muted"><i class="bi bi-info-circle me-1"></i>Keterangan: <?= htmlspecialchars($rem_detail['catatan']); ?></div>
                <?php endif; ?>
                <?php if (!$rem_is_archived && !$is_tubel_riw && (float)$rem_detail['nilai_kinerja'] <= 0): ?>
                    <div class="mt-2 py-1 px-2 rounded bg-info-subtle text-dark border border-info-subtle" style="font-size: 11.5px;">
                        <i class="bi bi-info-circle me-1"></i><strong>Progres Berjalan:</strong> Selama Nilai Kinerja bulanan belum diunggah Admin (masih <strong>0,00%</strong>), <strong>Capaian Akhir P2</strong> dihitung langsung dari plafon awal <strong><?= number_format($rem_detail['bobot_pedoman'], 0, ',', '.'); ?>%</strong> (sesuai bobot status <?= htmlspecialchars($st_kep_riw); ?>) dan otomatis berkurang setiap ada potongan keterlambatan, TK, disiplin, atau apel/upacara.
                    </div>
                <?php endif; ?>
            <?php else: ?>
                <div class="alert alert-light border small mb-0 text-muted">
                    <i class="bi bi-eye-slash me-1"></i>Rincian persentase pengurang &amp; capaian P2 saat ini ditutup oleh Admin (akan tampil otomatis saat Admin membuka akses tampilan P2 pada menu Remunerasi).
                </div>
            <?php endif; ?>
            <div class="mt-2 pt-2 border-top text-muted" style="font-size: 11.5px;">
                <strong>Keterangan Singkatan:</strong>
                <b>WFO</b> = Kerja di Kampus &bull;
                <b>WFH</b> = Kerja dari Rumah &bull;
                <b>WFA</b> = Kerja dari Mana Saja &bull;
                <b>DD</b> = Dinas Dalam &bull;
                <b>DL</b> = Dinas Luar &bull;
                <b>TK</b> = Tanpa Keterangan (-<?= number_format($tarif_p2_riw['tk_hari'], 2, ',', '.'); ?>%/hari) &bull;
                <b>Telat/PC</b> = Terlambat &amp; Pulang Cepat (-<?= number_format($tarif_p2_riw['telat_jam'], 2, ',', '.'); ?>%/jam akumulasi genap 60 menit) &bull;
                <b>Apel/Upc</b> = Tidak Ikut Apel (-<?= number_format($tarif_p2_riw['apel'], 2, ',', '.'); ?>%) / Upacara (-<?= number_format($tarif_p2_riw['upacara'], 2, ',', '.'); ?>%).
                Data bulan berjalan dihitung otomatis hingga hari ini.
            </div>
        </div>
    </div>

    <?php endif; ?>

    <?php if (!$halaman_remunerasi_only): ?>
    <?php if (!empty($_SESSION['flash_riw_ok'])): ?>
        <div class="alert alert-success alert-dismissible fade show py-2 small">✓ <?= htmlspecialchars($_SESSION['flash_riw_ok']); ?><button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
        <?php unset($_SESSION['flash_riw_ok']); ?>
    <?php elseif (!empty($_SESSION['flash_riw_err'])): ?>
        <div class="alert alert-danger alert-dismissible fade show py-2 small">⚠ <?= htmlspecialchars($_SESSION['flash_riw_err']); ?><button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
        <?php unset($_SESSION['flash_riw_err']); ?>
    <?php endif; ?>

    <!-- Tabel Daftar Absensi Lengkap 1 Bulan -->
    <div class="card border-0 shadow-sm">
        <div class="card-header bg-white fw-bold">
            Riwayat Presensi Bulan <?= $nama_bulan[$bulan] ?? $bulan; ?> <?= htmlspecialchars((string)$tahun); ?>
        </div>
        <div class="card-body">
            <div class="table-responsive">
                <table class="table table-bordered table-hover align-middle mb-0" style="font-size:13.5px;">
                    <thead class="table-light">
                        <tr>
                            <th width="45" class="text-center">No</th>
                            <th>Tanggal</th>
                            <th>Jadwal / Shift</th>
                            <th class="text-center">Masuk<br>(waktu)</th>
                            <th class="text-center">Pulang<br>(waktu)</th>
                            <th class="text-center">Total Jam Kerja</th>
                            <th class="text-center">Terlambat<br>(Menit)</th>
                            <th class="text-center">Pulang Cepat<br>(Menit)</th>
                            <th class="text-center">Status</th>
                            <th class="text-center">Ketepatan</th>
                            <th>Keterangan / Sumber</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php
                        $no = 1;
                        $sum_detik_riw = 0;
                        $sum_telat_riw = 0;
                        $sum_pc_riw    = 0;
                        foreach ($daftar_harian as $row):
                            $sum_detik_riw += (int)($row['detik_kerja'] ?? 0);
                            $sum_telat_riw += (int)($row['telat_menit'] ?? 0);
                            $sum_pc_riw    += (int)($row['pc_menit'] ?? 0);
                            $durasi_riw_str = ($row['detik_kerja'] > 0) ? sprintf('%02d:%02d Jam', floor($row['detik_kerja'] / 3600), floor(($row['detik_kerja'] % 3600) / 60)) : '-';
                        ?>
                            <?php
                            $st = $row['status'];
                            $sw = $row['ketepatan'];
                            $row_style = $row['is_libur'] ? 'background-color:#f8fafc; color:#64748b;' : '';

                            $badge_st = 'bg-info text-dark';
                            if ($st === 'Hadir') $badge_st = 'bg-success';
                            elseif ($st === 'Dinas Luar') $badge_st = 'bg-info text-dark';
                            elseif (in_array($st, ['Izin', 'Sakit', 'Cuti'])) $badge_st = 'bg-warning text-dark';
                            elseif ($st === 'Tidak Hadir / Alpa') $badge_st = 'bg-danger';
                            elseif ($st === 'Belum Absen' || $st === 'Belum Presensi') $badge_st = 'bg-primary';
                            elseif (strpos($st, 'Terjadwal') !== false) $badge_st = 'bg-info-subtle text-primary border border-info-subtle';
                            elseif (strpos($st, 'Libur') !== false) $badge_st = 'bg-light text-secondary border';
                            elseif ($st === 'Belum Berlangsung') $badge_st = 'bg-light text-muted border';
                            ?>
                            <tr style="<?= $row_style; ?>">
                                <td class="text-center"><?= $no++; ?></td>
                                <td class="fw-semibold text-nowrap"><?= htmlspecialchars($row['tanggal_fmt']); ?></td>
                                <td>
                                    <?= htmlspecialchars($row['jadwal']); ?>
                                    <?php if ($row['is_lh']): ?>
                                        <span class="badge bg-dark ms-1">Lintas Hari</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center fw-bold <?= $row['jam_masuk'] !== '-' ? 'text-primary' : 'text-muted'; ?>">
                                    <?= $row['jam_masuk']; ?>
                                </td>
                                <td class="text-center fw-bold <?= $row['jam_pulang'] !== '-' ? 'text-success' : 'text-muted'; ?>">
                                    <?= $row['jam_pulang']; ?>
                                    <?php if ($row['jam_pulang'] !== '-' and $row['is_lh']): ?>
                                        <sup class="text-danger">+1</sup>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center fw-bold text-primary text-nowrap"><?= $durasi_riw_str; ?></td>
                                <td class="text-center">
                                    <?php if ($row['has_record']): ?>
                                        <?= $row['telat_menit'] > 0 ? '<span class="badge bg-danger">' . $row['telat_menit'] . ' mnt</span>' : '<span class="text-muted">0</span>'; ?>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($row['has_record']): ?>
                                        <?= $row['pc_menit'] > 0 ? '<span class="badge bg-warning text-dark">' . $row['pc_menit'] . ' mnt</span>' : '<span class="text-muted">0</span>'; ?>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <span class="badge <?= $badge_st; ?>"><?= htmlspecialchars($st); ?></span>
                                    <?php if (!empty($row['status_kerja']) and $row['status_kerja'] !== $st): ?>
                                        <span class="badge bg-light text-dark border"><?= htmlspecialchars($row['status_kerja']); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td class="text-center">
                                    <?php if ($sw === 'Terlambat'): ?>
                                        <span class="badge bg-danger">Terlambat</span>
                                    <?php elseif ($sw === 'Tepat Waktu'): ?>
                                        <span class="badge bg-success">Tepat Waktu</span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-muted">
                                    <?= htmlspecialchars($row['keterangan'] ?: '-'); ?>
                                    <?php
                                    $st_k_riw = strtoupper(trim($row['status_kerja'] ?? ''));
                                    $is_wfh_wfa_riw = in_array($st_k_riw, ['WFH', 'WFA'], true);
                                    $st_lap_riw = $row['status_laporan_wfa'] ?? 'Draft';
                                    $ada_link_riw = !empty($row['link_laporan_wfa']);
                                    ?>
                                    <?php if ($ada_link_riw): ?>
                                        <a href="<?= htmlspecialchars($row['link_laporan_wfa']); ?>" target="_blank" rel="noopener noreferrer" class="badge <?= $st_lap_riw === 'Terkirim' ? 'bg-success' : 'bg-secondary'; ?> text-decoration-none ms-1">
                                            <?= $st_lap_riw === 'Terkirim' ? '✓ Laporan Terkirim' : ($st_lap_riw === 'Revisi' ? 'Laporan (Revisi)' : 'Draft Drive'); ?>
                                        </a>
                                    <?php endif; ?>
                                    <?php if ($is_wfh_wfa_riw && !empty($row['tanggal'])):
                                        if ($st_lap_riw === 'Terkirim'): ?>
                                            <span class="badge bg-light text-muted border ms-1" title="Sudah dikirim final. Hubungi Admin jika perlu izin perbaikan."><i class="bi bi-lock-fill me-1"></i>Terkunci</span>
                                        <?php else:
                                            $jf_riw = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                        ?>
                                            <button type="button" class="badge <?= $st_lap_riw === 'Revisi' ? 'bg-warning text-dark border-0' : ($ada_link_riw ? 'bg-light text-primary border border-primary' : 'bg-primary border-0'); ?> ms-1" style="cursor:pointer;"
                                                onclick='bukaModalDriveRiw(<?= json_encode($row["tanggal"], $jf_riw); ?>, <?= json_encode($row["tanggal_fmt"], $jf_riw); ?>, <?= json_encode($st_k_riw, $jf_riw); ?>, <?= json_encode($row["link_laporan_wfa"] ?? "", $jf_riw); ?>, <?= json_encode($st_lap_riw, $jf_riw); ?>)'>
                                                <?= $st_lap_riw === 'Revisi' ? 'Perbaiki Laporan (Izin Admin)' : ($ada_link_riw ? 'Edit Draft / Kirim' : '+ Input Laporan Drive'); ?>
                                            </button>
                                        <?php endif;
                                    endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot class="table-light fw-bold">
                        <tr>
                            <td colspan="5" class="text-end">TOTAL BULAN INI :</td>
                            <td class="text-center text-primary"><?= formatDurasiPortal($sum_detik_riw); ?></td>
                            <td class="text-center text-danger"><?= $sum_telat_riw; ?> mnt</td>
                            <td class="text-center text-warning-emphasis"><?= $sum_pc_riw; ?> mnt</td>
                            <td colspan="3"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php if (!$halaman_remunerasi_only): ?>
<div class="modal fade" id="modalDriveRiw" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST">
                <div class="modal-header bg-primary text-white py-2">
                    <h6 class="modal-title fw-bold mb-0"><i class="bi bi-google me-1"></i>Laporan Harian <span id="drv_jenis">WFH/WFA</span> (Google Drive)</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="tanggal_laporan" id="drv_tanggal">
                    <input type="hidden" name="aksi_laporan" id="drv_aksi" value="draft">
                    <div id="drv_info_revisi" class="alert alert-warning py-2 small d-none mb-2">
                        <i class="bi bi-unlock-fill me-1"></i>Admin telah membuka izin perbaikan untuk laporan ini.
                    </div>
                    <div class="small text-muted mb-2">Tanggal: <strong id="drv_tgl_fmt">-</strong></div>
                    <label class="form-label small fw-bold">Link Google Drive / Google Docs <span class="text-danger">*</span></label>
                    <input type="url" name="link_laporan_wfa" id="drv_link" class="form-control form-control-sm" placeholder="https://drive.google.com/..." required>
                    <div class="form-text" style="font-size:11px;">
                        Pilih <b>Simpan Draft</b> jika masih akan diubah lagi. Jika memilih <b>Kirim &amp; Kunci Laporan</b>, link akan terkunci dan tidak bisa diperbaiki kecuali atas izin Admin.
                    </div>
                </div>
                <div class="modal-footer py-2 justify-content-between">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                    <div class="d-flex gap-2">
                        <button type="submit" name="simpan_laporan_wfh_wfa_riwayat" value="1" onclick="document.getElementById('drv_aksi').value='draft';" class="btn btn-outline-primary btn-sm fw-semibold">
                            <i class="bi bi-file-earmark-text me-1"></i>Simpan Draft
                        </button>
                        <button type="submit" name="simpan_laporan_wfh_wfa_riwayat" value="1" onclick="document.getElementById('drv_aksi').value='kirim'; return confirm('Kirim laporan final sekarang? Setelah terkirim, laporan akan terkunci dan tidak dapat diperbaiki kecuali Admin memberikan izin.');" class="btn btn-success btn-sm fw-bold">
                            <i class="bi bi-send-check me-1"></i>Kirim &amp; Kunci
                        </button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function bukaModalDriveRiw(tgl, tglFmt, jenis, linkSkrg, stLap) {
    document.getElementById('drv_tanggal').value = tgl;
    document.getElementById('drv_tgl_fmt').textContent = tglFmt;
    document.getElementById('drv_jenis').textContent = jenis;
    document.getElementById('drv_link').value = linkSkrg || '';
    const revEl = document.getElementById('drv_info_revisi');
    if (revEl) revEl.classList.toggle('d-none', stLap !== 'Revisi');
    new bootstrap.Modal(document.getElementById('modalDriveRiw')).show();
}
</script>
<?php endif; ?>
</body>
</html>