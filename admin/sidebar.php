<?php
include_once __DIR__ . '/../config/akses_role.php';

$halaman_aktif = basename($_SERVER['PHP_SELF']);
$base_admin = '';

if (!function_exists('cariFileAdmin')) {
    function cariFileAdmin($kandidat, $default) {
        foreach ($kandidat as $file) {
            if (file_exists(__DIR__ . '/' . $file)) {
                return $file;
            }
        }
        return $default;
    }
}

$link_jabatan       = cariFileAdmin(['data_jabatan.php', 'jabatan.php', 'master_jabatan.php'], 'data_jabatan.php');
$link_pegawai       = cariFileAdmin(['data_pegawai.php', 'pegawai.php', 'master_pegawai.php'], 'data_pegawai.php');
$link_unit_kerja    = 'unit_kerja.php';
$link_jam_kerja     = cariFileAdmin(['master_absensi.php', 'jam_kerja.php', 'pengaturan_absensi.php'], 'master_absensi.php');
$link_jadwal        = cariFileAdmin(['master_jadwal.php', 'jadwal_shift.php', 'plotting_shift.php'], 'master_jadwal.php');
$link_tukar_shift   = cariFileAdmin(['tukar_shift.php', 'persetujuan_tukar_shift.php'], 'tukar_shift.php');
$link_sanggah       = 'sanggah_absensi.php';
$link_lokasi        = cariFileAdmin(['master_lokasi.php', 'lokasi.php', 'lokasi_absen.php'], 'master_lokasi.php');
$link_fingerspot    = cariFileAdmin(['fingerspot.php', 'mesin_fingerspot.php'], 'fingerspot.php');
$link_verif_absen   = cariFileAdmin(['verifikasi_absensi.php', 'verifikasi_data_dukung.php'], 'verifikasi_absensi.php');
$link_verif_wfh_wfa = 'verifikasi_wfh_wfa.php';
$link_wfa_massal    = 'wfa_massal.php';
$link_pengumuman    = 'pengumuman.php';
$link_rekap         = cariFileAdmin(['rekap_absensi.php', 'rekap.php', 'data_absensi.php'], 'rekap_absensi.php');
$link_rekap_blu     = cariFileAdmin(['rekap_bulanan.php', 'rekap_kehadiran_blu.php'], 'rekap_bulanan.php');
$link_statistik     = 'statistik_absensi.php';
$link_radar_anomali = 'radar_anomali.php';
$link_apel_upacara  = cariFileAdmin(['rekap_apel_upacara.php', 'apel_upacara.php'], 'rekap_apel_upacara.php');
$link_sanggah_au    = 'sanggah_apel_upacara.php';
$link_nilai_kinerja = cariFileAdmin(['input_nilai_kinerja.php', 'nilai_kinerja.php'], 'input_nilai_kinerja.php');
$link_remunerasi    = cariFileAdmin(['remunerasi.php', 'hitung_remunerasi.php', 'laporan_remunerasi.php'], 'remunerasi.php');
$link_backup        = cariFileAdmin(['backup_data.php', 'backup.php'], 'backup_data.php');
$link_pengaturan    = cariFileAdmin(['pengaturan_login.php', 'pengaturan.php', 'ganti_background.php'], 'pengaturan_login.php');
$link_role          = 'manajemen_role.php';

// Cek hak akses & status aktif untuk grup menu Pengaturan
$akses_backup = (!isset($koneksi) or bolehAksesMenu($koneksi, 'backup_data'));
$akses_bg     = (!isset($koneksi) or bolehAksesMenu($koneksi, 'ganti_background'));
$akses_role   = (!isset($koneksi) or bolehAksesMenu($koneksi, 'manajemen_role'));
$tampil_pengaturan = ($akses_backup or $akses_bg or $akses_role);
$is_pengaturan_aktif = in_array($halaman_aktif, [$link_backup, $link_pengaturan, $link_role]);

$jml_pending_shift      = 0;
$jml_pending_sanggah    = 0;
$jml_pending_verif      = 0;
$jml_pending_apel_au    = 0;
$jml_pending_sanggah_au = 0;

// Default warna tema
$tema_menu  = '#0d6efd';
$tema_teks  = '#ffffff';
$tema_latar = '#f8f9fa';

