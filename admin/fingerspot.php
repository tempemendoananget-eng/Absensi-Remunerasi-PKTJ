<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'mesin_fingerspot');

date_default_timezone_set('Asia/Jakarta');

// Pastikan kolom pin_fingerspot ada di tabel pegawai untuk pemetaan ID mesin <-> NIP
$cek_col_pin = mysqli_query($koneksi, "SHOW COLUMNS FROM pegawai LIKE 'pin_fingerspot'");
if ($cek_col_pin and mysqli_num_rows($cek_col_pin) == 0) {
    mysqli_query($koneksi, "ALTER TABLE pegawai ADD COLUMN `pin_fingerspot` VARCHAR(30) DEFAULT NULL AFTER `nip`");
}

// Pastikan tabel pendukung Fingerspot & antrean tersedia
$file_fp_lib = __DIR__ . '/../api/fingerspot_push.php';
if (file_exists($file_fp_lib)) {
    if (!defined('FINGERSPOT_LIB_ONLY')) define('FINGERSPOT_LIB_ONLY', true);
    include_once $file_fp_lib;
} else {
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `mesin_fingerspot` (
        `id_mesin` INT AUTO_INCREMENT PRIMARY KEY,
        `sn_mesin` VARCHAR(100) NOT NULL UNIQUE,
        `nama_mesin` VARCHAR(100) NOT NULL,
        `id_lokasi` INT DEFAULT NULL,
        `last_sync` DATETIME DEFAULT NULL
    )");
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `log_fingerspot` (
        `id_log` INT AUTO_INCREMENT PRIMARY KEY,
        `sn_mesin` VARCHAR(100) DEFAULT NULL,
        `pin` VARCHAR(50) NOT NULL,
        `waktu_scan` DATETIME NOT NULL,
        `status_verifikasi` VARCHAR(50) DEFAULT NULL,
        `keterangan_sync` VARCHAR(150) DEFAULT NULL,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    )");
    mysqli_query($koneksi, "CREATE TABLE IF NOT EXISTS `antrean_perintah_fingerspot` (
        `id_cmd` INT AUTO_INCREMENT PRIMARY KEY,
        `sn_mesin` VARCHAR(100) NOT NULL,
        `perintah` TEXT NOT NULL,
        `status` VARCHAR(20) NOT NULL DEFAULT 'Pending',
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        `sent_at` DATETIME DEFAULT NULL
    )");
}

// Deteksi otomatis tabel lokasi/kampus jika ada di database
$daftar_lokasi = [];
$cek_tbl_lok = mysqli_query($koneksi, "SHOW TABLES LIKE 'lokasi'");
if ($cek_tbl_lok and mysqli_num_rows($cek_tbl_lok) > 0) {
    $ql = mysqli_query($koneksi, "SELECT * FROM lokasi");
    while ($rl = mysqli_fetch_assoc($ql)) {
        $id_l = $rl['id_lokasi'] ?? ($rl['id'] ?? 0);
        $nm_l = $rl['nama_lokasi'] ?? ($rl['nama_kantor'] ?? ($rl['lokasi'] ?? 'Lokasi #' . $id_l));
        if ($id_l > 0) $daftar_lokasi[$id_l] = $nm_l;
    }
}

// 1. Proses Tambah Mesin Baru
if (isset($_POST['tambah_mesin'])) {
    $sn_mesin   = mysqli_real_escape_string($koneksi, strtoupper(trim($_POST['sn_mesin'])));
    $nama_mesin = mysqli_real_escape_string($koneksi, trim($_POST['nama_mesin']));
    $id_lokasi  = !empty($_POST['id_lokasi']) ? "'" . (int)$_POST['id_lokasi'] . "'" : "NULL";

    if ($sn_mesin === '' or $nama_mesin === '') {
        $error = "Serial Number (SN) dan Nama Mesin wajib diisi.";
    } else {
        $cek_sn = mysqli_query($koneksi, "SELECT id_mesin FROM mesin_fingerspot WHERE sn_mesin='$sn_mesin'");
        if ($cek_sn and mysqli_num_rows($cek_sn) > 0) {
            $error = "Serial Number <b>{$sn_mesin}</b> sudah terdaftar!";
        } else {
            mysqli_query($koneksi, "INSERT INTO mesin_fingerspot (sn_mesin, nama_mesin, id_lokasi) VALUES ('$sn_mesin', '$nama_mesin', $id_lokasi)");
            header("Location: fingerspot.php?msg=saved");
            exit;
        }
    }
}

