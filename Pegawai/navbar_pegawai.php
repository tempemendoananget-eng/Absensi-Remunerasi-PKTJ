<?php
include_once __DIR__ . '/../config/notifikasi_pegawai.php';
include_once __DIR__ . '/../config/pengumuman_helper.php';
if (isset($koneksi)) {
    include_once __DIR__ . '/../config/akses_role.php';
}
$pgw_page = basename($_SERVER['PHP_SELF']);
$pgw_nama = $pegawai['nama'] ?? ($_SESSION['nama'] ?? 'Pegawai');
$pgw_nip  = $pegawai['nip'] ?? ($_SESSION['nip'] ?? '');
$pgw_is_shift = (($aturan_hari_ini['tipe_kerja'] ?? ($pegawai['tipe_kerja'] ?? 'Reguler')) === 'Shift');
$pgw_wajah_file = trim($pegawai['foto_wajah_master'] ?? '');
$pgw_wajah_ok = $sudah_daftar_wajah ?? ($pgw_wajah_file !== '' && file_exists(__DIR__ . '/../assets/uploads/wajah_master/' . $pgw_wajah_file));
$pgw_status_wajah = $status_verif_wajah ?? ($pegawai['status_verif_wajah'] ?? ($pgw_wajah_ok ? 'Disetujui' : 'Belum'));
$pgw_boleh_atur_wajah = !($pgw_wajah_ok && $pgw_status_wajah === 'Disetujui');
$pgw_peng_unread = (isset($koneksi) && !empty($_SESSION['id_pegawai']))
    ? hitungPengumumanBelumDibaca($koneksi, is_array($pegawai ?? null) ? $pegawai : ['id_pegawai' => (int)$_SESSION['id_pegawai']])
    : 0;
$pgw_notif_data = (isset($koneksi) && !empty($_SESSION['id_pegawai']))
    ? generateNotifikasiOtomatisPegawai($koneksi, (int)$_SESSION['id_pegawai'])
    : ['unread' => 0, 'items' => []];
