<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'verifikasi_berkas');
$is_super_admin = isSuperAdmin($koneksi);
date_default_timezone_set('Asia/Jakarta');

// Pastikan kolom pendukung verifikasi tersedia otomatis di tabel absensi
$kolom_verif_cek = [
    'file_dukung'   => "VARCHAR(255) DEFAULT NULL",
    'status_verif'  => "VARCHAR(30) DEFAULT 'Menunggu'",
    'catatan_verif' => "TEXT DEFAULT NULL"
];
foreach ($kolom_verif_cek as $nk => $tk) {
    $cek_k = mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE '$nk'");
    if ($cek_k and mysqli_num_rows($cek_k) == 0) {
        mysqli_query($koneksi, "ALTER TABLE absensi ADD COLUMN `$nk` $tk");
    }
}

// Proses Aksi Verifikasi (Setujui / Tolak menjadi TK)
if (isset($_POST['proses_verifikasi'])) {
    wajibSuperAdminAksi($koneksi, "verifikasi_absensi.php");
    $id_absen_v  = (int) ($_POST['id_absen'] ?? 0);
    $id_peg_v    = (int) ($_POST['id_pegawai'] ?? 0);
    $tgl_v       = mysqli_real_escape_string($koneksi, $_POST['tanggal'] ?? '');
    $aksi_v      = $_POST['aksi_verif'] ?? '';
    $catatan_v   = mysqli_real_escape_string($koneksi, trim($_POST['catatan_verif'] ?? ''));
    $ret_bulan   = $_POST['ret_bulan'] ?? date('Y-m');
    $ret_filter  = $_POST['ret_filter'] ?? 'Menunggu';

    if ($id_peg_v > 0 and $tgl_v !== '') {
        $q_info_v = mysqli_query($koneksi, "SELECT id_absensi, status_kerja, status FROM absensi WHERE id_pegawai='$id_peg_v' AND tanggal='$tgl_v' LIMIT 1");
        $info_v   = ($q_info_v && mysqli_num_rows($q_info_v) > 0) ? mysqli_fetch_assoc($q_info_v) : [];
        $id_ab_n  = (int)($info_v['id_absensi'] ?? $id_absen_v);
        $jns_v    = trim($info_v['status_kerja'] ?? '') ?: (trim($info_v['status'] ?? '') ?: 'Pengajuan');
        $tgl_fmt  = date('d/m/Y', strtotime($tgl_v));
        $cat_raw  = trim($_POST['catatan_verif'] ?? '');
        $cat_txt  = ($cat_raw !== '') ? " Catatan Admin: {$cat_raw}." : "";
        include_once '../config/notifikasi_pegawai.php';
        siapkanTabelNotifikasiPegawai($koneksi);

        if ($aksi_v === 'setujui') {
            $sql_up = "UPDATE absensi SET status_verif='Disetujui'";
            if ($catatan_v !== '') {
                $sql_up .= ", catatan_verif='$catatan_v'";
            }
            $sql_up .= " WHERE id_pegawai='$id_peg_v' AND tanggal='$tgl_v'";
            mysqli_query($koneksi, $sql_up);
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_peg_v,
                "verif_{$id_ab_n}_Disetujui",
                "Pengajuan {$jns_v} Disetujui ✓",
                "Pengajuan {$jns_v} tanggal {$tgl_fmt} telah disetujui oleh Admin.{$cat_txt}",
                'success',
                'pengajuan.php'
            );
            header("Location: verifikasi_absensi.php?bulan=" . urlencode($ret_bulan) . "&status_verif=" . urlencode($ret_filter) . "&msg=ok_setuju");
            exit;
        } elseif ($aksi_v === 'tolak') {
            // Jika ditolak: hapus dari absensi agar otomatis terhitung TK (potongan 4,5%) di rekap & remunerasi
            mysqli_query($koneksi, "DELETE FROM absensi WHERE id_pegawai='$id_peg_v' AND tanggal='$tgl_v'");
            tambahNotifJikaBelumAda(
                $koneksi,
                $id_peg_v,
                "verif_tolak_{$id_peg_v}_{$tgl_v}_" . date('His'),
                "Pengajuan {$jns_v} Ditolak",
                "Pengajuan {$jns_v} tanggal {$tgl_fmt} ditolak oleh Admin (status menjadi TK).{$cat_txt}",
                'danger',
                'pengajuan.php'
            );
            header("Location: verifikasi_absensi.php?bulan=" . urlencode($ret_bulan) . "&status_verif=" . urlencode($ret_filter) . "&msg=ok_tolak");
            exit;
        }
    }
}