if (isset($koneksi) and $koneksi) {
    $cek_tbl_ts = @mysqli_query($koneksi, "SHOW TABLES LIKE 'pengajuan_tukar_shift'");
    if ($cek_tbl_ts and mysqli_num_rows($cek_tbl_ts) > 0) {
        $unit_kunci_sb = function_exists('getUnitShiftKhususRole') ? getUnitShiftKhususRole($koneksi) : null;
        $and_unit_ts = ($unit_kunci_sb !== null)
            ? " AND (CASE WHEN LOWER(TRIM(COALESCE(p.unit_shift,''))) = 'poliklinik' THEN 'Poliklinik' ELSE 'Pusbangkar' END) = '" . mysqli_real_escape_string($koneksi, $unit_kunci_sb) . "'"
            : "";
        $q_cnt_ts = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM pengajuan_tukar_shift t INNER JOIN pegawai p ON t.id_pengaju = p.id_pegawai INNER JOIN pegawai p2 ON COALESCE(NULLIF(t.id_pengganti, 0), t.id_rekan) = p2.id_pegawai WHERE t.status IN ('Menunggu','Pending') $and_unit_ts");
        if ($q_cnt_ts and $d_ts = mysqli_fetch_assoc($q_cnt_ts)) {
            $jml_pending_shift = (int) $d_ts['total'];
        }
    }

    $cek_tbl_sg = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_absensi'");
    if ($cek_tbl_sg and mysqli_num_rows($cek_tbl_sg) > 0) {
        $q_cnt_sg = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM sanggah_absensi s INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai WHERE s.status='Menunggu'");
        if ($q_cnt_sg and $d_sg = mysqli_fetch_assoc($q_cnt_sg)) {
            $jml_pending_sanggah = (int) $d_sg['total'];
        }
    }

    // Hitung jumlah pengajuan data dukung & WFH/WFA yang masih menunggu verifikasi
    $jml_pending_wfh_wfa = 0;
    $cek_kol_sv = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'status_verif'");
    if ($cek_kol_sv and mysqli_num_rows($cek_kol_sv) > 0) {
        $st_wajib_sb = "'Cuti', 'Dinas Luar', 'Dinas Dalam', 'Izin', 'Sakit'";
        $q_cnt_vf = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM absensi a
            INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
            WHERE (a.status_kerja IN ($st_wajib_sb) OR a.status IN ($st_wajib_sb)) 
            AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%')
            AND (a.status_verif IS NULL OR a.status_verif = '' OR a.status_verif = 'Menunggu')");
        if ($q_cnt_vf and $d_vf = mysqli_fetch_assoc($q_cnt_vf)) {
            $jml_pending_verif = (int) $d_vf['total'];
        }
        $q_cnt_wfa = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM absensi a
            INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai
            WHERE a.status_kerja IN ('WFH', 'WFA') 
            AND (a.keterangan IS NULL OR a.keterangan NOT LIKE 'Digital Office:%')
            AND (a.status_verif IS NULL OR a.status_verif = '' OR a.status_verif = 'Menunggu')");
        if ($q_cnt_wfa and $d_wfa = mysqli_fetch_assoc($q_cnt_wfa)) {
            $jml_pending_wfh_wfa = (int) $d_wfa['total'];
        }
    }

        // Hitung jumlah indikasi Fake GPS / Anomali bulan berjalan
    $jml_anomali_bln = 0;
    $cek_col_anom_sb = @mysqli_query($koneksi, "SHOW COLUMNS FROM absensi LIKE 'flag_anomali'");
    if ($cek_col_anom_sb && mysqli_num_rows($cek_col_anom_sb) > 0) {
        $bln_sb_anom = date('Y-m');
        $q_cnt_anom = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM absensi a INNER JOIN pegawai p ON a.id_pegawai = p.id_pegawai WHERE a.tanggal LIKE '$bln_sb_anom%' AND a.flag_anomali=1");
        if ($q_cnt_anom && $d_anom = mysqli_fetch_assoc($q_cnt_anom)) {
            $jml_anomali_bln = (int) $d_anom['total'];
        }
    }

    // Hitung antrean verifikasi akun baru & registrasi wajah pegawai
    $jml_pending_akun_wajah = 0;
    $q_cnt_aw = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM pegawai WHERE status_akun='Menunggu' OR status_verif_wajah='Menunggu'");
    if ($q_cnt_aw and $d_aw = mysqli_fetch_assoc($q_cnt_aw)) {
        $jml_pending_akun_wajah = (int) $d_aw['total'];
    }

    // Hitung sanggah & data dukung web Apel/Upacara yang masih Menunggu
    $cek_tbl_sg_au = @mysqli_query($koneksi, "SHOW TABLES LIKE 'sanggah_apel_upacara'");
    if ($cek_tbl_sg_au and mysqli_num_rows($cek_tbl_sg_au) > 0) {
        $q_cnt_sg_au = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM sanggah_apel_upacara s INNER JOIN pegawai p ON s.id_pegawai = p.id_pegawai INNER JOIN jadwal_apel_upacara j ON s.id_jadwal = j.id_jadwal WHERE s.status='Menunggu'");
        if ($q_cnt_sg_au and $d_sga = mysqli_fetch_assoc($q_cnt_sg_au)) {
            $jml_pending_sanggah_au = (int) $d_sga['total'];
        }
    }
    $cek_tbl_log_au = @mysqli_query($koneksi, "SHOW TABLES LIKE 'log_apel_upacara_pegawai'");
    if ($cek_tbl_log_au and mysqli_num_rows($cek_tbl_log_au) > 0) {
        $cek_kol_sv_au = @mysqli_query($koneksi, "SHOW COLUMNS FROM log_apel_upacara_pegawai LIKE 'status_verif'");
        if ($cek_kol_sv_au and mysqli_num_rows($cek_kol_sv_au) > 0) {
            $q_cnt_web_au = @mysqli_query($koneksi, "SELECT COUNT(*) AS total FROM log_apel_upacara_pegawai l INNER JOIN pegawai p ON l.id_pegawai = p.id_pegawai INNER JOIN jadwal_apel_upacara j ON l.id_jadwal = j.id_jadwal WHERE l.metode_absen='Web' AND l.status_verif='Menunggu'");
            if ($q_cnt_web_au and $d_wau = mysqli_fetch_assoc($q_cnt_web_au)) {
                $jml_pending_apel_au = (int) $d_wau['total'];
            }
        }
    }

    // Ambil pengaturan warna menu & latar belakang dari tabel pengaturan
    $cek_tbl_pg = @mysqli_query($koneksi, "SHOW TABLES LIKE 'pengaturan'");
    if ($cek_tbl_pg and mysqli_num_rows($cek_tbl_pg) > 0) {
        $q_pg = @mysqli_query($koneksi, "SELECT * FROM pengaturan WHERE id=1 LIMIT 1");
        if ($q_pg and $d_pg = mysqli_fetch_assoc($q_pg)) {
            if (!empty($d_pg['warna_menu']))      $tema_menu  = $d_pg['warna_menu'];
            if (!empty($d_pg['warna_teks_menu'])) $tema_teks  = $d_pg['warna_teks_menu'];
            if (!empty($d_pg['warna_latar']))     $tema_latar = $d_pg['warna_latar'];
        }
    }
}