$pgw_notif_unread = (int)$pgw_notif_data['unread'];
$pgw_notif_items  = $pgw_notif_data['items'];
$pgw_notif_terbaru = null;
foreach ($pgw_notif_items as $ni) {
    if ((int)$ni['is_read'] === 0) {
        $pgw_notif_terbaru = $ni;
        break;
    }
}
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<?php $ikon_siap_pgw_v = @filemtime(__DIR__ . '/../assets/img/ikon_siap_pktj.png') ?: 1; ?>
<link rel="icon" type="image/png" href="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_pgw_v; ?>">
<link rel="apple-touch-icon" href="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_pgw_v; ?>">
<link rel="manifest" href="../manifest.json">
<meta name="theme-color" content="#0f4c81">
<meta name="apple-mobile-web-app-capable" content="yes">
<meta name="apple-mobile-web-app-title" content="SIAP PKTJ">
<style>
    @keyframes siapFloatPgw {
        0%, 100% { transform: translateY(0px); }
        50% { transform: translateY(-2px); }
    }
    .pgw-brand-img {
        width: 38px;
        height: 38px;
        object-fit: contain;
        background: #ffffff;
        padding: 2px;
        border-radius: 10px;
        border: 1.5px solid rgba(255,255,255,0.65);
        box-shadow: 0 3px 10px rgba(0,0,0,0.18);
        animation: siapFloatPgw 3.6s ease-in-out infinite;
        flex-shrink: 0;
    }
    :root {
        --siap-primary: #0f4c81;
        --siap-accent: #1d6fa5;
        --siap-bg: #f1f5f9;
    }
    body {
        font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
        background-color: var(--siap-bg) !important;
        color: #1e293b;
    }
    /* Sidebar Kiri Vertikal Portal Pegawai */
    .pgw-sidebar {
        position: fixed;
        top: 0;
        left: 0;
        bottom: 0;
        width: 250px;
        background: linear-gradient(180deg, #0f4c81 0%, #165e9c 100%);
        color: #ffffff;
        box-shadow: 4px 0 20px rgba(15, 23, 42, 0.12);
        z-index: 1045;
        display: flex;
        flex-direction: column;
        padding: 1rem;
    }
    .pgw-sidebar-scroll {
        flex: 1 1 auto;
        overflow-y: auto;
        overflow-x: hidden;
        padding-right: 2px;
        scrollbar-width: thin;
        scrollbar-color: rgba(255, 255, 255, 0.35) transparent;
    }
    .pgw-sidebar-scroll::-webkit-scrollbar { width: 5px; }
    .pgw-sidebar-scroll::-webkit-scrollbar-thumb {
        background-color: rgba(255, 255, 255, 0.35);
        border-radius: 999px;
    }
    .pgw-group-label {
        font-size: 0.68rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: rgba(255, 255, 255, 0.65);
        margin: 0.75rem 0 0.35rem 0.65rem;
    }
    .pgw-nav-item {
        color: rgba(255, 255, 255, 0.9);
        text-decoration: none;
        display: flex;
        align-items: center;
        gap: 0.65rem;
        padding: 0.58rem 0.85rem;
        border-radius: 0.65rem;
        font-size: 0.875rem;
        font-weight: 500;
        margin-bottom: 0.22rem;
        transition: all 0.16s ease;
        border: 0;
        background: transparent;
        width: 100%;
        text-align: left;
    }
    .pgw-nav-item:hover {
        color: #ffffff;
        background: rgba(255, 255, 255, 0.15);
    }
    .pgw-nav-item.active {
        background: #ffffff;
        color: #0f4c81 !important;
        font-weight: 700;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.14);
    }
    .pgw-nav-item i {
        font-size: 1.05rem;
        width: 20px;
        text-align: center;
        flex-shrink: 0;
    }
    .pgw-mobile-topbar {
        display: none;
        background: linear-gradient(135deg, #0f4c81 0%, #1d6fa5 100%);
        color: #ffffff;
        box-shadow: 0 3px 14px rgba(15, 76, 129, 0.2);
    }
    .pgw-sidebar-backdrop {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.48);
        backdrop-filter: blur(2px);
        z-index: 1040;
    }
    .pgw-sidebar-backdrop.show {
        display: block;
    }
    @media (min-width: 768px) {
        body {
            padding-left: 250px;
            padding-top: 1.4rem;
        }
    }
    @media (max-width: 767.98px) {
        .pgw-mobile-topbar {
            display: flex !important;
            position: sticky;
            top: 0;
            z-index: 1030;
            margin-bottom: 0.85rem;
        }
        .pgw-sidebar {
            transform: translateX(-100%);
            transition: transform 0.24s ease-out;
            width: 268px;
        }
        .pgw-sidebar.open-mobile {
            transform: translateX(0);
        }
        body {
            padding-bottom: 78px;
        }
        .container {
            padding-left: 14px;
            padding-right: 14px;
        }
    }
    .card, .card-modern {
        border: 1px solid rgba(15, 23, 42, 0.06) !important;
        border-radius: 1rem !important;
        box-shadow: 0 4px 20px rgba(15, 23, 42, 0.05) !important;
    }
    .card-header {
        border-top-left-radius: 1rem !important;
        border-top-right-radius: 1rem !important;
        border-bottom: 1px solid #eef2f6 !important;
    }
    .table thead th {
        background-color: #f8fafc;
        color: #334155;
        font-weight: 700;
        border-bottom-color: #e2e8f0;
    }
    .form-control, .form-select {
        border-radius: 0.6rem;
        border-color: #cbd5e1;
    }
    .form-control:focus, .form-select:focus {
        border-color: #0f4c81;
        box-shadow: 0 0 0 3px rgba(15, 76, 129, 0.13);
    }
    .btn {
        border-radius: 0.6rem;
        transition: transform 0.12s ease, box-shadow 0.15s ease;
    }
    .modal-content {
        border: 0;
        border-radius: 1rem;
        box-shadow: 0 20px 45px rgba(15, 23, 42, 0.18);
    }
    .btn-touch {
        min-height: 44px;
        border-radius: 0.75rem;
        font-weight: 600;
    }
    .mobile-bottom-nav {
        position: fixed;
        bottom: 0;
        left: 0;
        right: 0;
        z-index: 1030;
        background: #ffffff;
        border-top: 1px solid #e2e8f0;
        box-shadow: 0 -4px 18px rgba(15, 23, 42, 0.08);
        display: flex;
        justify-content: space-around;
        align-items: center;
        padding: 0.4rem 0.25rem calc(0.4rem + env(safe-area-inset-bottom));
    }
    .mobile-bottom-nav a {
        flex: 1;
        text-align: center;
        text-decoration: none;
        color: #64748b;
        font-size: 0.7rem;
        font-weight: 600;
        padding: 0.25rem 0.15rem;
        border-radius: 0.6rem;
        display: flex;
        flex-direction: column;
        align-items: center;
        gap: 2px;
    }
    .mobile-bottom-nav a i {
        font-size: 1.2rem;
        line-height: 1.1;
    }
    .mobile-bottom-nav a.active {
        color: #0f4c81;
        font-weight: 700;
    }
</style>

