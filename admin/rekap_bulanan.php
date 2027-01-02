<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/tarif_potongan.php';
$tarif_p2_blu  = getTarifPotonganP2($koneksi);
$trf_telat_blu = $tarif_p2_blu['telat_jam'];
$trf_tk_blu    = $tarif_p2_blu['tk_hari'];

wajibAksesMenu($koneksi, 'rekap_blu');
date_default_timezone_set('Asia/Jakarta');

// Pastikan kolom pendukung tersedia otomatis
$kolom_abs_cek = [
    'status_kerja' => "VARCHAR(50) DEFAULT NULL",
    'status_waktu' => "VARCHAR(30) DEFAULT 'Tepat Waktu'",
    'jam_keluar'   => "TIME DEFAULT NULL",
    'keterangan'   => "TEXT DEFAULT NULL"
];
foreach ($kolom_abs_cek as $nk => $tk) {
    $cek_k = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE '$nk'");
    if ($cek_k and mysqli_num_rows($cek_k) == 0) {
        mysqli_query($koneksi, "ALTER TABLE absensi ADD COLUMN `$nk` $tk");
    }
}
$cek_kls = mysqli_query($koneksi, "SHOW COLUMNS FROM jabatan LIKE 'kelas_jabatan'");
if ($cek_kls and mysqli_num_rows($cek_kls) == 0) {
    mysqli_query($koneksi, "ALTER TABLE jabatan ADD COLUMN `kelas_jabatan` VARCHAR(50) DEFAULT NULL AFTER `nama_jabatan`");
}

// Normalisasi otomatis status WFA yang masuk dari Portal Pegawai
mysqli_query($koneksi, "UPDATE absensi SET status_kerja = 'WFA' WHERE UPPER(TRIM(COALESCE(status, ''))) = 'WFA' AND (status_kerja IS NULL OR TRIM(status_kerja) = '' OR UPPER(TRIM(status_kerja)) = 'HADIR')");
mysqli_query($koneksi, "UPDATE absensi SET status_kerja = 'WFA' WHERE UPPER(TRIM(COALESCE(status_kerja, ''))) = 'WFA'");
mysqli_query($koneksi, "UPDATE absensi SET status_kerja = 'WFA' WHERE (status_kerja IS NULL OR TRIM(status_kerja) = '' OR UPPER(TRIM(status_kerja)) IN ('HADIR','WFO')) AND (LOWER(COALESCE(keterangan, '')) LIKE '%wfa%' OR LOWER(COALESCE(keterangan, '')) LIKE '%work from anywhere%')");

