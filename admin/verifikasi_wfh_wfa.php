<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'verifikasi_wfh_wfa');
$is_super_admin = isSuperAdmin($koneksi);
date_default_timezone_set('Asia/Jakarta');

$warna_bg = '#f4f6f9';
$q_set_bg = @mysqli_query($koneksi, "SELECT warna_latar FROM pengaturan WHERE id=1");
if ($q_set_bg && $r_bg = mysqli_fetch_assoc($q_set_bg)) {
    if (!empty($r_bg['warna_latar'])) $warna_bg = $r_bg['warna_latar'];
}

// Aksi Admin: Berikan Izin Edit / Perbaikan Laporan WFH/WFA yang Sudah Terkirim
if (isset($_POST['izinkan_edit_laporan'])) {
    wajibSuperAdminAksi($koneksi, "verifikasi_wfh_wfa.php");
    $id_abs_e   = (int)($_POST['id_absensi'] ?? 0);
    $ret_bulan  = $_POST['ret_bulan'] ?? date('Y-m');
    $ret_filter = $_POST['ret_filter'] ?? 'Menunggu';
    $ret_jenis  = $_POST['ret_jenis'] ?? 'Semua';
    if ($id_abs_e > 0) {
        $q_e = mysqli_query($koneksi, "SELECT id_pegawai, tanggal, status_kerja FROM absensi WHERE id_absensi='$id_abs_e' AND status_kerja IN ('WFH', 'WFA') LIMIT 1");
        if ($q_e && $re = mysqli_fetch_assoc($q_e)) {
            mysqli_query($koneksi, "UPDATE absensi SET status_laporan_wfa='Revisi' WHERE id_absensi='$id_abs_e'");
            include_once '../config/notifikasi_pegawai.php';
            siapkanTabelNotifikasiPegawai($koneksi);
            tambahNotifJikaBelumAda(
                $koneksi,
                (int)$re['id_pegawai'],
                "revisi_lap_{$id_abs_e}_" . date('YmdHis'),
                "Izin Perbaikan Laporan " . $re['status_kerja'],
                "Admin telah membuka kunci laporan harian " . $re['status_kerja'] . " tanggal " . date('d/m/Y', strtotime($re['tanggal'])) . ". Silakan perbarui tautan Google Drive Anda lalu kirim ulang.",
                'warning',
                'riwayat_absensi.php'
            );
        }
    }
    header("Location: verifikasi_wfh_wfa.php?bulan=" . urlencode($ret_bulan) . "&status_verif=" . urlencode($ret_filter) . "&jenis=" . urlencode($ret_jenis) . "&msg=ok_buka_edit");
    exit;
}

// Proses Verifikasi WFH / WFA (Khusus Super Admin)
if (isset($_POST['proses_verifikasi_wfh_wfa'])) {
    wajibSuperAdminAksi($koneksi, "verifikasi_wfh_wfa.php");
    $id_absensi_v = (int) ($_POST['id_absensi'] ?? 0);
    $id_peg_v     = (int) ($_POST['id_pegawai'] ?? 0);
    $tgl_v        = mysqli_real_escape_string($koneksi, $_POST['tanggal'] ?? '');
    $aksi_v       = $_POST['aksi_verif'] ?? '';
    $catatan_v    = mysqli_real_escape_string($koneksi, trim($_POST['catatan_verif'] ?? ''));
    $ret_bulan    = $_POST['ret_bulan'] ?? date('Y-m');
    $ret_filter   = $_POST['ret_filter'] ?? 'Menunggu';
    $ret_jenis    = $_POST['ret_jenis'] ?? 'Semua';

    if ($id_peg_v > 0 && $tgl_v !== '') {
        $where_target = ($id_absensi_v > 0) ? "id_absensi='$id_absensi_v'" : "id_pegawai='$id_peg_v' AND tanggal='$tgl_v'";
        $q_info_w = mysqli_query($koneksi, "SELECT id_absensi, status_kerja, file_dukung FROM absensi WHERE $where_target AND status_kerja IN ('WFH', 'WFA') LIMIT 1");
        $info_w   = ($q_info_w && mysqli_num_rows($q_info_w) > 0) ? mysqli_fetch_assoc($q_info_w) : [];
        $id_ab_w  = (int)($info_w['id_absensi'] ?? $id_absensi_v);
        $jns_w    = trim($info_w['status_kerja'] ?? '') ?: 'WFH/WFA';
        $file_w_db = trim($info_w['file_dukung'] ?? '');
        $tgl_fmt  = date('d/m/Y', strtotime($tgl_v));
        $cat_raw  = trim($_POST['catatan_verif'] ?? '');
        $cat_txt  = ($cat_raw !== '') ? " Catatan Admin: {$cat_raw}." : "";
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        if ($aksi_v === 'setujui') {
            if ($file_w_db === '') {
                $_SESSION['flash_error'] = "Pengajuan <b>{$jns_w}</b> tanggal <b>{$tgl_fmt}</b> tidak dapat disetujui karena pegawai belum melampirkan berkas data dukung. Silakan klik <b>Tolak</b> agar pegawai mengajukan ulang disertai berkas.";
                header("Location: verifikasi_wfh_wfa.php?bulan=" . urlencode($ret_bulan) . "&status_verif=" . urlencode($ret_filter) . "&jenis=" . urlencode($ret_jenis));
                exit;
            }
            $sql_up = "UPDATE absensi SET status_verif='Disetujui'";
            if ($catatan_v !== '') {
                $sql_up .= ", catatan_verif='$catatan_v'";
            }
            $sql_up .= " WHERE $where_target AND status_kerja IN ('WFH', 'WFA')";
            mysqli_query($koneksi, $sql_up);
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_peg_v,
                "verif_{$id_ab_w}_Disetujui",
                "Pengajuan {$jns_w} Disetujui ✓",
                "Pengajuan {$jns_w} tanggal {$tgl_fmt} telah disetujui Admin. Pada hari H silakan Absen Masuk & Pulang di Beranda lalu isi Laporan Harian Drive.{$cat_txt}",
                'success',
                'pengajuan.php'
            );
            header("Location: verifikasi_wfh_wfa.php?bulan=" . urlencode($ret_bulan) . "&status_verif=" . urlencode($ret_filter) . "&jenis=" . urlencode($ret_jenis) . "&msg=ok_setuju");
            exit;
        } elseif ($aksi_v === 'tolak') {
            mysqli_query($koneksi, "DELETE FROM absensi WHERE $where_target AND status_kerja IN ('WFH', 'WFA')");
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_peg_v,
                "verif_tolak_wfa_{$id_peg_v}_{$tgl_v}_" . date('His'),
                "Pengajuan {$jns_w} Ditolak",
                "Pengajuan {$jns_w} tanggal {$tgl_fmt} ditolak oleh Admin.{$cat_txt}",
                'danger',
                'pengajuan.php'
            );
            header("Location: verifikasi_wfh_wfa.php?bulan=" . urlencode($ret_bulan) . "&status_verif=" . urlencode($ret_filter) . "&jenis=" . urlencode($ret_jenis) . "&msg=ok_tolak");
            exit;
        }
    }
}