<!-- Header Atas Khusus HP -->
<div class="pgw-mobile-topbar justify-content-between align-items-center px-3 py-2 d-md-none">
    <div class="d-flex align-items-center gap-2">
        <button type="button" class="btn btn-sm border-0 p-1 px-2 text-white" style="background: rgba(255,255,255,0.18);" onclick="togglePgwSidebarMobile()" aria-label="Buka Menu">
            <i class="bi bi-list fs-4"></i>
        </button>
        <img src="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_pgw_v; ?>" alt="SIAP PKTJ" class="pgw-brand-img" style="width: 32px; height: 32px; border-radius: 8px;">
        <a href="dashboard.php" class="text-white text-decoration-none lh-1">
            <div class="fw-bold" style="font-size: 0.95rem;">SIAP PKTJ</div>
            <small class="opacity-75" style="font-size: 0.7rem;">Portal Pegawai</small>
        </a>
    </div>
    <div class="d-flex align-items-center gap-2">
        <div class="dropdown">
            <button type="button" class="btn btn-outline-light btn-sm rounded-pill position-relative px-2" data-bs-toggle="dropdown" aria-expanded="false" title="Notifikasi">
                <i class="bi bi-bell-fill"></i>
                <?php if ($pgw_notif_unread > 0): ?>
                    <span class="badge-notif-bell position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:0.65rem;">
                        <?= $pgw_notif_unread; ?>
                    </span>
                <?php endif; ?>
            </button>
            <div class="dropdown-menu dropdown-menu-end shadow-lg border-0 p-0" style="width: 300px; max-height: 360px; overflow-y: auto; z-index: 1060;">
                <div class="p-2 px-3 bg-light border-bottom d-flex justify-content-between align-items-center">
                    <span class="fw-bold small text-dark"><i class="bi bi-bell me-1 text-primary"></i>Notifikasi (<?= $pgw_notif_unread; ?> baru)</span>
                    <?php if ($pgw_notif_unread > 0): ?>
                        <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" style="font-size:11px;" onclick="tandaiSemuaNotifDibaca()">Tandai dibaca</button>
                    <?php endif; ?>
                </div>
                <?php if (empty($pgw_notif_items)): ?>
                    <div class="p-3 text-center text-muted small">Belum ada notifikasi.</div>
                <?php else: ?>
                    <?php foreach ($pgw_notif_items as $nit):
                        $is_unr = ((int)$nit['is_read'] === 0);
                    ?>
                    <a href="<?= htmlspecialchars($nit['link_tujuan']); ?>" onclick="tandaiSatuNotif(<?= (int)$nit['id_notif']; ?>)" class="dropdown-item py-2 px-3 border-bottom text-wrap <?= $is_unr ? 'bg-primary-subtle' : ''; ?>">
                        <div class="d-flex justify-content-between align-items-center">
                            <strong class="small text-dark"><?= htmlspecialchars($nit['judul']); ?></strong>
                            <?php if ($is_unr): ?><span class="badge bg-primary rounded-pill" style="font-size:9px;">Baru</span><?php endif; ?>
                        </div>
                        <div class="small text-muted" style="font-size:11.5px;"><?= htmlspecialchars($nit['pesan']); ?></div>
                        <div class="text-muted mt-1" style="font-size:10px;"><?= date('d/m H:i', strtotime($nit['created_at'])); ?></div>
                    </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div id="pgwSidebarBackdrop" class="pgw-sidebar-backdrop" onclick="togglePgwSidebarMobile()"></div>

