<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

if (!bolehAksesMenu($koneksi, 'dashboard') && in_array(getKodeRoleAktif($koneksi), ['admin_unit', 'admin_poliklinik', 'admin_pusbangkar', 'pimpinan'], true)) {
    header("Location: " . getHalamanUtamaAdmin($koneksi));
    exit;
}

wajibAksesMenu($koneksi, 'dashboard');

date_default_timezone_set('Asia/Jakarta');
$tanggal_hari_ini = date('Y-m-d');

// Jalankan backup otomatis harian (maksimal 1x per hari, retensi 14 hari)
include_once '../config/backup_helper.php';
jalankanBackupOtomatis($koneksi, 14, false);

// Cek kolom yang tersedia di tabel absensi agar query aman
$kolom_absensi = [];
$q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi");
if ($q_cols) {
    while ($c = mysqli_fetch_assoc($q_cols)) {
        $kolom_absensi[] = $c['Field'];
    }
}
$ada_status_waktu = in_array('status_waktu', $kolom_absensi);
$ada_status_kerja = in_array('status_kerja', $kolom_absensi);

// Filter lingkup unit/bawahan untuk role Pimpinan (Direktur/Wadir = semua, Kabag/Katim = unit & sub-unitnya)
$sql_scope_p = sqlFilterUnitPegawai($koneksi, 'p');

$filter_verif_dash = in_array('status_verif', $kolom_absensi)
    ? " AND NOT (COALESCE(a.status_kerja, a.status, '') IN ('Cuti','Dinas Luar','Dinas Dalam','Izin','Sakit','WFH','WFA') AND a.status_verif IN ('Menunggu','Ditolak'))"
    : "";

// Statistik Ringkas
$q_peg = mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM pegawai p WHERE p.role='pegawai' $sql_scope_p");
$total_pegawai = ($q_peg) ? (int)mysqli_fetch_assoc($q_peg)['total'] : 0;

$q_hadir = mysqli_query($koneksi, "SELECT COUNT(DISTINCT a.id_pegawai) AS total FROM absensi a JOIN pegawai p ON a.id_pegawai=p.id_pegawai WHERE a.tanggal='$tanggal_hari_ini' AND a.status='Hadir' AND (a.jam_masuk IS NOT NULL OR COALESCE(a.status_kerja, '') IN ('Dinas Luar', 'Dinas Dalam')) $sql_scope_p $filter_verif_dash");
$total_hadir = ($q_hadir) ? (int)mysqli_fetch_assoc($q_hadir)['total'] : 0;

$total_telat = 0;
if ($ada_status_waktu) {
    $q_telat = mysqli_query($koneksi, "SELECT COUNT(DISTINCT a.id_pegawai) AS total FROM absensi a JOIN pegawai p ON a.id_pegawai=p.id_pegawai WHERE a.tanggal='$tanggal_hari_ini' AND a.status_waktu='Terlambat' $sql_scope_p $filter_verif_dash");
    if ($q_telat) $total_telat = (int)mysqli_fetch_assoc($q_telat)['total'];
} else {
    $q_telat = mysqli_query($koneksi, "SELECT COUNT(DISTINCT a.id_pegawai) AS total FROM absensi a JOIN pegawai p ON a.id_pegawai=p.id_pegawai WHERE a.tanggal='$tanggal_hari_ini' AND a.status='Terlambat' $sql_scope_p $filter_verif_dash");
    if ($q_telat) $total_telat = (int)mysqli_fetch_assoc($q_telat)['total'];
}

$total_tukar_pending = 0;
$cek_tbl_tukar = mysqli_query($koneksi, "SHOW TABLES LIKE 'pengajuan_tukar_shift'");
if ($cek_tbl_tukar && mysqli_num_rows($cek_tbl_tukar) > 0) {
    $q_tp = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM pengajuan_tukar_shift t INNER JOIN pegawai p ON t.id_pengaju = p.id_pegawai INNER JOIN pegawai p2 ON COALESCE(NULLIF(t.id_pengganti, 0), t.id_rekan) = p2.id_pegawai WHERE t.status IN ('Pending', 'Menunggu')");
    if ($q_tp) $total_tukar_pending = (int)mysqli_fetch_assoc($q_tp)['total'];
}

