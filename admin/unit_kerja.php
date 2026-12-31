<?php
session_start();
include '../config/koneksi.php';
include '../config/akses_role.php';

wajibAksesMenu($koneksi, 'unit_kerja');
$is_super_admin = isSuperAdmin($koneksi);
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$is_super_admin) {
    wajibSuperAdminAksi($koneksi, "unit_kerja.php");
}

$pesan_sukses = $_SESSION['flash_sukses'] ?? '';
$pesan_error  = $_SESSION['flash_error'] ?? '';
unset($_SESSION['flash_sukses'], $_SESSION['flash_error']);

// 1. Tambah / Edit Unit Kerja
if (isset($_POST['simpan_unit'])) {
    $id_edit   = (int)($_POST['id_unit'] ?? 0);
    $nama_unit = mysqli_real_escape_string($koneksi, trim($_POST['nama_unit'] ?? ''));
    $parent_id = (int)($_POST['parent_id'] ?? 0);

    if ($nama_unit === '') {
        $_SESSION['flash_error'] = "Nama unit / bagian / tim wajib diisi.";
    } else {
        $tingkat = 1;
        $pid_sql = "NULL";
        if ($parent_id > 0 && $parent_id !== $id_edit) {
            $q_par = mysqli_query($koneksi, "SELECT tingkat FROM unit_kerja WHERE id_unit='$parent_id' LIMIT 1");
            if ($q_par && $rp = mysqli_fetch_assoc($q_par)) {
                $tingkat = (int)$rp['tingkat'] + 1;
                $pid_sql = "'$parent_id'";
            }
        }
        if ($id_edit > 0) {
            if ($id_edit === 1) {
                $pid_sql = "NULL";
                $tingkat = 1;
            }
            mysqli_query($koneksi, "UPDATE unit_kerja SET nama_unit='$nama_unit', parent_id=$pid_sql, tingkat='$tingkat' WHERE id_unit='$id_edit'");
            $_SESSION['flash_sukses'] = "Unit kerja <b>" . htmlspecialchars($nama_unit) . "</b> berhasil diperbarui.";
        } else {
            mysqli_query($koneksi, "INSERT INTO unit_kerja (nama_unit, parent_id, tingkat) VALUES ('$nama_unit', $pid_sql, '$tingkat')");
            $_SESSION['flash_sukses'] = "Unit kerja <b>" . htmlspecialchars($nama_unit) . "</b> berhasil ditambahkan.";
        }
    }
    header("Location: unit_kerja.php");
    exit;
}

// 2. Hapus Unit Kerja
if (isset($_GET['hapus_unit'])) {
    if (!$is_super_admin) {
        wajibSuperAdminAksi($koneksi, "unit_kerja.php");
    }
    $id_del = (int)$_GET['hapus_unit'];
    if ($id_del <= 1) {
        $_SESSION['flash_error'] = "Unit induk utama tidak dapat dihapus.";
    } else {
        $q_p = mysqli_query($koneksi, "SELECT parent_id FROM unit_kerja WHERE id_unit='$id_del' LIMIT 1");
        $par_del = ($q_p && $rp = mysqli_fetch_assoc($q_p)) ? $rp['parent_id'] : null;
        $par_sql = $par_del ? "'" . (int)$par_del . "'" : "NULL";
        mysqli_query($koneksi, "UPDATE unit_kerja SET parent_id=$par_sql WHERE parent_id='$id_del'");
        mysqli_query($koneksi, "UPDATE pegawai SET id_unit=NULL WHERE id_unit='$id_del'");
        mysqli_query($koneksi, "UPDATE user_roles SET id_unit_kelola=NULL WHERE id_unit_kelola='$id_del'");
        mysqli_query($koneksi, "DELETE FROM unit_kerja WHERE id_unit='$id_del'");
        $_SESSION['flash_sukses'] = "Unit kerja berhasil dihapus.";
    }
    header("Location: unit_kerja.php");
    exit;
}

// 3. Penempatan Massal Pegawai ke Unit / Tim
if (isset($_POST['simpan_penempatan'])) {
    $id_unit_tujuan = (int)($_POST['id_unit_tujuan'] ?? 0);
    $peg_ids        = $_POST['pegawai_ids'] ?? [];
    if (empty($peg_ids)) {
        $_SESSION['flash_error'] = "Pilih minimal satu pegawai terlebih dahulu.";
    } else {
        $clean_ids = array_filter(array_map('intval', $peg_ids), function ($v) { return $v > 0; });
        if (!empty($clean_ids)) {
            $id_list_sql = implode(',', $clean_ids);
            $val_sql = ($id_unit_tujuan > 0) ? "'$id_unit_tujuan'" : "NULL";
            mysqli_query($koneksi, "UPDATE pegawai SET id_unit=$val_sql WHERE id_pegawai IN ($id_list_sql)");
            $_SESSION['flash_sukses'] = count($clean_ids) . " pegawai berhasil diperbarui penempatan unit kerjanya.";
        }
    }
    header("Location: unit_kerja.php");
    exit;
}