// 2. Proses Hapus Mesin
if (isset($_GET['hapus_mesin'])) {
    $id_m = (int)$_GET['hapus_mesin'];
    mysqli_query($koneksi, "DELETE FROM mesin_fingerspot WHERE id_mesin='$id_m'");
    header("Location: fingerspot.php?msg=deleted");
    exit;
}

// 3. Proses Bersihkan Antrean Perintah Selesai
if (isset($_GET['bersihkan_antrean'])) {
    mysqli_query($koneksi, "DELETE FROM antrean_perintah_fingerspot WHERE status IN ('Done', 'Sent')");
    header("Location: fingerspot.php?msg=cleaned");
    exit;
}

// 4. Proses Simpan Pemetaan PIN Mesin & Kirim Perbaikan Nama ke Mesin
if (isset($_POST['simpan_mapping_pin'])) {
    $pin_list  = $_POST['pin_mesin'] ?? [];
    $nama_list = $_POST['nama_pegawai'] ?? [];
    $kirim_ke_mesin = isset($_POST['kirim_nama_ke_mesin']) ? true : false;

    // Ambil semua SN mesin terdaftar
    $daftar_sn = [];
    $q_sn_all = mysqli_query($koneksi, "SELECT sn_mesin FROM mesin_fingerspot");
    if ($q_sn_all) {
        while ($rs = mysqli_fetch_assoc($q_sn_all)) {
            $daftar_sn[] = $rs['sn_mesin'];
        }
    }

    $jml_update = 0;
    foreach ($pin_list as $id_peg => $pin_val) {
        $id_peg_int = (int)$id_peg;
        $pin_clean  = preg_replace('/[^0-9]/', '', trim($pin_val));
        $nama_clean = trim($nama_list[$id_peg] ?? '');

        $pin_sql  = ($pin_clean !== '') ? "'" . mysqli_real_escape_string($koneksi, $pin_clean) . "'" : "NULL";
        $nama_sql = mysqli_real_escape_string($koneksi, $nama_clean);

        if ($nama_clean !== '') {
            mysqli_query($koneksi, "UPDATE pegawai SET nama='$nama_sql', pin_fingerspot=$pin_sql WHERE id_pegawai='$id_peg_int'");
        } else {
            mysqli_query($koneksi, "UPDATE pegawai SET pin_fingerspot=$pin_sql WHERE id_pegawai='$id_peg_int'");
        }
        $jml_update++;

        // Jika dicentang, kirim perintah update nama ke mesin sesuai PIN mesinnya (tanpa menghapus sidik jari)
        if ($kirim_ke_mesin and $pin_clean !== '' and $nama_clean !== '' and !empty($daftar_sn)) {
            $nama_mesin_fmt = substr(preg_replace('/[\t\r\n]/', ' ', $nama_clean), 0, 24);
            $cmd = "DATA UPDATE USERINFO PIN={$pin_clean}\tName={$nama_mesin_fmt}\tPri=0\tPasswd=\tCard=\tGrp=1";
            $cmd_sql = mysqli_real_escape_string($koneksi, $cmd);

            foreach ($daftar_sn as $sn_target) {
                $sn_sql = mysqli_real_escape_string($koneksi, $sn_target);
                mysqli_query($koneksi, "INSERT INTO antrean_perintah_fingerspot (sn_mesin, perintah, status) VALUES ('$sn_sql', '$cmd_sql', 'Pending')");
            }
        }
    }

    header("Location: fingerspot.php?msg=mapped&jml=" . $jml_update);
    exit;
}

// 5. Tarik Perintah Data User dari Mesin (Meminta mesin mengirim ulang daftar user yang ada di mesin)
if (isset($_GET['tarik_user_mesin'])) {
    $q_sn_all = mysqli_query($koneksi, "SELECT sn_mesin FROM mesin_fingerspot");
    if ($q_sn_all) {
        while ($rs = mysqli_fetch_assoc($q_sn_all)) {
            $sn_sql = mysqli_real_escape_string($koneksi, $rs['sn_mesin']);
            mysqli_query($koneksi, "INSERT INTO antrean_perintah_fingerspot (sn_mesin, perintah, status) VALUES ('$sn_sql', 'DATA QUERY USERINFO', 'Pending')");
        }
    }
    header("Location: fingerspot.php?msg=query_user");
    exit;
}