<!-- Sidebar Kiri Vertikal Portal Pegawai -->
<aside id="pgwSidebarDrawer" class="pgw-sidebar">
    <!-- Brand & Notifikasi -->
    <div class="d-flex justify-content-between align-items-center pb-3 mb-2 border-bottom border-light border-opacity-25 flex-shrink-0">
        <a href="dashboard.php" class="d-flex align-items-center gap-2 text-white text-decoration-none">
            <img src="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_pgw_v; ?>" alt="SIAP PKTJ" class="pgw-brand-img">
            <span class="lh-1">
                <span class="d-block fw-bold" style="font-size: 1rem;">SIAP PKTJ</span>
                <small class="d-block opacity-75" style="font-size: 0.7rem;">Portal Pegawai</small>
            </span>
        </a>
        <div class="d-flex align-items-center gap-1">
            <div class="dropdown d-none d-md-block">
                <button type="button" class="btn btn-outline-light btn-sm rounded-circle position-relative p-1" style="width: 32px; height: 32px;" data-bs-toggle="dropdown" aria-expanded="false" title="Notifikasi">
                    <i class="bi bi-bell-fill" style="font-size: 0.85rem;"></i>
                    <?php if ($pgw_notif_unread > 0): ?>
                        <span class="badge-notif-bell position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size:0.6rem;">
                            <?= $pgw_notif_unread; ?>
                        </span>
                    <?php endif; ?>
                </button>
                <div class="dropdown-menu shadow-lg border-0 p-0" style="width: 310px; max-height: 380px; overflow-y: auto; z-index: 1060;">
                    <div class="p-2 px-3 bg-light border-bottom d-flex justify-content-between align-items-center">
                        <span class="fw-bold small text-dark"><i class="bi bi-bell me-1 text-primary"></i>Notifikasi (<?= $pgw_notif_unread; ?> baru)</span>
                        <?php if ($pgw_notif_unread > 0): ?>
                            <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" style="font-size:11px;" onclick="tandaiSemuaNotifDibaca()">Tandai dibaca</button>
                        <?php endif; ?>
                    </div>
                    <?php if (empty($pgw_notif_items)): ?>
                        <div class="p-3 text-center text-muted small">Belum ada notifikasi.</div>
                    <?php else: ?>
                        <?php foreach ($pgw_notif_items as $nit):
                            $is_unr = ((int)$nit['is_read'] === 0);
                        ?>
                        <a href="<?= htmlspecialchars($nit['link_tujuan']); ?>" onclick="tandaiSatuNotif(<?= (int)$nit['id_notif']; ?>)" class="dropdown-item py-2 px-3 border-bottom text-wrap <?= $is_unr ? 'bg-primary-subtle' : ''; ?>">
                            <div class="d-flex justify-content-between align-items-center">
                                <strong class="small text-dark"><?= htmlspecialchars($nit['judul']); ?></strong>
                                <?php if ($is_unr): ?><span class="badge bg-primary rounded-pill" style="font-size:9px;">Baru</span><?php endif; ?>
                            </div>
                            <div class="small text-muted" style="font-size:11.5px;"><?= htmlspecialchars($nit['pesan']); ?></div>
                            <div class="text-muted mt-1" style="font-size:10px;"><?= date('d/m H:i', strtotime($nit['created_at'])); ?></div>
                        </a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>
            <button type="button" class="btn btn-sm d-md-none border-0 p-1 text-white" onclick="togglePgwSidebarMobile()">
                <i class="bi bi-x-lg fs-5"></i>
            </button>
        </div>
    </div>

    <!-- Menu Utama Ke Bawah -->
    <div class="pgw-sidebar-scroll">
        <div class="pgw-group-label">Menu Utama</div>
        <a href="dashboard.php" class="pgw-nav-item <?= ($pgw_page === 'dashboard.php') ? 'active' : ''; ?>">
            <i class="bi bi-house-door-fill"></i><span>Beranda</span>
        </a>
        <a href="pengajuan.php" class="pgw-nav-item <?= ($pgw_page === 'pengajuan.php') ? 'active' : ''; ?>">
            <i class="bi bi-calendar2-plus"></i><span>Pengajuan WFH/Cuti</span>
        </a>
        <a href="riwayat_absensi.php" class="pgw-nav-item <?= ($pgw_page === 'riwayat_absensi.php') ? 'active' : ''; ?>">
            <i class="bi bi-calendar-check"></i><span>Daftar Presensi</span>
        </a>
        <a href="apel_upacara.php" class="pgw-nav-item <?= ($pgw_page === 'apel_upacara.php') ? 'active' : ''; ?>">
            <i class="bi bi-flag"></i><span>Apel &amp; Upacara</span>
        </a>
        <a href="sanggah_absensi.php" class="pgw-nav-item <?= ($pgw_page === 'sanggah_absensi.php') ? 'active' : ''; ?>">
            <i class="bi bi-chat-square-text"></i><span>Sanggah Presensi Harian</span>
        </a>
        <a href="remunerasi.php" class="pgw-nav-item <?= ($pgw_page === 'remunerasi.php') ? 'active' : ''; ?>">
            <i class="bi bi-cash-coin"></i><span>Rincian Remunerasi (P2)</span>
        </a>
        <a href="pengumuman.php" class="pgw-nav-item justify-content-between <?= ($pgw_page === 'pengumuman.php') ? 'active' : ''; ?>">
            <span class="d-flex align-items-center gap-2"><i class="bi bi-megaphone"></i><span>Pengumuman</span></span>
            <?php if ($pgw_peng_unread > 0): ?>
                <span class="badge bg-warning text-dark rounded-pill"><?= $pgw_peng_unread; ?></span>
            <?php endif; ?>
        </a>
        <?php if ($pgw_is_shift): ?>
            <a href="tukar_shift.php" class="pgw-nav-item <?= ($pgw_page === 'tukar_shift.php') ? 'active' : ''; ?>">
                <i class="bi bi-arrow-left-right"></i><span>Tukar Shift</span>
            </a>
        <?php endif; ?>

        <div class="pgw-group-label">Akun &amp; Bantuan</div>
        <?php if ($pgw_boleh_atur_wajah): ?>
            <a href="dashboard.php?atur_wajah=1" class="pgw-nav-item">
                <i class="bi bi-person-bounding-box"></i><span>Setting Wajah</span>
            </a>
        <?php endif; ?>
        <?php if ($pgw_page === 'dashboard.php'): ?>
            <button type="button" class="pgw-nav-item" onclick="if (window.innerWidth < 768) togglePgwSidebarMobile(); document.getElementById('modalUbahPassword').style.display='flex';">
                <i class="bi bi-key"></i><span>Ubah Password</span>
            </button>
        <?php else: ?>
            <a href="dashboard.php?ubah_password=1" class="pgw-nav-item">
                <i class="bi bi-key"></i><span>Ubah Password</span>
            </a>
        <?php endif; ?>
        <button type="button" class="pgw-nav-item" data-bs-toggle="modal" data-bs-target="#modalPanduanPortal" onclick="if (window.innerWidth < 768) togglePgwSidebarMobile();">
            <i class="bi bi-question-circle"></i><span>Panduan</span>
        </button>
        <button type="button" id="btnMenuPasangPwa" class="pgw-nav-item" onclick="if (window.innerWidth < 768) togglePgwSidebarMobile(); pasangAplikasiSiap();">
            <i class="bi bi-phone-fill"></i><span>Pasang di Layar HP</span>
        </button>
        <?php
        $pgw_kode_role = isset($koneksi) ? getKodeRoleAktif($koneksi) : ($_SESSION['kode_role'] ?? 'pegawai');
        if (in_array($pgw_kode_role, ['super_admin', 'admin_unit', 'admin_poliklinik', 'admin_pusbangkar', 'pimpinan'], true)):
            $pgw_nama_role = isset($koneksi) ? getNamaRoleAktif($koneksi) : ucwords(str_replace('_', ' ', $pgw_kode_role));
            $pgw_menu_izin = isset($koneksi) ? getMenuDiizinkan($koneksi) : ['dashboard'];
            $peta_menu_kewenangan = [
                'dashboard'           => ['dashboard.php', 'Dashboard ' . ($pgw_kode_role === 'pimpinan' ? 'Pimpinan' : 'Admin'), 'bi-speedometer2'],
                'data_jabatan'        => ['data_jabatan.php', 'Data Jabatan', 'bi-briefcase'],
                'data_pegawai'        => ['data_pegawai.php', 'Data Pegawai', 'bi-people'],
                'unit_kerja'          => ['unit_kerja.php', 'Struktur Unit Kerja', 'bi-diagram-3'],
                'master_absensi'      => ['master_absensi.php', 'Master Presensi', 'bi-clock'],
                'jadwal_shift'        => ['master_jadwal.php', 'Master Jadwal', 'bi-calendar-week'],
                'lokasi_absen'        => ['master_lokasi.php', 'Master Lokasi', 'bi-geo-alt'],
                'mesin_fingerspot'    => ['fingerspot.php', 'Mesin Fingerspot', 'bi-fingerprint'],
                'tukar_shift'         => ['tukar_shift.php', 'Persetujuan Tukar Shift', 'bi-arrow-left-right'],
                'sanggah_absensi'     => ['sanggah_absensi.php', 'Pengaturan Sanggah', 'bi-chat-square-text'],
                'sanggah_apel'        => ['sanggah_apel_upacara.php', 'Sanggah Apel & Upacara', 'bi-exclamation-triangle'],
                'verifikasi_berkas'   => ['verifikasi_absensi.php', 'Verifikasi Cuti & Dinas', 'bi-file-earmark-check'],
                'verifikasi_wfh_wfa'  => ['verifikasi_wfh_wfa.php', 'Rekap & Verifikasi WFH/WFA', 'bi-laptop'],
                'wfa_massal'          => ['wfa_massal.php', 'WFA / WFH Massal', 'bi-globe-asia-australia'],
                'pengumuman'          => ['pengumuman.php', 'Kelola Pengumuman', 'bi-megaphone'],
                'rekap_absensi'       => ['rekap_absensi.php', 'Rekap Presensi', 'bi-clipboard-data'],
                'rekap_blu'           => ['rekap_bulanan.php', 'Rekap Kehadiran BLU', 'bi-file-earmark-spreadsheet'],
                'rekap_apel'          => ['rekap_apel_upacara.php', 'Rekap Apel & Upacara', 'bi-flag'],
                'input_nilai_kinerja' => ['input_nilai_kinerja.php', 'Input Nilai Kinerja', 'bi-graph-up-arrow'],
                'remunerasi'          => ['remunerasi.php', 'Remunerasi', 'bi-cash-coin'],
                'statistik_absensi'   => ['statistik_absensi.php', 'Statistik & Audit', 'bi-bar-chart-line'],
                'radar_anomali'       => ['radar_anomali.php', 'Radar Anomali GPS', 'bi-shield-exclamation'],
                'backup_data'         => ['backup_data.php', 'Backup Data', 'bi-database-down'],
                'ganti_background'    => ['pengaturan_login.php', 'Tampilan & Warna', 'bi-palette'],
                'manajemen_role'      => ['manajemen_role.php', 'Role & Wewenang', 'bi-shield-lock'],
            ];
        ?>
            <div class="pgw-group-label text-warning">Kewenangan: <?= htmlspecialchars($pgw_nama_role); ?></div>
            <?php foreach ($peta_menu_kewenangan as $km_kode => $km_info):
                $km_cek = ($km_kode === 'wfa_massal') ? 'verifikasi_wfh_wfa' : $km_kode;
                if (!in_array($km_cek, $pgw_menu_izin, true)) continue;
            ?>
                <a href="../auth/switch_portal.php?to=admin&next=<?= urlencode($km_info[0]); ?>" class="pgw-nav-item" style="background: rgba(255, 193, 7, 0.14); color: #fff8dc;">
                    <i class="bi <?= htmlspecialchars($km_info[2]); ?>"></i><span><?= htmlspecialchars($km_info[1]); ?></span>
                </a>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- Footer Profil & Logout -->
    <div class="pt-3 mt-2 border-top border-light border-opacity-25 flex-shrink-0">
        <div class="mb-2 lh-sm">
            <div class="fw-bold small text-truncate" title="<?= htmlspecialchars($pgw_nama); ?>"><?= htmlspecialchars($pgw_nama); ?></div>
            <?php if ($pgw_nip !== ''): ?>
                <div class="opacity-75" style="font-size: 0.72rem;"><?= htmlspecialchars($pgw_nip); ?></div>
            <?php endif; ?>
        </div>
        <a href="../auth/logout.php" class="btn btn-light btn-sm w-100 fw-bold text-danger">
            <i class="bi bi-box-arrow-right me-1"></i>Logout
        </a>
    </div>
