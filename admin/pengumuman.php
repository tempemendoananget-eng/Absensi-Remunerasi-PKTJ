<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/pengumuman_helper.php';

wajibAksesMenu($koneksi, 'pengumuman');
$is_super_admin = isSuperAdmin($koneksi);
date_default_timezone_set('Asia/Jakarta');
siapkanTabelPengumuman($koneksi);

$warna_bg = '#f4f6f9';
$q_set_bg = @mysqli_query($koneksi, "SELECT warna_latar FROM pengaturan WHERE id=1");
if ($q_set_bg && $r_bg = mysqli_fetch_assoc($q_set_bg)) {
    if (!empty($r_bg['warna_latar'])) $warna_bg = $r_bg['warna_latar'];
}

$dir_lampiran = dirname(__DIR__) . '/uploads/pengumuman';
if (!is_dir($dir_lampiran)) {
    @mkdir($dir_lampiran, 0755, true);
}
if (!file_exists($dir_lampiran . '/.htaccess')) {
    @file_put_contents($dir_lampiran . '/.htaccess', "Options -Indexes\n<FilesMatch \"\\.(php|php3|php4|php5|php7|php8|phtml|phar|pl|py|jsp|asp|sh|cgi)$\">\n    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n    <IfModule !mod_authz_core.c>\n        Order allow,deny\n        Deny from all\n    </IfModule>\n</FilesMatch>\n");
}
if (!file_exists($dir_lampiran . '/index.html')) {
    @file_put_contents($dir_lampiran . '/index.html', '');
}