$q_mesin = mysqli_query($koneksi, "SELECT * FROM mesin_fingerspot ORDER BY id_mesin ASC");
$q_log   = mysqli_query($koneksi, "SELECT * FROM log_fingerspot ORDER BY id_log DESC LIMIT 20");
$q_cmd   = mysqli_query($koneksi, "SELECT status, COUNT(*) AS jml FROM antrean_perintah_fingerspot GROUP BY status");
$stat_cmd = ['Pending' => 0, 'Sent' => 0, 'Done' => 0];
if ($q_cmd) {
    while ($rc = mysqli_fetch_assoc($q_cmd)) {
        $stat_cmd[$rc['status']] = (int)$rc['jml'];
    }
}

// Ambil daftar pegawai untuk tabel pemetaan PIN
$q_pegawai = mysqli_query($koneksi, "SELECT id_pegawai, nip, pin_fingerspot, nama FROM pegawai ORDER BY nama ASC");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manajemen Mesin Fingerspot - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 gap-2">
                <div>
                    <h4 class="fw-bold mb-0">Integrasi Mesin Fingerspot (ADMS Cloud)</h4>
                    <small class="text-muted">Kelola unit Revo WFV-208BNC Kampus 1 &amp; Kampus 2 serta pemetaan PIN pegawai</small>
                </div>
                <div class="d-flex gap-2">
                    <a href="fingerspot.php?tarik_user_mesin=1" onclick="return confirm('Kirim perintah ke mesin agar mengirimkan daftar User/PIN yang tersimpan di mesin?')" class="btn btn-info btn-sm text-white fw-bold">Tarik Daftar User Mesin</a>
                    <a href="fingerspot.php?bersihkan_antrean=1" class="btn btn-outline-secondary btn-sm">Bersihkan Riwayat Antrean</a>
                </div>
            </div>

            <?php if (isset($error)): ?>
                <div class="alert alert-danger py-2"><?= $error; ?></div>
            <?php endif; ?>
            <?php if (isset($_GET['msg'])): ?>
                <div class="alert alert-success py-2">
                    <?php
                    if ($_GET['msg'] == 'saved') echo "✓ Mesin Fingerspot baru berhasil didaftarkan.";
                    elseif ($_GET['msg'] == 'deleted') echo "✓ Data mesin berhasil dihapus.";
                    elseif ($_GET['msg'] == 'cleaned') echo "✓ Riwayat antrean perintah yang sudah terkirim berhasil dibersihkan.";
                    elseif ($_GET['msg'] == 'mapped') echo "✓ Pemetaan PIN & nama pegawai berhasil disimpan dan antrean update nama ke mesin telah dijadwalkan.";
                    elseif ($_GET['msg'] == 'query_user') echo "✓ Perintah tarik daftar user telah masuk antrean dan akan segera dieksekusi mesin.";
                    ?>
                </div>
            <?php endif; ?>

            <!-- Ringkasan Status Antrean Server -> Mesin -->
            <div class="row g-3 mb-4">
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-warning">
                        <div class="card-body py-2">
                            <small class="text-muted">Antrean Menunggu Ditarik Mesin (Pending)</small>
                            <h4 class="fw-bold mb-0"><?= $stat_cmd['Pending']; ?> <small class="fs-6 fw-normal">perintah</small></h4>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-info">
                        <div class="card-body py-2">
                            <small class="text-muted">Sedang Dikirim ke Mesin (Sent)</small>
                            <h4 class="fw-bold mb-0"><?= $stat_cmd['Sent']; ?> <small class="fs-6 fw-normal">perintah</small></h4>
                        </div>
                    </div>
                </div>
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm border-start border-4 border-success">
                        <div class="card-body py-2">
                            <small class="text-muted">Berhasil Tersimpan di Mesin (Done)</small>
                            <h4 class="fw-bold mb-0"><?= $stat_cmd['Done']; ?> <small class="fs-6 fw-normal">perintah</small></h4>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row g-4 mb-4">
                <!-- Form Tambah Mesin -->
                <div class="col-md-4">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white fw-bold">Daftarkan Mesin Fingerspot</div>
                        <div class="card-body">
                            <form method="POST">
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">Serial Number (SN) Mesin</label>
                                    <input type="text" name="sn_mesin" class="form-control text-uppercase" placeholder="Contoh: BWC7231000123" required>
                                    <small class="text-muted" style="font-size:11px;">Cek di mesin: <b>Menu &rarr; Info Sistem &rarr; Info Perangkat</b>.</small>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">Nama / Label Mesin</label>
                                    <input type="text" name="nama_mesin" class="form-control" placeholder="Contoh: Revo Kampus 1 - Lobi" required>
                                </div>
                                <?php if (!empty($daftar_lokasi)): ?>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold">Lokasi Kampus</label>
                                    <select name="id_lokasi" class="form-select">
                                        <option value="">-- Umum / Semua Lokasi --</option>
                                        <?php foreach ($daftar_lokasi as $idl => $nml): ?>
                                            <option value="<?= $idl; ?>"><?= htmlspecialchars($nml); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <?php endif; ?>
                                <button type="submit" name="tambah_mesin" class="btn btn-primary w-100 fw-bold">Simpan Mesin</button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Tabel Mesin Terdaftar -->
                <div class="col-md-8">
                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white fw-bold">Daftar Mesin Terdaftar</div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table class="table table-bordered table-hover align-middle mb-0" style="font-size:13.5px;">
                                    <thead class="table-light">
                                        <tr>
                                            <th width="40" class="text-center">No</th>
                                            <th>Serial Number (SN)</th>
                                            <th>Nama Mesin</th>
                                            <th>Lokasi</th>
                                            <th>Sinkron Terakhir</th>
                                            <th width="80" class="text-center">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php
                                        $no = 1;
                                        if ($q_mesin and mysqli_num_rows($q_mesin) > 0):
                                            while ($m = mysqli_fetch_assoc($q_mesin)):
                                                $nm_lok = (!empty($m['id_lokasi']) and isset($daftar_lokasi[$m['id_lokasi']])) ? $daftar_lokasi[$m['id_lokasi']] : '-';
                                                $status_online = false;
                                                if (!empty($m['last_sync'])) {
                                                    $selisih = time() - strtotime($m['last_sync']);
                                                    if ($selisih <= 300) $status_online = true;
                                                }
                                        ?>
                                        <tr>
                                            <td class="text-center"><?= $no++; ?></td>
                                            <td class="fw-bold font-monospace"><?= htmlspecialchars($m['sn_mesin']); ?></td>
                                            <td><?= htmlspecialchars($m['nama_mesin']); ?></td>
                                            <td><?= htmlspecialchars($nm_lok); ?></td>
                                            <td>
                                                <?php if (!empty($m['last_sync'])): ?>
                                                    <span class="badge <?= $status_online ? 'bg-success' : 'bg-secondary'; ?>">
                                                        <?= date('d/m/Y H:i:s', strtotime($m['last_sync'])); ?>
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-light text-dark border">Belum pernah terhubung</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="text-center">
                                                <a href="?hapus_mesin=<?= $m['id_mesin']; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Hapus mesin ini?')">Hapus</a>
                                            </td>
                                        </tr>
                                        <?php
                                            endwhile;
                                        else:
                                        ?>
                                        <tr><td colspan="6" class="text-center text-muted py-3">Belum ada mesin Fingerspot yang didaftarkan.</td></tr>
                                        <?php endif; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Panel Pemetaan PIN Mesin & Rapikan Nama Pegawai -->
            <div class="card border-0 shadow-sm mb-4">
                <div class="card-header bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <span class="fw-bold">Pemetaan ID/PIN Mesin &amp; Rapikan Nama Pegawai</span>
                        <small class="d-block text-muted">Isi kolom <b>ID / PIN di Mesin</b> sesuai nomor ID yang sudah terlanjur terdaftar di mesin agar sidik jari tidak perlu direkam ulang.</small>
                    </div>
                    <input type="text" id="cariPegawaiPin" class="form-control form-control-sm" style="max-width: 260px;" placeholder="Cari nama, NIP, atau PIN..." onkeyup="filterTabelPin()">
                </div>
                <div class="card-body">
                    <form method="POST">
                        <div class="table-responsive" style="max-height: 420px; overflow-y: auto;">
                            <table class="table table-bordered table-hover align-middle mb-0" id="tabelMappingPin" style="font-size:13px;">
                                <thead class="table-light sticky-top">
                                    <tr>
                                        <th width="45" class="text-center">No</th>
                                        <th width="200">NIP Pegawai</th>
                                        <th>Nama Resmi Pegawai (Edit jika belum rapi)</th>
                                        <th width="180">ID / PIN di Mesin</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php
                                    $no_p = 1;
                                    if ($q_pegawai and mysqli_num_rows($q_pegawai) > 0):
                                        while ($pg = mysqli_fetch_assoc($q_pegawai)):
                                            $idp = (int)$pg['id_pegawai'];
                                    ?>
                                    <tr>
                                        <td class="text-center"><?= $no_p++; ?></td>
                                        <td class="font-monospace fw-semibold"><?= htmlspecialchars($pg['nip']); ?></td>
                                        <td>
                                            <input type="text" name="nama_pegawai[<?= $idp; ?>]" class="form-control form-control-sm" value="<?= htmlspecialchars($pg['nama']); ?>" required>
                                        </td>
                                        <td>
                                            <input type="text" name="pin_mesin[<?= $idp; ?>]" class="form-control form-control-sm font-monospace" placeholder="Contoh: 101" value="<?= htmlspecialchars($pg['pin_fingerspot'] ?? ''); ?>">
                                        </td>
                                    </tr>
                                    <?php
                                        endwhile;
                                    else:
                                    ?>
                                    <tr><td colspan="4" class="text-center text-muted py-3">Belum ada data pegawai.</td></tr>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>

                        <div class="d-flex flex-wrap justify-content-between align-items-center mt-3 pt-2 border-top gap-2">
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="kirim_nama_ke_mesin" id="chkKirimNama" checked>
                                <label class="form-check-label small fw-semibold" for="chkKirimNama">
                                    Kirim perintah pembaruan <b>Nama Pegawai</b> ke mesin Fingerspot sesuai ID/PIN-nya (aman, sidik jari tidak terhapus)
                                </label>
                            </div>
                            <button type="submit" name="simpan_mapping_pin" class="btn btn-primary fw-bold px-4">Simpan Pemetaan &amp; Sinkron Nama</button>
                        </div>
                    </form>
                </div>
            </div>

            <!-- Log Scan Terbaru dari Mesin -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold">20 Log Scan Terakhir Masuk dari Mesin</div>
                <div class="card-body">
                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0" style="font-size:13px;">
                            <thead class="table-light">
                                <tr>
                                    <th>Waktu Scan</th>
                                    <th>SN Mesin</th>
                                    <th>PIN / NIP</th>
                                    <th>Metode</th>
                                    <th>Hasil Proses Absensi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($q_log and mysqli_num_rows($q_log) > 0): ?>
                                    <?php while ($lg = mysqli_fetch_assoc($q_log)): ?>
                                    <tr>
                                        <td><?= date('d/m/Y H:i:s', strtotime($lg['waktu_scan'])); ?></td>
                                        <td class="font-monospace"><?= htmlspecialchars($lg['sn_mesin'] ?? '-'); ?></td>
                                        <td class="fw-bold"><?= htmlspecialchars($lg['pin']); ?></td>
                                        <td><?= htmlspecialchars($lg['status_verifikasi'] ?? '-'); ?></td>
                                        <td><?= htmlspecialchars($lg['keterangan_sync'] ?? '-'); ?></td>
                                    </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr><td colspan="5" class="text-center text-muted py-3">Belum ada riwayat scan masuk dari mesin.</td></tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
function filterTabelPin() {
    const input = document.getElementById('cariPegawaiPin').value.toLowerCase();
    const rows = document.querySelectorAll('#tabelMappingPin tbody tr');
    rows.forEach(row => {
        const text = row.innerText.toLowerCase();
        const inputs = Array.from(row.querySelectorAll('input')).map(i => i.value.toLowerCase()).join(' ');
        row.style.display = (text.includes(input) || inputs.includes(input)) ? '' : 'none';
    });
}
</script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
</body>
</html>