</aside>

<!-- Bottom Navigation Bar khusus HP -->
<nav class="mobile-bottom-nav d-md-none" aria-label="Navigasi Mobile">
    <a href="dashboard.php" class="<?= ($pgw_page === 'dashboard.php') ? 'active' : ''; ?>">
        <i class="bi <?= ($pgw_page === 'dashboard.php') ? 'bi-house-door-fill' : 'bi-house-door'; ?>"></i>
        <span>Beranda</span>
    </a>
    <a href="pengajuan.php" class="<?= ($pgw_page === 'pengajuan.php') ? 'active' : ''; ?>">
        <i class="bi <?= ($pgw_page === 'pengajuan.php') ? 'bi-calendar2-plus-fill' : 'bi-calendar2-plus'; ?>"></i>
        <span>Ajukan</span>
    </a>
    <a href="riwayat_absensi.php" class="<?= ($pgw_page === 'riwayat_absensi.php') ? 'active' : ''; ?>">
        <i class="bi <?= ($pgw_page === 'riwayat_absensi.php') ? 'bi-calendar-check-fill' : 'bi-calendar-check'; ?>"></i>
        <span>Presensi</span>
    </a>
    <a href="apel_upacara.php" class="<?= ($pgw_page === 'apel_upacara.php') ? 'active' : ''; ?>">
        <i class="bi <?= ($pgw_page === 'apel_upacara.php') ? 'bi-flag-fill' : 'bi-flag'; ?>"></i>
        <span>Apel</span>
    </a>
    <a href="sanggah_absensi.php" class="<?= ($pgw_page === 'sanggah_absensi.php') ? 'active' : ''; ?>">
        <i class="bi <?= ($pgw_page === 'sanggah_absensi.php') ? 'bi-chat-square-text-fill' : 'bi-chat-square-text'; ?>"></i>
        <span>Sanggah</span>
    </a>
    <?php if ($pgw_is_shift): ?>
        <a href="tukar_shift.php" class="<?= ($pgw_page === 'tukar_shift.php') ? 'active' : ''; ?>">
            <i class="bi bi-arrow-left-right"></i>
            <span>Shift</span>
        </a>
    <?php endif; ?>
    <a href="../auth/logout.php" class="text-danger">
        <i class="bi bi-box-arrow-right"></i>
        <span>Keluar</span>
    </a>