// Helper menentukan status kehadiran terpadu (kebal perbedaan kolom status vs status_kerja dari portal pegawai)
function getStatusKehadiranTerpadu($row) {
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

function simpanBarisAbsensiDinamisBlu($koneksi, $id_pegawai, $tanggal, $jam_masuk_sql, $jam_keluar_sql, $st_utama, $st_kerja, $st_waktu, $ket) {
    $cek_ada = mysqli_query($koneksi, "SELECT id_absensi FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal' LIMIT 1");
    if (!$cek_ada) {
        $cek_ada = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal' LIMIT 1");
    }
    if ($cek_ada and mysqli_num_rows($cek_ada) > 0) {
        mysqli_query($koneksi, "UPDATE absensi SET 
            status='$st_utama',
            status_kerja='$st_kerja',
            status_waktu='$st_waktu',
            jam_masuk=$jam_masuk_sql,
            jam_keluar=$jam_keluar_sql,
            keterangan='$ket'
            WHERE id_pegawai='$id_pegawai' AND tanggal='$tanggal'");
    } else {
        $data_ins = [
            'id_pegawai'   => "'$id_pegawai'",
            'tanggal'      => "'$tanggal'",
            'jam_masuk'    => $jam_masuk_sql,
            'jam_keluar'   => $jam_keluar_sql,
            'status'       => "'$st_utama'",
            'status_kerja' => "'$st_kerja'",
            'status_waktu' => "'$st_waktu'",
            'keterangan'   => "'$ket'"
        ];
        $q_ca = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
        $cols_ok = [];
        if ($q_ca) {
            while ($ca = mysqli_fetch_assoc($q_ca)) {
                $f = $ca['Field'];
                $cols_ok[] = $f;
                if (!isset($data_ins[$f]) and $ca['Null'] == 'NO' and $ca['Default'] === null and strpos($ca['Extra'], 'auto_increment') === false) {
                    $tp = strtolower($ca['Type']);
                    if (strpos($tp, 'int') !== false or strpos($tp, 'decimal') !== false or strpos($tp, 'float') !== false) $data_ins[$f] = "'0'";
                    elseif (strpos($tp, 'date') !== false) $data_ins[$f] = "'$tanggal'";
                    elseif (strpos($tp, 'time') !== false) $data_ins[$f] = "'00:00:00'";
                    else $data_ins[$f] = "'-'";
                }
            }
        }
        $cf = []; $vf = [];
        foreach ($data_ins as $k => $v) {
            if (in_array($k, $cols_ok)) {
                $cf[] = "`$k`";
                $vf[] = $v;
            }
        }
        mysqli_query($koneksi, "INSERT INTO absensi (" . implode(', ', $cf) . ") VALUES (" . implode(', ', $vf) . ")");
    }
}

$bulan_input = $_GET['bulan'] ?? date('Y-m');
$bulan_safe  = mysqli_real_escape_string($koneksi, $bulan_input);
$tahun_num   = (int) substr($bulan_input, 0, 4);
$bulan_num   = (int) substr($bulan_input, 5, 2);

// Sinkronisasi Otomatis Pengajuan WFA / Tugas Luar dari Portal Pegawai yang sudah Disetujui
$cek_tbl_pengajuan = mysqli_query($koneksi, "SHOW TABLES LIKE 'pengajuan_izin'");
if ($cek_tbl_pengajuan && mysqli_num_rows($cek_tbl_pengajuan) > 0) {
    $q_sync_wfa = mysqli_query($koneksi, "SELECT * FROM pengajuan_izin 
                                          WHERE LOWER(status) IN ('disetujui', 'approved', 'acc') 
                                            AND UPPER(jenis_izin) IN ('WFA', 'WFH', 'DINAS LUAR', 'DINAS DALAM')
                                            AND (tanggal_mulai LIKE '$bulan_safe%' OR tanggal_selesai LIKE '$bulan_safe%')");
    if ($q_sync_wfa) {
        while ($pw = mysqli_fetch_assoc($q_sync_wfa)) {
            $pid_wfa = (int)($pw['id_pegawai'] ?? 0);
            $jns_wfa = strtoupper(trim($pw['jenis_izin'] ?? ''));
            $tgl_m   = $pw['tanggal_mulai'] ?? '';
            $tgl_s   = !empty($pw['tanggal_selesai']) ? $pw['tanggal_selesai'] : $tgl_m;
            if ($pid_wfa > 0 && $tgl_m !== '') {
                $cur_t = strtotime($tgl_m);
                $end_t = strtotime($tgl_s);
                while ($cur_t <= $end_t) {
                    $d_iso = date('Y-m-d', $cur_t);
                    if (strpos($d_iso, $bulan_input) === 0) {
                        $cek_abs_wfa = mysqli_query($koneksi, "SELECT id_absensi FROM absensi WHERE id_pegawai='$pid_wfa' AND tanggal='$d_iso' LIMIT 1");
                        if ($cek_abs_wfa && mysqli_num_rows($cek_abs_wfa) == 0) {
                            $st_k_map = ($jns_wfa === 'DINAS LUAR') ? 'Dinas Luar' : (($jns_wfa === 'DINAS DALAM') ? 'Dinas Dalam' : $jns_wfa);
                            $st_u_map = in_array($st_k_map, ['WFA', 'WFH']) ? 'Hadir' : $st_k_map;
                            $ket_wfa  = mysqli_real_escape_string($koneksi, 'Sinkron Pengajuan Portal: ' . ($pw['keterangan'] ?? $st_k_map));
                            simpanBarisAbsensiDinamisBlu($koneksi, $pid_wfa, $d_iso, "NULL", "NULL", $st_u_map, $st_k_map, 'Tepat Waktu', $ket_wfa);
                        }
                    }
                    $cur_t = strtotime('+1 day', $cur_t);
                }
            }
        }
    }
}

$nama_bulan_id = [
    1 => 'JANUARI', 2 => 'FEBRUARI', 3 => 'MARET', 4 => 'APRIL',
    5 => 'MEI', 6 => 'JUNI', 7 => 'JULI', 8 => 'AGUSTUS',
    9 => 'SEPTEMBER', 10 => 'OKTOBER', 11 => 'NOVEMBER', 12 => 'DESEMBER'
];
$teks_bulan = $nama_bulan_id[$bulan_num] ?? date('F', strtotime($bulan_input . '-01'));

$jam_masuk_std     = '07:30:00';
$jam_pulang_std    = '16:00:00';
$jam_masuk_jum     = '07:30:00';
$jam_pulang_jum    = '16:30:00';
$toleransi_telat_m = 0;

$kat_blu_std = 'Normal';
$q_rm_blu = @mysqli_query($koneksi, "SELECT mode_ramadhan FROM pengaturan WHERE id=1 LIMIT 1");
if ($q_rm_blu and $rm_b = mysqli_fetch_assoc($q_rm_blu)) {
    if ((int)($rm_b['mode_ramadhan'] ?? 0) === 1) $kat_blu_std = 'Ramadhan';
}

// Ambil jadwal & toleransi_telat langsung dari Master Absensi (tabel jam_kerja)
$q_jk = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='$kat_blu_std' ORDER BY id_jam ASC LIMIT 1");
if (!$q_jk or mysqli_num_rows($q_jk) == 0) {
    $q_jk = mysqli_query($koneksi, "SELECT * FROM jam_kerja ORDER BY id_jam ASC LIMIT 1");
}
if ($q_jk and mysqli_num_rows($q_jk) > 0) {
    $jk = mysqli_fetch_assoc($q_jk);
    $jam_masuk_std     = $jk['jam_masuk_sen_kam'] ?? ($jk['jam_masuk_senin_kamis'] ?? ($jk['jam_masuk'] ?? '07:30:00'));
    $jam_pulang_std    = $jk['jam_pulang_sen_kam'] ?? ($jk['jam_pulang_senin_kamis'] ?? ($jk['jam_pulang'] ?? '16:00:00'));
    $jam_masuk_jum     = !empty($jk['jam_masuk_jumat']) ? $jk['jam_masuk_jumat'] : $jam_masuk_std;
    $jam_pulang_jum    = !empty($jk['jam_pulang_jumat']) ? $jk['jam_pulang_jumat'] : $jam_pulang_std;
    $toleransi_telat_m = (int)($jk['toleransi_telat'] ?? 0);
}

// Ambil jadwal WFA jika tersedia di Master Absensi
$jk_wfa = null;
$q_jk_wfa = mysqli_query($koneksi, "SELECT * FROM jam_kerja WHERE kategori='WFA' ORDER BY id_jam ASC LIMIT 1");
if ($q_jk_wfa and mysqli_num_rows($q_jk_wfa) > 0) {
    $jk_wfa = mysqli_fetch_assoc($q_jk_wfa);
}

$detik_tol_masuk = max(0, $toleransi_telat_m * 60);

$map_hl_blu = [];
$q_hl_blu = @mysqli_query($koneksi, "SELECT tanggal FROM hari_libur WHERE tanggal LIKE '$bulan_safe%'");
if ($q_hl_blu) {
    while ($rhl_b = mysqli_fetch_assoc($q_hl_blu)) {
        $map_hl_blu[$rhl_b['tanggal']] = true;
    }
}

include_once '../config/jadwal_shift_helper.php';
$peta_sh_blu          = muatPetaJadwalShift($koneksi, "tanggal LIKE '$bulan_safe%'");
$map_jadwal_shift_blu = $peta_sh_blu['kerja'];
$map_libur_shift_blu  = $peta_sh_blu['libur'];

$jumlah_hari_bulan  = cal_days_in_month(CAL_GREGORIAN, $bulan_num, $tahun_num);
$batas_tgl_hitung_blu = ($bulan_input === date('Y-m')) ? date('Y-m-d') : sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $jumlah_hari_bulan);
$hari_kerja_standar = 0;
for ($d = 1; $d <= $jumlah_hari_bulan; $d++) {
    $tgl_cek = sprintf('%04d-%02d-%02d', $tahun_num, $bulan_num, $d);
    if ($tgl_cek > $batas_tgl_hitung_blu) break;
    $hari_ke = date('N', strtotime($tgl_cek));
    if ($hari_ke <= 5 and !isset($map_hl_blu[$tgl_cek])) {
        $hari_kerja_standar++;
    }
}

// Perpres 21/2023: Normal 7,5 jam/hari (27.000 dtk), Ramadhan 6,5 jam/hari (23.400 dtk)
$detik_per_hari_std  = ($kat_blu_std === 'Ramadhan') ? 23400 : 27000;
$total_detik_standar = $hari_kerja_standar * $detik_per_hari_std;

function formatDurasiDetik($detik) {
    $detik = max(0, (int) round($detik));
    $jam   = floor($detik / 3600);
    $menit = floor(($detik % 3600) / 60);
    $sisa  = $detik % 60;
    return sprintf("%d:%02d:%02d", $jam, $menit, $sisa);
}

$is_excel = (isset($_GET['export']) and $_GET['export'] == 'excel');
if ($is_excel) {
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Rekap_Kehadiran_BLU_{$teks_bulan}_{$tahun_num}.xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
}

$sql_scope_blu = sqlFilterUnitPegawai($koneksi, 'p');
$q_pegawai = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan, j.kelas_jabatan 
                                     FROM pegawai p 
                                     LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan 
                                     WHERE 1=1 $sql_scope_blu 
                                     ORDER BY p.nama ASC");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekap Kehadiran BLU - SIAP PKTJ</title>
    <?php if (!$is_excel) { ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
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
        body { background-color: #f4f6f9; font-family: Arial, sans-serif; }

        /* Gaya Matrix Wrapper, Sticky Header & Freeze Column persis Rekap Absensi */
        .matrix-wrapper {
            overflow-x: auto;
            overflow-y: auto;
            max-height: 72vh;
            position: relative;
        }
        .tabel-blu {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            background: #fff;
            font-size: 12px;
        }
        .tabel-blu th, .tabel-blu td {
            border-right: 1px solid #333;
            border-bottom: 1px solid #333;
            padding: 6px 8px;
            text-align: center;
            vertical-align: middle;
            white-space: nowrap;
        }
        .tabel-blu th {
            background-color: #f8f9fa;
            font-weight: bold;
            text-transform: uppercase;
            position: sticky;
            top: 0;
            z-index: 3;
            border-top: 1px solid #333;
        }
        .tabel-blu td.text-kiri { text-align: left; }

        /* Kolom NO & NAMA PEGAWAI / NIP Terkunci (Freeze Column) saat geser ke samping */
        .sticky-col-no {
            position: sticky;
            left: 0;
            background: #fff;
            z-index: 2;
            min-width: 42px;
            width: 42px;
            border-left: 1px solid #333;
        }
        .sticky-col-nama {
            position: sticky;
            left: 42px;
            background: #fff;
            z-index: 2;
            min-width: 220px;
            border-right: 2px solid #333 !important;
        }
        .tabel-blu thead th.sticky-col-no,
        .tabel-blu thead th.sticky-col-nama {
            background-color: #f8f9fa;
            z-index: 5;
        }

        .bg-hijau-p2 { background-color: #b7e1cd !important; }
        .bg-kuning-persen { background-color: #ffff00 !important; font-weight: bold; }

        @media print {
            @page { size: landscape; margin: 10mm; }
            .no-print { display: none !important; }
            .col-md-10 { width: 100% !important; padding: 0 !important; }
            .matrix-wrapper { max-height: none !important; overflow: visible !important; }
            .sticky-col-no, .sticky-col-nama, .tabel-blu th { position: static !important; }
            body { background: #fff; }
            .tabel-blu th, .tabel-blu td { border: 1px solid #333 !important; }
        }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <?php if (!$is_excel) { include 'sidebar.php'; } ?>

        <div class="<?= $is_excel ? 'col-12' : 'col-md-10 p-4'; ?>" style="min-width: 0;">
            <?php if (!$is_excel) { ?>
            <div class="card border-0 shadow-sm mb-4 no-print">
                <div class="card-body d-flex flex-wrap justify-content-between align-items-end gap-3">
                    <div class="d-flex flex-wrap align-items-end gap-2">
                        <form method="GET" class="d-flex align-items-end gap-2">
                            <div>
                                <label class="form-label fw-semibold small mb-1">Pilih Bulan &amp; Tahun</label>
                                <input type="month" name="bulan" class="form-control form-control-sm" value="<?= htmlspecialchars($bulan_input); ?>">
                            </div>
                            <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">Tampilkan</button>
                        </form>
                        <div>
                            <label class="form-label fw-semibold small mb-1">Filter Status</label>
                            <select id="filterStatusBlu" class="form-select form-select-sm" style="width: 155px;" onchange="filterTabelBlu()">
                                <option value="ALL">Semua Status</option>
                                <option value="PNS">PNS</option>
                                <option value="CPNS">CPNS</option>
                                <option value="PPPK">PPPK</option>
                                <option value="BLU">BLU / Non-ASN</option>
                                <option value="TUBEL">Tugas Belajar</option>
                            </select>
                        </div>
                        <div>
                            <label class="form-label fw-semibold small mb-1">Cari Pegawai</label>
                            <input type="text" id="cariPegawaiBlu" class="form-control form-control-sm" style="width: 220px;" placeholder="Cari Nama / NIP..." oninput="filterTabelBlu()">
                        </div>
                    </div>
                    <div class="d-flex gap-2">
                        <a href="rekap_bulanan.php?bulan=<?= urlencode($bulan_input); ?>&export=excel" class="btn btn-success btn-sm fw-semibold">Export Excel</a>
                        <button onclick="window.print()" class="btn btn-dark btn-sm fw-semibold">Cetak Laporan</button>
                    </div>
                </div>
            </div>
            <?php } ?>

            <div class="card border-0 shadow-sm p-3 bg-white">
                <div class="text-center mb-3">
                    <h5 class="fw-bold mb-1" style="letter-spacing:0.5px;">REKAP KEHADIRAN PEGAWAI BADAN LAYANAN UMUM</h5>
                    <h6 class="fw-bold mb-2">POLITEKNIK KESELAMATAN TRANSPORTASI JALAN</h6>
                </div>
                <div class="d-flex justify-content-between align-items-end mb-2 flex-wrap gap-2">
                    <div style="font-size: 12px;">
                        <strong>Toleransi Keterlambatan (Master Presensi):</strong> <?= $toleransi_telat_m; ?> Menit |
                        <strong>Jam Kerja (<?= $kat_blu_std; ?>):</strong> <?= substr($jam_masuk_std, 0, 5); ?> - <?= substr($jam_pulang_std, 0, 5); ?> (Jumat: <?= substr($jam_pulang_jum, 0, 5); ?>)
                    </div>
                    <table style="font-size: 13px; font-weight: bold;">
                        <tr><td class="pe-2">BULAN:</td><td><?= $teks_bulan; ?></td></tr>
                        <tr><td class="pe-2">TAHUN:</td><td><?= $tahun_num; ?></td></tr>
                    </table>
                </div>

                <div class="matrix-wrapper">
                    <table class="tabel-blu">
                        <thead>
                            <tr>
                                <th class="sticky-col-no">NO</th>
                                <th class="sticky-col-nama">NAMA PEGAWAI / NIP</th>
                                <th>KELAS<br>JABATAN</th>
                                <th>TOTAL JAM<br>KERJA STANDAR</th>
                                <th>TERLAMBAT + PULANG CEPAT<br><small>(STLH TOL <?= $toleransi_telat_m; ?> MNT)</small></th>
                                <th>PENGURANG P2<br>(<?= number_format($trf_telat_blu, 2, ',', '.'); ?>%/JAM + <?= number_format($trf_tk_blu, 2, ',', '.'); ?>%/TK)</th>
                                <th>JUMLAH JAM<br>KEHADIRAN</th>
                                <th>PROSENTASE<br>WAKTU KEHADIRAN</th>
                                <th>HARI KERJA<br>STANDAR</th>
                                <th>WFO</th>
                                <th>WFH/WFA</th>
                                <th>DD</th>
                                <th>DL</th>
                                <th>C</th>
                                <th>S</th>
                                <th>TK</th>
                                <th>H</th>
                                <th>KETERANGAN</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php
                        // Ambil data absensi 1 bulan sekaligus (menghindari query N+1 per pegawai)
                        $absensi_by_peg = [];
                        $tgl_awal_blu   = $bulan_safe . '-01';
                        $tgl_akhir_blu  = $batas_tgl_hitung_blu;
                        $q_abs_all = mysqli_query($koneksi, "SELECT * FROM absensi WHERE tanggal BETWEEN '$tgl_awal_blu' AND '$tgl_akhir_blu' AND NOT (COALESCE(status_kerja, status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND status_verif IN ('Menunggu','Ditolak'))");
                        if ($q_abs_all) {
                            while ($ra_row = mysqli_fetch_assoc($q_abs_all)) {
                                $absensi_by_peg[$ra_row['id_pegawai']][] = $ra_row;
                            }
                        }

                        if ($q_pegawai and mysqli_num_rows($q_pegawai) > 0) {
                            $no = 1;
                            while ($p = mysqli_fetch_assoc($q_pegawai)) {
                                $idp = $p['id_pegawai'];
                                $is_tubel = (int)($p['is_tugas_belajar'] ?? 0) === 1;
                                $is_katim = (int)($p['is_ketua_tim'] ?? 0) === 1;
                                $kelas_jab = $is_tubel ? '7' : ($is_katim ? '12' : ($p['kelas_jabatan'] ?? '-'));

                                $wfo = 0; $wfh = 0; $dd = 0; $dl = 0; $cuti = 0; $sakit = 0;
                                $detik_telat_pc   = 0;
                                $detik_telat_saja = 0;
                                $detik_pc_saja    = 0;
                                $tgl_valid_blu    = [];

                                foreach (($absensi_by_peg[$idp] ?? []) as $a) {
                                        $st = getStatusKehadiranTerpadu($a);
                                        $tgl_a = $a['tanggal'];
                                        $hari_abs = date('N', strtotime($tgl_a));

                                        // Tentukan target jam kerja & toleransi_telat sesuai jadwal
                                        $is_lh_blu = false;
                                        if (isset($map_jadwal_shift_blu[$idp][$tgl_a])) {
                                            $sh_row    = $map_jadwal_shift_blu[$idp][$tgl_a];
                                            $jm_target = ($hari_abs == 5 && !empty($sh_row['jam_masuk_jumat'])) ? $sh_row['jam_masuk_jumat'] : $sh_row['jam_masuk_sen_kam'];
                                            $jp_target = ($hari_abs == 5 && !empty($sh_row['jam_pulang_jumat'])) ? $sh_row['jam_pulang_jumat'] : $sh_row['jam_pulang_sen_kam'];
                                            $tol_detik = ((int)($sh_row['toleransi_telat'] ?? $toleransi_telat_m)) * 60;
                                            $is_lh_blu = ((int)($sh_row['lintas_hari'] ?? 0) === 1 || strtotime($jp_target) < strtotime($jm_target));
                                        } elseif (in_array($st, ['WFH', 'WFA']) and $jk_wfa !== null) {
                                            $jm_target = ($hari_abs == 5 && !empty($jk_wfa['jam_masuk_jumat'])) ? $jk_wfa['jam_masuk_jumat'] : $jk_wfa['jam_masuk_sen_kam'];
                                            $jp_target = ($hari_abs == 5 && !empty($jk_wfa['jam_pulang_jumat'])) ? $jk_wfa['jam_pulang_jumat'] : $jk_wfa['jam_pulang_sen_kam'];
                                            $tol_detik = ((int)($jk_wfa['toleransi_telat'] ?? $toleransi_telat_m)) * 60;
                                        } else {
                                            $jm_target = ($hari_abs == 5) ? $jam_masuk_jum : $jam_masuk_std;
                                            $jp_target = ($hari_abs == 5) ? $jam_pulang_jum : $jam_pulang_std;
                                            $tol_detik = $detik_tol_masuk;
                                        }

                                        if ($st == 'WFO' or $st == 'Hadir') {
                                            $wfo++;
                                            $tgl_valid_blu[$tgl_a] = true;
                                        } elseif ($st == 'WFH' or $st == 'WFA') {
                                            if (!empty($a['jam_masuk'])) {
                                                $wfh++;
                                                $tgl_valid_blu[$tgl_a] = true;
                                            }
                                        } elseif ($st == 'Dinas Dalam') {
                                            $dd++;
                                            $tgl_valid_blu[$tgl_a] = true;
                                        } elseif ($st == 'Dinas Luar') {
                                            $dl++;
                                            $tgl_valid_blu[$tgl_a] = true;
                                        } elseif ($st == 'Cuti' or $st == 'Izin') {
                                            $cuti++;
                                            $tgl_valid_blu[$tgl_a] = true;
                                        } elseif ($st == 'Sakit') {
                                            $sakit++;
                                            $tgl_valid_blu[$tgl_a] = true;
                                        }

                                        if ($st == 'WFO' or $st == 'Hadir' or (in_array($st, ['WFH', 'WFA']) && !empty($a['jam_masuk']))) {
                                            // Cek keterlambatan setelah dikurangi toleransi_telat Master Absensi
                                            if (!empty($a['jam_masuk'])) {
                                                $batas_masuk = strtotime($jm_target) + $tol_detik;
                                                if (strtotime($a['jam_masuk']) > $batas_masuk) {
                                                    $d_t_row = strtotime($a['jam_masuk']) - $batas_masuk;
                                                    $detik_telat_saja += $d_t_row;
                                                    $detik_telat_pc   += $d_t_row;
                                                }
                                            }
                                            $jam_keluar_val = !empty($a['jam_keluar']) ? $a['jam_keluar'] : ($a['jam_pulang'] ?? '');
                                            if (!empty($jam_keluar_val) && !$is_lh_blu) {
                                                if (strtotime($jam_keluar_val) < strtotime($jp_target)) {
                                                    $d_pc_row = strtotime($jp_target) - strtotime($jam_keluar_val);
                                                    $detik_pc_saja  += $d_pc_row;
                                                    $detik_telat_pc += $d_pc_row;
                                                }
                                            }
                                        }
                                }

                                $res_hk_blu         = hitungHariWajibDanTkPegawai($tahun_num, $bulan_num, $batas_tgl_hitung_blu, $p['tipe_kerja'] ?? 'Reguler', (int)$idp, $map_hl_blu, $map_libur_shift_blu, $map_jadwal_shift_blu, $tgl_valid_blu);
                                $hk_peg_blu         = $res_hk_blu['hari_wajib'];
                                $dtk_std_peg_blu    = $hk_peg_blu * $detik_per_hari_std;
                                $h_total            = $wfo + $wfh + $dd + $dl;
                                $tk                 = $is_tubel ? 0 : $res_hk_blu['tk'];

                                $total_detik_kurang = $is_tubel ? 0 : ($detik_telat_pc + ($tk * $detik_per_hari_std));
                                $detik_kehadiran    = max(0, $dtk_std_peg_blu - $total_detik_kurang);

                                $persen_kehadiran = ($dtk_std_peg_blu > 0)
                                    ? ($detik_kehadiran / $dtk_std_peg_blu) * 100
                                    : 100;

                                // Rumus: 0,5% setiap genap 1 jam (60 menit) akumulasi terlambat/pulang cepat (setelah toleransi) + 4,5% setiap hari TK
                                $jam_telat_pc_bulat = ($detik_telat_pc >= 3600) ? (int)floor($detik_telat_pc / 3600) : 0;
                                $potongan_jam       = $is_tubel ? 0.0 : ($jam_telat_pc_bulat * $trf_telat_blu);
                                $potongan_tk        = $is_tubel ? 0.0 : ($tk * $trf_tk_blu);
                                $persen_p2          = $potongan_jam + $potongan_tk;

                                $cls_p2     = ($persen_p2 >= 5) ? 'bg-hijau-p2' : '';
                                $cls_persen = ($persen_kehadiran < 85) ? 'bg-kuning-persen' : '';

                                $ket_list = [];
                                if ($is_tubel) $ket_list[] = "Tugas Belajar (100% Kelas 7)";
                                if ($dl > 0) $ket_list[] = "DL: {$dl}h";
                                if ($dd > 0) $ket_list[] = "DD: {$dd}h";
                                if ($cuti > 0) $ket_list[] = "Cuti: {$cuti}h";
                                if ($sakit > 0) $ket_list[] = "Sakit: {$sakit}h";
                                if ($tk > 0) $ket_list[] = "TK: {$tk}h (-" . number_format($potongan_tk, 1, ',', '.') . "%)";
                                if ($jam_telat_pc_bulat > 0) $ket_list[] = "Telat/PC: {$jam_telat_pc_bulat}j (-" . number_format($potongan_jam, 1, ',', '.') . "%)";
                                $ket_str = !empty($ket_list) ? implode(', ', $ket_list) : '-';

                                $mnt_telat_blu = (int)floor($detik_telat_saja / 60);
                                $mnt_pc_blu    = (int)floor($detik_pc_saja / 60);
                                $st_kep_blu    = strtoupper(trim($p['status_kepegawaian'] ?? 'PNS'));
                                $tubel_flag    = $is_tubel ? '1' : '0';
                                echo "<tr class='baris-blu' data-status-peg='" . htmlspecialchars($st_kep_blu, ENT_QUOTES, 'UTF-8') . "' data-tubel='{$tubel_flag}'>
                                    <td class='sticky-col-no'>{$no}</td>
                                    <td class='sticky-col-nama text-kiri'><strong>" . htmlspecialchars($p['nama']) . "</strong><br><small>" . htmlspecialchars($p['nip']) . "</small></td>
                                    <td><strong>{$kelas_jab}</strong></td>
                                    <td>" . formatDurasiDetik($dtk_std_peg_blu) . "</td>
                                    <td>" . formatDurasiDetik($detik_telat_pc) . " ({$jam_telat_pc_bulat} jam)<br><small>Telat: {$mnt_telat_blu}m | PC: {$mnt_pc_blu}m</small></td>
                                    <td class='{$cls_p2}'>" . number_format($persen_p2, 2, ',', '.') . "%</td>
                                    <td>" . formatDurasiDetik($detik_kehadiran) . "</td>
                                    <td class='{$cls_persen}'>" . number_format($persen_kehadiran, 2, ',', '.') . "%</td>
                                    <td>{$hk_peg_blu}</td>
                                    <td>{$wfo}</td>
                                    <td>{$wfh}</td>
                                    <td>{$dd}</td>
                                    <td>{$dl}</td>
                                    <td>{$cuti}</td>
                                    <td>{$sakit}</td>
                                    <td>{$tk}</td>
                                    <td><strong>{$h_total}</strong></td>
                                    <td class='text-kiri'>{$ket_str}</td>
                                </tr>";
                                $no++;
                            }
                        } else {
                            echo "<tr><td colspan='18'>Data pegawai belum tersedia.</td></tr>";
                        }
                        ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function filterTabelBlu() {
    const q = (document.getElementById('cariPegawaiBlu')?.value || '').toLowerCase();
    const statusFilter = document.getElementById('filterStatusBlu')?.value || 'ALL';
    document.querySelectorAll('.baris-blu').forEach(tr => {
        const namaNip = (tr.querySelector('.sticky-col-nama')?.textContent || tr.textContent).toLowerCase();
        const cocokTeks = namaNip.includes(q);
        const stRow = (tr.getAttribute('data-status-peg') || 'PNS').toUpperCase();
        const isTubel = tr.getAttribute('data-tubel') === '1';

        let cocokStatus = true;
        if (statusFilter === 'TUBEL') {
            cocokStatus = isTubel;
        } else if (statusFilter === 'BLU') {
            cocokStatus = (stRow === 'BLU' || stRow === 'NON-ASN' || stRow === 'KONTRAK');
        } else if (statusFilter !== 'ALL') {
            cocokStatus = (stRow === statusFilter);
        }
        tr.style.display = (cocokTeks && cocokStatus) ? '' : 'none';
    });
}
</script>
</body>
</html>