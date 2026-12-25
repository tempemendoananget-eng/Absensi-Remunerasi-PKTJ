<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';
include '../config/keamanan_absensi.php';

wajibAksesMenu($koneksi, 'lokasi_absen');

$set_keamanan = getPengaturanKeamananAbsen($koneksi);
$ip_admin_now = getClientIPAbsen();

if (isset($_POST['simpan_keamanan_absen'])) {
    $wajib_wifi = isset($_POST['wajib_wifi_wfo']) ? 1 : 0;
    $deteksi_gps = isset($_POST['deteksi_anomali_gps']) ? 1 : 0;
    $maks_akun  = (int)($_POST['maks_akun_per_perangkat'] ?? 2);
    if (!in_array($maks_akun, [0, 1, 2, 3], true)) $maks_akun = 2;
    $daftar_ip = mysqli_real_escape_string($koneksi, trim($_POST['daftar_ip_kantor'] ?? ''));

    mysqli_query($koneksi, "UPDATE pengaturan_keamanan_absen
        SET wajib_wifi_wfo='$wajib_wifi', daftar_ip_kantor='$daftar_ip', deteksi_anomali_gps='$deteksi_gps', maks_akun_per_perangkat='$maks_akun'
        WHERE id=1");
    $set_keamanan = getPengaturanKeamananAbsen($koneksi);
    $sukses = "Pengaturan keamanan Anti-Fake GPS, Whitelist IP WiFi Kantor, &amp; Batas Akun per Perangkat berhasil disimpan!";
}

// Deteksi otomatis semua nama kolom aktual di tabel lokasi_absen
$kolom_db = [];
$q_cols = mysqli_query($koneksi, "SHOW COLUMNS FROM lokasi_absen");
if ($q_cols) {
    while ($c = mysqli_fetch_assoc($q_cols)) {
        $kolom_db[] = $c['Field'];
    }
}

$col_id     = in_array('id_lokasi', $kolom_db) ? 'id_lokasi' : (in_array('id', $kolom_db) ? 'id' : $kolom_db[0]);
$col_nama   = in_array('nama_lokasi', $kolom_db) ? 'nama_lokasi' : (in_array('nama', $kolom_db) ? 'nama' : 'nama_lokasi');
$col_alamat = in_array('keterangan', $kolom_db) ? 'keterangan' : (in_array('alamat', $kolom_db) ? 'alamat' : '');
$col_lat    = in_array('latitude', $kolom_db) ? 'latitude' : (in_array('lat', $kolom_db) ? 'lat' : (in_array('lintang', $kolom_db) ? 'lintang' : ''));
$col_lng    = in_array('longitude', $kolom_db) ? 'longitude' : (in_array('lng', $kolom_db) ? 'lng' : (in_array('long', $kolom_db) ? 'long' : (in_array('bujur', $kolom_db) ? 'bujur' : '')));
$col_rad    = in_array('radius', $kolom_db) ? 'radius' : (in_array('radius_meter', $kolom_db) ? 'radius_meter' : (in_array('jarak', $kolom_db) ? 'jarak' : ''));

// Jika tabel belum memiliki kolom latitude / longitude / radius, tambahkan otomatis agar tidak error
if ($col_lat === '') {
    mysqli_query($koneksi, "ALTER TABLE lokasi_absen ADD COLUMN `latitude` VARCHAR(50) NOT NULL DEFAULT '-6.868500'");
    $col_lat = 'latitude';
}
if ($col_lng === '') {
    mysqli_query($koneksi, "ALTER TABLE lokasi_absen ADD COLUMN `longitude` VARCHAR(50) NOT NULL DEFAULT '109.107200'");
    $col_lng = 'longitude';
}
if ($col_rad === '') {
    mysqli_query($koneksi, "ALTER TABLE lokasi_absen ADD COLUMN `radius` INT NOT NULL DEFAULT 100");
    $col_rad = 'radius';
}

// Proses Tambah Lokasi Baru
if (isset($_POST['tambah'])) {
    $nama_lokasi = mysqli_real_escape_string($koneksi, $_POST['nama_lokasi']);
    $alamat      = mysqli_real_escape_string($koneksi, $_POST['alamat']);
    $latitude    = mysqli_real_escape_string($koneksi, $_POST['latitude']);
    $longitude   = mysqli_real_escape_string($koneksi, $_POST['longitude']);
    $radius      = (int)$_POST['radius'];
    $ip_wifi     = mysqli_real_escape_string($koneksi, trim($_POST['ip_wifi'] ?? ''));

    if ($col_alamat !== '') {
        $q = mysqli_query($koneksi, "INSERT INTO lokasi_absen (`$col_nama`, `$col_alamat`, `$col_lat`, `$col_lng`, `$col_rad`, `ip_wifi`) 
                                     VALUES ('$nama_lokasi', '$alamat', '$latitude', '$longitude', '$radius', '$ip_wifi')");
    } else {
        $q = mysqli_query($koneksi, "INSERT INTO lokasi_absen (`$col_nama`, `$col_lat`, `$col_lng`, `$col_rad`, `ip_wifi`) 
                                     VALUES ('$nama_lokasi', '$latitude', '$longitude', '$radius', '$ip_wifi')");
    }

    if ($q) {
        $sukses = "Titik lokasi baru berhasil ditambahkan!";
    } else {
        $error = "Gagal menambahkan lokasi: " . mysqli_error($koneksi);
    }
}

// Proses Edit Lokasi
if (isset($_POST['edit'])) {
    $id_lokasi   = (int)$_POST['id_lokasi'];
    $nama_lokasi = mysqli_real_escape_string($koneksi, $_POST['nama_lokasi']);
    $alamat      = mysqli_real_escape_string($koneksi, $_POST['alamat']);
    $latitude    = mysqli_real_escape_string($koneksi, $_POST['latitude']);
    $longitude   = mysqli_real_escape_string($koneksi, $_POST['longitude']);
    $radius      = (int)$_POST['radius'];
    $ip_wifi     = mysqli_real_escape_string($koneksi, trim($_POST['ip_wifi'] ?? ''));

    $set_alamat = ($col_alamat !== '') ? "`$col_alamat`='$alamat'," : "";
    $q = mysqli_query($koneksi, "UPDATE lokasi_absen SET 
                                 `$col_nama`='$nama_lokasi', 
                                 $set_alamat
                                 `$col_lat`='$latitude',
                                 `$col_lng`='$longitude',
                                 `$col_rad`='$radius',
                                 `ip_wifi`='$ip_wifi'
                                 WHERE `$col_id`='$id_lokasi'");
    if ($q) {
        $sukses = "Data titik lokasi berhasil diperbarui!";
    } else {
        $error = "Gagal memperbarui lokasi: " . mysqli_error($koneksi);
    }
}

// Proses Hapus Lokasi
if (isset($_GET['hapus'])) {
    $id_lokasi = (int)$_GET['hapus'];
    mysqli_query($koneksi, "DELETE FROM lokasi_absen WHERE `$col_id`='$id_lokasi'");
    header("Location: master_lokasi.php");
    exit;
}

$data_lokasi = mysqli_query($koneksi, "SELECT * FROM lokasi_absen ORDER BY `$col_id` ASC");
?>

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Master Titik Lokasi Absen - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <style>
        #petaLokasi { height: 410px; width: 100%; border-radius: 10px; border: 2px solid #dee2e6; z-index: 1; }
    </style>
</head>
<body class="bg-light">

<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4">
            <div class="mb-4">
                <h3 class="mb-0 fw-bold">Master Titik Lokasi Absen</h3>
                <small class="text-muted">SIAP PKTJ &bull; Klik titik pada peta, geser pin biru, cari alamat, atau tempel koordinat Google Maps</small>
            </div>

            <?php if (isset($sukses)): ?>
                <div class="alert alert-success alert-dismissible fade show">
                    <?= $sukses; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <?php if (isset($error)): ?>
                <div class="alert alert-danger alert-dismissible fade show">
                    <?= $error; ?>
                    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                </div>
            <?php endif; ?>

            <!-- Panel Keamanan Anti-Fake GPS & Whitelist IP WiFi Kantor -->
            <div class="card border-0 shadow-sm mb-4 border-start border-4 border-danger">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <div>
                        <h6 class="fw-bold mb-0 text-danger"><i class="bi bi-shield-lock-fill me-1"></i>Keamanan Anti-Fake GPS &amp; Whitelist IP WiFi Kantor</h6>
                        <small class="text-muted">Lindungi absensi WFO dari pemalsuan GPS dan catat indikasi anomali koordinat/perangkat untuk bahan audit.</small>
                    </div>
                    <span class="badge bg-light text-dark border">IP Anda saat ini: <strong><?= htmlspecialchars($ip_admin_now ?: '-'); ?></strong></span>
                </div>
                <div class="card-body">
                    <form method="POST" class="row g-3 align-items-end">
                        <div class="col-md-6">
                            <label class="form-label small fw-bold mb-1">Daftar IP Publik / Subnet WiFi Kantor (Pisahkan dengan koma atau baris baru)</label>
                            <div class="input-group input-group-sm">
                                <input type="text" name="daftar_ip_kantor" id="daftarIpKantor" class="form-control" value="<?= htmlspecialchars($set_keamanan['daftar_ip_kantor']); ?>" placeholder="Contoh: 103.xx.xx.xx, 192.168.1.*, 10.10.0.0/24">
                                <button type="button" class="btn btn-outline-primary" onclick="tambahIpSekarang()">+ IP Saat Ini</button>
                            </div>
                            <small class="text-muted" style="font-size:11px;">Mendukung IP tunggal, wildcard (<code>192.168.1.*</code>), atau CIDR (<code>10.0.0.0/24</code>). Kosongkan jika semua IP diizinkan.</small>
                        </div>
                        <div class="col-md-4">
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="wajibWifiWfo" name="wajib_wifi_wfo" value="1" <?= $set_keamanan['wajib_wifi_wfo'] ? 'checked' : ''; ?>>
                                <label class="form-check-label small fw-semibold" for="wajibWifiWfo">Wajib WiFi Kantor untuk Absen WFO</label>
                            </div>
                            <div class="form-check form-switch mb-2">
                                <input class="form-check-input" type="checkbox" id="deteksiGps" name="deteksi_anomali_gps" value="1" <?= $set_keamanan['deteksi_anomali_gps'] ? 'checked' : ''; ?>>
                                <label class="form-check-label small fw-semibold" for="deteksiGps">Deteksi Anomali GPS &amp; Titip Absen</label>
                            </div>
                            <div class="mt-2">
                                <label class="form-label small fw-semibold mb-1" for="maksAkunPerangkat">Batas Akun per Perangkat / IP (per Hari)</label>
                                <select name="maks_akun_per_perangkat" id="maksAkunPerangkat" class="form-select form-select-sm">
                                    <?php $mk_now = (int)($set_keamanan['maks_akun_per_perangkat'] ?? 2); ?>
                                    <option value="1" <?= $mk_now === 1 ? 'selected' : ''; ?>>1 Akun (Ketat — 1 HP hanya 1 Pegawai)</option>
                                    <option value="2" <?= $mk_now === 2 ? 'selected' : ''; ?>>2 Akun (Disarankan — boleh bantu darurat)</option>
                                    <option value="3" <?= $mk_now === 3 ? 'selected' : ''; ?>>3 Akun (Longgar — PC/HP bersama)</option>
                                    <option value="0" <?= $mk_now === 0 ? 'selected' : ''; ?>>Tanpa Batas (Hanya catat di Radar Anomali)</option>
                                </select>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <button type="submit" name="simpan_keamanan_absen" class="btn btn-danger btn-sm w-100 fw-bold">
                                <i class="bi bi-save me-1"></i>Simpan Aturan
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <script>
            function tambahIpSekarang() {
                var inp = document.getElementById('daftarIpKantor');
                var ipNow = <?= json_encode($ip_admin_now); ?>;
                if (!inp || !ipNow) return;
                var cur = inp.value.trim();
                if (cur === '') inp.value = ipNow;
                else if (cur.indexOf(ipNow) === -1) inp.value = cur + ', ' + ipNow;
            }
            </script>

            <div class="row g-4 mb-4">
                <!-- Form Tambah Titik Lokasi -->
                <div class="col-lg-5">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold py-3">Tambah Titik Lokasi Baru</div>
                        <div class="card-body">
                            <form method="POST">
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Nama Lokasi / Kampus</label>
                                    <input type="text" name="nama_lokasi" class="form-control" placeholder="Contoh: Kampus Margadana" required>
                                </div>
                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Keterangan / Alamat</label>
                                    <textarea name="alamat" class="form-control" rows="2" placeholder="Opsional"></textarea>
                                </div>

                                <div class="mb-3 p-2 bg-light rounded border">
                                    <label class="form-label fw-semibold small mb-1 text-primary">
                                        Tempel Koordinat / Link Google Maps (Opsional)
                                    </label>
                                    <div class="input-group input-group-sm">
                                        <input type="text" id="paste_gmaps" class="form-control" placeholder="Paste -6.8685, 109.1072 atau URL Maps...">
                                        <button type="button" class="btn btn-primary" onclick="ekstrakGmaps()">Terapkan</button>
                                    </div>
                                    <div class="form-text" style="font-size: 11px;">Klik kanan titik di Google Maps &rarr; salin koordinat &rarr; tempel di sini.</div>
                                </div>

                                <div class="mb-2 d-flex justify-content-between align-items-center">
                                    <label class="form-label mb-0 fw-semibold small">Titik Koordinat GPS</label>
                                    <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="ambilGPS('lat_tambah', 'lng_tambah', true)">
                                        📍 Ambil Lokasi Saat Ini
                                    </button>
                                </div>

                                <div class="row g-2 mb-3">
                                    <div class="col-6">
                                        <input type="text" id="lat_tambah" name="latitude" class="form-control form-control-sm" placeholder="Latitude (-6.86...)" required onchange="sinkronPetaDariInput()">
                                    </div>
                                    <div class="col-6">
                                        <input type="text" id="lng_tambah" name="longitude" class="form-control form-control-sm" placeholder="Longitude (109.10...)" required onchange="sinkronPetaDariInput()">
                                    </div>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label fw-semibold small">Radius Toleransi (Meter)</label>
                                    <div class="input-group">
                                        <input type="number" id="radius_tambah" name="radius" class="form-control" value="100" min="5" max="5000" required oninput="updateRadiusPeta()">
                                        <span class="input-group-text">meter</span>
                                    </div>
                                    <div class="form-text">Jarak maksimal pegawai dapat melakukan absen dari titik pusat (lingkaran biru di peta).</div>
                                </div>

                                <div class="mb-4">
                                    <label class="form-label fw-semibold small">IP / Subnet WiFi Kampus Ini (Opsional)</label>
                                    <input type="text" name="ip_wifi" class="form-control form-control-sm" placeholder="Contoh: 103.xx.xx.xx atau 192.168.10.*">
                                    <div class="form-text" style="font-size: 11px;">Isi IP WiFi khusus kampus ini (jika kosong, mengikuti IP global di atas).</div>
                                </div>

                                <button type="submit" name="tambah" class="btn btn-primary w-100 fw-bold">Simpan Lokasi</button>
                            </form>
                        </div>
                    </div>
                </div>

                <!-- Peta Interaktif Penentuan Titik -->
                <div class="col-lg-7">
                    <div class="card border-0 shadow-sm h-100">
                        <div class="card-header bg-white fw-bold py-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <span>Pilih Titik Lokasi pada Peta</span>
                            <div class="input-group input-group-sm" style="max-width: 280px;">
                                <input type="text" id="cari_tempat" class="form-control" placeholder="Cari kampus / alamat..." onkeypress="if(event.key==='Enter'){event.preventDefault(); cariAlamat();}">
                                <button type="button" class="btn btn-outline-primary" onclick="cariAlamat()">Cari</button>
                            </div>
                        </div>
                        <div class="card-body">
                            <div id="petaLokasi"></div>
                            <div class="mt-2 small text-muted">
                                <b>Petunjuk:</b> Klik di mana saja pada peta atau geser pin biru untuk mengisi Latitude &amp; Longitude secara otomatis.
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabel Daftar Titik Lokasi -->
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white fw-bold py-3">Daftar Titik Lokasi Absen</div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3" width="50">No</th>
                                    <th>Nama Lokasi</th>
                                    <th>Keterangan / Alamat</th>
                                    <th>Koordinat (Lat, Lng)</th>
                                    <th>Radius</th>
                                    <th>IP WiFi Kampus</th>
                                    <th class="text-end pe-3">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($data_lokasi and mysqli_num_rows($data_lokasi) > 0):
                                    $no = 1;
                                    while ($row = mysqli_fetch_assoc($data_lokasi)):
                                        $val_id     = $row[$col_id] ?? 0;
                                        $val_nama   = $row[$col_nama] ?? '-';
                                        $val_alamat = ($col_alamat !== '') ? ($row[$col_alamat] ?? '') : '';
                                        $val_lat    = $row[$col_lat] ?? '0';
                                        $val_lng    = $row[$col_lng] ?? '0';
                                        $val_rad     = (int)($row[$col_rad] ?? 100);
                                        $val_ip_wifi = trim($row['ip_wifi'] ?? '');
                                ?>
                                <tr>
                                    <td class="ps-3"><?= $no++; ?></td>
                                    <td class="fw-bold"><?= htmlspecialchars($val_nama); ?></td>
                                    <td><small class="text-muted"><?= htmlspecialchars($val_alamat ?: '-'); ?></small></td>
                                    <td>
                                        <code><?= htmlspecialchars($val_lat); ?>, <?= htmlspecialchars($val_lng); ?></code>
                                        <a href="https://www.google.com/maps?q=<?= urlencode($val_lat . ',' . $val_lng); ?>" target="_blank" class="ms-1 text-decoration-none" title="Buka di Google Maps">↗</a>
                                    </td>
                                    <td><span class="badge bg-info text-dark"><?= $val_rad; ?> meter</span></td>
                                    <td><small><?= $val_ip_wifi !== '' ? '<code>' . htmlspecialchars($val_ip_wifi) . '</code>' : '<span class="text-muted">Ikut Global</span>'; ?></small></td>
                                    <td class="text-end pe-3 text-nowrap">
                                        <button type="button" class="btn btn-outline-primary btn-sm" onclick="lihatDiPeta(<?= (float)$val_lat; ?>, <?= (float)$val_lng; ?>, <?= $val_rad; ?>)">
                                            Cek Peta
                                        </button>
                                        <button type="button" class="btn btn-warning btn-sm" data-bs-toggle="modal" data-bs-target="#modalEdit<?= $val_id; ?>">
                                            Edit
                                        </button>
                                        <a href="?hapus=<?= $val_id; ?>" class="btn btn-danger btn-sm" onclick="return confirm('Hapus titik lokasi ini?')">Hapus</a>
                                    </td>
                                </tr>

                                <!-- Modal Edit Lokasi -->
                                <div class="modal fade modal-edit-lokasi" id="modalEdit<?= $val_id; ?>" data-lok-id="<?= $val_id; ?>" tabindex="-1" aria-hidden="true">
                                    <div class="modal-dialog modal-lg">
                                        <div class="modal-content">
                                            <form method="POST">
                                                <div class="modal-header">
                                                    <h5 class="modal-title fw-bold">Edit Titik Lokasi</h5>
                                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                                </div>
                                                <div class="modal-body">
                                                    <input type="hidden" name="id_lokasi" value="<?= $val_id; ?>">
                                                    <div class="mb-3">
                                                        <label class="form-label fw-semibold">Nama Lokasi / Kampus</label>
                                                        <input type="text" name="nama_lokasi" class="form-control" value="<?= htmlspecialchars($val_nama); ?>" required>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label fw-semibold">Keterangan / Alamat</label>
                                                        <textarea name="alamat" class="form-control" rows="2"><?= htmlspecialchars($val_alamat); ?></textarea>
                                                    </div>
                                                    <div class="mb-2 d-flex justify-content-between align-items-center flex-wrap gap-2">
                                                        <label class="form-label mb-0 fw-semibold small">Peta Perbaikan Titik Koordinat <span class="text-muted fw-normal">(klik peta atau geser pin biru)</span></label>
                                                        <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-2" onclick="ambilGPS('lat_edit_<?= $val_id; ?>', 'lng_edit_<?= $val_id; ?>', false, <?= $val_id; ?>)">
                                                            📍 Ambil Lokasi Saat Ini
                                                        </button>
                                                    </div>
                                                    <div id="peta_edit_<?= $val_id; ?>" class="mb-2 border rounded" style="height: 240px; width: 100%;"></div>
                                                    <div class="row g-2 mb-3">
                                                        <div class="col-6">
                                                            <label class="form-label small text-muted mb-0">Latitude</label>
                                                            <input type="text" id="lat_edit_<?= $val_id; ?>" name="latitude" class="form-control form-control-sm" value="<?= htmlspecialchars($val_lat); ?>" oninput="sinkronPetaEdit(<?= $val_id; ?>)" required>
                                                        </div>
                                                        <div class="col-6">
                                                            <label class="form-label small text-muted mb-0">Longitude</label>
                                                            <input type="text" id="lng_edit_<?= $val_id; ?>" name="longitude" class="form-control form-control-sm" value="<?= htmlspecialchars($val_lng); ?>" oninput="sinkronPetaEdit(<?= $val_id; ?>)" required>
                                                        </div>
                                                    </div>
                                                    <div class="mb-3">
                                                        <label class="form-label fw-semibold">Radius Toleransi (Meter)</label>
                                                        <div class="input-group">
                                                            <input type="number" id="rad_edit_<?= $val_id; ?>" name="radius" class="form-control" value="<?= $val_rad; ?>" min="5" max="5000" oninput="sinkronPetaEdit(<?= $val_id; ?>)" required>
                                                            <span class="input-group-text">meter</span>
                                                        </div>
                                                    </div>
                                                    <div class="mb-0">
                                                        <label class="form-label fw-semibold">IP / Subnet WiFi Kampus Ini (Opsional)</label>
                                                        <input type="text" name="ip_wifi" class="form-control form-control-sm" value="<?= htmlspecialchars($val_ip_wifi); ?>" placeholder="Contoh: 103.xx.xx.xx, 192.168.10.*">
                                                        <div class="form-text" style="font-size:11px;">Jika diisi, absen WFO di kampus ini hanya diizinkan dari IP WiFi tersebut.</div>
                                                    </div>
                                                </div>
                                                <div class="modal-footer">
                                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Batal</button>
                                                    <button type="submit" name="edit" class="btn btn-primary">Simpan Perubahan</button>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                                <?php endwhile; else: ?>
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4">Belum ada titik lokasi absen. Silakan klik pada peta di atas lalu simpan.</td>
                                </tr>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
const startLat = -6.868500;
const startLng = 109.107200;

const map = L.map('petaLokasi').setView([startLat, startLng], 16);
L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
    maxZoom: 19,
    attribution: '&copy; OpenStreetMap'
}).addTo(map);

let marker = L.marker([startLat, startLng], { draggable: true }).addTo(map);
let circle = L.circle([startLat, startLng], {
    color: '#0d6efd',
    fillColor: '#0d6efd',
    fillOpacity: 0.2,
    radius: 100
}).addTo(map);

function terapkanKoordinatKeForm(lat, lng, fokusPeta = true) {
    const latFix = parseFloat(lat).toFixed(6);
    const lngFix = parseFloat(lng).toFixed(6);
    document.getElementById('lat_tambah').value = latFix;
    document.getElementById('lng_tambah').value = lngFix;
    marker.setLatLng([latFix, lngFix]);
    circle.setLatLng([latFix, lngFix]);
    updateRadiusPeta();
    if (fokusPeta) {
        map.setView([latFix, lngFix], 17);
    }
}

function updateRadiusPeta() {
    const r = parseInt(document.getElementById('radius_tambah').value) || 100;
    circle.setRadius(r);
}

map.on('click', function(e) {
    terapkanKoordinatKeForm(e.latlng.lat, e.latlng.lng, false);
});

marker.on('dragend', function() {
    const pos = marker.getLatLng();
    terapkanKoordinatKeForm(pos.lat, pos.lng, false);
});

function sinkronPetaDariInput() {
    const lat = parseFloat(document.getElementById('lat_tambah').value);
    const lng = parseFloat(document.getElementById('lng_tambah').value);
    if (!isNaN(lat) && !isNaN(lng)) {
        terapkanKoordinatKeForm(lat, lng, true);
    }
}

function ekstrakGmaps() {
    const val = document.getElementById('paste_gmaps').value.trim();
    if (!val) return;
    const match = val.match(/(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)/);
    if (match) {
        terapkanKoordinatKeForm(match[1], match[2], true);
    } else {
        alert('Format koordinat tidak dikenali. Contoh: -6.8685, 109.1072');
    }
}

function ambilGPS(idLat, idLng, updatePetaUtama, idEditLokasi = 0) {
    if (!navigator.geolocation) {
        alert('Browser Anda tidak mendukung fitur GPS.');
        return;
    }
    navigator.geolocation.getCurrentPosition(
        function(pos) {
            const lat = pos.coords.latitude.toFixed(6);
            const lng = pos.coords.longitude.toFixed(6);
            document.getElementById(idLat).value = lat;
            document.getElementById(idLng).value = lng;
            if (updatePetaUtama) {
                terapkanKoordinatKeForm(lat, lng, true);
            } else if (idEditLokasi > 0) {
                sinkronPetaEdit(idEditLokasi);
            }
        },
        function() {
            alert('Gagal mengambil lokasi otomatis. Silakan klik langsung titik lokasi pada peta atau tempel koordinat dari Google Maps.');
        },
        { enableHighAccuracy: true, timeout: 8000 }
    );
}

function cariAlamat() {
    const q = document.getElementById('cari_tempat').value.trim();
    if (!q) return;
    fetch('https://nominatim.openstreetmap.org/search?format=json&q=' + encodeURIComponent(q))
        .then(r => r.json())
        .then(data => {
            if (data && data.length > 0) {
                terapkanKoordinatKeForm(data[0].lat, data[0].lon, true);
            } else {
                alert('Alamat tidak ditemukan. Silakan klik langsung titik lokasinya pada peta.');
            }
        })
        .catch(() => alert('Pencarian gagal, pastikan internet aktif.'));
}

function lihatDiPeta(lat, lng, rad) {
    document.getElementById('radius_tambah').value = rad;
    terapkanKoordinatKeForm(lat, lng, true);
    window.scrollTo({ top: 0, behavior: 'smooth' });
}

const petaEditStore = {};
function inisialisasiPetaEdit(idLok) {
    const latEl = document.getElementById('lat_edit_' + idLok);
    const lngEl = document.getElementById('lng_edit_' + idLok);
    const radEl = document.getElementById('rad_edit_' + idLok);
    const cont  = document.getElementById('peta_edit_' + idLok);
    if (!latEl || !lngEl || !cont) return;

    const lat = !isNaN(parseFloat(latEl.value)) ? parseFloat(latEl.value) : startLat;
    const lng = !isNaN(parseFloat(lngEl.value)) ? parseFloat(lngEl.value) : startLng;
    const rad = radEl && !isNaN(parseInt(radEl.value)) ? parseInt(radEl.value) : 100;

    if (!petaEditStore[idLok]) {
        const mEdit = L.map(cont).setView([lat, lng], 17);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap'
        }).addTo(mEdit);

        const mkEdit = L.marker([lat, lng], { draggable: true }).addTo(mEdit);
        const crEdit = L.circle([lat, lng], {
            color: '#0d6efd',
            fillColor: '#0d6efd',
            fillOpacity: 0.2,
            radius: rad
        }).addTo(mEdit);

        const updateKoordEdit = function(la, ln) {
            const laFix = parseFloat(la).toFixed(6);
            const lnFix = parseFloat(ln).toFixed(6);
            latEl.value = laFix;
            lngEl.value = lnFix;
            mkEdit.setLatLng([laFix, lnFix]);
            crEdit.setLatLng([laFix, lnFix]);
        };

        mEdit.on('click', function(ev) {
            updateKoordEdit(ev.latlng.lat, ev.latlng.lng);
        });
        mkEdit.on('dragend', function() {
            const pos = mkEdit.getLatLng();
            updateKoordEdit(pos.lat, pos.lng);
        });

        petaEditStore[idLok] = { map: mEdit, marker: mkEdit, circle: crEdit };
    } else {
        const item = petaEditStore[idLok];
        item.marker.setLatLng([lat, lng]);
        item.circle.setLatLng([lat, lng]);
        item.circle.setRadius(rad);
        item.map.setView([lat, lng], 17);
    }

    setTimeout(function() {
        petaEditStore[idLok].map.invalidateSize();
    }, 180);
}

function sinkronPetaEdit(idLok) {
    const item = petaEditStore[idLok];
    if (!item) return;
    const lat = parseFloat(document.getElementById('lat_edit_' + idLok)?.value);
    const lng = parseFloat(document.getElementById('lng_edit_' + idLok)?.value);
    const rad = parseInt(document.getElementById('rad_edit_' + idLok)?.value) || 100;
    if (!isNaN(lat) && !isNaN(lng)) {
        item.marker.setLatLng([lat, lng]);
        item.circle.setLatLng([lat, lng]);
        item.map.setView([lat, lng]);
    }
    item.circle.setRadius(rad);
}

document.querySelectorAll('.modal-edit-lokasi').forEach(function(mdl) {
    mdl.addEventListener('shown.bs.modal', function() {
        const idLok = parseInt(mdl.getAttribute('data-lok-id')) || 0;
        if (idLok > 0) inisialisasiPetaEdit(idLok);
    });
});
</script>
</body>
</html>