</nav>

<?php if ($pgw_notif_terbaru !== null): ?>
<!-- Floating Push Notification Banner (ala Notifikasi HP / YouTube) -->
<div id="floatingPushNotif" class="position-fixed bottom-0 end-0 p-3" style="z-index: 1080; max-width: 360px; width: 100%; margin-bottom: 62px;">
    <div class="card border-0 shadow-lg border-start border-4 border-<?= htmlspecialchars($pgw_notif_terbaru['tipe']); ?>" style="border-radius: 1rem;">
        <div class="card-body p-3">
            <div class="d-flex justify-content-between align-items-start gap-2">
                <div class="d-flex align-items-center gap-2">
                    <span class="badge bg-<?= htmlspecialchars($pgw_notif_terbaru['tipe']); ?> rounded-circle p-2"><i class="bi bi-bell-fill"></i></span>
                    <strong class="small text-dark"><?= htmlspecialchars($pgw_notif_terbaru['judul']); ?></strong>
                </div>
                <button type="button" class="btn-close btn-sm" onclick="tutupFloatingNotif(<?= (int)$pgw_notif_terbaru['id_notif']; ?>)"></button>
            </div>
            <p class="small text-muted mb-2 mt-1" style="font-size: 0.8rem;"><?= htmlspecialchars($pgw_notif_terbaru['pesan']); ?></p>
            <div class="d-flex justify-content-end gap-2">
                <button type="button" class="btn btn-light btn-sm py-0 px-2" style="font-size:11.5px;" onclick="tutupFloatingNotif(<?= (int)$pgw_notif_terbaru['id_notif']; ?>)">Nanti</button>
                <a href="<?= htmlspecialchars($pgw_notif_terbaru['link_tujuan']); ?>" onclick="tandaiSatuNotif(<?= (int)$pgw_notif_terbaru['id_notif']; ?>)" class="btn btn-primary btn-sm py-0 px-3 fw-semibold" style="font-size:11.5px;">Lihat</a>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- Modal Panduan Singkat Portal Pegawai -->
