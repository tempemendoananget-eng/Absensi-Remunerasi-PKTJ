<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/tarif_potongan.php';
$tarif_p2_st  = getTarifPotonganP2($koneksi);
$trf_telat_st = $tarif_p2_st['telat_jam'];
$trf_tk_st    = $tarif_p2_st['tk_hari'];

wajibAksesMenu($koneksi, 'statistik_absensi');
date_default_timezone_set('Asia/Jakarta');

mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `log_audit_absensi` (
    `id_audit` INT AUTO_INCREMENT PRIMARY KEY,
    `id_pegawai` INT NOT NULL,
    `tanggal` DATE NOT NULL,
    `status_lama` VARCHAR(60) DEFAULT '-',
    `status_baru` VARCHAR(60) DEFAULT '-',
    `jam_masuk_lama` VARCHAR(10) DEFAULT '-',
    `jam_masuk_baru` VARCHAR(10) DEFAULT '-',
    `jam_keluar_lama` VARCHAR(10) DEFAULT '-',
    `jam_keluar_baru` VARCHAR(10) DEFAULT '-',
    `diubah_oleh` VARCHAR(100) NOT NULL,
    `catatan` VARCHAR(255) DEFAULT NULL,
    `waktu_ubah` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");

function getStatusKehadiranStat($row) {
    $sk = strtoupper(trim($row['status_kerja'] ?? ''));
    $st = strtoupper(trim($row['status'] ?? ''));
    if ($sk === 'WFA' || $st === 'WFA') return 'WFA';
    if ($sk === 'WFH' || $st === 'WFH') return 'WFH';
    if ($sk === 'DINAS LUAR' || $st === 'DINAS LUAR') return 'Dinas Luar';
    if ($sk === 'DINAS DALAM' || $st === 'DINAS DALAM') return 'Dinas Dalam';
    if ($sk === 'CUTI' || $st === 'CUTI') return 'Cuti';
    if ($sk === 'SAKIT' || $st === 'SAKIT') return 'Sakit';
    if ($sk === 'IZIN' || $st === 'IZIN') return 'Izin';
    if ($sk === 'WFO' || $sk === 'HADIR' || $st === 'HADIR' || $st === 'WFO') return 'WFO';
    return !empty($row['status_kerja']) ? trim($row['status_kerja']) : trim($row['status'] ?? '');
}

function hitungDetikKerjaStat($row) {
    $st = getStatusKehadiranStat($row);
    $jm = $row['jam_masuk'] ?? '';
    $jp = !empty($row['jam_keluar']) ? $row['jam_keluar'] : ($row['jam_pulang'] ?? '');
    if (!empty($jm) && !empty($jp)) {
        $t1 = strtotime('2000-01-01 ' . $jm);
        $t2 = strtotime('2000-01-01 ' . $jp);
        if ($t2 < $t1) $t2 += 86400;
        return max(0, $t2 - $t1);
    }
    if (in_array($st, ['Dinas Luar', 'Dinas Dalam', 'WFH', 'WFA'])) {
        return 8 * 3600;
    }
    return 0;
}

function formatDurasiStat($detik) {
    $detik = max(0, (int)round($detik));
    $j = floor($detik / 3600);
    $m = floor(($detik % 3600) / 60);
    return sprintf("%d:%02d", $j, $m);
}

// Parameter Filter
$tahun_pilih = (int)($_GET['tahun'] ?? date('Y'));
if ($tahun_pilih < 2020 || $tahun_pilih > 2035) $tahun_pilih = (int)date('Y');

$mode_laporan = ($_GET['mode'] ?? 'tahunan') === 'bulanan' ? 'bulanan' : 'tahunan';
$bulan_pilih  = $_GET['bulan'] ?? date('m');
if (!preg_match('/^(0[1-9]|1[0-2])$/', $bulan_pilih)) $bulan_pilih = date('m');

$filter_status_kep = trim($_GET['status_kep'] ?? 'ALL');
$filter_id_peg     = (int)($_GET['pegawai'] ?? 0);

$nama_bulan_id = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];

// Pengaturan & Master Jam Kerja
$q_set = @mysqli_query($koneksi, "SELECT * FROM pengaturan WHERE id=1 LIMIT 1");
$set_app = ($q_set && mysqli_num_rows($q_set) > 0) ? mysqli_fetch_assoc($q_set) : [];
$kat_std = ((int)($set_app['mode_ramadhan'] ?? 0) === 1) ? 'Ramadhan' : 'Normal';

$jam_masuk_std = '07:30:00'; $jam_pulang_std = '16:00:00';
$jam_masuk_jum = '07:30:00'; $jam_pulang_jum = '16:30:00';
$toleransi_telat_m = 0;

$q_jk = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_std' ORDER BY id_jam ASC LIMIT 1");
if (!$q_jk || mysqli_num_rows($q_jk) === 0) {
    $q_jk = @mysqli_query($koneksi, "SELECT * FROM jam_kerja LIMIT 1");
}
if ($q_jk && mysqli_num_rows($q_jk) > 0) {
    $jk = mysqli_fetch_assoc($q_jk);
    $jam_masuk_std     = $jk['jam_masuk_senin_kamis']  ?? ($jk['jam_masuk_sen_kam']  ?? ($jk['jam_masuk']  ?? '07:30:00'));
    $jam_pulang_std    = $jk['jam_pulang_senin_kamis'] ?? ($jk['jam_pulang_sen_kam'] ?? ($jk['jam_pulang'] ?? '16:00:00'));
    $jam_masuk_jum     = !empty($jk['jam_masuk_jumat'])  ? $jk['jam_masuk_jumat']  : $jam_masuk_std;
    $jam_pulang_jum    = !empty($jk['jam_pulang_jumat']) ? $jk['jam_pulang_jumat'] : $jam_pulang_std;
    $toleransi_telat_m = (int)($jk['toleransi_telat'] ?? ($jk['toleransi'] ?? 0));
}
$detik_tol_std = max(0, $toleransi_telat_m * 60);
$detik_per_hari_std = ($kat_std === 'Ramadhan') ? 23400 : 27000;

$jk_wfa = null;
$q_wfa = @mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='WFA' ORDER BY id_jam ASC LIMIT 1");
if ($q_wfa && mysqli_num_rows($q_wfa) > 0) $jk_wfa = mysqli_fetch_assoc($q_wfa);

// Daftar Hari Libur Tahun Terpilih
$map_libur_tahun = [];
$list_libur_tahun = [];
$q_hl = @mysqli_query($koneksi, "SELECT tanggal, keterangan FROM hari_libur WHERE YEAR(tanggal)='$tahun_pilih' ORDER BY tanggal ASC");
if ($q_hl) {
    while ($rhl = mysqli_fetch_assoc($q_hl)) {
        $map_libur_tahun[$rhl['tanggal']] = $rhl['keterangan'];
        $list_libur_tahun[] = $rhl;
    }
}

// Daftar Pegawai sesuai filter
$where_peg = ["1=1"];
if ($filter_status_kep === 'TUBEL') {
    $where_peg[] = "p.is_tugas_belajar = 1";
} elseif ($filter_status_kep !== 'ALL') {
    $sk_esc = mysqli_real_escape_string($koneksi, $filter_status_kep);
    $where_peg[] = "p.status_kepegawaian = '$sk_esc'";
}
if ($filter_id_peg > 0) {
    $where_peg[] = "p.id_pegawai = '$filter_id_peg'";
}

