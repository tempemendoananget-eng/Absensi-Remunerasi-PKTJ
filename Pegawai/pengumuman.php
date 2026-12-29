<?php
session_start();
include '../config/koneksi.php';
include '../config/pengumuman_helper.php';

if (empty($_SESSION['status']) || $_SESSION['status'] !== 'login' || empty($_SESSION['id_pegawai'])) {
    header("Location: ../auth/login.php");
    exit;
}

date_default_timezone_set('Asia/Jakarta');
$id_pegawai = (int)$_SESSION['id_pegawai'];
$pegawai = mysqli_fetch_assoc(mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan WHERE p.id_pegawai='$id_pegawai'"));

$mode_tampil = ($_GET['arsip'] ?? '') === '1' ? 'semua' : 'aktif';
$list_peng   = ambilPengumumanUntukPegawai($koneksi, $pegawai ?: ['id_pegawai' => $id_pegawai], ($mode_tampil === 'aktif'), 0);

// Tandai seluruh pengumuman yang sedang tampil sebagai sudah dibaca (atau pengumuman tertentu yang diklik)
$id_fokus = (int)($_GET['id'] ?? 0);
if ($id_fokus > 0) {
    tandaiPengumumanDibaca($koneksi, $id_fokus, $id_pegawai);
}
foreach ($list_peng as $lp_rd) {
    if ((int)($lp_rd['sudah_dibaca'] ?? 0) === 0) {
        tandaiPengumumanDibaca($koneksi, (int)$lp_rd['id_pengumuman'], $id_pegawai);
    }
}

$map_target = [
    'SEMUA'   => 'Semua Pegawai',
    'PNS'     => 'PNS / CPNS',
    'PPPK'    => 'PPPK',
    'BLU'     => 'BLU / Non-ASN',
    'REGULER' => 'Pegawai Reguler',
    'SHIFT'   => 'Pegawai Shift'
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengumuman &amp; Informasi - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <style>
        body { background-color: #f1f5f9; font-family: 'Segoe UI', system-ui, sans-serif; }
        .card-peng { border: 0; border-radius: 14px; box-shadow: 0 2px 10px rgba(15, 23, 42, 0.06); }
    </style>
</head>
<body>
<?php include 'navbar_pegawai.php'; ?>

<div class="container pb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h5 class="fw-bold mb-0"><i class="bi bi-megaphone-fill text-primary me-2"></i>Pengumuman &amp; Informasi Pegawai</h5>
            <small class="text-muted">Informasi resmi, jadwal kegiatan, dan surat edaran terbaru dari Admin / Pimpinan</small>
        </div>
        <div class="btn-group btn-group-sm">
            <a href="pengumuman.php" class="btn <?= $mode_tampil === 'aktif' ? 'btn-primary fw-bold' : 'btn-outline-primary'; ?>">Aktif Saat Ini</a>
            <a href="pengumuman.php?arsip=1" class="btn <?= $mode_tampil === 'semua' ? 'btn-primary fw-bold' : 'btn-outline-primary'; ?>">Semua Riwayat</a>
        </div>
    </div>

    <?php if (empty($list_peng)): ?>
        <div class="card card-peng">
            <div class="card-body text-center py-5 text-muted">
                <i class="bi bi-megaphone fs-1 d-block mb-2 opacity-50"></i>
                Belum ada pengumuman <?= $mode_tampil === 'aktif' ? 'aktif ' : ''; ?>untuk Anda saat ini.
            </div>
        </div>
    <?php else: ?>
        <div class="row g-3">
            <?php foreach ($list_peng as $p):
                $border_cls = ($p['prioritas'] === 'danger') ? 'border-danger' : (($p['prioritas'] === 'warning') ? 'border-warning' : 'border-primary');
                $badge_cls  = ($p['prioritas'] === 'danger') ? 'bg-danger' : (($p['prioritas'] === 'warning') ? 'bg-warning text-dark' : 'bg-info text-dark');
                $label_prio = ($p['prioritas'] === 'danger') ? 'Mendesak' : (($p['prioritas'] === 'warning') ? 'Penting' : 'Info');
                $is_hl      = ($id_fokus > 0 && $id_fokus === (int)$p['id_pengumuman']);
            ?>
            <div class="col-12" id="peng-<?= (int)$p['id_pengumuman']; ?>">
                <div class="card card-peng border-start border-4 <?= $border_cls; ?> <?= $is_hl ? 'ring shadow' : ''; ?>">
                    <div class="card-body">
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-2">
                            <div>
                                <span class="badge <?= $badge_cls; ?> me-1"><?= $label_prio; ?></span>
                                <?php if ((int)$p['is_pinned'] === 1): ?>
                                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle me-1"><i class="bi bi-pin-angle-fill me-1"></i>Disematkan</span>
                                <?php endif; ?>
                                <span class="badge bg-light text-secondary border"><?= htmlspecialchars($map_target[$p['target_pegawai']] ?? 'Semua Pegawai'); ?></span>
                            </div>
                            <small class="text-muted">
                                <i class="bi bi-calendar3 me-1"></i><?= date('d/m/Y', strtotime($p['tanggal_mulai'])); ?>
                                <?php if (!empty($p['tanggal_selesai'])): ?>
                                    s/d <?= date('d/m/Y', strtotime($p['tanggal_selesai'])); ?>
                                <?php endif; ?>
                            </small>
                        </div>

                        <h6 class="fw-bold text-dark mb-2"><?= htmlspecialchars($p['judul']); ?></h6>
                        <div class="text-secondary small mb-3" style="white-space: pre-line; line-height: 1.6;"><?= htmlspecialchars($p['isi']); ?></div>

                        <?php if (!empty($p['file_lampiran']) || !empty($p['link_lampiran'])): ?>
                            <div class="d-flex flex-wrap gap-2 pt-2 border-top">
                                <?php if (!empty($p['file_lampiran'])): ?>
                                    <a href="../uploads/pengumuman/<?= rawurlencode($p['file_lampiran']); ?>" target="_blank" class="btn btn-outline-primary btn-sm fw-semibold">
                                        <i class="bi bi-file-earmark-arrow-down me-1"></i>Lihat / Unduh Lampiran
                                    </a>
                                <?php endif; ?>
                                <?php if (!empty($p['link_lampiran'])): ?>
                                    <a href="<?= htmlspecialchars($p['link_lampiran']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success btn-sm fw-semibold">
                                        <i class="bi bi-box-arrow-up-right me-1"></i>Buka Tautan Informasi
                                    </a>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>

                        <div class="text-muted mt-2" style="font-size: 11px;">
                            Diterbitkan oleh <?= htmlspecialchars($p['dibuat_oleh'] ?? 'Admin'); ?> &bull; <?= date('d/m/Y H:i', strtotime($p['created_at'])); ?> WIB
                        </div>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>
