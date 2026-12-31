<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/apel_upacara_helper.php';

wajibAksesMenu($koneksi, 'sanggah_apel');
$is_super_admin = isSuperAdmin($koneksi);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_super_admin) {
    wajibSuperAdminAksi($koneksi, "sanggah_apel_upacara.php");
}
date_default_timezone_set('Asia/Jakarta');

$set_au        = getPengaturanApelUpacara($koneksi);
$metode_global = $set_au['metode_absen'];

$periode = $_GET['periode'] ?? ($_POST['periode'] ?? date('Y-m'));
if (!preg_match('/^\d{4}-\d{2}$/', $periode)) {
    $periode = date('Y-m');
}
$periode_esc = mysqli_real_escape_string($koneksi, $periode);

$filter_status = $_GET['status'] ?? 'Semua';
if (!in_array($filter_status, ['Semua', 'Menunggu', 'Disetujui', 'Ditolak'], true)) {
    $filter_status = 'Semua';
}

/**
 * Sinkronkan ulang hitungan Apel, Upacara & Potongan pada penilaian_remunerasi_pegawai
 * untuk 1 pegawai pada periode tertentu setelah sanggah diproses.
 */
function sinkronRekapApelPegawaiKeSKPK($koneksi, int $id_pegawai, string $periode_str, string $metode_global): void {
    $per_esc = mysqli_real_escape_string($koneksi, $periode_str);

    // Pastikan tabel penilaian_remunerasi_pegawai tersedia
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

    $q_p = mysqli_query($koneksi, "SELECT is_tugas_belajar FROM pegawai WHERE id_pegawai='$id_pegawai' LIMIT 1");
    $rp  = ($q_p && mysqli_num_rows($q_p) > 0) ? mysqli_fetch_assoc($q_p) : [];
    $is_tubel = ((int)($rp['is_tugas_belajar'] ?? 0) === 1);

    $jad_list = [];
    $q_j = mysqli_query($koneksi, "SELECT * FROM jadwal_apel_upacara WHERE periode='$per_esc' ORDER BY tanggal ASC");
    if ($q_j) {
        while ($rj = mysqli_fetch_assoc($q_j)) {
            $jad_list[] = $rj;
        }
    }

    $ov_map = [];
    $ab_map = [];
    $ls_map = [];
    if (!empty($jad_list)) {
        $ids_j = implode(',', array_column($jad_list, 'id_jadwal'));
        $q_ov = mysqli_query($koneksi, "SELECT * FROM log_apel_upacara_pegawai WHERE id_pegawai='$id_pegawai' AND id_jadwal IN ($ids_j)");
        if ($q_ov) {
            while ($rov = mysqli_fetch_assoc($q_ov)) {
                $ov_map[(int)$rov['id_jadwal']] = $rov;
            }
        }
        $tgl_in = "'" . implode("','", array_unique(array_column($jad_list, 'tanggal'))) . "'";
        $q_ab = mysqli_query($koneksi, "SELECT * FROM absensi WHERE id_pegawai='$id_pegawai' AND tanggal IN ($tgl_in)");
        if ($q_ab) {
            while ($rab = mysqli_fetch_assoc($q_ab)) {
                $ab_map[$rab['tanggal']] = $rab;
            }
        }
        $q_ls1 = @mysqli_query($koneksi, "SELECT tanggal FROM jadwal_shift_pegawai WHERE id_pegawai='$id_pegawai' AND is_libur=1 AND tanggal IN ($tgl_in)");
        if ($q_ls1) { while ($rls1 = mysqli_fetch_assoc($q_ls1)) $ls_map[$rls1['tanggal']] = true; }
        $q_ls2 = @mysqli_query($koneksi, "SELECT tanggal FROM jadwal_libur_shift WHERE id_pegawai='$id_pegawai' AND tanggal IN ($tgl_in)");
        if ($q_ls2) { while ($rls2 = mysqli_fetch_assoc($q_ls2)) $ls_map[$rls2['tanggal']] = true; }
    }

    $absen_apel = 0;
    $absen_upacara = 0;
    foreach ($jad_list as $j) {
        $id_j = (int)$j['id_jadwal'];
        $eval = evaluasiKehadiranApelUpacara($j, $ov_map[$id_j] ?? null, $ab_map[$j['tanggal']] ?? null, $metode_global, $is_tubel, null, isset($ls_map[$j['tanggal']]));
        if ($eval['is_potong']) {
            if ($j['jenis'] === 'Upacara') $absen_upacara++;
            else $absen_apel++;
        }
    }

    include_once '../config/tarif_potongan.php';
    $trf_sg_au = getTarifPotonganP2($koneksi);
    $total_gab = $absen_apel + $absen_upacara;
    $total_pot = $is_tubel ? 0.00 : round(($absen_apel * $trf_sg_au['apel']) + ($absen_upacara * $trf_sg_au['upacara']), 2);

    mysqli_query($koneksi, "INSERT INTO penilaian_remunerasi_pegawai
        (periode, id_pegawai, absen_apel, absen_upacara, absen_apel_upacara, pot_apel_upacara)
        VALUES ('$per_esc', '$id_pegawai', '$absen_apel', '$absen_upacara', '$total_gab', '$total_pot')
        ON DUPLICATE KEY UPDATE
            absen_apel='$absen_apel',
            absen_upacara='$absen_upacara',
            absen_apel_upacara='$total_gab',
            pot_apel_upacara='$total_pot'");
}

// Proses Persetujuan / Penolakan Sanggah Apel & Upacara
if (isset($_POST['aksi_sanggah_au'])) {
    $id_sg_au   = (int)($_POST['id_sanggah_au'] ?? 0);
    $aksi_sg_au = (($_POST['aksi_sanggah_au'] ?? '') === 'Tolak') ? 'Ditolak' : 'Disetujui';
    $cat_adm    = trim($_POST['catatan_admin_au'] ?? '');
    $cat_esc    = mysqli_real_escape_string($koneksi, $cat_adm);
    $adm_nama   = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? 'Admin');

    $q_sg_row = mysqli_query($koneksi, "SELECT s.*, j.periode AS periode_jadwal, j.tanggal AS tanggal_jadwal, j.jenis AS jenis_jadwal
        FROM sanggah_apel_upacara s
        INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
        WHERE s.id_sanggah_au='$id_sg_au' LIMIT 1");

    if ($q_sg_row && $rsg = mysqli_fetch_assoc($q_sg_row)) {
        $id_j_sg  = (int)$rsg['id_jadwal'];
        $id_p_sg  = (int)$rsg['id_pegawai'];
        $per_sg   = $rsg['periode_jadwal'] ?: $periode;
        $jns_au   = $rsg['jenis_jadwal'] ?: 'Apel';
        $tgl_au   = !empty($rsg['tanggal_jadwal']) ? date('d/m/Y', strtotime($rsg['tanggal_jadwal'])) : '';
        $cat_au_t = ($cat_adm !== '') ? " Catatan Admin: {$cat_adm}." : "";
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        if ($aksi_sg_au === 'Disetujui') {
            $st_us_sg = mysqli_real_escape_string($koneksi, $rsg['status_usulan']);
            $fl_sg    = mysqli_real_escape_string($koneksi, $rsg['file_dukung'] ?? '');
            $ket_log  = mysqli_real_escape_string($koneksi, 'Sanggah Disetujui (' . ($rsg['jenis_kendala'] ?? '') . ')');

            mysqli_query($koneksi, "INSERT INTO log_apel_upacara_pegawai
                (id_jadwal, id_pegawai, status_kehadiran, catatan, metode_absen, file_dukung, status_verif)
                VALUES
                ('$id_j_sg', '$id_p_sg', '$st_us_sg', '$ket_log', 'Sanggah', '$fl_sg', 'Disetujui')
                ON DUPLICATE KEY UPDATE
                    status_kehadiran='$st_us_sg',
                    catatan='$ket_log',
                    metode_absen='Sanggah',
                    file_dukung=IF('$fl_sg'!='', '$fl_sg', file_dukung),
                    status_verif='Disetujui'");

            mysqli_query($koneksi, "UPDATE sanggah_apel_upacara SET status='Disetujui', catatan_admin='$cat_esc', diproses_oleh='$adm_nama' WHERE id_sanggah_au='$id_sg_au'");
            sinkronApelPegawaiKeRemunerasi($koneksi, $id_p_sg, $per_sg, $metode_global);
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_p_sg,
                "sg_au_{$id_sg_au}_Disetujui",
                "Sanggah {$jns_au} Disetujui ✓",
                "Pengajuan sanggah {$jns_au} tanggal {$tgl_au} telah disetujui oleh Admin dan otomatis disinkronkan ke Rekap & Remunerasi.{$cat_au_t}",
                'success',
                'apel_upacara.php#sanggah'
            );
            $_SESSION['flash_sukses'] = "Sanggah Apel/Upacara disetujui dan otomatis tersinkron ke Rekap Apel &amp; Upacara serta Remunerasi.";
        } else {
            mysqli_query($koneksi, "UPDATE sanggah_apel_upacara SET status='Ditolak', catatan_admin='$cat_esc', diproses_oleh='$adm_nama' WHERE id_sanggah_au='$id_sg_au'");
            sinkronApelPegawaiKeRemunerasi($koneksi, $id_p_sg, $per_sg, $metode_global);
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_p_sg,
                "sg_au_{$id_sg_au}_Ditolak",
                "Sanggah {$jns_au} Ditolak",
                "Pengajuan sanggah {$jns_au} tanggal {$tgl_au} ditolak oleh Admin.{$cat_au_t}",
                'danger',
                'apel_upacara.php#sanggah'
            );
            $_SESSION['flash_sukses'] = "Pengajuan sanggah Apel/Upacara ditolak dan status rekap telah disinkronkan.";
        }
    }

    header("Location: sanggah_apel_upacara.php?periode=" . urlencode($periode) . "&status=" . urlencode($filter_status));
    exit;
}