$pegawai_list = [];
$q_peg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan, j.kelas_jabatan
    FROM pegawai p
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    WHERE " . implode(' AND ', $where_peg) . "
    ORDER BY p.nama ASC");
if ($q_peg) {
    while ($rp = mysqli_fetch_assoc($q_peg)) {
        $pegawai_list[(int)$rp['id_pegawai']] = $rp;
    }
}

$all_pegawai_opt = [];
$q_popt = mysqli_query($koneksi, "SELECT id_pegawai, nama, nip FROM pegawai ORDER BY nama ASC");
if ($q_popt) {
    while ($rpo = mysqli_fetch_assoc($q_popt)) $all_pegawai_opt[] = $rpo;
}

// Tentukan bulan yang dihitung
$bulan_loop = ($mode_laporan === 'bulanan') ? [$bulan_pilih] : array_keys($nama_bulan_id);
$today_str  = date('Y-m-d');

// Hitung Hari Kerja Standar per bulan (dibatasi sampai hari ini jika bulan/tahun berjalan)
$hari_kerja_per_bulan = [];
$total_hari_kerja_periode = 0;
foreach ($bulan_loop as $bln_k) {
    $jml_hr_b = cal_days_in_month(CAL_GREGORIAN, (int)$bln_k, $tahun_pilih);
    $hk_b = 0;
    for ($d = 1; $d <= $jml_hr_b; $d++) {
        $tgl_d = sprintf('%04d-%02d-%02d', $tahun_pilih, (int)$bln_k, $d);
        if ($tgl_d > $today_str) continue;
        if ((int)date('N', strtotime($tgl_d)) <= 5 && !isset($map_libur_tahun[$tgl_d])) {
            $hk_b++;
        }
    }
    $hari_kerja_per_bulan[$bln_k] = $hk_b;
    $total_hari_kerja_periode += $hk_b;
}

// Ambil seluruh data absensi tahun terpilih
$where_abs_tgl = ($mode_laporan === 'bulanan')
    ? "tanggal LIKE '{$tahun_pilih}-{$bulan_pilih}%'"
    : "YEAR(tanggal) = '$tahun_pilih'";

$absensi_per_peg_bln = [];
$sumber_data_count = [
    'Fingerspot / Mesin'    => 0,
    'Portal Web Pegawai'    => 0,
    'Import Digital Office' => 0,
    'Sanggah Disetujui'     => 0,
    'Lainnya / Manual'      => 0
];

include_once '../config/jadwal_shift_helper.php';
$peta_sh_stat          = muatPetaJadwalShift($koneksi, $where_abs_tgl);
$map_jadwal_shift_stat = $peta_sh_stat['kerja'];
$map_libur_shift_stat  = $peta_sh_stat['libur'];

$q_abs_all = mysqli_query($koneksi, "SELECT * FROM absensi WHERE $where_abs_tgl AND tanggal <= '$today_str' AND NOT (COALESCE(status_kerja, status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND status_verif IN ('Menunggu','Ditolak'))");
if ($q_abs_all) {
    while ($ra = mysqli_fetch_assoc($q_abs_all)) {
        $pid = (int)$ra['id_pegawai'];
        if (!isset($pegawai_list[$pid])) continue;
        $bln_a = substr($ra['tanggal'], 5, 2);
        $absensi_per_peg_bln[$pid][$bln_a][] = $ra;

        $ket_l = strtolower($ra['keterangan'] ?? '');
        if (strpos($ket_l, 'digital office') !== false) {
            $sumber_data_count['Import Digital Office']++;
        } elseif (strpos($ket_l, 'sanggah') !== false) {
            $sumber_data_count['Sanggah Disetujui']++;
        } elseif (!empty($ra['foto_wajah']) || !empty($ra['nama_lokasi']) || !empty($ra['file_dukung'])) {
            $sumber_data_count['Portal Web Pegawai']++;
        } elseif (!empty($ra['jam_masuk'])) {
            $sumber_data_count['Fingerspot / Mesin']++;
        } else {
            $sumber_data_count['Lainnya / Manual']++;
        }
    }
}

// Ambil Data Apel/Upacara & SKPK pada penilaian_remunerasi_pegawai
$remun_per_peg_bln = [];
$cek_prp = @mysqli_query($koneksi, "SHOW TABLES LIKE 'penilaian_remunerasi_pegawai'");
if ($cek_prp && mysqli_num_rows($cek_prp) > 0) {
    $where_prp = ($mode_laporan === 'bulanan')
        ? "periode = '{$tahun_pilih}-{$bulan_pilih}'"
        : "periode LIKE '{$tahun_pilih}-%'";
    $q_prp = mysqli_query($koneksi, "SELECT * FROM penilaian_remunerasi_pegawai WHERE $where_prp");
    if ($q_prp) {
        while ($rp = mysqli_fetch_assoc($q_prp)) {
            $bln_r = substr($rp['periode'], 5, 2);
            $remun_per_peg_bln[(int)$rp['id_pegawai']][$bln_r] = $rp;
        }
    }
}

// Status Arsip SKPK Tahun Terpilih
$arsip_bulan_map = [];
$cek_prp_ars = @mysqli_query($koneksi, "SHOW TABLES LIKE 'pengaturan_remunerasi_periode'");
if ($cek_prp_ars && mysqli_num_rows($cek_prp_ars) > 0) {
    $q_ar = mysqli_query($koneksi, "SELECT periode, diarsipkan_pada AS tgl_arsip FROM pengaturan_remunerasi_periode WHERE status_arsip='Diarsipkan' AND periode LIKE '{$tahun_pilih}-%'");
    if ($q_ar) {
        while ($rar = mysqli_fetch_assoc($q_ar)) {
            $arsip_bulan_map[substr($rar['periode'], 5, 2)] = ['jml' => $jml_peg_aktif ?? count($pegawai_list), 'tgl_arsip' => $rar['tgl_arsip']];
        }
    }
}
$cek_arsip = @mysqli_query($koneksi, "SHOW TABLES LIKE 'arsip_remunerasi'");
if ($cek_arsip && mysqli_num_rows($cek_arsip) > 0) {
    $q_ar_cnt = mysqli_query($koneksi, "SELECT periode, COUNT(*) AS jml FROM arsip_remunerasi WHERE periode LIKE '{$tahun_pilih}-%' GROUP BY periode");
    if ($q_ar_cnt) {
        while ($rac = mysqli_fetch_assoc($q_ar_cnt)) {
            $b_k = substr($rac['periode'], 5, 2);
            if (isset($arsip_bulan_map[$b_k])) {
                $arsip_bulan_map[$b_k]['jml'] = (int)$rac['jml'];
            } else {
                $arsip_bulan_map[$b_k] = ['jml' => (int)$rac['jml'], 'tgl_arsip' => null];
            }
        }
    }
}

// Agregasi Per Pegawai & Tren Bulanan (Jan-Des)
$rekap_pegawai = [];
$tren_bulanan = [];
foreach ($bulan_loop as $bln_k) {
    $tren_bulanan[$bln_k] = [
        'label'       => $nama_bulan_id[$bln_k],
        'sum_persen'  => 0,
        'cnt_peg'     => 0,
        'total_tk'    => 0,
        'total_telat_pc_mnt' => 0
    ];
}

$kpi_total_detik_kerja = 0;
$kpi_total_detik_std   = 0;
$kpi_total_menit_telat = 0;
$kpi_total_menit_pc    = 0;
$kpi_total_tk          = 0;
$kpi_sum_persen_hadir  = 0;