$total_verif_pending = 0;
$total_verif_wfh_wfa = 0;
if (in_array('status_verif', $kolom_absensi)) {
    $st_wajib_d = "'Cuti', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'Sakit'";
    $q_vp = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM absensi WHERE (status_kerja IN ($st_wajib_d) OR status IN ($st_wajib_d)) AND (keterangan IS NULL OR keterangan NOT LIKE 'Digital Office:%') AND (status_verif IS NULL OR status_verif='' OR status_verif='Menunggu')");
    if ($q_vp) $total_verif_pending = (int)mysqli_fetch_assoc($q_vp)['total'];

    $q_vwfa = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM absensi WHERE status_kerja IN ('WFH', 'WFA') AND (keterangan IS NULL OR keterangan NOT LIKE 'Digital Office:%') AND (status_verif IS NULL OR status_verif='' OR status_verif='Menunggu')");
    if ($q_vwfa) $total_verif_wfh_wfa = (int)mysqli_fetch_assoc($q_vwfa)['total'];
}

$total_sanggah_pending = 0;
$cek_tbl_sg = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_absensi'");
if ($cek_tbl_sg && mysqli_num_rows($cek_tbl_sg) > 0) {
    $q_sp = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM sanggah_absensi WHERE status='Menunggu'");
    if ($q_sp) $total_sanggah_pending = (int)mysqli_fetch_assoc($q_sp)['total'];
}

$total_sg_apel_pending = 0;
$cek_tbl_sga = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_apel_upacara'");
if ($cek_tbl_sga && mysqli_num_rows($cek_tbl_sga) > 0) {
    $q_sap = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM sanggah_apel_upacara WHERE status='Menunggu'");
    if ($q_sap) $total_sg_apel_pending = (int)mysqli_fetch_assoc($q_sap)['total'];
}

$total_anomali_gps = 0;
if (in_array('flag_anomali', $kolom_absensi)) {
    $bln_now_d = date('Y-m');
    $q_anp = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM absensi WHERE tanggal LIKE '$bln_now_d%' AND flag_anomali=1");
    if ($q_anp) $total_anomali_gps = (int)mysqli_fetch_assoc($q_anp)['total'];
}