$nama_role_tampil = isset($koneksi) ? getNamaRoleAktif($koneksi) : 'Super Admin';
?>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<?php $ikon_siap_v = @filemtime(__DIR__ . '/../assets/img/ikon_siap_pktj.png') ?: 1; ?>
<link rel="icon" type="image/png" href="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_v; ?>">
<link rel="apple-touch-icon" href="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_v; ?>">
<style>
    @keyframes siapFloat {
        0%, 100% { transform: translateY(0px); }
        50% { transform: translateY(-2px); }
    }
    .siap-brand-img {
        width: 38px;
        height: 38px;
        object-fit: contain;
        background: #ffffff;
        padding: 2px;
        border-radius: 10px;
        border: 1.5px solid rgba(255,255,255,0.65);
        box-shadow: 0 3px 10px rgba(0,0,0,0.18);
        animation: siapFloat 3.6s ease-in-out infinite;
        flex-shrink: 0;
    }
    @media screen {
        body {
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif !important;
        }
    }
    .sidebar-group-toggle {
        display: flex;
        align-items: center;
        justify-content: space-between;
        width: 100%;
        background: transparent;
        border: 0;
        color: <?= htmlspecialchars($tema_teks); ?> !important;
        font-size: 0.7rem;
        font-weight: 700;
        letter-spacing: 0.07em;
        text-transform: uppercase;
        opacity: 0.82;
        padding: 9px 10px 5px;
        margin-top: 4px;
        border-radius: 8px;
        cursor: pointer;
        text-align: left;
    }
    .sidebar-group-toggle:hover {
        background: rgba(255, 255, 255, 0.12);
        opacity: 1;
    }
    .sidebar-search-input {
        background: rgba(255, 255, 255, 0.16) !important;
        border: 1px solid rgba(255, 255, 255, 0.28) !important;
        color: <?= htmlspecialchars($tema_teks); ?> !important;
        font-size: 0.8rem !important;
        border-radius: 9px !important;
        padding: 5px 10px !important;
    }
    .sidebar-search-input::placeholder {
        color: rgba(255, 255, 255, 0.75) !important;
    }
    .sidebar-search-input:focus {
        background: rgba(255, 255, 255, 0.24) !important;
        box-shadow: none !important;
    }
    @media (min-width: 768px) {
        .sidebar,
        div.sidebar {
            width: 250px !important;
            min-width: 250px !important;
            max-width: 250px !important;
            flex: 0 0 250px !important;
        }
        .container-fluid > .row {
            flex-wrap: nowrap;
        }
        .container-fluid > .row > .col-md-10 {
            flex: 1 1 0% !important;
            width: auto !important;
            max-width: none !important;
            min-width: 0 !important;
        }
    }
    html body,
    body.bg-light,
    .container-fluid {
        background-color: <?= htmlspecialchars($tema_latar); ?> !important;
    }
    .card {
        border: 1px solid rgba(15, 23, 42, 0.06) !important;
        border-radius: 0.95rem !important;
        box-shadow: 0 4px 18px rgba(15, 23, 42, 0.05) !important;
    }
    .card-header {
        border-top-left-radius: 0.95rem !important;
        border-top-right-radius: 0.95rem !important;
        border-bottom: 1px solid #eef2f6 !important;
    }
    .table thead th {
        background-color: #f8fafc;
        color: #334155;
        font-weight: 700;
        border-bottom-color: #e2e8f0;
    }
    .table-scroll-sticky {
        max-height: 70vh;
        overflow: auto;
        position: relative;
        scrollbar-width: thin;
        -webkit-overflow-scrolling: touch;
        touch-action: pan-x pan-y;
    }
    .matrix-wrapper,
    .table-responsive {
        -webkit-overflow-scrolling: touch;
        touch-action: pan-x pan-y;
    }
    @media (max-width: 767.98px) {
        .container-fluid > .row > .col-md-10.p-4 {
            padding: 0.75rem !important;
        }
        .matrix-wrapper {
            max-height: 66vh !important;
        }
        .matrix-wrapper:not(#matrixWrapperShift) .sticky-col-no {
            display: none !important;
        }
        .matrix-wrapper:not(#matrixWrapperShift) .sticky-col-nama {
            left: 0 !important;
            min-width: 135px !important;
            max-width: 155px !important;
            white-space: normal !important;
            word-break: break-word;
            font-size: 11px !important;
        }
        .matrix-wrapper:not(#matrixWrapperShift) .sticky-freeze-foot {
            left: 0 !important;
        }
    }
    @media (orientation: landscape) and (max-height: 550px) {
        .sidebar,
        div.sidebar {
            width: 195px !important;
            min-width: 195px !important;
            max-width: 195px !important;
            flex: 0 0 195px !important;
        }
        .container-fluid > .row > .col-md-10.p-4 {
            padding: 0.75rem !important;
        }
        .matrix-wrapper {
            max-height: 76vh !important;
        }
        .matrix-wrapper:not(#matrixWrapperShift) .sticky-col-nama {
            min-width: 155px !important;
            max-width: 175px !important;
            white-space: normal !important;
            font-size: 11.5px !important;
        }
    }
    .table-scroll-sticky thead th {
        position: sticky;
        top: 0;
        z-index: 3;
        background-color: #f8fafc !important;
        box-shadow: inset 0 -1px 0 #e2e8f0;
    }
    .table-hover tbody tr:hover {
        background-color: #f8fafc;
    }
    .form-control, .form-select {
        border-radius: 0.55rem;
        border-color: #cbd5e1;
    }
    .form-control:focus, .form-select:focus {
        border-color: #3b82f6;
        box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.14);
    }
    .btn {
        border-radius: 0.55rem;
        transition: transform 0.12s ease, box-shadow 0.15s ease, background-color 0.15s ease;
    }
    .btn-group > .btn {
        border-radius: 0;
    }
    .btn-group > .btn:first-child {
        border-top-left-radius: 0.55rem;
        border-bottom-left-radius: 0.55rem;
    }
    .btn-group > .btn:last-child {
        border-top-right-radius: 0.55rem;
        border-bottom-right-radius: 0.55rem;
    }
    .modal-content {
        border: 0;
        border-radius: 1rem;
        box-shadow: 0 20px 45px rgba(15, 23, 42, 0.18);
    }
    .sidebar,
    div.sidebar {
        background: linear-gradient(180deg, rgba(9, 25, 52, 0.28) 0%, rgba(9, 25, 52, 0.62) 100%), <?= htmlspecialchars($tema_menu); ?> !important;
        background-color: <?= htmlspecialchars($tema_menu); ?> !important;
        color: <?= htmlspecialchars($tema_teks); ?> !important;
        box-shadow: 4px 0 24px rgba(15, 23, 42, 0.14);
        border-right: 1px solid rgba(255, 255, 255, 0.10);
    }
    /* Desktop: Sidebar mengunci tinggi layar (100vh), menu tengah scroll mandiri, Logout terkunci di bawah */
    @media (min-width: 768px) {
        .sidebar,
        div.sidebar {
            position: sticky;
            top: 0;
            height: 100vh;
            max-height: 100vh;
            overflow: hidden;
        }
    }
    .sidebar-menu-scroll {
        flex: 1 1 auto;
        overflow-y: auto;
        overflow-x: hidden;
        padding-top: 4px;
        padding-right: 4px;
        scrollbar-width: thin;
        scrollbar-color: rgba(255, 255, 255, 0.28) transparent;
    }
    .sidebar-menu-scroll::-webkit-scrollbar {
        width: 4px;
    }
    .sidebar-menu-scroll::-webkit-scrollbar-button {
        display: none;
    }
    .sidebar-menu-scroll::-webkit-scrollbar-thumb {
        background-color: rgba(255, 255, 255, 0.28);
        border-radius: 999px;
    }
    .sidebar a,
    .sidebar h5,
    .sidebar small,
    .sidebar div {
        color: <?= htmlspecialchars($tema_teks); ?> !important;
    }
    .sidebar a.sb-menu-link {
        text-decoration: none;
        display: flex;
        align-items: center;
        gap: 9px;
        padding: 7.5px 11px;
        border-radius: 9px;
        margin-bottom: 2px;
        font-weight: 500;
        font-size: 0.82rem;
        line-height: 1.25;
        transition: background-color 0.15s ease, color 0.15s ease, transform 0.12s ease;
    }
    .sidebar a.sb-menu-link i {
        font-size: 0.92rem;
        opacity: 0.9;
        flex-shrink: 0;
    }
    .sidebar a.sb-menu-link:hover {
        background-color: rgba(255, 255, 255, 0.14) !important;
        color: <?= htmlspecialchars($tema_teks); ?> !important;
        transform: translateX(2px);
    }
    .sidebar a.sb-menu-link.active {
        background-color: <?= htmlspecialchars($tema_teks); ?> !important;
        color: <?= htmlspecialchars($tema_menu); ?> !important;
        font-weight: 700;
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.16);
    }
    .sidebar a.sb-menu-link.active i {
        color: <?= htmlspecialchars($tema_menu); ?> !important;
        opacity: 1;
    }
    .sb-footer-card {
        background: rgba(255, 255, 255, 0.10);
        border: 1px solid rgba(255, 255, 255, 0.16);
        border-radius: 10px;
        padding: 8px 10px;
    }
    .sidebar .menu-parent-active {
        background-color: rgba(255, 255, 255, 0.18) !important;
        font-weight: 700;
    }
    .sidebar .submenu-box {
        padding-left: 12px;
        margin-left: 10px;
        border-left: 2px solid rgba(255, 255, 255, 0.35);
        margin-bottom: 6px;
    }
    .sidebar .submenu-box a {
        padding: 7px 12px;
        font-size: 0.83rem;
        margin-bottom: 3px;
    }
    .btn-primary {
        background-color: <?= htmlspecialchars($tema_menu); ?> !important;
        border-color: <?= htmlspecialchars($tema_menu); ?> !important;
        color: <?= htmlspecialchars($tema_teks); ?> !important;
    }

    /* Mobile Top Bar & Slide-out Drawer untuk HP (< 768px) */
    .admin-mobile-topbar {
        display: none;
    }
    .admin-sidebar-backdrop {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, 0.55);
        backdrop-filter: blur(2px);
        z-index: 1040;
    }
    .admin-sidebar-backdrop.show {
        display: block;
    }

    @media (max-width: 767.98px) {
        body {
            padding-top: 58px;
        }
        .admin-mobile-topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            position: fixed;
            top: 0;
            left: 0;
            right: 0;
            height: 58px;
            padding: 0 14px;
            background: <?= htmlspecialchars($tema_menu); ?> !important;
            color: <?= htmlspecialchars($tema_teks); ?> !important;
            box-shadow: 0 3px 14px rgba(15, 23, 42, 0.16);
            z-index: 1035;
        }
        .sidebar,
        div.sidebar {
            position: fixed !important;
            top: 0;
            left: -285px;
            bottom: 0;
            width: 270px !important;
            max-width: 82vw;
            height: 100dvh;
            overflow: hidden;
            z-index: 1050;
            transition: left 0.24s ease;
        }
        .sidebar.open-mobile,
        div.sidebar.open-mobile {
            left: 0 !important;
        }
        .col-md-10,
        .flex-grow-1 {
            width: 100% !important;
            padding: 14px !important;
        }
    }
