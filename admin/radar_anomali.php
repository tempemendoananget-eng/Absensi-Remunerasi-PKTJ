<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include_once '../config/tarif_potongan.php';
$tarif_p2_an = getTarifPotonganP2($koneksi);
$lbl_tk_an   = number_format($tarif_p2_an['tk_hari'], 2, ',', '.');

wajibAksesMenu($koneksi, 'radar_anomali');
$is_super_admin = isSuperAdmin($koneksi);
date_default_timezone_set('Asia/Jakarta');

$warna_bg = '#f1f5f9';
$q_set_bg = @mysqli_query($koneksi, "SELECT warna_latar FROM pengaturan WHERE id=1");
if ($q_set_bg && $r_bg = mysqli_fetch_assoc($q_set_bg)) {
    if (!empty($r_bg['warna_latar'])) $warna_bg = $r_bg['warna_latar'];
}

$bulan_pilih = $_GET['bulan'] ?? ($_POST['bulan'] ?? date('Y-m'));
if ($bulan_pilih !== 'ALL' && !preg_match('/^\d{4}-\d{2}$/', $bulan_pilih)) {
    $bulan_pilih = date('Y-m');
}
$bulan_esc = mysqli_real_escape_string($koneksi, $bulan_pilih);

// Pastikan kolom pendukung ada
$kolom_abs = [];
$q_ca = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
if ($q_ca) {
    while ($c = mysqli_fetch_assoc($q_ca)) $kolom_abs[$c['Field']] = true;
}

// Aksi Admin terhadap temuan anomali
if (isset($_POST['aksi_anomali'])) {
    wajibSuperAdminAksi($koneksi, "radar_anomali.php?bulan=" . urlencode($bulan_pilih));
    $id_abs = (int)($_POST['id_absensi'] ?? 0);
    $aksi   = $_POST['aksi_anomali'];
    if ($id_abs > 0) {
        $q_old = mysqli_query($koneksi, "SELECT a.*, p.nama, p.nip FROM absensi a JOIN pegawai p ON a.id_pegawai = p.id_pegawai WHERE a.id_absensi='$id_abs' LIMIT 1");
        $r_old = ($q_old && mysqli_num_rows($q_old) > 0) ? mysqli_fetch_assoc($q_old) : null;
        if ($r_old) {
            if ($aksi === 'tandai_aman' && isset($kolom_abs['flag_anomali'])) {
                $cat_baru = trim(($r_old['catatan_anomali'] ?? '') . ' [Diverifikasi Aman oleh Admin]');
                $cat_esc  = mysqli_real_escape_string($koneksi, $cat_baru);
                mysqli_query($koneksi, "UPDATE absensi SET flag_anomali=0, catatan_anomali='$cat_esc' WHERE id_absensi='$id_abs'");
                $_SESSION['flash_sukses'] = "Data absensi <b>" . htmlspecialchars($r_old['nama']) . "</b> (" . date('d/m/Y', strtotime($r_old['tanggal'])) . ") ditandai valid/aman.";
            } elseif ($aksi === 'batalkan_tk') {
                mysqli_query($koneksi, "DELETE FROM absensi WHERE id_absensi='$id_abs'");
                // Catat ke log_audit_absensi dengan kolom seragam (sama seperti rekap_absensi.php)
                mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `log_audit_absensi` (
                    `id_audit` INT AUTO_INCREMENT PRIMARY KEY,
                    `id_pegawai` INT NOT NULL,
                    `tanggal` DATE NOT NULL,
                    `status_lama` VARCHAR(30) DEFAULT NULL,
                    `status_baru` VARCHAR(30) DEFAULT NULL,
                    `jam_masuk_lama` VARCHAR(15) DEFAULT NULL,
                    `jam_masuk_baru` VARCHAR(15) DEFAULT NULL,
                    `jam_keluar_lama` VARCHAR(15) DEFAULT NULL,
                    `jam_keluar_baru` VARCHAR(15) DEFAULT NULL,
                    `diubah_oleh` VARCHAR(100) NOT NULL,
                    `catatan` VARCHAR(255) DEFAULT NULL,
                    `waktu_ubah` DATETIME DEFAULT CURRENT_TIMESTAMP
                )");
                $adm_u   = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? ($_SESSION['nip'] ?? 'Admin'));
                $st_l_an = mysqli_real_escape_string($koneksi, $r_old['status_kerja'] ?? ($r_old['status'] ?? 'WFO'));
                $jm_l_an = mysqli_real_escape_string($koneksi, !empty($r_old['jam_masuk']) ? substr($r_old['jam_masuk'], 0, 5) : '-');
                $ket_log = mysqli_real_escape_string($koneksi, "Dibatalkan ke TK dari Radar Anomali (" . ($r_old['catatan_anomali'] ?? 'Indikasi Fake GPS') . ")");
                @mysqli_query($koneksi, "INSERT INTO log_audit_absensi (id_pegawai, tanggal, status_lama, status_baru, jam_masuk_lama, jam_masuk_baru, jam_keluar_lama, jam_keluar_baru, diubah_oleh, catatan)
                                         VALUES ('" . (int)$r_old['id_pegawai'] . "', '" . mysqli_real_escape_string($koneksi, $r_old['tanggal']) . "', '$st_l_an', 'TK', '$jm_l_an', '-', '-', '-', '$adm_u', '$ket_log')");
                $_SESSION['flash_sukses'] = "Absensi terindikasi curang atas nama <b>" . htmlspecialchars($r_old['nama']) . "</b> (" . date('d/m/Y', strtotime($r_old['tanggal'])) . ") telah dibatalkan menjadi <b>TK (-{$lbl_tk_an}%)</b>.";
            }
        }
    }
    header("Location: radar_anomali.php?bulan=" . urlencode($bulan_pilih));
    exit;
}