// Daftar Kehadiran Hari Ini (kecualikan pengajuan Cuti/Dinas/Izin/Sakit/WFH/WFA yang belum disetujui Admin)
$log_hari_ini = mysqli_query($koneksi, "SELECT a.*, p.nip, p.nama, p.tipe_kerja, p.foto_wajah_master, j.nama_jabatan 
                                        FROM absensi a 
                                        JOIN pegawai p ON a.id_pegawai = p.id_pegawai 
                                        LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan 
                                        WHERE a.tanggal = '$tanggal_hari_ini' $sql_scope_p $filter_verif_dash
                                        ORDER BY a.id_absensi DESC LIMIT 20");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard Admin - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
</head>
<body class="bg-light">

<div class="d-flex">
    <?php include 'sidebar.php'; ?>

    <div class="flex-grow-1 p-3 p-md-4" style="min-height: 100vh; min-width: 0;">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
            <div>
                <h4 class="fw-bold mb-0 text-dark">Dashboard Administrator</h4>
                <small class="text-muted">SIAP (Sistem Informasi Administrasi Presensi) Pegawai PKTJ &mdash; <?= date('l, d F Y'); ?></small>
            </div>
            <div class="d-flex flex-wrap gap-2 align-items-center">
                <?php if (getKodeRoleAktif($koneksi) === 'pimpinan'): ?>
                    <span class="badge bg-info text-dark px-3 py-2 rounded-pill">
                        <i class="bi bi-diagram-3 me-1"></i> Lingkup: <?= htmlspecialchars(getNamaUnitDikelola($koneksi)); ?>
                    </span>
                <?php endif; ?>
                <span class="badge bg-primary px-3 py-2 rounded-pill">
                    <i class="bi bi-person-badge me-1"></i> <?= htmlspecialchars($_SESSION['nama'] ?? 'Super Admin'); ?>
                </span>
            </div>
        </div>

        <!-- Kartu Statistik -->
        <div class="row g-3 mb-4">
            <div class="col-6 col-lg-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <div class="text-muted small fw-semibold">Total Pegawai</div>
                                <h3 class="fw-bold mb-0 mt-1"><?= $total_pegawai; ?></h3>
                            </div>
                            <div class="bg-primary bg-opacity-10 text-primary rounded-3 p-2 p-md-3">
                                <i class="bi bi-people-fill fs-4"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-lg-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <div class="text-muted small fw-semibold">Hadir Hari Ini</div>
                                <h3 class="fw-bold text-success mb-0 mt-1"><?= $total_hadir; ?></h3>
                            </div>
                            <div class="bg-success bg-opacity-10 text-success rounded-3 p-2 p-md-3">
                                <i class="bi bi-check-circle-fill fs-4"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-lg-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <div class="text-muted small fw-semibold">Terlambat</div>
                                <h3 class="fw-bold text-warning mb-0 mt-1"><?= $total_telat; ?></h3>
                            </div>
                            <div class="bg-warning bg-opacity-10 text-warning rounded-3 p-2 p-md-3">
                                <i class="bi bi-clock-history fs-4"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-6 col-lg-3">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-body p-3">
                        <div class="d-flex justify-content-between align-items-center gap-2">
                            <div>
                                <div class="text-muted small fw-semibold">Tukar Shift</div>
                                <h3 class="fw-bold text-danger mb-0 mt-1"><?= $total_tukar_pending; ?></h3>
                            </div>
                            <div class="bg-danger bg-opacity-10 text-danger rounded-3 p-2 p-md-3">
                                <i class="bi bi-arrow-left-right fs-4"></i>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Pusat Kendali Tugas & Alur Kerja Admin -->
        <?php
        $ada_antrean_role = (
            bolehAksesMenu($koneksi, 'verifikasi_berkas') ||
            bolehAksesMenu($koneksi, 'verifikasi_wfh_wfa') ||
            bolehAksesMenu($koneksi, 'sanggah_absensi') ||
            bolehAksesMenu($koneksi, 'sanggah_apel') ||
            bolehAksesMenu($koneksi, 'tukar_shift') ||
            bolehAksesMenu($koneksi, 'radar_anomali')
        );
        $pintasan_pantau = [
            ['rekap_absensi', 'rekap_absensi.php', 'Rekap Presensi', 'bi-clipboard-data text-primary'],
            ['rekap_blu', 'rekap_bulanan.php', 'Rekap BLU', 'bi-file-earmark-spreadsheet text-success'],
            ['remunerasi', 'remunerasi.php', 'Remunerasi (SKPK)', 'bi-cash-coin text-warning'],
            ['rekap_apel', 'rekap_apel_upacara.php', 'Apel &amp; Upacara', 'bi-flag text-info'],
            ['statistik_absensi', 'statistik_absensi.php', 'Statistik &amp; Audit', 'bi-bar-chart-line text-primary'],
            ['pengumuman', 'pengumuman.php', 'Pengumuman &amp; Info', 'bi-megaphone text-danger'],
        ];
        $pintasan_tersedia = array_values(array_filter($pintasan_pantau, function ($it) use ($koneksi) {
            return bolehAksesMenu($koneksi, $it[0]);
        }));
        $tautanMenu = function ($kode, $href, $label) use ($koneksi) {
            if (bolehAksesMenu($koneksi, $kode)) {
                return '<a href="' . htmlspecialchars($href) . '" class="fw-semibold text-decoration-none">' . $label . '</a>';
            }
            return '<span class="fw-semibold text-secondary">' . $label . '</span>';
        };
        ?>
        <div class="row g-3 mb-4">
            <?php if ($ada_antrean_role): ?>
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0"><i class="bi bi-bell-fill text-warning me-2"></i>Antrean Perlu Tindakan Admin</h6>
                        <small class="text-muted">Klik untuk langsung memproses</small>
                    </div>
                    <div class="card-body p-3">
                        <div class="row g-2">
                            <?php if (bolehAksesMenu($koneksi, 'verifikasi_berkas')): ?>
                            <div class="col-6 col-md-4">
                                <a href="verifikasi_absensi.php" class="text-decoration-none d-block p-2 rounded-3 border bg-light h-100">
                                    <div class="small text-muted">Verifikasi Berkas</div>
                                    <div class="fw-bold fs-5 <?= $total_verif_pending > 0 ? 'text-danger' : 'text-success'; ?>"><?= $total_verif_pending; ?></div>
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if (bolehAksesMenu($koneksi, 'verifikasi_wfh_wfa')): ?>
                            <div class="col-6 col-md-4">
                                <a href="verifikasi_wfh_wfa.php" class="text-decoration-none d-block p-2 rounded-3 border bg-light h-100">
                                    <div class="small text-muted">Verifikasi WFH / WFA</div>
                                    <div class="fw-bold fs-5 <?= $total_verif_wfh_wfa > 0 ? 'text-danger' : 'text-success'; ?>"><?= $total_verif_wfh_wfa; ?></div>
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if (bolehAksesMenu($koneksi, 'sanggah_absensi')): ?>
                            <div class="col-6 col-md-4">
                                <a href="sanggah_absensi.php" class="text-decoration-none d-block p-2 rounded-3 border bg-light h-100">
                                    <div class="small text-muted">Sanggah Presensi</div>
                                    <div class="fw-bold fs-5 <?= $total_sanggah_pending > 0 ? 'text-warning' : 'text-success'; ?>"><?= $total_sanggah_pending; ?></div>
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if (bolehAksesMenu($koneksi, 'sanggah_apel')): ?>
                            <div class="col-6 col-md-4">
                                <a href="sanggah_apel_upacara.php" class="text-decoration-none d-block p-2 rounded-3 border bg-light h-100">
                                    <div class="small text-muted">Sanggah Apel</div>
                                    <div class="fw-bold fs-5 <?= $total_sg_apel_pending > 0 ? 'text-warning' : 'text-success'; ?>"><?= $total_sg_apel_pending; ?></div>
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if (bolehAksesMenu($koneksi, 'tukar_shift')): ?>
                            <div class="col-6 col-md-4">
                                <a href="tukar_shift.php" class="text-decoration-none d-block p-2 rounded-3 border bg-light h-100">
                                    <div class="small text-muted">Tukar Shift</div>
                                    <div class="fw-bold fs-5 <?= $total_tukar_pending > 0 ? 'text-danger' : 'text-success'; ?>"><?= $total_tukar_pending; ?></div>
                                </a>
                            </div>
                            <?php endif; ?>
                            <?php if (bolehAksesMenu($koneksi, 'radar_anomali')): ?>
                            <div class="col-6 col-md-4">
                                <a href="radar_anomali.php" class="text-decoration-none d-block p-2 rounded-3 border bg-light h-100">
                                    <div class="small text-muted">Anomali GPS (Bln Ini)</div>
                                    <div class="fw-bold fs-5 <?= $total_anomali_gps > 0 ? 'text-danger' : 'text-success'; ?>"><?= $total_anomali_gps; ?></div>
                                </a>
                            </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php elseif (!empty($pintasan_tersedia)): ?>
            <div class="col-lg-7">
                <div class="card border-0 shadow-sm h-100">
                    <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                        <h6 class="fw-bold mb-0"><i class="bi bi-compass-fill text-primary me-2"></i>Akses Cepat Pemantauan</h6>
                        <small class="text-muted">Sesuai hak akses role Anda</small>
                    </div>
                    <div class="card-body p-3">
                        <div class="row g-2">
                            <?php foreach ($pintasan_tersedia as $pt): ?>
                            <div class="col-6 col-md-4">
                                <a href="<?= htmlspecialchars($pt[1]); ?>" class="text-decoration-none d-flex align-items-center gap-2 p-2 rounded-3 border bg-light h-100 text-dark fw-semibold small">
                                    <i class="bi <?= htmlspecialchars($pt[3]); ?> fs-5"></i>
                                    <span><?= $pt[2]; ?></span>
                                </a>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>
            <div class="<?= ($ada_antrean_role || !empty($pintasan_tersedia)) ? 'col-lg-5' : 'col-12'; ?>">
                <div class="card border-0 shadow-sm h-100 border-start border-4 border-primary">
                    <div class="card-header bg-white py-3">
                        <h6 class="fw-bold mb-0"><i class="bi bi-list-check text-primary me-2"></i>Alur Tutup Buku Bulanan</h6>
                    </div>
                    <div class="card-body py-2 px-3 small">
                        <ol class="mb-0 ps-3 lh-lg">
                            <li>Selesaikan <?= $tautanMenu('verifikasi_berkas', 'verifikasi_absensi.php', 'Verifikasi Berkas'); ?>, <?= $tautanMenu('verifikasi_wfh_wfa', 'verifikasi_wfh_wfa.php', 'WFH/WFA'); ?> &amp; <?= $tautanMenu('sanggah_absensi', 'sanggah_absensi.php', 'Sanggah'); ?>.</li>
                            <li>Cek <?= $tautanMenu('rekap_absensi', 'rekap_absensi.php', 'Rekap Presensi'); ?> &amp; <?= $tautanMenu('rekap_blu', 'rekap_bulanan.php', 'Rekap BLU'); ?>.</li>
                            <li>Tinjau <?= $tautanMenu('rekap_apel', 'rekap_apel_upacara.php', 'Apel &amp; Upacara'); ?> + <?= $tautanMenu('input_nilai_kinerja', 'input_nilai_kinerja.php', 'Nilai Kinerja'); ?>.</li>
                            <li>Hitung &amp; Arsipkan <?= $tautanMenu('remunerasi', 'remunerasi.php', 'Remunerasi (SKPK)'); ?>.</li>
                            <li>Cek kesiapan pemeriksaan di <?= $tautanMenu('statistik_absensi', 'statistik_absensi.php', 'Statistik &amp; Audit'); ?>.</li>
                        </ol>
                    </div>
                </div>
            </div>
        </div>

        <!-- Monitoring Kehadiran Hari Ini -->
        <div class="card border-0 shadow-sm">
            <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h6 class="fw-bold mb-0"><i class="bi bi-activity me-2 text-primary"></i>Log Kehadiran Hari Ini (<?= date('d/m/Y'); ?>)</h6>
                <?php if (bolehAksesMenu($koneksi, 'master_absensi')): ?>
                    <a href="master_absensi.php" class="btn btn-sm btn-outline-primary rounded-pill px-3">Kelola Absensi &amp; Shift</a>
                <?php endif; ?>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th class="ps-3">Pegawai</th>
                                <th>Pola Kerja</th>
                                <th>Jam Masuk</th>
                                <th>Jam Pulang</th>
                                <th>Status</th>
                                <th>Keterangan Waktu</th>
                                <th class="text-center">Foto Selfie</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($log_hari_ini && mysqli_num_rows($log_hari_ini) > 0): ?>
                                <?php while ($row = mysqli_fetch_assoc($log_hari_ini)): ?>
                                    <?php
                                        $mode_val = $ada_status_kerja ? ($row['status_kerja'] ?? $row['status']) : ($row['status'] ?? '-');
                                        $wkt_val  = $ada_status_waktu ? ($row['status_waktu'] ?? 'Tepat Waktu') : ($row['status'] ?? 'Hadir');
                                    ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-semibold"><?= htmlspecialchars($row['nama']); ?></div>
                                            <small class="text-muted"><?= htmlspecialchars($row['nip']); ?> &bull; <?= htmlspecialchars($row['nama_jabatan'] ?? '-'); ?></small>
                                        </td>
                                        <td>
                                            <span class="badge <?= (($row['tipe_kerja'] ?? 'Reguler') === 'Shift') ? 'bg-warning text-dark' : 'bg-info text-dark'; ?>">
                                                <?= htmlspecialchars($row['tipe_kerja'] ?? 'Reguler'); ?>
                                            </span>
                                        </td>
                                        <td class="fw-semibold"><?= !empty($row['jam_masuk']) ? substr($row['jam_masuk'], 0, 5) : '-'; ?></td>
                                        <td><?= !empty($row['jam_keluar']) ? substr($row['jam_keluar'], 0, 5) : '<span class="text-muted small">Belum pulang</span>'; ?></td>
                                        <td><span class="badge bg-secondary"><?= htmlspecialchars($mode_val); ?></span></td>
                                        <td>
                                            <?php if ($wkt_val === 'Terlambat'): ?>
                                                <span class="badge bg-danger">Terlambat</span>
                                            <?php else: ?>
                                                <span class="badge bg-success"><?= htmlspecialchars($wkt_val); ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td class="text-center">
                                            <?php
                                            $fm_d  = trim($row['foto_masuk'] ?? '');
                                            $fp_d  = trim($row['foto_pulang'] ?? '');
                                            $fms_d = trim($row['foto_wajah_master'] ?? '');
                                            if ($fm_d !== '' || $fp_d !== ''):
                                                $jf = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                            ?>
                                                <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:12px;"
                                                    onclick='bukaModalFotoAbsen(<?= json_encode($row["nama"] . " (" . date("d/m/Y") . ")", $jf); ?>, <?= json_encode($fms_d, $jf); ?>, <?= json_encode($fm_d, $jf); ?>, <?= json_encode($fp_d, $jf); ?>)'>
                                                    <i class="bi bi-camera me-1"></i>Lihat Foto
                                                </button>
                                            <?php else: ?>
                                                <span class="text-muted small">-</span>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endwhile; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="7" class="text-center text-muted py-4">Belum ada data kehadiran pada tanggal hari ini.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="modalFotoAbsen" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <div class="modal-header bg-primary text-white py-2">
                <h6 class="modal-title fw-bold mb-0" id="judulModalFotoAbsen">Foto Selfie Kehadiran</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-3 text-center" id="isiModalFotoAbsen"></div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function bukaModalFotoAbsen(judul, fMaster, fMasuk, fPulang) {
    document.getElementById('judulModalFotoAbsen').textContent = 'Foto Kehadiran — ' + judul;
    const item = (label, dir, file) => {
        if (!file) return `<div class="col-md-4"><div class="border rounded p-3 bg-light h-100 d-flex flex-column justify-content-center"><div class="small fw-bold text-muted mb-1">${label}</div><span class="text-muted small fst-italic">Tidak ada foto</span></div></div>`;
        const src = '../assets/uploads/' + dir + '/' + encodeURIComponent(file);
        return `<div class="col-md-4"><div class="border rounded p-2 bg-light h-100"><div class="small fw-bold mb-2">${label}</div><a href="${src}" target="_blank"><img src="${src}" class="img-fluid rounded" style="max-height:240px;object-fit:cover;"></a></div></div>`;
    };
    document.getElementById('isiModalFotoAbsen').innerHTML =
        item('Wajah Master', 'wajah_master', fMaster) +
        item('Selfie Masuk', 'absensi', fMasuk) +
        item('Selfie Pulang', 'absensi', fPulang);
    new bootstrap.Modal(document.getElementById('modalFotoAbsen')).show();
}
</script>
</body>
</html>