foreach ($pegawai_list as $pid => $p) {
    $is_tubel = ((int)($p['is_tugas_belajar'] ?? 0) === 1);
    $st_kep   = !empty($p['status_kepegawaian']) ? $p['status_kepegawaian'] : 'PNS';

    $p_wfo = 0; $p_wfh = 0; $p_dl = 0; $p_dd = 0; $p_csi = 0; $p_tk = 0;
    $p_detik_kerja = 0; $p_detik_telat = 0; $p_detik_pc = 0;
    $p_pot_apel_au = 0.0; $p_absen_apel = 0; $p_absen_upacara = 0;
    $p_sum_persen_p2 = 0.0; $p_cnt_bln_p2 = 0;
    $p_hk_tot_peg = 0;

    foreach ($bulan_loop as $bln_k) {
        $rows_b = $absensi_per_peg_bln[$pid][$bln_k] ?? [];

        $b_h = 0; $b_csi = 0; $b_telat = 0; $b_pc = 0;
        $tgl_valid_st = [];
        foreach ($rows_b as $a) {
            $st = getStatusKehadiranStat($a);
            $p_detik_kerja += hitungDetikKerjaStat($a);
            $sudah_presensi_st = (!empty($a['jam_masuk']) || !empty($a['jam_keluar']) || !empty($a['jam_pulang']));

            if ($st === 'WFO') { $p_wfo++; $b_h++; $tgl_valid_st[$a['tanggal']] = true; }
            elseif (($st === 'WFH' || $st === 'WFA') && $sudah_presensi_st) { $p_wfh++; $b_h++; $tgl_valid_st[$a['tanggal']] = true; }
            elseif ($st === 'Dinas Luar') { $p_dl++; $b_h++; $tgl_valid_st[$a['tanggal']] = true; }
            elseif ($st === 'Dinas Dalam') { $p_dd++; $b_h++; $tgl_valid_st[$a['tanggal']] = true; }
            elseif (in_array($st, ['Cuti', 'Sakit', 'Izin'])) { $p_csi++; $b_csi++; $tgl_valid_st[$a['tanggal']] = true; }

            if ($st === 'WFO' || (in_array($st, ['WFH', 'WFA']) && $sudah_presensi_st)) {
                $hari_n = date('N', strtotime($a['tanggal']));
                $sh_st  = $map_jadwal_shift_stat[$pid][$a['tanggal']] ?? null;
                if ($sh_st) {
                    $jm_t  = ($hari_n == 5 && !empty($sh_st['jam_masuk_jumat'])) ? $sh_st['jam_masuk_jumat'] : $sh_st['jam_masuk_sen_kam'];
                    $jp_t  = ($hari_n == 5 && !empty($sh_st['jam_pulang_jumat'])) ? $sh_st['jam_pulang_jumat'] : $sh_st['jam_pulang_sen_kam'];
                    $tol_d = ((int)($sh_st['toleransi_telat'] ?? ($sh_st['toleransi'] ?? 0))) * 60;
                } elseif (in_array($st, ['WFH', 'WFA']) && $jk_wfa !== null) {
                    $wfa_jm_s = $jk_wfa['jam_masuk_senin_kamis'] ?? ($jk_wfa['jam_masuk_sen_kam'] ?? ($jk_wfa['jam_masuk'] ?? $jam_masuk_std));
                    $wfa_jp_s = $jk_wfa['jam_pulang_senin_kamis'] ?? ($jk_wfa['jam_pulang_sen_kam'] ?? ($jk_wfa['jam_pulang'] ?? $jam_pulang_std));
                    $jm_t = ($hari_n == 5 && !empty($jk_wfa['jam_masuk_jumat'])) ? $jk_wfa['jam_masuk_jumat'] : $wfa_jm_s;
                    $jp_t = ($hari_n == 5 && !empty($jk_wfa['jam_pulang_jumat'])) ? $jk_wfa['jam_pulang_jumat'] : $wfa_jp_s;
                    $tol_d = ((int)($jk_wfa['toleransi_telat'] ?? ($jk_wfa['toleransi'] ?? $toleransi_telat_m))) * 60;
                } else {
                    $jm_t = ($hari_n == 5) ? $jam_masuk_jum : $jam_masuk_std;
                    $jp_t = ($hari_n == 5) ? $jam_pulang_jum : $jam_pulang_std;
                    $tol_d = $detik_tol_std;
                }
                if (!empty($a['jam_masuk'])) {
                    $batas_m = strtotime($jm_t) + $tol_d;
                    if (strtotime($a['jam_masuk']) > $batas_m) {
                        $b_telat += (strtotime($a['jam_masuk']) - $batas_m);
                    }
                }
                $jk_v = !empty($a['jam_keluar']) ? $a['jam_keluar'] : ($a['jam_pulang'] ?? '');
                $is_lh_st = ($sh_st && ((int)($sh_st['lintas_hari'] ?? 0) === 1 || strtotime($jp_t) < strtotime($jm_t)));
                if (!empty($jk_v) && !$is_lh_st && strtotime($jk_v) < strtotime($jp_t)) {
                    $b_pc += (strtotime($jp_t) - strtotime($jk_v));
                }
            }
        }

        $ym_st_b = sprintf('%04d-%02d', $tahun_pilih, (int)$bln_k);
        if ($ym_st_b > substr($today_str, 0, 7)) {
            $hk_b = 0;
            $b_tk = 0;
        } else {
            $batas_st_b = ($ym_st_b === substr($today_str, 0, 7))
                ? $today_str
                : sprintf('%04d-%02d-%02d', $tahun_pilih, (int)$bln_k, cal_days_in_month(CAL_GREGORIAN, (int)$bln_k, $tahun_pilih));
            $res_hk_st = hitungHariWajibDanTkPegawai($tahun_pilih, (int)$bln_k, $batas_st_b, $p['tipe_kerja'] ?? 'Reguler', (int)$pid, $map_libur_tahun, $map_libur_shift_stat, $map_jadwal_shift_stat, $tgl_valid_st);
            $hk_b = $res_hk_st['hari_wajib'];
            $b_tk = $is_tubel ? 0 : $res_hk_st['tk'];
        }
        $p_hk_tot_peg += $hk_b;
        $p_tk += $b_tk;
        $p_detik_telat += $b_telat;
        $p_detik_pc    += $b_pc;

        $std_detik_b = $hk_b * $detik_per_hari_std;
        $kurang_b    = $is_tubel ? 0 : ($b_telat + $b_pc + ($b_tk * $detik_per_hari_std));
        $hadir_b     = max(0, $std_detik_b - $kurang_b);
        $persen_b    = ($std_detik_b > 0) ? ($hadir_b / $std_detik_b) * 100 : 100;

        $tren_bulanan[$bln_k]['sum_persen'] += $persen_b;
        $tren_bulanan[$bln_k]['cnt_peg']++;
        $tren_bulanan[$bln_k]['total_tk'] += $b_tk;
        $tren_bulanan[$bln_k]['total_telat_pc_mnt'] += (int)floor(($b_telat + $b_pc) / 60);

        $rem_b = $remun_per_peg_bln[$pid][$bln_k] ?? null;
        if ($rem_b) {
            $p_absen_apel    += (int)($rem_b['absen_apel'] ?? 0);
            $p_absen_upacara += (int)($rem_b['absen_upacara'] ?? 0);
            $p_pot_apel_au   += (float)($rem_b['pot_apel_upacara'] ?? 0);
        }
        $detik_t_b = $b_telat + $b_pc;
        $jam_t_b = ($detik_t_b >= 3600) ? (int)floor($detik_t_b / 3600) : 0;
        $p2_b    = $is_tubel ? 0.0 : (($jam_t_b * $trf_telat_st) + ($b_tk * $trf_tk_st) + (float)($rem_b['pot_apel_upacara'] ?? 0));
        if ($hk_b > 0) {
            $p_sum_persen_p2 += $p2_b;
            $p_cnt_bln_p2++;
        }
    }

    $p_std_detik_tot = $p_hk_tot_peg * $detik_per_hari_std;
    $p_kurang_tot    = $is_tubel ? 0 : ($p_detik_telat + $p_detik_pc + ($p_tk * $detik_per_hari_std));
    $p_hadir_detik   = max(0, $p_std_detik_tot - $p_kurang_tot);
    $p_persen_hadir  = ($p_std_detik_tot > 0) ? ($p_hadir_detik / $p_std_detik_tot) * 100 : 100;

    $mnt_telat = (int)floor($p_detik_telat / 60);
    $mnt_pc    = (int)floor($p_detik_pc / 60);
    $h_efektif = $p_wfo + $p_wfh + $p_dl + $p_dd;

    $kpi_total_detik_kerja += $p_detik_kerja;
    $kpi_total_detik_std   += $p_std_detik_tot;
    $kpi_total_menit_telat += $mnt_telat;
    $kpi_total_menit_pc    += $mnt_pc;
    $kpi_total_tk          += $p_tk;
    $kpi_sum_persen_hadir  += $p_persen_hadir;

    $rekap_pegawai[] = [
        'id_pegawai'    => $pid,
        'nama'          => $p['nama'],
        'nip'           => $p['nip'],
        'status_kep'    => $st_kep . ($is_tubel ? ' (Tubel)' : ''),
        'kelas_jabatan' => $p['kelas_jabatan'] ?? '-',
        'hari_std'      => $total_hari_kerja_periode,
        'hadir_h'       => $h_efektif,
        'wfo'           => $p_wfo,
        'wfh_wfa'       => $p_wfh,
        'dl_dd'         => $p_dl + $p_dd,
        'csi'           => $p_csi,
        'tk'            => $p_tk,
        'detik_kerja'   => $p_detik_kerja,
        'menit_telat'   => $mnt_telat,
        'menit_pc'      => $mnt_pc,
        'absen_apel'    => $p_absen_apel,
        'absen_upacara' => $p_absen_upacara,
        'pot_apel_au'   => $p_pot_apel_au,
        'persen_hadir'  => $p_persen_hadir,
        'rata_p2'       => ($p_cnt_bln_p2 > 0) ? ($p_sum_persen_p2 / $p_cnt_bln_p2) : 0.0
    ];
}