$bulan       = $_GET['bulan'] ?? date('Y-m');
$bulan_safe  = mysqli_real_escape_string($koneksi, $bulan);
$filter_st   = $_GET['status_verif'] ?? 'Menunggu';
$filter_safe = mysqli_real_escape_string($koneksi, $filter_st);

$status_wajib_list = "'Cuti', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'Sakit'";

// Pastikan data hasil Import Digital Office tidak terbawa ke antrean verifikasi berkas
mysqli_query($koneksi, "UPDATE absensi SET status_verif='Disetujui' WHERE keterangan LIKE 'Digital Office:%' AND (status_verif IS NULL OR status_verif = '' OR status_verif = 'Menunggu')");

$sql_scope_vf = sqlFilterUnitPegawai($koneksi, 'p');

// Cek antrean Cuti/Dinas/Izin/Sakit yang menunggu di seluruh bulan
$pending_vf_bulan_lain = [];
$q_pend_all_vf = mysqli_query($koneksi, "SELECT LEFT(a.tanggal, 7) AS bln, COUNT(*) AS jml
    FROM absensi a
    INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
    WHERE (a.status_kerja IN ($status_wajib_list) OR a.status IN ($status_wajib_list))
      AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%')
      AND (a.status_verif IS NULL OR a.status_verif = '' OR a.status_verif = 'Menunggu')
      $sql_scope_vf
    GROUP BY LEFT(a.tanggal, 7)
    ORDER BY bln DESC");
if ($q_pend_all_vf) {
    while ($rpv = mysqli_fetch_assoc($q_pend_all_vf)) {
        if (!empty($rpv['bln'])) {
            $pending_vf_bulan_lain[$rpv['bln']] = (int)$rpv['jml'];
        }
    }
}
if (!isset($_GET['bulan']) && empty($pending_vf_bulan_lain[$bulan]) && !empty($pending_vf_bulan_lain)) {
    $bln_vf_first = array_key_first($pending_vf_bulan_lain);
    if (preg_match('/^\d{4}-\d{2}$/', $bln_vf_first)) {
        $bulan = $bln_vf_first;
        $bulan_safe = mysqli_real_escape_string($koneksi, $bulan);
    }
}

// Hitung ringkasan antrean bulan terpilih
$cnt_menunggu = 0; $cnt_disetujui = 0; $cnt_tanpa_berkas = 0;
$q_stat = mysqli_query($koneksi, "SELECT a.status_verif, a.file_dukung FROM absensi a
    INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
    WHERE a.tanggal LIKE '$bulan_safe%' 
    AND (a.status_kerja IN ($status_wajib_list) OR a.status IN ($status_wajib_list))
    AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%') $sql_scope_vf");
if ($q_stat) {
    while ($rs = mysqli_fetch_assoc($q_stat)) {
        $sv = !empty($rs['status_verif']) ? $rs['status_verif'] : 'Menunggu';
        if ($sv === 'Disetujui') $cnt_disetujui++;
        else $cnt_menunggu++;

        if (trim($rs['file_dukung'] ?? '') === '') {
            $cnt_tanpa_berkas++;
        }
    }
}

// Query daftar pengajuan sesuai filter
$where_verif = "WHERE a.tanggal LIKE '$bulan_safe%' AND (a.status_kerja IN ($status_wajib_list) OR a.status IN ($status_wajib_list)) AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%') $sql_scope_vf";
if ($filter_st === 'Menunggu') {
    $where_verif .= " AND (a.status_verif IS NULL OR a.status_verif = '' OR a.status_verif = 'Menunggu')";
} elseif ($filter_st === 'Disetujui') {
    $where_verif .= " AND a.status_verif = 'Disetujui'";
} elseif ($filter_st === 'TanpaBerkas') {
    $where_verif .= " AND (a.file_dukung IS NULL OR a.file_dukung = '')";
}

$q_pengajuan = mysqli_query($koneksi, "SELECT a.*, p.nama, p.nip, j.nama_jabatan 
    FROM absensi a 
    INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai 
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan 
    $where_verif 
    ORDER BY a.tanggal DESC, p.nama ASC");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Verifikasi Cuti, Dinas, Izin &amp; Sakit - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>
        body { background-color: #f4f6f9; font-family: Arial, sans-serif; }
        .preview-frame { width: 100%; height: 420px; border: 1px solid #dee2e6; border-radius: 6px; background: #f8fafc; }
    </style>
</head>
<body>
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                <div>
                    <h4 class="fw-bold mb-0">Verifikasi Cuti, Dinas, Izin &amp; Sakit</h4>
                    <small class="text-muted">Pemeriksaan dokumen lampiran Cuti, Dinas Luar, Dinas Dalam, Izin, dan Sakit (<a href="verifikasi_wfh_wfa.php?bulan=<?= urlencode($bulan); ?>">Verifikasi WFH/WFA di menu terpisah &rarr;</a>)</small>
                </div>
                <div class="d-flex gap-2">
                    <a href="rekap_absensi.php?bulan=<?= urlencode($bulan); ?>" class="btn btn-outline-primary btn-sm fw-semibold">Lihat Rekap Bulanan</a>
                </div>
            </div>

            <?php if (isset($_GET['msg']) and $_GET['msg'] === 'ok_setuju') { ?>
                <div class="alert alert-success alert-dismissible fade show py-2" role="alert">
                    ✓ Pengajuan absensi dan berkas data dukung berhasil <b>Disetujui</b>.
                    <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
                </div>
            <?php } elseif (isset($_GET['msg']) and $_GET['msg'] === 'ok_tolak') { ?>
                <div class="alert alert-warning alert-dismissible fade show py-2" role="alert">
                    ⚠ Pengajuan <b>Ditolak</b>. Status kehadiran pegawai pada tanggal tersebut otomatis diubah menjadi <b>TK (Tanpa Keterangan)</b>.
                    <button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button>
                </div>
            <?php } ?>

            <?php
            $pend_vf_lain = array_filter($pending_vf_bulan_lain, fn($jml, $bln) => $bln !== $bulan && $jml > 0, ARRAY_FILTER_USE_BOTH);
            if (!empty($pend_vf_lain)) { ?>
                <div class="alert alert-warning py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div class="small">
                        <i class="bi bi-bell-fill text-warning-emphasis me-1"></i>
                        <strong>Ada pengajuan Cuti/Dinas/Izin/Sakit menunggu verifikasi di bulan lain:</strong>
                        <?php foreach ($pend_vf_lain as $bln_vp => $jml_vp) { ?>
                            <a href="verifikasi_absensi.php?bulan=<?= urlencode($bln_vp); ?>&status_verif=Menunggu" class="btn btn-warning btn-sm py-0 px-2 fw-bold ms-1">
                                <?= htmlspecialchars($bln_vp); ?> (<?= $jml_vp; ?>) &rarr;
                            </a>
                        <?php } ?>
                    </div>
                </div>
            <?php } ?>

            <!-- Ringkasan Antrean Verifikasi -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-warning h-100">
                        <div class="card-body">
                            <div class="text-muted small fw-semibold">Menunggu Verifikasi</div>
                            <h3 class="fw-bold text-warning mb-0 mt-1"><?= $cnt_menunggu; ?> <span class="fs-6 fw-normal text-muted">Pengajuan</span></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-success h-100">
                        <div class="card-body">
                            <div class="text-muted small fw-semibold">Sudah Disetujui</div>
                            <h3 class="fw-bold text-success mb-0 mt-1"><?= $cnt_disetujui; ?> <span class="fs-6 fw-normal text-muted">Pengajuan</span></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-danger h-100">
                        <div class="card-body">
                            <div class="text-muted small fw-semibold">Belum Lampirkan Berkas</div>
                            <h3 class="fw-bold text-danger mb-0 mt-1"><?= $cnt_tanpa_berkas; ?> <span class="fs-6 fw-normal text-muted">Pengajuan</span></h3>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Filter Pencarian -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-body">
                    <form method="GET" class="row g-3 align-items-end">
                        <div class="col-md-4">
                            <label class="form-label small fw-bold">Periode Bulan</label>
                            <input type="month" name="bulan" class="form-control form-control-sm" value="<?= htmlspecialchars($bulan); ?>">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label small fw-bold">Filter Status Verifikasi</label>
                            <select name="status_verif" class="form-select form-select-sm">
                                <option value="Menunggu" <?= $filter_st === 'Menunggu' ? 'selected' : ''; ?>>Menunggu Verifikasi (<?= $cnt_menunggu; ?>)</option>
                                <option value="Disetujui" <?= $filter_st === 'Disetujui' ? 'selected' : ''; ?>>Sudah Disetujui (<?= $cnt_disetujui; ?>)</option>
                                <option value="TanpaBerkas" <?= $filter_st === 'TanpaBerkas' ? 'selected' : ''; ?>>Tanpa Berkas Lampiran (<?= $cnt_tanpa_berkas; ?>)</option>
                                <option value="Semua" <?= $filter_st === 'Semua' ? 'selected' : ''; ?>>Tampilkan Semua Pengajuan</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <button type="submit" class="btn btn-primary btn-sm w-100 fw-bold">Filter Data</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Tabel Daftar Verifikasi -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold py-3">
                    Daftar Pengajuan Kehadiran &amp; Data Dukung
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive table-scroll-sticky">
                        <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                            <thead class="table-light">
                                <tr>
                                    <th class="text-center" style="width:45px;">No</th>
                                    <th style="width:110px;">Tanggal</th>
                                    <th>Nama Pegawai / NIP</th>
                                    <th class="text-center">Jenis Pengajuan</th>
                                    <th>Keterangan Pegawai</th>
                                    <th class="text-center">Berkas Data Dukung</th>
                                    <th class="text-center">Status Verifikasi</th>
                                    <?php if ($is_super_admin) { ?><th class="text-center" style="width:140px;">Tindakan</th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                            <?php
                            if ($q_pengajuan and mysqli_num_rows($q_pengajuan) > 0) {
                                $no = 1;
                                while ($row = mysqli_fetch_assoc($q_pengajuan)) {
                                    $st_jenis  = !empty($row['status_kerja']) ? $row['status_kerja'] : $row['status'];
                                    $st_verif  = !empty($row['status_verif']) ? $row['status_verif'] : 'Menunggu';
                                    $file_dk   = trim($row['file_dukung'] ?? '');
                                    $ket_peg   = trim($row['keterangan'] ?? '') !== '' ? htmlspecialchars($row['keterangan']) : '-';
                                    $cat_admin = trim($row['catatan_verif'] ?? '');

                                    $badge_j = 'bg-primary';
                                    if ($st_jenis === 'Dinas Luar') $badge_j = 'bg-info text-dark';
                                    elseif ($st_jenis === 'Dinas Dalam') $badge_j = 'bg-warning text-dark';
                                    elseif (in_array($st_jenis, ['Cuti', 'Sakit', 'Izin'])) $badge_j = 'bg-secondary';

                                    $badge_v = ($st_verif === 'Disetujui')
                                        ? '<span class="badge bg-success">✓ Disetujui</span>'
                                        : '<span class="badge bg-warning text-dark">⏳ Menunggu</span>';

                                    $js_flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                    $js_verif = sprintf(
                                        "%d, %d, %s, %s, %s, %s, %s, %s",
                                        (int)($row['id_absen'] ?? 0),
                                        (int)$row['id_pegawai'],
                                        json_encode($row['nama'] . ' (' . $row['nip'] . ')', $js_flags),
                                        json_encode($row['tanggal'], $js_flags),
                                        json_encode($st_jenis, $js_flags),
                                        json_encode($row['keterangan'] ?? '', $js_flags),
                                        json_encode($file_dk, $js_flags),
                                        json_encode($cat_admin, $js_flags)
                                    );
                            ?>
                                <tr>
                                    <td class="text-center"><?= $no++; ?></td>
                                    <td class="text-center fw-semibold"><?= date('d/m/Y', strtotime($row['tanggal'])); ?></td>
                                    <td>
                                        <div class="fw-bold"><?= htmlspecialchars($row['nama']); ?></div>
                                        <small class="text-muted"><?= htmlspecialchars($row['nip']); ?> — <?= htmlspecialchars($row['nama_jabatan'] ?? '-'); ?></small>
                                    </td>
                                    <td class="text-center"><span class="badge <?= $badge_j; ?>"><?= htmlspecialchars($st_jenis); ?></span></td>
                                    <td>
                                        <?= $ket_peg; ?>
                                        <?php
                                        $lat_v = (float)($row['lat_absen'] ?? 0);
                                        $lng_v = (float)($row['lng_absen'] ?? 0);
                                        if ($lat_v != 0 && $lng_v != 0) {
                                            $url_map_v = "https://www.google.com/maps?q=" . rawurlencode($lat_v . "," . $lng_v);
                                        ?>
                                            <div class="mt-1">
                                                <a href="<?= htmlspecialchars($url_map_v); ?>" target="_blank" class="badge bg-info-subtle text-info-emphasis border border-info-subtle text-decoration-none">
                                                    📍 Cek Lokasi Peta (<?= number_format($lat_v, 5); ?>, <?= number_format($lng_v, 5); ?>)
                                                </a>
                                                <?php if (!empty($row['ip_absen'])) { ?>
                                                    <span class="badge bg-light text-muted border ms-1">IP: <?= htmlspecialchars($row['ip_absen']); ?></span>
                                                <?php } ?>
                                            </div>
                                        <?php } ?>
                                        <?php if ($cat_admin !== '') { ?>
                                            <div class="small text-success mt-1"><i>Catatan Admin: <?= htmlspecialchars($cat_admin); ?></i></div>
                                        <?php } ?>
                                    </td>
                                    <td class="text-center">
                                        <?php if ($file_dk !== '' && file_exists("../uploads/data_dukung/" . $file_dk)) { ?>
                                            <a href="../uploads/data_dukung/<?= rawurlencode($file_dk); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:12px;">
                                                📎 Buka File
                                            </a>
                                        <?php } elseif ($file_dk !== '') { ?>
                                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle" title="<?= htmlspecialchars($file_dk); ?>">File Belum di Server</span>
                                        <?php } else { ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Tidak Ada Berkas</span>
                                        <?php } ?>
                                    </td>
                                    <td class="text-center"><?= $badge_v; ?></td>
                                    <?php if ($is_super_admin) { ?>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-primary btn-sm fw-semibold px-3" style="font-size:12px;" onclick='bukaModalVerif(<?= $js_verif; ?>)'>
                                            Periksa
                                        </button>
                                    </td>
                                    <?php } ?>
                                </tr>
                            <?php
                                }
                            } else {
                                echo "<tr><td colspan='" . ($is_super_admin ? 8 : 7) . "' class='text-center py-4 text-muted'>Tidak ada data pengajuan pada filter dan bulan ini.</td></tr>";
                            }
                            ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Modal Pratinjau & Keputusan Verifikasi -->
<div class="modal fade" id="modalVerifikasi" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold">Pemeriksaan &amp; Verifikasi Data Dukung</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id_absen" id="v_id_absen">
                    <input type="hidden" name="id_pegawai" id="v_id_pegawai">
                    <input type="hidden" name="tanggal" id="v_tanggal">
                    <input type="hidden" name="ret_bulan" value="<?= htmlspecialchars($bulan); ?>">
                    <input type="hidden" name="ret_filter" value="<?= htmlspecialchars($filter_st); ?>">

                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold text-muted mb-0">Pegawai</label>
                            <div id="v_nama_peg" class="fw-bold"></div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold text-muted mb-0">Tanggal</label>
                            <div id="v_tgl_teks" class="fw-bold"></div>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold text-muted mb-0">Jenis Pengajuan</label>
                            <div><span id="v_jenis_badge" class="badge bg-primary"></span></div>
                        </div>
                    </div>

                    <div class="mb-3 p-2 bg-light rounded border">
                        <span class="small fw-bold text-muted">Keterangan Pegawai:</span>
                        <div id="v_ket_peg" class="small mt-1"></div>
                    </div>

                    <!-- Area Pratinjau Berkas -->
                    <div class="mb-3">
                        <div class="d-flex justify-content-between align-items-center mb-1">
                            <label class="form-label small fw-bold mb-0">Pratinjau Dokumen Lampiran</label>
                            <a id="v_link_tab" href="#" target="_blank" class="btn btn-outline-secondary btn-sm py-0 px-2 d-none" style="font-size:11px;">Buka di Tab Baru ↗</a>
                        </div>
                        <div id="v_preview_kosong" class="alert alert-danger py-2 small d-none">
                            ✗ Pegawai tidak melampirkan berkas data dukung pada pengajuan ini.
                        </div>
                        <iframe id="v_preview_frame" class="preview-frame d-none" src=""></iframe>
                    </div>

                    <div class="mb-2">
                        <label class="form-label small fw-bold">Catatan Verifikator (Opsional)</label>
                        <input type="text" name="catatan_verif" id="v_catatan" class="form-control form-control-sm" placeholder="Contoh: Surat tugas valid / Berkas sesuai...">
                    </div>
                </div>
                <div class="modal-footer justify-content-between">
                    <button type="button" class="btn btn-secondary btn-sm" data-bs-dismiss="modal">Tutup</button>
                    <div class="d-flex gap-2">
                        <button type="submit" name="proses_verifikasi" value="1" onclick="document.getElementById('v_aksi').value='tolak'; return confirm('Tolak pengajuan ini? Status pegawai pada tanggal tersebut akan langsung diubah menjadi TK (Tanpa Keterangan).');" class="btn btn-danger btn-sm fw-bold px-3">
                            ✗ Tolak (Jadikan TK)
                        </button>
                        <button type="submit" name="proses_verifikasi" value="1" onclick="document.getElementById('v_aksi').value='setujui';" class="btn btn-success btn-sm fw-bold px-4">
                            ✓ Setujui Berkas
                        </button>
                    </div>
                    <input type="hidden" name="aksi_verif" id="v_aksi" value="setujui">
                </div>
            </form>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function bukaModalVerif(idAbs, idPeg, namaPeg, tgl, jenis, ket, fileDukung, catatan) {
    document.getElementById('v_id_absen').value = idAbs;
    document.getElementById('v_id_pegawai').value = idPeg;
    document.getElementById('v_tanggal').value = tgl;
    document.getElementById('v_nama_peg').textContent = namaPeg;
    document.getElementById('v_tgl_teks').textContent = tgl;
    document.getElementById('v_jenis_badge').textContent = jenis;
    document.getElementById('v_ket_peg').textContent = ket && ket.trim() !== '' ? ket : '-';
    document.getElementById('v_catatan').value = catatan || '';

    const frame = document.getElementById('v_preview_frame');
    const kosong = document.getElementById('v_preview_kosong');
    const linkTab = document.getElementById('v_link_tab');

    if (fileDukung && fileDukung.trim() !== '') {
        const fileUrl = '../uploads/data_dukung/' + encodeURIComponent(fileDukung.trim());
        frame.src = fileUrl;
        frame.classList.remove('d-none');
        linkTab.href = fileUrl;
        linkTab.classList.remove('d-none');
        kosong.classList.add('d-none');
    } else {
        frame.src = '';
        frame.classList.add('d-none');
        linkTab.classList.add('d-none');
        kosong.classList.remove('d-none');
    }

    new bootstrap.Modal(document.getElementById('modalVerifikasi')).show();
}
</script>
</body>
</html>