</style>

<!-- Mobile Top Header (HP) -->
<div class="admin-mobile-topbar no-print">
    <div class="d-flex align-items-center gap-2">
        <button type="button" class="btn btn-sm border-0 p-1 px-2" onclick="toggleAdminSidebarMobile()" style="background: rgba(255,255,255,0.18); color: <?= htmlspecialchars($tema_teks); ?>;">
            <i class="bi bi-list fs-4"></i>
        </button>
        <img src="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_v; ?>" alt="SIAP PKTJ" class="siap-brand-img" style="width: 32px; height: 32px; border-radius: 8px;">
        <div class="lh-1">
            <div class="fw-bold" style="font-size: 0.95rem;">SIAP PKTJ</div>
            <small style="font-size: 0.7rem; opacity: 0.85;"><?= htmlspecialchars($nama_role_tampil); ?></small>
        </div>
    </div>
    <a href="../auth/logout.php" class="btn btn-sm btn-light fw-semibold" style="color: <?= htmlspecialchars($tema_menu); ?>;">
        <i class="bi bi-box-arrow-right"></i>
    </a>
</div>
<div id="adminSidebarBackdrop" class="admin-sidebar-backdrop no-print" onclick="toggleAdminSidebarMobile()"></div>

<div id="adminSidebarDrawer" class="col-md-2 sidebar p-3 d-flex flex-column no-print" style="background-color: <?= htmlspecialchars($tema_menu); ?> !important; color: <?= htmlspecialchars($tema_teks); ?> !important;">
    <!-- 1. Header Atas (Tetap) -->
    <div class="d-flex justify-content-between align-items-center pb-2 mb-2 border-bottom border-light border-opacity-25 flex-shrink-0">
        <div class="d-flex align-items-center gap-2">
            <img src="../assets/img/ikon_siap_pktj.png?v=<?= $ikon_siap_v; ?>" alt="SIAP PKTJ" class="siap-brand-img">
            <div class="lh-sm">
                <h5 class="fw-bold mb-0" style="font-size: 1rem;">SIAP PKTJ</h5>
                <small class="d-block" style="font-size: 11px; opacity: 0.82;">Panel Administrator</small>
            </div>
        </div>
        <button type="button" class="btn btn-sm d-md-none border-0 p-1" onclick="toggleAdminSidebarMobile()" style="color: <?= htmlspecialchars($tema_teks); ?>;">
            <i class="bi bi-x-lg"></i>
        </button>
    </div>

    <!-- 2. Daftar Menu (Area Scroll Mandiri) -->
    <?php
    $jml_menu_role_sb = isset($koneksi) ? count(getMenuDiizinkan($koneksi)) : 24;
    $buka_semua_sb    = ($jml_menu_role_sb <= 6);
    $is_master_aktif  = in_array($halaman_aktif, [$link_jabatan, $link_pegawai, $link_unit_kerja, $link_jam_kerja, $link_jadwal, $link_lokasi, $link_fingerspot], true);
    $is_ops_aktif     = in_array($halaman_aktif, [$link_tukar_shift, $link_sanggah, $link_sanggah_au, $link_verif_absen, $link_verif_wfh_wfa, $link_wfa_massal, $link_pengumuman], true);
    $is_lap_aktif     = in_array($halaman_aktif, [$link_rekap, $link_rekap_blu, $link_apel_upacara, $link_nilai_kinerja, $link_remunerasi, $link_statistik, $link_radar_anomali], true);
    $badge_grup_master = (!isset($koneksi) || bolehAksesMenu($koneksi, 'data_pegawai')) ? (int)($jml_pending_akun_wajah ?? 0) : 0;
    $badge_grup_ops    = ((!isset($koneksi) || bolehAksesMenu($koneksi, 'tukar_shift')) ? (int)$jml_pending_shift : 0)
                       + ((!isset($koneksi) || bolehAksesMenu($koneksi, 'sanggah_absensi')) ? (int)$jml_pending_sanggah : 0)
                       + ((!isset($koneksi) || bolehAksesMenu($koneksi, 'sanggah_apel')) ? (int)$jml_pending_sanggah_au : 0)
                       + ((!isset($koneksi) || bolehAksesMenu($koneksi, 'verifikasi_berkas')) ? (int)$jml_pending_verif : 0)
                       + ((!isset($koneksi) || bolehAksesMenu($koneksi, 'verifikasi_wfh_wfa')) ? (int)($jml_pending_wfh_wfa ?? 0) : 0);
    $badge_grup_lap    = ((!isset($koneksi) || bolehAksesMenu($koneksi, 'rekap_apel')) ? (int)$jml_pending_apel_au : 0)
                       + ((!isset($koneksi) || bolehAksesMenu($koneksi, 'radar_anomali')) ? (int)($jml_anomali_bln ?? 0) : 0);
    $buka_master = ($buka_semua_sb || $is_master_aktif);
    $buka_ops    = ($buka_semua_sb || $is_ops_aktif || ($halaman_aktif === 'dashboard.php' && $badge_grup_ops > 0));
    $buka_lap    = ($buka_semua_sb || $is_lap_aktif || ($halaman_aktif === 'dashboard.php' && !$buka_ops));
    ?>
    <?php if (!$buka_semua_sb): ?>
        <div class="mb-2 flex-shrink-0">
            <input type="text" id="cariMenuSidebar" class="form-control form-control-sm sidebar-search-input" placeholder="Cari menu admin..." oninput="filterMenuSidebar(this.value)">
        </div>
    <?php endif; ?>
    <div class="sidebar-menu-scroll" id="sidebarMenuList">
        <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'dashboard')): ?>
            <a href="<?= $base_admin; ?>dashboard.php" class="sb-menu-link <?= ($halaman_aktif == 'dashboard.php') ? 'active' : ''; ?>"><i class="bi bi-speedometer2"></i><span>Dashboard</span></a>
        <?php endif; ?>

        <?php
        $ada_grup_master = (!isset($koneksi) || bolehAksesMenu($koneksi, 'data_jabatan') || bolehAksesMenu($koneksi, 'data_pegawai') || bolehAksesMenu($koneksi, 'unit_kerja') || bolehAksesMenu($koneksi, 'master_absensi') || bolehAksesMenu($koneksi, 'jadwal_shift') || bolehAksesMenu($koneksi, 'lokasi_absen') || bolehAksesMenu($koneksi, 'mesin_fingerspot'));
        if ($ada_grup_master):
        ?>
            <button type="button" class="sidebar-group-toggle" onclick="toggleGrupSidebar('grupMasterBox', 'panahMaster')">
                <span class="d-flex align-items-center gap-1">
                    <span>Master Data</span>
                    <?php if ($badge_grup_master > 0): ?><span class="badge bg-warning text-dark rounded-pill" style="font-size:10px;"><?= $badge_grup_master; ?></span><?php endif; ?>
                </span>
                <span id="panahMaster" style="font-size: 11px;"><?= $buka_master ? '&#9662;' : '&#9656;'; ?></span>
            </button>
            <div id="grupMasterBox" class="sb-group-box" data-default-open="<?= $buka_master ? '1' : '0'; ?>" style="display: <?= $buka_master ? 'block' : 'none'; ?>;">
                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'data_jabatan')): ?>
                    <a href="<?= $base_admin . $link_jabatan; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_jabatan) ? 'active' : ''; ?>"><i class="bi bi-briefcase"></i><span>Data Jabatan</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'data_pegawai')): ?>
                    <a href="<?= $base_admin . $link_pegawai; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_pegawai) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-people"></i><span>Data Pegawai</span></span>
                        <?php if (!empty($jml_pending_akun_wajah)): ?>
                            <span class="badge bg-warning text-dark rounded-pill"><?= $jml_pending_akun_wajah; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'unit_kerja')): ?>
                    <a href="<?= $base_admin . $link_unit_kerja; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_unit_kerja) ? 'active' : ''; ?>"><i class="bi bi-diagram-3"></i><span>Struktur Unit Kerja</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'master_absensi')): ?>
                    <a href="<?= $base_admin . $link_jam_kerja; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_jam_kerja) ? 'active' : ''; ?>"><i class="bi bi-clock"></i><span>Master Presensi</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'jadwal_shift')): ?>
                    <a href="<?= $base_admin . $link_jadwal; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_jadwal) ? 'active' : ''; ?>"><i class="bi bi-calendar-week"></i><span>Master Jadwal</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'lokasi_absen')): ?>
                    <a href="<?= $base_admin . $link_lokasi; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_lokasi) ? 'active' : ''; ?>"><i class="bi bi-geo-alt"></i><span>Master Lokasi</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'mesin_fingerspot')): ?>
                    <a href="<?= $base_admin . $link_fingerspot; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_fingerspot) ? 'active' : ''; ?>"><i class="bi bi-fingerprint"></i><span>Mesin Fingerspot</span></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php
        $ada_grup_ops = (!isset($koneksi) || bolehAksesMenu($koneksi, 'tukar_shift') || bolehAksesMenu($koneksi, 'sanggah_absensi') || bolehAksesMenu($koneksi, 'sanggah_apel') || bolehAksesMenu($koneksi, 'verifikasi_berkas') || bolehAksesMenu($koneksi, 'verifikasi_wfh_wfa') || bolehAksesMenu($koneksi, 'pengumuman'));
        if ($ada_grup_ops):
        ?>
            <button type="button" class="sidebar-group-toggle" onclick="toggleGrupSidebar('grupOpsBox', 'panahOps')">
                <span class="d-flex align-items-center gap-1">
                    <span>Operasional &amp; Verifikasi</span>
                    <?php if ($badge_grup_ops > 0): ?><span class="badge bg-warning text-dark rounded-pill" style="font-size:10px;"><?= $badge_grup_ops; ?></span><?php endif; ?>
                </span>
                <span id="panahOps" style="font-size: 11px;"><?= $buka_ops ? '&#9662;' : '&#9656;'; ?></span>
            </button>
            <div id="grupOpsBox" class="sb-group-box" data-default-open="<?= $buka_ops ? '1' : '0'; ?>" style="display: <?= $buka_ops ? 'block' : 'none'; ?>;">
                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'tukar_shift')): ?>
                    <a href="<?= $base_admin . $link_tukar_shift; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_tukar_shift) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-arrow-left-right"></i><span>Tukar Shift</span></span>
                        <?php if ($jml_pending_shift > 0): ?>
                            <span class="badge bg-danger rounded-pill"><?= $jml_pending_shift; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'sanggah_absensi')): ?>
                    <a href="<?= $base_admin . $link_sanggah; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_sanggah) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-chat-square-text"></i><span>Pengaturan Sanggah</span></span>
                        <?php if ($jml_pending_sanggah > 0): ?>
                            <span class="badge bg-warning text-dark rounded-pill"><?= $jml_pending_sanggah; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'sanggah_apel')): ?>
                    <a href="<?= $base_admin . $link_sanggah_au; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_sanggah_au) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-exclamation-triangle"></i><span>Sanggah Apel &amp; Upacara</span></span>
                        <?php if ($jml_pending_sanggah_au > 0): ?>
                            <span class="badge bg-warning text-dark rounded-pill"><?= $jml_pending_sanggah_au; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'verifikasi_berkas')): ?>
                    <a href="<?= $base_admin . $link_verif_absen; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_verif_absen) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-file-earmark-check"></i><span>Verifikasi Cuti &amp; Dinas</span></span>
                        <?php if ($jml_pending_verif > 0): ?>
                            <span class="badge bg-warning text-dark rounded-pill"><?= $jml_pending_verif; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'verifikasi_wfh_wfa')): ?>
                    <a href="<?= $base_admin . $link_verif_wfh_wfa; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_verif_wfh_wfa) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-laptop"></i><span>Rekap &amp; Verifikasi WFH/WFA</span></span>
                        <?php if ($jml_pending_wfh_wfa > 0): ?>
                            <span class="badge bg-warning text-dark rounded-pill"><?= $jml_pending_wfh_wfa; ?></span>
                        <?php endif; ?>
                    </a>
                    <a href="<?= $base_admin . $link_wfa_massal; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_wfa_massal) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-globe-asia-australia"></i><span>WFA / WFH Massal</span></span>
                    </a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'pengumuman')): ?>
                    <a href="<?= $base_admin . $link_pengumuman; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_pengumuman) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-megaphone"></i><span>Pengumuman &amp; Info</span></span>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php
        $ada_grup_lap = (!isset($koneksi) || bolehAksesMenu($koneksi, 'rekap_absensi') || bolehAksesMenu($koneksi, 'rekap_blu') || bolehAksesMenu($koneksi, 'rekap_apel') || bolehAksesMenu($koneksi, 'input_nilai_kinerja') || bolehAksesMenu($koneksi, 'remunerasi') || bolehAksesMenu($koneksi, 'statistik_absensi') || bolehAksesMenu($koneksi, 'radar_anomali'));
        if ($ada_grup_lap):
        ?>
            <button type="button" class="sidebar-group-toggle" onclick="toggleGrupSidebar('grupLapBox', 'panahLap')">
                <span class="d-flex align-items-center gap-1">
                    <span>Laporan &amp; Remunerasi</span>
                    <?php if ($badge_grup_lap > 0): ?><span class="badge bg-danger rounded-pill" style="font-size:10px;"><?= $badge_grup_lap; ?></span><?php endif; ?>
                </span>
                <span id="panahLap" style="font-size: 11px;"><?= $buka_lap ? '&#9662;' : '&#9656;'; ?></span>
            </button>
            <div id="grupLapBox" class="sb-group-box" data-default-open="<?= $buka_lap ? '1' : '0'; ?>" style="display: <?= $buka_lap ? 'block' : 'none'; ?>;">
                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'rekap_absensi')): ?>
                    <a href="<?= $base_admin . $link_rekap; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_rekap) ? 'active' : ''; ?>"><i class="bi bi-clipboard-data"></i><span>Rekap Presensi</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'rekap_blu')): ?>
                    <a href="<?= $base_admin . $link_rekap_blu; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_rekap_blu) ? 'active' : ''; ?>"><i class="bi bi-file-earmark-spreadsheet"></i><span>Rekap Kehadiran BLU</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'rekap_apel')): ?>
                    <a href="<?= $base_admin . $link_apel_upacara; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_apel_upacara) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-flag"></i><span>Rekap Apel &amp; Upacara</span></span>
                        <?php if ($jml_pending_apel_au > 0): ?>
                            <span class="badge bg-warning text-dark rounded-pill"><?= $jml_pending_apel_au; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'input_nilai_kinerja')): ?>
                    <a href="<?= $base_admin . $link_nilai_kinerja; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_nilai_kinerja) ? 'active' : ''; ?>"><i class="bi bi-graph-up-arrow"></i><span>Input Nilai Kinerja</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'remunerasi')): ?>
                    <a href="<?= $base_admin . $link_remunerasi; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_remunerasi) ? 'active' : ''; ?>"><i class="bi bi-cash-coin"></i><span>Remunerasi</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'statistik_absensi')): ?>
                    <a href="<?= $base_admin . $link_statistik; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_statistik) ? 'active' : ''; ?>"><i class="bi bi-bar-chart-line"></i><span>Statistik &amp; Audit Presensi</span></a>
                <?php endif; ?>

                <?php if (!isset($koneksi) or bolehAksesMenu($koneksi, 'radar_anomali')): ?>
                    <a href="<?= $base_admin . $link_radar_anomali; ?>" class="sb-menu-link justify-content-between <?= ($halaman_aktif == $link_radar_anomali) ? 'active' : ''; ?>">
                        <span class="d-flex align-items-center gap-2"><i class="bi bi-shield-exclamation"></i><span>Radar Anomali &amp; Fake GPS</span></span>
                        <?php if (!empty($jml_anomali_bln)): ?>
                            <span class="badge bg-danger rounded-pill"><?= $jml_anomali_bln; ?></span>
                        <?php endif; ?>
                    </a>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if ($tampil_pengaturan): ?>
            <button type="button" class="sidebar-group-toggle" onclick="toggleGrupSidebar('submenuPengaturan', 'panahPengaturan')">
                <span>Sistem &amp; Pengaturan</span>
                <span id="panahPengaturan" style="font-size: 11px;"><?= $is_pengaturan_aktif ? '&#9662;' : '&#9656;'; ?></span>
            </button>
            <div id="submenuPengaturan" class="sb-group-box" data-default-open="<?= $is_pengaturan_aktif ? '1' : '0'; ?>" style="display: <?= $is_pengaturan_aktif ? 'block' : 'none'; ?>;">
                <?php if ($akses_backup): ?>
                    <a href="<?= $base_admin . $link_backup; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_backup) ? 'active' : ''; ?>"><i class="bi bi-database-down"></i><span>Backup Data</span></a>
                <?php endif; ?>

                <?php if ($akses_bg): ?>
                    <a href="<?= $base_admin . $link_pengaturan; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_pengaturan) ? 'active' : ''; ?>"><i class="bi bi-palette"></i><span>Tampilan &amp; Warna</span></a>
                <?php endif; ?>

                <?php if ($akses_role): ?>
                    <a href="<?= $base_admin . $link_role; ?>" class="sb-menu-link <?= ($halaman_aktif == $link_role) ? 'active' : ''; ?>"><i class="bi bi-shield-lock"></i><span>Role &amp; Wewenang</span></a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>

    <!-- 3. Footer Login & Logout (Selalu Terlihat di Bawah Layar Tanpa Scroll) -->
    <div class="pt-2 mt-2 flex-shrink-0">
        <div class="sb-footer-card mb-2">
            <div class="d-flex align-items-center justify-content-between gap-2">
                <div class="lh-sm text-truncate">
                    <small class="d-block" style="font-size: 10.5px; opacity: 0.78;">Login sebagai:</small>
                    <div class="fw-bold text-truncate" style="font-size: 0.82rem;"><?= htmlspecialchars($_SESSION['nama'] ?? 'Super Admin'); ?></div>
                </div>
                <span class="badge bg-light text-dark flex-shrink-0" style="font-size: 10.5px;"><?= htmlspecialchars($nama_role_tampil); ?></span>
            </div>
        </div>
        <?php if (!empty($_SESSION['id_pegawai'])): ?>
            <a href="../auth/switch_portal.php?to=pegawai" class="btn btn-outline-light btn-sm w-100 fw-semibold d-flex align-items-center justify-content-center gap-1 mb-2 py-1" style="font-size: 0.78rem;">
                <i class="bi bi-person-badge"></i><span>Ke Portal Pegawai</span>
            </a>
        <?php endif; ?>
        <div class="d-flex gap-2">
            <button type="button" class="btn btn-outline-light btn-sm flex-fill fw-semibold d-flex align-items-center justify-content-center gap-1 py-1" style="font-size: 0.78rem;" data-bs-toggle="modal" data-bs-target="#modalPanduanAdmin">
                <i class="bi bi-question-circle"></i><span>Panduan</span>
            </button>
            <a href="../auth/logout.php" class="btn btn-light btn-sm flex-fill fw-bold d-flex align-items-center justify-content-center gap-1 py-1" style="font-size: 0.78rem; color: <?= htmlspecialchars($tema_menu); ?> !important;">
                <i class="bi bi-box-arrow-right"></i><span>Logout</span>
            </a>
        </div>
    </div>