<div class="modal fade" id="modalPanduanPortal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white">
                <h6 class="modal-title fw-bold"><i class="bi bi-question-circle-fill me-2"></i>Panduan Singkat Portal Pegawai</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="mb-3">
                    <div class="fw-bold text-primary"><i class="bi bi-1-circle-fill me-1"></i>Presensi Harian WFO (Beranda)</div>
                    <div class="text-muted">Gunakan formulir utama di <strong>Beranda</strong> untuk presensi Masuk &amp; Pulang <strong>WFO — Hadir di Kampus</strong> (kamera wajah + GPS kampus). Untuk pegawai <strong>Shift</strong>, jadwal shift dan presensi pulang lintas hari terbaca otomatis.</div>
                </div>
                <div class="mb-3">
                    <div class="fw-bold text-primary"><i class="bi bi-2-circle-fill me-1"></i>Pengajuan WFH/WFA, Cuti &amp; Dinas (Jauh-Jauh Hari)</div>
                    <div class="text-muted">Buka menu <strong>Pengajuan WFH/Cuti</strong> di sidebar untuk mengajukan <em>WFH, WFA, Dinas Luar, Dinas Dalam, Izin, Sakit, atau Cuti</em> kapan saja beserta lampiran data dukung. Khusus <strong>WFH / WFA</strong>, setelah disetujui Admin Anda tetap melakukan Presensi Masuk &amp; Pulang di Beranda, lalu mengisi <strong>Laporan Harian (Google Drive)</strong> di menu <em>Daftar Presensi</em> (tersedia opsi <strong>Simpan Draft</strong> &amp; <strong>Kirim &amp; Kunci Final</strong>).</div>
                </div>
                <div class="mb-3">
                    <div class="fw-bold text-primary"><i class="bi bi-3-circle-fill me-1"></i>Presensi Apel Pagi &amp; Upacara</div>
                    <div class="text-muted">Buka menu <strong>Apel &amp; Upacara</strong> lalu klik <strong>Scan QR Apel</strong> pada lokasi pelaksanaan (dilengkapi foto langsung di lapangan &amp; GPS kampus; tersedia opsi <em>Scan QR via Kamera Bawaan HP</em>), atau gunakan tombol <strong>Izin / Tugas</strong> jika berhalangan.</div>
                </div>
                <div class="mb-3">
                    <div class="fw-bold text-primary"><i class="bi bi-4-circle-fill me-1"></i>Kendala / Lupa Presensi (Sanggah)</div>
                    <div class="text-muted">Untuk kendala presensi harian ajukan lewat menu <strong>Sanggah Presensi Harian</strong>. Untuk kendala/lupa presensi Apel atau Upacara ajukan lewat <strong>Apel &amp; Upacara &rarr; Form Pengajuan Sanggah Apel / Upacara</strong> disertai bukti pendukung.</div>
                </div>
                <div class="mb-3">
                    <div class="fw-bold text-primary"><i class="bi bi-5-circle-fill me-1"></i>Cek Jam Kerja &amp; Rincian Remunerasi (P2)</div>
                    <div class="text-muted">Buka menu <strong>Daftar Presensi</strong> untuk melihat rekap log kehadiran harian &amp; total jam kerja, serta menu <strong>Rincian Remunerasi (P2)</strong> untuk memantau nilai kinerja, unsur pengurang, dan capaian akhir P2 Anda.</div>
                </div>
                <div class="mb-0">
                    <div class="fw-bold text-primary"><i class="bi bi-6-circle-fill me-1"></i>Pengumuman &amp; Informasi Resmi</div>
                    <div class="text-muted">Pengumuman baru dari Admin tampil di bagian atas <strong>Beranda</strong> dan akan otomatis menghilang dari Beranda setelah Anda membacanya. Arsip lengkap seluruh pengumuman tetap tersimpan di menu <strong>Pengumuman</strong>.</div>
                </div>
            </div>
            <div class="modal-footer py-2 d-flex flex-wrap justify-content-between align-items-center gap-2">
                <?php $ver_pdf_pgw = @filemtime(__DIR__ . '/../assets/docs/Modul_Panduan_Portal_Pegawai_SIAP_PKTJ.pdf') ?: time(); ?>
                <a href="../assets/docs/Modul_Panduan_Portal_Pegawai_SIAP_PKTJ.pdf?v=<?= $ver_pdf_pgw; ?>" download="Modul_Panduan_Portal_Pegawai_SIAP_PKTJ.pdf" target="_blank" class="btn btn-outline-primary btn-sm fw-semibold">
                    <i class="bi bi-file-earmark-pdf-fill text-danger me-1"></i>Download Panduan Lengkap (PDF)
                </a>
                <button type="button" class="btn btn-primary btn-sm px-4 fw-semibold" data-bs-dismiss="modal">Mengerti</button>
            </div>
        </div>
    </div>
</div>

<!-- Modal Panduan Pasang di Layar Utama HP (PWA) -->
<div class="modal fade" id="modalPanduanPwa" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white">
                <h6 class="modal-title fw-bold"><i class="bi bi-phone-fill me-2"></i>Pasang SIAP PKTJ di Layar Utama HP</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <p class="text-muted mb-3">Memasang ikon <strong>SIAP PKTJ</strong> di layar utama HP membuat presensi jauh lebih cepat (1 ketuk seperti aplikasi) dan menghindari kendala GPS/kamera dari browser dalam WhatsApp.</p>
                <div class="p-3 bg-light rounded-3 border mb-2">
                    <div class="fw-bold text-dark mb-1"><i class="bi bi-android2 text-success me-1"></i>HP Android (Google Chrome)</div>
                    <ol class="mb-0 ps-3 text-muted">
                        <li>Buka <strong>siap.pktj.ac.id</strong> di aplikasi <strong>Google Chrome</strong> (jangan dari dalam WhatsApp).</li>
                        <li>Ketuk ikon titik tiga (<strong>⋮</strong>) di pojok kanan atas Chrome.</li>
                        <li>Pilih <strong>Instal aplikasi</strong> atau <strong>Tambahkan ke layar utama</strong> → ketuk <strong>Instal / Tambah</strong>.</li>
                    </ol>
                </div>
                <div class="p-3 bg-light rounded-3 border">
                    <div class="fw-bold text-dark mb-1"><i class="bi bi-apple text-dark me-1"></i>iPhone / iPad (Safari)</div>
                    <ol class="mb-0 ps-3 text-muted">
                        <li>Buka <strong>siap.pktj.ac.id</strong> di browser <strong>Safari</strong>.</li>
                        <li>Ketuk ikon <strong>Bagikan / Share</strong> (kotak dengan panah ke atas) di bagian bawah.</li>
                        <li>Gulir ke bawah lalu pilih <strong>Tambahkan ke Layar Utama (Add to Home Screen)</strong> → ketuk <strong>Tambah</strong>.</li>
                    </ol>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-primary btn-sm px-4 fw-semibold" data-bs-dismiss="modal">Mengerti</button>
            </div>
        </div>
    </div>
