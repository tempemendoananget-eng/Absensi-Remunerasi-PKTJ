<?php
session_start();
include '../config/koneksi.php';
include '../config/keamanan_absensi.php';
include '../config/pengajuan_helper.php';

if (empty($_SESSION['status']) || $_SESSION['status'] !== 'login' || empty($_SESSION['id_pegawai'])) {
    header("Location: ../auth/login.php");
    exit;
}

date_default_timezone_set('Asia/Jakarta');
$id_pegawai = (int)$_SESSION['id_pegawai'];
$tanggal    = date('Y-m-d');

$q_peg = mysqli_query($koneksi, "SELECT p.*, j.nama_jabatan FROM pegawai p LEFT JOIN jabatan j ON p.id_jabatan = j.id_jabatan WHERE p.id_pegawai='$id_pegawai' LIMIT 1");
$pegawai = ($q_peg && mysqli_num_rows($q_peg) > 0) ? mysqli_fetch_assoc($q_peg) : [];

$pesan_sukses = $_SESSION['flash_pg_ok'] ?? '';
unset($_SESSION['flash_pg_ok']);
$pesan_error  = '';

// Proses kirim pengajuan baru
if (isset($_POST['kirim_pengajuan'])) {
    $res = prosesPengajuanKetidakhadiran($koneksi, $id_pegawai, $_POST, $_FILES);
    if ($res['ok']) {
        $_SESSION['flash_pg_ok'] = $res['msg'];
        header("Location: pengajuan.php");
        exit;
    } else {
        $pesan_error = $res['msg'];
    }
}