</div>
<!-- Modal Panduan Singkat Operator / Admin -->
<div class="modal fade no-print" id="modalPanduanAdmin" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg">
            <div class="modal-header bg-primary text-white">
                <h6 class="modal-title fw-bold"><i class="bi bi-journal-check me-2"></i>Panduan Alur Kerja Admin (SIAP PKTJ)</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body small">
                <div class="mb-2"><strong>1. Pengaturan Awal:</strong> Atur jam kerja Normal/Ramadhan/Shift di <em>Master Presensi</em>, plotting shift &amp; tanggal merah di <em>Master Jadwal</em>, serta titik koordinat &amp; radius GPS di <em>Master Lokasi</em>.</div>
                <div class="mb-2"><strong>2. Operasional Harian:</strong> Proses antrean <em>Tukar Shift</em>, <em>Pengaturan Sanggah</em>, <em>Sanggah Apel &amp; Upacara</em>, <em>Verifikasi Cuti &amp; Dinas</em>, <em>Verifikasi WFH / WFA</em>, <em>WFA / WFH Massal</em> (khusus Reguler), serta <em>Pengumuman &amp; Info</em> pegawai secara berkala.</div>
                <div class="mb-2"><strong>3. Apel Pagi &amp; Upacara:</strong> Atur mode (<em>Web &amp; Finger</em> / <em>Web</em> / <em>Finger</em>), lokasi kampus wajib, tampilkan <em>QR Dinamis</em>, dan verifikasi sanggah di <em>Sanggah Apel &amp; Upacara</em>.</div>
                <div class="mb-2"><strong>4. Tutup Buku Bulanan:</strong> Periksa <em>Rekap Presensi</em> &amp; <em>Rekap BLU</em>, input nilai di <em>Input Nilai Kinerja</em>, lalu hitung &amp; arsipkan <em>Remunerasi (SKPK)</em>.</div>
                <div class="mb-0"><strong>5. Kesiapan Pemeriksaan:</strong> Gunakan <em>Statistik &amp; Audit Presensi</em> serta <em>Radar Anomali &amp; Fake GPS</em> untuk memantau berkas belum verifikasi, anomali GPS, perangkat ganda, dan jejak edit manual.</div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-primary btn-sm px-4 fw-semibold" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>