</div>

<script>
var siapDeferredPrompt = null;
var siapIsStandalone = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;

if ('serviceWorker' in navigator) {
    window.addEventListener('load', function() {
        navigator.serviceWorker.register('../sw.js').catch(function() {});
    });
}
window.addEventListener('beforeinstallprompt', function(e) {
    e.preventDefault();
    siapDeferredPrompt = e;
    var bnr = document.getElementById('bannerPasangPwa');
    if (bnr && !siapIsStandalone && !localStorage.getItem('siap_pwa_dismiss_ts')) {
        bnr.classList.remove('d-none');
    }
});
window.addEventListener('appinstalled', function() {
    siapDeferredPrompt = null;
    var bnr = document.getElementById('bannerPasangPwa');
    if (bnr) bnr.classList.add('d-none');
    var btnMenu = document.getElementById('btnMenuPasangPwa');
    if (btnMenu) btnMenu.classList.add('d-none');
});
document.addEventListener('DOMContentLoaded', function() {
    if (siapIsStandalone) {
        var bnr = document.getElementById('bannerPasangPwa');
        if (bnr) bnr.classList.add('d-none');
        var btnMenu = document.getElementById('btnMenuPasangPwa');
        if (btnMenu) btnMenu.classList.add('d-none');
    } else {
        var disTs = parseInt(localStorage.getItem('siap_pwa_dismiss_ts') || '0', 10);
        var bnr = document.getElementById('bannerPasangPwa');
        if (bnr && (!disTs || (Date.now() - disTs) > 7 * 86400 * 1000)) {
            bnr.classList.remove('d-none');
        }
    }
});
function tutupBannerPwa() {
    localStorage.setItem('siap_pwa_dismiss_ts', String(Date.now()));
    var bnr = document.getElementById('bannerPasangPwa');
    if (bnr) bnr.classList.add('d-none');
}
function pasangAplikasiSiap() {
    if (siapDeferredPrompt) {
        siapDeferredPrompt.prompt();
        siapDeferredPrompt.userChoice.then(function() {
            siapDeferredPrompt = null;
        });
    } else {
        var elM = document.getElementById('modalPanduanPwa');
        if (elM && typeof bootstrap !== 'undefined') {
            new bootstrap.Modal(elM).show();
        }
    }
}
function togglePgwSidebarMobile() {
    var drawer = document.getElementById('pgwSidebarDrawer');
    var backdrop = document.getElementById('pgwSidebarBackdrop');
    if (!drawer) return;
    drawer.classList.toggle('open-mobile');
    if (backdrop) backdrop.classList.toggle('show');
}
function tandaiSatuNotif(idN) {
    if (!idN) return;
    var fd = new FormData();
    fd.append('id_notif', idN);
    if (window.CSRF_TOKEN) fd.append('csrf_token', window.CSRF_TOKEN);
    navigator.sendBeacon ? navigator.sendBeacon('notif_action.php', fd) : fetch('notif_action.php', { method: 'POST', body: fd });
}
function tutupFloatingNotif(idN) {
    var el = document.getElementById('floatingPushNotif');
    if (el) el.remove();
    tandaiSatuNotif(idN);
    document.querySelectorAll('.badge-notif-bell').forEach(function(b) {
        var n = Math.max(0, parseInt(b.textContent || '0', 10) - 1);
        if (n <= 0) b.remove();
        else b.textContent = n;
    });
}
function tutupItemNotifBeranda(idN) {
    var row = document.getElementById('itemNotifBeranda' + idN);
    if (row) row.remove();
    tandaiSatuNotif(idN);
    var kartu = document.getElementById('kartuNotifVerifBeranda');
    if (kartu && kartu.querySelectorAll('[id^="itemNotifBeranda"]').length === 0) {
        kartu.remove();
    }
    var fl = document.getElementById('floatingPushNotif');
    if (fl) fl.remove();
    document.querySelectorAll('.badge-notif-bell').forEach(function(b) {
        var n = Math.max(0, parseInt(b.textContent || '0', 10) - 1);
        if (n <= 0) b.remove();
        else b.textContent = n;
    });
}
function tandaiSemuaNotifDibaca() {
    var fd = new FormData();
    fd.append('baca_semua', '1');
    if (window.CSRF_TOKEN) fd.append('csrf_token', window.CSRF_TOKEN);
    fetch('notif_action.php', { method: 'POST', body: fd }).then(function() {
        document.querySelectorAll('.badge-notif-bell').forEach(function(b) { b.remove(); });
        var fl = document.getElementById('floatingPushNotif');
        if (fl) fl.remove();
        var kb = document.getElementById('kartuNotifVerifBeranda');
        if (kb) kb.remove();
        document.querySelectorAll('.dropdown-item.bg-primary-subtle').forEach(function(item) {
            item.classList.remove('bg-primary-subtle');
        });
    });
}
</script>