// Proses batalkan pengajuan yang masih Menunggu
if (isset($_POST['batal_pengajuan'])) {
    $id_ab_del = (int)($_POST['id_absensi'] ?? 0);
    if ($id_ab_del > 0) {
        $q_cek_del = mysqli_query($koneksi, "SELECT id_absensi, tanggal, status_kerja, status_verif, file_dukung
                                             FROM absensi
                                             WHERE id_absensi='$id_ab_del' AND id_pegawai='$id_pegawai'
                                               AND status_kerja IN ('WFH','WFA','Dinas Luar','Dinas Dalam','Izin','Sakit','Cuti')
                                             LIMIT 1");
        if ($q_cek_del && mysqli_num_rows($q_cek_del) > 0) {
            $r_del = mysqli_fetch_assoc($q_cek_del);
            if (($r_del['status_verif'] ?? 'Menunggu') === 'Menunggu') {
                mysqli_query($koneksi, "DELETE FROM absensi WHERE id_absensi='$id_ab_del' AND id_pegawai='$id_pegawai' LIMIT 1");
                $_SESSION['flash_pg_ok'] = "Pengajuan <b>" . htmlspecialchars($r_del['status_kerja']) . "</b> tanggal <b>" . date('d/m/Y', strtotime($r_del['tanggal'])) . "</b> berhasil dibatalkan.";
                header("Location: pengajuan.php");
                exit;
            } else {
                $pesan_error = "Pengajuan yang sudah diproses Admin tidak dapat dibatalkan.";
            }
        }
    }
}

// Filter riwayat pengajuan
$filter_bulan = trim((string)($_GET['bulan'] ?? ''));
$where_bulan  = '';
if (preg_match('/^\d{4}-\d{2}$/', $filter_bulan)) {
    $fb_esc = mysqli_real_escape_string($koneksi, $filter_bulan);
    $where_bulan = " AND tanggal LIKE '$fb_esc%'";
}

$q_riwayat = mysqli_query($koneksi, "
    SELECT id_absensi, tanggal, status_kerja, keterangan, file_dukung, status_verif, catatan_verif
    FROM absensi
    WHERE id_pegawai='$id_pegawai'
      AND status_kerja IN ('WFH','WFA','Dinas Luar','Dinas Dalam','Izin','Sakit','Cuti')
      $where_bulan
    ORDER BY tanggal DESC, id_absensi DESC
    LIMIT 60
");
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pengajuan WFH, WFA, Cuti &amp; Dinas - SIAP PKTJ</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.0/font/bootstrap-icons.css">
</head>
<body>
<?php include 'navbar_pegawai.php'; ?>

<div class="container pb-5">
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h4 class="fw-bold mb-0">Pengajuan WFH / WFA, Cuti &amp; Dinas</h4>
            <small class="text-muted">Ajukan ketidakhadiran atau kerja fleksibel jauh-jauh hari kapan saja tanpa menunggu jadwal hari H</small>
        </div>
        <a href="dashboard.php" class="btn btn-outline-primary btn-sm rounded-pill px-3">
            <i class="bi bi-arrow-left me-1"></i>Kembali ke Beranda
        </a>
    </div>

    <?php if ($pesan_sukses !== ''): ?>
        <div class="alert alert-success border-0 shadow-sm py-2 small"><?= $pesan_sukses; ?></div>
    <?php endif; ?>
    <?php if ($pesan_error !== ''): ?>
        <div class="alert alert-danger border-0 shadow-sm py-2 small"><?= $pesan_error; ?></div>
    <?php endif; ?>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3">
                    <h6 class="fw-bold mb-0 text-primary"><i class="bi bi-calendar2-plus me-2"></i>Form Pengajuan Jadwal</h6>
                </div>
                <div class="card-body">
                    <form method="POST" enctype="multipart/form-data">
                        <?= csrfField(); ?>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Jenis Pengajuan <span class="text-danger">*</span></label>
                            <select name="status_kerja" id="pg_status_kerja" class="form-select" onchange="aturTampilanPengajuan()" required>
                                <option value="WFH">WFH — Work From Home</option>
                                <option value="WFA">WFA — Work From Anywhere</option>
                                <option value="Dinas Luar">Dinas Luar (DL)</option>
                                <option value="Dinas Dalam">Dinas Dalam (DD)</option>
                                <option value="Izin">Izin</option>
                                <option value="Sakit">Sakit</option>
                                <option value="Cuti">Cuti</option>
                            </select>
                        </div>

                        <!-- Blok Pilih Tanggal Acak Khusus WFH / WFA -->
                        <div id="pg_blok_tanggal_acak" class="mb-3">
                            <div class="p-3 bg-light border rounded-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <span class="fw-bold text-dark small"><i class="bi bi-calendar2-check me-1 text-primary"></i>Pilih Tanggal WFH / WFA</span>
                                    <span class="badge bg-primary-subtle text-primary rounded-pill"><span id="pg_jml_tgl_acak">1</span> dipilih</span>
                                </div>
                                <div class="d-flex flex-wrap gap-1 mb-2">
                                    <?php
                                    $nama_hari_id = [1 => 'Sen', 2 => 'Sel', 3 => 'Rab', 4 => 'Kam', 5 => 'Jum', 6 => 'Sab', 7 => 'Min'];
                                    $is_shift_pgw = (strtolower(trim((string)($pegawai['tipe_kerja'] ?? ''))) === 'shift');
                                    $cnt_btn = 0;
                                    for ($off = 0; $off < 21 && $cnt_btn < 6; $off++) {
                                        $ts_btn = strtotime("+$off day", strtotime($tanggal));
                                        $n_hari = (int)date('N', $ts_btn);
                                        if (!$is_shift_pgw && $n_hari > 5) continue;
                                        $tgl_btn = date('Y-m-d', $ts_btn);
                                        $cnt_btn++;
                                    ?>
                                        <button type="button" class="btn btn-outline-primary btn-sm rounded-pill py-1 px-2 pg-btn-tgl-acak" data-tgl="<?= $tgl_btn; ?>" onclick="pgToggleTanggalAcak('<?= $tgl_btn; ?>')" style="font-size: 11.5px;">
                                            <?= $nama_hari_id[$n_hari]; ?> <?= date('d/m', $ts_btn); ?>
                                        </button>
                                    <?php } ?>
                                </div>
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <small class="text-muted text-nowrap">Tambah tanggal lain:</small>
                                    <input type="date" id="pg_picker_tgl_acak" class="form-control form-control-sm" value="<?= $tanggal; ?>" onchange="pgTambahTanggalDariPicker()">
                                </div>
                                <div id="pg_chip_tanggal_acak" class="d-flex flex-wrap gap-1 mb-1"></div>
                                <input type="hidden" name="tanggal_acak_list" id="pg_tanggal_acak_list" value="<?= $tanggal; ?>">
                                <small class="text-muted d-block" style="font-size: 11.5px;">
                                    Bisa pilih banyak tanggal sekaligus untuk minggu depan atau bulan depan. Pada hari H setelah disetujui Admin, tetap wajib <b>Absen Masuk &amp; Pulang</b>.
                                </small>
                            </div>
                        </div>

                        <!-- Blok Rentang Tanggal untuk DL, DD, Izin, Sakit, Cuti -->
                        <div id="pg_blok_rentang_tanggal" class="mb-3 d-none">
                            <div class="p-3 bg-info bg-opacity-10 border border-info border-opacity-50 rounded-3">
                                <div class="fw-bold text-dark small mb-2">
                                    <i class="bi bi-calendar-range me-1 text-primary"></i>Rentang Tanggal Pengajuan (Cukup 1x Pengajuan)
                                </div>
                                <div class="row g-2">
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold mb-1">Dari Tanggal <span class="text-danger">*</span></label>
                                        <input type="date" name="tanggal_mulai" id="pg_tanggal_mulai" class="form-control form-control-sm" value="<?= $tanggal; ?>">
                                    </div>
                                    <div class="col-6">
                                        <label class="form-label small fw-semibold mb-1">Sampai Tanggal <span class="text-danger">*</span></label>
                                        <input type="date" name="tanggal_selesai" id="pg_tanggal_selesai" class="form-control form-control-sm" value="<?= $tanggal; ?>">
                                    </div>
                                </div>
                                <small class="text-muted d-block mt-1">
                                    Hari kerja dalam rentang tanggal ini (di luar akhir pekan &amp; libur nasional) otomatis masuk ke Rekap Presensi setelah disetujui Admin.
                                </small>
                            </div>
                        </div>

                        <!-- Lampiran Data Dukung -->
                        <div class="mb-3">
                            <div class="p-3 bg-primary bg-opacity-10 border border-primary border-opacity-25 rounded-3">
                                <label class="form-label fw-bold text-primary mb-1">
                                    <i class="bi bi-file-earmark-arrow-up me-1"></i>Lampiran Berkas Data Dukung <span class="text-danger">*</span>
                                </label>
                                <input type="file" name="file_dukung" id="pg_file_dukung" class="form-control form-control-sm" accept=".pdf,.jpg,.jpeg,.png" required>
                                <small id="pg_panduan_dukung" class="text-dark d-block mt-1">
                                    Wajib melampirkan Surat Tugas / Persetujuan Atasan untuk WFH (PDF maks. 2 MB &bull; Foto JPG/PNG maks. 5 MB, dikompresi otomatis).
                                </small>
                            </div>
                        </div>

                        <div class="mb-3">
                            <label class="form-label fw-semibold">Keterangan / Keperluan <span class="text-danger">*</span></label>
                            <textarea name="keterangan" class="form-control" rows="2" placeholder="Tuliskan ringkas keperluan pengajuan Anda..." required></textarea>
                        </div>

                        <button type="submit" name="kirim_pengajuan" class="btn btn-primary w-100 fw-semibold py-2">
                            <i class="bi bi-send-check me-1"></i>Kirim Pengajuan
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <h6 class="fw-bold mb-0"><i class="bi bi-clock-history me-2 text-primary"></i>Riwayat &amp; Jadwal Pengajuan Saya</h6>
                    <form method="GET" class="d-flex align-items-center gap-2">
                        <input type="month" name="bulan" class="form-control form-control-sm" value="<?= htmlspecialchars($filter_bulan); ?>" onchange="this.form.submit()">
                        <?php if ($filter_bulan !== ''): ?>
                            <a href="pengajuan.php" class="btn btn-outline-secondary btn-sm text-nowrap">Semua</a>
                        <?php endif; ?>
                    </form>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-hover align-middle mb-0 small">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3">Tanggal</th>
                                    <th>Jenis</th>
                                    <th>Keterangan</th>
                                    <th>Berkas</th>
                                    <th>Status</th>
                                    <th class="pe-3 text-end">Aksi</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if ($q_riwayat && mysqli_num_rows($q_riwayat) > 0): ?>
                                    <?php while ($rw = mysqli_fetch_assoc($q_riwayat)): ?>
                                        <?php
                                        $sv = $rw['status_verif'] ?? 'Menunggu';
                                        $badge_sv = ($sv === 'Disetujui') ? 'bg-success' : (($sv === 'Ditolak') ? 'bg-danger' : 'bg-warning text-dark');
                                        $sk = $rw['status_kerja'] ?? '';
                                        $badge_sk = in_array($sk, ['WFH', 'WFA'], true) ? 'bg-info text-dark' : (($sk === 'Cuti') ? 'bg-secondary' : 'bg-primary');
                                        ?>
                                        <tr>
                                            <td class="ps-3 fw-semibold text-nowrap"><?= date('d/m/Y', strtotime($rw['tanggal'])); ?></td>
                                            <td><span class="badge <?= $badge_sk; ?>"><?= htmlspecialchars($sk); ?></span></td>
                                            <td>
                                                <div><?= htmlspecialchars($rw['keterangan'] ?? '-'); ?></div>
                                                <?php if (!empty($rw['catatan_verif'])): ?>
                                                    <small class="text-muted fst-italic">Catatan: <?= htmlspecialchars($rw['catatan_verif']); ?></small>
                                                <?php endif; ?>
                                            </td>
                                            <td>
                                                <?php if (!empty($rw['file_dukung'])): ?>
                                                    <a href="../uploads/data_dukung/<?= urlencode($rw['file_dukung']); ?>" target="_blank" class="btn btn-outline-primary btn-sm py-0 px-2" style="font-size:11px;">
                                                        <i class="bi bi-file-earmark-text me-1"></i>Lihat
                                                    </a>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><span class="badge <?= $badge_sv; ?>"><?= htmlspecialchars($sv); ?></span></td>
                                            <td class="pe-3 text-end">
                                                <?php if ($sv === 'Menunggu'): ?>
                                                    <form method="POST" class="d-inline" onsubmit="return confirm('Batalkan pengajuan tanggal <?= date('d/m/Y', strtotime($rw['tanggal'])); ?>?');">
                                                        <?= csrfField(); ?>
                                                        <input type="hidden" name="id_absensi" value="<?= (int)$rw['id_absensi']; ?>">
                                                        <button type="submit" name="batal_pengajuan" class="btn btn-outline-danger btn-sm py-0 px-2" style="font-size:11px;">
                                                            Batalkan
                                                        </button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-muted">-</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endwhile; ?>
                                <?php else: ?>
                                    <tr>
                                        <td colspan="6" class="text-center text-muted py-4">Belum ada data pengajuan WFH/WFA, Cuti, atau Dinas.</td>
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

<script>
const pgPanduanMap = {
    'WFH': 'Wajib melampirkan Surat Tugas / Persetujuan Atasan untuk WFH (PDF maks. 2 MB • Foto JPG/PNG maks. 5 MB, dikompresi otomatis).',
    'WFA': 'Wajib melampirkan Surat Tugas / Persetujuan Atasan untuk WFA (PDF maks. 2 MB • Foto JPG/PNG maks. 5 MB, dikompresi otomatis).',
    'Dinas Luar': 'Wajib melampirkan Surat Tugas / Undangan Dinas Luar (PDF maks. 2 MB • Foto JPG/PNG maks. 5 MB, dikompresi otomatis).',
    'Dinas Dalam': 'Wajib melampirkan Surat Tugas / Memo Dinas Dalam (PDF maks. 2 MB • Foto JPG/PNG maks. 5 MB, dikompresi otomatis).',
    'Izin': 'Wajib melampirkan Surat Izin Resmi / Persetujuan Atasan (PDF maks. 2 MB • Foto JPG/PNG maks. 5 MB, dikompresi otomatis).',
    'Sakit': 'Wajib melampirkan Surat Keterangan Sakit dari Dokter / Faskes (PDF maks. 2 MB • Foto JPG/PNG maks. 5 MB, dikompresi otomatis).',
    'Cuti': 'Wajib melampirkan Surat / Formulir Persetujuan Cuti (PDF maks. 2 MB • Foto JPG/PNG maks. 5 MB, dikompresi otomatis).'
};

let pgTanggalAcakSet = new Set(['<?= $tanggal; ?>']);

function pgRenderTanggalAcak() {
    const arr = Array.from(pgTanggalAcakSet).sort();
    document.getElementById('pg_tanggal_acak_list').value = arr.join(',');
    document.getElementById('pg_jml_tgl_acak').textContent = arr.length;

    document.querySelectorAll('.pg-btn-tgl-acak').forEach(btn => {
        const t = btn.getAttribute('data-tgl');
        if (pgTanggalAcakSet.has(t)) {
            btn.classList.remove('btn-outline-primary');
            btn.classList.add('btn-primary');
        } else {
            btn.classList.remove('btn-primary');
            btn.classList.add('btn-outline-primary');
        }
    });

    const chipBox = document.getElementById('pg_chip_tanggal_acak');
    chipBox.innerHTML = '';
    arr.forEach(t => {
        const p = t.split('-');
        const lbl = p[2] + '/' + p[1] + '/' + p[0];
        const sp = document.createElement('span');
        sp.className = 'badge bg-primary text-white d-inline-flex align-items-center gap-1 py-1 px-2';
        sp.style.fontSize = '11px';
        sp.innerHTML = lbl + ' <button type="button" class="btn-close btn-close-white" style="font-size:8px;" aria-label="Hapus"></button>';
        sp.querySelector('button').onclick = () => {
            if (pgTanggalAcakSet.size > 1) {
                pgTanggalAcakSet.delete(t);
                pgRenderTanggalAcak();
            }
        };
        chipBox.appendChild(sp);
    });
}

function pgToggleTanggalAcak(tgl) {
    if (pgTanggalAcakSet.has(tgl)) {
        if (pgTanggalAcakSet.size > 1) pgTanggalAcakSet.delete(tgl);
    } else {
        pgTanggalAcakSet.add(tgl);
    }
    pgRenderTanggalAcak();
}

function pgTambahTanggalDariPicker() {
    const val = document.getElementById('pg_picker_tgl_acak').value;
    if (val) {
        pgTanggalAcakSet.add(val);
        pgRenderTanggalAcak();
    }
}

function aturTampilanPengajuan() {
    const st = document.getElementById('pg_status_kerja').value;
    const isWfhWfa = (st === 'WFH' || st === 'WFA');
    document.getElementById('pg_blok_tanggal_acak').classList.toggle('d-none', !isWfhWfa);
    document.getElementById('pg_blok_rentang_tanggal').classList.toggle('d-none', isWfhWfa);
    document.getElementById('pg_panduan_dukung').textContent = pgPanduanMap[st] || '';
}

document.addEventListener('DOMContentLoaded', function() {
    pgRenderTanggalAcak();
    aturTampilanPengajuan();
});
</script>
</body>
</html>