$bulan        = $_GET['bulan'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $bulan)) $bulan = date('Y-m');
$bulan_safe   = mysqli_real_escape_string($koneksi, $bulan);
$mode_rekap   = (($_GET['mode_rekap'] ?? 'bulan') === 'hari') ? 'hari' : 'bulan';
$tgl_rekap    = $_GET['tanggal'] ?? date('Y-m-d');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_rekap)) $tgl_rekap = date('Y-m-d');
$tgl_rekap_safe = mysqli_real_escape_string($koneksi, $tgl_rekap);
$where_periode_rekap = ($mode_rekap === 'hari') ? "a.tanggal = '$tgl_rekap_safe'" : "a.tanggal LIKE '$bulan_safe%'";
$label_periode_rekap = ($mode_rekap === 'hari') ? ("Tanggal " . date('d/m/Y', strtotime($tgl_rekap))) : ("Bulan " . $bulan);
$filter_st    = $_GET['status_verif'] ?? 'Menunggu';
$filter_jenis = $_GET['jenis'] ?? 'Semua';
if (!in_array($filter_jenis, ['Semua', 'WFH', 'WFA'], true)) $filter_jenis = 'Semua';

$sql_scope_wfa = sqlFilterUnitPegawai($koneksi, 'p');

// Cek antrean WFH/WFA yang masih menunggu di seluruh bulan (agar pengajuan lintas bulan seperti Jan 2027 langsung terlihat)
$pending_wfa_bulan_lain = [];
$q_pend_all_wfa = mysqli_query($koneksi, "SELECT LEFT(a.tanggal, 7) AS bln, COUNT(*) AS jml
    FROM absensi a
    INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
    WHERE a.status_kerja IN ('WFH', 'WFA')
      AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%')
      AND (a.status_verif IS NULL OR a.status_verif = '' OR a.status_verif = 'Menunggu')
      $sql_scope_wfa
    GROUP BY LEFT(a.tanggal, 7)
    ORDER BY bln DESC");
if ($q_pend_all_wfa) {
    while ($rpw = mysqli_fetch_assoc($q_pend_all_wfa)) {
        if (!empty($rpw['bln'])) {
            $pending_wfa_bulan_lain[$rpw['bln']] = (int)$rpw['jml'];
        }
    }
}

// Jika bulan tidak dipilih manual dan bulan aktif kosong antrean, otomatis arahkan ke bulan yang ada antrean menunggu
if (!isset($_GET['bulan']) && empty($pending_wfa_bulan_lain[$bulan]) && !empty($pending_wfa_bulan_lain)) {
    $bulan_pertama_pend = array_key_first($pending_wfa_bulan_lain);
    if (preg_match('/^\d{4}-\d{2}$/', $bulan_pertama_pend)) {
        $bulan = $bulan_pertama_pend;
        $bulan_safe = mysqli_real_escape_string($koneksi, $bulan);
        $where_periode_rekap = ($mode_rekap === 'hari') ? "a.tanggal = '$tgl_rekap_safe'" : "a.tanggal LIKE '$bulan_safe%'";
        $label_periode_rekap = ($mode_rekap === 'hari') ? ("Tanggal " . date('d/m/Y', strtotime($tgl_rekap))) : ("Bulan " . $bulan);
    }
}

// Ringkasan WFH / WFA bulan terpilih & Rekap Per Pegawai
$cnt_menunggu = 0; $cnt_disetujui = 0; $cnt_laporan_wfa = 0; $cnt_laporan_final = 0; $cnt_laporan_draft = 0; $cnt_belum_laporan = 0;
$rekap_pegawai_wfa = [];
$q_stat = mysqli_query($koneksi, "SELECT a.id_pegawai, a.tanggal, a.status_kerja, a.status_verif, a.link_laporan_wfa, a.status_laporan_wfa,
                                         a.lat_absen, a.lng_absen, a.jam_masuk,
                                         p.nama, p.nip, j.nama_jabatan
    FROM absensi a
    INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    WHERE $where_periode_rekap
      AND a.status_kerja IN ('WFH', 'WFA')
      AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%') $sql_scope_wfa
    ORDER BY p.nama ASC, a.tanggal ASC");
if ($q_stat) {
    while ($rs = mysqli_fetch_assoc($q_stat)) {
        $sv  = !empty($rs['status_verif']) ? $rs['status_verif'] : 'Menunggu';
        $sk  = strtoupper(trim($rs['status_kerja'] ?? ''));
        $lnk = trim($rs['link_laporan_wfa'] ?? '');
        $slp = trim($rs['status_laporan_wfa'] ?? 'Draft');
        $idp = (int)$rs['id_pegawai'];

        if ($sv === 'Disetujui') $cnt_disetujui++;
        else $cnt_menunggu++;

        if ($lnk !== '') {
            $cnt_laporan_wfa++;
            if ($slp === 'Terkirim') $cnt_laporan_final++;
            else $cnt_laporan_draft++;
        } elseif ($sv === 'Disetujui') {
            $cnt_belum_laporan++;
        }

        if (!isset($rekap_pegawai_wfa[$idp])) {
            $rekap_pegawai_wfa[$idp] = [
                'nama'        => $rs['nama'],
                'nip'         => $rs['nip'],
                'jabatan'     => $rs['nama_jabatan'] ?? '-',
                'tgl_wfh'     => [],
                'tgl_wfa'     => [],
                'total_hari'  => 0,
                'disetujui'   => 0,
                'menunggu'    => 0,
                'lapor_final' => 0,
                'lapor_draft' => 0,
                'belum_lapor' => 0,
                'links'       => [],
                'lokasi'      => [],
            ];
        }
        $tgl_short = date('d/m', strtotime($rs['tanggal']));
        $lat_r = (float)($rs['lat_absen'] ?? 0);
        $lng_r = (float)($rs['lng_absen'] ?? 0);
        if ($lat_r != 0 && $lng_r != 0) {
            $rekap_pegawai_wfa[$idp]['lokasi'][] = [
                'tgl'   => $tgl_short,
                'jenis' => $sk,
                'lat'   => number_format($lat_r, 6, '.', ''),
                'lng'   => number_format($lng_r, 6, '.', ''),
                'jam'   => !empty($rs['jam_masuk']) ? substr($rs['jam_masuk'], 0, 5) : '-',
            ];
        }
        if ($sk === 'WFH') $rekap_pegawai_wfa[$idp]['tgl_wfh'][] = $tgl_short;
        else $rekap_pegawai_wfa[$idp]['tgl_wfa'][] = $tgl_short;
        $rekap_pegawai_wfa[$idp]['total_hari']++;
        if ($sv === 'Disetujui') $rekap_pegawai_wfa[$idp]['disetujui']++;
        else $rekap_pegawai_wfa[$idp]['menunggu']++;

        if ($lnk !== '') {
            if ($slp === 'Terkirim') $rekap_pegawai_wfa[$idp]['lapor_final']++;
            else $rekap_pegawai_wfa[$idp]['lapor_draft']++;
            $rekap_pegawai_wfa[$idp]['links'][] = [
                'tgl'    => $tgl_short,
                'jenis'  => $sk,
                'url'    => $lnk,
                'status' => $slp,
            ];
        } elseif ($sv === 'Disetujui') {
            $rekap_pegawai_wfa[$idp]['belum_lapor']++;
        }
    }
}
$jml_pegawai_wfh = count(array_filter($rekap_pegawai_wfa, fn($x) => !empty($x['tgl_wfh'])));
$jml_pegawai_wfa = count(array_filter($rekap_pegawai_wfa, fn($x) => !empty($x['tgl_wfa'])));
if (isset($_GET['tab'])) {
    $view_tab = ($_GET['tab'] === 'rekap') ? 'rekap' : 'harian';
} else {
    $view_tab = ($cnt_menunggu > 0) ? 'harian' : 'rekap';
}

$where_verif = "WHERE a.tanggal LIKE '$bulan_safe%' AND a.status_kerja IN ('WFH', 'WFA') AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%') $sql_scope_wfa";
if ($filter_jenis !== 'Semua') {
    $jns_safe = mysqli_real_escape_string($koneksi, $filter_jenis);
    $where_verif .= " AND a.status_kerja = '$jns_safe'";
}
if ($filter_st === 'Menunggu') {
    $where_verif .= " AND (a.status_verif IS NULL OR a.status_verif = '' OR a.status_verif = 'Menunggu')";
} elseif ($filter_st === 'Disetujui') {
    $where_verif .= " AND a.status_verif = 'Disetujui'";
} elseif ($filter_st === 'AdaLaporan') {
    $where_verif .= " AND a.link_laporan_wfa IS NOT NULL AND TRIM(a.link_laporan_wfa) != ''";
} elseif ($filter_st === 'BelumLaporan') {
    $where_verif .= " AND a.status_kerja IN ('WFH', 'WFA') AND (a.link_laporan_wfa IS NULL OR TRIM(a.link_laporan_wfa) = '')";
}

$q_pengajuan = mysqli_query($koneksi, "SELECT a.*, p.nama, p.nip, j.nama_jabatan
    FROM absensi a
    INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    $where_verif
    ORDER BY a.tanggal DESC, p.nama ASC");

$list_rows = [];
if ($q_pengajuan) {
    while ($r = mysqli_fetch_assoc($q_pengajuan)) $list_rows[] = $r;
}

$export_mode = $_GET['export'] ?? '';
$is_excel = in_array($export_mode, ['excel', 'excel_rekap'], true);
if ($is_excel) {
    $fname_exp = ($export_mode === 'excel_rekap')
        ? ("Rekap_Pegawai_WFH_WFA_" . ($mode_rekap === 'hari' ? $tgl_rekap : $bulan) . ".xls")
        : "Verifikasi_WFH_WFA_{$bulan}.xls";
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename={$fname_exp}");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
}

$flash_error = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rekap &amp; Verifikasi WFH / WFA - SIAP PKTJ</title>
    <?php if (!$is_excel) { ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        .preview-frame { width: 100%; height: 400px; border: 1px solid #dee2e6; border-radius: 6px; background: #f8fafc; }
    </style>
    <?php } else { ?>
    <style>
        body { background-color: #ffffff; font-family: Arial, sans-serif; font-size: 10pt; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #64748b; padding: 5px 7px; vertical-align: middle; }
        th { background-color: #e2e8f0; font-weight: bold; }
        .text-nip { mso-number-format: "\@"; }
    </style>
    <?php } ?>
</head>
<body class="<?= $is_excel ? '' : 'bg-light'; ?>"<?= $is_excel ? '' : ' style="background-color: ' . htmlspecialchars($warna_bg) . ' !important;"'; ?>>
<?php if ($is_excel && $export_mode === 'excel_rekap') { ?>
    <h3>REKAP PEGAWAI WFH / WFA &amp; STATUS LAPORAN HARIAN - SIAP PKTJ</h3>
    <p>Periode: <strong><?= htmlspecialchars($label_periode_rekap); ?></strong> | Total Pegawai: <strong><?= count($rekap_pegawai_wfa); ?></strong> (WFH: <?= $jml_pegawai_wfh; ?> org, WFA: <?= $jml_pegawai_wfa; ?> org) | Diekspor: <?= date('d/m/Y H:i'); ?> WIB</p>
    <table>
        <thead>
            <tr>
                <th>No</th>
                <th>Nama Pegawai</th>
                <th>NIP</th>
                <th>Jabatan</th>
                <th>Hari WFH (Tanggal)</th>
                <th>Hari WFA (Tanggal)</th>
                <th>Total Hari</th>
                <th>Sudah Lapor (Final)</th>
                <th>Draft</th>
                <th>Belum Lapor</th>
                <th>Lokasi GPS (Peta)</th>
                <th>Tautan Laporan Google Drive</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($rekap_pegawai_wfa)) { $no = 1; foreach ($rekap_pegawai_wfa as $rp) {
                $url_list = array_map(fn($lk) => $lk['tgl'] . ' (' . $lk['jenis'] . '/' . $lk['status'] . '): ' . $lk['url'], $rp['links']);
                $lok_list = array_map(fn($lo) => $lo['tgl'] . ' (' . $lo['jenis'] . '): ' . $lo['lat'] . ',' . $lo['lng'], $rp['lokasi']);
            ?>
                <tr>
                    <td><?= $no++; ?></td>
                    <td><?= htmlspecialchars($rp['nama']); ?></td>
                    <td class="text-nip"><?= htmlspecialchars($rp['nip']); ?></td>
                    <td><?= htmlspecialchars($rp['jabatan']); ?></td>
                    <td><?= count($rp['tgl_wfh']); ?> hr <?= !empty($rp['tgl_wfh']) ? '(' . implode(', ', $rp['tgl_wfh']) . ')' : ''; ?></td>
                    <td><?= count($rp['tgl_wfa']); ?> hr <?= !empty($rp['tgl_wfa']) ? '(' . implode(', ', $rp['tgl_wfa']) . ')' : ''; ?></td>
                    <td><?= $rp['total_hari']; ?></td>
                    <td><?= $rp['lapor_final']; ?></td>
                    <td><?= $rp['lapor_draft']; ?></td>
                    <td><?= $rp['belum_lapor']; ?></td>
                    <td><?= !empty($lok_list) ? htmlspecialchars(implode(' | ', $lok_list)) : '-'; ?></td>
                    <td><?= !empty($url_list) ? htmlspecialchars(implode(' | ', $url_list)) : '-'; ?></td>
                </tr>
            <?php } } else { ?>
                <tr><td colspan="12" align="center">Belum ada pegawai WFH/WFA pada periode ini.</td></tr>
            <?php } ?>
        </tbody>
    </table>
<?php } elseif ($is_excel) { ?>
    <h3>REKAP VERIFIKASI &amp; LAPORAN HARIAN WFH / WFA - SIAP PKTJ</h3>
    <p>Periode: <strong><?= htmlspecialchars($bulan); ?></strong> | Jenis: <strong><?= htmlspecialchars($filter_jenis); ?></strong> | Diekspor: <?= date('d/m/Y H:i'); ?> WIB</p>
    <table>
        <thead>
            <tr>
                <th>No</th>
                <th>Tanggal</th>
                <th>Nama Pegawai</th>
                <th>NIP</th>
                <th>Jenis</th>
                <th>Jam Masuk / Pulang</th>
                <th>Koordinat GPS</th>
                <th>Keterangan</th>
                <th>Link Laporan Harian WFH/WFA (Google Drive)</th>
                <th>Status Laporan</th>
                <th>Status Verifikasi</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($list_rows)) { $no = 1; foreach ($list_rows as $row) {
                $lat_v = (float)($row['lat_absen'] ?? 0);
                $lng_v = (float)($row['lng_absen'] ?? 0);
                $koor  = ($lat_v != 0 && $lng_v != 0) ? (number_format($lat_v, 6, '.', '') . ', ' . number_format($lng_v, 6, '.', '')) : '-';
            ?>
                <tr>
                    <td><?= $no++; ?></td>
                    <td><?= date('d/m/Y', strtotime($row['tanggal'])); ?></td>
                    <td><?= htmlspecialchars($row['nama']); ?></td>
                    <td class="text-nip"><?= htmlspecialchars($row['nip']); ?></td>
                    <td><?= htmlspecialchars($row['status_kerja']); ?></td>
                    <td><?= htmlspecialchars(($row['jam_masuk'] ?: '-') . ' / ' . ($row['jam_pulang'] ?: '-')); ?></td>
                    <td><?= htmlspecialchars($koor); ?></td>
                    <td><?= htmlspecialchars($row['keterangan'] ?? '-'); ?></td>
                    <td><?= htmlspecialchars($row['link_laporan_wfa'] ?: '-'); ?></td>
                    <td><?= !empty($row['link_laporan_wfa']) ? htmlspecialchars($row['status_laporan_wfa'] ?? 'Draft') : 'Belum Upload'; ?></td>
                    <td><?= htmlspecialchars($row['status_verif'] ?: 'Menunggu'); ?></td>
                </tr>
            <?php } } else { ?>
                <tr><td colspan="11" align="center">Tidak ada data WFH/WFA pada periode ini.</td></tr>
            <?php } ?>
        </tbody>
    </table>
<?php } else { ?>
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                <div>
                    <h4 class="fw-bold mb-0"><i class="bi bi-laptop text-primary me-2"></i>Rekap &amp; Verifikasi WFH / WFA</h4>
                    <small class="text-muted">Pemeriksaan pengajuan WFH/WFA, lokasi absen GPS, dan tautan laporan harian Google Drive pegawai WFA</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <?php if (!$is_super_admin) { ?>
                        <span class="badge bg-info text-dark align-self-center px-3 py-2">Mode Pantau (Pimpinan — Hanya Baca)</span>
                    <?php } ?>
                    <a href="verifikasi_wfh_wfa.php?bulan=<?= urlencode($bulan); ?>&jenis=<?= urlencode($filter_jenis); ?>&status_verif=<?= urlencode($filter_st); ?>&export=excel" class="btn btn-success btn-sm fw-bold">
                        <i class="bi bi-file-earmark-excel me-1"></i>Excel Harian
                    </a>
                    <a href="verifikasi_wfh_wfa.php?bulan=<?= urlencode($bulan); ?>&mode_rekap=<?= urlencode($mode_rekap); ?>&tanggal=<?= urlencode($tgl_rekap); ?>&export=excel_rekap" class="btn btn-outline-success btn-sm fw-bold">
                        <i class="bi bi-people me-1"></i>Excel Rekap (<?= $mode_rekap === 'hari' ? 'Per Hari' : 'Per Bulan'; ?>)
                    </a>
                    <a href="verifikasi_absensi.php?bulan=<?= urlencode($bulan); ?>" class="btn btn-outline-secondary btn-sm fw-semibold">Verifikasi Cuti &amp; Dinas</a>
                </div>
            </div>

            <?php if ($flash_error !== '') { ?>
                <div class="alert alert-danger alert-dismissible fade show py-2"><?= $flash_error; ?><button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
            <?php } ?>
            <?php if (isset($_GET['msg']) && $_GET['msg'] === 'ok_setuju') { ?>
                <div class="alert alert-success alert-dismissible fade show py-2">✓ Pengajuan WFH/WFA berhasil <b>Disetujui</b>. Pegawai dapat melakukan absensi dan mengisi link laporan Google Drive.<button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
            <?php } elseif (isset($_GET['msg']) && $_GET['msg'] === 'ok_tolak') { ?>
                <div class="alert alert-warning alert-dismissible fade show py-2">⚠ Pengajuan WFH/WFA <b>Ditolak</b>.<button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
            <?php } elseif (isset($_GET['msg']) && $_GET['msg'] === 'ok_buka_edit') { ?>
                <div class="alert alert-info alert-dismissible fade show py-2">🔓 Izin perbaikan laporan harian berhasil dibuka. Pegawai dapat mengedit dan mengirim ulang link Google Drive-nya.<button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
            <?php } ?>

            <?php
            $pend_lain_tampil = array_filter($pending_wfa_bulan_lain, fn($jml, $bln) => $bln !== $bulan && $jml > 0, ARRAY_FILTER_USE_BOTH);
            if (!empty($pend_lain_tampil)) { ?>
                <div class="alert alert-warning py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="small">
                        <i class="bi bi-bell-fill text-warning-emphasis me-1"></i>
                        <strong>Ada pengajuan WFH/WFA menunggu verifikasi di bulan lain:</strong>
                        <?php foreach ($pend_lain_tampil as $bln_p => $jml_p) { ?>
                            <a href="verifikasi_wfh_wfa.php?bulan=<?= urlencode($bln_p); ?>&tab=harian&status_verif=Menunggu" class="btn btn-warning btn-sm py-0 px-2 fw-bold ms-1">
                                <?= htmlspecialchars($bln_p); ?> (<?= $jml_p; ?>) &rarr;
                            </a>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>

            <!-- KPI Ringkas -->
            <div class="row g-3 mb-3">
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm border-start border-4 border-info h-100">
                        <div class="card-body py-3">
                            <div class="small text-muted fw-bold">PEGAWAI WFH / WFA</div>
                            <h3 class="fw-bold text-info mb-0 mt-1"><?= count($rekap_pegawai_wfa); ?> <span class="fs-6 fw-normal text-muted">orang</span></h3>
                            <div class="text-muted" style="font-size:11.5px;">WFH: <b><?= $jml_pegawai_wfh; ?></b> &bull; WFA: <b><?= $jml_pegawai_wfa; ?></b></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm border-start border-4 border-warning h-100">
                        <div class="card-body py-3">
                            <div class="small text-muted fw-bold">MENUNGGU VERIFIKASI</div>
                            <h3 class="fw-bold text-warning mb-0 mt-1"><?= $cnt_menunggu; ?> <span class="fs-6 fw-normal text-muted">baris</span></h3>
                            <div class="text-muted" style="font-size:11.5px;">Disetujui: <b><?= $cnt_disetujui; ?></b> baris</div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm border-start border-4 border-success h-100">
                        <div class="card-body py-3">
                            <div class="small text-muted fw-bold">SUDAH LAPORAN DRIVE</div>
                            <h3 class="fw-bold text-success mb-0 mt-1"><?= $cnt_laporan_wfa; ?> <span class="fs-6 fw-normal text-muted">tautan</span></h3>
                            <div class="text-muted" style="font-size:11.5px;">Final: <b><?= $cnt_laporan_final; ?></b> &bull; Draft: <b><?= $cnt_laporan_draft; ?></b></div>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card border-0 shadow-sm border-start border-4 border-danger h-100">
                        <div class="card-body py-3">
                            <div class="small text-muted fw-bold">BELUM LAPORAN DRIVE</div>
                            <h3 class="fw-bold text-danger mb-0 mt-1"><?= $cnt_belum_laporan; ?> <span class="fs-6 fw-normal text-muted">hari</span></h3>
                            <div class="text-muted" style="font-size:11.5px;">Dari jadwal yang disetujui</div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tab Navigasi: Daftar Harian vs Rekap Per Pegawai -->
            <ul class="nav nav-pills mb-3 gap-2">
                <li class="nav-item">
                    <a class="nav-link fw-semibold <?= ($view_tab === 'rekap') ? 'active' : 'bg-white border text-dark'; ?>" href="verifikasi_wfh_wfa.php?bulan=<?= urlencode($bulan); ?>&tab=rekap">
                        <i class="bi bi-people-fill me-1"></i>Rekap Pegawai WFH/WFA &amp; Status Laporan (<?= count($rekap_pegawai_wfa); ?>)
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link fw-semibold <?= ($view_tab === 'harian') ? 'active' : 'bg-white border text-dark'; ?>" href="verifikasi_wfh_wfa.php?bulan=<?= urlencode($bulan); ?>&jenis=<?= urlencode($filter_jenis); ?>&status_verif=<?= urlencode($filter_st); ?>&tab=harian">
                        <i class="bi bi-list-check me-1"></i>Daftar Verifikasi Harian (<?= count($list_rows); ?>)
                    </a>
                </li>
            </ul>

            <?php if ($view_tab === 'rekap') { ?>
            <!-- TAB REKAP PER PEGAWAI -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="fw-bold"><i class="bi bi-person-lines-fill text-primary me-2"></i>Rekap Pegawai WFH / WFA &amp; Status Laporan (<?= htmlspecialchars($label_periode_rekap); ?>)</span>
                        <small class="text-muted d-block">Pantau daftar pegawai WFH/WFA, lokasi peta GPS, serta status laporan Drive secara <b>Per Bulan</b> maupun <b>Per Hari</b>.</small>
                    </div>
                    <form method="GET" class="d-flex flex-wrap gap-2 align-items-center">
                        <input type="hidden" name="tab" value="rekap">
                        <div class="btn-group btn-group-sm" role="group">
                            <a href="verifikasi_wfh_wfa.php?tab=rekap&mode_rekap=bulan&bulan=<?= urlencode($bulan); ?>" class="btn <?= ($mode_rekap === 'bulan') ? 'btn-primary fw-semibold' : 'btn-outline-primary'; ?>">Per Bulan</a>
                            <a href="verifikasi_wfh_wfa.php?tab=rekap&mode_rekap=hari&tanggal=<?= urlencode($tgl_rekap); ?>&bulan=<?= urlencode($bulan); ?>" class="btn <?= ($mode_rekap === 'hari') ? 'btn-primary fw-semibold' : 'btn-outline-primary'; ?>">Per Hari</a>
                        </div>
                        <input type="hidden" name="mode_rekap" value="<?= htmlspecialchars($mode_rekap); ?>">
                        <?php if ($mode_rekap === 'hari') { ?>
                            <input type="date" name="tanggal" class="form-control form-control-sm" style="width:auto;" value="<?= htmlspecialchars($tgl_rekap); ?>" onchange="this.form.submit()">
                            <input type="hidden" name="bulan" value="<?= htmlspecialchars($bulan); ?>">
                        <?php } else { ?>
                            <input type="month" name="bulan" class="form-control form-control-sm" style="width:auto;" value="<?= htmlspecialchars($bulan); ?>" onchange="this.form.submit()">
                        <?php } ?>
                        <input type="text" id="cariRekapWfa" class="form-control form-control-sm" style="width:190px;" placeholder="Cari Nama / NIP..." oninput="filterTabelRekapWfa()">
                    </form>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive table-scroll-sticky">
                        <table class="table table-hover align-middle mb-0 small" id="tabelRekapPegawaiWfa">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3" style="width:45px;">No</th>
                                    <th>Nama Pegawai &amp; NIP</th>
                                    <th>Jabatan</th>
                                    <th class="text-center">WFH</th>
                                    <th class="text-center">WFA</th>
                                    <th class="text-center">Sudah Lapor</th>
                                    <th class="text-center">Belum Lapor</th>
                                    <th>Lokasi / Peta GPS</th>
                                    <th class="pe-3">Tautan Laporan Drive</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($rekap_pegawai_wfa)) { $no_r = 1; foreach ($rekap_pegawai_wfa as $rp) { ?>
                                    <tr>
                                        <td class="ps-3 text-muted"><?= $no_r++; ?></td>
                                        <td>
                                            <div class="fw-bold"><?= htmlspecialchars($rp['nama']); ?></div>
                                            <div class="text-muted" style="font-size:11px;"><?= htmlspecialchars($rp['nip']); ?></div>
                                        </td>
                                        <td><?= htmlspecialchars($rp['jabatan']); ?></td>
                                        <td class="text-center">
                                            <?php if (!empty($rp['tgl_wfh'])) { ?>
                                                <span class="badge bg-info text-dark"><?= count($rp['tgl_wfh']); ?> hr</span>
                                                <div class="text-muted" style="font-size:10.5px;"><?= htmlspecialchars(implode(', ', $rp['tgl_wfh'])); ?></div>
                                            <?php } else { ?>
                                                <span class="text-muted">-</span>
                                            <?php } ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if (!empty($rp['tgl_wfa'])) { ?>
                                                <span class="badge bg-primary"><?= count($rp['tgl_wfa']); ?> hr</span>
                                                <div class="text-muted" style="font-size:10.5px;"><?= htmlspecialchars(implode(', ', $rp['tgl_wfa'])); ?></div>
                                            <?php } else { ?>
                                                <span class="text-muted">-</span>
                                            <?php } ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($rp['lapor_final'] > 0 || $rp['lapor_draft'] > 0) { ?>
                                                <?php if ($rp['lapor_final'] > 0) { ?><span class="badge bg-success"><?= $rp['lapor_final']; ?> Final</span><?php } ?>
                                                <?php if ($rp['lapor_draft'] > 0) { ?><span class="badge bg-warning text-dark"><?= $rp['lapor_draft']; ?> Draft</span><?php } ?>
                                            <?php } else { ?>
                                                <span class="text-muted">0</span>
                                            <?php } ?>
                                        </td>
                                        <td class="text-center">
                                            <?php if ($rp['belum_lapor'] > 0) { ?>
                                                <span class="badge bg-danger"><?= $rp['belum_lapor']; ?> hr</span>
                                            <?php } elseif ($rp['disetujui'] > 0) { ?>
                                                <span class="badge bg-success-subtle text-success border border-success-subtle">Lengkap</span>
                                            <?php } else { ?>
                                                <span class="badge bg-warning-subtle text-dark border">Menunggu ACC</span>
                                            <?php } ?>
                                        </td>
                                        <td>
                                            <?php if (!empty($rp['lokasi'])) { ?>
                                                <div class="d-flex flex-wrap gap-1">
                                                    <?php foreach ($rp['lokasi'] as $lo) { ?>
                                                        <button type="button" class="btn btn-outline-success btn-sm py-0 px-2" style="font-size:11px;"
                                                            onclick='bukaModalPetaWfa(<?= json_encode($rp['nama']); ?>, <?= json_encode($lo['tgl'] . " (" . $lo['jenis'] . " • Jam " . $lo['jam'] . ")"); ?>, <?= json_encode($lo['lat']); ?>, <?= json_encode($lo['lng']); ?>)'>
                                                            <i class="bi bi-geo-alt-fill me-1"></i><?= htmlspecialchars($lo['tgl']); ?> (Peta)
                                                        </button>
                                                    <?php } ?>
                                                </div>
                                            <?php } else { ?>
                                                <span class="text-muted small">Belum ada GPS</span>
                                            <?php } ?>
                                        </td>
                                        <td class="pe-3">
                                            <?php if (!empty($rp['links'])) { ?>
                                                <div class="d-flex flex-wrap gap-1">
                                                    <?php foreach ($rp['links'] as $lk) { ?>
                                                        <a href="<?= htmlspecialchars($lk['url']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:11px;">
                                                            <i class="bi bi-google me-1"></i><?= htmlspecialchars($lk['tgl']); ?> (<?= htmlspecialchars($lk['jenis']); ?>)
                                                        </a>
                                                    <?php } ?>
                                                </div>
                                            <?php } else { ?>
                                                <span class="text-muted small">Belum ada tautan</span>
                                            <?php } ?>
                                        </td>
                                    </tr>
                                <?php } } else { ?>
                                    <tr><td colspan="9" class="text-center text-muted py-4">Belum ada pegawai WFH/WFA pada bulan <?= htmlspecialchars($bulan); ?>.</td></tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <!-- Modal Peta Lokasi Pegawai WFH/WFA -->
            <div class="modal fade" id="modalPetaWfa" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered">
                    <div class="modal-content border-0 shadow">
                        <div class="modal-header bg-success text-white py-2">
                            <h6 class="modal-title fw-bold mb-0"><i class="bi bi-geo-alt-fill me-1"></i>Peta Lokasi Absen WFH / WFA</h6>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body p-3">
                            <div class="d-flex flex-wrap justify-content-between align-items-center mb-2 gap-2 small">
                                <div><strong id="peta_wfa_nama">-</strong> &bull; <span id="peta_wfa_info" class="text-muted">-</span></div>
                                <a id="peta_wfa_gmaps" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success btn-sm py-0 px-2 fw-semibold">
                                    <i class="bi bi-box-arrow-up-right me-1"></i>Buka di Google Maps
                                </a>
                            </div>
                            <div class="ratio ratio-16x9 border rounded overflow-hidden bg-light">
                                <iframe id="peta_wfa_iframe" src="about:blank" style="border:0;" loading="lazy" referrerpolicy="no-referrer-when-downgrade"></iframe>
                            </div>
                            <div class="small text-muted mt-2">Koordinat GPS: <code id="peta_wfa_koor">-</code></div>
                        </div>
                    </div>
                </div>
            </div>
            <script>
            function filterTabelRekapWfa() {
                var q = (document.getElementById('cariRekapWfa')?.value || '').toLowerCase();
                document.querySelectorAll('#tabelRekapPegawaiWfa tbody tr').forEach(function(tr) {
                    tr.style.display = tr.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
                });
            }
            function bukaModalPetaWfa(nama, info, lat, lng) {
                document.getElementById('peta_wfa_nama').textContent = nama;
                document.getElementById('peta_wfa_info').textContent = info;
                document.getElementById('peta_wfa_koor').textContent = lat + ', ' + lng;
                document.getElementById('peta_wfa_gmaps').href = 'https://www.google.com/maps?q=' + encodeURIComponent(lat + ',' + lng);
                document.getElementById('peta_wfa_iframe').src = 'https://maps.google.com/maps?q=' + encodeURIComponent(lat + ',' + lng) + '&z=16&output=embed';
                new bootstrap.Modal(document.getElementById('modalPetaWfa')).show();
            }
            </script>
            <?php } else { ?>

            <!-- Filter -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body py-3">
                    <form method="GET" class="row g-2 align-items-end">
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Bulan</label>
                            <input type="month" name="bulan" class="form-control form-control-sm" value="<?= htmlspecialchars($bulan); ?>">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label small fw-bold mb-1">Jenis</label>
                            <select name="jenis" class="form-select form-select-sm">
                                <option value="Semua" <?= $filter_jenis === 'Semua' ? 'selected' : ''; ?>>Semua (WFH &amp; WFA)</option>
                                <option value="WFA" <?= $filter_jenis === 'WFA' ? 'selected' : ''; ?>>WFA (Work From Anywhere)</option>
                                <option value="WFH" <?= $filter_jenis === 'WFH' ? 'selected' : ''; ?>>WFH (Work From Home)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold mb-1">Filter Status / Laporan</label>
                            <select name="status_verif" class="form-select form-select-sm">
                                <option value="Menunggu" <?= $filter_st === 'Menunggu' ? 'selected' : ''; ?>>Menunggu Verifikasi (<?= $cnt_menunggu; ?>)</option>
                                <option value="Disetujui" <?= $filter_st === 'Disetujui' ? 'selected' : ''; ?>>Sudah Disetujui (<?= $cnt_disetujui; ?>)</option>
                                <option value="AdaLaporan" <?= $filter_st === 'AdaLaporan' ? 'selected' : ''; ?>>Sudah Upload Laporan Drive (<?= $cnt_laporan_wfa; ?>)</option>
                                <option value="BelumLaporan" <?= $filter_st === 'BelumLaporan' ? 'selected' : ''; ?>>WFA Belum Upload Link Drive</option>
                                <option value="Semua" <?= $filter_st === 'Semua' ? 'selected' : ''; ?>>Tampilkan Semua</option>
                            </select>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary btn-sm fw-bold w-100">Tampilkan</button>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold mb-1">Cari Pegawai</label>
                            <input type="text" id="cariWfaInput" class="form-control form-control-sm" placeholder="Ketik Nama / NIP..." oninput="filterTabelWfa()">
                        </div>
                    </form>
                </div>
            </div>

            <!-- Tabel -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold py-3">
                    Daftar Pengajuan WFH / WFA &amp; Laporan Harian Google Drive (<?= count($list_rows); ?>)
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive table-scroll-sticky">
                        <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center ps-3" style="width:45px;">No</th>
                                    <th style="width:105px;">Tanggal</th>
                                    <th>Nama Pegawai / NIP</th>
                                    <th class="text-center">Jenis</th>
                                    <th>Keterangan &amp; Lokasi GPS</th>
                                    <th class="text-center">Data Dukung</th>
                                    <th class="text-center">Laporan Harian WFA (Drive)</th>
                                    <th class="text-center">Status</th>
                                    <?php if ($is_super_admin) { ?><th class="text-center pe-3" style="width:120px;">Tindakan</th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php if (!empty($list_rows)) {
                                $no = 1;
                                foreach ($list_rows as $row) {
                                    $st_jenis   = strtoupper(trim($row['status_kerja'] ?? 'WFH'));
                                    $st_verif   = !empty($row['status_verif']) ? $row['status_verif'] : 'Menunggu';
                                    $file_dk    = trim($row['file_dukung'] ?? '');
                                    $link_drive = trim($row['link_laporan_wfa'] ?? '');
                                    $badge_j    = ($st_jenis === 'WFA') ? 'bg-info text-dark' : 'bg-primary';
                                    $badge_v    = ($st_verif === 'Disetujui')
                                        ? '<span class="badge bg-success">✓ Disetujui</span>'
                                        : '<span class="badge bg-warning text-dark">⏳ Menunggu</span>';

                                    $lat_v = (float)($row['lat_absen'] ?? 0);
                                    $lng_v = (float)($row['lng_absen'] ?? 0);
                                    $url_map_v = ($lat_v != 0 && $lng_v != 0) ? "https://www.google.com/maps?q=" . rawurlencode($lat_v . "," . $lng_v) : '';

                                    $js_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                    $js_verif = sprintf(
                                        "%d, %d, %s, %s, %s, %s, %s, %s, %s",
                                        (int)$row['id_absensi'],
                                        (int)$row['id_pegawai'],
                                        json_encode($row['nama'] . ' (' . $row['nip'] . ')', $js_flags),
                                        json_encode($row['tanggal'], $js_flags),
                                        json_encode($st_jenis, $js_flags),
                                        json_encode($row['keterangan'] ?? '', $js_flags),
                                        json_encode($file_dk, $js_flags),
                                        json_encode($row['catatan_verif'] ?? '', $js_flags),
                                        json_encode($link_drive, $js_flags)
                                    );
                            ?>
                                <tr class="baris-wfa">
                                    <td class="text-center ps-3"><?= $no++; ?></td>
                                    <td class="fw-semibold text-nowrap"><?= date('d/m/Y', strtotime($row['tanggal'])); ?></td>
                                    <td>
                                        <div class="fw-bold"><?= htmlspecialchars($row['nama']); ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($row['nip']); ?> &bull; <?= htmlspecialchars($row['nama_jabatan'] ?? '-'); ?></small>
                                    </td>
                                    <td class="text-center"><span class="badge <?= $badge_j; ?>"><?= htmlspecialchars($st_jenis); ?></span></td>
                                    <td>
                                        <div><?= !empty($row['keterangan']) ? nl2br(htmlspecialchars($row['keterangan'])) : '<span class="text-muted fst-italic">-</span>'; ?></div>
                                        <?php if (!empty($row['jam_masuk']) || !empty($row['jam_pulang'])) { ?>
                                            <div class="small text-muted mt-1">Masuk: <b><?= htmlspecialchars($row['jam_masuk'] ?: '-'); ?></b> &bull; Pulang: <b><?= htmlspecialchars($row['jam_pulang'] ?: '-'); ?></b></div>
                                        <?php } ?>
                                        <?php if ($url_map_v !== '') { ?>
                                            <div class="mt-1">
                                                <a href="<?= htmlspecialchars($url_map_v); ?>" target="_blank" rel="noopener noreferrer" class="badge bg-info-subtle text-info-emphasis border border-info-subtle text-decoration-none">
                                                    📍 Cek Peta (<?= number_format($lat_v, 5); ?>, <?= number_format($lng_v, 5); ?>)
                                                </a>
                                            </div>
                                        <?php } ?>
                                        <?php if (!empty($row['catatan_verif'])) { ?>
                                            <div class="small text-success mt-1"><i>Catatan Admin: <?= htmlspecialchars($row['catatan_verif']); ?></i></div>
                                        <?php } ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($file_dk !== '' && file_exists("../uploads/data_dukung/" . $file_dk)) { ?>
                                            <a href="../uploads/data_dukung/<?= rawurlencode($file_dk); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:12px;">
                                                📎 Buka File
                                            </a>
                                        <?php } elseif ($file_dk !== '') { ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" title="<?= htmlspecialchars($file_dk); ?>">File Belum di Server</span>
                                        <?php } else { ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Tidak Ada</span>
                                        <?php } ?>
                                    </td>
                                    <td class="text-center">
                                        <?php $st_lap_adm = $row['status_laporan_wfa'] ?? 'Draft'; ?>
                                        <?php if ($link_drive !== '') { ?>
                                            <div>
                                                <a href="<?= htmlspecialchars($link_drive); ?>" target="_blank" rel="noopener noreferrer" class="btn <?= $st_lap_adm === 'Terkirim' ? 'btn-success' : 'btn-outline-secondary'; ?> btn-sm py-0 px-2 fw-semibold" style="font-size:12px;">
                                                    <i class="bi bi-google me-1"></i><?= $st_lap_adm === 'Terkirim' ? 'Buka Laporan Drive' : 'Buka Draft Drive'; ?>
                                                </a>
                                            </div>
                                            <div class="mt-1">
                                                <?php if ($st_lap_adm === 'Terkirim') { ?>
                                                    <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:10px;"><i class="bi bi-lock-fill me-1"></i>Terkirim</span>
                                                    <?php if ($is_super_admin) { ?>
                                                        <form method="POST" class="d-inline ms-1">
                                                            <input type="hidden" name="id_absensi" value="<?= (int)$row['id_absensi']; ?>">
                                                            <input type="hidden" name="ret_bulan" value="<?= htmlspecialchars($bulan); ?>">
                                                            <input type="hidden" name="ret_filter" value="<?= htmlspecialchars($filter_st); ?>">
                                                            <input type="hidden" name="ret_jenis" value="<?= htmlspecialchars($filter_jenis); ?>">
                                                            <button type="submit" name="izinkan_edit_laporan" value="1" class="btn btn-outline-warning text-dark btn-sm py-0 px-1" style="font-size:10px;" onclick="return confirm('Berikan izin kepada pegawai ini untuk memperbaiki laporan Google Drive-nya?')">Izinkan Edit</button>
                                                        </form>
                                                    <?php } ?>
                                                <?php } elseif ($st_lap_adm === 'Revisi') { ?>
                                                    <span class="badge bg-warning text-dark" style="font-size:10px;"><i class="bi bi-unlock-fill me-1"></i>Diizinkan Edit</span>
                                                <?php } else { ?>
                                                    <span class="badge bg-secondary-subtle text-secondary border" style="font-size:10px;">Masih Draft</span>
                                                <?php } ?>
                                            </div>
                                        <?php } else { ?>
                                            <span class="badge bg-secondary-subtle text-secondary border">Belum Upload Link</span>
                                        <?php } ?>
                                    </td>
                                    <td class="text-center"><?= $badge_v; ?></td>
                                    <?php if ($is_super_admin) { ?>
                                    <td class="text-center pe-3">
                                        <button type="button" class="btn btn-primary btn-sm fw-semibold px-3" style="font-size:12px;" onclick='bukaModalWfa(<?= $js_verif; ?>)'>
                                            Periksa
                                        </button>
                                    </td>
                                    <?php } ?>
                                </tr>
                            <?php } } else { ?>
                                <tr><td colspan="<?= $is_super_admin ? 9 : 8; ?>" class="text-center py-4 text-muted">Tidak ada pengajuan WFH / WFA pada filter dan bulan ini.</td></tr>
                            <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <?php } ?>
        </div>
    </div>
</div>

<?php if ($is_super_admin) { ?>
<!-- Modal Verifikasi WFH / WFA -->
<div class="modal fade" id="modalVerifWfa" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold">Verifikasi Pengajuan WFH / WFA &amp; Laporan Harian</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id_absensi" id="wfa_id_absensi">
                    <input type="hidden" name="id_pegawai" id="wfa_id_pegawai">
                    <input type="hidden" name="tanggal" id="wfa_tanggal">
                    <input type="hidden" name="ret_bulan" value="<?= htmlspecialchars($bulan); ?>">
                    <input type="hidden" name="ret_filter" value="<?= htmlspecialchars($filter_st); ?>">
                    <input type="hidden" name="ret_jenis" value="<?= htmlspecialchars($filter_jenis); ?>">

                    <div class="row g-2 mb-3 bg-light p-3 rounded border">
                        <div class="col-md-5"><small class="text-muted d-block">Pegawai</small><strong id="wfa_nama">-</strong></div>
                        <div class="col-md-4"><small class="text-muted d-block">Tanggal</small><strong id="wfa_tgl_teks">-</strong></div>
                        <div class="col-md-3"><small class="text-muted d-block">Jenis</small><span class="badge bg-primary" id="wfa_jenis">-</span></div>
                        <div class="col-12 mt-2"><small class="text-muted d-block">Keterangan Pegawai</small><div id="wfa_ket" class="small">-</div></div>
                    </div>

                    <div id="wfa_drive_box" class="alert alert-success py-2 px-3 mb-3 d-none d-flex justify-content-between align-items-center">
                        <span class="small fw-semibold"><i class="bi bi-google me-1"></i>Tautan Laporan Harian WFA (Google Drive) tersedia</span>
                        <a id="wfa_drive_link" href="#" target="_blank" rel="noopener noreferrer" class="btn btn-success btn-sm fw-bold">Buka Laporan Drive</a>
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold text-muted mb-1">Pratinjau Berkas Data Dukung</label>
                        <div id="wfa_preview_container"></div>
                    </div>

                    <div>
                        <label class="form-label small fw-bold">Catatan Verifikasi Admin (Opsional)</label>
                        <textarea name="catatan_verif" id="wfa_catatan" class="form-control form-control-sm" rows="2" placeholder="Contoh: Berkas dan laporan lengkap..."></textarea>
                    </div>
                </div>
                <div class="modal-footer justify-content-between">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Tutup</button>
                    <div class="d-flex gap-2">
                        <button type="submit" name="proses_verifikasi_wfh_wfa" value="1" onclick="document.getElementById('wfa_aksi').value='tolak'; return confirm('Tolak pengajuan ini? Status kehadiran pada tanggal tersebut akan dihapus/TK.');" class="btn btn-danger btn-sm fw-bold px-3">✗ Tolak (Jadi TK)</button>
                        <button type="submit" id="btnSetujuiWfaModal" name="proses_verifikasi_wfh_wfa" value="1" onclick="document.getElementById('wfa_aksi').value='setujui';" class="btn btn-success btn-sm fw-bold px-4">✓ Setujui WFH/WFA</button>
                    </div>
                    <input type="hidden" name="aksi_verif" id="wfa_aksi" value="setujui">
                </div>
            </form>
        </div>
    </div>
</div>
<?php } ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function filterTabelWfa() {
    const q = (document.getElementById('cariWfaInput')?.value || '').toLowerCase();
    document.querySelectorAll('.baris-wfa').forEach(tr => {
        tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
function bukaModalWfa(idAbs, idPeg, namaPeg, tgl, jenis, ket, fileDk, catAdmin, linkDrive) {
    document.getElementById('wfa_id_absensi').value = idAbs;
    document.getElementById('wfa_id_pegawai').value = idPeg;
    document.getElementById('wfa_tanggal').value = tgl;
    document.getElementById('wfa_nama').textContent = namaPeg;
    document.getElementById('wfa_tgl_teks').textContent = tgl;
    document.getElementById('wfa_jenis').textContent = jenis;
    document.getElementById('wfa_ket').textContent = ket || '-';
    document.getElementById('wfa_catatan').value = catAdmin || '';

    const driveBox = document.getElementById('wfa_drive_box');
    const driveLink = document.getElementById('wfa_drive_link');
    if (linkDrive) {
        driveLink.href = linkDrive;
        driveBox.classList.remove('d-none');
    } else {
        driveBox.classList.add('d-none');
    }

    const box = document.getElementById('wfa_preview_container');
    const btnSetujui = document.getElementById('btnSetujuiWfaModal');
    if (!fileDk) {
        box.innerHTML = '<div class="alert alert-danger py-2 mb-0 small"><strong>Pegawai tidak melampirkan berkas data dukung.</strong><br>Pengajuan WFH/WFA wajib disertai berkas data dukung sehingga tidak dapat disetujui. Silakan klik <b>Tolak</b> agar pegawai mengajukan ulang dengan melampirkan berkas.</div>';
        if (btnSetujui) {
            btnSetujui.disabled = true;
            btnSetujui.title = 'Tidak dapat disetujui tanpa berkas data dukung';
        }
    } else {
        if (btnSetujui) {
            btnSetujui.disabled = false;
            btnSetujui.title = '';
        }
        const url = '../uploads/data_dukung/' + encodeURIComponent(fileDk);
        const ext = fileDk.split('.').pop().toLowerCase();
        if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(ext)) {
            box.innerHTML = '<div class="text-center border rounded p-2 bg-light"><img src="' + url + '" class="img-fluid rounded" style="max-height:380px;"></div>';
        } else {
            box.innerHTML = '<iframe src="' + url + '" class="preview-frame"></iframe>';
        }
    }
    new bootstrap.Modal(document.getElementById('modalVerifWfa')).show();
}
</script>
<?php } ?>
</body>
</html>