<script>
function toggleAdminSidebarMobile() {
    var drawer = document.getElementById('adminSidebarDrawer');
    var backdrop = document.getElementById('adminSidebarBackdrop');
    if (!drawer) return;
    drawer.classList.toggle('open-mobile');
    if (backdrop) backdrop.classList.toggle('show');
}
function toggleGrupSidebar(boxId, panahId) {
    var box = document.getElementById(boxId);
    var panah = document.getElementById(panahId);
    if (!box) return;
    if (box.style.display === 'none' || box.style.display === '') {
        box.style.display = 'block';
        if (panah) panah.innerHTML = '&#9662;';
    } else {
        box.style.display = 'none';
        if (panah) panah.innerHTML = '&#9656;';
    }
}
function toggleSubmenuPengaturan() {
    toggleGrupSidebar('submenuPengaturan', 'panahPengaturan');
}
function filterMenuSidebar(rawQ) {
    var q = (rawQ || '').toLowerCase().trim();
    var list = document.getElementById('sidebarMenuList');
    if (!list) return;
    list.querySelectorAll('.sb-group-box').forEach(function(box) {
        var links = box.querySelectorAll('.sb-menu-link');
        var adaCocok = false;
        links.forEach(function(a) {
            var ok = (q === '' || (a.textContent || '').toLowerCase().indexOf(q) !== -1);
            a.style.display = ok ? '' : 'none';
            if (ok) adaCocok = true;
        });
        if (q === '') {
            box.style.display = box.getAttribute('data-default-open') === '1' ? 'block' : 'none';
        } else {
            box.style.display = adaCocok ? 'block' : 'none';
        }
    });
}
function siapFilterTabel(inputEl, tableSelector) {
    var q = (inputEl && inputEl.value ? inputEl.value : '').toLowerCase().trim();
    var tbl = document.querySelector(tableSelector);
    if (!tbl) return;
    var rows = tbl.querySelectorAll('tbody tr');
    rows.forEach(function(tr) {
        var txt = (tr.textContent || '').toLowerCase();
        tr.style.display = (q === '' || txt.indexOf(q) !== -1) ? '' : 'none';
    });
}
</script>