$jml_peg_aktif = count($rekap_pegawai);
$kpi_rata_persen = ($jml_peg_aktif > 0) ? ($kpi_sum_persen_hadir / $jml_peg_aktif) : 0;

// Data Kesiapan Audit & Pemeriksaan
$audit_berkas_pending = [];
$cek_sv = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'status_verif'");
if ($cek_sv && mysqli_num_rows($cek_sv) > 0) {
    $st_wajib = "'Cuti', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'WFH', 'WFA', 'Sakit'";
    $q_abp = mysqli_query($koneksi, "SELECT a.id_absensi, a.tanggal, a.status_kerja, a.status, a.status_verif, a.file_dukung, p.nama, p.nip
        FROM absensi a
        INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
        WHERE $where_abs_tgl
        AND (a.status_kerja IN ($st_wajib) OR a.status IN ($st_wajib))
        AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%')
        AND (a.status_verif IS NULL OR a.status_verif = '' OR a.status_verif = 'Menunggu' OR a.file_dukung IS NULL OR a.file_dukung = '')
        ORDER BY a.tanggal DESC LIMIT 50");
    if ($q_abp) {
        while ($rabp = mysqli_fetch_assoc($q_abp)) $audit_berkas_pending[] = $rabp;
    }
}

// Rekap Frekuensi Sanggah (Absensi + Apel/Upacara)
$rekap_sanggah_freq = [];
$cek_sg1 = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_absensi'");
if ($cek_sg1 && mysqli_num_rows($cek_sg1) > 0) {
    $w_sg1 = ($mode_laporan === 'bulanan') ? "s.tanggal_absen LIKE '{$tahun_pilih}-{$bulan_pilih}%'" : "YEAR(s.tanggal_absen) = '$tahun_pilih'";
    $q_s1 = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nama, p.nip, COUNT(*) AS jml,
        SUM(CASE WHEN s.status='Disetujui' THEN 1 ELSE 0 END) AS acc,
        SUM(CASE WHEN s.status='Menunggu' THEN 1 ELSE 0 END) AS wait
        FROM sanggah_absensi s
        INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai
        WHERE $w_sg1
        GROUP BY p.id_pegawai ORDER BY jml DESC LIMIT 30");
    if ($q_s1) {
        while ($rs1 = mysqli_fetch_assoc($q_s1)) {
            $rekap_sanggah_freq[(int)$rs1['id_pegawai']] = [
                'nama' => $rs1['nama'], 'nip' => $rs1['nip'],
                'sg_absen' => (int)$rs1['jml'], 'sg_absen_acc' => (int)$rs1['acc'],
                'sg_apel' => 0, 'sg_apel_acc' => 0
            ];
        }
    }
}
$cek_sg2 = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_apel_upacara'");
if ($cek_sg2 && mysqli_num_rows($cek_sg2) > 0) {
    $w_sg2 = ($mode_laporan === 'bulanan') ? "j.periode = '{$tahun_pilih}-{$bulan_pilih}'" : "j.periode LIKE '{$tahun_pilih}-%'";
    $q_s2 = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nama, p.nip, COUNT(*) AS jml,
        SUM(CASE WHEN s.status='Disetujui' THEN 1 ELSE 0 END) AS acc
        FROM sanggah_apel_upacara s
        INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
        INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai
        WHERE $w_sg2
        GROUP BY p.id_pegawai");
    if ($q_s2) {
        while ($rs2 = mysqli_fetch_assoc($q_s2)) {
            $idp2 = (int)$rs2['id_pegawai'];
            if (!isset($rekap_sanggah_freq[$idp2])) {
                $rekap_sanggah_freq[$idp2] = [
                    'nama' => $rs2['nama'], 'nip' => $rs2['nip'],
                    'sg_absen' => 0, 'sg_absen_acc' => 0,
                    'sg_apel' => 0, 'sg_apel_acc' => 0
                ];
            }
            $rekap_sanggah_freq[$idp2]['sg_apel']     = (int)$rs2['jml'];
            $rekap_sanggah_freq[$idp2]['sg_apel_acc'] = (int)$rs2['acc'];
        }
    }
}

// Jejak Audit Edit Manual Admin
$list_audit_manual = [];
$w_aud = ($mode_laporan === 'bulanan') ? "l.tanggal LIKE '{$tahun_pilih}-{$bulan_pilih}%'" : "YEAR(l.tanggal) = '$tahun_pilih'";
$q_aud = mysqli_query($koneksi, "SELECT l.*, p.nama, p.nip
    FROM log_audit_absensi l
    INNER JOIN pegawai p ON l.id_pegawai = p.id_pegawai
    WHERE $w_aud
    ORDER BY l.waktu_ubah DESC LIMIT 100");
if ($q_aud) {
    while ($raud = mysqli_fetch_assoc($q_aud)) $list_audit_manual[] = $raud;
}

// Temuan Anomali GPS / Indikasi Fake GPS & Titip Absen
$list_anomali_gps = [];
$cek_col_anom = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'flag_anomali'");
if ($cek_col_anom && mysqli_num_rows($cek_col_anom) > 0) {
    $w_anom = ($mode_laporan === 'bulanan') ? "a.tanggal LIKE '{$tahun_pilih}-{$bulan_pilih}%'" : "YEAR(a.tanggal) = '$tahun_pilih'";
    $q_anom = mysqli_query($koneksi, "SELECT a.tanggal, a.jam_masuk, a.status_kerja, a.ip_absen, a.akurasi_gps, a.lat_absen, a.lng_absen, a.catatan_anomali, a.foto_masuk, p.nama, p.nip
        FROM absensi a
        INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
        WHERE $w_anom AND a.flag_anomali = 1
        ORDER BY a.tanggal DESC, a.id_absensi DESC LIMIT 100");
    if ($q_anom) {
        while ($ranom = mysqli_fetch_assoc($q_anom)) $list_anomali_gps[] = $ranom;
    }
}

$is_excel = (isset($_GET['export']) && $_GET['export'] === 'excel');
if ($is_excel) {
    $lbl_ex = ($mode_laporan === 'bulanan') ? "{$nama_bulan_id[$bulan_pilih]}_{$tahun_pilih}" : "Tahunan_{$tahun_pilih}";
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Statistik_Audit_Absensi_{$lbl_ex}.xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Statistik &amp; Audit Presensi - SIAP PKTJ</title>
    <?php if (!$is_excel) { ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
    <?php } else { ?>
    <style>
        body { background-color: #ffffff; font-family: Arial, sans-serif; font-size: 10pt; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #64748b; padding: 5px 7px; vertical-align: middle; }
        th { background-color: #e2e8f0; font-weight: bold; }
        .text-nip, .nip { mso-number-format: "\@"; }
    </style>
    <?php } ?>
    <style>
        body { font-family: Arial, sans-serif; background-color: #f4f6f9; }
        @media print {
            @page { size: landscape; margin: 10mm; }
            .no-print { display: none !important; }
            .col-md-10 { width: 100% !important; max-width: 100% !important; padding: 0 !important; }
            .tab-pane { display: block !important; opacity: 1 !important; margin-bottom: 18px; }
        }
    </style>
</head>
<body class="bg-light">
<div class="container-fluid">
    <div class="row">
        <?php if (!$is_excel) { include 'sidebar.php'; } ?>

        <div class="<?= $is_excel ? 'col-12' : 'col-md-10 p-4'; ?>" style="min-width: 0;">
            <?php if (!$is_excel) { ?>
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2 no-print">
                <div>
                    <h4 class="fw-bold mb-1"><i class="bi bi-bar-chart-line-fill text-primary me-2"></i>Statistik &amp; Audit Presensi (Bulanan / Tahunan)</h4>
                    <small class="text-muted">Laporan kinerja kehadiran, tren kedisiplinan, dan kelengkapan bukti pemeriksaan (Itjen / BPK / BPKP).</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="statistik_absensi.php?tahun=<?= $tahun_pilih; ?>&mode=<?= urlencode($mode_laporan); ?>&bulan=<?= urlencode($bulan_pilih); ?>&status_kep=<?= urlencode($filter_status_kep); ?>&pegawai=<?= $filter_id_peg; ?>&export=excel" class="btn btn-success btn-sm fw-bold px-3">
                        <i class="bi bi-file-earmark-excel me-1"></i>Export Excel
                    </a>
                    <button onclick="window.print()" class="btn btn-dark btn-sm fw-bold px-3">
                        <i class="bi bi-printer me-1"></i>Cetak Laporan Audit
                    </button>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="card border-0 shadow-sm mb-3 no-print">
                <div class="card-body py-2 px-3">
                    <form method="GET" class="row g-2 align-items-end">
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Tahun</label>
                            <select name="tahun" class="form-select form-select-sm">
                                <?php for ($y = (int)date('Y') + 1; $y >= 2023; $y--) { ?>
                                    <option value="<?= $y; ?>" <?= $tahun_pilih === $y ? 'selected' : ''; ?>><?= $y; ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Periode</label>
                            <select name="mode" id="modeLap" class="form-select form-select-sm" onchange="document.getElementById('boxBulan').style.display=(this.value==='bulanan'?'block':'none')">
                                <option value="tahunan" <?= $mode_laporan === 'tahunan' ? 'selected' : ''; ?>>Tahunan (Jan–Des)</option>
                                <option value="bulanan" <?= $mode_laporan === 'bulanan' ? 'selected' : ''; ?>>Bulanan</option>
                            </select>
                        </div>
                        <div class="col-md-2" id="boxBulan" style="display:<?= $mode_laporan === 'bulanan' ? 'block' : 'none'; ?>;">
                            <label class="form-label small fw-bold mb-1">Bulan</label>
                            <select name="bulan" class="form-select form-select-sm">
                                <?php foreach ($nama_bulan_id as $kb => $nb) { ?>
                                    <option value="<?= $kb; ?>" <?= $bulan_pilih === $kb ? 'selected' : ''; ?>><?= $nb; ?></option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Status Kepegawaian</label>
                            <select name="status_kep" class="form-select form-select-sm">
                                <option value="ALL" <?= $filter_status_kep === 'ALL' ? 'selected' : ''; ?>>Semua Status</option>
                                <option value="PNS" <?= $filter_status_kep === 'PNS' ? 'selected' : ''; ?>>PNS</option>
                                <option value="CPNS" <?= $filter_status_kep === 'CPNS' ? 'selected' : ''; ?>>CPNS</option>
                                <option value="PPPK" <?= $filter_status_kep === 'PPPK' ? 'selected' : ''; ?>>PPPK</option>
                                <option value="BLU" <?= $filter_status_kep === 'BLU' ? 'selected' : ''; ?>>BLU / Non-ASN</option>
                                <option value="TUBEL" <?= $filter_status_kep === 'TUBEL' ? 'selected' : ''; ?>>Tugas Belajar</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold mb-1">Pegawai</label>
                            <select name="pegawai" class="form-select form-select-sm">
                                <option value="0">-- Semua Pegawai --</option>
                                <?php foreach ($all_pegawai_opt as $po) { ?>
                                    <option value="<?= (int)$po['id_pegawai']; ?>" <?= $filter_id_peg === (int)$po['id_pegawai'] ? 'selected' : ''; ?>>
                                        <?= htmlspecialchars($po['nama']); ?> (<?= htmlspecialchars($po['nip']); ?>)
                                    </option>
                                <?php } ?>
                            </select>
                        </div>
                        <div class="col-md-1">
                            <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold">Tampil</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- 4 Kartu KPI -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-primary">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Rata-Rata % Kehadiran</div>
                            <h3 class="fw-bold text-primary mb-0 mt-1"><?= number_format($kpi_rata_persen, 2, ',', '.'); ?>%</h3>
                            <small class="text-muted"><?= $jml_peg_aktif; ?> pegawai &bull; <?= $total_hari_kerja_periode; ?> hari kerja</small>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-success">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Akumulasi Jam Kerja Aktual</div>
                            <h3 class="fw-bold text-success mb-0 mt-1"><?= formatDurasiStat($kpi_total_detik_kerja); ?> <small class="fs-6 fw-normal">jam</small></h3>
                            <small class="text-muted">Standar: <?= formatDurasiStat($kpi_total_detik_std); ?> jam</small>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-warning">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Total Telat &amp; Pulang Cepat</div>
                            <h3 class="fw-bold text-warning-emphasis mb-0 mt-1"><?= number_format($kpi_total_menit_telat + $kpi_total_menit_pc, 0, ',', '.'); ?> <small class="fs-6 fw-normal">mnt</small></h3>
                            <small class="text-muted">Telat: <?= $kpi_total_menit_telat; ?>m &bull; PC: <?= $kpi_total_menit_pc; ?>m</small>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-danger">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Total Tanpa Keterangan (TK)</div>
                            <h3 class="fw-bold text-danger mb-0 mt-1"><?= $kpi_total_tk; ?> <small class="fs-6 fw-normal">hari</small></h3>
                            <small class="text-muted">Temuan berkas pending: <strong><?= count($audit_berkas_pending); ?></strong></small>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabs Navigasi -->
            <ul class="nav nav-tabs mb-3 no-print" id="statTab" role="tablist">
                <li class="nav-item"><button class="nav-link active fw-bold" data-bs-toggle="tab" data-bs-target="#tabTren" type="button">1. Ringkasan &amp; Grafik Tren</button></li>
                <li class="nav-item"><button class="nav-link fw-bold" data-bs-toggle="tab" data-bs-target="#tabRekap" type="button">2. Rekap Per Pegawai</button></li>
                <li class="nav-item">
                    <button class="nav-link fw-bold" data-bs-toggle="tab" data-bs-target="#tabAudit" type="button">
                        3. Kesiapan Audit &amp; Anomali
                        <?php $cnt_badge_audit = count($audit_berkas_pending) + count($list_anomali_gps); ?>
                        <?php if ($cnt_badge_audit > 0) { ?>
                            <span class="badge bg-danger rounded-pill ms-1"><?= $cnt_badge_audit; ?></span>
                        <?php } ?>
                    </button>
                </li>
                <li class="nav-item"><button class="nav-link fw-bold" data-bs-toggle="tab" data-bs-target="#tabParam" type="button">4. Parameter &amp; Arsip</button></li>
            </ul>
            <?php } ?>

            <div class="tab-content">
                <?php if (!$is_excel) { ?>
                <!-- TAB 1: GRAFIK & SUMBER DATA -->
                <div class="tab-pane fade show active" id="tabTren">
                    <div class="row g-3 mb-4">
                        <div class="col-lg-8">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-header bg-white fw-bold">Tren % Kehadiran &amp; Kedisiplinan (<?= $mode_laporan === 'bulanan' ? $nama_bulan_id[$bulan_pilih] . ' ' : ''; ?><?= $tahun_pilih; ?>)</div>
                                <div class="card-body">
                                    <canvas id="chartTrenKehadiran" height="120"></canvas>
                                </div>
                            </div>
                        </div>
                        <div class="col-lg-4">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-header bg-white fw-bold">Sumber Data Absensi (Audit Trail)</div>
                                <div class="card-body p-0">
                                    <ul class="list-group list-group-flush small">
                                        <?php foreach ($sumber_data_count as $lbl_s => $cnt_s) { ?>
                                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                                <span><?= htmlspecialchars($lbl_s); ?></span>
                                                <span class="badge bg-primary rounded-pill"><?= number_format($cnt_s, 0, ',', '.'); ?> record</span>
                                            </li>
                                        <?php } ?>
                                    </ul>
                                    <div class="p-3 small text-muted">
                                        Menunjukkan proporsi data otomatis mesin vs unggahan web/sanggah untuk verifikasi keabsahan data.
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php } ?>

                <!-- TAB 2: REKAP PER PEGAWAI (Tampil juga di Export Excel) -->
                <div class="tab-pane fade <?= $is_excel ? 'show active' : ''; ?>" id="tabRekap">
                    <div class="card border-0 shadow-sm mb-4">
                        <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <span>Rekapitulasi Statistik Kehadiran Pegawai (<?= $mode_laporan === 'bulanan' ? $nama_bulan_id[$bulan_pilih] . ' ' : 'Tahun '; ?><?= $tahun_pilih; ?>)</span>
                            <div class="d-flex align-items-center gap-2">
                                <?php if (!$is_excel) { ?>
                                    <input type="text" class="form-control form-control-sm no-print" style="width: 200px;" placeholder="Cari Nama / NIP..." oninput="siapFilterTabel(this, '#tabelStatRekap')">
                                <?php } ?>
                                <small class="text-muted fw-normal">Total <?= $jml_peg_aktif; ?> Pegawai</small>
                            </div>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-bordered table-hover align-middle mb-0" id="tabelStatRekap" style="font-size:12px;" border="1">
                                    <thead class="table-light text-center">
                                        <tr>
                                            <th>No</th>
                                            <th class="text-start">Nama Pegawai / NIP</th>
                                            <th>Status / Kls</th>
                                            <th>Hari Std</th>
                                            <th>Hadir (H)</th>
                                            <th>WFO</th>
                                            <th>WFH/WFA</th>
                                            <th>DL/DD</th>
                                            <th>C/S/I</th>
                                            <th class="text-danger">TK</th>
                                            <th>Total Jam Kerja</th>
                                            <th>Telat (Menit)</th>
                                            <th>Pulang Cepat (Menit)</th>
                                            <th>Apel/Upacara (Pot %)</th>
                                            <th>% Kehadiran</th>
                                            <th>Rata2 Pengurang P2</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php if (empty($rekap_pegawai)) { ?>
                                            <tr><td colspan="16" class="text-center py-4 text-muted">Tidak ada data pegawai sesuai filter.</td></tr>
                                        <?php } else {
                                            $no_r = 1;
                                            foreach ($rekap_pegawai as $rp) { ?>
                                            <tr>
                                                <td class="text-center"><?= $no_r++; ?></td>
                                                <td>
                                                    <strong><?= htmlspecialchars($rp['nama']); ?></strong>
                                                    <div class="text-muted small"><?= htmlspecialchars($rp['nip']); ?></div>
                                                </td>
                                                <td class="text-center"><?= htmlspecialchars($rp['status_kep']); ?> (Kls <?= htmlspecialchars($rp['kelas_jabatan']); ?>)</td>
                                                <td class="text-center"><?= $rp['hari_std']; ?></td>
                                                <td class="text-center fw-bold text-success"><?= $rp['hadir_h']; ?></td>
                                                <td class="text-center"><?= $rp['wfo']; ?></td>
                                                <td class="text-center"><?= $rp['wfh_wfa']; ?></td>
                                                <td class="text-center"><?= $rp['dl_dd']; ?></td>
                                                <td class="text-center"><?= $rp['csi']; ?></td>
                                                <td class="text-center fw-bold text-danger"><?= $rp['tk']; ?></td>
                                                <td class="text-center fw-bold text-primary"><?= formatDurasiStat($rp['detik_kerja']); ?> jam</td>
                                                <td class="text-center <?= $rp['menit_telat'] > 0 ? 'text-danger fw-bold' : ''; ?>"><?= $rp['menit_telat']; ?></td>
                                                <td class="text-center <?= $rp['menit_pc'] > 0 ? 'text-warning-emphasis fw-bold' : ''; ?>"><?= $rp['menit_pc']; ?></td>
                                                <td class="text-center"><?= number_format($rp['pot_apel_au'], 2, ',', '.'); ?>% <small class="text-muted">(A:<?= $rp['absen_apel']; ?>/U:<?= $rp['absen_upacara']; ?>)</small></td>
                                                <td class="text-center fw-bold <?= $rp['persen_hadir'] < 85 ? 'text-danger' : 'text-success'; ?>"><?= number_format($rp['persen_hadir'], 2, ',', '.'); ?>%</td>
                                                <td class="text-center"><?= number_format($rp['rata_p2'], 2, ',', '.'); ?>%</td>
                                            </tr>
                                        <?php } } ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <?php if (!$is_excel) { ?>
                <!-- TAB 3: KESIAPAN AUDIT & ANOMALI -->
                <div class="tab-pane fade" id="tabAudit">
                    <div class="row g-3">
                        <div class="col-lg-6">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <span class="text-danger"><i class="bi bi-file-earmark-x me-1"></i>Temuan Berkas Belum Verifikasi / Kosong (<?= count($audit_berkas_pending); ?>)</span>
                                    <div class="d-flex gap-2">
                                        <a href="verifikasi_absensi.php" class="btn btn-outline-danger btn-sm py-0 px-2">Verifikasi Berkas &rarr;</a>
                                        <a href="verifikasi_wfh_wfa.php" class="btn btn-outline-primary btn-sm py-0 px-2">Verifikasi WFH/WFA &rarr;</a>
                                    </div>
                                </div>
                                <div class="card-body p-0">
                                    <?php if (empty($audit_berkas_pending)) { ?>
                                        <div class="text-center text-success py-4 small"><i class="bi bi-check-circle-fill me-1"></i>Seluruh data dukung ketidakhadiran/WFH/WFA sudah lengkap &amp; terverifikasi.</div>
                                    <?php } else { ?>
                                        <div class="table-responsive" style="max-height:280px;overflow-y:auto;">
                                            <table class="table table-sm table-hover mb-0" style="font-size:12px;">
                                                <thead class="table-light"><tr><th class="ps-3">Pegawai</th><th>Tanggal</th><th>Status</th><th>Masalah</th></tr></thead>
                                                <tbody>
                                                    <?php foreach ($audit_berkas_pending as $abp) {
                                                        $msl = empty($abp['file_dukung']) ? 'Tanpa Berkas' : 'Belum Diverifikasi';
                                                    ?>
                                                    <tr>
                                                        <td class="ps-3"><strong><?= htmlspecialchars($abp['nama']); ?></strong><div class="text-muted"><?= htmlspecialchars($abp['nip']); ?></div></td>
                                                        <td><?= date('d/m/Y', strtotime($abp['tanggal'])); ?></td>
                                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($abp['status_kerja'] ?: $abp['status']); ?></span></td>
                                                        <td><span class="badge bg-danger"><?= $msl; ?></span></td>
                                                    </tr>
                                                    <?php } ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-6">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-header bg-white fw-bold"><i class="bi bi-exclamation-diamond text-warning me-1"></i>Frekuensi Pengajuan Sanggah Per Pegawai</div>
                                <div class="card-body p-0">
                                    <?php if (empty($rekap_sanggah_freq)) { ?>
                                        <div class="text-center text-muted py-4 small">Belum ada pengajuan sanggah pada periode ini.</div>
                                    <?php } else { ?>
                                        <div class="table-responsive" style="max-height:280px;overflow-y:auto;">
                                            <table class="table table-sm table-hover mb-0" style="font-size:12px;">
                                                <thead class="table-light"><tr><th class="ps-3">Pegawai</th><th class="text-center">Sanggah Absen</th><th class="text-center">Sanggah Apel</th><th class="text-center">Total</th></tr></thead>
                                                <tbody>
                                                    <?php foreach ($rekap_sanggah_freq as $rsf) { ?>
                                                    <tr>
                                                        <td class="ps-3"><strong><?= htmlspecialchars($rsf['nama']); ?></strong><div class="text-muted"><?= htmlspecialchars($rsf['nip']); ?></div></td>
                                                        <td class="text-center"><?= $rsf['sg_absen']; ?> <small class="text-success">(<?= $rsf['sg_absen_acc']; ?> ACC)</small></td>
                                                        <td class="text-center"><?= $rsf['sg_apel']; ?> <small class="text-success">(<?= $rsf['sg_apel_acc']; ?> ACC)</small></td>
                                                        <td class="text-center fw-bold"><?= $rsf['sg_absen'] + $rsf['sg_apel']; ?></td>
                                                    </tr>
                                                    <?php } ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <div class="card border-0 shadow-sm mb-3 border-start border-4 border-danger">
                                <div class="card-header bg-white fw-bold d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <span class="text-danger"><i class="bi bi-geo-alt-fill me-1"></i>Deteksi Anomali GPS / Indikasi Fake GPS &amp; Titip Absen (<?= count($list_anomali_gps); ?>)</span>
                                    <div class="d-flex gap-2">
                                        <a href="radar_anomali.php<?= ($mode_laporan === 'bulanan') ? '?bulan=' . urlencode($tahun_pilih . '-' . $bulan_pilih) : ''; ?>" class="btn btn-danger btn-sm py-0 px-2">Tindak Lanjut di Radar Anomali &rarr;</a>
                                        <a href="master_lokasi.php" class="btn btn-outline-danger btn-sm py-0 px-2">Atur WiFi &amp; Keamanan &rarr;</a>
                                    </div>
                                </div>
                                <div class="card-body p-0">
                                    <?php if (empty($list_anomali_gps)) { ?>
                                        <div class="text-center text-success py-4 small"><i class="bi bi-shield-check me-1"></i>Tidak ditemukan indikasi Fake GPS atau titip absen pada periode ini.</div>
                                    <?php } else { ?>
                                        <div class="table-responsive" style="max-height:280px;overflow-y:auto;">
                                            <table class="table table-sm table-hover mb-0" style="font-size:12px;">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th class="ps-3">Tanggal</th>
                                                        <th>Pegawai</th>
                                                        <th>Mode</th>
                                                        <th>IP &amp; Akurasi GPS</th>
                                                        <th>Indikasi Anomali</th>
                                                        <th class="pe-3">Foto</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($list_anomali_gps as $ang) { ?>
                                                    <tr>
                                                        <td class="ps-3"><?= date('d/m/Y', strtotime($ang['tanggal'])); ?> <small class="text-muted"><?= substr($ang['jam_masuk'] ?? '', 0, 5); ?></small></td>
                                                        <td><strong><?= htmlspecialchars($ang['nama']); ?></strong><div class="text-muted"><?= htmlspecialchars($ang['nip']); ?></div></td>
                                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($ang['status_kerja'] ?: '-'); ?></span></td>
                                                        <td><code><?= htmlspecialchars($ang['ip_absen'] ?: '-'); ?></code> &bull; <?= $ang['akurasi_gps'] !== null ? htmlspecialchars($ang['akurasi_gps']) . ' m' : '-'; ?></td>
                                                        <td class="text-danger fw-semibold"><?= htmlspecialchars($ang['catatan_anomali'] ?: '-'); ?></td>
                                                        <td class="pe-3">
                                                            <?php if (!empty($ang['foto_masuk'])) { ?>
                                                                <a href="../assets/uploads/absensi/<?= urlencode($ang['foto_masuk']); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2">Foto</a>
                                                            <?php } else { echo '-'; } ?>
                                                        </td>
                                                    </tr>
                                                    <?php } ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>

                        <div class="col-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-header bg-white fw-bold"><i class="bi bi-shield-check text-primary me-1"></i>Jejak Koreksi / Edit Manual Admin (Audit Trail)</div>
                                <div class="card-body p-0">
                                    <?php if (empty($list_audit_manual)) { ?>
                                        <div class="text-center text-muted py-4 small">Belum ada aktivitas edit manual admin yang tercatat pada periode ini.</div>
                                    <?php } else { ?>
                                        <div class="table-responsive" style="max-height:300px;overflow-y:auto;">
                                            <table class="table table-sm table-hover mb-0" style="font-size:12px;">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th class="ps-3">Waktu Ubah</th>
                                                        <th>Pegawai</th>
                                                        <th>Tgl Absen</th>
                                                        <th>Perubahan Status</th>
                                                        <th>Jam Masuk</th>
                                                        <th>Jam Pulang</th>
                                                        <th>Diubah Oleh</th>
                                                        <th>Catatan</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($list_audit_manual as $la) { ?>
                                                    <tr>
                                                        <td class="ps-3 text-muted"><?= date('d/m/Y H:i', strtotime($la['waktu_ubah'])); ?></td>
                                                        <td><strong><?= htmlspecialchars($la['nama']); ?></strong></td>
                                                        <td><?= date('d/m/Y', strtotime($la['tanggal'])); ?></td>
                                                        <td><span class="text-muted"><?= htmlspecialchars($la['status_lama']); ?></span> &rarr; <strong><?= htmlspecialchars($la['status_baru']); ?></strong></td>
                                                        <td><?= htmlspecialchars($la['jam_masuk_lama']); ?> &rarr; <strong><?= htmlspecialchars($la['jam_masuk_baru']); ?></strong></td>
                                                        <td><?= htmlspecialchars($la['jam_keluar_lama']); ?> &rarr; <strong><?= htmlspecialchars($la['jam_keluar_baru']); ?></strong></td>
                                                        <td><span class="badge bg-info text-dark"><?= htmlspecialchars($la['diubah_oleh']); ?></span></td>
                                                        <td><?= htmlspecialchars($la['catatan'] ?: '-'); ?></td>
                                                    </tr>
                                                    <?php } ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php } ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- TAB 4: PARAMETER & ARSIP -->
                <div class="tab-pane fade" id="tabParam">
                    <div class="row g-3">
                        <div class="col-lg-5">
                            <div class="card border-0 shadow-sm mb-3">
                                <div class="card-header bg-white fw-bold">Parameter Aturan Jam Kerja &amp; Potongan</div>
                                <div class="card-body small">
                                    <ul class="mb-0">
                                        <li><strong>Mode Jam Kerja Aktif:</strong> <?= htmlspecialchars($kat_std); ?> (Sen–Kam: <?= substr($jam_masuk_std,0,5); ?>–<?= substr($jam_pulang_std,0,5); ?>, Jumat: <?= substr($jam_masuk_jum,0,5); ?>–<?= substr($jam_pulang_jum,0,5); ?>)</li>
                                        <li><strong>Toleransi Keterlambatan:</strong> <?= $toleransi_telat_m; ?> Menit</li>
                                        <li><strong>Potongan Disiplin BLU:</strong> 0,50% / jam Telat/Pulang Cepat + 4,00% / hari TK</li>
                                        <li><strong>Potongan Apel &amp; Upacara:</strong> Apel = 0,50% | Upacara = 1,00%</li>
                                    </ul>
                                </div>
                            </div>
                            <div class="card border-0 shadow-sm">
                                <div class="card-header bg-white fw-bold">Status Arsip SKPK Tahun <?= $tahun_pilih; ?></div>
                                <div class="card-body p-0">
                                    <table class="table table-sm mb-0" style="font-size:12px;">
                                        <thead class="table-light"><tr><th class="ps-3">Bulan</th><th>Status</th><th>Tgl Arsip</th></tr></thead>
                                        <tbody>
                                            <?php foreach ($nama_bulan_id as $kb => $nb) {
                                                $ar = $arsip_bulan_map[$kb] ?? null;
                                            ?>
                                            <tr>
                                                <td class="ps-3"><?= $nb; ?></td>
                                                <td><?= $ar ? '<span class="badge bg-success">Terarsip (' . (int)$ar['jml'] . ' peg)</span>' : '<span class="badge bg-light text-muted border">Belum Diarsip</span>'; ?></td>
                                                <td class="text-muted"><?= $ar ? date('d/m/Y', strtotime($ar['tgl_arsip'])) : '-'; ?></td>
                                            </tr>
                                            <?php } ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-7">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-header bg-white fw-bold">Daftar Tanggal Merah &amp; Cuti Bersama Tahun <?= $tahun_pilih; ?> (<?= count($list_libur_tahun); ?> Hari)</div>
                                <div class="card-body p-0">
                                    <div class="table-responsive" style="max-height:420px;overflow-y:auto;">
                                        <table class="table table-sm table-hover mb-0" style="font-size:12px;">
                                            <thead class="table-light"><tr><th class="ps-3">No</th><th>Tanggal</th><th>Keterangan Libur Nasional / Cuti Bersama</th></tr></thead>
                                            <tbody>
                                                <?php if (empty($list_libur_tahun)) { ?>
                                                    <tr><td colspan="3" class="text-center py-3 text-muted">Belum ada data hari libur pada tahun <?= $tahun_pilih; ?>.</td></tr>
                                                <?php } else {
                                                    $nhl = 1;
                                                    foreach ($list_libur_tahun as $hl) { ?>
                                                    <tr>
                                                        <td class="ps-3"><?= $nhl++; ?></td>
                                                        <td class="fw-semibold"><?= date('d/m/Y', strtotime($hl['tanggal'])); ?></td>
                                                        <td><?= htmlspecialchars($hl['keterangan']); ?></td>
                                                    </tr>
                                                <?php } } ?>
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
                <?php } ?>
            </div>
        </div>
    </div>
</div>

<?php if (!$is_excel) { ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const ctxTren = document.getElementById('chartTrenKehadiran');
if (ctxTren) {
    new Chart(ctxTren, {
        type: 'bar',
        data: {
            labels: <?= json_encode(array_column($tren_bulanan, 'label')); ?>,
            datasets: [
                {
                    type: 'line',
                    label: 'Rata-rata % Kehadiran',
                    data: <?= json_encode(array_map(fn($t) => $t['cnt_peg'] > 0 ? round($t['sum_persen'] / $t['cnt_peg'], 2) : 0, $tren_bulanan)); ?>,
                    borderColor: '#0d6efd',
                    backgroundColor: 'rgba(13, 110, 253, 0.15)',
                    tension: 0.3,
                    yAxisID: 'y'
                },
                {
                    label: 'Total Hari TK',
                    data: <?= json_encode(array_column($tren_bulanan, 'total_tk')); ?>,
                    backgroundColor: 'rgba(220, 53, 69, 0.75)',
                    yAxisID: 'y1'
                }
            ]
        },
        options: {
            responsive: true,
            scales: {
                y:  { type: 'linear', position: 'left', min: 0, max: 100, title: { display: true, text: '% Kehadiran' } },
                y1: { type: 'linear', position: 'right', min: 0, grid: { drawOnChartArea: false }, title: { display: true, text: 'Hari TK' } }
            }
        }
    });
}
</script>
<?php } ?>
</body>
</html>