// Cek antrean Sanggah Apel & Upacara yang menunggu di seluruh periode (agar sanggah lintas bulan langsung terlihat)
$pending_sg_au_per = [];
$q_pend_sg_all = @mysqli_query($koneksi, "SELECT j.periode, COUNT(*) AS jml
    FROM sanggah_apel_upacara s
    INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai
    INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
    WHERE s.status = 'Menunggu'
    GROUP BY j.periode
    ORDER BY j.periode DESC");
if ($q_pend_sg_all) {
    while ($rpsa = mysqli_fetch_assoc($q_pend_sg_all)) {
        if (!empty($rpsa['periode'])) {
            $pending_sg_au_per[$rpsa['periode']] = (int)$rpsa['jml'];
        }
    }
}
if (!isset($_GET['periode']) && !isset($_POST['periode']) && empty($pending_sg_au_per[$periode]) && !empty($pending_sg_au_per)) {
    $per_first_sg = array_key_first($pending_sg_au_per);
    if (preg_match('/^\d{4}-\d{2}$/', $per_first_sg)) {
        $periode = $per_first_sg;
        $periode_esc = mysqli_real_escape_string($koneksi, $periode);
    }
}

// Ringkasan jumlah sanggah periode terpilih
$cnt_all = 0; $cnt_wait = 0; $cnt_acc = 0; $cnt_rej = 0;
$q_stat = mysqli_query($koneksi, "SELECT s.status
    FROM sanggah_apel_upacara s
    INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai
    INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
    WHERE j.periode = '$periode_esc'");
if ($q_stat) {
    while ($rs = mysqli_fetch_assoc($q_stat)) {
        $cnt_all++;
        if ($rs['status'] === 'Menunggu') $cnt_wait++;
        elseif ($rs['status'] === 'Disetujui') $cnt_acc++;
        elseif ($rs['status'] === 'Ditolak') $cnt_rej++;
    }
}

$where_st = ($filter_status !== 'Semua') ? "AND s.status = '" . mysqli_real_escape_string($koneksi, $filter_status) . "'" : "";
$list_sanggah = [];
$q_list = mysqli_query($koneksi, "SELECT s.*, p.nama AS nama_pegawai, p.nip, j.tanggal, j.jenis, j.keterangan AS ket_jadwal
    FROM sanggah_apel_upacara s
    INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai
    INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal
    WHERE j.periode = '$periode_esc' $where_st
    ORDER BY FIELD(s.status, 'Menunggu', 'Disetujui', 'Ditolak'), s.created_at DESC");
if ($q_list) {
    while ($rl = mysqli_fetch_assoc($q_list)) {
        $list_sanggah[] = $rl;
    }
}

$flash_sukses = $_SESSION['flash_sukses'] ?? '';
$flash_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Sanggah Apel &amp; Upacara - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h4 class="fw-bold mb-1"><i class="bi bi-exclamation-triangle-fill text-warning me-2"></i>Verifikasi Sanggah Apel &amp; Upacara</h4>
                    <small class="text-muted">Setujui atau tolak sanggah kendala/lupa absen Apel &amp; Upacara. Persetujuan otomatis tersinkron ke Rekap &amp; Remunerasi.</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="rekap_apel_upacara.php?periode=<?= urlencode($periode); ?>" class="btn btn-outline-primary btn-sm fw-bold px-3">
                        <i class="bi bi-flag me-1"></i>Buka Rekap Apel &amp; Upacara
                    </a>
                    <a href="remunerasi.php?periode=<?= urlencode($periode); ?>" class="btn btn-primary btn-sm fw-bold px-3">
                        Lihat Hasil di Remunerasi &rarr;
                    </a>
                </div>
            </div>

            <?php if ($flash_sukses !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show"><?= $flash_sukses; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>
            <?php if ($flash_error !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show"><?= $flash_error; ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <?php
            $pend_sg_lain = array_filter($pending_sg_au_per, fn($jml, $per) => $per !== $periode && $jml > 0, ARRAY_FILTER_USE_BOTH);
            if (!empty($pend_sg_lain)): ?>
                <div class="alert alert-warning py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="small">
                        <i class="bi bi-bell-fill text-warning-emphasis me-1"></i>
                        <strong>Ada pengajuan Sanggah Apel &amp; Upacara menunggu verifikasi di periode lain:</strong>
                        <?php foreach ($pend_sg_lain as $per_p => $jml_p): ?>
                            <a href="sanggah_apel_upacara.php?periode=<?= urlencode($per_p); ?>&status=Menunggu" class="btn btn-warning btn-sm py-0 px-2 fw-bold ms-1">
                                <?= htmlspecialchars($per_p); ?> (<?= $jml_p; ?>) &rarr;
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Ringkasan & Filter -->
            <div class="row g-3 mb-4">
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Total Pengajuan</div>
                            <h4 class="fw-bold mb-0 mt-1"><?= $cnt_all; ?></h4>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100 border-start border-4 border-warning">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Menunggu Verifikasi</div>
                            <h4 class="fw-bold text-warning mb-0 mt-1"><?= $cnt_wait; ?></h4>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Disetujui (Sinkron)</div>
                            <h4 class="fw-bold text-success mb-0 mt-1"><?= $cnt_acc; ?></h4>
                        </div>
                    </div>
                </div>
                <div class="col-6 col-md-3">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-body p-3">
                            <div class="text-muted small fw-semibold">Ditolak</div>
                            <h4 class="fw-bold text-danger mb-0 mt-1"><?= $cnt_rej; ?></h4>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="card border-0 shadow-sm mb-3">
                <div class="card-body py-2 px-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <form method="GET" class="d-flex flex-wrap align-items-center gap-2">
                        <label class="small fw-bold mb-0">Periode:</label>
                        <input type="month" name="periode" class="form-control form-control-sm" style="width: 170px;" value="<?= htmlspecialchars($periode); ?>">
                        <input type="hidden" name="status" value="<?= htmlspecialchars($filter_status); ?>">
                        <button type="submit" class="btn btn-primary btn-sm fw-semibold px-3">Tampilkan</button>
                    </form>
                    <div class="btn-group btn-group-sm">
                        <?php foreach (['Semua', 'Menunggu', 'Disetujui', 'Ditolak'] as $st_opt): ?>
                            <a href="sanggah_apel_upacara.php?periode=<?= urlencode($periode); ?>&status=<?= urlencode($st_opt); ?>"
                               class="btn <?= $filter_status === $st_opt ? 'btn-dark fw-bold' : 'btn-outline-secondary'; ?>">
                                <?= $st_opt; ?>
                            </a>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- Tabel Daftar Sanggah Apel & Upacara -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h6 class="fw-bold mb-0">Daftar Pengajuan Sanggah Apel &amp; Upacara (<?= htmlspecialchars($periode); ?>)</h6>
                    <span class="badge bg-light text-dark border"><?= count($list_sanggah); ?> data</span>
                </div>
                <div class="card-body p-0">
                    <?php if (empty($list_sanggah)): ?>
                        <div class="text-center text-muted py-5">
                            <i class="bi bi-inbox fs-1 d-block mb-2 opacity-50"></i>
                            Belum ada pengajuan sanggah Apel &amp; Upacara dengan filter ini.
                        </div>
                    <?php else: ?>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                                <thead class="table-light">
                                    <tr>
                                        <th class="ps-3">Pegawai</th>
                                        <th>Jadwal Kegiatan</th>
                                        <th>Kendala &amp; Alasan</th>
                                        <th>Usulan</th>
                                        <th>Bukti</th>
                                        <th>Status</th>
                                        <th class="text-end pe-3">Aksi Verifikasi</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($list_sanggah as $sga): ?>
                                    <tr>
                                        <td class="ps-3">
                                            <div class="fw-bold"><?= htmlspecialchars($sga['nama_pegawai']); ?></div>
                                            <small class="text-muted"><?= htmlspecialchars($sga['nip']); ?></small>
                                        </td>
                                        <td>
                                            <span class="badge <?= $sga['jenis'] === 'Upacara' ? 'bg-danger' : 'bg-primary'; ?>"><?= htmlspecialchars($sga['jenis']); ?></span>
                                            <div class="fw-semibold mt-1"><?= date('d/m/Y', strtotime($sga['tanggal'])); ?></div>
                                            <?php if (!empty($sga['ket_jadwal'])): ?>
                                                <small class="text-muted"><?= htmlspecialchars($sga['ket_jadwal']); ?></small>
                                            <?php endif; ?>
                                        </td>
                                        <td style="max-width: 280px;">
                                            <strong><?= htmlspecialchars($sga['jenis_kendala']); ?></strong>
                                            <div class="text-muted small"><?= htmlspecialchars($sga['alasan']); ?></div>
                                        </td>
                                        <td><span class="badge bg-info text-dark"><?= htmlspecialchars($sga['status_usulan']); ?></span></td>
                                        <td>
                                            <?php if (!empty($sga['file_dukung'])): ?>
                                                <a href="../uploads/data_dukung/<?= urlencode($sga['file_dukung']); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2">
                                                    <i class="bi bi-file-earmark-text me-1"></i>Lihat
                                                </a>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </td>
                                        <td>
                                            <span class="badge <?= $sga['status'] === 'Disetujui' ? 'bg-success' : ($sga['status'] === 'Ditolak' ? 'bg-danger' : 'bg-warning text-dark'); ?>">
                                                <?= htmlspecialchars($sga['status']); ?>
                                            </span>
                                        </td>
                                        <td class="text-end pe-3">
                                            <?php if ($sga['status'] === 'Menunggu'): ?>
                                                <form method="POST" class="d-inline-flex align-items-center gap-1">
                                                    <input type="hidden" name="periode" value="<?= htmlspecialchars($periode); ?>">
                                                    <input type="hidden" name="id_sanggah_au" value="<?= (int)$sga['id_sanggah_au']; ?>">
                                                    <input type="text" name="catatan_admin_au" class="form-control form-control-sm" style="width: 150px;" placeholder="Catatan admin...">
                                                    <button type="submit" name="aksi_sanggah_au" value="Setujui" class="btn btn-success btn-sm fw-semibold">Setujui</button>
                                                    <button type="submit" name="aksi_sanggah_au" value="Tolak" class="btn btn-outline-danger btn-sm fw-semibold">Tolak</button>
                                                </form>
                                            <?php else: ?>
                                                <small class="text-muted d-block"><?= htmlspecialchars($sga['catatan_admin'] ?: '-'); ?></small>
                                                <small class="text-muted" style="font-size: 11px;">Oleh: <?= htmlspecialchars($sga['diproses_oleh'] ?: 'Admin'); ?></small>
                                            <?php endif; ?>
                                        </td>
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
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