$unit_tree = getDaftarUnitTree($koneksi);
$map_unit_nama = [];
foreach ($unit_tree as $ut) {
    $map_unit_nama[(int)$ut['id_unit']] = $ut['nama_unit'];
}

// Hitung jumlah pegawai langsung di tiap unit & daftar Pimpinan aktif per unit
$cnt_peg_unit = [];
$qc = @mysqli_query($koneksi, "SELECT COALESCE(id_unit, 0) AS uid, COUNT(*) AS jml FROM pegawai GROUP BY COALESCE(id_unit, 0)");
if ($qc) {
    while ($rc = mysqli_fetch_assoc($qc)) {
        $cnt_peg_unit[(int)$rc['uid']] = (int)$rc['jml'];
    }
}
$pimpinan_per_unit = [];
$qp_u = @mysqli_query($koneksi, "SELECT COALESCE(ur.id_unit_kelola, 1) AS uid, p.nama
    FROM user_roles ur
    INNER JOIN pegawai p ON ur.id_pegawai = p.id_pegawai
    WHERE ur.kode_role = 'pimpinan'
    ORDER BY p.nama ASC");
if ($qp_u) {
    while ($rpu = mysqli_fetch_assoc($qp_u)) {
        $pimpinan_per_unit[(int)$rpu['uid']][] = $rpu['nama'];
    }
}

$q_peg_all = mysqli_query($koneksi, "SELECT p.id_pegawai, p.nip, p.nama, p.id_unit, p.status_kepegawaian, j.nama_jabatan, u.nama_unit
    FROM pegawai p
    LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan
    LEFT JOIN unit_kerja u ON p.id_unit = u.id_unit
    ORDER BY p.nama ASC");
$peg_list = [];
if ($q_peg_all) {
    while ($rp = mysqli_fetch_assoc($q_peg_all)) {
        $peg_list[] = $rp;
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Struktur Unit Kerja &amp; Bawahan - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container-fluid">
    <div class="row">
        <?php include 'sidebar.php'; ?>

        <div class="col-md-10 p-4" style="min-width: 0;">
            <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
                <div>
                    <h4 class="fw-bold mb-0"><i class="bi bi-diagram-3 text-primary me-2"></i>Struktur Unit Kerja &amp; Penempatan Bawahan</h4>
                    <small class="text-muted">Atur hierarki Bagian / Tim (Direktur &rarr; Kabag Umum &amp; Kabag Akademik &rarr; Ketua Tim) agar Pimpinan hanya melihat bawahannya</small>
                </div>
                <div class="d-flex flex-wrap gap-2">
                    <a href="manajemen_role.php" class="btn btn-outline-primary btn-sm fw-semibold">
                        <i class="bi bi-shield-lock me-1"></i>Atur Lingkup Pimpinan &rarr;
                    </a>
                </div>
            </div>

            <?php if ($pesan_sukses !== ''): ?>
                <div class="alert alert-success alert-dismissible fade show py-2 small"><?= $pesan_sukses; ?><button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>
            <?php if ($pesan_error !== ''): ?>
                <div class="alert alert-danger alert-dismissible fade show py-2 small"><?= $pesan_error; ?><button type="button" class="btn-close btn-sm" data-bs-dismiss="alert"></button></div>
            <?php endif; ?>

            <div class="row g-3">
                <!-- Kiri: Kelola Struktur Pohon Unit -->
                <div class="col-lg-5">
                    <div id="cardFormUnit" class="card border-0 shadow-sm mb-3">
                        <div class="card-header bg-white fw-bold py-2">
                            <span id="judulFormUnit">Tambah Unit / Bagian / Tim Baru</span>
                        </div>
                        <div class="card-body">
                            <form method="POST" class="row g-2">
                                <input type="hidden" name="id_unit" id="inp_id_unit" value="0">
                                <div class="col-12">
                                    <label class="form-label small fw-semibold mb-1">Nama Unit / Bagian / Tim</label>
                                    <input type="text" name="nama_unit" id="inp_nama_unit" class="form-control form-control-sm" placeholder="cth: Tim Kepegawaian &amp; Organisasi" required>
                                </div>
                                <div class="col-12">
                                    <label class="form-label small fw-semibold mb-1">Induk / Atasan Langsung</label>
                                    <select name="parent_id" id="inp_parent_id" class="form-select form-select-sm">
                                        <option value="1">-- Di bawah PKTJ Tegal (Bagian / Kabag) --</option>
                                        <?php foreach ($unit_tree as $ut): ?>
                                            <option value="<?= (int)$ut['id_unit']; ?>">
                                                <?= str_repeat('— ', (int)$ut['depth']); ?><?= htmlspecialchars($ut['nama_unit']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                    <small class="text-muted" style="font-size:11px;">Contoh: Pilih <b>Bagian Umum</b> sebagai induk jika membuat Tim di bawah Kabag Umum.</small>
                                </div>
                                <div class="col-12 d-flex gap-2 mt-2">
                                    <button type="submit" name="simpan_unit" class="btn btn-primary btn-sm fw-bold flex-grow-1">Simpan Unit</button>
                                    <button type="button" class="btn btn-light btn-sm border d-none" id="btnBatalEditUnit" onclick="resetFormUnit()">Batal</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="card border-0 shadow-sm">
                        <div class="card-header bg-white fw-bold py-2 d-flex justify-content-between align-items-center">
                            <span>Hierarki Unit Kerja</span>
                            <span class="badge bg-secondary-subtle text-secondary">Belum ada unit: <?= $cnt_peg_unit[0] ?? 0; ?> org</span>
                        </div>
                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                                    <thead class="table-light">
                                        <tr>
                                            <th class="ps-3">Unit / Bagian / Tim</th>
                                            <th class="text-center" width="75">Pegawai</th>
                                            <th class="text-end pe-3" width="110">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($unit_tree as $ut):
                                            $uid = (int)$ut['id_unit'];
                                            $pad = (int)$ut['depth'] * 18;
                                            $jml_u = $cnt_peg_unit[$uid] ?? 0;
                                        ?>
                                        <tr>
                                            <td class="ps-3">
                                                <div style="padding-left: <?= $pad; ?>px;">
                                                    <?php if ($ut['depth'] > 0): ?><span class="text-muted me-1">&lfloor;</span><?php endif; ?>
                                                    <span class="<?= $ut['depth'] === 0 ? 'fw-bold text-primary' : ($ut['depth'] === 1 ? 'fw-bold' : ''); ?>">
                                                        <?= htmlspecialchars($ut['nama_unit']); ?>
                                                    </span>
                                                    <?php if (!empty($pimpinan_per_unit[$uid])): ?>
                                                        <div class="text-muted" style="font-size: 11px;">
                                                            <i class="bi bi-person-badge text-primary me-1"></i><?= htmlspecialchars(implode(', ', $pimpinan_per_unit[$uid])); ?>
                                                        </div>
                                                    <?php endif; ?>
                                                </div>
                                            </td>
                                            <td class="text-center">
                                                <span class="badge bg-info-subtle text-info-emphasis"><?= $jml_u; ?></span>
                                            </td>
                                            <td class="text-end pe-3 text-nowrap">
                                                <button type="button" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:11.5px;"
                                                    onclick='editUnit(<?= $uid; ?>, <?= json_encode($ut["nama_unit"], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>, <?= (int)($ut["parent_id"] ?? 0); ?>)'>Edit</button>
                                                <?php if ($uid > 1): ?>
                                                    <a href="unit_kerja.php?hapus_unit=<?= $uid; ?>" class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:11.5px;"
                                                       onclick="return confirm('Hapus unit ini? Pegawai di dalamnya akan dikosongkan unitnya.');">Hapus</a>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Kanan: Penempatan Pegawai ke Unit / Tim -->
                <div class="col-lg-7">
                    <div class="card border-0 shadow-sm">
                        <form method="POST">
                            <div class="card-header bg-white py-2">
                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                                    <span class="fw-bold">Penempatan Pegawai ke Unit / Tim (<?= count($peg_list); ?> Orang)</span>
                                    <div class="d-flex flex-wrap gap-1">
                                        <select id="filterUnitPeg" class="form-select form-select-sm" style="width: 175px;" onchange="filterPegUnit()">
                                            <option value="ALL">Semua Unit</option>
                                            <option value="0">Belum Punya Unit (<?= $cnt_peg_unit[0] ?? 0; ?>)</option>
                                            <?php foreach ($unit_tree as $ut): ?>
                                                <option value="<?= (int)$ut['id_unit']; ?>">
                                                    <?= str_repeat('— ', (int)$ut['depth']); ?><?= htmlspecialchars($ut['nama_unit']); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <input type="text" id="cariPegUnit" class="form-control form-control-sm" style="width: 185px;" placeholder="Cari Nama / NIP..." oninput="filterPegUnit()">
                                    </div>
                                </div>
                                <div class="d-flex flex-wrap align-items-center gap-2 bg-light p-2 rounded border">
                                    <select name="id_unit_tujuan" class="form-select form-select-sm flex-grow-1" required>
                                        <option value="">-- Pilih Unit / Tim Tujuan --</option>
                                        <?php foreach ($unit_tree as $ut): ?>
                                            <option value="<?= (int)$ut['id_unit']; ?>">
                                                <?= str_repeat('— ', (int)$ut['depth']); ?><?= htmlspecialchars($ut['nama_unit']); ?>
                                            </option>
                                        <?php endforeach; ?>
                                        <option value="0">[Kosongkan Unit Pegawai]</option>
                                    </select>
                                    <button type="submit" name="simpan_penempatan" class="btn btn-success btn-sm fw-bold text-nowrap">
                                        <i class="bi bi-check2-circle me-1"></i>Terapkan ke Pegawai Tercentang
                                    </button>
                                </div>
                            </div>
                            <div class="card-body p-0">
                                <div class="table-responsive table-scroll-sticky">
                                    <table class="table table-hover align-middle mb-0" style="font-size: 13px;">
                                        <thead>
                                            <tr>
                                                <th class="text-center ps-3" width="42">
                                                    <input type="checkbox" class="form-check-input" id="chkAllPegUnit" onclick="toggleAllPegUnit(this)">
                                                </th>
                                                <th>Nama &amp; NIP</th>
                                                <th>Jabatan</th>
                                                <th>Unit / Tim Saat Ini</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            <?php foreach ($peg_list as $p):
                                                $uid_p = (int)($p['id_unit'] ?? 0);
                                            ?>
                                            <tr class="baris-peg-unit" data-unit="<?= $uid_p; ?>">
                                                <td class="text-center ps-3">
                                                    <input type="checkbox" class="form-check-input chk-peg-unit" name="pegawai_ids[]" value="<?= (int)$p['id_pegawai']; ?>">
                                                </td>
                                                <td>
                                                    <div class="fw-bold"><?= htmlspecialchars($p['nama']); ?></div>
                                                    <small class="text-muted"><?= htmlspecialchars($p['nip']); ?></small>
                                                </td>
                                                <td class="small"><?= htmlspecialchars($p['nama_jabatan'] ?? '-'); ?></td>
                                                <td>
                                                    <?php if ($uid_p > 0 && !empty($p['nama_unit'])): ?>
                                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle"><?= htmlspecialchars($p['nama_unit']); ?></span>
                                                    <?php else: ?>
                                                        <span class="badge bg-light text-muted border">Belum diatur</span>
                                                    <?php endif; ?>
                                                </td>
                                            </tr>
                                            <?php endforeach; ?>
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
function editUnit(id, nama, parentId) {
    document.getElementById('judulFormUnit').textContent = 'Edit Unit Kerja: ' + nama;
    document.getElementById('inp_id_unit').value = id;
    var inpNama = document.getElementById('inp_nama_unit');
    inpNama.value = nama;
    document.getElementById('inp_parent_id').value = parentId || 1;
    document.getElementById('inp_parent_id').disabled = (id === 1);
    document.getElementById('btnBatalEditUnit').classList.remove('d-none');
    var card = document.getElementById('cardFormUnit');
    if (card) {
        card.classList.add('border', 'border-primary', 'border-2');
        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
    setTimeout(function() { inpNama.focus(); inpNama.select(); }, 350);
}
function resetFormUnit() {
    document.getElementById('judulFormUnit').textContent = 'Tambah Unit / Bagian / Tim Baru';
    document.getElementById('inp_id_unit').value = 0;
    document.getElementById('inp_nama_unit').value = '';
    document.getElementById('inp_parent_id').value = 1;
    document.getElementById('inp_parent_id').disabled = false;
    document.getElementById('btnBatalEditUnit').classList.add('d-none');
    var card = document.getElementById('cardFormUnit');
    if (card) card.classList.remove('border', 'border-primary', 'border-2');
}
function filterPegUnit() {
    var fUnit = document.getElementById('filterUnitPeg').value;
    var q = (document.getElementById('cariPegUnit').value || '').toLowerCase().trim();
    document.querySelectorAll('.baris-peg-unit').forEach(function(tr) {
        var u = tr.getAttribute('data-unit') || '0';
        var txt = (tr.textContent || '').toLowerCase();
        var okU = (fUnit === 'ALL' || u === fUnit);
        var okQ = (q === '' || txt.indexOf(q) !== -1);
        tr.style.display = (okU && okQ) ? '' : 'none';
    });
}
function toggleAllPegUnit(master) {
    document.querySelectorAll('.baris-peg-unit').forEach(function(tr) {
        if (tr.style.display !== 'none') {
            var chk = tr.querySelector('.chk-peg-unit');
            if (chk) chk.checked = master.checked;
        }
    });
}
</script>
</body>
</html>