// Proses Simpan (Tambah / Edit) Pengumuman
if (isset($_POST['simpan_pengumuman'])) {
    wajibSuperAdminAksi($koneksi, "pengumuman.php");

    $id_edit  = (int)($_POST['id_pengumuman'] ?? 0);
    $judul    = trim($_POST['judul'] ?? '');
    $isi      = trim($_POST['isi'] ?? '');
    $prio     = in_array($_POST['prioritas'] ?? 'info', ['info', 'warning', 'danger'], true) ? $_POST['prioritas'] : 'info';
    $target   = in_array($_POST['target_pegawai'] ?? 'SEMUA', ['SEMUA', 'PNS', 'PPPK', 'BLU', 'REGULER', 'SHIFT'], true) ? $_POST['target_pegawai'] : 'SEMUA';
    $tgl_m    = trim($_POST['tanggal_mulai'] ?? date('Y-m-d'));
    $tgl_s    = trim($_POST['tanggal_selesai'] ?? '');
    $is_pin   = isset($_POST['is_pinned']) ? 1 : 0;
    $is_akt   = isset($_POST['is_aktif']) ? 1 : 0;
    $link_ext = trim($_POST['link_lampiran'] ?? '');
    $kirim_nf = isset($_POST['kirim_notif']) ? 1 : 0;

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_m)) $tgl_m = date('Y-m-d');
    if ($tgl_s !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl_s)) $tgl_s = '';
    if ($link_ext !== '') {
        $scheme_ext = strtolower((string)(parse_url($link_ext, PHP_URL_SCHEME) ?? ''));
        if (!filter_var($link_ext, FILTER_VALIDATE_URL) || !in_array($scheme_ext, ['http', 'https'], true)) {
            $_SESSION['flash_error'] = "Tautan eksternal harus berupa URL resmi yang valid (diawali https:// atau http://).";
            header("Location: pengumuman.php");
            exit;
        }
    }

    if ($judul === '' || $isi === '') {
        $_SESSION['flash_error'] = "Judul dan isi pengumuman wajib diisi.";
        header("Location: pengumuman.php");
        exit;
    }

    // Ambil nama file lama jika sedang edit
    $file_lamp = '';
    if ($id_edit > 0) {
        $q_old = mysqli_query($koneksi, "SELECT file_lampiran FROM pengumuman_pegawai WHERE id_pengumuman='$id_edit' LIMIT 1");
        if ($q_old && $ro = mysqli_fetch_assoc($q_old)) {
            $file_lamp = trim($ro['file_lampiran'] ?? '');
        }
        if (isset($_POST['hapus_lampiran_lama']) && $file_lamp !== '') {
            @unlink($dir_lampiran . '/' . $file_lamp);
            $file_lamp = '';
        }
    }

    // Upload lampiran baru jika ada
    if (!empty($_FILES['file_lampiran']['tmp_name']) && ($_FILES['file_lampiran']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['file_lampiran']['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['pdf', 'jpg', 'jpeg', 'png'], true)) {
            $_SESSION['flash_error'] = "Lampiran harus berformat PDF, JPG, JPEG, atau PNG.";
            header("Location: pengumuman.php");
            exit;
        }
        if ((int)$_FILES['file_lampiran']['size'] > 5 * 1024 * 1024) {
            $_SESSION['flash_error'] = "Ukuran file lampiran maksimal 5 MB.";
            header("Location: pengumuman.php");
            exit;
        }
        $tmp_lamp = $_FILES['file_lampiran']['tmp_name'];
        $konten_valid = true;
        if (function_exists('finfo_open')) {
            $fi = @finfo_open(FILEINFO_MIME_TYPE);
            $mime_l = $fi ? (string)@finfo_file($fi, $tmp_lamp) : '';
            if ($fi) @finfo_close($fi);
            $mime_ok = [
                'pdf'  => ['application/pdf'],
                'jpg'  => ['image/jpeg', 'image/pjpeg'],
                'jpeg' => ['image/jpeg', 'image/pjpeg'],
                'png'  => ['image/png'],
            ];
            if ($mime_l !== '' && isset($mime_ok[$ext]) && !in_array($mime_l, $mime_ok[$ext], true)) {
                $konten_valid = false;
            }
        }
        if ($konten_valid) {
            if ($ext === 'pdf') {
                $fh_pdf = @fopen($tmp_lamp, 'rb');
                $hdr_pdf = $fh_pdf ? (string)@fread($fh_pdf, 5) : '';
                if ($fh_pdf) @fclose($fh_pdf);
                if ($hdr_pdf !== '%PDF-') $konten_valid = false;
            } else {
                $img_inf = @getimagesize($tmp_lamp);
                if ($img_inf === false || !in_array((int)($img_inf[2] ?? 0), [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
                    $konten_valid = false;
                }
            }
        }
        if (!$konten_valid) {
            $_SESSION['flash_error'] = "Isi berkas lampiran tidak valid atau tidak sesuai dengan format PDF/Gambar asli.";
            header("Location: pengumuman.php");
            exit;
        }
        $nama_baru = 'peng_' . date('Ymd_His') . '_' . rand(100, 999) . '.' . $ext;
        if (@move_uploaded_file($_FILES['file_lampiran']['tmp_name'], $dir_lampiran . '/' . $nama_baru)) {
            @chmod($dir_lampiran . '/' . $nama_baru, 0644);
            if ($file_lamp !== '' && file_exists($dir_lampiran . '/' . $file_lamp)) {
                @unlink($dir_lampiran . '/' . $file_lamp);
            }
            $file_lamp = $nama_baru;
        }
    }

    $judul_e = mysqli_real_escape_string($koneksi, $judul);
    $isi_e   = mysqli_real_escape_string($koneksi, $isi);
    $tgl_s_sql = ($tgl_s !== '') ? "'" . mysqli_real_escape_string($koneksi, $tgl_s) . "'" : "NULL";
    $file_sql  = ($file_lamp !== '') ? "'" . mysqli_real_escape_string($koneksi, $file_lamp) . "'" : "NULL";
    $link_sql  = ($link_ext !== '') ? "'" . mysqli_real_escape_string($koneksi, $link_ext) . "'" : "NULL";
    $oleh_e    = mysqli_real_escape_string($koneksi, $_SESSION['nama'] ?? 'Super Admin');

    if ($id_edit > 0) {
        mysqli_query($koneksi, "UPDATE pengumuman_pegawai SET
            judul='$judul_e', isi='$isi_e', prioritas='$prio', target_pegawai='$target',
            tanggal_mulai='$tgl_m', tanggal_selesai=$tgl_s_sql, is_pinned='$is_pin', is_aktif='$is_akt',
            file_lampiran=$file_sql, link_lampiran=$link_sql
            WHERE id_pengumuman='$id_edit'");
        if ($kirim_nf && $is_akt) {
            kirimNotifPengumuman($koneksi, $id_edit, $judul, $isi, $prio, $target);
        }
        $_SESSION['flash_sukses'] = "Pengumuman berhasil diperbarui.";
    } else {
        mysqli_query($koneksi, "INSERT INTO pengumuman_pegawai
            (judul, isi, prioritas, target_pegawai, tanggal_mulai, tanggal_selesai, is_pinned, is_aktif, file_lampiran, link_lampiran, dibuat_oleh)
            VALUES ('$judul_e', '$isi_e', '$prio', '$target', '$tgl_m', $tgl_s_sql, '$is_pin', '$is_akt', $file_sql, $link_sql, '$oleh_e')");
        $id_baru = (int)mysqli_insert_id($koneksi);
        $info_nf = '';
        if ($id_baru > 0 && $kirim_nf && $is_akt) {
            $jml_nf = kirimNotifPengumuman($koneksi, $id_baru, $judul, $isi, $prio, $target);
            $info_nf = " Notifikasi lonceng dikirim ke <b>{$jml_nf} pegawai</b>.";
        }
        $_SESSION['flash_sukses'] = "Pengumuman baru berhasil dipublikasikan." . $info_nf;
    }

    header("Location: pengumuman.php");
    exit;
}

// Aksi Cepat (Toggle Aktif / Toggle Pin / Hapus)
if (isset($_POST['aksi_pengumuman'])) {
    wajibSuperAdminAksi($koneksi, "pengumuman.php");
    $id_p = (int)($_POST['id_pengumuman'] ?? 0);
    $aksi = $_POST['aksi_pengumuman'];
    if ($id_p > 0) {
        if ($aksi === 'toggle_aktif') {
            mysqli_query($koneksi, "UPDATE pengumuman_pegawai SET is_aktif = IF(is_aktif=1, 0, 1) WHERE id_pengumuman='$id_p'");
            $_SESSION['flash_sukses'] = "Status tayang pengumuman diperbarui.";
        } elseif ($aksi === 'toggle_pin') {
            mysqli_query($koneksi, "UPDATE pengumuman_pegawai SET is_pinned = IF(is_pinned=1, 0, 1) WHERE id_pengumuman='$id_p'");
            $_SESSION['flash_sukses'] = "Status sematan (Pin) pengumuman diperbarui.";
        } elseif ($aksi === 'hapus') {
            $q_f = mysqli_query($koneksi, "SELECT file_lampiran FROM pengumuman_pegawai WHERE id_pengumuman='$id_p' LIMIT 1");
            if ($q_f && $rf = mysqli_fetch_assoc($q_f)) {
                if (!empty($rf['file_lampiran'])) @unlink($dir_lampiran . '/' . $rf['file_lampiran']);
            }
            mysqli_query($koneksi, "DELETE FROM pengumuman_dibaca WHERE id_pengumuman='$id_p'");
            mysqli_query($koneksi, "DELETE FROM pengumuman_pegawai WHERE id_pengumuman='$id_p'");
            $_SESSION['flash_sukses'] = "Pengumuman telah dihapus.";
        }
    }
    header("Location: pengumuman.php");
    exit;
}

// Ambil seluruh daftar pengumuman beserta jumlah pembaca
$list_peng = [];
$q_list = mysqli_query($koneksi, "SELECT p.*, (SELECT COUNT(*) FROM pengumuman_dibaca d WHERE d.id_pengumuman = p.id_pengumuman) AS jml_baca
    FROM pengumuman_pegawai p
    ORDER BY p.is_pinned DESC, p.created_at DESC");
if ($q_list) {
    while ($r = mysqli_fetch_assoc($q_list)) $list_peng[] = $r;
}

$today_str = date('Y-m-d');
$cnt_aktif = 0; $cnt_pin = 0;
foreach ($list_peng as $lp) {
    $tayang = ((int)$lp['is_aktif'] === 1 && $lp['tanggal_mulai'] <= $today_str && (empty($lp['tanggal_selesai']) || $lp['tanggal_selesai'] >= $today_str));
    if ($tayang) $cnt_aktif++;
    if ((int)$lp['is_pinned'] === 1) $cnt_pin++;
}

$flash_sukses = $_SESSION['flash_sukses'] ?? '';
$flash_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);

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
    <title>Pengumuman &amp; Informasi Pegawai - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
</head>
<body class="bg-light" style="background-color: <?= htmlspecialchars($warna_bg); ?> !important;">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                <div>
                    <h4 class="fw-bold mb-0"><i class="bi bi-megaphone-fill text-primary me-2"></i>Pengumuman &amp; Informasi Pegawai</h4>
                    <small class="text-muted">Publikasikan informasi resmi, surat edaran, dan pemberitahuan langsung ke Portal Pegawai &amp; lonceng notifikasi</small>
                </div>
                <div class="d-flex gap-2">
                    <?php if ($is_super_admin) { ?>
                        <button type="button" class="btn btn-primary btn-sm fw-bold px-3" onclick="bukaModalTambahPengumuman()">
                            <i class="bi bi-plus-circle me-1"></i>Buat Pengumuman Baru
                        </button>
                    <?php } else { ?>
                        <span class="badge bg-info text-dark align-self-center px-3 py-2">Mode Pantau (Pimpinan — Hanya Baca)</span>
                    <?php } ?>
                </div>
            </div>

            <?php if ($flash_sukses !== '') { ?>
                <div class="alert alert-success alert-dismissible fade show py-2"><?= $flash_sukses; ?><button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
            <?php } ?>
            <?php if ($flash_error !== '') { ?>
                <div class="alert alert-danger alert-dismissible fade show py-2"><?= htmlspecialchars($flash_error); ?><button type="button" class="btn-close py-2" data-bs-dismiss="alert"></button></div>
            <?php } ?>

            <!-- Ringkasan -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-primary">
                        <div class="card-body py-3">
                            <div class="small text-muted fw-bold">TOTAL PENGUMUMAN</div>
                            <h3 class="fw-bold text-primary mb-0 mt-1"><?= count($list_peng); ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-success">
                        <div class="card-body py-3">
                            <div class="small text-muted fw-bold">SEDANG TAYANG HARI INI</div>
                            <h3 class="fw-bold text-success mb-0 mt-1"><?= $cnt_aktif; ?></h3>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-warning">
                        <div class="card-body py-3">
                            <div class="small text-muted fw-bold">DISEMATKAN (PIN)</div>
                            <h3 class="fw-bold text-warning-emphasis mb-0 mt-1"><?= $cnt_pin; ?></h3>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabel Daftar Pengumuman -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span class="fw-bold">Daftar Pengumuman &amp; Surat Edaran</span>
                    <input type="text" id="cariPengInput" class="form-control form-control-sm" style="width: 240px;" placeholder="Cari judul / isi..." oninput="filterPengTabel()">
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3" style="width:45px;">No</th>
                                    <th>Judul &amp; Isi Ringkas</th>
                                    <th class="text-center">Target &amp; Prioritas</th>
                                    <th class="text-center">Masa Tayang</th>
                                    <th class="text-center">Lampiran</th>
                                    <th class="text-center">Dibaca</th>
                                    <th class="text-center">Status</th>
                                    <?php if ($is_super_admin) { ?><th class="text-end pe-3" style="width:190px;">Aksi</th><?php } ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (!empty($list_peng)) {
                                    $no = 1;
                                    $jf = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
                                    foreach ($list_peng as $p) {
                                        $prio_badge = ($p['prioritas'] === 'danger')
                                            ? '<span class="badge bg-danger">Mendesak</span>'
                                            : (($p['prioritas'] === 'warning') ? '<span class="badge bg-warning text-dark">Penting</span>' : '<span class="badge bg-info text-dark">Info</span>');
                                        $sedang_tayang = ((int)$p['is_aktif'] === 1 && $p['tanggal_mulai'] <= $today_str && (empty($p['tanggal_selesai']) || $p['tanggal_selesai'] >= $today_str));
                                        $berakhir = (!empty($p['tanggal_selesai']) && $p['tanggal_selesai'] < $today_str);
                                        $st_badge = ((int)$p['is_aktif'] === 0)
                                            ? '<span class="badge bg-secondary">Nonaktif</span>'
                                            : ($berakhir ? '<span class="badge bg-light text-muted border">Kedaluwarsa</span>' : ($sedang_tayang ? '<span class="badge bg-success">Tayang</span>' : '<span class="badge bg-primary-subtle text-primary">Terjadwal</span>'));

                                        $isi_plain_p = trim(strip_tags($p['isi']));
                                        $ringkas = function_exists('mb_strimwidth') ? mb_strimwidth($isi_plain_p, 0, 120, '...') : (strlen($isi_plain_p) > 120 ? substr($isi_plain_p, 0, 117) . '...' : $isi_plain_p);
                                ?>
                                    <tr class="baris-peng">
                                        <td class="ps-3 text-muted"><?= $no++; ?></td>
                                        <td>
                                            <div class="fw-bold text-dark">
                                                <?php if ((int)$p['is_pinned'] === 1) { ?><i class="bi bi-pin-angle-fill text-warning me-1" title="Disematkan"></i><?php } ?>
                                                <?= htmlspecialchars($p['judul']); ?>
                                            </div>
                                            <div class="text-muted small"><?= htmlspecialchars($ringkas); ?></div>
                                            <div class="text-muted" style="font-size:11px;">Oleh: <?= htmlspecialchars($p['dibuat_oleh'] ?? 'Admin'); ?> &bull; <?= date('d/m/Y H:i', strtotime($p['created_at'])); ?></div>
                                        </td>
                                        <td class="text-center text-nowrap">
                                            <div><?= $prio_badge; ?></div>
                                            <span class="badge bg-light text-dark border mt-1"><?= htmlspecialchars($map_target[$p['target_pegawai']] ?? $p['target_pegawai']); ?></span>
                                        </td>
                                        <td class="text-center text-nowrap small">
                                            <div><?= date('d/m/Y', strtotime($p['tanggal_mulai'])); ?></div>
                                            <div class="text-muted">s/d <?= !empty($p['tanggal_selesai']) ? date('d/m/Y', strtotime($p['tanggal_selesai'])) : 'Seterusnya'; ?></div>
                                        </td>
                                        <td class="text-center">
                                            <?php if (!empty($p['file_lampiran'])) { ?>
                                                <a href="../uploads/pengumuman/<?= rawurlencode($p['file_lampiran']); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:11px;">📎 File</a>
                                            <?php } ?>
                                            <?php if (!empty($p['link_lampiran'])) { ?>
                                                <a href="<?= htmlspecialchars($p['link_lampiran']); ?>" target="_blank" rel="noopener noreferrer" class="btn btn-outline-success btn-sm py-0 px-2 mt-1" style="font-size:11px;">🔗 Link</a>
                                            <?php } ?>
                                            <?php if (empty($p['file_lampiran']) && empty($p['link_lampiran'])) { ?>
                                                <span class="text-muted small">-</span>
                                            <?php } ?>
                                        </td>
                                        <td class="text-center">
                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><?= (int)$p['jml_baca']; ?> pegawai</span>
                                        </td>
                                        <td class="text-center"><?= $st_badge; ?></td>
                                        <?php if ($is_super_admin) { ?>
                                        <td class="text-end pe-3 text-nowrap">
                                            <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:12px;"
                                                onclick='bukaModalEditPengumuman(<?= json_encode($p, $jf); ?>)'>Edit</button>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="id_pengumuman" value="<?= (int)$p['id_pengumuman']; ?>">
                                                <button type="submit" name="aksi_pengumuman" value="toggle_pin" class="btn btn-outline-warning btn-sm py-0 px-2" style="font-size:12px;" title="Sematkan / Lepas Pin">
                                                    <i class="bi bi-pin-angle<?= (int)$p['is_pinned'] === 1 ? '-fill' : ''; ?>"></i>
                                                </button>
                                            </form>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="id_pengumuman" value="<?= (int)$p['id_pengumuman']; ?>">
                                                <button type="submit" name="aksi_pengumuman" value="toggle_aktif" class="btn btn-outline-secondary btn-sm py-0 px-2" style="font-size:12px;" title="Aktif / Nonaktifkan">
                                                    <i class="bi bi-power"></i>
                                                </button>
                                            </form>
                                            <form method="POST" class="d-inline">
                                                <input type="hidden" name="id_pengumuman" value="<?= (int)$p['id_pengumuman']; ?>">
                                                <button type="submit" name="aksi_pengumuman" value="hapus" class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:12px;" onclick="return confirm('Hapus pengumuman ini secara permanen?')">
                                                    <i class="bi bi-trash"></i>
                                                </button>
                                            </form>
                                        </td>
                                        <?php } ?>
                                    </tr>
                                <?php } } else { ?>
                                    <tr><td colspan="<?= $is_super_admin ? 8 : 7; ?>" class="text-center py-4 text-muted">Belum ada pengumuman yang dibuat.</td></tr>
                                <?php } ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if ($is_super_admin) { ?>
<!-- Modal Tambah / Edit Pengumuman -->
<div class="modal fade" id="modalPengumuman" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content border-0 shadow">
            <form method="POST" enctype="multipart/form-data">
                <div class="modal-header bg-primary text-white">
                    <h6 class="modal-title fw-bold" id="judulModalPeng">Buat Pengumuman Baru</h6>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <input type="hidden" name="id_pengumuman" id="p_id" value="0">

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Judul Pengumuman <span class="text-danger">*</span></label>
                        <input type="text" name="judul" id="p_judul" class="form-control form-control-sm" maxlength="180" required placeholder="Contoh: Pelaksanaan Apel Pagi Gabungan Hari Senin">
                    </div>

                    <div class="mb-3">
                        <label class="form-label small fw-bold">Isi Pengumuman / Informasi <span class="text-danger">*</span></label>
                        <textarea name="isi" id="p_isi" class="form-control form-control-sm" rows="5" required placeholder="Tuliskan detail informasi, instruksi, atau jadwal untuk pegawai..."></textarea>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Prioritas</label>
                            <select name="prioritas" id="p_prioritas" class="form-select form-select-sm">
                                <option value="info">Info (Biru)</option>
                                <option value="warning">Penting (Kuning)</option>
                                <option value="danger">Mendesak (Merah)</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Target Pegawai</label>
                            <select name="target_pegawai" id="p_target" class="form-select form-select-sm">
                                <option value="SEMUA">Semua Pegawai</option>
                                <option value="PNS">PNS / CPNS</option>
                                <option value="PPPK">PPPK</option>
                                <option value="BLU">BLU / Non-ASN</option>
                                <option value="REGULER">Pegawai Reguler</option>
                                <option value="SHIFT">Pegawai Shift</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Tanggal Mulai Tayang</label>
                            <input type="date" name="tanggal_mulai" id="p_tgl_mulai" class="form-control form-control-sm" value="<?= date('Y-m-d'); ?>" required>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small fw-bold">Sampai Tanggal (Opsional)</label>
                            <input type="date" name="tanggal_selesai" id="p_tgl_selesai" class="form-control form-control-sm">
                        </div>
                    </div>

                    <div class="row g-2 mb-3">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Lampiran File Surat Edaran (Opsional)</label>
                            <input type="file" name="file_lampiran" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png">
                            <div class="form-text" style="font-size:11px;">PDF, JPG, JPEG, atau PNG (Maks. 5 MB).</div>
                            <div id="p_lampiran_lama_box" class="form-check mt-1 d-none">
                                <input class="form-check-input" type="checkbox" name="hapus_lampiran_lama" value="1" id="p_hapus_lamp">
                                <label class="form-check-label small text-danger" for="p_hapus_lamp">Hapus lampiran lama (<span id="p_lamp_nama"></span>)</label>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-bold">Tautan Eksternal / Google Drive (Opsional)</label>
                            <input type="url" name="link_lampiran" id="p_link" class="form-control form-control-sm" placeholder="https://drive.google.com/...">
                        </div>
                    </div>

                    <div class="d-flex flex-wrap gap-3 bg-light p-2 px-3 rounded border">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_aktif" value="1" id="p_aktif" checked>
                            <label class="form-check-label small fw-semibold" for="p_aktif">Aktif / Tayangkan</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="is_pinned" value="1" id="p_pin">
                            <label class="form-check-label small fw-semibold" for="p_pin">Sematkan di Atas (Pin)</label>
                        </div>
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="kirim_notif" value="1" id="p_notif" checked>
                            <label class="form-check-label small fw-semibold text-primary" for="p_notif">Kirim ke Lonceng Notifikasi Pegawai</label>
                        </div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light btn-sm" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" name="simpan_pengumuman" class="btn btn-primary btn-sm fw-bold px-4">Simpan &amp; Publikasikan</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php } ?>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function filterPengTabel() {
    const q = (document.getElementById('cariPengInput')?.value || '').toLowerCase();
    document.querySelectorAll('.baris-peng').forEach(tr => {
        tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none';
    });
}
function bukaModalTambahPengumuman() {
    document.getElementById('judulModalPeng').textContent = 'Buat Pengumuman Baru';
    document.getElementById('p_id').value = '0';
    document.getElementById('p_judul').value = '';
    document.getElementById('p_isi').value = '';
    document.getElementById('p_prioritas').value = 'info';
    document.getElementById('p_target').value = 'SEMUA';
    document.getElementById('p_tgl_mulai').value = '<?= date('Y-m-d'); ?>';
    document.getElementById('p_tgl_selesai').value = '';
    document.getElementById('p_link').value = '';
    document.getElementById('p_aktif').checked = true;
    document.getElementById('p_pin').checked = false;
    document.getElementById('p_notif').checked = true;
    document.getElementById('p_lampiran_lama_box').classList.add('d-none');
    document.getElementById('p_hapus_lamp').checked = false;
    new bootstrap.Modal(document.getElementById('modalPengumuman')).show();
}
function bukaModalEditPengumuman(data) {
    document.getElementById('judulModalPeng').textContent = 'Edit Pengumuman';
    document.getElementById('p_id').value = data.id_pengumuman || 0;
    document.getElementById('p_judul').value = data.judul || '';
    document.getElementById('p_isi').value = data.isi || '';
    document.getElementById('p_prioritas').value = data.prioritas || 'info';
    document.getElementById('p_target').value = data.target_pegawai || 'SEMUA';
    document.getElementById('p_tgl_mulai').value = data.tanggal_mulai || '<?= date('Y-m-d'); ?>';
    document.getElementById('p_tgl_selesai').value = data.tanggal_selesai || '';
    document.getElementById('p_link').value = data.link_lampiran || '';
    document.getElementById('p_aktif').checked = (parseInt(data.is_aktif || 0, 10) === 1);
    document.getElementById('p_pin').checked = (parseInt(data.is_pinned || 0, 10) === 1);
    document.getElementById('p_notif').checked = false;
    const lampBox = document.getElementById('p_lampiran_lama_box');
    document.getElementById('p_hapus_lamp').checked = false;
    if (data.file_lampiran) {
        document.getElementById('p_lamp_nama').textContent = data.file_lampiran;
        lampBox.classList.remove('d-none');
    } else {
        lampBox.classList.add('d-none');
    }
    new bootstrap.Modal(document.getElementById('modalPengumuman')).show();
}
</script>
</body>
</html>