$where_bln = ($bulan_pilih === 'ALL') ? "1=1" : "a.tanggal LIKE '$bulan_esc%'";

// 1. Ambil daftar indikasi Fake GPS / Koordinat Anomali (flag_anomali = 1)
$list_anomali = [];
if (isset($kolom_abs['flag_anomali'])) {
    $sel_akur = isset($kolom_abs['akurasi_gps']) ? "a.akurasi_gps," : "NULL AS akurasi_gps,";
    $sel_ip   = isset($kolom_abs['ip_absen']) ? "a.ip_absen," : "'' AS ip_absen,";
    $sel_cat  = isset($kolom_abs['catatan_anomali']) ? "a.catatan_anomali," : "'' AS catatan_anomali,";
    $q_anom = mysqli_query($koneksi, "SELECT a.id_absensi, a.id_pegawai, a.tanggal, a.jam_masuk, a.status_kerja, a.lat_absen, a.lng_absen, a.jarak_meter, a.foto_masuk,
                                             $sel_akur $sel_ip $sel_cat
                                             p.nama, p.nip, p.foto_wajah_master, j.nama_jabatan, l.nama_lokasi
                                      FROM absensi a
                                      INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
                                      LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
                                      LEFT JOIN lokasi_absen l ON a.id_lokasi = l.id_lokasi
                                      WHERE $where_bln AND a.flag_anomali = 1
                                      ORDER BY a.tanggal DESC, a.jam_masuk DESC");
    if ($q_anom) {
        while ($ra = mysqli_fetch_assoc($q_anom)) {
            $list_anomali[] = $ra;
        }
    }
}

// 2. Deteksi 1 Perangkat Dipakai Lebih Dari 1 Pegawai (device_hash ganda) di Absensi Harian & Apel
$list_multi_dev = [];
if (isset($kolom_abs['device_hash'])) {
    $q_md = @mysqli_query($koneksi, "SELECT a.tanggal, a.device_hash, COUNT(DISTINCT a.id_pegawai) AS jml_peg,
                                            GROUP_CONCAT(DISTINCT CONCAT(p.nama, ' (', p.nip, ' @ ', IFNULL(a.jam_masuk,'-'), ')') ORDER BY a.jam_masuk SEPARATOR ' | ') AS daftar_peg
                                     FROM absensi a
                                     INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
                                     WHERE $where_bln AND a.device_hash IS NOT NULL AND TRIM(a.device_hash) != ''
                                     GROUP BY a.tanggal, a.device_hash
                                     HAVING COUNT(DISTINCT a.id_pegawai) > 1
                                     ORDER BY a.tanggal DESC");
    if ($q_md) {
        while ($rmd = mysqli_fetch_assoc($q_md)) {
            $rmd['sumber'] = 'Absen Harian';
            $list_multi_dev[] = $rmd;
        }
    }
}
$cek_tbl_au = @mysqli_query($koneksi, "SHOW TABLES LIKE 'log_apel_upacara_pegawai'");
if ($cek_tbl_au && mysqli_num_rows($cek_tbl_au) > 0) {
    $cek_dh_au = @mysqli_query($koneksi, "SHOW COLUMNS FROM log_apel_upacara_pegawai LIKE 'device_hash'");
    if ($cek_dh_au && mysqli_num_rows($cek_dh_au) > 0) {
        $where_au = ($bulan_pilih === 'ALL') ? "1=1" : "j.tanggal LIKE '$bulan_esc%'";
        $q_md_au = @mysqli_query($koneksi, "SELECT j.tanggal, l.device_hash, COUNT(DISTINCT l.id_pegawai) AS jml_peg,
                                                   GROUP_CONCAT(DISTINCT CONCAT(p.nama, ' (', p.nip, ')') ORDER BY p.nama SEPARATOR ' | ') AS daftar_peg
                                            FROM log_apel_upacara_pegawai l
                                            INNER JOIN jadwal_apel_upacara j ON l.id_jadwal = j.id_jadwal
                                            INNER JOIN pegawai p ON l.id_pegawai = p.id_pegawai
                                            WHERE $where_au AND l.device_hash IS NOT NULL AND TRIM(l.device_hash) != ''
                                            GROUP BY l.id_jadwal, l.device_hash
                                            HAVING COUNT(DISTINCT l.id_pegawai) > 1
                                            ORDER BY j.tanggal DESC");
        if ($q_md_au) {
            while ($rmda = mysqli_fetch_assoc($q_md_au)) {
                $rmda['sumber'] = 'Apel / Upacara';
                $list_multi_dev[] = $rmda;
            }
        }
    }
}

$is_excel = (isset($_GET['export']) && $_GET['export'] === 'excel');
if ($is_excel) {
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header("Content-Disposition: attachment; filename=Radar_Anomali_FakeGPS_{$bulan_pilih}.xls");
    header("Pragma: no-cache");
    header("Expires: 0");
    echo "\xEF\xBB\xBF";
}

$flash_sukses = $_SESSION['flash_sukses'] ?? '';
$flash_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Radar Anomali &amp; Fake GPS - SIAP PKTJ</title>
    <?php if (!$is_excel) { ?>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <?php } else { ?>
    <style>
        body { font-family: Arial, sans-serif; font-size: 10.5pt; color: #1e293b; }
        h3 { margin: 0 0 4px 0; font-size: 14pt; }
        p.meta { margin: 0 0 14px 0; font-size: 10pt; color: #475569; }
        h4 { margin: 16px 0 6px 0; font-size: 11.5pt; color: #0f172a; }
        table { border-collapse: collapse; width: 100%; margin-bottom: 16px; }
        th, td { border: 1px solid #64748b; padding: 6px 8px; vertical-align: top; text-align: left; }
        th { background-color: #e2e8f0; font-weight: bold; }
        .text-nip { mso-number-format: "\@"; }
        .text-center { text-align: center; }
    </style>
    <?php } ?>
</head>
<body class="<?= $is_excel ? '' : 'bg-light'; ?>"<?= $is_excel ? '' : ' style="background-color: ' . htmlspecialchars($warna_bg) . ' !important;"'; ?>>
<?php if ($is_excel) { ?>
    <h3>LAPORAN RADAR ANOMALI &amp; INDIKASI FAKE GPS - SIAP PKTJ</h3>
    <p class="meta">Periode: <strong><?= ($bulan_pilih === 'ALL') ? 'Semua Periode' : htmlspecialchars($bulan_pilih); ?></strong> &bull; Diekspor: <?= date('d/m/Y H:i'); ?> WIB</p>

    <h4>1. Daftar Indikasi Fake GPS &amp; Anomali Koordinat (<?= count($list_anomali); ?>)</h4>
    <table>
        <thead>
            <tr>
                <th class="text-center">No</th>
                <th>Tanggal</th>
                <th>Jam Masuk</th>
                <th>Nama Pegawai</th>
                <th>NIP</th>
                <th>Status Kerja</th>
                <th>Lokasi &amp; Jarak</th>
                <th>Koordinat GPS</th>
                <th>IP &amp; Akurasi GPS</th>
                <th>Indikasi Anomali</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($list_anomali)) { $no1 = 1; foreach ($list_anomali as $an) {
                $lat_a = (float)($an['lat_absen'] ?? 0);
                $lng_a = (float)($an['lng_absen'] ?? 0);
                $lok_str = !empty($an['nama_lokasi']) ? ($an['nama_lokasi'] . ' (' . (int)($an['jarak_meter'] ?? 0) . 'm)') : '-';
                $koor_str = ($lat_a != 0 && $lng_a != 0) ? (number_format($lat_a, 6, '.', '') . ', ' . number_format($lng_a, 6, '.', '')) : '-';
                $ip_str = !empty($an['ip_absen']) ? $an['ip_absen'] : '-';
                $akur_str = ($an['akurasi_gps'] !== null && $an['akurasi_gps'] !== '') ? ((int)$an['akurasi_gps'] . 'm') : '-';
            ?>
                <tr>
                    <td class="text-center"><?= $no1++; ?></td>
                    <td><?= date('d/m/Y', strtotime($an['tanggal'])); ?></td>
                    <td><?= htmlspecialchars($an['jam_masuk'] ?: '-'); ?></td>
                    <td><?= htmlspecialchars($an['nama']); ?></td>
                    <td class="text-nip"><?= htmlspecialchars($an['nip']); ?></td>
                    <td><?= htmlspecialchars($an['status_kerja'] ?? '-'); ?></td>
                    <td><?= htmlspecialchars($lok_str); ?></td>
                    <td><?= htmlspecialchars($koor_str); ?></td>
                    <td>IP: <?= htmlspecialchars($ip_str); ?> | Akurasi: <?= htmlspecialchars($akur_str); ?></td>
                    <td><?= htmlspecialchars($an['catatan_anomali'] ?: 'Indikasi Anomali GPS'); ?></td>
                </tr>
            <?php } } else { ?>
                <tr><td colspan="10" class="text-center">Tidak ada indikasi Fake GPS / anomali koordinat pada periode ini.</td></tr>
            <?php } ?>
        </tbody>
    </table>

    <h4>2. Deteksi 1 Perangkat Dipakai Lebih Dari 1 Akun (<?= count($list_multi_dev); ?>)</h4>
    <table>
        <thead>
            <tr>
                <th class="text-center">No</th>
                <th>Tanggal</th>
                <th>Sumber</th>
                <th class="text-center">Jumlah Akun</th>
                <th>Daftar Pegawai yang Memakai Perangkat Sama</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($list_multi_dev)) { $no2 = 1; foreach ($list_multi_dev as $md) { ?>
                <tr>
                    <td class="text-center"><?= $no2++; ?></td>
                    <td><?= date('d/m/Y', strtotime($md['tanggal'])); ?></td>
                    <td><?= htmlspecialchars($md['sumber']); ?></td>
                    <td class="text-center"><?= (int)$md['jml_peg']; ?> akun</td>
                    <td><?= htmlspecialchars($md['daftar_peg']); ?></td>
                </tr>
            <?php } } else { ?>
                <tr><td colspan="5" class="text-center">Tidak ada temuan perangkat ganda (titip absen) pada periode ini.</td></tr>
            <?php } ?>
        </tbody>
    </table>
<?php } else { ?>
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <?php if (!$is_excel) { ?>
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h3 class="fw-bold mb-1"><i class="bi bi-shield-exclamation text-danger me-2"></i>Radar Anomali &amp; Indikasi Fake GPS</h3>
                    <small class="text-muted">Pemantauan indikasi pemalsuan lokasi GPS, akurasi mencurigakan, perbandingan foto wajah, dan deteksi multi-akun 1 perangkat</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="master_lokasi.php" class="btn btn-outline-secondary btn-sm fw-semibold">Pengaturan Anti-Fake GPS</a>
                    <a href="radar_anomali.php?bulan=<?= urlencode($bulan_pilih); ?>&export=excel" class="btn btn-success btn-sm fw-bold">
                        <i class="bi bi-file-earmark-excel me-1"></i>Download Excel
                    </a>
                </div>
            </div>

            <?php if ($flash_sukses !== '') { ?>
                <div class="alert alert-success alert-dismissible fade show"><?= $flash_sukses; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>
            <?php if ($flash_error !== '') { ?>
                <div class="alert alert-danger alert-dismissible fade show"><?= $flash_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php } ?>

            <!-- Filter & KPI Ringkas -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body">
                            <form method="GET" class="d-flex gap-2 align-items-end">
                                <div class="flex-grow-1">
                                    <label class="form-label small fw-bold mb-1">Periode Bulan</label>
                                    <input type="month" name="bulan" class="form-control form-control-sm" value="<?= ($bulan_pilih !== 'ALL') ? htmlspecialchars($bulan_pilih) : date('Y-m'); ?>">
                                </div>
                                <button type="submit" class="btn btn-primary btn-sm fw-bold px-3">Filter</button>
                                <a href="radar_anomali.php?bulan=ALL" class="btn btn-outline-dark btn-sm">Semua</a>
                            </form>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-danger">
                        <div class="card-body">
                            <div class="small text-muted fw-semibold">Indikasi Fake GPS / Koordinat</div>
                            <h3 class="fw-bold mb-0 <?= count($list_anomali) > 0 ? 'text-danger' : 'text-success'; ?>"><?= count($list_anomali); ?></h3>
                            <small class="text-muted">Periode: <?= htmlspecialchars($bulan_pilih); ?></small>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-4">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-warning">
                        <div class="card-body">
                            <div class="small text-muted fw-semibold">Perangkat Ganda (Multi-Akun)</div>
                            <h3 class="fw-bold mb-0 <?= count($list_multi_dev) > 0 ? 'text-warning-emphasis' : 'text-success'; ?>"><?= count($list_multi_dev); ?></h3>
                            <small class="text-muted">1 HP dipakai &gt;1 NIP pada hari/jadwal sama</small>
                        </div>
                    </div>
                </div>
            </div>
            <?php } ?>

            <!-- Tabel 1: Indikasi Fake GPS & Koordinat Anomali -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="fw-bold text-danger"><i class="bi bi-geo-alt-fill me-1"></i>Daftar Indikasi Fake GPS &amp; Anomali Koordinat (<?= count($list_anomali); ?>)</span>
                    <?php if (!$is_excel) { ?>
                        <input type="text" id="cariAnomaliInput" class="form-control form-control-sm" style="width: 230px;" placeholder="Cari Nama / NIP / Catatan..." oninput="filterAnomaliTabel()">
                    <?php } ?>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" style="font-size: 13px;" border="<?= $is_excel ? '1' : '0'; ?>">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Tanggal &amp; Jam</th>
                                    <th>Pegawai</th>
                                    <th>Status &amp; Lokasi</th>
                                    <?php if (!$is_excel) { ?><th>Foto Master vs Selfie</th><?php } ?>
                                    <th>Indikasi Anomali</th>
                                    <?php if (!$is_excel && $is_super_admin) { ?><th class="text-end pe-3">Tindakan Admin</th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($list_anomali)) { foreach ($list_anomali as $an) {
                                    $lat_a = (float)($an['lat_absen'] ?? 0);
                                    $lng_a = (float)($an['lng_absen'] ?? 0);
                                    $url_m = ($lat_a != 0 && $lng_a != 0) ? "https://www.google.com/maps?q=" . rawurlencode($lat_a . "," . $lng_a) : '';
                                ?>
                                    <tr class="baris-anomali">
                                        <td class="ps-3 text-nowrap">
                                            <div class="fw-bold"><?= date('d/m/Y', strtotime($an['tanggal'])); ?></div>
                                            <small class="text-muted">Masuk: <?= htmlspecialchars($an['jam_masuk'] ?: '-'); ?></small>
                                        </td>
                                        <td>
                                            <div class="fw-bold"><?= htmlspecialchars($an['nama']); ?></div>
                                            <small class="text-muted"><?= htmlspecialchars($an['nip']); ?></small>
                                        </td>
                                        <td>
                                            <span class="badge bg-primary"><?= htmlspecialchars($an['status_kerja'] ?? '-'); ?></span>
                                            <?php if (!empty($an['nama_lokasi'])) { ?>
                                                <div class="small mt-1"><?= htmlspecialchars($an['nama_lokasi']); ?> (<?= (int)($an['jarak_meter'] ?? 0); ?>m)</div>
                                            <?php } ?>
                                            <?php if ($url_m !== '') { ?>
                                                <?php if ($is_excel) { ?>
                                                    <div><?= $lat_a; ?>, <?= $lng_a; ?></div>
                                                <?php } else { ?>
                                                    <a href="<?= htmlspecialchars($url_m); ?>" target="_blank" class="badge bg-info-subtle text-info-emphasis border border-info-subtle text-decoration-none mt-1">
                                                        📍 Cek Peta (<?= number_format($lat_a, 5); ?>, <?= number_format($lng_a, 5); ?>)
                                                    </a>
                                                <?php } ?>
                                            <?php } ?>
                                            <?php if (!empty($an['ip_absen'])) { ?>
                                                <div class="text-muted" style="font-size:11px;">IP: <?= htmlspecialchars($an['ip_absen']); ?> &bull; Akurasi: <?= $an['akurasi_gps'] !== null ? (int)$an['akurasi_gps'] . 'm' : '-'; ?></div>
                                            <?php } ?>
                                        </td>
                                        <?php if (!$is_excel) { ?>
                                        <td>
                                            <div class="d-flex align-items-center gap-2">
                                                <?php
                                                $fm = $an['foto_wajah_master'] ?? '';
                                                $fs = $an['foto_masuk'] ?? '';
                                                if (!empty($fm) && file_exists("../assets/uploads/wajah_master/" . $fm)) { ?>
                                                    <a href="../assets/uploads/wajah_master/<?= urlencode($fm); ?>" target="_blank" title="Foto Wajah Master">
                                                        <img src="../assets/uploads/wajah_master/<?= htmlspecialchars($fm); ?>" alt="Master" class="rounded border" style="width:42px; height:42px; object-fit:cover;">
                                                    </a>
                                                <?php }
                                                if (!empty($fs) && file_exists("../assets/uploads/absensi/" . $fs)) { ?>
                                                    <a href="../assets/uploads/absensi/<?= urlencode($fs); ?>" target="_blank" title="Foto Selfie Masuk">
                                                        <img src="../assets/uploads/absensi/<?= htmlspecialchars($fs); ?>" alt="Selfie" class="rounded border border-danger" style="width:42px; height:42px; object-fit:cover;">
                                                    </a>
                                                <?php } ?>
                                            </div>
                                        </td>
                                        <?php } ?>
                                        <td class="text-danger fw-semibold"><?= htmlspecialchars($an['catatan_anomali'] ?: 'Indikasi Anomali GPS'); ?></td>
                                        <?php if (!$is_excel && $is_super_admin) { ?>
                                        <td class="text-end pe-3 text-nowrap">
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="bulan" value="<?= htmlspecialchars($bulan_pilih); ?>">
                                                <input type="hidden" name="id_absensi" value="<?= (int)$an['id_absensi']; ?>">
                                                <button type="submit" name="aksi_anomali" value="tandai_aman" class="btn btn-outline-success btn-sm fw-semibold" onclick="return confirm('Tandai absensi ini aman/valid?')">Tandai Aman</button>
                                            </form>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="bulan" value="<?= htmlspecialchars($bulan_pilih); ?>">
                                                <input type="hidden" name="id_absensi" value="<?= (int)$an['id_absensi']; ?>">
                                                <button type="submit" name="aksi_anomali" value="batalkan_tk" class="btn btn-danger btn-sm fw-semibold" onclick="return confirm('Batalkan absensi ini menjadi TK (-<?= $lbl_tk_an; ?>%)?')">Batalkan (TK)</button>
                                            </form>
                                        </td>
                                        <?php } ?>
                                    </tr>
                                <?php } } else { ?>
                                    <tr><td colspan="<?= ($is_excel || !$is_super_admin) ? 5 : 6; ?>" class="text-center py-4 text-success fw-semibold">Tidak ada indikasi Fake GPS / anomali koordinat pada periode ini.</td></tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Tabel 2: Deteksi Perangkat Sama (Multi-Akun) -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <span class="fw-bold text-warning-emphasis"><i class="bi bi-phone-flip me-1"></i>Deteksi 1 Perangkat Dipakai Lebih Dari 1 Akun (<?= count($list_multi_dev); ?>)</span>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" style="font-size: 13px;" border="<?= $is_excel ? '1' : '0'; ?>">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3 text-center" style="width:45px;">No</th>
                                    <th>Tanggal</th>
                                    <th>Sumber</th>
                                    <th class="text-center">Jumlah Akun</th>
                                    <th>Daftar Pegawai yang Memakai Perangkat Sama</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($list_multi_dev)) { $no_md = 1; foreach ($list_multi_dev as $md) { ?>
                                    <tr>
                                        <td class="ps-3 text-center text-muted"><?= $no_md++; ?></td>
                                        <td class="fw-bold text-nowrap"><?= date('d/m/Y', strtotime($md['tanggal'])); ?></td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($md['sumber']); ?></span></td>
                                        <td class="text-center"><span class="badge bg-danger"><?= (int)$md['jml_peg']; ?> akun</span></td>
                                        <td><?= htmlspecialchars($md['daftar_peg']); ?></td>
                                    </tr>
                                <?php } } else { ?>
                                    <tr><td colspan="5" class="text-center py-4 text-success fw-semibold">Tidak ada temuan perangkat ganda (titip absen) pada periode ini.</td></tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?php } ?>
<?php if (!$is_excel) { ?>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function filterAnomaliTabel() {
    const q = (document.getElementById('cariAnomaliInput')?.value || '').toLowerCase();
    document.querySelectorAll('.baris-anomali').forEach(tr => {
        tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
</script>
<?php } ?>
</body>
</html>
